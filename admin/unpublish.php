<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

// The form names the published post by its id (Work 65F); a form from a
// page opened before names it by its file.
$postId = bms_request_content_id($_POST, 'post_id');
$file = basename($_POST['file'] ?? '');
$page = null;
if ($postId > 0) {
    $page = bms_find_database_content_by_id($postId, ['published']);
    $file = is_array($page) ? (string)$page['filename'] : '';
}
bms_require_content_file_access('published', $file, 'publish_content');
try {
    if ($postId > 0 && $page === null) {
        throw new RuntimeException('Published stream post not found.');
    }
    $original = $page ??= bms_find_database_content_by_markdown_path('published', $file);
    $page = bms_unpublish_file($file, $page);
    bms_flash('Moved “' . bms_stream_listed_title($page) . '” back to drafts. The public stream post was removed.' . bms_activitypub_withdrawal_notice([(int)($page['post_id'] ?? 0)]), 'success');
    bms_settle_markdown_folder_files([$original]);
    bms_redirect(bms_admin_url('content.php?status=draft'));
} catch (Throwable $e) {
    bms_log_admin_exception('unpublish', $e);

    bms_admin_flash_exception($e, 'Move to drafts failed. Please try again.');
    bms_redirect(bms_admin_url('content.php?status=published'));
}
