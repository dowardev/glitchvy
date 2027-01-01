# Changelog

All notable changes to the `glitchvy` SDK are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- The credential headers a consumer puts in `context.data.headers` (`cookie`, `authorization`, `set-cookie`, `x-api-key`, `x-csrf-token`) were stored verbatim: the header scrubbing rules existed but nothing called them. The scrubber now applies them to any header bag in the tree (`data.headers`, `data.request.headers`, …), on top of the generic key rules. The SDK's own outbound auth header is built separately and is never touched.
- The bearer pattern redacted any word after `Bearer`, so ordinary prose such as `the bearer was a friend` became `the bearer [REDACTED] a friend`. Only credential-shaped runs are redacted now: a run of at least 16 characters, or one carrying a digit or a token symbol (`-._~+/=`), a string that is exactly a header value (`Bearer abc`), a run that follows a credential header label (`Authorization: Bearer abc`), and a quoted run (`"Bearer abc"`). JWTs, base64 padding and quoted fragments keep being redacted.
- A purely alphabetic bearer run was not redacted at all: `Bearer abcdefgh` was stored verbatim, because a real token can be eight lowercase letters long and the old rule only caught runs of 16 characters or more. A purely alphabetic run now counts as a credential from 8 characters on, while a shorter word stays readable (`Bearer token`, `the bearer xyzzy failed`) and a list of prose words keeps the longer ones readable (`Bearer authentication failed`).
- A bearer credential followed by a closing delimiter was not redacted: in `request failed (Bearer abcdefgh)` the run is `abcdefgh)`, the closing parenthesis broke the token shape and the credential was stored verbatim. The closing delimiters and the sentence punctuation are now set apart before the shape is judged and put back after the mask, so the text keeps its structure (`request failed (Bearer [REDACTED])`).
- The queue flush deleted every queued event before attempting delivery and put the failures back afterwards, so closing the tab or crashing in the middle of a flush lost the events that were dequeued but not yet re-queued. The flush now reads the queue without deleting and removes an event only after the backend accepted it; undelivered events simply stay queued.
- A payload the backend permanently rejects (a `422`, a `400`, a `401`) was re-queued and retried on every flush, forever, until the queue reached `maxQueueSize` and started dropping new events. A `4xx` outside the retryable set (`408`, `425`, `429`) is a permanent rejection now: the event is dropped instead of being persisted (the internal `send()` reports `dropped`), and the flush removes the queued event.
- Two overlapping flushes delivered the same queued event twice: the flush read the queue without reserving the events, so a second flush (another tab of the same app, or a flush racing the `online` listener) sent the event again and amplified the backend requests and the retries. A flush now claims the events it is about to deliver and releases the claim of every event it could not deliver, so an event reaches the backend once. A claim expires on its own when the tab that took it dies mid-flush. A claim belongs to the flush that took it, so a flush whose lease expired cannot release the claim a newer flush took over, and a flush that overlaps a running one waits for it and then drains the events queued meanwhile.

### Changed

- The toolchain that builds and tests the SDK is upgraded inside the ranges that `package.json` declares: `vite` 5.4.11 → 5.4.21, `vite-plugin-dts` 4.3.0 → 4.5.4, `vitest` 2.1.8 → 2.1.9, `@vitest/coverage-v8` 2.1.8 → 2.1.9, `typescript` 5.7.2 → 5.9.3 and `@types/node` 22.10.0 → 22.20.8. The published artifact does not change: the SDK declares no runtime dependency, and the advisories that remain in the tree belong to that toolchain.
- `flush()` drains the queue without deleting first, so an event that is still being delivered survives a crash. `flushQueue()` (internal) now reports `{ sent, requeued, dropped }` instead of `{ sent, requeued }`.
- `flushQueue()` (internal) claims the events it delivers instead of reading them without reserving them, and the read-without-reserving helper `peekAll()` (internal) is gone: the claim replaced it.

## [0.2.0] - 2026-11-08

