<?php
/** Print the approved version. Step 1 records the attempt; step 2 records whether it worked. Printing is not signing. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
$pdo = db();
$canPrint = can($user, 'document.print');

$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$doc = $id > 0 ? document_find($pdo, $id) : null;
if (!$doc) { render_not_found('Document', 'documents/', 'Back to documents', 'documents'); }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_permission($user, 'document.print');
    require_csrf();
    try {
        if (($_POST['action'] ?? '') === 'attempt') {
            document_print_attempt($pdo, $id, (int)$user['user_id']);
            flash('info', 'Print recorded as started. Use the print window, then tell the system how it went.');
            redirect('documents/print.php?id=' . $id . '&autoprint=1');
        } elseif (($_POST['action'] ?? '') === 'outcome') {
            $outcome = (string)($_POST['outcome'] ?? '');
            document_print_outcome($pdo, $id, $outcome, (string)($_POST['note'] ?? ''), (int)$user['user_id']);
            if ($outcome === 'succeeded') {
                flash('success', 'Marked as printed. The document now waits for wet-ink signatures. Printing is not signing.');
                redirect('documents/view.php?id=' . $id);
            }
            flash('warning', 'Printing was recorded as failed. You can print again.');
        }
    } catch (RuleViolation $ex) {
        flash('danger', $ex->getMessage());
    } catch (PDOException $ex) {
        error_log('Print step failed: ' . $ex->getMessage());
        flash('danger', 'The print record could not be saved. Please try again.');
    }
    redirect('documents/print.php?id=' . $id);
}

$block = document_print_block_reason($doc['document_status'], $doc['request_status']);
$version = $block === null ? document_print_version($pdo, $id) : null;
if ($block === null && !$version) { $block = 'The latest version is not approved, so it cannot be printed.'; }
$content = ''; $problem = '';
if ($block === null) { try { $content = version_content(version_find($pdo, (int)$version['version_id'])); } catch (RuleViolation $ex) { $problem = $ex->getMessage(); } }
$prints = document_prints_list($pdo, $id);
$last = $prints ? end($prints) : null;
$pending = $last !== null && $last['print_outcome'] === 'attempted';
$auto = $pending && $problem === '' && $block === null && isset($_GET['autoprint']);

$pageTitle = 'Print: ' . $doc['document_title'];
$activeNav = 'documents';
require __DIR__ . '/../includes/header.php';
?>
<div class="page-header no-print">
  <div>
    <h1 class="page-title">Print <?= $version ? 'version ' . (int)$version['version_number'] : '' ?></h1>
    <p class="page-subtitle"><?= e($doc['document_title']) ?> · <?= e($doc['type_name']) ?> · request #<?= (int)$doc['request_id'] ?> · <?= document_status_badge($doc['document_status']) ?></p>
  </div>
  <div class="page-header__actions"><a class="btn btn--secondary" href="<?= e(url('documents/view.php?id=' . $id)) ?>">Back to document</a></div>
</div>

<?php if ($block !== null): ?><div class="alert alert--info no-print"><?= icon('lock') ?> <?= e($block) ?></div><?php endif; ?>
<?php if ($problem !== ''): ?><div class="alert alert--danger no-print"><strong>Integrity warning:</strong> <?= e($problem) ?> This version cannot be printed until the problem is resolved.</div><?php endif; ?>

<div class="grid grid--main-side">
  <div>
    <?php if ($block === null && $problem === ''): ?>
      <div class="paper"><?= $content !== '' ? $content : '<p class="muted">The document is empty.</p>' ?></div>
    <?php endif; ?>
  </div>
  <div class="stack no-print">
    <?php if (!$canPrint): ?><div class="alert alert--info"><?= icon('lock') ?> Only Office Staff print documents. You can see the approved text and the print records.</div><?php endif; ?>
    <?php if ($block === null && $problem === '' && $canPrint): ?>
    <div class="panel p-3">
      <h2 class="heading-sm mb-3">Printing steps</h2>
      <ol class="small stack" style="list-style:decimal;padding-left:1.2rem">
        <li><strong>Print this version.</strong> This records the attempt and opens the print window.</li>
        <li>Print the pages on paper.</li>
        <li><strong>Tell the system how it went.</strong> Only a successful print moves the document on to wet-ink signing.</li>
      </ol>
      <p class="field__help">Printing is <strong>not</strong> signing. Each person must sign the paper copy in ink; the Managing Attorney then confirms each signature.</p>
      <form method="post" action="<?= e(url('documents/print.php?id=' . $id)) ?>" class="mt-3">
        <?= csrf_field() ?><input type="hidden" name="action" value="attempt">
        <button class="btn btn--primary btn--block" type="submit"><?= icon('file') ?> <?= $pending ? 'Start another print' : ($prints ? 'Print again' : 'Print this version') ?></button>
      </form>
      <?php if ($pending): ?>
        <button class="btn btn--secondary btn--block mt-2" type="button" data-print>Open the print window again</button>
      <?php endif; ?>
    </div>
    <?php if ($pending): ?>
    <form class="panel p-3" method="post" action="<?= e(url('documents/print.php?id=' . $id)) ?>">
      <?= csrf_field() ?><input type="hidden" name="action" value="outcome">
      <h2 class="heading-sm mb-3">How did the printing go?</h2>
      <div class="field"><label class="label" for="note">Note (optional)</label><textarea class="input" id="note" name="note" rows="2" maxlength="<?= REASON_MAX ?>"></textarea></div>
      <div class="stack">
        <button class="btn btn--primary btn--block" type="submit" name="outcome" value="succeeded"><?= icon('check-circle') ?> It printed successfully</button>
        <button class="btn btn--danger-outline btn--block" type="submit" name="outcome" value="failed"><?= icon('x-circle') ?> Printing failed</button>
      </div>
    </form>
    <?php endif; ?>
    <?php endif; ?>

    <div class="panel"><div class="panel__head"><h2>Print records</h2><small><?= count($prints) ?></small></div>
      <?php if (!$prints): ?><div class="panel__empty">Nothing printed yet.</div><?php else: ?>
      <ul class="list"><?php foreach (array_reverse($prints) as $p): ?>
        <li class="list__item small"><strong><?= e(ucfirst($p['print_outcome'])) ?></strong> · version <?= (int)$p['version_number'] ?>
          <div class="muted"><?= e($p['printed_by_name']) ?> · <?= e(fmt_dt($p['attempted_at'])) ?></div>
          <?php if ($p['outcome_note']): ?><div class="pre-line">“<?= e($p['outcome_note']) ?>”</div><?php endif; ?></li>
      <?php endforeach; ?></ul><?php endif; ?>
    </div>
  </div>
</div>
<?php if ($auto): ?><div id="autoprint" hidden></div><?php endif; ?>
<script src="<?= e(url('assets/js/print.js')) ?>" defer></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
