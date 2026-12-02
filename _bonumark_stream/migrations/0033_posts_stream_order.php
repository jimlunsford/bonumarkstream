<?php
// Each post's place in the Stream order, stored on its row and indexed, so
// a list reads its page in that order without sorting the archive. See
// _bonumark_stream/app/stream-sort-key.php.
return [
    static function (PDO $pdo, string $prefix): void {
        bms_stream_sort_keys_prepare_table($pdo, $prefix);
    },
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `sort_time` BIGINT NULL",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `sort_file` VARBINARY(1020) NULL",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `sort_tie` BIGINT NULL",
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `in_sitemap` TINYINT(1) NULL",
    static function (PDO $pdo, string $prefix): void {
        bms_stream_sort_keys_migrate($pdo, $prefix);
    },
    // Lists use the keys once stream_order exists, so it comes last.
    "ALTER TABLE `{{prefix}}posts` ADD KEY `stream_order_all` (`post_type`, `sort_time`, `sort_file`, `sort_tie`, `id`, `status`)",
    "ALTER TABLE `{{prefix}}posts` ADD KEY `stream_order` (`post_type`, `status`, `sort_time`, `sort_file`, `sort_tie`, `id`, `in_sitemap`)",
];
