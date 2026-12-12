<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
require_once __DIR__ . '/../_bonumark_stream/app/editor.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_pages');

$type = (string)($_GET['type'] ?? $_POST['type'] ?? 'draft');
$type = $type === 'published' ? 'published' : 'draft';
$section = $type === 'published' ? 'pages/published' : 'pages/drafts';
$file = basename((string)($_GET['file'] ?? $_POST['file'] ?? ''));
$page = null;
if ($file !== '') {
    $page = bms_find_database_content_by_markdown_path($section, $file);
}
if ($file === '' || !$page) {
    bms_admin_error_page('Page not found', 'The requested page content record could not be found.', 404, [
        ['label' => 'All Pages', 'href' => bms_admin_url('pages.php'), 'style' => 'primary'],
    ]);
}
bms_require_content_file_access($section, $file, 'edit_content', $page);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $submitAction = (string)($_POST['stream_submit_action'] ?? $_POST['page_submit_action'] ?? 'save');
    $currentStatus = $section === 'pages/published' ? 'published' : 'draft';
    $targetStatus = $currentStatus === 'draft' && $submitAction === 'publish' ? 'published' : $currentStatus;
    $targetSection = bms_page_status_section($targetStatus);
    $raw = bms_build_page_markdown_from_request($targetStatus, (string)($page['slug'] ?? ''));
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    if (trim((string)($_POST['page_title'] ?? '')) === '') {
        bms_flash('Page title is required.', 'error');
        bms_redirect(bms_admin_url('page-edit.php?type=' . urlencode($type) . '&file=' . urlencode($file)));
    }
    if (trim((string)($_POST['body_markdown'] ?? '')) === '') {
        bms_flash('Page body cannot be empty.', 'error');
        bms_redirect(bms_admin_url('page-edit.php?type=' . urlencode($type) . '&file=' . urlencode($file)));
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
            bms_flash('Confirm the live URL change before saving this published page.', 'warning');
            bms_redirect(bms_admin_url('page-edit.php?type=published&file=' . urlencode($file)));
        }
        // The Page as it stood is kept as a revision, as a Stream Post's save keeps one.
        bms_update_existing_page($page, $updatedPage, $targetSection, $newFilename, true);
        bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''));
        bms_clear_submitted_autosave($file);
        $folderFile = bms_markdown_folder_file_after_save($page, 'Page');
        if ($targetStatus === 'published') {
            $message = $currentStatus === 'published'
                ? 'Updated page. “' . $updatedPage['title'] . '” is current through dynamic rendering.'
                : 'Page published. “' . $updatedPage['title'] . '” is live through dynamic rendering.';
            bms_flash($message, 'success');
        } else {
            bms_flash('Draft page saved. “' . $updatedPage['title'] . '” is ready to preview or publish.', 'success');
        }
        if ($folderFile !== null) {
            bms_flash($folderFile['message'], $folderFile['type']);
        }
        bms_redirect(bms_admin_url('page-edit.php?type=' . ($targetStatus === 'published' ? 'published' : 'draft') . '&file=' . urlencode($newFilename)));
    } catch (Throwable $e) {
        bms_log_admin_exception('page-edit', $e);
        bms_admin_flash_exception($e, 'Save failed. Please try again.');
        bms_redirect(bms_admin_url('page-edit.php?type=' . urlencode($type) . '&file=' . urlencode($file)));
    }
}

bms_admin_header('Edit Page', [
    ['label' => 'Back to Pages', 'href' => bms_admin_url('pages.php'), 'style' => 'secondary'],
    bms_editor_screen_controls_action('page', true),
]);
?>
<section class="editor-panel editor-composer-panel">
  <form id="stream-editor-form" method="post" class="editor-form editor-layout-form">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="content_kind" value="page">
    <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="file" value="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>">
    <div class="editor-workspace">
      <div class="editor-primary-column">
        <?php bms_page_title_fields($page); ?>
        <?php bms_dual_editor((string)($page['body'] ?? '')); ?>
      </div>
      <aside class="editor-sidebar-column">
        <?php bms_publish_sidebar($section, $section === 'pages/published' ? 'Save' : 'Save Draft', '', ['mode' => 'edit', 'content_type' => 'page', 'file' => $file, 'page' => $page]); ?>
        <?php bms_page_url_fields($page, $section); ?>
        <?php bms_page_settings_fields($page); ?>
        <?php bms_stream_revision_fields($page); ?>
      </aside>
    </div>
  </form>
  <?php bms_editor_mobile_action_bar($section, $section === 'pages/published' ? 'Save' : 'Save Draft', [
      'mode' => 'edit',
      'content_type' => 'page',
      'file' => $file,
      'page' => $page,
  ]); ?>
  <div class="editor-hidden-action-forms" aria-hidden="true">
    <?php if ($section !== 'pages/published'): ?>
      <form id="publish-draft-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('page-publish.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="file" value="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>">
      </form>
    <?php else: ?>
      <form id="unpublish-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('page-unpublish.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="file" value="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>">
      </form>
    <?php endif; ?>
    <form id="trash-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('page-delete.php'), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="file" value="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>">
    </form>
  </div>
</section>
<?php bms_editor_script_tag(); ?>
<?php bms_admin_footer(); ?>
