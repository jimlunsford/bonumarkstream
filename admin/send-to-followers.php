<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

// The form names the published post by its id (Work 65F); a form from a
// page opened before names it by its file. The owner goes back to the post's
// editor.
$postId = bms_request_content_id($_POST, 'post_id');
$file = basename((string)($_POST['file'] ?? ''));
$page = $postId > 0 || $file !== '' ? bms_admin_request_content($postId, ['published'], 'published', $file) : null;
if (is_array($page)) {
    $file = (string)$page['filename'];
    $returnTo = bms_admin_content_edit_url($page);
} elseif ($postId > 0) {
    $file = '';
    $returnTo = bms_admin_url('edit.php?id=' . $postId);
} else {
    $returnTo = $file !== ''
        ? bms_admin_url('edit.php?type=published&file=' . rawurlencode($file))
        : bms_admin_url('content.php?status=published');
}
bms_require_content_file_access('published', $file, 'publish_content', is_array($page) ? $page : []);

if (!is_array($page) || !bms_is_stream_post($page)) {
    bms_flash('Only a published Stream Post can be sent to your fediverse followers.', 'error');
    bms_redirect($returnTo);
}
if (!bms_activitypub_records_publications()) {
    bms_flash('ActivityPub is not sending posts right now. Turn it on, or resume it, under ActivityPub first.', 'error');
    bms_redirect($returnTo);
}
if (bms_activitypub_post_federation_status($page) !== 'withheld') {
    bms_flash('Your fediverse followers already received “' . (bms_stream_listed_title($page) ?: 'this post') . '”. Nothing was sent again.', 'warning');
    bms_redirect($returnTo);
}

try {
    bms_activitypub_send_post_as_new((int)($page['post_id'] ?? 0));
    bms_flash('“' . (bms_stream_listed_title($page) ?: 'Stream post') . '” is queued for your fediverse followers as a new post.', 'success');
} catch (Throwable $e) {
    bms_log_admin_exception('send-to-followers', $e);

    bms_admin_flash_exception($e, 'The post could not be sent to your fediverse followers. Please try again.');
}

bms_redirect($returnTo);
