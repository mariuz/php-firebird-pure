#!/bin/bash
# Run each framework scenario on pdo_firebird and on FirebirdPure\PDO, and compare the two outputs.
# Needs PHP 8.4+ with pdo_firebird and composer, FB_HOST and FB_PASSWORD (and FB_DIR when the server keeps its
# databases elsewhere). In the test containers, from the project directory:
#   docker run --rm --network fbpure -v "$PWD":/app -w /app -e FB_HOST=fbpure-fb5 -e FB_PASSWORD=masterkey \
#       fbpure-php:8.6 bash tests/frameworks/run.sh
cd "$(dirname "$0")" || exit 2
status=0
for fw in ${FRAMEWORKS:-laravel dbal orm yii}; do
    # packages and lock file go outside the project (FW_DIR), where PHPUnit does not look for tests
    work=${FW_DIR:-/tmp/fbpure-frameworks}/$fw
    mkdir -p "$work" && cp $fw/composer.json "$work"/ || exit 2
    # Yii 2 needs ezyang/htmlpurifier, which does not list PHP 8.6 yet; yii\db does not use it
    ignore=--ignore-platform-req=ext-firebird
    [ $fw = yii ] && ignore="$ignore --ignore-platform-req=php"
    (cd "$work" && composer install -q --no-interaction $ignore) || exit 2
    drivers="native pure"
    [ $fw = dbal ] || [ $fw = orm ] && drivers="native pure dbal" # dbal: this library's own DBAL driver
    for driver in $drivers; do
        FB_DB=$(php mkdb.php "$fw") || exit 2
        FB_DB=$FB_DB DRIVER=$driver FW_VENDOR="$work/vendor" php $fw/test.php > /tmp/fw_${fw}_$driver.json 2>&1
        # a scenario that did not run to the end (a missing package, a fatal error) is not a result to compare
        if ! php -r 'exit(is_array(json_decode(file_get_contents($argv[1]), true)) ? 0 : 1);' /tmp/fw_${fw}_$driver.json; then
            echo "$fw ($driver): the scenario did not run:"
            head -5 /tmp/fw_${fw}_$driver.json
            status=1
            continue 2
        fi
    done
    # left out: the line that names the PDO class, and a step pdo_firebird fails (see dbal/test.php)
    skip='"connection class"|"boolean parameter"|"boolean column"|"pdo class"'
    for driver in $drivers; do
        [ $driver = native ] && continue
        # the DBAL driver gives a FLOAT column as a float, as the low-level API does; PDO gives a string
        s=$skip
        [ $driver = dbal ] && s="$skip|\"ratio\""
        if diff <(grep -Ev "$s" /tmp/fw_${fw}_native.json) <(grep -Ev "$s" /tmp/fw_${fw}_$driver.json); then
            echo "$fw ($driver): same results as pdo_firebird; steps that fail on both: $(grep -c '"ERROR' /tmp/fw_${fw}_$driver.json)"
        else
            echo "$fw ($driver): DIFFERENT from pdo_firebird"
            status=1
        fi
    done
done
exit $status
