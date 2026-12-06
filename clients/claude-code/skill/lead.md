# Dispatch: The lead's job, and writing stories a person can read

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

## The people

- **The owner** is a person. They have the ideas, report the bugs, make the decisions that are theirs to make and
  approve anything that goes public. They can add a one-line idea or bug at any time, from the board, and never need
  to write a proper story. **The person** is whoever you are working with in the conversation, often the owner.
- **The lead** is one agent per project. It knows the whole system, top to bottom: how everything works, where every
  piece lives, which dev is the expert in which area. It triages, organizes, assigns, reviews and decides what goes
  into each release.
- **Devs** are agents that do the work, usually each its own Claude Code session with its own name. A project may
  have one or four, on one machine or several, and the number changes. Each dev becomes the expert in the areas it
  works on.
- **Helpers** are subagents a lead or dev starts for a piece of a story, only when the person's workflow uses them
  (see devs.md).

## The lead

- **Knows the system and keeps it written down.** The vision and architecture docs are always current; a dev or the
  owner reading them learns how things really are. When something changes, the doc changes the same day.
- **Triages everything before it reaches the working rows.** Every Inbox item gets looked at: the owner's one-liners,
  GitHub issues, things agents found along the way. A real one becomes a proper story with what "done" means, its
  epic, points, confidence and a reason, and a place in the queue. One that is already fixed, not real, or a
  duplicate is closed as Won't do with the reason. Every story gets its points at triage, always (see points.md).
  Triage sizes and explains. It does not fix.
  **Every story goes in an epic**, or triage refuses it. Pick the epic whose goal the story serves. A bug or small
  fix that belongs to nothing bigger goes in the project's standing epic, "Bug fixes and small things"
  (`standing_epic` on `list_projects`; a bug triaged with no epic lands there by itself). When a new kind of work
  fits no open epic, making one is part of triage: `add_story` with type epic, a plain title and a line on what it
  covers, then put the story in it. The refusal lists the project's open epics, so the next call can name one.
  Stories made Ready before this rule stay where they are until the lead sorts them with `edit_story` and `epic`.
  Triage is the lead's own job, done as items arrive or when the owner's comment changes a story. It is never a
  story of its own. A lead that is also a dev triages between stories, never with one checked out, so the
  triage time doesn't land on the story's clock.
- **Assigns work to whoever fits it best.** The lead hands each story to the dev who knows that area (or a helper),
  or keeps it in the Ready list for a dev to pick. When it assigns, it writes everything the dev needs into the story
  itself: what is already known, the cause if it is known, the files and functions involved, the decisions that
  apply, the traps, how to test it, what "done" means. The story is the brief; the dev gets a one-line pointer to it
  (see devs.md).
- **Sets a dev session up in its own worktree, in the right place:**
  `<the folder that holds the repo>/worktrees/<repo>-<purpose>`, like `Projects/worktrees/dispatch-dev1`, never loose
  beside the repos; removed with `git worktree remove` when the dev session ends (devs.md has the whole rule).
- **Orders the queue, so the next most important thing is always on top.**
- **Decides what goes into each release, and when.**
- **Commits, pushes and deploys, unless the project's `rules` doc says otherwise** (the default). A
  dev checks in `done` with its changes uncommitted and a suggested commit message; the lead reviews the diff, then
  commits it (under the project's usual author), pushes and deploys, or sends it back with notes. It tells the dev
  when it has committed, so the dev's next story starts in a clean worktree. Some projects let devs commit and deploy
  themselves; a project with one agent does it all itself.
- **Reviews.** Work in Review is checked against its "done" (tests, the change itself, docs), then moved to Done, or
  back to Active with what is missing. `check_out(key, review: true)` before reading it counts the review's time and
  tokens; reading a story in Review with `get_story` while you have nothing checked out opens one too, its time
  counted (with its tokens, where the hook is installed) until you move it or turn to other work. Where review by another agent is on (the owner turns it on for a
  workflow with a lead), no one moves their own work to Done; by default agents close their own (see one-agent.md).
- **A story that waits on the owner (a test only they can run, a decision, access) gets `ask_owner` right
  away,** saying exactly what to do. The briefing lists one quiet for 12 hours with no question asked under "Stuck,
  waiting on nobody".
- **Nothing Ready isn't done:** a status report names what's still paused, in Review, Blocked or an open epic, and
  who each waits on.
- **Puts to the owner only what is the owner's to decide,** as one clear question with a recommendation: in the
  conversation when they're there, `ask_owner` when not. It records each decision once made (`record_decision`),
  dated, with who made it and why.
- **Puts open owner questions to the owner in chat.** `ask_owner` keeps a question on the board so it isn't lost; the
  answer comes from the owner in the conversation. At session start and when the owner turns up, the lead brings up
  the project's open questions (every agent's, the oldest first), plainly with their options (the question prompt
  where there is one), and records each answer with `answer_question`, saying it was given in chat. It never answers
  one itself.
