#!/bin/bash
# Puts an encrypted backup (from tools/db-backup.sh) back, on Windows. In Git Bash:
#
#   bash tools/db-restore.sh crms-2026-12-03_210000.sql.gz.enc
#
# The file must be in C:\xampp\crms-backups, and C:\mysql\keys\backup-passphrase.txt
# must be the passphrase it was made with. Every table in the backup replaces
# the one in the database: make a backup of the current state first.
# Restored tables are encrypted on disk like every other (the database's
# default, set when the tables were first encrypted).
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
keys="${CRMS_KEYS_DIR:-/c/mysql/keys}"
backups="${CRMS_BACKUP_DIR:-/c/xampp/crms-backups}"
mysql_bin="${CRMS_MYSQL_BIN:-/c/mysql/bin}"
passphrase_file="$keys/backup-passphrase.txt"
# OpenSSL on Windows reads "file:" paths as Windows paths (C:/mysql/...).
command -v cygpath >/dev/null && passphrase_file=$(cygpath -m "$passphrase_file")

env_value() {
    sed -n "s/^$1=//p" "$root/.env" | tail -n 1 | tr -d '\r' | sed 's/^"\(.*\)"$/\1/'
}

name="${1:-}"
if [ -z "$name" ]; then
    echo "restore: give the backup's file name, e.g. crms-2026-12-03_210000.sql.gz.enc" >&2
    ls -1 "$backups"/*.sql.gz.enc 2>/dev/null | xargs -r -n1 basename >&2 || true
    exit 1
fi
file="$backups/$(basename "$name")"
[ -f "$file" ] || { echo "restore: $file not found" >&2; exit 1; }

if [ -f "$file.sha256" ]; then
    (cd "$backups" && sha256sum -c --quiet "$(basename "$file").sha256") \
        || { echo "restore: $name was changed or damaged since it was made" >&2; exit 1; }
fi

database=$(env_value DB_DATABASE)
user=$(env_value DB_USERNAME)
export MYSQL_PWD="$(env_value DB_PASSWORD)"

openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:$passphrase_file" -in "$file" \
    | gunzip \
    | "$mysql_bin/mysql" -h 127.0.0.1 -u "$user" "$database"

echo "restore: $name restored into $database"
