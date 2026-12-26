<?php
require_once '/var/www/lib/session_bootstrap.php';
$userLanguage = isset($_SESSION['language']) ? $_SESSION['language'] : (isset($user['language']) ? $user['language'] : 'EN');
include_once __DIR__ . '/lang/i18n.php';

require_once '/var/www/lib/require_auth.php';
$consoleLog = '';

// Page Title and Initial Variables
$pageTitle = t('bot_management_title');
$versionRunning = '';
$betaVersionRunning = '';
$v6VersionRunning = '';
$newVersion = '';
$betaNewVersion = '';
$v6NewVersion = '';
$BotIsMod = false;
$BotModMessage = "";

$cookieOpts = [
  'expires' => time() + (86400 * 30),
  'path' => '/',
  'secure' => true,
  'httponly' => true,
  'samesite' => 'Lax',
];
$selectedPlatform = $_GET['platform'] ?? null;
if (isset($_GET['platform']) && in_array($_GET['platform'], ['twitch', 'kick'], true)) {
  setcookie('selectedPlatform', $_GET['platform'], $cookieOpts);
  $selectedPlatform = $_GET['platform'];
} elseif (isset($_COOKIE['selectedPlatform']) && in_array($_COOKIE['selectedPlatform'], ['twitch', 'kick'], true)) {
  $selectedPlatform = $_COOKIE['selectedPlatform'];
} else {
  $selectedPlatform = 'twitch';
}
if (!in_array($selectedPlatform, ['twitch', 'kick'], true)) {
  $selectedPlatform = 'twitch';
}

$selectedBot = $_GET['bot'] ?? null;
if ($selectedPlatform === 'kick') {
  $selectedBot = 'kick';
} else {
  if (isset($_GET['bot']) && in_array($_GET['bot'], ['stable', 'beta', 'v6'], true)) {
    setcookie('selectedBot', $_GET['bot'], $cookieOpts);
    $selectedBot = $_GET['bot'];
  } elseif (!isset($_GET['bot']) && isset($_COOKIE['selectedBot']) && in_array($_COOKIE['selectedBot'], ['stable', 'beta', 'v6'], true)) {
    $selectedBot = $_COOKIE['selectedBot'];
  } else {
    $selectedBot = 'stable';
  }
  if (!in_array($selectedBot, ['stable', 'beta', 'v6'], true)) {
    $selectedBot = 'stable';
  }
}

// Include files for database and user data
require_once "/var/www/config/db_connect.php";
include '/var/www/config/twitch.php';
include 'includes/userdata.php';
include "includes/mod_access.php";
include 'includes/user_db_connect.php'; // FAST SHELL: connection only, no bulk table load
session_write_close();
// While v6 is in the channel the stable and beta bots cannot run
$v6Joined = false;
if (isset($conn) && $conn instanceof mysqli && !empty($twitchUserId)) {
  $v6JoinStmt = $conn->prepare('SELECT v6_joined FROM users WHERE twitch_user_id = ? LIMIT 1');
  if ($v6JoinStmt) {
    $v6JoinStmt->bind_param('s', $twitchUserId);
    $v6JoinStmt->execute();
    $v6JoinRow = $v6JoinStmt->get_result()->fetch_assoc() ?: [];
    $v6JoinStmt->close();
    $v6Joined = !empty($v6JoinRow['v6_joined']);
  }
}

// Status/stream/Helix hydrate after paint (not a list table).
if (isset($_GET['ajax_action']) && $_GET['ajax_action'] === 'list') {
  header('Content-Type: application/json');
  try {
    require_once __DIR__ . '/api/ssh_file_status.php';
    require_once __DIR__ . '/api/twitch_stream_status.php';
    require_once __DIR__ . '/api/twitch_bot_status.php';
    require_once __DIR__ . '/api/twitch_beta_access.php';

    $betaResult = checkBetaAccess($user, $twitchUserId, $authToken, $clientID);
    $ajaxBetaAccess = !empty($betaResult['betaAccess']);
    $ajaxTier = $betaResult['tier'] ?? 'None';

    $ajaxBotIsBanned = false;
    $ajaxBotBanReason = '';
    $ajaxBotIsMod = false;
    if ($username !== 'botofthespecter') {
      $ajaxBotIsMod = checkBotIsMod($twitchUserId, $authToken, $clientID);
      if (!$ajaxBotIsMod) {
        $banStatus = checkBotIsBanned($twitchUserId, $authToken, $clientID);
        $ajaxBotIsBanned = !empty($banStatus['banned']);
        $ajaxBotBanReason = $banStatus['reason'] ?? '';
      }
    } else {
      $ajaxBotIsMod = true;
    }

    $ajaxBotModMessage = '';
    if ($ajaxBotIsBanned) {
      $ajaxBotModMessage = t('bot_banned_message', ['reason' => htmlspecialchars($ajaxBotBanReason)]);
    } elseif (!$ajaxBotIsMod) {
      $ajaxBotModMessage = t('bot_not_moderator_message');
    }

    $dbStatus = null;
    $sshStatus = null;
    $twitchStatus = null;
    $finalStatus = null;
    $internalOnline = false;
    if (isset($username) && $username !== '') {
      $stmt = $db->prepare("SELECT status FROM stream_status");
      $stmt->execute();
      $stmt->bind_result($dbStatus);
      if (!$stmt->fetch()) {
        $dbStatus = null;
      }
      $stmt->close();
      $sshStatus = checkSSHFileStatus($username);
      $twitchStatus = checkTwitchStreamStatus($twitchUserId, $authToken, $clientID);
      if ($twitchStatus === 'True') {
        $finalStatus = 'True';
      } elseif ($dbStatus === 'True' || $sshStatus === 'True') {
        $finalStatus = 'True';
      } elseif ($dbStatus === 'False' && $sshStatus === 'False') {
        $finalStatus = 'False';
      } elseif ($dbStatus === 'False' && $sshStatus === null) {
        $finalStatus = 'False';
      } elseif ($dbStatus === null && $sshStatus === 'False') {
        $finalStatus = 'False';
      } elseif ($dbStatus === null && $sshStatus === null) {
        $finalStatus = null;
      } else {
        $finalStatus = 'False';
      }
      $internalOnline = ($dbStatus === 'True' || $sshStatus === 'True');
    }

    $formatStatus = static function ($status) {
      if ($status === 'True') return 'Online';
      if ($status === 'False') return 'Offline';
      return $status ?? 'null';
    };

    echo json_encode([
      'success' => true,
      'beta_access' => $ajaxBetaAccess,
      'tier' => $ajaxTier,
      'bot_is_mod' => $ajaxBotIsMod,
      'bot_is_banned' => $ajaxBotIsBanned,
      'bot_ban_reason' => $ajaxBotBanReason,
      'bot_mod_message' => $ajaxBotModMessage,
      'stream' => [
        'db' => $dbStatus,
        'ssh' => $sshStatus,
        'twitch' => $twitchStatus,
        'final' => $finalStatus,
        'internal_online' => $internalOnline,
      ],
      'stream_labels' => [
        'db' => $formatStatus($dbStatus),
        'ssh' => $formatStatus($sshStatus),
        'twitch' => $formatStatus($twitchStatus),
        'final' => $formatStatus($finalStatus),
      ],
      'tooltips' => [
        'db' => t('bot_db_explanation'),
        'ssh' => t('bot_ssh_explanation'),
        'twitch' => t('bot_twitch_explanation'),
        'final' => t('bot_final_explanation'),
      ],
    ]);
  } catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['success' => false, 'error' => $e->getMessage()]);
  }
  exit();
}

$stmt = $db->prepare("SELECT timezone FROM profile");
$stmt->execute();
$result = $stmt->get_result();
$channelData = $result->fetch_assoc();
$timezone = $channelData['timezone'] ?? 'UTC';
$stmt->close();
date_default_timezone_set($timezone);
$isTechnical = isset($user['is_technical']) ? (bool)$user['is_technical'] : false;
$isActingAs = isset($_SESSION['admin_act_as_active']) && $_SESSION['admin_act_as_active'] === true;

// Check if user has a verified custom bot
$hasVerifiedCustomBot = false;
$customBotUsername = null;
if (isset($user_id)) {
  $stmt = $conn->prepare("SELECT bot_username, is_verified FROM custom_bots WHERE channel_id = ? LIMIT 1");
  if ($stmt) {
    $stmt->bind_param('s', $user_id);
    $stmt->execute();
    $result = $stmt->get_result();
    if ($row = $result->fetch_assoc()) {
      if ($row['is_verified'] == 1) {
        $hasVerifiedCustomBot = true;
        $customBotUsername = $row['bot_username'];
      }
    }
    $stmt->close();
  }
}

require_once __DIR__ . '/includes/kick_bot.php';
$kickConnected = false;
$kickChannelName = '';
if (isset($username, $conn) && $username !== '') {
  $kickRow = kick_bot_get_tokens($conn, $username);
  if ($kickRow) {
    $kickConnected = true;
    $kickChannelName = $kickRow['kick_username'];
  }
}

// Start output buffering for layout template
ob_start();
?>
<div id="bot-mod-banner-host" aria-busy="true">
  <div id="bot-mod-banner-skeleton" class="sp-skeleton-stack" aria-hidden="true">
    <span class="sp-skeleton-line w-80"></span>
  </div>
