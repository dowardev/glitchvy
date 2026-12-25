/**
 * The runtime channel of the development servers (GitHub issue #62).
 *
 * The model of the issue resolves the ports from the env files of the mode
 * and from the shell. Two values live outside of them: the mode that the
 * backend takes from the `--env` option of its own command line, and the
 * port that a dev server takes from the `--port` option of its own command
 * line. The other side of the monorepo cannot see either one, so the two
 * sides can disagree about the port that a run really uses.
 *
 * This module is the channel that closes that gap: every server
 * publishes the values it really uses in a file of the runtime directory,
 * and the other side reads them. A publication is honored only while the
 * process that wrote it is alive, so a file left behind by a server that
 * died never decides anything.
 *
 * The directory is `.dev-runtime/` in the root of the monorepo, and git
 * ignores it: it holds the state of a run, not a source of the model. The
 * shell can move it with GLITCHVY_RUNTIME_DIR, so a test (or a second
 * clone in the same machine) never reads the publication of another run.
 *
 * This module only writes files of the runtime directory. It never writes
 * an env file, it never reads a value that is not a port or a mode, and it
 * never talks to a network.
 */

import {
  existsSync,
  mkdirSync,
  readFileSync,
  renameSync,
  rmSync,
  writeFileSync,
} from 'node:fs'
import { dirname, isAbsolute, join, resolve as resolvePath } from 'node:path'

/**
 * The name of the directory of the runtime, in the root of the monorepo.
 */
export const RUNTIME_DIR_NAME = '.dev-runtime'

/**
 * The name of the variable that moves the directory of the runtime.
 */
export const RUNTIME_DIR_KEY = 'GLITCHVY_RUNTIME_DIR'

/**
 * The file where the backend publishes the values it uses.
 */
export const BACKEND_PUBLICATION_FILE = 'backend.json'

/**
 * The file where the frontend publishes the values it uses.
 */
export const FRONTEND_PUBLICATION_FILE = 'frontend.json'

/**
 * What the backend publishes: the mode it runs in and the port it uses.
 */
export interface BackendPublication {
  mode: string
  port: number
  pid: number
  startedAt: string
}

/**
 * What the frontend publishes: the port it uses and the host it binds.
 */
export interface FrontendPublication {
  port: number
  host: string
  pid: number
  startedAt: string
}

/**
 * Whether a number is a port: a whole number between 1 and 65535.
 */
function isPortNumber(value: unknown): value is number {
  return (
    typeof value === 'number' &&
    Number.isInteger(value) &&
    value >= 1 &&
    value <= 65535
  )
}

/**
 * Whether a process is alive.
 *
 * A process of another user reports EPERM instead of a clean answer:
 * the process exists, so the publication is alive too.
 */
function processAlive(pid: number): boolean {
  if (!Number.isInteger(pid) || pid <= 0) {
    return false
  }

  try {
    process.kill(pid, 0)

    return true
  } catch (error) {
    return (error as NodeJS.ErrnoException).code === 'EPERM'
  }
}

/**
 * The directory of the runtime.
 *
 * The shell can move it with GLITCHVY_RUNTIME_DIR: a relative path is
 * resolved against the root of the monorepo, an absolute one is taken as
 * it is.
 */
export function runtimeDir(params: {
  repoRoot: string
  shell?: Record<string, string | undefined>
}): string {
  const override = params.shell?.[RUNTIME_DIR_KEY]?.trim()

  if (override !== undefined && override !== '') {
    return isAbsolute(override)
      ? override
      : resolvePath(params.repoRoot, override)
  }

  return resolvePath(params.repoRoot, RUNTIME_DIR_NAME)
}

/**
 * The path of a file of the runtime directory.
 */
export function publicationPath(params: {
  repoRoot: string
  shell?: Record<string, string | undefined>
  name: string
}): string {
  return join(runtimeDir(params), params.name)
}

