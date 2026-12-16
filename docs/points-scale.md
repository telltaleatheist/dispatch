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
| **1** | Tiny, fully known, easy to undo. The check is a look. | Fix a typo or a wrong link. Add a DNS record. Reload a service after a config change. Reply to an issue (a draft for the owner to approve). | A new key shown under the box that made it, not at the top of the page (a web app): 3 min. A tool naming a key it never kept (a bug in a tracker): 4 min. |
| **2** | Small and known, one place, one check. | A missing null check, with its test shown to catch the bug. Bump a build's tool or action versions and see the build pass. Rotate a key or password and update the one place that uses it. | A project's owner refused a setting they should change (a permission bug): 4 min. A model's memory as declared corrected to what it really takes (a model server): 4 min. A measurement made under an older engine marked stale: 8 min. |
| **3** | One clear change, with a real check. | Fix a bug in one function, with a test comparing old and new behavior. Set up a static site with a custom domain and HTTPS. Change a download page and check it live. Write the how-to for something already done. | Triage saying how estimates like the story's have missed (a tracker): 8 min. A measuring run that also records speed and a short recall check (a model server): 11 min. A small game screen ported: 17 min. |
| **5** | Several parts that fit together, mostly known. | Port or rewrite a self-contained group of functions, with tests. A new option end to end: the setting, the behavior, the screen, the tests. A new website on a subdomain with HTTPS. Email that lands in the inbox, not spam (SPF, DKIM, DMARC). A full reference guide written from scratch. | Ideas kept apart from the board, hundreds added in one call (a tracker): 9 min. A model fit check that works within voices, music and images (a model server): 14 min. A new game option end to end, the setting, the behavior, the saved file and the tests: 32 min. One ported module's logic re-checked against the original: 32 min. |
| **8** | A piece that talks to other pieces, or a risky change to something live. | Port one screen or module that works with the rest of the system. One release of one product end to end (build, sign, publish, check it live). Find and fix a race condition. Move one website to another server. | A list of files the owner is asked to fetch, that stories wait on (a tracker): 13 min. A page that climbs until it finds what a machine can run (a model server): 20 min. A ported module that works with the rest, the first part of a pilot's decision tree: 61 min. |
| **13** | A subsystem piece, or a change across two programs or many servers. | A piece of a subsystem with its own state and timing (like an animation runtime). One feature across two programs (like portable mode in both a launcher and its installer). A major version upgrade (PHP, a framework) on every site, with checks. | A ported subsystem piece with its own state: 88 min. |
| **21** | A whole subsystem or a new platform. Unknowns expected. Usually an epic not yet split. | A whole family of screens (like a game's equipment lab). An existing product on a new platform (like a browser version that runs from disc images). A long reverse-engineering hunt through unfamiliar code (like finding how a whole file format works). | None yet: each story estimated 21 so far was a 3 to 8 in hindsight, once earlier stories had done the hard parts. |
| **34** | The biggest a single story can be: a whole system, end to end. Almost always an epic not yet split. | A product from "can it be done?" to a full working run (like a browser version through a whole campaign). A whole behavior system ported (like the game's AI). | None yet: the one story estimated 34 so far was a 5 in hindsight. |

The real stories (added 2026-12-15, DSP-245) are finished ones whose estimate held in hindsight, timed near the middle
for their size, from a tracker (Dispatch itself), a model server and a game port. **Times differ by project**, two or
three times over between kinds of work, so the table sizes by comparison, never by time. Dispatch gives each project's
own times per size in the briefing (`sizes_take`) and in triage's answer (`time`), and the site's while a project has
too few timed stories.

**A 21 or 34 is usually an epic not yet split.** Each story estimated that big so far turned out a 3 to 8 in
hindsight, because earlier stories had done the hard parts. Triage's answer prompts to split one (`split`).

**Bigger than 34 is an epic, broken into pieces.** For example, moving every website to a new server isn't one
story. It is an epic: one 8 for each site moved, plus the DNS cutover as its own piece. In the same way, a night's
releases of four products is an epic of 8s (one per release) and 3s (the checks on each platform).

## Each project's own anchors

The general anchors start every project. Each project then keeps a doc with the slug `anchors`, where real finished
stories replace the examples over time: "5: APP-12, find the AI timer". A project's own anchors are better than
general ones, because they're work everyone on it has seen.

Calibration suggests them (`anchor_picks` in `get_briefing` with `only: "calibration"`, DSP-245): for each points value,
up to two finished stories whose estimate held in hindsight and whose measured working time sits nearest the middle for
that value ("APP-12 was a typical 5"). The lead decides which go in the doc.

## How it would be wired in (after we agree)

One story, **3 points**:

- The scale lives in the code once, as data, so the guide, the triage tool and the board can't drift apart.
- The guide gets a "Points" section built from it: the statement, the three things, confidence, and the table.
- Triage's and estimate's descriptions say: "Size it by comparing it with the anchors in the guide and the project's
  anchors doc, not by feel." A refusal for a missing or wrong number points to the scale.
- The briefing lists the project's `anchors` doc first among the docs, when there is one. The triage form on the
  board has a "Points scale" link.
- The skill gets one line: size a story by comparing it with the anchors, not by feel.
