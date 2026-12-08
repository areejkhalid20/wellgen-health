<?php
// Saving a booking request, and the details every booking email needs.

declare(strict_types=1);

/** A short booking code without look-alike characters (no 0/O, 1/I/L). */
function new_ref(): string
{
    $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
    $ref = '';
    for ($i = 0; $i < 8; $i++) {
        $ref .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    }
    return $ref;
}

/**
 * Checks a booking form submission. Returns [clean data, errors by field].
 * Expected fields: provider (slug), date (YYYY-MM-DD), time (HH:MM), first_name, last_name, email, phone,
 * reason (optional), sms_opt_in (optional), company (hidden spam trap, must be empty).
 */
function validate_booking(array $in): array
{
    $errors = [];
    $d = [
        'provider' => field($in, 'provider', 80),
        'date' => field($in, 'date', 10),
        'time' => field($in, 'time', 5),
        'first_name' => field($in, 'first_name', 80),
        'last_name' => field($in, 'last_name', 80),
        'email' => mb_strtolower(field($in, 'email', 190)),
        'phone' => field($in, 'phone', 30),
        'reason' => field($in, 'reason', 500),
        'sms_opt_in' => in_array((string) ($in['sms_opt_in'] ?? ''), ['1', 'on', 'true', 'yes'], true) || ($in['sms_opt_in'] ?? null) === true,
    ];
    if ($d['provider'] === '') $errors['provider'] = 'Please choose a provider.';
    if (!parse_date($d['date'])) $errors['date'] = 'Please choose a date.';
    if (!preg_match('/^\d{2}:\d{2}$/', $d['time'])) $errors['time'] = 'Please choose a time.';
    if ($d['first_name'] === '') $errors['first_name'] = 'Please enter your first name.';
    if ($d['last_name'] === '') $errors['last_name'] = 'Please enter your last name.';
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Please enter a valid email address.';
    $digits = preg_replace('/\D/', '', $d['phone']);
    if (strlen($digits) < 10 || strlen($digits) > 15) $errors['phone'] = 'Please enter a phone number with area code.';
    return [$d, $errors];
}

/** Thrown when someone else holds the chosen time. */
final class SlotTakenException extends RuntimeException {}

/** Thrown when the chosen time isn't bookable at all (closed, day off, too soon, too far ahead, not on the 30-minute grid). */
final class SlotUnavailableException extends RuntimeException {}

/**
 * Saves a pending booking for a free slot. Returns the new booking's id and ref.
 * Throws SlotTakenException when the time is no longer free (including when someone else took it
 * at the very same moment: the database's unique slot rule refuses the second insert).
 */
function create_booking(array $d, array $provider): array
{
    $date = parse_date($d['date']);
    $pdo = db();
    if (!in_array($d['time'], free_slots($provider, $date), true)) {
        $held = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE provider_id = ? AND appt_date = ? AND appt_time = ? AND status IN ('pending','confirmed')");
        $held->execute([$provider['id'], $d['date'], $d['time'] . ':00']);
        throw (int) $held->fetchColumn() > 0 ? new SlotTakenException() : new SlotUnavailableException();
    }
    $sql = 'INSERT INTO bookings (ref, clinic_id, provider_id, appt_date, appt_time, first_name, last_name, email, phone, reason, sms_opt_in)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $ref = new_ref();
        try {
            $pdo->prepare($sql)->execute([
                $ref, $provider['clinic_id'], $provider['id'], $d['date'], $d['time'] . ':00',
                $d['first_name'], $d['last_name'], $d['email'], $d['phone'], $d['reason'], $d['sms_opt_in'] ? 1 : 0,
            ]);
            $id = (int) $pdo->lastInsertId();
            $pdo->prepare("INSERT INTO activity_log (admin_id, entity, entity_id, action, details) VALUES (NULL, 'booking', ?, 'created', 'Requested on the website')")->execute([$id]);
            return ['id' => $id, 'ref' => $ref];
        } catch (PDOException $e) {
            // 1062 = duplicate key: either the slot rule (someone took the time) or, very rarely, a repeated booking code
            if (($e->errorInfo[1] ?? 0) === 1062) {
                if (str_contains($e->getMessage(), 'uq_active_slot')) {
                    throw new SlotTakenException();
                }
                continue; // booking code clash: try another code
            }
            throw $e;
        }
    }
    throw new RuntimeException('Could not create a booking code.');
}

/** Everything the email templates need for one booking. */
function booking_email_vars(int $bookingId): array
{
    $st = db()->prepare(
        "SELECT b.ref, b.first_name, b.email, DATE_FORMAT(b.appt_date, '%Y-%m-%d') AS d, TIME_FORMAT(b.appt_time, '%H:%i') AS t,
                p.name AS provider_name, p.credentials, c.name AS clinic_name, c.address AS clinic_address, c.phone AS clinic_phone
           FROM bookings b JOIN providers p ON p.id = b.provider_id JOIN clinics c ON c.id = b.clinic_id
          WHERE b.id = ?"
    );
    $st->execute([$bookingId]);
    $b = $st->fetch();
    if (!$b) {
        throw new RuntimeException("Booking $bookingId not found");
    }
    return [
        'ref' => $b['ref'],
        'first_name' => $b['first_name'],
        'email' => $b['email'],
        'provider_name' => $b['provider_name'] . ($b['credentials'] ? ', ' . $b['credentials'] : ''),
        'clinic_name' => 'WellGen Health ' . $b['clinic_name'],
        'clinic_address' => $b['clinic_address'],
        'clinic_phone' => $b['clinic_phone'],
        'date_label' => date_label($b['d']),
        'time_label' => time_label($b['t']),
        'admin_url' => env('ADMIN_URL', 'http://localhost:8000/admin/'),
        'site_url' => env('SITE_URL', 'https://wellgen-health.com'),
    ];
}
