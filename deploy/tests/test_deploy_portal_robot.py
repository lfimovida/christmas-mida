"""LF-100614 — deploy/deploy-portal-robot.sh against a fake Coolify API and a fake /healthz.

Run: python3 -m unittest discover -s deploy/tests   (needs PyYAML and curl)
"""
import base64
import http.server
import json
import os
import subprocess
import threading
import unittest

import yaml

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "deploy", "deploy-portal-robot.sh")
SVC = "robotsvc0000000000000001"
APP_NET = "tdnxaycgyiloquip1wzs2t2k"


class Fake:
    """One HTTP server playing both the Coolify API (/api/v1/...) and the robot's /healthz."""

    def __init__(self, health, envs=("PORTAL_ROBOT_STREAM_SECRET", "APP_URL", "IMAGE_TAG", "PORTAL_STREAM_MAX_SESSIONS"),
                 unauthenticated=False, empty=(), hidden=False):
        self.health, self.calls, self.envs, self.unauth, self.empty = list(health), [], list(envs), unauthenticated, set(empty)
        # hidden: the token has no read:sensitive ability, Coolify leaves `value` out (run 12604)
        self.hidden = hidden
        fake = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def _reply(self, code, body):
                self.send_response(code)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(body.encode())

            def do_GET(self):
                if self.path == "/healthz":
                    body = fake.health[0] if len(fake.health) == 1 else fake.health.pop(0)
                    return self._reply(200, body)
                if self.path.endswith("/envs"):
                    fake.calls.append(("GET", self.path, self.headers.get("Authorization"), ""))
                    if fake.unauth:
                        return self._reply(200, '{"message":"Unauthenticated."}')
                    if fake.hidden:
                        return self._reply(200, json.dumps([{"key": k, "is_shown_once": False} for k in fake.envs]))
                    return self._reply(200, json.dumps([{"key": k, "value": "" if k in fake.empty else "secret-value"} for k in fake.envs]))
                self._reply(404, "{}")

            def _record(self):
                n = int(self.headers.get("Content-Length") or 0)
                body = self.rfile.read(n).decode() if n else ""
                fake.calls.append((self.command, self.path, self.headers.get("Authorization"), body))
                self._reply(200, '{"message":"Unauthenticated."}' if fake.unauth else "{}")

            do_PATCH = _record
            do_POST = _record

            def log_message(self, *a):
                pass

        self.server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.base = f"http://127.0.0.1:{self.server.server_port}"

    def close(self):
        self.server.shutdown()


RD = "sha256:" + "1" * 64
SD = "sha256:" + "2" * 64


def run(cmd, fake, **env):
    e = dict(os.environ, ROBOT_SVC=SVC, ROBOT_HOST="portal-stream.example.pt", HEALTH_URL=fake.base + "/healthz",
             APP_NETWORK=APP_NET, REGISTRY="reg.example", TAG="prod-abc", COOLIFY_BASE=fake.base + "/api/v1",
             ROBOT_DIGEST=RD, SESSION_DIGEST=SD,
             COOLIFY_TOKEN="tok", SETTLE_SECONDS="0", PROBE_TRIES="2", PROBE_EVERY="0", IDLE_MAX="2",
             PORTAL_IDLE_MISS_PAUSE="0")
    e.update(env)
    return subprocess.run(["bash", SCRIPT, cmd], capture_output=True, text=True, timeout=120, env=e, cwd=ROOT)


# LF-100726: the robot reports buildFingerprint("prod-abc"), never the tag
UP = '{"ok":true,"sessions":0,"launcher":"up","version":"b-5b63b4260349e916"}'


