<?php defined( 'ABSPATH' ) || exit; ?>
#!/bin/sh
# Dispatch setup for a Linux or Mac account (DSP-81, DSP-58): the same whole setup the Windows installer does, in POSIX
# sh. The same file for everyone: it holds no key, and asks for yours (made on your Dispatch home) when it runs. On
# Linux it is the download; on a Mac it runs inside the signed Dispatch Setup app (bin/build-installer mac), which
# starts it with --dialog. The Mac's differences are all in one place below ("This computer").
#
#   sh dispatch-setup.sh            sets everything up, or repairs it when it's already set up
#   sh dispatch-setup.sh --check    says what each step would do and changes nothing (it does ask Dispatch about a key)
#   sh dispatch-setup.sh --remove   undoes every step
#   sh dispatch-setup.sh --dialog   the same, asking in macOS dialogs (osascript) instead of the terminal, its messages
#                                   in a log in $TMPDIR; when it's set up already, it asks: repair or remove
#   sh dispatch-setup.sh --quiet    sets up or repairs, asking nothing, for an agent or a script (DSP-124): it keeps
#                                   the key saved here when Dispatch still takes it, else uses DISPATCH_KEY from the
#                                   environment, checked first; with neither it stops and changes nothing. The key is
#                                   never shown. Exit code 0 when it's set up.
#
# The steps: find Claude Code and Python 3; ask for the key (hidden) and check it with Dispatch (whoami, the key going
# to curl on its standard input, never on a command line); save it in ~/.config/dispatch/key, which only you can read;
# add the dispatch server (named dsp: the Claude app reserves "dispatch") to Claude Code for this account, its key read from that file by a small headers helper
# (~/.config/dispatch/mcp-headers) each time Claude Code connects, so it works without shell startup files (the
# desktop app doesn't read them); install the Dispatch skill and dispatch-watch; add the token hook (it needs Python 3).
# Without the claude command (only the desktop app), the server goes straight into ~/.claude.json, edited with
# Python 3 (only Dispatch's entry changes) and swapped in whole. A copy of this file is kept in ~/.config/dispatch/setup.sh
# for repairing and removing later.

# Filled in by Dispatch: its address, the same for everyone. The key is asked for when this runs (DSP-78).
DISPATCH_SITE={{SITE}}
DISPATCH_MCP_URL={{MCP_URL}}
# The Dispatch skill (SKILL.md and the reference files it points to, DSP-97), dispatch-watch and the token hook, as
# base64: the files clients/claude-code/bin/install-skill and install-hook install.
SKILL_FILES='SKILL.md lead.md devs.md one-agent.md onboarding.md connecting.md tools.md watch.md points.md'
PAYLOAD_SKILL={{FILE:SKILL.md}}
PAYLOAD_REF_0={{FILE:lead.md}}
PAYLOAD_REF_1={{FILE:devs.md}}
PAYLOAD_REF_2={{FILE:one-agent.md}}
PAYLOAD_REF_3={{FILE:onboarding.md}}
PAYLOAD_REF_4={{FILE:connecting.md}}
PAYLOAD_REF_5={{FILE:tools.md}}
PAYLOAD_REF_6={{FILE:watch.md}}
PAYLOAD_REF_7={{FILE:points.md}}
PAYLOAD_WATCH={{FILE:dispatch-watch}}
PAYLOAD_HOOK={{FILE:dispatch-tokens.py}}

set -eu
HOME_PAGE="$DISPATCH_SITE/wp-admin/admin.php?page=dispatch"
REST_ROOT="${DISPATCH_MCP_URL%mcp/dispatch}"
TODAY=$(date +%Y-%m-%d)
dir="$HOME/.config/dispatch"
KEY_FILE="$dir/key"
SITE_FILE="$dir/site"
HELPER="$dir/mcp-headers"
# With --dialog, the messages go to a log in this account's own temporary folder, so stopping changes nothing here.
LOG="${TMPDIR:-/tmp}/dispatch-setup-$(id -u).log"
KEPT="$dir/setup.sh"
CLAUDE_DIR="$HOME/.claude"
CLAUDE_JSON="$HOME/.claude.json"
SETTINGS="$CLAUDE_DIR/settings.json"
SKILL_DIR="$CLAUDE_DIR/skills/dispatch"
HOOK_FILE="$CLAUDE_DIR/hooks/dispatch-tokens.py"

# This computer: everything that differs between Linux and a Mac.
#   where           what the messages call it
#   claude_places   where Claude Code's installers put the claude command, besides the PATH
#   python_places   Python 3, in order (a Mac's /usr/bin/python3 only works once Apple's developer tools are in:
#                   before that, running it opens Apple's installer, so it's skipped then and offered instead)
#   get_curl, get_python   how to install them
# (The token hook runs Python by name on Linux, and by its full path on a Mac, where the Claude app's PATH may find
# only /usr/bin/python3: see step 6.)
if [ "$(uname -s 2>/dev/null || true)" = Darwin ]; then
	os=mac
	where='this Mac account'
	PATH="$PATH:/opt/homebrew/bin:/usr/local/bin"
	claude_places="$HOME/.local/bin/claude $HOME/.claude/local/claude $HOME/.npm-global/bin/claude /opt/homebrew/bin/claude /usr/local/bin/claude"
	python_places='/usr/bin/python3 /opt/homebrew/bin/python3 /usr/local/bin/python3'
	get_curl='curl comes with macOS'
	get_python="Python 3 comes with Apple's developer tools: in Terminal, xcode-select --install"
else
	os=linux
	where='this Linux account'
	claude_places="$HOME/.local/bin/claude $HOME/.claude/local/claude $HOME/.npm-global/bin/claude /usr/local/bin/claude"
	python_places=''
	get_curl='on Debian or Ubuntu: sudo apt install curl'
	get_python='on Debian or Ubuntu: sudo apt install python3'
fi
STATE="$dir/$os-setup"
python_usable() {
	if [ "$os" = mac ] && [ "$1" = /usr/bin/python3 ] && ! xcode-select -p >/dev/null 2>&1; then return 1; fi
	"$1" -c 'import sys; sys.exit(0 if sys.version_info[0] == 3 else 1)' >/dev/null 2>&1
}

