// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { mkdtempSync, mkdirSync, writeFileSync, rmSync, readFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

import { portReport, resolveDevPorts } from '../config/devPorts'
import type { BackendPublication } from '../config/devRuntime'

/**
 * The chain of the ports (GitHub issue #62).
 *
 * The tests point the resolution at a directory of fixtures instead of the
 * env files of the machine, so the chain is checked the same way on every
 * machine, with the files the test writes.
 */
describe('the ports of the development', () => {
  let repoRoot: string
  let frontDir: string
  let backDir: string

  beforeEach(() => {
    repoRoot = mkdtempSync(join(tmpdir(), 'glitchvy-ports-'))
    frontDir = join(repoRoot, 'front')
    backDir = join(repoRoot, 'back')

    mkdirSync(frontDir)
    mkdirSync(backDir)
  })

  afterEach(() => {
    rmSync(repoRoot, { recursive: true, force: true })
  })

  function writeEnv(dir: string, name: string, content: string): void {
    writeFileSync(join(dir, name), content)
  }

  function resolve(
    shell: Record<string, string | undefined> = {},
    argv: string[] = [],
  ) {
    return resolveDevPorts({
      repoRoot,
      frontDir,
      backDir,
      frontMode: 'development',
      backMode: 'development',
      shell,
      argv,
    })
  }

  it('lets the file of the mode decide the port of the frontend', () => {
    writeEnv(frontDir, '.env.development', 'FRONT_PORT=5174\n')

    const resolved = resolve()

    expect(resolved.front.resolution.port).toBe(5174)
    expect(resolved.front.resolution.source).toBe('mode-file')
  })

  it('lets the shell override the file of the mode', () => {
    writeEnv(frontDir, '.env.development', 'FRONT_PORT=5174\n')

    const resolved = resolve({ FRONT_PORT: '5180' })

    expect(resolved.front.resolution.port).toBe(5180)
    expect(resolved.front.resolution.source).toBe('shell')
  })

  it('never lets the generic file nor the local variants decide the frontend port', () => {
    writeEnv(frontDir, '.env', 'FRONT_PORT=6000\n')
    writeEnv(frontDir, '.env.local', 'FRONT_PORT=6001\n')
    writeEnv(frontDir, '.env.development.local', 'FRONT_PORT=6002\n')

    const resolved = resolve()

    expect(resolved.front.resolution.port).toBe(8100)
    expect(resolved.front.resolution.source).toBe('default')

    const ignored = resolved.ignored.filter((entry) => entry.name === 'FRONT_PORT')

    expect(ignored).toHaveLength(3)
    expect(ignored.map((entry) => entry.file)).toEqual([
      'front/.env',
      'front/.env.local',
      'front/.env.development.local',
    ])
  })

  it('reports every name of the model of the ports that a file holds', () => {
    writeEnv(frontDir, '.env', 'SERVER_PORT=6200\nBACK_PORT=6100\n')
    writeEnv(backDir, '.env', 'FRONT_PORT=6000\n')

    const resolved = resolve()

    // The name of the port of the backend in the shell: no file declares
    // it, so a file that holds it decides nothing.
    const backPort = resolved.ignored.filter((entry) => entry.name === 'BACK_PORT')

    expect(backPort.map((entry) => entry.file)).toEqual(['front/.env'])
    expect(backPort[0]?.reason).toBe(
      'the model of the ports owns it: only the shell declares the backend port',
    )

    // The port of the backend, declared in a file of the frontend: the
    // file of the mode of the backend holds nothing, so the default of
    // Laravel decides it.
    const serverPort = resolved.ignored.filter((entry) => entry.name === 'SERVER_PORT')

    expect(serverPort.map((entry) => entry.file)).toEqual(['front/.env'])
    expect(serverPort[0]?.reason).toBe(
      'the port of the backend is decided by the default of Laravel',
    )

    // The port of the frontend, declared in a file of the backend: the
    // file of the mode of the frontend holds nothing, so the default of
    // Ionic decides it.
    const frontPort = resolved.ignored.filter((entry) => entry.name === 'FRONT_PORT')

    expect(frontPort.map((entry) => entry.file)).toEqual(['back/.env'])
    expect(frontPort[0]?.reason).toBe(
      'the port of the frontend is decided by the default of Ionic',
    )
  })

  it('names the file of the mode that decides the port', () => {
    writeEnv(frontDir, '.env.development', 'FRONT_PORT=8100\n')
    writeEnv(backDir, '.env.development', 'SERVER_PORT=8000\n')
    writeEnv(frontDir, '.env', 'FRONT_PORT=6000\nSERVER_PORT=6200\n')

    const resolved = resolve()

    const frontPort = resolved.ignored.filter((entry) => entry.name === 'FRONT_PORT')

    expect(frontPort.map((entry) => entry.file)).toEqual(['front/.env'])
    expect(frontPort[0]?.reason).toBe('the port is declared in front/.env.development')

    const serverPort = resolved.ignored.filter((entry) => entry.name === 'SERVER_PORT')

    expect(serverPort.map((entry) => entry.file)).toEqual(['front/.env'])
    expect(serverPort[0]?.reason).toBe('the port is declared in back/.env.development')
  })

  it('resolves the backend port with the chain of the issue', () => {
    writeEnv(backDir, '.env', 'SERVER_PORT=4100\n')
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    // The file of the mode decides.
    expect(resolve().back.resolution.port).toBe(4000)
    expect(resolve().back.resolution.source).toBe('mode-file')

    // The exported variable of Laravel beats the file of the mode.
    expect(resolve({ SERVER_PORT: '4200' }).back.resolution.port).toBe(4200)

    // BACK_PORT beats the exported variable.
    expect(
      resolve({ BACK_PORT: '4300', SERVER_PORT: '4200' }).back.resolution.port,
    ).toBe(4300)

    // Without a file of the mode, the generic file decides nothing
    // (GitHub issue #63): the default of Laravel decides.
    rmSync(join(backDir, '.env.development'))
    expect(resolve().back.resolution.port).toBe(8000)
    expect(resolve().back.resolution.source).toBe('default')

    // The declaration of the generic file is reported as ignored.
    const ignored = resolve().ignored.filter((entry) => entry.name === 'SERVER_PORT')

    expect(ignored.map((entry) => entry.file)).toContain('back/.env')

    // Without any file, the default of Laravel decides.
    rmSync(join(backDir, '.env'))
    expect(resolve().back.resolution.port).toBe(8000)
    expect(resolve().back.resolution.source).toBe('default')
  })

  it('points the proxy at the port that the backend takes when a generic file declares another one', () => {
    // The generic file declares a port that the backend ignores, because
    // the file of the mode is the file that decides on that side too
    // (GitHub issue #63). The proxy follows the same port that the API
    // takes, so the two of them never disagree.
    writeEnv(backDir, '.env', 'SERVER_PORT=4100\n')

    const resolved = resolve()

    expect(resolved.back.resolution.port).toBe(8000)
    expect(resolved.back.resolution.source).toBe('default')
    expect(resolved.proxy.target).toBe('http://localhost:8000')
    expect(resolved.proxy.source).toBe('resolved-backend-port')

    const ignored = resolved.ignored.filter((entry) => entry.name === 'SERVER_PORT')

    expect(ignored.map((entry) => entry.file)).toContain('back/.env')
  })

  it('lets an invalid value decide nothing', () => {
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    const resolved = resolve({ BACK_PORT: 'not-a-port' })

    expect(resolved.back.resolution.port).toBe(4000)
    expect(resolved.back.resolution.source).toBe('mode-file')
    expect(resolved.back.rejected[0]?.name).toBe('BACK_PORT')
    expect(resolved.back.rejected[0]?.reason).toBe('it is not a port')
  })

  it('points the proxy at the resolved backend port', () => {
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    const resolved = resolve()

    expect(resolved.proxy.target).toBe('http://localhost:4000')
    expect(resolved.proxy.source).toBe('resolved-backend-port')
  })

  it('lets an explicit proxy target of the shell win', () => {
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    const resolved = resolve({ VITE_GLITCHVY_PROXY_TARGET: 'http://localhost:9999' })

    expect(resolved.proxy.target).toBe('http://localhost:9999')
    expect(resolved.proxy.source).toBe('shell')
  })

  it('reports a proxy target declared in a file as ignored', () => {
    writeEnv(frontDir, '.env.development', 'VITE_GLITCHVY_PROXY_TARGET=http://localhost:8005\n')

    const resolved = resolve()

    expect(resolved.proxy.target).toBe('http://localhost:8000')

    const ignored = resolved.ignored.filter(
      (entry) => entry.name === 'VITE_GLITCHVY_PROXY_TARGET',
    )

    expect(ignored).toHaveLength(1)
    expect(ignored[0]?.file).toBe('front/.env.development')
  })

  it('lets the option of the command line win over the shell', () => {
    const resolved = resolve({ FRONT_PORT: '9000' }, ['vite', '--port=8105'])

    expect(resolved.front.resolution.port).toBe(8105)
    expect(resolved.front.resolution.source).toBe('option')
    expect(resolved.front.resolution.origin).toBe('the --port option of the command line')
  })

  it('lets the option of the command line win over the file of the mode', () => {
    writeEnv(frontDir, '.env.development', 'FRONT_PORT=5174\n')

    const resolved = resolve({}, ['vite', '--port=8105'])

    expect(resolved.front.resolution.port).toBe(8105)
    expect(resolved.front.resolution.source).toBe('option')
  })

  it('reports the declaration that the option of the command line displaces', () => {
    const resolved = resolve({ FRONT_PORT: '9000' }, ['vite', '--port=8105'])

    const displaced = resolved.front.rejected

    expect(displaced).toHaveLength(1)
    expect(displaced[0]?.name).toBe('FRONT_PORT')
    expect(displaced[0]?.value).toBe('9000')
    expect(displaced[0]?.file).toBe('the shell')
    expect(displaced[0]?.reason).toBe(
      'the --port option of the command line (8105) decides the port',
    )
  })

  it('reports the file of the mode that the option of the command line displaces', () => {
    writeEnv(frontDir, '.env.development', 'FRONT_PORT=5174\n')

    const resolved = resolve({}, ['vite', '--port=8105'])

    expect(resolved.front.rejected[0]?.file).toBe('front/.env.development')
    expect(resolved.front.rejected[0]?.value).toBe('5174')
  })

  it('lets an invalid option of the command line decide nothing', () => {
    const resolved = resolve({ FRONT_PORT: '9000' }, ['vite', '--port=not-a-port'])

    expect(resolved.front.resolution.port).toBe(9000)
    expect(resolved.front.resolution.source).toBe('shell')
    expect(resolved.front.rejected[0]?.name).toBe('--port')
    expect(resolved.front.rejected[0]?.file).toBe('the command line')
    expect(resolved.front.rejected[0]?.reason).toBe('it is not a port')
  })

  it('displaces no declaration when the option agrees with it', () => {
    const resolved = resolve({ FRONT_PORT: '9000' }, ['vite', '--port=9000'])

    expect(resolved.front.resolution.port).toBe(9000)
    expect(resolved.front.resolution.source).toBe('shell')
    expect(resolved.front.rejected).toHaveLength(0)
  })

  it('names the option of the command line as the origin when it decides alone', () => {
    const resolved = resolve({}, ['vite', '--port=8100'])

    expect(resolved.front.resolution.port).toBe(8100)
    expect(resolved.front.resolution.source).toBe('option')
    expect(resolved.front.resolution.origin).toBe('the --port option of the command line')
    expect(resolved.front.rejected).toHaveLength(0)
  })

  it('reports the option of the command line and the declaration it displaces', () => {
    const resolved = resolve({ FRONT_PORT: '9000' }, ['vite', '--port=8105'])
    const lines = portReport({
      front: resolved.front,
      back: resolved.back,
      proxy: resolved.proxy,
      ignored: resolved.ignored,
    })

    expect(
      lines.some((line) => line.includes('the frontend port is 8105')),
    ).toBe(true)
    expect(
      lines.some((line) =>
        line.includes('origin: the --port option of the command line'),
      ),
    ).toBe(true)
    expect(
      lines.some((line) =>
        line.includes(
          'the declaration of FRONT_PORT in the shell ("9000") is ignored: the --port option of the command line (8105) decides the port.',
        ),
      ),
    ).toBe(true)
  })

  it('reports the ports, their origins and the ignored declarations', () => {
    writeEnv(frontDir, '.env.local', 'FRONT_PORT=6001\n')
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    const resolved = resolve()
    const lines = portReport({
      front: resolved.front,
      back: resolved.back,
      proxy: resolved.proxy,
      ignored: resolved.ignored,
    })

    expect(lines.some((line) => line.includes('the frontend port is 8100'))).toBe(true)
    expect(lines.some((line) => line.includes('the backend port is 4000'))).toBe(true)
    expect(lines.some((line) => line.includes('the proxy targets http://localhost:4000'))).toBe(
      true,
    )
    expect(lines.some((line) => line.includes('front/.env.local'))).toBe(true)
  })

  it('reports a declaration that is invalid as rejected', () => {
    writeEnv(frontDir, '.env.development', 'FRONT_PORT=not-a-port\n')

    const resolved = resolve()

    expect(resolved.front.rejected).toHaveLength(1)
    expect(resolved.front.rejected[0]?.name).toBe('FRONT_PORT')
    expect(resolved.front.rejected[0]?.file).toBe('front/.env.development')
    expect(resolved.front.rejected[0]?.reason).toBe('it is not a port')
  })
})

