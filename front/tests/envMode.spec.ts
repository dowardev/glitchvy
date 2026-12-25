// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect } from 'vitest'
import { spawnSync } from 'node:child_process'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

import { resolveCliMode } from '../config/envMode'

/**
 * The mode of the command line (GitHub issue #62).
 */
describe('the mode of the command line', () => {
  it('reads the mode in both forms and rejects a mode that names nothing', () => {
    const spaced = resolveCliMode(['node', 'dev-ports.ts', '--mode', 'production'])
    const equal = resolveCliMode(['node', 'dev-ports.ts', '--mode=production'])

    expect(spaced.mode).toBe('production')
    expect(equal.mode).toBe('production')
    expect(resolveCliMode(['node', 'dev-ports.ts']).mode).toBe('development')
    expect(resolveCliMode(['node', 'dev-ports.ts', '--mode', 'local']).rejected).toBe('local')
  })

  it('the script reports it instead of resolving another mode', () => {
    const frontDir = resolve(dirname(fileURLToPath(import.meta.url)), '..')
    const result = spawnSync('node', ['scripts/dev-ports.ts', '--mode', 'local'], {
      cwd: frontDir,
      encoding: 'utf8',
    })

    expect(result.status).toBe(1)
    expect(result.stderr).toContain('is not a mode')
  })
})
