# Glitchvy Admin Frontend

Frontend Ionic Vue 3 application for Glitchvy error reporting SaaS.

## Tech Stack

- **Framework**: Ionic 9 + Vue 3 + Vite
- **State Management**: Pinia
- **Routing**: Vue Router 5 (via @ionic/vue-router)
- **Testing**: Vitest + @vue/test-utils + jsdom
- **Package Manager**: pnpm

## Requirements

- Node.js 20+
- pnpm 9+
- Ionic CLI 7+ (`npm install -g @ionic/cli`)

## Getting Started

### Installation

```bash
cd front
pnpm install
```

### Development

Start the dev server:

```bash
pnpm dev
```

It listens on port **8100**, the default of the model: the file of the mode
(`front/.env.development`) can declare it, and the port `FRONT_PORT` in the
shell overrides it for one run. The `--port` of the command line wins over
both, and the declaration that it displaces is reported.

```bash
FRONT_PORT=8101 pnpm dev   # → http://localhost:8101
pnpm dev --port=8102       # → http://localhost:8102
```

The mode of the SPA is the mode of Vite (`--mode`): `front/.env.<mode>` is the
file that can decide its port, and `APP_ENV` never names it.

The dev server publishes the port it really took in `.dev-runtime/` (ignored
by git), so the API can name that origin in its allowlists even when the port
came from a `--port` of the command.

The Ionic CLI (`ionic s`) does not read the env files of the project: it
starts the server with a `--port` of its own (the first free port from
8100) and injects it in the command of Vite. The hook `serve:before` of
`ionic.config.json` gives the CLI the port of the model before that, so a
direct `ionic serve` obeys the same precedence as `pnpm dev:admin`: the
option of the command line wins, then the shell, then the file of the mode,
then the default of Ionic. The dev server publishes the port it really took
in `.dev-runtime/` (ignored by git), so the API can name that origin in its
allowlists.

### Environment Variables

The env file of the mode is the file that the SPA reads: `front/.env.development`
in development, `front/.env.production` in production. Copy the template of the
mode:

```bash
cp .env.development.example .env.development
```

The generic file (`front/.env`) and the local variants (`.env.local`,
`.env.<mode>.local`) never decide anything: a declaration they hold is
reported as ignored when it disagrees with the source that decides, and a
declaration that holds the same value is not reported, because nothing is
displaced. The value of an ignored declaration is never printed, with one
exception: the model of the ports reports every declaration of a port in a
file that never decides it, and prints the value that the declaration holds.

| Variable | Default | Description |
|----------|---------|-------------|
| `VITE_GLITCHVY_API_URL` | `/api` | API base path (proxied in dev) |
| `FRONT_PORT` | `8100` | The port of the dev server. The default of the model decides it; declare it in `front/.env.development` to move it, and `FRONT_PORT` in the shell overrides it for one run |
| `VITE_GLITCHVY_PROXY_TARGET` | the resolved port of the API | The target of the proxy. It follows the resolved backend port; an explicit value in the shell wins for that run, the same variable in a file is reported as ignored |
| `VITE_GLITCHVY_CSP_CONNECT_SRC` | `'self'` | `connect-src` of the production CSP. The value is a list of CSP sources and the quotes of a keyword are part of the source: `'self'` is a source, `self` is not, and a browser ignores a directive that holds one. Add the API origin when the SPA is served from another host (e.g. `'self' https://errors.dowar.xyz`) |

The SPA and the API must share a site: the session lives in an httpOnly cookie
and the XSRF token in a readable cookie, both of which the browser only
exposes to the domain that set them. Serve the SPA from the same host as the
API (or from a sibling subdomain) and proxy `/api` to it.

The API treats the loopback interface as a first-party origin on **any**
port, and its allowlists name the origin the SPA really serves (the resolved
frontend port), so a run that moves the frontend does not have to move the
allowlists too. A login from an origin the API does not know returns a
bearer token instead of a session, and the SPA — which only speaks the cookie
session — answers `Unauthenticated` on its first data request. If the SPA is
served from another host, add that host to `SANCTUM_STATEFUL_DOMAINS` in the
backend.

