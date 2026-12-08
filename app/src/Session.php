<?php

/**
 * - Relácia prihlásenia v app: relácia PHP v súboroch data/sessions s cookie prenota_sid.
 * - Cookie platí len pre subdoménu firmy (bez atribútu Domain), má HttpOnly, SameSite=Lax a Secure pri https.
 * - Prísny režim (use_strict_mode) neprijme ID relácie, ktoré server nevytvoril.
 * - Po prihlásení dostane relácia nové ID (session_regenerate_id), staré ID prestane platiť.
 * - Relácia patrí jednej firme; relácia inej firmy alebo po 12 hodinách nečinnosti je neprihlásená.
 * - Bez cookie sa relácia nezačne, kým ju stránka nepotrebuje (prihlásenie, token formulára).
 * - Stránky platformy (registrácia, správa platformy) majú náhodný token formulárov v relácii (csrf).
 * - Relácia správcu platformy má kľúč platform a nikdy nie je reláciou firmy.
 */

declare(strict_types=1);

namespace Prenota\App;

final class Session
{
    public const NAME = 'prenota_sid';

    /**
     * Najdlhšia nečinnosť prihlásenej relácie v sekundách.
     */
    public const IDLE = 43200;

    /**
     * Začne reláciu, ak prišla cookie alebo je $create.
     *
     * @param array<string,mixed> $cookies Cookies požiadavky.
     * @return bool Či relácia beží.
     */
    public static function start(Config $cfg, string $dir, array $cookies, bool $create): bool
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            return true;
        }
        $sent = $cookies[self::NAME] ?? '';
        if (!$create && (!is_string($sent) || '' === $sent)) {
            return false;
        }
        ini_set('session.use_strict_mode', '1');
        ini_set('session.use_only_cookies', '1');
        ini_set('session.use_trans_sid', '0');
        ini_set('session.cookie_httponly', '1');
        ini_set('session.gc_maxlifetime', (string) self::IDLE);
        session_save_path($dir);
        session_name(self::NAME);
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'secure'   => $cfg->secureCookies(),
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_cache_limiter('');
        return session_start();
    }

    /**
     * ID relácie, alebo prázdny reťazec bez relácie.
     */
    public static function id(): string
    {
        return PHP_SESSION_ACTIVE === session_status() ? (string) session_id() : '';
    }

    /**
     * ID prihláseného účtu pre firmu, alebo 0.
     */
    public static function userId(string $tenant, int $now): int
    {
        if (PHP_SESSION_ACTIVE !== session_status()) {
            return 0;
        }
        $uid  = (int) ($_SESSION['uid'] ?? 0);
        $last = (int) ($_SESSION['last'] ?? 0);
        if ($uid <= 0 || ($_SESSION['tenant'] ?? '') !== $tenant) {
            return 0;
        }
        if ($now - $last > self::IDLE) {
            self::logout();
            return 0;
        }
        $_SESSION['last'] = $now;
        return $uid;
    }

    /**
     * Prihlási účet: nové ID relácie a väzba na firmu.
     */
    public static function login(string $tenant, int $userId, int $now): void
    {
        session_regenerate_id(true);
        $_SESSION = ['tenant' => $tenant, 'uid' => $userId, 'last' => $now];
    }

    /**
     * Prihlási správcu platformy (relácia hostiteľa admin.<base_domain>, bez väzby na firmu).
     */
    public static function loginPlatform(int $userId, int $now): void
    {
        session_regenerate_id(true);
        $_SESSION = ['platform' => $userId, 'last' => $now, 'csrf' => bin2hex(random_bytes(32))];
    }

    /**
     * ID prihláseného správcu platformy, alebo 0 (aj po 12 hodinách nečinnosti).
     */
    public static function platformUserId(int $now): int
    {
        if (PHP_SESSION_ACTIVE !== session_status()) {
            return 0;
        }
        $uid  = (int) ($_SESSION['platform'] ?? 0);
        $last = (int) ($_SESSION['last'] ?? 0);
        if ($uid <= 0 || isset($_SESSION['tenant'])) {
            return 0;
        }
        if ($now - $last > self::IDLE) {
            self::logout();
            return 0;
        }
        $_SESSION['last'] = $now;
        return $uid;
    }

    /**
     * Token formulárov stránok platformy (náhodný, uložený v relácii); bez relácie prázdny reťazec.
     */
    public static function csrf(): string
    {
        if (PHP_SESSION_ACTIVE !== session_status()) {
            return '';
        }
        $token = $_SESSION['csrf'] ?? '';
        if (!is_string($token) || 64 !== strlen($token)) {
            $token            = bin2hex(random_bytes(32));
            $_SESSION['csrf'] = $token;
        }
        return $token;
    }

    /**
     * Či poslaný token formulára platformy patrí relácii (porovnanie v konštantnom čase).
     */
    public static function checkCsrf(string $sent): bool
    {
        $token = PHP_SESSION_ACTIVE === session_status() ? ($_SESSION['csrf'] ?? '') : '';
        return is_string($token) && 64 === strlen($token) && '' !== $sent && hash_equals($token, $sent);
    }

    /**
     * Odhlási: zmaže údaje relácie a cookie.
     */
    public static function logout(): void
    {
        if (PHP_SESSION_ACTIVE !== session_status()) {
            return;
        }
        $_SESSION = [];
        $p        = session_get_cookie_params();
        setcookie(self::NAME, '', [
            'expires'  => 1,
            'path'     => $p['path'],
            'secure'   => $p['secure'],
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_destroy();
    }

    /**
     * Uloží reláciu pred odoslaním odpovede.
     */
    public static function close(): void
    {
        if (PHP_SESSION_ACTIVE === session_status()) {
            session_write_close();
        }
    }
}
