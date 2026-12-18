<?php
/**
 * Everything the Scans and Archive module needs from the database.
 * A SCAN is an original uploaded PDF: stored unchanged and never modified.
 * An ARCHIVE links a page range of a scan to one signed document. The details typed in about it (ARCHIVE METADATA) are separate from
 * the notarial registration record and must be verified by a person. No OCR is used.
 */
require_once __DIR__ . '/../documents/functions.php';

const SCANS_PER_PAGE = 10;
const SCAN_MAX_BYTES = 25 * 1024 * 1024;               // 25 MB per scan (screen limit; also check upload_max_filesize in php.ini)
const SCAN_NAME_MAX = 255;
const ARCHIVE_META_FIELDS = REGISTRATION_FIELDS;       // Doc. No., Book No., Page No., Series of: same four free-text fields as the register
const ARCHIVE_REASON_MAX = 1000;

// ---------------------------------------------------------------- small helpers
/** A safe name to SHOW for an uploaded file (never used to store it). */
function clean_upload_name(string $name): string
{
    $name = str_replace('\\', '/', $name);
    $name = basename($name);
    $name = preg_replace('/[\x00-\x1F\x7F]/u', '', $name) ?? '';
    $name = trim($name);
    if (mb_strlen($name) > SCAN_NAME_MAX) { $name = mb_substr($name, 0, SCAN_NAME_MAX); }
    return $name !== '' ? $name : 'scan.pdf';
}

function looks_like_pdf(string $path): bool
{
    $h = @fopen($path, 'rb');
    if (!$h) { return false; }
    $head = fread($h, 1024);
    fclose($h);
    return is_string($head) && str_contains(substr($head, 0, 1024), '%PDF-');
}

/** Best-effort page count: counts "/Type /Page" objects. Returns 0 when the file hides them (compressed PDFs): then the person must type it. */
function pdf_page_count(string $path): int
{
    $data = @file_get_contents($path, false, null, 0, SCAN_MAX_BYTES + 1);
    if ($data === false) { return 0; }
    return preg_match_all('#/Type\s*/Page(?![A-Za-z])#', $data);
}

function human_size(int $bytes): string
{
    if ($bytes >= 1048576) { return number_format($bytes / 1048576, 1) . ' MB'; }
    if ($bytes >= 1024) { return number_format($bytes / 1024, 0) . ' KB'; }
    return $bytes . ' bytes';
}

function archive_status_badge(string $status): string
{
    return $status === 'active' ? '<span class="badge badge--success">Active</span>' : '<span class="badge badge--secondary">Superseded</span>';
}
function archive_verification_badge(?string $status): string
{
    return match ($status) {
        'verified' => '<span class="badge badge--success">Verified</span>',
        'pending'  => '<span class="badge badge--warning">Needs verification</span>',
        default    => '<span class="badge badge--secondary">No details yet</span>',
    };
}

// ---------------------------------------------------------------- scans
function scans_search(PDO $pdo, string $q, int $page, int $perPage = SCANS_PER_PAGE): array
{
    $where = []; $params = [];
    foreach (search_words($q) as $w) { $where[] = '(s.original_filename LIKE ? OR u.full_name LIKE ?)'; $like = '%' . like_escape($w) . '%'; array_push($params, $like, $like); }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $count = $pdo->prepare("SELECT COUNT(*) FROM scanned_files s JOIN users u ON u.user_id = s.uploaded_by $whereSql");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    $sql = "SELECT s.scanned_file_id, s.original_filename, s.file_size, s.page_count, s.uploaded_at, u.full_name AS uploaded_by_name,
                   (SELECT COUNT(*) FROM archived_documents a WHERE a.scanned_file_id = s.scanned_file_id AND a.archive_status = 'active') AS active_count
              FROM scanned_files s JOIN users u ON u.user_id = s.uploaded_by $whereSql
             ORDER BY s.uploaded_at DESC, s.scanned_file_id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)(($page - 1) * $perPage);
    $stmt = $pdo->prepare($sql); $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function scan_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT s.*, u.full_name AS uploaded_by_name FROM scanned_files s JOIN users u ON u.user_id = s.uploaded_by WHERE s.scanned_file_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

/** All scans for choosing in a list (newest first). */
function scans_for_select(PDO $pdo): array
{
    return $pdo->query('SELECT scanned_file_id, original_filename, page_count FROM scanned_files ORDER BY uploaded_at DESC, scanned_file_id DESC LIMIT 300')->fetchAll();
}

