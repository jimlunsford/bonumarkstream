<?php
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/pages.php';

function bms_admin_preview_document(array $page, string $label = 'Preview', string $editUrl = ''): string
{
    $contentType = bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'stream'));
    $html = bms_with_public_preview_mode(static function () use ($contentType, $page): string {
        return $contentType === 'page' ? bms_render_page($page) : bms_render_public_content_page($page);
    });
    $labelSafe = htmlspecialchars($label, ENT_QUOTES, 'UTF-8');
    $editSafe = $editUrl !== '' ? htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') : '';
    // Only the bar is styled: admin-shell.css supplies the bar's color tokens
    // and admin-preview-bar.css its rules, so the theme page draws as it does
    // at its live permalink.
    $stylesheet = '<link rel="stylesheet" href="' . htmlspecialchars(bms_admin_asset_url('assets/admin-shell.css'), ENT_QUOTES, 'UTF-8') . '">'
        . '<link rel="stylesheet" href="' . htmlspecialchars(bms_admin_asset_url('assets/admin-preview-bar.css'), ENT_QUOTES, 'UTF-8') . '">';
    $bar = '<div class="bonumark-preview-bar"><div><strong>Bonumark Preview</strong> <span>' . $labelSafe . '</span></div>' . ($editSafe !== '' ? '<a href="' . $editSafe . '" target="_top">Back to Editor</a>' : '') . '</div>';

    if (stripos($html, '</head>') !== false) {
        $html = bms_html_replace_text('/<\/head>/i', $stylesheet . '</head>', $html);
    }
    if (preg_match('/<body\b[^>]*>/i', $html)) {
        $html = preg_replace_callback('/<body\b[^>]*>/i', static fn(array $body): string => $body[0] . $bar, $html, 1) ?? $html;
    } else {
        $html = $bar . $html;
    }
    return $html;
}

function bms_preview_current_page_from_request(): array
{
    $contentKind = (string)($_POST['content_kind'] ?? 'stream');
    if ($contentKind === 'page') {
        bms_require_capability('manage_pages');
    }
    $type = (string)($_POST['type'] ?? $_POST['stream_status'] ?? 'draft');
    $status = $type === 'published' ? 'published' : 'draft';
    $currentSlug = '';
    // The editor names the post it edits by id (Work 65F); an editor opened
    // before that names its file.
    $postId = bms_request_content_id($_POST, 'post_id');
    $file = basename((string)($_POST['file'] ?? ''));
    if ($postId > 0 || $file !== '') {
        $section = $contentKind === 'page' ? ($status === 'published' ? 'pages/published' : 'pages/drafts') : ($status === 'published' ? 'published' : 'drafts');
        $existing = bms_admin_request_content($postId, [$section], $section, $file);
        if ($existing) {
            $file = $postId > 0 ? (string)$existing['filename'] : $file;
            bms_require_content_file_access($section, $file, 'edit_content', $existing);
            $currentSlug = (string)($existing['slug'] ?? pathinfo($file, PATHINFO_FILENAME));
        }
    }

    // A scheduled post's editor sends the status it was opened in, which the
    // lookup above does not take.
    $stored = $existing ?? null;
    if (!$stored && $postId > 0 && $contentKind !== 'page') {
        $stored = bms_find_database_content_by_id($postId, ['scheduled']);
        if ($stored) {
            bms_require_content_file_access('scheduled', (string)$stored['filename'], 'edit_content', $stored);
        }
    }
    // The preview gives a saved post, or a Page, what its save would store
    // (bms_stream_prepare_saved_post_fields(), bms_page_prepare_saved_fields()).
    $raw = $contentKind === 'page'
        ? bms_build_page_markdown_from_request($status, $stored)
        : bms_build_markdown_from_request($status, $currentSlug, $stored);
    $page = bms_parse_markdown_string($raw);
    // A post the Remote API created keeps its mark here, as every save keeps
    // it, so its preview shows its images as the post will show them
    // (bms_content_with_media_names()).
    if ($stored && bms_content_is_remote_api_post($stored)) {
        $page['front_matter'] = ['remote_api' => '1'] + (is_array($page['front_matter'] ?? null) ? $page['front_matter'] : []);
    }
    return $page;
}
