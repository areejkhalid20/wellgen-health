<?php
// Loads settings from backend/.env and opens the database connection.
// Every API and admin page starts with: require __DIR__ . '/../src/bootstrap.php';

declare(strict_types=1);

const APP_ROOT = __DIR__ . '/..';

/** Reads KEY=value lines from backend/.env into $_ENV (without overwriting real environment variables). */
function load_env(string $file): void
{
    if (!is_file($file)) {
        return;
    }
    foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
            continue;
        }
        [$key, $value] = array_map('trim', explode('=', $line, 2));
        $value = trim($value, "\"'");
        if (getenv($key) === false) {
            $_ENV[$key] = $value;
        }
    }
}

/** A setting from .env, or $default when it's missing. */
function env(string $key, string $default = ''): string
{
    $v = getenv($key);
    if ($v !== false) {
        return $v;
    }
    return $_ENV[$key] ?? $default;
}

/** The shared database connection. Errors become exceptions; dates use the clinics' time zone. */
function db(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', env('DB_HOST', '127.0.0.1'), env('DB_PORT', '3306'), env('DB_NAME', 'wellgen_booking'));
        $pdo = new PDO($dsn, env('DB_USER', 'root'), env('DB_PASS'), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
        // All clinics are in Texas: store and compare times in US Central time
        $pdo->exec("SET time_zone = '" . (new DateTime('now', new DateTimeZone('America/Chicago')))->format('P') . "'");
    }
    return $pdo;
}

load_env(APP_ROOT . '/.env');
date_default_timezone_set('America/Chicago');

// Anything unexpected (for example the database being down): log it, and answer API calls with a plain JSON error
// instead of a blank page. Details are shown only on your laptop.
set_exception_handler(function (Throwable $e): void {
    error_log('Unhandled: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $dev = env('APP_ENV', 'development') === 'development';
    $isApi = str_contains($_SERVER['SCRIPT_NAME'] ?? '', '/api/');
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: ' . ($isApi ? 'application/json' : 'text/html') . '; charset=utf-8');
    }
    if ($isApi) {
        echo json_encode(['ok' => false, 'error' => 'Something went wrong on our side. Please try again or call us.'] + ($dev ? ['debug' => $e->getMessage()] : []));
    } else {
        echo '<!doctype html><meta charset="utf-8"><title>Error</title><body style="font-family:system-ui,sans-serif;padding:40px">'
            . '<h1>Something went wrong</h1><p>Please go back and try again. If it keeps happening, check that MySQL is running.</p>'
            . ($dev ? '<pre style="white-space:pre-wrap;color:#b8141c">' . htmlspecialchars($e->getMessage()) . '</pre>' : '') . '</body>';
    }
});

require_once APP_ROOT . '/src/http.php';
require_once APP_ROOT . '/src/slots.php';
require_once APP_ROOT . '/src/bookings.php';
require_once APP_ROOT . '/src/leads.php';
require_once APP_ROOT . '/src/mailer.php';
require_once APP_ROOT . '/src/expiry.php';
