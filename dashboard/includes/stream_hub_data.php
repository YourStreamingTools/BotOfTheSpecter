<?php
/**
 * Shared Stream hub data, POST handlers, and AJAX for streaming.php.
 * Expects dashboard bootstrap: $db, $conn, userdata, stream.php, twitch.php, youtube.php, stream_api_client.php, vod_reruns.php.
 */

if (!function_exists('isSafeRecorderFileName')) {
    function isSafeRecorderFileName($fileName): bool
    {
        if (!is_string($fileName) || $fileName === '') {
            return false;
        }
        if (strpos($fileName, '/') !== false || strpos($fileName, '\\') !== false || strpos($fileName, "\0") !== false) {
            return false;
        }
        if ($fileName === '.' || $fileName === '..') {
            return false;
        }
        if (preg_match('/[\x00-\x1F\x7F]/', $fileName) === 1) {
            return false;
        }
        return basename($fileName) === $fileName;
    }
}

if (!function_exists('recordingDisplayName')) {
    function recordingDisplayName($name, $title = ''): string
    {
        $title = trim((string) $title);
        if ($title !== '') {
            if (str_ends_with(strtolower($title), '.mp4')) {
                $title = substr($title, 0, -4);
            }
            return $title;
        }
        $base = (string) $name;
        $lower = strtolower($base);
        if (str_ends_with($lower, '.part')) {
            $base = substr($base, 0, -5);
            $lower = strtolower($base);
        }
        if (str_ends_with($lower, '.mp4')) {
            $base = substr($base, 0, -4);
        }
        return $base;
    }
}

if (!function_exists('recordingTwitchId')) {
    function recordingTwitchId(array $file): string
    {
        $tid = trim((string) ($file['twitch_video_id'] ?? ''));
        if ($tid !== '') {
            return $tid;
        }
        if (preg_match('/^twitch-([0-9]{1,20})\.mp4(?:\.part)?$/i', (string) ($file['name'] ?? ''), $m)) {
            return $m[1];
        }
        return '';
    }
}

if (!function_exists('recordingFileKind')) {
    function recordingFileKind(array $file): string
    {
        $isTwitch = recordingTwitchId($file) !== '';
        if (!empty($file['is_partial'])) {
            return $isTwitch ? 'storing' : 'recording';
        }
        if ($isTwitch) {
            return 'stored';
        }
        if (($file['storage'] ?? '') === 'user_s3') {
            return 's3';
        }
        if (($file['storage'] ?? '') === 's4') {
            return 'recorded';
        }
        $mtime = (int) ($file['modified'] ?? 0);
        if ($mtime > 0 && (time() - $mtime) >= 0 && (time() - $mtime) < 180) {
            return 'recording';
        }
        return 'recorded';
    }
}

if (!function_exists('formatBytes')) {
    function formatBytes($bytes): string
    {
        $bytes = (int) $bytes;
        if ($bytes < 1024) {
            return $bytes . ' B';
        }
        if ($bytes < 1024 * 1024) {
            return round($bytes / 1024, 2) . ' KB';
        }
        if ($bytes < 1024 * 1024 * 1024) {
            return round($bytes / (1024 * 1024), 2) . ' MB';
        }
        return round($bytes / (1024 * 1024 * 1024), 2) . ' GB';
    }
}

if (!function_exists('stream_hub_format_duration')) {
    function stream_hub_format_duration($seconds): string
    {
        if ($seconds === null || $seconds === '' || !is_numeric($seconds) || (int) $seconds < 0) {
            return '—';
        }
        $seconds = (int) $seconds;
        return sprintf('%d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }
}

if (!function_exists('stream_hub_fetch_helix_videos')) {
    function stream_hub_fetch_helix_videos(string $accessToken, string $clientId, string $channelUserId, int $maxItems = 1000): array
    {
        $videos = [];
        $cursor = '';
        $error = '';
        $maxItems = max(1, min(1000, $maxItems));
        while (count($videos) < $maxItems) {
            $query = [
                'user_id' => $channelUserId,
                'first' => min(100, $maxItems - count($videos)),
            ];
            if ($cursor !== '') {
                $query['after'] = $cursor;
            }
            $url = 'https://api.twitch.tv/helix/videos?' . http_build_query($query);
            $ch = curl_init($url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 25);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Authorization: Bearer ' . $accessToken,
                'Client-Id: ' . $clientId,
            ]);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $curlErr = curl_error($ch);
            if ($curlErr !== '' || $code !== 200) {
                $error = t('youtube_vod_helix_failed');
                break;
            }
            $json = json_decode((string) $body, true);
            $page = is_array($json['data'] ?? null) ? $json['data'] : [];
            if (!$page) {
                break;
            }
            $space = $maxItems - count($videos);
            if (count($page) > $space) {
                $page = array_slice($page, 0, $space);
            }
            $videos = array_merge($videos, $page);
            $cursor = (string) ($json['pagination']['cursor'] ?? '');
            if ($cursor === '') {
                break;
            }
        }
        return [
            'videos' => $videos,
            'error' => $error,
            'capped' => $cursor !== '' && count($videos) >= $maxItems,
        ];
    }
}

function stream_hub_wants_json(): bool
{
    $xhr = strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) === 'xmlhttprequest';
    $accept = strtolower((string) ($_SERVER['HTTP_ACCEPT'] ?? ''));
    return $xhr || str_contains($accept, 'application/json');
}

function stream_hub_json(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit();
}

function stream_hub_redirect(string $hash = '', string $message = '', string $alertClass = ''): void
{
    if ($message !== '') {
        $_SESSION['stream_hub_message'] = $message;
        $_SESSION['stream_hub_alert'] = $alertClass !== '' ? $alertClass : 'is-info';
    }
    $target = 'streaming.php';
    if ($hash !== '') {
        $target .= '#' . ltrim($hash, '#');
    }
    header('Location: ' . $target);
    exit();
}

$isActAsUser = isset($isActAs) && $isActAs === true;
$userId = (int) ($user_id ?? ($_SESSION['user_id'] ?? 0));
$recorderUsername = isset($username) && $username !== '' ? (string) $username : (string) ($_SESSION['username'] ?? 'unknown');
$streamApiBase = rtrim((string) ($stream_api_base ?? ''), '/');
$streamApiTimeout = (int) ($stream_api_timeout ?? 30);
$streamUserApiKey = (string) ($api_key ?? ($_SESSION['api_key'] ?? ''));
$vodsCdnBase = rtrim((string) ($vods_cdn_base ?? 'https://vods.botofthespecter.com'), '/');
$specterKey = $streamUserApiKey;
$rtmpsUrl = rtrim((string) ($stream_rtmps_url ?? 'rtmps://syd1.stream.botofthespecter.com:1935/app'), '/');
$canIngest = !empty($is_admin) || !empty($betaAccess) || (isset($betaPrograms) && is_array($betaPrograms) && in_array('streaming', $betaPrograms, true));
// Phone camera relay (MediaMTX beside stream.py): same region host as the RTMPS ingest.
$cameraHost = (string) (parse_url($rtmpsUrl, PHP_URL_HOST) ?: 'syd1.stream.botofthespecter.com');
$cameraLogin = strtolower($recorderUsername);
$cameraIngestUrl = "rtmps://{$cameraHost}:1935/camera";
$cameraSrtUrl = "srt://{$cameraHost}:8890?streamid=read:camera/{$cameraLogin}/main:{$cameraLogin}:PASSWORD";
$cameraWebUrl = "https://{$cameraHost}:8889/camera/{$cameraLogin}/main/";
$cameraPasswordSet = false;
if ($userId > 0 && isset($conn) && $conn instanceof mysqli) {
    try {
        $camStmt = $conn->prepare("SELECT camera_password_hash FROM users WHERE id = ? LIMIT 1");
        if ($camStmt) {
            $camStmt->bind_param("i", $userId);
            $camStmt->execute();
            $camRow = $camStmt->get_result()->fetch_assoc();
            $cameraPasswordSet = !empty($camRow['camera_password_hash']);
            $camStmt->close();
        }
    } catch (mysqli_sql_exception $e) {
        // Column not migrated yet; the card still shows, saving reports the failure.
    }
}
$canYoutube = function_exists('youtube_admin_testing') && youtube_admin_testing();
$unlimitedStorage = in_array(strtolower($recorderUsername), ['botofthespecter', 'gfaundead'], true);

