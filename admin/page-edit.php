<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
require_once __DIR__ . '/../_bonumark_stream/app/editor.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_pages');

// The Page editor's address names the Page by its id (Work 65F), as the
// Stream Post editor's does: its form also sends the status it was opened
// in and which version it was opened on, and an address or a form with the
// section and the file still works.
$postId = bms_request_content_id($_GET);
$requestedType = $_GET['type'] ?? $_POST['type'] ?? null;
$type = (string)($requestedType ?? 'draft');
$type = $type === 'published' ? 'published' : 'draft';
$section = $type === 'published' ? 'pages/published' : 'pages/drafts';
$file = basename((string)($_GET['file'] ?? $_POST['file'] ?? ''));
$anyStatus = $requestedType === null || bms_request_text($_POST, 'content_hash') !== '';
$page = bms_admin_request_content($postId, $anyStatus ? ['pages/drafts', 'pages/published'] : [$section], $section, $file);
if (!$page) {
    bms_admin_error_page(...(bms_editor_trashed_page($postId, true) ?: ['Page not found', 'The requested page content record could not be found.', 404, [
        ['label' => 'All Pages', 'href' => bms_admin_url('pages.php'), 'style' => 'primary'],
    ]]));
}
$postId = (int)$page['post_id'];
$section = (string)$page['section'];
$type = $section === 'pages/published' ? 'published' : 'draft';
$file = (string)$page['filename'];
$editUrl = bms_admin_url('page-edit.php?id=' . $postId);
bms_require_content_file_access($section, $file, 'edit_content', $page);
bms_admin_redirect_to_content_id('page-edit.php', $postId);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    // A refused save comes back with everything that was typed.
    $refuse = static function (string $message, string $type = 'error') use ($editUrl, $page): never {
        bms_editor_refuse($editUrl, $page, $message, $type);
    };
    if (!bms_editor_form_is_current($page)) {
        bms_editor_refuse($editUrl, $page, '', 'warning', true);
    }
    $submitAction = (string)($_POST['stream_submit_action'] ?? $_POST['page_submit_action'] ?? 'save');
    $currentStatus = $section === 'pages/published' ? 'published' : 'draft';
    $targetStatus = $currentStatus === 'draft' && $submitAction === 'publish' ? 'published' : $currentStatus;
    $targetSection = bms_page_status_section($targetStatus);
    $raw = bms_build_page_markdown_from_request($targetStatus, $page);
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    if (trim((string)($_POST['page_title'] ?? '')) === '') {
        $refuse('Page title is required.');
    }
    if (trim((string)($_POST['body_markdown'] ?? '')) === '') {
        $refuse('Page body cannot be empty.');
    }
    try {
        $updatedPage = bms_parse_markdown_string($raw);
        $newFilename = $updatedPage['slug'] . '.md';
        $oldSlug = bms_slugify((string)($page['slug'] ?? pathinfo($file, PATHINFO_FILENAME)));
        $newSlug = bms_slugify((string)($updatedPage['slug'] ?? pathinfo($newFilename, PATHINFO_FILENAME)));
        $sameRecord = $oldSlug === $newSlug && $targetSection === $section;
        if (!$sameRecord && bms_find_database_content_by_slug_status($newSlug, $targetStatus, 'page')) {
            throw new RuntimeException('Another page already uses this slug.');
        }
        if ($section === 'pages/published' && $oldSlug !== $newSlug && empty($_POST['confirm_slug_change'])) {
            $refuse('Confirm the live URL change before saving this published page.', 'warning');
        }
        // The Page as it stood is kept as a revision, as a Stream Post's save keeps one.
        bms_update_existing_page($page, $updatedPage, $targetSection, $newFilename, true);
        bms_editor_note_saved($postId);
        bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''), $file, $postId);
        bms_clear_submitted_autosave($file, $postId);
        $folderFile = bms_markdown_folder_file_after_save($page, 'Page');
        if ($targetStatus === 'published') {
            $message = $currentStatus === 'published'
                ? 'Updated page. “' . $updatedPage['title'] . '” is current through dynamic rendering.'
                : 'Page published. “' . $updatedPage['title'] . '” is live through dynamic rendering.';
            bms_flash($message, 'success');
        } else {
            bms_flash('Draft page saved. “' . $updatedPage['title'] . '” is ready to preview or publish.', 'success');
        }
        $menuNote = $oldSlug !== $newSlug ? bms_navigation_page_change_note($oldSlug, $targetStatus, $newSlug) : '';
        if ($menuNote !== '') {
            bms_flash($menuNote, 'warning');
        }
        if ($folderFile !== null) {
            bms_flash($folderFile['message'], $folderFile['type']);
        }
        bms_redirect($editUrl);
    } catch (Throwable $e) {
        bms_log_admin_exception('page-edit', $e);
        // Another action changed the Page at the same moment.
        $now = $e instanceof BmsStreamPostChanged ? bms_find_database_content_by_id($postId, ['pages/drafts', 'pages/published']) : null;
        if ($now !== null && bms_request_text($_POST, 'content_hash') !== '') {
            bms_editor_refuse($editUrl, $now, '', 'warning', true);
        }
        $refuse(bms_admin_exception_message($e, 'Save failed. Please try again.'));
    }
}

