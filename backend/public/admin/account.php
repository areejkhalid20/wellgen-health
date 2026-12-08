<?php
// Your account: change your own password.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin();
$errors = [];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $current = (string) ($_POST['current'] ?? '');
    $new = (string) ($_POST['new'] ?? '');
    $again = (string) ($_POST['again'] ?? '');

    $st = db()->prepare('SELECT password_hash FROM admin_users WHERE id = ?');
    $st->execute([$me['id']]);
    if (!password_verify($current, (string) $st->fetchColumn())) {
        $errors['current'] = 'Your current password is not correct.';
    } elseif ($p = password_problem($new, $me['email'])) {
        $errors['new'] = $p;
    } elseif ($new !== $again) {
        $errors['again'] = "The two new passwords don't match.";
    } elseif ($new === $current) {
        $errors['new'] = 'Choose a password different from your current one.';
    }
    if (!$errors) {
        set_password($me['id'], $new);
        session_regenerate_id(true);
        log_activity($me['id'], 'user', $me['id'], 'password_changed', 'Changed own password');
        flash('ok', 'Your password has been changed.');
        header('Location: account.php');
        exit;
    }
}

admin_page_start('Your account', 'account', $me);
?>
<h1>Your account</h1>
<p class="lead"><?= h($me['email']) ?> · <?= $me['role'] === 'admin' ? 'Administrator' : 'Staff' ?><?= $me['clinic_name'] ? ' · ' . h($me['clinic_name']) : '' ?></p>

<form method="post" class="card" style="max-width:520px">
  <h2>Change password</h2>
  <?= csrf_field() ?>
  <label for="current">Current password</label>
  <input type="password" id="current" name="current" autocomplete="current-password" required>
  <?php if (isset($errors['current'])): ?><p class="hint" style="color:var(--red-dark)"><?= h($errors['current']) ?></p><?php endif; ?>
  <label for="new">New password</label>
  <input type="password" id="new" name="new" autocomplete="new-password" minlength="<?= PASSWORD_MIN ?>" required>
  <p class="hint"<?= isset($errors['new']) ? ' style="color:var(--red-dark)"' : '' ?>><?= h($errors['new'] ?? 'At least ' . PASSWORD_MIN . ' characters. A few random words work well.') ?></p>
  <label for="again">New password again</label>
  <input type="password" id="again" name="again" autocomplete="new-password" required>
  <?php if (isset($errors['again'])): ?><p class="hint" style="color:var(--red-dark)"><?= h($errors['again']) ?></p><?php endif; ?>
  <div class="actions"><button class="btn" type="submit">Change password</button></div>
</form>
<?php admin_page_end();
