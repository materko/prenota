<?php

/**
 * - Súbory pre prehliadač: skripty a štýly admin-ui a formulára (rezervacie/assets).
 * - Povolené sú len mená zo zoznamu a súbory admin-ui/<meno>.js alebo .css; iná cesta nič nevráti.
 * - Odpoveď smie byť v cache prehliadača hodinu (adresy majú ?ver= s časom zmeny súboru).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;

final class Assets
{
    /**
     * Súbory formulára a štýlov administrácie (cesta v adrese => cesta od koreňa repozitára).
     */
    private const FILES = [
        '/assets/widget.js'         => 'assets/widget.js',
        '/assets/widget.css'        => 'assets/widget.css',
        '/assets/page.css'          => 'assets/page.css',
        '/assets/embed.js'          => 'assets/embed.js',
        '/assets/admin.css'         => 'assets/admin.css',
        '/assets/vendor/qrcode.js'  => 'assets/vendor/qrcode.js',
    ];

    /**
     * Súbor pre cestu požiadavky, alebo null, ak cesta nie je súbor.
     */
    public static function serve(string $path): ?Reply
    {
        $rel = self::FILES[$path] ?? null;
        if (null === $rel && 1 === preg_match('#^/admin-ui/([a-z0-9-]+)\.(js|css)$#D', $path, $m)) {
            $rel = 'admin-ui/' . $m[1] . '.' . $m[2];
        }
        if (null === $rel) {
            return str_starts_with($path, '/admin-ui/') || str_starts_with($path, '/assets/')
                ? Front::text(404, 'Not Found') : null;
        }
        $file = App::file($rel);
        if (!is_file($file)) {
            return Front::text(404, 'Not Found');
        }
        $type = str_ends_with($file, '.css') ? 'text/css' : 'application/javascript';
        return new Reply(200, [
            'Content-Type'  => $type . '; charset=utf-8',
            'Cache-Control' => 'public, max-age=3600',
        ], (string) file_get_contents($file));
    }
}
