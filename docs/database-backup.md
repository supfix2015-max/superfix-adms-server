# Nightly database backup

`ops/backup/superfix-backup` runs on the database server at 04:00 Dubai time, outside the application and Coolify.

1. `BACKUP DATABASE ... COPY_ONLY, CHECKSUM`, then `RESTORE VERIFYONLY`. The database stays in use.
2. Adds the SQL accounts (hashed passwords), the settings of the application container (with `APP_KEY`) and the row counts.
3. Encrypts everything with AES-256. The key is made on the server at installation: `/root/.superfix-backup.key`.
4. Opens the encrypted file again and compares it.
5. Keeps the newest 14 on the server; sends it to Google Drive and compares the checksum there. Drive keeps the newest 30 and the first of each of the last 12 months.

A copy that did not reach Drive is sent by the next run. The Google permission is `drive.file`: the server sees only the files it created itself.

| Command | |
|---|---|
| `superfix-backup status` | last copies, last runs, next run |
| `superfix-backup run` | make one now |
| `superfix-backup verify` | take the newest from Drive, restore it into a throw-away SQL Server without network, check it, delete it |
| `superfix-backup link` | connect Google Drive |

Settings such as `KEEP_DRIVE=60` go into `/etc/superfix-backup.conf`.

**Without the key no copy opens, not even here.** Keep it outside the server too.

## Restore on a new server

1. Install Docker and `gnupg`. Put the key into `/root/.superfix-backup.key` and this script into `/usr/local/sbin/`.
2. Download the newest file from Drive, then `mkdir open && superfix-backup unpack FILE open`.
3. Start SQL Server with the image named in `open/about.txt`; restore `open/Att2000_V4.bak`.
4. Run `open/logins.sql`. The accounts keep their passwords and rights.
5. Give the application the values from `open/app.env`. `APP_KEY` must be the same, otherwise encrypted fields cannot be read.
6. Delete the directory `open`.