bms_editor_resume_from_trash($editUrl, $postId);
$page = bms_editor_with_refused($page);
$saveLabel = $section === 'pages/published' ? 'Save' : 'Save Draft';

// The editor goes out whole or not at all: half of it, saved, would drop what the other half held.
ob_start();
bms_admin_header('Edit Page', [
    ['label' => 'Back to Pages', 'href' => bms_admin_url('pages.php'), 'style' => 'secondary'],
    bms_editor_screen_controls_action('page', true),
]);
bms_editor_changed_notice($page, $saveLabel);
?>
<section class="editor-panel editor-composer-panel">
  <form id="stream-editor-form" method="post" class="editor-form editor-layout-form" data-editor-file="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>" data-editor-post-created="<?= htmlspecialchars((string)($page['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"<?= isset($page['typed']) ? ' data-editor-unsaved' : '' ?>>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="content_kind" value="page">
    <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="post_id" value="<?= $postId ?>">
    <input type="hidden" name="autosave_key" value="<?= htmlspecialchars(bms_editor_autosave_key($postId), ENT_QUOTES, 'UTF-8') ?>">
    <?= bms_editor_version_inputs($page) ?>
    <?= bms_page_as_made_inputs($page) ?>
    <div class="editor-workspace">
      <div class="editor-primary-column">
        <?php bms_page_title_fields($page); ?>
        <?php bms_dual_editor((string)($page['body'] ?? ''), $page); ?>
      </div>
      <aside class="editor-sidebar-column">
        <?php bms_publish_sidebar($section, $saveLabel, '', ['mode' => 'edit', 'content_type' => 'page', 'file' => $file, 'page' => $page]); ?>
        <?php bms_page_url_fields($page, $section); ?>
        <?php bms_page_settings_fields($page); ?>
        <?php bms_stream_revision_fields($page); ?>
      </aside>
    </div>
  </form>
  <?php bms_editor_mobile_action_bar($section, $saveLabel, [
      'mode' => 'edit',
      'content_type' => 'page',
      'file' => $file,
      'page' => $page,
  ]); ?>
  <div class="editor-hidden-action-forms" aria-hidden="true">
    <?php if ($section !== 'pages/published'): ?>
      <form id="publish-draft-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('page-publish.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_id" value="<?= $postId ?>">
      </form>
    <?php else: ?>
      <form id="unpublish-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('page-unpublish.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_id" value="<?= $postId ?>">
      </form>
    <?php endif; ?>
    <form id="trash-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('page-delete.php'), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="post_id" value="<?= $postId ?>">
    </form>
  </div>
</section>
<?php bms_editor_script_tag(); ?>
<?php bms_admin_footer(); ?>