class DeployPortalRobot(unittest.TestCase):
    def test_not_configured_is_a_warning_and_nothing_is_called(self):
        f = Fake([UP])
        for svc in ("", "$(COOLIFY_PROD_ROBOT_SVC_UUID)"):
            for cmd in ("wait", "deploy"):
                out = run(cmd, f, ROBOT_SVC=svc)
                self.assertEqual(out.returncode, 0, (svc, cmd, out.stderr))
                self.assertIn("##[warning]portal robot: no Coolify Service configured", out.stdout)
        f.close()
        self.assertEqual(f.calls, [])

    def test_deploy_sends_the_robot_only_compose_the_tag_and_a_restart_then_probes(self):
        f = Fake([UP])
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 0, out.stdout + out.stderr)
        self.assertIn("portal robot deployed at prod-abc", out.stdout)
        self.assertEqual([(c[0], c[1]) for c in f.calls], [
            ("GET", f"/api/v1/services/{SVC}/envs"),
            ("PATCH", f"/api/v1/services/{SVC}"),
            ("PATCH", f"/api/v1/services/{SVC}/envs"),
            ("POST", f"/api/v1/services/{SVC}/restart"),
        ])
        self.assertTrue(all(c[2] == "Bearer tok" for c in f.calls))
        compose = yaml.safe_load(base64.b64decode(json.loads(f.calls[1][3])["docker_compose_raw"]))
        self.assertEqual(sorted(compose["services"]), ["portal-egress", "portal-launcher", "portal-session-image", "portal-stream"])
        self.assertEqual(compose["services"]["portal-stream"]["networks"], ["default", APP_NET])
        self.assertEqual(compose["services"]["portal-stream"]["image"], "reg.example/outsmartis/lf-portal-robot:${IMAGE_TAG}@" + RD)
        self.assertEqual(compose["services"]["portal-session-image"]["image"], "reg.example/outsmartis/lf-portal-session:${IMAGE_TAG}@" + SD)
        self.assertEqual(json.loads(f.calls[2][3]), {"key": "IMAGE_TAG", "value": "prod-abc"})
        self.assertNotIn("secret-value", out.stdout + out.stderr)

    def test_images_without_their_digests_are_never_deployed_by_tag_alone(self):
        for env in ({"ROBOT_DIGEST": ""}, {"SESSION_DIGEST": ""}, {"ROBOT_DIGEST": "$(robotDigest)"}, {"SESSION_DIGEST": "prod-abc"}):
            f = Fake([UP])
            out = run("deploy", f, **env)
            f.close()
            self.assertEqual(out.returncode, 1, env)
            self.assertIn("is not an image digest", out.stdout, env)
            self.assertEqual(f.calls, [], env)

    def test_a_robot_that_does_not_come_up_healthy_fails_the_step(self):
        f = Fake(['{"ok":true,"sessions":0,"launcher":"down","version":"b-5b63b4260349e916"}'])
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("##[error]the app is deployed but the portal robot is not healthy", out.stdout)
        self.assertEqual(len(f.calls), 4)

    def test_an_open_session_holds_the_restart(self):
        f = Fake(['{"ok":true,"sessions":1,"launcher":"up","version":"prod-old"}', '{"ok":true,"sessions":0,"launcher":"up","version":"prod-old"}', UP])
        out = run("deploy", f, IDLE_MAX="60")
        f.close()
        self.assertEqual(out.returncode, 0, out.stdout)
        self.assertIn("1 portal session(s) open, waiting", out.stdout)

    def test_wait_only_waits(self):
        f = Fake(['{"ok":true,"sessions":1,"launcher":"up"}', UP])
        out = run("wait", f, IDLE_MAX="60")
        f.close()
        self.assertEqual(out.returncode, 0)
        self.assertIn("no portal session open", out.stdout)
        self.assertEqual(f.calls, [])

    def test_a_missing_setting_fails_before_any_call(self):
        for key, value in (("APP_NETWORK", ""), ("COOLIFY_TOKEN", ""), ("APP_NETWORK", "not-a-uuid")):
            f = Fake([UP])
            out = run("deploy", f, **{key: value})
            f.close()
            self.assertEqual(out.returncode, 1, (key, value))
            self.assertEqual(f.calls, [], (key, value))

    def test_a_service_id_that_is_not_a_coolify_uuid_fails(self):
        f = Fake([UP])
        out = run("deploy", f, ROBOT_SVC="robot; rm -rf /")
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertEqual(f.calls, [])


if __name__ == "__main__":
    unittest.main()


class ReviewFixes(unittest.TestCase):
    """Code review of PR 2 (LF-100614)."""

    def test_images_not_built_in_this_run_leave_the_robot_untouched(self):
        # Build_Prod_Robot failed: no registry output reaches the deploy job
        for registry in ("", "$(robotRegistry)"):
            f = Fake([UP])
            out = run("deploy", f, REGISTRY=registry)
            f.close()
            self.assertEqual(out.returncode, 0, out.stdout)
            self.assertIn("##[warning]portal robot: its images were not built in this run", out.stdout)
            self.assertEqual(f.calls, [], "the running robot is not touched")

    def test_a_refused_token_fails_before_any_change(self):
        f = Fake([UP], unauthenticated=True)
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("Coolify refused the token", out.stdout + out.stderr)
        self.assertEqual([c[0] for c in f.calls], ["GET"], "nothing patched or restarted")

    def test_a_robot_service_without_its_variables_fails_before_any_change(self):
        f = Fake([UP], envs=("IMAGE_TAG", "APP_URL"))
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("PORTAL_ROBOT_STREAM_SECRET", out.stdout)
        self.assertEqual([c[0] for c in f.calls], ["GET"])

    def test_the_old_robot_still_answering_is_not_a_deploy(self):
        f = Fake(['{"ok":true,"sessions":0,"launcher":"up","version":"prod-old"}'])
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("not healthy", out.stdout)

