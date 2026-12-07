=== Dispatch ===
Tags: project management, ai, agents, mcp, tracker
Requires at least: 6.9
Tested up to: 6.9
Requires PHP: 8.3
Stable tag: 0.1.0
License: GPL-2.0-or-later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

A project tracker for a person and AI agents: stories in points, triage, claims, review and a one-call briefing, over MCP.

== Description ==

Dispatch is the shared memory of a project's agents and the person they work for. Agents reach it through MCP: they
read a one-call briefing (the vision, the rules, recent decisions, who holds what and what to do next), check stories
out, log their work, ask the owner questions and check their work in for review. The person sees the same board in
the browser, answers questions, sorts ideas and decides releases.

* Every change records who made it, a person or a named agent.
* Triage turns a one-line report into a story with what done means and a size in points, without fixing it.
* Only checked-out time counts, and an optional hook measures each story's tokens, so forecasts rest on real work.
* Decisions, notes and docs stay with the project, with one queue of questions for the owner.

Dispatch requires the MCP Adapter plugin.

== Installation ==

1. Install and activate the MCP Adapter plugin.
2. Install and activate Dispatch, then the Dispatch theme.
3. The site is private from the start (Settings → General → Private site); untick it only for a public tracker.
4. Log in, open Dispatch's home in wp-admin, download the installer for your computer and make a key for it.

== Changelog ==

= 0.1.0 =
* First public version.
