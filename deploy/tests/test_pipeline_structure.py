"""Validation of #976 (LF-100614): the prod pipeline's shape, read from azure-pipelines.yml.

Run: python3 -m unittest discover -s deploy/tests   (needs PyYAML)
"""
import os
import unittest

import yaml

ROOT = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))


def stages():
    with open(os.path.join(ROOT, "azure-pipelines.yml"), encoding="utf-8") as f:
        return {s["stage"]: s for s in yaml.safe_load(f)["stages"]}


class ProdPipeline(unittest.TestCase):
    def test_the_app_deploy_never_waits_for_the_robot_build(self):
        # dev-central down or busy must never hold a prod app deploy
        self.assertEqual(stages()["Deploy_Prod"]["dependsOn"], [])

    def test_the_robot_deploys_after_its_build_and_the_app_both_succeeded(self):
        st = stages()["Deploy_Prod_Robot"]
        self.assertEqual(sorted(st["dependsOn"]), ["Build_Prod_Robot", "Deploy_Prod"])
        cond = st["condition"].replace(" ", "")
        self.assertIn("succeeded('Build_Prod_Robot')", cond)
        self.assertIn("succeeded('Deploy_Prod')", cond)
        self.assertIn("eq(variables['Build.SourceBranch'],'refs/heads/main')", cond)

    def test_the_robot_stage_needs_no_second_approval_and_uses_the_protected_prod_group(self):
        st = stages()["Deploy_Prod_Robot"]
        groups = [v.get("group") for v in st["variables"] if isinstance(v, dict)]
        self.assertIn("LfProdSettings", groups)
        job = st["jobs"][0]
        self.assertNotIn("deployment", job, "a plain job: the lf-prod approval was given for the app in this run")
        self.assertIn("stageDependencies.Build_Prod_Robot.BuildPush_ProdRobot.outputs['robotImages.REGISTRY']",
                      job["variables"]["robotRegistry"])

    def test_the_robot_deploy_receives_the_digests_the_build_pushed(self):
        job = stages()["Deploy_Prod_Robot"]["jobs"][0]
        for var, out in (("robotDigest", "ROBOT_DIGEST"), ("sessionDigest", "SESSION_DIGEST")):
            self.assertIn(f"stageDependencies.Build_Prod_Robot.BuildPush_ProdRobot.outputs['robotImages.{out}']", job["variables"][var])
        params = job["steps"][-1]["parameters"]
        self.assertEqual(params["robotDigest"], "$(robotDigest)")
        self.assertEqual(params["sessionDigest"], "$(sessionDigest)")
        with open(os.path.join(ROOT, "deploy", "build-steps.yml"), encoding="utf-8") as f:
            build = f.read()
        self.assertIn("--metadata-file", build)
        self.assertIn("variable=ROBOT_DIGEST;isOutput=true", build)
        self.assertIn("variable=SESSION_DIGEST;isOutput=true", build)

    def test_the_app_stage_only_waits_for_sessions_and_never_deploys_the_robot(self):
        job = stages()["Deploy_Prod"]["jobs"][0]
        params = job["strategy"]["runOnce"]["deploy"]["steps"][-1]["parameters"]
        self.assertNotIn("robotRegistry", params)
        self.assertIn("robotSvcUuid", params)  # for the idle wait
        self.assertNotIn("variables", job)


if __name__ == "__main__":
    unittest.main()


class DevPipeline(unittest.TestCase):
    def test_only_the_dev_deploy_runs_latest_under_the_environment_lock(self):
        # LF-100592: a newer dev deploy cancels older waiting ones; prod keeps the default (sequential)
        st = stages()
        self.assertEqual(st["Deploy_Dev"].get("lockBehavior"), "runLatest")
        for name in ("Deploy_Prod", "Deploy_Prod_Robot", "Build_Dev"):
            self.assertNotIn("lockBehavior", st[name])
        with open(os.path.join(ROOT, "azure-pipelines.yml"), encoding="utf-8") as f:
            self.assertNotIn("lockBehavior", yaml.safe_load(f))
