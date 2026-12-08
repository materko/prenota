<?php

/**
 * - Formát dátumu a čísla v jazyku textov jadra bez WordPressu a bez rozšírenia intl (Grav, app).
 * - Mená dní a mesiacov (l, D, F, M) preloží Translator z textov domény rezervacie.
 * - Texty sú v POT z administrácie a z formulára: „Monday“, „Mon“ s kontextom „weekday abbreviation“.
 * - Mesiace sú texty „January“ až „December“ s kontextom „month name“.
 * - Číslo: angličtina má desatinnú bodku a čiarku medzi tisícami, ostatné jazyky desatinnú čiarku a pevnú medzeru.
 */

declare(strict_types=1);

namespace Prenota\Core\Support;

use Prenota\Core\Port\Clock;
use Prenota\Core\Port\Formatter;
use Prenota\Core\Port\Translator;

final class TranslatedFormatter implements Formatter
{
    private const DAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];
    private const DAYS_SHORT = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
    private const MONTHS = [
        'January', 'February', 'March', 'April', 'May', 'June',
        'July', 'August', 'September', 'October', 'November', 'December',
    ];

    public function __construct(private Clock $clock, private Translator $translator)
    {
    }

    public function date(string $format, int $timestamp): string
    {
        $dt  = (new \DateTimeImmutable('@' . $timestamp))->setTimezone($this->clock->timezone());
        $out = '';
        $len = strlen($format);
        for ($i = 0; $i < $len; $i++) {
            $c = $format[$i];
            if ('\\' === $c && $i + 1 < $len) {
                $out .= '\\' . $format[++$i];
                continue;
            }
            $name = $this->name($c, $dt);
            $out .= null === $name ? $c : $this->escape($name);
        }
        return $dt->format($out);
    }

    public function number(float $value, int $decimals = 0): string
    {
        if (str_starts_with($this->translator->locale(), 'en')) {
            return number_format($value, $decimals, '.', ',');
        }
        return number_format($value, $decimals, ',', "\u{a0}");
    }

    /**
     * Preložené meno dňa alebo mesiaca pre znak formátu, inak null.
     */
    private function name(string $c, \DateTimeImmutable $dt): ?string
    {
        $day   = (int) $dt->format('N') - 1;
        $month = (int) $dt->format('n') - 1;
        switch ($c) {
            case 'l':
                return $this->translator->translate(self::DAYS[$day]);
            case 'D':
                return $this->translator->translate(self::DAYS_SHORT[$day], 'weekday abbreviation');
            case 'F':
                return $this->translator->translate(self::MONTHS[$month], 'month name');
            case 'M':
                return mb_substr($this->translator->translate(self::MONTHS[$month], 'month name'), 0, 3);
            default:
                return null;
        }
    }

    /**
     * Text ako doslovná časť formátu date().
     */
    private function escape(string $text): string
    {
        $out = '';
        foreach (mb_str_split($text) as $ch) {
            $out .= '\\' . $ch;
        }
        return $out;
    }
}
