<?php
// INTEGRATION TESTS for the Clients module against the real database.
// Anything they create is rolled back, so your data is left untouched.
// They assume the 5 sample clients have not been renamed (add your own test clients instead of editing those).
const CI = 'Integration (clients)';

function names(array $result): array { return array_column($result['rows'], 'full_name'); }

test(CI, 'search by name finds the client', function () {
    expect_true(in_array('Ana Reyes (sample)', names(clients_search(db(), 'reyes', 'all', 'name', 1)), true));
});
test(CI, 'search with several words needs all of them', function () {
    $n = names(clients_search(db(), 'juan cruz', 'all', 'name', 1));
    expect_true(in_array('Juan Dela Cruz (sample)', $n, true));
    expect_same([], names(clients_search(db(), 'juan zzzzqq', 'all', 'name', 1)));
});
test(CI, 'search by contact number finds the client', function () {
    expect_same(['Rosa Mendoza (sample)'], names(clients_search(db(), '0917-000-0004', 'all', 'name', 1)));
});
test(CI, 'search by address finds both Tagum clients', function () {
    $n = names(clients_search(db(), 'tagum', 'all', 'name', 1));
    expect_true(in_array('Rosa Mendoza (sample)', $n, true) && in_array('Carlo Ramos (sample)', $n, true));
});
test(CI, 'search is not case-sensitive', function () {
    expect_same(names(clients_search(db(), 'REYES', 'all', 'name', 1)), names(clients_search(db(), 'reyes', 'all', 'name', 1)));
});
test(CI, '% and _ are matched literally, not as wildcards', function () {
    $pdo = db();
    // 1) Whatever your data contains, the search must find exactly the clients that contain the typed character.
    foreach (['%', '_'] as $ch) {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM clients WHERE LOCATE(?, full_name) > 0 OR LOCATE(?, IFNULL(contact_number, "")) > 0 OR LOCATE(?, IFNULL(address, "")) > 0');
        $stmt->execute([$ch, $ch, $ch]);
        expect_same((int)$stmt->fetchColumn(), clients_search($pdo, $ch, 'all', 'name', 1)['total'], "search for $ch");
    }
    // 2) Prove it with records that exist only inside this test.
    $pdo->beginTransaction();
    try {
        client_create($pdo, ['full_name' => 'Qzx_a%b literal', 'contact_number' => null, 'address' => null], 2);
        client_create($pdo, ['full_name' => 'Qzxxaxxb decoy', 'contact_number' => null, 'address' => null], 2);
        expect_same(['Qzx_a%b literal'], names(clients_search($pdo, 'qzx_a%b', 'all', 'name', 1)), 'literal match only');
        expect_same(2, clients_search($pdo, 'qzx', 'all', 'name', 1)['total'], 'both found by plain text');
    } finally { $pdo->rollBack(); }
});
test(CI, 'filter "With an open request" returns exactly the clients that have an open request', function () {
    $expected = (int)db()->query("SELECT COUNT(DISTINCT rc.client_id) FROM request_clients rc JOIN requests r ON r.request_id = rc.request_id WHERE r.request_status = 'open'")->fetchColumn();
    $r = clients_search(db(), '', 'open', 'name', 1, 500);
    expect_same($expected, $r['total']);
    foreach ($r['rows'] as $row) { expect_true((int)$row['open_count'] > 0, $row['full_name'] . ' has no open request'); }
});
test(CI, 'filter "No requests yet" only returns clients without requests', function () {
    foreach (clients_search(db(), '', 'none', 'name', 1, 100)['rows'] as $row) { expect_same(0, (int)$row['request_count']); }
});
test(CI, 'sort by name matches the database ORDER BY', function () {
    $expected = db()->query('SELECT full_name FROM clients ORDER BY full_name ASC, client_id ASC LIMIT 100')->fetchAll(PDO::FETCH_COLUMN);
    expect_same($expected, names(clients_search(db(), '', 'all', 'name', 1, 100)));
});
test(CI, 'sort newest first puts the most recent client first', function () {
    $newest = db()->query('SELECT full_name FROM clients ORDER BY created_at DESC, client_id DESC LIMIT 1')->fetchColumn();
    expect_same($newest, clients_search(db(), '', 'all', 'newest', 1)['rows'][0]['full_name']);
});
test(CI, 'pagination: pages, clamping and no overlap between pages', function () {
    $total = (int)db()->query('SELECT COUNT(*) FROM clients')->fetchColumn();
    $p1 = clients_search(db(), '', 'all', 'name', 1, 2);
    expect_same($total, $p1['total']);
    expect_same((int)ceil($total / 2), $p1['pages']);
    expect_same(1, clients_search(db(), '', 'all', 'name', 0, 2)['page'], 'page 0 becomes 1');
    expect_same($p1['pages'], clients_search(db(), '', 'all', 'name', 9999, 2)['page'], 'too large becomes last');
    $p2 = clients_search(db(), '', 'all', 'name', 2, 2);
    expect_same([], array_intersect(array_column($p1['rows'], 'client_id'), array_column($p2['rows'], 'client_id')));
});
test(CI, 'client detail includes who added the client', function () {
    $c = client_find(db(), 1);
    expect_same('Juan Dela Cruz (sample)', $c['full_name']);
    expect_same('Dev Staff One', $c['created_by_name']);
    expect_same(null, client_find(db(), 999999));
});
test(CI, 'client detail lists the requests the client belongs to', function () {
    $ids = array_map('intval', array_column(client_requests(db(), 1), 'request_id'));
    expect_true(in_array(4, $ids, true), 'locked sample request 4 is listed');
});
test(CI, 'duplicate-name check ignores upper/lower case and can exclude the client itself', function () {
    expect_same(1, count(client_name_matches(db(), 'JUAN DELA CRUZ (SAMPLE)')));
    expect_same(0, count(client_name_matches(db(), 'Juan Dela Cruz (sample)', 1)));
});
test(CI, 'create then edit saves to the database (rolled back afterwards)', function () {
    $pdo = db();
    $before = (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn();
    $pdo->beginTransaction();
    try {
        $v = client_validate(['full_name' => '  Test   Person ', 'contact_number' => '', 'address' => "Line 1\nLine 2"]);
        $id = client_create($pdo, $v['data'], 2);
        $row = client_find($pdo, $id);
        expect_same('Test Person', $row['full_name']);
        expect_same(null, $row['contact_number'], 'empty contact stored as NULL');
        expect_same("Line 1\nLine 2", $row['address']);
        expect_same('Dev Staff One', $row['created_by_name']);
        client_update($pdo, $id, client_validate(['full_name' => 'Test Person Edited', 'contact_number' => '0999'])['data'], 2);
        $row = client_find($pdo, $id);
        expect_same('Test Person Edited', $row['full_name']);
        expect_same('0999', $row['contact_number']);
        expect_same(null, $row['address']);
        expect_same($before + 1, (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn());
    } finally {
        $pdo->rollBack();
    }
    expect_same($before, (int)$pdo->query('SELECT COUNT(*) FROM clients')->fetchColumn(), 'rolled back');
});
test(CI, 'the database refuses a client created by a user that does not exist, and the program refuses unknown users too', function () {
    sandboxed(function (PDO $pdo) {
        $failed = false;
        try { $pdo->exec("INSERT INTO clients (full_name, created_by) VALUES ('X', 999999)"); } catch (PDOException $e) { $failed = true; }
        expect_true($failed, 'foreign key should reject it');
        expect_true(str_contains(violation(fn() => client_create($pdo, ['full_name' => 'X', 'contact_number' => null, 'address' => null], 999999)), 'Only Office Staff'), 'an unknown user has no permission');
    });
});
