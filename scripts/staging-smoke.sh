#!/usr/bin/env bash
set -Eeuo pipefail

repository_root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
deploy_env="${STAGING_DEPLOY_ENV:-$repository_root/.env.staging-deploy}"
mode="default"

if [[ "${1:-}" == "--deep" ]]; then
    mode="deep"
elif [[ -n "${1:-}" ]]; then
    echo "Usage: ./scripts/staging-smoke.sh [--deep]" >&2
    exit 2
fi

if [[ ! -f "$deploy_env" ]]; then
    echo "STAGING CONFIG .............. FAIL missing deployment environment" >&2
    exit 1
fi

set -a
source "$deploy_env"
set +a

: "${STAGING_HOST:?Missing STAGING_HOST}"
: "${STAGING_USER:?Missing STAGING_USER}"
: "${STAGING_SSH_KEY:?Missing STAGING_SSH_KEY}"
: "${STAGING_ROOT:?Missing STAGING_ROOT}"
: "${STAGING_PROJECT:?Missing STAGING_PROJECT}"
: "${STAGING_HEALTH_URL:?Missing STAGING_HEALTH_URL}"
: "${STAGING_SMOKE_USER_ID:?Missing STAGING_SMOKE_USER_ID}"
: "${STAGING_SMOKE_CLIENT_ID:?Missing STAGING_SMOKE_CLIENT_ID}"

if [[ ! "$STAGING_SMOKE_USER_ID" =~ ^[1-9][0-9]*$ || ! "$STAGING_SMOKE_CLIENT_ID" =~ ^[1-9][0-9]*$ ]]; then
    echo "SMOKE IDENTITY .............. FAIL IDs must be positive integers" >&2
    exit 1
fi

cd "$repository_root"
expected_revision="$(git rev-parse HEAD)"
ssh_options=(
    -o BatchMode=yes
    -o ConnectTimeout=15
    -o StrictHostKeyChecking=accept-new
    -i "$STAGING_SSH_KEY"
)
remote="${STAGING_USER}@${STAGING_HOST}"
ssh_control_directory="$(mktemp -d /tmp/chuklov-staging-ssh.XXXXXX)"
chmod 700 "$ssh_control_directory"
ssh_control_socket="$ssh_control_directory/master"
ssh_options+=(
    -o ControlMaster=auto
    -o ControlPersist=300
    -o ControlPath="$ssh_control_socket"
    -o ServerAliveInterval=30
    -o ServerAliveCountMax=3
)
compose_arguments=(
    docker compose
    --project-name "$STAGING_PROJECT"
    --env-file "$STAGING_ROOT/shared/.env"
    -f "$STAGING_ROOT/compose.yml"
    -f "$STAGING_ROOT/current/docker-compose.staging-qa.yml"
)

cleanup() {
    ssh -S "$ssh_control_socket" -O exit "$remote" </dev/null >/dev/null 2>&1 || true
    find "$ssh_control_directory" -mindepth 1 -maxdepth 1 -delete 2>/dev/null || true
    rmdir "$ssh_control_directory" 2>/dev/null || true
}
trap cleanup EXIT

ok() {
    printf '%-30s OK%s\n' "$1" "${2:+ $2}"
}

fail() {
    printf '%-30s FAIL %s\n' "$1" "$2" >&2
    exit 1
}

deployed_revision="$(ssh "${ssh_options[@]}" "$remote" cat "$STAGING_ROOT/REVISION")"
if [[ "$deployed_revision" != "$expected_revision" ]]; then
    fail 'STAGING SHA' "expected ${expected_revision:0:7}, deployed ${deployed_revision:0:7}"
fi
ok 'STAGING SHA' "${deployed_revision:0:7}"

if ! ssh "${ssh_options[@]}" "$remote" bash -s <<'REMOTE_NGINX_MEDICAL_UPLOAD' > /dev/null 2>&1
site_configuration='/etc/nginx/conf.d/chuklov-staging-tls.conf'
sudo -n test -f "$site_configuration"
sudo -n grep -Eq '^[[:space:]]*client_max_body_size[[:space:]]+72m[[:space:]]*;' "$site_configuration"
sudo -n awk '
    /^[[:space:]]*location \^~ \/portal\/medical-attachments \{/ { in_location = 1 }
    in_location && /access_log \/var\/log\/nginx\/access\.log medical_attachment_safe;/ { found = 1 }
    in_location && /^[[:space:]]*}/ { in_location = 0 }
    END { exit !found }
' "$site_configuration"
sudo -n nginx -t > /dev/null
sudo -n nginx -T 2>&1 | grep -Fq 'log_format medical_attachment_safe'
REMOTE_NGINX_MEDICAL_UPLOAD
then
    fail 'NGINX MEDICAL UPLOAD' 'host Nginx upload limit or safe access logging is not active'
fi
ok 'NGINX MEDICAL UPLOAD'

health="$(curl --noproxy '*' --fail --silent --show-error "$STAGING_HEALTH_URL")"
if ! jq -e '.status == "ok" and (.checks | to_entries | all(.value == true))' <<< "$health" > /dev/null; then
    fail 'HEALTH' 'health contract is not fully green'
fi
ok 'HEALTH'

