#!/usr/bin/env bash
set -euo pipefail

PROJECT_ROOT="$(cd "$(dirname "$0")/.." && pwd)"
IMAGE="thp-web:5.4.45"
PHP_CONTAINER="thp-web"
MYSQL_CONTAINER="thp-db"
CONTAINER_NAME="hard-english-preview"
PORT="8083"

if docker ps --format '{{.Names}}' | grep -Fxq "$CONTAINER_NAME"; then
    echo "Preview already running: http://127.0.0.1:$PORT/v1/preview.php"
    exit 0
fi

if [[ ! -f "$PROJECT_ROOT/.env" ]]; then
    echo "Missing .env at $PROJECT_ROOT/.env" >&2
    exit 1
fi

PHP_NETWORKS="$(docker inspect "$PHP_CONTAINER" --format '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}')"
MYSQL_NETWORKS="$(docker inspect "$MYSQL_CONTAINER" --format '{{range $name, $value := .NetworkSettings.Networks}}{{println $name}}{{end}}')"
NETWORK="$(comm -12 <(printf '%s\n' "$PHP_NETWORKS" | sort -u) <(printf '%s\n' "$MYSQL_NETWORKS" | sort -u) | head -n 1)"

if [[ -z "$NETWORK" ]]; then
    echo "The PHP and MySQL containers do not share a Docker network." >&2
    exit 1
fi

if ss -ltn 2>/dev/null | grep -q ":$PORT "; then
    echo "Port $PORT is already occupied by another process." >&2
    exit 1
fi

docker rm -f "$CONTAINER_NAME" >/dev/null 2>&1 || true
docker run -d \
    --name "$CONTAINER_NAME" \
    --network "$NETWORK" \
    --publish "127.0.0.1:$PORT:$PORT" \
    --env-file "$PROJECT_ROOT/.env" \
    --volume "$PROJECT_ROOT:/workspace" \
    --workdir /workspace \
    "$IMAGE" \
    php -S "0.0.0.0:$PORT" -t /workspace >/dev/null

echo "Preview: http://127.0.0.1:$PORT/v1/preview.php"
