<?php

/**
 * - Zavádzač testov app: PHPUnit a pomocné triedy z core/vendor, triedy app a jadra cez app/src/bootstrap.php.
 */

declare(strict_types=1);

require dirname(__DIR__, 2) . '/core/vendor/autoload.php';
require dirname(__DIR__) . '/src/bootstrap.php';
require __DIR__ . '/TestApp.php';
require __DIR__ . '/FakeTransport.php';
