<?php
require_once dirname(__DIR__) . '/_live.php';
$userLanguage = isset($_SESSION['language']) ? $_SESSION['language'] : (isset($user['language']) ? $user['language'] : 'EN');
include_once '/var/www/dashboard/lang/i18n.php';
require_once "/var/www/config/db_connect.php";
include '/var/www/dashboard/includes/userdata.php';
include "/var/www/dashboard/includes/mod_access.php";
include '/var/www/dashboard/includes/user_db_connect.php';

$isActingAs = !empty($_SESSION['admin_act_as_active']);
$isActingAsAdmin = $isActingAs && (($_SESSION['admin_act_as_actor_role'] ?? '') === 'admin');
$isModView = !empty($_SESSION['mod_act_as_active']) || ($isActingAs && !$isActingAsAdmin);

$orig = (isset($_SESSION['admin_act_as_original']) && is_array($_SESSION['admin_act_as_original']))
    ? $_SESSION['admin_act_as_original']
    : [];
$actorName = ($isActingAs || !empty($_SESSION['mod_act_as_active']))
    ? (string) ($orig['display_name'] ?? $orig['username'] ?? $_SESSION['admin_act_as_actor_username'] ?? $_SESSION['mod_act_as_actor_username'] ?? '')
    : (string) (($twitchDisplayName ?? '') !== '' ? $twitchDisplayName : ($username ?? ''));
$actorName = mb_substr(trim($actorName), 0, 100);
$channelApiKey = (string) ($api_key ?? ($user['api_key'] ?? $_SESSION['api_key'] ?? ''));

session_write_close();

const NOTES_VISIBILITIES = ['private', 'mod', 'public'];
const NOTES_MOD_VISIBILITIES = ['mod', 'public'];
const NOTES_OBS_FONTS = [
    'Arial',
    'Arial Narrow',
    'Verdana',
    'Georgia',
    'Tahoma',
    'Trebuchet MS',
    'Times New Roman',
    'Courier New',
    'Inter',
    'Roboto',
    'Open Sans',
    'Lato',
    'Montserrat',
    'Poppins',
    'JetBrains Mono',
    'Fira Code',
    'Segoe UI',
    'Helvetica',
    'sans-serif',
    'serif',
    'monospace',
    'system-ui',
];
const NOTES_DEFAULT_OBS = [
    'font' => 'Arial',
    'font_size' => 18,
    'text_color' => '#ffffff',
    'bg_color' => '#111827',
    'bg_opacity' => 80,
    'accent_color' => '#6366f1',
    'max_width' => 480,
    'shadow' => true,
    'bold' => false,
    'show_title' => true,
    'show_tags' => false,
    'cycle_seconds' => 0,
];

function notes_out(array $body, int $code = 200): never
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body, JSON_UNESCAPED_UNICODE);
    exit();
}

function notes_fail(string $msg, int $code = 200): never
{
    notes_out(['success' => false, 'error' => $msg], $code);
}

function notes_is_missing_table(Throwable $e): bool
{
    return (int) $e->getCode() === 1146;
}

function notes_tables_ready(mysqli $db): bool
{
    try {
        foreach (['note_folders', 'notes', 'notes_obs_settings'] as $tbl) {
            $r = $db->query("SHOW TABLES LIKE '$tbl'");
            $ok = $r && $r->num_rows > 0;
            if ($r) {
                $r->free();
            }
            if (!$ok) {
                return false;
            }
        }
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

if (!notes_tables_ready($db)) {
    // Delegate table creation to central schema manager in dashboard/includes/usr_database.php.
    $GLOBALS['usr_schema_force'] = true;
    @include '/var/www/dashboard/includes/usr_database.php';
    unset($GLOBALS['usr_schema_force']);
}

function notes_pos_int(string $key): int
{
    $v = trim((string) ($_POST[$key] ?? ''));
    return preg_match('/^[1-9]\d{0,9}$/', $v) ? (int) $v : 0;
}

function notes_single_line(string $raw, int $max): ?string
{
    $v = trim($raw);
    if ($v === '' || mb_strlen($v) > $max || preg_match('/[\x00-\x1F\x7F]/u', $v)) {
        return null;
    }
    return $v;
}

function notes_body_text(string $raw, int $max = 50000): ?string
{
    $v = str_replace(["\r\n", "\r"], "\n", $raw);
    if (strpos($v, "\0") !== false || !mb_check_encoding($v, 'UTF-8')) {
        return null;
    }
    if (mb_strlen($v) > $max) {
        return null;
    }
    return $v;
}

function notes_hex_color(?string $raw): ?string
{
    if ($raw === null) {
        return null;
    }
    $v = trim($raw);
    if ($v === '') {
        return null;
    }
    if (!preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6}|[0-9a-fA-F]{8})$/', $v)) {
        return '';
    }
    return strtolower($v);
}

