<?php
// User-owned S3-compatible VOD archive (any endpoint). Secrets live in website.user_s3_settings.

function user_s3_tables_ready(mysqli $conn): bool
{
    $one = $conn->query("SHOW TABLES LIKE 'user_s3_settings'");
    $two = $conn->query("SHOW TABLES LIKE 'user_s3_uploads'");
    $ok = $one && $one->num_rows > 0 && $two && $two->num_rows > 0;
    if ($one) {
        $one->free();
    }
    if ($two) {
        $two->free();
    }
    return $ok;
}

function user_s3_load_aws(): bool
{
    static $loaded = null;
    if ($loaded !== null) {
        return $loaded;
    }
    $paths = [
        '/var/www/vendor/aws-autoloader.php',
        dirname(__DIR__) . '/../vendor/aws-autoloader.php',
    ];
    foreach ($paths as $path) {
        if (is_file($path)) {
            require_once $path;
            $loaded = class_exists('Aws\\S3\\S3Client');
            return $loaded;
        }
    }
    $loaded = false;
    return false;
}

function user_s3_normalise_endpoint(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '') {
        return '';
    }
    if (!preg_match('#^[a-z][a-z0-9+.-]*://#i', $raw)) {
        $raw = 'https://' . ltrim($raw, '/');
    }
    return rtrim($raw, '/');
}

function user_s3_ip_public(string $ip): bool
{
    $flags = FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE;
    // An IPv4 address written as IPv6 (::ffff:127.0.0.1) is judged as the IPv4 address it reaches.
    $packed = (string) @inet_pton($ip);
    if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $ip = (string) inet_ntop(substr($packed, 12));
    }
    // Shared range 100.64.0.0/10, which the flags above let through.
    $long = ip2long($ip);
    if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
        return false;
    }
    return (bool) filter_var($ip, FILTER_VALIDATE_IP, $flags);
}

// Every address of a public host, or an empty list when it has none or any of them is private.
function user_s3_public_ips(string $host): array
{
    static $seen = [];
    return $seen[$host] ??= user_s3_lookup_public_ips($host);
}

function user_s3_host_public(string $host): bool
{
    return user_s3_public_ips($host) !== [];
}

// The host names a client would contact: the endpoint, plus bucket.endpoint when path-style is off.
function user_s3_contact_hosts(array $row): array
{
    $host = (string) parse_url(user_s3_normalise_endpoint((string) ($row['endpoint'] ?? '')), PHP_URL_HOST);
    $hosts = [$host];
    if ((int) ($row['path_style'] ?? 1) !== 1 && !filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
        $hosts[] = trim((string) ($row['bucket'] ?? '')) . '.' . $host;
    }
    return $hosts;
}

function user_s3_hosts_ok(array $row): bool
{
    if (!user_s3_endpoint_ok((string) ($row['endpoint'] ?? ''))) {
        return false;
    }
    foreach (user_s3_contact_hosts($row) as $host) {
        if (!user_s3_host_public($host)) {
            return false;
        }
    }
    return true;
}

function user_s3_lookup_public_ips(string $host): array
{
    $host = strtolower(trim($host));
    if ($host !== '' && $host[0] === '[' && substr($host, -1) === ']') {
        $host = substr($host, 1, -1);
    }
    if ($host === '' || $host === 'localhost' || str_ends_with($host, '.localhost') || str_ends_with($host, '.local')) {
        return [];
    }
    if (filter_var($host, FILTER_VALIDATE_IP)) {
        return user_s3_ip_public($host) ? [$host] : [];
    }
    if (!preg_match('/^[a-z0-9._-]+$/i', $host) || strpos($host, '..') !== false) {
        return [];
    }
    $ips = [];
    $v4 = @gethostbynamel($host);
    if (is_array($v4)) {
        $ips = $v4;
    }
    $aaaa = @dns_get_record($host, DNS_AAAA);
    if (is_array($aaaa)) {
        foreach ($aaaa as $row) {
            if (!empty($row['ipv6'])) {
                $ips[] = (string) $row['ipv6'];
            }
        }
    }
    foreach ($ips as $ip) {
        if (!user_s3_ip_public((string) $ip)) {
            return [];
        }
    }
    return $ips;
}

function user_s3_endpoint_ok(string $endpoint): bool
{
    $endpoint = user_s3_normalise_endpoint($endpoint);
    $parts = parse_url($endpoint);
    $scheme = strtolower((string) ($parts['scheme'] ?? ''));
    $host = (string) ($parts['host'] ?? '');
    if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
        return false;
    }
    $port = (int) ($parts['port'] ?? 0);
    if ($port < 0 || $port > 65535) {
        return false;
    }
    if (!empty($parts['user']) || !empty($parts['pass'])) {
        return false;
    }
    return user_s3_host_public($host);
}

