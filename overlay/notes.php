<?php
ob_start();
include '/var/www/config/database.php';

/**
 * Default OBS overlay display settings matching notes_obs_settings schema.
 */
function notes_overlay_default_settings(): array
{
    return [
        'font' => 'Arial',
        'font_size' => 18,
        'text_color' => '#ffffff',
        'bg_color' => '#111827',
        'bg_opacity' => 80,
        'accent_color' => '#6366f1',
        'max_width' => 480,
        'shadow' => 1,
        'bold' => 0,
        'show_title' => 1,
        'show_tags' => 0,
        'cycle_seconds' => 0,
    ];
}

function notes_overlay_allowed_fonts(): array
{
    $fonts = [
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
    $map = [];
    foreach ($fonts as $font) {
        $map[strtolower($font)] = $font;
    }
    return $map;
}

function notes_overlay_sanitize_hex(?string $raw, ?string $fallback): ?string
{
    if ($raw === null) {
        return $fallback;
    }
    $trimmed = trim($raw);
    if (preg_match('/^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/', $trimmed)) {
        return strtolower($trimmed);
    }
    return $fallback;
}

function notes_overlay_clamp_int($raw, int $min, int $max, int $fallback): int
{
    if ($raw === null || $raw === '' || !is_numeric($raw)) {
        return $fallback;
    }
    $val = (int) $raw;
    if ($val < $min) {
        return $min;
    }
    if ($val > $max) {
        return $max;
    }
    return $val;
}

function notes_overlay_sanitize_settings(?array $row): array
{
    $defaults = notes_overlay_default_settings();
    if (!$row) {
        return $defaults;
    }

    $allowed_fonts = notes_overlay_allowed_fonts();
    $font_key = strtolower(trim((string) ($row['font'] ?? '')));
    $font = $allowed_fonts[$font_key] ?? $defaults['font'];

    return [
        'font' => $font,
        'font_size' => notes_overlay_clamp_int($row['font_size'] ?? null, 10, 64, $defaults['font_size']),
        'text_color' => notes_overlay_sanitize_hex($row['text_color'] ?? null, $defaults['text_color']),
        'bg_color' => notes_overlay_sanitize_hex($row['bg_color'] ?? null, $defaults['bg_color']),
        'bg_opacity' => notes_overlay_clamp_int($row['bg_opacity'] ?? null, 0, 100, $defaults['bg_opacity']),
        'accent_color' => notes_overlay_sanitize_hex($row['accent_color'] ?? null, $defaults['accent_color']),
        'max_width' => notes_overlay_clamp_int($row['max_width'] ?? null, 240, 1200, $defaults['max_width']),
        'shadow' => isset($row['shadow']) ? ((int) $row['shadow'] ? 1 : 0) : $defaults['shadow'],
        'bold' => isset($row['bold']) ? ((int) $row['bold'] ? 1 : 0) : $defaults['bold'],
        'show_title' => isset($row['show_title']) ? ((int) $row['show_title'] ? 1 : 0) : $defaults['show_title'],
        'show_tags' => isset($row['show_tags']) ? ((int) $row['show_tags'] ? 1 : 0) : $defaults['show_tags'],
        'cycle_seconds' => notes_overlay_clamp_int($row['cycle_seconds'] ?? null, 0, 3600, $defaults['cycle_seconds']),
    ];
}

function notes_overlay_table_exists(mysqli $db, string $table_name): bool
{
    try {
        $stmt = $db->prepare("SHOW TABLES LIKE ?");
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param("s", $table_name);
        $stmt->execute();
        $res = $stmt->get_result();
        $exists = $res && $res->num_rows > 0;
        $stmt->close();
        return $exists;
    } catch (Throwable $e) {
        return false;
    }
}

function notes_overlay_parse_tags(?string $raw): array
{
    if ($raw === null || trim($raw) === '') {
        return [];
    }
    $parts = explode(',', $raw);
    $tags = [];
    foreach ($parts as $part) {
        $cleaned = trim($part);
        if ($cleaned !== '' && !in_array($cleaned, $tags, true)) {
            $tags[] = $cleaned;
        }
    }
    return $tags;
}

$is_json = isset($_GET['format']) && strtolower((string) $_GET['format']) === 'json';
$theme = isset($_GET['theme']) && $_GET['theme'] === 'true';

$error_html = '';
$error_text = '';
$http_status = 200;
$username = '';
$notes = [];
$settings = notes_overlay_default_settings();

$note_id_filter = null;
$folder_filter_mode = 'all'; // 'all' | 'id' | 'unfiled' | 'invalid'
$folder_id_filter = null;

if (isset($_GET['id']) && $_GET['id'] !== '') {
    $raw_id = trim((string) $_GET['id']);
    if (ctype_digit($raw_id) && (int) $raw_id > 0) {
        $note_id_filter = (int) $raw_id;
    } else {
        $note_id_filter = -1;
    }
}

if (isset($_GET['folder']) && $_GET['folder'] !== '') {
    $raw_folder = trim((string) $_GET['folder']);
    if (strtolower($raw_folder) === 'unfiled' || $raw_folder === '0') {
        $folder_filter_mode = 'unfiled';
    } elseif (ctype_digit($raw_folder) && (int) $raw_folder > 0) {
        $folder_filter_mode = 'id';
        $folder_id_filter = (int) $raw_folder;
    } else {
        $folder_filter_mode = 'invalid';
    }
}

$primary_db_name = 'website';
mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$conn = null;
$user_db = null;

try {
    $conn = new mysqli($db_servername, $db_username, $db_password, $primary_db_name);
    $conn->set_charset('utf8mb4');
} catch (Throwable $e) {
    $http_status = 500;
    $error_text = 'Connection to primary database failed.';
    $error_html = '<p>Connection to primary database failed.</p>';
}

if (!$error_html) {
    $api_key = trim((string) ($_GET['code'] ?? ''));
    if ($api_key !== '') {
        try {
            $stmt = $conn->prepare("SELECT id, username FROM users WHERE api_key = ? LIMIT 1");
            $stmt->bind_param("s", $api_key);
            $stmt->execute();
            $result = $stmt->get_result();
            $user = $result ? $result->fetch_assoc() : null;
            $stmt->close();

            if ($user && !empty($user['username'])) {
                $username = (string) $user['username'];
            } else {
                $http_status = 401;
                $error_text = 'Invalid API key.';
                $error_html = '<p><strong>Invalid API key.</strong></p>'
                    . '<p>Get your API Key from your <a href="https://dashboard.botofthespecter.com/profile.php" target="_blank" rel="noopener noreferrer">BotOfTheSpecter profile</a>.</p>'
                    . '<p>Usage: <code>notes.php?code=API_KEY</code></p>'
                    . '<p>Optional filters: <code>&amp;id=NOTE_ID</code>, <code>&amp;folder=FOLDER_ID</code>, <code>&amp;theme=true</code></p>';
            }
        } catch (Throwable $e) {
            $http_status = 500;
            $error_text = 'Failed to validate API key.';
            $error_html = '<p>Unable to validate API key right now.</p>';
        }
    } else {
        $http_status = 400;
        $error_text = 'Missing API key.';
        $error_html = '<p><strong>Please provide your API key in the URL:</strong> <code>notes.php?code=API_KEY</code></p>'
            . '<p>Get your API Key from your <a href="https://dashboard.botofthespecter.com/profile.php" target="_blank" rel="noopener noreferrer">BotOfTheSpecter profile</a>.</p>'
            . '<p>Optional filters: <code>&amp;id=NOTE_ID</code> (pin a single note), <code>&amp;folder=FOLDER_ID</code> (scope to a folder), <code>&amp;theme=true</code> (preview framing)</p>';
    }
}

if ($conn instanceof mysqli) {
    try {
        $conn->close();
    } catch (Throwable $e) {
        // ignore close errors
    }
}

if (!$error_html && $username !== '') {
    try {
        $user_db = new mysqli($db_servername, $db_username, $db_password, $username);
        $user_db->set_charset('utf8mb4');
    } catch (Throwable $e) {
        $http_status = 500;
        $error_text = 'Connection to user database failed.';
        $error_html = '<p>Connection to user database failed.</p>';
    }
}

if (!$error_html && $user_db instanceof mysqli) {
    // Load notes_obs_settings with clean defaults if table/row does not exist yet.
    if (notes_overlay_table_exists($user_db, 'notes_obs_settings')) {
        try {
            $stmt = $user_db->prepare(
                "SELECT font, font_size, text_color, bg_color, bg_opacity, accent_color,
                        max_width, shadow, bold, show_title, show_tags, cycle_seconds
                 FROM notes_obs_settings
                 WHERE id = 1
                 LIMIT 1"
            );
            $stmt->execute();
            $res = $stmt->get_result();
            $settings_row = $res ? $res->fetch_assoc() : null;
            $stmt->close();
            $settings = notes_overlay_sanitize_settings($settings_row ?: null);
        } catch (Throwable $e) {
            $settings = notes_overlay_default_settings();
        }
    }

    // Load overlay-enabled notes if table exists and filter parameters are valid.
    $should_query_notes = ($note_id_filter !== -1) && ($folder_filter_mode !== 'invalid');
    if ($should_query_notes && notes_overlay_table_exists($user_db, 'notes')) {
        try {
            $has_folders = notes_overlay_table_exists($user_db, 'note_folders');
            $select_fields = $has_folders
                ? "n.id, n.folder_id, n.title, n.content, n.tags, n.color, n.pinned, n.updated_at, f.name AS folder_name, f.color AS folder_color"
                : "n.id, n.folder_id, n.title, n.content, n.tags, n.color, n.pinned, n.updated_at, NULL AS folder_name, NULL AS folder_color";
            $join_clause = $has_folders ? " LEFT JOIN note_folders f ON f.id = n.folder_id " : " ";

            $where = ["n.show_on_overlay = 1", "n.archived = 0"];
            $types = '';
            $params = [];

            if ($note_id_filter !== null) {
                $where[] = "n.id = ?";
                $types .= 'i';
                $params[] = $note_id_filter;
            }
            if ($folder_filter_mode === 'id' && $folder_id_filter !== null) {
                $where[] = "n.folder_id = ?";
                $types .= 'i';
                $params[] = $folder_id_filter;
            } elseif ($folder_filter_mode === 'unfiled') {
                $where[] = "n.folder_id IS NULL";
            }

            $sql = "SELECT $select_fields FROM notes n"
                . $join_clause
                . "WHERE " . implode(" AND ", $where)
                . " ORDER BY n.pinned DESC, n.updated_at DESC, n.id DESC";

            $stmt = $user_db->prepare($sql);
            if ($types !== '') {
                $stmt->bind_param($types, ...$params);
            }
            $stmt->execute();
            $res = $stmt->get_result();
            while ($row = $res->fetch_assoc()) {
                $notes[] = [
                    'id' => (int) $row['id'],
                    'folder_id' => $row['folder_id'] !== null ? (int) $row['folder_id'] : null,
                    'folder_name' => $row['folder_name'] !== null ? (string) $row['folder_name'] : null,
                    'folder_color' => notes_overlay_sanitize_hex($row['folder_color'] ?? null, null),
                    'title' => (string) ($row['title'] ?? ''),
                    'content' => (string) ($row['content'] ?? ''),
                    'tags' => notes_overlay_parse_tags($row['tags'] ?? ''),
                    'color' => notes_overlay_sanitize_hex($row['color'] ?? null, null),
                    'pinned' => !empty($row['pinned']) ? 1 : 0,
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                ];
            }
            $stmt->close();
        } catch (Throwable $e) {
            $notes = [];
        }
    }
}

if ($user_db instanceof mysqli) {
    try {
        $user_db->close();
    } catch (Throwable $e) {
        // ignore close errors
    }
}

if ($is_json) {
    ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    if ($error_html) {
        http_response_code($http_status >= 400 ? $http_status : 400);
        echo json_encode([
            'success' => false,
            'error' => $error_text !== '' ? $error_text : 'Unable to load notes.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        echo json_encode([
            'success' => true,
            'notes' => $notes,
            'settings' => $settings,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
    exit;
}

ob_end_flush();
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>OBS Notes Overlay - BotOfTheSpecter</title>
    <link rel="stylesheet" href="index.css?v=<?php echo filemtime(__DIR__ . '/index.css'); ?>">
    <style>
        :root {
            --notes-font-family: "Arial", sans-serif;
            --notes-font-size: 18px;
            --notes-text-color: #ffffff;
            --notes-bg-rgba: rgba(17, 24, 39, 0.8);
            --notes-accent-color: #6366f1;
            --notes-max-width: 480px;
            --notes-text-shadow: 0 1px 4px rgba(0, 0, 0, 0.85);
            --notes-card-shadow: 0 10px 28px rgba(0, 0, 0, 0.38);
            --notes-body-weight: 400;
        }

        html, body {
            margin: 0;
            padding: 0;
            background: transparent;
            overflow-x: hidden;
        }

        body {
            font-family: var(--notes-font-family);
            color: var(--notes-text-color);
            padding: 12px;
            box-sizing: border-box;
        }

        .notes-overlay-theme-box {
            display: inline-block;
            width: 100%;
            max-width: calc(var(--notes-max-width) + 32px);
            padding: 16px;
            border-radius: 14px;
            background:
                linear-gradient(135deg, rgba(15, 23, 42, 0.82), rgba(30, 41, 59, 0.78));
            border: 1px solid rgba(255, 255, 255, 0.16);
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.45);
            box-sizing: border-box;
        }

        .notes-viewport {
            width: 100%;
            max-width: var(--notes-max-width);
            display: flex;
            flex-direction: column;
            gap: 12px;
        }

        .note-card {
            position: relative;
            background: var(--notes-bg-rgba);
            color: var(--notes-text-color);
            font-family: var(--notes-font-family);
            font-size: var(--notes-font-size);
            border-radius: 10px;
            border: 1px solid rgba(255, 255, 255, 0.12);
            border-left: 4px solid var(--note-card-accent, var(--notes-accent-color));
            padding: 14px 18px;
            box-shadow: var(--notes-card-shadow);
            text-shadow: var(--notes-text-shadow);
            box-sizing: border-box;
            word-wrap: break-word;
            overflow-wrap: anywhere;
            transition: opacity 0.35s ease, transform 0.35s ease;
        }

        .note-card.is-fading-out {
            opacity: 0;
            transform: translateY(4px);
        }

        .note-header {
            display: flex;
            align-items: flex-start;
            justify-content: space-between;
            gap: 10px;
            margin-bottom: 8px;
            padding-bottom: 6px;
            border-bottom: 1px solid rgba(255, 255, 255, 0.12);
        }

        .note-header-main {
            display: flex;
            align-items: center;
            flex-wrap: wrap;
            gap: 8px;
            min-width: 0;
            flex: 1 1 auto;
        }

        .note-title {
            margin: 0;
            font-size: 1.15em;
            font-weight: 700;
            line-height: 1.25;
            color: inherit;
        }

        .note-pin-badge {
            display: inline-flex;
            align-items: center;
            gap: 4px;
            font-size: 0.65em;
            font-weight: 700;
            letter-spacing: 0.04em;
            text-transform: uppercase;
            padding: 2px 7px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.12);
            border: 1px solid var(--note-card-accent, var(--notes-accent-color));
            line-height: 1.3;
            flex-shrink: 0;
        }

        .note-folder-pill {
            display: inline-flex;
            align-items: center;
            font-size: 0.68em;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.16);
            line-height: 1.3;
            flex-shrink: 0;
        }

        .note-cycle-badge {
            font-size: 0.68em;
            font-weight: 600;
            opacity: 0.8;
            padding: 2px 7px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.08);
            flex-shrink: 0;
            white-space: nowrap;
        }

        .note-cycle-footer {
            display: flex;
            justify-content: flex-end;
            margin-top: 8px;
        }

        .note-body {
            font-weight: var(--notes-body-weight);
            line-height: 1.45;
        }

        .note-body > :first-child {
            margin-top: 0;
        }

        .note-body > :last-child {
            margin-bottom: 0;
        }

        .note-body h1,
        .note-body h2,
        .note-body h3,
        .note-body h4,
        .note-body h5,
        .note-body h6 {
            margin: 0.55em 0 0.25em;
            line-height: 1.25;
            font-weight: 700;
        }

        .note-body h1 { font-size: 1.35em; }
        .note-body h2 { font-size: 1.22em; }
        .note-body h3 { font-size: 1.12em; }
        .note-body h4 { font-size: 1.04em; }
        .note-body h5,
        .note-body h6 { font-size: 0.96em; opacity: 0.92; }

        .note-body p {
            margin: 0.4em 0;
        }

        .note-body ul,
        .note-body ol {
            margin: 0.4em 0;
            padding-left: 1.35em;
        }

        .note-body li {
            margin: 0.2em 0;
        }

        .note-body ul.note-task-list {
            list-style: none;
            padding-left: 0.2em;
        }

        .note-task-item {
            display: flex;
            align-items: flex-start;
            gap: 0.5em;
        }

        .note-checkbox {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            width: 1.05em;
            height: 1.05em;
            margin-top: 0.18em;
            border-radius: 4px;
            border: 2px solid var(--note-card-accent, var(--notes-accent-color));
            background: rgba(0, 0, 0, 0.2);
            font-size: 0.8em;
            line-height: 1;
            flex-shrink: 0;
        }

        .note-checkbox.is-checked {
            background: var(--note-card-accent, var(--notes-accent-color));
            color: #ffffff;
        }

        .note-task-item.is-checked .note-task-text {
            text-decoration: line-through;
            opacity: 0.72;
        }

        .note-body code {
            font-family: "JetBrains Mono", "Fira Code", "Courier New", monospace;
            font-size: 0.88em;
            padding: 0.1em 0.38em;
            border-radius: 5px;
            background: rgba(255, 255, 255, 0.13);
            text-shadow: none;
        }

        .note-body pre {
            margin: 0.5em 0;
            padding: 10px 12px;
            border-radius: 8px;
            background: rgba(0, 0, 0, 0.35);
            border: 1px solid rgba(255, 255, 255, 0.12);
            overflow-x: auto;
            text-shadow: none;
        }

        .note-body pre code {
            padding: 0;
            background: transparent;
            white-space: pre-wrap;
            word-break: break-word;
            font-size: 0.85em;
        }

        .note-body blockquote {
            margin: 0.45em 0;
            padding: 0.2em 0 0.2em 0.85em;
            border-left: 3px solid var(--note-card-accent, var(--notes-accent-color));
            opacity: 0.92;
        }

        .note-body hr {
            border: 0;
            border-top: 1px solid rgba(255, 255, 255, 0.2);
            margin: 0.65em 0;
        }

        .note-body a {
            color: var(--note-card-accent, var(--notes-accent-color));
            text-decoration: underline;
            text-underline-offset: 2px;
        }

        .note-tags {
            display: flex;
            flex-wrap: wrap;
            gap: 6px;
            margin-top: 10px;
            padding-top: 8px;
            border-top: 1px solid rgba(255, 255, 255, 0.1);
        }

        .note-tag {
            font-size: 0.72em;
            font-weight: 600;
            padding: 2px 8px;
            border-radius: 999px;
            background: rgba(255, 255, 255, 0.1);
            border: 1px solid rgba(255, 255, 255, 0.14);
            opacity: 0.92;
        }

        .notes-empty-preview {
            background: var(--notes-bg-rgba);
            color: var(--notes-text-color);
            font-family: var(--notes-font-family);
            font-size: var(--notes-font-size);
            border-radius: 10px;
            border: 1px dashed rgba(255, 255, 255, 0.28);
            border-left: 4px solid var(--notes-accent-color);
            padding: 14px 18px;
            opacity: 0.9;
        }

        .notes-setup-card {
            max-width: 600px;
            background: rgba(17, 24, 39, 0.94);
            color: #f8fafc;
            border: 1px solid rgba(255, 255, 255, 0.18);
            border-left: 4px solid #6366f1;
            border-radius: 12px;
            padding: 18px 22px;
            font-family: "Inter", "Segoe UI", Arial, sans-serif;
            font-size: 15px;
            line-height: 1.5;
            box-shadow: 0 12px 32px rgba(0, 0, 0, 0.45);
        }

        .notes-setup-card h1 {
            margin: 0 0 8px;
            font-size: 18px;
            color: #ffffff;
        }

        .notes-setup-card p {
            margin: 8px 0;
        }

        .notes-setup-card a {
            color: #a5b4fc;
        }

        .notes-setup-card code {
            background: rgba(255, 255, 255, 0.1);
            padding: 2px 6px;
            border-radius: 4px;
            font-family: "Courier New", monospace;
            font-size: 0.92em;
        }
    </style>
