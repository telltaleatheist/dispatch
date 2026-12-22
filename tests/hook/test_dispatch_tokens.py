"""Tests for clients/claude-code/hooks/dispatch-tokens.py. Run on the Mac: python3 -m unittest discover tests/hook"""
import base64
import datetime as dt
import gzip
import hashlib
import http.server
import importlib.util
import json
import os
import subprocess
import sys
import tempfile
import threading
import unittest
import urllib.parse

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "clients", "claude-code", "hooks", "dispatch-tokens.py")
os.environ.pop("CLAUDE_CONFIG_DIR", None)  # the hook under test must only ever see its temporary HOME's config


def hook_module():
    spec = importlib.util.spec_from_file_location("dispatch_tokens", SCRIPT)
    module = importlib.util.module_from_spec(spec)
    spec.loader.exec_module(module)
    return module


def reply(mid, ts, inp, out, read, write, model="claude-opus-5-5", copies=1, hour=None):
    usage = {"input_tokens": inp, "output_tokens": out, "cache_read_input_tokens": read, "cache_creation_input_tokens": write}
    if hour is not None:  # the 1-hour part of `write`, as the usage block says it
        usage["cache_creation"] = {"ephemeral_5m_input_tokens": write - hour, "ephemeral_1h_input_tokens": hour}
    line = {"type": "assistant", "timestamp": ts, "requestId": "r" + mid, "message": {"id": mid, "model": model, "usage": usage}}
    return [json.dumps(line)] * copies


class Server(http.server.BaseHTTPRequestHandler):
    calls = []

    def do_POST(self):
        body = json.loads(self.rfile.read(int(self.headers["Content-Length"])))
        Server.client_headers.append(self.headers["X-Dispatch-Client"])
        Server.calls.append((self.path, self.headers["Authorization"], self.headers["X-Dispatch-Agent"], body["input"]))
        self.send_response(200)
        self.end_headers()
        self.wfile.write(json.dumps(Server.filed if "memory-filed" in self.path else Server.named if "agent-name" in self.path
                                    else Server.activity if "/activity/" in self.path
                                    else Server.core if "/core-memory/" in self.path else {}).encode())

    activity = {}
    core = {}  # the core_memory tool's list (DSP-168); empty: no answer to show

    named = {"project": "APP", "name": "APP dev 2"}

    filed = {"project": "APP", "done": ["plain.md: kept as m3 (preference) in your Dispatch memory."], "text": "<!-- dispatch-memory: x -->\n# Memory\nm3\n"}
    memory = {"project": "APP", "text": "<!-- dispatch-memory: x -->\n# Memory\n"}

    gets = []
    answer = {"project": "APP", "text": "Dispatch: APP (Example App). Next step: take APP-7."}

    brief_agents = []

    client_files = {}  # the client files Dispatch serves (DSP-122): name -> bytes
    client_sha = {}  # a listed SHA-256 that differs from the file served: a tampered download
    client_headers = []

    def do_GET(self):
        Server.client_headers.append(self.headers["X-Dispatch-Client"])
        if "/dispatch/v1/client" in self.path:
            name = self.path.split("/dispatch/v1/client")[1].lstrip("/")
            if name:
                body = Server.client_files[name]
            else:
                files = {n: {"sha256": Server.client_sha.get(n, hashlib.sha256(b).hexdigest()), "bytes": len(b),
                             "where": "hook" if n == "dispatch-tokens.py" else "skill"} for n, b in Server.client_files.items()}
                body = json.dumps({"version": "v2", "files": files}).encode()
            Server.client_gets.append(name or "list")
            self.send_response(200)
            self.end_headers()
            self.wfile.write(body)
            return
        Server.gets.append((self.path, self.headers["Authorization"]))
        Server.brief_agents.append(self.headers["X-Dispatch-Agent"])
        body = json.dumps(Server.memory if "memory-file" in self.path else Server.answer).encode()
        self.send_response(200)
        self.send_header("Content-Type", "application/json")
        self.end_headers()
        self.wfile.write(body)

    def log_message(self, *a):
        pass


def use(tid, name, inp):
    return json.dumps({"type": "assistant", "timestamp": "2099-01-01T00:00:00Z",
                       "message": {"id": "u" + tid, "content": [{"type": "tool_use", "id": tid, "name": name, "input": inp}]}})


def result(tid, text):
    return json.dumps({"type": "user", "timestamp": "2099-01-01T00:00:00Z",
                       "message": {"content": [{"type": "tool_result", "tool_use_id": tid, "content": text}]}})


def attachment(a):
    return json.dumps({"type": "attachment", "timestamp": "2099-01-01T00:00:00Z", "attachment": a})


