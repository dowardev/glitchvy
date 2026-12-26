// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import {
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { dirname, join, relative, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

import {
  BACKEND_PUBLICATION_FILE,
  FRONTEND_PUBLICATION_FILE,
  publishFrontendPublication,
  readBackendPublication,
  readFrontendPublication,
  runtimeDir,
} from '../config/devRuntime'
import * as devRuntime from '../config/devRuntime'

import { captureDirectory } from './runtimeCaptures'

/**
 * The runtime channel of the development servers (GitHub issue #62).
 *
 * The channel carries what a command line of a server decides: the mode
 * of the backend and the port that a dev server really took. The other
 * side of the monorepo cannot see those values any other way.
 *
 * The tests of the frontend never write the publication of the backend:
 * they read the captures of the writer of the backend, so the protocol of
 * that file has a single implementation.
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

  it('reads the mode and the port that the backend published', () => {
    const publication = readBackendPublication({
      repoRoot,
      shell: { GLITCHVY_RUNTIME_DIR: captureDirectory('live') },
    })

    expect(publication?.mode).toBe('development')
    expect(publication?.port).toBe(8321)
  })

  it('ignores a publication of a process that is not alive', () => {
    const publication = readBackendPublication({
      repoRoot,
      shell: { GLITCHVY_RUNTIME_DIR: captureDirectory('stale') },
    })

    // A file left behind by a server that died decides nothing.
    expect(publication).toBeUndefined()
  })

  it('ignores a publication with a value that is not a port', () => {
    const publication = readBackendPublication({
      repoRoot,
      shell: { GLITCHVY_RUNTIME_DIR: captureDirectory('invalid-port') },
    })

    expect(publication).toBeUndefined()
  })

  it('ignores a publication without a mode', () => {
    const publication = readBackendPublication({
      repoRoot,
      shell: { GLITCHVY_RUNTIME_DIR: captureDirectory('without-mode') },
    })

    expect(publication).toBeUndefined()
  })

  it('has a single writer for the publication of the backend', () => {
    // The backend publishes from PHP: the frontend only reads the file, so
    // a second writer here would be a second implementation of the same
    // protocol.
    expect('publishBackendPublication' in devRuntime).toBe(false)

    // And no source of the frontend writes that file: the only one that
    // names it is the module that reads it.
    expect(sourcesThatNameTheBackendPublication()).toEqual(['config/devRuntime.ts'])
  })

  it('publishes the port that the dev server really took', () => {
    publishFrontendPublication({ repoRoot, port: 8105, host: 'localhost' })

    const publication = readFrontendPublication({ repoRoot })

    expect(publication?.port).toBe(8105)
    expect(publication?.host).toBe('localhost')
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

/**
 * The sources of the frontend that name the publication of the backend.
 *
 * The backend owns the writer of that file, so the frontend only reads it:
 * the only source of the package that names it is the module that reads
 * it.
 *
 * The scan looks for the name of the constant and for its value, so a
 * second writer is seen whether it imports the constant or writes the
 * path of the file by hand. It walks the whole package of production: the
 * sources of the root of the package are production sources too.
 */
function sourcesThatNameTheBackendPublication(): string[] {
  const frontRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
  const found: string[] = []

  for (const file of productionSources(frontRoot)) {
    const contents = readFileSync(file, 'utf8')

    if (
      contents.includes('BACKEND_PUBLICATION_FILE') ||
      contents.includes(BACKEND_PUBLICATION_FILE)
    ) {
      found.push(relative(frontRoot, file))
    }
  }

  return found.sort()
}

/**
 * The production sources of the frontend.
 *
 * The tests of the package are not production, and neither are the
 * installed dependencies nor the build of the SPA.
 */
function productionSources(directory: string): string[] {
  const ignored = new Set(['node_modules', 'dist', 'coverage', 'tests'])
  const files: string[] = []

  for (const entry of readdirSync(directory)) {
    const path = join(directory, entry)

    if (ignored.has(entry)) {
      continue
    }

    if (statSync(path).isDirectory()) {
      files.push(...productionSources(path))

      continue
    }

    if (/\.(ts|vue|js)$/.test(entry)) {
      files.push(path)
    }
  }

  return files
}
