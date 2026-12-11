#!/usr/bin/env bash
# Start, stop or show the local services of one checkout: web server, queue worker, scheduler.
#
#   scripts/qa/services.sh up|down|restart|status [port]
#
# The port defaults to the one in APP_URL. Pid files and process output live in
# storage/logs/qa/ (gitignored). The queue worker is `queue:work`, as in production,
# so it must be restarted after a code change: run `restart`.
set -euo pipefail

root="$(cd "$(dirname "$0")/../.." && pwd)"
cd "$root"
run="$root/storage/logs/qa"
mkdir -p "$run"

port="${2:-$(sed -nE 's#^APP_URL=https?://[^:/]+:([0-9]+)/?$#\1#p' .env | head -1)}"
port="${port:-8000}"

alive() { [ -f "$run/$1.pid" ] && kill -0 "$(cat "$run/$1.pid")" 2>/dev/null; }

start() {
    local name=$1
    shift
    if alive "$name"; then
        echo "$name already up ($(cat "$run/$name.pid"))"
        return
    fi
    # A new session with stdin closed: the service must outlive the shell, terminal
    # or agent runner that started it. perl execs the command, so $! stays its pid.
    nohup perl -MPOSIX -e 'setsid(); exec @ARGV or die "exec: $!\n"' "$@" >>"$run/$name.out" 2>&1 </dev/null &
    echo $! >"$run/$name.pid"

    # Return only once the service leads its own process group, or a runner that
    # signals our group the moment we exit would still take it down.
    for _ in $(seq 1 30); do
        [ "$(ps -o pgid= -p "$!" 2>/dev/null | tr -d ' ')" = "$!" ] && break
        sleep 0.1
    done

    echo "$name started ($!)"
}

stop() {
    local name=$1 pid
    [ -f "$run/$name.pid" ] || return 0
    pid=$(cat "$run/$name.pid")
    pkill -P "$pid" 2>/dev/null || true
    kill "$pid" 2>/dev/null || true
    rm -f "$run/$name.pid"
    echo "$name stopped"
}

listening() { lsof -nP -iTCP:"$port" -sTCP:LISTEN >/dev/null 2>&1; }

# `artisan serve` starts the PHP built-in server, which forks workers. Killing the
# artisan process leaves them holding the port for a moment, and a server started
# in that moment fails to bind or moves to the next port.
stop_web() {
    stop web
    # Match on the arguments only: the binary may be php, php84 or a full path.
    pkill -f -- "-S 127.0.0.1:$port " 2>/dev/null || true
    pkill -f -- "artisan serve --host=127.0.0.1 --port=$port " 2>/dev/null || true

    for _ in $(seq 1 20); do
        listening || return 0
        sleep 0.5
    done

    echo "port $port is still in use" >&2
    return 1
}

start_web() {
    if ! alive web && listening; then
        echo "port $port is in use by another process" >&2
        return 1
    fi

    PHP_CLI_SERVER_WORKERS=4 start web php artisan serve --host=127.0.0.1 --port="$port" --no-reload --tries=1

    for _ in $(seq 1 30); do
        listening && return 0
        sleep 0.5
    done

    echo "web did not start listening on $port: see $run/web.out" >&2
    return 1
}

up() {
    start_web
    start queue php artisan queue:work --sleep=1
    start scheduler php artisan schedule:work
}

down() {
    stop scheduler
    stop queue
    stop_web
}

status() {
    local name
    for name in web queue scheduler; do
        if alive "$name"; then echo "$name up ($(cat "$run/$name.pid"))"; else echo "$name down"; fi
    done
    curl -s -o /dev/null -m 5 -w "http %{http_code} on http://127.0.0.1:$port/\n" "http://127.0.0.1:$port/" || echo "no answer on :$port"
}

case "${1:-status}" in
    up) up ;;
    down) down ;;
    restart) down; up ;;
    status) status ;;
    *) echo "usage: $0 up|down|restart|status [port]" >&2; exit 2 ;;
esac
