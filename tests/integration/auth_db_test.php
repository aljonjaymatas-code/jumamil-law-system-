<?php
// INTEGRATION TESTS: our PHP code talking to the real MySQL database.
// They only READ data. They expect the sample development data (03_sample_dev_data.sql).
const INTEG = 'Integration';
const DEV_PASSWORD = 'DevPass#2026';   // sample accounts only

test(INTEG, 'database connects, uses UTF-8 and UTC', function () {
    $pdo = db();
    expect_same('+00:00', (string)$pdo->query('SELECT @@session.time_zone')->fetchColumn());
    expect_same(29, (int)$pdo->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()")->fetchColumn(), 'table count');
});
test(INTEG, 'roles exist: Office Staff and Managing Attorney', function () {
    $names = db()->query('SELECT role_name FROM roles ORDER BY role_id')->fetchAll(PDO::FETCH_COLUMN);
    expect_same([ROLE_STAFF, ROLE_ATTORNEY], $names);
});
test(INTEG, 'login works for the Managing Attorney', function () {
    $r = authenticate(db(), 'attorney.dev', DEV_PASSWORD);
    expect_true($r['ok'] === true, 'login should succeed');
    expect_same(ROLE_ATTORNEY, $r['user']['role_name']);
    expect_true(!isset($r['user']['password_hash']), 'hash must not be returned');
});
test(INTEG, 'login works for Office Staff', function () {
    $r = authenticate(db(), 'staff1.dev', DEV_PASSWORD);
    expect_true($r['ok'] === true); expect_same(ROLE_STAFF, $r['user']['role_name']);
});
test(INTEG, 'username is not case-sensitive', function () {
    expect_true(authenticate(db(), 'STAFF1.DEV', DEV_PASSWORD)['ok'] === true);
});
test(INTEG, 'wrong password is rejected', function () {
    expect_same('invalid', authenticate(db(), 'staff1.dev', 'wrong-password')['reason']);
});
test(INTEG, 'unknown username is rejected with the SAME reason (no hint)', function () {
    expect_same('invalid', authenticate(db(), 'nobody.here', DEV_PASSWORD)['reason']);
});
test(INTEG, 'inactive account cannot log in even with the right password', function () {
    expect_same('inactive', authenticate(db(), 'former.dev', DEV_PASSWORD)['reason']);
});
test(INTEG, 'dashboard numbers match the database (counted independently)', function () {
    $pdo = db();
    $count = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
    $s = dashboard_stats($pdo);
    expect_same($count("SELECT COUNT(*) FROM requests WHERE request_status='open'"), $s['open_requests'], 'open requests');
    expect_same($count("SELECT COUNT(*) FROM requests WHERE request_status='completed'"), $s['completed_requests'], 'completed requests');
    expect_same($count('SELECT COUNT(*) FROM clients'), $s['clients'], 'clients');
    expect_same($count("SELECT COUNT(*) FROM request_documents WHERE document_status NOT IN ('signed_executed','cancelled')"), $s['documents_active'], 'documents in progress');
    expect_same($count("SELECT COUNT(*) FROM request_documents WHERE document_status IN ('submitted_for_review','under_review','resubmitted')"), $s['awaiting_review'], 'awaiting review');
});
test(INTEG, 'attorney sees documents to review; staff see drafts and revisions (own test data)', function () {
    $pdo = db();
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO requests (request_type_id, request_date, request_status, created_by) VALUES (1, '2026-12-01', 'open', 2)");
        $rid = (int)$pdo->lastInsertId();
        $mk = function (string $title, string $status) use ($pdo, $rid) {
            $pdo->prepare('INSERT INTO request_documents (request_id, document_type_id, template_version_id, completion_required, document_title, document_status, created_by) VALUES (?, 1, 1, 1, ?, ?, 2)')->execute([$rid, $title, $status]);
        };
        $mk('ZZ waiting', 'submitted_for_review'); $mk('ZZ draft', 'draft'); $mk('ZZ revise', 'revision_required'); $mk('ZZ done', 'signed_executed');
        $titles = fn(array $rows) => array_column($rows, 'document_title');
        $atty = $titles(dashboard_attention_documents($pdo, ROLE_ATTORNEY, 500));
        $staff = $titles(dashboard_attention_documents($pdo, ROLE_STAFF, 500));
        expect_true(in_array('ZZ waiting', $atty, true) && !in_array('ZZ draft', $atty, true) && !in_array('ZZ revise', $atty, true) && !in_array('ZZ done', $atty, true), 'attorney list');
        expect_true(in_array('ZZ draft', $staff, true) && in_array('ZZ revise', $staff, true) && !in_array('ZZ waiting', $staff, true), 'staff list');
        expect_true(in_array('ZZ done', $staff, true), 'a signed document with no archive still needs work from staff');
        expect_true(!in_array('ZZ done', $atty, true), 'the Attorney is not asked to archive');
        $pdo->exec("INSERT INTO archived_documents (scanned_file_id, request_document_id, page_start, page_end, archive_status, created_by)
                    SELECT 1, request_document_id, 1, 1, 'active', 2 FROM request_documents WHERE document_title = 'ZZ done'");
        $staff = array_column(dashboard_attention_documents($pdo, ROLE_STAFF, 500), 'document_title');
        expect_true(!in_array('ZZ done', $staff, true), 'once archived it leaves the list');
    } finally { $pdo->rollBack(); }
});
test(INTEG, 'recent requests include client names from the database', function () {
    $rows = dashboard_recent_requests(db(), 500);
    $byId = array_column($rows, null, 'request_id');
    expect_true(isset($byId[3]), 'sample request 3 is listed');
    expect_same('Carlo Ramos (sample), Rosa Mendoza (sample)', $byId[3]['client_names']);
    expect_same(1, (int)$byId[3]['document_count']);
});
test(INTEG, 'activity log query returns entries with the actor name', function () {
    $rows = dashboard_recent_activity(db());
    expect_true(count($rows) >= 5);
    expect_true(isset($rows[0]['full_name']) && $rows[0]['full_name'] !== '');
});
test(INTEG, 'activity logging writes and rolls back cleanly (nothing is left behind)', function () {
    $pdo = db();
    $before = (int)$pdo->query('SELECT COUNT(*) FROM activity_logs')->fetchColumn();
    $pdo->beginTransaction();
    log_activity($pdo, 1, 'test.entry', 'integration test', 'users', 1);
    $during = (int)$pdo->query('SELECT COUNT(*) FROM activity_logs')->fetchColumn();
    $pdo->rollBack();
    $after = (int)$pdo->query('SELECT COUNT(*) FROM activity_logs')->fetchColumn();
    expect_same($before + 1, $during, 'row saved inside transaction');
    expect_same($before, $after, 'row removed by rollback');
});
