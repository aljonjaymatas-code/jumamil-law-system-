<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
require_once __DIR__ . '/../clients/picker.php';
start_session();
$user = require_login();
$pdo = db();

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$request = $id > 0 ? request_find($pdo, $id) : null;
if (!$request) { render_not_found('Request', 'requests/', 'Back to requests', 'requests'); }
$parties   = request_parties($pdo, $id);
$documents = request_documents_list($pdo, $id);
$history   = request_history($pdo, $id);
$isOpen    = $request['request_status'] === 'open';
$canEdit   = $isOpen && can($user, 'request.manage');      // staff only: the Attorney sees the request read-only
$blockers  = $isOpen ? request_completion_blockers($pdo, $id) : [];
$cancelReason = '';
foreach ($history as $h) { if ($h['to_status'] === 'cancelled') { $cancelReason = (string)$h['reason']; } }
$unsigned = count(array_filter($documents, fn($d) => !in_array($d['document_status'], ['signed_executed', 'cancelled'], true)));

$pageTitle = 'Request #' . $id;
$activeNav = 'requests';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Request #<?= $id ?> <span class=""><?= request_status_badge($request['request_status']) ?></span></h1>
    <p class="page-subtitle"><?= e($request['type_name']) ?> · <?= e(fmt_date($request['request_date'])) ?> · opened by <?= e($request['created_by_name']) ?></p>
  </div>
  <div class="flex wrap gap-2">
    <a class="btn btn--secondary" href="<?= e(url('requests/')) ?>">Back to list</a>
    <?php if ($canEdit): ?>
      <a class="btn btn--secondary" href="<?= e(url('requests/form.php?id=' . $id)) ?>"><?= icon('pencil') ?> Edit details</a>
      <button class="btn btn--primary" type="button" data-modal-open="completeModal"><?= icon('check-circle') ?> Complete</button>
      <button class="btn btn--danger-outline" type="button" data-modal-open="cancelModal"><?= icon('x-circle') ?> Cancel request</button>
    <?php endif; ?>
  </div>
</div>

<?php if ($request['request_status'] === 'completed'): ?>
  <div class="alert alert--success"><?= icon('lock') ?> This request is <strong>completed and locked</strong>. Its details, clients and history are kept and can no longer be changed.</div>
<?php elseif ($request['request_status'] === 'cancelled'): ?>
  <div class="alert alert--neutral"><?= icon('slash') ?> This request was <strong>cancelled</strong>. It stays searchable but is hidden from the active list.<?= $cancelReason !== '' ? ' Reason: ' . e($cancelReason) : ' No reason was recorded.' ?></div>
<?php endif; ?>

<div class="grid grid--main-side">
  <div>
    <div class="panel mb-3">
      <div class="panel__head"><h2>Clients</h2><small><?= count($parties) ?> on this request</small></div>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>Client</th><th>Contact</th><th>Role</th><?php if ($canEdit): ?><th class="text-right">Actions</th><?php endif; ?></tr></thead><tbody>
        <?php foreach ($parties as $p): ?>
          <tr>
            <td><a class="semibold" href="<?= e(url('clients/view.php?id=' . (int)$p['client_id'])) ?>"><?= e($p['full_name']) ?></a></td>
            <td><?= e($p['contact_number'] ?? '—') ?></td>
            <?php if ($canEdit): ?>
              <td>
                <form class="flex gap-1" method="post" action="<?= e(url('requests/action.php')) ?>">
                  <?= csrf_field() ?><input type="hidden" name="action" value="update_role"><input type="hidden" name="request_id" value="<?= $id ?>"><input type="hidden" name="request_client_id" value="<?= (int)$p['request_client_id'] ?>">
                  <input class="input input--sm" style="max-width:170px" name="party_role" value="<?= e($p['party_role'] ?? '') ?>" maxlength="<?= PARTY_ROLE_MAX ?>" placeholder="Role (optional)" aria-label="Role of <?= e($p['full_name']) ?>">
                  <button class="btn btn--sm btn--secondary" type="submit">Save</button>
                </form>
              </td>
              <td class="text-right">
                <form method="post" action="<?= e(url('requests/action.php')) ?>" onsubmit="return confirm('Remove this client from the request?');" class="inline">
                  <?= csrf_field() ?><input type="hidden" name="action" value="remove_party"><input type="hidden" name="request_id" value="<?= $id ?>"><input type="hidden" name="request_client_id" value="<?= (int)$p['request_client_id'] ?>">
                  <button class="btn btn--sm btn--danger-outline" type="submit">Remove</button>
                </form>
              </td>
            <?php else: ?><td><?= e($p['party_role'] ?? '—') ?></td><?php endif; ?>
          </tr>
        <?php endforeach; ?>
        </tbody></table></div>
      <?php if ($canEdit): ?>
      <form class="panel__foot" method="post" action="<?= e(url('requests/action.php')) ?>">
        <?= csrf_field() ?><input type="hidden" name="action" value="add_party"><input type="hidden" name="request_id" value="<?= $id ?>">
        <label class="label label--small">Add another client</label>
        <?= render_client_picker('single', [], [], PARTY_ROLE_MAX) ?>
        <button class="btn btn--sm btn--primary mt-2" type="submit" data-picker-submit disabled>Add to request</button>
      </form>
      <?php endif; ?>
    </div>

    <div class="panel">
      <div class="panel__head"><h2>Documents</h2>
        <span class="flex items-center gap-3"><small><?= count($documents) ?> in this request</small>
        <?php if ($isOpen && can($user, 'document.manage')): ?><a class="btn btn--sm btn--primary" href="<?= e(url('documents/form.php?request_id=' . $id)) ?>"><?= icon('plus') ?> Add document</a><?php endif; ?></span></div>
      <?php if (!$documents): ?>
        <div class="panel__empty">No documents yet. A request can start without documents<?= $isOpen && can($user, 'document.manage') ? '; use “Add document” when you are ready' : '' ?>.</div>
      <?php else: ?>
      <div class="table-wrap"><table class="table">
        <thead><tr><th>#</th><th>Title</th><th>Type</th><th>Required</th><th>Status</th></tr></thead><tbody>
        <?php foreach ($documents as $d): ?>
          <tr><td><?= (int)$d['request_document_id'] ?></td>
              <td><a class="semibold" href="<?= e(url('documents/view.php?id=' . (int)$d['request_document_id'])) ?>"><?= e($d['document_title']) ?></a></td>
              <td><?= e($d['type_name']) ?></td>
              <td><?= (int)$d['completion_required'] === 1 ? 'Yes' : 'No' ?></td><td><?= document_status_badge($d['document_status']) ?></td></tr>
        <?php endforeach; ?></tbody></table></div>
      <?php endif; ?>
    </div>
  </div>

  <div>
    <div class="panel mb-3 p-3">
      <h2 class="heading-sm mb-3">Details</h2>
      <dl class="mb-0 small">
        <dt class="muted">Type</dt><dd><?= e($request['type_name']) ?></dd>
        <dt class="muted">Request date</dt><dd><?= e(fmt_date($request['request_date'])) ?></dd>
        <dt class="muted">Remarks</dt><dd style="white-space:pre-line"><?= e($request['remarks'] ?? '—') ?></dd>
        <dt class="muted">Opened</dt><dd><?= e(fmt_dt($request['created_at'])) ?></dd>
        <dt class="muted">Last updated</dt><dd class="mb-0"><?= e(fmt_dt($request['updated_at'])) ?></dd>
      </dl>
    </div>
    <div class="panel">
      <div class="panel__head"><h2>History</h2></div>
      <ul class="list">
        <?php foreach (array_reverse($history) as $h): ?>
          <li class="list__item px-3 py-2 small">
            <?= $h['from_status'] === null ? 'Opened' : e(ucfirst($h['from_status'])) . ' → <strong>' . e(ucfirst($h['to_status'])) . '</strong>' ?>
            <div class="muted"><?= e($h['full_name']) ?> · <?= e(fmt_dt($h['changed_at'])) ?></div>
            <?php if ($h['reason']): ?><div>“<?= e($h['reason']) ?>”</div><?php endif; ?>
          </li>
        <?php endforeach; ?>
      </ul>
    </div>
  </div>
