<?php
// Admin dashboard: what needs attention today.

declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';

$me = require_admin();
$pdo = db();

// Staff linked to a clinic only count that clinic's bookings
$scope = $me['clinic_id'] ? ' AND clinic_id = ' . (int) $me['clinic_id'] : '';
$count = fn (string $sql) => (int) $pdo->query($sql)->fetchColumn();

$pending = $count("SELECT COUNT(*) FROM bookings WHERE status = 'pending'$scope");
$today = $count("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND appt_date = CURDATE()$scope");
$week = $count("SELECT COUNT(*) FROM bookings WHERE status = 'confirmed' AND appt_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 6 DAY$scope");
$leads = $count("SELECT COUNT(*) FROM leads WHERE status = 'new'");
$hours = max(1, (int) env('PENDING_EXPIRY_HOURS', '24'));
$soon = $count("SELECT COUNT(*) FROM bookings WHERE status = 'pending' AND (created_at <= NOW() - INTERVAL " . ($hours * 60 - 180) . " MINUTE OR TIMESTAMP(appt_date, appt_time) <= NOW() + INTERVAL 3 HOUR)$scope");
$expiredWeek = $count("SELECT COUNT(*) FROM bookings WHERE status = 'expired' AND updated_at > NOW() - INTERVAL 7 DAY$scope");
$failedMail = $count("SELECT COUNT(*) FROM email_log WHERE status = 'failed' AND created_at > NOW() - INTERVAL 7 DAY");

$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 17 ? 'Good afternoon' : 'Good evening');

admin_page_start('Dashboard', 'dashboard', $me);
?>
<h1><?= $greeting ?>, <?= h(strtok($me['name'], ' ')) ?></h1>
<p class="lead"><?= h(date('l, F j')) ?> · <?= $me['clinic_name'] ? 'Showing ' . h($me['clinic_name']) : 'All clinics' ?></p>

<div class="grid">
  <a class="stat<?= $pending ? ' alert' : '' ?>" href="bookings.php?tab=pending"><b><?= $pending ?></b><span>Booking request<?= $pending === 1 ? '' : 's' ?> waiting for a decision</span></a>
  <a class="stat" href="bookings.php?tab=today"><b><?= $today ?></b><span>Confirmed appointment<?= $today === 1 ? '' : 's' ?> today</span></a>
  <a class="stat" href="bookings.php?tab=upcoming&amp;days=7"><b><?= $week ?></b><span>Confirmed in the next 7 days</span></a>
  <a class="stat<?= $leads ? ' alert' : '' ?>" href="leads.php?tab=new"><b><?= $leads ?></b><span>New call-back request<?= $leads === 1 ? '' : 's' ?></span></a>
</div>

<?php if ($soon): ?>
  <div class="flash error"><b><?= $soon ?> request<?= $soon === 1 ? '' : 's' ?> will expire within 3 hours.</b> Confirm or decline <?= $soon === 1 ? 'it' : 'them' ?> soon, or the patient<?= $soon === 1 ? ' is' : 's are' ?> asked to book again. <a href="bookings.php?tab=pending">Open requests</a></div>
<?php endif; ?>
<?php if ($expiredWeek): ?>
  <p class="muted" style="margin:-8px 0 20px"><?= $expiredWeek ?> request<?= $expiredWeek === 1 ? '' : 's' ?> expired unanswered in the last 7 days. <a href="bookings.php?tab=closed">See them</a></p>
<?php endif; ?>
<?php if ($failedMail): ?>
  <div class="flash error"><?= $failedMail ?> email<?= $failedMail === 1 ? '' : 's' ?> failed to send in the last 7 days. Check the email settings in <code>.env</code>.</div>
<?php endif; ?>

<div class="card">
  <h2>How requests work</h2>
  <p>Patients request a time on the website. The time is held as <b>pending</b> until someone here confirms or declines it, and the patient is emailed either way. Requests nobody answers within <?= (int) env('PENDING_EXPIRY_HOURS', '24') ?> hours expire and the time is released.</p>
</div>
<?php admin_page_end();
