<?php
require_once __DIR__ . '/_bonumark_stream/app/functions.php';
bms_answer_public_route('profile', static function (): void {
    require_once __DIR__ . '/_bonumark_stream/app/routes.php';
    bms_handle_profile_route();
});