/** Other scans with exactly the same file content (same checksum). Only used for a warning. */
function scan_duplicates(PDO $pdo, string $checksum, int $excludeId = 0): array
{
    $stmt = $pdo->prepare('SELECT scanned_file_id, original_filename, uploaded_at FROM scanned_files WHERE checksum = ? AND scanned_file_id <> ? ORDER BY scanned_file_id LIMIT 5');
    $stmt->execute([$checksum, $excludeId]);
    return $stmt->fetchAll();
}

/**
 * Save an uploaded scan. Checks it is a real PDF, sizes it, stores the ORIGINAL unchanged under a random name, records its checksum.
 * $enteredPages: what the person typed (null = detect). If the file clearly has a different number of pages, $confirmMismatch must be true.
 * Returns ['scan_id' => ..., 'duplicates' => [...]].
 */
function scan_store(PDO $pdo, string $tmpPath, string $originalName, bool $isUpload, ?int $enteredPages, bool $confirmMismatch, int $userId, int $maxBytes = SCAN_MAX_BYTES): array
{
    assert_can($pdo, $userId, 'archive.manage');
    $name = clean_upload_name($originalName);
    if (!preg_match('/\.pdf$/i', $name)) { throw new RuleViolation('Only PDF files can be uploaded as scans.'); }
    $size = @filesize($tmpPath);
    if ($size === false || $size <= 0) { throw new RuleViolation('The file is empty.'); }
    if ($size > $maxBytes) { throw new RuleViolation('The file is too large (maximum ' . human_size($maxBytes) . ').'); }
    if (!looks_like_pdf($tmpPath)) { throw new RuleViolation('This does not look like a PDF file.'); }

    $detected = pdf_page_count($tmpPath);
    if ($enteredPages !== null && $enteredPages < 1) { throw new RuleViolation('The number of pages must be at least 1.'); }
    if ($enteredPages === null) {
        if ($detected < 1) { throw new RuleViolation('The number of pages could not be detected. Type how many pages the scan has.'); }
        $pages = $detected;
    } else {
        if ($enteredPages > 5000) { throw new RuleViolation('The number of pages is not realistic. Check it.'); }
        if ($detected > 0 && $detected !== $enteredPages && !$confirmMismatch) {
            throw new RuleViolation("The file seems to have $detected page" . ($detected === 1 ? '' : 's') . ", but you entered $enteredPages. Correct the number, or tick “I checked the page count” to keep yours.");
        }
        $pages = $enteredPages;
    }

    $location = sprintf('scans/%s/%s.pdf', gmdate('Y/m'), bin2hex(random_bytes(12)));
    $stored = storage_store_file($tmpPath, $location, $isUpload);
    try {
        $pdo->prepare('INSERT INTO scanned_files (original_filename, storage_location, checksum, file_size, page_count, uploaded_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$name, $location, $stored['sha256'], $stored['size'], $pages, $userId]);
        $id = (int)$pdo->lastInsertId();
        log_activity($pdo, $userId, 'scan.uploaded', "Scan #$id uploaded ($name, $pages page" . ($pages === 1 ? '' : 's') . ')', 'scanned_files', $id);
    } catch (Throwable $e) {
        storage_delete($location);                                   // never keep a file that has no database record
        throw $e;
    }
    return ['scan_id' => $id, 'duplicates' => scan_duplicates($pdo, $stored['sha256'], $id)];
}

/** The path of a scan's file, but only if it still matches the checksum saved at upload. Throws RuleViolation otherwise. */
function scan_verified_path(array $scan): string
{
    $path = storage_safe_path((string)$scan['storage_location']);
    if ($path === null) { throw new RuleViolation('The stored scan file could not be found. Please contact the administrator.'); }
    if (!hash_equals(strtolower((string)$scan['checksum']), hash_file('sha256', $path))) {
        throw new RuleViolation('The stored scan does not match its recorded checksum, so it was not opened. Please contact the administrator.');
    }
    return $path;
}

// ---------------------------------------------------------------- archived documents
/** Signed documents that have no ACTIVE archive yet: the work still to do. */
function archivable_documents(PDO $pdo): array
{
    return $pdo->query(
        "SELECT d.request_document_id, d.document_title, d.request_id, dt.type_name, d.updated_at
           FROM request_documents d JOIN document_types dt ON dt.document_type_id = d.document_type_id
          WHERE d.document_status = 'signed_executed'
            AND NOT EXISTS (SELECT 1 FROM archived_documents a WHERE a.request_document_id = d.request_document_id AND a.archive_status = 'active')
          ORDER BY d.updated_at DESC, d.request_document_id DESC LIMIT 300"
    )->fetchAll();
}

function archive_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare(
        'SELECT a.*, d.document_title, d.document_status, d.request_id, dt.type_name, s.original_filename, s.page_count, s.storage_location, s.checksum,
                cu.full_name AS created_by_name, su.full_name AS superseded_by_name
           FROM archived_documents a
           JOIN request_documents d ON d.request_document_id = a.request_document_id
           JOIN document_types dt ON dt.document_type_id = d.document_type_id
           JOIN scanned_files s ON s.scanned_file_id = a.scanned_file_id
           JOIN users cu ON cu.user_id = a.created_by
      LEFT JOIN users su ON su.user_id = a.superseded_by_user_id
          WHERE a.archived_document_id = ?'
    );
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function archive_active_for_document(PDO $pdo, int $docId): ?array
{
    $stmt = $pdo->prepare("SELECT archived_document_id FROM archived_documents WHERE request_document_id = ? AND archive_status = 'active' LIMIT 1");
    $stmt->execute([$docId]);
    $id = $stmt->fetchColumn();
    return $id ? archive_find($pdo, (int)$id) : null;
}

/** Every archive record of a document (active and superseded), newest first. */
function archives_for_document(PDO $pdo, int $docId): array
{
    $stmt = $pdo->prepare('SELECT a.archived_document_id, a.archive_status, a.page_start, a.page_end, a.created_at, a.superseded_at, a.supersede_reason,
                                  s.scanned_file_id, s.original_filename, m.verification_status
                             FROM archived_documents a JOIN scanned_files s ON s.scanned_file_id = a.scanned_file_id
                        LEFT JOIN archive_metadata m ON m.archived_document_id = a.archived_document_id
                            WHERE a.request_document_id = ? ORDER BY a.archived_document_id DESC');
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

function scan_archives(PDO $pdo, int $scanId): array
{
    $stmt = $pdo->prepare('SELECT a.archived_document_id, a.archive_status, a.page_start, a.page_end, d.request_document_id, d.document_title, m.verification_status
                             FROM archived_documents a JOIN request_documents d ON d.request_document_id = a.request_document_id
                        LEFT JOIN archive_metadata m ON m.archived_document_id = a.archived_document_id
                            WHERE a.scanned_file_id = ? ORDER BY a.page_start, a.archived_document_id');
    $stmt->execute([$scanId]);
    return $stmt->fetchAll();
}

/** Archive records for the list: filters q, status (active|superseded|all), verification (all|none|pending|verified). */
function archive_records_search(PDO $pdo, array $f, int $page, int $perPage = SCANS_PER_PAGE): array
{
    $where = []; $params = [];
    foreach (search_words((string)($f['q'] ?? '')) as $w) {
        $like = '%' . like_escape($w) . '%';
        $where[] = '(d.document_title LIKE ? OR s.original_filename LIKE ? OR m.official_document_number LIKE ? OR d.request_id = ?)';
        array_push($params, $like, $like, $like, ctype_digit($w) ? (int)$w : 0);
    }
    $status = $f['status'] ?? 'active';
    if (in_array($status, ['active', 'superseded'], true)) { $where[] = 'a.archive_status = ?'; $params[] = $status; }
    $ver = $f['verification'] ?? 'all';
    if ($ver === 'none') { $where[] = 'm.archive_metadata_id IS NULL'; }
    elseif (in_array($ver, ['pending', 'verified'], true)) { $where[] = 'm.verification_status = ?'; $params[] = $ver; }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $from = 'FROM archived_documents a JOIN request_documents d ON d.request_document_id = a.request_document_id JOIN scanned_files s ON s.scanned_file_id = a.scanned_file_id
             LEFT JOIN archive_metadata m ON m.archived_document_id = a.archived_document_id';
    $count = $pdo->prepare("SELECT COUNT(*) $from $whereSql"); $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, $page), $pages);
    $stmt = $pdo->prepare("SELECT a.archived_document_id, a.archive_status, a.page_start, a.page_end, a.created_at, d.request_document_id, d.document_title, d.request_id,
                                  s.scanned_file_id, s.original_filename, m.verification_status, m.official_document_number
                           $from $whereSql ORDER BY a.created_at DESC, a.archived_document_id DESC LIMIT " . (int)$perPage . ' OFFSET ' . (int)(($page - 1) * $perPage));
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

/** Check a page range against the scan. Returns an error message or null. */
function archive_range_error(int $start, int $end, int $pageCount): ?string
{
    if ($start < 1 || $end < 1) { return 'Enter the first and last page of the document.'; }
    if ($end < $start) { return 'The last page cannot be before the first page.'; }
    if ($end > $pageCount) { return "The scan only has $pageCount page" . ($pageCount === 1 ? '' : 's') . '.'; }
    return null;
}

/** Active archives on the same scan whose pages overlap this range. */
function archive_overlaps(PDO $pdo, int $scanId, int $start, int $end, int $excludeArchiveId = 0): array
{
    $stmt = $pdo->prepare("SELECT a.archived_document_id, a.page_start, a.page_end, d.document_title
                             FROM archived_documents a JOIN request_documents d ON d.request_document_id = a.request_document_id
                            WHERE a.scanned_file_id = ? AND a.archive_status = 'active' AND a.archived_document_id <> ? AND a.page_start <= ? AND a.page_end >= ?");
    $stmt->execute([$scanId, $excludeArchiveId, $end, $start]);
    return $stmt->fetchAll();
}

/** Link a page range of a scan to a signed document. PROVISIONAL (A20): one active archive per document; use "replace" for a rescan. */
function archive_create(PDO $pdo, int $scanId, int $docId, int $start, int $end, bool $confirmOverlap, int $userId): int
{
    assert_can($pdo, $userId, 'archive.manage');
    return in_transaction($pdo, function () use ($pdo, $scanId, $docId, $start, $end, $confirmOverlap, $userId) {
        $d = $pdo->prepare('SELECT document_status, document_title FROM request_documents WHERE request_document_id = ? FOR UPDATE');
        $d->execute([$docId]);
        $doc = $d->fetch();
        if (!$doc) { throw new RuleViolation('Choose the document to archive.'); }
        if ($doc['document_status'] !== 'signed_executed') { throw new RuleViolation('Only a signed (executed) document can be archived.'); }
        $scan = scan_find($pdo, $scanId);
        if (!$scan) { throw new RuleViolation('Choose the scan.'); }
        if (archive_active_for_document($pdo, $docId)) { throw new RuleViolation('This document already has an active archive. Use “Replace archive” to rescan it.'); }
        if ($err = archive_range_error($start, $end, (int)$scan['page_count'])) { throw new RuleViolation($err); }
        $over = archive_overlaps($pdo, $scanId, $start, $end);
        if ($over && !$confirmOverlap) { throw new RuleViolation('overlap'); }
        $pdo->prepare('INSERT INTO archived_documents (scanned_file_id, request_document_id, page_start, page_end, archive_status, created_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$scanId, $docId, $start, $end, 'active', $userId]);
        $id = (int)$pdo->lastInsertId();
        log_activity($pdo, $userId, 'archive.created', "Document #$docId archived from scan #$scanId, pages $start-$end", 'archived_documents', $id);
        return $id;
    });
}

/**
 * Replace an archive (a rescan): the old record is kept as "superseded" with who, when and why, and a new ACTIVE record is created.
 * The new record has no archive details yet; they must be entered and verified again. The reason is required.
 */
function archive_supersede(PDO $pdo, int $archiveId, int $newScanId, int $start, int $end, string $reason, bool $confirmOverlap, int $userId): int
{
    assert_can($pdo, $userId, 'archive.manage');
    return in_transaction($pdo, function () use ($pdo, $archiveId, $newScanId, $start, $end, $reason, $confirmOverlap, $userId) {
        $o = $pdo->prepare('SELECT archived_document_id, request_document_id, archive_status FROM archived_documents WHERE archived_document_id = ? FOR UPDATE');
        $o->execute([$archiveId]);
        $old = $o->fetch();
        if (!$old) { throw new RuleViolation('The archive record does not exist.'); }
        if ($old['archive_status'] !== 'active') { throw new RuleViolation('This archive record was already replaced.'); }
        $reason = trim($reason);
        if ($reason === '') { throw new RuleViolation('Explain why the archive is being replaced.'); }
        if (mb_strlen($reason) > ARCHIVE_REASON_MAX) { throw new RuleViolation('The reason is too long (maximum ' . ARCHIVE_REASON_MAX . ' characters).'); }
        $scan = scan_find($pdo, $newScanId);
        if (!$scan) { throw new RuleViolation('Choose the new scan.'); }
        if ($err = archive_range_error($start, $end, (int)$scan['page_count'])) { throw new RuleViolation($err); }
        $over = archive_overlaps($pdo, $newScanId, $start, $end, $archiveId);
        if ($over && !$confirmOverlap) { throw new RuleViolation('overlap'); }
        $pdo->prepare("UPDATE archived_documents SET archive_status = 'superseded', superseded_by_user_id = ?, superseded_at = UTC_TIMESTAMP(6), supersede_reason = ? WHERE archived_document_id = ?")
            ->execute([$userId, $reason, $archiveId]);
        $pdo->prepare('INSERT INTO archived_documents (scanned_file_id, request_document_id, page_start, page_end, archive_status, created_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$newScanId, $old['request_document_id'], $start, $end, 'active', $userId]);
        $newId = (int)$pdo->lastInsertId();
        log_activity($pdo, $userId, 'archive.superseded', "Archive #$archiveId replaced by #$newId for document #{$old['request_document_id']}", 'archived_documents', $newId);
        return $newId;
    });
}

// ---------------------------------------------------------------- archive details (metadata) and verification
function archive_metadata_find(PDO $pdo, int $archiveId): ?array
{
    $stmt = $pdo->prepare('SELECT m.*, u.full_name AS verified_by_name FROM archive_metadata m LEFT JOIN users u ON u.user_id = m.verified_by WHERE m.archived_document_id = ?');
    $stmt->execute([$archiveId]);
    return $stmt->fetch() ?: null;
}

function archive_metadata_changes_list(PDO $pdo, int $metadataId): array
{
    $stmt = $pdo->prepare('SELECT c.*, u.full_name AS changed_by_name FROM archive_metadata_changes c JOIN users u ON u.user_id = c.changed_by
                            WHERE c.archive_metadata_id = ? ORDER BY c.changed_at, c.change_id');
    $stmt->execute([$metadataId]);
    return $stmt->fetchAll();
}

/** Check what was typed from the scan: an optional document date and the four register-style fields. At least one must be filled. */
function archive_metadata_validate(array $input): array
{
    $reg = registration_validate($input);                       // reuses the length/character rules of the four fields
    $errors = $reg['errors'];
    unset($errors['_fields']);
    $data = $reg['data'];
    $date = trim((string)($input['document_date'] ?? ''));
    $data['document_date'] = null;
    if ($date !== '') {
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if (!$d || $d->format('Y-m-d') !== $date || $d < new DateTimeImmutable('1900-01-01')) { $errors['document_date'] = 'Enter a valid document date.'; }
        elseif ($date > today_local()) { $errors['document_date'] = 'The document date cannot be in the future.'; }
        else { $data['document_date'] = $date; }
    }
    if (!$errors && count(array_filter($data, fn($v) => $v !== null)) === 0) { $errors['_fields'] = 'Enter at least one detail, exactly as it appears on the scanned document.'; }
    return ['errors' => $errors, 'data' => $data];
}

/** Lock the archive row; details can only be changed on an ACTIVE archive. */
function archive_lock_active(PDO $pdo, int $archiveId): array
{
    $stmt = $pdo->prepare('SELECT archived_document_id, request_document_id, archive_status FROM archived_documents WHERE archived_document_id = ? FOR UPDATE');
    $stmt->execute([$archiveId]);
    $row = $stmt->fetch();
    if (!$row) { throw new RuleViolation('The archive record does not exist.'); }
    if ($row['archive_status'] !== 'active') { throw new RuleViolation('This archive record was replaced, so its details can no longer be changed.'); }
    return $row;
}

function archive_metadata_save(PDO $pdo, int $archiveId, array $input, int $userId): void
{
    assert_can($pdo, $userId, 'archive.manage');
    in_transaction($pdo, function () use ($pdo, $archiveId, $input, $userId) {
        archive_lock_active($pdo, $archiveId);
        if (archive_metadata_find($pdo, $archiveId)) { throw new RuleViolation('Details are already recorded. Use “Correct details” to change them.'); }
        $check = archive_metadata_validate($input);
        if ($check['errors']) { throw new RuleViolation(reset($check['errors'])); }
        $d = $check['data'];
        $pdo->prepare("INSERT INTO archive_metadata (archived_document_id, document_date, official_document_number, register_book_number, register_page_number, register_series_year, verification_status)
                       VALUES (?, ?, ?, ?, ?, ?, 'pending')")
            ->execute([$archiveId, $d['document_date'], $d['official_document_number'], $d['register_book_number'], $d['register_page_number'], $d['register_series_year']]);
        log_activity($pdo, $userId, 'archive.details_recorded', "Archive details recorded for archive #$archiveId", 'archived_documents', $archiveId);
    });
}

/** Correct recorded details. A reason is required; before and after are kept. PROVISIONAL (A23): a correction makes verified details "needs verification" again. */
function archive_metadata_correct(PDO $pdo, int $archiveId, array $input, string $reason, int $userId): void
{
    assert_can($pdo, $userId, 'archive.manage');
    in_transaction($pdo, function () use ($pdo, $archiveId, $input, $reason, $userId) {
        archive_lock_active($pdo, $archiveId);
        $old = archive_metadata_find($pdo, $archiveId);
        if (!$old) { throw new RuleViolation('There are no details to correct yet.'); }
        $check = archive_metadata_validate($input);
        if ($check['errors']) { throw new RuleViolation(reset($check['errors'])); }
        $new = $check['data'];
        $reason = trim($reason);
        if ($reason === '') { throw new RuleViolation('Explain why the details are being corrected.'); }
        if (mb_strlen($reason) > ARCHIVE_REASON_MAX) { throw new RuleViolation('The reason is too long (maximum ' . ARCHIVE_REASON_MAX . ' characters).'); }
        $changed = false;
        foreach (['document_date', 'official_document_number', 'register_book_number', 'register_page_number', 'register_series_year'] as $f) { if (($old[$f] ?? null) !== $new[$f]) { $changed = true; } }
        if (!$changed) { throw new RuleViolation('Nothing was changed. Edit at least one detail.'); }
        $pdo->prepare('INSERT INTO archive_metadata_changes (archive_metadata_id, previous_document_date, previous_document_number, previous_book_number, previous_page_number, previous_series_year,
                                                             new_document_date, new_document_number, new_book_number, new_page_number, new_series_year, reason, changed_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$old['archive_metadata_id'], $old['document_date'], $old['official_document_number'], $old['register_book_number'], $old['register_page_number'], $old['register_series_year'],
                       $new['document_date'], $new['official_document_number'], $new['register_book_number'], $new['register_page_number'], $new['register_series_year'], $reason, $userId]);
        $pdo->prepare("UPDATE archive_metadata SET document_date = ?, official_document_number = ?, register_book_number = ?, register_page_number = ?, register_series_year = ?,
                              verification_status = 'pending', verified_by = NULL, verified_at = NULL WHERE archive_metadata_id = ?")
            ->execute([$new['document_date'], $new['official_document_number'], $new['register_book_number'], $new['register_page_number'], $new['register_series_year'], $old['archive_metadata_id']]);
        log_activity($pdo, $userId, 'archive.details_corrected', "Archive details of archive #$archiveId corrected" . ($old['verification_status'] === 'verified' ? ' (verification reset)' : ''), 'archived_documents', $archiveId);
    });
}

/** A person confirms the typed details match the scanned document. PROVISIONAL: either role may verify. */
function archive_metadata_verify(PDO $pdo, int $archiveId, int $userId): void
{
    assert_can($pdo, $userId, 'archive.verify');
    in_transaction($pdo, function () use ($pdo, $archiveId, $userId) {
        archive_lock_active($pdo, $archiveId);
        $m = archive_metadata_find($pdo, $archiveId);
        if (!$m) { throw new RuleViolation('Record the archive details before verifying them.'); }
        if ($m['verification_status'] === 'verified') { throw new RuleViolation('These details are already verified.'); }
        $pdo->prepare("UPDATE archive_metadata SET verification_status = 'verified', verified_by = ?, verified_at = UTC_TIMESTAMP(6) WHERE archive_metadata_id = ?")->execute([$userId, $m['archive_metadata_id']]);
        log_activity($pdo, $userId, 'archive.verified', "Archive details of archive #$archiveId verified", 'archived_documents', $archiveId);
    });
}
