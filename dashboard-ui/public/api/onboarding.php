<?php
// Welcome guide state. GET says whether to show it; POST dismisses it for good.
// users.welcome_guide: 0 not shown yet, 1 shown, 2 dismissed for good.
require __DIR__ . '/_session.php';
beta_session_start();
if (empty($_SESSION['access_token']) || empty($_SESSION['username'])) beta_json(401, ['ok' => false]);
$username = (string) $_SESSION['username'];
$userId = (int) ($_SESSION['user_id'] ?? 0);
$blocked = !empty($_SESSION['is_demo']) || !empty($_SESSION['admin_act_as_active']);
session_write_close();

require_once '/var/www/config/db_connect.php';

function ob_state(mysqli $conn, int $userId): ?array
{
    $stmt = @$conn->prepare('SELECT v6_joined, v6_status_at, welcome_guide FROM users WHERE id = ? LIMIT 1');
    if (!$stmt) return null;
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return $row ?: null;
}

function ob_set(mysqli $conn, int $userId, int $state): void
{
    $stmt = $conn->prepare('UPDATE users SET welcome_guide = ? WHERE id = ? LIMIT 1');
    $stmt->bind_param('ii', $state, $userId);
    $stmt->execute();
    $stmt->close();
}

if ($blocked || $userId <= 0 || !isset($conn) || !($conn instanceof mysqli)) beta_json(200, ['ok' => true, 'show' => false]);

try {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ob_set($conn, $userId, 2);
        beta_json(200, ['ok' => true, 'show' => false]);
    }
    $row = ob_state($conn, $userId);
    // Without the welcome_guide column (migration not applied) nobody is shown the guide
    if ($row === null) beta_json(200, ['ok' => true, 'show' => false]);
    $state = (int) $row['welcome_guide'];
    if ($state === 2) beta_json(200, ['ok' => true, 'show' => false]);
    if ($state === 1) beta_json(200, ['ok' => true, 'show' => true]);

    // Not shown yet: only a channel whose bot has never run gets it
    $hasRun = !empty($row['v6_joined']) || !empty($row['v6_status_at']);
    if (!$hasRun) {
        require_once '/var/www/dashboard/includes/bots_api_client.php';
        $checked = 0;
        foreach (['stable', 'beta', 'custom'] as $type) {
            $resp = bots_api_bot_status($username, $type);
            if (empty($resp['ok'])) continue;
            $checked++;
            $d = is_array($resp['data'] ?? null) ? $resp['data'] : [];
            if (!empty($d['running']) || (isset($d['last_run_mtime']) && $d['last_run_mtime'] !== null)) { $hasRun = true; break; }
        }
        // Nothing checkable means unknown, so no guide this time
        if ($checked === 0) beta_json(200, ['ok' => true, 'show' => false]);
    }
    if ($hasRun) beta_json(200, ['ok' => true, 'show' => false]);
    ob_set($conn, $userId, 1);
    beta_json(200, ['ok' => true, 'show' => true]);
} catch (Throwable $e) {
    error_log('onboarding: ' . $e->getMessage());
    beta_json(200, ['ok' => true, 'show' => false]);
}
