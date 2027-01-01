/**
 * The Content Security Policy of the build of the SPA (GitHub issue #82).
 *
 * The `connect-src` of the policy holds a list of CSP sources, and the
 * quotes of a keyword are part of that source: `self` is not a source,
 * `'self'` is. A browser that reads a source list without the quotes
 * ignores the whole directive, so the header that the build produces has
 * to name the sources with the syntax of a CSP.
 *
 * The declaration of the file of the mode holds the sources with the
 * syntax of a CSP (`VITE_GLITCHVY_CSP_CONNECT_SRC="'self'
 * https://errors.dowar.xyz"`), so the value of that declaration is read
 * literally: the parser of dotenv removes the quotes of a quoted value,
 * and those quotes are the syntax of the source list, not a wrapper of
 * it. The rest of the variables keep the semantics of dotenv.
 *
 * This module owns the variable of the policy and the normalization of
 * its value: the sources that a declaration already quotes keep their
 * quotes, and a keyword that arrives without them receives them.
 */

export const CSP_CONNECT_SRC_VARIABLE = 'VITE_GLITCHVY_CSP_CONNECT_SRC'

/**
 * The variables whose value is read literally: the syntax of the value is
 * part of the value, so the parser of dotenv does not touch it.
 *
 * The list comes from this module, the owner of the variable, so the
 * model of the variables and the policy cannot disagree about which
 * declarations are literal.
 */
export const CSP_LITERAL_VARIABLES: readonly string[] = [CSP_CONNECT_SRC_VARIABLE]

/**
 * The keywords of a source list: a keyword is only a source when it
 * carries its quotes.
 */
const CSP_KEYWORDS = new Set([
  'self',
  'none',
  'unsafe-inline',
  'unsafe-eval',
  'strict-dynamic',
  'report-sample',
  'unsafe-hashes',
  'wasm-unsafe-eval',
  'inline-speculation-rules',
])

/**
 * The value of a declaration without the quotes that wrap it.
 *
 * The quotes of a declaration are the wrapper of the value when the value
 * closes them at its end (`'self'` is the wrapper of `self`). A value
 * that keeps a quote open (`'self' https://errors.dowar.xyz`) is not
 * wrapped: the quote belongs to the source that it names.
 */
function unwrapQuotes(value: string): string {
  const quote = value[0]

  if ((quote !== '"' && quote !== "'") || value.length < 2) {
    return value
  }

  for (let index = 1; index < value.length; index += 1) {
    const char = value[index]

    if (char === '\\') {
      index += 1
      continue
    }

    if (char === quote) {
      return index === value.length - 1 ? value.slice(1, index) : value
    }
  }

  return value
}

/**
 * A source of the list, with the syntax of a CSP.
 *
 * A source that already carries its quotes keeps them, and a keyword that
 * arrives without them receives them: an unquoted keyword is not a
 * source. Every other source (an origin, a scheme, a wildcard) is named
 * the way it was declared.
 */
function cspSource(source: string): string {
  const quote = source[0]

  if ((quote === '"' || quote === "'") && source.length > 1 && source.endsWith(quote)) {
    return source
  }

  if (CSP_KEYWORDS.has(source.toLowerCase())) {
    return `'${source}'`
  }

  return source
}

/**
 * The sources of a declared value, with the syntax of a CSP.
 *
 * The value is a list: every source is named by its own token, and the
 * tokens that a declaration already quoted keep their quotes.
 */
export function cspSourceList(declared: string): string[] {
  const value = unwrapQuotes(declared.trim())

  if (value === '') {
    return []
  }

  return value
    .split(/\s+/)
    .filter((source) => source !== '')
    .map((source) => cspSource(source))
}

/**
 * The policy of the build, with the sources of `connect-src`.
 *
 * A value that names no source falls back to the self of the SPA: the
 * policy of a build always names the origin that serves it.
 */
export function cspPolicy(connectSrc: string): string {
  const sources = cspSourceList(connectSrc)
  const connect = sources.length > 0 ? sources.join(' ') : "'self'"

  return [
    "default-src 'self'",
    "script-src 'self'",
    "style-src 'self' 'unsafe-inline'",
    "img-src 'self' data: blob:",
    "font-src 'self' data:",
    `connect-src ${connect}`,
    "object-src 'none'",
    "base-uri 'self'",
    "form-action 'self'",
    "frame-ancestors 'none'",
  ].join('; ')
}

/**
 * The plugin of the policy.
 *
 * The policy is injected at build time (not as a static `<meta>` in
 * index.html) so the dev server keeps working: Vite's HMR needs inline
 * scripts and websockets, a production bundle does not.
 */
export function contentSecurityPolicy(connectSrc: string) {
  const policy = cspPolicy(connectSrc)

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
