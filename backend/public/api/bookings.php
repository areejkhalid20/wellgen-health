<?php
// POST /api/bookings.php   (JSON or a normal form post)
// Saves a booking request as Pending, then emails the patient ("request received") and the staff inbox ("new booking").
//
// Answers:
//   201 {"ok":true,"ref":"K7P2Q9XM","message":"…"}                     saved
//   409 {"ok":false,"error":"…","code":"slot_taken" | "slot_unavailable"}   pick another time
//   422 {"ok":false,"error":"Please check the form.","fields":{"email":"…"}}  fix the fields
//   429 too many attempts from this visitor (RATE_LIMIT_BOOKINGS per 10 minutes: 5 live, 50 on your laptop)

declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

cors('POST');
require_method('POST');

$in = request_body();

// Hidden spam-trap field: real visitors never see or fill it. Bots that do get a fake success.
if (field($in, 'company') !== '') {
    json_out(['ok' => true, 'ref' => 'XXXXXXXX', 'message' => 'Thank you.'], 201);
}

expire_pending_if_due();
rate_limit('booking', (int) env('RATE_LIMIT_BOOKINGS', is_dev() ? '50' : '5'), 10);
verify_turnstile($in);

[$data, $errors] = validate_booking($in);
$provider = $data['provider'] !== '' ? find_provider($data['provider']) : null;
if ($data['provider'] !== '' && !$provider) {
    $errors['provider'] = 'That provider is not available for online booking. Please choose another.';
}
if ($errors) {
    json_error('Please check the highlighted fields.', 422, ['fields' => $errors]);
}

try {
    $booking = create_booking($data, $provider);
} catch (SlotTakenException) {
    json_error('Sorry, that time was just taken. Please choose another time.', 409, ['code' => 'slot_taken']);
} catch (SlotUnavailableException) {
    json_error("That time isn't available. Please choose one of the times shown.", 409, ['code' => 'slot_unavailable']);
} catch (Throwable $e) {
    error_log('Booking failed: ' . $e->getMessage());
    json_error('Something went wrong saving your request. Please try again or call us.', 500);
}

// Emails: a failed email never undoes the booking (it's logged in email_log for the admin panel)
$vars = booking_email_vars($booking['id']);
send_template('request_received', $vars['email'], $vars, ['booking_id' => $booking['id']]);
foreach (array_filter(array_map('trim', explode(',', env('ADMIN_EMAIL', 'info@wellgen-health.com')))) as $to) {
    send_template('admin_new_booking', $to, $vars, ['booking_id' => $booking['id']]);
}

json_out([
    'ok' => true,
    'ref' => $booking['ref'],
    'message' => "Thanks, we've received your request for {$vars['date_label']} at {$vars['time_label']}. We've emailed you a copy and will confirm it soon.",
], 201);
