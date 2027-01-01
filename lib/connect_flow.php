<?php
// Account connects started from the new dashboard. The providers only accept the registered dashboard.botofthespecter.com/*.php addresses, so those pages call connect_return() first and it finishes the link here.
// Who is connecting comes from a one-time record made by connect_begin(), so the old dashboard's sign-in is never needed. Anything the old dashboard started falls through to the page's own code.

const CONNECT_DIR = '/var/www/cache/connect';
const CONNECT_LIFE = 900;
const CONNECT_PREFIX = 'specter-';
const CONNECT_BASE = 'https://dashboard.botofthespecter.com/';
const CONNECT_UI_HOST = 'dashboard.botofthespecter.com';
const CONNECT_HOSTS = [CONNECT_UI_HOST];
const CONNECT_HOME = [
    'youtube' => '/streaming',
    'spotify' => '/media-player',
    'kick' => '/profile',
    'streamelements' => '/streamelements',
    'streamlabs' => '/streamlabs',
    'discord' => '/discordbot',
];

function connect_config(string $file): array
{
    require '/var/www/config/' . $file . '.php';
    return get_defined_vars();
}

function connect_db(): ?mysqli
{
    $c = connect_config('database');
    mysqli_report(MYSQLI_REPORT_OFF);
    $db = @new mysqli($c['db_servername'] ?? '', $c['db_username'] ?? '', $c['db_password'] ?? '', 'website');
    if ($db->connect_error) {
        error_log('[connect] DB connect failed: ' . $db->connect_error);
        return null;
    }
    $db->set_charset('utf8mb4');
    return $db;
}

function connect_cookie(string $service, string $value): void
{
    setcookie('specter_connect_' . $service, $value, [
        'expires' => $value === '' ? time() - 3600 : time() + CONNECT_LIFE,
        'path' => '/',
        'domain' => '.botofthespecter.com',
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
}

function connect_state_valid(string $state): bool
{
    return preg_match('/^' . CONNECT_PREFIX . '[a-f0-9]{48}$/', $state) === 1;
}

// Named by hash so a listing of the folder never shows a usable state
function connect_file(string $state): string
{
    return CONNECT_DIR . '/' . hash('sha256', $state) . '.json';
}

function connect_put(string $state, array $record): bool
{
    if (!is_dir(CONNECT_DIR) && !@mkdir(CONNECT_DIR, 0700, true) && !is_dir(CONNECT_DIR)) return false;
    foreach (glob(CONNECT_DIR . '/*.json') ?: [] as $old) {
        if ((int) @filemtime($old) < time() - CONNECT_LIFE) @unlink($old);
    }
    $path = connect_file($state);
    if (@file_put_contents($path, json_encode($record), LOCK_EX) === false) return false;
    @chmod($path, 0600);
    return true;
}

// One use only: the rename means two returns with the same state cannot both read it
function connect_take(string $state): ?array
{
    $path = connect_file($state);
    $mine = $path . '.' . bin2hex(random_bytes(6));
    if (!@rename($path, $mine)) return null;
    $record = json_decode((string) @file_get_contents($mine), true);
    @unlink($mine);
    if (!is_array($record) || (int) ($record['at'] ?? 0) < time() - CONNECT_LIFE) return null;
    return $record;
}

// Sends the browser back to the new dashboard, which shows the message for this result
function connect_finish(string $host, string $path, string $service, string $result): never
{
    if (!in_array($host, CONNECT_HOSTS, true)) $host = CONNECT_UI_HOST;
    header('Cache-Control: no-store');
    header('Referrer-Policy: no-referrer');
    header('Location: https://' . $host . $path . '?' . http_build_query(['connect' => $service, 'result' => $result]));
    exit;
}

function connect_http(string $method, string $url, array $headers = [], ?string $body = null): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_CONNECTTIMEOUT => 8,
        CURLOPT_TIMEOUT => 20,
    ]);
    if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $json = json_decode(is_string($raw) ? $raw : '', true);
    return [$code, is_array($json) ? $json : []];
}