function user_s3_prefix_ok(string $prefix): bool
{
    $prefix = trim($prefix, '/');
    if ($prefix === '') {
        return true;
    }
    if (strlen($prefix) > 200 || in_array('..', explode('/', $prefix), true)) {
        return false;
    }
    return (bool) preg_match('#^[A-Za-z0-9._/-]+$#', $prefix);
}

function user_s3_bucket_ok(string $bucket): bool
{
    $bucket = trim($bucket);
    return (bool) preg_match('/^[A-Za-z0-9][A-Za-z0-9.-]{1,61}[A-Za-z0-9]$/', $bucket);
}

function user_s3_object_key(string $prefix, string $filename): ?string
{
    if (!function_exists('youtube_safe_filename') || !youtube_safe_filename($filename)) {
        return null;
    }
    $prefix = trim($prefix, '/');
    if ($prefix !== '' && !user_s3_prefix_ok($prefix)) {
        return null;
    }
    return $prefix === '' ? $filename : ($prefix . '/' . $filename);
}

function user_s3_settings_row(mysqli $conn, int $userId): ?array
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return null;
    }
    $stmt = $conn->prepare(
        'SELECT user_id, endpoint, region, bucket, prefix, access_key, secret_key, path_style, auto_copy, last_error, updated_at
         FROM user_s3_settings WHERE user_id = ? LIMIT 1'
    );
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $row = $stmt->get_result()->fetch_assoc();
    $stmt->close();
    return is_array($row) ? $row : null;
}

function user_s3_connected(?array $row): bool
{
    if (!$row) {
        return false;
    }
    return trim((string) ($row['endpoint'] ?? '')) !== ''
        && trim((string) ($row['bucket'] ?? '')) !== ''
        && trim((string) ($row['access_key'] ?? '')) !== ''
        && trim((string) ($row['secret_key'] ?? '')) !== '';
}

function user_s3_public_row(?array $row): array
{
    if (!$row) {
        return [
            'connected' => false,
            'endpoint' => '',
            'region' => '',
            'bucket' => '',
            'prefix' => '',
            'access_key' => '',
            'secret_set' => false,
            'path_style' => true,
            'auto_copy' => false,
            'last_error' => '',
        ];
    }
    $secret = (string) ($row['secret_key'] ?? '');
    return [
        'connected' => user_s3_connected($row),
        'endpoint' => (string) ($row['endpoint'] ?? ''),
        'region' => (string) ($row['region'] ?? ''),
        'bucket' => (string) ($row['bucket'] ?? ''),
        'prefix' => (string) ($row['prefix'] ?? ''),
        'access_key' => (string) ($row['access_key'] ?? ''),
        'secret_set' => $secret !== '',
        'secret_last4' => $secret !== '' ? substr($secret, -4) : '',
        'path_style' => (int) ($row['path_style'] ?? 1) === 1,
        'auto_copy' => (int) ($row['auto_copy'] ?? 0) === 1,
        'last_error' => (string) ($row['last_error'] ?? ''),
    ];
}

function user_s3_client(array $row, int $timeout = 0)
{
    if (!user_s3_hosts_ok($row) || !user_s3_load_aws()) {
        return null;
    }
    $endpoint = user_s3_normalise_endpoint((string) ($row['endpoint'] ?? ''));
    $region = trim((string) ($row['region'] ?? ''));
    if ($region === '') {
        $region = 'us-east-1';
    }
    $config = [
        'version' => 'latest',
        'region' => $region,
        'endpoint' => $endpoint,
        'use_path_style_endpoint' => (int) ($row['path_style'] ?? 1) === 1,
        'credentials' => [
            'key' => (string) ($row['access_key'] ?? ''),
            'secret' => (string) ($row['secret_key'] ?? ''),
        ],
        'suppress_php_deprecation_warning' => true,
    ];
    // Connect only to the addresses just checked, and never follow a redirect elsewhere.
    $port = (int) (parse_url($endpoint, PHP_URL_PORT) ?: (str_starts_with(strtolower($endpoint), 'http://') ? 80 : 443));
    $pins = [];
    foreach (user_s3_contact_hosts($row) as $host) {
        if (!filter_var(trim($host, '[]'), FILTER_VALIDATE_IP)) {
            $pins[] = strtolower($host) . ':' . $port . ':' . implode(',', user_s3_public_ips($host));
        }
    }
    $config['http'] = ['allow_redirects' => false, 'curl' => [CURLOPT_RESOLVE => $pins]];
    if ($timeout > 0) {
        $config['http'] += ['connect_timeout' => 3, 'timeout' => $timeout];
    }
    $client = new \Aws\S3\S3Client($config);
    // The SDK can build a different host from some bucket names, so refuse any that was not checked and pinned.
    $allowed = array_map('strtolower', user_s3_contact_hosts($row));
    $client->getHandlerList()->appendSign(\Aws\Middleware::mapRequest(static function ($request) use ($allowed) {
        if (!in_array(strtolower($request->getUri()->getHost()), $allowed, true)) {
            throw new \RuntimeException('s3_endpoint_rejected');
        }
        return $request;
    }), 'user_s3.host_check');
    return $client;
}

