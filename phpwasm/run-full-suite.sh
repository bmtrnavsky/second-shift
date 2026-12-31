#!/usr/bin/env bash
# Full php-wasm suite: every runner in phpwasm/, one summary block each.
# Usage: bash run-full-suite.sh [outfile]
set -u
cd "$(dirname "$0")" || exit 1
OUT="${1:-fullsuite.out}"
: > "$OUT"
fail=0
for f in runner.js media-runner.js appearance-runner.js revisions-runner.js system-runner.js \
         b8-runner.js b9-runner.js blocksy-spectra-runner.js smart-runner.js snapshots-runner.js \
         snippets-runner.js abilities-runner.js presets-runner.js mustfix-runner.js n37-runner.js \
         rankmath-globals-runner.js author-social-runner.js security-runner.js host-battery-runner.js \
         card1-runner.js card2-runner.js card3-runner.js card4a-runner.js card4b-runner.js card5a-runner.js card5b-runner.js card5-runner.js; do
  echo "=== $f" | tee -a "$OUT"
  node "$f" 2>&1 | grep -E 'GROUP |RESULT|functional|VARIANTS|variants|php syntax|FAIL|STALE|current|threw|SKIP' | tee -a "$OUT"
  rc=${PIPESTATUS[0]}
  echo "rc=$rc" | tee -a "$OUT"
  [ "$rc" -ne 0 ] && fail=$((fail+1))
done
echo "TOTAL FAILING RUNNERS: $fail" | tee -a "$OUT"
[ "$fail" -eq 0 ]
