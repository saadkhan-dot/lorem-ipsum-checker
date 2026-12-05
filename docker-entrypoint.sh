#!/usr/bin/env bash
set -euo pipefail

PORT="${PORT:-8080}"
APP_DATA_DIR="${APP_DATA_DIR:-/data}"

# Configure Apache to listen on the runtime PORT environment variable
sed -ri "s/Listen [0-9]+/Listen ${PORT}/g" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \*:[0-9]+>/<VirtualHost *:${PORT}>/g" /etc/apache2/sites-available/000-default.conf

# Ensure persistent volume subdirectories exist and are writable by www-data
mkdir -p "${APP_DATA_DIR}/projects" "${APP_DATA_DIR}/logs" "${APP_DATA_DIR}/sitemaps" "${APP_DATA_DIR}/locks"
chown -R www-data:www-data "${APP_DATA_DIR}"
chmod 755 "${APP_DATA_DIR}" "${APP_DATA_DIR}/projects" "${APP_DATA_DIR}/logs" "${APP_DATA_DIR}/sitemaps" "${APP_DATA_DIR}/locks"

exec apache2-foreground
