<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'archive.manage');
$pdo = db();
$error = '';
$mismatch = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A file bigger than post_max_size arrives as an empty form: explain it instead of showing "form expired".
    if (empty($_POST) && empty($_FILES) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        $error = 'The file is larger than this server accepts (limit ' . ini_get('post_max_size') . '). Use a smaller file, or ask the administrator to raise post_max_size and upload_max_filesize in php.ini.';
    } else {
        require_csrf();
        $f = $_FILES['scan'] ?? null;
        $problems = [UPLOAD_ERR_INI_SIZE => 'The file is larger than upload_max_filesize allows (' . ini_get('upload_max_filesize') . ').', UPLOAD_ERR_FORM_SIZE => 'The file is too large.',
                     UPLOAD_ERR_PARTIAL => 'The file was only partly uploaded. Try again.', UPLOAD_ERR_NO_FILE => 'Choose a PDF file to upload.',
                     UPLOAD_ERR_NO_TMP_DIR => 'The server has no temporary folder for uploads.', UPLOAD_ERR_CANT_WRITE => 'The server could not write the file.'];
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $error = $problems[$f['error'] ?? UPLOAD_ERR_NO_FILE] ?? 'The upload failed. Try again.';
        } elseif (!is_uploaded_file($f['tmp_name'])) {
            $error = 'The upload failed. Try again.';
        } else {
            $typed = trim((string)($_POST['page_count'] ?? ''));
            $pages = $typed === '' ? null : (ctype_digit($typed) ? (int)$typed : 0);
            try {
                $res = scan_store($pdo, $f['tmp_name'], (string)$f['name'], true, $pages, !empty($_POST['confirm_pages']), (int)$user['user_id']);
                flash('success', 'The scan was uploaded and saved unchanged.');
                if ($res['duplicates']) {
                    $d = $res['duplicates'][0];
                    flash('warning', 'This exact file was already uploaded as scan #' . (int)$d['scanned_file_id'] . ' (' . $d['original_filename'] . '). Both are kept; check that this is not a double upload.');
                }
                redirect('archive/scan.php?id=' . $res['scan_id']);
            } catch (RuleViolation $ex) { $error = $ex->getMessage(); $mismatch = str_contains($error, 'I checked the page count'); }
            catch (PDOException $ex) { error_log('Scan upload failed: ' . $ex->getMessage()); $error = 'The scan could not be saved. Please try again.'; }
        }
    }
}
$pageTitle = 'Upload scan';
$activeNav = 'archive';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div><h1 class="page-title">Upload scan</h1>
  <p class="page-subtitle">The original PDF is saved exactly as uploaded and is never changed. You link its pages to signed documents afterwards.</p></div></div>
<?php if ($error !== ''): ?><div class="alert alert--danger"><?= e($error) ?></div><?php endif; ?>
<form class="panel p-4 max-w-form" method="post" action="<?= e(url('archive/upload.php')) ?>" enctype="multipart/form-data">
  <?= csrf_field() ?>
  <div class="field"><label class="label" for="scan">PDF file <span class="required">*</span></label>
    <input class="input" type="file" id="scan" name="scan" accept=".pdf,application/pdf" required>
    <div class="field__help">PDF only, up to <?= e(human_size(SCAN_MAX_BYTES)) ?>. One scan may contain several documents.</div></div>
  <div class="field"><label class="label" for="page_count">Number of pages (optional)</label>
    <input class="input" type="number" min="1" max="5000" id="page_count" name="page_count" value="<?= e($_POST['page_count'] ?? '') ?>" style="max-width:160px">
    <div class="field__help">Leave empty to count automatically. Type it if the system cannot count (some PDFs hide their pages).</div></div>
  <?php if ($mismatch): ?><div class="choice mb-3"><input class="choice__input" type="checkbox" id="confirm_pages" name="confirm_pages" value="1"><label class="choice__label" for="confirm_pages">I checked the page count; keep the number I typed.</label></div><?php endif; ?>
  <div class="cluster"><button class="btn btn--primary" type="submit">Upload scan</button><a class="btn btn--secondary" href="<?= e(url('archive/')) ?>">Cancel</a></div>
</form>
<?php require __DIR__ . '/../includes/footer.php'; ?>
