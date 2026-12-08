<?php

/**
 * - Stránka Synchronizácia kalendárov: zoznam pripojení, údaje aplikácie Google a odbery .ics, alebo formulár.
 * - Robí to isté ako Calendars::render pluginu, výsledok však vracia ako dáta pre admin-ui.
 * - Texty a hodnoty sú surové; admin-ui ich zobrazí ako text po escapovaní HTML (entity sa zobrazia ako znaky).
 * - Heslo CalDAV a Client Secret sa nikdy nevracajú; dáta povedia len, či sú uložené.
 * - Jednorazovú hlášku po návrate z Google (rzv_sync_msg_{používateľ}) stránka zobrazí raz a zmaže.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Sync;

use Prenota\Core\Calendar\Sync\Google;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class SyncPage
{
    private const HELP_ERROR = 'color:#b32d2e';

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Kľúč jednorazovej hlášky používateľa v medzipamäti.
     */
    public static function flashKey(int $userId): string
    {
        return 'rzv_sync_msg_' . $userId;
    }

    /**
     * Stránka pre parametre edit a provider: formulár, ak je pripojenie alebo nový typ caldav/ics, inak zoznam.
     *
     * @param int|null $edit     ID pripojenia na úpravu, 0 pre nové, null pre zoznam.
     * @param string   $provider Typ nového pripojenia.
     * @return array<string,mixed>
     */
    public function data(?int $edit, string $provider): array
    {
        $out      = ['title' => __('Calendar sync', 'rezervacie'), 'notice' => $this->flash()];
        $provider = Sanitize::key($provider);
        if (null !== $edit) {
            $cal = $edit ? $this->k->get(Manager::class)->get($edit) : null;
            if ($cal || in_array($provider, ['caldav', 'ics'], true)) {
                return $out + $this->form($cal, $cal ? (string) $cal['provider'] : $provider);
            }
        }
        return $out + $this->listing();
    }

    /**
     * Jednorazová hláška {type, text} alebo null; po prečítaní sa zmaže.
     *
     * @return array{type:string,text:string}|null
     */
    private function flash(): ?array
    {
        $key = self::flashKey($this->k->actor()->userId());
        $msg = $this->k->cache()->get($key);
        if (!is_array($msg)) {
            return null;
        }
        $this->k->cache()->delete($key);
        return ['type' => 'error' === ($msg[0] ?? '') ? 'error' : 'success', 'text' => (string) ($msg[1] ?? '')];
    }

    /**
     * Zoznam pripojení, aplikácia Google a odbery .ics.
     *
     * @return array<string,mixed>
     */
    private function listing(): array
    {
        $m       = $this->k->get(Manager::class);
        $db      = $this->k->repo(Tables::class);
        $urls    = $this->k->urls();
        $workers = array_column($db->all('workers', '1=1', 'name ASC'), 'name', 'id');
        $rows    = [];
        foreach ($m->calendars() as $cal) {
            $dir = [];
            if ($cal['do_push']) {
                $dir[] = __('bookings → calendar', 'rezervacie');
            }
            if ($cal['do_pull']) {
                $dir[] = __('events → blocked time', 'rezervacie');
            }
            if ($cal['do_push'] && $cal['pull_changes']) {
                $dir[] = __('move/delete → booking', 'rezervacie');
            }
            $wid    = (int) $cal['worker_id'];
            $rows[] = [
                'calendar_id' => (int) $cal['id'],
                'name'        => (string) $cal['name'],
                'url'         => $urls->admin('rzv-sync', ['edit' => (int) $cal['id']]),
                'disabled'    => $cal['active'] ? null : '(' . __('disabled', 'rezervacie') . ')',
                'type'        => (string) ($m->providers()[$cal['provider']] ?? $cal['provider']),
                'worker'      => $wid
                    ? (string) ($workers[$wid] ?? '?')
                    : __('Everyone (entire business)', 'rezervacie'),
                'direction'   => implode(', ', $dir),
                'last_sync'   => $cal['last_sync'] ? (string) $cal['last_sync'] : '–',
                'error'       => $cal['last_error'] ? (string) $cal['last_error'] : null,
                'buttons'     => [
                    ['action' => 'now', 'label' => __('Sync now', 'rezervacie'), 'class' => 'button button-small'],
                    [
                        'action'  => 'delete',
                        'label'   => __('Delete', 'rezervacie'),
                        'class'   => 'button button-small button-link-delete',
                        'confirm' => __('Delete this connection?', 'rezervacie'),
                    ],
                ],
            ];
        }
        $opt      = $m->options();
        $redirect = $this->k->get(SyncExtras::class)->redirectUri();
        $feeds = [0 => __('All bookings', 'rezervacie')]
            + array_column($db->all('workers', 'active = 1', 'name ASC'), 'name', 'id');
        $feedRows = [];
        foreach ($feeds as $id => $name) {
            $feedRows[] = $this->row((string) $name, [[
                'tag'      => 'input',
                'type'     => 'text',
                'class'    => 'large-text code',
                'readonly' => '',
                'onfocus'  => 'this.select()',
                'value'    => $m->feedUrl((int) $id),
            ]]);
        }
        $info = sprintf(
            /* translators: %1$s: opening link tag to Google Cloud Console, %2$s: closing link tag. */
            Html::esc(__(
                'For Google Calendar, create an OAuth client of type "Web application" in '
                . '%1$sGoogle Cloud Console%2$s, enable the Google Calendar API, and add this address '
                . 'to the allowed redirect URIs:',
                'rezervacie'
            )),
            '<a href="https://console.cloud.google.com/apis/credentials" target="_blank" rel="noopener">',
            '</a>'
        );
        return [
            'view'       => 'list',
            'intro'      => __(
                'Bookings are written to connected calendars, and their events block available time slots. '
                . 'Sync runs every 15 minutes; a booking is usually written within a minute.',
                'rezervacie'
            ),
            'add'        => [
                [
                    'label' => __('Add CalDAV calendar', 'rezervacie'),
                    'url'   => $urls->admin('rzv-sync', ['edit' => 0, 'provider' => 'caldav']),
                    'class' => 'button button-primary',
                ],
                [
                    'label' => __('Add .ics subscription feed', 'rezervacie'),
                    'url'   => $urls->admin('rzv-sync', ['edit' => 0, 'provider' => 'ics']),
                    'class' => 'button',
                ],
            ],
            'connect'    => [
                'action' => 'google_connect',
                'label'  => __('Connect Google Calendar (Gmail)', 'rezervacie'),
                'class'  => 'button',
            ],
            'columns'    => [
                __('Name', 'rezervacie'),
                __('Type', 'rezervacie'),
                __('Staff member', 'rezervacie'),
                __('Direction', 'rezervacie'),
                __('Last sync', 'rezervacie'),
                '',
            ],
            'rows'       => $rows,
            'empty'      => __('No calendar connected yet.', 'rezervacie'),
            'google_app' => [
                'heading' => __('Google App', 'rezervacie'),
                'info'    => $info . '<br><code>' . Html::esc($redirect) . '</code>',
                'rows'    => [
                    $this->row('Client ID', [[
                        'tag'   => 'input',
                        'type'  => 'text',
                        'class' => 'large-text',
                        'name'  => 'client_id',
                        'value' => $opt['google_client_id'],
                    ]]),
                    $this->row('Client Secret', [[
                        'tag'          => 'input',
                        'type'         => 'password',
                        'class'        => 'regular-text',
                        'name'         => 'client_secret',
                        'autocomplete' => 'new-password',
                        'value'        => '',
                    ]], '' !== $opt['google_client_secret'] ? [
                        [__('Saved – fill in only to change it.', 'rezervacie'), ''],
                    ] : []),
                ],
                'submit'  => [__('Save app credentials', 'rezervacie'), 'button'],
            ],
            'feeds'      => [
                'heading' => __('Booking subscription (.ics)', 'rezervacie'),
                'intro'   => __(
                    'Add these secret addresses to any calendar as a subscription (Outlook, Apple, Google, '
                    . 'Thunderbird). The calendar fetches bookings itself, usually with a delay of a few hours; '
                    . 'changes made there are not sent back.',
                    'rezervacie'
                ),
                'rows'    => $feedRows,
            ],
        ];
    }

    /**
     * Formulár pripojenia.
     *
     * @param array<string,mixed>|null $cal      Upravované pripojenie alebo null pre nové.
     * @param string                   $provider Typ pripojenia.
     * @return array<string,mixed>
     */
    private function form(?array $cal, string $provider): array
    {
        $m      = $this->k->get(Manager::class);
        $config = $cal ? (array) $cal['config'] : [];
        $val    = fn (string $key, mixed $fallback): mixed => $cal ? $cal[$key] : $fallback;
        $label  = $m->providers()[$provider] ?? $provider;
        $str    = fn (mixed $v): string => is_scalar($v) ? (string) $v : '';
        $rows   = [];
        $rows[] = $this->row(__('Name', 'rezervacie'), [[
            'tag'   => 'input',
            'type'  => 'text',
            'class' => 'regular-text',
            'name'  => 'name',
            'value' => $str($val('name', '')),
        ]]);
        if ('caldav' === $provider) {
            $choices = (array) ($config['choices'] ?? []);
            if ($choices) {
                $opts = [['', __('– select a calendar –', 'rezervacie'), false]];
                foreach ($choices as $c) {
                    $opts[] = [$str($c['url'] ?? ''), $str($c['name'] ?? ''), false];
                }
                $rows[] = $this->row(__('Calendars found', 'rezervacie'), [[
                    'tag'     => 'select',
                    'name'    => 'url_choice',
                    'options' => $opts,
                ]]);
            }
            $rows[] = $this->row(__('Address', 'rezervacie'), [[
                'tag'         => 'input',
                'type'        => 'url',
                'class'       => 'large-text',
                'name'        => 'url',
                'value'       => $str($config['url'] ?? ''),
                'placeholder' => 'https://cloud.example.sk/remote.php/dav',
            ]], [[sprintf(
                /* translators: %1$s: Nextcloud server address example, %2$s: iCloud server address example,
                   %3$s: Fastmail server address example. */
                __(
                    'Address of the calendar, the account, or just the server – calendars are found automatically. '
                    . 'Nextcloud: %1$s, iCloud: %2$s, Fastmail: %3$s.',
                    'rezervacie'
                ),
                'https://server/remote.php/dav',
                'https://caldav.icloud.com',
                'https://caldav.fastmail.com'
            ), '']]);
            $rows[] = $this->row(__('User', 'rezervacie'), [[
                'tag'          => 'input',
                'type'         => 'text',
                'class'        => 'regular-text',
                'name'         => 'user',
                'autocomplete' => 'off',
                'value'        => $str($config['user'] ?? ''),
            ]]);
            $rows[] = $this->row(__('Password', 'rezervacie'), [[
                'tag'          => 'input',
                'type'         => 'password',
                'class'        => 'regular-text',
                'name'         => 'pass',
                'autocomplete' => 'new-password',
                'value'        => '',
            ]], [[
                (empty($config['pass']) ? '' : __('Password is saved – fill in only to change it.', 'rezervacie') . ' ')
                    . __('We recommend an app password, not your main account password.', 'rezervacie'),
                '',
            ]]);
        } elseif ('ics' === $provider) {
            $rows[] = $this->row(__('.ics address', 'rezervacie'), [[
                'tag'         => 'input',
                'type'        => 'url',
                'class'       => 'large-text',
                'name'        => 'url',
                'value'       => $str($config['url'] ?? ''),
                'placeholder' => 'https://…/calendar.ics',
            ]], [[__(
                'Secret calendar address in iCal format (Outlook: Share calendar → ICS, '
                . 'Google: Secret address in iCal format).',
                'rezervacie'
            ), '']]);
        } elseif ('google' === $provider && $cal) {
            $rows[] = $this->googleRow($cal, $config);
        }
        $workers = [['0', __('Everyone (entire business)', 'rezervacie'), false]];
        $wid     = (int) $val('worker_id', 0);
        foreach ($this->k->repo(Tables::class)->all('workers', '1=1', 'name ASC') as $w) {
            $workers[] = [(string) (int) $w['id'], (string) $w['name'], $wid === (int) $w['id']];
        }
        $rows[] = $this->row(__('Staff member', 'rezervacie'), [[
            'tag'     => 'select',
            'name'    => 'worker_id',
            'options' => $workers,
        ]], [[__(
            "Only this staff member's bookings go into the calendar, and events from the calendar only block "
            . 'their time slots.',
            'rezervacie'
        ), '']]);
        $checks = [];
        $check  = fn (string $name, string $text): array => [
            'tag'     => 'input',
            'type'    => 'checkbox',
            'name'    => $name,
            'value'   => '1',
            'checked' => (bool) $val($name, 1),
            'label'   => $text,
        ];
        if ('ics' !== $provider) {
            $checks[] = $check('do_push', __('Write bookings to the calendar', 'rezervacie'));
            $checks[] = $check('pull_changes', __(
                'Apply a moved or deleted booking event in the calendar to the booking (the customer gets an email)',
                'rezervacie'
            ));
            $checks[] = $check(
                'details',
                __("Include the customer's name and contact details in the event", 'rezervacie')
            );
        }
        $checks[] = $check('do_pull', __('Events from the calendar block available time slots', 'rezervacie'));
        $checks[] = $check('active', __('Connection is enabled', 'rezervacie'));
        $rows[]   = $this->row(__('Sync', 'rezervacie'), $checks);
        return [
            'view'    => 'form',
            'heading' => $cal
                /* translators: %s: calendar connection type. */
                ? sprintf(__('Edit: %s', 'rezervacie'), $label)
                /* translators: %s: calendar connection type. */
                : sprintf(__('New connection: %s', 'rezervacie'), $label),
            'hidden'  => [
                'action'      => 'rezervacie_sync_save',
                'calendar_id' => (int) ($cal['id'] ?? 0),
                'provider'    => $provider,
            ],
            'rows'    => $rows,
            'submit'  => [__('Save and verify connection', 'rezervacie'), 'button button-primary'],
            'back'    => ['label' => __('← Back to list', 'rezervacie'), 'url' => $this->k->urls()->admin('rzv-sync')],
        ];
    }

    /**
     * Riadok s výberom kalendára Google; pri chybe pole s ID kalendára a červená nápoveda.
     *
     * @param array<string,mixed> $cal    Pripojenie.
     * @param array<string,mixed> $config Nastavenia pripojenia.
     * @return array<string,mixed>
     */
    private function googleRow(array $cal, array $config): array
    {
        $current = is_scalar($config['calendar_id'] ?? null) ? (string) $config['calendar_id'] : '';
        try {
            $opts = [];
            foreach ((new Google($this->k, $cal))->calendars() as $c) {
                $opts[] = [(string) $c['id'], (string) $c['name'], $current === (string) $c['id']];
            }
            return $this->row(__('Calendar', 'rezervacie'), [[
                'tag'     => 'select',
                'name'    => 'calendar_id',
                'options' => $opts,
            ]]);
        } catch (\RuntimeException $e) {
            return $this->row(__('Calendar', 'rezervacie'), [[
                'tag'   => 'input',
                'type'  => 'text',
                'class' => 'regular-text',
                'name'  => 'calendar_id',
                'value' => isset($config['calendar_id']) ? $current : 'primary',
            ]], [[$e->getMessage(), self::HELP_ERROR]]);
        }
    }

    /**
     * Riadok tabuľky formulára: popis, ovládacie prvky a nápovedy [text, štýl].
     *
     * @param list<array<string,mixed>>      $controls Ovládacie prvky.
     * @param list<array{0:string,1:string}> $help     Nápovedy pod prvkami.
     * @return array{label:string,controls:list<array<string,mixed>>,help:list<array{0:string,1:string}>}
     */
    private function row(string $label, array $controls, array $help = []): array
    {
        return ['label' => $label, 'controls' => $controls, 'help' => $help];
    }
}
