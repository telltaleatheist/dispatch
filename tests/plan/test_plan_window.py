"""Tests for clients/claude-code/bin/plan-window (DSP-157). Run on the Mac: python3 -m unittest discover tests/plan"""
import json
import os
import subprocess
import sys
import tempfile
import unittest

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "clients", "claude-code", "bin", "plan-window")


def call(mid, ts, model, inp=0, out=0, read=0, w5=0, w1=0, old=False):
    """One transcript line with a call's usage; old: the older shape, writes only as a total."""
    u = {"input_tokens": inp, "output_tokens": out, "cache_read_input_tokens": read}
    if old:
        u["cache_creation_input_tokens"] = w5
    else:
        u["cache_creation"] = {"ephemeral_5m_input_tokens": w5, "ephemeral_1h_input_tokens": w1}
    return json.dumps({"timestamp": ts, "message": {"id": mid, "model": model, "usage": u}}) + "\n"


class PlanWindow(unittest.TestCase):
    def setUp(self):
        self.home = tempfile.TemporaryDirectory()
        root = os.path.join(self.home.name, ".claude", "projects", "proj")
        os.makedirs(os.path.join(root, "session", "subagents"))
        with open(os.path.join(root, "session.jsonl"), "w") as f:
            f.write(call("m1", "2026-12-04T10:00:00Z", "claude-opus-5-5", 1_000_000, 100_000, 10_000_000, 200_000, 300_000))
            f.write(call("m1", "2026-12-04T10:00:00Z", "claude-opus-5-5", 1_000_000, 100_000, 10_000_000, 200_000, 300_000))  # the same call's next block
            f.write(call("m2", "2026-12-04T08:59:59Z", "claude-opus-5-5", 9_000_000))  # before the reset
            f.write(call("m3", "2026-12-04T11:00:00Z", "claude-haiku-5-5", 5_000, 1_000))
            f.write(call("m4", "2026-12-04T11:30:00Z", "<synthetic>"))  # no tokens: not a call
            f.write(call("m5", "2026-12-04T11:40:00Z", "claude-newmodel-6", 2_000))  # a model of no family known here
            f.write("not json, with \"usage\" in it\n")
        with open(os.path.join(root, "session", "subagents", "agent-1.jsonl"), "w") as f:
            f.write(call("m1", "2026-12-04T12:00:00Z", "claude-sonnet-5-5", 2_000_000, 0, 0, 1_000_000, old=True))  # same id, other file

    def tearDown(self):
        self.home.cleanup()

    def run_it(self, *args):
        env = dict(os.environ, HOME=self.home.name, USERPROFILE=self.home.name)
        return subprocess.run([sys.executable, SCRIPT, *args], env=env, capture_output=True, text=True, check=True).stdout

    def test_it_counts_each_call_once_by_family_and_prices_only_what_it_knows(self):
        w = json.loads(self.run_it("--json", "2026-12-04T09:00:00Z", "2026-12-04T13:00:00Z"))["windows"][0]
        self.assertEqual({"calls": 1, "input": 1_000_000, "output": 100_000, "read": 10_000_000, "write_5m": 200_000,
                          "write_1h": 300_000, "usd": 4 + 2 + 2 + 1 + 2.4}, w["families"]["opus"])
        self.assertEqual(4 + 2.5, w["families"]["sonnet"]["usd"], "A subagent's call, with writes in the older shape.")
        self.assertEqual({"haiku": {"calls": 1, "input": 5_000, "output": 1_000, "read": 0, "write_5m": 0, "write_1h": 0},
                          "claude-newmodel-6": {"calls": 1, "input": 2_000, "output": 0, "read": 0, "write_5m": 0, "write_1h": 0}},
                         w["unpriced"], "Haiku and an unknown model have no price here: listed apart, never priced as Opus.")
        self.assertEqual(round(11.4 + 6.5, 2), w["usd"])
        self.assertEqual(11_600_000 + 3_000_000 + 6_000 + 2_000, w["raw"])

    def test_a_window_counts_from_its_start_up_to_its_end(self):
        out = json.loads(self.run_it("--json", "2026-12-04T09:00:00Z", "2026-12-04T10:00:00Z", "2026-12-04T08:00:00Z", "2026-12-04T10:00:01Z"))
        self.assertEqual({}, out["windows"][0]["families"], "The end is left out.")
        self.assertEqual(10_000_000, out["windows"][1]["families"]["opus"]["input"], "The earlier start takes the call before the reset.")
        self.assertIn("opus", out["prices"])

    def test_the_text_says_what_has_no_price(self):
        text = self.run_it("2026-12-04T09:00:00Z", "2026-12-04T13:00:00Z")
        self.assertIn("haiku: calls 1", text)
        self.assertIn("no price here", text)
        self.assertIn("total usd 17.90", text)


if __name__ == "__main__":
    unittest.main()
