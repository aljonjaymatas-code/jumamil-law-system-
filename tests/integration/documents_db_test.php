<?php
// INTEGRATION TESTS for the Documents module against the real database. Everything created is rolled back.
const DI = 'Integration (documents)';

function dids(array $r): array { return array_map('intval', array_column($r['rows'], 'request_document_id')); }
function titles(array $r): array { return array_column($r['rows'], 'document_title'); }
function version_count(PDO $pdo): int { return (int)$pdo->query('SELECT COUNT(*) FROM document_versions')->fetchColumn(); }

test(DI, 'templates_available lists active templates with their newest version', function () {
    sandboxed(function (PDO $pdo) {
        $t = array_column(templates_available($pdo), null, 'template_id');
        expect_true(isset($t[1]) && isset($t[2]) && isset($t[3]), 'three sample templates');
        expect_same(1, (int)$t[1]['version_number']);
        $pdo->exec("INSERT INTO template_versions (template_id, version_number, storage_location, file_format, checksum, file_size, uploaded_by) VALUES (1, 2, 'templates/test-v2.html', 'html', REPEAT('a',64), 10, 1)");
        expect_same(2, (int)array_column(templates_available($pdo), null, 'template_id')[1]['version_number'], 'newest version wins');
        $pdo->exec("UPDATE templates SET template_status = 'retired' WHERE template_id = 2");
        expect_true(!isset(array_column(templates_available($pdo), null, 'template_id')[2]), 'retired template hidden');
        $pdo->exec('UPDATE document_types SET is_active = 0 WHERE document_type_id = 2');
        expect_true(!isset(array_column(templates_available($pdo), null, 'template_id')[3]), 'template of an inactive type hidden');
    });
});
test(DI, 'new-document form: template, title and the required/optional choice are all checked', function () {
    $pdo = db();
    $e = fn(array $in) => document_validate_new($pdo, $in)['errors'];
    $ok = ['template_id' => '1', 'document_title' => 'My affidavit', 'completion_required' => '1'];
    expect_same([], $e($ok));
    expect_same([], $e(['completion_required' => '0'] + $ok), 'optional is a valid choice');
    expect_true(isset($e(['template_id' => ''] + $ok)['template_id']));
    expect_true(isset($e(['template_id' => '99999'] + $ok)['template_id']));
    expect_true(isset($e(['document_title' => '   '] + $ok)['document_title']));
    expect_true(isset($e(['document_title' => str_repeat('x', 256)] + $ok)['document_title']));
    expect_true(isset($e(['completion_required' => ''] + $ok)['completion_required']), 'no hidden default for "required"');
    expect_true(isset($e(['completion_required' => '2'] + $ok)['completion_required']));
});
test(DI, 'creating a document copies the template text, sets the type from the template, and records history', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo);
        $id = document_create($pdo, $rid, 2, 'SPA for test', 1, TEST_USER);
        $d = document_find($pdo, $id);
        expect_same('draft', $d['document_status']); expect_same('Special Power of Attorney', $d['type_name'], 'type comes from the template');
        expect_same('SPA for test', $d['document_title']); expect_same(1, (int)$d['completion_required']);
        expect_same(1, (int)$d['template_version_number'], 'template version recorded');
        expect_true(str_contains($d['working_content'], 'SPECIAL POWER OF ATTORNEY'), 'template text copied');
        expect_same(TEST_USER, (int)$d['working_saved_by']); expect_true($d['working_saved_at'] !== null);
        $h = document_history($pdo, $id);
        expect_same(1, count($h)); expect_same(null, $h[0]['from_status']); expect_same('draft', $h[0]['to_status']);
        expect_same(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE activity_type='document.created' AND related_record_id=$id")->fetchColumn());
    });
});
test(DI, 'a draft is not a version: no document_versions row is created on create or save', function () {
    sandboxed(function (PDO $pdo) {
        $before = version_count($pdo);
        $id = document_create($pdo, new_request($pdo), 1, 'No version', 0, TEST_USER);
        $at = document_find($pdo, $id)['working_saved_at'];
        document_save_draft($pdo, $id, '<p>edit 1</p>', $at, false, TEST_USER);
        document_save_draft($pdo, $id, '<p>edit 2</p>', document_find($pdo, $id)['working_saved_at'], false, TEST_USER);
        expect_same($before, version_count($pdo));
    });
});
test(DI, 'documents cannot be added to a completed or cancelled request', function () {
    sandboxed(function (PDO $pdo) {
        expect_true(str_contains(violation(fn() => document_create($pdo, 3, 1, 'X', 1, TEST_USER)), 'locked'), 'completed sample request #3');
        expect_true(str_contains(violation(fn() => document_create($pdo, 4, 1, 'X', 1, TEST_USER)), 'cancelled'), 'cancelled sample request #4');
    });
});
test(DI, 'a template that is not available is refused', function () {
    sandboxed(function (PDO $pdo) {
        $pdo->exec("UPDATE templates SET template_status = 'retired' WHERE template_id = 1");
        expect_true(str_contains(violation(fn() => document_create($pdo, new_request($pdo), 1, 'X', 1, TEST_USER)), 'not available'));
    });
});
test(DI, 'a tampered template file (wrong checksum) is refused and nothing is created', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo);
        $before = (int)$pdo->query('SELECT COUNT(*) FROM request_documents')->fetchColumn();
        $pdo->exec("UPDATE template_versions SET checksum = REPEAT('0', 64) WHERE template_version_id = 1");
        expect_true(str_contains(violation(fn() => document_create($pdo, $rid, 1, 'X', 1, TEST_USER)), 'checksum'));
        expect_same($before, (int)$pdo->query('SELECT COUNT(*) FROM request_documents')->fetchColumn());
    });
});
test(DI, 'a template stored outside the private folder is refused', function () {
    sandboxed(function (PDO $pdo) {
        $pdo->exec("UPDATE template_versions SET storage_location = '../../config/config.php' WHERE template_version_id = 1");
        expect_true(str_contains(violation(fn() => document_create($pdo, new_request($pdo), 1, 'X', 1, TEST_USER)), 'could not be found'));
    });
});
test(DI, 'a template in an unsupported file format is refused with a clear message', function () {
    sandboxed(function (PDO $pdo) {
        $pdo->exec("UPDATE template_versions SET file_format = 'docx' WHERE template_version_id = 1");
        expect_true(str_contains(violation(fn() => document_create($pdo, new_request($pdo), 1, 'X', 1, TEST_USER)), 'DOCX'));
    });
});
test(DI, 'saving a draft stores clean text and records who and when', function () {
    sandboxed(function (PDO $pdo) {
        $id = document_create($pdo, new_request($pdo), 1, 'Clean test', 1, TEST_USER);
        $clean = document_save_draft($pdo, $id, '<p onclick="x()">Hi <script>alert(1)</script><b>there</b></p>', document_find($pdo, $id)['working_saved_at'], false, 3);
        expect_same('<p>Hi <b>there</b></p>', $clean);
        $d = document_find($pdo, $id);
        expect_same('<p>Hi <b>there</b></p>', $d['working_content']); expect_same(3, (int)$d['working_saved_by']);
    });
});
test(DI, 'two people editing: a stale save is refused, a fresh one is accepted', function () {
    sandboxed(function (PDO $pdo) {
        $id = document_create($pdo, new_request($pdo), 1, 'Conflict test', 1, TEST_USER);
        $opened = document_find($pdo, $id)['working_saved_at'];
        usleep(20000);
        document_save_draft($pdo, $id, '<p>Person A</p>', $opened, false, 2);
        expect_same('conflict', violation(fn() => document_save_draft($pdo, $id, '<p>Person B</p>', $opened, false, 3)), 'B opened before A saved');
        expect_same('<p>Person A</p>', document_find($pdo, $id)['working_content'], "A's text was not overwritten");
        $fresh = document_find($pdo, $id)['working_saved_at'];
        document_save_draft($pdo, $id, '<p>Person B</p>', $fresh, false, 3);
        expect_same('<p>Person B</p>', document_find($pdo, $id)['working_content']);
    });
});
test(DI, 'submitted, signed and cancelled documents cannot be edited', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo);
        foreach (['submitted_for_review', 'signed_executed', 'cancelled', 'approved_for_printing'] as $status) {
            $doc = new_doc($pdo, $rid, $status);
            expect_true(violation(fn() => document_save_draft($pdo, $doc, '<p>x</p>', null, true, TEST_USER)) !== '', "$status must be locked");
        }
        $rev = new_doc($pdo, $rid, 'revision_required');
        document_save_draft($pdo, $rev, '<p>revised</p>', null, true, TEST_USER);
        expect_same('<p>revised</p>', document_find($pdo, $rev)['working_content'], 'revision_required is editable');
    });
});
test(DI, 'editing is refused once the request is completed', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo); $doc = new_doc($pdo, $rid, 'draft');
        $pdo->exec("UPDATE requests SET request_status = 'completed' WHERE request_id = $rid");
        expect_true(str_contains(violation(fn() => document_save_draft($pdo, $doc, '<p>x</p>', null, true, TEST_USER)), 'locked'));
    });
});
test(DI, 'a very large draft is refused', function () {
    sandboxed(function (PDO $pdo) {
        $id = document_create($pdo, new_request($pdo), 1, 'Big', 1, TEST_USER);
        expect_true(str_contains(violation(fn() => document_save_draft($pdo, $id, '<p>' . str_repeat('a', DRAFT_MAX_BYTES + 1) . '</p>', null, true, TEST_USER)), 'too long'));
    });
});
test(DI, 'cancelling one document writes history and the reason, and locks it', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo); $keep = new_doc($pdo, $rid, 'draft'); $doc = new_doc($pdo, $rid, 'approved_for_printing');
        document_cancel($pdo, $doc, '  Wrong template  ', TEST_USER);
        $d = document_find($pdo, $doc);
        expect_same('cancelled', $d['document_status']); expect_same('draft', document_find($pdo, $keep)['document_status'], 'other document untouched');
        expect_same('open', request_find($pdo, $rid)['request_status'], 'request unaffected');
        $h = document_history($pdo, $doc);
        expect_same('approved_for_printing', end($h)['from_status']); expect_same('cancelled', end($h)['to_status']); expect_same('Wrong template', end($h)['note']);
        expect_true(violation(fn() => document_save_draft($pdo, $doc, '<p>x</p>', null, true, TEST_USER)) !== '', 'cannot edit afterwards');
        expect_true(str_contains(violation(fn() => document_cancel($pdo, $doc, null, TEST_USER)), 'already cancelled'));
    });
});
test(DI, 'cancelling without a reason is allowed; signed documents cannot be cancelled', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo); $a = new_doc($pdo, $rid, 'draft'); $signed = new_doc($pdo, $rid, 'signed_executed');
        document_cancel($pdo, $a, '   ', TEST_USER);
        $h = document_history($pdo, $a); expect_same(null, end($h)['note']);
        expect_true(str_contains(violation(fn() => document_cancel($pdo, $signed, null, TEST_USER)), 'signed'));
        expect_same('signed_executed', document_find($pdo, $signed)['document_status']);
    });
});
test(DI, 'cancelling is refused when the request is completed', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo); $doc = new_doc($pdo, $rid, 'draft');
        $pdo->exec("UPDATE requests SET request_status = 'completed' WHERE request_id = $rid");
        expect_true(str_contains(violation(fn() => document_cancel($pdo, $doc, null, TEST_USER)), 'locked'));
    });
});
test(DI, 'document list: active hides cancelled; status, type and search filters work', function () {
    sandboxed(function (PDO $pdo) {
        $rid = new_request($pdo, [1]);
        $a = new_doc($pdo, $rid, 'draft', 1, 1, 'ZQ alpha affidavit'); $b = new_doc($pdo, $rid, 'cancelled', 1, 2, 'ZQ beta deed'); $c = new_doc($pdo, $rid, 'submitted_for_review', 1, 2, 'ZQ gamma deed');
        $find = fn(array $f) => dids(documents_search($pdo, $f + ['sort' => 'title'], 1, 500));
        $zq = ['q' => 'ZQ'];
        expect_same([$a, $c], array_values(array_intersect($find($zq + ['status' => 'active']), [$a, $b, $c])), 'active hides cancelled');
        expect_same([$a, $b, $c], array_values(array_intersect($find($zq + ['status' => 'all']), [$a, $b, $c])), 'all shows everything');
        expect_same([$b], $find($zq + ['status' => 'cancelled']), 'cancelled is searchable');
        expect_same([$c], $find($zq + ['status' => 'submitted_for_review']));
        expect_same([$a], $find($zq + ['status' => 'all', 'type' => 1]), 'type filter');
        expect_same([$a, $c], array_values(array_intersect($find(['q' => 'ZQ', 'status' => 'active']), [$a, $c])));
        expect_true(in_array($a, $find(['q' => "$rid", 'status' => 'all']), true), 'search by request number');
        expect_true(in_array($a, $find(['q' => 'juan', 'status' => 'all']), true), 'search by client name');
        expect_same([$a, $b, $c], array_values(array_intersect($find(['q' => 'ZQ', 'status' => 'all', 'sort' => 'title']), [$a, $b, $c])), 'sorted by title');
    });
});
test(DI, 'document list: pagination clamps and pages do not overlap', function () {
    $pdo = db();
    $p1 = documents_search($pdo, ['status' => 'all'], 1, 2); $p2 = documents_search($pdo, ['status' => 'all'], 2, 2);
    expect_same((int)$pdo->query('SELECT COUNT(*) FROM request_documents')->fetchColumn(), $p1['total']);
    expect_same([], array_intersect(dids($p1), dids($p2)));
    expect_same($p1['pages'], documents_search($pdo, ['status' => 'all'], 9999, 2)['page']);
});
