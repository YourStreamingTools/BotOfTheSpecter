<?php
// Database
include '/var/www/config/database.php';
$dbname = $_SESSION['username'] ?? '';

// $dbname is a MySQL identifier (CREATE DATABASE / SHOW TABLES / INFORMATION_SCHEMA) and cannot be parameterized; reject anything outside the Twitch username charset.
if (!preg_match('/^[a-zA-Z0-9_]{1,64}$/', $dbname)) {
    error_log('usr_database.php: refusing unsafe dbname: ' . var_export($dbname, true));
    return;
}

// Collect schema console messages for /api/usr_schema.php; echoed <script> tags never reach the browser after first paint.
if (!isset($GLOBALS['usr_schema_logs']) || !is_array($GLOBALS['usr_schema_logs'])) {
    $GLOBALS['usr_schema_logs'] = [];
}
if (!function_exists('usr_schema_log')) {
    function usr_schema_log($message, $level = 'log')
    {
        $GLOBALS['usr_schema_logs'][] = [
            'level' => ($level === 'error') ? 'error' : 'log',
            'message' => (string) $message,
        ];
    }
}
if (!function_exists('usr_merge_command_options_defaults')) {
    function usr_merge_command_options_defaults($conn, $command, $defaults)
    {
        if (!($conn instanceof mysqli) || $command === '' || !is_array($defaults) || !$defaults) {
            return false;
        }
        $stmt = $conn->prepare('SELECT options FROM command_options WHERE command = ?');
        if (!$stmt) {
            return false;
        }
        $stmt->bind_param('s', $command);
        $stmt->execute();
        $result = $stmt->get_result();
        $row = $result ? $result->fetch_assoc() : null;
        $stmt->close();
        $options = [];
        if ($row && isset($row['options']) && $row['options'] !== '' && $row['options'] !== null) {
            $decoded = json_decode($row['options'], true);
            if (is_array($decoded)) {
                $options = $decoded;
            }
        }
        $changed = false;
        foreach ($defaults as $key => $value) {
            if (!array_key_exists($key, $options)) {
                $options[$key] = $value;
                $changed = true;
            }
        }
        $json = json_encode($options, JSON_UNESCAPED_UNICODE);
        if (!$row) {
            $ins = $conn->prepare('INSERT INTO command_options (command, options) VALUES (?, ?)');
            if (!$ins) {
                return false;
            }
            $ins->bind_param('ss', $command, $json);
            $ok = $ins->execute();
            $ins->close();
            return $ok;
        }
        if (!$changed) {
            return false;
        }
        $upd = $conn->prepare('UPDATE command_options SET options = ? WHERE command = ?');
        if (!$upd) {
            return false;
        }
        $upd->bind_param('ss', $json, $command);
        $ok = $upd->execute();
        $upd->close();
        return $ok;
    }
}
require_once __DIR__ . '/usr_schema_marker.php';
if (!function_exists('usr_schema_persist_logs')) {
    // Record the run (and its console messages) in the per-user marker file; $mark_ok marks the schema current.
    function usr_schema_persist_logs($dbname, $mark_ok = false)
    {
        usr_schema_marker_write($dbname, $mark_ok, $GLOBALS['usr_schema_logs'] ?? []);
    }
}

// Fast path: skip schema work when this user's DB was already checked against the current usr_database.php.
// The admin schema page sets usr_schema_force to re-run it regardless.
if (empty($GLOBALS['usr_schema_force']) && usr_schema_marker_is_current($dbname)) {
    return;
}
@set_time_limit(120);

