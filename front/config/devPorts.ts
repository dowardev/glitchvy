/**
 * The resolution of the development ports of the monorepo.
 *
 * The model (GitHub issue #62): one file per mode decides the port, the
 * shell overrides the file for one run, and every part of the tooling
 * (the dev server, the proxy, the stop script and the documentation)
 * resolves the port through this same model, so the proxy can never point
 * at a different backend port than the one the server is actually using.
 *
 * The chains, from the strongest source to the weakest:
 *
 *   Frontend: the --port option of the command line > FRONT_PORT (shell)
 *             > the env file of the mode > 8100.
 *   Backend:  the --port option of the command line > BACK_PORT (shell) >
 *             SERVER_PORT (exported) > the env file of the mode > 8000.
 *
 * The option of the command line wins over every declaration: it lives in
 * the command of the server only, so the declaration that it displaces is
 * reported, never applied silently. An option that agrees with the
 * declaration displaces nothing, and the declaration keeps the origin of
 * the port.
 *
 * The backend publishes the port it really uses, so the frontend follows
 * a backend that runs with an option of its own command line.
 *
 * The generic env file and the local variants never decide a port: a
 * declaration they hold is reported as ignored, never applied silently
 * (GitHub issue #63).
 *
 * An invalid value (a port that is not a number between 1 and 65535) never
 * decides anything: the next source of the chain is consulted and the
 * invalid declaration is reported.
 */

import { relative, resolve as resolvePath } from 'node:path'

import type { BackendPublication } from './devRuntime.ts'
import {
  ignoredEnvFiles,
  readEnvDeclarations,
} from './envMode.ts'
import {
  BACK_PORT_KEY,
  FRONT_PORT_KEY,
  PROXY_TARGET_KEY,
  SERVER_PORT_KEY,
} from './portVars.ts'

/**
 * The canonical names of the model of the ports.
 *
 * They live in `config/portVars.ts`, the single source of those names,
 * and this module keeps exporting them: the public API of the model of
 * the ports does not change, and the model of the variables derives its
 * own list from the same sheet, so the two models cannot disagree about
 * who owns a name.
 */
export {
  BACK_PORT_KEY,
  FRONT_PORT_KEY,
  PROXY_TARGET_KEY,
  SERVER_PORT_KEY,
} from './portVars.ts'

/**
 * The default of the frontend: the port of Ionic, the framework the SPA
 * is built with. The dev server of this repository is Vite, but the
 * project follows the convention of the framework it is built with.
 */
export const DEFAULT_FRONT_PORT = 8100

/**
 * The default of the backend: the port of Laravel.
 */
export const DEFAULT_BACK_PORT = 8000

/**
 * Where the resolved value comes from.
 *
 * A published value is one that a running server told us: it is observed,
 * not declared, so it beats every declared source.
 */
export type PortSource =
  | 'shell'
  | 'mode-file'
  | 'default'
  | 'published-backend'
  | 'option'

/**
 * A resolved port: the port, the source that decided it, and the origin
 * that the report names.
 */
export interface PortResolution {
  port: number
  source: PortSource
  origin: string
}

/**
 * A declaration that did not decide anything: an invalid value, a
 * declaration of a file that does not decide the port, or a declaration
 * that the option of the command line displaced.
 */
export interface RejectedDeclaration {
  name: string
  value: string
  file: string
  reason: string
}

/**
 * The result of a resolution: the port and the declarations that were
 * rejected on the way.
 */
export interface PortResolutionResult {
  resolution: PortResolution
  rejected: RejectedDeclaration[]
}

/**
 * The value of an exported variable. An empty value counts as absent.
 */
export function shellValue(
  shell: Record<string, string | undefined>,
  name: string,
): string | undefined {
  const value = shell[name]

  if (typeof value !== 'string') {
    return undefined
  }

  const trimmed = value.trim()

  return trimmed === '' ? undefined : trimmed
}

/**
 * Whether a value is a port: a number between 1 and 65535.
 */
export function isValidPort(value: string | undefined): boolean {
  if (value === undefined || !/^\d+$/.test(value)) {
    return false
  }

  const port = Number(value)

  return port >= 1 && port <= 65535
}

/**
 * The port of the frontend: the option of the command line, then the
 * shell, then the env file of the mode, then the default of Ionic.
 *
 * The option of the command line wins over every declaration. It lives in
 * the command of the dev server only, so the declaration that it
 * displaces is reported: a developer that declared a port has to know
 * that the command line won. An option that agrees with the declaration
 * displaces nothing, and the declaration keeps the origin of the port.
 */
