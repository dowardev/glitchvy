// SPDX-FileCopyrightText: 2026 DowarDev
// SPDX-License-Identifier: AGPL-3.0-only

import { describe, it, expect } from 'vitest';
import { buildScrubContext, scrub, scrubHeaders } from '../src/core/scrub.js';

describe('scrub', () => {
  it('redacts default PII field names regardless of case AND context', () => {
    const ctx = buildScrubContext({
      redactFields: ['name'],
      redactContexts: [],
    });
    const out = scrub({ password: 'p', other: 'ok' }, ctx);
    expect(out).toEqual({ password: '[REDACTED]', other: 'ok' });
  });

  it('does NOT redact configured redactFields when no redactContexts is set', () => {
    const ctx = buildScrubContext({
      redactFields: ['name', 'amount'],
      redactContexts: [],
    });
    const out = scrub({ name: 'Comida', amount: 100, other: 'ok' }, ctx);
    expect(out).toEqual({ name: 'Comida', amount: 100, other: 'ok' });
  });

  it('redacts fields inside configured redactContexts (case-insensitive)', () => {
    const ctx = buildScrubContext({
      redactFields: ['name', 'amount'],
      redactContexts: ['entry'],
    });
    const out = scrub(
      { entry: { NAME: 'Comida', Amount: 100, other: 'ok' } },
      ctx,
    ) as { entry: Record<string, unknown> };
    expect(out.entry.NAME).toBe('[REDACTED]');
    expect(out.entry.Amount).toBe('[REDACTED]');
    expect(out.entry.other).toBe('ok');
  });

  it('redacts deeply nested fields inside configured contexts', () => {
    const ctx = buildScrubContext({
      redactFields: ['amount'],
      redactContexts: ['entry'],
    });
    const input = { entry: { line: { amount: 42, label: 'ok' } } };
    const out = scrub(input, ctx) as { entry: { line: { amount: string; label: string } } };
    expect(out.entry.line.amount).toBe('[REDACTED]');
    expect(out.entry.line.label).toBe('ok');
  });

  it('redacts fields inside configured contexts, leaves root-level non-context fields alone', () => {
    const ctx = buildScrubContext({
      redactFields: ['name', 'amount', 'notes'],
      redactContexts: ['entry', 'supplier', 'account'],
    });
    const input = {
      entry: { id: 1, name: 'Comida', other: 'kept' },
      supplier: { name: 'Acme', notes: 'top' },
      balance: 100,        // not in redactFields, not in any context → kept
      meta: { name: 'untouched at root' },  // 'meta' is not a context, but 'name' is in redactFields;
                                          // since we are outside any context, 'name' is kept here
    };
    const out = scrub(input, ctx) as Record<string, unknown>;
    const entry = out.entry as Record<string, unknown>;
    expect(entry.id).toBe(1);
    expect(entry.name).toBe('[REDACTED]');
    expect(entry.other).toBe('kept');
    const supplier = out.supplier as Record<string, unknown>;
    expect(supplier.name).toBe('[REDACTED]');
    expect(supplier.notes).toBe('[REDACTED]');
    expect(out.balance).toBe(100);
    const meta = out.meta as Record<string, unknown>;
    expect(meta.name).toBe('untouched at root');
  });

  it('redacts Bearer tokens inside string values', () => {
    const ctx = buildScrubContext();
    const out = scrub(
      { msg: 'failed: Bearer abc.def-ghi_123 something else' },
      ctx,
    ) as Record<string, string>;
    expect(out.msg).toBe('failed: Bearer [REDACTED] something else');
  });

  it('redacts a JWT bearer token with base64 padding and +/ characters', () => {
    const ctx = buildScrubContext();
    const token = 'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxMjMifQ.abc+/def==';
    const out = scrub(
      { msg: `failed: Bearer ${token} end` },
      ctx,
    ) as Record<string, string>;
    expect(out.msg).toBe('failed: Bearer [REDACTED] end');
    expect(out.msg).not.toContain('abc+/def==');
  });

  it('redacts a lowercase bearer token', () => {
    const ctx = buildScrubContext();
    const out = scrub(
      { msg: 'failed: bearer eyJhbGciOiJIUzI1NiJ9.abc+/def==' },
      ctx,
    ) as Record<string, string>;
    expect(out.msg).toBe('failed: bearer [REDACTED]');
  });

  it('does not swallow surrounding quotes when redacting a bearer token', () => {
    const ctx = buildScrubContext();
    const out = scrub(
      { msg: 'header was "Bearer eyJhbGciOiJIUzI1NiJ9.abc+/def==" and failed' },
      ctx,
    ) as Record<string, string>;
    expect(out.msg).toBe('header was "Bearer [REDACTED]" and failed');
  });

  it('redacts a short token that follows a credential header label', () => {
    const ctx = buildScrubContext();
    expect(scrub({ msg: 'Authorization: Bearer abc' }, ctx)).toEqual({
      msg: 'Authorization: Bearer [REDACTED]',
    });
    expect(scrub({ msg: 'Cookie: Bearer abc' }, ctx)).toEqual({
      msg: 'Cookie: Bearer [REDACTED]',
    });
  });

  it('redacts a quoted short token', () => {
    const ctx = buildScrubContext();
    expect(scrub({ msg: 'was "Bearer abc" here' }, ctx)).toEqual({
      msg: 'was "Bearer [REDACTED]" here',
    });
  });

  it('redacts the credential headers of a nested header bag', () => {
    const ctx = buildScrubContext();
    const out = scrub(
      {
        request: {
          headers: { Authorization: 'Bearer abc', Cookie: 'session=abc', 'X-Custom': 'ok' },
        },
      },
      ctx,
    ) as { request: { headers: Record<string, string> } };
    expect(out.request.headers).toEqual({
      Authorization: '[REDACTED]',
      Cookie: '[REDACTED]',
      'X-Custom': 'ok',
    });
  });

  it('does not redact ordinary prose that follows the word "bearer"', () => {
    const ctx = buildScrubContext();
    expect(scrub({ msg: 'the bearer was a friend' }, ctx)).toEqual({
      msg: 'the bearer was a friend',
    });
    expect(scrub({ msg: 'Bearer authentication failed' }, ctx)).toEqual({
      msg: 'Bearer authentication failed',
    });
    expect(scrub({ msg: 'the bearer of the news.' }, ctx)).toEqual({
      msg: 'the bearer of the news.',
    });
  });

  it('redacts a value that starts with "Bearer " even when the token is opaque', () => {
    const ctx = buildScrubContext();
    const out = scrub({ msg: 'Bearer abcdefgh' }, ctx) as Record<string, string>;
    expect(out.msg).toBe('Bearer [REDACTED]');
  });

  it('redacts an alphabetic bearer run that reaches the credential length', () => {
    const ctx = buildScrubContext();
    expect(scrub({ msg: 'request failed: Bearer abcdefgh' }, ctx)).toEqual({
      msg: 'request failed: Bearer [REDACTED]',
    });
    expect(scrub({ msg: 'the bearer zyxwvutsrq failed' }, ctx)).toEqual({
      msg: 'the bearer [REDACTED] failed',
    });
  });

  it('keeps short alphabetic prose after the keyword readable', () => {
    const ctx = buildScrubContext();
    expect(scrub({ msg: 'request failed: Bearer token' }, ctx)).toEqual({
      msg: 'request failed: Bearer token',
    });
    expect(scrub({ msg: 'the bearer xyzzy failed' }, ctx)).toEqual({
      msg: 'the bearer xyzzy failed',
    });
  });

  it('redacts a bearer credential followed by a closing delimiter', () => {
    const ctx = buildScrubContext();
    expect(scrub({ msg: 'request failed (Bearer abcdefgh)' }, ctx)).toEqual({
      msg: 'request failed (Bearer [REDACTED])',
    });
    expect(scrub({ msg: 'request failed [Bearer abcdefgh]' }, ctx)).toEqual({
      msg: 'request failed [Bearer [REDACTED]]',
    });
    expect(scrub({ msg: 'request failed {Bearer abcdefgh}' }, ctx)).toEqual({
      msg: 'request failed {Bearer [REDACTED]}',
    });
  });

  it('redacts a long opaque token run that follows the keyword', () => {
    const ctx = buildScrubContext();
    const out = scrub(
      { msg: 'token: Bearer abcdefghijklmnopqrst done' },
      ctx,
    ) as Record<string, string>;
    expect(out.msg).toBe('token: Bearer [REDACTED] done');
  });

  it('walks arrays element-wise', () => {
    const ctx = buildScrubContext();
    const out = scrub(
      { items: [{ token: 'a' }, { token: 'b' }] },
      ctx,
    );
    expect(out).toEqual({ items: [{ token: '[REDACTED]' }, { token: '[REDACTED]' }] });
  });

  it('preserves non-object non-string non-array values', () => {
    const ctx = buildScrubContext();
    expect(scrub(42, ctx)).toBe(42);
    expect(scrub(true, ctx)).toBe(true);
    expect(scrub(null, ctx)).toBe(null);
    expect(scrub(undefined, ctx)).toBe(undefined);
  });

  it('does not mutate the input', () => {
    const ctx = buildScrubContext();
    const input = { name: 'Comida' };
    const snapshot = JSON.stringify(input);
    scrub(input, ctx);
    expect(JSON.stringify(input)).toBe(snapshot);
  });

  describe('scrubHeaders', () => {
    it('redacts credential headers', () => {
      const out = scrubHeaders({
        Authorization: 'Bearer xxx',
        Cookie: 'session=abc',
        'X-API-Key': 'k',
        'Content-Type': 'application/json',
      });
      expect(out).toEqual({
        Authorization: '[REDACTED]',
        Cookie: '[REDACTED]',
        'X-API-Key': '[REDACTED]',
        'Content-Type': 'application/json',
      });
    });

    it('passes through other header keys unchanged', () => {
      const out = scrubHeaders({ 'X-Custom': 'ok' });
      expect(out).toEqual({ 'X-Custom': 'ok' });
    });
  });
});
