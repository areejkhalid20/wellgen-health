<?php
// Call-back requests from the home page: tabs by status, search, oldest new requests first.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin();
$pdo = db();

$tabs = [
    'new' => ['To call', "status = 'new'", 'preferred_date, FIELD(preferred_slot, ' . implode(',', array_map(fn ($t) => $pdo->quote($t), CALLBACK_TIMES)) . '), created_at'],
    'called' => ['Called', "status = 'called'", 'updated_at DESC'],
    'booked' => ['Booked', "status = 'booked'", 'updated_at DESC'],
    'not_interested' => ['Not interested', "status = 'not_interested'", 'updated_at DESC'],
    'all' => ['All', '1=1', 'created_at DESC'],
];
$tab = isset($tabs[$_GET['tab'] ?? '']) ? $_GET['tab'] : 'new';
$q = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 50;

$where = [];
$params = [];
if ($q !== '') {
    $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q) . '%';
    $digits = preg_replace('/\D/', '', $q);
    $where[] = "(full_name LIKE ? OR email LIKE ? OR REPLACE(REPLACE(REPLACE(REPLACE(CONCAT(mobile, ' ', landline),'(',''),')',''),'-',''),' ','') LIKE ?)";
    array_push($params, $like, $like, $digits !== '' ? "%$digits%" : $like);
}

$counts = [];
foreach ($tabs as $key => [, $cond]) {
    $st = $pdo->prepare('SELECT COUNT(*) FROM leads WHERE ' . implode(' AND ', array_merge([$cond], $where)));
    $st->execute($params);
    $counts[$key] = (int) $st->fetchColumn();
}
[, $cond, $order] = $tabs[$tab];
$pages = max(1, (int) ceil($counts[$tab] / $perPage));
$page = min($page, $pages);
$st = $pdo->prepare("SELECT *, DATE_FORMAT(preferred_date, '%Y-%m-%d') AS d FROM leads WHERE " . implode(' AND ', array_merge([$cond], $where)) . " ORDER BY $order LIMIT $perPage OFFSET " . (($page - 1) * $perPage));
$st->execute($params);
$rows = $st->fetchAll();
$today = date('Y-m-d');

admin_page_start('Call-backs', 'leads', $me);
?>
<h1>Call-backs</h1>
<p class="lead">People who asked us to call them back from the home page. Times are Central Time.</p>

<nav class="tabs" aria-label="Call-back status">
  <?php foreach ($tabs as $key => [$label]): ?>
    <a href="leads.php?<?= h(http_build_query(array_filter(['tab' => $key, 'q' => $q]))) ?>"<?= $key === $tab ? ' aria-current="page"' : '' ?>><?= h($label) ?><b><?= $counts[$key] ?></b></a>
  <?php endforeach; ?>
</nav>

<form class="filters" method="get">
  <input type="hidden" name="tab" value="<?= h($tab) ?>">
  <div class="grow"><label for="f-q">Search</label><input type="text" id="f-q" name="q" value="<?= h($q) ?>" placeholder="Name, email or phone"></div>
  <div><button class="btn small" type="submit">Search</button> <?php if ($q !== ''): ?><a href="leads.php?tab=<?= h($tab) ?>">Clear</a><?php endif; ?></div>
</form>

<div class="card" style="padding:8px 16px">
<?php if (!$rows): ?>
  <p class="muted" style="padding:18px 4px"><?= $tab === 'new' && $q === '' ? 'Nobody is waiting for a call back.' : 'No call-back requests here.' ?></p>
<?php else: ?>
  <table class="list">
    <thead><tr><th>Call on</th><th>Name</th><th>Mobile</th><th>Status</th><th>Requested</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): $late = $r['status'] === 'new' && $r['d'] && $r['d'] < $today; ?>
      <tr class="click" data-href="lead.php?id=<?= (int) $r['id'] ?>">
        <td><a class="rowlink" href="lead.php?id=<?= (int) $r['id'] ?>"><?= $r['d'] ? h(($r['d'] === $today ? 'Today' : date('D, M j', strtotime($r['d'])))) : '' ?> · <?= h($r['preferred_slot']) ?></a><?= $late ? ' <span class="badge st-no_show">Overdue</span>' : '' ?></td>
        <td><?= h($r['full_name']) ?></td>
        <td><a href="tel:<?= h(preg_replace('/[^\d+]/', '', $r['mobile'])) ?>"><?= h($r['mobile']) ?></a></td>
        <td><?= lead_badge($r['status']) ?></td>
        <td class="muted"><?= h(ago($r['created_at'])) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php if ($pages > 1): ?>
    <div class="pager">
      <span class="muted">Page <?= $page ?> of <?= $pages ?></span>
      <?php if ($page > 1): ?><a class="btn small quiet" href="?<?= h(http_build_query(array_filter(['tab' => $tab, 'q' => $q, 'page' => $page - 1]))) ?>">Previous</a><?php endif; ?>
      <?php if ($page < $pages): ?><a class="btn small quiet" href="?<?= h(http_build_query(array_filter(['tab' => $tab, 'q' => $q, 'page' => $page + 1]))) ?>">Next</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
<script>
document.querySelectorAll('tr.click').forEach(tr => tr.addEventListener('click', e => { if (!e.target.closest('a')) location.href = tr.dataset.href; }));
</script>
<?php admin_page_end();
