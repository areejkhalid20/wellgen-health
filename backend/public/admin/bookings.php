<?php
// Bookings list: tabs by status, filters by clinic / provider / date, and search.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin();
$pdo = db();

$tabs = [
    'pending' => ['Waiting for a decision', "b.status = 'pending'", 'b.appt_date, b.appt_time'],
    'today' => ['Today', "b.status = 'confirmed' AND b.appt_date = CURDATE()", 'b.appt_time'],
    'upcoming' => ['Upcoming', "b.status = 'confirmed' AND b.appt_date >= CURDATE()", 'b.appt_date, b.appt_time'],
    'outcome' => ['Needs an outcome', "b.status = 'confirmed' AND b.appt_date < CURDATE()", 'b.appt_date DESC, b.appt_time'],
    'past' => ['Completed & no-shows', "b.status IN ('completed','no_show')", 'b.appt_date DESC, b.appt_time DESC'],
    'closed' => ['Declined, cancelled & expired', "b.status IN ('declined','cancelled','expired')", 'b.updated_at DESC'],
    'all' => ['All', '1=1', 'b.appt_date DESC, b.appt_time DESC'],
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'pending';

// Filters (staff limited to one clinic can't change the clinic)
$clinics = $pdo->query('SELECT id, name FROM clinics ORDER BY id')->fetchAll(PDO::FETCH_KEY_PAIR);
$clinicId = $me['clinic_id'] ? (int) $me['clinic_id'] : (isset($clinics[(int) ($_GET['clinic'] ?? 0)]) ? (int) $_GET['clinic'] : 0);
$providers = $pdo->query('SELECT id, name, clinic_id FROM providers ORDER BY name')->fetchAll();
$providerId = (int) ($_GET['provider'] ?? 0);
$date = parse_date((string) ($_GET['date'] ?? '')) ? (string) $_GET['date'] : '';
$days = in_array((int) ($_GET['days'] ?? 0), [7, 30], true) ? (int) $_GET['days'] : 0;
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;

$base = [];
$params = [];
if ($clinicId) { $base[] = 'b.clinic_id = ?'; $params[] = $clinicId; }
if ($providerId) { $base[] = 'b.provider_id = ?'; $params[] = $providerId; }
if ($date) { $base[] = 'b.appt_date = ?'; $params[] = $date; }
if ($days) { $base[] = 'b.appt_date <= CURDATE() + INTERVAL ? DAY'; $params[] = $days - 1; }
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $base[] = "(b.ref LIKE ? OR CONCAT(b.first_name, ' ', b.last_name) LIKE ? OR b.email LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(b.phone,'(',''),')',''),'-',''),' ','') LIKE ?)";
    $digits = preg_replace('/\D/', '', $q);
    array_push($params, $like, $like, $like, $digits !== '' ? "%$digits%" : $like); // phone matched on digits only
}

// Counts per tab with the same filters
$counts = [];
foreach ($tabs as $key => [, $cond]) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM bookings b WHERE ' . implode(' AND ', array_merge([$cond], $base)));
    $st->execute($params);
    $counts[$key] = (int) $st->fetchColumn();
}

[$tabLabel, $cond, $order] = $tabs[$tab];
$total = $counts[$tab];
$pages = max(1, (int) ceil($total / $perPage));
$page = min($page, $pages);
$st = $pdo->prepare(
    "SELECT b.id, b.ref, b.status, b.first_name, b.last_name, b.phone, b.created_at, b.appt_date, b.appt_time,
            DATE_FORMAT(b.appt_date, '%Y-%m-%d') AS d, TIME_FORMAT(b.appt_time, '%H:%i') AS t,
            p.name AS provider_name, c.name AS clinic_name
       FROM bookings b JOIN providers p ON p.id = b.provider_id JOIN clinics c ON c.id = b.clinic_id
      WHERE " . implode(' AND ', array_merge([$cond], $base)) . "
      ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage)
);
$st->execute($params);
$rows = $st->fetchAll();

$keep = array_filter(['clinic' => $me['clinic_id'] ? null : ($clinicId ?: null), 'provider' => $providerId ?: null, 'date' => $date ?: null, 'days' => $days ?: null, 'q' => $q ?: null]);
$url = fn (array $extra) => 'bookings.php?' . http_build_query(array_merge(['tab' => $tab], $keep, $extra));

