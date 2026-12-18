<?php
/** Notarial registration: the numbers are copied by hand from the physical Notarial Register. The system never creates them. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$doc = $id > 0 ? document_find($pdo, $id) : null;
if (!$doc) { render_not_found('Document', 'documents/', 'Back to documents', 'documents'); }
$registration = document_registration_find($pdo, $id);
$block = document_registration_block_reason($doc['document_status'], $doc['request_status']);

$values = [];
foreach (array_keys(REGISTRATION_FIELDS) as $f) { $values[$f] = (string)($registration[$f] ?? ''); }
$reason = ''; $instruction = '';
$errors = []; $duplicates = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    foreach (array_keys(REGISTRATION_FIELDS) as $f) { $values[$f] = (string)($_POST[$f] ?? ''); }
    $reason = (string)($_POST['reason'] ?? ''); $instruction = (string)($_POST['instruction_note'] ?? '');
    $check = registration_validate($values);
    $errors = $check['errors'];
    if (!$errors && $block === null) {
        $duplicates = registration_duplicates($pdo, $check['data'], $id);
        if ($duplicates && empty($_POST['confirm_duplicate'])) {
            // warn first; nothing saved yet
        } else {
            try {
                if ($registration) { document_registration_correct($pdo, $id, $values, $reason, $instruction, (int)$user['user_id']); flash('success', 'Registration corrected. The earlier values are kept in the history.'); }
                else { document_registration_save($pdo, $id, $values, (int)$user['user_id']); flash('success', 'Registration recorded.'); }
                redirect('documents/view.php?id=' . $id);
            } catch (RuleViolation $ex) { $errors['_form'] = $ex->getMessage(); }
            catch (PDOException $ex) { error_log('Registration failed: ' . $ex->getMessage()); $errors['_form'] = 'The registration could not be saved. Please try again.'; }
        }
    } elseif ($block !== null) { $errors['_form'] = $block; }
}
$changes = $registration ? registration_changes_list($pdo, (int)$registration['registration_id']) : [];
$needs = $doc['requires_registration'] ?? null;
$stmt = $pdo->prepare('SELECT requires_registration FROM document_types WHERE document_type_id = ?'); $stmt->execute([$doc['document_type_id']]); $needs = $stmt->fetchColumn();

$pageTitle = 'Registration: ' . $doc['document_title'];
$activeNav = 'documents';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Notarial registration</h1>
    <p class="page-subtitle"><?= e($doc['document_title']) ?> · <?= e($doc['type_name']) ?> · request #<?= (int)$doc['request_id'] ?> · <?= document_status_badge($doc['document_status']) ?></p>
  </div>
  <div class="page-header__actions"><a class="btn btn--secondary" href="<?= e(url('documents/view.php?id=' . $id)) ?>">Back to document</a></div>
</div>
<div class="alert alert--neutral"><strong>The physical Notarial Register is the official record.</strong> Type in exactly what is written there. The system never generates or guesses these numbers.
  This document type: registration <?= $needs === null || $needs === false ? '<strong>not decided yet</strong>' : ((int)$needs === 1 ? '<strong>required</strong>' : '<strong>not required</strong>') ?>.</div>
<?php if ($block !== null): ?><div class="alert alert--info"><?= icon('lock') ?> <?= e($block) ?></div><?php endif; ?>
<?php if (isset($errors['_form'])): ?><div class="alert alert--danger"><?= e($errors['_form']) ?></div><?php endif; ?>
<?php if (isset($errors['_fields'])): ?><div class="alert alert--danger"><?= e($errors['_fields']) ?></div><?php endif; ?>
<?php if ($duplicates): ?>
  <div class="alert alert--warning"><strong>Another document already has this Doc. No. in the same Series:</strong>
    <ul><?php foreach ($duplicates as $d): ?><li><a href="<?= e(url('documents/view.php?id=' . (int)$d['request_document_id'])) ?>" target="_blank" rel="noopener"><?= e($d['document_title']) ?></a> (document #<?= (int)$d['request_document_id'] ?>)</li><?php endforeach; ?></ul>
    <div class="choice"><input class="choice__input" type="checkbox" name="confirm_duplicate" value="1" id="confirm_duplicate" form="reg-form"><label class="choice__label" for="confirm_duplicate">I checked the register; the number is correct. Save anyway.</label></div></div>
<?php endif; ?>

<div class="grid grid--main-side">
  <div class="stack">
    <?php if ($block === null && can($user, 'registration.manage')): ?>
    <form id="reg-form" class="panel p-4" method="post" action="<?= e(url('documents/registration.php?id=' . $id)) ?>" novalidate>
      <?= csrf_field() ?>
      <h2 class="heading-md mb-3"><?= $registration ? 'Correct registration' : 'Record registration' ?></h2>
      <div class="form-grid">
        <?php foreach (REGISTRATION_FIELDS as $field => [$label, $max]): ?>
          <div class="form-grid__6"><label class="label" for="<?= e($field) ?>"><?= e($label) ?></label>
            <input class="input<?= isset($errors[$field]) ? ' is-invalid' : '' ?>" id="<?= e($field) ?>" name="<?= e($field) ?>" value="<?= e($values[$field]) ?>" maxlength="<?= $max ?>"><?= field_error($errors, $field) ?></div>
        <?php endforeach; ?>
      </div>
      <p class="field__help">At least one field is required. Copy it exactly as written in the register.</p>
      <?php if ($registration): ?>
        <div class="field mt-3"><label class="label" for="reason">Why is it being corrected? <span class="required">*</span></label><textarea class="input" id="reason" name="reason" rows="2" maxlength="<?= REASON_MAX ?>"><?= e($reason) ?></textarea></div>
        <div class="field"><label class="label" for="instruction_note">Instruction or note (optional)</label><textarea class="input" id="instruction_note" name="instruction_note" rows="2" maxlength="<?= REASON_MAX ?>"><?= e($instruction) ?></textarea></div>
      <?php endif; ?>
      <button class="btn btn--primary mt-3" type="submit"><?= $registration ? 'Save correction' : 'Record registration' ?></button>
    </form>
    <?php endif; ?>
  </div>
  <div class="stack">
    <div class="panel"><div class="panel__head"><h2>Recorded registration</h2></div>
      <div class="panel__body"><?php if (!$registration): ?><p class="muted mb-0">Nothing recorded yet.</p><?php else: ?>
        <dl class="details"><?php foreach (REGISTRATION_FIELDS as $field => [$label]): ?><dt><?= e($label) ?></dt><dd><?= e($registration[$field] ?? '—') ?></dd><?php endforeach; ?>
          <dt>Recorded</dt><dd><?= e(fmt_dt($registration['recorded_at'])) ?> by <?= e($registration['recorded_by_name']) ?></dd></dl><?php endif; ?></div></div>
    <?php if ($changes): ?>
    <div class="panel"><div class="panel__head"><h2>Correction history</h2><small><?= count($changes) ?></small></div>
      <ul class="list"><?php foreach (array_reverse($changes) as $c): ?>
        <li class="list__item small"><div class="muted"><?= e($c['changed_by_name']) ?> · <?= e(fmt_dt($c['changed_at'])) ?></div>
          <?php foreach ([['Doc. No.', 'document_number'], ['Book No.', 'book_number'], ['Page No.', 'page_number'], ['Series of', 'series_year']] as [$label, $k]):
            if (($c['previous_' . $k] ?? null) !== ($c['new_' . $k] ?? null)): ?>
            <div><?= e($label) ?>: <s><?= e($c['previous_' . $k] ?? '—') ?></s> → <strong><?= e($c['new_' . $k] ?? '—') ?></strong></div>
          <?php endif; endforeach; ?>
          <div class="pre-line mt-1">Reason: <?= e($c['reason']) ?></div><?php if ($c['instruction_note']): ?><div class="pre-line">Note: <?= e($c['instruction_note']) ?></div><?php endif; ?></li>
      <?php endforeach; ?></ul></div>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
