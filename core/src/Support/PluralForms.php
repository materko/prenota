<?php

/**
 * - Pravidlo tvarov množného čísla z hlavičky Plural-Forms súboru prekladu, napr. „nplurals=3; plural=(n==1) ? 0 : 2;“.
 * - Výraz sa vyhodnotí vlastným rozborom (bez eval): ?:, ||, &&, porovnania, + - * / %, ! a zátvorky.
 * - Neplatný výraz platí ako pravidlo angličtiny (n != 1).
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

final class PluralForms
{
    /**
     * @var list<string>
     */
    private array $tokens = [];

    private int $pos = 0;

    private int $n = 0;

    private int $count = 2;

    private string $expr = 'n != 1';

    public function __construct(string $header)
    {
        if (preg_match('/nplurals\s*=\s*(\d+)/', $header, $m)) {
            $this->count = max(1, (int) $m[1]);
        }
        if (preg_match('/plural\s*=\s*([^;]+)/', $header, $m)) {
            $this->expr = trim($m[1]);
        }
        $this->tokens = $this->tokenize($this->expr);
        try {
            $this->index(1);
        } catch (\UnexpectedValueException $e) {
            $this->expr   = 'n != 1';
            $this->count  = 2;
            $this->tokens = $this->tokenize($this->expr);
        }
    }

    /**
     * Počet tvarov.
     */
    public function count(): int
    {
        return $this->count;
    }

    /**
     * Index tvaru pre číslo $n (0 až count() - 1).
     *
     * @throws \UnexpectedValueException Pri neplatnom výraze (len v konštruktore).
     */
    public function index(int $n): int
    {
        $this->n   = $n;
        $this->pos = 0;
        $value     = $this->ternary();
        if ($this->pos !== count($this->tokens)) {
            throw new \UnexpectedValueException('Unexpected token in plural expression.');
        }
        return max(0, min($this->count - 1, $value));
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $expr): array
    {
        preg_match_all('/\d+|n|&&|\|\||==|!=|<=|>=|[<>?:()!%*\/+-]|\S/', $expr, $m);
        return $m[0];
    }

    private function peek(): string
    {
        return $this->tokens[$this->pos] ?? '';
    }

    private function take(string $token): bool
    {
        if ($this->peek() === $token) {
            $this->pos++;
            return true;
        }
        return false;
    }

    private function ternary(): int
    {
        $cond = $this->binary(0);
        if (!$this->take('?')) {
            return $cond;
        }
        $yes = $this->ternary();
        if (!$this->take(':')) {
            throw new \UnexpectedValueException('Missing ":" in plural expression.');
        }
        $no = $this->ternary();
        return 0 !== $cond ? $yes : $no;
    }

    /**
     * Binárne operátory podľa priority jazyka C (0 = ||, 5 = * / %).
     */
    private function binary(int $level): int
    {
        $levels = [['||'], ['&&'], ['==', '!='], ['<', '>', '<=', '>='], ['+', '-'], ['*', '/', '%']];
        if ($level >= count($levels)) {
            return $this->unary();
        }
        $left = $this->binary($level + 1);
        while (in_array($this->peek(), $levels[$level], true)) {
            $op    = $this->tokens[$this->pos++];
            $right = $this->binary($level + 1);
            $left  = $this->apply($op, $left, $right);
        }
        return $left;
    }

    private function apply(string $op, int $a, int $b): int
    {
        switch ($op) {
            case '||':
                return (int) (0 !== $a || 0 !== $b);
            case '&&':
                return (int) (0 !== $a && 0 !== $b);
            case '==':
                return (int) ($a === $b);
            case '!=':
                return (int) ($a !== $b);
            case '<':
                return (int) ($a < $b);
            case '>':
                return (int) ($a > $b);
            case '<=':
                return (int) ($a <= $b);
            case '>=':
                return (int) ($a >= $b);
            case '+':
                return $a + $b;
            case '-':
                return $a - $b;
            case '*':
                return $a * $b;
            case '/':
                return 0 === $b ? 0 : intdiv($a, $b);
            default:
                return 0 === $b ? 0 : $a % $b;
        }
    }

    private function unary(): int
    {
        if ($this->take('!')) {
            return (int) (0 === $this->unary());
        }
        if ($this->take('(')) {
            $value = $this->ternary();
            if (!$this->take(')')) {
                throw new \UnexpectedValueException('Missing ")" in plural expression.');
            }
            return $value;
        }
        $token = $this->peek();
        if ('n' === $token) {
            $this->pos++;
            return $this->n;
        }
        if ('' !== $token && ctype_digit($token)) {
            $this->pos++;
            return (int) $token;
        }
        throw new \UnexpectedValueException('Unexpected token in plural expression.');
    }
}
