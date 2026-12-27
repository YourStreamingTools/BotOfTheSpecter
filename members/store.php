<?php
/**
 * Members Point Store - shopfront for a channel's bot-points catalog.
 * URL: https://members.botofthespecter.com/{channel}/store
 *      https://members.botofthespecter.com/store.php?user={channel}
 *
 * Schema is provisioned by dashboard/includes/usr_database.php only.
 */
require_once __DIR__ . '/includes/routes.php';

// Anyone can look at a store. The React page shows it, so this file only takes purchases.
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    header('Location: ' . members_safe_return('/' . (is_string($_GET['user'] ?? null) ? $_GET['user'] : '') . '/store'));
    exit();
}

require_once '/var/www/lib/session_bootstrap.php';

if (!isset($_SESSION['access_token'])) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['success' => false, 'message' => 'Log in to buy from this store.']);
    exit();
}

require_once '/var/www/config/database.php';

function store_esc($s) {
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function store_sanitize_username($input) {
    $u = strtolower(trim((string) $input));
    return preg_match('/^[a-z0-9_]{1,64}$/', $u) ? $u : null;
}

function store_resolve_channel() {
    if (isset($_GET['user']) && $_GET['user'] !== '') {
        return store_sanitize_username($_GET['user']);
    }
    $path = trim((string) parse_url($_SERVER['REQUEST_URI'] ?? '', PHP_URL_PATH), '/');
    $parts = $path === '' ? [] : explode('/', $path);
    if (count($parts) >= 2 && strtolower($parts[1]) === 'store') {
        return store_sanitize_username($parts[0]);
    }
    return null;
}

function store_json(array $payload, $http = 200) {
    http_response_code($http);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit();
}

function store_table_exists(mysqli $db, $table) {
    $table = preg_replace('/[^a-z0-9_]/', '', strtolower($table));
    $res = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
    return $res && $res->num_rows > 0;
}

function store_media_public_url($channel, $relative, $isNewMedia, $kind) {
    $relative = str_replace('\\', '/', ltrim((string) $relative, '/'));
    $parts = array_map('rawurlencode', explode('/', $relative));
    $path = implode('/', $parts);
    if ($isNewMedia) {
        return 'https://media.botofthespecter.com/' . rawurlencode($channel) . '/' . $path;
    }
    if ($kind === 'video') {
        return 'https://videoalerts.botofthespecter.com/' . rawurlencode($channel) . '/' . $path;
    }
    return 'https://soundalerts.botofthespecter.com/' . rawurlencode($channel) . '/' . $path;
}

function store_notify($apiKey, $event, array $params = []) {
    // V2: the key goes in the X-API-KEY header, never the URL.
    $url = 'https://websocket.botofthespecter.com/notify?event=' . rawurlencode($event);
    if (!empty($params)) {
        $url .= '&' . http_build_query($params);
    }
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_HTTPHEADER, ['X-API-KEY: ' . $apiKey]);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, 8);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 4);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $body !== false && $code >= 200 && $code < 300;
}

function store_get_balance(mysqli $db, $userId, $userName) {
    if ($userId !== '') {
        $stmt = $db->prepare('SELECT points FROM bot_points WHERE user_id = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('s', $userId);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                return (int) $row['points'];
            }
        }
    }
    if ($userName !== '') {
        $stmt = $db->prepare('SELECT points FROM bot_points WHERE user_name = ? LIMIT 1');
        if ($stmt) {
            $stmt->bind_param('s', $userName);
            $stmt->execute();
            $row = $stmt->get_result()->fetch_assoc();
            $stmt->close();
            if ($row) {
                return (int) $row['points'];
            }
        }
    }
    return 0;
}

function store_is_stream_online(mysqli $db) {
    if (!store_table_exists($db, 'stream_status')) {
        return false;
    }
    $res = $db->query('SELECT status FROM stream_status LIMIT 1');
    if (!$res) {
        return false;
    }
    $row = $res->fetch_assoc();
    return $row && strtolower((string) $row['status']) === 'true';
}