$saveStatus = null;
$autoRecordEnabled = 0;
$twitchKey = '';
$forwardToTwitch = 0;
$settingsId = null;
$hasSlot = false;
$quotaBytes = 0;
// youtube_vertical is the 9:16 stream sent to our own ingest (stream.py); twitch-recorder.py forwards the others.
$allowedForwardServices = ['youtube', 'youtube_vertical', 'kick', 'trovo'];
$forwardServiceLabels = [
    'youtube' => 'YouTube',
    'youtube_vertical' => 'YouTube Vertical (9:16)',
    'kick' => 'Kick.com',
    'trovo' => 'Trovo.live',
];
$forwardServiceIcons = [
    'youtube' => ['type' => 'img', 'value' => 'https://cdn.brandfetch.io/idVfYwcuQz/theme/dark/symbol.svg?c=1bxid64Mup7aczewSAYMX&t=1728452988041'],
    'youtube_vertical' => ['type' => 'img', 'value' => 'https://cdn.brandfetch.io/idVfYwcuQz/theme/dark/symbol.svg?c=1bxid64Mup7aczewSAYMX&t=1728452988041'],
    'kick' => ['type' => 'img', 'value' => 'https://cdn.brandfetch.io/id3gkQXO6j/w/400/h/400/theme/dark/icon.jpeg?c=1bxid64Mup7aczewSAYMX&t=1752548681236'],
    'trovo' => ['type' => 'img', 'value' => 'https://cdn.brandfetch.io/idiHGB0VOK/theme/dark/logo.svg?c=1bxid64Mup7aczewSAYMX&t=1772202851934'],
];
$forwardSettings = [];

$loadStmt = $db->prepare("SELECT enabled FROM auto_record_settings WHERE id = 1 LIMIT 1");
if ($loadStmt) {
    $loadStmt->execute();
    $loadResult = $loadStmt->get_result();
    if ($loadResult && $row = $loadResult->fetch_assoc()) {
        $autoRecordEnabled = (int) ($row['enabled'] ?? 0);
    }
    $loadStmt->close();
}

$loadFwdStmt = $db->prepare("SELECT service, stream_key, enabled FROM stream_forward_settings WHERE service IN ('youtube', 'youtube_vertical', 'kick', 'trovo')");
if ($loadFwdStmt) {
    $loadFwdStmt->execute();
    $loadFwdResult = $loadFwdStmt->get_result();
    while ($fwdRow = $loadFwdResult->fetch_assoc()) {
        $forwardSettings[$fwdRow['service']] = [
            'stream_key' => $fwdRow['stream_key'] ?? '',
            'enabled' => (int) ($fwdRow['enabled'] ?? 0),
        ];
    }
    $loadFwdStmt->close();
}
foreach ($allowedForwardServices as $svc) {
    if (!isset($forwardSettings[$svc])) {
        $forwardSettings[$svc] = ['stream_key' => '', 'enabled' => 0];
    }
}

$loadStreamStmt = $db->prepare("SELECT id, twitch_key, forward_to_twitch FROM streaming_settings ORDER BY id ASC LIMIT 1");
if ($loadStreamStmt) {
    $loadStreamStmt->execute();
    $loadStreamResult = $loadStreamStmt->get_result();
    if ($loadStreamResult && $row = $loadStreamResult->fetch_assoc()) {
        $settingsId = (int) ($row['id'] ?? 0);
        $twitchKey = (string) ($row['twitch_key'] ?? '');
        $forwardToTwitch = (int) ($row['forward_to_twitch'] ?? 0);
    }
    $loadStreamStmt->close();
}

