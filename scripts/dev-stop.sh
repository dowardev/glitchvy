#!/usr/bin/env bash
#
# Stop the development servers of THIS repository.
#
# The model of the development ports (GitHub issue #62): the env file of the
# mode decides the port and the shell overrides it for one run, so the port
# a server listens on can differ from one run to the next. This script
# therefore stops the servers by PROCESS, never by port: it only stops the
# processes whose working directory is inside this repository, so a foreign
# process that happens to sit on one of the ports is never touched.
#
# The ports it reports are resolved through the same resolvers the servers
# use (front/config/devPorts.ts through front/scripts/dev-ports.ts, and
# back/bootstrap/env-port.php), so the script names the ports of the run it
# is stopping.
#
# Usage:
#   bash scripts/dev-stop.sh            # stop the dev servers of this repo
#   bash scripts/dev-stop.sh --dry-run  # only report what it would stop
#
set -u

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT_DIR="$(cd "$SCRIPT_DIR/.." && pwd)"
FRONT_DIR="$ROOT_DIR/front"
BACK_DIR="$ROOT_DIR/back"

DRY_RUN=false

if [ "${1:-}" = "--dry-run" ]; then
    DRY_RUN=true
fi

log() {
    printf '%s\n' "$*"
}

# The port of the frontend, resolved by the resolver of the frontend.
#
# The publication of the dev server wins: the port it really took is the
# one the run uses, even when the command line of the dev server named a
# port that the files do not.
frontend_port() {
    if ! command -v node > /dev/null 2>&1; then
        return 1
    fi

    local published
    published="$(node "$FRONT_DIR/scripts/dev-ports.ts" 2> /dev/null \
        | grep -E '"frontPublishedPort"' \
        | grep -oE '[0-9]+' \
        | head -1)"

    if [ -n "$published" ]; then
        printf '%s\n' "$published"
        return 0
    fi

    node "$FRONT_DIR/scripts/dev-ports.ts" 2> /dev/null \
        | grep -E '"frontPort"' \
        | grep -oE '[0-9]+' \
        | head -1
}

# The port of the backend, resolved by the resolver of the backend.
#
# The publication of the running backend wins: it names the port that the
# server really took, even when the command line named one that the files
# do not.
backend_port() {
    if ! command -v php > /dev/null 2>&1; then
        return 1
    fi

    php -r '
        require $argv[1] . "/back/bootstrap/env-mode.php";
        require $argv[1] . "/back/bootstrap/env-port.php";
        require $argv[1] . "/back/bootstrap/env-runtime.php";
        $published = glitchvy_runtime_backend_publication();
        if ($published !== null) {
            echo $published["port"];
            return;
        }
        $back = glitchvy_backend_port();
        echo $back["port"];
    ' "$ROOT_DIR" 2> /dev/null
}

# The pids of the processes of this repository that match the pattern.
#
# A process belongs to this repository when its working directory is inside
# it: a foreign process that runs in another directory never matches, even
# when its command line looks the same.
repo_pids() {
    local pattern="$1"
    local pid cwd command_line exe

    for pid in $(pgrep -f -- "$pattern" 2> /dev/null); do
        [ "$pid" = "$$" ] && continue
        [ "$pid" = "$PPID" ] && continue

        command_line="$(tr '\0' ' ' < "/proc/$pid/cmdline" 2> /dev/null || echo '')"

        # Never stop the script itself, nor the shell that runs it.
        case "$command_line" in
            *dev-stop.sh*) continue ;;
        esac

        # A shell that merely mentions the pattern in its command line is not
        # the server: `bash -c 'php artisan serve'` is a wrapper around one,
        # and the server itself is already matched by its own executable.
        exe="$(readlink -f "/proc/$pid/exe" 2> /dev/null || echo '')"
        case "$(basename "$exe")" in
            bash|sh|dash|zsh|ksh|fish) continue ;;
        esac

        cwd="$(readlink -f "/proc/$pid/cwd" 2> /dev/null || echo '')"

        case "$cwd" in
            "$ROOT_DIR" | "$ROOT_DIR"/*) printf '%s\n' "$pid" ;;
        esac
    done
}

# The command line of a pid, for the report.
pid_command() {
    tr '\0' ' ' < "/proc/$1/cmdline" 2> /dev/null | sed -E 's/[[:space:]]+$//'
}

stop_pids() {
    local pid="$1"
    local command_line
    command_line="$(pid_command "$pid")"

    if [ "$DRY_RUN" = true ]; then
        log "  would stop pid $pid: $command_line"
        return 0
    fi

    # A polite signal first: the dev servers shut down their watchers on
    # SIGTERM. The hard signal is the fallback for a process that ignores it.
    if kill -TERM "$pid" 2> /dev/null; then
        local waited=0

        while kill -0 "$pid" 2> /dev/null && [ "$waited" -lt 50 ]; do
            sleep 0.1
            waited=$((waited + 1))
        done

        if kill -0 "$pid" 2> /dev/null; then
            kill -KILL "$pid" 2> /dev/null
            log "  stopped pid $pid (SIGKILL): $command_line"
            return 0
        fi

        log "  stopped pid $pid: $command_line"
        return 0
    fi

    log "  could not signal pid $pid: $command_line"
    return 1
}

log "Stopping the development servers of $(basename "$ROOT_DIR")"

resolved_front_port="$(frontend_port || true)"
resolved_back_port="$(backend_port || true)"

if [ -n "$resolved_front_port" ] || [ -n "$resolved_back_port" ]; then
    log "  the frontend port of the run: ${resolved_front_port:-unknown}"
    log "  the backend port of the run: ${resolved_back_port:-unknown}"
fi

stopped=0

for pattern in 'artisan serve' 'vite/bin/vite\.js' 'node_modules/\.bin/vite'; do
    for pid in $(repo_pids "$pattern"); do
        stop_pids "$pid"
        stopped=$((stopped + 1))
    done
done

if [ "$stopped" -eq 0 ]; then
    log "  no development server of this repository is running"
fi

exit 0
