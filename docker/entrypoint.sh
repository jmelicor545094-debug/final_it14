#!/bin/sh
set -eu
PORT="${PORT:-10000}"
case "$PORT" in ''|*[!0-9]*) echo "PORT must be a numeric TCP port." >&2; exit 1;; esac
if [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then echo "PORT is outside the valid range." >&2; exit 1; fi
export PORT
php /var/www/html/docker/prepare.php
exec apache2-foreground
