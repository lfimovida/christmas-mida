# LF-100608 — the session browser of the portal stream service (LF-1560).
#
# One container per streamed login, started by the service's DockerLauncher
# (lib/stream/launcher.mjs, dockerRunArgs): read-only root, tmpfs /tmp, every
# capability dropped, on an internal network whose only way out is the egress
# proxy. The launcher runs `/usr/bin/chromium` itself (entrypoint /bin/sh), so
# this image only has to provide Chromium, `timeout`, `hostname -i` and
# `socat` (Chromium's DevTools only listens on 127.0.0.1; socat exposes it on the
# container's address on the internal network).
#
# Build: docker build -f tools/portal-robot/session.Dockerfile -t lf-portal-session tools/portal-robot
FROM debian:bookworm-slim

RUN apt-get update \
    && apt-get install -y --no-install-recommends chromium fonts-dejavu-core ca-certificates hostname coreutils socat \
    && rm -rf /var/lib/apt/lists/* \
    && useradd --create-home --uid 10001 chrome

# The profile and every write go to the tmpfs /tmp (the root filesystem is read-only).
ENV HOME=/tmp
USER chrome
