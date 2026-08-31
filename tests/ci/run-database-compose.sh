#!/usr/bin/env bash

set -euo pipefail

engine="${1:-}"

case "${engine}" in
  mariadb|mysql) ;;
  *)
    echo "Usage: tests/ci/run-database-compose.sh mariadb|mysql" >&2
    exit 2
    ;;
esac

IFS=$'\t' read -r database_name family version image port test_database test_username test_password root_username root_password < <(
  bash tests/ci/run-php-command.sh tests/release-gate.php --print-database="${engine}"
)
if [[ "${database_name}" != "${engine}" ]]; then
  echo "Mandatory database manifest lookup failed for ${engine}." >&2
  exit 2
fi

if ! command -v docker >/dev/null || ! docker compose version >/dev/null 2>&1; then
  echo "Docker Compose is mandatory for the local ${engine} runtime proof." >&2
  exit 1
fi

compose=(docker compose -f compose.test-databases.yml --profile "${engine}")
cleanup() {
  "${compose[@]}" down --volumes --remove-orphans
}
trap cleanup EXIT INT TERM

case "${engine}" in
  mariadb)
    export TEST_MARIADB_IMAGE="${image}"
    export TEST_MARIADB_PORT="${port}"
    export TEST_MARIADB_DATABASE="${test_database}"
    export TEST_MARIADB_USERNAME="${test_username}"
    export TEST_MARIADB_PASSWORD="${test_password}"
    export TEST_MARIADB_ROOT_PASSWORD="${root_password}"
    ;;
  mysql)
    export TEST_MYSQL_IMAGE="${image}"
    export TEST_MYSQL_PORT_PUBLISHED="${port}"
    export TEST_MYSQL_DATABASE="${test_database}"
    export TEST_MYSQL_USERNAME="${test_username}"
    export TEST_MYSQL_PASSWORD="${test_password}"
    export TEST_MYSQL_ROOT_PASSWORD="${root_password}"
    ;;
esac

env -i PATH="${PATH}" HOME="${HOME}" "${compose[@]}" config --quiet
"${compose[@]}" up --detach --wait "${engine}"
if [[ -n "${TEST_PHP_DOCKER_IMAGE:-}" ]]; then
  export TEST_MYSQL_HOST=host.docker.internal
else
  export TEST_MYSQL_HOST=127.0.0.1
fi
export TEST_MYSQL_PORT="${port}"
export TEST_MYSQL_DATABASE="${test_database}"
export TEST_MYSQL_USERNAME="${test_username}"
export TEST_MYSQL_PASSWORD="${test_password}"
export TEST_MYSQL_ADMIN_USERNAME="${root_username}"
export TEST_MYSQL_ADMIN_PASSWORD="${root_password}"
export TEST_MYSQL_EXPECTED_FAMILY="${family}"
export TEST_MYSQL_EXPECTED_VERSION="${version}"
bash tests/ci/run-mysql.sh
