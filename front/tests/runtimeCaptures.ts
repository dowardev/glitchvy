// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { existsSync } from 'node:fs'
import { dirname, isAbsolute, join, resolve } from 'node:path'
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
 *
 * The contract is explicit: the captures are in the package of the writer
 * of the backend, and the variable GLITCHVY_RUNTIME_CAPTURES names another
 * directory when the package of the frontend is tested alone. A capture
 * that is not there fails with a message that names the contract, instead
 * of a missing file that says nothing about it.
 */

/**
 * The name of the variable that moves the directory of the captures.
 */
export const CAPTURES_DIR_KEY = 'GLITCHVY_RUNTIME_CAPTURES'

/**
 * The root of the package of the frontend.
 */
const FRONT_ROOT = resolve(dirname(fileURLToPath(import.meta.url)), '..')

/**
 * The root of the monorepo: the package of the frontend is one of its
 * directories, and the package of the writer is a sibling of it.
 */
const MONOREPO_ROOT = resolve(FRONT_ROOT, '..')

/**
 * The directory of the captures, in the package of the writer.
 */
const CAPTURES_IN_THE_WRITER = resolve(
  MONOREPO_ROOT,
  'back',
  'tests',
  'fixtures',
  'runtime-channel',
)

/**
 * The directory of the captures that the contract names.
 */
function capturesRoot(): string {
  const named = process.env[CAPTURES_DIR_KEY]?.trim()

  if (named !== undefined && named !== '') {
    return isAbsolute(named) ? named : resolve(MONOREPO_ROOT, named)
  }

  return CAPTURES_IN_THE_WRITER
}

/**
 * The directory of a capture of the channel.
 */
export function captureDirectory(capture: string): string {
  const root = capturesRoot()
  const directory = join(root, capture)

  if (!existsSync(directory)) {
    throw new Error(
      `the capture '${capture}' is not in ${root}: the captures live in the package of the writer of the backend, and the variable ${CAPTURES_DIR_KEY} names another directory`,
    )
  }

  return directory
}
