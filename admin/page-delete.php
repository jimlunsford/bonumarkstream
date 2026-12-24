<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
bms_require_login();
bms_require_capability('manage_pages');
bms_verify_csrf();
// The form names the Page by its id (Work 65F) and the status it was shown
// in; a form from a page opened before names it by that status and its file.
$postId = bms_request_content_id($_POST, 'post_id');
$type = (string)($_POST['type'] ?? 'draft');
$type = $type === 'published' ? 'published' : 'draft';
$file = basename((string)($_POST['file'] ?? ''));
$section = $type === 'published' ? 'pages/published' : 'pages/drafts';
try {
    $page = bms_admin_request_content($postId, [$section], $section, $file);
    if (!$page) {
        throw new RuntimeException('Page not found.');
    }
    $file = (string)$page['filename'];
    bms_require_content_file_access($section, $file, 'edit_content', $page);
    $originalStatus = $section === 'pages/published' ? 'published' : 'draft';
    $trashFile = date('Ymd-His') . '-page-' . $originalStatus . '-' . $file;
    bms_move_page_to_trash($page, $originalStatus, $file, $trashFile);
    bms_flash('Moved page “' . ($page['title'] ?? 'Untitled Page') . '” to trash.', 'success');
    $menuNote = bms_navigation_page_change_note((string)$page['slug'], 'trash');
    if ($menuNote !== '') {
        bms_flash($menuNote, 'info');
    }
} catch (Throwable $e) {
    bms_log_admin_exception('page-delete', $e);

    bms_admin_flash_exception($e, 'Move to trash failed. Please try again.');
}
bms_redirect(bms_admin_url('pages.php'));
