"""LF-100689 / LF-100699 / LF-100691 — deploy/coolify-compose.py, run on the repo's real compose files.

Run: python3 -m unittest discover -s deploy/tests   (needs PyYAML, as the pipeline agent has)
"""
import os
import subprocess
import sys
import tempfile
import unittest

import yaml

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "deploy", "coolify-compose.py")
APP = "reg.example/outsmartis/lf-seguros-web"
ROBOT = "reg.example/outsmartis/lf-portal-robot"
SESSION = "reg.example/outsmartis/lf-portal-session"
HOST = "portal-stream.example.dev"
STACK = "abc123stack"
ROBOT_ARGS = ["--portal-robot", "tools/portal-robot/docker-compose.yml", "--robot-image", ROBOT,
              "--session-image", SESSION, "--robot-host", HOST, "--stack-network", STACK]


def generate(*extra):
    out = subprocess.run([sys.executable, SCRIPT, APP, "docker-compose.yml", *extra],
                         cwd=ROOT, capture_output=True, text=True)
    return out


def coolify_service_networks(compose, stack):
    """The Docker networks each service ends up on once Coolify 4.5.0 has
    parsed the compose (serviceParser in bootstrap/helpers/parsers.php): every
    top-level network except `default` (and except one with `aliases`) is added
    to each service that lacks it, then the stack network is appended. A
    service with an explicit network list does not join `default` implicitly
    (Docker Compose), and Coolify always writes an explicit list. Returns
    {service: [docker network names]}."""
    top = compose.get("networks") or {}
    out = {}
    for name, svc in compose["services"].items():
        nets = svc.get("networks") or []
        nets = list(nets) if isinstance(nets, list) else list(nets)
        for key, net in top.items():
            if key == "default" or (isinstance(net, dict) and net.get("aliases")):
                continue
            if key not in nets:
                nets.append(key)
        nets.append(stack)
        # Coolify keeps them in a keyed collection: a network listed twice is one network
        names = [(top.get(k) or {}).get("name", k) if k in top else k for k in nets]
        out[name] = list(dict.fromkeys(names))
    return out


class AppOnly(unittest.TestCase):
    def test_without_the_robot_the_output_is_the_app_stack_only(self):
        out = generate()
        self.assertEqual(out.returncode, 0, out.stderr)
        compose = yaml.safe_load(out.stdout)
        self.assertEqual(list(compose["services"]), ["app", "scheduler", "db"])
        self.assertEqual(compose["services"]["app"]["image"], APP + ":${IMAGE_TAG}")
        self.assertNotIn("build", compose["services"]["app"])
        self.assertNotIn("networks", compose)


    def test_the_scheduler_stops_on_sigterm(self):
        # LF-100592: php:apache's STOPSIGNAL SIGWINCH is ignored by schedule:work, so each redeploy
        # killed it after 10 s, while the DB (stopped at the same time) was already gone.
        out = generate()
        self.assertEqual(out.returncode, 0, out.stderr)
        s = yaml.safe_load(out.stdout)["services"]
        self.assertEqual(s["scheduler"].get("stop_signal"), "SIGTERM")
        self.assertTrue(s["scheduler"].get("init"))
        # apache's graceful stop is SIGWINCH on purpose: the app keeps the image default
        self.assertNotIn("stop_signal", s["app"])

    def test_the_scheduler_runs_under_the_graceful_stop_wrapper(self):
        # LF-100592 (review t44): on SIGTERM the wrapper interrupts the schedule and waits for
        # running tasks; Docker's grace must outlast the wrapper's own (50 s default).
        out = generate()
        self.assertEqual(out.returncode, 0, out.stderr)
        sched = yaml.safe_load(out.stdout)["services"]["scheduler"]
        self.assertEqual(sched["command"],
                         ["/usr/local/bin/scheduler-graceful.sh", "php", "artisan", "schedule:work"])
        self.assertEqual(sched.get("stop_grace_period"), "60s")
        with open(os.path.join(ROOT, "docker", "scheduler-graceful.sh")) as f:
            wrapper = f.read()
        self.assertIn('GRACE="${SCHEDULER_STOP_GRACE_SECONDS:-50}"', wrapper)
        with open(os.path.join(ROOT, "Dockerfile")) as f:
            dockerfile = f.read()
        self.assertIn("COPY docker/scheduler-graceful.sh /usr/local/bin/scheduler-graceful.sh", dockerfile)
        self.assertRegex(dockerfile, r"RUN chmod \+x [^\n]*/usr/local/bin/scheduler-graceful\.sh")


ROBOT_SERVICES = ("portal-stream", "portal-launcher", "portal-egress", "portal-session-image")


