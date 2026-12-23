<?php
// Beta stand-in for the live includes/file_paths.php: the same variables, but it never touches the object mounts.
// The live file creates and chmods three folders on every request, about a second each on a cold mount.
$user_id = $_SESSION['user_id'] ?? 0;
$username = $_SESSION['username'] ?? 'unknown';
$base_upload_path = '/var/www/soundalerts/';
$soundalert_path = '/var/www/soundalerts/' . $username;
$twitch_sound_alert_path = $base_upload_path . $username . '/twitch';
$media_path = '/var/www/media/' . $username;
$walkon_path = '/var/www/walkons/' . $username;
$videoalert_path = '/var/www/videoalerts/' . $username;
$user_music_path = '/var/www/private/music_user/' . $username;
$public_user_music_path = '/var/www/usermusic/' . $username;

if (!function_exists('ensureDirectoryWritable')) {
    function ensureDirectoryWritable($path) {
        if (!is_dir($path)) {
            if (!mkdir($path, 0755, true)) {
                error_log("Failed to create directory: $path");
                return false;
            }
        }
        if (!is_writable($path)) {
            @chmod($path, 0755);
        }
        return is_writable($path);
    }
}