function notes_normalize_tags(string $raw): array
{
    if (preg_match('/[\x00-\x1F\x7F]/u', $raw)) {
        return ['ok' => false, 'error' => 'Tags contain invalid characters.'];
    }
    $parts = explode(',', $raw);
    $clean = [];
    $seen = [];
    foreach ($parts as $p) {
        $t = mb_strtolower(trim($p));
        if ($t === '' || isset($seen[$t])) {
            continue;
        }
        $seen[$t] = true;
        $clean[] = $t;
    }
    if (count($clean) > 10) {
        return ['ok' => false, 'error' => 'A note can have at most 10 tags.'];
    }
    $joined = implode(',', $clean);
    if (mb_strlen($joined) > 500) {
        return ['ok' => false, 'error' => 'Tags must be 500 characters or fewer.'];
    }
    return ['ok' => true, 'tags' => $joined];
}

function notes_parse_folder_id(mysqli $db, string $raw): array
{
    $v = trim($raw);
    if ($v === '' || $v === '0' || strtolower($v) === 'null' || strtolower($v) === 'none') {
        return ['ok' => true, 'id' => null];
    }
    if (!preg_match('/^[1-9]\d{0,9}$/', $v)) {
        return ['ok' => false, 'error' => 'Invalid folder selected.'];
    }
    $id = (int) $v;
    $st = $db->prepare('SELECT 1 FROM note_folders WHERE id = ? LIMIT 1');
    $st->bind_param('i', $id);
    $st->execute();
    $exists = $st->get_result()->num_rows > 0;
    $st->close();
    if (!$exists) {
        return ['ok' => false, 'error' => 'Selected folder no longer exists.'];
    }
    return ['ok' => true, 'id' => $id];
}

function notes_serialize_folder(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'name' => (string) $row['name'],
        'color' => ($row['color'] !== null && $row['color'] !== '') ? (string) $row['color'] : null,
        'sort_order' => (int) ($row['sort_order'] ?? 0),
        'note_count' => (int) ($row['note_count'] ?? 0),
        'created_at' => (int) ($row['created_at_ts'] ?? 0),
        'updated_at' => (int) ($row['updated_at_ts'] ?? 0),
    ];
}

function notes_serialize_note(array $row): array
{
    return [
        'id' => (int) $row['id'],
        'folder_id' => $row['folder_id'] !== null ? (int) $row['folder_id'] : null,
        'folder_name' => $row['folder_name'] !== null ? (string) $row['folder_name'] : null,
        'title' => (string) $row['title'],
        'content' => (string) $row['content'],
        'tags' => (string) ($row['tags'] ?? ''),
        'color' => ($row['color'] !== null && $row['color'] !== '') ? (string) $row['color'] : null,
        'visibility' => (string) $row['visibility'],
        'pinned' => (int) $row['pinned'] === 1,
        'archived' => (int) $row['archived'] === 1,
        'show_on_overlay' => (int) $row['show_on_overlay'] === 1,
        'author_name' => (string) ($row['author_name'] ?? ''),
        'author_source' => (string) ($row['author_source'] ?? 'dashboard'),
        'created_at' => (int) ($row['created_at_ts'] ?? 0),
        'updated_at' => (int) ($row['updated_at_ts'] ?? 0),
    ];
}

function notes_fetch_folder(mysqli $db, int $id, bool $isModView): ?array
{
    $visFilter = $isModView ? " AND n.visibility IN ('mod', 'public')" : '';
    $sql = "SELECT f.id, f.name, f.color, f.sort_order,
                   UNIX_TIMESTAMP(f.created_at) AS created_at_ts,
                   UNIX_TIMESTAMP(f.updated_at) AS updated_at_ts,
                   COUNT(n.id) AS note_count
            FROM note_folders f
            LEFT JOIN notes n ON n.folder_id = f.id AND n.archived = 0$visFilter
            WHERE f.id = ?
            GROUP BY f.id";
    $st = $db->prepare($sql);
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ? notes_serialize_folder($row) : null;
}