say() { printf '%s\n' "$*"; }
# With --dialog, the questions and the end come in macOS dialogs (osascript), and the rest goes to the log.
#   dialog_text TEXT       asks for the key, typing hidden: prints what was typed; fails on Cancel
#   dialog_pick TEXT B...  buttons B..., the last the default: prints the one pressed
#   dialog_tell TEXT [caution]   a message with OK
dialog_text() {
	osascript -e 'on run argv' -e 'activate' \
		-e 'set r to display dialog (item 1 of argv) with title "Dispatch setup" default answer "" with hidden answer buttons {"Cancel", "Continue"} default button "Continue" cancel button "Cancel" with icon note' \
		-e 'return text returned of r' -e 'end run' "$1" 2>/dev/null
}
dialog_pick() {
	osascript -e 'on run argv' -e 'activate' \
		-e 'set b to items 2 thru -1 of argv' \
		-e 'return button returned of (display dialog (item 1 of argv) with title "Dispatch setup" buttons b default button (count of b) with icon note)' \
		-e 'end run' "$@" 2>/dev/null
}
dialog_tell() {
	osascript -e 'on run argv' -e 'activate' \
		-e 'if item 2 of argv is "caution" then' \
		-e 'display dialog (item 1 of argv) with title "Dispatch setup" buttons {"OK"} default button "OK" with icon caution' \
		-e 'else' -e 'display dialog (item 1 of argv) with title "Dispatch setup" buttons {"OK"} default button "OK" with icon note' \
		-e 'end if' -e 'end run' "$1" "${2:-note}" >/dev/null 2>&1 || true
}
step() { echo; say "$*"; }
ok() { say "  OK: $*"; }
note() { say "  $*"; }
warn() { say "  Note: $*"; }
would() { say "  Would: $*"; }

# Typing stays hidden while the key is read; put it back however this ends. Anything that ends this file early
# without saying why gets a plain message.
hidden=''
stopping=''
ui=terminal
show_typing() { if [ -n "$hidden" ]; then stty echo 2>/dev/null || true; hidden=''; fi; }
on_exit() {
	code=$?
	show_typing
	if [ "$code" -ne 0 ] && [ -z "$stopping" ]; then
		echo
		say 'Something went wrong (see above). Run this setup again to repair it. If it happens again, tell the person'
		say 'who runs your Dispatch what it says.'
		if [ "$ui" = dialog ]; then dialog_tell "Something went wrong, so Dispatch isn't set up yet. Open Dispatch Setup again to repair it.
If it happens again, tell the person who runs your Dispatch, and send them this file: $LOG" caution; fi
	fi
}
trap on_exit EXIT
trap 'show_typing; stopping=1; exit 130' INT TERM

# Stops with a message: nothing more is changed.
stop() {
	stopping=1; echo; printf '%s\n' "$1"
	if [ "$ui" = dialog ]; then dialog_tell "$1" caution; fi
	exit "${2:-1}"
}

mode=install
rest=''
quiet=''
for arg in "$@"; do
	case "$arg" in
	install | repair | --repair) ;;
	--rest) rest=on ;;
	--no-rest) rest=off ;;
	check | --check) mode=check ;;
	remove | --remove | uninstall | --uninstall) mode=remove ;;
	--dialog) ui=dialog ;;
	--quiet | quiet) quiet=1 ;;
	-h | --help | help)
		say 'Dispatch setup: sh dispatch-setup.sh (set up or repair), --check (change nothing), --remove (undo it all),'
		say '--dialog (ask in macOS dialogs), --quiet (ask nothing: the key saved here, else DISPATCH_KEY). --rest also measures check-ins made over REST from Bash; --no-rest stops that.'
		stopping=1; exit 0 ;;
	*) stop "\"$arg\" isn't something this file does. Run it with --check or --remove, or with nothing to set up or repair." ;;
	esac
done
if [ -n "$quiet" ] && [ "$ui" = dialog ]; then stop '--quiet and --dialog go separately: --quiet asks nothing, --dialog asks in dialogs.'; fi
if [ "$ui" = dialog ]; then
	if [ "$mode" = check ]; then stop 'Checking needs a terminal: run it without --dialog.'; fi
	(umask 077 && : >> "$LOG")
	exec >> "$LOG" 2>&1 </dev/null
	printf '\n--- %s\n' "$(date '+%Y-%m-%d %H:%M:%S')"
fi

# A POSIX shell word for $1, in single quotes.
sq() { printf "'%s'" "$(printf '%s' "$1" | sed "s/'/'\\\\''/g")"; }
# $1 as the inside of a JSON string.
js() { printf '%s' "$1" | sed 's/\\/\\\\/g; s/"/\\"/g'; }

# The base64 on standard input, decoded.
unbase64() {
	if command -v base64 >/dev/null 2>&1; then base64 -d
	elif command -v openssl >/dev/null 2>&1; then openssl base64 -d -A
	else "$python" -I -c 'import base64,sys; sys.stdout.buffer.write(base64.b64decode(sys.stdin.read()))'
	fi
}
payload() {
	case "$1" in
	SKILL.md) printf '%s' "$PAYLOAD_SKILL" ;;
	lead.md) printf '%s' "$PAYLOAD_REF_0" ;;
	devs.md) printf '%s' "$PAYLOAD_REF_1" ;;
	one-agent.md) printf '%s' "$PAYLOAD_REF_2" ;;
	onboarding.md) printf '%s' "$PAYLOAD_REF_3" ;;
	connecting.md) printf '%s' "$PAYLOAD_REF_4" ;;
	tools.md) printf '%s' "$PAYLOAD_REF_5" ;;
	watch.md) printf '%s' "$PAYLOAD_REF_6" ;;
	points.md) printf '%s' "$PAYLOAD_REF_7" ;;
	dispatch-watch) printf '%s' "$PAYLOAD_WATCH" ;;
	dispatch-tokens.py) printf '%s' "$PAYLOAD_HOOK" ;;
	esac | unbase64
}
# Whether file $1 is already payload $2, byte for byte.
same_file() { [ -f "$1" ] && payload "$2" | cmp -s - "$1"; }
# Writes payload $2 to $1: to a file beside it, then swapped in.
write_payload() {
	mkdir -p "$(dirname "$1")"
	payload "$2" > "$1.dispatch-setup.tmp"
	mv -f "$1.dispatch-setup.tmp" "$1"
}
remove_if_empty() { if [ -d "$1" ] && [ ! -L "$1" ]; then rmdir "$1" 2>/dev/null || true; fi; }

