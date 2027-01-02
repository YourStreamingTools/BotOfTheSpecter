<?php
return [
    'description' => 'Recordings of other channels: S3 settings for each channel instead of one shared setting',
    'preview' => 'CREATE TABLE user_s3_channel_settings (one row per user and channel), filled from user_s3_watched_settings',
    'up' => function (mysqli $conn) {
        if (migration_table_exists($conn, 'user_s3_channel_settings')) {
            return;
        }
        if (!$conn->query(
            "CREATE TABLE user_s3_channel_settings (
                user_id INT NOT NULL,
                channel_login VARCHAR(25) NOT NULL,
                mode ENUM('default','custom') NOT NULL DEFAULT 'default',
                auto_copy TINYINT(1) NOT NULL DEFAULT 0,
                endpoint VARCHAR(512) NOT NULL DEFAULT '',
                region VARCHAR(64) NOT NULL DEFAULT '',
                bucket VARCHAR(255) NOT NULL DEFAULT '',
                prefix VARCHAR(255) NOT NULL DEFAULT '',
                access_key VARCHAR(255) NOT NULL DEFAULT '',
                secret_key TEXT DEFAULT NULL,
                path_style TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id, channel_login)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
        )) {
            throw new Exception($conn->error);
        }
        // The old table stays until the stream server runs the new uploader, which no longer reads it.
        if (migration_table_exists($conn, 'user_s3_watched_settings') && migration_table_exists($conn, 'watched_record_channels')) {
            if (!$conn->query(
                "INSERT INTO user_s3_channel_settings
                    (user_id, channel_login, mode, auto_copy, endpoint, region, bucket, prefix, access_key, secret_key, path_style)
                 SELECT w.user_id, c.channel_login, w.mode, w.auto_copy, w.endpoint, w.region, w.bucket, w.prefix, w.access_key, w.secret_key, w.path_style
                 FROM user_s3_watched_settings w
                 JOIN watched_record_channels c ON c.user_id = w.user_id"
            )) {
                throw new Exception($conn->error);
            }
        }
    },
    'down' => function (mysqli $conn) {
        if (migration_table_exists($conn, 'user_s3_channel_settings')) {
            if (!$conn->query('DROP TABLE user_s3_channel_settings')) {
                throw new Exception($conn->error);
            }
        }
    },
];
