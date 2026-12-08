<?php

/**
 * - Účty Grav pre jadro: každý účet (meno súboru v user/accounts) dostane stále číselné ID.
 * - Jadro pozná používateľa podľa čísla (workers.user_id, kľúče medzipamäte), Grav podľa mena účtu.
 * - Priradenie meno → ID je vo voľbe prenota_accounts (user/data/prenota/options.json); ID sa nikdy nepoužije znova.
 * - Nové ID vznikne pod zámkom, keď správca otvorí formulár pracovníka alebo keď sa prihlási správca.
 * - Premenovaný účet dostane nové ID a pracovníka treba prepojiť znova (vo WordPresse rovnako po zmazaní používateľa).
 */

declare(strict_types=1);

namespace Grav\Plugin\Prenota;

use Grav\Common\Grav;
use Grav\Common\User\Interfaces\UserInterface;
use Prenota\Core\Kernel;
use Prenota\Core\Port\Options;

final class GravAccounts
{
    public const OPTION = 'prenota_accounts';

    public function __construct(private Grav $grav, private Options $opts)
    {
    }

    /**
     * ID účtu; 0, ak účet ešte ID nemá a $create je false.
     */
    public function id(string $username, bool $create = false): int
    {
        if ('' === $username) {
            return 0;
        }
        $map = $this->map();
        if (isset($map[$username]) || !$create) {
            return $map[$username] ?? 0;
        }
        $lock = Kernel::instance()->lock();
        $lock->acquire('prenota-accounts', 10);
        try {
            if (method_exists($this->opts, 'refresh')) {
                $this->opts->refresh();
            }
            $map = $this->map();
            if (!isset($map[$username])) {
                $last           = (int) $this->opts->get(self::OPTION . '_last', 0);
                $map[$username] = max([0, $last, ...array_values($map)]) + 1;
                $this->opts->set(self::OPTION, $map);
                $this->opts->set(self::OPTION . '_last', $map[$username]);
            }
        } finally {
            $lock->release('prenota-accounts');
        }
        return $map[$username];
    }

    /**
     * Meno účtu podľa ID, alebo prázdny reťazec.
     */
    public function username(int $id): string
    {
        $found = array_search($id, $this->map(), true);
        return is_string($found) ? $found : '';
    }

    /**
     * Účty na priradenie k pracovníkovi: ID => „celé meno (účet)“, zoradené podľa mena účtu.
     *
     * @return array<int,string>
     */
    public function options(): array
    {
        $out = [];
        foreach ($this->usernames() as $name) {
            $user = $this->grav['accounts']->load($name);
            $full = $user instanceof UserInterface ? trim((string) $user->get('fullname')) : '';
            $out[$this->id($name, true)] = ('' !== $full ? $full : $name) . ' (' . $name . ')';
        }
        return $out;
    }

    /**
     * Mená účtov zo súborov user/accounts/*.yaml.
     *
     * @return list<string>
     */
    public function usernames(): array
    {
        $dir   = (string) $this->grav['locator']->findResource('account://', true);
        $names = [];
        foreach ('' !== $dir ? (glob($dir . '/*.yaml') ?: []) : [] as $file) {
            $name = basename($file, '.yaml');
            if (preg_match('/^[a-z0-9_.@-]+$/i', $name)) {
                $names[] = $name;
            }
        }
        sort($names);
        return $names;
    }

    /**
     * @return array<string,int>
     */
    private function map(): array
    {
        $map = $this->opts->get(self::OPTION, []);
        $out = [];
        foreach (is_array($map) ? $map : [] as $name => $id) {
            if (is_string($name) && (int) $id > 0) {
                $out[$name] = (int) $id;
            }
        }
        return $out;
    }
}
