#!/bin/sh
# Run inside the PHP container. Only transient transport failures may be retried.
set -eu

output=$(mktemp)
trap 'rm -f "$output"' EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

attempt=1
while :; do
    echo "Dependency audit: attempt $attempt/3"
    if composer audit --locked --no-interaction --no-ansi >"$output" 2>&1; then
        cat "$output"
        exit 0
    else
        status=$?
    fi
    cat "$output"

    # Composer reports transport exceptions as 100. Audit findings and config
    # errors must fail immediately, even if the output contains a network warning.
    if [ "$status" -ne 100 ] || ! grep -Eq \
        'curl error (5|6|7|16|18|28|35|52|55|56|92)([^0-9]|$)|HTTP(/[0-9.]+)? (429|5[0-9]{2})([^0-9]|$)' "$output"; then
        exit "$status"
    fi
    if [ "$attempt" -ge 3 ]; then
        echo 'Dependency audit: transport failure persisted after 3 attempts' >&2
        exit "$status"
    fi

    delay=$((attempt * 10))
    echo "Dependency audit: transient transport failure; retrying in ${delay}s" >&2
    sleep "$delay"
    attempt=$((attempt + 1))
done