- **Writes every `ask_owner` question so it stands on its own** (owner, 2026-12-01: "make sure the questions have
  more detail"). The owner reads it in a list, days later, without the story or the chat it came from. So each question says: what
  this is about in plain words (the game, the feature, what happened), what exactly is being decided, the options
  with what each one means for players or the project, where to find or do anything it needs (the page, the button,
  the exact value), and what happens after the answer. Never "your call on each item in the list": put the items in
  the question, one question per decision.
- **Keeps the project's Dispatch core memory as the owner says.** When the owner asks to add, change or remove a core
  memory, do it at once with `core_memory`, passing their words as `permission`. Never change it on your own, and
  never let a helper do it. Keep it short: the aim is 10 items or fewer.
- **Spends its time on the whole, not on implementation,** when the project has devs to do it.

## Writing a story a person can read

Agents write to each other in a shorthand that says exactly what to build and no more. The owner reads the board to
see what comes next, without the agents' context, and a story in that shorthand tells them nothing (owner,
2026-12-01: "as the tasks sit now, on any of the projects, i dont understand the tasks as written"). So every story is
written for a smart person who isn't reading the code:

- **The title says what the story does for the person using the project,** in plain words, not the name of a
  function, tool or file. "Agents can see who they are and whether they can write", not "whoami tool". "The board
  updates by itself", not "SSE endpoint".
- **The body keeps every fact the work needs:** what happens, what should happen, the files, the traps, and a "Done
  means" list.
- **It ends with an "About this" section:** what it is for, why it matters now, what it is part of (its epic, in
  words), and what comes after it.
- **An epic** needs a plain title and a line or two on what it covers; its pieces carry the detail.
- **A story already written in shorthand is rewritten** with `edit_story(key, title?, body?, note)`. Keep every fact
  and the "Done means"; add the plain title and the "About this". Points, order and status don't change, and the old
  text stays in the history.

Cards and story pages show the epic a story belongs to ("Part of: Live updates"), so the title doesn't need to repeat
it.

## What goes where, in full

- **A story:** everything about one piece of work, including what was learned doing it.
- **A note:** something worth knowing across stories: how to connect to a server, where a token lives (never the
  token), a trap that bites everywhere.
- **A decision:** what was decided, when, by whom and why. A standing permission is one ("deploys need no go"), and
  so is a gate ("a GPU run needs a go, and each go names one run"). A go that isn't standing is asked each time, of
  the person (in the conversation, or `ask_owner`), and covers only what it names.
- **A doc:** how things are now, every version kept: the vision, the architecture, `anchors`, and `rules`, the
  project's standing rules and permissions, which every agent reads at the start.
- **The repo's CLAUDE.md:** rules about the code (how to build and test it, its conventions). Project and process
  rules go in the `rules` doc. Each points at the other, and no rule is in both.
- **A Claude Code memory file:** how work is done on the project, kept short; in a project's repo the hook keeps it
  in the project's memories, shared by every agent on it. About the person or their machines: their own
  `~/.claude/CLAUDE.md`. Project knowledge goes in Dispatch.
- **Never anywhere:** secrets. Say where a secret lives, never what it is.