/**
 * Atomic checkout. Returns ['balance_after'=>int, 'item'=>array, 'point_name'=>string] or throws RuntimeException.
 */
function store_checkout(mysqli $db, array $settings, $itemId, $viewerId, $viewerLogin, $viewerDisplay, $now) {
    if (empty($settings['enabled'])) {
        throw new RuntimeException('The store is currently disabled.');
    }
    if (!empty($settings['paused'])) {
        throw new RuntimeException('The store is temporarily paused.');
    }
    if (!empty($settings['stream_online_only']) && !store_is_stream_online($db)) {
        throw new RuntimeException('Purchases are only allowed while the stream is live.');
    }

    $itemStmt = $db->prepare('SELECT * FROM point_store_items WHERE id = ? AND enabled = 1 LIMIT 1');
    $itemStmt->bind_param('i', $itemId);
    $itemStmt->execute();
    $item = $itemStmt->get_result()->fetch_assoc();
    $itemStmt->close();
    if (!$item) {
        throw new RuntimeException('Item not found or disabled.');
    }

    $cost = (int) $item['cost'];
    if ($cost < 1) {
        throw new RuntimeException('Invalid item price.');
    }

    $pointName = 'Points';
    $pn = $db->query('SELECT point_name FROM bot_settings LIMIT 1');
    if ($pn && ($pnRow = $pn->fetch_assoc()) && !empty($pnRow['point_name'])) {
        $pointName = $pnRow['point_name'];
    }

    $payload = [];
    if (!empty($item['payload'])) {
        $decoded = json_decode($item['payload'], true);
        if (is_array($decoded)) {
            $payload = $decoded;
        }
    }
    $item['payload_decoded'] = $payload;

    if (store_table_exists($db, 'point_store_purchases')) {
        $globalCd = max(0, (int) ($settings['global_cooldown_seconds'] ?? 0));
        if ($globalCd > 0) {
            $cdStmt = $db->prepare('SELECT created_at FROM point_store_purchases WHERE (user_id = ? OR user_name = ?) ORDER BY id DESC LIMIT 1');
            $cdStmt->bind_param('ss', $viewerId, $viewerLogin);
            $cdStmt->execute();
            $cdRow = $cdStmt->get_result()->fetch_assoc();
            $cdStmt->close();
            if ($cdRow && !empty($cdRow['created_at'])) {
                $elapsed = $now - strtotime($cdRow['created_at']);
                if ($elapsed < $globalCd) {
                    throw new RuntimeException('Global store cooldown: try again in ' . max(1, $globalCd - $elapsed) . 's.');
                }
            }
        }
        $itemCd = max(0, (int) ($item['cooldown_seconds'] ?? 0));
        if ($itemCd > 0) {
            $icStmt = $db->prepare('SELECT created_at FROM point_store_purchases WHERE item_id = ? AND (user_id = ? OR user_name = ?) ORDER BY id DESC LIMIT 1');
            $icStmt->bind_param('iss', $itemId, $viewerId, $viewerLogin);
            $icStmt->execute();
            $icRow = $icStmt->get_result()->fetch_assoc();
            $icStmt->close();
            if ($icRow && !empty($icRow['created_at'])) {
                $elapsed = $now - strtotime($icRow['created_at']);
                if ($elapsed < $itemCd) {
                    throw new RuntimeException('Item cooldown: try again in ' . max(1, $itemCd - $elapsed) . 's.');
                }
            }
        }
        $maxGlobal = $settings['max_purchases_per_user_per_stream'] ?? null;
        if ($maxGlobal !== null && $maxGlobal !== '') {
            $maxG = (int) $maxGlobal;
            if ($maxG > 0) {
                $mgStmt = $db->prepare('SELECT COUNT(*) AS c FROM point_store_purchases WHERE (user_id = ? OR user_name = ?) AND created_at >= CURDATE()');
                $mgStmt->bind_param('ss', $viewerId, $viewerLogin);
                $mgStmt->execute();
                $mgRow = $mgStmt->get_result()->fetch_assoc();
                $mgStmt->close();
                if ($mgRow && (int) $mgRow['c'] >= $maxG) {
                    throw new RuntimeException('You have reached the max purchases for this stream.');
                }
            }
        }
        if ($item['max_per_stream'] !== null && $item['max_per_stream'] !== '') {
            $maxI = (int) $item['max_per_stream'];
            if ($maxI > 0) {
                $miStmt = $db->prepare('SELECT COUNT(*) AS c FROM point_store_purchases WHERE item_id = ? AND (user_id = ? OR user_name = ?) AND created_at >= CURDATE()');
                $miStmt->bind_param('iss', $itemId, $viewerId, $viewerLogin);
                $miStmt->execute();
                $miRow = $miStmt->get_result()->fetch_assoc();
                $miStmt->close();
                if ($miRow && (int) $miRow['c'] >= $maxI) {
                    throw new RuntimeException('You have reached the max purchases of this item for this stream.');
                }
            }
        }
    }

    $db->begin_transaction();
    try {
        if ($item['stock'] !== null && $item['stock'] !== '') {
            $stStmt = $db->prepare('UPDATE point_store_items SET stock = stock - 1 WHERE id = ? AND stock IS NOT NULL AND stock > 0');
            $stStmt->bind_param('i', $itemId);
            $stStmt->execute();
            $ok = $stStmt->affected_rows === 1;
            $stStmt->close();
            if (!$ok) {
                throw new RuntimeException('This item is out of stock.');
            }
        }

        $debited = false;
        $balanceAfter = 0;

        if ($viewerId !== '') {
            $dStmt = $db->prepare('UPDATE bot_points SET points = points - ?, user_name = ? WHERE user_id = ? AND points >= ?');
            $dStmt->bind_param('issi', $cost, $viewerLogin, $viewerId, $cost);
            $dStmt->execute();
            if ($dStmt->affected_rows === 1) {
                $debited = true;
            }
            $dStmt->close();
            if ($debited) {
                $bStmt = $db->prepare('SELECT points FROM bot_points WHERE user_id = ? LIMIT 1');
                $bStmt->bind_param('s', $viewerId);
                $bStmt->execute();
                $balanceAfter = (int) $bStmt->get_result()->fetch_assoc()['points'];
                $bStmt->close();
            }
        }

        if (!$debited && $viewerLogin !== '') {
            $dStmt = $db->prepare('UPDATE bot_points SET points = points - ? WHERE user_name = ? AND points >= ?');
            $dStmt->bind_param('isi', $cost, $viewerLogin, $cost);
            $dStmt->execute();
            if ($dStmt->affected_rows === 1) {
                $debited = true;
            }
            $dStmt->close();
            if ($debited) {
                $bStmt = $db->prepare('SELECT points FROM bot_points WHERE user_name = ? LIMIT 1');
                $bStmt->bind_param('s', $viewerLogin);
                $bStmt->execute();
                $balanceAfter = (int) $bStmt->get_result()->fetch_assoc()['points'];
                $bStmt->close();
            }
        }

        if (!$debited) {
            throw new RuntimeException('Not enough ' . $pointName . '.');
        }

        if (store_table_exists($db, 'point_store_purchases')) {
            $itemTitle = (string) $item['title'];
            $itemType = (string) $item['item_type'];
            $uidStr = $viewerId;
            $uname = $viewerLogin !== '' ? $viewerLogin : $viewerDisplay;
            $source = 'members';
            $status = 'completed';
            // i s s i s s i s s
            $pStmt = $db->prepare(
                'INSERT INTO point_store_purchases
                    (item_id, item_title, item_type, cost, user_id, user_name, balance_after, source, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            // i s s i s s i s s
            $pStmt->bind_param(
                'issississ',
                $itemId,
                $itemTitle,
                $itemType,
                $cost,
                $uidStr,
                $uname,
                $balanceAfter,
                $source,
                $status
            );
            if (!$pStmt->execute()) {
                throw new RuntimeException('Could not record purchase.');
            }
            $pStmt->close();
        }

        $db->commit();
        return [
            'balance_after' => $balanceAfter,
            'item' => $item,
            'point_name' => $pointName,
            'cost' => $cost,
        ];
    } catch (Throwable $e) {
        $db->rollback();
        throw $e;
    }
}

// Identity
$channel = store_resolve_channel();
$viewerLogin = strtolower((string) ($_SESSION['twitch_username'] ?? ''));
$viewerId = (string) ($_SESSION['twitch_user_id'] ?? '');
$viewerDisplay = (string) ($_SESSION['display_name'] ?? $viewerLogin);
if (($_POST['action'] ?? '') !== 'buy') {
    store_json(['success' => false, 'message' => 'Unknown action.'], 400);
}

if (empty($_SESSION['store_csrf'])) {
    $_SESSION['store_csrf'] = bin2hex(random_bytes(16));
}
$csrfToken = $_SESSION['store_csrf'];

if (!$channel) {
    store_json(['success' => false, 'message' => 'Missing channel.'], 400);
}

// Website meta
$notFound = false;
$isRestricted = false;
$isDeceased = false;
$memberProfileImage = null;
$memberDisplayName = $channel;
$streamerApiKey = null;
$isNewMedia = false;

$websiteConn = new mysqli($db_servername, $db_username, $db_password, 'website');
if ($websiteConn->connect_error) {
    store_json(['success' => false, 'message' => 'Service unavailable.'], 503);
}

// SHOW DATABASES does not support prepared-statement placeholders on MySQL.
// $channel is already restricted to [a-z0-9_]{1,64} by store_sanitize_username().
$chkRes = $websiteConn->query("SHOW DATABASES LIKE '" . $websiteConn->real_escape_string($channel) . "'");
if (!$chkRes || $chkRes->num_rows === 0) {
    $notFound = true;
}

if (!$notFound) {
    $ustmt = $websiteConn->prepare('SELECT is_deceased, profile_image, twitch_display_name, api_key, new_media FROM users WHERE username = ? LIMIT 1');
    if ($ustmt) {
        $ustmt->bind_param('s', $channel);
        $ustmt->execute();
        $ustmt->bind_result($isDeceasedVal, $profileImageVal, $displayNameVal, $apiKeyVal, $newMediaVal);
        if ($ustmt->fetch()) {
            $isDeceased = (int) $isDeceasedVal === 1;
            $memberProfileImage = $profileImageVal;
            $memberDisplayName = $displayNameVal ?: $channel;
            $streamerApiKey = $apiKeyVal;
            $isNewMedia = !empty($newMediaVal);
        }
        $ustmt->close();
    }
    if (!$isDeceased) {
        $rstmt = $websiteConn->prepare('SELECT 1 FROM restricted_users WHERE username = ? LIMIT 1');
        if ($rstmt) {
            $rstmt->bind_param('s', $channel);
            $rstmt->execute();
            $rstmt->store_result();
            $isRestricted = $rstmt->num_rows > 0;
            $rstmt->close();
        }
    }
}
$websiteConn->close();

// BUY
if ($notFound || $isRestricted || $isDeceased) {
    store_json(['success' => false, 'message' => 'This channel store is unavailable.'], 403);
}
if ($viewerLogin === '' && $viewerId === '') {
    store_json(['success' => false, 'message' => 'Not signed in.'], 401);
}
$token = (string) ($_POST['csrf'] ?? '');
if ($token === '' || !hash_equals($csrfToken, $token)) {
    store_json(['success' => false, 'message' => 'Invalid session token. Refresh the page.'], 403);
}
$now = time();
$last = (int) ($_SESSION['store_last_buy_at'] ?? 0);
if ($now - $last < 2) {
    store_json(['success' => false, 'message' => 'Please wait a moment before buying again.'], 429);
}
$itemId = (int) ($_POST['item_id'] ?? 0);
if ($itemId < 1) {
    store_json(['success' => false, 'message' => 'Invalid item.'], 400);
}
if (!$streamerApiKey) {
    store_json(['success' => false, 'message' => 'Channel is not configured for live redemptions.'], 503);
}

$db = new mysqli($db_servername, $db_username, $db_password, $channel);
if ($db->connect_error) {
    store_json(['success' => false, 'message' => 'Could not open channel data.'], 503);
}
$db->set_charset('utf8mb4');

if (!store_table_exists($db, 'point_store_items')
    || !store_table_exists($db, 'point_store_settings')
    || !store_table_exists($db, 'bot_points')
) {
    $db->close();
    store_json(['success' => false, 'message' => 'This channel has not set up a Point Store yet.'], 404);
}

$settings = [
    'enabled' => 0,
    'paused' => 0,
    'stream_online_only' => 0,
    'global_cooldown_seconds' => 0,
    'max_purchases_per_user_per_stream' => null,
];
$sRes = $db->query('SELECT * FROM point_store_settings WHERE id = 1 LIMIT 1');
if ($sRes && ($sRow = $sRes->fetch_assoc())) {
    $settings = $sRow;
}

try {
    $result = store_checkout($db, $settings, $itemId, $viewerId, $viewerLogin, $viewerDisplay, $now);
} catch (RuntimeException $e) {
    $db->close();
    store_json(['success' => false, 'message' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('members store buy: ' . $e->getMessage());
    $db->close();
    store_json(['success' => false, 'message' => 'Purchase failed. Please try again.'], 500);
}
$db->close();

$_SESSION['store_last_buy_at'] = $now;

$item = $result['item'];
$payload = $item['payload_decoded'] ?? [];
$pointName = $result['point_name'];
$cost = $result['cost'];
$balanceAfter = $result['balance_after'];
$notifyOk = true;

// STORE event (bot chat / future clients)
$storeParams = [
    'username' => $viewerLogin,
    'display_name' => $viewerDisplay,
    'user_id' => $viewerId,
    'item_id' => (string) $itemId,
    'item_title' => $item['title'],
    'item_type' => $item['item_type'],
    'cost' => (string) $cost,
    'point_name' => $pointName,
    'balance_after' => (string) $balanceAfter,
    'source' => 'members',
];
if (!empty($payload['sound'])) {
    $storeParams['sound'] = $payload['sound'];
}
if (!empty($payload['video'])) {
    $storeParams['video'] = $payload['video'];
}
if (!empty($payload['text'])) {
    $storeParams['text'] = $payload['text'];
}
if (!store_notify($streamerApiKey, 'STORE', $storeParams)) {
    $notifyOk = false;
}

// Companion media events so overlays work without new overlay code
$type = $item['item_type'];
if ($type === 'sound_alert' && !empty($payload['sound'])) {
    $url = store_media_public_url($channel, $payload['sound'], $isNewMedia, 'sound');
    if (!store_notify($streamerApiKey, 'SOUND_ALERT', ['sound' => $url])) {
        $notifyOk = false;
    }
} elseif ($type === 'video_alert' && !empty($payload['video'])) {
    $url = store_media_public_url($channel, $payload['video'], $isNewMedia, 'video');
    if (!store_notify($streamerApiKey, 'VIDEO_ALERT', ['video' => $url])) {
        $notifyOk = false;
    }
} elseif ($type === 'tts' && !empty($payload['text'])) {
    if (!store_notify($streamerApiKey, 'TTS', ['text' => $payload['text']])) {
        $notifyOk = false;
    }
}
// chat_message: STORE payload carries text for bot handler

store_json([
    'success' => true,
    'message' => 'Purchased ' . $item['title'] . ' for ' . $cost . ' ' . $pointName . '.',
    'balance' => $balanceAfter,
    'point_name' => $pointName,
    'item' => [
        'id' => (int) $item['id'],
        'title' => $item['title'],
        'cost' => $cost,
        'item_type' => $item['item_type'],
    ],
    'notify_ok' => $notifyOk,
]);