filament_assets=(
    /js/filament/filament/app.js
    /js/filament/schemas/schemas.js
    /js/filament/support/support.js
    /js/filament/actions/actions.js
    /js/filament/notifications/notifications.js
    /css/filament/filament/app.css
)
staging_origin="${STAGING_HEALTH_URL%/health}"
for asset in "${filament_assets[@]}"; do
    http_code="$(curl --noproxy '*' --fail --silent --show-error --output /dev/null --write-out '%{http_code}' "$staging_origin$asset")"
    if [[ "$http_code" != '200' ]]; then
        fail 'FILAMENT ASSETS' "$asset returned HTTP $http_code"
    fi
done
ok 'FILAMENT ASSETS'

running_services="$(ssh "${ssh_options[@]}" "$remote" "${compose_arguments[@]}" ps --status running --services)"
for service in app horizon scheduler postgres redis telegram mailpit; do
    if ! grep -Fxq "$service" <<< "$running_services"; then
        fail "${service^^}" 'container is not running'
    fi
done
ok 'APP'
ok 'SCHEDULER'
ok 'TELEGRAM'

if ! ssh "${ssh_options[@]}" "$remote" bash -s -- "$STAGING_PROJECT" "$STAGING_ROOT" <<'REMOTE_QA_MAIL_SMTP' > /dev/null 2>&1
project="$1"
root="$2"
compose=(docker compose --project-name "$project" --env-file "$root/shared/.env" -f "$root/compose.yml" -f "$root/current/docker-compose.staging-qa.yml")

for attempt in $(seq 1 10); do
    if "${compose[@]}" exec -T app php -r '$socket = @fsockopen("127.0.0.1", 1025, $errorCode, $errorMessage, 2); if (!is_resource($socket)) { exit(1); } stream_set_timeout($socket, 1); $banner = fgets($socket); fclose($socket); exit(is_string($banner) && str_starts_with($banner, "220 ") ? 0 : 1);' > /dev/null 2>&1; then
        exit 0
    fi

    sleep 1
done

exit 1
REMOTE_QA_MAIL_SMTP
then
    fail 'QA MAIL SMTP' 'application cannot reach the private staging QA mail sink'
fi
ok 'QA MAIL SMTP'

run_telegram_api_check() {
    ssh "${ssh_options[@]}" "$remote" bash -s -- "$STAGING_PROJECT" "$STAGING_ROOT" <<'REMOTE_TELEGRAM_API'
project="$1"
root="$2"
compose=(docker compose --project-name "$project" --env-file "$root/shared/.env" -f "$root/compose.yml")

"${compose[@]}" exec -T telegram sh -lc '
        proxy="${HTTPS_PROXY:-${HTTP_PROXY:-}}"
        if [ -z "$proxy" ]; then
            exit 1
        fi
        for attempt in 1 2 3; do
            if curl --silent --show-error --fail --proxy "$proxy" --noproxy "" \
                --connect-timeout 5 --max-time 12 -o /dev/null \
                "https://api.telegram.org/bot${TELEGRAM_TOKEN}/getMe"; then
                exit 0
            fi
            sleep 1
        done
        exit 1
    '
REMOTE_TELEGRAM_API
}

if ! run_telegram_api_check > /dev/null 2>&1; then
    fail 'TELEGRAM API' 'Bot API getMe is unreachable'
fi
ok 'TELEGRAM API'

run_php_check() {
    local service="$1"
    local check="$2"

    ssh "${ssh_options[@]}" "$remote" \
        "${compose_arguments[@]}" exec -T "$service" php -- \
        "--check=$check" \
        "--user-id=$STAGING_SMOKE_USER_ID" \
        "--client-id=$STAGING_SMOKE_CLIENT_ID" \
        < "$repository_root/scripts/staging-smoke.php"
}

app_runtime_output="$(run_php_check app runtime)"
horizon_runtime_output="$(run_php_check horizon runtime)"

extract_queue_fingerprint() {
    local output="$1"
    local fingerprint

    fingerprint="$(grep -E '^B2B_QUEUE_PHYSICAL_FINGERPRINT=[0-9a-f]{64}$' <<< "$output" | tail -n 1 | cut -d= -f2- || true)"
    if [[ ! "$fingerprint" =~ ^[0-9a-f]{64}$ ]]; then
        fail 'QUEUE IDENTITY' 'runtime did not return a valid physical fingerprint'
    fi

    printf '%s\n' "$fingerprint"
}

app_queue_fingerprint="$(extract_queue_fingerprint "$app_runtime_output")"
horizon_queue_fingerprint="$(extract_queue_fingerprint "$horizon_runtime_output")"
if [[ "$app_queue_fingerprint" != "$horizon_queue_fingerprint" ]]; then
    fail 'QUEUE IDENTITY' 'application and Horizon resolve different physical queue targets'
fi
ok 'QUEUE IDENTITY' 'application and Horizon agree'
ok 'APP RUNTIME'
ok 'HORIZON RUNTIME'

for check in crm-home clients client-card partner-profiles referral-payout-requests financial-obligations finance-configuration partner-client-actions sessions survey-definitions survey-attempts knowledge-sources knowledge-inspector portal companion-remediation-evidence; do
    run_php_check app "$check"
done

if [[ "$mode" == "deep" ]]; then
    run_php_check app deep
fi

echo
echo 'STAGING SMOKE: PASS'
