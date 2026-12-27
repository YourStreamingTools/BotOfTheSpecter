<?php

function fetchData($url) {
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, 1);
    curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 2);
    curl_setopt($ch, CURLOPT_TIMEOUT, 5);
    $response = curl_exec($ch);
if ($response === false) {
        return null;
    }
    return json_decode($response, true);
}

function pingServer($host, $port) {
    $starttime = microtime(true);
    $file = @fsockopen($host, $port, $errno, $errstr, 2);
    $stoptime = microtime(true);
    $status = 0;
    if (!$file) {
        $status = -1;  // Site is down
    } else {
        fclose($file);
        $status = ($stoptime - $starttime) * 1000;
        $status = floor($status);
    }
    return $status;
}

require_once __DIR__ . '/includes/host_metrics.php';

function loadStatusHostsConfig(): array {
    $path = is_file('/var/www/config/status_hosts.php')
        ? '/var/www/config/status_hosts.php'
        : (__DIR__ . '/../config/status_hosts.php');
    $cfg = is_file($path) ? (include $path) : [];
    return is_array($cfg) ? $cfg : [];
}

function loadWebIdentity(): array {
    $path = is_file('/var/www/config/web_identity.php')
        ? '/var/www/config/web_identity.php'
        : (__DIR__ . '/../config/web_identity.php');
    $cfg = is_file($path) ? (include $path) : [];
    return is_array($cfg) ? $cfg : [];
}

$mainConfig = include '/var/www/config/main.php';
$maintenanceMode = $mainConfig['maintenanceMode'] ?? false;
$maintenanceMessage = $mainConfig['maintenanceMessage'] ?? '';
$statusHostsCfg = loadStatusHostsConfig();
$webIdentity = loadWebIdentity();

