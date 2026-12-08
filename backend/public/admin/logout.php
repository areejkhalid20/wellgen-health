<?php
// Signs out (POST only, from the "Sign out" button), then shows the sign-in page.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

admin_headers();
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    check_csrf();
    $me = current_admin();
    if ($me) {
        log_activity($me['id'], 'user', $me['id'], 'signed_out');
    }
    sign_out();
    flash('ok', 'You have signed out.');
}
header('Location: login.php');
