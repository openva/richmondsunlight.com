#!/usr/bin/env bash
#==================================================================================
# Measure what code the site's pages run while the tests request them, which PHPUnit
# can't see. Run within the web container, by docker-tests.sh:
#
#   request-coverage.sh start   Delete the last run's records, and start recording
#   request-coverage.sh stop    Stop recording
#   request-coverage.sh merge   Add what was recorded to PHPUnit's coverage report
#
# Pages are slower while it's recording, so it's on only for the tests.
#==================================================================================
set -euo pipefail

directory="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
coverage="$(cd "$directory/../../.." && pwd)/coverage"
apache_conf=/etc/apache2/conf-enabled/request-coverage.conf

case "${1:-}" in
    start)
        if ! php -m | grep -qx pcov; then
            echo "PCOV isn't installed, so web requests' coverage won't be measured." >&2
            exit 0
        fi
        rm -rf "$coverage/requests" "$coverage/requests.cov" "$coverage/phpunit.cov" "$coverage/html"
        mkdir -p "$coverage/requests"
        # Apache's user writes here
        chmod 777 "$coverage/requests"
        # OPcache is off because its optimizations remove lines that PCOV would otherwise report
        cat > "$apache_conf" <<EOF
php_admin_value auto_prepend_file $directory/record-request.php
php_admin_flag opcache.enable off
EOF
        apache2ctl graceful
        ;;
    stop)
        if [[ -f "$apache_conf" ]]; then
            rm -f "$apache_conf"
            apache2ctl graceful
        fi
        ;;
    merge)
        php "$directory/merge.php"
        ;;
    *)
        echo "Usage: $0 start|stop|merge" >&2
        exit 1
        ;;
esac
