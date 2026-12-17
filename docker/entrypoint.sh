#!/bin/sh
set -eu
PORT="${PORT:-10000}"
case "$PORT" in ''|*[!0-9]*) echo "PORT must be a numeric TCP port." >&2; exit 1;; esac
if [ "$PORT" -lt 1 ] || [ "$PORT" -gt 65535 ]; then echo "PORT is outside the valid range." >&2; exit 1; fi
export PORT
php /var/www/html/docker/prepare.php

case "${SEED_SAMPLE_DATA:-false}" in
    [Tt][Rr][Uu][Ee]|'('[Tt][Rr][Uu][Ee]')')
        (
            echo 'Starting optional fictional sample data in the background.' >&2
            if php /var/www/html/artisan medcare:seed-sample-data --force --no-interaction; then
                echo 'Fictional sample data ready.' >&2
            else
                echo 'Optional sample data failed. Review the sample-data diagnostics above.' >&2
            fi
        ) </dev/null &
        ;;
esac

exec apache2-foreground
