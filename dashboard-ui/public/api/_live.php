<?php
// Bridge for the beta copies of the live dashboard endpoints (api/bot/*.php):
// beta session in place of /var/www/lib/session_bootstrap.php, plus the same
// 401 gate as /var/www/lib/require_auth_ajax.php. The copied endpoint code is
// otherwise the live code, using the live config and includes on web1.
require_once __DIR__ . '/_session.php';
beta_session_start();
if (!isset($_SESSION['access_token'])) {
    while (ob_get_level() > 0) { @ob_end_clean(); }
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'session_expired' => true, 'message' => 'Session expired - please sign in again.']);
    exit();
}
define('BOTS_REQUIRE_AUTH_AJAX_INCLUDED', true);
// A POST may add or remove files. When it used the storage include the figure is rebuilt after the response; any other POST just marks it old.
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $betaStorageUser = preg_replace('/[^A-Za-z0-9_-]/', '', (string) ($_SESSION['username'] ?? ''));
    if ($betaStorageUser !== '') {
        register_shutdown_function(function () use ($betaStorageUser) {
            require_once __DIR__ . '/_storage_walk.php';
            @unlink('/var/www/cache/stream_recordings/' . (int) ($_SESSION['user_id'] ?? 0) . '.json');
            if (!empty($GLOBALS['beta_storage_rebuild'])) {
                if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
                beta_storage_refresh($betaStorageUser);
            } else {
                $file = beta_storage_cache_file($betaStorageUser);
                if (is_file($file)) @touch($file, 1);
            }
        });
    }
}

// Twitch answered 401 for this user's token: the sign-in has expired, so end
// it the same way as a missing session (the page's guard sends them to sign in).
// While acting as another channel the token is that channel's, not yours, so a
// Twitch 401 must not end your sign-in: report it as a failed request instead.
function beta_twitch_401(): never
{
    while (ob_get_level() > 0) { @ob_end_clean(); }
    // A demo account has no Twitch sign-in at all, so a Twitch 401 is expected
    // and must not send it to the Twitch sign-in page.
    if (!empty($_SESSION['is_demo'])) {
        http_response_code(424);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'demo_account' => true, 'message' => 'This is a demo account, so there is no Twitch data to load.']);
        exit();
    }
    if (!empty($_SESSION['admin_act_as_active'])) {
        http_response_code(424);
        header('Content-Type: application/json');
        echo json_encode(['success' => false, 'act_as_token_expired' => true, 'message' => "This channel's Twitch sign-in has expired, so Twitch data can't be loaded while acting as them."]);
        exit();
    }
    http_response_code(401);
    header('Content-Type: application/json');
    echo json_encode(['success' => false, 'session_expired' => true, 'message' => 'Session expired - please sign in again.']);
    exit();
}
