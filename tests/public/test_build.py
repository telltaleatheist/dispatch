"""Tests for bin/build (DSP-210). Run: python3 -m unittest discover tests/public"""
import os
import shutil
import subprocess
import tempfile
import unittest
import zipfile

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "bin", "build")


class BuildTest(unittest.TestCase):
    """A repository of its own, with the script in bin/ and a small plugin and theme, so the zips hold only what's here."""

    def setUp(self):
        self.repo = tempfile.mkdtemp()
        os.makedirs(os.path.join(self.repo, "bin"))
        shutil.copy(SCRIPT, os.path.join(self.repo, "bin", "build"))
        subprocess.run(["git", "init", "-q", self.repo], check=True)
        self.write("dispatch/dispatch.php", "<?php\n/**\n * Plugin Name: Dispatch\n * Version: 1.2.3\n */\nconst VERSION = '1.2.3';\n")
        self.write("dispatch/readme.txt", "=== Dispatch ===\nStable tag: 1.2.3\n")
        self.write("dispatch/src/A.php", "<?php // a class\n")
        self.write("clients/skill/SKILL.md", "the skill\n")
        os.makedirs(os.path.join(self.repo, "dispatch/installers/.payload"))
        os.symlink("../../../clients/skill/SKILL.md", os.path.join(self.repo, "dispatch/installers/.payload/SKILL.md"))
        self.write("dispatch-theme/style.css", "/*\nTheme Name: Dispatch\nVersion: 0.9.0\n*/\n")
        self.write("tests/test-a.php", "<?php // a test\n")
        subprocess.run(["git", "-C", self.repo, "add", "-A"], check=True)

    def tearDown(self):
        shutil.rmtree(self.repo)

    def write(self, rel, text):
        path = os.path.join(self.repo, rel)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as fh:
            fh.write(text)

    def build(self, *args):
        out = subprocess.run(["bash", os.path.join(self.repo, "bin", "build"), *args], capture_output=True, text=True)
        return out.returncode, out.stdout + out.stderr

    def names(self, zip_name):
        with zipfile.ZipFile(os.path.join(self.repo, "dist", zip_name)) as z:
            return sorted(z.namelist()), z

    def test_each_zip_has_its_folder_at_the_top_with_only_what_git_has(self):
        self.write("dispatch/installers/.build/windows-installer", "a built program, not tracked\n")
        self.write("dispatch/notes.txt", "a file git doesn't have\n")
        code, out = self.build()
        self.assertEqual(0, code, out)
        names, _ = self.names("dispatch-1.2.3.zip")
        self.assertEqual(["dispatch/dispatch.php", "dispatch/installers/.payload/SKILL.md", "dispatch/readme.txt", "dispatch/src/A.php"], names)
        theme, _ = self.names("dispatch-theme-0.9.0.zip")
        self.assertEqual(["dispatch-theme/style.css"], theme)

    def test_a_link_goes_in_as_the_file_it_points_to(self):
        self.assertEqual(0, self.build()[0])
        with zipfile.ZipFile(os.path.join(self.repo, "dist", "dispatch-1.2.3.zip")) as z:
            self.assertEqual(b"the skill\n", z.read("dispatch/installers/.payload/SKILL.md"))

    def test_check_prints_the_version_and_disagreeing_versions_stop_the_build(self):
        self.assertEqual((0, "1.2.3\n"), self.build("--check"))
        self.write("dispatch/readme.txt", "=== Dispatch ===\nStable tag: 1.2.2\n")
        code, out = self.build()
        self.assertEqual(1, code)
        self.assertIn("header 1.2.3, VERSION 1.2.3, readme Stable tag 1.2.2", out)
        self.assertFalse(os.path.exists(os.path.join(self.repo, "dist", "dispatch-1.2.3.zip")), "Nothing is built.")


if __name__ == "__main__":
    unittest.main()
