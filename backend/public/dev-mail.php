<?php
// TEST INBOX: http://localhost:8000/dev-mail.php
// Shows the emails saved in test mode (MAIL_MODE=file). Works only on your laptop (APP_ENV=development, from this computer).

declare(strict_types=1);
require __DIR__ . '/../src/bootstrap.php';

$local = in_array($_SERVER['REMOTE_ADDR'] ?? '', ['127.0.0.1', '::1'], true);
if (!is_dev() || !$local) {
    http_response_code(404);
    exit('Not found');
}

$dir = APP_ROOT . '/storage/mail';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'clear') {
    foreach (glob("$dir/*.json") ?: [] as $f) {
        unlink($f);
    }
    header('Location: dev-mail.php');
    exit;
}

$files = glob("$dir/*.json") ?: [];
rsort($files);
$mails = [];
foreach ($files as $f) {
    $m = json_decode((string) file_get_contents($f), true);
    if (is_array($m)) {
        $m['id'] = basename($f, '.json');
        $mails[] = $m;
    }
}
$open = $_GET['id'] ?? ($mails[0]['id'] ?? null);
$current = null;
foreach ($mails as $m) {
    if ($m['id'] === $open) {
        $current = $m;
    }
}
$h = fn ($s) => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<title>Test inbox · WellGen booking</title>
<meta http-equiv="refresh" content="<?= $current ? 3600 : 10 ?>">
<style>
  body{margin:0;font:15px/1.45 system-ui,Segoe UI,Arial,sans-serif;color:#1f2933;background:#eef4f9}
  header{display:flex;align-items:center;justify-content:space-between;gap:16px;padding:14px 24px;background:#081832;color:#fff}
  header b{font-size:17px} header span{color:#b9c7d6;font-size:13px}
  header button{background:transparent;color:#fff;border:1px solid #5a6b82;border-radius:999px;padding:7px 14px;cursor:pointer;font:inherit;font-size:13px}
  header button:hover{background:#e31c25;border-color:#e31c25}
  main{display:grid;grid-template-columns:minmax(280px,380px) 1fr;height:calc(100vh - 56px)}
  nav{overflow:auto;border-right:1px solid #cfdbe7;background:#fff}
  nav a{display:block;padding:12px 18px;border-bottom:1px solid #eef4f9;color:inherit;text-decoration:none}
  nav a:hover{background:#eef4f9} nav a[aria-current]{background:#4682b3;color:#fff} nav a[aria-current] small{color:#e6eef6}
  nav small{display:block;color:#52606d;font-size:12.5px} nav strong{display:block;font-weight:600;margin:2px 0}
  section{display:flex;flex-direction:column;min-width:0}
  .meta{padding:14px 22px;background:#fff;border-bottom:1px solid #cfdbe7;font-size:14px} .meta div{margin:2px 0} .meta b{display:inline-block;width:64px;color:#52606d;font-weight:500}
  iframe{flex:1;width:100%;border:0;background:#eef4f9}
  .empty{padding:48px;color:#52606d}
</style></head>
<body>
<header>
  <div><b>Test inbox</b> <span>· emails are saved here instead of being sent · <?= count($mails) ?> email<?= count($mails) === 1 ? '' : 's' ?></span></div>
  <?php if ($mails): ?>
  <form method="post"><input type="hidden" name="action" value="clear"><button type="submit">Delete all</button></form>
  <?php endif; ?>
</header>
<main>
  <nav>
    <?php if (!$mails): ?><p class="empty">No emails yet. Make a test booking at <a href="dev-book.php">dev-book.php</a>. This page refreshes every 10 seconds.</p><?php endif; ?>
    <?php foreach ($mails as $m): ?>
      <a href="?id=<?= $h($m['id']) ?>" <?= $m['id'] === $open ? 'aria-current="true"' : '' ?>>
        <small>To <?= $h($m['to']) ?> · <?= $h(date('M j, g:i:s A', strtotime($m['sent_at']))) ?></small>
        <strong><?= $h($m['subject']) ?></strong>
      </a>
    <?php endforeach; ?>
  </nav>
  <section>
    <?php if ($current): ?>
      <div class="meta">
        <div><b>From</b> <?= $h($current['from']) ?></div>
        <div><b>To</b> <?= $h($current['to']) ?></div>
        <div><b>Subject</b> <?= $h($current['subject']) ?></div>
      </div>
      <?php // links in the email open in a new tab, like in a real mail app
            $html = preg_replace('/<head>/i', '<head><base target="_blank">', $current['html'], 1); ?>
      <iframe sandbox="allow-popups allow-popups-to-escape-sandbox" srcdoc="<?= $h($html) ?>" title="Email"></iframe>
    <?php else: ?>
      <p class="empty">Choose an email on the left.</p>
    <?php endif; ?>
  </section>
</main>
</body></html>
