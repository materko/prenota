<?php

/**
 * - Doplnky obrazoviek CRUD pre Grav: účty Grav na priradenie k pracovníkovi (pole používateľa vo formulári).
 * - Hodnota poľa je ID účtu z GravAccounts, uloží sa do workers.user_id ako ID používateľa WordPressu.
 * - Export zákazníkov do CSV je stránka administrácie rzv-export s tokenom relácie (AdminPage).
 * - Odpojenie od cenníka (plugin Listino) je len vo WordPresse.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Prenota\Core\Admin\Records\RecordExtras;

final class GravRecordExtras extends RecordExtras
{
    /**
     * @param \Closure():string $exportUrl Adresa exportu zákazníkov s tokenom relácie.
     */
    public function __construct(private GravAccounts $accounts, private \Closure $exportUrl)
    {
    }

    public function customersExportUrl(): string
    {
        return ($this->exportUrl)();
    }

    /**
     * @return array<int,string>
     */
    public function users(): array
    {
        return $this->accounts->options();
    }
}
