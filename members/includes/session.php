<?php
// Shared session helpers for the members portal JSON APIs.
require_once '/var/www/config/database.php';

if (!function_exists('members_session_start')) {
    function members_session_start(): void
    {
        // Visitors who never signed in have no session to load, and get none made for them
        if (!empty($_COOKIE['bots_session'])) {
            require_once '/var/www/lib/session_bootstrap.php';
        }
    }
}

if (!function_exists('json_out')) {
    function json_out(array $payload, int $status = 200): void
    {
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        header('Cache-Control: no-store');
        echo json_encode($payload, JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('members_logged_in')) {
    function members_logged_in(): bool
    {
        return !empty($_SESSION['access_token']);
    }
}

if (!function_exists('members_sanitize_channel')) {
    function members_sanitize_channel($input): ?string
    {
        $u = strtolower(trim((string) $input));
        return preg_match('/^[a-z0-9_]{1,64}$/', $u) ? $u : null;
    }
}

if (!function_exists('members_website_db')) {
    function members_website_db(): mysqli
    {
        global $db_servername, $db_username, $db_password;
        $conn = new mysqli($db_servername, $db_username, $db_password, 'website');
        if ($conn->connect_error) {
            json_out(['ok' => false, 'error' => 'Database unavailable.'], 503);
        }
        $conn->set_charset('utf8mb4');
        return $conn;
    }
}

if (!function_exists('members_user_db')) {
    function members_user_db(string $channel): ?mysqli
    {
        global $db_servername, $db_username, $db_password;
        $conn = new mysqli($db_servername, $db_username, $db_password, $channel);
        if ($conn->connect_error) {
            return null;
        }
        $conn->set_charset('utf8mb4');
        return $conn;
    }
}

// A channel is an account with its own database. The site's own databases are not channels.
if (!function_exists('members_channel_exists')) {
    function members_channel_exists(mysqli $conn, string $channel): bool
    {
        $stmt = $conn->prepare('SELECT 1 FROM users u JOIN information_schema.SCHEMATA s ON s.SCHEMA_NAME = u.username WHERE u.username = ? LIMIT 1');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $channel);
        $stmt->execute();
        $found = $stmt->get_result()->num_rows > 0;
        $stmt->close();
        return $found;
    }
}

if (!function_exists('members_table_exists')) {
    function members_table_exists(mysqli $db, string $table): bool
    {
        $table = preg_replace('/[^a-z0-9_]/', '', strtolower($table));
        $res = $db->query("SHOW TABLES LIKE '" . $db->real_escape_string($table) . "'");
        return $res && $res->num_rows > 0;
    }
}

// The site's own Twitch token, so names can be looked up for people who are not signed in
if (!function_exists('members_twitch_app')) {
    function members_twitch_app(): array
    {
        require '/var/www/config/twitch.php';
        $conn = members_website_db();
        if (function_exists('botofthespecter_twitch_apply_db_override')) {
            botofthespecter_twitch_apply_db_override($conn, $clientID, $clientSecret, $oauth);
        }
        $conn->close();
        return [(string) ($clientID ?? ''), preg_replace('/^oauth:/i', '', (string) ($oauth ?? ''))];
    }
}

if (!function_exists('members_store_csrf')) {
    function members_store_csrf(): string
    {
        if (empty($_SESSION['store_csrf'])) {
            $_SESSION['store_csrf'] = bin2hex(random_bytes(16));
        }
        return (string) $_SESSION['store_csrf'];
    }
}

if (!function_exists('members_sanitize_custom_vars')) {
    function members_sanitize_custom_vars($response): string
    {
        // Finds the closing bracket the same way the bot does, as an address can have brackets in it
        $response = (string) $response;
        $token = '(customapi.';
        $out = '';
        $from = 0;
        while (($start = strpos($response, $token, $from)) !== false) {
            $out .= substr($response, $from, $start - $from) . '(customapi)';
            $depth = 0;
            $end = null;
            for ($i = $start, $len = strlen($response); $i < $len; $i++) {
                if ($response[$i] === '(') {
                    $depth++;
                } elseif ($response[$i] === ')' && --$depth === 0) {
                    $end = $i;
                    break;
                }
            }
            // Never closed, so nothing after it is safe to show
            if ($end === null) {
                return $out;
            }
            $from = $end + 1;
        }
        return $out . substr($response, $from);
    }
}

if (!function_exists('members_resolve_twitch_usernames')) {
    function members_resolve_twitch_usernames(array $userIds): array
    {
        $userIds = array_values(array_unique(array_filter(array_map('strval', $userIds))));
        if ($userIds === []) {
            return [];
        }
        [$clientID, $accessToken] = members_twitch_app();
        if ($accessToken === '' || empty($clientID)) {
            return [];
        }
        $map = [];
        foreach (array_chunk($userIds, 100) as $chunk) {
            $qs = implode('&', array_map(static fn($id) => 'id=' . rawurlencode($id), $chunk));
            $ch = curl_init('https://api.twitch.tv/helix/users?' . $qs);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, 8);
            curl_setopt($ch, CURLOPT_HTTPHEADER, [
                'Client-ID: ' . $clientID,
                'Authorization: Bearer ' . $accessToken,
            ]);
            $res = curl_exec($ch);
            curl_close($ch);
            $data = json_decode((string) $res, true);
            if (!isset($data['data']) || !is_array($data['data'])) {
                continue;
            }
            foreach ($data['data'] as $u) {
                if (!empty($u['id'])) {
                    $map[(string) $u['id']] = (string) ($u['display_name'] ?? $u['login'] ?? $u['id']);
                }
            }
        }
        return $map;
    }
}
