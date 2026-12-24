<?php
require_once __DIR__ . '/_bonumark_stream/app/functions.php';
bms_answer_public_route('comments', static function (): void {
    require_once __DIR__ . '/_bonumark_stream/app/routes.php';
    bms_handle_comments_route();
});
