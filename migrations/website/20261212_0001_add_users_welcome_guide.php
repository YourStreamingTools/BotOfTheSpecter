<?php
return [
    'description' => 'Add users.welcome_guide (dashboard first-run welcome guide state)',
    'preview' => 'ALTER TABLE users ADD COLUMN welcome_guide TINYINT NOT NULL DEFAULT 0 (if missing). 0 = not shown yet, 1 = shown, 2 = dismissed for good. Existing users stay at 0 and only see the guide if their bot has never run.',
    'up' => function (mysqli $conn) {
        if (!migration_column_exists($conn, 'users', 'welcome_guide')) {
            if (!$conn->query("ALTER TABLE users ADD COLUMN welcome_guide TINYINT NOT NULL DEFAULT 0 COMMENT '0 not shown yet, 1 shown, 2 dismissed for good'")) {
                throw new Exception($conn->error);
            }
        }
    },
    'down' => function (mysqli $conn) {
        if (migration_column_exists($conn, 'users', 'welcome_guide')) {
            if (!$conn->query('ALTER TABLE users DROP COLUMN welcome_guide')) {
                throw new Exception($conn->error);
            }
        }
    },
];
