<?php

/**
 * - Formát sumy a dátumu pre texty domény (e-maily, zoznamy).
 * - Suma: číslo s dvoma desatinnými miestami podľa jazyka webu a mena z nastavení (ako Settings::money).
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;

final class Format
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Suma s menou, napr. „12,50 €“.
     *
     * @param mixed $value Číslo alebo číselný reťazec.
     */
    public function money(mixed $value): string
    {
        $currency = (string) $this->k->config()->get('currency', '€');
        return $this->k->formatter()->number((float) (is_numeric($value) ? $value : 0), 2) . ' ' . $currency;
    }

    /**
     * Dátum v pásme webu v jazyku webu (ako wp_date).
     */
    public function date(string $format, int $timestamp): string
    {
        return $this->k->formatter()->date($format, $timestamp);
    }

    /**
     * Timestamp z miestneho času webu „Y-m-d H:i:s“ (ako Db::ts).
     */
    public function ts(string $local): int
    {
        return (new \DateTimeImmutable($local, $this->k->clock()->timezone()))->getTimestamp();
    }
}
