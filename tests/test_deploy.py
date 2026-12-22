"""Автономные проверки деплоя. Docker и доступ к серверу не нужны."""

import subprocess
import sys
import tempfile
import unittest
from contextlib import redirect_stdout
from io import StringIO
from pathlib import Path
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "docker"))
import deploy


class ProductionTest(unittest.TestCase):
    def setUp(self):
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        self.root = Path(directory.name)
        self.live = self.root / "compose.yaml"
        self.live.write_text("previous")
        self.next = self.root / "candidate.yaml"
        self.next.write_text("candidate")
        self.sha = "a" * 40
        # Expected rollback messages in these tests must not be mistaken for a failed release.
        quiet = redirect_stdout(StringIO())
        quiet.__enter__()
        self.addCleanup(quiet.__exit__, None, None, None)

    def test_only_desktop_is_used(self):
        with patch("deploy.subprocess.Popen") as run:
            process = run.return_value.__enter__.return_value
            process.communicate.return_value = (b"ready\n", None)
            process.returncode = 0
            self.assertEqual("ready", deploy.docker("ps"))
        self.assertEqual(["docker", "--context", "desktop-linux", "ps"], run.call_args.args[0])
        self.assertGreater(process.communicate.call_args.kwargs["timeout"], 0)

    def test_timeout_stops_the_cli_and_its_plugin(self):
        with patch("deploy.subprocess.Popen") as run, patch("deploy.os.killpg") as kill:
            proc = run.return_value.__enter__.return_value
            proc.communicate.side_effect = subprocess.TimeoutExpired("docker", 4)
            with self.assertRaises(subprocess.TimeoutExpired):
                deploy.docker("ps", timeout=4)
        self.assertTrue(run.call_args.kwargs["start_new_session"])
        kill.assert_called_once_with(proc.pid, deploy.signal.SIGKILL)

    def test_abort_if_database_volume_is_wrong(self):
        with patch("deploy.docker", return_value="other_volume"):
            with self.assertRaises(RuntimeError):
                deploy.check_database()

    def test_runner_uses_only_the_private_runtime_config(self):
        template = (deploy.ROOT / "docker/compose.runtime.yml").read_text()
        self.assertIn("env_file: ./bot.env", template)
        self.assertNotIn("/Desktop/", template)
        self.assertNotIn(".:/var/www/html", template)

    def test_abort_if_application_connects_to_another_cluster(self):
        with patch("deploy.docker", return_value="7234567890123456789"):
            deploy.verify_cluster("cluster_id\n 7234567890123456789\n")
            with self.assertRaises(RuntimeError):
                deploy.verify_cluster("cluster_id\n 8234567890123456789\n")

    @patch("deploy.switch")
    @patch("deploy.backup")
    @patch("deploy.check_database")
    @patch("deploy.prepare")
    def test_preflight_cannot_stop_the_bot(self, prepare, check_database, backup, switch):
        runtime = self.root / "runtime"
        runtime.mkdir()
        (runtime / "compose.yaml").write_text("active")
        (runtime / "bot.env").touch()
        with patch("deploy.STATE", self.root):
            deploy.deploy(self.sha, check_only=True)
            prepare.side_effect = RuntimeError("Bad candidate")
            with self.assertRaises(RuntimeError):
                deploy.deploy(self.sha, check_only=False)
        backup.assert_not_called()
        switch.assert_not_called()
        self.assertEqual("active", (runtime / "compose.yaml").read_text())

    @patch("deploy.compose")
    @patch("deploy.docker")
    def test_commit_only_after_both_containers_match(self, docker, compose):
        docker.return_value = self.sha
        deploy.switch(self.live, self.next, self.sha)
        self.assertEqual("candidate", self.live.read_text())
        self.assertEqual("previous", (self.root / "previous.yaml").read_text())
        self.assertEqual((self.live, "stop"), compose.call_args_list[0].args[:2])
        self.assertIn("supervisor", compose.call_args_list[0].args)
        self.assertEqual((self.next, "up"), compose.call_args_list[1].args[:2])
        self.assertIn("--wait", compose.call_args_list[1].args)
        self.assertEqual(2, docker.call_count)

    @patch("deploy.compose")
    @patch("deploy.docker")
    def test_roll_back_on_wrong_worker_version(self, docker, compose):
        docker.side_effect = [self.sha, "stale"]
        with self.assertRaises(RuntimeError):
            deploy.switch(self.live, self.next, self.sha)
        self.assertEqual("previous", self.live.read_text())
        self.assertEqual((self.live, "up"), compose.call_args.args[:2])

    @patch("deploy.compose")
    def test_roll_back_on_health_timeout(self, compose):
        compose.side_effect = [None, subprocess.TimeoutExpired("compose", 180), None]
        with self.assertRaises(subprocess.TimeoutExpired):
            deploy.switch(self.live, self.next, self.sha)
        self.assertEqual("previous", self.live.read_text())
        self.assertEqual((self.live, "up"), compose.call_args.args[:2])


if __name__ == "__main__":
    unittest.main()