function user_s3_list_vods(array $row): array
{
    $prefix = trim((string) ($row['prefix'] ?? ''), '/');
    if ($prefix !== '' && !user_s3_prefix_ok($prefix)) {
        return ['ok' => false, 'objects' => []];
    }
    $client = user_s3_client($row, 8);
    if (!$client) {
        return ['ok' => false, 'objects' => []];
    }
    $listPrefix = $prefix === '' ? '' : ($prefix . '/');
    $objects = [];
    $token = null;
    try {
        do {
            $args = [
                'Bucket' => (string) $row['bucket'],
                'Prefix' => $listPrefix,
                'Delimiter' => '/',
                'MaxKeys' => 200,
            ];
            if ($token) {
                $args['ContinuationToken'] = $token;
            }
            $page = $client->listObjectsV2($args);
            foreach ($page['Contents'] ?? [] as $item) {
                $key = (string) ($item['Key'] ?? '');
                if ($key === '' || str_ends_with($key, '/')) {
                    continue;
                }
                $name = basename($key);
                if (!preg_match('/\.mp4$/i', $name) || str_contains($name, '/') || str_contains($name, '\\')) {
                    continue;
                }
                $objects[] = [
                    'key' => $key,
                    'name' => $name,
                    'size' => (int) ($item['Size'] ?? 0),
                ];
            }
            $token = !empty($page['IsTruncated']) ? (string) ($page['NextContinuationToken'] ?? '') : '';
        } while ($token !== '' && count($objects) < 500);
    } catch (\Throwable $e) {
        return ['ok' => false, 'objects' => []];
    }
    return ['ok' => true, 'objects' => $objects];
}

function user_s3_presign_download(array $row, string $key, string $filename): string
{
    $client = user_s3_client($row, 8);
    if (!$client || $key === '' || trim((string) ($row['bucket'] ?? '')) === '') {
        return '';
    }
    $name = str_replace(['"', "\r", "\n"], '', basename($filename));
    if ($name === '') {
        $name = 'video.mp4';
    }
    try {
        $cmd = $client->getCommand('GetObject', [
            'Bucket' => (string) $row['bucket'],
            'Key' => $key,
            'ResponseContentDisposition' => 'attachment; filename="' . $name . '"',
        ]);
        $request = $client->createPresignedRequest($cmd, '+12 hours');
        return (string) $request->getUri();
    } catch (Throwable $e) {
        return '';
    }
}

function user_s3_drop_done_jobs(mysqli $conn, int $userId, array $ids): void
{
    $ids = array_values(array_filter(array_map('intval', $ids), static function ($id) {
        return $id > 0;
    }));
    if ($userId <= 0 || !$ids) {
        return;
    }
    $stmt = $conn->prepare("DELETE FROM user_s3_uploads WHERE user_id = ? AND status = 'done' AND id = ?");
    if (!$stmt) {
        return;
    }
    foreach ($ids as $id) {
        $stmt->bind_param('ii', $userId, $id);
        $stmt->execute();
    }
    $stmt->close();
}

function user_s3_test(array $row): array
{
    $endpoint = user_s3_normalise_endpoint((string) ($row['endpoint'] ?? ''));
    $bucket = trim((string) ($row['bucket'] ?? ''));
    if (!user_s3_endpoint_ok($endpoint)) {
        return ['ok' => false, 'error' => 'bad_endpoint'];
    }
    if (!user_s3_bucket_ok($bucket)) {
        return ['ok' => false, 'error' => 'bad_bucket'];
    }
    if (!user_s3_hosts_ok($row)) {
        return ['ok' => false, 'error' => 'bad_endpoint'];
    }
    if (!user_s3_prefix_ok((string) ($row['prefix'] ?? ''))) {
        return ['ok' => false, 'error' => 'bad_prefix'];
    }
    if (!user_s3_load_aws()) {
        return ['ok' => false, 'error' => 'no_sdk'];
    }
    try {
        $client = user_s3_client($row);
        if (!$client) {
            return ['ok' => false, 'error' => 'no_sdk'];
        }
        $client->listObjectsV2([
            'Bucket' => $bucket,
            'MaxKeys' => 1,
            'Prefix' => trim((string) ($row['prefix'] ?? ''), '/'),
        ]);
        $prefix = trim((string) ($row['prefix'] ?? ''), '/');
        $probeKey = ($prefix === '' ? '' : $prefix . '/') . '.specter-vod-probe';
        $client->putObject([
            'Bucket' => $bucket,
            'Key' => $probeKey,
            'Body' => 'specter-vod-probe',
            'ContentType' => 'text/plain',
        ]);
        $client->deleteObject([
            'Bucket' => $bucket,
            'Key' => $probeKey,
        ]);
        return ['ok' => true];
    } catch (\Throwable $e) {
        $msg = $e->getMessage();
        $msg = preg_replace('/AKIA[0-9A-Z]{16}/', '[key]', $msg);
        return ['ok' => false, 'error' => 'test_failed', 'detail' => substr($msg, 0, 240)];
    }
}

