<?php
// Expires booking requests nobody answered in time (see src/expiry.php for the rules).
//
// Live: a cPanel cron job runs this every 15 minutes:
//   */15 * * * *  /usr/local/bin/php /home/<cpanel-user>/api.wellgen-health.com/bin/expire-pending.php
//
// On your laptop, to try it:
//   C:\xampp\php\php.exe backend\bin\expire-pending.php --dry-run               list what would expire, change nothing
//   C:\xampp\php\php.exe backend\bin\expire-pending.php --older-than=1          expire requests older than 1 minute (testing)
//   C:\xampp\php\php.exe backend\bin\expire-pending.php                         normal run (PENDING_EXPIRY_HOURS from .env)

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';

$dry = in_array('--dry-run', $argv, true);
$minutes = null;
foreach ($argv as $a) {
    if (preg_match('/^--older-than=(\d+)$/', $a, $m)) {
        $minutes = (int) $m[1];
    }
}

$rows = expire_pending($minutes, $dry);
$when = date('Y-m-d H:i');
if (!$rows) {
    echo "[$when] Nothing to expire.\n";
    exit(0);
}
echo "[$when] " . ($dry ? 'Would expire' : 'Expired') . ' ' . count($rows) . " request(s):\n";
foreach ($rows as $r) {
    echo "  {$r['ref']}  ({$r['why']})\n";
}
@touch(APP_ROOT . '/storage/last-expiry-run');
