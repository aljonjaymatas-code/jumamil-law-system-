<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
require_once __DIR__ . '/../archive/functions.php';
start_session();
$user = require_login();
$pdo = db();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$doc = $id > 0 ? document_find($pdo, $id) : null;
if (!$doc) { render_not_found('Document', 'documents/', 'Back to documents', 'documents'); }
$history  = document_history($pdo, $id);
$versions = document_versions_list($pdo, $id);
$reviews  = document_reviews_list($pdo, $id);
$latest   = $versions[0] ?? null;
$prints   = document_prints_list($pdo, $id);
$signatories = document_signatories_list($pdo, $id);
$registration = document_registration_find($pdo, $id);
$archives = archives_for_document($pdo, $id);
$status   = $doc['document_status'];

$editBlock   = document_edit_block_reason($status, $doc['request_status']);
$cancelBlock = document_cancel_block_reason($status, $doc['request_status']);
$submitBlock = document_submit_block_reason($status, $doc['request_status'], (string)$doc['working_content']);
$reviewBlock = document_review_block_reason($status, $doc['request_status']);
$printBlock  = document_print_block_reason($status, $doc['request_status']);
$regBlock    = document_registration_block_reason($status, $doc['request_status']);
$canReview   = is_attorney($user) && $reviewBlock === null && $latest !== null && (int)$latest['created_by'] !== (int)$user['user_id'];
$ownSubmission = is_attorney($user) && $reviewBlock === null && $latest !== null && (int)$latest['created_by'] === (int)$user['user_id'];

$cancelNote = '';
foreach ($history as $h) { if ($h['to_status'] === 'cancelled') { $cancelNote = (string)$h['note']; } }
$lastRevision = null;
foreach ($reviews as $r) { if ($r['decision'] === 'revision_required') { $lastRevision = $r; } }
$approval = null;
foreach ($reviews as $r) { if ($r['decision'] === 'approved') { $approval = $r; } }

// Which text to show: the editable working copy while drafting; otherwise the exact, checksum-verified text of the latest version.
$shown = (string)$doc['working_content'];
$shownLabel = in_array($status, EDITABLE_STATUSES, true) ? 'Working draft' : 'Document text';
$integrityProblem = '';
if (!in_array($status, EDITABLE_STATUSES, true) && $latest) {
    try { $shown = version_content(version_find($pdo, (int)$latest['version_id'])); $shownLabel = 'Document text · version ' . (int)$latest['version_number']; }
    catch (RuleViolation $ex) { $integrityProblem = $ex->getMessage(); }
}

$pageTitle = $doc['document_title'];
$activeNav = 'documents';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title"><?= e($doc['document_title']) ?> <?= document_status_badge($status) ?></h1>
    <p class="page-subtitle"><?= e($doc['type_name']) ?> · request <a href="<?= e(url('requests/view.php?id=' . (int)$doc['request_id'])) ?>">#<?= (int)$doc['request_id'] ?></a> · document #<?= $id ?></p>
  </div>
  <div class="page-header__actions">
    <a class="btn btn--secondary" href="<?= e(url('requests/view.php?id=' . (int)$doc['request_id'])) ?>">Back to request</a>
    <?php if ($editBlock === null && can($user, 'document.manage')): ?><a class="btn btn--secondary" href="<?= e(url('documents/edit.php?id=' . $id)) ?>"><?= icon('pencil') ?> Edit draft</a><?php endif; ?>
    <?php if ($submitBlock === null && can($user, 'document.manage')): ?><button class="btn btn--primary" type="button" data-modal-open="submitModal"><?= icon('check-circle') ?> Submit for review</button><?php endif; ?>
    <?php if ($canReview): ?><a class="btn btn--primary" href="<?= e(url('documents/review.php?id=' . $id)) ?>"><?= icon('check-circle') ?> Review</a><?php endif; ?>
    <?php if ($cancelBlock === null && can($user, 'document.manage')): ?><button class="btn btn--danger-outline" type="button" data-modal-open="cancelDocModal"><?= icon('x-circle') ?> Cancel document</button><?php endif; ?>
  </div>
</div>

<?php if ($status === 'cancelled'): ?>
  <div class="alert alert--neutral"><?= icon('slash') ?> This document was <strong>cancelled</strong> and is kept for the record.<?= $cancelNote !== '' ? ' Reason: ' . e($cancelNote) : '' ?></div>
