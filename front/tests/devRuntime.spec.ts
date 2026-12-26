// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import { mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join } from 'node:path'

import {
  BACKEND_PUBLICATION_FILE,
  FRONTEND_PUBLICATION_FILE,
  publishFrontendPublication,
  readBackendPublication,
  readFrontendPublication,
  runtimeDir,
} from '../config/devRuntime'
import * as devRuntime from '../config/devRuntime'

/**
 * The runtime channel of the development servers (GitHub issue #62).
 *
 * The channel carries what a command line of a server decides: the mode
 * of the backend and the port that a dev server really took. The other
 * side of the monorepo cannot see those values any other way.
 *
 * The tests point the channel at a directory of fixtures, so they never
 * read the publication of a run of the machine.
 */
describe('the runtime channel of the development servers', () => {
  let repoRoot: string

  beforeEach(() => {
    repoRoot = mkdtempSync(join(tmpdir(), 'glitchvy-runtime-'))
  })

  afterEach(() => {
    rmSync(repoRoot, { recursive: true, force: true })
  })

  function publicationFile(name: string): string {
    return join(repoRoot, '.dev-runtime', name)
  }

  function rewritePublication(name: string, payload: Record<string, unknown>): void {
    writeFileSync(publicationFile(name), JSON.stringify(payload))
  }

  /**
   * The publication of the backend, written the way the backend writes it
   * (back/bootstrap/env-runtime.php): the frontend only reads it, so the
   * test writes the same protocol instead of using a second writer.
   */
  function writeBackendPublication(payload: Record<string, unknown>): string {
    const file = publicationFile(BACKEND_PUBLICATION_FILE)

    mkdirSync(dirname(file), { recursive: true })
    writeFileSync(file, `${JSON.stringify(payload)}\n`)

    return file
  }

  it('reads the mode and the port that the backend published', () => {
    const file = writeBackendPublication({
      mode: 'production',
      port: 8005,
      pid: process.pid,
      startedAt: '2026-12-07T00:00:00+00:00',
    })

    expect(file).toBe(publicationFile(BACKEND_PUBLICATION_FILE))

    const publication = readBackendPublication({ repoRoot })

    expect(publication?.mode).toBe('production')
    expect(publication?.port).toBe(8005)
    expect(publication?.pid).toBe(process.pid)
  })

  it('has a single writer for the publication of the backend', () => {
    // The backend publishes from PHP: the frontend only reads the file, so
    // a second writer here would be a second implementation of the same
    // protocol.
    expect('publishBackendPublication' in devRuntime).toBe(false)
  })

  it('publishes the port that the dev server really took', () => {
    publishFrontendPublication({ repoRoot, port: 8105, host: 'localhost' })

    const publication = readFrontendPublication({ repoRoot })

    expect(publication?.port).toBe(8105)
    expect(publication?.host).toBe('localhost')
  })

  it('ignores a publication of a process that is not alive', () => {
    writeBackendPublication({ mode: 'development', port: 8005, pid: process.pid })

    rewritePublication(BACKEND_PUBLICATION_FILE, {
      mode: 'development',
      port: 8005,
      pid: 2147483647,
      startedAt: '2026-12-07T00:00:00+00:00',
    })

    // A file left behind by a server that died decides nothing.
    expect(readBackendPublication({ repoRoot })).toBeUndefined()
    expect(readFrontendPublication({ repoRoot })).toBeUndefined()
  })

  it('ignores a publication with a value that is not a port', () => {
    writeBackendPublication({ mode: 'development', port: 8005, pid: process.pid })

    rewritePublication(BACKEND_PUBLICATION_FILE, {
      mode: 'development',
      port: 0,
      pid: process.pid,
    })

    expect(readBackendPublication({ repoRoot })).toBeUndefined()
  })

  it('ignores a publication without a mode', () => {
    writeBackendPublication({ mode: 'development', port: 8005, pid: process.pid })

    rewritePublication(BACKEND_PUBLICATION_FILE, {
      port: 8005,
      pid: process.pid,
    })

    expect(readBackendPublication({ repoRoot })).toBeUndefined()
  })

  it('ignores a file that is not a publication', () => {
    publishFrontendPublication({ repoRoot, port: 8105, host: 'localhost' })

    writeFileSync(publicationFile(FRONTEND_PUBLICATION_FILE), 'not json')

    expect(readFrontendPublication({ repoRoot })).toBeUndefined()
  })

  it('keeps the channel in the directory that the shell names', () => {
    expect(runtimeDir({ repoRoot })).toBe(join(repoRoot, '.dev-runtime'))

    expect(
      runtimeDir({ repoRoot, shell: { GLITCHVY_RUNTIME_DIR: 'runtime-of-the-test' } }),
    ).toBe(join(repoRoot, 'runtime-of-the-test'))

    expect(
      runtimeDir({ repoRoot, shell: { GLITCHVY_RUNTIME_DIR: '/tmp/runtime-of-the-test' } }),
    ).toBe('/tmp/runtime-of-the-test')
  })

  it('writes the publication of the frontend in the directory of the channel', () => {
    const file = publishFrontendPublication({ repoRoot, port: 8105, host: 'localhost' })

    expect(file).toBe(publicationFile(FRONTEND_PUBLICATION_FILE))

    const payload = JSON.parse(readFileSync(file, 'utf8'))

    expect(payload.port).toBe(8105)
    expect(payload.host).toBe('localhost')
    expect(payload.pid).toBe(process.pid)
  })
})