export function resolveFrontPort(params: {
  shell: Record<string, string | undefined>
  modeFile: string
  defaultPort?: number
  option?: string
}): PortResolutionResult {
  const { shell, modeFile } = params
  const rejected: RejectedDeclaration[] = []

  const fromShell = shellValue(shell, FRONT_PORT_KEY)

  let declared: {
    port: number
    source: PortSource
    origin: string
    value: string
    file: string
  } | null = null

  if (fromShell !== undefined) {
    if (isValidPort(fromShell)) {
      declared = {
        port: Number(fromShell),
        source: 'shell',
        origin: `${FRONT_PORT_KEY} in the shell`,
        value: fromShell,
        file: 'the shell',
      }
    } else {
      rejected.push({
        name: FRONT_PORT_KEY,
        value: fromShell,
        file: 'the shell',
        reason: 'it is not a port',
      })
    }
  }

  if (declared === null) {
    const fromModeFile = readEnvDeclarations({ file: modeFile })[FRONT_PORT_KEY]

    if (fromModeFile !== undefined) {
      if (isValidPort(fromModeFile)) {
        declared = {
          port: Number(fromModeFile),
          source: 'mode-file',
          origin: modeFile,
          value: fromModeFile,
          file: modeFile,
        }
      } else {
        rejected.push({
          name: FRONT_PORT_KEY,
          value: fromModeFile,
          file: modeFile,
          reason: 'it is not a port',
        })
      }
    }
  }

  const fallbackPort = params.defaultPort ?? DEFAULT_FRONT_PORT

  const model = declared ?? {
    port: fallbackPort,
    source: 'default' as PortSource,
    origin: 'the default of Ionic',
    value: String(fallbackPort),
    file: 'the default of Ionic',
  }

  const option = params.option

  if (option === undefined) {
    return {
      resolution: {
        port: model.port,
        source: model.source,
        origin: model.origin,
      },
      rejected,
    }
  }

  if (!isValidPort(option)) {
    // An invalid option decides nothing: the next source of the chain
    // decides, and the invalid option is reported.
    rejected.push({
      name: '--port',
      value: option,
      file: 'the command line',
      reason: 'it is not a port',
    })

    return {
      resolution: {
        port: model.port,
        source: model.source,
        origin: model.origin,
      },
      rejected,
    }
  }

  if (Number(option) === model.port && declared !== null) {
    // The option agrees with the declaration: it displaces nothing, and
    // the declaration keeps the origin of the port. The equality with the
    // port alone is not enough: an option that only equals the default
    // declares nothing, so it names itself as the origin.
    return {
      resolution: {
        port: model.port,
        source: model.source,
        origin: model.origin,
      },
      rejected,
    }
  }

  if (declared !== null) {
    // The option wins: the declaration that it displaces is reported, so
    // a developer that declared a port knows that the command line won.
    rejected.push({
      name: FRONT_PORT_KEY,
      value: declared.value,
      file: declared.file,
      reason: `the --port option of the command line (${option}) decides the port`,
    })
  }

  return {
    resolution: {
      port: Number(option),
      source: 'option',
      origin: 'the --port option of the command line',
    },
    rejected,
  }
}

/**
 * The port of the backend: the shell, then the exported variable of
 * Laravel, then the env file of the mode, then the default of Laravel.
 *
 * The generic env file is not a source anymore (GitHub issue #63): the
 * file of the mode is the file that decides, and a declaration of the
 * generic file is reported as ignored.
 *
 * The backend applies the same chain (back/bootstrap/env-port.php), and
 * the generic file decides nothing on that side either: the API that runs
 * and the proxy that points at it never disagree about the port because
 * of the generic file. The publication of the running backend is what
 * knows a mode or a port that only the command line of the backend names.
 */
export function resolveBackPort(params: {
  shell: Record<string, string | undefined>
  modeFile: string
  defaultPort?: number
}): PortResolutionResult {
  const { shell, modeFile } = params
  const rejected: RejectedDeclaration[] = []

  for (const name of [BACK_PORT_KEY, SERVER_PORT_KEY]) {
    const fromShell = shellValue(shell, name)

    if (fromShell === undefined) {
      continue
    }

    if (isValidPort(fromShell)) {
      return {
        resolution: {
          port: Number(fromShell),
          source: 'shell',
          origin: `${name} in the shell`,
        },
        rejected,
      }
    }

    rejected.push({
      name,
      value: fromShell,
      file: 'the shell',
      reason: 'it is not a port',
    })
  }

  const fromModeFile = readEnvDeclarations({ file: modeFile })[SERVER_PORT_KEY]

  if (fromModeFile !== undefined) {
    if (isValidPort(fromModeFile)) {
      return {
        resolution: {
          port: Number(fromModeFile),
          source: 'mode-file',
          origin: modeFile,
        },
        rejected,
      }
    }

    rejected.push({
      name: SERVER_PORT_KEY,
      value: fromModeFile,
      file: modeFile,
      reason: 'it is not a port',
    })
  }

  return {
    resolution: {
      port: params.defaultPort ?? DEFAULT_BACK_PORT,
      source: 'default',
      origin: 'the default of Laravel',
    },
    rejected,
  }
}