<?php elseif ($status === 'revision_required' && $lastRevision): ?>
  <div class="alert alert--warning"><strong>Revision requested</strong> on version <?= (int)$lastRevision['version_number'] ?> by <?= e($lastRevision['reviewer']) ?> (<?= e(fmt_dt($lastRevision['reviewed_at'])) ?>):
    <div class="pre-line mt-1"><?= e($lastRevision['comments']) ?></div>
    <div class="small mt-2">Edit the draft, then submit it again. It will be saved as a new version.</div></div>
<?php elseif (in_array($status, REVIEWABLE_STATUSES, true)): ?>
  <div class="alert alert--info"><?= icon('lock') ?> Version <?= (int)($latest['version_number'] ?? 0) ?> is <strong>waiting for the Managing Attorney’s review</strong> and is locked.
    <?= $ownSubmission ? ' You submitted this version yourself, so you cannot review it.' : '' ?></div>
<?php elseif ($status === 'approved_for_printing' && $approval): ?>
  <div class="alert alert--success"><strong>Approved</strong> by <?= e($approval['reviewer']) ?> on <?= e(fmt_dt($approval['reviewed_at'])) ?> (version <?= (int)$approval['version_number'] ?>).
    <?= $approval['comments'] ? 'Comment: ' . e($approval['comments']) : '' ?>
    <div class="small mt-2"><strong>Next:</strong> print the approved version, then the people sign it in wet ink.</div></div>
<?php elseif ($status === 'awaiting_wet_ink_signature'): ?>
  <div class="alert alert--info"><strong>Printed and waiting for wet-ink signatures.</strong> The Managing Attorney confirms each signature on the <a href="<?= e(url('documents/signing.php?id=' . $id)) ?>">signing page</a>. Printing is not signing.</div>
<?php elseif ($status === 'signed_executed'): ?>
  <div class="alert alert--success"><strong>Signed (executed).</strong> <?= $registration ? 'The notarial registration is recorded.' : 'Next: record the notarial registration from the physical Notarial Register.' ?><?= $archives ? '' : ' The scan is not archived yet.' ?></div>
<?php elseif ($editBlock !== null): ?>
  <div class="alert alert--info"><?= icon('lock') ?> <?= e($editBlock) ?></div>
<?php endif; ?>
<?php if ($integrityProblem !== ''): ?>
  <div class="alert alert--danger"><strong>Integrity warning:</strong> <?= e($integrityProblem) ?> The working copy is shown instead.</div>
<?php endif; ?>

