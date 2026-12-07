<?php

/**
 * - Hodnotenia po návšteve: žiadosť e-mailom, uloženie, súhrn a stavy.
 * - Cron dokončí prebehnuté rezervácie a rozošle žiadosti o hodnotenie.
 * - Verejná stránka, shortcode a HTML hviezdičiek ostávajú vo fasáde pluginu.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\RatingRepository;
use Prenota\Core\Text\Sanitize;
use Prenota\Core\Text\Url;

use function Prenota\Core\__;

final class Ratings
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Popisy hodnôt (STATUSES) v jazyku používateľa.
     *
     * @return array<string,string>
     */
    public function statuses(): array
    {
        return [
            'pending'   => __('Awaiting approval', 'rezervacie'),
            'published' => __('Published', 'rezervacie'),
            'hidden'    => __('Hidden', 'rezervacie'),
        ];
    }

    /**
     * Vráti verejnú URL formulára hodnotenia rezervácie.
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     * @return string URL s tokenom rezervácie.
     */
    public function url(array $b): string
    {
        return Url::withQuery($this->k->urls()->home('/'), ['rzv_rate' => $b['token']]);
    }

    /**
     * Cron: dokončenie prebehnutých rezervácií a rozoslanie žiadostí o hodnotenie.
     */
    public function cron(): void
    {
        $c = $this->k->config();
        if ($c->get('auto_complete')) {
            $this->k->repo(RatingRepository::class)->completeOverdue(
                $this->k->localNow(),
                $this->k->localTime($this->k->clock()->now() - 3600)
            );
        }
        if (!$c->get('ratings_enabled')) {
            return;
        }
        $mode = $c->get('ratings_mode', 'internal');
        if ('external' === $mode && !$c->get('ratings_external_url')) {
            return;
        }
        $delay = max(0, (float) $c->get('ratings_delay_hours', 2)) * 3600;
        $ids   = $this->k->repo(RatingRepository::class)->pendingRatingRequests(
            $this->k->localTime($this->k->clock()->now() - (int) $delay),
            $this->k->localTime($this->k->clock()->now() - 7 * 86400),
            30
        );
        foreach ($ids as $id) {
            $this->k->repo(RatingRepository::class)->markRatingSent($id, 1);
            $b = $this->k->get(Booking::class)->get($id);
            if (!$b || !$b['email']) {
                continue;
            }
            // Jeden zákazník max. jedna žiadosť za 14 dní.
            $recent = $this->k->repo(RatingRepository::class)->recentRequestCount(
                (int) $b['customer_id'],
                $this->k->localTime($this->k->clock()->now() - 14 * 86400)
            );
            if ($recent) {
                continue;
            }
            $this->k->repo(RatingRepository::class)->markRatingSent($id, 2); // 2 = e-mail odoslaný.
            $this->sendRequest($b);
        }
    }

    /**
     * Odošle zákazníkovi e-mail so žiadosťou o hodnotenie (interný formulár alebo externý odkaz).
     *
     * @param array<string,mixed> $b Riadok rezervácie.
     */
    public function sendRequest(array $b): void
    {
        $c                    = $this->k->config();
        $mode                 = $c->get('ratings_mode', 'internal');
        $link                 = 'external' === $mode ? (string) $c->get('ratings_external_url') : $this->url($b);
        $mailer               = $this->k->get(Mailer::class);
        $vars                 = $mailer->vars($b);
        $vars['{hodnotenie}'] = $link;
        $vars['{platba}']     = '';
        $this->k->translator()->withLocale((string) ($b['locale'] ?? ''), fn () => $mailer->send(
            (string) $b['email'],
            strtr((string) $c->get('tpl_rating_subject'), $vars),
            strtr((string) $c->get('tpl_rating_body'), $vars)
        ));
    }

    /**
     * Nájde hodnotenie rezervácie.
     *
     * @return array<string,mixed>|null Riadok hodnotenia alebo null.
     */
    public function forBooking(int $bookingId): ?array
    {
        return $this->k->repo(RatingRepository::class)->findByBooking($bookingId);
    }

    /**
     * Uloží hodnotenie návštevy a upozorní administrátora.
     *
     * @param array<string,mixed> $b       Riadok rezervácie.
     * @param int                  $stars   Počet hviezdičiek (1-5).
     * @param string               $comment Komentár zákazníka.
     * @return array<string,mixed>|null Uložené hodnotenie.
     * @throws DomainError Ak sú vstupné údaje neplatné alebo rezervácia ešte neprebehla.
     */
    public function save(array $b, int $stars, string $comment): ?array
    {
        if ($stars < 1 || $stars > 5) {
            throw new DomainError('rzv_input', __('Please select a star rating.', 'rezervacie'));
        }
        if ($this->forBooking((int) $b['id'])) {
            throw new DomainError('rzv_input', __('You have already rated this visit. Thank you!', 'rezervacie'));
        }
        $visited = in_array($b['status'], ['completed', 'confirmed'], true)
            && $this->k->get(Format::class)->ts((string) $b['start_at']) <= $this->k->clock()->now();
        if (!$visited) {
            throw new DomainError('rzv_input', __('You can only rate after the visit.', 'rezervacie'));
        }
        $positive = $stars >= (int) $this->k->config()->get('ratings_threshold', 4);
        $this->k->repo(RatingRepository::class)->insert([
            'booking_id'  => (int) $b['id'],
            'customer_id' => (int) $b['customer_id'],
            'service_id'  => (int) $b['service_id'],
            'worker_id'   => (int) $b['worker_id'] ?: null,
            'stars'       => $stars,
            'comment'     => mb_substr(Sanitize::textarea($comment), 0, 2000),
            'status'      => $positive && $this->k->config()->get('ratings_autopublish') ? 'published' : 'pending',
            'created_at'  => $this->k->localNow(),
        ]);
        $r         = $this->forBooking((int) $b['id']);
        $starsIcon = str_repeat('★', $stars) . str_repeat('☆', 5 - $stars);
        $text      = $comment ?: __('(no comment)', 'rezervacie');
        $this->k->get(Mailer::class)->adminText(
            /* translators: 1: stars as ★/☆ characters, 2: service name. */
            sprintf(__('New rating %1$s – %2$s', 'rezervacie'), $starsIcon, $b['service_name']),
            $b['customer_name'] . ' · ' . $b['service_name'] . ' · ' . $b['worker_name']
                . "\n\n" . $text . "\n\n" . $this->k->urls()->admin('rzv-ratings')
        );
        $this->k->events()->dispatch('rezervacie_rating_saved', $r, $b);
        return $r;
    }

    /**
     * Priemer a počet zverejnených hodnotení.
     *
     * @param array{worker_id?:int,service_id?:int} $where Voliteľný filter: worker_id, service_id.
     * @return array<string,mixed> Pole s kľúčmi count (int) a avg (float).
     */
    public function summary(array $where = []): array
    {
        $r = $this->k->repo(RatingRepository::class)->summary($where) ?: ['n' => 0];
        return [
            'count' => (int) $r['n'],
            'avg'   => $r['n'] ? round((float) $r['avg'], 1) : 0.0,
        ];
    }
}
