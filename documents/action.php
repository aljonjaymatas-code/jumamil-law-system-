<?php
/** Buttons on the document page. POST only. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
start_session();
$user = require_login();
require_permission($user, 'document.manage');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { redirect('documents/'); }
require_csrf();

$pdo = db();
$id = ctype_digit((string)($_POST['document_id'] ?? '')) ? (int)$_POST['document_id'] : 0;
if ($id <= 0 || !document_find($pdo, $id)) { flash('danger', 'That document does not exist.'); redirect('documents/'); }

try {
    $action = $_POST['action'] ?? '';
    if ($action === 'cancel') {
        document_cancel($pdo, $id, (string)($_POST['reason'] ?? ''), (int)$user['user_id']);
        flash('success', 'Document #' . $id . ' was cancelled.');
    } elseif ($action === 'submit') {
        $number = document_submit($pdo, $id, (string)($_POST['note'] ?? ''), (int)$user['user_id']);
        flash('success', 'Version ' . $number . ' was submitted for review. The document is locked until it is reviewed.');
    } else {
        flash('danger', 'Unknown action.');
    }
} catch (RuleViolation $ex) {
    flash('danger', $ex->getMessage());
} catch (PDOException $ex) {
    error_log('Document action failed: ' . $ex->getMessage());
    flash('danger', 'The change could not be saved. Please try again.');
}
redirect('documents/view.php?id=' . $id);
