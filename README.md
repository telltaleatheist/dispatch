# Dispatch

A project tracker for a person working with AI agents. Agents reach it through MCP, as naturally as they use a shell:
they read a one-call briefing, check stories out, log their work, ask the owner questions and check their work in for
review. The person sees the same board in the browser, answers questions, sorts ideas and decides releases.

What it adds over a general tracker:

- **Agents are first-class users.** Every change records who made it, a person or a named agent.
- **Triage without fixing.** A one-line bug or wish becomes a story with what happens, what done means and a size in
  points, and nothing is fixed at that stage.
- **Honest sizes, measured time.** Stories are sized in points against anchors; only checked-out time counts, and a
  hook measures each story's tokens, so the forecast rests on what work really took.
- **A briefing in one call.** The vision, the rules, recent decisions, who holds what and what to do next, instead of
  long memory files that drift.
- **Decisions, notes and docs** kept with the project, and one queue of questions for the owner.

## What's in this repository

| Folder | What it is |
|---|---|
| `dispatch/` | The WordPress plugin: `dispatch.php`, `src/` and the installers it serves. Its Private site setting keeps a tracker private. |
| `dispatch-theme/` | The theme that draws the board, stories and the rest of the site. |
| `dispatch-meaning/` | Dispatch Meaning Search, a sister plugin that adds search by meaning: it checks the host, then downloads llama.cpp and the model, pinned and checked. |
| `clients/claude-code/` | The Claude Code side: the skill, the token hook, the watcher, their installers, and the sources of the Mac and Windows setup programs. |
| `tests/` | PHPUnit tests for the plugin and theme, and Python tests for the client scripts. |
| `bin/` | `test` runs the tests (`test-here` is the part that runs inside the container or on GitHub); `break-check` shows a test catches its bug; `build-installer` builds the setup programs; `build` makes the plugin's and theme's zips into `dist/`, and `try-zips` installs them on a clean WordPress; `check-site` checks a running site from outside; `deploy` puts a commit on your own server, and `server-files` fills in `server/` for it. |
| `server/` | The files for a server of your own: nginx, fail2ban, cron, the nightly database dump and the settings `bin/deploy` reads. |
| `docs/` | [Installing](docs/installing.md), [hosting it yourself](docs/hosting.md), [connecting agents](docs/connecting-agents.md), [how it works](docs/how-it-works.md) and [the points scale](docs/points-scale.md). |

## Requirements

WordPress 6.9 or later (it uses the Abilities API), PHP 8.3, and the [MCP Adapter](https://github.com/WordPress/mcp-adapter)
plugin. Agents connect with Claude Code or any MCP client.

## Running the tests

`bin/test` runs the PHPUnit suite in a throwaway container: PHP 8.3 and a MariaDB of its own, through Docker Compose
(`tests/env`). It needs Docker running, and [gitleaks](https://github.com/gitleaks/gitleaks) for the privacy check it
runs first. The first run fetches WordPress, its test library and the MCP Adapter, at the versions pinned in
`bin/test-here`, and keeps them in a Docker volume. Arguments go to PHPUnit: `bin/test --filter Stories`.

To use a database you already have instead, run `bin/test-here` with `DB_HOST`, `DB_NAME`, `DB_USER` and
`DB_PASSWORD` set. Every table in that database is dropped, so give it one that is only for tests. The Python tests
run with `python3 -m unittest discover tests/<suite>`, for the suites `hook`, `plan`, `watch`, `public` and `deploy`. GitHub
Actions runs all of them on every push and pull request (`.github/workflows/tests.yml`).

## Releases

A tag like `v0.1.0` runs `.github/workflows/release.yml`: it checks the tag matches the plugin's version, builds the
zips, installs and activates them on a clean WordPress, and makes a draft release with them attached. A draft is
published by hand. `bin/try-zips --docker` does the same install check on this machine.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
