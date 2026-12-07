<?php

/**
 * - Ukážkové dáta pre vývojového hostiteľa admin-ui: dvaja pracovníci, tri služby, doplnok, zákazníci a rezervácie.
 * - Rezervácie sú v aktuálnom týždni, aby ich kalendár hneď ukázal.
 */

declare(strict_types=1);

use Prenota\Core\Kernel;

function prenota_dev_seed(Kernel $k): void
{
    $db  = $k->db();
    $now = $k->localNow();
    $w1  = $db->insert('workers', ['name' => 'Anna', 'color' => '#c2185b', 'active' => 1, 'priority' => 2]);
    $w2  = $db->insert('workers', ['name' => 'Boris', 'color' => '#1565c0', 'active' => 1, 'priority' => 1]);
    $s1  = $db->insert('services', ['name' => 'Haircut', 'duration' => 60, 'price' => 30, 'deposit' => 0]);
    $s2  = $db->insert('services', ['name' => 'Colouring', 'duration' => 120, 'price' => 80, 'deposit' => 20]);
    $s3  = $db->insert('services', ['name' => 'Beard trim', 'duration' => 30, 'price' => 15, 'deposit' => 0]);
    foreach ([[$s1, $w1], [$s1, $w2], [$s2, $w1], [$s3, $w2]] as [$s, $w]) {
        $db->insert('service_worker', ['service_id' => $s, 'worker_id' => $w]);
    }
    $a = $db->insert('addons', ['name' => 'Head massage', 'price' => 10, 'duration' => 15, 'active' => 1, 'applies' => 'all']);
    $c1 = $db->insert('customers', ['first_name' => 'Eva', 'last_name' => 'Demo', 'email' => 'eva@example.test',
        'phone' => '+421900000001', 'created_at' => $now]);
    $c2 = $db->insert('customers', ['first_name' => 'Jan', 'last_name' => 'Demo', 'email' => 'jan@example.test',
        'phone' => '+421900000002', 'created_at' => $now]);
    $monday = new \DateTimeImmutable('monday this week', $k->clock()->timezone());
    $rows   = [
        [0, '09:00', 60, $s1, $w1, $c1, 'confirmed', 30],
        [0, '11:00', 120, $s2, $w1, $c2, 'pending', 80],
        [1, '10:00', 30, $s3, $w2, $c1, 'confirmed', 15],
        [2, '14:00', 60, $s1, $w2, $c2, 'awaiting_payment', 30],
        [3, '09:30', 60, $s1, $w1, $c1, 'completed', 30],
    ];
    foreach ($rows as $i => [$day, $time, $min, $s, $w, $c, $status, $price]) {
        $start = $monday->modify("+$day days $time");
        $db->insert('bookings', [
            'token'       => bin2hex(random_bytes(16)),
            'customer_id' => $c,
            'service_id'  => $s,
            'worker_id'   => $w,
            'start_at'    => $start->format('Y-m-d H:i:s'),
            'end_at'      => $start->modify("+$min minutes")->format('Y-m-d H:i:s'),
            'status'      => $status,
            'price'       => $price,
            'created_at'  => $now,
            'updated_at'  => $now,
        ]);
    }
    $db->insert('service_addon', ['service_id' => $s1, 'addon_id' => $a]);
}
