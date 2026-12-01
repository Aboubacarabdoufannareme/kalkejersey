# KalkeJersey — Database Backup & Recovery

## Current state (verified 2026-11-27)

- Database: `kalkejersey_db` on local XAMPP MariaDB (`127.0.0.1`, user `root`).
- MariaDB **binary logging is OFF** (`log_bin = OFF`). Point-in-time
  recovery is NOT currently possible — only full dumps.
- General query log and slow query log are also OFF.
- Existing backups live in `C:\xampp\backups\`.
  - `kalkejersey_full_20261123_220500.sql` — pre-dates the
    `kj_custom_requests` table; do NOT restore over the live DB.
  - Timestamped dumps created by `backup_db.bat`.

## Creating a backup

Run from the project root or anywhere:

```
C:\xampp\htdocs\kalkejersey\database\backup_db.bat
```

The script:

1. Runs `mysqldump --single-transaction --routines --triggers`
   (consistent InnoDB snapshot, no table locks).
2. Writes `C:\xampp\backups\kalkejersey_full_YYYYMMDD_HHMMSS.sql`.
3. Verifies the file exists, is > 1 KB, and contains SQL content.
4. Prunes all but the newest 14 dumps — it never deletes the newest
   backup and never touches non-matching files.

Verify a backup manually at any time:

```
C:\xampp\mysql\bin\mysql.exe -u root -e "SELECT 1" kalkejersey_db   # server up
dir C:\xampp\backups\*.sql                                          # files present
findstr /b /c:"--" C:\xampp\backups\<file>.sql                      # readable header
```

A restore-test (into a SCRATCH database only — never the live one):

```
C:\xampp\mysql\bin\mysql.exe -u root -e "CREATE DATABASE kj_restore_test"
C:\xampp\mysql\bin\mysql.exe -u root kj_restore_test < C:\xampp\backups\<file>.sql
C:\xampp\mysql\bin\mysql.exe -u root -e "SELECT COUNT(*) FROM kj_restore_test.kj_orders"
C:\xampp\mysql\bin\mysql.exe -u root -e "DROP DATABASE kj_restore_test"
```

## Recommended schedule

- **Before every deployment** and before any bulk data operation.
- **Nightly** via Windows Task Scheduler:

```
schtasks /create /tn "KalkeJersey DB Backup" /tr "C:\xampp\htdocs\kalkejersey\database\backup_db.bat" /sc daily /st 02:00
```

## Binary logging (recommended, NOT yet enabled)

Binary logging would have made the 2026-11-27 accidental-delete
incident a point-in-time recovery instead of permanent loss.

To enable on XAMPP MariaDB:

1. Edit `C:\xampp\mysql\bin\my.ini` under `[mysqld]`:

   ```ini
   log_bin = mysql-bin
   binlog_format = ROW
   expire_logs_days = 7
   max_binlog_size = 100M
   ```

2. Restart MySQL from the XAMPP control panel (required — cannot be
   toggled at runtime without `SET GLOBAL`, which does not persist).

3. Verify:

   ```sql
   SHOW VARIABLES LIKE 'log_bin';        -- expect ON
   SHOW BINARY LOGS;                     -- expect mysql-bin.000001 ...
   ```

Storage implications: ROW format logs every row change; for this
low-traffic shop expect a few MB/day. `expire_logs_days = 7` caps
retention; `max_binlog_size` triggers rotation automatically.
PURGE manually if needed:

```sql
PURGE BINARY LOGS BEFORE NOW() - INTERVAL 7 DAY;
```

Caution: enabling binlog on the PRODUCTION (school) server is a
hosting-level decision — check whether the host allows it before
assuming point-in-time recovery exists there.
