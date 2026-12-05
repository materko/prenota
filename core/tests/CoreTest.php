<?php

/**
 * - Test základných údajov jadra.
 * - Kontroluje aj to, že zdrojové súbory jadra nevolajú WordPress.
 */

declare(strict_types=1);

namespace Prenota\Core\Tests;

use PHPUnit\Framework\TestCase;
use Prenota\Core\Core;

final class CoreTest extends TestCase
{
    public function testVersionMatchesPlugin(): void
    {
        $plugin = (string) file_get_contents(dirname(__DIR__, 2) . '/rezervacie/rezervacie.php');
        $define = "define( 'REZERVACIE_VERSION', '" . Core::VERSION . "' );";
        self::assertStringContainsString($define, $plugin);
    }

    public function testSupportedPhp(): void
    {
        self::assertTrue(Core::supported('8.0.0'));
        self::assertTrue(Core::supported('8.5.1'));
        self::assertFalse(Core::supported('7.4.33'));
    }

    /**
     * Jadro nesmie volať funkcie ani triedy WordPressu.
     */
    public function testNoWordPressCalls(): void
    {
        $calls   = [
            '\$wpdb', 'WP_Error', 'wp_[a-z_]+\(', 'get_option\(', 'update_option\(', 'add_action\(', 'add_filter\(',
            'do_action\(', 'apply_filters\(', 'esc_html\(', 'esc_attr\(', 'sanitize_[a-z_]+\(', 'current_user_can\(',
        ];
        $pattern = '/(?<![A-Za-z0-9_>:])(?:' . implode('|', $calls) . ')/';
        $dir     = new \RecursiveDirectoryIterator(dirname(__DIR__) . '/src', \FilesystemIterator::SKIP_DOTS);
        $files   = new \RecursiveIteratorIterator($dir);
        $found   = [];
        foreach ($files as $file) {
            if ('php' !== $file->getExtension()) {
                continue;
            }
            foreach (file($file->getPathname()) ?: [] as $n => $line) {
                if (preg_match($pattern, $line)) {
                    $found[] = $file->getFilename() . ':' . ($n + 1) . ' ' . trim($line);
                }
            }
        }
        self::assertSame([], $found);
    }
}
