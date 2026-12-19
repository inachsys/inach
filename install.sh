#!/usr/bin/env bash
set -euo pipefail

cd "$(dirname "$0")"

echo "[1/4] Installing required PHP extensions and MariaDB..."
if command -v apt-get >/dev/null 2>&1; then
  sudo apt-get update -qq
  sudo apt-get install -y php-cli php-mysql php-gd php-xml php-mbstring mariadb-server
else
  echo "[error] apt-get not found. Install php-mysql, php-gd, php-xml, php-mbstring, and mariadb-server manually."
  exit 1
fi

echo "[2/4] Starting MariaDB and creating database/user..."
sudo service mariadb start || sudo systemctl start mariadb || true

DB_NAME="lynxchan"
DB_USER="lynxchan"
DB_PASS="$(openssl rand -hex 16)"

sudo mysql <<SQL
CREATE DATABASE IF NOT EXISTS \`${DB_NAME}\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER IF NOT EXISTS '${DB_USER}'@'127.0.0.1' IDENTIFIED BY '${DB_PASS}';
CREATE USER IF NOT EXISTS '${DB_USER}'@'localhost' IDENTIFIED BY '${DB_PASS}';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'127.0.0.1';
GRANT ALL PRIVILEGES ON \`${DB_NAME}\`.* TO '${DB_USER}'@'localhost';
FLUSH PRIVILEGES;
SQL

echo "[3/4] Writing .env..."
if [ ! -f .env ]; then
  cp .env.example .env
fi
sed -i "s|^DB_DSN=.*|DB_DSN=mysql:host=127.0.0.1;port=3306;dbname=${DB_NAME};charset=utf8mb4|" .env
sed -i "s|^DB_USER=.*|DB_USER=${DB_USER}|" .env
sed -i "s|^DB_PASS=.*|DB_PASS=${DB_PASS}|" .env

echo "[4/4] Running php bin/setup.php..."
php bin/setup.php

echo ""
echo "Ready! Start the server with:"
echo "  php -S 127.0.0.1:8080 router.php"
