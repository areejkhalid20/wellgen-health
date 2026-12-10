<?php
// Admin sign-in page.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

admin_headers();
if (current_admin()) {
    header('Location: index.php');
    exit;
}

// Only send people back to pages inside the admin panel
$next = (string) ($_GET['next'] ?? $_POST['next'] ?? '');
if (!preg_match('#^/admin/[A-Za-z0-9_\-./?=&%]*$#', $next) || str_contains($next, '//')) {
    $next = 'index.php';
}

$error = null;
$email = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $email = trim((string) ($_POST['email'] ?? ''));
    [$user, $error] = attempt_sign_in($email, (string) ($_POST['password'] ?? ''));
    if ($user) {
        header('Location: ' . $next);
        exit;
    }
}

$noAccounts = (int) db()->query('SELECT COUNT(*) FROM admin_users')->fetchColumn() === 0;

admin_page_start('Sign in');
?>
<div class="login-brand"><img src="assets/wellgen-logo-white.png" alt="WellGen Health" width="148" height="80"><span>Bookings admin</span></div>
<?php if ($noAccounts): ?>
  <div class="flash info">No staff accounts yet. Create the first one with the command in <code>backend/README.md</code> (Module 5).</div>
<?php endif; ?>
<?php if ($error): ?><div class="flash error" role="alert"><?= h($error) ?></div><?php endif; ?>
<form method="post" class="card" autocomplete="on">
  <?= csrf_field() ?>
  <input type="hidden" name="next" value="<?= h($next) ?>">
  <label for="email" style="margin-top:0">Email</label>
  <input type="email" id="email" name="email" value="<?= h($email) ?>" autocomplete="username" required autofocus>
  <label for="password">Password</label>
  <input type="password" id="password" name="password" autocomplete="current-password" required>
  <div class="actions"><button class="btn" type="submit">Sign in</button></div>
  <p class="hint">Forgot your password? Ask an administrator to reset it.</p>
</form>
<?php admin_page_end();
