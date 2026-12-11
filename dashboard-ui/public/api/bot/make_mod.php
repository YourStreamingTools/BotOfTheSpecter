<?php
// GET: is BotOfTheSpecter a moderator on this channel. POST: make it one, with the signed-in broadcaster's own token.
require_once dirname(__DIR__) . '/_live.php';
$token = (string) ($_SESSION['access_token'] ?? '');
$broadcasterId = (string) ($_SESSION['twitchUserId'] ?? '');
$blocked = !empty($_SESSION['is_demo']) || !empty($_SESSION['admin_act_as_active']);
session_write_close();
require_once '/var/www/config/twitch.php';

const BOT_TWITCH_ID = '971436498';

function mm_out(int $code, array $body): never
{
    http_response_code($code);
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode($body);
    exit();
}

function mm_helix(string $method, string $query, ?array $body, string $token, string $clientID): array
{
    $ch = curl_init('https://api.twitch.tv/helix/moderation/moderators' . $query);
    $headers = ['Authorization: Bearer ' . $token, 'Client-Id: ' . $clientID];
    $opts = [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CUSTOMREQUEST => $method];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts[CURLOPT_POSTFIELDS] = json_encode($body);
    }
    $opts[CURLOPT_HTTPHEADER] = $headers;
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    return ['code' => $code, 'data' => is_string($raw) ? json_decode($raw, true) : null];
}

if ($blocked) mm_out(403, ['success' => false, 'message' => 'This account cannot change moderators.']);
if ($token === '' || $broadcasterId === '' || empty($clientID)) mm_out(401, ['success' => false, 'session_expired' => true, 'message' => 'Session expired - please sign in again.']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $r = mm_helix('POST', '', ['broadcaster_id' => $broadcasterId, 'user_id' => BOT_TWITCH_ID], $token, $clientID);
    if ($r['code'] === 204) mm_out(200, ['success' => true, 'is_mod' => true]);
    if ($r['code'] === 401) beta_twitch_401();
    $msg = match ($r['code']) {
        400 => null,
        403 => 'Twitch did not allow this. Sign out and back in so the dashboard can ask for moderator permission.',
        422 => 'The bot is a VIP on your channel. Remove its VIP status first, then try again.',
        429 => 'Twitch is busy. Try again in a moment.',
        default => 'Twitch could not add the bot. Try again, or use /mod BotOfTheSpecter in chat.',
    };
    // Twitch answers 400 when the bot is already a moderator
    if ($r['code'] === 400) {
        $twMsg = strtolower((string) ($r['data']['message'] ?? ''));
        if (str_contains($twMsg, 'already')) mm_out(200, ['success' => true, 'is_mod' => true]);
        $msg = 'Twitch could not add the bot. Use /mod BotOfTheSpecter in chat instead.';
    }
    mm_out(200, ['success' => false, 'message' => $msg]);
}

$r = mm_helix('GET', '?broadcaster_id=' . urlencode($broadcasterId) . '&user_id=' . BOT_TWITCH_ID, null, $token, $clientID);
if ($r['code'] === 401) beta_twitch_401();
if ($r['code'] !== 200 || !is_array($r['data']['data'] ?? null)) mm_out(200, ['success' => true, 'is_mod' => null]);
mm_out(200, ['success' => true, 'is_mod' => count($r['data']['data']) > 0]);
