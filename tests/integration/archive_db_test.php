<?php
// INTEGRATION TESTS for Scans and Archive against the real database. Rolled back; scan and version files the tests save are deleted.
const XI = 'Integration (scans & archive)';

function sandboxed_archive(callable $fn): void
{
    $pdo = db();
    $locs = fn() => array_merge($pdo->query('SELECT storage_location FROM version_files')->fetchAll(PDO::FETCH_COLUMN), $pdo->query('SELECT storage_location FROM scanned_files')->fetchAll(PDO::FETCH_COLUMN));
    $before = $locs();
    $pdo->beginTransaction();
    try { $fn($pdo); }
    finally {
        foreach (array_diff($locs(), $before) as $loc) { storage_delete($loc); }
        if ($pdo->inTransaction()) { $pdo->rollBack(); }
    }
}
/** Save a fake scan with $pages pages as Office Staff. Returns the new scan id. */
function new_scan(PDO $pdo, int $pages = 5, string $name = 'scan.pdf', ?string $content = null): int
{
    $tmp = temp_file($content ?? fake_pdf($pages) . bin2hex(random_bytes(6)));      // random tail: every test scan is a different file
    try { return scan_store($pdo, $tmp, $name, false, null, false, TEST_USER)['scan_id']; } finally { @unlink($tmp); }
}
function signed_doc(PDO $pdo, ?int $requestId = null): int
{
    $id = printed_doc($pdo, $requestId);
    document_signatory_add($pdo, $id, 0, 'Signer', null, '1', TEST_USER);
    document_signing_confirm($pdo, $id, (int)document_signatories_list($pdo, $id)[0]['document_signatory_id'], today_local(), ATTORNEY);
    return $id;
}
function active_count(PDO $pdo, int $docId): int { return (int)$pdo->query("SELECT COUNT(*) FROM archived_documents WHERE request_document_id = $docId AND archive_status = 'active'")->fetchColumn(); }

