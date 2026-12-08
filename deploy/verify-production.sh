#!/usr/bin/env bash
set -euo pipefail

# Verifikasi pasca-deployment. Tidak mengubah konfigurasi server.
APP_DIR="${APP_DIR:-/var/www/bank-sampah}"
cd "${APP_DIR}"

FAILURES=0
WARNINGS=0

pass() { echo "  [OK]   $1"; }
warn() { echo "  [WARN] $1"; WARNINGS=$((WARNINGS + 1)); }
fail() { echo "  [FAIL] $1"; FAILURES=$((FAILURES + 1)); }

env_value() {
  local key="$1"
  sed -nE "s/^${key}=//p" .env 2>/dev/null | tail -1 | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//"
}

service_active() {
  local service="$1"
  if systemctl is-active --quiet "${service}" 2>/dev/null; then
    pass "service ${service} aktif"
  else
    fail "service ${service} tidak aktif"
  fi
}

local_up_status() {
  local app_url="${APP_URL%/}"

  if [[ "${app_url}" =~ ^https://([^/:]+)(:([0-9]+))?$ ]]; then
    local host="${BASH_REMATCH[1]}"
    local port="${BASH_REMATCH[3]:-443}"
    curl -skS -o /dev/null -w '%{http_code}' --max-time 15 \
      --resolve "${host}:${port}:127.0.0.1" \
      "https://${host}:${port}/up" || true
  else
    curl -sS -o /dev/null -w '%{http_code}' --max-time 10 http://127.0.0.1/up || true
  fi
}

echo "==> Verifikasi file dan environment aplikasi"
if [[ -f .env ]]; then
  pass ".env ditemukan"
else
  fail ".env tidak ditemukan"
fi

APP_ENV="$(env_value APP_ENV)"
APP_DEBUG="$(env_value APP_DEBUG)"
APP_KEY="$(env_value APP_KEY)"
APP_URL="$(env_value APP_URL)"
SESSION_SECURE="$(env_value SESSION_SECURE_COOKIE)"
QUEUE_CONNECTION="$(env_value QUEUE_CONNECTION)"

[[ "${APP_ENV}" == "production" ]] && pass "APP_ENV=production" || fail "APP_ENV bukan production ('${APP_ENV}')"
[[ "${APP_DEBUG}" == "false" ]] && pass "APP_DEBUG=false" || fail "APP_DEBUG harus false ('${APP_DEBUG}')"
[[ -n "${APP_KEY}" ]] && pass "APP_KEY terisi" || fail "APP_KEY kosong"
[[ "${APP_URL}" =~ ^https?:// ]] && pass "APP_URL valid (${APP_URL})" || fail "APP_URL tidak valid/kosong ('${APP_URL}')"

if [[ "${APP_URL}" == https://* ]]; then
  [[ "${SESSION_SECURE}" == "true" ]] && pass "SESSION_SECURE_COOKIE=true" || fail "SESSION_SECURE_COOKIE harus true untuk HTTPS"
fi

echo "==> Verifikasi service sistem"
service_active nginx
service_active postgresql
service_active cron

PHP_FPM_SERVICE="$(systemctl list-unit-files --no-legend 'php*-fpm.service' 2>/dev/null | awk 'NR==1 {print $1}')"
if [[ -n "${PHP_FPM_SERVICE}" ]]; then
  service_active "${PHP_FPM_SERVICE}"
else
  fail "service PHP-FPM tidak ditemukan"
fi

echo "==> Verifikasi konfigurasi Nginx/PHP-FPM"
if nginx -t >/dev/null 2>&1; then
  pass "konfigurasi nginx valid"
else
  fail "nginx -t gagal"
fi

PHP_VER="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;' 2>/dev/null || true)"
if [[ -n "${PHP_VER}" ]] && command -v "php-fpm${PHP_VER}" >/dev/null 2>&1 && "php-fpm${PHP_VER}" -t >/dev/null 2>&1; then
  pass "konfigurasi php-fpm valid"
else
  warn "validasi php-fpm tidak dapat dijalankan"
fi

echo "==> Verifikasi database dan migrasi"
MIGRATE_STATUS_FILE="$(mktemp)"
if php artisan migrate:status --no-interaction >"${MIGRATE_STATUS_FILE}" 2>/dev/null; then
  if grep -qiE '\bPending\b' "${MIGRATE_STATUS_FILE}"; then
    fail "masih ada migrasi Pending"
  else
    pass "semua migrasi sudah dijalankan"
  fi
else
  fail "php artisan migrate:status gagal; cek koneksi database"
fi
rm -f "${MIGRATE_STATUS_FILE}"

echo "==> Verifikasi permission storage"
for dir in storage bootstrap/cache; do
  if [[ "$(id -u)" -eq 0 ]] && command -v runuser >/dev/null 2>&1; then
    if runuser -u www-data -- test -w "${APP_DIR}/${dir}"; then
      pass "${dir} dapat ditulis www-data"
    else
      fail "${dir} tidak dapat ditulis www-data"
    fi
  elif [[ -w "${APP_DIR}/${dir}" ]]; then
    pass "${dir} dapat ditulis user saat ini"
  else
    warn "tidak dapat memastikan permission ${dir} sebagai www-data"
  fi
done

echo "==> Verifikasi scheduler dan queue"
if [[ -f /etc/cron.d/bank-sampah-scheduler ]]; then
  pass "cron scheduler Laravel terpasang"
else
  fail "cron scheduler Laravel tidak ditemukan"
fi

if [[ -f /etc/cron.d/bank-sampah-backup ]]; then
  pass "cron backup harian terpasang"
else
  fail "cron backup harian tidak ditemukan"
fi

if [[ "${APP_URL}" == https://* ]] && command -v certbot >/dev/null 2>&1; then
  if systemctl list-timers --no-legend 2>/dev/null | grep -q 'certbot.timer'; then
    pass "timer renewal certbot aktif"
  else
    warn "timer renewal certbot tidak terdeteksi"
  fi
fi

if [[ "${QUEUE_CONNECTION}" == "database" ]]; then
  if [[ -f /etc/supervisor/conf.d/bank-sampah-worker.conf ]]; then
    pass "konfigurasi supervisor worker ditemukan"
  else
    fail "konfigurasi supervisor worker tidak ditemukan"
  fi
  if supervisorctl status bank-sampah-worker:* 2>/dev/null | grep -q RUNNING; then
    pass "queue worker RUNNING"
  else
    fail "queue worker tidak RUNNING"
  fi
else
  warn "QUEUE_CONNECTION=${QUEUE_CONNECTION:-kosong}; worker database tidak wajib aktif"
fi

echo "==> Verifikasi HTTP lokal dan publik"
LOCAL_STATUS="$(local_up_status)"
if [[ "${LOCAL_STATUS}" == "200" ]]; then
  pass "health check lokal /up merespons HTTP ${LOCAL_STATUS}"
else
  fail "health check lokal /up tidak sehat (HTTP '${LOCAL_STATUS}')"
fi

if [[ "${APP_URL}" =~ ^https?:// ]]; then
  PUBLIC_STATUS="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "${APP_URL%/}/up" || true)"
  if [[ "${PUBLIC_STATUS}" =~ ^2 ]]; then
    pass "${APP_URL%/}/up merespons HTTP ${PUBLIC_STATUS}"
  else
    warn "URL publik belum merespons 2xx dari VPS ini (HTTP '${PUBLIC_STATUS}'). Pada NAT, ini bisa disebabkan hairpin NAT; uji juga dari luar server."
  fi
fi

echo ""
echo "Ringkasan: ${FAILURES} gagal, ${WARNINGS} peringatan."
if [[ "${FAILURES}" -gt 0 ]]; then
  exit 1
fi
