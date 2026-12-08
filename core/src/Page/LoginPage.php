<?php

/**
 * - Stránky prihlásenia samostatnej app: prihlásenie, žiadosť o obnovu hesla a nové heslo.
 * - Formuláre majú skryté pole _wpnonce s tokenom relácie (Security\SessionToken), ktorý vrstva overí.
 * - Texty hlášok a e-mailu s odkazom na obnovu hesla sú tu, aby boli v prekladoch jadra.
 * - Štýly sú admin-ui/host.css; stránka sa nedá vložiť do rámu (hlavičky HEADERS).
 */

declare(strict_types=1);

namespace Prenota\Core\Page;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\Kernel;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class LoginPage
{
    /**
     * Hlavičky stránok prihlásenia.
     */
    public const HEADERS = AdminShell::HEADERS + [
        'Content-Security-Policy' => "frame-ancestors 'self'",
        'Referrer-Policy'         => 'same-origin',
    ];

    public function __construct(private Kernel $k)
    {
    }

    /**
     * Formulár prihlásenia.
     */
    public function login(
        string $action,
        string $token,
        string $forgotUrl,
        string $email = '',
        string $error = '',
        string $notice = ''
    ): string {
        $body = '<form method="post" action="' . Html::attr($action) . '" class="rzv-login__form">'
            . $this->hidden(['_wpnonce' => $token])
            . $this->field('email', __('Email', 'rezervacie'), 'email', $email, 'username')
            . $this->field('password', __('Password', 'rezervacie'), 'password', '', 'current-password')
            . '<p><button type="submit" class="button button-primary">' . Html::esc(__('Log in', 'rezervacie'))
            . '</button></p></form><p><a href="' . Html::attr($forgotUrl) . '">'
            . Html::esc(__('Forgot your password?', 'rezervacie')) . '</a></p>';
        return $this->page(__('Log in', 'rezervacie'), $body, $error, $notice);
    }

    /**
     * Formulár žiadosti o odkaz na obnovu hesla.
     */
    public function forgot(
        string $action,
        string $token,
        string $loginUrl,
        string $error = '',
        string $notice = ''
    ): string {
        $body = '<form method="post" action="' . Html::attr($action) . '" class="rzv-login__form">'
            . $this->hidden(['_wpnonce' => $token])
            . $this->field('email', __('Email', 'rezervacie'), 'email', '', 'username')
            . '<p><button type="submit" class="button button-primary">'
            . Html::esc(__('Reset password', 'rezervacie')) . '</button></p></form>'
            . $this->back($loginUrl);
        return $this->page(__('Reset password', 'rezervacie'), $body, $error, $notice);
    }

    /**
     * Formulár nového hesla pre platný odkaz (ID účtu a token obnovy v skrytých poliach).
     */
    public function reset(
        string $action,
        string $token,
        int $user,
        string $resetToken,
        string $loginUrl,
        string $error = ''
    ): string {
        $body = '<form method="post" action="' . Html::attr($action) . '" class="rzv-login__form">'
            . $this->hidden(['_wpnonce' => $token, 'u' => (string) $user, 'token' => $resetToken])
            . $this->field('password', __('New password', 'rezervacie'), 'password', '', 'new-password')
            . '<p class="description">' . Html::esc($this->short()) . '</p>'
            . '<p><button type="submit" class="button button-primary">' . Html::esc(__('Set password', 'rezervacie'))
            . '</button></p></form>' . $this->back($loginUrl);
        return $this->page(__('New password', 'rezervacie'), $body, $error, '');
    }

    /**
     * Stránka len s hláškou a odkazom na prihlásenie (napr. neplatný odkaz, zmenené heslo).
     */
    public function message(string $title, string $loginUrl, string $error = '', string $notice = ''): string
    {
        return $this->page($title, $this->back($loginUrl), $error, $notice);
    }