// Check the fields and do a test write. $saved holds rows whose secret may be reused when none was typed.
function user_s3_check_fields(array $fields, array $saved, bool $sameKeyOnly = false): array
{
    $endpoint = user_s3_normalise_endpoint((string) ($fields['endpoint'] ?? ''));
    $region = trim((string) ($fields['region'] ?? ''));
    $bucket = trim((string) ($fields['bucket'] ?? ''));
    $prefix = trim((string) ($fields['prefix'] ?? ''), '/');
    $access = trim((string) ($fields['access_key'] ?? ''));
    $secret = (string) ($fields['secret_key'] ?? '');
    $pathStyle = !empty($fields['path_style']) ? 1 : 0;
    if (!user_s3_endpoint_ok($endpoint)) {
        return ['ok' => false, 'error' => 'bad_endpoint'];
    }
    if (!user_s3_bucket_ok($bucket)) {
        return ['ok' => false, 'error' => 'bad_bucket'];
    }
    if (!user_s3_prefix_ok($prefix)) {
        return ['ok' => false, 'error' => 'bad_prefix'];
    }
    if ($access === '') {
        return ['ok' => false, 'error' => 'bad_key'];
    }
    if (trim($secret) === '') {
        $secret = '';
        foreach ($saved as $row) {
            if (!is_array($row) || trim((string) ($row['secret_key'] ?? '')) === '') {
                continue;
            }
            if ($sameKeyOnly && ((string) $row['access_key'] !== $access || user_s3_normalise_endpoint((string) $row['endpoint']) !== $endpoint)) {
                continue;
            }
            $secret = (string) $row['secret_key'];
            break;
        }
        if ($secret === '') {
            return ['ok' => false, 'error' => 'bad_secret'];
        }
    }
    $row = [
        'endpoint' => $endpoint,
        'region' => $region,
        'bucket' => $bucket,
        'prefix' => $prefix,
        'access_key' => $access,
        'secret_key' => $secret,
        'path_style' => $pathStyle,
    ];
    $test = user_s3_test($row);
    if (empty($test['ok'])) {
        return ['ok' => false, 'error' => (string) ($test['error'] ?? 'test_failed'), 'detail' => (string) ($test['detail'] ?? $test['error'] ?? 'test_failed')];
    }
    return ['ok' => true, 'row' => $row];
}

function user_s3_save(mysqli $conn, int $userId, array $fields): array
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    $existing = user_s3_settings_row($conn, $userId);
    $checked = user_s3_check_fields($fields, [$existing]);
    if (empty($checked['ok'])) {
        return $checked;
    }
    ['endpoint' => $endpoint, 'region' => $region, 'bucket' => $bucket, 'prefix' => $prefix, 'access_key' => $access, 'secret_key' => $secret, 'path_style' => $pathStyle] = $checked['row'];
    $autoCopy = !empty($fields['auto_copy']) ? 1 : 0;
    if ($existing) {
        $stmt = $conn->prepare(
            'UPDATE user_s3_settings
             SET endpoint = ?, region = ?, bucket = ?, prefix = ?, access_key = ?, secret_key = ?,
                 path_style = ?, auto_copy = ?, last_error = NULL
             WHERE user_id = ?'
        );
        if (!$stmt) {
            return ['ok' => false, 'error' => 'db'];
        }
        $stmt->bind_param('ssssssiii', $endpoint, $region, $bucket, $prefix, $access, $secret, $pathStyle, $autoCopy, $userId);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'db'];
    }
    $stmt = $conn->prepare(
        'INSERT INTO user_s3_settings
            (user_id, endpoint, region, bucket, prefix, access_key, secret_key, path_style, auto_copy)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    if (!$stmt) {
        return ['ok' => false, 'error' => 'db'];
    }
    $stmt->bind_param('issssssii', $userId, $endpoint, $region, $bucket, $prefix, $access, $secret, $pathStyle, $autoCopy);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'db'];
}

