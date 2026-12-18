<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();
require_permission($user, 'client.manage');
$pdo = db();

// No ?id  = adding a new client.   ?id=5 = editing client 5.
$editing = isset($_GET['id']);
$id = $editing && ctype_digit((string)$_GET['id']) ? (int)$_GET['id'] : 0;
$client = null;
if ($editing) {
    $client = $id > 0 ? client_find($pdo, $id) : null;
    if (!$client) { render_not_found('Client', 'clients/', 'Back to clients', 'clients'); }
}

$values = ['full_name' => $client['full_name'] ?? '', 'contact_number' => $client['contact_number'] ?? '', 'address' => $client['address'] ?? ''];
$errors = [];
$duplicates = [];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $values = [
        'full_name'      => (string)($_POST['full_name'] ?? ''),
        'contact_number' => (string)($_POST['contact_number'] ?? ''),
        'address'        => (string)($_POST['address'] ?? ''),
    ];
    $check = client_validate($values);
    $errors = $check['errors'];
    if (!$errors) {
        $duplicates = client_name_matches($pdo, $check['data']['full_name'], $editing ? $id : null);
        if ($duplicates && empty($_POST['confirm_duplicate'])) {
            // Show the warning and ask the person to confirm. Nothing has been saved yet.
        } else {
            try {
                if ($editing) {
                    client_update($pdo, $id, $check['data'], (int)$user['user_id']);
                    $savedId = $id;
                    flash('success', 'Client “' . $check['data']['full_name'] . '” was updated.');
                } else {
                    $savedId = client_create($pdo, $check['data'], (int)$user['user_id']);
                    flash('success', 'Client “' . $check['data']['full_name'] . '” was added.');
                }
                redirect('clients/view.php?id=' . $savedId);
            } catch (PDOException $ex) {
                error_log('Saving client failed: ' . $ex->getMessage());
                $errors['_form'] = 'The client could not be saved. Please try again.';
            }
        }
    }
}

$pageTitle = $editing ? 'Edit client' : 'Add client';
$activeNav = 'clients';
require __DIR__ . '/../includes/header.php';
$action = url('clients/form.php') . ($editing ? '?id=' . $id : '');
?>
<div class="page-header">
  <div>
    <h1 class="page-title"><?= $editing ? 'Edit client' : 'Add client' ?></h1>
    <p class="page-subtitle"><?= $editing ? 'Changes replace the saved details. Earlier values are not kept yet.' : 'Only the name is required.' ?></p>
  </div>
</div>

<div class="panel p-4" style="max-width:640px">
  <?php if (isset($errors['_form'])): ?><div class="alert alert--danger"><?= e($errors['_form']) ?></div><?php endif; ?>
  <?php if ($duplicates): ?>
    <div class="alert alert--warning">
      <strong>A client with this name already exists:</strong>
      <ul class="mb-2">
        <?php foreach ($duplicates as $d): ?>
          <li><a href="<?= e(url('clients/view.php?id=' . (int)$d['client_id'])) ?>" target="_blank"><?= e($d['full_name']) ?></a> (client #<?= (int)$d['client_id'] ?><?= $d['contact_number'] ? ', ' . e($d['contact_number']) : '' ?>)</li>
        <?php endforeach; ?>
      </ul>
      <div class="choice">
        <input class="choice__input" type="checkbox" name="confirm_duplicate" value="1" id="confirm_duplicate" form="client-form">
        <label class="choice__label" for="confirm_duplicate">This is a different person. Save anyway.</label>
      </div>
    </div>
  <?php endif; ?>
  <form id="client-form" method="post" action="<?= e($action) ?>" novalidate>
    <?= csrf_field() ?>
    <div class="mb-3">
      <label class="label" for="full_name">Full name <span class="text-danger">*</span></label>
      <input class="input<?= isset($errors['full_name']) ? ' is-invalid' : '' ?>" id="full_name" name="full_name" value="<?= e($values['full_name']) ?>" maxlength="<?= CLIENT_NAME_MAX ?>" required autofocus>
      <?= field_error($errors, 'full_name') ?>
    </div>
    <div class="mb-3">
      <label class="label" for="contact_number">Contact number</label>
      <input class="input<?= isset($errors['contact_number']) ? ' is-invalid' : '' ?>" id="contact_number" name="contact_number" value="<?= e($values['contact_number']) ?>" maxlength="<?= CLIENT_CONTACT_MAX ?>" inputmode="tel" placeholder="e.g. 0917 123 4567">
      <div class="field__help">Optional. Numbers only; spaces, dashes, + and ( ) are allowed. <?= CLIENT_CONTACT_MIN ?>–<?= CLIENT_CONTACT_MAX ?> characters.</div>
      <?= field_error($errors, 'contact_number') ?>
    </div>
    <div class="mb-4">
      <label class="label" for="address">Address</label>
      <textarea class="input<?= isset($errors['address']) ? ' is-invalid' : '' ?>" id="address" name="address" rows="3" maxlength="<?= CLIENT_ADDRESS_MAX ?>"><?= e($values['address']) ?></textarea>
      <?= field_error($errors, 'address') ?>
    </div>
    <div class="flex gap-2">
      <button class="btn btn--primary" type="submit"><?= $editing ? 'Save changes' : 'Add client' ?></button>
      <a class="btn btn--secondary" href="<?= e(url($editing ? 'clients/view.php?id=' . $id : 'clients/')) ?>">Cancel</a>
    </div>
  </form>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
