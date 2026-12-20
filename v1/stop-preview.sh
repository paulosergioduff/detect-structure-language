#!/usr/bin/env bash
set -euo pipefail
docker rm -f hard-english-preview >/dev/null 2>&1 || true
echo "Preview stopped."
