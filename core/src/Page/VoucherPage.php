<?php

/**
 * - Samostatná stránka s darčekovou poukážkou na tlač (odkaz ?rzv_voucher=token).
 * - render() vráti null, ak token neexistuje; vrstva vtedy nechá WordPress pokračovať bežnou stránkou.
 * - Telo je znak po znaku rovnaké ako pôvodná šablóna Vouchers::render_print.
 */

declare(strict_types=1);

namespace Prenota\Core\Page;

use Prenota\Core\Api\Response;
use Prenota\Core\Core;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Payments;
use Prenota\Core\Domain\Vouchers;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class VoucherPage
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Zostaví stránku poukážky pre daný token, alebo null, ak poukážka neexistuje.
     */
    public function render(string $token): ?Response
    {
        $v = $this->k->get(Vouchers::class)->byToken($token);
        if (!$v) {
            return null;
        }
        return Response::page($this->body($v), 'text/html; charset=utf-8', 200, ['X-Robots-Tag' => 'noindex']);
    }

    /**
     * Telo stránky pre nájdenú poukážku (znak po znaku rovnaké ako pôvodná šablóna).
     *
     * @param array<string,mixed> $v Riadok poukážky.
     */
    private function body(array $v): string
    {
        $s      = $this->k->config()->all();
        $type   = $v['type_id'] ? $this->k->repo(Tables::class)->row('voucher_types', (int) $v['type_id']) : null;
        $color  = ($type['color'] ?? '') ?: $s['color_primary'];
        $image  = $type['image'] ?? '';
        $active = 'active' === $v['status'];
        $pay    = null;
        if ('unpaid' === $v['status']) {
            $pay = $this->k->get(Payments::class)->pendingForVoucher((int) $v['id']);
        }
        $vouchers = $this->k->get(Vouchers::class);

        $h  = '<!doctype html>' . "\n";
        $h .= '<html lang="' . Html::attr(str_replace('_', '-', $this->k->translator()->locale()))
            . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . "\n";
        $h .= "\t\t";
        $h .= '<title>' . Html::esc(sprintf(
            /* translators: 1: voucher code, 2: business name. */
            __('Voucher %1$s – %2$s', 'rezervacie'),
            $v['code'],
            $s['business_name']
        )) . '</title>' . "\n";
        $h .= '<style>' . "\n";
        $h .= ':root{--c:' . Html::attr((string) $color) . '}' . "\n";
        $h .= '*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;'
            . 'background:#f3f3f3;color:#222;padding:24px 16px}' . "\n";
        $h .= '.card{max-width:720px;margin:0 auto;background:#fff;border-radius:16px;overflow:hidden;'
            . 'box-shadow:0 8px 30px rgba(0,0,0,.12)}' . "\n";
        $h .= '.top{background:var(--c);color:#fff;padding:28px 32px;position:relative}' . "\n";
        $h .= '.top h1{margin:0;font-size:30px;letter-spacing:.5px}.top p{margin:6px 0 0;opacity:.9}' . "\n";
        $h .= '.img{width:100%;max-height:260px;object-fit:cover;display:block}' . "\n";
        $h .= '.body{padding:28px 32px;display:grid;gap:14px}' . "\n";
        $h .= '.value{font-size:34px;font-weight:800;color:var(--c)}' . "\n";
        $h .= '.code{font-family:ui-monospace,Consolas,monospace;font-size:26px;letter-spacing:2px;border:2px dashed'
            . ' var(--c);padding:10px 16px;border-radius:10px;display:inline-block}' . "\n";
        $h .= '.msg{font-style:italic;background:#faf7f8;border-left:4px solid var(--c);padding:10px 14px;'
            . 'white-space:pre-line}' . "\n";
        $h .= '.meta{display:grid;grid-template-columns:auto 1fr;gap:4px 16px;font-size:15px}.meta dt{color:#777}'
            . '.meta dd{margin:0}' . "\n";
        $h .= '.foot{padding:16px 32px;background:#fafafa;font-size:13px;color:#666;white-space:pre-line}' . "\n";
        $h .= '.btn{display:inline-block;margin:20px auto 0;padding:12px 22px;border-radius:8px;border:0;'
            . 'background:var(--c);color:#fff;font-size:16px;cursor:pointer}' . "\n";
        $h .= '.center{text-align:center}.warn{background:#fff3cd;color:#7a5b00;padding:12px 16px;border-radius:8px}'
            . "\n";
        $h .= '.pay{max-width:720px;margin:20px auto 0;background:#fff;border-radius:12px;padding:20px 24px}' . "\n";
        $h .= '@media print{body{background:#fff;padding:0}.card{box-shadow:none}.noprint{display:none}}' . "\n";
        $h .= '</style></head><body>' . "\n";
        $h .= "\t\t";
        if (!$active) {
            $h .= '<div class="card" style="margin-bottom:16px"><div class="body"><div class="warn">' . "\n";
            $h .= "\t\t\t";
            $h .= Html::esc('unpaid' === $v['status']
                ? __(
                    'The voucher is awaiting payment. Once the payment is received, it will become active and '
                    . 'we will e-mail it to you.',
                    'rezervacie'
                )
                : sprintf(
                    /* translators: %s: voucher status. */
                    __('The voucher is not active: %s.', 'rezervacie'),
                    $vouchers->statuses()[$v['status']] ?? $v['status']
                ));
            $h .= '</div></div></div>' . "\n";
        }
        $h .= '<div class="card">' . "\n";
        $h .= "\t" . '<div class="top"><h1>' . Html::esc(__('Gift voucher', 'rezervacie')) . '</h1><p>'
            . Html::esc($s['business_name']) . '</p></div>' . "\n";
        $h .= "\t\t";
        if ($image) {
            $h .= "\t\t\t" . '<img class="img" src="' . Html::url((string) $image) . '" alt="">';
        }
        $h .= "\t" . '<div class="body">' . "\n";
        $h .= "\t\t";
        if ($v['recipient']) {
            $h .= "\t\t\t" . '<div>' . Html::esc(__('To:', 'rezervacie')) . ' <strong>'
                . Html::esc($v['recipient']) . '</strong></div>';
        }
        $h .= "\t" . '<div><strong>' . Html::esc($v['name']) . '</strong></div>' . "\n";
        $h .= "\t" . '<div class="value">' . Html::esc($vouchers->valueLabel($v)) . '</div>' . "\n";
        $h .= "\t\t";
        if ($v['message']) {
            $h .= "\t\t\t" . '<div class="msg">' . Html::esc($v['message']) . '</div>';
        }
        $h .= "\t" . '<div>' . "\n";
        $h .= "\t\t";
        if ($active) {
            $h .= "\t\t" . '<span class="code">' . Html::esc($v['code']) . '</span>';
        }
        $h .= '</div>' . "\n";
        $h .= "\t" . '<dl class="meta">' . "\n";
        $h .= "\t\t";
        if ($active) {
            $h .= "\t\t\t" . '<dt>' . Html::esc(__('Valid until', 'rezervacie')) . '</dt><dd>'
                . Html::esc($vouchers->date($v['valid_to'])) . '</dd>' . "\n";
            $h .= "\t\t\t";
            if ('service' !== $v['kind']) {
                $h .= "\t\t\t\t" . '<dt>' . Html::esc(__('Remaining', 'rezervacie')) . '</dt><dd>'
                    . Html::esc($vouchers->remainingLabel($v)) . '</dd>' . "\n";
                $h .= "\t\t\t\t";
            }
        }
        $h .= "\t\t" . '<dt>' . Html::esc(__('Booking', 'rezervacie')) . '</dt><dd>'
            . Html::esc($this->k->urls()->booking()) . '</dd>' . "\n";
        $h .= "\t" . '</dl>' . "\n";
        $h .= "\t" . '</div>' . "\n";
        $h .= "\t" . '<div class="foot">'
            . Html::esc(trim($s['voucher_terms'] . "\n" . $this->k->get(Mailer::class)->business())) . '</div>' . "\n";
        $h .= '</div>' . "\n";
        $h .= "\t\t";
        if ($pay) {
            $h .= '<div class="pay noprint" id="rzv-pay" data-qr="' . Html::attr((string) ($pay['qr'] ?? ''))
                . '">' . "\n";
            $h .= "\t\t\t";
            $h .= "\t" . '<h2 style="margin-top:0">' . Html::esc(sprintf(
                /* translators: %s: payment amount. */
                __('Payment %s', 'rezervacie'),
                $this->k->get(Format::class)->money($pay['amount'])
            )) . '</h2>' . "\n";
            $h .= "\t\t\t";
            if (!empty($pay['online_url'])) {
                $h .= "\t\t\t\t" . '<p><a class="btn" href="' . Html::url((string) $pay['online_url']) . '">'
                    . Html::esc(__('Pay by card online', 'rezervacie')) . '</a></p>';
            }
            $h .= "\t\t\t";
            if (!empty($pay['qr'])) {
                $h .= "\t" . '<p>' . Html::esc(__('By bank transfer / QR payment:', 'rezervacie')) . '<br>IBAN: '
                    . '<strong>' . Html::esc($pay['iban']) . '</strong><br>'
                    . Html::esc(__('Variable symbol:', 'rezervacie')) . ' <strong>' . Html::esc($pay['vs'])
                    . '</strong></p>' . "\n";
                $h .= "\t" . '<div id="rzv-qr" style="width:220px"></div>' . "\n";
                $h .= "\t";
                $h .= "\t" . '<script src="'
                    . Html::url($this->k->urls()->asset('assets/vendor/qrcode.js') . '?ver=' . Core::VERSION)
                    . '"></script>' . "\n";
                $h .= "\t" . "<script>(function(){var q=qrcode(0,'M');q.addData(document.getElementById('rzv-pay')"
                    . ".getAttribute('data-qr'));q.make();document.getElementById('rzv-qr').innerHTML="
                    . "q.createSvgTag({cellSize:4,margin:2,scalable:true});})();</script>" . "\n";
                $h .= "\t";
            }
            $h .= '</div>' . "\n";
        }
        $h .= "\t\t";
        if ($active) {
            $h .= "\t\t\t" . '<div class="center noprint"><button class="btn" onclick="window.print()">'
                . Html::esc(__('Print / save as PDF', 'rezervacie')) . '</button></div>';
        }
        $h .= '</body></html>' . "\n";
        $h .= "\t\t";
        return $h;
    }
}
