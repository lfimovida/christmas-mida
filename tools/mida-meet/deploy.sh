#!/usr/bin/env bash
# Build and (re)start the mida-meet PROTOTYPE container on development-central (LF-100505).
# Since LF-100512 P2 this code is the platform-driven worker: to keep the prototype's behaviour the .env
# must also set MIDA_MEET_WORKER_TOKEN and MIDA_MEET_LEGACY_ADMIN=1. IMAP remains disabled (LF-100519).
# P3 replaces this script with a Coolify app next to DEV; do not use it for the worker.
# Secrets live in /opt/mida-meet/.env (0600); data (meetings, recordings, kb.json) in /opt/mida-meet/data.
set -euo pipefail
here="$(cd "$(dirname "$0")" && pwd)"
repo="$(cd "$here/../.." && pwd)"
host="${MIDA_MEET_HOST:-mida-meet.outsmartis.dev}"

install -d -m 700 /opt/mida-meet/assets /opt/mida-meet/data
install -m 644 "$repo/public/mida/avatar/mida.glb" "$repo/public/mida/avatar/mida-fallback.png" /opt/mida-meet/assets/
chown -R 1000:1000 /opt/mida-meet/data /opt/mida-meet/assets
chmod 755 /opt/mida-meet/assets

docker build -t mida-meet:latest "$here"
docker rm -f mida-meet >/dev/null 2>&1 || true
docker run -d --name mida-meet --restart unless-stopped --network coolify \
  --env-file /opt/mida-meet/.env \
  -e MIDA_MEET_INVITES=0 \
  -v /opt/mida-meet/data:/data -v /opt/mida-meet/assets:/assets:ro \
  --log-opt max-size=20m --log-opt max-file=3 \
  -l traefik.enable=true \
  -l traefik.docker.network=coolify \
  -l "traefik.http.routers.mida-meet-http.entrypoints=http" \
  -l "traefik.http.routers.mida-meet-http.rule=Host(\`$host\`)" \
  -l "traefik.http.middlewares.mida-meet-https.redirectscheme.scheme=https" \
  -l "traefik.http.routers.mida-meet-http.middlewares=mida-meet-https" \
  -l "traefik.http.routers.mida-meet.entrypoints=https" \
  -l "traefik.http.routers.mida-meet.rule=Host(\`$host\`)" \
  -l "traefik.http.routers.mida-meet.tls=true" \
  -l "traefik.http.routers.mida-meet.tls.certresolver=letsencrypt" \
  -l "traefik.http.services.mida-meet.loadbalancer.server.port=3000" \
  mida-meet:latest
