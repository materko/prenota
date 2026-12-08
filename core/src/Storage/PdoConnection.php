<?php

/**
 * - Databáza cez PDO pre SQLite (Grav, app, testy) a MySQL (app, testy).
 * - Hodnoty v riadkoch sú reťazce alebo null, rovnako ako vo WordPresse.
 * - Predpona tabuliek je celá, napr. „rzv_“ alebo „wp_rzv_“.
 * - Spojenie SQLite dostane triedenie PRENOTA (Collation) pre radenie mien podľa jazyka.
 * - sqlite() v PHP 8.4+ otvorí súbor triedou Pdo\Sqlite, v starších verziách triedou PDO.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage;

use Prenota\Core\Port\Connection;

final class PdoConnection implements Connection
{
    private Dialect $dialect;
    private int $depth = 0;

    /**
     * @param string $locale Jazyk triedenia textu v SQLite (Collation), napr. sk_SK; prázdny = všeobecné pravidlá.
     */
    public function __construct(private \PDO $pdo, private string $prefix = 'rzv_', string $locale = '')
    {
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->setAttribute(\PDO::ATTR_DEFAULT_FETCH_MODE, \PDO::FETCH_ASSOC);
        $pdo->setAttribute(\PDO::ATTR_STRINGIFY_FETCHES, true);
        $sqlite        = 'sqlite' === $pdo->getAttribute(\PDO::ATTR_DRIVER_NAME);
        $this->dialect = $sqlite ? new SqliteDialect() : new MysqlDialect();
        if ($sqlite) {
            (new Collation($locale))->register($pdo);
        }
    }

    /**
     * SQLite v súbore alebo v pamäti (':memory:') s triedením textu podľa jazyka $locale.
     */
    public static function sqlite(string $path, string $prefix = 'rzv_', string $locale = ''): self
    {
        // PHP 8.4+: trieda Pdo\Sqlite má createCollation() (sqliteCreateCollation() je v PHP 8.5 zastarané).
        /** @var class-string<\PDO> $class */
        $class = PHP_VERSION_ID >= 80400 && class_exists('Pdo\\Sqlite') ? 'Pdo\\Sqlite' : \PDO::class;
        $pdo   = new $class('sqlite:' . $path);
        $pdo->exec('PRAGMA busy_timeout = 10000');
        if (':memory:' !== $path) {
            $pdo->exec('PRAGMA journal_mode = WAL');
        }
        return new self($pdo, $prefix, $locale);
    }

    /**
     * MySQL alebo MariaDB, napr. mysql('mysql:host=db;dbname=prenota;charset=utf8mb4', 'user', $heslo).
     */
    public static function mysql(string $dsn, string $user, string $password, string $prefix = 'rzv_'): self
    {
        return new self(new \PDO($dsn, $user, $password), $prefix);
    }

    public function pdo(): \PDO
    {
        return $this->pdo;
    }

    public function table(string $name): string
    {
        return $this->prefix . $name;
    }

    public function select(string $sql, array $params = []): array
    {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->run($sql, $params)->fetchAll();
        return $rows;
    }

    public function row(string $sql, array $params = []): ?array
    {
        $row = $this->run($sql, $params)->fetch();
        return is_array($row) ? $row : null;
    }

    public function value(string $sql, array $params = []): ?string
    {
        $value = $this->run($sql, $params)->fetchColumn();
        return false === $value || null === $value ? null : (string) $value;
    }

    public function column(string $sql, array $params = []): array
    {
        $out = [];
        foreach ($this->run($sql, $params)->fetchAll(\PDO::FETCH_NUM) as $row) {
            $out[] = null === $row[0] ? null : (string) $row[0];
        }
        return $out;
    }

    public function execute(string $sql, array $params = []): int
    {
        return $this->run($sql, $params)->rowCount();
    }

    public function insert(string $table, array $data): int
    {
        [$sql, $params] = WriteSql::insert($this->dialect, $this->table($table), $data);
        $this->run($sql, $params);
        return (int) $this->pdo->lastInsertId();
    }

    public function update(string $table, array $data, array $where): int
    {
        [$sql, $params] = WriteSql::update($this->dialect, $this->table($table), $data, $where);
        return $this->execute($sql, $params);
    }

    public function delete(string $table, array $where): int
    {
        [$sql, $params] = WriteSql::delete($this->dialect, $this->table($table), $where);
        return $this->execute($sql, $params);
    }

    public function transaction(callable $callback): mixed
    {
        if ($this->depth > 0) {
            $this->depth++;
            try {
                return $callback();
            } finally {
                $this->depth--;
            }
        }
        $this->pdo->beginTransaction();
        $this->depth = 1;
        try {
            $result = $callback();
            $this->pdo->commit();
            return $result;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        } finally {
            $this->depth = 0;
        }
    }

    public function dialect(): Dialect
    {
        return $this->dialect;
    }

    /**
     * @param list<scalar|null> $params
     */
    private function run(string $sql, array $params): \PDOStatement
    {
        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $i => $value) {
            if (null === $value) {
                $stmt->bindValue($i + 1, null, \PDO::PARAM_NULL);
            } elseif (is_int($value) || is_bool($value)) {
                $stmt->bindValue($i + 1, (int) $value, \PDO::PARAM_INT);
            } else {
                $stmt->bindValue($i + 1, (string) $value, \PDO::PARAM_STR);
            }
        }
        $stmt->execute();
        return $stmt;
    }
}
