// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

/**
 * Wrap a function so it only runs after the calls stop.
 *
 * The filters of the admin SPA ask the API on every keystroke: without
 * this, typing "TypeError" sends six requests and the last one can
 * arrive before the first one.
 */
export function debounce<T extends (...args: unknown[]) => void>(fn: T, delay: number): T {
  let timeoutId: ReturnType<typeof setTimeout>;
  return ((...args: unknown[]) => {
    clearTimeout(timeoutId);
    timeoutId = setTimeout(() => fn(...args), delay);
  }) as T;
}
