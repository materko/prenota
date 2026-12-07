<?php

/**
 * - Vernostný program: úrovne podľa počtu návštev alebo útraty zákazníka, každá úroveň má % zľavu.
 * - Návšteva je dokončená rezervácia alebo potvrdená rezervácia, ktorej termín už prebehol.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\LoyaltyRepository;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_n;

final class Loyalty
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Či je vernostný program zapnutý a má nastavenú aspoň jednu úroveň.
     */
    public function enabled(): bool
    {
        return (bool) $this->k->config()->get('loyalty_enabled') && $this->levels();
    }

    /**
     * Úrovne zoradené od najnižšej.
     *
     * @return array<int,array<string,mixed>> Zoznam úrovní (name, min, discount).
     */
    public function levels(): array
    {
        $levels = array_values(array_filter(
            (array) $this->k->config()->get('loyalty_levels', []),
            fn ($l) => !empty($l['name']) && (float) ($l['min'] ?? 0) > 0
        ));
        usort($levels, fn ($a, $b) => (float) $a['min'] <=> (float) $b['min']);
        return $levels;
    }

    /**
     * Počet návštev a útrata zákazníka.
     *
     * @return array{visits:int,spend:float} Počet návštev a súčet útraty.
     */
    public function progress(int $customerId): array
    {
        $r = $this->k->repo(LoyaltyRepository::class)->progress($customerId, $this->k->localNow());
        return [
            'visits' => (int) ($r['visits'] ?? 0),
            'spend'  => (float) ($r['spend'] ?? 0),
        ];
    }

    /**
     * Aktuálna vernostná úroveň zákazníka a čo mu chýba do ďalšej.
     *
     * @return array<string,mixed>|null ['name','discount','value','visits','spend','next' => [...]|null] alebo null.
     */
    public function forCustomer(int $customerId): ?array
    {
        if (!$this->enabled() || !$customerId) {
            return null;
        }
        $p       = $this->progress($customerId);
        $value   = 'spend' === $this->k->config()->get('loyalty_basis') ? $p['spend'] : $p['visits'];
        $current = null;
        $next    = null;
        foreach ($this->levels() as $l) {
            if ($value >= (float) $l['min']) {
                $current = $l;
            } elseif (!$next) {
                $next = $l;
            }
        }
        return [
            'name'     => $current['name'] ?? '',
            'discount' => (float) ($current['discount'] ?? 0),
            'value'    => $value,
            'visits'   => $p['visits'],
            'spend'    => $p['spend'],
            'next'     => $next ? [
                'name'    => $next['name'],
                'min'     => (float) $next['min'],
                'missing' => (float) $next['min'] - $value,
            ] : null,
        ];
    }

    /**
     * Vernostná úroveň zákazníka podľa e-mailu.
     *
     * @return array<string,mixed>|null Údaje ako vo forCustomer() alebo null.
     */
    public function forEmail(string $email): ?array
    {
        if (!$this->enabled() || !Sanitize::isEmail($email)) {
            return null;
        }
        $c = $this->k->get(Customers::class)->find($email, '');
        return $c ? $this->forCustomer((int) $c['id']) : null;
    }

    /**
     * Slovný popis úrovne a toho, čo chýba do ďalšej.
     *
     * @param array<string,mixed>|null $l Výstup forCustomer() / forEmail().
     * @return string Popis alebo prázdny reťazec.
     */
    public function describe(?array $l): string
    {
        if (!$l) {
            return '';
        }
        $unit = 'spend' === $this->k->config()->get('loyalty_basis');
        /* translators: %d: number of visits. */
        $have = $unit
            ? $this->k->get(Format::class)->money($l['value'])
            : sprintf(_n('%d visit', '%d visits', (int) $l['value'], 'rezervacie'), (int) $l['value']);
        $s    = $l['name']
            ? sprintf(
                /* translators: %1$s: level name, %2$s: discount percentage, %3$s: current progress. */
                __('Loyalty level %1$s - %2$s%% discount (%3$s).', 'rezervacie'),
                $l['name'],
                $this->num($l['discount']),
                $have
            )
            : sprintf(
                /* translators: %s: current progress (visits or amount). */
                __('So far you have %s.', 'rezervacie'),
                $have
            );
        if ($l['next']) {
            /* translators: %d: number of visits still missing. */
            $missing = $unit
                ? $this->k->get(Format::class)->money($l['next']['missing'])
                : sprintf(
                    _n('%d visit', '%d visits', (int) ceil($l['next']['missing']), 'rezervacie'),
                    (int) ceil($l['next']['missing'])
                );
            $s .= ' ' . sprintf(
                /* translators: %1$s: next level name, %2$s: amount still missing to reach it. */
                __('You need %2$s more to reach level %1$s.', 'rezervacie'),
                $l['next']['name'],
                $missing
            );
        }
        return $s;
    }

    /**
     * Formátuje číslo s desatinnou čiarkou bez zbytočných núl.
     */
    public function num(float $n): string
    {
        return rtrim(rtrim(number_format($n, 2, ',', ''), '0'), ',');
    }
}
