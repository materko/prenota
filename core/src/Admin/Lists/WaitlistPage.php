<?php

/**
 * - Čakacia listina (náhradníci) v administrácii: záznamy od dňa pred týždňom.
 * - Robí to isté ako Bookings::render_waitlist pluginu, výsledok však vracia ako dáta pre admin-ui.
 * - Bunky riadka sú HTML s escapovanými hodnotami.
 * - Vypnutá čakacia listina pridá upozornenie s odkazom na nastavenia.
 * - Zmazanie neznámeho záznamu nič nezmení a nehlási chybu.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Lists;

use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Mailer;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\AdminRepository;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;
use function Prenota\Core\_x;

final class WaitlistPage
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Dáta stránky: nadpis, upozornenie, stĺpce, riadky a text prázdneho zoznamu.
     *
     * @return array<string,mixed>
     */
    public function data(): array
    {
        $since  = (new \DateTimeImmutable($this->k->localNow()))->modify('-7 days')->format('Y-m-d');
        $labels = [
            'waiting'  => __('Waiting', 'rezervacie'),
            'notified' => __('Notified', 'rezervacie'),
            'expired'  => _x('Expired', 'waitlist status', 'rezervacie'),
            'booked'   => __('Booked', 'rezervacie'),
        ];
        $notice = null;
        if (!$this->k->config()->get('waitlist')) {
            $link   = '<a href="' . Html::url($this->k->urls()->admin('rzv-settings', ['tab' => 'booking'])) . '">'
                . Html::esc(_x('Settings', 'settings link', 'rezervacie')) . '</a>';
            $notice = [
                'class' => 'notice notice-warning',
                'html'  => '<p>' . sprintf(
                    /* translators: %s: link to the Settings page */
                    Html::esc(__('The waitlist is turned off. Turn it on in %s.', 'rezervacie')),
                    $link
                ) . '</p>',
            ];
        }
        $fmt  = $this->k->get(Format::class);
        $mail = $this->k->get(Mailer::class);
        $rows = [];
        foreach ($this->k->repo(AdminRepository::class)->waitlistSince($since) as $r) {
            $rows[] = [
                'id'     => (int) $r['id'],
                'cells'  => [
                    Html::esc($fmt->date('D j. n. Y', $fmt->ts($r['date'] . ' 12:00:00'))),
                    Html::esc((string) $r['service_name']),
                    Html::esc((string) ($r['worker_name'] ?: __('anyone', 'rezervacie'))),
                    Html::esc(trim($r['first_name'] . ' ' . $r['last_name'])),
                    Html::esc((string) $r['email']) . '<br>' . Html::esc((string) $r['phone']),
                    Html::esc((string) ($labels[$r['status']] ?? $r['status'])),
                    Html::esc($mail->date((string) $r['created_at'])),
                ],
                'delete' => __('Delete', 'rezervacie'),
            ];
        }
        return [
            'title'   => __('Waitlist (substitutes)', 'rezervacie'),
            'notice'  => $notice,
            'columns' => [
                __('Day', 'rezervacie'),
                __('Service', 'rezervacie'),
                __('Staff member', 'rezervacie'),
                __('Customer', 'rezervacie'),
                __('Contact', 'rezervacie'),
                __('Status', 'rezervacie'),
                __('Signed up', 'rezervacie'),
                '',
            ],
            'rows'    => $rows,
            'empty'   => __('No one is waiting.', 'rezervacie'),
        ];
    }

    /**
     * Zmaže záznam čakacej listiny (neznáme ID nič nezmení).
     */
    public function delete(int $id): void
    {
        $this->k->repo(AdminRepository::class)->deleteWaitlistEntry($id);
    }
}