function user_s3_delete(mysqli $conn, int $userId): bool
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return false;
    }
    $stmt = $conn->prepare('DELETE FROM user_s3_settings WHERE user_id = ?');
    if (!$stmt) {
        return false;
    }
    $stmt->bind_param('i', $userId);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok;
}

// Recordings of other channels: each channel has its own copy settings and, if the user wants, its own bucket.
function user_s3_watched_ready(mysqli $conn): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    $ready = user_s3_tables_ready($conn);
    foreach (["SHOW TABLES LIKE 'user_s3_channel_settings'", "SHOW TABLES LIKE 'watched_recordings'", "SHOW COLUMNS FROM user_s3_uploads LIKE 'destination'"] as $sql) {
        $res = $ready ? $conn->query($sql) : false;
        $ready = $res && $res->num_rows > 0;
        if ($res) {
            $res->free();
        }
    }
    return $ready;
}

// Saved settings by channel login. A channel with no row uses the default bucket, without automatic copies.
function user_s3_watched_rows(mysqli $conn, int $userId): array
{
    if ($userId <= 0 || !user_s3_watched_ready($conn)) {
        return [];
    }
    $stmt = $conn->prepare(
        'SELECT channel_login, mode, auto_copy, endpoint, region, bucket, prefix, access_key, secret_key, path_style
         FROM user_s3_channel_settings WHERE user_id = ? ORDER BY channel_login'
    );
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $rows = [];
    while ($row = $res->fetch_assoc()) {
        $rows[(string) $row['channel_login']] = $row;
    }
    $stmt->close();
    return $rows;
}

function user_s3_watched_public(?array $row): array
{
    return ['mode' => ($row['mode'] ?? '') === 'custom' ? 'custom' : 'default'] + user_s3_public_row($row);
}

function user_s3_watched_save(mysqli $conn, int $userId, string $channel, string $mode, bool $auto, array $fields): array
{
    if ($userId <= 0 || $channel === '' || !user_s3_watched_ready($conn)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    $default = user_s3_settings_row($conn, $userId);
    $autoCopy = $auto ? 1 : 0;
    if ($mode !== 'custom') {
        if ($auto && !user_s3_connected($default)) {
            return ['ok' => false, 'error' => 'not_linked'];
        }
        $stmt = $conn->prepare(
            "INSERT INTO user_s3_channel_settings (user_id, channel_login, mode, auto_copy) VALUES (?, ?, 'default', ?)
             ON DUPLICATE KEY UPDATE mode = VALUES(mode), auto_copy = VALUES(auto_copy)"
        );
        if (!$stmt) {
            return ['ok' => false, 'error' => 'db'];
        }
        $stmt->bind_param('isi', $userId, $channel, $autoCopy);
        $ok = $stmt->execute();
        $stmt->close();
        return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'db'];
    }
    $rows = user_s3_watched_rows($conn, $userId);
    $checked = user_s3_check_fields($fields, array_merge([$rows[$channel] ?? null], array_values($rows), [$default]), true);
    if (empty($checked['ok'])) {
        return $checked;
    }
    $r = $checked['row'];
    $stmt = $conn->prepare(
        "INSERT INTO user_s3_channel_settings
            (user_id, channel_login, mode, auto_copy, endpoint, region, bucket, prefix, access_key, secret_key, path_style)
         VALUES (?, ?, 'custom', ?, ?, ?, ?, ?, ?, ?, ?)
         ON DUPLICATE KEY UPDATE mode = VALUES(mode), auto_copy = VALUES(auto_copy), endpoint = VALUES(endpoint), region = VALUES(region),
            bucket = VALUES(bucket), prefix = VALUES(prefix), access_key = VALUES(access_key), secret_key = VALUES(secret_key), path_style = VALUES(path_style)"
    );
    if (!$stmt) {
        return ['ok' => false, 'error' => 'db'];
    }
    $stmt->bind_param('isissssssi', $userId, $channel, $autoCopy, $r['endpoint'], $r['region'], $r['bucket'], $r['prefix'], $r['access_key'], $r['secret_key'], $r['path_style']);
    $ok = $stmt->execute();
    $stmt->close();
    return $ok ? ['ok' => true] : ['ok' => false, 'error' => 'db'];
}

