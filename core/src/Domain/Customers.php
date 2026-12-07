<?php

/**
 * - Zákazníci: overenie vstupu, vyhľadanie, uloženie a štatistiky.
 * - Verejný formulár vyžaduje krstné meno, priezvisko, platný e-mail a prípadne telefón.
 * - Administrátor smie zadať jestvujúce ID zákazníka alebo zapísať len krstné meno.
 */

declare(strict_types=1);

namespace Prenota\Core\Domain;

use Prenota\Core\DomainError;
use Prenota\Core\Kernel;
use Prenota\Core\Storage\Repository\CustomerRepository;
use Prenota\Core\Storage\Repository\Tables;
use Prenota\Core\Text\Sanitize;

use function Prenota\Core\__;

final class Customers
{
    public function __construct(private Kernel $k)
    {
    }

    /**
     * Overí údaje zákazníka. Administrátor môže zadať existujúce customer_id.
     *
     * @param array<string,mixed> $d Vstupné údaje (first_name, last_name, email, phone, marketing, customer_id).
     * @return array<string,mixed> Vyčistené údaje zákazníka (s „id“, ak už existuje).
     * @throws DomainError Ak sú údaje neplatné alebo zadaný zákazník neexistuje.
     */
    public function validate(array $d, bool $admin): array
    {
        if ($admin && !empty($d['customer_id'])) {
            $c = $this->k->repo(Tables::class)->row('customers', (int) $d['customer_id']);
            if (!$c) {
                throw new DomainError('rzv_input', __('Customer does not exist.', 'rezervacie'));
            }
            return $c;
        }
        $c = [
            'first_name' => Sanitize::text((string) ($d['first_name'] ?? '')),
            'last_name'  => Sanitize::text((string) ($d['last_name'] ?? '')),
            'email'      => Sanitize::email((string) ($d['email'] ?? '')),
            'phone'      => $this->phone((string) ($d['phone'] ?? '')),
            'marketing'  => !empty($d['marketing']) ? 1 : 0,
        ];
        if ('' === $c['first_name'] || ('' === $c['last_name'] && !$admin)) {
            throw new DomainError('rzv_input', __('Enter your first and last name.', 'rezervacie'));
        }
        if (!$admin) {
            if (!Sanitize::isEmail($c['email'])) {
                throw new DomainError('rzv_input', __('Enter a valid email address.', 'rezervacie'));
            }
            if (
                $this->k->config()->get('require_phone')
                && strlen((string) preg_replace('/\D/', '', $c['phone'])) < 9
            ) {
                throw new DomainError('rzv_input', __('Enter a valid phone number.', 'rezervacie'));
            }
        }
        $existing = $this->find($c['email'], $c['phone']);
        if ($existing) {
            $c['id']      = (int) $existing['id'];
            $c['blocked'] = (int) $existing['blocked'];
        }
        return $c;
    }

    /**
     * Nájde zákazníka podľa e-mailu, a ak e-mail chýba, podľa telefónu.
     *
     * @return array<string,mixed>|null Riadok zákazníka alebo null.
     */
    public function find(string $email, string $phone): ?array
    {
        return $this->k->repo(CustomerRepository::class)->find($email, $phone);
    }

    /**
     * Vloží alebo aktualizuje zákazníka, vráti ID.
     *
     * @param array<string,mixed> $c Údaje zákazníka (výstup validate()).
     */
    public function upsert(array $c): int
    {
        $data   = array_intersect_key($c, array_flip(['first_name', 'last_name', 'email', 'phone']));
        $repo   = $this->k->repo(CustomerRepository::class);
        // Jazyk e-mailov: pri rezervácii jazyk formulára zákazníka, pri zápise v administrácii jazyk webu
        // (len pri novom zákazníkovi).
        $public = !$this->k->actor()->isManager() && !$this->k->actor()->isWorker();
        if ($public) {
            $data['locale'] = $this->k->translator()->locale();
        }
        if (!empty($c['id'])) {
            $data = array_filter($data, fn ($v) => '' !== $v);
            if (!empty($c['marketing'])) {
                $data['marketing'] = 1;
                // Dátum udelenia súhlasu sa zapíše len pri prvom udelení.
                $repo->markMarketingConsent((int) $c['id'], $this->k->localNow());
            }
            if ($data) {
                $repo->update((int) $c['id'], $data);
            }
            return (int) $c['id'];
        }
        $data['locale']   ??= $this->k->translator()->siteLocale();
        $data['marketing']  = (int) ($c['marketing'] ?? 0);
        $data['created_at'] = $this->k->localNow();
        if ($data['marketing']) {
            $data['marketing_at'] = $this->k->localNow();
        }
        if ($this->k->actor()->userId() > 0 && !$this->k->actor()->isManager()) {
            $data['user_id'] = $this->k->actor()->userId();
        }
        return $repo->insert($data);
    }

    /**
     * Normalizuje telefónne číslo na medzinárodný formát (slovenské 0xxx → +421xxx).
     */
    public function phone(string $p): string
    {
        $p = (string) preg_replace('/[^\d+]/', '', $p);
        if (str_starts_with($p, '00')) {
            $p = '+' . substr($p, 2);
        } elseif (str_starts_with($p, '0') && 10 === strlen($p)) {
            $p = '+421' . substr($p, 1);
        }
        return $p;
    }

    /**
     * Štatistiky zákazníka: počet rezervácií podľa stavu, tržby a posledná návšteva.
     *
     * @return array<string,mixed> Riadok so súčtami (total, completed, no_show, cancelled, revenue, last_visit).
     */
    public function stats(int $id): array
    {
        return $this->k->repo(CustomerRepository::class)->stats($id);
    }
}
