<?php

declare(strict_types=1);

// Autoloader for projects that do not use Composer:
//
//   require "/path/to/datamoll-provider-sdk-php-0.4.1/autoload.php";
//
// Composer installs use the same PSR-4 mapping from composer.json and do not
// need this file.

spl_autoload_register(static function (string $class): void {
    $prefix = "Datamoll\\Provider\\";
    if (strpos($class, $prefix) !== 0) {
        return;
    }

    $path = __DIR__ . "/src/" . str_replace("\\", "/", substr($class, strlen($prefix))) . ".php";
    if (is_file($path)) {
        require $path;
    }
});
