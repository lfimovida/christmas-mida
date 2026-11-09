#!/usr/bin/env bash
# LF-100689 — before a deploy restarts the stack, wait until the portal robot
# has no open session, so a client's live AT/SS login is not cut.
#
# Usage: wait-portal-idle.sh <healthz url> [max seconds = 600] [interval = 20]
#
# GET /healthz answers {"ok":true,"sessions":N} (tools/portal-robot/lib/stream/server.mjs).
#   - sessions == 0                      -> go now;
#   - sessions > 0                       -> wait and ask again;
#   - no answer / not that JSON, 3 times -> go: no robot is serving, so there is
#     in a row (5 s apart)                  no session to cut (first deploy, robot
#                                           down). One failed request is not enough:
#                                           a proxy blip must not cut a live login;
#   - still open after <max seconds>     -> warn in the run and go anyway (Ricardo,
#                                           09/11/2026: DEV is never stuck; a session
#                                           lasts at most 20 min).
# Always exits 0: it only delays the deploy, never stops it.
set -uo pipefail

URL="${1:?healthz url}"
MAX="${2:-600}"
EVERY="${3:-20}"
MISSES_NEEDED="${PORTAL_IDLE_MISSES:-3}"
MISS_PAUSE="${PORTAL_IDLE_MISS_PAUSE:-5}"
START=$(date +%s)
MISSES=0

while :; do
    BODY=$(curl -s --max-time 10 "$URL" 2>/dev/null || true)
    N=$(printf '%s' "$BODY" | python3 -c 'import json,sys
try:
    d = json.load(sys.stdin)
    n = d.get("sessions") if isinstance(d, dict) and d.get("ok") is True else None
    print(n if isinstance(n, int) and not isinstance(n, bool) and n >= 0 else "")
except Exception:
    print("")' 2>/dev/null)
    if [[ -z "$N" ]]; then
        MISSES=$((MISSES + 1))
        if (( MISSES >= MISSES_NEEDED )); then
            echo "[portal-robot] $URL did not answer with a session count ($MISSES tries): no robot serving, deploying"
            exit 0
        fi
        echo "[portal-robot] $URL did not answer with a session count (try $MISSES of $MISSES_NEEDED)"
        sleep "$MISS_PAUSE"
        continue
    fi
    MISSES=0
    if [[ "$N" -eq 0 ]]; then
        echo "[portal-robot] no portal session open, deploying"
        exit 0
    fi
    WAITED=$(( $(date +%s) - START ))
    if (( WAITED >= MAX )); then
        echo "##[warning]$N portal session(s) still open after ${WAITED}s: deploying anyway, the client's portal login is cut"
        exit 0
    fi
    echo "[portal-robot] $N portal session(s) open, waiting (${WAITED}s of ${MAX}s)"
    sleep "$EVERY"
done
