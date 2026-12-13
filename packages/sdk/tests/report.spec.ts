// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, vi, beforeEach } from 'vitest';
import type { Mock } from 'vitest';
import { buildEvent, flushQueue, makeScrubCtx, normalizeError, send, sendOnce, __setFlushBudgetMs } from '../src/core/report.js';
import type { InitConfig, ReportEvent } from '../src/types.js';
import * as queue from '../src/core/queue.js';
import { resetState, getState, pushBreadcrumb } from '../src/core/state.js';

const BASE_CONFIG: InitConfig = {
  ingestionUrl: '/api/glitchvy/errors',
  apiKey: 'gvy_test',
  appVersion: '0.1.0',
  environment: 'test',
  scrubRules: {
    redactFields: ['name', 'amount', 'balance', 'notes'],
    redactContexts: ['entry', 'supplier', 'account'],
  },
  maxRetries: 1,
  retryBaseMs: 1,
};

function makeEvent(id = '1'): ReportEvent {
  return {
    eventId: id,
    timestamp: '2026-01-01T00:00:00.000Z',
    appVersion: '0.1.0',
    environment: 'test',
    platform: 'web',
    route: '/',
    userAgent: 'jest',
    level: 'error',
    error: { name: 'Error', message: 'x' },
    context: {},
    breadcrumbs: [],
  };
}

beforeEach(() => {
  resetState();
  vi.unstubAllGlobals();
  vi.restoreAllMocks();
});

describe('normalizeError', () => {
  it('null/undefined → null', () => {
    expect(normalizeError(null)).toBeNull();
    expect(normalizeError(undefined)).toBeNull();
  });

  it('string → Error shape with that message', () => {
    expect(normalizeError('boom')).toEqual({ name: 'Error', message: 'boom' });
  });

  it('Error → keeps name/message/stack, adds type from constructor', () => {
    class CustomErr extends Error {
      constructor() {
        super('m');
        this.name = 'CustomErr';
      }
    }
    const out = normalizeError(new CustomErr());
    expect(out?.name).toBe('CustomErr');
    expect(out?.message).toBe('m');
    expect(out?.type).toBe('CustomErr');
    expect(typeof out?.stack).toBe('string');
  });

  it('plain object → shape with JSON-stringified message', () => {
    const out = normalizeError({ name: 'X', message: 'y', stack: 's' });
    expect(out?.name).toBe('X');
    expect(out?.message).toBe('y');
    expect(out?.stack).toBe('s');
  });

  it('circular object → describes its own keys instead of "[object Object]"', () => {
    const circ: Record<string, unknown> = { name: 'C' };
    circ.self = circ;
    const out = normalizeError(circ);
    expect(out?.name).toBe('C');
    expect(out?.message).toContain('self:');
    expect(out?.message).not.toBe('[object Object]');
  });

  it('circular object without a message → keeps the key/value summary', () => {
    const circ: Record<string, unknown> = { code: 'E_X' };
    circ.self = circ;
    const out = normalizeError(circ);
    expect(out?.name).toBe('Error');
    expect(out?.message).toContain('code: E_X');
  });

  it('number/boolean → Error shape', () => {
    expect(normalizeError(42)).toEqual({ name: 'Error', message: '42' });
    expect(normalizeError(true)).toEqual({ name: 'Error', message: 'true' });
  });
});

