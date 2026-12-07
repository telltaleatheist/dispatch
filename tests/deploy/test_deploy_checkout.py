"""Tests for bin/deploy-checkout (DSP-219). Run: python3 -m unittest discover tests/deploy"""
import os
import shutil
import subprocess
import tempfile
import unittest

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "bin", "deploy-checkout")


def git(*args, cwd=None):
    return subprocess.run(["git", *args], cwd=cwd, check=True, capture_output=True, text=True).stdout.strip()


class DeployCheckout(unittest.TestCase):
    """A stand-in remote (a bare repo whose main has two commits, plus a side branch) and a clone of it holding the
    script, so nothing reaches a real remote."""

    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.remote = os.path.join(self.tmp, "remote.git")
        self.repo = os.path.join(self.tmp, "repo")
        git("init", "-q", "-b", "main", self.repo)
        git("config", "user.email", "t@example.org", cwd=self.repo)
        git("config", "user.name", "t", cwd=self.repo)
        self.write(self.repo, ".gitignore", "/dispatch/installers/.build/\n/bin/\n")
        self.write(self.repo, "dispatch/dispatch.php", "first\n")
        git("add", "-A", cwd=self.repo)
        git("commit", "-qm", "one", cwd=self.repo)
        self.first = git("rev-parse", "HEAD", cwd=self.repo)
        git("tag", "v1", cwd=self.repo)
        self.write(self.repo, "dispatch/dispatch.php", "second\n")
        git("commit", "-qam", "two", cwd=self.repo)
        self.second = git("rev-parse", "HEAD", cwd=self.repo)
        git("checkout", "-qb", "side", cwd=self.repo)
        self.write(self.repo, "dispatch/dispatch.php", "side\n")
        git("commit", "-qam", "side", cwd=self.repo)
        self.side = git("rev-parse", "HEAD", cwd=self.repo)
        git("clone", "-q", "--bare", self.repo, self.remote)
        git("remote", "add", "origin", self.remote, cwd=self.repo)
        git("checkout", "-q", "main", cwd=self.repo)
        os.makedirs(os.path.join(self.repo, "bin"))
        shutil.copy(SCRIPT, os.path.join(self.repo, "bin", "deploy-checkout"))
        self.checkout = os.path.join(self.tmp, "cache", "dispatch")

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def write(self, root, rel, text):
        path = os.path.join(root, rel)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as fh:
            fh.write(text)

    def run_at(self, ref):
        env = dict(os.environ, DISPATCH_DEPLOY_CHECKOUT=self.checkout)
        out = subprocess.run(["bash", os.path.join(self.repo, "bin", "deploy-checkout"), ref], capture_output=True, text=True, env=env)
        return out.returncode, out.stdout, out.stderr

    def code(self):
        with open(os.path.join(self.checkout, "dispatch", "dispatch.php")) as fh:
            return fh.read()

    def test_it_clones_on_first_use_then_moves_to_each_commit_or_tag(self):
        code, out, err = self.run_at("v1")
        self.assertEqual(0, code, err)
        self.assertEqual(self.checkout + "\n", out, "It prints the checkout's path, and only that.")
        self.assertEqual("first\n", self.code())
        self.assertEqual(self.first, git("rev-parse", "HEAD", cwd=self.checkout))
        code, out, err = self.run_at(self.second[:10])
        self.assertEqual(0, code, err)
        self.assertEqual("second\n", self.code())
        self.assertEqual(0, self.run_at("HEAD")[0])
        self.assertEqual(self.second, git("rev-parse", "HEAD", cwd=self.checkout))

    def test_only_a_commit_pushed_to_main_is_taken(self):
        code, _, err = self.run_at(self.side)
        self.assertEqual(1, code)
        self.assertIn("isn't on origin's main branch", err)
        self.write(self.repo, "dispatch/dispatch.php", "not pushed\n")
        git("commit", "-qam", "three", cwd=self.repo)
        code, _, err = self.run_at("HEAD")
        self.assertEqual(1, code)
        self.assertIn("isn't on origin's main branch", err)
        git("push", "-q", "origin", "main", cwd=self.repo)
        code, _, err = self.run_at("HEAD")
        self.assertEqual(0, code, err)
        self.assertEqual("not pushed\n", self.code(), "Once pushed, it goes.")
        code, _, err = self.run_at("no-such-tag")
        self.assertEqual(1, code)
        self.assertIn("isn't a commit or tag here", err)

    def test_a_changed_file_stops_it_and_ignored_builds_stay(self):
        self.assertEqual(0, self.run_at(self.first)[0])
        self.write(self.checkout, "dispatch/installers/.build/mac-installer", "a notarized build\n")
        code, _, err = self.run_at(self.second)
        self.assertEqual(0, code, err)
        with open(os.path.join(self.checkout, "dispatch/installers/.build/mac-installer")) as fh:
            self.assertEqual("a notarized build\n", fh.read(), "An ignored build stays between deploys.")
        self.write(self.checkout, "dispatch/dispatch.php", "edited by hand\n")
        code, _, err = self.run_at(self.first)
        self.assertEqual(1, code)
        self.assertIn("has changes of its own", err)
        self.assertEqual("edited by hand\n", self.code(), "Nothing in it is thrown away.")


if __name__ == "__main__":
    unittest.main()
