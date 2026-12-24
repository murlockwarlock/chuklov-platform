#!/bin/bash
set -e

ensure_runtime_ownership() {
    runtime_path="$1"

    if find "$runtime_path" \( ! -user www-data -o ! -group www-data \) -print -quit | grep -q .; then
        chown -R www-data:www-data "$runtime_path"
    fi
}

runtime_paths="/app/storage/app/private
/app/storage/app/public
/app/storage/framework/cache/data
/app/storage/framework/sessions
/app/storage/framework/views
/app/storage/framework/tmp
/app/storage/framework/nginx/client
/app/storage/framework/nginx/proxy
/app/storage/framework/nginx/fastcgi
/app/storage/framework/nginx/uwsgi
/app/storage/framework/nginx/scgi
/app/storage/inertia-devtools
/app/storage/logs
/app/bootstrap/cache"

if [ -w /app/storage ] && [ -w /app/bootstrap/cache ]; then
    mkdir -p $runtime_paths

    for runtime_path in $runtime_paths; do
        ensure_runtime_ownership "$runtime_path"
    done
else
    for runtime_path in $runtime_paths; do
        if [ ! -d "$runtime_path" ]; then
            echo "CRITICAL: Runtime directory is missing or inaccessible: $runtime_path" >&2
            exit 1
        fi
    done
fi

mkdir -p -m 0700 /tmp/chuklov-runtime

export MAGICK_TEMPORARY_PATH=/tmp/chuklov-runtime
export TMPDIR=/tmp/chuklov-runtime

if [ "$#" -gt 0 ] && [ "$1" != "app-server" ]; then
    exec "$@"
fi

# Start PHP-FPM in foreground mode as background job with PID tracking
php-fpm -F &
FPM_PID=$!

# Start Nginx in foreground mode as background job with PID tracking
nginx -g 'daemon off;' -c /etc/nginx/nginx.conf &
NGINX_PID=$!

cleanup() {
    echo "Termination signal received. Draining connections..."
    kill -QUIT "$NGINX_PID" 2>/dev/null || true
    kill -QUIT "$FPM_PID" 2>/dev/null || true
    wait "$NGINX_PID" 2>/dev/null || true
    wait "$FPM_PID" 2>/dev/null || true
    exit 0
}

trap cleanup INT TERM QUIT

# Wait for either process to terminate
set +e
wait -n "$FPM_PID" "$NGINX_PID"
EXIT_STATUS=$?

echo "CRITICAL: A core web runtime process exited with status $EXIT_STATUS. Shutting down companion process." >&2
kill -TERM "$NGINX_PID" 2>/dev/null || true
kill -TERM "$FPM_PID" 2>/dev/null || true
wait "$NGINX_PID" 2>/dev/null || true
wait "$FPM_PID" 2>/dev/null || true
exit 1