function notes_fetch_note_row(mysqli $db, int $id): ?array
{
    $sql = "SELECT n.id, n.folder_id, f.name AS folder_name, n.title, n.content, n.tags, n.color,
                   n.visibility, n.pinned, n.archived, n.show_on_overlay, n.author_name, n.author_source,
                   UNIX_TIMESTAMP(n.created_at) AS created_at_ts,
                   UNIX_TIMESTAMP(n.updated_at) AS updated_at_ts
            FROM notes n
            LEFT JOIN note_folders f ON f.id = n.folder_id
            WHERE n.id = ?
            LIMIT 1";
    $st = $db->prepare($sql);
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

function notes_require_accessible_note(mysqli $db, int $id, bool $isModView): array
{
    $row = notes_fetch_note_row($db, $id);
    if (!$row) {
        notes_fail('Note not found.', 404);
    }
    if ($isModView && ($row['visibility'] ?? 'private') === 'private') {
        notes_fail('Private notes are only accessible to the broadcaster.', 403);
    }
    return $row;
}

function notes_canonical_font(string $raw): ?string
{
    $needle = strtolower(trim($raw));
    foreach (NOTES_OBS_FONTS as $font) {
        if (strtolower($font) === $needle) {
            return $font;
        }
    }
    return null;
}

function notes_notify_ws(string $apiKey, string $action, ?int $noteId = null, ?int $folderId = null, string $source = 'dashboard'): void
{
    if ($apiKey === '' || !function_exists('curl_init')) {
        return;
    }
    $params = [
        'event' => 'NOTES_UPDATED',
        'action' => $action,
        'source' => $source,
        'timestamp' => gmdate('c'),
    ];
    if ($noteId !== null && $noteId > 0) {
        $params['note_id'] = $noteId;
    }
    if ($folderId !== null && $folderId > 0) {
        $params['folder_id'] = $folderId;
    }
    $url = 'https://websocket.botofthespecter.com/notify?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);
    $ch = curl_init($url);
    if ($ch === false) {
        return;
    }
    curl_setopt_array($ch, [
        CURLOPT_HTTPHEADER => ['X-API-KEY: ' . str_replace(["\r", "\n"], '', $apiKey)],
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CONNECTTIMEOUT_MS => 800,
        CURLOPT_TIMEOUT_MS => 1500,
    ]);
    @curl_exec($ch);
    curl_close($ch);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (strtolower((string) ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '')) !== 'xmlhttprequest') {
        notes_fail('Unknown action.', 400);
    }
    $action = (string) ($_POST['action'] ?? '');
    try {
        if ($action === 'add') {
            $title = notes_single_line((string) ($_POST['title'] ?? ''), 160);
            if ($title === null) {
                notes_fail('Enter a title of 1 to 160 characters.');
            }
            $content = notes_body_text((string) ($_POST['content'] ?? ''), 50000);
            if ($content === null) {
                notes_fail('Note body must be valid UTF-8 and at most 50,000 characters.');
            }
            $folderRes = notes_parse_folder_id($db, (string) ($_POST['folder_id'] ?? ''));
            if (!$folderRes['ok']) {
                notes_fail($folderRes['error']);
            }
            $folderId = $folderRes['id'];
            $tagRes = notes_normalize_tags((string) ($_POST['tags'] ?? ''));
            if (!$tagRes['ok']) {
                notes_fail($tagRes['error']);
            }
            $tags = $tagRes['tags'];
            $color = notes_hex_color(isset($_POST['color']) ? (string) $_POST['color'] : null);
            if ($color === '') {
                notes_fail('Accent colour must be a hex code like #6366f1.');
            }
            $defaultVis = $isModView ? 'mod' : 'private';
            $visibility = trim((string) ($_POST['visibility'] ?? $defaultVis));
            if ($visibility === '') {
                $visibility = $defaultVis;
            }
            if (!in_array($visibility, NOTES_VISIBILITIES, true)) {
                notes_fail('Invalid visibility level.');
            }
            if ($isModView && $visibility === 'private') {
                notes_fail('Moderators cannot create private notes.', 403);
            }
            $pinned = ($_POST['pinned'] ?? '0') === '1' ? 1 : 0;
            $archived = ($_POST['archived'] ?? '0') === '1' ? 1 : 0;
            $showOnOverlay = ($_POST['show_on_overlay'] ?? '0') === '1' ? 1 : 0;
            $source = 'dashboard';

            $st = $db->prepare(
                'INSERT INTO notes (folder_id, title, content, tags, color, visibility, pinned, archived, show_on_overlay, author_name, author_source)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $st->bind_param(
                'isssssiiiss',
                $folderId,
                $title,
                $content,
                $tags,
                $color,
                $visibility,
                $pinned,
                $archived,
                $showOnOverlay,
                $actorName,
                $source
            );
            $st->execute();
            $newId = (int) $db->insert_id;
            $st->close();

            $created = notes_fetch_note_row($db, $newId);
            notes_notify_ws($channelApiKey, 'created', $newId, $folderId, 'dashboard');
            notes_out([
                'success' => true,
                'message' => 'Note created.',
                'note' => $created ? notes_serialize_note($created) : null,
            ]);
        }

        if ($action === 'edit') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Note not found.', 404);
            }
            $existing = notes_require_accessible_note($db, $id, $isModView);

            $title = isset($_POST['title'])
                ? notes_single_line((string) $_POST['title'], 160)
                : (string) $existing['title'];
            if ($title === null) {
                notes_fail('Enter a title of 1 to 160 characters.');
            }

            $content = isset($_POST['content'])
                ? notes_body_text((string) $_POST['content'], 50000)
                : (string) $existing['content'];
            if ($content === null) {
                notes_fail('Note body must be valid UTF-8 and at most 50,000 characters.');
            }

            if (array_key_exists('folder_id', $_POST)) {
                $folderRes = notes_parse_folder_id($db, (string) $_POST['folder_id']);
                if (!$folderRes['ok']) {
                    notes_fail($folderRes['error']);
                }
                $folderId = $folderRes['id'];
            } else {
                $folderId = $existing['folder_id'] !== null ? (int) $existing['folder_id'] : null;
            }

            if (array_key_exists('tags', $_POST)) {
                $tagRes = notes_normalize_tags((string) $_POST['tags']);
                if (!$tagRes['ok']) {
                    notes_fail($tagRes['error']);
                }
                $tags = $tagRes['tags'];
            } else {
                $tags = (string) ($existing['tags'] ?? '');
            }

            if (array_key_exists('color', $_POST)) {
                $color = notes_hex_color((string) $_POST['color']);
                if ($color === '') {
                    notes_fail('Accent colour must be a hex code like #6366f1.');
                }
            } else {
                $color = ($existing['color'] !== null && $existing['color'] !== '') ? (string) $existing['color'] : null;
            }

            $visibility = isset($_POST['visibility']) ? trim((string) $_POST['visibility']) : (string) $existing['visibility'];
            if (!in_array($visibility, NOTES_VISIBILITIES, true)) {
                notes_fail('Invalid visibility level.');
            }
            if ($isModView && $visibility === 'private') {
                notes_fail('Moderators cannot set a note to private.', 403);
            }

            $pinned = array_key_exists('pinned', $_POST) ? (($_POST['pinned'] === '1') ? 1 : 0) : (int) $existing['pinned'];
            $archived = array_key_exists('archived', $_POST) ? (($_POST['archived'] === '1') ? 1 : 0) : (int) $existing['archived'];
            $showOnOverlay = array_key_exists('show_on_overlay', $_POST)
                ? (($_POST['show_on_overlay'] === '1') ? 1 : 0)
                : (int) $existing['show_on_overlay'];

            $st = $db->prepare(
                'UPDATE notes
                 SET folder_id = ?, title = ?, content = ?, tags = ?, color = ?, visibility = ?, pinned = ?, archived = ?, show_on_overlay = ?
                 WHERE id = ?'
            );
            $st->bind_param(
                'isssssiiii',
                $folderId,
                $title,
                $content,
                $tags,
                $color,
                $visibility,
                $pinned,
                $archived,
                $showOnOverlay,
                $id
            );
            $st->execute();
            $st->close();

            $updated = notes_fetch_note_row($db, $id);
            notes_notify_ws($channelApiKey, 'updated', $id, $folderId, 'dashboard');
            notes_out([
                'success' => true,
                'message' => 'Note saved.',
                'note' => $updated ? notes_serialize_note($updated) : null,
            ]);
        }

        if ($action === 'append') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Note not found.', 404);
            }
            notes_require_accessible_note($db, $id, $isModView);
            $text = notes_body_text((string) ($_POST['text'] ?? ''), 10000);
            if ($text === null || trim($text) === '') {
                notes_fail('Enter text of 1 to 10,000 characters to append.');
            }
            $prependTs = ($_POST['prepend_timestamp'] ?? '0') === '1';
            $addition = $prependTs ? ('[' . gmdate('H:i') . ' UTC] ' . trim($text)) : trim($text);

            $db->begin_transaction();
            try {
                $lockSql = $isModView
                    ? "SELECT content, folder_id FROM notes WHERE id = ? AND visibility IN ('mod', 'public') FOR UPDATE"
                    : 'SELECT content, folder_id FROM notes WHERE id = ? FOR UPDATE';
                $st = $db->prepare($lockSql);
                $st->bind_param('i', $id);
                $st->execute();
                $row = $st->get_result()->fetch_assoc();
                $st->close();
                if (!$row) {
                    $db->rollback();
                    notes_fail('Note not found.', 404);
                }
                $curr = (string) ($row['content'] ?? '');
                $next = $curr === '' ? $addition : (rtrim($curr, "\n") . "\n" . $addition);
                if (mb_strlen($next) > 50000) {
                    $db->rollback();
                    notes_fail('Appending would exceed the 50,000 character note limit.');
                }
                $up = $db->prepare('UPDATE notes SET content = ? WHERE id = ?');
                $up->bind_param('si', $next, $id);
                $up->execute();
                $up->close();
                $db->commit();
                $folderId = $row['folder_id'] !== null ? (int) $row['folder_id'] : null;
            } catch (Throwable $e) {
                $db->rollback();
                throw $e;
            }

            $updated = notes_fetch_note_row($db, $id);
            notes_notify_ws($channelApiKey, 'appended', $id, $folderId, 'dashboard');
            notes_out([
                'success' => true,
                'message' => 'Appended to note.',
                'note' => $updated ? notes_serialize_note($updated) : null,
            ]);
        }

        if ($action === 'delete') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Note not found.', 404);
            }
            $existing = notes_require_accessible_note($db, $id, $isModView);
            $folderId = $existing['folder_id'] !== null ? (int) $existing['folder_id'] : null;

            $st = $db->prepare('DELETE FROM notes WHERE id = ?');
            $st->bind_param('i', $id);
            $st->execute();
            $st->close();

            notes_notify_ws($channelApiKey, 'deleted', $id, $folderId, 'dashboard');
            notes_out(['success' => true, 'deleted_id' => $id, 'message' => 'Note deleted.']);
        }

        if ($action === 'toggle_pin' || $action === 'toggle_archive' || $action === 'toggle_overlay') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Note not found.', 404);
            }
            $existing = notes_require_accessible_note($db, $id, $isModView);
            $folderId = $existing['folder_id'] !== null ? (int) $existing['folder_id'] : null;

            $map = [
                'toggle_pin' => ['col' => 'pinned', 'ws' => 'pinned', 'on' => 'Note pinned.', 'off' => 'Note unpinned.'],
                'toggle_archive' => ['col' => 'archived', 'ws' => 'archived', 'on' => 'Note archived.', 'off' => 'Note restored from archive.'],
                'toggle_overlay' => ['col' => 'show_on_overlay', 'ws' => 'updated', 'on' => 'Note shown on overlay.', 'off' => 'Note hidden from overlay.'],
            ];
            $cfg = $map[$action];
            $col = $cfg['col'];
            $nextVal = array_key_exists($col, $_POST)
                ? (($_POST[$col] === '1') ? 1 : 0)
                : ((int) $existing[$col] === 1 ? 0 : 1);

            $st = $db->prepare("UPDATE notes SET $col = ? WHERE id = ?");
            $st->bind_param('ii', $nextVal, $id);
            $st->execute();
            $st->close();

            $updated = notes_fetch_note_row($db, $id);
            notes_notify_ws($channelApiKey, $cfg['ws'], $id, $folderId, 'dashboard');
            notes_out([
                'success' => true,
                'message' => $nextVal === 1 ? $cfg['on'] : $cfg['off'],
                'note' => $updated ? notes_serialize_note($updated) : null,
            ]);
        }

        if ($action === 'add_folder') {
            $name = notes_single_line((string) ($_POST['name'] ?? ''), 100);
            if ($name === null) {
                notes_fail('Enter a folder name of 1 to 100 characters.');
            }
            $color = notes_hex_color(isset($_POST['color']) ? (string) $_POST['color'] : null);
            if ($color === '') {
                notes_fail('Folder colour must be a hex code like #6366f1.');
            }
            $sortRaw = trim((string) ($_POST['sort_order'] ?? '0'));
            $sortOrder = preg_match('/^-?\d{1,6}$/', $sortRaw) ? (int) $sortRaw : 0;

            $dup = $db->prepare('SELECT 1 FROM note_folders WHERE LOWER(name) = LOWER(?) LIMIT 1');
            $dup->bind_param('s', $name);
            $dup->execute();
            $taken = $dup->get_result()->num_rows > 0;
            $dup->close();
            if ($taken) {
                notes_fail('A folder with that name already exists.', 409);
            }

            $st = $db->prepare('INSERT INTO note_folders (name, color, sort_order) VALUES (?, ?, ?)');
            $st->bind_param('ssi', $name, $color, $sortOrder);
            $st->execute();
            $newId = (int) $db->insert_id;
            $st->close();

            $folder = notes_fetch_folder($db, $newId, $isModView);
            notes_notify_ws($channelApiKey, 'folder_created', null, $newId, 'dashboard');
            notes_out(['success' => true, 'message' => 'Folder added.', 'folder' => $folder]);
        }

        if ($action === 'edit_folder') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Folder not found.', 404);
            }
            $existing = notes_fetch_folder($db, $id, $isModView);
            if (!$existing) {
                notes_fail('Folder not found.', 404);
            }

            $name = isset($_POST['name'])
                ? notes_single_line((string) $_POST['name'], 100)
                : $existing['name'];
            if ($name === null) {
                notes_fail('Enter a folder name of 1 to 100 characters.');
            }

            $dup = $db->prepare('SELECT 1 FROM note_folders WHERE LOWER(name) = LOWER(?) AND id <> ? LIMIT 1');
            $dup->bind_param('si', $name, $id);
            $dup->execute();
            $taken = $dup->get_result()->num_rows > 0;
            $dup->close();
            if ($taken) {
                notes_fail('A folder with that name already exists.', 409);
            }

            if (array_key_exists('color', $_POST)) {
                $color = notes_hex_color((string) $_POST['color']);
                if ($color === '') {
                    notes_fail('Folder colour must be a hex code like #6366f1.');
                }
            } else {
                $color = $existing['color'];
            }

            if (array_key_exists('sort_order', $_POST)) {
                $sortRaw = trim((string) $_POST['sort_order']);
                if (!preg_match('/^-?\d{1,6}$/', $sortRaw)) {
                    notes_fail('Sort order must be a whole number.');
                }
                $sortOrder = (int) $sortRaw;
            } else {
                $sortOrder = (int) $existing['sort_order'];
            }

            $st = $db->prepare('UPDATE note_folders SET name = ?, color = ?, sort_order = ? WHERE id = ?');
            $st->bind_param('ssii', $name, $color, $sortOrder, $id);
            $st->execute();
            $st->close();

            $folder = notes_fetch_folder($db, $id, $isModView);
            notes_notify_ws($channelApiKey, 'folder_updated', null, $id, 'dashboard');
            notes_out(['success' => true, 'message' => 'Folder updated.', 'folder' => $folder]);
        }

        if ($action === 'delete_folder') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Folder not found.', 404);
            }
            $existing = notes_fetch_folder($db, $id, $isModView);
            if (!$existing) {
                notes_fail('Folder not found.', 404);
            }

            $db->begin_transaction();
            try {
                $up = $db->prepare('UPDATE notes SET folder_id = NULL WHERE folder_id = ?');
                $up->bind_param('i', $id);
                $up->execute();
                $up->close();

                $del = $db->prepare('DELETE FROM note_folders WHERE id = ?');
                $del->bind_param('i', $id);
                $del->execute();
                $del->close();

                $db->commit();
            } catch (Throwable $e) {
                $db->rollback();
                throw $e;
            }

            notes_notify_ws($channelApiKey, 'folder_deleted', null, $id, 'dashboard');
            notes_out(['success' => true, 'deleted_id' => $id, 'message' => 'Folder removed. Its notes are now unfiled.']);
        }

        if ($action === 'save_obs') {
            $font = notes_canonical_font((string) ($_POST['font'] ?? ''));
            if ($font === null) {
                notes_fail('Choose a supported font.');
            }
            $fontSizeRaw = trim((string) ($_POST['font_size'] ?? ''));
            if (!preg_match('/^\d{1,2}$/', $fontSizeRaw) || (int) $fontSizeRaw < 10 || (int) $fontSizeRaw > 64) {
                notes_fail('Font size must be 10 to 64.');
            }
            $fontSize = (int) $fontSizeRaw;

            $textColor = notes_hex_color((string) ($_POST['text_color'] ?? ''));
            $bgColor = notes_hex_color((string) ($_POST['bg_color'] ?? ''));
            $accentColor = notes_hex_color((string) ($_POST['accent_color'] ?? ''));
            if (!$textColor || !$bgColor || !$accentColor) {
                notes_fail('Text, background and accent colours must be valid hex codes like #ffffff.');
            }

            $bgOpacityRaw = trim((string) ($_POST['bg_opacity'] ?? ''));
            if (!preg_match('/^\d{1,3}$/', $bgOpacityRaw) || (int) $bgOpacityRaw < 0 || (int) $bgOpacityRaw > 100) {
                notes_fail('Background opacity must be 0 to 100.');
            }
            $bgOpacity = (int) $bgOpacityRaw;

            $maxWidthRaw = trim((string) ($_POST['max_width'] ?? ''));
            if (!preg_match('/^\d{3,4}$/', $maxWidthRaw) || (int) $maxWidthRaw < 240 || (int) $maxWidthRaw > 1200) {
                notes_fail('Max width must be 240 to 1200 px.');
            }
            $maxWidth = (int) $maxWidthRaw;

            $cycleRaw = trim((string) ($_POST['cycle_seconds'] ?? '0'));
            if (!preg_match('/^\d{1,4}$/', $cycleRaw) || (int) $cycleRaw < 0 || (int) $cycleRaw > 3600) {
                notes_fail('Cycle interval must be 0 to 3600 seconds.');
            }
            $cycleSeconds = (int) $cycleRaw;

            $shadow = ($_POST['shadow'] ?? '1') === '1' ? 1 : 0;
            $bold = ($_POST['bold'] ?? '0') === '1' ? 1 : 0;
            $showTitle = ($_POST['show_title'] ?? '1') === '1' ? 1 : 0;
            $showTags = ($_POST['show_tags'] ?? '0') === '1' ? 1 : 0;

            $st = $db->prepare(
                'INSERT INTO notes_obs_settings
                    (id, font, font_size, text_color, bg_color, bg_opacity, accent_color, max_width, shadow, bold, show_title, show_tags, cycle_seconds)
                 VALUES (1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE
                    font = VALUES(font),
                    font_size = VALUES(font_size),
                    text_color = VALUES(text_color),
                    bg_color = VALUES(bg_color),
                    bg_opacity = VALUES(bg_opacity),
                    accent_color = VALUES(accent_color),
                    max_width = VALUES(max_width),
                    shadow = VALUES(shadow),
                    bold = VALUES(bold),
                    show_title = VALUES(show_title),
                    show_tags = VALUES(show_tags),
                    cycle_seconds = VALUES(cycle_seconds)'
            );
            $st->bind_param(
                'sissisiiiiii',
                $font,
                $fontSize,
                $textColor,
                $bgColor,
                $bgOpacity,
                $accentColor,
                $maxWidth,
                $shadow,
                $bold,
                $showTitle,
                $showTags,
                $cycleSeconds
            );
            $st->execute();
            $st->close();

            notes_notify_ws($channelApiKey, 'overlay_settings_updated', null, null, 'dashboard');
            notes_out([
                'success' => true,
                'message' => 'Overlay settings saved.',
                'settings' => [
                    'font' => $font,
                    'font_size' => $fontSize,
                    'text_color' => $textColor,
                    'bg_color' => $bgColor,
                    'bg_opacity' => $bgOpacity,
                    'accent_color' => $accentColor,
                    'max_width' => $maxWidth,
                    'shadow' => $shadow === 1,
                    'bold' => $bold === 1,
                    'show_title' => $showTitle === 1,
                    'show_tags' => $showTags === 1,
                    'cycle_seconds' => $cycleSeconds,
                ],
            ]);
        }

        if ($action === 'send_to_todo') {
            $id = notes_pos_int('id');
            if ($id === 0) {
                notes_fail('Note not found.', 404);
            }
            $note = notes_require_accessible_note($db, $id, $isModView);

            $rawObjective = trim((string) ($_POST['objective'] ?? ''));
            if ($rawObjective === '') {
                $rawObjective = (string) $note['title'];
            }
            $rawObjective = preg_replace('/[\r\n\t]+/', ' ', $rawObjective);
            $rawObjective = preg_replace('/[\x00-\x1F\x7F]/u', '', (string) $rawObjective);
            $rawObjective = trim((string) $rawObjective);
            if ($rawObjective === '') {
                notes_fail('Enter a task of 1 to 255 characters.');
            }
            if (mb_strlen($rawObjective) > 255) {
                $rawObjective = mb_substr($rawObjective, 0, 255);
            }

            $catId = notes_pos_int('category');
            if ($catId > 0) {
                $chk = $db->prepare('SELECT 1 FROM categories WHERE id = ? LIMIT 1');
                $chk->bind_param('i', $catId);
                $chk->execute();
                $exists = $chk->get_result()->num_rows > 0;
                $chk->close();
                if (!$exists) {
                    $catId = 0;
                }
            }
            if ($catId === 0) {
                $r = $db->query('SELECT id FROM categories ORDER BY id ASC LIMIT 1');
                $row = $r ? $r->fetch_assoc() : null;
                if ($r) {
                    $r->free();
                }
                if ($row) {
                    $catId = (int) $row['id'];
                } else {
                    $db->query("INSERT INTO categories (id, category) VALUES (1, 'Default')");
                    $catId = 1;
                }
            }

            $defaultPrivate = ((string) $note['visibility'] === 'public') ? '0' : '1';
            $private = ($_POST['private'] ?? $defaultPrivate) === '1' ? 1 : 0;

            $st = $db->prepare("INSERT INTO todos (objective, category, created_at, updated_at, completed, private) VALUES (?, ?, NOW(), NOW(), 'No', ?)");
            $st->bind_param('sii', $rawObjective, $catId, $private);
            $st->execute();
            $todoId = (int) $db->insert_id;
            $st->close();

            notes_out([
                'success' => true,
                'message' => 'Added to To-Do List.',
                'todo_id' => $todoId,
            ]);
        }
    } catch (Throwable $e) {
        error_log('beta notes ' . $action . ': ' . $e->getMessage());
        if (notes_is_missing_table($e)) {
            notes_fail('Notes tables are not initialized yet. Please reload the page.', 503);
        }
        notes_fail('Something went wrong. Please try again.');
    }
    notes_fail('Unknown action.', 400);
}

