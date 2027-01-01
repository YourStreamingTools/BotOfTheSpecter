<?php
return [
    'description' => 'Widen spotify_tokens.access_token and refresh_token to TEXT (Spotify tokens can exceed 255 characters)',
    'preview' => 'ALTER TABLE spotify_tokens MODIFY access_token TEXT NOT NULL, MODIFY refresh_token TEXT NOT NULL (each only if not already TEXT).',
    'up' => function (mysqli $conn) {
        $res = $conn->query("SELECT COLUMN_NAME AS col, DATA_TYPE AS type FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spotify_tokens' AND COLUMN_NAME IN ('access_token', 'refresh_token')");
        if (!$res) {
            throw new Exception($conn->error);
        }
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
            if (strtolower($row['type']) === 'text') {
                continue;
            }
            if (!$conn->query("ALTER TABLE spotify_tokens MODIFY {$row['col']} TEXT NOT NULL")) {
                throw new Exception($conn->error);
            }
        }
    },
    'down' => function (mysqli $conn) {
        $res = $conn->query("SELECT COLUMN_NAME AS col, COLUMN_TYPE AS type FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'spotify_tokens' AND COLUMN_NAME IN ('access_token', 'refresh_token')");
        if (!$res) {
            throw new Exception($conn->error);
        }
        foreach ($res->fetch_all(MYSQLI_ASSOC) as $row) {
            if (strtolower($row['type']) === 'varchar(255)') {
                continue;
            }
            if (!$conn->query("ALTER TABLE spotify_tokens MODIFY {$row['col']} VARCHAR(255) NOT NULL")) {
                throw new Exception($conn->error);
            }
        }
    },
];
