#!/bin/bash
#==================================================================================
# Installs phpMyAdmin in htdocs/admin/phpmyadmin/, at its latest release. Run by the
# "Deploy to AWS" job of .github/workflows/deploy.yml, from the codebase's root.
#
# Usage: deploy/phpmyadmin/install.sh VERSION CACHE_DIR
#
# VERSION is phpMyAdmin's latest release, as https://www.phpmyadmin.net/home_page/version.json
# gives it, or "unknown" if that couldn't be read. CACHE_DIR holds the release last downloaded (its
# tarball and signature), which the workflow keeps in GitHub Actions' cache, so that each release
# is downloaded once, not on every deployment. If CACHE_DIR doesn't have VERSION, it's downloaded
# into CACHE_DIR, replacing what's there, and "downloaded=true" is written to $GITHUB_OUTPUT, so
# that the workflow saves it to the cache. If it can't be downloaded, or its signature isn't good,
# the release already in CACHE_DIR is installed instead, with a warning.
#
# Every release is checked against the signing keys in deploy/phpmyadmin/release-keys.asc. If
# phpMyAdmin starts signing with another key (see "Verifying phpMyAdmin releases" in its
# documentation), add that key to the file: until then, deployments keep installing the last
# release that was signed with a key in it.
#
# The configuration is deploy/phpmyadmin/config.inc.php, whose secrets deploy/config_variables.sh
# fills in. deploy/predeploy.sh removes a copy of phpMyAdmin that this didn't install (one installed
# by hand), and deploy/postdeploy.sh sets the permissions.
#==================================================================================

set -euo pipefail

if [[ $# -ne 2 || -z "$2" ]]; then
    echo "Usage: $0 VERSION CACHE_DIR" >&2
    exit 1
fi

version="$1"
cache_dir="$2"
dest=htdocs/admin/phpmyadmin

work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT

# gpgv trusts only the keys in the keyring it's given, so a good signature is one by these keys
gpg --batch --yes --dearmor --output "$work/keyring.gpg" deploy/phpmyadmin/release-keys.asc
verify() {
    gpgv --keyring "$work/keyring.gpg" "$1.asc" "$1"
}

# Download the latest release, unless it's already cached
if [[ "$version" != unknown && ! -f "$cache_dir/phpMyAdmin-$version-english.tar.xz" ]]; then
    name="phpMyAdmin-$version-english.tar.xz"
    url="https://files.phpmyadmin.net/phpMyAdmin/$version/$name"
    echo "Downloading phpMyAdmin $version"
    if curl -fsSL --retry 3 --max-time 300 -o "$work/$name" "$url" \
        && curl -fsSL --retry 3 --max-time 60 -o "$work/$name.asc" "$url.asc" \
        && verify "$work/$name"; then
        rm -rf "$cache_dir"
        mkdir -p "$cache_dir"
        mv "$work/$name" "$work/$name.asc" "$cache_dir/"
        echo "downloaded=true" >> "${GITHUB_OUTPUT:-/dev/null}"
    else
        echo "::warning::Couldn't download phpMyAdmin $version, or its signature isn't by a key in deploy/phpmyadmin/release-keys.asc, so the release cached before is installed, if there is one."
    fi
fi

tarball=$(find "$cache_dir" -maxdepth 1 -name 'phpMyAdmin-*-english.tar.xz' 2>/dev/null | head -n 1) || true
if [[ -z "$tarball" ]]; then
    echo "::error::There's no release of phpMyAdmin to install."
    exit 1
fi

# Check the signature again, in case what was cached isn't what was put there
if ! verify "$tarball"; then
    echo "::error::The signature of the cached $(basename "$tarball") isn't good."
    exit 1
fi

rm -rf "$dest"
mkdir -p "$dest"
tar -xJf "$tarball" -C "$dest" --strip-components=1

# The setup script isn't needed (the configuration is ours), and phpMyAdmin advises removing it
rm -rf "$dest/setup"

cp deploy/phpmyadmin/config.inc.php "$dest/config.inc.php"

# Marks this copy as installed by the deployment, for deploy/predeploy.sh
installed=$(basename "$tarball" -english.tar.xz)
echo "${installed#phpMyAdmin-}" > "$dest/.deployed-version"

echo "Installed $installed"
