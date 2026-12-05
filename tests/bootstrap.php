<?php

declare(strict_types=1);

// The tests' autoloader (no Composer): Clouduxe\Tests\ from tests/lib, Clouduxe\ from src.
spl_autoload_register(static function (string $class): void {
    $map = ['Clouduxe\\Tests\\' => __DIR__ . '/lib/', 'Clouduxe\\' => dirname(__DIR__) . '/src/'];
    foreach ($map as $prefix => $dir) {
        if (str_starts_with($class, $prefix)) {
            $file = $dir . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) {
                require $file;
            }
            return;
        }
    }
});