// Forget a channel's S3 settings. Copies still waiting for its bucket are failed, never sent to the default bucket. Returns how many, or null on error.
function user_s3_watched_remove(mysqli $conn, int $userId, string $channel): ?int
{
    if ($userId <= 0 || $channel === '' || !user_s3_watched_ready($conn)) {
        return null;
    }
    $stmt = $conn->prepare('DELETE FROM user_s3_channel_settings WHERE user_id = ? AND channel_login = ?');
    if (!$stmt) {
        return null;
    }
    $stmt->bind_param('is', $userId, $channel);
    $ok = $stmt->execute();
    $stmt->close();
    if (!$ok) {
        return null;
    }
    $stmt = $conn->prepare(
        "UPDATE user_s3_uploads u
         JOIN watched_recordings r ON r.user_id = u.user_id AND r.filename = u.filename
         SET u.status = 'failed', u.error_message = 'custom_bucket_removed'
         WHERE u.user_id = ? AND r.channel_login = ? AND u.destination = 'watched' AND u.status = 'queued'"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('is', $userId, $channel);
    $stmt->execute();
    $n = (int) $stmt->affected_rows;
    $stmt->close();
    return max(0, $n);
}

// File names recorded from other channels, as a name => channel login map.
function user_s3_watched_files(mysqli $conn, int $userId): array
{
    if ($userId <= 0 || !user_s3_watched_ready($conn)) {
        return [];
    }
    $stmt = $conn->prepare('SELECT filename, channel_login FROM watched_recordings WHERE user_id = ? ORDER BY id DESC LIMIT 2000');
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $res = $stmt->get_result();
    $out = [];
    while ($row = $res->fetch_assoc()) {
        $out[(string) $row['filename']] = (string) $row['channel_login'];
    }
    $stmt->close();
    return $out;
}

// Groups the channels' buckets so a shared one is listed once. Leaves out any that is the same place as the default bucket.
function user_s3_watched_places(array $rows, ?array $default): array
{
    $places = [];
    $byChannel = [];
    foreach ($rows as $channel => $row) {
        if (!user_s3_connected($row) || (user_s3_connected($default) && user_s3_same_place($default, $row))) {
            continue;
        }
        $at = null;
        foreach ($places as $i => $place) {
            if (user_s3_same_place($place, $row)) {
                $at = $i;
                break;
            }
        }
        if ($at === null) {
            $places[] = $row;
            $at = count($places) - 1;
        }
        $byChannel[(string) $channel] = $at;
    }
    return ['places' => $places, 'channels' => $byChannel];
}

// Both settings pointing at one folder of one bucket.
function user_s3_same_place(?array $a, ?array $b): bool
{
    if (!$a || !$b) {
        return false;
    }
    return user_s3_normalise_endpoint((string) $a['endpoint']) === user_s3_normalise_endpoint((string) $b['endpoint'])
        && (string) $a['bucket'] === (string) $b['bucket']
        && trim((string) $a['prefix'], '/') === trim((string) $b['prefix'], '/');
}

// The settings row of the custom bucket this file's copies go to, or null when it uses the default bucket.
function user_s3_custom_row(mysqli $conn, int $userId, string $filename): ?array
{
    $channel = user_s3_watched_files($conn, $userId)[$filename] ?? null;
    $row = $channel === null ? null : (user_s3_watched_rows($conn, $userId)[$channel] ?? null);
    return $row && ($row['mode'] ?? '') === 'custom' ? $row : null;
}

function user_s3_uploads_for_user(mysqli $conn, int $userId, int $limit = 100): array
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return [];
    }
    $limit = max(1, min(100, $limit));
    $destination = user_s3_watched_ready($conn) ? ', destination' : '';
    $stmt = $conn->prepare(
        'SELECT id, filename, title, object_key, status, error_message, bytes_sent, bytes_total, progress_percent,
                created_at, updated_at, UNIX_TIMESTAMP(updated_at) AS updated_unix, source, twitch_video_id' . $destination . '
         FROM user_s3_uploads WHERE user_id = ? ORDER BY id DESC LIMIT ' . $limit
    );
    if (!$stmt) {
        $stmt = $conn->prepare(
            'SELECT id, filename, title, object_key, status, error_message, bytes_sent, bytes_total, progress_percent,
                    created_at, updated_at, UNIX_TIMESTAMP(updated_at) AS updated_unix
             FROM user_s3_uploads WHERE user_id = ? ORDER BY id DESC LIMIT ' . $limit
        );
    }
    if (!$stmt) {
        return [];
    }
    $stmt->bind_param('i', $userId);
    if (!$stmt->execute()) {
        $stmt->close();
        return [];
    }
    $rows = [];
    $result = $stmt->get_result();
    while ($row = $result->fetch_assoc()) {
        $rows[] = $row;
    }
    $stmt->close();
    return $rows;
}

function user_s3_upload_map(mysqli $conn, int $userId): array
{
    $map = [];
    foreach (user_s3_uploads_for_user($conn, $userId, 100) as $row) {
        $name = (string) ($row['filename'] ?? '');
        if ($name !== '' && !isset($map[$name])) {
            $map[$name] = $row;
        }
    }
    return $map;
}

