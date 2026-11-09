"""LF-100689 — deploy/coolify-compose.py, run on the repo's real compose files.

Run: python3 -m unittest discover -s deploy/tests   (needs PyYAML, as the pipeline agent has)
"""
import os
import subprocess
import sys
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
        out[name] = [(top.get(k) or {}).get("name", k) if k in top else k for k in nets]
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
        self.assertEqual(self.s["portal-session-image"]["image"], SESSION + ":${IMAGE_TAG}")
        for name in ("portal-stream", "portal-egress", "portal-session-image"):
            self.assertNotIn("build", self.s[name], name)
            self.assertNotIn("pull_policy", self.s[name], name)

    def test_sessions_start_from_the_pulled_session_image(self):
        env = self.s["portal-stream"]["environment"]
        self.assertEqual(env["PORTAL_STREAM_IMAGE"], SESSION + ":${IMAGE_TAG}")
        self.assertEqual(self.s["portal-session-image"]["entrypoint"], ["/bin/true"])
        self.assertNotIn("network_mode", self.s["portal-session-image"])
        self.assertEqual(self.s["portal-session-image"]["networks"], ["default"])

    def test_the_robot_reads_the_app_variables_coolify_already_has(self):
        env = self.s["portal-stream"]["environment"]
        self.assertEqual(env["PORTAL_STREAM_SECRET"], "${PORTAL_ROBOT_STREAM_SECRET}")
        self.assertEqual(env["PORTAL_STREAM_CALLBACK_URL"], "${APP_URL}")
        self.assertEqual(env["PORTAL_STREAM_ALLOWED_ORIGIN"], "${APP_URL}")
        # kept from the robot's own compose
        self.assertEqual(env["PORTAL_STREAM_NETWORK"], "lf-portal-sessions")
        self.assertEqual(env["PORTAL_STREAM_EGRESS_URL"], "http://portal-egress:3128")

    def test_the_external_app_network_is_gone_and_the_session_network_stays_internal(self):
        self.assertNotIn("lfapp", self.s["portal-stream"]["networks"])
        self.assertNotIn("lfapp", self.compose["networks"])
        self.assertEqual(self.compose["networks"], {"default": {"name": "lf-portal-sessions", "internal": True}})
        self.assertNotIn("LF_APP_NETWORK", yaml.safe_dump(self.compose))

    def test_after_coolify_only_the_robot_is_on_the_session_network(self):
        # LF-100689 A1: under any key but `default`, Coolify would put the app,
        # scheduler and db on the internal session network too.
        nets = coolify_service_networks(self.compose, STACK)
        on_sessions = sorted(name for name, n in nets.items() if "lf-portal-sessions" in n)
        self.assertEqual(on_sessions, ["portal-egress", "portal-session-image", "portal-stream"])
        for name in ("app", "scheduler", "db"):
            self.assertEqual(nets[name], [STACK], name)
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

    def test_caps_and_docker_socket_are_kept(self):
        self.assertEqual(self.s["portal-stream"]["mem_limit"], "512m")
        self.assertEqual(self.s["portal-egress"]["mem_limit"], "256m")
        self.assertIn("/var/run/docker.sock:/var/run/docker.sock", self.s["portal-stream"]["volumes"])


class Refusals(unittest.TestCase):
    def test_a_missing_robot_argument_fails_the_deploy(self):
        out = generate("--portal-robot", "tools/portal-robot/docker-compose.yml", "--robot-image", ROBOT)
        self.assertNotEqual(out.returncode, 0)
        self.assertIn("--session-image", out.stderr)


if __name__ == "__main__":
    unittest.main()
