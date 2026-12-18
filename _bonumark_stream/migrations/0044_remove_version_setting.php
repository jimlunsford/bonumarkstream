<?php
// Removes the setting `version`, which the installer stored up to v0.8.9:
// the version that installed the site. Nothing reads it, and an upgrade
// never changed it, so after one it named a version the site no longer ran.
// `fresh_install_baseline` keeps the same value under a name that says what
// it is, and stays. Nothing else changes, and repeating it changes nothing
// more.
return [
    "DELETE FROM `{{prefix}}settings` WHERE `setting_key` = 'version'",
];
