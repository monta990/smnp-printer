#!/usr/bin/env bash
set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$ROOT"

required_extensions=(curl mbstring openssl pdo_sqlite snmp sqlite3)
missing=()
for extension in "${required_extensions[@]}"; do
    if ! php -r 'exit(extension_loaded($argv[1]) ? 0 : 1);' "$extension"; then
        missing+=("$extension")
    fi
done
if (("${#missing[@]}")); then
    printf 'Required PHP extensions are missing: %s\n' "${missing[*]}" >&2
    exit 2
fi

summary_file="${PHP_TEST_SUMMARY:-}"
if [[ -n "$summary_file" ]]; then
    : > "$summary_file"
fi

emit() {
    if [[ -n "$summary_file" ]]; then
        printf '%s\n' "$*" | tee -a "$summary_file"
    else
        printf '%s\n' "$*"
    fi
}

count=0
for test_file in tests/*-test.php; do
    [[ -f "$test_file" ]] || continue

    # These seven suites define fake SNMP sessions and run in the dedicated
    # PHP 8.6 job where the native SNMP extension is intentionally absent.
    case "$test_file" in
        tests/snmp-v2c-diagnostic-test.php|\
        tests/snmp-brother-ql-test.php|\
        tests/snmp-lexmark-mib-test.php|\
        tests/snmp-network-mib-test.php|\
        tests/snmp-vendor-mibs-test.php|\
        tests/snmp-vendor-expansion-test.php|\
        tests/snmp-zebra-mib-test.php)
            continue
            ;;
    esac

    emit ""
    emit "=== $test_file ==="
    output="$(mktemp)"
    if php "$test_file" >"$output" 2>&1; then
        test_status=0
    else
        test_status=$?
    fi

    # Keep the complete test output in both the Actions log and the uploaded
    # summary artifact, including the output from a test that fails.
    if [[ -s "$output" ]]; then
        if [[ -n "$summary_file" ]]; then
            cat "$output" | tee -a "$summary_file"
        else
            cat "$output"
        fi
    fi

    if ((test_status == 0)) && grep -q '^SKIP:' "$output"; then
        test_status=1
        emit "ERROR: test reported SKIP instead of executing: $test_file"
    fi

    if ((test_status != 0)); then
        emit "FAIL: $test_file (exit code $test_status)"
        rm -f "$output"
        exit "$test_status"
    fi

    emit "PASS: $test_file"
    rm -f "$output"
    count=$((count + 1))
done

emit ""
emit "All $count PHP regression test scripts passed."
