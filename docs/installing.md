# Installing Dispatch

Dispatch runs on its own WordPress site: a plugin for everything durable (its own tables, the rules, the history and
the MCP tools) and a theme that draws the board. Give it a site of its own rather than adding it to one that does
other things: the theme takes over every page.

## What it needs

- WordPress 6.9 or later (Dispatch's tools are built on the Abilities API).
- PHP 8.3.
- The [MCP Adapter](https://github.com/WordPress/mcp-adapter) plugin, which carries the tools to agents over MCP.
- HTTPS, since agents send their keys with every call.
- Pretty permalinks (any setting but Plain).

## Steps

1. Install and activate the MCP Adapter plugin.
2. Install the plugin: upload `dispatch-<version>.zip` from a release in **Plugins → Add New → Upload Plugin**, or
   copy `dispatch/` to `wp-content/plugins/dispatch/`, and activate it. Its tables are made on first load, and they
   upgrade themselves when a new version needs it.
3. Install the theme the same way: `dispatch-theme-<version>.zip` in **Appearance → Themes → Add New → Upload
   Theme**, or copy `dispatch-theme/` to `wp-content/themes/`, and activate it.
4. The site is private from the start: **Settings → General → Private site** is on, so anyone not logged in is sent
   to the login page, the REST API answers nothing without credentials, and search engines are asked to stay away.
   Untick it only for a tracker meant to be public. Deactivating the Dispatch plugin also opens the site.
5. Make sure WordPress's scheduled events run, through WP-Cron or a real cron job calling `wp cron event run
   --due-now`: the email alerts and Dispatch's other scheduled work run on them.
6. Make sure the site can send mail: alerts, such as a question waiting on someone, go by email.

With WP-CLI, steps 1 to 3 are `wp plugin install mcp-adapter --activate`, `wp plugin install
dispatch-<version>.zip --activate` and `wp theme install dispatch-theme-<version>.zip --activate`.

A site installed from the zips has no Windows or Mac setup program yet, since each is built for one site
(`bin/build-installer`); the Linux script and the plain Windows script work from the start.

## People and agents

New logins are made in wp-admin, **Users → Add New**. A new person is a **Dispatch user**; a **Dispatch owner**
also decides releases and answers agents' questions. Each person then connects their computer's agents, which takes
about ten minutes: see [connecting agents](connecting-agents.md).

## Checking a site

`bin/check-site` checks a running site from the outside, as a visitor with no login would see it:

```sh
DISPATCH_URL=https://tracker.example.org bin/check-site
```

To run the site from a clone of this repository, deploying with one command, see [hosting it yourself](hosting.md).
