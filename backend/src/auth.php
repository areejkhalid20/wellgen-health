<?php
// Admin panel sign-in: sessions, passwords, lockout, roles and form protection (CSRF).
//
// Rules:
//   - Passwords are stored with password_hash() (bcrypt). Minimum 10 characters.
//   - 5 wrong passwords in a row lock the account for 15 minutes. Each visitor IP is also limited to 20 tries per 15 minutes.
//   - Signed-in sessions end after 30 minutes without activity, and after 12 hours at most.
//   - Roles: "admin" can manage staff accounts; "staff" can work with bookings and leads.
//     Staff linked to a clinic only see that clinic's bookings (used from Module 6).

declare(strict_types=1);

const PASSWORD_MIN = 10;
const LOCK_AFTER = 5;
const LOCK_MINUTES = 15;
const IDLE_MINUTES = 30;
const MAX_HOURS = 12;

/** Starts the admin session with safe cookie settings. */
function admin_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
    session_name('WGADMIN');
    session_set_cookie_params([
        'lifetime' => 0,          // cookie ends when the browser closes
        'path' => '/',
        'secure' => $https,       // HTTPS-only on the live server
        'httponly' => true,       // not readable by page scripts
        'samesite' => 'Lax',      // links from emails keep you signed in; forms are protected by the CSRF token
    ]);
    ini_set('session.use_strict_mode', '1');
    ini_set('session.gc_maxlifetime', (string) (MAX_HOURS * 3600));
    session_start();
}

/** Headers for every admin page: never cached, never shown inside another site's frame. */
function admin_headers(): void
{
    header('Cache-Control: no-store, private');
    header('X-Frame-Options: DENY');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; script-src 'self' 'unsafe-inline'; img-src 'self' data:; frame-ancestors 'none'; form-action 'self'");
}

/** The signed-in staff member, or null. Ends the session when it's idle or too old. */
function current_admin(): ?array
{
    admin_session();
    $id = $_SESSION['admin_id'] ?? null;
    if (!$id) {
        return null;
    }
    $now = time();
    if ($now - ($_SESSION['last_seen'] ?? 0) > IDLE_MINUTES * 60 || $now - ($_SESSION['signed_in_at'] ?? 0) > MAX_HOURS * 3600) {
        sign_out();
        $_SESSION['flash'] = ['info', 'You were signed out after a period of inactivity. Please sign in again.'];
        return null;
    }
    static $cache = null;
    if ($cache === null || $cache['id'] !== $id) {
        $st = db()->prepare('SELECT a.id, a.name, a.email, a.role, a.clinic_id, c.name AS clinic_name FROM admin_users a LEFT JOIN clinics c ON c.id = a.clinic_id WHERE a.id = ? AND a.active = 1');
        $st->execute([$id]);
        $cache = $st->fetch() ?: null;
        if (!$cache) { // account deactivated while signed in
            sign_out();
            return null;
        }
        $cache['id'] = (int) $cache['id'];
    }
    $_SESSION['last_seen'] = $now;
    return $cache;
}

/** Use at the top of every admin page. Sends visitors who aren't signed in to the login page. */
function require_admin(string $role = 'staff'): array
{
    admin_headers();
    $me = current_admin();
    if (!$me) {
        $back = $_SERVER['REQUEST_URI'] ?? '';
        header('Location: login.php' . ($back && !str_contains($back, 'login.php') ? '?next=' . rawurlencode($back) : ''));
        exit;
    }
    expire_pending_if_due(); // staff always see up-to-date statuses
    if ($role === 'admin' && $me['role'] !== 'admin') {
        http_response_code(403);
        admin_page_start('Not allowed', '', $me);
        echo '<div class="card"><h1>Not allowed</h1><p>Only administrators can open this page.</p><p><a href="index.php">Back to the dashboard</a></p></div>';
        admin_page_end();
        exit;
    }
    return $me;
}

/**
 * Checks an email and password. Returns [admin row, null] on success, or [null, message].
 * Counts wrong passwords and locks the account after LOCK_AFTER in a row.
 */
