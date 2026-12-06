<?php
require_once dirname(__DIR__) . '/_live.php';
$userLanguage = isset($_SESSION['language']) ? $_SESSION['language'] : (isset($user['language']) ? $user['language'] : 'EN');
include_once '/var/www/dashboard/lang/i18n.php';

// Set strict timeout limits to prevent hanging
set_time_limit(15); // Maximum 15 seconds for the entire request
ini_set('max_execution_time', 15);

// Clean output buffer
while (ob_get_level()) { ob_end_clean(); }
ob_start();

// auth: handled by ../_live.php

if (isset($_SESSION['admin_act_as_active']) && $_SESSION['admin_act_as_active'] === true) {
  ob_clean();
  header('Content-Type: application/json');
  echo json_encode(['success' => false, 'message' => t('bot_acting_as_disabled')]);
  exit();
}

// Check for required parameters
if (!isset($_POST['action']) || !isset($_POST['bot'])) {
  ob_clean();
  header('Content-Type: application/json');
  echo json_encode(['success' => false, 'message' => t('bot_action_missing_parameters')]);
  exit();
}

$action = $_POST['action'];
$bot = $_POST['bot'];
// v6 runs in one shared host, so starting and stopping it means joining and leaving the channel
if ($bot === 'v6' && $action === 'run') { $action = 'join'; }
if ($bot === 'v6' && $action === 'stop') { $action = 'leave'; }

// Validate action and bot type
if (!in_array($action, ['run', 'stop', 'status', 'join', 'leave'])) {
  ob_clean();
  header('Content-Type: application/json');
  echo json_encode(['success' => false, 'message' => t('bot_action_invalid_action')]);
  exit();
}

if (!in_array($bot, ['stable', 'beta', 'v6', 'kick'], true)) {
  ob_clean();
  header('Content-Type: application/json');
  echo json_encode(['success' => false, 'message' => t('bot_action_invalid_bot_type')]);
  exit();
}

// Include necessary files
require_once "/var/www/config/db_connect.php";
require_once "/var/www/config/ssh.php";
require_once '/var/www/dashboard/includes/bot_control_functions.php';
include '/var/www/dashboard/includes/userdata.php';
session_write_close();
include '/var/www/config/twitch.php';

// Map action to function action (stop -> kill)
$actionMap = [ 'run' => 'run', 'stop' => 'stop', 'join' => 'run', 'leave' => 'stop' ];

// Get user information - ensure we have all required data
$username = $_SESSION['username'] ?? '';
$twitchUserId = $_SESSION['twitchUserId'] ?? '';
$authToken = $_SESSION['access_token'] ?? '';
$refreshToken = $_SESSION['refresh_token'] ?? '';
$apiKey = $_SESSION['api_key'] ?? '';