$folders = [];
$notes = [];
$overlaySettings = NOTES_DEFAULT_OBS;
$todoCategories = [];

try {
    $visFilter = $isModView ? " AND n.visibility IN ('mod', 'public')" : '';
    $folderSql = "SELECT f.id, f.name, f.color, f.sort_order,
                         UNIX_TIMESTAMP(f.created_at) AS created_at_ts,
                         UNIX_TIMESTAMP(f.updated_at) AS updated_at_ts,
                         COUNT(n.id) AS note_count
                  FROM note_folders f
                  LEFT JOIN notes n ON n.folder_id = f.id AND n.archived = 0$visFilter
                  GROUP BY f.id
                  ORDER BY f.sort_order ASC, f.id ASC";
    $fRes = $db->query($folderSql);
    if ($fRes) {
        while ($row = $fRes->fetch_assoc()) {
            $folders[] = notes_serialize_folder($row);
        }
        $fRes->free();
    }

    $noteWhere = $isModView ? "WHERE n.visibility IN ('mod', 'public')" : '';
    $noteSql = "SELECT n.id, n.folder_id, f.name AS folder_name, n.title, n.content, n.tags, n.color,
                       n.visibility, n.pinned, n.archived, n.show_on_overlay, n.author_name, n.author_source,
                       UNIX_TIMESTAMP(n.created_at) AS created_at_ts,
                       UNIX_TIMESTAMP(n.updated_at) AS updated_at_ts
                FROM notes n
                LEFT JOIN note_folders f ON f.id = n.folder_id
                $noteWhere
                ORDER BY n.pinned DESC, n.updated_at DESC, n.id DESC";
    $nRes = $db->query($noteSql);
    if ($nRes) {
        while ($row = $nRes->fetch_assoc()) {
            $notes[] = notes_serialize_note($row);
        }
        $nRes->free();
    }

    $obsRes = $db->query('SELECT font, font_size, text_color, bg_color, bg_opacity, accent_color, max_width, shadow, bold, show_title, show_tags, cycle_seconds FROM notes_obs_settings WHERE id = 1 LIMIT 1');
    $obs = $obsRes ? $obsRes->fetch_assoc() : null;
    if ($obsRes) {
        $obsRes->free();
    }
    if ($obs) {
        $overlaySettings = [
            'font' => (string) ($obs['font'] ?? 'Arial'),
            'font_size' => (int) ($obs['font_size'] ?? 18),
            'text_color' => (string) ($obs['text_color'] ?? '#ffffff'),
            'bg_color' => (string) ($obs['bg_color'] ?? '#111827'),
            'bg_opacity' => (int) ($obs['bg_opacity'] ?? 80),
            'accent_color' => (string) ($obs['accent_color'] ?? '#6366f1'),
            'max_width' => (int) ($obs['max_width'] ?? 480),
            'shadow' => (int) ($obs['shadow'] ?? 1) === 1,
            'bold' => (int) ($obs['bold'] ?? 0) === 1,
            'show_title' => (int) ($obs['show_title'] ?? 1) === 1,
            'show_tags' => (int) ($obs['show_tags'] ?? 0) === 1,
            'cycle_seconds' => (int) ($obs['cycle_seconds'] ?? 0),
        ];
    }

    try {
        $cRes = $db->query('SELECT id, category FROM categories ORDER BY id ASC');
        if ($cRes) {
            while ($cRow = $cRes->fetch_assoc()) {
                $todoCategories[] = ['id' => (int) $cRow['id'], 'name' => (string) $cRow['category']];
            }
            $cRes->free();
        }
    } catch (Throwable $e) {
        // Optional helper list for Send to To-Do modal; ignore if categories table absent.
    }
} catch (Throwable $e) {
    if (notes_is_missing_table($e)) {
        notes_out([
            'success' => true,
            'is_mod_view' => $isModView,
            'actor_name' => $actorName,
            'folders' => [],
            'notes' => [],
            'overlay_settings' => NOTES_DEFAULT_OBS,
            'todo_categories' => [],
        ]);
    }
    error_log('beta notes list: ' . $e->getMessage());
    notes_fail('Could not load your notes.');
}

notes_out([
    'success' => true,
    'is_mod_view' => $isModView,
    'actor_name' => $actorName,
    'folders' => $folders,
    'notes' => $notes,
    'overlay_settings' => $overlaySettings,
    'todo_categories' => $todoCategories,
]);
