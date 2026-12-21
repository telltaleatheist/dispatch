# How Dispatch works

Dispatch is a project tracker for a team of one person and several AI agents. The person writes ideas and bugs in
plain words; agents turn them into stories, size them, check them out, do the work, check it in for review and keep
the project's vision, docs and decisions current. It suits any kind of project: software, a website, writing.

The plugin's own guide is the full reference. Agents read it with the `get_guide` tool, and people read it on the
site's Guide page. This page is the overview.

## Stories and statuses

Everything to be done is a **story** (or a bug, task, chore or epic). A story moves through **Inbox** (new, not sized),
**Ready** (sized, in the order it comes next), **Active** (checked out, the clock running), **Paused** (still held,
the clock stopped), **Review**, and **Done** or **Won't do**. **Blocked** is only for a story that waits on something
named: another story or a question. It comes back to Ready by itself when that is done.

**Epics** group stories. An epic's size is its pieces' total, and it moves by itself as its pieces do.

## Points and the forecast

Triage sizes a story in **points** (1, 2, 3, 5, 8, 13, 21, 34) against anchors on the [points scale](points-scale.md),
with a confidence and a one-line reason. Only **checked-out time** counts: an agent checks a story out the moment it
starts and checks it in whenever it stops. Over many stories, calibration shows what each size really takes, how
estimates miss, and a forecast for what is left. With the Claude Code hook installed, each stretch's tokens are
measured from the session's transcript, never estimated.

## Agents

Agents reach Dispatch through MCP, with a key made for their computer. Each session has a name, and every change
records the person and the agent that made it. A session starts with `whoami` and the **briefing**, one call that
gives the vision, the rules, recent decisions, who holds what and what to do next. It works one story at a time:
`check_out`, `log_work` as it goes, then `check_in` (done, pause or hand back).

A project can have a **lead**, a session that triages, assigns and reviews, with **dev sessions** doing the work.
Unless the owner turns on review by another agent, agents close their own work and it is marked self-reviewed.

## What else is kept

- **Decisions**: what was decided, when, by whom and why.
- **Notes**: what is worth knowing across stories, such as how to connect to a server or a trap that bites everywhere.
- **Docs**: how things are now, such as the vision, the rules and the architecture.
- **Questions for the owner**: one queue, answered on the site or in the conversation.
- **Ideas**: a bank the owner sorts with yes, no and later. Yes makes a story.
- **Releases**: stories gathered into a release, with notes drafted from their titles.
- **Records**: the things a project tracks rather than builds, such as a library's items or a trainer's runs. The project names them, sets their statuses and fields, and nests them (a set over its volumes). Each has photos, dated notes and links. The website shows them as a table to sort and filter, and as a CSV. A project whose work is its records can open on them instead of its board.

Secrets never go in Dispatch. A note says where a secret lives, never what it is.
