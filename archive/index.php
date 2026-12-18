<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();

$tab = in_array($_GET['tab'] ?? '', ['records', 'ready'], true) ? $_GET['tab'] : 'scans';
$page = ctype_digit((string)($_GET['page'] ?? '1')) ? (int)($_GET['page'] ?? 1) : 1;
$q = trim((string)($_GET['q'] ?? ''));
$status = in_array($_GET['status'] ?? '', ['superseded', 'all'], true) ? $_GET['status'] : 'active';
$ver = in_array($_GET['verification'] ?? '', ['none', 'pending', 'verified'], true) ? $_GET['verification'] : 'all';
$ready = archivable_documents($pdo);
if ($tab === 'scans') { $result = scans_search($pdo, $q, $page); }
elseif ($tab === 'records') { $result = archive_records_search($pdo, ['q' => $q, 'status' => $status, 'verification' => $ver], $page); }
$params = array_filter(['tab' => $tab !== 'scans' ? $tab : '', 'q' => $q, 'status' => $status !== 'active' ? $status : '', 'verification' => $ver !== 'all' ? $ver : ''], fn($v) => $v !== '');

$pageTitle = 'Scans & archive';
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Scans &amp; archive</h1>
    <p class="page-subtitle">Original scans are kept unchanged. A scan can hold several documents; each signed document is linked to its pages.</p>
  </div>
  <?php if (can($user, 'archive.manage')): ?><a class="btn btn--primary" href="<?= e(url('archive/upload.php')) ?>"><?= icon('plus') ?> Upload scan</a><?php endif; ?>
</div>

<nav class="tabs" aria-label="Archive sections">
  <a class="tabs__item<?= $tab === 'scans' ? ' is-active' : '' ?>" href="<?= e(url('archive/')) ?>">Scans</a>
  <a class="tabs__item<?= $tab === 'records' ? ' is-active' : '' ?>" href="<?= e(url('archive/?tab=records')) ?>">Archived documents</a>
  <a class="tabs__item<?= $tab === 'ready' ? ' is-active' : '' ?>" href="<?= e(url('archive/?tab=ready')) ?>">Ready to archive <span class="tabs__count"><?= count($ready) ?></span></a>
</nav>

<?php if ($tab !== 'ready'): ?>
<form class="panel p-3 mb-3" method="get" action="<?= e(url('archive/')) ?>">
  <?php if ($tab === 'records'): ?><input type="hidden" name="tab" value="records"><?php endif; ?>
  <div class="filters">
    <div class="filters__wide"><label class="label label--small" for="q">Search</label>
      <input class="input" id="q" name="q" value="<?= e($q) ?>" maxlength="200" placeholder="<?= $tab === 'records' ? 'Document, file name, Doc. No. or request #' : 'File name or uploader' ?>"></div>
    <?php if ($tab === 'records'): ?>
    <div><label class="label label--small" for="status">Archive record</label>
      <select class="select" id="status" name="status"><option value="active" <?= $status === 'active' ? 'selected' : '' ?>>Active</option><option value="superseded" <?= $status === 'superseded' ? 'selected' : '' ?>>Replaced (superseded)</option><option value="all" <?= $status === 'all' ? 'selected' : '' ?>>All</option></select></div>
    <div><label class="label label--small" for="verification">Details</label>
      <select class="select" id="verification" name="verification"><option value="all">Any</option><option value="none" <?= $ver === 'none' ? 'selected' : '' ?>>No details yet</option><option value="pending" <?= $ver === 'pending' ? 'selected' : '' ?>>Needs verification</option><option value="verified" <?= $ver === 'verified' ? 'selected' : '' ?>>Verified</option></select></div>
    <?php endif; ?>
    <div class="filters__actions"><button class="btn btn--primary grow" type="submit"><?= icon('search') ?> Search</button>
      <?php if ($q !== '' || $status !== 'active' || $ver !== 'all'): ?><a class="btn btn--secondary" href="<?= e(url('archive/' . ($tab === 'records' ? '?tab=records' : ''))) ?>">Reset</a><?php endif; ?></div>
  </div>
</form>
<?php endif; ?>