describe('buildEvent', () => {
  it('carries config + env + level + error info', () => {
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(BASE_CONFIG, ctx, new Error('boom'), { entityType: 'x' }, 'error');
    expect(ev.appVersion).toBe('0.1.0');
    expect(ev.environment).toBe('test');
    expect(ev.error.message).toBe('boom');
    expect(ev.context.entityType).toBe('x');
    expect(ev.eventId).toMatch(/.+/);
    expect(ev.timestamp).toMatch(/\d{4}-\d{2}-\d{2}T/);
  });

  it('scrubs context.data using the scrub rules', () => {
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(BASE_CONFIG, ctx, new Error('boom'), {
      data: {
        entry: { name: 'Comida', amount: 100 },
        balance: 100,
      },
    }, 'error');
    const data = ev.context.data as Record<string, unknown>;
    const entry = data.entry as Record<string, unknown>;
    expect(entry.name).toBe('[REDACTED]');
    expect(entry.amount).toBe('[REDACTED]');
    expect(data.balance).toBe(100);
  });

  it('redacts credential headers carried in context.data.headers', () => {
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(BASE_CONFIG, ctx, new Error('boom'), {
      data: {
        headers: {
          Authorization: 'Bearer abc.def-ghi_123',
          Cookie: 'session=abc',
          'X-API-Key': 'k',
          'X-CSRF-Token': 't',
          'Set-Cookie': 'session=abc',
          'X-Custom': 'ok',
        },
      },
    }, 'error');
    const data = ev.context.data as Record<string, unknown>;
    expect(data.headers).toEqual({
      Authorization: '[REDACTED]',
      Cookie: '[REDACTED]',
      'X-API-Key': '[REDACTED]',
      'X-CSRF-Token': '[REDACTED]',
      'Set-Cookie': '[REDACTED]',
      'X-Custom': 'ok',
    });
  });

  it('leaves a non-object context.data.headers untouched', () => {
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(BASE_CONFIG, ctx, new Error('boom'), {
      data: { headers: 'not-an-object' },
    }, 'error');
    const data = ev.context.data as Record<string, unknown>;
    expect(data.headers).toBe('not-an-object');
  });

  it('attaches user context + breadcrumb trail', () => {
    const state = getState();
    state.user = { userId: '42' };
    pushBreadcrumb({ message: 'a', timestamp: 't1' });
    pushBreadcrumb({ message: 'b', timestamp: 't2' });
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(BASE_CONFIG, ctx, new Error('x'), undefined, 'error');
    expect(ev.user).toEqual({ userId: '42' });
    expect(ev.breadcrumbs.map((b) => b.message)).toEqual(['a', 'b']);
  });

  it('preserves a non-integer entity id in data instead of dropping it', () => {
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(
      BASE_CONFIG,
      ctx,
      new Error('boom'),
      { entityId: 'order-123' },
      'error',
    );
    expect(ev.context.entityId).toBe('order-123');
    const data = ev.context.data as Record<string, unknown>;
    expect(data.entity_id_raw).toBe('order-123');
  });

  it('falls back to a v4 UUID when crypto.randomUUID is unavailable', () => {
    vi.stubGlobal('crypto', {
      getRandomValues: (arr: Uint8Array) => {
        for (let i = 0; i < arr.length; i++) arr[i] = i;
        return arr;
      },
    });
    const ctx = makeScrubCtx(BASE_CONFIG);
    const ev = buildEvent(BASE_CONFIG, ctx, new Error('boom'), undefined, 'error');
    expect(ev.eventId).toMatch(
      /^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/,
    );
  });
});

describe('sendOnce', () => {
  it('POSTs the flat ingest payload with bearer + event id headers', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200 });
    vi.stubGlobal('fetch', fetchMock);
    const event = makeEvent();
    await sendOnce(event, BASE_CONFIG);
    expect(fetchMock).toHaveBeenCalledOnce();
    const [url, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(url).toBe(BASE_CONFIG.ingestionUrl);
    expect(init.method).toBe('POST');
    expect((init.headers as Record<string, string>)['Authorization']).toBe('Bearer gvy_test');
    expect((init.headers as Record<string, string>)['X-Glitchvy-Event-Id']).toBe(event.eventId);
    const body = JSON.parse(init.body as string) as Record<string, unknown>;
    expect(body).toMatchObject({
      event_id: event.eventId,
      app_version: '0.1.0',
      environment: 'test',
      level: 'error',
      error_name: 'Error',
      error_message: 'x',
    });
  });

  it('keeps keepalive for a payload under the 64KB cap', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200 });
    vi.stubGlobal('fetch', fetchMock);
    await sendOnce(makeEvent(), BASE_CONFIG);
    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(init.keepalive).toBe(true);
  });

  it('trims the breadcrumb trail so a huge payload stays under the keepalive cap', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200 });
    vi.stubGlobal('fetch', fetchMock);
    const event = makeEvent();
    event.breadcrumbs = Array.from({ length: 200 }, (_, i) => ({
      message: `crumb-${i}-${'x'.repeat(1000)}`,
      timestamp: '2026-01-01T00:00:00.000Z',
    }));
    await sendOnce(event, BASE_CONFIG);
    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    const body = init.body as string;
    expect(new TextEncoder().encode(body).length).toBeLessThanOrEqual(64 * 1024);
    expect(init.keepalive).toBe(true);
  });

  it('drops keepalive when the payload cannot be trimmed under the cap', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200 });
    vi.stubGlobal('fetch', fetchMock);
    const event = makeEvent();
    event.context.data = { blob: 'y'.repeat(100 * 1024) };
    await sendOnce(event, BASE_CONFIG);
    const [, init] = fetchMock.mock.calls[0] as [string, RequestInit];
    expect(init.keepalive).toBe(false);
  });
});

