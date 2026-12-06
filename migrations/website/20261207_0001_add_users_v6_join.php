<?php
return [
    'description' => 'Add users.v6_joined, v6_status and v6_status_at (v6 multi-channel host opt-in)',
    'preview' => "ALTER TABLE users ADD COLUMN v6_joined TINYINT(1) NOT NULL DEFAULT 0, v6_status VARCHAR(64) NULL, v6_status_at DATETIME NULL (each if missing)",
    'up' => function (mysqli $conn) {
        $columns = [
            'v6_joined' => "TINYINT(1) NOT NULL DEFAULT 0 COMMENT 'Opt-in: the v6 host keeps the bot in this channel while Specter is a moderator'",
            'v6_status' => "VARCHAR(64) NULL COMMENT 'Written by the v6 host: joined, joining, checking, not_mod, left, reauth_needed, error'",
            'v6_status_at' => "DATETIME NULL COMMENT 'When v6_status last changed'",
        ];
        foreach ($columns as $name => $definition) {
            if (!migration_column_exists($conn, 'users', $name)) {
                if (!$conn->query("ALTER TABLE users ADD COLUMN $name $definition")) {
                    throw new Exception($conn->error);
                }
            }
        }
    },
    'down' => function (mysqli $conn) {
        foreach (['v6_status_at', 'v6_status', 'v6_joined'] as $name) {
            if (migration_column_exists($conn, 'users', $name)) {
                if (!$conn->query("ALTER TABLE users DROP COLUMN $name")) {
                    throw new Exception($conn->error);
                }
            }
        }
    },
];