<div class="panel">
<?php if ($tab === 'scans'): ?>
  <?php if (!$result['rows']): ?><div class="panel__empty"><?= $q !== '' ? 'No scans match your search.' : 'No scans uploaded yet.' . (can($user, 'archive.manage') ? ' <a href="' . e(url('archive/upload.php')) . '">Upload the first scan</a>.' : '') ?></div>
  <?php else: ?>
  <div class="table-wrap"><table class="table table--hover">
    <thead><tr><th>#</th><th>File</th><th class="text-center">Pages</th><th>Size</th><th>Uploaded</th><th class="text-center">Documents</th><th class="text-right">Actions</th></tr></thead><tbody>
    <?php foreach ($result['rows'] as $s): ?>
      <tr><td><?= (int)$s['scanned_file_id'] ?></td>
          <td><a class="semibold" href="<?= e(url('archive/scan.php?id=' . (int)$s['scanned_file_id'])) ?>"><?= e($s['original_filename']) ?></a></td>
          <td class="text-center"><?= (int)$s['page_count'] ?></td><td class="nowrap"><?= e(human_size((int)$s['file_size'])) ?></td>
          <td class="nowrap"><?= e(fmt_dt($s['uploaded_at'])) ?> <span class="muted">· <?= e($s['uploaded_by_name']) ?></span></td>
          <td class="text-center"><?= (int)$s['active_count'] ?></td>
          <td class="text-right"><a class="btn btn--sm btn--secondary" href="<?= e(url('archive/scan.php?id=' . (int)$s['scanned_file_id'])) ?>">Open</a></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
<?php elseif ($tab === 'records'): ?>
  <?php if (!$result['rows']): ?><div class="panel__empty">No archive records match.</div>
  <?php else: ?>
  <div class="table-wrap"><table class="table table--hover">
    <thead><tr><th>Document</th><th>Request</th><th>Scan and pages</th><th>Record</th><th>Details</th><th>Added</th></tr></thead><tbody>
    <?php foreach ($result['rows'] as $a): ?>
      <tr><td><a class="semibold" href="<?= e(url('archive/view.php?id=' . (int)$a['archived_document_id'])) ?>"><?= e($a['document_title']) ?></a></td>
          <td><a href="<?= e(url('requests/view.php?id=' . (int)$a['request_id'])) ?>">#<?= (int)$a['request_id'] ?></a></td>
          <td><a href="<?= e(url('archive/scan.php?id=' . (int)$a['scanned_file_id'])) ?>">scan #<?= (int)$a['scanned_file_id'] ?></a> <span class="muted">· pages <?= (int)$a['page_start'] ?>–<?= (int)$a['page_end'] ?></span></td>
          <td><?= archive_status_badge($a['archive_status']) ?></td><td><?= archive_verification_badge($a['verification_status']) ?></td>
          <td class="nowrap"><?= e(fmt_date(substr($a['created_at'], 0, 10))) ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
<?php else: ?>
  <?php if (!$ready): ?><div class="panel__empty">Every signed document has an archive record.</div>
  <?php else: ?>
  <div class="table-wrap"><table class="table table--hover">
    <thead><tr><th>#</th><th>Signed document</th><th>Type</th><th>Request</th><th class="text-right"><?= can($user, 'archive.manage') ? 'Action' : '' ?></th></tr></thead><tbody>
    <?php foreach ($ready as $d): ?>
      <tr><td><?= (int)$d['request_document_id'] ?></td><td><a class="semibold" href="<?= e(url('documents/view.php?id=' . (int)$d['request_document_id'])) ?>"><?= e($d['document_title']) ?></a></td>
          <td><?= e($d['type_name']) ?></td><td><a href="<?= e(url('requests/view.php?id=' . (int)$d['request_id'])) ?>">#<?= (int)$d['request_id'] ?></a></td>
          <td class="text-right"><?php if (can($user, 'archive.manage')): ?><a class="btn btn--sm btn--primary" href="<?= e(url('archive/link.php?doc=' . (int)$d['request_document_id'])) ?>">Archive from a scan</a><?php endif; ?></td></tr>
    <?php endforeach; ?></tbody></table></div>
  <?php endif; ?>
<?php endif; ?>
<?php if ($tab !== 'ready' && !empty($result['rows'])): $from = ($result['page'] - 1) * $result['per_page'] + 1; $to = min($result['total'], $result['page'] * $result['per_page']); ?>
  <div class="panel__foot flex justify-between items-center"><small class="muted">Showing <?= $from ?>–<?= $to ?> of <?= (int)$result['total'] ?></small>
    <?= render_pagination($result['page'], $result['pages'], 'archive/', $params) ?></div>
<?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
