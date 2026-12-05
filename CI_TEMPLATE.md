# Plantilla CI/CD — GitHub Actions estandarizado (glitchvy)

Plantilla canónica para los pipelines GitHub Actions de los proyectos de `dowardev`.
Este documento es la **fuente de verdad** del patrón: cada `.github/workflows/*.yml` del
repositorio lo implementa con las adaptaciones de su stack.

---

## Reglas universales

| Decisión | Valor | Justificación |
|----------|-------|---------------|
| Disparo | Tag semver con prereleases + `pull_request` + `workflow_dispatch` | `^v\d+\.\d+\.\d+(-(alpha\|beta\|rc\|dryrun)\.\d+)?$` — coherencia entre proyectos; PRs validan lint/test/build; `workflow_dispatch` habilita rollback manual con input `rollback_target` (backend, frontend, both) y `tag` opcional |
| `SSH_KNOWN_HOSTS` | Repository secret | Sustituye a `ssh-keyscan` (MITM); se valida estricta en preflight |
| `SSH_PRIVATE_KEY` | Repository secret | Nunca en el repo, nunca en logs |
| `APP_KEY` (Laravel) | Generada en CI (`php artisan key:generate --force`) | Elimina el hardcode del yml y el secret; no es un valor de configuración externa |
| Imágenes | Fijadas a versión menor en setup actions | `node:24`/`node:26`, `php:8.4`, `composer:2` — nunca `latest`/`lts` |
| pnpm | `pnpm/action-setup` + `--frozen-lockfile` | Determinismo; respeta `packageManager` |
| Cache | `actions/cache` con `pnpm`/`composer` paths y keys basadas en lockfiles | No cachear `node_modules/`/`vendor/` directo |
| `needs:` explícito + artifacts | Dependencias explícitas entre jobs | Pipeline DAG, no lineal; artifacts cruzan jobs dentro del mismo workflow |
| `artifacts retention-days: 1` | Limpieza automática (7 días para Playwright report) | Ahorro de storage |
| Deploy | `tar + scp` (nunca `git pull` en el server) | El server no necesita git/node; idempotente |
| Deploy Laravel | `composer install --no-dev --optimize-autoloader` + `migrate --force` + `config:cache` + `route:cache` | Estado de arte producción |
| `--exclude` en el tar | `.env*`, `.git`, `node_modules`, `vendor`, `storage/*`, `bootstrap/cache/*.php`, `public/build/` | No sobreescribir secretos/estado del server |
| Rollback | Job `workflow_dispatch` con input `rollback_target` (backend, frontend, both) y `tag` opcional que redepliega el tag anterior | Recuperación rápida sin tácticas del server |
| Permissions | `permissions: contents: read` en workflow + `id-token: write` para npm provenance | Menor privilegio; OIDC para trusted publishing |

---

## Plantilla base

