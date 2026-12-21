#!/usr/bin/env bash
set -euo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DB="$ROOT/v2-rust/data/series.sqlite"
printf '\nEste script apaga o banco analítico Rust:\n  %s\n' "$DB"
printf 'O backup series.pre-library-backup.sqlite será preservado.\n'
printf '\nPara confirmar, digite exatamente: APAGAR BANCO\n> '
IFS= read -r CONFIRM
if [[ "$CONFIRM" != "APAGAR BANCO" ]]; then
  printf '\nCancelado. Nenhum arquivo foi removido.\n'
  exit 0
fi
if [[ -f "$DB" ]]; then rm -- "$DB"; printf 'Removido: %s\n' "$DB"; else printf 'Banco já não existe.\n'; fi
for suffix in -wal -shm; do
  [[ ! -f "$DB$suffix" ]] || { rm -- "$DB$suffix"; printf 'Removido: %s\n' "$DB$suffix"; }
done
for marker in "$ROOT/v2-rust/data/processing.ok" "$ROOT/v2-rust/data/processing.progress"; do
  [[ ! -f "$marker" ]] || { rm -- "$marker"; printf 'Removido: %s\n' "$marker"; }
done
printf '\nBanco analítico removido. O backup foi mantido.\n'