try {
    // Create connection
    $usrDBconn = new mysqli($db_servername, $db_username, $db_password);
    // Check connection
    if ($usrDBconn->connect_error) {
        error_log('usr_database.php connection failed: ' . $usrDBconn->connect_error);
        usr_schema_log('usr_database.php connection failed: ' . $usrDBconn->connect_error, 'error');
        usr_schema_persist_logs($dbname);
        return;
    }
    // Check if the database exists, if not, create it
    $result = $usrDBconn->query("SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA WHERE SCHEMA_NAME = '$dbname'");
    if ($result->num_rows === 0) {
        $sql = "CREATE DATABASE `$dbname`";
        if ($usrDBconn->query($sql) === TRUE) {
            usr_schema_log("Created database $dbname.");
        } else {
            error_log('usr_database.php create database failed: ' . $usrDBconn->error);
            usr_schema_log('usr_database.php create database failed: ' . $usrDBconn->error, 'error');
            usr_schema_persist_logs($dbname);
            return;
        }
    }
    // Close the connection after creating the database
    $usrDBconn->close();
    // Reconnect to the server specifying the database
    $usrDBconn = new mysqli($db_servername, $db_username, $db_password, $dbname);
    // Check connection again
    if ($usrDBconn->connect_error) {
        error_log('usr_database.php reconnection failed: ' . $usrDBconn->connect_error);
        usr_schema_log('usr_database.php reconnection failed: ' . $usrDBconn->connect_error, 'error');
        usr_schema_persist_logs($dbname);
        return;
    }
    usr_schema_log("Checking per-user database schema for $dbname...");
    // List of table creation statements
    $tables = [
        'auto_record_settings' => "
            CREATE TABLE IF NOT EXISTS auto_record_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                enabled TINYINT(1) DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stream_forward_settings' => "
            CREATE TABLE IF NOT EXISTS stream_forward_settings (
                id INT NOT NULL AUTO_INCREMENT,
                service VARCHAR(50) NOT NULL,
                stream_key TEXT DEFAULT NULL,
                enabled TINYINT(1) DEFAULT 0,
                PRIMARY KEY (id),
                UNIQUE KEY service_unique (service)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'everyone' => "
            CREATE TABLE IF NOT EXISTS everyone (
                username VARCHAR(255),
                group_name VARCHAR(255) DEFAULT NULL,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (username)
            ) ENGINE=InnoDB",
        'groups' => "
            CREATE TABLE IF NOT EXISTS `groups` (
                id INT NOT NULL AUTO_INCREMENT,
                name VARCHAR(255),
                PRIMARY KEY (id)
            ) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci",
        'custom_commands' => "
            CREATE TABLE IF NOT EXISTS custom_commands (
                command TEXT,
                response TEXT,
                status TEXT,
                cooldown INT DEFAULT '15',
                cooldown_bucket VARCHAR(255) DEFAULT 'default',
                permission VARCHAR(255) DEFAULT 'everyone',
                aliases TEXT,
                PRIMARY KEY (command(255))
            ) ENGINE=InnoDB",
        'custom_user_commands' => "
            CREATE TABLE IF NOT EXISTS custom_user_commands (
                command TEXT,
                response TEXT,
                status TEXT,
                cooldown INT DEFAULT '15',
                user_id VARCHAR(255),
                PRIMARY KEY (command(255))
            ) ENGINE=InnoDB",
        'builtin_commands' => "
            CREATE TABLE IF NOT EXISTS builtin_commands (
                command VARCHAR(255),
                status VARCHAR(255),
                permission VARCHAR(255),
                cooldown_rate INT DEFAULT 1,
                cooldown_time INT DEFAULT 15,
                cooldown_bucket VARCHAR(255) DEFAULT 'default',
                PRIMARY KEY (command)
            ) ENGINE=InnoDB",
        'user_typos' => "
            CREATE TABLE IF NOT EXISTS user_typos (
                username VARCHAR(255),
                typo_count INT DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (username)
            ) ENGINE=InnoDB",
        'lurk_times' => "
            CREATE TABLE IF NOT EXISTS lurk_times (
                user_id VARCHAR(255),
                start_time DATETIME NOT NULL,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (user_id)
            ) ENGINE=InnoDB",
        'hug_counts' => "
            CREATE TABLE IF NOT EXISTS hug_counts (
                username VARCHAR(255),
                hug_count INT DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (username)
            ) ENGINE=InnoDB",
        'highfive_counts' => "
            CREATE TABLE IF NOT EXISTS highfive_counts (
                username VARCHAR(255),
                highfive_count INT DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (username)
            ) ENGINE=InnoDB",
        'kiss_counts' => "
            CREATE TABLE IF NOT EXISTS kiss_counts (
                username VARCHAR(255),
                kiss_count INT DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (username)
            ) ENGINE=InnoDB",
        'total_deaths' => "
            CREATE TABLE IF NOT EXISTS total_deaths (
                death_count INT DEFAULT 0
            ) ENGINE=InnoDB",
        'per_stream_deaths' => "
            CREATE TABLE IF NOT EXISTS per_stream_deaths (
                game_name VARCHAR(255),
                death_count INT DEFAULT 0,
                PRIMARY KEY (game_name)
            ) ENGINE=InnoDB",
        'game_deaths' => "
            CREATE TABLE IF NOT EXISTS game_deaths (
                game_name VARCHAR(255),
                death_count INT DEFAULT 0,
                PRIMARY KEY (game_name)
            ) ENGINE=InnoDB",
        'game_deaths_settings' => "
            CREATE TABLE IF NOT EXISTS game_deaths_settings (
                game_name VARCHAR(255) PRIMARY KEY
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'custom_counts' => "
            CREATE TABLE IF NOT EXISTS custom_counts (
                id INT PRIMARY KEY AUTO_INCREMENT,
                command VARCHAR(255) NOT NULL,
                count INT NOT NULL
            ) ENGINE=InnoDB",
        'user_counts' => "
            CREATE TABLE IF NOT EXISTS user_counts (
                id INT PRIMARY KEY AUTO_INCREMENT,
                command VARCHAR(255) NOT NULL,
                user VARCHAR(255) NOT NULL,
                count INT DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                UNIQUE (command, user)
            ) ENGINE=InnoDB",
        'reward_counts' => "
            CREATE TABLE IF NOT EXISTS reward_counts (
                id INT PRIMARY KEY AUTO_INCREMENT,
                reward_id VARCHAR(255) NOT NULL,
                user VARCHAR(255) NOT NULL,
                count INT DEFAULT 0,
                UNIQUE (reward_id, user)
            ) ENGINE=InnoDB",
        'bits_data' => "
            CREATE TABLE IF NOT EXISTS bits_data (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(255),
                user_name VARCHAR(255),
                bits INT,
                source VARCHAR(50) DEFAULT 'Twitch',
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB",
        'subscription_data' => "
            CREATE TABLE IF NOT EXISTS subscription_data (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(255),
                user_name VARCHAR(255),
                sub_plan VARCHAR(255),
                months INT,
                source VARCHAR(50) DEFAULT 'Twitch',
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB",
        'followers_data' => "
            CREATE TABLE IF NOT EXISTS followers_data (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(255),
                user_name VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch',
                followed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_followed_at (followed_at)
            ) ENGINE=InnoDB",
        'raid_data' => "
            CREATE TABLE IF NOT EXISTS raid_data (
                id INT PRIMARY KEY AUTO_INCREMENT,
                raider_name VARCHAR(255),
                raider_id VARCHAR(255),
                viewers INT,
                raid_count INT,
                source VARCHAR(50) DEFAULT 'Twitch',
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB",
        'analytic_raids' => "
            CREATE TABLE IF NOT EXISTS analytic_raids (
                id INT PRIMARY KEY AUTO_INCREMENT,
                raider_name VARCHAR(255) NOT NULL,
                viewers INT NOT NULL,
                source VARCHAR(20) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_raider_name (raider_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'analytic_stream_watch_streak' => "
            CREATE TABLE IF NOT EXISTS analytic_stream_watch_streak (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_name VARCHAR(255) NOT NULL,
                streak_value INT NOT NULL DEFAULT 0,
                highest_streak INT NOT NULL DEFAULT 0,
                total_streams_watched INT NOT NULL DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_user_name (user_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'quotes' => "
            CREATE TABLE IF NOT EXISTS quotes (
                id INT PRIMARY KEY AUTO_INCREMENT,
                quote TEXT,
                source VARCHAR(50) DEFAULT 'Twitch',
                added TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB",
        'seen_users' => "
            CREATE TABLE IF NOT EXISTS seen_users (
                id INT PRIMARY KEY AUTO_INCREMENT,
                username VARCHAR(255),
                welcome_message VARCHAR(500) DEFAULT NULL,
                status VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch',
                first_seen DATETIME DEFAULT NULL,
                last_seen DATETIME DEFAULT NULL,
                INDEX idx_username (username),
                INDEX idx_first_seen (first_seen)
            ) ENGINE=InnoDB",
        'seen_today' => "
            CREATE TABLE IF NOT EXISTS seen_today (
                user_id VARCHAR(255),
                username VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (user_id)
            ) ENGINE=InnoDB",
        'timed_messages' => "
            CREATE TABLE IF NOT EXISTS timed_messages (
                id INT PRIMARY KEY AUTO_INCREMENT,
                interval_count INT DEFAULT NULL,
                chat_line_trigger INT DEFAULT NULL,
                message TEXT,
                status VARCHAR(10) DEFAULT True,
                trigger_type ENUM('timer', 'chat_lines', 'both', 'scheduled') NOT NULL DEFAULT 'timer',
                scheduled_time TIME DEFAULT NULL
            ) ENGINE=InnoDB",
        'profile' => "
            CREATE TABLE IF NOT EXISTS profile (
                id INT PRIMARY KEY AUTO_INCREMENT,
                timezone VARCHAR(255) DEFAULT NULL,
                weather_location VARCHAR(255) DEFAULT NULL,
                heartrate_code VARCHAR(8) DEFAULT NULL,
                stream_bounty_api_key VARCHAR(255),
                tanggle_api_token VARCHAR(255) DEFAULT NULL,
                tanggle_community_uuid VARCHAR(255) DEFAULT NULL,
                media_migrated TINYINT(1) DEFAULT 1
            ) ENGINE=InnoDB",
        'protection' => "
            CREATE TABLE IF NOT EXISTS protection (
                url_blocking VARCHAR(500) DEFAULT 'False',
                term_blocking VARCHAR(500) DEFAULT 'False',
                block_first_message_commands VARCHAR(10) DEFAULT 'False',
                block_first_message_command_mode VARCHAR(20) DEFAULT 'all',
                block_first_message_selected_commands VARCHAR(500) DEFAULT '[]',
                word_replace_enabled VARCHAR(10) DEFAULT 'False',
                word_replace_word VARCHAR(32) DEFAULT 'fun',
                word_replace_frequency INT DEFAULT 30,
                word_replace_rate INT DEFAULT 10,
                word_replace_cooldown INT DEFAULT 30,
                ban_monitored_users VARCHAR(10) DEFAULT 'False',
                spam_auto_ban VARCHAR(10) DEFAULT 'True',
                spam_auto_ban_limit INT DEFAULT 5
            ) ENGINE=InnoDB",
        'link_whitelist' => "
            CREATE TABLE IF NOT EXISTS link_whitelist (
                link VARCHAR(255),
                PRIMARY KEY (link)
            ) ENGINE=InnoDB",
        'link_blacklisting' => "
            CREATE TABLE IF NOT EXISTS link_blacklisting (
                link VARCHAR(255),
                PRIMARY KEY (link)
            ) ENGINE=InnoDB",
        'blocked_terms' => "
            CREATE TABLE IF NOT EXISTS blocked_terms (
                term VARCHAR(255),
                PRIMARY KEY (term)
            ) ENGINE=InnoDB",
        'word_replace_ignored_users' => "
            CREATE TABLE IF NOT EXISTS word_replace_ignored_users (
                username VARCHAR(255) PRIMARY KEY,
                opted_out_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                source VARCHAR(32) DEFAULT 'chat'
            ) ENGINE=InnoDB",
        'word_replace_ignored_words' => "
            CREATE TABLE IF NOT EXISTS word_replace_ignored_words (
                word VARCHAR(64) PRIMARY KEY
            ) ENGINE=InnoDB",
        'stream_credits' => "
            CREATE TABLE IF NOT EXISTS stream_credits (
                id INT PRIMARY KEY AUTO_INCREMENT,
                username VARCHAR(255),
                event VARCHAR(255),
                data VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch'
            ) ENGINE=InnoDB",
        'message_counts' => "
            CREATE TABLE IF NOT EXISTS message_counts (
                username VARCHAR(255),
                message_count INT NOT NULL,
                user_level VARCHAR(255) NOT NULL,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (username)
            ) ENGINE=InnoDB",
        'bot_points' => "
            CREATE TABLE IF NOT EXISTS bot_points (
                user_id VARCHAR(50),
                user_name VARCHAR(50),
                points INT DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (user_id),
                INDEX idx_user_name (user_name)
            ) ENGINE=InnoDB",
        'bot_settings' => "
            CREATE TABLE IF NOT EXISTS bot_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                point_name TEXT,
                point_amount_chat VARCHAR(50),
                point_amount_follower VARCHAR(50),
                point_amount_subscriber VARCHAR(50),
                point_amount_cheer VARCHAR(50),
                point_amount_raid VARCHAR(50),
                subscriber_multiplier VARCHAR(50),
                excluded_users TEXT
            ) ENGINE=InnoDB",
        'point_store_settings' => "
            CREATE TABLE IF NOT EXISTS point_store_settings (
                id INT PRIMARY KEY,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                paused TINYINT(1) NOT NULL DEFAULT 0,
                stream_online_only TINYINT(1) NOT NULL DEFAULT 0,
                global_cooldown_seconds INT NOT NULL DEFAULT 0,
                max_purchases_per_user_per_stream INT DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'point_store_items' => "
            CREATE TABLE IF NOT EXISTS point_store_items (
                id INT PRIMARY KEY AUTO_INCREMENT,
                title VARCHAR(150) NOT NULL,
                slug VARCHAR(160) DEFAULT NULL,
                description TEXT DEFAULT NULL,
                cost INT NOT NULL DEFAULT 100,
                item_type VARCHAR(40) NOT NULL DEFAULT 'sound_alert',
                payload JSON DEFAULT NULL,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                cooldown_seconds INT NOT NULL DEFAULT 0,
                max_per_stream INT DEFAULT NULL,
                stock INT DEFAULT NULL,
                sort_order INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_point_store_slug (slug),
                INDEX idx_point_store_enabled (enabled),
                INDEX idx_point_store_sort (sort_order, cost, title)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'point_store_purchases' => "
            CREATE TABLE IF NOT EXISTS point_store_purchases (
                id BIGINT PRIMARY KEY AUTO_INCREMENT,
                item_id INT DEFAULT NULL,
                item_title VARCHAR(150) NOT NULL,
                item_type VARCHAR(40) NOT NULL,
                cost INT NOT NULL,
                user_id VARCHAR(50) DEFAULT NULL,
                user_name VARCHAR(50) NOT NULL,
                balance_after INT DEFAULT NULL,
                source VARCHAR(20) NOT NULL DEFAULT 'members',
                status VARCHAR(30) NOT NULL DEFAULT 'completed',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_point_store_purchases_user (user_name),
                INDEX idx_point_store_purchases_item (item_id),
                INDEX idx_point_store_purchases_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'channel_point_rewards' => "
            CREATE TABLE IF NOT EXISTS channel_point_rewards (
                reward_id VARCHAR(255),
                reward_title VARCHAR(255),
                reward_cost VARCHAR(255),
                custom_message TEXT,
                usage_count INT DEFAULT 0,
                managed_by VARCHAR(50) DEFAULT 'twitch',
                PRIMARY KEY (reward_id)
            ) ENGINE=InnoDB",
        'active_timers' => "
            CREATE TABLE IF NOT EXISTS active_timers (
                user_id BIGINT NOT NULL,
                end_time DATETIME NOT NULL,
                PRIMARY KEY (user_id)
            ) ENGINE=InnoDB",
        'poll_results' => "
            CREATE TABLE IF NOT EXISTS poll_results (
                poll_id VARCHAR(255) PRIMARY KEY,
                poll_name VARCHAR(255),
                poll_option_one VARCHAR(255),
                poll_option_two VARCHAR(255),
                poll_option_three VARCHAR(255),
                poll_option_four VARCHAR(255),
                poll_option_five VARCHAR(255),
                poll_option_one_results INT,
                poll_option_two_results INT,
                poll_option_three_results INT,
                poll_option_four_results INT,
                poll_option_five_results INT,
                bits_used INT,
                channel_points_used INT,
                started_at DATETIME,
                ended_at DATETIME
            ) ENGINE=InnoDB",
        'tipping_settings' => "
            CREATE TABLE IF NOT EXISTS tipping_settings (
                StreamElements TEXT DEFAULT NULL,
                StreamLabs TEXT DEFAULT NULL
            ) ENGINE=InnoDB",
        'tipping' => "
            CREATE TABLE IF NOT EXISTS tipping (
                id INT PRIMARY KEY AUTO_INCREMENT,
                username VARCHAR(255),
                amount DECIMAL(10, 2),
                message TEXT,
                source VARCHAR(255),
                tip_id VARCHAR(255) DEFAULT NULL,
                currency VARCHAR(10) DEFAULT NULL,
                created_at DATETIME DEFAULT NULL,
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB",
        'categories' => "
            CREATE TABLE IF NOT EXISTS categories (
                id INT(11) NOT NULL AUTO_INCREMENT,
                category VARCHAR(255) NOT NULL,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'showobs' => "
            CREATE TABLE IF NOT EXISTS showobs (
                id INT(11) NOT NULL AUTO_INCREMENT,
                font VARCHAR(50) NOT NULL DEFAULT 'Arial',
                color VARCHAR(50) NOT NULL DEFAULT 'Black',
                list VARCHAR(10) NOT NULL DEFAULT 'Bullet',
                shadow TINYINT(1) NOT NULL DEFAULT 0,
                bold TINYINT(1) NOT NULL DEFAULT 0,
                font_size INT(11) NOT NULL DEFAULT 22,
                show_completed TINYINT(1) NOT NULL DEFAULT 1,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=latin1",
        'todos' => "
            CREATE TABLE IF NOT EXISTS todos (
                id INT(255) NOT NULL AUTO_INCREMENT,
                objective VARCHAR(255) NOT NULL,
                category VARCHAR(255) DEFAULT NULL,
                completed VARCHAR(3) NOT NULL DEFAULT 'No',
                private TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=latin1",
        'quote_category' => "
            CREATE TABLE IF NOT EXISTS quote_category (
                id INT(11) NOT NULL AUTO_INCREMENT,
                quote_id INT(11),
                category_id INT(11),
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'sound_alerts' => "
            CREATE TABLE IF NOT EXISTS sound_alerts (
                reward_id VARCHAR(255) NOT NULL,
                sound_mapping TEXT,
                PRIMARY KEY (reward_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'walkons' => "
            CREATE TABLE IF NOT EXISTS walkons (
                twitch_user_id VARCHAR(50) NOT NULL,
                twitch_user_name VARCHAR(100) NOT NULL,
                media_file VARCHAR(255) NOT NULL,
                mode VARCHAR(20) NOT NULL DEFAULT 'sound',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (twitch_user_id),
                INDEX idx_media_file (media_file)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'twitch_sound_alerts' => "
            CREATE TABLE IF NOT EXISTS twitch_sound_alerts (
                twitch_alert_id VARCHAR(255) NOT NULL,
                sound_mapping TEXT,
                PRIMARY KEY (twitch_alert_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'video_alerts' => "
            CREATE TABLE IF NOT EXISTS video_alerts (
                reward_id VARCHAR(255) NOT NULL,
                video_mapping TEXT,
                PRIMARY KEY (reward_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'twitch_alerts' => "
            CREATE TABLE IF NOT EXISTS twitch_alerts (
                id INT PRIMARY KEY AUTO_INCREMENT,
                alert_category VARCHAR(50) NOT NULL,
                variant_name VARCHAR(100) NOT NULL,
                variant_index INT NOT NULL DEFAULT 0,
                enabled TINYINT(1) DEFAULT 1,
                alert_condition VARCHAR(255) DEFAULT NULL,
                duration INT DEFAULT 8,
                animation_in VARCHAR(50) DEFAULT 'fadeIn',
                animation_out VARCHAR(50) DEFAULT 'fadeOut',
                animation_in_duration DECIMAL(3,1) DEFAULT 1.0,
                animation_out_duration DECIMAL(3,1) DEFAULT 1.0,
                layout_preset VARCHAR(20) DEFAULT 'above',
                bg_color VARCHAR(20) DEFAULT '#FFFFFF',
                bg_opacity INT DEFAULT 0,
                padding INT DEFAULT 16,
                gap INT DEFAULT 16,
                rounded_corners TINYINT(1) DEFAULT 1,
                drop_shadow TINYINT(1) DEFAULT 1,
                message_template TEXT DEFAULT NULL,
                font_family VARCHAR(100) DEFAULT 'Roboto',
                font_weight VARCHAR(20) DEFAULT 'Semi-Bold',
                font_size INT DEFAULT 24,
                text_alignment VARCHAR(20) DEFAULT 'center',
                text_vertical_alignment VARCHAR(20) DEFAULT 'center',
                text_color VARCHAR(20) DEFAULT '#FFFFFF',
                accent_color VARCHAR(20) DEFAULT '#A1C53A',
                ad_color VARCHAR(7) DEFAULT '#F5C518',
                text_drop_shadow TINYINT(1) DEFAULT 1,
                tts_enabled TINYINT(1) DEFAULT 0,
                alert_image VARCHAR(255) DEFAULT NULL,
                image_scale INT DEFAULT 100,
                image_volume INT DEFAULT 0,
                alert_sound VARCHAR(255) DEFAULT NULL,
                sound_volume INT DEFAULT 50,
                video_size INT DEFAULT 70,
                celebration_enabled TINYINT(1) DEFAULT 0,
                celebration_effect VARCHAR(50) DEFAULT 'fireworks',
                celebration_intensity VARCHAR(20) DEFAULT 'light',
                celebration_area VARCHAR(50) DEFAULT 'full',
                screen_position VARCHAR(20) DEFAULT NULL,
                position_x DECIMAL(5,2) DEFAULT NULL,
                position_y DECIMAL(5,2) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_category_variant (alert_category, variant_index)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'twitch_alert_category_settings' => "
            CREATE TABLE IF NOT EXISTS twitch_alert_category_settings (
                category VARCHAR(50) NOT NULL,
                randomize TINYINT(1) DEFAULT 0,
                PRIMARY KEY (category)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'twitch_alert_display' => "
            CREATE TABLE IF NOT EXISTS twitch_alert_display (
                id TINYINT NOT NULL PRIMARY KEY,
                canvas VARCHAR(12) NOT NULL DEFAULT '1920x1080'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'joke_settings' => "
            CREATE TABLE IF NOT EXISTS joke_settings (
                id INT(11) NOT NULL AUTO_INCREMENT,
                blacklist TEXT,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'watch_time' => "
            CREATE TABLE IF NOT EXISTS watch_time (
                user_id VARCHAR(255) NOT NULL,
                username VARCHAR(255) NOT NULL,
                total_watch_time_live INT DEFAULT 0,
                total_watch_time_offline INT DEFAULT 0,
                last_active VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch',
                PRIMARY KEY (user_id),
                INDEX idx_total_watch_time_live (total_watch_time_live),
                INDEX idx_username (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'watch_time_excluded_users' => "
            CREATE TABLE IF NOT EXISTS watch_time_excluded_users (
                excluded_users VARCHAR(255) DEFAULT NULL,
                UNIQUE (excluded_users)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'subathon_settings' => "
            CREATE TABLE IF NOT EXISTS subathon_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                starting_minutes INT DEFAULT NULL,
                cheer_add INT DEFAULT NULL,
                sub_add_1 INT DEFAULT NULL,
                sub_add_2 INT DEFAULT NULL,
                sub_add_3 INT DEFAULT NULL,
                donation_add INT DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'subathon' => "
            CREATE TABLE IF NOT EXISTS subathon (
                id INT PRIMARY KEY AUTO_INCREMENT,
                start_time DATETIME NOT NULL,
                end_time DATETIME NOT NULL,
                starting_minutes INT NOT NULL DEFAULT 60,
                paused TINYINT(1) NOT NULL DEFAULT 0,
                remaining_minutes INT NOT NULL DEFAULT 0,
                remaining_seconds INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tts_settings' => "
            CREATE TABLE IF NOT EXISTS tts_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                voice VARCHAR(50),
                language VARCHAR(10),
                style VARCHAR(20) NOT NULL DEFAULT 'normal',
                expressive_voice VARCHAR(64) DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'streamer_preferences' => "
            CREATE TABLE IF NOT EXISTS streamer_preferences (
                id INT AUTO_INCREMENT PRIMARY KEY,
                send_welcome_messages TINYINT(1),
                default_welcome_message TEXT,
                new_default_welcome_message TEXT,
                default_vip_welcome_message TEXT,
                new_default_vip_welcome_message TEXT,
                default_mod_welcome_message TEXT,
                new_default_mod_welcome_message TEXT,
                music_source VARCHAR(20) DEFAULT 'system',
                music_playlist_filter TEXT DEFAULT NULL,
                music_autoplay TINYINT(1) NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stream_lotto' => "
            CREATE TABLE IF NOT EXISTS stream_lotto (
                id INT PRIMARY KEY AUTO_INCREMENT,
                username VARCHAR(255),
                winning_numbers VARCHAR(255),
                supplementary_numbers VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch',
                UNIQUE (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stream_lotto_winning_numbers' => "
            CREATE TABLE IF NOT EXISTS stream_lotto_winning_numbers (
                id INT PRIMARY KEY AUTO_INCREMENT,
                winning_numbers VARCHAR(255),
                supplementary_numbers VARCHAR(255),
                UNIQUE (winning_numbers)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'vip_today' => "
            CREATE TABLE IF NOT EXISTS vip_today (
                user_id VARCHAR(255) NOT NULL,
                username VARCHAR(255) DEFAULT NULL,
                added_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'raffles' => "
            CREATE TABLE IF NOT EXISTS raffles (
                id INT PRIMARY KEY AUTO_INCREMENT,
                name VARCHAR(255) NOT NULL,
                prize TEXT,
                number_of_winners INT DEFAULT 1,
                status VARCHAR(20) DEFAULT 'scheduled',
                is_weighted TINYINT(1) DEFAULT 0,
                weight_sub_t1 DECIMAL(5,2) DEFAULT 2.00,
                weight_sub_t2 DECIMAL(5,2) DEFAULT 3.00,
                weight_sub_t3 DECIMAL(5,2) DEFAULT 4.00,
                weight_vip DECIMAL(5,2) DEFAULT 1.50,
                exclude_mods TINYINT(1) DEFAULT 0,
                subscribers_only TINYINT(1) DEFAULT 0,
                followers_only TINYINT(1) DEFAULT 0,
                followers_min_enabled TINYINT(1) DEFAULT 0,
                followers_min_value INT DEFAULT 0,
                followers_min_unit VARCHAR(10) DEFAULT 'days',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'raffle_entries' => "
            CREATE TABLE IF NOT EXISTS raffle_entries (
                id INT PRIMARY KEY AUTO_INCREMENT,
                raffle_id INT NOT NULL,
                user_id VARCHAR(255),
                username VARCHAR(255),
                weight INT DEFAULT 1,
                source VARCHAR(50) DEFAULT 'Twitch',
                entered_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE (raffle_id, username),
                FOREIGN KEY (raffle_id) REFERENCES raffles(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'raffle_winners' => "
            CREATE TABLE IF NOT EXISTS raffle_winners (
                id INT PRIMARY KEY AUTO_INCREMENT,
                raffle_id INT NOT NULL,
                entry_id INT NOT NULL,
                username VARCHAR(255),
                user_id VARCHAR(255),
                source VARCHAR(50) DEFAULT 'Twitch',
                won_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (raffle_id) REFERENCES raffles(id) ON DELETE CASCADE,
                FOREIGN KEY (entry_id) REFERENCES raffle_entries(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'ad_notice_settings' => "
            CREATE TABLE IF NOT EXISTS ad_notice_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                ad_start_message VARCHAR(500),
                ad_end_message VARCHAR(500),
                ad_upcoming_message VARCHAR(500),
                ad_snoozed_message VARCHAR(500),
                enable_ad_notice TINYINT(1) DEFAULT 1,
                enable_upcoming_ad_message TINYINT(1) DEFAULT 1,
                ad_1min_message VARCHAR(500),
                enable_1min_ad_message TINYINT(1) DEFAULT 0,
                enable_start_ad_message TINYINT(1) DEFAULT 1,
                enable_end_ad_message TINYINT(1) DEFAULT 1,
                enable_snoozed_ad_message TINYINT(1) DEFAULT 1,
                enable_ai_ad_breaks TINYINT(1) DEFAULT 0,
                enable_raid_ad_snooze TINYINT(1) DEFAULT 1,
                raid_ad_snooze_window_minutes INT DEFAULT 10,
                enable_raid_ad_snooze_message TINYINT(1) DEFAULT 1,
                raid_ad_snooze_message VARCHAR(500)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'ad_break_state' => "
            CREATE TABLE IF NOT EXISTS ad_break_state (
                id TINYINT PRIMARY KEY DEFAULT 1,
                started_at BIGINT NOT NULL DEFAULT 0,
                duration_seconds INT NOT NULL DEFAULT 0,
                eta_end BIGINT NOT NULL DEFAULT 0,
                end_notice_sent TINYINT(1) NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'streaming_settings' => "
            CREATE TABLE IF NOT EXISTS streaming_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                twitch_key VARCHAR(255),
                forward_to_twitch TINYINT(1)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'twitch_chat_alerts' => "
            CREATE TABLE IF NOT EXISTS twitch_chat_alerts (
                alert_type VARCHAR(255) PRIMARY KEY,
                alert_message TEXT
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'reward_streaks' => "
            CREATE TABLE IF NOT EXISTS reward_streaks (
                reward_id VARCHAR(255) PRIMARY KEY,
                `current_user` VARCHAR(255),
                streak INT DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stream_status' => "
            CREATE TABLE IF NOT EXISTS stream_status (
                status VARCHAR(255),
                UNIQUE (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'chat_history' => "
            CREATE TABLE IF NOT EXISTS chat_history (
                author VARCHAR(255),
                message TEXT,
                source VARCHAR(50) DEFAULT 'Twitch',
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_timestamp (timestamp)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'member_streams' => "
            CREATE TABLE IF NOT EXISTS member_streams (
                id INT PRIMARY KEY AUTO_INCREMENT,
                username VARCHAR(255) NOT NULL,
                stream_url VARCHAR(255) NOT NULL,
                UNIQUE (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        "command_options" => "
            CREATE TABLE IF NOT EXISTS command_options (
                command TEXT,
                options JSON,
                PRIMARY KEY (command(255))
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'custom_command_random_pick_options' => "
            CREATE TABLE IF NOT EXISTS custom_command_random_pick_options (
                command VARCHAR(255) NOT NULL,
                many_options_enabled TINYINT(1) NOT NULL DEFAULT 0,
                options JSON,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (command)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'bingo_games' => "
            CREATE TABLE IF NOT EXISTS bingo_games (
                game_id VARCHAR(255) PRIMARY KEY,
                start_time DATETIME DEFAULT CURRENT_TIMESTAMP,
                end_time DATETIME NULL,
                events_count INT DEFAULT 0,
                is_sub_only BOOLEAN DEFAULT FALSE,
                random_call_only BOOLEAN DEFAULT TRUE,
                status ENUM('active', 'completed') DEFAULT 'active'
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'bingo_winners' => "
            CREATE TABLE IF NOT EXISTS bingo_winners (
                id INT PRIMARY KEY AUTO_INCREMENT,
                game_id VARCHAR(255) NOT NULL,
                player_name VARCHAR(255) NOT NULL,
                player_id VARCHAR(255) NOT NULL,
                `rank` INT NOT NULL,
                source VARCHAR(50) DEFAULT 'Twitch',
                timestamp DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_game_id (game_id),
                INDEX idx_rank (`rank`),
                FOREIGN KEY (game_id) REFERENCES bingo_games(game_id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'bingo_players' => "
            CREATE TABLE IF NOT EXISTS bingo_players (
                id INT AUTO_INCREMENT PRIMARY KEY,
                game_id VARCHAR(36) NOT NULL,
                player_name VARCHAR(255) NOT NULL,
                player_id VARCHAR(50) NOT NULL,
                source VARCHAR(50) DEFAULT 'Twitch',
                joined_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY unique_game_player (game_id, player_id),
                INDEX idx_game_id (game_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tanggle_room_completions' => "
            CREATE TABLE IF NOT EXISTS tanggle_room_completions (
                id INT PRIMARY KEY AUTO_INCREMENT,
                room_uuid VARCHAR(255) NOT NULL,
                redirect_url VARCHAR(255) DEFAULT NULL,
                room_title VARCHAR(255) DEFAULT NULL,
                piece_count INT DEFAULT NULL,
                piece_completed INT DEFAULT NULL,
                piece_x INT DEFAULT NULL,
                piece_y INT DEFAULT NULL,
                player_count INT DEFAULT NULL,
                player_limit INT DEFAULT NULL,
                image_uuid VARCHAR(255) DEFAULT NULL,
                image_slug VARCHAR(255) DEFAULT NULL,
                image_public_id INT DEFAULT NULL,
                community_uuid VARCHAR(255) DEFAULT NULL,
                community_name VARCHAR(255) DEFAULT NULL,
                winner_username VARCHAR(255) DEFAULT NULL,
                winner_twitch_username VARCHAR(255) DEFAULT NULL,
                winner_score INT DEFAULT NULL,
                winner_timer_seconds DECIMAL(12,3) DEFAULT NULL,
                created_at DATETIME DEFAULT NULL,
                completed_at DATETIME DEFAULT NULL,
                participants_json JSON DEFAULT NULL,
                raw_payload JSON,
                recorded_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uq_room_uuid (room_uuid),
                INDEX idx_completed_at (completed_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tanggle_puzzle_stats' => "
            CREATE TABLE IF NOT EXISTS tanggle_puzzle_stats (
                id TINYINT PRIMARY KEY,
                completed_count INT NOT NULL DEFAULT 0,
                last_completed_room_uuid VARCHAR(255) DEFAULT NULL,
                last_completed_at DATETIME DEFAULT NULL,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'working_study_overlay_settings' => "
            CREATE TABLE IF NOT EXISTS working_study_overlay_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                focus_minutes INT DEFAULT 60,
                micro_break_minutes INT DEFAULT 5,
                recharge_break_minutes INT DEFAULT 30,
                reward_enabled TINYINT(1) DEFAULT 0,
                reward_points_per_task INT DEFAULT 10,
                cycle_count INT DEFAULT 4,
                show_cycle_badge TINYINT(1) DEFAULT 0,
                auto_cycle_enabled TINYINT(1) DEFAULT 0,
                theme VARCHAR(50) DEFAULT 'dark',
                list_view_mode ENUM('split','unified') DEFAULT 'split',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'generated_sounds' => "
            CREATE TABLE IF NOT EXISTS generated_sounds (
                id INT PRIMARY KEY AUTO_INCREMENT,
                prompt VARCHAR(500) NOT NULL,
                duration_seconds DECIMAL(4,1) DEFAULT NULL,
                filename VARCHAR(255) DEFAULT NULL,
                created_by VARCHAR(64) DEFAULT NULL,
                status VARCHAR(20) NOT NULL DEFAULT 'done',
                error_message VARCHAR(100) DEFAULT NULL,
                refunded TINYINT(1) NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_generated_sounds_created (created_at),
                INDEX idx_generated_sounds_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'user_socials' => "
            CREATE TABLE IF NOT EXISTS user_socials (
                id INT PRIMARY KEY AUTO_INCREMENT,
                platform VARCHAR(50) NOT NULL,
                handle VARCHAR(255) NOT NULL,
                is_active TINYINT(1) DEFAULT 1,
                display_order INT DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY unique_platform (platform)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'automated_shoutout_settings' => "
            CREATE TABLE IF NOT EXISTS automated_shoutout_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                cooldown_minutes INT NOT NULL DEFAULT 60,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                CHECK (cooldown_minutes >= 60)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'automated_shoutout_tracking' => "
            CREATE TABLE IF NOT EXISTS automated_shoutout_tracking (
                user_id VARCHAR(255) PRIMARY KEY,
                user_name VARCHAR(255) NOT NULL,
                shoutout_time DATETIME NOT NULL,
                INDEX idx_shoutout_time (shoutout_time)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'shoutout_history' => "
            CREATE TABLE IF NOT EXISTS shoutout_history (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(255),
                user_name VARCHAR(255),
                via VARCHAR(20) DEFAULT NULL,
                source VARCHAR(50) DEFAULT 'Twitch',
                given_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_given_at (given_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stream_session_stats' => "
            CREATE TABLE IF NOT EXISTS stream_session_stats (
                id INT PRIMARY KEY AUTO_INCREMENT,
                ad_break_count INT DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'eventsub_sessions' => "
            CREATE TABLE IF NOT EXISTS eventsub_sessions (
                session_id VARCHAR(255) PRIMARY KEY,
                session_name VARCHAR(255) NOT NULL,
                last_updated TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'streamer_tasks' => "
            CREATE TABLE IF NOT EXISTS streamer_tasks (
                id INT PRIMARY KEY AUTO_INCREMENT,
                title VARCHAR(255) NOT NULL,
                description TEXT DEFAULT NULL,
                category VARCHAR(100) DEFAULT 'General',
                status ENUM('pending','active','completed','rejected','hidden') DEFAULT 'active',
                approval_status ENUM('auto','pending_approval','approved','rejected') DEFAULT 'auto',
                reward_points INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                project VARCHAR(100) DEFAULT NULL,
                backlog_position INT DEFAULT NULL,
                user_id VARCHAR(50) DEFAULT NULL,
                user_name VARCHAR(100) DEFAULT NULL,
                completed_at TIMESTAMP NULL DEFAULT NULL,
                task_type ENUM('task','timer') DEFAULT 'task',
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'user_tasks' => "
            CREATE TABLE IF NOT EXISTS user_tasks (
                id INT PRIMARY KEY AUTO_INCREMENT,
                streamer_task_id INT DEFAULT NULL,
                user_id VARCHAR(50) NOT NULL,
                user_name VARCHAR(100) NOT NULL,
                title VARCHAR(255) NOT NULL,
                description TEXT DEFAULT NULL,
                category VARCHAR(100) DEFAULT 'General',
                status ENUM('pending','active','completed','rejected') DEFAULT 'active',
                approval_status ENUM('auto','pending_approval','approved','rejected') DEFAULT 'auto',
                reward_points INT DEFAULT 0,
                backlog_position INT DEFAULT NULL,
                project VARCHAR(100) DEFAULT NULL,
                completed_at TIMESTAMP NULL DEFAULT NULL,
                task_type ENUM('task','timer') DEFAULT 'task',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_status (status),
                INDEX idx_approval (approval_status),
                INDEX idx_backlog (user_id, backlog_position),
                INDEX idx_user_project (user_id, project)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'task_reward_log' => "
            CREATE TABLE IF NOT EXISTS task_reward_log (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_task_id INT NOT NULL,
                user_id VARCHAR(50) NOT NULL,
                user_name VARCHAR(100) NOT NULL,
                points_awarded INT NOT NULL DEFAULT 0,
                rewarded_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_task_reward (user_task_id),
                INDEX idx_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'task_settings' => "
            CREATE TABLE IF NOT EXISTS task_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                require_approval TINYINT(1) DEFAULT 0,
                default_reward_points INT DEFAULT 50,
                allow_user_tasks TINYINT(1) DEFAULT 1,
                task_visible_overlay TINYINT(1) DEFAULT 1,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'user_active_project' => "
            CREATE TABLE IF NOT EXISTS user_active_project (
                user_id VARCHAR(50) PRIMARY KEY,
                user_name VARCHAR(100) NOT NULL,
                project VARCHAR(100) DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'user_projects' => "
            CREATE TABLE IF NOT EXISTS user_projects (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(50) NOT NULL,
                user_name VARCHAR(100) NOT NULL,
                name VARCHAR(100) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user_project (user_id, name),
                INDEX idx_user_id (user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'user_timers' => "
            CREATE TABLE IF NOT EXISTS user_timers (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(50) NOT NULL,
                user_name VARCHAR(100) NOT NULL,
                label VARCHAR(255) DEFAULT NULL,
                work_minutes INT NOT NULL,
                break_minutes INT DEFAULT 0,
                total_cycles INT DEFAULT 1,
                current_cycle INT DEFAULT 1,
                current_phase ENUM('work','break','completed','cancelled') DEFAULT 'work',
                phase_started_at DATETIME NOT NULL,
                phase_ends_at DATETIME NOT NULL,
                status ENUM('active','completed','cancelled') DEFAULT 'active',
                task_id INT DEFAULT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_user_id (user_id),
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'credits_overlay_settings' => "
            CREATE TABLE IF NOT EXISTS credits_overlay_settings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                scroll_speed INT NOT NULL DEFAULT 50,
                text_color VARCHAR(20) NOT NULL DEFAULT '#FFFFFF',
                font_family VARCHAR(100) NOT NULL DEFAULT 'Arial',
                looping TINYINT(1) NOT NULL DEFAULT 1
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'closed_captions_settings' => "
            CREATE TABLE IF NOT EXISTS closed_captions_settings (
                id TINYINT PRIMARY KEY DEFAULT 1,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                language VARCHAR(10) NOT NULL DEFAULT 'en-US',
                font_size INT NOT NULL DEFAULT 32,
                text_color VARCHAR(20) NOT NULL DEFAULT '#FFFFFF',
                background_style VARCHAR(20) NOT NULL DEFAULT 'box',
                position VARCHAR(20) NOT NULL DEFAULT 'bottom',
                max_lines INT NOT NULL DEFAULT 2,
                fade_seconds INT NOT NULL DEFAULT 5,
                profanity_filter TINYINT(1) NOT NULL DEFAULT 0,
                action_tags_enabled TINYINT(1) DEFAULT 0,
                target_language VARCHAR(10) NOT NULL DEFAULT '',
                font_family VARCHAR(50) NOT NULL DEFAULT 'Inter',
                show_confidence TINYINT(1) NOT NULL DEFAULT 1,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'avatar_settings' => "
            CREATE TABLE IF NOT EXISTS avatar_settings (
                id TINYINT PRIMARY KEY DEFAULT 1,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                closed_image VARCHAR(255) DEFAULT NULL,
                open_image VARCHAR(255) DEFAULT NULL,
                closed_blink_image VARCHAR(255) DEFAULT NULL,
                open_blink_image VARCHAR(255) DEFAULT NULL,
                blink_image VARCHAR(255) DEFAULT NULL,
                position ENUM('top-left','top-right','bottom-left','bottom-right','custom') NOT NULL DEFAULT 'bottom-right',
                pos_x INT NOT NULL DEFAULT 0,
                pos_y INT NOT NULL DEFAULT 0,
                scale DECIMAL(4,2) NOT NULL DEFAULT 1.00,
                flip TINYINT(1) NOT NULL DEFAULT 0,
                mic_threshold DECIMAL(5,3) NOT NULL DEFAULT 0.080,
                attack_ms INT NOT NULL DEFAULT 40,
                release_ms INT NOT NULL DEFAULT 180,
                loud_threshold DECIMAL(5,3) NOT NULL DEFAULT 0.250,
                blink_enabled TINYINT(1) NOT NULL DEFAULT 1,
                blink_interval_min INT NOT NULL DEFAULT 3,
                blink_interval_max INT NOT NULL DEFAULT 6,
                bounce_enabled TINYINT(1) NOT NULL DEFAULT 1,
                bounce_intensity TINYINT NOT NULL DEFAULT 5,
                weather VARCHAR(16) NOT NULL DEFAULT 'off',
                weather_intensity TINYINT UNSIGNED NOT NULL DEFAULT 5,
                active_expression VARCHAR(60) NOT NULL DEFAULT 'default',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'closed_captions_corrections' => "
            CREATE TABLE IF NOT EXISTS closed_captions_corrections (
                id INT PRIMARY KEY AUTO_INCREMENT,
                match_text VARCHAR(255) NOT NULL,
                replace_text VARCHAR(255) NOT NULL,
                match_mode ENUM('word','substring') NOT NULL DEFAULT 'word',
                case_sensitive TINYINT(1) NOT NULL DEFAULT 0,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                sort_order INT NOT NULL DEFAULT 0,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_enabled (enabled)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // song_id + in_queue mark a Spotify request that is still in the queue. The media player log is this same table.
        'song_request_analytics' => "
            CREATE TABLE IF NOT EXISTS song_request_analytics (
                id INT PRIMARY KEY AUTO_INCREMENT,
                song_name VARCHAR(255) NOT NULL,
                artist_name VARCHAR(255) NOT NULL,
                requested_by VARCHAR(255) NOT NULL,
                song_id VARCHAR(255) DEFAULT NULL,
                in_queue TINYINT(1) NOT NULL DEFAULT 0,
                source VARCHAR(50) DEFAULT 'Twitch',
                requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_requested_at (requested_at),
                INDEX idx_song_name (song_name),
                INDEX idx_song_id_queue (song_id, in_queue)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'stored_redeems' => "
            CREATE TABLE IF NOT EXISTS stored_redeems (
                id INT PRIMARY KEY AUTO_INCREMENT,
                reward_id VARCHAR(255) NOT NULL,
                username VARCHAR(255) NOT NULL,
                redeemed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_reward_id (reward_id),
                INDEX idx_username (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // Full channel-point redemption history for dashboard Live activity (not Point Store fulfillment)
        'redeem_history' => "
            CREATE TABLE IF NOT EXISTS redeem_history (
                id INT PRIMARY KEY AUTO_INCREMENT,
                reward_id VARCHAR(255) NOT NULL,
                reward_title VARCHAR(255) DEFAULT NULL,
                username VARCHAR(255) NOT NULL,
                user_id VARCHAR(255) DEFAULT NULL,
                redeemed_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_redeemed_at (redeemed_at),
                INDEX idx_reward_id (reward_id),
                INDEX idx_username (username)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'maker_projects' => "
            CREATE TABLE IF NOT EXISTS maker_projects (
                id INT PRIMARY KEY AUTO_INCREMENT,
                title VARCHAR(255) NOT NULL,
                description TEXT,
                status ENUM('current','finished','upcoming') NOT NULL DEFAULT 'current',
                link_url VARCHAR(500) DEFAULT NULL,
                sort_order INT DEFAULT 0,
                completed_at DATETIME DEFAULT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'maker_project_images' => "
            CREATE TABLE IF NOT EXISTS maker_project_images (
                id INT PRIMARY KEY AUTO_INCREMENT,
                project_id INT NOT NULL,
                media_file VARCHAR(255) NOT NULL,
                caption VARCHAR(255) DEFAULT NULL,
                sort_order INT DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_project (project_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'maker_overlay_settings' => "
            CREATE TABLE IF NOT EXISTS maker_overlay_settings (
                id TINYINT PRIMARY KEY DEFAULT 1,
                display_mode ENUM('current','finished','upcoming') NOT NULL DEFAULT 'current',
                current_project_id INT DEFAULT NULL,
                visible TINYINT(1) NOT NULL DEFAULT 1,
                carousel_seconds INT NOT NULL DEFAULT 6,
                project_rotate_seconds INT NOT NULL DEFAULT 15,
                accent_color VARCHAR(7) DEFAULT '#9146FF',
                text_color VARCHAR(7) DEFAULT '#FFFFFF',
                font_family VARCHAR(50) DEFAULT 'Arial',
                position ENUM('top-left','top-right','bottom-left','bottom-right') NOT NULL DEFAULT 'bottom-right',
                show_title TINYINT(1) NOT NULL DEFAULT 1,
                show_description TINYINT(1) NOT NULL DEFAULT 1,
                show_link TINYINT(1) NOT NULL DEFAULT 1,
                show_featured TINYINT(1) NOT NULL DEFAULT 1,
                show_current TINYINT(1) NOT NULL DEFAULT 0,
                show_finished TINYINT(1) NOT NULL DEFAULT 0,
                show_upcoming TINYINT(1) NOT NULL DEFAULT 0,
                box_layout ENUM('positioned','stacked-left','stacked-right') NOT NULL DEFAULT 'positioned',
                position_featured_x DECIMAL(5,2) NOT NULL DEFAULT 79.00,
                position_featured_y DECIMAL(5,2) NOT NULL DEFAULT 64.00,
                position_current_x DECIMAL(5,2) NOT NULL DEFAULT 2.00,
                position_current_y DECIMAL(5,2) NOT NULL DEFAULT 64.00,
                position_upcoming_x DECIMAL(5,2) NOT NULL DEFAULT 79.00,
                position_upcoming_y DECIMAL(5,2) NOT NULL DEFAULT 3.00,
                position_finished_x DECIMAL(5,2) NOT NULL DEFAULT 2.00,
                position_finished_y DECIMAL(5,2) NOT NULL DEFAULT 3.00,
                preview_canvas VARCHAR(12) NOT NULL DEFAULT '1920x1080',
                image_fit VARCHAR(10) NOT NULL DEFAULT 'blur',
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'media_queue' => "
            CREATE TABLE IF NOT EXISTS media_queue (
                id INT PRIMARY KEY AUTO_INCREMENT,
                video_id VARCHAR(32) NOT NULL,
                title VARCHAR(512) NOT NULL,
                uploader VARCHAR(255) DEFAULT NULL,
                duration_seconds INT NOT NULL DEFAULT 0,
                requested_by VARCHAR(255) NOT NULL,
                requested_by_id VARCHAR(64) NULL,
                requested_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                status ENUM('queued','playing','played') NOT NULL DEFAULT 'queued',
                INDEX idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'media_request_settings' => "
            CREATE TABLE IF NOT EXISTS media_request_settings (
                id TINYINT PRIMARY KEY DEFAULT 1,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                max_song_seconds INT NOT NULL DEFAULT 600,
                max_queue_length INT NOT NULL DEFAULT 20,
                per_viewer_limit INT NOT NULL DEFAULT 2,
                volume INT NOT NULL DEFAULT 30,
                artist_limit_count INT NOT NULL DEFAULT 0,
                artist_limit_period ENUM('stream','week','month') NOT NULL DEFAULT 'stream',
                artist_limit_scope ENUM('all','listed','except_listed') NOT NULL DEFAULT 'all',
                same_song_minutes INT NOT NULL DEFAULT 720,
                per_viewer_stream_limit INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'song_request_stream_counts' => "
            CREATE TABLE IF NOT EXISTS song_request_stream_counts (
                user_id VARCHAR(64) NOT NULL PRIMARY KEY,
                user_name VARCHAR(255) NOT NULL,
                request_count INT NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'media_artist_limits' => "
            CREATE TABLE IF NOT EXISTS media_artist_limits (
                id INT PRIMARY KEY AUTO_INCREMENT,
                artist_name VARCHAR(255) NOT NULL,
                artist_key VARCHAR(255) NOT NULL,
                added_by VARCHAR(255) DEFAULT NULL,
                limit_count INT NULL DEFAULT NULL,
                UNIQUE KEY uniq_artist_key (artist_key)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'media_banlist' => "
            CREATE TABLE IF NOT EXISTS media_banlist (
                id INT PRIMARY KEY AUTO_INCREMENT,
                type ENUM('video_id','keyword') NOT NULL,
                value VARCHAR(255) NOT NULL,
                added_by VARCHAR(255) DEFAULT NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'warnings' => "
            CREATE TABLE IF NOT EXISTS warnings (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(255) DEFAULT NULL,
                user_name VARCHAR(255) NOT NULL,
                warned_by_id VARCHAR(255) DEFAULT NULL,
                warned_by_name VARCHAR(255) NOT NULL,
                reason TEXT NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                INDEX idx_user_name (user_name),
                INDEX idx_user_id (user_id),
                INDEX idx_created_at (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'birthdays' => "
            CREATE TABLE IF NOT EXISTS birthdays (
                id INT PRIMARY KEY AUTO_INCREMENT,
                user_id VARCHAR(255) NOT NULL,
                user_name VARCHAR(255) NOT NULL,
                birth_day TINYINT UNSIGNED NOT NULL,
                birth_month TINYINT UNSIGNED NOT NULL,
                added_by VARCHAR(255) DEFAULT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uniq_user_id (user_id),
                INDEX idx_user_name (user_name),
                INDEX idx_birth_date (birth_month, birth_day)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'pet_settings' => "
            CREATE TABLE IF NOT EXISTS pet_settings (
                id TINYINT PRIMARY KEY DEFAULT 1,
                enabled TINYINT(1) NOT NULL DEFAULT 0,
                pet_name VARCHAR(50) NOT NULL DEFAULT 'Pet',
                idle_animation VARCHAR(50) NOT NULL DEFAULT 'idle',
                position ENUM('top-left','top-right','bottom-left','bottom-right') NOT NULL DEFAULT 'bottom-right',
                scale DECIMAL(3,2) NOT NULL DEFAULT 1.00,
                flip TINYINT(1) NOT NULL DEFAULT 0,
                show_stats TINYINT(1) NOT NULL DEFAULT 1,
                visible_stats VARCHAR(100) NOT NULL DEFAULT 'happiness,hunger,energy',
                bubble_enabled TINYINT(1) NOT NULL DEFAULT 1,
                sound_enabled TINYINT(1) NOT NULL DEFAULT 0,
                decay_happiness DECIMAL(5,2) NOT NULL DEFAULT 2.00,
                decay_hunger DECIMAL(5,2) NOT NULL DEFAULT 3.00,
                decay_energy DECIMAL(5,2) NOT NULL DEFAULT 1.00,
                start_happiness TINYINT UNSIGNED NOT NULL DEFAULT 80,
                start_hunger TINYINT UNSIGNED NOT NULL DEFAULT 80,
                start_energy TINYINT UNSIGNED NOT NULL DEFAULT 80,
                alert_enabled TINYINT(1) NOT NULL DEFAULT 0,
                alert_threshold TINYINT UNSIGNED NOT NULL DEFAULT 10,
                alert_cooldown_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 30,
                alert_msg_energy TEXT NULL,
                alert_msg_hunger TEXT NULL,
                alert_msg_happiness TEXT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'pet_animations' => "
            CREATE TABLE IF NOT EXISTS pet_animations (
                id INT PRIMARY KEY AUTO_INCREMENT,
                name VARCHAR(50) NOT NULL,
                sprite_file VARCHAR(255) NOT NULL,
                frame_width INT NOT NULL,
                frame_height INT NOT NULL,
                frame_count INT NOT NULL DEFAULT 1,
                fps INT NOT NULL DEFAULT 12,
                `loop` TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                UNIQUE KEY uk_name (name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'pet_triggers' => "
            CREATE TABLE IF NOT EXISTS pet_triggers (
                id INT PRIMARY KEY AUTO_INCREMENT,
                trigger_type ENUM('chat_keyword','command','redemption','event','interaction') NOT NULL,
                trigger_value VARCHAR(100) NOT NULL,
                animation VARCHAR(50) NOT NULL,
                bubble_text VARCHAR(255) NULL,
                effect_happiness INT NOT NULL DEFAULT 0,
                effect_hunger INT NOT NULL DEFAULT 0,
                effect_energy INT NOT NULL DEFAULT 0,
                xp INT NOT NULL DEFAULT 0,
                cooldown_seconds INT NOT NULL DEFAULT 5,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                INDEX idx_trigger (trigger_type, trigger_value)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'pet_state' => "
            CREATE TABLE IF NOT EXISTS pet_state (
                id TINYINT PRIMARY KEY DEFAULT 1,
                happiness TINYINT UNSIGNED NOT NULL DEFAULT 80,
                hunger TINYINT UNSIGNED NOT NULL DEFAULT 80,
                energy TINYINT UNSIGNED NOT NULL DEFAULT 80,
                level INT NOT NULL DEFAULT 1,
                xp INT NOT NULL DEFAULT 0,
                last_interaction_at TIMESTAMP NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'pet_schedules' => "
            CREATE TABLE IF NOT EXISTS pet_schedules (
                id INT PRIMARY KEY AUTO_INCREMENT,
                message VARCHAR(56) NOT NULL,
                animation VARCHAR(50) NOT NULL DEFAULT 'happy',
                interval_minutes INT NOT NULL DEFAULT 15,
                enabled TINYINT(1) NOT NULL DEFAULT 1,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tracked_games' => "
            CREATE TABLE IF NOT EXISTS tracked_games (
                id INT PRIMARY KEY AUTO_INCREMENT,
                twitch_game_id VARCHAR(32) DEFAULT NULL,
                title VARCHAR(255) NOT NULL,
                box_art_url VARCHAR(512) DEFAULT NULL,
                status ENUM('playing','on_hold','finished','dropped') NOT NULL DEFAULT 'playing',
                completion_100 TINYINT(1) NOT NULL DEFAULT 0,
                extra_seconds INT NOT NULL DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_tracked_games_twitch_id (twitch_game_id),
                INDEX idx_tracked_games_status (status),
                INDEX idx_tracked_games_title (title)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tracked_game_sessions' => "
            CREATE TABLE IF NOT EXISTS tracked_game_sessions (
                id INT PRIMARY KEY AUTO_INCREMENT,
                game_id INT NOT NULL,
                started_at DATETIME NOT NULL,
                ended_at DATETIME DEFAULT NULL,
                duration_seconds INT NOT NULL DEFAULT 0,
                twitch_game_id VARCHAR(32) DEFAULT NULL,
                INDEX idx_tracked_sessions_game (game_id),
                INDEX idx_tracked_sessions_open (ended_at),
                CONSTRAINT fk_tracked_sessions_game FOREIGN KEY (game_id) REFERENCES tracked_games(id) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tracked_game_denylist' => "
            CREATE TABLE IF NOT EXISTS tracked_game_denylist (
                id INT PRIMARY KEY AUTO_INCREMENT,
                twitch_game_id VARCHAR(32) DEFAULT NULL,
                title VARCHAR(255) NOT NULL,
                UNIQUE KEY uq_tracked_denylist_twitch_id (twitch_game_id),
                UNIQUE KEY uq_tracked_denylist_title (title)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'tracked_game_settings' => "
            CREATE TABLE IF NOT EXISTS tracked_game_settings (
                id TINYINT PRIMARY KEY DEFAULT 1,
                denylist_seeded TINYINT(1) NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'rerun_notices' => "
            CREATE TABLE IF NOT EXISTS rerun_notices (
                rerun_id INT NOT NULL,
                user_id VARCHAR(255) NOT NULL,
                user_name VARCHAR(255) DEFAULT NULL,
                notified_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (rerun_id, user_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'note_folders' => "
            CREATE TABLE IF NOT EXISTS note_folders (
                id INT(11) NOT NULL AUTO_INCREMENT,
                name VARCHAR(100) NOT NULL,
                color VARCHAR(20) DEFAULT NULL,
                sort_order INT(11) NOT NULL DEFAULT 0,
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'notes' => "
            CREATE TABLE IF NOT EXISTS notes (
                id INT(11) NOT NULL AUTO_INCREMENT,
                folder_id INT(11) DEFAULT NULL,
                title VARCHAR(160) NOT NULL,
                content MEDIUMTEXT NOT NULL,
                tags VARCHAR(500) NOT NULL DEFAULT '',
                color VARCHAR(20) DEFAULT NULL,
                visibility VARCHAR(16) NOT NULL DEFAULT 'private',
                pinned TINYINT(1) NOT NULL DEFAULT 0,
                archived TINYINT(1) NOT NULL DEFAULT 0,
                show_on_overlay TINYINT(1) NOT NULL DEFAULT 0,
                author_name VARCHAR(100) NOT NULL DEFAULT '',
                author_source VARCHAR(32) NOT NULL DEFAULT 'dashboard',
                created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                INDEX idx_notes_active (archived, pinned, updated_at),
                INDEX idx_notes_folder (folder_id),
                INDEX idx_notes_visibility (visibility, archived),
                INDEX idx_notes_overlay (show_on_overlay, archived)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        'notes_obs_settings' => "
            CREATE TABLE IF NOT EXISTS notes_obs_settings (
                id TINYINT(1) NOT NULL DEFAULT 1,
                font VARCHAR(50) NOT NULL DEFAULT 'Arial',
                font_size INT(11) NOT NULL DEFAULT 18,
                text_color VARCHAR(20) NOT NULL DEFAULT '#ffffff',
                bg_color VARCHAR(20) NOT NULL DEFAULT '#111827',
                bg_opacity TINYINT(3) NOT NULL DEFAULT 80,
                accent_color VARCHAR(20) NOT NULL DEFAULT '#6366f1',
                max_width INT(11) NOT NULL DEFAULT 480,
                shadow TINYINT(1) NOT NULL DEFAULT 1,
                bold TINYINT(1) NOT NULL DEFAULT 0,
                show_title TINYINT(1) NOT NULL DEFAULT 1,
                show_tags TINYINT(1) NOT NULL DEFAULT 0,
                cycle_seconds INT(11) NOT NULL DEFAULT 0,
                PRIMARY KEY (id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    ];
    // Build $columns mapping from the CREATE TABLE statements in $tables to keep definitions in sync automatically
    $columns = [];
    foreach ($tables as $tbl => $create_sql) {
        $columns[$tbl] = [];
        // Extract the column-definition block between the first opening parenthesis and the matching closing one
        $start = strpos($create_sql, '(');
        $end = strrpos($create_sql, ')');
        if ($start === false || $end === false || $end <= $start) {
            continue;
        }
        $inner = substr($create_sql, $start + 1, $end - $start - 1);
        // Split into lines by commas, but keep it simple: split on comma-newline which matches how statements are formatted here
        $parts = preg_split('/,\s*\n/', $inner);
        foreach ($parts as $part) {
            $line = trim($part);
            if ($line === '') continue;
            // Ignore constraints and index definitions
            if (preg_match('/^(PRIMARY|UNIQUE|KEY|INDEX|CONSTRAINT|FOREIGN|CHECK)\b/i', $line)) continue;
            // Match column name and definition
            if (preg_match('/^(`?)([A-Za-z0-9_]+)\1\s+(.*)$/s', $line, $m)) {
                $col = $m[2];
                $def = trim(preg_replace('/\s+$/', '', $m[3]));
                // Normalize whitespace in definition
                $def = preg_replace('/\s+/', ' ', $def);
                $columns[$tbl][$col] = $def;
            }
        }
    }
    // Execute each table creation and validation
    foreach ($tables as $table_name => $sql) {
        // Check if the table exists
        $tableExists = $usrDBconn->query("SHOW TABLES LIKE '$table_name'")->num_rows > 0;
        // Create the table if it doesn't exist
        if (!$tableExists) {
            usr_schema_log('Table $table_name does not exist, creating it...');
            if ($usrDBconn->query($sql) === TRUE) {
                usr_schema_log('Table $table_name created successfully.');
            } else {
                usr_schema_log('Error creating table $table_name: ' . $usrDBconn->error, 'error');
                continue;
            }
        }
        // Check for columns that need to be added
        if (isset($columns[$table_name])) {
            // Add missing columns
            foreach ($columns[$table_name] as $column_name => $column_definition) {
                $result = $usrDBconn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = '$dbname' AND TABLE_NAME = '$table_name' AND COLUMN_NAME = '$column_name'");
                if (!$result) {
                    usr_schema_log('Error checking column existence in table $table_name: ' . $usrDBconn->error, 'error');
                    continue;
                }
                if ($result->num_rows == 0) {
                    // Column doesn't exist, log and alter table to add it
                    $alter_sql = "ALTER TABLE `$table_name` ADD `$column_name` $column_definition";
                    usr_schema_log('Column $column_name does not exist, adding it to table $table_name...');
                    if ($usrDBconn->query($alter_sql) === TRUE) {
                        usr_schema_log('Column $column_name added to $table_name successfully.');
                    } else {
                        usr_schema_log('Error adding column $column_name to table $table_name: ' . $usrDBconn->error, 'error');
                    }
                }
            }
            // Prune extra columns that aren't in the expected columns list (safe checks applied)
            $existingColsRes = $usrDBconn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = '$dbname' AND TABLE_NAME = '$table_name'");
            if ($existingColsRes) {
                $existingCols = [];
                while ($row = $existingColsRes->fetch_assoc()) {
                    $existingCols[] = $row['COLUMN_NAME'];
                }
                $expectedCols = array_keys($columns[$table_name]);
                $extraCols = array_diff($existingCols, $expectedCols);
                foreach ($extraCols as $extraCol) {
                    // Safety checks: do not drop primary key columns
                    $pkCheck = $usrDBconn->query("SHOW INDEX FROM `$table_name` WHERE Key_name = 'PRIMARY' AND Column_name = '$extraCol'");
                    if ($pkCheck && $pkCheck->num_rows > 0) {
                        usr_schema_log('Skipping drop of primary key column $extraCol on $table_name');
                        continue;
                    }
                    // Don't drop columns that participate in foreign key constraints
                    $fkCheck = $usrDBconn->query("SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.KEY_COLUMN_USAGE WHERE TABLE_SCHEMA = '$dbname' AND TABLE_NAME = '$table_name' AND COLUMN_NAME = '$extraCol' AND REFERENCED_TABLE_NAME IS NOT NULL");
                    if ($fkCheck && $fkCheck->num_rows > 0) {
                        usr_schema_log('Skipping drop of FK column $extraCol on $table_name');
                        continue;
                    }
                    // Prevent accidental removal of core audit columns if they exist in multiple places (id handled above)
                    $safe_to_drop = true;
                    $reserved = ['created_at','updated_at','timestamp','source'];
                    if (in_array($extraCol, $reserved)) {
                        usr_schema_log('Skipping drop of reserved column $extraCol on $table_name');
                        $safe_to_drop = false;
                    }
                    if (!$safe_to_drop) continue;
                    // Attempt to drop the column
                    $drop_sql = "ALTER TABLE `$table_name` DROP COLUMN `$extraCol`";
                    usr_schema_log('Extra column $extraCol found on $table_name, attempting to drop it...');
                    if ($usrDBconn->query($drop_sql) === TRUE) {
                        usr_schema_log('Dropped extra column $extraCol from $table_name successfully.');
                    } else {
                        usr_schema_log('Error dropping column $extraCol from table $table_name: ' . $usrDBconn->error, 'error');
                        // continue without failing entire migration
                    }
                }
            } else {
                usr_schema_log('Error fetching existing columns for table $table_name: ' . $usrDBconn->error, 'error');
            }
        }
    }
    // Prune tables that are no longer part of the managed schema
    $managed_tables = array_keys($tables);
    $existing_tables_result = $usrDBconn->query("SHOW TABLES");
    if ($existing_tables_result) {
        while ($table_row = $existing_tables_result->fetch_array(MYSQLI_NUM)) {
            $existing_table_name = $table_row[0];
            if (!in_array($existing_table_name, $managed_tables, true)) {
                if ($usrDBconn->query("DROP TABLE IF EXISTS `$existing_table_name`") === TRUE) {
                    usr_schema_log('Unmanaged table $existing_table_name removed.');
                } else {
                    usr_schema_log('Error removing unmanaged table $existing_table_name: ' . $usrDBconn->error, 'error');
                }
            }
        }
    } else {
        usr_schema_log('Error listing existing tables for schema pruning: ' . $usrDBconn->error, 'error');
    }
    // Special handling for chat_history table - remove primary key if it exists
    $checkPrimaryKey = $usrDBconn->query("SHOW INDEX FROM chat_history WHERE Key_name = 'PRIMARY'");
    if ($checkPrimaryKey && $checkPrimaryKey->num_rows > 0) {
        usr_schema_log('Primary key found on chat_history table, removing it...');
        if ($usrDBconn->query("ALTER TABLE chat_history DROP PRIMARY KEY") === TRUE) {
            usr_schema_log('Primary key removed from chat_history table successfully.');
        } else {
            usr_schema_log('Error removing primary key from chat_history table: ' . $usrDBconn->error, 'error');
        }
    }
    // Migration: add media_migrated column to profile if missing
    $col_check = $usrDBconn->query("SHOW COLUMNS FROM profile LIKE 'media_migrated'");
    if ($col_check && $col_check->num_rows == 0) {
        $usrDBconn->query("ALTER TABLE profile ADD COLUMN media_migrated TINYINT(1) DEFAULT 1");
        usr_schema_log('Added media_migrated column to profile table.');
    }
    // Special handling for profile table - remove deprecated discord columns
    $deprecated_columns = ['discord_alert', 'discord_mod', 'discord_alert_online'];
    foreach ($deprecated_columns as $column) {
        $result = $usrDBconn->query("SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = '$dbname' AND TABLE_NAME = 'profile' AND COLUMN_NAME = '$column'");
        if ($result && $result->num_rows > 0) {
            usr_schema_log('Deprecated column $column found in profile table, removing it...');
            if ($usrDBconn->query("ALTER TABLE profile DROP COLUMN `$column`") === TRUE) {
                usr_schema_log('Column $column removed from profile table successfully.');
            } else {
                usr_schema_log('Error removing column $column from profile table: ' . $usrDBconn->error, 'error');
            }
        }
    }
    // Function to log messages asynchronously
    function async_log($message)
    {
        usr_schema_log($message);
    }
    // Ensure 'Default' category exists
    if ($usrDBconn->query("INSERT INTO categories (category) SELECT 'Default' WHERE NOT EXISTS (SELECT 1 FROM categories WHERE category = 'Default')") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default category ensured.');
    }
    // Seed tracked-game denylist once (Just Chatting and other non-games). Users may delete any row; we never re-seed.
    $usrDBconn->query("INSERT INTO tracked_game_settings (id, denylist_seeded) VALUES (1, 0) ON DUPLICATE KEY UPDATE id = id");
    $tgSeedRes = $usrDBconn->query("SELECT denylist_seeded FROM tracked_game_settings WHERE id = 1");
    $tgSeedRow = $tgSeedRes ? $tgSeedRes->fetch_assoc() : null;
    if ($tgSeedRow && (int)$tgSeedRow['denylist_seeded'] === 0) {
        $tgDefaults = [
            ['509658', 'Just Chatting'],
            [null, 'IRL'],
            ['26936', 'Music'],
            ['509660', 'Art'],
            ['417752', 'Talk Shows & Podcasts'],
            ['116747788', 'Pools, Hot Tubs, and Beaches'],
            ['518203', 'Sports'],
            ['509659', 'ASMR'],
            ['509663', 'Special Events'],
            ['509667', 'Food & Drink'],
            ['509672', 'Travel & Outdoors'],
            ['515214', 'Politics'],
            ['509671', 'Always On'],
            ['509669', 'Beauty & Body Art'],
        ];
        $tgInsId = $usrDBconn->prepare("INSERT IGNORE INTO tracked_game_denylist (twitch_game_id, title) VALUES (?, ?)");
        $tgInsName = $usrDBconn->prepare("INSERT IGNORE INTO tracked_game_denylist (twitch_game_id, title) VALUES (NULL, ?)");
        if ($tgInsId && $tgInsName) {
            foreach ($tgDefaults as $tgRow) {
                $tgId = $tgRow[0];
                $tgTitle = $tgRow[1];
                if ($tgId === null || $tgId === '') {
                    $tgInsName->bind_param('s', $tgTitle);
                    $tgInsName->execute();
                } else {
                    $tgInsId->bind_param('ss', $tgId, $tgTitle);
                    $tgInsId->execute();
                }
            }
        }
        if ($tgInsId) { $tgInsId->close(); }
        if ($tgInsName) { $tgInsName->close(); }
        if ($usrDBconn->query("UPDATE tracked_game_settings SET denylist_seeded = 1 WHERE id = 1") === TRUE) {
            async_log('Default tracked-game denylist seeded.');
        }
    }
    // Ensure default options for showobs exist
    if ($usrDBconn->query("INSERT INTO showobs (font, color, list, shadow, bold, font_size, show_completed) SELECT 'Arial', 'Black', 'Bullet', 0, 0, 22, 1 WHERE NOT EXISTS (SELECT 1 FROM showobs)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default showobs options ensured.');
    }
    // Ensure default options for bot_settings exist
    if ($usrDBconn->query("INSERT INTO bot_settings (point_name, point_amount_chat, point_amount_follower, point_amount_subscriber, point_amount_cheer, point_amount_raid, subscriber_multiplier, excluded_users) SELECT 'Points', '10', '300', '500', '350', '50', '2', CONCAT('botofthespecter,', '$dbname') WHERE NOT EXISTS (SELECT 1 FROM bot_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default bot_settings options ensured.');
    }
    // Ensure default options for point_store_settings exist
    if ($usrDBconn->query("INSERT INTO point_store_settings (id, enabled, paused, stream_online_only, global_cooldown_seconds) SELECT 1, 0, 0, 0, 0 WHERE NOT EXISTS (SELECT 1 FROM point_store_settings WHERE id = 1)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default point_store_settings options ensured.');
    }
    // Ensure default options for subathon_settings exist
    if ($usrDBconn->query("INSERT INTO subathon_settings (starting_minutes, cheer_add, sub_add_1, sub_add_2, sub_add_3) SELECT 60, 5, 10, 20, 30 WHERE NOT EXISTS (SELECT 1 FROM subathon_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default subathon_settings options ensured.');
    }
    // Ensure default options for chat protection
    if ($usrDBconn->query("INSERT INTO protection (url_blocking, term_blocking, block_first_message_commands, block_first_message_command_mode, block_first_message_selected_commands) SELECT 'False', 'False', 'False', 'all', '[]' WHERE NOT EXISTS (SELECT 1 FROM protection)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default protection options ensured.');
    }
    if ($usrDBconn->query("UPDATE protection SET block_first_message_command_mode = 'all' WHERE block_first_message_command_mode IS NULL OR block_first_message_command_mode = ''") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default protection command mode ensured.');
    }
    if ($usrDBconn->query("UPDATE protection SET block_first_message_selected_commands = '[]' WHERE block_first_message_selected_commands IS NULL OR block_first_message_selected_commands = ''") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default protection selected commands ensured.');
    }
    // Ensure default options for joke command
    $jokeBlacklist = '["nsfw", "religious", "political", "racist", "sexist"]';
    $jokeInsertQuery = "INSERT INTO joke_settings (id, blacklist) SELECT 1, '$jokeBlacklist' WHERE NOT EXISTS (SELECT 1 FROM joke_settings LIMIT 1);";
    if ($usrDBconn->query($jokeInsertQuery) === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default joke_settings options ensured.');
    }
    // Ensure default options for watch_time
    if ($usrDBconn->query("INSERT INTO watch_time_excluded_users (excluded_users) SELECT CONCAT('botofthespecter,', '$dbname') WHERE NOT EXISTS (SELECT 1 FROM watch_time_excluded_users)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default watch_time_excluded_users options ensured.');
    }
    // Ensure default status for stream status is False
    if ($usrDBconn->query("INSERT INTO stream_status (status) SELECT 'False' WHERE NOT EXISTS (SELECT 1 FROM stream_status)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default stream_status options ensured.');
    }
    // Ensure default groups exist
    $group_names = ["MOD", "VIP", "Subscriber T1", "Subscriber T2", "Subscriber T3", "Normal"];
    foreach ($group_names as $group_name) {
        if ($usrDBconn->query("INSERT INTO `groups` (name) SELECT '$group_name' WHERE NOT EXISTS (SELECT 1 FROM `groups` WHERE name = '$group_name')") === TRUE && $usrDBconn->affected_rows > 0) {
            async_log("Default group $group_name ensured.");
        }
    }
    if ($usrDBconn->query("INSERT INTO ad_notice_settings (ad_start_message, ad_end_message, ad_upcoming_message, ad_snoozed_message, ad_1min_message, enable_ad_notice, enable_upcoming_ad_message, enable_1min_ad_message, enable_start_ad_message, enable_end_ad_message, enable_snoozed_ad_message, enable_ai_ad_breaks, enable_raid_ad_snooze, raid_ad_snooze_window_minutes, enable_raid_ad_snooze_message, raid_ad_snooze_message) SELECT 'Ads are running for (duration). We''ll be right back after these ads.', 'Thanks for sticking with us through the ads! Welcome back, everyone!', 'Ads will be starting in (minutes).', 'Ads have been snoozed.', 'Ads are starting in 1 minute!', 1, 1, 0, 1, 1, 1, 0, 1, 10, 1, 'Snoozed the next ad for the raid from (user).' WHERE NOT EXISTS (SELECT 1 FROM ad_notice_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default ad_notice_settings options ensured.');
    }
    // Ensure default row for Tanggle puzzle stats exists
    if ($usrDBconn->query("INSERT INTO tanggle_puzzle_stats (id, completed_count) SELECT 1, 0 WHERE NOT EXISTS (SELECT 1 FROM tanggle_puzzle_stats WHERE id = 1)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default tanggle_puzzle_stats row ensured.');
    }
    // Ensure default options for automated shoutout settings
    if ($usrDBconn->query("INSERT INTO automated_shoutout_settings (cooldown_minutes) SELECT 60 WHERE NOT EXISTS (SELECT 1 FROM automated_shoutout_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default automated_shoutout_settings options ensured.');
    }
    // Ensure default options for working_study_overlay_settings
    if ($usrDBconn->query("INSERT INTO working_study_overlay_settings (focus_minutes, micro_break_minutes, recharge_break_minutes, reward_enabled, reward_points_per_task, auto_cycle_enabled) SELECT 60, 5, 30, 0, 10, 0 WHERE NOT EXISTS (SELECT 1 FROM working_study_overlay_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default working_study_overlay_settings options ensured.');
    }
    // Ensure default options for task_settings exist
    if ($usrDBconn->query("INSERT INTO task_settings (require_approval, default_reward_points, allow_user_tasks, task_visible_overlay) SELECT 0, 50, 1, 1 WHERE NOT EXISTS (SELECT 1 FROM task_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default task_settings options ensured.');
    }
    // Migration: search/filter indexes on high-traffic tables (columns auto-migrate, indexes do not)
    $search_indexes = [
        ['chat_history', 'idx_timestamp', 'timestamp'],
        ['seen_users', 'idx_username', 'username'],
        ['seen_users', 'idx_first_seen', 'first_seen'],
        ['bot_points', 'idx_user_name', 'user_name'],
        ['followers_data', 'idx_user_id', 'user_id'],
        ['followers_data', 'idx_followed_at', 'followed_at'],
        ['watch_time', 'idx_total_watch_time_live', 'total_watch_time_live'],
        ['watch_time', 'idx_username', 'username'],
    ];
    foreach ($search_indexes as [$idx_table, $idx_name, $idx_column]) {
        if ($usrDBconn->query("SHOW TABLES LIKE '$idx_table'")->num_rows === 0) continue;
        $check_idx = $usrDBconn->query("SHOW INDEX FROM `$idx_table` WHERE Key_name = '$idx_name'");
        if ($check_idx !== false && $check_idx->num_rows == 0) {
            // Older databases still have some of these columns as TEXT, which MySQL can only index with a prefix length
            $idx_part = "`$idx_column`";
            $col_info = $usrDBconn->query("SHOW COLUMNS FROM `$idx_table` LIKE '$idx_column'");
            $col_row = $col_info ? $col_info->fetch_assoc() : null;
            if ($col_row && preg_match('/text|blob/i', (string) $col_row['Type'])) {
                $idx_part = "`$idx_column`(191)";
            }
            try {
                if ($usrDBconn->query("ALTER TABLE `$idx_table` ADD INDEX `$idx_name` ($idx_part)") === TRUE) {
                    async_log("$idx_table: added $idx_name index.");
                } else {
                    usr_schema_log("Error adding $idx_name index to $idx_table: " . $usrDBconn->error, 'error');
                }
            } catch (mysqli_sql_exception $e) {
                // One index failing must not stop the rest of the schema check
                usr_schema_log("Error adding $idx_name index to $idx_table: " . $e->getMessage(), 'error');
            }
        }
    }
    // Migration: user_tasks - add idx_backlog index for the Phase 2 backlog model (columns auto-migrate, indexes do not)
    $user_tasks_exists = $usrDBconn->query("SHOW TABLES LIKE 'user_tasks'")->num_rows > 0;
    if ($user_tasks_exists) {
        $check_backlog_idx = $usrDBconn->query("SHOW INDEX FROM user_tasks WHERE Key_name = 'idx_backlog'");
        if ($check_backlog_idx !== false && $check_backlog_idx->num_rows == 0) {
            if ($usrDBconn->query("ALTER TABLE user_tasks ADD INDEX idx_backlog (user_id, backlog_position)") === TRUE) {
                async_log('user_tasks: added idx_backlog index for backlog model.');
            } else {
                async_log('Error adding idx_backlog index to user_tasks: ' . $usrDBconn->error);
            }
        }
        // Migration: user_tasks - add idx_user_project index for the Phase 4 project scoping (columns auto-migrate, indexes do not)
        $check_project_idx = $usrDBconn->query("SHOW INDEX FROM user_tasks WHERE Key_name = 'idx_user_project'");
        if ($check_project_idx !== false && $check_project_idx->num_rows == 0) {
            if ($usrDBconn->query("ALTER TABLE user_tasks ADD INDEX idx_user_project (user_id, project)") === TRUE) {
                async_log('user_tasks: added idx_user_project index for project scoping.');
            } else {
                async_log('Error adding idx_user_project index to user_tasks: ' . $usrDBconn->error);
            }
        }
    }
    // Migration: streamer_tasks - backfill NULL backlog_position values with id
    $streamer_tasks_exists = $usrDBconn->query("SHOW TABLES LIKE 'streamer_tasks'")->num_rows > 0;
    if ($streamer_tasks_exists) {
        $usrDBconn->query("UPDATE streamer_tasks SET backlog_position = id WHERE backlog_position IS NULL");
    }
    // Migration: streamer_tasks - ensure 'pending' is included in the status ENUM (added after initial table creation)
    if ($streamer_tasks_exists) {
        $stStatusCol = $usrDBconn->query("SHOW COLUMNS FROM streamer_tasks LIKE 'status'");
        if ($stStatusCol && $stStatusCol->num_rows > 0) {
            $stStatusRow = $stStatusCol->fetch_assoc();
            if (strpos($stStatusRow['Type'], "'pending'") === false) {
                if ($usrDBconn->query("ALTER TABLE streamer_tasks MODIFY COLUMN status ENUM('pending','active','completed','rejected','hidden') DEFAULT 'active'") === TRUE) {
                    async_log('streamer_tasks: added pending to status ENUM.');
                } else {
                    async_log('Error altering streamer_tasks status ENUM: ' . $usrDBconn->error);
                }
            }
        }
    }
    // Migration: lurk_times.start_time must be DATETIME so MySQL and the bot agree on the type
    $lurk_times_exists = $usrDBconn->query("SHOW TABLES LIKE 'lurk_times'")->num_rows > 0;
    if ($lurk_times_exists) {
        $lurkStartCol = $usrDBconn->query("SHOW COLUMNS FROM lurk_times LIKE 'start_time'");
        if ($lurkStartCol && $lurkStartCol->num_rows > 0) {
            $lurkStartRow = $lurkStartCol->fetch_assoc();
            $lurkStartType = strtolower((string) ($lurkStartRow['Type'] ?? ''));
            if (strpos($lurkStartType, 'datetime') === false && strpos($lurkStartType, 'timestamp') === false) {
                $usrDBconn->query("DELETE FROM lurk_times WHERE STR_TO_DATE(REPLACE(LEFT(TRIM(CAST(start_time AS CHAR)), 19), 'T', ' '), '%Y-%m-%d %H:%i:%s') IS NULL");
                if ($usrDBconn->query("ALTER TABLE lurk_times MODIFY COLUMN start_time DATETIME NOT NULL") === TRUE) {
                    async_log('lurk_times: converted start_time to DATETIME.');
                } else {
                    async_log('Error converting lurk_times.start_time to DATETIME: ' . $usrDBconn->error);
                }
            }
        }
    }
    // Migration: add task_type to streamer_tasks if not exists
    if ($streamer_tasks_exists) {
        $stTypeCol = $usrDBconn->query("SHOW COLUMNS FROM streamer_tasks LIKE 'task_type'");
        if ($stTypeCol && $stTypeCol->num_rows === 0) {
            if ($usrDBconn->query("ALTER TABLE streamer_tasks ADD task_type ENUM('task','timer') DEFAULT 'task'") === TRUE) {
                async_log('streamer_tasks: added task_type column.');
            } else {
                async_log('Error adding task_type column to streamer_tasks: ' . $usrDBconn->error);
            }
        }
    }
    // Migration: add task_type to user_tasks if not exists
    $user_tasks_exists = $usrDBconn->query("SHOW TABLES LIKE 'user_tasks'")->num_rows > 0;
    if ($user_tasks_exists) {
        $utTypeCol = $usrDBconn->query("SHOW COLUMNS FROM user_tasks LIKE 'task_type'");
        if ($utTypeCol && $utTypeCol->num_rows === 0) {
            if ($usrDBconn->query("ALTER TABLE user_tasks ADD task_type ENUM('task','timer') DEFAULT 'task'") === TRUE) {
                async_log('user_tasks: added task_type column.');
            } else {
                async_log('Error adding task_type column to user_tasks: ' . $usrDBconn->error);
            }
        }
    }
    // Migration: rename user_pomos → user_timers (covers general + focus/break timers)
    $user_pomos_exists = $usrDBconn->query("SHOW TABLES LIKE 'user_pomos'")->num_rows > 0;
    $user_timers_exists = $usrDBconn->query("SHOW TABLES LIKE 'user_timers'")->num_rows > 0;
    if ($user_pomos_exists && !$user_timers_exists) {
        if ($usrDBconn->query("RENAME TABLE user_pomos TO user_timers") === TRUE) {
            async_log('Renamed user_pomos to user_timers.');
            $user_timers_exists = true;
        } else {
            async_log('Error renaming user_pomos to user_timers: ' . $usrDBconn->error);
        }
    }
    // Migration: add task_id to user_timers if not exists
    if ($user_timers_exists || $usrDBconn->query("SHOW TABLES LIKE 'user_timers'")->num_rows > 0) {
        $upTaskIdCol = $usrDBconn->query("SHOW COLUMNS FROM user_timers LIKE 'task_id'");
        if ($upTaskIdCol && $upTaskIdCol->num_rows === 0) {
            if ($usrDBconn->query("ALTER TABLE user_timers ADD task_id INT DEFAULT NULL AFTER status") === TRUE) {
                async_log('user_timers: added task_id column.');
            } else {
                async_log('Error adding task_id column to user_timers: ' . $usrDBconn->error);
            }
        }
    }
    // Ensure default options for credits_overlay_settings exist
    if ($usrDBconn->query("INSERT INTO credits_overlay_settings (scroll_speed, text_color, font_family, looping) SELECT 50, '#FFFFFF', 'Arial', 1 WHERE NOT EXISTS (SELECT 1 FROM credits_overlay_settings)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default credits_overlay_settings options ensured.');
    }
    // Ensure default row for closed_captions_settings exists
    if ($usrDBconn->query("INSERT INTO closed_captions_settings (id, enabled, language, font_size, text_color, background_style, position, max_lines, fade_seconds, profanity_filter, action_tags_enabled, target_language) SELECT 1, 1, 'en-US', 32, '#FFFFFF', 'box', 'bottom', 2, 5, 0, 0, '' WHERE NOT EXISTS (SELECT 1 FROM closed_captions_settings WHERE id = 1)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default closed_captions_settings row ensured.');
    }
    if ($usrDBconn->query("INSERT INTO avatar_settings (id, enabled) SELECT 1, 0 WHERE NOT EXISTS (SELECT 1 FROM avatar_settings WHERE id = 1)") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default avatar_settings row ensured.');
    }
    $avBlinkCol = $usrDBconn->query("SHOW COLUMNS FROM avatar_settings LIKE 'closed_blink_image'");
    if ($avBlinkCol && $avBlinkCol->num_rows === 0) {
        if ($usrDBconn->query("ALTER TABLE avatar_settings ADD closed_blink_image VARCHAR(255) DEFAULT NULL AFTER open_image") === TRUE) {
            async_log('Added closed_blink_image column to avatar_settings.');
        }
    }
    $avTalkBlinkCol = $usrDBconn->query("SHOW COLUMNS FROM avatar_settings LIKE 'open_blink_image'");
    if ($avTalkBlinkCol && $avTalkBlinkCol->num_rows === 0) {
        if ($usrDBconn->query("ALTER TABLE avatar_settings ADD open_blink_image VARCHAR(255) DEFAULT NULL AFTER closed_blink_image") === TRUE) {
            async_log('Added open_blink_image column to avatar_settings.');
        }
    }
    $avWeatherCol = $usrDBconn->query("SHOW COLUMNS FROM avatar_settings LIKE 'weather'");
    if ($avWeatherCol && $avWeatherCol->num_rows === 0) {
        if ($usrDBconn->query("ALTER TABLE avatar_settings ADD weather VARCHAR(16) NOT NULL DEFAULT 'off'") === TRUE) {
            async_log('Added weather column to avatar_settings.');
        }
    }
    $avWeatherIntCol = $usrDBconn->query("SHOW COLUMNS FROM avatar_settings LIKE 'weather_intensity'");
    if ($avWeatherIntCol && $avWeatherIntCol->num_rows === 0) {
        if ($usrDBconn->query("ALTER TABLE avatar_settings ADD weather_intensity TINYINT UNSIGNED NOT NULL DEFAULT 5") === TRUE) {
            async_log('Added weather_intensity column to avatar_settings.');
        }
    }
    // Ensure default options for streamer_preferences exist
    if (
        $usrDBconn->query("INSERT INTO streamer_preferences (send_welcome_messages, default_welcome_message, new_default_welcome_message, default_vip_welcome_message, new_default_vip_welcome_message, default_mod_welcome_message, new_default_mod_welcome_message, music_source) 
    SELECT 1, 'Welcome back, (user)! It''s great to see you again!', '(user) is new to the community, let''s give them a warm welcome!', 'ATTENTION! A very important person has entered the chat, welcome back (user)', 'ATTENTION! A very important person has entered the chat, welcome (user)', 'MOD ON DUTY! Welcome back (user), the power of the sword has increased!', 'MOD ON DUTY! Welcome in (user), the power of the sword has increased!', 'system' 
    WHERE NOT EXISTS (SELECT 1 FROM streamer_preferences)") === TRUE && $usrDBconn->affected_rows > 0
    ) {
        async_log('Default streamer_preferences options ensured.');
    }
    // Migration and maintenance for ad_snoozed_message column
    $check_column_query = "SHOW COLUMNS FROM ad_notice_settings LIKE 'ad_snoozed_message'";
    $column_exists = $usrDBconn->query($check_column_query);
    if ($column_exists->num_rows == 0) {
        $add_column_sql = "ALTER TABLE ad_notice_settings ADD ad_snoozed_message VARCHAR(500) DEFAULT 'Ads have been snoozed.' AFTER ad_upcoming_message";
        if ($usrDBconn->query($add_column_sql) === TRUE) {
            async_log('Successfully added ad_snoozed_message column to ad_notice_settings table.');
        } else {
            async_log('Error adding ad_snoozed_message column: ' . $usrDBconn->error);
        }
    }
    // Always ensure the ad_snoozed_message has a proper value (for both new and existing installations)
    $update_sql = "UPDATE ad_notice_settings SET ad_snoozed_message = 'Ads have been snoozed.' WHERE ad_snoozed_message IS NULL OR ad_snoozed_message = '' OR ad_snoozed_message = 'The streamer has snoozed the upcoming ad break.'";
    if ($usrDBconn->query($update_sql) === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Updated ad_snoozed_message to use the new default message.');
    }
    // Migration for granular ad notice enable settings
    $granular_ad_settings = [
        'enable_upcoming_ad_message',
        'enable_start_ad_message',
        'enable_end_ad_message',
        'enable_snoozed_ad_message'
    ];
    foreach ($granular_ad_settings as $column) {
        $check_column_query = "SHOW COLUMNS FROM ad_notice_settings LIKE '$column'";
        $column_exists = $usrDBconn->query($check_column_query);
        if ($column_exists->num_rows == 0) {
            $add_column_sql = "ALTER TABLE ad_notice_settings ADD $column TINYINT(1) DEFAULT 1";
            if ($usrDBconn->query($add_column_sql) === TRUE) {
                async_log("Successfully added $column column to ad_notice_settings table.");
            } else {
                async_log("Error adding $column column: " . $usrDBconn->error);
            }
        }
    }
    // Migration for 1-minute ad warning message column
    $check_1min_msg = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE 'ad_1min_message'");
    if ($check_1min_msg->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE ad_notice_settings ADD ad_1min_message VARCHAR(500) DEFAULT NULL AFTER ad_upcoming_message") === TRUE) {
            async_log('Successfully added ad_1min_message column to ad_notice_settings table.');
        } else {
            async_log('Error adding ad_1min_message column: ' . $usrDBconn->error);
        }
    }
    // Migration for 1-minute ad warning enable toggle
    $check_1min_toggle = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE 'enable_1min_ad_message'");
    if ($check_1min_toggle->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE ad_notice_settings ADD enable_1min_ad_message TINYINT(1) DEFAULT 0 AFTER enable_upcoming_ad_message") === TRUE) {
            async_log('Successfully added enable_1min_ad_message column to ad_notice_settings table.');
        } else {
            async_log('Error adding enable_1min_ad_message column: ' . $usrDBconn->error);
        }
    }
    // Migration for raid ad snooze settings
    $check_raid_snooze = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE 'enable_raid_ad_snooze'");
    if ($check_raid_snooze->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE ad_notice_settings ADD enable_raid_ad_snooze TINYINT(1) DEFAULT 1 AFTER enable_ai_ad_breaks") === TRUE) {
            async_log('Successfully added enable_raid_ad_snooze column to ad_notice_settings table.');
        } else {
            async_log('Error adding enable_raid_ad_snooze column: ' . $usrDBconn->error);
        }
    }
    $check_raid_window = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE 'raid_ad_snooze_window_minutes'");
    if ($check_raid_window->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE ad_notice_settings ADD raid_ad_snooze_window_minutes INT DEFAULT 10 AFTER enable_raid_ad_snooze") === TRUE) {
            async_log('Successfully added raid_ad_snooze_window_minutes column to ad_notice_settings table.');
        } else {
            async_log('Error adding raid_ad_snooze_window_minutes column: ' . $usrDBconn->error);
        }
    }
    $check_raid_msg_toggle = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE 'enable_raid_ad_snooze_message'");
    if ($check_raid_msg_toggle->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE ad_notice_settings ADD enable_raid_ad_snooze_message TINYINT(1) DEFAULT 1 AFTER raid_ad_snooze_window_minutes") === TRUE) {
            async_log('Successfully added enable_raid_ad_snooze_message column to ad_notice_settings table.');
        } else {
            async_log('Error adding enable_raid_ad_snooze_message column: ' . $usrDBconn->error);
        }
    }
    $check_raid_msg = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE 'raid_ad_snooze_message'");
    if ($check_raid_msg->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE ad_notice_settings ADD raid_ad_snooze_message VARCHAR(500) DEFAULT 'Snoozed the next ad for the raid from (user).' AFTER enable_raid_ad_snooze_message") === TRUE) {
            async_log('Successfully added raid_ad_snooze_message column to ad_notice_settings table.');
        } else {
            async_log('Error adding raid_ad_snooze_message column: ' . $usrDBconn->error);
        }
    }
    // Always ensure raid_ad_snooze_message has a proper value (for both new and existing installations)
    $update_raid_msg_sql = "UPDATE ad_notice_settings SET raid_ad_snooze_message = 'Snoozed the next ad for the raid from (user).' WHERE raid_ad_snooze_message IS NULL OR raid_ad_snooze_message = ''";
    if ($usrDBconn->query($update_raid_msg_sql) === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Updated raid_ad_snooze_message to use the default message.');
    }
    // Migration: personal welcome messages hold up to 500 characters to match the bot's chat limit
    $welcomeRes = $usrDBconn->query("SHOW COLUMNS FROM seen_users LIKE 'welcome_message'");
    $welcomeRow = $welcomeRes ? $welcomeRes->fetch_assoc() : null;
    if ($welcomeRow && preg_match('/^varchar\((\d+)\)$/i', (string) $welcomeRow['Type'], $welcomeLen) && (int) $welcomeLen[1] < 500) {
        if ($usrDBconn->query("ALTER TABLE seen_users MODIFY welcome_message VARCHAR(500) DEFAULT NULL") === TRUE) {
            async_log('seen_users: widened welcome_message to VARCHAR(500).');
        } else {
            async_log('Error widening seen_users.welcome_message: ' . $usrDBconn->error);
        }
    }
    // Migration: ad notice messages hold up to 500 characters to match the bot's chat limit
    foreach (['ad_start_message', 'ad_end_message', 'ad_upcoming_message', 'ad_snoozed_message', 'ad_1min_message', 'raid_ad_snooze_message'] as $adMsgCol) {
        $adMsgRes = $usrDBconn->query("SHOW COLUMNS FROM ad_notice_settings LIKE '" . $adMsgCol . "'");
        $adMsgRow = $adMsgRes ? $adMsgRes->fetch_assoc() : null;
        if ($adMsgRow && preg_match('/^varchar\((\d+)\)$/i', (string) $adMsgRow['Type'], $adMsgLen) && (int) $adMsgLen[1] < 500) {
            $adMsgDefault = $adMsgRow['Default'] === null ? 'NULL' : "'" . $usrDBconn->real_escape_string($adMsgRow['Default']) . "'";
            if ($usrDBconn->query("ALTER TABLE ad_notice_settings MODIFY " . $adMsgCol . " VARCHAR(500) DEFAULT " . $adMsgDefault) === TRUE) {
                async_log('ad_notice_settings: widened ' . $adMsgCol . ' to VARCHAR(500).');
            } else {
                async_log('Error widening ad_notice_settings.' . $adMsgCol . ': ' . $usrDBconn->error);
            }
        }
    }
    // Ensure default options for new BETA chat alert types
    if ($usrDBconn->query("INSERT INTO twitch_chat_alerts (alert_type, alert_message) SELECT 'gift_paid_upgrade', 'Thank you (user) for upgrading from a Gifted Sub to a paid subscription!' WHERE NOT EXISTS (SELECT 1 FROM twitch_chat_alerts WHERE alert_type = 'gift_paid_upgrade')") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default gift_paid_upgrade chat alert ensured.');
    }
    // Twitch sends no tier for gift upgrades or pay it forward, so untouched old defaults drop the (tier) placeholder
    if ($usrDBconn->query("UPDATE twitch_chat_alerts SET alert_message = 'Thank you (user) for upgrading from a Gifted Sub to a paid subscription!' WHERE alert_type = 'gift_paid_upgrade' AND alert_message = 'Thank you (user) for upgrading from a Gifted Sub to a paid (tier) subscription!'") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Removed (tier) from the default gift_paid_upgrade chat alert.');
    }
    if ($usrDBconn->query("UPDATE twitch_chat_alerts SET alert_message = 'Thank you (user) for paying it forward! They received a gift from (gifter) and gifted a subscription in return!' WHERE alert_type = 'pay_it_forward' AND alert_message = 'Thank you (user) for paying it forward! They received a (tier) gift from (gifter) and gifted a (tier) subscription in return!'") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Removed (tier) from the default pay_it_forward chat alert.');
    }
    if ($usrDBconn->query("INSERT INTO twitch_chat_alerts (alert_type, alert_message) SELECT 'prime_paid_upgrade', 'Thank you (user) for upgrading from Prime Gaming to a paid (tier) subscription!' WHERE NOT EXISTS (SELECT 1 FROM twitch_chat_alerts WHERE alert_type = 'prime_paid_upgrade')") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default prime_paid_upgrade chat alert ensured.');
    }
    if ($usrDBconn->query("INSERT INTO twitch_chat_alerts (alert_type, alert_message) SELECT 'pay_it_forward', 'Thank you (user) for paying it forward! They received a gift from (gifter) and gifted a subscription in return!' WHERE NOT EXISTS (SELECT 1 FROM twitch_chat_alerts WHERE alert_type = 'pay_it_forward')") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default pay_it_forward chat alert ensured.');
    }
    if ($usrDBconn->query("INSERT INTO twitch_chat_alerts (alert_type, alert_message) SELECT 'watch_streak', 'Congrats (user) on watching (value) consecutive streams!' WHERE NOT EXISTS (SELECT 1 FROM twitch_chat_alerts WHERE alert_type = 'watch_streak')") === TRUE && $usrDBconn->affected_rows > 0) {
        async_log('Default watch_streak chat alert ensured.');
    }
    $builtinChatDefaults = [
        'deathadd' => [
            'message' => 'We have died (deaths) times in (game), with a total of (deaths.total) deaths in all games. This stream, we\'ve died (deaths.stream) times in (game).',
        ],
        'deathremove' => [
            'message' => 'Death removed from (game), count is now (deaths). Total deaths in all games: (deaths.total).',
        ],
        'deaths' => [
            'message' => 'We have died (deaths) times in (game), with a total of (deaths.total) deaths in all games. This stream, we\'ve died (deaths.stream) times.',
        ],
        'lurk' => [
            'message' => 'Thanks for lurking, (user)! See you soon.',
            'message_continue' => 'Continuing to lurk, (user)? No problem, you\'ve been lurking for (time). I\'ve reset your lurk time.',
        ],
        'unlurk' => [
            'message' => '(user) has returned from lurking, welcome back!',
            'message_timed' => '(user) has returned from the shadows after (time), welcome back!',
        ],
        'lurking' => [
            'message' => '(user), you\'ve been lurking for (time) so far.',
            'message_not' => '(user), you\'re not currently lurking. To lurk, use the !lurk command.',
        ],
        'hug' => [
            'message' => '@(target) has been hugged by @(user), they have been hugged (count) times.',
        ],
        'highfive' => [
            'message' => '@(target) has been high-fived by @(user), they have been high-fived (count) times.',
        ],
        'kiss' => [
            'message' => '@(target) has been given a peck on the cheek by @(user), they have been kissed (count) times.',
        ],
        'game' => [
            'message' => 'The current game we\'re playing is: (game)',
            'message_tracked' => 'The current game we\'re playing is: (game) — (status), (time)(100)',
            'message_none' => 'We\'re not currently streaming any specific game category.',
            'message_lookup' => '(game): (status) · (time)(100)',
            'message_lookup_none' => '(game) is not on the game list.',
            'message_list' => 'In progress: (list)',
            'message_list_empty' => 'No games currently marked as playing.',
            'message_done' => 'Marked (game) as finished in (time).',
            'message_hold' => 'Put (game) on hold at (time).',
            'message_drop' => 'Dropped (game) after (time).',
            'message_time' => 'Set (game) time to (time).',
            'message_100' => 'Marked (game) as 100% complete in (time).',
            'message_ambiguous' => 'More than one game matches that name. Use the dashboard to pick the right one.',
            'message_no_current' => 'No current tracked game. Pass a title, e.g. !game done Hollow Knight.',
            'message_not_mod' => 'Only the streamer or mods can update the game list.',
            'message_bad_time' => 'I couldn\'t read that time. Try 12h, 30m, 12h30m, or 12:30.',
        ],
        'uptime' => [
            'message' => 'The stream has been live for (hours) hours, (minutes) minutes, and (seconds) seconds.',
            'message_offline' => '(channel) is currently offline.',
        ],
        'followage' => [
            'message' => '(target) has been following for: (time).',
            'message_not' => '(target) does not follow (channel).',
        ],
        'watchtime' => [
            'message' => '@(user), you have watched for (live) live, and (offline) offline.',
            'message_none' => '@(user), no watch time data recorded for you yet.',
        ],
        'points' => [
            'message' => '@(user), you have (points) points.',
            'message_other' => '@(target) has (points) points.',
        ],
        'mybits' => [
            'message' => 'You have given (bits) bits in total.',
            'message_none' => 'You haven\'t given any bits yet.',
        ],
        'subscription' => [
            'message' => '(user), you are currently subscribed at (tier).',
            'message_gift' => '(user), your gift subscription from (gifter) is (tier).',
            'message_none' => 'You are currently not subscribed to (channel), you can subscribe here: https://subs.twitch.tv/(channel)',
        ],
        'ping' => [
            'message' => 'Pong: (ping) ms | Sent: (sent) | Received: (received)',
        ],
        'bot' => [
            'message' => 'This amazing bot is built by the one and the only (owner). Check me out on my website: https://botofthespecter.com',
            'message_custom' => 'The system I\'m using is from BotOfTheSpecter. I\'m a custom bot account @(bot) linked to the Echo system - check out more features by my owner (owner) at https://botofthespecter.com',
        ],
        'roadmap' => [
            'message' => 'BotOfTheSpecter Roadmap can be found here: https://roadmap.botofthespecter.com/',
        ],
        'cheerleader' => [
            'message' => 'The current top cheerleader is (target) with (bits) bits!',
            'message_none' => 'There is no one currently in the leaderboard for bits; cheer to take this spot.',
        ],
        'pet' => [
            'message' => '(pet) is level (level) — Happiness (happiness)/100, Hunger (hunger)/100, Energy (energy)/100.',
        ],
        'feed' => [
            'message' => 'You fed (pet)!',
        ],
        'play' => [
            'message' => 'You played with (pet)!',
        ],
        'sad' => [
            'message' => '(pet) looks sad.',
        ],
        'sleep' => [
            'message' => 'You let (pet) rest!',
        ],
    ];
    $seededBuiltinChat = 0;
    foreach ($builtinChatDefaults as $commandName => $defaults) {
        if (usr_merge_command_options_defaults($usrDBconn, $commandName, $defaults)) {
            $seededBuiltinChat++;
        }
    }
    if ($seededBuiltinChat > 0) {
        async_log("Default builtin command chat messages ensured ({$seededBuiltinChat} command(s)).");
    }
    // Migration: analytic_stream_watch_streak - convert plain INDEX to UNIQUE KEY for UPSERT support
    $streak_tbl_exists = $usrDBconn->query("SHOW TABLES LIKE 'analytic_stream_watch_streak'")->num_rows > 0;
    if ($streak_tbl_exists) {
        $check_unique = $usrDBconn->query("SHOW INDEX FROM analytic_stream_watch_streak WHERE Key_name = 'uq_user_name'");
        if ($check_unique !== false && $check_unique->num_rows == 0) {
            // Deduplicate: keep the row with the highest streak per user before adding UNIQUE key
            $usrDBconn->query("DELETE a FROM analytic_stream_watch_streak a INNER JOIN analytic_stream_watch_streak b ON a.user_name = b.user_name AND (a.streak_value < b.streak_value OR (a.streak_value = b.streak_value AND a.id > b.id))");
            // Drop the old non-unique index if present
            $check_old_idx = $usrDBconn->query("SHOW INDEX FROM analytic_stream_watch_streak WHERE Key_name = 'idx_user_name'");
            if ($check_old_idx && $check_old_idx->num_rows > 0) {
                $usrDBconn->query("ALTER TABLE analytic_stream_watch_streak DROP INDEX idx_user_name");
            }
            // Add the UNIQUE key
            if ($usrDBconn->query("ALTER TABLE analytic_stream_watch_streak ADD UNIQUE KEY uq_user_name (user_name)") === TRUE) {
                async_log('analytic_stream_watch_streak: converted to UNIQUE key on user_name.');
            }
        }
        // Migration: add highest_streak column if missing
        $check_highest = $usrDBconn->query("SHOW COLUMNS FROM analytic_stream_watch_streak LIKE 'highest_streak'");
        if ($check_highest && $check_highest->num_rows == 0) {
            if ($usrDBconn->query("ALTER TABLE analytic_stream_watch_streak ADD COLUMN highest_streak INT NOT NULL DEFAULT 0") === TRUE) {
                // Seed highest_streak from existing streak_value for all current rows
                $usrDBconn->query("UPDATE analytic_stream_watch_streak SET highest_streak = streak_value WHERE highest_streak = 0");
                async_log('analytic_stream_watch_streak: added highest_streak column.');
            }
        }
        // Migration: add total_streams_watched column if missing
        $check_total = $usrDBconn->query("SHOW COLUMNS FROM analytic_stream_watch_streak LIKE 'total_streams_watched'");
        if ($check_total && $check_total->num_rows == 0) {
            if ($usrDBconn->query("ALTER TABLE analytic_stream_watch_streak ADD COLUMN total_streams_watched INT NOT NULL DEFAULT 0") === TRUE) {
                // Seed total_streams_watched from existing streak_value for all current rows
                $usrDBconn->query("UPDATE analytic_stream_watch_streak SET total_streams_watched = streak_value WHERE total_streams_watched = 0");
                async_log('analytic_stream_watch_streak: added total_streams_watched column.');
            }
        }
    }
    // Migration: add trigger_type column to timed_messages (5.8 feature)
    $check_trigger_type = $usrDBconn->query("SHOW COLUMNS FROM timed_messages LIKE 'trigger_type'");
    if ($check_trigger_type && $check_trigger_type->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE timed_messages ADD trigger_type ENUM('timer', 'chat_lines', 'both') NOT NULL DEFAULT 'timer'") === TRUE) {
            async_log('Added trigger_type column to timed_messages table.');
        } else {
            async_log('Error adding trigger_type column to timed_messages: ' . $usrDBconn->error);
        }
    } else {
        // Expand enum only when a value is missing — MODIFY every load rebuilds the table.
        $ttCol = $usrDBconn->query("SHOW COLUMNS FROM timed_messages LIKE 'trigger_type'");
        $ttRow = $ttCol ? $ttCol->fetch_assoc() : null;
        $ttType = strtolower((string) ($ttRow['Type'] ?? ''));
        if ($ttType !== '' && (strpos($ttType, 'scheduled') === false || strpos($ttType, 'both') === false)) {
            $usrDBconn->query("ALTER TABLE timed_messages MODIFY trigger_type ENUM('timer', 'chat_lines', 'both', 'scheduled') NOT NULL DEFAULT 'timer'");
        }
    }

    // Migration: Ensure chat_line_trigger allows NULL values
    $check_chat_trigger = $usrDBconn->query("SHOW COLUMNS FROM timed_messages LIKE 'chat_line_trigger'");
    if ($check_chat_trigger && $row = $check_chat_trigger->fetch_assoc()) {
        if (strtoupper($row['Null']) === 'NO') {
            if ($usrDBconn->query("ALTER TABLE timed_messages MODIFY chat_line_trigger INT NULL") === TRUE) {
                async_log('Modified chat_line_trigger to allow NULL values.');
            }
        }
    }
    
    // Migration: Ensure interval_count allows NULL values
    $check_interval = $usrDBconn->query("SHOW COLUMNS FROM timed_messages LIKE 'interval_count'");
    if ($check_interval && $row = $check_interval->fetch_assoc()) {
        if (strtoupper($row['Null']) === 'NO') {
            if ($usrDBconn->query("ALTER TABLE timed_messages MODIFY interval_count INT NULL") === TRUE) {
                async_log('Modified interval_count to allow NULL values.');
            }
        }
    }

    // Migration: add scheduled_time column to timed_messages (scheduled trigger feature)
    $check_scheduled_time = $usrDBconn->query("SHOW COLUMNS FROM timed_messages LIKE 'scheduled_time'");
    if ($check_scheduled_time && $check_scheduled_time->num_rows == 0) {
        if ($usrDBconn->query("ALTER TABLE timed_messages ADD scheduled_time TIME DEFAULT NULL") === TRUE) {
            async_log('Added scheduled_time column to timed_messages table.');
        } else {
            async_log('Error adding scheduled_time column to timed_messages: ' . $usrDBconn->error);
        }
    }

    usr_schema_log('Schema check complete.');

    // Close the connection
    $usrDBconn->close();

    // Mark the schema current for this user so later pages skip the work until usr_database.php changes.
    usr_schema_persist_logs($dbname, true);
} catch (Exception $e) {
    error_log('usr_database.php exception: ' . $e->getMessage());
    usr_schema_log('Schema check failed: ' . $e->getMessage(), 'error');
    usr_schema_persist_logs($dbname);
}
?>