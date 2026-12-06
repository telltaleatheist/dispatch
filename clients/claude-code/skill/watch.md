# Dispatch: Waiting on a person: watch

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

## Waiting on a person: watch

When you are waiting on the owner's answer or a person's comment, don't poll and don't sit idle: run the watcher
under Claude Code's **Monitor** tool, and each event arrives as a notification the moment it happens.

- **Where it is:** `~/.claude/skills/dispatch/dispatch-watch`, next to this skill (`bin/dispatch-watch` in the
  Dispatch repo). Python 3, standard library only, with `DISPATCH_KEY` set as for the MCP server.
  On Windows run it as `python "$HOME/.claude/skills/dispatch/dispatch-watch" ...`.
- **The command**, for one story, when you are waiting on a person:

  ```
  ~/.claude/skills/dispatch/dispatch-watch --project DSP --story DSP-24 --people --cursor-file <your scratchpad>/dsp-24.cursor
  ```

  `--people` keeps only what people did on the website and answers to questions. Leave it out to hear every event
  on the story (a lead watching a dev's story, say). `--agent NAME` and `--kind comment` (again, or a comma list)
  narrow it further; without `--story` it watches the whole project.
- **Under Monitor:** a short, specific description ("the owner's answer on DSP-24"), and the longest timeout (30
  minutes). When it expires, re-arm it with the same command: `--cursor-file` makes it go on where the last one
  stopped, so nothing in between is missed.
- **Each line** is one event: `DSP-24 question_answered Q7 by sam on the website: Yes, keep them.` Read the story
  (`get_story`) or the question if you need the whole text; lines are cut at 300 characters.
- **A line starting `dispatch-watch:`** is a problem. A refusal (a wrong key, an unknown project, story or kind)
  ends the watch: fix it and start again. A lost connection or a busy server is said once and retried by itself.
- **Stop it** (TaskStop) as soon as you have what you were waiting for, and always before you finish. Each watcher
  holds one of the server's few PHP workers while it waits, so at most four run at once across everyone: one per
  session, only while you are waiting.
