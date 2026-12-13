<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/preview.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

// The preview's address names the Stream Post or Page by its id (Work 65F);
// an address with the section and the file goes to it.
$postId = bms_request_content_id($_GET);
$type = $_GET['type'] ?? 'draft';
$file = basename($_GET['file'] ?? '');
if ($type === 'page-published') {
    $section = 'pages/published';
} elseif ($type === 'page-draft') {
    $section = 'pages/drafts';
} else {
    $section = $type === 'published' ? 'published' : ($type === 'scheduled' ? 'scheduled' : 'drafts');
}

if ($postId < 1 && $file === '') {
    bms_admin_error_page('Content not found', 'The requested content record could not be found.', 404);
}

$page = bms_admin_request_content($postId, ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published'], $section, $file);

if (!$page) {
    bms_admin_error_page('Content not found', 'The requested database record could not be found.', 404);
}
$postId = (int)$page['post_id'];
$section = (string)$page['section'];
$file = (string)$page['filename'];
$isPagePreview = (string)$page['post_type'] === 'page';

if ($isPagePreview) {
    bms_require_capability('manage_pages');
} else {
    bms_require_content_file_access($section, $file, 'edit_content', $page);
}
bms_admin_redirect_to_content_id('preview.php', $postId);

header('X-Robots-Tag: noindex, nofollow', true);
$editUrl = bms_admin_content_edit_url($page);
$label = str_contains($section, 'published') ? 'Saved published database record' : ($section === 'scheduled' ? 'Saved scheduled database record' : 'Saved draft database record');
echo bms_admin_preview_document($page, $label, $editUrl);
exit;
