<?php

/**
 * - Symetrické šifrovanie hesiel a tokenov (libsodium secretbox).
 * - Kľúč sa odvodí z tajnej hodnoty aplikácie, ktorú dodá vrstva (vo WordPresse soľ auth).
 * - Záloha databázy bez tejto hodnoty neobsahuje čitateľné heslá ani tokeny.
 * - hmac() podpíše údaje tajnou hodnotou (vo WordPresse rovnaký podpis ako so soľou auth).
 */

declare(strict_types=1);

namespace Prenota\Core\Security;

final class Secrets
{
    public const PREFIX = 'v1:';

    private string $key;

    private string $secret;

    /**
     * @param string $secret Tajná hodnota aplikácie (nie prázdna).
     */
    public function __construct(string $secret)
    {
        if ('' === $secret) {
            throw new \InvalidArgumentException('Secrets: missing application secret.');
        }
        $this->key    = hash('sha256', 'rezervacie-sync|' . $secret, true);
        $this->secret = $secret;
    }

    /**
     * Podpis HMAC-SHA256 (hex) tajnou hodnotou aplikácie.
     */
    public function hmac(string $data): string
    {
        return hash_hmac('sha256', $data, $this->secret);
    }

    /**
     * Zašifruje hodnotu. Prázdny vstup vráti prázdny reťazec.
     */
    public function encrypt(string $plain): string
    {
        if ('' === $plain) {
            return '';
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    /**
     * Dešifruje hodnotu. Pri chybe (iný kľúč, poškodený text) vráti prázdny reťazec.
     */
    public function decrypt(string $stored): string
    {
        if (0 !== strpos($stored, self::PREFIX)) {
            return '';
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if (false === $raw || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return '';
        }
        $plain = sodium_crypto_secretbox_open(
            substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key
        );
        return false === $plain ? '' : $plain;
    }
}