### Building

```bash
pnpm build
```

Outputs to `dist/`.

### Testing

```bash
# Run tests
pnpm test

# Run tests with coverage
pnpm test:coverage
```

### Linting

```bash
pnpm lint
```

## Project Structure

```
front/
├── src/
│   ├── api/
│   │   └── client.ts          # Typed HTTP client for Glitchvy API
│   ├── components/
│   │   ├── ErrorListItem.vue  # Error card with badges
│   │   ├── ErrorFilters.vue   # Filter controls (level, status, search)
│   │   ├── IssueListItem.vue  # Issue card: count, affected users, last seen
│   │   ├── IssueFilters.vue   # Filter controls (level, status, project, search, sort)
│   │   ├── ScreenshotViewer.vue # Screenshot fetch + fullscreen modal
│   │   ├── ProjectCreateModal.vue # Create project modal
│   │   └── ApiKeyCreateModal.vue  # Create API key modal with plaintext display
│   ├── domain/
│   │   └── issueStatus.ts     # Table of the issue statuses: options, labels and colours
│   ├── stores/
│   │   ├── auth.ts            # Auth state (user, login, logout, fetchMe)
│   │   ├── projects.ts        # Projects list, create, API keys
│   │   ├── errors.ts          # Errors list, detail, filters, pagination, status workflow
│   │   └── issues.ts          # Issues list, detail, filters, sort, pagination, status workflow
│   ├── views/
│   │   ├── LoginView.vue      # Email/password login → /projects
│   │   ├── ProjectListView.vue # Project list + create modal + logout
│   │   ├── ProjectDetailView.vue # Project info, API keys, issues tab
│   │   ├── ErrorListView.vue  # Error list with filters + pagination
│   │   ├── ErrorDetailView.vue # Stack trace, breadcrumbs, context, tags, screenshots, status workflow
│   │   ├── IssueListView.vue  # Issue list with filters, sort + pagination
│   │   └── IssueDetailView.vue # Issue summary, status workflow, latest event expanded + older events
│   ├── types.ts               # TypeScript types for API contracts
│   ├── router/index.ts        # Routes + auth guard
│   ├── main.ts                # App bootstrap (Pinia, IonicVue, Router)
│   ├── App.vue                # Root component
│   └── theme/variables.css    # Ionic CSS variables
├── tests/
│   ├── setup.ts               # Vitest setup (JSDOM, mocks)
│   ├── api.spec.ts            # API client tests
│   ├── auth-store.spec.ts     # Auth store tests
│   ├── errors-store.spec.ts   # Errors store tests
│   ├── issues-store.spec.ts   # Issues store tests
│   ├── issues-views.spec.ts   # Issue list, issue detail and event detail tests
│   ├── issue-status-domain.spec.ts # Shared table of the issue statuses
│   └── projects-store.spec.ts # Projects store tests
├── ionic.config.json          # Ionic project config
├── vite.config.ts             # Vite config + proxy + test config
├── tsconfig.json              # TypeScript config
├── package.json
├── .env.development.example
├── .env.production.example
├── .gitignore
└── README.md
```

## Key Features

### Authentication
- The session lives in an httpOnly cookie: the SPA never reads, stores or sends a token. A token in `localStorage` was readable by any XSS and outlived the browser session.
- `credentials: 'include'` on all requests, so the browser attaches the session cookie.
- `GET /api/glitchvy/csrf-cookie` bootstraps the readable `XSRF-TOKEN` cookie; every mutating request echoes it in the `X-XSRF-TOKEN` header.
- `Accept: application/json` + `X-Requested-With: XMLHttpRequest` headers.
- The session is restored on boot with `GET /api/auth/me`; the router guard waits for that answer before deciding where to send the user.

### Security
- Production builds carry a strict Content-Security-Policy (`script-src 'self'`, no inline script, `frame-ancestors 'none'`), injected by a Vite plugin so the dev server keeps its HMR.

### Error Management
- Paginated error list with cursor-based pagination
- Filters: level, status, search, project
- Detail view: stack trace, breadcrumbs, context, tags, screenshots
- Status workflow: open → in_progress → resolved / ignored