/**
 * The names of the files of a resolution, the way the report and the JSON
 * of the tooling name them: relative to the root of the monorepo, so a
 * report of a run of one machine reads the same on every machine.
 */
export function relativizeDeclarations(
  result: PortResolutionResult,
  repoRoot: string,
): PortResolutionResult {
  return {
    resolution: result.resolution,
    rejected: result.rejected.map((entry) => ({
      ...entry,
      file:
        entry.file === 'the shell' || entry.file === 'the command line'
          ? entry.file
          : relative(repoRoot, entry.file),
    })),
  }
}

/**
 * The target of the proxy of the dev server.
 *
 * The target follows the resolved backend port, so the proxy can never
 * point at a different port than the one the server is using. An explicit
 * `VITE_GLITCHVY_PROXY_TARGET` in the shell wins for that run.
 */
export function resolveProxyTarget(params: {
  shell: Record<string, string | undefined>
  backPort: number
}): { target: string; source: 'shell' | 'resolved-backend-port'; origin: string } {
  const fromShell = shellValue(params.shell, PROXY_TARGET_KEY)

  if (fromShell !== undefined) {
    return {
      target: fromShell,
      source: 'shell',
      origin: `${PROXY_TARGET_KEY} in the shell`,
    }
  }

  return {
    target: `http://localhost:${params.backPort}`,
    source: 'resolved-backend-port',
    origin: 'the resolved backend port',
  }
}

/**
 * The declarations of a name that the given files hold: they are reported
 * as ignored, never applied silently.
 */
export function ignoredDeclarations(params: {
  files: string[]
  name: string
  reason: string
}): RejectedDeclaration[] {
  const ignored: RejectedDeclaration[] = []

  for (const file of params.files) {
    const value = readEnvDeclarations({ file })[params.name]

    if (value === undefined) {
      continue
    }

    ignored.push({
      name: params.name,
      value,
      file,
      reason: params.reason,
    })
  }

  return ignored
}

/**
 * The `--port` option of the command line, when the command has one.
 *
 * The option lives in the command of the dev server only: the backend
 * cannot see it, so a run that uses it needs the shell to name the port
 * the other side reads.
 */
export function cliPortOption(argv: string[]): string | undefined {
  for (let index = 0; index < argv.length; index += 1) {
    const argument = argv[index]

    if (argument === '--port' && argv[index + 1] !== undefined) {
      return argv[index + 1].trim()
    }

    if (argument.startsWith('--port=')) {
      return argument.slice('--port='.length).trim()
    }
  }

  return undefined
}

/**
 * The ports of the monorepo, resolved together.
 *
 * The dev server (front/vite.config.ts), the stop script
 * (scripts/dev-stop.sh) and the tests all call this function, so they can
 * never disagree about the port that a run uses.
 *
 * The mode files are the files that decide: `front/.env.<mode>` for the
 * frontend and `back/.env.<mode>` for the backend. The generic file and
 * the local variants are reported as ignored.
 *
 * The publication of the running backend (see config/devRuntime.ts) is
 * the strongest source of the backend port: the backend can be started
 * with a mode or a port that only its own command line names, and the
 * publication is what it really uses.
 */
