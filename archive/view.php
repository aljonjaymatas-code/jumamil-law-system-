<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$a = $id > 0 ? archive_find($pdo, $id) : null;
if (!$a) { render_not_found('Archive record', 'archive/?tab=records', 'Back to archived documents', 'archive'); }
$meta = archive_metadata_find($pdo, $id);
$changes = $meta ? archive_metadata_changes_list($pdo, (int)$meta['archive_metadata_id']) : [];
$register = document_registration_find($pdo, (int)$a['request_document_id']);
$active = $a['archive_status'] === 'active';
$history = archives_for_document($pdo, (int)$a['request_document_id']);
$problem = '';
try { scan_verified_path(scan_find($pdo, (int)$a['scanned_file_id'])); } catch (RuleViolation $ex) { $problem = $ex->getMessage(); }

$pageTitle = 'Archive: ' . $a['document_title'];
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
$pageLink = url('archive/file.php?id=' . (int)$a['scanned_file_id']) . '#page=' . (int)$a['page_start'];
?>
<div class="page-header">
  <div><h1 class="page-title"><?= e($a['document_title']) ?> <?= archive_status_badge($a['archive_status']) ?></h1>
    <p class="page-subtitle"><?= e($a['type_name']) ?> · <a href="<?= e(url('documents/view.php?id=' . (int)$a['request_document_id'])) ?>">document #<?= (int)$a['request_document_id'] ?></a> · request <a href="<?= e(url('requests/view.php?id=' . (int)$a['request_id'])) ?>">#<?= (int)$a['request_id'] ?></a></p></div>
  <div class="page-header__actions">
    <a class="btn btn--secondary" href="<?= e(url('archive/?tab=records')) ?>">Back</a>
    <?php if ($problem === ''): ?><a class="btn btn--secondary" target="_blank" rel="noopener" href="<?= e($pageLink) ?>">View scanned pages</a><?php endif; ?>
    <?php if ($active && can($user, 'archive.manage')): ?><a class="btn btn--secondary" href="<?= e(url('archive/replace.php?id=' . $id)) ?>">Replace archive</a><?php endif; ?>
  </div>
</div>
<?php if (!$active): ?><div class="alert alert--neutral"><?= icon('slash') ?> This record was <strong>replaced</strong> on <?= e(fmt_dt($a['superseded_at'])) ?> by <?= e($a['superseded_by_name']) ?>. Reason: <?= e($a['supersede_reason']) ?>. It is kept for the record and cannot be changed.</div><?php endif; ?>
<?php if ($problem !== ''): ?><div class="alert alert--danger"><strong>Integrity warning:</strong> <?= e($problem) ?></div><?php endif; ?>

