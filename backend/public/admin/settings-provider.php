<?php
// A provider's own hours (administrators only). Without own hours, the provider follows the clinic's hours.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';
require __DIR__ . '/../../src/settings.php';

$me = require_admin('admin');
$pdo = db();
$id = (int) ($_GET['id'] ?? 0);
$st = $pdo->prepare('SELECT p.*, c.name AS clinic_name, c.slot_minutes FROM providers p JOIN clinics c ON c.id = p.clinic_id WHERE p.id = ?');
$st->execute([$id]);
$p = $st->fetch();
if (!$p) {
    http_response_code(404);
    admin_page_start('Not found', 'settings', $me);
    echo '<div class="card"><h1>Provider not found</h1><p><a href="settings.php">Back</a></p></div>';
    admin_page_end();
    exit;
}
$clinicId = (int) $p['clinic_id'];
$clinicHours = load_hours($clinicId);
$own = has_own_hours($id);
$hours = $own ? load_hours($clinicId, $id) : $clinicHours;
$mode = $own ? 'own' : 'clinic';
$errors = [];
$warning = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $mode = ($_POST['mode'] ?? '') === 'own' ? 'own' : 'clinic';
    if ($mode === 'clinic') {
        $newHours = array_fill_keys(array_keys(WEEKDAYS), []);
        $effective = $clinicHours;
    } else {
        [$newHours, $errors] = hours_from_form($_POST);
        $effective = $newHours;
    }
    if (!$errors) {
        $clashes = bookings_outside_hours($clinicId, $id, $effective, (int) $p['slot_minutes']);
        if ($clashes && empty($_POST['confirm'])) {
            $warning = $clashes;
            $hours = $effective;
        } else {
            save_hours($clinicId, $id, $newHours);
            log_activity($me['id'], 'setting', $id, 'provider_hours_changed', $p['name'] . ': ' . ($mode === 'clinic' ? 'same as clinic' : hours_summary($newHours)));
            flash('ok', 'Hours saved for ' . $p['name'] . '.' . ($clashes ? ' ' . count($clashes) . ' existing booking' . (count($clashes) === 1 ? ' is' : 's are') . ' outside the new hours. Please move or cancel them.' : ''));
            header('Location: settings-clinic.php?id=' . $clinicId . '#providers');
            exit;
        }
    } else {
        $hours = $newHours; // show what was typed, with the errors
    }
}

admin_page_start('Hours: ' . $p['name'], 'settings', $me);
?>
<p><a href="settings-clinic.php?id=<?= $clinicId ?>#providers">← <?= h($p['clinic_name']) ?></a></p>
<h1><?= h($p['name']) ?></h1>
<p class="lead">When <?= h($p['name']) ?> can be booked online at <?= h($p['clinic_name']) ?>. The clinic's hours are <?= h(hours_summary($clinicHours)) ?>.</p>

<?php if ($warning): ?>
  <div class="card" style="border-color:var(--amber)">
    <h2><?= count($warning) ?> booking<?= count($warning) === 1 ? ' falls' : 's fall' ?> outside these hours</h2>
    <p>Saving won't move or cancel them. After saving, open each one to move or cancel it.</p>
    <?= affected_list($warning) ?>
  </div>
<?php endif; ?>

<form method="post" class="card">
  <?= csrf_field() ?>
  <?php if ($warning): ?><input type="hidden" name="confirm" value="1"><?php endif; ?>
  <label class="check" style="margin-top:0"><input type="radio" name="mode" value="clinic"<?= $mode === 'clinic' ? ' checked' : '' ?>> Same hours as the clinic</label>
  <label class="check"><input type="radio" name="mode" value="own"<?= $mode === 'own' ? ' checked' : '' ?>> Own hours</label>
  <div id="own" style="margin-top:12px">
    <?= hours_editor($hours, $errors) ?>
  </div>
  <div class="actions"><button class="btn" type="submit"><?= $warning ? 'Save anyway' : 'Save' ?></button> <a href="settings-clinic.php?id=<?= $clinicId ?>#providers">Cancel</a></div>
</form>
<script>
const own = document.getElementById('own');
const sync = () => { own.hidden = !document.querySelector('input[name=mode][value=own]').checked; };
document.querySelectorAll('input[name=mode]').forEach(r => r.addEventListener('change', sync)); sync();
</script>
<?php admin_page_end();
