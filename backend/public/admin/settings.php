<?php
// Hours & days off: each clinic's hours at a glance, and upcoming days off (holidays, closures, provider leave).
// Administrators edit hours (settings-clinic.php). Everyone can add days off; clinic-limited staff only for their clinic.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';
require __DIR__ . '/../../src/settings.php';

$me = require_admin();
$pdo = db();
$isAdmin = $me['role'] === 'admin';
$myClinic = $me['clinic_id'] ? (int) $me['clinic_id'] : null;

$clinics = $pdo->query('SELECT id, name, slot_minutes FROM clinics WHERE active = 1 ORDER BY id')->fetchAll();
$clinicNames = array_column($clinics, 'name', 'id');
$providers = $pdo->query('SELECT id, name, clinic_id FROM providers WHERE active = 1 AND clinic_id IS NOT NULL ORDER BY name')->fetchAll();
$providerById = array_column($providers, null, 'id');

/** Turns the scope field ("all", "c3", "p12") into [clinicId, providerId]; null if not allowed for this person. */
$parseScope = function (string $scope) use ($myClinic, $clinicNames, $providerById): ?array {
    if ($scope === 'all') return $myClinic ? null : [null, null];
    if (preg_match('/^c(\d+)$/', $scope, $m) && isset($clinicNames[(int) $m[1]])) {
        return (!$myClinic || $myClinic === (int) $m[1]) ? [(int) $m[1], null] : null;
    }
    if (preg_match('/^p(\d+)$/', $scope, $m) && isset($providerById[(int) $m[1]])) {
        $p = $providerById[(int) $m[1]];
        return (!$myClinic || $myClinic === (int) $p['clinic_id']) ? [(int) $p['clinic_id'], (int) $p['id']] : null;
    }
    return null;
};

$warning = null;   // bookings that clash with a day off about to be added
$old = ['from' => '', 'to' => '', 'scope' => $myClinic ? "c$myClinic" : 'all', 'reason' => ''];
$formError = null;

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'add_off') {
        $old = ['from' => (string) ($_POST['from'] ?? ''), 'to' => (string) ($_POST['to'] ?? ''), 'scope' => (string) ($_POST['scope'] ?? ''), 'reason' => trim((string) ($_POST['reason'] ?? ''))];
        $from = parse_date($old['from']);
        $to = $old['to'] === '' ? $from : parse_date($old['to']); // empty "Last day" = a single day
        $scope = $parseScope($old['scope']);
        if (!$from) $formError = 'Please choose the first day off.';
        elseif (!$to || $to < $from) $formError = 'The last day must be on or after the first day.';
        elseif ($from < new DateTimeImmutable('today')) $formError = 'Days off must be today or later.';
        elseif ($from->diff($to)->days > 92) $formError = 'Please add at most three months at a time.';
        elseif (!$scope) $formError = 'Please choose who the day off is for.';
        else {
            [$clinicId, $providerId] = $scope;
            $lastDay = $to->format('Y-m-d');
            $clashes = bookings_on_days_off($old['from'], $lastDay, $clinicId, $providerId);
            if ($clashes && empty($_POST['confirm'])) {
                $warning = $clashes;
            } else {
                $ins = $pdo->prepare('INSERT INTO blocked_dates (clinic_id, provider_id, blocked_on, reason) VALUES (?, ?, ?, ?)');
                for ($d = $from; $d <= $to; $d = $d->modify('+1 day')) {
                    $ins->execute([$providerId ? null : $clinicId, $providerId, $d->format('Y-m-d'), mb_substr($old['reason'], 0, 160)]);
                }
                $who = $providerId ? $providerById[$providerId]['name'] : ($clinicId ? $clinicNames[$clinicId] : 'all clinics');
                $range = $old['from'] === $lastDay ? date_label($old['from']) : date_label($old['from']) . ' to ' . date_label($lastDay);
                log_activity($me['id'], 'setting', 0, 'day_off_added', "$who: $range" . ($old['reason'] ? " ({$old['reason']})" : ''));
                flash('ok', "Day off added for $who: $range." . ($clashes ? ' ' . count($clashes) . ' existing booking' . (count($clashes) === 1 ? ' is' : 's are') . ' still on those days. Please move or cancel them.' : ''));
                header('Location: settings.php');
                exit;
            }
        }
    } elseif ($action === 'remove_off') {
        $ids = array_filter(array_map('intval', explode(',', (string) ($_POST['ids'] ?? ''))));
        if ($ids) {
            $in = implode(',', array_fill(0, count($ids), '?'));
            $st = $pdo->prepare("SELECT b.*, COALESCE(b.clinic_id, p.clinic_id) AS eff_clinic FROM blocked_dates b LEFT JOIN providers p ON p.id = b.provider_id WHERE b.id IN ($in)");
            $st->execute($ids);
            $rows = $st->fetchAll();
            $allowed = array_filter($rows, fn ($r) => !$myClinic || (int) $r['eff_clinic'] === $myClinic);
            if (count($allowed) === count($rows) && $rows) {
                $pdo->prepare("DELETE FROM blocked_dates WHERE id IN ($in)")->execute($ids);
                log_activity($me['id'], 'setting', 0, 'day_off_removed', count($rows) . ' day(s) from ' . $rows[0]['blocked_on']);
                flash('ok', 'Day off removed. Those days can be booked again.');
            } else {
                flash('error', "You can only remove days off for your own clinic.");
            }
        }
        header('Location: settings.php');
        exit;
    }
}

