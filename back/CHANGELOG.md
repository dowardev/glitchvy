# Changelog

All notable changes to `dowardev/glitchvy-server` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Fixed

- The `--dry-run` of `glitchvy:backfill-issues` repaired the counters of the issues that drifted before it printed the preview, so the dry run wrote to the database while it claimed to be a preview. The dry run writes nothing now: it reports the counters it would repair and the events it would group.
- The count of an event and the attachment of that event were two separate writes, so an interruption between them left the counter of the issue counting an event that no issue had, or an event attached to an issue that did not count it. Both writes are one transaction now, in the live path of the ingest and in the backfill: a failure rolls back the count with the attachment.
- The value of the `--project` option was printed into the terminal as it came, so a value with escape sequences could make the terminal print anything. The control characters are stripped from the value and from the names of the projects before they are printed.
- The `--project` option of `glitchvy:backfill-issues` was documented with a project name but was cast to an integer: the documented invocation (`--project=my-app`) matched no project, grouped no event and still reported success. The option takes the id, the name or the slug of the project now, and a project that does not exist is an error instead of a silent no-op.
- A numeric `--project` selected the project by name or slug before its id, so a project whose name or slug was a number shadowed the project with that id: the backfill grouped the events of the wrong project and reported success. A numeric value selects the project with that id first, and it falls back to the name or the slug only when no project has that id.
- The backfill attached the events while it ran and rebuilt the counters at the end, so an interruption left the counters of the issues stale, and the rerun never picked those events up again because they were already attached. The counters of the issues that drifted are repaired at the start of every run, each event is counted and attached in the same unit of work, and the counters of the issues of each batch are rebuilt at the end of the batch.
- The level of an issue and the event it points at were written unconditionally, so two concurrent ingests of the same error could lower the level of the issue or leave it pointing at an older event. The level only goes up and the latest event only moves forward now, and the comparison happens in the database.
- The rebuild of an issue took the level that the issue already had as its seed, so a stale `critical` was never recomputed. The level of an issue comes from the levels of its events now.
- The fingerprint of an issue dropped the Go frames: a Go frame has no file (`main.handler()`), the frame was discarded and the error fell back to the message, so every Go error of the project landed in one issue. A frame without a file is now a frame: the function alone identifies it, and the hexadecimal addresses are normalized, so the same panic keeps its group across two deploys.
- The fingerprint replaced the quoted values of the message by a placeholder: `Cannot delete 'invoice'` and `Cannot delete 'subscription'` were the same issue, and two unrelated problems were merged into one. The quoted values are kept (they are what tells two problems apart); the numbers, the uuids and the hexadecimal runs are still normalized, inside the quotes too.
- The counters of an issue were rebuilt by loading every event of the issue into the memory of the process, and the backfill did it for every issue it touched. The counters are now aggregated by the database (the count, the distinct users, the first and the last time, the most severe level), the events are never loaded, and the pivot of the affected users is written in batches.
- An issue that was deleted (soft delete) kept the fingerprint of its group, and the next event of that group was counted into the deleted issue, which no admin can see. The events of a deleted group stay ungrouped now, and the backfill reports how many it left out.
- The search of the issues treated the `%` and the `_` of the typed text as wildcards: the search for `%` answered with every issue. The wildcards are escaped, so the search looks for the text the admin typed.
- The server-side scrubber did not redact a short alphabetic bearer credential: `Bearer abcdefgh` was stored verbatim, because the rule only caught runs of 16 characters or more. A purely alphabetic run now counts as a credential from 8 characters on, while a shorter word stays readable (`Bearer token`) and a list of prose words keeps the longer ones readable (`Bearer authentication failed`). The SDK applies the same rule, so the two layers do not disagree.
- The server-side scrubber did not redact a bearer credential followed by a closing delimiter: in `request failed (Bearer abcdefgh)` the closing parenthesis broke the token shape and the credential was stored verbatim. The closing delimiters and the sentence punctuation are now set apart before the shape is judged and put back after the mask, so the text keeps its structure.
- The server-side scrubber no longer discards the payload structure below its depth limit. A payload nested deeper than 32 levels is accepted by the ingestion endpoint, but the affected subtree used to be stored with its nested arrays collapsed into empty arrays, so the stored column no longer had the structure the client sent. The subtree is now masked leaf by leaf: every level keeps its shape (an object stays an object, a list stays a list) and only the leaf values are replaced with `[REDACTED]`.
- The admin SPA could not open a session from a loopback port other than the default ones, and answered `Unauthenticated` on its first data request. The stateful domains now cover the loopback interface on any port (the SPA runs on a port of its own, and it changes between runs), and `SANCTUM_STATEFUL_DOMAINS` adds the deployment domains to that list instead of replacing it. The port wildcard is a `Str::is` pattern (Sanctum matches the origin against `"<entry>/*"`), not a Sanctum feature.
- The per-project rate limit on the ingestion endpoints was never applied. The throttle ran before the project API key was authenticated, so the limiter had no project to count and every report was accepted: three reports in a row answered `201`, `201`, `201` instead of `201`, `201`, `429`, and no `X-RateLimit-*` header came back. The authentication now runs before the limiter, the quota is enforced per project as documented, and the effective order is pinned by a contract test over the real application bootstrap.
- A request rejected by the CSRF check opened a session anyway. The Sanctum stateful stack (`StartSession` among others) ran before the first-party throttle, so a rejected request still answered with a session cookie and left a row in the `sessions` table. The throttle now runs before the stateful stack, and a rejected request leaves no session behind.

