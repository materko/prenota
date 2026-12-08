<?php

/**
 * - Doplnky obrazoviek CRUD pre app: účty firmy na priradenie k pracovníkovi (pole používateľa vo formulári).
 * - Hodnota poľa je ID účtu z app_users, uloží sa do workers.user_id ako ID používateľa WordPressu.
 * - Pole má popis „Používateľ“ (text User z jadra) namiesto textu WordPressu.
 * - Export zákazníkov do CSV je stránka administrácie /admin/rzv-export s tokenom relácie.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Admin\Records\RecordExtras;
use Prenota\Core\Auth\Accounts;

use function Prenota\Core\__;

final class AppExtras extends RecordExtras
{
    /**
     * @param \Closure():string $exportUrl Adresa exportu zákazníkov s tokenom relácie.
     */
    public function __construct(private Accounts $accounts, private \Closure $exportUrl)
    {
    }

    public function userLabel(): string
    {
        return __('User', 'rezervacie');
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
