"""Tests for clients/claude-code/hooks/install-settings.py (what clients/claude-code/bin/install-hook runs). Run on the Mac: python3 -m unittest discover tests/hook"""
import json
import os
import subprocess
import sys
import tempfile
import unittest

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "clients", "claude-code", "hooks", "install-settings.py")


class InstallSettingsTest(unittest.TestCase):
    def setUp(self):
        self.home = tempfile.mkdtemp()
        self.settings = os.path.join(self.home, ".claude", "settings.json")
        os.makedirs(os.path.dirname(self.settings))
        self.theirs = {"matcher": "Edit", "hooks": [{"type": "command", "command": "lint"}]}
        self.put({"model": "opus", "hooks": {"PostToolUse": [self.theirs], "SessionStart": [self.theirs]}})

    def put(self, data):
        with open(self.settings, "w") as f:
            json.dump(data, f)

    def get(self):
        with open(self.settings) as f:
            return json.load(f)

    def run_it(self, *args):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home)
        r = subprocess.run([sys.executable, SCRIPT, *args], env=env, capture_output=True, text=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout.strip()

    def ours(self, event):
        return [g for g in self.get()["hooks"].get(event, []) if "dispatch-tokens.py" in json.dumps(g)]

    def test_the_hook_goes_in_after_check_ins_and_around_compaction(self):
        self.assertEqual("installed", self.run_it())
        hooks = self.get()["hooks"]
        self.assertEqual("mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit", self.ours("PostToolUse")[0]["matcher"])
        self.assertNotIn("matcher", self.ours("PreCompact")[0], "PreCompact runs for manual and auto compaction.")
        self.assertEqual("startup|resume|clear|compact", self.ours("SessionStart")[0]["matcher"], "Every session start but a fork.")
        self.assertEqual("mcp__(dsp|dispatch)__.*|Write|Edit", self.ours("PreToolUse")[0]["matcher"], "Before every Dispatch call: the session's name (DSP-101); and every Write and Edit: a project's CLAUDE.md asks first (DSP-171).")
        self.assertNotIn("matcher", self.ours("SessionEnd")[0], "Every session end: the hook sends nothing unless the project keeps transcripts.")
        self.assertEqual(self.theirs, hooks["PostToolUse"][0], "Their own hooks stay first and unchanged.")
        self.assertEqual(self.theirs, hooks["SessionStart"][0])
        self.assertEqual("opus", self.get()["model"])
        self.assertEqual("already installed", self.run_it())

    def test_rest_check_ins_are_measured_only_when_asked_and_a_reinstall_keeps_the_choice(self):
        base = "mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit"
        self.run_it()
        self.assertEqual(base, self.ours("PostToolUse")[0]["matcher"], "Off by default: Bash calls don't start the hook (DSP-47).")
        self.assertEqual("installed", self.run_it("--rest"))
        self.assertEqual([base + "|Bash"], [g["matcher"] for g in self.ours("PostToolUse")])
        self.assertEqual(["mcp__(dsp|dispatch)__.*|Write|Edit", "startup|resume|clear|compact"], [self.ours(e)[0]["matcher"] for e in ("PreToolUse", "SessionStart")], "Only PostToolUse changes.")
        self.assertEqual("already installed", self.run_it(), "A reinstall keeps it on.")
        self.assertEqual("installed", self.run_it("--no-rest"))
        self.assertEqual([base], [g["matcher"] for g in self.ours("PostToolUse")])
        self.assertEqual("already installed", self.run_it(), "And keeps it off.")

    def test_an_install_from_before_dsp_moves_to_matchers_taking_both_names_and_keeps_rest(self):
        self.run_it("--rest")
        data = self.get()
        data["hooks"]["PostToolUse"] = [g if "dispatch-tokens.py" not in json.dumps(g) else dict(g, matcher="mcp__dispatch__check_(out|out_next|in)|Write|Edit|Bash")
                                        for g in data["hooks"]["PostToolUse"]]
        data["hooks"]["PreToolUse"] = [dict(g, matcher="mcp__dispatch__.*") for g in data["hooks"]["PreToolUse"]]
        self.put(data)
        self.assertEqual("installed", self.run_it())
        self.assertEqual(["mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit|Bash"], [g["matcher"] for g in self.ours("PostToolUse")], "Still measuring REST check-ins (DSP-47).")
        self.assertEqual(["mcp__(dsp|dispatch)__.*|Write|Edit"], [g["matcher"] for g in self.ours("PreToolUse")])

    def test_an_install_from_before_dsp_171_gets_write_and_edit_before_tools(self):
        self.run_it()
        data = self.get()
        data["hooks"]["PreToolUse"] = [g if "dispatch-tokens.py" not in json.dumps(g) else dict(g, matcher="mcp__(dsp|dispatch)__.*")
                                       for g in data["hooks"]["PreToolUse"]]
        self.put(data)
        self.assertEqual("installed", self.run_it())
        self.assertEqual(["mcp__(dsp|dispatch)__.*|Write|Edit"], [g["matcher"] for g in self.ours("PreToolUse")])

    def test_an_older_install_gets_the_compaction_entries(self):
        self.run_it()
        data = self.get()
        del data["hooks"]["PreCompact"]
        del data["hooks"]["SessionEnd"]
        data["hooks"]["SessionStart"] = [self.theirs]
        self.put(data)
        self.assertEqual("installed", self.run_it())
        self.assertEqual(1, len(self.ours("PreCompact")))
        self.assertEqual(1, len(self.ours("SessionStart")))
        self.assertEqual(1, len(self.ours("SessionEnd")))
        self.assertEqual(1, len(self.ours("PostToolUse")), "The token hook's entry is not doubled.")

    def test_remove_takes_out_every_entry_and_only_ours(self):
        self.run_it()
        self.assertEqual("removed", self.run_it("--remove"))
        hooks = self.get()["hooks"]
        self.assertEqual([self.theirs], hooks["PostToolUse"])
        self.assertEqual([self.theirs], hooks["SessionStart"])
        self.assertNotIn("PreCompact", hooks, "A list only ours was in goes too: the file is as it was.")
        self.assertNotIn("SessionEnd", hooks)
        self.assertNotIn("PreToolUse", hooks)
        self.assertEqual("not installed", self.run_it("--remove"))


if __name__ == "__main__":
    unittest.main()
