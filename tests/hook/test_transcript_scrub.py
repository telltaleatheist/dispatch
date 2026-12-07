"""A project's transcripts (DSP-107): what is sent is condensed to what was said and scrubbed of secrets first, on
this machine. The secrets below are made up and built by joining parts, so no real-looking token sits in the repo."""
import importlib.util
import json
import os
import tempfile
import unittest

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "clients", "claude-code", "hooks", "dispatch-tokens.py")
spec = importlib.util.spec_from_file_location("dispatch_tokens", SCRIPT)
hook = importlib.util.module_from_spec(spec)
spec.loader.exec_module(hook)

A = "Q7xw2Lp9" * 5  # 40 made-up characters


class ScrubTest(unittest.TestCase):

    def scrubbed(self, text, own=()):
        out, count, left = hook.scrub(text, own)
        return out, count, left

    def test_each_kind_of_secret_is_replaced(self):
        cases = {
            "an Anthropic key": "export X=" + "sk-" + "ant-" + "api03-" + A,
            "a GitHub token": "remote https://" + "gh" + "p_" + A + "@github.com",
            "a fine-grained GitHub token": "github" + "_pat_" + A,
            "a Slack token": "xo" + "xb-" + "1234-" + A,
            "an AWS key": "AK" + "IA" + "ABCDEFGHIJKLMNOP",
            "a JWT": "ey" + "J" + A + ".ey" + "J" + A + "." + A,
            "an Authorization header": "Authorization: Bearer " + A,
            "an Authorization header with no scheme": '{"headers": {"authorization": "' + A + '"}}',
            "a Dispatch key in a Basic header": "curl -H 'Authorization: Basic " + "b3dlbjphYmNkIGVmZ2g=" + A + "'",
            "a Basic header": "curl -H 'Authorization: Basic " + A + "'",
            "a password in a URL": "mysql://omar:" + "hunter2x" + "@db.local/x",
            "a password assignment": 'password = "' + "c0rrect-h0rse" + '"',
            "a key in JSON": '{"api_key": "' + A + '"}',
            "a signing key in the environment": "SHOP_SIGNING_KEY=" + A,
            "a private key": "-----BEGIN OPENSSH " + "PRIVATE KEY-----\n" + A + "\n-----END OPENSSH " + "PRIVATE KEY-----",
        }
        for what, text in cases.items():
            out, count, left = self.scrubbed("before " + text + " after")
            self.assertIn("[secret]", out, what)
            self.assertNotIn(A, out, what)
            self.assertNotIn("hunter2x", out, what)
            self.assertNotIn("c0rrect-h0rse", out, what)
            self.assertGreaterEqual(count, 1, what)
            self.assertFalse(left, what)
            self.assertTrue(out.startswith("before ") and out.endswith(" after") or "PRIVATE" in text, f"{what}: only the secret goes: {out}")

    def test_this_machine_s_own_key_goes_however_it_is_written(self):
        own = "dsp_" + A
        out, count, _ = self.scrubbed(f"echo {own} | base64; key is {own}", own=[own, "Basic " + own[::-1]])
        self.assertEqual("echo [secret] | base64; key is [secret]", out)
        self.assertEqual(2, count)

    def test_a_private_key_with_no_end_is_cut_not_the_rest_of_the_transcript(self):
        text = "-----BEGIN RSA " + "PRIVATE KEY-----\n" + A + "\n" + "x" * 5000 + "\nthe end of the session"
        out, _, _ = self.scrubbed(text)
        self.assertNotIn(A, out)
        self.assertTrue(out.endswith("the end of the session"))

    def test_what_isn_t_a_secret_is_kept(self):
        text = ("git commit 52a6942 then 035b80c0a1b2c3d4e5f6a7b8c9d0e1f2a3b4c5d6; the token budget is 35,000 bytes; "
                "Omar said keep the github_pat_ prefix out of commits; ask for the password, never type it")
        out, count, left = self.scrubbed(text)
        self.assertEqual((text, 0, False), (out, count, left))

    def test_a_secret_it_cant_place_refuses_the_upload(self):
        short = "gh" + "p_" + "abcdefghijklmnopqrstu"  # too short for the token pattern, but a token's start
        self.assertTrue(self.scrubbed("token " + short)[2])
        self.assertTrue(self.scrubbed("sk-" + "ant-" + "abcdefghijklmn")[2])


class CondenseTest(unittest.TestCase):

    def test_it_keeps_what_was_said_and_the_start_of_each_tool_call(self):
        lines = [
            {"type": "user", "timestamp": "2026-12-01T10:00:00.123Z", "message": {"content": "Fix the build."}},
            {"type": "user", "isMeta": True, "message": {"content": "<system stuff>"}},
            {"type": "assistant", "timestamp": "2026-12-01T10:00:05Z", "message": {"content": [
                {"type": "thinking", "thinking": "private reasoning"},
                {"type": "text", "text": "Running the tests."},
                {"type": "tool_use", "name": "Bash", "input": {"command": "bin/test " + "x" * 1000}}]}},
            {"type": "user", "timestamp": "2026-12-01T10:01:00Z", "message": {"content": [
                {"type": "tool_result", "content": [{"type": "text", "text": "OK " + "y" * 1000}, {"type": "image", "source": {"data": "iVBOR" * 100}}]}]}},
            {"type": "system", "message": {"content": "hook output"}},
        ]
        d = tempfile.mkdtemp()
        path = os.path.join(d, "s.jsonl")
        with open(path, "w") as f:
            f.write("\n".join(json.dumps(x) for x in lines) + "\nnot json\n")
        out = hook.condensed(path)
        self.assertEqual([
            "[2026-12-01T10:00:00] user: Fix the build.",
            "[2026-12-01T10:00:05] assistant: Running the tests.",
        ], out.split("\n")[:2])
        tool, result = out.split("\n")[2:]
        self.assertTrue(tool.startswith('[2026-12-01T10:00:05] tool Bash: {"command": "bin/test xxx'))
        self.assertEqual(len("[2026-12-01T10:00:05] tool Bash: ") + hook.TOOL_INPUT_CHARS, len(tool))
        self.assertEqual("[2026-12-01T10:01:00] result: OK " + "y" * (hook.TOOL_RESULT_CHARS - 3), result)
        for gone in ("private reasoning", "system stuff", "hook output", "iVBOR"):
            self.assertNotIn(gone, out)
        self.assertEqual("", hook.condensed(os.path.join(d, "missing.jsonl")))


if __name__ == "__main__":
    unittest.main()
