<?php

/**
 * - Akcie stránky Synchronizácia kalendárov: uloženie, zmazanie, synchronizácia teraz a prihlásenie Google.
 * - Robí to isté ako handle_* v Calendars pluginu; namiesto presmerovania vráti hlášku a cieľ.
 * - Výsledok je notice [typ, text] a cieľ edit a provider; prázdny cieľ znamená zoznam pripojení.
 * - Pripojenie Google vráti adresu súhlasu a stav OAuth uloží na 15 minút do rzv_gstate_{používateľ}.
 * - Heslo CalDAV a Client Secret sa ukladajú zašifrované a nikdy sa nevracajú.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Sync;

use Prenota\Core\Calendar\Sync\Caldav;
use Prenota\Core\Calendar\Sync\Google;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Kernel;
use Prenota\Core\Security\Token;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class SyncActions
{
    public const STATE_TTL = 900;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Kľúč stavu OAuth používateľa v medzipamäti.
     */
    public static function stateKey(int $userId): string
    {
        return 'rzv_gstate_' . $userId;
    }

    /**
     * Uloží pripojenie z polí formulára; CalDAV overí a nájde kalendár, zapnuté pripojenie hneď synchronizuje.
     *
     * @param array<string,mixed> $in Polia formulára.
     * @return array{notice:array{0:string,1:string},edit:int,provider:string}
     */
    public function save(array $in): array
    {
        $m        = $this->k->get(Manager::class);
        $clean    = $this->k->get(Sanitizer::class);
        $raw      = fn (string $key): string => isset($in[$key]) && is_scalar($in[$key]) ? (string) $in[$key] : '';
        $text     = fn (string $key): string => $clean->text($raw($key));
        $on       = fn (string $key): bool => !empty($in[$key]);
        $id       = abs((int) $raw('id'));
        $cal      = $id ? $m->get($id) : null;
        $provider = $cal ? (string) $cal['provider'] : Sanitize::key($raw('provider'));
        if (!in_array($provider, $cal ? array_keys($m->providers()) : ['caldav', 'ics'], true)) {
            return self::back('error', __('Unknown calendar type.', 'rezervacie'));
        }
        $config = $cal ? (array) $cal['config'] : [];
        if ('google' === $provider) {
            $config['calendar_id'] = '' !== $text('calendar_id') ? $text('calendar_id') : 'primary';
        } else {
            $url           = '' !== $text('url_choice') ? $text('url_choice') : $text('url');
            $config['url'] = $clean->url($url, ['http', 'https', 'webcal']);
            if ('' === $config['url']) {
                return self::back('error', __('Enter a valid address (https://…).', 'rezervacie'), $id, $provider);
            }
        }
        if ('caldav' === $provider) {
            $config['user'] = $text('user');
            // Heslo sa nečistí (môže obsahovať ľubovoľné znaky), ukladá sa zašifrované a nikdy sa nevracia.
            $pass = $raw('pass');
            if ('' !== $pass) {
                $config['pass'] = $this->k->secrets()->encrypt($pass);
            }
        }
        $data  = [
            'name'         => '' !== $text('name') ? $text('name') : $m->providers()[$provider],
            'provider'     => $provider,
            'worker_id'    => abs((int) $raw('worker_id')),
            'do_push'      => 'ics' !== $provider && $on('do_push'),
            'do_pull'      => $on('do_pull'),
            'pull_changes' => 'ics' !== $provider && $on('pull_changes'),
            'details'      => $on('details'),
            'active'       => $on('active'),
        ];
        $error = 'caldav' === $provider ? $this->discover($config) : '';
        if ('' !== $error) {
            $data['active'] = false;
        }
        $data['config'] = $config;
        $id             = $m->save($id, $data);
        if ('' !== $error) {
            /* translators: %s: error message. */
            $text = sprintf(__('%s The connection is saved as disabled.', 'rezervacie'), $error);
            return self::back('error', $text, $id);
        }
        $saved = $m->get($id);
        return self::back(
            'ok',
            /* translators: %s: result of the immediate sync, or empty string. */
            sprintf(__('Saved. %s', 'rezervacie'), $saved && $saved['active'] ? $m->sync($saved) : '')
        );
    }

    /**
     * Zmaže pripojenie (neznáme ID hlási zmazanie rovnako).
     *
     * @return array{notice:array{0:string,1:string},edit:int,provider:string}
     */
    public function delete(int $id): array
    {
        $this->k->get(Manager::class)->remove($id);
        return self::back('ok', __(
            'The connection is deleted. Events already written to the external calendar remain there.',
            'rezervacie'
        ));
    }

    /**
     * Hneď zapíše čakajúce rezervácie, zosynchronizuje pripojenie a znova zapíše zmeny.
     *
     * @return array{notice:array{0:string,1:string},edit:int,provider:string}
     */
    public function now(int $id): array
    {
        $m   = $this->k->get(Manager::class);
        $cal = $m->get($id);
        if (!$cal) {
            return self::back('error', __('The connection does not exist.', 'rezervacie'));
        }
        $m->push();
        $result = $m->sync($cal);
        $m->push();
        // Stav sa zisťuje znova z databázy (last_error), text správy závisí od jazyka.
        $after = $m->get($id);
        return self::back($after && $after['last_error'] ? 'error' : 'ok', $result);
    }

    /**
     * Uloží Client ID a nový Client Secret aplikácie Google (prázdny Client Secret ponechá uložený).
     *
     * @param array<string,mixed> $in Polia formulára client_id a client_secret.
     * @return array{notice:array{0:string,1:string},edit:int,provider:string}
     */
    public function googleApp(array $in): array
    {
        $clean   = $this->k->get(Sanitizer::class);
        $str     = fn (string $key): string => isset($in[$key]) && is_scalar($in[$key]) ? (string) $in[$key] : '';
        $changes = ['google_client_id' => $clean->text($str('client_id'))];
        $secret  = $clean->text($str('client_secret'));
        if ('' !== $secret) {
            $changes['google_client_secret'] = $this->k->secrets()->encrypt($secret);
        }
        $this->k->get(Manager::class)->saveOptions($changes);
        return self::back('ok', __('Google app credentials are saved.', 'rezervacie'));
    }

    /**
     * Adresa súhlasu Google s novým stavom OAuth, alebo chyba bez údajov aplikácie.
     *
     * @return array{redirect:string}|array{notice:array{0:string,1:string},edit:int,provider:string}
     */
    public function googleConnect(): array
    {
        $opt = $this->k->get(Manager::class)->options();
        if ('' === $opt['google_client_id'] || '' === $opt['google_client_secret']) {
            return self::back('error', __("First save the Google app's Client ID and Client Secret.", 'rezervacie'));
        }
        $state = Token::random(32);
        $this->k->cache()->set(self::stateKey($this->k->actor()->userId()), $state, self::STATE_TTL);
        $uri = $this->k->get(SyncExtras::class)->redirectUri();
        return ['redirect' => (new Google($this->k, []))->authUrl($state, $uri)];
    }

    /**
     * Overí CalDAV a nastaví adresu nájdeného kalendára alebo ponuku kalendárov.
     *
     * @param array<string,mixed> $config Nastavenia pripojenia (upraví ich).
     * @return string Chyba alebo prázdny reťazec.
     */
    private function discover(array &$config): string
    {
        unset($config['choices']);
        try {
            $found = (new Caldav($this->k, ['config' => $config]))->discover();
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
        $slash = rtrim((string) $config['url'], '/\\') . '/';
        if (in_array($slash, array_column($found, 'url'), true)) {
            $config['url'] = $slash;
        } elseif (1 === count($found)) {
            $config['url'] = $found[0]['url'];
        } elseif ($found) {
            $config['choices'] = $found;
            return __('The account has more than one calendar – choose one and save again.', 'rezervacie');
        } else {
            return __('No calendar was found on the account.', 'rezervacie');
        }
        return '';
    }

    /**
     * Hláška a cieľ ako parametre presmerovania back() pluginu.
     *
     * @return array{notice:array{0:string,1:string},edit:int,provider:string}
     */
    private static function back(string $type, string $text, int $edit = 0, string $provider = ''): array
    {
        return ['notice' => [$type, $text], 'edit' => $edit, 'provider' => $provider];
    }
}
