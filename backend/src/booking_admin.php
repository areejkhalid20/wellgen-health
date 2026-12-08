<?php
// What staff can do with a booking, and the rules for each step.
//
//   pending   → confirm  → confirmed   (patient gets "confirmed")
//   pending   → decline  → declined    (patient gets "please choose another time"; time released)
//   confirmed → cancel   → cancelled   (patient gets "cancelled" unless staff untick it; time released)
//   confirmed → complete → completed   (on or after the appointment day; no email)
//   confirmed → no_show  → no_show     (on or after the appointment day; no email)
//   pending/confirmed → reschedule (new date/time/provider at the same clinic; patient gets "changed")
//
// Each change only happens if the booking is still in the expected status, so two staff members
// clicking at the same moment can't both act on it.

declare(strict_types=1);

const STATUS_LABELS = [
    'pending' => 'Pending', 'confirmed' => 'Confirmed', 'declined' => 'Declined', 'cancelled' => 'Cancelled',
    'completed' => 'Completed', 'no_show' => 'No-show', 'expired' => 'Expired',
];

/** One booking with its clinic and provider, or null if it doesn't exist or this staff member can't see it. */
function load_booking(int $id, array $me): ?array
{
    $st = db()->prepare(
        "SELECT b.*, DATE_FORMAT(b.appt_date, '%Y-%m-%d') AS d, TIME_FORMAT(b.appt_time, '%H:%i') AS t,
                p.name AS provider_name, p.credentials, p.slug AS provider_slug,
                c.name AS clinic_name, c.phone AS clinic_phone, c.slug AS clinic_slug
           FROM bookings b JOIN providers p ON p.id = b.provider_id JOIN clinics c ON c.id = b.clinic_id
          WHERE b.id = ?"
    );
    $st->execute([$id]);
    $b = $st->fetch() ?: null;
    if ($b && $me['clinic_id'] && (int) $b['clinic_id'] !== (int) $me['clinic_id']) {
        return null;
    }
    return $b;
}

/** Which actions make sense for this booking right now. */
function allowed_actions(array $b): array
{
    $dayReached = $b['d'] <= date('Y-m-d');
    return match ($b['status']) {
        'pending' => ['confirm', 'decline', 'reschedule'],
        'confirmed' => array_merge(['cancel', 'reschedule'], $dayReached ? ['complete', 'no_show'] : []),
        default => [],
    };
}

/**
 * Applies a status action. Returns [ok, message].
 * $note is saved as the staff note when given. $notify=false skips the patient email (cancel only).
 */
function apply_booking_action(array $b, string $action, array $me, string $note = '', bool $notify = true): array
{
    if (!in_array($action, allowed_actions($b), true) || $action === 'reschedule') {
        return [false, "That can't be done to a " . strtolower(STATUS_LABELS[$b['status']]) . ' booking.'];
    }
    $map = [
        'confirm' => ['pending', 'confirmed', 'booking_confirmed', 'confirmed'],
        'decline' => ['pending', 'declined', 'booking_declined', 'declined'],
        'cancel' => ['confirmed', 'cancelled', 'booking_cancelled', 'cancelled'],
        'complete' => ['confirmed', 'completed', null, 'marked completed'],
        'no_show' => ['confirmed', 'no_show', null, 'marked as a no-show'],
    ];
    [$from, $to, $template, $verb] = $map[$action];

    $pdo = db();
    $sql = 'UPDATE bookings SET status = ?' . ($to === 'confirmed' ? ', confirmed_at = NOW()' : '') . ($note !== '' ? ', staff_note = ?' : '') . ' WHERE id = ? AND status = ?';
    $params = array_merge([$to], $note !== '' ? [mb_substr($note, 0, 500)] : [], [$b['id'], $from]);
    $st = $pdo->prepare($sql);
    $st->execute($params);
    if ($st->rowCount() === 0) {
        return [false, 'Someone else changed this booking a moment ago. The page has been refreshed.'];
    }
    log_activity($me['id'], 'booking', (int) $b['id'], $to, $note);

    $msg = "Booking {$b['ref']} $verb.";
    if ($template && ($notify || $action !== 'cancel')) {
        $vars = booking_email_vars((int) $b['id']);
        $sent = send_template($template, $vars['email'], $vars, ['booking_id' => (int) $b['id']]);
        $msg .= $sent ? ' The patient has been emailed.' : ' The email to the patient could not be sent; please call them.';
    }
    return [true, $msg];
}

