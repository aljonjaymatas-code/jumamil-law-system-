<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
require_once __DIR__ . '/../clients/picker.php';
start_session();
$user = require_login();
require_permission($user, 'request.manage');
$pdo = db();

$editing = isset($_GET['id']);
$id = $editing && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$request = null;
if ($editing) {
    $request = $id > 0 ? request_find($pdo, $id) : null;
    if (!$request) { render_not_found('Request', 'requests/', 'Back to requests', 'requests'); }
    if ($request['request_status'] !== 'open') {
        flash('warning', 'This request is ' . $request['request_status'] . ' and can no longer be edited.');
        redirect('requests/view.php?id=' . $id);
    }
}

$values = [
    'request_type_id' => (string)($request['request_type_id'] ?? ''),
    'request_date'    => $request['request_date'] ?? date('Y-m-d'),
    'remarks'         => $request['remarks'] ?? '',
];
$selectedParties = [];
$errors = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $values = ['request_type_id' => (string)($_POST['request_type_id'] ?? ''), 'request_date' => (string)($_POST['request_date'] ?? ''), 'remarks' => (string)($_POST['remarks'] ?? '')];
    $check = request_validate($pdo, $_POST, !$editing, $request['request_type_id'] ?? null);
    $errors = $check['errors'];
    if (!$editing) {
        $found = clients_by_ids($pdo, (array)($_POST['client_id'] ?? []));
        foreach ($check['parties'] as $p) {
            if (isset($found[$p['client_id']])) { $selectedParties[] = $found[$p['client_id']] + ['party_role' => $p['party_role']]; }
        }
    }
    if (!$errors) {
        try {
            if ($editing) {
                request_update_details($pdo, $id, $check['data'], (int)$user['user_id']);
                flash('success', 'Request #' . $id . ' was updated.');
                redirect('requests/view.php?id=' . $id);
            }
            $newId = request_create($pdo, $check['data'], $check['parties'], (int)$user['user_id']);
            flash('success', 'Request #' . $newId . ' was opened.');
            redirect('requests/view.php?id=' . $newId);
        } catch (RuleViolation $ex) {
            $errors['_form'] = $ex->getMessage();
        } catch (PDOException $ex) {
            error_log('Saving request failed: ' . $ex->getMessage());
            $errors['_form'] = 'The request could not be saved. Please try again.';
        }
    }
}

$types = request_types_list($pdo, true);
if ($editing && !in_array((int)$request['request_type_id'], array_map('intval', array_column($types, 'request_type_id')), true)) {
    $types[] = ['request_type_id' => $request['request_type_id'], 'type_name' => $request['type_name'] . ' (no longer offered)', 'is_active' => 0];
}
$pageTitle = $editing ? 'Edit request #' . $id : 'New request';
$activeNav = 'requests';
require __DIR__ . '/../includes/header.php';
$action = url('requests/form.php') . ($editing ? '?id=' . $id : '');
?>
<div class="page-header"><div>
  <h1 class="page-title"><?= $editing ? 'Edit request #' . $id : 'New request' ?></h1>
  <p class="page-subtitle"><?= $editing ? 'Change the type, date or remarks. Clients are managed on the request page.' : 'Walk-in intake. Documents can be added afterwards.' ?></p>
</div></div>

<form method="post" action="<?= e($action) ?>" novalidate>
  <?= csrf_field() ?>
  <div class="panel p-4 mb-3" style="max-width:820px">
    <?php if (isset($errors['_form'])): ?><div class="alert alert--danger"><?= e($errors['_form']) ?></div><?php endif; ?>
    <div class="form-grid">
      <div class="form-grid__7">
        <label class="label" for="request_type_id">Request type <span class="text-danger">*</span></label>
        <select class="select<?= isset($errors['request_type_id']) ? ' is-invalid' : '' ?>" id="request_type_id" name="request_type_id" required>
          <option value="">Choose…</option>
          <?php foreach ($types as $t): ?><option value="<?= (int)$t['request_type_id'] ?>" <?= $values['request_type_id'] === (string)$t['request_type_id'] ? 'selected' : '' ?>><?= e($t['type_name']) ?></option><?php endforeach; ?>
        </select>
        <?= field_error($errors, 'request_type_id') ?>
      </div>
      <div class="form-grid__5">
        <label class="label" for="request_date">Request date <span class="text-danger">*</span></label>
        <input class="input<?= isset($errors['request_date']) ? ' is-invalid' : '' ?>" type="date" id="request_date" name="request_date" value="<?= e($values['request_date']) ?>" max="<?= e(date('Y-m-d')) ?>" required>
        <?= field_error($errors, 'request_date') ?>
      </div>
      <div>
        <label class="label" for="remarks">Remarks</label>
        <textarea class="input<?= isset($errors['remarks']) ? ' is-invalid' : '' ?>" id="remarks" name="remarks" rows="3" maxlength="<?= REMARKS_MAX ?>"><?= e($values['remarks']) ?></textarea>
        <?= field_error($errors, 'remarks') ?>
      </div>
    </div>
  </div>

  <?php if (!$editing): ?>
  <div class="panel p-4 mb-3" style="max-width:820px">
    <h2 class="heading-sm mb-1">Clients <span class="text-danger">*</span></h2>
    <p class="muted small">Choose one or more clients. A role (for example “Seller” or “Affiant”) is optional.</p>
    <?= render_client_picker('multi', $selectedParties, $errors, PARTY_ROLE_MAX) ?>
  </div>
  <?php endif; ?>

  <div class="flex gap-2">
    <button class="btn btn--primary" type="submit"><?= $editing ? 'Save changes' : 'Open request' ?></button>
    <a class="btn btn--secondary" href="<?= e(url($editing ? 'requests/view.php?id=' . $id : 'requests/')) ?>">Cancel</a>
  </div>
</form>
<script src="<?= e(url('assets/js/client-picker.js')) ?>" defer></script>
<?php require __DIR__ . '/../includes/footer.php'; ?>
