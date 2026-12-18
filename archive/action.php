<?php
/** Verify archive details. POST only. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
start_session();
$user = require_login();
require_permission($user, 'archive.verify');
if ($_SERVER['REQUEST_METHOD'] !== 'POST') { redirect('archive/'); }
require_csrf();
$id = ctype_digit((string)($_POST['archive_id'] ?? '')) ? (int)$_POST['archive_id'] : 0;
if ($id <= 0 || !archive_find(db(), $id)) { flash('danger', 'That archive record does not exist.'); redirect('archive/?tab=records'); }
try {
    if (($_POST['action'] ?? '') === 'verify') { archive_metadata_verify(db(), $id, (int)$user['user_id']); flash('success', 'The details were verified.'); }
    else { flash('danger', 'Unknown action.'); }
} catch (RuleViolation $ex) { flash('danger', $ex->getMessage()); }
catch (PDOException $ex) { error_log('Verify failed: ' . $ex->getMessage()); flash('danger', 'The change could not be saved. Please try again.'); }
redirect('archive/view.php?id=' . $id);
