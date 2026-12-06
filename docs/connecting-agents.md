# Setting up a machine to work with Dispatch

For a new person (or a new machine) whose Claude Code agents will work on projects in Dispatch. It takes about ten
minutes, once per machine. Nothing here goes in a project's repo: the key and the server's address stay on the
machine.

## 1. A login and a key (the owner does this)

- In wp-admin, **Users → Add New**: a login for the person. New people are **Dispatch users** unless another role
  is picked (Dispatch owner is for someone who decides releases and answers questions).
- On the computer being set up, the person logs in at `/login` and lands on their **Dispatch home** in the back end
  (wp-admin → Dispatch; "Your home" in the site's bar). Everyone but the owner sees only Dispatch's pages and their
  own profile there; the board is a link away. On the home page they:
  1. **Download the installer** for their system (the button for the computer they're on comes first). It's the same
     file for everyone and holds no key.
  2. **Make a key for the computer**: name it ("Sarah's laptop") and press **Create key**. The key is shown once,
     with a **Copy** button.
  3. Open the installer (Windows: double-click `dispatch-setup.exe`; Mac: open `dispatch-setup.zip`, then the **Dispatch Setup** app;
     Linux: `sh dispatch-setup.sh`) and **paste the key when it asks**. It checks the key with Dispatch before
     saving it; a wrong key gets plain words and another try.

  **On Windows it does every step below** (2, 4, 5 and 6). It is a setup wizard (DSP-80) with no command prompt:
  Welcome; the key, in a password box, checked with Dispatch before Next goes on; Python, only if it's missing
  (install it with winget, or carry on without the token counter); a progress page listing each step; and Finish,
  "Ready: open Claude Code (or the Claude app's Code tab) and say hello" or exactly what's wrong. It saves the key,
  adds the server to Claude Code, and installs the skill and the token hook. It needs no administrator. **Repair
  Dispatch setup** in the Start menu runs it again (leave the key box empty to keep the key); Settings > Apps >
  **Dispatch for Claude Code** > Uninstall takes it all off. It isn't code-signed yet, so Windows asks once: More
  info, Run anyway. The plain script it replaced, `dispatch-setup.cmd`, is under "by hand" on the home page and runs
  the same steps in a PowerShell window: run it again to repair; `dispatch-setup.cmd check` says what it would do and
  changes nothing; `dispatch-setup.cmd remove` takes it all off. **On Linux and a Mac it does every step too**
  (DSP-81, DSP-58), with the key in `~/.config/dispatch/key` read by a headers helper, so no shell profile line is
  needed. On a Mac the Dispatch Setup app (signed and notarized) asks in dialogs, with no Terminal window; open it
  again to repair or take Dispatch off. On Linux, `sh ~/.config/dispatch/setup.sh` repairs and `--remove` undoes.
- The home page lists each computer's key with when it was last used, **Rename** and **Revoke**. One key per machine,
  so one can be revoked without the others. Renaming changes the name its agents go by from then on; the history
  keeps the old one. Its "by hand" section shows the commands to save a key without the installer.

## 2. Save the key

On macOS or Linux, the key goes in `~/.config/dispatch/key` (one line, `chmod 600`), and the shell's profile
exports it:

```sh
export DISPATCH_KEY="$(cat ~/.config/dispatch/key)"
```

On Windows, it is a user environment variable, `DISPATCH_KEY`. Never paste the key into a story, a note, a log or a
message. To check it is there, test that it is set, not what it is.

## 3. Agent names (optional)

Every Claude Code session that works in Dispatch goes by a name. With nothing set, it is the key's name, the one
given in step 1, so starting Claude Code with plain `claude` just works.

To run several agents on one machine at once, give each its own name in `DISPATCH_AGENT`, such as `sam dev 1`,
when starting the session. Names must differ among the agents running at once:

```sh
DISPATCH_AGENT="sam dev 1" claude                   # bash or zsh
$env:DISPATCH_AGENT = "sam dev 1"; claude           # PowerShell
set "DISPATCH_AGENT=sam dev 1" && claude            # cmd
```

Add `--resume <id>` to resume a session. The PowerShell and cmd forms set the name for that window, so the next
`claude` started from it gets the same name.

## 4. Connect Claude Code

Add the server once, at user scope (`~/.claude.json`), never in a repo's `.mcp.json`:

```json
{ "mcpServers": { "dsp": { "type": "http", "url": "https://<the Dispatch site>/wp-json/mcp/dispatch",
  "headers": { "Authorization": "Basic ${DISPATCH_KEY}", "X-Dispatch-Agent": "${DISPATCH_AGENT:-}" } } } }
```

The server is named `dsp`, because the Claude app reserves "dispatch" and won't load a server by that name; the token
hook watches for tools named `mcp__dsp__...` (and `mcp__dispatch__...`, from computers set up before the rename, which
the hook moves over at session start or tells to repair). `/mcp` in Claude Code should list `dsp`.
`${DISPATCH_AGENT:-}` is empty when `DISPATCH_AGENT` isn't set, so the key's name is used and Claude Code doesn't
warn. (With the older `${DISPATCH_AGENT}`, it warns that the variable is missing; that's harmless.)

## 5. The skill and the token hook

From a clone of this repo (it needs git access, and Python 3 for the hook):

```sh
clients/claude-code/bin/install-skill here    # the Dispatch skill, linked so a pull updates it
clients/claude-code/bin/install-hook here     # measures each story's tokens at every check-in
```

The hook adds one entry to `~/.claude/settings.json` and keeps a dated copy of the old file beside it.
`clients/claude-code/bin/install-hook remove here` takes it out. It never interrupts a session: anything that goes wrong is written to
`~/.config/dispatch/token-hook.log`.

## 6. Check it

Start a new terminal, so `DISPATCH_KEY` is loaded, then start Claude Code (`claude`, or with `DISPATCH_AGENT` set).
The first call is `whoami`: it shows the name the session goes by and that it can write. Then `get_guide`, and
`get_briefing` for the project. After the first check-out and check-in, the story's page
shows its tokens. If it says "not measured", the log says why.
