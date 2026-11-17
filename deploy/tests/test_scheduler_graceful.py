"""LF-100592 — docker/scheduler-graceful.sh: on SIGTERM the scheduler waits for running tasks.

The wrapper is run for real, in its own session (setsid, as in the container where every
scheduler process shares one session), with a fake `php` first on PATH that records the
`schedule:interrupt` call, and a fake `schedule:work` that leaves an orphaned task behind
(like a `schedule:run` or a `->runInBackground()` task does when schedule:work dies).
"""
import os
import signal
import subprocess
import tempfile
import time
import unittest

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
WRAPPER = os.path.join(ROOT, "docker", "scheduler-graceful.sh")


class SchedulerGraceful(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.addCleanup(self.tmp.cleanup)
        d = self.tmp.name
        self.calls = os.path.join(d, "php-calls")
        self.done = os.path.join(d, "task-done")
        bindir = os.path.join(d, "bin")
        os.mkdir(bindir)
        php = os.path.join(bindir, "php")
        with open(php, "w") as f:
            f.write('#!/bin/sh\necho "$*" >> "%s"\n' % self.calls)
        os.chmod(php, 0o755)
        self.env = dict(os.environ, PATH=bindir + ":" + os.environ["PATH"])

    def start(self, work, grace=None):
        env = dict(self.env)
        if grace is not None:
            env["SCHEDULER_STOP_GRACE_SECONDS"] = str(grace)
        # Output to a file, not a pipe: a task left running past the grace keeps a pipe open.
        self.log = open(os.path.join(self.tmp.name, "out.log"), "w+")
        self.addCleanup(self.log.close)
        proc = subprocess.Popen(["setsid", WRAPPER, "sh", "-c", work], env=env,
                                stdout=self.log, stderr=subprocess.STDOUT)
        self.addCleanup(self.kill_session, proc)
        return proc

    def output(self):
        self.log.seek(0)
        return self.log.read()

    @staticmethod
    def kill_session(proc):
        try:
            os.killpg(proc.pid, signal.SIGKILL)  # setsid: the wrapper leads its own group
        except ProcessLookupError:
            pass
        proc.wait()

    def stop(self, proc, timeout):
        time.sleep(0.5)  # let the fake schedule:work start its task
        t0 = time.monotonic()
        proc.send_signal(signal.SIGTERM)
        proc.wait(timeout=timeout)
        return proc.returncode, time.monotonic() - t0, self.output()

    def test_waits_for_a_running_task_before_exiting(self):
        # schedule:work (exec sleep) leaves a 2 s task; the wrapper must outlive it.
        proc = self.start('(sleep 2; touch "%s") & exec sleep 300' % self.done)
        code, took, out = self.stop(proc, timeout=20)
        self.assertEqual(code, 0, out)
        self.assertTrue(os.path.exists(self.done), "the task was cut: " + out)
        self.assertGreaterEqual(took, 1.0, out)
        self.assertLess(took, 10, out)
        self.assertIn("all tasks finished", out)
        with open(self.calls) as f:
            self.assertIn("artisan schedule:interrupt --no-interaction", f.read())

    def test_gives_up_after_the_grace_period(self):
        proc = self.start("sleep 300 & exec sleep 300", grace=2)
        code, took, out = self.stop(proc, timeout=20)
        self.assertEqual(code, 0, out)
        self.assertGreaterEqual(took, 1.5, out)
        self.assertLess(took, 8, out)
        self.assertIn("still running after 2s", out)
        self.assertIn("sleep 300", out)

    def test_does_not_wait_for_its_own_parent_in_the_same_session(self):
        # In the container tini (PID 1) leads the session the wrapper runs in.
        d = self.tmp.name
        launcher = os.path.join(d, "init.sh")
        with open(launcher, "w") as f:
            f.write('#!/bin/bash\n"$@" &\nchild=$!\ntrap \'kill -TERM $child; wait $child; exit $?\' TERM\nwait $child\n')
        os.chmod(launcher, 0o755)
        self.log = open(os.path.join(d, "out.log"), "w+")
        self.addCleanup(self.log.close)
        proc = subprocess.Popen(["setsid", launcher, WRAPPER, "sh", "-c", "exec sleep 300"],
                                env=self.env, stdout=self.log, stderr=subprocess.STDOUT)
        self.addCleanup(self.kill_session, proc)
        code, took, out = self.stop(proc, timeout=20)
        self.assertEqual(code, 0, out)
        self.assertLess(took, 10, out)  # well under the 50 s grace (the box may be busy)
        self.assertIn("all tasks finished", out)

    def test_the_grace_counts_the_interrupt_and_is_capped_at_50(self):
        # A slow interrupt eats into the grace instead of adding to it (review t44): the whole
        # stop must end before Docker's 60 s stop_grace_period.
        with open(os.path.join(self.tmp.name, "bin", "php"), "w") as f:
            f.write("#!/bin/sh\nsleep 2\n")
        proc = self.start("sleep 300 & exec sleep 300", grace=3)
        code, took, out = self.stop(proc, timeout=20)
        self.assertEqual(code, 0, out)
        self.assertLess(took, 5.5, out)  # 3 s grace in total, not 2 s interrupt + 3 s
        self.assertIn("still running after 3s", out)

        proc = self.start("exec sleep 300", grace=999)
        _, _, out = self.stop(proc, timeout=20)
        self.assertIn("(max 50s)", out)

    def test_exits_at_once_when_nothing_is_running(self):
        proc = self.start("exec sleep 300")
        code, took, out = self.stop(proc, timeout=20)
        self.assertEqual(code, 0, out)
        self.assertLess(took, 10, out)  # well under the 50 s grace (the box may be busy)
        self.assertIn("all tasks finished", out)

    def test_a_failed_interrupt_still_waits(self):
        with open(os.path.join(self.tmp.name, "bin", "php"), "w") as f:
            f.write("#!/bin/sh\nexit 1\n")
        proc = self.start('(sleep 2; touch "%s") & exec sleep 300' % self.done)
        code, _, out = self.stop(proc, timeout=20)
        self.assertEqual(code, 0, out)
        self.assertIn("schedule:interrupt failed", out)
        self.assertTrue(os.path.exists(self.done), out)

    def test_passes_on_the_exit_status_when_the_scheduler_ends_by_itself(self):
        proc = self.start("exit 3")
        proc.wait(timeout=10)
        self.assertEqual(proc.returncode, 3, self.output())
        self.assertFalse(os.path.exists(self.calls), "no interrupt without a stop signal")


if __name__ == "__main__":
    unittest.main()
