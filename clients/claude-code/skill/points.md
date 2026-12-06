# Dispatch: Keeping the clock honest; statuses, points and time

Part of the Dispatch skill. SKILL.md, beside this file, has the rules; this is the detail.

**The goal behind the numbers.** Every story gets an honest size in points when it is triaged, and the real
wall-clock time it took is recorded when it is completed. Over many stories, that shows how long each size really
takes. Then a whole project, broken into stories of 34 points or fewer, gets a realistic forecast. That only works if
both halves are accurate: sizes compared with the scale's anchors, never shaded toward what someone hopes, and the
time measured cleanly (see "Keep the clock honest" below).

## Keep the clock honest: check out, check in

A story's measured time is the data every future forecast rests on. Agents never track time themselves. They check a
story out while they work on it and check it in when they stop, and Dispatch counts only the time it was checked out.

- **Check the story out right when you start work on it.** Do no work on it before that: reading its code, planning
  and research are work. A story done first and checked out afterward records minutes for hours, and that number
  misleads every forecast built on it.
- **Check it in whenever you stop,** with a note on where things stand:
  - **done:** the work is finished. Check in the moment it is, not at the end of the session. It goes to Review.
  - **pause:** you'll come back to it. It stays yours, and the clock stops: waiting on the owner or another story, a
    break, the end of a session. Check it out again to carry on.
  - **hand back:** someone else should carry on, for example at night when the project drops to one dev. It goes
    back to Ready for anyone.
- Most stories are checked out once and checked in done. Pausing and handing back are for real interruptions. Waiting
  on the owner's answer is one: pause until it comes.
- **On a long story, log work every hour or two,** so a session that ends unexpectedly leaves its place written down.
- **A follow-up to a finished story is a new story** (or the story reopened, if it was wrong), so the first one's time
  stays what it was.
- **Never change a story's points once work on it has started,** least of all to match how long it took. A story that
  was judged too small keeps its number, and a work log says what was missed. That difference is what calibration
  learns from.
- **When the work itself changes, re-scope it,** which is not a new estimate: about 120 functions turned out to be 330.
  `edit_story(key, points, reason, rescope: true)` records the new size and why (you while you hold it, or the lead).
  The first estimate stays, and calibration counts the story at its new size.
- **Give hindsight when you check in done:** `check_in(key, done, note, hindsight: 13)`, the points you would have
  given knowing what the work turned out to be. It is a size on the same scale, judged against the anchors, never the
  time it took, and it changes nothing else. Forgot it? `edit_story(key, hindsight: 13)`. Calibration turns these
  into how estimates miss (by type, epic and estimator) and, from 15 of them, the forecast.

## Statuses, points and time

- **Statuses:** Inbox → Ready (triage) → Active (check_out) → Review (check_in done) → Done. Paused is checked in
  but still yours. Won't do takes a note with the reason. Blocked names
  what it waits on (`waits_on` keys, or an open `ask_owner` question or download), never a parking place; it goes back
  by itself when that closes.
- **Rules:** one story checked out per agent (paused ones don't count); every check-in needs a note; Done comes from
  the agent that did the work, with a note, marked self-reviewed (the default), or from another agent where the owner
  turned on review by another agent; points never change once work has started.
- **Only checked-out time counts.** A story checked out with no activity for 4 hours pauses itself, its time counted
  only up to the last activity and marked `time_uncertain`, so log your work as you go.
- **A restart doesn't need a new check-out.** With the hook installed, a new session of the agent holding a story
  carries on with it: the clock skips the gap between sessions, the briefing names what you hold, and a paused story
  stays paused until you check it out again.
- **Tokens are measured by the Dispatch hook at each check-in**, from the session transcript. Never estimate or
  report your own; without the hook a story shows "not measured".
- **Points** are required on every story, given at triage, and always a Fibonacci number: 1, 2, 3, 5, 8, 13, 21, 34.
  A story bigger than 34 is broken down into pieces under an epic. Points are the size of the work (its amount,
  complexity and uncertainty), not hours on a clock: never convert them to time, and never size a story by how long
  you think it will take. **Size a story by comparing it with the anchors** in the guide's points scale and the
  project's `anchors` doc, not by feel. An unknown still gets a number: give your best size with low confidence, or
  make the investigation a story of its own. Each estimate has a confidence (low, medium, high) and a one-line reason.
- **Wall-clock time is recorded when a story is completed.** Dispatch keeps the real time each story took, so that
  later, analytics can relate points to time from what really happened, instead of from guesses.
- **Measured size, where the project has a unit** (the briefing names it and how to count it, like KB of original
  code ported): give the finished story's size with `check_in(key, done, note, size: 12.5)`, counted the way the
  briefing says, never guessed. It sits beside points and doesn't change them; the owner or lead corrects it with
  `edit_story(key, size)`.
- **No time estimates.** Agents can't judge time, so no one guesses it. Points are the only estimate; the real time
  is measured, never predicted.
- **An epic** is triaged with only a body and takes no points: its pieces carry them, and it shows their total
  through every level. Epics nest up to three levels. Big work waits in the queue as an epic and is broken down just
  in time, when the owner says. Nobody checks out an epic, and `check_out` with `next` skips it. Nobody closes one
  either: it moves to Done by itself when its last piece is Done or Won't do, and back to Ready when a piece opens.
- **Every story belongs to an epic.** Triage refuses a story outside one (an epic itself needs none). Each project
  has a standing epic, "Bug fixes and small things", for bugs and small fixes that belong to nothing bigger; a bug
  triaged without an epic goes there. It is never broken down and never finished.
