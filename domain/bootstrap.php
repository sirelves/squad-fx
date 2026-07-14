<?php

declare(strict_types=1);

/**
 * Autoloader PSR-4 mínimo. Zero dependência, zero `composer install`.
 * O composer.json existe para legitimidade/CI, mas a demo roda sem ele.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'SquadFX\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $relative = mb_substr($class, mb_strlen($prefix));
    $file = __DIR__.'/src/'.str_replace('\\', '/', $relative).'.php';

    if (is_file($file)) {
        require $file;
    }
});
