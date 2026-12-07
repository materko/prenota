<?php

/**
 * - Základ testov domény: jadro s databázou SQLite v pamäti alebo MySQL.
 * - Test dostane meno databázy z poskytovateľa databases() a zavolá kernel().
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Domain;

use Prenota\Core\Port\Translator;
use Prenota\Core\Tests\Storage\StorageTestCase;
use Prenota\Core\Tests\TestKernel;

abstract class DomainTestCase extends StorageTestCase
{
    /**
     * Jadro nad prázdnou databázou.
     *
     * @param array<string,mixed> $config Nastavenia.
     */
    protected function kernel(string $driver, array $config = [], ?Translator $translator = null): TestKernel
    {
        return new TestKernel($config, $translator, $this->connect($driver));
    }
}
