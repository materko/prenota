<?php

/**
 * - Administrácia firmy v app: /admin je kalendár, /admin/<slug> obrazovka admin-ui so slugom stránky WordPressu.
 * - Stránku zostaví jadro (Page\AdminShell) s rovnakým menu, obrazovkami a skriptami ako v Grave.
 * - Neprihlásený návštevník ide na /login a po prihlásení sa vráti na tú istú stránku.
 * - Menu je podľa roly: settings vidí aj nastavenia a synchronizáciu, manager nie, worker len Môj kalendár.
 * - Stránka mimo menu roly dá 403; neplatný slug dá 404.
 * - /admin/rzv-google-oauth je návrat z prihlásenia Google, /admin/rzv-export export CSV s tokenom relácie.
 * - Menu má účet a odkaz na odhlásenie s tokenom relácie.
 * - Rola settings má navyše obrazovku Používatelia (/admin/rzv-users, UsersPage).
 * - Každá obrazovka má hore pruh so stavom firmy (TenantPolicy::banner), napr. „Skúška do <dátum>“.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Page\AdminShell;
use Prenota\Core\Page\LoginPage;
use Prenota\Core\Security\SessionToken;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;

final class AdminPages
{
    public function __construct(private TenantKernel $tk, private TenantPolicy $policy)
    {
    }

    /**
     * @param string $rest Časť cesty za /admin.
     */
    public function handle(HttpRequest $r, string $rest): Reply
    {
        $k    = $this->tk->kernel;
        $page = AdminShell::slug($rest);
        if ('' === $page) {
            return Front::text(404, 'Not Found');
        }
        if (!$this->tk->actors->loggedIn()) {
            $back = TenantUrls::ADMIN . (AdminShell::CALENDAR === $page ? '' : '/' . $page);
            return Front::redirect($k->urls()->home(AuthPages::LOGIN) . '?' . http_build_query(['redirect' => $back]));
        }
        $actor = $k->actor();
        $shell = $k->get(AdminShell::class);
        if (AdminShell::OAUTH === $page) {
            $url = $shell->google($actor, $r->query);
            return null === $url ? $this->forbidden() : Front::redirect($url);
        }
        if (AdminShell::EXPORT === $page) {
            $valid = $k->get(SessionToken::class)->verify(
                SessionToken::sent([], $r->query, []),
                Session::id(),
                $this->tk->actors->username()
            );
            $file  = $shell->export($actor, $valid, $r->query);
            if (null === $file) {
                return $this->forbidden();
            }
            return new Reply(200, [
                'Content-Type'        => $file['content_type'],
                'Content-Disposition' => 'attachment; filename=' . $file['filename'],
                'Cache-Control'       => 'no-cache, must-revalidate, max-age=0, no-store, private',
            ], $file['csv']);
        }
        $menu = $shell->menu($actor);
        if ($actor->settings()) {
            $menu[UsersPage::SLUG] = UsersPage::menuItem();
        }
        if (!isset($menu[$page])) {
            return new Reply(403, AdminShell::HEADERS, $this->document($menu, '', $shell->forbidden()));
        }
        if (UsersPage::SLUG === $page) {
            [$status, $screen] = (new UsersPage($this->tk, $this->policy))->handle($r);
            return new Reply($status, AdminShell::HEADERS, $this->document($menu, $page, $screen));
        }
        $screen = $shell->screen($page, $this->tk->token());
        return new Reply(200, AdminShell::HEADERS, $this->document($menu, $page, $screen));
    }

    /**
     * @param array<string,array{0:string,1:string}> $menu
     * @param array{title?:string,body:string,css?:list<string>,scripts?:list<array{0:string,1:string,2:mixed}>} $screen
     */
    private function document(array $menu, string $page, array $screen): string
    {
        $k     = $this->tk->kernel;
        $screen['body'] = $this->banner() . $screen['body'];
        $shell = [
            'site'       => (string) $k->config()->get('business_name'),
            'account'    => $this->tk->actors->username(),
            'logout'     => $k->urls()->home(AuthPages::LOGOUT) . '?'
                . http_build_query(['_wpnonce' => $this->tk->token()]),
            'logoutText' => $k->get(LoginPage::class)->logout(),
        ];
        return $k->get(AdminShell::class)->document(
            $menu,
            $page,
            $screen,
            $shell,
            static fn (string $rel): string => App::file($rel)
        );
    }

    /**
     * Pruh so stavom firmy (skúšobná doba, platba po splatnosti, len na čítanie), alebo prázdny reťazec.
     */
    private function banner(): string
    {
        $b = $this->policy->banner($this->tk->tenant);
        if (null === $b) {
            return '';
        }
        $class = ['error' => 'notice-error', 'warning' => 'notice-warning'][$b['level']] ?? 'notice-info';
        $pay   = '' !== $b['pay'] && 'info' !== $b['level'] ? ' <a class="button button-primary" href="'
            . Html::attr($b['pay']) . '" target="_blank" rel="noopener noreferrer">'
            . Html::esc(__('Pay now', 'rezervacie')) . '</a>' : '';
        return '<div class="notice ' . $class . ' rzv-tenant-banner" role="status" data-status="'
            . Html::attr($this->policy->status($this->tk->tenant)) . '"><p>' . Html::esc($b['text']) . $pay
            . '</p></div>';
    }

    private function forbidden(): Reply
    {
        return new Reply(403, AdminShell::HEADERS, Html::esc(__('You do not have permission.', 'rezervacie')));
    }
}
