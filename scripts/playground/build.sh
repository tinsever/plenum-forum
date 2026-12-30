#!/usr/bin/env bash
set -euo pipefail
root="$(cd "$(dirname "$0")/../.." && pwd)"
out="$root/build/playground"
mkdir -p "$out"
cp -R "$root/website/." "$out"
"$root/scripts/playground/build-snapshot.sh" "$out/playground"
python3 "$root/scripts/playground/stage-runtime.py" "$root/build/playground-deps/runtime" "$out/playground/runtime"
echo "Built the static site in $out"