function connect_form(string $url, array $fields): array
{
    return connect_http('POST', $url, ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'], http_build_query($fields));
}

function connect_run(mysqli $db, string $sql, string $types, array $values): bool
{
    $st = $db->prepare($sql);
    if (!$st) {
        error_log('[connect] prepare failed: ' . $db->error);
        return false;
    }
    $st->bind_param($types, ...$values);
    $ok = $st->execute();
    if (!$ok) error_log('[connect] save failed: ' . $st->error);
    $st->close();
    return $ok;
}

// The user's own Spotify app when they turned it on and filled it in, else the shared one
function connect_spotify_app(mysqli $db, int $userId): array
{
    $c = connect_config('spotify');
    $st = $db->prepare('SELECT own_client, client_id, client_secret FROM spotify_tokens WHERE user_id = ?');
    if ($st) {
        $st->bind_param('i', $userId);
        $st->execute();
        $row = $st->get_result()->fetch_assoc();
        $st->close();
        if ($row && (int) $row['own_client'] === 1 && !empty($row['client_id']) && !empty($row['client_secret'])) {
            return [(string) $row['client_id'], (string) $row['client_secret'], (string) $c['redirect_uri']];
        }
    }
    return [(string) $c['client_id'], (string) $c['client_secret'], (string) $c['redirect_uri']];
}

// Returns the provider's address to send the browser to, or null when it could not be prepared
function connect_begin(mysqli $db, string $service, array $user, string $host, string $path): ?string
{
    $state = CONNECT_PREFIX . bin2hex(random_bytes(24));
    $record = ['service' => $service, 'user_id' => (int) $user['id'], 'host' => $host, 'path' => $path, 'at' => time()];
    $url = null;
    if ($service === 'youtube') {
        require_once '/var/www/dashboard/includes/youtube.php';
        if (youtube_configured()) $url = youtube_auth_url($state);
    } elseif ($service === 'spotify') {
        [$id, , $redirect] = connect_spotify_app($db, (int) $user['id']);
        $url = 'https://accounts.spotify.com/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => $id, 'redirect_uri' => $redirect, 'state' => $state,
            'scope' => 'user-read-playback-state user-modify-playback-state user-read-currently-playing',
        ]);
    } elseif ($service === 'kick') {
        require_once '/var/www/dashboard/includes/kick_bot.php';
        $c = connect_config('kick');
        if (!empty($c['kick_client_id']) && !empty($c['kick_client_secret'])) {
            $record['verifier'] = kick_bot_pkce_verifier();
            $url = 'https://id.kick.com/oauth/authorize?' . http_build_query([
                'response_type' => 'code', 'client_id' => $c['kick_client_id'], 'redirect_uri' => $c['kick_redirect_uri'], 'state' => $state,
                'scope' => 'user:read channel:read channel:write chat:write events:subscribe moderation:ban moderation:chat_message:manage kicks:read',
                'code_challenge' => kick_bot_pkce_challenge($record['verifier']), 'code_challenge_method' => 'S256',
            ]);
        }
    } elseif ($service === 'streamelements') {
        $c = connect_config('streamelements');
        $url = 'https://api.streamelements.com/oauth2/authorize?' . http_build_query([
            'client_id' => $c['streamelements_client_id'], 'response_type' => 'code', 'scope' => 'channel:read tips:read',
            'state' => $state, 'redirect_uri' => CONNECT_BASE . 'streamelements.php',
        ]);
    } elseif ($service === 'streamlabs') {
        $c = connect_config('streamlabs');
        $url = 'https://streamlabs.com/api/v2.0/authorize?' . http_build_query([
            'response_type' => 'code', 'client_id' => $c['streamlabs_client_id'], 'redirect_uri' => CONNECT_BASE . 'streamlabs.php',
            'scope' => 'donations.read socket.token', 'state' => $state,
        ]);
    } elseif ($service === 'discord') {
        // StreamersConnect has no state of its own, so it travels in the return address
        $url = 'https://streamersconnect.com/?' . http_build_query([
            'service' => 'discord', 'login' => 'dashboard.botofthespecter.com', 'scopes' => 'identify guilds guilds.members.read connections bot',
            'return_url' => CONNECT_BASE . 'discordbot.php?state=' . $state,
        ]);
    }
    if ($url === null || !connect_put($state, $record)) return null;
    connect_cookie($service, $state);
    return $url;
}

