<?php
// Pages keep revisions. Each revision now records the type of the post it
// was saved from, 'stream' for a Stream Post and 'page' for a Page, so a
// Page's revisions are listed, compared, and restored as a Page's, apart
// from a Stream Post's under the same slug. Pages kept no revisions before
// this migration, so every revision already stored is a Stream Post's and
// gets 'stream', the column's default. The key lists one type's revisions
// by slug. A column or key that is already there counts as added, so the
// statements are safe to repeat after a partial failure.
return [
    "ALTER TABLE `{{prefix}}revisions` ADD COLUMN `post_type` VARCHAR(20) NOT NULL DEFAULT 'stream' AFTER `post_id`",
    "ALTER TABLE `{{prefix}}revisions` ADD KEY `post_type_slug` (`post_type`, `slug`)",
];
