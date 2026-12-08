<?php
// Shared look of the admin panel: top bar, menu, flash messages. Styles are in public/admin/admin.css.

declare(strict_types=1);

function h(mixed $s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');
}

/** Opens an admin page. $active = which menu item to highlight. */
function admin_page_start(string $title, string $active = '', ?array $me = null): void
{
    $menu = [
        'dashboard' => ['index.php', 'Dashboard'],
        'bookings' => ['bookings.php', 'Bookings'],
        'leads' => ['leads.php', 'Call-backs'],
        'settings' => ['settings.php', 'Hours & days off'],
    ];
    if (($me['role'] ?? '') === 'admin') {
        $menu['users'] = ['users.php', 'Staff accounts'];
    }
    ?><!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex, nofollow">
<title><?= h($title) ?> · WellGen admin</title>
<link rel="stylesheet" href="admin.css">
</head><body>
<?php if ($me): ?>
<header class="top">
  <a class="brand" href="index.php">WellGen <span>admin</span></a>
  <nav aria-label="Admin menu">
    <?php foreach ($menu as $key => [$href, $label]): ?>
      <a href="<?= $href ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= h($label) ?></a>
    <?php endforeach; ?>
  </nav>
  <div class="who">
    <a href="account.php"<?= $active === 'account' ? ' aria-current="page"' : '' ?> title="Your account"><?= h($me['name']) ?></a>
    <form method="post" action="logout.php"><?= csrf_field() ?><button type="submit">Sign out</button></form>
  </div>
</header>
<?php endif; ?>
<main class="<?= $me ? 'page' : 'page narrow' ?>">
<?php
    $f = $_SESSION['flash'] ?? null;
    unset($_SESSION['flash']);
    if ($f) {
        echo '<div class="flash ' . h($f[0]) . '" role="status">' . h($f[1]) . '</div>';
    }
}

function admin_page_end(): void
{
    echo "</main>\n</body></html>\n";
}
