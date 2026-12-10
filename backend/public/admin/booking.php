<?php
// One booking: patient details, appointment, actions (confirm, decline, cancel, move, outcome), staff note and history.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin();
$id = (int) ($_GET['id'] ?? 0);
$b = load_booking($id, $me);
if (!$b) {
    http_response_code(404);
    admin_page_start('Booking not found', 'bookings', $me);
    echo '<div class="card"><h1>Booking not found</h1><p>It may belong to another clinic, or the link is wrong.</p><p><a href="bookings.php">Back to bookings</a></p></div>';
    admin_page_end();
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $note = trim((string) ($_POST['note'] ?? ''));
    if ($action === 'note') {
        db()->prepare('UPDATE bookings SET staff_note = ? WHERE id = ?')->execute([mb_substr($note, 0, 500), $id]);
        log_activity($me['id'], 'booking', $id, 'note', $note === '' ? 'Note cleared' : 'Note updated');
        flash('ok', 'Note saved.');
    } elseif ($action === 'reschedule') {
        [$ok, $msg] = reschedule_booking($b, $me, (string) ($_POST['provider'] ?? ''), (string) ($_POST['date'] ?? ''), (string) ($_POST['time'] ?? ''), !empty($_POST['notify']));
        flash($ok ? 'ok' : 'error', $msg);
        if (!$ok) { header('Location: booking.php?id=' . $id . '&move=1'); exit; }
    } elseif ($action === 'resend') {
        [$ok, $msg] = resend_status_email($b);
        log_activity($me['id'], 'booking', $id, 'email_resent', $ok ? 'Sent' : 'Failed');
        flash($ok ? 'ok' : 'error', $msg);
    } else {
        [$ok, $msg] = apply_booking_action($b, $action, $me, $note, $action !== 'cancel' || !empty($_POST['notify']));
        flash($ok ? 'ok' : 'error', $msg);
    }
    header('Location: booking.php?id=' . $id);
    exit;
}

$actions = allowed_actions($b);
$pdo = db();

// History: staff actions and emails, newest first
$st = $pdo->prepare("SELECT a.created_at, a.action, a.details, u.name AS who FROM activity_log a LEFT JOIN admin_users u ON u.id = a.admin_id WHERE a.entity = 'booking' AND a.entity_id = ?");
$st->execute([$id]);
$events = array_map(fn ($r) => ['at' => $r['created_at'], 'text' => ucfirst(str_replace('_', ' ', $r['action'])) . ($r['details'] !== '' ? ': ' . $r['details'] : ''), 'who' => $r['who'] ?? ($r['action'] === 'created' ? 'Website' : 'System')], $st->fetchAll());
$st = $pdo->prepare('SELECT created_at, template, recipient, status, error FROM email_log WHERE booking_id = ?');
$st->execute([$id]);
$lastPatientMailFailed = false;
foreach ($st->fetchAll() as $m) {
    $events[] = ['at' => $m['created_at'], 'text' => 'Email "' . str_replace('_', ' ', $m['template']) . '" to ' . $m['recipient'] . ($m['status'] === 'failed' ? ' FAILED: ' . $m['error'] : ''), 'who' => 'System', 'failed' => $m['status'] === 'failed'];
    if ($m['recipient'] === $b['email']) { $lastPatientMailFailed = $m['status'] === 'failed'; }
}
usort($events, fn ($x, $y) => strcmp($y['at'], $x['at']));

// Moving the booking: providers at this clinic, chosen provider/date, and its free times
$moving = in_array('reschedule', $actions, true) && isset($_GET['move']);
$clinicProviders = [];
$freeTimes = [];
$moveProvider = $b['provider_slug'];
$moveDate = $b['d'];
if ($moving) {
    $st = $pdo->prepare('SELECT slug, name FROM providers WHERE clinic_id = ? AND active = 1 AND accepts_bookings = 1 ORDER BY name');
    $st->execute([$b['clinic_id']]);
    $clinicProviders = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    $moveProvider = isset($clinicProviders[$_GET['p'] ?? '']) ? $_GET['p'] : $b['provider_slug'];
    $moveDate = parse_date((string) ($_GET['d'] ?? '')) ? (string) $_GET['d'] : $b['d'];
    $prov = find_provider($moveProvider);
    $freeTimes = $prov ? free_slots($prov, parse_date($moveDate)) : [];
}

