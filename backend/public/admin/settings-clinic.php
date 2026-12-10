<?php
// One clinic's opening hours, appointment length and providers (administrators only).

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';
require __DIR__ . '/../../src/settings.php';

$me = require_admin('admin');
$pdo = db();
$id = (int) ($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT * FROM clinics WHERE id = ?');
$st->execute([$id]);
$clinic = $st->fetch();
if (!$clinic) {
    http_response_code(404);
    admin_page_start('Not found', 'settings', $me);
    echo '<div class="card"><h1>Clinic not found</h1><p><a href="settings.php">Back</a></p></div>';
    admin_page_end();
    exit;
}

$hours = load_hours($id);
$slot = (int) $clinic['slot_minutes'];
$errors = [];
$warning = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'hours') {
        [$newHours, $errors] = hours_from_form($_POST);
        $newSlot = in_array((int) ($_POST['slot'] ?? 0), SLOT_LENGTHS, true) ? (int) $_POST['slot'] : $slot;
        if (!$errors) {
            $clashes = bookings_outside_hours($id, null, $newHours, $newSlot);
            if ($clashes && empty($_POST['confirm'])) {
                $warning = $clashes;
                $hours = $newHours;
                $slot = $newSlot;
            } else {
                save_hours($id, null, $newHours);
                $pdo->prepare('UPDATE clinics SET slot_minutes = ? WHERE id = ?')->execute([$newSlot, $id]);
                log_activity($me['id'], 'setting', $id, 'hours_changed', $clinic['name'] . ': ' . hours_summary($newHours) . ", $newSlot-minute appointments");
                flash('ok', 'Hours saved for ' . $clinic['name'] . '.' . ($clashes ? ' ' . count($clashes) . ' existing booking' . (count($clashes) === 1 ? ' is' : 's are') . ' outside the new hours. Please move or cancel them.' : ''));
                header('Location: settings-clinic.php?id=' . $id);
                exit;
            }
        } else {
            $hours = $newHours; // show what was typed, with the errors
        }
    } elseif ($action === 'bookable') {
        $pid = (int) ($_POST['provider'] ?? 0);
        $on = !empty($_POST['on']) ? 1 : 0;
        $st = $pdo->prepare('UPDATE providers SET accepts_bookings = ? WHERE id = ? AND clinic_id = ?');
        $st->execute([$on, $pid, $id]);
        if ($st->rowCount()) {
            $name = $pdo->query('SELECT name FROM providers WHERE id = ' . $pid)->fetchColumn();
            log_activity($me['id'], 'setting', $pid, $on ? 'online_booking_on' : 'online_booking_off', (string) $name);
            flash('ok', $name . ($on ? ' can be booked online again.' : ' no longer shows on the online booking form. Existing bookings stay.'));
        }
        header('Location: settings-clinic.php?id=' . $id . '#providers');
        exit;
    }
}

$st = $pdo->prepare('SELECT p.id, p.name, p.credentials, p.accepts_bookings, (SELECT COUNT(*) FROM working_hours w WHERE w.provider_id = p.id) AS own FROM providers p WHERE p.clinic_id = ? AND p.active = 1 ORDER BY p.name');
$st->execute([$id]);
$providers = $st->fetchAll();

admin_page_start('Hours: ' . $clinic['name'], 'settings', $me);
?>
<p><a href="settings.php">← Hours &amp; days off</a></p>
<h1><?= h($clinic['name']) ?></h1>
<p class="lead">Opening hours for online booking, appointment length, and which providers can be booked online.</p>

<?php if ($warning): ?>
  <div class="card" style="border-color:var(--amber)">
    <h2><?= count($warning) ?> booking<?= count($warning) === 1 ? ' falls' : 's fall' ?> outside the new hours</h2>
    <p>Saving won't move or cancel them. After saving, open each one to move or cancel it. The patient is emailed when you do.</p>
    <?= affected_list($warning) ?>
  </div>
<?php endif; ?>

<form method="post" class="card">
  <h2>Opening hours</h2>
  <?= csrf_field() ?><input type="hidden" name="action" value="hours">
  <?php if ($warning): ?><input type="hidden" name="confirm" value="1"><?php endif; ?>
  <?= hours_editor($hours, $errors) ?>
  <label for="slot">Appointment length</label>
  <select id="slot" name="slot" style="max-width:220px">
    <?php foreach (SLOT_LENGTHS as $m): ?><option value="<?= $m ?>"<?= $m === $slot ? ' selected' : '' ?>><?= $m ?> minutes</option><?php endforeach; ?>
  </select>
  <p class="hint">Patients see a time every <?= $slot ?> minutes. Changing this doesn't affect bookings already made.</p>
  <div class="actions"><button class="btn" type="submit"><?= $warning ? 'Save anyway' : 'Save hours' ?></button><?php if ($warning): ?><a href="settings-clinic.php?id=<?= $id ?>">Discard changes</a><?php endif; ?></div>
</form>

<div class="card" id="providers">
  <h2>Providers</h2>
  <table class="list">
    <thead><tr><th>Provider</th><th>Hours</th><th>Online booking</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($providers as $p): ?>
      <tr>
        <td><b><?= h($p['name']) ?></b><?= $p['credentials'] ? ', ' . h($p['credentials']) : '' ?></td>
        <td><?= $p['own'] ? h(hours_summary(load_hours($id, (int) $p['id']))) : '<span class="muted">Same as the clinic</span>' ?></td>
        <td>
          <form class="inline" method="post"><?= csrf_field() ?><input type="hidden" name="action" value="bookable"><input type="hidden" name="provider" value="<?= (int) $p['id'] ?>">
            <?php if ($p['accepts_bookings']): ?>
              <span class="badge st-confirmed">On</span> <button class="btn small quiet" onclick="return confirm('Hide <?= h(addslashes($p['name'])) ?> from the online booking form? Existing bookings stay.')">Turn off</button>
            <?php else: ?>
              <span class="badge off">Off</span> <button class="btn small quiet" name="on" value="1">Turn on</button>
            <?php endif; ?>
          </form>
        </td>
        <td style="text-align:right"><a class="btn small quiet" href="settings-provider.php?id=<?= (int) $p['id'] ?>">Set own hours</a></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="hint">Turn online booking off for a provider who isn't taking new patients. Give a provider their own hours if they only work some days, e.g. Mondays and Wednesdays.</p>
</div>
<?php admin_page_end();
