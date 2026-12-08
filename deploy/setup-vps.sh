#!/usr/bin/env bash
set -euo pipefail

# Provisioning VPS Ubuntu/Debian untuk Si-BankSampah.
# Jalankan sebagai root dari server tujuan. Contoh domain + HTTPS:
#   DOMAIN=bank-sampah.example.com CERTBOT_EMAIL=admin@example.com \
#   ENABLE_CERTBOT=1 ENABLE_QUEUE_WORKER=1 bash deploy/setup-vps.sh

APP_DIR="${APP_DIR:-/var/www/bank-sampah}"
REPO_URL="${REPO_URL:-https://github.com/Eunnaaa/bank-sampah.git}"
DB_NAME="${DB_NAME:-bank_sampah}"
DB_USER="${DB_USER:-bank_sampah_user}"
DB_PASS="${DB_PASS:-}"
DOMAIN="${DOMAIN:-}"
CERTBOT_EMAIL="${CERTBOT_EMAIL:-}"
ENABLE_CERTBOT="${ENABLE_CERTBOT:-0}"
ENABLE_QUEUE_WORKER="${ENABLE_QUEUE_WORKER:-1}"
APP_URL="${APP_URL:-}"
TRUSTED_PROXIES_VALUE="${TRUSTED_PROXIES:-}"
FONNTE_TOKEN_VALUE="${FONNTE_TOKEN:-}"

if [[ "$(id -u)" -ne 0 ]]; then
  echo "Harap jalankan sebagai root." >&2
  exit 1
fi

if [[ ! "${DB_NAME}" =~ ^[A-Za-z_][A-Za-z0-9_]*$ || ! "${DB_USER}" =~ ^[A-Za-z_][A-Za-z0-9_]*$ ]]; then
  echo "DB_NAME dan DB_USER hanya boleh berisi huruf, angka, dan underscore." >&2
  exit 1
fi

if [[ -n "${DOMAIN}" ]]; then
  DOMAIN="${DOMAIN,,}"
  if [[ ! "${DOMAIN}" =~ ^[a-z0-9][a-z0-9.-]*[a-z0-9]$ ]]; then
    echo "DOMAIN tidak valid. Isi nama domain saja, tanpa https:// atau path." >&2
    exit 1
  fi
fi

if [[ -z "${APP_URL}" ]]; then
  if [[ -n "${DOMAIN}" ]]; then
    if [[ "${ENABLE_CERTBOT}" == "1" ]]; then
      APP_URL="https://${DOMAIN}"
    else
      APP_URL="http://${DOMAIN}"
    fi
  else
    cat >&2 <<'EOF'
APP_URL atau DOMAIN wajib diisi karena VPS NAT tidak dapat menebak URL publiknya sendiri.

Contoh domain + HTTPS:
  DOMAIN=bank-sampah.example.com CERTBOT_EMAIL=admin@example.com ENABLE_CERTBOT=1 ENABLE_QUEUE_WORKER=1 bash deploy/setup-vps.sh

Contoh HTTP lewat port forwarding:
  APP_URL=http://konek.simulasivps.com:PORT_PUBLIK ENABLE_QUEUE_WORKER=1 bash deploy/setup-vps.sh
EOF
    exit 1
  fi
fi

if [[ "${ENABLE_CERTBOT}" == "1" && -z "${DOMAIN}" ]]; then
  echo "ENABLE_CERTBOT=1 memerlukan DOMAIN." >&2
  exit 1
fi

