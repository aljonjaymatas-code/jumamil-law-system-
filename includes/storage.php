<?php
/** Reading files from the private storage folder (storage/private). Never reachable from the web. */
require_once __DIR__ . '/helpers.php';

const STORAGE_ROOT = __DIR__ . '/../storage/private';
const STORAGE_MAX_BYTES = 2000000;

/**
 * Turn a stored location such as "templates/affidavit/v1.html" into a real file path,
 * refusing anything that could escape the private folder. Returns null if it is not a safe, existing file.
 */
function storage_safe_path(string $relative): ?string
{
    if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '\\') || str_starts_with($relative, '/')
        || preg_match('#(^|/)\.\.(/|$)#', $relative) || preg_match('/^[A-Za-z]:/', $relative)) {
        return null;
    }
    $root = realpath(STORAGE_ROOT);
    $full = realpath(STORAGE_ROOT . '/' . $relative);
    if ($root === false || $full === false || !is_file($full)) { return null; }
    $root = str_replace('\\', '/', $root);
    $full = str_replace('\\', '/', $full);
    return str_starts_with($full, $root . '/') ? $full : null;
}

/** Read a stored file and check it still matches the SHA-256 recorded when it was uploaded. */
function storage_read(string $relative, string $expectedSha256): string
{
    $path = storage_safe_path($relative);
    if ($path === null) { throw new RuleViolation('The stored file could not be found. Please contact the administrator.'); }
    if (filesize($path) > STORAGE_MAX_BYTES) { throw new RuleViolation('The stored file is too large to open.'); }
    $data = (string)file_get_contents($path);
    if (!hash_equals(strtolower($expectedSha256), hash('sha256', $data))) {
        throw new RuleViolation('The stored file does not match its recorded checksum, so it was not used. Please contact the administrator.');
    }
    return $data;
}

/**
 * Save a NEW file in the private storage folder. It is created exclusively (an existing file is never overwritten)
 * and made read-only. Returns ['sha256' => ..., 'size' => ...]. Used for document version snapshots.
 */
function storage_write_new(string $relative, string $data): array
{
    if ($relative === '' || !preg_match('#^[A-Za-z0-9._/-]+$#', $relative) || str_contains($relative, '..') || str_starts_with($relative, '/')) {
        throw new RuleViolation('The file location is not valid.');
    }
    $full = STORAGE_ROOT . '/' . $relative;
    $dir = dirname($full);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuleViolation('The storage folder could not be created. Please contact the administrator.');
    }
    $handle = @fopen($full, 'xb');                                   // 'x' = fail if the file already exists
    if ($handle === false) { throw new RuleViolation('The version file could not be saved. Please contact the administrator.'); }
    $ok = fwrite($handle, $data) === strlen($data);
    fclose($handle);
    if (!$ok) { @unlink($full); throw new RuleViolation('The version file could not be written completely. Please try again.'); }
    @chmod($full, 0444);
    return ['sha256' => hash('sha256', $data), 'size' => strlen($data)];
}

/** Remove a stored file. Used only to undo a save that did not complete (and by tests). */
function storage_delete(string $relative): void
{
    $path = storage_safe_path($relative);
    if ($path !== null) {
        @chmod($path, 0666);                                          // needed on Windows, where read-only files cannot be deleted
        @unlink($path);
        $root = realpath(STORAGE_ROOT);
        for ($dir = dirname($path); $root !== false && ($real = realpath($dir)) !== false && $real !== $root && str_starts_with($real, $root) && @rmdir($dir); $dir = dirname($dir)) {
            // removes each folder only while it is empty, never the storage root
        }
    }
}

/**
 * Put a file that already exists on disk (an uploaded scan) into private storage. The destination must be new (never overwritten)
 * and is made read-only. $isUpload = true moves a real browser upload; false copies (used by tests).
 * Returns ['sha256' => ..., 'size' => ...].
 */
function storage_store_file(string $sourcePath, string $relative, bool $isUpload): array
{
    if ($relative === '' || !preg_match('#^[A-Za-z0-9._/-]+$#', $relative) || str_contains($relative, '..') || str_starts_with($relative, '/')) {
        throw new RuleViolation('The file location is not valid.');
    }
    $full = STORAGE_ROOT . '/' . $relative;
    $dir = dirname($full);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) { throw new RuleViolation('The storage folder could not be created. Please contact the administrator.'); }
    if (file_exists($full)) { throw new RuleViolation('A file with that storage name already exists. Please try again.'); }
    $ok = $isUpload ? @move_uploaded_file($sourcePath, $full) : @copy($sourcePath, $full);
    if (!$ok) { throw new RuleViolation('The file could not be saved. Please try again or contact the administrator.'); }
    @chmod($full, 0444);
    return ['sha256' => hash_file('sha256', $full), 'size' => (int)filesize($full)];
}