// Validate required session data
if (empty($username)) {
  ob_clean();
  header('Content-Type: application/json');
  echo json_encode(['success' => false, 'message' => t('bot_action_username_not_found')]);
  exit();
}
// Beta guard: refuse starting the beta bot without beta access
if (($actionMap[$action] ?? '') === 'run' && $bot === 'beta') {
  require_once '/var/www/dashboard/api/twitch_beta_access.php';
  $betaUser = [];
  if (isset($conn) && $conn instanceof mysqli) {
    $bgStmt = $conn->prepare('SELECT beta_access FROM users WHERE username = ? LIMIT 1');
    if ($bgStmt) {
      $bgStmt->bind_param('s', $username);
      $bgStmt->execute();
      $betaUser = $bgStmt->get_result()->fetch_assoc() ?: [];
      $bgStmt->close();
    }
  }
  $betaGuard = checkBetaAccess($betaUser, $twitchUserId, $authToken, $clientID);
  if (empty($betaGuard['betaAccess'])) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => 'You need an active subscription to access this version of the bot.']);
    exit();
  }
}
// While v6 is in the channel the old bots cannot run, they would answer every command twice
if (($actionMap[$action] ?? '') === 'run' && in_array($bot, ['stable', 'beta'], true) && isset($conn) && $conn instanceof mysqli) {
  $v6Stmt = $conn->prepare('SELECT v6_joined FROM users WHERE twitch_user_id = ? LIMIT 1');
  if ($v6Stmt) {
    $v6Stmt->bind_param('s', $twitchUserId);
    $v6Stmt->execute();
    $v6Row = $v6Stmt->get_result()->fetch_assoc() ?: [];
    $v6Stmt->close();
    if (!empty($v6Row['v6_joined'])) {
      ob_clean();
      header('Content-Type: application/json');
      echo json_encode(['success' => false, 'message' => 'Version 6 is in your channel. Leave your channel with Version 6 before starting the stable or beta bot.']);
      exit();
    }
  }
}
// If attempting to start a Twitch bot, check if Specter is banned / not a mod
if (($actionMap[$action] ?? '') === 'run' && $bot !== 'kick' && $username !== 'botofthespecter') {
  // Check if bot is a moderator first
  $modCheckUrl = "https://api.twitch.tv/helix/moderation/moderators?broadcaster_id=" . urlencode($twitchUserId);
  $modHeaders = ['Authorization: Bearer ' . $authToken, 'Client-ID: ' . $clientID];
  $modCh = curl_init($modCheckUrl);
  curl_setopt($modCh, CURLOPT_RETURNTRANSFER, true);
  curl_setopt($modCh, CURLOPT_HTTPHEADER, $modHeaders);
  curl_setopt($modCh, CURLOPT_TIMEOUT, 5);
  $modResponse = curl_exec($modCh);
  $modHttpCode = curl_getinfo($modCh, CURLINFO_HTTP_CODE);
$isMod = false;
  if ($modResponse !== false && $modHttpCode === 200) {
    $modData = json_decode($modResponse, true);
    if (isset($modData['data'])) {
      $botUserId = '971436498';
      foreach ($modData['data'] as $mod) {
        if ($mod['user_id'] === $botUserId) {
          $isMod = true;
          break;
        }
      }
    }
  }
  // If bot is NOT a moderator, check if it's banned
  if (!$isMod) {
    $botUserId = '971436498';
    $banCheckUrl = "https://api.twitch.tv/helix/moderation/banned?broadcaster_id=" . urlencode($twitchUserId) . "&user_id=" . urlencode($botUserId);
    $banHeaders = ['Authorization: Bearer ' . $authToken, 'Client-ID: ' . $clientID];
    $banCh = curl_init($banCheckUrl);
    curl_setopt($banCh, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($banCh, CURLOPT_HTTPHEADER, $banHeaders);
    curl_setopt($banCh, CURLOPT_TIMEOUT, 5);
    $banResponse = curl_exec($banCh);
    $banHttpCode = curl_getinfo($banCh, CURLINFO_HTTP_CODE);
if ($banResponse !== false && $banHttpCode === 200) {
      $banData = json_decode($banResponse, true);
      if (isset($banData['data']) && !empty($banData['data'])) {
        $banReason = $banData['data'][0]['reason'] ?? t('bot_action_ban_no_reason');
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => t('bot_action_bot_banned', ['reason' => $banReason])]);
        exit();
      }
    }
    // Bot is not mod and not banned - still can't start without mod
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('bot_action_not_moderator')]);
    exit();
  }
}
// v6 join / leave: record the choice, the v6 host does the rest within a few seconds
if ($bot === 'v6' && in_array($action, ['join', 'leave'], true)) {
  $joinFlag = $action === 'join' ? 1 : 0;
  $joinStatus = $action === 'join' ? 'joining' : 'leaving';
  $joinStmt = $conn->prepare('UPDATE users SET v6_joined = ?, v6_status = ?, v6_status_at = NOW() WHERE twitch_user_id = ?');
  $joinOk = false;
  if ($joinStmt) {
    $joinStmt->bind_param('iss', $joinFlag, $joinStatus, $twitchUserId);
    $joinOk = $joinStmt->execute();
    $joinStmt->close();
  }
  if ($joinOk && $action === 'join') {
    // Stop any stable or beta process still in the channel so commands are not answered twice
    bots_api_stop_all_for_channel($username);
  }
  ob_clean();
  header('Content-Type: application/json');
  echo json_encode([
    'success' => $joinOk,
    'action' => $action,
    'bot' => 'v6',
    'message' => $joinOk
      ? ($action === 'join' ? 'Joining your channel. Version 6 will be in chat shortly.' : 'Leaving your channel.')
      : 'Could not save your choice. Please try again.',
  ]);
  exit();
}
// Check if custom bot mode is enabled (only for stable/beta/v6 and only when starting the bot)
$useCustomBot = false;
$customBotUsername = null;
if ($action === 'run' && isset($_POST['use_custom_bot']) && ($_POST['use_custom_bot'] === 'true' || $_POST['use_custom_bot'] === '1') && in_array($bot, ['stable', 'beta', 'v6'], true)) {
  // Query custom_bots table for this channel
  $stmt = $conn->prepare("SELECT bot_username, is_verified FROM custom_bots WHERE channel_id = ? LIMIT 1");
  if ($stmt) {
    $stmt->bind_param('s', $user_id);
    $stmt->execute();
    $result_cb = $stmt->get_result();
    if ($row = $result_cb->fetch_assoc()) {
      if ($row['is_verified'] == 1) {
        $useCustomBot = true;
        $customBotUsername = $row['bot_username'];
      } else {
        // Custom bot exists but not verified
        ob_clean();
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'message' => t('bot_action_custom_bot_unverified')]);
        exit();
      }
    } else {
      // No custom bot configured
      ob_clean();
      header('Content-Type: application/json');
      echo json_encode(['success' => false, 'message' => t('bot_action_no_custom_bot')]);
      exit();
    }
    $stmt->close();
  }
}