/**
 * Moves a pending or confirmed booking to a new provider/date/time at the same clinic. Returns [ok, message].
 * The database's slot rule refuses the move if someone else holds the new time.
 */
function reschedule_booking(array $b, array $me, string $providerSlug, string $date, string $time, bool $notify = true): array
{
    if (!in_array('reschedule', allowed_actions($b), true)) {
        return [false, 'Only pending or confirmed bookings can be moved.'];
    }
    $provider = find_provider($providerSlug);
    if (!$provider || (int) $provider['clinic_id'] !== (int) $b['clinic_id']) {
        return [false, 'Please choose a provider at this clinic.'];
    }
    $day = parse_date($date);
    if (!$day || !preg_match('/^\d{2}:\d{2}$/', $time)) {
        return [false, 'Please choose a date and a time.'];
    }
    if ($provider['id'] == $b['provider_id'] && $date === $b['d'] && $time === $b['t']) {
        return [false, "That's the booking's current time."];
    }
    if (!in_array($time, free_slots($provider, $day), true)) {
        return [false, 'That time is no longer free. Please choose another.'];
    }
    $before = date_label($b['d']) . ' ' . time_label($b['t']) . ' with ' . $b['provider_name'];
    try {
        $st = db()->prepare('UPDATE bookings SET provider_id = ?, appt_date = ?, appt_time = ? WHERE id = ? AND status = ?');
        $st->execute([$provider['id'], $date, $time . ':00', $b['id'], $b['status']]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1062) {
            return [false, 'That time was just taken. Please choose another.'];
        }
        throw $e;
    }
    if ($st->rowCount() === 0) {
        return [false, 'Someone else changed this booking a moment ago. The page has been refreshed.'];
    }
    $after = date_label($date) . ' ' . time_label($time) . ' with ' . $provider['name'];
    log_activity($me['id'], 'booking', (int) $b['id'], 'rescheduled', "$before → $after");

    $msg = "Booking {$b['ref']} moved to $after.";
    if ($notify) {
        $vars = booking_email_vars((int) $b['id']);
        $vars['old_when'] = $before;
        $vars['still_pending'] = $b['status'] === 'pending';
        $sent = send_template('booking_rescheduled', $vars['email'], $vars, ['booking_id' => (int) $b['id']]);
        $msg .= $sent ? ' The patient has been emailed.' : ' The email to the patient could not be sent; please call them.';
    }
    return [true, $msg];
}

/** Sends the email that matches the booking's current status again (e.g. after a failed send). */
function resend_status_email(array $b): array
{
    $template = match ($b['status']) {
        'pending' => 'request_received', 'confirmed' => 'booking_confirmed', 'declined' => 'booking_declined',
        'cancelled' => 'booking_cancelled', 'expired' => 'booking_expired', default => null,
    };
    if (!$template) {
        return [false, 'There is no patient email for this status.'];
    }
    $vars = booking_email_vars((int) $b['id']);
    $ok = send_template($template, $vars['email'], $vars, ['booking_id' => (int) $b['id']]);
    return [$ok, $ok ? 'The email has been sent again.' : 'The email could not be sent. Check the email settings.'];
}

/** "3 hours ago", "2 days ago" */
function ago(string $datetime): string
{
    $s = time() - strtotime($datetime);
    return match (true) {
        $s < 60 => 'just now',
        $s < 3600 => floor($s / 60) . ' min ago',
        $s < 86400 => floor($s / 3600) . ' hour' . (floor($s / 3600) == 1 ? '' : 's') . ' ago',
        default => floor($s / 86400) . ' day' . (floor($s / 86400) == 1 ? '' : 's') . ' ago',
    };
}

/** Status badge HTML. */
function status_badge(string $status): string
{
    return '<span class="badge st-' . h($status) . '">' . h(STATUS_LABELS[$status] ?? $status) . '</span>';
}
