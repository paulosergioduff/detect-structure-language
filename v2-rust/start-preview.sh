#!/usr/bin/env bash
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
PORT=8084
PIDFILE="$DIR/data/preview.pid"
LOGFILE="$DIR/data/preview.log"
if [[ -f "$PIDFILE" ]] && kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then
  echo "Preview: http://127.0.0.1:$PORT/preview.php"
  exit 0
fi
if ss -ltn 2>/dev/null | grep -q ":$PORT "; then
  echo "Porta $PORT já está ocupada." >&2; exit 1
fi
php -S "127.0.0.1:$PORT" -t "$DIR" >"$LOGFILE" 2>&1 &
echo $! > "$PIDFILE"
sleep 1
if ! kill -0 "$(cat "$PIDFILE")" 2>/dev/null; then cat "$LOGFILE"; exit 1; fi
echo "Preview: http://127.0.0.1:$PORT/preview.php"
