#!/usr/bin/env bash
set -euo pipefail

# Backup harian database dan bukti transfer. Dijalankan sebagai root lewat cron.
APP_DIR="${APP_DIR:-/var/www/bank-sampah}"
DB_NAME="${DB_NAME:-bank_sampah}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/bank-sampah}"
RETENTION_DAYS="${RETENTION_DAYS:-14}"

if [[ ! "${RETENTION_DAYS}" =~ ^[0-9]+$ ]]; then
  echo "RETENTION_DAYS harus berupa angka bulat." >&2
  exit 1
fi

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Backup harus dijalankan sebagai root agar dapat membaca semua artefak dan menjalankan pg_dump sebagai postgres." >&2
  exit 1
fi

mkdir -p "${BACKUP_DIR}"
chmod 700 "${BACKUP_DIR}"

STAMP="$(date +%F-%H%M%S)"
DB_TMP="${BACKUP_DIR}/.db-${STAMP}.dump.tmp"
DB_FINAL="${BACKUP_DIR}/db-${STAMP}.dump"

runuser -u postgres -- pg_dump --format=custom "${DB_NAME}" > "${DB_TMP}"
mv "${DB_TMP}" "${DB_FINAL}"
chmod 600 "${DB_FINAL}"

if [[ -d "${APP_DIR}/storage/app/private/bukti-transfer" ]]; then
  PROOF_TMP="${BACKUP_DIR}/.bukti-transfer-${STAMP}.tar.gz.tmp"
  PROOF_FINAL="${BACKUP_DIR}/bukti-transfer-${STAMP}.tar.gz"
  tar -czf "${PROOF_TMP}" -C "${APP_DIR}/storage/app/private" bukti-transfer
  mv "${PROOF_TMP}" "${PROOF_FINAL}"
  chmod 600 "${PROOF_FINAL}"
fi

find "${BACKUP_DIR}" -type f \( -name 'db-*.dump' -o -name 'bukti-transfer-*.tar.gz' \) -mtime +"${RETENTION_DAYS}" -delete

echo "Backup selesai: ${DB_FINAL}"
