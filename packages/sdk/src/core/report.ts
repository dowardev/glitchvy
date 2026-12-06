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
import { scrub, scrubHeaderBag, buildScrubContext } from './scrub.js';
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
    event.context.data = scrub(event.context.data, scrubCtx) as Record<string, unknown>;
    // Headers the consumer put in `context.data.headers` carry credentials
    // the generic key rules do not know about (`cookie`, `x-api-key`, …),
    // so the header rules run on top of them. The SDK's own outbound headers
    // are built in `sendOnce` and never pass through here.
    if ('headers' in event.context.data) {
      event.context.data.headers = scrubHeaderBag(event.context.data.headers);
    }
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
 * Send an event, retrying with exponential backoff on retryable status codes
 * and network failures. Returns `true` when the event was accepted.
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
): Promise<boolean> {
  for (let attempt = 0; attempt <= maxRetries; attempt++) {
    if (deadline !== undefined && Date.now() >= deadline) return false;
    try {
      const res = await sendOnce(event, config);
      if (res.ok) return true;
      if (!RETRYABLE_STATUS.has(res.status)) return false;
    } catch (_err) {
      if (attempt >= maxRetries) return false;
    }
    if (attempt < maxRetries) {
      let delay = baseMs * Math.pow(2, attempt);
      if (deadline !== undefined) {
        delay = Math.min(delay, Math.max(0, deadline - Date.now()));
      }
      if (delay > 0) await sleep(delay);
    }
  }
  return false;
}

/**
 * Attempt to send an event. Retries with exponential backoff for retryable
 * status codes and network failures. On terminal failure, persists in the
 * offline queue.
 */
export async function send(event: ReportEvent, config: InitConfig): Promise<SendResult> {
  const maxRetries = config.maxRetries ?? 3;
  const baseMs = config.retryBaseMs ?? 1000;

  const delivered = await attemptSend(event, config, maxRetries, baseMs);
  if (delivered) return 'sent';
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
 * Put events back into the queue, respecting `maxQueueSize`. Returns how many
 * were actually re-queued.
 */
async function requeue(
  events: ReportEvent[],
  maxQueueSize: number,
): Promise<number> {
  let requeued = 0;
  for (const event of events) {
    try {
      const current = await queue.size();
      if (current >= maxQueueSize) continue;
      await queue.enqueue(event);
      requeued++;
    } catch {
      // drop
    }
  }
  return requeued;
}

/**
 * Drain the offline queue: each event is sent with the same retry budget the
 * consumer configured (`maxRetries` / `retryBaseMs`); failures are
 * re-enqueued (upsert on eventId avoids duplicates) as long as the queue is
 * below `maxQueueSize`.
 *
 * The whole flush runs under a wall-clock budget
 * ({@link FLUSH_TIME_BUDGET_MS}). Events that could not be attempted before
 * the budget ran out are put back in the queue, so nothing is lost — the
 * flush just resumes on the next one.
 */
export async function flushQueue(
  config: InitConfig,
): Promise<{ sent: number; requeued: number }> {
  let events: ReportEvent[];
  try {
    events = await queue.dequeueAll();
  } catch {
    return { sent: 0, requeued: 0 };
  }

  const maxRetries = config.maxRetries ?? 3;
  const baseMs = config.retryBaseMs ?? 1000;
  const maxQueueSize = config.maxQueueSize ?? 100;
  const deadline = Date.now() + flushBudgetMs;

  let sent = 0;
  let requeued = 0;

  for (let i = 0; i < events.length; i++) {
    const event = events[i]!;

    if (Date.now() >= deadline) {
      // Out of time: the remaining events go back to the queue untouched.
      requeued += await requeue(events.slice(i), maxQueueSize);
      break;
    }

    const success = await attemptSend(event, config, maxRetries, baseMs, deadline);
    if (success) {
      try {
        await queue.remove(event.eventId);
        sent++;
      } catch {
        // best-effort cleanup
      }
      continue;
    }

    // Respect the same cap as `persist()`: a failing backend must not make
    // the offline queue grow without bound.
    requeued += await requeue([event], maxQueueSize);
  }

  return { sent, requeued };
}

/** Build a {@link ScrubContext} from a config. */
export function makeScrubCtx(config: InitConfig): ScrubContext {
  return buildScrubContext(config.scrubRules);
}
