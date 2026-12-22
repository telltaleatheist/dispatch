#!/usr/bin/env python3
"""Measures the tokens an agent uses on a Dispatch story, the way Dispatch's clock measures time.

A Claude Code PostToolUse hook on the dispatch check_out and check_in tools (and check_out_next, its name before tools_version 2):
  - check_out notes the moment and the session's transcript;
  - check_in adds up the usage in the transcript (and its subagents' transcripts) since then and sends it to
    Dispatch for that check-in (the record_tokens call, with the same key and agent name as the MCP server; with no
    DISPATCH_AGENT it sends no name, and Dispatch goes by the key's).

A review (DSP-119) is a stretch too: check_out(review: true) answers with reviewing "open", and the hook marks it; each
check-out or check-in answer lists the agent's reviews Dispatch has closed since (reviews_closed, with the moment each
closed; each in one answer only, DSP-174), and the hook sends each one's usage up to that moment, as a review. A review opened by reading a story in
Review (get_story, DSP-134) is listed with auto: the PreToolUse hook noted each get_story's transcript, and its usage
between the review's opening and closing is sent the same way (DSP-136).

A helper (a subagent working for a lead, DSP-50) puts `helper` on its calls, so its stretch is its own: the hook keeps
its mark under "<agent> / <helper>" and sends the helper with the tokens. Claude Code gives a subagent's tool calls an
`agent_id`, and that subagent writes its own transcript (<session>/subagents/agent-<agent_id>.jsonl), so a stretch
checked out inside a subagent counts only that transcript: not the lead's, not other helpers'.

No reply counts on two stretches (DSP-228), so a lead can hold its card for hours while helpers build and it reviews:
a helper's first check-out in its subagent transcript marks that transcript as the helper's (counted-elsewhere.json),
its stretches count it from its start, and its lead's stretches and reviews leave it out whole; a helper's stretch
counts only its own transcript, even when its lead checks it in. A review, once sent, has its span noted in each file
it read, and the agent's later stretches leave those spans out, and the span of a review still open too.

Each model reply is written to the transcript once per content block, every copy with the same usage, so replies are
counted once by message id. A stretch that spans two sessions, or a check-out the hook didn't see end, is sent marked
uncertain. A check-in with no check-out mark sends nothing: the story shows "not measured", never a guess.

Dispatch's own share (DSP-100): the same check-in also adds up what Dispatch itself put into the context: its calls and
their results, the skill and its reference files read, its tool definitions loaded through tool search and its MCP
instructions. The transcript has no per-item token counts, so the share is an estimate from bytes, calibrated on
Dispatch's own text: 2.9 bytes a token for JSON (its tool schemas measured 60,293 bytes for 20,730 tokens) and 3.8 for
prose (the skill's reference files). Each transcript is read on from where the last check-in in it stopped, so what
came before the first check-out (the skill, the briefing) lands on the first stretch, once, and nothing is counted
twice. Tool definitions loaded up front (tool search off) never appear in the transcript and aren't counted.

Transcripts are read from the byte where the stretch began, never whole each time.

Test runs (DSP-120): reading the same lines, it finds each Bash call that ran one of the project's test commands
(session_briefing names them; the usual ones until it has) and times it from the call to its result. Each run goes
with the stretch: its command (without anything set before it), its seconds, whether it was the whole suite or a part
(an argument like --filter or a path), and whether it passed when the test command was the last in the call, so the
call's exit code is the test's. A run in the background (DSP-130) is timed from its call to the completion notice
Claude Code writes in the transcript when it ends (<task-notification> with the call's id, its status and exit code),
and sent on its own with report_test_run: at the check-in when it ended within the stretch, otherwise kept in
pending-test-runs.json and sent at the first check-out, check-in or session end of that session that finds its notice.

The clock survives restarts (DSP-132): at session start in a Dispatch project it tells Dispatch the session has begun
(activity with start), which resumes the clock of each Active story the agent holds and answers a line for each, added
to the briefing ("You still hold APP-50; clock resumed"); the new session's transcript joins that story's stretch, so
its tokens count, without marking the stretch uncertain. While the session works it tells Dispatch so after an edit, at
most every PING_EVERY seconds, and once more at its end, so a held story isn't paused as quiet while the work goes on.

It keeps the skill and itself up to date (DSP-122): at session start, at most once an hour, it downloads the files that
changed on Dispatch, checks each against Dispatch's SHA-256 and renames it into place (update_client). Each of its
calls says what it runs in the X-Dispatch-Client header.

Before compaction (DSP-104), in a session that has checked a Dispatch story out or in, it
asks the summary to keep what the person said that isn't filed in Dispatch yet (Claude Code gives a PreCompact hook's
output to the summarizer). At session start, resume, clear and after compaction (SessionStart, whose output goes into
the agent's context) it puts in the project's short briefing (DSP-105): the project comes from a .dispatch file in the
repo, else its git remote; outside a Dispatch project it adds nothing. After compaction it adds the check-in's
reminder line too.

Stdlib only. It never blocks or fails the session: every problem is logged to ~/.config/dispatch/token-hook.log.
"""
import datetime as dt
import json
import os
import re
import sys

HOME = os.path.expanduser("~")
STATE_DIR = os.path.join(HOME, ".config", "dispatch")
MARKS = os.path.join(STATE_DIR, "token-marks.json")
LOG = os.path.join(STATE_DIR, "token-hook.log")
CHECKED_IN = ("review", "paused", "ready")
JSON_BYTES_PER_TOKEN = 2.9
PROSE_BYTES_PER_TOKEN = 3.8
SEEN = os.path.join(STATE_DIR, "token-seen.json")  # per transcript, how far Dispatch's share has been counted
TRANSCRIPT_PROJECTS = os.path.join(STATE_DIR, "transcript-projects.json")  # repos whose project keeps transcripts (DSP-107)
MISSES = os.path.join(STATE_DIR, "session-misses.json")
DISPATCH_REPOS = os.path.join(STATE_DIR, "dispatch-repos.json")  # git remotes that are a Dispatch project's, and its key (DSP-171)
INSTRUCTION_FILES = ("claude.md", "claude.local.md")  # a project's instructions for its agents: an agent's edit asks first
TEST_COMMANDS = os.path.join(STATE_DIR, "test-commands.json")  # each project's test commands, from its session briefing (DSP-120)
DEFAULT_TEST_COMMANDS = ("bin/test", "phpunit", "vendor/bin/phpunit", "pytest", "python -m pytest", "python3 -m pytest", "npm test",
                         "npm run test", "yarn test", "cargo test", "go test", "ctest")  # TestRuns::DEFAULTS on the server
PENDING_RUNS = os.path.join(STATE_DIR, "pending-test-runs.json")  # background test runs not finished at their check-in (DSP-130)
NOTICE_ID = re.compile(rb"<tool-use-id>([A-Za-z0-9_-]+)</tool-use-id>")
NOTICE_STATUS = re.compile(rb"<status>([a-z_]+)</status>")
NOTICE_EXIT = re.compile(rb"exit code (-?\d+)")
COUNTED = os.path.join(STATE_DIR, "counted-elsewhere.json")  # helpers' own transcripts and reviews' spans, counted once (DSP-228)
READS = os.path.join(STATE_DIR, "review-reads.json")  # get_story calls that may have opened a review: where to measure it (DSP-136)
ACTIVITY = os.path.join(STATE_DIR, "activity.json")  # sessions in a Dispatch project, and when each last said it was working (DSP-132)
PING_EVERY = 600
HELPERS_TOLD = os.path.join(STATE_DIR, "helpers-told.json")  # subagents shown the core memory, by session|agent_id (DSP-168)
NAMES = os.path.join(STATE_DIR, "agent-names.json")  # each session's agent name, when DISPATCH_AGENT gives none (DSP-101)
SESSION = {"agent": "", "project": ""}  # this run's agent name: DISPATCH_AGENT, else the session's (main sets it)  # git remotes that are no project's, and when that was asked
MEMORY_FOLDERS = os.path.join(STATE_DIR, "memory-folders.json")  # memory folders whose MEMORY.md Dispatch writes (DSP-87)
MEMORY_MARKER = "<!-- dispatch-memory:"
SKILL_DIR = ("/skills/dispatch/", "\\skills\\dispatch\\")
CLAUDE_HOME = os.path.join(HOME, ".claude")  # where the installers put the skill and this hook
CLIENT_CHECK = os.path.join(STATE_DIR, "client-check.json")  # the last update check: when, the version, how it went
CLIENT_HEADER = "X-Dispatch-Client"
UPDATE_EVERY = 3600
CLIENT_FILE_BYTES = 2_000_000
CLIENT_NAME = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]*")
MOVE_STATE = os.path.join(STATE_DIR, "renamed-dsp.json")  # the move of the connection to "dsp" (DSP-145): tries, done, told
NO_AUTO_MOVE = os.path.join(STATE_DIR, "no-auto-migrate")  # present: never change the config, only say to repair
BACKUPS = os.path.join(STATE_DIR, "backups")
BACKUPS_KEPT = 3
# The hook's matchers before and after the move; during it they take both names (install-settings.py has the same).
MATCHERS = {"PreToolUse": ("mcp__dispatch__.*", "mcp__(dsp|dispatch)__.*"),
            "PostToolUse": ("mcp__dispatch__check_(out|out_next|in)|Write|Edit", "mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit")}


def log(msg):
    try:
        os.makedirs(STATE_DIR, exist_ok=True)
        if os.path.exists(LOG) and os.path.getsize(LOG) > 200_000:
            os.replace(LOG, LOG + ".old")
        with open(LOG, "a", encoding="utf-8") as f:
            f.write(f"{now_iso()} {msg}\n")
    except OSError:
        pass


def now_iso():
    return dt.datetime.now(dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%S.%fZ")


def parse_ts(s):
    try:
        return dt.datetime.fromisoformat(str(s).replace("Z", "+00:00"))
    except ValueError:
        return None


def load_marks(path=MARKS):
    try:
        with open(path, encoding="utf-8") as f:
            return json.load(f)
    except (OSError, ValueError):
        return {}


def save_marks(marks, path=MARKS):
    import tempfile  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    os.makedirs(STATE_DIR, exist_ok=True)
    fd, tmp = tempfile.mkstemp(dir=STATE_DIR, prefix=".marks-")
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        json.dump(marks, f, indent=1)
    os.replace(tmp, path)


def story_of(response):
    """The story in a tool response, however the MCP result arrives: an object, a JSON string, or content blocks."""
    def walk(x):
        if isinstance(x, dict):
            if "key" in x and "status" in x:
                return x
            for k in ("structuredContent", "content", "result"):
                if k in x:
                    found = walk(x[k])
                    if found:
                        return found
            if x.get("type") == "text":
                return walk(x.get("text"))
        elif isinstance(x, list):
            for item in x:
                found = walk(item)
                if found:
                    return found
        elif isinstance(x, str):
            try:
                return walk(json.loads(x))
            except ValueError:
                return None
        return None
    return walk(response)


def transcripts(path):
    """A session transcript and its subagents' transcripts. (A subagent's own transcript has none: it counts alone.)"""
    import glob  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    out = [path] if path and os.path.exists(path) else []
    if path:
        out += sorted(glob.glob(os.path.join(path[:-len(".jsonl")] if path.endswith(".jsonl") else path, "subagents", "*.jsonl")))
    return out


def size(path):
    try:
        return os.path.getsize(path)
    except OSError:
        return 0


def lines_from(path, offset, where):
    """Streams the transcript's complete lines (as bytes) from byte `offset` on; a line cut by the offset is skipped.
    Sets where["end"] to the byte after the last complete line, where the next reading starts. Transcripts can be
    gigabytes, so nothing is read whole."""
    where["end"] = offset
    try:
        f = open(path, "rb")
    except OSError:
        return
    with f:
        end = f.seek(0, os.SEEK_END)
        if offset > end:
            offset = 0  # the file was replaced: read it all
        pos = max(offset - 1, 0)
        f.seek(pos)
        if offset:
            pos += len(f.readline())  # the rest of a cut line, or the newline that ends the line before
        where["end"] = pos
        while pos < end:
            raw = f.readline()
            if not raw.endswith(b"\n"):
                break  # still being written: read it next time
            pos += len(raw)
            where["end"] = pos
            yield raw


STAMP = re.compile(rb'"timestamp"\s*:\s*"([^"]+)"')
BUSY_GAP = 15 * 60  # a pause shorter than this between two transcript entries is work; a longer one is a wait (DSP-46)


COUNTED_DAYS = 30


def note_counted(helper_file="", review_files=(), since="", until=""):
    """Records what a stretch counts that no other may (DSP-228): a subagent transcript that checked out a story of its
    own (a helper's), whole; or the span of a review just sent, in each file it read. Kept COUNTED_DAYS."""
    counted = load_marks(COUNTED)
    old = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=COUNTED_DAYS)
    helpers = {p: at for p, at in counted.get("helpers", {}).items() if (parse_ts(at) or old) > old}
    reviews = {p: [s for s in spans if (parse_ts(s[1]) or old) > old] for p, spans in counted.get("reviews", {}).items()}
    if helper_file:
        helpers[helper_file] = now_iso()
    for p in review_files:
        reviews.setdefault(p, []).append([since, until or now_iso()])
    save_marks({"helpers": helpers, "reviews": {p: s for p, s in reviews.items() if s}}, COUNTED)


