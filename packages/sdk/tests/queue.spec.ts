// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect } from 'vitest';
import { claimPending, clear, enqueue, releaseClaim, remove, size } from '../src/core/queue.js';
import type { ReportEvent } from '../src/types.js';

function makeEvent(id: string): ReportEvent {
  return {
    eventId: id,
    timestamp: new Date().toISOString(),
    appVersion: '0.1.0',
    environment: 'test',
    platform: 'web',
    route: '/x',
    userAgent: 'test',
    level: 'error',
    error: { name: 'Error', message: id },
    context: {},
    breadcrumbs: [],
  };
}

describe('queue (IndexedDB)', () => {
  it('starts empty and grows on enqueue', async () => {
    await clear();
    expect(await size()).toBe(0);
    await enqueue(makeEvent('a'));
    await enqueue(makeEvent('b'));
    expect(await size()).toBe(2);
  });

  it('claimPending claims the queued events without removing them', async () => {
    await clear();
    await enqueue(makeEvent('a'));
    await enqueue(makeEvent('b'));
    const claimed = await claimPending(60_000);
    expect(claimed.map((e) => e.eventId).sort()).toEqual(['a', 'b']);
    // The events stay in the queue until the backend accepts them.
    expect(await size()).toBe(2);
  });

  it('claimPending skips an event another flush already claimed', async () => {
    await clear();
    await enqueue(makeEvent('a'));
    const first = await claimPending(60_000);
    expect(first.map((e) => e.eventId)).toEqual(['a']);

    const second = await claimPending(60_000);
    expect(second).toEqual([]);
    expect(await size()).toBe(1);
  });

  it('claimPending takes over an expired claim', async () => {
    await clear();
    await enqueue(makeEvent('a'));
    // A claim taken a minute ago with a 30s lease is stale.
    await claimPending(30_000, Date.now() - 60_000);
    const claimed = await claimPending(30_000);
    expect(claimed.map((e) => e.eventId)).toEqual(['a']);
  });

  it('releaseClaim frees the event for the next claim', async () => {
    await clear();
    await enqueue(makeEvent('a'));
    await claimPending(60_000);
    expect(await claimPending(60_000)).toEqual([]);

    await releaseClaim('a');
    const claimed = await claimPending(60_000);
    expect(claimed.map((e) => e.eventId)).toEqual(['a']);
    expect(await size()).toBe(1);
  });

  it('remove() drops a single event by id', async () => {
    await clear();
    await enqueue(makeEvent('keep'));
    await enqueue(makeEvent('drop'));
    await remove('drop');
    expect(await size()).toBe(1);
  });

  it('upsert on enqueue (same eventId replaces)', async () => {
    await clear();
    await enqueue(makeEvent('dup'));
    await enqueue(makeEvent('dup'));
    expect(await size()).toBe(1);
  });

  it('clear() empties the store', async () => {
    await enqueue(makeEvent('a'));
    await enqueue(makeEvent('b'));
    await clear();
    expect(await size()).toBe(0);
  });
});
