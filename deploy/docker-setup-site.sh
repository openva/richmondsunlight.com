#!/bin/bash

cd /var/www/ || exit 1

# What this image calls html, we call htdocs
if [ -f html ]; then
    rmdir html
    ln -s htdocs html
fi

cd htdocs || exit 1

# Set the include path.
if [ "$(grep include_path .htaccess | grep -vc "#")" -eq 0 ]; then
	echo 'php_value include_path ".:includes/"' >> .htaccess
fi

# Have PHP report errors.
if [ "$(grep error_reporting .htaccess | grep -vc "#")" -eq 0 ]; then
	echo 'php_value error_reporting 32767' >> .htaccess
fi

# Show errors in the browser for easier debugging inside Docker.
if [ "$(grep display_errors .htaccess | grep -vc "#")" -eq 0 ]; then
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
[ -s "$NVM_DIR/nvm.sh" ] && \. "$NVM_DIR/nvm.sh"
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

# Create a test admin password for the HTTP-Basic-protected /admin/ directory.
# The .htaccess hardcodes the path as /var/www/richmondsunlight.com/htdocs/admin/.users;
# create the file there so Apache can validate credentials. Password is "password123".
mkdir -p /var/www/richmondsunlight.com/htdocs/admin
htpasswd -bc /var/www/richmondsunlight.com/htdocs/admin/.users admin password123

# Note: Test users are now loaded as part of the initial database.sql file,
# not via load-test-users.sh, to ensure consistency with the database initialization

# Set up Sphinx and start it
echo "START=yes" | tee /etc/default/sphinxsearch
cp deploy/sphinx.conf /etc/sphinxsearch/sphinx.conf
sed -i -e "s|{PDO_SERVER}|db|g" /etc/sphinxsearch/sphinx.conf
sed -i -e "s|{PDO_USERNAME}|ricsun|g" /etc/sphinxsearch/sphinx.conf
sed -i -e "s|{PDO_PASSWORD}|password|g" /etc/sphinxsearch/sphinx.conf
sed -i -e "s|{MYSQL_DATABASE}|richmondsunlight|g" /etc/sphinxsearch/sphinx.conf

# Build the index before starting searchd if none exists; otherwise rotate while it's running.
mkdir -p /var/lib/sphinxsearch/data
if [[ -f /var/lib/sphinxsearch/data/bills.sph ]]; then
    service sphinxsearch start
    indexer --all --rotate || indexer --all
else
    indexer --all
    service sphinxsearch start
fi
