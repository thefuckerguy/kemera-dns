#!/usr/bin/env bash

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
cd "${root}"

if ! command -v docker >/dev/null 2>&1 || ! docker compose version >/dev/null 2>&1; then
  echo "RELEASE_GATE_FAIL: Docker and Docker Compose v2 are mandatory." >&2
  exit 1
fi

bootstrap_image="php:8.3-cli"
read_manifest() {
  docker run --rm --volume "${root}:/app:ro" --workdir /app "${bootstrap_image}" php "$@"
}

php_versions="$(read_manifest -r '$m=json_decode(file_get_contents("tests/mandatory-suites.json"),true,64,JSON_THROW_ON_ERROR); foreach($m["supported_php"] as $v){echo $v,"\n";}')"
database_engines="$(read_manifest -r '$m=json_decode(file_get_contents("tests/mandatory-suites.json"),true,64,JSON_THROW_ON_ERROR); foreach($m["database_matrix"] as $d){echo $d["name"],"\n";}')"
if [[ -z "${php_versions}" || -z "${database_engines}" ]]; then
  echo "RELEASE_GATE_FAIL: mandatory matrix is empty." >&2
  exit 1
fi

report_root="build/reports/docker-matrix-$(date -u +%Y%m%d%H%M%S)-$$"
release_name="${RELEASE_NAME:-v$(tr -d '\r\n' < VERSION)}"
collector_image=""
matrix_failed=0

while IFS= read -r php_version; do
  [[ -n "${php_version}" ]] || continue
  compact_version="${php_version/.}"
  image="vpn-cabinet-release-gate-php${compact_version}:local"
  docker build \
    --build-arg "PHP_VERSION=${php_version}" \
    --file tests/ci/Dockerfile.php-release-gate \
    --tag "${image}" \
    tests/ci
  collector_image="${image}"

  if ! TEST_PHP_DOCKER_IMAGE="${image}" \
    TEST_RELEASE_REPORT_DIR="${report_root}/php${compact_version}-sqlite" \
      bash tests/ci/run-sqlite.sh; then
    matrix_failed=1
  fi

  while IFS= read -r engine; do
    [[ -n "${engine}" ]] || continue
    if ! TEST_PHP_DOCKER_IMAGE="${image}" \
      TEST_RELEASE_REPORT_DIR="${report_root}/php${compact_version}-${engine}" \
        bash tests/ci/run-database-compose.sh "${engine}"; then
      matrix_failed=1
    fi
  done <<< "${database_engines}"
done <<< "${php_versions}"

if [[ -z "${collector_image}" ]]; then
  echo "RELEASE_GATE_FAIL: no PHP matrix image was built." >&2
  exit 1
fi

collector_exit=0
TEST_PHP_DOCKER_IMAGE="${collector_image}" \
  bash tests/ci/run-php-command.sh \
      tests/ci/collect-release-gate.php \
      "--reports-dir=${report_root}" \
      --output=build/release-gate.json \
      "--release=${release_name}" \
  || collector_exit=$?

if [[ "${matrix_failed}" -eq 0 && "${collector_exit}" -eq 0 ]]; then
  echo "RELEASE_GATE_PASS"
  exit 0
fi
echo "RELEASE_GATE_FAIL: canonical evidence is build/release-gate.json" >&2
exit 1
