/// <reference types="vitest" />

import vue from '@vitejs/plugin-vue'
import { fileURLToPath } from 'node:url'
import { dirname, resolve } from 'node:path'
import { defineConfig, type ViteDevServer } from 'vite'

import { backendEnvMode, envModeName } from './config/envMode.ts'
import { portReport, resolveDevPorts } from './config/devPorts.ts'
import {
  envVarReport,
  envVarValue,
  publishFrontendEnv,
  resolveFrontendEnv,
} from './config/envVars.ts'
import {
  publishFrontendPublication,
  readBackendPublication,
  removePublication,
} from './config/devRuntime.ts'

const __dirname = dirname(fileURLToPath(import.meta.url))
const repoRoot = resolve(__dirname, '..')
const backDir = resolve(repoRoot, 'back')

// Content Security Policy for production builds. The admin SPA used to
// ship without one, which made any XSS able to run inline script. The
// policy is injected at build time (not as a static <meta> in index.html)
// so the dev server keeps working: Vite's HMR needs inline scripts and
// websockets, a production bundle does not.
//
// `connect-src` assumes the SPA is served from the same origin as the
// API (the default: the Vite dev server proxies /api, and in production
// the SPA is served by the same host). A deployment that calls the API
// from another origin adds it here, e.g.
// VITE_GLITCHVY_CSP_CONNECT_SRC="'self' https://errors.dowar.xyz".
function contentSecurityPolicy(connectSrc: string) {
  const policy = [
    "default-src 'self'",
    "script-src 'self'",
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:",
    "font-src 'self' data:",
    `connect-src ${connectSrc}`,
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'none'",
  ].join('; ')

  return {
    name: 'glitchvy-csp',
    apply: 'build' as const,
    transformIndexHtml(html: string) {
      return {
        html,
        tags: [
          {
            tag: 'meta',
            attrs: {
              'http-equiv': 'Content-Security-Policy',
              content: policy,
            },
            injectTo: 'head-prepend' as const,
          },
        ],
      }
    },
  }
}

// The publication of the dev server (GitHub issue #62).
//
// The dev server can take a port that only its own command line names
// (`--port`), and the API cannot see that command line. The dev server
// therefore publishes the port it really took, and the API reads it to
// name the origin that the SPA really serves.
//
// The publication lives in the runtime directory of the monorepo, which
// git ignores, and it is removed when the server stops: a publication of
// a server that died never decides anything.
function devRuntimePublication(options: { repoRoot: string }) {
  return {
    name: 'glitchvy-dev-runtime',
    apply: 'serve' as const,
    configureServer(server: ViteDevServer) {
      const httpServer = server.httpServer

      if (!httpServer) {
        return
      }

      httpServer.once('listening', () => {
        const address = httpServer.address()

        if (typeof address !== 'object' || address === null) {
          return
        }

        const host = server.config.server.host
        const file = publishFrontendPublication({
          repoRoot: options.repoRoot,
          shell: process.env,
          port: address.port,
          host: typeof host === 'string' ? host : host === true ? '0.0.0.0' : 'localhost',
        })

        const remove = () => {
          removePublication(file)
        }

        httpServer.once('close', remove)
        process.once('exit', remove)
      })
    },
  }
}

