<?php
/** Shows an original scan in the browser. Signed-in users only; the checksum is verified first. The file is never changed. */
require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/functions.php';
start_session();
$user = require_login();
$id = ctype_digit((string)($_GET['id'] ?? '')) ? (int)$_GET['id'] : 0;
$scan = $id > 0 ? scan_find(db(), $id) : null;
if (!$scan) { http_response_code(404); exit('Scan not found.'); }
try { $path = scan_verified_path($scan); }
catch (RuleViolation $ex) {
    http_response_code(500);
    exit('<!doctype html><meta charset="utf-8"><title>Integrity warning</title><body style="font-family:Segoe UI,Arial,sans-serif;max-width:560px;margin:60px auto"><h2>Integrity warning</h2><p>'
        . htmlspecialchars($ex->getMessage()) . '</p><p><a href="' . htmlspecialchars(url('archive/scan.php?id=' . $id)) . '">Back to the scan</a></p></body>');
}
header('Content-Type: application/pdf');
header('Content-Disposition: inline; filename="scan-' . $id . '.pdf"');
header('Content-Length: ' . filesize($path));
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, no-store');
readfile($path);
