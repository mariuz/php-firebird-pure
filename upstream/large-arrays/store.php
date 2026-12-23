<?php
// Store an INTEGER[90] (360 bytes of data) and an INTEGER[91] (364 bytes) in one row, with php-firebird-pure.
// Usage: php store.php <host> <database>
require '/app/src/autoload.php';
$c = new FirebirdPure\Connection(['host' => $argv[1], 'database' => $argv[2], 'user' => 'SYSDBA', 'password' => 'masterkey']);
$tr = $c->startTransaction();
$c->prepare($tr, 'insert into t (a90, a91) values (?, ?)')->execute($tr, [range(1, 90), range(1, 91)]);
$c->commit($tr);
echo "stored 90 and 91 elements\n";
