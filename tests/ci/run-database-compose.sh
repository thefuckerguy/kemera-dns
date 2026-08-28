#!/usr/bin/env bash

set -euo pipefail

engine="${1:-}"
php_command="${TEST_PHP_BINARY:-php}"
IFS=$'\t' read -r database_name family version image port < <(
  "${php_command}" tests/release-gate.php "--print-database=${engine}"
)
if [[ "${database_name}" != "${engine}" ]]; then
  echo "Usage: tests/ci/run-database-compose.sh mariadb|mysql" >&2
  exit 2
fi

if ! command -v docker >/dev/null || ! docker compose version >/dev/null 2>&1; then
  echo "Docker Compose is mandatory for the local ${engine} runtime proof." >&2
  exit 1
fi

compose=(docker compose -f compose.test-databases.yml)
cleanup() {
  "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT INT TERM

case "${engine}" in
  mariadb)
    export TEST_MARIADB_IMAGE="${image}"
    export TEST_MARIADB_PORT="${port}"
    ;;
  mysql)
    export TEST_MYSQL_IMAGE="${image}"
    export TEST_MYSQL_PORT_PUBLISHED="${port}"
    ;;
  *)
    echo "Unsupported manifest database service: ${engine}" >&2
    exit 2
    ;;
esac

"${compose[@]}" up --detach --wait "${engine}"
export TEST_MYSQL_HOST=127.0.0.1
export TEST_MYSQL_PORT="${port}"
export TEST_MYSQL_DATABASE=vpn_cabinet_test
export TEST_MYSQL_USERNAME=vpn_test
export TEST_MYSQL_PASSWORD=synthetic-db-password
export TEST_MYSQL_ADMIN_USERNAME=root
export TEST_MYSQL_ADMIN_PASSWORD=synthetic-root-password
export TEST_MYSQL_EXPECTED_FAMILY="${family}"
export TEST_MYSQL_EXPECTED_VERSION="${version}"
bash tests/ci/run-mysql.sh