# Claude Code's command: on the PATH, or where its installers put it.
claude=''
claude_version=''
find_claude() {
	for c in "$(command -v claude 2>/dev/null || true)" $claude_places; do
		if [ -n "$c" ] && [ -f "$c" ] && [ -x "$c" ]; then
			v=$("$c" --version 2>/dev/null | head -n 1 || true)
			case "$v" in *[0-9].[0-9]*) claude=$c; claude_version=$v; return 0 ;; esac
		fi
	done
}

# Python 3, which the token hook runs and which edits Claude Code's settings files.
python=''
find_python() {
	for c in "$(command -v python3 2>/dev/null || true)" $python_places; do
		if [ -n "$c" ] && [ -x "$c" ] && python_usable "$c"; then python=$c; return 0; fi
	done
}

# Edits Claude Code's two settings files with Python 3. Only Dispatch's own entry is put in, replaced or taken out;
# everything else is kept. The new file is written beside the old one, keeps its permissions, then is swapped in.
# A file that isn't JSON, or has the same name twice in one object, is left alone (exit 3); one whose entries aren't
# the shape Claude Code writes, too (exit 4).
#   mcp-url FILE                    prints the dispatch server's address ('' when there is none)
#   mcp-set FILE URL HELPER AGENT   puts the dispatch server in: prints added, replaced or same
#   mcp-remove FILE                 takes it out: prints removed or none
#   hook-set FILE COMMAND BACKUP [REST]  the token hook's entries (PreToolUse, after check-ins, PreCompact, SessionStart,
#                                   SessionEnd): prints added or same (BACKUP: a copy kept first). REST on adds Bash to
#                                   the check-ins' matcher, off takes it out, '' keeps what is there (DSP-47)
#   hook-remove FILE                every entry that runs dispatch-tokens.py: prints removed or none
JSON_PROGRAM='
import json, os, sys, tempfile, shutil
op, path = sys.argv[1], sys.argv[2]
def pairs(items):
    d = {}
    for k, v in items:
        if k in d:
            sys.exit(3)
        d[k] = v
    return d
def load():
    try:
        with open(path, encoding="utf-8") as f:
            text = f.read()
    except FileNotFoundError:
        return {}
    except (OSError, UnicodeDecodeError):
        sys.exit(3)
    if not text.strip():
        return {}
    try:
        data = json.loads(text, object_pairs_hook=pairs)
    except ValueError:
        sys.exit(3)
    if not isinstance(data, dict):
        sys.exit(3)
    return data
def save(data):
    folder = os.path.dirname(path) or "."
    os.makedirs(folder, exist_ok=True)
    fd, tmp = tempfile.mkstemp(prefix=os.path.basename(path) + ".dispatch-setup-", dir=folder)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as f:
            json.dump(data, f, indent=2, ensure_ascii=False)
            f.write("\n")
        try:
            os.chmod(tmp, os.stat(path).st_mode & 0o7777)
        except FileNotFoundError:
            pass
        os.replace(tmp, path)
    except BaseException:
        if os.path.exists(tmp):
            os.unlink(tmp)
        raise
def child(d, name, kind):
    v = d.get(name)
    if v is not None and not isinstance(v, kind):
        sys.exit(4)
    return v
data = load()
if op.startswith("mcp-"):
    servers = child(data, "mcpServers", dict)
    # The server is "dsp": the Claude app will not load one named "dispatch" (DSP-145). A setup from before has that
    # one, which setting up again replaces.
    if op == "mcp-url":
        s = (servers or {}).get("dsp", (servers or {}).get("dispatch"))
        print(s.get("url", "") if isinstance(s, dict) else "")
    elif op == "mcp-set":
        want = {"type": "http", "url": sys.argv[3], "headers": {"X-Dispatch-Agent": sys.argv[5]}, "headersHelper": sys.argv[4]}
        if servers is None:
            servers = data["mcpServers"] = {}
        if servers.get("dsp") == want and "dispatch" not in servers:
            print("same")
        else:
            print("replaced" if "dsp" in servers or "dispatch" in servers else "added")
            servers.pop("dispatch", None)
            servers["dsp"] = want
            save(data)
    elif op == "mcp-remove":
        if servers is None or not ({"dsp", "dispatch"} & set(servers)):
            print("none")
        else:
            servers.pop("dsp", None)
            servers.pop("dispatch", None)
            save(data)
            print("removed")
