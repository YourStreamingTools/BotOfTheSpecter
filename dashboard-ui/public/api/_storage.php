<?php
// Beta stand-in for the live includes/storage_used.php: the same variables ($max_storage_size, $current_storage_used, $storage_percentage and the paths).
// Pages that only show the figure get the cached copy at once (an old one is refreshed after the response). Set $storageFresh = true before including to walk the folders now (uploads and quota checks).
// Folders are only created on a fresh run, and only the media folder; writers create any other folder they need.
require __DIR__ . '/_paths.php';

$base_storage_size = 20 * 1024 * 1024;
$betaAccess = false;
$storageUserId = $_SESSION['user_id'] ?? 0;
if ($storageUserId > 0) {
    require_once '/var/www/config/db_connect.php';
    $betaCheckStmt = $conn->prepare('SELECT beta_access FROM users WHERE id = ?');
    if ($betaCheckStmt) {
        $betaCheckStmt->bind_param('i', $storageUserId);
        $betaCheckStmt->execute();
        if ($betaRow = $betaCheckStmt->get_result()->fetch_assoc()) {
            $betaAccess = ($betaRow['beta_access'] == 1);
        }
        $betaCheckStmt->close();
    }
}
if ($betaAccess) {
    $max_storage_size = 500 * 1024 * 1024;
} else {
    // The tier comes from the session (set by beta_ensure_tier); the live file asked a check_subscription.php that does not exist on this host.
    $tier = $_SESSION['tier'] ?? 'None';
    switch ($tier) {
        case '1000': $max_storage_size = 50 * 1024 * 1024; break;
        case '2000': $max_storage_size = 100 * 1024 * 1024; break;
        case '3000': $max_storage_size = 200 * 1024 * 1024; break;
        case '4000': $max_storage_size = 500 * 1024 * 1024; break;
        default: $max_storage_size = 20 * 1024 * 1024; break;
    }
}

require_once __DIR__ . '/_storage_walk.php';
$storageFreshNow = !empty($storageFresh);
$storageCached = null;
$storageCacheFile = beta_storage_cache_file($username);
if (!$storageFreshNow && is_file($storageCacheFile)) {
    $storageCached = json_decode((string) @file_get_contents($storageCacheFile), true);
    if (!is_array($storageCached) || !isset($storageCached['used'])) $storageCached = null;
}
if ($storageCached !== null) {
    // A cached figure is shown whatever its age; an old one is refreshed after this response is sent.
    $current_storage_used = (int) $storageCached['used'];
    if (time() - (int) ($storageCached['built'] ?? 0) > 120) beta_storage_refresh_after_response($username);
} else {
    // Fresh runs (uploads, quota checks) and a first-ever visit walk the folders now.
    if ($storageFreshNow) {
        ensureDirectoryWritable($media_path);
        $GLOBALS['beta_storage_rebuild'] = $username;
    }
    $current_storage_used = beta_storage_walk($username);
    beta_storage_write_cache($username, $current_storage_used);
}
$storage_percentage = ($current_storage_used / $max_storage_size) * 100;