function attempt_sign_in(string $email, string $password): array
{
    $generic = 'That email and password don\'t match. Please try again.';
    $pdo = db();

    // Per-IP limit, so nobody can try many accounts quickly
    $st = $pdo->prepare("SELECT COUNT(*) FROM submissions WHERE ip_hash = ? AND form = 'login' AND created_at > NOW() - INTERVAL ? MINUTE");
    $st->execute([ip_hash(), LOCK_MINUTES]);
    if ((int) $st->fetchColumn() >= 20) {
        return [null, 'Too many sign-in attempts from this connection. Please wait 15 minutes.'];
    }
    $pdo->prepare("INSERT INTO submissions (ip_hash, form) VALUES (?, 'login')")->execute([ip_hash()]);

    $st = $pdo->prepare('SELECT * FROM admin_users WHERE email = ?');
    $st->execute([mb_strtolower(trim($email))]);
    $u = $st->fetch();
    if (!$u) {
        password_verify($password, '$2y$10$71.RYCDsSQpWJKBeTepfku42ISRClv6mE52krlv75uehsamYiSPVW'); // takes the same time as a real check, so emails can't be guessed by timing
        return [null, $generic];
    }
    if (!$u['active']) {
        return [null, $generic];
    }
    if ($u['locked_until'] && strtotime($u['locked_until']) > time()) {
        $mins = max(1, (int) ceil((strtotime($u['locked_until']) - time()) / 60));
        return [null, "This account is locked after too many wrong passwords. Try again in $mins minute" . ($mins === 1 ? '' : 's') . ', or ask an administrator to reset it.'];
    }
    if (!password_verify($password, $u['password_hash'])) {
        $fails = (int) $u['failed_logins'] + 1;
        if ($fails >= LOCK_AFTER) {
            $pdo->prepare('UPDATE admin_users SET failed_logins = 0, locked_until = NOW() + INTERVAL ? MINUTE WHERE id = ?')->execute([LOCK_MINUTES, $u['id']]);
            log_activity((int) $u['id'], 'user', (int) $u['id'], 'locked', LOCK_AFTER . ' wrong passwords in a row');
            return [null, 'Too many wrong passwords. This account is locked for ' . LOCK_MINUTES . ' minutes.'];
        }
        $pdo->prepare('UPDATE admin_users SET failed_logins = ? WHERE id = ?')->execute([$fails, $u['id']]);
        return [null, $generic];
    }

    if (password_needs_rehash($u['password_hash'], PASSWORD_DEFAULT)) {
        $pdo->prepare('UPDATE admin_users SET password_hash = ? WHERE id = ?')->execute([password_hash($password, PASSWORD_DEFAULT), $u['id']]);
    }
    $pdo->prepare('UPDATE admin_users SET failed_logins = 0, locked_until = NULL, last_login_at = NOW() WHERE id = ?')->execute([$u['id']]);

    admin_session();
    session_regenerate_id(true); // new session id at sign-in, so an old one can't be reused
    $_SESSION = ['admin_id' => (int) $u['id'], 'signed_in_at' => time(), 'last_seen' => time(), 'csrf' => bin2hex(random_bytes(32))];
    log_activity((int) $u['id'], 'user', (int) $u['id'], 'signed_in', '');
    return [$u, null];
}

function sign_out(): void
{
    admin_session();
    $_SESSION = [];
    session_regenerate_id(true);
}

// ------------------------------------------------------------------ form protection (CSRF)

function csrf_token(): string
{
    admin_session();
    return $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
}

/** Hidden field to put inside every admin <form method="post">. */
function csrf_field(): string
{
    return '<input type="hidden" name="csrf" value="' . csrf_token() . '">';
}

/** Rejects a POST that didn't come from one of our own admin pages. */
function check_csrf(): void
{
    if (!hash_equals(csrf_token(), (string) ($_POST['csrf'] ?? ''))) {
        http_response_code(400);
        exit('This form has expired. Please go back, reload the page and try again.');
    }
}

// ------------------------------------------------------------------ passwords and accounts

/** Null when the password is acceptable, otherwise the reason. */
function password_problem(string $password, string $email = ''): ?string
{
    if (mb_strlen($password) < PASSWORD_MIN) {
        return 'Use at least ' . PASSWORD_MIN . ' characters.';
    }
    if ($email !== '' && stripos($password, strstr($email, '@', true) ?: $email) !== false) {
        return "Don't include your email name in the password.";
    }
    if (preg_match('/^(.)\1+$/', $password) || in_array(mb_strtolower($password), ['password123', '1234567890', 'qwertyuiop', 'wellgen123', 'wellgenhealth'], true)) {
        return 'That password is too easy to guess.';
    }
    return null;
}

/** Creates a staff account. Returns the new id. Throws InvalidArgumentException with a readable message. */
function create_admin_user(string $name, string $email, string $password, string $role = 'staff', ?int $clinicId = null): int
{
    $name = trim($name);
    $email = mb_strtolower(trim($email));
    if ($name === '') throw new InvalidArgumentException('Please enter a name.');
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) throw new InvalidArgumentException('Please enter a valid email address.');
    if (!in_array($role, ['admin', 'staff'], true)) throw new InvalidArgumentException('Unknown role.');
    if ($p = password_problem($password, $email)) throw new InvalidArgumentException($p);
    try {
        db()->prepare('INSERT INTO admin_users (name, email, password_hash, role, clinic_id) VALUES (?, ?, ?, ?, ?)')
            ->execute([$name, $email, password_hash($password, PASSWORD_DEFAULT), $role, $clinicId]);
    } catch (PDOException $e) {
        if (($e->errorInfo[1] ?? 0) === 1062) throw new InvalidArgumentException('There is already an account with that email.');
        throw $e;
    }
    return (int) db()->lastInsertId();
}

function set_password(int $userId, string $password): void
{
    db()->prepare('UPDATE admin_users SET password_hash = ?, failed_logins = 0, locked_until = NULL WHERE id = ?')
        ->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
}

/** A readable random password for new accounts and resets, e.g. "maple-river-4829-stone". */
function generate_password(): string
{
    $words = ['maple', 'river', 'stone', 'cloud', 'cedar', 'harbor', 'meadow', 'amber', 'falcon', 'willow', 'summit', 'lantern', 'copper', 'orchid', 'pebble', 'canyon', 'breeze', 'juniper', 'sparrow', 'granite'];
    return $words[random_int(0, 19)] . '-' . $words[random_int(0, 19)] . '-' . random_int(1000, 9999) . '-' . $words[random_int(0, 19)];
}

/** Records who did what (shown later in the admin panel). */
function log_activity(?int $adminId, string $entity, int $entityId, string $action, string $details = ''): void
{
    db()->prepare('INSERT INTO activity_log (admin_id, entity, entity_id, action, details) VALUES (?, ?, ?, ?, ?)')
        ->execute([$adminId, $entity, $entityId, $action, mb_substr($details, 0, 500)]);
}

/** Message shown once on the next page ("Saved", "Password changed", …). */
function flash(string $type, string $message): void
{
    admin_session();
    $_SESSION['flash'] = [$type, $message];
}