class Preflight(unittest.TestCase):
    """Validation of #976: everything the robot service needs is checked BEFORE the compose is sent."""

    def _only_read(self, f):
        self.assertEqual([c[0] for c in f.calls], ["GET"], "nothing patched or restarted")

    def test_an_empty_value_fails_before_any_change(self):
        # Coolify creates the variables a saved compose reads, empty
        for key in ("PORTAL_ROBOT_STREAM_SECRET", "APP_URL", "PORTAL_STREAM_MAX_SESSIONS"):
            f = Fake([UP], empty=(key,))
            out = run("deploy", f)
            f.close()
            self.assertEqual(out.returncode, 1, key)
            self.assertIn(key, out.stdout, key)
            self.assertNotIn("secret-value", out.stdout + out.stderr)
            self._only_read(f)

    def test_a_service_without_image_tag_fails_before_any_change(self):
        f = Fake([UP], envs=("PORTAL_ROBOT_STREAM_SECRET", "APP_URL", "PORTAL_STREAM_MAX_SESSIONS"))
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("IMAGE_TAG", out.stdout)
        self._only_read(f)

    def test_an_image_tag_with_any_value_is_enough(self):
        f = Fake([UP], empty=("IMAGE_TAG",))
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 0, out.stdout)

    def test_a_service_without_the_session_cap_fails_before_any_change(self):
        f = Fake([UP], envs=("PORTAL_ROBOT_STREAM_SECRET", "APP_URL", "IMAGE_TAG"))
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("PORTAL_STREAM_MAX_SESSIONS", out.stdout)
        self._only_read(f)

    def test_the_prod_probe_waits_long_enough_for_a_first_image_pull(self):
        # 30 tries x 10 s by default (the first deploy pulls the session image from the registry)
        script = open(SCRIPT, encoding="utf-8").read()
        self.assertIn('"${PROBE_TRIES:-30}"', script)


class TokenWithoutReadSensitive(unittest.TestCase):
    """Run 12604 (10/11): the prod pipeline token (abilities deploy/read/write) gets the env
    listing without `value`; the set secret read as empty and the robot was never deployed."""

    def test_hidden_values_deploy_with_a_warning(self):
        f = Fake([UP], hidden=True)
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 0, out.stdout)
        self.assertIn("##[warning]portal robot: the Coolify token cannot read variable values", out.stdout)
        self.assertEqual([c[0] for c in f.calls], ["GET", "PATCH", "PATCH", "POST"])
        # the probe cannot see an empty session cap: the compose sent must fall back to prod's 1
        body = json.loads(next(c[3] for c in f.calls if c[0] == "PATCH" and "docker_compose_raw" in c[3]))
        compose = base64.b64decode(body["docker_compose_raw"]).decode()
        self.assertIn("${PORTAL_STREAM_MAX_SESSIONS:-1}", compose)
        self.assertNotIn("${PORTAL_STREAM_MAX_SESSIONS:-3}", compose)

    def test_hidden_values_still_need_every_variable_to_exist(self):
        for envs in (("APP_URL", "IMAGE_TAG", "PORTAL_STREAM_MAX_SESSIONS"),
                     ("PORTAL_ROBOT_STREAM_SECRET", "APP_URL", "PORTAL_STREAM_MAX_SESSIONS")):
            f = Fake([UP], envs=envs, hidden=True)
            out = run("deploy", f)
            f.close()
            self.assertEqual(out.returncode, 1, envs)
            self.assertEqual([c[0] for c in f.calls], ["GET"], "nothing patched or restarted")

    def test_hidden_values_and_a_launcher_that_does_not_start_fail_the_step(self):
        # an empty/short PORTAL_STREAM_SECRET stops the launcher: the probe is the guard
        f = Fake(['{"ok":true,"sessions":0,"launcher":"down","version":"prod-abc"}'], hidden=True)
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertIn("##[error]the app is deployed but the portal robot is not healthy", out.stdout)

    def test_a_listing_with_values_is_still_checked_strictly(self):
        f = Fake([UP], empty=("PORTAL_ROBOT_STREAM_SECRET",))
        out = run("deploy", f)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertNotIn("cannot read variable values", out.stdout)