### Added

- Issue grouping: the events are grouped into issues on the server, so the admin triages a dozen real problems instead of an infinite list of events. Every ingested event is resolved into an issue inside the same transaction that writes it, and the key of the group is a fingerprint computed from the error type and the normalized top frames of the stack trace: no line numbers, no timestamps, no addresses, so the same failure keeps its group across a deploy and a client that does not use the SDK gets the same grouping. An issue holds the number of events, the number of affected users (counted exactly, through a pivot of the distinct users, so a user that hits the same issue ten times is counted once), the level of its most severe event and the first and the last time it was seen. The events that already existed are grouped with `php artisan glitchvy:backfill-issues`, which is idempotent: it rebuilds the counters of the issues it touches, so running it twice does not count the same event twice.
- The admin issue API: `GET /api/glitchvy/issues` (filters: `status`, `level`, `project_id`, `search`, `per_page`; sortable by `count`, `users_affected`, `first_seen_at` or `last_seen_at`), `GET /api/glitchvy/issues/{id}` (the issue with its latest events) and `PATCH /api/glitchvy/issues/{id}/status` (`open`, `in_progress`, `resolved`, `ignored`, `archived`). The endpoints are scoped by project ownership like the error endpoints, so an issue of a project of another admin answers `404`. The detail of an event now carries the status of its issue.

- The ingestion endpoint scrubs the free-form columns of the stored error report (`data`, `user_payload`, `breadcrumbs`) with the same rules as the SDK's client-side scrubber: field names such as `password`, `secret`, `token` and `api_key` are redacted anywhere in the tree, credential headers (`cookie`, `authorization`, `set-cookie`, `x-api-key`, `x-csrf-token`) are redacted inside a `headers` object, and credential-shaped `Bearer <token>` runs inside strings are redacted. The SDK's scrubber was the only PII boundary in the product, so anything it did not redact — or anything a client that does not use the SDK sent — was stored verbatim.
- Project ownership: the `projects` table has a `user_id` column and every admin project endpoint is scoped by the authenticated admin (`GET`/`POST /api/projects`, `GET`/`POST /api/projects/{id}/api-keys`). A project of another admin answers `404`. The projects that already existed are assigned to the operator (the first admin) by the migration.
- Error report ownership: the error report endpoints (`GET /api/glitchvy/errors`, `GET /api/glitchvy/errors/{id}`, `PATCH /api/glitchvy/errors/{id}/status`, `GET /api/glitchvy/errors/{id}/screenshot`) are scoped by the same relation, since a report belongs to a project. The listing holds only the reports of the projects the authenticated admin owns (plus the ones nobody owns), and a report of a project of another admin answers `404`.
- Initial release of the standalone Laravel 13 multi-tenant error-reporting server.
- Multi-tenant schema: `projects`, `api_keys`, `users`, `error_reports` (scoped by `project_id`), `error_screenshots`.
- Ingestion endpoint `POST /api/glitchvy/errors`, authenticated with a per-project API key sent as a Bearer token. The key is stored hashed; only its prefix is kept in clear for lookup.
- Screenshot upload endpoint `POST /api/glitchvy/errors/{id}/screenshot` (multipart), scoped to the owning project.
- Admin API authenticated with a Sanctum token:
  - `POST /api/auth/login`, `POST /api/auth/logout`, `GET /api/auth/me`
  - `GET` / `POST /api/projects`, `GET` / `POST /api/projects/{id}/api-keys`
  - `GET /api/glitchvy/errors` (filters: `level`, `status`, `environment`, `project_id`, `search`, `per_page`), `GET /api/glitchvy/errors/{id}`, `PATCH /api/glitchvy/errors/{id}/status`, `GET /api/glitchvy/errors/{id}/screenshot`
