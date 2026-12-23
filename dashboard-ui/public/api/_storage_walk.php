<?php
// Storage usage for the beta pages: the folder walk, its cache file, and the background refresh that keeps pages from waiting on the object mounts (a cold walk can take 20s).
if (!function_exists('calculateStorageUsed')) {
    function calculateStorageUsed($directories) {
        $totalSize = 0;
        foreach ($directories as $directory) {
            if (!is_dir($directory)) continue;
            foreach (scandir($directory) as $file) {
                if ($file === '.' || $file === '..') continue;
                $path = $directory . '/' . $file;
                if (is_file($path)) {
                    $totalSize += filesize($path);
                } elseif (is_dir($path) && $file !== 'twitch') {
                    foreach (scandir($path) as $subFile) {
                        if ($subFile === '.' || $subFile === '..') continue;
                        $subPath = $path . '/' . $subFile;
                        if (is_file($subPath)) $totalSize += filesize($subPath);
                    }
                }
            }
        }
        return $totalSize;
    }
}

function beta_storage_cache_file($username) {
    return '/var/www/cache/storage_used/' . preg_replace('/[^A-Za-z0-9_-]/', '', (string) $username) . '.json';
}

function beta_storage_walk($username) {
    $media = '/var/www/media/' . $username;
    $walkon = '/var/www/walkons/' . $username;
    $video = '/var/www/videoalerts/' . $username;
    $music = '/var/www/private/music_user/' . $username;
    if (is_dir($media)) return calculateStorageUsed([$walkon, $media, $video, $music]);
    return calculateStorageUsed([$walkon, '/var/www/soundalerts/' . $username, $video, '/var/www/soundalerts/' . $username . '/twitch', $music]);
}

function beta_storage_write_cache($username, $used) {
    $file = beta_storage_cache_file($username);
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0755, true);
    @file_put_contents($file, json_encode(['used' => (int) $used, 'built' => time()]), LOCK_EX);
}

// Walks and caches under a lock so overlapping refreshes never pile up; returns null when another one is already running.
function beta_storage_refresh($username) {
    @set_time_limit(120);
    $file = beta_storage_cache_file($username);
    if (!is_dir(dirname($file))) @mkdir(dirname($file), 0755, true);
    $lock = @fopen($file . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) return null;
    $used = beta_storage_walk($username);
    beta_storage_write_cache($username, $used);
    flock($lock, LOCK_UN);
    return $used;
}

// Sends the response first, then refreshes the figure.
function beta_storage_refresh_after_response($username) {
    register_shutdown_function(function () use ($username) {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        beta_storage_refresh($username);
    });
}
