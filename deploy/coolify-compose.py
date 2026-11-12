#!/usr/bin/env python3
"""Turns docker-compose.yml into the compose Coolify runs.

The repo's docker-compose.yml builds the image (`build:`), for local runs. On
Coolify the pipeline has already built it: every service with `build:` becomes
`image: <registry>:${IMAGE_TAG}`. Everything else (env, volumes, healthchecks)
stays as is, so there is one source of truth.

With --portal-robot (DEV, LF-100689) the portal robot's services
(tools/portal-robot/docker-compose.yml) join the same stack, on the images the
pipeline built for the same commit. See portal_robot_services() for what
changes from that file. The app's docker-compose.yml is never changed here:
production builds from source with its own compose (LF-100610).

Usage:
  coolify-compose.py <image-without-tag> [docker-compose.yml]
      [--portal-robot <robot compose> --robot-image <image-without-tag>
       --session-image <image-without-tag> --robot-host <host>
       --stack-network <coolify service uuid>]                    -> stdout
"""
import argparse
import re
import sys

import yaml

TAG = "${IMAGE_TAG}"
ROBOT_SERVICES = ("portal-stream", "portal-launcher", "portal-egress", "portal-session-image")
SESSION_NETWORK = "sessions"


def app_services(compose, image):
    for service in compose["services"].values():
        if service.pop("build", None) is not None:
            service["image"] = image + ":" + TAG
    return compose


def reaches_docker(service):
    """True when a service mounts a Docker socket in any volume form, or is
    pointed at a Docker daemon (DOCKER_HOST)."""
    for volume in service.get("volumes") or []:
        text = " ".join(str(v) for v in volume.values()) if isinstance(volume, dict) else str(volume)
        if "docker.sock" in text:
            return True
    env = service.get("environment") or {}
    names = env.keys() if isinstance(env, dict) else [str(e).split("=", 1)[0] for e in env]
    return "DOCKER_HOST" in names


DIGEST_RE = re.compile(r"^sha256:[0-9a-f]{64}$")


def pinned(image, digest):
    """<image>:<tag>, or <image>:<tag>@<digest> when the build gave a digest (pulled by digest)."""
    ref = image + ":" + TAG
    if digest is None:
        return ref
    if not DIGEST_RE.match(digest):
        raise SystemExit(f"not an image digest: {digest!r}")
    return ref + "@" + digest


