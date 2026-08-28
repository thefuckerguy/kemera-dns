#!/usr/bin/env bash

set -euo pipefail

: "${TEST_MYSQL_HOST:?TEST_MYSQL_HOST is mandatory}"
: "${TEST_MYSQL_DATABASE:?TEST_MYSQL_DATABASE is mandatory}"
: "${TEST_MYSQL_USERNAME:?TEST_MYSQL_USERNAME is mandatory}"
: "${TEST_MYSQL_ADMIN_USERNAME:?TEST_MYSQL_ADMIN_USERNAME is mandatory}"
: "${TEST_MYSQL_EXPECTED_FAMILY:?TEST_MYSQL_EXPECTED_FAMILY is mandatory}"
: "${TEST_MYSQL_EXPECTED_VERSION:?TEST_MYSQL_EXPECTED_VERSION is mandatory}"

case "${TEST_MYSQL_EXPECTED_FAMILY}" in
  mysql|mariadb) ;;
  *) echo "TEST_MYSQL_EXPECTED_FAMILY must be mysql or mariadb" >&2; exit 2 ;;
esac

mkdir -p build/junit
php_command="${TEST_PHP_BINARY:-php}"
arguments=(tests/release-gate.php --target=mysql)
if [[ -n "${TEST_RELEASE_REPORT_DIR:-}" ]]; then
  arguments+=("--report-dir=${TEST_RELEASE_REPORT_DIR}")
fi
"${php_command}" "${arguments[@]}" | tee "build/junit/db_${TEST_MYSQL_EXPECTED_FAMILY}.log"
