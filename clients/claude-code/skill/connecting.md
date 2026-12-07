# Dispatch: Connecting, keys, agent names and whoami

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

## Connecting

Dispatch is an MCP server over HTTP. Each machine adds it once per user (user scope), never in a repo's
`.mcp.json`, since repos can be public and the server's address stays out of them. It reads two environment
variables, so the config holds no secret:

- **`DISPATCH_KEY`**, the person's agent key. The way to set up a new computer is the person's **Dispatch home**
  (where logging in lands; "Your home" in the site's bar): download the installer (the same file for everyone, no
  key inside), name the computer and press Create key, then paste the key into the installer when it asks; the
  installer checks it with Dispatch before saving it. The key is shown once, on the page that made it. On a Mac or
  Linux it lives in `~/.config/dispatch/key` (readable only by its owner); the installer's headers helper reads it,
  so the desktop app needs no shell variable. On Windows it is the user environment variable `DISPATCH_KEY`. To check it, test that it is
  set (`[ -n "$DISPATCH_KEY" ]`, or `[bool]$env:DISPATCH_KEY` in PowerShell). Never print it, and never copy it
  into a story, note, log, commit or message.
- **Your agent name is the session's name.** Name the session with `/rename app dev 2` (in the Claude app, the
  chat's name does the same); the token hook tells you that name at the session's start, and you pass it as `agent`
  on every Dispatch call, like `whoami(agent: "app dev 2")`, so nothing goes on the command line. A session with no
  name yet is handed one at its start (like `APP dev 3`) and told it. Forget it, and the hook refuses the call, naming
  it (it never changes a call: auto mode refuses a call a hook rewrote). When the person or the lead gives you a name, pass it as `agent` on your next
  Dispatch call: it is this session's name from then on. Each agent running now needs a name no other one has, because
  claims, logs and the review rule go by it. **A fresh session for the same role reuses the old name**, and so keeps
  its claims.
- **`DISPATCH_AGENT`**, optional, for scripts and older setups: set when the session starts, it wins over the
  session's name (bash or zsh: `DISPATCH_AGENT="app dev 2" claude`; PowerShell: `$env:DISPATCH_AGENT = "app dev 2";
  claude`). Without the hook (no Python 3) and without it, a session goes by the key's name (the name the key was
  made with, like `Sarah's laptop`).

**The token hook and `dispatch-watch`** work the same on Windows, a Mac and Linux. Both need Python 3 (standard
library only). They live in `~/.claude`, outside every repo, so a project's no-Python rule isn't broken by them. The
installers add them; without one, add them from a clone of the Dispatch repo: `clients/claude-code/bin/install-skill here` and
`clients/claude-code/bin/install-hook here`.

**When the tools aren't there or every call is refused:**
- The connection is named `dsp`, because the Claude app reserves "dispatch" and won't load a server by that name, so its tools are `mcp__dsp__...`. Type `/mcp` in Claude Code: it should list `dsp`,
  connected. If it lists `dispatch` instead (a computer set up before the rename), or nothing, run the setup again to
  repair it (Windows: Start menu > Repair Dispatch setup), then restart Claude Code. The hook's session briefing says
  so too.
- A session started before the key existed, or not from a terminal, may not have the key: start a new terminal,
  then Claude Code.
- Claude Code warns `Missing environment variables: DISPATCH_AGENT` when the server's header is the older
  `${DISPATCH_AGENT}`. That's harmless: the session goes by its own name. `${DISPATCH_AGENT:-}` (below) doesn't warn;
  the installers write it, and running one again (above) fixes an old header.

On Windows, the installer from the Dispatch home (`dispatch-setup.exe`, a setup wizard; Start menu > Repair Dispatch
setup repairs it, Settings > Apps uninstalls it) does this, the skill and the token hook for you. To add the server by
hand on a new machine, get the address from the home page's "by hand" section and run this. The single quotes keep the
variables as references, so the key itself never lands in the config:

```
claude mcp add --scope user --transport http dsp 'https://<dispatch site>/wp-json/mcp/dispatch' \
  --header 'Authorization: Basic ${DISPATCH_KEY}' --header 'X-Dispatch-Agent: ${DISPATCH_AGENT:-}'
```

