<?php

/**
 * - Platby cez Stripe Checkout (REST API bez SDK).
 * - Checkout Session vytvorí odkaz na platobnú stránku Stripe, Payment Intent nesie ID platby.
 * - Overenie webhooku a overenie po návrate zo Stripe sledujú rovnaký metadát „rzv_payment“.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Http\HttpError;
use Prenota\Core\Kernel;
use Prenota\Core\Payment\StripeSignature;
use Prenota\Core\Text\Sanitize;
use Prenota\Core\Text\Url;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class Stripe
{
    /**
     * Základná URL Stripe API.
     */
    private const API = 'https://api.stripe.com/v1/';

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Jazyk stránky Stripe Checkout podľa jazyka zákazníka (Stripe pozná kód jazyka, napr. sk, cs, en, de).
     */
    private function locale(): string
    {
        $lang = strtolower(substr($this->k->translator()->locale(), 0, 2));
        $known = [
            'bg', 'cs', 'da', 'de', 'el', 'en', 'es', 'et', 'fi', 'fr', 'hr', 'hu', 'it', 'lt', 'lv',
            'nl', 'pl', 'pt', 'ro', 'sk', 'sl', 'sv', 'uk',
        ];
        return in_array($lang, $known, true) ? $lang : 'auto';
    }

    /**
     * Zistí, či je v nastaveniach platný tajný kľúč Stripe.
     *
     * @return bool True, ak kľúč vyzerá ako sk_/rk_ test alebo live.
     */
    public function configured(): bool
    {
        return (bool) preg_match('/^(sk|rk)_(test|live)_/', (string) $this->k->config()->get('stripe_secret'));
    }

    /**
     * Zistí, či je nastavený testovací kľúč Stripe.
     *
     * @return bool True pri kľúči s _test_.
     */
    public function testMode(): bool
    {
        return str_contains((string) $this->k->config()->get('stripe_secret'), '_test_');
    }

    /**
     * Zavolá Stripe API a vráti dekódovanú odpoveď.
     *
     * @param array<string,mixed> $body Telo požiadavky (formulárové polia).
     * @return array<string,mixed> Dekódovaná odpoveď.
     * @throws DomainError Ak spojenie zlyhá alebo Stripe vráti chybu.
     */
    private function request(string $method, string $path, array $body = []): array
    {
        $args = [
            'timeout' => 20,
            'headers' => [
                'Authorization'  => 'Bearer ' . $this->k->config()->get('stripe_secret'),
                'Stripe-Version' => '2024-06-20',
            ],
        ];
        if ($body) {
            $args['body'] = $body;
        }
        try {
            $res = $this->k->http()->request($method, self::API . $path, $args);
        } catch (HttpError $e) {
            throw new DomainError('http_request_failed', $e->getMessage());
        }
        $json = (array) $res->json();
        $code = $res->status;
        if ($code >= 300) {
            throw new DomainError('rzv_stripe', 'Stripe: ' . ($json['error']['message'] ?? 'HTTP ' . $code));
        }
        return $json;
    }

    /**
     * Vytvorí Checkout Session pre čakajúcu platbu a vráti URL na presmerovanie.
     *
     * @param array<string,mixed> $p Riadok platby.
     * @return string URL Stripe Checkout.
     * @throws DomainError Ak platba už bola spracovaná alebo rezervácia/poukážka už nie je platná.
     */
    public function checkout(array $p): string
    {
        if ('pending' !== $p['status']) {
            throw new DomainError('rzv_pay', __('Payment has already been processed.', 'rezervacie'));
        }
        $name  = __('Payment', 'rezervacie');
        $email = '';
        $back  = $this->k->urls()->booking();
        if ($p['booking_id']) {
            $b = $this->k->get(Booking::class)->get((int) $p['booking_id']);
            if (!$b || in_array($b['status'], ['cancelled', 'no_show'], true)) {
                throw new DomainError('rzv_pay', __('Booking is no longer valid.', 'rezervacie'));
            }
            $format = $this->k->get(Format::class);
            $name   = $b['service_name'] . ' – ' . $format->date(
                _x('n/j/Y H:i', 'date format', 'rezervacie'),
                $format->ts($b['start_at'])
            );
            $email  = $b['email'];
            $back   = $this->k->get(Booking::class)->manageUrl($b);
        } elseif ($p['voucher_id']) {
            $v = $this->k->get(Vouchers::class)->get((int) $p['voucher_id']);
            if (!$v || 'unpaid' !== $v['status']) {
                throw new DomainError('rzv_pay', __('Voucher is no longer available for payment.', 'rezervacie'));
            }
            /* translators: %s: voucher name. */
            $name  = sprintf(__('Voucher %s', 'rezervacie'), $v['name']);
            $email = (string) $v['buyer_email'];
            $back  = $this->k->get(Vouchers::class)->url($v);
        }
        $return = $this->k->urls()->rest('stripe/return') . '?pid=' . $p['id']
            . '&k=' . $this->k->get(Payments::class)->sign((int) $p['id'])
            . '&session_id={CHECKOUT_SESSION_ID}';
        $body = [
            'mode'                                          => 'payment',
            'line_items[0][quantity]'                       => 1,
            'line_items[0][price_data][currency]'           => 'eur',
            'line_items[0][price_data][unit_amount]'        => (int) round((float) $p['amount'] * 100),
            'line_items[0][price_data][product_data][name]' => mb_substr($name, 0, 200),
            'success_url'                                   => $return,
            'cancel_url'                                     => Url::withQuery($back, ['rzv_pay' => 'cancel']),
            'client_reference_id'                            => 'rzv-' . $p['id'],
            'metadata[rzv_payment]'                          => (string) $p['id'],
            'payment_intent_data[metadata][rzv_payment]'     => (string) $p['id'],
            'locale'                                         => $this->locale(),
        ];
        if (false !== Sanitize::isEmail($email)) {
            $body['customer_email'] = $email;
        }
        $timeout = (int) $this->k->config()->get('payment_timeout', 30);
        if ($p['booking_id'] && $timeout >= 30) {
            $body['expires_at'] = $this->k->clock()->now() + $timeout * 60; // Stripe vyžaduje min. 30 min.
        }
        $s = $this->request('POST', 'checkout/sessions', $body);
        $this->k->get(Payments::class)->setProviderRef((int) $p['id'], (string) $s['id']);
        return $s['url'];
    }

    /**
     * Overenie po návrate zo Stripe (funguje aj bez webhooku).
     *
     * @param array<string,mixed> $p        Riadok platby.
     * @param string               $sessionId Identifikátor Checkout Session.
     * @return bool True, ak je platba uhradená.
     */
    public function verifySession(array $p, string $sessionId): bool
    {
        if (!preg_match('/^cs_[A-Za-z0-9_]+$/', $sessionId)) {
            return false;
        }
        try {
            $s = $this->request('GET', 'checkout/sessions/' . rawurlencode($sessionId));
        } catch (DomainError $e) {
            return false;
        }
        if (($s['metadata']['rzv_payment'] ?? '') !== (string) $p['id']) {
            return false;
        }
        if (($s['payment_status'] ?? '') === 'paid') {
            $this->k->get(Payments::class)->markPaid(
                (int) $p['id'],
                'stripe',
                (string) ($s['payment_intent'] ?? $s['id'])
            );
            return true;
        }
        return false;
    }

    /**
     * Webhook: checkout.session.completed / async_payment_succeeded.
     *
     * @return array<string,bool> Potvrdenie.
     * @throws DomainError Ak je podpis neplatný.
     */
    public function webhook(string $payload, string $signatureHeader): array
    {
        $secret = (string) $this->k->config()->get('stripe_webhook_secret');
        if (!$this->verifySignature($payload, $signatureHeader, $secret)) {
            throw new DomainError('rzv_sig', __('Invalid signature.', 'rezervacie'), 400);
        }
        $e    = (array) json_decode($payload, true);
        $type = $e['type'] ?? '';
        $obj  = $e['data']['object'] ?? [];
        if (
            in_array($type, ['checkout.session.completed', 'checkout.session.async_payment_succeeded'], true)
            && ($obj['payment_status'] ?? '') === 'paid'
        ) {
            $pid = (int) ($obj['metadata']['rzv_payment'] ?? 0);
            if ($pid && $this->k->get(Payments::class)->get($pid)) {
                $this->k->get(Payments::class)->markPaid(
                    $pid,
                    'stripe',
                    (string) ($obj['payment_intent'] ?? $obj['id'] ?? '')
                );
            }
        }
        return ['received' => true];
    }

    /**
     * Overí podpis webhooku Stripe (HMAC SHA-256 s toleranciou času).
     *
     * @return bool True pri platnom podpise.
     */
    public function verifySignature(string $payload, string $header, string $secret, int $tolerance = 300): bool
    {
        return StripeSignature::verify($payload, $header, $secret, $tolerance, $this->k->clock()->now());
    }
}
