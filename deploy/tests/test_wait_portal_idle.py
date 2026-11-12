"""LF-100689 — deploy/wait-portal-idle.sh against a fake /healthz.

Run: python3 -m unittest discover -s deploy/tests
"""
import hashlib
import http.server
import os
import subprocess
import threading
import time
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
SCRIPT = os.path.join(ROOT, "deploy", "wait-portal-idle.sh")


class FakeHealthz:
    """Answers each GET with the next body of `bodies` (the last one repeats)."""

    def __init__(self, bodies, status=200):
        self.bodies, self.status, self.hits = list(bodies), status, 0
        fake = self

        class Handler(http.server.BaseHTTPRequestHandler):
            def do_GET(self):
                body = fake.bodies[min(fake.hits, len(fake.bodies) - 1)]
                fake.hits += 1
                self.send_response(fake.status)
                self.send_header("Content-Type", "application/json")
                self.end_headers()
                self.wfile.write(body.encode())

            def log_message(self, *a):
                pass

        self.server = http.server.HTTPServer(("127.0.0.1", 0), Handler)
        threading.Thread(target=self.server.serve_forever, daemon=True).start()
        self.url = f"http://127.0.0.1:{self.server.server_port}/healthz"

    def close(self):
        self.server.shutdown()


def run(url, max_s="5", every="1"):
    t = time.monotonic()
    env = dict(os.environ, PORTAL_IDLE_MISS_PAUSE="1")
    out = subprocess.run(["bash", SCRIPT, url, max_s, every], capture_output=True, text=True, timeout=90, env=env)
    return out, time.monotonic() - t


class WaitPortalIdle(unittest.TestCase):
    def test_no_session_open_deploys_at_once(self):
        f = FakeHealthz(['{"ok":true,"sessions":0}'])
        out, took = run(f.url)
        f.close()
        self.assertEqual(out.returncode, 0)
        self.assertIn("no portal session open", out.stdout)
        self.assertEqual(f.hits, 1)
        self.assertLess(took, 3)

    def test_an_open_session_holds_the_deploy_until_it_ends(self):
        f = FakeHealthz(['{"ok":true,"sessions":1}', '{"ok":true,"sessions":1}', '{"ok":true,"sessions":0}'])
        out, took = run(f.url, max_s="30")
        f.close()
        self.assertEqual(out.returncode, 0)
        self.assertEqual(f.hits, 3)
        self.assertIn("1 portal session(s) open, waiting", out.stdout)
        self.assertIn("no portal session open", out.stdout)
        self.assertGreaterEqual(took, 2)

    def test_a_session_still_open_at_the_limit_warns_and_deploys(self):
        f = FakeHealthz(['{"ok":true,"sessions":2}'])
        out, took = run(f.url, max_s="2")
        f.close()
        self.assertEqual(out.returncode, 0)
        self.assertIn("##[warning]2 portal session(s) still open", out.stdout)
        self.assertLess(took, 10)

    def test_no_robot_answering_deploys_after_three_tries(self):
        # nothing listens on this port
        out, took = run("http://127.0.0.1:9/healthz")
        self.assertEqual(out.returncode, 0)
        self.assertIn("no robot serving", out.stdout)
        self.assertIn("(3 tries)", out.stdout)
        self.assertLess(took, 40)

    def test_a_page_that_is_not_the_robot_counts_as_no_robot(self):
        for body, status in (("404 page not found", 404), ('{"ok":false}', 200), ('{"ok":true,"sessions":"1"}', 200)):
            f = FakeHealthz([body], status=status)
            out, _ = run(f.url)
            f.close()
            self.assertEqual(out.returncode, 0, body)
            self.assertIn("no robot serving", out.stdout, body)
            self.assertEqual(f.hits, 3, body)

    def test_one_failed_request_during_a_live_session_does_not_cut_it(self):
        # a proxy blip between two answers that say a session is open
        f = FakeHealthz(['{"ok":true,"sessions":1}', "502 Bad Gateway", '{"ok":true,"sessions":1}', '{"ok":true,"sessions":0}'])
        out, _ = run(f.url, max_s="30")
        f.close()
        self.assertEqual(out.returncode, 0)
        self.assertNotIn("no robot serving", out.stdout)
        self.assertIn("no portal session open", out.stdout)
        self.assertEqual(f.hits, 4)


def probe(url, tries="3", every="0"):
    return subprocess.run(["bash", SCRIPT, "--probe", url, tries, every], capture_output=True, text=True, timeout=60)


