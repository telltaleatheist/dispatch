# Dispatch Meaning Search

A sister plugin to Dispatch that adds search by meaning: an embedding model run on the site's own server, as the
site's own user, with no root. Until it is installed and running, Dispatch searches by words.

Its page, Settings → Dispatch Meaning Search, first checks whether this host can run it, and says why not when it
can't:

- PHP may start programs (proc_open, or exec where a host turns proc_open off).
- llama.cpp has an official build for the system and processor (on Linux, one with glibc).
- There is a folder the site can write to and run programs from, kept out of the web root where the host allows it
  (the `dispatch_meaning_dir` filter picks another).
- About 300 MB of memory is free.
- A local port from 8095 to 8114 is free.

Install is offered only when none of them fails. It fills Dispatch's `dispatch_embed` filter (see
`Dispatch\Service\Meaning::FILTER` for what a filler returns).
