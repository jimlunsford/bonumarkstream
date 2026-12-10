<?php
// One store for every rate limit.
//
// Each rate limit records its hits in throttle_hits and counts them there
// over its sliding window; see _bonumark_stream/app/throttle.php. A hit
// keeps up to three salted key hashes in fixed places, never an address,
// and the time after which no limit reads it.
//
// The tables earlier versions kept attempts in are removed. Their rows
// counted only within windows of a day at most, and nothing reads them from
// this release on. Every statement is safe to repeat after a partial failure.
return [
    "CREATE TABLE IF NOT EXISTS `{{prefix}}throttle_hits` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `bucket` VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      `key_one` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      `key_two` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
      `key_three` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL DEFAULT '',
      `succeeded` TINYINT(1) NOT NULL DEFAULT 0,
      `hit_at` DATETIME NOT NULL,
      `expires_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      KEY `bucket_key_one` (`bucket`, `key_one`, `hit_at`),
      KEY `bucket_key_two` (`bucket`, `key_two`, `hit_at`),
      KEY `bucket_key_three` (`bucket`, `key_three`, `hit_at`),
      KEY `expires_at` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    "DROP TABLE IF EXISTS `{{prefix}}login_attempts`",
    "DROP TABLE IF EXISTS `{{prefix}}password_reset_attempts`",
    "DROP TABLE IF EXISTS `{{prefix}}email_verification_attempts`",
    "DROP TABLE IF EXISTS `{{prefix}}api_rate_limit_attempts`",
    "DROP TABLE IF EXISTS `{{prefix}}stream_like_attempts`",
];
