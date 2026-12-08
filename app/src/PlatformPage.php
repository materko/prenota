<?php

/**
 * - Jednoduché stránky HTML platformy (registrácia, správa platformy) bez skriptov a bez súborov štýlov.
 * - Hlavičky zakážu vloženie do rámu, skripty, odosielanie formulárov inam a ukladanie odpovede v cache.
 * - Všetky hodnoty vo výstupe idú cez Html::esc alebo Html::attr.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Text\Html;

final class PlatformPage
{
    /**
     * Hlavičky stránok platformy.
     */
    public const HEADERS = [
        'Content-Type'            => 'text/html; charset=utf-8',
        'Cache-Control'           => 'no-store, private',
        'X-Frame-Options'         => 'DENY',
        'Content-Security-Policy' => "default-src 'none'; style-src 'unsafe-inline'; img-src 'self';"
            . " form-action 'self'; frame-ancestors 'none'; base-uri 'none'",
        'Referrer-Policy'         => 'no-referrer',
        'X-Robots-Tag'            => 'noindex',
    ];

    private const CSS = 'body{margin:0;font:15px/1.5 system-ui,sans-serif;color:#1d2327;background:#f6f7f7}'
        . 'main{max-width:560px;margin:6vh auto;padding:24px 28px;background:#fff;border:1px solid #dcdcde}'
        . 'main.wide{max-width:1180px}h1{font-size:24px;margin:0 0 12px}label{font-weight:600}'
        . 'input[type=text],input[type=email],input[type=password],input[type=date],input[type=number],select'
        . '{width:100%;box-sizing:border-box;padding:6px 8px;font:inherit;border:1px solid #8c8f94;border-radius:4px}'
        . '.inline input,.inline select{width:auto}button{padding:6px 14px;font:inherit;border:1px solid #2271b1;'
        . 'border-radius:4px;background:#2271b1;color:#fff;cursor:pointer}button.danger{background:#b32d2e;'
        . 'border-color:#b32d2e}.notice{padding:8px 12px;margin:0 0 16px;border-left:4px solid #00a32a;'
        . 'background:#f0f6fc}.notice-error{border-color:#d63638;background:#fcf0f1}.field-error{color:#d63638;'
        . 'margin:2px 0 0}.description{color:#646970;font-size:13px}.hp{position:absolute;left:-10000px;'
        . 'width:1px;height:1px;overflow:hidden}table{border-collapse:collapse;width:100%;font-size:14px}'
        . 'th,td{text-align:left;padding:6px 8px;border-bottom:1px solid #dcdcde;vertical-align:top}'
        . 'form.inline{display:inline-block;margin:0 12px 12px 0}nav{margin:0 0 16px}nav a{margin-right:12px}';

    /**
     * Celá stránka.
     *
     * @param list<string> $errors
     */
    public static function reply(
        int $status,
        string $title,
        string $body,
        array $errors = [],
        string $notice = '',
        bool $wide = false
    ): Reply {
        $html = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', I18n::locale())) . '"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . Html::esc($title) . '</title><style>' . self::CSS
            . '</style></head><body><main' . ($wide ? ' class="wide"' : '') . '><h1>' . Html::esc($title) . '</h1>';
        foreach ($errors as $e) {
            $html .= '<div class="notice notice-error" role="alert"><p>' . Html::esc($e) . '</p></div>';
        }
        if ('' !== $notice) {
            $html .= '<div class="notice" role="status"><p>' . Html::esc($notice) . '</p></div>';
        }
        return new Reply($status, self::HEADERS, $html . $body . '</main></body></html>');
    }

    /**
     * Textové pole s popisom a chybou poľa.
     */
    public static function field(
        string $name,
        string $label,
        string $type,
        string $value = '',
        string $error = '',
        string $extra = ''
    ): string {
        $id = 'f-' . $name;
        return '<p><label for="' . $id . '">' . Html::esc($label) . '</label><br><input id="' . $id . '" name="'
            . Html::attr($name) . '" type="' . Html::attr($type) . '" value="' . Html::attr($value) . '"' . $extra
            . ($error ? ' aria-invalid="true"' : '') . '>' . ('' !== $error
                ? '<span class="field-error">' . Html::esc($error) . '</span>' : '') . '</p>';
    }

    /**
     * Skryté polia formulára.
     *
     * @param array<string,string> $fields
     */
    public static function hidden(array $fields): string
    {
        $out = '';
        foreach ($fields as $name => $value) {
            $out .= '<input type="hidden" name="' . Html::attr($name) . '" value="' . Html::attr($value) . '">';
        }
        return $out;
    }

    /**
     * Formulár s jedným tlačidlom (akcia so zápisom cez POST).
     *
     * @param array<string,string> $fields Skryté polia.
     */
    public static function button(string $action, array $fields, string $label, bool $danger = false): string
    {
        return '<form method="post" action="' . Html::attr($action) . '" class="inline">' . self::hidden($fields)
            . '<button type="submit"' . ($danger ? ' class="danger"' : '') . '>' . Html::esc($label)
            . '</button></form>';
    }
}