</div>
<div class="bot-page-cols">
  <div class="bot-col-sidebar bot-sidebar-status">
    <div class="sp-card">
      <div class="sp-card-header" style="justify-content:center;">
        <span class="sp-card-title"><?php echo t('bot_channel_status'); ?></span>
      </div>
      <div id="channel-status-body" class="sp-card-body" style="text-align:center;" aria-busy="true">
        <p style="font-size:0.78rem; color:var(--text-muted); margin-bottom:0.75rem;"><?php echo t('bot_status_combined_note'); ?></p>
        <span id="channel-status-tag" class="bot-stream-status bot-status-tag">
          <span class="sp-skeleton sp-skeleton-line w-40" aria-hidden="true" style="display:inline-block; height:0.75rem; vertical-align:middle;"></span>
        </span>
        <div id="channel-status-debug"></div>
        <div id="channel-status-actions" style="margin-top:0.75rem;">
          <span class="sp-skeleton-line w-80" aria-hidden="true"></span>
        </div>
      </div>
    </div>
  </div>
  <div class="bot-col-sidebar bot-sidebar-version">
    <!-- Version Info Card -->
    <div class="sp-card">
      <div class="sp-card-body">
        <p class="sp-card-title" style="display:block; text-align:center; margin-bottom:0.75rem;">
          <?php if ($selectedBot === 'stable'): ?>
            <?php echo t('bot_stable_version_info'); ?>
          <?php elseif ($selectedBot === 'beta'): ?>
            <?php echo t('bot_beta_version_info'); ?>
          <?php elseif ($selectedBot === 'kick'): ?>
            <?php echo t('bot_kick_version_info'); ?>
          <?php endif; ?>
        </p>
        <div class="version-meta" id="bot-version-meta" aria-busy="true">
          <p>
            <span style="color:var(--text-muted);"><?php echo t('bot_last_updated'); ?></span>
            <span id="last-updated" style="color:var(--blue); display:inline-block; min-width:5rem; vertical-align:middle;">
              <span class="sp-skeleton sp-skeleton-line w-50" aria-hidden="true" style="display:inline-block; height:0.75rem; vertical-align:middle;"></span>
            </span>
          </p>
          <p>
            <span style="color:var(--text-muted);"><?php echo t('bot_last_run'); ?></span>
            <span id="last-run" style="color:var(--blue); display:inline-block; min-width:5rem; vertical-align:middle;">
              <span class="sp-skeleton sp-skeleton-line w-40" aria-hidden="true" style="display:inline-block; height:0.75rem; vertical-align:middle;"></span>
            </span>
          </p>
          <p>
            <span style="color:var(--text-muted);"><?php echo t('bot_running_version'); ?></span>
            <span id="running-version" style="color:var(--blue);">
              <span class="sp-skeleton sp-skeleton-line w-40" aria-hidden="true" style="display:inline-block; height:0.75rem; vertical-align:middle;"></span>
            </span>
          </p>
          <?php if ($selectedBot === 'stable'): ?>
          <p>
            <span style="color:var(--text-muted);"><?php echo t('bot_update_notes'); ?></span>
            <a id="bot-changelog-link" href="https://changelog.botofthespecter.com/" target="_blank"><?php echo t('bot_view_changelog'); ?></a>
          </p>
          <?php endif; ?>
          <div id="version-update-indicator" style="margin-top:0.5rem; display:none;">
            <span class="sp-badge sp-badge-amber"><?php echo t('bot_update_available'); ?></span>
          </div>
        </div>
        <p style="font-size:0.75rem; margin-top:0.75rem; color:var(--text-muted);">
          <?php echo t('bot_last_run_hint'); ?>
        </p>
      </div>
    </div>
  </div>
  <div class="bot-col-sidebar bot-sidebar-api">
    <!-- API Limits Card -->
    <div class="sp-card">
      <div class="sp-card-header" style="justify-content:center;">
        <span class="sp-card-title"><?php echo t('bot_api_limits'); ?></span>
      </div>
      <div class="sp-card-body">
        <div class="api-limit-item" style="margin-bottom:1.25rem;">
          <div style="display:flex; justify-content:space-between; margin-bottom:0.35rem;">
            <span style="color:var(--text-muted);"><?php echo t('bot_song_id_requests'); ?></span>
            <span id="shazam-count" style="color:var(--green); font-weight:700;">--</span>
          </div>
          <span class="api-helper-text"><?php echo t('bot_updated'); ?>: <span id="shazam-updated">--</span></span>
          <progress class="progress progress-success" id="shazam-progress" value="0" max="500"></progress>
        </div>
        <div class="api-limit-item" style="margin-bottom:1.25rem;">
          <div style="display:flex; justify-content:space-between; margin-bottom:0.35rem;">
            <span style="color:var(--text-muted);"><?php echo t('bot_exchange_rate_requests'); ?></span>
            <span id="exchange-count" style="color:var(--blue); font-weight:700;">--</span>
          </div>
          <span class="api-helper-text"><?php echo t('bot_updated'); ?>: <span id="exchange-updated">--</span></span>
          <progress class="progress progress-info" id="exchange-progress" value="0" max="1500"></progress>
        </div>
        <div class="api-limit-item">
          <div style="display:flex; justify-content:space-between; margin-bottom:0.35rem;">
            <span style="color:var(--text-muted);"><?php echo t('bot_weather_requests'); ?></span>
            <span id="weather-count" style="color:var(--amber); font-weight:700;">--</span>
          </div>
          <span class="api-helper-text"><?php echo t('bot_updated'); ?>: <span id="weather-updated">--</span></span>
          <progress class="progress progress-warning" id="weather-progress" value="0" max="1000"></progress>
        </div>
      </div>
    </div>
  </div>
  <!-- Main Bot Management Card -->
  <div class="bot-col-right">
    <div class="bot-col-main">
      <div class="sp-card">
        <div class="sp-card-header">
          <div class="bot-header-wrapper">
            <span class="sp-card-title" style="font-size:1.15rem;">
              <?php echo t('bot_management_title'); ?>
            </span>
            <div class="bot-header-controls">
              <!-- Custom Bot Name Toggle (Verified Custom Bot Required) -->
              <?php if ($hasVerifiedCustomBot): ?>
              <div id="custom-bot-toggle-container" style="display:none; align-items:center; gap:0.5rem;">
                <input id="custom-bot-toggle" type="checkbox" name="custom-bot-toggle" class="switch">
                <label for="custom-bot-toggle" style="white-space:nowrap; display:flex; flex-direction:column; line-height:1.2;">
                  <span><?= t('bot_custom_bot_name') ?></span>
                  <span style="color:var(--text-muted); font-size:0.75rem; margin-top:2px;"><?php echo htmlspecialchars($customBotUsername); ?></span>
                </label>
              </div>
              <?php endif; ?>
              <!-- Use Self Toggle -->
              <div id="use-self-toggle-container" style="display:none; align-items:center; gap:0.5rem;">
                <input id="use-self-toggle" type="checkbox" name="use-self-toggle" class="switch" <?php echo ($use_self ? 'checked' : ''); ?>>
                <label for="use-self-toggle" title="<?= htmlspecialchars(t('bot_use_self_title')) ?>" style="white-space:nowrap; display:flex; align-items:center;">
                  <span><?= t('bot_use_self') ?></span>
                </label>
              </div>
              <!-- Custom channel module (only if {channel}.py exists on bot host) -->
              <div id="custom-module-toggle-container" style="display:none; align-items:center; gap:0.5rem;">
                <input id="custom-module-toggle" type="checkbox" name="custom-module-toggle" class="switch" <?php echo (!empty($use_custom_module) ? 'checked' : ''); ?>>
                <label for="custom-module-toggle" title="<?= htmlspecialchars(t('bot_use_custom_module_title')) ?>" style="white-space:nowrap; display:flex; align-items:center;">
                  <span><?= t('bot_use_custom_module') ?></span>
                </label>
              </div>
              <select id="platform-selector" class="sp-select" onchange="changePlatformSelection(this.value)" style="width:auto;">
                  <option value="twitch" <?php if($selectedPlatform === 'twitch') echo 'selected'; ?>>
                    <?php echo t('bot_platform_twitch'); ?>
                  </option>
                  <option value="kick" <?php if($selectedPlatform === 'kick') echo 'selected'; ?>>
                    <?php echo t('bot_platform_kick'); ?>
                  </option>
                </select>
              <select id="bot-selector" class="sp-select" onchange="changeBotSelection(this.value)" style="width:auto;<?php echo $selectedPlatform === 'kick' ? ' display:none;' : ''; ?>">
                  <option value="stable" <?php if($selectedBot === 'stable') echo 'selected'; ?>>
                    <?php echo t('bot_stable_bot'); ?>
                  </option>
                  <option value="beta" <?php if($selectedBot === 'beta') echo 'selected'; ?>>
                    <?php echo t('bot_beta_bot'); ?>
                  </option>
                  <option value="v6" <?php if($selectedBot === 'v6') echo 'selected'; ?>>
                    <?php echo t('bot_version_6'); ?>
                  </option>
                </select>
            </div>
          </div>
        </div>
        <div class="sp-card-body">
          <?php if ($selectedBot === 'stable'): ?>
            <h3 style="font-size:1.15rem; font-weight:700; text-align:center; margin:0 0 0.5rem;">
              <?php echo t('bot_stable_controls'); ?> <span id="bot-controls-version" style="color:var(--blue);"></span>
            </h3>
            <p style="font-size:0.875rem; color:var(--text-secondary); text-align:center; margin-bottom:1rem;">
              <?php echo t('bot_stable_description'); ?>
            </p>
          <?php elseif ($selectedBot === 'beta'): ?>
            <h3 style="font-size:1.15rem; font-weight:700; text-align:center; margin:0 0 0.5rem;">
              <?php echo t('bot_beta_controls'); ?> <span id="bot-beta-version-label" style="color:var(--blue);"></span>
            </h3>
            <p style="font-size:0.875rem; color:var(--text-secondary); text-align:center; margin-bottom:1rem;">
              <?php echo t('bot_beta_description'); ?>
            </p>
          <?php elseif ($selectedBot === 'v6'): ?>
            <h3 style="font-size:1.15rem; font-weight:700; text-align:center; margin:0 0 0.5rem;">
              <?php echo t('bot_v6_controls'); ?> <span id="bot-v6-version-label" style="color:var(--blue);"></span>
            </h3>
            <p style="font-size:0.875rem; color:var(--text-secondary); text-align:center; margin-bottom:1rem;">
              <?php echo t('bot_v6_description'); ?>
            </p>
            <div class="sp-alert sp-alert-info" data-no-support-note="1" style="text-align:center;">
              <p style="margin:0 0 0.75rem;"><i class="fas fa-circle-info"></i> <?php echo t('bot_v6_moved_notice'); ?></p>
              <a href="https://beta.dashboard.botofthespecter.com/bot" class="sp-btn sp-btn-primary"><i class="fas fa-arrow-right"></i> <?php echo t('bot_v6_open_beta_dashboard'); ?></a>
            </div>
            <div id="custom-module-warning-v6" class="sp-alert sp-alert-info" style="display: none;">
              <i class="fas fa-info-circle"></i>
              <span class="custom-module-note-text"><?= t('bot_use_custom_module_note_disabled') ?></span>
            </div>
          <?php elseif ($selectedBot === 'kick'): ?>
            <h3 style="font-size:1.15rem; font-weight:700; text-align:center; margin:0 0 0.5rem;">
              <?php echo t('bot_kick_controls'); ?> <span id="bot-kick-version-label" style="color:var(--blue);"></span>
            </h3>
            <p style="font-size:0.875rem; color:var(--text-secondary); text-align:center; margin-bottom:1rem;">
              <?php echo t('bot_kick_description'); ?>
            </p>
            <?php if ($kickChannelName !== ''): ?>
            <p style="font-size:0.8rem; color:var(--text-muted); text-align:center; margin-bottom:1rem;">
              <?php echo t('bot_kick_channel_label'); ?>: <?php echo htmlspecialchars($kickChannelName); ?>
            </p>
            <?php endif; ?>
            <?php if (!$kickConnected): ?>
            <div class="sp-alert sp-alert-warning" style="text-align:center;">
              <?php echo t('bot_kick_not_connected'); ?>
            </div>
            <?php endif; ?>
          <?php endif; ?>
          <?php if ($selectedBot === 'stable' || $selectedBot === 'beta'): ?>
            <div id="custom-bot-warning" class="sp-alert sp-alert-info" style="display: none;">
              <i class="fas fa-info-circle"></i>
              <?= t('bot_custom_bot_warning') ?>
            </div>
            <div id="use-self-warning" class="sp-alert sp-alert-info" style="display: none;">
              <i class="fas fa-info-circle"></i>
              <?= t('bot_use_self_warning') ?>
            </div>
            <div id="custom-module-warning" class="sp-alert sp-alert-info" style="display: none;">
              <i class="fas fa-info-circle"></i>
              <span class="custom-module-note-text"><?= t('bot_use_custom_module_note_disabled') ?></span>
            </div>
          <?php endif; ?>
          <?php 
          // Only show bot status and controls if the bot is properly configured
          $showBotControls = false;
          if ($selectedBot === 'stable' || $selectedBot === 'beta' || $selectedBot === 'v6' || $selectedBot === 'kick') {
            $showBotControls = true;
          } 
          ?>
          <?php if ($showBotControls): ?>
          <div id="bot-status-region" style="display:flex; justify-content:center; align-items:center; gap:2rem; margin-bottom:1rem;" aria-busy="true">
            <span style="font-size:2rem; display:inline-flex; align-items:center; justify-content:center; min-width:3rem; min-height:3rem;" id="botStatusIcon">
              <span class="sp-skeleton-avatar lg" aria-hidden="true"></span>
            </span>
            <span style="font-size:1rem; font-weight:600;">
              <?php echo t('bot_status_label'); ?>
              <span id="bot-status-text" style="color:var(--blue); display:inline-block; min-width:5.5rem; vertical-align:middle;">
                <span class="sp-skeleton sp-skeleton-line w-60" aria-hidden="true" style="display:inline-block; height:0.9rem; vertical-align:middle;"></span>
              </span>
              <?php if ($isTechnical): ?>
              <div id="bot-pid-display" style="color:var(--text-muted); font-size:0.75rem; margin-top:0.25rem; display:none;">
                PID: <span id="bot-pid-value">--</span>
              </div>
              <?php endif; ?>
            </span>
          </div>
          <p id="bot-mod-inline" style="color:var(--red); text-align:center; margin-bottom:0.5rem; display:none;"></p>
          <div id="beta-access-warning" class="sp-alert sp-alert-warning" style="text-align:center; display:none;">
            <?php echo t('bot_beta_subscription_warning', ['premium_url' => 'premium.php']); ?>
          </div>
          <?php if ($v6Joined && ($selectedBot === 'stable' || $selectedBot === 'beta')): ?>
          <div id="v6-blocks-old-bots" class="sp-alert sp-alert-warning" style="text-align:center;">
            <i class="fas fa-triangle-exclamation"></i> <?php echo t('bot_v6_blocks_old_bots'); ?>
          </div>
          <?php endif; ?>
          <?php if ($selectedBot !== 'v6'): // V6 is started and stopped from the beta dashboard only ?>
          <div id="bot-controls-container" style="display:flex; justify-content:center; margin-bottom:0.5rem;" aria-busy="true">
            <button class="sp-btn sp-btn-primary" disabled>
              <i class="fas fa-spinner fa-spin"></i>
              <span><?php echo t('bot_checking_status'); ?></span>
            </button>
          </div>
          <?php endif; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
    <div class="bot-col-system">
      <!-- System Status Card -->
      <div class="sp-card">
        <div class="sp-card-header">
          <div class="header-left header-placeholder"></div>
          <!-- Center: Title -->
          <span class="sp-card-title" style="flex:1; justify-content:center;">
            <?php echo t('bot_system_status'); ?>
          </span>
          <!-- Right side: Network Status -->
          <?php if ($isTechnical): ?>
          <div class="header-right">
            <div class="network-status-container">
              <div class="network-status-inner" style="font-family:monospace; font-size:0.75rem;">
                <div style="font-weight:600; margin-bottom:2px; color:var(--text-primary);">
                  <i class="fas fa-network-wired"></i> <?php echo t('bot_network_status'); ?>
                </div>
                <div style="color:var(--text-muted);">
                  <span style="color:var(--text-muted);"><?php echo t('bot_avg_latency'); ?></span> <span id="network-avg-latency">--ms</span>
                </div>
                <div style="color:var(--text-muted);">
                  <span style="color:var(--text-muted);"><?php echo t('bot_services_up'); ?></span> <span id="services-up-count">--/--</span>
                </div>
              </div>
            </div>
          </div>
          <?php else: ?>
          <div class="header-right header-placeholder"></div>
          <?php endif; ?>
        </div>
        <?php if ($isTechnical): ?>
          <div class="sp-alert sp-alert-info" style="text-align:center; border-radius:0; margin:0; border-left:none; border-right:none;">
<?php echo t('bot_datacenter_notice'); ?>
          </div>
        <?php endif; ?>
        <div class="sp-card-body" style="padding-top:0;">
          <h4 style="font-size:1rem; font-weight:700; text-align:center; margin:1rem 0; color:var(--text-primary);">
            <?php echo t('bot_generic_services'); ?>
          </h4>
          <!-- Service Health Meters -->
          <div class="service-grid">
            <div class="service-box">
              <div class="service-icon"><i id="apiService" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name"><?php echo t('bot_api_service'); ?></h4>
              <p id="api-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="api-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="api-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
            <div class="service-box">
              <div class="service-icon"><i id="databaseService" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name"><?php echo t('bot_database_service'); ?></h4>
              <p id="db-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="db-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="db-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
            <div class="service-box">
              <div class="service-icon"><i id="notificationService" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name"><?php echo t('bot_notification_service'); ?></h4>
              <p id="notif-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="notif-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="notif-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
            <div class="service-box">
              <div class="service-icon"><i id="botsService" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name"><?php echo t('bot_server_service'); ?></h4>
              <p id="bots-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="bots-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="bots-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
            <div class="service-box">
              <div class="service-icon"><i id="discordService" class="fab fa-discord fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name"><?php echo t('bot_discord_bot_service'); ?></h4>
              <p id="discord-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_pid_label'); ?></span> <span id="discord-service-pid">--</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="discord-service-latency"><?php echo t('bot_not_recorded'); ?></span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="discord-service-lastcheck"><?php echo t('bot_not_recorded'); ?></span></div>
                </div>
              <?php endif; ?>
            </div>
          </div>
          <?php if (false): // Streaming services disabled - hidden but code preserved for future use ?>
          <h4 style="font-size:1rem; font-weight:700; text-align:center; margin:1.25rem 0; color:var(--text-primary);">
            <?php echo t('bot_streaming_service_status'); ?>
          </h4>
          <div class="service-grid">
            <div class="service-box">
              <div class="service-icon"><i id="auEast1Service" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name">AU-EAST-1</h4>
              <p id="auEast1-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="auEast1-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="auEast1-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
            <div class="service-box">
              <div class="service-icon"><i id="usWest1Service" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name">US-WEST-1</h4>
              <p id="usWest1-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="usWest1-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="usWest1-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
            <div class="service-box">
              <div class="service-icon"><i id="usEast1Service" class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i></div>
              <h4 class="service-name">US-EAST-1</h4>
              <p id="usEast1-service-status" class="service-status"><?php echo t('bot_running_normally'); ?></p>
              <?php if ($isTechnical): ?>
                <div class="service-tech">
                  <div><span class="service-tech-label"><?php echo t('bot_latency_label'); ?></span> <span id="usEast1-service-latency">--ms</span></div>
                  <div><span class="service-tech-label"><?php echo t('bot_last_check_label'); ?></span> <span id="usEast1-service-lastcheck">--</span></div>
                </div>
              <?php endif; ?>
            </div>
          </div>
          <?php endif; // End streaming services section ?>
        </div>
      </div>
    </div>
  </div>
</div>
<?php
$content = ob_get_clean();