// First line of each registered page. Returns when the visit is not one of ours.
function connect_return(string $service): void
{
    $cookie = (string) ($_COOKIE['specter_connect_' . $service] ?? '');
    $state = is_string($_GET['state'] ?? null) ? $_GET['state'] : '';
    // Some providers drop the state when the user says no
    if ($state === '' && isset($_GET['error'])) $state = $cookie;
    if (!connect_state_valid($state)) return;
    connect_cookie($service, '');
    // The cookie ties the return to the browser that started it, so nobody can be sent a link that joins their account to someone else's
    $record = $cookie !== '' && hash_equals($cookie, $state) ? connect_take($state) : null;
    if (!$record || ($record['service'] ?? '') !== $service) connect_finish(CONNECT_UI_HOST, CONNECT_HOME[$service], $service, 'expired');
    $result = 'failed';
    try {
        if (isset($_GET['error'])) {
            $result = 'denied';
        } else {
            $db = connect_db();
            $user = $db ? connect_user($db, (int) $record['user_id']) : null;
            if ($user) $result = ('connect_save_' . $service)($db, $user, $record);
        }
    } catch (Throwable $e) {
        error_log('[connect] ' . $service . ' failed: ' . $e->getMessage());
    }
    connect_finish((string) $record['host'], (string) $record['path'], $service, $result);
}

function connect_user(mysqli $db, int $id): ?array
{
    $st = $db->prepare('SELECT id, username, twitch_user_id FROM users WHERE id = ? LIMIT 1');
    if (!$st) return null;
    $st->bind_param('i', $id);
    $st->execute();
    $row = $st->get_result()->fetch_assoc();
    $st->close();
    return $row ?: null;
}

function connect_code(): string
{
    return is_string($_GET['code'] ?? null) ? trim($_GET['code']) : '';
}

function connect_save_youtube(mysqli $db, array $user, array $record): string
{
    require_once '/var/www/dashboard/includes/youtube.php';
    if (connect_code() === '') return 'failed';
    $resp = youtube_exchange_code(connect_code());
    $tokens = $resp['json'];
    $access = trim((string) ($tokens['access_token'] ?? ''));
    $refresh = trim((string) ($tokens['refresh_token'] ?? ''));
    if ($resp['code'] !== 200 || $access === '') {
        error_log('[connect] youtube token exchange failed http=' . $resp['code'] . ' error=' . youtube_google_reason($tokens));
        return 'failed';
    }
    if ($refresh === '') return 'no_refresh';
    $channel = youtube_channels_mine($access);
    $reason = youtube_google_reason($channel['json']);
    $items = $channel['json']['items'] ?? [];
    if ($reason === 'insufficientPermissions' || $channel['code'] !== 200 || !is_array($items) || !$items) {
        youtube_revoke($refresh);
        return $reason === 'insufficientPermissions' ? 'missing_scope' : 'no_channel';
    }
    if (!youtube_save_link($db, (int) $user['id'], $tokens, $items[0])) {
        error_log('[connect] youtube save failed: ' . $db->error);
        return 'failed';
    }
    return youtube_has_upload_scope((string) ($tokens['scope'] ?? '')) ? 'ok' : 'readonly';
}

function connect_save_spotify(mysqli $db, array $user, array $record): string
{
    [$id, $secret, $redirect] = connect_spotify_app($db, (int) $user['id']);
    [$code, $t] = connect_form('https://accounts.spotify.com/api/token', [
        'grant_type' => 'authorization_code', 'code' => connect_code(), 'redirect_uri' => $redirect, 'client_id' => $id, 'client_secret' => $secret,
    ]);
    if (empty($t['access_token']) || empty($t['refresh_token'])) {
        error_log('[connect] spotify token exchange failed http=' . $code . ' error=' . (is_string($t['error'] ?? null) ? $t['error'] : ''));
        return ($t['error'] ?? null) === 'invalid_client' ? 'bad_keys' : 'failed';
    }
    $uid = (int) $user['id'];
    $st = $db->prepare('SELECT 1 FROM spotify_tokens WHERE user_id = ?');
    if (!$st) return 'failed';
    $st->bind_param('i', $uid);
    $st->execute();
    $exists = $st->get_result()->num_rows > 0;
    $st->close();
    $sql = $exists ? 'UPDATE spotify_tokens SET access_token = ?, refresh_token = ?, auth = 1, needs_reauth = 0 WHERE user_id = ?' : 'INSERT INTO spotify_tokens (access_token, refresh_token, user_id, auth, needs_reauth) VALUES (?, ?, ?, 1, 0)';
    $access = (string) $t['access_token'];
    $refresh = (string) $t['refresh_token'];
    if (connect_run($db, $sql, 'ssi', [$access, $refresh, $uid])) return 'ok';
    error_log('[connect] spotify save failed access_len=' . strlen($access) . ' refresh_len=' . strlen($refresh));
    return 'failed';
}