admin_page_start('Bookings', 'bookings', $me);
?>
<h1>Bookings</h1>
<p class="lead"><?= $me['clinic_name'] ? h($me['clinic_name']) . ' only' : 'All clinics' ?>. Click a booking to see the patient's details and confirm, decline or change it.</p>

<nav class="tabs" aria-label="Booking status">
  <?php foreach ($tabs as $key => [$label]): ?>
    <a href="bookings.php?<?= h(http_build_query(array_merge(['tab' => $key], $keep))) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= h($label) ?><b><?= $counts[$key] ?></b></a>
  <?php endforeach; ?>
</nav>

<form class="filters" method="get">
  <input type="hidden" name="tab" value="<?= h($tab) ?>">
  <?php if (!$me['clinic_id']): ?>
  <div><label for="f-clinic">Clinic</label>
    <select id="f-clinic" name="clinic"><option value="">All clinics</option><?php foreach ($clinics as $id => $name): ?><option value="<?= $id ?>"<?= $id === $clinicId ? ' selected' : '' ?>><?= h($name) ?></option><?php endforeach; ?></select></div>
  <?php endif; ?>
  <div><label for="f-provider">Provider</label>
    <select id="f-provider" name="provider"><option value="">All providers</option><?php foreach ($providers as $p): if ($clinicId && (int) $p['clinic_id'] !== $clinicId) continue; ?><option value="<?= (int) $p['id'] ?>"<?= (int) $p['id'] === $providerId ? ' selected' : '' ?>><?= h($p['name']) ?></option><?php endforeach; ?></select></div>
  <div><label for="f-date">Appointment date</label><input type="date" id="f-date" name="date" value="<?= h($date) ?>"></div>
  <div class="grow"><label for="f-q">Search</label><input type="text" id="f-q" name="q" value="<?= h($q) ?>" placeholder="Name, email, phone or booking code"></div>
  <div><button class="btn small" type="submit">Filter</button> <?php if ($keep): ?><a href="bookings.php?tab=<?= h($tab) ?>">Clear</a><?php endif; ?></div>
</form>

<div class="card" style="padding:8px 16px">
<?php if (!$rows): ?>
  <p class="muted" style="padding:18px 4px">No bookings here<?= $keep ? ' with these filters' : '' ?>.</p>
<?php else: ?>
  <table class="list">
    <thead><tr><th>Appointment</th><th>Patient</th><th>Provider</th><?= $clinicId ? '' : '<th>Clinic</th>' ?><th>Status</th><th><?= $tab === 'pending' ? 'Expires' : 'Requested' ?></th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr class="click" data-href="booking.php?id=<?= (int) $r['id'] ?>">
        <td><a class="rowlink" href="booking.php?id=<?= (int) $r['id'] ?>"><?= h(date('D, M j', strtotime($r['d']))) ?> · <?= h(time_label($r['t'])) ?></a><br><span class="muted" style="font-size:13px"><?= h($r['ref']) ?></span></td>
        <td><?= h($r['first_name'] . ' ' . $r['last_name']) ?><br><span class="muted" style="font-size:13px"><?= h($r['phone']) ?></span></td>
        <td><?= h($r['provider_name']) ?></td>
        <?= $clinicId ? '' : '<td>' . h($r['clinic_name']) . '</td>' ?>
        <td><?= status_badge($r['status']) ?></td>
        <?php if ($tab === 'pending'): $left = expires_at($r) - time(); ?>
          <td<?= $left < 3 * 3600 ? ' style="color:var(--red-dark);font-weight:600"' : ' class="muted"' ?>><?= h(expires_in($r)) ?></td>
        <?php else: ?>
          <td class="muted"><?= h(ago($r['created_at'])) ?></td>
        <?php endif; ?>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($pages > 1): ?>
    <div class="pager">
      <span class="muted">Page <?= $page ?> of <?= $pages ?> · <?= $total ?> bookings</span>
      <?php if ($page > 1): ?><a class="btn small quiet" href="<?= h($url(['page' => $page - 1])) ?>">Previous</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn small quiet" href="<?= h($url(['page' => $page + 1])) ?>">Next</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<script>
// Whole row opens the booking
document.querySelectorAll('tr.click').forEach(tr => tr.addEventListener('click', e => { if (!e.target.closest('a')) location.href = tr.dataset.href; }));
</script>
<?php admin_page_end();
