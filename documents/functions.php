<?php
/**
 * Everything the Documents module needs from the database.
 * Draft saving never creates a document version (versions are created only when a document is submitted for review, Module 5).
 */
require_once __DIR__ . '/../requests/functions.php';
require_once __DIR__ . '/sanitize.php';
require_once __DIR__ . '/../includes/storage.php';

const DOCUMENTS_PER_PAGE = 10;
const DOCUMENT_TITLE_MAX = 255;
const DRAFT_MAX_BYTES = 500000;
const EDITABLE_STATUSES = ['draft', 'revision_required'];     // PROVISIONAL (A25): follows the confirmed "submitted versions are locked" rule

/** Why a document cannot be edited right now (null = it can). Pure function, easy to test. */
function document_edit_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($requestStatus === 'completed') { return 'The request is completed and locked.'; }
    if ($requestStatus === 'cancelled') { return 'The request was cancelled.'; }
    return match ($docStatus) {
        'draft', 'revision_required' => null,
        'cancelled' => 'This document was cancelled.',
        'signed_executed' => 'This document is signed and can no longer be edited.',
        'submitted_for_review', 'under_review', 'resubmitted' => 'This document was submitted for review and is locked while it is reviewed.',
        default => 'This document has been approved and is locked.',
    };
}

/** Why a single document cannot be cancelled right now (null = it can). */
function document_cancel_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($requestStatus === 'completed') { return 'The request is completed and locked.'; }
    if ($requestStatus === 'cancelled') { return 'The request was cancelled.'; }
    if ($docStatus === 'cancelled') { return 'This document is already cancelled.'; }
    if ($docStatus === 'signed_executed') { return 'A signed document cannot be cancelled.'; }
    return null;
}

