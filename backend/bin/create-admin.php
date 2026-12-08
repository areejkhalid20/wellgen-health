<?php
// Creates an administrator account, or resets the password of an existing one, from the command line.
// Use it once to make the first account (for your team member), or if every administrator is locked out.
//
//   C:\xampp\php\php.exe backend\bin\create-admin.php
//
// It asks for name and email, makes a password and prints it once.

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require __DIR__ . '/../src/bootstrap.php';
require __DIR__ . '/../src/auth.php';

function ask(string $q): string
{
    echo $q;
    return trim((string) fgets(STDIN));
}

echo "\nWellGen admin: create an administrator (or reset one's password)\n\n";
$email = mb_strtolower(ask('Email: '));
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    fwrite(STDERR, "That isn't a valid email address.\n");
    exit(1);
}

$st = db()->prepare('SELECT id, name FROM admin_users WHERE email = ?');
$st->execute([$email]);
$existing = $st->fetch();
$password = generate_password();

if ($existing) {
    if (strtolower(ask("{$existing['name']} already has an account. Reset their password and make them an active administrator? (y/n): ")) !== 'y') {
        exit("Nothing changed.\n");
    }
    set_password((int) $existing['id'], $password);
    db()->prepare("UPDATE admin_users SET role = 'admin', active = 1 WHERE id = ?")->execute([$existing['id']]);
    log_activity(null, 'user', (int) $existing['id'], 'password_reset', 'From the command line');
    $name = $existing['name'];
} else {
    $name = ask('Name: ');
    try {
        $id = create_admin_user($name, $email, $password, 'admin', null);
    } catch (InvalidArgumentException $e) {
        fwrite(STDERR, $e->getMessage() . "\n");
        exit(1);
    }
    log_activity(null, 'user', $id, 'created', 'First administrator, from the command line');
}

$url = rtrim(env('ADMIN_URL', 'http://localhost:8000/admin/'), '/') . '/login.php';
echo "\nDone. Sign-in details for $name:\n\n";
echo "  Page:     $url\n";
echo "  Email:    $email\n";
echo "  Password: $password\n\n";
echo "This password is shown only once. Change it after signing in: click your name at the top right.\n\n";