else:
    # The token hook runs after the check-out and check-in tools, before compaction (PreCompact, DSP-104) and at
    # session start (the session briefing, DSP-105) and at session end (the transcript, when the project keeps them, DSP-107). One entry each, the same ones clients/claude-code/hooks/install-settings.py writes.
    # The matchers take both server names while machines move over to "dsp" (DSP-145). PreToolUse also runs before
    # each Write and Edit, so an agent edit of the CLAUDE.md of a Dispatch project asks the person first (DSP-171).
    events = {"PreToolUse": "mcp__(dsp|dispatch)__.*|Write|Edit", "PostToolUse": "mcp__(dsp|dispatch)__check_(out|out_next|in)|Write|Edit", "PreCompact": None, "SessionStart": "startup|resume|clear|compact", "SessionEnd": None}
    hooks = child(data, "hooks", dict)
    lists = {e: child(hooks or {}, e, list) for e in events}
    ours = {e: [g for g in (lists[e] or []) if "dispatch-tokens.py" in json.dumps(g)] for e in events}
    if op == "hook-set":
        # Bash too, only when asked (DSP-47): it starts the hook on every Bash call of every session.
        rest = sys.argv[5] if len(sys.argv) > 5 else ""
        rest = rest == "on" or (rest == "" and any(g.get("matcher") in (events["PostToolUse"] + "|Bash", "mcp__dispatch__check_(out|out_next|in)|Write|Edit|Bash") for g in ours["PostToolUse"]))
        if rest:
            events["PostToolUse"] += "|Bash"
        def group(e):
            g = {"matcher": events[e]} if events[e] else {}
            g["hooks"] = [{"type": "command", "command": sys.argv[3], "timeout": 30}]
            return g
        if all(ours[e] == [group(e)] for e in events):
            print("same")
        else:
            if os.path.exists(path) and not os.path.exists(sys.argv[4]):
                shutil.copy2(path, sys.argv[4])
            if hooks is None:
                hooks = data["hooks"] = {}
            for e in events:
                if lists[e] is None:
                    lists[e] = hooks[e] = []
                lists[e][:] = [g for g in lists[e] if g not in ours[e]] + [group(e)]
            save(data)
            print("added")
    elif op == "hook-remove":
        if not any(ours.values()):
            print("none")
        else:
            for e in events:
                if ours[e]:
                    lists[e][:] = [g for g in lists[e] if g not in ours[e]]
                    if not lists[e]:
                        del hooks[e]  # only ours was in it: the file goes back to how it was
            save(data)
            print("removed")
'
# Runs one of those, its answer in $edited; on a refusal, stops with what's wrong with which file.
edited=''
json_edit() {
	if edited=$("$python" -I -c "$JSON_PROGRAM" "$@"); then return 0; else code=$?; fi
	case "$code" in
	3) stop "Claude Code's settings file $2 isn't valid JSON (or has a name twice), so setup left it alone.
Open Claude Code once (it repairs it), then run this setup again." ;;
	4) stop "Claude Code's settings file $2 has an entry setup doesn't understand, so it left it alone." ;;
	*) stop "Setup couldn't change Claude Code's settings file $2 (see above). Nothing more was changed." ;;
	esac
}

# The address of the dispatch server Claude Code has for this account: '' when none, '?' when it can't tell.
read_mcp_url() {
	if [ ! -f "$CLAUDE_JSON" ]; then printf ''; return 0; fi
	if [ -z "$python" ]; then
		if grep -q '"dsp"\|"dispatch"' "$CLAUDE_JSON"; then printf '?'; fi
		return 0
	fi
	"$python" -I -c "$JSON_PROGRAM" mcp-url "$CLAUDE_JSON" 2>/dev/null || printf '?'
}

# Reads the key into $key, without showing it where the terminal allows. Fails when there's nothing more to read.
read_key() {
	key=''
	printf '  Your key: '
	if [ -t 0 ] && stty -echo 2>/dev/null; then hidden=1; fi
	if ! IFS= read -r key; then show_typing; echo; return 1; fi
	show_typing; echo
	key=$(printf '%s' "$key" | tr -d ' \t\r\n')
}

# Asks Dispatch whose key it is (whoami). Sets who_user and who_agent, or problem. The key goes to curl on its
# standard input, never on its command line.
check_key() {
	who_user=''; who_agent=''; problem=''
	if ! command -v curl >/dev/null 2>&1; then
		problem="curl isn't installed, so the key can't be checked with Dispatch. Install curl ($get_curl),
then run this setup again."
		return 0
	fi
	if ! out=$(printf 'Authorization: Basic %s\n' "$1" | curl -s -m 30 -H @- -w '\n%{http_code}' "${REST_ROOT}wp-abilities/v1/abilities/dispatch/whoami/run"); then
		problem="Couldn't reach Dispatch at $DISPATCH_SITE. Check this computer's internet connection, then try again."
		return 0
	fi
	code=$(printf '%s\n' "$out" | tail -n 1)
	body=$(printf '%s\n' "$out" | sed '$d')
	case "$code" in
	200) ;;
	401|403)
		problem="Dispatch didn't accept that key. Check you copied all of it (the Copy button on your Dispatch home copies it whole),
or make a new one there: $HOME_PAGE"
		return 0 ;;
	*)
		problem="Dispatch answered with an error ($code). Wait a few minutes and try again."
		return 0 ;;
	esac
	who_user=$(printf '%s' "$body" | sed -n 's/.*"user":"\([^"]*\)".*/\1/p')
	who_agent=$(printf '%s' "$body" | sed -n 's/.*"agent":"\([^"]*\)".*/\1/p')
	case "$body" in
	*'"can_write":true'*) ;;
	*) problem="Your Dispatch login ($who_user) can't change anything in Dispatch.
Ask the person who runs your Dispatch to make it a Dispatch user, then run this setup again." ;;
	esac
}

# Asks for the key in a dialog until Dispatch takes one, saying what was wrong with the last one. Stops on Cancel.
ask_key_dialog() {
	ask="Paste your Dispatch key. Make one on your Dispatch home and press Copy there:
$HOME_PAGE"
	while :; do
		if ! key=$(dialog_text "$ask"); then key=''; fi
		key=$(printf '%s' "$key" | tr -d ' \t\r\n')
		if [ -z "$key" ]; then
			stop "No key, so nothing was changed. Make a key on your Dispatch home, then open Dispatch Setup again:
$HOME_PAGE"
		fi
		case "$key" in
		*[!A-Za-z0-9+/=]*)
			ask="That doesn't look like a Dispatch key: a key is one long line of letters and digits. Copy it again and paste it here."
			continue ;;
		esac
		check_key "$key"
		if [ -z "$problem" ]; then return 0; fi
		case "$problem" in "Your Dispatch login"* | "curl isn't"*) stop "$problem

No key was saved, so nothing was changed." ;; esac
		ask="$problem

Paste the key again:"
	done
}

