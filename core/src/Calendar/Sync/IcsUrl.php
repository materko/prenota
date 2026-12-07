<?php

/**
 * - Odber cudzieho kalendára cez adresu .ics (Outlook, Apple, Google a iné) – len čítanie.
 * - Poskytovateľ, ktorý z verejnej alebo tajnej adresy .ics načíta obsadené časy.
 */

declare(strict_types=1);

namespace Prenota\Core\Calendar\Sync;

use Prenota\Core\Calendar\Ical;

use function Prenota\Core\__;

final class IcsUrl extends Provider
{
    /**
     * Odber sa dá len čítať.
     */
    public function canPush(): bool
    {
        return false;
    }

    /**
     * Stiahne súbor .ics a vráti výskyty udalostí v okne.
     *
     * @return array<int,array<string,mixed>> Udalosti v jednotnom tvare.
     * @throws \RuntimeException Pri chybe komunikácie alebo ak odpoveď nie je kalendár.
     */
    public function listEvents(int $from, int $to): array
    {
        $url = preg_replace('#^webcal://#i', 'https://', (string) ($this->config['url'] ?? ''));
        if (!$url) {
            throw new \RuntimeException(__('The subscription feed address is missing.', 'rezervacie'));
        }
        $res = $this->request('GET', $url, ['headers' => ['Accept' => 'text/calendar']]);
        if (200 !== $res['code']) {
            $this->fail(__('Reading the subscription feed', 'rezervacie'), $res);
        }
        if (false === stripos($res['body'], 'BEGIN:VCALENDAR')) {
            throw new \RuntimeException(
                __('The address does not return a calendar in iCalendar format.', 'rezervacie')
            );
        }
        $out = [];
        foreach (Ical::parse($res['body'], $from, $to, $this->k->clock()->timezone()) as $e) {
            $e['id'] = $e['uid'];
            $out[]   = $e;
        }
        return $out;
    }

    /**
     * Zápis nie je podporovaný.
     *
     * @return string Vždy prázdny reťazec (volanie sa ignoruje, canPush() vracia false).
     */
    public function upsert(array $event, string $remoteId): string
    {
        return '';
    }

    /**
     * Mazanie nie je podporované a nič nerobí.
     */
    public function delete(string $remoteId): void
    {
    }

    /**
     * Odber neobsahuje udalosti rezervácií, preto sa existencia nezisťuje.
     *
     * @return bool Vždy true.
     */
    public function exists(string $remoteId): bool
    {
        return true;
    }
}
