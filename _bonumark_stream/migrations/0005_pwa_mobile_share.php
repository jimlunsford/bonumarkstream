<?php
return [
"INSERT INTO `{{prefix}}settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('pwa_enabled', '1', NOW()) ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`",
"INSERT INTO `{{prefix}}settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('pwa_share_target_enabled', '1', NOW()) ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`",
"INSERT INTO `{{prefix}}settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('pwa_theme_color', '#000000', NOW()) ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`",
"INSERT INTO `{{prefix}}settings` (`setting_key`, `setting_value`, `updated_at`) VALUES ('pwa_background_color', '#000000', NOW()) ON DUPLICATE KEY UPDATE `setting_value` = `setting_value`"
];
