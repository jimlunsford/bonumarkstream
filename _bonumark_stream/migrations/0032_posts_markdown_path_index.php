<?php
return [
    "ALTER TABLE `{{prefix}}posts` ADD KEY `markdown_path_status` (`markdown_path`(190), `status`)",
    "ALTER TABLE `{{prefix}}posts` ADD KEY `slug_status` (`slug`, `status`)",
];
