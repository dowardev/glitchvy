# Glitchvy Server

Sentry-like error reporting SaaS server built with Laravel 13+. Multi-tenant, API-key authenticated, with admin dashboard endpoints.

## Features

- **Multi-tenant**: Projects isolated by API keys
- **Error ingestion**: REST API for error reports with rich metadata
- **Issue grouping**: The events are grouped into issues on the server, with a fingerprint that survives a deploy, so the triage happens on problems and not on a stream of events
- **Screenshot support**: Upload and serve error screenshots
- **Admin API**: Sanctum-authenticated endpoints for project/key/error management
- **CLI commands**: Project creation, API key generation, error pruning
- **Events**: `ErrorReported` event dispatched on new errors
- **Soft deletes + pruning**: Configurable retention with `glitchvy:prune`

## Requirements

- PHP 8.3+
- Composer
- SQLite (default) or MySQL/PostgreSQL

## Installation

```bash
cd back
composer install
cp .env.development.example .env.development
php artisan key:generate
php artisan migrate
php artisan db:seed  # creates admin@glitchvy.app user
```

## Configuration

The env file of the mode is the file that the server reads: `back/.env.development`
in development, `back/.env.production` in production. The generic file
(`back/.env`) and the local variants never decide anything: a declaration they
hold is reported as ignored when it disagrees with the source that decides,
and a declaration that holds the same value is not reported, because nothing
is displaced. The value of an ignored declaration is never printed, with one
exception: the model of the ports reports every declaration of a port in a
file that never decides it, and prints the value that the declaration holds.

Key environment variables (see `.env.development.example`):

