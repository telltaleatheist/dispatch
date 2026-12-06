"""Tests for clients/claude-code/bin/dispatch-watch. Run on the Mac: python3 -m unittest discover tests/watch"""
import http.server
import json
import os
import queue
import subprocess
import sys
import tempfile
import threading
import time
import unittest

SCRIPT = os.path.join(os.path.dirname(__file__), "..", "..", "clients", "claude-code", "bin", "dispatch-watch")


def event(eid, kind, story="DSP-24", text=None, agent="web", user="omar", subject=None):
    e = {"id": eid, "at": "2026-12-01T18:00:00Z", "kind": kind, "story": story, "title": "A story", "subject": subject,
         "from": None, "to": None, "text": text, "by": {"user": user, "agent": agent}, "override": False}
    return f"id: {eid}\nevent: {kind}\ndata: {json.dumps(e)}\n\n"


def cursor(c):
    return f"id: {c}\nevent: cursor\ndata: {c}\n\n"


class Server(http.server.BaseHTTPRequestHandler):
    """Answers each request with the next script: (status, [frames or ("wait", seconds)], extra headers)."""
    protocol_version = "HTTP/1.1"
    scripts = []
    calls = []
    times = []

    def do_GET(self):
        Server.calls.append((self.path, {k.lower(): v for k, v in self.headers.items()}))
        Server.times.append(time.time())
        status, parts, extra = Server.scripts.pop(0) if Server.scripts else (200, [("wait", 5), cursor(0)], {})
        self.send_response(status)
        ctype = "text/event-stream" if status == 200 else "application/json"
        self.send_header("Content-Type", extra.pop("Content-Type", ctype))
        for k, v in extra.items():
            self.send_header(k, v)
        self.send_header("Transfer-Encoding", "chunked")
        self.send_header("Connection", "close")
        self.end_headers()
        for part in parts:
            if isinstance(part, tuple):
                time.sleep(part[1])
                continue
            data = part.encode()
            self.wfile.write(f"{len(data):x}\r\n".encode() + data + b"\r\n")
            self.wfile.flush()
        self.wfile.write(b"0\r\n\r\n")
        self.close_connection = True

    def log_message(self, *a):
        pass


