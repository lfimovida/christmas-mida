#!/usr/bin/env bash
# LF-100614 — deploy the portal robot as its own Coolify Service next to an app
# that Coolify builds from source (production). Same compose generator, idle
# wait and health probe as the DEV deploy (LF-100689 / LF-100699 / LF-100692).
#
# Usage: deploy-portal-robot.sh wait   — before the app restarts: let a live portal login end
#        deploy-portal-robot.sh deploy — after the app is up: compose, image tag, restart, probe
#
# Environment:
#   ROBOT_SVC        the robot's Coolify Service uuid. Empty, or a variable missing from the
#                    group (the literal "$(NAME)"), means the robot is not set up on this
#                    environment yet: both commands warn and exit 0, the app deploy goes on.
#   ROBOT_HOST       the robot's public host (healthz on https://<host>/healthz)
#   APP_NETWORK      the app's Docker network (its Coolify uuid): portal-stream joins it
#   REGISTRY         the registry this run pushed the robot's images to (an output of the
#                    Build_Prod_Robot stage). Empty = the images were not built in this run:
#                    the running robot is left as it is (warning), never restarted on a missing tag.
#   TAG              the image tag, e.g. prod-<sha>
#   COOLIFY_BASE     the Coolify API base, e.g. http://host:8000/api/v1
#   COOLIFY_TOKEN    the Coolify API token
#   SETTLE_SECONDS   wait after the restart before probing (default 60)
#   COOLIFY_PROXY    optional proxy for the Coolify API calls only (e.g. socks5://localhost:1055)
#   IDLE_MAX / PROBE_TRIES / PROBE_EVERY   test hooks (defaults 600 / 12 / 10)
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ROOT="$(cd "$HERE/.." && pwd)"
CMD="${1:?wait|deploy}"

configured() {
    [[ -n "${ROBOT_SVC:-}" && "${ROBOT_SVC}" != '$('* ]]
}

if ! configured; then
    echo "##[warning]portal robot: no Coolify Service configured on this environment (ROBOT_SVC empty): robot not deployed, the app deploy goes on"
    exit 0
fi
[[ "$ROBOT_SVC" =~ ^[a-z0-9]{24}$ ]] || { echo "##[error]portal robot: ROBOT_SVC is not a Coolify uuid: '$ROBOT_SVC'"; exit 1; }
[[ -n "${ROBOT_HOST:-}" ]] || { echo "##[error]portal robot: ROBOT_HOST is not set"; exit 1; }
HEALTH="https://$ROBOT_HOST/healthz"
[[ -n "${HEALTH_URL:-}" ]] && HEALTH="$HEALTH_URL" # test hook

case "$CMD" in
wait)
    # the robot runs its own stack, but its callbacks go to the app: an app
    # restart in the middle of a session would lose the result
    bash "$HERE/wait-portal-idle.sh" "$HEALTH" "${IDLE_MAX:-600}" 20
    exit 0
    ;;
deploy) ;;
*) echo "usage: $0 wait|deploy" >&2; exit 64 ;;
esac

if [[ -z "${REGISTRY:-}" || "${REGISTRY}" == '$('* ]]; then
    echo "##[warning]portal robot: its images were not built in this run (see Build_Prod_Robot): the running robot is left as it is"
    exit 0
fi
for v in APP_NETWORK TAG COOLIFY_BASE COOLIFY_TOKEN; do
    val="${!v:-}"
    [[ -n "$val" && "$val" != '$('* ]] || { echo "##[error]portal robot: $v is not set: robot not deployed"; exit 1; }
done
[[ "$APP_NETWORK" =~ ^[a-z0-9]{24}$ ]] || { echo "##[error]portal robot: APP_NETWORK is not a Coolify uuid: '$APP_NETWORK'"; exit 1; }

COMPOSE=$(mktemp)
BODY=$(mktemp)
trap 'rm -f "$COMPOSE" "$BODY"' EXIT
python3 "$ROOT/deploy/coolify-compose.py" --robot-only \
    --portal-robot "$ROOT/tools/portal-robot/docker-compose.yml" \
    --robot-image "$REGISTRY/outsmartis/lf-portal-robot" \
    --session-image "$REGISTRY/outsmartis/lf-portal-session" \
    --robot-host "$ROBOT_HOST" --stack-network "$ROBOT_SVC" --app-network "$APP_NETWORK" > "$COMPOSE"
printf '{"docker_compose_raw":"%s"}' "$(base64 < "$COMPOSE" | tr -d '\n')" > "$BODY"

# the restart cuts a live login: let it end first (at most IDLE_MAX, then go on with a warning)
bash "$HERE/wait-portal-idle.sh" "$HEALTH" "${IDLE_MAX:-600}" 20

# A dead or wrong Coolify token answers HTTP 200 {"message":"Unauthenticated."}: never take that for success.
coolify() {
    local proxy=() out
    [[ -n "${COOLIFY_PROXY:-}" ]] && proxy=(--proxy "$COOLIFY_PROXY")
    out=$(curl -sS --fail-with-body --max-time 30 ${proxy[@]+"${proxy[@]}"} -H "Authorization: Bearer $COOLIFY_TOKEN" "$@") \
        || { echo "##[error]portal robot: Coolify call failed: ${out:0:200}" >&2; return 1; }
    if grep -q 'Unauthenticated' <<<"$out"; then echo "##[error]portal robot: Coolify refused the token" >&2; return 1; fi
    printf '%s' "$out"
}

# Before changing anything: the robot service must carry the variables the generated
# compose reads (it is its own stack: they do NOT come from the app). Names only.
KEYS=$(coolify -H 'Accept: application/json' "$COOLIFY_BASE/services/$ROBOT_SVC/envs" | python3 -c 'import json,sys
try:
    d = json.load(sys.stdin)
    print(" ".join(sorted({str(e.get("key")) for e in d if isinstance(e, dict)})) if isinstance(d, list) else "")
except Exception:
    print("")')
for k in PORTAL_ROBOT_STREAM_SECRET APP_URL; do
    [[ " $KEYS " == *" $k "* ]] || { echo "##[error]portal robot: the robot's Coolify Service has no $k: robot not deployed"; exit 1; }
done

coolify -H 'Content-Type: application/json' -X PATCH --data @"$BODY" "$COOLIFY_BASE/services/$ROBOT_SVC" >/dev/null
coolify -H 'Content-Type: application/json' -X PATCH -d "{\"key\":\"IMAGE_TAG\",\"value\":\"$TAG\"}" "$COOLIFY_BASE/services/$ROBOT_SVC/envs" >/dev/null
# /restart, not /start: on a running service /start is a no-op (old image)
coolify -X POST "$COOLIFY_BASE/services/$ROBOT_SVC/restart" >/dev/null
echo "[coolify] robot service $ROBOT_SVC: compose, IMAGE_TAG=$TAG, restart requested"

sleep "${SETTLE_SECONDS:-60}"
# the new robot, not the old one still answering while Coolify restarts it
if bash "$HERE/wait-portal-idle.sh" --probe "$HEALTH" "${PROBE_TRIES:-12}" "${PROBE_EVERY:-10}" --require-launcher --expect-version "$TAG"; then
    echo "##[section]portal robot deployed at $TAG"
    exit 0
fi
echo "##[error]the app is deployed but the portal robot is not healthy on $HEALTH (see the portal-stream and portal-launcher container logs)"
exit 1