# Asks for the key until Dispatch takes one. Stops when Enter is pressed on its own, or there's nothing to read.
ask_key() {
	if [ "$ui" = dialog ]; then ask_key_dialog; return 0; fi
	echo
	note "This needs your Dispatch key. Make one on your Dispatch home and press Copy: $HOME_PAGE"
	while :; do
		echo
		note 'Paste your key and press Enter (it stays hidden). Press Enter on its own to stop.'
		if ! read_key || [ -z "$key" ]; then
			stop "No key, so nothing was changed. Make a key on your Dispatch home, then run this file again:
  $HOME_PAGE"
		fi
		case "$key" in
		*[!A-Za-z0-9+/=]*)
			say "  That doesn't look like a Dispatch key: a key is one long line of letters and digits. Copy it again and paste it."
			continue ;;
		esac
		check_key "$key"
		if [ -z "$problem" ]; then return 0; fi
		printf '%s\n' "$problem" | sed 's/^/  /'
		case "$problem" in "Your Dispatch login"* | "curl isn't"*) stop 'No key was saved, so nothing was changed.' ;; esac
	done
}

state_get() { if [ -f "$STATE" ]; then sed -n "s/^$1=//p" "$STATE" | head -n 1; fi; }

# The entry Claude Code gets: the address, the agent's name from DISPATCH_AGENT when it's set (empty otherwise, so
# Dispatch goes by the key's name), and the Authorization header from the helper, which reads the key file.
helper_command="sh $(sq "$HELPER")"
AGENT_HEADER='${DISPATCH_AGENT:-}'

write_helper() {
	cat > "$HELPER.tmp" <<'HELPER'
#!/bin/sh
# Dispatch's key for Claude Code's dispatch server: Claude Code runs this (its headersHelper) each time it connects,
# and sends what it prints as the Authorization header. DISPATCH_KEY when it's set, else the key file beside this one,
# so it works where the shell's variables don't reach (the desktop app). Made by Dispatch's setup; it holds no key.
k=${DISPATCH_KEY:-}
if [ -z "$k" ]; then k=$(cat "$(dirname "$0")/key" 2>/dev/null || true); fi
k=$(printf '%s' "$k" | tr -cd 'A-Za-z0-9+/=')
printf '{"Authorization":"Basic %s"}\n' "$k"
HELPER
	chmod 700 "$HELPER.tmp"
	mv -f "$HELPER.tmp" "$HELPER"
}

do_remove() {
	step "Taking Dispatch off $where"
	settings_made=$(state_get settings_made)
	claude_json_made=$(state_get claude_json_made)
	computer=$(state_get computer)
	find_claude
	find_python
	if [ -n "$claude" ]; then
		gone=''
		for name in dsp dispatch; do
			if "$claude" mcp remove "$name" --scope user >/dev/null 2>&1; then gone=1; fi
		done
		if [ -n "$gone" ]; then ok 'Removed the dispatch server (dsp) from Claude Code.'
		else note 'Claude Code had no dispatch server for this account.'; fi
	elif [ -n "$python" ]; then
		have=$(read_mcp_url)
		if [ -n "$have" ] && [ -f "$CLAUDE_JSON" ] && [ ! -e "$CLAUDE_JSON.before-dispatch-setup-$TODAY" ]; then cp -p "$CLAUDE_JSON" "$CLAUDE_JSON.before-dispatch-setup-$TODAY"; fi
		if json_edit mcp-remove "$CLAUDE_JSON" && [ "$edited" = removed ]; then ok "Took the dispatch server out of Claude Code's settings ($CLAUDE_JSON)."
		else note 'Claude Code had no dispatch server for this account.'; fi
	elif [ -n "$(read_mcp_url)" ]; then
		warn "Claude Code's settings ($CLAUDE_JSON) still have the dispatch server: taking it out needs the claude command or Python 3."
	fi
	# Setup made Claude Code's settings file (nothing had run Claude Code yet): if nothing else is in it now, it goes.
	if [ "$claude_json_made" = 1 ] && [ -f "$CLAUDE_JSON" ] && [ "$(tr -d ' \t\r\n' < "$CLAUDE_JSON")" = '{"mcpServers":{}}' ]; then
		rm -f "$CLAUDE_JSON" "$CLAUDE_JSON".before-dispatch-setup-*
		ok 'Deleted the Claude Code settings file setup had made, now empty.'
	fi

	if [ -n "$python" ]; then
		if json_edit hook-remove "$SETTINGS" && [ "$edited" = removed ]; then
			ok "Took the token hook out of Claude Code's settings ($SETTINGS)."
			if [ "$settings_made" = 1 ] && [ "$(tr -d ' \t\r\n' < "$SETTINGS")" = '{"hooks":{}}' ]; then
				rm -f "$SETTINGS"
				ok 'Deleted the settings file setup had made, now empty.'
			fi
		else
			note "Claude Code's settings have no token hook."
		fi
	elif [ -f "$SETTINGS" ] && grep -q 'dispatch-tokens\.py' "$SETTINGS"; then
		warn "Claude Code's settings ($SETTINGS) still run the token hook: taking it out needs Python 3."
	fi
	if [ -f "$HOOK_FILE" ]; then rm -f "$HOOK_FILE"; ok 'Deleted the token hook.'; fi
	remove_if_empty "$CLAUDE_DIR/hooks"

	if [ -L "$SKILL_DIR" ]; then
		note "The Dispatch skill is a link ($SKILL_DIR), so it was left as it is."
	elif [ -f "$SKILL_DIR/SKILL.md" ] || [ -f "$SKILL_DIR/dispatch-watch" ]; then
		for name in $SKILL_FILES dispatch-watch; do rm -f "$SKILL_DIR/$name"; done
		remove_if_empty "$SKILL_DIR"
		remove_if_empty "$CLAUDE_DIR/skills"
		ok 'Deleted the Dispatch skill.'
	else
		note 'The Dispatch skill was not installed.'
	fi

	if [ -f "$KEY_FILE" ]; then ok "Deleted the Dispatch key ($KEY_FILE)."; else note 'No Dispatch key was saved on this account.'; fi
	rm -f "$KEY_FILE" "$KEY_FILE.before-setup" "$SITE_FILE" "$HELPER" "$STATE" "$KEPT" "$dir/token-marks.json" "$dir/token-hook.log" "$dir/token-hook.log.old" "$dir"/.marks-*
	remove_if_empty "$dir"
	remove_if_empty "$HOME/.config"

	# With no settings file before setup, its dated copies are only of what setup itself wrote.
	if [ "$settings_made" = 1 ]; then rm -f "$SETTINGS".before-dispatch-hook-*; fi
	kept=$(ls -d "$CLAUDE_JSON".before-dispatch-setup-* "$SETTINGS".before-dispatch-hook-* 2>/dev/null || true)
	if [ -n "$kept" ]; then
		note 'The copies setup kept of your Claude Code settings are still there, in case you want one back:'
		printf '%s\n' "$kept" | sed 's/^/    /'
	fi
	if [ -n "$computer" ]; then name="\"$computer\""; else name="this computer's key"; fi
	echo
	say "Dispatch is off $where."
	say "The key itself still works until it's revoked: on your Dispatch home ($HOME_PAGE)"
	say "revoke $name. Close any open Claude Code windows (and quit the Claude app) so they forget it too."
	if [ "$ui" = dialog ]; then dialog_tell "Dispatch is off $where.

The key itself still works until it's revoked: on your Dispatch home, revoke $name:
$HOME_PAGE

Quit the Claude app (and close any Claude Code windows) so they forget it too."; fi
	stopping=1
	exit 0
}

