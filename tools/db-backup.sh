#!/bin/bash
# An encrypted backup of the records, on Windows (the Docker setup has its
# own: docker compose exec mysql crms-backup). Run it in Git Bash:
#
#   bash tools/db-backup.sh            -> a backup of crms
#   bash tools/db-backup.sh before-x   -> the same, with "before-x" in its name
#
# Writes C:\xampp\crms-backups\crms-<label->YYYY-MM-DD_HHMMSS.sql.gz.enc: the
# whole crms database (tables, rows, the audit log's triggers), compressed,
# then encrypted with AES-256 under the passphrase in
# C:\mysql\keys\backup-passphrase.txt. The same format as the Docker backups.
# A .sha256 file beside it shows later whether the backup was changed or damaged.
#
# Without that passphrase the backup cannot be opened, by anyone. Keep a copy
# of C:\mysql\keys somewhere other than the backups: a USB stick holding both
# is as good as an unencrypted backup.
#
# Put one back with tools/db-restore.sh.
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

if [ ! -s "$passphrase_file" ]; then
    echo "backup: missing $passphrase_file" >&2
    exit 1
fi

database=$(env_value DB_DATABASE)
user=$(env_value DB_USERNAME)
export MYSQL_PWD="$(env_value DB_PASSWORD)"

label="${1:-}"
label="${label:+${label//[^A-Za-z0-9_-]/-}-}"
stamp=$(date +%Y-%m-%d_%H%M%S)
mkdir -p "$backups"
out="$backups/${database}-${label}${stamp}.sql.gz.enc"

umask 077
"$mysql_bin/mysqldump" -h 127.0.0.1 -u "$user" \
        --single-transaction --set-gtid-purged=OFF --no-tablespaces \
        --routines --triggers --hex-blob "$database" \
    | gzip -9 \
    | openssl enc -aes-256-cbc -pbkdf2 -iter 600000 -salt -pass "file:$passphrase_file" -out "$out.part"
mv "$out.part" "$out"
(cd "$backups" && sha256sum "$(basename "$out")" > "$(basename "$out").sha256")

# Check it opens again with the passphrase before calling it a backup.
openssl enc -d -aes-256-cbc -pbkdf2 -iter 600000 -pass "file:$passphrase_file" -in "$out" \
    | gunzip | tail -n 1 | grep -q 'Dump completed' \
    || { echo "backup: $out does not read back: do not rely on it" >&2; exit 1; }

echo "backup: $out ($(du -h "$out" | cut -f1)), encrypted"
