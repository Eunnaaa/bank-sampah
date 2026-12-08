#!/usr/bin/env bash
set -euo pipefail

# Pembaruan produksi Si-BankSampah dengan maintenance mode dan rollback-aware fail-fast.
APP_DIR="${APP_DIR:-/var/www/bank-sampah}"
cd "${APP_DIR}"

if [[ ! -f .env ]]; then
  echo "File .env tidak ditemukan di ${APP_DIR}." >&2
  exit 1
fi

# Nginx VPS hanya listen port 80 — TLS berakhir di reverse proxy depan NAT — sehingga
# satu-satunya probe yang berarti dari dalam VPS adalah HTTP localhost. Verifikasi
# rantai HTTPS publik dilakukan dari luar (misal curl https://domain/up).
local_up_status() {
  curl -sS -o /dev/null -w '%{http_code}' --max-time 15 http://127.0.0.1/up || true
}

echo "==> [1/7] Masuk mode maintenance..."
php artisan down --retry=30

cleanup() {
  php artisan up >/dev/null 2>&1 || true
}
trap cleanup EXIT

echo "==> [2/7] Menarik pembaruan kode dari Git..."
git pull --ff-only

echo "==> [3/7] Memasang dependensi Composer produksi..."
COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction

echo "==> [4/7] Membersihkan cache lama & menjalankan migrasi..."
php artisan optimize:clear --no-interaction
php artisan migrate --force --no-interaction

echo "==> [5/7] Membangun ulang cache optimasi Laravel..."
php artisan optimize --no-interaction
php artisan queue:restart >/dev/null 2>&1 || true

echo "==> [6/7] Memperbaiki hak akses env/storage/cache & reload PHP-FPM..."
chown root:www-data .env
chmod 640 .env
chown -R www-data:www-data "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache"
chmod -R u+rwX,g+rwX,o-rwx "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache"
PHP_FPM_SERVICE="$(systemctl list-unit-files --no-legend 'php*-fpm.service' 2>/dev/null | awk 'NR==1 {print $1}')"
if [[ -n "${PHP_FPM_SERVICE}" ]]; then
  systemctl reload "${PHP_FPM_SERVICE}" >/dev/null 2>&1 || true
fi

echo "==> [7/7] Menonaktifkan mode maintenance & cek kesehatan /up..."
php artisan up
trap - EXIT

STATUS="$(local_up_status)"
if [[ "${STATUS}" == "200" ]]; then
  echo "Aplikasi merespons /up dengan HTTP ${STATUS}."
else
  echo "Health check /up gagal atau tidak sehat (HTTP '${STATUS}'). Periksa Nginx/PHP-FPM." >&2
  exit 1
fi
