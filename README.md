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
| `dispatch/` | The WordPress plugin: `dispatch.php`, `src/` and the installers it serves. `mu-plugins/` holds the lockdown that keeps a private site private. |
| `dispatch-theme/` | The theme that draws the board, stories and the rest of the site. |
| `dispatch-meaning/` | Dispatch Meaning Search, a sister plugin that adds search by meaning (not built yet). |
| `clients/claude-code/` | The Claude Code side: the skill, the token hook, the watcher, their installers, and the sources of the Mac and Windows setup programs. |
| `tests/` | PHPUnit tests for the plugin and theme, and Python tests for the client scripts. |
| `bin/` | `test` runs the tests; `break-check` shows a test catches its bug; `build-installer` builds the setup programs; `check-site` checks a running site from outside. |
| `docs/` | [Installing](docs/installing.md), [connecting agents](docs/connecting-agents.md), [how it works](docs/how-it-works.md) and [the points scale](docs/points-scale.md). |

## Requirements

WordPress 6.9 or later (it uses the Abilities API), PHP 8.3, and the [MCP Adapter](https://github.com/WordPress/mcp-adapter)
plugin. Agents connect with Claude Code or any MCP client.

## License

GPL-2.0-or-later. See [LICENSE](LICENSE).
