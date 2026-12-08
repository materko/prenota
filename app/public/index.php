<?php

/**
 * - Vstup HTTP samostatnej app: všetky požiadavky idú sem (app/public je webový koreň, .htaccess alebo php -S).
 * - Konfigurácia a údaje sú mimo webového koreňa (app/config/app.php, data_dir z konfigurácie).
 * - Bez konfigurácie odpovie 503 s pokynom spustiť php app/bin/prenota setup.
 */

declare(strict_types=1);

require dirname(__DIR__) . '/src/bootstrap.php';

// Chyby PHP idú do logu, nikdy do odpovede.
ini_set('display_errors', '0');
ini_set('log_errors', '1');

$config = \Prenota\App\Config::load();
if (null === $config) {
    \Prenota\App\Front::send(\Prenota\App\Front::text(503, 'Prenota is not set up. Run: php app/bin/prenota setup'));
    return;
}
$front = new \Prenota\App\Front(\Prenota\App\App::create($config));
\Prenota\App\Front::send($front->handle(\Prenota\App\HttpRequest::fromGlobals()));