</head>
<body>
<?php if ($theme): ?><div class="notes-overlay-theme-box"><?php endif; ?>
<?php if ($error_html): ?>
    <div class="notes-setup-card" id="notesSetupCard">
        <h1>OBS Notes Overlay</h1>
        <?php echo $error_html; ?>
    </div>
<?php else: ?>
    <div id="notesViewport" class="notes-viewport" aria-live="polite"></div>
<?php endif; ?>
<?php if ($theme): ?></div><?php endif; ?>

<script src="https://cdn.socket.io/4.8.3/socket.io.min.js"></script>
<script src="js/specter-ws.js?v=<?php echo filemtime(__DIR__ . '/js/specter-ws.js'); ?>"></script>
<script>
(function () {
    'use strict';

    var INITIAL_STATE = <?php echo json_encode([
        'username' => $username,
        'hasError' => $error_html !== '',
        'theme' => $theme,
        'notes' => $notes,
        'settings' => $settings,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;

    var GENERIC_FONTS = {
        'sans-serif': true,
        'serif': true,
        'monospace': true,
        'system-ui': true
    };

    var GOOGLE_FONT_URLS = {
        'Inter': 'https://fonts.googleapis.com/css2?family=Inter:wght@400;600;700&display=swap',
        'Roboto': 'https://fonts.googleapis.com/css2?family=Roboto:wght@400;700&display=swap',
        'Open Sans': 'https://fonts.googleapis.com/css2?family=Open+Sans:wght@400;700&display=swap',
        'Lato': 'https://fonts.googleapis.com/css2?family=Lato:wght@400;700&display=swap',
        'Montserrat': 'https://fonts.googleapis.com/css2?family=Montserrat:wght@400;700&display=swap',
        'Poppins': 'https://fonts.googleapis.com/css2?family=Poppins:wght@400;700&display=swap',
        'JetBrains Mono': 'https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@400;700&display=swap',
        'Fira Code': 'https://fonts.googleapis.com/css2?family=Fira+Code:wght@400;700&display=swap'
    };

    var state = {
        notes: Array.isArray(INITIAL_STATE.notes) ? INITIAL_STATE.notes : [],
        settings: INITIAL_STATE.settings || {},
        activeIndex: 0,
        cycleTimer: null,
        fadeTimer: null,
        refreshDebounce: null,
        fetchSeq: 0
    };

    function showOverlayError(message, type) {
        var banner = document.getElementById('overlayErrorBanner');
        if (!banner) {
            banner = document.createElement('div');
            banner.id = 'overlayErrorBanner';
            document.body.appendChild(banner);
        }
        banner.textContent = message;
        banner.className = 'overlay-error-banner ' + (type === 'warn' ? 'overlay-error-banner-warn' : 'overlay-error-banner-danger');
        banner.style.display = 'block';
        if (type === 'warn') {
            clearTimeout(banner._timeoutId);
            banner._timeoutId = setTimeout(function () { banner.style.display = 'none'; }, 6000);
        }
    }

    function setConnectionStatus(text, connState) {
        var status = document.getElementById('overlayConnectionStatus');
        if (!status) {
            status = document.createElement('div');
            status.id = 'overlayConnectionStatus';
            status.className = 'overlay-connection-status';
            document.body.appendChild(status);
        }
        status.textContent = text;
        status.dataset.state = connState;
    }

    function escapeHtml(str) {
        return String(str)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#39;');
    }

    function sanitizeHex(hex, fallback) {
        if (typeof hex !== 'string') return fallback;
        var trimmed = hex.trim();
        return /^#(?:[0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/.test(trimmed) ? trimmed : fallback;
    }

    function hexToRgb(hex) {
        var clean = sanitizeHex(hex, '#111827').slice(1);
        if (clean.length === 3) {
            clean = clean[0] + clean[0] + clean[1] + clean[1] + clean[2] + clean[2];
        }
        var num = parseInt(clean, 16);
        return {
            r: (num >> 16) & 255,
            g: (num >> 8) & 255,
            b: num & 255
        };
    }

    function isDarkColor(hex) {
        var rgb = hexToRgb(hex);
        var luminance = (0.299 * rgb.r + 0.587 * rgb.g + 0.114 * rgb.b) / 255;
        return luminance < 0.35;
    }

    function ensureGoogleFont(fontName) {
        var href = GOOGLE_FONT_URLS[fontName];
        if (!href) return;
        var id = 'notesGoogleFont_' + fontName.replace(/[^a-zA-Z0-9]/g, '');
        if (document.getElementById(id)) return;
        var link = document.createElement('link');
        link.id = id;
        link.rel = 'stylesheet';
        link.href = href;
        document.head.appendChild(link);
    }

    function applySettings(rawSettings) {
        var s = rawSettings || {};
        var font = String(s.font || 'Arial');
        ensureGoogleFont(font);
        var fontCss = GENERIC_FONTS[font.toLowerCase()]
            ? font
            : '"' + font.replace(/["\\]/g, '') + '", sans-serif';

        var fontSize = Math.min(64, Math.max(10, parseInt(s.font_size, 10) || 18));
        var maxWidth = Math.min(1200, Math.max(240, parseInt(s.max_width, 10) || 480));
        var textColor = sanitizeHex(s.text_color, '#ffffff');
        var bgColor = sanitizeHex(s.bg_color, '#111827');
        var accentColor = sanitizeHex(s.accent_color, '#6366f1');
        var bgOpacityRaw = Number(s.bg_opacity);
        var bgOpacity = isNaN(bgOpacityRaw) ? 80 : Math.min(100, Math.max(0, bgOpacityRaw));
        var rgb = hexToRgb(bgColor);
        var bgRgba = 'rgba(' + rgb.r + ', ' + rgb.g + ', ' + rgb.b + ', ' + (bgOpacity / 100).toFixed(2) + ')';

        var shadowEnabled = Number(s.shadow) !== 0;
        var textShadow = 'none';
        if (shadowEnabled) {
            textShadow = isDarkColor(textColor)
                ? '0 1px 4px rgba(255, 255, 255, 0.7)'
                : '0 1px 4px rgba(0, 0, 0, 0.85)';
        }
        var cardShadow = shadowEnabled ? '0 10px 28px rgba(0, 0, 0, 0.38)' : 'none';
        var bodyWeight = Number(s.bold) === 1 ? '700' : '400';

        var root = document.documentElement.style;
        root.setProperty('--notes-font-family', fontCss);
        root.setProperty('--notes-font-size', fontSize + 'px');
        root.setProperty('--notes-text-color', textColor);
        root.setProperty('--notes-bg-rgba', bgRgba);
        root.setProperty('--notes-accent-color', accentColor);
        root.setProperty('--notes-max-width', maxWidth + 'px');
        root.setProperty('--notes-text-shadow', textShadow);
        root.setProperty('--notes-card-shadow', cardShadow);
        root.setProperty('--notes-body-weight', bodyWeight);
    }

    /**
     * Validate http/https URL after HTML-escaping. Rejects javascript:, data:, vbscript:, etc.
     */
    function sanitizeSafeHref(escapedUrl) {
        var decoded = String(escapedUrl || '').replace(/&amp;/g, '&').trim();
        if (/(&quot;|&#39;|&lt;|&gt;)/i.test(decoded)) {
            return null;
        }
        if (!/^https?:\/\/[^\s<>"'`]+$/i.test(decoded)) {
            return null;
        }
        return escapeHtml(decoded);
    }

    function renderInlineMarkdown(escapedLine, inlineCodes) {
        // Protect inline code spans first so formatting/links do not parse inside code.
        var withCodeTokens = escapedLine.replace(/`([^`\n]+)`/g, function (_, codeText) {
            var idx = inlineCodes.length;
            inlineCodes.push('<code>' + codeText + '</code>');
            return '\u0000IC' + idx + '\u0000';
        });

        // Links [text](url) -> allow http/https only; unsafe links collapse to plain label text.
        var text = withCodeTokens.replace(/\[([^\]]+)\]\(([^)\s]+)\)/g, function (_, label, rawHref) {
            var safeHref = sanitizeSafeHref(rawHref);
            if (!safeHref) {
                return label;
            }
            return '<a href="' + safeHref + '" target="_blank" rel="noopener noreferrer">' + label + '</a>';
        });

        // Bold + Italic, Bold, Italic, Strikethrough
        text = text.replace(/\*\*\*([^\n*]+?)\*\*\*/g, '<strong><em>$1</em></strong>');
        text = text.replace(/___([^\n_]+?)___/g, '<strong><em>$1</em></strong>');
        text = text.replace(/\*\*([^\n*]+?)\*\*/g, '<strong>$1</strong>');
        text = text.replace(/__([^\n_]+?)__/g, '<strong>$1</strong>');
        text = text.replace(/(^|[^\w*])\*([^\s*](?:[^\n*]*?[^\s*])?)\*(?!\*)/g, '$1<em>$2</em>');
        text = text.replace(/(^|[^\w_])_([^\s_](?:[^\n_]*?[^\s_])?)_(?!_)/g, '$1<em>$2</em>');
        text = text.replace(/~~([^\n~]+?)~~/g, '<s>$1</s>');

        return text.replace(/\u0000IC(\d+)\u0000/g, function (_, idx) {
            return inlineCodes[Number(idx)] || '';
        });
    }

    /**
     * Safe Markdown renderer: HTML-escapes all input before applying Markdown syntax.
     */
    function renderSafeMarkdown(rawText) {
        var normalized = String(rawText || '')
            .replace(/\u0000/g, '')
            .replace(/\r\n?/g, '\n');

        var escaped = escapeHtml(normalized);
        var codeBlocks = [];
        var inlineCodes = [];

        // Extract fenced code blocks first.
        escaped = escaped.replace(/```[^\n]*\n([\s\S]*?)```/g, function (_, body) {
            var idx = codeBlocks.length;
            var cleanBody = body.replace(/\n$/, '');
            codeBlocks.push('<pre><code>' + cleanBody + '</code></pre>');
            return '\n\u0000CB' + idx + '\u0000\n';
        });

        var lines = escaped.split('\n');
        var htmlParts = [];
        var paragraphLines = [];
        var listMode = null; // 'ul' | 'ol' | 'task'
        var quoteLines = [];

        function flushParagraph() {
            if (!paragraphLines.length) return;
            var joined = paragraphLines.map(function (line) {
                return renderInlineMarkdown(line, inlineCodes);
            }).join('<br>');
            htmlParts.push('<p>' + joined + '</p>');
            paragraphLines = [];
        }

        function flushList() {
            if (!listMode) return;
            htmlParts.push(listMode === 'ol' ? '</ol>' : '</ul>');
            listMode = null;
        }

        function flushQuote() {
            if (!quoteLines.length) return;
            var joined = quoteLines.map(function (line) {
                return renderInlineMarkdown(line, inlineCodes);
            }).join('<br>');
            htmlParts.push('<blockquote>' + joined + '</blockquote>');
            quoteLines = [];
        }

        for (var i = 0; i < lines.length; i++) {
            var line = lines[i];
            var trimmed = line.trim();

            var codeMatch = /^\u0000CB(\d+)\u0000$/.exec(trimmed);
            if (codeMatch) {
                flushParagraph();
                flushList();
                flushQuote();
                htmlParts.push(codeBlocks[Number(codeMatch[1])] || '');
                continue;
            }

            if (trimmed === '') {
                flushParagraph();
                flushList();
                flushQuote();
                continue;
            }

            if (/^(?:-{3,}|\*{3,}|_{3,})$/.test(trimmed)) {
                flushParagraph();
                flushList();
                flushQuote();
                htmlParts.push('<hr>');
                continue;
            }

            var headingMatch = /^(#{1,6})\s+(.+)$/.exec(line);
            if (headingMatch) {
                flushParagraph();
                flushList();
                flushQuote();
                var level = headingMatch[1].length;
                htmlParts.push('<h' + level + '>' + renderInlineMarkdown(headingMatch[2], inlineCodes) + '</h' + level + '>');
                continue;
            }

            var quoteMatch = /^&gt;\s?(.*)$/.exec(line);
            if (quoteMatch) {
                flushParagraph();
                flushList();
                quoteLines.push(quoteMatch[1]);
                continue;
            }
            flushQuote();

            var taskMatch = /^\s*[-*+]\s+\[([ xX])\]\s+(.*)$/.exec(line);
            if (taskMatch) {
                flushParagraph();
                if (listMode !== 'task') {
                    flushList();
                    listMode = 'task';
                    htmlParts.push('<ul class="note-task-list">');
                }
                var checked = taskMatch[1].toLowerCase() === 'x';
                htmlParts.push(
                    '<li class="note-task-item' + (checked ? ' is-checked' : '') + '">'
                    + '<span class="note-checkbox' + (checked ? ' is-checked' : '') + '" aria-hidden="true">' + (checked ? '&#10003;' : '') + '</span>'
                    + '<span class="note-task-text">' + renderInlineMarkdown(taskMatch[2], inlineCodes) + '</span>'
                    + '</li>'
                );
                continue;
            }

            var ulMatch = /^\s*[-*+]\s+(.*)$/.exec(line);
            if (ulMatch) {
                flushParagraph();
                if (listMode !== 'ul') {
                    flushList();
                    listMode = 'ul';
                    htmlParts.push('<ul>');
                }
                htmlParts.push('<li>' + renderInlineMarkdown(ulMatch[1], inlineCodes) + '</li>');
                continue;
            }

            var olMatch = /^\s*\d+\.\s+(.*)$/.exec(line);
            if (olMatch) {
                flushParagraph();
                if (listMode !== 'ol') {
                    flushList();
                    listMode = 'ol';
                    htmlParts.push('<ol>');
                }
                htmlParts.push('<li>' + renderInlineMarkdown(olMatch[1], inlineCodes) + '</li>');
                continue;
            }

            flushList();
            paragraphLines.push(line);
        }

        flushParagraph();
        flushList();
        flushQuote();

        return htmlParts.join('');
    }

    function buildNoteCard(note, settings, cycleInfo) {
        var card = document.createElement('article');
        card.className = 'note-card';
        var cardAccent = sanitizeHex(note.color, null) || sanitizeHex(settings.accent_color, '#6366f1');
        card.style.setProperty('--note-card-accent', cardAccent);

        var showTitle = Number(settings.show_title) !== 0;
        var hasHeaderMeta = showTitle || Number(note.pinned) === 1 || note.folder_name || cycleInfo;

        if (showTitle) {
            var header = document.createElement('div');
            header.className = 'note-header';

            var headerMain = document.createElement('div');
            headerMain.className = 'note-header-main';

            var titleEl = document.createElement('h2');
            titleEl.className = 'note-title';
            titleEl.textContent = note.title || 'Untitled Note';
            headerMain.appendChild(titleEl);

            if (Number(note.pinned) === 1) {
                var pinBadge = document.createElement('span');
                pinBadge.className = 'note-pin-badge';
                pinBadge.textContent = 'Pinned';
                headerMain.appendChild(pinBadge);
            }

            if (note.folder_name) {
                var folderPill = document.createElement('span');
                folderPill.className = 'note-folder-pill';
                folderPill.textContent = note.folder_name;
                headerMain.appendChild(folderPill);
            }

            header.appendChild(headerMain);

            if (cycleInfo) {
                var cycleBadge = document.createElement('span');
                cycleBadge.className = 'note-cycle-badge';
                cycleBadge.textContent = cycleInfo;
                header.appendChild(cycleBadge);
            }

            card.appendChild(header);
        }

        var body = document.createElement('div');
        body.className = 'note-body';
        body.innerHTML = renderSafeMarkdown(note.content || '');
        card.appendChild(body);

        var showTags = Number(settings.show_tags) === 1;
        if (showTags && Array.isArray(note.tags) && note.tags.length > 0) {
            var tagsWrap = document.createElement('div');
            tagsWrap.className = 'note-tags';
            for (var i = 0; i < note.tags.length; i++) {
                var tagEl = document.createElement('span');
                tagEl.className = 'note-tag';
                tagEl.textContent = '#' + note.tags[i];
                tagsWrap.appendChild(tagEl);
            }
            card.appendChild(tagsWrap);
        }

        if (!showTitle && cycleInfo && hasHeaderMeta) {
            var footer = document.createElement('div');
            footer.className = 'note-cycle-footer';
            var footerBadge = document.createElement('span');
            footerBadge.className = 'note-cycle-badge';
            footerBadge.textContent = cycleInfo;
            footer.appendChild(footerBadge);
            card.appendChild(footer);
        }

        return card;
    }

    function clearCycleTimers() {
        if (state.cycleTimer !== null) {
            clearInterval(state.cycleTimer);
            state.cycleTimer = null;
        }
        if (state.fadeTimer !== null) {
            clearTimeout(state.fadeTimer);
            state.fadeTimer = null;
        }
    }

    function renderNotes() {
        var viewport = document.getElementById('notesViewport');
        if (!viewport) return;

        clearCycleTimers();
        applySettings(state.settings);
        viewport.innerHTML = '';

        if (!state.notes.length) {
            if (INITIAL_STATE.theme) {
                var emptyBox = document.createElement('div');
                emptyBox.className = 'notes-empty-preview';
                emptyBox.textContent = 'No active overlay notes found. Enable "Show on Overlay" on a note in your dashboard.';
                viewport.appendChild(emptyBox);
            }
            return;
        }

        var cycleSeconds = Math.max(0, parseInt(state.settings.cycle_seconds, 10) || 0);
        if (cycleSeconds === 0 || state.notes.length === 1) {
            state.activeIndex = 0;
            for (var i = 0; i < state.notes.length; i++) {
                viewport.appendChild(buildNoteCard(state.notes[i], state.settings, null));
            }
            return;
        }

        if (state.activeIndex >= state.notes.length) {
            state.activeIndex = 0;
        }

        function drawActiveCard() {
            viewport.innerHTML = '';
            var note = state.notes[state.activeIndex];
            var cycleInfo = (state.activeIndex + 1) + ' / ' + state.notes.length;
            viewport.appendChild(buildNoteCard(note, state.settings, cycleInfo));
        }

        drawActiveCard();

        state.cycleTimer = setInterval(function () {
            var currentCard = viewport.querySelector('.note-card');
            if (!currentCard) {
                state.activeIndex = (state.activeIndex + 1) % state.notes.length;
                drawActiveCard();
                return;
            }
            currentCard.classList.add('is-fading-out');
            state.fadeTimer = setTimeout(function () {
                state.fadeTimer = null;
                state.activeIndex = (state.activeIndex + 1) % state.notes.length;
                drawActiveCard();
            }, 350);
        }, cycleSeconds * 1000);
    }

    function fetchLatestNotes() {
        var seq = ++state.fetchSeq;
        var fetchUrl = new URL(window.location.href);
        fetchUrl.searchParams.set('format', 'json');
        fetchUrl.searchParams.set('_t', String(Date.now()));

        fetch(fetchUrl.toString(), { cache: 'no-store' })
            .then(function (resp) {
                if (!resp.ok) {
                    throw new Error('HTTP ' + resp.status);
                }
                return resp.json();
            })
            .then(function (payload) {
                if (seq !== state.fetchSeq) return;
                if (!payload || payload.success !== true) return;
                state.notes = Array.isArray(payload.notes) ? payload.notes : [];
                if (payload.settings) {
                    state.settings = payload.settings;
                }
                renderNotes();
            })
            .catch(function (err) {
                if (typeof console !== 'undefined' && console.warn) {
                    console.warn('[NotesOverlay] Failed to refresh notes', err);
                }
            });
    }

    function scheduleNotesRefresh() {
        if (state.refreshDebounce !== null) {
            clearTimeout(state.refreshDebounce);
        }
        state.refreshDebounce = setTimeout(function () {
            state.refreshDebounce = null;
            fetchLatestNotes();
        }, 120);
    }

    var params = new URLSearchParams(window.location.search);
    var code = params.get('code');
    var username = INITIAL_STATE.username || '';

    if (INITIAL_STATE.hasError) {
        if (!code) {
            showOverlayError('No code provided in the URL', 'danger');
        } else if (!username) {
            showOverlayError('Invalid code provided in the URL', 'danger');
        }
        return;
    }

    renderNotes();

    SpecterOverlayWS.create({
        multiInstance: true,
        code: code,
        channel: 'Overlay',
        name: 'Notes',
        onStatus: function (text, connState) {
            setConnectionStatus(text, connState);
        },
        bind: function (socket) {
            socket.on('NOTES_UPDATED', function () {
                scheduleNotesRefresh();
            });
            socket.on('OVERLAY_REFRESH', function () {
                window.location.reload();
            });
        }
    }).connect();
})();
</script>
</body>
</html>
