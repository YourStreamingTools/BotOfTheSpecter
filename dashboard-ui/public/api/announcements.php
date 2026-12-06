<?php
// Public: the live announcement bars for the beta dashboard (active and not expired). No auth, text only.
require_once __DIR__ . '/_session.php';
header('Content-Type: application/json');
header('Cache-Control: public, max-age=60');
$items = [];
try {
    mysqli_report(MYSQLI_REPORT_OFF);
    require_once '/var/www/config/db_connect.php';
    if (isset($conn) && $conn instanceof mysqli && !$conn->connect_error) {
        $res = $conn->query('SELECT id, message, level FROM beta_announcements WHERE is_active = 1 AND (expires_at IS NULL OR expires_at > NOW()) ORDER BY created_at DESC, id DESC LIMIT 5');
        if ($res) $items = $res->fetch_all(MYSQLI_ASSOC);
    }
} catch (Throwable $e) {
    error_log('[beta announcements] ' . $e->getMessage());
}
foreach ($items as &$i) $i['id'] = (int) $i['id'];
unset($i);
echo json_encode(['ok' => true, 'announcements' => $items]);
