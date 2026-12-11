#!/bin/sh

set -eu

# Reduce pressure on archive hosts, especially during parallel multiarch builds.
export COMPOSER_MAX_PARALLEL_HTTP=${COMPOSER_MAX_PARALLEL_HTTP:-4}

attempt=1
max_attempts=3

while :; do
    if composer install "$@"; then
        exit 0
    else
        status=$?
    fi

    # Composer reserves 100 for transport failures. Dependency resolution,
    # platform requirements and install-script failures must not be retried.
    if [ "$status" -ne 100 ] || [ "$attempt" -ge "$max_attempts" ]; then
        exit "$status"
    fi

    delay=$((attempt * 5))
    printf 'Composer transport failure (exit 100); retrying in %s seconds (%s/%s).\n' \
        "$delay" "$((attempt + 1))" "$max_attempts" >&2
    sleep "$delay"
    attempt=$((attempt + 1))
done
