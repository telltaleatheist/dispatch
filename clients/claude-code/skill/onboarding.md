# Dispatch: Bringing an existing project in

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

## Bringing an existing project in

A project with history (memory files, plan docs, git history, an issue list) comes in once, in this order. New work
waits until it is done, so the first triage has something to compare with.

1. **The project:** `update_project(project: key, create: true, name, description)`; ask the person whether it is private or shared.
2. **The vision doc** (`update_doc`, slug `vision`): what it is for and its principles. Point at the repo's own
   design docs rather than copying them.
3. **The rules doc** (slug `rules`): the process rules (reviews, tests, deploys, who may do what). The repo's
   CLAUDE.md keeps the rules about the code.
4. **Standing permissions and gates** as decisions (`record_decision`), one each, with who gave them and when.
5. **The anchors doc** (slug `anchors`): 4 to 6 finished pieces of past work from the git history or closed items,
   sized after the fact, one per point size (1, 2, 3, 5, 8, 13), each with what it was and why it is that size.
6. **The open items** from memory files, plan docs and issues go into the Inbox with `add_story`, each saying where
   it came from. The lead then triages them against the anchors.
7. **Memory files** are trimmed to how work is done on the project and brought in with the hook's `import-memory`,
   which keeps each as the project's, shared by every agent on it; one about the person or their machines goes in
   their own `~/.claude/CLAUDE.md` instead.
8. **The repo's CLAUDE.md** points at Dispatch: the project key, and that process rules, open work and decisions
   live there.

A brand-new project has no history: until its first few stories are done, compare with the guide's scale (`get_guide`,
"Points"), then put those stories in the anchors doc.

Until the vision, rules and anchors docs exist and a decision is recorded, the briefing's `still_to_set_up` lists
what is missing, each with the step here that covers it.