class WatchTest(unittest.TestCase):
    def setUp(self):
        self.home = tempfile.mkdtemp()
        self.srv = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Server)
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        Server.scripts, Server.calls, Server.times = [], [], []
        self.proc = None

    def tearDown(self):
        if self.proc and self.proc.poll() is None:
            self.proc.kill()
            self.proc.wait()
        if self.proc:
            self.proc.stdout.close()
        self.srv.shutdown()
        self.srv.server_close()

    def start(self, *args, key="a2V5"):
        env = dict(os.environ, HOME=self.home, DISPATCH_KEY=key, DISPATCH_AGENT="dispatch lead", DISPATCH_WATCH_RETRY="0.2",
                   DISPATCH_URL=f"http://127.0.0.1:{self.srv.server_port}/wp-json/mcp/dispatch")
        self.proc = subprocess.Popen([sys.executable, SCRIPT, *args], env=env, stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)
        self.lines = queue.Queue()
        threading.Thread(target=lambda: [self.lines.put(l.rstrip("\n")) for l in self.proc.stdout], daemon=True).start()

    def read(self, n, timeout=5):
        out = []
        for _ in range(n):
            out.append(self.lines.get(timeout=timeout))
        return out

    def assert_quiet(self, seconds=0.5):
        with self.assertRaises(queue.Empty):
            self.lines.get(timeout=seconds)

    def wait_calls(self, n, timeout=5):
        end = time.time() + timeout
        while len(Server.calls) < n and time.time() < end:
            time.sleep(0.02)
        self.assertGreaterEqual(len(Server.calls), n)

    def test_one_plain_line_per_event_as_it_arrives_and_nothing_else(self):
        Server.scripts = [(200, ["retry: 3000\n\n", ": hello\n\n", event(41, "comment", text="Looks\ngood  so far."),
                                 ("wait", 1.5), event(44, "question_answered", text="Yes, keep them.", agent="dispatch lead", subject="Q7"),
                                 ("wait", 3), cursor(50)], {})]
        self.start("--project", "DSP")
        t0 = time.time()
        self.assertEqual(["DSP-24 comment by omar on the website: Looks good so far."], self.read(1))
        self.assertLess(time.time() - t0, 1.4, "the first event is printed before the request ends")
        self.assertEqual(["DSP-24 question_answered Q7 by dispatch lead: Yes, keep them."], self.read(1))
        self.assertLess(time.time() - t0, 3.0, "each event is printed the moment it arrives")
        self.assert_quiet(1.0)  # retry, comments and the cursor frame print nothing
        path, headers = Server.calls[0]
        self.assertEqual("/wp-json/dispatch/v1/stream?project=DSP", path)
        self.assertEqual(("Basic a2V5", "dispatch lead", "text/event-stream"), (headers["authorization"], headers["x-dispatch-agent"], headers["accept"]))
        self.assertNotIn("last-event-id", headers)

    def test_it_reconnects_at_once_and_resumes_from_the_last_cursor(self):
        Server.scripts = [
            (200, [event(41, "comment", text="One."), cursor(45)], {}),
            (200, [event(47, "comment", text="Two.")], {}),  # dropped before its closing cursor
            (200, [event(48, "done"), cursor(52)], {}),
        ]
        self.start("--project", "DSP", "--since", "40")
        self.assertEqual(["DSP-24 comment by omar on the website: One.", "DSP-24 comment by omar on the website: Two.",
                          "DSP-24 done by omar on the website"], self.read(3))
        self.wait_calls(4)
        self.assertEqual(["40", "45", "47", "52"], [h.get("last-event-id") for _, h in Server.calls[:4]])
        self.assertLess(Server.times[1] - Server.times[0], 1.0, "after a request ends as it should, it reconnects at once")

    def test_a_watch_started_again_goes_on_from_the_cursor_file(self):
        saved = os.path.join(self.home, "cursor")
        Server.scripts = [(200, [event(41, "comment", text="One."), cursor(45)], {})]
        self.start("--project", "DSP", "--cursor-file", saved)
        self.assertEqual(["DSP-24 comment by omar on the website: One."], self.read(1))
        self.wait_calls(2)
        self.proc.kill()
        self.proc.wait()
        self.proc.stdout.close()
        self.assertEqual("45\n", open(saved).read())
        Server.calls = []
        self.start("--project", "DSP", "--cursor-file", saved)
        self.wait_calls(1)
        self.assertEqual("45", Server.calls[0][1].get("last-event-id"))

    def test_the_filters_go_to_the_server(self):
        Server.scripts = [(200, [cursor(1)], {})]
        self.start("--project", "DSP", "--story", "DSP-24", "--agent", "dev 1", "--kind", "comment", "--kind", "done,paused", "--people")
        self.wait_calls(1)
        self.assertEqual("/wp-json/dispatch/v1/stream?project=DSP&story=DSP-24&agent=dev+1&kinds=comment%2Cdone%2Cpaused&people=1",
                         Server.calls[0][0])

    def test_a_refusal_is_said_plainly_and_ends_it(self):
        Server.scripts = [(401, [json.dumps({"code": "dispatch_login_required", "message": "Dispatch needs credentials."})], {})]
        self.start("--project", "DSP")
        self.assertEqual(["dispatch-watch: Dispatch needs credentials."], self.read(1))
        self.assertEqual(1, self.proc.wait(timeout=5))

    def test_an_outage_is_said_once_then_it_carries_on(self):
        boom = (500, [json.dumps({"code": "x", "message": "Something broke."})], {})
        Server.scripts = [boom, boom, boom, (200, [event(60, "comment", text="Back.")], {})]
        self.start("--project", "DSP")
        self.assertEqual(["dispatch-watch: Dispatch answered 500: Something broke. Retrying.",
                          "DSP-24 comment by omar on the website: Back."], self.read(2))
        self.assertIsNone(self.proc.poll())

    def test_a_page_that_is_not_a_stream_is_not_taken_for_one(self):
        Server.scripts = [(200, ["<html>login</html>"], {"Content-Type": "text/html"}), (200, [event(70, "comment", text="Real.")], {})]
        self.start("--project", "DSP")
        self.assertEqual(["dispatch-watch: Dispatch didn't answer with an event stream (is the stream deployed?). Retrying.",
                          "DSP-24 comment by omar on the website: Real."], self.read(2))

    def test_no_key_is_said_plainly(self):
        self.start("--project", "DSP", key="")
        self.assertEqual(["dispatch-watch: DISPATCH_KEY is not set (and there's no ~/.config/dispatch/key); start a new terminal so it is loaded."], self.read(1))
        self.assertEqual(1, self.proc.wait(timeout=5))
        self.assertEqual([], Server.calls)

    def test_without_dispatch_key_the_key_file_is_used(self):
        os.makedirs(os.path.join(self.home, ".config", "dispatch"), exist_ok=True)
        with open(os.path.join(self.home, ".config", "dispatch", "key"), "w") as f:
            f.write("ZmlsZQ==\n")
        Server.scripts = [(200, [event(71, "comment", text="Hi.")], {})]
        self.start("--project", "DSP", key="")
        self.assertEqual(["DSP-24 comment by omar on the website: Hi."], self.read(1))
        self.assertEqual("Basic ZmlsZQ==", Server.calls[0][1]["authorization"], "The key file the Linux setup saves wasn't used.")


if __name__ == "__main__":
    unittest.main()