/**
 * Writes a publication.
 *
 * The write goes to a temporary file that is renamed over the target, so
 * a reader never sees a half written file.
 */
function writePublication(file: string, payload: Record<string, unknown>): void {
  mkdirSync(dirname(file), { recursive: true })

  const temporary = `${file}.${process.pid}.tmp`

  writeFileSync(temporary, `${JSON.stringify(payload, null, 2)}\n`)
  renameSync(temporary, file)
}

/**
 * Removes a publication.
 */
export function removePublication(file: string): void {
  rmSync(file, { force: true })
}

/**
 * Reads a publication without validating it.
 */
function readPublication(file: string): Record<string, unknown> | undefined {
  if (!existsSync(file)) {
    return undefined
  }

  try {
    const parsed: unknown = JSON.parse(readFileSync(file, 'utf8'))

    return typeof parsed === 'object' && parsed !== null
      ? (parsed as Record<string, unknown>)
      : undefined
  } catch {
    return undefined
  }
}

/**
 * Publishes the values that the backend really uses.
 *
 * The backend calls this when it starts a server: the mode comes from
 * its own command line and the port from the resolver of the backend.
 */
export function publishBackendPublication(params: {
  repoRoot: string
  shell?: Record<string, string | undefined>
  mode: string
  port: number
}): string {
  const file = publicationPath({
    repoRoot: params.repoRoot,
    shell: params.shell,
    name: BACKEND_PUBLICATION_FILE,
  })

  writePublication(file, {
    mode: params.mode,
    port: params.port,
    pid: process.pid,
    startedAt: new Date().toISOString(),
  })

  return file
}

/**
 * Reads the publication of the backend, when it is alive.
 */
export function readBackendPublication(params: {
  repoRoot: string
  shell?: Record<string, string | undefined>
}): BackendPublication | undefined {
  const payload = readPublication(
    publicationPath({
      repoRoot: params.repoRoot,
      shell: params.shell,
      name: BACKEND_PUBLICATION_FILE,
    }),
  )

  if (payload === undefined) {
    return undefined
  }

  const { mode, port, pid } = payload

  if (typeof mode !== 'string' || mode === '') {
    return undefined
  }

  if (!isPortNumber(port)) {
    return undefined
  }

  if (typeof pid !== 'number' || !processAlive(pid)) {
    return undefined
  }

  return {
    mode,
    port,
    pid,
    startedAt: typeof payload.startedAt === 'string' ? payload.startedAt : '',
  }
}

/**
 * Publishes the values that the frontend really uses.
 *
 * The frontend calls this when its dev server starts listening: the port
 * is the one the server really took, which can differ from the resolved
 * one when the command line names a port.
 */
export function publishFrontendPublication(params: {
  repoRoot: string
  shell?: Record<string, string | undefined>
  port: number
  host: string
}): string {
  const file = publicationPath({
    repoRoot: params.repoRoot,
    shell: params.shell,
    name: FRONTEND_PUBLICATION_FILE,
  })

  writePublication(file, {
    port: params.port,
    host: params.host,
    pid: process.pid,
    startedAt: new Date().toISOString(),
  })

  return file
}

/**
 * Reads the publication of the frontend, when it is alive.
 */
export function readFrontendPublication(params: {
  repoRoot: string
  shell?: Record<string, string | undefined>
}): FrontendPublication | undefined {
  const payload = readPublication(
    publicationPath({
      repoRoot: params.repoRoot,
      shell: params.shell,
      name: FRONTEND_PUBLICATION_FILE,
    }),
  )

  if (payload === undefined) {
    return undefined
  }

  const { port, pid } = payload

  if (!isPortNumber(port)) {
    return undefined
  }

  if (typeof pid !== 'number' || !processAlive(pid)) {
    return undefined
  }

  return {
    port,
    host: typeof payload.host === 'string' ? payload.host : 'localhost',
    pid,
    startedAt: typeof payload.startedAt === 'string' ? payload.startedAt : '',
  }
}
