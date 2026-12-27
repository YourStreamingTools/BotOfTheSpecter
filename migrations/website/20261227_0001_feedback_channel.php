<?php
return [
    'description' => 'Add feedback.channel (the Twitch channel a !report was sent from)',
    'preview' => 'ALTER TABLE feedback ADD COLUMN channel VARCHAR(255) DEFAULT NULL (if missing).',
    'up' => function (mysqli $conn) {
        if (!migration_column_exists($conn, 'feedback', 'channel')) {
            if (!$conn->query('ALTER TABLE feedback ADD COLUMN channel VARCHAR(255) DEFAULT NULL AFTER display_name')) {
                throw new Exception($conn->error);
            }
        }
    },
    'down' => function (mysqli $conn) {
        if (migration_column_exists($conn, 'feedback', 'channel')) {
            if (!$conn->query('ALTER TABLE feedback DROP COLUMN channel')) {
                throw new Exception($conn->error);
            }
        }
    },
];
