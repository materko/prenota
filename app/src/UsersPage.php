<?php

/**
 * - Správa účtov firmy v administrácii (/admin/rzv-users), len pre rolu settings.
 * - Zoznam účtov s rolou, stavom a prepojeným pracovníkom; nový účet s rolou manager, settings alebo worker.
 * - Nový účet dostane e-mail s odkazom na nastavenie hesla (pozvánka, Accounts::INVITE_TTL); heslo nikto iný nevidí.
 * - Účet s rolou worker sa dá prepojiť s pracovníkom (workers.user_id); pracovník potom vidí len svoj kalendár.
 * - Akcie: poslať odkaz na nové heslo, vypnúť a zapnúť účet; vlastný účet sa vypnúť nedá.
 * - Každá akcia je POST s tokenom relácie (_wpnonce); firma bez práva zápisu (TenantPolicy) dostane chybu.
 */

declare(strict_types=1);

namespace Prenota\App;

use Prenota\Core\Auth\Accounts;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Page\LoginPage;
use Prenota\Core\Security\SessionToken;
use Prenota\Core\Text\Html;

final class UsersPage
{
    public const SLUG = 'rzv-users';

    public function __construct(private TenantKernel $tk, private TenantPolicy $policy)
    {
    }

    /**
     * Položka menu pre rolu settings.
     *
     * @return array{0:string,1:string}
     */
    public static function menuItem(): array
    {
        return [Html::esc(__('Users', 'rezervacie')), __('Users', 'rezervacie')];
    }

    /**
     * Obsah obrazovky; pri POST vykoná akciu. Vráti stav HTTP a obrazovku.
     *
     * @return array{0:int,1:array{title:string,body:string}}
     */
    public function handle(HttpRequest $r): array
    {
        $error  = '';
        $notice = '';
        $status = 200;
        if ('POST' === $r->method) {
            [$status, $error, $notice] = $this->post($r);
        }
        return [$status, ['title' => __('Users', 'rezervacie'), 'body' => $this->body($error, $notice)]];
    }

    /**
     * @return array{0:int,1:string,2:string} Stav, chyba, hláška.
     */
    private function post(HttpRequest $r): array
    {
        $k     = $this->tk->kernel;
        $valid = $k->get(SessionToken::class)->verify(
            $r->param('_wpnonce'),
            Session::id(),
            $this->tk->actors->username()
        );
        if (!$valid) {
            return [403, $k->get(LoginPage::class)->expired(), ''];
        }
        if (!$this->policy->writable($this->tk->tenant)) {
            return [402, $this->policy->readOnlyText(), ''];
        }
        $acc = $k->get(Accounts::class);
        $id  = (int) $r->param('id');
        try {
            switch ($r->param('do')) {
                case 'create':
                    return [200, '', $this->create($r, $acc)];
                case 'reset':
                    $user = $acc->find($id);
                    if (null === $user || !(int) $user['active']) {
                        return [400, __('Unknown user.', 'rezervacie'), ''];
                    }
                    $this->sendLink((string) $user['email'], false);
                    return [200, '', __('The link to set a new password was sent.', 'rezervacie')];
                case 'deactivate':
                case 'activate':
                    if ($id === $this->tk->actors->userId()) {
                        return [400, __('You cannot deactivate your own account.', 'rezervacie'), ''];
                    }
                    $acc->setActive($id, 'activate' === $r->param('do'));
                    return [200, '', __('The change was saved.', 'rezervacie')];
            }
        } catch (\InvalidArgumentException $e) {
            return [400, $e->getMessage(), ''];
        }
        return [400, __('Unknown action.', 'rezervacie'), ''];
    }

    private function create(HttpRequest $r, Accounts $acc): string
    {
        $role = $r->param('role');
        if (!in_array($role, Accounts::roles(), true)) {
            throw new \InvalidArgumentException(__('Choose a role.', 'rezervacie'));
        }
        if ('' === Accounts::normalize($r->param('email'))) {
            throw new \InvalidArgumentException(__('Enter a valid email address.', 'rezervacie'));
        }
        if (null !== $acc->findByEmail($r->param('email'))) {
            throw new \InvalidArgumentException(__('An account with this email already exists.', 'rezervacie'));
        }
        $worker = (int) $r->param('worker');
        $db     = $this->tk->kernel->db();
        $known = $worker > 0 ? $db->row(
            'SELECT id FROM ' . $db->table('workers') . ' WHERE id = ? AND active = 1',
            [$worker]
        ) : null;
        if (Accounts::WORKER === $role && $worker > 0 && null === $known) {
            throw new \InvalidArgumentException(__('Unknown staff member.', 'rezervacie'));
        }
        // Náhodné heslo nikto nepozná; vlastník účtu si heslo nastaví z pozvánky.
        $id = $acc->create($r->param('email'), bin2hex(random_bytes(24)), $role, trim($r->param('name')));
        if (Accounts::WORKER === $role && $worker > 0) {
            $db->update('workers', ['user_id' => $id], ['id' => $worker]);
        }
        $this->sendLink((string) ($acc->find($id)['email'] ?? ''), true);
        return __('The user was created and got an email with a link to set the password.', 'rezervacie');
    }