function documents_search(PDO $pdo, array $f, int $page, int $perPage = DOCUMENTS_PER_PAGE): array
{
    $where = [];
    $params = [];
    foreach (search_words((string)($f['q'] ?? '')) as $word) {
        $like = '%' . like_escape($word) . '%';
        $where[] = '(d.document_title LIKE ? OR dt.type_name LIKE ? OR d.request_id = ? OR EXISTS (
                        SELECT 1 FROM request_clients rc JOIN clients c ON c.client_id = rc.client_id
                         WHERE rc.request_id = d.request_id AND c.full_name LIKE ?))';
        array_push($params, $like, $like, ctype_digit($word) ? (int)$word : 0, $like);
    }
    $status = $f['status'] ?? 'active';
    if ($status === 'active') {
        $where[] = "d.document_status <> 'cancelled'";
    } elseif (array_key_exists($status, DOCUMENT_STATUS_LABELS)) {
        $where[] = 'd.document_status = ?';
        $params[] = $status;
    }
    if (!empty($f['type'])) { $where[] = 'd.document_type_id = ?'; $params[] = (int)$f['type']; }
    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $orderSql = match ($f['sort'] ?? 'updated') {
        'oldest' => 'd.updated_at ASC, d.request_document_id ASC',
        'title'  => 'd.document_title ASC, d.request_document_id ASC',
        default  => 'd.updated_at DESC, d.request_document_id DESC',
    };
    $from = 'FROM request_documents d JOIN document_types dt ON dt.document_type_id = d.document_type_id JOIN requests r ON r.request_id = d.request_id';

    $count = $pdo->prepare("SELECT COUNT(*) $from $whereSql");
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = min(max(1, $page), $pages);

    $sql = "SELECT d.request_document_id, d.request_id, d.document_title, d.document_status, d.completion_required, d.updated_at,
                   dt.type_name, r.request_status,
                   (SELECT GROUP_CONCAT(c.full_name ORDER BY c.full_name SEPARATOR ', ') FROM request_clients rc
                      JOIN clients c ON c.client_id = rc.client_id WHERE rc.request_id = d.request_id) AS client_names
              $from $whereSql ORDER BY $orderSql LIMIT " . (int)$perPage . ' OFFSET ' . (int)(($page - 1) * $perPage);
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return ['rows' => $stmt->fetchAll(), 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function document_types_list(PDO $pdo): array
{
    return $pdo->query('SELECT document_type_id, type_name, is_active FROM document_types ORDER BY type_name')->fetchAll();
}

function document_find(PDO $pdo, int $id): ?array
{
    $stmt = $pdo->prepare('SELECT d.*, r.request_status, r.request_date, rt.type_name AS request_type_name, dt.type_name,
                                  t.template_name, tv.version_number AS template_version_number, tv.file_format,
                                  u.full_name AS created_by_name, ws.full_name AS working_saved_by_name
                             FROM request_documents d
                             JOIN requests r ON r.request_id = d.request_id
                             JOIN request_types rt ON rt.request_type_id = r.request_type_id
                             JOIN document_types dt ON dt.document_type_id = d.document_type_id
                             JOIN template_versions tv ON tv.template_version_id = d.template_version_id
                             JOIN templates t ON t.template_id = tv.template_id
                             JOIN users u ON u.user_id = d.created_by
                        LEFT JOIN users ws ON ws.user_id = d.working_saved_by
                            WHERE d.request_document_id = ?');
    $stmt->execute([$id]);
    return $stmt->fetch() ?: null;
}

function document_history(PDO $pdo, int $id): array
{
    $stmt = $pdo->prepare('SELECT h.from_status, h.to_status, h.note, h.changed_at, u.full_name
                             FROM document_status_history h JOIN users u ON u.user_id = h.changed_by
                            WHERE h.request_document_id = ? ORDER BY h.changed_at, h.history_id');
    $stmt->execute([$id]);
    return $stmt->fetchAll();
}

/** Active templates (of active document types), each with its newest version. PROVISIONAL reading of "latest active published template" (A18). */
function templates_available(PDO $pdo): array
{
    return $pdo->query(
        "SELECT t.template_id, t.template_name, t.document_type_id, dt.type_name, tv.template_version_id, tv.version_number, tv.file_format
           FROM templates t
           JOIN document_types dt ON dt.document_type_id = t.document_type_id
           JOIN template_versions tv ON tv.template_id = t.template_id
                AND tv.version_number = (SELECT MAX(v2.version_number) FROM template_versions v2 WHERE v2.template_id = t.template_id)
          WHERE t.template_status = 'active' AND dt.is_active = 1
          ORDER BY dt.type_name, t.template_name"
    )->fetchAll();
}

/** Check the "new document" form. The document type always comes from the chosen template, so the two can never disagree. */
function document_validate_new(PDO $pdo, array $input): array
{
    $errors = [];
    $templateId = ctype_digit((string)($input['template_id'] ?? '')) ? (int)$input['template_id'] : 0;
    $template = null;
    foreach (templates_available($pdo) as $t) { if ((int)$t['template_id'] === $templateId) { $template = $t; } }
    if ($templateId === 0) {
        $errors['template_id'] = 'Choose a template.';
    } elseif ($template === null) {
        $errors['template_id'] = 'That template is not available.';
    }
    $title = preg_replace('/\s+/u', ' ', trim((string)($input['document_title'] ?? '')));
    if ($title === '') {
        $errors['document_title'] = 'Enter a title for the document.';
    } elseif (mb_strlen($title) > DOCUMENT_TITLE_MAX) {
        $errors['document_title'] = 'The title is too long (maximum ' . DOCUMENT_TITLE_MAX . ' characters).';
    } elseif (preg_match('/[\x00-\x1F\x7F]/', $title)) {
        $errors['document_title'] = 'The title contains characters that are not allowed.';
    }
    $req = (string)($input['completion_required'] ?? '');
    if (!in_array($req, ['0', '1'], true)) { $errors['completion_required'] = 'Choose whether this document is required to complete the request.'; }
    return ['errors' => $errors, 'template' => $template, 'title' => $title, 'completion_required' => (int)$req];
}

/** Turn the stored template file into starting draft text. Only HTML and plain-text templates are supported for now (A18a). */
function template_starting_content(PDO $pdo, int $templateVersionId): string
{
    $stmt = $pdo->prepare('SELECT storage_location, checksum, file_format FROM template_versions WHERE template_version_id = ?');
    $stmt->execute([$templateVersionId]);
    $tv = $stmt->fetch();
    if (!$tv) { throw new RuleViolation('The template version does not exist.'); }
    $format = strtolower((string)$tv['file_format']);
    if (!in_array($format, ['html', 'txt'], true)) { throw new RuleViolation('This template is a ' . strtoupper($format) . ' file. Only HTML and text templates can be opened for now.'); }
    $raw = storage_read($tv['storage_location'], $tv['checksum']);
    return sanitize_html($format === 'html' ? $raw : text_to_html($raw));
}

function document_create(PDO $pdo, int $requestId, int $templateId, string $title, int $completionRequired, int $userId): int
{
    assert_can($pdo, $userId, 'document.manage');
    return in_transaction($pdo, function () use ($pdo, $requestId, $templateId, $title, $completionRequired, $userId) {
        request_lock_open($pdo, $requestId);
        $template = null;
        foreach (templates_available($pdo) as $t) { if ((int)$t['template_id'] === $templateId) { $template = $t; } }
        if ($template === null) { throw new RuleViolation('That template is not available.'); }
        $content = template_starting_content($pdo, (int)$template['template_version_id']);
        $pdo->prepare('INSERT INTO request_documents (request_id, document_type_id, template_version_id, completion_required, document_title,
                                                      document_status, working_content, working_saved_by, working_saved_at, created_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(6), ?)')
            ->execute([$requestId, $template['document_type_id'], $template['template_version_id'], $completionRequired, $title, 'draft', $content, $userId, $userId]);
        $id = (int)$pdo->lastInsertId();
        $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by) VALUES (?, NULL, ?, ?)')->execute([$id, 'draft', $userId]);
        log_activity($pdo, $userId, 'document.created', "Document #$id created in request #$requestId from template “{$template['template_name']}” v{$template['version_number']}", 'request_documents', $id);
        return $id;
    });
}

/**
 * Save the draft text. $loadedAt is the "last saved" time the editor was opened with; if someone saved in between,
 * the save is refused (unless $force) so nobody silently overwrites another person's work.
 * Saving a draft does NOT create a version.
 */
function document_save_draft(PDO $pdo, int $id, string $html, ?string $loadedAt, bool $force, int $userId): string
{
    assert_can($pdo, $userId, 'document.manage');
    return in_transaction($pdo, function () use ($pdo, $id, $html, $loadedAt, $force, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, d.working_saved_at, r.request_status
                                 FROM request_documents d JOIN requests r ON r.request_id = d.request_id
                                WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($reason = document_edit_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($reason . ' It can no longer be edited.'); }
        if (strlen($html) > DRAFT_MAX_BYTES) { throw new RuleViolation('The document text is too long to save (maximum about 500 KB).'); }
        if (!$force && (string)$row['working_saved_at'] !== (string)$loadedAt) {
            throw new RuleViolation('conflict');
        }
        $clean = sanitize_html($html);
        $pdo->prepare('UPDATE request_documents SET working_content = ?, working_saved_by = ?, working_saved_at = UTC_TIMESTAMP(6) WHERE request_document_id = ?')
            ->execute([$clean, $userId, $id]);
        return $clean;
    });
}

/** Cancel one document. Signed documents cannot be cancelled. The reason is optional (A17a). */
function document_cancel(PDO $pdo, int $id, ?string $reason, int $userId): void
{
    assert_can($pdo, $userId, 'document.manage');
    in_transaction($pdo, function () use ($pdo, $id, $reason, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, d.request_id, d.document_title, r.request_status
                                 FROM request_documents d JOIN requests r ON r.request_id = d.request_id
                                WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_cancel_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $reason = trim((string)$reason);
        if (mb_strlen($reason) > REASON_MAX) { throw new RuleViolation('The reason is too long (maximum ' . REASON_MAX . ' characters).'); }
        $pdo->prepare("UPDATE request_documents SET document_status = 'cancelled' WHERE request_document_id = ?")->execute([$id]);
        $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
            ->execute([$id, $row['document_status'], 'cancelled', $userId, $reason !== '' ? $reason : null]);
        log_activity($pdo, $userId, 'document.cancelled', "Document #$id cancelled in request #{$row['request_id']}", 'request_documents', $id);
    });
}


// =====================================================================================================
// Module 5: submit for review, versions and the Attorney's review
// A version is an unchangeable copy of the document text at the moment it was submitted. Its text lives in a
// read-only file (storage/private/versions/...) whose SHA-256 is recorded in the database, so any later change is detectable.
// =====================================================================================================

const REVIEWABLE_STATUSES = ['submitted_for_review', 'under_review', 'resubmitted'];   // "under_review" is unused until question A15 is answered
const SUBMIT_NOTE_MAX = 1000;
const REVIEW_COMMENT_MAX = 2000;

/** True when the document text has nothing a person could read (empty, only spaces or empty tags). */
function document_text_is_empty(string $html): bool
{
    $text = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return preg_replace('/[\s\x{00A0}]+/u', '', $text) === '';
}

/** Why a document cannot be submitted for review right now (null = it can). */
function document_submit_block_reason(string $docStatus, string $requestStatus, string $content): ?string
{
    if ($requestStatus === 'completed') { return 'The request is completed and locked.'; }
    if ($requestStatus === 'cancelled') { return 'The request was cancelled.'; }
    if (!in_array($docStatus, EDITABLE_STATUSES, true)) {
        return match (true) {
            $docStatus === 'cancelled' => 'This document was cancelled.',
            $docStatus === 'signed_executed' => 'This document is already signed.',
            in_array($docStatus, REVIEWABLE_STATUSES, true) => 'This document is already waiting for review.',
            default => 'This document has already been approved.',
        };
    }
    if (document_text_is_empty($content)) { return 'The document is empty. Write the text before submitting it.'; }
    return null;
}

/** Why a document cannot be reviewed right now (null = it can). */
function document_review_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($requestStatus === 'completed') { return 'The request is completed and locked.'; }
    if ($requestStatus === 'cancelled') { return 'The request was cancelled.'; }
    if (in_array($docStatus, REVIEWABLE_STATUSES, true)) { return null; }
    return match ($docStatus) {
        'draft' => 'This document has not been submitted for review yet.',
        'revision_required' => 'This document is waiting for its author to revise it.',
        'cancelled' => 'This document was cancelled.',
        'signed_executed' => 'This document is already signed.',
        default => 'This document has already been reviewed.',
    };
}

function document_latest_version(PDO $pdo, int $docId): ?array
{
    $stmt = $pdo->prepare('SELECT version_id, version_number, created_by, created_at FROM document_versions
                            WHERE request_document_id = ? ORDER BY version_number DESC LIMIT 1');
    $stmt->execute([$docId]);
    return $stmt->fetch() ?: null;
}

/** All versions of a document, newest first, with the submitter and the latest review decision of each. */
function document_versions_list(PDO $pdo, int $docId): array
{
    $stmt = $pdo->prepare(
        'SELECT v.version_id, v.version_number, v.created_at, v.created_by, u.full_name AS submitted_by, f.file_size, f.checksum,
                (SELECT r.decision FROM document_reviews r WHERE r.version_id = v.version_id ORDER BY r.reviewed_at DESC, r.review_id DESC LIMIT 1) AS decision
           FROM document_versions v
           JOIN users u ON u.user_id = v.created_by
      LEFT JOIN version_files f ON f.version_id = v.version_id
          WHERE v.request_document_id = ? ORDER BY v.version_number DESC'
    );
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

/** Every review of a document, oldest first. Reviews are never edited or removed. */
function document_reviews_list(PDO $pdo, int $docId): array
{
    $stmt = $pdo->prepare(
        'SELECT r.review_id, r.version_id, v.version_number, r.decision, r.comments, r.reviewed_at, u.full_name AS reviewer
           FROM document_reviews r JOIN document_versions v ON v.version_id = r.version_id JOIN users u ON u.user_id = r.reviewer_id
          WHERE v.request_document_id = ? ORDER BY r.reviewed_at, r.review_id'
    );
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

function version_find(PDO $pdo, int $versionId): ?array
{
    $stmt = $pdo->prepare(
        'SELECT v.version_id, v.request_document_id, v.version_number, v.created_by, v.created_at, u.full_name AS submitted_by,
                d.document_title, d.request_id, d.document_status, rq.request_status, f.storage_location, f.checksum, f.file_size, f.file_format
           FROM document_versions v
           JOIN request_documents d ON d.request_document_id = v.request_document_id
           JOIN requests rq ON rq.request_id = d.request_id
           JOIN users u ON u.user_id = v.created_by
      LEFT JOIN version_files f ON f.version_id = v.version_id
          WHERE v.version_id = ?'
    );
    $stmt->execute([$versionId]);
    return $stmt->fetch() ?: null;
}

/** The exact text of a version, read from its file and checked against the recorded checksum. Throws RuleViolation if it was altered or is missing. */
function version_content(array $version): string
{
    if (empty($version['storage_location'])) { throw new RuleViolation('This version has no stored file.'); }
    return sanitize_html(storage_read($version['storage_location'], $version['checksum']));
}

/**
 * Submit the working draft for review. Creates the next version (1 for the first submission, then 2, 3...),
 * saves its read-only file, and moves the document to "Submitted for review" (first time) or "Resubmitted". All or nothing.
 * Returns the new version number.
 */
function document_submit(PDO $pdo, int $id, ?string $note, int $userId): int
{
    assert_can($pdo, $userId, 'document.manage');
    return in_transaction($pdo, function () use ($pdo, $id, $note, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, d.working_content, r.request_status
                                 FROM request_documents d JOIN requests r ON r.request_id = d.request_id
                                WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_submit_block_reason($row['document_status'], $row['request_status'], (string)$row['working_content'])) { throw new RuleViolation($why); }
        $note = trim((string)$note);
        if (mb_strlen($note) > SUBMIT_NOTE_MAX) { throw new RuleViolation('The note is too long (maximum ' . SUBMIT_NOTE_MAX . ' characters).'); }

        $html = sanitize_html((string)$row['working_content']);
        $latest = $pdo->prepare('SELECT v.version_number, f.checksum FROM document_versions v LEFT JOIN version_files f ON f.version_id = v.version_id
                                  WHERE v.request_document_id = ? ORDER BY v.version_number DESC LIMIT 1');
        $latest->execute([$id]);
        $last = $latest->fetch();
        if ($last && hash_equals((string)$last['checksum'], hash('sha256', $html))) {
            throw new RuleViolation('The document has not changed since version ' . (int)$last['version_number'] . '. Edit it before submitting again.');
        }
        $number = $last ? (int)$last['version_number'] + 1 : 1;
        $location = sprintf('versions/doc-%d/v%d-%s.html', $id, $number, bin2hex(random_bytes(4)));   // random suffix: a leftover file can never collide

        $written = storage_write_new($location, $html);
        try {
            $pdo->prepare('INSERT INTO document_versions (request_document_id, version_number, created_by) VALUES (?, ?, ?)')->execute([$id, $number, $userId]);
            $versionId = (int)$pdo->lastInsertId();
            $pdo->prepare('INSERT INTO version_files (version_id, storage_location, file_format, checksum, file_size) VALUES (?, ?, ?, ?, ?)')
                ->execute([$versionId, $location, 'html', $written['sha256'], $written['size']]);
            $newStatus = $row['document_status'] === 'revision_required' ? 'resubmitted' : 'submitted_for_review';
            $pdo->prepare('UPDATE request_documents SET document_status = ? WHERE request_document_id = ?')->execute([$newStatus, $id]);
            $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
                ->execute([$id, $row['document_status'], $newStatus, $userId, 'Version ' . $number . ' submitted' . ($note !== '' ? ': ' . $note : '')]);
            log_activity($pdo, $userId, 'document.submitted', "Document #$id submitted as version $number", 'request_documents', $id);
        } catch (Throwable $e) {
            storage_delete($location);                                 // do not leave a file that has no database record
            throw $e;
        }
        return $number;
    });
}

/**
 * The Attorney's decision on one exact version. Approve, or request a revision (comments required).
 * Rules: Managing Attorney only; only the latest version; never your own submission; one decision per version.
 */
function document_review(PDO $pdo, int $docId, int $versionId, string $decision, ?string $comments, array $reviewer): void
{
    in_transaction($pdo, function () use ($pdo, $docId, $versionId, $decision, $comments, $reviewer) {
        if (!can($reviewer, 'document.review')) { throw new RuleViolation('Only the Managing Attorney can review documents.'); }
        $reviewerId = (int)$reviewer['user_id'];
        $stmt = $pdo->prepare('SELECT d.document_status, d.request_id, r.request_status
                                 FROM request_documents d JOIN requests r ON r.request_id = d.request_id
                                WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_review_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $latest = document_latest_version($pdo, $docId);
        if (!$latest || (int)$latest['version_id'] !== $versionId) { throw new RuleViolation('This is not the latest version of the document, so it cannot be reviewed.'); }
        if ((int)$latest['created_by'] === $reviewerId) { throw new RuleViolation('You cannot review a version that you submitted yourself.'); }
        if (!in_array($decision, ['approved', 'revision_required'], true)) { throw new RuleViolation('Choose “Approve” or “Request revision”.'); }
        $comments = trim((string)$comments);
        if (mb_strlen($comments) > REVIEW_COMMENT_MAX) { throw new RuleViolation('The comments are too long (maximum ' . REVIEW_COMMENT_MAX . ' characters).'); }
        if ($decision === 'revision_required' && $comments === '') { throw new RuleViolation('Write comments that explain what must be revised.'); }
        $done = $pdo->prepare('SELECT COUNT(*) FROM document_reviews WHERE version_id = ?');
        $done->execute([$versionId]);
        if ((int)$done->fetchColumn() > 0) { throw new RuleViolation('This version has already been reviewed.'); }

        $pdo->prepare('INSERT INTO document_reviews (version_id, reviewer_id, decision, comments) VALUES (?, ?, ?, ?)')
            ->execute([$versionId, $reviewerId, $decision, $comments !== '' ? $comments : null]);
        $newStatus = $decision === 'approved' ? 'approved_for_printing' : 'revision_required';
        $pdo->prepare('UPDATE request_documents SET document_status = ? WHERE request_document_id = ?')->execute([$newStatus, $docId]);
        $n = (int)$latest['version_number'];
        $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
            ->execute([$docId, $row['document_status'], $newStatus, $reviewerId,
                ($decision === 'approved' ? "Version $n approved" : "Revision requested on version $n") . ($comments !== '' ? ': ' . $comments : '')]);
        log_activity($pdo, $reviewerId, $decision === 'approved' ? 'document.approved' : 'document.revision_requested',
            "Document #$docId version $n " . ($decision === 'approved' ? 'approved' : 'sent back for revision'), 'request_documents', $docId);
    });
}


// =====================================================================================================
// Module 6: printing, signatories, wet-ink signing and notarial registration
// Printing is NOT signing. Signing is confirmed per signatory by the Managing Attorney. The registration numbers are typed in
// from the physical Notarial Register: the system never creates or guesses them.
// =====================================================================================================

const PRINTABLE_STATUSES = ['approved_for_printing', 'awaiting_wet_ink_signature'];
const PRINT_OUTCOMES = ['attempted', 'succeeded', 'failed'];      // proposed in the documents; the final list is question A24
const SIGNATORY_NAME_MAX = 200;
const SIGNATORY_CAPACITY_MAX = 100;
const REGISTRATION_FIELDS = [
    'official_document_number' => ['Doc. No.', 100],
    'register_book_number'     => ['Book No.', 50],
    'register_page_number'     => ['Page No.', 50],
    'register_series_year'     => ['Series of', 20],
];

function request_closed_reason(string $requestStatus): ?string
{
    return match ($requestStatus) {
        'completed' => 'The request is completed and locked.',
        'cancelled' => 'The request was cancelled.',
        default => null,
    };
}

/** Today's date in the office's time zone (what people mean by "today"). */
function today_local(): string { return date('Y-m-d'); }

// ---------------------------------------------------------------- printing
function document_print_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($r = request_closed_reason($requestStatus)) { return $r; }
    if (in_array($docStatus, PRINTABLE_STATUSES, true)) { return null; }
    return match (true) {
        $docStatus === 'cancelled' => 'This document was cancelled.',
        $docStatus === 'signed_executed' => 'This document is already signed.',
        default => 'Only a document that the Managing Attorney approved can be printed.',
    };
}

function document_prints_list(PDO $pdo, int $docId): array
{
    $stmt = $pdo->prepare('SELECT p.print_id, p.print_outcome, p.outcome_note, p.attempted_at, v.version_number, u.full_name AS printed_by_name
                             FROM document_prints p JOIN document_versions v ON v.version_id = p.printed_version_id
                             JOIN users u ON u.user_id = p.printed_by
                            WHERE p.request_document_id = ? ORDER BY p.attempted_at, p.print_id');
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

/** The version that may be printed: the latest version, and only if its latest review is an approval. */
function document_print_version(PDO $pdo, int $docId): ?array
{
    $latest = document_latest_version($pdo, $docId);
    if (!$latest) { return null; }
    $stmt = $pdo->prepare('SELECT decision FROM document_reviews WHERE version_id = ? ORDER BY reviewed_at DESC, review_id DESC LIMIT 1');
    $stmt->execute([$latest['version_id']]);
    return $stmt->fetchColumn() === 'approved' ? $latest : null;
}

/** Step 1 of printing: record the attempt. The text is read (and checksum-verified) first, so a damaged file can never be printed. */
function document_print_attempt(PDO $pdo, int $docId, int $userId): int
{
    assert_can($pdo, $userId, 'document.print');
    return in_transaction($pdo, function () use ($pdo, $docId, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_print_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $version = document_print_version($pdo, $docId);
        if (!$version) { throw new RuleViolation('The latest version is not approved, so it cannot be printed.'); }
        version_content(version_find($pdo, (int)$version['version_id']));          // throws if the saved file was changed
        $pdo->prepare('INSERT INTO document_prints (request_document_id, printed_version_id, printed_by, print_outcome) VALUES (?, ?, ?, ?)')
            ->execute([$docId, $version['version_id'], $userId, 'attempted']);
        $id = (int)$pdo->lastInsertId();
        log_activity($pdo, $userId, 'document.print_attempted', "Print of document #$docId version {$version['version_number']} started", 'request_documents', $docId);
        return $id;
    });
}

/**
 * Step 2 of printing: say how it went. Each step is its own new record (print records are never edited).
 * A successful print moves an approved document to "Awaiting wet-ink signature". Printing does not sign anything.
 */
function document_print_outcome(PDO $pdo, int $docId, string $outcome, ?string $note, int $userId): void
{
    assert_can($pdo, $userId, 'document.print');
    in_transaction($pdo, function () use ($pdo, $docId, $outcome, $note, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_print_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        if (!in_array($outcome, ['succeeded', 'failed'], true)) { throw new RuleViolation('Choose whether the printing worked or failed.'); }
        $note = trim((string)$note);
        if (mb_strlen($note) > REASON_MAX) { throw new RuleViolation('The note is too long (maximum ' . REASON_MAX . ' characters).'); }
        $last = $pdo->prepare('SELECT printed_version_id, print_outcome FROM document_prints WHERE request_document_id = ? ORDER BY attempted_at DESC, print_id DESC LIMIT 1');
        $last->execute([$docId]);
        $attempt = $last->fetch();
        if (!$attempt || $attempt['print_outcome'] !== 'attempted') { throw new RuleViolation('Start a print first: use “Print this version”.'); }
        $pdo->prepare('INSERT INTO document_prints (request_document_id, printed_version_id, printed_by, print_outcome, outcome_note) VALUES (?, ?, ?, ?, ?)')
            ->execute([$docId, $attempt['printed_version_id'], $userId, $outcome, $note !== '' ? $note : null]);
        if ($outcome === 'succeeded' && $row['document_status'] === 'approved_for_printing') {
            $pdo->prepare("UPDATE request_documents SET document_status = 'awaiting_wet_ink_signature' WHERE request_document_id = ?")->execute([$docId]);
            $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
                ->execute([$docId, 'approved_for_printing', 'awaiting_wet_ink_signature', $userId, 'Printed for wet-ink signing' . ($note !== '' ? ': ' . $note : '')]);
        }
        log_activity($pdo, $userId, 'document.print_' . $outcome, "Print of document #$docId $outcome", 'request_documents', $docId);
    });
}

// ---------------------------------------------------------------- signatories and signing
/** Why signatories cannot be added or removed right now (null = they can). */
function document_signatory_edit_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($r = request_closed_reason($requestStatus)) { return $r; }
    return match ($docStatus) {
        'cancelled' => 'This document was cancelled.',
        'signed_executed' => 'This document is already signed, so its signatories can no longer be changed.',
        default => null,
    };
}

/** Why signing cannot be confirmed right now (null = it can). */
function document_signing_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($r = request_closed_reason($requestStatus)) { return $r; }
    return match ($docStatus) {
        'awaiting_wet_ink_signature', 'signed_executed' => null,
        'approved_for_printing' => 'The approved version has not been printed for signing yet. Print it first.',
        'cancelled' => 'This document was cancelled.',
        default => 'This document has not been approved and printed yet.',
    };
}

function document_signatories_list(PDO $pdo, int $docId): array
{
    $stmt = $pdo->prepare('SELECT s.document_signatory_id, s.signatory_name, s.capacity, s.is_required, s.request_client_id, c.full_name AS client_name,
                                  e.actual_signed_date, e.recorded_at, cu.full_name AS confirmed_by_name
                             FROM document_signatories s
                        LEFT JOIN request_clients rc ON rc.request_client_id = s.request_client_id
                        LEFT JOIN clients c ON c.client_id = rc.client_id
                        LEFT JOIN document_executions e ON e.document_signatory_id = s.document_signatory_id
                        LEFT JOIN users cu ON cu.user_id = e.confirmed_by
                            WHERE s.request_document_id = ? ORDER BY s.document_signatory_id');
    $stmt->execute([$docId]);
    return $stmt->fetchAll();
}

function document_signatory_add(PDO $pdo, int $docId, int $requestClientId, string $name, ?string $capacity, string $isRequired, int $userId): void
{
    assert_can($pdo, $userId, 'document.signatories');
    in_transaction($pdo, function () use ($pdo, $docId, $requestClientId, $name, $capacity, $isRequired, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, d.request_id, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_signatory_edit_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $linked = null;
        if ($requestClientId > 0) {
            $c = $pdo->prepare('SELECT c.full_name FROM request_clients rc JOIN clients c ON c.client_id = rc.client_id WHERE rc.request_client_id = ? AND rc.request_id = ?');
            $c->execute([$requestClientId, $row['request_id']]);
            $linked = $c->fetchColumn();
            if ($linked === false) { throw new RuleViolation('That client is not part of this request.'); }
        }
        $name = preg_replace('/\s+/u', ' ', trim($name));
        if ($name === '' && $linked !== null) { $name = (string)$linked; }
        if ($name === '') { throw new RuleViolation('Enter the signatory’s name or choose a client.'); }
        if (mb_strlen($name) > SIGNATORY_NAME_MAX || preg_match('/[\x00-\x1F\x7F]/', $name)) { throw new RuleViolation('The signatory’s name is too long or has invalid characters.'); }
        $capacity = preg_replace('/\s+/u', ' ', trim((string)$capacity));
        if (mb_strlen($capacity) > SIGNATORY_CAPACITY_MAX || preg_match('/[\x00-\x1F\x7F]/', $capacity)) { throw new RuleViolation('The capacity is too long or has invalid characters.'); }
        if (!in_array($isRequired, ['0', '1'], true)) { throw new RuleViolation('Choose whether this signatory must sign.'); }
        $dup = $pdo->prepare('SELECT COUNT(*) FROM document_signatories WHERE request_document_id = ? AND signatory_name = ?');
        $dup->execute([$docId, $name]);
        if ((int)$dup->fetchColumn() > 0) { throw new RuleViolation('“' . $name . '” is already listed for this document.'); }
        $pdo->prepare('INSERT INTO document_signatories (request_id, request_document_id, request_client_id, signatory_name, capacity, is_required, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([$row['request_id'], $docId, $requestClientId > 0 ? $requestClientId : null, $name, $capacity !== '' ? $capacity : null, (int)$isRequired, $userId]);
        log_activity($pdo, $userId, 'document.signatory_added', "Signatory “{$name}” added to document #$docId", 'request_documents', $docId);
    });
}

function document_signatory_remove(PDO $pdo, int $docId, int $signatoryId, int $userId): void
{
    assert_can($pdo, $userId, 'document.signatories');
    in_transaction($pdo, function () use ($pdo, $docId, $signatoryId, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_signatory_edit_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $s = $pdo->prepare('SELECT signatory_name FROM document_signatories WHERE document_signatory_id = ? AND request_document_id = ?');
        $s->execute([$signatoryId, $docId]);
        $name = $s->fetchColumn();
        if ($name === false) { throw new RuleViolation('That signatory is not listed for this document.'); }
        $e = $pdo->prepare('SELECT COUNT(*) FROM document_executions WHERE document_signatory_id = ?');
        $e->execute([$signatoryId]);
        if ((int)$e->fetchColumn() > 0) { throw new RuleViolation('Signing was already confirmed for “' . $name . '”, so this signatory cannot be removed.'); }
        $pdo->prepare('DELETE FROM document_signatories WHERE document_signatory_id = ?')->execute([$signatoryId]);
        log_activity($pdo, $userId, 'document.signatory_removed', "Signatory “{$name}” removed from document #$docId", 'request_documents', $docId);
    });
}

/**
 * The Managing Attorney confirms that one signatory signed in wet ink, with the real signing date.
 * When every required signatory has signed, the document becomes "Signed (executed)". One confirmation per signatory.
 */
function document_signing_confirm(PDO $pdo, int $docId, int $signatoryId, string $date, array $attorney): void
{
    in_transaction($pdo, function () use ($pdo, $docId, $signatoryId, $date, $attorney) {
        if (!can($attorney, 'document.confirm_signing')) { throw new RuleViolation('Only the Managing Attorney can confirm that a document was signed.'); }
        $uid = (int)$attorney['user_id'];
        $stmt = $pdo->prepare('SELECT d.document_status, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_signing_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $s = $pdo->prepare('SELECT signatory_name FROM document_signatories WHERE document_signatory_id = ? AND request_document_id = ?');
        $s->execute([$signatoryId, $docId]);
        $name = $s->fetchColumn();
        if ($name === false) { throw new RuleViolation('That signatory is not listed for this document.'); }
        $done = $pdo->prepare('SELECT COUNT(*) FROM document_executions WHERE document_signatory_id = ?');
        $done->execute([$signatoryId]);
        if ((int)$done->fetchColumn() > 0) { throw new RuleViolation('Signing was already confirmed for “' . $name . '”. It cannot be changed here.'); }
        $d = DateTimeImmutable::createFromFormat('!Y-m-d', trim($date));
        if (!$d || $d->format('Y-m-d') !== trim($date) || $d < new DateTimeImmutable('2000-01-01')) { throw new RuleViolation('Enter the real date the person signed.'); }
        if (trim($date) > today_local()) { throw new RuleViolation('The signing date cannot be in the future.'); }
        $pdo->prepare('INSERT INTO document_executions (request_document_id, document_signatory_id, actual_signed_date, confirmed_by) VALUES (?, ?, ?, ?)')
            ->execute([$docId, $signatoryId, trim($date), $uid]);
        log_activity($pdo, $uid, 'document.signing_confirmed', "Signing by “{$name}” confirmed for document #$docId", 'request_documents', $docId);

        if ($row['document_status'] === 'awaiting_wet_ink_signature') {
            $c = $pdo->prepare('SELECT COUNT(*) AS total, SUM(e.execution_id IS NOT NULL) AS signed
                                  FROM document_signatories s LEFT JOIN document_executions e ON e.document_signatory_id = s.document_signatory_id
                                 WHERE s.request_document_id = ? AND s.is_required = 1');
            $c->execute([$docId]);
            $count = $c->fetch();
            if ((int)$count['total'] >= 1 && (int)$count['signed'] === (int)$count['total']) {
                $pdo->prepare("UPDATE request_documents SET document_status = 'signed_executed' WHERE request_document_id = ?")->execute([$docId]);
                $pdo->prepare('INSERT INTO document_status_history (request_document_id, from_status, to_status, changed_by, note) VALUES (?, ?, ?, ?, ?)')
                    ->execute([$docId, 'awaiting_wet_ink_signature', 'signed_executed', $uid, 'All required signatories confirmed']);
                log_activity($pdo, $uid, 'document.signed', "Document #$docId is signed (executed)", 'request_documents', $docId);
            }
        }
    });
}

// ---------------------------------------------------------------- notarial registration
/** Why registration cannot be recorded or corrected right now (null = it can). */
function document_registration_block_reason(string $docStatus, string $requestStatus): ?string
{
    if ($r = request_closed_reason($requestStatus)) { return $r; }
    return $docStatus === 'signed_executed' ? null : 'Registration can only be recorded after the document is signed.';
}

function document_registration_find(PDO $pdo, int $docId): ?array
{
    $stmt = $pdo->prepare('SELECT g.*, u.full_name AS recorded_by_name FROM document_registrations g JOIN users u ON u.user_id = g.recorded_by
                            WHERE g.request_document_id = ? ORDER BY g.registration_id LIMIT 1');
    $stmt->execute([$docId]);
    return $stmt->fetch() ?: null;
}

function registration_changes_list(PDO $pdo, int $registrationId): array
{
    $stmt = $pdo->prepare('SELECT c.*, u.full_name AS changed_by_name FROM registration_changes c JOIN users u ON u.user_id = c.changed_by
                            WHERE c.registration_id = ? ORDER BY c.changed_at, c.change_id');
    $stmt->execute([$registrationId]);
    return $stmt->fetchAll();
}

/** Check the four register fields. Free text copied from the physical register; at least one must be filled. */
function registration_validate(array $input): array
{
    $errors = [];
    $data = [];
    foreach (REGISTRATION_FIELDS as $field => [$label, $max]) {
        $v = preg_replace('/\s+/u', ' ', trim((string)($input[$field] ?? '')));
        if (mb_strlen($v) > $max) { $errors[$field] = "$label is too long (maximum $max characters)."; }
        elseif (preg_match('/[\x00-\x1F\x7F]/', $v)) { $errors[$field] = "$label contains characters that are not allowed."; }
        $data[$field] = $v !== '' ? $v : null;
    }
    if (!$errors && count(array_filter($data, fn($v) => $v !== null)) === 0) { $errors['_fields'] = 'Enter at least one of Doc. No., Book No., Page No. or Series of, exactly as written in the Notarial Register.'; }
    return ['errors' => $errors, 'data' => $data];
}

/** Other documents already registered with the same Doc. No. in the same Series. Used for a warning, not a block. */
function registration_duplicates(PDO $pdo, array $data, int $excludeDocId): array
{
    if ($data['official_document_number'] === null || $data['register_series_year'] === null) { return []; }
    $stmt = $pdo->prepare('SELECT g.request_document_id, d.document_title FROM document_registrations g JOIN request_documents d ON d.request_document_id = g.request_document_id
                            WHERE g.official_document_number = ? AND g.register_series_year = ? AND g.request_document_id <> ? LIMIT 5');
    $stmt->execute([$data['official_document_number'], $data['register_series_year'], $excludeDocId]);
    return $stmt->fetchAll();
}

function document_registration_save(PDO $pdo, int $docId, array $data, int $userId): void
{
    assert_can($pdo, $userId, 'registration.manage');
    in_transaction($pdo, function () use ($pdo, $docId, $data, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_registration_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        if (document_registration_find($pdo, $docId)) { throw new RuleViolation('A registration is already recorded for this document. Use “Correct registration” to change it.'); }
        $check = registration_validate($data);
        if ($check['errors']) { throw new RuleViolation(reset($check['errors'])); }
        $d = $check['data'];
        $pdo->prepare('INSERT INTO document_registrations (request_document_id, official_document_number, register_book_number, register_page_number, register_series_year, recorded_by) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$docId, $d['official_document_number'], $d['register_book_number'], $d['register_page_number'], $d['register_series_year'], $userId]);
        log_activity($pdo, $userId, 'document.registration_recorded', "Registration recorded for document #$docId", 'request_documents', $docId);
    });
}

/** Correct an existing registration. The reason is required; the values before and after are kept forever. */
function document_registration_correct(PDO $pdo, int $docId, array $data, string $reason, ?string $instruction, int $userId): void
{
    assert_can($pdo, $userId, 'registration.manage');
    in_transaction($pdo, function () use ($pdo, $docId, $data, $reason, $instruction, $userId) {
        $stmt = $pdo->prepare('SELECT d.document_status, r.request_status FROM request_documents d JOIN requests r ON r.request_id = d.request_id WHERE d.request_document_id = ? FOR UPDATE');
        $stmt->execute([$docId]);
        $row = $stmt->fetch();
        if (!$row) { throw new RuleViolation('The document does not exist.'); }
        if ($why = document_registration_block_reason($row['document_status'], $row['request_status'])) { throw new RuleViolation($why); }
        $old = document_registration_find($pdo, $docId);
        if (!$old) { throw new RuleViolation('There is no registration to correct yet.'); }
        $check = registration_validate($data);
        if ($check['errors']) { throw new RuleViolation(reset($check['errors'])); }
        $new = $check['data'];
        $reason = trim($reason);
        if ($reason === '') { throw new RuleViolation('Explain why the registration is being corrected.'); }
        $instruction = trim((string)$instruction);
        if (mb_strlen($reason) > REASON_MAX || mb_strlen($instruction) > REASON_MAX) { throw new RuleViolation('The reason or note is too long (maximum ' . REASON_MAX . ' characters).'); }
        $changed = false;
        foreach (array_keys(REGISTRATION_FIELDS) as $f) { if (($old[$f] ?? null) !== $new[$f]) { $changed = true; } }
        if (!$changed) { throw new RuleViolation('Nothing was changed. Edit at least one field.'); }
        $pdo->prepare('INSERT INTO registration_changes (registration_id, previous_document_number, previous_book_number, previous_page_number, previous_series_year,
                                                         new_document_number, new_book_number, new_page_number, new_series_year, reason, instruction_note, changed_by)
                       VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$old['registration_id'], $old['official_document_number'], $old['register_book_number'], $old['register_page_number'], $old['register_series_year'],
                       $new['official_document_number'], $new['register_book_number'], $new['register_page_number'], $new['register_series_year'], $reason, $instruction !== '' ? $instruction : null, $userId]);
        $pdo->prepare('UPDATE document_registrations SET official_document_number = ?, register_book_number = ?, register_page_number = ?, register_series_year = ? WHERE registration_id = ?')
            ->execute([$new['official_document_number'], $new['register_book_number'], $new['register_page_number'], $new['register_series_year'], $old['registration_id']]);
        log_activity($pdo, $userId, 'document.registration_corrected', "Registration of document #$docId corrected", 'request_documents', $docId);
    });
}
