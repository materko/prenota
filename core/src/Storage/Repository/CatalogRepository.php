<?php

/**
 * - SQL stromu kategórií a služieb (editor „Služby a kategórie“).
 * - Kategórie a služby: vloženie, úprava, zmazanie.
 * - Počet rezervácií služby a zmazanie jej väzieb (pracovníci, doplnky, zdroje, otázky).
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class CatalogRepository extends Repository
{
    /**
     * ID všetkých kategórií.
     *
     * @return list<int>
     */
    public function categoryIds(): array
    {
        return array_map('intval', $this->db->column('SELECT id FROM ' . $this->t('categories')));
    }

    /**
     * Vloží kategóriu a vráti jej ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insertCategory(array $data): int
    {
        return $this->db->insert('categories', $data);
    }

    /**
     * Upraví kategóriu podľa ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => nová hodnota.
     */
    public function updateCategory(int $id, array $data): void
    {
        $this->db->update('categories', $data, ['id' => $id]);
    }

    /**
     * Zmaže kategóriu podľa ID.
     */
    public function deleteCategory(int $id): void
    {
        $this->db->delete('categories', ['id' => $id]);
    }

    /**
     * Vloží službu a vráti jej ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insertService(array $data): int
    {
        return $this->db->insert('services', $data);
    }

    /**
     * Upraví službu podľa ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => nová hodnota.
     */
    public function updateService(int $id, array $data): void
    {
        $this->db->update('services', $data, ['id' => $id]);
    }

    /**
     * Zmaže službu podľa ID.
     */
    public function deleteService(int $id): void
    {
        $this->db->delete('services', ['id' => $id]);
    }

    /**
     * Počet rezervácií danej služby (bez ohľadu na stav).
     */
    public function countBookingsForService(int $serviceId): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM ' . $this->t('bookings') . ' WHERE service_id = ?',
            [$serviceId]
        );
    }

    /**
     * Zmaže väzby služby na pracovníkov, doplnky, zdroje a otázky.
     */
    public function deleteServicePivots(int $serviceId): void
    {
        foreach (['service_worker', 'service_addon', 'service_resource', 'service_field'] as $table) {
            $this->db->delete($table, ['service_id' => $serviceId]);
        }
    }
}
