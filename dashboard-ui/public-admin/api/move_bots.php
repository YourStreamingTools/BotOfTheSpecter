<?php
// Beta admin: move channels from the retired bots onto SpecterSystems, and take them off it. Beta-only, no old-panel twin.
require_once __DIR__ . '/_admin.php';
session_write_close();
set_time_limit(90);
require_once '/var/www/dashboard/includes/bots_api_client.php';
require_once '/var/www/config/twitch.php';
header('Content-Type: application/json; charset=utf-8');

const SPECTER_USER_ID = '971436498';

function move_out(array $body): never {
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit;
}

// 'mod', 'not', or 'unknown' when Twitch could not be asked
function move_mod_state(string $broadcasterId, string $token, string $clientId): string {
    $ch = curl_init('https://api.twitch.tv/helix/moderation/moderators?' . http_build_query(['broadcaster_id' => $broadcasterId, 'user_id' => SPECTER_USER_ID]));
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $token, 'Client-ID: ' . $clientId],
    ]);
    $body = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $data = is_string($body) ? json_decode($body, true) : null;
    if ($code !== 200 || !is_array($data) || !isset($data['data'])) return 'unknown';
    return empty($data['data']) ? 'not' : 'mod';
}

function move_set_joined(mysqli $conn, string $twitchUserId, int $joined): bool {
    $state = $joined ? 'joining' : 'leaving';
    $stmt = $conn->prepare('UPDATE users SET v6_joined = ?, v6_status = ?, v6_status_at = NOW() WHERE twitch_user_id = ?');
    if (!$stmt) return false;
    $stmt->bind_param('iss', $joined, $state, $twitchUserId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $twitchUserId = trim((string) ($_POST['twitch_user_id'] ?? ''));
    $moving = isset($_POST['move_channel']);
    if (!$moving && !isset($_POST['leave_channel'])) move_out(['success' => false, 'message' => 'Unknown action.']);
    $stmt = $conn->prepare('SELECT username, access_token, refresh_token, api_key, v6_joined, v6_status FROM users WHERE twitch_user_id = ? LIMIT 1');
    if (!$stmt) move_out(['success' => false, 'message' => 'The database could not be read.']);
    $stmt->bind_param('s', $twitchUserId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    if ($twitchUserId === '' || !$row) move_out(['success' => false, 'message' => 'User not found.']);
    $channel = strtolower(trim((string) $row['username']));
    $finish = function (bool $ok, string $message) use ($moving, $channel): never {
        admin_audit_log($moving ? 'move_bots_move' : 'move_bots_leave', $ok ? 'success' : 'failed', ['username' => $channel, 'message' => $message], 'username', $channel);
        move_out(['success' => $ok, 'message' => $message]);
    };

    if (!$moving) {
        if ((int) $row['v6_joined'] !== 1) $finish(true, 'Already out of the channel.');
        $ok = move_set_joined($conn, $twitchUserId, 0);
        $finish($ok, $ok ? 'Leaving the channel.' : 'The change could not be saved.');
    }

    if ((int) $row['v6_joined'] === 1) $finish(true, 'Already on SpecterSystems.');
    foreach (['access_token', 'refresh_token', 'api_key'] as $need) {
        if (trim((string) $row[$need]) === '') $finish(false, 'The streamer needs to log in to the dashboard again.');
    }
    if ($twitchUserId !== SPECTER_USER_ID && move_mod_state($twitchUserId, (string) $row['access_token'], (string) $clientID) === 'not') {
        $finish(false, 'Specter is not a moderator in this channel. The old bot was left as it was.');
    }
    // Stop first: joining while an old bot is still running would answer every command twice
    $stop = bots_api_stop_all_for_channel($channel);
    if (!$stop['ok']) $finish(false, 'The old bot could not be stopped, so the channel was not moved. ' . implode(' ', $stop['errors']));
    $ok = move_set_joined($conn, $twitchUserId, 1);
    $finish($ok, $ok ? 'Joining the channel.' : 'The old bot was stopped but the move could not be saved. Try again now.');
}

$channels = [];
$res = $conn->query("SELECT twitch_user_id, v6_joined, v6_status FROM users WHERE v6_joined = 1 OR v6_status IS NOT NULL");
if (!$res) move_out(['success' => false, 'message' => 'The database could not be read.']);
while ($r = $res->fetch_assoc()) {
    $channels[(string) $r['twitch_user_id']] = ['joined' => (int) $r['v6_joined'] === 1, 'status' => (string) $r['v6_status']];
}
$resp = bots_api_running_bots();
$live = $resp['ok'] && is_array($resp['data']) ? $resp['data'] : null;
move_out([
    'success' => true,
    'channels' => (object) $channels,
    'reachable' => $live !== null,
    'service_up' => $live !== null && !empty($live['v6_host']),
    'memory' => $live['memory'] ?? null,
]);
