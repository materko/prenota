<?php

/**
 * - Zavádzač samostatnej app: triedy Prenota\App z app/src a jadro Prenota\Core z core/src bez Composera.
 * - Priečinok jadra môže zmeniť premenná prostredia PRENOTA_CORE_DIR (balík app s kópiou jadra).
 * - Načíta funkcie prekladu jadra (core/src/functions.php) a app (app/src/functions.php).
 */

declare(strict_types=1);

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols

spl_autoload_register(
    static function (string $class): void {
        $core = (string) (getenv('PRENOTA_CORE_DIR') ?: dirname(__DIR__, 2) . '/core/src');
        foreach (['Prenota\\Core\\' => $core . '/', 'Prenota\\App\\' => __DIR__ . '/'] as $ns => $dir) {
            if (str_starts_with($class, $ns)) {
                $file = $dir . str_replace('\\', '/', substr($class, strlen($ns))) . '.php';
                if (is_file($file)) {
                    require $file;
                }
                return;
            }
        }
    }
);
require_once (string) (getenv('PRENOTA_CORE_DIR') ?: dirname(__DIR__, 2) . '/core/src') . '/functions.php';
require_once __DIR__ . '/functions.php';
