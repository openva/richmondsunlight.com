#!/bin/bash

# Log actions to a file, because CodeDeploy logging isn't detailed enough.
LOGFILE=/tmp/postdeploy.log
exec > >(tee -a "$LOGFILE") 2>&1
PS4='+[$(date -Iseconds)] ${BASH_SOURCE##*/}:${LINENO}: '
set -x
echo "$(date -Iseconds) postdeploy starting; DEPLOYMENT_GROUP_NAME='${DEPLOYMENT_GROUP_NAME:-}'"

# Set variables based on whether this is for the staging site or the production site.
if [ "$DEPLOYMENT_GROUP_NAME" == "RS-Web-Staging" ]
then
    SITE_PATH=/var/www/staging.richmondsunlight.com
    SITE_URL=staging.richmondsunlight.com
elif [ "$DEPLOYMENT_GROUP_NAME" == "RS-Web-Fleet" ]
then
    SITE_PATH=/var/www/richmondsunlight.com
    SITE_URL=richmondsunlight.com
else
    echo "Fatal error: No deployment group found" | tee -a "$LOGFILE"
    exit 1
fi

# Start by making everything owned by ubuntu:www-data
sudo chown -R ubuntu:www-data "$SITE_PATH"/htdocs/
sudo chmod -R g+w "$SITE_PATH"/htdocs/

# Files populated with secrets at deploy time must not be world-readable (the
# appspec sets everything to 755)
sudo chmod 640 "$SITE_PATH"/htdocs/includes/settings.inc.php
sudo chmod o-rwx "$SITE_PATH"/deploy/sphinx.conf "$SITE_PATH"/deploy/manticore.conf \
    "$SITE_PATH"/deploy/database_export.sh "$SITE_PATH"/deploy/postfix/sasl_passwd

# Make sure the cache directories exist and are world-writeable
mkdir -p "$SITE_PATH"/htdocs/cache/
mkdir -p "$SITE_PATH"/htdocs/rss/cache/
sudo chmod o+w "$SITE_PATH"/htdocs/cache/
sudo chmod o+w "$SITE_PATH"/htdocs/rss/cache/

# Set Memcached to start every time
sudo systemctl enable memcached

# Ensure that Memcached will listen to other RS servers.
sudo sed -i 's/-l 127.0.0.1/-l 0.0.0.0/' /etc/memcached.conf

# Keep Memcached's contents in a file, so that they (sessions, above all) survive restarts and
# reboots. See deploy/systemd/memcached-warm-restart.conf.
sudo install -d -o memcache -g memcache /var/lib/memcached
MEMCACHED_RESTART=0
if ! grep -q '^-e ' /etc/memcached.conf; then
    echo '-e /var/lib/memcached/memory_file' | sudo tee -a /etc/memcached.conf > /dev/null
    MEMCACHED_RESTART=1
fi
sudo mkdir -p /etc/systemd/system/memcached.service.d
if ! cmp -s "$SITE_PATH"/deploy/systemd/memcached-warm-restart.conf /etc/systemd/system/memcached.service.d/warm-restart.conf; then
    sudo cp "$SITE_PATH"/deploy/systemd/memcached-warm-restart.conf /etc/systemd/system/memcached.service.d/warm-restart.conf
    sudo systemctl daemon-reload
fi
# Memcached reads -e only when it starts. This first restart starts it empty (there's no saved
# file yet); every one after that keeps its contents.
if [[ "$MEMCACHED_RESTART" -eq 1 ]] && systemctl is-active --quiet memcached; then
    sudo systemctl restart memcached
fi