// Upcoming days off, grouped into runs of consecutive days with the same scope and reason
$rows = $pdo->query("SELECT b.id, DATE_FORMAT(b.blocked_on, '%Y-%m-%d') d, b.clinic_id, b.provider_id, b.reason, COALESCE(b.clinic_id, p.clinic_id) AS eff_clinic
                       FROM blocked_dates b LEFT JOIN providers p ON p.id = b.provider_id
                      WHERE b.blocked_on >= CURDATE() ORDER BY b.clinic_id IS NOT NULL, b.clinic_id, b.provider_id, b.reason, b.blocked_on")->fetchAll();
$groups = [];
foreach ($rows as $r) {
    $key = ($r['clinic_id'] ?? '-') . '|' . ($r['provider_id'] ?? '-') . '|' . $r['reason'];
    $last = array_key_last($groups);
    if ($last !== null && $groups[$last]['key'] === $key && date('Y-m-d', strtotime($groups[$last]['to'] . ' +1 day')) === $r['d']) {
        $groups[$last]['to'] = $r['d'];
        $groups[$last]['ids'][] = (int) $r['id'];
    } else {
        $groups[] = ['key' => $key, 'from' => $r['d'], 'to' => $r['d'], 'ids' => [(int) $r['id']], 'clinic_id' => $r['clinic_id'], 'provider_id' => $r['provider_id'], 'reason' => $r['reason'], 'eff_clinic' => $r['eff_clinic']];
    }
}
usort($groups, fn ($a, $b) => strcmp($a['from'], $b['from']));
if ($myClinic) {
    $groups = array_values(array_filter($groups, fn ($g) => $g['eff_clinic'] === null || (int) $g['eff_clinic'] === $myClinic));
}

admin_page_start('Hours & days off', 'settings', $me);
?>
<h1>Hours &amp; days off</h1>
<p class="lead">When patients can book online. Changes apply to the booking form straight away. Existing bookings are never moved or cancelled automatically.</p>

<div class="card">
  <h2>Opening hours</h2>
  <table class="list">
    <thead><tr><th>Clinic</th><th>Hours</th><th>Appointment length</th><th></th></tr></thead>
    <tbody>
    <?php foreach ($clinics as $c): if ($myClinic && $myClinic !== (int) $c['id']) continue;
      $own = $pdo->prepare('SELECT COUNT(DISTINCT provider_id) FROM working_hours WHERE clinic_id = ? AND provider_id IS NOT NULL');
      $own->execute([$c['id']]); $ownCount = (int) $own->fetchColumn(); ?>
      <tr>
        <td><b><?= h($c['name']) ?></b><?= $ownCount ? '<br><span class="muted" style="font-size:13px">' . $ownCount . ' provider' . ($ownCount === 1 ? ' has' : 's have') . ' own hours</span>' : '' ?></td>
        <td><?= h(hours_summary(load_hours((int) $c['id']))) ?></td>
        <td><?= (int) $c['slot_minutes'] ?> minutes</td>
        <td style="text-align:right"><?php if ($isAdmin): ?><a class="btn small quiet" href="settings-clinic.php?id=<?= (int) $c['id'] ?>">Edit</a><?php endif; ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if (!$isAdmin): ?><p class="hint">Only administrators can change opening hours.</p><?php endif; ?>
</div>

<?php if ($warning): ?>
  <div class="card" style="border-color:var(--amber)">
    <h2><?= count($warning) ?> booking<?= count($warning) === 1 ? ' is' : 's are' ?> already on <?= $old['to'] === '' || $old['from'] === $old['to'] ? 'that day' : 'those days' ?></h2>
    <p>Adding the day off stops new bookings, but these stay as they are. After adding it, open each one to move or cancel it. The patient is emailed when you do.</p>
    <?= affected_list($warning) ?>
    <form method="post" class="actions">
      <?= csrf_field() ?><input type="hidden" name="action" value="add_off"><input type="hidden" name="confirm" value="1">
      <?php foreach (['from', 'to', 'scope', 'reason'] as $k): ?><input type="hidden" name="<?= $k ?>" value="<?= h($old[$k]) ?>"><?php endforeach; ?>
      <button class="btn" type="submit">Add the day off anyway</button>
      <a href="settings.php">Don't add it</a>
    </form>
  </div>
<?php endif; ?>

<div class="cols">
  <div class="card">
    <h2>Upcoming days off</h2>
    <?php if (!$groups): ?>
      <p class="muted">None. Add holidays, clinic closures or a provider's leave here.</p>
    <?php else: ?>
      <table class="list">
        <thead><tr><th>When</th><th>Who</th><th>Reason</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($groups as $g):
          $who = $g['provider_id'] ? ($providerById[$g['provider_id']]['name'] ?? 'Provider') : ($g['clinic_id'] ? ($clinicNames[$g['clinic_id']] ?? 'Clinic') : 'All clinics');
          $when = $g['from'] === $g['to'] ? date('D, M j, Y', strtotime($g['from'])) : date('M j', strtotime($g['from'])) . ' – ' . date('M j, Y', strtotime($g['to']));
          $canRemove = !$myClinic || ($g['eff_clinic'] !== null && (int) $g['eff_clinic'] === $myClinic); ?>
          <tr>
            <td><b><?= h($when) ?></b><?= count($g['ids']) > 1 ? '<br><span class="muted" style="font-size:13px">' . count($g['ids']) . ' days</span>' : '' ?></td>
            <td><?= h($who) ?></td>
            <td class="muted"><?= h($g['reason']) ?></td>
            <td style="text-align:right"><?php if ($canRemove): ?>
              <form class="inline" method="post" onsubmit="return confirm('Remove this day off? Patients will be able to book those days again.')"><?= csrf_field() ?><input type="hidden" name="action" value="remove_off"><input type="hidden" name="ids" value="<?= h(implode(',', $g['ids'])) ?>"><button class="btn small quiet">Remove</button></form>
            <?php endif; ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    <?php endif; ?>
  </div>

  <form method="post" class="card">
    <h2>Add a day off</h2>
    <?php if ($formError): ?><div class="flash error"><?= h($formError) ?></div><?php endif; ?>
    <?= csrf_field() ?><input type="hidden" name="action" value="add_off">
    <div class="row2">
      <div><label for="from" style="margin-top:0">First day</label><input type="date" id="from" name="from" value="<?= h($old['from']) ?>" min="<?= date('Y-m-d') ?>" required></div>
      <div><label for="to" style="margin-top:0">Last day</label><input type="date" id="to" name="to" value="<?= h($old['to']) ?>" min="<?= date('Y-m-d') ?>"></div>
    </div>
    <p class="hint">Leave "Last day" empty for a single day.</p>
    <label for="scope">For</label>
    <select id="scope" name="scope" required>
      <?php if (!$myClinic): ?><option value="all"<?= $old['scope'] === 'all' ? ' selected' : '' ?>>All clinics (e.g. a public holiday)</option><?php endif; ?>
      <?php foreach ($clinics as $c): if ($myClinic && $myClinic !== (int) $c['id']) continue; ?>
        <optgroup label="<?= h($c['name']) ?>">
          <option value="c<?= (int) $c['id'] ?>"<?= $old['scope'] === 'c' . $c['id'] ? ' selected' : '' ?>>Whole clinic: <?= h($c['name']) ?></option>
          <?php foreach ($providers as $p): if ((int) $p['clinic_id'] !== (int) $c['id']) continue; ?>
            <option value="p<?= (int) $p['id'] ?>"<?= $old['scope'] === 'p' . $p['id'] ? ' selected' : '' ?>><?= h($p['name']) ?> only</option>
          <?php endforeach; ?>
        </optgroup>
      <?php endforeach; ?>
    </select>
    <label for="reason">Reason (optional, staff only)</label>
    <input type="text" id="reason" name="reason" maxlength="160" value="<?= h($old['reason']) ?>" placeholder="e.g. Christmas Day, staff training, annual leave">
    <div class="actions"><button class="btn" type="submit">Add day off</button></div>
  </form>
</div>
<?php admin_page_end();
