<?php
// Auto-expiry of booking requests nobody answered.
//
// A pending request expires when EITHER:
//   - it's older than PENDING_EXPIRY_HOURS (24 by default) and still not confirmed or declined, OR
//   - its appointment time has already passed (it can't be confirmed any more).
// Expiring sets the status to "expired", which frees the time for other patients, records it in the history,
// and emails the patient "Your request has expired, please choose a new time".
//
// How it runs:
//   - Live: a cPanel cron job runs bin/expire-pending.php every 15 minutes.
//   - Also as a backup (and on your laptop, where there's no cron): the free-times API and the admin panel
//     run it at most once every 5 minutes, so expired requests never block times for long.

declare(strict_types=1);

/**
 * Expires overdue pending requests. Returns the bookings it expired ([id, ref, reason]).
 * $olderThanMinutes overrides the setting (used for testing). $dryRun lists them without changing anything.
 */
function expire_pending(?int $olderThanMinutes = null, bool $dryRun = false): array
{
    $pdo = db();
    $minutes = $olderThanMinutes ?? max(1, (int) env('PENDING_EXPIRY_HOURS', '24')) * 60;

    // Only one run at a time (cron and a page visit could start together)
    if (!$dryRun && (int) $pdo->query("SELECT GET_LOCK('wellgen_expiry', 0)")->fetchColumn() !== 1) {
        return [];
    }
    try {
        $st = $pdo->prepare(
            "SELECT id, ref,
                    CASE WHEN TIMESTAMP(appt_date, appt_time) <= NOW() THEN 'appointment time passed' ELSE 'not answered in time' END AS why
               FROM bookings
              WHERE status = 'pending'
                AND (created_at <= NOW() - INTERVAL ? MINUTE OR TIMESTAMP(appt_date, appt_time) <= NOW())
              ORDER BY created_at
              LIMIT 200"
        );
        $st->execute([$minutes]);
        $due = $st->fetchAll();
        if ($dryRun) {
            return $due;
        }

        $done = [];
        $update = $pdo->prepare("UPDATE bookings SET status = 'expired' WHERE id = ? AND status = 'pending'");
        foreach ($due as $b) {
            $update->execute([$b['id']]);
            if ($update->rowCount() === 0) {
                continue; // someone confirmed or declined it a moment ago
            }
            log_activity_system('booking', (int) $b['id'], 'expired', ucfirst($b['why']));
            $vars = booking_email_vars((int) $b['id']);
            send_template('booking_expired', $vars['email'], $vars, ['booking_id' => (int) $b['id']]);
            $done[] = $b;
        }
        return $done;
    } finally {
        if (!$dryRun) {
            $pdo->query("SELECT RELEASE_LOCK('wellgen_expiry')");
        }
    }
}

/** Runs expire_pending() if it hasn't run in the last 5 minutes. Cheap: one small file check. Never throws. */
function expire_pending_if_due(): void
{
    $stamp = APP_ROOT . '/storage/last-expiry-run';
    if (is_file($stamp) && filemtime($stamp) > time() - 300) {
        return;
    }
    @touch($stamp);
    try {
        expire_pending();
    } catch (Throwable $e) {
        error_log('Expiry check failed: ' . $e->getMessage());
    }
}

/** History entry made by the system rather than a staff member. */
function log_activity_system(string $entity, int $id, string $action, string $details = ''): void
{
    db()->prepare('INSERT INTO activity_log (admin_id, entity, entity_id, action, details) VALUES (NULL, ?, ?, ?, ?)')
        ->execute([$entity, $id, $action, mb_substr($details, 0, 500)]);
}

/** When a pending booking will expire: the earlier of (request time + PENDING_EXPIRY_HOURS) and the appointment time. */
function expires_at(array $b): int
{
    $byAge = strtotime($b['created_at']) + 3600 * max(1, (int) env('PENDING_EXPIRY_HOURS', '24'));
    $byAppt = strtotime(($b['d'] ?? $b['appt_date']) . ' ' . ($b['t'] ?? $b['appt_time']));
    return min($byAge, $byAppt);
}

/** "in 3 hours", "in 25 min", "now" */
function expires_in(array $b): string
{
    $s = expires_at($b) - time();
    return match (true) {
        $s <= 0 => 'now',
        $s < 3600 => 'in ' . max(1, (int) ceil($s / 60)) . ' min',
        $s < 3 * 3600 => 'in ' . (int) floor($s / 3600) . ' hr ' . (int) floor(($s % 3600) / 60) . ' min',
        default => 'in ' . (int) round($s / 3600) . ' hours',
    };
}
