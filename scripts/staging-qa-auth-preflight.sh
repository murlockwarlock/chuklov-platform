#!/usr/bin/env bash
set -Eeuo pipefail

script_directory="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
repository_root="$(cd "$script_directory/.." && pwd)"
private_directory="${CHUKLOV_STAGING_QA_PRIVATE_DIRECTORY:-${HOME}/.codex/private/chuklov-staging-qa}"
evidence_directory="${1:-$(mktemp -d "${TMPDIR:-/tmp}/chuklov-qa-auth-preflight.XXXXXX")}"
temporary_input="$(mktemp "${TMPDIR:-/tmp}/chuklov-qa-auth-input.XXXXXX")"
cleanup() {
    rm -f -- "$temporary_input"
    if [[ -z "${1:-}" ]]; then
        rm -rf -- "$evidence_directory"
    fi
}
trap 'cleanup "$1"' EXIT

mkdir -p "$evidence_directory"
chmod 700 "$evidence_directory"

node --input-type=module -e '
import fs from "node:fs";
const { loadCrmQaConfig } = await import(process.argv[1]);
const config = loadCrmQaConfig(process.argv[2]);
const state = JSON.parse(fs.readFileSync(config.statePath, "utf8"));
process.stdout.write(JSON.stringify({
    origin: config.origin,
    credentials: config.credentials,
    mfa: config.mfa,
    state,
}));
' "$script_directory/staging-qa-auth.mjs" "$private_directory" > "$temporary_input"

cat "$temporary_input" | "$script_directory/staging-qa-remote-playwright.sh" \
    "$script_directory/staging-qa-auth-preflight.mjs" \
    "$evidence_directory" \
    "$script_directory/staging-qa-auth.mjs"

node --input-type=module -e '
import fs from "node:fs";
const { loadCrmQaConfig } = await import(process.argv[1]);
const config = loadCrmQaConfig(process.argv[2]);
const state = fs.readFileSync(process.argv[3]);
fs.writeFileSync(config.statePath, state, { mode: 0o600 });
fs.chmodSync(config.statePath, 0o600);
' "$script_directory/staging-qa-auth.mjs" "$private_directory" "$evidence_directory/state.json"

chmod 600 "$evidence_directory/state.json" "$evidence_directory/preflight.json"
cat "$evidence_directory/preflight.json"
