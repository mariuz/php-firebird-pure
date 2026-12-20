<?php

// Loader for use without Composer: require 'path/to/firebird-pure/src/autoload.php';

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'FirebirdPure\\', 13) === 0) {
        $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, 13)) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});

require_once __DIR__ . '/ibase.php';