def counted_elsewhere(paths, own=(), who=""):
    """What other stretches count in `paths`, as usage_since's skip (DSP-228). A lead holding a card while its helpers
    build theirs, or while it reviews, would otherwise count their work again: each helper's own transcript is left out
    whole (but a helper's own stretch, in `own`), and so are the spans of reviews already sent and of `who`'s review
    still open, from its opening."""
    counted = load_marks(COUNTED)
    helpers, reviews = counted.get("helpers", {}), counted.get("reviews", {})
    review = load_marks().get(f"{who}|review") if who else None
    open_in = set(transcripts(review["transcript"])) if review else set()
    skip = {}
    for p in paths:
        if p in helpers and p not in own:
            skip[p] = [(None, None)]
            continue
        spans = [(parse_ts(a), parse_ts(b)) for a, b in reviews.get(p, [])]
        if p in open_in:
            spans.append((parse_ts(review["since"]), None))
        if spans:
            skip[p] = spans
    return skip


def busy_seconds(stamps, gap=BUSY_GAP):
    """The time the agent was busy (DSP-46): the gaps between successive entries, from every transcript of the stretch
    merged (a subagent working alongside counts once), summed where shorter than `gap`. Waits for an answer, a
    permission prompt or a night's sleep are longer and left out."""
    times = sorted(stamps)
    return int(sum(b - a for a, b in zip(times, times[1:]) if b - a < gap))


def skipped(ts, spans):
    """Whether a transcript entry dated `ts` falls in one of `spans` ((from, to) times, None for open-ended)."""
    return ts is not None and any((a is None or ts >= a) and (b is None or ts <= b) for a, b in spans)


def usage_since(paths, since, offsets=None, stamps=None, until=None, calls=None, skip=None):
    """Usage of the replies dated at or after `since`, each reply counted once, reading each file from its offset.
    With `stamps` (a list), every entry's time at or after `since` is added to it, as seconds, for busy_seconds.
    cache_write_1h is the part of cache_write written to the 1-hour cache, which costs more (DSP-117); it is left out
    when a reply that wrote to the cache didn't say which kind. With `calls` (a dict), the stretch's Bash calls and their
    results are gathered into it, for test_runs. `skip` ({path: spans}, from counted_elsewhere) leaves out the entries
    another stretch counts (DSP-228): a file with an open-ended span is left out whole."""
    seen, total, models = set(), {"input": 0, "output": 0, "cache_read": 0, "cache_write": 0, "cache_write_1h": 0}, {}
    split = True
    for p in paths:
        spans = (skip or {}).get(p, [])
        if (None, None) in spans:
            continue
        for line in lines_from(p, (offsets or {}).get(p, 0), {}):
            if stamps is not None or spans:
                m = STAMP.search(line)
                ts = parse_ts(m.group(1).decode("ascii", "replace")) if m else None
                if spans and skipped(ts, spans):
                    continue
                if stamps is not None and ts is not None and ts >= since and (until is None or ts <= until):
                    stamps.append(ts.timestamp())
            if calls is not None and (b'"Bash"' in line or b'"tool_result"' in line):
                bash_calls(line, calls, since, until)
            if calls is not None and b"<task-notification>" in line:
                task_notice(line, calls)
            if b'"usage"' not in line:
                continue
            try:
                d = json.loads(line)
            except ValueError:
                continue
            m = d.get("message") or {}
            u = m.get("usage")
            if d.get("type") != "assistant" or not u:
                continue
            ts = parse_ts(d.get("timestamp"))
            if ts is None or ts < since or (until is not None and ts > until):
                continue
            mid = m.get("id") or d.get("requestId") or d.get("uuid")
            if mid in seen:
                continue
            seen.add(mid)
            total["input"] += int(u.get("input_tokens") or 0)
            total["output"] += int(u.get("output_tokens") or 0)
            total["cache_read"] += int(u.get("cache_read_input_tokens") or 0)
            written = int(u.get("cache_creation_input_tokens") or 0)
            total["cache_write"] += written
            kinds = u.get("cache_creation")
            if isinstance(kinds, dict):
                total["cache_write_1h"] += min(written, int(kinds.get("ephemeral_1h_input_tokens") or 0))
            elif written:
                split = False
            model = m.get("model")
            if model and not model.startswith("<"):
                models[model] = models.get(model, 0) + int(u.get("output_tokens") or 0)
    if not split:
        del total["cache_write_1h"]
    return total, [k for k, _ in sorted(models.items(), key=lambda kv: -kv[1])]


def bash_calls(line, calls, since, until):
    """Adds a transcript line's Bash calls (made in the stretch) and the results of calls already seen to `calls`:
    {"uses": {id: (time, command, background)}, "results": {id: (time, failed, text)}}."""
    try:
        d = json.loads(line)
    except ValueError:
        return
    content = (d.get("message") or {}).get("content")
    ts = parse_ts(d.get("timestamp"))
    if not isinstance(content, list) or ts is None:
        return
    uses, results = calls.setdefault("uses", {}), calls.setdefault("results", {})
    for b in content:
        if not isinstance(b, dict):
            continue
        if b.get("type") == "tool_use" and b.get("name") == "Bash" and ts >= since and (until is None or ts <= until):
            i = b.get("input") or {}
            if isinstance(i.get("command"), str):
                uses[b.get("id")] = (ts, i["command"], bool(i.get("run_in_background")))
        elif b.get("type") == "tool_result" and b.get("tool_use_id") in uses:
            text = result_text(b.get("content"))
            results[b["tool_use_id"]] = (ts, bool(b.get("is_error")), text[:300])


SEPARATORS = (";", "&&", "||", "|", "&", "|&", "(", ")", ";;")
FILTER_OPTIONS = ("--filter", "-k", "-t", "-m", "--testNamePattern", "--testPathPattern", "-run", "--run", "--group",
                  "--testsuite", "-R", "-E", "--tests-regex", "--lf", "--last-failed", "--only-failures", "--grep", "-g")
LEADING = ("command", "time", "exec", "env", "nice", "nohup", "sudo")
ENV_SET = re.compile(r"[A-Za-z_][A-Za-z0-9_]*=")
HEREDOC = re.compile(r"<<-?\s*['\"]?([A-Za-z_][A-Za-z0-9_]*)")


def without_heredocs(command):
    """The command's lines without the text of its here-documents, which is data, not commands."""
    out, until = [], None
    for line in command.split("\n"):
        if until is not None:
            if line.strip() == until:
                until = None
            continue
        out.append(line)
        m = HEREDOC.search(line)
        if m:
            until = m.group(1)
    return "\n".join(out)


def test_segment(command, commands):
    """The part of a shell command that runs one of `commands`: (text, whole, last), or None. text is the test command
    and its arguments up to any redirect, without variables set before it; whole is False when an argument narrows the
    run (an option like --filter or -k, or a test path or name); last is True when nothing follows it, so the call's
    exit code is the test's."""
    import shlex  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    try:
        lex = shlex.shlex(without_heredocs(command).replace("\n", " ; "), posix=True, punctuation_chars=True)
        lex.whitespace_split = True
        tokens = list(lex)
    except ValueError:
        return None
    wanted = [c.split() for c in commands if c.split()]
    segments, seg = [], []
    for t in tokens + [";"]:
        if t in SEPARATORS:
            if seg:
                segments.append(seg)
            seg = []
        else:
            seg.append(t)
    for n, seg in enumerate(segments):
        while seg and (ENV_SET.match(seg[0]) or seg[0] in LEADING):
            seg = seg[1:]
        args = []
        for k, t in enumerate(seg):
            if "<" in t or ">" in t or (t.isdigit() and k + 1 < len(seg) and seg[k + 1][:1] in "<>"):
                break  # a redirect, or the stream number before one
            args.append(t)
        for c in wanted:
            first = args[0] if args else ""
            if not (first == c[0] or first.endswith("/" + c[0].lstrip("./"))) or args[1:len(c)] != c[1:]:
                continue
            rest = args[len(c):]
            narrowed = any(a in FILTER_OPTIONS or a.split("=", 1)[0] in FILTER_OPTIONS for a in rest) or \
                any(not a.startswith("-") and a not in (".", "./...") and not a.isdigit() for a in rest)
            return " ".join(args)[:200], not narrowed, n == len(segments) - 1
    return None


def test_runs(calls, commands):
    """The stretch's test runs, from bash_calls' gathering: each call that ran a test command and has its result."""
    runs = []
    for i, (ts, command, background) in (calls or {}).get("uses", {}).items():
        found = test_segment(command, commands)
        done = calls.get("results", {}).get(i)
        if not found or not done or background or "running in background" in done[2]:
            continue
        text, whole, last = found
        runs.append({"command": text, "seconds": max(0, int(round((done[0] - ts).total_seconds()))), "whole": whole,
                     "passed": (not done[1]) if last else None, "at": ts.strftime("%Y-%m-%dT%H:%M:%SZ")})
    runs.sort(key=lambda r: r["at"])
    return runs[:200]


def task_notice(line, calls):
    """Adds the end of a background call, from the notice Claude Code writes when it finishes, to calls["finished"]:
    {id: (time, status, exit code or None)}, the earliest notice of each (it is written more than once)."""
    m, ts = NOTICE_ID.search(line), STAMP.search(line)
    when = parse_ts(ts.group(1).decode("ascii", "replace")) if ts else None
    if not m or when is None:
        return
    i = m.group(1).decode("ascii")
    done = calls.setdefault("finished", {})
    if i in done and done[i][0] <= when:
        return
    status, code = NOTICE_STATUS.search(line), NOTICE_EXIT.search(line)
    done[i] = (when, status.group(1).decode("ascii") if status else "", int(code.group(1)) if code else None)


