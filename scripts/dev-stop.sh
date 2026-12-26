#!/usr/bin/env bash
#
# Stop the development servers of THIS repository.
#
# The model of the development ports (GitHub issue #62): the env file of the
# mode decides the port and the shell overrides it for one run, so the port
# a server listens on can differ from one run to the next. This script
# therefore stops the servers by PROCESS, never by port: it only stops the
# processes whose working directory is inside this repository AND whose
# arguments name the entrypoint of a development server, so a foreign
# process, or a process of this repository that merely mentions those names
# (a grep, an editor, a test), is never touched.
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

# The branch that the interpreter of a process decides, read from argv[0]:
# the name of the program that runs the entrypoint.
#
# php can only run the backend and node can only run the frontend, so a
# process that merely mentions an entrypoint (a grep, a git, an editor, a
# shell that runs one) runs another program and is never stopped. The
# interpreter also decides which entrypoint is admissible, so a cross pair
# (node running the artisan entrypoint, php running the vite entrypoint) is
# not a development server of this repository.
#
# The name of node is also `nodejs` in the distributions that ship that name.
#
# The branch is read in the caller: the name of the interpreter is the
# basename of argv[0], and it is read without a fork, because the scan of
# /proc visits every process of the machine.
dev_interpreter_branch() {
    case "${1##*/}" in
        php|php[0-9]*) DEV_BRANCH="backend" ;;
        node|nodejs|node[0-9]*) DEV_BRANCH="frontend" ;;
        *) return 1 ;;
    esac
}

# Whether the arguments of a process name a development server.
#
# The backend server runs the artisan entrypoint with php, and the frontend
# server runs the vite entrypoint with node. The interpreter decides the
# branch, and the branch decides which entrypoint is admissible.
#
# The arguments are read one by one: the entrypoint of the branch decides,
# and the arguments that follow it decide the command.
dev_server_matches_argv() {
    local token

    [ "$#" -gt 0 ] || return 1

    dev_interpreter_branch "$1" || return 1

    shift

    while [ "$#" -gt 0 ]; do
        token="$1"
        shift

        # The frontend server: node runs the vite entrypoint.
        if [ "$DEV_BRANCH" = "frontend" ]; then
            case "$token" in
                */vite/bin/vite.js|*/node_modules/.bin/vite)
                    # A build is a task, not a server: it must survive the stop.
                    #
                    # The command of vite is the first argument that is neither
                    # an option nor the value of an option: `vite build` is a
                    # build, and `vite --mode build` is the development server
                    # whose mode is named "build".
                    while [ "$#" -gt 0 ]; do
                        case "$1" in
                            --mode|-m|--config|-c|--base|-b|--logLevel|-l|--outDir|--port|-p|--host|--open|--ssr)
                                shift 2 || shift || break
                                continue
                                ;;
                            -*) shift ;;
                            build) return 1 ;;
                            *) return 0 ;;
                        esac
                    done

                    return 0
                    ;;
            esac

            continue
        fi

        # The backend server: php runs the artisan entrypoint.
        if [ "${token##*/}" = "artisan" ]; then
            while [ "$#" -gt 0 ]; do
                token="$1"
                shift

                # An option of the console. The only one that takes a value
                # apart from it is --env.
                if [ "$token" = "--env" ]; then
                    shift || break
                    continue
                fi

                case "$token" in
                    -*) ;;
                    *)
                        # The command of the console: the server is the one
                        # that serves.
                        [ "$token" = "serve" ] && return 0

                        return 1
                        ;;
                esac
            done

            return 1
        fi
    done

    return 1
}

# The pids of the development servers of this repository.
#
# A process belongs to this repository when its working directory is inside
# it, and it is a development server when its arguments name the entrypoint
# of a dev server with the command that starts it.
dev_server_pids() {
    local pid cwd exe
    local -a argv

    for pid in /proc/[0-9]*; do
        pid="${pid#/proc/}"

        [ "$pid" = "$$" ] && continue
        [ "$pid" = "$PPID" ] && continue
        [ -r "/proc/$pid/cmdline" ] || continue

        argv=()
        mapfile -d '' -t argv < "/proc/$pid/cmdline" 2> /dev/null || true

        [ "${#argv[@]}" -gt 0 ] || continue

        # Never stop the script itself, nor the shell that runs it.
        case "${argv[*]}" in
            *dev-stop.sh*) continue ;;
        esac

        # The interpreter of the process decides the branch, so a process
        # that does not run php or node is never a development server. The
        # test reads the name of the interpreter without a fork: the scan
        # visits every process of the machine, and a fork per process is
        # the difference between seconds and minutes.
        dev_interpreter_branch "${argv[0]}" || continue

        # A shell that merely mentions the entrypoint is not the server:
        # `bash -c 'php artisan serve'` is a wrapper around one, and the
        # server itself is already matched by its own arguments.
        exe="$(readlink -f "/proc/$pid/exe" 2> /dev/null || echo '')"
        case "${exe##*/}" in
            bash|sh|dash|zsh|ksh|fish) continue ;;
        esac

        dev_server_matches_argv "${argv[@]}" || continue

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

# The exit status of the script.
#
# A server that could not be signaled is a failure: the script says so and
# exits with an error, so an automated run can retry instead of believing
# that the servers are gone.
stop_exit_code() {
    local stopped="$1" failed="$2"

    if [ "$failed" -gt 0 ]; then
        printf '1\n'
        return 1
    fi

    printf '0\n'
    return 0
}

stopped=0
failed=0

for pid in $(dev_server_pids); do
    if stop_pids "$pid"; then
        stopped=$((stopped + 1))
    else
        failed=$((failed + 1))
    fi
done

if [ "$stopped" -eq 0 ] && [ "$failed" -eq 0 ]; then
    log "  no development server of this repository is running"
fi

if [ "$failed" -gt 0 ]; then
    log "  $failed development server(s) could not be stopped: they are still running"
fi

exit "$(stop_exit_code "$stopped" "$failed")"
