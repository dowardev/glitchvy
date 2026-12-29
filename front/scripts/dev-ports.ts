/**
 * The ports of the development servers, as the shell tooling reads them.
 *
 * The stop script (scripts/dev-stop.sh) and the documentation call this
 * script, so the ports they name are the ports the dev server and the
 * proxy really use: the resolver of `front/config/devPorts.ts` is the only
 * implementation of the model (GitHub issue #62).
 *
 * The script only reads: it never writes an env file and it never starts
 * or stops a server.
 *
 * Usage:
 *   node front/scripts/dev-ports.ts [--mode development]
 *
 * Output: JSON with the port of each side, the origin that decided it, the
 * target of the proxy, the declarations that were rejected (an invalid
 * value) and the declarations that were ignored (a file that never
 * decides the port).
 *
 * The script does not apply a `--port` of its own command line: the
 * option of the dev server lives in the command of the dev server, not in
 * the command of this script. The port that the running dev server really
 * took arrives through its publication (`frontPublishedPort`), and it can
 * differ from the port of the model (`frontPort`) when the dev server ran
 * with an option of its own command line.
 *
 * A mode that names no file that decides is an error: the script says so
 * on stderr and exits with a non-zero code, instead of resolving another
 * mode.
 */
import { fileURLToPath } from 'node:url'
import { dirname, resolve } from 'node:path'

import { backendEnvMode, resolveCliMode } from '../config/envMode.ts'
import { resolveDevPorts } from '../config/devPorts.ts'
import {
  readBackendPublication,
  readFrontendPublication,
} from '../config/devRuntime.ts'

const scriptDir = dirname(fileURLToPath(import.meta.url))
const repoRoot = resolve(scriptDir, '../..')
const frontDir = resolve(repoRoot, 'front')
const backDir = resolve(repoRoot, 'back')

// The mode of the command line: both forms count. A mode that names no
// file that decides is reported: the script never resolves another mode.
const { mode: frontMode, rejected: rejectedMode } = resolveCliMode(process.argv)

if (rejectedMode !== undefined) {
  process.stderr.write(`dev-port: "${rejectedMode}" is not a mode: it names no file that decides the port.\n`)
  process.exit(1)
}

const backMode = backendEnvMode({ appEnv: process.env.APP_ENV, backDir })

const resolved = resolveDevPorts({
  repoRoot,
  frontDir,
  backDir,
  frontMode,
  backMode,
  shell: process.env,
  backendPublication: readBackendPublication({
    repoRoot,
    shell: process.env,
  }),
})

// The publication of the dev server: the port it really took, which the
// model cannot know when the command line names one.
const frontendPublication = readFrontendPublication({
  repoRoot,
  shell: process.env,
})

process.stdout.write(
  `${JSON.stringify(
    {
      frontPort: resolved.front.resolution.port,
      frontOrigin: resolved.front.resolution.origin,
      frontPublishedPort: frontendPublication?.port ?? null,
      backPort: resolved.back.resolution.port,
      backOrigin: resolved.back.resolution.origin,
      proxyTarget: resolved.proxy.target,
      proxyOrigin: resolved.proxy.origin,
      rejected: [...resolved.front.rejected, ...resolved.back.rejected],
      ignored: resolved.ignored,
    },
    null,
    2,
  )}\n`,
)
