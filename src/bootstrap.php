<?php

declare(strict_types=1);

$root = dirname(__DIR__);

if (is_file($root . '/vendor/autoload.php')) {
    require $root . '/vendor/autoload.php';

    return;
}

// Runtime has no third-party dependencies, so the app also works before `composer install`.
spl_autoload_register(static function (string $class) use ($root): void {
    $prefix = 'EnrolmentSync\\';
    if (str_starts_with($class, $prefix)) {
        $file = $root . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($file)) {
            require $file;
        }
    }
});
