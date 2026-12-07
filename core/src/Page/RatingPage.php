<?php

/**
 * - Verejná stránka hodnotenia (formulár aj uloženie), zoznam zverejnených hodnotení a HTML hviezdičiek.
 * - Stránka: GET zobrazí formulár, POST uloží hodnotenie; chýbajúci alebo neplatný token vráti null (WP pokračuje).
 * - Zoznam a hviezdičky volá fasáda shortcodu bez atribútov shortcodu a bez vkladania štýlu (to ostáva vo WordPresse).
 */

declare(strict_types=1);

namespace Prenota\Core\Page;

use Prenota\Core\Api\Request;
use Prenota\Core\Api\Response;
use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Format;
use Prenota\Core\Domain\Ratings;
use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\RatingRepository;
use Prenota\Core\Text\Html;

use function Prenota\Core\__;
use function Prenota\Core\_n;
use function Prenota\Core\_x;

final class RatingPage
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Verejná stránka hodnotenia (?rzv_rate=token): formulár a uloženie.
     *
     * @return Response|null Celá stránka, alebo null bez tokenu alebo pri neexistujúcej rezervácii.
     */
    public function render(Request $r): ?Response
    {
        $token = (string) $r->param('rzv_rate');
        if ('' === $token) {
            return null;
        }
        $b = $this->k->get(Booking::class)->byToken($token);
        if (!$b) {
            return null;
        }
        $ratings = $this->k->get(Ratings::class);
        $done    = $ratings->forBooking((int) $b['id']);
        $msg     = '';
        $err     = '';
        if ('POST' === $r->method() && !$done) {
            try {
                $done = $ratings->save($b, (int) $r->param('stars'), (string) $r->param('comment'));
                $msg  = __('Thank you for your rating!', 'rezervacie');
            } catch (DomainError $e) {
                $err = $e->getMessage();
            }
        }
        $s   = $this->k->config()->all();
        $ext = $s['ratings_external_url'] && in_array($s['ratings_mode'], ['both', 'external'], true)
            && $done && (int) $done['stars'] >= (int) $s['ratings_threshold'];
        $fmt = $this->k->get(Format::class);

        $h  = '<!doctype html>' . "\n";
        $h .= '<html lang="' . Html::attr(str_replace('_', '-', $this->k->translator()->locale()))
            . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . "\n";
        /* translators: %s: business name. */
        $h .= "\t\t" . '<title>' . Html::esc(sprintf(__('Rating – %s', 'rezervacie'), $s['business_name']))
            . '</title>' . "\n";
        $h .= '<style>' . "\n";
        $h .= ':root{--c:' . Html::attr((string) $s['color_primary']) . '}' . "\n";
        $h .= '*{box-sizing:border-box}body{margin:0;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;'
            . 'background:#f5f5f5;color:#222;padding:32px 16px}' . "\n";
        $h .= '.box{max-width:520px;margin:0 auto;background:#fff;border-radius:14px;padding:28px 24px;'
            . 'box-shadow:0 6px 24px rgba(0,0,0,.08);text-align:center}' . "\n";
        $h .= 'h1{font-size:22px;margin:0 0 6px}p{color:#555}' . "\n";
        $h .= '.stars{display:flex;flex-direction:row-reverse;justify-content:center;gap:6px;margin:18px 0}' . "\n";
        $h .= '.stars input{position:absolute;opacity:0;width:1px;height:1px}' . "\n";
        $h .= '.stars label{font-size:44px;line-height:1;color:#d0d0d0;cursor:pointer;transition:transform .1s}' . "\n";
        $h .= '.stars label:hover,.stars label:hover~label,.stars input:checked~label{color:#f5a623}' . "\n";
        $h .= '.stars input:focus-visible+label{outline:2px solid var(--c);border-radius:4px}' . "\n";
        $h .= 'textarea{width:100%;min-height:110px;font:inherit;font-size:16px;padding:10px 12px;'
            . 'border:1px solid #ddd;border-radius:8px}' . "\n";
        $h .= '.btn{display:inline-block;margin-top:14px;padding:12px 22px;border-radius:8px;border:0;'
            . 'background:var(--c);color:#fff;font-size:16px;cursor:pointer;text-decoration:none}' . "\n";
        $h .= '.err{background:#fdecea;color:#b71c1c;padding:10px;border-radius:8px}.ok{font-size:40px}' . "\n";
        $h .= '.given{font-size:30px;color:#f5a623;letter-spacing:4px}' . "\n";
        $h .= '</style></head><body><div class="box">' . "\n";
        $h .= '<h1>' . Html::esc((string) $s['business_name']) . '</h1>' . "\n";
        $h .= '<p>' . Html::esc(
            $b['service_name'] . ' · '
            . $fmt->date(_x('n/j/Y', 'date format', 'rezervacie'), $fmt->ts((string) $b['start_at']))
            . ($b['worker_name'] ? ' · ' . $b['worker_name'] : '')
        ) . '</p>' . "\n";
        $h .= "\t\t";
        if ($done) {
            $h .= "\t" . '<div class="ok">✓</div>' . "\n";
            $h .= "\t" . '<p><strong>'
                . Html::esc($msg ?: __('You have already rated this visit. Thank you!', 'rezervacie'))
                . '</strong></p>' . "\n";
            $h .= "\t" . '<div class="given">'
                . Html::esc(str_repeat('★', (int) $done['stars']) . str_repeat('☆', 5 - (int) $done['stars']))
                . '</div>' . "\n";
            $h .= "\t\t\t";
            if ($ext) {
                $reviewText = __('Would you also help us with a public review? We really appreciate it.', 'rezervacie');
                $h         .= "\t" . '<p>' . Html::esc($reviewText) . '</p>' . "\n";
                /* translators: %s: name of the external review site. */
                $h .= "\t\t\t\t\t" . '<a class="btn" href="' . Html::url((string) $s['ratings_external_url'])
                    . '" rel="noopener" target="_blank">'
                    . Html::esc(sprintf(__('Rate us on %s', 'rezervacie'), $s['ratings_external_name']))
                    . '</a>' . "\n";
                $h .= "\t";
            }
            $h .= "\t" . '<p><a href="' . Html::url($this->k->urls()->booking()) . '">'
                . Html::esc(__('New booking', 'rezervacie')) . '</a></p>' . "\n";
            $h .= "\t\t";
        } else {
            $h .= "\t" . '<p>' . Html::esc(__('How satisfied were you?', 'rezervacie')) . '</p>' . "\n";
            $h .= "\t\t\t";
            if ($err) {
                $h .= "\t\t\t\t" . '<div class="err">' . Html::esc($err) . '</div>';
            }
            $h .= "\t" . '<form method="post">' . "\n";
            $h .= "\t" . '<div class="stars" role="radiogroup" aria-label="'
                . Html::attr(__('Number of stars', 'rezervacie')) . '">' . "\n";
            $h .= "\t\t\t\t";
            for ($i = 5; $i >= 1; $i--) {
                $h .= "\t\t" . '<input type="radio" id="s' . $i . '" name="stars" value="' . $i . '" required>' . "\n";
                /* translators: %d: number of stars (1-5). */
                $h .= "\t\t\t\t\t\t\t" . '<label for="s' . $i . '" title="'
                    . Html::attr(sprintf(__('%d out of 5', 'rezervacie'), $i)) . '">★</label>' . "\n";
                $h .= "\t\t";
            }
            $h .= "\t" . '</div>' . "\n";
            $h .= "\t" . '<textarea name="comment" maxlength="2000" placeholder="'
                . Html::attr(__('What did you like, what could we improve? (optional)', 'rezervacie'))
                . '"></textarea>' . "\n";
            $h .= "\t" . '<button class="btn" type="submit">' . Html::esc(__('Submit rating', 'rezervacie'))
                . '</button>' . "\n";
            $h .= "\t" . '</form>' . "\n";
            $h .= "\t\t";
        }
        $h .= '</div></body></html>' . "\n";
        $h .= "\t\t";

        return Response::page($h, 'text/html; charset=utf-8', 200, ['X-Robots-Tag' => 'noindex']);
    }

    /**
     * Zoznam zverejnených hodnotení (bez atribútov shortcodu a bez vkladania štýlu – ostávajú vo fasáde).
     */
    public function list(int $limit, int $min, int $workerId, int $serviceId): string
    {
        $filters = ['worker_id' => $workerId, 'service_id' => $serviceId];
        $rows    = $this->k->repo(RatingRepository::class)
            ->publishedList($min, $filters, max(1, min(100, $limit)));
        $sum     = $this->k->get(Ratings::class)->summary($filters);
        if (!$sum['count']) {
            return '';
        }
        $fmt   = $this->k->get(Format::class);
        $color = Html::attr((string) $this->k->config()->get('color_primary'));
        $h   = '<div class="rzv-ratings" style="--rzv-primary:' . $color . '">';
        $h  .= '<div class="rzv-ratings__sum"><span class="rzv-ratings__avg">'
            . Html::esc($this->k->formatter()->number((float) $sum['avg'], 1)) . '</span> '
            . $this->stars((int) round($sum['avg'])) . ' <span class="rzv-muted">('
            /* translators: %d: number of reviews. */
            . Html::esc(sprintf(_n('%d review', '%d reviews', $sum['count'], 'rezervacie'), $sum['count']))
            . ')</span></div>';
        foreach ($rows as $r) {
            $name = trim(
                $r['first_name'] . ' ' . mb_substr((string) $r['last_name'], 0, 1) . ($r['last_name'] ? '.' : '')
            );
            $created = $fmt->date(_x('n/j/Y', 'date format', 'rezervacie'), $fmt->ts((string) $r['created_at']));
            $h      .= '<div class="rzv-rating">' . $this->stars((int) $r['stars'])
                . ($r['comment'] ? '<p>' . nl2br(Html::esc($r['comment'])) . '</p>' : '')
                . '<small class="rzv-muted">' . Html::esc($name . ' · ' . $r['service_name'] . ' · ' . $created)
                . '</small>'
                . ($r['reply']
                    ? '<div class="rzv-rating__reply"><strong>'
                        . Html::esc((string) $this->k->config()->get('business_name'))
                        . ':</strong> ' . nl2br(Html::esc($r['reply'])) . '</div>'
                    : '')
                . '</div>';
        }
        // Štruktúrované dáta pre vyhľadávače.
        $ld = [
            '@context'        => 'https://schema.org',
            '@type'           => 'LocalBusiness',
            'name'            => $this->k->config()->get('business_name'),
            'aggregateRating' => [
                '@type'       => 'AggregateRating',
                'ratingValue' => $sum['avg'],
                'reviewCount' => $sum['count'],
                'bestRating'  => 5,
            ],
        ];
        $h .= '<script type="application/ld+json">' . json_encode($ld) . '</script>';
        return $h . '</div>';
    }

    /**
     * HTML hviezdičiek (plné a vyblednuté).
     *
     * @param int $n Počet plných hviezdičiek (0–5).
     */
    public function stars(int $n): string
    {
        // translators: %d: number of stars (0-5).
        return '<span class="rzv-stars" aria-label="' . Html::attr(sprintf(__('%d out of 5', 'rezervacie'), $n)) . '">'
            . str_repeat('★', $n) . '<span class="rzv-stars__off">' . str_repeat('★', 5 - $n) . '</span></span>';
    }
}
