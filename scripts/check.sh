#!/usr/bin/env bash
# Tutti i controlli del plugin, gli stessi della pipeline. Servono Docker, PHP, Composer e il
# repository del mock clonato accanto a questo.
set -euo pipefail
cd "$(dirname "$0")/.."

composer lint

output=$(mktemp)
trap 'rm -f "$output"' EXIT
docker compose -f demo/compose.yaml run --rm test | tee "$output"
scripts/coverage.sh "$(sed -n 's/^Coverage: \([0-9.]*\).*/\1/p' "$output")"
