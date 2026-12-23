# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

> Unreleased changes of `dowardev/glitchvy-server` (Laravel) and `glitchvy-admin` (Vue 3 + Ionic), tracked in [issue #6](https://gitlab.com/dowardev/glitchvy/-/issues/6).

### Added

**Deployment tooling**

- `setup.sh`: the first-run configuration of the server (backend env from the templates, `APP_KEY`, migrations, storage link, the optional admin user and a health-check report). It is uploaded by the deploy script but never executed automatically, because it prompts for secrets.
- `scripts/deploy/deploy.sh`: the local deploy (checks, build, upload over SSH, remote migrations and caches) with its configuration in `scripts/deploy/deploy.conf` and the host values in the gitignored `scripts/deploy/.env`.
- `.gitlab-ci.yml`: the `deploy` and `rollback` stages, running on semver tags.
- `DEPLOY.md`: the deployment guide (first run, local deploy, CI deploy, rollback, configuration reference and troubleshooting).
- `setup.sh` restricts the server environment file and its backups to the owner (`chmod 600`): on a
  shared host the default permissions left the database password, the application key and the mail
  credentials readable by any other user of the machine.

**`dowardev/glitchvy-server`** (Laravel)

- Issue grouping, tracked in [issue #34](https://github.com/dowardev/glitchvy/issues/34): the events are grouped into issues on the server, so the admin triages a dozen real problems instead of an infinite list of events. Every ingested event is resolved into an issue inside the same transaction that writes it, and the key of the group is a fingerprint computed from the error type and the normalized top frames of the stack trace (no line numbers, no timestamps, no addresses), so the same failure keeps its group across a deploy and a client that does not use the SDK groups the same way. An issue holds the number of events, the number of affected users (counted exactly, through a pivot of the distinct users, so a user that hits the same issue ten times is counted once), the level of its most severe event and the first and the last time it was seen. The events that already existed are grouped with `php artisan glitchvy:backfill-issues`, an idempotent command that rebuilds the counters it touches. The admin API gains `GET /api/glitchvy/issues`, `GET /api/glitchvy/issues/{id}` and `PATCH /api/glitchvy/issues/{id}/status`, scoped by project ownership like the error endpoints, and the detail of an event now carries the status of its issue.
- Demo data for the admin SPA: `php artisan glitchvy:demo-data` seeds a sandbox project (`demo-app`) with 100 events of 7 different failures, grouped into 7 issues, and the admin that owns it (`demo@glitchvy.test` / `demo1234`). It is a local sandbox tool: it rewrites only the rows of the demo project, so it can be run as many times as needed without duplicating the data, and it never touches the data of another project.
- The demo data landed in the database that the application uses, so it needed a configured database to be reachable and it was impossible to run it in a sandbox without touching the real one. The demo lives in its own sandbox now: by default the command writes in the `demo` connection, a SQLite file of its own (`back/database/demo.sqlite`), creates the file and its schema on the first run, and prints the commands that run the application against it. `--database=<connection>` seeds another connection on purpose.
- The atomicity of the demo data was not the one it claimed: the transaction of the rebuild started after the demo account was created or its password changed and after the demo project was created, so a failure in the middle of the build left a half built demo project, a demo account and a changed password behind. The whole command is one transaction now, and the summary is printed after the commit, so the demo never announces data that was rolled back.
- Guards of the demo data: the command refuses to run in the `production` environment, refuses an empty `--password`, refuses an empty `--database` or a connection that does not exist, refuses to take over a project that already uses the slug `demo-app` or an account that is not the demo one, never prints the password, and rebuilds the demo inside one transaction.
- The report of `glitchvy:demo-data` published the default password of the demo admin on every run, so a run with `--password` (or with `GLITCHVY_DEMO_PASSWORD`) reported credentials that could not log in, and it broke the guarantee that the command never prints a password. The report names the account and where its password comes from now, and it publishes the password itself never.
- A connection whose SQLite path is empty was refused only in the `demo` connection: seeded on purpose, it failed with the error of the driver instead of saying what to change, and the warning of the report covered a branch that could never be reached, because a path that is empty is not a file the driver can open. Every connection without a file is refused now with the same actionable message, and the report warns about the in-memory databases, which are the case that really reaches it.

- Project ownership, tracked in [issue #2](https://gitlab.com/dowardev/glitchvy/-/issues/2): a project belongs to an admin, and the admin project endpoints (`GET`/`POST /api/projects`, `GET`/`POST /api/projects/{id}/api-keys`) are scoped by the authenticated admin. A project of another admin answers `404`, so the caller cannot learn that it exists. The projects that already existed are assigned to the operator (the first admin) by the migration, so none of them is left unreachable. The admin SPA reads the same scoped endpoints, so its project list and API key listing are scoped by the same relation.
- Error report ownership, tracked in [issue #7](https://gitlab.com/dowardev/glitchvy/-/issues/7): the error report endpoints (`GET /api/glitchvy/errors`, `GET /api/glitchvy/errors/{id}`, `PATCH /api/glitchvy/errors/{id}/status`, `GET /api/glitchvy/errors/{id}/screenshot`) are scoped by the same relation, since a report belongs to a project. The listing holds only the reports of the projects the authenticated admin owns (plus the ones nobody owns), and a report of a project of another admin answers `404`.
- The server scrubs the free-form columns of an ingested error report (`data`, `user_payload`, `breadcrumbs`) before storing them, with the same rules as the SDK's client-side scrubber. The SDK's scrubber was the only PII boundary in the product, so anything it did not redact — or anything a client that does not use the SDK sent — was stored verbatim and shown in the dashboard.

### Fixed
- The deploy pipeline now refuses an empty or invalid private key with an explicit message. Before, the
  runner installed the empty or bogus content as the ssh identity and the job died later with an opaque
  key error.

**`dowardev/glitchvy-server`** (Laravel)

- The demo data was recognized by the slug of its project, so it could destroy the data of an ordinary project of the admin that seeded it. The projects carry a marker of demo now, the demo only wipes a project that carries it, and the creation of the demo project survives a race for its slug.
- The demo data adopted a project that proved that it was a demo by owning one of its event ids, and those ids are deterministic: whoever can ingest an event could write one of them in an ordinary project, and the demo wiped its data. The proof is the whole dataset of the demo now, a project has to own every event of the demo to be adopted, the adoption of the projects of the versions before the marker happens in the migration of the command and not in the path of a request, and the slug of the demo project of an admin is deterministic, so two concurrent requests end up with one demo and not with one per request.
- The identity of the demo of the versions before the marker was still proven with data that anybody who can ingest an event can forge, so an ordinary project that owned the whole dataset was still eligible for the adoption and for the destructive rebuild. The adoption is the act of the operator now: the command never adopts a project on its own, it adopts one only when the operator names it (`--adopt-legacy=<slug>`) and it owns the whole data of the demo, and a named project that does not own it is refused without touching its data.
- An `--adopt-legacy` option given without a value was silently taken for an option that was not given, so the command seeded another demo project and answered success while the operator was asking for the adoption. An option that was asked for and cannot be honoured is refused now, and a failed adoption leaves the database exactly as it was.
- The title, the name and the message of an issue were written twice: once when the issue was created and once every time an event arrived, so an event that arrived late could overwrite the metadata of the newest event while the issue still pointed at the newest one. The metadata of the latest event has a single writer now, which only writes it when the event is newer than the one the issue points at.
- The sandbox of the demo data accepted an in-memory SQLite database, which belongs to the process that writes in it: the command seeded it and announced a demo that was ready, while the application, running in another process, read an empty database. The command refuses a sandbox of the `demo` connection that is not a file now, and the refusal says which connection, which setting and which file to use.
- The tests of the demo data depended on the environment of the machine that ran them: with `GLITCHVY_DEMO_PASSWORD` defined, the assertions about the default password of the demo admin failed. The tests take the environment out of the way and put it back now, so they say the same thing in every environment.

**`@dowardev/glitchvy`** (SDK)

- The SDK stored the credential headers a consumer put in `context.data.headers` verbatim (`cookie`, `authorization`, `set-cookie`, `x-api-key`, `x-csrf-token`): the header scrubbing rules existed but nothing called them. The scrubber now applies them to any header bag in the tree (`data.headers`, `data.request.headers`, …), on top of the generic key rules. The SDK's own outbound auth header is built separately and is never touched.
- The SDK's bearer pattern redacted any word after `Bearer`, so ordinary prose such as `the bearer was a friend` became `the bearer [REDACTED] a friend`. Only credential-shaped runs are redacted now: a run of at least 16 characters, or one carrying a digit or a token symbol (`-._~+/=`), a string that is exactly a header value (`Bearer abc`), a run that follows a credential header label (`Authorization: Bearer abc`), and a quoted run (`"Bearer abc"`). JWTs, base64 padding and quoted fragments keep being redacted.
- The SDK's queue flush deleted every queued event before attempting delivery and put the failures back afterwards, so closing the tab or crashing in the middle of a flush lost the events that were dequeued but not yet re-queued. The flush now reads the queue without deleting and removes an event only after the backend accepted it; undelivered events simply stay queued.
- The SDK re-queued a payload the backend permanently rejects (a `422`, a `400`, a `401`), so every flush retried it forever until the queue reached `maxQueueSize` and started dropping new events. A `4xx` outside the retryable set (`408`, `425`, `429`) is a permanent rejection now: the event is dropped instead of poisoning the queue.
- The SDK delivered the same queued event twice when two flushes overlapped (another tab of the same app, or a flush racing the `online` listener): the flush read the queue without reserving the events, so the second flush sent the event again and amplified the backend requests and the retries. A flush now claims the events it is about to deliver and releases the claim of every event it could not deliver. A claim belongs to the flush that took it, so a flush whose lease expired cannot release the claim a newer flush took over, and a flush that overlaps a running one waits for it and then drains the events queued meanwhile.

**`dowardev/glitchvy-server`** (Laravel)

- The unique index of the event id covers the whole table, but the ingest treated every collision as a retry of the same event: an event id already used by another project answered `404` (the row of the other project was not found) instead of a conflict the client can resolve. A collision inside the same project is still answered as a deduplicated retry, and a collision with the event id of another project answers `409` now.
- The rebuild of the counters of an issue was not a unit of work: it read the aggregates, wrote the absolute counter values and rebuilt the pivot of the affected users in separate statements, with no transaction and no lock on the issue. A failure between them left the counters of the issue and its pivot inconsistent, and a concurrent ingest could see its increment overwritten by the stale snapshot of the rebuild. The rebuild is one transaction now, and the issue row is locked before the aggregates are read.
- The drift detection compared the counters of an issue with its events only, so a pivot of the affected users with missing rows was invisible: the repair could not detect it and a normal rerun left it broken. The detection compares the affected users with the rows of the pivot now.
- A run of `glitchvy:backfill-issues` with `--project` repaired the counters of the issues of every project, so running it for one project rewrote the counters of the others. The repair is scoped to the selected project now, and the dry run of that project reports only its own drift.
- The `--dry-run` of `glitchvy:backfill-issues` repaired the counters of the issues that drifted before it printed the preview, so the dry run wrote to the database while it claimed to be a preview. The dry run writes nothing now: it reports the counters it would repair and the events it would group.
- The count of an event and the attachment of that event were two separate writes, so an interruption between them left the counter of the issue counting an event that no issue had, or an event attached to an issue that did not count it. Both writes are one transaction now, in the live path of the ingest and in the backfill: a failure rolls back the count with the attachment.
- The value of the `--project` option was printed into the terminal as it came, so a value with escape sequences could make the terminal print anything. The control characters are stripped from the value and from the names of the projects before they are printed.
- The `--project` option of `glitchvy:backfill-issues` was documented with a project name but was cast to an integer: the documented invocation (`--project=my-app`) matched no project, grouped no event and still reported success. The option takes the id, the name or the slug of the project now, and a project that does not exist is an error instead of a silent no-op.
- A numeric `--project` selected the project by name or slug before its id, so a project whose name or slug was a number shadowed the project with that id: the backfill grouped the events of the wrong project and reported success. A numeric value selects the project with that id first, and it falls back to the name or the slug only when no project has that id.
- The backfill attached the events while it ran and rebuilt the counters at the end, so an interruption left the counters of the issues stale, and the rerun never picked those events up again because they were already attached. The counters of the issues that drifted are repaired at the start of every run, each event is counted and attached in the same unit of work, and the counters of the issues of each batch are rebuilt at the end of the batch.
- The level of an issue and the event it points at were written unconditionally, so two concurrent ingests of the same error could lower the level of the issue or leave it pointing at an older event. The level only goes up and the latest event only moves forward now, and the comparison happens in the database.
- The rebuild of an issue took the level that the issue already had as its seed, so a stale `critical` was never recomputed. The level of an issue comes from the levels of its events now.
- The admin SPA could not open a session from a loopback port other than the default ones: the login answered a bearer token the SPA does not use, and the first data request answered `Unauthenticated`. The stateful domains now cover the loopback interface on any port (the SPA runs on a port of its own, and it changes between runs), and `SANCTUM_STATEFUL_DOMAINS` adds the deployment domains to that list instead of replacing it. The port wildcard is a `Str::is` pattern (Sanctum matches the origin against `"<entry>/*"`), not a Sanctum feature.

- The ingestion endpoint had no rate limit. The per-project API key ships in the browser bundle of every consumer app, so anyone who extracted it could flood the database. The limit is per project and comes from `GLITCHVY_RATE_LIMIT` (`60,1` by default).
- The admin login had no throttle, so the credentials could be brute-forced. The limit is per IP and email and comes from `GLITCHVY_LOGIN_RATE_LIMIT` (`5,1` by default).
- The documented environment variables (`GLITCHVY_RETENTION_DAYS`, `GLITCHVY_STORAGE_DISK`, `GLITCHVY_RATE_LIMIT`) were read by no code, and the one that existed (`GLITCHVY_SCREENSHOT_DISK`) was undocumented. They now live in `config/glitchvy.php` and are listed in `.env.example`.
- `glitchvy:prune` hardcoded `--days=30` and no scheduler entry existed. It now defaults to the configured retention days and runs daily.
- The documented ingest payload showed `tags` as an array while the SDK and the dashboard use an object. The object map is the canonical shape: a list is now rejected with a clear message instead of being stored with numeric keys.
- The per-project reporting quota did not apply. The limit on the ingestion endpoints ran before the project was identified by its API key, so the limiter had no project to count and every report was accepted. The quota is enforced now: a project that goes past `GLITCHVY_RATE_LIMIT` gets `429`, and the budget is counted per project as documented.
- A browser request that the CSRF check turned down still opened a session, and the rejected answer carried a session cookie. A rejected request now leaves no session behind.

**`glitchvy-admin`** (Vue 3 + Ionic)

- A failed request took the loaded issues off the screen: the issue list replaced its content with the error panel, and the retry reloaded the list from the first page, losing the position of the pagination. The failure is shown above the list now, the issues that are already loaded stay visible, and the empty state only appears when there is nothing to show and no failure.
- Two overlapping status changes of the same issue could leave the SPA showing a status that the server never applied: the answer of the older request was published over the newer one. The last change the admin asked for is the one that is shown now, a change of another issue does not cancel a change that is still in flight, and a change that fails does not discard the state the server had already confirmed.
- A status the server had already confirmed could be lost when a newer change of the same issue failed while the confirmed answer was still on its way: the SPA went back to the status before the change. A confirmed answer is now kept until a newer one is confirmed as well, and the failure of a newer change no longer takes it off the screen.
- The retry of a failed issue list returned to the first page instead of repeating the page that had failed. The retry asks again for the page that failed, so the position of the list is kept.
- A status the server had confirmed could be taken back by an answer that was already on its way: the list or the detail was loaded before the change, the server answered it with the status from before, and it arrived after the confirmation. The confirmed status is kept now, and a response that the server produced after the confirmation is the one that replaces it.
- Two status changes of the same issue asked one after the other could reach the server in the wrong order, and the server applies the last one it receives: the issue could end with a status the admin did not ask for last. The changes of one issue are sent one after the other now, so the last change the admin asked for is the last one the server applies. The changes of different issues do not wait for each other.
- The queue of the status changes of an issue was never released: the SPA kept the chain of every issue the admin ever changed for the whole life of the session. The queue of an issue is released as soon as its change settles, and a change that is still on its way keeps the entry of its issue.
- The name of the store observable that reports the pending status changes did not match what it counts: the queue is keyed by issue, so two pending changes of one issue are one queued issue, and the counter reported the number of issues with a pending change. The observable is now called `queuedStatusIssues` and says so; the count it reports does not change.

- Issue triage, tracked in [issue #34](https://github.com/dowardev/glitchvy/issues/34): the project screen shows the **issues** of the project instead of its raw events, because the server now groups the events that share a fingerprint. Every issue shows its title, its level, the number of events it holds, the number of affected users and the last time it was seen; the list is sortable by the number of events, by the number of affected users and by the first and the last time it was seen, and filterable by level, status, project and search. The detail of an issue shows its fingerprint, its first and last time and its events: the latest one is expanded (its stack trace and its context are visible without a click) and the older ones stay in an accordion. The status of an issue is its own (`open`, `in_progress`, `resolved`, `ignored`, `archived`), and the detail of an event shows the status of the issue it belongs to next to the status of the event. The raw event stream stays reachable at `/errors`: it is the list of everything that arrived, not the list of the problems.
- The admin token was kept in `localStorage`, where any XSS could read it, and it outlived the browser session. The session now lives in an httpOnly cookie that the SPA never touches.
- The page size was sent as `limit`, which the API ignored: the error list was always 20 rows. The API reads `per_page` now.
- The SPA shipped without a Content-Security-Policy. Production builds now carry a strict one (`script-src 'self'`, no inline script, `frame-ancestors 'none'`).
- Creating a project from the admin SPA died with *"Failed to execute 'insertBefore' on 'Node'"* and left the page broken. Opening a modal makes Ionic move the `<ion-modal>` out of the `<ion-content>` into the `<ion-app>` overlay container, so the element Vue had to insert the new list before was no longer a child of the content. The project list keeps a single stable `<ion-list>` with the state inside it, and the modals live outside the `<ion-content>`. The project detail view also rendered an unresolved `<ion-text>` component, and the error list asked for two icons by name instead of importing them, so neither icon was drawn.

## [0.2.0] - 2026-11-08

> Release of `@dowardev/glitchvy` 0.2.0 (the SDK), with the hardening of `v0.1.0`, tracked in [issue #6](https://gitlab.com/dowardev/glitchvy/-/issues/6). The server and the admin SPA keep their own versions and changelogs.

### Changed (breaking)

**`@dowardev/glitchvy`** (SDK)

- `shutdown()` is now async: it returns a `Promise<void>` instead of `void`. It drains the offline queue before it resets the state, so the events that were waiting are sent instead of being lost, and it never rejects (a failed flush keeps the events in IndexedDB for the next boot). Callers that used the synchronous return value must `await` it: `glitchvy.shutdown()` without `await` can end the process before the queue is flushed.

### Fixed

**`@dowardev/glitchvy`** (SDK)

- The SDK `level` values did not match the backend enum. `reportError(err, ctx, 'warn')` was answered `422` and the event was lost, silently and forever (it was re-queued on every flush). The type now reaches the whole backend enum (`debug`, `info`, `warning`, `error`, `critical`), `warn` stays a public alias and is mapped to `warning` at the transport boundary.
- `shutdown()` did not flush, although the README said it did. See the breaking change above.
- `initErrorReporter()` in a runtime without a `window` permanently disabled auto-capture for that module instance. The hooks are now only marked as installed after the window check.

## [0.1.0] - 2026-10-27

> First release: the SDK, the Laravel SaaS and the admin SPA. Work tracked against [LBDS-301](https://linear.app/dowardev/issue/LBDS-301/build-glitchvy-error-reporter-3-packages-sdk-laravel-sdk-admin-spa).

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
