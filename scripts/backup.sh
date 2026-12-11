#!/usr/bin/env bash
set -Eeuo pipefail

umask 077

backup_dir="${BACKUP_DIR:-./backups}"
storage_root="${BACKUP_STORAGE_ROOT:-}"
require_storage="${BACKUP_REQUIRE_STORAGE:-0}"
min_free_bytes="${BACKUP_MIN_FREE_BYTES:-536870912}"
timestamp="${BACKUP_TIMESTAMP:-$(date -u +%Y%m%dT%H%M%SZ)}"
prefix="${BACKUP_PREFIX:-chuklov-$timestamp}"
database_path="$backup_dir/$prefix.dump"
storage_path="$backup_dir/$prefix-storage.tar"
manifest_path="$backup_dir/$prefix.manifest"
status_path="${BACKUP_STATUS_FILE:-$backup_dir/last-backup-status}"
completed=0

record_failure() {
    local status="$1"
    local temporary_status="$status_path.tmp"
    printf 'result=failed\nfinished_at=%s\nexit_status=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$status" > "$temporary_status"
    mv -f -- "$temporary_status" "$status_path"
    if command -v logger > /dev/null 2>&1; then
        logger -t chuklov-staging-backup -p daemon.err "backup_failed status=$status backup_dir=$backup_dir"
    fi
}

cleanup() {
    local status="$?"
    if (( status != 0 && completed == 0 )); then
        rm -f -- "$database_path.tmp" "$storage_path.tmp" "$manifest_path.tmp"
        record_failure "$status" || true
    fi
    exit "$status"
}

trap cleanup EXIT

checksum() {
    if command -v sha256sum > /dev/null 2>&1; then
        sha256sum "$1" | awk '{print $1}'
        return
    fi
    if command -v shasum > /dev/null 2>&1; then
        shasum -a 256 "$1" | awk '{print $1}'
        return
    fi
    echo 'Neither sha256sum nor shasum is available.' >&2
    return 1
}

if ! [[ "$min_free_bytes" =~ ^[0-9]+$ ]]; then
    echo 'BACKUP_MIN_FREE_BYTES must be a non-negative integer.' >&2
    exit 2
fi
if [[ "$require_storage" != 0 && "$require_storage" != 1 ]]; then
    echo 'BACKUP_REQUIRE_STORAGE must be 0 or 1.' >&2
    exit 2
fi

mkdir -p -- "$backup_dir"
available_kib="$(df -Pk "$backup_dir" | awk 'NR == 2 { print $4 }')"
if ! [[ "$available_kib" =~ ^[0-9]+$ ]] || (( available_kib * 1024 < min_free_bytes )); then
    echo "Insufficient free space for backup directory: $backup_dir" >&2
    exit 1
fi

compose=()
if [[ -n "${BACKUP_COMPOSE_FILE:-}" ]]; then
    compose=(docker compose)
    if [[ -n "${BACKUP_COMPOSE_PROJECT:-}" ]]; then
        compose+=(--project-name "$BACKUP_COMPOSE_PROJECT")
    fi
    if [[ -n "${BACKUP_COMPOSE_ENV_FILE:-}" ]]; then
        compose+=(--env-file "$BACKUP_COMPOSE_ENV_FILE")
    fi
    compose+=(-f "$BACKUP_COMPOSE_FILE")
    if [[ -n "${BACKUP_COMPOSE_QA_OVERLAY:-}" ]]; then
        compose+=(-f "$BACKUP_COMPOSE_QA_OVERLAY")
    fi
else
    compose=(docker-compose)
fi

postgres_service="${BACKUP_POSTGRES_SERVICE:-postgres}"
validate_database_backup() {
    local backup_path="$1"

    if ((${#compose[@]} > 0)); then
        "${compose[@]}" exec -T "$postgres_service" pg_restore -l < "$backup_path" > /dev/null
        return
    fi

    pg_restore -l < "$backup_path" > /dev/null
}

pg_dump_path="$database_path.tmp"
"${compose[@]}" exec -T "$postgres_service" sh -lc 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$pg_dump_path"
validate_database_backup "$pg_dump_path"
mv -f -- "$pg_dump_path" "$database_path"

if [[ -n "$storage_root" ]]; then
    if [[ ! -d "$storage_root/app" ]]; then
        echo "Storage root does not contain the application files directory: $storage_root" >&2
        exit 1
    fi
    tar -cf "$storage_path.tmp" -C "$storage_root" app
    tar -tf "$storage_path.tmp" > /dev/null
    mv -f -- "$storage_path.tmp" "$storage_path"
elif [[ "$require_storage" == 1 ]]; then
    echo 'BACKUP_STORAGE_ROOT is required for this backup policy.' >&2
    exit 1
fi

{
    printf 'result=success\n'
    printf 'finished_at=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)"
    printf 'database=%s\n' "$(basename "$database_path")"
    printf 'database_sha256=%s\n' "$(checksum "$database_path")"
    if [[ -n "$storage_root" ]]; then
        printf 'storage=%s\n' "$(basename "$storage_path")"
        printf 'storage_sha256=%s\n' "$(checksum "$storage_path")"
    fi
} > "$manifest_path.tmp"
mv -f -- "$manifest_path.tmp" "$manifest_path"
printf 'result=success\nfinished_at=%s\nmanifest=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$manifest_path" > "$status_path.tmp"
mv -f -- "$status_path.tmp" "$status_path"
completed=1
printf 'Backup completed: %s\n' "$manifest_path"