test(XI, 'a scan is stored unchanged under a random name, read-only, with its checksum and page count', function () {
    sandboxed_archive(function (PDO $pdo) {
        $src = temp_file(fake_pdf(4) . 'unique-1');
        try {
            $r = scan_store($pdo, $src, "C:\\Scans\\Deed of Sale – Rosa.pdf", false, null, false, TEST_USER);
            $s = scan_find($pdo, $r['scan_id']);
            expect_same('Deed of Sale – Rosa.pdf', $s['original_filename']); expect_same(4, (int)$s['page_count']); expect_same('Dev Staff One', $s['uploaded_by_name']);
            expect_true((bool)preg_match('#^scans/\d{4}/\d{2}/[0-9a-f]{24}\.pdf$#', $s['storage_location']), 'random storage name: ' . $s['storage_location']);
            expect_true(!str_contains($s['storage_location'], 'Deed'), 'the uploaded name is never used on disk');
            $path = storage_safe_path($s['storage_location']);
            expect_same(file_get_contents($src), file_get_contents($path), 'the stored bytes are exactly the uploaded bytes');
            expect_same(hash_file('sha256', $src), $s['checksum']); expect_same(filesize($src), (int)$s['file_size']);
            if (fs_honours_chmod()) { clearstatcache(true, $path); expect_same(0, fileperms($path) & 0222, 'read-only'); }
            expect_same($path, scan_verified_path($s));
            expect_same(1, (int)$pdo->query("SELECT COUNT(*) FROM activity_logs WHERE activity_type='scan.uploaded' AND related_record_id={$r['scan_id']}")->fetchColumn());
        } finally { @unlink($src); }
    });
});
test(XI, 'files that are not PDFs, are empty, or are too big are refused and nothing is saved', function () {
    sandboxed_archive(function (PDO $pdo) {
        $before = (int)$pdo->query('SELECT COUNT(*) FROM scanned_files')->fetchColumn();
        $pdf = temp_file(fake_pdf(2)); $txt = temp_file('just text', '.pdf'); $empty = temp_file('', '.pdf');
        try {
            expect_true(str_contains(violation(fn() => scan_store($pdo, $pdf, 'photo.jpg', false, null, false, TEST_USER)), 'Only PDF'), 'wrong extension');
            expect_true(str_contains(violation(fn() => scan_store($pdo, $txt, 'fake.pdf', false, 3, false, TEST_USER)), 'does not look like a PDF'), 'wrong content');
            expect_true(str_contains(violation(fn() => scan_store($pdo, $empty, 'empty.pdf', false, 1, false, TEST_USER)), 'empty'), 'empty');
            expect_true(str_contains(violation(fn() => scan_store($pdo, $pdf, 'big.pdf', false, null, false, TEST_USER, 10)), 'too large'), 'too large');
        } finally { @unlink($pdf); @unlink($txt); @unlink($empty); }
        expect_same($before, (int)$pdo->query('SELECT COUNT(*) FROM scanned_files')->fetchColumn());
    });
});
test(XI, 'page count: typed value is checked against the file; a mismatch needs an explicit confirmation', function () {
    sandboxed_archive(function (PDO $pdo) {
        $three = temp_file(fake_pdf(3)); $hidden = temp_file(fake_pdf(7, true));
        try {
            expect_true(str_contains(violation(fn() => scan_store($pdo, $three, 'a.pdf', false, 5, false, TEST_USER)), 'seems to have 3 pages'), 'mismatch refused');
            expect_same(5, (int)scan_find($pdo, scan_store($pdo, $three, 'a.pdf', false, 5, true, TEST_USER)['scan_id'])['page_count'], 'confirmed value kept');
            expect_same(3, (int)scan_find($pdo, scan_store($pdo, $three, 'b.pdf', false, 3, false, TEST_USER)['scan_id'])['page_count'], 'matching value fine');
            expect_true(str_contains(violation(fn() => scan_store($pdo, $hidden, 'c.pdf', false, null, false, TEST_USER)), 'could not be detected'), 'cannot detect and none typed');
            expect_same(7, (int)scan_find($pdo, scan_store($pdo, $hidden, 'c.pdf', false, 7, false, TEST_USER)['scan_id'])['page_count'], 'typed when undetectable');
            expect_true(str_contains(violation(fn() => scan_store($pdo, $three, 'd.pdf', false, 0, false, TEST_USER)), 'at least 1'));
        } finally { @unlink($three); @unlink($hidden); }
    });
});
test(XI, 'the same file uploaded twice is a warning, not a block: both are kept', function () {
    sandboxed_archive(function (PDO $pdo) {
        $src = temp_file(fake_pdf(2) . 'dup');
        try {
            $one = scan_store($pdo, $src, 'one.pdf', false, null, false, TEST_USER);
            expect_same([], $one['duplicates']);
            $two = scan_store($pdo, $src, 'two.pdf', false, null, false, TEST_USER);
            expect_same([$one['scan_id']], array_map(fn($d) => (int)$d['scanned_file_id'], $two['duplicates']));
            expect_true($one['scan_id'] !== $two['scan_id']); expect_true(scan_find($pdo, $one['scan_id'])['storage_location'] !== scan_find($pdo, $two['scan_id'])['storage_location']);
        } finally { @unlink($src); }
    });
});
test(XI, 'if the database fails after the file is stored, the stored file is removed', function () {
    $pdo = new FailingPdo('mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . DB_CHARSET, DB_USER, DB_PASS, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]);
    $pdo->exec("SET time_zone = '+00:00'");
    $src = temp_file(fake_pdf(2) . 'failing'); $dir = STORAGE_ROOT . '/scans/' . gmdate('Y/m');
    $before = is_dir($dir) ? count(glob($dir . '/*')) : 0;
    $pdo->beginTransaction();
    try {
        $pdo->failOn = 'INSERT INTO scanned_files';
        $failed = false; try { scan_store($pdo, $src, 'x.pdf', false, null, false, TEST_USER); } catch (PDOException $e) { $failed = true; }
        $pdo->failOn = '';
        expect_true($failed); expect_same($before, is_dir($dir) ? count(glob($dir . '/*')) : 0, 'no leftover file');
    } finally { @unlink($src); if ($pdo->inTransaction()) { $pdo->rollBack(); } }
});
test(XI, 'a scan file that was changed after upload is detected and not opened', function () {
    sandboxed_archive(function (PDO $pdo) {
        $s = scan_find($pdo, new_scan($pdo)); $path = storage_safe_path($s['storage_location']);
        chmod($path, 0666); file_put_contents($path, '%PDF-1.4 tampered');
        expect_true(str_contains(violation(fn() => scan_verified_path($s)), 'checksum'));
    });
});
test(XI, 'only a SIGNED document can be archived; the page range must fit the scan', function () {
    sandboxed_archive(function (PDO $pdo) {
        $scan = new_scan($pdo, 4); $unsigned = printed_doc($pdo); $signed = signed_doc($pdo);
        expect_true(str_contains(violation(fn() => archive_create($pdo, $scan, $unsigned, 1, 2, false, TEST_USER)), 'signed'), 'not signed');
        expect_true(str_contains(violation(fn() => archive_create($pdo, $scan, 999999, 1, 2, false, TEST_USER)), 'Choose the document'));
        expect_true(str_contains(violation(fn() => archive_create($pdo, 999999, $signed, 1, 2, false, TEST_USER)), 'Choose the scan'));
        foreach ([[0, 2], [3, 2], [1, 5]] as [$a, $b]) { expect_true(violation(fn() => archive_create($pdo, $scan, $signed, $a, $b, false, TEST_USER)) !== '', "range $a-$b"); }
        expect_same(0, active_count($pdo, $signed), 'refusals saved nothing');
        $id = archive_create($pdo, $scan, $signed, 2, 3, false, TEST_USER);
        $a = archive_find($pdo, $id);
        expect_same('active', $a['archive_status']); expect_same(2, (int)$a['page_start']); expect_same(3, (int)$a['page_end']); expect_same('Dev Staff One', $a['created_by_name']);
        expect_same(null, archive_metadata_find($pdo, $id), 'no details yet: nothing is copied from the register');
    });
});
test(XI, 'one active archive per document for now; one scan may hold several documents; overlaps need confirmation', function () {
    sandboxed_archive(function (PDO $pdo) {
        $scan = new_scan($pdo, 6); $d1 = signed_doc($pdo); $d2 = signed_doc($pdo); $d3 = signed_doc($pdo);
        archive_create($pdo, $scan, $d1, 1, 2, false, TEST_USER);
        expect_true(str_contains(violation(fn() => archive_create($pdo, $scan, $d1, 3, 4, false, TEST_USER)), 'already has an active archive'), 'second active archive for the same document');
        archive_create($pdo, $scan, $d2, 3, 4, false, TEST_USER);                                  // another document, same scan, other pages
        expect_same(2, count(array_filter(scan_archives($pdo, $scan), fn($r) => $r['archive_status'] === 'active')), 'two documents in one scan');
        expect_same('overlap', violation(fn() => archive_create($pdo, $scan, $d3, 2, 3, false, TEST_USER)), 'overlapping pages need confirmation');
        expect_same(0, active_count($pdo, $d3));
        archive_create($pdo, $scan, $d3, 2, 3, true, TEST_USER);
        expect_same(1, active_count($pdo, $d3), 'confirmed overlap is accepted');
    });
});
test(XI, 'archiving is allowed after the request is completed (the archive is separate from the request)', function () {
    sandboxed_archive(function (PDO $pdo) {
        $rid = new_request($pdo); $doc = signed_doc($pdo, $rid); $scan = new_scan($pdo, 2);
        request_complete($pdo, $rid, TEST_USER);
        expect_same('completed', request_find($pdo, $rid)['request_status']);
        expect_true(archive_create($pdo, $scan, $doc, 1, 2, false, TEST_USER) > 0);
    });
});
test(XI, 'the "ready to archive" list shows signed documents without an active archive', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); $draft = draft_doc($pdo);
        $ids = fn() => array_map(fn($d) => (int)$d['request_document_id'], archivable_documents($pdo));
        expect_true(in_array($doc, $ids(), true), 'signed and not archived'); expect_true(!in_array($draft, $ids(), true), 'drafts are not listed');
        $scan = new_scan($pdo, 2); $a = archive_create($pdo, $scan, $doc, 1, 1, false, TEST_USER);
        expect_true(!in_array($doc, $ids(), true), 'archived documents leave the list');
        archive_supersede($pdo, $a, new_scan($pdo, 2), 1, 2, 'Rescanned', false, TEST_USER);
        expect_true(!in_array($doc, $ids(), true), 'still not listed after a replacement (the new record is active)');
    });
});
test(XI, 'replacing an archive keeps the old record as superseded with who, when and why; the new one starts without details', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); $s1 = new_scan($pdo, 3); $s2 = new_scan($pdo, 5);
        $old = archive_create($pdo, $s1, $doc, 1, 2, false, TEST_USER);
        archive_metadata_save($pdo, $old, ['official_document_number' => 'ZZ-OLD', 'register_series_year' => '2026'], TEST_USER);
        expect_true(str_contains(violation(fn() => archive_supersede($pdo, $old, $s2, 1, 2, '   ', false, TEST_USER)), 'Explain why'));
        expect_true(str_contains(violation(fn() => archive_supersede($pdo, $old, $s2, 1, 9, 'Rescan', false, TEST_USER)), 'only has 5'), 'range checked against the NEW scan');
        expect_true(str_contains(violation(fn() => archive_supersede($pdo, $old, 999999, 1, 2, 'Rescan', false, TEST_USER)), 'new scan'));
        expect_same('active', archive_find($pdo, $old)['archive_status'], 'refusals changed nothing');
        $new = archive_supersede($pdo, $old, $s2, 3, 5, '  Original was blurry  ', false, TEST_USER);
        $o = archive_find($pdo, $old); $n = archive_find($pdo, $new);
        expect_same('superseded', $o['archive_status']); expect_same('Original was blurry', $o['supersede_reason']); expect_same('Dev Staff One', $o['superseded_by_name']); expect_true($o['superseded_at'] !== null);
        expect_same('active', $n['archive_status']); expect_same($s2, (int)$n['scanned_file_id']); expect_same(1, active_count($pdo, $doc), 'exactly one active record');
        expect_same(null, archive_metadata_find($pdo, $new), 'the new record needs its own details and verification');
        expect_same('ZZ-OLD', archive_metadata_find($pdo, $old)['official_document_number'], 'the old record keeps its details');
        expect_same(2, count(archives_for_document($pdo, $doc)), 'both records are kept');
        expect_true(str_contains(violation(fn() => archive_supersede($pdo, $old, $s2, 1, 2, 'again', false, TEST_USER)), 'already replaced'));
        expect_true(str_contains(violation(fn() => archive_metadata_correct($pdo, $old, ['official_document_number' => 'ZZ-X'], 'late', TEST_USER)), 'replaced'), 'a superseded record is read-only');
        expect_true(str_contains(violation(fn() => archive_metadata_verify($pdo, $old, 1)), 'replaced'));
    });
});
test(XI, 'archive details: need at least one detail, recorded once, corrected only with a reason, before and after kept', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); $a = archive_create($pdo, new_scan($pdo, 2), $doc, 1, 2, false, TEST_USER);
        expect_true(str_contains(violation(fn() => archive_metadata_save($pdo, $a, [], TEST_USER)), 'at least one'));
        archive_metadata_save($pdo, $a, ['document_date' => '2026-11-12', 'official_document_number' => 'ZZ-77', 'register_book_number' => '3', 'register_page_number' => '10', 'register_series_year' => '2026'], TEST_USER);
        $m = archive_metadata_find($pdo, $a);
        expect_same('pending', $m['verification_status']); expect_same(null, $m['verified_by']); expect_same('ZZ-77', $m['official_document_number']); expect_same('2026-11-12', $m['document_date']);
        expect_true(str_contains(violation(fn() => archive_metadata_save($pdo, $a, ['register_book_number' => '9'], TEST_USER)), 'already recorded'));
        $new = ['document_date' => '2026-11-12', 'official_document_number' => 'ZZ-77', 'register_book_number' => '3', 'register_page_number' => '11', 'register_series_year' => '2026'];
        expect_true(str_contains(violation(fn() => archive_metadata_correct($pdo, $a, $new, '  ', TEST_USER)), 'Explain why'));
        expect_true(str_contains(violation(fn() => archive_metadata_correct($pdo, $a, ['page' => 'x'] + ['document_date' => '2026-11-12', 'official_document_number' => 'ZZ-77', 'register_book_number' => '3', 'register_page_number' => '10', 'register_series_year' => '2026'], 'same', TEST_USER)), 'Nothing was changed'));
        archive_metadata_correct($pdo, $a, $new, 'Page misread', TEST_USER);
        $c = archive_metadata_changes_list($pdo, (int)$m['archive_metadata_id']);
        expect_same(1, count($c)); expect_same('10', $c[0]['previous_page_number']); expect_same('11', $c[0]['new_page_number']); expect_same('Page misread', $c[0]['reason']); expect_same('Dev Staff One', $c[0]['changed_by_name']);
        expect_same('11', archive_metadata_find($pdo, $a)['register_page_number']);
    });
});
test(XI, 'verification: only the Managing Attorney, only with details recorded; a correction needs verification again', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); $a = archive_create($pdo, new_scan($pdo, 2), $doc, 1, 1, false, TEST_USER);
        expect_true(str_contains(violation(fn() => archive_metadata_verify($pdo, $a, 1)), 'Record the archive details'), 'nothing to verify yet');
        archive_metadata_save($pdo, $a, ['official_document_number' => 'ZZ-88'], TEST_USER);
        expect_true(str_contains(violation(fn() => archive_metadata_verify($pdo, $a, TEST_USER)), 'Only the Managing Attorney'), 'staff cannot verify');
        expect_same('pending', archive_metadata_find($pdo, $a)['verification_status']);
        archive_metadata_verify($pdo, $a, 1);
        $m = archive_metadata_find($pdo, $a);
        expect_same('verified', $m['verification_status']); expect_same(1, (int)$m['verified_by']); expect_same('Dev Attorney', $m['verified_by_name']); expect_true($m['verified_at'] !== null);
        expect_true(str_contains(violation(fn() => archive_metadata_verify($pdo, $a, 1)), 'already verified'));
        archive_metadata_correct($pdo, $a, ['official_document_number' => 'ZZ-89'], 'Typo', TEST_USER);
        $m = archive_metadata_find($pdo, $a);
        expect_same('pending', $m['verification_status'], 'a correction resets verification'); expect_same(null, $m['verified_by']); expect_same(null, $m['verified_at']);
        archive_metadata_verify($pdo, $a, 1); expect_same('verified', archive_metadata_find($pdo, $a)['verification_status']);
    });
});
test(XI, 'the archive details never change the notarial registration (and the registration never changes them)', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); document_registration_save($pdo, $doc, ['official_document_number' => 'ZZ-REG', 'register_page_number' => '1'], TEST_USER);
        $a = archive_create($pdo, new_scan($pdo, 2), $doc, 1, 1, false, TEST_USER);
        archive_metadata_save($pdo, $a, ['official_document_number' => 'ZZ-SCAN', 'register_page_number' => '2'], TEST_USER);
        $reg = document_registration_find($pdo, $doc);
        expect_same('ZZ-REG', $reg['official_document_number']); expect_same('1', $reg['register_page_number']); expect_same('ZZ-SCAN', archive_metadata_find($pdo, $a)['official_document_number']);
        document_registration_correct($pdo, $doc, ['official_document_number' => 'ZZ-REG2', 'register_page_number' => '1'], 'fix', null, TEST_USER);
        expect_same('ZZ-SCAN', archive_metadata_find($pdo, $a)['official_document_number'], 'archive details untouched by a register correction');
    });
});
test(XI, 'the Attorney cannot upload, link, replace or type archive details; staff cannot verify', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); $scan = new_scan($pdo, 2); $a = archive_create($pdo, $scan, $doc, 1, 1, false, TEST_USER);
        archive_metadata_save($pdo, $a, ['official_document_number' => 'ZZ-P'], TEST_USER);
        $src = temp_file(fake_pdf(1) . 'perm');
        try {
            $doc2 = signed_doc($pdo);
            $before = [(int)$pdo->query('SELECT COUNT(*) FROM scanned_files')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM archived_documents')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM archive_metadata_changes')->fetchColumn()];
            foreach ([
                'scan_store' => fn() => scan_store($pdo, $src, 'x.pdf', false, null, false, 1),
                'archive_create' => fn() => archive_create($pdo, $scan, $doc2, 1, 1, false, 1),
                'archive_supersede' => fn() => archive_supersede($pdo, $a, $scan, 1, 1, 'x', false, 1),
                'metadata_save' => fn() => archive_metadata_save($pdo, $a, ['register_book_number' => '1'], 1),
                'metadata_correct' => fn() => archive_metadata_correct($pdo, $a, ['official_document_number' => 'ZZ-Q'], 'x', 1),
            ] as $name => $fn) { expect_true(str_contains(violation($fn), 'Only Office Staff'), "$name must refuse the Attorney"); }
            expect_same($before, [(int)$pdo->query('SELECT COUNT(*) FROM scanned_files')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM archived_documents')->fetchColumn(), (int)$pdo->query('SELECT COUNT(*) FROM archive_metadata_changes')->fetchColumn()], 'nothing saved');
        } finally { @unlink($src); }
    });
});
test(XI, 'search: scans by file name, archive records by document, file name, Doc. No. and verification state', function () {
    sandboxed_archive(function (PDO $pdo) {
        $doc = signed_doc($pdo); $scan = new_scan($pdo, 2, 'zzq-unique-name.pdf'); $a = archive_create($pdo, $scan, $doc, 1, 2, false, TEST_USER);
        expect_same([$scan], array_map(fn($r) => (int)$r['scanned_file_id'], scans_search($pdo, 'zzq-unique', 1)['rows']));
        $find = fn(array $f) => array_map(fn($r) => (int)$r['archived_document_id'], archive_records_search($pdo, $f + ['q' => 'zzq-unique'], 1, 50)['rows']);
        expect_same([$a], $find(['status' => 'active'])); expect_same([$a], $find(['verification' => 'none'])); expect_same([], $find(['verification' => 'pending']));
        archive_metadata_save($pdo, $a, ['official_document_number' => 'ZZ-S1'], TEST_USER);
        expect_same([$a], $find(['verification' => 'pending'])); expect_same([], $find(['verification' => 'none']));
        archive_metadata_verify($pdo, $a, 1); expect_same([$a], $find(['verification' => 'verified']));
        $new = archive_supersede($pdo, $a, new_scan($pdo, 2, 'zzq-unique-2.pdf'), 1, 1, 'Rescan', false, TEST_USER);
        expect_same([$a], $find(['status' => 'superseded'])); expect_same(['active' => $new], ['active' => $find(['status' => 'active'])[0]]);
        expect_true(in_array($a, $find(['status' => 'all']), true) && in_array($new, $find(['status' => 'all']), true));
        $byDocNo = archive_records_search($pdo, ['q' => 'ZZ-S1', 'status' => 'all'], 1, 50)['rows'];
        expect_same([$a], array_map(fn($r) => (int)$r['archived_document_id'], $byDocNo), 'found by the typed Doc. No.');
    });
});
test(XI, 'sample data: the sample scan is intact and the signed sample is archived with verified details', function () {
    $pdo = db();
    expect_true(scan_verified_path(scan_find($pdo, 1)) !== '', 'sample scan file matches its checksum');
    $a = archive_find($pdo, 1);
    expect_same('active', $a['archive_status']); expect_same(4, (int)$a['request_document_id']); expect_same(1, (int)$a['page_start']); expect_same(2, (int)$a['page_end']);
    $m = archive_metadata_find($pdo, 1); expect_same('verified', $m['verification_status']); expect_same('1024', $m['official_document_number']);
});