if ($userId > 0 && isset($conn) && $conn instanceof mysqli) {
    $slotStmt = $conn->prepare("SELECT quota_bytes, bonus_bytes FROM stream_storage_slots WHERE user_id = ? LIMIT 1");
    if ($slotStmt) {
        $slotStmt->bind_param("i", $userId);
        $slotStmt->execute();
        $slotResult = $slotStmt->get_result();
        if ($slotResult && $slotRow = $slotResult->fetch_assoc()) {
            $hasSlot = true;
            $rawQuota = $slotRow['quota_bytes'];
            $quotaBytes = ($rawQuota === null) ? (100 * 1024 * 1024 * 1024) : (int) $rawQuota;
            $quotaBytes = $quotaBytes === 0 ? 0 : $quotaBytes + (int) ($slotRow['bonus_bytes'] ?? 0);
        }
        $slotStmt->close();
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_recording_settings'])) {
    $autoRecordEnabled = isset($_POST['auto_record']) ? 1 : 0;
    $saveStmt = $db->prepare("REPLACE INTO auto_record_settings (id, enabled) VALUES (1, ?)");
    if ($saveStmt) {
        $saveStmt->bind_param("i", $autoRecordEnabled);
        $ok = $saveStmt->execute();
        $saveStmt->close();
        stream_hub_redirect('record', $ok ? t('recording_status_setting_updated') : t('recording_status_setting_save_failed'), $ok ? 'is-success' : 'is-danger');
    }
    stream_hub_redirect('record', t('recording_status_setting_prepare_failed'), 'is-danger');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_forward_settings'])) {
    $verticalKey = trim((string) ($_POST['forward_youtube_vertical_key'] ?? ''));
    $verticalOn = isset($_POST['forward_youtube_vertical_enabled']);
    if ($verticalKey !== '' && !preg_match('/^[A-Za-z0-9_-]{1,128}$/', $verticalKey)) {
        stream_hub_redirect('forward', 'The YouTube Vertical stream key is not valid. Paste only the key, not the server address.', 'is-danger');
    }
    if ($verticalOn && $verticalKey === '') {
        stream_hub_redirect('forward', 'Enter a stream key for YouTube Vertical before turning it on.', 'is-danger');
    }
    if ($verticalKey !== '' && $verticalKey === trim((string) ($_POST['forward_youtube_key'] ?? ''))) {
        stream_hub_redirect('forward', 'YouTube Vertical needs a different stream key from your main YouTube stream.', 'is-danger');
    }
    $fwdSaveOk = true;
    foreach ($allowedForwardServices as $svc) {
        // A page opened before a service was added does not send it, so leave what is saved.
        if (!isset($_POST["forward_{$svc}_key"])) {
            continue;
        }
        $streamKey = trim(strip_tags((string) ($_POST["forward_{$svc}_key"] ?? '')));
        $fwdEnabled = isset($_POST["forward_{$svc}_enabled"]) ? 1 : 0;
        $fwdStmt = $db->prepare(
            "INSERT INTO stream_forward_settings (service, stream_key, enabled)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE stream_key = VALUES(stream_key), enabled = VALUES(enabled)"
        );
        if ($fwdStmt) {
            $fwdStmt->bind_param("ssi", $svc, $streamKey, $fwdEnabled);
            if (!$fwdStmt->execute()) {
                $fwdSaveOk = false;
            }
            $fwdStmt->close();
        } else {
            $fwdSaveOk = false;
        }
        $forwardSettings[$svc] = ['stream_key' => $streamKey, 'enabled' => $fwdEnabled];
    }
    stream_hub_redirect(
        'forward',
        $fwdSaveOk ? t('recording_status_forward_saved') : t('recording_status_forward_save_failed'),
        $fwdSaveOk ? 'is-success' : 'is-danger'
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && (isset($_POST['save_camera_password']) || isset($_POST['clear_camera_password']))) {
    $camOk = false;
    $camHash = null;
    $camMessage = t('camera_password_save_failed');
    if (isset($_POST['save_camera_password'])) {
        $camPassword = (string) ($_POST['camera_password'] ?? '');
        // Goes inside SRT stream IDs and URLs, so keep it to URL-safe characters.
        if (!preg_match('/^[A-Za-z0-9_-]{8,64}$/', $camPassword)) {
            stream_hub_redirect('camera', t('camera_password_invalid'), 'is-danger');
        }
        $camHash = password_hash($camPassword, PASSWORD_BCRYPT);
    }
    if ($userId > 0 && isset($conn) && $conn instanceof mysqli) {
        try {
            $camStmt = $conn->prepare("UPDATE users SET camera_password_hash = ? WHERE id = ?");
            if ($camStmt) {
                $camStmt->bind_param("si", $camHash, $userId);
                $camOk = $camStmt->execute();
                $camStmt->close();
            }
        } catch (mysqli_sql_exception $e) {
            $camOk = false;
        }
    }
    if ($camOk) {
        $camMessage = $camHash === null ? t('camera_password_cleared') : t('camera_password_saved');
    }
    stream_hub_redirect('camera', $camMessage, $camOk ? 'is-success' : 'is-danger');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['save_streaming_settings'])) {
    $twitchKey = trim((string) ($_POST['twitch_key'] ?? ''));
    $forwardToTwitch = isset($_POST['forward_to_twitch']) ? 1 : 0;
    $ok = false;
    if ($settingsId) {
        $saveStmt = $db->prepare("UPDATE streaming_settings SET twitch_key = ?, forward_to_twitch = ? WHERE id = ?");
        if ($saveStmt) {
            $saveStmt->bind_param("sii", $twitchKey, $forwardToTwitch, $settingsId);
            $ok = $saveStmt->execute();
            $saveStmt->close();
        }
    } else {
        $saveStmt = $db->prepare("INSERT INTO streaming_settings (twitch_key, forward_to_twitch) VALUES (?, ?)");
        if ($saveStmt) {
            $saveStmt->bind_param("si", $twitchKey, $forwardToTwitch);
            $ok = $saveStmt->execute();
            if ($ok) {
                $settingsId = (int) $db->insert_id;
            }
            $saveStmt->close();
        }
    }
    stream_hub_redirect(
        'ingest',
        $ok ? t('streaming_settings_saved_success') : t('streaming_settings_save_failed'),
        $ok ? 'is-success' : 'is-danger'
    );
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save_s3_settings') {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('s3_vod_actas_disabled')], 403);
            }
            stream_hub_redirect('s3', t('s3_vod_actas_disabled'), 'is-warning');
        }
        $saved = user_s3_save($conn, $userId, [
            'endpoint' => (string) ($_POST['s3_endpoint'] ?? ''),
            'region' => (string) ($_POST['s3_region'] ?? ''),
            'bucket' => (string) ($_POST['s3_bucket'] ?? ''),
            'prefix' => (string) ($_POST['s3_prefix'] ?? ''),
            'access_key' => (string) ($_POST['s3_access_key'] ?? ''),
            'secret_key' => (string) ($_POST['s3_secret_key'] ?? ''),
            'path_style' => isset($_POST['s3_path_style']),
            'auto_copy' => isset($_POST['s3_auto_copy']),
        ]);
        $ok = !empty($saved['ok']);
        $msg = $ok ? t('s3_vod_saved') : user_s3_error_message((string) ($saved['error'] ?? 'db'), (string) ($saved['detail'] ?? ''));
        if ($wantsJson) {
            stream_hub_json(['ok' => $ok, 'message' => $msg], $ok ? 200 : 400);
        }
        stream_hub_redirect('s3', $msg, $ok ? 'is-success' : 'is-warning');
    }
    if ($action === 'disconnect_s3') {
        if ($isActAsUser) {
            stream_hub_redirect('s3', t('s3_vod_actas_disabled'), 'is-warning');
        }
        user_s3_delete($conn, $userId);
        stream_hub_redirect('s3', t('s3_vod_disconnected'), 'is-success');
    }
    if ($action === 'send_library_s3') {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('s3_vod_actas_disabled')], 403);
            }
            stream_hub_redirect('library', t('s3_vod_actas_disabled'), 'is-warning');
        }
        $filename = trim((string) ($_POST['filename'] ?? ''));
        $fileTitle = trim((string) ($_POST['file_title'] ?? ''));
        $queued = user_s3_enqueue($conn, $userId, $filename, $fileTitle !== '' ? $fileTitle : null);
        $ok = !empty($queued['ok']);
        $msg = $ok ? t('s3_vod_queued') : user_s3_error_message((string) ($queued['error'] ?? 'db'));
        if ($ok && !empty($queued['already']) && ($queued['status'] ?? '') === 'done') {
            $msg = t('s3_vod_already_done');
        } elseif ($ok && !empty($queued['already'])) {
            $msg = t('s3_vod_already_queued');
        }
        if ($wantsJson) {
            stream_hub_json([
                'ok' => $ok,
                'status' => (string) ($queued['status'] ?? ''),
                'filename' => $filename,
                'message' => $msg,
            ], $ok ? 200 : 400);
        }
        stream_hub_redirect('library', $msg, $ok ? 'is-success' : 'is-warning');
    }
    if ($action === 'restore_s3_local') {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('s3_vod_actas_disabled')], 403);
            }
            stream_hub_redirect('library', t('s3_vod_actas_disabled'), 'is-warning');
        }
        $objectKey = trim((string) ($_POST['object_key'] ?? ''));
        // Dots inside a name are fine; only a whole ".." segment steps up a folder.
        $keyOk = $objectKey !== ''
            && strlen($objectKey) <= 512
            && !in_array('..', explode('/', $objectKey), true)
            && !str_contains($objectKey, '\\')
            && !str_contains($objectKey, "\0")
            && str_ends_with(strtolower($objectKey), '.mp4');
        if (!$keyOk) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('recording_restore_failed')], 400);
            }
            stream_hub_redirect('library', t('recording_restore_failed'), 'is-danger');
        }
        $restore = streamApiRequest(
            $streamApiBase,
            $streamUserApiKey,
            '/api/me/recordings/restore-s3',
            30,
            'POST',
            ['object_key' => $objectKey]
        );
        $http = (int) ($restore['http'] ?? 0);
        $body = json_decode((string) ($restore['body'] ?? ''), true);
        $already = is_array($body) && !empty($body['already']);
        if ($restore['ok'] || $http === 202) {
            $msg = $already ? t('recording_restore_already') : t('recording_restore_started');
            if ($wantsJson) {
                stream_hub_json([
                    'ok' => true,
                    'status' => $already ? 'stored' : 'copying',
                    'filename' => is_array($body) ? (string) ($body['filename'] ?? '') : '',
                    'message' => $msg,
                ]);
            }
            stream_hub_redirect('library', $msg, 'is-success');
        }
        if ($http === 507) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'status' => 'full', 'message' => t('recording_restore_full')], 507);
            }
            stream_hub_redirect('library', t('recording_restore_full'), 'is-warning');
        }
        if ($http === 409) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('recording_delete_in_progress')], 409);
            }
            stream_hub_redirect('library', t('recording_delete_in_progress'), 'is-warning');
        }
        $missing = $http === 404;
        $msg = $missing ? t('recording_restore_missing') : t('recording_restore_failed');
        if ($wantsJson) {
            stream_hub_json(['ok' => false, 'message' => $msg], $missing ? 404 : 502);
        }
        stream_hub_redirect('library', $msg, $missing ? 'is-warning' : 'is-danger');
    }
    if ($action === 'send_twitch_s3') {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('s3_vod_actas_disabled')], 403);
            }
            stream_hub_redirect('import', t('s3_vod_actas_disabled'), 'is-warning');
        }
        $vodId = trim((string) ($_POST['vod_id'] ?? ''));
        $vodTitle = trim((string) ($_POST['vod_title'] ?? ''));
        $queued = user_s3_enqueue_twitch_vod($conn, $userId, $vodId, $vodTitle !== '' ? $vodTitle : null);
        $ok = !empty($queued['ok']);
        $msg = $ok ? t('s3_vod_twitch_queued') : user_s3_error_message((string) ($queued['error'] ?? 'db'));
        if ($ok && !empty($queued['already']) && ($queued['status'] ?? '') === 'done') {
            $msg = t('s3_vod_already_done');
        } elseif ($ok && !empty($queued['already'])) {
            $msg = t('s3_vod_already_queued');
        }
        if ($wantsJson) {
            stream_hub_json([
                'ok' => $ok,
                'status' => (string) ($queued['status'] ?? ''),
                'vod_id' => $vodId,
                'filename' => youtube_twitch_video_id_ok($vodId) ? youtube_twitch_filename($vodId) : '',
                'message' => $msg,
            ], $ok ? 200 : 400);
        }
        stream_hub_redirect('import', $msg, $ok ? 'is-success' : 'is-warning');
    }
    if ($action === 'disconnect' && $canYoutube) {
        if ($isActAsUser) {
            if (stream_hub_wants_json()) {
                stream_hub_json(['ok' => false, 'message' => t('youtube_link_actas_disabled')], 403);
            }
            stream_hub_redirect('youtube', t('youtube_link_actas_disabled'), 'is-warning');
        }
        youtube_delete_link($conn, $userId);
        stream_hub_redirect('youtube', t('youtube_disconnected_success'), 'is-success');
    }
    if ($action === 'store_twitch_vod' && $canYoutube) {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'status' => 'actas', 'message' => t('youtube_link_actas_disabled')], 403);
            }
            stream_hub_redirect('library', t('youtube_link_actas_disabled'), 'is-warning');
        }
        $vodId = trim((string) ($_POST['vod_id'] ?? ''));
        $vodTitle = trim((string) ($_POST['vod_title'] ?? ''));
        $pull = streamApiRequest(
            $streamApiBase,
            $streamUserApiKey,
            '/api/me/recordings/pull-twitch',
            30,
            'POST',
            ['vod_id' => $vodId, 'title' => $vodTitle]
        );
        $http = (int) ($pull['http'] ?? 0);
        $pullBody = json_decode((string) ($pull['body'] ?? ''), true);
        $already = is_array($pullBody) && !empty($pullBody['already']);
        if ($pull['ok'] || $http === 202) {
            if ($wantsJson) {
                stream_hub_json([
                    'ok' => true,
                    'status' => $already ? 'stored' : 'pulling',
                    'vod_id' => $vodId,
                    'title' => $vodTitle,
                    'message' => t('youtube_vod_store_started'),
                ]);
            }
            stream_hub_redirect('library', t('youtube_vod_store_started'), 'is-success');
        }
        if ($http === 507) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'status' => 'full', 'vod_id' => $vodId, 'message' => t('youtube_vod_store_full')], 507);
            }
            stream_hub_redirect('library', t('youtube_vod_store_full'), 'is-warning');
        }
        if ($wantsJson) {
            stream_hub_json(['ok' => false, 'status' => 'failed', 'vod_id' => $vodId, 'message' => t('youtube_vod_store_failed')], 502);
        }
        stream_hub_redirect('library', t('youtube_vod_store_failed'), 'is-danger');
    }
    if ($action === 'send_twitch_youtube' && $canYoutube) {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('youtube_link_actas_disabled')], 403);
            }
            stream_hub_redirect('youtube', t('youtube_link_actas_disabled'), 'is-warning');
        }
        $vodId = trim((string) ($_POST['vod_id'] ?? ''));
        $vodTitle = trim((string) ($_POST['vod_title'] ?? ''));
        $durationSeconds = youtube_parse_duration_seconds($_POST['vod_duration'] ?? '');
        $accessToken = (string) ($_SESSION['access_token'] ?? '');
        $helixVideo = youtube_helix_video($accessToken, (string) ($clientID ?? ''), $vodId);
        if (is_array($helixVideo)) {
            $durationSeconds = youtube_parse_duration_seconds($helixVideo['duration'] ?? '') ?? $durationSeconds;
            if ($vodTitle === '' && !empty($helixVideo['title'])) {
                $vodTitle = (string) $helixVideo['title'];
            }
        }
        $limit = youtube_upload_limit_reason($durationSeconds, null);
        if ($limit !== null) {
            $msg = t(youtube_upload_limit_lang_key($limit));
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'error' => $limit, 'vod_id' => $vodId, 'message' => $msg], 400);
            }
            stream_hub_redirect('import', $msg, 'is-warning');
        }
        $queued = youtube_enqueue_twitch_vod(
            $conn,
            $userId,
            $vodId,
            $vodTitle !== '' ? $vodTitle : null,
            null,
            $durationSeconds,
            null
        );
        $ok = !empty($queued['ok']);
        $err = (string) ($queued['error'] ?? '');
        $msg = $ok ? t('youtube_vod_youtube_queued') : t('youtube_vod_youtube_failed');
        if ($ok && !empty($queued['already']) && ($queued['status'] ?? '') === 'done') {
            $msg = t('youtube_upload_already_done');
        } elseif ($ok && !empty($queued['already'])) {
            $msg = t('youtube_upload_already_queued');
        } elseif (!$ok && ($err === 'too_long' || $err === 'too_large')) {
            $msg = t(youtube_upload_limit_lang_key($err));
        } elseif (!$ok && $err === 'not_linked') {
            $msg = t('youtube_upload_not_linked');
        } elseif (!$ok && $err === 'no_upload_scope') {
            $msg = t('youtube_upload_no_scope');
        }
        if ($wantsJson) {
            stream_hub_json([
                'ok' => $ok,
                'status' => (string) ($queued['status'] ?? ''),
                'vod_id' => $vodId,
                'filename' => function_exists('youtube_twitch_filename') ? youtube_twitch_filename($vodId) : '',
                'message' => $msg,
            ], $ok ? 200 : 400);
        }
        stream_hub_redirect('import', $msg, $ok ? 'is-success' : 'is-warning');
    }
    if ($action === 'send_library_youtube' && $canYoutube) {
        $wantsJson = stream_hub_wants_json();
        if ($isActAsUser) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('youtube_link_actas_disabled')], 403);
            }
            stream_hub_redirect('library', t('youtube_link_actas_disabled'), 'is-warning');
        }
        $filename = trim((string) ($_POST['filename'] ?? ''));
        $fileTitle = trim((string) ($_POST['file_title'] ?? ''));
        $twitchId = trim((string) ($_POST['twitch_video_id'] ?? ''));
        $sizeBytes = (int) ($_POST['file_size'] ?? 0);
        $sizeBytes = $sizeBytes > 0 ? $sizeBytes : null;
        $durationSeconds = youtube_parse_duration_seconds($_POST['file_duration'] ?? '');
        if (!youtube_safe_filename($filename)) {
            if ($wantsJson) {
                stream_hub_json(['ok' => false, 'message' => t('youtube_vod_youtube_failed')], 400);
            }
            stream_hub_redirect('library', t('youtube_vod_youtube_failed'), 'is-danger');
        }
        // Trust the stored file's own length over the posted one: recorded
        // files have no Twitch ID, so the posted duration is often empty.
        $listCheck = streamApiRequest($streamApiBase, $streamUserApiKey, '/api/me/recordings', $streamApiTimeout);
        $listRows = $listCheck['ok'] ? json_decode((string) $listCheck['body'], true) : null;
        foreach ((is_array($listRows) && is_array($listRows['files'] ?? null)) ? $listRows['files'] : [] as $listRow) {
            if (is_array($listRow) && (string) ($listRow['name'] ?? '') === $filename) {
                if (isset($listRow['duration_seconds']) && $listRow['duration_seconds'] !== null) {
                    $durationSeconds = max((int) $listRow['duration_seconds'], (int) ($durationSeconds ?? 0));
                }
                $listSize = (int) ($listRow['size_bytes'] ?? $listRow['size'] ?? 0);
                if ($listSize > 0) {
                    $sizeBytes = $listSize;
                }
                break;
            }
        }
        if ($twitchId === '' && preg_match('/^twitch-([0-9]{1,20})\.mp4$/i', $filename, $m)) {
            $twitchId = $m[1];
        }
        if ($twitchId !== '' && youtube_twitch_video_id_ok($twitchId)) {
            $helixVideo = youtube_helix_video((string) ($_SESSION['access_token'] ?? ''), (string) ($clientID ?? ''), $twitchId);
            if (is_array($helixVideo)) {
                $durationSeconds = youtube_parse_duration_seconds($helixVideo['duration'] ?? '') ?? $durationSeconds;
                if ($fileTitle === '' && !empty($helixVideo['title'])) {
                    $fileTitle = (string) $helixVideo['title'];
                }
            }
            $limit = youtube_upload_limit_reason($durationSeconds, $sizeBytes);
            if ($limit !== null) {
                $msg = t(youtube_upload_limit_lang_key($limit));
                if ($wantsJson) {
                    stream_hub_json(['ok' => false, 'error' => $limit, 'message' => $msg], 400);
                }
                stream_hub_redirect('library', $msg, 'is-warning');
            }
            $queued = youtube_enqueue_twitch_vod(
                $conn,
                $userId,
                $twitchId,
                $fileTitle !== '' ? $fileTitle : null,
                null,
                $durationSeconds,
                $sizeBytes
            );
        } else {
            $limit = youtube_upload_limit_reason($durationSeconds, $sizeBytes);
            if ($limit !== null) {
                $msg = t(youtube_upload_limit_lang_key($limit));
                if ($wantsJson) {
                    stream_hub_json(['ok' => false, 'error' => $limit, 'message' => $msg], 400);
                }
                stream_hub_redirect('library', $msg, 'is-warning');
            }
            $queued = youtube_enqueue_vod(
                $conn,
                $userId,
                $filename,
                $fileTitle !== '' ? $fileTitle : null,
                null,
                $durationSeconds,
                $sizeBytes
            );
        }
        $ok = !empty($queued['ok']);
        $err = (string) ($queued['error'] ?? '');
        $msg = $ok ? t('youtube_upload_queued') : t('youtube_vod_youtube_failed');
        if ($ok && !empty($queued['already']) && ($queued['status'] ?? '') === 'done') {
            $msg = t('youtube_upload_already_done');
        } elseif ($ok && !empty($queued['already'])) {
            $msg = t('youtube_upload_already_queued');
        } elseif (!$ok && ($err === 'too_long' || $err === 'too_large')) {
            $msg = t(youtube_upload_limit_lang_key($err));
        }
        if ($wantsJson) {
            stream_hub_json([
                'ok' => $ok,
                'status' => (string) ($queued['status'] ?? ''),
                'filename' => $filename,
                'message' => $msg,
            ], $ok ? 200 : 400);
        }
        stream_hub_redirect('library', $msg, $ok ? 'is-success' : 'is-warning');
    }
}

