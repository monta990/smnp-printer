#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
required_extensions=(curl mbstring openssl pdo_sqlite snmp sqlite3)
missing=()
for extension in "${required_extensions[@]}"; do
  if ! php -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension"; then missing+=("$extension"); fi
done
if (("${#missing[@]}")); then printf 'Required PHP extensions are missing: %s\n' "${missing[*]}" >&2; exit 2; fi
summary_file="${PHP_TEST_SUMMARY:-}"
if [[ -n "$summary_file" ]]; then : > "$summary_file"; fi
emit() { if [[ -n "$summary_file" ]]; then printf '%s\n' "$*" | tee -a "$summary_file"; else printf '%s\n' "$*"; fi; }
discovered="$(php tests/discover-tests.php native)"
count=0
while IFS= read -r test_file; do
  [[ -n "$test_file" ]] || continue
  emit ""; emit "=== $test_file ==="
  output="$(mktemp)"
  if php "$test_file" >"$output" 2>&1; then status=0; else status=$?; fi
  if [[ -s "$output" ]]; then if [[ -n "$summary_file" ]]; then cat "$output" | tee -a "$summary_file"; else cat "$output"; fi; fi
  if ((status == 0)) && grep -q '^SKIP:' "$output"; then status=1; emit "ERROR: test reported SKIP: $test_file"; fi
  if ((status != 0)); then emit "FAIL: $test_file (exit code $status)"; rm -f "$output"; exit "$status"; fi
  emit "PASS: $test_file"; rm -f "$output"; count=$((count + 1))
done <<< "$discovered"
emit ""; emit "All $count PHP regression test scripts passed."