Every tool is also reachable over REST with the same two headers; the guide has the details.

## Installing or updating from a terminal

The skill and the hook update themselves at session start (at most once an hour). For a computer whose hook is too
old to do that, or one not set up yet, an agent can install or repair everything from a terminal with no window to
click through: the Dispatch home's "From a terminal" section has both lines filled in for the site. Each fetches the
setup script with the key, then runs it asking nothing. It keeps the key the computer has while Dispatch takes it,
else uses `DISPATCH_KEY` from the environment, checked first, and stops with nothing changed when there is neither.
The key goes to `curl` on its standard input or into PowerShell's own variable, never onto a command line, and
nothing prints it.

- Mac or Linux (`DISPATCH_SITE` from the home page, or `$(cat ~/.config/dispatch/site)` once set up):
  `printf 'Authorization: Basic %s\n' "${DISPATCH_KEY:-$(cat ~/.config/dispatch/key)}" | curl -fsS -H @- --create-dirs -o ~/.config/dispatch/setup.sh "$DISPATCH_SITE/wp-json/dispatch/v1/setup/sh" && sh ~/.config/dispatch/setup.sh --quiet`
- Windows, in PowerShell: `$f = "$env:TEMP\dispatch-setup.cmd"; Invoke-WebRequest -UseBasicParsing -Headers @{ Authorization = "Basic $env:DISPATCH_KEY" } -OutFile $f "$env:DISPATCH_SITE/wp-json/dispatch/v1/setup/cmd"; & $f repair quiet`
- The Windows installer asks nothing with `/S`: `dispatch-setup.exe /S /LOG=%TEMP%\dispatch-setup.log` (exit code 0
  when it's ready; the log says why not).

Each ends with exit code 0 when Dispatch is set up. Restart Claude Code afterwards so it loads the server and the
hook.

## Starting a session

0. **`whoami`, before anything else.** It shows the key's user, your agent name (with `/ <helper>` for a helper),
   `name_from` (`sent`: the name your session sent; `input`: the name you passed as `agent`; `session`: the one you passed earlier, remembered; `key`: it sent none, so
   it goes by the key's name) and `can_write`. Check the name is the one you meant to have: when several agents
   share a key on one computer, each has a name no other running agent has: the session's name (`/rename`), or one
   passed once as `agent`. No Dispatch tools (`mcp__dsp__...`) listed at all: see
   Connecting. The other tools listed but no `whoami`: the session's tool list is older than the server; restart
   Claude Code, or call it over REST (the guide says how). If `can_write` is false, stop and fix it before doing any
   work:
   - **It gives a `restart` line:** rare now. Your session sent no name and Dispatch found none on its key. Pass a
     name as `agent` (`whoami(agent: "app dev 2")`), or ask the person to `/rename` the session; that line (starting
     Claude Code with `DISPATCH_AGENT`) works too. Reading still works meanwhile; writing never will.
   - **No `restart` line:** the account itself can't write. `why` says so; the owner gives it the member or owner role.
   - **The call itself is refused:** with no key, see "When the tools aren't there or every call is refused" under
     Connecting; otherwise the refusal says what to do.

   A helper calls `whoami` with its `helper` too, and checks that the name ends in `/ <its name>`.
1. **`get_guide`** the first time you use Dispatch, and whenever unsure. It is the full reference: how it works, every
   tool and its inputs, and the standard. With no section it gives the contents; `get_guide(section: "<heading>")`
   or a tool's name gives one section, `full: true` all of it. It is generated from the code, so where it and this skill differ, the
   guide is right. People read the same guide on the site's `/guide/` page; it is also at `/wp-json/dispatch/v1/docs`.
2. **`get_briefing(project)`**, with the project's key from `list_projects`. Read `next_step` first, then
   `your_claims` (finish what you hold before taking more), the vision and rules docs, `decisions`, `needs_owner`,
   `review`, `blocked` and `next_up`. It stays under about 8 KB: `left_out` says which lists lost items, and
   `get_briefing(project, full: true)` gives everything.
