#!/usr/bin/env bash

set -euo pipefail

mkdir -p build/junit
arguments=(tests/release-gate.php --target=sqlite)
if [[ -n "${TEST_RELEASE_REPORT_DIR:-}" ]]; then
  arguments+=("--report-dir=${TEST_RELEASE_REPORT_DIR}")
fi
exec bash tests/ci/run-php-command.sh "${arguments[@]}"
