<?php

declare(strict_types=1);

/**
 * 不依赖 Composer 的 PSR-4 风格自动加载。
 *   Icafe\       -> src/
 *   Icafe\Tests\ -> tests/
 */
spl_autoload_register(static function (string $class): void {
    $map = [
        'Icafe\\Tests\\' => [__DIR__ . '/tests/', ''],
        'Icafe\\' => [__DIR__ . '/src/', ''],
    ];

    foreach ($map as $prefix => [$baseDir]) {
        if (!str_starts_with($class, $prefix)) {
            continue;
        }

        $relative = substr($class, strlen($prefix));
        $file = $baseDir . str_replace('\\', '/', $relative) . '.php';

        if (is_file($file)) {
            require $file;
        }

        return;
    }
});
