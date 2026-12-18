<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
start_session();
$user = require_login();
$pdo = db();
$stats    = dashboard_stats($pdo);
$attention = dashboard_attention_documents($pdo, $user['role_name']);
$recent   = dashboard_recent_requests($pdo);
$activity = is_attorney($user) ? dashboard_recent_activity($pdo) : [];
$pageTitle = 'Dashboard';
$activeNav = 'dashboard';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Dashboard</h1>
    <p class="page-subtitle">Signed in as <?= e($user['full_name']) ?> ·
      <?= is_attorney($user) ? 'you review documents, confirm signing and verify archive details. Clients and requests are view-only for you.' : 'you process clients, requests, documents and the archive. Figures are read live from the database.' ?></p>
  </div>
</div>

<?php
if (is_attorney($user)) {
    $cards = [
        ['Awaiting your review', $stats['awaiting_review'], $stats['revision_required'] . ' sent back for revision', 'hourglass', 'amber', null],
        ['Awaiting signing confirmation', $stats['awaiting_signing'], 'printed, waiting for wet-ink signatures', 'file', 'violet', url('documents/?status=awaiting_wet_ink_signature')],
        ['Open requests', $stats['open_requests'], $stats['completed_requests'] . ' completed · view the list', 'folder', 'blue', url('requests/')],
        ['Clients', $stats['clients'], 'on file · view the list', 'users', 'green', url('clients/')],
    ];
} else {
    $cards = [
        ['Open requests', $stats['open_requests'], $stats['completed_requests'] . ' completed · open the list', 'folder', 'blue', url('requests/')],
        ['Documents in progress', $stats['documents_active'], $stats['drafts'] . ' drafts', 'file', 'violet', null],
        ['Awaiting attorney review', $stats['awaiting_review'], $stats['revision_required'] . ' sent back for revision', 'hourglass', 'amber', null],
        ['Clients', $stats['clients'], 'on file · open the list', 'users', 'green', url('clients/')],
    ];
}
?>
<div class="grid grid--stats mb-4">
  <?php foreach ($cards as [$label, $value, $note, $iconName, $color, $href]): ?>
  <div><<?= $href ? 'a href="' . e($href) . '"' : 'div' ?> class="stat">
    <div class="stat__label"><?= e($label) ?> <span class="stat__icon stat__icon--<?= e($color) ?>"><?= icon($iconName) ?></span></div>
    <span class="stat__value"><?= (int)$value ?></span><span class="stat__note"><?= e($note) ?></span></<?= $href ? 'a' : 'div' ?>></div>
  <?php endforeach; ?>
</div>

<div class="grid grid--dashboard">
  <div>
    <div class="panel full-height">
      <div class="panel__head"><h2>Recent requests</h2><small><?= count($recent) ?> shown</small></div>
      <?php if (!$recent): ?>
        <div class="panel__empty">No requests yet.</div>
      <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>#</th><th>Type</th><th>Client(s)</th><th>Date</th><th>Docs</th><th>Status</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $r): ?>
          <tr><td><a class="semibold" href="<?= e(url('requests/view.php?id=' . (int)$r['request_id'])) ?>">#<?= (int)$r['request_id'] ?></a></td><td><?= e($r['request_type']) ?></td>
              <td><?= e($r['client_names'] ?? '—') ?></td><td class="nowrap"><?= e(fmt_date($r['request_date'])) ?></td>
              <td><?= (int)$r['document_count'] ?></td><td><?= request_status_badge($r['request_status']) ?></td></tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php endif; ?>
    </div>
  </div>
  <div>
    <div class="panel full-height">
      <div class="panel__head"><h2><?= is_attorney($user) ? 'Documents needing your action' : 'Documents needing work' ?></h2></div>
      <?php if (!$attention): ?>
        <div class="panel__empty"><?= is_attorney($user) ? 'Nothing is waiting for review or signing confirmation.' : 'No drafts, revisions or approved documents are waiting.' ?></div>
      <?php else: ?>
      <ul class="list">
        <?php foreach ($attention as $d): ?>
          <li class="list__item px-3 py-3">
            <div class="flex justify-between gap-2"><a class="semibold" href="<?= e(url((is_attorney($user) ? ($d['document_status'] === 'awaiting_wet_ink_signature' ? 'documents/signing.php?id=' : 'documents/review.php?id=') : 'documents/view.php?id=') . (int)$d['request_document_id'])) ?>"><?= e($d['document_title']) ?></a><?= document_status_badge($d['document_status']) ?></div>
            <small class="muted"><?= e($d['type_name']) ?> · Request #<?= (int)$d['request_id'] ?> · updated <?= e(fmt_dt($d['updated_at'])) ?></small>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
    </div>
  </div>
  <?php if (is_attorney($user)): ?>
  <div class="grid__full">
    <div class="panel">
      <div class="panel__head"><h2>Recent activity</h2><small>Visible to the Managing Attorney only</small></div>
      <?php if (!$activity): ?><div class="panel__empty">No activity recorded yet.</div>
      <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Details</th></tr></thead><tbody>
        <?php foreach ($activity as $a): ?>
          <tr><td><?= e(fmt_dt($a['created_at'])) ?></td><td><?= e($a['full_name']) ?></td><td><code><?= e($a['activity_type']) ?></code></td><td><?= e($a['description']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
    </div>
  </div>
  <?php endif; ?>
</div>
<p class="muted small mt-3 mb-0">Sidebar items marked “Soon” are placeholders for later modules.</p>
<?php require __DIR__ . '/../includes/footer.php'; ?>
