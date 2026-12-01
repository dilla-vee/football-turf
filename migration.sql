-- ============================================================================
-- Turf Teams - Database Migration: Live Match Scoreboard & Goal Tracking
-- Import this SQL file in phpMyAdmin on top of your existing 'turf_teams' database.
-- ============================================================================

-- 1. Create Match State Table
CREATE TABLE IF NOT EXISTS `match_state` (
    `id` INT PRIMARY KEY,
    `state` ENUM('setup', 'live', 'finished') NOT NULL DEFAULT 'setup',
    `started_at` DATETIME NULL,
    `ended_at` DATETIME NULL,
    `updated_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Initialize single row with id = 1 in 'setup' state
INSERT INTO `match_state` (`id`, `state`, `started_at`, `ended_at`) 
VALUES (1, 'setup', NULL, NULL)
ON DUPLICATE KEY UPDATE `id` = `id`;

-- 2. Create Goals Table
CREATE TABLE IF NOT EXISTS `goals` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `player_id` INT NOT NULL,
    `team_id` INT NOT NULL,
    `is_own_goal` TINYINT(1) NOT NULL DEFAULT 0,
    `match_minute` INT NOT NULL,
    `match_second` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_goals_team` (`team_id`),
    INDEX `idx_goals_player` (`player_id`),
    INDEX `idx_goals_created` (`created_at`),
    CONSTRAINT `fk_goals_player` FOREIGN KEY (`player_id`) REFERENCES `players` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_goals_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Ensure Team 3 exists and team_mode setting exists
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('team_mode', '2_teams');
INSERT IGNORE INTO `teams` (`id`, `name`) VALUES (3, 'Parklands FC');

-- 3. Draw Engine Settings (Select Teams, Redraw, and Swap Support)
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('teams_drawn', '0');
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('drawn_at', '');
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES ('redraw_count', '0');

-- 4. Standard 18-Player Squad Balance (8 Skilled, 10 Regular)
-- Update Otis (#9) and Maina (#13) to regular tier
UPDATE `players` SET `tier` = 'regular' WHERE `id` IN (9, 13);
-- Delete player 19 (Demicko) to ensure exactly 18 players
DELETE FROM `players` WHERE `id` = 19;

-- 5. Match History & Ballon d'Or Archives (Legacy)
CREATE TABLE IF NOT EXISTS `match_history` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `match_code` VARCHAR(32) NOT NULL,
    `team_mode` VARCHAR(16) NOT NULL DEFAULT '2_teams',
    `started_at` DATETIME NULL,
    `ended_at` DATETIME NULL,
    `duration_seconds` INT NOT NULL DEFAULT 0,
    `duration_formatted` VARCHAR(16) NOT NULL DEFAULT '00:00',
    `teams_summary` TEXT NOT NULL,
    `winner_team_name` VARCHAR(100) NULL,
    `top_scorer_name` VARCHAR(100) NULL,
    `top_scorer_goals` INT NOT NULL DEFAULT 0,
    `man_of_the_match` VARCHAR(100) NULL,
    `total_goals` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_mh_created` (`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `match_history_goals` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `match_id` INT NOT NULL,
    `player_id` INT NULL,
    `player_name` VARCHAR(100) NOT NULL,
    `team_id` INT NULL,
    `team_name` VARCHAR(100) NOT NULL,
    `is_own_goal` TINYINT(1) NOT NULL DEFAULT 0,
    `match_minute` INT NOT NULL DEFAULT 0,
    `match_second` INT NOT NULL DEFAULT 0,
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_mhg_match` (`match_id`),
    INDEX `idx_mhg_player` (`player_name`),
    CONSTRAINT `fk_mhg_match` FOREIGN KEY (`match_id`) REFERENCES `match_history` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ============================================================================
-- 6. Match Archiving System (matches, match_players, goals.match_id)
-- ============================================================================
CREATE TABLE IF NOT EXISTS `matches` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `played_on` DATE NOT NULL,
    `started_at` DATETIME NULL,
    `ended_at` DATETIME NULL,
    `duration_seconds` INT NOT NULL DEFAULT 0,
    `runda_score` INT NOT NULL DEFAULT 0,
    `makongeni_score` INT NOT NULL DEFAULT 0,
    `winner` VARCHAR(50) NULL,
    `status` ENUM('live', 'finished') NOT NULL DEFAULT 'finished',
    `team_mode` VARCHAR(16) NOT NULL DEFAULT '2_teams',
    `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX `idx_matches_played` (`played_on`),
    INDEX `idx_matches_status` (`status`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `match_players` (
    `match_id` INT NOT NULL,
    `player_id` INT NOT NULL,
    `team_id` INT NOT NULL,
    PRIMARY KEY (`match_id`, `player_id`),
    INDEX `idx_mp_match` (`match_id`),
    INDEX `idx_mp_player` (`player_id`),
    CONSTRAINT `fk_mp_match` FOREIGN KEY (`match_id`) REFERENCES `matches` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_mp_player` FOREIGN KEY (`player_id`) REFERENCES `players` (`id`) ON DELETE CASCADE,
    CONSTRAINT `fk_mp_team` FOREIGN KEY (`team_id`) REFERENCES `teams` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Add match_id to goals if not exists
SET @colExists = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'goals' AND COLUMN_NAME = 'match_id');
SET @sqlStmt = IF(@colExists = 0, 'ALTER TABLE `goals` ADD COLUMN `match_id` INT NULL AFTER `id`, ADD INDEX `idx_goals_match_player` (`match_id`, `player_id`)', 'SELECT 1');
PREPARE stmt FROM @sqlStmt;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

-- Settings for Match Hub
INSERT IGNORE INTO `settings` (`setting_key`, `setting_value`) VALUES 
('next_match_date', ''),
('active_match_id', '');