```yaml
# ============================================================
# GitHub Actions workflow canónico
# ============================================================

name: Release   # o "CI" según el repo

on:
  pull_request:
  push:
    tags:
      - 'v*.*.*'
  workflow_dispatch:
    inputs:
      rollback_target:
        description: 'Rollback target: backend, frontend or both'
        required: false
        default: 'both'
        type: choice
        options:
          - backend
          - frontend
          - both
      tag:
        description: 'Tag to roll back to (empty = previous tag computed automatically)'
        required: false
        type: string

permissions:
  contents: read

concurrency:
  group: ${{ github.workflow }}-${{ github.ref }}
  cancel-in-progress: true

# Variables de entorno globales (ejemplo monorepo)
env:
  COMPOSER_HOME: ${{ github.workspace }}/backend/.composer
  NODE_VERSION: '24'
  PNPM_VERSION: '11.3.0'

jobs:
  # ============================================================
  # Gate de tag semver: GitHub Actions no tiene regex en if,
  # se evalúa en bash.
  #
  # Dos salidas:
  #   release: 'true' para cualquier tag semver válida
  #            (vX.Y.Z con prerelease opcional). Es el filtro de
  #            los jobs de validación y del deploy.
  #   stable:  'true' solo para un tag sin prerelease (vX.Y.Z).
  #            Es el filtro de la publicación en npm: un tag
  #            `-dryrun.N` o `-rc.N` ejercita el pipeline pero no
  #            debe tocar el registry.
  # ============================================================
  release_gate:
    name: release_gate
    runs-on: ubuntu-latest
    outputs:
      release: ${{ steps.check.outputs.release }}
      stable: ${{ steps.check.outputs.stable }}
    steps:
      - id: check
        env:
          TAG: ${{ github.ref_name }}
        run: |
          if [[ "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+(-(alpha|beta|rc|dryrun)\.[0-9]+)?$ ]]; then
            echo "release=true" >> "$GITHUB_OUTPUT"
            if [[ "$TAG" =~ ^v[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
              echo "stable=true" >> "$GITHUB_OUTPUT"
            else
              echo "stable=false" >> "$GITHUB_OUTPUT"
            fi
          else
            echo "release=false" >> "$GITHUB_OUTPUT"
            echo "stable=false" >> "$GITHUB_OUTPUT"
          fi

  # ============================================================
  # Lint stage — corre en PR y en tags de release
  # ============================================================
  lint:
    name: lint
    runs-on: ubuntu-latest
    if: github.event_name == 'pull_request' || needs.release_gate.outputs.release == 'true'
    needs: [release_gate]
    steps:
      - uses: actions/checkout@v4
      - uses: pnpm/action-setup@v4
        with:
          version: ${{ env.PNPM_VERSION }}
      - uses: actions/setup-node@v4
        with:
          node-version: ${{ env.NODE_VERSION }}
          cache: pnpm
      - name: Install dependencies
        run: pnpm install --frozen-lockfile
      - name: Run lint
        run: pnpm exec biome check packages/ docs/ biome.json

  # ============================================================
  # Test stage — corre en PR y en tags de release
  # ============================================================
  test:
    name: test
    runs-on: ubuntu-latest
    if: github.event_name == 'pull_request' || needs.release_gate.outputs.release == 'true'
    needs: [release_gate, lint]
    steps:
      - uses: actions/checkout@v4
      - uses: pnpm/action-setup@v4
        with:
          version: ${{ env.PNPM_VERSION }}
      - uses: actions/setup-node@v4
        with:
          node-version: ${{ env.NODE_VERSION }}
          cache: pnpm
      - name: Install dependencies
        run: pnpm install --frozen-lockfile
      - name: Run tests
        run: pnpm test

  # ============================================================
  # Build stage — produce artifacts para deploy/publish
  # ============================================================
  build:
    name: build
    runs-on: ubuntu-latest
    if: github.event_name == 'pull_request' || needs.release_gate.outputs.release == 'true'
    needs: [release_gate, lint]
    steps:
      - uses: actions/checkout@v4
      - uses: pnpm/action-setup@v4
        with:
          version: ${{ env.PNPM_VERSION }}
      - uses: actions/setup-node@v4
        with:
          node-version: ${{ env.NODE_VERSION }}
          cache: pnpm
      - name: Install dependencies
        run: pnpm install --frozen-lockfile
      - name: Build packages and docs
        run: pnpm build
      - name: Upload build artifacts
        uses: actions/upload-artifact@v4
        with:
          name: build
          path: |
            packages/vue/dist/
            docs/.vitepress/dist/
          retention-days: 1

  # ============================================================
  # Preflight SSH: verifica que la llave de CI esté autorizada
  # en el servidor ANTES de construir. Corre en paralelo con
  # los builds (needs: [release_gate]), así una llave caída
  # se detecta en segundos y el error dice exactamente qué hacer.
  # ============================================================
  ssh_preflight:
    name: ssh_preflight
    runs-on: ubuntu-latest
    timeout-minutes: 5
    needs: [release_gate]
    if: always() && (needs.release_gate.outputs.release == 'true' || github.event_name == 'workflow_dispatch')
    steps:
      - uses: actions/checkout@v4
      - name: Check deploy key against the server
        env:
          DEPLOY_KEY: ${{ secrets.SSH_PRIVATE_KEY }}
          DEPLOY_KNOWN_HOSTS: ${{ secrets.SSH_KNOWN_HOSTS }}
          SSH_HOST: ${{ vars.SSH_HOST }}
          SSH_PORT: ${{ vars.SSH_PORT }}
          SSH_USER: ${{ vars.SSH_USER }}
        run: bash .github/scripts/ssh-preflight.sh

  # ============================================================
  # Test del script de preflight: corre el stub que reproduce
  # cada falla posible (rejected key, stale host key, timeout,
  # etc.) y aserta mensaje, reintentos y exit code.
  # ============================================================
  workflow_scripts:
    name: workflow_scripts
    runs-on: ubuntu-latest
    timeout-minutes: 5
    steps:
      - uses: actions/checkout@v4
      - name: Test the deploy preflight script
        run: bash .github/scripts/ssh-preflight.test.sh

  # ============================================================
  # Deploy stage — solo tags de release válidas
  # ============================================================
  deploy_docs:
    name: deploy_docs
    runs-on: ubuntu-latest
    needs: [release_gate, build]
    if: needs.release_gate.outputs.release == 'true'
    environment: production
    steps:
      - uses: actions/checkout@v4
      - uses: actions/download-artifact@v4
        with:
          name: build
      - name: Set up SSH
        env:
          SSH_PRIVATE_KEY: ${{ secrets.SSH_PRIVATE_KEY }}
          SSH_KNOWN_HOSTS: ${{ secrets.SSH_KNOWN_HOSTS }}
        run: |
          mkdir -p ~/.ssh && chmod 700 ~/.ssh
          printf '%s\n' "$SSH_PRIVATE_KEY" > ~/.ssh/id_rsa
          chmod 600 ~/.ssh/id_rsa
          eval $(ssh-agent -s) && ssh-add ~/.ssh/id_rsa
          printf '%s\n' "$SSH_KNOWN_HOSTS" >> ~/.ssh/known_hosts
          printf 'Host *\n  HostKeyAlgorithms +ssh-rsa\n  PubkeyAcceptedAlgorithms +ssh-rsa\n' > ~/.ssh/config
      - name: Verify the deploy key is authorized on the server
        env:
          DEPLOY_KEY: ${{ secrets.SSH_PRIVATE_KEY }}
          DEPLOY_KNOWN_HOSTS: ${{ secrets.SSH_KNOWN_HOSTS }}
          SSH_HOST: ${{ vars.SSH_HOST }}
          SSH_PORT: ${{ vars.SSH_PORT }}
          SSH_USER: ${{ vars.SSH_USER }}
        run: bash .github/scripts/ssh-preflight.sh
      - name: Deploy docs
        env:
          SSH_HOST: ${{ vars.SSH_HOST }}
          SSH_PORT: ${{ vars.SSH_PORT }}
          SSH_USER: ${{ vars.SSH_USER }}
          DEPLOY_PATH_DOCS: ${{ vars.DEPLOY_PATH_DOCS }}
        run: |
          tar czvf dist.tar.gz -C docs/.vitepress/dist .
          scp -P "$SSH_PORT" dist.tar.gz "$SSH_USER@$SSH_HOST:$DEPLOY_PATH_DOCS"
          ssh -p "$SSH_PORT" "$SSH_USER@$SSH_HOST" "cd $DEPLOY_PATH_DOCS && tar xzvf dist.tar.gz && rm dist.tar.gz"

  # ============================================================
  # Rollback stage (manual -> workflow_dispatch)
  # ============================================================
  rollback:
    name: rollback
    runs-on: ubuntu-latest
    if: github.event_name == 'workflow_dispatch'
    environment: production
    steps:
      - uses: actions/checkout@v4
        with:
          fetch-depth: 0
          fetch-tags: true
      - uses: pnpm/action-setup@v4
        with:
          version: ${{ env.PNPM_VERSION }}
      - uses: actions/setup-node@v4
        with:
          node-version: ${{ env.NODE_VERSION }}
          cache: pnpm
      - name: Set up SSH
        env:
          SSH_PRIVATE_KEY: ${{ secrets.SSH_PRIVATE_KEY }}
          SSH_KNOWN_HOSTS: ${{ secrets.SSH_KNOWN_HOSTS }}
        run: |
          mkdir -p ~/.ssh && chmod 700 ~/.ssh
          printf '%s\n' "$SSH_PRIVATE_KEY" > ~/.ssh/id_rsa
          chmod 600 ~/.ssh/id_rsa
          eval $(ssh-agent -s) && ssh-add ~/.ssh/id_rsa
          printf '%s\n' "$SSH_KNOWN_HOSTS" >> ~/.ssh/known_hosts
          printf 'Host *\n  HostKeyAlgorithms +ssh-rsa\n  PubkeyAcceptedAlgorithms +ssh-rsa\n' > ~/.ssh/config
      - name: Resolve previous release tag
        id: prev
        env:
          REQUESTED_TAG: ${{ inputs.tag }}
        run: |
          if [ -n "$REQUESTED_TAG" ]; then
            echo "tag=$REQUESTED_TAG" >> "$GITHUB_OUTPUT"
            exit 0
          fi
          PREVIOUS_TAG=$(git tag --list "v*" --sort=-version:refname | sed -n '2p')
          if [ -z "$PREVIOUS_TAG" ]; then
            echo "No previous release tag to roll back to (only one v* tag exists). Nothing to do."
            echo "tag=" >> "$GITHUB_OUTPUT"
            exit 0
          fi
          echo "Rolling back to $PREVIOUS_TAG"
          echo "tag=$PREVIOUS_TAG" >> "$GITHUB_OUTPUT"
      - name: Build previous release
        if: steps.prev.outputs.tag != ''
        env:
          PREVIOUS_TAG: ${{ steps.prev.outputs.tag }}
        run: |
          git checkout "$PREVIOUS_TAG"
          pnpm install --frozen-lockfile
          pnpm --filter @dowardev/herdrate-vue build
          pnpm --filter herdrate-docs docs:build
      - name: Verify the deploy key is authorized on the server
        env:
          DEPLOY_KEY: ${{ secrets.SSH_PRIVATE_KEY }}
          DEPLOY_KNOWN_HOSTS: ${{ secrets.SSH_KNOWN_HOSTS }}
          SSH_HOST: ${{ vars.SSH_HOST }}
          SSH_PORT: ${{ vars.SSH_PORT }}
          SSH_USER: ${{ vars.SSH_USER }}
        run: bash .github/scripts/ssh-preflight.sh
      - name: Deploy previous release
        if: steps.prev.outputs.tag != ''
        env:
          PREVIOUS_TAG: ${{ steps.prev.outputs.tag }}
          SSH_HOST: ${{ vars.SSH_HOST }}
          SSH_PORT: ${{ vars.SSH_PORT }}
          SSH_USER: ${{ vars.SSH_USER }}
          DEPLOY_PATH_DOCS: ${{ vars.DEPLOY_PATH_DOCS }}
        run: |
          tar czvf dist.tar.gz -C docs/.vitepress/dist .
          scp -P "$SSH_PORT" dist.tar.gz "$SSH_USER@$SSH_HOST:$DEPLOY_PATH_DOCS"
          ssh -p "$SSH_PORT" "$SSH_USER@$SSH_HOST" "cd $DEPLOY_PATH_DOCS && tar xzvf dist.tar.gz && rm dist.tar.gz"

  # ============================================================
  # Publish stage — npm trusted publishing (OIDC) + fallback secret
  # ============================================================
  publish_npm:
    name: publish:npm
    runs-on: ubuntu-latest
    needs: [release_gate, build]
    if: startsWith(github.ref, 'refs/tags/') && needs.release_gate.outputs.stable == 'true'
    permissions:
      contents: read
      id-token: write
    steps:
      - uses: actions/checkout@v4
      - uses: pnpm/action-setup@v4
        with:
          version: ${{ env.PNPM_VERSION }}
      - uses: actions/setup-node@v4
        with:
          node-version: ${{ env.NODE_VERSION }}
          cache: pnpm
          registry-url: 'https://registry.npmjs.org'
      - name: Download the tested build
        uses: actions/download-artifact@v4
        with:
          name: build
      - name: Check the version against the npm registry
        id: version
        env:
          PACKAGE_DIR: packages/vue
        run: |
          set -euo pipefail
          name=$(node -p "require('./$PACKAGE_DIR/package.json').name")
          version=$(node -p "require('./$PACKAGE_DIR/package.json').version")
          echo "package=$name" >> "$GITHUB_OUTPUT"
          echo "version=$version" >> "$GITHUB_OUTPUT"
          published=$( { npm view "$name" versions --json 2>/dev/null || true; } | node -e '
            let raw = "";
            process.stdin.on("data", (chunk) => (raw += chunk));
            process.stdin.on("end", () => {
              try {
                const parsed = JSON.parse(raw);
                console.log(Array.isArray(parsed) ? parsed.join(" ") : String(parsed));
              } catch (error) {
                console.log("");
              }
            });
          ' )
          if [[ " $published " == *" $version "* ]]; then
            echo "publish=false" >> "$GITHUB_OUTPUT"
            echo "La version $version de $name ya esta publicada: se omite." >> "$GITHUB_STEP_SUMMARY"
          else
            echo "publish=true" >> "$GITHUB_OUTPUT"
          fi
      - name: Publish to npm
        if: steps.version.outputs.publish == 'true'
        working-directory: packages/vue
        env:
          NODE_AUTH_TOKEN: ${{ secrets.NPM_TOKEN }}
          PACKAGE_NAME: ${{ steps.version.outputs.package }}
          PACKAGE_VERSION: ${{ steps.version.outputs.version }}
        run: |
          if [[ -z "${NODE_AUTH_TOKEN:-}" ]]; then
            echo "::notice::No hay secret NPM_TOKEN: se intenta con trusted publishing (OIDC). Si no esta configurado en npmjs.com, la publicacion falla."
          fi
          if ! npm publish --provenance --access public; then
            echo "::error::No se pudo publicar $PACKAGE_NAME@$PACKAGE_VERSION: falta la credencial (secret NPM_TOKEN o trusted publishing de npm en npmjs.com)"
            echo "Publicacion fallida: falta la credencial para $PACKAGE_NAME@$PACKAGE_VERSION" >> "$GITHUB_STEP_SUMMARY"
            exit 1
          fi
```

