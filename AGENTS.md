# AGENTS.md

The working agreement of the `glitchvy` monorepo. Read it before changing
anything: most of the surprises of this repo come from the ports and the env
files, not from the code.

## The shape of the repo

| Directory | What it is | Stack |
|---|---|---|
| `packages/sdk` | The SDK the consumer app installs (`@dowardev/glitchvy`) | TypeScript, no framework |
| `back` | The SaaS server (`dowardev/glitchvy-server`) | PHP 8.2+, Laravel 13 |
| `front` | The admin SPA (`glitchvy-admin`) | Vue 3, Ionic 9, Vite 8 |
| `examples/` | Reference consumer apps | HTML, Vue |

The root `package.json` is a pnpm workspace: `pnpm lint`, `pnpm test` and
`pnpm build` run the checks of the three packages.

## The ports of the development

**One env file per mode decides, the shell overrides it for one run.** The
model is implemented once and every part of the tooling resolves the port
through it, so the proxy can never point at a different port than the one
the server uses.

The chains, from the strongest source to the weakest:

| Side | Chain |
|---|---|
| Frontend | `FRONT_PORT` (shell) → `FRONT_PORT` of `front/.env.<mode>` → `8100` |
| Backend | `BACK_PORT` (shell) → `SERVER_PORT` (exported) → `SERVER_PORT` of `back/.env.<mode>` → `SERVER_PORT` of `back/.env` → `8000` |

The rules that come with them:

- The file of the mode decides, and **each side names its mode in its own
  way**: the SPA takes the mode of Vite (`--mode=production`, or the mode of
  the command), and the API takes the mode of artisan (`--env=production`), of
  the environment (`APP_ENV=production`) or of the generic file of the backend
  (`back/.env` declares `APP_ENV`). `APP_ENV` never names the mode of the
  SPA, and `--mode` never names the mode of the API.
- The mode of the API is the one that decides the file of the API, and the
  API publishes it: the SPA resolves the port of the API with the mode the
  API really runs in, never with its own.
- The shell wins over every file, for one run. An empty value counts as
  absent.
- The generic file (`.env`) and the local variants (`.env.local`,
  `.env.<mode>.local`) **never** decide a port. A declaration they hold is
  reported as ignored, never applied silently. The generic file of the
  backend is the exception: the chain of the issue names it as the fallback
  of the last resort.
- An invalid value (not a number between 1 and 65535) decides nothing: the
  next source of the chain decides and the invalid declaration is reported.
- The proxy of the dev server targets the resolved backend port, and it
  recomputes that target on every request: the API can publish its port
  while the SPA is already running. An explicit `VITE_GLITCHVY_PROXY_TARGET`
  in the **shell** overrides that target for one run; the same variable
  declared in a file is ignored and reported, because the model owns the
  target.
- The dev server uses `strictPort: true`: a busy port is a failure with a
  clear message, never a silent jump to another port.
- The allowlists of the API (CORS and Sanctum) name the origin the SPA
  really serves: a loopback `FRONTEND_URL` keeps its scheme and its host
  and takes the resolved frontend port, and the port that the dev server
  published joins the allowlist of CORS.

### Where the model lives

| Piece | File |
|---|---|
| The resolver of the frontend | `front/config/devPorts.ts` |
| The env files of the mode | `front/config/envMode.ts` |
| The resolver of the backend | `back/bootstrap/env-port.php` (with `back/bootstrap/env-mode.php`) |
| The lookup of the shell | `back/bootstrap/env-shell.php` |
| The channel of the runtime | `front/config/devRuntime.ts`, `back/bootstrap/env-runtime.php` |
| The allowlist that follows the dev server | `back/app/Http/Middleware/RefreshDevRuntimeOrigins.php` |
| The dev server (port, `strictPort`, proxy) | `front/vite.config.ts` |
| The ports as the shell reads them | `front/scripts/dev-ports.ts` (JSON on stdout) |
| The stop script | `scripts/dev-stop.sh` |
| The captures of the runtime channel | `back/tests/fixtures/runtime-channel/` (read by the SPA through `front/tests/runtimeCaptures.ts`) |

