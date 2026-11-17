#!/usr/bin/env bash
# LF-100689 — before a deploy restarts the stack, wait until the portal robot
# has no open session, so a client's live AT/SS login is not cut.
# LF-100692 — the ONE reader of the robot's /healthz: the deploy's post-deploy
# probe uses --probe below, so both checks agree on what «healthy» means.
#
# Usage: wait-portal-idle.sh <healthz url> [max seconds = 600] [interval = 20]
#        wait-portal-idle.sh --probe <healthz url> [tries = 12] [interval = 10]
#                            [--require-launcher] [--expect-version <tag>]   (options in any order)
#
# GET /healthz answers {"ok":true,"sessions":N[,"launcher":"up"|"down"]}
# (tools/portal-robot/lib/stream/server.mjs). An answer counts only with ok:true
# and an integer sessions >= 0.
#
# Wait (default):
#   - sessions == 0                      -> go now;
#   - sessions > 0                       -> wait and ask again;
#   - no answer / not that JSON, 3 times -> go: no robot is serving, so there is
#     in a row (5 s apart)                  no session to cut (first deploy, robot
#                                           down). One failed request is not enough:
#                                           a proxy blip must not cut a live login;
#   - still open after <max seconds>     -> warn in the run and go anyway (Ricardo,
#                                           09/11/2026: DEV is never stuck; a session
#                                           lasts at most 20 min).
#   Always exits 0: it only delays the deploy, never stops it.
#
# Probe (--probe): exits 0 as soon as the robot is healthy (a valid answer and,
# when it reports one, launcher "up"; with --require-launcher the answer MUST
# report launcher "up", as the DEV stack runs the remote launcher; with
# --expect-version the answer MUST report that version, so the old robot still
# answering during a restart is not taken for the new one. LF-100726: the robot
# reports a fingerprint of its tag, never the tag: "b-" + the first 16 hex of
# sha256("lf-portal-robot\n" + tag), the same as buildFingerprint() in
# tools/portal-robot/lib/stream/server.mjs); exits 1 after
# <tries> without that.
set -uo pipefail

# Prints "<sessions> <launcher> <version>" for a valid answer ("-" for an absent launcher or version), else nothing.
read_health() {
    local body
    body=$(curl -s --max-time 10 "$1" 2>/dev/null || true)
    printf '%s' "$body" | python3 -c 'import json,sys
try:
    d = json.load(sys.stdin)
    n = d.get("sessions") if isinstance(d, dict) and d.get("ok") is True else None
    if isinstance(n, int) and not isinstance(n, bool) and n >= 0:
        l = d.get("launcher")
        v = d.get("version")
        v = v if isinstance(v, str) and v and all(c.isalnum() or c in "_.-" for c in v) else "-"
        print(n, l if l in ("up", "down") else "-", v)
except Exception:
    pass' 2>/dev/null
}

if [[ "${1:-}" == "--probe" ]]; then
    URL="${2:?healthz url}"
    TRIES="${3:-12}"
    EVERY="${4:-10}"
    REQUIRE_LAUNCHER=""
    EXPECT_VERSION=""
    shift $(( $# < 4 ? $# : 4 ))
    while (( $# )); do
        case "$1" in
            --require-launcher) REQUIRE_LAUNCHER=1 ;;
            --expect-version)
                EXPECT_VERSION=$(TAG="${2:?--expect-version needs a value}" python3 -c 'import hashlib,os; print("b-" + hashlib.sha256(("lf-portal-robot\n" + os.environ["TAG"]).encode()).hexdigest()[:16])')
                shift ;;
            *) echo "unknown probe option: $1" >&2; exit 64 ;;
        esac
        shift
    done
    for ((i = 1; i <= TRIES; i++)); do
        H=$(read_health "$URL")
        read -r N L V <<<"${H:-- - -}"
        if [[ -n "$H" && "$L" != "down" && ( -z "$REQUIRE_LAUNCHER" || "$L" == "up" ) && ( -z "$EXPECT_VERSION" || "$V" == "$EXPECT_VERSION" ) ]]; then
            echo "##[section]$URL -> healthy (sessions $N, launcher $L, version $V)"
            exit 0
        fi
        echo "[$i] portal robot $URL -> ${H:-no valid answer}"
        (( i < TRIES )) && sleep "$EVERY"
    done
    exit 1
fi

URL="${1:?healthz url}"
MAX="${2:-600}"
EVERY="${3:-20}"
MISSES_NEEDED="${PORTAL_IDLE_MISSES:-3}"
MISS_PAUSE="${PORTAL_IDLE_MISS_PAUSE:-5}"
START=$(date +%s)
MISSES=0

while :; do
    H=$(read_health "$URL")
    N="${H%% *}"
    if [[ -z "$H" ]]; then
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
