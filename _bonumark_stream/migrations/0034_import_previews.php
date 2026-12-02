<?php
// Import previews live in the database, one row per prepared item and per
// media library file, so creating, paging through, and confirming a preview
// of any size reads and writes a bounded number of rows at a time. See
// _bonumark_stream/app/import-preview.php.
return [
    "CREATE TABLE IF NOT EXISTS `{{prefix}}import_previews` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `token` CHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      `user_id` BIGINT UNSIGNED NULL,
      `format_version` SMALLINT UNSIGNED NOT NULL,
      `state` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'preparing',
      `filename` VARCHAR(255) NOT NULL DEFAULT '',
      `importer` VARCHAR(100) NOT NULL DEFAULT '',
      `item_count` INT UNSIGNED NOT NULL DEFAULT 0,
      `problem_count` INT UNSIGNED NOT NULL DEFAULT 0,
      `media_count` INT UNSIGNED NOT NULL DEFAULT 0,
      `next_position` INT UNSIGNED NOT NULL DEFAULT 1,
      `details_json` LONGTEXT NULL,
      `restore_json` LONGTEXT NULL,
      `progress_json` LONGTEXT NULL,
      `created_at` DATETIME NOT NULL,
      `updated_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `token` (`token`),
      KEY `user_id` (`user_id`),
      KEY `updated_at` (`updated_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `{{prefix}}import_preview_items` (
      `preview_id` BIGINT UNSIGNED NOT NULL,
      `position` INT UNSIGNED NOT NULL,
      `content_type` VARCHAR(10) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT 'stream',
      `slug` VARCHAR(190) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
      `label` VARCHAR(255) NOT NULL DEFAULT '',
      `item_json` LONGTEXT NOT NULL,
      `problems` TEXT NULL,
      `has_problems` TINYINT(1) NOT NULL DEFAULT 0,
      `status` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
      `post_id` BIGINT UNSIGNED NULL,
      `result` TEXT NULL,
      PRIMARY KEY (`preview_id`, `position`),
      KEY `preview_slug` (`preview_id`, `content_type`, `slug`),
      KEY `preview_problems` (`preview_id`, `has_problems`, `position`),
      KEY `preview_status` (`preview_id`, `status`, `position`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "CREATE TABLE IF NOT EXISTS `{{prefix}}import_preview_media` (
      `preview_id` BIGINT UNSIGNED NOT NULL,
      `position` INT UNSIGNED NOT NULL,
      `public_path` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      `item_json` LONGTEXT NOT NULL,
      `status` VARCHAR(20) CHARACTER SET ascii COLLATE ascii_bin NULL,
      `restored_path` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NULL,
      PRIMARY KEY (`preview_id`, `position`),
      KEY `preview_path` (`preview_id`, `public_path`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
