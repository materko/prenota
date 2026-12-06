<?php

/**
 * - Náhodný token z písmen a číslic (ako wp_generate_password bez špeciálnych znakov).
 */

declare(strict_types=1);

namespace Prenota\Core\Security;

final class Token
{
    private const CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    /**
     * Token dĺžky $length.
     */
    public static function random(int $length = 32): string
    {
        $max = strlen(self::CHARS) - 1;
        $out = '';
        for ($i = 0; $i < $length; $i++) {
            $out .= self::CHARS[random_int(0, $max)];
        }
        return $out;
    }
}
