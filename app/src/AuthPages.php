<?php

/**
 * - Prihlásenie účtov firmy: /login, /logout a /password-reset (stránky z Page\LoginPage jadra).
 * - Každý formulár má token relácie v _wpnonce (Security\SessionToken); zlý token dá 403 a nový formulár.
 * - Po 10 neúspešných prihláseniach z jednej adresy za hodinu je prihlásenie zablokované (429, Api\Throttle).
 * - Úspešné prihlásenie vynuluje počítadlo, dá relácii nové ID a presmeruje do administrácie.
 * - Odhlásenie potrebuje token relácie prihláseného účtu (odkaz v menu administrácie).
 * - Žiadosť o obnovu hesla odpovie vždy rovnako, aby neprezradila, či účet existuje (najviac 5 za hodinu).
 * - Odkaz na obnovu platí hodinu a jeden raz (Auth\Accounts); e-mail ide cez Domain\Mailer firmy.
 * - /welcome prihlási vlastníka po overení registrácie jednorazovým tokenom (Signups::takeLogin).
 * - Pozastavená firma (TenantPolicy::loginAllowed) nemá prihlásenie, obnovu hesla ani /welcome (403).
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Api\Throttle;
use Prenota\Core\Auth\Accounts;
use Prenota\Core\DomainError;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Page\LoginPage;
use Prenota\Core\Security\SessionToken;

use function Prenota\Core\__;

final class AuthPages
{
    public const LOGIN  = '/login';
    public const LOGOUT = '/logout';
    public const RESET  = '/password-reset';

    /**
     * Prvé prihlásenie vlastníka po registrácii (jednorazový token z SignupPages).
     */
    public const WELCOME = '/welcome';

    /**
     * Neúspešné prihlásenia z jednej adresy za hodinu.
     */
    public const LOGIN_LIMIT = 10;

    /**
     * Žiadosti o obnovu hesla z jednej adresy za hodinu.
     */
    public const RESET_LIMIT = 5;

    /**
     * Meno účtu pre token formulára bez prihlásenia.
     */
    private const GUEST = '-guest-';

    public function __construct(private App $app, private TenantKernel $tk)
    {
    }

    public function handle(HttpRequest $r): Reply
    {
        if (self::LOGOUT === $r->path) {
            return $this->logout($r);
        }
        Session::start($this->app->config(), $this->app->storage()->dir('sessions'), $r->cookies, true);
        if (!$this->app->policy()->loginAllowed($this->tk->tenant)) {
            $page = $this->tk->kernel->get(LoginPage::class);
            return self::html(403, $page->message(
                __('Log in', 'rezervacie'),
                $this->tk->kernel->urls()->home(self::LOGIN),
                $this->app->policy()->suspendedText()
            ));
        }
        if (self::WELCOME === $r->path) {
            return $this->welcome($r);
        }
        if (self::RESET === $r->path) {
            return $this->reset($r);
        }
        return $this->login($r);
    }

    private function login(HttpRequest $r): Reply
    {
        $k     = $this->tk->kernel;
        $page  = $k->get(LoginPage::class);
        $back  = self::back($r->param('redirect'));
        $form  = fn (int $status, string $email = '', string $error = '', string $notice = ''): Reply => self::html(
            $status,
            $page->login(
                $this->action(self::LOGIN, $back),
                $this->guestToken(),
                $k->urls()->home(self::RESET),
                $email,
                $error,
                $notice
            )
        );
        if ($this->tk->actors->loggedIn()) {
            return Front::redirect($k->urls()->home($back));
        }
        if ('POST' !== $r->method) {
            return $form(200, '', '', '' !== $r->param('changed') ? $page->changed() : '');
        }
        $email = trim($r->param('email'));
        if (!$this->validGuestToken($r)) {
            return $form(403, $email, $page->expired());
        }
        $req      = $r->core();
        $throttle = $k->get(Throttle::class);
        if ($throttle->blocked($req, 'login', self::LOGIN_LIMIT)) {
            return $form(429, $email, Throttle::error()->getMessage());
        }
        $user = $k->get(Accounts::class)->verify($email, $r->param('password'));
        if (null === $user) {
            $throttle->hit($req, 'login', self::LOGIN_LIMIT);
            return $form(401, $email, $page->invalid());
        }
        $throttle->clear($req, 'login');
        Session::login($this->tk->tenant->slug, (int) $user['id'], time());
        return Front::redirect($k->urls()->home($back), 303);
    }

    /**
     * Prihlásenie vlastníka tokenom z overenia registrácie (raz a do Signups::LOGIN_TTL), potom /admin.
     */
    private function welcome(HttpRequest $r): Reply
    {
        $k     = $this->tk->kernel;
        $email = $this->app->signups()->takeLogin($this->tk->tenant->slug, $r->param('token'));
        $user  = null !== $email ? $k->get(Accounts::class)->findByEmail($email) : null;
        if (null === $user || !(int) $user['active']) {
            return Front::redirect($k->urls()->home(self::LOGIN), 303);
        }
        Session::login($this->tk->tenant->slug, (int) $user['id'], time());
        return new Reply(303, [
            'Location'        => $k->urls()->home(TenantUrls::ADMIN),
            'Cache-Control'   => 'no-store, private',
            'Referrer-Policy' => 'no-referrer',
        ], '');
    }

    private function logout(HttpRequest $r): Reply
    {
        $k     = $this->tk->kernel;
        $valid = $this->tk->actors->loggedIn() && $k->get(SessionToken::class)->verify(
            SessionToken::sent($r->headers, $r->query, $r->post),
            Session::id(),
            $this->tk->actors->username()
        );
        if (!$valid) {
            return Front::text(403, $k->get(LoginPage::class)->expired());
        }
        Session::logout();
        return Front::redirect($k->urls()->home(self::LOGIN), 303);
    }

    private function reset(HttpRequest $r): Reply
    {
        $k     = $this->tk->kernel;
        $page  = $k->get(LoginPage::class);
        $acc   = $k->get(Accounts::class);
        $login = $k->urls()->home(self::LOGIN);
        $uid   = (int) $r->param('u');
        $token = $r->param('token');
        if ($uid > 0 || '' !== $token) {
            $form = fn (int $status, string $error = ''): Reply => self::html($status, $page->reset(
                $this->action(self::RESET),
                $this->guestToken(),
                $uid,
                $token,
                $login,
                $error
            ));
            if (!$acc->checkReset($uid, $token)) {
                return self::html(400, $page->badLinkPage($login));
            }
            if ('POST' !== $r->method) {
                return $form(200);
            }
            if (!$this->validGuestToken($r)) {
                return $form(403, $page->expired());
            }
            try {
                $acc->finishReset($uid, $token, $r->param('password'));
            } catch (DomainError $e) {
                return $form(400, $e->getMessage());
            }
            return Front::redirect($login . '?changed=1', 303);
        }
        $form = fn (int $status, string $error = '', string $notice = ''): Reply => self::html($status, $page->forgot(
            $this->action(self::RESET),
            $this->guestToken(),
            $login,
            $error,
            $notice
        ));
        if ('POST' !== $r->method) {
            return $form(200);
        }
        if (!$this->validGuestToken($r)) {
            return $form(403, $page->expired());
        }
        try {
            $k->get(Throttle::class)->hit($r->core(), 'reset', self::RESET_LIMIT);
        } catch (DomainError $e) {
            return $form(429, $e->getMessage());
        }
        $start = $acc->startReset($r->param('email'));
        if (null !== $start) {
            $user = $acc->find($start[0]);
            $url  = $k->urls()->home(self::RESET) . '?' . http_build_query(['u' => $start[0], 'token' => $start[1]]);
            $mail = $page->resetMail($url, (string) $k->config()->get('business_name'));
            $to = (string) ($user['email'] ?? '');
            // E-mail účtu ide aj firme bez práva zápisu (vlastník sa prihlási a zaplatí).
            $this->tk->mail->system(
                static fn (): bool => $k->get(Mailer::class)->send($to, $mail['subject'], $mail['body'])
            );
        }
        return $form(200, '', $page->sent());
    }

    /**
     * Token formulára pre reláciu bez prihlásenia.
     */
    private function guestToken(): string
    {
        return $this->tk->kernel->get(SessionToken::class)->create(Session::id(), self::GUEST);
    }

    private function validGuestToken(HttpRequest $r): bool
    {
        return $this->tk->kernel->get(SessionToken::class)->verify($r->param('_wpnonce'), Session::id(), self::GUEST);
    }

    private function action(string $path, string $back = ''): string
    {
        $url = $this->tk->kernel->urls()->home($path);
        if ('' === $back || TenantUrls::ADMIN === $back) {
            return $url;
        }
        return $url . '?' . http_build_query(['redirect' => $back]);
    }

    /**
     * Cesta návratu po prihlásení: len cesta administrácie na tom istom webe, inak /admin.
     */
    public static function back(string $redirect): string
    {
        if (1 === preg_match('#^/admin(/[a-z0-9-]*)?(\?[A-Za-z0-9_=&%.-]*)?$#D', $redirect)) {
            return $redirect;
        }
        return TenantUrls::ADMIN;
    }

    private static function html(int $status, string $html): Reply
    {
        return new Reply($status, LoginPage::HEADERS, $html);
    }
}
