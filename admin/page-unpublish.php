<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
bms_require_login();
bms_require_capability('manage_pages');
bms_verify_csrf();
// The form names the published Page by its id (Work 65F); a form from a
// page opened before names it by its file.
$postId = bms_request_content_id($_POST, 'post_id');
$file = basename((string)($_POST['file'] ?? ''));
try {
    $page = bms_admin_request_content($postId, ['pages/published'], 'pages/published', $file);
    if (!$page) {
        throw new RuntimeException('Published page not found.');
    }
    $file = (string)$page['filename'];
    bms_require_content_file_access('pages/published', $file, 'publish_content', $page);
    $draft = bms_database_content_page_for_status($page, 'draft', 'page');
    $draftFile = bms_database_content_filename_for_page($draft);
    if (bms_find_database_content_by_slug_status((string)$draft['slug'], 'draft', 'page')) {
        throw new RuntimeException('A draft page already uses this slug.');
    }
    // The published Page is kept as a revision, as unpublishing a Stream Post keeps one.
    bms_update_existing_page($page, $draft, 'pages/drafts', $draftFile, true);
    bms_flash('Moved page “' . $draft['title'] . '” back to drafts.', 'success');
    bms_redirect(bms_admin_content_edit_url($page));
} catch (Throwable $e) {
    bms_log_admin_exception('page-unpublish', $e);

    bms_admin_flash_exception($e, 'Unpublish failed. Please try again.');
    bms_redirect(bms_admin_url('pages.php'));
}
