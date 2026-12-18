<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$client = $id > 0 ? client_find($pdo, $id) : null;
if (!$client) { render_not_found('Client', 'clients/', 'Back to clients', 'clients'); }
$requests = client_requests($pdo, $id);
$openCount = count(array_filter($requests, fn($r) => $r['request_status'] === 'open'));

$pageTitle = $client['full_name'];
$activeNav = 'clients';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title"><?= e($client['full_name']) ?></h1>
    <p class="page-subtitle">Client #<?= (int)$client['client_id'] ?> · <?= count($requests) ?> request<?= count($requests) === 1 ? '' : 's' ?> (<?= $openCount ?> open)</p>
  </div>
  <div class="flex gap-2">
    <a class="btn btn--secondary" href="<?= e(url('clients/')) ?>">Back to list</a>
    <?php if (can($user, 'client.manage')): ?><a class="btn btn--primary" href="<?= e(url('clients/form.php?id=' . (int)$client['client_id'])) ?>"><?= icon('pencil') ?> Edit</a><?php endif; ?>
  </div>
</div>
<div class="grid grid--side-main">
  <div>
    <div class="panel p-3 full-height">
      <h2 class="heading-sm mb-3">Details</h2>
      <dl class="mb-0 small">
        <dt class="muted">Contact number</dt><dd><?= e($client['contact_number'] ?? '—') ?></dd>
        <dt class="muted">Address</dt><dd style="white-space:pre-line"><?= e($client['address'] ?? '—') ?></dd>
        <dt class="muted">Added</dt><dd><?= e(fmt_dt($client['created_at'])) ?> by <?= e($client['created_by_name']) ?></dd>
        <dt class="muted">Last updated</dt><dd class="mb-0"><?= e(fmt_dt($client['updated_at'])) ?></dd>
      </dl>
    </div>
  </div>
  <div>
    <div class="panel full-height">
      <div class="panel__head"><h2>Requests</h2></div>
      <?php if (!$requests): ?>
        <div class="panel__empty">This client is not part of any request yet.</div>
      <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>#</th><th>Type</th><th>Date</th><th>Role</th><th>Docs</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($requests as $r): ?>
          <tr><td><a class="semibold" href="<?= e(url('requests/view.php?id=' . (int)$r['request_id'])) ?>">#<?= (int)$r['request_id'] ?></a></td><td><?= e($r['type_name']) ?></td><td class="nowrap"><?= e(fmt_date($r['request_date'])) ?></td>
              <td><?= e($r['party_role'] ?? '—') ?></td><td><?= (int)$r['document_count'] ?></td><td><?= request_status_badge($r['request_status']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
    </div>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
