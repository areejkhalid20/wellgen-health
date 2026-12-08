<?php
// GET /api/providers.php
// The clinics and the providers patients can book with, for the booking form's lists.

declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

cors('GET');
require_method('GET');

$rows = db()->query(
    'SELECT c.slug AS clinic, c.name AS clinic_name, p.slug, p.name, p.credentials
       FROM clinics c JOIN providers p ON p.clinic_id = c.id
      WHERE c.active = 1 AND p.active = 1 AND p.accepts_bookings = 1
      ORDER BY c.id, p.id'
)->fetchAll();

$clinics = [];
foreach ($rows as $r) {
    $clinics[$r['clinic']] ??= ['slug' => $r['clinic'], 'name' => $r['clinic_name'], 'providers' => []];
    $clinics[$r['clinic']]['providers'][] = ['slug' => $r['slug'], 'name' => $r['name'], 'credentials' => $r['credentials']];
}
header('Cache-Control: public, max-age=300');
json_out(['ok' => true, 'clinics' => array_values($clinics)]);
