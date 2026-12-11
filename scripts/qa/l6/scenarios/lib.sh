# Helpers for the L6 probe scenarios. Source after env.sh.
#   gate <op> <id>          hold the next fake Komerce <op> call for <id>
#   arrived <op> <id>       wait until that call is being held
#   release <op> <id>       let it answer
#   bg <name> <cmd...>      run an actor as its own process; output in $L6_RUN/<scenario>.<name>.out
#   join <name>             wait for it (call it in the main shell, not in a pipe) and log its output
#   step "<text>"           log one replay step with a timestamp
#   probe <args...>         php scripts/qa/l6/probe.php
set -euo pipefail
cd "$l6_root"
scenario="${scenario:?set scenario before sourcing lib.sh}"
evidence_dir="$l6_root/docs/production-readiness/lanes/l6/evidence"
mkdir -p "$evidence_dir"
evidence="$evidence_dir/$scenario${L6_LABEL:+-$L6_LABEL}.txt"
run_id="$(date +%H%M%S)$RANDOM"
# Do not release another actor's gate or discard evidence from its run.
if compgen -G "$L6_FAKE_DIR/gate.*" >/dev/null; then
    echo 'A previous run still holds a fake-provider gate.' >&2
    exit 1
fi

probe() { php "$l6_root/scripts/qa/l6/probe.php" "$@"; }
gate() { rm -f "$L6_FAKE_DIR/arrived.$1.$2"; touch "$L6_FAKE_DIR/gate.$1.$2"; }
# arrived <op> <id> [n]: wait until n calls (default 1) are held at that gate.
arrived() {
    local n=${3:-1}
    for _ in $(seq 1 1500); do
        [ -f "$L6_FAKE_DIR/arrived.$1.$2" ] && [ "$(wc -l <"$L6_FAKE_DIR/arrived.$1.$2" | tr -d ' ')" -ge "$n" ] && return 0
        sleep 0.02
    done
    echo "timeout waiting for $n x $1 $2" >&2; return 1
}
# start_line: actors started with --wait-for="$(start_line)" all go when fire is called.
start_line() { echo "$L6_RUN/$scenario.$run_id.start"; }
fire() { sleep "${1:-1.5}"; touch "$(start_line)"; }
release() { rm -f "$L6_FAKE_DIR/gate.$1.$2"; }
# arrived_or_done <op> <id> <actor>: the actor is held at the gate, or it
# finished without getting there (prints "held" or "finished").
arrived_or_done() {
    local pid; pid=$(cat "$L6_RUN/$scenario.$3.pid")
    for _ in $(seq 1 1500); do
        [ -f "$L6_FAKE_DIR/arrived.$1.$2" ] && { echo held; return 0; }
        kill -0 "$pid" 2>/dev/null || { echo finished; return 0; }
        sleep 0.02
    done
    echo "timeout waiting for $1 $2" >&2; return 1
}
sqlgate() { echo "$L6_RUN/$scenario.$run_id.sqlgate.$1"; }
sql_arrived() {
    for _ in $(seq 1 1500); do [ -f "$(sqlgate "$1").arrived" ] && return 0; sleep 0.02; done
    echo "timeout waiting for sql gate $1" >&2; return 1
}
sql_release() { rm -f "$(sqlgate "$1")"; }
# sql_arrived_or_done <actor>: held at its SQL gate, or finished without reaching it.
sql_arrived_or_done() {
    local pid; pid=$(cat "$L6_RUN/$scenario.$1.pid")
    for _ in $(seq 1 1500); do
        [ -f "$(sqlgate "$1").arrived" ] && { echo held; return 0; }
        kill -0 "$pid" 2>/dev/null || { echo finished; return 0; }
        sleep 0.02
    done
    echo "timeout waiting for sql gate $1" >&2; return 1
}
# The order row lock every money step takes (MarkOrderPaid, CancelOrderWithProviders, ...).
order_lock_sql='/from "sh_orders" where "sh_orders"\."id" = \? .*for update/'
bg() { local name=$1; shift; "$@" >"$L6_RUN/$scenario.$name.out" 2>&1 & echo $! >"$L6_RUN/$scenario.$name.pid"; }
join() {
    local status=0
    wait "$(cat "$L6_RUN/$scenario.$1.pid")" || status=$?
    sed "s/^/    $1: /" "$L6_RUN/$scenario.$1.out" | tee -a "$evidence"
    return "$status"
}
now_ms() { perl -MPOSIX=strftime -MTime::HiRes=gettimeofday -e '($s,$u)=gettimeofday; print strftime("%H:%M:%S",localtime $s).sprintf(".%03d",$u/1000)'; }
step() { printf '%s  %s\n' "$(now_ms)" "$*" | tee -a "$evidence"; }
pay() { curl -s -X POST "$L6_FAKE_URL/_l6/pay/$1"; echo; }
expire_charge() { curl -s -X POST "$L6_FAKE_URL/_l6/expire/$1"; echo; }
fake_calls_since() { awk -v n="$1" 'NR > n' "$L6_FAKE_DIR/calls.log" 2>/dev/null; }
fake_calls_mark() { wc -l <"$L6_FAKE_DIR/calls.log" 2>/dev/null | tr -d ' ' || echo 0; }

{
    echo "# $scenario  $(date -u +%Y-%m-%dT%H:%M:%SZ)"
    echo "# commit $(git rev-parse --short HEAD)$(git diff --quiet -- app || echo ' + uncommitted app changes')"
    echo "# database $L6_DB (PostgreSQL 17, container oceanmall-qa-pg), cache $L6_CACHE, app $L6_URL, fake Komerce $L6_FAKE_URL"
    echo
} >"$evidence"