---

## Variables y secretos obligatorios

Configurar en **GitHub → Settings → Secrets and variables → Actions**.

### Secrets (Settings → Secrets and variables → Actions → Secrets)

| Secreto | Proyectos | Descripción |
|---------|-----------|-------------|
| `SSH_PRIVATE_KEY` | todos | Clave privada SSH del deploy (sin passphrase, formato OpenSSH) |
| `SSH_KNOWN_HOSTS` | todos | Entrada `known_hosts` del host: `ssh-keyscan -p <puerto> <host>` (una línea) |
| `NPM_TOKEN` | paquetes publicables (herdrateUi) | Token de npm para `npm publish` (fallback si OIDC no está configurado) |

### Variables (Settings → Secrets and variables → Actions → Variables)

| Variable | Proyectos | Descripción |
|----------|-----------|-------------|
| `SSH_HOST` | todos | IP/dominio del servidor de deploy |
| `SSH_PORT` | todos | Puerto SSH (número 1–65535) |
| `SSH_USER` | todos | Usuario SSH en el servidor |
| `DEPLOY_PATH_DOCS` | herdrateUi | Ruta absoluta del deploy de docs en el server |
| `DEPLOY_PATH_BACKEND` | oneSpend, portafolio | Ruta absoluta del deploy backend en el server |
| `DEPLOY_PATH_FRONTEND` | oneSpend, portafolio | Ruta absoluta del deploy frontend en el server |
| `VITE_API_URL` | frontends | URL del backend para el build (Vite la inlina) |
| `VITE_SSO_URL` | oneSpend, portafolio | URL API del SSO (Vite la inlina) |
| `VITE_SSO_FRONTEND_URL` | oneSpend, portafolio | URL UI del SSO (Vite la inlina) |
| `VITE_SSO_CLIENT_ID` | oneSpend, portafolio | Client ID del SSO (Vite lo inlina) |

