<?php
// Placeholder until Module 7.
declare(strict_types=1);
require __DIR__ . '/../../src/admin.php';
$me = require_admin();
admin_page_start('Call-backs', 'leads', $me);
?>
<h1>Call-backs</h1>
<p class="lead">Call-back requests from the home page form.</p>
<div class="card"><p>This page arrives in Module 7.</p></div>
<?php admin_page_end();
