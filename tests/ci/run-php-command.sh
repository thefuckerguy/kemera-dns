#!/usr/bin/env bash

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${root}"

if [[ -z "${TEST_PHP_DOCKER_IMAGE:-}" ]]; then
  php_command="${TEST_PHP_BINARY:-php}"
  exec "${php_command}" "$@"
fi

if ! command -v docker >/dev/null 2>&1; then
  echo "Docker is mandatory for TEST_PHP_DOCKER_IMAGE=${TEST_PHP_DOCKER_IMAGE}." >&2
  exit 1
fi

docker_arguments=(
  run --rm
  --user "$(id -u):$(id -g)"
  --add-host=host.docker.internal:host-gateway
  --volume "${root}:/app"
  --workdir /app
  --env HOME=/tmp
  --env GIT_CONFIG_COUNT=1
  --env GIT_CONFIG_KEY_0=safe.directory
  --env GIT_CONFIG_VALUE_0=/app
)

forwarded_environment=(
  RELEASE_TAG_COMMIT_SHA
  RELEASE_BUILD_COMMIT_SHA
  RELEASE_MANIFEST_COMMIT_SHA
  RELEASE_MANIFEST_DIGEST
  RELEASE_NAME
  RELEASE_TAG
  TEST_LEGACY_RELEASE_ARCHIVE
  TEST_RELEASE_REPORT_DIR
  TEST_MYSQL_HOST
  TEST_MYSQL_PORT
  TEST_MYSQL_DATABASE
  TEST_MYSQL_USERNAME
  TEST_MYSQL_PASSWORD
  TEST_MYSQL_ADMIN_USERNAME
  TEST_MYSQL_ADMIN_PASSWORD
  TEST_MYSQL_EXPECTED_FAMILY
  TEST_MYSQL_EXPECTED_VERSION
)
for variable in "${forwarded_environment[@]}"; do
  if printenv "${variable}" >/dev/null 2>&1; then
    docker_arguments+=(--env "${variable}")
  fi
done

exec docker "${docker_arguments[@]}" "${TEST_PHP_DOCKER_IMAGE}" php "$@"
