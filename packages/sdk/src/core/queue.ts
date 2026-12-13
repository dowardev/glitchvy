// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

/**
 * IndexedDB-backed offline queue. Events whose POST failed are persisted
 * here and flushed on the `online` event.
 *
 * Storage shape: a single object store `queue` keyed by `eventId`. Upsert on
 * enqueue — re-queuing the same event replaces the previous copy. A flush
 * claims the events it is about to deliver (`claimPending`) and removes them
 * once the backend accepted them (`remove`).
 *
 * A flush claims the events it is about to deliver (`claimPending`) so two
 * overlapping flushes — two tabs of the same app, or a flush racing the
 * `online` listener — never deliver the same event twice. The claim is a
 * timestamp stored next to the event, so it expires on its own if the tab
 * that took it dies mid-flush.
 *
 * Test env: `fake-indexeddb/auto` is loaded by `tests/setup.ts`.
 */

import type { ReportEvent } from '../types.js';

const DB_NAME = 'glitchvy';
const STORE_NAME = 'queue';
const DB_VERSION = 1;

let dbPromise: Promise<IDBDatabase> | null = null;

function openDb(): Promise<IDBDatabase> {
  if (dbPromise) return dbPromise;
  if (typeof indexedDB === 'undefined') {
    return Promise.reject(new Error('IndexedDB is not available in this runtime.'));
  }
  dbPromise = new Promise<IDBDatabase>((resolve, reject) => {
    const req = indexedDB.open(DB_NAME, DB_VERSION);
    req.onupgradeneeded = () => {
      const db = req.result;
      if (!db.objectStoreNames.contains(STORE_NAME)) {
        db.createObjectStore(STORE_NAME, { keyPath: 'eventId' });
      }
    };
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error ?? new Error('IDB open failed'));
  });
  return dbPromise;
}

function reqToPromise<T>(req: IDBRequest<T>): Promise<T> {
  return new Promise<T>((resolve, reject) => {
    req.onsuccess = () => resolve(req.result);
    req.onerror = () => reject(req.error ?? new Error('IDB request failed'));
  });
}

function txToPromise(tx: IDBTransaction): Promise<void> {
  return new Promise<void>((resolve, reject) => {
    tx.oncomplete = () => resolve();
    tx.onerror = () => reject(tx.error ?? new Error('IDB transaction failed'));
  });
}

/**
 * A queued event plus the lease that keeps a concurrent flush from
 * delivering it twice.
 */
export interface QueuedEvent extends ReportEvent {
  /** Epoch ms when a flush claimed this event. Absent = free to claim. */
  claimedAt?: number;
  /** Token of the flush that owns the claim. Absent = free to claim. */
  claimToken?: string;
}

export async function enqueue(event: ReportEvent): Promise<void> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readwrite');
  tx.objectStore(STORE_NAME).put(event);
  await txToPromise(tx);
}

/**
 * Claim every queued event that no other flush holds and return them.
 *
 * The claim is written in the same transaction that reads the queue, so two
 * flushes racing for the same event cannot both get it: the second one sees
 * the claim of the first and skips the event. A claim older than `leaseMs`
 * is considered expired — that is how an event claimed by a tab that died
 * mid-flush becomes deliverable again.
 */
/** Token that identifies the flush that owns a claim. */
function newClaimToken(): string {
  const webCrypto = globalThis.crypto;
  if (typeof webCrypto?.randomUUID === 'function') return webCrypto.randomUUID();
  return `claim-${Date.now()}-${Math.random().toString(36).slice(2)}`;
}

export async function claimPending(
  leaseMs: number,
  now: number = Date.now(),
): Promise<QueuedEvent[]> {
  const claimToken = newClaimToken();
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readwrite');
  const store = tx.objectStore(STORE_NAME);
  const done = txToPromise(tx);
  const claimed: QueuedEvent[] = [];

  const req = store.getAll();
  req.onsuccess = () => {
    const events = req.result as QueuedEvent[];
    for (const event of events) {
      const claimedAt = event.claimedAt;
      if (claimedAt !== undefined && now - claimedAt < leaseMs) continue;
      const next: QueuedEvent = { ...event, claimedAt: now, claimToken };
      store.put(next);
      claimed.push(next);
    }
  };

  await done;
  return claimed;
}

/**
 * Release the claim of an event so the next flush can deliver it again.
 *
 * Only the flush that owns the claim can release it: a flush whose lease
 * expired must not clear the claim a newer flush took over, or both would
 * deliver the same event.
 */
export async function releaseClaim(eventId: string, claimToken?: string): Promise<void> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readwrite');
  const store = tx.objectStore(STORE_NAME);
  const done = txToPromise(tx);

  const req = store.get(eventId);
  req.onsuccess = () => {
    const event = req.result as QueuedEvent | undefined;
    if (!event || event.claimedAt === undefined) return;
    if (event.claimToken !== claimToken) return;
    const { claimedAt: _claimedAt, claimToken: _claimToken, ...rest } = event;
    store.put(rest as QueuedEvent);
  };

  await done;
}

export async function remove(eventId: string): Promise<void> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readwrite');
  tx.objectStore(STORE_NAME).delete(eventId);
  await txToPromise(tx);
}

export async function size(): Promise<number> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readonly');
  const req = tx.objectStore(STORE_NAME).count();
  return reqToPromise<number>(req);
}

export async function clear(): Promise<void> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readwrite');
  tx.objectStore(STORE_NAME).clear();
  await txToPromise(tx);
}

/** Test-only helper. Production code never calls this. */
export function __resetDb(): void {
  dbPromise = null;
}
