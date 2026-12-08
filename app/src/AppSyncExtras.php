<?php

/**
 * - Doplnky synchronizácie kalendárov pre app: návratová adresa prihlásenia Google /admin/rzv-google-oauth.
 * - Adresa je pre každú firmu iná (subdoména); správca ju zadá v Google Cloud Console.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Admin\Sync\SyncExtras;
use Prenota\Core\Page\AdminShell;
use Prenota\Core\Port\Urls;

final class AppSyncExtras extends SyncExtras
{
    public function __construct(private Urls $urls)
    {
    }

    public function redirectUri(): string
    {
        return $this->urls->admin(AdminShell::OAUTH);
    }
}