function user_s3_job_is_live(array $row): bool
{
    $status = (string) ($row['status'] ?? '');
    if ($status !== 'uploading' && $status !== 'pulling') {
        return false;
    }
    $unix = (int) ($row['updated_unix'] ?? 0);
    if ($unix <= 0) {
        return true;
    }
    return (time() - $unix) < 30 * 60;
}

function user_s3_fail_stale_jobs(mysqli $conn, int $userId): int
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return 0;
    }
    $stmt = $conn->prepare(
        "UPDATE user_s3_uploads
         SET status = 'failed', error_message = 'stale_progress'
         WHERE user_id = ? AND status = 'uploading'
           AND updated_at < (NOW() - INTERVAL 1800 SECOND)"
    );
    if (!$stmt) {
        return 0;
    }
    $stmt->bind_param('i', $userId);
    $ok = $stmt->execute();
    $n = $ok ? (int) $stmt->affected_rows : 0;
    $stmt->close();
    return $n;
}

function user_s3_job_client_row(array $row): array
{
    $sent = (int) ($row['bytes_sent'] ?? 0);
    $total = (int) ($row['bytes_total'] ?? 0);
    $pct = $row['progress_percent'] ?? null;
    if ($pct === null || $pct === '') {
        $pct = $total > 0 ? round(100.0 * $sent / $total, 1) : 0.0;
    } else {
        $pct = round((float) $pct, 1);
    }
    return [
        'status' => (string) ($row['status'] ?? ''),
        'title' => (string) ($row['title'] ?? ''),
        'filename' => (string) ($row['filename'] ?? ''),
        'twitch_video_id' => (string) ($row['twitch_video_id'] ?? ''),
        'object_key' => (string) ($row['object_key'] ?? ''),
        'percent' => $pct,
        'bytes_sent' => $sent,
        'bytes_total' => $total,
        'updated_unix' => (int) ($row['updated_unix'] ?? 0),
        'live' => user_s3_job_is_live($row),
    ];
}

function user_s3_enqueue(mysqli $conn, int $userId, string $filename, ?string $title = null): array
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    if (!youtube_safe_filename($filename)) {
        return ['ok' => false, 'error' => 'bad_file'];
    }
    $custom = user_s3_custom_row($conn, $userId, $filename);
    $destination = $custom ? 'watched' : 'default';
    $settings = $custom ?? user_s3_settings_row($conn, $userId);
    if (!user_s3_connected($settings)) {
        return ['ok' => false, 'error' => 'not_linked'];
    }
    $hasDestination = user_s3_watched_ready($conn);
    if ($title === null || trim($title) === '') {
        $title = pathinfo($filename, PATHINFO_FILENAME);
        $title = trim(preg_replace('/\\s+/', ' ', str_replace(['_', '-'], ' ', (string) $title)));
    }
    $title = function_exists('mb_substr') ? mb_substr($title, 0, 180) : substr($title, 0, 180);
    $check = $conn->prepare(
        "SELECT id, status FROM user_s3_uploads
         WHERE user_id = ? AND filename = ? AND status IN ('queued','pulling','uploading','done')
         ORDER BY id DESC LIMIT 1"
    );
    if ($check) {
        $check->bind_param('is', $userId, $filename);
        $check->execute();
        $existing = $check->get_result()->fetch_assoc();
        $check->close();
        if ($existing) {
            $status = (string) ($existing['status'] ?? '');
            if ($status === 'done') {
                return ['ok' => true, 'already' => true, 'status' => 'done'];
            }
            return ['ok' => true, 'already' => true, 'status' => $status];
        }
    }
    $failed = $conn->prepare(
        "SELECT id FROM user_s3_uploads WHERE user_id = ? AND filename = ? AND status = 'failed' ORDER BY id DESC LIMIT 1"
    );
    if ($failed) {
        $failed->bind_param('is', $userId, $filename);
        $failed->execute();
        $failedRow = $failed->get_result()->fetch_assoc();
        $failed->close();
        if ($failedRow) {
            $id = (int) $failedRow['id'];
            $upd = $conn->prepare(
                "UPDATE user_s3_uploads SET status = 'queued', error_message = NULL, title = ?, object_key = NULL,
                        bytes_sent = 0, bytes_total = 0, progress_percent = 0" . ($hasDestination ? ", destination = '$destination'" : '') . "
                 WHERE id = ?"
            );
            if (!$upd) {
                return ['ok' => false, 'error' => 'db'];
            }
            $upd->bind_param('si', $title, $id);
            $ok = $upd->execute();
            $upd->close();
            return $ok ? ['ok' => true, 'status' => 'queued'] : ['ok' => false, 'error' => 'db'];
        }
    }
    $ins = $conn->prepare(
        $hasDestination
            ? "INSERT INTO user_s3_uploads (user_id, filename, title, status, destination) VALUES (?, ?, ?, 'queued', '$destination')"
            : "INSERT INTO user_s3_uploads (user_id, filename, title, status) VALUES (?, ?, ?, 'queued')"
    );
    if (!$ins) {
        return ['ok' => false, 'error' => 'db'];
    }
    $ins->bind_param('iss', $userId, $filename, $title);
    $ok = $ins->execute();
    $ins->close();
    return $ok ? ['ok' => true, 'status' => 'queued'] : ['ok' => false, 'error' => 'db'];
}

