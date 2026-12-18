<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'document.manage');
$pdo = db();

$requestId = ctype_digit((string)($_GET['request_id'] ?? '')) ? (int)$_GET['request_id'] : 0;
$request = $requestId > 0 ? request_find($pdo, $requestId) : null;
if (!$request) { render_not_found('Request', 'requests/', 'Back to requests', 'requests'); }
if ($request['request_status'] !== 'open') {
    flash('warning', 'Documents can only be added while a request is open. This request is ' . $request['request_status'] . '.');
    redirect('requests/view.php?id=' . $requestId);
}

$values = ['template_id' => '', 'document_title' => '', 'completion_required' => ''];
$errors = [];
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $values = ['template_id' => (string)($_POST['template_id'] ?? ''), 'document_title' => (string)($_POST['document_title'] ?? ''), 'completion_required' => (string)($_POST['completion_required'] ?? '')];
    $check = document_validate_new($pdo, $_POST);
    $errors = $check['errors'];
    if (!$errors) {
        try {
            $newId = document_create($pdo, $requestId, (int)$check['template']['template_id'], $check['title'], $check['completion_required'], (int)$user['user_id']);
            flash('success', 'Document “' . $check['title'] . '” was created as a draft.');
            redirect('documents/edit.php?id=' . $newId);
        } catch (RuleViolation $ex) {
            $errors['_form'] = $ex->getMessage();
        } catch (PDOException $ex) {
            error_log('Creating document failed: ' . $ex->getMessage());
            $errors['_form'] = 'The document could not be created. Please try again.';
        }
    }
}
$templates = templates_available($pdo);
$pageTitle = 'Add document';
$activeNav = 'requests';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header"><div>
  <h1 class="page-title">Add document</h1>
  <p class="page-subtitle">To request #<?= $requestId ?> · <?= e($request['type_name']) ?>. The draft starts from the template's text.</p>
</div></div>

<?php if (!$templates): ?>
  <div class="panel p-4" style="max-width:720px"><strong>No templates are available.</strong>
    <p class="mb-0 muted">A document is created from an active template. Templates are managed by the Managing Attorney (Module 8).</p></div>
<?php else: ?>
<form class="panel p-4" style="max-width:720px" method="post" action="<?= e(url('documents/form.php?request_id=' . $requestId)) ?>" novalidate>
  <?= csrf_field() ?>
  <?php if (isset($errors['_form'])): ?><div class="alert alert--danger"><?= e($errors['_form']) ?></div><?php endif; ?>
  <div class="mb-3">
    <label class="label" for="template_id">Template <span class="text-danger">*</span></label>
    <select class="select<?= isset($errors['template_id']) ? ' is-invalid' : '' ?>" id="template_id" name="template_id" required>
      <option value="">Choose…</option>
      <?php foreach ($templates as $t): ?>
        <option value="<?= (int)$t['template_id'] ?>" <?= $values['template_id'] === (string)$t['template_id'] ? 'selected' : '' ?>><?= e($t['template_name']) ?> — <?= e($t['type_name']) ?> (version <?= (int)$t['version_number'] ?>)</option>
      <?php endforeach; ?>
    </select>
    <div class="field__help">The document type is taken from the template. The newest version of the template is used.</div>
    <?= field_error($errors, 'template_id') ?>
  </div>
  <div class="mb-3">
    <label class="label" for="document_title">Document title <span class="text-danger">*</span></label>
    <input class="input<?= isset($errors['document_title']) ? ' is-invalid' : '' ?>" id="document_title" name="document_title" value="<?= e($values['document_title']) ?>" maxlength="<?= DOCUMENT_TITLE_MAX ?>" required>
    <?= field_error($errors, 'document_title') ?>
  </div>
  <fieldset class="mb-4">
    <legend class="label">Required to complete the request? <span class="text-danger">*</span></legend>
    <div class="choice"><input class="choice__input" type="radio" name="completion_required" id="req1" value="1" <?= $values['completion_required'] === '1' ? 'checked' : '' ?>><label class="choice__label" for="req1">Yes: the request cannot be completed until this document is signed</label></div>
    <div class="choice"><input class="choice__input" type="radio" name="completion_required" id="req0" value="0" <?= $values['completion_required'] === '0' ? 'checked' : '' ?>><label class="choice__label" for="req0">No: optional</label></div>
    <?= field_error($errors, 'completion_required') ?>
  </fieldset>
  <div class="flex gap-2">
    <button class="btn btn--primary" type="submit">Create draft</button>
    <a class="btn btn--secondary" href="<?= e(url('requests/view.php?id=' . $requestId)) ?>">Cancel</a>
  </div>
</form>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
