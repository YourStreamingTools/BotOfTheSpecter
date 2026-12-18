<?php
require_once "/var/www/config/database.php";

// Load yourchat settings for this API key so filters/nicknames work without a login
$code = isset($_GET['code']) ? trim($_GET['code']) : '';
$twitchUserId = '';
$injectedSettings = [
    'filters_usernames' => [],
    'filters_messages'  => [],
    'nicknames'         => (object)[],
];

$username = '';
if ($code !== '') {
    // Suppress connection error - overlay still works without settings
    $conn = @new mysqli($db_servername, $db_username, $db_password, 'website');
    if (!$conn->connect_error) {
        $stmt = $conn->prepare("SELECT username, twitch_user_id FROM users WHERE api_key = ? LIMIT 1");
        if ($stmt) {
            $stmt->bind_param('s', $code);
            $stmt->execute();
            $result = $stmt->get_result();
            if ($row = $result->fetch_assoc()) {
                $username = $row['username'] ?? '';
                // Twitch user IDs are numeric - sanitise before using in a file path
                $twitchUserId = preg_replace('/[^0-9]/', '', (string)$row['twitch_user_id']);
                if ($twitchUserId !== '') {
                    $settingsFile = '/var/www/yourchat/user-settings/' . $twitchUserId . '.json';
                    if (is_readable($settingsFile)) {
                        $parsed = json_decode(file_get_contents($settingsFile), true);
                        if (is_array($parsed)) {
                            if (!empty($parsed['filters_usernames']) && is_array($parsed['filters_usernames'])) {
                                $injectedSettings['filters_usernames'] = array_values($parsed['filters_usernames']);
                            }
                            if (!empty($parsed['filters_messages']) && is_array($parsed['filters_messages'])) {
                                $injectedSettings['filters_messages'] = array_values($parsed['filters_messages']);
                            }
                            if (isset($parsed['nicknames']) && is_array($parsed['nicknames'])) {
                                $injectedSettings['nicknames'] = empty($parsed['nicknames'])
                                    ? (object)[]
                                    : (object)$parsed['nicknames'];
                            }
                        }
                    }
                }
            }
            $stmt->close();
        }
        $conn->close();
    }
}

// Fetch Twitch badge data (global + channel-specific) using the bot's API credentials.
// Results are cached for 1 hour in a JSON file to avoid hitting the API on every page load.
$overlayBadgeCache = [];
if ($twitchUserId !== '') {
    $badgeCacheFile = '/var/www/yourchat/chat-logs/' . $twitchUserId . '_badge_cache.json';
    $badgeNeedsFetch = true;
    if (is_readable($badgeCacheFile) && (time() - filemtime($badgeCacheFile)) < 3600) {
        $raw = file_get_contents($badgeCacheFile);
        $cacheParsed = json_decode($raw, true);
        if (json_last_error() === JSON_ERROR_NONE && is_array($cacheParsed)) {
            $overlayBadgeCache = $cacheParsed;
            $badgeNeedsFetch = false;
        }
    }
    if ($badgeNeedsFetch) {
        $botClientId = '';
        $botOauth    = '';
        if (is_readable('/var/www/config/twitch.php')) {
            unset($conn);
            include '/var/www/config/twitch.php';
            $botClientId = isset($clientID) ? trim((string)$clientID) : '';
            $botOauth    = isset($oauth) ? preg_replace('/^oauth:/i', '', trim((string)$oauth)) : '';
        }
        if ($botClientId !== '' && $botOauth !== '') {
            $ctx = stream_context_create(['http' => [
                'method'        => 'GET',
                'header'        => "Authorization: Bearer $botOauth\r\nClient-Id: $botClientId\r\n",
                'timeout'       => 5,
                'ignore_errors' => true,
            ]]);
            $cache = [];
            $badgeEndpoints = [
                'https://api.twitch.tv/helix/chat/badges/global',
                "https://api.twitch.tv/helix/chat/badges?broadcaster_id=$twitchUserId",
            ];
            foreach ($badgeEndpoints as $endpoint) {
                $raw = @file_get_contents($endpoint, false, $ctx);
                if (!$raw) continue;
                $data = json_decode($raw, true);
                if (!is_array($data['data'] ?? null)) continue;
                foreach ($data['data'] as $set) {
                    $setId = $set['set_id'];
                    if (!isset($cache[$setId])) $cache[$setId] = [];
                    foreach ($set['versions'] as $ver) {
                        $cache[$setId][$ver['id']] = $ver['image_url_1x'];
                    }
                }
            }
            $overlayBadgeCache = $cache;
            $logsDir = '/var/www/yourchat/chat-logs';
            if (!is_dir($logsDir)) mkdir($logsDir, 0755, true);
            @file_put_contents($badgeCacheFile, json_encode($cache, JSON_UNESCAPED_UNICODE));
        }
    }
}