    /**
     * Pošle odkaz na nastavenie hesla (pozvánka platí INVITE_TTL, obnova RESET_TTL).
     */
    private function sendLink(string $email, bool $invite): void
    {
        $k     = $this->tk->kernel;
        $start = $k->get(Accounts::class)->startReset($email, $invite ? Accounts::INVITE_TTL : Accounts::RESET_TTL);
        if (null === $start) {
            return;
        }
        $url  = $k->urls()->home(AuthPages::RESET) . '?' . http_build_query(['u' => $start[0], 'token' => $start[1]]);
        $site = (string) $k->config()->get('business_name');
        if ($invite) {
            $mail = [
                /* translators: %s: business name */
                'subject' => sprintf(__('Your account at %s', 'rezervacie'), $site),
                'body'    => sprintf(
                    /* translators: 1: business name, 2: link to set the password */
                    __(
                        "You have a new account at %1\$s. Set your password with this link (valid for 3 days):\n%2\$s",
                        'rezervacie'
                    ),
                    $site,
                    $url
                ) . "\n",
            ];
        } else {
            $mail = $k->get(LoginPage::class)->resetMail($url, $site);
        }
        $this->tk->mail->system(
            static fn (): bool => $k->get(Mailer::class)->send($email, $mail['subject'], $mail['body'])
        );
    }

    private function body(string $error, string $notice): string
    {
        $k       = $this->tk->kernel;
        $db      = $k->db();
        $acc     = $k->get(Accounts::class);
        $action  = $k->urls()->admin(self::SLUG);
        $token   = $this->tk->token();
        $workers = $db->select(
            'SELECT id, name, user_id FROM ' . $db->table('workers') . ' WHERE active = 1 ORDER BY name, id'
        );
        $linked  = [];
        foreach ($workers as $w) {
            if ((int) $w['user_id'] > 0) {
                $linked[(int) $w['user_id']] = (string) $w['name'];
            }
        }
        $roles = [
            Accounts::SETTINGS => __('Administrator with settings', 'rezervacie'),
            Accounts::MANAGER  => __('Administrator', 'rezervacie'),
            Accounts::WORKER   => __('Staff member (own calendar)', 'rezervacie'),
        ];
        $btn  = static fn (string $do, int $id, string $label): string => '<form method="post" action="'
            . Html::attr($action) . '" style="display:inline-block;margin-right:6px">'
            . '<input type="hidden" name="_wpnonce" value="' . Html::attr($token) . '">'
            . '<input type="hidden" name="do" value="' . $do . '"><input type="hidden" name="id" value="' . $id . '">'
            . '<button type="submit" class="button">' . Html::esc($label) . '</button></form>';
        $rows = '';
        foreach ($acc->all() as $u) {
            $id     = (int) $u['id'];
            $active = (bool) (int) $u['active'];
            $acts   = $active ? $btn('reset', $id, __('Send a password link', 'rezervacie')) : '';
            if ($id !== $this->tk->actors->userId()) {
                $acts .= $active ? $btn('deactivate', $id, __('Deactivate', 'rezervacie'))
                    : $btn('activate', $id, __('Activate', 'rezervacie'));
            }
            $rows .= '<tr data-user="' . $id . '"><td>' . Html::esc((string) $u['email']) . '</td><td>'
                . Html::esc((string) $u['name']) . '</td><td>'
                . Html::esc($roles[(string) $u['role']] ?? (string) $u['role']) . '</td><td>'
                . Html::esc($linked[$id] ?? '') . '</td><td>'
                . Html::esc($active ? __('Active', 'rezervacie') : __('Inactive', 'rezervacie')) . '</td><td>'
                . $acts . '</td></tr>';
        }
        $roleOpts = '';
        foreach ($roles as $value => $label) {
            $roleOpts .= '<option value="' . $value . '">' . Html::esc($label) . '</option>';
        }
        $workerOpts = '<option value="0">–</option>';
        foreach ($workers as $w) {
            $workerOpts .= '<option value="' . (int) $w['id'] . '">' . Html::esc((string) $w['name']) . '</option>';
        }
        $out = '<div class="wrap"><h1>' . Html::esc(__('Users', 'rezervacie')) . '</h1>';
        if ('' !== $error) {
            $out .= '<div class="notice notice-error"><p>' . Html::esc($error) . '</p></div>';
        }
        if ('' !== $notice) {
            $out .= '<div class="notice notice-success"><p>' . Html::esc($notice) . '</p></div>';
        }
        return $out . '<table class="widefat striped"><thead><tr><th>' . Html::esc(__('Email', 'rezervacie'))
            . '</th><th>' . Html::esc(__('Name', 'rezervacie')) . '</th><th>' . Html::esc(__('Role', 'rezervacie'))
            . '</th><th>' . Html::esc(__('Staff', 'rezervacie')) . '</th><th>' . Html::esc(__('Status', 'rezervacie'))
            . '</th><th></th></tr></thead><tbody>' . $rows . '</tbody></table><h2>'
            . Html::esc(__('New user', 'rezervacie')) . '</h2><form method="post" action="' . Html::attr($action)
            . '"><input type="hidden" name="_wpnonce" value="' . Html::attr($token) . '">'
            . '<input type="hidden" name="do" value="create"><p><label>' . Html::esc(__('Email', 'rezervacie'))
            . '<br><input type="email" name="email" required></label></p><p><label>'
            . Html::esc(__('Name', 'rezervacie')) . '<br><input type="text" name="name"></label></p><p><label>'
            . Html::esc(__('Role', 'rezervacie')) . '<br><select name="role">' . $roleOpts . '</select></label></p>'
            . '<p><label>' . Html::esc(__('Staff member for the role Staff member', 'rezervacie')) . '<br>'
            . '<select name="worker">' . $workerOpts . '</select></label></p><p><button type="submit" class="button '
            . 'button-primary">' . Html::esc(__('Create and send an invitation', 'rezervacie')) . '</button></p>'
            . '</form></div>';
    }
}
