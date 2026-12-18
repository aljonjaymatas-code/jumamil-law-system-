<?php
/** Login, session and role checks. */
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/permissions.php';

// Used only to keep login timing similar when the username does not exist.
const DUMMY_PASSWORD_HASH = '$2y$10$8VjHUvu9l7Xbbvc4LZdFKe1KE3sxKEv5elVS4whx0MFEHOyP6yeE6';

const LOGIN_MAX_FAILURES = 5;
const LOGIN_LOCK_SECONDS = 30;

function start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    session_name('JUMAMIL_SESSION');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => BASE_URL === '' ? '/' : BASE_URL . '/',
        'httponly' => true,
        'samesite' => 'Lax',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    ]);
    session_start();
}

/**
 * Check a username and password against the users table.
 * Returns ['ok' => true, 'user' => [...]] or ['ok' => false, 'reason' => 'invalid' | 'inactive'].
 * It only reads the database. Writing the session is done by login_user().
 */
function authenticate(PDO $pdo, string $username, string $password): array
{
    $stmt = $pdo->prepare(
        'SELECT u.user_id, u.full_name, u.username, u.password_hash, u.account_status,
                u.must_change_password, r.role_name
           FROM users u JOIN roles r ON r.role_id = u.role_id
          WHERE u.username = ?'
    );
    $stmt->execute([trim($username)]);
    $row = $stmt->fetch();

    $passwordOk = password_verify($password, $row['password_hash'] ?? DUMMY_PASSWORD_HASH);
    if (!$row || !$passwordOk) {
        return ['ok' => false, 'reason' => 'invalid'];          // same message for unknown user and wrong password
    }
    if ($row['account_status'] !== 'active') {
        return ['ok' => false, 'reason' => 'inactive'];         // only revealed AFTER the password was correct
    }
    unset($row['password_hash']);
    return ['ok' => true, 'user' => $row];
}

/** Start a logged-in session. A new session id is issued to prevent session fixation. */
function login_user(array $user): void
{
    session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$user['user_id'];
    unset($_SESSION['login_failures'], $_SESSION['login_locked_until']);
}

function logout_user(): void
{
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', time() - 3600, $p['path'], $p['domain'] ?? '', $p['secure'], $p['httponly']);
    }
    session_destroy();
}

/** Seconds the visitor must still wait after too many failed logins (0 = may try). */
function login_wait_seconds(array $session, ?int $now = null): int
{
    $now ??= time();
    return max(0, (int)($session['login_locked_until'] ?? 0) - $now);
}

function login_register_failure(array &$session, ?int $now = null): void
{
    $now ??= time();
    $session['login_failures'] = (int)($session['login_failures'] ?? 0) + 1;
    if ($session['login_failures'] >= LOGIN_MAX_FAILURES) {
        $session['login_locked_until'] = $now + LOGIN_LOCK_SECONDS;
        $session['login_failures'] = 0;
    }
}

/**
 * The currently logged-in user, read fresh from the database on every request,
 * so deactivating an account takes effect immediately. Returns null if not logged in.
 */
function current_user(): ?array
{
    static $cache = false;
    if ($cache !== false) {
        return $cache;
    }
    $id = $_SESSION['user_id'] ?? null;
    if (!$id) {
        return $cache = null;
    }
    $stmt = db()->prepare(
        'SELECT u.user_id, u.full_name, u.username, u.account_status, u.must_change_password, r.role_name
           FROM users u JOIN roles r ON r.role_id = u.role_id WHERE u.user_id = ?'
    );
    $stmt->execute([(int)$id]);
    $user = $stmt->fetch();
    if (!$user || $user['account_status'] !== 'active') {
        logout_user();
        return $cache = null;
    }
    return $cache = $user;
}

function is_attorney(?array $user): bool { return $user !== null && $user['role_name'] === ROLE_ATTORNEY; }
function is_staff(?array $user): bool    { return $user !== null && $user['role_name'] === ROLE_STAFF; }

/** Put this at the top of every protected page. Returns the logged-in user. */
function require_login(bool $allowPasswordChangePage = false): array
{
    $user = current_user();
    if ($user === null) {
        start_session();
        flash('warning', 'Please sign in to continue.');
        redirect('auth/login.php');
    }
    if ((int)$user['must_change_password'] === 1 && !$allowPasswordChangePage) {
        redirect('auth/change_password.php');
    }
    return $user;
}

/** Stop with an "Access denied" page unless the user has one of the allowed roles. */
function require_role(array $user, string ...$roles): void
{
    if (!in_array($user['role_name'], $roles, true)) {
        http_response_code(403);
        $pageTitle = 'Access denied';
        $activeNav = '';
        require __DIR__ . '/header.php';
        echo '<div class="panel p-4"><h2 class="heading-md">Access denied</h2>'
           . '<p class="mb-0 muted">Your role (' . e($user['role_name']) . ') is not allowed to open this page.</p></div>';
        require __DIR__ . '/footer.php';
        exit;
    }
}

/** Record an important action in activity_logs (only the Managing Attorney can view that log). */
function log_activity(PDO $pdo, int $userId, string $type, string $description, ?string $relatedType = null, ?int $relatedId = null): void
{
    $stmt = $pdo->prepare(
        'INSERT INTO activity_logs (user_id, activity_type, description, related_record_type, related_record_id)
         VALUES (?, ?, ?, ?, ?)'
    );
    $stmt->execute([$userId, $type, $description, $relatedType, $relatedId]);
}
