<?php
// Beta admin: manage the announcement bars shown under the Version 6 notice. Beta-only, no old-panel twin.
require_once __DIR__ . '/_admin.php';
session_write_close();
header('Content-Type: application/json; charset=utf-8');

const ANN_LEVELS = ['info', 'success', 'warning', 'danger'];

function ann_out(array $body): never {
    echo json_encode($body);
    exit;
}

function ann_expiry(string $raw): string|false|null {
    $raw = trim($raw);
    if ($raw === '') return null;
    $ts = strtotime(str_replace('T', ' ', $raw));
    return $ts === false ? false : date('Y-m-d H:i:s', $ts);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int) ($_POST['id'] ?? 0);
    if (isset($_POST['save_announcement'])) {
        $message = trim((string) ($_POST['message'] ?? ''));
        $level = (string) ($_POST['level'] ?? 'info');
        $expires = ann_expiry((string) ($_POST['expires_at'] ?? ''));
        if ($message === '' || mb_strlen($message) > 500) ann_out(['success' => false, 'msg' => 'The message must be 1 to 500 characters.']);
        if (!in_array($level, ANN_LEVELS, true)) ann_out(['success' => false, 'msg' => 'Pick a valid style.']);
        if ($expires === false) ann_out(['success' => false, 'msg' => 'The expiry date could not be read.']);
        if ($id > 0) {
            $stmt = $conn->prepare('UPDATE beta_announcements SET message=?, level=?, expires_at=? WHERE id=?');
            $stmt->bind_param('sssi', $message, $level, $expires, $id);
            $ok = $stmt->execute();
            $stmt->close();
            admin_audit_log('beta_announcement_update', $ok ? 'success' : 'failure', ['id' => $id], 'beta_announcement', (string) $id);
            ann_out(['success' => $ok, 'msg' => $ok ? 'Announcement updated.' : 'Could not update the announcement.']);
        }
        $by = (string) ($_SESSION['username'] ?? '');
        $stmt = $conn->prepare('INSERT INTO beta_announcements (message, level, expires_at, created_by) VALUES (?, ?, ?, ?)');
        $stmt->bind_param('ssss', $message, $level, $expires, $by);
        $ok = $stmt->execute();
        $newId = (int) $conn->insert_id;
        $stmt->close();
        admin_audit_log('beta_announcement_create', $ok ? 'success' : 'failure', ['id' => $newId], 'beta_announcement', (string) $newId);
        ann_out(['success' => $ok, 'msg' => $ok ? 'Announcement published.' : 'Could not save the announcement.']);
    }
    if (isset($_POST['toggle_announcement'])) {
        $stmt = $conn->prepare('UPDATE beta_announcements SET is_active = NOT is_active WHERE id=?');
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();
        $stmt = $conn->prepare('SELECT is_active FROM beta_announcements WHERE id=?');
        $stmt->bind_param('i', $id);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        admin_audit_log('beta_announcement_toggle', $ok ? 'success' : 'failure', ['id' => $id, 'is_active' => $row['is_active'] ?? null], 'beta_announcement', (string) $id);
        ann_out(['success' => $ok && $row, 'is_active' => (int) ($row['is_active'] ?? 0)]);
    }
    if (isset($_POST['delete_announcement'])) {
        $stmt = $conn->prepare('DELETE FROM beta_announcements WHERE id=?');
        $stmt->bind_param('i', $id);
        $ok = $stmt->execute();
        $stmt->close();
        admin_audit_log('beta_announcement_delete', $ok ? 'success' : 'failure', ['id' => $id], 'beta_announcement', (string) $id);
        ann_out(['success' => $ok, 'msg' => $ok ? 'Announcement deleted.' : 'Could not delete the announcement.']);
    }
    ann_out(['success' => false, 'msg' => 'Unknown action.']);
}

$rows = [];
$res = $conn->query('SELECT id, message, level, is_active, expires_at, created_by, created_at FROM beta_announcements ORDER BY created_at DESC, id DESC');
if ($res) $rows = $res->fetch_all(MYSQLI_ASSOC);
$now = time();
foreach ($rows as &$r) {
    $r['id'] = (int) $r['id'];
    $r['is_active'] = (int) $r['is_active'];
    $r['expired'] = $r['expires_at'] !== null && strtotime($r['expires_at']) <= $now ? 1 : 0;
}
unset($r);
ann_out(['success' => true, 'announcements' => $rows, 'table_ready' => (bool) $res]);
