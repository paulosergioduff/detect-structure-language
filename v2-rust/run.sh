#!/usr/bin/env bash
set -euo pipefail
DIR="$(cd "$(dirname "$0")" && pwd)"
cd "$DIR"
GCC_INCLUDE="$(gcc -print-file-name=include)"
BINDGEN_EXTRA_CLANG_ARGS="${BINDGEN_EXTRA_CLANG_ARGS:-} -I$GCC_INCLUDE" cargo build --release
exec ./target/release/hard-english-processor "$@"
