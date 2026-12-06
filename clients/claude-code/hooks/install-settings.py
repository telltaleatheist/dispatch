#!/usr/bin/env python3
"""Adds the Dispatch token hook to this machine's Claude Code user settings (~/.claude/settings.json), once: after
the check-out and check-in tools, before compaction (PreCompact; DSP-104), at session start (SessionStart: the
session briefing, DSP-105, and after compaction the reminder), at session end (SessionEnd: a project's transcript,
only when it keeps them, DSP-107), and before each Dispatch call (PreToolUse: the session's agent name when
DISPATCH_AGENT gives none, DSP-101) and each Write or Edit (PreToolUse: a project's CLAUDE.md asks first, DSP-171).

Run on the machine itself (bin/install-hook does that). It keeps every other setting as it is, writes a dated copy
of the old file beside it first, and does nothing if the hook is already there. `--remove` takes it out again.

`--rest` also runs it after Bash calls, to measure check-ins made over REST (curl or a script; DSP-47); `--no-rest`
stops that. Off by default: it starts Python on every Bash call in every session on the machine. With neither, a
reinstall keeps what the machine has.
"""
import datetime as dt
import json
import os
import shutil
import sys

HOME = os.path.expanduser("~")
SETTINGS = os.path.join(HOME, ".claude", "settings.json")
SCRIPT = os.path.join(HOME, ".claude", "hooks", "dispatch-tokens.py").replace("\\", "/")
# Each event the hook runs on, with its matcher (None: every time).
# The MCP server is "dsp" (the Claude app reserves "dispatch", DSP-145); the matchers take both while machines move over.
EVENTS = {"PreToolUse": "mcp__(dsp|dispatch)__.*|Write|Edit", "PostToolUse": "mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit", "PreCompact": None, "SessionStart": "startup|resume|clear|compact",
          "SessionEnd": None}
REST = "|Bash"  # added to PostToolUse with --rest (DSP-47)
OLD_POST = "mcp__dispatch__check_(out|out_next|in)|Write|Edit"  # before DSP-145: a --rest install then still counts as one
MARK = "dispatch-tokens.py"


def group(event, command, rest=False):
    matcher = EVENTS[event] + (REST if rest and event == "PostToolUse" else "") if EVENTS[event] else None
    g = {"matcher": matcher} if matcher else {}
    g["hooks"] = [{"type": "command", "command": command, "timeout": 30}]
    return g


def main():
    remove = "--remove" in sys.argv
    rest = True if "--rest" in sys.argv else False if "--no-rest" in sys.argv else None
    try:
        with open(SETTINGS, encoding="utf-8") as f:
            settings = json.load(f)
    except FileNotFoundError:
        settings = {}
    # Windows: the full path to this Python (python may not be on the hook's PATH). Elsewhere: python3 from the
    # PATH, so a Python upgrade (Homebrew's versioned paths) doesn't break the hook.
    exe = sys.executable.replace("\\", "/") if os.name == "nt" else "python3"
    command = f'"{exe}" "{SCRIPT}"' if os.name == "nt" else f'{exe} "{SCRIPT}"'
    hooks = settings.setdefault("hooks", {})
    if rest is None:  # neither: keep what is installed
        rest = any(g.get("matcher") in (EVENTS["PostToolUse"] + REST, OLD_POST + REST) for g in hooks.get("PostToolUse", [])
                   if any(MARK in h.get("command", "") for h in g.get("hooks", [])))
    changed = False
    for event in EVENTS:
        groups = hooks.get(event, [])
        ours = [g for g in groups if any(MARK in h.get("command", "") for h in g.get("hooks", []))]
        want = [] if remove else [group(event, command, rest)]
        if ours != want:
            hooks[event] = [g for g in groups if g not in ours] + want
            if not hooks[event]:
                del hooks[event]  # only ours was in it: removing leaves the file as it was
            changed = True
    if not changed:
        print("not installed" if remove else "already installed")
        return
    backup = SETTINGS + ".before-dispatch-hook-" + dt.date.today().isoformat()
    if os.path.exists(SETTINGS) and not os.path.exists(backup):  # never overwrite the day's first copy
        shutil.copy2(SETTINGS, backup)
    tmp = SETTINGS + ".tmp"
    with open(tmp, "w", encoding="utf-8") as f:
        json.dump(settings, f, indent=2)
        f.write("\n")
    os.replace(tmp, SETTINGS)
    print("removed" if remove else "installed")


if __name__ == "__main__":
    main()