if (isset($_GET['delete'])) {
    header('Content-Type: application/json');
    $requestedFileName = isset($_GET['file']) ? (string) $_GET['file'] : '';
    if (!isSafeRecorderFileName($requestedFileName) || strtolower((string) pathinfo($requestedFileName, PATHINFO_EXTENSION)) !== 'mp4') {
        stream_hub_json(['ok' => false, 'error' => t('recording_http_invalid_file_name')], 400);
    }
    $del = streamApiRequest(
        $streamApiBase,
        $streamUserApiKey,
        '/api/me/recordings/delete',
        0,
        'POST',
        ['name' => $requestedFileName]
    );
    if (!$del['ok']) {
        $http = $del['http'] >= 400 ? (int) $del['http'] : 502;
        $msg = t('recording_delete_failed');
        $body = json_decode((string) ($del['body'] ?? ''), true);
        $err = is_array($body) ? (string) ($body['error'] ?? '') : '';
        if ($http === 409 || $err === 'recording still in progress' || $err === 'youtube upload in progress') {
            $msg = t('recording_delete_in_progress');
        }
        stream_hub_json(['ok' => false, 'error' => $msg], $http);
    }
    echo $del['body'];
    exit();
}

if (isset($_GET['extend'])) {
    header('Content-Type: application/json');
    $requestedFileName = isset($_GET['file']) ? (string) $_GET['file'] : '';
    if (!isSafeRecorderFileName($requestedFileName) || strtolower((string) pathinfo($requestedFileName, PATHINFO_EXTENSION)) !== 'mp4') {
        stream_hub_json(['ok' => false, 'error' => t('recording_http_invalid_file_name')], 400);
    }
    $ext = streamApiRequest(
        $streamApiBase,
        $streamUserApiKey,
        '/api/me/recordings/extend',
        0,
        'POST',
        ['name' => $requestedFileName]
    );
    if (!$ext['ok']) {
        $http = $ext['http'] >= 400 ? (int) $ext['http'] : 502;
        $msg = t('recording_extend_failed');
        $body = json_decode((string) ($ext['body'] ?? ''), true);
        $err = is_array($body) ? (string) ($body['error'] ?? '') : '';
        if ($http === 409 || $err === 'recording still in progress') {
            $msg = t('recording_extend_busy');
        }
        stream_hub_json(['ok' => false, 'error' => $msg], $http);
    }
    echo $ext['body'];
    exit();
}

