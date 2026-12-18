<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$scan = $id > 0 ? scan_find($pdo, $id) : null;
if (!$scan) { render_not_found('Scan', 'archive/', 'Back to scans & archive', 'archive'); }
$archives = scan_archives($pdo, $id);
$problem = '';
try { scan_verified_path($scan); } catch (RuleViolation $ex) { $problem = $ex->getMessage(); }
$dups = scan_duplicates($pdo, (string)$scan['checksum'], $id);

$pageTitle = 'Scan #' . $id;
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div><h1 class="page-title">Scan #<?= $id ?></h1><p class="page-subtitle"><?= e($scan['original_filename']) ?> · <?= (int)$scan['page_count'] ?> page<?= (int)$scan['page_count'] === 1 ? '' : 's' ?> · uploaded <?= e(fmt_dt($scan['uploaded_at'])) ?> by <?= e($scan['uploaded_by_name']) ?></p></div>
  <div class="page-header__actions">
    <a class="btn btn--secondary" href="<?= e(url('archive/')) ?>">Back</a>
    <?php if ($problem === ''): ?><a class="btn btn--secondary" target="_blank" rel="noopener" href="<?= e(url('archive/file.php?id=' . $id)) ?>">View original PDF</a><?php endif; ?>
    <?php if (can($user, 'archive.manage')): ?><a class="btn btn--primary" href="<?= e(url('archive/link.php?scan=' . $id)) ?>">Archive a document from this scan</a><?php endif; ?>
  </div>
</div>
<?php if ($problem !== ''): ?><div class="alert alert--danger"><strong>Integrity warning:</strong> <?= e($problem) ?></div>
<?php else: ?><div class="alert alert--success"><?= icon('lock') ?> <strong>Original kept unchanged.</strong> The file matches the checksum saved at upload.</div><?php endif; ?>
<?php if ($dups): ?><div class="alert alert--warning">An identical file was also uploaded as <?php foreach ($dups as $i => $d): ?><?= $i ? ', ' : '' ?><a href="<?= e(url('archive/scan.php?id=' . (int)$d['scanned_file_id'])) ?>">scan #<?= (int)$d['scanned_file_id'] ?></a><?php endforeach; ?>. Both are kept.</div><?php endif; ?>
<div class="grid grid--main-side">
  <div class="panel"><div class="panel__head"><h2>Documents in this scan</h2><small><?= count($archives) ?> record<?= count($archives) === 1 ? '' : 's' ?></small></div>
    <?php if (!$archives): ?><div class="panel__empty">No document is linked to this scan yet.</div><?php else: ?>
    <div class="table-wrap"><table class="table"><thead><tr><th>Pages</th><th>Document</th><th>Record</th><th>Details</th></tr></thead><tbody>
      <?php foreach ($archives as $a): ?>
        <tr><td class="nowrap"><?= (int)$a['page_start'] ?>–<?= (int)$a['page_end'] ?></td>
            <td><a class="semibold" href="<?= e(url('archive/view.php?id=' . (int)$a['archived_document_id'])) ?>"><?= e($a['document_title']) ?></a></td>
            <td><?= archive_status_badge($a['archive_status']) ?></td><td><?= archive_verification_badge($a['verification_status']) ?></td></tr>
      <?php endforeach; ?></tbody></table></div><?php endif; ?>
  </div>
  <div class="panel p-3"><h2 class="heading-sm mb-3">File record</h2>
    <dl class="details"><dt>Original name</dt><dd><?= e($scan['original_filename']) ?></dd><dt>Size</dt><dd><?= e(human_size((int)$scan['file_size'])) ?></dd><dt>Pages</dt><dd><?= (int)$scan['page_count'] ?></dd>
      <dt>SHA-256 checksum</dt><dd style="word-break:break-all"><code><?= e(substr((string)$scan['checksum'], 0, 24)) ?>…</code></dd></dl></div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
