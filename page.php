<?php
require_once __DIR__ . '/_bonumark_stream/app/functions.php';
bms_answer_public_route('page', static function (): void {
    require_once __DIR__ . '/_bonumark_stream/app/pages.php';
    bms_handle_page_route();
});
