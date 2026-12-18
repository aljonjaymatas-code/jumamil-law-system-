<?php
/** Link a page range of a scan to a signed document (create an archive record). */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'archive.manage');
$pdo = db();
$int = fn($v) => ctype_digit((string)$v) ? (int)$v : 0;

$values = ['scan' => $int($_GET['scan'] ?? 0), 'doc' => $int($_GET['doc'] ?? 0), 'start' => '', 'end' => ''];
$error = ''; $overlaps = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $values = ['scan' => $int($_POST['scan'] ?? 0), 'doc' => $int($_POST['doc'] ?? 0), 'start' => (string)($_POST['page_start'] ?? ''), 'end' => (string)($_POST['page_end'] ?? '')];
    try {
        $id = archive_create($pdo, $values['scan'], $values['doc'], $int($values['start']), $int($values['end']), !empty($_POST['confirm_overlap']), (int)$user['user_id']);
        flash('success', 'The document is archived. Next: type in the details you can read on the scanned document, then have them verified.');
        redirect('archive/view.php?id=' . $id);
    } catch (RuleViolation $ex) {
        if ($ex->getMessage() === 'overlap') { $overlaps = archive_overlaps($pdo, $values['scan'], $int($values['start']), $int($values['end'])); }
        else { $error = $ex->getMessage(); }
    } catch (PDOException $ex) { error_log('Archive failed: ' . $ex->getMessage()); $error = 'The archive record could not be saved. Please try again.'; }
}
$scans = scans_for_select($pdo);
$docs = archivable_documents($pdo);
$pageTitle = 'Archive a document';
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1 class="page-title">Archive a document</h1>
  <p class="page-subtitle">Choose the scan, the signed document, and the pages of the scan that contain it.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert--danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($overlaps): ?><div class="alert alert--warning"><strong>These pages overlap a document already linked to this scan:</strong>
  <ul><?php foreach ($overlaps as $o): ?><li><?= e($o['document_title']) ?> (pages <?= (int)$o['page_start'] ?>–<?= (int)$o['page_end'] ?>)</li><?php endforeach; ?></ul>
  <div class="choice"><input class="choice__input" type="checkbox" name="confirm_overlap" value="1" id="confirm_overlap" form="link-form"><label class="choice__label" for="confirm_overlap">The pages really are shared. Save anyway.</label></div></div><?php endif; ?>
<?php if (!$scans): ?><div class="panel p-4 max-w-form"><strong>There is no scan yet.</strong><p class="mb-0 muted">Upload the scan first. <a href="<?= e(url('archive/upload.php')) ?>">Upload scan</a></p></div>
<?php elseif (!$docs): ?><div class="panel p-4 max-w-form"><strong>Every signed document already has an active archive.</strong><p class="mb-0 muted">To rescan a document, open its archive record and use “Replace archive”.</p></div>
<?php else: ?>
<form id="link-form" class="panel p-4 max-w-form" method="post" action="<?= e(url('archive/link.php')) ?>">
  <?= csrf_field() ?>
  <div class="field"><label class="label" for="scan">Scan <span class="required">*</span></label>
    <select class="select" id="scan" name="scan" required><option value="">Choose…</option>
      <?php foreach ($scans as $s): ?><option value="<?= (int)$s['scanned_file_id'] ?>" <?= $values['scan'] === (int)$s['scanned_file_id'] ? 'selected' : '' ?>>#<?= (int)$s['scanned_file_id'] ?> · <?= e($s['original_filename']) ?> (<?= (int)$s['page_count'] ?> pages)</option><?php endforeach; ?></select></div>
  <div class="field"><label class="label" for="doc">Signed document <span class="required">*</span></label>
    <select class="select" id="doc" name="doc" required><option value="">Choose…</option>
      <?php foreach ($docs as $d): ?><option value="<?= (int)$d['request_document_id'] ?>" <?= $values['doc'] === (int)$d['request_document_id'] ? 'selected' : '' ?>>#<?= (int)$d['request_document_id'] ?> · <?= e($d['document_title']) ?> (request #<?= (int)$d['request_id'] ?>)</option><?php endforeach; ?></select>
    <div class="field__help">Only signed documents without an active archive are listed.</div></div>
  <div class="form-grid">
    <div class="form-grid__6"><label class="label" for="page_start">First page <span class="required">*</span></label><input class="input" type="number" min="1" id="page_start" name="page_start" value="<?= e($values['start']) ?>" required></div>
    <div class="form-grid__6"><label class="label" for="page_end">Last page <span class="required">*</span></label><input class="input" type="number" min="1" id="page_end" name="page_end" value="<?= e($values['end']) ?>" required></div>
  </div>
  <div class="cluster mt-3"><button class="btn btn--primary" type="submit">Archive document</button><a class="btn btn--secondary" href="<?= e(url('archive/')) ?>">Cancel</a></div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
