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
    nohup "$@" >>"$run/$name.out" 2>&1 &
    echo $! >"$run/$name.pid"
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

up() {
    PHP_CLI_SERVER_WORKERS=4 start web php artisan serve --host=127.0.0.1 --port="$port" --no-reload
    start queue php artisan queue:work --sleep=1
    start scheduler php artisan schedule:work
}

down() {
    stop scheduler
    stop queue
    stop web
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
