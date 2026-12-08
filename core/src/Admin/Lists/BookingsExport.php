<?php

/**
 * - Export rezervácií alebo zákazníkov do CSV s oddeľovačom bodkočiarka a znakmi BOM na začiatku.
 * - Rezervácie sa exportujú podľa rovnakých filtrov ako zoznam, bez stránkovania.
 * - Neznáma hodnota what exportuje rezervácie a v názve súboru ostane očistená hodnota what.
 * - Výsledok je názov súboru, typ obsahu a obsah; hlavičky HTTP pošle vrstva alebo admin-ui.
 */

declare(strict_types=1);

namespace Prenota\Core\Admin\Lists;

use Prenota\Core\Domain\Booking;
use Prenota\Core\Domain\Tags;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class BookingsExport
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * CSV pre parametre požiadavky: what (bookings alebo customers) a filtre zoznamu rezervácií.
     *
     * @param array<string,mixed> $in Parametre požiadavky.
     * @return array{filename:string,content_type:string,csv:string}
     */
    public function csv(array $in): array
    {
        $what = isset($in['what']) && is_scalar($in['what']) ? Sanitize::key((string) $in['what']) : 'bookings';
        $out  = fopen('php://temp', 'r+');
        if (false === $out) {
            throw new \RuntimeException('php://temp');
        }
        fwrite($out, "\xEF\xBB\xBF");
        if ('customers' === $what) {
            $this->customers($out);
        } else {
            $this->bookings($out, $this->k->get(BookingsPage::class)->filters($in));
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return [
            'filename'     => 'rezervacie-' . $what . '-' . $this->k->localNow('Y-m-d') . '.csv',
            'content_type' => 'text/csv; charset=utf-8',
            'csv'          => $csv,
        ];
    }

    /**
     * Riadky zákazníkov so štítkami a súhlasom s marketingom.
     *
     * @param resource $out Výstupný prúd.
     */
    private function customers($out): void
    {
        fputcsv($out, [
            __('ID', 'rezervacie'),
            __('First name', 'rezervacie'),
            __('Last name', 'rezervacie'),
            __('Email', 'rezervacie'),
            __('Phone', 'rezervacie'),
            __('Tags', 'rezervacie'),
            __('Marketing', 'rezervacie'),
            __('Created', 'rezervacie'),
        ], ';', '"', '\\');
        $tags = $this->k->get(Tags::class);
        foreach ($this->k->repo(Tables::class)->all('customers', '1=1', 'id ASC') as $c) {
            fputcsv($out, [
                $c['id'],
                $c['first_name'],
                $c['last_name'],
                $c['email'],
                $c['phone'],
                implode(', ', array_column($tags->forCustomer((int) $c['id']), 'name')),
                $c['marketing'] ? __('yes', 'rezervacie') : __('no', 'rezervacie'),
                $c['created_at'],
            ], ';', '"', '\\');
        }
    }

    /**
     * Riadky rezervácií podľa filtrov.
     *
     * @param resource                 $out Výstupný prúd.
     * @param array<string,string|int> $f   Filtre zoznamu.
     */
    private function bookings($out, array $f): void
    {
        fputcsv($out, [
            __('ID', 'rezervacie'),
            __('Start', 'rezervacie'),
            __('End', 'rezervacie'),
            __('Service', 'rezervacie'),
            __('Add-ons', 'rezervacie'),
            __('Staff member', 'rezervacie'),
            __('Customer', 'rezervacie'),
            __('Email', 'rezervacie'),
            __('Phone', 'rezervacie'),
            __('Status', 'rezervacie'),
            __('Price', 'rezervacie'),
            __('Discount', 'rezervacie'),
            __('Paid', 'rezervacie'),
            __('Note', 'rezervacie'),
            __('Answers', 'rezervacie'),
            __('Source', 'rezervacie'),
            __('Created', 'rezervacie'),
        ], ';', '"', '\\');
        $money = fn (mixed $v): string => number_format((float) $v, 2, ',', '');
        foreach ($this->k->get(Booking::class)->query($f) as $b) {
            fputcsv($out, [
                $b['id'],
                $b['start_at'],
                $b['end_at'],
                $b['service_name'],
                implode(', ', array_column((array) $b['addons_list'], 'name')),
                $b['worker_name'],
                $b['customer_name'],
                $b['email'],
                $b['phone'],
                $b['status_label'],
                $money($b['price']),
                $money($b['discount']),
                $money($b['paid']),
                $b['note'],
                implode(' | ', array_map(
                    fn (array $a): string => $a['label'] . ': ' . $a['value'],
                    (array) $b['answers_list']
                )),
                $b['source'],
                $b['created_at'],
            ], ';', '"', '\\');
        }
    }
}
