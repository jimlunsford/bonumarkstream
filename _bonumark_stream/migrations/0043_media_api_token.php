<?php
// Each media item the Remote API stores records the token that stored it, so
// a token without media:read can embed only media it uploaded itself. Media
// uploaded in Admin, and media stored before this migration, record none. It
// changes no row. A column or key that is already there counts as added, so
// the statements are safe to repeat after a partial failure.
return [
    "ALTER TABLE `{{prefix}}media` ADD `api_token_id` BIGINT UNSIGNED NULL AFTER `uploaded_by`",
    "ALTER TABLE `{{prefix}}media` ADD KEY `api_token_id` (`api_token_id`)",
];
