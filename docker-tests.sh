#!/usr/bin/env bash

set -euo pipefail

COMPOSE_BINARY=${DOCKER_COMPOSE:-"docker compose"}
WEB_SERVICE=${WEB_SERVICE:-web}
CONTAINER_NAME=${CONTAINER_NAME:-rs_web}
ZAP_TARGET=${ZAP_TARGET:-http://rs_web}
ZAP_FAIL_LEVEL_RAW=${ZAP_FAIL_LEVEL:-WARN}
ZAP_BASELINE_MINUTES=${ZAP_BASELINE_MINUTES:-1}
ZAP_REPORT_DIR=${ZAP_REPORT_DIR:-$(pwd)/zap-reports}
ZAP_REPORT_JSON=${ZAP_REPORT_JSON:-/zap/wrk/zap-baseline.json}
ZAP_REPORT_HTML=${ZAP_REPORT_HTML:-/zap/wrk/zap-baseline.html}

FULL_SCAN=false
RUN_BROWSER=true
RUN_LOCAL=false
while [[ $# -gt 0 ]]; do
  case "$1" in
    --zap-full-scan)
      FULL_SCAN=true
      shift
      ;;
    --no-browser-tests)
      RUN_BROWSER=false
      shift
      ;;
    --local)
      RUN_LOCAL=true
      shift
      ;;
    *)
      echo "Unknown argument: $1" >&2
      exit 1
      ;;
  esac
done

# Execute test suite inside the running container (service name required for exec)
$COMPOSE_BINARY exec "${WEB_SERVICE}" /var/www/deploy/tests/run-all.sh

# Optionally run the local PHPUnit test suite (requires local SQL data loaded into the DB)
if [ "${RUN_LOCAL}" = true ]; then
  echo "Running local PHPUnit test suite..."
  $COMPOSE_BINARY exec "${WEB_SERVICE}" \
    /var/www/htdocs/includes/vendor/bin/phpunit \
    --configuration /var/www/phpunit.xml \
    --testsuite local
fi

# Run API tests from the host (requires docker access)
./api/deploy/run_tests.sh

# Ensure the specific container is running (compose ps gives container names when container_name is set)
if ! $COMPOSE_BINARY ps --format '{{.Name}}' | grep -q "^${CONTAINER_NAME}$"; then
    echo "Container '${CONTAINER_NAME}' is not running. Please start docker compose before running tests." >&2
    exit 1
fi

# Ensure DB container is running
if ! $COMPOSE_BINARY ps --format '{{.Name}}' | grep -q "^rs_db$"; then
    echo "Container 'rs_db' is not running. Please start docker compose before running tests." >&2
    exit 1
fi

# Note: Test users are now loaded as part of the initial database.sql file during docker-run.sh,
# not via load-test-users.sh, to ensure consistency with the database initialization

mkdir -p "${ZAP_REPORT_DIR}"
# Remove the last scan's report, so that it can't be mistaken for this one's
rm -f "${ZAP_REPORT_DIR}/$(basename "${ZAP_REPORT_JSON}")"

# Normalize and validate ZAP fail level
ZAP_FAIL_LEVEL=$(echo "${ZAP_FAIL_LEVEL_RAW}" | tr '[:lower:]' '[:upper:]')
case "${ZAP_FAIL_LEVEL}" in
  PASS|IGNORE|INFO|WARN|FAIL) ;;
  *)
    echo "Invalid ZAP_FAIL_LEVEL '${ZAP_FAIL_LEVEL_RAW}'. Use one of PASS, IGNORE, INFO, WARN, FAIL." >&2
    exit 1
    ;;
esac

