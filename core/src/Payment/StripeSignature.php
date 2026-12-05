<?php

/**
 * - Overenie podpisu webhooku Stripe (hlavička Stripe-Signature).
 * - Podpis je HMAC SHA-256 z „čas.telo“ s tajomstvom webhooku.
 * - Starý časový údaj sa odmietne, aby sa webhook nedal zopakovať.
 */

declare(strict_types=1);

namespace Prenota\Core\Payment;

final class StripeSignature
{
    /**
     * Overí podpis webhooku.
     *
     * @param string   $payload   Surové telo požiadavky.
     * @param string   $header    Hlavička Stripe-Signature.
     * @param string   $secret    Tajomstvo webhooku.
     * @param int      $tolerance Povolená odchýlka času v sekundách.
     * @param int|null $now       Aktuálny čas (pre testy), inak time().
     */
    public static function verify(
        string $payload,
        string $header,
        string $secret,
        int $tolerance = 300,
        ?int $now = null
    ): bool {
        if ('' === $secret || '' === $header) {
            return false;
        }
        $t    = null;
        $sigs = [];
        foreach (explode(',', $header) as $part) {
            [$k, $v] = array_pad(explode('=', trim($part), 2), 2, '');
            if ('t' === $k) {
                $t = (int) $v;
            } elseif ('v1' === $k) {
                $sigs[] = $v;
            }
        }
        if (!$t || !$sigs || abs(($now ?? time()) - $t) > $tolerance) {
            return false;
        }
        $expected = hash_hmac('sha256', $t . '.' . $payload, $secret);
        foreach ($sigs as $s) {
            if (hash_equals($expected, $s)) {
                return true;
            }
        }
        return false;
    }
}
