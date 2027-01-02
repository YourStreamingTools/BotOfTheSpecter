<?php
// Hand-written (not generated). S3 settings of each channel in the "Record other channels" card on
// the Streaming page: use the default bucket or a custom one, and copy automatically or not.
// Tables: website.user_s3_channel_settings / watched_recordings (migrations/website/20270102_0002 and 0003).
// stream/s3_copy_queue.py queues the copies and stream/s3_vod_uploader.py sends them.
require_once dirname(__DIR__) . '/_live.php';
$userLanguage = $_SESSION['language'] ?? 'EN';
include_once '/var/www/dashboard/lang/i18n.php';
require_once '/var/www/config/db_connect.php';
include '/var/www/dashboard/includes/userdata.php';
require_once '/var/www/dashboard/includes/user_s3.php';

function beta_ws3_out(int $code, array $body): never {
    while (ob_get_level() > 0) { ob_end_clean(); }
    http_response_code($code); header('Content-Type: application/json'); header('Cache-Control: no-store');
    echo json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE); exit();
}
function beta_ws3_fail(string $msg, int $code = 400): never { beta_ws3_out($code, ['success' => false, 'error' => $msg]); }

$isActAsUser = isset($isActAs) && $isActAs === true;
$userId = (int) ($user_id ?? ($_SESSION['user_id'] ?? 0));
session_write_close();
if ($userId <= 0) beta_ws3_fail('Not signed in.', 401);

function beta_ws3_page(mysqli $conn, int $userId, bool $actAs, string $message = ''): never {
    $channels = [];
    foreach (user_s3_watched_rows($conn, $userId) as $login => $row) {
        $pub = user_s3_watched_public($row);
        $channels[$login] = $actAs ? ['mode' => $pub['mode'], 'auto_copy' => $pub['auto_copy'], 'connected' => $pub['connected']] : $pub;
    }
    beta_ws3_out(200, ['success' => true, 'act_as' => $actAs, 'ready' => user_s3_watched_ready($conn), 'message' => $message, 'channels' => (object) $channels]);
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        if (array_diff(array_keys($_GET), ['_ts'])) beta_ws3_fail('Unknown action.');
        beta_ws3_page($conn, $userId, $isActAsUser);
    }
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $_GET) beta_ws3_fail('Unknown action.', 405);
    if ($isActAsUser) beta_ws3_fail('Changes are disabled while acting as another user.', 403);
    if (!user_s3_watched_ready($conn)) beta_ws3_fail('This is not set up yet (the website migration has not been run).', 503);
    foreach ($_POST as $v) if (!is_string($v)) beta_ws3_fail('Unknown action.');
    foreach (['endpoint' => 500, 'region' => 64, 'bucket' => 255, 'prefix' => 255, 'access_key' => 255, 'secret_key' => 512] as $k => $max) {
        $v = (string) ($_POST[$k] ?? '');
        if (mb_strlen($v) > $max || preg_match('/[\x00-\x1f\x7f]/', $v)) beta_ws3_fail('That S3 setting is not valid.');
    }
    $action = (string) ($_POST['action'] ?? '');
    $channel = strtolower(trim((string) ($_POST['channel'] ?? '')));
    $st = $conn->prepare('SELECT channel_login, display_name FROM watched_record_channels WHERE user_id = ? AND channel_login = ? LIMIT 1');
    $st->bind_param('is', $userId, $channel);
    $st->execute();
    $listed = $st->get_result()->fetch_assoc();
    $st->close();
    if (!$listed) beta_ws3_fail('That channel is not on your list.', 404);
    $channel = (string) $listed['channel_login'];
    $name = (string) ($listed['display_name'] ?: $channel);
    if ($action === 'save') {
        $mode = (string) ($_POST['mode'] ?? '');
        if (!in_array($mode, ['default', 'custom'], true)) beta_ws3_fail('Choose the default or a custom bucket.');
        $saved = user_s3_watched_save($conn, $userId, $channel, $mode, ($_POST['auto_copy'] ?? '') === '1', [
            'endpoint' => $_POST['endpoint'] ?? '', 'region' => $_POST['region'] ?? '', 'bucket' => $_POST['bucket'] ?? '',
            'prefix' => $_POST['prefix'] ?? '', 'access_key' => $_POST['access_key'] ?? '', 'secret_key' => $_POST['secret_key'] ?? '',
            'path_style' => ($_POST['path_style'] ?? '') === '1',
        ]);
        if (empty($saved['ok'])) beta_ws3_fail(user_s3_error_message((string) ($saved['error'] ?? 'db'), (string) ($saved['detail'] ?? '')));
        beta_ws3_page($conn, $userId, false, $mode === 'custom' ? "Custom bucket saved for $name. A test write succeeded." : "Saved. Recordings of $name use your default bucket.");
    }
    if ($action === 'remove') {
        $n = user_s3_watched_remove($conn, $userId, $channel);
        if ($n === null) beta_ws3_fail('The custom bucket could not be removed. Please try again.', 500);
        beta_ws3_page($conn, $userId, false, "Custom bucket removed for $name." . ($n > 0 ? " $n waiting " . ($n === 1 ? 'copy was' : 'copies were') . ' cancelled.' : ''));
    }
    beta_ws3_fail('Unknown action.');
} catch (mysqli_sql_exception $e) {
    beta_ws3_fail('Your settings could not be loaded or saved. Please try again.', 503);
}