if (isset($_GET['download']) && $_GET['download'] === '1') {
    $requestedFileName = isset($_GET['file']) ? (string) $_GET['file'] : '';
    if (!isSafeRecorderFileName($requestedFileName) || strtolower((string) pathinfo($requestedFileName, PATHINFO_EXTENSION)) !== 'mp4') {
        http_response_code(400);
        echo t('recording_http_invalid_file_name');
        exit();
    }
    header('Location: ' . $vodsCdnBase . '/' . rawurlencode($recorderUsername) . '/' . rawurlencode($requestedFileName));
    exit();
}

$storageUsedBytes = 0;
$storageQuotaBytes = 100 * 1024 * 1024 * 1024;
$storageUnlimited = $unlimitedStorage || ($hasSlot && $quotaBytes === 0);
$libraryFiles = [];
$pullJobs = [];
$remoteFileError = null;
$helixTitles = [];
$helixDurations = [];
$twitchVideos = [];
$twitchVideosError = '';
$twitchVideosCapped = false;
$linkRow = null;
$linked = false;
$needsReauth = false;
$canUpload = false;
$youtubeJobs = [];

$list = streamApiRequest($streamApiBase, $streamUserApiKey, '/api/me/recordings', $streamApiTimeout);
if (!$list['ok']) {
    $remoteFileError = t('recording_error_could_not_connect');
} else {
    $payload = json_decode((string) $list['body'], true);
    if (is_array($payload)) {
        if (array_key_exists('used_bytes', $payload)) {
            $storageUsedBytes = max(0, (int) $payload['used_bytes']);
        }
        if (array_key_exists('quota_bytes', $payload)) {
            $storageQuotaBytes = max(0, (int) $payload['quota_bytes']);
        }
        if (array_key_exists('quota_unlimited', $payload)) {
            $storageUnlimited = !empty($payload['quota_unlimited']) || $storageQuotaBytes === 0 || $storageUnlimited;
        }
        if (!empty($payload['files']) && is_array($payload['files'])) {
            foreach ($payload['files'] as $row) {
                if (!is_array($row) || empty($row['name'])) {
                    continue;
                }
                $name = (string) $row['name'];
                $title = trim((string) ($row['title'] ?? ''));
                $mtime = null;
                if (!empty($row['modified_at'])) {
                    $parsed = strtotime((string) $row['modified_at']);
                    $mtime = $parsed !== false ? $parsed : null;
                }
                $downloadUrl = (string) ($row['download_url'] ?? '');
                if ($downloadUrl !== '') {
                    $downloadUrl = specter_vod_named_url($downloadUrl, $title, $name);
                }
                $size = (int) ($row['size_bytes'] ?? $row['size'] ?? 0);
                $libraryFiles[] = [
                    'name' => $name,
                    'title' => $title,
                    'duration_seconds' => isset($row['duration_seconds']) && $row['duration_seconds'] !== null ? (int) $row['duration_seconds'] : null,
                    'size' => $size,
                    'size_bytes' => $size,
                    'modified' => $mtime,
                    'is_directory' => false,
                    'is_partial' => !empty($row['is_partial']),
                    'storage' => (string) ($row['storage'] ?? 'local'),
                    'can_extend' => !empty($row['can_extend']),
                    'download_url' => $downloadUrl,
                    'expires_at' => $row['expires_at'] ?? null,
                    'expires_unix' => (int) ($row['expires_at_unix'] ?? 0),
                    'twitch_video_id' => (string) ($row['twitch_video_id'] ?? ''),
                    'upload_hold' => !empty($row['upload_hold']),
                    'rerun_hold' => !empty($row['rerun_hold']),
                ];
            }
        }
        if (!empty($payload['pulls']) && is_array($payload['pulls'])) {
            $pullJobs = $payload['pulls'];
        }
    }
}

