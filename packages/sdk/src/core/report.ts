// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

/**
 * Transport. Builds a {@link ReportEvent} from a thrown value + optional
 * context, scrubs PII in user-controlled subtrees, then attempts a POST
 * with exponential-backoff retry. On terminal failure the event is
 * persisted in IndexedDB to be flushed later.
 */

import type { ErrorContext, ErrorLevel, InitConfig, ReportEvent } from '../types.js';
import { readPlatform, readRoute, readUserAgent } from './env.js';
import { scrub, buildScrubContext } from './scrub.js';
import type { ScrubContext } from './scrub.js';
import { toIngestPayload } from './ingest.js';
import type { IngestPayload } from './ingest.js';
import { getState } from './state.js';
import * as queue from './queue.js';

/** Status codes we consider worth retrying. */
const RETRYABLE_STATUS = new Set<number>([408, 425, 429, 500, 502, 503, 504]);

/**
 * Browsers cap `keepalive` request bodies at roughly 64KB. A body above the
 * cap makes the request fail silently, so the event is lost even though the
 * SDK believes it was sent.
 */
const KEEPALIVE_BODY_LIMIT_BYTES = 64 * 1024;

/**
 * Total wall-clock budget for one queue flush. Without it, the per-event
 * retry budget multiplies by the queue length: 100 queued events against a
 * dead backend would take minutes and fire hundreds of requests.
 */
const FLUSH_TIME_BUDGET_MS = 30_000;

/** Current flush budget. Mutable only through the test-only helper below. */
let flushBudgetMs = FLUSH_TIME_BUDGET_MS;

/**
 * How long a flush keeps an event claimed.
 *
 * It has to outlive the whole flush budget: a claim that expires while the
 * event is still being delivered would let another flush deliver it again.
 */
const FLUSH_LEASE_MS = FLUSH_TIME_BUDGET_MS * 2;

/** The flush currently running in this runtime, if any. */
let flushInFlight: Promise<{ sent: number; requeued: number; dropped: number }> | null = null;

/** Test-only helper. Production code never calls this. */
export function __setFlushBudgetMs(ms: number): void {
  flushBudgetMs = ms;
}

export type SendResult = 'sent' | 'queued' | 'dropped';

function describeUnserializable(value: Record<string, unknown>): string {
  const keys = Object.keys(value);
  if (keys.length === 0) return '[object Object]';
  const parts = keys.slice(0, 10).map((k) => {
    let rendered: string;
    try {
      rendered = typeof value[k] === 'string' ? (value[k] as string) : String(value[k]);
    } catch {
      rendered = '[unserializable]';
    }
    return `${k}: ${rendered}`;
  });
  return `[${parts.join(', ')}]`;
}

export function normalizeError(err: unknown):
  | { name: string; message: string; stack?: string; type?: string }
  | null {
  if (err === null || err === undefined) return null;

  if (typeof err === 'string') {
    return { name: 'Error', message: err };
  }

  if (err instanceof Error) {
    const out: { name: string; message: string; stack?: string; type?: string } = {
      name: err.name || 'Error',
      message: err.message || '',
    };
    if (typeof err.stack === 'string') out.stack = err.stack;
    const ctorName = (err.constructor as { name?: string } | undefined)?.name;
    if (ctorName) out.type = ctorName;
    return out;
  }

  if (typeof err === 'object') {
    const r = err as Record<string, unknown>;
    let message: string;
    try {
      message = typeof r.message === 'string' ? r.message : JSON.stringify(err);
    } catch {
      message = describeUnserializable(r);
    }
    const out: { name: string; message: string; stack?: string; type?: string } = {
      name: typeof r.name === 'string' ? r.name : 'Error',
      message,
    };
    if (typeof r.stack === 'string') out.stack = r.stack;
    if (typeof r.type === 'string') out.type = r.type;
    return out;
  }

  return { name: 'Error', message: String(err) };
}

/**
 * RFC 4122 version 4 UUID.
 *
 * `crypto.randomUUID` is only available in secure contexts, so a plain-HTTP
 * consumer app would fall back to a non-UUID id — which the ingestion
 * endpoint rejects (`event_id` must be a valid UUID).
 */