> **`SSH_KNOWN_HOSTS`**: obtener la entrada una vez con `ssh-keyscan -p <puerto> <host>` localmente y guardar la línea completa en el secret. Nunca llamar a `ssh-keyscan` dentro del pipeline (riesgo MITM). El script de preflight valida que la entrada exista y coincida con `[$SSH_HOST]:$SSH_PORT` o `$SSH_HOST`.

---

## Deploy key preflight (`.github/scripts/ssh-preflight.sh`)

Antes de cualquier build, el job `ssh_preflight` ejecuta este script. Clasifica la causa del fallo **case-insensitivamente** y dice exactamente qué arreglar:

| Causa detectada | Mensaje de error | Qué hacer |
|-----------------|------------------|-----------|
| Secreto vacío | `the deploy key secret is empty` | Definir `SSH_PRIVATE_KEY` |
| Clave inválida | `does not hold a valid private key` | Reemplazar el secret con la clave real |
| Clave rechazada | `the deploy key is not authorized on …` | Añadir la **clave pública** en el panel del hosting (SSH Keys) |
| Host key obsoleta | `does not match the known_hosts entry` | Actualizar `SSH_KNOWN_HOSTS` con la clave actual del host |
| Servidor inalcanzable | `did not answer after 3 attempts` | Reintentar el release; el script ya reintenta 3 veces con backoff exponencial |