ob_start();
?>
<script>
const latestStableVersion = <?php echo json_encode($newVersion); ?>;
const latestBetaVersion = <?php echo json_encode($betaNewVersion); ?>;
const latestV6Version = <?php echo json_encode($v6NewVersion); ?>;
const latestKickVersion = '';
const serverSelectedBot = <?php echo json_encode($selectedBot); ?>;
const serverSelectedPlatform = <?php echo json_encode($selectedPlatform); ?>;
window.kickConnected = <?php echo $kickConnected ? 'true' : 'false'; ?>;
// Make versions accessible globally for updates
window.latestStableVersion = latestStableVersion;
window.latestBetaVersion = latestBetaVersion;
window.latestV6Version = latestV6Version;
window.latestKickVersion = latestKickVersion;
// Track which update notifications we've already shown to avoid duplicates
window._seenUpdateNotifications = window._seenUpdateNotifications || new Set();
const serverStableVersion = <?php echo json_encode($versionRunning); ?>;
const serverBetaVersion = <?php echo json_encode($betaVersionRunning); ?>;
const serverV6Version = <?php echo json_encode($v6VersionRunning); ?>;
// Server-side setting for using custom bot name (from userdata.php)
const serverUseCustom = <?php echo json_encode((int)($use_custom ?? 0)); ?>;
// Server-side setting for using your own account to send messages
const serverUseSelf = <?php echo json_encode((int)($use_self ?? 0)); ?>;
// Opt-in custom channel module (file must also exist on bot host)
const serverUseCustomModule = <?php echo json_encode((int)($use_custom_module ?? 0)); ?>;
window.serverUseCustomModule = serverUseCustomModule;
window.customModuleAvailable = false;
// True after the user changes the toggle until the next successful start applies it.
window.customModuleSettingPending = false;
window.botProcessRunning = false;
const customModuleNoteStrings = {
  enabled: <?php echo json_encode(t('bot_use_custom_module_note_enabled')); ?>,
  disabled: <?php echo json_encode(t('bot_use_custom_module_note_disabled')); ?>,
  pendingStart: <?php echo json_encode(t('bot_use_custom_module_note_pending_start')); ?>,
  pendingRestart: <?php echo json_encode(t('bot_use_custom_module_note_pending_restart')); ?>,
  pendingV6: <?php echo json_encode(t('bot_use_custom_module_note_pending_v6')); ?>
};
document.addEventListener('DOMContentLoaded', function() {
  const isTechnical = <?php echo json_encode($isTechnical); ?>;
  let isBotMod = false;
  const v6BlocksRun = <?php echo json_encode($v6Joined); ?>;
  let hasBetaAccess = <?php echo json_encode((bool)($betaAccess ?? false)); ?>;
  const isActingAs = <?php echo json_encode($isActingAs); ?>;
  // Initialize the notification deletion functionality
  const deleteButtons = document.querySelectorAll('.sp-notif .sp-notif-close');
  deleteButtons.forEach(button => {
    const notification = button.parentNode;
    button.addEventListener('click', () => { notification.parentNode.removeChild(notification); });
  });
  // Global flag to track bot run operations in progress
  let botRunOperationInProgress = false;
  let currentBotBeingStarted = null;
  // Bot control buttons
  let stopBotBtn = document.getElementById('stop-bot-btn');
  let runBotBtn = document.getElementById('run-bot-btn');
  let botActionInProgress = false;
  const urlParams = new URLSearchParams(window.location.search);
  const selectedBot = urlParams.get('bot') || serverSelectedBot || 'stable';
  // Custom Bot Toggle functionality
  // Note: Toggle state is provided by server-side `$use_custom` (from userdata.php)
  const customBotToggleContainer = document.getElementById('custom-bot-toggle-container');
  const customBotToggle = document.getElementById('custom-bot-toggle');
  const customBotWarning = document.getElementById('custom-bot-warning');
  // Only initialize custom bot toggle if element exists (verified custom bot required)
  if (customBotToggle) {
  // Function to show/hide custom bot toggle based on selected bot
  function updateCustomBotToggleVisibility() {
    const currentBot = getCurrentBotType();
    if (customBotToggleContainer) {
      if (currentBot === 'stable' || currentBot === 'beta') {
        customBotToggleContainer.style.display = 'block';
      } else {
        customBotToggleContainer.style.display = 'none';
      }
    }
  }
  // Function to update custom bot warning visibility
  function updateCustomBotWarningVisibility() {
    const currentBot = getCurrentBotType();
    if (customBotWarning && (currentBot === 'stable' || currentBot === 'beta')) {
      const isEnabled = customBotToggle ? customBotToggle.checked : false;
      customBotWarning.style.display = isEnabled ? 'block' : 'none';
    } else if (customBotWarning) {
      customBotWarning.style.display = 'none';
    }
  }
  // Initialize toggle state from server variable
  function loadCustomBotToggleState() {
    // Initialize the checkbox from the server-side value
    if (customBotToggle) {
      customBotToggle.checked = (serverUseCustom === 1);
    }
    // Update warning visibility after loading state
    updateCustomBotWarningVisibility();
  }
  // Handle toggle change
  if (customBotToggle) {
    customBotToggle.addEventListener('change', function() {
      const isEnabled = this.checked;
      try { window.serverUseCustom = isEnabled ? 1 : 0; } catch (e) { /* ignore */ }
      console.log('Custom Bot Name:', isEnabled ? 'Enabled' : 'Disabled');
      // Enforce mutual exclusivity: enabling custom clears + disables Use Self
      try {
        const useSelfEl = document.getElementById('use-self-toggle');
        if (useSelfEl) {
          if (isEnabled) {
            try { useSelfEl.checked = false; } catch(e) {}
          }
          try { updateUseSelfWarningVisibility(); } catch(e) {}
        }
      } catch (e) { /* ignore */ }
      // Update warning visibility for custom bot
      updateCustomBotWarningVisibility();
      // Persist custom setting and enforced use_self state to server
      const postBody = `use_custom=${isEnabled ? 1 : 0}` + (isEnabled ? '&use_self=0' : '');
      fetchWithTimeout('/api/update_use_custom.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: postBody
      }, 8000)
      .then(r => r.json())
      .then(data => {
        if (data && data.success) {
          try { window.serverUseCustom = parseInt(data.use_custom); } catch(e) {}
          try { if (typeof data.use_self !== 'undefined') window.serverUseSelf = parseInt(data.use_self); } catch(e) {}
        } else {
          // Revert toggle on failure
          try { customBotToggle.checked = !isEnabled; } catch(e) {}
          showNotification(<?php echo json_encode(t('bot_save_preference_failed', [':message' => ':message'])); ?>.replace(':message', (data.message || <?php echo json_encode(t('bot_unknown_value')); ?>)), 'danger');
          updateCustomBotWarningVisibility();
        }
      })
      .catch(err => {
        try { customBotToggle.checked = !isEnabled; } catch(e) {}
        updateCustomBotWarningVisibility();
        showNotification(<?php echo json_encode(t('bot_network_error_save_preference')); ?>, 'danger');
      });
      if (isEnabled) {
        showNotification(<?php echo json_encode(t('bot_custom_name_enabled')); ?>, 'success');
      } else {
        showNotification(<?php echo json_encode(t('bot_custom_name_disabled')); ?>, 'info');
      }
    });
  }
  // Initialize toggle state and visibility (only if toggle exists)
  if (customBotToggle) {
    loadCustomBotToggleState();
    updateCustomBotToggleVisibility();
  }
  } // End of custom bot toggle initialization
  // Initialize "Use Self" toggle behavior
  const useSelfToggle = document.getElementById('use-self-toggle');
  if (useSelfToggle) {
    // Initialize from server-side value or cookie
    try {
      const cookieMatch = document.cookie.match(/(?:^|; )useSelf=(\d)/);
      if (cookieMatch) {
        useSelfToggle.checked = cookieMatch[1] === '1';
      } else {
        useSelfToggle.checked = (serverUseSelf === 1);
      }
    } catch (e) { /* ignore */ }
    // Functions to show/hide the toggle and warning based on selected bot
    function updateUseSelfToggleVisibility() {
      const currentBot = getCurrentBotType();
      const container = document.getElementById('use-self-toggle-container');
      if (container) {
        container.style.display = (currentBot === 'stable' || currentBot === 'beta') ? 'flex' : 'none';
      }
    }
    function updateUseSelfWarningVisibility() {
      const currentBot = getCurrentBotType();
      const warning = document.getElementById('use-self-warning');
      if (warning && (currentBot === 'stable' || currentBot === 'beta')) {
        warning.style.display = useSelfToggle.checked ? 'block' : 'none';
      } else if (warning) {
        warning.style.display = 'none';
      }
    }
    useSelfToggle.addEventListener('change', function() {
      const isEnabled = this.checked;
      // Persist to cookie for server-side and page reload visibility
      document.cookie = 'useSelf=' + (isEnabled ? '1' : '0') + '; path=/';
      // Enforce mutual exclusivity: enabling Use Self clears + disables Custom
      try {
        const customEl = document.getElementById('custom-bot-toggle');
        if (customEl) {
          if (isEnabled) {
            try { customEl.checked = false; } catch(e) {}
          }
          try { updateCustomBotWarningVisibility(); } catch(e) {}
        }
      } catch (e) { /* ignore */ }
      // Persist Use Self and enforced custom state to server
      try {
        const postBody = `use_self=${isEnabled ? 1 : 0}` + (isEnabled ? '&use_custom=0' : '');
        fetchWithTimeout('/api/update_use_custom.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
          body: postBody
        }, 8000).then(r => r.json()).then(data => {
          if (data && data.success) {
            try { if (typeof data.use_self !== 'undefined') window.serverUseSelf = parseInt(data.use_self); } catch(e) {}
            try { if (typeof data.use_custom !== 'undefined') window.serverUseCustom = parseInt(data.use_custom); } catch(e) {}
          } else {
            showNotification(<?php echo json_encode(t('bot_save_use_self_failed')); ?>, 'danger');
          }
        }).catch(() => {
          // network/save failure is non-fatal
        });
      } catch (e) {
        // ignore
      }
      updateUseSelfWarningVisibility();
      showNotification(isEnabled ? <?php echo json_encode(t('bot_use_self_enabled')); ?> : <?php echo json_encode(t('bot_use_self_disabled')); ?>, isEnabled ? 'success' : 'info');
    });
    // Initial visibility update
    updateUseSelfToggleVisibility();
    updateUseSelfWarningVisibility();
    // Enforce initial mutual exclusivity: if both toggles are checked, prefer Custom and clear Use Self.
    try {
      const customEl = document.getElementById('custom-bot-toggle');
      const useSelfEl = document.getElementById('use-self-toggle');
        if (customEl && useSelfEl) {
        // If both are checked, clear use_self to ensure single active mode
        if (customEl.checked && useSelfEl.checked) {
          try { useSelfEl.checked = false; } catch(e) {}
          updateUseSelfWarningVisibility();
          // Persist enforced state to server
          try {
            fetchWithTimeout('/api/update_use_custom.php', {
              method: 'POST',
              headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
              body: 'use_custom=1&use_self=0'
            }, 8000).then(r => r.json()).then(data => {
              if (data && data.success) {
                try { window.serverUseCustom = parseInt(data.use_custom); } catch(e) {}
                try { window.serverUseSelf = parseInt(data.use_self); } catch(e) {}
              }
            }).catch(() => {});
          } catch (e) {}
        } else if (customEl.checked) {
          // Custom checked: ensure Use Self is off
          try { useSelfEl.checked = false; } catch(e) {}
          updateUseSelfWarningVisibility();
        } else if (useSelfEl.checked) {
          // Use Self checked: ensure Custom is off
          try { customEl.checked = false; } catch(e) {}
          updateCustomBotWarningVisibility();
        }
      }
    } catch (e) { /* ignore */ }
  }
  // Custom channel module toggle (shown only when bots API reports file present; stable/beta/v6)
  const customModuleToggleContainer = document.getElementById('custom-module-toggle-container');
  const customModuleToggle = document.getElementById('custom-module-toggle');
  function customModuleNoteText() {
    const enabled = customModuleToggle ? customModuleToggle.checked : (window.serverUseCustomModule === 1);
    if (window.customModuleSettingPending) {
      if (getCurrentBotType() === 'v6') return customModuleNoteStrings.pendingV6;
      return window.botProcessRunning
        ? customModuleNoteStrings.pendingRestart
        : customModuleNoteStrings.pendingStart;
    }
    return enabled ? customModuleNoteStrings.enabled : customModuleNoteStrings.disabled;
  }
  function updateCustomModuleNote() {
    const text = customModuleNoteText();
    document.querySelectorAll('.custom-module-note-text').forEach((el) => { el.innerHTML = text; });
  }
  function updateCustomModuleToggleVisibility() {
    const currentBot = getCurrentBotType();
    const show = window.customModuleAvailable && (currentBot === 'stable' || currentBot === 'beta' || currentBot === 'v6');
    if (customModuleToggleContainer) {
      customModuleToggleContainer.style.display = show ? 'flex' : 'none';
    }
    const warnStable = document.getElementById('custom-module-warning');
    const warnV6 = document.getElementById('custom-module-warning-v6');
    if (warnStable) warnStable.style.display = (show && (currentBot === 'stable' || currentBot === 'beta')) ? 'block' : 'none';
    if (warnV6) warnV6.style.display = (show && currentBot === 'v6') ? 'block' : 'none';
    updateCustomModuleNote();
  }
  function markCustomModuleApplied() {
    if (!window.customModuleSettingPending) return;
    window.customModuleSettingPending = false;
    updateCustomModuleNote();
  }
  // Expose so start/status handlers can clear pending after a successful start.
  window.markCustomModuleApplied = markCustomModuleApplied;
  window.updateCustomModuleToggleVisibility = updateCustomModuleToggleVisibility;
  if (customModuleToggle) {
    customModuleToggle.checked = serverUseCustomModule === 1;
    customModuleToggle.addEventListener('change', function() {
      const isEnabled = this.checked;
      fetchWithTimeout('/api/update_use_custom_module.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `use_custom_module=${isEnabled ? 1 : 0}`
      }, 8000).then(r => r.json()).then(data => {
        if (data && data.success) {
          try { window.serverUseCustomModule = parseInt(data.use_custom_module, 10); } catch (e) {}
          window.customModuleSettingPending = true;
          showNotification(
            isEnabled
              ? <?php echo json_encode(t('bot_use_custom_module_enabled')); ?>
              : <?php echo json_encode(t('bot_use_custom_module_disabled')); ?>,
            isEnabled ? 'success' : 'info'
          );
          showNotification(customModuleNoteText(), 'warning');
        } else {
          showNotification(<?php echo json_encode(t('bot_save_use_custom_module_failed')); ?>, 'danger');
          this.checked = !isEnabled;
        }
        updateCustomModuleToggleVisibility();
      }).catch(() => {
        showNotification(<?php echo json_encode(t('bot_save_use_custom_module_failed')); ?>, 'danger');
        this.checked = !isEnabled;
        updateCustomModuleToggleVisibility();
      });
      updateCustomModuleToggleVisibility();
    });
  }
  updateCustomModuleToggleVisibility();

  function getCurrentBotType() {
    const urlParams = new URLSearchParams(window.location.search);
    const platform = urlParams.get('platform') || getCookie('selectedPlatform') || serverSelectedPlatform || 'twitch';
    if (platform === 'kick' || serverSelectedBot === 'kick') {
      return 'kick';
    }
    let bot = urlParams.get('bot');
    if (!bot) {
      bot = getCookie('selectedBot');
    }
    if (!bot) {
      bot = serverSelectedBot;
    }
    if (!bot || bot === 'kick') {
      bot = 'stable';
    }
    return bot;
  }
  function attachBotButtonListeners() {
    stopBotBtn = document.getElementById('stop-bot-btn');
    runBotBtn = document.getElementById('run-bot-btn');
    if (stopBotBtn) {
      stopBotBtn.addEventListener('click', () => {
        const bot = getCurrentBotType();
        if (bot === 'stable') handleStableBotAction('stop');
        else if (bot === 'beta') handleBetaBotAction('stop');
        else if (bot === 'v6') handleV6BotAction('stop');
        else if (bot === 'kick') handleKickBotAction('stop');
      });
    }
    if (runBotBtn) {
      runBotBtn.addEventListener('click', () => {
        const bot = getCurrentBotType();
        if (bot === 'stable') handleStableBotAction('run');
        else if (bot === 'beta') handleBetaBotAction('run');
        else if (bot === 'v6') handleV6BotAction('run');
        else if (bot === 'kick') handleKickBotAction('run');
      });
    }
  }
  attachBotButtonListeners();  // Function to handle bot actions
  function handleStableBotAction(action) {
    if (isActingAs) {
      showNotification(<?php echo json_encode(t('bot_acting_as_disabled')); ?>, 'danger');
      return;
    }
    if (action === 'run' && !isBotMod) {
      showNotification(<?php echo json_encode(t('bot_not_moderator_message')); ?>, 'danger');
      return;
    }
    const btn = action === 'stop' ? stopBotBtn : runBotBtn;
    const originalContent = btn.innerHTML;
    // Show immediate feedback that action was initiated
    showNotification(<?php echo json_encode(t('bot_command_sent_stable', [':action' => ':action'])); ?>.replace(':action', action), 'info');
    btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i><span><?php echo t('bot_working'); ?></span>`;
    btn.disabled = true;
    // Set global flag for run operations
    if (action === 'run') {
      botRunOperationInProgress = true;
      currentBotBeingStarted = 'stable';
    }
    // Use setTimeout to avoid blocking the UI
    setTimeout(() => {
      let useCustomNow;
      if (typeof customBotToggle !== 'undefined' && customBotToggle) {
        useCustomNow = customBotToggle.checked;
      } else {
        useCustomNow = (typeof serverUseCustom !== 'undefined') ? (serverUseCustom === 1) : false;
      }
      let useSelfNow;
      if (typeof useSelfToggle !== 'undefined' && useSelfToggle) {
        useSelfNow = useSelfToggle.checked ? 1 : 0;
      } else {
        useSelfNow = (typeof serverUseSelf !== 'undefined' && serverUseSelf === 1) ? 1 : 0;
      }
      let loadModuleNow = 0;
      if (typeof customModuleToggle !== 'undefined' && customModuleToggle) {
        loadModuleNow = customModuleToggle.checked ? 1 : 0;
      } else {
        loadModuleNow = (typeof window.serverUseCustomModule !== 'undefined' && window.serverUseCustomModule === 1) ? 1 : 0;
      }
      fetchWithTimeout('/api/bot_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=${encodeURIComponent(action)}&bot=stable&use_custom_bot=${useCustomNow ? 1 : 0}&use_self=${useSelfNow}&load_custom_module=${loadModuleNow}`
      }, 8000) // Reduced from 15000 to 8000
        .then(response => response.json())
        .then(data => {
          console.log('Stable bot action response:', data);
          // Check if token expired and redirect needed
          if (data.redirect) {
            showNotification(<?php echo json_encode(t('bot_session_expired_redirect')); ?>, 'warning');
            setTimeout(() => { window.location.href = data.redirect; }, 1500);
            return;
          }
          if (data.success) {
            // Immediately update UI optimistically
            const expectedRunning = (action === 'run');
            updateUIOptimistically(expectedRunning, 'Stable');
            window.botProcessRunning = expectedRunning;
            if (action === 'run' && typeof window.markCustomModuleApplied === 'function') {
              window.markCustomModuleApplied();
            } else if (typeof updateCustomModuleNote === 'function') {
              updateCustomModuleNote();
            }
            // Show success message from backend
            if (data.message) {
              showNotification(data.message, 'success');
            }
            // Reset button state
            btn.innerHTML = originalContent;
            btn.disabled = false;
            // Start polling to verify the actual state change
            startStatusVerification('stable', expectedRunning, 0);
            // Reset flag on success
            if (action === 'run') {
              botRunOperationInProgress = false;
              currentBotBeingStarted = null;
            }
          } else { 
            // Reset flag on failure
            if (action === 'run') {
              botRunOperationInProgress = false;
              currentBotBeingStarted = null;
            }
            showNotification(<?php echo json_encode(t('bot_action_failed_stable', [':action' => ':action', ':message' => ':message'])); ?>.replace(':action', action).replace(':message', data.message), 'danger');
            // Always restore button state
            btn.innerHTML = originalContent;
            btn.disabled = false;
          }
        })
        .catch(error => {
          console.error('Error:', error);
          // Reset flag on error
          if (action === 'run') {
            botRunOperationInProgress = false;
            currentBotBeingStarted = null;
          }
          showNotification(<?php echo json_encode(t('bot_error_processing_request', [':error' => ':error'])); ?>.replace(':error', error), 'danger');
          // Always restore button state
          btn.innerHTML = originalContent;
          btn.disabled = false;
        });
    }, 10); // Small delay to prevent UI blocking
  }
  function handleBetaBotAction(action) {
    if (isActingAs) {
      showNotification(<?php echo json_encode(t('bot_acting_as_disabled')); ?>, 'danger');
      return;
    }
    if (action === 'run' && !isBotMod) {
      showNotification(<?php echo json_encode(t('bot_not_moderator_message')); ?>, 'danger');
      return;
    }
    if (action === 'run' && !hasBetaAccess) {
      showNotification(<?php echo json_encode(t('bot_no_beta_access')); ?>, 'danger');
      return;
    }
    const btn = action === 'stop' ? stopBotBtn : runBotBtn;
    const originalContent = btn.innerHTML;
    // Show immediate feedback that action was initiated
    showNotification(<?php echo json_encode(t('bot_command_sent_beta', [':action' => ':action'])); ?>.replace(':action', action), 'info');
    btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i><span><?php echo t('bot_working'); ?></span>`;
    btn.disabled = true;
    // Set global flag for run operations
    if (action === 'run') {
      botRunOperationInProgress = true;
      currentBotBeingStarted = 'beta';
    }
    // Use setTimeout to avoid blocking the UI
    setTimeout(() => {
      // Use server-backed custom bot setting. Fallback to checkbox if needed.
      const useCustomBot = (typeof serverUseCustom !== 'undefined') ? (serverUseCustom === 1) : (customBotToggle ? customBotToggle.checked : false);
      // Prefer the current checkbox state (immediate UI) over the server-provided value
      let useCustomNow;
      if (typeof customBotToggle !== 'undefined' && customBotToggle) {
        useCustomNow = customBotToggle.checked;
      } else {
        useCustomNow = (typeof serverUseCustom !== 'undefined') ? (serverUseCustom === 1) : false;
      }
      let useSelfNow;
      if (typeof useSelfToggle !== 'undefined' && useSelfToggle) {
        useSelfNow = useSelfToggle.checked ? 1 : 0;
      } else {
        useSelfNow = (typeof serverUseSelf !== 'undefined' && serverUseSelf === 1) ? 1 : 0;
      }
      let loadModuleNow = 0;
      if (typeof customModuleToggle !== 'undefined' && customModuleToggle) {
        loadModuleNow = customModuleToggle.checked ? 1 : 0;
      } else {
        loadModuleNow = (typeof window.serverUseCustomModule !== 'undefined' && window.serverUseCustomModule === 1) ? 1 : 0;
      }
      fetchWithTimeout('/api/bot_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=${encodeURIComponent(action)}&bot=beta&use_custom_bot=${useCustomNow ? 1 : 0}&use_self=${useSelfNow}&load_custom_module=${loadModuleNow}`
      }, 8000) // Reduced from 15000 to 8000
        .then(response => response.json())
        .then(data => {
          console.log('Beta bot action response:', data);
          // Check if token expired and redirect needed
          if (data.redirect) {
            showNotification(<?php echo json_encode(t('bot_session_expired_redirect')); ?>, 'warning');
            setTimeout(() => { window.location.href = data.redirect; }, 1500);
            return;
          }
          if (data.success) {
            // Immediately update UI optimistically
            const expectedRunning = (action === 'run');
            updateUIOptimistically(expectedRunning, 'Beta');
            window.botProcessRunning = expectedRunning;
            // Start applies -load-custom-module; clear pending note after a successful start.
            if (action === 'run' && typeof window.markCustomModuleApplied === 'function') {
              window.markCustomModuleApplied();
            } else {
              updateCustomModuleNote();
            }
            // Show success message from backend
            if (data.message) {
              showNotification(data.message, 'success');
            }
            // Reset button state
            btn.innerHTML = originalContent;
            btn.disabled = false;
            // Start polling to verify the actual state change
            startStatusVerification('beta', expectedRunning, 0);
            // Reset flag on success
            if (action === 'run') {
              botRunOperationInProgress = false;
              currentBotBeingStarted = null;
            }
          } else {
            // Reset flag on failure
            if (action === 'run') {
              botRunOperationInProgress = false;
              currentBotBeingStarted = null;
            }
            showNotification(<?php echo json_encode(t('bot_action_failed_beta', [':action' => ':action', ':message' => ':message'])); ?>.replace(':action', action).replace(':message', data.message), 'danger');
            // Always restore button state
            btn.innerHTML = originalContent;
            btn.disabled = false;
          }
        })
        .catch(error => {
          console.error('Error:', error);
          // Reset flag on error
          if (action === 'run') {
            botRunOperationInProgress = false;
            currentBotBeingStarted = null;
          }
          showNotification(<?php echo json_encode(t('bot_error_processing_request', [':error' => ':error'])); ?>.replace(':error', error), 'danger');
          // Always restore button state
          btn.innerHTML = originalContent;
          btn.disabled = false;
        });
    }, 10); // Small delay to prevent UI blocking
  }
  function handleV6BotAction(action) {
    if (isActingAs) {
      showNotification(<?php echo json_encode(t('bot_acting_as_disabled')); ?>, 'danger');
      return;
    }
    if (action === 'run' && !isBotMod) {
      showNotification(<?php echo json_encode(t('bot_not_moderator_message')); ?>, 'danger');
      return;
    }
    const btn = action === 'stop' ? stopBotBtn : runBotBtn;
    const originalContent = btn.innerHTML;
    showNotification(<?php echo json_encode(t('bot_command_sent_v6', [':action' => ':action'])); ?>.replace(':action', action), 'info');
    btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i><span><?php echo t('bot_working'); ?></span>`;
    btn.disabled = true;
    if (action === 'run') {
      botRunOperationInProgress = true;
      currentBotBeingStarted = 'v6';
    }
    setTimeout(() => {
      let loadModuleNow = 0;
      if (typeof customModuleToggle !== 'undefined' && customModuleToggle) {
        loadModuleNow = customModuleToggle.checked ? 1 : 0;
      } else {
        loadModuleNow = (typeof window.serverUseCustomModule !== 'undefined' && window.serverUseCustomModule === 1) ? 1 : 0;
      }
      fetchWithTimeout('/api/bot_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=${encodeURIComponent(action)}&bot=v6&load_custom_module=${loadModuleNow}`
      }, 8000)
        .then(response => response.json())
        .then(data => {
          console.log('V6 bot action response:', data);
          // Check if token expired and redirect needed
          if (data.redirect) {
            showNotification(<?php echo json_encode(t('bot_session_expired_redirect')); ?>, 'warning');
            setTimeout(() => { window.location.href = data.redirect; }, 1500);
            return;
          }
          if (data.success) {
            const expectedRunning = (action === 'run');
            updateUIOptimistically(expectedRunning, 'V6');
            window.botProcessRunning = expectedRunning;
            if (action === 'run' && typeof window.markCustomModuleApplied === 'function') {
              window.markCustomModuleApplied();
            } else {
              updateCustomModuleNote();
            }
            if (data.message) { showNotification(data.message, 'success'); }
            btn.innerHTML = originalContent;
            btn.disabled = false;
            startStatusVerification('v6', expectedRunning, 0);
            if (action === 'run') { botRunOperationInProgress = false; currentBotBeingStarted = null; }
          } else {
            if (action === 'run') { botRunOperationInProgress = false; currentBotBeingStarted = null; }
            showNotification(<?php echo json_encode(t('bot_action_failed_v6', [':action' => ':action', ':message' => ':message'])); ?>.replace(':action', action).replace(':message', data.message), 'danger');
            btn.innerHTML = originalContent;
            btn.disabled = false;
          }
        })
        .catch(error => {
          console.error('Error:', error);
          if (action === 'run') { botRunOperationInProgress = false; currentBotBeingStarted = null; }
          showNotification(<?php echo json_encode(t('bot_error_processing_request', [':error' => ':error'])); ?>.replace(':error', error), 'danger');
          btn.innerHTML = originalContent;
          btn.disabled = false;
        });
    }, 10);
  }
  function handleKickBotAction(action) {
    if (isActingAs) {
      showNotification(<?php echo json_encode(t('bot_acting_as_disabled')); ?>, 'danger');
      return;
    }
    if (action === 'run' && !window.kickConnected) {
      showNotification(<?php echo json_encode(t('bot_kick_not_connected')); ?>, 'danger');
      return;
    }
    const btn = action === 'stop' ? stopBotBtn : runBotBtn;
    const originalContent = btn.innerHTML;
    showNotification(<?php echo json_encode(t('bot_command_sent_kick', [':action' => ':action'])); ?>.replace(':action', action), 'info');
    btn.innerHTML = `<i class="fas fa-spinner fa-spin"></i><span><?php echo t('bot_working'); ?></span>`;
    btn.disabled = true;
    if (action === 'run') {
      botRunOperationInProgress = true;
      currentBotBeingStarted = 'kick';
    }
    setTimeout(() => {
      fetchWithTimeout('/api/bot_action.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
        body: `action=${encodeURIComponent(action)}&bot=kick`
      }, 8000)
        .then(response => response.json())
        .then(data => {
          if (data.redirect) {
            showNotification(<?php echo json_encode(t('bot_session_expired_redirect')); ?>, 'warning');
            setTimeout(() => { window.location.href = data.redirect; }, 1500);
            return;
          }
          if (data.success) {
            const expectedRunning = (action === 'run');
            updateUIOptimistically(expectedRunning, 'Kick');
            window.botProcessRunning = expectedRunning;
            if (data.message) {
              showNotification(data.message, 'success');
            }
            btn.innerHTML = originalContent;
            btn.disabled = false;
            startStatusVerification('kick', expectedRunning, 0);
            if (action === 'run') {
              botRunOperationInProgress = false;
              currentBotBeingStarted = null;
            }
          } else {
            if (action === 'run') {
              botRunOperationInProgress = false;
              currentBotBeingStarted = null;
            }
            showNotification(<?php echo json_encode(t('bot_action_failed_kick', [':action' => ':action', ':message' => ':message'])); ?>.replace(':action', action).replace(':message', data.message), 'danger');
            btn.innerHTML = originalContent;
            btn.disabled = false;
          }
        })
        .catch(error => {
          if (action === 'run') {
            botRunOperationInProgress = false;
            currentBotBeingStarted = null;
          }
          showNotification(<?php echo json_encode(t('bot_error_processing_request', [':error' => ':error'])); ?>.replace(':error', error), 'danger');
          btn.innerHTML = originalContent;
          btn.disabled = false;
        });
    }, 10);
  }
  // Non-blocking polling function using setInterval instead of recursion
  function startPollingBotStatus(botType, maxAttempts) {
    let currentAttempt = 0;
    let pollInterval;
    // Show initial progress
    showNotification(<?php echo json_encode(t('bot_checking_status_progress', [':bot' => ':bot'])); ?>.replace(':bot', botType), 'info');
    pollInterval = setInterval(() => {
      currentAttempt++;
      // Check if we've exceeded max attempts
      if (currentAttempt > maxAttempts) {
        clearInterval(pollInterval);
        showNotification(<?php echo json_encode(t('bot_status_check_timed_out', [':bot' => ':bot'])); ?>.replace(':bot', botType.charAt(0).toUpperCase() + botType.slice(1)), 'warning');
        // Reset the global flag even on timeout
        if (currentBotBeingStarted === botType) {
          botRunOperationInProgress = false;
          currentBotBeingStarted = null;
        }
        return;
      }
      // Show progress every few attempts to avoid spam
      if (currentAttempt % 4 === 0) {
        showNotification(<?php echo json_encode(t('bot_checking_status_progress_count', [':bot' => ':bot', ':current' => ':current', ':max' => ':max'])); ?>.replace(':bot', botType).replace(':current', currentAttempt).replace(':max', maxAttempts), 'info');
      }
      // Make the status check request
      fetchWithTimeout(`/api/check_bot_status.php?bot=${botType}&_t=${Date.now()}`, {}, 8000)
        .then(async response => {
          const text = await response.text();
          console.log(`Bot status check attempt ${currentAttempt} for ${botType}:`, text);
          try {
            const data = JSON.parse(text);
            console.log('Parsed bot status data:', data);
            // Check if the bot is running - be more lenient with the checks
            if (typeof data.running !== 'undefined') {
              if (data.running && data.pid && parseInt(data.pid) > 0) {
                // Bot is now running with a valid PID - success!
                clearInterval(pollInterval);
                showNotification(<?php echo json_encode(t('bot_now_running_with_pid', [':bot' => ':bot', ':pid' => ':pid'])); ?>.replace(':bot', botType.charAt(0).toUpperCase() + botType.slice(1)).replace(':pid', data.pid), 'success');
                updateBotStatus();
                // Reset the global flag and clean up persistent notifications
                if (currentBotBeingStarted === botType) {
                  botRunOperationInProgress = false;
                  currentBotBeingStarted = null;
                  // Remove any persistent bot operation notifications
                  document.querySelectorAll('.bot-operation-persistent').forEach(n => {
                    if (n.parentNode) n.parentNode.removeChild(n);
                  });
                  // Also remove update notifications for this bot since it's now running
                  if (botType === 'beta') {
                    removeUpdateNotificationsForBot('beta', null);
                  }
                }
                return;
              }
              // If on attempt 5 or later and we have success but no PID, show alternative success
              if (currentAttempt >= 5 && data.message && (data.message.includes('running') || data.message.includes('started'))) {
                clearInterval(pollInterval);
                showNotification(<?php echo json_encode(t('bot_appears_running', [':bot' => ':bot'])); ?>.replace(':bot', botType.charAt(0).toUpperCase() + botType.slice(1)), 'success');
                updateBotStatus();
                // Reset the global flag
                if (currentBotBeingStarted === botType) {
                  botRunOperationInProgress = false;
                  currentBotBeingStarted = null;
                  // Also remove update notifications for this bot since it's now running
                  if (botType === 'beta') {
                    removeUpdateNotificationsForBot('beta', null);
                  }
                }
                return;
              }
            }
            // If not running yet, continue polling (interval will handle the next attempt)
          } catch (e) {
            console.error('Error parsing bot status JSON:', e, 'Raw response:', text);
            // Continue polling on parse error
          }
        })
        .catch(error => {
          console.error('Error fetching bot status:', error);
          // Continue polling on network error
        });
    }, 1000); // Check every 1 second
  }
  // New status verification function that checks if the expected state has been achieved
  function startStatusVerification(botType, expectedRunning, attempt) {
    const maxAttempts = 15; // Check for up to 15 seconds
    const checkInterval = 1000; // Check every second
    if (attempt >= maxAttempts) {
      const verifyAction = expectedRunning ? <?php echo json_encode(t('bot_verb_start')); ?> : <?php echo json_encode(t('bot_verb_stop')); ?>;
      showNotification(<?php echo json_encode(t('bot_status_verification_timed_out', [':bot' => ':bot', ':action' => ':action'])); ?>.replace(':bot', botType).replace(':action', verifyAction), 'warning');
      return;
    }
    // Wait before checking (except for the first attempt)
    const delay = attempt === 0 ? 500 : checkInterval;
    setTimeout(() => {
      updateBotStatus(true) // Silent update to avoid showing duplicate messages
        .then(data => {
          if (data && typeof data.running !== 'undefined') {
            if (data.running === expectedRunning) {
              // State has changed as expected!
              const actionText = expectedRunning ? <?php echo json_encode(t('bot_verb_started')); ?> : <?php echo json_encode(t('bot_verb_stopped')); ?>;
              const statusText = expectedRunning ? <?php echo json_encode(t('bot_word_online')); ?> : <?php echo json_encode(t('bot_word_offline')); ?>;
              showNotification(<?php echo json_encode(t('bot_action_success_status', [':bot' => ':bot', ':action' => ':action', ':status' => ':status'])); ?>.replace(':bot', botType).replace(':action', actionText).replace(':status', statusText), 'success');
              // If bot just started, remove update notifications since the restart has occurred
              if (expectedRunning) {
                const latestVersion = botType.toLowerCase() === 'beta' ? window.latestBetaVersion : botType.toLowerCase() === 'kick' ? window.latestKickVersion : window.latestStableVersion;
                removeUpdateNotificationsForBot(botType.toLowerCase(), latestVersion);
              }
              return; // Stop verification
            } else {
              // State hasn't changed yet, continue checking
              startStatusVerification(botType, expectedRunning, attempt + 1);
            }
          } else {
            // Error checking status, continue trying
            startStatusVerification(botType, expectedRunning, attempt + 1);
          }
        })
        .catch(error => {
          console.error('Error during status verification:', error);
          // Continue trying on error
          startStatusVerification(botType, expectedRunning, attempt + 1);
        });
    }, delay);
  }
  // Map notification types to sp-alert variant classes
  function notifClass(type) {
    const map = { success: 'sp-alert-success', danger: 'sp-alert-danger', warning: 'sp-alert-warning', info: 'sp-alert-info', update: 'sp-alert-warning' };
    return map[type] || 'sp-alert-info';
  }
  // Get or create the fixed toast container (top-right, never affects page layout)
  function getToastContainer() {
    let c = document.getElementById('sp-toast-container');
    if (!c) {
      c = document.createElement('div');
      c.id = 'sp-toast-container';
      c.style.cssText = [
        'position:fixed',
        'top:1.25rem',
        'right:1.25rem',
        'z-index:9999',
        'display:flex',
        'flex-direction:column',
        'gap:0.5rem',
        'max-width:420px',
        'width:calc(100% - 2.5rem)',
        'pointer-events:none',
      ].join(';');
      document.body.appendChild(c);
    }
    return c;
  }
  // Language-independent marker substrings used for notification de-duplication.
  // Each marker is guaranteed to appear verbatim inside the corresponding translated
  // message in every language, so the .includes() heuristics keep working when localized.
  const NOTIF_MARKERS = {
    commandSent: <?php echo json_encode(t('bot_marker_command_sent')); ?>,
    checking: <?php echo json_encode(t('bot_marker_checking')); ?>,
    isNowRunning: <?php echo json_encode(t('bot_marker_now_running')); ?>,
    statusCheckTimedOut: <?php echo json_encode(t('bot_marker_status_check_timed_out')); ?>,
    startingUp: <?php echo json_encode(t('bot_marker_starting_up')); ?>,
    cannotSwitch: <?php echo json_encode(t('bot_marker_cannot_switch')); ?>,
    versionAvailable: <?php echo json_encode(t('bot_marker_version_available')); ?>,
    codeUpdated: <?php echo json_encode(t('bot_marker_code_updated')); ?>,
    updateAvailable: <?php echo json_encode(t('bot_marker_update_available')); ?>,
    betaCodeUpdated: <?php echo json_encode(t('bot_marker_beta_code_updated')); ?>,
    restartToApply: <?php echo json_encode(t('bot_marker_restart_to_apply')); ?>,
    botWord: <?php echo json_encode(t('bot_marker_bot_word')); ?>
  };
  // Function to show notifications
  function showNotification(message, type) {
    const dismissLabel = <?php echo json_encode(t('bot_dismiss')); ?>;
    // Remove existing notifications with the same message and type
    document.querySelectorAll(`.sp-notif.sp-notif-${type}`).forEach(n => {
      // Skip removing update notifications here; they are persistent and handled separately
      if (type === 'update' || n.classList.contains('bot-operation-persistent')) return;
      if (n.textContent.trim() === message.trim()) n.remove();
    });
    // Remove previous status checking notifications when showing new ones
    if (message.includes(NOTIF_MARKERS.commandSent) || message.includes(NOTIF_MARKERS.checking) || message.includes(NOTIF_MARKERS.isNowRunning)) {
      document.querySelectorAll('.sp-notif.sp-notif-info').forEach(n => {
        if (n.classList.contains('bot-operation-persistent') || n.querySelector('.fas.fa-exclamation-triangle')) return;
        if (n.textContent.includes(NOTIF_MARKERS.commandSent) || n.textContent.includes(NOTIF_MARKERS.checking) || n.textContent.includes(NOTIF_MARKERS.statusCheckTimedOut)) {
          n.remove();
        }
      });
    }
    // Create notification element
    const notification = document.createElement('div');
    notification.className = `sp-alert ${notifClass(type)} sp-notif sp-notif-${type}`;
    notification.style.cssText = 'display:flex; align-items:flex-start; gap:0.5rem; pointer-events:auto; box-shadow:0 4px 14px rgba(0,0,0,0.3); margin:0;';
    // Add special handling for bot run operations in progress
    const isPersistentBotOperation = message.includes(NOTIF_MARKERS.startingUp) || message.includes(NOTIF_MARKERS.cannotSwitch);
    // Add special handling for update notifications
    const isUpdateNotification = type === 'update' || message.includes(NOTIF_MARKERS.versionAvailable);
    // If this is an update notification, avoid creating duplicate persistent update notices
    if (isUpdateNotification) {
      try {
        if (window._seenUpdateNotifications && window._seenUpdateNotifications.has(message.trim())) return;
        const existing = Array.from(document.querySelectorAll('.bot-operation-persistent'))
          .find(n => n.textContent && n.textContent.trim() === message.trim());
        if (existing) {
          try { window._seenUpdateNotifications.add(message.trim()); } catch(e) {}
          return;
        }
      } catch (e) {
        console.error('Error while checking for existing update notifications:', e);
      }
    }
    if (isPersistentBotOperation || isUpdateNotification) {
      notification.classList.add('bot-operation-persistent');
      if (isUpdateNotification) {
        notification.innerHTML = `<i class="fas fa-exclamation-triangle"></i> ${message}`;
      } else {
        notification.innerHTML = `<button class="sp-notif-close" aria-label="${dismissLabel}">&times;</button><i class="fas fa-exclamation-triangle"></i> ${message}`;
        notification.querySelector('.sp-notif-close').addEventListener('click', () => notification.remove());
      }
    } else {
      notification.innerHTML = `<button class="sp-notif-close" aria-label="${dismissLabel}">&times;</button> ${message}`;
      notification.querySelector('.sp-notif-close').addEventListener('click', () => notification.remove());
    }
    // Append to fixed overlay - never touches page layout
    getToastContainer().appendChild(notification);
    // If this was an update notification, remember we've shown it this session
    if (isUpdateNotification) {
      try { window._seenUpdateNotifications.add(message.trim()); } catch(e) {}
    }
    // Auto-remove after time (except for persistent bot operation messages and update notifications)
    if (!isPersistentBotOperation && !isUpdateNotification) {
      const autoRemoveTime = type === 'info' ? 3000 : 5000;
      setTimeout(() => { if (notification.parentNode) notification.remove(); }, autoRemoveTime);
    }
  }
  setInterval(function() {
    var webIcon = document.getElementById('web1Service');
    var webStatusElem = document.getElementById('web1-service-status');
    if (webIcon) { webIcon.className = 'fas fa-heartbeat fa-2x beating'; webIcon.style.color = 'var(--green)'; }
    if (webStatusElem) {
      webStatusElem.textContent = '';
      webStatusElem.style.color = 'var(--text-muted)';
    }
  }, 10000); // Increased from 2000ms to 10000ms (10 seconds)
  function getCookie(name) {
    const value = `; ${document.cookie}`;
    const parts = value.split(`; ${name}=`);
    if (parts.length === 2) return parts.pop().split(';').shift();
    return null;
  }
  // Function to update UI optimistically (immediately) when an action succeeds
  function updateUIOptimistically(expectedRunning, botType) {
    const statusText = expectedRunning ? <?php echo json_encode(t('bot_online')); ?> : <?php echo json_encode(t('bot_offline')); ?>;
    const statusClass = expectedRunning ? 'success' : 'danger';
    // Update the heartbeat icon
    const heartIconContainer = document.getElementById('botStatusIcon');
    if (heartIconContainer) {
      if (expectedRunning) {
        heartIconContainer.innerHTML = '<i class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i>';
      } else {
        heartIconContainer.innerHTML = '<i class="fas fa-heart-broken fa-2x" style="color:var(--red);"></i>';
      }
    }
    // Update status text
    const statusTextEl = document.getElementById('bot-status-text');
    if (statusTextEl) {
      statusTextEl.textContent = statusText;
      statusTextEl.style.color = expectedRunning ? 'var(--green)' : 'var(--red)';
    }
    // Update PID display if technical mode is enabled
    if (isTechnical) {
      const pidDisplay = document.getElementById('bot-pid-display');
      const pidValue = document.getElementById('bot-pid-value');
      if (pidDisplay && pidValue) {
        if (expectedRunning) {
          pidDisplay.style.display = '';
          pidValue.textContent = '--'; // Will be updated by status verification
        } else {
          pidDisplay.style.display = 'none';
        }
      }
    }
    // Update buttons
    const buttonContainer = document.getElementById('bot-controls-container');
    if (buttonContainer) {
      if (expectedRunning) {
        // Show Stop button
        buttonContainer.innerHTML = `
          <button id="stop-bot-btn" class="sp-btn sp-btn-danger" ${isActingAs ? 'disabled' : ''}>
            <i class="fas fa-stop"></i>
            <span><?php echo addslashes(t('bot_stop')); ?></span>
          </button>
        `;
      } else {
        // Show Run button
        buttonContainer.innerHTML = `
          <button id="run-bot-btn" class="sp-btn sp-btn-success" ${((selectedBot === 'kick' ? !window.kickConnected : !isBotMod) || (selectedBot === 'beta' && !hasBetaAccess) || (v6BlocksRun && (selectedBot === 'stable' || selectedBot === 'beta')) || isActingAs) ? 'disabled' : ''}>
            <i class="fas fa-play"></i>
            <span><?php echo addslashes(t('bot_run')); ?></span>
          </button>
        `;
      }
      // Re-attach event listeners
      attachBotButtonListeners();
    }
    // Show a small indicator that we're verifying the status
    if (expectedRunning) {
      showNotification(<?php echo json_encode(t('bot_started_verifying', [':bot' => ':bot'])); ?>.replace(':bot', botType), 'info');
    } else {
      showNotification(<?php echo json_encode(t('bot_stopped_verifying', [':bot' => ':bot'])); ?>.replace(':bot', botType), 'info');
    }
  }
  // Function to check for latest version updates
  function checkForUpdates() {
    return fetchWithTimeout('https://api.botofthespecter.com/versions', {}, 5000)
      .then(response => {
        // attempt to parse JSON; if parsing fails it will be handled by catch below
        return response.json();
      })
      .then(data => {
        if (data.stable_version && data.stable_version !== latestStableVersion) {
          console.log('Stable version updated from', latestStableVersion, 'to', data.stable_version);
          // Update the global variable
          window.latestStableVersion = data.stable_version;
        }
        if (data.beta_version && data.beta_version !== latestBetaVersion) {
          console.log('Beta version updated from', latestBetaVersion, 'to', data.beta_version);
          // Update the global variable
          window.latestBetaVersion = data.beta_version;
        }
        if (data.v6_version && data.v6_version !== latestV6Version) {
          console.log('V6 version updated from', latestV6Version, 'to', data.v6_version);
          // Update the global variable
          window.latestV6Version = data.v6_version;
        }
        if (data.kick_bot) {
          window.latestKickVersion = data.kick_bot;
        }
        applyLatestVersionLabels();
        return data;
      })
      .catch(error => {
        // Use debug-level logging so transient network/CORS failures don't spam the console as errors
        console.debug('Update check skipped or failed (non-fatal):', error && error.message ? error.message : error);
        return null;
      });
  }
  // Function to remove update notifications
  function removeUpdateNotifications() {
    // Remove all update notifications
    document.querySelectorAll('.bot-operation-persistent').forEach(notification => {
      if (notification.textContent.includes(NOTIF_MARKERS.versionAvailable) || notification.textContent.includes(NOTIF_MARKERS.updateAvailable) || notification.textContent.includes(NOTIF_MARKERS.codeUpdated)) {
        notification.parentNode.removeChild(notification);
      }
    });
    // Clear the seen updates cache so new notifications can be shown later if needed
    try { window._seenUpdateNotifications.clear(); } catch(e) { /* ignore */ }
  }
  // Remove beta code update notification specifically
  function removeBetaCodeUpdateNotification() {
    const selector = '.bot-operation-persistent';
    document.querySelectorAll(selector).forEach(notification => {
      const text = (notification.textContent || '');
      if (text.includes(NOTIF_MARKERS.betaCodeUpdated) || text.includes(NOTIF_MARKERS.restartToApply)) {
        if (notification.parentNode) notification.parentNode.removeChild(notification);
      }
    });
    // Also remove from the seen cache
    try {
      if (window._seenUpdateNotifications && window._seenUpdateNotifications.size) {
        const toRemove = [];
        window._seenUpdateNotifications.forEach(msg => {
          if (msg.includes(NOTIF_MARKERS.betaCodeUpdated) || msg.includes(NOTIF_MARKERS.restartToApply)) {
            toRemove.push(msg);
          }
        });
        toRemove.forEach(m => { try { window._seenUpdateNotifications.delete(m); } catch(e){} });
      }
    } catch(e) { /* ignore */ }
  }
  // Remove update notifications for a specific bot type (stable/beta) or globally
  function removeUpdateNotificationsForBot(botType, latestVersion) {
    const selector = '.bot-operation-persistent';
    const botWordLower = NOTIF_MARKERS.botWord.toLowerCase();
    document.querySelectorAll(selector).forEach(notification => {
      const text = (notification.textContent || '').toLowerCase();
      if (text.includes(NOTIF_MARKERS.versionAvailable.toLowerCase()) || text.includes(NOTIF_MARKERS.updateAvailable.toLowerCase()) || text.includes(NOTIF_MARKERS.codeUpdated.toLowerCase()) || (botType && text.includes(botType + ' ' + botWordLower))) {
        // If latestVersion provided, try to match it too (safe substring match)
        if (!latestVersion || text.includes(String(latestVersion).toLowerCase())) {
          if (notification.parentNode) notification.parentNode.removeChild(notification);
        }
      }
    });
    // Remove any matching entries from the seen cache
    try {
      if (window._seenUpdateNotifications && window._seenUpdateNotifications.size) {
        const toRemove = [];
        window._seenUpdateNotifications.forEach(msg => {
          const lower = (msg || '').toLowerCase();
          if (lower.includes(NOTIF_MARKERS.versionAvailable.toLowerCase()) || lower.includes(NOTIF_MARKERS.codeUpdated.toLowerCase()) || (botType && lower.includes(botType + ' ' + botWordLower)) || (latestVersion && lower.includes(String(latestVersion).toLowerCase()))) {
            toRemove.push(msg);
          }
        });
        toRemove.forEach(m => { try { window._seenUpdateNotifications.delete(m); } catch(e){} });
      }
    } catch(e) { /* ignore */ }
  }
  // Clear status/meta skeleton hosts after first status poll settles
  function setBotStatusBusy(busy) {
    const region = document.getElementById('bot-status-region');
    const meta = document.getElementById('bot-version-meta');
    if (region) {
      if (busy) region.setAttribute('aria-busy', 'true');
      else region.removeAttribute('aria-busy');
    }
    if (meta) {
      if (busy) meta.setAttribute('aria-busy', 'true');
      else meta.removeAttribute('aria-busy');
    }
  }
  // Function to update bot status
  function updateBotStatus(silentUpdate = false) {
    const txtUnknown = <?php echo json_encode(t('bot_value_unknown')); ?>;
    const txtNever = <?php echo json_encode(t('bot_value_never')); ?>;
    const txtOffline = <?php echo json_encode(t('bot_value_offline')); ?>;
    const txtErrorLoading = <?php echo json_encode(t('bot_value_error_loading')); ?>;
    const urlParams = new URLSearchParams(window.location.search);
    let selectedBot = urlParams.get('bot');
    if (!selectedBot) { selectedBot = getCookie('selectedBot'); }
    if (!selectedBot) { selectedBot = serverSelectedBot; }
    if (!selectedBot) { selectedBot = 'stable'; }
    // Check for version updates first
    return checkForUpdates().then(() => {
      return fetchWithTimeout(`/api/check_bot_status.php?bot=${selectedBot}&_t=${Date.now()}`, {}, 8000) // 8 second timeout
      .then(async response => {
        const text = await response.text();
        try {
          const data = JSON.parse(text);
          console.log('updateBotStatus parsed data:', data);
          if (data.running !== undefined) {
            console.log('Bot status data received:', {
              bot: data.bot,
              running: data.running,
              version: data.version,
              lastModified: data.lastModified,
              lastRun: data.lastRun,
              customModuleAvailable: data.customModuleAvailable
            });
            // Surface whether operator-deployed {channel}.py exists (beta/v6 toggle)
            window.customModuleAvailable = data.customModuleAvailable === true;
            window.botProcessRunning = data.running === true;
            try { updateCustomModuleToggleVisibility(); } catch (e) { /* ignore if not defined yet */ }
            // Check for version updates and code-on-disk newer than last run
            const latestVersion = selectedBot === 'beta' ? window.latestBetaVersion : selectedBot === 'v6' ? window.latestV6Version : selectedBot === 'kick' ? window.latestKickVersion : window.latestStableVersion;
            // Normalize versions to compare (strip whitespace / leading 'v')
            function normalizeVersion(v) {
              if (!v && v !== 0) return '';
              return String(v).trim().replace(/^v/i, '').toLowerCase();
            }
            // True only when current is strictly older than latest (never treat 6.0.0 as outdated vs 5.8)
            function isVersionOlder(current, latest) {
              const parse = (v) => normalizeVersion(v).split('.').filter(Boolean).map((n) => {
                const x = parseInt(n, 10);
                return Number.isFinite(x) ? x : 0;
              });
              const a = parse(current);
              const b = parse(latest);
              const len = Math.max(a.length, b.length);
              for (let i = 0; i < len; i++) {
                const x = a[i] || 0;
                const y = b[i] || 0;
                if (x < y) return true;
                if (x > y) return false;
              }
              return false;
            }
            const normalizedLatest = normalizeVersion(latestVersion);
            const normalizedRunning = normalizeVersion(data.version);
            let hasUpdate = false;
            let isCodeUpdate = false;
            // Prefer server-computed flags + raw mtimes (locale-safe); fall back to ago strings
            const codeUpdateFromApi = data.codeUpdateAvailable === true
              || (data.scriptMtime && data.lastRunMtime && Number(data.scriptMtime) > Number(data.lastRunMtime));
            const neverLabel = txtNever;
            const codeUpdateFromAgo = !!(
              data.lastModified && data.lastRun
              && data.lastRun !== 'Never' && data.lastRun !== neverLabel
              && data.lastModified !== 'Unknown' && data.lastModified !== txtUnknown
              && parseAgoToSeconds(data.lastModified) < parseAgoToSeconds(data.lastRun)
            );
            const codeUpdate = codeUpdateFromApi || codeUpdateFromAgo;
            // Trust API versionOutdated when present; never use bare inequality (6.0.0 !== 5.8 is not an update)
            let versionOutdated = data.versionOutdated === true;
            if (data.versionOutdated !== true && data.versionOutdated !== false
                && data.version && latestVersion && latestVersion !== 'N/A') {
              versionOutdated = isVersionOlder(data.version, latestVersion);
            }
            if (versionOutdated && selectedBot === 'v6') {
              showNotification(<?php echo json_encode(t('bot_v6_update_pending_auto')); ?>, 'info');
              hasUpdate = true;
            } else if (versionOutdated) {
              showNotification(<?php echo json_encode(t('bot_new_version_available', [':bot' => ':bot', ':current' => ':current', ':latest' => ':latest'])); ?>.replace(':bot', selectedBot).replace(':current', data.version || '?').replace(':latest', latestVersion), 'update');
              hasUpdate = true;
            } else if (codeUpdate && data.running && selectedBot === 'v6') {
              showNotification(<?php echo json_encode(t('bot_v6_update_pending_auto')); ?>, 'info');
              hasUpdate = true;
              isCodeUpdate = true;
            } else if (codeUpdate && data.running) {
              // Script on bot host is newer than last start — restart to pick up code
              showNotification(
                selectedBot === 'beta'
                  ? <?php echo json_encode(t('bot_beta_code_updated_notice')); ?>
                  : <?php echo json_encode(t('bot_code_update_available')); ?>,
                'update'
              );
              hasUpdate = true;
              isCodeUpdate = true;
            } else if (codeUpdate && !data.running) {
              // Offline but code is newer than last run — show badge only (no spammy toast)
              hasUpdate = true;
              isCodeUpdate = true;
            }
            if (hasUpdate) {
              // Show update indicator in version card
              const updateIndicator = document.getElementById('version-update-indicator');
              if (updateIndicator) {
                const tag = updateIndicator.querySelector('.sp-badge, .tag');
                if (tag) {
                  tag.textContent = selectedBot === 'v6'
                    ? <?php echo json_encode(t('bot_v6_update_pending_badge')); ?>
                    : isCodeUpdate
                    ? <?php echo json_encode(t('bot_code_update_available')); ?>
                    : <?php echo json_encode(t('bot_update_available')); ?>;
                }
                updateIndicator.style.display = 'block';
              }
            } else {
              // Hide update indicator if no updates
              const updateIndicator = document.getElementById('version-update-indicator');
              if (updateIndicator) {
                updateIndicator.style.display = 'none';
              }
              // Remove update notifications for this bot now that running version matches latest
              removeUpdateNotificationsForBot(selectedBot, latestVersion);
              // Also specifically remove beta code update notifications
              if (selectedBot === 'beta') {
                removeBetaCodeUpdateNotification();
              }
            }
            // v6 shares one host, so a join or leave takes a few seconds to settle
            const v6Transition = selectedBot === 'v6' && !data.running && (data.v6Status === 'joining' || data.v6Status === 'leaving') ? data.v6Status : '';
            const statusText = v6Transition === 'joining' ? <?php echo json_encode(t('bot_v6_status_joining')); ?>
              : v6Transition === 'leaving' ? <?php echo json_encode(t('bot_v6_status_leaving')); ?>
              : data.running ? <?php echo json_encode(t('bot_online')); ?> : <?php echo json_encode(t('bot_offline')); ?>;
            const statusClass = data.running ? 'success' : 'danger';
            // Update status text
            const statusTextElement = document.getElementById('bot-status-text');
            if (statusTextElement) {
              statusTextElement.textContent = statusText;
              statusTextElement.style.color = v6Transition ? 'var(--amber)' : (data.running ? 'var(--green)' : 'var(--red)');
            }
            if (v6Transition) {
              clearTimeout(window.v6SettleTimer);
              window.v6SettleTimer = setTimeout(() => updateBotStatus(true), 5000);
            }
            // Update heart icon
            const heartIconContainer = document.getElementById('botStatusIcon');
            if (heartIconContainer) {
              if (v6Transition) {
                heartIconContainer.innerHTML = '<i class="fas fa-spinner fa-spin fa-2x" style="color:var(--amber);"></i>';
              } else if (data.running) {
                heartIconContainer.innerHTML = '<i class="fas fa-heartbeat fa-2x beating" style="color:var(--green);"></i>';
              } else {
                heartIconContainer.innerHTML = '<i class="fas fa-heart-broken fa-2x" style="color:var(--red);"></i>';
              }
            }
            // Update buttons based on status
            const buttonContainer = document.getElementById('bot-controls-container');
            if (buttonContainer) {
              if (data.running) {
                // Show Stop button
                buttonContainer.innerHTML = `
                  <button id="stop-bot-btn" class="sp-btn sp-btn-danger" ${isActingAs ? 'disabled' : ''}>
                    <i class="fas fa-stop"></i>
                    <span><?php echo addslashes(t('bot_stop')); ?></span>
                  </button>
                `;
              } else {
                // Show Run button
                buttonContainer.innerHTML = `
                  <button id="run-bot-btn" class="sp-btn sp-btn-success" ${((selectedBot === 'kick' ? !window.kickConnected : !isBotMod) || (selectedBot === 'beta' && !hasBetaAccess) || (v6BlocksRun && (selectedBot === 'stable' || selectedBot === 'beta')) || isActingAs) ? 'disabled' : ''}>
                    <i class="fas fa-play"></i>
                    <span><?php echo addslashes(t('bot_run')); ?></span>
                  </button>
                `;
              }
              // Re-attach event listeners
              attachBotButtonListeners();
            }
            // Update PID display if technical mode is enabled
            if (isTechnical) {
              const pidDisplay = document.getElementById('bot-pid-display');
              const pidValue = document.getElementById('bot-pid-value');
              if (pidDisplay && pidValue) {
                if (data.running && data.pid) {
                  pidDisplay.style.display = '';
                  pidValue.textContent = data.pid;
                } else {
                  pidDisplay.style.display = 'none';
                }
              }
            }
            // Update version info card
            const lastUpdatedElement = document.getElementById('last-updated');
            const lastRunElement = document.getElementById('last-run');
            const runningVersionElement = document.getElementById('running-version');
            if (lastUpdatedElement) {
              lastUpdatedElement.textContent = data.lastModified || txtUnknown;
              console.log('Updated last-updated to:', data.lastModified || txtUnknown);
            }
            if (lastRunElement) {
              lastRunElement.textContent = data.lastRun || txtNever;
              console.log('Updated last-run to:', data.lastRun || txtNever);
            }
            if (runningVersionElement) {
              let displayedVersion;
              if (data.running) {
                // If the bot is running, show the version it is running (prefer lastRunVersion)
                displayedVersion = data.lastRunVersion || data.version || txtOffline;
              } else {
                // If the bot is not running, show Offline in the left panel
                displayedVersion = txtOffline;
              }
              runningVersionElement.textContent = displayedVersion;
              console.log('Updated running-version to:', displayedVersion);
            }
            // Update the header version for stable controls to use the authoritative lastRunVersion
            const headerVersionEl = document.getElementById('bot-controls-version');
            if (headerVersionEl && selectedBot === 'stable') {
              const headerVersionText = data.lastRunVersion || data.version || (window.latestStableVersion || '');
              headerVersionEl.textContent = headerVersionText ? `(v${headerVersionText})` : '';
            }
            // Update technical info if available
            const latencyElement = document.getElementById(`${selectedBot}-service-latency`);
            const lastCheckElement = document.getElementById(`${selectedBot}-service-lastcheck`);
            if (latencyElement && lastCheckElement) {
              latencyElement.textContent = `${data.latency || '--'}ms`;
              lastCheckElement.textContent = data.lastRun || '--';
            }
            setBotStatusBusy(false);
            return data; // Return the data for status verification
          } else {
            console.error('Bot status API returned invalid data:', data);
            // Set fallback values if API fails
            const lastUpdatedElement = document.getElementById('last-updated');
            const lastRunElement = document.getElementById('last-run');
            const runningVersionElement = document.getElementById('running-version');
            if (lastUpdatedElement) {
              lastUpdatedElement.textContent = txtErrorLoading;
            }
            if (lastRunElement) {
              lastRunElement.textContent = txtErrorLoading;
            }
            if (runningVersionElement) {
              const fallbackVersion = selectedBot === 'beta' ? (serverBetaVersion || window.latestBetaVersion) : selectedBot === 'v6' ? (serverV6Version || window.latestV6Version) : selectedBot === 'kick' ? (window.latestKickVersion || '') : (serverStableVersion || window.latestStableVersion);
              runningVersionElement.textContent = fallbackVersion;
            }
            setBotStatusBusy(false);
            return null;
          }
        } catch (e) {
          console.error('Error parsing bot status JSON:', e);
          // Set fallback values if JSON parsing fails
          const lastUpdatedElement = document.getElementById('last-updated');
          const lastRunElement = document.getElementById('last-run');
          const runningVersionElement = document.getElementById('running-version');
          if (lastUpdatedElement) {
            lastUpdatedElement.textContent = txtErrorLoading;
          }
          if (lastRunElement) {
            lastRunElement.textContent = txtErrorLoading;
          }
          if (runningVersionElement) {
            const fallbackVersion = selectedBot === 'beta' ? (serverBetaVersion || window.latestBetaVersion) : selectedBot === 'v6' ? (serverV6Version || window.latestV6Version) : selectedBot === 'kick' ? (window.latestKickVersion || '') : (serverStableVersion || window.latestStableVersion);
            runningVersionElement.textContent = fallbackVersion;
          }
          setBotStatusBusy(false);
          return null;
        }
      })
      .catch(error => {
        console.error('Error fetching bot status:', error);
        // Only show user-facing error notification if not a silent update or if it's a critical issue
        if (!silentUpdate && error && error.message && error.message.includes('timeout')) {
          console.warn('Bot status check timed out - retrying with fallback values');
        }
        // Set fallback values if fetch fails
        const lastUpdatedElement = document.getElementById('last-updated');
        const lastRunElement = document.getElementById('last-run');
        const runningVersionElement = document.getElementById('running-version');
        if (lastUpdatedElement) {
          lastUpdatedElement.textContent = txtErrorLoading;
        }
        if (lastRunElement) {
          lastRunElement.textContent = txtErrorLoading;
        }
        if (runningVersionElement) {
          const fallbackVersion = selectedBot === 'beta' ? (serverBetaVersion || window.latestBetaVersion) : selectedBot === 'v6' ? (serverV6Version || window.latestV6Version) : selectedBot === 'kick' ? (window.latestKickVersion || '') : (serverStableVersion || window.latestStableVersion);
          runningVersionElement.textContent = fallbackVersion;
        }
        setBotStatusBusy(false);
        return null;
      });
    });  }
  // Function to update API limits from api_limits.php
  function updateApiLimits() {
    fetchWithTimeout('/api/api_limits.php', {}, 8000)
      .then(response => response.json())
      .then(data => {
        // Shazam
        if (document.getElementById('shazam-count')) {
          document.getElementById('shazam-count').textContent = data.shazam.requests_remaining;
          document.getElementById('shazam-progress').value = data.shazam.requests_remaining;
          document.getElementById('shazam-progress').max = data.shazam.requests_limit;
          document.getElementById('shazam-updated').textContent = timeAgo(data.shazam.last_updated);
        }
        // Exchange Rate
        if (document.getElementById('exchange-count')) {
          document.getElementById('exchange-count').textContent = data.exchangerate.requests_remaining;
          document.getElementById('exchange-progress').value = data.exchangerate.requests_remaining;
          document.getElementById('exchange-progress').max = data.exchangerate.requests_limit;
          document.getElementById('exchange-updated').textContent = timeAgo(data.exchangerate.last_updated);
        }
        // Weather
        if (document.getElementById('weather-count')) {
          document.getElementById('weather-count').textContent = data.weather.requests_remaining || '--';
          document.getElementById('weather-progress').value = data.weather.requests_remaining || 0;
          document.getElementById('weather-progress').max = data.weather.requests_limit;
          let weatherUpdated = data.weather.last_updated;
          if (weatherUpdated) {
            try {
              const parsedDate = new Date(weatherUpdated);
              if (!isNaN(parsedDate.getTime())) {
                const timeAgoText = timeAgo(weatherUpdated);
                document.getElementById('weather-updated').textContent = timeAgoText;
              } else {
                console.warn('Invalid weather timestamp:', weatherUpdated);
                document.getElementById('weather-updated').textContent = '--';
              }
            } catch (error) {
              console.error('Error parsing weather timestamp:', error, weatherUpdated);
              document.getElementById('weather-updated').textContent = '--';
            }
          } else {
            console.warn('No weather timestamp provided');
            document.getElementById('weather-updated').textContent = '--';
          }
        }
      })
      .catch(() => {
        // fallback: show dashes if error
        if (document.getElementById('shazam-count')) document.getElementById('shazam-count').textContent = '--';
        if (document.getElementById('exchange-count')) document.getElementById('exchange-count').textContent = '--';
        if (document.getElementById('weather-count')) document.getElementById('weather-count').textContent = '--';
      });
  }
  // Inject translations for "ago" time units
  const agoTranslations = {
    seconds: <?php echo json_encode(t('time_seconds_ago', [':count' => ':count'])); ?>,
    minutes: <?php echo json_encode(t('time_minutes_ago', [':count' => ':count'])); ?>,
    hours: <?php echo json_encode(t('time_hours_ago', [':count' => ':count'])); ?>,
    days: <?php echo json_encode(t('time_days_ago', [':count' => ':count'])); ?>
  };
  // Helper: parse "X unit ago" to seconds
  function parseAgoToSeconds(agoString) {
    if (!agoString || agoString === 'Never' || agoString === 'Unknown') return Infinity;
    const match = agoString.match(/(\d+)\s*(second|minute|hour|day)s?\s+ago/i);
    if (!match) return Infinity;
    const num = parseInt(match[1]);
    const unit = match[2].toLowerCase();
    switch (unit) {
      case 'second': return num;
      case 'minute': return num * 60;
      case 'hour': return num * 3600;
      case 'day': return num * 86400;
      default: return Infinity;
    }
  }
  // Helper: convert ISO date to "time ago"
  function timeAgo(isoDate) {
    if (!isoDate) return '--';
    const now = new Date();
    let then;
    if (typeof isoDate === 'number' || /^\d+$/.test(isoDate)) {
      // Handle Unix timestamp (seconds or ms)
      then = new Date((isoDate.toString().length > 10 ? Number(isoDate) : Number(isoDate) * 1000));
    } else {
      // Handle MySQL datetime string by replacing space with 'T'
      let safeDate = isoDate.replace(' ', 'T');
      then = new Date(safeDate);
    }
    // Check if the date is valid
    if (isNaN(then.getTime())) {
      return '--';
    }
    // Special handling for same-day weather timestamps with timezone issues
    const nowDate = now.toDateString();
    const thenDate = then.toDateString();
    let diff;
    // Check if we have a timezone offset issue (around 10 hours difference)
    const rawDiff = Math.floor((now - then) / 1000);
    const hoursDiff = Math.abs(rawDiff) / 3600;
    if (hoursDiff >= 9 && hoursDiff <= 11 && nowDate === thenDate) {
      // Likely a timezone issue - calculate based on just the time components
      const nowHours = now.getHours();
      const nowMinutes = now.getMinutes();
      const thenHours = then.getHours();
      const thenMinutes = then.getMinutes();
      // Convert both to minutes since midnight
      const nowTotalMinutes = nowHours * 60 + nowMinutes;
      const thenTotalMinutes = thenHours * 60 + thenMinutes;
      // Calculate difference in seconds
      diff = (nowTotalMinutes - thenTotalMinutes) * 60;
      // If negative, it means the timestamp is later in the day
      if (diff < 0) {
        diff = Math.abs(diff);
      }
    } else {
      // Normal calculation
      diff = Math.floor((now - then) / 1000);
    }
    // Check if diff is NaN
    if (isNaN(diff)) {
      return '--';
    }
    // If negative but small (< 5 minutes), treat as "just now"
    // If larger negative (timezone issues), try to handle gracefully
    if (diff < 0) {
      if (diff > -300) { // Less than 5 minutes in the future
        diff = 0;
      } else if (diff > -43200) { // Less than 12 hours in the future (timezone issue)
        diff = Math.abs(diff); // Convert to positive for display
      } else {
        return '--';
      }
    }
    if (diff < 60) {
      return agoTranslations.seconds.replace(':count', diff);
    }
    if (diff < 3600) {
      return agoTranslations.minutes.replace(':count', Math.floor(diff/60));
    }
    if (diff < 86400) {
      return agoTranslations.hours.replace(':count', Math.floor(diff/3600));
    }
    return agoTranslations.days.replace(':count', Math.floor(diff/86400));
  }
  // Function to update service status from api_status.php
  function updateServiceStatus() {
    const webIcon = document.getElementById('web1Service');
    const webStatusElem = document.getElementById('web1-service-status');
    const webLatencyElem = document.getElementById('web1-service-latency');
    const webLastCheckElem = document.getElementById('web1-service-lastcheck');
    if (webIcon) { webIcon.className = 'fas fa-heartbeat fa-2x beating'; webIcon.style.color = 'var(--green)'; }
    if (webStatusElem) {
      webStatusElem.textContent = '';
      webStatusElem.style.color = 'var(--text-muted)';
    }
    // All other services (excluding web1Service)
    const services = [
      { id: 'apiService',           api: 'api',                   statusId: 'api-service-status',     latencyId: 'api-service-latency',     lastCheckId: 'api-service-lastcheck' },
      { id: 'databaseService',      api: 'database',              statusId: 'db-service-status',      latencyId: 'db-service-latency',      lastCheckId: 'db-service-lastcheck' },
      { id: 'notificationService',  api: 'websocket',             statusId: 'notif-service-status',   latencyId: 'notif-service-latency',   lastCheckId: 'notif-service-lastcheck' },
      { id: 'botsService',          api: 'bots',                  statusId: 'bots-service-status',    latencyId: 'bots-service-latency',    lastCheckId: 'bots-service-lastcheck' },
      { id: 'discordService',       api: 'discordbot',            statusId: 'discord-service-status', latencyId: 'discord-service-latency', lastCheckId: 'discord-service-lastcheck', pidId: 'discord-service-pid' },
      { id: 'auEast1Service',       api: 'streamingService',      statusId: 'auEast1-service-status', latencyId: 'auEast1-service-latency', lastCheckId: 'auEast1-service-lastcheck' },
      { id: 'usWest1Service',       api: 'streamingServiceWest',  statusId: 'usWest1-service-status', latencyId: 'usWest1-service-latency', lastCheckId: 'usWest1-service-lastcheck' },
      { id: 'usEast1Service',       api: 'streamingServiceEast',  statusId: 'usEast1-service-status', latencyId: 'usEast1-service-latency', lastCheckId: 'usEast1-service-lastcheck' }
    ];
    // Inject translations from PHP
    const runningNormallyText = <?php echo json_encode(t('bot_running_normally')); ?>;
    const serviceDegradedText = <?php echo json_encode(t('bot_status_unknown')); ?>;
    const statusCheckFailedText = <?php echo json_encode(t('bot_refresh_channel_status_failed')); ?>;
    const monitoringDisabledText = <?php echo json_encode(t('bot_monitoring_disabled')); ?>;
    const deadText = <?php echo json_encode(t('bot_dead')); ?>;
    const errorLabelText = <?php echo json_encode(t('bot_error_label')); ?>;
    services.forEach(svc => {
      fetchWithTimeout('/api/api_status.php?service=' + svc.api, {}, 8000)
        .then(r => r.json())
        .then(data => {
          const icon = document.getElementById(svc.id);
          const statusElem = document.getElementById(svc.statusId);
          if (!icon || !statusElem) return;
          // Robust icon update logic
          if (data && data.status === 'OK') {
            icon.className = 'fas fa-heartbeat fa-2x beating'; icon.style.color = 'var(--green)';
          } else if (data.status === 'DISABLED') {
            icon.className = 'fas fa-pause-circle fa-2x'; icon.style.color = 'var(--text-muted)';
          } else {
            icon.className = 'fas fa-heart-broken fa-2x'; icon.style.color = 'var(--red)';
          }
          // Update status text
          if (statusElem) {
            if (data.status === 'OK') {
              statusElem.textContent = runningNormallyText;
              statusElem.style.color = 'var(--green)';
            } else if (data.status === 'ERROR') {
              statusElem.textContent = data.message || serviceDegradedText;
              statusElem.style.color = 'var(--red)';
            } else if (data.status === 'DISABLED') {
              statusElem.textContent = monitoringDisabledText;
              statusElem.style.color = 'var(--text-muted)';
            } else {
              statusElem.textContent = serviceDegradedText;
              statusElem.style.color = 'var(--amber)';
            }
          }
          // Update technical information if in technical mode
          if (isTechnical) {
            // Update Discord bot PID if available
            if (svc.pidId) {
              const pidElem = document.getElementById(svc.pidId);
              if (pidElem) {
                if (data.pid) {
                  const pidColor = data.pid_running ? 'var(--green)' : 'var(--red)';
                  pidElem.innerHTML = `<span style="color:${pidColor}">${data.pid}${!data.pid_running ? ' (' + deadText + ')' : ''}</span>`;
                } else {
                  pidElem.innerHTML = '<span style="color:var(--text-muted)">--</span>';
                }
              }
            }
            const latencyElem = document.getElementById(svc.latencyId);
            const lastCheckElem = document.getElementById(svc.lastCheckId);
            if (latencyElem) {
              if (data.status === 'DISABLED') {
                latencyElem.innerHTML = '<span style="color:var(--text-muted)">--ms</span>';
              } else if (data.latency_ms !== null && data.latency_ms !== undefined) {
                const latencyColor = data.latency_ms < 100 ? 'var(--green)' : data.latency_ms < 300 ? 'var(--amber)' : 'var(--red)';
                latencyElem.innerHTML = `<span style="color:${latencyColor}">${data.latency_ms}ms</span>`;
              } else {
                latencyElem.innerHTML = '<span style="color:var(--red)">--ms</span>';
              }
            }
            if (lastCheckElem) {
              const now = new Date();
              const timeStr = now.toLocaleTimeString('en-US', { 
                hour12: false, 
                hour: '2-digit', 
                minute: '2-digit', 
                second: '2-digit' 
              });
              lastCheckElem.innerHTML = `<span style="color:var(--blue)">${timeStr}</span>`;
            }
          }
        })
        .catch(error => {
          console.error(`Error checking status for ${svc.api}:`, error);
          // Handle error case for service status
          const icon = document.getElementById(svc.id);
          const statusElem = document.getElementById(svc.statusId);
          if (icon && statusElem) {
            icon.className = 'fas fa-heart-broken fa-2x'; icon.style.color = 'var(--red)';
            statusElem.textContent = statusCheckFailedText;
            statusElem.style.color = 'var(--red)';
          }
          // Update technical information on error if in technical mode
          if (isTechnical) {
            // Clear PID on error if applicable
            if (svc.pidId) {
              const pidElem = document.getElementById(svc.pidId);
              if (pidElem) {
                pidElem.innerHTML = '<span style="color:var(--red)">' + errorLabelText + '</span>';
              }
            }
            const latencyElem = document.getElementById(svc.latencyId);
            const lastCheckElem = document.getElementById(svc.lastCheckId);
            if (latencyElem) {
              latencyElem.innerHTML = '<span style="color:var(--red)">' + errorLabelText + '</span>';
            }
            if (lastCheckElem) {
              const now = new Date();
              const timeStr = now.toLocaleTimeString('en-US', { 
                hour12: false, 
                hour: '2-digit', 
                minute: '2-digit', 
                second: '2-digit' 
              });
              lastCheckElem.innerHTML = `<span style="color:var(--red)">${timeStr}</span>`;
            }
          }
        });
    });
  }
  // Function to update technical system overview
  function updateTechnicalOverview() {
    if (!isTechnical) return;
    // Calculate average latency and services status
    const services = ['api', 'database', 'websocket', 'bots', 'streamingService', 'streamingServiceWest', 'streamingServiceEast'];
    let totalLatency = 0;
    let servicesUp = 0;
    let latencyCount = 0;
    let servicesChecked = 0;
    let totalEnabled = 0;
    services.forEach(service => {
      fetchWithTimeout(`/api/api_status.php?service=${service}`, {}, 8000)
        .then(r => r.json())
        .then(data => {
          servicesChecked++;
          if (data.status !== 'DISABLED') {
            totalEnabled++;
            if (data.status === 'OK') {
              servicesUp++;
              if (data.latency_ms) {
                totalLatency += data.latency_ms;
                latencyCount++;
              }
            }
          }
          // Update overview after all services are checked
          if (servicesChecked === services.length) {
            const avgLatency = latencyCount > 0 ? Math.round(totalLatency / latencyCount) : 0;
            // Update network status
            const avgLatencyElem = document.getElementById('network-avg-latency');
            if (avgLatencyElem) {
              const latencyColor = avgLatency < 100 ? 'var(--green)' : avgLatency < 300 ? 'var(--amber)' : 'var(--red)';
              avgLatencyElem.innerHTML = `<span style="color:${latencyColor}">${avgLatency}ms</span>`;
            }            
            const servicesUpElem = document.getElementById('services-up-count');
            if (servicesUpElem) {
              const servicesColor = servicesUp === totalEnabled ? 'var(--green)' : servicesUp >= Math.floor(totalEnabled * 0.8) ? 'var(--amber)' : 'var(--red)';
              servicesUpElem.innerHTML = `<span style="color:${servicesColor}">${servicesUp}/${totalEnabled}</span>`;
            }
            const lastUpdateElem = document.getElementById('system-last-update');
            if (lastUpdateElem) {
              const now = new Date();
              const timeStr = now.toLocaleTimeString('en-US', { 
                hour12: false, 
                hour: '2-digit', 
                minute: '2-digit', 
                second: '2-digit' 
              });
              lastUpdateElem.innerHTML = `<span style="color:var(--blue)">${timeStr}</span>`;
            }
          }
        })
        .catch(() => {
          servicesChecked++;
          totalEnabled++; // Assume enabled if fetch fails
          // Service check failed, don't count as up
          if (servicesChecked === services.length) {
            // Still update the display even if some services failed
            const avgLatency = latencyCount > 0 ? Math.round(totalLatency / latencyCount) : 0;
            const avgLatencyElem = document.getElementById('network-avg-latency');
            if (avgLatencyElem && avgLatency > 0) {
              const latencyColor = avgLatency < 100 ? 'var(--green)' : avgLatency < 300 ? 'var(--amber)' : 'var(--red)';
              avgLatencyElem.innerHTML = `<span style="color:${latencyColor}">${avgLatency}ms</span>`;            }
              const servicesUpElem = document.getElementById('services-up-count');
            if (servicesUpElem) {
              const servicesColor = servicesUp === totalEnabled ? 'var(--green)' : servicesUp >= Math.floor(totalEnabled * 0.8) ? 'var(--amber)' : 'var(--red)';
              servicesUpElem.innerHTML = `<span style="color:${servicesColor}">${servicesUp}/${totalEnabled}</span>`;
            }
          }
        });
    });
    // Update server metrics
    updateServerMetrics();
  }
  // Function to update server metrics using real data
  function updateServerMetrics() {
    if (!isTechnical) return;
    fetchWithTimeout('/api/server_metrics.php', {}, 8000)
      .then(r => r.json())
      .then(data => {
        if (data.error) {
          return;
        }
        const cpuElem = document.getElementById('server-cpu-load');
        if (cpuElem && data.cpu_load !== null) {
          const cpuColor = data.cpu_load < 60 ? 'var(--green)' : data.cpu_load < 80 ? 'var(--amber)' : 'var(--red)';
          cpuElem.innerHTML = `<span style="color:${cpuColor}">${data.cpu_load}%</span>`; 
        } else if (cpuElem) {
          cpuElem.innerHTML = '<span style="color:var(--text-muted)">N/A</span>';
        }
        const memoryElem = document.getElementById('server-memory-usage');
        if (memoryElem && data.memory_usage !== null) {
          const memoryColor = data.memory_usage < 70 ? 'var(--green)' : data.memory_usage < 85 ? 'var(--amber)' : 'var(--red)';
          memoryElem.innerHTML = `<span style="color:${memoryColor}">${data.memory_usage}%</span>`;
        } else if (memoryElem) {
          memoryElem.innerHTML = '<span style="color:var(--text-muted)">N/A</span>';
        }
        const diskElem = document.getElementById('server-disk-usage');
        if (diskElem && data.disk_usage !== null) {
          const diskColor = data.disk_usage < 70 ? 'var(--green)' : data.disk_usage < 85 ? 'var(--amber)' : 'var(--red)';
          diskElem.innerHTML = `<span style="color:${diskColor}">${data.disk_usage}%</span>`;
        } else if (diskElem) {
          diskElem.innerHTML = '<span style="color:var(--text-muted)">N/A</span>';
        }
      })
      .catch(error => {
        console.error('Error fetching server metrics:', error);
      }
    );
  }
  // Set up polling for status updates - REDUCED FREQUENCY TO PREVENT OVERLOAD
  setInterval(updateServiceStatus, 30000); // Increased from 10s to 30s
  setInterval(updateApiLimits, 60000);     // Increased from 30s to 60s
  setInterval(() => updateBotStatus(true), 120000); // Increased from 60s to 120s
  setInterval(fetchAndUpdateChannelStatus, 60000); // Update channel status every 60 seconds
  if (isTechnical) {
    setInterval(updateTechnicalOverview, 60000); // Increased from 15s to 60s
  }
  updateServiceStatus();
  updateApiLimits();
  loadBotPageShell().then(function() {
    updateBotStatus(false);
    attachBotButtonListeners();
  });
  if (isTechnical) {
    updateTechnicalOverview();
  }
  const apiKey = <?php echo json_encode($user['api_key'] ?? ''); ?>;
  function applyLatestVersionLabels() {
    const stable = window.latestStableVersion || latestStableVersion;
    const beta = window.latestBetaVersion || latestBetaVersion;
    const v6 = window.latestV6Version || latestV6Version;
    const headerVersionEl = document.getElementById('bot-controls-version');
    if (headerVersionEl && selectedBot === 'stable' && stable) {
      headerVersionEl.textContent = '(v' + stable + ')';
    }
    const betaLabel = document.getElementById('bot-beta-version-label');
    if (betaLabel && beta) {
      betaLabel.textContent = '(v' + beta + ' B)';
    }
    const v6Label = document.getElementById('bot-v6-version-label');
    if (v6Label && v6) {
      v6Label.textContent = '(v' + v6 + ')';
    }
    const kick = window.latestKickVersion || latestKickVersion;
    const kickLabel = document.getElementById('bot-kick-version-label');
    if (kickLabel && kick) {
      kickLabel.textContent = '(v' + kick + ')';
    }
    const changelog = document.getElementById('bot-changelog-link');
    if (changelog && stable) {
      const parts = String(stable).replace(/^v/i, '').split('.');
      const cv = parts.length > 1 ? parts[0] + '.' + parts[1] : parts[0];
      if (cv) changelog.href = 'https://changelog.botofthespecter.com/' + cv + '.html';
    }
  }
  function applyBetaAccess(hasAccess) {
    hasBetaAccess = !!hasAccess;
    const warning = document.getElementById('beta-access-warning');
    const controls = document.getElementById('bot-controls-container');
    if (selectedBot === 'beta' && !hasBetaAccess) {
      if (warning) warning.style.display = '';
      if (controls) controls.style.display = 'none';
    } else {
      if (warning) warning.style.display = 'none';
      if (controls) {
        controls.style.display = 'flex';
        controls.removeAttribute('aria-busy');
      }
    }
  }
  function applyModBanner(data) {
    const host = document.getElementById('bot-mod-banner-host');
    if (!host) return;
    host.setAttribute('aria-busy', 'false');
    const inline = document.getElementById('bot-mod-inline');
    if (!data.bot_is_mod && data.bot_mod_message) {
      const isBanned = !!data.bot_is_banned;
      const alertClass = isBanned ? 'sp-alert-danger' : 'sp-alert-warning';
      const icon = isBanned ? 'fa-ban' : 'fa-exclamation-triangle';
      const btnId = isBanned ? 'unban-bot-btn' : 'make-mod-btn';
      const btnClass = isBanned ? 'sp-btn-secondary' : 'sp-btn-primary';
      const btnIcon = isBanned ? 'fa-unlock' : 'fa-user-shield';
      const btnLabel = isBanned
        ? <?php echo json_encode(t('bot_unban_bot')); ?>
        : <?php echo json_encode(t('bot_make_mod')); ?>;
      const btnTitle = isBanned
        ? <?php echo json_encode(t('bot_unban_bot')); ?>
        : <?php echo json_encode(t('bot_make_bot_moderator')); ?>;
      host.innerHTML = '<div class="sp-alert ' + alertClass + '" style="display:flex; align-items:center; justify-content:space-between; gap:1rem; margin-bottom:1rem;">'
        + '<div><i class="fas ' + icon + '"></i> ' + data.bot_mod_message + '</div>'
        + '<button id="' + btnId + '" class="sp-btn ' + btnClass + '" title="' + String(btnTitle).replace(/"/g, '&quot;') + '">'
        + '<i class="fas ' + btnIcon + '"></i> ' + btnLabel + '</button></div>';
      if (inline) {
        inline.style.display = '';
        inline.innerHTML = data.bot_mod_message;
      }
      attachModActionButtons();
    } else {
      host.innerHTML = '';
      if (inline) {
        inline.style.display = 'none';
        inline.textContent = '';
      }
    }
  }
  function renderBotShellError() {
    const host = document.getElementById('bot-mod-banner-host');
    if (host) {
      host.setAttribute('aria-busy', 'false');
      host.innerHTML = '';
    }
    const body = document.getElementById('channel-status-body');
    if (body) body.setAttribute('aria-busy', 'false');
    const tag = document.getElementById('channel-status-tag');
    if (tag) {
      tag.textContent = <?php echo json_encode(t('bot_status_unknown')); ?>;
      tag.className = 'bot-stream-status bot-stream-unknown bot-status-tag';
    }
    const actions = document.getElementById('channel-status-actions');
    if (actions) actions.innerHTML = '';
  }
  function loadBotPageShell() {
    const url = new URL(window.location.pathname, window.location.origin);
    url.searchParams.set('ajax_action', 'list');
    if (selectedBot) url.searchParams.set('bot', selectedBot);
    return fetchWithTimeout(url.toString(), { credentials: 'same-origin', cache: 'no-store' }, 12000)
      .then(function(r) { return r.json(); })
      .then(function(data) {
        if (!data || !data.success) {
          renderBotShellError();
          return null;
        }
        isBotMod = !!data.bot_is_mod;
        applyBetaAccess(data.beta_access);
        applyModBanner(data);
        const stream = data.stream || {};
        updateChannelStatusDisplay(stream.final, {
          internalOnline: !!stream.internal_online,
          labels: data.stream_labels || {},
          tooltips: data.tooltips || {}
        });
        return data;
      })
      .catch(function() {
        renderBotShellError();
        return null;
      });
  }
  function attachModActionButtons() {
    const unbanBotBtn = document.getElementById('unban-bot-btn');
    if (unbanBotBtn && !unbanBotBtn.dataset.bound) {
      unbanBotBtn.dataset.bound = '1';
      unbanBotBtn.addEventListener('click', async function() {
        unbanBotBtn.disabled = true;
        const originalHTML = unbanBotBtn.innerHTML;
        unbanBotBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>' + <?php echo json_encode(t('bot_processing')); ?> + '</span>';
        try {
          const response = await fetch('https://api.twitch.tv/helix/moderation/bans?broadcaster_id=<?php echo htmlspecialchars($twitchUserId); ?>&moderator_id=<?php echo htmlspecialchars($twitchUserId); ?>&user_id=971436498', {
            method: 'DELETE',
            headers: {
              'Authorization': 'Bearer <?php echo htmlspecialchars($authToken); ?>',
              'Client-Id': '<?php echo htmlspecialchars($clientID); ?>'
            }
          });
          if (response.status === 204) {
            showNotification(<?php echo json_encode(t('bot_unban_success')); ?>, 'success');
            setTimeout(() => { window.location.reload(); }, 2000);
          } else if (response.status === 401) {
            showNotification(<?php echo json_encode(t('bot_session_expired_redirect')); ?>, 'warning');
            setTimeout(() => { window.location.href = 'login.php'; }, 1500);
          } else {
            const errorData = await response.json().catch(() => ({}));
            const errorMessage = errorData.message || <?php echo json_encode(t('bot_unban_failed')); ?>;
            showNotification(<?php echo json_encode(t('bot_error_prefix', [':message' => ':message'])); ?>.replace(':message', errorMessage), 'danger');
            unbanBotBtn.disabled = false;
            unbanBotBtn.innerHTML = originalHTML;
          }
        } catch (error) {
          console.error('Error unbanning bot:', error);
          showNotification(<?php echo json_encode(t('bot_twitch_network_error')); ?>, 'danger');
          unbanBotBtn.disabled = false;
          unbanBotBtn.innerHTML = originalHTML;
        }
      });
    }
    const makeModBtn = document.getElementById('make-mod-btn');
    if (makeModBtn && !makeModBtn.dataset.bound) {
      makeModBtn.dataset.bound = '1';
      makeModBtn.addEventListener('click', async function() {
        makeModBtn.disabled = true;
        const originalHTML = makeModBtn.innerHTML;
        makeModBtn.innerHTML = '<i class="fas fa-spinner fa-spin"></i><span>' + <?php echo json_encode(t('bot_processing')); ?> + '</span>';
        try {
          const response = await fetch('https://api.twitch.tv/helix/moderation/moderators', {
            method: 'POST',
            headers: {
              'Authorization': 'Bearer <?php echo htmlspecialchars($authToken); ?>',
              'Client-Id': '<?php echo htmlspecialchars($clientID); ?>',
              'Content-Type': 'application/json'
            },
            body: JSON.stringify({
              broadcaster_id: '<?php echo htmlspecialchars($twitchUserId); ?>',
              user_id: '971436498'
            })
          });
          if (response.status === 204) {
            showNotification(<?php echo json_encode(t('bot_make_mod_success')); ?>, 'success');
            setTimeout(() => { window.location.reload(); }, 2000);
          } else if (response.status === 401) {
            showNotification(<?php echo json_encode(t('bot_session_expired_redirect')); ?>, 'warning');
            setTimeout(() => { window.location.href = 'login.php'; }, 1500);
          } else {
            const errorData = await response.json().catch(() => ({}));
            const errorMessage = errorData.message || <?php echo json_encode(t('bot_make_mod_failed')); ?>;
            showNotification(<?php echo json_encode(t('bot_error_prefix', [':message' => ':message'])); ?>.replace(':message', errorMessage), 'danger');
            makeModBtn.disabled = false;
            makeModBtn.innerHTML = originalHTML;
          }
        } catch (error) {
          console.error('Error making bot moderator:', error);
          showNotification(<?php echo json_encode(t('bot_twitch_network_error')); ?>, 'danger');
          makeModBtn.disabled = false;
          makeModBtn.innerHTML = originalHTML;
        }
      });
    }
  }
  function fetchAndUpdateChannelStatus() {
    // Only run if no bot action is in progress
    if (botActionInProgress) return;
    // AJAX call to get the latest status from the backend
    fetchWithTimeout('/api/check_channel_status.php', {}, 8000)
      .then(r => {
        if (!r.ok) throw new Error('Network response was not ok');
        return r.json();
      })
      .then(data => {
        if (typeof data.status !== 'undefined') {
          updateChannelStatusDisplay(data.status);
        } else {
          showNotification(<?php echo json_encode(t('bot_refresh_channel_status_failed')); ?>, 'danger');
        }
      })
      .catch(() => {
        showNotification(<?php echo json_encode(t('bot_refresh_channel_status_failed')); ?>, 'danger');
      });
  }
  function updateChannelStatusDisplay(newStatus, extras) {
    extras = extras || {};
    const contentDiv = document.getElementById('channel-status-body');
    if (!contentDiv) return;
    contentDiv.setAttribute('aria-busy', 'false');
    const statusTag = document.getElementById('channel-status-tag') || contentDiv.querySelector('.bot-status-tag');
    if (statusTag) {
      if (newStatus === 'True') {
        statusTag.textContent = <?php echo json_encode(t('bot_status_online')); ?>;
        statusTag.className = 'bot-stream-status bot-stream-online bot-status-tag';
      } else if (newStatus === 'False') {
        statusTag.textContent = <?php echo json_encode(t('bot_status_offline')); ?>;
        statusTag.className = 'bot-stream-status bot-stream-offline bot-status-tag';
      } else if (newStatus === null || newStatus === 'N/A') {
        statusTag.textContent = <?php echo json_encode(t('bot_status_na')); ?>;
        statusTag.className = 'bot-stream-status bot-stream-unknown bot-status-tag';
      } else {
        statusTag.textContent = <?php echo json_encode(t('bot_status_unknown')); ?>;
        statusTag.className = 'bot-stream-status bot-stream-unknown bot-status-tag';
      }
    }
    const buttonDiv = document.getElementById('channel-status-actions') || contentDiv.querySelector('[style*="margin-top:0.75rem"]');
    if (buttonDiv) {
      if (typeof extras.internalOnline === 'boolean') {
        buttonDiv.innerHTML = extras.internalOnline
          ? '<button id="force-offline-btn" class="sp-btn sp-btn-warning" style="width:100%;"><?php echo t('bot_force_offline'); ?></button>'
          : '<button id="force-online-btn" class="sp-btn sp-btn-success" style="width:100%;"><?php echo t('bot_force_online'); ?></button>';
      } else if (newStatus === 'True') {
        buttonDiv.innerHTML = '<button id="force-offline-btn" class="sp-btn sp-btn-warning" style="width:100%;"><?php echo t('bot_force_offline'); ?></button>';
      } else if (newStatus === 'False') {
        buttonDiv.innerHTML = '<button id="force-online-btn" class="sp-btn sp-btn-success" style="width:100%;"><?php echo t('bot_force_online'); ?></button>';
      } else {
        buttonDiv.innerHTML = '';
      }
    }
    const debugEl = document.getElementById('channel-status-debug');
    if (debugEl && isTechnical && extras.labels) {
      const labels = extras.labels;
      const tips = extras.tooltips || {};
      const rows = [
        { key: 'db', label: 'DB' },
        { key: 'ssh', label: 'SSH' },
        { key: 'twitch', label: 'Twitch' },
        { key: 'final', label: 'Final' }
      ];
      debugEl.innerHTML = '<div style="display:flex; flex-wrap:wrap; gap:0.5rem; font-size:0.75rem; color:var(--text-muted); margin-top:0.5rem; justify-content:center;">'
        + rows.map(function(row) {
          const tip = tips[row.key] ? String(tips[row.key]).replace(/"/g, '&quot;') : '';
          const tipAttr = tip ? ' data-tooltip="' + tip + '" data-tooltip-pos="top" title="' + tip + '"' : '';
          return '<div' + tipAttr + '><strong style="color:var(--text-secondary);">' + row.label + ':</strong> ' + (labels[row.key] || 'null') + '</div>';
        }).join('')
        + '</div>';
    }
    attachForceButtons();
  }
  function attachForceButtons() {
    const onlineBtn = document.getElementById('force-online-btn');
    const offlineBtn = document.getElementById('force-offline-btn');
    if (onlineBtn) {
      onlineBtn.addEventListener('click', function() {
        Swal.fire({
          title: <?php echo json_encode(t('bot_force_online')); ?>,
          text: <?php echo json_encode(t('bot_force_online_confirm_text')); ?>,
          icon: 'warning',
          showCancelButton: true,
          confirmButtonColor: '#3085d6',
          cancelButtonColor: '#d33',
          confirmButtonText: <?php echo json_encode(t('bot_force_online_confirm_button')); ?>
        }).then((result) => {
          if (result.isConfirmed) {
            onlineBtn.disabled = true;
            fetchWithTimeout('https://api.botofthespecter.com/v2/websocket/stream_online', { headers: { 'X-API-KEY': apiKey } }, 8000)
              .then(r => r.json())
              .then(data => {
                showNotification(<?php echo json_encode(t('bot_channel_forced_online')); ?>, 'success');
                setTimeout(fetchAndUpdateChannelStatus, 1200);
              })
              .catch(() => {
                showNotification(<?php echo json_encode(t('bot_channel_force_online_failed')); ?>, 'danger');
                onlineBtn.disabled = false;
              });
          }
        });
      });
    }
    if (offlineBtn) {
      offlineBtn.addEventListener('click', function() {
        Swal.fire({
          title: <?php echo json_encode(t('bot_force_offline')); ?>,
          text: <?php echo json_encode(t('bot_force_offline_confirm_text')); ?>,
          icon: 'warning',
          showCancelButton: true,
          confirmButtonColor: '#3085d6',
          cancelButtonColor: '#d33',
          confirmButtonText: <?php echo json_encode(t('bot_force_offline_confirm_button')); ?>
        }).then((result) => {
          if (result.isConfirmed) {
            offlineBtn.disabled = true;
            fetchWithTimeout('https://api.botofthespecter.com/v2/websocket/stream_offline', { headers: { 'X-API-KEY': apiKey } }, 8000)
              .then(r => r.json())
              .then(data => {
                showNotification(<?php echo json_encode(t('bot_channel_forced_offline')); ?>, 'success');
                setTimeout(fetchAndUpdateChannelStatus, 1200);
              })
              .catch(() => {
                showNotification(<?php echo json_encode(t('bot_channel_force_offline_failed')); ?>, 'danger');
                offlineBtn.disabled = false;
              });
          }
        });
      });
    }
  }
  attachForceButtons();
  // Prevent page refresh/navigation when bot run operation is in progress
  window.addEventListener('beforeunload', function(e) {
    if (botRunOperationInProgress) {
      const botName = currentBotBeingStarted ? currentBotBeingStarted.charAt(0).toUpperCase() + currentBotBeingStarted.slice(1) : NOTIF_MARKERS.botWord;
      const message = <?php echo json_encode(t('bot_beforeunload_warning', [':bot' => ':bot'])); ?>.replace(':bot', botName);
      e.preventDefault();
      e.returnValue = message;
      return message;
    }
  });
  window.changePlatformSelection = function(platform) {
    if (botRunOperationInProgress) {
      const switchBotName = currentBotBeingStarted ? currentBotBeingStarted.charAt(0).toUpperCase() + currentBotBeingStarted.slice(1) : NOTIF_MARKERS.botWord;
      showNotification(<?php echo json_encode(t('bot_cannot_switch_warning', [':bot' => ':bot'])); ?>.replace(':bot', switchBotName), 'warning');
      const platformSelector = document.getElementById('platform-selector');
      if (platformSelector) {
        platformSelector.value = serverSelectedPlatform || 'twitch';
      }
      return;
    }
    const url = new URL(window.location.href);
    url.searchParams.set('platform', platform);
    if (platform === 'kick') {
      url.searchParams.delete('bot');
    } else {
      const twitchBot = getCookie('selectedBot') || 'stable';
      url.searchParams.set('bot', ['stable', 'beta', 'v6'].includes(twitchBot) ? twitchBot : 'stable');
    }
    window.location.href = url.toString();
  };
  window.changeBotSelection = function(bot) {
    // Check if a bot run operation is in progress
    if (botRunOperationInProgress) {
      // Show warning notification
      const switchBotName = currentBotBeingStarted ? currentBotBeingStarted.charAt(0).toUpperCase() + currentBotBeingStarted.slice(1) : NOTIF_MARKERS.botWord;
      showNotification(<?php echo json_encode(t('bot_cannot_switch_warning', [':bot' => ':bot'])); ?>.replace(':bot', switchBotName), 'warning');
      // Reset the dropdown to the current selection to prevent visual confusion
      const botSelector = document.getElementById('bot-selector');
      if (botSelector) {
        const urlParams = new URLSearchParams(window.location.search);
        let currentBot = urlParams.get('bot');
        if (!currentBot) {
          currentBot = getCookie('selectedBot');
        }
        if (!currentBot) {
          currentBot = serverSelectedBot;
        }
        if (!currentBot) {
          currentBot = 'stable';
        }
        botSelector.value = currentBot;
      }
      return; // Don't proceed with the change
    }
    const url = new URL(window.location.href);
    url.searchParams.set('platform', 'twitch');
    url.searchParams.set('bot', bot);
    window.location.href = url.toString();
  };
  // Fetch wrapper with timeout to prevent message port errors
  function fetchWithTimeout(url, options = {}, timeout = 10000) {
    return new Promise((resolve, reject) => {
      const controller = new AbortController();
      const timeoutId = setTimeout(() => {
        controller.abort();
        reject(new Error('Request timeout'));
      }, timeout);
      fetch(url, {
        ...options,
        signal: controller.signal
      })
      .then(response => {
        clearTimeout(timeoutId);
        resolve(response);
      })
      .catch(error => {
        clearTimeout(timeoutId);
        if (error.name === 'AbortError') {
          reject(new Error('Request timeout'));
        } else {
          reject(error);
        }
      });
    });
  }
});
// updateApiLimits();
</script>
<!--
Per-bot venvs on the bot host (see bot/setup_venvs.sh):
  stable  → /home/botofthespecter/venvs/stable/bin/python
  beta    → /home/botofthespecter/venvs/beta/bin/python
  v6      → /home/botofthespecter/venvs/v6/bin/python  (compat: beta_env → venvs/v6)

