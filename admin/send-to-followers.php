<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

$file = basename((string)($_POST['file'] ?? ''));
$returnTo = $file !== ''
    ? bms_admin_url('edit.php?type=published&file=' . rawurlencode($file))
    : bms_admin_url('content.php?status=published');

$page = $file !== '' ? bms_find_database_content_by_markdown_path('published', $file) : null;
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
    bms_flash('Your fediverse followers already received “' . (string)($page['title'] ?? 'this post') . '”. Nothing was sent again.', 'warning');
    bms_redirect($returnTo);
}

try {
    bms_activitypub_send_post_as_new((int)($page['post_id'] ?? 0));
    bms_flash('“' . (string)($page['title'] ?? 'Stream post') . '” is queued for your fediverse followers as a new post.', 'success');
} catch (Throwable $e) {
    bms_log_admin_exception('send-to-followers', $e);

    bms_admin_flash_exception($e, 'The post could not be sent to your fediverse followers. Please try again.');
}

bms_redirect($returnTo);
