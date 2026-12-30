// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect } from 'vitest'
import { spawnSync } from 'node:child_process'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

import { backendEnvMode, resolveCliMode } from '../config/envMode'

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

/**
 * The mode of the backend (GitHub issue #62).
 */
describe('the mode of the backend', () => {
  it('reads the mode of the generic file when nothing else names it', () => {
    const backDir = mkdtempSync(join(tmpdir(), 'glitchvy-back-'))

    try {
      writeFileSync(join(backDir, '.env'), 'APP_ENV=production\n')

      // The generic file is the file that Laravel always loads, so the
      // mode it declares is the mode the API really runs in, and the
      // frontend follows it: the proxy points at the port that API uses.
      expect(backendEnvMode({ backDir })).toBe('production')

      // The shell overrides it for one run, like every other source.
      expect(backendEnvMode({ appEnv: 'staging', backDir })).toBe('staging')
    } finally {
      rmSync(backDir, { recursive: true, force: true })
    }
  })
})
