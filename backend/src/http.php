<?php
// Small helpers shared by the API endpoints: JSON in/out, CORS, spam limits, bot check.

declare(strict_types=1);

/** Sends a JSON response and stops. */
function json_out(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

/** Sends an error the website can show to the patient. */
function json_error(string $message, int $status = 400, array $extra = []): never
{
    json_out(['ok' => false, 'error' => $message] + $extra, $status);
}

/**
 * Lets the website (ALLOWED_ORIGINS in .env) call this API from the browser, and answers the browser's
 * pre-flight check. Requests from other websites get no CORS headers, so browsers block them.
 */
function cors(string $methods = 'GET, POST'): void
{
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    $allowed = array_filter(array_map('trim', explode(',', env('ALLOWED_ORIGINS', 'http://localhost:4321'))));
    if ($origin !== '' && in_array($origin, $allowed, true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
        header('Access-Control-Allow-Methods: ' . $methods . ', OPTIONS');
        header('Access-Control-Allow-Headers: Content-Type');
        header('Access-Control-Max-Age: 600');
    }
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
        http_response_code(204);
        exit;
    }
}

/** Only allow the given HTTP method. */
function require_method(string $method): void
{
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) {
        header('Allow: ' . $method);
        json_error('Method not allowed.', 405);
    }
}

/** Reads the request body: JSON or a normal form post. */
function request_body(): array
{
    $type = $_SERVER['CONTENT_TYPE'] ?? '';
    if (str_contains($type, 'application/json')) {
        $raw = file_get_contents('php://input', false, null, 0, 20000) ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
    return $_POST;
}

/** A trimmed string field, cut to $max characters. */
function field(array $in, string $key, int $max = 200): string
{
    $v = $in[$key] ?? '';
    if (!is_scalar($v)) {
        return '';
    }
    $v = trim(preg_replace('/\s+/u', ' ', (string) $v) ?? '');
    return mb_substr($v, 0, $max);
}

/** The visitor's IP, hashed with APP_SECRET so the raw address is never stored. */
function ip_hash(): string
{
    return hash_hmac('sha256', $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0', env('APP_SECRET', 'dev'));
}

/**
 * Spam limit: at most $max submissions of this form per visitor in $minutes minutes.
 * Also clears rows older than a day so the table stays small.
 */
function rate_limit(string $form, int $max = 5, int $minutes = 10): void
{
    $pdo = db();
    $pdo->exec('DELETE FROM submissions WHERE created_at < NOW() - INTERVAL 1 DAY');
    $st = $pdo->prepare('SELECT COUNT(*) FROM submissions WHERE ip_hash = ? AND form = ? AND created_at > NOW() - INTERVAL ? MINUTE');
    $st->execute([ip_hash(), $form, $minutes]);
    if ((int) $st->fetchColumn() >= $max) {
        json_error('Too many requests. Please wait a few minutes and try again, or call us.', 429);
    }
    $pdo->prepare('INSERT INTO submissions (ip_hash, form) VALUES (?, ?)')->execute([ip_hash(), $form]);
}

/**
 * Cloudflare Turnstile bot check. Skipped when TURNSTILE_SECRET is empty (on your laptop).
 * The website sends the widget's answer as "cf-turnstile-response".
 */
function verify_turnstile(array $in): void
{
    $secret = env('TURNSTILE_SECRET');
    if ($secret === '') {
        return;
    }
    $token = (string) ($in['cf-turnstile-response'] ?? '');
    if ($token === '') {
        json_error('Please complete the security check.', 400);
    }
    $ctx = stream_context_create(['http' => [
        'method' => 'POST',
        'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
        'content' => http_build_query(['secret' => $secret, 'response' => $token, 'remoteip' => $_SERVER['REMOTE_ADDR'] ?? '']),
        'timeout' => 8,
    ]]);
    $res = json_decode((string) @file_get_contents('https://challenges.cloudflare.com/turnstile/v0/siteverify', false, $ctx), true);
    if (empty($res['success'])) {
        json_error('The security check failed. Please refresh the page and try again.', 400);
    }
}

/** True when running on your laptop (APP_ENV=development), where the test pages are allowed. */
function is_dev(): bool
{
    return env('APP_ENV', 'development') === 'development';
}
