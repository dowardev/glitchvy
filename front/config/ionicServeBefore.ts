/**
 * The port of the frontend when the dev server is started by the Ionic CLI.
 *
 * The Ionic CLI does not read the env files of the project: it always hands
 * its own `--port` to Vite (8100 by default, its `DEFAULT_SERVER_PORT`), so
 * a run started with `ionic serve` would ignore the env file of the mode
 * and would land on a port that the backend of this project does not know
 * about.
 *
 * The hook `serve:before` of the CLI runs inside the process of the CLI,
 * before it computes the port of the dev server, so it can give the CLI the
 * port of this project. The CLI hands that port to Vite, and the resolver
 * of `front/config/devPorts.ts` - the only implementation of the model -
 * resolves the same port again.
 *
 * The command line of the CLI is the strongest source, exactly as in the
 * resolver: a `--port` that the developer wrote wins over the shell and
 * over the env file of the mode, and the CLI already resolved it, so the
 * hook only reports it.
 */
import { createServer } from 'node:net'
import { dirname, resolve as resolvePath } from 'node:path'
import { fileURLToPath } from 'node:url'

import type { PortSource, RejectedDeclaration } from './devPorts.ts'
import { cliPortOption, isValidPort, resolveFrontPort } from './devPorts.ts'
import { modeEnvFile, resolveCliMode } from './envMode.ts'

export const FRONT_DIR = resolvePath(dirname(fileURLToPath(import.meta.url)), '..')

/**
 * The decision about the port that the CLI has to use.
 */
export interface IonicPortDecision {
  /** The port that the dev server has to use. */
  port: number
  /** The source that decided the port. */
  source: PortSource
  /** The origin that the report names. */
  origin: string
  /**
   * Whether the hook has to give the port to the CLI. It is false when the
   * CLI already resolved the port of the command line: that port is the
   * one the developer asked for, and the CLI holds it.
   */
  applied: boolean
  /** The declarations that did not decide anything. */
  rejected: RejectedDeclaration[]
}

/**
 * The port that the Ionic CLI has to use, and where it comes from.
 *
 * A port in the command line of the CLI is the strongest source: the
 * developer asked for that port in that run, and the CLI already resolved
 * it, so the hook changes nothing. Without a port in the command line (or
 * with an invalid one, which decides nothing), the model of this project
 * decides: the shell, then the env file of the mode, then the default of
 * Ionic.
 */
export function ionicPortDecision(params: {
  shell: Record<string, string | undefined>
  modeFile: string
  argv: string[]
}): IonicPortDecision {
  const { shell, modeFile, argv } = params
  const option = cliPortOption(argv)

  if (option !== undefined && isValidPort(option)) {
    return {
      port: Number(option),
      source: 'option',
      origin: 'the --port option of the command line',
      applied: false,
      rejected: [],
    }
  }

  const resolved = resolveFrontPort({ shell, modeFile, option })

  return {
    port: resolved.resolution.port,
    source: resolved.resolution.source,
    origin: resolved.resolution.origin,
    applied: true,
    rejected: resolved.rejected,
  }
}

/**
 * The lines the hook prints before the dev server starts: the port that
 * the CLI will use, its origin, and every declaration that did not apply.
 */
export function ionicPortReport(decision: IonicPortDecision): string[] {
  const lines = [
    `frontend-port: the frontend port is ${decision.port} (origin: ${decision.origin}).`,
  ]

  for (const entry of decision.rejected) {
    lines.push(
      `dev-port: the declaration of ${entry.name} in ${entry.file} ("${entry.value}") is ignored: ${entry.reason}.`,
    )
  }

  return lines
}

/**
 * Whether a port can be bound right now.
 */
export function isPortAvailable(port: number): Promise<boolean> {
  return new Promise((resolve) => {
    const server = createServer()

    server.once('error', () => resolve(false))
    server.once('listening', () => {
      server.close(() => resolve(true))
    })

    server.listen(port)
  })
}

/**
 * The context that the Ionic CLI hands to the hook.
 *
 * The CLI merges the input of the hook with the command line and the
 * environment of its own process, so the options of the server, the
 * arguments that the developer wrote and the variables of the shell all
 * arrive here.
 */
export interface ServeBeforeContext {
  serve?: { port?: number }
  argv?: string[]
  env?: Record<string, string | undefined>
}

/**
 * The overrides that the tests use: the env file of the mode and the
 * check of the port, which a test does not want to bind a real port.
 */
export interface ServeBeforeParams {
  modeFile?: string
  isPortAvailable?: (port: number) => Promise<boolean>
}

/**
 * The `serve:before` hook of the Ionic CLI.
 *
 * The hook runs before the CLI computes the port of the dev server, so the
 * port it gives to the CLI is the port the dev server takes. The port of
 * the model has to be free: the dev server never moves to another port
 * silently (see `front/vite.config.ts`, `strictPort: true`), and a run
 * that moved would leave the backend proxying a port that nobody
 * declared.
 */
export async function serveBefore(
  context: ServeBeforeContext,
  params: ServeBeforeParams = {},
): Promise<void> {
  const serve = context?.serve

  if (!serve) {
    return
  }

  const argv = context?.argv ?? process.argv
  const env = context?.env ?? process.env
  const mode = resolveCliMode(argv).mode
  const modeFile = params.modeFile ?? modeEnvFile({ dir: FRONT_DIR, mode })

  const decision = ionicPortDecision({ shell: env, modeFile, argv })

  for (const line of ionicPortReport(decision)) {
    console.log(line)
  }

  if (!decision.applied) {
    return
  }

  const available = params.isPortAvailable ?? isPortAvailable

  if (!(await available(decision.port))) {
    throw new Error(
      `the port ${decision.port} of the frontend is already in use. ` +
        `Stop the server that holds it (pnpm dev:stop) or start this one on another port ` +
        `with FRONT_PORT=<port>.`,
    )
  }

  serve.port = decision.port
}
