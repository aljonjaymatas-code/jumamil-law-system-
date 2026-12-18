<?php
/**
 * Who may do what. ONE place for the whole system.
 *
 *   Office Staff     process the work: clients, requests, documents, printing, signatories, registration, scans and archive records.
 *   Managing Attorney  views everything and makes the decisions: reviews documents, confirms wet-ink signing, verifies archive details.
 *
 * Both the screens (buttons are hidden) AND the data functions (they refuse) use this list, so a hidden button is never the only protection.
 * To change a rule, change the role list for that permission here.
 */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';

const PERMISSION_ROLES = [
    'client.manage'            => [ROLE_STAFF],       // add and edit clients
    'request.manage'           => [ROLE_STAFF],       // open, edit, complete, cancel requests; change their clients
    'document.manage'          => [ROLE_STAFF],       // add documents, edit drafts, submit for review, cancel a document
    'document.review'          => [ROLE_ATTORNEY],    // approve / request revision
    'document.print'           => [ROLE_STAFF],       // print the approved version
    'document.signatories'     => [ROLE_STAFF],       // list who must sign
    'document.confirm_signing' => [ROLE_ATTORNEY],    // confirm that a person signed in wet ink
    'registration.manage'      => [ROLE_STAFF],       // type in / correct the notarial registration
    'archive.manage'           => [ROLE_STAFF],       // upload scans, link pages to documents, replace an archive, type archive details
    'archive.verify'           => [ROLE_ATTORNEY],    // verify archive details against the scan
];

function can(?array $user, string $permission): bool
{
    return $user !== null && in_array($user['role_name'] ?? '', PERMISSION_ROLES[$permission] ?? [], true);
}

function permission_denied_message(string $permission): string
{
    $roles = PERMISSION_ROLES[$permission] ?? [];
    return $roles === [ROLE_ATTORNEY]
        ? 'Only the Managing Attorney can do this.'
        : 'Only Office Staff can do this. The Managing Attorney has view-only access here.';
}

function role_of_user(PDO $pdo, int $userId): ?string
{
    $stmt = $pdo->prepare('SELECT r.role_name FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ? AND u.account_status = ?');
    $stmt->execute([$userId, 'active']);
    $role = $stmt->fetchColumn();
    return $role === false ? null : (string)$role;
}

/** Called at the top of every data function that changes something. Throws RuleViolation (safe to show) if this user's role may not do it. */
function assert_can(PDO $pdo, int $userId, string $permission): void
{
    $role = role_of_user($pdo, $userId);
    if ($role === null || !in_array($role, PERMISSION_ROLES[$permission] ?? [], true)) {
        throw new RuleViolation(permission_denied_message($permission));
    }
}

/** Called at the top of a page that only some roles may open or post to. Shows "Access denied" (HTTP 403) and stops. */
function require_permission(array $user, string $permission): void
{
    if (can($user, $permission)) { return; }
    http_response_code(403);
    $pageTitle = 'Access denied';
    $activeNav = '';
    require __DIR__ . '/header.php';
    echo '<div class="panel p-4"><h2 class="heading-md mb-2">Access denied</h2><p class="muted mb-0">' . e(permission_denied_message($permission))
       . ' Your role: ' . e($user['role_name']) . '.</p></div>';
    require __DIR__ . '/footer.php';
    exit;
}
