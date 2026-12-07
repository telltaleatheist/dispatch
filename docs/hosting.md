# Hosting Dispatch on your own server

[Installing](installing.md) puts Dispatch on a WordPress site from the release zips. This page is for running the
site from a clone of this repository instead: deploying any commit or tag on `main` with one command, and the
server files that keep the site private, backed up and running its scheduled work.

Everything that names your server lives in a file of your own, `deploy.env` at the top of the clone, which git
ignores, or in environment variables. Nothing about your server goes in a tracked file.

## Settings

Copy `server/deploy.env.example` to `deploy.env` and fill it in. Each line is `NAME=value`; the file is read, never
run, and a variable set in the environment wins over the file.

| Setting | What it is |
|---|---|
| `DISPATCH_DOMAIN` | The site's domain, as in `https://<domain>/`. |
| `DISPATCH_SSH` | An ssh host (an alias in `~/.ssh/config` is fine) that logs in as the user the site runs as. That user needs WP-CLI as `wp`. |
| `DISPATCH_SITE_ROOT` | The WordPress folder on the server, the one with `wp-config.php`. |
| `DISPATCH_ROOT_SSH` | Optional: an ssh host that logs in as root, to reload nginx after a deploy. |
| `DISPATCH_INSTALLERS` | Which setup programs to build for the site: `windows`, `mac`, both, or empty for none. Default `windows`. |
| `DISPATCH_SIGN_IDENTITY`, `DISPATCH_NOTARY_PROFILE` | For a Mac build: the Developer ID Application identity and the notarytool keychain profile. |
| `DISPATCH_USER`, `DISPATCH_BACKUPS`, `DISPATCH_BACKUP_SCRIPT`, `DISPATCH_WP`, `DISPATCH_ACCESS_LOG`, `DISPATCH_FAIL2BAN_*` | For `bin/server-files`, below. |

## Deploying

```sh
bin/deploy            # HEAD
bin/deploy v0.2.0     # a tag, or any commit
```

The commit must be on `origin`'s `main` branch, so a site only runs code that is pushed. `bin/deploy`:

- Puts a checkout kept only for deploying at that commit (`bin/deploy-checkout`; it lives in
  `~/.cache/dispatch-deploy/dispatch` unless `DISPATCH_DEPLOY_CHECKOUT` says otherwise). A file changed by hand in it
  stops the deploy. The installers built there stay between deploys, so an unchanged Mac installer isn't notarized
  again.
- Builds the setup programs `DISPATCH_INSTALLERS` names (`bin/build-installer`). The Windows one needs `php` and
  `makensis`; the Mac one is built on a Mac and is signed and notarized.
- Copies `dispatch/`, `dispatch-meaning/` and `dispatch-theme/` into the site's `wp-content` with rsync, deleting
  files no longer in the repo, and checks every file arrived byte for byte.
- Switches the site to the `dispatch-theme` theme if another is active, and checks the server accepts each setup
  program it built.
- Reloads nginx through `DISPATCH_ROOT_SSH`, then runs `bin/check-site` against the site.

The first time, the site also needs the MCP Adapter and the plugin turned on, as the site's user in its folder:
`wp plugin install mcp-adapter --activate`, then `wp plugin activate dispatch`. The tables are made on first load
and upgrade themselves when a new version needs it. To turn on search by meaning, activate Dispatch Meaning Search
(`wp plugin activate dispatch-meaning`) and install from its page, Settings → Dispatch Meaning Search.

## The server's files

`server/` holds the rest of a private, hardened site, with `{{DISPATCH_…}}` where your settings go.
`bin/server-files <new folder>` fills them in and writes them out by where each goes, without touching the server:

| File | Goes to |
|---|---|
| `site-root/robots.txt`, `site-root/.htaccess` | The WordPress folder. The `.htaccess` passes the Authorization header through to PHP under Apache, which application passwords need. |
| `nginx/hardening.conf` | Included inside the site's nginx server blocks, HTTP and HTTPS: noindex on every response, and the doors a private tracker doesn't use refused. On Hestia: `nginx.conf_hardening` and `nginx.ssl.conf_hardening` in the domain's conf folder (Hestia keeps those when it rebuilds a domain). |
| `fail2ban/jail.d/wordpress-dispatch.local`, `fail2ban/filter.d/dispatch-wordpress.conf` | `/etc/fail2ban/`: 6 failed logins in 10 minutes bans the address from the web ports for a day. |
| `cron.d/dispatch` | `/etc/cron.d/`: WordPress's scheduled events every 5 minutes, and the nightly database dump. Set `DISABLE_WP_CRON` in wp-config.php so visits never run them. |
| `bin/dispatch-db-backup` | Where `DISPATCH_BACKUP_SCRIPT` says: dumps the database nightly, throws away a dump that didn't finish, and keeps 14 days. |

For example, with the folder written to `out/`:

```sh
bin/server-files out
scp out/site-root/robots.txt out/site-root/.htaccess "$DISPATCH_SSH:$DISPATCH_SITE_ROOT/"
scp out/bin/dispatch-db-backup "$DISPATCH_SSH:$DISPATCH_BACKUP_SCRIPT"
# as root on the server: the nginx include, the fail2ban files and the cron file into place, then
nginx -t && systemctl reload nginx && fail2ban-client reload
```

Read what a filled-in file says before it goes on a server, and diff it against what is there already.

A backup restores with `gzip -dc <file> | wp db import -`, run in the WordPress folder. The files on the server are
rebuilt from this repository, so the database is the only thing that can't be made again.

## Checking the site

`bin/deploy` ends with `bin/check-site`, which checks the site from outside as a visitor with no login. Run it alone
at any time:

```sh
DISPATCH_URL=https://tracker.example.org bin/check-site
```

With `DISPATCH_SSH` set as well, it also checks that the site's mail can reach Gmail: the sender address
(`dispatch_mail_from`, read in `DISPATCH_SITE_ROOT`), its SPF, DKIM and DMARC, and that the mail server's name
matches the reverse DNS. That part assumes exim, as Hestia runs.