export function resolveDevPorts(params: {
  repoRoot: string
  frontDir: string
  backDir: string
  frontMode: string
  backMode: string
  shell: Record<string, string | undefined>
  argv?: string[]
  backendPublication?: BackendPublication | null
}): {
  front: PortResolutionResult
  back: PortResolutionResult
  proxy: { target: string; source: 'shell' | 'resolved-backend-port'; origin: string }
  ignored: RejectedDeclaration[]
} {
  const { repoRoot, frontDir, backDir, frontMode, backMode, shell } = params

  // The publication of the running backend: it names the mode and the
  // port that the server really uses, and it is alive only while that
  // server runs.
  const publication = params.backendPublication ?? null
  const effectiveBackMode = publication?.mode ?? backMode

  const frontModeFile = resolvePath(frontDir, `.env.${frontMode}`)
  const backModeFile = resolvePath(backDir, `.env.${effectiveBackMode}`)

  // The option of the command line of the dev server: it wins over every
  // declaration of the port, and the declaration that it displaces is
  // reported by the resolver of the frontend.
  const cliOption = cliPortOption(params.argv ?? [])

  const front = relativizeDeclarations(
    resolveFrontPort({ shell, modeFile: frontModeFile, option: cliOption }),
    repoRoot,
  )
  const backModel = relativizeDeclarations(
    resolveBackPort({
      shell,
      modeFile: backModeFile,
    }),
    repoRoot,
  )

  // The publication is an observed value: it beats every declared one.
  const back: PortResolutionResult = publication
    ? {
        resolution: {
          port: publication.port,
          source: 'published-backend',
          origin: 'the port that the running backend published',
        },
        rejected: backModel.rejected,
      }
    : backModel

  const proxy = resolveProxyTarget({ shell, backPort: back.resolution.port })

  // The files that the tooling scans and that never decide a port: the
  // generic file and the local variants of each side.
  const frontIgnoredFiles = ignoredEnvFiles({ dir: frontDir, mode: frontMode }).map(
    (source) => source.file,
  )
  const backIgnoredFiles = ignoredEnvFiles({
    dir: backDir,
    mode: effectiveBackMode,
  }).map((source) => source.file)

  // The reason of an ignored declaration names the source that decided
  // the port, so the report is true: the file of the mode decides it
  // when it holds the port, and the shell, the option or the default
  // decides it when the file of the mode holds nothing.
  const frontPortReason =
    front.resolution.source === 'mode-file'
      ? `the port is declared in ${relative(repoRoot, frontModeFile)}`
      : `the port of the frontend is decided by ${front.resolution.origin}`

  const backPortReason =
    back.resolution.source === 'mode-file'
      ? `the port is declared in ${relative(repoRoot, backModeFile)}`
      : `the port of the backend is decided by ${back.resolution.origin}`

  // Every name that the model of the ports owns is looked for in every
  // file that the tooling scans, so a declaration that decides nothing is
  // always reported by the model that owns it. The file of the mode of
  // the backend is not scanned: it owns the port of the backend.
  const ignored = [
    // The port of the frontend: the file of the mode of the frontend
    // decides it, wherever the declaration sits.
    ...ignoredDeclarations({
      files: [...frontIgnoredFiles, ...backIgnoredFiles],
      name: FRONT_PORT_KEY,
      reason: frontPortReason,
    }),
    // The port of the backend: the file of the mode of the backend
    // decides it, wherever the declaration sits.
    ...ignoredDeclarations({
      files: [...frontIgnoredFiles, ...backIgnoredFiles],
      name: SERVER_PORT_KEY,
      reason: backPortReason,
    }),
    // The name of the port of the backend in the shell: no file declares
    // it, so a file that holds it decides nothing.
    ...ignoredDeclarations({
      files: [frontModeFile, ...frontIgnoredFiles, ...backIgnoredFiles],
      name: BACK_PORT_KEY,
      reason:
        'the model of the ports owns it: only the shell declares the backend port',
    }),
    // The target of the proxy: it follows the port that was resolved.
    ...ignoredDeclarations({
      files: [frontModeFile, ...frontIgnoredFiles, ...backIgnoredFiles],
      name: PROXY_TARGET_KEY,
      reason: 'the proxy target follows the resolved backend port',
    }),
  ].map((entry) => ({ ...entry, file: relative(repoRoot, entry.file) }))

  return { front, back, proxy, ignored }
}

/**
 * The lines of the report of the resolution.
 *
 * The report names the port of each side, the origin that decided it, and
 * every declaration that did not apply.
 */
export function portReport(params: {
  front: PortResolutionResult
  back: PortResolutionResult
  proxy: { target: string; source: string; origin: string }
  ignored: RejectedDeclaration[]
}): string[] {
  const lines = [
    `frontend-port: the frontend port is ${params.front.resolution.port} (origin: ${params.front.resolution.origin}).`,
    `backend-port: the backend port is ${params.back.resolution.port} (origin: ${params.back.resolution.origin}).`,
    `frontend-proxy: the proxy targets ${params.proxy.target} (origin: ${params.proxy.origin}).`,
  ]

  for (const entry of [...params.front.rejected, ...params.back.rejected, ...params.ignored]) {
    lines.push(
      `dev-port: the declaration of ${entry.name} in ${entry.file} ("${entry.value}") is ignored: ${entry.reason}.`,
    )
  }

  return lines
}
