import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { mkdtempSync, writeFileSync, rmSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'

import {
  ionicPortDecision,
  ionicPortReport,
  isPortAvailable,
  probePort,
  serveBefore,
} from '../config/ionicServeBefore'

describe('the port of the Ionic CLI', () => {
  let dir: string
  let modeFile: string

  beforeEach(() => {
    dir = mkdtempSync(join(tmpdir(), 'glitchvy-ionic-'))
    modeFile = join(dir, '.env.development')
  })

  afterEach(() => {
    rmSync(dir, { recursive: true, force: true })
  })

  it('leaves the port to the CLI when the command line names one', () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')

    const decision = ionicPortDecision({
      shell: {},
      modeFile,
      argv: ['ionic', 'serve', '--port=8400'],
    })

    expect(decision.port).toBe(8400)
    expect(decision.source).toBe('option')
    expect(decision.origin).toBe('the --port option of the command line')
    expect(decision.applied).toBe(false)
    expect(decision.rejected).toEqual([])
  })

  it('takes the port of the shell when the command line names none', () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')

    const decision = ionicPortDecision({
      shell: { FRONT_PORT: '8400' },
      modeFile,
      argv: ['ionic', 'serve'],
    })

    expect(decision.port).toBe(8400)
    expect(decision.source).toBe('shell')
    expect(decision.origin).toBe('FRONT_PORT in the shell')
    expect(decision.applied).toBe(true)
    expect(decision.rejected).toEqual([])
  })

  it('takes the port of the env file of the mode when nothing else declares one', () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')

    const decision = ionicPortDecision({
      shell: {},
      modeFile,
      argv: ['ionic', 'serve'],
    })

    expect(decision.port).toBe(8300)
    expect(decision.source).toBe('mode-file')
    expect(decision.origin).toBe(modeFile)
    expect(decision.applied).toBe(true)
  })

  it('takes the default of Ionic when nothing declares a port', () => {
    const decision = ionicPortDecision({
      shell: {},
      modeFile,
      argv: ['ionic', 'serve'],
    })

    expect(decision.port).toBe(8100)
    expect(decision.source).toBe('default')
    expect(decision.origin).toBe('the default of Ionic')
    expect(decision.applied).toBe(true)
  })

  it('rejects an invalid port of the command line and keeps the port of the model', () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')

    const decision = ionicPortDecision({
      shell: {},
      modeFile,
      argv: ['ionic', 'serve', '--port=not-a-port'],
    })

    expect(decision.port).toBe(8300)
    expect(decision.source).toBe('mode-file')
    expect(decision.applied).toBe(true)
    expect(decision.rejected).toEqual([
      {
        name: '--port',
        value: 'not-a-port',
        file: 'the command line',
        reason: 'it is not a port',
      },
    ])
  })

  it('reports the port and the declarations that did not decide', () => {
    const decision = ionicPortDecision({
      shell: {},
      modeFile,
      argv: ['ionic', 'serve', '--port=not-a-port'],
    })

    expect(ionicPortReport(decision)).toEqual([
      'frontend-port: the frontend port is 8100 (origin: the default of Ionic).',
      'dev-port: the declaration of --port in the command line ("not-a-port") is ignored: it is not a port.',
    ])
  })

  it('gives the port of the model to the CLI', async () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')
    const serve = { port: 8100 }

    await serveBefore(
      { serve, argv: ['ionic', 'serve'], env: {} },
      { modeFile, probePort: async () => 'free' },
    )

    expect(serve.port).toBe(8300)
  })

  it('does not touch the port of the CLI when the command line names one', async () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')
    const serve = { port: 8400 }

    await serveBefore(
      { serve, argv: ['ionic', 'serve', '--port=8400'], env: {} },
      { modeFile, probePort: async () => 'free' },
    )

    expect(serve.port).toBe(8400)
  })

  it('refuses to start when the port of the model is taken', async () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')
    const serve = { port: 8100 }

    await expect(
      serveBefore(
        { serve, argv: ['ionic', 'serve'], env: {} },
        { modeFile, probePort: async () => 'in-use' },
      ),
    ).rejects.toThrow(/8300/)
  })

  it('refuses to start when the port of the command line is taken', async () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')
    const serve = { port: 8400 }

    await expect(
      serveBefore(
        { serve, argv: ['ionic', 'serve', '--port=8400'], env: {} },
        { modeFile, probePort: async () => 'in-use' },
      ),
    ).rejects.toThrow(/8400/)
  })

  it('names the option of the command line when its port is taken', async () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')
    const serve = { port: 8400 }

    await expect(
      serveBefore(
        { serve, argv: ['ionic', 'serve', '--port=8400'], env: {} },
        { modeFile, probePort: async () => 'in-use' },
      ),
    ).rejects.toThrow(/--port option of the command line/)
  })

  it('names the privileges when the port cannot be bound by this user', async () => {
    writeFileSync(modeFile, 'FRONT_PORT=8300\n')
    const serve = { port: 8100 }

    await expect(
      serveBefore(
        { serve, argv: ['ionic', 'serve'], env: {} },
        { modeFile, probePort: async () => 'not-permitted' },
      ),
    ).rejects.toThrow(/elevated privileges/)
  })

  it('knows that a port is taken', async () => {
    const { createServer } = await import('node:net')
    const server = createServer()

    await new Promise<void>((resolve) => server.listen(0, 'localhost', resolve))
    const address = server.address()
    const port = typeof address === 'object' && address !== null ? address.port : 0

    expect(await probePort(port)).toBe('in-use')
    expect(await isPortAvailable(port)).toBe(false)

    await new Promise<void>((resolve) => server.close(() => resolve()))
  })

  it('knows that a free port is free', async () => {
    const { createServer } = await import('node:net')
    const server = createServer()

    await new Promise<void>((resolve) => server.listen(0, 'localhost', resolve))
    const address = server.address()
    const port = typeof address === 'object' && address !== null ? address.port : 0

    await new Promise<void>((resolve) => server.close(() => resolve()))

    expect(await probePort(port)).toBe('free')
  })
})
