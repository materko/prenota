<?php

/**
 * - Pripojenie na Kalendár Google (účet Gmail / Google Workspace) cez OAuth 2.0 a Calendar API v3.
 * - Poskytovateľ Google Calendar.
 * - Návratová adresa OAuth je koncový bod WordPressu, vrstva ju dodá parametrom.
 */

declare(strict_types=1);

namespace Prenota\Core\Calendar\Sync;

use Prenota\Core\Domain\Format;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class Google extends Provider
{
    private const API       = 'https://www.googleapis.com/calendar/v3';
    private const AUTH_URL  = 'https://accounts.google.com/o/oauth2/v2/auth';
    private const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    private const SCOPES    = 'https://www.googleapis.com/auth/calendar.events '
        . 'https://www.googleapis.com/auth/calendar.calendarlist.readonly';

    /**
     * Adresa súhlasu Google.
     *
     * @param string $state       Hodnota state (ochrana proti CSRF).
     * @param string $redirectUri Presmerovacia adresa (koncový bod WordPressu).
     * @return string URL, na ktorú sa presmeruje správca.
     */
    public function authUrl(string $state, string $redirectUri): string
    {
        $opt = $this->k->get(Manager::class)->options();
        return self::AUTH_URL . '?' . http_build_query([
            'client_id'     => $opt['google_client_id'],
            'redirect_uri'  => $redirectUri,
            'response_type' => 'code',
            'scope'         => self::SCOPES,
            'access_type'   => 'offline',
            'prompt'        => 'consent',
            'state'         => $state,
        ]);
    }

    /**
     * Vymení autorizačný kód za tokeny.
     *
     * @param string $code        Kód z presmerovania.
     * @param string $redirectUri Presmerovacia adresa zhodná s authUrl().
     * @return array<string,mixed> Nastavenia pripojenia (zašifrované tokeny, platnosť).
     * @throws \RuntimeException Ak Google kód odmietne alebo nevráti obnovovací token.
     */
    public function exchange(string $code, string $redirectUri): array
    {
        $data = $this->tokenRequest([
            'grant_type'   => 'authorization_code',
            'code'         => $code,
            'redirect_uri' => $redirectUri,
        ]);
        if (empty($data['refresh_token'])) {
            throw new \RuntimeException(
                __(
                    'Google did not return a refresh token. Remove the app\'s access in your Google account, '
                    . 'then connect it again.',
                    'rezervacie'
                )
            );
        }
        return [
            'refresh_token' => $this->k->secrets()->encrypt((string) $data['refresh_token']),
            'access_token'  => $this->k->secrets()->encrypt((string) $data['access_token']),
            'expires'       => $this->k->clock()->now() + (int) ($data['expires_in'] ?? 3600) - 60,
            'calendar_id'   => 'primary',
        ];
    }

    /**
     * Kalendáre účtu, do ktorých sa dá zapisovať.
     *
     * @return array<int,array{id:string,name:string}> Kalendáre.
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    public function calendars(): array
    {
        $res = $this->api('GET', '/users/me/calendarList', ['minAccessRole' => 'writer']);
        if (200 !== $res['code']) {
            $this->fail(__('Reading the calendar list', 'rezervacie'), $res);
        }
        $out = [];
        foreach ((array) (self::json($res)['items'] ?? []) as $c) {
            $out[] = [
                'id'   => (string) $c['id'],
                'name' => (string) ($c['summaryOverride'] ?? $c['summary'] ?? $c['id']),
            ];
        }
        return $out;
    }

    /**
     * Udalosti kalendára v okne; opakované udalosti rozvinie Google.
     *
     * @return array<int,array<string,mixed>> Udalosti v jednotnom tvare.
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    public function listEvents(int $from, int $to): array
    {
        $out   = [];
        $query = [
            'timeMin'      => gmdate('Y-m-d\TH:i:s\Z', $from),
            'timeMax'      => gmdate('Y-m-d\TH:i:s\Z', $to),
            'singleEvents' => 'true',
            'showDeleted'  => 'true',
            'maxResults'   => 2500,
        ];
        for ($page = 0; $page < 20; $page++) {
            $res = $this->api('GET', $this->eventsPath(), $query);
            if (200 !== $res['code']) {
                $this->fail(__('Reading the calendar', 'rezervacie'), $res);
            }
            $data = self::json($res);
            foreach ((array) ($data['items'] ?? []) as $item) {
                $out[] = $this->normalize((array) $item);
            }
            if (empty($data['nextPageToken'])) {
                break;
            }
            $query['pageToken'] = $data['nextPageToken'];
        }
        return $out;
    }

    /**
     * Vytvorí alebo upraví udalosť rezervácie.
     *
     * @param array<string,mixed> $event    Udalosť rezervácie.
     * @param string              $remoteId ID udalosti v Google alebo prázdny reťazec.
     * @return string ID udalosti v Google.
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    public function upsert(array $event, string $remoteId): string
    {
        $body = [
            'summary'            => (string) ($event['summary'] ?? ''),
            'description'        => (string) ($event['description'] ?? ''),
            'location'           => (string) ($event['location'] ?? ''),
            'start'              => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', (int) $event['start'])],
            'end'                => ['dateTime' => gmdate('Y-m-d\TH:i:s\Z', (int) $event['end'])],
            'status'             => empty($event['tentative']) ? 'confirmed' : 'tentative',
            'transparency'       => 'opaque',
            'extendedProperties' => ['private' => ['rzvBooking' => (string) (int) $event['booking_id']]],
        ];
        if ('' !== $remoteId) {
            $res = $this->api('PATCH', $this->eventsPath() . '/' . rawurlencode($remoteId), [], $body);
            if (200 === $res['code']) {
                return (string) (self::json($res)['id'] ?? $remoteId);
            }
            if (!in_array($res['code'], [404, 410], true)) {
                $this->fail(__('Editing the event', 'rezervacie'), $res);
            }
        }
        $res = $this->api('POST', $this->eventsPath(), [], $body);
        if (200 !== $res['code']) {
            $this->fail(__('Creating the event', 'rezervacie'), $res);
        }
        $id = (string) (self::json($res)['id'] ?? '');
        if ('' === $id) {
            throw new \RuntimeException(__('Google did not return an event ID.', 'rezervacie'));
        }
        return $id;
    }

    /**
     * Zmaže udalosť.
     *
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    public function delete(string $remoteId): void
    {
        $res = $this->api('DELETE', $this->eventsPath() . '/' . rawurlencode($remoteId));
        if (!in_array($res['code'], [200, 204, 404, 410], true)) {
            $this->fail(__('Deleting the event', 'rezervacie'), $res);
        }
    }

    /**
     * Overí, či udalosť existuje a nie je zrušená.
     *
     * @return bool False pri 404/410 alebo stave cancelled.
     * @throws \RuntimeException Pri inej chybe.
     */
    public function exists(string $remoteId): bool
    {
        $res = $this->api('GET', $this->eventsPath() . '/' . rawurlencode($remoteId));
        if (in_array($res['code'], [404, 410], true)) {
            return false;
        }
        if (200 !== $res['code']) {
            $this->fail(__('Checking the event', 'rezervacie'), $res);
        }
        return 'cancelled' !== (self::json($res)['status'] ?? '');
    }

    /**
     * Prevedie udalosť Google na jednotný tvar.
     *
     * @param array<string,mixed> $item Udalosť z API.
     * @return array<string,mixed> Udalosť: id, occ, start, end, all_day, summary, busy, cancelled, booking_id.
     */
    private function normalize(array $item): array
    {
        $allDay = isset($item['start']['date']);
        $time   = function (mixed $v): int {
            $v = (array) $v;
            if (isset($v['dateTime'])) {
                return (int) strtotime((string) $v['dateTime']);
            }
            return isset($v['date']) ? $this->k->get(Format::class)->ts($v['date'] . ' 00:00:00') : 0;
        };
        return [
            'id'         => (string) ($item['id'] ?? ''),
            'occ'        => '',
            'start'      => $time($item['start'] ?? []),
            'end'        => $time($item['end'] ?? []),
            'all_day'    => $allDay,
            'summary'    => (string) ($item['summary'] ?? ''),
            'busy'       => 'transparent' !== ($item['transparency'] ?? 'opaque'),
            'cancelled'  => 'cancelled' === ($item['status'] ?? ''),
            'booking_id' => (int) ($item['extendedProperties']['private']['rzvBooking'] ?? 0),
        ];
    }

    /**
     * Cesta k udalostiam zvoleného kalendára.
     */
    private function eventsPath(): string
    {
        return '/calendars/' . rawurlencode((string) ($this->config['calendar_id'] ?? 'primary')) . '/events';
    }

    /**
     * Volanie Calendar API s platným prístupovým tokenom.
     *
     * @param array<string,mixed>      $query Parametre v adrese.
     * @param array<string,mixed>|null $body  JSON telo.
     * @return array{code:int,body:string,headers:array<string,string>} Odpoveď.
     * @throws \RuntimeException Ak sa spojenie alebo obnova tokenu nepodarí.
     */
    private function api(string $method, string $path, array $query = [], ?array $body = null): array
    {
        $args = [
            'headers' => [
                'Authorization' => 'Bearer ' . $this->accessToken(),
                'Accept'        => 'application/json',
            ],
        ];
        if (null !== $body) {
            $args['headers']['Content-Type'] = 'application/json; charset=utf-8';
            $args['body']                    = json_encode($body);
        }
        return $this->request($method, self::API . $path . ($query ? '?' . http_build_query($query) : ''), $args);
    }

    /**
     * Platný prístupový token; po vypršaní ho obnoví a uloží.
     *
     * @throws \RuntimeException Ak pripojenie nemá obnovovací token alebo ho Google odmietne.
     */
    private function accessToken(): string
    {
        $token = $this->k->secrets()->decrypt((string) ($this->config['access_token'] ?? ''));
        if ('' !== $token && (int) ($this->config['expires'] ?? 0) > $this->k->clock()->now()) {
            return $token;
        }
        $refresh = $this->k->secrets()->decrypt((string) ($this->config['refresh_token'] ?? ''));
        if ('' === $refresh) {
            throw new \RuntimeException(
                __('Google Calendar is not connected – connect the account again.', 'rezervacie')
            );
        }
        $data = $this->tokenRequest([
            'grant_type'    => 'refresh_token',
            'refresh_token' => $refresh,
        ]);
        $token                         = (string) $data['access_token'];
        $this->config['access_token']  = $this->k->secrets()->encrypt($token);
        $this->config['expires']       = $this->k->clock()->now() + (int) ($data['expires_in'] ?? 3600) - 60;
        if (!empty($this->calendar['id'])) {
            $this->k->get(Manager::class)->saveConfig((int) $this->calendar['id'], $this->config);
        }
        return $token;
    }

    /**
     * Požiadavka na tokenový koncový bod Google.
     *
     * @param array<string,string> $params Parametre podľa typu grantu.
     * @return array<string,mixed> Odpoveď s access_token.
     * @throws \RuntimeException Ak Google požiadavku odmietne.
     */
    private function tokenRequest(array $params): array
    {
        $opt = $this->k->get(Manager::class)->options();
        try {
            $res = $this->k->http()->request(
                'POST',
                self::TOKEN_URL,
                [
                    'timeout' => 20,
                    'body'    => $params + [
                        'client_id'     => $opt['google_client_id'],
                        'client_secret' => $this->k->secrets()->decrypt($opt['google_client_secret']),
                    ],
                ]
            );
        } catch (HttpError $e) {
            throw new \RuntimeException(
                Html::esc(
                    sprintf(
                        /* translators: %s: connection error message. */
                        __('Connection to Google failed: %s', 'rezervacie'),
                        $e->getMessage()
                    )
                )
            );
        }
        $data = (array) $res->json();
        if (200 !== $res->status || empty($data['access_token'])) {
            $why = (string) ($data['error_description'] ?? $data['error'] ?? '');
            throw new \RuntimeException(
                Html::esc(
                    sprintf(
                        /* translators: %s: reason Google gave for refusing the login, or "unknown error". */
                        __('Google refused the login: %s', 'rezervacie'),
                        '' !== $why ? $why : __('unknown error', 'rezervacie')
                    )
                )
            );
        }
        return $data;
    }

    /**
     * Dekóduje JSON odpoveď.
     *
     * @param array{code:int,body:string,headers:array<string,string>} $res Odpoveď.
     * @return array<string,mixed> Dáta (prázdne pole pri neplatnom JSON).
     */
    private static function json(array $res): array
    {
        $data = json_decode($res['body'], true);
        return is_array($data) ? $data : [];
    }
}
