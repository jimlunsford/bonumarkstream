<?php
// Each post's place in the Stream order, stored on its row and indexed, so
// a list reads its page in that order without sorting the archive. See
// _bonumark_stream/app/stream-sort-key.php. The PHP step
// migrations/php/0033_posts_stream_order_fill.php fills the columns.
return [
    // sort_file takes up to 1,020 bytes of a key, which only the DYNAMIC and
    // COMPRESSED row formats allow. A posts table an older server created as
    // COMPACT or REDUNDANT is rebuilt as DYNAMIC; any other is left as it is.
    // The rebuild copies every row, and a zero date an older server stored
    // would stop it under a strict SQL mode, so it runs without one.
    "SET @bms_row_format_sql = COALESCE((SELECT IF(LOWER(ROW_FORMAT) IN ('compact', 'redundant'), 'ALTER TABLE `{{prefix}}posts` ROW_FORMAT=DYNAMIC', 'DO 0') FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{{prefix}}posts'), 'DO 0')",
    "SET @bms_sql_mode = @@SESSION.sql_mode",
    "SET SESSION sql_mode = ''",
    "PREPARE bms_row_format FROM @bms_row_format_sql",
    "EXECUTE bms_row_format",
    "DEALLOCATE PREPARE bms_row_format",
    "SET SESSION sql_mode = @bms_sql_mode",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `sort_time` BIGINT NULL",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `sort_file` VARBINARY(1020) NULL",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `sort_tie` BIGINT NULL",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `in_sitemap` TINYINT(1) NULL",
    // Lists read in the stored order once stream_order exists, and fill the
    // place of any post that has none before they read.
    "ALTER TABLE `{{prefix}}posts` ADD KEY `stream_order_all` (`post_type`, `sort_time`, `sort_file`, `sort_tie`, `id`, `status`)",
    "ALTER TABLE `{{prefix}}posts` ADD KEY `stream_order` (`post_type`, `status`, `sort_time`, `sort_file`, `sort_tie`, `id`, `in_sitemap`)",
];