> Hardening of `0.1.0` before it takes real traffic, tracked in [issue #6](https://gitlab.com/dowardev/glitchvy/-/issues/6).

### Changed (breaking)

- `shutdown()` is now async: it returns a `Promise<void>` instead of `void`. It drains the offline queue before it resets the state, so the events that were waiting are sent instead of being lost, and it never rejects (a failed flush keeps the events in IndexedDB for the next boot). **Callers that used the synchronous return value must `await` it** — `glitchvy.shutdown()` without `await` can end the process before the queue is flushed.

### Fixed

- The SDK `level` values did not match the backend enum. `reportError(err, ctx, 'warn')` was answered `422` and the event was lost, silently and forever (it was re-queued on every flush, permanently occupying a queue slot). The type now reaches the whole backend enum (`debug`, `info`, `warning`, `error`, `critical`), `warn` stays a public alias and is mapped to `warning` at the transport boundary.
- `shutdown()` did not flush, although the README said it did. See the breaking change above.
- `initErrorReporter()` in a runtime without a `window` permanently disabled auto-capture for that module instance. The hooks are now only marked as installed after the window check.

## [0.1.0] - 2026-10-27

> First release of the SDK, part of the first release of the monorepo, tracked in
> [LBDS-301](https://linear.app/dowardev/issue/LBDS-301/build-glitchvy-error-reporter-3-packages-sdk-laravel-sdk-admin-spa).

### Added

- Initial release of the framework-agnostic TypeScript SDK.
  - `initErrorReporter(config)` — bootstraps the reporter. Idempotent.
  - `reportError(err, context?, level?)` — reports a thrown value. Never throws: on a terminal failure the event is queued instead.
  - `setUserContext(partial)` / `clearUserContext()` — user context attached to every subsequent report.
  - `addBreadcrumb(message, data?)` — appends to the trail carried by the next reports.
  - `flush()` — force-flushes the offline queue. `getQueueSize()` — number of queued events.
  - `shutdown()` — tears down the auto-capture hooks and resets the state.
- Auto-capture of `window.onerror`, `unhandledrejection` and `console.error`, each individually toggleable through `capture`.
- Two-layer PII scrub:
  - A global set of default keys (passwords, tokens, Authorization headers and similar) redacted wherever they appear.
  - Consumer-supplied `redactFields`, applied only inside the subtrees named by `redactContexts`.
  - Bearer tokens found in string values are masked.
- Offline queue backed by IndexedDB, flushed on the `online` event, with exponential-backoff retry (`maxRetries`, `retryBaseMs`).
- Dual ESM + CJS build with TypeScript declarations shipped in the package.
- `getQueueStatus()` — `{ size, readable, error? }` for the offline queue. `readable: false` means IndexedDB could not be read, something `getQueueSize()` cannot express (it answers `0` for both "empty" and "unreadable").
- Reports made before `initErrorReporter()` are buffered (up to 20) and sent as soon as the SDK is initialized, instead of being dropped.

### Changed

- `ReportEvent.route` is now typed `string` rather than `string | null`. `readRoute()` always returns a string, falling back to `'/'` when there is no window, no location, or no pathname — the nullable type described a case the runtime cannot produce.

### Removed

- `ScreenshotMeta`. It was exported from the public API surface but referenced nowhere in the source or the tests, and described a screenshot-upload feature the SDK does not implement.

### Fixed

- Bearer tokens are redacted again. The redaction pattern only matched `[A-Za-z0-9._-]`, so a real JWT or base64 token (with `+`, `/` and `=`) was not masked and could reach the dashboard; the keyword check was also case-sensitive while the pattern was not.
- The offline queue cannot grow past `maxQueueSize` while flushing: re-queued failures are checked against the cap.
- A queued event is retried with the configured `maxRetries` / `retryBaseMs` when the queue is flushed, instead of a single attempt.
- A payload above the ~64KB `keepalive` limit is trimmed (oldest breadcrumbs first) instead of failing silently in the browser.
- A queue flush runs under a wall-clock budget; the events it could not attempt go back to the queue, so nothing is lost.
- A non-integer `entityId` is preserved as `entity_id_raw` in the context data instead of being dropped.
- A thrown non-Error value with a circular reference reports its own keys instead of `[object Object]`.
- The SDK now posts the payload shape the ingestion endpoint accepts. It sent a nested camelCase event while the endpoint validates a flat snake_case contract, so every report was rejected with HTTP 422 and nothing was ever ingested.
- `event_id` is a valid UUID even when `crypto.randomUUID` is unavailable (it is missing in non-secure contexts).

### Changed

- The length-limited fields of the ingest payload are truncated to the limits the endpoint enforces (`environment`, `app_version`, `route`, `error_name`, `error_type`, `entity_type`, `operation`).

