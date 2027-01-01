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
- The ports of the development follow one model, tracked in [issue #62](https://github.com/dowardev/glitchvy/issues/62): the file of the mode can declare the port (`front/.env.development`, `back/.env.development`) and the shell overrides it for one run (`FRONT_PORT`, `BACK_PORT`). The dev server, the proxy of the dev server, the API and the stop script resolve the port through the same resolver, so the proxy can never point at a different port than the one the API uses. `scripts/dev-stop.sh` (and `pnpm dev:stop`) stops the dev servers of this repository by process, never by port. Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.

### Changed

- The env file of the mode is the file that the process reads, tracked in [issue #63](https://github.com/dowardev/glitchvy/issues/63): the API loads `back/.env.<mode>` and the SPA resolves its variables in `front/.env.<mode>`. The generic file (`.env`) and the local variants (`.env.local`, `.env.<mode>.local`) decide nothing on either side: a declaration they hold is reported as ignored when it disagrees with the source that decides, and a declaration that holds the same value is not reported, because nothing is displaced. The value of an ignored declaration is never printed. The model of the ports is the exception: it reports every declaration of a port in a file that never decides it, and it prints the value that the declaration holds, so a developer knows that the model ignored it. The installer writes the file of the mode, the deploy runs the server in the production mode with `back/.env.production`, and the templates of the mode are the only templates that the repository carries. Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- The stop script of the development recognizes the frontend server the way it did before the build of vite was detected by its command: a process whose arguments contain `build` is not a development server, so a server that was started with `--mode build` is not stopped anymore. The detection of the command by the interpreter and the decision of the branch stay. Detail: the tooling of the repository (`scripts/dev-stop.sh`).
- The templates of the mode declare no port: the default of the model decides it (8100 for the frontend, 8000 for the API), so a fresh clone runs on the defaults without a declaration that hides the origin of the port. `setup.sh` writes the env file of the mode without a port too, and the prompt of the origin of the SPA offers the default of the frontend instead of an empty value. Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- The `--port` of the command line is the strongest source of the model of the ports: it wins over the shell and over the files, and the declaration that it displaces is reported with its origin and the value that decided. The dev server listens on the port that the model resolved, so the report, the proxy and the allowlists of the API agree with the process. Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- The default ports of the development are 8100 for the frontend (the port of Ionic, the framework the SPA is built with) and 8000 for the API (the default of Laravel). Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- The allowlists of the API (CORS and Sanctum) name the origin the SPA really serves, so a run that moves the frontend does not have to move them by hand. Detail: `back/CHANGELOG.md`.
- The admin session lives in an httpOnly cookie instead of a token kept in `localStorage`, and the SPA restores it when it boots. Detail: `front/CHANGELOG.md`.
- The queue of the SDK changed shape: `flush()` drains the queue without deleting it and the internal `flushQueue()` now reports `{ sent, requeued, dropped }` and claims the events it delivers instead of reserving them on the read (`peekAll()` is gone). Detail: `packages/sdk/CHANGELOG.md`.

### Security

- The dependencies of the repository are upgraded inside the ranges that the repository declares, and the server carries no known advisory any more (`composer audit --locked` reports none): the framework moves to `v13.50.0`, the `symfony/*` components to `7.4.28`, `guzzlehttp/guzzle` to `8.9.1`, `egulias/email-validator` to `4.0.7`, `league/commonmark` to `2.13.2`, `nesbot/carbon` to `3.17.0`, `nette/utils` to `v4.1.7`, `vlucas/phpdotenv` to `v5.8.1` and `phpunit/phpunit` to `12.5.52`. The tree of the workspace drops from 39 advisories to 24, and every one of the 24 belongs to the toolchain of the development, not to the code that the SDK and the SPA distribute. The advisories that remain need a widening of a declared range (a major of the toolchain), which is a separate decision. Detail: `back/CHANGELOG.md`, `front/CHANGELOG.md` and `packages/sdk/CHANGELOG.md`.
- The ingestion endpoints have a rate limit per project and the admin login has a throttle, so the API key of a consumer and the credentials of an admin cannot be brute-forced. Detail: `back/CHANGELOG.md`.
- The production build of the SPA carries a strict Content-Security-Policy (`script-src 'self'`, no inline script, `frame-ancestors 'none'`). Detail: `front/CHANGELOG.md`.
- The credentials are masked on both layers: the server scrubs the free-form columns of the events it stores with the same rules as the SDK, and the SDK masks the credential headers and the credential-shaped bearer runs without redacting the ordinary prose. Detail: `back/CHANGELOG.md` and `packages/sdk/CHANGELOG.md`.
- The known advisories of the dependencies are now watched every day: a scheduled job reads the committed lockfiles — the npm tree of the root and the Composer tree of the server — and fails when one of them carries an advisory or when the audit cannot complete, so the notification arrives before a vulnerable package reaches a release. It opens no pull request and changes no version. The advisories that are already known are still open, so the first runs fail until they are drained: the server carries none after the upgrade, and the ones that remain belong to the toolchain of the development, so the workflow keeps failing until the widening of their ranges is decided.

### Fixed

- A direct `ionic serve` obeyed the model of the ports: the hook `serve:before` of the project gives the Ionic CLI the port that the model resolved (the option of the command line, then the shell, then the file of the mode, then the default of Ionic), instead of the first free port from 8100 that the CLI picks by itself. Detail: `front/CHANGELOG.md`.
- The report of the port names the option of the command line as the origin of the port when that option decides it alone, instead of the default that happens to hold the same number. Detail: `back/CHANGELOG.md` and `front/CHANGELOG.md`.
- The demo data can no longer take over the data of an ordinary project: the demo projects carry a marker of their own, the adoption of the projects of the versions before that marker is the explicit act of the operator, and a named project that does not own the whole dataset of the demo is refused without touching its data. Detail: `back/CHANGELOG.md`.
- The grouping survives concurrency and interruptions: the counters of an issue and the events it holds are written in one transaction, the level of an issue only goes up, and the metadata of the latest event has a single writer. Detail: `back/CHANGELOG.md`.
- The ingest tells the truth about the conflicts: an event id that belongs to another project answers `409` instead of `404`, the backfill repairs only the project it was asked about, its dry run writes nothing, and the events that already existed are grouped with an idempotent command. Detail: `back/CHANGELOG.md`.
- The deploy pipeline refuses an empty or invalid private key with an explicit message, instead of failing later with an opaque key error. Detail: `back/CHANGELOG.md`.
- The SDK no longer loses the events that a crash left in the queue, does not retry forever a payload that the backend rejected for good, and does not deliver the same event twice when two flushes overlap. Detail: `packages/sdk/CHANGELOG.md`.
- The masking of the SDK became exact: the credential headers of a consumer (`cookie`, `authorization`, `set-cookie`, `x-api-key`, `x-csrf-token`) are scrubbed wherever they appear in the payload, only credential-shaped bearer runs are redacted (an alphabetic run of eight characters or more counts as one), and the closing delimiters are set apart before the shape is judged, so the ordinary prose is no longer mangled and a short token is still masked. Detail: `packages/sdk/CHANGELOG.md`.
- The admin SPA keeps the issues it had loaded when a request fails, shows the last status the admin asked for when two changes of the same issue overlap, and asks again for the page that failed when the retry is pressed. Detail: `front/CHANGELOG.md`.
- The admin SPA tells apart the failure of the issue list, the failure of the issue detail and the failure of a status change, and the statuses of an issue live in one table that the filters, the detail and the badges share. Tracked in [issue #68](https://github.com/dowardev/glitchvy/issues/68). Detail: `front/CHANGELOG.md`.
- The backfill of the issues works on the project it was asked for, says what it really rebuilds and groups the events with the same pipeline as the ingest. Tracked in [issue #65](https://github.com/dowardev/glitchvy/issues/65). Detail: `back/CHANGELOG.md`.
- The stop script (`scripts/dev-stop.sh`) stops only the development servers of this repository: it recognizes the entrypoint of a dev server run by the interpreter of that side (`php artisan serve`, or `node` with the vite entrypoint) instead of a text pattern, so a process that only mentions those names is never stopped, and it exits with an error when it could not signal a server, so an automated run can retry instead of believing that the servers are gone.
- The channel of the runtime has a single writer per side: the API publishes the values it uses and the SPA only reads them. The tests of the SPA read the captures of the writer of the API instead of writing that file by hand, so the protocol of the publication cannot drift between two implementations. Detail: `front/CHANGELOG.md` and `back/CHANGELOG.md`.
- The interpreter decides the branch of the stop script: php can only run the backend entrypoint and node (also named `nodejs` in the distributions that ship that name) can only run the frontend one, so a cross pair (node running artisan, php running vite) is not a server of this repository.
- The stop script reads the name of the interpreter from the arguments of the process, without a fork, and it does not read the executable of every process of the machine: only the processes that already match a server pay a command to know their working directory, so `pnpm dev:stop` answers in seconds instead of minutes.
- The documentation of the ports agrees with the code: the target of the proxy follows the resolved port of the API (an explicit `VITE_GLITCHVY_PROXY_TARGET` in the shell overrides it for one run, a declaration in a file is ignored and reported), the generic file of the backend is the fallback of the last resort, and the channel of the runtime is how the other side learns the port that a server really took.

## [0.2.0] - 2026-11-08

> Hardening of `0.1.0` before it takes real traffic: the release was the SDK.
> Detail: `packages/sdk/CHANGELOG.md`.

## [0.1.0] - 2026-10-27

> First release of the monorepo: the SDK, the Laravel SaaS and the admin SPA. Work tracked against [LBDS-301](https://linear.app/dowardev/issue/LBDS-301/build-glitchvy-error-reporter-3-packages-sdk-laravel-sdk-admin-spa).

The detail of each piece is in its own changelog: `back/CHANGELOG.md` (server),
`front/CHANGELOG.md` (admin SPA) and `packages/sdk/CHANGELOG.md` (SDK).

### Added

**`glitchvy`** — error reporting SaaS (Sentry-like). Three shipped entities, each with its own changelog:

- **`@dowardev/glitchvy`** SDK (npm, framework-agnostic TypeScript) — `packages/sdk/`. Detail: `packages/sdk/CHANGELOG.md`.
- **`dowardev/glitchvy-server`** (Laravel 13+ standalone multi-tenant SaaS) — `back/`. Detail: `back/CHANGELOG.md`.
- **`glitchvy-admin`** (Vue 3 + Ionic 9 SPA) — `front/`. Detail: `front/CHANGELOG.md`.
- **Examples** — `examples/`
  - `vanilla-consumer/` (HTML + JS, no framework) and `vue-consumer/` (Vue 3 + Ionic), both depending on the SDK through `workspace:*`

### Changed

- The service is multi-tenant, operated by DowarDev. The SDK is the only thing a consumer installs; `back/` and `front/` are the SaaS itself, not packages.

- The error status workflow is `open` → `in_progress` → `resolved`, with `ignored`. The earlier Sentry-style `triaged` / `closed` values are gone from the schema, the model and the API. Detail: `back/CHANGELOG.md`.

### Fixed

- The fixes of the first release are in the changelog of each piece: `packages/sdk/CHANGELOG.md` (SDK), `back/CHANGELOG.md` (server) and `front/CHANGELOG.md` (admin SPA).

### Security

- The security notes of the first release are in `back/CHANGELOG.md` (server).

### Repo layout

The three top-level directories mirror the runtime split:

- `packages/sdk/` — the only publishable thing (`@dowardev/glitchvy` npm SDK)
- `front/` — the admin SPA (Vue 3 + Ionic, served by the SaaS)
- `back/` — the SaaS server (Laravel 13+ standalone, multi-tenant)

## [0.0.0] - 2026-10-10

> Repository scaffolded. No released code yet.
