#!/usr/bin/env bash
# Installs WordPress + its PHPUnit test library for our integration tests (CI only).
# Usage: bin/install-wp-tests.sh <db-name> <db-user> <db-pass> <db-host> <wp-version|latest>
# The database must already exist (CI creates it). Downloads only from wordpress.org / GitHub.
set -euo pipefail

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=$4
WP_VERSION=${5:-latest}

TMP=${RUNNER_TEMP:-/tmp}
WP_CORE_DIR=${WP_CORE_DIR:-$TMP/wordpress}
WP_TESTS_DIR=${WP_TESTS_DIR:-$TMP/wordpress-tests-lib}

if [ "$WP_VERSION" = "latest" ]; then
  WP_VERSION=$(curl -fsSL https://api.wordpress.org/core/version-check/1.7/ | php -r '$d=json_decode(stream_get_contents(STDIN),true); echo $d["offers"][0]["current"];')
fi
case "$WP_VERSION" in
  [0-9]*.[0-9]*) ;;
  *) echo "Bad WordPress version: $WP_VERSION" >&2; exit 1 ;;
esac
echo "WordPress $WP_VERSION"

mkdir -p "$WP_CORE_DIR" "$WP_TESTS_DIR"
curl -fsSL "https://wordpress.org/wordpress-$WP_VERSION.tar.gz" | tar -xz --strip-components=1 -C "$WP_CORE_DIR"
mkdir -p "$WP_CORE_DIR/wp-content/uploads"

# The test library lives in the wordpress-develop repository, tagged per release ("6.3" is "6.3.0" there).
DEV_TAG=$WP_VERSION
case "$DEV_TAG" in *.*.*) ;; *) DEV_TAG="$DEV_TAG.0" ;; esac
DEV=$(mktemp -d)
curl -fsSL "https://github.com/WordPress/wordpress-develop/archive/refs/tags/$DEV_TAG.tar.gz" | tar -xz --strip-components=1 -C "$DEV"
cp -r "$DEV/tests/phpunit/includes" "$DEV/tests/phpunit/data" "$WP_TESTS_DIR/"
sed -e "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR/':" \
    -e "s:__DIR__ . '/src/':'$WP_CORE_DIR/':" \
    -e "s/youremptytestdbnamehere/$DB_NAME/" \
    -e "s/yourusernamehere/$DB_USER/" \
    -e "s/yourpasswordhere/$DB_PASS/" \
    -e "s|localhost|$DB_HOST|" \
    "$DEV/wp-tests-config-sample.php" > "$WP_TESTS_DIR/wp-tests-config.php"
rm -rf "$DEV"
grep -q "$WP_CORE_DIR" "$WP_TESTS_DIR/wp-tests-config.php" || { echo "Could not set ABSPATH in wp-tests-config.php" >&2; exit 1; }
echo "Installed to $WP_CORE_DIR and $WP_TESTS_DIR"
