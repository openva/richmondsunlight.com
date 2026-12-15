#!/bin/bash
#
# Start the Docker environment. The database is loaded from deploy/mysql/*.sql only when its volume
# is first created, so after those files change (or the local sample does), run this with --fresh,
# which deletes the database and loads it again from them.
set -eo pipefail

FRESH=false
for arg in "$@"; do
    case "$arg" in
        --fresh) FRESH=true ;;
        *) echo "Unknown argument: $arg" >&2; exit 1 ;;
    esac
done

# Save the current directory, to return to at the end
CWD=$(pwd)

# Change to the directory that this script is in
cd "$(dirname "$0")" || exit

# Get the API's code (rs-api), or bring api/ up to date with it: from the checkout beside this one, if
# there is one, with any changes that aren't committed, or otherwise from GitHub. (If api/ is itself a
# Git checkout, as in CI, it's left alone.)
if [[ -e api/.git ]]; then
    echo "api/ is a Git checkout; using it as it is."
else
    API_CODE=$(mktemp -d)
    GOT_API=true
    trap 'rm -rf "$API_CODE"' EXIT

    if [[ -e ../rs-api/.git ]]; then
        echo "Copying the API's code from ../rs-api ($(git -C ../rs-api describe --always --all --dirty))..."
        # Everything but what Git ignores. (Files deleted but not committed are still listed.)
        (
            cd ../rs-api || exit 1
            git ls-files --cached --others --exclude-standard -z |
                while IFS= read -r -d '' FILE; do
                    if [[ -e "$FILE" ]]; then printf '%s\0' "$FILE"; fi
                done | tar -cf - --null -T -
        ) | tar -xf - -C "$API_CODE" || GOT_API=false
    else
        echo "Downloading the API's code..."
        curl -fsSL --proto '=https' --proto-redir '=https' --tlsv1.2 \
            "https://github.com/openva/rs-api/archive/master.tar.gz" |
            tar -xzf - --strip-components 1 -C "$API_CODE" || GOT_API=false
    fi

    if [[ "$GOT_API" = true ]] && [[ -d "$API_CODE/htdocs/1.1" ]] && [[ -f "$API_CODE/deploy/API.Dockerfile" ]]; then
        # Remove the old code, so that nothing deleted from rs-api remains, but not what's copied in
        # below. (The directories stay, because the API's container has htdocs/ mounted.)
        mkdir -p api
        find api \( -type f -o -type l \) ! -path 'api/htdocs/includes/*' ! -path 'api/deploy/*.sql' \
            -exec rm -f {} +
        cp -R "$API_CODE"/. api/
    elif [[ -d api/htdocs ]]; then
        echo "Warning: could not get the API's code, so using the copy already in api/, which may be out of date." >&2
    else
        echo "Error: could not get the API's code. Quitting." >&2
        exit 1
    fi
fi

# Copy a bunch of test records into the API repo, to populate the database.
rm -f api/deploy/database.sql
cp deploy/mysql/structure.sql api/deploy/00structure.sql
cp deploy/mysql/basic-contents.sql api/deploy/basic-contents.sql
cp deploy/mysql/code-fixtures.sql api/deploy/code-fixtures.sql
cp deploy/mysql/test-records.sql api/deploy/test-records.sql
cp deploy/mysql/test-users.sql api/deploy/test-users.sql
cp deploy/mysql/video-records.sql api/deploy/video-records.sql
cp deploy/mysql/video-bill-fixtures.sql api/deploy/video-bill-fixtures.sql
cp deploy/mysql/video-minutes-fixtures.sql api/deploy/video-minutes-fixtures.sql
cp deploy/mysql/video-legislator-fixtures.sql api/deploy/video-legislator-fixtures.sql
cp deploy/mysql/fiscal-impact-fixtures.sql api/deploy/fiscal-impact-fixtures.sql
cp deploy/mysql/video-page-fixtures.sql api/deploy/video-page-fixtures.sql
cp deploy/mysql/day-page-fixtures.sql api/deploy/day-page-fixtures.sql
cp deploy/mysql/news-card-fixtures.sql api/deploy/news-card-fixtures.sql
cp deploy/mysql/patron-and-vote-fixtures.sql api/deploy/patron-and-vote-fixtures.sql
cp deploy/mysql/search-fixtures.sql api/deploy/search-fixtures.sql
cp deploy/mysql/zz-video-slugs.sql api/deploy/zz-video-slugs.sql
cp deploy/mysql/zz-legislator-news.sql api/deploy/zz-legislator-news.sql

# Add local test records, if they exist, and otherwise remove any copy left from before
if [[ -f "deploy/mysql/local-test-records.sql" ]]; then
    cp deploy/mysql/local-test-records.sql api/deploy/local-test-records.sql
else
    rm -f api/deploy/local-test-records.sql
fi

# Delete the database, and rebuild its image (which holds a copy of the SQL files), so that it's
# loaded again from the files above
if [[ "$FRESH" = true ]]; then
    echo "Deleting the database, to load it again..."
    docker compose down --volumes
    docker compose build db
fi

# Stand it up. CI builds the web image (rs_web:ci, also tagged rs_web:latest) and the API's
# (rs_api:latest) ahead of time, with their layers cached, so "up" builds only what's missing: the
# database's image, and the API's where CI didn't build it.
if docker image inspect rs_web:ci >/dev/null 2>&1; then
    echo "Found prebuilt rs_web:ci image; using it without rebuild."
    docker compose up -d
else
    docker compose build && docker compose up -d
    docker image prune -f
fi

# Wait for MariaDB to be available
while ! nc -z localhost 3306; do sleep 1; done

# Run the site setup script
WEB_ID=$(docker ps |grep rs_web |cut -d " " -f 1)
docker exec "$WEB_ID" /var/www/deploy/docker-setup-site.sh

# Copy over the API includes, replacing any that are there. (CI restores api/ from a cache, includes
# and all, and copying onto an existing directory nests the copy inside it on Linux, rather than
# replacing it, which would leave the API running an old copy.)
cd api/htdocs/ || exit
rm -rf includes
cp -R ../../htdocs/includes includes
cd ../../

# Return to the original directory
cd "$CWD" || exit

# Check if the site is running
SITE_URL="http://localhost:8000/"
if curl --output /dev/null --silent --head --fail "$SITE_URL"; then
    echo "Site is up and running at $SITE_URL"
else
    echo "Site is not running or not reachable at $SITE_URL"
fi
