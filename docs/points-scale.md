# The points scale

Estimates are anchored to something beyond subjective feeling, for any kind of work, not only code. The guide's
Points section is the scale in use; this page is the thinking behind it.

## What points measure

Points measure **the size of the work**: how much of it there is, how complex it is, and how unsure we are of it
(the unknowns, and the risk of breaking something). They are not hours, and nobody converts them to hours. Dispatch
measures the real time on its own.

Size a story by **comparing it with the anchors below**, not by feel. Find the anchor that is most like it, and use
that number.

Three things push a story up the scale. Check each one, and when they point at different sizes, take the larger:

- **Amount:** how many places change (files, screens, servers, sites), and how much has to be checked.
- **Complexity:** how many parts interact, and how hard it is to reason about them (timing, state, concurrency, other
  people's systems).
- **Uncertainty:** what isn't known yet, and the risk: what could break, and how hard it would be to undo (live data,
  a public release, a server everyone uses).

Two things don't count: how fast you type, and how long you think it will take.

**Confidence is separate.** Confidence says how sure you are of the *number*. A story can be a confident 13 (big, but
well understood) or a low-confidence 3 (it looks small, but the cause isn't found yet). When the unknowns are so
large that any number is a guess, make finding out a story of its own, and size what's found afterward.

Every story gets a number on the Fibonacci scale, 1 to 34. Over 34 is an epic, broken into pieces.

## The anchors

Each value has examples from different kinds of work: code, ports and reverse engineering, servers and admin, the
web, releases, and writing. Every anchor includes its own checking (a test, a live check), because unchecked work
isn't done.

| Points | What it's like | Anchors | Real finished stories (agent working time) |
|---|---|---|---|
| **1** | The unit: one small, known change in one place, checked with a look or one quick run. | Fix a typo or a wrong link. Change one setting and reload the service. Add a DNS record. | A new key shown under the box that made it, not at the top of the page (a web app): 3 min. A model's declared memory corrected to what it takes (a model server): 4 min. |
| **2** | Two 1s: a small change that needs a real check, or a known change in two places. | A one-line bug fix, with a test shown to catch the bug. Rotate a key and update the one place that uses it. Bump a build tool's version and see the build pass. | A page showing one idea at a time, Yes, Later or No, from a phone (a tracker): 7 min. A small update library any of the owner's Python apps can share (a model server): 7 min. |
| **3** | A 1 and a 2: one clear change across a few places, with a test written for it. | Fix a bug in one function, with a test comparing old and new behavior. Change a download page and check it live. Write the how-to for something already done. | Triage saying how estimates like the story's have missed (a tracker): 8 min. A measurement made under an older engine marked stale (a model server): 8 min. Whole-number overflow wrapping as in the original, on every compiler (a game port): 11 min. |
| **5** | A 2 and a 3: a small feature in one program, a few parts that fit together, with its tests. | A small new screen or page, with its tests. A static site on a new subdomain with HTTPS. Port a small, self-contained group of functions, with tests. | A list of files the owner is asked to fetch, which stories wait on (a tracker): 13 min. A fit check that works within voices, music and images (a model server): 14 min. A small game screen ported: 17 min. |
| **8** | A 3 and a 5: a feature that changes how parts of a system work together, or a 5 with a risky live step and its live check. | Email that lands in the inbox, not spam (SPF, DKIM, DMARC). Find and fix a race condition. A change to a live database, with a backup and a check after. | A page that climbs until it finds what a machine can run (a model server): 20 min. Measuring that can never wedge the machine: it slows instead of killing, and every stop is graceful (a model server): 27 min. |
| **13** | A 5 and an 8: a feature end to end through several parts (setting, behavior, saved data, screen, tests), or one product released end to end. | A new option end to end: the setting, the behavior, the saved file, the screen, the tests. One release of one product (build, sign, publish, check it live). Move one website to another server. | A new game option end to end, the setting, the behavior, the saved file and the tests (a game port): 32 min. One ported module's logic re-checked against the original (a game port): 32 min. |
| **21** | An 8 and a 13: a module that works with the rest of a large system, or one feature across two programs. | Port one screen or module that works with the rest of the system. One feature across two programs (like portable mode in both a launcher and its installer). A major version upgrade (PHP, a framework) on one site, with checks. | A ported module that works with the rest, the first part of a pilot's decision tree (a game port): 61 min. A game screen's blocks and briefing box, ported: 62 min. |
| **34** | A 13 and a 21: the most one story can be, like a subsystem piece with its own state and timing. Bigger is an epic. | A piece of a subsystem with its own state and timing (like an animation runtime). A major version upgrade on every site, with checks. | A mission building its world, terrain, maps, sensors and sprites (a game port): 88 min. Buying components and pilots, ported: 86 min. |

**One proportional scale for every project** (2026-12-16, DSP-246, decision 825). Each size is about that many 1s
of work, so each is about the two below it together: a 5 is a 2 and a 3, an 8 a 3 and a 5. Scrum teams usually
resize points to each team; here every project's developers are agents working at the same pace, so one scale serves
them all, and ideally every project ends up with the same minutes per point. Measured, a 1 has been about 3 minutes
of agent work in every project; the real stories above are placed by their measured work at that rate (a 5 about 15
minutes, a 13 about 40). Points still measure work: size by comparing with stories, never by minutes. Dispatch names
real stories at each size in the briefing (`references`) and triage's answer (`like`), says when a project's points
have run bigger or smaller than the work, and a check-in asking for hindsight says what the measured work puts the
story at.

**A 34 is the most one story can be.** Triage prompts to split one when a part can be finished and checked on its
own.

**Bigger than 34 is an epic, broken into pieces**: a whole family of screens, an existing product on a new platform,
a whole behavior system ported. Moving every website to a new server isn't one story. It is an epic: one 13 for each
site moved, plus the DNS cutover as its own piece. In the same way, a night's releases of four products is an epic of
13s (one per release) and 3s (the checks on each platform).

## Each project's own anchors

The general anchors start every project. Each project then keeps a doc with the slug `anchors`, where real finished
stories replace the examples over time: "5: APP-12, find the AI timer". A project's own anchors are better than
general ones, because they're work everyone on it has seen.

Calibration suggests them (`anchor_picks` in `get_briefing` with `only: "calibration"`, DSP-246): for each points value,
up to two of the project's finished stories whose measured work puts them at that value, nearest its middle ("APP-12
was a typical 5"). The lead decides which go in the doc.

## How it would be wired in (after we agree)

One story, **3 points**:

- The scale lives in the code once, as data, so the guide, the triage tool and the board can't drift apart.
- The guide gets a "Points" section built from it: the statement, the three things, confidence, and the table.
- Triage's and estimate's descriptions say: "Size it by comparing it with the anchors in the guide and the project's
  anchors doc, not by feel." A refusal for a missing or wrong number points to the scale.
- The briefing lists the project's `anchors` doc first among the docs, when there is one. The triage form on the
  board has a "Points scale" link.
- The skill gets one line: size a story by comparing it with the anchors, not by feel.
