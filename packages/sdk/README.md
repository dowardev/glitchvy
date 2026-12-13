# `@dowardev/glitchvy` (SDK)

> Minimalist error reporter SDK. Framework-agnostic. POSTs errors to your glitchvy SaaS ingestion URL.
> You wire it into your app's UI — it has **no UI of its own**.

[![License: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](https://www.gnu.org/licenses/agpl-3.0)

## What it does

- **Auto-capture** of `window.onerror`, `unhandledrejection`, and a `console.error` patch.
- **Manual report API**: `reportError(error, context)` from any `catch` site.
- **PII scrubbing** before the event leaves the device (configurable rules).
- **Offline queue** in IndexedDB — if your backend or the network is down, the error is persisted and flushed when connectivity returns.
- **Exponential-backoff retry** with bounded attempts before queueing.

This package has **no UI**. Wrapping these primitives in your framework (Vue 3 / Ionic, React, vanilla) is the consumer's job.

## Install

```bash
pnpm add @dowardev/glitchvy
# or, in the monorepo during dev:
pnpm add "workspace:*" --filter <your-app>
```

## Quick start

```ts
// main.ts (or wherever you bootstrap the app)
import { initErrorReporter, reportError, setUserContext } from '@dowardev/glitchvy';

initErrorReporter({
  ingestionUrl: 'https://errors.dowar.xyz/api/glitchvy/errors', // SaaS URL
  apiKey: 'gv_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',          // per-project
  appVersion: '0.78.0',
  environment: 'production',
  scrubRules: {
    redactFields: ['name', 'amount', 'balance', 'notes'],
    redactContexts: ['entry', 'supplier', 'account'],
  },
});

setUserContext({ userId: '42' });

try {
  await saveBudget(data);
} catch (err) {
  await reportError(err, {
    entityType: 'budget_entry',
    entityId: 42,
    operation: 'create',
  });
}
```

In a Vue 3 + Ionic app:

```vue
<template>
  <ion-button @click="onReport">Reportar este error</ion-button>
</template>

<script setup lang="ts">
import { reportError } from '@dowardev/glitchvy';
const onReport = async () => {
  try {
    throw new Error('Manually reported from the demo button');
  } catch (e) {
    await reportError(e, { entityType: 'budget_entry' });
  }
};
</script>
```

## Public API

| Symbol | Kind | Description |
|---|---|---|
| `initErrorReporter(config)` | fn | Bootstraps the SDK. Idempotent; safe to call once. |
| `reportError(errorOrMessage, context?)` | fn (async) | Reports an error and returns a `Promise`. Failures are queued, not thrown. Called before `initErrorReporter`, the event is buffered (up to 20) and sent once the SDK is initialized. The optional third argument is the level: `debug`, `info`, `warning`, `error` or `critical`. `warn` is accepted as an alias for `warning` and is sent as `warning`. |
| `setUserContext(partial)` | fn | Adds/overrides user context fields. |
| `clearUserContext()` | fn | Clears the user context. |
| `addBreadcrumb(message, data?)` | fn | Trail of events leading to an error (manual). |
| `flush()` | fn | Forces an immediate drain of the offline queue. |
| `getQueueSize()` | fn | Number of events currently persisted offline. A `0` is ambiguous (it also means the queue could not be read) — use `getQueueStatus()` when that matters. |
| `getQueueStatus()` | fn (async) | `{ size, readable, error? }` for the offline queue. `readable: false` means IndexedDB could not be read at all. |
| `shutdown()` | fn (async) | Tears down auto-capture hooks, flushes the offline queue, and resets state. Mainly for tests / HMR. Safe to call when never initialized. |

## Configuration

```ts
interface InitConfig {
  /** Required. The SaaS ingestion endpoint. */
  ingestionUrl: string;
  /** Required. Per-project API key (Bearer token). */
  apiKey: string;
  /** Required. The consumer app's version. */
  appVersion: string;
  /** Required. Free-form environment label. */
  environment: string;

  /** Optional. Scrub rule set; defaults redact common PII. */
  scrubRules?: ScrubRules;

  /** Optional. Max in-memory + IDB-queued events retained. Default 100. */
  maxQueueSize?: number;
  /** Optional. Per-event retry budget. Default 3. */
  maxRetries?: number;
  /** Optional. Backoff base in ms. Default 1000 (doubles each attempt). */
  retryBaseMs?: number;

  /** Optional. Suppress auto-capture. Default: capture everything. */
  capture?: {
    onerror?: boolean;
    unhandledrejection?: boolean;
    consoleError?: boolean;
  };

  /** Optional. Screenshot upload endpoint (used by future SDK helpers). */
  screenshotUploadUrl?: string;
}

interface ErrorContext {
  entityType?: string;
  entityId?: string | number;
  operation?: string;
  tags?: Record<string, string>;
  data?: Record<string, unknown>;
}

interface ScrubRules {
  /** Keys to redact **anywhere inside** the listed contexts. */
  redactFields?: string[];
  /** Top-level subtrees where redactFields apply. */
  redactContexts?: string[];
}
```

### Scrub rules

By default, the following are always redacted (you don't need to configure them):

- Credential headers inside any `headers` object of the tree (`context.data.headers`, `context.data.request.headers`, …): `cookie`, `authorization`, `set-cookie`, `x-api-key`, `x-csrf-token`. The SDK's own outbound headers are never touched.
- Field names (case-insensitive, anywhere in the tree): `password`, `passwd`, `secret`, `token`, `api_key`, `apikey`, `api-key`, `access_token`, `refresh_token`, `credit_card`, `creditcard`, `card_number`, `cardnumber`, `cvv`, `ssn`, `tax_id`.
- `Bearer <token>` in `string` fields, when the run after the keyword looks like a credential: at least 16 characters, or containing a digit or one of `-._~+/=`. A purely alphabetic run counts as a credential from 8 characters on (`Bearer abcdefgh`), while a shorter word stays readable (`Bearer token`); a list of prose words keeps the longer ones readable too (`Bearer authentication failed`). The closing delimiters and the sentence punctuation are set apart before the shape is judged and put back after the mask, so `request failed (Bearer abcdefgh)` becomes `request failed (Bearer [REDACTED])`. It is also redacted when the string is exactly a header value (`Bearer abc`), when a credential header label precedes it (`Authorization: Bearer abc`), or when the run is quoted (`"Bearer abc"`). Ordinary prose such as `the bearer was a friend` is left alone.

Configured rules look like:

```ts
scrubRules: {
  redactFields:   ['name', 'amount', 'balance', 'notes'],
  redactContexts: ['entry', 'supplier', 'account'],
}
```

Given input `{ entry: { name: 'foo' }, balance: 100 }`, the output is `{ entry: { name: '[REDACTED]' }, balance: 100 }`. The root `balance` is left alone because it isn't inside a configured context.

## Failure semantics

- `reportError(...)` **never throws**. A failing POST retries with exponential backoff; after the budget is exhausted, the event is persisted in the IndexedDB queue and the SDK keeps trying on the browser `online` event.
- A queued event is removed from the queue only once the backend accepted it, so closing the tab mid-flush does not lose it.
- Overlapping flushes never deliver the same event twice: a flush claims the events it is about to send and releases the claim of the ones it could not deliver, so a second tab of the same app (or a flush racing the `online` listener) does not send it again. A claim expires on its own if the tab that took it dies mid-flush.
- A claim belongs to the flush that took it: a flush whose lease already expired cannot release the claim a newer flush took over, and a flush that overlaps a running one waits for it and then drains the events that were queued meanwhile.
- A `4xx` the backend will never accept (a `422`, a `400`, a `401`) is a permanent rejection: the event is dropped instead of being retried forever. `429`, `408` and `425` stay retryable.
- The SDK does **not** modify your original error object.

## Browser support

Modern evergreen browsers + Node 18+ for SSR consumers (TypeScript types only — the runtime needs `window`, `navigator`, `fetch`, and `IndexedDB`).

## License

GNU Affero General Public License v3.0 (`AGPL-3.0-only`). See [LICENSE](../../LICENSE).

Copyright (C) 2026 DowarDev. SPDX-License-Identifier: AGPL-3.0-only.