def portal_robot_services(robot, robot_image, session_image, host, stack_network, app_network=None,
                          robot_digest=None, session_digest=None):
    """The robot's compose, adapted to run inside the app's Coolify stack.

    - images come from the registry at the app's tag (no `build:`, no
      `pull_policy: never`), so app and robot are always on the same commit;
    - `portal-session-image` only pulls the session browser image and exits:
      `portal-stream` starts sessions with `docker run` from its own CLI, which
      has no registry credentials, so the image must already be on the host
      (and a container that uses it keeps an image clean-up from removing it);
    - the external `lfapp` network goes away: the stack network Coolify adds
      already joins portal-stream to the app (http://portal-stream:8790);
    - the session network (internal, only the egress proxy as a peer) becomes
      the stack's top-level `default` network. Coolify 4.5.0's serviceParser
      (bootstrap/helpers/parsers.php) adds every top-level network EXCEPT
      `default` to every service, so under any other key the app, scheduler and
      db would join it too. The app's services get an explicit network list from
      Coolify (its stack network only), so they never join `default`;
      portal-stream and portal-egress reach each other and the app on that
      stack network;
    - the robot reads the app's own variables (PORTAL_ROBOT_STREAM_SECRET,
      APP_URL), so nothing new has to be set in Coolify;
    - the public route is /ws (the client's screen) and /healthz (only the
      open-session count, read by the deploy before a restart). POST /sessions
      stays internal.
    """
    services = robot["services"]
    missing = [name for name in ROBOT_SERVICES if name not in services]
    if missing:
        raise SystemExit("portal robot compose is missing: " + ", ".join(missing))
    # LF-100691: a service this function does not know how to adapt must not be
    # dropped in silence (it would run in a standalone install, never on DEV)
    unknown = [name for name in services if name not in ROBOT_SERVICES]
    if unknown:
        raise SystemExit("portal robot compose has services this generator does not adapt: " + ", ".join(unknown))
    sessions = (robot.get("networks") or {}).get(SESSION_NETWORK)
    if not sessions or sessions.get("internal") is not True:
        raise SystemExit(f"portal robot compose needs an internal `{SESSION_NETWORK}` network")
    # Security follow-up of #976: prod pins the images by the digest the build
    # pushed. The tag alone is mutable in the registry, and the prod deploy pulls
    # it after the lf-prod approval, possibly hours after the build.
    robot_ref = pinned(robot_image, robot_digest)
    session_ref = pinned(session_image, session_digest)
    # LF-100614: the cap is per environment (prod runs 1 on a small shared box);
    # the robot compose's value stays the default, the stream and the launcher
    # read the same variable so they never disagree
    cap_default = str((services["portal-stream"].get("environment") or {}).get("PORTAL_STREAM_MAX_SESSIONS", "3"))
    cap = "${PORTAL_STREAM_MAX_SESSIONS:-" + cap_default + "}"

    stream = services["portal-stream"]
    stream.pop("build", None)
    stream["image"] = robot_ref
    stream["environment"].update({
        "PORTAL_STREAM_SECRET": "${PORTAL_ROBOT_STREAM_SECRET}",
        "PORTAL_STREAM_CALLBACK_URL": "${APP_URL}",
        "PORTAL_STREAM_ALLOWED_ORIGIN": "${APP_URL}",
        "PORTAL_STREAM_MAX_SESSIONS": cap,
        # LF-100614: /healthz reports it, so a deploy can tell the new robot from the old one
        "PORTAL_ROBOT_VERSION": "${IMAGE_TAG}",
    })
    if reaches_docker(stream):
        raise SystemExit("portal-stream is public: it must not reach the Docker socket (LF-100699)")
    # LF-100614 (prod): the robot is its own stack; portal-stream alone is meant to
    # reach the app (Laravel -> http://portal-stream:8790), on the app's network
    stream["networks"] = ["default"] + ([app_network] if app_network else [])
    router = "lf-portal-stream-" + stack_network
    rule = "Host(`" + host + "`) && (Path(`/ws`) || Path(`/healthz`))"
    stream["labels"] = {
        "traefik.enable": "true",
        "traefik.docker.network": stack_network,
        f"traefik.http.routers.{router}-http.entrypoints": "http",
        f"traefik.http.routers.{router}-http.rule": rule,
        f"traefik.http.routers.{router}-http.middlewares": "redirect-to-https",
        f"traefik.http.routers.{router}-https.entrypoints": "https",
        f"traefik.http.routers.{router}-https.rule": rule,
        f"traefik.http.routers.{router}-https.tls": "true",
        f"traefik.http.routers.{router}-https.tls.certresolver": "letsencrypt",
        f"traefik.http.routers.{router}-https.service": router,
        f"traefik.http.routers.{router}-http.service": router,
        f"traefik.http.services.{router}.loadbalancer.server.port": "8790",
    }

    # LF-100699: the only container with the Docker socket. No public route, and
    # only on the stack network: never on `default` (the session network, where
    # the session browsers run). Listed explicitly so the compose is right even
    # outside Coolify; Coolify adds the same stack network to it anyway.
    launcher = services["portal-launcher"]
    launcher["image"] = robot_ref
    launcher.pop("pull_policy", None)
    launcher.pop("labels", None)
    launcher["environment"].update({
        "PORTAL_STREAM_SECRET": "${PORTAL_ROBOT_STREAM_SECRET}",
        "PORTAL_STREAM_IMAGE": session_ref,
        "PORTAL_STREAM_MAX_SESSIONS": cap,
    })
    launcher["networks"] = [stack_network]

    egress = services["portal-egress"]
    egress["image"] = robot_ref
    egress.pop("pull_policy", None)
    egress["networks"] = ["default"]

    pull = services["portal-session-image"]
    pull.pop("build", None)
    pull["image"] = session_ref
    # Coolify joins every service to the stack network, which `network_mode`
    # cannot be combined with; the internal session network has no way out.
    pull.pop("network_mode", None)
    pull["networks"] = ["default"]

    # The robot's own `default` (stream <-> egress) and `lfapp` are both
    # replaced by Coolify's stack network; only the session network is kept.
    networks = {"default": sessions, stack_network: {"name": stack_network, "external": True}}
    if app_network:
        networks[app_network] = {"name": app_network, "external": True}
    return ({name: services[name] for name in ROBOT_SERVICES}, networks)