// https://vitejs.dev/config/
export default defineConfig(({ mode }) => {
  // The shell of the run, taken before the model publishes anything: the
  // shell wins over every file, and a value that the model publishes is
  // not a value that the developer wrote.
  const shell = { ...process.env }

  // The mode of the frontend: the mode of the command line, and the mode
  // of the development when the command line names none.
  const frontMode = envModeName(mode) ?? 'development'

  // The variables of the frontend (GitHub issue #63): the file of the
  // mode decides them and the shell overrides them for one run. The
  // generic file and the local variants never decide: their declarations
  // are reported as ignored.
  const frontendEnv = resolveFrontendEnv({
    dir: __dirname,
    mode: frontMode,
    shell,
    repoRoot,
  })

  // The variables reach the application through the environment of the
  // process: Vite loads no env file of its own (see `envDir` below), so it
  // reads them from there.
  publishFrontendEnv(frontendEnv.vars)

  // The mode of the backend, as its own console sees it.
  const backMode = backendEnvMode({ appEnv: shell.APP_ENV })

  // The publication of the running backend: it names the mode and the
  // port that the server really uses, so the proxy follows it even when
  // the command line of the backend named a port that the files do not.
  const backendPublication = readBackendPublication({
    repoRoot,
    shell,
  })

  const { front, back, proxy, ignored } = resolveDevPorts({
    repoRoot,
    frontDir: __dirname,
    backDir,
    frontMode,
    backMode,
    shell,
    argv: process.argv,
    backendPublication,
  })

  // The target of the model: the port that the tooling resolves without
  // the publication. A publication of a server that died decides nothing.
  const modelTarget = resolveDevPorts({
    repoRoot,
    frontDir: __dirname,
    backDir,
    frontMode,
    backMode,
    shell,
    argv: process.argv,
    backendPublication: null,
  }).proxy.target

  // The target of the proxy is resolved again on every request: the
  // publication of the backend can appear (or change) while the dev
  // server runs. An explicit target of the shell wins for that run.
  const resolveProxyTarget = (): string => {
    if (proxy.source === 'shell') {
      return proxy.target
    }

    // The runtime channel is read live: a publication can appear (or
    // change) while the dev server runs, and the target of the model is
    // the one that answers when the publication decides nothing.
    const published = readBackendPublication({
      repoRoot,
      shell: process.env,
    })

    return published ? `http://localhost:${published.port}` : modelTarget
  }

  if (!process.env.VITEST) {
    for (const line of portReport({ front, back, proxy, ignored })) {
      console.log(line)
    }

    for (const line of envVarReport(frontendEnv.ignored)) {
      console.log(line)
    }
  }

  return {
    // Vite loads env files on its own (`.env`, `.env.local`,
    // `.env.[mode]`, `.env.[mode].local`), and no configuration can
    // narrow that list to the file of the mode. The loading is turned off
    // here and the variables are resolved by the model instead
    // (`config/envVars.ts`): the generic file and the local variants
    // never decide, and the file of the mode does.
    envDir: false,
    plugins: [
      vue(),
      contentSecurityPolicy(
        envVarValue(frontendEnv.vars, 'VITE_GLITCHVY_CSP_CONNECT_SRC') || "'self'",
      ),
      devRuntimePublication({ repoRoot }),
    ],
    resolve: {
      alias: {
        '@': resolve(__dirname, './src'),
      },
    },
    server: {
      // The port of the dev server comes from the resolver: the option of
      // the command line wins over every declaration, the env file of the
      // mode decides it, the shell overrides it for one run, and the
      // default of Ionic (8100) is the fallback.
      port: front.resolution.port,
      // An occupied port fails loudly instead of silently moving to the
      // next one: the port of the file is a decision, not a suggestion.
      strictPort: true,
      // Proxy the whole /api tree to the Laravel backend so the SPA can
      // call the SaaS API without CORS in dev. The target is the backend
      // port resolved by the same resolver, so it can never disagree with
      // the server that is actually running.
      proxy: {
        '/api': {
          target: proxy.target,
          changeOrigin: true,
          secure: false,
          // The target is resolved again on every request: the proxy
          // copies its options on every request, so the target that is
          // set here is the one the next request uses.
          configure(proxyServer, options) {
            // The handler of the proxy is invoked with its own server as
            // the receiver: the proxy reads the state of that server, so
            // the wrapper never detaches the handler from it.
            const web = proxyServer.web.bind(proxyServer)
            const mutable = proxyServer as unknown as {
              web: (...args: Parameters<typeof proxyServer.web>) => void
            }

            mutable.web = (...args) => {
              options.target = resolveProxyTarget()
              web(...args)
            }
          },
        },
      },
    },
    test: {
      globals: true,
      environment: 'jsdom',
      setupFiles: ['./tests/setup.ts'],
    },
  }
})
