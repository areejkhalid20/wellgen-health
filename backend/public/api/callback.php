<?php
// POST /api/callback.php   (JSON or a normal form post)
// Saves a call-back request from the home page, then emails the patient ("we'll call you back") and the staff inbox.
//
// Answers:
//   201 {"ok":true,"message":"…"}                                   saved
//   422 {"ok":false,"error":"Please check…","fields":{"mobile":"…"}}  fix the fields
//   429 too many attempts from this visitor

declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

cors('POST');
require_method('POST');

$in = request_body();

// Hidden spam-trap field: real visitors never fill it
if (field($in, 'company') !== '') {
    json_out(['ok' => true, 'message' => 'Thank you.'], 201);
}

rate_limit('callback', (int) env('RATE_LIMIT_CALLBACKS', is_dev() ? '50' : '5'), 10);
verify_turnstile($in);

[$data, $errors] = validate_lead($in);
if ($errors) {
    json_error('Please check the highlighted fields.', 422, ['fields' => $errors]);
}

$id = create_lead($data);
$vars = lead_email_vars(load_lead($id));
send_template('callback_received', $data['email'], $vars, ['lead_id' => $id]);
foreach (array_filter(array_map('trim', explode(',', env('ADMIN_EMAIL', 'info@wellgen-health.com')))) as $to) {
    send_template('admin_new_callback', $to, $vars, ['lead_id' => $id]);
}

json_out([
    'ok' => true,
    'message' => "Thanks, we'll call you on {$vars['date_label']} around {$data['time']}. We've emailed you a copy.",
], 201);