describe('send', () => {
  it('returns "sent" on 2xx response', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 202 });
    vi.stubGlobal('fetch', fetchMock);
    const res = await send(makeEvent('a'), { ...BASE_CONFIG, maxRetries: 0 });
    expect(res).toBe('sent');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(await queue.size()).toBe(0);
  });

  it('returns "queued" after retry budget exhausted for retryable status', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 503 });
    vi.stubGlobal('fetch', fetchMock);
    const res = await send(makeEvent('a'), { ...BASE_CONFIG, maxRetries: 1, retryBaseMs: 1 });
    expect(res).toBe('queued');
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(await queue.size()).toBe(1);
  });

  it('drops the event on a non-retryable 4xx instead of queueing it', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 422 });
    vi.stubGlobal('fetch', fetchMock);
    const res = await send(makeEvent('a'), { ...BASE_CONFIG, maxRetries: 3, retryBaseMs: 1 });
    expect(res).toBe('dropped');
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(await queue.size()).toBe(0);
  });

  it('still queues a retryable 4xx (429)', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 429 });
    vi.stubGlobal('fetch', fetchMock);
    const res = await send(makeEvent('a'), { ...BASE_CONFIG, maxRetries: 1, retryBaseMs: 1 });
    expect(res).toBe('queued');
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(await queue.size()).toBe(1);
  });

  it('returns "queued" on network failure', async () => {
    const fetchMock = vi.fn().mockRejectedValue(new Error('offline'));
    vi.stubGlobal('fetch', fetchMock);
    const res = await send(makeEvent('a'), { ...BASE_CONFIG, maxRetries: 1, retryBaseMs: 1 });
    expect(res).toBe('queued');
    expect(fetchMock).toHaveBeenCalledTimes(2);
  });

  it('returns "dropped" when queue is at maxQueueSize', async () => {
    const fetchMock = vi.fn().mockRejectedValue(new Error('offline'));
    vi.stubGlobal('fetch', fetchMock);
    await queue.enqueue(makeEvent('preload'));
    const res = await send(makeEvent('a'), { ...BASE_CONFIG, maxQueueSize: 1, maxRetries: 0 });
    expect(res).toBe('dropped');
  });
});

