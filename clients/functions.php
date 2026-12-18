<?php
/** Everything the Clients module needs from the database (functions only; pages are index.php, form.php, view.php, api.php). */
require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/permissions.php';

const CLIENTS_PER_PAGE = 10;
const CLIENT_NAME_MAX = 200;
const CLIENT_CONTACT_MIN = 7;
const CLIENT_CONTACT_MAX = 20;
const CLIENT_ADDRESS_MAX = 1000;     // screen limit; the database column itself is TEXT

/**
 * Search clients. $filter: 'all' | 'open' (has an open request) | 'none' (no requests yet).
 * $sort: 'name' | 'newest' | 'oldest'. Returns rows plus paging numbers.
 */
function clients_search(PDO $pdo, string $query, string $filter, string $sort, int $page, int $perPage = CLIENTS_PER_PAGE): array
{
    $where = [];
    $params = [];
    foreach (search_words($query) as $word) {
        $like = '%' . like_escape($word) . '%';
        $where[] = '(c.full_name LIKE ? OR c.contact_number LIKE ? OR c.address LIKE ?)';
        array_push($params, $like, $like, $like);
    }
    if ($filter === 'open') {
        $where[] = "EXISTS (SELECT 1 FROM request_clients rc JOIN requests r ON r.request_id = rc.request_id
                             WHERE rc.client_id = c.client_id AND r.request_status = 'open')";
    } elseif ($filter === 'none') {
        $where[] = 'NOT EXISTS (SELECT 1 FROM request_clients rc WHERE rc.client_id = c.client_id)';
    }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $orderSql = match ($sort) {
        'newest' => 'c.created_at DESC, c.client_id DESC',
        'oldest' => 'c.created_at ASC, c.client_id ASC',
        default  => 'c.full_name ASC, c.client_id ASC',
    };

    $count = $pdo->prepare("SELECT COUNT(*) FROM clients c $whereSql");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    $offset = ($page - 1) * $perPage;

    $sql = "SELECT c.client_id, c.full_name, c.contact_number, c.address, c.created_at,
                   (SELECT COUNT(*) FROM request_clients rc WHERE rc.client_id = c.client_id) AS request_count,
                   (SELECT COUNT(*) FROM request_clients rc JOIN requests r ON r.request_id = rc.request_id
                     WHERE rc.client_id = c.client_id AND r.request_status = 'open') AS open_count
              FROM clients c $whereSql ORDER BY $orderSql LIMIT " . (int)$perPage . ' OFFSET ' . (int)$offset;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function client_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT c.*, u.full_name AS created_by_name
                             FROM clients c JOIN users u ON u.user_id = c.created_by WHERE c.client_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** Requests this client is part of, newest first. */
function client_requests(PDO $pdo, int $clientId): array
{
    $stmt = $pdo->prepare(
        'SELECT r.request_id, r.request_date, r.request_status, rt.type_name, rc.party_role,
                (SELECT COUNT(*) FROM request_documents d WHERE d.request_id = r.request_id) AS document_count
           FROM request_clients rc
           JOIN requests r ON r.request_id = rc.request_id
           JOIN request_types rt ON rt.request_type_id = r.request_type_id
          WHERE rc.client_id = ?
          ORDER BY r.request_date DESC, r.request_id DESC'
    );
    $stmt->execute([$clientId]);
    return $stmt->fetchAll();
}

/** Other clients with the same name (ignoring upper/lower case). Used for a gentle warning, not a block. */
function client_name_matches(PDO $pdo, string $name, ?int $excludeId = null): array
{
    $stmt = $pdo->prepare('SELECT client_id, full_name, contact_number FROM clients
                            WHERE full_name = ? AND client_id <> ? ORDER BY client_id LIMIT 5');
    $stmt->execute([$name, $excludeId ?? 0]);
    return $stmt->fetchAll();
}

/**
 * Check what was typed in the form.
 * Returns ['errors' => [field => message], 'data' => cleaned values (empty optional fields become null)].
 */
function client_validate(array $input): array
{
    $errors = [];
    $name = preg_replace('/\s+/u', ' ', trim((string)($input['full_name'] ?? '')));
    $contact = trim((string)($input['contact_number'] ?? ''));
    $address = trim(str_replace("\r\n", "\n", (string)($input['address'] ?? '')));

    if ($name === '') {
        $errors['full_name'] = 'Enter the client’s name.';
    } elseif (mb_strlen($name) > CLIENT_NAME_MAX) {
        $errors['full_name'] = 'The name is too long (maximum ' . CLIENT_NAME_MAX . ' characters).';
    } elseif (preg_match('/[\x00-\x1F\x7F]/', $name)) {
        $errors['full_name'] = 'The name contains characters that are not allowed.';
    }
    if ($contact !== '') {
        // Allowed: digits, spaces, dashes, "+", parentheses. Letters are not allowed. Needs at least 7 digits.
        if (!preg_match('/^[0-9 +\-()]+$/', $contact)) {
            $errors['contact_number'] = 'Use numbers only (spaces, dashes, + and parentheses are allowed).';
        } elseif (mb_strlen($contact) < CLIENT_CONTACT_MIN || mb_strlen($contact) > CLIENT_CONTACT_MAX) {
            $errors['contact_number'] = 'The contact number must be ' . CLIENT_CONTACT_MIN . ' to ' . CLIENT_CONTACT_MAX . ' characters.';
        } elseif (preg_match_all('/[0-9]/', $contact) < CLIENT_CONTACT_MIN) {
            $errors['contact_number'] = 'The contact number needs at least ' . CLIENT_CONTACT_MIN . ' digits.';
        }
    }
    if (mb_strlen($address) > CLIENT_ADDRESS_MAX) {
        $errors['address'] = 'The address is too long (maximum ' . CLIENT_ADDRESS_MAX . ' characters).';
    } elseif (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $address)) {
        $errors['address'] = 'The address contains characters that are not allowed.';
    }
    return [
        'errors' => $errors,
        'data' => ['full_name' => $name, 'contact_number' => $contact !== '' ? $contact : null, 'address' => $address !== '' ? $address : null],
    ];
}

function client_create(PDO $pdo, array $data, int $userId): int
{
    assert_can($pdo, $userId, 'client.manage');
    $stmt = $pdo->prepare('INSERT INTO clients (full_name, contact_number, address, created_by) VALUES (?, ?, ?, ?)');
    $stmt->execute([$data['full_name'], $data['contact_number'], $data['address'], $userId]);
    return (int)$pdo->lastInsertId();
}

function client_update(PDO $pdo, int $id, array $data, int $userId): void
{
    assert_can($pdo, $userId, 'client.manage');
    $stmt = $pdo->prepare('UPDATE clients SET full_name = ?, contact_number = ?, address = ? WHERE client_id = ?');
    $stmt->execute([$data['full_name'], $data['contact_number'], $data['address'], $id]);
}