class WithRobot(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        out = generate(*ROBOT_ARGS)
        assert out.returncode == 0, out.stderr
        cls.compose = yaml.safe_load(out.stdout)
        cls.s = cls.compose["services"]

    def test_app_services_are_unchanged(self):
        self.assertEqual(list(self.s)[:3], ["app", "scheduler", "db"])
        self.assertEqual(self.s["app"]["image"], APP + ":${IMAGE_TAG}")

    def test_every_robot_image_comes_from_the_registry_at_the_app_tag(self):
        self.assertEqual(self.s["portal-stream"]["image"], ROBOT + ":${IMAGE_TAG}")
        self.assertEqual(self.s["portal-egress"]["image"], ROBOT + ":${IMAGE_TAG}")
        self.assertEqual(self.s["portal-launcher"]["image"], ROBOT + ":${IMAGE_TAG}")
        self.assertEqual(self.s["portal-session-image"]["image"], SESSION + ":${IMAGE_TAG}")
        for name in ROBOT_SERVICES:
            self.assertNotIn("build", self.s[name], name)
            self.assertNotIn("pull_policy", self.s[name], name)

    def test_sessions_start_from_the_pulled_session_image(self):
        # LF-100699: the launcher starts the sessions, so the session image is its setting
        env = self.s["portal-launcher"]["environment"]
        self.assertEqual(env["PORTAL_STREAM_IMAGE"], SESSION + ":${IMAGE_TAG}")
        self.assertNotIn("PORTAL_STREAM_IMAGE", self.s["portal-stream"]["environment"])
        self.assertEqual(self.s["portal-session-image"]["entrypoint"], ["/bin/true"])
        self.assertNotIn("network_mode", self.s["portal-session-image"])
        self.assertEqual(self.s["portal-session-image"]["networks"], ["default"])

    def test_the_robot_reads_the_app_variables_coolify_already_has(self):
        env = self.s["portal-stream"]["environment"]
        self.assertEqual(env["PORTAL_STREAM_SECRET"], "${PORTAL_ROBOT_STREAM_SECRET}")
        self.assertEqual(env["PORTAL_STREAM_CALLBACK_URL"], "${APP_URL}")
        self.assertEqual(env["PORTAL_STREAM_ALLOWED_ORIGIN"], "${APP_URL}")
        # LF-100699: the stream asks the launcher; the launcher signs with a key derived from the same secret
        self.assertEqual(env["PORTAL_STREAM_LAUNCHER"], "remote")
        self.assertEqual(env["PORTAL_LAUNCHER_URL"], "http://portal-launcher:8791")
        launcher = self.s["portal-launcher"]["environment"]
        self.assertEqual(launcher["PORTAL_STREAM_SECRET"], "${PORTAL_ROBOT_STREAM_SECRET}")
        # kept from the robot's own compose
        self.assertEqual(launcher["PORTAL_STREAM_NETWORK"], "lf-portal-sessions")
        self.assertEqual(launcher["PORTAL_STREAM_EGRESS_URL"], "http://portal-egress:3128")

    def test_the_external_app_network_is_gone_and_the_session_network_stays_internal(self):
        self.assertNotIn("lfapp", self.s["portal-stream"]["networks"])
        self.assertNotIn("lfapp", self.compose["networks"])
        self.assertEqual(self.compose["networks"], {"default": {"name": "lf-portal-sessions", "internal": True},
                                                    STACK: {"name": STACK, "external": True}})
        # the robot's own portal-stream <-> portal-launcher network is not needed inside the stack
        self.assertNotIn("launcher", self.compose["networks"])
        self.assertNotIn("LF_APP_NETWORK", yaml.safe_dump(self.compose))

    def test_after_coolify_only_the_robot_is_on_the_session_network(self):
        # LF-100689 A1: under any key but `default`, Coolify would put the app,
        # scheduler and db on the internal session network too.
        nets = coolify_service_networks(self.compose, STACK)
        on_sessions = sorted(name for name, n in nets.items() if "lf-portal-sessions" in n)
        self.assertEqual(on_sessions, ["portal-egress", "portal-session-image", "portal-stream"])
        for name in ("app", "scheduler", "db"):
            self.assertEqual(nets[name], [STACK], name)
        # LF-100699: the launcher (Docker socket) is never on the session network, where the browsers run
        self.assertEqual(nets["portal-launcher"], [STACK])
        self.assertEqual(self.s["portal-launcher"]["networks"], [STACK])
        # stream, egress and the app still share the stack network
        for name in ("portal-stream", "portal-egress"):
            self.assertIn(STACK, nets[name], name)

    def test_only_ws_and_healthz_are_public(self):
        labels = self.s["portal-stream"]["labels"]
        rules = {k: v for k, v in labels.items() if k.endswith(".rule")}
        self.assertEqual(len(rules), 2)
        for rule in rules.values():
            self.assertEqual(rule, "Host(`" + HOST + "`) && (Path(`/ws`) || Path(`/healthz`))")
        self.assertEqual(labels["traefik.docker.network"], STACK)
        self.assertEqual(labels[f"traefik.http.services.lf-portal-stream-{STACK}.loadbalancer.server.port"], "8790")
        self.assertNotIn("labels", self.s["portal-egress"])
        self.assertNotIn("labels", self.s["portal-launcher"])

    def test_caps_are_kept_and_only_the_launcher_has_the_docker_socket(self):
        self.assertEqual(self.s["portal-stream"]["mem_limit"], "512m")
        self.assertEqual(self.s["portal-egress"]["mem_limit"], "256m")
        self.assertEqual(self.s["portal-launcher"]["mem_limit"], "128m")
        sock = "/var/run/docker.sock:/var/run/docker.sock"
        with_socket = sorted(n for n, svc in self.s.items() if sock in (svc.get("volumes") or []))
        self.assertEqual(with_socket, ["portal-launcher"])
        # the launcher enforces the same session cap as the stream, on its own
        self.assertEqual(self.s["portal-launcher"]["environment"]["PORTAL_STREAM_MAX_SESSIONS"],
                         self.s["portal-stream"]["environment"]["PORTAL_STREAM_MAX_SESSIONS"])
        # DEV (app + robot in one stack) keeps the robot compose's default
        self.assertEqual(self.s["portal-stream"]["environment"]["PORTAL_STREAM_MAX_SESSIONS"], "${PORTAL_STREAM_MAX_SESSIONS:-3}")


class Refusals(unittest.TestCase):
    def test_a_missing_robot_argument_fails_the_deploy(self):
        out = generate("--portal-robot", "tools/portal-robot/docker-compose.yml", "--robot-image", ROBOT)
        self.assertNotEqual(out.returncode, 0)
        self.assertIn("--session-image", out.stderr)

    def _robot_compose(self, mutate):
        with open(os.path.join(ROOT, "tools/portal-robot/docker-compose.yml"), encoding="utf-8") as f:
            robot = yaml.safe_load(f)
        mutate(robot)
        tmp = tempfile.NamedTemporaryFile("w", suffix=".yml", delete=False)
        yaml.safe_dump(robot, tmp)
        tmp.close()
        self.addCleanup(os.unlink, tmp.name)
        args = list(ROBOT_ARGS)
        args[1] = tmp.name
        return generate(*args)

    def test_a_robot_service_the_generator_does_not_know_fails_the_deploy(self):
        # LF-100691: it would run in a standalone install and silently never on DEV
        out = self._robot_compose(lambda r: r["services"].__setitem__("portal-sidecar", {"image": "x"}))
        self.assertNotEqual(out.returncode, 0)
        self.assertIn("portal-sidecar", out.stderr)

    def test_a_public_stream_with_the_docker_socket_fails_the_deploy(self):
        # LF-100699: never again the socket on the container with the public route, in any form
        forms = [
            ("volumes", ["/var/run/docker.sock:/var/run/docker.sock"]),
            ("volumes", ["/var/run/docker.sock:/var/run/docker.sock:ro"]),
            ("volumes", ["/run/docker.sock:/var/run/docker.sock"]),
            ("volumes", [{"type": "bind", "source": "/var/run/docker.sock", "target": "/var/run/docker.sock"}]),
            ("environment", {"DOCKER_HOST": "tcp://portal-launcher:2375"}),
        ]
        for key, value in forms:
            def mutate(r, key=key, value=value):
                svc = r["services"]["portal-stream"]
                if key == "environment":
                    svc["environment"].update(value)
                else:
                    svc[key] = value
            out = self._robot_compose(mutate)
            self.assertNotEqual(out.returncode, 0, value)
            self.assertIn("Docker", out.stderr, value)



class ProdRobotOnly(unittest.TestCase):
    """LF-100614: the prod robot is its own Coolify Service next to the app's stack."""

    APP_NET = "tdnxaycgyiloquip1wzs2t2k"

    @classmethod
    def setUpClass(cls):
        out = subprocess.run([sys.executable, SCRIPT, "--robot-only", "--portal-robot", "tools/portal-robot/docker-compose.yml",
                              "--robot-image", ROBOT, "--session-image", SESSION, "--robot-host", HOST,
                              "--stack-network", STACK, "--app-network", cls.APP_NET], cwd=ROOT, capture_output=True, text=True)
        assert out.returncode == 0, out.stderr
        cls.compose = yaml.safe_load(out.stdout)
        cls.s = cls.compose["services"]

    def test_only_the_robot_services(self):
        self.assertEqual(sorted(self.s), sorted(ROBOT_SERVICES))

    def test_only_portal_stream_is_meant_for_the_app_network(self):
        self.assertEqual(self.s["portal-stream"]["networks"], ["default", self.APP_NET])
        self.assertEqual(self.compose["networks"][self.APP_NET], {"name": self.APP_NET, "external": True})
        self.assertEqual(self.s["portal-launcher"]["networks"], [STACK])

    def test_after_coolify_the_session_network_stays_the_robots_and_the_launcher_stays_off_it(self):
        nets = coolify_service_networks(self.compose, STACK)
        on_sessions = sorted(n for n, v in nets.items() if "lf-portal-sessions" in v)
        self.assertEqual(on_sessions, ["portal-egress", "portal-session-image", "portal-stream"])
        self.assertNotIn("lf-portal-sessions", nets["portal-launcher"])
        # Coolify adds every top-level network to every service: the app network reaches the
        # robot's internal services too (the app is ours; the launcher answers signed calls only)
        self.assertIn(self.APP_NET, nets["portal-stream"])

    def test_the_session_cap_comes_from_the_environment_on_both_containers(self):
        # #985: the prod token cannot read the value before the restart, so an empty cap
        # must give prod's safe 1, never the robot compose's 3
        for name in ("portal-stream", "portal-launcher"):
            self.assertEqual(self.s[name]["environment"]["PORTAL_STREAM_MAX_SESSIONS"], "${PORTAL_STREAM_MAX_SESSIONS:-1}", name)

    def test_robot_only_needs_the_robot_compose_and_the_app_mode_needs_the_image(self):
        out = subprocess.run([sys.executable, SCRIPT, "--robot-only"], cwd=ROOT, capture_output=True, text=True)
        self.assertNotEqual(out.returncode, 0)
        self.assertIn("--portal-robot", out.stderr)
        out = subprocess.run([sys.executable, SCRIPT], cwd=ROOT, capture_output=True, text=True)
        self.assertNotEqual(out.returncode, 0)
        self.assertIn("image", out.stderr)


class PinnedByDigest(unittest.TestCase):
    """Security follow-up of #976: prod pulls the robot images by the digest the build pushed."""

    RD = "sha256:" + "a" * 64
    SD = "sha256:" + "b" * 64

    def render(self, *extra):
        return subprocess.run([sys.executable, SCRIPT, "--robot-only"] + ROBOT_ARGS + ["--app-network", "tdnxaycgyiloquip1wzs2t2k", *extra],
                              cwd=ROOT, capture_output=True, text=True)

    def test_every_robot_and_session_image_is_pinned_to_its_digest(self):
        out = self.render("--robot-digest", self.RD, "--session-digest", self.SD)
        self.assertEqual(out.returncode, 0, out.stderr)
        s = yaml.safe_load(out.stdout)["services"]
        for name in ("portal-stream", "portal-launcher", "portal-egress"):
            self.assertEqual(s[name]["image"], ROBOT + ":${IMAGE_TAG}@" + self.RD, name)
        self.assertEqual(s["portal-session-image"]["image"], SESSION + ":${IMAGE_TAG}@" + self.SD)
        # the image the launcher starts per login is pinned too
        self.assertEqual(s["portal-launcher"]["environment"]["PORTAL_STREAM_IMAGE"], SESSION + ":${IMAGE_TAG}@" + self.SD)
        # the version the deploy checks is still the tag
        self.assertEqual(s["portal-stream"]["environment"]["PORTAL_ROBOT_VERSION"], "${IMAGE_TAG}")

    def test_a_malformed_or_lone_digest_fails_the_deploy(self):
        for extra in (["--robot-digest", "latest", "--session-digest", self.SD],
                      ["--robot-digest", self.RD, "--session-digest", "sha256:XYZ"],
                      ["--robot-digest", self.RD]):
            out = self.render(*extra)
            self.assertNotEqual(out.returncode, 0, extra)


class Version(unittest.TestCase):
    def test_the_stream_reports_the_image_tag_it_runs(self):
        for extra in (["docker-compose.yml"] + ROBOT_ARGS, ["--robot-only"] + ROBOT_ARGS + ["--app-network", "tdnxaycgyiloquip1wzs2t2k"]):
            out = subprocess.run([sys.executable, SCRIPT] + ([APP] if extra[0] == "docker-compose.yml" else []) + extra, cwd=ROOT, capture_output=True, text=True)
            self.assertEqual(out.returncode, 0, out.stderr)
            env = yaml.safe_load(out.stdout)["services"]["portal-stream"]["environment"]
            self.assertEqual(env["PORTAL_ROBOT_VERSION"], "${IMAGE_TAG}")


if __name__ == "__main__":
    unittest.main()