</div>

<?php if ($canEdit): ?>
<div class="modal" id="completeModal" role="dialog" aria-modal="true" aria-labelledby="completeTitle" aria-hidden="true"><form class="modal__dialog" method="post" action="<?= e(url('requests/action.php')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="complete"><input type="hidden" name="request_id" value="<?= $id ?>">
  <div class="modal__header"><h2 class="modal__title heading-md" id="completeTitle">Complete request #<?= $id ?></h2><button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button></div>
  <div class="modal__body">
    <?php if ($blockers): ?>
      <p class="mb-2"><strong>This request cannot be completed yet:</strong></p>
      <ul><?php foreach ($blockers as $b): ?><li><?= e($b) ?></li><?php endforeach; ?></ul>
    <?php else: ?>
      <p>Completing the request <strong>locks it</strong>: its details, clients and history can no longer be changed.</p>
      <?php if (!array_filter($documents, fn($d) => (int)$d['completion_required'] === 1 && $d['document_status'] !== 'cancelled')): ?>
        <p class="muted small mb-0">This request has no required documents.</p>
      <?php endif; ?>
    <?php endif; ?>
  </div>
  <div class="modal__footer"><button type="button" class="btn btn--secondary" data-modal-close>Not now</button><button type="submit" class="btn btn--primary" <?= $blockers ? 'disabled' : '' ?>>Complete request</button></div>
</form></div>

<div class="modal" id="cancelModal" role="dialog" aria-modal="true" aria-labelledby="cancelTitle" aria-hidden="true"><form class="modal__dialog" method="post" action="<?= e(url('requests/action.php')) ?>">
  <?= csrf_field() ?><input type="hidden" name="action" value="cancel"><input type="hidden" name="request_id" value="<?= $id ?>">
  <div class="modal__header"><h2 class="modal__title heading-md" id="cancelTitle">Cancel request #<?= $id ?></h2><button type="button" class="modal__close" data-modal-close aria-label="Close">&times;</button></div>
  <div class="modal__body">
    <p>The request stays on file and searchable, but it can no longer be changed.
    <?= $unsigned ? '<strong>' . $unsigned . ' unsigned document' . ($unsigned === 1 ? '' : 's') . ' will be cancelled with it.</strong> Signed documents are not affected.' : 'Signed documents, if any, are not affected.' ?></p>
    <label class="label" for="reason">Reason (optional)</label>
    <textarea class="input" id="reason" name="reason" rows="3" maxlength="<?= REASON_MAX ?>"></textarea>
  </div>
  <div class="modal__footer"><button type="button" class="btn btn--secondary" data-modal-close>Keep request</button><button type="submit" class="btn btn--danger">Cancel request</button></div>
</form></div>
<script src="<?= e(url('assets/js/client-picker.js')) ?>" defer></script>
<?php endif; ?>
<?php require __DIR__ . '/../includes/footer.php'; ?>
