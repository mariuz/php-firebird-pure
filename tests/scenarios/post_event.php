<?php

/**
 * Posts an event five times a second until it is stopped (at most 30 seconds); used by ibase.php.
 *
 * Usage: php post_event.php <host:/path/to/database.fdb> <user> <password> <event>
 */

require __DIR__ . '/../../src/autoload.php';

[, $database, $user, $password, $event] = $argv;
$auth = (string) getenv('FB_AUTH_PLUGIN') !== '' ? ['authPlugin' => getenv('FB_AUTH_PLUGIN')] : [];
$c = new FirebirdPure\Connection(FirebirdPure\Dsn::parseDatabase($database) + ['user' => $user, 'password' => $password] + $auth);
for ($i = 0; $i < 150; $i++) {
    $tr = $c->startTransaction();
    $c->executeImmediate($tr, "execute block as begin post_event '$event'; end");
    $c->commit($tr);
    usleep(200000);
}