echo
say "Dispatch setup for $where"
if [ "$mode" = check ]; then say 'Checking only: nothing on this computer will change.'; fi
if [ "$mode" = remove ]; then do_remove; fi
# Opened again once it's set up, the app asks what to do.
if [ "$ui" = dialog ] && [ -f "$STATE" ]; then
	choice=$(dialog_pick "Dispatch is already set up on $where. Repair it, or take Dispatch off?" Cancel 'Take Dispatch off' Repair || true)
	case "$choice" in
	Repair) ;;
	'Take Dispatch off') do_remove ;;
	*) say 'Cancelled: nothing was changed.'; stopping=1; exit 0 ;;
	esac
fi

# Whether Claude Code had its settings files before setup first ran: if not, remove deletes the ones setup made.
if [ -f "$STATE" ]; then
	settings_made=$(state_get settings_made)
	claude_json_made=$(state_get claude_json_made)
	note 'Dispatch is already set up for this account: repairing it.'
else
	settings_made=0; if [ ! -f "$SETTINGS" ]; then settings_made=1; fi
	claude_json_made=0; if [ ! -f "$CLAUDE_JSON" ]; then claude_json_made=1; fi
fi

# 1. Claude Code
step 'Step 1 of 6: Claude Code'
find_claude
if [ -n "$claude" ]; then
	ok "Found Claude Code $claude_version ($claude)."
else
	note "The claude command isn't installed for this account. That's fine for the Claude desktop app:"
	note "setup adds Dispatch to Claude Code's settings itself ($CLAUDE_JSON)."
fi

# 2. Python 3
step 'Step 2 of 6: Python 3 (Dispatch uses it to count the tokens each story takes)'
find_python
if [ -n "$python" ]; then
	ok "Found Python 3 ($python)."
else
	warn "Python 3 isn't installed ($get_python). Carrying on without the token hook:"
	note 'Dispatch works, but stories will show tokens as not measured. Run this setup again after installing it.'
	if [ "$ui" = dialog ] && [ "$os" = mac ] && [ "$mode" = install ]; then
		pick=$(dialog_pick "Python 3 isn't on this Mac yet. Dispatch uses it to count the tokens each story takes; everything else works without it.

It comes with Apple's developer tools. Install them now? (Apple's installer opens; setup carries on meanwhile. Open Dispatch Setup again once they're in.)" 'Not now' 'Install them' || true)
		if [ "$pick" = 'Install them' ]; then
			xcode-select --install >/dev/null 2>&1 || true
			note "Opened Apple's installer for the developer tools."
		fi
	fi
fi

# 3. The key: the one saved here, if Dispatch still takes it and you keep it, or one pasted in and checked first.
step 'Step 3 of 6: your Dispatch key'
old_key=''
if [ -f "$KEY_FILE" ]; then old_key=$(tr -d ' \t\r\n' < "$KEY_FILE"); fi
key=''
if [ -n "$old_key" ]; then
	check_key "$old_key"
	if [ -z "$problem" ]; then
		ok "This account already has a Dispatch key that works. Dispatch knows this computer as \"$who_agent\" (your login: $who_user)."
		answer=''
		if [ "$mode" = install ] && [ "$ui" = dialog ]; then
			pick=$(dialog_pick "There's a Dispatch key saved here that works: Dispatch knows it as \"$who_agent\" (your login: $who_user). Keep it?" 'Paste another' 'Keep it' || true)
			if [ "$pick" = 'Paste another' ]; then answer=new; fi
		elif [ "$mode" = install ] && [ -z "$quiet" ]; then
			printf '  Press Enter to keep it, or type new and press Enter to paste another: '
			IFS= read -r answer || answer=''
			if [ ! -t 0 ]; then echo; fi
			answer=$(printf '%s' "$answer" | tr -d ' \t\r\n' | tr 'A-Z' 'a-z')
		fi
		if [ "$answer" != new ]; then key=$old_key; fi
	else
		warn "The Dispatch key saved here ($KEY_FILE) doesn't work any more:"
		printf '%s\n' "$problem" | sed 's/^/  /'
	fi
fi
env_key=$(printf '%s' "${DISPATCH_KEY:-}" | tr -d ' \t\r\n')
if [ -z "$key" ] && [ -n "$quiet" ] && [ "$mode" = install ]; then
	# Asking nothing: DISPATCH_KEY from the environment, checked with Dispatch before anything is saved.
	case "$env_key" in
	'') stop "No key, so nothing more was changed. --quiet uses the key saved here ($KEY_FILE), else DISPATCH_KEY from the
