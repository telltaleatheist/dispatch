"""Tests for bin/check-public (DSP-207). Run: python3 -m unittest discover tests/public"""
import os
import random
import shutil
import string
import subprocess
import tempfile
import unittest

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "bin", "check-public")


class CheckPublicTest(unittest.TestCase):
    """A repository of its own, with the script in bin/, so what is planted is all there is to find."""

    def setUp(self):
        self.repo = tempfile.mkdtemp()
        os.makedirs(os.path.join(self.repo, "bin"))
        shutil.copy(SCRIPT, os.path.join(self.repo, "bin", "check-public"))
        subprocess.run(["git", "init", "-q", self.repo], check=True)
        self.write("README.md", "# A project\n\nMail sam@example.org, or ssh git@github.com:o/r.git from 127.0.0.1.\n")

    def tearDown(self):
        shutil.rmtree(self.repo)

    def write(self, rel, text):
        path = os.path.join(self.repo, rel)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as fh:
            fh.write(text)

    def run_check(self):
        env = dict(os.environ, CHECK_PUBLIC_EXTRA_WORDS="plantedname,planted-host-2026")
        out = subprocess.run(["python3", os.path.join(self.repo, "bin", "check-public")], capture_output=True, text=True, env=env)
        return out.returncode, out.stdout + out.stderr

    def test_a_clean_tree_passes(self):
        code, out = self.run_check()
        self.assertEqual(0, code, out)
        self.assertIn("files clean", out)

    def test_a_planted_word_fails_wherever_it_is(self):
        for text in ("Ask Plantedname first.", "ssh plantedname-root", "/home/plantedname/web", "plantedname.com"):
            self.write("docs/x.md", text + "\n")
            code, out = self.run_check()
            self.assertEqual(1, code, text)
            self.assertIn('docs/x.md:1: the word "plantedname', out)
        self.write("docs/x.md", "plantednames and unplantedname are other words.\n")
        self.assertEqual(0, self.run_check()[0], "Only the whole word.")

    def test_a_windows_user_folder_from_the_owners_setup_fails(self):
        # DSP-220: put together here, so this file holds neither word.
        user, project = "tel" + "lt", "Call" + "Box"
        self.write("tests/s.ps1", f"'C:\\\\Users\\\\{user}\\\\Projects\\\\{project}'\n")
        code, out = self.run_check()
        self.assertEqual(1, code, out)
        self.assertIn(f'tests/s.ps1:1: the word "{user}"', out)
        self.assertIn(f'tests/s.ps1:1: the word "{project.lower()}"', out)
        self.write("tests/s.ps1", "'C:\\\\Users\\\\someone\\\\Projects\\\\App'\n")
        self.assertEqual(0, self.run_check()[0])

    def test_words_from_the_local_file_fail_and_the_file_must_be_ignored(self):
        self.write(".gitignore", "/.check-public-words\n")
        self.write(".check-public-words", "# my own words\nLocalPlace\n\nother-local-host\n")
        code, out = self.run_check()
        self.assertEqual(0, code, out)
        self.write("docs/l.md", "Deployed to localplace, then other-local-host.\n")
        code, out = self.run_check()
        self.assertEqual(1, code, out)
        self.assertIn('docs/l.md:1: the word "localplace"', out)
        self.assertIn('docs/l.md:1: the word "other-local-host"', out)
        self.write("docs/l.md", "Nothing here.\n")
        self.write(".gitignore", "\n")
        code, out = self.run_check()
        self.assertEqual(1, code, out)
        self.assertIn(".check-public-words isn't ignored by git", out)

    def test_a_word_made_of_hyphened_parts_is_found_inside_a_longer_name(self):
        self.write("docs/h.md", "Saved as data/planted-host-2026.json, and planted alone or host-2026 is fine.\n")
        code, out = self.run_check()
        self.assertEqual(1, code, out)
        self.assertIn('docs/h.md:1: the word "planted-host-2026"', out)
        self.assertEqual(1, out.count("the word"), "Only the whole joined word.")

    def test_an_email_outside_the_example_domains_fails(self):
        real = "someone" + "@" + "realmail.net"  # put together here, so this file holds no address
        self.write("src/a.php", f"<?php // sarah@other.example.org and kim@example.com are fine\n$to = '{real}';\n")
        code, out = self.run_check()
        self.assertEqual(1, code)
        self.assertIn("src/a.php:2: the email address " + real, out)
        self.assertNotIn("example", out.split("check-public:")[0])

    def test_a_pot_files_language_team_placeholder_passes_and_others_at_its_domain_fail(self):
        # DSP-209: every .pot header names gettext's placeholder team; another address at that domain is still found.
        self.write("languages/x.pot", '"Language-Team: LANGUAGE <LL@li.org>\\n"\n')
        code, out = self.run_check()
        self.assertEqual(0, code, out)
        other = "kim" + "@" + "li.org"
        self.write("languages/x.pot", f'"Last-Translator: Kim <{other}>\\n"\n')
        code, out = self.run_check()
        self.assertEqual(1, code)
        self.assertIn("languages/x.pot:1: the email address " + other, out)

    def test_a_real_ip_fails_and_documentation_ones_pass(self):
        self.write("docs/ip.md", "Test at 192.0.2.10, 203.0.113.5 and 127.0.0.1; 999.1.1.1 isn't an address.\n")
        self.assertEqual(0, self.run_check()[0])
        ip = ".".join(("164", "90", "12", "34"))  # put together here, so this file holds no address
        self.write("docs/ip.md", f"The server is {ip}.\n")
        code, out = self.run_check()
        self.assertEqual(1, code)
        self.assertIn("docs/ip.md:1: the IP address " + ip, out)

    def test_a_key_gitleaks_finds_fails(self):
        rng = random.Random(5)
        key = "ghp_" + "".join(rng.choice(string.ascii_letters + string.digits) for _ in range(36))  # made here, so this file holds none
        self.write("config.php", f"<?php\n$token = '{key}';\n")
        code, out = self.run_check()
        self.assertEqual(1, code, out)
        self.assertIn("gitleaks found a possible secret", out)
        self.assertNotIn(key, out, "Redacted.")


if __name__ == "__main__":
    unittest.main()
