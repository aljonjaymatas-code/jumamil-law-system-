<?php
/**
 * Test runner.  Browser:  http://localhost/jumamil-law-system/tests/run.php
 * Only works while APP_ENV is 'development' in config/config.php.
 */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/nav.php';
require_once __DIR__ . '/../dashboard/functions.php';
require_once __DIR__ . '/../clients/functions.php';
require_once __DIR__ . '/../requests/functions.php';
require_once __DIR__ . '/../documents/functions.php';
require_once __DIR__ . '/../archive/functions.php';
require_once __DIR__ . '/../includes/components.php';
require_once __DIR__ . '/../clients/picker.php';
require_once __DIR__ . '/framework.php';

$cli = PHP_SAPI === 'cli';
if (!$cli && APP_ENV !== 'development') { http_response_code(403); exit('Tests are disabled outside development.'); }

foreach (glob(__DIR__ . '/unit/*_test.php') as $f)        { require $f; }
foreach (glob(__DIR__ . '/integration/*_test.php') as $f) { require $f; }

$results = run_tests();
$failed = count(array_filter($results, fn($r) => !$r['pass']));
$total  = count($results);

if ($cli) {
    foreach ($results as $r) { echo ($r['pass'] ? 'PASS ' : 'FAIL ') . "[{$r['group']}] {$r['name']}" . ($r['pass'] ? '' : "\n     -> {$r['error']}") . "\n"; }
    echo "\n" . ($total - $failed) . " of $total passed" . ($failed ? ", $failed FAILED" : '') . "\n";
    exit($failed ? 1 : 0);
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><title>Tests · <?= e(APP_NAME) ?></title>
<link rel="stylesheet" href="<?= e(url('assets/css/app.css')) ?>"></head>
<body><div style="max-width:900px;margin:0 auto;padding:28px 16px">
<h1 class="page-title mb-3">Automated tests</h1>
<div class="alert alert--<?= $failed ? 'danger' : 'success' ?>"><strong><?= $total - $failed ?> of <?= $total ?> passed.</strong><?= $failed ? " $failed failed." : ' All good.' ?></div>
<div class="panel"><div class="table-wrap"><table class="table"><thead><tr><th>Result</th><th>Type</th><th>Test</th></tr></thead><tbody>
<?php foreach ($results as $r): ?>
<tr<?= $r['pass'] ? '' : ' style="background:#fdeceb"' ?>><td><?= $r['pass'] ? '✅ PASS' : '❌ FAIL' ?></td><td><?= e($r['group']) ?></td>
<td><?= e($r['name']) ?><?php if (!$r['pass']): ?><div class="small text-danger"><?= e($r['error']) ?></div><?php endif; ?></td></tr>
<?php endforeach; ?></tbody></table></div></div>
<p class="muted small mt-3">Unit tests need no database. Integration tests read your real database and expect the sample data.</p>
</div></body></html>
