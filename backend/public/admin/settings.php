<?php
// Placeholder until Module 8.
declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';
$me = require_admin();
admin_page_start('Hours & days off', 'settings', $me);
?>
<h1>Hours &amp; days off</h1>
<p class="lead">Clinic hours, slot length and days off.</p>
<div class="card"><p>This page arrives in Module 8.</p></div>
<?php admin_page_end();
