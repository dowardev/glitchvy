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

  it('does not count an unrelated write as a writer', () => {
    // A file whose name only carries the token of the backend is the name
    // of another file.
    expect(
      writesTheBackendPublication(
        `writeFileSync('/tmp/backend-config.json', '{}')`,
      ),
    ).toBe(false)

    // The payload of a write is not the path of the write: a payload that
    // mentions the backend is not a writer.
    expect(
      writesTheBackendPublication(
        `writeFileSync('/tmp/notes.json', JSON.stringify({ backend: 1 }))`,
      ),
    ).toBe(false)

    // A file whose name only starts with the token of the backend is the
    // name of another file.
    expect(
      writesTheBackendPublication(
        `writeFileSync(join(root, 'other-backend.json'), '{}')`,
      ),
    ).toBe(false)

    // A directory of the backend does not make the file the publication.
    expect(
      writesTheBackendPublication(
        `writeFileSync('/tmp/backend/data.json', 'x')`,
      ),
    ).toBe(false)
  })

  it('reads the constant of the name that a comment and a template carry', () => {
    // A comment that carries an apostrophe does not open a literal, so
    // the code that follows it keeps its mention of the constant.
    expect(
      namesThePublication(
        [
          "// the backend's writer owns the file",
          'const file = BACKEND_PUBLICATION_FILE',
        ].join('\n'),
      ),
    ).toBe(true)

    // The interpolation of a template is code, so the constant that it
    // carries names the publication.
    expect(
      namesThePublication('const file = `${BACKEND_PUBLICATION_FILE}`'),
    ).toBe(true)

    // The path of a write that embeds the constant in a template writes
    // the publication.
    expect(
      writesTheBackendPublication(
        "writeFileSync(join(root, `${BACKEND_PUBLICATION_FILE}`), '{}')",
      ),
    ).toBe(true)
  })

  it('does not read the star of a regular expression as the start of a comment', () => {
    // The star of a regular expression is not the start of a comment, so
    // the code that follows it keeps its mention of the constant.
    expect(
      namesThePublication(
        [
          'const matcher = /[/*]/',
          'const file = BACKEND_PUBLICATION_FILE',
        ].join('\n'),
      ),
    ).toBe(true)

    // A block of a comment that closes hides the code that follows it.
    expect(
      namesThePublication(
        [
          '/* the writer of the backend owns the file */',
          'const file = BACKEND_PUBLICATION_FILE',
        ].join('\n'),
      ),
    ).toBe(true)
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

  it('reads a division that follows an increment as a division', () => {
    // The slash of a division that follows an increment is not the start
    // of a regular expression, so the literal that the same line carries
    // is still read, and the write that uses that variable is a writer.
    expect(
      writesTheBackendPublication(
        [
          "const file = count++ / total + '/backend.json'",
          "writeFileSync(file, '{}')",
        ].join('\n'),
      ),
    ).toBe(true)
  })

  it('reads the path that a template carries in its interpolation', () => {
    // A literal that lives inside the interpolation of a template names
    // the file, because the template writes that literal at run time.
    expect(
      writesTheBackendPublication(
        "writeFileSync(join(root, `${'backend.json'}`), '{}')",
      ),
    ).toBe(true)
  })

  it('does not compose the name of the file out of fragments that an unknown value separates', () => {
    // The fragments of a template that an unknown value separates do not
    // compose the name of the file: the value that the interpolation
    // carries at run time is not known, so the path of the write is the
    // path of another file.
    expect(
      writesTheBackendPublication(
        [
          "const suffix = 'x'",
          "writeFileSync(`back${suffix}end.json`, '{}')",
        ].join('\n'),
      ),
    ).toBe(false)
  })

  it('composes the name of the file out of fragments that a known value joins', () => {
    // An interpolation whose value is known composes the name of the
    // file with the text that surrounds it, because the template writes
    // them together at run time.
    expect(
      writesTheBackendPublication(
        "writeFileSync(`back${'end'}.json`, '{}')",
      ),
    ).toBe(true)
  })

  it('does not compose the name of the file out of a unary plus', () => {
    // A unary plus turns its operand into a number, so the path that the
    // template writes at run time is the name of another file, and the
    // pieces of the template do not compose the name of the backend
    // publication.
    expect(
      writesTheBackendPublication(
        "writeFileSync(`back${+'end'}.json`, '{}')",
      ),
    ).toBe(false)
  })

  it('composes the name of the file out of a concatenation of literals', () => {
    // A binary plus joins two literals, and the value that it carries is
    // known, so the pieces of the template compose the name of the file.
    expect(
      writesTheBackendPublication(
        "writeFileSync(`back${'end' + ''}.json`, '{}')",
      ),
    ).toBe(true)
  })

  it('composes the name of the file out of a concatenation of literals with a comment between them', () => {
    // A comment between the operand and the operator does not change the
    // operator: the plus still joins two literals, so the value that it
    // carries is known and the pieces of the template compose the name
    // of the file.
    expect(
      writesTheBackendPublication(
        "writeFileSync(`back${'end' /* the end */ + ''}.json`, '{}')",
      ),
    ).toBe(true)
  })

  it('decides the value of an interpolation from its own source', () => {
    // The source of the interpolation decides the value, and not the
    // code that the caller happens to have blanked: a literal is a
    // known value, a concatenation of literals is a known value, and a
    // name that the source does not carry is not.
    expect(isKnownAtRunTime("'end'")).toBe(true)
    expect(isKnownAtRunTime("'end' + ''")).toBe(true)
    expect(isKnownAtRunTime('suffix')).toBe(false)
    expect(isKnownAtRunTime("+'end'")).toBe(false)
  })

  it('reads the write that lives inside the interpolation of a template as a write', () => {
    // The interpolation of a template is code, so a write that lives
    // inside it is a write: the one scan of the source has to say the
    // same about the text of a template and about its interpolation.
    expect(
      writesTheBackendPublication(
        "const doc = `${writeFileSync(join(root, 'backend.json'), '{}')}`",
      ),
    ).toBe(true)

    // And the text of a template is not code: a write that only appears
    // in it is not a write.
    expect(
      writesTheBackendPublication(
        "const doc = `writeFileSync(join(root, 'backend.json'), '{}')`",
      ),
    ).toBe(false)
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
 * The mention of the constant of the name of the publication of the
 * backend.
 *
 * The name of the constant counts with its word boundaries, so an
 * identifier that only contains that text is not a mention of it.
 */
const MENTION_OF_THE_CONSTANT = /\bBACKEND_PUBLICATION_FILE\b/

/**
 * The calls of node that write a file, with the argument that carries the
 * path of the file that they write.
 *
 * The list covers the calls of node and the ones of the libraries that
 * write files the same way: the guard cannot know which library a source
 * uses, so it knows the names that write.
 *
 * A call that creates a file takes the path of the file in its first
 * argument, and a call that moves a file takes the path of its
 * destination in its second one.
 */
const WRITE_CALLS: Array<[string, number]> = [
  ['writeFileSync', 0],
  ['writeFile', 0],
  ['appendFileSync', 0],
  ['appendFile', 0],
  ['createWriteStream', 0],
  ['renameSync', 1],
  ['copyFileSync', 1],
  ['outputFileSync', 0],
  ['outputFile', 0],
  ['writeJsonSync', 0],
  ['writeJson', 0],
  ['truncateSync', 0],
]

/**
 * A literal of an expression.
 *
 * The literal knows whether it continues the name that the previous
 * literal composed: only a `+` joins two literals that compose the name
 * of the file at run time.
 */
interface Literal {
  value: string
  joined: boolean
}

/**
 * The scan of a source: its literals, its code and its parts that are
 * not code.
 *
 * The scan reads the literals of a text and leaves the code that carries
 * them, so a mention of the constant of the name that lives inside a
 * string is not a mention of the constant.
 *
 * The scan knows the comments: a comment is not code, so an apostrophe
 * that lives in a comment does not open a literal, and the text of a
 * comment carries no mention of the constant.
 *
 * The scan knows the interpolations of a template: an interpolation is
 * code, so the constant that it carries is a mention of the constant,
 * and the literals that it carries compose the name of the file with the
 * text that surrounds them, because the template writes them together at
 * run time. The composition only holds when the value of the
 * interpolation is known: an interpolation that carries code separates
 * the pieces, because the name that the template writes at run time is
 * the name of another file.
 *
 * The scan returns the parts that are not code, so one scan says what is
 * code and what is not: the text of a template is not code, and its
 * interpolation is. A second scan of the same source could disagree with
 * this one, and the guard would read a write that it does not see.
 */
function scanSource(text: string): {
  literals: Literal[]
  code: string
  nonCode: Array<[number, number]>
} {
  const code = text.split('')
  const literals: Literal[] = []
  const nonCode: Array<[number, number]> = []
  let index = 0
  let joined = false

  while (index < text.length) {
    const character = text[index]

    if (character === '/' && (text[index + 1] === '/' || text[index + 1] === '*')) {
      const end = endOfTheComment(text, index)

      // A block that does not close is not a comment: it is the star of a
      // regular expression, or a source that is broken.
      if (end === -1) {
        index += 1
        continue
      }

      eraseRange(code, index, end)
      nonCode.push([index, end])

      index = end
      continue
    }

    // A regular expression is a literal: the star that it carries is not
    // the start of a comment.
    if (character === '/' && opensARegexLiteral(text, index)) {
      const end = endOfTheRegexLiteral(text, index)

      if (end !== -1) {
        index = end + 1
        continue
      }
    }

    if (character === "'" || character === '"' || character === '`') {
      const quote = character
      const start = index + 1
      let cursor = index + 1
      let value = ''
      let erased = start
      const firstJoined = joined
      let first = true

      // Whether the piece that comes next continues the name that the
      // previous piece composed: an interpolation of an unknown value
      // separates the pieces, because the value that it carries at run
      // time is not known.
      let continues = false

      // A template can carry several pieces: the text that it holds and
      // the literals of its interpolations compose one name at run time,
      // so each of them is a piece of that name.
      const pushPiece = (piece: Literal): void => {
        if (piece.value === '') {
          return
        }

        literals.push(piece)
        first = false
      }

      while (cursor < text.length) {
        if (text[cursor] === '\\') {
          if (quote !== '`') {
            value += text[cursor + 1] ?? ''
          }

          cursor += 2
          continue
        }

        if (text[cursor] === quote) {
          break
        }

        if (quote === '`' && text[cursor] === '$' && text[cursor + 1] === '{') {
          const close = closeOfTheInterpolation(text, cursor + 1)

          // the text of the template that comes before the interpolation
          // is not code
          value += text.slice(erased, cursor)
          eraseRange(code, erased, cursor)
          nonCode.push([erased, cursor])
          pushPiece({ value, joined: first ? firstJoined : continues })
          value = ''

          // the interpolation is code: the constant that it carries is a
          // mention of the constant
          const inner = text.slice(cursor + 2, close)
          const scan = scanSource(inner)

          for (let position = 0; position < scan.code.length; position += 1) {
            code[cursor + 2 + position] = scan.code[position]
          }

          for (const [from, to] of scan.nonCode) {
            nonCode.push([from + cursor + 2, to + cursor + 2])
          }

          // the value of the interpolation is known when it only carries
          // literals: the pieces that it separates compose the name of
          // the file only when the value that it carries is known
          const known = isKnownAtRunTime(inner)

          // the literals of the interpolation compose the name of the file
          // with the text of the template that surrounds them
          for (const [position, literal] of scan.literals.entries()) {
            pushPiece({
              value: literal.value,
              joined:
                position === 0
                  ? first
                    ? firstJoined
                    : known
                  : literal.joined,
            })
          }

          continues = known
          erased = close + 1
          cursor = close + 1
          continue
        }

        if (quote !== '`') {
          value += text[cursor]
        }

        cursor += 1
      }

      if (quote === '`') {
        value += text.slice(erased, cursor)
        eraseRange(code, erased, cursor)
        nonCode.push([erased, cursor])
      } else {
        for (let position = start; position < cursor; position += 1) {
          code[position] = ' '
        }

        nonCode.push([index, Math.min(cursor + 1, text.length)])
      }

      pushPiece({ value, joined: first ? firstJoined : continues })

      joined = false
      index = cursor + 1
      continue
    }

    if (character === '+') {
      joined = true
    } else if (!/\s/.test(character)) {
      joined = false
    }

    index += 1
  }

  return { literals, code: code.join(''), nonCode }
}

/**
 * Whether the value of an interpolation is known at run time.
 *
 * The source of the interpolation decides, and not the code that the
 * caller happens to have blanked: the value is known when the source is
 * a concatenation of literals, because then the value that the
 * interpolation carries at run time is the text of those literals.
 *
 * An interpolation that carries code has an unknown value, so the pieces
 * of the template that it separates do not compose the name of the file:
 * the name that the template writes at run time is the name of another
 * file. A unary plus carries an unknown value too: it turns its operand
 * into a number, so the text that the template writes is not the text of
 * a literal.
 */
function isKnownAtRunTime(source: string): boolean {
  const scan = scanSource(source)

  // the only code that a known value carries is the operator of the
  // concatenation: the quotes that the scan leaves in the code are the
  // delimiters of the literals, not code
  for (const character of scan.code) {
    if (!/[\s+'"`]/.test(character)) {
      return false
    }
  }

  // a plus that has no operand on its left is unary
  for (let position = 0; position < scan.code.length; position += 1) {
    if (
      scan.code[position] === '+' &&
      !hasAnOperandOnItsLeft(scan.code, position)
    ) {
      return false
    }
  }

  return true
}

/**
 * Whether the code that a position has carries an operand on its left.
 *
 * The operand of a binary plus is the literal that precedes it or the
 * name that precedes it. A plus that has no operand on its left is a
 * unary plus, and a unary plus does not join two literals.
 *
 * The code that the scan returns is the one that decides: a comment
 * lives in it as blank space, so a comment between the operand and the
 * operator does not hide the operand.
 */
function hasAnOperandOnItsLeft(code: string, position: number): boolean {
  for (let index = position - 1; index >= 0; index -= 1) {
    const character = code[index]

    if (/\s/.test(character)) {
      continue
    }

    return /[A-Za-z0-9_$'"`)\]}]/.test(character)
  }

  return false
}

/**
 * The end of a comment, from the slash that opens it.
 *
 * A line of a comment ends with its line, and a block of a comment ends
 * with the star that closes it.
 *
 * A block that does not close is not a comment: the scan answers -1, and
 * the caller reads the slash as the star of a regular expression.
 */
function endOfTheComment(text: string, open: number): number {
  if (text[open + 1] === '/') {
    const end = text.indexOf('\n', open)

    return end === -1 ? text.length : end
  }

  const end = text.indexOf('*/', open + 2)

  return end === -1 ? -1 : end + 2
}

/**
 * The words that can precede a regular expression.
 */
const KEYWORDS_BEFORE_A_REGEX = new Set([
  'await',
  'case',
  'delete',
  'do',
  'else',
  'in',
  'instanceof',
  'new',
  'of',
  'return',
  'throw',
  'typeof',
  'void',
  'yield',
])

/**
 * The characters that can precede a regular expression.
 *
 * A slash that follows one of them opens a literal of a regular
 * expression, and a slash that follows a value divides it.
 */
const CHARACTERS_BEFORE_A_REGEX = new Set([
  '(',
  ',',
  '=',
  ':',
  '[',
  '!',
  '&',
  '|',
  '?',
  '{',
  ';',
  '+',
  '-',
  '*',
  '%',
  '<',
  '>',
  '~',
  '^',
])

/**
 * Whether a slash opens a literal of a regular expression.
 *
 * The slash that opens a division follows a value, and the slash that
 * opens a regular expression follows an operator, an opening bracket or a
 * word that introduces a value.
 *
 * The slash that follows an increment or a decrement is a division: the
 * `++` and the `--` are postfix operators, so `count++ / total` divides
 * and it does not open a regular expression.
 *
 * The scan reads the text that it receives, so a literal that it holds
 * keeps its quote: a division that follows a literal is not a regular
 * expression.
 */
function opensARegexLiteral(text: string, index: number): boolean {
  let cursor = index - 1

  while (cursor >= 0 && /\s/.test(text[cursor])) {
    cursor -= 1
  }

  if (cursor < 0) {
    return true
  }

  const character = text[cursor]

  if (!/[A-Za-z0-9_$]/.test(character)) {
    // The slash that follows an increment or a decrement divides: the
    // operator is postfix, so it is the value that the slash divides.
    if (character === '+' || character === '-') {
      let before = cursor - 1

      while (before >= 0 && /\s/.test(text[before])) {
        before -= 1
      }

      if (text[before] === character) {
        return false
      }
    }

    return CHARACTERS_BEFORE_A_REGEX.has(character)
  }

  let word = character
  cursor -= 1

  while (cursor >= 0 && /[A-Za-z0-9_$]/.test(text[cursor])) {
    word = text[cursor] + word
    cursor -= 1
  }

  return KEYWORDS_BEFORE_A_REGEX.has(word)
}

/**
 * The slash that closes a regular expression, from the one that opens it.
 *
 * The scan skips the escaped characters and the classes of characters,
 * and it answers -1 when the literal does not close in its line: the
 * slash is then a division.
 */
function endOfTheRegexLiteral(text: string, open: number): number {
  let cursor = open + 1

  while (cursor < text.length) {
    const character = text[cursor]

    if (character === '\\') {
      cursor += 2
      continue
    }

    if (character === '\n') {
      return -1
    }

    if (character === '[') {
      cursor = endOfTheCharacterClass(text, cursor)
      continue
    }

    if (character === '/') {
      return cursor
    }

    cursor += 1
  }

  return -1
}

/**
 * The end of a class of characters, from the bracket that opens it.
 */
function endOfTheCharacterClass(text: string, open: number): number {
  let cursor = open + 1

  while (cursor < text.length) {
    const character = text[cursor]

    if (character === '\\') {
      cursor += 2
      continue
    }

    if (character === '\n') {
      return cursor
    }

    if (character === ']') {
      return cursor + 1
    }

    cursor += 1
  }

  return text.length
}

/**
 * The brace that closes an interpolation, from the one that opens it.
 *
 * The braces that a nested expression carries are counted, and a literal
 * that lives inside the interpolation does not close it.
 */
function closeOfTheInterpolation(text: string, open: number): number {
  let depth = 0
  let cursor = open

  while (cursor < text.length) {
    const character = text[cursor]

    if (character === "'" || character === '"' || character === '`') {
      cursor = endOfTheLiteral(text, cursor)
      continue
    }

    if (character === '{') {
      depth += 1
    } else if (character === '}') {
      depth -= 1

      if (depth === 0) {
        return cursor
      }
    }

    cursor += 1
  }

  return text.length
}

/**
 * The blanking of a range of the code.
 */
function eraseRange(code: string[], from: number, to: number): void {
  for (let position = from; position < to; position += 1) {
    code[position] = ' '
  }
}

/**
 * Whether an expression names the publication of the backend.
 *
 * An expression names it when it carries the constant of its name in the
 * code, or when its literals compose the name of the file: the name can
 * be written by hand, or assembled at run time out of the pieces that a
 * `+` joins.
 *
 * The name of the file is the whole name of the file: a path that only
 * carries a part of it, or that carries it inside a longer name, is the
 * path of another file, and the payload of a write never names a file.
 */
function namesThePublication(text: string): boolean {
  const { literals, code } = scanSource(text)

  if (MENTION_OF_THE_CONSTANT.test(code)) {
    return true
  }

  return composesTheNameOfTheFile(literals)
}

/**
 * Whether the literals of an expression compose the name of the file.
 *
 * The literals that a `+` joins compose a name at run time, so they are
 * read as one: a name that is written by hand is a literal that names the
 * file.
 */
function composesTheNameOfTheFile(literals: Literal[]): boolean {
  let group: Literal[] = []

  for (const literal of literals) {
    if (literal.joined && group.length > 0) {
      group.push(literal)
      continue
    }

    if (namesTheFile(group)) {
      return true
    }

    group = [literal]
  }

  return namesTheFile(group)
}

/**
 * Whether a group of literals names the file of the publication.
 */
function namesTheFile(group: Literal[]): boolean {
  const path = group.map((literal) => literal.value).join('')

  return basenameOf(path) === BACKEND_PUBLICATION_FILE
}

/**
 * The name of the file of a path.
 */
function basenameOf(path: string): string {
  const parts = path.split(/[/\\]/)

  return parts[parts.length - 1]
}

/**
 * The sources of the frontend that name the publication of the backend.
 *
 * The backend owns the writer of that file, so the frontend only reads
 * it: the only source of the package that names it is the module that
 * reads it.
 *
 * The scan looks for the constant of the name in the code of the source,
 * and for the name of the file in the literals of the source, so a second
 * writer is seen whether it imports the constant or writes the path of
 * the file by hand. It walks the whole package of production: the sources
 * of the root of the package are production sources too.
 */
function sourcesThatNameTheBackendPublication(): string[] {
  const frontRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..')
  const found: string[] = []

  for (const file of productionSources(frontRoot)) {
    if (namesThePublication(readFileSync(file, 'utf8'))) {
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
 *
 * Only the path of the write is read: the payload of a write never names
 * a file, and the path is the argument that the call of write takes.
 */
function writesTheBackendPublication(contents: string): boolean {
  const scan = scanSource(contents)
  const bound = variablesBoundToThePublication(contents, scan)

  for (const [call, pathArgument] of WRITE_CALLS) {
    let index = contents.indexOf(`${call}(`)

    while (index !== -1) {
      if (!isInsideNonCode(scan, index)) {
        const argumentsOfTheCall = argumentsOfCall(contents, index + call.length)
        const path = argumentsOfTheCall[pathArgument]

        if (path !== undefined && writesThePublication(path, bound)) {
          return true
        }
      }

      index = contents.indexOf(`${call}(`, index + call.length)
    }
  }

  return false
}

/**
 * Whether the path of a write names the publication of the backend.
 *
 * The path names it when it carries the constant of its name or when it
 * composes the name of the file, and also when it carries a variable
 * that is bound to one of them.
 */
function writesThePublication(path: string, bound: Set<string>): boolean {
  if (namesThePublication(path)) {
    return true
  }

  const { code } = scanSource(path)

  for (const name of bound) {
    if (new RegExp(`\\b${name}\\b`).test(code)) {
      return true
    }
  }

  return false
}

/**
 * Whether a position of a source falls inside a comment or a string.
 *
 * The parts that are not code come from the scan of the source, so the
 * scan that reads the literals and the scan that reads the calls say the
 * same about what is code.
 */
function isInsideNonCode(
  scan: { nonCode: Array<[number, number]> },
  position: number,
): boolean {
  return scan.nonCode.some(([start, end]) => position >= start && position < end)
}

/**
 * The variables that a source binds to the publication of the backend.
 *
 * A variable bound to a path that names the publication carries it, so a
 * write that uses the variable writes the publication.
 */
function variablesBoundToThePublication(
  contents: string,
  scan: { nonCode: Array<[number, number]> },
): Set<string> {
  const bound = new Set<string>()
  const pattern = /(\w+)\s*=\s*([^;\n]*)/g

  for (const match of contents.matchAll(pattern)) {
    if (!isInsideNonCode(scan, match.index) && namesThePublication(match[2])) {
      bound.add(match[1])
    }
  }

  return bound
}

/**
 * The arguments of a call, from the parenthesis that opens it.
 *
 * The arguments are the pieces between the commas of the call, so a
 * comma that belongs to a nested call or to a string does not split an
 * argument.
 */
function argumentsOfCall(contents: string, open: number): string[] {
  const inner = contents.slice(open + 1, closeOfTheCall(contents, open))
  const argumentsOfTheCall: string[] = []
  let depth = 0
  let start = 0
  let index = 0

  while (index < inner.length) {
    const character = inner[index]

    if (character === "'" || character === '"' || character === '`') {
      index = endOfTheLiteral(inner, index)
      continue
    }

    if (character === '(' || character === '[' || character === '{') {
      depth += 1
    } else if (character === ')' || character === ']' || character === '}') {
      depth -= 1
    } else if (character === ',' && depth === 0) {
      argumentsOfTheCall.push(inner.slice(start, index))
      start = index + 1
    }

    index += 1
  }

  argumentsOfTheCall.push(inner.slice(start))

  return argumentsOfTheCall
}

/**
 * The parenthesis that closes a call, from the one that opens it.
 */
function closeOfTheCall(contents: string, open: number): number {
  let depth = 0

  for (let index = open; index < contents.length; index += 1) {
    const character = contents[index]

    if (character === "'" || character === '"' || character === '`') {
      index = endOfTheLiteral(contents, index) - 1
      continue
    }

    if (character === '(') {
      depth += 1
    } else if (character === ')') {
      depth -= 1

      if (depth === 0) {
        return index
      }
    }
  }

  return contents.length
}

/**
 * The end of a literal, from the quote that opens it.
 */
function endOfTheLiteral(text: string, open: number): number {
  const quote = text[open]
  let cursor = open + 1

  while (cursor < text.length) {
    if (text[cursor] === '\\') {
      cursor += 2
      continue
    }

    if (text[cursor] === quote) {
      return cursor + 1
    }

    cursor += 1
  }

  return text.length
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
