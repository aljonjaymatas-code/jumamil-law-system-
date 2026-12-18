<?php
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/../includes/components.php';
start_session();
$user = require_login();

$q      = trim((string)($_GET['q'] ?? ''));
$filter = in_array($_GET['filter'] ?? '', ['open', 'none'], true) ? $_GET['filter'] : 'all';
$sort   = in_array($_GET['sort'] ?? '', ['newest', 'oldest'], true) ? $_GET['sort'] : 'name';
$page   = ctype_digit((string)($_GET['page'] ?? '1')) ? (int)($_GET['page'] ?? 1) : 1;

$result = clients_search(db(), $q, $filter, $sort, $page);
$params = array_filter(['q' => $q, 'filter' => $filter !== 'all' ? $filter : '', 'sort' => $sort !== 'name' ? $sort : ''], fn($v) => $v !== '');
$searching = $q !== '' || $filter !== 'all';

$pageTitle = 'Clients';
$activeNav = 'clients';
require __DIR__ . '/../includes/header.php';
$from = $result['total'] ? ($result['page'] - 1) * $result['per_page'] + 1 : 0;
$to   = min($result['total'], $result['page'] * $result['per_page']);
?>
<div class="page-header">
  <div>
    <h1 class="page-title">Clients</h1>
    <p class="page-subtitle"><?= (int)$result['total'] ?> <?= $searching ? 'matching' : 'on file' ?>. Clients do not have accounts; these are office records.</p>
  </div>
  <?php if (can($user, 'client.manage')): ?><a class="btn btn--primary" href="<?= e(url('clients/form.php')) ?>"><?= icon('plus') ?> Add client</a><?php endif; ?>
</div>

<form class="panel p-3 mb-3" method="get" action="<?= e(url('clients/')) ?>">
  <div class="filters">
    <div class="filters__wide">
      <label class="label label--small" for="q">Search</label>
      <input class="input" id="q" name="q" value="<?= e($q) ?>" placeholder="Name, contact number or address" maxlength="200">
    </div>
    <div>
      <label class="label label--small" for="filter">Show</label>
      <select class="select" id="filter" name="filter">
        <option value="all"  <?= $filter === 'all'  ? 'selected' : '' ?>>All clients</option>
        <option value="open" <?= $filter === 'open' ? 'selected' : '' ?>>With an open request</option>
        <option value="none" <?= $filter === 'none' ? 'selected' : '' ?>>No requests yet</option>
      </select>
    </div>
    <div>
      <label class="label label--small" for="sort">Sort by</label>
      <select class="select" id="sort" name="sort">
        <option value="name"   <?= $sort === 'name'   ? 'selected' : '' ?>>Name A–Z</option>
        <option value="newest" <?= $sort === 'newest' ? 'selected' : '' ?>>Newest first</option>
        <option value="oldest" <?= $sort === 'oldest' ? 'selected' : '' ?>>Oldest first</option>
      </select>
    </div>
    <div class="filters__actions">
      <button class="btn btn--primary grow" type="submit"><?= icon('search') ?> Search</button>
      <?php if ($searching || $sort !== 'name'): ?><a class="btn btn--secondary" href="<?= e(url('clients/')) ?>" title="Clear search">Reset</a><?php endif; ?>
    </div>
  </div>
</form>

<div class="panel">
  <?php if (!$result['rows']): ?>
    <div class="panel__empty">
      <?php if ($searching): ?>No clients match your search. <a href="<?= e(url('clients/')) ?>">Clear the search</a>.
      <?php else: ?>There are no clients yet.<?= can($user, 'client.manage') ? ' <a href="' . e(url('clients/form.php')) . '">Add the first client</a>.' : '' ?><?php endif; ?>
    </div>
  <?php else: ?>
  <div class="table-wrap">
    <table class="table table--hover">
      <thead><tr><th>Name</th><th>Contact</th><th>Address</th><th class="text-center">Requests</th><th>Added</th><th class="text-right">Actions</th></tr></thead>
      <tbody>
      <?php foreach ($result['rows'] as $c): ?>
        <tr>
          <td><a class="semibold" href="<?= e(url('clients/view.php?id=' . (int)$c['client_id'])) ?>"><?= e($c['full_name']) ?></a></td>
          <td><?= e($c['contact_number'] ?? '—') ?></td>
          <td class="muted"><?= e($c['address'] !== null ? mb_strimwidth($c['address'], 0, 48, '…') : '—') ?></td>
          <td class="text-center"><?= (int)$c['request_count'] ?><?php if ((int)$c['open_count'] > 0): ?> <span class="badge badge--primary"><?= (int)$c['open_count'] ?> open</span><?php endif; ?></td>
          <td class="nowrap"><?= e(fmt_date(substr($c['created_at'], 0, 10))) ?></td>
          <td class="text-right nowrap">
            <a class="btn btn--sm btn--secondary" href="<?= e(url('clients/view.php?id=' . (int)$c['client_id'])) ?>">View</a>
            <?php if (can($user, 'client.manage')): ?><a class="btn btn--sm btn--secondary" href="<?= e(url('clients/form.php?id=' . (int)$c['client_id'])) ?>">Edit</a><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <div class="flex justify-between items-center panel__foot">
    <small class="muted">Showing <?= $from ?>–<?= $to ?> of <?= (int)$result['total'] ?></small>
    <?= render_pagination($result['page'], $result['pages'], 'clients/', $params) ?>
  </div>
  <?php endif; ?>
</div>
<?php require __DIR__ . '/../includes/footer.php'; ?>
