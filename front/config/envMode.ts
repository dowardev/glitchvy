/**
 * The env files of the monorepo and the declarations they hold.
 *
 * The model (GitHub issue #62): one file per mode decides the port. The file
 * of the mode (`front/.env.<mode>` for the frontend, `back/.env.<mode>` for
 * the backend) is the file that decides. The generic file (`front/.env`,
 * `back/.env`) and the local variants (`.env.local`, `.env.<mode>.local`)
 * are never a source of the port: a declaration they hold is REPORTED as
 * ignored, never applied silently.
 *
 * The shell wins over every file: an exported variable is the more explicit
 * statement of a developer who wants one run to behave differently, and an
 * empty value counts as absent.
 *
 * This module only reads files. It never writes them, and it returns the
 * declarations it finds so the tooling can report them.
 */

import { existsSync, readFileSync } from 'node:fs'
import { join } from 'node:path'

/**
 * The prefix of the variables that reach the application. It is the prefix
 * of Vite, and the Vite configuration declares it explicitly so the two never
 * disagree.
 */
export const CLIENT_ENV_PREFIX = 'VITE_'

/**
 * A declaration of an env file: the name, the value, and the file that
 * holds it.
 */
export interface EnvDeclaration {
  name: string
  value: string
  file: string
}

const DECLARATION = /^\s*(?:export\s+)?([A-Za-z_][A-Za-z0-9_]*)\s*=\s*(.*)$/

/**
 * The value of a declaration, the way dotenv reads it.
 *
 * An unquoted value ends at the first `#` and the spaces around it are
 * trimmed, so `SERVER_PORT=4000 # the port` declares 4000 and
 * `VITE_SPACED=two words` declares "two words". A quoted value keeps
 * everything inside its quotes.
 */
export function stripEnvComment(value: string): string {
  const trimmed = value.trim()

  if (trimmed.startsWith('"') || trimmed.startsWith("'")) {
    const quote = trimmed[0]
    const end = trimmed.indexOf(quote, 1)

    return end === -1 ? trimmed : trimmed.slice(1, end)
  }

  const cut = trimmed.indexOf('#')

  return (cut === -1 ? trimmed : trimmed.slice(0, cut)).trim()
}

/**
 * The declarations of an env file, the way dotenv reads them.
 *
 * An optional `export ` prefix is accepted, a quoted value keeps everything
 * inside its quotes, an unquoted value ends at the first `#`, and the
 * comments and the blank lines are ignored. The LAST declaration of a name
 * wins, like dotenv does.
 */
export function readEnvDeclarations(params: { file: string }): Record<string, string> {
  const { file } = params

  if (!existsSync(file)) {
    return {}
  }

  const declarations: Record<string, string> = {}

  for (const line of readFileSync(file, 'utf8').split('\n')) {
    const match = DECLARATION.exec(line)

    if (!match) {
      continue
    }

    declarations[match[1]] = stripEnvComment(match[2])
  }

  return declarations
}

/**
 * The declarations of a list of env files, with the file that holds each
 * one. A file that does not exist holds nothing.
 */
export function collectDeclarations(params: {
  files: string[]
}): EnvDeclaration[] {
  const collected: EnvDeclaration[] = []

  for (const file of params.files) {
    for (const [name, value] of Object.entries(readEnvDeclarations({ file }))) {
      collected.push({ name, value, file })
    }
  }

  return collected
}

/**
 * A mode name, when it is one.
 *
 * `local` is not a mode: the local variants are never sources, so a request
 * for that mode names no file that decides. The rule is the same one the
 * backend applies (see `back/bootstrap/env-mode.php`).
 */
export function envModeName(value: string | undefined): string | undefined {
  if (typeof value !== 'string') {
    return undefined
  }

  const trimmed = value.trim()

  if (trimmed === '' || trimmed.toLowerCase() === 'local') {
    return undefined
  }

  if (!/^[A-Za-z0-9_-]+$/.test(trimmed)) {
    return undefined
  }

  return trimmed
}

/**
 * The mode of the command line, and the mode it rejects: both forms count
 * (`--mode=production` and `--mode production`).
 */
export function resolveCliMode(argv: string[]): { mode: string; rejected?: string } {
  let option: string | undefined

  for (let index = 0; index < argv.length; index += 1) {
    const argument = argv[index]

    if (argument === '--mode' && argv[index + 1] !== undefined) {
      option = argv[index + 1].trim()
    } else if (argument.startsWith('--mode=')) {
      option = argument.slice('--mode='.length).trim()
    }

    if (option !== undefined) {
      break
    }
  }

  if (option === undefined) {
    return { mode: 'development' }
  }

  const mode = envModeName(option)

  return mode === undefined ? { mode: 'development', rejected: option } : { mode }
}

/**
 * The mode of the backend, as the console of the backend sees it: the
 * process environment decides, then the generic env file of the backend
 * (the file that Laravel always loads, so it names the mode the API
 * really runs in), and the default is the mode of the development. The
 * frontend follows it, so the proxy points at the port of the backend
 * that really runs.
 */
export function backendEnvMode(params: { appEnv?: string; backDir?: string }): string {
  const declared = params.backDir
    ? readEnvDeclarations({ file: join(params.backDir, '.env') }).APP_ENV
    : undefined

  return envModeName(params.appEnv) ?? envModeName(declared) ?? 'development'
}

/**
 * The env file of the mode: the file that decides.
 */
export function modeEnvFile(params: { dir: string; mode: string }): string {
  const { dir, mode } = params

  return join(dir, `.env.${mode}`)
}

/**
 * The env files that do NOT decide the port of the frontend: the generic
 * file, the base of every mode, and the local variants of the mode. A
 * declaration written in one of them is inert, so the tooling reports it
 * and names the file where it belongs.
 */
export function ignoredEnvFiles(params: {
  dir: string
  mode: string
}): Array<{ label: string; file: string }> {
  const { dir, mode } = params

  return [
    { label: 'the generic file', file: join(dir, '.env') },
    { label: 'the local variant', file: join(dir, '.env.local') },
    { label: 'the local variant', file: join(dir, `.env.${mode}.local`) },
  ]
}

/**
 * The env files of the backend that never decide the port: the local
 * variants. The generic file of the backend is a source of lower priority
 * (the chain of the issue names it), so it is not in this list.
 */
export function ignoredBackendEnvFiles(params: {
  dir: string
  mode: string
}): Array<{ label: string; file: string }> {
  const { dir, mode } = params

  return [
    { label: 'the local variant', file: join(dir, '.env.local') },
    { label: 'the local variant', file: join(dir, `.env.${mode}.local`) },
  ]
}
