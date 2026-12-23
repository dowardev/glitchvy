# Changelog

All notable changes to the monorepo will be documented in this file.

This file is the general index of the monorepo: it says what changed in the product, without the technical detail of each piece. The detail of every change lives in the changelog of the piece it belongs to:

- `back/CHANGELOG.md` — `dowardev/glitchvy-server` (Laravel)
- `front/CHANGELOG.md` — `glitchvy-admin` (Vue 3 + Ionic)
- `packages/sdk/CHANGELOG.md` — `@dowardev/glitchvy` (SDK)

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

> Unreleased changes of the monorepo: the server (`dowardev/glitchvy-server`), the admin SPA (`glitchvy-admin`) and the SDK (`@dowardev/glitchvy`). The grouping of the errors is tracked in [issue #34](https://github.com/dowardev/glitchvy/issues/34).

### Added

- Error grouping, tracked in [issue #34](https://github.com/dowardev/glitchvy/issues/34): the server groups the events that share a fingerprint into issues, so the admin triages a dozen real problems instead of an infinite list of events, and the admin SPA shows the issues of a project instead of its raw events (the raw stream stays reachable at `/errors`). Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- Demo data: the server can seed a demo project with 100 events of 7 failures grouped into 7 issues (`php artisan glitchvy:demo-data`), and the admin SPA has a button that asks the server for it in the development build. Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- Deployment tooling: a first-run configuration script, a local deploy script, the `deploy` and `rollback` stages of the CI, and the deployment guide. Detail: `back/CHANGELOG.md`.
- Project ownership, tracked in [issue #2](https://gitlab.com/dowardev/glitchvy/-/issues/2): a project belongs to an admin and the admin endpoints are scoped by that relation, so a project of another admin answers `404`. Detail: `back/CHANGELOG.md`.
- Error report ownership, tracked in [issue #7](https://gitlab.com/dowardev/glitchvy/-/issues/7): the endpoints of the error reports are scoped by the same relation. Detail: `back/CHANGELOG.md`.

### Changed

- The admin session lives in an httpOnly cookie instead of a token kept in `localStorage`, and the SPA restores it when it boots. Detail: `front/CHANGELOG.md`.
- The queue of the SDK changed shape: `flush()` drains the queue without deleting it and the internal `flushQueue()` now reports `{ sent, requeued, dropped }` and claims the events it delivers instead of reserving them on the read (`peekAll()` is gone). Detail: `packages/sdk/CHANGELOG.md`.

### Security

- The ingestion endpoints have a rate limit per project and the admin login has a throttle, so the API key of a consumer and the credentials of an admin cannot be brute-forced. Detail: `back/CHANGELOG.md`.
- The production build of the SPA carries a strict Content-Security-Policy (`script-src 'self'`, no inline script, `frame-ancestors 'none'`). Detail: `front/CHANGELOG.md`.
- The credentials are masked on both layers: the server scrubs the free-form columns of the events it stores with the same rules as the SDK, and the SDK masks the credential headers and the credential-shaped bearer runs without redacting the ordinary prose. Detail: `back/CHANGELOG.md` and `packages/sdk/CHANGELOG.md`.

### Fixed

- The demo data can no longer take over the data of an ordinary project: the demo projects carry a marker of their own, the adoption of the projects of the versions before that marker is the explicit act of the operator, and a named project that does not own the whole dataset of the demo is refused without touching its data. Detail: `back/CHANGELOG.md`.
- The grouping survives concurrency and interruptions: the counters of an issue and the events it holds are written in one transaction, the level of an issue only goes up, and the metadata of the latest event has a single writer. Detail: `back/CHANGELOG.md`.
- The ingest tells the truth about the conflicts: an event id that belongs to another project answers `409` instead of `404`, the backfill repairs only the project it was asked about, its dry run writes nothing, and the events that already existed are grouped with an idempotent command. Detail: `back/CHANGELOG.md`.
- The deploy pipeline refuses an empty or invalid private key with an explicit message, instead of failing later with an opaque key error. Detail: `back/CHANGELOG.md`.
- The SDK no longer loses the events that a crash left in the queue, does not retry forever a payload that the backend rejected for good, and does not deliver the same event twice when two flushes overlap. Detail: `packages/sdk/CHANGELOG.md`.
- The masking of the SDK became exact: the credential headers of a consumer (`cookie`, `authorization`, `set-cookie`, `x-api-key`, `x-csrf-token`) are scrubbed wherever they appear in the payload, only credential-shaped bearer runs are redacted (an alphabetic run of eight characters or more counts as one), and the closing delimiters are set apart before the shape is judged, so the ordinary prose is no longer mangled and a short token is still masked. Detail: `packages/sdk/CHANGELOG.md`.
- The admin SPA keeps the issues it had loaded when a request fails, shows the last status the admin asked for when two changes of the same issue overlap, and asks again for the page that failed when the retry is pressed. Detail: `front/CHANGELOG.md`.

## [0.2.0] - 2026-11-08

> Release of `@dowardev/glitchvy` 0.2.0 (the SDK), with the hardening of `v0.1.0`, tracked in [issue #6](https://gitlab.com/dowardev/glitchvy/-/issues/6). The server and the admin SPA keep their own versions and changelogs.

The detail of this release is in `packages/sdk/CHANGELOG.md`.

### Changed (breaking)

- `shutdown()` is now async: it returns a `Promise<void>` instead of `void`. It drains the offline queue before it resets the state, so the events that were waiting are sent instead of being lost, and it never rejects (a failed flush keeps the events in IndexedDB for the next boot). Callers that used the synchronous return value must `await` it: `glitchvy.shutdown()` without `await` can end the process before the queue is flushed.

### Fixed

- The SDK `level` values did not match the backend enum. `reportError(err, ctx, 'warn')` was answered `422` and the event was lost, silently and forever (it was re-queued on every flush). The type now reaches the whole backend enum (`debug`, `info`, `warning`, `error`, `critical`), `warn` stays a public alias and is mapped to `warning` at the transport boundary.
- `shutdown()` did not flush, although the README said it did. See the breaking change above.
- `initErrorReporter()` in a runtime without a `window` permanently disabled auto-capture for that module instance. The hooks are now only marked as installed after the window check.

## [0.1.0] - 2026-10-27

> First release: the SDK, the Laravel SaaS and the admin SPA. Work tracked against [LBDS-301](https://linear.app/dowardev/issue/LBDS-301/build-glitchvy-error-reporter-3-packages-sdk-laravel-sdk-admin-spa).

The detail of each piece is in its own changelog: `back/CHANGELOG.md` (server),
`front/CHANGELOG.md` (admin SPA) and `packages/sdk/CHANGELOG.md` (SDK).

### Added

**`glitchvy`** — error reporting SaaS (Sentry-like). Three shipped entities, each with its own changelog:

- **`@dowardev/glitchvy`** SDK (npm, framework-agnostic TypeScript) — `packages/sdk/`
  - `initErrorReporter(config)`, `reportError(err, context, level)`, `setUserContext` / `clearUserContext`, `addBreadcrumb`, `flush`, `getQueueSize`, `getQueueStatus`, `shutdown`
  - Auto-capture: `window.onerror`, `unhandledrejection`, `console.error` patch
  - Scrub: default PII globals (passwords, tokens, Authorization headers) + per-context `redactFields` inside `redactContexts`
  - Offline queue (IndexedDB) with `online`-event flush and exponential-backoff retry
  - ESM + CJS dual build, TypeScript types shipped
- **`dowardev/glitchvy-server`** (Laravel 13+ standalone multi-tenant SaaS) — `back/`
  - Multi-tenant: `projects`, `api_keys` (hashed), `users` (admin via Sanctum), `error_reports` (with `project_id` FK), `error_screenshots`
  - Endpoints: SDK auth (Bearer per-project API key) for ingestion; Sanctum token for admin
  - Events: `Glitchvy\Events\ErrorReported`
  - Commands: `glitchvy:create-project`, `glitchvy:create-api-key`, `glitchvy:create-admin`, `glitchvy:prune --days=N [--dry-run]`
- **`glitchvy-admin`** (Vue 3 + Ionic 9 SPA) — `front/`
  - Login (Sanctum), Projects, Project detail (with API keys), Error list, Error detail
  - Error status workflow: `open` → `in_progress` → `resolved`, plus `ignored`
  - Screenshot viewer; Pinia stores; typed API client; Ionic CLI project (`ionic s`)
- **Examples** — `examples/`
  - `vanilla-consumer/` (HTML + JS, no framework) and `vue-consumer/` (Vue 3 + Ionic), both depending on the SDK through `workspace:*`

### Changed

- The service is multi-tenant, operated by DowarDev. The SDK is the only thing a consumer installs; `back/` and `front/` are the SaaS itself, not packages.
- The admin SPA sticks to stock Ionic: no `<style>` blocks, only Ionic utility classes and components. The project configuration files match the `ionic start` / `composer create-project` output.
- The error status workflow is `open` → `in_progress` → `resolved`, with `ignored`. The earlier Sentry-style `triaged` / `closed` values are gone from the schema, the model and the API.

### Fixed

- The admin SPA could not navigate at all. A successful login left the page on `/login` with *"Cannot read properties of undefined (reading 'push')"*, and the error detail view threw *"Cannot read properties of undefined (reading 'params')"*. `useRouter()` and `useRoute()` resolve to `undefined` inside a view rendered by the Ionic router outlet, because vue-router 5 resolves its injections from the `RouterView` component. Navigation now goes through `useIonRouter()`, and the route parameters arrive as props.
- The Sanctum token is persisted and sent with every authenticated request. It was discarded at login, so every call after it went out unauthenticated.
- The project list renders and creating a project works. The endpoint returned a cursor paginator where the SPA expected a plain array.
- The admin SPA can list the API keys it created; the listing was a stub that never called the API.
- The admin build is green — `vue-tsc` rejected nine type errors that would have failed the CI build job.
- API key authentication checks every key sharing the queried prefix, and `api_keys.key_prefix` is now unique, so two colliding keys can no longer make one of them unusable.
- Ingesting the same `event_id` twice is deduplicated instead of crashing, and `event_reports.event_id` can no longer be null.
- Creating a project no longer fails with a 500 when two requests race for the same name.
- The SDK now redacts real bearer tokens (JWT, base64), which could previously be stored in the error panel.
- Errors reported before the SDK is initialized are no longer lost.
- The offline queue respects its configured size and stops retrying forever.
- The SDK now sends the data format the service accepts: until now every report was rejected and no error reached the panel.

### Security

- Per-project API key (hashed in storage) for SDK → server ingestion
- Sanctum token for admin auth
- Screenshots stored on a private disk and served only through an authenticated endpoint
- The API key listing never exposes the plaintext key — it is shown once, at creation time

### Repo layout

The three top-level directories mirror the runtime split:

- `packages/sdk/` — the only publishable thing (`@dowardev/glitchvy` npm SDK)
- `front/` — the admin SPA (Vue 3 + Ionic, served by the SaaS)
- `back/` — the SaaS server (Laravel 13+ standalone, multi-tenant)

## [0.0.0] - 2026-10-10

> Repository scaffolded. No released code yet.
