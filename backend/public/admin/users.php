<?php
// Staff accounts (administrators only): add people, reset passwords, change role or clinic, switch accounts off.
// New and reset passwords are shown once on screen, to pass on to the person; they change it under "Your account".

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin('admin');
$pdo = db();
$clinics = $pdo->query('SELECT id, name FROM clinics ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);

$showPassword = null;   // [name, email, password] shown once after create/reset
$formError = null;
$old = ['name' => '', 'email' => '', 'role' => 'staff', 'clinic_id' => ''];

function admin_count(PDO $pdo): int
{
    return (int) $pdo->query("SELECT COUNT(*) FROM admin_users WHERE role = 'admin' AND active = 1")->fetchColumn();
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $id = (int) ($_POST['id'] ?? 0);
    $st = $pdo->prepare('SELECT * FROM admin_users WHERE id = ?');
    $st->execute([$id]);
    $target = $st->fetch() ?: null;

    if ($action === 'create') {
        $old = ['name' => trim((string) $_POST['name']), 'email' => trim((string) $_POST['email']), 'role' => (string) $_POST['role'], 'clinic_id' => (string) ($_POST['clinic_id'] ?? '')];
        $password = generate_password();
        try {
            $clinicId = $old['clinic_id'] !== '' && isset($clinics[(int) $old['clinic_id']]) ? (int) $old['clinic_id'] : null;
            $newId = create_admin_user($old['name'], $old['email'], $password, $old['role'], $clinicId);
            log_activity($me['id'], 'user', $newId, 'created', $old['email'] . ' as ' . $old['role']);
            $showPassword = [$old['name'], mb_strtolower($old['email']), $password];
            $old = ['name' => '', 'email' => '', 'role' => 'staff', 'clinic_id' => ''];
        } catch (InvalidArgumentException $e) {
            $formError = $e->getMessage();
        }
    } elseif ($target && $action === 'reset') {
        $password = generate_password();
        set_password($id, $password);
        log_activity($me['id'], 'user', $id, 'password_reset', 'By ' . $me['email']);
        $showPassword = [$target['name'], $target['email'], $password];
    } elseif ($target && $action === 'unlock') {
        $pdo->prepare('UPDATE admin_users SET failed_logins = 0, locked_until = NULL WHERE id = ?')->execute([$id]);
        log_activity($me['id'], 'user', $id, 'unlocked');
        flash('ok', $target['name'] . ' can sign in again.');
        header('Location: users.php'); exit;
    } elseif ($target && in_array($action, ['deactivate', 'activate'], true)) {
        if ($action === 'deactivate' && $id === $me['id']) {
            flash('error', "You can't switch off your own account.");
        } elseif ($action === 'deactivate' && $target['role'] === 'admin' && admin_count($pdo) <= 1) {
            flash('error', 'There must always be at least one active administrator.');
        } else {
            $pdo->prepare('UPDATE admin_users SET active = ? WHERE id = ?')->execute([$action === 'activate' ? 1 : 0, $id]);
            log_activity($me['id'], 'user', $id, $action === 'activate' ? 'activated' : 'deactivated');
            flash('ok', $target['name'] . ($action === 'activate' ? ' can sign in again.' : " can no longer sign in. Their history is kept."));
        }
        header('Location: users.php'); exit;
    } elseif ($target && $action === 'update') {
        $role = in_array($_POST['role'] ?? '', ['admin', 'staff'], true) ? $_POST['role'] : $target['role'];
        $clinicId = ($_POST['clinic_id'] ?? '') !== '' && isset($clinics[(int) $_POST['clinic_id']]) ? (int) $_POST['clinic_id'] : null;
        $name = trim((string) ($_POST['name'] ?? $target['name']));
        $email = mb_strtolower(trim((string) ($_POST['email'] ?? $target['email'])));
        $dup = $pdo->prepare('SELECT COUNT(*) FROM admin_users WHERE email = ? AND id <> ?');
        $dup->execute([$email, $id]);
        if ($name === '') {
            flash('error', 'Please enter a name.');
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Please enter a valid email address.');
        } elseif ((int) $dup->fetchColumn() > 0) {
            flash('error', 'There is already an account with that email.');
        } elseif ($target['role'] === 'admin' && $role !== 'admin' && admin_count($pdo) <= 1) {
            flash('error', 'There must always be at least one active administrator.');
        } else {
            $pdo->prepare('UPDATE admin_users SET name = ?, email = ?, role = ?, clinic_id = ? WHERE id = ?')->execute([$name, $email, $role, $clinicId, $id]);
            $changes = [];
            if ($email !== $target['email']) $changes[] = "email {$target['email']} → $email";
            if ($name !== $target['name']) $changes[] = "name {$target['name']} → $name";
            $changes[] = "role $role, clinic " . ($clinicId ? $clinics[$clinicId] : 'all');
            log_activity($me['id'], 'user', $id, 'updated', implode('; ', $changes));
            flash('ok', 'Saved changes for ' . $name . ($email !== $target['email'] ? ". They now sign in with $email." : '.'));
            header('Location: users.php'); exit;
        }
        header('Location: users.php?edit=' . $id); exit;
    }
}

$users = $pdo->query('SELECT a.*, c.name AS clinic_name FROM admin_users a LEFT JOIN clinics c ON c.id = a.clinic_id ORDER BY a.active DESC, a.role, a.name')->fetchAll();
$editId = (int) ($_GET['edit'] ?? 0);

admin_page_start('Staff accounts', 'users', $me);
?>
<h1>Staff accounts</h1>
<p class="lead">Everyone who can sign in to this admin panel. Administrators can also manage these accounts.</p>

<?php if ($showPassword): ?>
  <div class="card" style="border-color:var(--brand)">
    <h2>Password for <?= h($showPassword[0]) ?></h2>
    <p>Give <?= h($showPassword[0]) ?> these sign-in details. <b>The password is shown only this once.</b> They can change it under their name at the top right after signing in.</p>
    <p>Email: <b><?= h($showPassword[1]) ?></b><br>Password: <span class="secret"><?= h($showPassword[2]) ?></span></p>
    <p class="hint">Sign-in page: <?= h(rtrim(env('ADMIN_URL', 'http://localhost:8000/admin/'), '/')) ?>/login.php</p>
  </div>
<?php endif; ?>

<div class="card">
  <table class="list">
    <thead><tr><th>Name</th><th>Email</th><th>Role</th><th>Clinic</th><th>Last sign-in</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($users as $u): $locked = $u['locked_until'] && strtotime($u['locked_until']) > time(); ?>
      <tr>
        <?php if ($editId === (int) $u['id']): ?>
          <td colspan="6">
            <form method="post" style="display:flex;gap:8px;align-items:center;flex-wrap:wrap">
              <?= csrf_field() ?><input type="hidden" name="action" value="update"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>">
              <input type="text" name="name" value="<?= h($u['name']) ?>" aria-label="Name" required style="width:180px">
              <input type="email" name="email" value="<?= h($u['email']) ?>" aria-label="Email" required style="width:250px">
              <select name="role" style="width:auto"><option value="staff"<?= $u['role'] === 'staff' ? ' selected' : '' ?>>Staff</option><option value="admin"<?= $u['role'] === 'admin' ? ' selected' : '' ?>>Administrator</option></select>
              <select name="clinic_id" style="width:auto"><option value="">All clinics</option><?php foreach ($clinics as $cid => $cname): ?><option value="<?= $cid ?>"<?= (int) $u['clinic_id'] === $cid ? ' selected' : '' ?>><?= h($cname) ?></option><?php endforeach; ?></select>
              <button class="btn small" type="submit">Save</button> <a href="users.php">Cancel</a>
            </form>
          </td>
        <?php else: ?>
          <td><b><?= h($u['name']) ?></b><?= (int) $u['id'] === $me['id'] ? ' <span class="muted">(you)</span>' : '' ?></td>
          <td><?= h($u['email']) ?></td>
          <td>
            <?= $u['role'] === 'admin' ? '<span class="badge admin">Administrator</span>' : '<span class="badge">Staff</span>' ?>
            <?= !$u['active'] ? ' <span class="badge off">Switched off</span>' : '' ?>
            <?= $locked ? ' <span class="badge locked">Locked</span>' : '' ?>
          </td>
          <td><?= h($u['clinic_name'] ?? 'All clinics') ?></td>
          <td class="muted"><?= $u['last_login_at'] ? h(date('M j, g:i A', strtotime($u['last_login_at']))) : 'Never' ?></td>
          <td style="white-space:nowrap;text-align:right">
            <a class="btn small quiet" href="?edit=<?= (int) $u['id'] ?>">Edit</a>
            <?php if ($locked): ?>
              <form class="inline" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="unlock"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="btn small quiet">Unlock</button></form>
            <?php endif; ?>
            <form class="inline" method="post" onsubmit="return confirm('Make a new password for <?= h(addslashes($u['name'])) ?>? Their old password stops working.')"><?= csrf_field() ?><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="btn small quiet">Reset password</button></form>
            <?php if ((int) $u['id'] !== $me['id']): ?>
              <form class="inline" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="<?= $u['active'] ? 'deactivate' : 'activate' ?>"><input type="hidden" name="id" value="<?= (int) $u['id'] ?>"><button class="btn small quiet"><?= $u['active'] ? 'Switch off' : 'Switch on' ?></button></form>
            <?php endif; ?>
          </td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
</div>

<form method="post" class="card" style="max-width:720px">
  <h2>Add a staff member</h2>
  <?php if ($formError): ?><div class="flash error"><?= h($formError) ?></div><?php endif; ?>
  <?= csrf_field() ?><input type="hidden" name="action" value="create">
  <div class="row2">
    <div><label for="name">Name</label><input type="text" id="name" name="name" value="<?= h($old['name']) ?>" required></div>
    <div><label for="email">Email</label><input type="email" id="email" name="email" value="<?= h($old['email']) ?>" required></div>
  </div>
  <div class="row2">
    <div><label for="role">Role</label>
      <select id="role" name="role"><option value="staff"<?= $old['role'] === 'staff' ? ' selected' : '' ?>>Staff</option><option value="admin"<?= $old['role'] === 'admin' ? ' selected' : '' ?>>Administrator</option></select></div>
    <div><label for="clinic_id">Clinic</label>
      <select id="clinic_id" name="clinic_id"><option value="">All clinics</option><?php foreach ($clinics as $cid => $cname): ?><option value="<?= $cid ?>"<?= $old['clinic_id'] === (string) $cid ? ' selected' : '' ?>><?= h($cname) ?> only</option><?php endforeach; ?></select></div>
  </div>
  <p class="hint">Staff work with bookings and call-backs. Administrators can also manage staff accounts. Staff limited to one clinic only see that clinic's bookings.<br>A password is made for them and shown once after you click Add.</p>
  <div class="actions"><button class="btn" type="submit">Add staff member</button></div>
</form>
<?php admin_page_end();