// Pull phase (downloading from Twitch vs saving the MP4 to storage) comes from the
// shared twitch_vod_pulls row. Downloads are the first 85% of progress, so a row
// without a phase (older worker) at 85%+ is already saving.
if ($pullJobs && $userId > 0 && isset($conn) && $conn instanceof mysqli) {
    $phaseById = [];
    $queueById = [];
    // Place in line counts every user's live queued pulls on the same server, first come first served.
    $phaseStmt = $conn->prepare(
        "SELECT p.twitch_video_id, p.phase,
                CASE WHEN p.status = 'queued' THEN (
                    SELECT COUNT(*) FROM twitch_vod_pulls q
                    WHERE q.status = 'queued' AND q.owner_host = p.owner_host
                      AND q.updated_at >= NOW() - INTERVAL 30 SECOND
                      AND (q.created_at < p.created_at OR (q.created_at = p.created_at AND q.id < p.id))
                ) + 1 END AS queue_position
         FROM twitch_vod_pulls p
         WHERE p.user_id = ? AND p.status IN ('queued', 'pulling')"
    );
    if ($phaseStmt) {
        $phaseStmt->bind_param('i', $userId);
        if ($phaseStmt->execute()) {
            $phaseRes = $phaseStmt->get_result();
            while ($phaseRow = $phaseRes->fetch_assoc()) {
                $phaseById[(string) $phaseRow['twitch_video_id']] = (string) ($phaseRow['phase'] ?? '');
                if ($phaseRow['queue_position'] !== null) {
                    $queueById[(string) $phaseRow['twitch_video_id']] = (int) $phaseRow['queue_position'];
                }
            }
        }
        $phaseStmt->close();
    }
    foreach ($pullJobs as &$pullJob) {
        if (!is_array($pullJob)) {
            continue;
        }
        $pullVodId = (string) ($pullJob['vod_id'] ?? '');
        $phase = $phaseById[$pullVodId] ?? '';
        if (isset($queueById[$pullVodId])) {
            // Still waiting for one of the server's download slots.
            $phase = 'queued';
            $pullJob['queue_position'] = $queueById[$pullVodId];
        } elseif ($phase === '' || $phase === 'queued') {
            $phase = (is_numeric($pullJob['percent'] ?? null) && (float) $pullJob['percent'] >= 85) ? 'saving' : 'downloading';
        }
        $pullJob['phase'] = $phase;
    }
    unset($pullJob);
}

$s3Settings = null;
$s3Connected = false;
$canS3 = false;
$s3Jobs = [];
$s3ChannelRows = [];
$s3ChannelPlaces = [];
$s3Places = [];
$s3WatchedFiles = [];
if (isset($conn) && $conn instanceof mysqli && function_exists('user_s3_settings_row')) {
    $s3Settings = user_s3_settings_row($conn, $userId);
    $s3Connected = user_s3_connected($s3Settings);
    $canS3 = $s3Connected && !$isActAsUser;
    $s3ChannelRows = user_s3_watched_rows($conn, $userId);
    ['places' => $s3Places, 'channels' => $s3ChannelPlaces] = user_s3_watched_places($s3ChannelRows, $s3Settings);
    $s3WatchedFiles = $s3Places ? user_s3_watched_files($conn, $userId) : [];
    if ($s3Connected || $s3Places) {
        user_s3_fail_stale_jobs($conn, $userId);
        $s3Jobs = user_s3_upload_map($conn, $userId);
    }
}

if ($canYoutube && isset($conn) && $conn instanceof mysqli) {
    $linkRow = youtube_token_row($conn, $userId);
    $linked = $linkRow
        && trim((string) ($linkRow['refresh_token'] ?? '')) !== ''
        && (int) ($linkRow['needs_reauth'] ?? 0) === 0;
    $needsReauth = $linkRow && (int) ($linkRow['needs_reauth'] ?? 0) === 1;
    $canUpload = $linked && (int) ($linkRow['can_upload'] ?? 0) === 1;
    if (function_exists('youtube_fail_stale_jobs')) {
        youtube_fail_stale_jobs($conn, $userId);
    }
    $youtubeJobs = youtube_upload_map($conn, $userId);
    if ($youtubeJobs && function_exists('youtube_reconcile_done_jobs')) {
        $youtubeJobs = youtube_reconcile_done_jobs($conn, $userId, $youtubeJobs);
    }
}

// YouTube / S3 jobs for a Twitch VOD sit in 'pulling' while the shared download runs;
// show that download's live progress on them.
if (!function_exists('stream_hub_overlay_pull_progress')) {
    function stream_hub_overlay_pull_progress(array &$jobs, array $livePullsById): void
    {
        foreach ($jobs as $jobName => $jobRow) {
            if (!is_array($jobRow) || ($jobRow['status'] ?? '') !== 'pulling') {
                continue;
            }
            $tid = (string) ($jobRow['twitch_video_id'] ?? '');
            if ($tid === '' && preg_match('/^twitch-([0-9]{1,20})\.mp4$/i', (string) $jobName, $m)) {
                $tid = $m[1];
            }
            if ($tid === '' || !isset($livePullsById[$tid])) {
                continue;
            }
            $pull = $livePullsById[$tid];
            $jobs[$jobName]['progress_percent'] = is_numeric($pull['percent'] ?? null) ? (float) $pull['percent'] : 0.0;
            $jobs[$jobName]['bytes_sent'] = (int) ($pull['bytes'] ?? 0);
            $jobs[$jobName]['bytes_total'] = (int) ($pull['bytes_total'] ?? 0);
            $jobs[$jobName]['updated_unix'] = time();
        }
    }
}
$livePullsById = [];
foreach ($pullJobs as $pull) {
    if (is_array($pull) && ($pull['status'] ?? '') === 'pulling' && (string) ($pull['vod_id'] ?? '') !== '') {
        $livePullsById[(string) $pull['vod_id']] = $pull;
    }
}
if ($livePullsById) {
    stream_hub_overlay_pull_progress($youtubeJobs, $livePullsById);
    stream_hub_overlay_pull_progress($s3Jobs, $livePullsById);
}

$isAjax = isset($_GET['ajax']);
if (!$isAjax && $canYoutube) {
    $accessToken = (string) ($_SESSION['access_token'] ?? '');
    $channelUserId = trim((string) ($_SESSION['twitchUserId'] ?? ''));
    if ($accessToken !== '' && $channelUserId !== '' && !empty($clientID)) {
        $helixList = stream_hub_fetch_helix_videos($accessToken, (string) $clientID, $channelUserId, 1000);
        $twitchVideos = $helixList['videos'];
        $twitchVideosCapped = !empty($helixList['capped']);
        if ($helixList['error'] !== '') {
            $twitchVideosError = $helixList['error'];
        }
    }
    foreach ($twitchVideos as $video) {
        $hid = (string) ($video['id'] ?? '');
        if ($hid !== '') {
            $helixTitles[$hid] = (string) ($video['title'] ?? '');
            $helixDurations[$hid] = (string) ($video['duration'] ?? '');
        }
    }
    $titleBackfill = [];
    foreach ($libraryFiles as $stored) {
        $tid = (string) ($stored['twitch_video_id'] ?? '');
        if ($tid === '' && preg_match('/^twitch-([0-9]{1,20})\.mp4/i', (string) ($stored['name'] ?? ''), $m)) {
            $tid = $m[1];
        }
        $haveTitle = trim((string) ($stored['title'] ?? ''));
        if ($tid !== '' && $haveTitle === '' && !empty($helixTitles[$tid])) {
            $titleBackfill[] = ['vod_id' => $tid, 'title' => $helixTitles[$tid]];
        }
    }
    if ($titleBackfill && $streamApiBase !== '' && $streamUserApiKey !== '') {
        streamApiRequest(
            $streamApiBase,
            $streamUserApiKey,
            '/api/me/recordings/titles',
            15,
            'POST',
            ['items' => $titleBackfill]
        );
    }
}

