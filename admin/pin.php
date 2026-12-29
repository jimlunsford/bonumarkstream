<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

// The form names the published post by its id (Work 65F); a form from a
// page opened before names it by its file.
$postId = bms_request_content_id($_POST, 'post_id');
$file = basename((string)($_POST['file'] ?? ''));
$action = (string)($_POST['action'] ?? '');
$returnTo = bms_stream_safe_return_url((string)($_POST['return_to'] ?? ''));
if ($returnTo === '') {
    $returnTo = bms_admin_url('content.php?status=published');
}

try {
    if (!in_array($action, ['pin', 'unpin'], true) || ($postId < 1 && $file === '')) {
        throw new RuntimeException('Choose a published stream post to pin or unpin.');
    }

    $page = bms_admin_request_content($postId, ['published'], 'published', $file);
    if (is_array($page)) {
        $file = (string)$page['filename'];
    }
    bms_require_content_file_access('published', $file, 'publish_content', is_array($page) ? $page : []);
    if (!is_array($page) || !bms_is_stream_post($page)) {
        throw new RuntimeException('Only published stream posts can be pinned.');
    }

    $updated = bms_set_stream_post_pinned_state($file, $action === 'pin', $page);
    bms_flash(($action === 'pin' ? 'Pinned' : 'Unpinned') . ' “' . (bms_stream_listed_title($updated) ?: 'Stream post') . '”.', 'success');
} catch (Throwable $e) {
    bms_log_admin_exception('pin', $e);

    bms_admin_flash_exception($e, 'Pinned post update failed. Please try again.');
}

bms_redirect($returnTo);
