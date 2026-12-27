#!/bin/bash
# Run the functional tests of Doctrine DBAL against FirebirdPure\Dbal\Driver, with no Firebird extension loaded.
# Needs PHP 8.2+, git and composer, FB_HOST and FB_PASSWORD (and FB_DIR when the server keeps its databases
# elsewhere). In the test containers, from the project directory:
#   docker run --rm --network fbpure -v "$PWD":/app -w /app -e FB_HOST=fbpure-fb5 -e FB_PASSWORD=masterkey \
#       fbpure-php:8.6 bash tests/dbal/run.sh [phpunit arguments]
here=$(cd "$(dirname "$0")" && pwd)
work=${FW_DIR:-/tmp/fbpure-dbal}
dbal=$work/dbal
if [ ! -d "$dbal" ]; then
    git clone -q --depth 1 --branch "${DBAL_BRANCH:-4.6.x}" https://github.com/doctrine/dbal.git "$dbal" || exit 2
fi
# the checkout has no tag, so composer is told which version it is, to let the satag package accept it
export COMPOSER_ROOT_VERSION=${COMPOSER_ROOT_VERSION:-4.6.0}
if [ ! -d "$dbal/vendor/satag" ]; then
    (cd "$dbal" && composer install -q --no-interaction \
        && composer require -q --no-interaction --dev --ignore-platform-req=ext-firebird satag/doctrine-firebird-driver:4.8.0) || exit 2
fi
dir=${FB_DIR:-/var/lib/firebird/data}
# DRIVER=pdo_firebird runs the same tests over pdo_firebird, with the same platform, to compare
driver='FirebirdPure\\Dbal\\Driver'
[ "$DRIVER" = pdo_firebird ] && driver=PdoFirebirdComparisonDriver
# DBAL drops and creates the test database through a connection to another one
scratch=$(php "$here/../frameworks/mkdb.php" dbalscratch) || exit 2
sed -e "s|@HOST@|$FB_HOST|g" -e "s|@PORT@|${FB_PORT:-3050}|g" -e "s|@USER@|${FB_USER:-SYSDBA}|g" \
    -e "s|@PASSWORD@|$FB_PASSWORD|g" -e "s|@DBNAME@|$dir/dbal_tests.fdb|g" -e "s|@SCRATCH@|$scratch|g" \
    -e "s|@LIB@|$(cd "$here/../.." && pwd)|g" -e "s|@DRIVER@|$driver|g" "$here/phpunit.xml" > "$dbal/phpunit-fbpure.xml"
# SERVER_VERSION=5.0 (for example) makes DBAL choose the platform for that version on both drivers; otherwise it asks
# the server, and the version that pdo_firebird reports gets the package's generic platform
if [ -n "$SERVER_VERSION" ]; then
    sed -i "s|<var name=\"db_dbname\"|<var name=\"db_serverVersion\" value=\"$SERVER_VERSION\" /><var name=\"db_dbname\"|; s|<var name=\"tmpdb_dbname\"|<var name=\"tmpdb_serverVersion\" value=\"$SERVER_VERSION\" /><var name=\"tmpdb_dbname\"|" "$dbal/phpunit-fbpure.xml"
fi
cd "$dbal" || exit 2
if [ "$DRIVER" = pdo_firebird ]; then
    exec php -d memory_limit=1G vendor/bin/phpunit -c phpunit-fbpure.xml "$@"
fi
# without php.ini: no interbase or pdo_firebird; add back what this library uses
exts=""
for e in gmp bcmath mbstring; do
    [ -f "$(php -r 'echo ini_get("extension_dir");')/$e.so" ] && exts="$exts -d extension=$e"
done
php -n $exts -d memory_limit=1G vendor/bin/phpunit -c phpunit-fbpure.xml "$@"