// Which custom bucket a copy job belongs to, or null when it is the default bucket's.
$s3JobPlace = static fn(array $job): ?int => ($job['destination'] ?? '') === 'watched'
    ? ($s3ChannelPlaces[$s3WatchedFiles[$job['filename'] ?? ''] ?? ''] ?? null)
    : null;

// Files whose copy lives in, or would go to, a custom bucket for recordings of other channels.
if ($s3Places) {
    foreach ($libraryFiles as &$libraryFile) {
        $targetName = (string) ($libraryFile['name'] ?? '');
        $targetChannel = (string) ($s3WatchedFiles[$targetName] ?? '');
        if (!isset($s3ChannelPlaces[$targetChannel])) {
            continue;
        }
        $targetJob = $s3Jobs[$targetName] ?? null;
        $jobTarget = is_array($targetJob) && ($targetJob['status'] ?? '') !== 'failed' ? (string) ($targetJob['destination'] ?? 'default') : '';
        if ($jobTarget === 'watched' || ($jobTarget === '' && ($s3ChannelRows[$targetChannel]['mode'] ?? '') === 'custom')) {
            $libraryFile['s3_target'] = 'watched';
            $libraryFile['s3_place'] = $s3ChannelPlaces[$targetChannel];
        }
    }
    unset($libraryFile);
}

$s3ListOk = false;
$s3Objects = [];
if ($s3Connected && is_array($s3Settings) && function_exists('user_s3_list_vods')) {
    $listed = user_s3_list_vods($s3Settings);
    $s3ListOk = !empty($listed['ok']);
    $s3Objects = is_array($listed['objects'] ?? null) ? $listed['objects'] : [];
}
if ($s3ListOk) {
    $s3ByKey = [];
    $s3ByName = [];
    foreach ($s3Objects as $obj) {
        if (!is_array($obj) || empty($obj['key']) || empty($obj['name'])) {
            continue;
        }
        $s3ByKey[(string) $obj['key']] = $obj;
        $s3ByName[strtolower((string) $obj['name'])] = $obj;
    }
    $s3Matched = [];
    $s3DropIds = [];
    foreach ($libraryFiles as &$libraryFile) {
        $libraryFile['on_s3'] = false;
        $libraryFile['s3_checked'] = true;
        if (($libraryFile['s3_target'] ?? '') === 'watched') {
            continue;
        }
        $candidates = [strtolower((string) ($libraryFile['name'] ?? ''))];
        $matchTitle = trim((string) ($libraryFile['title'] ?? ''));
        $matchTid = recordingTwitchId($libraryFile);
        if ($matchTitle === '' && $matchTid !== '' && !empty($helixTitles[$matchTid])) {
            $matchTitle = (string) $helixTitles[$matchTid];
        }
        if (function_exists('specter_vod_download_basename')) {
            $candidates[] = strtolower(specter_vod_download_basename($matchTitle, (string) pathinfo((string) ($libraryFile['name'] ?? ''), PATHINFO_FILENAME)));
        }
        $matchJob = $s3Jobs[$libraryFile['name']] ?? null;
        $matchKey = is_array($matchJob) ? (string) ($matchJob['object_key'] ?? '') : '';
        $hit = ($matchKey !== '' && isset($s3ByKey[$matchKey])) ? $s3ByKey[$matchKey] : null;
        if ($hit === null) {
            foreach ($candidates as $candidate) {
                if ($candidate !== '' && isset($s3ByName[$candidate])) {
                    $hit = $s3ByName[$candidate];
                    break;
                }
            }
        }
        if (is_array($hit)) {
            $libraryFile['on_s3'] = true;
            $s3Matched[(string) $hit['key']] = true;
        } elseif (is_array($matchJob) && (string) ($matchJob['status'] ?? '') === 'done') {
            $s3DropIds[] = (int) ($matchJob['id'] ?? 0);
            unset($s3Jobs[$libraryFile['name']]);
        }
    }
    unset($libraryFile);
    // Done copies whose local recording is already gone (e.g. Twitch VODs) never pass
    // through the loop above; drop those too once their object is no longer in the bucket.
    foreach ($s3Jobs as $jobName => $jobRow) {
        if (!is_array($jobRow) || (string) ($jobRow['status'] ?? '') !== 'done') {
            continue;
        }
        if ($s3JobPlace($jobRow) !== null) {
            continue;
        }
        $jobKey = (string) ($jobRow['object_key'] ?? '');
        $jobBase = strtolower(basename($jobKey));
        if (($jobKey !== '' && isset($s3ByKey[$jobKey])) || ($jobBase !== '' && isset($s3ByName[$jobBase]))) {
            continue;
        }
        $s3DropIds[] = (int) ($jobRow['id'] ?? 0);
        unset($s3Jobs[$jobName]);
    }
    if ($s3DropIds && isset($conn) && $conn instanceof mysqli && function_exists('user_s3_drop_done_jobs')) {
        user_s3_drop_done_jobs($conn, (int) $userId, $s3DropIds);
    }
    foreach ($s3Objects as $obj) {
        if (!is_array($obj) || empty($obj['key']) || !empty($s3Matched[(string) $obj['key']])) {
            continue;
        }
        $s3Name = (string) $obj['name'];
        $s3Size = (int) ($obj['size'] ?? 0);
        $s3Key = (string) $obj['key'];
        $s3Download = '';
        if (is_array($s3Settings) && function_exists('user_s3_presign_download')) {
            $s3Download = user_s3_presign_download($s3Settings, $s3Key, $s3Name);
        }
        $libraryFiles[] = [
            'name' => $s3Name,
            'title' => (string) pathinfo($s3Name, PATHINFO_FILENAME),
            'size' => $s3Size,
            'size_bytes' => $s3Size,
            'modified' => null,
            'is_directory' => false,
            'is_partial' => false,
            'storage' => 'user_s3',
            'on_s3' => true,
            's3_checked' => true,
            's3_key' => $s3Key,
            'can_extend' => false,
            'download_direct' => $s3Download !== '',
            'download_url' => $s3Download,
            'expires_at' => null,
            'expires_unix' => 0,
            'twitch_video_id' => '',
        ];
    }
} else {
    foreach ($libraryFiles as &$libraryFile) {
        $libraryFile['on_s3'] = false;
        $libraryFile['s3_checked'] = false;
    }
    unset($libraryFile);
}

// Custom buckets for recordings of other channels. Their files can be downloaded; storing them back and reruns use the default bucket only.
foreach ($s3Places as $placeId => $placeRow) {
    $listed = user_s3_list_vods($placeRow);
    if (empty($listed['ok'])) {
        continue;
    }
    $watchedByKey = [];
    $watchedByName = [];
    foreach ($listed['objects'] as $obj) {
        $watchedByKey[(string) $obj['key']] = $obj;
        $watchedByName[strtolower((string) $obj['name'])] = $obj;
    }
    $watchedMatched = [];
    foreach ($libraryFiles as &$libraryFile) {
        if (($libraryFile['s3_place'] ?? null) !== $placeId) {
            continue;
        }
        $libraryFile['s3_list_ok'] = true;
        $jobKey = (string) (($s3Jobs[$libraryFile['name']] ?? [])['object_key'] ?? '');
        $hit = $watchedByKey[$jobKey] ?? $watchedByName[strtolower((string) $libraryFile['name'])] ?? null;
        $libraryFile['on_s3'] = $hit !== null;
        if ($hit !== null) {
            $watchedMatched[(string) $hit['key']] = true;
        }
    }
    unset($libraryFile);
    $watchedDropIds = [];
    foreach ($s3Jobs as $jobName => $jobRow) {
        if (($jobRow['status'] ?? '') !== 'done' || $s3JobPlace($jobRow) !== $placeId || isset($watchedByKey[(string) ($jobRow['object_key'] ?? '')])) {
            continue;
        }
        $watchedDropIds[] = (int) ($jobRow['id'] ?? 0);
        unset($s3Jobs[$jobName]);
    }
    if ($watchedDropIds) {
        user_s3_drop_done_jobs($conn, (int) $userId, $watchedDropIds);
    }
    foreach ($watchedByKey as $watchedKey => $obj) {
        if (isset($watchedMatched[$watchedKey])) {
            continue;
        }
        $watchedUrl = user_s3_presign_download($placeRow, (string) $watchedKey, (string) $obj['name']);
        $libraryFiles[] = [
            'name' => (string) $obj['name'],
            'title' => (string) pathinfo((string) $obj['name'], PATHINFO_FILENAME),
            'size' => (int) $obj['size'],
            'size_bytes' => (int) $obj['size'],
            'modified' => null,
            'is_directory' => false,
            'is_partial' => false,
            'storage' => 'user_s3',
            's3_target' => 'watched',
            's3_list_ok' => true,
            'on_s3' => true,
            's3_checked' => true,
            's3_key' => '',
            'can_extend' => false,
            'download_direct' => $watchedUrl !== '',
            'download_url' => $watchedUrl,
            'expires_at' => null,
            'expires_unix' => 0,
            'twitch_video_id' => '',
        ];
    }
}

