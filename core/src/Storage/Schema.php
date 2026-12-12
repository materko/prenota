<?php

/**
 * - Tabuľky Prenota v jazyku MySQL sú zdroj pre Migrator (WordPress, Grav aj app).
 * - sqlite() prevedie rovnaké tabuľky pre SQLite (Grav, app, testy jadra).
 * - app() sú tabuľky len pre samostatnú app (účty, voľby); mysql() a tables() ich neobsahujú.
 * - Migrator porovná existujúce tabuľky s týmito príkazmi a doplní rozdiely.
 * - Formát riadkov ostáva podľa dbDelta: jeden stĺpec alebo index na riadok, dve medzery za PRIMARY KEY.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Port\Connection;

final class Schema
{
    /**
     * Príkazy CREATE TABLE pre MySQL.
     *
     * @param string $p Predpona tabuliek, napr. wp_rzv_.
     * @param string $c Znaková sada a triedenie, napr. DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci.
     * @return list<string>
     */
    public static function mysql(string $p, string $c = ''): array
    {
        $sql = [];

        $sql[] = "CREATE TABLE {$p}categories (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            parent_id BIGINT UNSIGNED NULL,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            priority INT NOT NULL DEFAULT 0,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            cennik_ref VARCHAR(20) NULL,
            PRIMARY KEY  (id),
            KEY cennik_ref (cennik_ref)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}services (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            category_id BIGINT UNSIGNED NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'service',
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            duration INT NOT NULL DEFAULT 60,
            buffer_before INT NOT NULL DEFAULT 0,
            buffer_after INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            deposit DECIMAL(10,2) NOT NULL DEFAULT 0,
            capacity INT NOT NULL DEFAULT 1,
            auto_confirm TINYINT(1) NOT NULL DEFAULT 1,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            color VARCHAR(20) NULL,
            cennik_id BIGINT UNSIGNED NULL,
            price_text VARCHAR(100) NULL,
            price_from TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            KEY category_id (category_id),
            KEY cennik_id (cennik_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}workers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL,
            name VARCHAR(190) NOT NULL,
            email VARCHAR(190) NULL,
            phone VARCHAR(50) NULL,
            description TEXT NULL,
            photo VARCHAR(255) NULL,
            hours LONGTEXT NULL,
            color VARCHAR(20) NULL,
            notify TINYINT(1) NOT NULL DEFAULT 1,
            visible TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            skill_mode VARCHAR(10) NOT NULL DEFAULT 'manual',
            PRIMARY KEY  (id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}worker_rules (
            worker_id BIGINT UNSIGNED NOT NULL,
            kind VARCHAR(5) NOT NULL,
            ref_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (worker_id,kind,ref_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}tags (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(100) NOT NULL,
            color VARCHAR(20) NULL,
            note VARCHAR(255) NULL,
            alert TINYINT(1) NOT NULL DEFAULT 0,
            priority INT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}customer_tag (
            customer_id BIGINT UNSIGNED NOT NULL,
            tag_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (customer_id,tag_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}service_worker (
            service_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,worker_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}resources (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            quantity INT NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            PRIMARY KEY  (id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}service_resource (
            service_id BIGINT UNSIGNED NOT NULL,
            resource_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,resource_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}addons (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            duration INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            applies VARCHAR(10) NOT NULL DEFAULT 'selected',
            cennik_id BIGINT UNSIGNED NULL,
            price_text VARCHAR(100) NULL,
            PRIMARY KEY  (id),
            KEY cennik_id (cennik_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}service_addon (
            service_id BIGINT UNSIGNED NOT NULL,
            addon_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,addon_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}fields (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            label VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL DEFAULT 'text',
            options TEXT NULL,
            required TINYINT(1) NOT NULL DEFAULT 0,
            all_services TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            applies VARCHAR(10) NOT NULL DEFAULT 'all',
            expect VARCHAR(190) NULL,
            fail_message VARCHAR(255) NULL,
            help VARCHAR(255) NULL,
            PRIMARY KEY  (id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}service_field (
            service_id BIGINT UNSIGNED NOT NULL,
            field_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (service_id,field_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}blocked (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            worker_id BIGINT UNSIGNED NULL,
            resource_id BIGINT UNSIGNED NULL,
            start_at DATETIME NOT NULL,
            end_at DATETIME NOT NULL,
            repeat_weekly TINYINT(1) NOT NULL DEFAULT 0,
            repeat_until DATE NULL,
            buffer_before INT NULL,
            buffer_after INT NULL,
            note VARCHAR(255) NULL,
            calendar_id BIGINT UNSIGNED NULL,
            remote_id VARCHAR(64) NULL,
            PRIMARY KEY  (id),
            KEY start_at (start_at),
            KEY calendar_id (calendar_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}customers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            user_id BIGINT UNSIGNED NULL,
            first_name VARCHAR(100) NOT NULL DEFAULT '',
            last_name VARCHAR(100) NOT NULL DEFAULT '',
            email VARCHAR(190) NOT NULL DEFAULT '',
            phone VARCHAR(50) NOT NULL DEFAULT '',
            note TEXT NULL,
            tags VARCHAR(255) NULL,
            marketing TINYINT(1) NOT NULL DEFAULT 0,
            marketing_at DATETIME NULL,
            blocked TINYINT(1) NOT NULL DEFAULT 0,
            locale VARCHAR(20) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY email (email),
            KEY phone (phone)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}bookings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            token VARCHAR(64) NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NOT NULL,
            start_at DATETIME NOT NULL,
            end_at DATETIME NOT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            discount DECIMAL(10,2) NOT NULL DEFAULT 0,
            paid DECIMAL(10,2) NOT NULL DEFAULT 0,
            coupon_code VARCHAR(50) NULL,
            voucher_id BIGINT UNSIGNED NULL,
            voucher_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            pay_online DECIMAL(10,2) NOT NULL DEFAULT 0,
            expires_at DATETIME NULL,
            loyalty_level VARCHAR(30) NULL,
            addons LONGTEXT NULL,
            answers LONGTEXT NULL,
            note TEXT NULL,
            internal_note TEXT NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'web',
            reminder_sent TINYINT(1) NOT NULL DEFAULT 0,
            rating_sent TINYINT(1) NOT NULL DEFAULT 0,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            KEY worker_start (worker_id,start_at),
            KEY start_at (start_at),
            KEY customer_id (customer_id),
            KEY status (status)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}waitlist (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            customer_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NULL,
            date DATE NOT NULL,
            time_from TIME NULL,
            time_to TIME NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'waiting',
            notified_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY date (date)
        ) $c;";

        // ---- F2: zľavové kódy, poukážky, platby ----
        $sql[] = "CREATE TABLE {$p}coupons (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(50) NOT NULL,
            note VARCHAR(255) NULL,
            type VARCHAR(10) NOT NULL DEFAULT 'percent',
            value DECIMAL(10,2) NOT NULL DEFAULT 0,
            scope VARCHAR(10) NOT NULL DEFAULT 'all',
            valid_from DATE NULL,
            valid_to DATE NULL,
            max_uses INT NULL,
            uses INT NOT NULL DEFAULT 0,
            per_customer INT NULL,
            min_amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}coupon_service (
            coupon_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (coupon_id,service_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}voucher_types (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            description TEXT NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'value',
            value DECIMAL(10,2) NOT NULL DEFAULT 0,
            service_id BIGINT UNSIGNED NULL,
            entries INT NOT NULL DEFAULT 1,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            validity_days INT NOT NULL DEFAULT 365,
            image VARCHAR(255) NULL,
            color VARCHAR(20) NULL,
            sell_online TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            priority INT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}vouchers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            code VARCHAR(30) NOT NULL,
            token VARCHAR(64) NOT NULL,
            type_id BIGINT UNSIGNED NULL,
            kind VARCHAR(10) NOT NULL DEFAULT 'value',
            name VARCHAR(190) NOT NULL DEFAULT '',
            service_id BIGINT UNSIGNED NULL,
            initial_value DECIMAL(10,2) NOT NULL DEFAULT 0,
            balance DECIMAL(10,2) NOT NULL DEFAULT 0,
            entries_total INT NOT NULL DEFAULT 0,
            entries_left INT NOT NULL DEFAULT 0,
            price DECIMAL(10,2) NOT NULL DEFAULT 0,
            discount DECIMAL(10,2) NOT NULL DEFAULT 0,
            coupon_code VARCHAR(50) NULL,
            buyer_name VARCHAR(190) NULL,
            buyer_email VARCHAR(190) NULL,
            buyer_phone VARCHAR(50) NULL,
            recipient VARCHAR(190) NULL,
            message TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
            valid_to DATE NULL,
            source VARCHAR(20) NOT NULL DEFAULT 'web',
            locale VARCHAR(20) NULL,
            created_at DATETIME NOT NULL,
            activated_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY code (code),
            UNIQUE KEY token (token)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}voucher_uses (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            voucher_id BIGINT UNSIGNED NOT NULL,
            booking_id BIGINT UNSIGNED NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            entries INT NOT NULL DEFAULT 0,
            note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY voucher_id (voucher_id),
            KEY booking_id (booking_id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}payments (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NULL,
            voucher_id BIGINT UNSIGNED NULL,
            method VARCHAR(20) NOT NULL,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            reference VARCHAR(64) NULL,
            provider_ref VARCHAR(255) NULL,
            note VARCHAR(255) NULL,
            created_at DATETIME NOT NULL,
            paid_at DATETIME NULL,
            PRIMARY KEY  (id),
            KEY booking_id (booking_id),
            KEY voucher_id (voucher_id),
            KEY provider_ref (provider_ref(64))
        ) $c;";

        // ---- F3: hodnotenia ----
        $sql[] = "CREATE TABLE {$p}ratings (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            booking_id BIGINT UNSIGNED NOT NULL,
            customer_id BIGINT UNSIGNED NOT NULL,
            service_id BIGINT UNSIGNED NULL,
            worker_id BIGINT UNSIGNED NULL,
            stars TINYINT NOT NULL,
            comment TEXT NULL,
            status VARCHAR(20) NOT NULL DEFAULT 'pending',
            reply TEXT NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY booking_id (booking_id),
            KEY worker_id (worker_id),
            KEY status (status)
        ) $c;";

        // ---- F4: synchronizácia kalendárov ----
        $sql[] = "CREATE TABLE {$p}calendars (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL DEFAULT '',
            provider VARCHAR(20) NOT NULL,
            worker_id BIGINT UNSIGNED NULL,
            do_push TINYINT(1) NOT NULL DEFAULT 1,
            do_pull TINYINT(1) NOT NULL DEFAULT 1,
            pull_changes TINYINT(1) NOT NULL DEFAULT 1,
            details TINYINT(1) NOT NULL DEFAULT 1,
            active TINYINT(1) NOT NULL DEFAULT 1,
            config LONGTEXT NULL,
            last_sync DATETIME NULL,
            last_error TEXT NULL,
            PRIMARY KEY  (id)
        ) $c;";

        $sql[] = "CREATE TABLE {$p}calendar_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            calendar_id BIGINT UNSIGNED NOT NULL,
            booking_id BIGINT UNSIGNED NOT NULL,
            remote_id VARCHAR(255) NULL,
            start_at DATETIME NULL,
            end_at DATETIME NULL,
            dirty TINYINT(1) NOT NULL DEFAULT 1,
            attempts INT NOT NULL DEFAULT 0,
            PRIMARY KEY  (id),
            UNIQUE KEY calendar_booking (calendar_id,booking_id),
            KEY booking_id (booking_id),
            KEY dirty (dirty)
        ) $c;";

        return $sql;
    }

    /**
     * Tabuľky len pre samostatnú app (účty a voľby firmy). WordPress ani Grav ich nevytvoria.
     *
     * @param string $p Predpona tabuliek firmy, napr. rzv_ alebo t_salon_rzv_.
     * @param string $c Znaková sada a triedenie MySQL.
     * @return list<string>
     */
    public static function app(string $p, string $c = ''): array
    {
        return [
            "CREATE TABLE {$p}app_users (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            email VARCHAR(190) NOT NULL,
            name VARCHAR(190) NOT NULL DEFAULT '',
            role VARCHAR(20) NOT NULL DEFAULT 'manager',
            password_hash VARCHAR(255) NOT NULL DEFAULT '',
            active TINYINT(1) NOT NULL DEFAULT 1,
            reset_hash VARCHAR(64) NULL,
            reset_expires DATETIME NULL,
            last_login_at DATETIME NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY email (email)
        ) $c;",
            "CREATE TABLE {$p}app_options (
            name VARCHAR(191) NOT NULL,
            value LONGTEXT NULL,
            PRIMARY KEY  (name)
        ) $c;",
        ];
    }

    /**
     * Príkazy CREATE TABLE a CREATE INDEX pre SQLite.
     *
     * @param string $p Predpona tabuliek.
     * @return list<string>
     */
    public static function sqlite(string $p): array
    {
        $out = [];
        foreach (self::mysql($p) as $ddl) {
            foreach (self::toSqlite($ddl) as $stmt) {
                $out[] = $stmt;
            }
        }
        return $out;
    }

    /**
     * Vytvorí všetky tabuľky v prázdnej databáze (testy, nová inštancia app).
     */
    public static function create(Connection $db, string $prefix, string $charset = ''): void
    {
        $sqlite = 'sqlite' === $db->dialect()->name();
        foreach ($sqlite ? self::sqlite($prefix) : self::mysql($prefix, $charset) as $stmt) {
            $db->execute($stmt);
        }
    }

    /**
     * Mená tabuliek bez predpony.
     *
     * @return list<string>
     */
    public static function tables(): array
    {
        $names = [];
        foreach (self::mysql('') as $ddl) {
            if (preg_match('/CREATE TABLE (\w+)/', $ddl, $m)) {
                $names[] = $m[1];
            }
        }
        return $names;
    }

    /**
     * Rozloží jeden CREATE TABLE na meno tabuľky, stĺpce a indexy (rovnako ako dbDelta).
     *
     * @return array{table:string,columns:array<string,string>,indexes:list<array{line:string,sig:string}>}
     */
    public static function parse(string $ddl): array
    {
        if (!preg_match('/CREATE TABLE (\w+) \((.*)\)[^)]*$/s', $ddl, $m)) {
            throw new \LogicException('Unknown DDL: ' . substr($ddl, 0, 60));
        }
        $columns = [];
        $indexes = [];
        foreach (preg_split('/,\s*\n/', trim($m[2])) ?: [] as $line) {
            $line = trim($line, " \t\n\r\0\x0B,");
            if (preg_match('/^(PRIMARY KEY|UNIQUE KEY|KEY)\s+(\w+)?\s*\((.+)\)$/', $line, $k)) {
                $name      = 'PRIMARY KEY' === $k[1] ? '' : strtolower($k[2]);
                $cols      = (string) preg_replace('/\(\d+\)/', '', str_replace(' ', '', $k[3]));
                $indexes[] = ['line' => $line, 'sig' => self::indexSig($k[1], $name, $cols)];
                continue;
            }
            $columns[strtolower((string) strtok($line, ' '))] = $line;
        }
        return ['table' => $m[1], 'columns' => $columns, 'indexes' => $indexes];
    }

    /**
     * Porovnávací tvar indexu: typ, meno a stĺpce bez dĺžky kľúča.
     */
    public static function indexSig(string $type, string $name, string $columns): string
    {
        return $type . ' ' . $name . ' (' . $columns . ')';
    }

    /**
     * Prevedie jeden CREATE TABLE z MySQL do SQLite (tabuľka a jej indexy).
     *
     * @return list<string>
     */
    public static function toSqlite(string $ddl): array
    {
        if (!preg_match('/CREATE TABLE (\w+) \((.*)\)[^)]*$/s', $ddl, $m)) {
            throw new \LogicException('Unknown DDL: ' . substr($ddl, 0, 60));
        }
        $table   = $m[1];
        $columns = [];
        $indexes = [];
        $autoId  = false;
        foreach (preg_split('/,\s*\n/', trim($m[2])) ?: [] as $line) {
            $line = trim($line);
            if (preg_match('/^(UNIQUE )?KEY (\w+) \((.+)\)$/', $line, $k)) {
                $cols      = preg_replace('/\(\d+\)/', '', $k[3]);
                $indexes[] = 'CREATE ' . $k[1] . 'INDEX ' . $table . '_' . $k[2] . ' ON ' . $table . ' (' . $cols . ')';
                continue;
            }
            if (preg_match('/^PRIMARY KEY\s+\((.+)\)$/', $line, $k)) {
                if (!$autoId) {
                    $columns[] = 'PRIMARY KEY (' . $k[1] . ')';
                }
                continue;
            }
            if (preg_match('/^(\w+) BIGINT UNSIGNED NOT NULL AUTO_INCREMENT$/', $line, $k)) {
                $columns[] = $k[1] . ' INTEGER PRIMARY KEY AUTOINCREMENT';
                $autoId    = true;
                continue;
            }
            $columns[] = $line;
        }
        return array_merge(['CREATE TABLE ' . $table . " (\n    " . implode(",\n    ", $columns) . "\n)"], $indexes);
    }
}
