#!/usr/bin/env bash
set -Eeuo pipefail

umask 077

temporary_root="${RUNTIME_TEMP_ROOT:-/opt/chuklov-staging/shared/storage/framework}"
age_hours="${RUNTIME_TEMP_CLEANUP_AGE_HOURS:-48}"
status_path="${RUNTIME_TEMP_STATUS_FILE:-/opt/chuklov-staging/shared/backups/regular/runtime-cleanup-status}"
expected_root='/opt/chuklov-staging/shared/storage/framework'
completed=0

record_failure() {
    local status="$1"
    local temporary_status="$status_path.tmp"
    mkdir -p -- "$(dirname "$status_path")"
    printf 'result=failed\nfinished_at=%s\nexit_status=%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$status" > "$temporary_status"
    mv -f -- "$temporary_status" "$status_path"
    logger -t chuklov-staging-storage -p daemon.err "temporary_cleanup_failed status=$status"
}

cleanup() {
    local status="$?"
    if (( status != 0 && completed == 0 )); then
        record_failure "$status" || true
    fi
    exit "$status"
}

trap cleanup EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

if [[ "$temporary_root" != "$expected_root" || ! "$age_hours" =~ ^[1-9][0-9]*$ ]]; then
    echo 'Temporary cleanup policy is invalid.' >&2
    exit 2
fi
if ! command -v fuser > /dev/null 2>&1 && ! command -v lsof > /dev/null 2>&1; then
    echo 'fuser or lsof is required; refusing to remove temporary files.' >&2
    exit 1
fi

file_is_open() {
    local path="$1"
    local lsof_output=''
    local status=0

    if command -v fuser > /dev/null 2>&1; then
        fuser -s -- "$path" > /dev/null 2>&1 || status=$?
        if (( status > 1 )); then
            return 0
        fi
        (( status == 0 ))
        return
    fi

    lsof_output="$(lsof -t -- "$path" 2> /dev/null)" || status=$?
    if (( status > 1 )); then
        return 0
    fi
    [[ -n "$lsof_output" ]]
}

directory_is_open() {
    local path="$1"
    local status=0
    local descriptor=''

    if command -v fuser > /dev/null 2>&1; then
        fuser -s -- "$path" > /dev/null 2>&1 || status=$?
        if (( status > 1 )); then
            return 0
        fi
        if (( status == 0 )); then
            return 0
        fi
    fi

    if ! descriptor="$(find /proc/[0-9]*/fd -maxdepth 1 -type l -lname "$path/*" -print -quit 2> /dev/null)"; then
        return 0
    fi

    [[ -n "$descriptor" ]]
}
if [[ ! -d "$temporary_root" ]]; then
    echo "Temporary storage root is missing: $temporary_root" >&2
    exit 1
fi

age_minutes=$((age_hours * 60))
scanned=0
candidates=0
deleted=0
scanned_directories=0
deleted_directories=0
skipped_open=0
errors=0
temporary_directory_roots=(
    "$temporary_root"
    "$temporary_root/tmp"
)
temporary_directory_patterns=(
    -name '.c1-*'
    -o -name '.telegram-context-*'
    -o -name '.composer-cache-telegram-context'
)
directories=(
    "$temporary_root/tmp"
    "$temporary_root/nginx/client"
    "$temporary_root/nginx/proxy"
    "$temporary_root/nginx/fastcgi"
    "$temporary_root/nginx/uwsgi"
    "$temporary_root/nginx/scgi"
)

for directory in "${temporary_directory_roots[@]}"; do
    [[ -d "$directory" ]] || continue
    while IFS= read -r -d '' temporary_directory; do
        scanned_directories=$((scanned_directories + 1))
        if directory_is_open "$temporary_directory"; then
            skipped_open=$((skipped_open + 1))
            continue
        fi
        candidates=$((candidates + 1))
        if rm -rf -- "$temporary_directory"; then
            deleted=$((deleted + 1))
            deleted_directories=$((deleted_directories + 1))
        else
            errors=$((errors + 1))
        fi
    done < <(
        find "$directory" -xdev -mindepth 1 -maxdepth 1 -type d \(
            "${temporary_directory_patterns[@]}"
        \) -mmin "+$age_minutes" -print0
    )
done

for directory in "${directories[@]}"; do
    [[ -d "$directory" ]] || continue
    while IFS= read -r -d '' file; do
        scanned=$((scanned + 1))
        if file_is_open "$file"; then
            skipped_open=$((skipped_open + 1))
            continue
        fi
        candidates=$((candidates + 1))
        if rm -f -- "$file"; then
            deleted=$((deleted + 1))
        else
            errors=$((errors + 1))
        fi
    done < <(
        find "$directory" -xdev \
            \( -type d \( "${temporary_directory_patterns[@]}" \) -prune \) -o \
            \( -type f -mmin "+$age_minutes" -print0 \)
    )
done

result=success
if (( errors > 0 )); then
    result=failed
fi
mkdir -p -- "$(dirname "$status_path")"
printf 'result=%s\nfinished_at=%s\nscanned=%s\ncandidates=%s\ndeleted=%s\nscanned_directories=%s\ndeleted_directories=%s\nskipped_open=%s\nerrors=%s\n' \
    "$result" "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$scanned" "$candidates" "$deleted" "$scanned_directories" "$deleted_directories" "$skipped_open" "$errors" > "$status_path.tmp"
mv -f -- "$status_path.tmp" "$status_path"
logger -t chuklov-staging-storage "temporary_cleanup result=$result scanned=$scanned candidates=$candidates deleted=$deleted scanned_directories=$scanned_directories deleted_directories=$deleted_directories skipped_open=$skipped_open errors=$errors"
completed=1

if (( errors > 0 )); then
    exit 1
fi