# Set up Apache, if need be.
SITE_SET_UP="$(sudo apache2ctl -S 2>&1 |grep -c " $SITE_URL ")"
if [ "$SITE_SET_UP" -eq "0" ]; then

    # Set up Apache
    sudo cp deploy/virtualhost-"$SITE_URL".txt /etc/apache2/sites-available/"$SITE_URL".conf
    sudo a2ensite "$SITE_URL"
    sudo a2enmod headers expires rewrite http2 ssl remoteip
    sudo systemctl reload apache2

    # Install a certificate
    sudo certbot --apache -d "$SITE_URL" --non-interactive --agree-tos --email jaquith@gmail.com --redirect

    # Create the cache directories, make them writable
    mkdir -p "$SITE_PATH"/htdocs/cache
    sudo chgrp www-data "$SITE_PATH"/htdocs/cache
    sudo chmod g+w -R "$SITE_PATH"/htdocs/cache

    mkdir -p "$SITE_PATH"/htdocs/rss/cache
    sudo chgrp www-data "$SITE_PATH"/htdocs/rss/cache
    sudo chmod g+w -R "$SITE_PATH"/htdocs/rss/cache
    
    mkdir -p "$SITE_PATH"/htdocs/photosynthesis/rss/cache
    sudo chgrp www-data "$SITE_PATH"/htdocs/photosynthesis/rss/cache
    sudo chmod g+w -R "$SITE_PATH"/htdocs/photosynthesis/rss/cache

fi

