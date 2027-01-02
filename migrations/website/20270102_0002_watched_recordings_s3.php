<?php
return [
    'description' => 'Recordings of other channels: remember which files they are, and let each user send their S3 copies to a separate bucket',
    'preview' => "CREATE TABLE user_s3_watched_settings, watched_recordings; user_s3_uploads ADD destination ENUM('default','watched')",
    'up' => function (mysqli $conn) {
        if (!migration_table_exists($conn, 'user_s3_watched_settings')) {
            if (!$conn->query(
                "CREATE TABLE user_s3_watched_settings (
                    user_id INT NOT NULL,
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
                    PRIMARY KEY (user_id)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            )) {
                throw new Exception($conn->error);
            }
        }
        if (!migration_table_exists($conn, 'watched_recordings')) {
            if (!$conn->query(
                "CREATE TABLE watched_recordings (
                    id INT NOT NULL AUTO_INCREMENT,
                    user_id INT NOT NULL,
                    filename VARCHAR(255) NOT NULL,
                    channel_login VARCHAR(25) NOT NULL DEFAULT '',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    UNIQUE KEY uniq_watched_recording (user_id, filename)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            )) {
                throw new Exception($conn->error);
            }
        }
        if (migration_table_exists($conn, 'user_s3_uploads') && !migration_column_exists($conn, 'user_s3_uploads', 'destination')) {
            if (!$conn->query(
                "ALTER TABLE user_s3_uploads
                 ADD COLUMN destination ENUM('default','watched') NOT NULL DEFAULT 'default'"
            )) {
                throw new Exception($conn->error);
            }
        }
    },
    'down' => function (mysqli $conn) {
        if (migration_table_exists($conn, 'user_s3_uploads') && migration_column_exists($conn, 'user_s3_uploads', 'destination')) {
            if (!$conn->query('ALTER TABLE user_s3_uploads DROP COLUMN destination')) {
                throw new Exception($conn->error);
            }
        }
        foreach (['watched_recordings', 'user_s3_watched_settings'] as $table) {
            if (migration_table_exists($conn, $table)) {
                if (!$conn->query("DROP TABLE $table")) {
                    throw new Exception($conn->error);
                }
            }
        }
    },
];
