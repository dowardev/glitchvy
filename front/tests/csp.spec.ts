// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect } from 'vitest'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

import { CSP_CONNECT_SRC_VARIABLE, contentSecurityPolicy, cspSourceList } from '../config/csp'
import { envVarValue, resolveFrontendEnv } from '../config/envVars'

/**
 * The Content Security Policy of the build (GitHub issue #82).
 *
 * The `connect-src` of the policy holds a list of CSP sources, and the
 * quotes of a keyword are part of that source: `self` is not a source,
 * `'self'` is. The declaration of the file of the mode holds the sources
 * with the syntax of a CSP, so the header that the build produces has to
 * name the same sources the declaration names.
 */
describe('the content security policy of the build', () => {
  const makeDir = (): string => mkdtempSync(join(tmpdir(), 'glitchvy-csp-'))

  const write = (dir: string, name: string, body: string): void => {
    writeFileSync(join(dir, name), body)
  }

  const declared = (dir: string, body: string): string | undefined => {
    write(dir, '.env.production', body)

    const resolved = resolveFrontendEnv({ dir, mode: 'production', shell: {} })

    return envVarValue(resolved.vars, CSP_CONNECT_SRC_VARIABLE)
  }

  const header = (connectSrc: string): string => {
    const plugin = contentSecurityPolicy(connectSrc)
    const result = plugin.transformIndexHtml('<html></html>')

    return result.tags[0]?.attrs.content ?? ''
  }

  it('keeps the quotes of the sources that the file of the mode declares', () => {
    const dir = makeDir()

    try {
      const value = declared(dir, "VITE_GLITCHVY_CSP_CONNECT_SRC='self' https://errors.dowar.xyz\n")

      expect(value).toBe("'self' https://errors.dowar.xyz")
      expect(header(value ?? '')).toContain("connect-src 'self' https://errors.dowar.xyz")
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('keeps the quotes of a source list that the declaration wraps in quotes', () => {
    const dir = makeDir()

    try {
      const value = declared(
        dir,
        'VITE_GLITCHVY_CSP_CONNECT_SRC="\'self\' https://errors.dowar.xyz"\n',
      )

      expect(header(value ?? '')).toContain("connect-src 'self' https://errors.dowar.xyz")
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('quotes a keyword that the declaration names without quotes', () => {
    const dir = makeDir()

    try {
      const value = declared(dir, 'VITE_GLITCHVY_CSP_CONNECT_SRC=self\n')

      expect(header(value ?? '')).toContain("connect-src 'self'")
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('names the self of the policy when no source is declared', () => {
    expect(header('')).toContain("connect-src 'self'")
  })

  it('names a source of the list without touching the ones that are quoted', () => {
    expect(cspSourceList("'self' https://errors.dowar.xyz")).toEqual([
      "'self'",
      'https://errors.dowar.xyz',
    ])
  })

  it('keeps the semantics of dotenv for the variables that are not a policy', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.production', "VITE_OTHER='quoted'\n")

      const resolved = resolveFrontendEnv({ dir, mode: 'production', shell: {} })

      expect(envVarValue(resolved.vars, 'VITE_OTHER')).toBe('quoted')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })
})
