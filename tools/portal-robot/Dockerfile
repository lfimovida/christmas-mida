# LF-100608 — the portal stream service (LF-1560, serve.mjs) and its egress
# proxy (egress.mjs): one image, two commands (see docker-compose.yml).
#
# The service starts one session container per streamed login through the
# Docker socket (PORTAL_STREAM_LAUNCHER=docker), so the image carries the
# docker CLI. playwright-core is the only npm dependency and never downloads a
# browser: the browser lives in session.Dockerfile.
#
# Build: docker build -f tools/portal-robot/Dockerfile -t lf-portal-robot tools/portal-robot
FROM docker:27-cli AS dockercli

FROM node:22-bookworm-slim
COPY --from=dockercli /usr/local/bin/docker /usr/local/bin/docker

WORKDIR /app
COPY package.json package-lock.json .npmrc ./
RUN npm ci --ignore-scripts --omit=dev && npm cache clean --force
COPY lib ./lib
COPY serve.mjs egress.mjs run.mjs launch.mjs ./

ENV NODE_ENV=production \
    PORTAL_STREAM_LAUNCHER=docker \
    PORTAL_STREAM_HOST=0.0.0.0 \
    PORTAL_STREAM_PORT=8790

EXPOSE 8790
CMD ["node", "serve.mjs"]