// Return current filters/nicknames so the overlay can refresh without a full reload
if ($twitchUserId !== '' && isset($_GET['action']) && $_GET['action'] === 'get_settings') {
    header('Content-Type: application/json');
    echo json_encode($injectedSettings, JSON_UNESCAPED_UNICODE);
    exit;
}

// Handle overlay history save - called periodically by the overlay JS via POST
if ($twitchUserId !== '' && isset($_GET['action']) && $_GET['action'] === 'save_history' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json');
    $logsDir = '/var/www/yourchat/chat-logs';
    $historyFile = $logsDir . '/' . $twitchUserId . '_overlay_chat_history.json';
    $jsonInput = file_get_contents('php://input');
    $messages = json_decode($jsonInput, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($messages)) {
        if (!is_dir($logsDir)) {
            mkdir($logsDir, 0755, true);
        }
        // Atomic write: several Chat Overlay sources may save concurrently, so
        // write to a unique temp file and rename it over the target. rename() is
        // atomic on the same filesystem - readers never see a half-written file
        // and concurrent writers resolve to last-writer-wins (their buffers are
        // near-identical since every source sees the same WebSocket stream).
        $tmpFile = $historyFile . '.tmp.' . getmypid() . '.' . uniqid('', true);
        $encoded = json_encode($messages, JSON_UNESCAPED_UNICODE);
        if ($encoded !== false && file_put_contents($tmpFile, $encoded) !== false) {
            @chmod($tmpFile, 0644);
            if (@rename($tmpFile, $historyFile)) {
                echo json_encode(['success' => true]);
            } else {
                @unlink($tmpFile);
                echo json_encode(['success' => false, 'error' => 'Write failed']);
            }
        } else {
            @unlink($tmpFile);
            echo json_encode(['success' => false, 'error' => 'Write failed']);
        }
    } else {
        echo json_encode(['success' => false, 'error' => 'Invalid JSON']);
    }
    exit;
}

// Load today's overlay history to embed in the page (no client-side AJAX needed)
$overlayHistory = [];
if ($twitchUserId !== '') {
    $historyFile = '/var/www/yourchat/chat-logs/' . $twitchUserId . '_overlay_chat_history.json';
    if (is_readable($historyFile)) {
        // Discard history from a previous day (same behaviour as yourchat)
        if (date('Y-m-d', filemtime($historyFile)) === date('Y-m-d')) {
            $raw = file_get_contents($historyFile);
            $msgs = json_decode($raw, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($msgs)) {
                $overlayHistory = array_slice($msgs, -50); // at most 50 recent messages
            }
        }
    }
}

