#!/bin/bash

# If the site doesn't already exist, then this is a fresh server.
SITE_SET_UP="$(sudo apache2ctl -S |grep -c richmondsunlight.com)"
if [[ "$SITE_SET_UP" -eq "0" ]]; then

    # Set the timezone to Eastern
    sudo cp /usr/share/zoneinfo/US/Eastern /etc/localtime
    
    # Add swap space, if it doesn't exist
    if [[ "$(grep -c swap /etc/fstab)" -eq "0" ]]; then
        sudo /bin/dd if=/dev/zero of=/var/swap.1 bs=1M count=1024
        sudo /sbin/mkswap /var/swap.1
        sudo chmod 600 /var/swap.1
        sudo /sbin/swapon /var/swap.1
        echo "/var/swap.1   swap    swap    defaults        0   0" | sudo tee -a /etc/fstab
    fi

    # Install all packages.
    sudo apt update
    sudo DEBIAN_FRONTEND=noninteractive apt -y upgrade
    sudo DEBIAN_FRONTEND=noninteractive apt install -y apache2 curl geoip-database git gzip \
    unzip openssl mysql-client memcached \
    php php-mysql php-curl php-mbstring php-xml php-memcached php-gd php-sqlite3 \
    wget certbot \
    python3-certbot-apache imagemagick

    # Install Codedeploy
    # OK well this doesn't make any sense, because Codedeploy has to be installed before this
    # script can run. So this section will never be run.
    if [[ ! -d /opt/codedeploy-agent/ ]]; then
        sudo apt install -y ruby
        wget https://aws-codedeploy-us-east-1.s3.amazonaws.com/latest/install
        chmod +x ./install
        sudo ./install auto
        rm install
    fi

    # Set up mail relay to AWS SES
    sudo DEBIAN_FRONTEND=noninteractive apt install -y postfix mailutils
    sudo cp deploy/postfix/* /etc/postfix/
    sudo newaliases

    # Then set up the SES SMTP credentials in Postfix
    sudo mv sasl_passwd /etc/postfix/sasl_passwd
    sudo chown root:root /etc/postfix/sasl_passwd
    sudo chmod 0600 /etc/postfix/sasl_passwd

    # Create hashmap database
    sudo postmap hash:/etc/postfix/sasl_passwd
    sudo chown root:root /etc/postfix/sasl_passwd.db
    sudo chmod 0600 /etc/postfix/sasl_passwd.db

    sudo postmap /etc/postfix/generic
    sudo chmod 600 /etc/postfix/generic
    sudo chown root:root /etc/postfix/generic

    # Tell Postfix where to find the SES certificate
    sudo postconf -e 'smtp_tls_CAfile = /etc/ssl/certs/ca-certificates.crt'

    # Restart Postfix
    sudo service postfix restart

    # Install Manticore, the search engine, from its own repository, at the version tested (see
    # docs/manticore.md and deploy/Web.Dockerfile). Its indexer loads libmysqlclient21 (on Ubuntu;
    # Debian's build loads libmariadb3), which it doesn't depend on. postdeploy.sh configures it,
    # builds its index, and starts it.
    wget -q https://repo.manticoresearch.com/manticore-repo.noarch.deb
    sudo apt install -y ./manticore-repo.noarch.deb
    rm manticore-repo.noarch.deb
    sudo apt update
    sudo DEBIAN_FRONTEND=noninteractive apt install -y manticore=32.1.3-26112010-9d4cd4df2 libmysqlclient21

fi

# Remove a copy of phpMyAdmin that the deployment didn't install (one installed by hand, before
# deploy/phpmyadmin/install.sh), so that none of its files are left among the new release's. Those
# the deployment installs, it replaces itself.
case "${DEPLOYMENT_GROUP_NAME:-}" in
    RS-Web-Staging) PMA_PATH=/var/www/staging.richmondsunlight.com/htdocs/admin/phpmyadmin ;;
    RS-Web-Fleet) PMA_PATH=/var/www/richmondsunlight.com/htdocs/admin/phpmyadmin ;;
    *) PMA_PATH= ;;
esac
if [[ -n "$PMA_PATH" && -d "$PMA_PATH" && ! -f "$PMA_PATH/.deployed-version" ]]; then
    sudo rm -rf "$PMA_PATH"
fi

# PHP's SQLite driver, which keeps visitors' sessions (see htdocs/includes/class.SqliteSessionHandler.php),
# on a server set up before it was needed. Apache loads PHP's extensions only when it starts.
if ! php -m | grep -qx pdo_sqlite; then
    sudo DEBIAN_FRONTEND=noninteractive apt install -y php-sqlite3
    sudo systemctl restart apache2
fi

# mod_pagespeed is no longer used: its rewriting of caching headers kept Cloudflare from caching pages
# for more than 10 seconds. Turn it off on any server where it's still on.
if [[ -e /etc/apache2/mods-enabled/pagespeed.load ]]; then
    sudo a2dismod -q pagespeed
    sudo systemctl reload apache2
fi
