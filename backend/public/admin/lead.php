<?php
// One call-back request: contact details, outcome buttons, team note and history.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin();
$id = (int) ($_GET['id'] ?? 0);
$lead = load_lead($id);
if (!$lead) {
    http_response_code(404);
    admin_page_start('Not found', 'leads', $me);
    echo '<div class="card"><h1>Call-back not found</h1><p><a href="leads.php">Back to call-backs</a></p></div>';
    admin_page_end();
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $action = (string) ($_POST['action'] ?? '');
    $note = trim((string) ($_POST['note'] ?? ''));
    if ($action === 'note') {
        db()->prepare('UPDATE leads SET staff_note = ? WHERE id = ?')->execute([mb_substr($note, 0, 500), $id]);
        log_activity($me['id'], 'lead', $id, 'note', $note === '' ? 'Note cleared' : 'Note updated');
        flash('ok', 'Note saved.');
    } elseif (isset(LEAD_LABELS[$action]) && $action !== $lead['status']) {
        db()->prepare('UPDATE leads SET status = ? WHERE id = ?')->execute([$action, $id]);
        log_activity($me['id'], 'lead', $id, $action, $note);
        if ($note !== '') {
            db()->prepare('UPDATE leads SET staff_note = ? WHERE id = ?')->execute([mb_substr($note, 0, 500), $id]);
        }
        flash('ok', 'Marked as ' . strtolower(LEAD_LABELS[$action]) . '.');
        if ($action !== 'new') { // back to the list for the next call
            header('Location: leads.php');
            exit;
        }
    }
    header('Location: lead.php?id=' . $id);
    exit;
}

$st = db()->prepare("SELECT a.created_at, a.action, a.details, u.name AS who FROM activity_log a LEFT JOIN admin_users u ON u.id = a.admin_id WHERE a.entity = 'lead' AND a.entity_id = ?");
$st->execute([$id]);
$events = array_map(fn ($r) => ['at' => $r['created_at'], 'text' => ucfirst(str_replace('_', ' ', $r['action'])) . ($r['details'] !== '' ? ': ' . $r['details'] : ''), 'who' => $r['who'] ?? 'Website'], $st->fetchAll());
$st = db()->prepare('SELECT created_at, template, recipient, status, error FROM email_log WHERE lead_id = ?');
$st->execute([$id]);
foreach ($st->fetchAll() as $m) {
    $events[] = ['at' => $m['created_at'], 'text' => 'Email "' . str_replace('_', ' ', $m['template']) . '" to ' . $m['recipient'] . ($m['status'] === 'failed' ? ' FAILED: ' . $m['error'] : ''), 'who' => 'System', 'failed' => $m['status'] === 'failed'];
}
usort($events, fn ($x, $y) => strcmp($y['at'], $x['at']));
$tel = fn (string $n) => 'tel:' . preg_replace('/[^\d+]/', '', $n);

admin_page_start('Call-back: ' . $lead['full_name'], 'leads', $me);
?>
<p><a href="leads.php">← Call-backs</a></p>
<h1><?= h($lead['full_name']) ?> <?= lead_badge($lead['status']) ?></h1>
<p class="lead">Call on <?= h($lead['d'] ? date_label($lead['d']) : '') ?> around <?= h($lead['preferred_slot']) ?> (Central Time) · requested <?= h(ago($lead['created_at'])) ?></p>

<div class="cols">
  <div>
    <div class="card">
      <h2>Contact</h2>
      <dl class="facts">
        <dt>Mobile</dt><dd><a href="<?= h($tel($lead['mobile'])) ?>"><?= h($lead['mobile']) ?></a></dd>
        <?php if ($lead['landline'] !== ''): ?><dt>Landline</dt><dd><a href="<?= h($tel($lead['landline'])) ?>"><?= h($lead['landline']) ?></a></dd><?php endif; ?>
        <dt>Email</dt><dd><a href="mailto:<?= h($lead['email']) ?>"><?= h($lead['email']) ?></a></dd>
      </dl>
    </div>

    <form method="post" class="card">
      <h2>After the call</h2>
      <?= csrf_field() ?>
      <label for="note-o" style="margin-top:0">Note (optional)</label>
      <input type="text" id="note-o" name="note" maxlength="500" placeholder="For example: booked for Dec 15 at THR Dallas, or no answer, left voicemail">
      <div class="actions">
        <?php if ($lead['status'] !== 'booked'): ?><button class="btn" name="action" value="booked">Booked an appointment</button><?php endif; ?>
        <?php if ($lead['status'] !== 'called'): ?><button class="btn quiet" name="action" value="called">Called, follow up later</button><?php endif; ?>
        <?php if ($lead['status'] !== 'not_interested'): ?><button class="btn quiet" name="action" value="not_interested">Not interested</button><?php endif; ?>
        <?php if ($lead['status'] !== 'new'): ?><button class="btn quiet" name="action" value="new">Back to "To call"</button><?php endif; ?>
      </div>
      <p class="hint">No email is sent to the person for these. To book them in, use the website's booking page or your clinic system.</p>
    </form>
  </div>

  <div>
    <form method="post" class="card">
      <h2>Team note</h2>
      <?= csrf_field() ?><input type="hidden" name="action" value="note">
      <textarea name="note" rows="3" maxlength="500" aria-label="Team note"><?= h($lead['staff_note']) ?></textarea>
      <div class="actions" style="margin-top:10px"><button class="btn small quiet" type="submit">Save note</button></div>
    </form>
    <div class="card">
      <h2>History</h2>
      <ul class="timeline">
        <?php foreach ($events as $e): ?>
          <li<?= !empty($e['failed']) ? ' style="color:var(--red-dark)"' : '' ?>><?= h($e['text']) ?><small><?= h(date('M j, g:i A', strtotime($e['at']))) ?> · <?= h($e['who']) ?></small></li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>
<?php admin_page_end();