**Comportamiento de reintentos**:
- Solo reintenta en **timeout/conexión fallida** (servidor inalcanzable).
- **No reintenta** en clave rechazada ni host key obsoleta (son errores de configuración, no de red).
- 3 intentos por defecto (`SSH_PREFLIGHT_ATTEMPTS`), espera inicial 10s (`SSH_PREFLIGHT_RETRY_WAIT`), backoff ×2 cada intento.
- Valida que `SSH_PORT` sea número 1–65535 **antes** de conectar.
- Exige entrada `known_hosts` para `[$SSH_HOST]:$SSH_PORT` o `$SSH_HOST`; falla si no existe (evita trust-on-first-use).
- Configura `HostKeyAlgorithms +ssh-rsa` y `PubkeyAcceptedAlgorithms +ssh-rsa` para compatibilidad RSA legacy.

**Test suite (23 casos)**: `.github/scripts/ssh-preflight.test.sh` reemplaza `ssh` con un stub que reproduce cada fallo y aserta mensaje, cuenta de reintentos y exit code. El job `workflow_scripts` lo corre en **cada** workflow run (PR, tag, dispatch).

---

## Adaptaciones por stack

### Monorepo pnpm (ionic-extra-components, herdrateUi)

- Jobs: `release_gate → lint/test/build → ssh_preflight+workflow_scripts →
  deploy_docs/rollback/publish_npm`