def stamp(ts):
    return ts.astimezone(dt.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")


def background_runs(calls, commands):
    """The stretch's test runs in the background (run_in_background, or moved there while running): (finished, pending),
    each run {id, command, whole, last, started_at}, a finished one with ended_at and passed too."""
    finished, pending = [], {}
    for i, (ts, command, background) in (calls or {}).get("uses", {}).items():
        res = calls.get("results", {}).get(i)
        if not (background or (res and "running in background" in res[2])):
            continue
        found = test_segment(command, commands)
        if not found:
            continue
        text, whole, last = found
        run = {"id": i, "command": text, "whole": whole, "last": last, "started_at": stamp(ts)}
        end = calls.get("finished", {}).get(i)
        if end:
            finished.append(ended(run, end))
        else:
            pending[i] = run
    return finished, pending


def ended(run, end):
    """A background run with its end: passed only when the test command was the call's last, so its exit code is the test's."""
    when, _status, code = end
    return dict(run, ended_at=stamp(when), passed=(code == 0) if run["last"] and code is not None else None)


def report_runs(key, runs, helper):
    """Sends background test runs with report_test_run, each under its call's id, so one sent twice is kept once."""
    for r in runs:
        inputs = {"key": key, "source": "background", "id": r["id"], "command": r["command"], "whole": r["whole"],
                  "started_at": r["started_at"], "ended_at": r["ended_at"]}
        if r.get("passed") is not None:
            inputs["passed"] = r["passed"]
        if helper:
            inputs["helper"] = helper
        out = ability("report-test-run", inputs, post=True)
        log(f"{key}: background test run {r['id']} {'sent' if out else 'not sent'}")


def background(key, calls, path, helper):
    """At a check-in: sends the stretch's background test runs that finished, and keeps the rest until they do."""
    finished, pending = background_runs(calls, test_commands_of(key))
    report_runs(key, finished, helper)
    if pending:
        kept = load_marks(PENDING_RUNS)
        offsets = {p: size(p) for p in transcripts(path)}
        for i, run in pending.items():
            kept[i] = {"key": key, "helper": helper, "run": run, "transcript": path, "offsets": offsets}
        save_marks(kept, PENDING_RUNS)


def settle_pending(path):
    """Sends the kept background runs of this session whose completion notice is in its transcripts now. A run kept a
    week is given up on."""
    kept = load_marks(PENDING_RUNS)
    if not kept:
        return
    week_ago = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=7)
    mine = {i: k for i, k in kept.items() if k.get("transcript") == path}
    stale = [i for i, k in kept.items() if (parse_ts(k.get("run", {}).get("started_at")) or week_ago) <= week_ago]
    if not mine and not stale:
        return
    calls, ends = {}, {}
    for f in transcripts(path) if mine else []:
        where = {}
        for line in lines_from(f, min(k["offsets"].get(f, 0) for k in mine.values()), where):
            if b"<task-notification>" in line:
                task_notice(line, calls)
        ends[f] = where["end"]
    for i, k in mine.items():
        end = calls.get("finished", {}).get(i)
        if end:
            report_runs(k["key"], [ended(k["run"], end)], k.get("helper", ""))
            kept.pop(i, None)
        else:
            k["offsets"].update(ends)
    for i in stale:
        log(f"background test run {i}: no end seen in a week; given up")
        kept.pop(i, None)
    save_marks(kept, PENDING_RUNS)


def test_commands_of(key):
    """The test commands of a story's project, as its last session briefing named them; the usual ones until then."""
    saved = load_marks(TEST_COMMANDS).get(key.rsplit("-", 1)[0].upper())
    return saved if isinstance(saved, list) and saved else list(DEFAULT_TEST_COMMANDS)


def tokens_of(text, json_like):
    n = len(text.encode("utf-8")) if isinstance(text, str) else len(json.dumps(text, separators=(",", ":")).encode("utf-8"))
    return n / (JSON_BYTES_PER_TOKEN if json_like else PROSE_BYTES_PER_TOKEN)


def result_text(content):
    if isinstance(content, str):
        return content
    if isinstance(content, list):
        return "".join(b.get("text", "") if isinstance(b, dict) else str(b) for b in content)
    return json.dumps(content)


# Dispatch's MCP server is named "dsp", since the Claude app reserves "dispatch" (DSP-145); machines set up before then
# still say "dispatch" until they move over, so both are Dispatch's.
SERVERS = ("dsp", "dispatch")
PREFIXES = tuple(f"mcp__{s}__" for s in SERVERS)


def dispatch_tool(name):
    """The Dispatch tool a tool name calls ("check_out" for mcp__dsp__check_out), else None."""
    name = str(name or "")
    return next((name[len(p):] for p in PREFIXES if name.startswith(p)), None)


def dispatch_share(paths, seen):
    """Dispatch's own share in the lines of `paths` not yet counted, by kind: calls, skill, tools. `seen` is the
    per-transcript state (offset and the Dispatch calls still waiting for their results); it is updated in place."""
    share = {"calls": 0.0, "skill": 0.0, "tools": 0.0}
    for p in paths:
        st, where = seen.setdefault(p, {}), {}
        pending, counted = st.get("pending", {}), set()
        for line in lines_from(p, st.get("offset", 0), where):
            if b"dispatch" not in line and b"mcp__dsp__" not in line and b"## dsp" not in line and not (pending and b"tool_result" in line and any(i.encode() in line for i in pending)):
                continue
            try:
                d = json.loads(line)
            except ValueError:
                continue
            kind = d.get("type")
            if kind == "attachment":
                a = d.get("attachment") or {}
                if a.get("type") == "deferred_tools_record":
                    for e in a.get("entries") or []:
                        if dispatch_tool(e.get("name")):
                            share["tools"] += tokens_of(e, True)
                elif a.get("type") == "mcp_instructions_delta":
                    for b in a.get("addedBlocks") or []:
                        if isinstance(b, str) and any(b.startswith(f"## {s}\n") for s in SERVERS):
                            share["tools"] += tokens_of(b, False)
                continue
            if kind not in ("assistant", "user"):
                continue  # api-request-blob and the like repeat what the conversation already holds
            content = (d.get("message") or {}).get("content")
            if not isinstance(content, list):
                if kind == "user" and isinstance(content, str) and is_skill(content):
                    share["skill"] += tokens_of(content, False)
                continue
            for b in content:
                if not isinstance(b, dict):
                    continue
                t = b.get("type")
                if t == "tool_use":
                    name, inp = str(b.get("name", "")), b.get("input") or {}
                    if b.get("id") in pending or b.get("id") in counted:
                        continue  # a reply written again, block by block
                    counted.add(b.get("id"))
                    if dispatch_tool(name):
                        share["calls"] += tokens_of({"name": name, "input": inp}, True)
                        pending[b.get("id")] = "calls"
                    elif name == "Read" and any(s in str(inp.get("file_path", "")) for s in SKILL_DIR):
                        pending[b.get("id")] = "skill"
                elif t == "tool_result" and b.get("tool_use_id") in pending:
                    bucket = pending.pop(b.get("tool_use_id"))
                    share[bucket] += tokens_of(result_text(b.get("content")), bucket == "calls")
                elif t == "text" and kind == "user" and is_skill(b.get("text", "")):
                    share["skill"] += tokens_of(b["text"], False)
        st["offset"], st["pending"], st["at"] = where["end"], dict(list(pending.items())[-50:]), now_iso()
    return {k: round(v) for k, v in share.items()}


def is_skill(text):
    """The dispatch skill's text, as Claude Code adds it when the skill is invoked."""
    return text.startswith("Base directory for this skill:") and any(s.rstrip("/\\") in text.split("\n", 1)[0] for s in SKILL_DIR)


def prune_seen(seen):
    cutoff = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=30)
    for p in list(seen):
        at = parse_ts(seen[p].get("at"))
        if not os.path.exists(p) or (at and at < cutoff):
            del seen[p]


def session_of(path):
    """The session id: the transcript's name, or for a subagent's transcript the session folder it sits in."""
    parts = os.path.normpath(path).split(os.sep)
    if len(parts) >= 3 and parts[-2] == "subagents":
        return parts[-3]
    return os.path.basename(path)[:-len(".jsonl")] if path.endswith(".jsonl") else os.path.basename(path)


def endpoint():
    """The Dispatch REST root, from the MCP server the agent already uses (so no address lives in this script)."""
    url = os.environ.get("DISPATCH_URL")
    if not url:
        try:
            with open(claude_json(), encoding="utf-8") as f:
                have = json.load(f)["mcpServers"]
            url = next(have[s]["url"] for s in SERVERS if s in have)
        except (OSError, ValueError, KeyError, TypeError, StopIteration):
            return None
    return url.split("/wp-json/")[0] + "/wp-json/"


def dispatch_key():
    """DISPATCH_KEY, or else the key file the Linux setup saves (~/.config/dispatch/key, DSP-81): a session the
    desktop app starts may not have the shell's variables."""
    k = os.environ.get("DISPATCH_KEY", "").strip()
    if not k:
        try:
            with open(os.path.join(STATE_DIR, "key"), encoding="utf-8") as f:
                k = "".join(f.read().split())
        except OSError:
            k = ""
    return k


def helper_of(event):
    """The helper named on the call, spaces tidied the way Dispatch tidies them; "" when there is none."""
    helper = (event.get("tool_input") or {}).get("helper")
    return " ".join(helper.split()) if isinstance(helper, str) else ""


def own_transcript(event):
    """The transcript of whoever made the call: a subagent's own when the call came from one, else the session's."""
    path, agent_id = event.get("transcript_path") or "", event.get("agent_id")
    if not (path and agent_id):
        return path
    sub = os.path.join(path[:-len(".jsonl")] if path.endswith(".jsonl") else path, "subagents", f"agent-{agent_id}.jsonl")
    if os.path.exists(sub):
        return sub
    log(f"subagent {agent_id}: no transcript at {sub}; counting the whole session")
    return path


def subagent_transcript(path):
    """Whether a transcript is a subagent's own (DSP-160): <session>/subagents/agent-<agent_id>.jsonl."""
    return os.path.basename(os.path.dirname(path)) == "subagents" and os.path.basename(path).startswith("agent-")


def own_of(path, helper):
    """A helper's own transcript, which its own stretches and reviews count though its lead's leave it out (DSP-228)."""
    return (path,) if helper and subagent_transcript(path) else ()


def send(key, used, models, uncertain, helper="", share=None, session="", busy=None, review=False, tests=None, subagent=False):
    import urllib.error, urllib.parse, urllib.request  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    root, auth, agent = endpoint(), dispatch_key(), SESSION["agent"]
    if not (root and auth):
        log(f"{key}: not sent: missing {'the Dispatch address' if not root else 'DISPATCH_KEY'}")
        return
    sent = dict(used, key=key, models=",".join(models), uncertain=uncertain)
    if helper:
        sent["helper"] = helper
    if share is not None:
        sent["dispatch"] = sum(share.values())
        sent["session"] = session[:64]
    if busy is not None:
        sent["busy_seconds"] = busy
    if review:
        sent["review"] = True
    if tests:
        sent["tests"] = json.dumps(tests)
    if subagent:
        sent["subagent"] = True  # read from a subagent's own transcript: the evidence its lead may close it on (DSP-160)
    body = json.dumps({"input": sent}).encode()
    headers = {"Content-Type": "application/json", "Authorization": "Basic " + auth, CLIENT_HEADER: client_said()}
    if agent:  # a session started with plain `claude` sends no name, and Dispatch goes by the key's (DSP-55)
        headers["X-Dispatch-Agent"] = agent
    req = urllib.request.Request(root + "wp-abilities/v1/abilities/dispatch/record-tokens/run", data=body, method="POST",
                                 headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=10) as r:
            log(f"{key}: sent{' for ' + helper if helper else ''} {used} {models}{' (uncertain)' if uncertain else ''} dispatch {share}{f' tests {len(tests)}' if tests else ''}: {r.status}")
    except urllib.error.HTTPError as e:
        log(f"{key}: refused {e.code}: {e.read()[:300]!r}")
    except OSError as e:
        log(f"{key}: not sent: {e}")


REMEMBER = ("Anything the person said this stretch (a wish, a bug, a decision, an answer) that isn't in Dispatch yet? "
            "File it now.")
KEEP = ("Keep, word for word where you can, anything the person said (a wish, a bug report, a decision, an answer) "
        "that was not yet filed in Dispatch, marked as still to file.")


def uses_dispatch(path):
    """Whether this session has checked a Dispatch story out or in: its transcript is in the hook's state."""
    if not path:
        return False
    seen = load_marks(SEEN)
    if any(p == path or p.startswith(path[:-len(".jsonl")] + os.sep) for p in seen):
        return True
    return any(path == m.get("transcript") or path in m.get("more", []) for m in load_marks().values() if isinstance(m, dict))


def find_project(cwd):
    """The session's project (DSP-105): ("project", KEY) from a .dispatch file in the folder or one above it (its
    first line that isn't a comment: KEY or "project: KEY"), else ("remote", URL) from the repo's git remote origin,
    for Dispatch to match against its projects' repos. None outside a repo with either."""
    import subprocess  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    d = os.path.abspath(cwd or ".")
    while True:
        try:
            with open(os.path.join(d, ".dispatch"), encoding="utf-8") as f:
                for line in f:
                    line = line.split("#", 1)[0].strip()
                    if line:
                        return ("project", line.split(":", 1)[-1].strip())
        except OSError:
            pass
        up = os.path.dirname(d)
        if up == d:
            break
        d = up
    try:
        r = subprocess.run(["git", "-C", cwd or ".", "remote", "get-url", "origin"], capture_output=True, text=True, timeout=3)
    except (OSError, subprocess.SubprocessError):
        return None
    url = r.stdout.strip()
    return ("remote", url) if r.returncode == 0 and url else None


