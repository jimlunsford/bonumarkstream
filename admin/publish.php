<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

// The form names the draft or scheduled post by its id (Work 65F); a form
// from a page opened before names it by its file.
$postId = bms_request_content_id($_POST, 'post_id');
$file = basename($_POST['file'] ?? '');
$return = (string)($_POST['return'] ?? 'edit');
$type = (string)($_POST['type'] ?? 'draft');
$section = $type === 'scheduled' ? 'scheduled' : 'drafts';
if ($postId > 0) {
    $page = bms_find_database_content_by_id($postId, ['drafts', 'scheduled']);
    if (is_array($page)) {
        $section = (string)$page['section'];
        $file = (string)$page['filename'];
    }
} else {
    $page = bms_find_database_content_by_markdown_path($section, $file);
    if (!$page && $section !== 'scheduled') {
        $scheduledPage = bms_find_database_content_by_markdown_path('scheduled', $file);
        if (is_array($scheduledPage)) {
            $section = 'scheduled';
            $page = $scheduledPage;
        }
    }
}
// An unknown post reaches bms_publish_file(), which says it was not found.
bms_require_content_file_access($section, $file, 'publish_content', is_array($page) ? $page : []);
try {
    $original = $page;
    $page = bms_publish_file($file, is_array($page) ? $page : null);
    bms_clear_submitted_autosave($file, (int)($page['post_id'] ?? 0));
    bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''), $file, (int)($page['post_id'] ?? 0));
    bms_flash('Published “' . bms_stream_listed_title($page) . '”. The stream post is live.', 'success');
    bms_settle_markdown_folder_files([$original]);

    if ($return === 'content') {
        bms_redirect(bms_admin_url('content.php?status=published'));
    }

    if ($return === 'view') {
        bms_redirect(bms_stream_url_for_post($page));
    }

    bms_redirect(bms_admin_content_edit_url($page));
} catch (Throwable $e) {
    bms_log_admin_exception('publish', $e);

    bms_admin_flash_exception($e, 'Publish failed. Please try again.');
    bms_redirect(bms_admin_url('content.php?status=' . ($section === 'scheduled' ? 'scheduled' : 'draft')));
}
