<?php

/**
 * - Zľavové kódy: overenie, výpočet zľavy a evidencia použitia.
 * - Kód platí pre rezervácie, poukážky alebo oboje podľa rozsahu (scope).
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CouponRepository;
use Prenota\Core\Storage\Repository\Tables;

use function Prenota\Core\__;

final class Coupons
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (stĺpec type) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function types(): array
    {
        return [
            'percent' => __('Percentage', 'rezervacie'),
            'fixed'   => __('Fixed amount', 'rezervacie'),
        ];
    }

    /**
     * Popisy hodnôt (stĺpec scope) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function scopes(): array
    {
        return [
            'all'      => __('Bookings and vouchers', 'rezervacie'),
            'bookings' => __('Bookings only', 'rezervacie'),
            'vouchers' => __('Vouchers only', 'rezervacie'),
        ];
    }

    /**
     * Nájde zľavový kód podľa (normalizovaného) kódu.
     *
     * @return array<string,mixed>|null Riadok kupónu alebo null.
     */
    public function find(string $code): ?array
    {
        $code = $this->normalize($code);
        if ('' === $code) {
            return null;
        }
        return $this->k->repo(CouponRepository::class)->findByCode($code);
    }

    /**
     * Normalizuje kód: odstráni medzery a prevedie na veľké písmená.
     */
    public function normalize(string $code): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $code));
    }

    /**
     * Overí kód a vráti výšku zľavy.
     *
     * @param array<string,mixed> $c Riadok kupónu.
     * @throws DomainError Ak kód nie je platný pre danú situáciu.
     */
    public function discount(array $c, string $scope, float $amount, int $serviceId = 0, string $email = ''): float
    {
        $today = $this->k->get(Format::class)->date('Y-m-d', $this->k->clock()->now());
        if (!$c['active']) {
            throw new DomainError('rzv_coupon', __('Discount code is not valid.', 'rezervacie'));
        }
        if ('all' !== $c['scope'] && $c['scope'] !== $scope) {
            throw new DomainError(
                'rzv_coupon',
                'bookings' === $scope
                    ? __('This code is valid only for buying vouchers.', 'rezervacie')
                    : __('This code is valid only for bookings.', 'rezervacie')
            );
        }
        if (($c['valid_from'] && $today < $c['valid_from']) || ($c['valid_to'] && $today > $c['valid_to'])) {
            throw new DomainError('rzv_coupon', __('The discount code has expired.', 'rezervacie'));
        }
        if (null !== $c['max_uses'] && '' !== $c['max_uses'] && (int) $c['uses'] >= (int) $c['max_uses']) {
            throw new DomainError('rzv_coupon', __('The discount code has already been used up.', 'rezervacie'));
        }
        if ((float) $c['min_amount'] > 0 && $amount < (float) $c['min_amount']) {
            throw new DomainError(
                'rzv_coupon',
                sprintf(
                    /* translators: %s: minimum amount. */
                    __('The discount code is valid from an amount of %s.', 'rezervacie'),
                    $this->k->get(Format::class)->money($c['min_amount'])
                )
            );
        }
        if ('bookings' === $scope && $serviceId) {
            $services = $this->k->repo(Tables::class)
                ->pivot('coupon_service', 'coupon_id', (int) $c['id'], 'service_id');
            if ($services && !in_array($serviceId, $services, true)) {
                throw new DomainError(
                    'rzv_coupon',
                    __('The discount code is not valid for the selected service.', 'rezervacie')
                );
            }
        }
        if (null !== $c['per_customer'] && '' !== $c['per_customer'] && (int) $c['per_customer'] > 0 && $email) {
            $used = $this->k->repo(CouponRepository::class)->customerUses((string) $c['code'], $email);
            if ($used >= (int) $c['per_customer']) {
                throw new DomainError('rzv_coupon', __('You have already used this discount code.', 'rezervacie'));
            }
        }
        $d = 'percent' === $c['type'] ? $amount * (float) $c['value'] / 100 : (float) $c['value'];
        return round(min($amount, max(0, $d)), 2);
    }

    /**
     * Zvýši (alebo zníži) počet použití kódu, nikdy pod nulu.
     */
    public function countUse(string $code, int $delta = 1): void
    {
        if ('' === $code) {
            return;
        }
        $this->k->repo(CouponRepository::class)->addUses($code, $delta);
    }

    /**
     * Textový popis zľavy kupónu (percentá alebo suma).
     *
     * @param array<string,mixed> $c Riadok kupónu.
     * @return string Popis, napr. „10 %“ alebo „5,00 €“.
     */
    public function label(array $c): string
    {
        return 'percent' === $c['type']
            ? rtrim(rtrim(number_format((float) $c['value'], 2, ',', ''), '0'), ',') . ' %'
            : $this->k->get(Format::class)->money($c['value']);
    }
}