if [[ ! "${APP_URL}" =~ ^https?://[A-Za-z0-9.-]+(:[0-9]+)?$ ]]; then
  echo "APP_URL harus berupa origin lengkap tanpa path, misalnya https://bank-sampah.example.com." >&2
  exit 1
fi

SESSION_SECURE="false"
[[ "${APP_URL}" == https://* ]] && SESSION_SECURE="true"

QUEUE_CONNECTION="sync"
[[ "${ENABLE_QUEUE_WORKER}" == "1" ]] && QUEUE_CONNECTION="database"

set_env() {
  local key="$1"
  local value="$2"
  local escaped
  escaped="$(printf '%s' "${value}" | sed -e 's/\\/\\\\/g' -e 's/|/\\|/g' -e 's/&/\\&/g')"

  if grep -qE "^${key}=" .env; then
    sed -i "s|^${key}=.*|${key}=${escaped}|" .env
  elif grep -qE "^# ?${key}=" .env; then
    sed -i "s|^# ?${key}=.*|${key}=${escaped}|" .env
  else
    printf '%s=%s\n' "${key}" "${value}" >> .env
  fi
}

sql_literal() {
  printf '%s' "$1" | sed "s/'/''/g"
}

export DEBIAN_FRONTEND=noninteractive
. /etc/os-release

echo "==> [1/8] Update paket & pasang utilitas dasar..."
apt-get update -y
apt-get install -y ca-certificates curl git unzip gnupg lsb-release supervisor cron nginx ufw postgresql postgresql-contrib acl openssl

echo "==> [2/8] Memasang PHP 8.3+ & ekstensi Laravel + PostgreSQL..."
if [[ "${ID}" == "ubuntu" ]]; then
  apt-get install -y software-properties-common
  add-apt-repository -y ppa:ondrej/php
  apt-get update -y
elif [[ "${ID}" == "debian" ]]; then
  curl -fsSL https://packages.sury.org/php/apt.gpg -o /etc/apt/trusted.gpg.d/sury-php.gpg
  echo "deb https://packages.sury.org/php/ ${VERSION_CODENAME} main" > /etc/apt/sources.list.d/sury-php.list
  apt-get update -y
fi

PHP_VER=""
for v in 8.5 8.4 8.3; do
  if apt-cache show "php${v}-fpm" >/dev/null 2>&1; then
    PHP_VER="${v}"
    break
  fi
done
if [[ -z "${PHP_VER}" ]]; then
  echo "Paket PHP 8.3+ tidak ditemukan pada repositori APT." >&2
  exit 1
fi
echo "Menggunakan PHP ${PHP_VER}"

PHP_PACKAGES=(
  "php${PHP_VER}-fpm"
  "php${PHP_VER}-cli"
  "php${PHP_VER}-pgsql"
  "php${PHP_VER}-mbstring"
  "php${PHP_VER}-xml"
  "php${PHP_VER}-curl"
  "php${PHP_VER}-zip"
  "php${PHP_VER}-bcmath"
  "php${PHP_VER}-intl"
  "php${PHP_VER}-gd"
)
if apt-cache show "php${PHP_VER}-opcache" >/dev/null 2>&1; then
  PHP_PACKAGES+=("php${PHP_VER}-opcache")
fi
apt-get install -y "${PHP_PACKAGES[@]}"

echo "==> [3/8] Memasang Composer 2..."
if ! command -v composer >/dev/null 2>&1; then
  EXPECTED_CHECKSUM="$(curl -fsSL https://composer.github.io/installer.sig)"
  php -r "copy('https://getcomposer.org/installer', '/tmp/composer-setup.php');"
  ACTUAL_CHECKSUM="$(php -r "echo hash_file('sha384', '/tmp/composer-setup.php');")"
  if [[ "${EXPECTED_CHECKSUM}" != "${ACTUAL_CHECKSUM}" ]]; then
    rm -f /tmp/composer-setup.php
    echo "Checksum installer Composer tidak cocok!" >&2
    exit 1
  fi
  php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
  rm -f /tmp/composer-setup.php
fi

echo "==> [4/8] Menyiapkan database PostgreSQL (${DB_NAME}) & tuning hemat RAM..."
for pgconf_dir in /etc/postgresql/*/main/conf.d; do
  if [[ -d "${pgconf_dir}" ]]; then
    cat > "${pgconf_dir}/99-low-ram.conf" <<'EOF'
shared_buffers = 64MB
effective_cache_size = 192MB
work_mem = 2MB
maintenance_work_mem = 32MB
max_connections = 25
random_page_cost = 1.1
wal_buffers = 2MB
checkpoint_completion_target = 0.9
temp_file_limit = 256MB
EOF
  fi
done
systemctl enable --now postgresql
systemctl restart postgresql

# Pada rerun, pertahankan password database yang sudah tersimpan di .env.
# Password hanya dibuat baru untuk instalasi awal atau jika operator mengisi DB_PASS secara eksplisit.
if [[ -z "${DB_PASS}" ]]; then
  EXISTING_DB_PASS=""
  if [[ -f "${APP_DIR}/.env" ]]; then
    EXISTING_DB_PASS="$(sed -nE 's/^DB_PASSWORD=//p' "${APP_DIR}/.env" | tail -1 | tr -d '\r' | sed -e 's/^"//' -e 's/"$//' -e "s/^'//" -e "s/'$//")"
  fi
  DB_PASS="${EXISTING_DB_PASS:-$(openssl rand -hex 20)}"
fi

DB_PASS_SQL="$(sql_literal "${DB_PASS}")"
if ! su - postgres -c "psql -tAc \"SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'\"" | grep -q 1; then
  printf '%s\n' "CREATE USER ${DB_USER} WITH PASSWORD '${DB_PASS_SQL}';" | su - postgres -c psql >/dev/null
else
  printf '%s\n' "ALTER USER ${DB_USER} WITH PASSWORD '${DB_PASS_SQL}';" | su - postgres -c psql >/dev/null
fi
if ! su - postgres -c "psql -tAc \"SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'\"" | grep -q 1; then
  su - postgres -c "createdb -O '${DB_USER}' '${DB_NAME}'"
fi

echo "==> [5/8] Clone & pasang aplikasi Si-BankSampah di ${APP_DIR}..."
mkdir -p "$(dirname "${APP_DIR}")"
if [[ ! -d "${APP_DIR}/.git" ]]; then
  git clone "${REPO_URL}" "${APP_DIR}"
fi
cd "${APP_DIR}"

if [[ ! -f .env ]]; then
  cp deploy/.env.production.example .env
fi
set_env APP_URL "${APP_URL}"
set_env DB_DATABASE "${DB_NAME}"
set_env DB_USERNAME "${DB_USER}"
set_env DB_PASSWORD "${DB_PASS}"
set_env SESSION_SECURE_COOKIE "${SESSION_SECURE}"
set_env QUEUE_CONNECTION "${QUEUE_CONNECTION}"
if [[ -n "${TRUSTED_PROXIES_VALUE}" ]]; then
  set_env TRUSTED_PROXIES "${TRUSTED_PROXIES_VALUE}"
fi
if [[ -n "${FONNTE_TOKEN_VALUE}" ]]; then
  set_env FONNTE_TOKEN "${FONNTE_TOKEN_VALUE}"
fi
chown root:www-data .env
chmod 640 .env

COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --optimize-autoloader --classmap-authoritative --no-interaction
php artisan key:ensure --no-interaction
php artisan migrate --force --no-interaction
php artisan storage:link --no-interaction || true
php artisan optimize --no-interaction

chown -R www-data:www-data "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache"
chmod -R u+rwX,g+rwX,o-rwx "${APP_DIR}/storage" "${APP_DIR}/bootstrap/cache"

echo "==> [6/8] Mengonfigurasi PHP-FPM, Nginx, Supervisor, & Cron Scheduler..."
POOL_DIR="/etc/php/${PHP_VER}/fpm/pool.d"
if [[ -f "${POOL_DIR}/www.conf" && ! -f "${POOL_DIR}/www.conf.disabled-by-bank-sampah" ]]; then
  mv "${POOL_DIR}/www.conf" "${POOL_DIR}/www.conf.disabled-by-bank-sampah"
fi
cat > "/etc/php/${PHP_VER}/fpm/conf.d/99-bank-sampah-perf.ini" <<'EOF'
expose_php = Off
memory_limit = 128M
upload_max_filesize = 8M
post_max_size = 10M
realpath_cache_size = 4096K
realpath_cache_ttl = 600
opcache.enable = 1
opcache.memory_consumption = 64
opcache.interned_strings_buffer = 8
opcache.max_accelerated_files = 8000
opcache.validate_timestamps = 1
opcache.revalidate_freq = 60
opcache.enable_file_override = 1
opcache.jit = disable
opcache.jit_buffer_size = 0
EOF

cat > "${POOL_DIR}/zz-bank-sampah.conf" <<EOF
[bank-sampah]
user = www-data
group = www-data
listen = /run/php/php-fpm-bank-sampah.sock
listen.owner = www-data
listen.group = www-data
listen.mode = 0660
pm = ondemand
pm.max_children = 4
pm.process_idle_timeout = 120s
pm.max_requests = 500
request_terminate_timeout = 60s
catch_workers_output = yes
php_admin_value[error_log] = /var/log/php${PHP_VER}-fpm-bank-sampah.log
php_admin_flag[log_errors] = on
EOF
"php-fpm${PHP_VER}" -t
systemctl enable --now "php${PHP_VER}-fpm"
systemctl restart "php${PHP_VER}-fpm"

cp "${APP_DIR}/deploy/nginx.conf" /etc/nginx/sites-available/bank-sampah
if [[ -n "${DOMAIN}" ]]; then
  sed -i "s|server_name _;|server_name ${DOMAIN};|" /etc/nginx/sites-available/bank-sampah
fi
ln -sf /etc/nginx/sites-available/bank-sampah /etc/nginx/sites-enabled/bank-sampah
rm -f /etc/nginx/sites-enabled/default
nginx -t
systemctl enable --now nginx
systemctl restart nginx

if [[ "${ENABLE_QUEUE_WORKER}" == "1" ]]; then
  cp "${APP_DIR}/deploy/supervisor-worker.conf" /etc/supervisor/conf.d/bank-sampah-worker.conf
  systemctl enable --now supervisor
  supervisorctl reread
  supervisorctl update
  supervisorctl start bank-sampah-worker:* || supervisorctl restart bank-sampah-worker:*
else
  rm -f /etc/supervisor/conf.d/bank-sampah-worker.conf
  systemctl disable --now supervisor >/dev/null 2>&1 || true
  echo "Supervisor worker dimatikan (ENABLE_QUEUE_WORKER=0); pastikan QUEUE_CONNECTION=sync di .env."
fi

# Hemat RAM: nonaktifkan postfix (MAIL_MAILER=log) dan batasi journald ke 16M
systemctl disable --now postfix postfix@- >/dev/null 2>&1 || true
mkdir -p /etc/systemd/journald.conf.d
cat > /etc/systemd/journald.conf.d/99-low-ram.conf <<'EOF'
[Journal]
SystemMaxUse=16M
RuntimeMaxUse=8M
EOF
systemctl restart systemd-journald >/dev/null 2>&1 || true

cat > /etc/cron.d/bank-sampah-scheduler <<EOF
* * * * * www-data /usr/bin/php ${APP_DIR}/artisan schedule:run >> /dev/null 2>&1
EOF
chmod 644 /etc/cron.d/bank-sampah-scheduler

cat > /etc/cron.d/bank-sampah-backup <<EOF
17 2 * * * root /usr/bin/env bash ${APP_DIR}/deploy/backup-production.sh >> /var/log/bank-sampah-backup.log 2>&1
EOF
chmod 644 /etc/cron.d/bank-sampah-backup

apt-get clean
rm -rf /var/lib/apt/lists/*

echo "==> [7/8] Mengatur firewall UFW dasar (SSH, HTTP, HTTPS)..."
ufw allow 22/tcp >/dev/null 2>&1 || true
ufw allow 80/tcp >/dev/null 2>&1 || true
ufw allow 443/tcp >/dev/null 2>&1 || true
ufw --force enable >/dev/null 2>&1 || true

if [[ "${ENABLE_CERTBOT}" == "1" ]]; then
  echo "==> [8/8] Memasang sertifikat HTTPS Let's Encrypt untuk ${DOMAIN}..."
  echo "Pastikan DNS/reverse proxy provider sudah meneruskan http://${DOMAIN} ke port 80 VPS ini."
  apt-get update -y
  apt-get install -y certbot python3-certbot-nginx

  CERTBOT_ARGS=(--nginx -d "${DOMAIN}" --redirect --non-interactive --agree-tos)
  if [[ -n "${CERTBOT_EMAIL}" ]]; then
    CERTBOT_ARGS+=(--email "${CERTBOT_EMAIL}")
  else
    CERTBOT_ARGS+=(--register-unsafely-without-email)
  fi

  if ! certbot "${CERTBOT_ARGS[@]}"; then
    cat >&2 <<EOF
Certbot gagal memasang sertifikat untuk ${DOMAIN}.
Periksa DNS domain dan port forwarding/reverse proxy HTTP port 80 ke VPS ini, lalu jalankan ulang:
  certbot --nginx -d ${DOMAIN} --redirect
EOF
    exit 1
  fi
else
  echo "==> [8/8] Certbot dilewati (ENABLE_CERTBOT=0)."
fi

echo ""
echo "================================================================"
echo " Setup Si-BankSampah selesai!"
echo " URL Aplikasi : ${APP_URL}"
echo " Direktori    : ${APP_DIR}"
echo " Database     : ${DB_NAME} (user: ${DB_USER})"
echo " Queue worker : $([[ "${ENABLE_QUEUE_WORKER}" == "1" ]] && echo aktif || echo nonaktif)"
echo ""
echo " Langkah lanjut:"
echo "   1. Buat akun pengurus pertama (interaktif):"
echo "      cd ${APP_DIR} && php artisan bank-sampah:init"
echo "   2. Jika memakai reverse proxy, isi TRUSTED_PROXIES dengan IP/CIDR proxy di ${APP_DIR}/.env"
echo "      lalu jalankan: php artisan optimize"
echo "   3. Verifikasi produksi:"
echo "      bash ${APP_DIR}/deploy/verify-production.sh"
echo "================================================================"