### Issue Triage
- The project screen shows the **issues** of the project, not its raw events: the server groups the events that share a fingerprint, so the admin triages problems and not a stream of events.
- Every issue shows its title, its level, the number of events it holds, the number of affected users and the last time it was seen.
- The list is sortable by the number of events, by the number of affected users, by the first seen and by the last seen, and filterable by level, status, project and search.
- The detail of an issue shows its fingerprint, its first and last time, and its events: the latest one is expanded (its stack trace and its context are visible without a click) and the older ones stay in an accordion.
- The status workflow of an issue is its own (`open`, `in_progress`, `resolved`, `ignored`, `archived`); the detail of an event shows the status of the issue it belongs to next to the status of the event.
- The raw event stream stays reachable at `/errors`: it is the list of everything that arrived, not the list of the problems.

### Projects & API Keys
- Project CRUD
- API key generation with one-time plaintext display

### Demo data (development only)
- The projects view has a button that seeds the demo data of the admin that is logged in, so the SPA can be seen with grouped issues without a command in a terminal. The button only exists in the development build (`import.meta.env.DEV`), so a deployment never shows it.
- The button calls `POST /api/demo-data`, which seeds a demo project of that admin through the real ingest, and says what it seeded with a toast (the number of issues and events). The endpoint refuses the production environment unless `GLITCHVY_DEMO_DATA_ENABLED=true` turns it on explicitly.
- Copy to clipboard support

## API Integration

The frontend expects a Laravel backend with these endpoints:

```
GET    /api/glitchvy/csrf-cookie     # Bootstrap the XSRF token cookie
POST   /api/auth/login               # Login (session cookie)
POST   /api/auth/logout              # Logout
GET    /api/auth/me                  # Current user
GET    /api/projects                 # List projects
POST   /api/projects                 # Create project
POST   /api/projects/{id}/api-keys   # Create API key
GET    /api/glitchvy/errors          # List errors (with filters)
GET    /api/glitchvy/errors/{id}     # Error detail
PATCH  /api/glitchvy/errors/{id}/status # Update status
GET    /api/glitchvy/errors/{id}/screenshot # Screenshot download
GET    /api/glitchvy/issues         # List issues (with filters and sort)
GET    /api/glitchvy/issues/{id}    # Issue detail (with its latest events)
PATCH  /api/glitchvy/issues/{id}/status # Update the status of an issue
```

## Ionic CLI vs Vite

**Both commands are supported.** They run the same Vite, with the same
model of ports:

- `pnpm dev` uses the port of the model: the option of the command line,
  then the file of the mode, with the shell overriding it.
- `ionic serve` uses the port of the model too: the hook `serve:before` gives
  the CLI that port before the CLI computes its own, so the precedence is
  the same (the option of the command line, then the shell, then the file
  of the mode, then the default of Ionic). The port that the model names
  has to be free at the moment of the check: the hook fails with a clear
  message when the port is taken, on every source of the model (the option
  of the command line included), because the Ionic CLI takes the first free
  port from the one it holds. The check binds the same address that the dev
  server uses, and it tells a port that another process holds from a port
  that this user cannot bind.

  The check is a point in time. `pnpm dev:admin` never moves to another port
  silently (`strictPort: true`): a busy port is a failure with a clear
  message. The Ionic CLI resolves its own port before it starts Vite and
  takes the first free port at or above the one it holds, so a port that
  another process takes between the check and that bind still moves the dev
  server, with no failure and no report. The publication of the runtime
  channel (`.dev-runtime/frontend.json`) names the port that the dev server
  really took, and the proxy follows it.

To choose the port explicitly under Ionic, use its own option
(`ionic serve --port=9001`). To move the API and the SPA at once, use the
variables of the model (`BACK_PORT=9000 FRONT_PORT=9001 pnpm dev:admin`).

8100 is the default of this project: it is the port of Ionic, the framework
the SPA is built with. The dev server of this repository is Vite, but the
project follows the convention of the framework it is built with, so the
default of the model and the default of the Ionic CLI are the same port.

## License

AGPL-3.0-only, same as the rest of the repository. See [LICENSE](../LICENSE).