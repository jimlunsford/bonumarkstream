<?php
// The installed-app colors default to black (#000000), the Admin background,
// instead of blue-gray. A stored theme color or background color that still
// equals its old default, #111827 or #0f172a in any letter case, becomes
// #000000. Any other value stays as it is. Repeating it changes nothing more.
return [
    "UPDATE `{{prefix}}settings` SET `setting_value` = '#000000', `updated_at` = NOW() WHERE `setting_key` = 'pwa_theme_color' AND CAST(LOWER(`setting_value`) AS BINARY) = '#111827'",
    "UPDATE `{{prefix}}settings` SET `setting_value` = '#000000', `updated_at` = NOW() WHERE `setting_key` = 'pwa_background_color' AND CAST(LOWER(`setting_value`) AS BINARY) = '#0f172a'",
];