environment, and neither is there. Make a key on your Dispatch home and set DISPATCH_KEY to it: $HOME_PAGE" ;;
	*[!A-Za-z0-9+/=]*) stop "DISPATCH_KEY doesn't look like a Dispatch key (one long line of letters and digits), so nothing more was changed." ;;
	esac
	check_key "$env_key"
	if [ -n "$problem" ]; then stop "DISPATCH_KEY from the environment didn't work, so nothing more was changed.
$problem"; fi
	key=$env_key
	ok "Using DISPATCH_KEY from the environment. Dispatch knows this computer as \"$who_agent\" (your login: $who_user)."
fi
if [ -z "$key" ]; then
	if [ "$mode" = check ]; then
		would "ask for your Dispatch key (made on your Dispatch home, $HOME_PAGE) and check it with Dispatch."
	else
		ask_key
		ok "Dispatch knows this computer as \"$who_agent\" (your login: $who_user)."
	fi
fi
if [ "$mode" = check ]; then
	would "save the key in $KEY_FILE (only you can read it) and the Dispatch address in $SITE_FILE: $DISPATCH_SITE"
else
	(umask 077 && mkdir -p "$dir")
	chmod 700 "$dir"
	if [ -n "$old_key" ] && [ "$old_key" != "$key" ]; then cp -p "$KEY_FILE" "$KEY_FILE.before-setup"; fi
	(umask 077 && printf '%s\n' "$key" > "$KEY_FILE.tmp")
	chmod 600 "$KEY_FILE.tmp"
	mv -f "$KEY_FILE.tmp" "$KEY_FILE"
	printf '%s\n' "$DISPATCH_SITE" > "$SITE_FILE"
	if [ -n "$old_key" ] && [ "$old_key" != "$key" ]; then ok "Replaced the Dispatch key saved here with the one you pasted ($KEY_FILE)."
	elif [ "$old_key" = "$key" ]; then ok "Kept your Dispatch key in $KEY_FILE (only you can read it)."
	else ok "Saved your Dispatch key in $KEY_FILE (only you can read it). It is never shown."; fi
	ok "Saved the Dispatch address in $SITE_FILE: $DISPATCH_SITE"
	computer=$who_agent
fi
if [ -n "${DISPATCH_KEY:-}" ] && [ "${DISPATCH_KEY:-}" != "$key" ]; then
	warn 'DISPATCH_KEY is set in this terminal and is not this key. Claude Code started from a terminal uses DISPATCH_KEY'
	note 'first: take it out of your shell startup file (~/.bashrc, ~/.profile or ~/.zshrc), or set it to this key.'
fi

# 4. The dispatch server in Claude Code, for this account.
step 'Step 4 of 6: connecting Claude Code to Dispatch'
if [ "$mode" = check ]; then
	have=$(read_mcp_url)
	if [ -z "$have" ]; then would "add the dispatch server ($DISPATCH_MCP_URL) to Claude Code for this account."
	elif [ "$have" = '?' ]; then would "add the dispatch server ($DISPATCH_MCP_URL) to Claude Code, replacing the one it has."
	else would "renew Claude Code's dispatch server ($have now) as $DISPATCH_MCP_URL"; fi
	note "Its key would come from $KEY_FILE, read by $HELPER each time Claude Code connects."
	if [ -z "$claude" ]; then
		if [ -n "$python" ]; then note "Would write it into $CLAUDE_JSON itself, since the claude command isn't installed."
		elif [ -f "$CLAUDE_JSON" ]; then warn "Without the claude command or Python 3, setup can't change $CLAUDE_JSON: install one of them first."; fi
	fi
	if [ -f "$CLAUDE_JSON" ]; then note "Would first keep a copy of $CLAUDE_JSON as $CLAUDE_JSON.before-dispatch-setup-$TODAY"; fi
else
	write_helper
	ok "Installed $HELPER (Claude Code runs it for the key)."
	if [ -f "$CLAUDE_JSON" ] && [ ! -e "$CLAUDE_JSON.before-dispatch-setup-$TODAY" ]; then
		cp -p "$CLAUDE_JSON" "$CLAUDE_JSON.before-dispatch-setup-$TODAY"
		note "Kept a copy of Claude Code's settings first: $CLAUDE_JSON.before-dispatch-setup-$TODAY"
	fi
	entry="{\"type\":\"http\",\"url\":\"$(js "$DISPATCH_MCP_URL")\",\"headers\":{\"X-Dispatch-Agent\":\"$(js "$AGENT_HEADER")\"},\"headersHelper\":\"$(js "$helper_command")\"}"
	if [ -n "$claude" ]; then
		# Named dsp, since the Claude app won't load a server named dispatch (it reserves the name; DSP-145).
		"$claude" mcp remove dispatch --scope user >/dev/null 2>&1 || true
		"$claude" mcp remove dsp --scope user >/dev/null 2>&1 || true
		if ! out=$("$claude" mcp add-json --scope user dsp "$entry" 2>&1); then
			stop "Claude Code didn't add the dispatch server: $out
Run this setup again to repair it."
		fi
		ok 'Added the dispatch server to Claude Code, for this account.'
	elif [ -n "$python" ]; then
		if json_edit mcp-set "$CLAUDE_JSON" "$DISPATCH_MCP_URL" "$helper_command" "$AGENT_HEADER" && [ "$edited" = same ]; then
			ok "Claude Code's settings already have the dispatch server ($CLAUDE_JSON)."
		else
			ok "Added the dispatch server to Claude Code's settings ($CLAUDE_JSON), for this account."
		fi
	elif [ ! -f "$CLAUDE_JSON" ]; then
		(umask 077 && printf '{\n  "mcpServers": {\n    "dsp": %s\n  }\n}\n' "$entry" > "$CLAUDE_JSON")
		ok "Added the dispatch server to Claude Code's settings ($CLAUDE_JSON), for this account."
	else
		stop "Setup can't add Dispatch to Claude Code's settings ($CLAUDE_JSON) without the claude command or Python 3.
Install Python 3 (on Debian or Ubuntu: sudo apt install python3), then run this setup again. Your key is saved."
	fi
