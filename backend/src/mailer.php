<?php
// Sends emails, in one of two modes set by MAIL_MODE in .env:
//   file  (your laptop)  each email is saved to backend/storage/mail and shown at /dev-mail.php; nothing is sent
//   smtp  (live server)  each email is really sent through the SMTP account in .env
// Every attempt is recorded in the email_log table.

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;

require_once APP_ROOT . '/lib/PHPMailer/Exception.php';
require_once APP_ROOT . '/lib/PHPMailer/PHPMailer.php';
require_once APP_ROOT . '/lib/PHPMailer/SMTP.php';
require_once APP_ROOT . '/src/emails/templates.php';

/**
 * Sends one email made by a template (see src/emails/templates.php).
 * Returns true when sent (or saved, in file mode). Never throws: a failed email must not undo a booking.
 */
function send_template(string $template, string $to, array $vars, array $link = []): bool
{
    try {
        [$subject, $html, $text] = render_email($template, $vars);
    } catch (Throwable $e) {
        log_email($template, $to, false, 'Template error: ' . $e->getMessage(), $link);
        return false;
    }
    $mode = env('MAIL_MODE', 'file');
    try {
        if ($mode === 'smtp') {
            smtp_send($to, $subject, $html, $text);
        } else {
            file_send($template, $to, $subject, $html, $text);
        }
        log_email($template, $to, true, '', $link);
        return true;
    } catch (Throwable $e) {
        log_email($template, $to, false, $e->getMessage(), $link);
        return false;
    }
}

function smtp_send(string $to, string $subject, string $html, string $text): void
{
    $m = new PHPMailer(true);
    $m->isSMTP();
    $m->Host = env('SMTP_HOST');
    $m->Port = (int) env('SMTP_PORT', '587');
    $secure = env('SMTP_SECURE'); // tls | ssl | (empty)
    if ($secure !== '') {
        $m->SMTPSecure = $secure;
    } else {
        $m->SMTPAutoTLS = false;
    }
    if (env('SMTP_USER') !== '') {
        $m->SMTPAuth = true;
        $m->Username = env('SMTP_USER');
        $m->Password = env('SMTP_PASS');
    }
    $m->CharSet = 'UTF-8';
    $m->setFrom(env('MAIL_FROM', 'appointments@wellgen-health.com'), env('MAIL_FROM_NAME', 'WellGen Health'));
    $m->addAddress($to);
    $m->Subject = $subject;
    $m->isHTML(true);
    $m->Body = $html;
    $m->AltBody = $text;
    $m->send();
}

/** Test mode: saves the email as a small JSON file instead of sending it. */
function file_send(string $template, string $to, string $subject, string $html, string $text): void
{
    $dir = APP_ROOT . '/storage/mail';
    if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
        throw new RuntimeException('Cannot create storage/mail');
    }
    $name = date('Ymd-His') . '-' . bin2hex(random_bytes(3)) . '.json';
    $data = [
        'sent_at' => date('c'), 'template' => $template, 'to' => $to,
        'from' => env('MAIL_FROM_NAME', 'WellGen Health') . ' <' . env('MAIL_FROM', 'appointments@wellgen-health.com') . '>',
        'subject' => $subject, 'html' => $html, 'text' => $text,
    ];
    if (file_put_contents("$dir/$name", json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) === false) {
        throw new RuntimeException('Cannot write storage/mail');
    }
}

function log_email(string $template, string $to, bool $ok, string $error, array $link): void
{
    try {
        db()->prepare('INSERT INTO email_log (booking_id, lead_id, template, recipient, status, error) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$link['booking_id'] ?? null, $link['lead_id'] ?? null, $template, mb_substr($to, 0, 190), $ok ? 'sent' : 'failed', mb_substr($error, 0, 500)]);
    } catch (Throwable) {
        // logging must never break a request
    }
}
