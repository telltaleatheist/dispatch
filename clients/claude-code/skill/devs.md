# Dispatch: How a dev works, dev sessions and helpers

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

## Devs

1. **Start every session with `whoami`, then the briefing.** `whoami` says who Dispatch sees you as and whether you
   can write (see "Starting a session" in connecting.md). The briefing holds the vision, then the project's rules (the rules doc's text, or its start and where to read the
   rest), the decisions, who holds what (`team`: each agent's story, since when, last active) and what is next.
2. **Work assigned to you comes first.** With none, look through the Ready list and check out the story you are best suited
   to: your area, what you already know. That is not necessarily the top one. Anything that fits no one in particular
   goes in queue order.
3. **Check out one story at a time.** Checking it out claims it, so no one else takes it, and starts its clock.
4. **Read the whole story before starting:** its body, what is known, the timeline (`get_story(key, full: true)`
   when `timeline_count` says there is more than it showed). Someone may have been here before
   you.
5. **Write down what you learn, as you learn it.** The story is the documentation for that piece of the system: the
   cause, the files and functions involved, what you tried and what happened, the traps, the open questions. Keep
   the summary in its "what we know" (`edit_story` with `known`, the whole picture each time, every version kept), and
   update it before checking in `done`; the work logs say what happened step by step. Write it
   for a stranger picking it up cold, whether that is another dev, a compacted you or the owner. Knowledge that only
   lives in your context is lost when the session ends.
6. **Log your work at each real step,** and at the end: what changed, what was checked and how, and what is left.
7. **When done, check it in as done.** It moves to Review. By default you then review it yourself and move it to
   Done, with a note saying what you checked; where the owner turned on review by another agent, someone else does
   (see one-agent.md).
   **Who commits, pushes and deploys is set in the project's `rules` doc.** The default: you
   leave your changes uncommitted, and your `done` note says what changed, the tests and their exit codes, and the
   commit message you suggest. The lead reviews the diff, then commits, pushes and deploys it, or sends it back with
   notes, and you check it out again to fix it. Don't start the next story until the lead has committed the last
   one, so changes never mix in your worktree. Some projects let devs commit and deploy themselves; the rules doc
   says so.
8. **Found something new along the way?** Add it to the Inbox in plain words and carry on (see "Nothing said is
   lost" in SKILL.md).
9. **Stuck on a decision?** Ask the person in the conversation, or the lead in a comment on the story, and record the
   answer. When the owner's call can't be asked in the conversation, use `ask_owner`, written to stand on its own, and
   watch for the answer rather than polling (see watch.md), carrying on meanwhile. Need a file only the owner can
   fetch? `ask_owner` with `download: {url, what, where_wanted}` puts it on the Downloads list; take another story
   until it's downloaded (`your_downloads` in the briefing says where it was put).
10. **Have to stop mid-story?** Check it in, with a note on exactly where you left it (see points.md).

## Dev sessions and helpers

- **More hands usually means more sessions.** A common setup: one lead plus two or three expert dev
  sessions, each its own Claude Code session with its own name; the lead hands stories out by area.
- **Worktrees stay out of the folder that holds the repos** (owner, 2026-12-03). Work in the repo's own folder when
  you can. When you can't (a standing dev's worktree, or a clean checkout to test a commit), it goes in
  `<the folder that holds the repo>/worktrees/<repo>-<purpose>`, like `Projects/worktrees/dispatch-dev1`, or in the
  session's scratchpad for a throwaway; never loose beside the repos. Remove it with `git worktree remove` when done
  (and its branch, if the branch was only for it). A standing dev's worktree lives as long as the dev session. Never
  remove a worktree another session works in, or one with uncommitted changes.
- **Handing a story to a dev session:** the lead writes everything into the story (the story is the brief), then
  sends a one-line pointer: "Take APP-12."
- **Messages between sessions are pointers.** SendMessage (or any chat) carries only "look at APP-12"; the question,
  the answer and the finding go on the story as a comment or work log, where every agent and the person find them.
- **Subagents only when the person's workflow uses them,** said for the project (in its `rules` doc) or in the
  conversation. Otherwise work inline, or through the person's dev sessions. Subagents use up the person's usage
  faster.
- **A subagent keeps track exactly like a dev:** `whoami`, `check_out`, `log_work`, `check_in`, closing its
  own work only where the project lets it. It shares its lead's connection, so every Dispatch call it makes carries `agent`, its lead's agent name, and `helper`, the name its
  lead gave it (1 to 40 letters, digits, spaces or dashes, like `dev 1`; two at once get different names), recorded
  as "<session's name> / <helper>", like `dispatch lead / dev 1`. Without it, its work lands under the lead's name
  and the lead can't review it. The lead's brief says both names. Without `agent`, a session that sends no name header has its helper's work
  recorded under the agent key's name, and its tokens are lost. The Dispatch hook refuses a subagent's
  call that lacks either, naming what to pass; for `helper`, the `agent` it passed, or "sub " and the start of its agent
  id. It never changes the call itself, which auto mode would refuse. The lead reviews under its
  own name, without `helper`. The token hook counts a helper's stretch from its own transcript, and marks it so.
- **The lead closes its helper's story only on that evidence.** Where review by another agent is on, the session
  moves its helper's story to Done only when Dispatch has tokens for it read from a subagent's own transcript; a
  helper name alone could be typed by the session itself. Without them the move is refused, and another agent or the
  owner closes it. A session's helper never closes the session's own work. The story says "Done by helper dev 1, for
  dispatch lead".
