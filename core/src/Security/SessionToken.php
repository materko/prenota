<?php

/**
 * - Token relácie proti CSRF pre administráciu nad REST bez WordPressu (Grav, app), obdoba nonce wp_rest.
 * - Token je HMAC kľúča aplikácie z ID relácie a mena účtu, preto platí len pre jednu reláciu jedného účtu.
 * - Vrstva token vloží do stránky administrácie a formulára; skripty ho posielajú v hlavičke X-WP-Nonce.
 * - Token sa berie z hlavičky X-WP-Nonce alebo z parametra _wpnonce, rovnako ako vo WordPresse.
 * - state() vráti stav tokenu pre Api\Dispatcher: platný, chýbajúci alebo neplatný.
 */

declare(strict_types=1);

namespace Prenota\Core\Security;

use Prenota\Core\Api\Dispatcher;
use Prenota\Core\Kernel;

final class SessionToken
{
    private const LENGTH = 32;

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Token pre reláciu a účet; bez relácie alebo účtu prázdny reťazec.
     */
    public function create(string $session, string $account): string
    {
        if ('' === $session || '' === $account) {
            return '';
        }
        return substr($this->k->secrets()->hmac('rzv_rest|' . $session . '|' . $account), 0, self::LENGTH);
    }

    /**
     * Či token patrí relácii a účtu.
     */
    public function verify(string $token, string $session, string $account): bool
    {
        $expected = $this->create($session, $account);
        return '' !== $expected && '' !== $token && hash_equals($expected, $token);
    }

    /**
     * Stav tokenu požiadavky pre Dispatcher::dispatch(): TOKEN_VALID, TOKEN_MISSING alebo TOKEN_INVALID.
     */
    public function state(string $token, string $session, string $account): string
    {
        if ('' === $token) {
            return Dispatcher::TOKEN_MISSING;
        }
        return $this->verify($token, $session, $account) ? Dispatcher::TOKEN_VALID : Dispatcher::TOKEN_INVALID;
    }

    /**
     * Poslaný token: hlavička X-WP-Nonce (meno bez ohľadu na veľkosť písmen), inak parameter _wpnonce.
     *
     * @param array<string,string> $headers Hlavičky požiadavky.
     * @param array<string,mixed>  $query   Parametre adresy.
     * @param array<string,mixed>  $post    Parametre formulára.
     */
    public static function sent(array $headers, array $query, array $post): string
    {
        foreach ($headers as $name => $value) {
            if ('x-wp-nonce' === strtolower(str_replace('_', '-', (string) $name)) && '' !== $value) {
                return $value;
            }
        }
        $param = $query['_wpnonce'] ?? $post['_wpnonce'] ?? '';
        return is_string($param) ? $param : '';
    }
}