| Variable | Description | Default |
|----------|-------------|---------|
| `DB_CONNECTION` | Database driver | `sqlite` |
| `DB_DATABASE` | Database path | `database/database.sqlite` |
| `GLITCHVY_RETENTION_DAYS` | Days before an error report is pruned | `30` |
| `GLITCHVY_STORAGE_DISK` | Filesystem disk for screenshots | `private` |
| `GLITCHVY_RATE_LIMIT` | Ingest rate limit per project (`requests,minutes`) | `60,1` |
| `GLITCHVY_LOGIN_RATE_LIMIT` | Admin login rate limit per IP and email (`requests,minutes`) | `5,1` |
| `GLITCHVY_CSRF_RATE_LIMIT` | Rate limit of the CSRF cookie endpoint, per IP (`requests,minutes`) | `60,1` |
| `SANCTUM_STATEFUL_DOMAINS` | Extra origins allowed to authenticate with the session cookie. The loopback origins are stateful in every environment | (empty: `config/sanctum.php` adds the loopback) |
| `CORS_ALLOWED_ORIGINS` | Origins allowed to call the API (`*` by default: the SDK posts from the consumer app's own origin) | `*` |
| `SERVER_PORT` | The port of the API. The default of the model decides it; declare it in `back/.env.development` to move it, and `BACK_PORT` in the shell overrides it for one run | `8000` |
| `FRONTEND_URL` | The origin of the SPA. A loopback origin takes the resolved frontend port | `http://localhost:8100` |
| `SESSION_SAME_SITE` | SameSite attribute of the session cookie | `lax` |
| `SESSION_SECURE_COOKIE` | Send the session cookie over HTTPS only | `false` |

The `private` disk points to `storage/app/private` and is not publicly accessible.

A cross-origin deployment (the SPA served from another host) needs
`SANCTUM_STATEFUL_DOMAINS` and `CORS_ALLOWED_ORIGINS` to list that host, plus
`SESSION_SAME_SITE=none` and `SESSION_SECURE_COOKIE=true`, otherwise the
browser refuses to send the session cookie. The SPA and the API must also
share a site: the XSRF token lives in a readable cookie, and the browser only
exposes a cookie to the domain that set it. Serving the SPA from the same
host as the API (or from a sibling subdomain) and proxying `/api` keeps both
cookies usable.

## Running

```bash
php artisan serve
# Server runs on http://localhost:8000
```

The port is 8000, the default of the model: `back/.env.development` can
declare it (`SERVER_PORT`), and the shell overrides it for one run:

```bash
BACK_PORT=9000 php artisan serve   # → http://localhost:9000
```

The `--port` of the command line wins over the shell and over the file, and
the declaration that it displaces is reported:

```bash
php artisan serve --port=9001   # → http://localhost:9001
```

`BACK_PORT` is mapped to the `SERVER_PORT` that `artisan serve` reads. The
port of the SPA (`FRONT_PORT`, that the file of the mode can declare) and the
port of the API share one model, so the allowlists of the API name the
origin the SPA really serves. See [the ports of the development](../README.md#the-ports-of-the-development).

## API Endpoints

### Ingestion (API Key Auth)

All ingestion endpoints require `Authorization: Bearer <api_key>` header.

| Method | Endpoint | Description |
|--------|----------|-------------|
| `POST` | `/api/glitchvy/errors` | Create error report |
| `POST` | `/api/glitchvy/errors/{id}/screenshot` | Upload screenshot |

Both endpoints are rate limited per project (`GLITCHVY_RATE_LIMIT`): past the
budget the endpoint answers `429`.

**Error Report Payload:**
```json
{
  "event_id": "uuid (optional)",
  "app_version": "1.0.0",
  "environment": "production",
  "platform": "web",
  "route": "/api/users",
  "user_agent": "Mozilla/5.0...",
  "level": "error",
  "error_name": "ValidationException",
  "error_message": "The email field is required.",
  "error_type": "ValidationError",
  "error_stack": "Stack trace...",
  "entity_type": "user",
  "entity_id": 123,
  "operation": "create",
  "tags": {"source": "api", "area": "validation"},
  "data": {"field": "email"},
  "user_id": 456,
  "user_payload": {"id": 456, "email": "test@example.com"},
  "breadcrumbs": [{"type": "navigation", "data": {"to": "/users"}}]
}
```

`level` is one of `debug`, `info`, `warning`, `error`, `critical`. `tags` is an
object of string values (the shape the SDK sends and the dashboard renders as
`key: value` badges); a JSON list is rejected with `422`.

**Server-side scrubbing:** the free-form columns (`data`, `user_payload`,
`breadcrumbs`) are scrubbed before they are stored, so a client that does not
use the SDK cannot store credentials verbatim. The rules mirror the SDK's:
field names such as `password`, `secret`, `token` and `api_key` are redacted
anywhere in the tree, credential headers (`cookie`, `authorization`,
`set-cookie`, `x-api-key`, `x-csrf-token`) are redacted inside a `headers`
object, and credential-shaped `Bearer <token>` runs inside strings are
redacted. A purely alphabetic run counts as a credential from 8 characters
on (`Bearer abcdefgh`), while a shorter word stays readable (`Bearer token`);
the closing delimiters are set apart before the shape is judged, so
`request failed (Bearer abcdefgh)` becomes `request failed (Bearer
[REDACTED])`. The SDK applies the same rule, so client and server do not
disagree. The
SDK's client-side scrubber stays the first layer; this one is
the backstop.

### Admin (Sanctum)

Two ways to authenticate:

- **Browser session (the admin SPA).** `POST /api/auth/login` from an origin
  listed in `SANCTUM_STATEFUL_DOMAINS` opens a session: the response sets an
  httpOnly session cookie and the body carries `token: null`. The SPA first
  calls `GET /api/glitchvy/csrf-cookie` and echoes the readable `XSRF-TOKEN`
  cookie back in the `X-XSRF-TOKEN` header on every mutating request.
- **API client.** A login from anywhere else returns a bearer token:
  `Authorization: Bearer <sanctum_token>`.

**Which origins open a session.** The stateful domains are the loopback
interface plus whatever `SANCTUM_STATEFUL_DOMAINS` declares. The loopback
entries are `localhost`, `localhost:*`, `127.0.0.1`, `127.0.0.1:*`, `[::1]` and
`[::1]:*`: the port wildcard is on purpose, because the port of the admin SPA
can move (the shell overrides it for one run, and the dev server publishes the
port it really took), and a domain without a port does not match the bare host
— `localhost` alone would leave the SPA unauthenticated on every port but the
default one.

The wildcard is a `Str::is` pattern, not a Sanctum feature: Sanctum matches the
browser origin against `"<entry>/*"` and `Str::is` understands the glob, so
`localhost:*` covers every port of that host. A deployment adds its own domain
to `SANCTUM_STATEFUL_DOMAINS`, which **adds** to the loopback list instead of
replacing it: the loopback stays stateful in every environment.

Two consequences worth knowing:

- Any process on the machine can reach the API with a first-party origin. It
  still needs the httpOnly session cookie and the XSRF token, so it cannot
  open a session on its own.
- The IPv6 loopback is listed in its bracketed form (`[::1]`), the one a browser
  sends in an origin.

The difference is visible in the login response: a stateful origin gets a
session cookie and `token: null`, anything else gets a bearer token. The SPA
only speaks the cookie session, so a login from an origin the API does not
know leaves it authenticated in the UI and answering `Unauthenticated` on its
first data request.

Opening a session revokes the admin tokens that carry the default device name
(`api-token`), which is what the previous SPA flow issued: those tokens never
expired on their own, so they would have kept working after the session ended.
A client that names its device (`device_name` in the login payload) keeps its
token. `POST /api/auth/logout` is exempt from the CSRF check (it still requires
authentication and only ends the caller's own session), so a bearer client that
sends a first-party origin can revoke its token instead of getting a `419`.

| Method | Endpoint | Description |
|--------|----------|-------------|
| `GET` | `/api/glitchvy/csrf-cookie` | Bootstrap the XSRF token cookie (browser session, rate limited per IP) |
| `GET` | `/api/glitchvy/errors` | List errors (cursor paginated, filterable) |
| `GET` | `/api/glitchvy/errors/{id}` | Show error with screenshots |
| `PATCH` | `/api/glitchvy/errors/{id}/status` | Update status (open/in_progress/resolved/ignored) |
| `GET` | `/api/glitchvy/errors/{id}/screenshot` | Download screenshot |
| `GET` | `/api/glitchvy/issues` | List issues (cursor paginated, filterable, sortable) |
| `GET` | `/api/glitchvy/issues/{id}` | Show an issue with its latest events |
| `PATCH` | `/api/glitchvy/issues/{id}/status` | Update the status of an issue (open/in_progress/resolved/ignored/archived) |
| `GET` | `/api/projects` | List the projects of the authenticated admin |
| `POST` | `/api/projects` | Create project (owned by the authenticated admin) |
| `GET` | `/api/projects/{id}/api-keys` | List the API keys of a project |
| `POST` | `/api/projects/{id}/api-keys` | Create API key for project |
| `POST` | `/api/auth/login` | Login (session for a browser, token for an API client) |
| `POST` | `/api/auth/logout` | End the session or revoke the current token |
| `GET` | `/api/auth/me` | Current user |
| `POST` | `/api/demo-data` | Seed the demo data of the authenticated admin (development only) |

**Demo data for the SPA:** `POST /api/demo-data` seeds a demo project of the
authenticated admin with 100 events of 7 failures grouped into 7 issues, and
answers `201` with the project and the counters. The events travel the real
ingest, so the demo shows the grouping that the product really does, and
seeding it twice does not duplicate anything. The endpoint refuses the
production environment (`403`) unless `GLITCHVY_DEMO_DATA_ENABLED=true` turns
it on explicitly. The button of the admin SPA that calls it only exists in the
development build.

`POST /api/auth/login` is rate limited per IP and email
(`GLITCHVY_LOGIN_RATE_LIMIT`): past the budget it answers `429`.

**Project ownership:** every project belongs to an admin. The project endpoints
are scoped by the authenticated admin: the listing holds only the projects that
admin owns (plus the ones nobody owns), and a project of another admin is a
`404`, not a `403`, so the caller cannot learn that it exists. The projects that
existed before the ownership column was added are assigned to the operator (the
first admin) by the migration, so none of them is left unreachable.

**Error report ownership:** the error report endpoints are scoped by the same
relation: a report belongs to a project, and a project belongs to an admin. The
listing holds only the reports of the projects the authenticated admin owns
(plus the ones nobody owns), and a report of a project of another admin is a
`404`, not a `403`, on the detail, the status update and the screenshot
download.

**Issue ownership:** the issue endpoints follow the same rule. An issue belongs
to a project, so an issue of a project of another admin is a `404` on the list
(it is simply not in it), on the detail and on the status update.

**Query parameters for `/api/glitchvy/errors`:**
- `environment`, `status`, `level`, `project_id`, `search`, `per_page` (`limit`
  is accepted as an alias)

**Issue grouping:** every ingested event is resolved into an issue, inside the
same transaction that writes the event. The key of the group is a fingerprint
computed on the server from the error type and the normalized top frames of the
stack trace: it survives a deploy (no line numbers, no timestamps, no addresses)
and it does not depend on the client, so a consumer that does not use the SDK
gets the same groups. An issue holds the number of events, the number of
affected users (counted exactly, through a pivot of the distinct users), the
level of the most severe event and the first and the last time it was seen.

The events that already existed are grouped with:

```bash
php artisan glitchvy:backfill-issues
```

The command is idempotent: it rebuilds the counters of the issues it touches,
so running it twice does not count the same event twice. It accepts `--project`
to group the events of one project only (by id, by name or by slug) and
`--dry-run` to see what it would do. The repair of the drifted counters follows
the same scope: a run with `--project` repairs the issues of that project only,
and its dry run reports only their drift. A numeric `--project` selects the project
with that id first, so a project whose name or slug is a number never shadows
it; when no project has that id, the value is matched as a name or a slug. The
dry run is a preview: it writes
nothing, and it reports the counters it would repair. A project that does not
exist is an error: the command stops and says so, instead of grouping nothing and
reporting success.

**Query parameters for `/api/glitchvy/issues`:**
- `status`, `level`, `project_id`, `search`, `per_page`, and `sort` (`count`,
  `users_affected`, `first_seen_at` or `last_seen_at`, which is the default)

## CLI Commands

```bash
# Create a project (owned by the first admin; --user=<email> picks another)
php artisan glitchvy:create-project --name="My App" --slug=my-app
php artisan glitchvy:create-project --name="My App" --slug=my-app --user=me@example.com

# Create an API key (for a project of the operator; --user=<email> picks another admin)
php artisan glitchvy:create-api-key --project=my-app --name="Production Key"
php artisan glitchvy:create-api-key --project=my-app --name="Production Key" --user=me@example.com

# Prune old soft-deleted errors (dry run)
php artisan glitchvy:prune --days=30 --dry-run

# Actually prune (defaults to GLITCHVY_RETENTION_DAYS)
php artisan glitchvy:prune

# Group the existing error reports into issues (idempotent)
php artisan glitchvy:backfill-issues

# Only one project: its events and the drift of its issues (dry run)
php artisan glitchvy:backfill-issues --project=my-app --dry-run

# Seed a demo project with grouped error data (local sandbox)
php artisan glitchvy:demo-data

# With another password for the demo admin
php artisan glitchvy:demo-data --password=mi-clave

# Seed another connection on purpose (the default is the sandbox)
php artisan glitchvy:demo-data --database=sqlite

# Adopt the demo project of the versions before the marker (only when you name it)
php artisan glitchvy:demo-data --adopt-legacy=demo-app
```

**Demo data:** `glitchvy:demo-data` seeds a sandbox project (`demo-app`) with
100 events of 7 different failures, grouped into 7 issues, and the admin that
owns it, so the SPA has something real to show. The login is
`demo@glitchvy.test` / `demo1234`; the password can be changed with
`--password` or with the `GLITCHVY_DEMO_PASSWORD` environment variable, and the
command says so when the published default is the one in use. The password is
never printed: it is read from the option, from the environment or from the
default, in that order. The final report names the account and where its
password comes from, and it publishes the password itself never.

The sandbox has to be a file: an in-memory database belongs to the process
that writes in it, so the application, which runs in another process, would
read an empty database. The command refuses a sandbox of the `demo` connection
that is not a file instead of announcing a demo that nobody can see, and the
message says which connection, which setting and which file to use. A
connection whose SQLite path is empty is refused the same way, whichever
connection it is, because an empty path is not a file either and the driver
cannot open it. Another connection seeded on purpose with
`--database=<connection>` keeps working; if its database belongs to a single
process, the command warns about it.

**The demo lives in its own sandbox.** By default the command writes in the
`demo` connection, a SQLite file of its own (`back/database/demo.sqlite`), and
never in the database that the application uses. The first run creates the file
and its schema. To see the demo in the SPA:

```bash
cd back
php artisan glitchvy:demo-data
DB_CONNECTION=demo php artisan serve --port=8000

# in another terminal
cd front && pnpm dev
```

`DB_CONNECTION=demo` makes the API read the sandbox file
(`back/database/demo.sqlite`). `DB_CONNECTION=sqlite DB_DATABASE=$(pwd)/database/demo.sqlite`
does the same by hand.

**If the app you open is empty, the API is reading another database.** The
demo is seeded in its own sandbox on purpose, so the database that the
application uses by default (`back/database/database.sqlite`) has no demo data
at all. There are two ways to see the demo, and both are one command:

```bash
# (a) run the API against the sandbox; the app shows the demo as it is
cd back
DB_CONNECTION=demo php artisan serve --port=8000

# (b) seed the demo in the database that the app already uses
cd back
php artisan migrate                       # the app needs the schema of #34
php artisan glitchvy:demo-data --database=mysql   # the connection of your app
```

Option (b) adds the demo account, the `demo-app` project, its 7 issues and its
100 events to the database of the application, next to whatever it already
holds; the command only rewrites the rows of the demo project, so it can be
run again without duplicating anything.

The connection name is the one of your application, not always `sqlite`: with
MySQL it is `mysql`, and `php artisan db:show` says which connection and which
database are in use. That database also needs the schema of this feature, so
run `php artisan migrate` before seeding it.

The SPA proxies the API to the resolved port of the API (`http://localhost:8000`
by default), so it shows the demo project, its 7 issues and its 100 events
without any further setting. Use
`--database=<connection>` to seed another connection on purpose.

The command only rewrites the rows of the demo project, so it can be run as many
times as needed without duplicating the data, and it never touches the data of
another project.

**The demo of the versions before the marker is adopted only when you name it.**
A demo project that was created before the marker existed (`projects.is_demo`)
is recognized by the data it owns, and that data can be forged by anybody who
can ingest an event, so the command never adopts a project on its own: it would
risk adopting an ordinary project and rebuilding it, which destroys its data.
When the demo of an old installation has to be migrated, name it explicitly:

```bash
php artisan glitchvy:demo-data --adopt-legacy=demo-app
```

The command adopts that project only when it owns the whole data of the demo,
and it refuses (with a message that says so, and without touching anything)
when the named project does not exist or does not own it. Without the option,
the demo lands in a project of its own, and the project of the old installation
keeps its data.

The command refuses to run instead of guessing when something is not a sandbox:

- it does nothing in the `production` environment;
- it does nothing when the `--password` option is empty;
- it does nothing when the `--adopt-legacy` option is empty or is given
  without a value, because an option that was asked for and cannot be
  honoured is never ignored in silence;
- it does nothing when the `--database` option is empty or names a connection
  that does not exist;
- it does nothing when the slug `demo-app` belongs to a project of another
  owner, or when the account `demo@glitchvy.test` exists without owning the
  demo project, because the rebuild would destroy data that is not the demo one;
- the account, the project, the wipe and the rebuild happen in one
  transaction, so a failure leaves the database as it was: no half built demo
  project, no demo account and no changed password.

The prune command is scheduled daily (`Schedule::command('glitchvy:prune')->daily()`),
so run `php artisan schedule:work` on the server.

## Testing

```bash
vendor/bin/phpunit
# or
php artisan test
```

Tests use in-memory SQLite and Orchestra Testbench.

## License

AGPL-3.0-only