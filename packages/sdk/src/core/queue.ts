// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

/**
 * IndexedDB-backed offline queue. Events whose POST failed are persisted
 * here and flushed on the `online` event.
 *
 * Storage shape: a single object store `queue` keyed by `eventId`. Upsert on
 * enqueue — re-queuing the same event replaces the previous copy. The queue
 * is read without deleting (`peekAll`); removal is explicit (`remove`).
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

export async function enqueue(event: ReportEvent): Promise<void> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readwrite');
  tx.objectStore(STORE_NAME).put(event);
  await txToPromise(tx);
}

/**
 * Read every queued event without removing it. The flush deletes an event
 * only once the backend accepted it, so a crash or a closed tab in the middle
 * of a flush cannot lose what was not delivered yet.
 */
export async function peekAll(): Promise<ReportEvent[]> {
  const db = await openDb();
  const tx = db.transaction(STORE_NAME, 'readonly');
  const req = tx.objectStore(STORE_NAME).getAll();
  return reqToPromise<ReportEvent[]>(req);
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
