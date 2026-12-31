#!/usr/bin/env bash
# SPDX-FileCopyrightText: 2026 DowarDev
# SPDX-License-Identifier: AGPL-3.0-only
#
# Build the admin SPA with only the env file of the mode.
#
# The env file of the mode is the only input of the build (GitHub issue
# #63): front/.env.production. The generic file (front/.env) and the local
# variants (front/.env.local, front/.env.production.local) never decide
# anything, so they do not have to be moved aside anymore: the resolver of
# the SPA reads the file of the mode and the shell, and nothing else. The
# declarations that the files that never decide hold are reported, ignored.
#
# The shell wins over the files (the model of the project), so the
# variables that the shell exports are cleared for the build: the bundle
# that the deploy publishes has to come from the file of the mode, or the
# same commit produces two different artifacts depending on the machine
# that builds it.
#
# Usage: scripts/deploy/build-frontend.sh <repo-root> <front-dir>
set -uo pipefail

REPO_ROOT="${1:-}"
FRONT_DIR="${2:-}"

if [ -z "$REPO_ROOT" ] || [ -z "$FRONT_DIR" ]; then
    echo "usage: build-frontend.sh <repo-root> <front-dir>" >&2
    exit 2
fi

if [ ! -d "$FRONT_DIR" ]; then
    echo "the frontend directory does not exist: $FRONT_DIR" >&2
    exit 2
fi

# The production inputs are the tracked template: a build without them
# bakes the defaults of the development machine into the bundle. A
# local file of the operator wins over the template.
CREATED_ENV=false
if [ ! -f "$FRONT_DIR/.env.production" ] && [ -f "$FRONT_DIR/.env.production.example" ]; then
    if ! cp "$FRONT_DIR/.env.production.example" "$FRONT_DIR/.env.production"; then
        echo "could not prepare the production env file" >&2
        exit 1
    fi
    CREATED_ENV=true
fi

# The file that the script created is removed on the way out, no matter
# how the build ends.
restore_env_files() {
    if [ "$CREATED_ENV" = "true" ] && [ -f "$FRONT_DIR/.env.production" ]; then
        rm -f "$FRONT_DIR/.env.production"
    fi
    return 0
}

trap 'restore_env_files' EXIT INT TERM

cd "$REPO_ROOT" || exit 1

# The variables of the client that the shell exports are cleared: the
# shell wins over the files everywhere else, and the bundle of the deploy
# is the one place where it must not.
clear_client_env() {
    local name
    for name in $(compgen -v | grep -E '^VITE_'); do
        unset "$name"
    done
}
clear_client_env

pnpm --filter glitchvy-admin build
status=$?

restore_env_files || status=1
trap - EXIT INT TERM
exit $status