def main(argv):
    p = argparse.ArgumentParser()
    p.add_argument("image", nargs="?")
    p.add_argument("source", nargs="?", default="docker-compose.yml")
    p.add_argument("--portal-robot")
    p.add_argument("--robot-image")
    p.add_argument("--session-image")
    p.add_argument("--robot-host")
    p.add_argument("--stack-network")
    # LF-100614 (prod): the robot as its own Coolify Service, next to the app's
    # stack; portal-stream joins the app's network to be reached by Laravel
    p.add_argument("--robot-only", action="store_true")
    p.add_argument("--app-network")
    # the digests Build_Prod_Robot pushed (sha256:...): image refs become <image>:<tag>@<digest>
    p.add_argument("--robot-digest")
    p.add_argument("--session-digest")
    a = p.parse_args(argv)
    if (a.robot_digest is None) != (a.session_digest is None):
        raise SystemExit("--robot-digest and --session-digest go together")

    if a.robot_only:
        if not a.portal_robot:
            raise SystemExit("--robot-only needs --portal-robot")
        compose = {"services": {}}
    else:
        if not a.image:
            raise SystemExit("the app image is required (or --robot-only)")
        with open(a.source, encoding="utf-8") as f:
            compose = app_services(yaml.safe_load(f), a.image)

    if a.portal_robot:
        needed = {"--robot-image": a.robot_image, "--session-image": a.session_image,
                  "--robot-host": a.robot_host, "--stack-network": a.stack_network}
        empty = [k for k, v in needed.items() if not v]
        if empty:
            raise SystemExit("--portal-robot needs " + ", ".join(empty))
        with open(a.portal_robot, encoding="utf-8") as f:
            robot = yaml.safe_load(f)
        services, networks = portal_robot_services(
            robot, a.robot_image, a.session_image, a.robot_host, a.stack_network, a.app_network,
            a.robot_digest, a.session_digest)
        clash = sorted(set(services) & set(compose["services"]))
        if clash:
            raise SystemExit("service names used twice: " + ", ".join(clash))
        compose["services"].update(services)
        if "default" in (compose.get("networks") or {}):
            raise SystemExit("the app compose already defines a `default` network: the portal robot's session network needs it")
        if networks:
            compose.setdefault("networks", {}).update(networks)

    # LF-100614 (#985): the prod pipeline token cannot read the cap's value, so an empty
    # cap is not caught before the restart; in prod (robot-only) empty falls back to the
    # safe 1, never the robot compose's 3. Both containers keep reading the same variable.
    if a.robot_only:
        for name in ("portal-stream", "portal-launcher"):
            compose["services"][name]["environment"]["PORTAL_STREAM_MAX_SESSIONS"] = "${PORTAL_STREAM_MAX_SESSIONS:-1}"

    yaml.safe_dump(compose, sys.stdout, sort_keys=False, allow_unicode=True, width=200)


if __name__ == "__main__":
    main(sys.argv[1:])
