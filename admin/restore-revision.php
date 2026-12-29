<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
bms_require_login();
bms_verify_csrf();

$id = (int)($_POST['revision_id'] ?? 0);
$mode = (string)($_POST['restore_mode'] ?? 'draft');
$isPage = false;

/**
 * The editor of the post a restore wrote, by its id (Work 65F): the one post
 * of its type with its slug in $status, which the address by file named.
 */
function bms_restored_revision_editor_url(array $page, string $status, bool $isPage): string
{
    $postId = (int)($page['post_id'] ?? 0);
    if ($postId < 1) {
        $restored = bms_find_database_content_by_slug_status((string)($page['slug'] ?? ''), $status, $isPage ? 'page' : 'stream');
        $postId = (int)($restored['post_id'] ?? 0);
    }
    $editor = $isPage ? 'page-edit.php' : 'edit.php';
    return $postId > 0
        ? bms_admin_url($editor . '?id=' . $postId)
        : bms_admin_url($editor . '?type=' . urlencode($status) . '&file=' . urlencode((string)($page['filename'] ?? '')));
}

try {
    $revision = bms_get_revision($id);
    if (!$revision) {
        throw new RuntimeException('Revision not found.');
    }
    bms_require_revision_access($revision);
    // A Page's revision opens the Page editor; a Stream Post's, the post editor.
    $isPage = bms_revision_post_type($revision) === 'page';

    if ($mode === 'current') {
        $page = bms_restore_revision_over_current($id);
        $restoredStatus = (string)($page['restored_status'] ?? 'draft');
        $type = in_array($restoredStatus, ['published', 'scheduled'], true) ? $restoredStatus : 'draft';
        $what = $isPage ? ($type === 'published' ? 'published page' : 'draft page') : ($type === 'published' ? 'published stream post' : ($type === 'scheduled' ? 'scheduled stream post' : 'draft'));
        bms_flash('Revision restored over the current ' . $what . ': “' . bms_stream_listed_title($page) . '”.', 'success');
        // A Page that was never public can have another address now, as after a save.
        $slugBefore = (string)($page['slug_before'] ?? $page['slug']);
        $menuNote = $isPage && $slugBefore !== (string)$page['slug'] ? bms_navigation_page_change_note($slugBefore, $type, (string)$page['slug']) : '';
        if ($menuNote !== '') {
            bms_flash($menuNote, 'warning');
        }
        bms_redirect(bms_restored_revision_editor_url($page, $type, $isPage));
    }

    $page = bms_restore_revision_as_draft($id);
    bms_flash('Revision restored as a new ' . ($isPage ? 'draft page' : 'draft') . ': “' . bms_stream_listed_title($page) . '”. Review it before publishing.', 'success');
    bms_redirect(bms_restored_revision_editor_url($page, 'draft', $isPage));
} catch (Throwable $e) {
    bms_log_admin_exception('restore-revision', $e);

    bms_admin_flash_exception($e, 'Revision restore failed. Please try again.');
    bms_redirect(bms_admin_url('revisions.php' . ($isPage ? '?type=page' : '')));
}
