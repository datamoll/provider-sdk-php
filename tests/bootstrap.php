<?php

declare(strict_types=1);

// Every notice, warning and deprecation fails the tests, so a PHP version that
// deprecates something the SDK uses is caught before partners see it.
error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if ((error_reporting() & $severity) === 0) {
        return false;
    }

    throw new ErrorException($message, 0, $severity, $file, $line);
});

// The same autoloader that projects without Composer use.
require __DIR__ . "/../autoload.php";
