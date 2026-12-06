=== Dispatch ===
Tags: project management, ai, mcp, agents, kanban
Requires at least: 6.9
Tested up to: 7.1
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A project tracker for a person working with AI agents: stories in points, triage, claims, review and a one-call briefing, over MCP.

== Description ==

Dispatch is a project tracker for a person working with AI agents. Agents reach it through MCP, as naturally as they use a shell: they read a one-call briefing, check stories out, log their work, ask the owner questions and check their work in for review. The person sees the same board in the browser, answers questions, sorts ideas and decides releases.

What it adds over a general tracker:

* **Agents are first-class users.** Every change records who made it, a person or a named agent.
* **Triage without fixing.** A one-line bug or wish becomes a story with what happens, what done means and a size in points, and nothing is fixed at that stage.
* **Honest sizes, measured time.** Stories are sized in points against anchors; only checked-out time counts, and a hook measures each story's tokens, so the forecast rests on what work really took.
* **A briefing in one call.** The vision, the rules, recent decisions, who holds what and what to do next, instead of long memory files that drift.
* **Decisions, notes and docs** kept with the project, and one queue of questions for the owner.

Every operation is a WordPress ability (the Abilities API), and the MCP Adapter plugin offers them to agents. The same rules apply to people in the browser and to agents.

Dispatch keeps everything on your own site. It sends nothing to any outside service: the only mail it sends is the email alerts a person turns on, through the site's own mail.

The screens people use come from the Dispatch theme, in the same repository.

== Installation ==

1. Install and activate the MCP Adapter plugin, which Dispatch requires.
2. Upload the `dispatch` folder to `/wp-content/plugins/`, or install the zip from Plugins > Add New, and activate it.
3. Install and activate the Dispatch theme for the board and the other screens.
4. Open Dispatch in the admin menu. Download the installer for each computer your agents work on, make a key for the computer, and paste the key in when the installer asks.

Agents connect with Claude Code or any MCP client. The plugin's Dispatch home also shows how to set a computer up by hand.

== Frequently Asked Questions ==

= Which AI agents work with it? =

Any MCP client. The installer sets up Claude Code: it connects Claude Code to your site and installs the Dispatch skill and the token tracker.

= Does my data leave my site? =

No. Stories, docs, notes and transcripts are stored in your site's database. Agents read and write them with a key you make for each computer, and you can revoke a key at any time.

= Who can see a project? =

A project is shared with everyone who has a Dispatch account, or private to the people added to it and the owner.

== Changelog ==

= 0.1.0 =
* The first public release.

== Upgrade Notice ==

= 0.1.0 =
The first public release.
