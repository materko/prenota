<?php

/**
 * - Hodnotenia v administrácii: priemery, filter podľa stavu a pracovníka, odpovede a akcie.
 * - Robí to isté ako Extras::render_ratings a Extras::handle_ratings pluginu, výsledok vracia ako dáta.
 * - Neznámy stav filtra zobrazí všetky hodnotenia a žiadny odkaz filtra nie je aktuálny.
 * - Priemer počíta hodnotenia vo všetkých stavoch, priemer pracovníka aj neaktívnych pracovníkov.
 * - Neznáma akcia nič nezmení; odpoveď neznámemu hodnoteniu sa „uloží“ bez zmeny v databáze.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Lists;

use Prenota\Core\Domain\Mailer;
use Prenota\Core\Domain\Ratings;
use Prenota\Core\Kernel;
use Prenota\Core\Settings\Sanitizer;
use Prenota\Core\Storage\Repository\RatingsAdminRepository;
use Prenota\Core\Text\Html;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;
use function Prenota\Core\_n;
use function Prenota\Core\_x;

final class RatingsPage
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Dáta stránky pre parametre status, worker_id a msg.
     *
     * @param array<string,mixed> $in Parametre požiadavky.
     * @return array<string,mixed>
     */
    public function data(array $in): array
    {
        $s        = fn (string $key): string => isset($in[$key]) && is_scalar($in[$key]) ? (string) $in[$key] : '';
        $status   = Sanitize::key($s('status'));
        $worker   = abs((int) $s('worker_id'));
        $msg      = Sanitize::key($s('msg'));
        $statuses = $this->k->get(Ratings::class)->statuses();
        $repo     = $this->k->repo(RatingsAdminRepository::class);
        $rows     = $repo->list(isset($statuses[$status]) ? $status : '', $worker);
        $all      = $repo->summary();
        $num      = fn (mixed $v): string => $this->k->formatter()->number((float) $v, 1);
        /* translators: %d: number of reviews */
        $count    = fn (int $n): string => sprintf(_n('%d review', '%d reviews', $n, 'rezervacie'), $n);

        $notices = [];
        if (!$this->k->config()->get('ratings_enabled')) {
            $link      = '<a href="' . Html::url($this->k->urls()->admin('rzv-settings', ['tab' => 'ratings'])) . '">'
                . Html::esc(_x('Settings', 'settings link', 'rezervacie')) . '</a>';
            $notices[] = [
                'class' => 'notice notice-warning',
                'html'  => '<p>' . sprintf(
                    /* translators: %s: link to the Settings page */
                    Html::esc(__('Collecting reviews is turned off. Turn it on in %s.', 'rezervacie')),
                    $link
                ) . '</p>',
            ];
        }
        if ('saved' === $msg) {
            $notices[] = [
                'class' => 'notice notice-success is-dismissible',
                'html'  => '<p>' . Html::esc(__('Reply saved.', 'rezervacie')) . '</p>',
            ];
        }
        $kpis = [[
            __('Average', 'rezervacie'),
            (int) $all['n'] ? $num($all['a']) . ' ★' : '—',
            $count((int) $all['n']),
        ]];
        foreach ($repo->perWorker() as $p) {
            $kpis[] = [(string) $p['name'], $num($p['a']) . ' ★', $count((int) $p['n'])];
        }
        $filters = [];
        foreach (['' => __('All', 'rezervacie')] + $statuses as $key => $label) {
            $key       = (string) $key;
            $filters[] = [
                'label'   => $label,
                'url'     => $this->k->urls()->admin('rzv-ratings', '' !== $key ? ['status' => $key] : []),
                'current' => $status === $key,
            ];
        }
        return [
            'title'       => __('Reviews', 'rezervacie'),
            'notices'     => $notices,
            'kpis'        => $kpis,
            'description' => sprintf(
                /* translators: 1: shortcode, 2: example attributes */
                Html::esc(__('Add it to the website with the shortcode %1$s (optionally %2$s).', 'rezervacie')),
                '<code>[rezervacie_hodnotenia]</code>',
                '<code>limit="10" min="4" worker="ID"</code>'
            ),
            'filters'     => $filters,
            'columns'     => [
                __('Review', 'rezervacie'),
                __('Customer', 'rezervacie'),
                __('Visit', 'rezervacie'),
                __('Status', 'rezervacie'),
                '',
            ],
            'rows'        => array_map(fn (array $r): array => $this->row($r, $statuses), $rows),
            'empty'       => __('No reviews yet.', 'rezervacie'),
        ];
    }

    /**
     * Akcia nad hodnotením: delete alebo nový stav; neznáma akcia nič nezmení.
     */
    public function apply(int $id, string $op): void
    {
        $op = Sanitize::key($op);
        if ('delete' === $op) {
            $this->k->repo(RatingsAdminRepository::class)->delete($id);
        } elseif (isset($this->k->get(Ratings::class)->statuses()[$op])) {
            $this->k->repo(RatingsAdminRepository::class)->setStatus($id, $op);
        }
    }

    /**
     * Uloží odpoveď (očistený viacriadkový text, prázdny text odpoveď zmaže).
     */
    public function reply(int $id, string $reply): void
    {
        $this->k->repo(RatingsAdminRepository::class)->setReply($id, $this->k->get(Sanitizer::class)->textarea($reply));
    }

    /**
     * Riadok zoznamu: hviezdičky, komentár, odpoveď, bunky a akcie.
     *
     * @param array<string,mixed>  $r        Hodnotenie z RatingsAdminRepository::list.
     * @param array<string,string> $statuses Stavy hodnotení.
     * @return array<string,mixed>
     */
    private function row(array $r, array $statuses): array
    {
        $stars   = (int) $r['stars'];
        $reply   = (string) $r['reply'];
        $actions = [];
        if ('published' !== $r['status']) {
            $actions[] = ['op' => 'published', 'label' => __('Publish', 'rezervacie')];
        }
        if ('hidden' !== $r['status']) {
            $actions[] = ['op' => 'hidden', 'label' => __('Hide', 'rezervacie')];
        }
        $actions[] = [
            'op'      => 'delete',
            'label'   => __('Delete', 'rezervacie'),
            'confirm' => __('Delete this review?', 'rezervacie'),
        ];
        return [
            'id'      => (int) $r['id'],
            'stars'   => Html::esc(str_repeat('★', $stars) . str_repeat('☆', 5 - $stars)),
            'comment' => $r['comment'] ? nl2br(Html::esc((string) $r['comment'])) : null,
            'reply'   => [
                'toggle' => $r['reply'] ? __('Edit reply', 'rezervacie') : __('Reply', 'rezervacie'),
                'value'  => $reply,
                'button' => __('Save', 'rezervacie'),
                /* translators: %s: reply text */
                'shown'  => $r['reply'] ? sprintf(Html::esc(__('Reply: %s', 'rezervacie')), Html::esc($reply)) : null,
            ],
            'cells'   => [
                Html::esc(trim($r['first_name'] . ' ' . $r['last_name'])) . '<br><small>'
                    . Html::esc((string) $r['email']) . '</small>',
                Html::esc((string) $r['service_name']) . '<br><small>' . Html::esc((string) $r['worker_name']) . ' '
                    . Html::esc($r['start_at'] ? $this->k->get(Mailer::class)->date((string) $r['start_at']) : '')
                    . '</small>',
                '<span class="rzv-badge rzv-badge--r-' . Html::attr((string) $r['status']) . '">'
                    . Html::esc($statuses[$r['status']] ?? (string) $r['status']) . '</span>',
            ],
            'actions' => $actions,
        ];
    }
}
