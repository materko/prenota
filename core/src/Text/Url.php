<?php

/**
 * - Pridanie parametrov k adrese (ako add_query_arg vo WordPresse).
 * - Hodnota null parameter odstráni. Hodnoty sa kódujú (rawurlencode).
 * - Kotva (#…) ostáva na konci.
 */

declare(strict_types=1);

namespace Prenota\Core\Text;

final class Url
{
    /**
     * @param array<string,scalar|null> $args Parametre.
     */
    public static function withQuery(string $url, array $args): string
    {
        $fragment = '';
        $hash     = strpos($url, '#');
        if (false !== $hash) {
            $fragment = substr($url, $hash);
            $url      = substr($url, 0, $hash);
        }
        $query = [];
        $q     = strpos($url, '?');
        if (false !== $q) {
            parse_str(substr($url, $q + 1), $query);
            $url = substr($url, 0, $q);
        }
        foreach ($args as $k => $v) {
            if (null === $v) {
                unset($query[$k]);
            } else {
                $query[$k] = is_bool($v) ? (int) $v : $v;
            }
        }
        $built = http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        return $url . ('' !== $built ? '?' . $built : '') . $fragment;
    }
}
