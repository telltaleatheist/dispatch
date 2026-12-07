"""Tests for bin/server-files and the settings file it shares with bin/deploy (DSP-219).
Run: python3 -m unittest discover tests/deploy"""
import os
import shutil
import stat
import subprocess
import tempfile
import unittest

ROOT = os.path.join(os.path.dirname(__file__), "..", "..")
SCRIPT = os.path.join(ROOT, "bin", "server-files")

SETTINGS = {
    "DISPATCH_SITE_ROOT": "/srv/tracker/public",
    "DISPATCH_USER": "tracker",
    "DISPATCH_BACKUPS": "/srv/tracker/backups",
    "DISPATCH_BACKUP_SCRIPT": "/srv/tracker/bin/dispatch-db-backup",
    "DISPATCH_ACCESS_LOG": "/var/log/nginx/tracker.log",
}


class ServerFiles(unittest.TestCase):

    def setUp(self):
        self.tmp = tempfile.mkdtemp()
        self.out = os.path.join(self.tmp, "out")
        self.env_file = os.path.join(self.tmp, "deploy.env")

    def tearDown(self):
        shutil.rmtree(self.tmp)

    def run_it(self, settings, file_text=None, out=None):
        """Runs it with only these settings: a settings file of the test's own (or none), and none from the caller."""
        env = {k: v for k, v in os.environ.items() if not k.startswith("DISPATCH_")}
        env.update(settings)
        env["DISPATCH_DEPLOY_ENV"] = self.env_file
        if file_text is not None:
            with open(self.env_file, "w") as fh:
                fh.write(file_text)
        run = subprocess.run(["bash", SCRIPT, out or self.out], capture_output=True, text=True, env=env)
        return run.returncode, run.stdout + run.stderr

    def read(self, rel):
        with open(os.path.join(self.out, rel)) as fh:
            return fh.read()

    def test_every_file_is_filled_in_for_the_site(self):
        code, out = self.run_it(SETTINGS)
        self.assertEqual(0, code, out)
        for rel in ("site-root/robots.txt", "site-root/.htaccess", "nginx/hardening.conf",
                    "fail2ban/jail.d/wordpress-dispatch.local", "fail2ban/filter.d/dispatch-wordpress.conf",
                    "cron.d/dispatch", "bin/dispatch-db-backup"):
            self.assertNotIn("{{", self.read(rel), rel)
        cron = self.read("cron.d/dispatch")
        self.assertIn("*/5 * * * * tracker cd /srv/tracker/public && /usr/local/bin/wp cron event run --due-now", cron)
        self.assertIn("20 3 * * * tracker /srv/tracker/bin/dispatch-db-backup /srv/tracker/public /srv/tracker/backups ||", cron)
        jail = self.read("fail2ban/jail.d/wordpress-dispatch.local")
        self.assertIn("filter   = dispatch-wordpress\n", jail)
        self.assertIn('action   = iptables-multiport[name=dispatch, port="http,https"]\n', jail)
        self.assertIn("logpath  = /var/log/nginx/tracker.log\n", jail)
        self.assertIn("ignoreip = 127.0.0.1/8 ::1\n", jail)
        self.assertTrue(os.stat(os.path.join(self.out, "bin/dispatch-db-backup")).st_mode & stat.S_IXUSR)
        self.assertFalse(os.stat(os.path.join(self.out, "cron.d/dispatch")).st_mode & stat.S_IXUSR)

    def test_the_settings_file_is_read_and_the_environment_wins(self):
        text = "\n".join(f"{k}={v}" for k, v in SETTINGS.items())
        text += '\n# a note\n\nDISPATCH_USER="from-file"\nDISPATCH_FAIL2BAN_ACTION=\'hestia[name=WEB]\'\nDISPATCH_WP=$HOME/wp\n'
        code, out = self.run_it({"DISPATCH_USER": "from-env"}, text)
        self.assertEqual(0, code, out)
        cron = self.read("cron.d/dispatch")
        self.assertIn("* from-env cd /srv/tracker/public && $HOME/wp cron", cron, "Nothing in the file is expanded.")
        self.assertIn("action   = hestia[name=WEB]\n", self.read("fail2ban/jail.d/wordpress-dispatch.local"))

    def test_a_line_that_isnt_a_setting_stops_it(self):
        code, out = self.run_it({}, "DISPATCH_USER=x\n$(touch pwned)\n")
        self.assertEqual(2, code)
        self.assertIn("not a DISPATCH_NAME=value line: $(touch pwned)", out)
        self.assertFalse(os.path.exists(self.out))

    def test_a_missing_setting_or_a_used_folder_stops_it(self):
        settings = dict(SETTINGS)
        del settings["DISPATCH_ACCESS_LOG"]
        code, out = self.run_it(settings)
        self.assertEqual(2, code)
        self.assertIn("Set DISPATCH_ACCESS_LOG in deploy.env", out)
        os.makedirs(self.out)
        with open(os.path.join(self.out, "x"), "w") as fh:
            fh.write("x")
        code, out = self.run_it(SETTINGS)
        self.assertEqual(2, code)
        self.assertIn("isn't empty", out)


class DeploySettings(unittest.TestCase):
    """bin/deploy stops on a missing or bad setting before it checks anything out or reaches a server."""

    def run_deploy(self, settings):
        env = {k: v for k, v in os.environ.items() if not k.startswith("DISPATCH_")}
        env.update(settings, DISPATCH_DEPLOY_ENV="/nonexistent/deploy.env", DISPATCH_DEPLOY_CHECKOUT="/nonexistent/checkout")
        run = subprocess.run(["bash", os.path.join(ROOT, "bin", "deploy")], capture_output=True, text=True, env=env)
        return run.returncode, run.stdout + run.stderr

    def test_each_needed_setting_is_asked_for(self):
        full = {"DISPATCH_DOMAIN": "tracker.example.org", "DISPATCH_SSH": "tracker", "DISPATCH_SITE_ROOT": "/srv/t"}
        for name in full:
            settings = {k: v for k, v in full.items() if k != name}
            code, out = self.run_deploy(settings)
            self.assertEqual(2, code, out)
            self.assertIn(f"Set {name} in deploy.env", out)
        code, out = self.run_deploy(dict(full, DISPATCH_DOMAIN="tracker.example.org/x; rm"))
        self.assertEqual(2, code, out)
        self.assertIn("DISPATCH_DOMAIN must be a plain domain", out)
        code, out = self.run_deploy(dict(full, DISPATCH_INSTALLERS="windows linux"))
        self.assertEqual(2, code, out)
        self.assertIn("DISPATCH_INSTALLERS takes windows and mac (got: 'linux')", out)
        self.assertFalse(os.path.exists("/nonexistent/checkout"))


if __name__ == "__main__":
    unittest.main()