$when = date_label($b['d']) . ' at ' . time_label($b['t']);
admin_page_start('Booking ' . $b['ref'], 'bookings', $me);
?>
<p><a href="bookings.php?tab=<?= $b['status'] === 'pending' ? 'pending' : 'all' ?>">← Bookings</a></p>
<h1><?= h($b['first_name'] . ' ' . $b['last_name']) ?> <?= status_badge($b['status']) ?></h1>
<p class="lead"><?= h($when) ?> · <?= h($b['provider_name']) ?> · <?= h($b['clinic_name']) ?> · Booking code <b><?= h($b['ref']) ?></b></p>

<div class="cols">
  <div>
    <?php if ($b['status'] === 'pending'): ?>
      <div class="card" style="border-color:var(--amber)">
        <h2>Waiting for a decision</h2>
        <p>Requested <?= h(ago($b['created_at'])) ?>. If nobody responds, it expires <b><?= h(expires_in($b)) ?></b> (<?= h(date('l \a\t g:i A', expires_at($b))) ?>) and the patient is asked to choose a new time.</p>
        <form method="post">
          <?= csrf_field() ?>
          <label for="note-c">Note for the team (optional, not sent to the patient)</label>
          <input type="text" id="note-c" name="note" maxlength="500" value="<?= h($b['staff_note']) ?>">
          <div class="actions">
            <button class="btn" name="action" value="confirm" type="submit">Confirm appointment</button>
            <button class="btn quiet" name="action" value="decline" type="submit" onclick="return confirm('Decline this request? The patient will be emailed to choose another time, and the time will be released.')">Decline</button>
            <a class="btn quiet" href="booking.php?id=<?= $id ?>&amp;move=1#move">Offer a different time</a>
          </div>
          <p class="hint">Confirming emails the patient that the appointment is confirmed. Declining emails them to choose another time.</p>
        </form>
      </div>
    <?php endif; ?>

    <?php if ($moving): ?>
      <div class="card" id="move">
        <h2>Move to a different time</h2>
        <form method="get" class="filters" style="margin-bottom:6px">
          <input type="hidden" name="id" value="<?= $id ?>"><input type="hidden" name="move" value="1">
          <div><label for="mp">Provider</label><select id="mp" name="p" onchange="this.form.submit()"><?php foreach ($clinicProviders as $slug => $name): ?><option value="<?= h($slug) ?>"<?= $slug === $moveProvider ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?></select></div>
          <div><label for="md">Date</label><input type="date" id="md" name="d" value="<?= h($moveDate) ?>" min="<?= date('Y-m-d') ?>" onchange="this.form.submit()"></div>
          <noscript><button class="btn small">Show times</button></noscript>
        </form>
        <form method="post">
          <?= csrf_field() ?><input type="hidden" name="action" value="reschedule"><input type="hidden" name="provider" value="<?= h($moveProvider) ?>"><input type="hidden" name="date" value="<?= h($moveDate) ?>">
          <?php if (!$freeTimes): ?>
            <p class="muted">No free times on <?= h(date_label($moveDate)) ?>. Try another date.</p>
          <?php else: ?>
            <label>Free times on <?= h(date_label($moveDate)) ?></label>
            <div class="slotpick">
              <?php foreach ($freeTimes as $t): ?><label><input type="radio" name="time" value="<?= h($t) ?>" required><span><?= h(time_label($t)) ?></span></label><?php endforeach; ?>
            </div>
            <label class="check"><input type="checkbox" name="notify" value="1" checked> Email the patient about the new time</label>
            <div class="actions"><button class="btn" type="submit">Move appointment</button><a href="booking.php?id=<?= $id ?>">Cancel</a></div>
            <?php if ($b['status'] === 'pending'): ?><p class="hint">The request stays pending after moving. Confirm it afterwards.</p><?php endif; ?>
          <?php endif; ?>
        </form>
      </div>
    <?php endif; ?>

    <div class="card">
      <h2>Patient</h2>
      <dl class="facts">
        <dt>Name</dt><dd><?= h($b['first_name'] . ' ' . $b['last_name']) ?></dd>
        <dt>Phone</dt><dd><a href="tel:<?= h(preg_replace('/[^\d+]/', '', $b['phone'])) ?>"><?= h($b['phone']) ?></a><?= $b['sms_opt_in'] ? ' <span class="badge">OK to text</span>' : '' ?></dd>
        <dt>Email</dt><dd><a href="mailto:<?= h($b['email']) ?>"><?= h($b['email']) ?></a></dd>
        <dt>Reason for visit</dt><dd><?= $b['reason'] !== '' ? nl2br(h($b['reason'])) : '<span class="muted">Not given</span>' ?></dd>
      </dl>
    </div>

    <div class="card">
      <h2>Appointment</h2>
      <dl class="facts">
        <dt>When</dt><dd><?= h($when) ?></dd>
        <dt>Provider</dt><dd><?= h($b['provider_name'] . ($b['credentials'] ? ', ' . $b['credentials'] : '')) ?></dd>
        <dt>Clinic</dt><dd><?= h($b['clinic_name']) ?> · <?= h($b['clinic_phone']) ?></dd>
        <dt>Requested</dt><dd><?= h(date('M j, Y g:i A', strtotime($b['created_at']))) ?></dd>
        <?php if ($b['confirmed_at']): ?><dt>Confirmed</dt><dd><?= h(date('M j, Y g:i A', strtotime($b['confirmed_at']))) ?></dd><?php endif; ?>
      </dl>

      <?php if ($b['status'] === 'confirmed'): ?>
        <div class="danger-zone">
          <?php if (in_array('complete', $actions, true)): ?>
            <form method="post" class="actions" style="margin-top:0">
              <?= csrf_field() ?>
              <span>Did the patient come?</span>
              <button class="btn small" name="action" value="complete">Yes, completed</button>
              <button class="btn small quiet" name="action" value="no_show">No-show</button>
            </form>
          <?php endif; ?>
          <div class="actions">
            <a class="btn small quiet" href="booking.php?id=<?= $id ?>&amp;move=1#move">Move to a different time</a>
          </div>
          <form method="post" onsubmit="return confirm('Cancel this appointment? The time will be released.')">
            <?= csrf_field() ?><input type="hidden" name="action" value="cancel">
            <label class="check"><input type="checkbox" name="notify" value="1" checked> Email the patient that it's cancelled</label>
            <div class="actions" style="margin-top:10px"><button class="btn small red" type="submit">Cancel appointment</button></div>
          </form>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <div>
    <form method="post" class="card">
      <h2>Team note</h2>
      <?= csrf_field() ?><input type="hidden" name="action" value="note">
      <textarea name="note" rows="3" maxlength="500" aria-label="Team note" placeholder="Visible to staff only. Never sent to the patient."><?= h($b['staff_note']) ?></textarea>
      <div class="actions" style="margin-top:10px"><button class="btn small quiet" type="submit">Save note</button></div>
    </form>

    <div class="card">
      <h2>History</h2>
      <?php if ($lastPatientMailFailed): ?>
        <div class="flash error" style="margin-bottom:10px">The last email to the patient failed.</div>
      <?php endif; ?>
      <ul class="timeline">
        <?php foreach ($events as $e): ?>
          <li<?= !empty($e['failed']) ? ' style="color:var(--red-dark)"' : '' ?>><?= h($e['text']) ?><small><?= h(date('M j, g:i A', strtotime($e['at']))) ?> · <?= h($e['who']) ?></small></li>
        <?php endforeach; ?>
      </ul>
      <?php if (in_array($b['status'], ['pending', 'confirmed', 'declined', 'cancelled', 'expired'], true)): ?>
        <form method="post" class="actions"><?= csrf_field() ?><input type="hidden" name="action" value="resend"><button class="btn small quiet" type="submit">Send the patient's latest email again</button></form>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php admin_page_end();
