// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

/**
 * PII scrubbing engine.
 *
 * Two layers:
 *   1. **Global** redact keys (built-in defaults like password, token, api_key)
 *      apply anywhere in the tree.
 *   2. **Contextual** redact keys (consumer's `redactFields`) apply **only inside**
 *      keys whose name is in `redactContexts` (or recursively inside one of them).
 *
 * Bearer tokens in string values are masked (replaced with `Bearer [REDACTED]`).
 */

import type { ScrubRules } from '../types.js';

const MASK = '[REDACTED]';
/**
 * The token run is "anything up to whitespace", so base64/JWT characters
 * (`+`, `/`, `=`) are covered. Quotes and backticks are excluded so a token
 * embedded in a quoted fragment does not swallow the surrounding punctuation.
 */
const BEARER_REGEX = /(Bearer)(\s+)([^\s"'`]+)/gi;
/** Case-insensitive presence check, matching the regex flags above. */
const BEARER_PRESENT_REGEX = /bearer\s/i;
/** Characters a credential run may be made of (RFC 6750 token / base64). */
const TOKEN_RUN_REGEX = /^[A-Za-z0-9\-._~+/]+=*$/;
/** A digit or a token-only symbol: prose words carry none of these. */
const TOKEN_CREDENTIAL_MARK_REGEX = /[0-9\-._~+/=]/;
/** Sentence punctuation trailing the run is not part of the credential. */
const TRAILING_PUNCTUATION_REGEX = /[.,;:!?]+$/;
/**
 * The closing delimiters and sentence punctuation that can trail a bearer
 * run are not part of the credential: `request failed (Bearer abcdefgh)`
 * carries the run `abcdefgh)`. They are split off before the credential
 * shape is judged and put back after the mask, so the delimiter does not
 * hide the credential and the text keeps its structure.
 */
const TRAILING_NOISE_REGEX = /[.,;:!?)\]}>]+$/;
/**
 * A credential header name followed by a colon right before the keyword:
 * `Authorization: Bearer abc`. The label is what makes the run a header
 * value instead of a word of the sentence.
 */
