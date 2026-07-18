# Backup and Disaster Recovery

**Status:** Phase 10 (NFR-REL-03). Backup script + restore procedure below are tested.
**Scope:** the `ims_db` MySQL/MariaDB database (schema + data). Application code is recovered from
source control / the deploy artifact; only the database needs backup.

---

## 1. Taking a backup

```
php database/backup.php [--keep=N] [--mysqldump=/path/to/mysqldump]
```

- Writes a timestamped dump to `database/backups/ims_db_backup_YYYYMMDD_HHMMSS.sql`.
- Uses `--single-transaction` (a consistent snapshot without locking the tables), plus `--routines`
  and `--triggers`.
- Reads DB credentials from `config/config.php`. The password is passed to `mysqldump` via the
  `MYSQL_PWD` environment variable, never on the command line (which is visible in process listings).
- Rotates: keeps the newest `--keep` dumps (default 14), deletes older ones.
- Aborts (non-zero exit, no file left behind) if `mysqldump` fails or the dump is suspiciously small.

### Schedule it

Run daily via cron / Windows Task Scheduler. Example (Task Scheduler action):

```
Program:   C:\xampp\php\php.exe
Arguments: C:\xampp\htdocs\ims\database\backup.php --keep=14
```

Store copies **off the server** as well (object storage / another host). A backup that only lives on
the same disk as the database does not survive a disk or host loss.

---

## 2. Restoring (disaster recovery)

The restore is a plain SQL import. **Practise it on a scratch database first** so the real recovery is
not the first time you run it.

1. Pick the dump to restore (newest good one):
   ```
   ls -t database/backups/*.sql | head
   ```
2. (Optional but recommended) snapshot the current broken DB first, in case you need to compare:
   ```
   php database/backup.php --keep=99
   ```
3. Recreate the schema container and import:
   ```
   mysql -u root -p -e "DROP DATABASE IF EXISTS ims_db; CREATE DATABASE ims_db CHARACTER SET utf8mb4;"
   mysql -u root -p ims_db < database/backups/ims_db_backup_YYYYMMDD_HHMMSS.sql
   ```
   On XAMPP Windows (Git Bash): `/c/xampp/mysql/bin/mysql.exe -uroot ims_db < <dumpfile>`.
4. Verify the restore:
   ```
   php database/migrate.php --status         # every migration should read [applied]
   php database/tests/integrity_scenarios.php # ledger integrity gate, expect all green
   ```
5. Confirm the app: load `/health.php` (expects `{"status":"ok", ...}`) and log in.

### Verified restore drill (recommended cadence: monthly)

Restore the latest dump into a throwaway database and run the integrity gate against it, to prove the
backups are actually recoverable (a backup you have never restored is not a backup):

```
mysql -u root -p -e "CREATE DATABASE ims_db_restore_test CHARACTER SET utf8mb4;"
mysql -u root -p ims_db_restore_test < <latest_dump>.sql
# point a scratch config at ims_db_restore_test, run the gate, then:
mysql -u root -p -e "DROP DATABASE ims_db_restore_test;"
```

---

## 3. What is and is not covered

- **Covered:** all tenant data, schema, migrations table, routines, triggers.
- **Not in the DB (recover separately):** application code, `config/config.php` (secrets, gitignored),
  uploaded images under `public/` (back these up with the file system), and the built front-end asset
  `public/assets/vendor/app.css` (regenerate with `npm run build:css`).
- **Secrets** (`config/config.php`, Paystack + SMTP keys) live only in config/env and are never in a DB
  dump. Keep a secure, separate copy.

---

## 4. Related reliability pieces (Phase 10)

- Missed-webhook payment recovery: `php database/run_jobs.php --reconcile` (see the payment sweep).
- Health check for monitors: `GET /health.php` (200 healthy, 503 degraded).
- Async email + notification digests: `php database/run_jobs.php --notify`.
