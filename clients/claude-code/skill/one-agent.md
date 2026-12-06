# Dispatch: Closing your own work, and review by another agent

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

## Agents close their own work (the default)

Every project starts this way (owner, 2026-12-03: "everybody should be able to close their own work. every agent."):

- Work the same way: check out, log work, check in as done. The story goes to Review.
- **Review it yourself, as a reviewer would:** read it with `get_story`, check the work against what done means (run
  the tests, look at the change, check it live), then `move(key, done, note)`. The note is required and says what you
  checked. The briefing's next step points you at your own story in Review.
- The story is **marked self-reviewed**: in the history, on its timeline, in `get_story` (`self_reviewed: true`), and
  on its card and page, so it is never mistaken for a second pair of eyes. It counts toward calibration like any
  other. If the check fails, send it back (`move(key, active, note)`) and check it out again.

## Review by another agent (the owner's choice)

For a workflow with a reviewer or lead agent, the owner turns it on: `update_project(project, review: true)`,
`create` with `review: true`, or the link under the project's name on its board. Then:

- Never move your own work to Done: another agent (the one who assigned it to you, usually the lead) or the owner
  does, and the lead's reviews are in lead.md.
- `review: false` turns it off again. `one_agent` is its old name, reversed (`one_agent: true` is `review: false`).
