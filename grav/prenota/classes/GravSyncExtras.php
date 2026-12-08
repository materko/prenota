<?php

/**
 * - Doplnky synchronizácie kalendárov pre Grav: návratová adresa prihlásenia Google.
 * - Adresa je stránka administrácie admin_route/rzv-google-oauth (AdminPage); správca ju zadá v Google Cloud Console.
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Prenota\Core\Admin\Sync\SyncExtras;
use Prenota\Core\Kernel;

final class GravSyncExtras extends SyncExtras
{
    public function __construct(private Kernel $kernel)
    {
    }

    public function redirectUri(): string
    {
        return $this->kernel->urls()->admin(AdminPage::OAUTH);
    }
}