    /**
     * Stránka neplatného alebo starého odkazu na obnovu hesla.
     */
    public function badLinkPage(string $loginUrl): string
    {
        return $this->message(__('Reset password', 'rezervacie'), $loginUrl, $this->badLink());
    }

    /**
     * E-mail s odkazom na nové heslo.
     *
     * @return array{subject:string,body:string}
     */
    public function resetMail(string $url, string $site): array
    {
        return [
            /* translators: %s: business name */
            'subject' => sprintf(__('Set a new password – %s', 'rezervacie'), $site),
            'body'    => sprintf(
                /* translators: %s: link to set a new password */
                __("Open this link to set a new password (valid for 1 hour):\n%s", 'rezervacie'),
                $url
            ) . "\n\n" . __('If you did not ask for it, ignore this email.', 'rezervacie') . "\n",
        ];
    }

    /**
     * Text odkazu na odhlásenie.
     */
    public function logout(): string
    {
        return __('Log out', 'rezervacie');
    }

    public function invalid(): string
    {
        return __('Invalid email or password.', 'rezervacie');
    }

    public function expired(): string
    {
        return __('The form expired. Please try again.', 'rezervacie');
    }

    public function sent(): string
    {
        return __('If an account with this email exists, we sent it a link to set a new password.', 'rezervacie');
    }

    public function badLink(): string
    {
        return __('The link is invalid or has expired.', 'rezervacie');
    }

    public function changed(): string
    {
        return __('The password was changed. You can log in now.', 'rezervacie');
    }

    /**
     * Pravidlo dĺžky hesla.
     */
    public function short(): string
    {
        /* translators: %d: minimal number of characters */
        return sprintf(__('The password must have at least %d characters.', 'rezervacie'), Accounts::MIN_PASSWORD);
    }

    private function page(string $title, string $body, string $error, string $notice): string
    {
        $site   = (string) $this->k->config()->get('business_name');
        $locale = $this->k->translator()->locale();
        $css    = $this->k->urls()->asset('admin-ui/host.css');
        $out    = '<!doctype html><html lang="' . Html::attr(str_replace('_', '-', $locale)) . '"><head>'
            . '<meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>' . Html::esc($title . ' ‹ ' . $site) . '</title>'
            . '<link rel="stylesheet" href="' . Html::attr($css) . '">'
            . '<style>.rzv-login{max-width:360px;margin:8vh auto;padding:24px;background:#fff;'
            . 'border:1px solid #c3c4c7}.rzv-login input{width:100%;box-sizing:border-box}'
            . '.rzv-login .notice{padding:8px 12px;margin:0 0 16px}</style></head>'
            . '<body class="rzv-login-page"><main class="rzv-login"><p class="rzv-login__site">' . Html::esc($site)
            . '</p><h1>' . Html::esc($title) . '</h1>';
        if ('' !== $error) {
            $out .= '<div class="notice notice-error" role="alert"><p>' . Html::esc($error) . '</p></div>';
        }
        if ('' !== $notice) {
            $out .= '<div class="notice notice-success" role="status"><p>' . Html::esc($notice) . '</p></div>';
        }
        return $out . $body . '</main></body></html>';
    }

    private function field(string $name, string $label, string $type, string $value, string $auto): string
    {
        return '<p><label for="rzv-' . $name . '">' . Html::esc($label) . '</label><br><input id="rzv-' . $name
            . '" name="' . $name . '" type="' . $type . '" value="' . Html::attr($value) . '" autocomplete="'
            . $auto . '" required></p>';
    }

    /**
     * @param array<string,string> $fields
     */
    private function hidden(array $fields): string
    {
        $out = '';
        foreach ($fields as $name => $value) {
            $out .= '<input type="hidden" name="' . Html::attr($name) . '" value="' . Html::attr($value) . '">';
        }
        return $out;
    }

    private function back(string $loginUrl): string
    {
        return '<p><a href="' . Html::attr($loginUrl) . '">' . Html::esc(__('Log in', 'rezervacie')) . '</a></p>';
    }
}
