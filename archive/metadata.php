<?php
/** Type in (or correct) the details read from the scanned document. Nothing is read automatically. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'archive.manage');
$pdo = db();
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$a = $id > 0 ? archive_find($pdo, $id) : null;
if (!$a) { render_not_found('Archive record', 'archive/?tab=records', 'Back to archived documents', 'archive'); }
if ($a['archive_status'] !== 'active') { flash('warning', 'This archive record was replaced, so its details cannot be changed.'); redirect('archive/view.php?id=' . $id); }
$meta = archive_metadata_find($pdo, $id);
$fields = ['document_date', 'official_document_number', 'register_book_number', 'register_page_number', 'register_series_year'];
$values = []; foreach ($fields as $f) { $values[$f] = (string)($meta[$f] ?? ''); }
$reason = ''; $errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    foreach ($fields as $f) { $values[$f] = (string)($_POST[$f] ?? ''); }
    $reason = (string)($_POST['reason'] ?? '');
    $check = archive_metadata_validate($values);
    $errors = $check['errors'];
    if (!$errors) {
        try {
            if ($meta) { archive_metadata_correct($pdo, $id, $values, $reason, (int)$user['user_id']); flash('success', 'Details corrected. They need to be verified again.'); }
            else { archive_metadata_save($pdo, $id, $values, (int)$user['user_id']); flash('success', 'Details recorded. Compare them with the scan, then verify them.'); }
            redirect('archive/view.php?id=' . $id);
        } catch (RuleViolation $ex) { $errors['_form'] = $ex->getMessage(); }
        catch (PDOException $ex) { error_log('Archive details failed: ' . $ex->getMessage()); $errors['_form'] = 'The details could not be saved. Please try again.'; }
    }
}
$pageTitle = $meta ? 'Correct archive details' : 'Record archive details';
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1 class="page-title"><?= $meta ? 'Correct archive details' : 'Record archive details' ?></h1>
  <p class="page-subtitle"><?= e($a['document_title']) ?> · scan #<?= (int)$a['scanned_file_id'] ?>, pages <?= (int)$a['page_start'] ?>–<?= (int)$a['page_end'] ?></p></div>
  <div class="page-header__actions"><a class="btn btn--secondary" target="_blank" rel="noopener" href="<?= e(url('archive/file.php?id=' . (int)$a['scanned_file_id']) . '#page=' . (int)$a['page_start']) ?>">View scanned pages</a></div></div>
<div class="alert alert--neutral">Type exactly what is written on the <strong>scanned document</strong>. This is a separate record from the notarial registration entered earlier; the two are never copied into each other. Nothing here is read automatically.</div>
<?php if (isset($errors['_form'])): ?><div class="alert alert--danger"><?= e($errors['_form']) ?></div><?php endif; ?>
<?php if (isset($errors['_fields'])): ?><div class="alert alert--danger"><?= e($errors['_fields']) ?></div><?php endif; ?>
<?php if ($meta && $meta['verification_status'] === 'verified'): ?><div class="alert alert--warning">These details are <strong>verified</strong>. Saving a correction makes them <strong>need verification again</strong>.</div><?php endif; ?>
<form class="panel p-4 max-w-form" method="post" action="<?= e(url('archive/metadata.php?id=' . $id)) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="form-grid">
    <div class="form-grid__6"><label class="label" for="document_date">Document date</label><input class="input<?= isset($errors['document_date']) ? ' is-invalid' : '' ?>" type="date" id="document_date" name="document_date" value="<?= e($values['document_date']) ?>" max="<?= e(today_local()) ?>"><?= field_error($errors, 'document_date') ?></div>
    <?php foreach (ARCHIVE_META_FIELDS as $f => [$label, $max]): ?>
      <div class="form-grid__6"><label class="label" for="<?= e($f) ?>"><?= e($label) ?></label><input class="input<?= isset($errors[$f]) ? ' is-invalid' : '' ?>" id="<?= e($f) ?>" name="<?= e($f) ?>" value="<?= e($values[$f]) ?>" maxlength="<?= $max ?>"><?= field_error($errors, $f) ?></div>
    <?php endforeach; ?>
  </div>
  <p class="field__help">At least one detail is needed.</p>
  <?php if ($meta): ?><div class="field mt-3"><label class="label" for="reason">Why is it being corrected? <span class="required">*</span></label><textarea class="input" id="reason" name="reason" rows="2" maxlength="<?= ARCHIVE_REASON_MAX ?>"><?= e($reason) ?></textarea></div><?php endif; ?>
  <div class="cluster mt-3"><button class="btn btn--primary" type="submit"><?= $meta ? 'Save correction' : 'Record details' ?></button><a class="btn btn--secondary" href="<?= e(url('archive/view.php?id=' . $id)) ?>">Cancel</a></div>
</form>
<?php require __DIR__ . '/../includes/footer.php'; ?>
