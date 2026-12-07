# Production Deployment

**Scope:** first-time deployment of this app (BIZLQ Inventory / IMS) to a production server, and what
changes on every subsequent release. Pairs with `docs/BACKUP-DR.md` (backups/restore) and
`docs/TESTING.md` (the gate suite to run before/after).

---

## 1. Server requirements

- **PHP 8.2+** (tested on 8.2). Extensions:
  `pdo_mysql`, `mbstring`, `curl` (Paystack API calls), `openssl` (SMTP TLS via PHPMailer), `json`.
- **MySQL 5.7+ / MariaDB 10.3+** (InnoDB).
- **Apache** with `mod_rewrite` and `mod_headers` (the shipped `.htaccess` files need both), or an
  nginx equivalent (see Sec. 4 if you're on nginx).
- **Node/npm** only if you plan to change front-end tokens/Tailwind classes and rebuild CSS - not
  needed just to run the app (see Sec. 3).

## 2. Get the code onto the server

**The shared core sits beside the app.** The IMS loads the BIZLQ kernel from `../core`, so the server needs both
folders side by side, exactly as in development:

```
~/bizlq/core/   the bizlq-core repository (or its release zip)
~/bizlq/ims/    this repository (or its release zip)
```

Other BIZLQ apps go in the same `~/bizlq/` folder and share that one `core/`.

Deploy the whole repository (git clone/pull, or upload a release archive) - not just `public/`.
`vendor/` (Composer) and `public/assets/vendor/app.css` (the built Tailwind output) are **both
already committed**, so a bare checkout runs as-is; you don't strictly need `composer install` or
`npm run build:css` on the server. Run them anyway if you want to be certain the server matches
`composer.lock`/the current CSS source exactly:

```
composer install --no-dev --optimize-autoloader
npm ci && npm run build:css
```

## 3. Document root

The app already assumes its sensitive folders (`src/`, `config/`, `database/`, `logs/`) sit
**alongside** `public/`, not inside it, and the root `.htaccess` denies direct web access to them via
`mod_rewrite`. Two ways to serve it, in order of preference:

- **Preferred (VPS/dedicated, you control the vhost):** point the vhost's `DocumentRoot` straight at
  `public/`. This makes `src/`, `config/`, `database/`, `logs/`, `vendor/` completely unreachable by
  URL (not just denied by `.htaccess`) - strictly more secure. In this case `BASE_URL` in
  `config/config.php` is just the site root, e.g. `https://inventory.yourdomain.com` (no `/public`
  suffix).
- **Shared hosting where every folder must sit inside `public_html`:** put the BIZLQ folder there
  (`public_html/BIZLQ/ims`, `public_html/BIZLQ/core`) and point the subdomain at
  `public_html/BIZLQ/ims/public`. `ims/.htaccess` and `core/.htaccess` deny every request, and only
  `ims/public/.htaccess` allows it back, so the main domain cannot reach config, code or backups.
  Check after upload: `https://yourdomain.com/BIZLQ/core/README.md` and
  `https://yourdomain.com/BIZLQ/ims/README.md` must both answer 403.

Either way, `public/uploads/.htaccess` (already in the repo) additionally blocks script execution
inside the uploads folder - don't remove it.

### Doing this from cPanel

cPanel is a shared-hosting control panel, not a raw Apache config editor, so how you get
`DocumentRoot -> public/` depends on what the account can do. In order of preference:

1. **Addon domain or subdomain (most common case):** cPanel → **Domains**. When you create the
   addon domain/subdomain, or edit an existing one, there's a **Document Root** field - point it at
   the app's `public/` folder (e.g. upload the whole app to `~/ims-app/` outside `public_html`, then
   set the document root to `ims-app/public`). This is the normal, supported way and needs no
   shell access.
2. **Primary domain, and cPanel's Domains screen won't let you retarget it:** many shared hosts don't
   allow moving the primary domain's document root from the UI. If **Terminal** is enabled in cPanel
   (Advanced → Terminal) or you have SSH access, the equivalent trick is a symlink: upload the app to
   `~/ims-app/`, remove the (empty) `public_html`, and symlink it to the app's `public/` folder:
   ```
   rm -rf ~/public_html
   ln -s ~/ims-app/public ~/public_html
   ```
   This achieves exactly the same result as an Apache `DocumentRoot` change - everything outside
   `ims-app/public/` becomes unreachable by URL - without needing WHM/root access.
3. **No Terminal/SSH, and the primary domain's docroot truly can't move:** fall back to the second
   option below (whole repo under `public_html`, protected by `.htaccess`) - this is exactly what
   most affordable shared cPanel plans require, and it's still secure via the deny rules, just not
   quite as strong as full isolation.
4. If you're not sure which of these applies, ask the host's support - "can I set my document root to
   a subfolder, or do you offer Terminal/SSH access" is enough for them to point you at the right one.