$restoreByKey = [];
if (isset($payload) && is_array($payload) && !empty($payload['restores']) && is_array($payload['restores'])) {
    foreach ($payload['restores'] as $restoreRow) {
        if (!is_array($restoreRow)) {
            continue;
        }
        $restoreKey = (string) ($restoreRow['object_key'] ?? '');
        if ($restoreKey !== '') {
            $restoreByKey[$restoreKey] = $restoreRow;
        }
    }
}
if ($restoreByKey) {
    foreach ($libraryFiles as &$libraryFile) {
        $restoreKey = (string) ($libraryFile['s3_key'] ?? '');
        if ($restoreKey === '' || !isset($restoreByKey[$restoreKey])) {
            continue;
        }
        $restoreRow = $restoreByKey[$restoreKey];
        $libraryFile['restore_status'] = (string) ($restoreRow['status'] ?? '');
        $libraryFile['restore_percent'] = (float) ($restoreRow['percent'] ?? 0);
    }
    unset($libraryFile);
}

// Scheduled reruns: the VODs the stream server can play, plus this channel's schedule.
$rerunsReady = isset($conn) && $conn instanceof mysqli && $userId > 0 && $canIngest && vod_rerun_tables_ready($conn);
$rerunCandidates = $rerunsReady ? vod_rerun_candidates($libraryFiles) : [];
if ($rerunsReady && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rerunAction = (string) ($_POST['action'] ?? '');
    if (in_array($rerunAction, ['rerun_schedule', 'rerun_cancel', 'rerun_remove'], true)) {
        if ($isActAsUser) {
            stream_hub_redirect('reruns', t('rerun_actas_disabled'), 'is-warning');
        }
        if ($rerunAction === 'rerun_schedule') {
            if ($twitchKey === '') {
                stream_hub_redirect('reruns', t('rerun_error_no_stream_key'), 'is-danger');
            }
            $picked = is_array($_POST['items'] ?? null) ? array_values($_POST['items']) : [];
            $created = vod_rerun_create(
                $conn,
                $userId,
                $recorderUsername,
                (string) ($timezone ?? 'UTC'),
                (string) ($_POST['rerun_at'] ?? ''),
                $picked,
                $rerunCandidates,
                (string) ($_POST['rerun_game_id'] ?? ''),
                (string) ($_POST['rerun_game_name'] ?? ''),
                (string) ($_POST['rerun_title'] ?? ''),
                !empty($_POST['rerun_per_vod_titles'])
            );
            if (!empty($created['ok'])) {
                stream_hub_redirect('reruns', t('rerun_scheduled_ok'), 'is-success');
            }
            stream_hub_redirect('reruns', t('rerun_error_' . ($created['error'] ?? 'db')), 'is-danger');
        }
        $rerunId = (int) ($_POST['rerun_id'] ?? 0);
        if ($rerunAction === 'rerun_cancel') {
            $result = vod_rerun_cancel($conn, $userId, $rerunId);
            if ($result === 'cancelled') {
                stream_hub_redirect('reruns', t('rerun_cancelled_ok'), 'is-success');
            }
            if ($result === 'stopping') {
                stream_hub_redirect('reruns', t('rerun_stopping_ok'), 'is-info');
            }
            stream_hub_redirect('reruns', t('rerun_error_not_found'), 'is-warning');
        }
        $removed = vod_rerun_remove($conn, $userId, $rerunId);
        stream_hub_redirect('reruns', $removed ? t('rerun_removed_ok') : t('rerun_error_not_found'), $removed ? 'is-success' : 'is-warning');
    }
}
$reruns = $rerunsReady ? vod_rerun_list($conn, $userId) : [];
if ($rerunsReady && $rerunCandidates && !$isAjax) {
    vod_rerun_resolve_games($rerunCandidates, (string) ($clientID ?? ''), (string) ($_SESSION['access_token'] ?? ''));
}

if ($isAjax) {
    $youtubeJobsPublic = [];
    foreach ($youtubeJobs as $jobName => $jobRow) {
        if (!is_array($jobRow)) {
            continue;
        }
        $youtubeJobsPublic[(string) $jobName] = function_exists('youtube_job_client_row')
            ? youtube_job_client_row($jobRow)
            : [
                'status' => (string) ($jobRow['status'] ?? ''),
                'youtube_video_id' => (string) ($jobRow['youtube_video_id'] ?? ''),
                'twitch_video_id' => (string) ($jobRow['twitch_video_id'] ?? ''),
                'updated_unix' => (int) ($jobRow['updated_unix'] ?? 0),
                'live' => function_exists('youtube_job_is_live') ? youtube_job_is_live($jobRow) : true,
            ];
    }
    $s3JobsPublic = [];
    foreach ($s3Jobs as $jobName => $jobRow) {
        if (!is_array($jobRow)) {
            continue;
        }
        $s3JobsPublic[(string) $jobName] = function_exists('user_s3_job_client_row')
            ? user_s3_job_client_row($jobRow)
            : [
                'status' => (string) ($jobRow['status'] ?? ''),
                'filename' => (string) ($jobRow['filename'] ?? ''),
                'percent' => (float) ($jobRow['progress_percent'] ?? 0),
            ];
    }
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode([
        'files' => $libraryFiles,
        'pulls' => $pullJobs,
        'storage' => [
            'used_bytes' => $storageUsedBytes,
            'quota_bytes' => $storageQuotaBytes,
            'unlimited' => $storageUnlimited,
        ],
        'remoteFileError' => $remoteFileError,
        'remoteFileSections' => $libraryFiles ? [['directory' => $recorderUsername, 'files' => $libraryFiles]] : [],
        'can_upload' => $canUpload && !$isActAsUser,
        'youtube_jobs' => $youtubeJobsPublic,
        'can_s3' => $canS3,
        's3_jobs' => $s3JobsPublic,
    ]);
    exit();
}

$hubMessage = '';
$hubMessageType = '';
if (isset($_SESSION['stream_hub_message'])) {
    $hubMessage = (string) $_SESSION['stream_hub_message'];
    $hubMessageType = (string) ($_SESSION['stream_hub_alert'] ?? 'is-info');
    unset($_SESSION['stream_hub_message'], $_SESSION['stream_hub_alert']);
}
if (isset($_SESSION['youtube_message'])) {
    $hubMessage = (string) $_SESSION['youtube_message'];
    $hubMessageType = (string) ($_SESSION['youtube_alert_class'] ?? 'is-info');
    unset($_SESSION['youtube_message'], $_SESSION['youtube_alert_class']);
}
if (isset($_SESSION['youtube_vod_message'])) {
    $hubMessage = (string) $_SESSION['youtube_vod_message'];
    $hubMessageType = (string) ($_SESSION['youtube_vod_alert_class'] ?? 'is-info');
    unset($_SESSION['youtube_vod_message'], $_SESSION['youtube_vod_alert_class']);
}
