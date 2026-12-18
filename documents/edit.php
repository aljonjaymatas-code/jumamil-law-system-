<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'document.manage');
$pdo = db();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$doc = $id > 0 ? document_find($pdo, $id) : null;
if (!$doc) { render_not_found('Document', 'documents/', 'Back to documents', 'documents'); }
if ($reason = document_edit_block_reason($doc['document_status'], $doc['request_status'])) {
    flash('warning', $reason . ' It cannot be edited.');
    redirect('documents/view.php?id=' . $id);
}

$content = (string)$doc['working_content'];
$loadedAt = (string)$doc['working_saved_at'];
$conflict = false;
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $posted = (string)($_POST['content'] ?? '');
    try {
        document_save_draft($pdo, $id, $posted, (string)($_POST['loaded_at'] ?? ''), false, (int)$user['user_id']);
        flash('success', 'Draft saved at ' . fmt_dt(gmdate('Y-m-d H:i:s'), 'g:i:s A') . '.');
        redirect(($_POST['after'] ?? '') === 'close' ? 'documents/view.php?id=' . $id : 'documents/edit.php?id=' . $id);
    } catch (RuleViolation $ex) {
        if ($ex->getMessage() === 'conflict') {
            $conflict = true;                                  // keep what the person typed; do not lose it
            $content = sanitize_html($posted);
            $fresh = document_find($pdo, $id);
            $loadedAt = (string)$fresh['working_saved_at'];
            $doc = $fresh;
        } else {
            $error = $ex->getMessage();
            $content = sanitize_html($posted);
        }
    }
}

$pageTitle = 'Edit: ' . $doc['document_title'];
$activeNav = 'documents';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Edit draft</h1>
    <p class="page-subtitle"><?= e($doc['document_title']) ?> · <?= e($doc['type_name']) ?> · request #<?= (int)$doc['request_id'] ?> · <?= document_status_badge($doc['document_status']) ?></p>
  </div>
</div>
<?php if ($conflict): ?>
  <div class="alert alert--warning"><strong>Someone else saved this document while you were editing.</strong>
    Their save was at <?= e(fmt_dt($doc['working_saved_at'])) ?> by <?= e($doc['working_saved_by_name'] ?? 'another user') ?>.
    Your text is shown below and is <strong>not saved yet</strong>. If you save now, it replaces their version.
    <a href="<?= e(url('documents/view.php?id=' . $id)) ?>" target="_blank" rel="noopener">View their saved version</a> (new tab).</div>
<?php endif; ?>
<?php if ($error !== ''): ?><div class="alert alert--danger"><?= e($error) ?></div><?php endif; ?>

<form id="editor-form" method="post" action="<?= e(url('documents/edit.php?id=' . $id)) ?>">
  <?= csrf_field() ?>
  <input type="hidden" name="loaded_at" value="<?= e($loadedAt) ?>">
  <input type="hidden" name="content" id="content-field" value="">
  <div class="panel">
    <div class="editor__toolbar" role="toolbar" aria-label="Formatting">
      <button type="button" class="editor__btn" data-cmd="bold" title="Bold (Ctrl+B)"><strong>B</strong></button>
      <button type="button" class="editor__btn" data-cmd="italic" title="Italic (Ctrl+I)"><em>I</em></button>
      <button type="button" class="editor__btn" data-cmd="underline" title="Underline (Ctrl+U)"><u>U</u></button>
      <span class="editor__sep"></span>
      <button type="button" class="editor__btn" data-cmd="formatBlock" data-value="h2" title="Heading">Heading</button>
      <button type="button" class="editor__btn" data-cmd="formatBlock" data-value="p" title="Normal paragraph">Paragraph</button>
      <span class="editor__sep"></span>
      <button type="button" class="editor__btn" data-cmd="insertUnorderedList" title="Bulleted list">&bull; List</button>
      <button type="button" class="editor__btn" data-cmd="insertOrderedList" title="Numbered list">1. List</button>
      <span class="editor__sep"></span>
      <button type="button" class="editor__btn" data-cmd="justifyLeft" title="Align left">Left</button>
      <button type="button" class="editor__btn" data-cmd="justifyCenter" title="Center">Center</button>
      <button type="button" class="editor__btn" data-cmd="justifyFull" title="Justify">Justify</button>
      <span class="editor__sep"></span>
      <button type="button" class="editor__btn" data-cmd="undo" title="Undo">Undo</button>
      <button type="button" class="editor__btn" data-cmd="redo" title="Redo">Redo</button>
      <button type="button" class="editor__btn" data-cmd="removeFormat" title="Clear formatting">Clear</button>
    </div>
    <div class="p-3"><div id="editor" class="paper paper--edit" contenteditable="true" spellcheck="true" role="textbox" aria-multiline="true" aria-label="Document text"><?= sanitize_html($content) ?></div></div>
    <div class="flex wrap gap-2 items-center panel__foot">
      <button class="btn btn--primary" type="submit" name="after" value="stay">Save draft</button>
      <button class="btn btn--secondary" type="submit" name="after" value="close">Save and close</button>
      <a class="btn btn--secondary" href="<?= e(url('documents/view.php?id=' . $id)) ?>">Close without saving</a>
      <small class="muted ml-auto" id="dirty-note">Last saved <?= $doc['working_saved_at'] ? e(fmt_dt($doc['working_saved_at'])) : 'never' ?>. Saving a draft does not create a version.</small>
    </div>
  </div>
</form>
<script src="<?= e(url('assets/js/editor.js')) ?>" defer></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