<div class="grid grid--main-side">
  <div class="stack">
    <div class="panel">
      <div class="panel__head"><h2><?= e($shownLabel) ?></h2>
        <small><?= in_array($status, EDITABLE_STATUSES, true) ? ($doc['working_saved_at'] ? 'Last saved ' . e(fmt_dt($doc['working_saved_at'])) . ' by ' . e($doc['working_saved_by_name'] ?? '—') : 'Never saved') : 'Read only' ?></small></div>
      <div class="p-3">
        <?php if (trim($shown) === ''): ?><p class="muted mb-0">The document is empty.</p>
        <?php else: ?><div class="paper"><?= sanitize_html($shown) ?></div><?php endif; ?>
      </div>
    </div>

    <div class="panel">
      <div class="panel__head"><h2>Versions and reviews</h2><small><?= count($versions) ?> version<?= count($versions) === 1 ? '' : 's' ?></small></div>
      <?php if (!$versions): ?>
        <div class="panel__empty">Not submitted yet. Saving a draft does not create a version; submitting for review creates version 1.</div>
      <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Version</th><th>Submitted</th><th>By</th><th>Review</th><th class="text-right">Copy</th></tr></thead><tbody>
        <?php foreach ($versions as $v): ?>
          <tr>
            <td class="semibold">v<?= (int)$v['version_number'] ?></td>
            <td class="nowrap"><?= e(fmt_dt($v['created_at'])) ?></td>
            <td><?= e($v['submitted_by']) ?></td>
            <td><?= $v['decision'] === 'approved' ? '<span class="badge badge--success">Approved</span>' : ($v['decision'] === 'revision_required' ? '<span class="badge badge--warning">Revision requested</span>' : '<span class="badge badge--info">Awaiting review</span>') ?></td>
            <td class="text-right"><a class="btn btn--sm btn--secondary" href="<?= e(url('documents/version.php?id=' . (int)$v['version_id'])) ?>">View exact copy</a></td>
          </tr>
        <?php endforeach; ?></tbody></table></div>
      <?php if ($reviews): ?>
      <ul class="list">
        <?php foreach (array_reverse($reviews) as $r): ?>
          <li class="list__item small">
            <strong><?= $r['decision'] === 'approved' ? 'Approved' : 'Revision requested' ?></strong> on version <?= (int)$r['version_number'] ?> by <?= e($r['reviewer']) ?>
            <span class="muted"> · <?= e(fmt_dt($r['reviewed_at'])) ?></span>
            <?php if ($r['comments']): ?><div class="pre-line mt-1"><?= e($r['comments']) ?></div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
      <?php endif; ?>
      <?php endif; ?>
    </div>

    <?php if (in_array($status, ['approved_for_printing', 'awaiting_wet_ink_signature', 'signed_executed'], true) || $signatories || $prints): ?>
    <div class="panel">
      <div class="panel__head"><h2>Printing and signing</h2>
        <span class="cluster">
          <?php if ($printBlock === null && can($user, 'document.print')): ?><a class="btn btn--sm btn--primary" href="<?= e(url('documents/print.php?id=' . $id)) ?>"><?= icon('file') ?> Print this version</a><?php endif; ?>
          <a class="btn btn--sm btn--secondary" href="<?= e(url('documents/signing.php?id=' . $id)) ?>">Signatories and signing</a>
        </span></div>
      <div class="panel__body">
        <dl class="details">
          <dt>Printing</dt>
          <dd><?php if (!$prints): ?>Not printed yet.<?php else: $lastPrint = end($prints); ?><?= count($prints) ?> record<?= count($prints) === 1 ? '' : 's' ?>. Latest: <strong><?= e(ucfirst($lastPrint['print_outcome'])) ?></strong> (version <?= (int)$lastPrint['version_number'] ?>, <?= e($lastPrint['printed_by_name']) ?>, <?= e(fmt_dt($lastPrint['attempted_at'])) ?>)<?php endif; ?></dd>
          <dt>Signatories</dt>
          <dd><?php if (!$signatories): ?>None listed yet.<?php else: ?><?php foreach ($signatories as $sg): ?>
            <div><?= e($sg['signatory_name']) ?><?= $sg['capacity'] ? ' <span class="muted">(' . e($sg['capacity']) . ')</span>' : '' ?> ·
              <?= $sg['actual_signed_date'] ? '<span class="badge badge--success">Signed ' . e(fmt_date($sg['actual_signed_date'])) . '</span>' : '<span class="badge badge--secondary">' . ((int)$sg['is_required'] === 1 ? 'Required, not signed yet' : 'Optional, not signed') . '</span>' ?></div>
          <?php endforeach; ?><?php endif; ?></dd>
        </dl>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($status === 'signed_executed' || $archives): ?>
    <div class="panel">
      <div class="panel__head"><h2>Archive</h2>
        <?php $activeArch = null; foreach ($archives as $ar) { if ($ar['archive_status'] === 'active') { $activeArch = $ar; break; } } ?>
        <?php if (!$activeArch && $status === 'signed_executed' && can($user, 'archive.manage')): ?><a class="btn btn--sm btn--primary" href="<?= e(url('archive/link.php?doc=' . $id)) ?>">Archive from a scan</a><?php endif; ?></div>
      <div class="panel__body">
        <?php if (!$archives): ?><p class="muted mb-0">Not archived yet. Upload the scan, then link its pages to this document.</p>
        <?php else: foreach ($archives as $ar): ?>
          <div class="mb-2"><a class="semibold" href="<?= e(url('archive/view.php?id=' . (int)$ar['archived_document_id'])) ?>">Scan #<?= (int)$ar['scanned_file_id'] ?>, pages <?= (int)$ar['page_start'] ?>–<?= (int)$ar['page_end'] ?></a>
            <?= archive_status_badge($ar['archive_status']) ?> <?= $ar['archive_status'] === 'active' ? archive_verification_badge($ar['verification_status']) : '' ?></div>
        <?php endforeach; endif; ?>
      </div>
    </div>
    <?php endif; ?>

    <?php if ($registration || $status === 'signed_executed'): ?>
    <div class="panel">
      <div class="panel__head"><h2>Notarial registration</h2>
        <?php if ($regBlock === null && can($user, 'registration.manage')): ?><a class="btn btn--sm <?= $registration ? 'btn--secondary' : 'btn--primary' ?>" href="<?= e(url('documents/registration.php?id=' . $id)) ?>"><?= $registration ? 'Correct registration' : 'Record registration' ?></a><?php endif; ?></div>
      <div class="panel__body">
        <?php if ($registration): ?>
          <dl class="details">
            <?php foreach (REGISTRATION_FIELDS as $field => [$label]): ?><dt><?= e($label) ?></dt><dd><?= e($registration[$field] ?? '—') ?></dd><?php endforeach; ?>
            <dt>Recorded</dt><dd><?= e(fmt_dt($registration['recorded_at'])) ?> by <?= e($registration['recorded_by_name']) ?></dd>
          </dl>
          <a class="small" href="<?= e(url('documents/registration.php?id=' . $id)) ?>">Registration history</a>
        <?php else: ?><p class="muted mb-0">Not recorded yet.</p><?php endif; ?>
      </div>
    </div>
    <?php endif; ?>
  </div>

  <div class="stack">
    <div class="panel p-3">
      <h2 class="heading-sm mb-3">Details</h2>
      <dl class="details">
        <dt>Type</dt><dd><?= e($doc['type_name']) ?></dd>
        <dt>Template used</dt><dd><?= e($doc['template_name']) ?> (version <?= (int)$doc['template_version_number'] ?>)</dd>
        <dt>Current version</dt><dd><?= $latest ? 'v' . (int)$latest['version_number'] : 'None yet (draft only)' ?></dd>
        <dt>Required to complete the request</dt><dd><?= (int)$doc['completion_required'] === 1 ? 'Yes' : 'No' ?></dd>
        <dt>Created</dt><dd><?= e(fmt_dt($doc['created_at'])) ?> by <?= e($doc['created_by_name']) ?></dd>
      </dl>
    </div>
    <div class="panel">
      <div class="panel__head"><h2>History</h2></div>
      <ul class="list">
        <?php foreach (array_reverse($history) as $h): ?>
          <li class="list__item small">
            <?= $h['from_status'] === null ? 'Created as <strong>' . e(DOCUMENT_STATUS_LABELS[$h['to_status']][0] ?? $h['to_status']) . '</strong>'
                : e(DOCUMENT_STATUS_LABELS[$h['from_status']][0] ?? $h['from_status']) . ' → <strong>' . e(DOCUMENT_STATUS_LABELS[$h['to_status']][0] ?? $h['to_status']) . '</strong>' ?>
            <div class="muted"><?= e($h['full_name']) ?> · <?= e(fmt_dt($h['changed_at'])) ?></div>
            <?php if ($h['note']): ?><div class="pre-line">“<?= e($h['note']) ?>”</div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>

