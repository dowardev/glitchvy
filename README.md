# glitchvy

> Multi-tenant error reporting SaaS (Sentry-like). Made by [DowarDev](https://dowar.xyz) — public, open-source, AGPL-3.0.

[![License: AGPL-3.0](https://img.shields.io/badge/License-AGPL--3.0-blue.svg)](https://www.gnu.org/licenses/agpl-3.0)
[![Status: v0.1.0 WIP](https://img.shields.io/badge/status-v0.1.0_WIP-orange.svg)](#status)

`glitchvy` is a multi-tenant error reporting service you (or DowarDev) deploy, and your apps POST errors to. Three top-level directories: a consumer-installable SDK, an admin SPA, and a Laravel SaaS backend.

| Where | Purpose | Stack | Installed by |
|---|---|---|---|
| [`packages/sdk`](./packages/sdk)     | **SDK** the end-user triggers when they tap "Report this error" in your app's UI. No UI of its own. | TypeScript vanilla, framework-agnostic | npm (the consumer's app) |
| [`back`](./back)                      | **SaaS server**. Receives events, stores them, exposes the admin API. Multi-tenant. | PHP 8.2+, Laravel 13+ | composer (only on the server) |
| [`front`](./front)                    | **Admin dashboard SPA**. Triage errors, manage projects / API keys. Mobile-first. | Vue 3 + Ionic 9 | Ionic CLI (`ionic s`) |

## How it fits together

```
┌─────────────────────────────────────────────┐
│  Consumer's app (yours)                      │
│  ┌─────────────────────────────────────┐    │
│  │ glitchvy SDK (npm)                   │    │
│  │ initErrorReporter() · reportError()  │    │
│  └─────────────────────────────────────┘    │
└────────────────┬────────────────────────────┘
                 │ POST + Bearer <project_api_key>
                 ▼
┌─────────────────────────────────────────────┐
│  glitchvy SaaS — back/ (Laravel standalone)  │  ← deployed by us (or you)
│  POST /api/glitchvy/errors                  │
│  - Auth: per-project API key (hashed)        │
│  - Admin: Sanctum session                   │
│  - Events: Glitchvy\Events\ErrorReported    │
└────────────────┬────────────────────────────┘
                 │ JSON (Sanctum session cookie)
                 ▼
┌─────────────────────────────────────────────┐
│  glitchvy-admin (Vue 3 + Ionic SPA)         │  ← dev uses
│  Login · Projects · API keys · Errors       │     (served from front/)
│  Detail · Screenshots · Status workflow      │
└─────────────────────────────────────────────┘
```

## Repo layout

```
glitchvy/
├── LICENSE                              (AGPL-3.0)
├── README.md
├── AGENTS.md                            (the working agreement of the monorepo)
├── CHANGELOG.md                         (Keep a Changelog)
├── .gitlab-ci.yml                       (lint + test + build per package)
├── .editorconfig
├── .gitignore
├── package.json                         (root, pnpm workspaces)
├── pnpm-workspace.yaml
├── setup.sh                             (first-run configuration)
├── scripts/
│   └── dev-stop.sh                      (stops the dev servers of this repo)
├── packages/
│   └── sdk/                             (npm `@dowardev/glitchvy` — the only consumer installable)
├── front/                               (npm `glitchvy-admin` — Vue 3 + Ionic)
├── back/                                (composer `dowardev/glitchvy-server` — Laravel 13+ standalone)
└── examples/
    ├── vanilla-consumer/                (HTML + JS, no framework)
    └── vue-consumer/                    (Vue 3 + Ionic)
```

The three top-level directories mirror the runtime split: **`packages/`** is the only thing glitchvy publishes (the SDK), **`front/`** and **`back/`** are the SaaS itself (we deploy them), **`examples/`** are reference consumer apps.

## Getting started (dev mode)

### Back (Laravel SaaS)

```bash
cd back
composer install
cp .env.development.example .env.development
php artisan key:generate
php artisan serve  # → http://127.0.0.1:8000
```

The repository carries a migrated and seeded SQLite database
(`back/database/database.sqlite`): with `DB_CONNECTION=sqlite` in
`back/.env.development` the API runs without any external service. With
MySQL, run `php artisan migrate --seed` first.

The seeder creates an initial admin user (`admin@glitchvy.app`) and prints a
random password to stdout when it seeds a new database. The database that the
repository ships is already seeded, so it has no printed password: give the
admin of the shipped one a password of your own with

```bash
cd back
php artisan tinker --execute="App\\Models\\User::where('email', 'admin@glitchvy.app')->update(['password' => bcrypt('your-password')])"
```

Log in via the front, or use the API directly.

The port of the API is 8000, the default of the model: the env file of the
mode (`back/.env.development`) can declare it (`SERVER_PORT`), and `BACK_PORT`
in the shell overrides it for one run. See [the ports of the
development](#the-ports-of-the-development).

**No demo data in this database.** The demo lives in its own sandbox, so a
freshly migrated database shows empty lists. To see a populated app:

```bash
cd back
php artisan glitchvy:demo-data            # seeds the demo sandbox
DB_CONNECTION=demo php artisan serve --port=8000   # API reads the sandbox
```

or seed the demo in the database the app already uses with
`php artisan migrate` and `php artisan glitchvy:demo-data --database=<your
connection>` (`mysql`, `sqlite`, ...; `php artisan db:show` says which one is
in use). See `back/README.md` for the details.

```bash
curl -X POST http://127.0.0.1:8000/api/auth/login \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -H "X-Requested-With: XMLHttpRequest" \
  -d '{"email":"admin@glitchvy.app","password":"<seeded-password>"}'
```

### Front (admin SPA)

```bash
cd front
pnpm install
pnpm dev   # → http://localhost:8100
```

`ionic serve` works as well, and it takes the same port: it needs the Ionic
CLI (`npm install -g @ionic/cli`). The hook `serve:before` of the project
gives the CLI the port of the model, so a direct `ionic serve` obeys the
same precedence as `pnpm dev:admin`: the option of the command line wins,
then the shell, then the env file of the mode, then the default of Ionic.

`VITE_GLITCHVY_API_URL` defaults to `/api` (proxied to Laravel in dev). The
target of the proxy follows the resolved port of the API, so it never points
at a different backend than the one that runs.

8100 is the default of the frontend: the port of Ionic, the framework the SPA
is built with. The dev server of this repository is Vite, but the project
follows the convention of the framework it is built with; see
`front/README.md`.

### SDK (consumer installable)

In a real consumer app:

```bash
pnpm add "@dowardev/glitchvy"
```

Then in your `main.ts`:

```ts
import { initErrorReporter } from '@dowardev/glitchvy';
initErrorReporter({
  ingestionUrl: 'https://errors.dowar.xyz/api/glitchvy/errors',
  apiKey: 'gv_xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx',  // per-project, created in the admin
  appVersion: '0.78.0',
  environment: 'production',
});
```

## The ports of the development

**One env file per mode decides the port, the shell overrides it for one
run.** The frontend, the backend, the proxy, the stop script and the
allowlists of the API resolve the port through the same model, so they can
never disagree.

| Side | Chain (strongest first) |
|---|---|
| Frontend | `--port` (command line) → `FRONT_PORT` (shell) → `FRONT_PORT` of `front/.env.<mode>` → `8100` |
| Backend | `--port` (command line) → `BACK_PORT` (shell) → `SERVER_PORT` (exported) → `SERVER_PORT` of `back/.env.<mode>` → `8000` |

```bash
BACK_PORT=9000 pnpm dev:back            # the API on 9000
FRONT_PORT=8101 pnpm dev:admin          # the SPA on 8101
BACK_PORT=9000 FRONT_PORT=8101 pnpm dev:admin   # the proxy follows 9000
```

- The file of the mode decides: `front/.env.development` and
  `back/.env.development`. The templates of the mode declare no port, so
  the default decides it until a developer declares one. Each side names
  its own mode: the SPA takes the mode of Vite (`--mode`), the API takes
  the mode of artisan (`--env`) or of the environment (`APP_ENV`), and
  when nothing names one, the type of the program that runs it decides:
  a console reads the file of the development, a request of a web server
  reads the file of the production. The generic file (`.env`) and the
  local variants (`.env.local`, `.env.development.local`) never decide
  anything, on either side: a declaration they hold is reported as
  ignored when it disagrees with the source that decides, and a
  declaration that holds the same value is not reported, because nothing
  is displaced. A declaration is never applied silently, and the value of
  an ignored declaration is never printed. The model of the ports is the
  exception: it reports every declaration of a port in a file that never
  decides it, and it prints the value that the declaration holds.
- The shell wins over every file, for one run. An empty value counts as
  absent.
- The `--port` of the command line wins over the shell and over the files:
  the declaration that it displaces is reported with its origin and the
  value that decided, so a developer that declared a port knows that the
  command line won. An option that agrees with the declaration displaces
  nothing, and the declaration keeps the origin of the port. When nothing
  is declared, the option decides alone and the origin of the port is the
  option of the command line.
- The option lives in the command of its own server, so the other side
  cannot see it: it learns the port through the publication of the runtime
  channel. That is why the variables of the shell remain the way to move
  both sides at once.
- The proxy of the dev server targets the resolved port of the API, and it
  recomputes that target on every request: the API publishes the port it
  really took, so the SPA follows it even when it started later. An explicit
  `VITE_GLITCHVY_PROXY_TARGET` in the shell overrides that target for one
  run; the same variable declared in a file is ignored and reported, because
  the model owns the target. The dev server uses `strictPort: true`: a busy
  port is a failure with a clear message, never a silent jump.
- The allowlists of the API (CORS and Sanctum) name the origin the SPA
  really serves, including the port that the dev server published.

```bash
pnpm dev:stop   # stops the dev servers of THIS repository
```

The stop script stops the servers by process, never by port: it only stops
the processes whose working directory is inside this repository AND whose
command line runs the entrypoint of a development server with the
interpreter of that side (`php artisan serve` or `node` with the vite
entrypoint), so a foreign process, or a process that only mentions those
names, is never touched. The interpreter also decides which entrypoint is
admissible: php can only run the backend entrypoint and node (also named
`nodejs` in the distributions that ship that name) can only run the frontend
one, so a cross pair is not a server of this repository. It exits with an
error when it could not signal a server, so an automated run can retry.

The detail of the model, and the commands of the monorepo, live in
[AGENTS.md](./AGENTS.md).

## Status

> **v0.1.0** — released. This repo was built against [LBDS-301](https://linear.app/dowardev/issue/LBDS-301/build-glitchvy-error-reporter-3-packages-sdk-laravel-sdk-admin-spa). The SDK is published on npm as `@dowardev/glitchvy`.

| Component | Status | Tests |
|---|---|---|
| `packages/sdk` | build (dual ESM+CJS) + types OK | 86/86 vitest ✓ |
| `back/` (Laravel standalone) | `php artisan serve` works | 53/53 PHPUnit ✓ |
| `front/` (Ionic CLI) | `ionic s` works | 36/36 vitest ✓ |

## Out of scope (v0.x)

Source maps · Performance monitoring · Session replay · Alerting (per-project listener on `Glitchvy\Events\ErrorReported`) · React/Svelte adapters · Non-Laravel server SDKs · Sentry-compatible ingestion · Capacitor build of admin SPA · Self-hostable.

## License

GNU Affero General Public License v3.0 (`AGPL-3.0-only`). See [LICENSE](./LICENSE).

Copyright (C) 2026 DowarDev. SPDX-License-Identifier: AGPL-3.0-only.

[![Built with Gentle-AI](https://raw.githubusercontent.com/Gentleman-Programming/gentle-ai/main/docs/assets/brand/built-with-gentle-ai.png)](https://github.com/Gentleman-Programming/gentle-ai)
