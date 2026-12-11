<?php
// A share sent while signed out waits here for its sender to sign in.
//
// The mobile share target starts no session for a sender who is signed
// out, so their share is kept in pending_shares behind a one-time token,
// which the sign-in page carries back to the share target; see
// bms_share_target_hold() in _bonumark_stream/app/pwa.php. A row holds what
// the share target accepts, cleaned: a title of up to 300 characters, text
// of up to 10,000, and a web address of up to 2,048. It keeps the SHA-256
// hash of its token, never the token, and the time it expires, 15 minutes
// after it was made. Taking it after sign-in deletes it, and each share
// request deletes the rows that have expired. The statement is safe to
// repeat after a partial failure.
return [
    "CREATE TABLE IF NOT EXISTS `{{prefix}}pending_shares` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `token_hash` CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
      `title` VARCHAR(300) NOT NULL DEFAULT '',
      `body_text` TEXT NOT NULL,
      `url` VARCHAR(2048) NOT NULL DEFAULT '',
      `created_at` DATETIME NOT NULL,
      `expires_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `token_hash` (`token_hash`),
      KEY `expires_at` (`expires_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
];