- Artisan commands: `glitchvy:create-project`, `glitchvy:create-api-key`, `glitchvy:create-admin`, `glitchvy:prune --days=N [--dry-run]`.
- `ErrorReported` event, fired whenever a report is stored.
- `ErrorReportResource`, the single place where the stored column names are mapped to the API shape the admin SPA consumes (`message`, `type`, `stack_trace`, `context`, `count`, `first_seen_at`, `last_seen_at`).
- Rate limiting on the ingestion endpoints (`POST /api/glitchvy/errors` and the screenshot upload), applied per project. The budget comes from `GLITCHVY_RATE_LIMIT` (`requests,minutes`, default `60,1`), so one noisy project cannot exhaust another's quota.
- Rate limiting on the admin login (`POST /api/auth/login`), applied per IP and email. The budget comes from `GLITCHVY_LOGIN_RATE_LIMIT` (default `5,1`).
- `config/glitchvy.php`, the one place the documented configuration lives: `GLITCHVY_RATE_LIMIT`, `GLITCHVY_LOGIN_RATE_LIMIT`, `GLITCHVY_RETENTION_DAYS` and `GLITCHVY_STORAGE_DISK`, all listed in `.env.example`.
- A daily schedule for `glitchvy:prune`, so retention is enforced without a human running the command.
- A `private` filesystem disk, the default place where screenshots are stored. It is not publicly accessible.
- `config/cors.php`, with `CORS_ALLOWED_ORIGINS` to narrow it down. The default allows any origin: the SDK posts from the browser of the consumer application, from that application's own origin.
- SPA session authentication: a first-party request (one whose origin is listed in `SANCTUM_STATEFUL_DOMAINS`) is logged in with the session guard and answers `token: null`. A plain API client still receives a bearer token.
- `GET /api/glitchvy/csrf-cookie`, which bootstraps the `XSRF-TOKEN` cookie that a browser session echoes back in the `X-XSRF-TOKEN` header.
- `config/cors.php`, with `supports_credentials` and no wildcard origin, plus the `SANCTUM_STATEFUL_DOMAINS` and `CORS_ALLOWED_ORIGINS` variables in `.env.example`.

### Changed

- `glitchvy:create-project` and `glitchvy:create-api-key` accept `--user=<email>` and default to the first admin (the operator). A project created from the CLI belongs to that admin, and the API key command only reaches the projects of the admin it acts for.
- The error status workflow is `open` → `in_progress` → `resolved`, with `ignored` for reports that will not be fixed. The pre-SPA values `triaged` and `closed` are gone from the schema, the model and the API.
- `error_reports.event_id` is now `NOT NULL`. A unique index does not constrain NULLs, so an event without an id would have defeated the dedup guarantee. The ingestion endpoint mints a UUID when the payload carries none.
- `glitchvy:prune` defaults to the configured retention days (`GLITCHVY_RETENTION_DAYS`, default 30) instead of a hardcoded 30. `--days` still overrides it. It now prunes the live reports older than the retention as well: nothing soft deletes an error report, so a prune that only looked at the trashed rows would never delete anything.
- Screenshots are stored on the disk named by `GLITCHVY_STORAGE_DISK` (default `private`, falling back to the previous `GLITCHVY_SCREENSHOT_DISK`), instead of reading the environment directly.
- The admin SPA authenticates with an httpOnly session cookie instead of a bearer token kept in `localStorage`. The login and logout endpoints keep serving API clients a bearer token.
- Opening a session revokes the admin tokens that carry the default device name (`api-token`), which is what the previous SPA flow issued. Those tokens never expired on their own, so they would have kept working after the session ended. A client that names its device keeps its token.
- `POST /api/auth/logout` is exempt from the CSRF check. It still requires authentication and only ends the caller's own session, and a bearer client that sends a first-party origin can now revoke its token instead of getting a `419`.
- The ingest contract for `tags` is the object map the SDK sends and the dashboard renders (`{"source": "console.error"}`). A JSON list is now rejected with a clear message instead of being stored with numeric keys and rendered as `0: api`.
- The backend test suite boots the real application (`back/bootstrap/app.php`) and the real route file instead of a copy of the routes declared inline in the test case, so a route that fails to register in production fails the suite as well. A contract test pins the effective route set, and a second one pins the effective middleware order and the stateful stack the browser requests actually run through.

### Fixed

- API key authentication now checks every key that shares the queried prefix instead of only the first row returned, so two keys with a colliding prefix can no longer make one of them unauthenticatable.
- `api_keys.key_prefix` now carries a unique index. The migration refuses to run if the table already holds duplicates, listing them rather than dropping data silently.
- Creating a project no longer fails with a 500 when two requests race for the same name. The insert is retried with a fresh random suffix, and the endpoint returns 409 if it keeps losing the race.
- Project slugs are generated automatically from the project name, with a random suffix on collision.
- The ingestion endpoint had no rate limit. The per-project API key ships in the browser bundle of every consumer app, and `Access-Control-Allow-Origin: *` removed the browser-side barrier, so anyone who extracted the key could flood the database.
- The admin login had no throttle, so the credentials could be brute-forced.
- The documented environment variables (`GLITCHVY_RETENTION_DAYS`, `GLITCHVY_STORAGE_DISK`, `GLITCHVY_RATE_LIMIT`) were read by no code, and the one variable that existed (`GLITCHVY_SCREENSHOT_DISK`) was undocumented.
- The error list ignored the page size the SPA asked for: the SPA sent `limit` and the API read `per_page`, so the list was always 20 rows. The API reads `per_page` now and still accepts `limit` as an alias.

## [0.0.0]

> Not released.
