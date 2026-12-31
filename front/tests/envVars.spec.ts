// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect } from 'vitest'
import { mkdtempSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

import {
  envVarReport,
  envVarValue,
  PORT_OWNED_VARIABLES,
  publishFrontendEnv,
  resolveFrontendEnv,
} from '../config/envVars'
import {
  BACK_PORT_KEY,
  FRONT_PORT_KEY,
  PROXY_TARGET_KEY,
  SERVER_PORT_KEY,
} from '../config/devPorts'

/**
 * The variables of the frontend (GitHub issue #63).
 *
 * The file of the mode decides the variables that reach the application.
 * The generic file and the local variants never decide: every declaration
 * they hold is reported as ignored, and the report never prints a value.
 */
describe('the variables of the frontend', () => {
  const makeDir = (): string => mkdtempSync(join(tmpdir(), 'glitchvy-front-env-'))

  const write = (dir: string, name: string, body: string): void => {
    writeFileSync(join(dir, name), body)
  }

  it('resolves the variables of the file of the mode', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\nVITE_OTHER=value\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      expect(envVarValue(resolved.vars, 'VITE_GLITCHVY_API_URL')).toBe('/api')
      expect(envVarValue(resolved.vars, 'VITE_OTHER')).toBe('value')
      expect(resolved.vars.find((entry) => entry.name === 'VITE_OTHER')?.source).toBe(
        'mode-file',
      )
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('keeps out the variables that do not reach the application', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'FRONT_PORT=8100\nVITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      // The port is resolved and reported by the model of the ports.
      expect(envVarValue(resolved.vars, 'FRONT_PORT')).toBeUndefined()
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('lets the shell win over the file of the mode', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: { VITE_GLITCHVY_API_URL: 'https://api.example.test' },
      })

      const declared = resolved.vars.find((entry) => entry.name === 'VITE_GLITCHVY_API_URL')

      expect(declared?.value).toBe('https://api.example.test')
      expect(declared?.source).toBe('shell')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('treats an empty value of the shell as absent', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: { VITE_GLITCHVY_API_URL: '  ' },
      })

      expect(envVarValue(resolved.vars, 'VITE_GLITCHVY_API_URL')).toBe('/api')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('never decides with the generic file and reports its declarations', () => {
    const dir = makeDir()

    try {
      write(dir, '.env', 'VITE_GLITCHVY_API_URL=https://generic.example.test\n')
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      // The file of the mode decides: the value of the generic file never
      // reaches the application.
      expect(envVarValue(resolved.vars, 'VITE_GLITCHVY_API_URL')).toBe('/api')

      const ignored = resolved.ignored.filter(
        (entry) => entry.name === 'VITE_GLITCHVY_API_URL',
      )

      expect(ignored).toHaveLength(1)
      expect(ignored[0]?.file).toContain('.env')
      expect(ignored[0]?.reason).toContain('declares it with another value')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('never decides with the local variants and reports their declarations', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.local', 'VITE_ONLY_LOCAL=yes\n')
      write(dir, '.env.development.local', 'VITE_ONLY_MODE_LOCAL=yes\n')
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      const names = resolved.ignored.map((entry) => entry.name)

      expect(names).toContain('VITE_ONLY_LOCAL')
      expect(names).toContain('VITE_ONLY_MODE_LOCAL')

      // The declaration of a local variant never reaches the application.
      expect(envVarValue(resolved.vars, 'VITE_ONLY_LOCAL')).toBeUndefined()
      expect(envVarValue(resolved.vars, 'VITE_ONLY_MODE_LOCAL')).toBeUndefined()
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('reports a declaration that the file of the mode does not hold', () => {
    const dir = makeDir()

    try {
      write(dir, '.env', 'VITE_ONLY_GENERIC=yes\n')
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      const ignored = resolved.ignored.find((entry) => entry.name === 'VITE_ONLY_GENERIC')

      expect(ignored?.reason).toContain('does not declare it')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('does not report a declaration that the file of the mode holds with the same value', () => {
    const dir = makeDir()

    try {
      write(dir, '.env', 'VITE_SAME=value\n')
      write(dir, '.env.development', 'VITE_SAME=value\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      expect(resolved.ignored.filter((entry) => entry.name === 'VITE_SAME')).toHaveLength(0)
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('does not repeat the names that the model of the ports names', () => {
    const dir = makeDir()

    try {
      write(dir, '.env', 'FRONT_PORT=9000\nVITE_GLITCHVY_PROXY_TARGET=http://localhost:9001\n')
      write(dir, '.env.development', 'FRONT_PORT=8100\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      // The port report prints those declarations with their value: the
      // report of the variables does not repeat them.
      expect(resolved.ignored).toHaveLength(0)
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('knows the same names of the ports as the model of the ports', () => {
    // The two models read the same files: a name that only one of them
    // knows is a declaration that no report names.
    expect([...PORT_OWNED_VARIABLES]).toEqual([
      FRONT_PORT_KEY,
      BACK_PORT_KEY,
      SERVER_PORT_KEY,
      PROXY_TARGET_KEY,
    ])
  })

  it('never resolves the names that the model of the ports owns', () => {
    const dir = makeDir()

    try {
      write(
        dir,
        '.env.development',
        'VITE_GLITCHVY_PROXY_TARGET=http://localhost:9001\nVITE_OTHER=value\n',
      )

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: { VITE_GLITCHVY_PROXY_TARGET: 'http://localhost:9002' },
      })

      // The model of the ports resolves the target of the proxy.
      expect(envVarValue(resolved.vars, 'VITE_GLITCHVY_PROXY_TARGET')).toBeUndefined()
      expect(envVarValue(resolved.vars, 'VITE_OTHER')).toBe('value')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('never prints the value of an ignored declaration', () => {
    const dir = makeDir()

    try {
      write(dir, '.env', 'VITE_SECRET=super-secret\n')
      write(dir, '.env.development', 'VITE_GLITCHVY_API_URL=/api\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      const lines = envVarReport(resolved.ignored)

      expect(lines.join('\n')).toContain('VITE_SECRET')
      expect(lines.join('\n')).not.toContain('super-secret')
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('publishes the variables of the file of the mode in the environment', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'VITE_PUBLISHED=yes\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: {},
      })

      delete process.env.VITE_PUBLISHED

      publishFrontendEnv(resolved.vars)

      expect(process.env.VITE_PUBLISHED).toBe('yes')

      delete process.env.VITE_PUBLISHED
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('keeps the value of the shell when it publishes the variables', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'VITE_PUBLISHED=from-file\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: { VITE_PUBLISHED: 'from-shell' },
      })

      process.env.VITE_PUBLISHED = 'from-shell'

      publishFrontendEnv(resolved.vars)

      expect(process.env.VITE_PUBLISHED).toBe('from-shell')

      delete process.env.VITE_PUBLISHED
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })

  it('publishes the value of the file of the mode when the shell only holds spaces', () => {
    const dir = makeDir()

    try {
      write(dir, '.env.development', 'VITE_PUBLISHED=from-file\n')

      const resolved = resolveFrontendEnv({
        dir,
        mode: 'development',
        shell: { VITE_PUBLISHED: '  ' },
      })

      // A shell value that only holds spaces counts as absent.
      process.env.VITE_PUBLISHED = '  '

      publishFrontendEnv(resolved.vars)

      expect(process.env.VITE_PUBLISHED).toBe('from-file')

      delete process.env.VITE_PUBLISHED
    } finally {
      rmSync(dir, { recursive: true, force: true })
    }
  })
})
