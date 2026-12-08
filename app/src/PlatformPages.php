<?php

/**
 * - Správa platformy na hostiteľovi admin.<base_domain> s vlastnými účtami (PlatformUsers, platform:user-create).
 * - /login a /logout: token formulára v relácii, po LOGIN_LIMIT neúspešných pokusoch z adresy za hodinu 429.
 * - / je zoznam firiem s filtrom stavu, hľadaním (slug, meno, e-mail) a dátumami skúšky, platby a zmazania.
 * - /tenant?slug= je detail firmy s akciami aktivovať, predĺžiť skúšku, pozastaviť, obnoviť a naplánovať zmazanie.
 * - Akcie idú cez POST s tokenom formulára a TenantAdmin (záznam Audit); zmazanie treba potvrdiť slugom firmy.
 * - Stránky sú obyčajné HTML bez skriptov; texty sú preložené jazykom inštalácie.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Api\Reply;
use Prenota\Core\Text\Html;

final class PlatformPages
{
    public const LOGIN  = '/login';
    public const LOGOUT = '/logout';
    public const TENANT = '/tenant';
    public const ACTION = '/tenant/action';

    /**
     * Akcie detailu firmy.
     */
    public const ACTIONS = ['activate', 'extend', 'suspend', 'resume', 'delete'];

    /**
     * @var array<string,mixed>|null
     */
    private ?array $user = null;

    public function __construct(private App $app)
    {
    }

    public function handle(HttpRequest $r): Reply
    {
        $cfg = $this->app->config();
        return I18n::with(I18n::translator($cfg->locale()), function () use ($r, $cfg): Reply {
            Session::start($cfg, $this->app->storage()->dir('sessions'), $r->cookies, true);
            $this->user = $this->app->platformUsers()->find(Session::platformUserId($this->app->clock()->now()));
            if (self::LOGIN === $r->path) {
                return $this->login($r);
            }
            if (null === $this->user) {
                return Front::redirect($cfg->baseUrl(Config::PLATFORM_SUB) . self::LOGIN);
            }
            if (self::LOGOUT === $r->path && 'POST' === $r->method) {
                if (Session::checkCsrf($r->param('_token'))) {
                    Session::logout();
                }
                return Front::redirect($cfg->baseUrl(Config::PLATFORM_SUB) . self::LOGIN, 303);
            }
            if ('/' === $r->path && 'GET' === $r->method) {
                return $this->listPage($r);
            }
            if (self::TENANT === $r->path && 'GET' === $r->method) {
                return $this->detail($r->param('slug'), 200, [], $this->doneText($r->param('done')));
            }
            if (self::ACTION === $r->path && 'POST' === $r->method) {
                return $this->action($r);
            }
            return Front::text(404, 'Not Found');
        });
    }

    private function login(HttpRequest $r): Reply
    {
        $cfg   = $this->app->config();
        $limit = max(1, (int) $cfg->platform('login_per_ip_hour'));
        $rl    = $this->app->rateLimit();
        if (null !== $this->user) {
            return Front::redirect($cfg->baseUrl(Config::PLATFORM_SUB) . '/');
        }
        $email = trim($r->param('email'));
        if ('POST' !== $r->method) {
            return $this->loginForm(200, '');
        }
        if (!Session::checkCsrf($r->param('_token'))) {
            return $this->loginForm(403, $email, __('The form expired. Please try again.', 'rezervacie'));
        }
        if ($rl->blocked('platform-login', $r->ip, $limit)) {
            return $this->loginForm(429, $email, __('Too many attempts. Please try again later.', 'rezervacie'));
        }
        $user = $this->app->platformUsers()->verify($email, $r->param('password'));
        if (null === $user) {
            $rl->hit('platform-login', $r->ip, $limit);
            return $this->loginForm(401, $email, __('Invalid email or password.', 'rezervacie'));
        }
        $rl->clear('platform-login', $r->ip);
        Session::loginPlatform((int) $user['id'], $this->app->clock()->now());
        $this->app->audit()->log((string) $user['email'], 'platform-login', '', []);
        return Front::redirect($cfg->baseUrl(Config::PLATFORM_SUB) . '/', 303);
    }

    private function loginForm(int $status, string $email, string $error = ''): Reply
    {
        $body = '<form method="post" action="' . self::LOGIN . '">'
            . PlatformPage::hidden(['_token' => Session::csrf()])
            . PlatformPage::field('email', __('Email', 'rezervacie'), 'email', $email, '', ' required')
            . PlatformPage::field('password', __('Password', 'rezervacie'), 'password', '', '', ' required')
            . '<p><button type="submit">' . Html::esc(__('Log in', 'rezervacie')) . '</button></p></form>';
        return PlatformPage::reply($status, __('Platform administration', 'rezervacie'), $body, '' !== $error
            ? [$error] : []);
    }

    private function listPage(HttpRequest $r): Reply
    {
        $status = $r->param('status');
        $q      = strtolower(trim($r->param('q')));
        $policy = $this->app->policy();
        $rows   = '';
        $count  = 0;
        foreach ($this->app->registry()->all(in_array($status, Tenant::STATUSES, true) ? $status : '') as $t) {
            $hay = strtolower($t->slug . ' ' . $t->name . ' ' . $t->ownerEmail);
            if ('' !== $q && !str_contains($hay, $q)) {
                continue;
            }
            $count++;
            $eff   = $policy->status($t);
            $rows .= '<tr><td><a href="' . Html::attr(self::TENANT . '?' . http_build_query(['slug' => $t->slug]))
                . '">' . Html::esc($t->slug) . '</a></td><td>' . Html::esc($t->name) . '</td><td>'
                . Html::esc($t->ownerEmail) . '</td><td>' . Html::esc($t->status
                . ($eff !== $t->status ? ' → ' . $eff : '')) . '</td><td>' . Html::esc($t->plan) . '</td><td>'
                . Html::esc($t->trialEndsAt ?? '') . '</td><td>' . Html::esc($t->paidUntil ?? '') . '</td><td>'
                . Html::esc($t->deleteAt ?? '') . '</td><td>' . Html::esc($t->createdAt) . '</td></tr>';
        }
        $options = '<option value="">' . Html::esc(__('All statuses', 'rezervacie')) . '</option>';
        foreach (Tenant::STATUSES as $s) {
            $options .= '<option value="' . $s . '"' . ($s === $status ? ' selected' : '') . '>' . $s . '</option>';
        }
        $body = $this->nav() . '<form method="get" action="/" class="inline"><select name="status">' . $options
            . '</select> <input type="text" name="q" value="' . Html::attr($q) . '" placeholder="'
            . Html::attr(__('Search', 'rezervacie')) . '"> <button type="submit">'
            . Html::esc(__('Filter', 'rezervacie')) . '</button></form><p class="description">'
            /* translators: %d: number of businesses */
            . Html::esc(sprintf(__('Businesses: %d', 'rezervacie'), $count)) . '</p><table><thead><tr><th>Slug</th><th>'
            . Html::esc(__('Name', 'rezervacie')) . '</th><th>' . Html::esc(__('Email', 'rezervacie')) . '</th><th>'
            . Html::esc(__('Status', 'rezervacie')) . '</th><th>' . Html::esc(__('Plan', 'rezervacie'))
            . '</th><th>' . Html::esc(__('Trial ends', 'rezervacie')) . '</th><th>'
            . Html::esc(__('Paid until', 'rezervacie')) . '</th><th>' . Html::esc(__('Deletion', 'rezervacie'))
            . '</th><th>' . Html::esc(__('Created', 'rezervacie')) . '</th></tr></thead><tbody>' . $rows
            . '</tbody></table><p class="description">' . Html::esc(__('Dates are in UTC.', 'rezervacie')) . '</p>';
        return PlatformPage::reply(200, __('Businesses', 'rezervacie'), $body, [], '', true);
    }

    /**
     * @param list<string> $errors
     */
    private function detail(string $slug, int $status, array $errors = [], string $notice = ''): Reply
    {
        $t = $this->app->registry()->get($slug);
        if (null === $t) {
            return PlatformPage::reply(404, __('Businesses', 'rezervacie'), $this->nav(), [
                __('Unknown business.', 'rezervacie'),
            ]);
        }
        $tok  = ['_token' => Session::csrf(), 'slug' => $t->slug];
        $url  = $this->app->config()->tenantUrl($t->slug);
        $info = [
            __('Name', 'rezervacie')       => $t->name,
            __('Email', 'rezervacie')      => $t->ownerEmail,
            __('Status', 'rezervacie')     => $t->status . ' (' . $this->app->policy()->status($t) . ')',
            __('Plan', 'rezervacie')       => $t->plan,
            __('Trial ends', 'rezervacie') => $t->trialEndsAt ?? '',
            __('Paid until', 'rezervacie') => $t->paidUntil ?? '',
            __('Deletion', 'rezervacie')   => $t->deleteAt ?? '',
            __('Created', 'rezervacie')    => $t->createdAt,
            'URL'                          => $url,
        ];
        $rows = '';
        foreach ($info as $k => $v) {
            $rows .= '<tr><th>' . Html::esc((string) $k) . '</th><td>' . Html::esc($v) . '</td></tr>';
        }
        $form = static fn (string $action, string $inner, string $label, bool $danger = false): string =>
            '<form method="post" action="' . self::ACTION . '" class="inline">'
            . PlatformPage::hidden($tok + ['action' => $action]) . $inner . ' <button type="submit"'
            . ($danger ? ' class="danger"' : '') . '>' . Html::esc($label) . '</button></form>';
        $until = gmdate('Y-m-d', $this->app->clock()->now() + 31 * 86400);
        $body  = $this->nav() . '<table>' . $rows . '</table><h2>' . Html::esc(__('Actions', 'rezervacie')) . '</h2>'
            . $form('activate', '<input type="date" name="until" value="' . $until . '" required> <input type="text"'
                . ' name="plan" value="' . Html::attr($t->plan) . '" placeholder="'
                . Html::attr(__('Plan', 'rezervacie')) . '">', __('Activate', 'rezervacie'))
            . $form('extend', '<input type="number" name="days" value="14" min="1" max="365" required>', __(
                'Extend the trial (days)',
                'rezervacie'
            ));
        if (Tenant::SUSPENDED === $t->status) {
            $body .= $form('resume', '', __('Resume', 'rezervacie'));
        } else {
            $body .= $form('suspend', '', __('Suspend', 'rezervacie'));
        }
        $body .= '<h2>' . Html::esc(__('Delete the data', 'rezervacie')) . '</h2><p class="description">'
            . Html::esc(sprintf(
                /* translators: %d: number of hours */
                __('The data will be deleted by cron after %d hours. Resume cancels the deletion.', 'rezervacie'),
                $this->app->config()->lifecycle('delete_delay_hours')
            )) . '</p>' . $form('delete', '<input type="text" name="confirm" required placeholder="'
                . Html::attr(__('Type the slug to confirm', 'rezervacie')) . '">', __(
                    'Schedule deletion',
                    'rezervacie'
                ), true);
        return PlatformPage::reply($status, $t->name . ' (' . $t->slug . ')', $body, $errors, $notice, true);
    }

    private function action(HttpRequest $r): Reply
    {
        $slug   = $r->param('slug');
        $action = $r->param('action');
        if (!Session::checkCsrf($r->param('_token'))) {
            return $this->detail($slug, 403, [__('The form expired. Please try again.', 'rezervacie')]);
        }
        if (!in_array($action, self::ACTIONS, true)) {
            return $this->detail($slug, 400, [__('Unknown action.', 'rezervacie')]);
        }
        $admin = new TenantAdmin($this->app, 'platform:' . (string) ($this->user['email'] ?? ''));
        try {
            switch ($action) {
                case 'activate':
                    $plan = trim($r->param('plan'));
                    $admin->activate($slug, $r->param('until'), '' !== $plan ? $plan : null);
                    break;
                case 'extend':
                    $admin->extendTrial($slug, (int) $r->param('days'));
                    break;
                case 'suspend':
                    $admin->suspend($slug);
                    break;
                case 'resume':
                    $admin->resume($slug);
                    break;
                default:
                    $admin->scheduleDelete($slug, $r->param('confirm'));
            }
        } catch (\InvalidArgumentException $e) {
            return $this->detail($slug, 400, [$e->getMessage()]);
        }
        $back = self::TENANT . '?' . http_build_query(['slug' => $slug, 'done' => $action]);
        return Front::redirect($this->app->config()->baseUrl(Config::PLATFORM_SUB) . $back, 303);
    }

    private function doneText(string $action): string
    {
        return in_array($action, self::ACTIONS, true) ? __('The change was saved.', 'rezervacie') : '';
    }

    private function nav(): string
    {
        return '<nav><a href="/">' . Html::esc(__('Businesses', 'rezervacie')) . '</a> '
            . Html::esc((string) ($this->user['email'] ?? '')) . ' '
            . PlatformPage::button(self::LOGOUT, ['_token' => Session::csrf()], __('Log out', 'rezervacie'))
            . '</nav>';
    }
}