def fetch_briefing(found):
    """The short session briefing from Dispatch ('' when the repo is no project's, or on any problem). A remote that
    is no project's is remembered for a day, so other repos don't ask at every start."""
    import urllib.error, urllib.parse, urllib.request  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    misses = load_marks(MISSES)
    cutoff = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=1)
    if found[0] == "remote" and (parse_ts(misses.get(found[1])) or cutoff) > cutoff:
        return ""
    root, auth, agent = endpoint(), dispatch_key(), SESSION["agent"]
    if not (root and auth):
        return ""
    query = urllib.parse.urlencode({f"input[{found[0]}]": found[1]})
    headers = {"Authorization": "Basic " + auth, CLIENT_HEADER: client_said()}
    if agent:
        headers["X-Dispatch-Agent"] = agent
    req = urllib.request.Request(root + "wp-abilities/v1/abilities/dispatch/session-briefing/run?" + query, headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=8) as r:
            out = json.load(r)
    except (OSError, ValueError) as e:
        log(f"session briefing for {found[1]}: not fetched: {e}")
        return ""
    keeps = load_marks(TRANSCRIPT_PROJECTS)  # what session_end goes by, so it never asks: nothing is sent while off
    if out.get("project") and out.get("transcripts") is True:
        keeps[found[1]] = {"project": out["project"], "at": now_iso()}
    else:
        keeps.pop(found[1], None)
    save_marks(keeps, TRANSCRIPT_PROJECTS)
    SESSION["project"] = str(out.get("project") or "")
    if out.get("project") and isinstance(out.get("test_commands"), list):
        known = load_marks(TEST_COMMANDS)
        known[str(out["project"]).upper()] = [str(c) for c in out["test_commands"]][:20]
        save_marks(known, TEST_COMMANDS)
    if found[0] == "remote":
        if out.get("project"):
            remember_repo(found[1], out["project"])
            misses.pop(found[1], None)
        else:
            misses[found[1]] = now_iso()
        save_marks({k: v for k, v in misses.items() if (parse_ts(v) or cutoff) > cutoff}, MISSES)
    return str(out.get("text") or "")


def remember_repo(remote, project):
    repos = load_marks(DISPATCH_REPOS)
    repos[remote] = {"project": str(project).upper(), "at": now_iso()}
    save_marks(repos, DISPATCH_REPOS)


def project_of_repo(found):
    """The Dispatch project find_project's answer belongs to, or None: a .dispatch key as it is; a git remote from
    what the session briefing found (DISPATCH_REPOS, MISSES), else asked of Dispatch once and remembered."""
    if found[0] == "project":
        return found[1].upper()
    known = load_marks(DISPATCH_REPOS).get(found[1])
    if isinstance(known, dict) and known.get("project"):
        return known["project"]
    misses = load_marks(MISSES)
    cutoff = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=1)
    if (parse_ts(misses.get(found[1])) or cutoff) > cutoff:
        return None
    out = ability("repo-project", {"remote": found[1]}, timeout=5)
    if not isinstance(out, dict):
        return None
    if out.get("project"):
        remember_repo(found[1], out["project"])
        return str(out["project"]).upper()
    misses[found[1]] = now_iso()
    save_marks(misses, MISSES)
    return None


def excerpt(text, limit):
    text = re.sub(r"\s+", " ", str(text or "")).strip()
    return text if len(text) <= limit else text[:limit - 1] + "…"


def instructions_edit(event):
    """Before an agent's Write or Edit of a CLAUDE.md in a repo that is a Dispatch project's (DSP-171): answers "ask",
    so the person sees the change and says yes or no, even in auto mode, since the owner controls the project's
    instructions. Claude Code's own files (~/.claude) and every other file are left alone. Fails open."""
    inp = event.get("tool_input")
    path = str(inp.get("file_path") or "") if isinstance(inp, dict) else ""
    if os.path.basename(path).lower() not in INSTRUCTION_FILES:
        return
    path = os.path.abspath(os.path.join(event.get("cwd") or ".", os.path.expanduser(path)))
    if path.startswith(os.path.abspath(CLAUDE_HOME) + os.sep):
        return
    folder = os.path.dirname(path)
    while not os.path.isdir(folder) and os.path.dirname(folder) != folder:
        folder = os.path.dirname(folder)  # a CLAUDE.md in a folder not made yet: its nearest one that is
    found = find_project(folder)
    SESSION["agent"] = session_name(event)[0]
    key = project_of_repo(found) if found else None
    if not key:
        return
    if event.get("tool_name") == "Edit":
        what = f'replaces "{excerpt(inp.get("old_string"), 80)}" with "{excerpt(inp.get("new_string"), 160)}"'
    else:
        what = "rewrites the whole file" if os.path.exists(path) else "creates it"
    print(json.dumps({"hookSpecificOutput": {"hookEventName": "PreToolUse", "permissionDecision": "ask",
        "permissionDecisionReason": f"Dispatch: this changes {path}, the instructions every agent on {key} follows: it "
        f"{what}. The project's owner controls its instructions, so say yes only if you asked for this change. A "
        "lesson an agent wants kept goes to Dispatch instead: a memory (the owner reviews them on its Memories page), a note, a "
        "decision or the story's what we know."}}))


def session_start(event):
    """The lines a SessionStart hook adds to the agent's context (Claude Code adds its plain output there): the
    project's short briefing (DSP-105) at start, resume, clear and after compaction, and after compaction the
    check-in's reminder. Nothing at all outside a Dispatch project."""
    found = find_project(event.get("cwd"))
    lines = []
    told = name_session(event, found) if found else ""
    text = fetch_briefing(found) if found else ""
    if text and told:
        text += "\n" + told
    if text:
        held = resume_held(event)
        if held:
            text += "\n" + "\n".join(held)
        text += "\n" + SUBAGENTS + "\n" + LESSONS  # a lead's subagents pass helper (DSP-163); lessons (DSP-171)
    if text:
        lines.append(text)
        sync_memory(event, found)
    if event.get("source") == "compact" and (text or uses_dispatch(event.get("transcript_path") or "")):
        lines.append(REMEMBER)
    return lines


def resume_held(event):
    """At session start in a Dispatch project (DSP-132): Dispatch resumes the clock of the Active stories this agent
    holds and answers a line for each (and for each it holds paused); this session's transcript joins their stretches,
    and the session is remembered so its edits keep the stories from going quiet. A compaction is the same session going
    on: it only says the session is working, so a quiet stretch before it is never cut out of the clock."""
    remember_session(event)
    if event.get("source") == "compact":
        ability("activity", {"project": SESSION["project"]} if SESSION["project"] else {}, post=True, timeout=5)
        return []
    out = ability("activity", {"project": SESSION["project"], "start": True}, post=True)
    join_marks(own_transcript(event))
    return [str(line) for line in (out or {}).get("lines") or []] if isinstance(out, dict) else []


def remember_session(event):
    """Notes this session as one in a Dispatch project, so its edits and its end say it is working."""
    sid = str(event.get("session_id") or "")
    if sid:
        seen = load_marks(ACTIVITY)
        week_ago = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=7)
        seen = {k: v for k, v in seen.items() if (parse_ts(v.get("at")) or week_ago) > week_ago}
        seen[sid] = {"project": SESSION["project"], "at": now_iso()}
        save_marks(seen, ACTIVITY)


def join_marks(path):
    """Adds this session's transcript to the open stretches of this agent's stories, from where it is now."""
    if not path:
        return
    marks, changed = load_marks(), False
    for mark_id, m in marks.items():
        who, _, key = mark_id.rpartition("|")
        if key == "review" or who != SESSION["agent"] or path == m.get("transcript") or path in m.get("more", []):
            continue
        m.setdefault("more", []).append(path)
        m.setdefault("joined", []).append(path)
        m.setdefault("offsets", {}).update({p: size(p) for p in transcripts(path)})
        changed = True
    if changed:
        save_marks(marks)


def ping(event, now=False):
    """Tells Dispatch this session is working (DSP-132), at most every PING_EVERY seconds unless `now`; only for a
    session that started in a Dispatch project."""
    sid = str(event.get("session_id") or "")
    seen = load_marks(ACTIVITY)
    s = seen.get(sid)
    if not s:
        return
    last = parse_ts(s.get("at"))
    if not now and last and (dt.datetime.now(dt.timezone.utc) - last).total_seconds() < PING_EVERY:
        return
    s["at"] = now_iso()
    save_marks(seen, ACTIVITY)
    ability("activity", {"project": s["project"]} if s.get("project") else {}, post=True, timeout=5)


def ability(name, inputs, post=False, timeout=8):
    """Calls one of Dispatch's abilities as this machine's person and agent: its answer, or None on any problem."""
    import urllib.error, urllib.parse, urllib.request  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    root, auth, agent = endpoint(), dispatch_key(), SESSION["agent"]
    if not (root and auth):
        return None
    url = root + f"wp-abilities/v1/abilities/dispatch/{name}/run"
    headers = {"Authorization": "Basic " + auth, CLIENT_HEADER: client_said()}
    if agent:
        headers["X-Dispatch-Agent"] = agent
    if post:
        headers["Content-Type"] = "application/json"
        req = urllib.request.Request(url, data=json.dumps({"input": inputs}).encode(), method="POST", headers=headers)
    else:
        req = urllib.request.Request(url + "?" + urllib.parse.urlencode({f"input[{k}]": v for k, v in inputs.items()}),
                                     headers=headers)
    try:
        with urllib.request.urlopen(req, timeout=timeout) as r:
            return json.load(r)
    except (OSError, ValueError) as e:
        log(f"{name}: {e}")
        return None


def memory_folder_of(event):
    """The session's memory folder: beside its transcript, as Claude Code keeps it."""
    path = event.get("transcript_path") or ""
    return os.path.join(os.path.dirname(path), "memory") if path else None


def write_memory_md(folder, text):
    """Writes Dispatch's MEMORY.md into the folder (only when it changed) and remembers the folder as Dispatch's."""
    import tempfile  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    path = os.path.join(folder, "MEMORY.md")
    try:
        with open(path, encoding="utf-8") as f:
            if f.read() == text:
                return
    except OSError:
        pass
    os.makedirs(folder, exist_ok=True)
    fd, tmp = tempfile.mkstemp(dir=folder, prefix=".MEMORY.", suffix=".tmp")
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        f.write(text)
    os.replace(tmp, path)
    folders = load_marks(MEMORY_FOLDERS)
    folders.setdefault(os.path.realpath(folder), now_iso())
    save_marks(folders, MEMORY_FOLDERS)


def is_dispatch_memory(folder):
    """Dispatch writes this folder's MEMORY.md: it was imported (or started empty) and is on this machine's list."""
    return os.path.realpath(folder) in load_marks(MEMORY_FOLDERS)


def sync_memory(event, found):
    """At session start (DSP-87): writes the project's memories from Dispatch into the session's memory folder, when
    Dispatch already writes it there or the folder has no MEMORY.md yet. A folder with its own MEMORY.md is left alone
    until it is imported (import-memory). Nothing is ever deleted."""
    folder = memory_folder_of(event)
    if not folder:
        return
    fresh = not os.path.exists(os.path.join(folder, "MEMORY.md"))
    if not (fresh or is_dispatch_memory(folder)):
        return
    out = ability("memory-file", {found[0]: found[1]})
    if out and out.get("text"):
        write_memory_md(folder, out["text"])
        for m in out.get("files") or []:
            write_memory_file(folder, m)