**nginx note:** there's no `.htaccess` equivalent - replicate both rules yourself: deny/return 404 for
`^/(src|config|logs|database)/`, and disable PHP execution under `/uploads/` (`location ~ ^/uploads/.*\.php$ { return 404; }`), then `try_files`/`fastcgi_pass` the rest to `public/index.php` style routing (this app doesn't use front-controller routing - each `public/*.php` is a real, directly-requested file - so no rewrite-to-index rule is needed beyond the two deny rules above).

## 4. Configure `config/config.php`

Never commit this file (it's gitignored on purpose). Copy the template and fill in real values:

```
cp config/config.example.php config/config.php
```

Change at minimum:

| Setting | Production value |
|---|---|
| `DB_HOST` / `DB_PORT` / `DB_NAME` / `DB_USER` / `DB_PASS` | your production DB (a dedicated app user, not `root`) |
| `APP_ENV` | `'production'` - enables HTTPS redirect + HSTS + the CSP header in `src/bootstrap.php`, and disables `display_errors` |
| `BASE_URL` | per Sec. 3 above, **no trailing slash**. **Must match whichever docroot model you actually used**: if the vhost's Document Root is already the `public/` folder, `BASE_URL` is just the bare domain (`https://yourdomain.com`) - *not* `.../public`. Getting this wrong doesn't show up immediately; it silently breaks every `redirect()`/asset link into a doubled, nonexistent path (`.../public/public/login.php`), which looks like a 404 on the app rather than a config bug. |
| `PAYSTACK_SECRET_KEY` / `PAYSTACK_PUBLIC_KEY` | live keys, set as real environment variables (`getenv(...)` is already wired - don't paste live secrets into the file) |
| `MAIL_HOST` / `MAIL_PORT` / `MAIL_USERNAME` / `MAIL_PASSWORD` / `MAIL_FROM` | your real SMTP provider, also via env vars |

**Customer sync with the Customers app (optional, off by default).** Leave `INTEGRATION_ENABLED` as `false` unless the Customers
app is deployed. To use it see [INTEGRATION-RUNBOOK.md](INTEGRATION-RUNBOOK.md): `CRM_URL`, the shared `INTEGRATION_KEYS`
secret (64 hex characters, one per environment, the same in both apps), the SSO and sign-out allowlists, and the feed retention
(which must exceed the CRM backup interval plus the margin). Migrations 030 to 033 are additive and safe to apply with it off.

`date_default_timezone_set('Africa/Lagos')` is set in this file too - change it if the business
operates in a different timezone (it affects `date()`/`sale_date` defaults throughout).

## 5. Database

1. Create the database and a dedicated app user (least privilege - don't use `root` in production):
   ```sql
   CREATE DATABASE ims_db CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
   CREATE USER 'ims_app'@'localhost' IDENTIFIED BY 'a-strong-password';
   GRANT ALL PRIVILEGES ON ims_db.* TO 'ims_app'@'localhost';
   FLUSH PRIVILEGES;
   ```
2. Apply every migration in order (there's a real runner - don't hand-run the `.sql` files):
   ```
   php database/migrate.php
   php database/migrate.php --status   # confirm every migration reads [applied]
   ```
3. **Lock the seeded logins (new servers only).** The migrations seed a `superadmin` and an `admin`
   login whose passwords are written in this repository. With `APP_ENV` set to `'production'`, run once:
   ```
   php database/secure_install.php 'your-new-superadmin-password'
   ```
   It turns off the seeded `admin` login and sets your own superadmin password (12+ characters).
   Without Terminal, run it as a one-off cPanel cron job, then delete that cron job.

## 6. File permissions

The web server user needs write access to:
- `logs/` (`src/bootstrap.php` auto-creates it, `0775`, if missing - make sure the parent is writable
  the first time)
- `public/uploads/` (product images, expense receipts)
- `database/backups/` (if you point `database/backup.php` at the default location)

## 7. Cron / scheduled jobs

Nothing runs automatically inside the web requests - these need an external scheduler (cron / Windows
Task Scheduler, matching the pattern already documented in `docs/BACKUP-DR.md`):

```
# Every 5 minutes: notification digests + missed-webhook payment reconciliation (one flag each,
# both handled by the same script - fine to combine into one cron entry)
*/5 * * * * php /path/to/ims/database/run_jobs.php --notify --reconcile

# (With INTEGRATION_ENABLED on, the same script also purges the customer-sync feed, request ids and sign-in codes.)

# Daily at 2am: DB backup, keeps the newest 14 by default
0 2 * * * php /path/to/ims/database/backup.php --keep=14
```

Store backup copies off-server too (object storage / another host) - see `docs/BACKUP-DR.md` Sec. 1.

### cPanel-specific cron gotchas (hit on first deploy, worth checking up front)

- **Use the account's real PHP binary, not a bare `php`.** Version-pinned binaries are named
  differently depending on the server's PHP manager: cPanel's own EasyApache uses
  `/usr/local/bin/ea-phpXX` (e.g. `ea-php82` for 8.2 - the Cron Jobs page's own example,
  `ea-php99`, is a generic placeholder, `99` isn't literal), CloudLinux uses `/usr/local/bin/alt-phpXX`
  instead. Check cPanel's Cron Jobs page tip text (it names the right convention for this specific
  server) or MultiPHP Manager for the exact version, and make sure it's 8.1+ (see Sec. 1). Don't assume
  which naming convention applies - it's server-specific, and guessing wrong just gives a plain
  "No such file or directory" with no other hint.
- **Servers with multiple home partitions (`/home`, `/home1`, `/home2`, ...):** if your app's absolute
  path is under `/home1/youruser/...`, every other path in the same cron command (log redirects, etc.)
  must use that same prefix - `/home/youruser/...` can silently not exist inside the cron's jailed
  shell even though it's "the same account," causing e.g.
  `jailshell: /home/youruser/log.txt: No such file or directory` before your script even runs. Using
  `~` instead of a hardcoded prefix (`~/log.txt`) sidesteps this entirely.
- **Test destructive-looking cron output before trusting it.** The migration cron is safe to fire
  repeatedly (each `.sql` file only ever applies once, tracked in `schema_migrations`) - confirm via
  its log file, then delete that one-off cron job. The `--notify --reconcile` and `--keep` jobs above
  are meant to stay scheduled permanently.
- **`backup.php` shells out to `mysqldump`.** Some jailed environments block `exec()`/`shell_exec()` or
  don't expose `mysqldump` in the jail's `PATH`. If this cron's log shows a command-not-found or
  permission error (not a path-typo issue), fall back to cPanel's own Backup Wizard for the DB piece,
  or ask support for the jailed `mysqldump` path.

## 8. Go-live verification

1. `GET /health.php` → `{"status":"ok", ...}` (checks DB connectivity + migration count + job queue).
2. `php database/migrate.php --status` → all applied.
3. Run the full suite on your own machine before each release (`php database/tests/run_all.php`). The
   release zip leaves the tests out, and they refuse any database not named `*_test`.
4. Log in, confirm HTTPS is enforced (HTTP should 301-redirect) and the CSP/security headers are
   present (`curl -I` the site and check for `Strict-Transport-Security`, `Content-Security-Policy`,
   `X-Frame-Options`).
5. Confirm `/config/`, `/src/`, `/database/`, `/logs/` all 403/404 over HTTP.

## 9. Every subsequent release

> **The shared core.** The app loads `../core` (see Sec. 2). When a release needs a newer core, upload the new `core/`
> folder at the same time as the app, and check every other BIZLQ app on the server still runs with it.

1. Pull/deploy the new code.
2. `php database/migrate.php` (applies only what's new/pending - each file only runs once, tracked in
   `schema_migrations`).
3. If any Tailwind/token changes landed: `npm run build:css` and deploy the regenerated
   `public/assets/vendor/app.css`.
4. Re-run the go-live verification steps above (at minimum `/health.php` + the integrity gate).

### Upgrading an existing database across migration 024 (money becomes integer kobo)

This is the one release that rewrites data, so do it deliberately, once, on each database that
already holds sales:

1. Put the site in maintenance (or do it out of hours) and **take a backup** (see `BACKUP-DR.md`).
2. `php database/tools/money_totals.php --out=before.json`
3. `php database/migrate.php --confirm-backup`. Without that flag the migration refuses to touch a
   database that holds money. It converts column by column, verifies each before renaming it, and
   keeps the old naira values in nullable `*_legacy_naira` columns.
4. `php database/tools/money_totals.php --out=after.json`, then
   `php database/tools/money_totals.php --compare=before.json,after.json` must print `0 differences`.
   (On Windows pass full `C:/...` paths.)
5. Deploy the new code **at the same time**: old code cannot read the new columns and new code
   cannot read the old ones.
6. Rollback: restore the backup. The `*_legacy_naira` columns are removed only by a later migration,
   after you have signed off the comparison.

## 10. Troubleshooting a fresh deploy

Symptoms actually hit deploying this app to shared cPanel hosting, in the order they tend to appear:

1. **"Not Found" on every page, and even the custom error page 404s too.** Usually ownership, not
   permissions - if a folder's mode looks fine (e.g. `755`) but you still can't read/write/delete
   inside it, you likely don't actually own it (common on addon domains provisioned by the host before
   you touched them). Permission bits only apply to whoever the real owner is; everyone else falls
   through to the group/other bits. Fix needs the host to `chown -R` it to your account - not
   something fixable from File Manager alone.
2. **HTTP 500 on every page after the above is fixed.** Check the account's PHP version first
   (cPanel → MultiPHP Manager) - this app requires 8.1+ (it uses the `never` return type, a hard parse
   error on older PHP, which 500s *everything*). Then confirm `config/config.php` actually exists
   (copied from `config.example.php`, not left missing). cPanel → Metrics → Errors shows the real
   fatal error/line if it's still unclear.
3. **Redirects to a URL with a doubled path segment (`.../public/public/login.php` style), 404.**
   `BASE_URL` mismatch - see the note on it in Sec. 4. Fix the constant, not the docroot.
4. **Cron job's own log file fails to write ("No such file or directory") before your script even
   runs.** See the multi-home-partition note in Sec. 7 - match every path in the command to the same
   `/home` vs `/home1` prefix (or just use `~`).
