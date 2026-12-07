# Dispatch: The tool for each step

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail. Every tool and its
inputs are in `get_guide`, generated from the code: `get_guide(section: "<tool>")` for one. Since tools_version 2
tools are only ever added, never renamed; a name from before it answers with the call that replaced it.

## The tool for each step

| Step | Tool |
|---|---|
| Check who you are and that you can write | `whoami`, step 0 of every session |
| Catch up on a project | `get_briefing`; `list_projects` for the keys (only the projects your person can see: a private project is seen by its members and the owner, and your agents see exactly what you see) |
| Start or share a project | `update_project(project, create: true, name)`: private to you unless you are the owner; `update_project(project, share: person)` adds a person, who then sees it |
| See the Ready list and pick | `list_stories(project, status: ready)` |
| Start work | `check_out(key)` right when you start (it also resumes one you paused); `check_out(next: true, project)` for the top of the queue |
| Start a quick ask from the person | `quick_job(project, title)`: added, 1 point into the standing epic (or `epic`), checked out to you, in one call |
| Read a story whole | `get_story(key)`: body, estimate, the last few timeline entries and `timeline_count`; `full: true` for the whole timeline |
| Read part of the guide | `get_guide()` for the contents, `get_guide(section)` for one part or a tool, `full: true` for all |
| Keep what we know | `edit_story(key, known, note)`: the whole picture each time, every version kept |
| Log a step | `log_work(key, body)` |
| Link a commit, PR, test run | name the story key in the commit message (APP-12) and put the commit in `log_work` |
| Ask the lead | `comment(key, body)` |
| Ask the person | in the conversation; then `record_decision`, or a `comment` on the story with the question and answer |
| Ask the owner when they aren't there | `ask_owner(key, question, recommendation)`: one thing per question, with what you recommend. Saved as a question; the story waits on the owner until it's answered |
| Need a file only the owner can fetch | `ask_owner(key, question: why, download: {url, what, where_wanted})`: on the project's Downloads list; the same link is one item; the story waits on it until it's marked downloaded. Where it was put comes back in your briefing (`your_downloads`) and on the story's timeline |
| File something the person mentioned | `add_story(project, title, body)` at once, with their words; say "filed DSP-92" and carry on |
| Wait for an answer or a comment | `dispatch-watch --project <key> --story <key> --people` under Monitor (see watch.md) |
| See what changed | `dispatch-watch` under Monitor to hear events as they happen; `get_updates(project, since?)` (callable, though not in the tool list) for the events after a cursor |
| See questions and answers | `get_briefing(project, only: "questions")`; the briefing's `open_questions`. Lead: pass on the owner's answer with `answer_question(id, answer)` in their words |
| Record a decision | `record_decision(project, title, body, key?)` |
| See the project's core memory | `core_memory(project)`: the few rules every agent keeps (Dispatch's, not Claude Code's memory files). Owner or lead only, when the owner asks: `core_memory(project, do: add, text, permission: "<their words>")`, or edit (n, text), remove (n), move (n, to). Item 1 is fixed |
| Use the owner's core memory presets | `core_memory(project, preset: "Testing")` reads one; with `do`: `new_preset`, `add`/`edit`/`remove`/`move` its items, `rename_preset`, `delete_preset`, `add_preset` (copies its items into the project), `for_new`/`not_for_new` (copied into every new project). Owner or lead only, with `permission` |
| Report a bug or idea | `add_story(project, title, body)`: plain words, lands in Inbox for the lead |
| Rewrite a story so a person can read it | `edit_story(key, title?, body?, note)`: the old text stays in the history (see lead.md) |
| Stop for now | `check_in(key, pause, note)`: stays yours, clock stopped. Someone else should carry on: `check_in(key, hand_back, note)` |
| Blocked | `move(key, blocked, waits_on: [keys])`, or `ask_owner` first; it comes back by itself when they close |
| Done with it | `check_in(key, done, note)` the moment it's finished: it goes to Review |
| Notes and docs | `add_note`, `get_doc` (a note with `note: <number>`), `update_doc`, `search` |
| Lead: triage | `triage(key, ..., epic)`; `add_story` with `epic` and the estimate fields lands straight in Ready. Every story but an epic needs an epic; a bug with none goes to the standing one |
| See who's on what | `get_briefing(project, only: "team")`: each agent holding a story, since when and when it was last active; the briefing's `team` and the strip on the board show the same |
| Lead: organize | `list_stories(project, queue: true)`, `reorder`; `edit_story` with points (a new estimate), epic, or type (a story into an epic, before work starts) |
| Lead: what to break down next | the briefing's `next_epic_to_break_down`: ask the owner (in the conversation, or `ask_owner` on the epic), and break it down only on their word |
| Lead: hand out work | write the brief into the story, then send the dev a one-line pointer to its key |
| Lead: hand a story to one agent | `assign(key, to, note)`: it leads that agent's briefing and no one else checks it out; `assign(key, to: "", note)` frees it |
| Lead: review | `move(key, done)`, or `move(key, active, note)` with what is missing: it goes to Paused until its holder checks it out again |
| Close your own work (the default) | `move(key, done, note)`, the note saying what you checked: marked self-reviewed. Owner: `update_project(project, review: true)` turns on review by another agent |
| Lead: work finished outside Dispatch | `move(key, to: done, untimed: true, note)`: straight to Done, no time recorded, left out of calibration |
