<?php
// INTEGRATION TESTS for Module 5: versions, snapshot files, resubmission and the Attorney's review.
// Everything is rolled back and every file the tests save is deleted afterwards.
const VI = 'Integration (versions & review)';
const ATTORNEY = ['user_id' => 1, 'role_name' => ROLE_ATTORNEY];
const STAFF1 = ['user_id' => 2, 'role_name' => ROLE_STAFF];

/** Like sandboxed(), but also deletes the version files that the test created. */
function sandboxed_versions(callable $fn): void
{
    $pdo = db();
    $before = $pdo->query('SELECT storage_location FROM version_files')->fetchAll(PDO::FETCH_COLUMN);
    $pdo->beginTransaction();
    try { $fn($pdo); }
    finally {
        $after = $pdo->query('SELECT storage_location FROM version_files')->fetchAll(PDO::FETCH_COLUMN);
        foreach (array_diff($after, $before) as $loc) { storage_delete($loc); }
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
    }
}
/** A draft with template text, ready to submit (created by Dev Staff One). */
function draft_doc(PDO $pdo, ?int $requestId = null, string $html = '<p>Text to submit</p>'): int
{
    $id = document_create($pdo, $requestId ?? new_request($pdo), 1, 'Submit test', 1, TEST_USER);
    $pdo->prepare('UPDATE request_documents SET working_content = ? WHERE request_document_id = ?')->execute([$html, $id]);
    return $id;
}
function vfiles(PDO $pdo, int $docId): array
{
    return $pdo->query("SELECT f.* FROM version_files f JOIN document_versions v ON v.version_id = f.version_id WHERE v.request_document_id = $docId ORDER BY v.version_number")->fetchAll();
}

