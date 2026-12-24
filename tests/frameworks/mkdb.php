<?php
// Create an empty database for one run and print its path
require dirname(__DIR__, 2) . '/src/autoload.php';
$path = rtrim(getenv('FB_DIR') ?: '/var/lib/firebird/data', '/') . '/fw_' . $argv[1] . '_' . bin2hex(random_bytes(4)) . '.fdb';
$c = new FirebirdPure\Connection(['host' => getenv('FB_HOST'), 'user' => getenv('FB_USER') ?: 'SYSDBA', 'password' => getenv('FB_PASSWORD'), 'database' => $path, 'create' => true]);
$c->close();
echo $path;
