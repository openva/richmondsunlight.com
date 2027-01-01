#!/usr/bin/env bash

set -euo pipefail

COMPOSE_BINARY=${DOCKER_COMPOSE:-"docker compose"}
WEB_SERVICE=${WEB_SERVICE:-web}
CONTAINER_NAME=${CONTAINER_NAME:-rs_web}
# The site, as the browser tests reach it. (Their login cookies are set for rs_web.)
PLAYWRIGHT_BASE_URL=${PLAYWRIGHT_BASE_URL:-http://rs_web}
# The same site, as ZAP reaches it: by the web service's name, because ZAP doesn't follow links on a
# host whose name has an underscore, like rs_web, and so would scan only the home page.
ZAP_TARGET=${ZAP_TARGET:-http://web}
ZAP_REPORT_DIR=${ZAP_REPORT_DIR:-$(pwd)/zap-reports}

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

# Measure what code the pages run while the tests request them, and add it to PHPUnit's coverage report
# (see deploy/tests/coverage/request-coverage.sh). This never fails the tests: without it, the report
# has PHPUnit's coverage alone. It's also done on exit, so that it's turned off if a test fails.
REQUEST_COVERAGE=/var/www/deploy/tests/coverage/request-coverage.sh
MEASURING=false
finish_coverage() {
  if [[ "${MEASURING}" = true ]]; then
    MEASURING=false
    $COMPOSE_BINARY exec -T "${WEB_SERVICE}" "${REQUEST_COVERAGE}" stop ||
      echo "Warning: couldn't stop measuring web requests' coverage." >&2
    $COMPOSE_BINARY exec -T "${WEB_SERVICE}" "${REQUEST_COVERAGE}" merge ||
      echo "Warning: couldn't add web requests' coverage to the report." >&2
  fi
}
trap finish_coverage EXIT
MEASURING=true
$COMPOSE_BINARY exec -T "${WEB_SERVICE}" "${REQUEST_COVERAGE}" start ||
  echo "Warning: couldn't start measuring web requests' coverage." >&2

# Execute test suite inside the running container (service name required for exec)
$COMPOSE_BINARY exec "${WEB_SERVICE}" /var/www/deploy/tests/run-all.sh

# Optionally run the local PHPUnit test suite (requires local SQL data loaded into the DB)
if [[ "${RUN_LOCAL}" = true ]]; then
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

# Run browser-based interaction tests
if [[ "${RUN_BROWSER}" = true ]]; then
  echo "Running Playwright browser interaction tests..."
  export PLAYWRIGHT_API_BASE_URL=${PLAYWRIGHT_API_BASE_URL:-http://rs_api}
  if [[ "${CI:-}" = true ]]; then
    # Use the browsers that come in the Playwright image, rather than downloading them again on
    # every run. (Its version matches @playwright/test's; see docker-compose.yml.)
    $COMPOSE_BINARY run --rm \
      -e PLAYWRIGHT_BASE_URL="${PLAYWRIGHT_BASE_URL}" \
      -e PLAYWRIGHT_API_BASE_URL="${PLAYWRIGHT_API_BASE_URL}" \
      --workdir /workspace/deploy/browser-tests \
      playwright bash -lc "npm ci --ignore-scripts && npx playwright test"
  else
    # Locally, keep the browsers in .pw-browsers, which persists between runs.
    HOST_PW_BROWSERS_PATH=${PLAYWRIGHT_BROWSERS_PATH:-$(pwd)/.pw-browsers}
    CONTAINER_PW_BROWSERS_PATH=/workspace/.pw-browsers
    mkdir -p "${HOST_PW_BROWSERS_PATH}"
    $COMPOSE_BINARY run --rm \
      -e PLAYWRIGHT_BASE_URL="${PLAYWRIGHT_BASE_URL}" \
      -e PLAYWRIGHT_BROWSERS_PATH="${CONTAINER_PW_BROWSERS_PATH}" \
      -e PLAYWRIGHT_API_BASE_URL="${PLAYWRIGHT_API_BASE_URL}" \
      -v "${HOST_PW_BROWSERS_PATH}:${CONTAINER_PW_BROWSERS_PATH}" \
      --workdir /workspace/deploy/browser-tests \
      playwright bash -lc "npm ci --ignore-scripts && npx playwright install chromium && npx playwright test"
  fi
else
  echo "Skipping Playwright browser interaction tests (disabled)."
fi

# Before the security scan, which loads pages without testing that they're right
finish_coverage

mkdir -p "${ZAP_REPORT_DIR}"
# Remove the last scan's report, so that it can't be mistaken for this one's
rm -f "${ZAP_REPORT_DIR}/zap-report.json" "${ZAP_REPORT_DIR}/zap-report.html"

# Run an OWASP ZAP scan against the site: the baseline (deploy/tests/zap-baseline.yaml), which only
# looks at the pages, or, with --zap-full-scan, the full scan (deploy/tests/zap-full.yaml), which
# also attacks them. Each is a ZAP automation plan, which writes its reports into ZAP_REPORT_DIR.
#
# A plan doesn't fail because of what ZAP finds, because ZAP's only way of allowing a finding is to
# ignore its whole scan rule (every CSP problem, for instance). Instead, once it's done,
# deploy/tests/check-zap-alerts.sh fails the build for any finding rated Low risk or higher that
# isn't in deploy/tests/zap-allowed-alerts.txt, which lists the few that are allowed, and why.
#
# ZAP's image comes with only its release-quality scan rules, so ZAP first downloads its beta rules
# (as its zap-baseline.py and zap-full-scan.py scripts do), which include some that matter here,
# such as Source Code Disclosure (PHP sent to the browser, not run).
if [[ "${FULL_SCAN}" = true ]]; then
  ZAP_SCAN=full
  ZAP_ADDONS=(-addoninstall pscanrulesBeta -addoninstall ascanrulesBeta)
else
  ZAP_SCAN=baseline
  ZAP_ADDONS=(-addoninstall pscanrulesBeta)
fi
echo "Running OWASP ZAP ${ZAP_SCAN} scan against ${ZAP_TARGET}..."
$COMPOSE_BINARY run --rm --entrypoint="" \
  -e ZAP_TARGET="${ZAP_TARGET}" \
  -v "${ZAP_REPORT_DIR}:/zap/wrk" \
  -v "$(pwd)/deploy/tests/zap-${ZAP_SCAN}.yaml:/zap/plan.yaml:ro" \
  owasp_zap zap.sh -cmd -addonupdate "${ZAP_ADDONS[@]}" -autorun /zap/plan.yaml
echo "ZAP ${ZAP_SCAN} scan complete. Reports available in ${ZAP_REPORT_DIR}."

# Fail if the scan found anything that isn't allowed.
./deploy/tests/check-zap-alerts.sh "${ZAP_REPORT_DIR}/zap-report.json"

echo "All tests completed successfully."
