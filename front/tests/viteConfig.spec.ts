// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect, vi } from 'vitest'
import type { Plugin, ProxyOptions, UserConfig } from 'vite'

import viteConfig from '../vite.config'

import { captureDirectory } from './runtimeCaptures'

/**
 * The plugin of the policy of the build (GitHub issue #82).
 *
 * The header of the build names the sources of `connect-src` with the
 * syntax of a CSP: a keyword without its quotes is not a source, and a
 * browser ignores a directive that holds one.
 */
function findPlugin(plugins: UserConfig['plugins'], name: string): Plugin | undefined {
  for (const candidate of plugins ?? []) {
    if (Array.isArray(candidate)) {
      const found = findPlugin(candidate, name)

      if (found !== undefined) {
        return found
      }

      continue
    }

    if (candidate && typeof candidate === 'object' && 'name' in candidate) {
      if (candidate.name === name) {
        return candidate as Plugin
      }
    }
  }

  return undefined
}

function policyOf(plugin: Plugin): string {
  const hook = plugin.transformIndexHtml

  if (typeof hook !== 'function') {
    return ''
  }

  const result = (
    hook as (html: string) => { tags?: Array<{ attrs?: Record<string, string> }> }
  )('<html></html>')

  return result.tags?.[0]?.attrs?.content ?? ''
}

/**
 * The dev server of the frontend (GitHub issue #62).
 *
 * The configuration is the one the dev server really reads, so the tests
 * check the values it hands to Vite and not the resolver alone.
 */
describe('the dev server of the frontend', () => {
  const resolved = viteConfig({ command: 'serve', mode: 'development' }) as UserConfig

  it('fails loudly when the port is taken', () => {
    // A dev server that moves to another port leaves the proxy, the
    // allowlist of the API and the developer pointing at the wrong
    // origin. The port is the one of the model, and the server says so
    // instead of moving.
    expect(resolved.server?.strictPort).toBe(true)
  })

  it('takes the port of the resolver', () => {
    expect(typeof resolved.server?.port).toBe('number')
    expect(resolved.server?.port).toBeGreaterThan(0)
  })

  it('proxies the API to the resolved backend port', () => {
    const proxy = resolved.server?.proxy as Record<string, ProxyOptions>

    expect(String(proxy['/api']?.target)).toMatch(/^http:\/\/localhost:\d+$/)
  })

  it('resolves the target of the proxy again on every request', () => {
    const proxy = resolved.server?.proxy as Record<string, ProxyOptions>

    // The publication of the backend can appear (or change) while the
    // dev server runs, so the target cannot be a fixed value.
    expect(typeof proxy['/api']?.configure).toBe('function')
  })

  it('calls the handler of the proxy with its own server as the receiver', () => {
    const proxy = resolved.server?.proxy as Record<string, ProxyOptions>

    // The proxy reads the state of its own server when it handles a
    // request, so the wrapper invokes the handler with that server as
    // the receiver instead of detaching the handler from it.
    let receiver: unknown = null

    const options = { target: 'http://localhost:8321' } as ProxyOptions
    const server = {
      web(this: unknown) {
        receiver = this
      },
    } as unknown as Parameters<NonNullable<ProxyOptions['configure']>>[0]

    proxy['/api']?.configure?.(server, options)

    const request = server.web as () => void
    request()

    expect(receiver).toBe(server)
  })

  it('does not keep the port of a publication whose server died', () => {
    // The captures of the channel: the payloads that the writer of the
    // backend produces. The frontend never writes that publication, so the
    // protocol of the file has a single implementation.
    vi.stubEnv('GLITCHVY_RUNTIME_DIR', captureDirectory('live'))

    // The dev server reads the shell before the env files of the project,
    // so the test does the same: an explicit target of the shell decides.
    vi.stubEnv('VITE_GLITCHVY_PROXY_TARGET', undefined)

    try {
      const config = viteConfig({ command: 'serve', mode: 'development' }) as UserConfig
      const proxy = config.server?.proxy as Record<string, ProxyOptions>

      // The publication is alive: the proxy follows the published port.
      expect(String(proxy['/api']?.target)).toBe('http://localhost:8321')

      // The server that published it dies: the target of the model decides.
      vi.stubEnv('GLITCHVY_RUNTIME_DIR', captureDirectory('stale'))

      const options = { target: 'http://localhost:8321' } as ProxyOptions
      const server = { web: () => {} } as unknown as Parameters<NonNullable<ProxyOptions['configure']>>[0]

      proxy['/api']?.configure?.(server, options)

      const request = server.web as () => void
      request()

      expect(options.target).not.toBe('http://localhost:8321')
      expect(options.target).toMatch(/^http:\/\/localhost:\d+$/)
    } finally {
      vi.unstubAllEnvs()
    }
  })
})

/**
 * The policy of the build of the frontend (GitHub issue #82).
 */
describe('the policy of the build of the frontend', () => {
  const config = viteConfig({ command: 'build', mode: 'production' }) as UserConfig

  it('injects the policy in the build', () => {
    expect(findPlugin(config.plugins, 'glitchvy-csp')).toBeDefined()
  })

  it('names every source of the connect-src with the syntax of a CSP', () => {
    const plugin = findPlugin(config.plugins, 'glitchvy-csp')
    const policy = policyOf(plugin as Plugin)
    const directive = policy.split('; ').find((part) => part.startsWith('connect-src '))

    expect(directive).toBeDefined()

    // A keyword without its quotes is not a source: a browser that reads
    // one ignores the whole directive.
    const sources = (directive ?? '').replace('connect-src ', '').split(' ')

    expect(sources.length).toBeGreaterThan(0)
    expect(sources).not.toContain('self')
    expect(sources).not.toContain('none')
  })
})
