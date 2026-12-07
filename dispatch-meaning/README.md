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

Install is offered only when none of them fails. It downloads, in the background, llama.cpp's CPU build for the
system from ggml-org's GitHub releases (pinned to one release) and nomic-embed-text v1.5 Q8_0 from nomic-ai's Hugging
Face repository (pinned to one commit). Each file is checked against the SHA-256 kept in `src/Installer.php` before it
is unpacked or run; a file that doesn't match is deleted and the install stops, saying so. Deleting the plugin removes
the folder.

It fills Dispatch's `dispatch_embed` filter (see `Dispatch\Service\Meaning::FILTER` for what a filler returns).
