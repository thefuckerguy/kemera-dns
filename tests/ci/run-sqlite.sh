#!/usr/bin/env bash

set -euo pipefail

mkdir -p build/junit
php_command="${TEST_PHP_BINARY:-php}"
arguments=(tests/release-gate.php --target=sqlite)
if [[ -n "${TEST_RELEASE_REPORT_DIR:-}" ]]; then
  arguments+=("--report-dir=${TEST_RELEASE_REPORT_DIR}")
fi
exec "${php_command}" "${arguments[@]}"
