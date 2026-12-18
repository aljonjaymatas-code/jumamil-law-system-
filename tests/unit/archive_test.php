<?php
// UNIT TESTS for Scans and Archive: file checks, page counting, page ranges and the details form. No database needed.
const AU = 'Unit (archive)';

/** A fake PDF with N page objects. Enough for the page-count check; not meant to be opened in a viewer. */
function fake_pdf(int $pages, bool $hidePages = false): string
{
    $s = "%PDF-1.4\n1 0 obj << /Type /Catalog /Pages 2 0 R >> endobj\n2 0 obj << /Type /Pages /Count $pages >> endobj\n";
    if (!$hidePages) { for ($i = 0; $i < $pages; $i++) { $s .= ($i + 3) . " 0 obj << /Type /Page /Parent 2 0 R >> endobj\n"; } }
    return $s . "%%EOF\n";
}
function temp_file(string $content, string $ext = '.pdf'): string
{
    $p = sys_get_temp_dir() . '/jl-test-' . bin2hex(random_bytes(4)) . $ext; file_put_contents($p, $content); return $p;
}

test(AU, 'upload name: only the file name is kept, control characters removed, long names cut, empty becomes scan.pdf', function () {
    expect_same('deed.pdf', clean_upload_name('C:\\Users\\Ana\\Documents\\deed.pdf'));
    expect_same('deed.pdf', clean_upload_name('/etc/../tmp/deed.pdf'));
    expect_same('a.pdf', clean_upload_name("a\x00\x07.pdf"));
    expect_same('scan.pdf', clean_upload_name('   '));
    expect_same(255, mb_strlen(clean_upload_name(str_repeat('x', 400) . '.pdf')));
});
test(AU, 'PDF check: needs the %PDF- header', function () {
    $good = temp_file(fake_pdf(1)); $text = temp_file('hello', '.pdf'); $empty = temp_file('', '.pdf');
    try { expect_true(looks_like_pdf($good)); expect_same(false, looks_like_pdf($text)); expect_same(false, looks_like_pdf($empty)); expect_same(false, looks_like_pdf('/no/such/file.pdf')); }
    finally { @unlink($good); @unlink($text); @unlink($empty); }
});
test(AU, 'page counting: counts pages, ignores the page-tree object, gives 0 when pages are hidden', function () {
    $three = temp_file(fake_pdf(3)); $hidden = temp_file(fake_pdf(5, true));
    try { expect_same(3, pdf_page_count($three)); expect_same(0, pdf_page_count($hidden)); expect_same(0, pdf_page_count('/no/such/file.pdf')); }
    finally { @unlink($three); @unlink($hidden); }
});
test(AU, 'file sizes are shown in plain words', function () {
    expect_same('500 bytes', human_size(500)); expect_same('2 KB', human_size(2048)); expect_same('1.5 MB', human_size(1572864));
});
test(AU, 'page range: first <= last <= pages in the scan', function () {
    expect_same(null, archive_range_error(1, 1, 1)); expect_same(null, archive_range_error(2, 4, 4));
    expect_true(archive_range_error(0, 1, 4) !== null, 'zero'); expect_true(archive_range_error(3, 2, 4) !== null, 'backwards');
    expect_true(str_contains(archive_range_error(1, 5, 4), 'only has 4 pages'), 'beyond the scan');
    expect_true(str_contains(archive_range_error(1, 2, 1), 'only has 1 page.'), 'singular');
});
test(AU, 'archive details form: at least one detail, a real date that is not in the future, same limits as the register fields', function () {
    expect_true(isset(archive_metadata_validate([])['errors']['_fields']));
    $ok = archive_metadata_validate(['document_date' => '2026-11-12', 'official_document_number' => ' 1024 ', 'register_book_number' => '', 'register_page_number' => '53', 'register_series_year' => '2026']);
    expect_same([], $ok['errors']); expect_same('2026-11-12', $ok['data']['document_date']); expect_same('1024', $ok['data']['official_document_number']); expect_same(null, $ok['data']['register_book_number']);
    expect_same([], archive_metadata_validate(['document_date' => '2026-11-12'])['errors'], 'a date alone is enough');
    expect_same([], archive_metadata_validate(['register_page_number' => '5'])['errors'], 'a number alone is enough');
    foreach (['2026-02-31', 'yesterday', '12/11/2026', date('Y-m-d', strtotime('+1 day')), '1800-01-01'] as $bad) { expect_true(isset(archive_metadata_validate(['document_date' => $bad, 'register_book_number' => '1'])['errors']['document_date']), $bad); }
    expect_true(isset(archive_metadata_validate(['official_document_number' => str_repeat('1', 101)])['errors']['official_document_number']));
});
test(AU, 'badges: active/replaced and verification state have readable labels', function () {
    expect_true(str_contains(archive_status_badge('active'), 'Active')); expect_true(str_contains(archive_status_badge('superseded'), 'Superseded'));
    expect_true(str_contains(archive_verification_badge('verified'), 'Verified')); expect_true(str_contains(archive_verification_badge('pending'), 'Needs verification')); expect_true(str_contains(archive_verification_badge(null), 'No details yet'));
});