<div class="grid grid--main-side">
  <div class="stack">
    <div class="panel">
      <div class="panel__head"><h2>Details read from the scanned document</h2><?= archive_verification_badge($meta['verification_status'] ?? null) ?></div>
      <div class="panel__body">
        <?php if (!$meta): ?><p class="muted">No details recorded yet. Look at the scanned pages and type what is written on the document. <strong>These are typed in by a person; nothing is read automatically.</strong></p>
          <?php if ($active && can($user, 'archive.manage')): ?><a class="btn btn--primary" href="<?= e(url('archive/metadata.php?id=' . $id)) ?>">Record details</a><?php endif; ?>
        <?php else: ?>
          <dl class="details"><dt>Document date</dt><dd><?= e(fmt_date($meta['document_date'])) ?></dd>
            <?php foreach (ARCHIVE_META_FIELDS as $f => [$label]): ?><dt><?= e($label) ?></dt><dd><?= e($meta[$f] ?? '—') ?></dd><?php endforeach; ?>
            <dt>Verification</dt><dd><?= $meta['verification_status'] === 'verified' ? 'Verified by ' . e($meta['verified_by_name']) . ' on ' . e(fmt_dt($meta['verified_at'])) : 'Not verified yet' ?></dd></dl>
          <?php if ($active): ?><div class="cluster">
            <?php if (can($user, 'archive.manage')): ?><a class="btn btn--secondary" href="<?= e(url('archive/metadata.php?id=' . $id)) ?>">Correct details</a><?php endif; ?>
            <?php if ($meta['verification_status'] === 'pending' && can($user, 'archive.verify')): ?>
              <form method="post" action="<?= e(url('archive/action.php')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="verify"><input type="hidden" name="archive_id" value="<?= $id ?>">
                <button class="btn btn--primary" type="submit"><?= icon('check-circle') ?> Verify these details</button></form><?php endif; ?></div>
            <p class="field__help mt-2"><?= $meta['verification_status'] === 'pending' ? (can($user, 'archive.verify') ? 'Verify only after comparing the details with the scanned pages. ' : 'The Managing Attorney verifies these details after comparing them with the scan. ') : '' ?>A correction makes verified details need verification again.</p><?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
    <?php if ($meta): ?>
    <div class="panel"><div class="panel__head"><h2>Compared with the register copy</h2><small>Two separate records</small></div>
      <div class="table-wrap"><table class="table"><thead><tr><th></th><th>Register copy (typed from the Notarial Register)</th><th>Archive details (typed from the scan)</th><th></th></tr></thead><tbody>
        <?php foreach (ARCHIVE_META_FIELDS as $f => [$label]): $r = $register[$f] ?? null; $m = $meta[$f] ?? null; ?>
          <tr><td class="semibold"><?= e($label) ?></td><td><?= e($r ?? '—') ?></td><td><?= e($m ?? '—') ?></td>
              <td><?= $register === null ? '<span class="muted small">no register copy</span>' : (($r ?? '') === ($m ?? '') ? '<span class="badge badge--success">same</span>' : '<span class="badge badge--warning">differs</span>') ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <div class="panel__foot small muted">This comparison is only a help. The two records are never copied into each other. The physical Notarial Register is the official record.</div></div>
    <?php endif; ?>
    <?php if ($changes): ?>
    <div class="panel"><div class="panel__head"><h2>Correction history</h2><small><?= count($changes) ?></small></div>
      <ul class="list"><?php foreach (array_reverse($changes) as $c): ?>
        <li class="list__item small"><div class="muted"><?= e($c['changed_by_name']) ?> · <?= e(fmt_dt($c['changed_at'])) ?></div>
          <?php foreach ([['Document date', 'document_date'], ['Doc. No.', 'document_number'], ['Book No.', 'book_number'], ['Page No.', 'page_number'], ['Series of', 'series_year']] as [$label, $k]):
            if (($c['previous_' . $k] ?? null) !== ($c['new_' . $k] ?? null)): ?><div><?= e($label) ?>: <s><?= e($c['previous_' . $k] ?? '—') ?></s> → <strong><?= e($c['new_' . $k] ?? '—') ?></strong></div><?php endif; endforeach; ?>
          <div class="pre-line mt-1">Reason: <?= e($c['reason']) ?></div></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
  </div>
  <div class="stack">
    <div class="panel p-3"><h2 class="heading-sm mb-3">Where it is</h2>
      <dl class="details"><dt>Scan</dt><dd><a href="<?= e(url('archive/scan.php?id=' . (int)$a['scanned_file_id'])) ?>">#<?= (int)$a['scanned_file_id'] ?> · <?= e($a['original_filename']) ?></a></dd>
        <dt>Pages</dt><dd><?= (int)$a['page_start'] ?>–<?= (int)$a['page_end'] ?> of <?= (int)$a['page_count'] ?></dd>
        <dt>Archived</dt><dd><?= e(fmt_dt($a['created_at'])) ?> by <?= e($a['created_by_name']) ?></dd></dl></div>
    <?php if (count($history) > 1): ?>
    <div class="panel"><div class="panel__head"><h2>All archive records of this document</h2></div>
      <ul class="list"><?php foreach ($history as $h): ?><li class="list__item small"><a href="<?= e(url('archive/view.php?id=' . (int)$h['archived_document_id'])) ?>"><strong>Record #<?= (int)$h['archived_document_id'] ?></strong></a>
        <?= archive_status_badge($h['archive_status']) ?><div class="muted">scan #<?= (int)$h['scanned_file_id'] ?>, pages <?= (int)$h['page_start'] ?>–<?= (int)$h['page_end'] ?> · <?= e(fmt_dt($h['created_at'])) ?></div></li><?php endforeach; ?></ul></div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
