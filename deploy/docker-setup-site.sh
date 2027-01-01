#!/bin/bash

cd /var/www/ || exit 1

# What this image calls html, we call htdocs
if [[ -f html ]]; then
    rmdir html
    ln -s htdocs html
fi

cd htdocs || exit 1

# Set the include path.
if [[ "$(grep include_path .htaccess | grep -vc "#")" -eq 0 ]]; then
	echo 'php_value include_path ".:includes/"' >> .htaccess
fi

# Have PHP report errors.
if [[ "$(grep error_reporting .htaccess | grep -vc "#")" -eq 0 ]]; then
	echo 'php_value error_reporting 32767' >> .htaccess
fi

# Show errors in the browser for easier debugging inside Docker.
if [[ "$(grep display_errors .htaccess | grep -vc "#")" -eq 0 ]]; then
	echo 'php_flag display_errors On' >> .htaccess
fi

# Ensure the app can write logs during tests.
mkdir -p /var/www/htdocs/logs
chown -R www-data:www-data /var/www/htdocs/logs
chmod -R 775 /var/www/htdocs/logs

cd /var/www/ || exit 1

# This keeps Composer from balking at the permissions of the directory
git config --global --add safe.directory /var/www

# Install Composer dependencies
composer install

# Install Node
curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/v0.40.1/install.sh | bash
# shellcheck source=/dev/null
source ~/.bashrc
export NVM_DIR="$HOME/.nvm"
# shellcheck source=/dev/null
[[ -s "$NVM_DIR/nvm.sh" ]] && \. "$NVM_DIR/nvm.sh"
# Node 20 is the current LTS version with long-term support until 2026
nvm install 20

# Install Node dependencies
(cd htdocs/js/vendor && npm run build)

# Move over the settings file.
cp deploy/settings-docker.inc.php htdocs/includes/settings.inc.php

# Choose the highlights of the test fixtures' day (deploy/mysql/day-page-fixtures.sql), which the
# browser tests expect. In production, rs-machine does this for every day.
php deploy/day-highlights.php 2026-01-26 || echo "Couldn't choose the highlights of the fixtures' day."

# Create a directory for the PHP error log (see settings-docker.inc.php), writable by Apache.
mkdir -p logs
chmod 777 logs

# Create the directory for the sessions database (see settings-docker.inc.php), writable by Apache.
install -d -o www-data -g www-data -m 750 /var/lib/rs-sessions

# Create a test admin password for the HTTP-Basic-protected /admin/ directory.
# The .htaccess hardcodes the path as /var/www/richmondsunlight.com/htdocs/admin/.users;
# create the file there so Apache can validate credentials. Password is "password123".
mkdir -p /var/www/richmondsunlight.com/htdocs/admin
htpasswd -bc /var/www/richmondsunlight.com/htdocs/admin/.users admin password123

# Note: Test users are now loaded as part of the initial database.sql file,
# not via load-test-users.sh, to ensure consistency with the database initialization

# Set up Manticore, the search engine, and start it. (The package's only init scripts are for
# systemd, which this container lacks, so searchd is started directly.)
cp deploy/manticore.conf /etc/manticoresearch/manticore.conf
sed -i -e "s|{PDO_SERVER}|db|g" /etc/manticoresearch/manticore.conf
sed -i -e "s|{PDO_USERNAME}|ricsun|g" /etc/manticoresearch/manticore.conf
sed -i -e "s|{PDO_PASSWORD}|password|g" /etc/manticoresearch/manticore.conf
sed -i -e "s|{MYSQL_DATABASE}|richmondsunlight|g" /etc/manticoresearch/manticore.conf

# Build the indexes (see deploy/manticore.conf) with the script the server's timers use, before starting searchd if any is missing,
# since searchd serves a new index only once it starts; otherwise rotate them while it's running.
mkdir -p /var/lib/manticore /var/log/manticore /run/manticore
install -m 755 deploy/search-reindex.sh /usr/local/sbin/rs-search-reindex
install -d -m 755 /usr/local/lib/rs-search
install -m 644 deploy/video-documents.php htdocs/includes/class.VideoPassages.php /usr/local/lib/rs-search/
if [[ -f /var/lib/manticore/bills.sph && -f /var/lib/manticore/bills_delta.sph \
    && -f /var/lib/manticore/people.sph && -f /var/lib/manticore/committees.sph \
    && -f /var/lib/manticore/suggestions.sph && -f /var/lib/manticore/spelling.sph \
    && -f /var/lib/manticore/videos.sph && -f /var/lib/manticore/videos_delta.sph ]]; then
    pgrep -x searchd > /dev/null || searchd
    rs-search-reindex nightly
else
    if pgrep -x searchd > /dev/null; then
        pkill -x searchd
        while pgrep -x searchd > /dev/null; do sleep 0.5; done
    fi
    rm -f /run/manticore/searchd.pid
    rs-search-reindex nightly
    searchd
fi
