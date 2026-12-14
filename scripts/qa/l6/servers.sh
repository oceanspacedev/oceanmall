#!/usr/bin/env bash
# Start or stop the L6 probe app (php artisan serve on L6_PORT) and the fake
# Komerce (L6_PORT+1), both with scripts/qa/l6/env.sh.
#
#   scripts/qa/l6/servers.sh up|down|restart
set -euo pipefail
. "$(dirname "$0")/env.sh"
cd "$l6_root"

alive() { [ -f "$L6_RUN/$1.pid" ] && kill -0 "$(cat "$L6_RUN/$1.pid")" 2>/dev/null; }

stop() {
    local pid
    [ -f "$L6_RUN/$1.pid" ] || return 0
    pid=$(cat "$L6_RUN/$1.pid")
    pkill -P "$pid" 2>/dev/null || true
    kill "$pid" 2>/dev/null || true
    rm -f "$L6_RUN/$1.pid"
    # php -S workers can outlive their parent and keep the port.
    lsof -ti "tcp:$2" -sTCP:LISTEN 2>/dev/null | xargs kill 2>/dev/null || true
}

up() {
    if ! alive fake; then
        PHP_CLI_SERVER_WORKERS=8 nohup php -S "127.0.0.1:$L6_FAKE_PORT" scripts/qa/l6/fake-komerce.php >>"$L6_RUN/fake.out" 2>&1 &
        echo $! >"$L6_RUN/fake.pid"
    fi
    if ! alive app; then
        PHP_CLI_SERVER_WORKERS=8 nohup php artisan serve --host=127.0.0.1 --port="$L6_PORT" --no-reload >>"$L6_RUN/app.out" 2>&1 &
        echo $! >"$L6_RUN/app.pid"
    fi
    for _ in $(seq 1 50); do
        curl -s -o /dev/null -m 2 "$L6_URL/up" && curl -s -o /dev/null -m 2 "$L6_FAKE_URL/_l6/state" && { echo "l6 app $L6_URL, fake komerce $L6_FAKE_URL ($L6_DB)"; return; }
        sleep 0.2
    done
    echo "servers did not answer" >&2
    exit 1
}

case "${1:-}" in
    up) up ;;
    down) stop app "$L6_PORT"; stop fake "$L6_FAKE_PORT" ;;
    restart) stop app "$L6_PORT"; stop fake "$L6_FAKE_PORT"; up ;;
    *) echo "usage: $0 up|down|restart" >&2; exit 2 ;;
esac
