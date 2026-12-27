<?php
// Starts an account connect from the new dashboard. The provider returns to the registered page on dashboard.botofthespecter.com, which finishes in /var/www/lib/connect_flow.php.
require_once __DIR__ . '/../_session.php';
require_once '/var/www/lib/connect_flow.php';
beta_session_start();
$host = (string) ($_SERVER['HTTP_HOST'] ?? '');
$service = is_string($_GET['service'] ?? null) ? $_GET['service'] : '';
if (!isset(CONNECT_HOME[$service])) beta_json(404, ['success' => false, 'error' => 'unknown_service']);
$path = CONNECT_HOME[$service];
if (($_GET['from'] ?? '') === 'profile') $path = '/profile';
if (($_GET['from'] ?? '') === 'bot') $path = '/bot';
$uid = (int) ($_SESSION['user_id'] ?? 0);
if (empty($_SESSION['access_token']) || $uid <= 0) connect_finish($host, $path, $service, 'signin');
if (!empty($_SESSION['admin_act_as_active'])) connect_finish($host, $path, $service, 'actas');
if (!empty($_SESSION['is_demo'])) connect_finish($host, $path, $service, 'demo');
session_write_close();
$db = connect_db();
$user = $db ? connect_user($db, $uid) : null;
$url = $user ? connect_begin($db, $service, $user, $host, $path) : null;
if ($url === null) connect_finish($host, $path, $service, 'failed');
header('Cache-Control: no-store');
header('Location: ' . $url);