- `ssh_preflight` y `workflow_scripts` corren en paralelo con `build`.
- Artifacts: `packages/vue/dist/` + el build de docs (retention 1 día).
- Deploy: solo docs (`tar + scp`).
- Publish: npm provenance (OIDC) + fallback `NPM_TOKEN`.

### Monorepo Laravel + front (glitchvy, sso, lifeline)

- El backend Laravel vive en `back/` y el frontend en `front/`.
- Jobs `backend_*` y `frontend_*` con `needs` explicito entre los jobs
  dependientes.
- `backend_test`: sqlite en memoria (`:memory:`) + `APP_KEY` generada en CI.
- Deploy backend: `tar + scp` de `back/` excluyendo `.env*`, `vendor`,
  `node_modules`, `storage/*` y `bootstrap/cache/*.php`; en server
  `composer install --no-dev --optimize-autoloader` + `migrate --force` +
  `config:cache` + `route:cache`.
- Deploy frontend: `tar + scp` de `front/dist/`; variables `VITE_*` inyectadas
  via `env:` en el job de build.
- Rollback: `workflow_dispatch` con input `tag` opcional.

---


### Jobs reales de este repositorio

Workflow `ci.yml`:

```
  release_gate | lint_sdk | lint_server | test_sdk | test_admin | test_server
```

