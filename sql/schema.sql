-- LynxChan PHP Port — MySQL 8.0+ / MariaDB 10.6+ Schema (InnoDB, utf8mb4)
-- Phase 1 + Phase 2 complete schema (migration-safe CREATE TABLE IF NOT EXISTS)

SET NAMES utf8mb4;
SET FOREIGN_KEY_CHECKS = 0;

CREATE TABLE IF NOT EXISTS `settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` TEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `global_settings` (
  `setting_key` VARCHAR(64) NOT NULL,
  `setting_value` LONGTEXT NULL,
  `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`setting_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `users` (
  `login` VARCHAR(32) NOT NULL,
  `password_hash` VARCHAR(255) NOT NULL,
  `email` VARCHAR(128) NULL DEFAULT NULL,
  `global_role` TINYINT UNSIGNED NOT NULL DEFAULT 4 COMMENT '0=Root,1=Admin,2=GlobalVolunteer,3=GlobalJanitor,4=User',
  `settings_json` JSON NULL,
  `email_confirmed` TINYINT(1) NOT NULL DEFAULT 1,
  `last_seen` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`login`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `sessions` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `login` VARCHAR(32) NOT NULL,
  `hash` VARCHAR(128) NOT NULL,
  `ip` VARCHAR(64) NULL DEFAULT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_sessions_hash` (`hash`),
  KEY `idx_sessions_login` (`login`),
  KEY `idx_sessions_expires` (`expires_at`),
  CONSTRAINT `fk_sessions_user` FOREIGN KEY (`login`) REFERENCES `users` (`login`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `boards` (
  `board_uri` VARCHAR(32) NOT NULL,
  `board_name` VARCHAR(128) NOT NULL,
  `board_description` VARCHAR(255) NOT NULL DEFAULT '',
  `board_message` TEXT NULL,
  `board_markdown` TEXT NULL,
  `owner` VARCHAR(32) NOT NULL,
  `anonymous_name` VARCHAR(64) NOT NULL DEFAULT 'Anonymous',
  `max_files` TINYINT UNSIGNED NOT NULL DEFAULT 5,
  `max_file_size_mb` DECIMAL(6,2) NOT NULL DEFAULT 10.00,
  `max_thread_count` INT UNSIGNED NOT NULL DEFAULT 50,
  `max_bump_age` INT UNSIGNED NOT NULL DEFAULT 0,
  `auto_sage_limit` INT UNSIGNED NOT NULL DEFAULT 250,
  `hourly_thread_limit` INT UNSIGNED NOT NULL DEFAULT 0,
  `auto_captcha_limit` INT UNSIGNED NOT NULL DEFAULT 0,
  `captcha_mode` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=off,1=threads,2=all',
  `location_flag_mode` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  `accepted_mimes_json` JSON NULL,
  `tags_json` JSON NULL,
  `settings_json` JSON NULL,
  `last_post_id` INT UNSIGNED NOT NULL DEFAULT 0,
  `post_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `unique_ips` INT UNSIGNED NOT NULL DEFAULT 0,
  `posts_per_hour` INT UNSIGNED NOT NULL DEFAULT 0,
  `ip_salt` VARCHAR(64) NOT NULL DEFAULT '',
  `is_sfw` TINYINT(1) NOT NULL DEFAULT 0,
  `is_inactive` TINYINT(1) NOT NULL DEFAULT 0,
  `locked` TINYINT(1) NOT NULL DEFAULT 0,
  `custom_css` MEDIUMTEXT NULL,
  `custom_spoiler` VARCHAR(255) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`board_uri`),
  KEY `idx_boards_owner` (`owner`),
  KEY `idx_boards_pph` (`posts_per_hour`),
  CONSTRAINT `fk_boards_owner` FOREIGN KEY (`owner`) REFERENCES `users` (`login`) ON DELETE RESTRICT
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `board_volunteers` (
  `board_uri` VARCHAR(32) NOT NULL,
  `login` VARCHAR(32) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`board_uri`, `login`),
  KEY `idx_bv_login` (`login`),
  CONSTRAINT `fk_bv_board` FOREIGN KEY (`board_uri`) REFERENCES `boards` (`board_uri`) ON DELETE CASCADE,
  CONSTRAINT `fk_bv_user` FOREIGN KEY (`login`) REFERENCES `users` (`login`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `threads` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `thread_id` INT UNSIGNED NOT NULL,
  `subject` VARCHAR(128) NULL DEFAULT NULL,
  `name` VARCHAR(64) NOT NULL DEFAULT 'Anonymous',
  `email` VARCHAR(64) NULL DEFAULT NULL,
  `signed_role` VARCHAR(64) NULL DEFAULT NULL,
  `message` MEDIUMTEXT NOT NULL,
  `markdown` MEDIUMTEXT NOT NULL,
  `password` VARCHAR(64) NULL DEFAULT NULL,
  `poster_id` VARCHAR(16) NULL DEFAULT NULL,
  `ip` VARCHAR(64) NULL DEFAULT NULL,
  `ip_hash` VARCHAR(64) NULL DEFAULT NULL,
  `flag` VARCHAR(128) NULL DEFAULT NULL,
  `flag_name` VARCHAR(64) NULL DEFAULT NULL,
  `flag_code` VARCHAR(16) NULL DEFAULT NULL,
  `ban_message` VARCHAR(255) NULL DEFAULT NULL,
  `pinned` TINYINT(1) NOT NULL DEFAULT 0,
  `locked` TINYINT(1) NOT NULL DEFAULT 0,
  `cyclic` TINYINT(1) NOT NULL DEFAULT 0,
  `auto_sage` TINYINT(1) NOT NULL DEFAULT 0,
  `archived` TINYINT(1) NOT NULL DEFAULT 0,
  `archived_at` DATETIME NULL DEFAULT NULL,
  `trash` TINYINT(1) NOT NULL DEFAULT 0,
  `post_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `file_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `last_bump` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_edit_time` DATETIME NULL DEFAULT NULL,
  `last_edit_login` VARCHAR(32) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_thread_board_tid` (`board_uri`, `thread_id`),
  KEY `idx_threads_bump` (`board_uri`, `trash`, `pinned`, `last_bump`),
  KEY `idx_threads_created` (`created_at`),
  KEY `idx_threads_ip` (`ip`),
  CONSTRAINT `fk_threads_board` FOREIGN KEY (`board_uri`) REFERENCES `boards` (`board_uri`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `posts` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `thread_id` INT UNSIGNED NOT NULL,
  `post_id` INT UNSIGNED NOT NULL,
  `subject` VARCHAR(128) NULL DEFAULT NULL,
  `name` VARCHAR(64) NOT NULL DEFAULT 'Anonymous',
  `email` VARCHAR(64) NULL DEFAULT NULL,
  `signed_role` VARCHAR(64) NULL DEFAULT NULL,
  `message` MEDIUMTEXT NOT NULL,
  `markdown` MEDIUMTEXT NOT NULL,
  `password` VARCHAR(64) NULL DEFAULT NULL,
  `poster_id` VARCHAR(16) NULL DEFAULT NULL,
  `ip` VARCHAR(64) NULL DEFAULT NULL,
  `ip_hash` VARCHAR(64) NULL DEFAULT NULL,
  `flag` VARCHAR(128) NULL DEFAULT NULL,
  `flag_name` VARCHAR(64) NULL DEFAULT NULL,
  `flag_code` VARCHAR(16) NULL DEFAULT NULL,
  `ban_message` VARCHAR(255) NULL DEFAULT NULL,
  `trash` TINYINT(1) NOT NULL DEFAULT 0,
  `last_edit_time` DATETIME NULL DEFAULT NULL,
  `last_edit_login` VARCHAR(32) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_post_board_pid` (`board_uri`, `post_id`),
  KEY `idx_posts_thread` (`board_uri`, `thread_id`, `trash`, `post_id`),
  KEY `idx_posts_created` (`created_at`),
  KEY `idx_posts_ip` (`ip`),
  CONSTRAINT `fk_posts_thread` FOREIGN KEY (`board_uri`, `thread_id`) REFERENCES `threads` (`board_uri`, `thread_id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `files` (
  `sha256` CHAR(64) NOT NULL,
  `md5` CHAR(32) NOT NULL,
  `mime` VARCHAR(64) NOT NULL,
  `ext` VARCHAR(16) NOT NULL,
  `size` BIGINT UNSIGNED NOT NULL,
  `width` INT UNSIGNED NULL DEFAULT NULL,
  `height` INT UNSIGNED NULL DEFAULT NULL,
  `path` VARCHAR(255) NOT NULL,
  `thumb_path` VARCHAR(255) NOT NULL,
  `ref_count` INT UNSIGNED NOT NULL DEFAULT 0,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`sha256`),
  KEY `idx_files_md5_mime` (`md5`, `mime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `post_files` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `thread_id` INT UNSIGNED NOT NULL,
  `post_id` INT UNSIGNED NOT NULL,
  `sha256` CHAR(64) NOT NULL,
  `original_name` VARCHAR(255) NOT NULL,
  `spoiler` TINYINT(1) NOT NULL DEFAULT 0,
  `sort_order` TINYINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  KEY `idx_pf_posting` (`board_uri`, `post_id`),
  KEY `idx_pf_thread` (`board_uri`, `thread_id`),
  KEY `idx_pf_sha256` (`sha256`),
  CONSTRAINT `fk_pf_file` FOREIGN KEY (`sha256`) REFERENCES `files` (`sha256`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL COMMENT 'NULL for global ban',
  `ip` VARCHAR(64) NOT NULL,
  `range_type` TINYINT UNSIGNED NOT NULL DEFAULT 0 COMMENT '0=single,1=broad,2=narrow',
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `appealed` TINYINT(1) NOT NULL DEFAULT 0,
  `appeal_text` TEXT NULL,
  `denied` TINYINT(1) NOT NULL DEFAULT 0,
  `applied_by` VARCHAR(32) NULL DEFAULT NULL,
  `warning` TINYINT(1) NOT NULL DEFAULT 0,
  `non_bypassable` TINYINT(1) NOT NULL DEFAULT 0,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_bans_ip_board` (`ip`, `board_uri`),
  KEY `idx_bans_expires` (`expires_at`),
  KEY `idx_bans_appealed` (`appealed`, `denied`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `range_bans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `range_cidr_or_prefix` VARCHAR(64) NOT NULL,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL COMMENT 'NULL for global range/ASN ban',
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `asn_flag` TINYINT(1) NOT NULL DEFAULT 0,
  `non_bypassable` TINYINT(1) NOT NULL DEFAULT 0,
  `applied_by` VARCHAR(32) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_range_bans_board` (`board_uri`, `asn_flag`),
  KEY `idx_range_bans_prefix` (`range_cidr_or_prefix`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `hash_bans` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `sha256` CHAR(64) NOT NULL,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL COMMENT 'NULL for global hash ban',
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `applied_by` VARCHAR(32) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_hash_ban_sha_board` (`sha256`, `board_uri`),
  KEY `idx_hash_bans_sha` (`sha256`),
  KEY `idx_hash_bans_board` (`board_uri`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `reports` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `thread_id` INT UNSIGNED NOT NULL,
  `post_id` INT UNSIGNED NULL DEFAULT NULL COMMENT 'NULL if reporting OP thread',
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `is_global` TINYINT(1) NOT NULL DEFAULT 0,
  `reporter_ip` VARCHAR(64) NULL DEFAULT NULL,
  `closed_by` VARCHAR(32) NULL DEFAULT NULL,
  `closed_at` DATETIME NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_reports_board_open` (`board_uri`, `closed_at`),
  KEY `idx_reports_global_open` (`is_global`, `closed_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `staff_logs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_login` VARCHAR(32) NOT NULL,
  `global_flag` TINYINT(1) NOT NULL DEFAULT 0,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL,
  `type` VARCHAR(64) NOT NULL,
  `description` TEXT NOT NULL,
  `log_time` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_staff_logs_time` (`log_time`),
  KEY `idx_staff_logs_board` (`board_uri`, `log_time`),
  KEY `idx_staff_logs_type` (`type`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `captchas` (
  `captcha_id` VARCHAR(64) NOT NULL,
  `answer` VARCHAR(16) NOT NULL,
  `solved` TINYINT(1) NOT NULL DEFAULT 0,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`captcha_id`),
  KEY `idx_captchas_expires` (`expires_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `bypasses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `token_hash` CHAR(64) NOT NULL,
  `uses_left` INT UNSIGNED NOT NULL DEFAULT 20,
  `expiration` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_bypasses_token_hash` (`token_hash`),
  KEY `idx_bypasses_exp` (`expiration`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `filters` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL COMMENT 'NULL for global filter',
  `original_term` VARCHAR(128) NOT NULL,
  `replacement_term` VARCHAR(128) NOT NULL,
  `case_insensitive` TINYINT(1) NOT NULL DEFAULT 1,
  PRIMARY KEY (`id`),
  KEY `idx_filters_board` (`board_uri`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `rules` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `rule_order` INT UNSIGNED NOT NULL DEFAULT 0,
  `text` VARCHAR(512) NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_rules_board` (`board_uri`, `rule_order`),
  CONSTRAINT `fk_rules_board` FOREIGN KEY (`board_uri`) REFERENCES `boards` (`board_uri`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `banners` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL COMMENT 'NULL for global banner',
  `filename` VARCHAR(255) NOT NULL,
  `mime` VARCHAR(64) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_banners_board` (`board_uri`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `flags` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `name` VARCHAR(64) NOT NULL,
  `filename` VARCHAR(255) NOT NULL,
  `mime` VARCHAR(64) NOT NULL DEFAULT 'image/png',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_flags_board` (`board_uri`),
  CONSTRAINT `fk_flags_board` FOREIGN KEY (`board_uri`) REFERENCES `boards` (`board_uri`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `tripcodes` (
  `password_hash` CHAR(64) NOT NULL,
  `tripcode` VARCHAR(16) NOT NULL,
  PRIMARY KEY (`password_hash`),
  UNIQUE KEY `uniq_tripcode` (`tripcode`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


CREATE TABLE IF NOT EXISTS `archives` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `board_uri` VARCHAR(32) NOT NULL,
  `thread_id` INT UNSIGNED NOT NULL,
  `archived_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `archived_by` VARCHAR(32) NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_archives_board_tid` (`board_uri`, `thread_id`),
  KEY `idx_archives_time` (`archived_at`),
  CONSTRAINT `fk_archives_board` FOREIGN KEY (`board_uri`) REFERENCES `boards` (`board_uri`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `offenses` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `ip` VARCHAR(64) NOT NULL,
  `board_uri` VARCHAR(32) NULL DEFAULT NULL,
  `reason` VARCHAR(255) NOT NULL DEFAULT '',
  `expiration` DATETIME NULL DEFAULT NULL,
  `applied_by` VARCHAR(32) NULL DEFAULT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_offenses_ip` (`ip`, `created_at`),
  KEY `idx_offenses_board` (`board_uri`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `post_stats` (
  `stat_hour` DATETIME NOT NULL,
  `post_count` INT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`stat_hour`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `mime_thumbs` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `mime` VARCHAR(64) NOT NULL,
  `filename` VARCHAR(255) NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uniq_mime_thumbs_mime` (`mime`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `languages` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `header_values_json` JSON NOT NULL,
  `front_end_path` VARCHAR(255) NOT NULL DEFAULT '',
  `language_pack_path` VARCHAR(255) NOT NULL DEFAULT '',
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `account_tokens` (
  `token_hash` CHAR(64) NOT NULL,
  `user_login` VARCHAR(32) NOT NULL,
  `token_type` ENUM('recovery', 'confirm') NOT NULL,
  `expires_at` DATETIME NOT NULL,
  `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token_hash`),
  KEY `idx_account_tokens_login` (`user_login`, `token_type`),
  KEY `idx_account_tokens_exp` (`expires_at`),
  CONSTRAINT `fk_account_tokens_user` FOREIGN KEY (`user_login`) REFERENCES `users` (`login`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET FOREIGN_KEY_CHECKS = 1;
