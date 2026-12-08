<?php

/**
 * - Migrator zosúladí tabuľky v MySQL aj SQLite so Schema a spustí dátové migrácie.
 * - Pre MySQL robí to isté ako dbDelta vo WordPresse.
 * - dbDelta vytvorí tabuľku, pridá stĺpec a index, zmení typ a predvolenú hodnotu.
 * - Pre SQLite pridá chýbajúcu tabuľku, stĺpec a index; typ stĺpca SQLite nemení.
 * - Stĺpec ani index nikdy nezmaže.
 * - Chyba jedného príkazu nezastaví ostatné; zoznam chýb vráti errors().
 * - Tabuľky samostatnej app (Schema::app) založí len app(); schema() a run() ich nepoznajú.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Domain\Tags;
use Prenota\Core\Kernel;
use Prenota\Core\Port\Connection;

use function Prenota\Core\__;

final class Migrator
{
    /** Verzia databázy, ktorú opisuje Schema. */
    public const VERSION = 7;

    /** Meno nastavenia s uloženou verziou databázy. */
    public const OPTION = 'rzv_db_version';

    /** Verzia tabuliek samostatnej app (Schema::app). */
    public const APP_VERSION = 1;

    /** Meno voľby s verziou tabuliek app. */
    public const APP_OPTION = 'prenota_app_db_version';

    private const TEXT = ['tinytext', 'text', 'mediumtext', 'longtext'];
    private const BLOB = ['tinyblob', 'blob', 'mediumblob', 'longblob'];
    private const INTS = ['tinyint', 'smallint', 'mediumint', 'int', 'integer', 'bigint'];

    /** @var list<string> */
    private array $errors = [];

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Nová inštalácia alebo aktualizácia pre Grav a app: schéma, dátové kroky a uloženie verzie.
     *
     * @param string $charset Znaková sada a triedenie MySQL.
     * @return bool true, ak migrácia bežala.
     */
    public function run(string $charset = ''): bool
    {
        $from = (int) $this->k->options()->get(self::OPTION, 0);
        if ($from >= self::VERSION) {
            return false;
        }
        $this->schema($charset);
        if ($from < 5) {
            $this->migrateV5();
        }
        $this->k->options()->set(self::OPTION, self::VERSION);
        return true;
    }

    /**
     * Zosúladí všetky tabuľky so Schema.
     *
     * @param string $charset Znaková sada a triedenie MySQL (pre nové tabuľky).
     * @return list<string> Vykonané príkazy.
     */
    public function schema(string $charset = ''): array
    {
        return $this->apply(Schema::mysql($this->k->db()->table(''), $charset));
    }

    /**
     * Tabuľky samostatnej app (Schema::app) a uloženie ich verzie vo voľbe APP_OPTION.
     * WordPress a Grav túto metódu nevolajú, preto tabuľky app u nich nevzniknú.
     *
     * @param string $charset Znaková sada a triedenie MySQL.
     * @return bool true, ak migrácia bežala.
     */
    public function app(string $charset = ''): bool
    {
        $this->apply(Schema::app($this->k->db()->table(''), $charset));
        if ($this->errors) {
            return false;
        }
        if ((int) $this->k->options()->get(self::APP_OPTION, 0) < self::APP_VERSION) {
            $this->k->options()->set(self::APP_OPTION, self::APP_VERSION);
        }
        return true;
    }

    /**
     * Zosúladí tabuľky z príkazov CREATE TABLE pre MySQL (Schema::mysql alebo Schema::app).
     *
     * @param list<string> $tables Príkazy CREATE TABLE.
     * @return list<string> Vykonané príkazy.
     */
    public function apply(array $tables): array
    {
        $this->errors = [];
        $db           = $this->k->db();
        $sqlite       = 'sqlite' === $db->dialect()->name();
        $done         = [];
        foreach ($tables as $ddl) {
            $plan = $sqlite ? $this->planSqlite($db, $ddl) : $this->planMysql($db, $ddl);
            foreach ($plan as $sql) {
                try {
                    $db->execute($sql);
                    $done[] = $sql;
                } catch (\RuntimeException $e) {
                    $this->errors[] = $sql . ': ' . $e->getMessage();
                }
            }
        }
        return $done;
    }

    /**
     * Chyby posledného volania schema().
     *
     * @return list<string>
     */
    public function errors(): array
    {
        return $this->errors;
    }

    /**
     * Prechod na DB v5: rozsah otázok, predvolené štítky, štítky zákazníkov z textu do tabuľky. Beží raz.
     */
    public function migrateV5(): void
    {
        $options = $this->k->options();
        if ($options->get('rzv_migrated_v5')) {
            return;
        }
        $db = $this->k->db();
        $db->execute('UPDATE ' . $db->table('fields') . " SET applies = 'selected' WHERE all_services = 0");
        if (!(int) $db->value('SELECT COUNT(*) FROM ' . $db->table('tags'))) {
            $defaults = [
                [__('VIP', 'rezervacie'), '#b8860b', 0, __('Regular or important customer.', 'rezervacie')],
                [
                    __('Forgetful', 'rezervacie'),
                    '#d9534f',
                    1,
                    __('Forgets appointments - worth a reminder call.', 'rezervacie'),
                ],
                [
                    __('Allergy', 'rezervacie'),
                    '#7b1fa2',
                    1,
                    __('Watch for allergies / contraindications - see note.', 'rezervacie'),
                ],
            ];
            foreach ($defaults as $i => $t) {
                $row = ['name' => $t[0], 'color' => $t[1], 'alert' => $t[2], 'note' => $t[3], 'priority' => 10 - $i];
                $db->insert('tags', $row);
            }
        }
        $sql  = 'SELECT id, tags FROM ' . $db->table('customers') . " WHERE tags IS NOT NULL AND tags <> ''";
        $tags = $this->k->get(Tags::class);
        foreach ($db->select($sql) as $c) {
            $names = array_values(array_filter(array_map('trim', preg_split('/[,;]+/', (string) $c['tags']) ?: [])));
            $tags->setNames((int) $c['id'], $names);
        }
        $options->set('rzv_migrated_v5', 1);
    }

    /**
     * Príkazy pre jednu tabuľku v MySQL (postup dbDelta).
     *
     * @return list<string>
     */
    private function planMysql(Connection $db, string $ddl): array
    {
        $want  = Schema::parse($ddl);
        $table = $want['table'];
        $found = 'SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?';
        if (!(int) $db->value($found, [$table])) {
            return [$ddl];
        }
        $out  = [];
        $cols = $want['columns'];
        foreach ($db->select('SHOW COLUMNS FROM `' . $table . '`') as $have) {
            $field = (string) $have['Field'];
            $key   = strtolower($field);
            if (!isset($cols[$key])) {
                continue;
            }
            $def = $cols[$key];
            if ($this->typeChanged($db, $field, $def, (string) $have['Type'])) {
                $out[] = 'ALTER TABLE ' . $table . ' CHANGE COLUMN `' . $field . '` ' . $def;
            }
            if (preg_match("| DEFAULT '(.*?)'|i", $def, $d) && $have['Default'] !== $d[1]) {
                $out[] = 'ALTER TABLE ' . $table . ' ALTER COLUMN `' . $field . "` SET DEFAULT '" . $d[1] . "'";
            }
            unset($cols[$key]);
        }
        foreach ($cols as $def) {
            $out[] = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $def;
        }
        $have = [];
        foreach ($db->select('SHOW INDEX FROM `' . $table . '`') as $ix) {
            $name                      = strtolower((string) $ix['Key_name']);
            $have[$name]['unique']     = '0' === (string) $ix['Non_unique'];
            $have[$name]['columns'][]  = (string) $ix['Column_name'];
        }
        $sigs = [];
        foreach ($have as $name => $ix) {
            $type   = 'primary' === $name ? 'PRIMARY KEY' : ($ix['unique'] ? 'UNIQUE KEY' : 'KEY');
            $sigs[] = Schema::indexSig($type, 'primary' === $name ? '' : $name, implode(',', $ix['columns']));
        }
        foreach ($want['indexes'] as $ix) {
            if (!in_array($ix['sig'], $sigs, true)) {
                $out[] = 'ALTER TABLE ' . $table . ' ADD ' . $ix['line'];
            }
        }
        return $out;
    }

    /**
     * Či sa typ stĺpca líši od schémy (pravidlá dbDelta: text a blob sa nezmenšia, šírka celého čísla v MySQL 8).
     */
    private function typeChanged(Connection $db, string $field, string $def, string $have): bool
    {
        preg_match('|`?' . preg_quote($field, '|') . '`? ([^ ]*( unsigned)?)|i', $def, $m);
        $want = strtolower($m[1] ?? '');
        if ($have === $want) {
            return false;
        }
        $haveLc = strtolower($have);
        foreach ([self::TEXT, self::BLOB] as $sizes) {
            $a = array_search($want, $sizes, true);
            $b = array_search($haveLc, $sizes, true);
            if (false !== $a && false !== $b && $a < $b) {
                return false;
            }
        }
        $strip = fn(string $t): string => (string) preg_replace('/(.+)\(\d*\)(.*)/', '$1$2', $t);
        $base  = fn(string $t): string => (string) strtok($strip($t), ' ');
        if (
            in_array($base($want), self::INTS, true) && in_array($base($haveLc), self::INTS, true)
            && $strip($want) === $strip($haveLc) && $this->mysqlDropsIntWidth($db)
        ) {
            return false;
        }
        return true;
    }

    /**
     * MySQL od 8.0.17 nezobrazuje šírku celého čísla; MariaDB ju zobrazuje.
     */
    private function mysqlDropsIntWidth(Connection $db): bool
    {
        $v = (string) $db->value('SELECT VERSION()');
        if (str_contains($v, 'MariaDB')) {
            return false;
        }
        return version_compare((string) preg_replace('/[^0-9.].*$/', '', $v), '8.0.17', '>=');
    }

    /**
     * Príkazy pre jednu tabuľku v SQLite.
     *
     * @return list<string>
     */
    private function planSqlite(Connection $db, string $ddl): array
    {
        $want  = Schema::parse($ddl);
        $table = $want['table'];
        $stmts = Schema::toSqlite($ddl);
        if (!(int) $db->value("SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name = ?", [$table])) {
            return $stmts;
        }
        $out  = [];
        $info = $db->column('SELECT name FROM pragma_table_info(?)', [$table]);
        $have = array_map('strtolower', array_map('strval', $info));
        foreach ($want['columns'] as $name => $def) {
            if (!in_array($name, $have, true)) {
                $out[] = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $def;
            }
        }
        $index = array_map('strval', $db->column('SELECT name FROM pragma_index_list(?)', [$table]));
        foreach (array_slice($stmts, 1) as $stmt) {
            if (preg_match('/INDEX (\w+) ON/', $stmt, $m) && !in_array($m[1], $index, true)) {
                $out[] = $stmt;
            }
        }
        return $out;
    }
}