`back/bootstrap/app.php` publishes the resolved values (`SERVER_PORT` and
`FRONTEND_URL`) **before** Laravel loads the env files, so the framework
reads the port the model resolved.

### The channel of the runtime

A port that only the command line of a server names (`artisan serve
--port=9000`) is not visible through the env files: it lives in the command
of that server. The other side learns it through the channel of the runtime,
where the two servers publish the port they really took in `.dev-runtime/`
(ignored by git; `GLITCHVY_RUNTIME_DIR` moves that directory for a test or
a parallel clone):

| File | Written by | Read by |
|---|---|---|
| `.dev-runtime/backend.json` | the API (`back/bootstrap/env-runtime.php`) | the SPA (`front/config/devPorts.ts`) |
| `.dev-runtime/frontend.json` | the SPA (`front/config/devRuntime.ts`) | the API (`back/bootstrap/env-runtime.php`) |

A publication carries the port and the PID of the process, and the frontend
publication also carries the host it binds: a reader rejects a publication
whose process is dead, so a port that a finished server left behind never
decides anything. Each side owns its own writer: the frontend publishes from
TypeScript and the backend publishes from PHP, so the protocol of the file
has one implementation per side.

The tests of the SPA never write the publication of the API: they read the
captures of the writer of the API (`back/tests/fixtures/runtime-channel/`),
and a test of the API pins the shape of those captures against that writer,
so the protocol of the file keeps a single implementation.

The contract of the captures is explicit: they live in the package of the
writer, and the variable `GLITCHVY_RUNTIME_CAPTURES` names another
directory when the package of the SPA is tested alone. A capture that is
not there fails with a message that names the contract, instead of a
missing file that says nothing about it.

### The commands

```bash
pnpm dev:admin    # the SPA of the admin (Vite)
pnpm dev:back     # the API (artisan serve)
pnpm dev:stop     # stops the dev servers of THIS repository
pnpm dev:sdk      # the SDK
```

The stop script stops the servers **by process**, never by port: it only
stops the processes whose working directory is inside this repository AND
whose command line runs the entrypoint of a development server with the
interpreter of that side (`php artisan serve` or `node` with the vite
entrypoint), so a foreign process, or a process that only mentions those
names, is never touched. The interpreter also decides which entrypoint is
admissible: php can only run the backend entrypoint and node (also named
`nodejs` in the distributions that ship that name) can only run the frontend
one, so a cross pair is not a server of this repository. It exits with an
error when it could not signal a server, so an automated run can retry.

### Moving a port for one run

```bash
BACK_PORT=9000 pnpm dev:back          # the API on 9000
FRONT_PORT=5174 pnpm dev:admin        # the SPA on 5174
BACK_PORT=9000 FRONT_PORT=5174 pnpm dev:admin   # the proxy follows 9000
```

A `--port` of the command line (`artisan serve --port=9000`, `pnpm dev
--port=5174`) lives in the command of that server: the other side of the
monorepo learns it through the publication of the runtime channel. The dev
server reports it and names the variable to export instead, for the runs
that cannot rely on the publication.

## The verification chain

Before claiming that a change works, run these, in this order:

```bash
pnpm --filter glitchvy-admin test:unit   # the SPA
pnpm --filter glitchvy-admin build        # vue-tsc + the build of the SPA
cd back && php vendor/bin/phpunit         # the server
```

A change of the ports also needs a runtime check: the dev server listens on
the resolved port, the proxy answers through it, and a busy port fails with
a clear message.

## The rules that are not obvious

- **Never read, print or commit a real `.env`.** The templates are
  `.env.example` and `.env.<mode>.example`; the real files are local and
  hold secrets. A change to a template is a change to the repository; a
  change to a real env file is a change to the machine of the developer.
- The `VITE_` prefix reaches the application: a variable of the SPA keeps
  it.
- The migration of the rest of the variables to the file of the mode, and
  the end of the reading of the generic file, is
  [issue #63](https://github.com/dowardev/glitchvy/issues/63). It is NOT
  done here: this change only moves the ports.
- The commits follow the Conventional Commits, and the title of a pull
  request is the message of the commit after the squash.
