<?php

/**
 * - Test poskytovateľa Google Calendar: čítanie, zápis, mazanie a overenie udalostí.
 * - Prihlásenie (authUrl, exchange) a obnova tokenu cez Manager vyžadujú triedu iného agenta
 *   (Prenota\Core\Calendar\Sync\Manager); tie testy sa dočasne vynechávajú, ak ešte neexistuje.
 * - Odpovede servera sa podsúvajú cez TestKernel->responses, požiadavky sa čítajú z ->requests.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests\Calendar\Sync;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Calendar\Sync\Google;
use Prenota\Core\Calendar\Sync\Manager;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Tests\TestKernel;

final class GoogleTest extends TestCase
{
    /**
     * @param array<string,mixed> $config
     */
    private function provider(TestKernel $t, array $config, int $calendarId = 0): Google
    {
        $calendar = ['config' => $config];
        if ($calendarId) {
            $calendar['id'] = $calendarId;
        }
        return new Google($t->kernel, $calendar);
    }

    /**
     * Platný (neexspirovaný) prístupový token, aby sa nemusel obnovovať cez Manager.
     *
     * @return array<string,mixed>
     */
    private function configWithFreshToken(TestKernel $t, string $calendarId = 'primary'): array
    {
        return [
            'calendar_id'  => $calendarId,
            'access_token' => $t->kernel->secrets()->encrypt('tok-live'),
            'expires'      => $t->kernel->clock()->now() + 3600,
        ];
    }

    public function testCalendarsListsWritableCalendars(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, $this->configWithFreshToken($t));
        $t->responses[] = new HttpResponse(200, json_encode([
            'items' => [
                ['id' => 'primary', 'summary' => 'jana@example.com'],
                ['id' => 'abc@group.calendar.google.com', 'summary' => 'Práca', 'summaryOverride' => 'Pracovný'],
            ],
        ]) ?: '');

        $list = $prov->calendars();
        self::assertSame(
            [
                ['id' => 'primary', 'name' => 'jana@example.com'],
                ['id' => 'abc@group.calendar.google.com', 'name' => 'Pracovný'],
            ],
            $list
        );
        self::assertSame('Bearer tok-live', $t->requests[0][2]['headers']['Authorization']);
    }

    public function testListEventsNormalizesTimedAndAllDayEvents(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, $this->configWithFreshToken($t));
        $t->responses[] = new HttpResponse(200, json_encode([
            'items' => [
                [
                    'id' => 'evt1', 'summary' => 'Masáž', 'status' => 'confirmed', 'transparency' => 'opaque',
                    'start' => ['dateTime' => '2027-04-01T09:00:00Z'], 'end' => ['dateTime' => '2027-04-01T10:00:00Z'],
                    'extendedProperties' => ['private' => ['rzvBooking' => '7']],
                ],
                [
                    'id' => 'evt2', 'summary' => 'Dovolenka', 'status' => 'cancelled', 'transparency' => 'transparent',
                    'start' => ['date' => '2027-04-05'], 'end' => ['date' => '2027-04-06'],
                ],
            ],
        ]) ?: '');

        $events = $prov->listEvents(0, 1);
        self::assertCount(2, $events);
        self::assertSame('evt1', $events[0]['id']);
        self::assertSame(gmmktime(9, 0, 0, 4, 1, 2027), $events[0]['start']);
        self::assertFalse($events[0]['all_day']);
        self::assertTrue($events[0]['busy']);
        self::assertFalse($events[0]['cancelled']);
        self::assertSame(7, $events[0]['booking_id']);
        self::assertTrue($events[1]['all_day']);
        self::assertFalse($events[1]['busy']);
        self::assertTrue($events[1]['cancelled']);
    }

    public function testUpsertPatchesExistingEventAndFallsBackToPostOn404(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, $this->configWithFreshToken($t));
        $event = [
            'start' => 0, 'end' => 3600, 'summary' => 'x', 'description' => '', 'location' => '',
            'tentative' => false, 'booking_id' => 9,
        ];

        $t->responses[] = new HttpResponse(200, json_encode(['id' => 'evt1']) ?: '');
        self::assertSame('evt1', $prov->upsert($event, 'evt1'));
        self::assertSame('PATCH', $t->requests[0][0]);

        $t->responses[] = new HttpResponse(404, '');
        $t->responses[] = new HttpResponse(200, json_encode(['id' => 'evt2']) ?: '');
        self::assertSame('evt2', $prov->upsert($event, 'evt1'));
        self::assertSame('POST', $t->requests[2][0]);
    }

    public function testUpsertThrowsWhenCreateResponseHasNoId(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, $this->configWithFreshToken($t));
        $t->responses[] = new HttpResponse(200, json_encode([]) ?: '');
        try {
            $prov->upsert(
                ['start' => 0, 'end' => 1, 'summary' => '', 'description' => '', 'location' => '', 'booking_id' => 1],
                ''
            );
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame('Google did not return an event ID.', $e->getMessage());
        }
    }

    public function testDeleteAcceptsNotFoundAndFailsOnOtherStatus(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, $this->configWithFreshToken($t));
        $t->responses[] = new HttpResponse(404, '');
        $prov->delete('evt1');

        $t->responses[] = new HttpResponse(500, 'err');
        try {
            $prov->delete('evt1');
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Deleting the event', $e->getMessage());
        }
    }

    public function testExistsReturnsFalseWhenMissingOrCancelled(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, $this->configWithFreshToken($t));

        $t->responses[] = new HttpResponse(404, '');
        self::assertFalse($prov->exists('evt1'));

        $t->responses[] = new HttpResponse(200, json_encode(['status' => 'cancelled']) ?: '');
        self::assertFalse($prov->exists('evt1'));

        $t->responses[] = new HttpResponse(200, json_encode(['status' => 'confirmed']) ?: '');
        self::assertTrue($prov->exists('evt1'));
    }

    public function testAccessTokenThrowsWhenNotConnected(): void
    {
        $t    = new TestKernel();
        $prov = $this->provider($t, []);
        try {
            $prov->exists('evt1');
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertSame('Google Calendar is not connected – connect the account again.', $e->getMessage());
        }
        self::assertSame([], $t->requests, 'bez tokenu sa na Google nič neposiela');
    }

    public function testAuthUrlBuildsGoogleConsentUrl(): void
    {
        if (!class_exists(Manager::class)) {
            self::markTestIncomplete('Potrebuje Prenota\\Core\\Calendar\\Sync\\Manager (iný agent).');
        }
        $t    = new TestKernel(['google_client_id' => 'cid-123']);
        $prov = $this->provider($t, []);
        // Manager::options() číta z nastavení sync (voľba rzv_sync), nie z config() – test tu len
        // overí, že sa adresa poskladá správne, keď Manager existuje.
        $url = $prov->authUrl('state-1', 'https://site.example/admin-post.php?action=rezervacie_google_oauth');
        self::assertStringStartsWith('https://accounts.google.com/o/oauth2/v2/auth?', $url);
        self::assertStringContainsString('state=state-1', $url);
        self::assertStringContainsString(
            'redirect_uri=' . rawurlencode('https://site.example/admin-post.php?action=rezervacie_google_oauth'),
            $url
        );
    }

    public function testExchangeStoresEncryptedTokens(): void
    {
        if (!class_exists(Manager::class)) {
            self::markTestIncomplete('Potrebuje Prenota\\Core\\Calendar\\Sync\\Manager (iný agent).');
        }
        $t    = new TestKernel();
        $prov = $this->provider($t, []);
        $t->responses[] = new HttpResponse(200, json_encode([
            'access_token' => 'tok', 'refresh_token' => 'ref', 'expires_in' => 3600,
        ]) ?: '');

        $config = $prov->exchange('code-1', 'https://site.example/admin-post.php?action=rezervacie_google_oauth');
        self::assertSame('primary', $config['calendar_id']);
        self::assertSame('tok', $t->kernel->secrets()->decrypt($config['access_token']));
        self::assertSame('ref', $t->kernel->secrets()->decrypt($config['refresh_token']));
    }

    public function testExchangeThrowsWithoutRefreshToken(): void
    {
        if (!class_exists(Manager::class)) {
            self::markTestIncomplete('Potrebuje Prenota\\Core\\Calendar\\Sync\\Manager (iný agent).');
        }
        $t    = new TestKernel();
        $prov = $this->provider($t, []);
        $t->responses[] = new HttpResponse(200, json_encode(['access_token' => 'tok', 'expires_in' => 3600]) ?: '');
        try {
            $prov->exchange('code-1', 'https://site.example/callback');
            self::fail('Expected RuntimeException.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('did not return a refresh token', $e->getMessage());
        }
    }
}
