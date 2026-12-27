// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, beforeEach, afterEach } from 'vitest'
import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  readdirSync,
  rmSync,
  statSync,
  writeFileSync,
} from 'node:fs'
import { tmpdir } from 'node:os'
import { basename, dirname, join, relative, resolve } from 'node:path'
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
    expect(sourcesThatWriteTheBackendPublication()).toEqual([])
  })

  it('counts a real write of the publication as a second writer', () => {
    // A write that names the path of the file by hand is a writer.
    expect(
      writesTheBackendPublication(`writeFileSync(join(root, 'backend.json'), '{}')`),
    ).toBe(true)

    // A write that carries the constant of the name is a writer.
    expect(
      writesTheBackendPublication(
        `writeFileSync(join(root, BACKEND_PUBLICATION_FILE), '{}')`,
      ),
    ).toBe(true)

    // A write through a variable that carries the publication is a writer.
    expect(
      writesTheBackendPublication(
        [
          "const file = join(root, '.dev-runtime', BACKEND_PUBLICATION_FILE)",
          "writeFileSync(file, '{}')",
        ].join('\n'),
      ),
    ).toBe(true)

    // A comment that names the constant writes nothing.
    expect(
      writesTheBackendPublication(
        [
          '// the backend writes BACKEND_PUBLICATION_FILE',
          "writeFileSync(join(root, 'other.json'), '{}')",
        ].join('\n'),
      ),
    ).toBe(false)

    // An identifier that only contains the name of the constant is not it.
    expect(
      writesTheBackendPublication(
        `writeFileSync(join(root, MY_BACKEND_PUBLICATION_FILE), '{}')`,
      ),
    ).toBe(false)

    // A re-export names the constant but writes nothing.
    expect(
      writesTheBackendPublication(
        `export { BACKEND_PUBLICATION_FILE } from './devRuntime'`,
      ),
    ).toBe(false)

    // A documentation string names the publication but writes nothing.
    expect(
      writesTheBackendPublication(
        `const doc = 'the file BACKEND_PUBLICATION_FILE holds the mode'`,
      ),
    ).toBe(false)

    // The write of the publication of the frontend is not a write of the
    // publication of the backend.
    expect(
      writesTheBackendPublication(
        `writeFileSync(join(root, FRONTEND_PUBLICATION_FILE), '{}')`,
      ),
    ).toBe(false)

    // A write that only appears in a line of a comment is not a write.
    expect(
      writesTheBackendPublication(
        [
          "// the frontend must not call writeFileSync('backend.json')",
          "writeFileSync(join(root, 'other.json'), '{}')",
        ].join('\n'),
      ),
    ).toBe(false)

    // A write that only appears in a block of a comment is not a write.
    expect(
      writesTheBackendPublication(
        "/* writeFileSync('backend.json') */",
      ),
    ).toBe(false)

    // A write that only appears in a string of documentation is not a
    // write.
    expect(
      writesTheBackendPublication(
        `const doc = "the call writeFileSync('backend.json') is not ours"`,
      ),
    ).toBe(false)
  })

  it('counts every call that writes a file as a writer', () => {
    // A write of a library that the package does not use yet writes the
    // publication just the same: the guard cannot know the library.
    expect(
      writesTheBackendPublication(
        `outputFileSync(join(root, BACKEND_PUBLICATION_FILE), '{}')`,
      ),
    ).toBe(true)

    expect(
      writesTheBackendPublication(
        `writeJsonSync(join(root, 'backend.json'), '{}')`,
      ),
    ).toBe(true)
  })

  it('counts a path that is assembled at runtime as a writer', () => {
    // The name of the file can be built in pieces: a path that carries
    // the parts of the name names the publication.
    expect(
      writesTheBackendPublication(
        [
          "const name = 'backend' + '.json'",
          "writeFileSync(join(root, name), '{}')",
        ].join('\n'),
      ),
    ).toBe(true)
  })

  it('scans the sources of every extension that the package ships', () => {
    const directory = join(repoRoot, 'sources')

    mkdirSync(directory, { recursive: true })
    writeFileSync(join(directory, 'writer.mjs'), '')
    writeFileSync(join(directory, 'writer.ts'), '')
    writeFileSync(join(directory, 'notes.md'), '')

    const found = productionSources(directory).map((file) => basename(file))

    expect(found).toContain('writer.mjs')
    expect(found).toContain('writer.ts')
    expect(found).not.toContain('notes.md')
  })

  it('reads the captures from the package of the writer of the backend', () => {
    expect(captureDirectory('live')).toBe(
      resolve(
        dirname(fileURLToPath(import.meta.url)),
        '../../back/tests/fixtures/runtime-channel/live',
      ),
    )
  })

  it('reads the captures from the directory that the contract names', () => {
    const directory = mkdtempSync(join(tmpdir(), 'glitchvy-captures-'))

    mkdirSync(join(directory, 'live'), { recursive: true })
    process.env.GLITCHVY_RUNTIME_CAPTURES = directory

    try {
      expect(captureDirectory('live')).toBe(join(directory, 'live'))
    } finally {
      delete process.env.GLITCHVY_RUNTIME_CAPTURES
    }
  })

  it('fails with a message that names the contract when a capture is missing', () => {
    const directory = mkdtempSync(join(tmpdir(), 'glitchvy-captures-'))

    process.env.GLITCHVY_RUNTIME_CAPTURES = directory

    try {
      expect(() => captureDirectory('live')).toThrow(/GLITCHVY_RUNTIME_CAPTURES/)
    } finally {
      delete process.env.GLITCHVY_RUNTIME_CAPTURES
    }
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
 * The mention of the publication of the backend.
 *
 * The name of the constant counts with its word boundaries, so an
 * identifier that only contains that text is not a mention of it, and
 * the path of the file counts when it is written by hand.
 */
const MENTION_OF_THE_PUBLICATION = new RegExp(
  `\\bBACKEND_PUBLICATION_FILE\\b|\\b${BACKEND_PUBLICATION_FILE.replace(/\./g, '\\.')}\\b`,
)

/**
 * The calls of node that write a file.
 *
 * The list covers the calls of node and the ones of the libraries that
 * write files the same way: the guard cannot know which library a source
 * uses, so it knows the names that write.
 */
const WRITE_CALLS = [
  'writeFileSync',
  'writeFile',
  'appendFileSync',
  'appendFile',
  'createWriteStream',
  'renameSync',
  'copyFileSync',
  'outputFileSync',
  'outputFile',
  'writeJsonSync',
  'writeJson',
  'truncateSync',
]

/**
 * The parts of the name of the publication of the backend.
 *
 * The name of the file can be assembled at run time, so a path that
 * carries the parts of the name names the publication even when the name
 * never appears whole.
 */
const PARTS_OF_THE_NAME = BACKEND_PUBLICATION_FILE.split('.')

/**
 * Whether a text names the publication of the backend.
 *
 * A text names it when it carries the constant of its name or the name of
 * the file, and also when it carries the parts of the name.
 */
function namesThePublication(text: string): boolean {
  if (MENTION_OF_THE_PUBLICATION.test(text)) {
    return true
  }

  return PARTS_OF_THE_NAME.every((part) =>
    new RegExp(`\\b${part}\\b`).test(text),
  )
}

/**
 * The sources of the frontend that name the publication of the backend.
 *
 * The backend owns the writer of that file, so the frontend only reads
 * it: the only source of the package that names it is the module that
 * reads it.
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
    if (MENTION_OF_THE_PUBLICATION.test(readFileSync(file, 'utf8'))) {
      found.push(relative(frontRoot, file))
    }
  }

  return found.sort()
}

/**
 * The sources of the frontend that write the publication of the backend.
 *
 * The backend owns that writer, so a source of the frontend that writes
 * the file is a second implementation of the same protocol.
 */
function sourcesThatWriteTheBackendPublication(): string[] {
  const frontRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
  const found: string[] = []

  for (const file of productionSources(frontRoot)) {
    if (writesTheBackendPublication(readFileSync(file, 'utf8'))) {
      found.push(relative(frontRoot, file))
    }
  }

  return found.sort()
}

/**
 * Whether a source writes the publication of the backend.
 *
 * A source writes the file when a write of it names the publication:
 * the constant of its name, the path of the file by hand, a path that is
 * assembled at run time, or a variable that carries one of them. A source
 * that only mentions the constant in a comment, in a re-export or in a
 * documentation string writes nothing, so it is not a writer. The same
 * goes for a write that only appears in a comment or in a string: a line
 * of a comment that shows the call is not a call.
 */
function writesTheBackendPublication(contents: string): boolean {
  const bound = variablesBoundToThePublication(contents)

  for (const call of WRITE_CALLS) {
    let index = contents.indexOf(`${call}(`)

    while (index !== -1) {
      const argumentsOfTheCall = argumentsOfCall(contents, index + call.length)

      if (
        !isInsideNonCode(contents, index) &&
        namesThePublication(argumentsOfTheCall)
      ) {
        return true
      }

      for (const name of bound) {
        if (
          !isInsideNonCode(contents, index) &&
          new RegExp(`\\b${name}\\b`).test(argumentsOfTheCall)
        ) {
          return true
        }
      }

      index = contents.indexOf(`${call}(`, index + call.length)
    }
  }

  return false
}

/**
 * The parts of a source that are not code: the comments and the strings.
 *
 * The scan knows that a line of a comment or a string of documentation
 * that shows a call of write is not a call, so a write that only lives
 * in one of them does not make the source a writer.
 */
function nonCodeRanges(contents: string): Array<[number, number]> {
  const ranges: Array<[number, number]> = []
  let index = 0

  while (index < contents.length) {
    const character = contents[index]

    if (character === '/' && contents[index + 1] === '/') {
      const end = contents.indexOf('\n', index)
      const stop = end === -1 ? contents.length : end

      ranges.push([index, stop])
      index = stop
      continue
    }

    if (character === '/' && contents[index + 1] === '*') {
      const end = contents.indexOf('*/', index + 2)
      const stop = end === -1 ? contents.length : end + 2

      ranges.push([index, stop])
      index = stop
      continue
    }

    if (character === "'" || character === '"' || character === '`') {
      const quote = character
      let cursor = index + 1

      while (cursor < contents.length) {
        if (contents[cursor] === '\\') {
          cursor += 2
          continue
        }

        if (contents[cursor] === quote) {
          break
        }

        cursor += 1
      }

      ranges.push([index, Math.min(cursor + 1, contents.length)])
      index = cursor + 1
      continue
    }

    index += 1
  }

  return ranges
}

/**
 * Whether a position of a source falls inside a comment or a string.
 */
function isInsideNonCode(contents: string, position: number): boolean {
  return nonCodeRanges(contents).some(
    ([start, end]) => position >= start && position < end,
  )
}

/**
 * The variables that a source binds to the publication of the backend.
 *
 * A variable bound to a path that names the publication carries it, so a
 * write that uses the variable writes the publication.
 */
function variablesBoundToThePublication(contents: string): Set<string> {
  const bound = new Set<string>()
  const pattern = /(\w+)\s*=\s*([^;\n]*)/g

  for (const match of contents.matchAll(pattern)) {
    if (namesThePublication(match[2])) {
      bound.add(match[1])
    }
  }

  return bound
}

/**
 * The arguments of a call, from the parenthesis that opens it.
 */
function argumentsOfCall(contents: string, open: number): string {
  let depth = 0

  for (let index = open; index < contents.length; index += 1) {
    if (contents[index] === '(') {
      depth += 1
    } else if (contents[index] === ')') {
      depth -= 1

      if (depth === 0) {
        return contents.slice(open + 1, index)
      }
    }
  }

  return contents.slice(open + 1)
}

/**
 * The production sources of the frontend.
 *
 * The scan walks the whole package: the sources of the root of the
 * package are production sources too, so the first call passes the root
 * of the package and every directory of it.
 *
 * The directories left out are the ones that hold no source that the SPA
 * ships: the installed dependencies (node_modules), the build of the SPA
 * (dist), the coverage of the tests (coverage) and the tests of the
 * package (tests).
 *
 * The extensions are the ones that the package can hold: the typescript
 * of the SPA and of its configuration, the modules of node and the
 * components of the framework.
 *
 * @param directory the directory to walk; the first call passes the root
 * of the package.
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

    if (/\.(ts|tsx|mts|cts|vue|js|jsx|mjs|cjs)$/.test(entry)) {
      files.push(path)
    }
  }

  return files
}
