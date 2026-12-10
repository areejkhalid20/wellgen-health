<?php
// Call-back requests ("leads") from the home page form: checking, saving, and the details for emails.
//
// Statuses: new → called → booked | not_interested   (staff can also move it back to new or called)

declare(strict_types=1);

const LEAD_LABELS = ['new' => 'New', 'called' => 'Called', 'booked' => 'Booked', 'not_interested' => 'Not interested'];

/** The call-back times patients can choose on the home page (must match the website's list). */
const CALLBACK_TIMES = ['9:00 AM', '10:00 AM', '11:00 AM', '12:00 PM', '1:00 PM', '2:00 PM', '3:00 PM', '4:00 PM'];

/**
 * Checks a call-back form submission. Returns [clean data, errors by field].
 * Fields: full_name, email, mobile, landline (optional), date (YYYY-MM-DD), time (one of CALLBACK_TIMES).
 */
function validate_lead(array $in): array
{
    $errors = [];
    $d = [
        'full_name' => field($in, 'full_name', 160),
        'email' => mb_strtolower(field($in, 'email', 190)),
        'mobile' => field($in, 'mobile', 30),
        'landline' => field($in, 'landline', 30),
        'date' => field($in, 'date', 10),
        'time' => field($in, 'time', 20),
    ];
    if ($d['full_name'] === '') $errors['full_name'] = 'Please enter your name.';
    if (!filter_var($d['email'], FILTER_VALIDATE_EMAIL)) $errors['email'] = 'Please enter a valid email address.';
    foreach (['mobile' => true, 'landline' => false] as $k => $required) {
        $digits = strlen(preg_replace('/\D/', '', $d[$k]));
        if (($required || $d[$k] !== '') && ($digits < 10 || $digits > 15)) {
            $errors[$k] = 'Please enter a phone number with area code.';
        }
    }
    $day = parse_date($d['date']);
    $today = new DateTimeImmutable('today');
    if (!$day) {
        $errors['date'] = 'Please choose a date.';
    } elseif ($day < $today) {
        $errors['date'] = 'Please choose today or a later date.';
    } elseif ($day > $today->modify('+90 days')) {
        $errors['date'] = 'Please choose a date in the next three months.';
    } elseif ((int) $day->format('N') >= 6) {
        $errors['date'] = 'We call back Monday to Friday. Please choose a weekday.';
    }
    if (!in_array($d['time'], CALLBACK_TIMES, true)) $errors['time'] = 'Please choose a time.';
    return [$d, $errors];
}

/** Saves a new call-back request. Returns its id. */
function create_lead(array $d): int
{
    db()->prepare('INSERT INTO leads (full_name, email, mobile, landline, preferred_date, preferred_slot) VALUES (?, ?, ?, ?, ?, ?)')
        ->execute([$d['full_name'], $d['email'], $d['mobile'], $d['landline'], $d['date'], $d['time']]);
    $id = (int) db()->lastInsertId();
    db()->prepare("INSERT INTO activity_log (admin_id, entity, entity_id, action, details) VALUES (NULL, 'lead', ?, 'created', 'Requested on the website')")->execute([$id]);
    return $id;
}

function load_lead(int $id): ?array
{
    $st = db()->prepare("SELECT *, DATE_FORMAT(preferred_date, '%Y-%m-%d') AS d FROM leads WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch() ?: null;
}

/** Everything the call-back email templates need. */
function lead_email_vars(array $lead): array
{
    return [
        'first_name' => strtok($lead['full_name'], ' ') ?: $lead['full_name'],
        'email' => $lead['email'],
        'date_label' => $lead['d'] ? date_label($lead['d']) : '',
        'time_label' => $lead['preferred_slot'],
        'main_phone' => env('MAIN_PHONE', '(844) 886-7362'),
        'admin_url' => rtrim(env('ADMIN_URL', 'http://localhost:8000/admin/'), '/') . '/lead.php?id=' . $lead['id'],
        'site_url' => env('SITE_URL', 'https://wellgen-health.com'),
    ];
}

function lead_badge(string $status): string
{
    $class = ['new' => 'st-pending', 'called' => 'st-completed', 'booked' => 'st-confirmed', 'not_interested' => 'st-cancelled'][$status] ?? '';
    return '<span class="badge ' . $class . '">' . h(LEAD_LABELS[$status] ?? $status) . '</span>';
}