def write_memory_file(folder, m):
    """Writes one memory's file from Dispatch (DSP-110), so a memory written on one machine is whole on every other.
    Only when the file is missing, or older than Dispatch's copy and saying something else; a file that says the same
    in its own words (an agent's frontmatter) is left as it is. Never deletes one."""
    import tempfile  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    name = str(m.get("file") or "")
    if name != os.path.basename(name) or "\\" in name or not name.endswith(".md") or name == "MEMORY.md" or name.startswith("."):
        return
    path = os.path.join(folder, name)
    try:
        with open(path, encoding="utf-8") as f:
            have = f.read()
        if memory_says(have) == (m.get("description", "").strip(), m.get("body", "").strip()):
            return
        changed = dt.datetime.fromisoformat(str(m.get("updated_at", "")).replace("Z", "+00:00")).timestamp()
        if os.path.getmtime(path) >= changed:
            return
    except FileNotFoundError:
        pass
    except (OSError, ValueError):
        return
    fd, tmp = tempfile.mkstemp(dir=folder, prefix=".memory.", suffix=".tmp")
    with os.fdopen(fd, "w", encoding="utf-8") as f:
        f.write(m.get("text", ""))
    os.replace(tmp, path)


def memory_says(content):
    """A memory file's description and the text after its frontmatter, as Dispatch keeps them."""
    head = re.match(r"---\r?\n(.*?)\r?\n---\r?\n?(.*)\Z", content, re.S)
    if not head:
        return ("", content.strip())
    d = re.search(r"^\s*description:\s*(.*?)\s*$", head.group(1), re.M)
    return (re.sub(r"\s+", " ", d.group(1).strip(" \"'")) if d else "", head.group(2).strip())


def memory_written(event):
    """After an agent writes in a memory folder Dispatch writes (DSP-87): files that file in Dispatch (a preference
    or reference in the project's memories, or a note in the project), writes MEMORY.md back from Dispatch, and tells the
    agent in a line what was done. The file the agent wrote stays where it is."""
    path = (event.get("tool_input") or {}).get("file_path") or ""
    folder = os.path.dirname(path)
    if not path.endswith(".md") or os.path.basename(folder) != "memory" or not is_dispatch_memory(folder):
        return
    found = find_project(event.get("cwd"))
    if not found:
        return
    try:
        with open(path, encoding="utf-8") as f:
            content = f.read()
    except OSError:
        return
    others = sorted(n for n in os.listdir(folder) if n.endswith(".md") and n != os.path.basename(path))
    out = ability("memory-filed", {found[0]: found[1], "file": os.path.basename(path), "content": content, "files": others}, post=True)
    if not out or not out.get("text"):
        return
    write_memory_md(folder, out["text"])
    done = " ".join(out.get("done") or [])
    print(json.dumps({"hookSpecificOutput": {"hookEventName": "PostToolUse", "additionalContext":
        f"Dispatch keeps the project's memories, the same for every agent on it: {done} MEMORY.md was written back from Dispatch."
        if done else "MEMORY.md was written back from Dispatch."}}))


# A project's transcripts (DSP-107): what was said, condensed and scrubbed of secrets on this machine before sending.

TOOL_INPUT_CHARS = 300   # a tool call keeps this much of its input
TOOL_RESULT_CHARS = 200  # and its result this much: the rest is tool output and images, nearly all of a transcript

# Secrets are replaced by [secret]: each pattern's last group (or the whole match) is the secret.
SECRETS = [
    re.compile(r"-----BEGIN [A-Z ]*PRIVATE KEY-----(?:.*?-----END [A-Z ]*PRIVATE KEY-----|.{0,4000})", re.S),
    re.compile(r"(?i)\b(?:authorization|proxy-authorization)[\"']?\s*[:=]\s*[\"']?(?:basic |bearer |token )?\s*([A-Za-z0-9._~+/=-]{8,})"),
    re.compile(r"(?i)\b(?:basic|bearer)\s+([A-Za-z0-9._~+/-]{16,}={0,2})"),
    re.compile(r"\b(sk-(?:ant-)?[A-Za-z0-9_-]{20,})"),
    re.compile(r"\b((?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{30,}|github_pat_[A-Za-z0-9_]{30,})"),
    re.compile(r"\b(xox[abprs]-[A-Za-z0-9-]{10,})"),
    re.compile(r"\b((?:AKIA|ASIA)[0-9A-Z]{16})\b"),
    re.compile(r"\b(eyJ[A-Za-z0-9_-]{10,}\.eyJ[A-Za-z0-9_-]{10,}\.[A-Za-z0-9_-]{10,})"),
    re.compile(r"\b[a-z][a-z0-9+.-]*://[^\s:/@]+:([^\s@/]{3,})@"),
    re.compile(r"(?i)[\"']?\b[\w.-]*(?:password|passwd|secret|api[_-]?key|access[_-]?key|private[_-]?key|token|_key)\b[\"']?"
               r"\s*[:=]\s*[\"']?([^\s\"',;}{]{6,})"),
]
# After scrubbing, any of these still there means a secret the scrubber couldn't place: the upload is refused.
LEFT_OVER = re.compile(r"\bsk-ant-[A-Za-z0-9_-]{12}|\b(?:ghp|gho|ghu|ghs|ghr)_[A-Za-z0-9]{16}|\bgithub_pat_[A-Za-z0-9_]{16}"
                       r"|\bxox[abprs]-[A-Za-z0-9-]{8}|\bAKIA[0-9A-Z]{12}")


def scrub(text, own=()):
    """Replaces secrets with [secret]: known token shapes, Authorization headers, passwords and keys in assignments,
    a URL's password, private key blocks, and the values in own (this machine's Dispatch key, as is and as it goes in a
    Basic header). Returns the text, how many were replaced, and whether something that looks like a secret is left."""
    count = 0
    for value in own:
        if value and len(value) >= 8 and value in text:
            count += text.count(value)
            text = text.replace(value, "[secret]")

    def put(m):
        nonlocal count
        if m.lastindex is None:
            count += 1
            return "[secret]"
        g = m.lastindex
        if m.group(g) == "[secret]" or m.group(g).startswith("[secret]"):
            return m.group(0)
        count += 1
        return m.group(0)[:m.start(g) - m.start(0)] + "[secret]" + m.group(0)[m.end(g) - m.start(0):]
    for pattern in SECRETS:
        text = pattern.sub(put, text)
    return text, count, bool(LEFT_OVER.search(text))


def condensed(path):
    """A transcript kept to what was said: the person's and the assistant's words, each tool call with the start of
    its input and the start of its result. Thinking, images and the rest of the tool output are left out."""
    out = []
    try:
        f = open(path, encoding="utf-8", errors="replace")
    except OSError:
        return ""
    with f:
        for line in f:
            try:
                e = json.loads(line)
            except ValueError:
                continue
            kind = e.get("type")
            if kind not in ("user", "assistant") or e.get("isMeta"):
                continue
            content = (e.get("message") or {}).get("content")
            when = (e.get("timestamp") or "")[:19]
            if isinstance(content, str):
                out.append(f"[{when}] {kind}: {content}")
                continue
            for part in content or []:
                if not isinstance(part, dict):
                    continue
                t = part.get("type")
                if t == "text":
                    out.append(f"[{when}] {kind}: {part.get('text', '')}")
                elif t == "tool_use":
                    out.append(f"[{when}] tool {part.get('name')}: {json.dumps(part.get('input'), ensure_ascii=False)[:TOOL_INPUT_CHARS]}")
                elif t == "tool_result":
                    r = part.get("content")
                    r = r if isinstance(r, str) else " ".join(x.get("text", "") for x in r or [] if isinstance(x, dict))
                    out.append(f"[{when}] result: {r[:TOOL_RESULT_CHARS]}")
    return "\n".join(out)


TRANSCRIPT_BYTES = 2000000  # the most one transcript takes, gzipped (DSP-107): a longer one is cut, saying so


def own_secrets():
    """This machine's Dispatch key in every form it could appear in: as kept, decoded (person:app password), and the
    app password alone, with and without its spaces."""
    import base64  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    k = dispatch_key()
    out = [k]
    try:
        plain = base64.b64decode(k, validate=True).decode("utf-8")
    except (ValueError, UnicodeDecodeError):
        plain = ""
    if ":" in plain:
        password = plain.split(":", 1)[1]
        out += [plain, password, password.replace(" ", "")]
    return [s for s in out if len(s) >= 8]


def stories_in(path):
    """The story keys this session's Dispatch calls named, in order."""
    keys = []
    try:
        with open(path, encoding="utf-8", errors="replace") as f:
            for line in f:
                if not any(f'"{p}' in line for p in PREFIXES):
                    continue
                try:
                    parts = (json.loads(line).get("message") or {}).get("content") or []
                except ValueError:
                    continue
                for part in parts if isinstance(parts, list) else []:
                    key = isinstance(part, dict) and part.get("type") == "tool_use" and (part.get("input") or {}).get("key")
                    if isinstance(key, str) and re.fullmatch(r"[A-Za-z][A-Za-z0-9]*-\d+", key) and key.upper() not in keys:
                        keys.append(key.upper())
    except OSError:
        pass
    return keys[:20]


def fit(text, limit=TRANSCRIPT_BYTES):
    """The text gzipped, cut from the end to fit the limit with a line saying so: (gzipped, cut)."""
    import gzip  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    data = gzip.compress(text.encode("utf-8"), 6)
    if len(data) <= limit:
        return data, False
    keep = int(len(text) * limit / len(data) * 0.95)
    while True:
        note = f"\n[cut here to fit Dispatch's {limit / 1000000:g} MB cap: {keep} of {len(text)} characters kept]"
        data = gzip.compress((text[:keep] + note).encode("utf-8"), 6)
        if len(data) <= limit:
            return data, True
        keep = int(keep * 0.9)


def session_end(event):
    """At session end (DSP-107): sends the session's transcript, condensed and scrubbed here, to its project, but
    only when the project keeps transcripts by what Dispatch said at this repo's last session start. Otherwise nothing
    goes over the network. One with something like a secret the scrubber couldn't remove is not sent."""
    import base64  # here, not at the top: every Dispatch call starts this hook (DSP-101)
    settle_pending(event.get("transcript_path") or "")
    ping(event, now=True)
    found = find_project(event.get("cwd"))
    if not found or found[1] not in load_marks(TRANSCRIPT_PROJECTS):
        return
    path, session = event.get("transcript_path") or "", str(event.get("session_id") or "")
    text = condensed(path)
    if not (text and session):
        return
    text, count, left = scrub(text, own_secrets())
    if left:
        log(f"transcript {session}: not sent: something in it looks like a secret the scrubber couldn't remove")
        return
    stamps = re.findall(r"^\[(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d)\]", text, re.M)
    data, cut = fit(text)
    out = ability("transcript-upload", {found[0]: found[1], "session": session, "gzip": base64.b64encode(data).decode(),
                                         "stories": stories_in(path), "started_at": (stamps[0] + "Z") if stamps else "",
                                         "ended_at": (stamps[-1] + "Z") if stamps else "", "cut": cut}, post=True, timeout=20)
    log(f"transcript {session}: {'kept as ' + str(out.get('id')) if out and out.get('id') else 'not kept'}"
        f" ({len(data)} bytes, {count} secrets taken out{', cut' if cut else ''})")


def around_compaction(event):
    """PreCompact: one line for the summary to keep what isn't filed, in a session that has used Dispatch.
    SessionStart: session_start's lines."""
    if event.get("hook_event_name") == "PreCompact":
        lines = [KEEP] if uses_dispatch(event.get("transcript_path") or "") else []
    else:
        if not os.environ.get(RERUN):
            try:
                before = file_sha(os.path.abspath(__file__))
                update_client()
                if rerun_updated(event, before):
                    return
            except Exception as e:  # never let an update stop the session
                log(f"client update: {e!r}")
        lines = session_start(event)
        try:
            moved = move_to_dsp()
        except Exception as e:  # never let the move stop the session
            log(f"move to dsp: {e!r}")
            moved = ""
        if moved:
            lines.append(moved)
    if lines:
        print("\n".join(lines))


# A session's agent name without DISPATCH_AGENT (DSP-101). DISPATCH_AGENT, when set, is the name and nothing here
# changes it. Otherwise the session's name is, newest first: one the person or the lead gave (the agent passed it as
# its calls' agent), or the session's own name (/rename or Remote Control write it into the transcript), recorded per
# session so it lasts through compaction and resume; else Dispatch hands out "<KEY> dev N" at session start. A
# PreToolUse entry adds it to each Dispatch call that names no agent itself.