test(VI, 'submitting creates version 1, a read-only file with a matching checksum, status, history and log', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo, null, '<p>Exact text</p>');
        $n = document_submit($pdo, $id, 'Please review', TEST_USER);
        expect_same(1, $n);
        $v = document_versions_list($pdo, $id);
        expect_same(1, count($v)); expect_same(1, (int)$v[0]['version_number']); expect_same('Dev Staff One', $v[0]['submitted_by']);
        $f = vfiles($pdo, $id)[0];
        $path = storage_safe_path($f['storage_location']);
        expect_true($path !== null, 'file saved'); expect_same('<p>Exact text</p>', file_get_contents($path));
        expect_same(hash('sha256', '<p>Exact text</p>'), $f['checksum']); expect_same(strlen('<p>Exact text</p>'), (int)$f['file_size']);
        if (fs_honours_chmod()) { clearstatcache(true, $path); expect_same(0, fileperms($path) & 0222, 'read-only'); }
        expect_same('submitted_for_review', document_find($pdo, $id)['document_status']);
        $h = document_history($pdo, $id);
        expect_same('draft', end($h)['from_status']); expect_same('submitted_for_review', end($h)['to_status']); expect_same('Version 1 submitted: Please review', end($h)['note']);
        expect_same(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE activity_type='document.submitted' AND related_record_id=$id")->fetchColumn());
        expect_same('<p>Exact text</p>', version_content(version_find($pdo, (int)$v[0]['version_id'])));
    });
});
test(VI, 'the snapshot is the cleaned text (scripts removed)', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo, null, '<p>Safe</p><script>alert(1)</script>');
        document_submit($pdo, $id, null, TEST_USER);
        expect_same('<p>Safe</p>', file_get_contents(storage_safe_path(vfiles($pdo, $id)[0]['storage_location'])));
    });
});
test(VI, 'a file that was changed after submission is detected and refused', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo); document_submit($pdo, $id, null, TEST_USER);
        $v = version_find($pdo, (int)document_versions_list($pdo, $id)[0]['version_id']);
        $path = storage_safe_path($v['storage_location']);
        chmod($path, 0666); file_put_contents($path, '<p>Tampered</p>');
        expect_true(str_contains(violation(fn() => version_content($v)), 'checksum'));
    });
});
test(VI, 'submitting twice, an empty document, a closed request: refused, and no extra version or leftover file', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo); document_submit($pdo, $id, null, TEST_USER);
        expect_true(str_contains(violation(fn() => document_submit($pdo, $id, null, TEST_USER)), 'already waiting'));
        expect_same(1, count(document_versions_list($pdo, $id)));
        $empty = draft_doc($pdo, null, '<p> </p>');
        expect_true(str_contains(violation(fn() => document_submit($pdo, $empty, null, TEST_USER)), 'empty'));
        expect_same(0, count(vfiles($pdo, $empty)));
        $rid = new_request($pdo); $d = draft_doc($pdo, $rid);
        $pdo->exec("UPDATE requests SET request_status = 'completed' WHERE request_id = $rid");
        expect_true(str_contains(violation(fn() => document_submit($pdo, $d, null, TEST_USER)), 'locked'));
        $long = draft_doc($pdo);
        expect_true(str_contains(violation(fn() => document_submit($pdo, $long, str_repeat('x', SUBMIT_NOTE_MAX + 1), TEST_USER)), 'too long'), 'note length');
        expect_same(0, count(vfiles($pdo, $long)), 'no file for a refused submit');
    });
});
/** A test-only connection that throws when a statement contains $failOn (to simulate the database failing at one step). */
class FailingPdo extends PDO
{
    public string $failOn = '';
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        if ($this->failOn !== '' && str_contains($query, $this->failOn)) { throw new PDOException('simulated database failure'); }
        return parent::prepare($query, $options);
    }
}
test(VI, 'if the database fails after the file is written, the file is removed and nothing is saved', function () {
    $pdo = new FailingPdo('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
    $pdo->beginTransaction();
    try {
        $id = draft_doc($pdo);
        $before = (int)$pdo->query('SELECT COUNT(*) FROM version_files')->fetchColumn();
        $pdo->failOn = 'INSERT INTO version_files';              // the file is written first, then this step "fails"
        $failed = false;
        try { document_submit($pdo, $id, null, TEST_USER); } catch (PDOException $e) { $failed = true; }
        $pdo->failOn = '';
        expect_true($failed, 'the failure must reach the caller');
        $dir = STORAGE_ROOT . "/versions/doc-$id";
        expect_true(!is_dir($dir) || count(glob($dir . '/*')) === 0, 'no leftover file in ' . $dir);
        expect_same($before, (int)$pdo->query('SELECT COUNT(*) FROM version_files')->fetchColumn());
        expect_same('draft', document_find($pdo, $id)['document_status']);
    } finally { if ($pdo->inTransaction()) { $pdo->rollBack(); } }
});
test(VI, 'approving: review row, status, history and log; a second decision on the same version is refused', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo); document_submit($pdo, $id, null, TEST_USER);
        $vid = (int)document_versions_list($pdo, $id)[0]['version_id'];
        document_review($pdo, $id, $vid, 'approved', '  Looks good  ', ATTORNEY);
        expect_same('approved_for_printing', document_find($pdo, $id)['document_status']);
        $r = document_reviews_list($pdo, $id);
        expect_same(1, count($r)); expect_same('approved', $r[0]['decision']); expect_same('Looks good', $r[0]['comments']); expect_same('Dev Attorney', $r[0]['reviewer']); expect_same(1, (int)$r[0]['version_number']);
        $h = document_history($pdo, $id); expect_same('Version 1 approved: Looks good', end($h)['note']);
        expect_same(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE activity_type='document.approved' AND related_record_id=$id")->fetchColumn());
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, $vid, 'approved', null, ATTORNEY)), 'already been reviewed'), 'approved documents cannot be reviewed again');
        $pdo->exec("UPDATE request_documents SET document_status = 'submitted_for_review' WHERE request_document_id = $id");
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, $vid, 'approved', null, ATTORNEY)), 'already been reviewed'), 'one decision per version');
    });
});
test(VI, 'review rules: attorney only, never your own submission, comments required for revision', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo); document_submit($pdo, $id, null, TEST_USER);
        $vid = (int)document_versions_list($pdo, $id)[0]['version_id'];
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, $vid, 'approved', null, STAFF1)), 'Managing Attorney'), 'staff cannot review');
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, $vid, 'revision_required', '   ', ATTORNEY)), 'comments'), 'revision needs comments');
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, $vid, 'maybe', 'x', ATTORNEY)), 'Choose'), 'unknown decision');
        expect_same('submitted_for_review', document_find($pdo, $id)['document_status'], 'nothing changed');
        expect_same(0, count(document_reviews_list($pdo, $id)));
        // the Attorney cannot submit at all any more (Office Staff process documents; the Attorney decides)
        $own = draft_doc($pdo);
        expect_true(str_contains(violation(fn() => document_submit($pdo, $own, null, 1)), 'Only Office Staff'), 'the Attorney cannot submit');
        expect_same(0, count(document_versions_list($pdo, $own)), 'nothing was saved');
        // second line of defence: even an old version that the Attorney submitted can never be reviewed by the Attorney
        document_submit($pdo, $own, null, TEST_USER);
        $pdo->exec("UPDATE document_versions SET created_by = 1 WHERE request_document_id = $own");
        $ownV = (int)document_versions_list($pdo, $own)[0]['version_id'];
        expect_true(str_contains(violation(fn() => document_review($pdo, $own, $ownV, 'approved', null, ATTORNEY)), 'yourself'));
    });
});
test(VI, 'revision loop: v1 sent back, edit, resubmitted as v2; v1 stays exactly as it was', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo, null, '<p>First text</p>'); document_submit($pdo, $id, null, TEST_USER);
        $v1 = (int)document_versions_list($pdo, $id)[0]['version_id'];
        $f1 = vfiles($pdo, $id)[0];
        document_review($pdo, $id, $v1, 'revision_required', 'Add the date', ATTORNEY);
        expect_same('revision_required', document_find($pdo, $id)['document_status']);
        expect_true(str_contains(violation(fn() => document_submit($pdo, $id, null, TEST_USER)), 'has not changed since version 1'), 'unchanged text cannot be resubmitted');
        document_save_draft($pdo, $id, '<p>First text, dated 2026-12-05</p>', document_find($pdo, $id)['working_saved_at'], true, TEST_USER);
        expect_same(2, document_submit($pdo, $id, 'Date added', TEST_USER));
        expect_same('resubmitted', document_find($pdo, $id)['document_status']);
        $versions = document_versions_list($pdo, $id);
        expect_same([2, 1], array_map(fn($v) => (int)$v['version_number'], $versions), 'newest first');
        $files = vfiles($pdo, $id);
        expect_same($f1['storage_location'], $files[0]['storage_location']); expect_same($f1['checksum'], $files[0]['checksum']);
        expect_same('<p>First text</p>', file_get_contents(storage_safe_path($files[0]['storage_location'])), 'version 1 file untouched');
        expect_same('<p>First text, dated 2026-12-05</p>', file_get_contents(storage_safe_path($files[1]['storage_location'])));
        expect_true($files[0]['storage_location'] !== $files[1]['storage_location']);
        // the old version cannot be reviewed any more; the new one can
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, $v1, 'approved', null, ATTORNEY)), 'not the latest'));
        $v2 = (int)$versions[0]['version_id'];
        document_review($pdo, $id, $v2, 'approved', null, ATTORNEY);
        expect_same('approved_for_printing', document_find($pdo, $id)['document_status']);
        $reviews = document_reviews_list($pdo, $id);
        expect_same(['revision_required', 'approved'], array_column($reviews, 'decision'), 'full review history kept, oldest first');
        expect_same([1, 2], array_map('intval', array_column($reviews, 'version_number')));
        expect_same('revision_required', array_column(document_versions_list($pdo, $id), 'decision', 'version_number')[1]);
    });
});
test(VI, 'documents that are not waiting for review cannot be reviewed', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo);
        expect_true(str_contains(violation(fn() => document_review($pdo, $id, 1, 'approved', null, ATTORNEY)), 'not been submitted'));
    });
});
test(VI, 'the database itself refuses a revision decision without comments', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo); document_submit($pdo, $id, null, TEST_USER);
        $vid = (int)document_versions_list($pdo, $id)[0]['version_id'];
        $failed = false;
        try { $pdo->exec("INSERT INTO document_reviews (version_id, reviewer_id, decision, comments) VALUES ($vid, 1, 'revision_required', '  ')"); } catch (PDOException $e) { $failed = true; }
        expect_true($failed);
    });
});
test(VI, 'cancelling a submitted document keeps its versions, files and reviews', function () {
    sandboxed_versions(function (PDO $pdo) {
        $id = draft_doc($pdo); document_submit($pdo, $id, null, TEST_USER);
        document_cancel($pdo, $id, 'Not needed', TEST_USER);
        expect_same('cancelled', document_find($pdo, $id)['document_status']);
        expect_same(1, count(document_versions_list($pdo, $id)));
        expect_true(storage_safe_path(vfiles($pdo, $id)[0]['storage_location']) !== null);
    });
});
test(VI, 'sample data: the three sample version files match their recorded checksums', function () {
    $pdo = db();
    foreach ([1, 2, 3] as $vid) {
        $v = version_find($pdo, $vid);
        try { version_content($v); }
        catch (RuleViolation $e) {
            throw new RuntimeException("Sample version #$vid (document #{$v['request_document_id']}) was changed after it was saved. Restore the original file storage/private/{$v['storage_location']} from the ZIP. Do NOT change the checksum in the database.");
        }
    }
});
