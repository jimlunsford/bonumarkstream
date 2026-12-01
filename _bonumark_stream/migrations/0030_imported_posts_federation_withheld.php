<?php
return [
    "ALTER TABLE `{{prefix}}posts` ADD COLUMN `federation_withheld` TINYINT(1) NOT NULL DEFAULT 0 AFTER `pinned_at`",
];
