<?php

/**
 * - Jadro so všetkými portmi. Vrstva (WordPress, Grav, app) ho zostaví pri štarte.
 * - boot() uloží jadro pre funkcie prekladu v functions.php a pre staré fasády pluginu.
 * - Kľúč aplikácie je reťazec. Z neho jadro odvodí šifrovanie (Secrets).
 */

declare(strict_types=1);

namespace Prenota\Core;

use Prenota\Core\Auth\Actor;
use Prenota\Core\Port\ActorProvider;
use Prenota\Core\Port\Cache;
use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Config;
use Prenota\Core\Port\Connection;
use Prenota\Core\Port\Events;
use Prenota\Core\Port\HttpClient;
use Prenota\Core\Port\Lock;
use Prenota\Core\Port\MailTransport;
use Prenota\Core\Port\Translator;
use Prenota\Core\Port\Urls;
use Prenota\Core\Security\Secrets;

final class Kernel
{
    private static ?Kernel $instance = null;

    private ?Secrets $secrets = null;

    public function __construct(
        private Clock $clock,
        private Config $config,
        private Translator $translator,
        private MailTransport $mail,
        private HttpClient $http,
        private Events $events,
        private Urls $urls,
        private ActorProvider $actors,
        private Cache $cache,
        private Connection $db,
        private Lock $lock,
        private string $secret
    ) {
    }

    /**
     * Uloží jadro ako aktuálne a vráti ho.
     */
    public static function boot(Kernel $kernel): Kernel
    {
        self::$instance = $kernel;
        return $kernel;
    }

    /**
     * Či vrstva už jadro zostavila.
     */
    public static function booted(): bool
    {
        return null !== self::$instance;
    }

    /**
     * Aktuálne jadro.
     *
     * @throws \LogicException Ak jadro ešte nie je zostavené.
     */
    public static function instance(): Kernel
    {
        if (null === self::$instance) {
            throw new \LogicException('Prenota core is not booted.');
        }
        return self::$instance;
    }

    /**
     * Zabudne aktuálne jadro (testy).
     */
    public static function reset(): void
    {
        self::$instance = null;
    }

    public function clock(): Clock
    {
        return $this->clock;
    }

    public function config(): Config
    {
        return $this->config;
    }

    public function translator(): Translator
    {
        return $this->translator;
    }

    public function mail(): MailTransport
    {
        return $this->mail;
    }

    public function http(): HttpClient
    {
        return $this->http;
    }

    public function events(): Events
    {
        return $this->events;
    }

    public function urls(): Urls
    {
        return $this->urls;
    }

    public function cache(): Cache
    {
        return $this->cache;
    }

    public function db(): Connection
    {
        return $this->db;
    }

    public function lock(): Lock
    {
        return $this->lock;
    }

    /**
     * Aktuálny používateľ.
     */
    public function actor(): Actor
    {
        return $this->actors->current();
    }

    /**
     * Šifrovanie hesiel a tokenov s kľúčom aplikácie.
     */
    public function secrets(): Secrets
    {
        return $this->secrets ??= new Secrets($this->secret);
    }

    /**
     * Aktuálny miestny čas webu, predvolene v tvare databázy (Y-m-d H:i:s).
     */
    public function localNow(string $format = 'Y-m-d H:i:s'): string
    {
        return $this->localTime($this->clock->now(), $format);
    }

    /**
     * Timestamp v miestnom čase webu bez prekladu mien mesiacov.
     */
    public function localTime(int $timestamp, string $format = 'Y-m-d H:i:s'): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->clock->timezone())->format($format);
    }
}
