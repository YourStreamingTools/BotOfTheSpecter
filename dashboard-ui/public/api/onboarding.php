<?php
// First-run check for the Home welcome card: has this channel's bot ever started?
require __DIR__ . '/_session.php';
beta_session_start();
if (empty($_SESSION['access_token']) || empty($_SESSION['username'])) beta_json(401, ['ok' => false]);
$username = (string) $_SESSION['username'];
$userId = (int) ($_SESSION['user_id'] ?? 0);
$isDemo = !empty($_SESSION['is_demo']);
session_write_close();

require_once '/var/www/config/db_connect.php';
require_once '/var/www/dashboard/includes/bots_api_client.php';

$hasRun = false;
$checked = 0;

// v6 shared host: a join or any recorded host status means the bot has run for this channel
if (isset($conn) && $conn instanceof mysqli && $userId > 0) {
    $stmt = $conn->prepare('SELECT v6_joined, v6_status_at FROM users WHERE id = ? LIMIT 1');
    if ($stmt) {
        $stmt->bind_param('i', $userId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if ($row) {
            $checked++;
            if (!empty($row['v6_joined']) || !empty($row['v6_status_at'])) $hasRun = true;
        }
    }
}

// Stable, beta and custom bots: only asked when v6 has not already answered
if (!$hasRun) {
    foreach (['stable', 'beta', 'custom'] as $type) {
        $resp = bots_api_bot_status($username, $type);
        if (empty($resp['ok'])) continue;
        $checked++;
        $d = is_array($resp['data'] ?? null) ? $resp['data'] : [];
        if (!empty($d['running']) || (isset($d['last_run_mtime']) && $d['last_run_mtime'] !== null)) {
            $hasRun = true;
            break;
        }
    }
}

// Nothing checkable means unknown, so the dashboard shows no welcome card
beta_json(200, ['ok' => true, 'has_run' => $checked === 0 ? null : $hasRun, 'is_demo' => $isDemo]);