# Run the browser-based interaction tests. (Its exit status is the tests'.)
run_playwright() {
  echo "Running Playwright browser interaction tests..."
  export PLAYWRIGHT_API_BASE_URL=${PLAYWRIGHT_API_BASE_URL:-http://rs_api}
  if [ "${CI:-}" = true ]; then
    # Use the browsers that come in the Playwright image, rather than downloading them again on
    # every run. (Its version matches @playwright/test's; see docker-compose.yml.) CI is passed
    # along, because playwright.config.js uses more workers in CI.
    $COMPOSE_BINARY run --rm \
      -e CI=true \
      -e PLAYWRIGHT_BASE_URL="${ZAP_TARGET}" \
      -e PLAYWRIGHT_API_BASE_URL="${PLAYWRIGHT_API_BASE_URL}" \
      --workdir /workspace/deploy/browser-tests \
      playwright bash -lc "npm ci --ignore-scripts && npx playwright test"
  else
    # Locally, keep the browsers in .pw-browsers, which persists between runs.
    HOST_PW_BROWSERS_PATH=${PLAYWRIGHT_BROWSERS_PATH:-$(pwd)/.pw-browsers}
    CONTAINER_PW_BROWSERS_PATH=/workspace/.pw-browsers
    mkdir -p "${HOST_PW_BROWSERS_PATH}"
    $COMPOSE_BINARY run --rm \
      -e PLAYWRIGHT_BASE_URL="${ZAP_TARGET}" \
      -e PLAYWRIGHT_BROWSERS_PATH="${CONTAINER_PW_BROWSERS_PATH}" \
      -e PLAYWRIGHT_API_BASE_URL="${PLAYWRIGHT_API_BASE_URL}" \
      -v "${HOST_PW_BROWSERS_PATH}:${CONTAINER_PW_BROWSERS_PATH}" \
      --workdir /workspace/deploy/browser-tests \
      playwright bash -lc "npm ci --ignore-scripts && npx playwright install chromium && npx playwright test"
  fi
}

# Run an OWASP ZAP scan against the site: "baseline" or "full". (Its exit status is the scan's.)
#
# ZAP itself is told not to fail on warnings (-I), because its only way of allowing a finding is to
# ignore its whole scan rule (every CSP problem, for instance). Instead, once it's done,
# deploy/tests/check-zap-alerts.sh fails the build for any finding rated Low risk or higher that
# isn't in deploy/tests/zap-allowed-alerts.txt, which lists the few that are allowed, and why.
# (ZAP_FAIL_LEVEL is only the lowest level of finding that ZAP lists in its output.)
run_zap() {
  local script=zap-baseline.py
  if [ "$1" = full ]; then script=zap-full-scan.py; fi
  echo "Running OWASP ZAP $1 scan against ${ZAP_TARGET} (listing ${ZAP_FAIL_LEVEL}+ alerts)..."
  $COMPOSE_BINARY run --rm --entrypoint="" -v "${ZAP_REPORT_DIR}:/zap/wrk" owasp_zap \
    "${script}" \
      -t "${ZAP_TARGET}" \
      -m "${ZAP_BASELINE_MINUTES}" \
      -I \
      -J "${ZAP_REPORT_JSON}" \
      -r "${ZAP_REPORT_HTML}" \
      -l "${ZAP_FAIL_LEVEL}"
}

# The baseline scan only spiders the site (GETs), so it runs alongside the Playwright tests, and
# its output is shown once they're done. The full scan attacks forms, which would change what the
# tests find, so it runs after them. Either way, both run, and either failing fails this.
PLAYWRIGHT_STATUS=0
ZAP_STATUS=0
if [ "${FULL_SCAN}" = true ]; then
  if [ "${RUN_BROWSER}" = true ]; then
    run_playwright || PLAYWRIGHT_STATUS=$?
  else
    echo "Skipping Playwright browser interaction tests (disabled)."
  fi
  run_zap full || ZAP_STATUS=$?
else
  ZAP_LOG=$(mktemp)
  run_zap baseline > "${ZAP_LOG}" 2>&1 &
  ZAP_PID=$!
  if [ "${RUN_BROWSER}" = true ]; then
    run_playwright || PLAYWRIGHT_STATUS=$?
  else
    echo "Skipping Playwright browser interaction tests (disabled)."
  fi
  wait "${ZAP_PID}" || ZAP_STATUS=$?
  cat "${ZAP_LOG}"
  rm -f "${ZAP_LOG}"
fi

if [ "${PLAYWRIGHT_STATUS}" -ne 0 ]; then
  echo "The Playwright tests failed (exit status ${PLAYWRIGHT_STATUS})." >&2
fi
if [ "${ZAP_STATUS}" -ne 0 ]; then
  echo "The ZAP scan failed (exit status ${ZAP_STATUS})." >&2
fi
if [ "${PLAYWRIGHT_STATUS}" -ne 0 ] || [ "${ZAP_STATUS}" -ne 0 ]; then
  exit 1
fi
echo "ZAP scan complete. Reports available in ${ZAP_REPORT_DIR}."

# Fail if the scan found anything that isn't allowed. The JSON report that ZAP wrote to
# ${ZAP_REPORT_JSON}, in its container, is in ${ZAP_REPORT_DIR} here.
./deploy/tests/check-zap-alerts.sh "${ZAP_REPORT_DIR}/$(basename "${ZAP_REPORT_JSON}")"

echo "All tests completed successfully."
