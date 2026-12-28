<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
bms_require_login();
bms_require_capability('manage_pages');
bms_verify_csrf();
// The form names the draft Page by its id (Work 65F); a form from a page
// opened before names it by its file.
$postId = bms_request_content_id($_POST, 'post_id');
$file = basename((string)($_POST['file'] ?? ''));
try {
    [$page, $published] = bms_page_move_to_status($postId, $file, 'published');
    bms_flash('Page published. “' . $published['title'] . '” is live through dynamic rendering.', 'success');
    bms_settle_markdown_folder_files([$page]);
    bms_redirect(bms_admin_content_edit_url($page));
} catch (Throwable $e) {
    bms_log_admin_exception('page-publish', $e);

    bms_admin_flash_exception($e, 'Publish failed. Please try again.');
    bms_redirect(bms_admin_url('pages.php'));
}
