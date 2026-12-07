<?php

/**
 * - Zostaví jadro pre testy s implementáciami v pamäti.
 * - Odoslané e-maily a požiadavky HTTP si testy prečítajú z verejných polí.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests;

use Prenota\Core\Auth\Actor;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Http\HttpResponse;
use Prenota\Core\Kernel;
use Prenota\Core\Port\Connection;
use Prenota\Core\Port\HttpClient;
use Prenota\Core\Port\MailTransport;
use Prenota\Core\Port\Translator;
use Prenota\Core\Storage\FileLock;
use Prenota\Core\Storage\PdoConnection;
use Prenota\Core\Support\ArrayCache;
use Prenota\Core\Support\ArrayOptions;
use Prenota\Core\Support\ListScheduler;
use Prenota\Core\Support\PlainFormatter;
use Prenota\Core\Support\ArrayConfig;
use Prenota\Core\Support\FixedClock;
use Prenota\Core\Support\ListenerEvents;
use Prenota\Core\Support\NullTranslator;
use Prenota\Core\Support\StaticActor;
use Prenota\Core\Support\StaticUrls;

final class TestKernel implements MailTransport, HttpClient
{
    /**
     * @var list<array<string,mixed>>
     */
    public array $mails = [];

    /**
     * @var list<array{0:string,1:string,2:array<string,mixed>}>
     */
    public array $requests = [];

    /**
     * @var list<HttpResponse|HttpError>
     */
    public array $responses = [];

    public FixedClock $clock;
    public StaticActor $actor;
    public ListScheduler $scheduler;
    public Kernel $kernel;

    /**
     * @param array<string,mixed> $config Nastavenia.
     * @param Connection|null      $db     Databáza (predvolene prázdna SQLite v pamäti).
     */
    public function __construct(array $config = [], ?Translator $translator = null, ?Connection $db = null)
    {
        $this->clock     = FixedClock::at('2027-03-10 14:00:00', 'Europe/Bratislava');
        $this->actor     = new StaticActor(Actor::guest());
        $this->scheduler = new ListScheduler();
        $this->kernel    = new Kernel(
            $this->clock,
            new ArrayConfig($config),
            $translator ?? new NullTranslator(),
            $this,
            $this,
            new ListenerEvents(),
            new StaticUrls('https://firma.example'),
            $this->actor,
            new ArrayCache($this->clock),
            $db ?? PdoConnection::sqlite(':memory:'),
            new FileLock(sys_get_temp_dir()),
            new PlainFormatter($this->clock),
            new ArrayOptions(),
            $this->scheduler,
            'test-secret'
        );
    }

    public function send(
        string|array $to,
        string $subject,
        string $body,
        array $headers = [],
        array $attachments = []
    ): bool {
        $this->mails[] = compact('to', 'subject', 'body', 'headers', 'attachments');
        return true;
    }

    public function request(string $method, string $url, array $options = []): HttpResponse
    {
        $this->requests[] = [$method, $url, $options];
        $next = array_shift($this->responses) ?? new HttpResponse(200, '');
        if ($next instanceof HttpError) {
            throw $next;
        }
        return $next;
    }
}