fi

# 5. The skill
step 'Step 5 of 6: the Dispatch skill (how Claude works with Dispatch)'
if [ -L "$SKILL_DIR" ]; then
	note "The Dispatch skill is a link ($SKILL_DIR -> $(readlink "$SKILL_DIR")), so it was left as it is."
else
	for name in $SKILL_FILES dispatch-watch; do
		f="$SKILL_DIR/$name"
		if same_file "$f" "$name"; then ok "$name is up to date."
		elif [ "$mode" = check ]; then would "install $f"
		else write_payload "$f" "$name"; ok "Installed $f"; fi
	done
	if [ "$mode" != check ]; then chmod 755 "$SKILL_DIR/dispatch-watch"; fi
fi

# 6. The token hook
step 'Step 6 of 6: the token hook'
if [ "$os" = mac ]; then hook_command="$(sq "$python") $(sq "$HOOK_FILE")"; else hook_command="python3 $(sq "$HOOK_FILE")"; fi
if [ -z "$python" ]; then
	if [ "$mode" = check ]; then would 'install the token hook once Python 3 is installed.'
	else warn 'Skipped: it needs Python 3. Run this setup again after installing it to add it.'; fi
elif [ "$mode" = check ]; then
	if same_file "$HOOK_FILE" dispatch-tokens.py; then ok 'dispatch-tokens.py is up to date.'; else would "install $HOOK_FILE"; fi
	if [ -f "$SETTINGS" ] && grep -q 'dispatch-tokens\.py' "$SETTINGS"; then would "renew the token hook's entry in $SETTINGS"
	else would "add the token hook to $SETTINGS (keeping a dated copy of the file first)"; fi
else
	if same_file "$HOOK_FILE" dispatch-tokens.py; then ok 'dispatch-tokens.py is up to date.'
	else write_payload "$HOOK_FILE" dispatch-tokens.py; ok "Installed $HOOK_FILE"; fi
	if json_edit hook-set "$SETTINGS" "$hook_command" "$SETTINGS.before-dispatch-hook-$TODAY" "$rest" && [ "$edited" = same ]; then
		ok "Claude Code's settings already have the token hook ($SETTINGS)."
	else
		ok "Added the token hook to Claude Code's settings ($SETTINGS)."
		if [ -f "$SETTINGS.before-dispatch-hook-$TODAY" ]; then note "The settings as they were: $SETTINGS.before-dispatch-hook-$TODAY"; fi
	fi
fi

if [ "$mode" != check ]; then
	printf 'computer=%s\nuser=%s\nsite=%s\nsettings_made=%s\nclaude_json_made=%s\nset_up=%s\n' \
		"$computer" "$who_user" "$DISPATCH_SITE" "$settings_made" "$claude_json_made" "$(date '+%Y-%m-%dT%H:%M:%S')" > "$STATE"
	# A copy of this file, for repairing and removing later.
	if [ -f "$0" ] && [ "$0" != "$KEPT" ] && cp "$0" "$KEPT.tmp" 2>/dev/null; then mv -f "$KEPT.tmp" "$KEPT"; fi
fi

# The check: Dispatch takes the key, and Claude Code reaches Dispatch with it.
step 'Checking it works'
if [ -n "$key" ]; then
	check_key "$key"
	if [ -n "$problem" ]; then stop "Not ready yet. $problem"; fi
	ok "Dispatch knows this computer as \"$who_agent\" (your login: $who_user)."
else
	would 'check the key with Dispatch once you paste it.'
fi
if [ "$mode" != check ] && [ -n "$claude" ]; then
	seen=$("$claude" mcp get dsp 2>&1 || true)
	case "$seen" in
	*'Status:'*Connected*) ok 'Claude Code connects to Dispatch.' ;;
	*'Status:'*[Ff]ailed*) stop "Not ready yet. Claude Code couldn't connect to Dispatch at $DISPATCH_MCP_URL.
Check this computer's internet connection, then run this setup again to repair it." ;;
	*) warn "Couldn't ask Claude Code whether it connects. Start Claude Code and say hello to find out." ;;
	esac
elif [ "$mode" != check ]; then
	have=$(read_mcp_url)
	if [ "$have" != "$DISPATCH_MCP_URL" ] && [ "$have" != '?' ]; then
		stop "Not ready yet. Claude Code's settings ($CLAUDE_JSON) don't have the dispatch server after all.
Quit the Claude app fully, then run this setup again to repair it."
	fi
	ok "Claude Code's settings have the dispatch server ($CLAUDE_JSON)."
fi

echo
if [ "$mode" = check ]; then
	say 'Check finished: nothing was changed. Run this file without --check to set it up.'
	stopping=1
	exit 0
fi
if [ "$ui" = dialog ]; then
	if [ -n "$claude" ]; then ready='Close Claude Code if it is open, then open it again (in the Claude app: quit it fully and open it), and say hello.'
	else ready="Quit the Claude app fully, open it again, and say hello in its Code tab."; fi
	if [ -z "$python" ]; then ready="$ready

Tokens won't be counted until Python 3 is installed ($get_python) and Dispatch Setup is opened again."; fi
	say 'Ready.'
	dialog_tell "Ready. Dispatch knows this computer as \"$who_agent\" (your login: $who_user).

$ready

To repair it or take Dispatch off later, open Dispatch Setup again."
	stopping=1
	exit 0
fi
if [ -n "$claude" ]; then
	say 'Ready: open Claude Code and say hello. If Claude Code is open now, close it and open it again.'
else
	say 'Ready: restart the Claude app (quit it fully, then open it again) so it sees Dispatch, then say hello in'
	say 'its Code tab. Or install Claude Code: https://claude.com/claude-code'
fi
if [ -z "$python" ]; then say "Tokens won't be counted until Python 3 is installed and this setup is run again."; fi
if [ -f "$KEPT" ]; then
	say "To repair it later: sh $(sq "$KEPT")    To take Dispatch off: sh $(sq "$KEPT") --remove"
fi
stopping=1
exit 0