# If this is for production, then reindex the data and start Memcached
if [ "$DEPLOYMENT_GROUP_NAME" == "RS-Web-Fleet" ]
then
    # Set up the search engine: Manticore, if it's installed, or else Sphinx, which it's replacing
    # (see docs/manticore.md). The two can't be installed together, and switching from one to the
    # other is done by hand, not by deployment, so this sets up whichever it finds.
    #
    # Each engine and its indexer are started through systemd, not directly from this script.
    # Anything this script starts belongs to codedeploy-agent, as far as systemd is concerned, so
    # when the OOM killer killed Sphinx or the indexer, systemd stopped codedeploy-agent too, and
    # every deployment after that failed.
    #
    # Both rebuild two indexes: bills, nightly, and bills_delta, the last two days' changes, every
    # five minutes (see deploy/manticore.conf), with deploy/search-reindex.sh. Manticore also
    # rebuilds people and committees nightly.
    sudo install -m 755 "$SITE_PATH"/deploy/search-reindex.sh /usr/local/sbin/rs-search-reindex

    # What the indexer runs to get the video index's documents (see deploy/manticore.conf), in one
    # place for staging and production, which share searchd.
    sudo install -d -m 755 /usr/local/lib/rs-search
    sudo install -m 644 "$SITE_PATH"/deploy/video-documents.php \
        "$SITE_PATH"/htdocs/includes/class.VideoPassages.php /usr/local/lib/rs-search/

    # The five-minute rebuilds run only in legislative season or in session. The script works out
    # the season itself, but can't read settings.inc.php, so give it the session's start and end,
    # as PHP reads them. If this fails, the script assumes the legislature is busy.
    if SESSION_TIMES=$(php -r 'include $argv[1];
            echo strtotime(SESSION_START), " ", strtotime(SESSION_END);' \
            "$SITE_PATH"/htdocs/includes/settings.inc.php) \
        && [[ "$SESSION_TIMES" =~ ^[0-9]+\ [0-9]+$ ]]; then
        echo "$SESSION_TIMES" | sudo tee /etc/rs-search-reindex.session > /dev/null
    fi

    if [[ "$(dpkg-query -W -f='${db:Status-Status}' manticore 2>/dev/null)" == "installed" ]]; then

        # Copy over the configuration, readable by searchd and the indexer, which run as manticore.
        sudo cp "$SITE_PATH"/deploy/manticore.conf /etc/manticoresearch/manticore.conf
        sudo chown root:manticore /etc/manticoresearch/manticore.conf
        sudo chmod 640 /etc/manticoresearch/manticore.conf

        # Reindex on timers, rather than on every deployment, and not with Sphinx's, if they're
        # still there.
        sudo cp "$SITE_PATH"/deploy/systemd/manticore-reindex.service \
            "$SITE_PATH"/deploy/systemd/manticore-reindex.timer \
            "$SITE_PATH"/deploy/systemd/manticore-delta.service \
            "$SITE_PATH"/deploy/systemd/manticore-delta.timer /etc/systemd/system/
        sudo systemctl daemon-reload
        for timer in sphinx-reindex.timer sphinx-delta.timer; do
            sudo systemctl disable --now "$timer" 2> /dev/null || true
        done
        sudo systemctl enable --now manticore-reindex.timer manticore-delta.timer
        sudo systemctl enable manticore

        # If an index is missing (on a new server, there are none), build them all now (in about a
        # minute and a half), and wait for it: searchd serves a new index only once it restarts.
        # (Not with the delta service, which does nothing out of legislative season.)
        if [[ ! -f /var/lib/manticore/bills.sph || ! -f /var/lib/manticore/bills_delta.sph \
            || ! -f /var/lib/manticore/people.sph || ! -f /var/lib/manticore/committees.sph \
            || ! -f /var/lib/manticore/videos.sph || ! -f /var/lib/manticore/videos_delta.sph ]]; then
            sudo systemctl start manticore-reindex.service
        fi
        sudo systemctl restart manticore

    else

        # Copy over the Sphinx configuration
        sudo cp "$SITE_PATH"/deploy/sphinx.conf /etc/sphinxsearch/sphinx.conf
        if getent group sphinxsearch > /dev/null; then
            sudo chown root:sphinxsearch /etc/sphinxsearch/sphinx.conf
            sudo chmod 640 /etc/sphinxsearch/sphinx.conf
        fi

        # Reindex on timers, rather than on every deployment, and not with Manticore's, if they're
        # there (after going back to Sphinx).
        sudo cp "$SITE_PATH"/deploy/systemd/sphinx-reindex.service "$SITE_PATH"/deploy/systemd/sphinx-reindex.timer \
            "$SITE_PATH"/deploy/systemd/sphinx-delta.service "$SITE_PATH"/deploy/systemd/sphinx-delta.timer \
            /etc/systemd/system/
        sudo systemctl daemon-reload
        for timer in manticore-reindex.timer manticore-delta.timer; do
            sudo systemctl disable --now "$timer" 2> /dev/null || true
        done

        # If there's an index of bills but not yet of recent changes, rebuild both (in about 70
        # seconds), before restarting Sphinx, which serves a new index only once it restarts. (Not
        # with the delta service, which does nothing out of legislative season.)
        if [[ -f /var/lib/sphinxsearch/data/bills.sph && ! -f /var/lib/sphinxsearch/data/bills_delta.sph ]]; then
            sudo systemctl start sphinx-reindex.service
        fi
        sudo systemctl restart sphinxsearch
        sudo systemctl enable --now sphinx-reindex.timer sphinx-delta.timer

        # But if there's no index at all (a new server), build one now, without waiting for it.
        if [[ ! -f /var/lib/sphinxsearch/data/bills.sph ]]; then
            sudo systemctl start --no-block sphinx-reindex.service
        fi

    fi

    if ! systemctl is-active --quiet memcached; then
        sudo systemctl start memcached
    fi
    
fi

# Populate the template with the list of legislators. If that fails, keep the menu that's there,
# because an empty one breaks the whole site's menu. (What it did write is left in the .new file.)
MENU_FILE="$SITE_PATH"/htdocs/includes/templates/legislators.html
if php "$SITE_PATH"/deploy/generate_menu.php > "$MENU_FILE.new" && [[ -s "$MENU_FILE.new" ]]; then
    mv "$MENU_FILE.new" "$MENU_FILE"
else
    echo "Warning: Could not generate the legislators menu, so the existing one was kept." >&2
fi

# Report missing legislator photos
if [ "$DEPLOYMENT_GROUP_NAME" == "RS-Web-Fleet" ]
then
    php "$SITE_PATH"/deploy/photo-check.php
fi

# Expire the cached template
echo "delete template-new" | nc -N localhost 11211  || true

# Regenerate sitemaps, but only in production
if [ "$DEPLOYMENT_GROUP_NAME" == "RS-Web-Fleet" ]
then
    php "$SITE_PATH"/deploy/generate_sitemaps.php
fi

# Instruct web crawlers to avoid the staging site
if [ "$DEPLOYMENT_GROUP_NAME" == "RS-Web-Staging" ]
then
    cp "$SITE_PATH"/deploy/staging-robots.txt "$SITE_PATH"/htdocs/robots.txt
fi
