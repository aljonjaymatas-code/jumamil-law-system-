<?php
/** Replace an archive (a rescan). The old record is kept as "superseded". */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'archive.manage');
$pdo = db();
$int = fn($v) => ctype_digit((string)$v) ? (int)$v : 0;
$id = $int($_GET['id'] ?? 0);
$a = $id > 0 ? archive_find($pdo, $id) : null;
if (!$a) { render_not_found('Archive record', 'archive/?tab=records', 'Back to archived documents', 'archive'); }
if ($a['archive_status'] !== 'active') { flash('warning', 'This archive record was already replaced.'); redirect('archive/view.php?id=' . $id); }

$values = ['scan' => 0, 'start' => '', 'end' => '', 'reason' => ''];
$error = ''; $overlaps = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $values = ['scan' => $int($_POST['scan'] ?? 0), 'start' => (string)($_POST['page_start'] ?? ''), 'end' => (string)($_POST['page_end'] ?? ''), 'reason' => (string)($_POST['reason'] ?? '')];
    try {
        $new = archive_supersede($pdo, $id, $values['scan'], $int($values['start']), $int($values['end']), $values['reason'], !empty($_POST['confirm_overlap']), (int)$user['user_id']);
        flash('success', 'The archive was replaced. The old record is kept as “superseded”. Record and verify the details of the new one.');
        redirect('archive/view.php?id=' . $new);
    } catch (RuleViolation $ex) {
        if ($ex->getMessage() === 'overlap') { $overlaps = archive_overlaps($pdo, $values['scan'], $int($values['start']), $int($values['end']), $id); }
        else { $error = $ex->getMessage(); }
    } catch (PDOException $ex) { error_log('Replace failed: ' . $ex->getMessage()); $error = 'The archive could not be replaced. Please try again.'; }
}
$scans = scans_for_select($pdo);
$pageTitle = 'Replace archive';
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1 class="page-title">Replace archive</h1><p class="page-subtitle"><?= e($a['document_title']) ?> · currently scan #<?= (int)$a['scanned_file_id'] ?>, pages <?= (int)$a['page_start'] ?>–<?= (int)$a['page_end'] ?></p></div></div>
<div class="alert alert--neutral">Use this when the document was <strong>scanned again</strong>. The current record is kept as “superseded” (who, when and why). The new record starts without details: they must be recorded and verified again.</div>
<?php if ($error !== ''): ?><div class="alert alert--danger"><?= e($error) ?></div><?php endif; ?>
<?php if ($overlaps): ?><div class="alert alert--warning"><strong>These pages overlap another document on that scan:</strong><ul><?php foreach ($overlaps as $o): ?><li><?= e($o['document_title']) ?> (pages <?= (int)$o['page_start'] ?>–<?= (int)$o['page_end'] ?>)</li><?php endforeach; ?></ul>
  <div class="choice"><input class="choice__input" type="checkbox" name="confirm_overlap" value="1" id="confirm_overlap" form="replace-form"><label class="choice__label" for="confirm_overlap">The pages really are shared. Save anyway.</label></div></div><?php endif; ?>
<form id="replace-form" class="panel p-4 max-w-form" method="post" action="<?= e(url('archive/replace.php?id=' . $id)) ?>">
  <?= csrf_field() ?>
  <div class="field"><label class="label" for="scan">New scan <span class="required">*</span></label>
    <select class="select" id="scan" name="scan" required><option value="">Choose…</option>
      <?php foreach ($scans as $s): ?><option value="<?= (int)$s['scanned_file_id'] ?>" <?= $values['scan'] === (int)$s['scanned_file_id'] ? 'selected' : '' ?>>#<?= (int)$s['scanned_file_id'] ?> · <?= e($s['original_filename']) ?> (<?= (int)$s['page_count'] ?> pages)</option><?php endforeach; ?></select>
    <div class="field__help">Not uploaded yet? <a href="<?= e(url('archive/upload.php')) ?>" target="_blank" rel="noopener">Upload the new scan</a> (new tab), then reload this page.</div></div>
  <div class="form-grid"><div class="form-grid__6"><label class="label" for="page_start">First page <span class="required">*</span></label><input class="input" type="number" min="1" id="page_start" name="page_start" value="<?= e($values['start']) ?>" required></div>
    <div class="form-grid__6"><label class="label" for="page_end">Last page <span class="required">*</span></label><input class="input" type="number" min="1" id="page_end" name="page_end" value="<?= e($values['end']) ?>" required></div></div>
  <div class="field mt-3"><label class="label" for="reason">Why is the archive being replaced? <span class="required">*</span></label><textarea class="input" id="reason" name="reason" rows="2" maxlength="<?= ARCHIVE_REASON_MAX ?>"><?= e($values['reason']) ?></textarea></div>
  <div class="cluster"><button class="btn btn--primary" type="submit">Replace archive</button><a class="btn btn--secondary" href="<?= e(url('archive/view.php?id=' . $id)) ?>">Cancel</a></div>
</form>
<?php require __DIR__ . '/../includes/footer.php'; ?>