function connect_save_streamelements(mysqli $db, array $user, array $record): string
{
    $c = connect_config('streamelements');
    [$code, $t] = connect_form('https://api.streamelements.com/oauth2/token', [
        'client_id' => $c['streamelements_client_id'], 'client_secret' => $c['streamelements_client_secret'],
        'grant_type' => 'authorization_code', 'code' => connect_code(), 'redirect_uri' => CONNECT_BASE . 'streamelements.php',
    ]);
    $access = (string) ($t['access_token'] ?? '');
    $refresh = (string) ($t['refresh_token'] ?? '');
    $twitchId = (string) $user['twitch_user_id'];
    if ($code !== 200 || $access === '' || $refresh === '' || $twitchId === '') {
        error_log('[connect] streamelements token exchange failed http=' . $code);
        return 'failed';
    }
    [$vCode, $v] = connect_http('GET', 'https://api.streamelements.com/oauth2/validate', ['Authorization: oAuth ' . $access]);
    if ($vCode !== 200 || !isset($v['channel_id'])) return 'failed';
    [, $me] = connect_http('GET', 'https://api.streamelements.com/kappa/v2/users/current', ['Accept: application/json; charset=utf-8', 'Authorization: Bearer ' . $access]);
    $jwt = '';
    foreach (is_array($me['channels'] ?? null) ? $me['channels'] : [] as $ch) {
        if (!empty($ch['lastJWTToken'])) $jwt = (string) $ch['lastJWTToken'];
        if (!empty($ch['_id'])) break;
    }
    $ok = $jwt !== ''
        ? connect_run($db, 'INSERT INTO streamelements_tokens (twitch_user_id, access_token, refresh_token, jwt_token) VALUES (?, ?, ?, ?) ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), refresh_token = VALUES(refresh_token), jwt_token = VALUES(jwt_token)', 'ssss', [$twitchId, $access, $refresh, $jwt])
        : connect_run($db, 'INSERT INTO streamelements_tokens (twitch_user_id, access_token, refresh_token) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), refresh_token = VALUES(refresh_token)', 'sss', [$twitchId, $access, $refresh]);
    return $ok ? 'ok' : 'failed';
}

function connect_save_streamlabs(mysqli $db, array $user, array $record): string
{
    $c = connect_config('streamlabs');
    [$code, $t] = connect_form('https://streamlabs.com/api/v2.0/token', [
        'grant_type' => 'authorization_code', 'client_id' => $c['streamlabs_client_id'], 'client_secret' => $c['streamlabs_client_secret'],
        'redirect_uri' => CONNECT_BASE . 'streamlabs.php', 'code' => connect_code(),
    ]);
    $twitchId = (string) $user['twitch_user_id'];
    if ($code !== 200 || empty($t['access_token']) || empty($t['refresh_token']) || $twitchId === '') {
        error_log('[connect] streamlabs token exchange failed http=' . $code);
        return 'failed';
    }
    return connect_run($db, 'INSERT INTO streamlabs_tokens (twitch_user_id, access_token, refresh_token, expires_in, created_at) VALUES (?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE access_token = VALUES(access_token), refresh_token = VALUES(refresh_token), expires_in = VALUES(expires_in), created_at = VALUES(created_at)', 'sssii',
        [$twitchId, (string) $t['access_token'], (string) $t['refresh_token'], (int) ($t['expires_in'] ?? 3600), time()]) ? 'ok' : 'failed';
}

function connect_kick_row(array $body): array
{
    $data = is_array($body['data'] ?? null) ? $body['data'] : $body;
    return is_array($data[0] ?? null) ? $data[0] : $data;
}

