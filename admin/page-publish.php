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
    $page = bms_admin_request_content($postId, ['pages/drafts'], 'pages/drafts', $file);
    if (!$page) {
        throw new RuntimeException('Draft page not found.');
    }
    $file = (string)$page['filename'];
    bms_require_content_file_access('pages/drafts', $file, 'publish_content', $page);
    $published = bms_database_content_page_for_status($page, 'published', 'page');
    $publishedFile = bms_database_content_filename_for_page($published);
    if (bms_find_database_content_by_slug_status((string)$published['slug'], 'published', 'page')) {
        throw new RuntimeException('A published page already uses this slug.');
    }
    bms_update_existing_page($page, $published, 'pages/published', $publishedFile);
    bms_flash('Page published. “' . $published['title'] . '” is live through dynamic rendering.', 'success');
    bms_redirect(bms_admin_content_edit_url($page));
} catch (Throwable $e) {
    bms_log_admin_exception('page-publish', $e);

    bms_admin_flash_exception($e, 'Publish failed. Please try again.');
    bms_redirect(bms_admin_url('pages.php'));
}
