<?php

/**
 * - SQL synchronizácie s cenníkom (stĺpce cennik_ref na kategóriách, cennik_id na službách a doplnkoch).
 * - Vloženie a úprava kategórií, služieb a doplnkov pri preberaní z cenníka.
 * - Zmazanie a odpojenie záznamov, ktoré v cenníku už nie sú.
 */

declare(strict_types=1);

namespace Prenota\Core\Storage\Repository;

final class PriceListRepository extends Repository
{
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
     * Vloží doplnok a vráti jeho ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => hodnota.
     */
    public function insertAddon(array $data): int
    {
        return $this->db->insert('addons', $data);
    }

    /**
     * Upraví doplnok podľa ID.
     *
     * @param array<string,scalar|null> $data Stĺpec => nová hodnota.
     */
    public function updateAddon(int $id, array $data): void
    {
        $this->db->update('addons', $data, ['id' => $id]);
    }

    /**
     * Zmaže doplnok podľa ID.
     */
    public function deleteAddon(int $id): void
    {
        $this->db->delete('addons', ['id' => $id]);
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

    /**
     * Zmaže väzby doplnku na služby.
     */
    public function deleteServiceAddonPivotsByAddon(int $addonId): void
    {
        $this->db->delete('service_addon', ['addon_id' => $addonId]);
    }
}
