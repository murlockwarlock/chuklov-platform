#!/usr/bin/env bash
set -Eeuo pipefail

script_directory="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repository_root="$(cd "$script_directory/.." && pwd)"
deploy_env="${STAGING_DEPLOY_ENV:-$repository_root/.env.staging-deploy}"
runner="${1:-}"
evidence_directory="${2:-}"
auth_module="${3:-}"

if [[ ! -r "$deploy_env" ]]; then
    echo "Missing staging deployment environment: $deploy_env" >&2
    exit 1
fi
if [[ ! -r "$runner" ]]; then
    echo "Missing readable Playwright runner: $runner" >&2
    exit 1
fi
if [[ -z "$evidence_directory" ]]; then
    echo "Usage: $0 <runner.mjs> <evidence-directory> [auth-module.mjs]" >&2
    exit 1
fi
if [[ -n "$auth_module" && ! -r "$auth_module" ]]; then
    echo "Missing readable QA auth module: $auth_module" >&2
    exit 1
fi

set -a
source "$deploy_env"
set +a

: "${STAGING_HOST:?Missing STAGING_HOST}"
: "${STAGING_USER:?Missing STAGING_USER}"
: "${STAGING_SSH_KEY:?Missing STAGING_SSH_KEY}"

mkdir -p "$evidence_directory"
chmod 700 "$evidence_directory"

ssh_options=(
    -o BatchMode=yes
    -o ConnectTimeout=15
    -o StrictHostKeyChecking=accept-new
    -i "$STAGING_SSH_KEY"
)
remote="${STAGING_USER}@${STAGING_HOST}"
run_id="chuklov-playwright-$(date +%s)-$$"
remote_runner="/tmp/${run_id}.mjs"
remote_auth_module="/tmp/${run_id}-auth.mjs"
remote_output="/tmp/${run_id}-output"
remote_script="/tmp/${run_id}.sh"
image="mcr.microsoft.com/playwright:v1.62.1-noble"

cleanup_remote() {
    ssh "${ssh_options[@]}" "$remote" rm -f "$remote_runner" </dev/null >/dev/null 2>&1 || true
    ssh "${ssh_options[@]}" "$remote" rm -f "$remote_auth_module" </dev/null >/dev/null 2>&1 || true
    ssh "${ssh_options[@]}" "$remote" rm -f "$remote_script" </dev/null >/dev/null 2>&1 || true
    ssh "${ssh_options[@]}" "$remote" rm -rf -- "$remote_output" </dev/null >/dev/null 2>&1 || true
}
trap cleanup_remote EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

exec 3<&0

scp "${ssh_options[@]}" "$runner" "$remote:$remote_runner" </dev/null
if [[ -n "$auth_module" ]]; then
    scp "${ssh_options[@]}" "$auth_module" "$remote:$remote_auth_module" </dev/null
fi
ssh "${ssh_options[@]}" "$remote" mkdir -m 700 "$remote_output" </dev/null

ssh "${ssh_options[@]}" "$remote" bash -s -- \
    "$remote_script" \
    "$remote_runner" \
    "$remote_auth_module" \
    "$remote_output" \
    "$image" <<'REMOTE'
set -Eeuo pipefail
remote_script="$1"
remote_runner="$2"
remote_auth_module="$3"
remote_output="$4"
image="$5"

cat > "$remote_script" <<'SCRIPT'
#!/usr/bin/env bash
set -Eeuo pipefail
remote_runner="$1"
remote_auth_module="$2"
remote_output="$3"
image="$4"

mounts=(
    --mount "type=bind,src=$remote_runner,dst=/tmp/runner.mjs,readonly" \
    --mount "type=bind,src=$remote_output,dst=/out" \
)
if [[ -n "$remote_auth_module" ]]; then
    mounts+=(--mount "type=bind,src=$remote_auth_module,dst=/tmp/staging-qa-auth.mjs,readonly")
fi

docker run --rm -i --init --ipc=host "${mounts[@]}" "$image" \
    bash -lc 'cd /tmp && npm install --no-save --silent playwright-core@1.62.1 </dev/null && node /tmp/runner.mjs'
SCRIPT
chmod 700 "$remote_script"
REMOTE

ssh "${ssh_options[@]}" "$remote" bash "$remote_script" "$remote_runner" "$remote_auth_module" "$remote_output" "$image" <&3
exec 3<&-

scp -r "${ssh_options[@]}" "$remote:$remote_output/." "$evidence_directory/" </dev/null
