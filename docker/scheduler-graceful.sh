#!/bin/bash
# LF-100592 — graceful stop for the scheduler container.
#
# Usage (docker-compose.yml, scheduler service):
#   command: ["/usr/local/bin/scheduler-graceful.sh", "php", "artisan", "schedule:work"]
#
# Without this, a redeploy cut whatever the scheduler was doing: `schedule:work`
# has no signal handling, so SIGTERM kills it at once, and the `schedule:run`
# it started (plus every `->runInBackground()` task) is orphaned and dies with
# the container a moment later. Tasks that must not stop half-way:
#   - portal-robot:sweep (every minute) commits the exit, THEN emails the
#     client; cut between the two, the email is lost for good;
#   - the daily withoutOverlapping() jobs (rgpd/docs expiry, reminders,
#     pdeads alerts, mail-guard prune, mailbox sweep) hold a 24 h lock; cut,
#     the lock stays and the next day's run is skipped.
#
# On SIGTERM/SIGINT this wrapper:
#   1. runs `php artisan schedule:interrupt`, so a `schedule:run` in progress
#      starts no further task this minute (the task already running finishes);
#   2. stops `schedule:work`, so no new `schedule:run` starts;
#   3. waits until every other process of this session has finished — the
#      orphaned `schedule:run` and the background tasks stay in the session
#      even though tini (PID 1) adopts them — for at most
#      SCHEDULER_STOP_GRACE_SECONDS (default and cap 50, counted from the
#      signal), then exits.
# The compose `stop_grace_period` (60 s) must stay above that grace: Docker
# sends SIGKILL to everything when it runs out.
#
# Tini only signals its direct child (this script, via setpriv's exec), so the
# tasks themselves never receive the SIGTERM: they run to their end.
# In DEV the database stops at the same time (Coolify stops the whole stack in
# parallel), so there the wait only helps tasks that no longer need it; the
# interrupt itself is best-effort (it needs the cache store, i.e. the DB).
set -uo pipefail

GRACE="${SCHEDULER_STOP_GRACE_SECONDS:-50}"
case "$GRACE" in ''|*[!0-9]*) GRACE=50 ;; esac
# Never above 50: the whole stop (interrupt included) must end before Docker's
# stop_grace_period (60 s) runs out, or the SIGKILL eats the final log lines.
[ "$GRACE" -gt 50 ] && GRACE=50

log() { echo "[scheduler-graceful] $*"; }

# Session id (field 6) and parent (field 4) of a process, from /proc/<pid>/stat,
# into $SID and $PARENT. The
# command name (field 2) may contain spaces and parentheses, so read after the
# LAST ')'. Empty for a zombie or a vanished process.
# No command substitution anywhere in the scan: a `$(...)` forks a subshell,
# which is itself a live process of this session and would never "finish".
session_of() {
    local line rest
    SID=""
    PARENT=""
    read -r line 2>/dev/null <"/proc/$1/stat" || return 0
    rest="${line##*) }"
    # rest = state ppid pgrp session ... (numbers only: splitting is the point)
    # shellcheck disable=SC2086
    set -- $rest
    PARENT="${2:-}"
    [ "${1:-Z}" = "Z" ] && return 0
    SID="${4:-}"
}

session_of $$
MY_SID="$SID"

# This script's ancestors share the session too (in the container: tini, PID
# 1, is the session leader), and they only end after we do: never wait on them.
ANCESTORS=" "
p="$PARENT"
while [ -n "$p" ] && [ "$p" != "0" ]; do
    ANCESTORS="$ANCESTORS$p "
    session_of "$p"
    p="$PARENT"
done

# PIDs of the other live processes of this session (not this script), into $LEFT.
others() {
    local dir pid
    LEFT=""
    for dir in /proc/[0-9]*; do
        pid="${dir#/proc/}"
        [ "$pid" = "$$" ] && continue
        case "$ANCESTORS" in *" $pid "*) continue ;; esac
        session_of "$pid"
        [ -n "$SID" ] && [ "$SID" = "$MY_SID" ] && LEFT="$LEFT $pid"
    done
    LEFT="${LEFT# }"
}

cmdline_of() {
    local c
    c="$(tr '\0' ' ' 2>/dev/null <"/proc/$1/cmdline")" || return 0
    printf '%s' "${c% }"
}

stopping=false
on_stop() {
    $stopping && return
    stopping=true
    # The deadline counts from the signal, interrupt included (review t44).
    local deadline=$((SECONDS + GRACE))
    log "stop signal: interrupting the schedule and waiting for running tasks (max ${GRACE}s)"

    timeout 10 php artisan schedule:interrupt --no-interaction >/dev/null 2>&1 \
        || log "schedule:interrupt failed (cache/DB unreachable?); waiting anyway"

    kill -TERM "$child" 2>/dev/null
    wait "$child" 2>/dev/null

    while :; do
        others
        if [ -z "$LEFT" ]; then
            log "all tasks finished; exiting"
            exit 0
        fi
        if [ "$SECONDS" -ge "$deadline" ]; then
            local pid
            for pid in $LEFT; do
                log "still running after ${GRACE}s, left to the container stop: $(cmdline_of "$pid")"
            done
            exit 0
        fi
        sleep 1
    done
}

if [ "$#" -eq 0 ]; then
    log "no command given"
    exit 64
fi

"$@" &
child=$!
trap on_stop TERM INT

# `wait` returns early when a trapped signal arrives; on_stop then exits.
wait "$child"
exit $?
