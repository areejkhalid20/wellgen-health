<?php
// Setup check: open http://wellgen-api.test/health.php
// Shows whether PHP can reach the database and how much starting data is there. Contains no patient data.

declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

header('Content-Type: application/json');
header('Cache-Control: no-store');

$out = ['php' => PHP_VERSION, 'database' => 'not connected'];
try {
    $pdo = db();
    $out['database'] = 'connected';
    $out['server'] = $pdo->query('SELECT VERSION()')->fetchColumn();
    foreach (['clinics', 'providers', 'working_hours', 'bookings', 'leads', 'admin_users'] as $t) {
        $out['rows'][$t] = (int) $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    }
    $out['ok'] = $out['rows']['clinics'] === 6 && $out['rows']['providers'] > 0;
} catch (Throwable $e) {
    http_response_code(500);
    $out['ok'] = false;
    $out['error'] = $e->getMessage();
}
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