/**
 * The publication of the running backend (GitHub issue #62).
 *
 * The backend can be started with a mode or a port that only its own
 * command line names, so the two sides of the monorepo share the values
 * it really uses through the runtime channel.
 */
describe('the publication of the running backend', () => {
  let repoRoot: string
  let frontDir: string
  let backDir: string

  const publication = (mode: string, port: number): BackendPublication => ({
    mode,
    port,
    pid: process.pid,
    startedAt: '2026-12-07T00:00:00+00:00',
  })

  beforeEach(() => {
    repoRoot = mkdtempSync(join(tmpdir(), 'glitchvy-publication-'))
    frontDir = join(repoRoot, 'front')
    backDir = join(repoRoot, 'back')

    mkdirSync(frontDir)
    mkdirSync(backDir)
  })

  afterEach(() => {
    rmSync(repoRoot, { recursive: true, force: true })
  })

  function writeEnv(dir: string, name: string, content: string): void {
    writeFileSync(join(dir, name), content)
  }

  function resolve(
    shell: Record<string, string | undefined> = {},
    backendPublication: BackendPublication | null = null,
  ) {
    return resolveDevPorts({
      repoRoot,
      frontDir,
      backDir,
      frontMode: 'development',
      backMode: 'development',
      shell,
      backendPublication,
    })
  }

  it('decides the backend port, and the shell cannot move it', () => {
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    const resolved = resolve({ BACK_PORT: '4300' }, publication('development', 8005))

    expect(resolved.back.resolution.port).toBe(8005)
    expect(resolved.back.resolution.source).toBe('published-backend')
    expect(resolved.proxy.target).toBe('http://localhost:8005')
  })

  it('names the file of the mode that the publication names', () => {
    writeEnv(backDir, '.env.production', 'SERVER_PORT=4000\n')
    writeEnv(backDir, '.env.local', 'SERVER_PORT=9998\n')
    writeEnv(backDir, '.env.production.local', 'SERVER_PORT=9999\n')

    const resolved = resolve({}, publication('production', 8005))

    const ignored = resolved.ignored.filter((entry) => entry.name === 'SERVER_PORT')

    expect(ignored.map((entry) => entry.file)).toEqual([
      'back/.env.local',
      'back/.env.production.local',
    ])
  })

  it('keeps the port of the model when there is no publication', () => {
    writeEnv(backDir, '.env.development', 'SERVER_PORT=4000\n')

    const resolved = resolve()

    expect(resolved.back.resolution.port).toBe(4000)
    expect(resolved.back.resolution.source).toBe('mode-file')
  })
})

/**
 * The template of the mode of the frontend (GitHub issue #62).
 *
 * The template is the file a developer copies to the env file of the mode.
 * It declares no port: the default of the model decides it, and a template
 * that declares the port hides that origin behind a declaration that only
 * repeats the default. The template names the knob (commented) and the
 * origin of the default, the way the model names it. The name of the
 * template is assembled by parts, because a real env file is a secret and
 * the tools of the repository have to keep both apart.
 */
describe('the template of the mode of the frontend', () => {
  const TEMPLATE_NAME = ['.', 'env', '.development', '.example'].join('')

  it('declares no port and names the default that decides it', () => {
    const frontRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
    const template = readFileSync(join(frontRoot, TEMPLATE_NAME), 'utf8')

    expect(template).not.toMatch(/^FRONT_PORT=/m)
    expect(template).toContain('# FRONT_PORT=8100')
    expect(template).toContain('the default of Ionic (8100)')
    expect(template).not.toContain('the default of Vite')
  })
})
