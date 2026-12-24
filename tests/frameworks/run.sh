#!/bin/bash
# Run each framework scenario on pdo_firebird and on FirebirdPure\PDO, and compare the two outputs.
# Needs PHP 8.4+ with pdo_firebird and composer, FB_HOST and FB_PASSWORD (and FB_DIR when the server keeps its
# databases elsewhere). In the test containers, from the project directory:
#   docker run --rm --network fbpure -v "$PWD":/app -w /app -e FB_HOST=fbpure-fb5 -e FB_PASSWORD=masterkey \
#       fbpure-php:8.6 bash tests/frameworks/run.sh
cd "$(dirname "$0")" || exit 2
status=0
for fw in laravel dbal; do
    # packages and lock file go outside the project (FW_DIR), where PHPUnit does not look for tests
    work=${FW_DIR:-/tmp/fbpure-frameworks}/$fw
    mkdir -p "$work" && cp $fw/composer.json "$work"/ || exit 2
    (cd "$work" && composer install -q --no-interaction --ignore-platform-req=ext-firebird) || exit 2
    for driver in native pure; do
        FB_DB=$(php mkdb.php "$fw") || exit 2
        FB_DB=$FB_DB DRIVER=$driver FW_VENDOR="$work/vendor" php $fw/test.php > /tmp/fw_${fw}_$driver.json 2>&1
    done
    # left out: the line that names the PDO class, and a step pdo_firebird fails (see dbal/test.php)
    skip='"connection class"|"boolean parameter"'
    if diff <(grep -Ev "$skip" /tmp/fw_${fw}_native.json) <(grep -Ev "$skip" /tmp/fw_${fw}_pure.json); then
        echo "$fw: same results on both drivers; steps that fail on both: $(grep -c '"ERROR' /tmp/fw_${fw}_pure.json)"
    else
        echo "$fw: DIFFERENT"
        status=1
    fi
done
exit $status
