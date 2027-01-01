# Changelog

All notable changes to `glitchvy-admin` are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added

- Issue triage, tracked in [issue #34](https://github.com/dowardev/glitchvy/issues/34): the project screen shows the **issues** of the project instead of its raw events, because the server now groups the events that share a fingerprint. Every issue shows its title, its level, the number of events it holds, the number of affected users and the last time it was seen; the list is sortable by the number of events, by the number of affected users and by the first and the last time it was seen, and filterable by level, status, project and search. The detail of an issue shows its fingerprint, its first and last time and its events: the latest one is expanded (its stack trace and its context are visible without a click) and the older ones stay in an accordion. The status of an issue is its own (`open`, `in_progress`, `resolved`, `ignored`, `archived`), and the detail of an event shows the status of the issue it belongs to next to the status of the event. The raw event stream stays reachable at `/errors`: it is the list of everything that arrived, not the list of the problems.
- The projects view has a button that seeds the demo data of the admin that is logged in, so the SPA can be seen with grouped issues without a command in a terminal. The button only exists in the development build, it says what it seeded (a toast with the number of issues and events), and it reads the list of projects again so the demo project appears in it.
- A strict Content-Security-Policy is injected into production builds (`script-src 'self'`, no inline script, `frame-ancestors 'none'`). The SPA shipped without one, so any XSS could run inline script and exfiltrate the admin session. The `connect-src` origin list is configurable with `VITE_GLITCHVY_CSP_CONNECT_SRC` for a deployment that serves the SPA from another host.
- The SPA authenticates with an httpOnly session cookie. `GET /api/glitchvy/csrf-cookie` bootstraps the readable XSRF token that every mutating request echoes back in the `X-XSRF-TOKEN` header.
- The port of the dev server follows the model of [issue #62](https://github.com/dowardev/glitchvy/issues/62): the file of the mode can declare it (`FRONT_PORT` in `front/.env.development`), the shell overrides it for one run (`FRONT_PORT`), and the proxy of the dev server targets the resolved port of the API instead of a port that a file declares. The frontend follows the mode of the API (the exported `APP_ENV`), so the proxy points at the port that the API really uses. The dev server uses `strictPort`, so a busy port fails with a clear message instead of jumping to another one.
- The SPA resolves its variables in the env file of the mode, tracked in [issue #63](https://github.com/dowardev/glitchvy/issues/63): `front/.env.development` in development and `front/.env.production` in production. Vite does not load the env files by itself any more (`envDir: false`), because it would read the generic file (`.env`) and the local variants (`.env.local`, `.env.<mode>.local`), which decide nothing: a declaration they hold is reported as ignored, with its value never printed. The shell still wins over the file for one run.

- Initial release of the Vue 3 + Ionic 9 admin SPA.
- Login (Sanctum), project list, project detail with API keys, error list with level/status/search filters, and error detail.
- Error status workflow: `open` → `in_progress` → `resolved`, plus `ignored`, changed from the detail view.
- Error detail shows the stack trace, the breadcrumb trail, the captured context, the tags and any uploaded screenshots.
- API key management: create a key, copy its plaintext once, and list the project's existing keys with their prefix and last-used timestamp.
- Screenshot viewer with fullscreen and download.
- Pinia stores for auth, projects and errors; a typed API client; Vue Router 5 with an auth guard.

### Changed

- The SPA reads one env file: the file of the mode. The generic file and the local variants are not a source of anything, they are reported as ignored, and Vite does not read them behind the resolver of the model (`envDir: false`). Tracked in [issue #63](https://github.com/dowardev/glitchvy/issues/63).
- The template of the mode declares no port: the default of the model decides it (8100, the port of Ionic), so a fresh clone runs on the default with the origin that the default names, and the knob (`FRONT_PORT`) stays in the template, commented, for the developer that wants to move the SPA for good. A test pins the template to that contract.
- The `--port` of the command line enters the model of the ports of [issue #62](https://github.com/dowardev/glitchvy/issues/62): it wins over `FRONT_PORT` in the shell and over the file of the mode, and the declaration that it displaces is reported with its origin and the value that decided. The dev server listens on the port that the model resolved, so the report and the publication of the runtime agree with the process. An option that agrees with the declaration displaces nothing, and the declaration keeps the origin of the port. `ionic serve` injects a `--port` of its own (the first free port from 8100), and that option wins there too: the report names the port that the dev server really took.
- The default port of the frontend is 8100, the port of Ionic, the framework the SPA is built with (it was 5173, the default of Vite). The model of [issue #62](https://github.com/dowardev/glitchvy/issues/62) still decides it: the default of the model decides it, the file of the mode can declare it (`FRONT_PORT`), and `FRONT_PORT` in the shell moves it for one run.
- A mutating request that the API refuses with `419` (stale CSRF token) now bootstraps a fresh token and is retried once, instead of failing the action outright.
- The CSRF bootstrap no longer goes through the JSON request path: the endpoint answers `204` without a body (its effect is the cookie it sets), so reading a body from it was a contract mismatch.
- The admin token is no longer kept in `localStorage`. The session lives in an httpOnly cookie the browser attaches on its own, and the SPA restores the session from `GET /api/auth/me` on boot. A token in `localStorage` was readable by any XSS and survived the browser session.
- The page size is sent as `per_page`, the parameter the API reads. The SPA sent `limit`, which the API ignored, so the error list was always 20 rows.
- The error status is edited through an `ion-select` rather than an `ion-segment`. A segment is a navigation control, not a control for changing a single value.
- The admin SPA sticks to stock Ionic: no `<style>` blocks, only Ionic utility classes and components, and an inline style only where no Ionic utility exists (the dark backdrop behind a fullscreen screenshot).
- The project configuration files match the `ionic start` output. The non-stock additions (`@vitejs/plugin-legacy`, `eslint`, `eslint-plugin-vue`, `@vue/eslint-config-typescript`, `cypress`, `terser`) and the `test:e2e` and `lint` scripts that referenced them were removed.

### Fixed

- A direct `ionic serve` ignored the env file of the mode: the Ionic CLI always injects a `--port` of its own (the first free port from 8100) in the command of Vite, and that option won over the file of the mode, so the SPA landed on a port that the model never named. The hook `serve:before` of the project gives the CLI the port of the model before the CLI computes its own, so `ionic serve` obeys the same precedence as `pnpm dev:admin`: the option of the command line wins, then the shell, then the file of the mode, then the default of Ionic. The port that the model names has to be free at the moment of the check, so the hook fails with a clear message when the port is taken. The check covers every source of the model, the `--port` of the command line included: the Ionic CLI takes the first free port from the one it holds, so a run on a port that nobody declared would have left the backend proxying a port that never started. The check binds the same address that the dev server uses (`localhost`), and it tells a port that another process holds from a port that this user cannot bind. The check is a point in time: `pnpm dev:admin` never moves to another port silently (`strictPort`), while the Ionic CLI resolves its own port before it starts Vite, so a port that another process takes between the check and that bind still moves the dev server, with no failure and no report; the publication of the runtime channel (`.dev-runtime/frontend.json`) names the port that the dev server really took.
- The report of the port of the frontend named the default of Ionic as the origin of the port when the `--port` of the command line decided it alone, because the default holds the same number. The origin of the port is the option of the command line now, so the report names the source that really decided it.
- The template of the mode of the frontend named the default of the frontend the default of Vite, when the default is the port of Ionic. It names the origin of the default correctly now, and a test pins the template to the port that the model falls back to.
- The frontend defined a second writer of the publication of the backend, without a production consumer, so the protocol of the file could drift between two implementations of it. The frontend only reads that publication now: the server owns the writer.
- The tests of the SPA wrote the publication of the backend by hand, so the frontend kept a second implementation of the protocol of that file even after the second writer left the production code. The tests read the captures of the writer of the backend now (`back/tests/fixtures/runtime-channel/`), and a test of the backend pins the shape of those captures against that writer, so a capture cannot drift away from the publication it stands for.
- The template of the mode, the README of the frontend and `AGENTS.md` did not describe the same contract of the target of the proxy. They agree now: the target follows the resolved port of the API, an explicit `VITE_GLITCHVY_PROXY_TARGET` in the shell overrides it for one run, and the same variable declared in a file is ignored and reported.
- The guard that watches the single writer of the publication of the backend looked for the parts of the name of the file in every argument of a write, so a write of an unrelated file that carried those words, and a payload that mentioned the backend, counted as a writer of the publication. The guard reads the path of the write now, and a path only names the publication when it carries the constant of its name or the whole name of the file.
- The scan of the sources that watch that writer read the star of a regular expression as the start of a comment, so the code that followed it was erased and a real writer could escape the guard. The scan knows the regular expressions now, and a block of a comment that does not close is not read as a comment.
- The guard that watches the single writer of the publication of the backend read every source with two scans that disagreed about the interpolations of a template: one of them read them as code and the other one read the whole template as a string, so a write that lived inside an interpolation escaped the guard. The source is scanned once now: the scan returns the literals, the code and the parts that are not code, so the text of a template is not code and its interpolation is.
- The heuristic that opens a regular expression read the slash of a division that follows an increment as the start of a regular expression, and the scan lost the literal that the same line carried, so a real writer could escape the guard. The slash that follows an increment or a decrement divides.
- The scan of the literals of a source dropped the literals that live inside the interpolations of a template, so a path that named the publication from inside one of them was not read as the publication of the backend. The text that a template holds and the literals of its interpolations compose one name, because the template writes them together at run time.
- The guard that watches the single writer of the publication of the backend composed the name of the file out of the fragments of a template without knowing the value of its interpolations, so a write to another path could be read as the write of the publication of the backend: the fragments `back` and `end.json` that the value `suffix` separates composed the name `backend.json`. The fragments compose the name only when the value of the interpolation is known: an interpolation that carries code separates them, because the name that the template writes at run time is the name of another file.
- The guard that watches the single writer of the publication of the backend read a unary plus as the operator of a concatenation, so an interpolation that carries one (`back${+'end'}.json`) was taken as a known value and the fragments of the template composed the name `backend.json`, when the path that the template writes at run time is `backNaN.json`. The value of an interpolation is decided by its own source now, and not by the code that the caller happens to have blanked: only a concatenation of literals is a known value, and a unary plus is not one.
- The failure of the issue list, the failure of the issue detail and the failure of a status change shared one observable: a failure of the detail or of a status change was shown as the failure of the list, and the failure of the list was shown as the failure of the detail. The store keeps one error per operation now (`listError`, `detailError`, `statusError`), and each operation clears and writes only its own. Tracked in [issue #68](https://github.com/dowardev/glitchvy/issues/68).
- The filter of the issue list had two owners of the same value: the `v-model` of the component and the handler of its event both wrote the filters. The parent owns the value of the filters now, and the component reports its change once.
- The statuses of an issue were written down in three places: the filter of the list, the detail of an issue and the badge of the list, and every one of them had to be kept in sync by hand. The table of the statuses lives in `src/domain/issueStatus.ts` now, and the filter, the detail and the badges read their options and their colour from there.
- A failed request took the loaded issues off the screen: the issue list replaced its content with the error panel, and the retry reloaded the list from the first page, losing the position of the pagination. The failure is shown above the list now, the issues that are already loaded stay visible, and the empty state only appears when there is nothing to show and no failure.
- Two overlapping status changes of the same issue could leave the SPA showing a status that the server never applied: the answer of the older request was published over the newer one. The last change the admin asked for is the one that is shown now, a change of another issue does not cancel a change that is still in flight, and a change that fails does not discard the state the server had already confirmed.
- A status the server had already confirmed could be lost when a newer change of the same issue failed while the confirmed answer was still on its way: the SPA went back to the status before the change. A confirmed answer is now kept until a newer one is confirmed as well, and the failure of a newer change no longer takes it off the screen.
- The retry of a failed issue list returned to the first page instead of repeating the page that had failed. The retry asks again for the page that failed, so the position of the list is kept.
- A status the server had confirmed could be taken back by an answer that was already on its way: the detail was loaded before the change, the server answered it with the status from before, and it arrived after the confirmation, so the SPA showed a status the admin had already changed. The confirmed status is kept now, and a response the server produced after the confirmation is the one that replaces it.
- Two status changes of the same issue asked one after the other could reach the server in the wrong order, and the server applies the last one it receives: the issue could end with a status the admin did not ask for last. The changes of one issue are sent one after the other now, so the last change the admin asked for is the last one the server applies. The changes of different issues do not wait for each other.
- The queue of the status changes of an issue was never released: the SPA kept the chain of every issue the admin ever changed for the whole life of the session. The queue of an issue is released as soon as its change settles, and a change that is still on its way keeps the entry of its issue.
- The name of the store observable that reports the pending status changes did not match what it counts: the queue is keyed by issue, so two pending changes of one issue are one queued issue, and the counter reported the number of issues with a pending change. The observable is now called `queuedStatusIssues` and says so; the count it reports does not change.

- The issue detail showed the previous issue when the load of the next one failed: the store keeps the last issue it loaded, so a failed load left the old issue under the id of the new one. The view now only shows the issue of the route, and it drops the previous one before loading the next.
- Creating a project from the admin SPA died with *"Failed to execute 'insertBefore' on 'Node': The node before which the new node is to be inserted is not a child of this node"*, and the page was left broken. Opening a modal makes Ionic move the `<ion-modal>` out of the `<ion-content>` and into the `<ion-app>` overlay container, so the element Vue had to insert the new list before was no longer a child of the content: the project list now keeps a single stable `<ion-list>` with the state inside it, and the modals live outside the `<ion-content>`.
- The project detail view rendered an unresolved `<ion-text>` component (it was used but never imported), and the error list and the error detail asked for the `bug-outline` and `alert-circle-outline` icons by name, so those icons were not drawn.

- The SPA could not navigate or read route parameters. `useRouter()` and `useRoute()` resolve to `undefined` inside a view rendered by the Ionic router outlet, because vue-router 5 resolves its injections from the `RouterView` component and the outlet renders the view outside that scope. A successful login left the page on `/login` with *"Cannot read properties of undefined (reading 'push')"*, and the error detail view threw *"Cannot read properties of undefined (reading 'params')"*. Navigation now goes through `useIonRouter()` and the route parameters arrive as props.
- The Sanctum token is now persisted alongside the user and sent with every authenticated request. It was discarded at login, so every call after it went out unauthenticated.
- The project list is a plain array again. The endpoint returned a cursor paginator, so the list rendered empty and creating a project failed inside the modal.
- The API key listing was a stub that emptied the list without calling the API; it now loads the project's keys.
- The build is green. `vue-tsc` rejected nine errors — `inset="true"` and `maxlength="100"` passing strings to boolean and number props, and an untyped router guard.

## [0.1.0] - 2026-10-27

> First release of the admin SPA, part of the first release of the monorepo, tracked in
> [LBDS-301](https://linear.app/dowardev/issue/LBDS-301/build-glitchvy-error-reporter-3-packages-sdk-laravel-sdk-admin-spa).

### Added

- **`glitchvy-admin`** (Vue 3 + Ionic 9 SPA) — `front/`
  - Login (Sanctum), Projects, Project detail (with API keys), Error list, Error detail
  - Error status workflow: `open` → `in_progress` → `resolved`, plus `ignored`
  - Screenshot viewer; Pinia stores; typed API client; Ionic CLI project (`ionic s`)

### Changed

- The admin SPA sticks to stock Ionic: no `<style>` blocks, only Ionic utility classes and components. The project configuration files match the `ionic start` / `composer create-project` output.

### Fixed

- The admin SPA could not navigate at all. A successful login left the page on `/login` with *"Cannot read properties of undefined (reading 'push')"*, and the error detail view threw *"Cannot read properties of undefined (reading 'params')"*. `useRouter()` and `useRoute()` resolve to `undefined` inside a view rendered by the Ionic router outlet, because vue-router 5 resolves its injections from the `RouterView` component. Navigation now goes through `useIonRouter()`, and the route parameters arrive as props.

- The Sanctum token is persisted and sent with every authenticated request. It was discarded at login, so every call after it went out unauthenticated.

- The project list renders and creating a project works. The endpoint returned a cursor paginator where the SPA expected a plain array.

- The admin SPA can list the API keys it created; the listing was a stub that never called the API.

- The admin build is green — `vue-tsc` rejected nine type errors that would have failed the CI build job.

## [0.0.0]

> Not released.