NAMED = {"told": "the name you were given", "title": "this session's name", "handed": "handed out by Dispatch as a start"}


def given_name():
    """DISPATCH_AGENT, when it gives a name (Claude Code sends it in the X-Dispatch-Agent header)."""
    n = os.environ.get("DISPATCH_AGENT", "").strip()
    return "" if n.startswith("${") else n


def clean_name(name):
    """A name as Dispatch takes it, or '' for one it wouldn't (too long, control characters, unexpanded)."""
    n = " ".join(str(name or "").split())
    return "" if not n or len(n) > 100 or n.startswith("${") or any(ord(c) < 32 or 0x7f <= ord(c) < 0xa0 for c in n) else n


def transcript_title(path, tail=262144):
    """The session's own name, from the end of its transcript: what /rename or Remote Control last called it."""
    try:
        with open(path, "rb") as f:
            f.seek(0, 2)
            f.seek(max(0, f.tell() - tail))
            chunk = f.read().decode("utf-8", "replace")
    except OSError:
        return ""
    for line in reversed(chunk.splitlines()):
        if '"agent-name"' in line or '"custom-title"' in line:
            try:
                e = json.loads(line)
            except ValueError:
                continue
            n = clean_name(e.get("agentName") if e.get("type") == "agent-name" else e.get("customTitle") if e.get("type") == "custom-title" else "")
            if n:
                return n
    return ""


def session_name(event):
    """This session's agent name and where it came from: ('', '') when it has none yet."""
    if given_name():
        return given_name(), "env"
    sid = str(event.get("session_id") or "")
    names = load_marks(NAMES)
    rec = names.get(sid) if sid else None
    title = transcript_title(event.get("transcript_path") or "")
    if sid and title and title != (rec or {}).get("title"):  # named or renamed since: that name wins from now on
        names[sid] = {"name": title, "from": "title", "title": title, "at": now_iso()}
        save_marks(names, NAMES)
        return title, "title"
    return ((rec["name"], rec.get("from", "")) if rec else ("", ""))


def name_session(event, found):
    """At session start in a Dispatch project: names a session that has no name yet ("<KEY> dev N", from Dispatch),
    sets it for this run, and returns the line telling the agent its name and how to change it ('' with DISPATCH_AGENT)."""
    name, how = session_name(event)
    sid = str(event.get("session_id") or "")
    if not name and sid:
        SESSION["agent"] = "dispatch hook"
        out = ability("agent-name", {found[0]: found[1]}, post=True)
        name, how = clean_name((out or {}).get("name")), "handed"
        if name:
            cutoff = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=90)  # sessions that old are long over
            names = {k: v for k, v in load_marks(NAMES).items() if isinstance(v, dict) and (parse_ts(v.get("at")) or cutoff) > cutoff}
            names[sid] = {"name": name, "from": "handed", "title": "", "at": now_iso()}
            save_marks(names, NAMES)
    SESSION["agent"] = name
    if not name or how == "env":
        return ""
    return (f'Your agent name in Dispatch is "{name}" ({NAMED.get(how, how)}). Pass agent: "{name}" on every Dispatch '
            'call. When the person or the lead gives you a name, pass that as agent instead (or the person /renames '
            'the session): it is your name from then on.')


def note_read(event, inp):
    """Before get_story (DSP-136): reading a story in Review may open a review (marked auto, DSP-134), and only the
    PreToolUse hook sees get_story on every machine. So each read is noted, by agent and key, with the transcript and
    where it stands; Dispatch lists the review once closed (reviews_closed, auto), and the usage between its opening and
    closing is measured from here. A read of a story that opened nothing is dropped after two days."""
    key = str(inp.get("key") or "").strip().upper()
    agent = clean_name(inp.get("agent")) or session_name(event)[0]
    path = own_transcript(event)
    if not key or not agent or not path:
        return
    helper = helper_of(event)
    who = f"{agent} / {helper}" if helper else agent
    cutoff = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=2)
    reads = {k: v for k, v in load_marks(READS).items() if isinstance(v, dict) and (parse_ts(v.get("at")) or cutoff) > cutoff}
    read = reads.setdefault(f"{who}|{key}", {"transcript": path, "at": now_iso(), "offsets": {}})
    if path != read["transcript"] and path not in read.setdefault("more", []):
        read["more"].append(path)
    for p in transcripts(path):
        read["offsets"].setdefault(p, size(p))
    save_marks(reads, READS)


def auto_review_closed(r, who, path, helper):
    """A review opened by reading closed (DSP-136): its usage, from the read's transcripts between its opening and
    closing, is sent as a review. Without a noted read (an older hook, another computer) nothing is sent."""
    since = parse_ts(r.get("since"))
    reads = load_marks(READS)
    read = reads.pop(f"{who}|{str(r.get('key') or '').upper()}", None)
    if not isinstance(read, dict) or since is None:
        return
    save_marks(reads, READS)
    files = [read["transcript"]] + read.get("more", [])
    paths = [p for t in files for p in transcripts(t)]
    stamps, calls = [], {}
    used, models = usage_since(paths, since, read.get("offsets"), stamps, parse_ts(r.get("until")), calls,
                               counted_elsewhere(paths, own_of(read["transcript"], helper)))
    note_counted(review_files=paths, since=r["since"], until=r.get("until") or "")
    send(r["key"], used, models, len(files) > 1, helper, None, session_of(path), busy_seconds(stamps), review=True,
         tests=test_runs(calls, test_commands_of(r["key"])))


SUBAGENTS = ('A subagent you start for Dispatch work passes agent: "<your agent name>" and helper: "<the name you give '
             'it>" on every Dispatch call; its work is recorded as yours / its name, and you review and close it.')
LESSONS = ("A lesson you want kept goes to Dispatch: a memory (the owner reviews them), a note, a decision or the story's "
           "what we know. The project's CLAUDE.md and core memory change only when the owner asks.")  # DSP-171


def subagent_helper(event, inp, session):
    """The helper name to suggest to a subagent (DSP-160): the agent it passed, when that isn't the session's own name,
    tidied to what Dispatch takes (letters, digits, spaces and dashes, at most 40); else "sub " and the start of
    Claude Code's agent_id."""
    told = clean_name(inp.get("agent")) if isinstance(inp.get("agent"), str) else ""
    if told and told.lower() != (session or "").lower():
        helper = " ".join("".join(c if c.isalnum() or c in " -" else " " for c in told).split())[:40].strip()
        if helper:
            return helper
    return "sub " + "".join(c for c in str(event.get("agent_id")) if c.isalnum())[:8]


# Said before a project's core memory, as Dispatch's start line says it (CoreMemory::HEADING).
CORE_HEADING = ("Dispatch core memory for {} (the rules every agent here keeps; item 1 binds you; only the owner, or "
                "the lead at the owner's word, changes it with core_memory):")
STORY_KEY = re.compile(r"^([A-Za-z][A-Za-z0-9]{0,9})-\d+$")


def core_memory_once(event, inp):
    """A subagent's first Dispatch call of the session (DSP-168): a subagent never gets the start line, so this call
    carries the project's core memory, once per subagent, as context beside the call's answer. The project is the
    session's (from its start line), else the call's own. Never on a later call; on any problem, nothing, and the next
    call tries again."""
    sid, aid = str(event.get("session_id") or ""), str(event.get("agent_id") or "")
    if not (sid and aid):
        return
    told = load_marks(HELPERS_TOLD)
    if f"{sid}|{aid}" in told:
        return
    project = str((load_marks(ACTIVITY).get(sid) or {}).get("project") or inp.get("project") or "").strip()
    if not project:
        found = STORY_KEY.match(str(inp.get("key") or "").strip())
        project = found.group(1) if found else ""
    if not project:
        return
    SESSION["agent"] = given_name() or session_name(event)[0]
    out = ability("core-memory", {"project": project}, post=True, timeout=5)
    items = out.get("core_memory") if isinstance(out, dict) else None
    if not isinstance(items, list):
        return
    week_ago = dt.datetime.now(dt.timezone.utc) - dt.timedelta(days=7)
    told = {k: v for k, v in told.items() if (parse_ts(v) or week_ago) > week_ago}
    told[f"{sid}|{aid}"] = now_iso()
    save_marks(told, HELPERS_TOLD)
    lines = [f"{i.get('n')}. {i.get('text')}" for i in items if isinstance(i, dict)]
    if lines:
        print(json.dumps({"hookSpecificOutput": {"hookEventName": "PreToolUse", "additionalContext":
                                                 "\n".join([CORE_HEADING.format(str(out.get("project") or project))] + lines)}}))


def deny(reason):
    """Refuses this one call with what to send instead (DSP-163). The hook never changes a call's input: auto mode
    reviews a call before PreToolUse runs, and refuses any call a hook rewrote after that review."""
    print(json.dumps({"hookSpecificOutput": {"hookEventName": "PreToolUse", "permissionDecision": "deny",
                                             "permissionDecisionReason": "Dispatch: " + reason}}))


def pre_tool_use(event):
    """Before a Dispatch call (DSP-101, DSP-160, DSP-163). It never changes the call. A subagent's call (Claude Code
    puts its agent_id on the hook input) with no helper is refused once, naming the helper to pass, and so is one whose
    agent isn't the session's name where DISPATCH_AGENT is unset (DSP-256: Dispatch would go by the key's name, and
    refuse the tokens this hook sends under the session's), so its work is recorded as the session's helper; its first
    call that passes carries the project's core memory (core_memory_once).
    A session's call with no agent, where DISPATCH_AGENT is unset and the hook knows
    the session's name, is refused, naming the agent to pass: Claude Code's MCP calls are stateless (protocol
    2026-07-28, no Mcp-Session-Id), so Dispatch can't remember a name between calls and each call carries it. A name a
    call gives is remembered as the session's. Fails open: on any problem it prints nothing and the
    call goes through as it was."""
    if event.get("tool_name") in ("Write", "Edit"):
        return instructions_edit(event)
    inp = event.get("tool_input")
    if not dispatch_tool(event.get("tool_name")) or not isinstance(inp, dict):
        return
    if event.get("agent_id"):
        session = given_name() or session_name(event)[0]
        told = clean_name(inp.get("agent")) if isinstance(inp.get("agent"), str) else ""
        lead = "" if given_name() else session  # the header names the session; without it, only the call can
        helper = helper_of(event)
        if helper and (not lead or told.lower() == lead.lower()):
            if dispatch_tool(event.get("tool_name")) == "get_story":
                note_read(event, inp)
            return core_memory_once(event, inp)
        both = f'agent: "{lead}" (your lead) and ' if lead else ""
        helper = f'"{helper}"' if helper else f'"{subagent_helper(event, inp, session)}" (or the name your lead gave you)'
        return deny(f'you are a subagent of {session or "this session"}, so pass {both}helper: {helper} on this and '
                    f'every Dispatch call{"" if lead else ", and leave agent out"}. Send this call again with '
                    f'{"both" if lead else "it"}; your work is then recorded as your lead\'s helper.')
    if dispatch_tool(event.get("tool_name")) == "get_story":
        note_read(event, inp)
    if given_name():
        return
    sid = str(event.get("session_id") or "")
    if isinstance(inp.get("agent"), str) and inp["agent"].strip():
        told = clean_name(inp["agent"])
        names = load_marks(NAMES)
        if told and sid and (names.get(sid) or {}).get("name") != told:
            names[sid] = {"name": told, "from": "told", "title": (names.get(sid) or {}).get("title", ""), "at": now_iso()}
            save_marks(names, NAMES)
        return
    name = session_name(event)[0]
    if name:
        deny(f'pass agent: "{name}" (your agent name) on this and every Dispatch call. Send this call again with it.')


# A check-out or check-in made over REST, not with the MCP tools (DSP-47): a Bash command (curl, a script) that posts
# to the abilities endpoint. Any other Bash call stops at the first test, so it costs next to nothing.
REST_CALL = re.compile(r"abilities/dispatch/(check-out-next|check-out|check-in)/run")
REST_KEY = re.compile(r'"key"\s*:\s*"([A-Za-z][A-Za-z0-9]{0,9}-\d+)"')