describe('flushQueue', () => {
  it('drains the queue and removes successfully-sent events', async () => {
    const fetchMock = vi
      .fn()
      .mockImplementation((_url: string, init: RequestInit) => {
        const body = JSON.parse(init.body as string) as { event_id: string };
        return Promise.resolve({ ok: body.event_id !== 'fail', status: 200 });
      });
    vi.stubGlobal('fetch', fetchMock as Mock);
    await queue.enqueue(makeEvent('a'));
    await queue.enqueue(makeEvent('fail'));
    await queue.enqueue(makeEvent('b'));
    const stats = await flushQueue(BASE_CONFIG);
    expect(stats.sent).toBe(2);
    expect(stats.requeued).toBe(1);
    expect(await queue.size()).toBe(1);
  });

  it('does nothing when the queue is empty', async () => {
    const fetchMock = vi.fn();
    vi.stubGlobal('fetch', fetchMock);
    const stats = await flushQueue(BASE_CONFIG);
    expect(stats).toEqual({ sent: 0, requeued: 0, dropped: 0 });
    expect(fetchMock).not.toHaveBeenCalled();
  });

  it('retries a queued event with the configured retry budget', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 503 });
    vi.stubGlobal('fetch', fetchMock);
    await queue.enqueue(makeEvent('a'));
    const stats = await flushQueue({ ...BASE_CONFIG, maxRetries: 1, retryBaseMs: 1 });
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(stats.sent).toBe(0);
    expect(stats.requeued).toBe(1);
  });

  it('drops a queued event the backend permanently rejects', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: false, status: 400 });
    vi.stubGlobal('fetch', fetchMock);
    await queue.enqueue(makeEvent('a'));
    const stats = await flushQueue({ ...BASE_CONFIG, maxRetries: 3, retryBaseMs: 1 });
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(stats).toEqual({ sent: 0, requeued: 0, dropped: 1 });
    expect(await queue.size()).toBe(0);
  });

  it('keeps an event in the queue until the delivery succeeds', async () => {
    let sizeDuringRequest = -1;
    const fetchMock = vi.fn().mockImplementation(async () => {
      sizeDuringRequest = await queue.size();
      return { ok: true, status: 200 };
    });
    vi.stubGlobal('fetch', fetchMock);
    await queue.enqueue(makeEvent('a'));
    const stats = await flushQueue(BASE_CONFIG);
    // The event is still stored while the request is in flight, so a crash
    // or a closed tab mid-flush cannot lose it.
    expect(sizeDuringRequest).toBe(1);
    expect(stats).toEqual({ sent: 1, requeued: 0, dropped: 0 });
    expect(await queue.size()).toBe(0);
  });

  it('keeps every undelivered event in the queue when the backend keeps failing', async () => {
    const fetchMock = vi.fn().mockRejectedValue(new Error('offline'));
    vi.stubGlobal('fetch', fetchMock);
    await queue.enqueue(makeEvent('a'));
    await queue.enqueue(makeEvent('b'));
    await queue.enqueue(makeEvent('c'));
    const stats = await flushQueue({ ...BASE_CONFIG, maxQueueSize: 1, maxRetries: 0 });
    expect(stats).toEqual({ sent: 0, requeued: 3, dropped: 0 });
    expect(await queue.size()).toBe(3);
  });

  it('delivers a queued event only once when two flushes overlap', async () => {
    let open: () => void = () => {};
    const gate = new Promise<void>((resolve) => {
      open = resolve;
    });
    const fetchMock = vi.fn().mockImplementation(async () => {
      await gate;
      return { ok: true, status: 200 };
    });
    vi.stubGlobal('fetch', fetchMock as Mock);
    await queue.enqueue(makeEvent('a'));

    const first = flushQueue(BASE_CONFIG);
    const second = flushQueue(BASE_CONFIG);
    open();
    await Promise.all([first, second]);

    // The two flushes share the same queued event: it must reach the backend
    // once, not twice.
    expect(fetchMock).toHaveBeenCalledTimes(1);
    expect(await queue.size()).toBe(0);
  });

  it('flushes an event enqueued while another flush is running', async () => {
    let open: () => void = () => {};
    const gate = new Promise<void>((resolve) => {
      open = resolve;
    });
    const fetchMock = vi.fn().mockImplementation(async () => {
      await gate;
      return { ok: true, status: 200 };
    });
    vi.stubGlobal('fetch', fetchMock as Mock);
    await queue.enqueue(makeEvent('a'));

    const first = flushQueue(BASE_CONFIG);
    // Wait until the first flush is delivering 'a'.
    while (fetchMock.mock.calls.length === 0) await new Promise((r) => setTimeout(r, 1));
    await queue.enqueue(makeEvent('b'));
    const second = flushQueue(BASE_CONFIG);
    open();
    await Promise.all([first, second]);

    // The event enqueued during the first flush must be delivered too.
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(await queue.size()).toBe(0);
  });

  it('retries an undelivered event on the next flush', async () => {
    const fetchMock = vi
      .fn()
      .mockRejectedValueOnce(new Error('offline'))
      .mockResolvedValue({ ok: true, status: 200 });
    vi.stubGlobal('fetch', fetchMock as Mock);
    await queue.enqueue(makeEvent('a'));

    const first = await flushQueue({ ...BASE_CONFIG, maxRetries: 0, retryBaseMs: 1 });
    expect(first).toEqual({ sent: 0, requeued: 1, dropped: 0 });
    expect(await queue.size()).toBe(1);

    // The failed event must not stay claimed: the next flush has to pick it up.
    const second = await flushQueue({ ...BASE_CONFIG, maxRetries: 0, retryBaseMs: 1 });
    expect(second).toEqual({ sent: 1, requeued: 0, dropped: 0 });
    expect(fetchMock).toHaveBeenCalledTimes(2);
    expect(await queue.size()).toBe(0);
  });

  it('leaves an event claimed by another flush alone', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200 });
    vi.stubGlobal('fetch', fetchMock as Mock);
    await queue.enqueue(makeEvent('a'));

    // Another runtime (a second tab) already claimed the event.
    const claimed = await queue.claimPending(60_000);
    expect(claimed.map((e) => e.eventId)).toEqual(['a']);

    const stats = await flushQueue(BASE_CONFIG);
    expect(stats).toEqual({ sent: 0, requeued: 0, dropped: 0 });
    expect(fetchMock).not.toHaveBeenCalled();
    expect(await queue.size()).toBe(1);
  });

  it('stops at the flush time budget and puts the untouched events back', async () => {
    __setFlushBudgetMs(20);
    try {
      const fetchMock = vi.fn().mockRejectedValue(new Error('offline'));
      vi.stubGlobal('fetch', fetchMock);
      for (let i = 0; i < 6; i++) {
        await queue.enqueue(makeEvent(`e${i}`));
      }
      const stats = await flushQueue({ ...BASE_CONFIG, maxRetries: 3, retryBaseMs: 10 });
      // The budget cuts the flush short, so not every event was attempted…
      expect(fetchMock.mock.calls.length).toBeLessThan(6);
      // …and nothing is lost: the events that were not attempted are queued.
      expect(stats.requeued).toBeGreaterThan(0);
      expect(await queue.size()).toBeGreaterThan(0);
    } finally {
      __setFlushBudgetMs(30_000);
    }
  });
});