$settingsJson = json_encode(
    $injectedSettings,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$historyJson = json_encode(
    $overlayHistory,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
$badgeCacheJson = json_encode(
    empty($overlayBadgeCache) ? (object)[] : $overlayBadgeCache,
    JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE
);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Chat Overlay</title>
    <script src="https://cdn.socket.io/4.8.3/socket.io.min.js"></script>
    <script src="js/specter-ws.js"></script>
    <link rel="stylesheet" href="index.css?v=<?php echo filemtime(__DIR__ . '/index.css'); ?>">
    <style>
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body {
            background: transparent;
            font-family: "Inter", "Segoe UI", system-ui, sans-serif;
            font-size: 16px;
            overflow: hidden;
            width: 100vw;
            height: 100vh;
            display: flex;
            flex-direction: column;
            justify-content: flex-end;
        }
    </style>
</head>
<body>
<div id="chat-overlay-page-container"></div>
<script>
    // Settings injected server-side from the user's yourchat configuration.
    // Filters and nicknames are shared between yourchat and this overlay.
    const OVERLAY_SETTINGS = <?php echo $settingsJson; ?>;
    const OVERLAY_HISTORY = <?php echo $historyJson; ?>;
    // Badge image URLs fetched from Twitch Helix API (global + channel-specific).
    // Structure: { set_id: { version_id: image_url } }
    const OVERLAY_BADGE_CACHE = <?php echo $badgeCacheJson; ?>;
</script>
<script>
    (function () {
        const params = new URLSearchParams(window.location.search);
        const code = params.get('code');
        const maxMessages = parseInt(params.get('max') || '20', 10);
        // Random per-instance ID so several Chat Overlay browser sources can
        // register on the same channel without colliding on the WebSocket
        // client name - the server disconnects any client that registers with a
        // duplicate "{channel} - {name}" identity. Every instance loads AND
        // saves the same persisted history (written atomically server-side), so
        // chat survives scene switches and source reloads no matter how many
        // sources are active.
        const instanceId = Math.random().toString(36).slice(2, 8);

        function showOverlayError(message, type) {
            let banner = document.getElementById('overlayErrorBanner');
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
                banner._timeoutId = setTimeout(() => { banner.style.display = 'none'; }, 6000);
            }
        }

        function setConnectionStatus(text, state) {
            let status = document.getElementById('overlayConnectionStatus');
            if (!status) {
                status = document.createElement('div');
                status.id = 'overlayConnectionStatus';
                status.className = 'overlay-connection-status';
                document.body.appendChild(status);
            }
            status.textContent = text;
            status.dataset.state = state;
        }

        const username = <?php echo json_encode($username); ?>;

        if (!code) {
            showOverlayError('No code provided in the URL', 'danger');
            return;
        }
        if (!username) {
            showOverlayError('Invalid code provided in the URL', 'danger');
            return;
        }
        const container = document.getElementById('chat-overlay-page-container');
        let messageBuffer = Array.isArray(OVERLAY_HISTORY) ? OVERLAY_HISTORY.slice() : [];
        let saveTimer = null;
        async function saveHistory() {
            if (!code) return;
            try {
                await fetch('?action=save_history&code=' + encodeURIComponent(code), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(messageBuffer.slice(-100)),
                });
            } catch (_) { /* best-effort - overlay still works if save fails */ }
        }
        // Debounced save - triggers 5 s after the last new message so the file
        // stays current without hammering the server on every single message.
        function scheduleSave() {
            if (saveTimer) clearTimeout(saveTimer);
            saveTimer = setTimeout(saveHistory, 5000);
        }
        // Filtering
        // Returns true if the message should be hidden (matches a username or
        // phrase filter set by the streamer in yourchat).
        function isMessageFiltered(username, displayName, messageText) {
            const u = (username    || '').toLowerCase();
            const d = (displayName || '').toLowerCase();
            const m = (messageText || '').toLowerCase();
            const userFilters = OVERLAY_SETTINGS.filters_usernames || [];
            if (userFilters.some(f => {
                const fl = f.toLowerCase();
                return fl === u || fl === d;
            })) return true;
            const msgFilters = OVERLAY_SETTINGS.filters_messages || [];
            if (msgFilters.some(f => m.includes(f.toLowerCase()))) return true;
            return false;
        }
        // Nicknames
        // Returns the custom nickname for a Twitch user ID, or null if not set.
        function getNickname(userId) {
            const nicknames = OVERLAY_SETTINGS.nicknames || {};
            const entry = nicknames[userId];
            return (entry && entry.nickname) ? entry.nickname : null;
        }
        // Color readability
        // Lightens colours that would be hard to read on a dark overlay, and
        // converts absent / black colours to white.
        function adjustColorForReadability(color) {
            if (!color || color === '' || color === '#000000') return '#ffffff';
            let hex = String(color).trim();
            if (hex.toLowerCase().startsWith('0x')) hex = hex.slice(2);
            hex = hex.replace('#', '');
            let r, g, b;
            if (hex.length === 3) {
                r = parseInt(hex[0] + hex[0], 16);
                g = parseInt(hex[1] + hex[1], 16);
                b = parseInt(hex[2] + hex[2], 16);
            } else if (hex.length === 6) {
                r = parseInt(hex.substring(0, 2), 16);
                g = parseInt(hex.substring(2, 4), 16);
                b = parseInt(hex.substring(4, 6), 16);
            } else {
                return '#ffffff';
            }
            const luminance = (0.299 * r + 0.587 * g + 0.114 * b) / 255;
            if (luminance < 0.4) {
                const factor = 0.5 / luminance;
                r = Math.min(255, Math.floor(r * factor));
                g = Math.min(255, Math.floor(g * factor));
                b = Math.min(255, Math.floor(b * factor));
            }
            const toHex = n => { const h = Math.round(n).toString(16); return h.length === 1 ? '0' + h : h; };
            return `#${toHex(r)}${toHex(g)}${toHex(b)}`;
        }
        // Badge rendering - uses the server-injected Helix API cache
        // (global badges + channel-specific subscriber/bits tiers for this streamer)
        function parseBadges(badgeStr) {
            if (!badgeStr) return [];
            return badgeStr.split(',').map(b => {
                const [name, version] = b.split('/');
                return { name: name || '', version: version || '1' };
            }).filter(b => b.name);
        }
        function buildBadgeHtml(badgeStr) {
            return parseBadges(badgeStr).map(b => {
                const url = (OVERLAY_BADGE_CACHE[b.name] || {})[b.version];
                if (!url) return '';
                const name = escapeHtml(b.name);
                return `<img class="chat-overlay-page-badge-img" src="${escapeHtml(url)}" alt="${name}" title="${name}" onerror="this.style.display='none'">`;
            }).join('');
        }
        // Emote rendering
        // Parse "30259:0-6/425618:18-24" → map of charStart → {id, end}
        function parseEmotes(emotesStr) {
            if (!emotesStr) return {};
            const map = {};
            emotesStr.split('/').forEach(part => {
                const [id, ranges] = part.split(':');
                if (!id || !ranges) return;
                ranges.split(',').forEach(range => {
                    const [start, end] = range.split('-').map(Number);
                    map[start] = { id, end };
                });
            });
            return map;
        }
        function buildMessageHtml(text, emotesStr) {
            const emoteMap = parseEmotes(emotesStr);
            if (Object.keys(emoteMap).length === 0) return escapeHtml(text);
            let result = '';
            let i = 0;
            const chars = [...text]; // Unicode-safe split
            while (i < chars.length) {
                if (emoteMap[i]) {
                    const { id, end } = emoteMap[i];
                    const emoteName = chars.slice(i, end + 1).join('');
                    result += `<img class="chat-overlay-page-emote" src="https://static-cdn.jtvnw.net/emoticons/v2/${id}/default/dark/1.0" alt="${escapeHtml(emoteName)}" title="${escapeHtml(emoteName)}">`;
                    i = end + 1;
                } else {
                    result += escapeHtml(chars[i]);
                    i++;
                }
            }
            return result;
        }
        function escapeHtml(str) {
            return String(str)
                .replace(/&/g, '&amp;')
                .replace(/</g, '&lt;')
                .replace(/>/g, '&gt;')
                .replace(/"/g, '&quot;');
        }
        // Message rendering
        // isHistory = true: render without slide-in animation and skip buffering
        function addMessage(data, isHistory) {
            // Strip Twitch /me action wrapper (\x01ACTION ...\x01)
            if (data.message && data.message.charCodeAt(0) === 1) {
                data = Object.assign({}, data, {
                    message: data.message.replace(/^\x01ACTION\s?/, '').replace(/\x01$/, '')
                });
            }
            if (data.message_id && container.querySelector(`[data-msg-id="${CSS.escape(data.message_id)}"]`)) {
                return;
            }
            // Apply username / phrase filters shared with yourchat
            if (isMessageFiltered(data.username, data.display_name, data.message)) return;
            // Use custom nickname if the streamer has set one for this user
            const nickname = getNickname(data.user_id);
            const displayName = nickname || data.display_name || data.username || 'Unknown';
            const color = adjustColorForReadability(data.color);
            const badgeHtml = buildBadgeHtml(data.badges || '');
            const msgHtml   = buildMessageHtml(data.message || '', data.emotes || '');
            const el = document.createElement('div');
            el.className = 'chat-overlay-page-message' + (isHistory ? ' no-anim' : '');
            el.dataset.msgId = data.message_id || '';
            el.dataset.userId = data.user_id || '';
            el.innerHTML = `
                <div class="chat-overlay-page-inner">
                    <span class="chat-overlay-page-badges">${badgeHtml}</span><span class="chat-overlay-page-author" style="color:${escapeHtml(color)}">${escapeHtml(displayName)}:</span>
                    <span class="chat-overlay-page-text">${msgHtml}</span>
                </div>`;
            container.appendChild(el);
            if (!isHistory) {
                // Track live messages for shared history persistence
                messageBuffer.push(data);
                if (messageBuffer.length > 100) messageBuffer.shift();
                scheduleSave();
            }
            enforceMax();
        }
        function enforceMax() {
            while (container.children.length > maxMessages) {
                container.children[0].remove();
            }
        }
        function removeMatching(matches) {
            container.querySelectorAll('.chat-overlay-page-message').forEach(el => {
                if (matches(el.dataset)) {
                    el.classList.add('removing');
                    el.addEventListener('animationend', () => el.remove(), { once: true });
                    setTimeout(() => { if (el.parentNode) el.remove(); }, 400);
                }
            });
        }
        // Also drop it from the saved history so a deleted message does not come back on an OBS refresh
        function removeMessage(msgId) {
            if (!msgId) return;
            removeMatching(ds => ds.msgId === msgId);
            messageBuffer = messageBuffer.filter(m => m.message_id !== msgId);
            scheduleSave();
        }
        // Timeout or ban: remove everything that user has said
        function removeUserMessages(userId) {
            if (!userId) return;
            removeMatching(ds => ds.userId === userId);
            messageBuffer = messageBuffer.filter(m => String(m.user_id) !== userId);
            scheduleSave();
        }
        function clearChat() {
            container.innerHTML = '';
        }
        // Clear the visible overlay AND wipe persisted history so the chat
        // doesn't repopulate (here or on the next OBS refresh). Used for both a
        // mod /clear (CHAT_CLEAR) and the stream going offline (STREAM_OFFLINE).
        function clearChatAndHistory() {
            clearChat();
            messageBuffer = [];
            if (saveTimer) { clearTimeout(saveTimer); saveTimer = null; }
            if (code) {
                fetch('?action=save_history&code=' + encodeURIComponent(code), {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify([]),
                }).catch(() => { /* best-effort - overlay still clears visually */ });
            }
        }
        // Render today's chat history before connecting so the overlay is populated immediately
        if (messageBuffer.length > 0) {
            messageBuffer.forEach(msg => addMessage(msg, true));
        }
        // Refresh filters & nicknames from the server every 60 s so changes
        // made in yourchat are reflected without reloading the overlay.
        async function refreshSettings() {
            try {
                const res = await fetch('?action=get_settings&code=' + encodeURIComponent(code));
                if (!res.ok) return;
                const data = await res.json();
                if (data.filters_usernames) OVERLAY_SETTINGS.filters_usernames = data.filters_usernames;
                if (data.filters_messages)  OVERLAY_SETTINGS.filters_messages  = data.filters_messages;
                if (data.nicknames)         OVERLAY_SETTINGS.nicknames         = data.nicknames;
            } catch (_) { /* best-effort */ }
        }
        setInterval(refreshSettings, 60000);
        // Flush history on page unload (refresh / close) as a fallback
        window.addEventListener('beforeunload', () => {
            if (messageBuffer.length === 0) return;
            const url = '?action=save_history&code=' + encodeURIComponent(code);
            const body = JSON.stringify(messageBuffer.slice(-100));
            navigator.sendBeacon(url, new Blob([body], { type: 'application/json' }));
        });
        // WebSocket via SpecterOverlayWS (SUCCESS-gated ready + progressive backoff)
        SpecterOverlayWS.create({
            multiInstance: true,
            code: code,
            channel: 'Overlay',
            name: 'Chat Overlay ' + instanceId,
            onStatus: setConnectionStatus,
            bind: (socket) => {
                socket.on('CHAT_MESSAGE', data => addMessage(data, false));
                socket.on('CHAT_CLEAR', () => clearChatAndHistory());
                socket.on('CHAT_MESSAGE_DELETE', data => {
                    if (!data) return;
                    if (data.message_id) removeMessage(data.message_id);
                    else if (data.user_id) removeUserMessages(String(data.user_id));
                });
                // Stream went offline - clear the overlay so it doesn't carry old
                // messages into the next stream.
                socket.on('STREAM_OFFLINE', () => clearChatAndHistory());
                // Dashboard "Refresh Overlay" - full page reload so PHP re-fetches settings.
                socket.on('OVERLAY_REFRESH', (data) => {
                    console.log('OVERLAY_REFRESH received - reloading', data);
                    const meta = document.createElement('meta');
                    meta.setAttribute('http-equiv', 'refresh');
                    meta.setAttribute('content', '0');
                    document.head.appendChild(meta);
                });
            }
        }).connect();
    })();
</script>
</body>
</html>