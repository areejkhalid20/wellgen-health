<?php
// The wording of every booking email. Edit the text here; the layout is in email_layout() at the bottom.
//
// Rule for all emails: date, time, clinic and provider only. Never the reason for visit or other health details.
//
// Each template gets $v with: ref, first_name, provider_name, clinic_name, clinic_address, clinic_phone,
// date_label, time_label, admin_url, site_url (some templates use fewer).

declare(strict_types=1);

/** Returns [subject, html, text] for a template. */
function render_email(string $template, array $v): array
{
    $e = fn (string $k): string => htmlspecialchars((string) ($v[$k] ?? ''), ENT_QUOTES, 'UTF-8');
    // Call-back emails use their own small set of fields
    if ($template === 'callback_received') { // to the patient, right after the call-back form
        return [
            'We received your call-back request',
            email_layout("We'll call you back", "
                <p>Hi {$e('first_name')},</p>
                <p>Thanks for contacting WellGen Health. We've received your request for a call back on <strong>" . $e('date_label') . ' around ' . $e('time_label') . "</strong> (Central Time).</p>
                <p>One of our team will call you then. If you need us sooner, call <a href=\"tel:" . preg_replace('/\D/', '', (string) ($v['main_phone'] ?? '')) . "\" style=\"color:#2f6390\">" . $e('main_phone') . "</a>.</p>
                <p style=\"color:#52606d;font-size:14px\">For a medical emergency, call 911.</p>"),
            "Hi {$v['first_name']},\n\nThanks for contacting WellGen Health. We've received your request for a call back on {$v['date_label']} around {$v['time_label']} (Central Time).\n\nOne of our team will call you then. If you need us sooner, call {$v['main_phone']}.\n\nFor a medical emergency, call 911.",
        ];
    }
    if ($template === 'admin_new_callback') { // to the staff inbox; no patient name or number
        $admin = htmlspecialchars((string) ($v['admin_url'] ?? ''), ENT_QUOTES, 'UTF-8');
        return [
            "New call-back request: {$v['date_label']} around {$v['time_label']}",
            email_layout('New call-back request', "
                <p>Someone has asked us to call them back on <strong>" . $e('date_label') . ' around ' . $e('time_label') . "</strong> (Central Time).</p>
                <p>Their name and number are in the admin panel only.</p>
                " . button('Open the request', $admin)),
            "Someone has asked us to call them back on {$v['date_label']} around {$v['time_label']} (Central Time).\n\nTheir name and number are in the admin panel only: {$v['admin_url']}",
        ];
    }

    $site = rtrim((string) ($v['site_url'] ?? 'https://wellgen-health.com'), '/');
    $when = $e('date_label') . ' at ' . $e('time_label');
    $details = details_table([
        'Booking code' => $e('ref'),
        'Date' => $e('date_label'),
        'Time' => $e('time_label'),
        'Provider' => $e('provider_name'),
        'Clinic' => $e('clinic_name') . '<br><span style="color:#52606d">' . $e('clinic_address') . '</span>',
    ]);
    $detailsText = "Booking code: {$v['ref']}\nDate: {$v['date_label']}\nTime: {$v['time_label']}\nProvider: {$v['provider_name']}\nClinic: {$v['clinic_name']}, {$v['clinic_address']}";
    $call = 'Questions? Call the clinic on <a href="tel:' . preg_replace('/\D/', '', (string) ($v['clinic_phone'] ?? '')) . '" style="color:#2f6390">' . $e('clinic_phone') . '</a> and mention your booking code.';
    $callText = "Questions? Call the clinic on {$v['clinic_phone']} and mention your booking code.";

    switch ($template) {
        case 'request_received': // to the patient, right after they book
            return [
                "We received your appointment request ({$v['ref']})",
                email_layout('We received your request', "
                    <p>Hi {$e('first_name')},</p>
                    <p>Thanks for choosing WellGen Health. We've received your request for <strong>$when</strong>, and we're holding that time for you.</p>
                    <p><strong>Your appointment isn't confirmed yet.</strong> Our team will review it and email you once it's confirmed, usually within one business day.</p>
                    $details
                    <p>$call</p>"),
                "Hi {$v['first_name']},\n\nThanks for choosing WellGen Health. We've received your request for {$v['date_label']} at {$v['time_label']}, and we're holding that time for you.\n\nYour appointment isn't confirmed yet. Our team will review it and email you once it's confirmed, usually within one business day.\n\n$detailsText\n\n$callText",
            ];

        case 'admin_new_booking': // to the staff inbox; no patient name or health details
            $admin = htmlspecialchars((string) ($v['admin_url'] ?? ''), ENT_QUOTES, 'UTF-8');
            return [
                "New booking request {$v['ref']}: {$v['clinic_name']}, {$v['date_label']} {$v['time_label']}",
                email_layout('New booking request', "
                    <p>A patient has requested an appointment. It's <strong>pending</strong> until someone confirms or declines it.</p>
                    $details
                    <p>Patient details are in the admin panel only.</p>
                    " . button('Open the admin panel', $admin) . "
                    <p style=\"color:#52606d;font-size:14px\">If nobody responds within " . (int) env('PENDING_EXPIRY_HOURS', '24') . " hours, the request expires and the time is released.</p>"),
                "A patient has requested an appointment. It's pending until someone confirms or declines it.\n\n$detailsText\n\nPatient details are in the admin panel only: {$v['admin_url']}",
            ];

        case 'booking_confirmed': // to the patient, when staff confirm
            return [
                "Your appointment is confirmed ({$v['ref']})",
                email_layout('Your appointment is confirmed', "
                    <p>Hi {$e('first_name')},</p>
                    <p>Good news: your appointment on <strong>$when</strong> is confirmed.</p>
                    $details
                    <p><strong>Please arrive 15 minutes early</strong> and bring a photo ID, your insurance card and a list of any medicines you take.</p>
                    <p>Can't make it? Please call the clinic so we can offer the time to someone else. $call</p>"),
                "Hi {$v['first_name']},\n\nGood news: your appointment on {$v['date_label']} at {$v['time_label']} is confirmed.\n\n$detailsText\n\nPlease arrive 15 minutes early and bring a photo ID, your insurance card and a list of any medicines you take.\n\nCan't make it? Please call the clinic so we can offer the time to someone else. $callText",
            ];

        case 'booking_declined': // to the patient, when staff decline
            return [
                "About your appointment request ({$v['ref']})",
                email_layout('Please choose another time', "
                    <p>Hi {$e('first_name')},</p>
                    <p>We're sorry, we can't offer the appointment you requested for <strong>$when</strong>.</p>
                    <p>Please choose another time online, or call the clinic and we'll find one that works for you.</p>
                    " . button('Choose another time', "$site/book-an-appointment/") . "
                    <p>$call</p>"),
                "Hi {$v['first_name']},\n\nWe're sorry, we can't offer the appointment you requested for {$v['date_label']} at {$v['time_label']}.\n\nPlease choose another time at $site/book-an-appointment/ or call the clinic on {$v['clinic_phone']}.",
            ];

        case 'booking_expired': // to the patient, when nobody confirmed in time
            return [
                "Your appointment request has expired ({$v['ref']})",
                email_layout('Your request has expired', "
                    <p>Hi {$e('first_name')},</p>
                    <p>We weren't able to confirm your request for <strong>$when</strong> in time, so it has expired. We're sorry about that.</p>
                    <p>Please choose a new time, or call the clinic and we'll book you in directly.</p>
                    " . button('Choose a new time', "$site/book-an-appointment/") . "
                    <p>$call</p>"),
                "Hi {$v['first_name']},\n\nWe weren't able to confirm your request for {$v['date_label']} at {$v['time_label']} in time, so it has expired.\n\nPlease choose a new time at $site/book-an-appointment/ or call the clinic on {$v['clinic_phone']}.",
            ];

        case 'booking_rescheduled': // to the patient, when staff move the appointment (extra vars: old_when, still_pending)
            $old = $e('old_when');
            $status = !empty($v['still_pending'])
                ? '<p>Your request is still <strong>pending</strong>. We\'ll email you again once it\'s confirmed.</p>'
                : '<p>Your appointment is <strong>confirmed</strong> for the new time.</p>';
            $statusText = !empty($v['still_pending']) ? "Your request is still pending. We'll email you again once it's confirmed." : 'Your appointment is confirmed for the new time.';
            return [
                "Your appointment time has changed ({$v['ref']})",
                email_layout('Your appointment time has changed', "
                    <p>Hi {$e('first_name')},</p>
                    <p>We've moved your appointment. It was $old. The new time is <strong>$when</strong>.</p>
                    $status
                    $details
                    <p>If the new time doesn't work for you, please call the clinic. $call</p>"),
                "Hi {$v['first_name']},\n\nWe've moved your appointment. It was {$v['old_when']}. The new time is {$v['date_label']} at {$v['time_label']}.\n\n$statusText\n\n$detailsText\n\nIf the new time doesn't work for you, please call the clinic. $callText",
            ];

        case 'booking_cancelled': // to the patient, when staff cancel a confirmed appointment
            return [
                "Your appointment has been cancelled ({$v['ref']})",
                email_layout('Your appointment has been cancelled', "
                    <p>Hi {$e('first_name')},</p>
                    <p>Your appointment on <strong>$when</strong> has been cancelled.</p>
                    <p>If you'd like a new appointment, you can book online or call the clinic.</p>
                    " . button('Book a new appointment', "$site/book-an-appointment/") . "
                    <p>$call</p>"),
                "Hi {$v['first_name']},\n\nYour appointment on {$v['date_label']} at {$v['time_label']} has been cancelled.\n\nBook a new appointment at $site/book-an-appointment/ or call the clinic on {$v['clinic_phone']}.",
            ];
    }
    throw new InvalidArgumentException("Unknown email template: $template");
}

function details_table(array $rows): string
{
    $html = '<table role="presentation" cellpadding="0" cellspacing="0" style="width:100%;margin:20px 0;border:1px solid #d6e6f3;border-radius:10px;border-collapse:separate">';
    foreach ($rows as $label => $value) {
        $html .= '<tr><td style="padding:10px 16px;color:#52606d;font-size:14px;width:120px;vertical-align:top;border-bottom:1px solid #eef4f9">' . $label . '</td>'
            . '<td style="padding:10px 16px;color:#081832;font-size:15px;font-weight:600;border-bottom:1px solid #eef4f9">' . $value . '</td></tr>';
    }
    return $html . '</table>';
}

function button(string $label, string $url): string
{
    return '<p style="margin:24px 0"><a href="' . $url . '" style="display:inline-block;background:#e31c25;color:#ffffff;text-decoration:none;font-weight:600;padding:12px 24px;border-radius:999px">' . $label . '</a></p>';
}

/** The shared layout: blue header with the name, white card, small footer. */
function email_layout(string $heading, string $body): string
{
    $h = htmlspecialchars($heading, ENT_QUOTES, 'UTF-8');
    return <<<HTML
<!doctype html>
<html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>$h</title></head>
<body style="margin:0;background:#eef4f9;font-family:Arial,Helvetica,sans-serif;color:#1f2933;font-size:16px;line-height:1.55">
<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background:#eef4f9"><tr><td align="center" style="padding:24px 12px">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="max-width:600px">
    <tr><td style="background:#4682b3;border-radius:14px 14px 0 0;padding:20px 28px;color:#ffffff;font-size:20px;font-weight:700">WellGen Health</td></tr>
    <tr><td style="background:#ffffff;padding:28px;border-radius:0 0 14px 14px">
      <h1 style="margin:0 0 16px;font-size:22px;color:#081832">$h</h1>
      $body
    </td></tr>
    <tr><td style="padding:16px 8px;color:#52606d;font-size:12px;text-align:center">WellGen Health · Primary and specialty care across six clinics in Texas<br>This is an automatic message about a request you made on our website.</td></tr>
  </table>
</td></tr></table>
</body></html>
HTML;
}
