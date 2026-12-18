<?php
/** Signatories of a document and the Managing Attorney's confirmation of wet-ink signing. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$doc = $id > 0 ? document_find($pdo, $id) : null;
if (!$doc) { render_not_found('Document', 'documents/', 'Back to documents', 'documents'); }
$int = fn($k) => ctype_digit((string)($_POST[$k] ?? '')) ? (int)$_POST[$k] : 0;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    try {
        switch ($_POST['action'] ?? '') {
            case 'add':
                document_signatory_add($pdo, $id, $int('request_client_id'), (string)($_POST['signatory_name'] ?? ''), (string)($_POST['capacity'] ?? ''), (string)($_POST['is_required'] ?? ''), (int)$user['user_id']);
                flash('success', 'Signatory added.');
                break;
            case 'remove':
                document_signatory_remove($pdo, $id, $int('signatory_id'), (int)$user['user_id']);
                flash('success', 'Signatory removed.');
                break;
            case 'confirm':
                document_signing_confirm($pdo, $id, $int('signatory_id'), (string)($_POST['signed_date'] ?? ''), $user);
                $now = document_find($pdo, $id);
                flash('success', $now['document_status'] === 'signed_executed' ? 'Signing confirmed. Every required signatory has signed, so the document is now signed (executed).' : 'Signing confirmed.');
                break;
            default: flash('danger', 'Unknown action.');
        }
    } catch (RuleViolation $ex) {
        flash('danger', $ex->getMessage());
    } catch (PDOException $ex) {
        error_log('Signing page failed: ' . $ex->getMessage());
        flash('danger', 'The change could not be saved. Please try again.');
    }
    redirect('documents/signing.php?id=' . $id);
}

$status = $doc['document_status'];
$signatories = document_signatories_list($pdo, $id);
$parties = request_parties($pdo, (int)$doc['request_id']);
$editBlock = document_signatory_edit_block_reason($status, $doc['request_status']);
$signBlock = document_signing_block_reason($status, $doc['request_status']);
$canConfirm = can($user, 'document.confirm_signing') && $signBlock === null;
$canList = can($user, 'document.signatories');
$requiredCount = count(array_filter($signatories, fn($s) => (int)$s['is_required'] === 1));
$requiredSigned = count(array_filter($signatories, fn($s) => (int)$s['is_required'] === 1 && $s['actual_signed_date']));

$pageTitle = 'Signing: ' . $doc['document_title'];
$activeNav = 'documents';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Signatories and signing</h1>
    <p class="page-subtitle"><?= e($doc['document_title']) ?> · <?= e($doc['type_name']) ?> · request #<?= (int)$doc['request_id'] ?> · <?= document_status_badge($status) ?></p>
  </div>
  <div class="page-header__actions"><a class="btn btn--secondary" href="<?= e(url('documents/view.php?id=' . $id)) ?>">Back to document</a></div>
</div>

<div class="alert alert--neutral"><strong>How signing works.</strong> 1) The Managing Attorney approves a version. 2) It is printed. 3) Each person signs the paper in <strong>wet ink</strong>. 4) The Managing Attorney records the real signing date for each signatory here. When every <em>required</em> signatory is confirmed, the document becomes <strong>Signed (executed)</strong>.</div>
<?php if ($signBlock !== null): ?><div class="alert alert--info"><?= icon('lock') ?> <?= e($signBlock) ?></div>
<?php elseif (!is_attorney($user)): ?><div class="alert alert--info">Only the Managing Attorney confirms that a document was signed.</div><?php endif; ?>
<?php if (!$canList): ?><div class="alert alert--info">Only Office Staff list the signatories. You can confirm signing here.</div><?php endif; ?>

<div class="grid grid--main-side">
  <div class="panel">
    <div class="panel__head"><h2>Signatories</h2><small><?= $requiredSigned ?> of <?= $requiredCount ?> required signed</small></div>
    <?php if (!$signatories): ?>
      <div class="panel__empty">No signatories yet. Add at least one <strong>required</strong> signatory: a document becomes signed only when every required signatory has been confirmed.</div>
    <?php else: ?>
    <div class="table-wrap"><table class="table">
      <thead><tr><th>Name</th><th>Capacity</th><th>Must sign</th><th>Signing</th><th class="text-right">Action</th></tr></thead><tbody>
      <?php foreach ($signatories as $s): $signed = $s['actual_signed_date'] !== null; ?>
        <tr>
          <td class="semibold"><?= e($s['signatory_name']) ?><?= $s['client_name'] ? ' <span class="muted small">(client)</span>' : '' ?></td>
          <td><?= e($s['capacity'] ?? '—') ?></td>
          <td><?= (int)$s['is_required'] === 1 ? 'Required' : 'Optional' ?></td>
          <td><?php if ($signed): ?><span class="badge badge--success">Signed <?= e(fmt_date($s['actual_signed_date'])) ?></span>
              <div class="small muted">Confirmed by <?= e($s['confirmed_by_name']) ?>, recorded <?= e(fmt_dt($s['recorded_at'])) ?></div>
              <?php else: ?><span class="badge badge--secondary">Not confirmed</span><?php endif; ?></td>
          <td class="text-right">
            <?php if (!$signed && $canConfirm): ?>
              <form class="cluster" style="justify-content:flex-end" method="post" action="<?= e(url('documents/signing.php?id=' . $id)) ?>">
                <?= csrf_field() ?><input type="hidden" name="action" value="confirm"><input type="hidden" name="signatory_id" value="<?= (int)$s['document_signatory_id'] ?>">
                <input class="input input--sm" style="width:150px" type="date" name="signed_date" value="<?= e(today_local()) ?>" max="<?= e(today_local()) ?>" required aria-label="Date signed by <?= e($s['signatory_name']) ?>">
                <button class="btn btn--sm btn--primary" type="submit">Confirm signed</button>
              </form>
            <?php endif; ?>
            <?php if (!$signed && $editBlock === null && $canList): ?>
              <form method="post" action="<?= e(url('documents/signing.php?id=' . $id)) ?>" class="mt-2" onsubmit="return confirm('Remove this signatory?');">
                <?= csrf_field() ?><input type="hidden" name="action" value="remove"><input type="hidden" name="signatory_id" value="<?= (int)$s['document_signatory_id'] ?>">
                <button class="btn btn--sm btn--danger-outline" type="submit">Remove</button>
              </form>
            <?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?></tbody></table></div>
    <div class="panel__foot small muted">A confirmed signing is a permanent record and cannot be changed or removed here.</div>
    <?php endif; ?>
  </div>

  <div class="stack">
    <?php if ($editBlock === null && $canList): ?>
    <form class="panel p-3" method="post" action="<?= e(url('documents/signing.php?id=' . $id)) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="add">
      <h2 class="heading-sm mb-3">Add a signatory</h2>
      <div class="field"><label class="label" for="request_client_id">Who signs</label>
        <select class="select" id="request_client_id" name="request_client_id">
          <option value="0">Someone else (type the name)</option>
          <?php foreach ($parties as $p): ?><option value="<?= (int)$p['request_client_id'] ?>"><?= e($p['full_name']) ?><?= $p['party_role'] ? ' (' . e($p['party_role']) . ')' : '' ?></option><?php endforeach; ?>
        </select><div class="field__help">Clients of this request can be chosen from the list.</div></div>
      <div class="field"><label class="label" for="signatory_name">Name</label><input class="input" id="signatory_name" name="signatory_name" maxlength="<?= SIGNATORY_NAME_MAX ?>"><div class="field__help">Leave empty to use the chosen client’s name.</div></div>
      <div class="field"><label class="label" for="capacity">Capacity (optional)</label><input class="input" id="capacity" name="capacity" maxlength="<?= SIGNATORY_CAPACITY_MAX ?>" placeholder="e.g. seller, representative"></div>
      <fieldset class="fieldset"><legend class="fieldset__legend">Must this person sign? <span class="required">*</span></legend>
        <div class="choice"><input class="choice__input" type="radio" name="is_required" id="rq1" value="1"><label class="choice__label" for="rq1">Required</label></div>
        <div class="choice"><input class="choice__input" type="radio" name="is_required" id="rq0" value="0"><label class="choice__label" for="rq0">Optional</label></div></fieldset>
      <button class="btn btn--primary" type="submit">Add signatory</button>
    </form>
    <?php endif; ?>
  </div>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
