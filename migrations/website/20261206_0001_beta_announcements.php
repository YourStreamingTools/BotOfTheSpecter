<?php
return [
    'description' => 'Beta dashboard announcements: admin-written messages shown under the Version 6 notice bar',
    'preview' => 'CREATE TABLE beta_announcements (id, message, level, is_active, expires_at, created_by, created_at, updated_at)',
    'up' => function (mysqli $conn) {
        if (!migration_table_exists($conn, 'beta_announcements')) {
            if (!$conn->query(
                "CREATE TABLE beta_announcements (
                    id INT NOT NULL AUTO_INCREMENT,
                    message VARCHAR(500) NOT NULL,
                    level VARCHAR(10) NOT NULL DEFAULT 'info',
                    is_active TINYINT(1) NOT NULL DEFAULT 1,
                    expires_at DATETIME DEFAULT NULL,
                    created_by VARCHAR(64) NOT NULL DEFAULT '',
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                    PRIMARY KEY (id),
                    KEY idx_beta_announcements_live (is_active, expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
            )) {
                throw new Exception($conn->error);
            }
        }
    },
    'down' => function (mysqli $conn) {
        if (migration_table_exists($conn, 'beta_announcements')) {
            if (!$conn->query("DROP TABLE beta_announcements")) {
                throw new Exception($conn->error);
            }
        }
    },
];
