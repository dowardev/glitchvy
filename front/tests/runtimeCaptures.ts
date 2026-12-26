// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

/**
 * The captures of the runtime channel.
 *
 * The publication of the backend has a single writer: the backend itself
 * (back/bootstrap/env-runtime.php). The frontend only reads that file, so
 * its tests read the captures of the writer instead of writing a second
 * implementation of the same protocol.
 *
 * The captures live in the package of the writer, and the test of the
 * backend pins their shape against the writer, so a capture cannot drift
 * away from the publication it stands for.
 */
export function captureDirectory(capture: string): string {
  return resolve(
    dirname(fileURLToPath(import.meta.url)),
    '../../back/tests/fixtures/runtime-channel',
    capture,
  )
}