class Probe(unittest.TestCase):
    """LF-100692: the post-deploy probe reads /healthz exactly like the wait does."""

    def test_a_valid_answer_is_healthy(self):
        for body in ('{"ok":true,"sessions":0}', '{"ok":true,"sessions":2,"launcher":"up"}'):
            f = FakeHealthz([body])
            out = probe(f.url)
            f.close()
            self.assertEqual(out.returncode, 0, body)
            self.assertIn("healthy", out.stdout, body)

    def test_a_launcher_reported_down_is_not_healthy(self):
        # LF-100699: the stream answers, but no session could start
        f = FakeHealthz(['{"ok":true,"sessions":0,"launcher":"down"}'])
        out = probe(f.url)
        f.close()
        self.assertEqual(out.returncode, 1)
        self.assertEqual(f.hits, 3)

    def test_what_the_wait_calls_no_robot_the_probe_calls_unhealthy(self):
        # the two readers used to disagree: a grep for "ok":true accepted a string session count
        for body, status in (('{"ok":true,"sessions":"1"}', 200), ('{"ok":false}', 200), ("404 page not found", 404)):
            f = FakeHealthz([body], status=status)
            p = probe(f.url)
            w, _ = run(f.url)
            f.close()
            self.assertEqual(p.returncode, 1, body)
            self.assertIn("no robot serving", w.stdout, body)

    def test_a_robot_that_comes_up_late_passes(self):
        f = FakeHealthz(["502 Bad Gateway", "502 Bad Gateway", '{"ok":true,"sessions":0,"launcher":"up"}'])
        out = probe(f.url, tries="5")
        f.close()
        self.assertEqual(out.returncode, 0)
        self.assertEqual(f.hits, 3)

    def test_the_dev_deploy_requires_the_launcher_to_be_reported_up(self):
        # review of PR 1: a stream that fell back to another launcher mode reports no launcher at all
        for body, expected in (('{"ok":true,"sessions":0}', 1), ('{"ok":true,"sessions":0,"launcher":"down"}', 1),
                               ('{"ok":true,"sessions":0,"launcher":"up"}', 0)):
            f = FakeHealthz([body])
            out = subprocess.run(["bash", SCRIPT, "--probe", f.url, "2", "0", "--require-launcher"],
                                 capture_output=True, text=True, timeout=60)
            f.close()
            self.assertEqual(out.returncode, expected, body)

    def test_nothing_listening_is_not_healthy(self):
        self.assertEqual(probe("http://127.0.0.1:9/healthz").returncode, 1)



def fingerprint(tag):
    """LF-100726: what the robot's /healthz reports for its tag (buildFingerprint in server.mjs)."""
    return "b-" + hashlib.sha256(("lf-portal-robot\n" + tag).encode()).hexdigest()[:16]


class ProbeVersion(unittest.TestCase):
    """Review of PR 2: the probe must see the NEW robot, not the old one still answering."""

    def test_the_fingerprint_matches_the_robots_test_vector(self):
        # the same vector as tools/portal-robot/test/launcher-service.test.mjs
        self.assertEqual(fingerprint("prod-abc"), "b-5b63b4260349e916")

    def test_the_expected_version_must_answer(self):
        new, old = fingerprint("prod-new"), fingerprint("prod-old")
        cases = ('{"ok":true,"sessions":0,"launcher":"up","version":"%s"}' % new, 0),
        cases += (('{"ok":true,"sessions":0,"launcher":"up","version":"%s"}' % old, 1),
                  # an old robot that still reports its raw tag is not the new one either
                  ('{"ok":true,"sessions":0,"launcher":"up","version":"prod-new"}', 1),
                  ('{"ok":true,"sessions":0,"launcher":"up"}', 1))
        for body, expected in cases:
            f = FakeHealthz([body])
            out = subprocess.run(["bash", SCRIPT, "--probe", f.url, "2", "0", "--require-launcher", "--expect-version", "prod-new"],
                                 capture_output=True, text=True, timeout=60)
            f.close()
            self.assertEqual(out.returncode, expected, body)

    def test_options_in_any_order(self):
        f = FakeHealthz(['{"ok":true,"sessions":0,"launcher":"up","version":"%s"}' % fingerprint("v1")])
        out = subprocess.run(["bash", SCRIPT, "--probe", f.url, "2", "0", "--expect-version", "v1", "--require-launcher"],
                             capture_output=True, text=True, timeout=60)
        f.close()
        self.assertEqual(out.returncode, 0, out.stdout)


if __name__ == "__main__":
    unittest.main()
