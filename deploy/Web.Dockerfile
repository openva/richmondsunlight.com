FROM php:8.4-apache

# Install GD dependencies and ImageMagick/Ghostscript for preview image generation
RUN apt-get update && apt-get install -y \
    libpng-dev \
    libjpeg-dev \
    libfreetype6-dev \
    ghostscript \
    imagemagick \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install mysqli pdo pdo_mysql gd \
    && a2enmod rewrite && a2enmod expires && a2enmod headers

# Install our packages
RUN apt update && \
    apt upgrade -y && \
    apt install -y gnupg2 curl libmemcached-dev zlib1g-dev libssl-dev

# Install Node.js and npm, which deploy/docker-setup-site.sh gets the JavaScript dependencies with
COPY --from=node:24-trixie-slim /usr/local/bin/node /usr/local/bin/node
COPY --from=node:24-trixie-slim /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
    && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx

# Install remaining packages
RUN apt-get install -y git zip unzip zlib1g-dev jq

# Install Manticore Search, from its own repository, for the search index (see deploy/manticore.conf).
# It's the version production is to run (see deploy/predeploy.sh). Its indexer loads libmariadb3 to read
# the database, but the package doesn't depend on it.
RUN curl -fsSL -o /tmp/manticore-repo.deb https://repo.manticoresearch.com/manticore-repo.noarch.deb \
    && dpkg -i /tmp/manticore-repo.deb \
    && rm /tmp/manticore-repo.deb \
    && apt-get update \
    && apt-get install -y manticore=32.1.3-26112010-9d4cd4df2 libmariadb3

# Install PIE, which builds and enables PHP extensions. (It replaces PECL, which PHP 8.6's image omits.)
COPY --from=ghcr.io/php/pie:1-bin /pie /usr/local/bin/pie

# Install PHP memcached extension
RUN pie install php-memcached/php-memcached:^3.4

# Install PCOV, which measures what code the PHPUnit tests run, for SonarQube Cloud
RUN pie install pecl/pcov:^1.0 \
    && echo 'pcov.directory=/var/www/htdocs' > /usr/local/etc/php/conf.d/pcov-directory.ini

# Install Composer
RUN curl -sS https://getcomposer.org/installer | php -- --install-dir=/usr/local/bin --filename=composer

# Copy over the webroot
COPY deploy/ /var/www/deploy/

EXPOSE 80

RUN /var/www/deploy/docker-setup-server.sh 

ENTRYPOINT ["apache2ctl", "-D", "FOREGROUND"]
