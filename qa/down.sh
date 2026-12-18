#!/usr/bin/env bash
# Stop one QA council instance and delete its data, or stop all of them.
#
# Usage: qa/down.sh <name>
#        qa/down.sh --all
#
# The instance folders are in ${TMPDIR:-/tmp}/qa-council/byomailer/. The
# script stops the web server and the due-mail loop of the instance, with all
# of their child processes, then deletes the instance folder. qa/up.sh uses
# the internal option --keep-log after a failed boot, so the boot log stays.
set -uo pipefail

QA_HOME="${QA_COUNCIL_HOME:-${TMPDIR:-/tmp}/qa-council}/byomailer"

usage() {
    echo "Usage: qa/down.sh <name> | qa/down.sh --all" >&2
    exit 64
}

# Stop the session of one process: the process and each child of it.
stop_session() {
    local pid="$1"
    [[ "$pid" =~ ^[0-9]+$ ]] || return 0
    pkill -TERM -s "$pid" 2>/dev/null
    kill -TERM "$pid" 2>/dev/null
    for _ in $(seq 1 20); do
        pgrep -s "$pid" >/dev/null 2>&1 || kill -0 "$pid" 2>/dev/null || return 0
        sleep 0.25
    done
    pkill -KILL -s "$pid" 2>/dev/null
    kill -KILL "$pid" 2>/dev/null
    return 0
}

down_one() {
    local name="$1" keep_log="${2:-}"
    [[ "$name" =~ ^[a-z0-9][a-z0-9-]{0,39}$ ]] || { echo "The name '$name' is not valid." >&2; return 64; }
    local instance="$QA_HOME/$name"

    if [[ ! -d "$instance" ]]; then
        echo "[qa/down.sh] No instance '$name'. Nothing to do." >&2
        return 0
    fi

    for pid_file in "$instance"/*.pid; do
        [[ -f "$pid_file" ]] || continue
        stop_session "$(cat "$pid_file")"
        rm -f "$pid_file"
    done

    if [[ -n "$keep_log" && -f "$instance/boot.log" ]]; then
        find "$instance" -mindepth 1 -maxdepth 1 ! -name boot.log -exec rm -rf {} +
        echo "[qa/down.sh] Stopped '$name'. The boot log stays in $instance/boot.log." >&2
        return 0
    fi

    rm -rf "$instance"
    echo "[qa/down.sh] Stopped '$name' and deleted $instance." >&2
}

[[ $# -ge 1 ]] || usage

if [[ "$1" == "--all" ]]; then
    [[ -d "$QA_HOME" ]] || { echo "[qa/down.sh] No instances." >&2; exit 0; }
    for instance in "$QA_HOME"/*/; do
        [[ -d "$instance" ]] || continue
        down_one "$(basename "$instance")"
    done
    rm -rf "$QA_HOME"
    echo "[qa/down.sh] Deleted $QA_HOME." >&2
    exit 0
fi

down_one "$1" "${2:-}"
