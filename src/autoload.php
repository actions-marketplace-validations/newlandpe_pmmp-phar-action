<?php

declare(strict_types=1);

spl_autoload_register(static function (string $class): void {
    if (str_starts_with($class, 'PharAction\\')) {
        require __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen('PharAction\\'))) . '.php';
    }
});

if (is_file(__DIR__ . '/../vendor/autoload.php')) {
    require_once __DIR__ . '/../vendor/autoload.php';
}
