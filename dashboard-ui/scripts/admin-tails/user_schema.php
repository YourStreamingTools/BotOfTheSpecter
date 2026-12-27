<?php
while (ob_get_level()) { ob_end_clean(); }
header('Content-Type: application/json');
// Accounts made by signing in to the home or members site have no database until they open the dashboard, which is only a fault when the bot is in their channel
$joined = [];
$joinedRes = $conn->query('SELECT id FROM users WHERE v6_joined = 1');
while ($joinedRes && ($row = $joinedRes->fetch_assoc())) { $joined[(int) $row['id']] = true; }
foreach ($users as &$u) { $u['joined'] = isset($joined[$u['id']]); }
unset($u);
echo json_encode(['success' => true, 'users' => $users, 'L' => badm_lang('admin_user_schema_')], JSON_UNESCAPED_UNICODE);
exit;
