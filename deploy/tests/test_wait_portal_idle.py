"""LF-100689 — deploy/wait-portal-idle.sh against a fake /healthz.

Run: python3 -m unittest discover -s deploy/tests
"""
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
    out = subprocess.run(["bash", SCRIPT, url, max_s, every], capture_output=True, text=True, timeout=60)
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

    def test_no_robot_answering_deploys_at_once(self):
        # nothing listens on this port
        out, took = run("http://127.0.0.1:9/healthz")
        self.assertEqual(out.returncode, 0)
        self.assertIn("no robot serving", out.stdout)
        self.assertLess(took, 12)

    def test_a_page_that_is_not_the_robot_counts_as_no_robot(self):
        for body, status in (("404 page not found", 404), ('{"ok":false}', 200), ('{"ok":true,"sessions":"1"}', 200)):
            f = FakeHealthz([body], status=status)
            out, _ = run(f.url)
            f.close()
            self.assertEqual(out.returncode, 0, body)
            self.assertIn("no robot serving", out.stdout, body)


if __name__ == "__main__":
    unittest.main()