function newEventId(): string {
  const c = (globalThis as { crypto?: Crypto }).crypto;
  if (c && typeof c.randomUUID === 'function') {
    return c.randomUUID();
  }
  const bytes = new Uint8Array(16);
  if (c && typeof c.getRandomValues === 'function') {
    c.getRandomValues(bytes);
  } else {
    for (let i = 0; i < bytes.length; i++) {
      bytes[i] = Math.floor(Math.random() * 256);
    }
  }
  bytes[6] = (bytes[6]! & 0x0f) | 0x40;
  bytes[8] = (bytes[8]! & 0x3f) | 0x80;
  const hex = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** Build a {@link ReportEvent} from a thrown value and optional context. */
/** True when the value can be stored as an integer column. */
function isIntegerLike(value: unknown): boolean {
  if (typeof value === 'number') return Number.isInteger(value);
  if (typeof value === 'string') return /^-?\d+$/.test(value.trim());
  return false;
}

export function buildEvent(
  config: InitConfig,
  scrubCtx: ScrubContext,
  err: unknown,
  context: ErrorContext | undefined,
  level: ErrorLevel,
): ReportEvent {
  const state = getState();
  const norm = normalizeError(err);
  const safeError = norm ?? { name: 'Error', message: 'Unknown error' };

  const event: ReportEvent = {
    eventId: newEventId(),
    timestamp: new Date().toISOString(),
    appVersion: config.appVersion,
    environment: config.environment,
    platform: readPlatform(),
    route: readRoute(),
    userAgent: readUserAgent(),
    level,
    error: safeError,
    context: {
      entityType: context?.entityType,
      entityId: context?.entityId,
      operation: context?.operation,
      tags: context?.tags ? { ...context.tags } : undefined,
      data: context?.data ? { ...context.data } : undefined,
    },
    breadcrumbs: state.breadcrumbs.map((b) => ({
      message: b.message,
      timestamp: b.timestamp,
      data: b.data ? { ...b.data } : undefined,
    })),
  };
  if (Object.keys(state.user).length > 0) {
    event.user = { ...state.user };
  }

  // The ingestion endpoint stores `entity_id` in an integer column, so a
  // non-numeric id cannot be sent as one. It is preserved in `data` instead
  // of being dropped, and it goes through the same scrubbing as the rest of
  // the payload.
  if (event.context.entityId !== undefined && !isIntegerLike(event.context.entityId)) {
    const data = { ...(event.context.data ?? {}) } as Record<string, unknown>;
    if (!('entity_id_raw' in data)) {
      data.entity_id_raw = event.context.entityId;
    }
    event.context.data = data;
  }

  if (event.context.data) {
    // The scrubber walks the whole tree, so the credential headers of a
    // `headers` bag are redacted wherever they sit (top level or nested).
    // The SDK's own outbound headers are built in `sendOnce` and never
    // pass through here.
    event.context.data = scrub(event.context.data, scrubCtx) as Record<string, unknown>;
  }
  if (event.context.tags) {
    event.context.tags = scrub(event.context.tags, scrubCtx) as Record<string, string>;
  }
  if (event.user) {
    event.user = scrub(event.user, scrubCtx) as Record<string, unknown>;
  }
  for (let i = 0; i < event.breadcrumbs.length; i++) {
    const b = event.breadcrumbs[i]!;
    if (b.data) {
      event.breadcrumbs[i] = {
        message: b.message,
        timestamp: b.timestamp,
        data: scrub(b.data, scrubCtx) as Record<string, unknown>,
      };
    }
  }
  return event;
}

function utf8ByteLength(value: string): number {
  return new TextEncoder().encode(value).length;
}

interface FittedPayload {
  body: string;
  keepalive: boolean;
}

/**
 * Fit the payload under the `keepalive` body cap. The breadcrumb trail is
 * trimmed oldest-first because it is the only unbounded part of an event;
 * if the payload still does not fit, `keepalive` is dropped so the request
 * at least has a chance to complete normally.
 */
function fitForKeepalive(payload: IngestPayload): FittedPayload {
  const body = JSON.stringify(payload);
  if (utf8ByteLength(body) <= KEEPALIVE_BODY_LIMIT_BYTES) {
    return { body, keepalive: true };
  }

  const breadcrumbs = payload.breadcrumbs ?? [];
  let keep = breadcrumbs.length;
  while (keep > 0) {
    keep = Math.floor(keep / 2);
    const trimmed: IngestPayload = {
      ...payload,
      breadcrumbs: breadcrumbs.slice(breadcrumbs.length - keep),
    };
    const trimmedBody = JSON.stringify(trimmed);
    if (utf8ByteLength(trimmedBody) <= KEEPALIVE_BODY_LIMIT_BYTES) {
      return { body: trimmedBody, keepalive: true };
    }
  }

  const stripped: IngestPayload = { ...payload, breadcrumbs: [] };
  const strippedBody = JSON.stringify(stripped);
  return {
    body: strippedBody,
    keepalive: utf8ByteLength(strippedBody) <= KEEPALIVE_BODY_LIMIT_BYTES,
  };
}

/** Single fetch attempt. Throws on network failure or returns the response. */
export async function sendOnce(event: ReportEvent, config: InitConfig): Promise<Response> {
  const headers: Record<string, string> = {
    'Content-Type': 'application/json',
    'Authorization': `Bearer ${config.apiKey}`,
    'X-Glitchvy-Event-Id': event.eventId,
  };
  const payload = fitForKeepalive(toIngestPayload(event));
  return fetch(config.ingestionUrl, {
    method: 'POST',
    headers,
    body: payload.body,
    keepalive: payload.keepalive,
  });
}
function sleep(ms: number): Promise<void> {
  return new Promise((resolve) => setTimeout(resolve, ms));
}

/**
 * Outcome of one delivery attempt sequence.
 *
 * - `sent` — the backend accepted the event.
 * - `keep` — delivery failed for a reason that may pass (network, `5xx`,
 *   `429`, an exhausted retry budget, the flush deadline); the event stays
 *   queued.
 * - `rejected` — the backend answered a `4xx` it will never accept; the event
 *   is dropped instead of poisoning the offline queue forever.
 */
type SendOutcome = 'sent' | 'keep' | 'rejected';

/**
 * A `4xx` the backend will never accept (a `422` for a payload it rejects, a
 * `400`, a `401`…), except the ones worth retrying (`408`, `425`, `429`).
 */
function isPermanentRejection(status: number): boolean {
  return status >= 400 && status < 500 && !RETRYABLE_STATUS.has(status);
}

/**
 * Send an event, retrying with exponential backoff on retryable status codes
 * and network failures. Returns the {@link SendOutcome}.
 *
 * When a `deadline` (absolute epoch ms) is given, no attempt starts after it
 * and no sleep outlives it.
 */
async function attemptSend(
  event: ReportEvent,
  config: InitConfig,
  maxRetries: number,
  baseMs: number,
  deadline?: number,
): Promise<SendOutcome> {
  for (let attempt = 0; attempt <= maxRetries; attempt++) {
    if (deadline !== undefined && Date.now() >= deadline) return 'keep';
    try {
      const res = await sendOnce(event, config);
      if (res.ok) return 'sent';
      if (isPermanentRejection(res.status)) return 'rejected';
      if (!RETRYABLE_STATUS.has(res.status)) return 'keep';
    } catch (_err) {
      if (attempt >= maxRetries) return 'keep';
    }
    if (attempt < maxRetries) {
      let delay = baseMs * Math.pow(2, attempt);
      if (deadline !== undefined) {
        delay = Math.min(delay, Math.max(0, deadline - Date.now()));
      }
      if (delay > 0) await sleep(delay);
    }
  }
  return 'keep';
}

/**
 * Attempt to send an event. Retries with exponential backoff for retryable
 * status codes and network failures. On terminal failure, persists in the
 * offline queue — unless the backend permanently rejected the event, which
 * is dropped (`'dropped'`) so it cannot be re-queued forever.
 */
export async function send(event: ReportEvent, config: InitConfig): Promise<SendResult> {
  const maxRetries = config.maxRetries ?? 3;
  const baseMs = config.retryBaseMs ?? 1000;

  const outcome = await attemptSend(event, config, maxRetries, baseMs);
  if (outcome === 'sent') return 'sent';
  if (outcome === 'rejected') return 'dropped';
  return persist(event, config);
}

async function persist(event: ReportEvent, config: InitConfig): Promise<SendResult> {
  try {
    const current = await queue.size();
    const max = config.maxQueueSize ?? 100;
    if (current >= max) return 'dropped';
    await queue.enqueue(event);
    return 'queued';
  } catch {
    return 'dropped';
  }
}

/**
 * Drain the offline queue: each event is sent with the same retry budget the
 * consumer configured (`maxRetries` / `retryBaseMs`).
 *
 * An event is removed from the queue only after the backend accepted it, so
 * closing the tab or crashing in the middle of a flush cannot lose what was
 * not delivered yet. Undelivered events stay where they are — the flush never
 * re-enqueues, so it cannot grow the queue past `maxQueueSize` either.
 *
 * The whole flush runs under a wall-clock budget
 * ({@link FLUSH_TIME_BUDGET_MS}). Events that could not be attempted before
 * the budget ran out stay queued and the flush resumes on the next one.
 *
 * Overlapping flushes never deliver the same event twice: a flush claims the
 * events it is about to send ({@link queue.claimPending}) and releases the
 * claim of every event it could not deliver.
 */
export function flushQueue(
  config: InitConfig,
): Promise<{ sent: number; requeued: number; dropped: number }> {
  // One flush at a time per runtime. A second call joins the flush already
  // running and then runs a flush of its own afterwards, so events enqueued
  // while the first flush was in flight are delivered instead of stranded —
  // and the caller gets the statistics of the flush that carried its events.
  if (flushInFlight) {
    const joined = flushInFlight;
    return joined.then(
      () => flushQueue(config),
      () => flushQueue(config),
    );
  }
  const run = runFlush(config).finally(() => {
    if (flushInFlight === run) flushInFlight = null;
  });
  flushInFlight = run;
  return run;
}

async function runFlush(
  config: InitConfig,
): Promise<{ sent: number; requeued: number; dropped: number }> {
  let events: queue.QueuedEvent[];
  try {
    events = await queue.claimPending(FLUSH_LEASE_MS);
  } catch {
    return { sent: 0, requeued: 0, dropped: 0 };
  }

  const maxRetries = config.maxRetries ?? 3;
  const baseMs = config.retryBaseMs ?? 1000;
  const deadline = Date.now() + flushBudgetMs;

  let sent = 0;
  let requeued = 0;
  let dropped = 0;

  for (let i = 0; i < events.length; i++) {
    const event = events[i]!;

    if (Date.now() >= deadline) {
      // Out of time: the remaining events stay in the queue untouched, so
      // their claims have to be released for the next flush.
      requeued += events.length - i;
      await releaseClaims(events.slice(i));
      break;
    }

    const outcome = await attemptSend(event, config, maxRetries, baseMs, deadline);
    if (outcome === 'keep') {
      requeued++;
      await releaseClaim(event);
      continue;
    }

    try {
      await queue.remove(event.eventId);
    } catch {
      // Still stored: the next flush sends it again and the backend
      // deduplicates on event_id (or rejects it again, and it is dropped).
      requeued++;
      await releaseClaim(event);
      continue;
    }

    if (outcome === 'sent') sent++;
    else dropped++;
  }

  return { sent, requeued, dropped };
}

/** Release the claim of an event that could not be delivered. */
async function releaseClaim(event: queue.QueuedEvent): Promise<void> {
  try {
    await queue.releaseClaim(event.eventId, event.claimToken);
  } catch {
    // The claim expires on its own, so a failed release is not fatal.
  }
}

/** Release the claims of every event a flush did not get to. */
async function releaseClaims(events: queue.QueuedEvent[]): Promise<void> {
  for (const event of events) {
    await releaseClaim(event);
  }
}

/** Build a {@link ScrubContext} from a config. */
export function makeScrubCtx(config: InitConfig): ScrubContext {
  return buildScrubContext(config.scrubRules);
}