function connect_save_kick(mysqli $db, array $user, array $record): string
{
    require_once '/var/www/dashboard/includes/kick_bot.php';
    $c = connect_config('kick');
    [$code, $t] = connect_form('https://id.kick.com/oauth/token', [
        'grant_type' => 'authorization_code', 'client_id' => $c['kick_client_id'], 'client_secret' => $c['kick_client_secret'],
        'redirect_uri' => $c['kick_redirect_uri'], 'code_verifier' => (string) ($record['verifier'] ?? ''), 'code' => connect_code(),
    ]);
    $access = trim((string) ($t['access_token'] ?? ''));
    $refresh = trim((string) ($t['refresh_token'] ?? ''));
    if ($code !== 200 || $access === '' || $refresh === '') {
        error_log('[connect] kick token exchange failed http=' . $code);
        return 'failed';
    }
    $auth = ['Authorization: Bearer ' . $access, 'Accept: application/json'];
    [$uCode, $u] = connect_http('GET', 'https://api.kick.com/public/v1/users', $auth);
    $u = connect_kick_row($u);
    $kickId = trim((string) ($u['user_id'] ?? $u['id'] ?? ''));
    [, $ch] = connect_http('GET', 'https://api.kick.com/public/v1/channels', $auth);
    $ch = connect_kick_row($ch);
    $slug = strtolower(trim((string) ($ch['slug'] ?? $ch['slug_name'] ?? $u['name'] ?? $u['username'] ?? $u['slug'] ?? '')));
    if ($uCode !== 200 || $kickId === '' || $slug === '') {
        error_log('[connect] kick user lookup failed http=' . $uCode);
        return 'failed';
    }
    $room = $kickId;
    foreach (['v2', 'v1'] as $v) {
        [$rCode, $r] = connect_http('GET', 'https://kick.com/api/' . $v . '/channels/' . rawurlencode($slug), ['Accept: application/json', 'User-Agent: BotOfTheSpecter']);
        $id = trim((string) ($r['chatroom']['id'] ?? $r['chatroom_id'] ?? $r['id'] ?? ''));
        if ($rCode === 200 && ctype_digit($id)) {
            $room = $id;
            break;
        }
    }
    $saved = kick_bot_save_tokens($db, strtolower((string) $user['username']), [
        'kick_username' => $slug, 'kick_user_id' => $kickId, 'chatroom_id' => $room, 'access_token' => $access, 'refresh_token' => $refresh,
    ]);
    return $saved ? 'ok' : 'failed';
}

// Only the signed copy or the single-use token is accepted. The plain auth_data in the address could be made up by anyone.
function connect_discord_payload(): ?array
{
    $key = (string) (connect_config('main')['streamersconnect_api_key'] ?? '');
    if ($key === '') return null;
    foreach (['auth_data_sig' => 'verify_auth_sig.php', 'server_token' => 'token_exchange.php'] as $field => $page) {
        $value = $_GET[$field] ?? '';
        if (!is_string($value) || $value === '') continue;
        [$code, $r] = connect_http('POST', 'https://streamersconnect.com/' . $page, ['Content-Type: application/json', 'X-API-Key: ' . $key], json_encode([$field => $value]));
        if ($code === 200 && !empty($r['success']) && is_array($r['payload'] ?? null)) return $r['payload'];
    }
    return null;
}

function connect_save_discord(mysqli $db, array $user, array $record): string
{
    $p = connect_discord_payload();
    $access = (string) ($p['access_token'] ?? '');
    $discordId = (string) ($p['user']['id'] ?? '');
    if (($p['service'] ?? '') !== 'discord' || $access === '' || $discordId === '') {
        error_log('[connect] discord return could not be verified');
        return 'failed';
    }
    $refresh = (string) ($p['refresh_token'] ?? '');
    $ok = $refresh !== ''
        ? connect_run($db, 'INSERT INTO discord_users (user_id, discord_id, access_token, refresh_token, reauth) VALUES (?, ?, ?, ?, 0) ON DUPLICATE KEY UPDATE discord_id = VALUES(discord_id), access_token = VALUES(access_token), refresh_token = VALUES(refresh_token), reauth = 0', 'isss', [(int) $user['id'], $discordId, $access, $refresh])
        : connect_run($db, 'INSERT INTO discord_users (user_id, discord_id, access_token, reauth) VALUES (?, ?, ?, 0) ON DUPLICATE KEY UPDATE discord_id = VALUES(discord_id), access_token = VALUES(access_token), reauth = 0', 'iss', [(int) $user['id'], $discordId, $access]);
    return $ok ? 'ok' : 'failed';
}