def rest_call(event):
    """(tool name, story) for a Bash call that checked a story out or in over REST, else None. The story comes from
    the reply (its key and status), which must be the story the request named; check_out_next names none."""
    command = str((event.get("tool_input") or {}).get("command") or "")
    found = REST_CALL.search(command)
    if not found:
        return None
    response = event.get("tool_response")
    out = response.get("stdout") if isinstance(response, dict) else response
    story = story_of(out)
    if not story:
        return None  # refused, or the reply wasn't kept (piped away): nothing known changed
    asked = REST_KEY.search(command)
    if found.group(1) != "check-out-next" and (not asked or asked.group(1).upper() != story["key"].upper()):
        return None
    return found.group(1).replace("-", "_"), story


def main(event):
    if event.get("hook_event_name") == "PreToolUse":
        return pre_tool_use(event)
    rest = None
    if event.get("tool_name") == "Bash":
        rest = rest_call(event)
        if not rest:
            return
    SESSION["agent"] = session_name(event)[0]
    if event.get("hook_event_name") == "SessionEnd":
        return session_end(event)
    if event.get("hook_event_name") in ("PreCompact", "SessionStart"):
        return around_compaction(event)
    tool = event.get("tool_name") or ""
    if tool in ("Write", "Edit"):
        ping(event)
        return memory_written(event)
    if rest:
        name, story = rest
    elif not dispatch_tool(tool):
        return
    else:
        name = dispatch_tool(tool)
        story = story_of(event.get("tool_response"))
    agent, helper = SESSION["agent"], helper_of(event)
    if not story:
        return  # refused or unreadable: nothing changed
    mark_id = f"{agent} / {helper}|{story['key']}" if helper else f"{agent}|{story['key']}"
    path = own_transcript(event)
    settle_pending(path)
    if reviews(event.get("tool_response"), mark_id.rsplit("|", 1)[0] + "|review", path, helper):
        return  # a review opened or closed: the story itself didn't change hands

    if name in ("check_out", "check_out_next"):
        if story.get("status") != "active":
            return
        marks = load_marks()
        if mark_id in marks:
            marks[mark_id]["gap"] = True  # checked out again without a check-in the hook saw: keep the earlier start
            marks[mark_id].setdefault("more", [])
            if path not in marks[mark_id]["more"] and path != marks[mark_id]["transcript"]:
                marks[mark_id]["more"].append(path)
        else:
            marks[mark_id] = {"transcript": path, "since": now_iso(), "offsets": {p: size(p) for p in transcripts(path)}}
            if helper and subagent_transcript(path) and path not in load_marks(COUNTED).get("helpers", {}):
                # A helper's first story counts its transcript from the start (its briefing, reading the story):
                # from now on its lead's stretches leave the whole transcript out (DSP-228).
                marks[mark_id].update(since="2000-01-01T00:00:00Z", offsets={path: 0})
        if helper and subagent_transcript(path):
            note_counted(helper_file=path)
        save_marks(marks)
    elif name == "check_in":
        if story.get("status") not in CHECKED_IN:
            return
        marks = load_marks()
        mark = marks.pop(mark_id, None)
        save_marks(marks)
        if not mark:
            log(f"{story['key']}: checked in with no open check-out mark: nothing to send")
            return
        files = {mark["transcript"], path, *mark.get("more", [])} - {""}
        own = ()
        if subagent_transcript(mark["transcript"]):
            # A helper's stretch is its own transcript, even checked in from its lead's session (DSP-228).
            files = {f for f in files if subagent_transcript(f)}
            paths = own = sorted(files)
        else:
            paths = [p for t in sorted(files) for p in transcripts(t)]
        skip = counted_elsewhere(paths, own, mark_id.rsplit("|", 1)[0])
        stamps, calls = [], {}
        used, models = usage_since(paths, parse_ts(mark["since"]), mark.get("offsets"), stamps, calls=calls, skip=skip)
        seen = load_marks(SEEN)
        prune_seen(seen)
        share = dispatch_share([p for p in (own or transcripts(path)) if (None, None) not in skip.get(p, [])], seen)
        save_marks(seen, SEEN)
        unseen = files - {mark["transcript"]} - set(mark.get("joined", []))  # a session that began out of the hook's sight
        send(story["key"], used, models, bool(mark.get("gap")) or bool(unseen), helper, share, session_of(path), busy_seconds(stamps),
             tests=test_runs(calls, test_commands_of(story["key"])), subagent=bool(helper) and all(map(subagent_transcript, files)))
        background(story["key"], calls, path, helper)


def reviews_closed_in(response):
    """(reviews_closed, reviewing) from a Dispatch answer: the agent's closed reviews still waiting for their tokens, and
    "open" when this call opened a review (DSP-119)."""
    def walk(x):
        if isinstance(x, dict):
            if "reviews_closed" in x or x.get("reviewing") in ("open", "closed"):
                return x
            for k in ("structuredContent", "content", "result", "stdout"):
                if k in x:
                    found = walk(x[k])
                    if found:
                        return found
            if x.get("type") == "text":
                return walk(x.get("text"))
        elif isinstance(x, list):
            for item in x:
                found = walk(item)
                if found:
                    return found
        elif isinstance(x, str):
            try:
                return walk(json.loads(x))
            except ValueError:
                return None
        return None
    found = walk(response) or {}
    closed = found.get("reviews_closed")
    return (closed if isinstance(closed, list) else []), found.get("reviewing")


def reviews(response, review_id, path, helper):
    """Review stretches (DSP-119). Dispatch closes an agent's review (it opened another, checked something out, the
    story moved, or it checked the review in) and lists it in its next check-out or check-in answer with the moment it
    closed; each is sent with the usage from its opening up to then. A review opened now gets its mark. Returns True
    when this call opened or closed a review, rather than checking a story out or in."""
    closed, state = reviews_closed_in(response)
    marks = load_marks()
    mark = marks.get(review_id)
    for r in closed:
        if r.get("auto"):
            auto_review_closed(r, review_id.rsplit("|", 1)[0], path, helper)
            continue
        if mark and r.get("key", "").upper() == mark["key"].upper():
            marks.pop(review_id)
            save_marks(marks)
            files = {mark["transcript"], path} - {""}
            paths = [p for t in sorted(files) for p in transcripts(t)]
            stamps, calls = [], {}
            used, models = usage_since(paths, parse_ts(mark["since"]), mark.get("offsets"), stamps, parse_ts(r.get("until")), calls,
                                       counted_elsewhere(paths, own_of(path, helper)))
            send(mark["key"], used, models, len(files) > 1, helper, None, session_of(path), busy_seconds(stamps), review=True,
                 tests=test_runs(calls, test_commands_of(mark["key"])))
            note_counted(review_files=paths, since=mark["since"], until=r.get("until") or "")
            background(mark["key"], calls, path, helper)
            mark = None
    if state == "open":
        story = story_of(response)
        if story:
            marks[review_id] = {"key": story["key"], "transcript": path, "since": now_iso(), "offsets": {p: size(p) for p in transcripts(path)}}
            save_marks(marks)
    return state in ("open", "closed")


# Keeping the skill and this hook up to date (DSP-122). At session start, at most once an hour, the hook asks Dispatch
# for the current client files (GET dispatch/v1/client: each file's SHA-256 and where it goes). Each local copy that
# differs is downloaded, checked against that SHA-256, written beside the old copy and renamed into place, so a
# failed or mismatched download changes nothing. Nothing downloaded is ever run here: the new hook runs from the next
# hook call, once it is the checked file in place. Only names that are plain file names go anywhere, and only into the
# skill's folder or as this hook; a folder or file that is a link (a developer's own copy) is left as it is, and so is
# a computer where the skill or the hook isn't installed. Only https is used, but for this computer itself.


# Moving the connection to "dsp" (DSP-145). The Claude app won't load an MCP server named "dispatch" (it reserves the
# name), so machines set up before are moved at session start: the hook's matchers in settings.json, which Claude Code
# only reads, rewritten in place; the server entry in Claude Code's config through Claude Code's own command (add-json,
# then remove), which keeps ${...} literal and handles the file Claude Code itself writes. A copy of each file goes to
# BACKUPS first. Tried once a day; where it can't be done (no claude command, NO_AUTO_MOVE, a failure), the briefing
# says to run the repair instead.

def claude_json():
    """Claude Code's own config, where user-scope MCP servers live."""
    return os.path.join(os.environ.get("CLAUDE_CONFIG_DIR") or HOME, ".claude.json")


def back_up(path):
    """A copy of path in BACKUPS, keeping the last BACKUPS_KEPT copies of it; never beside the live file."""
    import shutil
    os.makedirs(BACKUPS, mode=0o700, exist_ok=True)
    base = os.path.basename(path).lstrip(".")
    shutil.copy2(path, os.path.join(BACKUPS, f"{base}.{dt.datetime.now().strftime('%Y%m%d-%H%M%S-%f')}"))
    old = sorted(f for f in os.listdir(BACKUPS) if f.startswith(base + "."))
    for f in old[:-BACKUPS_KEPT]:
        os.remove(os.path.join(BACKUPS, f))


def move_matchers():
    """Rewrites this hook's old matchers in settings.json to the ones taking both names. True when it changed them."""
    path = os.path.join(CLAUDE_HOME, "settings.json")
    try:
        with open(path, encoding="utf-8") as f:
            settings = json.load(f)
    except (OSError, ValueError):
        return False
    changed = False
    for event, (old, new) in MATCHERS.items():
        for g in (settings.get("hooks") or {}).get(event) or []:
            ours = isinstance(g, dict) and any("dispatch-tokens.py" in str(h.get("command", "")) for h in g.get("hooks") or [] if isinstance(h, dict))
            if ours and g.get("matcher") in (old, old + "|Bash"):
                g["matcher"] = new + g["matcher"][len(old):]
                changed = True
    if changed:
        back_up(path)
        temp = path + ".dispatch-new"
        with open(temp, "w", encoding="utf-8") as f:
            json.dump(settings, f, indent=2)
            f.write("\n")
        os.replace(temp, path)
    return changed


def servers():
    try:
        with open(claude_json(), encoding="utf-8") as f:
            found = json.load(f).get("mcpServers")
        return found if isinstance(found, dict) else {}
    except (OSError, ValueError, AttributeError):
        return {}


def repair_line():
    how = ('from the Start menu, open "Repair Dispatch setup"' if os.name == "nt"
           else "download the setup from your Dispatch home and run it again (sh dispatch-setup.sh --quiet)")
    return ("Dispatch's connection on this computer is still named dispatch, which the Claude app blocks (it reserves "
            f"the name); it is now dsp. With Claude Code closed, {how}, then start Claude Code again.")


def move_to_dsp():
    """The line the session briefing gets about the move, or ""."""
    import subprocess, shutil
    state = load_marks(MOVE_STATE)
    have = servers()
    old = have.get("dispatch")
    ours = isinstance(old, dict) and "/wp-json/mcp/" in str(old.get("url", ""))
    if not ours:
        if "dsp" in have and state.get("moved") and not state.get("told"):
            state["told"] = now_iso()
            save_marks(state, MOVE_STATE)
            return "Dispatch's connection was renamed dsp (the Claude app reserves dispatch). Restart Claude Code (quit the app and reopen it) to load dsp."
        return ""
    if os.path.exists(NO_AUTO_MOVE):
        return repair_line()
    last = parse_ts(state.get("at"))
    if last and (dt.datetime.now(dt.timezone.utc) - last).total_seconds() < 86400:
        return repair_line()  # tried today: say what to do, and try again tomorrow
    state["at"] = now_iso()
    save_marks(state, MOVE_STATE)
    try:
        move_matchers()
    except (OSError, ValueError) as e:
        log(f"move to dsp: matchers not changed: {e}")
    claude = shutil.which("claude")
    entry = json.dumps(old)
    # A .cmd runs through cmd.exe, which would act on these characters in the entry; the quotes Python escapes are safe.
    if not claude or (claude.lower().endswith((".cmd", ".bat")) and re.search(r"[&|<>^%!]", entry)):
        log("move to dsp: no claude command it can run safely: told to repair")
        return repair_line()
    try:
        back_up(claude_json())
        if "dsp" not in have:
            subprocess.run([claude, "mcp", "add-json", "dsp", entry, "--scope", "user"], capture_output=True, timeout=12, check=True)
        if servers().get("dsp") == old:
            subprocess.run([claude, "mcp", "remove", "dispatch", "--scope", "user"], capture_output=True, timeout=12, check=True)
    except (OSError, subprocess.SubprocessError) as e:
        log(f"move to dsp: {e!r}")
    now = servers()
    if now.get("dsp") == old and "dispatch" not in now:
        state.update(moved=now_iso(), told=now_iso())
        save_marks(state, MOVE_STATE)
        log("move to dsp: renamed")
        return "Dispatch's connection was renamed dsp (the Claude app reserves dispatch). Restart Claude Code (quit the app and reopen it) to load dsp."
    log("move to dsp: the rename didn't hold: told to repair")
    return repair_line()