<?php if ($submitBlock === null && can($user, 'document.manage')): ?>
<div class="modal" id="submitModal" role="dialog" aria-modal="true" aria-labelledby="submitTitle" aria-hidden="true"><form class="modal__dialog" method="post" action="<?= e(url('documents/action.php')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="submit"><input type="hidden" name="document_id" value="<?= $id ?>">
  <div class="modal__header"><h2 class="modal__title" id="submitTitle">Submit for review</h2><button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button></div>
  <div class="modal__body">
    <p>This saves an <strong>unchangeable copy</strong> of the document as <strong>version <?= $latest ? (int)$latest['version_number'] + 1 : 1 ?></strong> and sends it to the Managing Attorney.
       The document is <strong>locked</strong> until it is reviewed. Unsaved edits in the editor are not included.</p>
    <label class="label" for="note">Note to the reviewer (optional)</label>
    <textarea class="input" id="note" name="note" rows="3" maxlength="<?= SUBMIT_NOTE_MAX ?>"></textarea>
  </div>
  <div class="modal__footer"><button type="button" class="btn btn--secondary" data-modal-close>Not yet</button><button type="submit" class="btn btn--primary">Submit version <?= $latest ? (int)$latest['version_number'] + 1 : 1 ?></button></div>
</form></div>
<?php endif; ?>
<?php if ($cancelBlock === null && can($user, 'document.manage')): ?>
<div class="modal" id="cancelDocModal" role="dialog" aria-modal="true" aria-labelledby="cancelDocTitle" aria-hidden="true"><form class="modal__dialog" method="post" action="<?= e(url('documents/action.php')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="document_id" value="<?= $id ?>">
  <div class="modal__header"><h2 class="modal__title" id="cancelDocTitle">Cancel this document?</h2><button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button></div>
  <div class="modal__body">
    <p>“<?= e($doc['document_title']) ?>” stays on file and searchable, but it can no longer be edited. Its request is not affected.<?= $versions ? ' Its submitted versions and reviews are kept.' : '' ?></p>
    <label class="label" for="reason">Reason (optional)</label>
    <textarea class="input" id="reason" name="reason" rows="3" maxlength="<?= REASON_MAX ?>"></textarea>
  </div>
  <div class="modal__footer"><button type="button" class="btn btn--secondary" data-modal-close>Keep document</button><button type="submit" class="btn btn--danger">Cancel document</button></div>
</form></div>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
