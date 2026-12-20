#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
LOCK_FILE="${TMPDIR:-/tmp}/hard-english-run.lock"
exec 9>"$LOCK_FILE"
if ! flock -n 9; then
    echo "Another Hard English run is already active." >&2
    exit 1
fi

IMAGE="thp-web:5.4.45"
PHP_CONTAINER="thp-web"
MYSQL_CONTAINER="thp-db"

if ! docker image inspect "$IMAGE" >/dev/null 2>&1; then
    echo "Docker image not found: $IMAGE" >&2
    exit 1
fi

for container in "$PHP_CONTAINER" "$MYSQL_CONTAINER"; do
    if ! docker inspect "$container" >/dev/null 2>&1; then
        echo "Required container not found: $container" >&2
        exit 1
    fi
    if [[ "$(docker inspect "$container" --format '{{.State.Running}}')" != "true" ]]; then
        echo "Required container is not running: $container" >&2
        exit 1
    fi
done

if [[ ! -f "$PROJECT_ROOT/.env" ]]; then
    echo "Missing .env. Configure DB_HOST, DB_USER, DB_PASSWORD and DB_NAME." >&2
    exit 1
fi

PHP_NETWORKS="$(docker inspect "$PHP_CONTAINER" --format '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}')"
MYSQL_NETWORKS="$(docker inspect "$MYSQL_CONTAINER" --format '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}')"
NETWORK="$(comm -12 <(printf '%s\n' "$PHP_NETWORKS" | sort -u) <(printf '%s\n' "$MYSQL_NETWORKS" | sort -u) | head -n 1)"

if [[ -z "$NETWORK" ]]; then
    echo "The PHP and MySQL containers do not share a Docker network." >&2
    exit 1
fi

echo "PHP image: $IMAGE"
echo "Docker network: $NETWORK"
echo "Direct MySQL processing; committed source files are skipped on resume."
echo "Arguments passed to processor: $*"
echo

docker run --rm -it \
    --network "$NETWORK" \
    --env-file "$PROJECT_ROOT/.env" \
    --env "HOST_UID=$(id -u)" \
    --env "HOST_GID=$(id -g)" \
    --volume "$PROJECT_ROOT:/workspace" \
    --workdir /workspace \
    "$IMAGE" \
    bash -lc '
        php -v | head -n 1
        php -l v1/process-series-container.php
        echo
        set +e
        php v1/process-series-container.php "$@"
        status=$?
        chown -R "$HOST_UID:$HOST_GID" v1/data 2>/dev/null || true
        echo
        if [ "$status" -eq 0 ]; then
            echo "Processor exited successfully."
        else
            echo "Processor exited with status $status."
        fi
        echo "Container shell is open for inspection. Type exit to return."
        exec bash
    ' bash "$@"