// Never let a browser or intermediary proxy cache this page or its AJAX
// response - maintenance state must always reflect the live config.
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// JSON endpoint for the JS polling
if (isset($_GET['ajax'])) {
    header('Content-Type: application/json');
    // Serve the shared cached payload while it's fresh so concurrent pollers
    // share one ping/API/DB fan-out per window instead of each redoing it.
    $cacheFile = sys_get_temp_dir() . '/specter_status.json';
    if (is_file($cacheFile) && (time() - filemtime($cacheFile)) < 45) {
        readfile($cacheFile);
        exit;
    }
    // Failed queries must return false (not throw) so the guards below can
    // degrade to defaults and the endpoint still emits valid JSON.
    mysqli_report(MYSQLI_REPORT_OFF);
    include '/var/www/config/db_connect.php';

    // Host inventory from config/status_hosts.php (web hosts + services).
    // Adding web2 is config-only once health_metrics.php is on that host.
    $webHosts = is_array($statusHostsCfg['web_hosts'] ?? null) ? $statusHostsCfg['web_hosts'] : [];
    $serviceHosts = is_array($statusHostsCfg['services'] ?? null) ? $statusHostsCfg['services'] : [];
    $localWebId = (string) ($webIdentity['server_name']
        ?? $statusHostsCfg['local_web_id']
        ?? 'web1');

    $hostStatuses = [];
    $serverDisplayNames = [];
    foreach ($webHosts as $host) {
        if (!is_array($host) || empty($host['id'])) {
            continue;
        }
        $id = (string) $host['id'];
        $label = (string) ($host['label'] ?? $id);
        $serverDisplayNames[$id] = $label;
        $pingHost = (string) ($host['ping_host'] ?? '');
        $pingPort = (int) ($host['ping_port'] ?? 443);
        $ping = $pingHost !== '' ? pingServer($pingHost, $pingPort) : -1;
        $hostStatuses[] = [
            'id' => $id,
            'label' => $label,
            'status' => $ping >= 0 ? 'OK' : 'OFF',
            'ping' => $ping,
        ];
    }
    foreach ($serviceHosts as $host) {
        if (!is_array($host) || empty($host['id'])) {
            continue;
        }
        $id = (string) $host['id'];
        $label = (string) ($host['label'] ?? $id);
        $serverDisplayNames[$id] = $label;
        $pingHost = (string) ($host['ping_host'] ?? '');
        $pingPort = (int) ($host['ping_port'] ?? 443);
        $ping = $pingHost !== '' ? pingServer($pingHost, $pingPort) : -1;
        $hostStatuses[] = [
            'id' => $id,
            'label' => $label,
            'status' => $ping >= 0 ? 'OK' : 'OFF',
            'ping' => $ping,
        ];
    }
    // Back-compat keys used by older cached clients / partial deploys
    $web1Status = ['status' => 'OFF', 'ping' => -1];
    $databaseServiceStatus = ['status' => 'OFF', 'ping' => -1];
    $apiServiceStatus = ['status' => 'OFF', 'ping' => -1];
    $notificationServiceStatus = ['status' => 'OFF', 'ping' => -1];
    $botServerStatus = ['status' => 'OFF', 'ping' => -1];
    foreach ($hostStatuses as $hs) {
        if ($hs['id'] === 'web1') {
            $web1Status = ['status' => $hs['status'], 'ping' => $hs['ping']];
        } elseif ($hs['id'] === 'sql') {
            $databaseServiceStatus = ['status' => $hs['status'], 'ping' => $hs['ping']];
        } elseif ($hs['id'] === 'api') {
            $apiServiceStatus = ['status' => $hs['status'], 'ping' => $hs['ping']];
        } elseif ($hs['id'] === 'websocket') {
            $notificationServiceStatus = ['status' => $hs['status'], 'ping' => $hs['ping']];
        } elseif ($hs['id'] === 'bots') {
            $botServerStatus = ['status' => $hs['status'], 'ping' => $hs['ping']];
        }
    }

    // Fetch version data
    $versionData = fetchData('https://api.botofthespecter.com/versions');
    // v6_version is the older name for the same field
    $specterVersion = $versionData['specter_systems'] ?? $versionData['v6_version'] ?? null;
    $discordVersion = $versionData['discord_bot'] ?? null;

    // Fetch public API request limits
    $songData = fetchData('https://api.botofthespecter.com/api/song');
    $songRequestsRemaining = $songData['requests_remaining'] ?? null;

    $exchangeRateData = fetchData('https://api.botofthespecter.com/api/exchangerate');
    $exchangeRateRequestsRemaining = $exchangeRateData['requests_remaining'] ?? null;

    $weatherData = fetchData('https://api.botofthespecter.com/api/weather');
    $weatherRequestsRemaining = $weatherData['requests_remaining'] ?? null;

    // Live system metrics: every web host metrics_url + each service metrics_url.
    // Local /proc fallback when this machine is that web host and remote fetch fails.
    $metrics = [];
    $appendMetric = static function (array &$metrics, array $m, string $fallbackName): void {
        if (empty($m['ok'])) {
            return;
        }
        $metrics[] = [
            'server_name' => (string) ($m['server_name'] ?? $fallbackName),
            'cpu_percent' => $m['cpu_percent'] ?? null,
            'ram_percent' => $m['ram_percent'] ?? null,
            'ram_used' => $m['ram_used'] ?? null,
            'ram_total' => $m['ram_total'] ?? null,
            'disk_percent' => $m['disk_percent'] ?? null,
            'disk_used' => $m['disk_used'] ?? null,
            'disk_total' => $m['disk_total'] ?? null,
            'net_sent' => $m['net_sent'] ?? null,
            'net_recv' => $m['net_recv'] ?? null,
        ];
    };

    foreach ($webHosts as $host) {
        if (!is_array($host) || empty($host['id'])) {
            continue;
        }
        $id = (string) $host['id'];
        $url = trim((string) ($host['metrics_url'] ?? ''));
        $m = $url !== '' ? fetchData($url) : null;
        if ((!is_array($m) || empty($m['ok'])) && $id === $localWebId) {
            $m = specter_collect_host_metrics($id, 'web');
        }
        if (is_array($m)) {
            $appendMetric($metrics, $m, $id);
        }
    }
    foreach ($serviceHosts as $host) {
        if (!is_array($host) || empty($host['id'])) {
            continue;
        }
        $id = (string) $host['id'];
        $url = trim((string) ($host['metrics_url'] ?? ''));
        if ($url === '') {
            continue;
        }
        $m = fetchData($url);
        if (is_array($m)) {
            $appendMetric($metrics, $m, $id);
        }
    }

    // Fetch chat message counts by bot system.
    // Cast to int so JSON emits numbers (mysqli returns numeric columns as strings;
    // string += in JS concatenates and produces absurd messages/min rates).
    // Every Twitch counter is one SpecterSystems total, so messages sent before the single bot still count.
    $botMessageCounts = [];
    $result = $conn->query("SELECT bot_system, messages_sent FROM bot_messages");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $system = strpos($row['bot_system'], 'twitch_') === 0 ? 'specter' : $row['bot_system'];
            if ($system === 'specter' || $system === 'discordbot') {
                $botMessageCounts[$system] = ($botMessageCounts[$system] ?? 0) + (int) $row['messages_sent'];
            }
        }
    }

    // Fetch total users
    $totalUsers = null;
    $result = $conn->query("SELECT COUNT(*) as count FROM users WHERE COALESCE(is_demo, 0) = 0");
    if ($result) {
        $totalUsers = $result->fetch_assoc()['count'] ?? null;
    }

    // Fetch users by signup year (last 4 years)
    $usersByYear = [];
    $result = $conn->query("SELECT YEAR(signup_date) as year, COUNT(*) as count FROM users WHERE COALESCE(is_demo, 0) = 0 GROUP BY YEAR(signup_date) ORDER BY year DESC LIMIT 4");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $usersByYear[] = $row;
        }
    }

    // Fetch beta users
    $betaUsers = [];
    $result = $conn->query("SELECT twitch_display_name FROM users WHERE beta_access = '1' AND COALESCE(is_demo, 0) = 0 AND twitch_display_name NOT IN ('BotOfTheSpecter', 'GamingForAustralia') ORDER BY id");
    if ($result) {
        while ($row = $result->fetch_assoc()) {
            $betaUsers[] = $row['twitch_display_name'];
        }
    }

    // Whether the shared bot service is up, from the bots control API. Only the joined channel
    // count goes out, never channel names or PIDs on this public status page.
    $joinedChannels = null;
    $botsInventory = null;
    foreach ([
        '/var/www/dashboard/includes/bots_api_client.php',
        __DIR__ . '/../dashboard/includes/bots_api_client.php',
    ] as $botsClientPath) {
        if (is_file($botsClientPath)) {
            require_once $botsClientPath;
            break;
        }
    }
    if (function_exists('bots_api_running_bots')) {
        $botsResp = bots_api_running_bots();
        if (!empty($botsResp['ok']) && is_array($botsResp['data'])) {
            $botsInventory = $botsResp['data'];
        }
    } else {
        // Fallback when dashboard include is not on this host: same auth as
        // bots_api_client (config + admin_api_keys service=bots), short timeout.
        $botsCfgPath = is_file('/var/www/config/bots_api.php')
            ? '/var/www/config/bots_api.php'
            : (__DIR__ . '/../config/bots_api.php');
        $botsCfg = is_file($botsCfgPath) ? (include $botsCfgPath) : [];
        if (!is_array($botsCfg)) {
            $botsCfg = [];
        }
        $botsBase = rtrim((string) ($botsCfg['base_url'] ?? 'https://bots.botofthespecter.com'), '/');
        $botsService = strtolower(trim((string) ($botsCfg['admin_service'] ?? 'bots'))) ?: 'bots';
        $botsKey = (string) ($botsCfg['control_key'] ?? '');
        if ($botsKey === '' && isset($conn) && $conn) {
            $stmt = $conn->prepare('SELECT api_key FROM admin_api_keys WHERE LOWER(service) = LOWER(?) LIMIT 1');
            if ($stmt) {
                $stmt->bind_param('s', $botsService);
                $stmt->execute();
                $keyRes = $stmt->get_result();
                $keyRow = $keyRes ? $keyRes->fetch_assoc() : null;
                $stmt->close();
                if ($keyRow && !empty($keyRow['api_key'])) {
                    $botsKey = (string) $keyRow['api_key'];
                }
            }
        }
        if ($botsKey !== '') {
            $ch = curl_init($botsBase . '/api/running_bots');
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 2,
                CURLOPT_HTTPHEADER => [
                    'Accept: application/json',
                    'X-API-KEY: ' . $botsKey,
                    'X-BOTS-CONTROL-KEY: ' . $botsKey,
                ],
                CURLOPT_SSL_VERIFYPEER => true,
            ]);
            $raw = curl_exec($ch);
            $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            if ($raw !== false && $http >= 200 && $http < 300) {
                $decoded = json_decode($raw, true);
                if (is_array($decoded)) {
                    $botsInventory = $decoded;
                }
            }
        }
    }
    if (is_array($botsInventory)) {
        $joinedChannels = 0;
        if (!empty($botsInventory['v6_host'])) {
            $result = $conn->query("SELECT COUNT(*) AS count FROM users WHERE v6_joined = 1 AND v6_status = 'joined'");
            $joinedChannels = $result ? (int) $result->fetch_assoc()['count'] : null;
        }
    }

    $data = [
        'maintenanceMode' => $maintenanceMode,
        'maintenanceMessage' => $maintenanceMessage,
        // Preferred: ordered list from status_hosts.php (supports N web servers)
        'hostStatuses' => $hostStatuses,
        'serverDisplayNames' => $serverDisplayNames,
        // Back-compat for older clients
        'apiServiceStatus' => $apiServiceStatus,
        'databaseServiceStatus' => $databaseServiceStatus,
        'notificationServiceStatus' => $notificationServiceStatus,
        'botServerStatus' => $botServerStatus,
        'web1Status' => $web1Status,
        'specterVersion' => $specterVersion,
        'discordVersion' => $discordVersion,
        'songRequestsRemaining' => $songRequestsRemaining,
        'exchangeRateRequestsRemaining' => $exchangeRateRequestsRemaining,
        'weatherRequestsRemaining' => $weatherRequestsRemaining,
        'metrics' => $metrics,
        'botMessageCounts' => $botMessageCounts,
        // When this payload was built (unix seconds). Preserved in the shared
        // cache so clients can tell a cache hit from a fresh sample and avoid
        // treating identical snapshots as a zero-rate interval.
        'generatedAt' => time(),
        'joinedChannels' => $joinedChannels,
        'totalUsers' => $totalUsers,
        'usersByYear' => $usersByYear,
        'betaUsers' => $betaUsers
    ];
    $json = json_encode($data);
    // Atomic cache write so a concurrent poller never reads a partial file
    $tmp = tempnam(sys_get_temp_dir(), 'specterstatus');
    if ($tmp !== false && file_put_contents($tmp, $json) !== false) {
        if (!@rename($tmp, $cacheFile)) {
            @unlink($tmp);
        }
    }
    echo $json;
    exit;
}
// OBS browser source: keep this PHP HTML board. Do not swap GET for the React SPA.
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="color-scheme" content="dark">
    <title>BotOfTheSpecter Status</title>
    <link rel="icon" href="https://cdn.botofthespecter.com/logo.png">
    <link rel="apple-touch-icon" href="https://cdn.botofthespecter.com/logo.png">
    <script>
        // The board scales to fit its browser source. ?res=720 or ?res=1080 forces one size.
        (function () {
            var res = new URLSearchParams(window.location.search).get('res');
            if (res === '720' || res === '1080') document.documentElement.classList.add('fixed', 'res-' + res);
        })();
    </script>
    <style>
        /* Always dark, with the same colours as the dashboard (dashboard-ui/src/index.css) */
        :root {
            color-scheme: dark;
            --bg: #0d0f14; --panel: #161a23; --panel-2: #1c2130; --line: #262c3b; --text: #e8eaf0; --muted: #9ba4b5;
            --accent: #9b6bff; --accent-dim: #4b3a78; --green: #3ccf8e; --red: #ff5d6c; --amber: #f5c518;
            --ok-bg: #12281f; --ok-line: #2f9e6d; --ok-ink: #9ff0c9; --err-bg: #331a22; --err-line: #d0485a; --err-ink: #ffc2c8;
            --warn-bg: #2b2611; --warn-line: #b8930f; --warn-ink: #ffe28a;
        }
        /* One rem is 1/80 of the width and 1/45 of the height: 16px at 1280x720, 24px at 1920x1080 */
        html { font-size: clamp(14px, min(1.25vw, 2.2222vh), 64px); background: var(--bg); }
        html.res-720 { font-size: 16px; }
        html.res-1080 { font-size: 24px; }
        * { box-sizing: border-box; min-width: 0; }
        body { margin: 0; background: var(--bg); color: var(--text); font: 400 .875rem/1.4 'Segoe UI', Roboto, 'Noto Sans', 'Helvetica Neue', 'Liberation Sans', Arial, sans-serif; font-variant-numeric: tabular-nums; }
        h1, h2, p { margin: 0; }
        [hidden] { display: none !important; }
        main { min-height: max(100vh, 45rem); padding: 1.125rem 1.25rem; display: flex; flex-direction: column; gap: .75rem; }
        html.fixed main { width: 80rem; min-height: 45rem; }
        .card { background: var(--panel); border: 1px solid var(--line); border-radius: .875rem; }
        h2 { font-size: .9375rem; font-weight: 700; line-height: 1.3; }
        .muted { color: var(--muted); }
        header { display: flex; justify-content: space-between; align-items: center; gap: 1rem; }
        .brand { display: flex; align-items: center; gap: .625rem; }
        .brand img { width: 3.75rem; height: 3.75rem; margin: -.75rem -.375rem -.75rem -.5rem; }
        h1 { font-size: 1.25rem; font-weight: 700; line-height: 1.2; }
        .clock { display: flex; gap: 1.125rem; color: var(--muted); }
        .clock strong { color: var(--text); }
        .maintenance { display: flex; align-items: baseline; gap: .625rem; padding: .625rem .875rem; border-radius: .625rem; background: var(--warn-bg); border: 1px solid var(--warn-line); color: var(--warn-ink); font-weight: 500; }
        .hero { display: flex; align-items: center; justify-content: space-between; gap: 1.5rem; padding: .875rem 1.25rem; background: linear-gradient(135deg, #211c33, var(--panel) 60%); }
        .hero.down { background: linear-gradient(135deg, var(--err-bg), var(--panel) 60%); border-color: var(--err-line); }
        .verdict { display: flex; align-items: center; gap: 1rem; }
        .verdict svg { width: 3.125rem; height: 3.125rem; flex: none; fill: none; stroke-linecap: round; stroke-linejoin: round; }
        .verdict circle { fill: var(--panel-2); stroke: var(--line); stroke-width: 2; }
        .verdict path { stroke-width: 4; display: none; }
        .hero.up circle { fill: var(--ok-bg); stroke: var(--ok-line); }
        .hero.up .tick { display: block; stroke: var(--green); }
        .hero.down circle { fill: var(--err-bg); stroke: var(--err-line); }
        .hero.down .alert { display: block; stroke: var(--red); }
        .headline { font-size: 1.6875rem; font-weight: 700; line-height: 1.15; }
        .verdict .muted { margin-top: .1875rem; font-size: .9375rem; }
        .figures { display: flex; gap: 2.125rem; flex: none; }
        .fig { display: flex; flex-direction: column; gap: .0625rem; }
        .fig b { font-size: 1.625rem; line-height: 1.1; min-height: 1.1em; }
        .fig span { color: var(--muted); }
        .middle { flex: 1 0 auto; display: grid; grid-template-columns: minmax(0, 1fr) 24.375rem; gap: .75rem; }
        .servers { padding: .875rem .375rem .25rem; display: flex; flex-direction: column; gap: .5rem; }
        .servers h2 { padding: 0 .625rem; }
        table { width: 100%; flex: 1; table-layout: fixed; border-collapse: separate; border-spacing: 0; }
        th, td { padding: 0 .625rem; text-align: left; vertical-align: middle; border-bottom: 1px solid var(--line); }
        thead th { padding-bottom: .375rem; font-size: .8125rem; font-weight: 500; color: var(--muted); }
        tbody th { font-size: .9375rem; font-weight: 600; }
        tbody th, tbody td { height: 2.625rem; }
        tbody tr:last-child > * { border-bottom: 0; }
        tr.down > * { background: var(--err-bg); }
        .state { display: flex; align-items: center; gap: .5rem; white-space: nowrap; color: var(--muted); }
        .pill { flex: none; padding: .125rem .625rem; border-radius: 999px; font-size: .8125rem; font-weight: 700; background: var(--ok-bg); border: 1px solid var(--ok-line); color: var(--ok-ink); }
        tr.down .pill { background: var(--err-bg); border-color: var(--err-line); color: var(--err-ink); }
        .meter-top { display: flex; justify-content: space-between; align-items: baseline; gap: .375rem; white-space: nowrap; margin-bottom: .3125rem; }
        .meter-top b { font-size: .9375rem; }
        .meter-top span, .net { font-size: .8125rem; color: var(--muted); }
        .net span { display: block; white-space: nowrap; }
        .bar { height: .3125rem; border-radius: 999px; background: var(--line); overflow: hidden; }
        .bar i { display: block; height: 100%; border-radius: 999px; background: var(--accent); }
        .bar i.high { background: var(--amber); }
        .bar i.full { background: var(--red); }
        .side { display: grid; grid-template-rows: minmax(0, 1.15fr) minmax(0, 1fr); gap: .75rem; }
        .pair { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: .75rem; }
        .side .card { padding: .875rem; display: flex; flex-direction: column; justify-content: space-between; gap: .5rem; }
        .card-top { display: flex; justify-content: space-between; align-items: baseline; }
        .card-top b, .side .fig b { font-size: 1.375rem; line-height: 1.1; }
        .years { flex: 1; min-height: 5.5rem; display: flex; gap: .5rem; }
        .year { flex: 1; display: flex; flex-direction: column; align-items: center; justify-content: flex-end; gap: .1875rem; font-size: .8125rem; line-height: 1.2; color: var(--muted); }
        .year b { color: var(--text); }
        .year div { width: 100%; flex: 0 1 auto; min-height: 3px; border-radius: .25rem .25rem 0 0; background: var(--accent-dim); }
        .year:last-child div { background: var(--accent); }
        .limits { padding-block: .75rem !important; }
        .limits div { display: flex; justify-content: space-between; align-items: baseline; padding-top: .375rem; border-top: 1px solid var(--line); color: var(--muted); }
        .limits b { font-size: 1rem; color: var(--text); }
        .friends { padding: .75rem .875rem; display: flex; align-items: center; gap: 1rem; min-height: 6.75rem; }
        .friends h2 { width: 9.375rem; flex: none; }
        .friends ul { flex: 1; margin: 0; padding: 0; list-style: none; display: flex; flex-wrap: wrap; gap: .375rem; }
        .friends li { padding: .1875rem .625rem; border-radius: 999px; background: var(--panel-2); border: 1px solid var(--line); font-size: .8125rem; font-weight: 500; }
        .wait { color: var(--muted); }
        /* Phones and narrow windows: one column, servers become blocks */
        @media (max-width: 1119px) {
            html:not(.fixed) { font-size: 16px; }
            html:not(.fixed) main { min-height: 0; max-width: 44rem; margin: 0 auto; padding: 1rem; }
            html:not(.fixed) header, html:not(.fixed) .hero, html:not(.fixed) .maintenance { flex-direction: column; align-items: stretch; }
            html:not(.fixed) header { gap: .5rem; }
            html:not(.fixed) .maintenance { gap: .125rem; }
            html:not(.fixed) .hero { padding: 1.125rem; gap: 1.125rem; }
            html:not(.fixed) .headline { font-size: 1.3125rem; }
            html:not(.fixed) .figures { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 1rem; }
            html:not(.fixed) .fig b { font-size: 1.5rem; }
            html:not(.fixed) .middle, html:not(.fixed) .side { grid-template-columns: minmax(0, 1fr); grid-template-rows: none; }
            html:not(.fixed) .servers { padding: 1rem 1rem .125rem; }
            html:not(.fixed) .servers h2 { padding: 0; }
            html:not(.fixed) table, html:not(.fixed) tbody { display: block; }
            html:not(.fixed) thead, html:not(.fixed) td.net, html:not(.fixed) .meter-top span { display: none; }
            html:not(.fixed) tbody tr { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: .75rem .875rem; padding: .875rem 0; border-top: 1px solid var(--line); align-items: center; }
            html:not(.fixed) tbody tr > * { height: auto; padding: 0; border: 0; background: none; }
            html:not(.fixed) tbody th { grid-column: span 2; }
            html:not(.fixed) .state { flex-direction: row-reverse; }
            html:not(.fixed) td[data-label]::before { content: attr(data-label); display: block; font-size: .8125rem; color: var(--muted); }
            html:not(.fixed) .friends { flex-direction: column; align-items: stretch; padding: 1rem; gap: .75rem; }
            html:not(.fixed) .friends h2 { width: auto; }
        }
    </style>
</head>
<body>
<main>
    <header>
        <div class="brand"><img src="https://cdn.botofthespecter.com/logo.png" alt="" decoding="async"><h1>BotOfTheSpecter status</h1></div>
        <div class="clock"><span>Updated <span id="update-time">...</span></span><span>Now <strong id="current-time"></strong></span></div>
    </header>
    <div class="maintenance" id="maintenance-banner" <?php echo $maintenanceMode ? '' : 'hidden'; ?>><strong>Maintenance</strong><span id="maintenance-banner-text"><?php echo $maintenanceMessage; ?></span></div>
    <section class="card hero" id="hero">
        <div class="verdict" role="status">
            <svg viewBox="0 0 48 48" aria-hidden="true"><circle cx="24" cy="24" r="23"/><path class="tick" d="M14.5 24.5l6.5 6.5 13-14"/><path class="alert" d="M24 13v13M24 33.5v.5"/></svg>
            <div><p class="headline" id="headline">Checking the systems</p><p class="muted" id="subline">This takes a few seconds</p></div>
        </div>
        <div class="figures">
            <div class="fig"><b id="joined-channels" class="wait">...</b><span>Channels joined</span></div>
            <div class="fig"><b id="specter-version" class="wait">...</b><span>SpecterSystems version</span></div>
            <div class="fig"><b id="discord-version" class="wait">...</b><span>Discord bot version</span></div>
            <div class="fig"><b id="overall-msg-rate" class="wait">...</b><span>Messages a minute</span></div>
        </div>
    </section>
    <div class="middle">
        <section class="card servers">
            <h2>Servers</h2>
            <table>
                <thead><tr><th scope="col" style="width:25%">Name</th><th scope="col" style="width:16%">Status</th><th scope="col" style="width:12%">CPU</th><th scope="col" style="width:18%">Memory</th><th scope="col" style="width:17%">Disk</th><th scope="col" style="width:12%">Network</th></tr></thead>
                <tbody id="servers"></tbody>
            </table>
        </section>
        <div class="side">
            <div class="pair">
                <section class="card">
                    <div class="card-top"><h2>Signups</h2><b id="total-users" class="wait">...</b></div>
                    <div class="years" id="years"></div>
                </section>
                <section class="card">
                    <h2>Messages sent</h2>
                    <div class="fig"><b id="specter-messages" class="wait">...</b><span>SpecterSystems</span></div>
                    <div class="fig"><b id="discord-messages" class="wait">...</b><span>Discord bot</span></div>
                </section>
            </div>
            <section class="card limits">
                <h2>API requests left</h2>
                <div><span>Song identification</span><b id="song-requests" class="wait">...</b></div>
                <div><span>Exchange rates</span><b id="exchange-requests" class="wait">...</b></div>
                <div><span>Weather</span><b id="weather-requests" class="wait">...</b></div>
            </section>
        </div>
    </div>
    <section class="card friends">
        <h2>Friends using BotOfTheSpecter</h2>
        <ul id="friends"></ul>
    </section>
</main>

<script>
const $ = id => document.getElementById(id);
const DEFAULT_NAMES = { web1: 'Web Server 1', web2: 'Web Server 2', sql: 'Database Service', api: 'API Service', websocket: 'WebSocket Service', bots: 'Bot Server' };

function escapeHtml(s) {
    return String(s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function formatNumber(n) {
    return n === null || n === undefined || n === '' || isNaN(n) ? 'N/A' : Number(n).toLocaleString();
}

// Metrics net_* are MB/s
function formatSpeed(mb) {
    const n = Number(mb);
    if (mb === null || mb === undefined || !Number.isFinite(n) || n < 0) return 'N/A';
    return n >= 1 ? n.toFixed(1) + ' MB/s' : Math.round(n * 1000) + ' KB/s';
}

function setFigure(id, value) {
    const el = $(id);
    el.textContent = value;
    el.classList.remove('wait');
}

function meter(percent, used, total, digits) {
    const p = Number(percent);
    if (percent === null || percent === undefined || !Number.isFinite(p)) return '<span class="muted">No data</span>';
    const sizes = used !== null && used !== undefined && total ? `<span>${Number(used).toFixed(digits)} of ${Number(total).toFixed(digits)} GB</span>` : '';
    return `<div class="meter-top"><b>${Math.round(p)}%</b>${sizes}</div><div class="bar"><i class="${p >= 90 ? 'full' : p >= 80 ? 'high' : ''}" style="width:${Math.min(100, Math.max(0, p))}%"></i></div>`;
}

function renderServers(hosts, metrics) {
    $('servers').innerHTML = hosts.map(h => {
        const up = h.status === 'OK';
        const m = (up && metrics.find(x => x.server_name === h.id)) || {};
        const net = up && m.net_sent !== undefined && m.net_sent !== null
            ? `<span>${formatSpeed(m.net_sent)} up</span><span>${formatSpeed(m.net_recv)} down</span>`
            : '<span>No data</span>';
        return `<tr class="${up ? '' : 'down'}"><th scope="row">${escapeHtml(h.label)}</th>
            <td><div class="state"><span class="pill">${up ? 'Online' : 'Down'}</span>${up ? Number(h.ping) + ' ms' : ''}</div></td>
            <td data-label="CPU">${meter(m.cpu_percent)}</td>
            <td data-label="Memory">${meter(m.ram_percent, m.ram_used, m.ram_total, 1)}</td>
            <td data-label="Disk">${meter(m.disk_percent, m.disk_used, m.disk_total, 0)}</td>
            <td class="net">${net}</td></tr>`;
    }).join('');
}

function renderVerdict(hosts, joinedChannels) {
    const online = hosts.filter(h => h.status === 'OK').length;
    const down = hosts.filter(h => h.status !== 'OK').map(h => h.label);
    // The bot server can be up while the bot service itself is not
    if (!down.length && joinedChannels === 0) down.push('SpecterSystems');
    let text = 'All systems are running';
    if (!hosts.length) text = 'Server status is not available';
    else if (down.length === 1) text = down[0] + ' is down';
    else if (down.length === 2) text = down.join(' and ') + ' are down';
    else if (down.length > 2) text = down.length + ' servers are down';
    $('headline').textContent = text;
    $('subline').textContent = hosts.length ? `${online} of ${hosts.length} servers online` : 'Trying again in a minute';
    $('hero').className = 'card hero' + (!hosts.length ? '' : down.length ? ' down' : ' up');
}

function renderYears(rows) {
    const years = rows.map(r => ({ year: r.year, count: Number(r.count) || 0 })).sort((a, b) => a.year - b.year);
    const max = Math.max(1, ...years.map(y => y.count));
    $('years').innerHTML = years.map(y => `<div class="year"><b>${formatNumber(y.count)}</b><div style="height:${(y.count / max * 100).toFixed(1)}%"></div><span>${escapeHtml(y.year)}</span></div>`).join('');
}

// Messages a minute uses a rolling window of unique server samples, so a shared cache hit
// or one quiet minute does not flash zero between real rates.
const MSG_RATE_WINDOW_MS = 5 * 60 * 1000;
let msgRateSamples = [];
let lastMsgRate = '...';

function updateMessageRate(total, generatedAt) {
    const sampleMs = generatedAt > 0 ? generatedAt * 1000 : Date.now();
    let last = msgRateSamples[msgRateSamples.length - 1];
    if (last && total < last.total) {
        msgRateSamples = [];
        last = null;
        lastMsgRate = '...';
    }
    if (!last || (generatedAt > 0 ? last.generatedAt !== generatedAt : total !== last.total)) {
        msgRateSamples.push({ tMs: sampleMs, total, generatedAt });
    }
    msgRateSamples = msgRateSamples.filter((s, i, arr) => s.tMs >= sampleMs - MSG_RATE_WINDOW_MS || i === arr.length - 1);
    const oldest = msgRateSamples[0], newest = msgRateSamples[msgRateSamples.length - 1];
    const minutes = (newest.tMs - oldest.tMs) / 60000;
    if (minutes >= 0.05) lastMsgRate = ((newest.total - oldest.total) / minutes).toFixed(1);
    setFigure('overall-msg-rate', lastMsgRate);
}

function render(data) {
    $('maintenance-banner').hidden = !data.maintenanceMode;
    if (data.maintenanceMode) $('maintenance-banner-text').innerHTML = data.maintenanceMessage || '';
    const names = { ...DEFAULT_NAMES, ...(data.serverDisplayNames || {}) };
    const hosts = (data.hostStatuses || []).map(h => ({ ...h, label: h.label || names[h.id] || h.id }));
    renderVerdict(hosts, data.joinedChannels);
    renderServers(hosts, data.metrics || []);
    setFigure('joined-channels', formatNumber(data.joinedChannels));
    setFigure('specter-version', data.specterVersion ?? 'N/A');
    setFigure('discord-version', data.discordVersion ?? 'N/A');
    setFigure('total-users', formatNumber(data.totalUsers));
    renderYears(data.usersByYear || []);
    const counts = data.botMessageCounts || {};
    setFigure('specter-messages', formatNumber(counts.specter));
    setFigure('discord-messages', formatNumber(counts.discordbot));
    const total = (Number(counts.specter) || 0) + (Number(counts.discordbot) || 0);
    if (total > 0) updateMessageRate(total, Number(data.generatedAt) || 0);
    else setFigure('overall-msg-rate', 'N/A');
    setFigure('song-requests', formatNumber(data.songRequestsRemaining));
    setFigure('exchange-requests', formatNumber(data.exchangeRateRequestsRemaining));
    setFigure('weather-requests', formatNumber(data.weatherRequestsRemaining));
    $('friends').innerHTML = (data.betaUsers || []).map(u => `<li>${escapeHtml(u)}</li>`).join('');
}

let lastUpdated = '';
function fetchAndUpdateStatus() {
    fetch(window.location.pathname + '?ajax=1&_=' + Date.now(), { cache: 'no-store' })
        .then(res => {
            if (!res.ok) throw new Error('HTTP ' + res.status);
            return res.json();
        })
        .then(data => {
            render(data);
            lastUpdated = new Date().toLocaleTimeString();
            $('update-time').textContent = lastUpdated;
        })
        .catch(err => {
            console.error('Status update failed:', err);
            $('update-time').textContent = lastUpdated ? lastUpdated + ' (retrying)' : 'failed, retrying';
            if (!lastUpdated) renderVerdict([]);
        });
}

function updateClock() {
    $('current-time').textContent = new Date().toLocaleTimeString();
}
setInterval(updateClock, 1000);
updateClock();
setInterval(fetchAndUpdateStatus, 60000);
fetchAndUpdateStatus();
</script>
</body>
</html>
