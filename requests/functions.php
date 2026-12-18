<?php
/**
 * Everything the Requests module needs from the database.
 * Functions that change data throw RuleViolation (a message safe to show) when a rule is broken.
 * They never start their own commit when already inside a transaction, so tests can roll everything back.
 */
require_once __DIR__ . '/../clients/functions.php';

const REQUESTS_PER_PAGE = 10;
const REMARKS_MAX = 2000;
const PARTY_ROLE_MAX = 50;
const REASON_MAX = 1000;

function request_types_list(PDO $pdo, bool $activeOnly = false): array
{
    $sql = 'SELECT request_type_id, type_name, is_active FROM request_types' . ($activeOnly ? ' WHERE is_active = 1' : '') . ' ORDER BY type_name';
    return $pdo->query($sql)->fetchAll();
}

/**
 * Search requests.
 * $f keys: q (text), status ('open' = active queue, 'completed', 'cancelled', 'all'), type (id or 0),
 *          from / to (Y-m-d or ''), sort ('newest' | 'oldest').
 */
function requests_search(PDO $pdo, array $f, int $page, int $perPage = REQUESTS_PER_PAGE): array
{
    $where = [];
    $params = [];
    foreach (search_words((string)($f['q'] ?? '')) as $word) {
        $like = '%' . like_escape($word) . '%';
        $where[] = '(r.request_id = ? OR r.remarks LIKE ? OR rt.type_name LIKE ? OR EXISTS (
                        SELECT 1 FROM request_clients rc JOIN clients c ON c.client_id = rc.client_id
                         WHERE rc.request_id = r.request_id AND (c.full_name LIKE ? OR c.contact_number LIKE ?)))';
        array_push($params, ctype_digit($word) ? (int)$word : 0, $like, $like, $like, $like);
    }
    $status = $f['status'] ?? 'open';
    if (in_array($status, ['open', 'completed', 'cancelled'], true)) {
        $where[] = 'r.request_status = ?';
        $params[] = $status;
    }
    if (!empty($f['type'])) {
        $where[] = 'r.request_type_id = ?';
        $params[] = (int)$f['type'];
    }
    if (!empty($f['from'])) { $where[] = 'r.request_date >= ?'; $params[] = $f['from']; }
    if (!empty($f['to']))   { $where[] = 'r.request_date <= ?'; $params[] = $f['to']; }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $orderSql = ($f['sort'] ?? 'newest') === 'oldest' ? 'r.request_date ASC, r.request_id ASC' : 'r.request_date DESC, r.request_id DESC';

    $count = $pdo->prepare("SELECT COUNT(*) FROM requests r JOIN request_types rt ON rt.request_type_id = r.request_type_id $whereSql");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, $page), $pages);

    $sql = "SELECT r.request_id, r.request_date, r.request_status, r.remarks, rt.type_name,
                   (SELECT GROUP_CONCAT(c.full_name ORDER BY c.full_name SEPARATOR ', ')
                      FROM request_clients rc JOIN clients c ON c.client_id = rc.client_id WHERE rc.request_id = r.request_id) AS client_names,
                   (SELECT COUNT(*) FROM request_documents d WHERE d.request_id = r.request_id) AS document_count
              FROM requests r JOIN request_types rt ON rt.request_type_id = r.request_type_id
              $whereSql ORDER BY $orderSql LIMIT " . (int)$perPage . ' OFFSET ' . (int)(($page - 1) * $perPage);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function request_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT r.*, rt.type_name, u.full_name AS created_by_name
                             FROM requests r JOIN request_types rt ON rt.request_type_id = r.request_type_id
                             JOIN users u ON u.user_id = r.created_by WHERE r.request_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function request_parties(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare('SELECT rc.request_client_id, rc.client_id, rc.party_role, c.full_name, c.contact_number,
                                  (SELECT COUNT(*) FROM document_signatories s WHERE s.request_client_id = rc.request_client_id) AS signatory_count
                             FROM request_clients rc JOIN clients c ON c.client_id = rc.client_id
                            WHERE rc.request_id = ? ORDER BY rc.request_client_id');
    $stmt->execute([$requestId]);
    return $stmt->fetchAll();
}

function request_documents_list(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare('SELECT d.request_document_id, d.document_title, d.document_status, d.completion_required, dt.type_name,
                                  (SELECT COUNT(*) FROM document_registrations g WHERE g.request_document_id = d.request_document_id) AS has_registration
                             FROM request_documents d JOIN document_types dt ON dt.document_type_id = d.document_type_id
                            WHERE d.request_id = ? ORDER BY d.request_document_id');
    $stmt->execute([$requestId]);
    return $stmt->fetchAll();
}

function request_history(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare('SELECT h.from_status, h.to_status, h.reason, h.changed_at, u.full_name
                             FROM request_status_history h JOIN users u ON u.user_id = h.changed_by
                            WHERE h.request_id = ? ORDER BY h.changed_at, h.request_status_history_id');
    $stmt->execute([$requestId]);
    return $stmt->fetchAll();
}

/** Picks clients by id and keeps the order given. Used to redraw the intake form after an error. */
function clients_by_ids(PDO $pdo, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
    if (!$ids) { return []; }
    $stmt = $pdo->prepare('SELECT client_id, full_name, contact_number FROM clients WHERE client_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')');
    $stmt->execute($ids);
    return array_column($stmt->fetchAll(), null, 'client_id');
}

function clean_party_role(?string $role): ?string
{
    $role = preg_replace('/\s+/u', ' ', trim((string)$role));
    return $role === '' ? null : $role;
}

/**
 * Check the intake / edit form.
 * $input: request_type_id, request_date, remarks, client_id[] and party_role[] (parallel lists; parties only when $needParties).
 * $currentTypeId lets an edit keep a request type that has since been switched off.
 */
function request_validate(PDO $pdo, array $input, bool $needParties, ?int $currentTypeId = null): array
{
    $errors = [];
    $typeId = ctype_digit((string)($input['request_type_id'] ?? '')) ? (int)$input['request_type_id'] : 0;
    $stmt = $pdo->prepare('SELECT is_active FROM request_types WHERE request_type_id = ?');
    $stmt->execute([$typeId]);
    $active = $stmt->fetchColumn();
    if ($typeId === 0) {
        $errors['request_type_id'] = 'Choose the type of request.';
    } elseif ($active === false || ((int)$active !== 1 && $typeId !== $currentTypeId)) {
        $errors['request_type_id'] = 'That request type is not available.';
    }

    $date = trim((string)($input['request_date'] ?? ''));
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if ($date === '') {
        $errors['request_date'] = 'Enter the request date.';
    } elseif (!$d || $d->format('Y-m-d') !== $date || $d < new DateTimeImmutable('2000-01-01')) {
        $errors['request_date'] = 'Enter a valid date.';
    } elseif ($date > date('Y-m-d')) {
        $errors['request_date'] = 'The request date cannot be in the future.';
    }

    $remarks = trim(str_replace("\r\n", "\n", (string)($input['remarks'] ?? '')));
    if (mb_strlen($remarks) > REMARKS_MAX) {
        $errors['remarks'] = 'The remarks are too long (maximum ' . REMARKS_MAX . ' characters).';
    } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $remarks)) {
        $errors['remarks'] = 'The remarks contain characters that are not allowed.';
    }

    $parties = [];
    if ($needParties) {
        $ids = (array)($input['client_id'] ?? []);
        $roles = (array)($input['party_role'] ?? []);
        $seen = [];
        foreach ($ids as $i => $rawId) {
            $cid = ctype_digit((string)$rawId) ? (int)$rawId : 0;
            if ($cid === 0 || isset($seen[$cid])) { continue; }
            $seen[$cid] = true;
            $role = clean_party_role($roles[$i] ?? '');
            if ($role !== null && (mb_strlen($role) > PARTY_ROLE_MAX || preg_match('/[\x00-\x1F\x7F]/', $role))) {
                $errors['parties'] = 'A client role is too long (maximum ' . PARTY_ROLE_MAX . ' characters) or has invalid characters.';
            }
            $parties[] = ['client_id' => $cid, 'party_role' => $role];
        }
        if (!$parties) {
            $errors['parties'] = 'Add at least one client to the request.';
        } elseif (!isset($errors['parties'])) {
            $found = clients_by_ids($pdo, array_column($parties, 'client_id'));
            if (count($found) !== count($parties)) { $errors['parties'] = 'One of the selected clients no longer exists.'; }
        }
    }
    return ['errors' => $errors, 'data' => ['request_type_id' => $typeId, 'request_date' => $date, 'remarks' => $remarks !== '' ? $remarks : null], 'parties' => $parties];
}

/** Lock the request row and make sure it is still open. Returns the row. */
function request_lock_open(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare('SELECT request_id, request_status FROM requests WHERE request_id = ? FOR UPDATE');
    $stmt->execute([$requestId]);
    $row = $stmt->fetch();
    if (!$row) { throw new RuleViolation('The request does not exist.'); }
    if ($row['request_status'] !== 'open') {
        throw new RuleViolation($row['request_status'] === 'completed'
            ? 'This request is completed and locked. It can no longer be changed.'
            : 'This request is cancelled. It can no longer be changed.');
    }
    return $row;
}

function request_create(PDO $pdo, array $data, array $parties, int $userId): int
{
    assert_can($pdo, $userId, 'request.manage');
    return in_transaction($pdo, function () use ($pdo, $data, $parties, $userId) {
        $pdo->prepare('INSERT INTO requests (request_type_id, request_date, remarks, request_status, created_by) VALUES (?, ?, ?, ?, ?)')
            ->execute([$data['request_type_id'], $data['request_date'], $data['remarks'], 'open', $userId]);
        $id = (int)$pdo->lastInsertId();
        $ins = $pdo->prepare('INSERT INTO request_clients (request_id, client_id, party_role, created_by) VALUES (?, ?, ?, ?)');
        foreach ($parties as $p) { $ins->execute([$id, $p['client_id'], $p['party_role'], $userId]); }
        $pdo->prepare('INSERT INTO request_status_history (request_id, from_status, to_status, changed_by) VALUES (?, NULL, ?, ?)')->execute([$id, 'open', $userId]);
        log_activity($pdo, $userId, 'request.created', "Request #$id opened with " . count($parties) . ' client(s)', 'requests', $id);
        return $id;
    });
}

function request_update_details(PDO $pdo, int $requestId, array $data, int $userId): void
{
    assert_can($pdo, $userId, 'request.manage');
    in_transaction($pdo, function () use ($pdo, $requestId, $data, $userId) {
        request_lock_open($pdo, $requestId);
        $pdo->prepare('UPDATE requests SET request_type_id = ?, request_date = ?, remarks = ? WHERE request_id = ?')
            ->execute([$data['request_type_id'], $data['request_date'], $data['remarks'], $requestId]);
        log_activity($pdo, $userId, 'request.updated', "Request #$requestId details changed", 'requests', $requestId);
    });
}

function request_add_party(PDO $pdo, int $requestId, int $clientId, ?string $role, int $userId): void
{
    assert_can($pdo, $userId, 'request.manage');
    in_transaction($pdo, function () use ($pdo, $requestId, $clientId, $role, $userId) {
        request_lock_open($pdo, $requestId);
        $role = clean_party_role($role);
        if ($role !== null && (mb_strlen($role) > PARTY_ROLE_MAX || preg_match('/[\x00-\x1F\x7F]/', $role))) {
            throw new RuleViolation('The role is too long (maximum ' . PARTY_ROLE_MAX . ' characters) or has invalid characters.');
        }
        if (!client_find($pdo, $clientId)) { throw new RuleViolation('That client does not exist.'); }
        $dup = $pdo->prepare('SELECT COUNT(*) FROM request_clients WHERE request_id = ? AND client_id = ?');
        $dup->execute([$requestId, $clientId]);
        if ((int)$dup->fetchColumn() > 0) { throw new RuleViolation('That client is already part of this request.'); }
        $pdo->prepare('INSERT INTO request_clients (request_id, client_id, party_role, created_by) VALUES (?, ?, ?, ?)')->execute([$requestId, $clientId, $role, $userId]);
        log_activity($pdo, $userId, 'request.client_added', "Client #$clientId added to request #$requestId", 'requests', $requestId);
    });
}

function request_update_party_role(PDO $pdo, int $requestId, int $requestClientId, ?string $role, int $userId): void
{
    assert_can($pdo, $userId, 'request.manage');
    in_transaction($pdo, function () use ($pdo, $requestId, $requestClientId, $role, $userId) {
        request_lock_open($pdo, $requestId);
        $role = clean_party_role($role);
        if ($role !== null && (mb_strlen($role) > PARTY_ROLE_MAX || preg_match('/[\x00-\x1F\x7F]/', $role))) {
            throw new RuleViolation('The role is too long (maximum ' . PARTY_ROLE_MAX . ' characters) or has invalid characters.');
        }
        $upd = $pdo->prepare('UPDATE request_clients SET party_role = ? WHERE request_client_id = ? AND request_id = ?');
        $upd->execute([$role, $requestClientId, $requestId]);
        $chk = $pdo->prepare('SELECT COUNT(*) FROM request_clients WHERE request_client_id = ? AND request_id = ?');
        $chk->execute([$requestClientId, $requestId]);
        if ((int)$chk->fetchColumn() === 0) { throw new RuleViolation('That client is not part of this request.'); }
        log_activity($pdo, $userId, 'request.client_role_changed', "Role changed for a client of request #$requestId", 'requests', $requestId);
    });
}

/** Take a client off an open request. Not allowed if the client is the only one, or is already a document signatory. */
function request_remove_party(PDO $pdo, int $requestId, int $requestClientId, int $userId): void
{
    assert_can($pdo, $userId, 'request.manage');
    in_transaction($pdo, function () use ($pdo, $requestId, $requestClientId, $userId) {
        request_lock_open($pdo, $requestId);
        $stmt = $pdo->prepare('SELECT client_id FROM request_clients WHERE request_client_id = ? AND request_id = ?');
        $stmt->execute([$requestClientId, $requestId]);
        $clientId = $stmt->fetchColumn();
        if ($clientId === false) { throw new RuleViolation('That client is not part of this request.'); }
        $n = $pdo->prepare('SELECT COUNT(*) FROM request_clients WHERE request_id = ?');
        $n->execute([$requestId]);
        if ((int)$n->fetchColumn() <= 1) { throw new RuleViolation('A request needs at least one client. Add another client first.'); }
        $sig = $pdo->prepare('SELECT COUNT(*) FROM document_signatories WHERE request_client_id = ?');
        $sig->execute([$requestClientId]);
        if ((int)$sig->fetchColumn() > 0) { throw new RuleViolation('This client is a signatory on a document, so the client cannot be removed from the request.'); }
        $pdo->prepare('DELETE FROM request_clients WHERE request_client_id = ?')->execute([$requestClientId]);
        log_activity($pdo, $userId, 'request.client_removed', "Client #$clientId removed from request #$requestId", 'requests', $requestId);
    });
}

/**
 * Why this request cannot be completed yet (empty list = it can).
 * PROVISIONAL rule (owner details still open, BR-REQ-08 / A16): every document that is marked "required"
 * and not cancelled must be signed (executed), and if its document type requires registration, a registration record must exist.
 */
function request_completion_blockers(PDO $pdo, int $requestId): array
{
    $stmt = $pdo->prepare('SELECT d.document_title, d.document_status, dt.requires_registration,
                                  (SELECT COUNT(*) FROM document_registrations g WHERE g.request_document_id = d.request_document_id) AS has_registration
                             FROM request_documents d JOIN document_types dt ON dt.document_type_id = d.document_type_id
                            WHERE d.request_id = ? AND d.completion_required = 1 AND d.document_status <> ? ORDER BY d.request_document_id');
    $stmt->execute([$requestId, 'cancelled']);
    $blockers = [];
    foreach ($stmt->fetchAll() as $d) {
        if ($d['document_status'] !== 'signed_executed') {
            $blockers[] = '“' . $d['document_title'] . '” is not signed yet (' . (DOCUMENT_STATUS_LABELS[$d['document_status']][0] ?? $d['document_status']) . ').';
        } elseif ((int)$d['requires_registration'] === 1 && (int)$d['has_registration'] === 0) {
            $blockers[] = '“' . $d['document_title'] . '” needs its notarial registration recorded.';
        }
    }
    return $blockers;
}

function request_complete(PDO $pdo, int $requestId, int $userId): void
{
    assert_can($pdo, $userId, 'request.manage');
    in_transaction($pdo, function () use ($pdo, $requestId, $userId) {
        request_lock_open($pdo, $requestId);
        $blockers = request_completion_blockers($pdo, $requestId);
        if ($blockers) { throw new RuleViolation('The request cannot be completed yet: ' . implode(' ', $blockers)); }
        $pdo->prepare("UPDATE requests SET request_status = 'completed' WHERE request_id = ?")->execute([$requestId]);
        $pdo->prepare('INSERT INTO request_status_history (request_id, from_status, to_status, changed_by) VALUES (?, ?, ?, ?)')->execute([$requestId, 'open', 'completed', $userId]);
        log_activity($pdo, $userId, 'request.completed', "Request #$requestId completed", 'requests', $requestId);
    });
}

/**
 * Cancel a whole request. PROVISIONAL (A17): documents that are not signed yet are cancelled with it;
 * signed documents and their history are left untouched. The reason is optional.
 */
function request_cancel(PDO $pdo, int $requestId, ?string $reason, int $userId): int
{
    assert_can($pdo, $userId, 'request.manage');
    return in_transaction($pdo, function () use ($pdo, $requestId, $reason, $userId) {
        request_lock_open($pdo, $requestId);
        $reason = trim((string)$reason);
        if (mb_strlen($reason) > REASON_MAX) { throw new RuleViolation('The reason is too long (maximum ' . REASON_MAX . ' characters).'); }
        $reason = $reason !== '' ? $reason : null;
        $docs = $pdo->prepare("SELECT request_document_id, document_status FROM request_documents
                                WHERE request_id = ? AND document_status NOT IN ('signed_executed','cancelled') FOR UPDATE");
        $docs->execute([$requestId]);
        $cancelled = 0;
        foreach ($docs->fetchAll() as $d) {
            $pdo->prepare("UPDATE request_documents SET document_status = 'cancelled' WHERE request_document_id = ?")->execute([$d['request_document_id']]);
            $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
                ->execute([$d['request_document_id'], $d['document_status'], 'cancelled', $userId, 'Request #' . $requestId . ' was cancelled']);
            $cancelled++;
        }
        $pdo->prepare("UPDATE requests SET request_status = 'cancelled' WHERE request_id = ?")->execute([$requestId]);
        $pdo->prepare('INSERT INTO request_status_history (request_id, from_status, to_status, changed_by, reason) VALUES (?, ?, ?, ?, ?)')->execute([$requestId, 'open', 'cancelled', $userId, $reason]);
        log_activity($pdo, $userId, 'request.cancelled', "Request #$requestId cancelled ($cancelled document(s) cancelled with it)", 'requests', $requestId);
        return $cancelled;
    });
}
