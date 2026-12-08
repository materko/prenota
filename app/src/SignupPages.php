<?php

/**
 * - Verejná registrácia firmy na samotnej základnej doméne: / formulár, /signup odoslanie, /verify overenie e-mailu.
 * - Polia: meno firmy, adresa (slug), meno vlastníka, e-mail, heslo a súhlas s podmienkami (odkaz signup.terms_url).
 * - Ochrana: token formulára v relácii, skryté pole proti robotom (website) a limit pokusov z jednej adresy za hodinu.
 * - Vyplnené skryté pole dá rovnakú odpoveď ako úspech, ale nič sa neuloží ani nepošle.
 * - Firma vznikne až po overení e-mailu: odkaz ukáže tlačidlo, POST založí firmu (Provisioner) so stavom trial.
 * - Tlačidlo na stránke odkazu chráni pred spotrebovaním odkazu programom, ktorý otvára odkazy v e-mailoch.
 * - Po založení ide vlastník na <slug>.<base_domain>/welcome s jednorazovým tokenom, ktorý ho prihlási.
 * - /signup/resend pošle nový odkaz s limitom a odpovie vždy rovnako (neprezradí, či registrácia existuje).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Auth\Accounts;
use Prenota\Core\Text\Html;

final class SignupPages
{
    public const SIGNUP = '/signup';
    public const RESEND = '/signup/resend';
    public const VERIFY = '/verify';

    /**
     * Skryté pole proti robotom (človek ho nevidí ani nevyplní).
     */
    public const HONEYPOT = 'website';

    public function __construct(private App $app)
    {
    }

    public function handle(HttpRequest $r): Reply
    {
        $cfg = $this->app->config();
        return I18n::with(I18n::translator($cfg->locale()), function () use ($r, $cfg): Reply {
            if (!$cfg->signup('enabled')) {
                return Front::text(404, 'Not Found');
            }
            Session::start($cfg, $this->app->storage()->dir('sessions'), $r->cookies, true);
            if ('/' === $r->path && 'GET' === $r->method) {
                return $this->form(200, []);
            }
            if (self::SIGNUP === $r->path && 'POST' === $r->method) {
                return $this->signup($r);
            }
            if (self::RESEND === $r->path && 'POST' === $r->method) {
                return $this->resend($r);
            }
            if (self::VERIFY === $r->path && in_array($r->method, ['GET', 'POST'], true)) {
                return $this->verify($r);
            }
            return Front::text(404, 'Not Found');
        });
    }

    /**
     * Overí polia registrácie a vráti hodnoty a chyby podľa poľa.
     *
     * @param array<string,mixed> $post
     * @return array{0:array{business:string,slug:string,owner:string,email:string,password:string},1:array<string,string>}
     */
    public static function validate(App $app, array $post): array
    {
        $get    = static fn (string $k): string => is_string($post[$k] ?? null) ? trim((string) $post[$k]) : '';
        $values = [
            'business' => $get('business'),
            'slug'     => strtolower($get('slug')),
            'owner'    => $get('owner'),
            'email'    => strtolower($get('email')),
            'password' => is_string($post['password'] ?? null) ? (string) $post['password'] : '',
        ];
        $errors = [];
        if ('' === $values['business'] || strlen($values['business']) > 190) {
            $errors['business'] = __('Enter the business name.', 'rezervacie');
        }
        if (1 !== preg_match(Slug::PATTERN, $values['slug'])) {
            $errors['slug'] = __(
                'The address may have 2 to 31 characters a-z, 0-9 and a hyphen and must start with a letter or digit.',
                'rezervacie'
            );
        } elseif (in_array($values['slug'], Slug::RESERVED, true)) {
            $errors['slug'] = __('This address is reserved. Choose another one.', 'rezervacie');
        } elseif (null !== $app->registry()->get($values['slug']) || $app->storage()->hasData($values['slug'])) {
            $errors['slug'] = __('This address is already taken. Choose another one.', 'rezervacie');
        }
        if ('' === $values['owner'] || strlen($values['owner']) > 190) {
            $errors['owner'] = __('Enter your name.', 'rezervacie');
        }
        if ('' === Accounts::normalize($values['email'])) {
            $errors['email'] = __('Enter a valid email address.', 'rezervacie');
        }
        if (mb_strlen($values['password']) < Accounts::MIN_PASSWORD || strlen($values['password']) > 4096) {
            /* translators: %d: minimal number of characters */
            $errors['password'] = sprintf(
                __('The password must have at least %d characters.', 'rezervacie'),
                Accounts::MIN_PASSWORD
            );
        }
        if (!in_array($post['terms'] ?? '', ['1', 'on', 'yes'], true)) {
            $errors['terms'] = __('Agree to the terms of service to continue.', 'rezervacie');
        }
        return [$values, $errors];
    }

    private function signup(HttpRequest $r): Reply
    {
        $cfg = $this->app->config();
        if (!Session::checkCsrf($r->param('_token'))) {
            return $this->form(403, [], [], [self::expired()]);
        }
        if (!$this->app->rateLimit()->hit('signup', $r->ip, max(1, $cfg->signupInt('per_ip_hour')))) {
            return $this->form(429, [], [], [self::throttled()]);
        }
        if ('' !== $r->param(self::HONEYPOT)) {
            // Robot: rovnaká odpoveď ako pri úspechu, bez zápisu a bez e-mailu.
            return $this->sent(trim($r->param('email')));
        }
        [$values, $errors] = self::validate($this->app, $r->post);
        if ($errors) {
            return $this->form(422, $values, $errors);
        }
        $token = $this->app->signups()->start(
            $values['slug'],
            $values['business'],
            $values['owner'],
            $values['email'],
            password_hash($values['password'], PASSWORD_DEFAULT),
            ''
        );
        $this->mail($values['email'], $token, $values['business']);
        return $this->sent($values['email']);
    }

    private function resend(HttpRequest $r): Reply
    {
        $cfg   = $this->app->config();
        $email = strtolower(trim($r->param('email')));
        if (!Session::checkCsrf($r->param('_token'))) {
            return $this->form(403, [], [], [self::expired()]);
        }
        if (!$this->app->rateLimit()->hit('resend', $r->ip, max(1, $cfg->signupInt('resend_per_ip_hour')))) {
            return $this->sent($email, [self::throttled()], 429);
        }
        $again = '' !== Accounts::normalize($email) ? $this->app->signups()->resend($email) : null;
        if (null !== $again) {
            $this->mail($email, $again['token'], (string) $again['row']['business_name']);
        }
        return $this->sent($email, [], 200, __(
            'If a registration with this email waits for confirmation, we sent a new link.',
            'rezervacie'
        ));
    }

    private function verify(HttpRequest $r): Reply
    {
        $token = $r->param('token');
        [$state, $row] = $this->app->signups()->check($token);
        $title = __('Confirm the registration', 'rezervacie');
        if ('used' === $state && null !== $row) {
            $login = $this->app->config()->tenantUrl((string) $row['slug']) . AuthPages::LOGIN;
            return PlatformPage::reply(409, $title, '<p><a href="' . Html::attr($login) . '">'
                . Html::esc(__('Log in', 'rezervacie')) . '</a></p>', [
                    __('This link was already used. The booking page is ready; log in.', 'rezervacie'),
                ]);
        }
        if ('expired' === $state) {
            return PlatformPage::reply(410, $title, $this->resendForm(''), [
                __('The link has expired. Request a new link or register again.', 'rezervacie'),
            ]);
        }
        if ('valid' !== $state || null === $row) {
            return PlatformPage::reply(400, $title, '<p><a href="/">' . Html::esc(__('Register', 'rezervacie'))
                . '</a></p>', [__('The link is invalid or has expired.', 'rezervacie')]);
        }
        if ('GET' === $r->method) {
            return $this->confirmPage(200, $token, $row);
        }
        if (!Session::checkCsrf($r->param('_token'))) {
            return $this->confirmPage(403, $token, $row, [self::expired()]);
        }
        return $this->provision($row);
    }

    /**
     * @param array<string,mixed> $row
     */
    private function provision(array $row): Reply
    {
        $id     = (int) $row['id'];
        $slug   = (string) $row['slug'];
        $login  = $this->app->signups()->claim($id);
        $title  = __('Confirm the registration', 'rezervacie');
        if (null === $login) {
            return PlatformPage::reply(409, $title, '', [
                __('This link was already used. The booking page is ready; log in.', 'rezervacie'),
            ]);
        }
        try {
            (new Provisioner($this->app))->createFromSignup(
                $slug,
                (string) $row['business_name'],
                (string) $row['email'],
                (string) $row['password_hash'],
                (string) $row['owner_name'],
                max(1, $this->app->config()->lifecycle('trial_days')),
                (string) $row['locale']
            );
        } catch (\InvalidArgumentException $e) {
            // Adresu medzitým získala iná registrácia: odkaz ostane spotrebovaný, treba sa registrovať znova.
            $this->app->signups()->forgetPassword($id);
            return PlatformPage::reply(409, $title, '<p><a href="/">' . Html::esc(__('Register', 'rezervacie'))
                . '</a></p>', [__('This address is already taken. Choose another one.', 'rezervacie')]);
        } catch (\Throwable $e) {
            $this->app->signups()->release($id);
            throw $e;
        }
        $this->app->signups()->forgetPassword($id);
        $this->app->audit()->log('signup', 'create', $slug, ['status' => Tenant::TRIAL]);
        $url = $this->app->config()->tenantUrl($slug) . AuthPages::WELCOME . '?'
            . http_build_query(['token' => $login]);
        return Front::redirect($url, 303);
    }

    /**
     * @param array<string,mixed> $row
     * @param list<string>        $errors
     */
    private function confirmPage(int $status, string $token, array $row, array $errors = []): Reply
    {
        $url  = $this->app->config()->tenantUrl((string) $row['slug']);
        $body = '<p>' . Html::esc(sprintf(
            /* translators: 1: business name, 2: address of the booking page */
            __('Create the booking page of %1$s at %2$s.', 'rezervacie'),
            (string) $row['business_name'],
            $url
        )) . '</p><form method="post" action="' . self::VERIFY . '">'
            . PlatformPage::hidden(['token' => $token, '_token' => Session::csrf()])
            . '<p><button type="submit">' . Html::esc(__('Create the booking page', 'rezervacie'))
            . '</button></p></form>';
        return PlatformPage::reply($status, __('Confirm the registration', 'rezervacie'), $body, $errors);
    }

    private function mail(string $email, string $token, string $business): void
    {
        $cfg = $this->app->config();
        $url = $cfg->baseUrl() . self::VERIFY . '?' . http_build_query(['token' => $token]);
        (new PlatformMailer($cfg))->verification($email, $url, $business, max(1, $cfg->signupInt('token_hours')));
    }

    /**
     * Stránka „skontrolujte e-mail“ s formulárom na nový odkaz.
     *
     * @param list<string> $errors
     */
    private function sent(string $email, array $errors = [], int $status = 200, string $notice = ''): Reply
    {
        $hours = max(1, $this->app->config()->signupInt('token_hours'));
        $body  = '<p>' . Html::esc(sprintf(
            /* translators: 1: email address, 2: number of hours */
            __(
                'We sent a confirmation link to %1$s. Open it within %2$d hours to create your booking page.',
                'rezervacie'
            ),
            $email,
            $hours
        )) . '</p>' . $this->resendForm($email);
        return PlatformPage::reply($status, __('Check your email', 'rezervacie'), $body, $errors, $notice);
    }

    private function resendForm(string $email): string
    {
        return '<form method="post" action="' . self::RESEND . '">'
            . PlatformPage::hidden(['_token' => Session::csrf()])
            . PlatformPage::field('email', __('Email', 'rezervacie'), 'email', $email, '', ' required')
            . '<p><button type="submit">' . Html::esc(__('Send a new link', 'rezervacie')) . '</button></p></form>';
    }

    /**
     * Formulár registrácie.
     *
     * @param array<string,string> $values
     * @param array<string,string> $errors Chyby podľa poľa.
     * @param list<string>         $top    Chyby nad formulárom.
     */
    private function form(int $status, array $values, array $errors = [], array $top = []): Reply
    {
        $cfg   = $this->app->config();
        $v     = static fn (string $k): string => $values[$k] ?? '';
        $e     = static fn (string $k): string => $errors[$k] ?? '';
        $terms = $cfg->termsUrl();
        $label = Html::esc(__('I agree to the terms of service.', 'rezervacie'));
        if ('' !== $terms) {
            $label = '<a href="' . Html::attr($terms) . '" target="_blank" rel="noopener noreferrer">' . $label
                . '</a>';
        }
        $f     = static fn (string $name, string $text, string $type, string $extra): string => PlatformPage::field(
            $name,
            $text,
            $type,
            'password' === $type ? '' : $v($name),
            $e($name),
            ' required' . $extra
        );
        $body = '<p>' . Html::esc(sprintf(
            /* translators: %d: number of days */
            __('Online booking for your business. Try all features free for %d days.', 'rezervacie'),
            max(1, $cfg->lifecycle('trial_days'))
        )) . '</p><form method="post" action="' . self::SIGNUP . '" novalidate>'
            . PlatformPage::hidden(['_token' => Session::csrf()])
            . $f('business', __('Business name', 'rezervacie'), 'text', ' maxlength="190"')
            . $f('slug', __('Address of your booking page', 'rezervacie'), 'text', ' maxlength="31"')
            . '<p class="description">' . Html::esc($cfg->tenantUrl('<' . __('address', 'rezervacie') . '>'))
            . '</p>' . $f('owner', __('Your name', 'rezervacie'), 'text', ' maxlength="190" autocomplete="name"')
            . $f('email', __('Email', 'rezervacie'), 'email', ' autocomplete="email"')
            . $f('password', __('Password', 'rezervacie'), 'password', ' autocomplete="new-password"')
            . '<div class="hp" aria-hidden="true"><label for="f-website">'
            . Html::esc(__('Leave this field empty', 'rezervacie')) . '</label><input id="f-website" name="'
            . self::HONEYPOT . '" type="text" tabindex="-1" autocomplete="off"></div>'
            . '<p><label><input type="checkbox" name="terms" value="1" required> ' . $label . '</label>'
            . ('' !== $e('terms') ? '<br><span class="field-error">' . Html::esc($e('terms')) . '</span>' : '')
            . '</p><p><button type="submit">' . Html::esc(__('Start the free trial', 'rezervacie'))
            . '</button></p></form>';
        return PlatformPage::reply($status, __('Register your business', 'rezervacie'), $body, $top);
    }

    private static function expired(): string
    {
        return __('The form expired. Please try again.', 'rezervacie');
    }

    private static function throttled(): string
    {
        return __('Too many attempts. Please try again later.', 'rezervacie');
    }
}