class DispatchShare:
    """Dispatch's own share of a stretch (DSP-100): its calls and results, the skill, its tool definitions."""
    SKILL = "Base directory for this skill: /Users/x/.claude/skills/dispatch\n\n" + "p" * 3790  # 3,800 bytes of prose
    JSON = "j" * 2890  # with the quotes, about 1,000 tokens at 2.9 bytes a token

    def session_start(self):
        return [use("s", "Skill", {"skill": "dispatch"}), result("s", "Launching skill: dispatch"),
                json.dumps({"type": "user", "message": {"content": [{"type": "text", "text": self.SKILL}]}}),
                attachment({"type": "deferred_tools_record", "entries": [{"name": "mcp__dispatch__whoami", "d": "x" * 2876},
                                                                        {"name": "mcp__other__thing", "d": "x" * 9000}]}),
                attachment({"type": "mcp_instructions_delta", "addedBlocks": ["## dispatch\n" + "i" * 3788, "## other\n" + "o" * 9000]})]

    def sent(self, n=-1):
        return Server.calls[n][3]["dispatch"]

    def test_the_skill_tools_and_calls_before_the_first_check_out_count_once(self):
        self.write(self.transcript, self.session_start() + [
            use("b", "mcp__dispatch__get_briefing", {"project": "APP"}), result("b", self.JSON),
            use("o", "Bash", {"command": "ls"}), result("o", "x" * 50000),  # not Dispatch's
        ])
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [use("r", "Read", {"file_path": "/Users/x/.claude/skills/dispatch/lead.md"}),
                                     result("r", "q" * 7600)])
        self.run_hook("check_in", self.story("APP-7", "paused"))
        # skill 1,000 + lead.md 2,000 (prose); whoami definition ~1,000 + instructions 1,000; the briefing ~1,000 plus
        # its call (~20): about 6,000 in all, nothing from the other server or the Bash call.
        self.assertTrue(5900 <= self.sent() <= 6200, self.sent())
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [use("l", "mcp__dispatch__log_work", {"key": "APP-7", "body": "y" * 2880}), result("l", "{}")])
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertTrue(990 <= self.sent() <= 1050, f"The skill and briefing counted again: {self.sent()}")

    def test_a_result_written_after_the_check_in_counts_at_the_next_one(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [use("c", "mcp__dispatch__check_in", {"key": "APP-7"})])
        self.run_hook("check_in", self.story("APP-7", "paused"))
        self.write(self.transcript, [result("c", self.JSON)])
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertTrue(990 <= self.sent() <= 1030, self.sent())

    def test_copies_of_a_call_count_once(self):
        call, res = use("b", "mcp__dispatch__get_briefing", {"project": "APP"}), result("b", self.JSON)
        blob = json.dumps(dict(json.loads(call), type="api-request-blob"))  # the request log repeats the conversation
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [call, call, res, blob, json.dumps(dict(json.loads(res), type="api-request-blob")), res])
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertTrue(990 <= self.sent() <= 1030, self.sent())

    def test_a_line_still_being_written_is_read_whole_next_time(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        line = use("w", "mcp__dispatch__log_work", {"key": "APP-7", "body": "y" * 2880})
        with open(self.transcript, "a") as f:
            f.write(line[:100])  # half written when the check-in comes
        self.run_hook("check_in", self.story("APP-7", "paused"))
        self.assertEqual(0, self.sent())
        with open(self.transcript, "a") as f:
            f.write(line[100:] + "\n")
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertTrue(990 <= self.sent() <= 1030, self.sent())

    def test_subagents_count_with_the_session_and_a_helper_counts_its_own(self):
        self.subagents(a=[], b=[])
        self.run_hook("check_out", self.story("APP-7", "active"), helper="dev 1", agent_id="a")
        self.subagents(a=[use("h", "mcp__dispatch__get_story", {"key": "APP-7"}), result("h", self.JSON)],
                       b=[use("g", "mcp__dispatch__get_story", {"key": "APP-8"}), result("g", self.JSON * 3)])
        self.run_hook("check_in", self.story("APP-7", "review"), helper="dev 1", agent_id="a")
        self.assertTrue(990 <= self.sent() <= 1030, self.sent())
        self.assertEqual("s1", Server.calls[-1][3]["session"], "A helper's session is the session it runs in.")
        self.run_hook("check_out", self.story("APP-7", "active"))  # the lead: its session and helper b, not a again
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertTrue(2990 <= self.sent() <= 3040, self.sent())


class HookTest(DispatchShare, unittest.TestCase):
    def setUp(self):
        self.home = tempfile.mkdtemp()
        self.srv = http.server.HTTPServer(("127.0.0.1", 0), Server)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        Server.calls, Server.gets, Server.brief_agents = [], [], []
        Server.activity = {}
        Server.core = {}
        Server.client_files, Server.client_sha, Server.client_headers, Server.client_gets = {}, {}, [], []
        Server.answer = {"project": "APP", "text": "Dispatch: APP (Example App). Next step: take APP-7."}
        Server.memory = {"project": "APP", "text": "<!-- dispatch-memory: x -->\n# Memory\n"}
        self.transcript = os.path.join(self.home, "s1.jsonl")
        open(self.transcript, "w").close()

    def tearDown(self):
        self.srv.shutdown()

    def run_hook(self, tool, response, transcript=None, agent="app dev 1", helper=None, agent_id=None, key="a2V5", session=None, server="dispatch"):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY=key, DISPATCH_AGENT=agent or "",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        if key is None:
            del env["DISPATCH_KEY"]  # the desktop app, which may not have the shell's variables
        if agent is None:
            del env["DISPATCH_AGENT"]  # a session started with plain `claude`
        event = {"tool_name": f"mcp__{server}__" + tool, "transcript_path": transcript or self.transcript, "tool_response": response,
                 "tool_input": {"key": "APP-7"} if helper is None else {"key": "APP-7", "helper": helper}}
        if agent_id:
            event["agent_id"] = agent_id  # Claude Code adds it to the hook input of a call made inside a subagent
        if session:
            event["session_id"] = session
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)

    def write(self, path, lines):
        with open(path, "a") as f:
            f.write("\n".join(lines) + "\n")

    @staticmethod
    def story(key, status):
        return [{"type": "text", "text": json.dumps({"key": key, "status": status})}]  # MCP content blocks

    def marks(self):
        with open(os.path.join(self.home, ".config", "dispatch", "token-marks.json")) as f:
            return json.load(f)

    def test_counts_each_reply_once_from_check_out_to_check_in(self):
        self.write(self.transcript, reply("m0", "2020-01-01T00:00:00Z", 999, 999, 999, 999))  # before the check-out
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 10, 100, 1000, 50, copies=3)
                   + reply("m2", "2099-01-01T00:00:01Z", 1, 20, 2000, 0, model="claude-haiku-5-5"))
        self.run_hook("check_in", self.story("APP-7", "review"))
        path, auth, agent, sent = Server.calls[0]
        self.assertEqual("/wp-json/wp-abilities/v1/abilities/dispatch/record-tokens/run", path)
        self.assertEqual(("Basic a2V5", "app dev 1"), (auth, agent))
        self.assertEqual({"key": "APP-7", "input": 11, "output": 120, "cache_read": 3000, "cache_write": 50,
                          "models": "claude-opus-5-5,claude-haiku-5-5", "uncertain": False, "dispatch": 0, "session": "s1",
                          "busy_seconds": 1}, sent)
        self.assertEqual({}, self.marks())

    def test_tools_under_the_dsp_name_count_like_the_old_name_s(self):
        self.run_hook("check_out", self.story("APP-7", "active"), server="dsp")
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 10, 100, 1000, 50)
                   + [use("d", "mcp__dsp__log_work", {"key": "APP-7", "body": "y" * 2880}), result("d", "{}")])
        self.run_hook("check_in", self.story("APP-7", "review"), server="dsp")
        sent = Server.calls[0][3]
        self.assertEqual(("APP-7", 10, 100), (sent["key"], sent["input"], sent["output"]), "The server is dsp since DSP-145.")
        self.assertGreater(sent["dispatch"], 900, "A dsp call is Dispatch's share.")
        self.assertEqual({}, self.marks())

    @staticmethod
    def answer(key, status, **extra):
        return [{"type": "text", "text": json.dumps(dict({"key": key, "status": status}, **extra))}]

    def test_a_review_is_its_own_stretch_counted_up_to_when_dispatch_closed_it(self):
        self.run_hook("check_out", self.answer("APP-7", "active", reviewing="open"))  # held by another agent
        self.assertEqual({"app dev 1|review"}, set(self.marks()), "A review mark, not a check-out of the story.")
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 10, 100, 1000, 50)
                   + reply("m2", "2099-01-02T00:00:00Z", 999, 999, 999, 999))  # after Dispatch closed it
        closed = [{"key": "APP-7", "since": "2026-01-01T00:00:00Z", "until": "2099-01-01T12:00:00Z"}]
        self.run_hook("check_in", self.answer("APP-7", "active", reviewing="closed", reviews_closed=closed))
        self.assertEqual(1, len(Server.calls))
        sent = Server.calls[0][3]
        self.assertEqual((True, 10, 100, 1000, 50), (sent["review"], sent["input"], sent["output"], sent["cache_read"], sent["cache_write"]))
        self.assertEqual({}, self.marks(), "The review is sent; the story's own check-in isn't touched.")

    def test_a_review_closed_by_the_next_check_out_is_sent_and_the_check_out_marked(self):
        self.run_hook("check_out", self.answer("APP-7", "review", reviewing="open"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 5, 5, 5, 5))
        closed = [{"key": "APP-7", "since": "2026-01-01T00:00:00Z", "until": "2099-01-01T12:00:00Z"}]
        self.run_hook("check_out", self.answer("APP-9", "active", reviews_closed=closed))
        self.assertEqual((True, "APP-7", 5), (Server.calls[0][3]["review"], Server.calls[0][3]["key"], Server.calls[0][3]["input"]))
        self.assertEqual({"app dev 1|APP-9"}, set(self.marks()), "The new story's stretch starts.")
        self.run_hook("check_in", self.story("APP-9", "review"))
        self.assertNotIn("review", Server.calls[1][3], "The story's own stretch is the dev's.")

    def read_story(self, key, agent="app dev 1"):
        self.event({"hook_event_name": "PreToolUse", "tool_name": "mcp__dispatch__get_story", "tool_input": {"key": key}}, agent=agent)

    def test_a_review_opened_by_reading_is_measured_from_the_read_to_when_dispatch_closed_it(self):
        self.write(self.transcript, reply("m0", "2099-01-01T01:00:00Z", 7, 7, 7, 7))  # before the read
        self.read_story("app-8")
        self.assertFalse(os.path.exists(os.path.join(self.home, ".config", "dispatch", "token-marks.json")), "A read is no stretch of its own: most open nothing.")
        self.write(self.transcript, reply("m1", "2099-01-01T01:00:00Z", 10, 100, 1000, 50)
                   + reply("m2", "2099-01-02T00:00:00Z", 999, 999, 999, 999))  # after Dispatch closed it
        self.read_story("APP-8")  # read again later: measured from the first read
        closed = [{"key": "APP-8", "since": "2099-01-01T00:30:00Z", "until": "2099-01-01T12:00:00Z", "auto": True}]
        self.run_hook("check_out", self.answer("APP-9", "active", reviews_closed=closed))
        sent = [c[3] for c in Server.calls if c[0].endswith("/record-tokens/run")]
        self.assertEqual([(True, "APP-8", 10, 100, 1000, 50)], [(x["review"], x["key"], x["input"], x["output"], x["cache_read"], x["cache_write"]) for x in sent])
        self.assertEqual({"app dev 1|APP-9"}, set(self.marks()), "The check-out's own stretch starts as usual.")
        self.run_hook("check_in", self.answer("APP-9", "paused", reviews_closed=closed))
        self.assertEqual(1, len([c for c in Server.calls if c[0].endswith("/record-tokens/run") and c[3].get("review")]), "Sent once.")

    def test_a_review_opened_by_reading_never_takes_the_check_out_review_s_mark(self):
        self.run_hook("check_out", self.answer("APP-7", "active", reviewing="open"))
        self.write(self.transcript, reply("m1", "2099-01-01T01:00:00Z", 5, 5, 5, 5))
        closed = [{"key": "APP-7", "since": "2099-01-01T00:30:00Z", "until": "2099-01-01T12:00:00Z", "auto": True}]
        self.run_hook("check_in", self.answer("APP-5", "paused", reviews_closed=closed))
        self.assertEqual([], Server.calls, "No read noted for it: nothing to send, never a guess.")
        self.assertEqual({"app dev 1|review"}, set(self.marks()), "The review opened with check_out goes on.")

    # Test runs (DSP-120): the Bash calls that ran a test command, timed from the call to its result.

    @staticmethod
    def bash(tid, ts, command, background=False):
        inp = {"command": command, "run_in_background": True} if background else {"command": command}
        return json.dumps({"type": "assistant", "timestamp": ts, "message": {"id": "u" + tid, "content": [{"type": "tool_use", "id": tid, "name": "Bash", "input": inp}]}})

    @staticmethod
    def bash_result(tid, ts, text="ok", failed=False):
        return json.dumps({"type": "user", "timestamp": ts, "message": {"content": [{"type": "tool_result", "tool_use_id": tid, "content": text, "is_error": failed}]}})

    def test_the_stretch_s_test_runs_are_timed_and_sent_with_it(self):
        self.write(self.transcript, [self.bash("t0", "2020-01-01T00:00:00Z", "bin/test"), self.bash_result("t0", "2020-01-01T00:09:00Z")])  # before the check-out
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [
            self.bash("t1", "2099-01-01T00:00:00Z", "cd src && SECRET=x bin/test --filter Test_Area"),
            self.bash_result("t1", "2099-01-01T00:00:42Z", "Exit code 1\nFAILURES!", failed=True),
            self.bash("t2", "2099-01-01T00:01:00Z", "ls bin/test"),
            self.bash_result("t2", "2099-01-01T00:01:01Z"),
            self.bash("t3", "2099-01-01T00:02:00Z", "bin/test > out.txt 2>&1; echo $?"),
            self.bash_result("t3", "2099-01-01T00:12:00Z", "0"),
            self.bash("t4", "2099-01-01T00:13:00Z", "bin/test", background=True),
            self.bash_result("t4", "2099-01-01T00:13:01Z", "Started: b1"),
            self.bash("t5", "2099-01-01T00:20:00Z", "python3 - <<'EOF'\nbin/test\nEOF"),
            self.bash_result("t5", "2099-01-01T00:20:01Z"),
            self.bash("t6", "2099-01-01T00:30:00Z", "pytest -q"),
            self.bash_result("t6", "2099-01-01T00:31:30Z"),
            self.bash("t8", "2099-01-01T00:35:00Z", "bin/test"),  # moved to the background by Claude Code, not by the call
            self.bash_result("t8", "2099-01-01T00:37:00Z", "Command was manually backgrounded by user with ID: b2 (running in background)"),
            self.bash("t9", "2020-01-01T00:00:00Z", "bin/test"),  # dated before the stretch, as in a transcript read from its start
            self.bash_result("t9", "2099-01-01T00:38:00Z"),
            self.bash("t7", "2099-01-01T00:40:00Z", "bin/test"),  # still running at the check-in: no result yet
        ])
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual([
            {"command": "bin/test --filter Test_Area", "seconds": 42, "whole": False, "passed": False, "at": "2099-01-01T00:00:00Z"},
            {"command": "bin/test", "seconds": 600, "whole": True, "passed": None, "at": "2099-01-01T00:02:00Z"},
            {"command": "pytest -q", "seconds": 90, "whole": True, "passed": True, "at": "2099-01-01T00:30:00Z"},
        ], json.loads(Server.calls[0][3]["tests"]), "Only what ran in the stretch, not a background run, a heredoc's text or a call with no result yet.")

    @staticmethod
    def notice(tid, ts, code=0, status="completed"):
        """The notice Claude Code writes when a background call ends: queued, then given to the agent (and the queue's copy again)."""
        text = (f"<task-notification>\n<task-id>b{tid}</task-id>\n<tool-use-id>{tid}</tool-use-id>\n<status>{status}</status>\n"
                f"<summary>Background command \"Run the tests\" completed (exit code {code})</summary>\n</task-notification>")
        later = (dt.datetime.fromisoformat(ts.replace("Z", "+00:00")) + dt.timedelta(seconds=2)).strftime("%Y-%m-%dT%H:%M:%SZ")
        return [json.dumps({"type": "queue-operation", "operation": "enqueue", "timestamp": ts, "content": text}),
                json.dumps({"type": "user", "timestamp": later, "message": {"role": "user", "content": text}})]

    def reported(self):
        return [c[3] for c in Server.calls if c[0].endswith("/report-test-run/run")]

    def test_a_background_run_is_timed_to_its_completion_notice_and_reported_on_its_own(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [
            self.bash("toolu_b1", "2099-01-01T00:00:00Z", "bin/test", background=True),
            self.bash_result("toolu_b1", "2099-01-01T00:00:01Z", "Command running in background with ID: bx1. Output is being written to: /tmp/x"),
            self.bash("toolu_b2", "2099-01-01T00:01:00Z", "sleep 5; bin/test --filter Test_Area"),  # sent to the background while running
            self.bash_result("toolu_b2", "2099-01-01T00:03:00Z", "Command was manually backgrounded by user with ID: bx2 (running in background)"),
            self.bash("toolu_b3", "2099-01-01T00:02:00Z", "bin/deploy", background=True),  # not a test
            self.bash_result("toolu_b3", "2099-01-01T00:02:01Z", "Command running in background with ID: bx3."),
        ] + self.notice("toolu_b1", "2099-01-01T00:48:00Z", code=1) + self.notice("toolu_b2", "2099-01-01T00:05:00Z", code=0)
          + self.notice("toolu_b3", "2099-01-01T00:06:00Z"))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertNotIn("tests", [c for c in Server.calls if c[0].endswith("/record-tokens/run")][0][3], "Not with the stretch's own runs.")
        self.assertEqual([
            {"key": "APP-7", "source": "background", "id": "toolu_b1", "command": "bin/test", "whole": True,
             "started_at": "2099-01-01T00:00:00Z", "ended_at": "2099-01-01T00:48:00Z", "passed": False},
            {"key": "APP-7", "source": "background", "id": "toolu_b2", "command": "bin/test --filter Test_Area", "whole": False,
             "started_at": "2099-01-01T00:01:00Z", "ended_at": "2099-01-01T00:05:00Z", "passed": True},
        ], sorted(self.reported(), key=lambda r: r["id"]))
        self.assertEqual("app dev 1", Server.calls[-1][2])

    def test_a_background_run_still_going_at_the_check_in_is_sent_when_its_notice_comes(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [
            self.bash("toolu_s1", "2099-01-01T00:00:00Z", "cd x && python3 -m pytest", background=True),
            self.bash_result("toolu_s1", "2099-01-01T00:00:01Z", "Command running in background with ID: bs1."),
        ])
        self.run_hook("check_in", self.story("APP-7", "paused"))
        self.assertEqual([], self.reported())
        self.run_hook("check_out", self.story("APP-9", "active"))
        self.assertEqual([], self.reported(), "Not finished yet: still kept.")
        self.write(self.transcript, self.notice("toolu_s1", "2099-01-01T04:48:00Z", code=0))
        self.run_hook("check_in", self.story("APP-9", "review"))
        self.assertEqual([{"key": "APP-7", "source": "background", "id": "toolu_s1", "command": "python3 -m pytest", "whole": True,
                           "started_at": "2099-01-01T00:00:00Z", "ended_at": "2099-01-01T04:48:00Z", "passed": True}], self.reported(),
                         "Sent for the story it ran for, at the next check-in that sees it end.")
        with open(os.path.join(self.home, ".config", "dispatch", "pending-test-runs.json")) as f:
            self.assertEqual({}, json.load(f))

    # The clock survives restarts (DSP-132).

    def hook_event(self, name, transcript, session, cwd=None, **extra):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        event = dict({"hook_event_name": name, "session_id": session, "transcript_path": transcript, "cwd": cwd or self.home}, **extra)
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout

    def activity_calls(self):
        return [c[3] for c in Server.calls if c[0].endswith("/activity/run")]

    def test_a_new_session_resumes_the_held_story_says_so_and_its_tokens_count_without_being_uncertain(self):
        Server.answer = {"project": "APP", "text": "Dispatch: APP."}
        Server.activity = {"resumed": ["APP-7"], "paused": [], "lines": ["You still hold APP-7; clock resumed."]}
        repo = self.repo(dispatch_file="APP\n")
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        new = os.path.join(self.home, "s2.jsonl")
        self.write(new, reply("n0", "2099-01-01T00:30:00Z", 50, 50, 50, 50))  # before the hook saw this session start
        out = self.hook_event("SessionStart", new, "s2", cwd=repo, source="startup")
        self.assertIn("Dispatch: APP.\nYou still hold APP-7; clock resumed.\nA subagent you start", out)
        self.assertEqual([{"project": "APP", "start": True}], self.activity_calls())
        self.write(new, reply("n1", "2099-01-01T01:00:00Z", 2, 2, 2, 2))
        self.run_hook("check_in", self.story("APP-7", "review"), transcript=new)
        sent = [c[3] for c in Server.calls if c[0].endswith("/record-tokens/run")][0]
        self.assertEqual((3, False), (sent["input"], sent["uncertain"]), "Both sessions' work from where each joined, and known, not uncertain.")

    def test_a_compaction_says_the_session_is_working_but_never_resumes_so_a_quiet_stretch_before_it_stays_counted(self):
        Server.answer = {"project": "APP", "text": "Dispatch: APP."}
        Server.activity = {"resumed": ["APP-7"], "paused": [], "lines": ["You still hold APP-7; clock resumed."]}
        repo = self.repo(dispatch_file="APP\n")
        self.run_hook("check_out", self.story("APP-7", "active"))
        Server.calls.clear()
        out = self.hook_event("SessionStart", self.transcript, "s1", cwd=repo, source="compact")
        self.assertEqual([{"project": "APP"}], self.activity_calls(), "The same session going on: no start, so no gap is cut.")
        self.assertNotIn("You still hold APP-7", out)
        with open(os.path.join(self.home, ".config", "dispatch", "token-marks.json")) as f:
            marks = json.load(f)
        self.assertEqual([], [m for m in marks.values() if m.get("joined")], "Its own transcript, not a new one to join.")
        Server.calls.clear()
        self.hook_event("PostToolUse", self.transcript, "s1", cwd=repo, tool_name="Edit",
                        tool_input={"file_path": os.path.join(repo, "x.py")}, tool_response={})
        self.assertEqual([], self.activity_calls(), "Remembered as working: the next edit within ten minutes says nothing.")

    def test_edits_say_the_session_is_working_at_most_every_ten_minutes_and_its_end_says_so_too(self):
        Server.answer = {"project": "APP", "text": "Dispatch: APP."}
        repo = self.repo(dispatch_file="APP\n")
        edit = lambda session="s1": self.hook_event("PostToolUse", self.transcript, session, cwd=repo, tool_name="Edit",
                                               tool_input={"file_path": os.path.join(repo, "x.py")}, tool_response={})
        edit()
        self.assertEqual([], self.activity_calls(), "A session that didn't start in a Dispatch project says nothing.")
        self.hook_event("SessionStart", self.transcript, "s1", cwd=repo, source="startup")
        Server.calls.clear()
        edit()
        self.assertEqual([], self.activity_calls(), "It just said so at its start.")
        path = os.path.join(self.home, ".config", "dispatch", "activity.json")
        with open(path) as f:
            seen = json.load(f)
        seen["s1"]["at"] = (dt.datetime.now(dt.timezone.utc) - dt.timedelta(minutes=11)).strftime("%Y-%m-%dT%H:%M:%S.%fZ")
        with open(path, "w") as f:
            json.dump(seen, f)
        edit()
        edit()
        self.assertEqual([{"project": "APP"}], self.activity_calls(), "Once in ten minutes.")
        self.hook_event("SessionEnd", self.transcript, "s1", cwd=repo, reason="exit")
        self.assertEqual([{"project": "APP"}, {"project": "APP"}], self.activity_calls(), "And at its end, whenever that is.")

    def test_a_stretch_without_test_runs_sends_none(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertNotIn("tests", Server.calls[0][3])

    def test_a_review_s_test_runs_go_with_the_review(self):
        self.run_hook("check_out", self.answer("APP-7", "review", reviewing="open"))
        self.write(self.transcript, [self.bash("t1", "2099-01-01T00:00:00Z", "bin/test"), self.bash_result("t1", "2099-01-01T00:05:00Z"),
                                     self.bash("t2", "2099-01-01T13:00:00Z", "bin/test"), self.bash_result("t2", "2099-01-01T13:01:00Z")])  # after it closed
        closed = [{"key": "APP-7", "since": "2026-01-01T00:00:00Z", "until": "2099-01-01T12:00:00Z"}]
        self.run_hook("check_in", self.answer("APP-7", "active", reviewing="closed", reviews_closed=closed))
        sent = Server.calls[0][3]
        self.assertEqual((True, [300]), (sent["review"], [r["seconds"] for r in json.loads(sent["tests"])]))

    def test_the_project_s_own_test_commands_come_from_its_session_briefing(self):
        Server.answer = {"project": "APP", "text": "Dispatch: APP.", "test_commands": ["make check"]}
        self.compaction("SessionStart", source="startup", cwd=self.repo(dispatch_file="APP\n"))
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, [self.bash("t1", "2099-01-01T00:00:00Z", "make check"), self.bash_result("t1", "2099-01-01T00:00:30Z"),
                                     self.bash("t2", "2099-01-01T00:01:00Z", "bin/test"), self.bash_result("t2", "2099-01-01T00:02:00Z")])
        self.run_hook("check_in", self.story("APP-7", "review"))
        sent = [c[3] for c in Server.calls if c[0].endswith("/record-tokens/run")][0]
        self.assertEqual(["make check"], [r["command"] for r in json.loads(sent["tests"])], "Its own commands, not the usual ones.")

    def test_a_test_command_is_found_in_the_shell_line_and_told_whole_or_filtered(self):
        h = hook_module()
        c = h.DEFAULT_TEST_COMMANDS
        cases = {
            "bin/test": ("bin/test", True, True),
            "FOO=1 ./bin/test 2>&1 | tail -5": ("./bin/test", True, False),
            "/x/vendor/bin/phpunit --filter=Test_A": ("/x/vendor/bin/phpunit --filter=Test_A", False, True),
            "python3 -m pytest tests/test_a.py": ("python3 -m pytest tests/test_a.py", False, True),
            "go test ./...": ("go test ./...", True, True),
            "cargo test parse": ("cargo test parse", False, True),
            "npm run test -- --watch=false": ("npm run test -- --watch=false", True, True),
            "ls bin/test": None,
            "git commit -m 'run bin/test'": None,
            "cat <<EOF\nbin/test\nEOF": None,
            "echo 'unclosed": None,
        }
        for command, want in cases.items():
            self.assertEqual(want, h.test_segment(command, c), command)

    def test_cache_writes_to_the_1_hour_cache_are_sent_apart(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 50, hour=40)
                   + reply("m2", "2099-01-01T00:00:01Z", 1, 1, 1, 30, hour=0) + reply("m3", "2099-01-01T00:00:02Z", 1, 1, 1, 0))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual((80, 40), (Server.calls[0][3]["cache_write"], Server.calls[0][3]["cache_write_1h"]))

    def test_without_the_kinds_the_1_hour_part_is_not_sent(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 50, hour=40) + reply("m2", "2099-01-01T00:00:01Z", 1, 1, 1, 30))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual(80, Server.calls[0][3]["cache_write"])
        self.assertNotIn("cache_write_1h", Server.calls[0][3], "A guess would look measured.")

    def test_subagent_transcripts_count(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        sub = os.path.join(self.home, "s1", "subagents")
        os.makedirs(sub)
        self.write(os.path.join(sub, "agent-a.jsonl"), reply("x1", "2099-01-01T00:00:00Z", 5, 5, 5, 5))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        self.run_hook("check_in", self.story("APP-7", "paused"))
        self.assertEqual((6, 6), (Server.calls[0][3]["input"], Server.calls[0][3]["output"]))

    def test_busy_time_is_the_short_gaps_between_entries_of_every_transcript(self):
        user = lambda at: json.dumps({"type": "user", "timestamp": at, "message": {"role": "user", "content": "go on"}})
        self.write(self.transcript, [user("2020-01-01T00:00:00Z")])  # before the check-out: not this stretch
        self.run_hook("check_out", self.story("APP-7", "active"))
        since = dt.datetime.fromisoformat(self.marks()["app dev 1|APP-7"]["since"].replace("Z", "+00:00"))
        at = lambda s: (since + dt.timedelta(seconds=s)).strftime("%Y-%m-%dT%H:%M:%SZ")
        self.write(self.transcript, [user(at(-120)), user(at(1))])  # written after, dated before the check-out: only 0 s count
        self.write(self.transcript, [user("2099-01-01T00:00:00Z")] + reply("m1", "2099-01-01T00:01:00Z", 1, 1, 1, 1)
                   + [user("2099-01-01T00:02:00Z")]  # 2 minutes busy
                   + [user("2099-01-01T02:02:00Z")]  # a 2-hour wait for the person: not busy
                   + reply("m2", "2099-01-01T02:16:59Z", 1, 1, 1, 1)  # 14 min 59 s: busy
                   + [user("2099-01-01T02:31:59Z")])  # exactly 15 minutes: a wait
        self.subagents(a=reply("x1", "2099-01-01T00:01:30Z", 1, 1, 1, 1))  # alongside the lead: counted once
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual(120 + 899, Server.calls[0][3]["busy_seconds"])

    URL = "https://dispatch.example/wp-json/wp-abilities/v1/abilities/dispatch"

    def run_bash(self, command, stdout):
        """A Bash call, as Claude Code hands it to the hook (DSP-47)."""
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        event = {"hook_event_name": "PostToolUse", "tool_name": "Bash", "transcript_path": self.transcript,
                 "tool_input": {"command": command, "description": "x"},
                 "tool_response": {"stdout": stdout, "stderr": "", "interrupted": False}}
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)

    def curl(self, ability, key=None):
        body = json.dumps({"input": {"key": key, "how": "done", "note": "Fixed."} if key else {"project": "APP"}})
        return f"curl -s -X POST -H 'Content-Type: application/json' -d '{body}' {self.URL}/{ability}/run"

    def test_a_check_out_and_check_in_over_rest_are_measured_like_the_tools(self):
        self.run_bash(self.curl("check-out", "APP-7"), json.dumps({"key": "APP-7", "status": "active", "title": "x"}))
        self.assertEqual(["app dev 1|APP-7"], list(self.marks()))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 3, 4, 5, 6))
        self.run_bash(self.curl("check-in", "app-7") + " | python3 -m json.tool", json.dumps({"key": "APP-7", "status": "review"}, indent=2))
        path, auth, agent, sent = Server.calls[0]
        self.assertEqual(("record-tokens", "APP-7", 3, 4), (path.split("/")[-2], sent["key"], sent["input"], sent["output"]))
        self.assertEqual({}, self.marks())

    def test_check_out_next_over_rest_takes_its_story_from_the_reply(self):
        self.run_bash(self.curl("check-out-next"), json.dumps({"key": "APP-9", "status": "active"}))
        self.assertEqual(["app dev 1|APP-9"], list(self.marks()))

    def test_other_bash_calls_and_refusals_change_nothing(self):
        self.run_bash("ls -la", json.dumps({"key": "APP-7", "status": "active"}))  # not a Dispatch call
        self.run_bash(self.curl("get-story", "APP-7"), json.dumps({"key": "APP-7", "status": "active"}))  # reads only
        self.run_bash(self.curl("check-out", "APP-7"), json.dumps({"code": "dispatch_claimed", "message": "APP-7 is held by app dev 2."}))
        self.run_bash(self.curl("check-out", "APP-7"), json.dumps({"key": "APP-8", "status": "active"}))  # not the story asked for
        self.run_bash(self.curl("check-out", "APP-7") + " | jq -r .status", "active")  # the reply piped away
        self.assertFalse(os.path.exists(os.path.join(self.home, ".config", "dispatch", "token-marks.json")) and self.marks())
        self.assertEqual([], Server.calls)

    def subagents(self, **replies):
        sub = os.path.join(self.home, "s1", "subagents")
        os.makedirs(sub, exist_ok=True)
        for agent_id, lines in replies.items():
            self.write(os.path.join(sub, f"agent-{agent_id}.jsonl"), lines)

    def test_a_helper_counts_only_its_own_transcript_and_sends_its_name(self):
        self.subagents(a=[], b=[])
        self.run_hook("check_out", self.story("APP-7", "active"), helper=" dev   1", agent_id="a")
        self.assertEqual(["app dev 1 / dev 1|APP-7"], list(self.marks()))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 100, 100, 100, 100))  # the lead
        self.subagents(a=reply("x1", "2099-01-01T00:00:00Z", 5, 6, 7, 8, copies=2),
                       b=reply("y1", "2099-01-01T00:00:00Z", 1000, 1000, 1000, 1000))  # another helper
        self.run_hook("check_in", self.story("APP-7", "review"), helper="dev 1", agent_id="a")
        path, auth, agent, sent = Server.calls[0]
        self.assertEqual("app dev 1", agent, "The header stays the session's name; Dispatch adds the helper.")
        self.assertEqual({"key": "APP-7", "helper": "dev 1", "input": 5, "output": 6, "cache_read": 7, "cache_write": 8,
                          "models": "claude-opus-5-5", "uncertain": False, "dispatch": 0, "session": "s1", "busy_seconds": 0,
                          "subagent": True}, sent, "Read from the subagent's own transcript, and marked so (DSP-160).")
        self.assertEqual({}, self.marks())

    def test_a_helper_s_mark_is_its_own(self):
        self.subagents(a=[])
        self.run_hook("check_out", self.story("APP-7", "active"), helper="dev 1", agent_id="a")
        self.run_hook("check_in", self.story("APP-7", "review"))  # the lead, under its own name
        self.assertEqual([], Server.calls)
        self.assertEqual(["app dev 1 / dev 1|APP-7"], list(self.marks()))

    def test_a_helper_outside_a_subagent_counts_the_whole_session(self):
        self.run_hook("check_out", self.story("APP-7", "active"), helper="dev 1")
        self.subagents(a=reply("x1", "2099-01-01T00:00:00Z", 5, 5, 5, 5))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        self.run_hook("check_in", self.story("APP-7", "paused"), helper="dev 1")
        self.assertEqual((6, "dev 1"), (Server.calls[0][3]["input"], Server.calls[0][3]["helper"]))
        self.assertNotIn("subagent", Server.calls[0][3], "A helper name alone, from the session's transcript: not marked (DSP-160).")

    def test_a_lead_holding_its_card_leaves_out_its_helpers_own_work(self):  # DSP-228
        self.subagents(a=reply("x0", "2099-01-01T00:00:00Z", 3, 3, 3, 3), b=[])  # a's start, before its check-out
        self.run_hook("check_out", self.story("APP-7", "active"))  # the lead's card, held throughout
        self.run_hook("check_out", self.story("APP-8", "active"), helper="dev 1", agent_id="a")
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 100, 100, 100, 100))
        self.subagents(a=reply("x1", "2099-01-01T00:00:01Z", 5, 5, 5, 5), b=reply("y1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        self.run_hook("check_in", self.story("APP-7", "paused"))  # the lead, while its helper still works
        self.assertEqual((101, "claude-opus-5-5"), (Server.calls[0][3]["input"], Server.calls[0][3]["models"]),
                         "The lead and its other subagent b (no story of its own), not helper a.")
        self.run_hook("check_in", self.story("APP-8", "review"), helper="dev 1", agent_id="a")
        self.assertEqual(("APP-8", 8), (Server.calls[1][3]["key"], Server.calls[1][3]["input"]), "a from its start: its own first story.")
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.subagents(a=reply("x2", "2099-01-01T00:00:02Z", 7, 7, 7, 7))
        self.run_hook("check_in", self.story("APP-7", "paused"))
        self.assertEqual(0, Server.calls[2][3]["input"], "Still left out after a's stretch ended.")

    def test_a_helper_checked_in_from_its_lead_s_session_counts_only_its_own_transcript(self):  # DSP-228
        self.subagents(a=[], b=[])
        self.run_hook("check_out", self.story("APP-8", "active"), helper="dev 1", agent_id="a")
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 100, 100, 100, 100))
        self.subagents(a=reply("x1", "2099-01-01T00:00:00Z", 5, 5, 5, 5), b=reply("y1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        self.run_hook("check_in", self.story("APP-8", "review"), helper="dev 1")  # no agent_id: the lead's own call
        sent = Server.calls[0][3]
        self.assertEqual((5, False, True), (sent["input"], sent["uncertain"], sent["subagent"]))

    def test_a_review_while_holding_a_card_counts_on_the_review_only(self):  # DSP-228
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.run_hook("check_out", self.answer("APP-8", "review", reviewing="open"))
        self.write(self.transcript, reply("m1", "2099-01-01T01:00:00Z", 10, 10, 10, 10))  # reviewing APP-8
        closed = [{"key": "APP-8", "since": "2026-01-01T00:00:00Z", "until": "2099-01-01T02:00:00Z"}]
        self.run_hook("check_in", self.answer("APP-8", "review", reviewing="closed", reviews_closed=closed))
        self.write(self.transcript, reply("m2", "2099-01-01T03:00:00Z", 1, 1, 1, 1))  # back on APP-7
        self.run_hook("check_out", self.answer("APP-9", "review", reviewing="open"))
        marks = self.marks()
        marks["app dev 1|review"]["since"] = "2099-01-01T03:30:00Z"  # opened after m2, on the transcript's clock
        with open(os.path.join(self.home, ".config", "dispatch", "token-marks.json"), "w") as f:
            json.dump(marks, f)
        self.write(self.transcript, reply("m3", "2099-01-01T04:00:00Z", 1000, 1000, 1000, 1000))  # a review still open
        self.run_hook("check_in", self.story("APP-7", "paused"))
        sent = [(c[3]["key"], c[3]["input"], c[3].get("review", False)) for c in Server.calls]
        self.assertEqual([("APP-8", 10, True), ("APP-7", 1, False)], sent)

    def test_a_refusal_or_no_mark_sends_nothing(self):
        self.run_hook("check_out", [{"type": "text", "text": "APP-7 is held by app dev 2."}])
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual([], Server.calls)

    def test_a_still_active_check_in_keeps_the_mark(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.run_hook("check_in", self.story("APP-7", "active"))  # e.g. refused: the story is still checked out
        self.assertIn("app dev 1|APP-7", self.marks())
        self.assertEqual([], Server.calls)

    def test_two_sessions_are_summed_and_uncertain(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        other = os.path.join(self.home, "s2.jsonl")
        self.write(other, reply("n1", "2099-01-01T00:00:00Z", 2, 2, 2, 2))
        self.run_hook("check_in", self.story("APP-7", "review"), transcript=other)
        self.assertEqual((3, True), (Server.calls[0][3]["input"], Server.calls[0][3]["uncertain"]))

    def test_a_session_without_a_name_sends_none_so_dispatch_uses_the_key_s(self):
        self.run_hook("check_out", self.story("APP-7", "active"), agent=None)
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 2, 3, 4))
        self.run_hook("check_in", self.story("APP-7", "review"), agent=None)
        self.assertEqual(1, len(Server.calls), "Nothing was sent: the hook still wants DISPATCH_AGENT.")
        path, auth, agent, sent = Server.calls[0]
        self.assertEqual(("Basic a2V5", None), (auth, agent), "No name header, so Dispatch goes by the key's name.")
        self.assertEqual((1, 2), (sent["input"], sent["output"]))

    def test_without_dispatch_key_the_key_file_is_used(self):
        self.run_hook("check_out", self.story("APP-7", "active"), key=None)
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 2, 3, 4))
        self.run_hook("check_in", self.story("APP-7", "review"), key=None)
        self.assertEqual([], Server.calls, "Sent with no key at all.")
        os.makedirs(os.path.join(self.home, ".config", "dispatch"), exist_ok=True)
        with open(os.path.join(self.home, ".config", "dispatch", "key"), "w") as f:
            f.write("ZmlsZQ==\n")
        self.run_hook("check_out", self.story("APP-7", "active"), key=None)
        self.write(self.transcript, reply("m2", "2099-01-01T00:01:00Z", 1, 2, 3, 4))
        self.run_hook("check_in", self.story("APP-7", "review"), key=None)
        self.assertEqual("Basic ZmlsZQ==", Server.calls[0][1], "The key file the Linux setup saves wasn't used.")
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m3", "2099-01-01T00:02:00Z", 1, 2, 3, 4))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual("Basic a2V5", Server.calls[1][1], "DISPATCH_KEY, when set, comes first.")

    def test_other_tools_and_other_agents_are_ignored(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.run_hook("check_in", self.story("APP-7", "review"), agent="app dev 2")
        self.assertEqual([], Server.calls)
        self.run_hook("log_work", self.story("APP-7", "active"))
        self.assertEqual(["app dev 1|APP-7"], list(self.marks()))

    def compaction(self, name, source=None, cwd=None):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        event = {"hook_event_name": name, "transcript_path": self.transcript, "trigger": "auto", "cwd": cwd or self.home}
        if source:
            event["source"] = source
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout.strip()

    def install(self, files):
        """An installed skill and hook, as the installers leave them."""
        skill = os.path.join(self.home, ".claude", "skills", "dispatch")
        os.makedirs(skill, exist_ok=True)
        os.makedirs(os.path.join(self.home, ".claude", "hooks"), exist_ok=True)
        for name, body in files.items():
            folder = os.path.join(self.home, ".claude", "hooks") if name == "dispatch-tokens.py" else skill
            with open(os.path.join(folder, name), "wb") as f:
                f.write(body)

    def local(self, name):
        folder = ("hooks",) if name == "dispatch-tokens.py" else ("skills", "dispatch")
        with open(os.path.join(self.home, ".claude", *folder, name), "rb") as f:
            return f.read()

    def client_state(self):
        with open(os.path.join(self.home, ".config", "dispatch", "client-check.json")) as f:
            return json.load(f)

    def test_an_old_skill_and_hook_update_themselves_at_session_start_once_an_hour(self):
        self.install({"SKILL.md": b"old skill", "tools.md": b"same", "dispatch-tokens.py": b"# old hook"})
        Server.client_files = {"SKILL.md": b"new skill", "tools.md": b"same", "lead.md": b"new file",
                               "dispatch-tokens.py": b"# new hook"}
        self.compaction("SessionStart", "startup")
        self.assertEqual((b"new skill", b"same", b"new file", b"# new hook"),
                         tuple(self.local(n) for n in ("SKILL.md", "tools.md", "lead.md", "dispatch-tokens.py")))
        self.assertEqual(["list", "SKILL.md", "dispatch-tokens.py", "lead.md"], Server.client_gets, "Only what changed is fetched.")
        self.assertEqual({"version": "v2", "behind": False, "failed": False}, {k: self.client_state()[k] for k in ("version", "behind", "failed")})
        self.assertEqual([], [n for n in os.listdir(os.path.join(self.home, ".claude", "skills", "dispatch")) if n.endswith(".dispatch-new")])
        Server.client_files["SKILL.md"] = b"newer skill"
        Server.client_gets = []
        self.compaction("SessionStart", "startup")
        self.assertEqual([], Server.client_gets, "A session start with a fresh check makes no update calls.")
        self.assertEqual(b"new skill", self.local("SKILL.md"))
        self.checked_in()
        self.assertEqual("v2", Server.client_headers[-1], "Its calls say it is up to date.")

    def test_a_hook_that_just_updated_runs_the_new_code_for_the_same_start_once(self):
        with open(SCRIPT, "rb") as f:
            old = f.read()
        new = old.replace(b"        lines = session_start(event)\n", b"        lines = [\"new hook ran \" + os.environ.get(RERUN, \"\")] + session_start(event)\n", 1)
        self.assertNotEqual(old, new)
        self.install({"SKILL.md": b"skill", "dispatch-tokens.py": old})
        Server.client_files = {"SKILL.md": b"skill", "dispatch-tokens.py": new}
        installed = os.path.join(self.home, ".claude", "hooks", "dispatch-tokens.py")
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        env.pop("DISPATCH_HOOK_RERUN", None)
        event = {"hook_event_name": "SessionStart", "source": "startup", "transcript_path": self.transcript, "cwd": self.home}
        r = subprocess.run([sys.executable, installed], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=60)
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertEqual("new hook ran 1", r.stdout.strip(), "The new code's output, once, from a run marked so it can't loop.")
        self.assertEqual(new, self.local("dispatch-tokens.py"))
        self.assertEqual(["list", "dispatch-tokens.py"], Server.client_gets, "The new run checks for no update of its own.")
        Server.client_gets = []
        os.remove(os.path.join(self.home, ".config", "dispatch", "client-check.json"))  # an hour later, nothing new
        r = subprocess.run([sys.executable, installed], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=60)
        self.assertEqual(("new hook ran", ["list"]), (r.stdout.strip(), Server.client_gets), "Nothing replaced: no second run.")
        Server.client_gets = []
        os.remove(os.path.join(self.home, ".config", "dispatch", "client-check.json"))
        r = subprocess.run([sys.executable, installed], input=json.dumps(event), text=True, env=dict(env, DISPATCH_HOOK_RERUN="1"),
                           capture_output=True, timeout=60)
        self.assertEqual([], Server.client_gets, "A run marked as the rerun never checks for updates, even when one is due.")

    def checked_in(self):
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 1, 1, 1))
        self.run_hook("check_in", self.story("APP-7", "review"))

    def test_only_a_session_start_checks_for_updates_never_the_session_s_other_calls(self):
        self.install({"SKILL.md": b"old skill", "dispatch-tokens.py": b"# old hook"})
        Server.client_files = {"SKILL.md": b"new skill", "dispatch-tokens.py": b"# new hook"}
        for _ in range(3):  # a session at work: check-outs, check-ins, compaction; however long it sits
            self.checked_in()
            self.compaction("PreCompact")
        self.assertEqual([], Server.client_gets, "No update calls outside a session start.")
        self.assertEqual(b"old skill", self.local("SKILL.md"))

    def test_a_tampered_download_is_refused_and_the_old_copy_kept(self):
        self.install({"SKILL.md": b"old skill", "dispatch-tokens.py": b"# old hook"})
        Server.client_files = {"SKILL.md": b"evil skill", "dispatch-tokens.py": b"import os  # evil"}
        Server.client_sha = {n: hashlib.sha256(b"what was listed").hexdigest() for n in Server.client_files}
        self.compaction("SessionStart", "startup")
        self.assertEqual((b"old skill", b"# old hook"), (self.local("SKILL.md"), self.local("dispatch-tokens.py")))
        self.assertEqual((True, True), (self.client_state()["behind"], self.client_state()["failed"]))
        self.checked_in()
        self.assertEqual("behind; failed", Server.client_headers[-1], "Its calls say it is behind and can't catch up.")

    def test_names_that_aren_t_plain_files_and_linked_copies_are_never_written(self):
        self.install({"SKILL.md": b"old skill", "dispatch-tokens.py": b"# old hook"})
        outside = os.path.join(self.home, "outside")
        with open(outside, "wb") as f:
            f.write(b"mine")
        linked = os.path.join(self.home, ".claude", "skills", "dispatch", "tools.md")
        os.symlink(outside, linked)
        Server.client_files = {"../../evil.md": b"x", ".bashrc": b"x", "tools.md": b"new", "SKILL.md": b"old skill",
                               "dispatch-tokens.py": b"# old hook"}
        self.compaction("SessionStart", "startup")
        self.assertFalse(os.path.exists(os.path.join(self.home, "evil.md")))
        self.assertFalse(os.path.exists(os.path.join(self.home, ".claude", "skills", "dispatch", ".bashrc")))
        self.assertEqual(b"mine", open(outside, "rb").read(), "A developer's linked copy is left as it is.")
        self.assertEqual(["list"], Server.client_gets)

    def test_a_computer_without_the_skill_installed_gets_none(self):
        os.makedirs(os.path.join(self.home, ".claude"), exist_ok=True)
        Server.client_files = {"SKILL.md": b"new skill", "dispatch-tokens.py": b"# new hook"}
        self.compaction("SessionStart", "startup")
        self.assertFalse(os.path.exists(os.path.join(self.home, ".claude", "skills")))
        self.assertFalse(os.path.exists(os.path.join(self.home, ".claude", "hooks", "dispatch-tokens.py")))
        os.makedirs(os.path.join(self.home, ".claude", "hooks"))  # a hooks folder, but this hook runs from elsewhere
        os.remove(os.path.join(self.home, ".config", "dispatch", "client-check.json"))  # an hour later
        self.compaction("SessionStart", "startup")
        self.assertEqual(["list", "list"], Server.client_gets)
        self.assertFalse(os.path.exists(os.path.join(self.home, ".claude", "hooks", "dispatch-tokens.py")))

    def test_a_skill_folder_that_is_a_link_is_left_as_it_is(self):
        repo = os.path.join(self.home, "repo", "skills", "dispatch")  # a developer's own copy, linked in
        os.makedirs(repo)
        with open(os.path.join(repo, "SKILL.md"), "wb") as f:
            f.write(b"the repo's skill")
        os.makedirs(os.path.join(self.home, ".claude", "skills"))
        os.symlink(repo, os.path.join(self.home, ".claude", "skills", "dispatch"))
        Server.client_files = {"SKILL.md": b"new skill"}
        self.compaction("SessionStart", "startup")
        with open(os.path.join(repo, "SKILL.md"), "rb") as f:
            self.assertEqual(b"the repo's skill", f.read())
        self.assertEqual(["list"], Server.client_gets)

    def test_around_compaction_a_dispatch_session_keeps_and_is_reminded_of_what_isn_t_filed(self):
        self.assertEqual("", self.compaction("PreCompact"), "A session that never used Dispatch hears nothing.")
        self.assertEqual("", self.compaction("SessionStart", "compact"))
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.assertIn("not yet filed in Dispatch", self.compaction("PreCompact"), "The summary should keep what is unfiled.")
        self.assertIn("isn't in Dispatch yet? File it now.", self.compaction("SessionStart", "compact"))
        self.assertEqual("", self.compaction("SessionStart", "startup"), "Only after compaction.")
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertIn("File it now.", self.compaction("SessionStart", "compact"), "Still a Dispatch session after the check-in.")
        self.assertEqual([], Server.calls[1:], "Nothing is sent around compaction.")

    def repo(self, remote=None, dispatch_file=None):
        d = tempfile.mkdtemp()
        sub = os.path.join(d, "src", "deep")
        os.makedirs(sub)
        if remote:
            subprocess.run(["git", "init", "-q", d], check=True)
            subprocess.run(["git", "-C", d, "remote", "add", "origin", remote], check=True)
        if dispatch_file is not None:
            with open(os.path.join(d, ".dispatch"), "w") as f:
                f.write(dispatch_file)
        return sub

    # A project's CLAUDE.md (DSP-171): an agent's Write or Edit of it asks the person first, even in auto mode.

    def edit(self, path, tool="Edit", inp=None, cwd=None):
        """What PreToolUse says to an agent's Write or Edit of path: None when it says nothing, else (decision, reason)."""
        tool_input = dict({"file_path": path}, **(inp or ({"old_string": "Run  bin/test.", "new_string": "Run bin/test\nalways."} if tool == "Edit" else {"content": "x"})))
        out = self.event({"hook_event_name": "PreToolUse", "tool_name": tool, "tool_input": tool_input, "cwd": cwd or self.home}, agent="app dev 1")
        if not out:
            return None
        said = json.loads(out)["hookSpecificOutput"]
        self.assertNotIn("updatedInput", said)
        return said["permissionDecision"], said["permissionDecisionReason"]

    def repo_gets(self):
        return [g for g in Server.gets if "repo-project" in g[0]]

    def test_an_agents_edit_of_a_dispatch_projects_claude_md_asks_the_person(self):
        sub = self.repo(dispatch_file="APP\n")
        root = os.path.dirname(os.path.dirname(sub))
        claude_md = os.path.join(root, "CLAUDE.md")
        open(claude_md, "w").close()
        decision, reason = self.edit(claude_md, cwd=sub)
        self.assertEqual("ask", decision, "The person says yes or no, even in auto mode.")
        self.assertIn(f"this changes {claude_md}, the instructions every agent on APP follows", reason)
        self.assertIn('it replaces "Run bin/test." with "Run bin/test always."', reason, "What changes, on one line.")
        self.assertIn("The project's owner controls its instructions, so say yes only if you asked for this change.", reason)
        self.assertIn("A lesson an agent wants kept goes to Dispatch instead", reason)
        self.assertEqual("ask", self.edit(claude_md, tool="Write")[0])
        self.assertIn("rewrites the whole file", self.edit(claude_md, tool="Write")[1])
        self.assertIn("creates it", self.edit(os.path.join(sub, "new", "CLAUDE.md"), tool="Write")[1], "A folder not made yet.")
        self.assertEqual("ask", self.edit(os.path.join(sub, "claude.local.md"))[0])
        self.assertEqual("ask", self.edit("CLAUDE.md", cwd=root)[0], "A path from the session's folder.")
        self.assertEqual([], self.repo_gets(), "A .dispatch file names the project: nothing asked of Dispatch.")

    def test_a_repo_found_by_its_remote_asks_dispatch_once(self):
        sub = self.repo(remote="git@github.com:o/app.git")
        decision, reason = self.edit(os.path.join(sub, "CLAUDE.md"))
        self.assertEqual("ask", decision)
        self.assertIn("every agent on APP follows", reason)
        self.assertEqual(["git@github.com:o/app.git"], [urllib.parse.unquote(g[0].split("remote%5D=")[1]) for g in self.repo_gets()])
        self.assertEqual("ask", self.edit(os.path.join(sub, "CLAUDE.md"))[0])
        self.assertEqual(1, len(self.repo_gets()), "Remembered.")
        self.assertIn("creates it", self.edit(os.path.join(sub, "new", "CLAUDE.md"), tool="Write")[1], "A folder not made yet: git is asked from the nearest one there is.")
        other = self.repo(remote="git@github.com:o/other.git")
        Server.answer = {"project": None, "text": ""}
        self.assertIsNone(self.edit(os.path.join(other, "CLAUDE.md")), "A repo that is no Dispatch project's is left alone.")
        self.assertIsNone(self.edit(os.path.join(other, "CLAUDE.md")))
        self.assertEqual(2, len(self.repo_gets()), "And that is remembered too, for a day.")

    def test_a_repo_the_session_briefing_found_is_known_without_asking(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub}, agent="app dev 1")
        self.assertEqual("ask", self.edit(os.path.join(sub, "CLAUDE.md"))[0])
        self.assertEqual([], self.repo_gets())

    def test_other_files_and_claude_md_outside_dispatch_repos_are_left_alone(self):
        sub = self.repo(dispatch_file="APP\n")
        for name in ("README.md", "CLAUDE.md.bak", "NOTCLAUDE.md"):
            self.assertIsNone(self.edit(os.path.join(sub, name)), name)
        self.assertIsNone(self.edit(os.path.join(sub, "CLAUDE.md"), tool="Read"))
        self.assertIsNone(self.edit(os.path.join(tempfile.mkdtemp(), "CLAUDE.md")), "In no repo.")
        with open(os.path.join(self.home, ".dispatch"), "w") as f:
            f.write("APP\n")  # even under a folder that is a Dispatch project's
        self.assertIsNone(self.edit(os.path.join(self.home, ".claude", "CLAUDE.md")), "Claude Code's own memory for the person.")
        self.assertIsNone(self.edit(os.path.join(self.home, ".claude", "projects", "x", "memory", "CLAUDE.md")))
        self.assertEqual([], self.repo_gets())

    # A person's memory (DSP-87): Dispatch writes MEMORY.md, files what agents write, and never deletes a file.

    def memory_folder(self, index=None, files=()):
        d = os.path.join(self.home, "memory")  # beside the transcript, as Claude Code keeps it
        os.makedirs(d, exist_ok=True)
        if index is not None:
            with open(os.path.join(d, "MEMORY.md"), "w") as f:
                f.write(index)
        for name, text in files:
            with open(os.path.join(d, name), "w") as f:
                f.write(text)
        return d

    def wrote(self, path, cwd, tool="Write"):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        event = {"hook_event_name": "PostToolUse", "tool_name": tool, "tool_input": {"file_path": path}, "cwd": cwd,
                 "transcript_path": self.transcript}
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout.strip()

    def read(self, path):
        with open(path) as f:
            return f.read()

    def test_session_start_writes_memory_md_where_dispatch_keeps_it_and_nowhere_else(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.compaction("SessionStart", "startup", cwd=sub)
        self.assertEqual(Server.memory["text"], self.read(os.path.join(self.home, "memory", "MEMORY.md")), "A folder with no MEMORY.md gets Dispatch's.")
        Server.memory = {"project": "APP", "text": "<!-- dispatch-memory: x -->\n# Memory\nnewer\n"}
        self.compaction("SessionStart", "resume", cwd=sub)
        self.assertIn("newer", self.read(os.path.join(self.home, "memory", "MEMORY.md")), "Kept current from Dispatch.")

    def test_a_memory_written_in_one_folder_appears_whole_in_the_other(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        mac = self.memory_folder(files=[("plain.md", "---\nname: plain\ndescription: Plain words\nmetadata:\n  type: feedback\n---\n\nPlain words, US spelling.\n")])
        self.compaction("SessionStart", "startup", cwd=sub)
        self.wrote(os.path.join(mac, "plain.md"), sub)
        own = self.read(os.path.join(mac, "plain.md"))
        whole = "---\nname: plain\ndescription: Plain words\ntype: feedback\n---\n\nPlain words, US spelling.\n"
        Server.memory = dict(Server.memory, files=[
            {"file": "plain.md", "text": whole, "description": "Plain words", "body": "Plain words, US spelling.", "updated_at": "2026-12-01T10:00:00Z"},
            {"file": "../escape.md", "text": "x", "description": "x", "body": "x", "updated_at": "2026-12-01T10:00:00Z"}])
        os.utime(os.path.join(mac, "plain.md"), (1, 1))
        self.compaction("SessionStart", "resume", cwd=sub)
        self.assertEqual(own, self.read(os.path.join(mac, "plain.md")), "Saying the same in its own frontmatter, even older, the agent's file is kept.")

        self.transcript = os.path.join(tempfile.mkdtemp(), "pc.jsonl")  # another machine's memory folder
        open(self.transcript, "w").close()
        pc = os.path.join(os.path.dirname(self.transcript), "memory")
        self.compaction("SessionStart", "startup", cwd=sub)
        self.assertEqual(whole, self.read(os.path.join(pc, "plain.md")), "The other folder gets it whole.")
        self.assertEqual(["MEMORY.md", "plain.md"], sorted(n for n in os.listdir(pc) if not n.startswith(".")))
        self.assertFalse(os.path.exists(os.path.join(os.path.dirname(pc), "escape.md")), "Only a plain file name, in the folder.")

        with open(os.path.join(pc, "plain.md"), "w") as f:
            f.write("Changed here, not yet filed.\n")
        self.compaction("SessionStart", "resume", cwd=sub)
        self.assertEqual("Changed here, not yet filed.\n", self.read(os.path.join(pc, "plain.md")), "A file newer than Dispatch's is left alone.")
        os.utime(os.path.join(pc, "plain.md"), (1, 1))
        self.compaction("SessionStart", "resume", cwd=sub)
        self.assertEqual(whole, self.read(os.path.join(pc, "plain.md")), "An older one that says something else is brought up to date.")

    def test_a_folder_with_its_own_memory_md_is_left_alone_until_imported(self):
        own = "- [Mac shell traps](mac-shell.md) - zsh\n"
        d = self.memory_folder(own, [("mac-shell.md", "---\nname: mac-shell\ntype: feedback\n---\nUse command rm.\n")])
        sub = self.repo(remote="git@github.com:o/r.git")
        self.compaction("SessionStart", "startup", cwd=sub)
        self.assertEqual(own, self.read(os.path.join(d, "MEMORY.md")))
        self.assertEqual("", self.wrote(os.path.join(d, "mac-shell.md"), sub))
        self.assertFalse([c for c in Server.calls if "memory-filed" in c[0]], "Nothing is filed from a folder not imported.")

    def test_what_an_agent_writes_in_dispatch_s_folder_is_filed_and_the_file_stays(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.compaction("SessionStart", "startup", cwd=sub)
        d = self.memory_folder(files=[("plain.md", "---\nname: plain\ntype: user\n---\nPlain words.\n"), ("old.md", "x")])
        out = json.loads(self.wrote(os.path.join(d, "plain.md"), sub))
        self.assertEqual("PostToolUse", out["hookSpecificOutput"]["hookEventName"])
        self.assertIn("kept as m3 (preference)", out["hookSpecificOutput"]["additionalContext"])
        path, auth, agent, sent = [c for c in Server.calls if "memory-filed" in c[0]][0]
        self.assertEqual(("plain.md", "Plain words.", ["MEMORY.md", "old.md"], "git@github.com:o/r.git"),
                         (sent["file"], sent["content"].split("---\n")[-1].strip(), sent["files"], sent["remote"]))
        self.assertEqual(Server.filed["text"], self.read(os.path.join(d, "MEMORY.md")), "MEMORY.md written back from Dispatch.")
        self.assertTrue(os.path.exists(os.path.join(d, "plain.md")), "The file the agent wrote is never deleted.")
        self.assertEqual("", self.wrote(os.path.join(self.home, "notes.md"), sub), "Outside a memory folder: nothing.")
        self.assertEqual("", self.wrote(os.path.join(d, "plain.md"), self.repo()), "Outside a Dispatch repo: nothing.")

    def test_an_agent_deleting_a_memory_s_line_gets_it_written_back_while_the_owner_decides(self):  # DSP-175
        sub = self.repo(remote="git@github.com:o/r.git")
        self.compaction("SessionStart", "startup", cwd=sub)
        kept = "<!-- dispatch-memory: x -->\n# Memory\n\n## How work is done on APP\n- m3 · tabs: Tabs in PHP.\n"
        asked = "m3 tabs: the owner is asked to remove it; it stays in MEMORY.md until they strike it on APP's Memories page."
        old = Server.filed
        self.addCleanup(setattr, Server, "filed", old)
        Server.filed = {"project": "APP", "done": [asked], "text": kept}
        d = self.memory_folder("<!-- dispatch-memory: x -->\n# Memory\n\n## How work is done on APP\n")
        out = json.loads(self.wrote(os.path.join(d, "MEMORY.md"), sub, tool="Edit"))
        sent = [c for c in Server.calls if "memory-filed" in c[0]][-1][3]
        self.assertNotIn("m3", sent["content"], "Dispatch is sent the file as the agent left it.")
        self.assertEqual(kept, self.read(os.path.join(d, "MEMORY.md")), "The line is back: nothing is forgotten until the owner strikes it.")
        self.assertIn(asked, out["hookSpecificOutput"]["additionalContext"], "The agent is told the owner decides.")

    def import_memory(self, *args, cwd=None):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        r = subprocess.run([sys.executable, SCRIPT, "import-memory", *args], text=True, env=env, capture_output=True, timeout=30, cwd=cwd)
        return r.returncode, r.stdout

    def test_import_is_a_dry_run_until_applied_with_a_backup_and_deletes_nothing(self):
        own = "- [Mac shell traps](mac-shell.md) - zsh\n- The PC sleeps at 2am.\n"
        files = [("mac-shell.md", "---\nname: mac-shell\nmetadata:\n  type: feedback\n---\nUse command rm.\n"),
                 ("omar.md", "---\nname: omar\ntype: user\n---\nOmar likes short answers.\n"),
                 ("release.md", "---\nname: release\ntype: project\n---\nOmar says when.\n"),
                 ("tabs.md", "---\nname: tabs\ntype: feedback\n---\nTabs in PHP.\n")]
        d = self.memory_folder(own, files)
        sub = self.repo(remote="git@github.com:o/r.git")
        code, out = self.import_memory(d, "--cwd", sub)
        self.assertEqual(0, code, out)
        self.assertIn("mac-shell.md: a preference for APP\n", out, "The project by its key, as Dispatch names it (DSP-113).")
        self.assertIn("omar.md: a preference for APP\n", out, "Type user too: every memory is the project's (DSP-173).")
        self.assertNotIn("everywhere", out)
        self.assertIn("Dry run for APP: nothing was changed.", out)
        self.assertIn("release.md: a note in the project\n", out)
        self.assertIn("These look like they are about you or your machines rather than APP: mac-shell.md, omar.md. ", out,
                      "Those that look person-wide are asked about before --apply (decision #266).")
        self.assertIn("belongs in your own ~/.claude/CLAUDE.md instead: put it there yourself, then leave it out with --skip.", out)
        self.assertEqual(own, self.read(os.path.join(d, "MEMORY.md")), "A dry run changes nothing.")
        self.assertEqual([], Server.calls)
        self.assertEqual((1, True), (lambda r: (r[0], "--apply needs --backup-to DIR" in r[1]))(self.import_memory(d, "--cwd", sub, "--apply")), "--apply needs --backup-to.")
        self.assertEqual([], Server.calls, "and files nothing without one.")
        self.assertEqual(2, self.import_memory(d, "--cwd", sub, "--everywhere", "omar.md")[0], "No memory is everywhere.")

        backups = tempfile.mkdtemp()
        out = self.import_memory(d, "--cwd", sub, "--skip", "omar.md")[1]
        self.assertIn("omar.md: skipped, left where it is.", out)
        self.assertIn("rather than APP: mac-shell.md. ", out)
        code, out = self.import_memory(d, "--cwd", sub, "--skip", "omar.md", "--apply", "--backup-to", backups)
        self.assertEqual(0, code, out)
        copy = os.path.join(backups, os.listdir(backups)[0])
        self.assertEqual(own, self.read(os.path.join(copy, "MEMORY.md")), "The whole folder is copied first.")
        self.assertEqual(["MEMORY.md", "mac-shell.md", "omar.md", "release.md", "tabs.md"], sorted(os.listdir(copy)))
        self.assertEqual(["mac-shell.md", "release.md", "tabs.md", "MEMORY.md"], [c[3]["file"] for c in Server.calls], "Each file not skipped, then the old MEMORY.md for its own lines.")
        self.assertEqual(["mac-shell.md", "omar.md", "release.md", "tabs.md"], Server.calls[-1][3]["files"], "A pointer to a skipped file isn't kept as a memory either.")
        self.assertFalse(any("everywhere" in c[3] for c in Server.calls), "Nothing is sent as everywhere.")
        self.assertEqual(Server.memory["text"], self.read(os.path.join(d, "MEMORY.md")))
        self.assertEqual(["MEMORY.md", "mac-shell.md", "omar.md", "release.md", "tabs.md"], sorted(os.listdir(d)), "No file is deleted, skipped or not.")
        self.wrote(os.path.join(d, "mac-shell.md"), sub, tool="Edit")
        self.assertEqual(5, len(Server.calls), "Imported: from now on what agents write there is filed.")

    def test_import_stops_before_anything_when_the_repo_is_no_project_s(self):
        d = self.memory_folder("- a line\n", [("tabs.md", "---\nname: tabs\ntype: feedback\n---\nTabs in PHP.\n")])
        sub = self.repo(remote="git@github.com:o/not-in-dispatch.git")
        Server.memory = {"project": None, "text": ""}
        backups = tempfile.mkdtemp()
        for extra in ([], ["--apply", "--backup-to", backups]):
            code, out = self.import_memory(d, "--cwd", sub, *extra)
            self.assertEqual(1, code, out)
            self.assertIn("git@github.com:o/not-in-dispatch.git is no Dispatch project's repo: set a project's repo with update_project first.", out)
            self.assertNotIn("would", out)
            self.assertNotIn("tabs.md", out, "No report of what would go where.")
        self.assertEqual([], os.listdir(backups), "Nothing is copied.")
        self.assertEqual([], Server.calls, "Nothing is filed.")
        self.assertTrue(any("memory-file" in g[0] and "remote" in g[0] for g in Server.gets), "Dispatch was asked.")

    def test_import_stops_when_dispatch_does_not_answer(self):
        d = self.memory_folder("- a line\n", [("tabs.md", "---\nname: tabs\ntype: feedback\n---\nTabs in PHP.\n")])
        sub = self.repo(remote="git@github.com:o/r.git")
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5", DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL="http://127.0.0.1:9/wp-json/mcp/dispatch")  # nothing listens there
        r = subprocess.run([sys.executable, SCRIPT, "import-memory", d, "--cwd", sub], text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(1, r.returncode, r.stdout)
        self.assertIn("Dispatch didn't answer", r.stdout)

    # A project's transcripts (DSP-107): sent at session end only when the project keeps them, scrubbed here first.

    KEY = base64.b64encode(b"omar:abcd EFGH ijkl MNOP qrst UVWX").decode()  # a made-up app password

    def session_end(self, cwd, session="sess-1"):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY=self.KEY, DISPATCH_AGENT="app dev 1",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        event = {"hook_event_name": "SessionEnd", "session_id": session, "transcript_path": self.transcript, "cwd": cwd, "reason": "exit"}
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)
        return [c for c in Server.calls if "transcript-upload" in c[0]]

    def said(self, *extra):
        self.write(self.transcript, [
            json.dumps({"type": "user", "timestamp": "2026-12-01T10:00:00Z", "message": {"content": "Take APP-7. My key is " + self.KEY}}),
            use("c", "mcp__dispatch__check_out", {"key": "app-7"}),
            result("c", "{}"),
            use("b", "Bash", {"command": "curl -H 'Authorization: Basic " + "Zm9vOmJhcmJhemJhcXV4" + "' https://example.org"}),
            json.dumps({"type": "assistant", "timestamp": "2026-12-01T10:05:00Z", "message": {"content": [
                {"type": "text", "text": "Done; the app password abcdEFGHijklMNOPqrstUVWX is not printed."}]}}),
            *extra])

    def test_with_the_switch_off_nothing_goes_over_the_network(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.said()
        self.assertEqual([], self.session_end(sub), "Never told the project keeps them: nothing.")
        self.assertEqual([], Server.gets, "Not even a question to Dispatch.")
        self.compaction("SessionStart", "startup", cwd=sub)  # Server.answer has no transcripts: off
        Server.gets = []
        self.assertEqual([], self.session_end(sub))
        self.assertEqual([], Server.gets)
        Server.answer = dict(Server.answer, transcripts=True)
        self.compaction("SessionStart", "startup", cwd=sub)
        Server.answer = dict(Server.answer, transcripts=False)
        self.compaction("SessionStart", "resume", cwd=sub)
        Server.gets = []
        self.assertEqual([], self.session_end(sub), "Turned off since: nothing.")
        self.assertEqual([], Server.gets)

    def test_with_the_switch_on_the_session_is_sent_condensed_and_scrubbed(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.said()
        Server.answer = dict(Server.answer, transcripts=True)
        self.compaction("SessionStart", "startup", cwd=sub)
        calls = self.session_end(sub)
        self.assertEqual(1, len(calls))
        path, auth, agent, sent = calls[0]
        text = gzip.decompress(base64.b64decode(sent["gzip"])).decode()
        self.assertEqual(("sess-1", "git@github.com:o/r.git", ["APP-7"], "2026-12-01T10:00:00Z", "2026-12-01T10:05:00Z", False),
                         (sent["session"], sent["remote"], sent["stories"], sent["started_at"], sent["ended_at"], sent["cut"]))
        self.assertIn("user: Take APP-7. My key is [secret]", text)
        for secret in (self.KEY, "Zm9vOmJhcmJhemJhcXV4", "abcdEFGHijklMNOPqrstUVWX", "abcd EFGH"):
            self.assertNotIn(secret, text, "This machine's key in any form, and an Authorization header, never leave it.")
        self.assertIn("tool Bash:", text)

    def test_a_transcript_with_a_secret_it_cant_remove_is_not_sent(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.said(json.dumps({"type": "user", "timestamp": "2026-12-01T10:06:00Z", "message": {"content": "gh" + "p_" + "abcdefghijklmnopqrstu"}}))
        Server.answer = dict(Server.answer, transcripts=True)
        self.compaction("SessionStart", "startup", cwd=sub)
        self.assertEqual([], self.session_end(sub))

    def test_a_long_transcript_is_cut_to_fit_saying_so(self):
        text = "".join(f"{i} {os.urandom(8).hex()}\n" for i in range(4000))
        data, cut = hook_module().fit(text, 20000)
        self.assertTrue(cut)
        self.assertLessEqual(len(data), 20000)
        kept = gzip.decompress(data).decode()
        self.assertTrue(text.startswith(kept.rsplit("\n[cut here", 1)[0]))
        self.assertRegex(kept, r"\n\[cut here to fit Dispatch's 0.02 MB cap: \d+ of \d+ characters kept\]$")
        self.assertEqual((text, False), (gzip.decompress(hook_module().fit(text)[0]).decode(), hook_module().fit(text)[1]))

    # A session's agent name without DISPATCH_AGENT (DSP-101).

    def event(self, event, agent=None):
        env = dict(os.environ, HOME=self.home, USERPROFILE=self.home, DISPATCH_KEY="a2V5",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        env.pop("DISPATCH_AGENT", None)
        if agent is not None:
            env["DISPATCH_AGENT"] = agent
        event = dict({"session_id": "sess-1", "transcript_path": self.transcript, "cwd": self.home}, **event)
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=30)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout.strip()

    def call(self, tool_input, agent=None, session="sess-1", agent_id=None):
        """What the PreToolUse hook does with a Dispatch call: None when it lets it through as it is, else the reason it
        refused it. It never changes a call's input (DSP-163): auto mode refuses a call a hook rewrote."""
        event = {"hook_event_name": "PreToolUse", "tool_name": "mcp__dsp__check_out", "tool_input": tool_input, "session_id": session}
        if agent_id:
            event["agent_id"] = agent_id
        out = self.event(event, agent)
        if not out:
            return None
        said = json.loads(out)["hookSpecificOutput"]
        self.assertNotIn("updatedInput", said, "The hook changed a call's input.")
        self.assertEqual("deny", said["permissionDecision"])
        return said["permissionDecisionReason"]

    def test_a_session_with_no_name_is_handed_one_and_passes_it_on_every_call(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        out = self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub})
        self.assertIn('Your agent name in Dispatch is "APP dev 2" (handed out by Dispatch as a start)', out)
        self.assertIn('Pass agent: "APP dev 2" on every Dispatch call.', out)
        self.assertIn("pass that as agent instead", out, "The briefing says how to change it.")
        self.assertIn('A subagent you start for Dispatch work passes agent: "<your agent name>" and helper', out, "And how a lead's subagents work (DSP-163).")
        named = [c for c in Server.calls if "agent-name" in c[0]]
        self.assertEqual([("git@github.com:o/r.git", "dispatch hook")], [(c[3]["remote"], c[2]) for c in named])
        self.assertEqual("APP dev 2", Server.brief_agents[-1], "The briefing is asked for under the new name.")
        self.assertIn('pass agent: "APP dev 2"', self.call({"key": "APP-7"}), "A call without the name is refused, naming it.")
        self.assertIsNone(self.call({"key": "APP-7", "agent": "APP dev 2"}), "Sent again with it, it goes through unchanged.")
        self.assertIn('pass agent: "APP dev 2"', self.call({"key": "APP-8"}),
                      "Claude Code's MCP calls are stateless, so Dispatch can't remember it: every call carries it.")
        self.assertIn('pass agent: "APP dev 2"', self.call({"key": "APP-8", "helper": "dev 1"}))
        for source in ("compact", "resume"):
            self.assertIn('"APP dev 2"', self.event({"hook_event_name": "SessionStart", "source": source, "cwd": sub}))
        self.assertEqual(1, len([c for c in Server.calls if "agent-name" in c[0]]), "Compaction and resume keep it: none handed out again.")
        self.assertIsNone(self.call({"key": "APP-7"}, session="another"), "A session with no name the hook knows goes as it is.")
        self.assertEqual("", self.event({"hook_event_name": "PreToolUse", "tool_name": "Bash", "tool_input": {"command": "ls"}}), "Only Dispatch calls.")

    def test_a_name_given_wins_from_then_on_and_a_rename_after_it(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub})
        self.assertIsNone(self.call({"key": "APP-7", "agent": "dispatch dev 1"}), "The call's own name goes as it is.")
        self.assertIsNone(self.call({"key": "APP-7", "agent": "y" * 101}), "Even one Dispatch would refuse: Dispatch says why.")
        self.assertIn('pass agent: "dispatch dev 1"', self.call({"key": "APP-8"}), "and is the session's from then on.")
        self.assertIn('"dispatch dev 1" (the name you were given)', self.event({"hook_event_name": "SessionStart", "source": "compact", "cwd": sub}))
        self.write(self.transcript, [json.dumps({"type": "custom-title", "customTitle": "the  renamed one", "sessionId": "sess-1"})])
        self.assertIn('pass agent: "the renamed one"', self.call({"key": "APP-7"}), "/rename after it wins.")
        self.assertIsNone(self.call({"key": "APP-7", "agent": "told again"}))
        self.assertIn('pass agent: "told again"', self.call({"key": "APP-7"}), "A name given after the rename wins.")

    def test_a_session_s_own_name_comes_before_a_handed_out_one(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.write(self.transcript, [json.dumps({"type": "agent-name", "agentName": "pc dev", "sessionId": "sess-1"})])
        self.assertIn('"pc dev" (this session\'s name)', self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub}))
        self.assertEqual([], [c for c in Server.calls if "agent-name" in c[0]])

    def test_a_subagent_s_call_without_helper_is_refused_once_naming_one(self):  # DSP-160, DSP-163
        sub = self.repo(remote="git@github.com:o/r.git")
        self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub})  # the session is "APP dev 2"
        self.call({"key": "APP-1", "agent": "APP dev 2"})
        sub_call = lambda tool_input, agent=None: self.call(tool_input, agent, agent_id="add52c9e75fd9eb17")
        said = sub_call({"key": "APP-7"})
        self.assertIn('you are a subagent of APP dev 2, so pass agent: "APP dev 2" (your lead) and helper: "sub add52c9e"', said, "No name: one from its agent_id.")
        self.assertNotIn("leave agent out", said)
        self.assertIn('and helper: "mc subagent 1"', sub_call({"key": "APP-7", "agent": "mc subagent 1"}), "The name it passed, as its helper name.")
        self.assertIn('and helper: "mc sub 1"', sub_call({"key": "APP-7", "agent": "mc_sub.1"}), "Tidied to what Dispatch takes.")
        self.assertIn('and helper: "sub add52c9e"', sub_call({"key": "APP-7", "agent": "app DEV 2"}), "The session's own name isn't a helper's.")
        both = 'pass agent: "APP dev 2" (your lead) and helper: "dev 1" on this'
        self.assertIn(both, sub_call({"key": "APP-7", "helper": "dev 1"}), "helper alone would go by the key's name (DSP-256).")
        self.assertIn(both, sub_call({"key": "APP-7", "helper": "dev 1", "agent": "x"}), "So would another name.")
        self.assertIsNone(sub_call({"key": "APP-7", "helper": "dev 1", "agent": "APP dev 2"}), "With both it goes through unchanged.")
        self.assertIsNone(self.call({"key": "APP-7", "helper": "dev 1"}, session="another", agent_id="add52c9e75fd9eb17"), "A session with no name the hook knows: helper is enough.")
        self.assertIn('pass agent: "APP dev 2"', self.call({"key": "APP-8"}), "Nothing a subagent passed renamed the session.")
        self.assertIn('subagent of app lead, so pass helper: "mc 1"', sub_call({"key": "APP-7", "agent": "mc 1"}, agent="app lead"), "With DISPATCH_AGENT too.")
        self.assertIsNone(sub_call({"key": "APP-7", "helper": "mc 1"}, agent="app lead"))

    CORE = "Dispatch core memory for APP (the rules every agent here keeps; item 1 binds you; only the owner, or the lead at the owner's word, changes it with core_memory):\n1. Only edit the Dispatch core memories or presets with the user's explicit permission\n2. Tests run headless."

    def test_the_start_line_leads_with_the_core_memory_whole_at_every_start(self):  # DSP-168
        Server.answer = {"project": "APP", "text": self.CORE + "\nDispatch: APP (Example App). Next step: take APP-7."}
        sub = self.repo(dispatch_file="APP\n")
        for source in ("startup", "resume", "clear", "compact"):
            out = self.event({"hook_event_name": "SessionStart", "source": source, "cwd": sub}, agent="app dev 1")
            self.assertTrue(out.startswith(self.CORE + "\nDispatch: APP (Example App)."), f"{source}: the core memory first, whole, then the rest.")

    def test_a_subagent_s_first_dispatch_call_carries_the_core_memory_once(self):  # DSP-168
        sub = self.repo(dispatch_file="APP\n")
        self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub}, agent="app lead")
        helper_call = lambda agent_id, inp=None, session="sess-1": self.event(
            {"hook_event_name": "PreToolUse", "tool_name": "mcp__dsp__get_story", "tool_input": inp or {"key": "MC-3", "helper": "dev 1"},
             "agent_id": agent_id, "session_id": session}, agent="app lead")
        self.assertEqual("", helper_call("a1"), "Dispatch gave no list: nothing, and it is asked again next time.")
        Server.core = {"project": "APP", "count": 2, "core_memory": [
            {"n": 1, "text": "Only edit the Dispatch core memories or presets with the user's explicit permission", "fixed": True, "by": {"agent": "Dispatch"}, "at": "x"},
            {"n": 2, "text": "Tests run headless.", "by": {"agent": "app lead"}, "at": "x"}]}
        said = json.loads(helper_call("a1"))["hookSpecificOutput"]
        self.assertEqual({"hookEventName": "PreToolUse", "additionalContext": self.CORE}, said, "Beside the call's answer; the call goes as it is.")
        asked = [c for c in Server.calls if "/core-memory/" in c[0]]
        self.assertEqual([{"project": "APP"}] * 2, [c[3] for c in asked], "The session's project, not the call's.")
        self.assertEqual("app lead", asked[-1][2])
        self.assertEqual("", helper_call("a1"), "Once per subagent.")
        self.assertEqual("", helper_call("a1", {"key": "APP-8", "helper": "dev 1"}))
        self.assertIn(self.CORE.split("\n")[1], helper_call("a2"), "Another subagent gets it on its first call.")
        self.assertIn("Dispatch core memory for APP", helper_call("a1", session="sess-2"), "In another session, again; that session's project is the call's.")
        self.assertEqual({"project": "MC"}, [c for c in Server.calls if "/core-memory/" in c[0]][-1][3])
        self.assertEqual("", self.event({"hook_event_name": "PreToolUse", "tool_name": "mcp__dsp__get_story", "tool_input": {"key": "APP-7"}}, agent="app lead"),
                         "The session itself: the start line has it.")
        self.assertIn("pass helper", helper_call("a3", {"key": "APP-7"}), "A subagent without helper is refused, and gets it once it passes one.")
        self.assertIn("Dispatch core memory", helper_call("a3"))

    def test_dispatch_agent_and_a_call_s_own_name_are_never_overridden(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        out = self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub}, agent="app dev 1")
        self.assertNotIn("Your agent name", out, "With DISPATCH_AGENT nothing changes.")
        self.assertIn("A subagent you start for Dispatch work passes agent", out, "But a lead still learns how its subagents work.")
        self.assertEqual([], [c for c in Server.calls if "agent-name" in c[0]])
        for inp in ({"key": "APP-7"}, {"key": "APP-7", "helper": "dev 1"}, {"key": "APP-7", "agent": "x"}):
            out = self.event({"hook_event_name": "PreToolUse", "tool_name": "mcp__dispatch__check_out", "tool_input": inp}, agent="app dev 1")
            self.assertEqual("", out, f"DISPATCH_AGENT set: {inp} goes as it is.")
        self.assertEqual("", self.event({"hook_event_name": "PreToolUse", "tool_name": "Bash", "tool_input": {"command": "ls"}}))

    def test_it_fails_open(self):
        os.makedirs(os.path.join(self.home, ".config", "dispatch"), exist_ok=True)
        with open(os.path.join(self.home, ".config", "dispatch", "agent-names.json"), "w") as f:
            f.write('{"sess-1": "not what it expects"')
        self.assertIsNone(self.call({"key": "APP-7"}), "A broken state file: the call goes as it is.")
        self.assertEqual("", self.event({"hook_event_name": "PreToolUse", "tool_name": "mcp__dispatch__whoami", "tool_input": "not a dict"}))
        self.assertIsNone(self.call({}, session=""))

    def test_tokens_go_under_the_session_s_name(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.event({"hook_event_name": "SessionStart", "source": "startup", "cwd": sub})
        Server.calls = []
        self.run_hook("check_out", self.story("APP-7", "active"), agent=None, session="sess-1")
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:00Z", 1, 2, 3, 4))
        self.run_hook("check_in", self.story("APP-7", "review"), agent=None, session="sess-1")
        path, auth, agent, sent = Server.calls[0]
        self.assertEqual(("record-tokens", "APP dev 2"), (path.split("/")[-2], agent))

    def test_a_session_in_a_project_s_repo_gets_its_briefing(self):
        sub = self.repo(remote="git@github.com:o/r.git", dispatch_file="# the Dispatch project\nproject: APP\n")
        out = self.compaction("SessionStart", "startup", cwd=sub)
        self.assertEqual("Dispatch: APP (Example App). Next step: take APP-7.\n" + hook_module().SUBAGENTS + "\n" + hook_module().LESSONS, out)
        self.assertIn("The project's CLAUDE.md and core memory change only when the owner asks.", out, "Lessons go to Dispatch (DSP-171).")
        path, auth = Server.gets[0]
        self.assertIn("/wp-json/wp-abilities/v1/abilities/dispatch/session-briefing/run?input%5Bproject%5D=APP", path,
                      "The .dispatch file comes before the git remote.")
        self.assertEqual("Basic a2V5", auth)
        out = self.compaction("SessionStart", "compact", cwd=sub)
        self.assertTrue(out.startswith("Dispatch: APP") and out.endswith("File it now."), out)

    def test_the_git_remote_names_the_project_when_there_is_no_dispatch_file(self):
        sub = self.repo(remote="git@github.com:o/r.git")
        self.assertIn("Dispatch: APP", self.compaction("SessionStart", "resume", cwd=sub))
        self.assertIn("input%5Bremote%5D=git%40github.com%3Ao%2Fr.git", Server.gets[0][0])

    def test_outside_a_dispatch_project_nothing_is_added(self):
        self.assertEqual("", self.compaction("SessionStart", "startup", cwd=self.repo()), "No repo: nothing.")
        self.assertEqual([], Server.gets, "No repo: Dispatch isn't even asked.")
        Server.answer = {"project": None, "text": ""}
        sub = self.repo(remote="https://example.org/other.git")
        self.assertEqual("", self.compaction("SessionStart", "startup", cwd=sub))
        self.assertEqual("", self.compaction("SessionStart", "compact", cwd=sub), "No reminder outside Dispatch.")
        self.assertEqual(1, len(Server.gets), "A repo that is no project's is asked about once a day, not at every start.")

    def test_replies_written_before_the_check_out_are_not_read(self):
        # Dated in the future, so only the byte offset taken at check-out keeps it out (the hook never rereads the
        # whole transcript; DSP-100).
        self.write(self.transcript, reply("m0", "2099-01-01T00:00:00Z", 999, 999, 999, 999))
        self.run_hook("check_out", self.story("APP-7", "active"))
        self.write(self.transcript, reply("m1", "2099-01-01T00:00:01Z", 1, 2, 3, 4))
        self.run_hook("check_in", self.story("APP-7", "review"))
        self.assertEqual((1, 2), (Server.calls[0][3]["input"], Server.calls[0][3]["output"]))



if __name__ == "__main__":
    unittest.main()


FAKE_CLAUDE = r"""#!/usr/bin/env python3
# Stands in for the claude command: mcp add-json and mcp remove on $HOME/.claude.json, each call logged.
import json, os, sys
home = os.environ["HOME"]
with open(os.path.join(home, "claude-args"), "a") as f:
    f.write(" ".join(sys.argv[1:3]) + " " + sys.argv[3] + "\n")
if os.path.exists(os.path.join(home, "claude-fails")):
    sys.exit(1)
path = os.path.join(home, ".claude.json")
data = json.load(open(path))
if sys.argv[2] == "add-json":
    data["mcpServers"][sys.argv[3]] = json.loads(sys.argv[4])
elif sys.argv[2] == "remove":
    data["mcpServers"].pop(sys.argv[3])
json.dump(data, open(path, "w"), indent=2)
"""


class MoveToDspTest(unittest.TestCase):
    """A machine set up before DSP-145 moves its connection to "dsp" at session start, or is told to repair."""

    OLD = {"type": "http", "url": "https://x.example/wp-json/mcp/dispatch",
           "headers": {"Authorization": "Basic ${DISPATCH_KEY}", "X-Dispatch-Agent": "${DISPATCH_AGENT:-}"}}
    THEIRS = {"matcher": "Bash", "hooks": [{"type": "command", "command": "their-hook"}]}

    def setUp(self):
        self.home = tempfile.mkdtemp()
        self.bin = os.path.join(self.home, "bin")
        os.makedirs(self.bin)
        claude = os.path.join(self.bin, "claude")
        with open(claude, "w") as f:
            f.write(FAKE_CLAUDE)
        os.chmod(claude, 0o755)
        self.put(".claude.json", {"numStartups": 9, "mcpServers": {"other": {"type": "stdio", "command": "o"}, "dispatch": self.OLD}})
        run = [{"type": "command", "command": 'python3 "~/.claude/hooks/dispatch-tokens.py"', "timeout": 30}]
        self.put(".claude/settings.json", {"model": "opus", "hooks": {
            "PreToolUse": [self.THEIRS, {"matcher": "mcp__dispatch__.*", "hooks": run}],
            "PostToolUse": [{"matcher": "mcp__dispatch__check_(out|out_next|in)|Write|Edit|Bash", "hooks": run}]}})

    def put(self, name, data):
        path = os.path.join(self.home, name)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as f:
            json.dump(data, f, indent=2)

    def get(self, name):
        with open(os.path.join(self.home, name)) as f:
            return json.load(f)

    def start(self, with_claude=True):
        path = (self.bin + os.pathsep if with_claude else "") + "/usr/bin:/bin"
        env = {"HOME": self.home, "USERPROFILE": self.home, "PATH": path, "DISPATCH_KEY": "FAKEKEY"}
        event = {"hook_event_name": "SessionStart", "source": "startup", "session_id": "s", "cwd": self.home,
                 "transcript_path": os.path.join(self.home, "s.jsonl")}
        r = subprocess.run([sys.executable, SCRIPT], input=json.dumps(event), text=True, env=env, capture_output=True, timeout=60)
        self.assertEqual(0, r.returncode, r.stderr)
        return r.stdout.strip()

    def calls(self):
        try:
            with open(os.path.join(self.home, "claude-args")) as f:
                return f.read().split("\n")[:-1]
        except OSError:
            return []

    def test_the_old_name_moves_to_dsp_through_claude_s_own_command_and_the_matchers_take_both(self):
        out = self.start()
        self.assertIn("Dispatch's connection was renamed dsp (the Claude app reserves dispatch). Restart Claude Code (quit the app and reopen it) to load dsp.", out)
        servers = self.get(".claude.json")["mcpServers"]
        self.assertEqual({"other": {"type": "stdio", "command": "o"}, "dsp": self.OLD}, servers, "The entry as written, ${...} kept.")
        self.assertEqual(["mcp add-json dsp", "mcp remove dispatch"], self.calls())
        hooks = self.get(".claude/settings.json")["hooks"]
        self.assertEqual([self.THEIRS["matcher"], "mcp__(dsp|dispatch)__.*"], [g["matcher"] for g in hooks["PreToolUse"]])
        self.assertEqual(["mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit|Bash"], [g["matcher"] for g in hooks["PostToolUse"]], "REST kept.")
        backups = sorted(os.listdir(os.path.join(self.home, ".config", "dispatch", "backups")))
        self.assertEqual({"claude.json", "settings.json"}, {b.rsplit(".", 1)[0] for b in backups}, backups)
        beside = [f for d in (self.home, os.path.join(self.home, ".claude")) for f in os.listdir(d) if f.startswith((".claude.json.", "settings.json."))]
        self.assertEqual([], beside, "Never beside the live file.")
        self.assertNotIn("dsp", self.start(), "Told once.")
        self.assertEqual(2, len(self.calls()), "Nothing more to do.")

    def test_marked_not_to_or_without_the_claude_command_it_says_to_repair_and_changes_nothing(self):
        os.makedirs(os.path.join(self.home, ".config", "dispatch"), exist_ok=True)
        marker = os.path.join(self.home, ".config", "dispatch", "no-auto-migrate")
        open(marker, "w").close()
        before = (self.get(".claude.json"), self.get(".claude/settings.json"))
        out = self.start()
        self.assertIn("still named dispatch, which the Claude app blocks", out)
        self.assertIn("download the setup from your Dispatch home and run it again", out)
        self.assertEqual(before, (self.get(".claude.json"), self.get(".claude/settings.json")), "The marker: nothing touched.")
        self.assertEqual([], self.calls())
        os.remove(marker)
        self.assertIn("still named dispatch", self.start(with_claude=False))
        self.assertEqual(before[0], self.get(".claude.json"), "No claude command: the config is left to the repair.")
        self.assertEqual([], self.calls())

    def test_a_failed_rename_says_to_repair_and_is_tried_again_only_the_next_day(self):
        open(os.path.join(self.home, "claude-fails"), "w").close()
        self.assertIn("still named dispatch", self.start())
        self.assertEqual(["mcp add-json dsp"], self.calls())
        self.assertIn("dispatch", self.get(".claude.json")["mcpServers"])
        self.assertIn("still named dispatch", self.start(), "Told every session until it's moved.")
        self.assertEqual(1, len(self.calls()), "Once a day.")
        os.remove(os.path.join(self.home, "claude-fails"))
        state = os.path.join(self.home, ".config", "dispatch", "renamed-dsp.json")
        with open(state, "w") as f:
            json.dump({"at": "2020-01-01T00:00:00Z"}, f)
        self.assertIn("renamed dsp", self.start(), "The next day: moved.")
        self.assertEqual({"other", "dsp"}, set(self.get(".claude.json")["mcpServers"]))

    def test_only_the_last_three_backups_are_kept_and_a_dispatch_entry_that_isn_t_ours_stays(self):
        hook = hook_module()
        hook.BACKUPS = os.path.join(self.home, "backups")
        live = os.path.join(self.home, ".claude.json")
        for i in range(5):
            with open(live, "w") as f:
                f.write(str(i))
            hook.back_up(live)
        kept = sorted(os.listdir(hook.BACKUPS))
        self.assertEqual(3, len(kept))
        texts = []
        for k in kept:
            with open(os.path.join(hook.BACKUPS, k)) as f:
                texts.append(f.read())
        self.assertEqual(["2", "3", "4"], texts, "The newest three.")
        self.put(".claude.json", {"mcpServers": {"dispatch": {"type": "stdio", "command": "someone-elses"}}})
        self.assertEqual("", self.start(), "Not Dispatch's: left alone, nothing said.")
        self.assertEqual([], self.calls())
