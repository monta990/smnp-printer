#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"
required_extensions=(curl mbstring openssl pdo_sqlite sqlite3)
missing=()
for extension in "${required_extensions[@]}"; do
  if ! php -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension"; then missing+=("$extension"); fi
done
if (("${#missing[@]}")); then printf 'Required PHP extensions are missing: %s\n' "${missing[*]}" >&2; exit 2; fi
if php -r 'exit(extension_loaded("snmp") || class_exists("SNMP", false) ? 0 : 1);'; then echo 'Native SNMP must be absent for deterministic mocked tests.' >&2; exit 2; fi
discovered="$(php tests/discover-tests.php mocked-snmp)"
while IFS= read -r test_file; do
  [[ -n "$test_file" ]] || continue
  echo ""; echo "=== $test_file ==="
  output="$(mktemp)"
  if php "$test_file" >"$output" 2>&1; then status=0; else status=$?; fi
  [[ ! -s "$output" ]] || cat "$output"
  if ((status == 0)) && grep -q '^SKIP:' "$output"; then status=1; echo "ERROR: test skipped: $test_file" >&2; fi
  rm -f "$output"
  if ((status != 0)); then echo "FAIL: $test_file (exit code $status)" >&2; exit "$status"; fi
  echo "PASS: $test_file"
done <<< "$discovered"
echo ""; echo "All mocked-SNMP regression tests passed."