For Stable Bot:
/home/botofthespecter/venvs/stable/bin/python -u /home/botofthespecter/bot.py -channel <?php echo htmlspecialchars($username); ?> -channelid <?php echo htmlspecialchars($twitchUserId); ?> -token <?php echo htmlspecialchars($authToken); ?> -refresh <?php echo htmlspecialchars($refreshToken); ?> -apitoken <?php echo htmlspecialchars($api_key); ?>

For Beta Bot:
/home/botofthespecter/venvs/beta/bin/python -u /home/botofthespecter/beta.py -channel <?php echo htmlspecialchars($username); ?> -channelid <?php echo htmlspecialchars($twitchUserId); ?> -token <?php echo htmlspecialchars($authToken); ?> -refresh <?php echo htmlspecialchars($refreshToken); ?> -apitoken <?php echo htmlspecialchars($api_key); ?>

For Version 6 Bot:
/home/botofthespecter/venvs/v6/bin/python -u /home/botofthespecter/specterbot.py -channel <?php echo htmlspecialchars($username); ?> -channelid <?php echo htmlspecialchars($twitchUserId); ?> -token <?php echo htmlspecialchars($authToken); ?> -refresh <?php echo htmlspecialchars($refreshToken); ?> -apitoken <?php echo htmlspecialchars($api_key); ?>

-->
<?php
// Get the buffered content
$scripts = ob_get_clean();
// Echo any small console-only scripts after the main script block so they are not
// injected inside an existing <script> block (which would cause a syntax error).
echo $consoleLog;
// Include the layout template
include 'layout.php';
?>