// Opt-in custom channel module: prefer session (userdata), allow POST override for immediate UI state
$loadCustomModule = ((int)($_SESSION['use_custom_module'] ?? 0)) === 1;
if (isset($_POST['load_custom_module'])) {
  $loadCustomModule = ($_POST['load_custom_module'] === 'true' || $_POST['load_custom_module'] === '1');
}

// Prepare parameters
$params = [
  'username' => $username,
  'twitch_user_id' => $twitchUserId,
  'auth_token' => $authToken,
  'refresh_token' => $refreshToken,
  'api_key' => $apiKey,
  'use_custom_bot' => $useCustomBot,
  'custom_bot_username' => $customBotUsername,
  'use_self' => (isset($_POST['use_self']) && ($_POST['use_self'] === 'true' || $_POST['use_self'] === '1')) ? true : false,
  'load_custom_module' => $loadCustomModule,
];

if ($bot === 'kick' && ($actionMap[$action] ?? '') === 'run') {
  require_once '/var/www/dashboard/includes/kick_bot.php';
  $kickConfigPath = '/var/www/config/kick.php';
  if (!is_file($kickConfigPath)) {
    $kickConfigPath = '/var/www/config/kick.php';
  }
  if (is_file($kickConfigPath)) {
    require_once $kickConfigPath;
  }
  $kickTokens = kick_bot_get_tokens($conn, $username);
  if (!$kickTokens) {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('bot_kick_not_connected')]);
    exit();
  }
  $kickClientId = isset($kick_client_id) ? trim((string)$kick_client_id) : '';
  $kickClientSecret = isset($kick_client_secret) ? trim((string)$kick_client_secret) : '';
  if ($kickClientId === '' || $kickClientSecret === '') {
    ob_clean();
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'message' => t('bot_kick_app_not_configured')]);
    exit();
  }
  $params['twitch_user_id'] = $kickTokens['kick_user_id'];
  $params['auth_token'] = $kickTokens['access_token'];
  $params['refresh_token'] = $kickTokens['refresh_token'];
  $params['kick_username'] = $kickTokens['kick_username'];
  $params['kick_chatroom_id'] = $kickTokens['chatroom_id'];
  $params['kick_client_id'] = $kickClientId;
  $params['kick_client_secret'] = $kickClientSecret;
}

// Perform the bot action with timeout monitoring
$startTime = time();
$maxExecutionTime = 12; // Leave buffer for cleanup
try {
  $result = performBotAction($actionMap[$action], $bot, $params);
  // Check if we're approaching timeout
  if ((time() - $startTime) >= $maxExecutionTime) {
    $result = [
      'success' => false, 
      'message' => t('bot_action_timed_out'),
      'timeout' => true
    ];
  }
} catch (Exception $e) {
  $result = [
    'success' => false,
    'message' => 'Error: ' . $e->getMessage(),
    'error' => true
  ];
}

// Add some debugging information
error_log("Bot action performed - Bot: $bot, Action: $action, Username: $username, Duration: " . (time() - $startTime) . "s, Result: " . json_encode($result));

// Return response
ob_clean(); // Clear any accidental output
header('Content-Type: application/json');
echo json_encode($result);
exit();
?>

