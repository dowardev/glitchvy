/**
 * The variables of the frontend and the files that decide them.
 *
 * The model (GitHub issue #63): one file per mode decides. The file of the
 * mode (`front/.env.<mode>`) is the file that decides. The generic file
 * (`front/.env`) and the local variants (`.env.local`,
 * `.env.<mode>.local`) are never a source: a declaration they hold is
 * REPORTED as ignored, never applied silently.
 *
 * The shell wins over the file: an exported variable is the more explicit
 * statement of a developer who wants one run to behave differently, and an
 * empty value counts as absent.
 *
 * Vite loads env files on its own (`.env`, `.env.local`, `.env.[mode]`,
 * `.env.[mode].local`), whatever the configuration says, so the
 * configuration turns that loading off (`envDir: false`) and the variables
 * are resolved here. The variables that the file of the mode decides are
 * published in the environment of the process, and Vite hands them to the
 * application from there.
 *
 * The value of an ignored declaration is never part of a report: a
 * declaration can hold a secret, and a report that prints it writes that
 * secret in a log.
 *
 * This module only reads files. It never writes them.
 */

import { relative } from 'node:path'

import {
  CLIENT_ENV_PREFIX,
  ignoredEnvFiles,
  modeEnvFile,
  readEnvDeclarations,
} from './envMode.ts'
import { CSP_LITERAL_VARIABLES } from './csp.ts'
import { PORT_OWNED_VARIABLES } from './portVars.ts'

/**
 * The names that the model of the ports owns: the port of the frontend,
 * the port of the backend and the target of the proxy are resolved and
 * reported by `config/devPorts.ts`, which prints the value of the
 * declaration it ignores. The report of the variables does not repeat
 * them.
 *
 * The list comes from `config/portVars.ts`, the single source of those
 * names, so the two models cannot disagree about who owns a name.
 */
export { PORT_OWNED_VARIABLES }

/**
 * A variable that reaches the application: its name, its value, and the
 * source that decided it.
 */
export interface EnvVarResolution {
  name: string
  value: string
  source: 'shell' | 'mode-file'
  origin: string
}

/**
 * A declaration of a file that never decides: the name, the file that
 * holds it, and why it does not apply.
 */
export interface IgnoredEnvVar {
  name: string
  file: string
  reason: string
}

/**
 * The variables of the frontend: the ones that reach the application, and
 * the declarations of the files that never decide.
 */
export interface FrontendEnv {
  vars: EnvVarResolution[]
  ignored: IgnoredEnvVar[]
}

/**
 * The label of a file, the way the report names it: relative to the root
 * of the monorepo, so a report of a run of one machine reads the same on
 * every machine.
 */
function labelOf(path: string, repoRoot?: string): string {
  return repoRoot === undefined ? path : relative(repoRoot, path)
}

/**
 * The variables of the frontend, resolved.
 *
 * The file of the mode decides them, and the shell overrides them for one
 * run. The generic file and the local variants never decide: every
 * declaration they hold that the file of the mode does not decide is
 * reported, with the file of the mode where it belongs.
 *
 * A declaration that the file of the mode holds with the same value is
 * not reported: nothing changed. A declaration that the file of the mode
 * holds with another value is reported, because the value that applies
 * is not the one that the ignored file holds.
 */
export function resolveFrontendEnv(params: {
  dir: string
  mode: string
  shell: Record<string, string | undefined>
  repoRoot?: string
  prefix?: string
}): FrontendEnv {
  const prefix = params.prefix ?? CLIENT_ENV_PREFIX
  const modeFile = modeEnvFile({ dir: params.dir, mode: params.mode })
  const modeDeclarations = readEnvDeclarations({
    file: modeFile,
    literal: CSP_LITERAL_VARIABLES,
  })
  const modeLabel = labelOf(modeFile, params.repoRoot)

  const vars: EnvVarResolution[] = []

  for (const [name, value] of Object.entries(modeDeclarations)) {
    if (!name.startsWith(prefix)) {
      continue
    }

    // The names that the model of the ports owns are resolved by that
    // model: a file that declares one of them does not decide it, and
    // the report of the variables does not repeat the report of the
    // ports.
    if (PORT_OWNED_VARIABLES.includes(name)) {
      continue
    }

    vars.push({ name, value, source: 'mode-file', origin: modeLabel })
  }

  // The shell wins over the file: a variable that the shell declares
  // keeps the value of the shell, and the report names the shell as the
  // origin.
  for (const [name, value] of Object.entries(params.shell)) {
    if (typeof value !== 'string' || value.trim() === '' || !name.startsWith(prefix)) {
      continue
    }

    // The names that the model of the ports owns are resolved by that
    // model, from the shell or from the file of the mode.
    if (PORT_OWNED_VARIABLES.includes(name)) {
      continue
    }

    const declared = vars.find((entry) => entry.name === name)

    if (declared === undefined) {
      vars.push({ name, value, source: 'shell', origin: `${name} in the shell` })
      continue
    }

    declared.value = value
    declared.source = 'shell'
    declared.origin = `${name} in the shell`
  }

  const ignored: IgnoredEnvVar[] = []

  for (const source of ignoredEnvFiles({ dir: params.dir, mode: params.mode })) {
    const declarations = readEnvDeclarations({
      file: source.file,
      literal: CSP_LITERAL_VARIABLES,
    })
    const sourceLabel = `${source.label} (${labelOf(source.file, params.repoRoot)})`

    for (const [name, value] of Object.entries(declarations)) {
      if (PORT_OWNED_VARIABLES.includes(name)) {
        continue
      }

      const declared = modeDeclarations[name]

      if (declared === undefined) {
        ignored.push({
          name,
          file: sourceLabel,
          reason: `the file of the mode (${modeLabel}) does not declare it`,
        })

        continue
      }

      if (declared === value) {
        continue
      }

      ignored.push({
        name,
        file: sourceLabel,
        reason: `the file of the mode (${modeLabel}) declares it with another value`,
      })
    }
  }

  return { vars, ignored }
}

/**
 * The value of a variable, when it is resolved.
 */
export function envVarValue(
  vars: EnvVarResolution[],
  name: string,
): string | undefined {
  return vars.find((entry) => entry.name === name)?.value
}

/**
 * Publishes the variables that the file of the mode decides.
 *
 * The variables reach the application through the environment of the
 * process: Vite reads them from there when it loads no env file of its
 * own. A variable that the shell already declares keeps the value of the
 * shell, because the shell wins over every file.
 *
 * A shell value that only holds spaces counts as absent, the same way it
 * counts as absent while the variables are resolved: the value of the
 * file of the mode reaches the process.
 */
export function publishFrontendEnv(vars: EnvVarResolution[]): void {
  for (const entry of vars) {
    if (entry.source === 'shell') {
      continue
    }

    const declared = process.env[entry.name]

    if (declared !== undefined && declared.trim() !== '') {
      continue
    }

    process.env[entry.name] = entry.value
  }
}

/**
 * The lines of the report of the declarations that the files that never
 * decide hold.
 */
export function envVarReport(ignored: IgnoredEnvVar[]): string[] {
  return ignored.map(
    (entry) =>
      `env-file: the declaration of ${entry.name} in ${entry.file} is ignored: ${entry.reason}.`,
  )
}