RERUN = "DISPATCH_HOOK_RERUN"  # set on the run of a just-updated hook, which never checks for updates or runs again


def rerun_updated(event, before):
    """When the update just replaced this very file, runs the new one once for the same event and passes on what it says,
    so its changes (like the move to dsp) take effect at this session start, not the next. True when it ran."""
    import subprocess
    me = os.path.abspath(__file__)
    target = client_target("dispatch-tokens.py", "hook")
    if not target or os.path.abspath(target) != me or file_sha(me) in (before, None):
        return False
    try:
        r = subprocess.run([sys.executable, me], input=json.dumps(event), text=True, capture_output=True,
                           env=dict(os.environ, **{RERUN: "1"}), timeout=25)
    except (OSError, subprocess.SubprocessError) as e:
        log(f"client update: the new hook didn't run: {e!r}")
        return False  # the old code carries on with this start
    log("client update: ran the new hook for this session start")
    if r.stdout.strip():
        print(r.stdout.strip())
    return True


def client_target(name, where):
    """Where a client file goes on this computer, or None: the skill's folder, or this hook's own file."""
    if not isinstance(name, str) or not CLIENT_NAME.fullmatch(name):
        return None
    if where == "skill":
        folder = os.path.join(CLAUDE_HOME, "skills", "dispatch")
        if os.path.islink(folder) or not os.path.isfile(os.path.join(folder, "SKILL.md")):
            return None  # not installed here, or a link to a developer's copy
        return os.path.join(folder, name)
    if where == "hook" and name == "dispatch-tokens.py":
        target = os.path.join(CLAUDE_HOME, "hooks", name)
        return target if os.path.isfile(target) else None
    return None


def file_sha(path):
    import hashlib
    try:
        with open(path, "rb") as f:
            return hashlib.sha256(f.read()).hexdigest()
    except OSError:
        return None


def client_said():
    """What this computer's hook and skill are, for the X-Dispatch-Client header: the version when every file matched
    at the last check, else "behind"; "; failed" when the last update didn't go through."""
    state = load_marks(CLIENT_CHECK)
    said = state.get("version") if state.get("version") and not state.get("behind") else "behind"
    return str(said) + ("; failed" if state.get("failed") else "")


def fetch_client(url, auth, limit):
    import urllib.request
    req = urllib.request.Request(url, headers={"Authorization": "Basic " + auth, CLIENT_HEADER: client_said()})
    with urllib.request.urlopen(req, timeout=8) as r:
        data = r.read(limit + 1)
    if len(data) > limit:
        raise ValueError(f"more than {limit} bytes")
    return data


def replace_file(target, data, executable):
    """Writes data beside target, then renames it into place: the old copy stays whole until the new one is."""
    temp = target + ".dispatch-new"
    try:
        with open(temp, "wb") as f:
            f.write(data)
            f.flush()
            os.fsync(f.fileno())
        try:
            mode = os.stat(target).st_mode & 0o777
        except OSError:
            mode = 0o755 if executable else 0o644
        os.chmod(temp, mode)
        os.replace(temp, target)
    finally:
        if os.path.exists(temp):
            os.remove(temp)


def update_client(force=False):
    """Brings the skill and this hook up to date with Dispatch's, as the comment above says. Returns the check's state."""
    import hashlib, urllib.parse
    state = load_marks(CLIENT_CHECK)
    last = parse_ts(state.get("at"))
    if not force and last and (dt.datetime.now(dt.timezone.utc) - last).total_seconds() < UPDATE_EVERY:
        return state
    root, auth = endpoint(), dispatch_key()
    if not (root and auth):
        return state
    where = urllib.parse.urlsplit(root)
    if where.scheme != "https" and where.hostname not in ("127.0.0.1", "localhost", "::1"):
        log(f"client update: not over https ({where.scheme}): nothing fetched")
        return state
    state["at"] = now_iso()
    try:
        manifest = json.loads(fetch_client(root + "dispatch/v1/client", auth, 200_000))
        files, version = manifest["files"], str(manifest["version"])
        if not isinstance(files, dict):
            raise ValueError("no file list")
    except (OSError, ValueError, KeyError, TypeError) as e:
        log(f"client update: no file list: {e}")  # offline or refused: try again next time, nothing changed
        save_marks(state, CLIENT_CHECK)
        return state
    failed = False
    for name, f in sorted(files.items()):
        f = f if isinstance(f, dict) else {}
        target = client_target(name, f.get("where"))
        want = str(f.get("sha256", "")).lower()
        if not target or os.path.islink(target) or file_sha(target) == want:
            continue
        if not re.fullmatch(r"[0-9a-f]{64}", want):
            failed = True
            continue
        try:
            data = fetch_client(root + "dispatch/v1/client/" + urllib.parse.quote(name), auth, CLIENT_FILE_BYTES)
        except (OSError, ValueError) as e:
            log(f"client update: {name} not fetched: {e}")
            continue
        if hashlib.sha256(data).hexdigest() != want:
            log(f"client update: {name} didn't match its checksum: kept the old copy")
            failed = True
            continue
        try:
            replace_file(target, data, name in ("dispatch-watch", "dispatch-tokens.py"))
        except OSError as e:
            log(f"client update: {name} not written: {e}")
            failed = True
            continue
        log(f"client update: {name} updated to {want[:12]}")
    still = [n for n, f in files.items() if isinstance(f, dict) and client_target(n, f.get("where"))
             and not os.path.islink(client_target(n, f.get("where")))
             and file_sha(client_target(n, f.get("where"))) != str(f.get("sha256", "")).lower()]
    state.update(version=version, behind=bool(still), failed=failed and bool(still))
    save_marks(state, CLIENT_CHECK)
    return state


def memory_type(content):
    """A memory file's type from its frontmatter (top level or under metadata:), as Dispatch sorts it."""
    m = re.search(r"^---\s*\n(.*?)\n---", content, re.S)
    t = re.search(r"^\s*type:\s*(\S+)", m.group(1), re.M) if m else None
    return t.group(1).strip("\"'") if t else ""


# Words that make a memory look like it is about the person or their machines rather than the project (decision #266):
# the import's dry run asks about those, since every memory is the project's, shared by every agent on it (DSP-173).
PERSON_WIDE = re.compile(r"\b(shell|zsh|bash|powershell|ssh|tailnet|tailscale|network|machines?|mac|pc|windows|"
                         r"ledger|backups?|file home|scratchpad|commits?|git|plain words|spelling|tone|always|never)\b", re.I)


def import_memory(args):
    """import-memory FOLDER [--cwd REPO] [--skip A.md,B.md] [--apply --backup-to DIR] (DSP-87): brings a memory
    folder's files into Dispatch once, then has Dispatch write its MEMORY.md from then on. Every memory is kept for the
    repo's project, shared by every agent on it (DSP-173). Without --apply it only says what would go where, and asks
    about those that look like they are about the person or their machines: each belongs in their own CLAUDE.md
    instead, and --skip leaves it out. With --apply, the whole folder is first copied under DIR, each file not skipped
    is filed, the old MEMORY.md's own lines are kept, and Dispatch's MEMORY.md is written. No file is deleted."""
    import argparse
    import shutil
    ap = argparse.ArgumentParser(prog="dispatch-tokens.py import-memory")
    ap.add_argument("folder")
    ap.add_argument("--cwd", default=os.getcwd(), help="the repo the folder belongs to (its Dispatch project)")
    ap.add_argument("--apply", action="store_true")
    ap.add_argument("--backup-to", help="where the folder is copied first (needed with --apply)")
    ap.add_argument("--skip", default="", help="memory files to leave out (about the person, not the project), comma-separated")
    a = ap.parse_args(args)
    folder = os.path.abspath(a.folder)
    found = find_project(a.cwd)
    if not found:
        print(f"{a.cwd} is no Dispatch project's repo (no .dispatch file or git remote): nothing to do.")
        return 1
    # Dispatch says whose repo it is before anything else, dry run or not (DSP-113): a git remote alone isn't a project.
    asked = ability("memory-file", {found[0]: found[1]}, timeout=20)
    if asked is None:
        print("Dispatch didn't answer (check DISPATCH_KEY and the connection): nothing was changed.")
        return 1
    key = asked.get("project")
    if not key:
        print(f"{found[1]} is no Dispatch project's repo: set a project's repo with update_project first. Nothing was changed.")
        return 1
    skip = {n.strip() for n in a.skip.split(",") if n.strip()}
    every = sorted(n for n in os.listdir(folder) if n.endswith(".md") and n != "MEMORY.md")
    names = [n for n in every if n not in skip]
    where = {"user": "a preference", "feedback": "a preference", "reference": "a reference", "project": "a note in the project"}
    wide = []
    for n in sorted(skip):
        print(f"{n}: skipped, left where it is.")
    for n in names:
        with open(os.path.join(folder, n), encoding="utf-8") as f:
            text = f.read()
        kind = memory_type(text)
        print(f"{n}: {where.get(kind, 'a preference')}" + ("" if kind == "project" else f" for {key}"))
        head = text.split("\n---", 2)[0] if text.startswith("---") else text[:300]
        # Type user, a file marked for every project, or one whose words sound person-wide: the person decides.
        if kind != "project" and (kind == "user" or re.search(r"^\s*scope:\s*everywhere", text, re.M) or PERSON_WIDE.search(n + " " + head)):
            wide.append(n)
    if wide:
        print(f"These look like they are about you or your machines rather than {key}: {', '.join(wide)}. Every memory "
              f"is {key}'s, shared by every agent on it. Any that is about you belongs in your own ~/.claude/CLAUDE.md "
              f"instead: put it there yourself, then leave it out with --skip. Any that is how work is done on {key} stays.")
    index = os.path.join(folder, "MEMORY.md")
    if os.path.exists(index):
        print("MEMORY.md: its lines beyond pointers to these files are kept as one preference; then Dispatch writes it.")
    if not a.apply:
        print(f"Dry run for {key}: nothing was changed. Run again with --apply --backup-to DIR.")
        return 0
    if not a.backup_to:
        print("--apply needs --backup-to DIR: the folder is copied there first.")
        return 1
    backup = os.path.join(os.path.abspath(a.backup_to), f"{os.path.basename(os.path.dirname(folder))}-memory-{dt.date.today()}")
    shutil.copytree(folder, backup)
    print(f"Copied to {backup}")
    for n in names + (["MEMORY.md"] if os.path.exists(index) else []):
        with open(os.path.join(folder, n), encoding="utf-8") as f:
            out = ability("memory-filed", {found[0]: found[1], "file": n, "content": f.read(), "files": every},
                          post=True, timeout=20)
        if not out or not out.get("project"):
            print(f"{n}: not filed (Dispatch didn't answer, or the repo is no project's); stopped. The folder is as it was.")
            return 1
        print("\n".join(out.get("done") or [f"{n}: unchanged."]))
    out = ability("memory-file", {found[0]: found[1]}, timeout=20)
    write_memory_md(folder, out["text"])
    print("MEMORY.md is written by Dispatch now; the other files stay where they are.")
    return 0


if __name__ == "__main__":
    if sys.argv[1:2] == ["import-memory"]:
        sys.exit(import_memory(sys.argv[2:]))
    try:
        main(json.load(sys.stdin))
    except Exception as e:  # never break the session
        log(f"hook error: {type(e).__name__}: {e}")
    sys.exit(0)