Workflow `release.yml`:

```
  release_gate | build_packages | publish_npm | publish_composer
```

---

## Convenciones de estilo en los workflows GitHub Actions

- Nombres de jobs en `snake_case` (`release_gate`, `ssh_preflight`, `workflow_scripts`, `backend_deploy`, `frontend_e2e`, `backend_assets_build`).
- `needs:` explícito entre jobs dependientes; nunca depender de orden implícito.
- `if:` conditions para gating:
  - `github.event_name == 'pull_request' || needs.release_gate.outputs.release == 'true'` para lint/test/build en PR y tags (stack pnpm).
  - `github.event_name == 'pull_request' || (startsWith(github.ref, 'refs/tags/v') && needs.release_gate.outputs.release == 'true')` para lint/test en PR y tags (stacks Laravel).
  - `needs.release_gate.outputs.release == 'true'` para build/deploy solo en tags de release.
  - `startsWith(github.ref, 'refs/tags/') && needs.release_gate.outputs.stable == 'true'` para `publish_npm`: solo un tag `vX.Y.Z` publica. Un tag `-dryrun.N` o `-rc.N` ejercita el pipeline pero no toca el registry.
  - `github.event_name == 'workflow_dispatch'` para rollback.
  - `always() && (needs.release_gate.outputs.release == 'true' || github.event_name == 'workflow_dispatch')` para `ssh_preflight`.
- Comentarios `#` solo para justificar decisiones no obvias (ej.: por qué `build` antes que `test`, por qué setup SSH manual en vez de `webfactory/ssh-agent`, por qué clonado de repo hermano `sso`).
- `permissions:` a nivel workflow (`contents: read`) y a nivel job (`id-token: write` para npm provenance).
- `concurrency:` con `cancel-in-progress: true` en todos.
- `timeout-minutes:` en jobs de preflight/test scripts (5 min).
- `environment: production` en jobs de deploy/rollback (protección de entorno en GitHub).
- Artifacts con `retention-days: 1` (build) o `7` (playwright report).
- `actions/checkout@v4` con `fetch-depth: 0` + `fetch-tags: true` solo en rollback (necesita historial de tags); checkout parcial (`git checkout "$TAG" -- path/`) en rollback de portafolio.
- Setup SSH manual (id_rsa + known_hosts + config RSA legacy) porque `webfactory/ssh-agent` no acepta `known_hosts` como input.
- Variables `VITE_*` inyectadas vía `env:` en el job de build frontend (Vite las inlina en el bundle).
- Dry-run tags: `v0.0.0-dryrun.N` validan CI/CD end-to-end sin publicar release.
- Clonado de repo hermano público (`sso`) por HTTPS sin token en CI (GitHub Token no cruza repos, pero al ser público no hace falta PAT).