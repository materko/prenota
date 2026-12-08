<?php

/**
 * - Obrazovky CRUD zľavových kódov (rzv-coupons), ponuky poukážok (rzv-voucher-types) a poukážok (rzv-vouchers).
 * - Texty, stĺpce, bunky, polia, možnosti a kontroly pred uložením sú rovnaké ako v Commerce::cruds pluginu.
 * - Akcie poukážky: paid označí čakajúcu platbu ako prijatú prevodom, inak poukážku aktivuje.
 * - Akcia send pošle kupujúcemu e-mail s poukážkou.
 * - Adresu predajnej stránky poukážok dodá vrstva cez CommerceExtras::voucherPageUrl().
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Commerce;

use Prenota\Core\Admin\Crud\Screen;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Coupons;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Vouchers;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CommerceRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;
use function Prenota\Core\_n;

final class CommerceScreens
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Všetky tri obrazovky podľa slugu.
     *
     * @return array<string,Screen>
     */
    public function all(): array
    {
        return [
            'rzv-coupons'       => $this->coupons(),
            'rzv-voucher-types' => $this->voucherTypes(),
            'rzv-vouchers'      => $this->vouchers(),
        ];
    }

    /**
     * Zľavové kódy.
     */
    public function coupons(): Screen
    {
        $coupons = $this->k->get(Coupons::class);
        $v       = $this->k->get(Vouchers::class);
        return new Screen(
            slug: 'rzv-coupons',
            table: 'coupons',
            title: __('Discount codes', 'rezervacie'),
            singular: __('discount code', 'rezervacie'),
            order: 'id DESC',
            search: ['code', 'note'],
            intro: __('Codes that customers enter when booking or buying a voucher.', 'rezervacie'),
            columns: [
                'code'   => [
                    __('Code', 'rezervacie'),
                    fn (array $r): string => '<code>' . Html::esc(self::s($r['code'])) . '</code>'
                        . ($r['note'] ? '<br><small>' . Html::esc(self::s($r['note'])) . '</small>' : ''),
                ],
                'value'  => [__('Discount', 'rezervacie'), fn (array $r): string => Html::esc($coupons->label($r))],
                'scope'  => [
                    __('Applies to', 'rezervacie'),
                    fn (array $r): string => Html::esc(
                        $coupons->scopes()[self::s($r['scope'])] ?? self::s($r['scope'])
                    ),
                ],
                'valid'  => [
                    __('Validity', 'rezervacie'),
                    fn (array $r): string => Html::esc(
                        ($r['valid_from'] ? $v->date(self::s($r['valid_from'])) : '…') . ' – '
                        . ($r['valid_to'] ? $v->date(self::s($r['valid_to'])) : '…')
                    ),
                ],
                'uses'   => [
                    __('Uses', 'rezervacie'),
                    fn (array $r): string => self::i($r['uses'])
                        . ($r['max_uses'] ? ' / ' . self::i($r['max_uses']) : ''),
                ],
                'limits' => [__('Limits', 'rezervacie'), fn (array $r): string => $this->couponLimits($r)],
                'active' => [__('Active', 'rezervacie'), self::yes('active')],
            ],
            fields: [
                [
                    'key'      => 'code',
                    'label'    => __('Code', 'rezervacie'),
                    'required' => true,
                    'help'     => __('E.g. SUMMER20. Not case-sensitive.', 'rezervacie'),
                ],
                [
                    'key'   => 'note',
                    'label' => __('Internal note', 'rezervacie'),
                ],
                [
                    'key'     => 'type',
                    'label'   => __('Discount type', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $coupons->types(),
                ],
                [
                    'key'   => 'value',
                    'label' => __('Value', 'rezervacie'),
                    'type'  => 'decimal',
                    'help'  => __('Percentage or amount in EUR.', 'rezervacie'),
                ],
                [
                    'key'     => 'scope',
                    'label'   => __('Applies to', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $coupons->scopes(),
                ],
                [
                    'key'     => 'services',
                    'label'   => __('Only for services', 'rezervacie'),
                    'type'    => 'multi',
                    'options' => fn (): array => $this->opts('services'),
                    'pivot'   => ['coupon_service', 'coupon_id', 'service_id'],
                    'help'    => __('Nothing selected = all services.', 'rezervacie'),
                ],
                [
                    'key'   => 'valid_from',
                    'label' => __('Valid from', 'rezervacie'),
                    'type'  => 'date',
                ],
                [
                    'key'   => 'valid_to',
                    'label' => __('Valid to', 'rezervacie'),
                    'type'  => 'date',
                ],
                [
                    'key'      => 'max_uses',
                    'label'    => __('Max. number of uses', 'rezervacie'),
                    'type'     => 'number',
                    'nullable' => true,
                    'min'      => '1',
                    'help'     => __('Empty = unlimited.', 'rezervacie'),
                ],
                [
                    'key'      => 'per_customer',
                    'label'    => __('Max. per customer', 'rezervacie'),
                    'type'     => 'number',
                    'nullable' => true,
                    'min'      => '1',
                    'help'     => __('By email address. Empty = unlimited.', 'rezervacie'),
                ],
                [
                    'key'     => 'min_amount',
                    'label'   => __('Minimum amount', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
            beforeSave: fn (array $data, int $id): array => $this->beforeCoupon($data, $id),
        );
    }

    /**
     * Ponuka poukážok a permanentiek.
     */
    public function voucherTypes(): Screen
    {
        $v   = $this->k->get(Vouchers::class);
        $fmt = $this->k->get(Format::class);
        return new Screen(
            slug: 'rzv-voucher-types',
            table: 'voucher_types',
            title: __('Vouchers and passes – offer', 'rezervacie'),
            singular: __('voucher', 'rezervacie'),
            order: 'priority DESC, name ASC',
            intro: sprintf(
                /* translators: %s: shortcode markup, e.g. [rezervacie_poukazky] */
                __('What you are selling. Sales page: shortcode %s.', 'rezervacie'),
                '<code>[rezervacie_poukazky]</code>'
            ),
            headerHtml: function (): string {
                $u = $this->k->get(CommerceExtras::class)->voucherPageUrl();
                return $u ? ' <a class="page-title-action" target="_blank" href="' . Html::url($u) . '">'
                    . Html::esc(__('Sales page', 'rezervacie')) . '</a>' : '';
            },
            columns: [
                'name'          => __('Name', 'rezervacie'),
                'kind'          => [
                    __('Kind', 'rezervacie'),
                    fn (array $r): string => Html::esc($v->kinds()[self::s($r['kind'])] ?? self::s($r['kind'])),
                ],
                'value'         => [
                    __('Content', 'rezervacie'),
                    fn (array $r): string => Html::esc(
                        'value' === $r['kind']
                            ? $fmt->money($r['value'])
                            : (('pass' === $r['kind'] ? self::s($r['entries']) . '× ' : '')
                                . ($this->opts('services')[self::i($r['service_id'])] ?? '?'))
                    ),
                ],
                'price'         => [__('Price', 'rezervacie'), $this->money('price')],
                'validity_days' => [
                    __('Validity', 'rezervacie'),
                    fn (array $r): string => sprintf(
                        /* translators: %d: number of days */
                        _n('%d day', '%d days', self::i($r['validity_days']), 'rezervacie'),
                        self::i($r['validity_days'])
                    ),
                ],
                'sell_online'   => [__('Online sales', 'rezervacie'), self::yes('sell_online')],
                'active'        => [__('Active', 'rezervacie'), self::yes('active')],
            ],
            fields: [
                [
                    'key'      => 'name',
                    'label'    => __('Name', 'rezervacie'),
                    'required' => true,
                ],
                [
                    'key'   => 'description',
                    'label' => __('Description', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 2,
                ],
                [
                    'key'     => 'kind',
                    'label'   => __('Kind', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $v->kinds(),
                ],
                [
                    'key'     => 'value',
                    'label'   => __('Voucher value', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                    'help'    => __('For a value voucher – the amount the customer redeems.', 'rezervacie'),
                ],
                [
                    'key'      => 'service_id',
                    'label'    => __('Service', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $this->opts('services'),
                    'help'     => __('For a service voucher and a pass.', 'rezervacie'),
                ],
                [
                    'key'     => 'entries',
                    'label'   => __('Number of entries', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 10,
                    'min'     => 1,
                    'help'    => __('Pass only.', 'rezervacie'),
                ],
                [
                    'key'     => 'price',
                    'label'   => __('Sale price', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                    'help'    => __('E.g. a pass with 10 entries for a price of 9.', 'rezervacie'),
                ],
                [
                    'key'     => 'validity_days',
                    'label'   => __('Validity', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 365,
                    'min'     => 1,
                    'suffix'  => __('days from payment', 'rezervacie'),
                ],
                [
                    'key'   => 'image',
                    'label' => __('Image', 'rezervacie'),
                    'type'  => 'media',
                ],
                [
                    'key'   => 'color',
                    'label' => __('Color', 'rezervacie'),
                    'type'  => 'color',
                ],
                [
                    'key'     => 'priority',
                    'label'   => __('Priority', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                ],
                [
                    'key'     => 'sell_online',
                    'label'   => __('Sell online', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
                [
                    'key'     => 'active',
                    'label'   => __('Active', 'rezervacie'),
                    'type'    => 'checkbox',
                    'default' => 1,
                ],
            ],
            beforeSave: fn (array $data): array => self::beforeVoucherType($data),
        );
    }

    /**
     * Predané poukážky.
     */
    public function vouchers(): Screen
    {
        $v    = $this->k->get(Vouchers::class);
        $fmt  = $this->k->get(Format::class);
        $days = (int) $this->k->config()->get('voucher_pay_days');
        return new Screen(
            slug: 'rzv-vouchers',
            table: 'vouchers',
            title: __('Sold vouchers', 'rezervacie'),
            singular: __('voucher', 'rezervacie'),
            order: 'id DESC',
            search: ['code', 'buyer_name', 'buyer_email', 'recipient'],
            intro: sprintf(
                /* translators: %d: number of days before an unpaid order is cancelled */
                _n(
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'Add one to issue a voucher manually (e.g. a sale at the business). Unpaid online orders are cancelled after %d day.',
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'Add one to issue a voucher manually (e.g. a sale at the business). Unpaid online orders are cancelled after %d days.',
                    $days,
                    'rezervacie'
                ),
                $days
            ),
            columns: [
                'code'     => [
                    __('Code', 'rezervacie'),
                    fn (array $r): string => '<code>' . Html::esc(self::s($r['code'])) . '</code><br><small>'
                        . Html::esc(self::s($r['name'])) . '</small>',
                ],
                'value'    => [__('Value', 'rezervacie'), fn (array $r): string => Html::esc($v->valueLabel($r))],
                'left'     => [
                    __('Remaining', 'rezervacie'),
                    fn (array $r): string => Html::esc($v->remainingLabel($r)),
                ],
                'buyer'    => [
                    __('Buyer', 'rezervacie'),
                    fn (array $r): string => Html::esc(self::s($r['buyer_name'])) . '<br><small>'
                        . Html::esc(self::s($r['buyer_email'])) . '</small>'
                        . ($r['recipient'] ? '<br><small>' . sprintf(
                            /* translators: %s: recipient name */
                            Html::esc(__('for: %s', 'rezervacie')),
                            Html::esc(self::s($r['recipient']))
                        ) . '</small>' : ''),
                ],
                'price'    => [
                    __('Price', 'rezervacie'),
                    fn (array $r): string => Html::esc($fmt->money(self::f($r['price']) - self::f($r['discount'])))
                        . ($r['coupon_code'] ? '<br><small>' . Html::esc(self::s($r['coupon_code'])) . '</small>' : ''),
                ],
                'valid_to' => [
                    __('Valid to', 'rezervacie'),
                    fn (array $r): string => Html::esc($v->date(is_string($r['valid_to']) ? $r['valid_to'] : null)),
                ],
                'status'   => [
                    __('Status', 'rezervacie'),
                    fn (array $r): string => '<span class="rzv-badge rzv-badge--v-'
                        . Html::attr(self::s($r['status'])) . '">'
                        . Html::esc($v->statuses()[self::s($r['status'])] ?? self::s($r['status'])) . '</span>',
                ],
            ],
            rowActions: fn (array $r): array => $this->voucherActions($r),
            fields: [
                [
                    'key'      => 'type_id',
                    'label'    => __('From the offer', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $this->opts('voucher_types'),
                    // phpcs:ignore Generic.Files.LineLength.TooLong -- text prekladu musí ostať jeden reťazec.
                    'help'     => __('For a new voucher, fills in the kind, value, service and validity.', 'rezervacie'),
                ],
                [
                    'key'   => 'code',
                    'label' => __('Code', 'rezervacie'),
                    'help'  => __('Empty = generated automatically.', 'rezervacie'),
                ],
                [
                    'key'   => 'name',
                    'label' => __('Name', 'rezervacie'),
                ],
                [
                    'key'     => 'kind',
                    'label'   => __('Kind', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $v->kinds(),
                ],
                [
                    'key'      => 'service_id',
                    'label'    => __('Service', 'rezervacie'),
                    'type'     => 'select',
                    'nullable' => true,
                    'options'  => fn (): array => $this->opts('services'),
                ],
                [
                    'key'     => 'initial_value',
                    'label'   => __('Value', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'     => 'balance',
                    'label'   => __('Balance', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                    'help'    => __('Value voucher.', 'rezervacie'),
                ],
                [
                    'key'     => 'entries_total',
                    'label'   => __('Total entries', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                ],
                [
                    'key'     => 'entries_left',
                    'label'   => __('Entries remaining', 'rezervacie'),
                    'type'    => 'number',
                    'default' => 0,
                    'min'     => 0,
                ],
                [
                    'key'     => 'price',
                    'label'   => __('Sale price', 'rezervacie'),
                    'type'    => 'money',
                    'default' => 0,
                ],
                [
                    'key'   => 'valid_to',
                    'label' => __('Valid to', 'rezervacie'),
                    'type'  => 'date',
                ],
                [
                    'key'     => 'status',
                    'label'   => __('Status', 'rezervacie'),
                    'type'    => 'select',
                    'options' => $v->statuses(),
                    'default' => 'active',
                ],
                [
                    'key'   => 'buyer_name',
                    'label' => __('Buyer', 'rezervacie'),
                ],
                [
                    'key'   => 'buyer_email',
                    'label' => __('Buyer email', 'rezervacie'),
                    'type'  => 'email',
                ],
                [
                    'key'   => 'buyer_phone',
                    'label' => __('Phone', 'rezervacie'),
                    'type'  => 'tel',
                ],
                [
                    'key'   => 'recipient',
                    'label' => __('For whom', 'rezervacie'),
                ],
                [
                    'key'   => 'message',
                    'label' => __('Dedication', 'rezervacie'),
                    'type'  => 'textarea',
                    'rows'  => 2,
                ],
                [
                    'key'  => 'history',
                    'type' => 'html',
                    'html' => fn (array $row): string => $this->voucherHistory($row),
                ],
            ],
            beforeSave: fn (array $data, int $id): array => $this->beforeVoucher($data, $id),
            actions: [
                'paid' => fn (int $id) => $this->voucherPaid($id),
                'send' => fn (int $id) => $this->voucherSend($id),
            ],
        );
    }

    /**
     * Bunka Obmedzenia zľavového kódu: na zákazníka, minimálna suma, vybrané služby.
     *
     * @param array<string,mixed> $r Riadok kódu.
     */
    private function couponLimits(array $r): string
    {
        $fmt   = $this->k->get(Format::class);
        $parts = array_filter([
            /* translators: %d: number of uses allowed per customer */
            $r['per_customer'] ? sprintf(__('%d× per customer', 'rezervacie'), self::i($r['per_customer'])) : '',
            /* translators: %s: minimum amount, formatted as money */
            self::f($r['min_amount']) > 0 ? sprintf(__('from %s', 'rezervacie'), $fmt->money($r['min_amount'])) : '',
            $this->k->repo(Tables::class)->pivot('coupon_service', 'coupon_id', self::i($r['id']), 'service_id')
                ? __('selected services', 'rezervacie') : '',
        ]);
        return Html::esc(implode(', ', $parts) ?: '—');
    }

    /**
     * Kontrola zľavového kódu pred uložením.
     *
     * @param array<string,mixed> $data Očistené údaje.
     * @return array<string,mixed>
     * @throws DomainError So správou pre používateľa.
     */
    private function beforeCoupon(array $data, int $id): array
    {
        $repo         = $this->k->repo(CommerceRepository::class);
        $data['code'] = $this->k->get(Coupons::class)->normalize(self::s($data['code'] ?? ''));
        if ('' === $data['code']) {
            throw self::error(__('Enter a code.', 'rezervacie'));
        }
        if ($repo->codeTaken('coupons', $data['code'], $id) || $repo->codeExistsIn('vouchers', $data['code'])) {
            throw self::error(__('Code already exists.', 'rezervacie'));
        }
        $data['value'] = round(self::f($data['value'] ?? 0), 2);
        if ('percent' === ($data['type'] ?? null) && $data['value'] > 100) {
            throw self::error(__('Percentage discount can be at most 100%.', 'rezervacie'));
        }
        foreach (['max_uses', 'per_customer'] as $k) {
            $data[$k] = !empty($data[$k]) ? self::i($data[$k]) : null;
        }
        if (!$id) {
            $data['created_at'] = $this->k->localNow();
        }
        return $data;
    }

    /**
     * Kontrola druhu poukážky pred uložením.
     *
     * @param array<string,mixed> $data Očistené údaje.
     * @return array<string,mixed>
     * @throws DomainError So správou pre používateľa.
     */
    private static function beforeVoucherType(array $data): array
    {
        $kind = $data['kind'] ?? null;
        if ('value' !== $kind && empty($data['service_id'])) {
            throw self::error(__('Select a service.', 'rezervacie'));
        }
        if ('value' === $kind && self::f($data['value'] ?? 0) <= 0) {
            throw self::error(__('Enter the voucher value.', 'rezervacie'));
        }
        if ('value' === $kind) {
            $data['service_id'] = null;
        }
        if (self::f($data['price'] ?? 0) <= 0) {
            $data['price'] = 'value' === $kind ? $data['value'] : $data['price'];
        }
        return $data;
    }

    /**
     * Kontrola poukážky pred uložením; nová poukážka dostane hodnoty z ponuky, kód, token a čas.
     *
     * @param array<string,mixed> $data Očistené údaje.
     * @return array<string,mixed>
     * @throws DomainError So správou pre používateľa.
     */
    private function beforeVoucher(array $data, int $id): array
    {
        $coupons      = $this->k->get(Coupons::class);
        $data['code'] = $coupons->normalize(self::s($data['code'] ?? ''));
        if (!$id) {
            $type = $data['type_id']
                ? $this->k->repo(Tables::class)->row('voucher_types', self::i($data['type_id']))
                : null;
            if ($type) {
                $data['kind']       = $type['kind'];
                $data['name']       = $data['name'] ?: $type['name'];
                $data['service_id'] = 'value' === $type['kind'] ? null : self::i($type['service_id']);
                if (self::f($data['initial_value']) <= 0) {
                    $data['initial_value'] = 'value' === $type['kind']
                        ? self::f($type['value'])
                        : self::f($type['price']);
                }
                if (self::i($data['entries_total']) <= 0 && 'value' !== $type['kind']) {
                    $data['entries_total'] = 'pass' === $type['kind'] ? self::i($type['entries']) : 1;
                }
                if (self::f($data['price']) <= 0) {
                    $data['price'] = self::f($type['price']);
                }
                if (!$data['valid_to']) {
                    $data['valid_to'] = $this->k->localTime(
                        $this->k->clock()->now() + self::i($type['validity_days']) * 86400,
                        'Y-m-d'
                    );
                }
            }
            if ('value' === $data['kind'] && self::f($data['balance']) <= 0) {
                $data['balance'] = $data['initial_value'];
            }
            if ('value' !== $data['kind'] && self::i($data['entries_left']) <= 0) {
                $data['entries_left']  = max(1, self::i($data['entries_total']));
                $data['entries_total'] = max(1, self::i($data['entries_total']));
            }
            $data['code']       = $data['code'] ?: $this->k->get(Vouchers::class)->generateCode();
            $data['token']      = $this->k->get(Booking::class)->token();
            $data['created_at'] = $this->k->localNow();
            $data['source']     = 'admin';
            if ('active' === $data['status']) {
                $data['activated_at'] = $this->k->localNow();
            }
            $data['name'] = $data['name'] ?: __('Gift voucher', 'rezervacie');
        }
        if ('' === $data['code']) {
            throw self::error(__('Enter a code.', 'rezervacie'));
        }
        $repo = $this->k->repo(CommerceRepository::class);
        if ($repo->codeTaken('vouchers', $data['code'], $id) || $repo->codeExistsIn('coupons', $data['code'])) {
            throw self::error(__('Code already exists.', 'rezervacie'));
        }
        if ('value' !== $data['kind'] && empty($data['service_id'])) {
            throw self::error(__('Select a service.', 'rezervacie'));
        }
        return $data;
    }

    /**
     * Akcie riadku poukážky: Zaplatené (nezaplatená), Poslať e-mail (aktívna s e-mailom), Zobraziť.
     *
     * @param array<string,mixed> $r Riadok poukážky.
     * @return list<array<string,string>>
     */
    private function voucherActions(array $r): array
    {
        $a = [];
        if ('unpaid' === $r['status']) {
            $a[] = [
                'label'   => __('Paid', 'rezervacie'),
                'op'      => 'paid',
                'confirm' => __('Mark as paid and send to the customer?', 'rezervacie'),
            ];
        }
        if ('active' === $r['status'] && $r['buyer_email']) {
            $a[] = ['label' => __('Send email', 'rezervacie'), 'op' => 'send'];
        }
        $a[] = [
            'label'  => __('View', 'rezervacie'),
            'href'   => $this->k->get(Vouchers::class)->url($r),
            'target' => '_blank',
        ];
        return $a;
    }

    /**
     * Poukážka zaplatená: čakajúca platba sa označí ako prijatá prevodom, bez nej sa poukážka aktivuje.
     */
    private function voucherPaid(int $id): void
    {
        $payments = $this->k->get(Payments::class);
        $pending  = array_values(array_filter(
            $payments->forVoucher($id),
            fn (array $p): bool => 'pending' === $p['status']
        ));
        if ($pending) {
            $payments->markPaid(self::i($pending[0]['id']), 'transfer');
        } else {
            $this->k->get(Vouchers::class)->activate($id);
        }
    }

    /**
     * Pošle kupujúcemu e-mail s poukážkou.
     */
    private function voucherSend(int $id): void
    {
        $v = $this->k->get(Vouchers::class)->get($id);
        if ($v) {
            $this->k->get(Mailer::class)->voucher($v);
        }
    }

    /**
     * HTML histórie čerpania poukážky a jej platieb (pri novej poukážke prázdne).
     *
     * @param array<string,mixed> $row Riadok poukážky.
     */
    private function voucherHistory(array $row): string
    {
        if (empty($row['id'])) {
            return '';
        }
        $id       = self::i($row['id']);
        $fmt      = $this->k->get(Format::class);
        $mailer   = $this->k->get(Mailer::class);
        $payments = $this->k->get(Payments::class);
        $uses     = $this->k->repo(CommerceRepository::class)->voucherUses($id);
        $pays     = $payments->forVoucher($id);
        $h        = '<h3>' . Html::esc(__('Usage', 'rezervacie')) . '</h3>';
        if (!$uses) {
            $h .= '<p>' . Html::esc(__('Not used yet.', 'rezervacie')) . '</p>';
        } else {
            $h .= '<table class="widefat striped" style="max-width:640px"><tbody>';
            foreach ($uses as $u) {
                $bid     = self::i($u['booking_id']);
                $link    = $bid
                    ? ' <a href="' . Html::url($this->k->urls()->admin('rzv-bookings', ['edit' => $bid]))
                        . '">#' . $bid . '</a>'
                    : '';
                $entries = self::i($u['entries']);
                $h      .= '<tr><td>' . Html::esc($mailer->date(self::s($u['created_at']))) . '</td><td>'
                    . Html::esc(self::s($u['note'])) . $link . '</td><td>'
                    . Html::esc(self::f($u['amount']) > 0 ? $fmt->money($u['amount']) : '')
                    /* translators: %d: number of entries used */
                    . ($entries ? ' ' . sprintf(_n('%d entry', '%d entries', $entries, 'rezervacie'), $entries) : '')
                    . '</td></tr>';
            }
            $h .= '</tbody></table>';
        }
        if ($pays) {
            $methods  = $payments->methods();
            $statuses = $payments->statuses();
            $h       .= '<h3>' . Html::esc(__('Payments', 'rezervacie')) . '</h3><ul>';
            foreach ($pays as $p) {
                $h .= '<li>' . Html::esc(
                    $mailer->date(self::s($p['created_at'])) . ' – ' . $fmt->money($p['amount'])
                    . ' – ' . ($methods[self::s($p['method'])] ?? self::s($p['method']))
                    . ' – ' . ($statuses[self::s($p['status'])] ?? self::s($p['status']))
                    /* translators: %s: payment reference number */
                    . ' ' . sprintf(__('(ref. %s)', 'rezervacie'), self::s($p['reference']))
                ) . '</li>';
            }
            $h .= '</ul>';
        }
        return $h;
    }

    /**
     * Riadky tabuľky ako voľby výberu: ID => názov, zoradené podľa názvu.
     *
     * @return array<int,string>
     */
    private function opts(string $table): array
    {
        $out = [];
        foreach ($this->k->repo(Tables::class)->all($table, '1=1', 'name ASC') as $r) {
            $out[self::i($r['id'])] = self::s($r['name']);
        }
        return $out;
    }

    /**
     * Bunka áno/nie pre stĺpec $key.
     *
     * @return \Closure(array<string,mixed>):string
     */
    private static function yes(string $key): \Closure
    {
        return fn (array $r): string => !empty($r[$key]) ? '✓' : '—';
    }

    /**
     * Bunka so sumou zo stĺpca $key.
     *
     * @return \Closure(array<string,mixed>):string
     */
    private function money(string $key): \Closure
    {
        return fn (array $r): string => Html::esc($this->k->get(Format::class)->money($r[$key]));
    }

    private static function error(string $message): DomainError
    {
        return new DomainError('rzv_input', $message, 400);
    }

    private static function s(mixed $v): string
    {
        return is_scalar($v) ? (string) $v : '';
    }

    private static function i(mixed $v): int
    {
        return is_numeric($v) ? (int) $v : 0;
    }

    private static function f(mixed $v): float
    {
        return is_numeric($v) ? (float) $v : 0.0;
    }
}