// Queue a Twitch VOD for S3: the stream server downloads it first (or waits for a
// download already running), then copies it to the bucket.
function user_s3_enqueue_twitch_vod(mysqli $conn, int $userId, string $twitchVideoId, ?string $title = null): array
{
    if ($userId <= 0 || !user_s3_tables_ready($conn)) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    if (!youtube_twitch_video_id_ok($twitchVideoId)) {
        return ['ok' => false, 'error' => 'bad_file'];
    }
    $settings = user_s3_settings_row($conn, $userId);
    if (!user_s3_connected($settings)) {
        return ['ok' => false, 'error' => 'not_linked'];
    }
    $filename = youtube_twitch_filename($twitchVideoId);
    $title = trim((string) $title);
    if ($title === '') {
        $title = 'Twitch VOD ' . $twitchVideoId;
    }
    $title = function_exists('mb_substr') ? mb_substr($title, 0, 180) : substr($title, 0, 180);
    $check = $conn->prepare(
        "SELECT id, status FROM user_s3_uploads
         WHERE user_id = ? AND (twitch_video_id = ? OR filename = ?)
           AND status IN ('queued','pulling','uploading','done')
         ORDER BY id DESC LIMIT 1"
    );
    if (!$check) {
        return ['ok' => false, 'error' => 'not_ready'];
    }
    $check->bind_param('iss', $userId, $twitchVideoId, $filename);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    $check->close();
    if ($existing) {
        return ['ok' => true, 'already' => true, 'status' => (string) ($existing['status'] ?? '')];
    }
    $failed = $conn->prepare(
        "SELECT id FROM user_s3_uploads
         WHERE user_id = ? AND (twitch_video_id = ? OR filename = ?) AND status = 'failed'
         ORDER BY id DESC LIMIT 1"
    );
    if ($failed) {
        $failed->bind_param('iss', $userId, $twitchVideoId, $filename);
        $failed->execute();
        $failedRow = $failed->get_result()->fetch_assoc();
        $failed->close();
        if ($failedRow) {
            $id = (int) $failedRow['id'];
            $upd = $conn->prepare(
                "UPDATE user_s3_uploads
                 SET status = 'queued', error_message = NULL, title = ?, object_key = NULL, filename = ?,
                     source = 'twitch_vod', twitch_video_id = ?, bytes_sent = 0, bytes_total = 0, progress_percent = 0
                 WHERE id = ?"
            );
            if (!$upd) {
                return ['ok' => false, 'error' => 'db'];
            }
            $upd->bind_param('sssi', $title, $filename, $twitchVideoId, $id);
            $ok = $upd->execute();
            $upd->close();
            return $ok ? ['ok' => true, 'status' => 'queued'] : ['ok' => false, 'error' => 'db'];
        }
    }
    $ins = $conn->prepare(
        "INSERT INTO user_s3_uploads (user_id, filename, title, status, source, twitch_video_id)
         VALUES (?, ?, ?, 'queued', 'twitch_vod', ?)"
    );
    if (!$ins) {
        return ['ok' => false, 'error' => 'db'];
    }
    $ins->bind_param('isss', $userId, $filename, $title, $twitchVideoId);
    $ok = $ins->execute();
    $ins->close();
    return $ok ? ['ok' => true, 'status' => 'queued'] : ['ok' => false, 'error' => 'db'];
}

function user_s3_error_message(string $err, string $detail = ''): string
{
    $map = [
        'bad_endpoint' => 's3_vod_bad_endpoint',
        'bad_bucket' => 's3_vod_bad_bucket',
        'bad_prefix' => 's3_vod_bad_prefix',
        'bad_key' => 's3_vod_bad_key',
        'bad_secret' => 's3_vod_bad_secret',
        'not_linked' => 's3_vod_not_linked',
        'not_ready' => 's3_vod_not_ready',
        'no_sdk' => 's3_vod_no_sdk',
        'test_failed' => 's3_vod_test_failed',
        'db' => 's3_vod_save_failed',
        'bad_file' => 's3_vod_send_failed',
    ];
    $key = $map[$err] ?? 's3_vod_save_failed';
    $msg = function_exists('t') ? t($key) : $key;
    if ($err === 'test_failed' && $detail !== '') {
        $msg .= ' ' . $detail;
    }
    return $msg;
}
