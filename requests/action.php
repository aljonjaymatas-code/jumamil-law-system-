<?php
/** Handles the buttons on the request page (add/remove client, change role, complete, cancel). POST only. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
start_session();
$user = require_login();
require_permission($user, 'request.manage');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { redirect('requests/'); }
require_csrf();

$pdo = db();
$id = ctype_digit((string)($_POST['request_id'] ?? '')) ? (int)$_POST['request_id'] : 0;
if ($id <= 0 || !request_find($pdo, $id)) { flash('danger', 'That request does not exist.'); redirect('requests/'); }
$uid = (int)$user['user_id'];
$intval = fn($k) => ctype_digit((string)($_POST[$k] ?? '')) ? (int)$_POST[$k] : 0;

try {
    switch ($_POST['action'] ?? '') {
        case 'add_party':
            request_add_party($pdo, $id, $intval('client_id'), (string)($_POST['party_role'] ?? ''), $uid);
            flash('success', 'Client added to the request.');
            break;
        case 'update_role':
            request_update_party_role($pdo, $id, $intval('request_client_id'), (string)($_POST['party_role'] ?? ''), $uid);
            flash('success', 'Role updated.');
            break;
        case 'remove_party':
            request_remove_party($pdo, $id, $intval('request_client_id'), $uid);
            flash('success', 'Client removed from the request.');
            break;
        case 'complete':
            request_complete($pdo, $id, $uid);
            flash('success', 'Request #' . $id . ' is now completed and locked.');
            break;
        case 'cancel':
            $n = request_cancel($pdo, $id, (string)($_POST['reason'] ?? ''), $uid);
            flash('success', 'Request #' . $id . ' was cancelled' . ($n ? " ($n unsigned document" . ($n === 1 ? '' : 's') . ' cancelled with it).' : '.'));
            break;
        default:
            flash('danger', 'Unknown action.');
    }
} catch (RuleViolation $ex) {
    flash('danger', $ex->getMessage());
} catch (PDOException $ex) {
    error_log('Request action failed: ' . $ex->getMessage());
    flash('danger', 'The change could not be saved. Please try again.');
}
redirect('requests/view.php?id=' . $id);
