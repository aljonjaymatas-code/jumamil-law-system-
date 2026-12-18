<?php
/** Dashboard queries. Every number on the dashboard comes from these functions. */

const AWAITING_REVIEW_STATUSES = ['submitted_for_review', 'under_review', 'resubmitted'];

function dashboard_stats(PDO $pdo): array
{
    $one = fn(string $sql) => (int)$pdo->query($sql)->fetchColumn();
    return [
        'open_requests'      => $one("SELECT COUNT(*) FROM requests WHERE request_status = 'open'"),
        'completed_requests' => $one("SELECT COUNT(*) FROM requests WHERE request_status = 'completed'"),
        'clients'            => $one('SELECT COUNT(*) FROM clients'),
        'documents_active'   => $one("SELECT COUNT(*) FROM request_documents WHERE document_status NOT IN ('signed_executed','cancelled')"),
        'awaiting_signing'   => $one("SELECT COUNT(*) FROM request_documents WHERE document_status = 'awaiting_wet_ink_signature'"),
        'awaiting_review'    => $one("SELECT COUNT(*) FROM request_documents WHERE document_status IN ('submitted_for_review','under_review','resubmitted')"),
        'revision_required'  => $one("SELECT COUNT(*) FROM request_documents WHERE document_status = 'revision_required'"),
        'drafts'             => $one("SELECT COUNT(*) FROM request_documents WHERE document_status = 'draft'"),
    ];
}

/** Documents that need the person's action: the Attorney reviews, Office Staff finish drafts and revisions. */
function dashboard_attention_documents(PDO $pdo, string $role, int $limit = 6): array
{
    $statuses = $role === ROLE_ATTORNEY
        ? array_merge(AWAITING_REVIEW_STATUSES, ['awaiting_wet_ink_signature'])      // review it, or confirm its wet-ink signing
        : ['revision_required', 'draft', 'approved_for_printing'];                  // finish it, fix it, or print it
    $marks = implode(',', array_fill(0, count($statuses), '?'));
    $needsArchive = $role === ROLE_ATTORNEY ? '' : " OR (d.document_status = 'signed_executed' AND NOT EXISTS (
                        SELECT 1 FROM archived_documents a WHERE a.request_document_id = d.request_document_id AND a.archive_status = 'active'))";   // staff: signed but not archived yet
    $sql = "SELECT d.request_document_id, d.request_id, d.document_title, d.document_status, d.updated_at, dt.type_name
              FROM request_documents d JOIN document_types dt ON dt.document_type_id = d.document_type_id
             WHERE d.document_status IN ($marks)$needsArchive
             ORDER BY d.updated_at DESC, d.request_document_id DESC
             LIMIT " . (int)$limit;
    $stmt = $pdo->prepare($sql);
    $stmt->execute($statuses);
    return $stmt->fetchAll();
}

function dashboard_recent_requests(PDO $pdo, int $limit = 6): array
{
    $sql = "SELECT r.request_id, r.request_date, r.request_status, rt.type_name AS request_type,
                   (SELECT GROUP_CONCAT(c.full_name ORDER BY c.full_name SEPARATOR ', ')
                      FROM request_clients rc JOIN clients c ON c.client_id = rc.client_id
                     WHERE rc.request_id = r.request_id) AS client_names,
                   (SELECT COUNT(*) FROM request_documents d WHERE d.request_id = r.request_id) AS document_count
              FROM requests r JOIN request_types rt ON rt.request_type_id = r.request_type_id
             ORDER BY r.request_date DESC, r.request_id DESC
             LIMIT " . (int)$limit;
    return $pdo->query($sql)->fetchAll();
}

/** Only shown to the Managing Attorney. */
function dashboard_recent_activity(PDO $pdo, int $limit = 6): array
{
    $sql = "SELECT a.activity_type, a.description, a.created_at, u.full_name
              FROM activity_logs a JOIN users u ON u.user_id = a.user_id
             ORDER BY a.created_at DESC, a.log_id DESC
             LIMIT " . (int)$limit;
    return $pdo->query($sql)->fetchAll();
}
