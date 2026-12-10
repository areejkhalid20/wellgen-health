<?php
// GET /api/slots.php?provider=<slug>&date=2026-12-15
//   → the free times that day: {"ok":true,"date":"2026-12-15","slots":[{"time":"09:00","label":"9:00 AM"},…]}
//
// GET /api/slots.php?provider=<slug>&from=2026-12-15&days=14
//   → which days have free times, for greying out the calendar: {"ok":true,"days":{"2026-12-15":12,"2026-12-16":0,…}}

declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

cors('GET');
require_method('GET');
expire_pending_if_due(); // frees times held by requests nobody answered (backup for the cron job)

$provider = find_provider((string) ($_GET['provider'] ?? ''));
if (!$provider) {
    json_error('That provider is not available for online booking.', 404);
}

if (isset($_GET['date'])) {
    $date = parse_date((string) $_GET['date']);
    if (!$date) {
        json_error('Please choose a valid date.');
    }
    $slots = array_map(fn ($t) => ['time' => $t, 'label' => time_label($t)], free_slots($provider, $date));
    json_out(['ok' => true, 'provider' => $provider['slug'], 'date' => $date->format('Y-m-d'), 'slots' => $slots]);
}

$from = parse_date((string) ($_GET['from'] ?? date('Y-m-d')));
if (!$from) {
    json_error('Please choose a valid start date.');
}
$days = max(1, min(62, (int) ($_GET['days'] ?? 14)));
$out = [];
for ($i = 0; $i < $days; $i++) {
    $d = $from->modify("+$i days");
    $out[$d->format('Y-m-d')] = count(free_slots($provider, $d));
}
json_out(['ok' => true, 'provider' => $provider['slug'], 'days' => $out]);
