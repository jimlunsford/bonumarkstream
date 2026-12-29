<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

// The form names the post by its id (Work 65F) and the status it was shown
// in; a form from a page opened before names it by that status and its file.
$postId = bms_request_content_id($_POST, 'post_id');
$type = $_POST['type'] ?? 'draft';
$file = basename($_POST['file'] ?? '');
$type = in_array($type, ['published', 'scheduled', 'draft'], true) ? $type : 'draft';
$section = $type === 'published' ? 'published' : ($type === 'scheduled' ? 'scheduled' : 'drafts');
$page = null;
if ($postId > 0) {
    $page = bms_find_database_content_by_id($postId, [$section]);
    $file = is_array($page) ? (string)$page['filename'] : '';
}
bms_require_content_file_access($section, $file, 'edit_content');

try {
    if ($postId > 0 && $page === null) {
        throw new RuntimeException('Content record not found.');
    }
    $page = bms_delete_content_file($type, $file, $page);
    bms_flash('Moved “' . bms_stream_listed_title($page) . '” to Trash. You can restore it or delete it permanently later.' . ($type === 'published' ? bms_activitypub_withdrawal_notice([(int)($page['post_id'] ?? 0)]) : ''), 'success');
} catch (Throwable $e) {
    bms_log_admin_exception('delete', $e);

    bms_admin_flash_exception($e, 'Move to Trash failed. Please try again.');
}

bms_redirect(bms_admin_url('content.php'));
