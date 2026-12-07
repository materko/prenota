<?php

/**
 * - Spoločný základ pripojení na externé kalendáre.
 * - Poskytovateľ kalendára číta udalosti a, ak to vie, zapisuje udalosti rezervácií.
 * - Prázdny zoznam udalostí smie znamenať len naozaj prázdny kalendár, inak by synchronizácia mylne rušila rezervácie.
 * - Každá chyba komunikácie sa hlási výnimkou.
 */

declare(strict_types=1);

namespace Prenota\Core\Calendar\Sync;

use Prenota\Core\Core;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Kernel;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

abstract class Provider
{
    /**
     * Nastavenia pripojenia (dekódovaný stĺpec config).
     *
     * @var array<string,mixed>
     */
    protected array $config;

    /**
     * Vytvorí poskytovateľa pre pripojenie.
     *
     * @param array<string,mixed> $calendar Riadok pripojenia vrátane kľúča config (pole).
     */
    public function __construct(protected Kernel $k, protected array $calendar)
    {
        $this->config = (array) ($calendar['config'] ?? []);
    }

    /**
     * Či poskytovateľ vie zapisovať udalosti.
     */
    public function canPush(): bool
    {
        return true;
    }

    /**
     * Udalosti kalendára v okne, opakované udalosti rozvinuté na výskyty.
     *
     * @return array<int,array<string,mixed>> Udalosti: id, occ, start, end, all_day, summary, busy, cancelled,
     *                                         booking_id.
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    abstract public function listEvents(int $from, int $to): array;

    /**
     * Vytvorí alebo prepíše udalosť rezervácie.
     *
     * @param array<string,mixed> $event    Udalosť: uid, start, end, summary, description, location, tentative,
     *                                       booking_id.
     * @param string              $remoteId Identifikátor existujúcej udalosti alebo prázdny reťazec.
     * @return string Identifikátor udalosti v kalendári.
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    abstract public function upsert(array $event, string $remoteId): string;

    /**
     * Zmaže udalosť; chýbajúca udalosť nie je chyba.
     *
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    abstract public function delete(string $remoteId): void;

    /**
     * Overí, či udalosť v kalendári stále existuje.
     *
     * @return bool False len vtedy, keď kalendár výslovne potvrdí, že udalosť nie je.
     * @throws \RuntimeException Pri chybe komunikácie.
     */
    abstract public function exists(string $remoteId): bool;

    /**
     * HTTP požiadavka s jednotným spracovaním chýb spojenia.
     *
     * @param array<string,mixed> $args Argumenty pre http()->request (headers, body).
     * @return array{code:int,body:string,headers:array<string,string>} Odpoveď.
     * @throws \RuntimeException Ak sa spojenie nepodarí.
     */
    protected function request(string $method, string $url, array $args = []): array
    {
        try {
            $res = $this->k->http()->request(
                $method,
                $url,
                $args + [
                    'timeout'     => 20,
                    'redirection' => 3,
                    'user-agent'  => 'Rezervacie/' . Core::VERSION . '; ' . $this->k->urls()->home(''),
                ]
            );
        } catch (HttpError $e) {
            throw new \RuntimeException(
                Html::esc(
                    sprintf(
                        /* translators: %s: connection error message. */
                        __('Connection failed: %s', 'rezervacie'),
                        $e->getMessage()
                    )
                )
            );
        }
        return [
            'code'    => $res->status,
            'body'    => $res->body,
            'headers' => $res->headers,
        ];
    }

    /**
     * Vyhodí výnimku s čitateľným popisom neúspešnej odpovede.
     *
     * @param array{code:int,body:string,headers:array<string,string>} $res Odpoveď.
     * @return never
     * @throws \RuntimeException Vždy.
     */
    protected function fail(string $what, array $res)
    {
        $detail = trim(Sanitize::stripTags(substr($res['body'], 0, 300)));
        throw new \RuntimeException(
            Html::esc(
                sprintf(
                    /* translators: %1$s: action, %2$d: HTTP status code, %3$s: response detail from the server. */
                    __('%1$s: HTTP %2$d %3$s', 'rezervacie'),
                    $what,
                    $res['code'],
                    $detail
                )
            )
        );
    }
}