const HEADER_LABEL_REGEX =
  /(?:^|[\s;,(])(authorization|proxy-authorization|cookie|set-cookie|x-api-key|x-csrf-token|access-token|api-key|token)\s*:\s*$/i;
/**
 * A run this long counts as an opaque credential on its own, whatever
 * characters it uses.
 */
const MIN_OPAQUE_TOKEN_LENGTH = 16;
/**
 * The length at which a purely alphabetic run counts as a credential. Below
 * it, a run is a word of the sentence ("Bearer token", "the bearer xyzzy
 * failed") and stays readable; at or above it, the run is a credential
 * unless prose explicitly names it (see `PROSE_WORDS_AFTER_BEARER`).
 *
 * Eight is the shortest length that still catches a real token
 * (`Bearer abcdefgh`), and it is short enough that ordinary words such as
 * "token" or "denied" keep their readability.
 */
const MIN_ALPHABETIC_CREDENTIAL_LENGTH = 8;
/**
 * The words that ordinary prose puts right after "bearer" ("the bearer was a
 * friend", "Bearer authentication failed"). A run shorter than
 * `MIN_ALPHABETIC_CREDENTIAL_LENGTH` is prose on its own; this list names
 * the longer prose words, so "Bearer accepted" stays readable while
 * "Bearer abcdefgh" does not.
 */
const PROSE_WORDS_AFTER_BEARER = new Set<string>([
  'a',
  'accepted',
  'an',
  'and',
  'are',
  'as',
  'at',
  'authentication',
  'authorization',
  'authorized',
  'be',
  'been',
  'being',
  'but',
  'by',
  'can',
  'could',
  'credential',
  'credentials',
  'denied',
  'did',
  'do',
  'does',
  'error',
  'expired',
  'expected',
  'failed',
  'failure',
  'for',
  'from',
  'granted',
  'had',
  'has',
  'have',
  'header',
  'headers',
  'in',
  'included',
  'invalid',
  'is',
  'it',
  'its',
  'may',
  'might',
  'missing',
  'must',
  'needed',
  'no',
  'not',
  'obtained',
  'of',
  'on',
  'or',
  'permission',
  'permissions',
  'present',
  'presented',
  'provided',
  'received',
  'rejected',
  'refused',
  'refresh',
  'reissued',
  'released',
  'renewed',
  'required',
  'returned',
  'revoked',
  'rotated',
  'scheme',
  'session',
  'should',
  'supplied',
  'that',
  'the',
  'these',
  'this',
  'those',
  'to',
  'token',
  'tokens',
  'type',
  'undefined',
  'unknown',
  'unsupported',
  'unexpected',
  'unavailable',
  'valid',
  'value',
  'values',
  'was',
  'were',
  'will',
  'with',
  'would',
]);

/**
 * Whether the run that follows the `Bearer` keyword looks like a credential
 * rather than the next word of a sentence.
 */
function isCredentialShaped(run: string): boolean {
  const core = run.replace(TRAILING_PUNCTUATION_REGEX, '');
  if (core.length === 0) return false;
  if (!TOKEN_RUN_REGEX.test(core)) return false;
  if (core.length >= MIN_OPAQUE_TOKEN_LENGTH) return true;
  if (TOKEN_CREDENTIAL_MARK_REGEX.test(core)) return true;
  // A purely alphabetic run shorter than the credential threshold is a word
  // of the sentence: prose such as "Bearer token" stays readable.
  if (core.length < MIN_ALPHABETIC_CREDENTIAL_LENGTH) return false;
  // From that length on it counts as a credential unless prose names it.
  return !PROSE_WORDS_AFTER_BEARER.has(core.toLowerCase());
}

/**
 * Mask credential-shaped `Bearer <token>` runs. A run is redacted when it
 * looks like a token, when the string is exactly a header value
 * (`Bearer abc`), or when a credential header label precedes it
 * (`Authorization: Bearer abc`). Ordinary prose such as
 * `the bearer was a friend` is left alone.
 */
function maskBearer(value: string): string {
  if (!BEARER_PRESENT_REGEX.test(value)) return value;
  return value.replace(
    BEARER_REGEX,
    (
      match: string,
      keyword: string,
      gap: string,
      run: string,
      offset: number,
      whole: string,
    ) => {
      // Header-value form: the string is exactly `Bearer <run>` and nothing
      // else, so an opaque token is redacted regardless of its shape.
      const isHeaderValue =
        whole.slice(0, offset).trim() === '' &&
        whole.slice(offset + match.length).trim() === '';
      // Header form: a credential header label (`Authorization:`) right
      // before the keyword, so the run is a header value, not a word.
      const hasHeaderLabel = HEADER_LABEL_REGEX.test(whole.slice(0, offset));
      // Quoted form: the run sits between quotes (`"Bearer abc"`), which
      // marks a pasted value rather than a word of the sentence.
      const before = whole.slice(0, offset).trimEnd();
      const after = whole.slice(offset + match.length).trimStart();
      const isQuoted =
        before.length > 0 &&
        after.length > 0 &&
        /["'`]/.test(before[before.length - 1]!) &&
        before[before.length - 1] === after[0];
      // The closing delimiters and punctuation of the run are not part of
      // the credential: they are judged apart and put back after the mask.
      const suffix = run.match(TRAILING_NOISE_REGEX)?.[0] ?? '';
      const core = suffix ? run.slice(0, run.length - suffix.length) : run;
      if (isHeaderValue || hasHeaderLabel || isQuoted || isCredentialShaped(core)) {
        return `${keyword}${gap}${MASK}${suffix}`;
      }
      return match;
    },
  );
}

const DEFAULT_GLOBAL_REDACT_KEYS = new Set<string>([
  'password',
  'passwd',
  'secret',
  'token',
  'api_key',
  'apikey',
  'api-key',
  'access_token',
  'refresh_token',
  'credit_card',
  'creditcard',
  'card_number',
  'cardnumber',
  'cvv',
  'ssn',
  'tax_id',
]);

const DEFAULT_HEADER_REDACT_KEYS = new Set<string>([
  'cookie',
  'authorization',
  'set-cookie',
  'x-api-key',
  'x-csrf-token',
]);

export interface ScrubContext {
  globalRedactKeys: ReadonlySet<string>;
  contextualRedactKeys: ReadonlySet<string>;
  contextualParents: ReadonlySet<string>;
}

export function buildScrubContext(rules?: ScrubRules): ScrubContext {
  const globalRedactKeys = new Set<string>(DEFAULT_GLOBAL_REDACT_KEYS);
  const contextualRedactKeys = new Set<string>();
  const contextualParents = new Set<string>();
  if (rules?.redactFields) {
    for (const f of rules.redactFields) {
      if (typeof f === 'string') contextualRedactKeys.add(f.toLowerCase());
    }
  }
  if (rules?.redactContexts) {
    for (const c of rules.redactContexts) {
      if (typeof c === 'string') contextualParents.add(c.toLowerCase());
    }
  }
  return { globalRedactKeys, contextualRedactKeys, contextualParents };
}

function isPlainObject(v: unknown): v is Record<string, unknown> {
  return typeof v === 'object' && v !== null && !Array.isArray(v);
}

export function scrub(value: unknown, ctx: ScrubContext): unknown {
  return walk(value, ctx, false);
}

function walk(value: unknown, ctx: ScrubContext, insideContext: boolean): unknown {
  if (value === null || value === undefined) return value;
  if (typeof value === 'string') {
    return maskBearer(value);
  }
  if (typeof value !== 'object') return value;
  if (Array.isArray(value)) {
    return value.map((item) => walk(item, ctx, insideContext));
  }
  if (!isPlainObject(value)) return value;

  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(value)) {
    const kLower = k.toLowerCase();
    const nowInside = insideContext || ctx.contextualParents.has(kLower);
    if (ctx.globalRedactKeys.has(kLower)) {
      out[k] = MASK;
      continue;
    }
    if (nowInside && ctx.contextualRedactKeys.has(kLower)) {
      out[k] = MASK;
      continue;
    }
    // A header bag can be nested anywhere in the tree (`data.headers`,
    // `data.request.headers`, …): the credential headers are redacted by
    // key, whatever the depth.
    if (kLower === 'headers' && isPlainObject(v)) {
      out[k] = walk(scrubHeaderBag(v), ctx, nowInside);
      continue;
    }
    out[k] = walk(v, ctx, nowInside);
  }
  return out;
}

/**
 * Reserved for consumer-supplied headers carried in `context.data.headers`.
 * The SDK's own outbound headers must NOT go through this (the auth Bearer
 * MUST reach the server intact).
 */
export function scrubHeaders(
  headers: Record<string, string | undefined>,
): Record<string, string | undefined> {
  const out: Record<string, string | undefined> = {};
  for (const [k, v] of Object.entries(headers)) {
    if (DEFAULT_HEADER_REDACT_KEYS.has(k.toLowerCase())) {
      out[k] = MASK;
      continue;
    }
    out[k] = v;
  }
  return out;
}

/**
 * Apply {@link scrubHeaders} to a consumer-supplied header bag of unknown
 * shape. Anything that is not a plain object (a string, an array, a number)
 * is returned untouched, and entries whose value is not a string keep their
 * value: the header rules only decide by key name.
 */
export function scrubHeaderBag(value: unknown): unknown {
  if (!isPlainObject(value)) return value;
  const strings: Record<string, string | undefined> = {};
  for (const [k, v] of Object.entries(value)) {
    if (typeof v === 'string' || v === undefined) strings[k] = v;
  }
  const scrubbed = scrubHeaders(strings);
  const out: Record<string, unknown> = {};
  for (const [k, v] of Object.entries(value)) {
    out[k] = Object.prototype.hasOwnProperty.call(scrubbed, k) ? scrubbed[k] : v;
  }
  return out;
}
