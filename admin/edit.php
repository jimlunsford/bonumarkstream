<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/editor.php';
require_once __DIR__ . '/../_bonumark_stream/app/scheduler.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

// The editor's address names the post by its id (Work 65F). Its form also
// sends the status it was opened in: a post that has left that status since
// is not found, as a file in another section was not, unless the form says
// which version it was opened on: then the owner is told what happened to it
// (bms_editor_refuse()). An address with the section and the file still opens
// the post, and a form from such a page is still accepted.
$postId = bms_request_content_id($_GET);
$requestedType = $_GET['type'] ?? ($_POST['type'] ?? null);
$type = $requestedType ?? 'draft';
$type = in_array($type, ['draft', 'published', 'scheduled'], true) ? $type : 'draft';
$file = basename($_GET['file'] ?? ($_POST['file'] ?? ''));
$section = $type === 'published' ? 'published' : ($type === 'scheduled' ? 'scheduled' : 'drafts');

$anyStatus = $requestedType === null || bms_request_text($_POST, 'content_hash') !== '';
$page = bms_admin_request_content($postId, $anyStatus ? ['drafts', 'published', 'scheduled'] : [$section], $section, $file);
if (!$page) {
    bms_admin_error_page(...(bms_editor_trashed_page($postId, false) ?: ['Stream post not found', 'The requested Stream Post could not be found.', 404]));
}
$postId = (int)$page['post_id'];
$section = (string)$page['section'];
$type = $section === 'drafts' ? 'draft' : $section;
$file = (string)$page['filename'];
$editUrl = bms_admin_url('edit.php?id=' . $postId);
bms_require_content_file_access($section, $file, 'edit_content', $page);
bms_admin_redirect_to_content_id('edit.php', $postId);
$originalAuthorId = bms_content_author_id_for_file($section, $file);
if ($originalAuthorId === null && (int)($page['author_id'] ?? 0) > 0) {
    $originalAuthorId = (int)$page['author_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();

    // A refused save comes back with everything that was typed.
    $refuse = static function (string $message, string $type = 'error') use ($editUrl, $page): never {
        bms_editor_refuse($editUrl, $page, $message, $type);
    };
    if (!bms_editor_form_is_current($page)) {
        bms_editor_refuse($editUrl, $page, '', 'warning', true);
    }

    $submitAction = (string)($_POST['stream_submit_action'] ?? 'save');
    $targetStatus = $section === 'published' ? 'published' : ($section === 'scheduled' ? 'scheduled' : 'draft');
    if ($submitAction === 'publish') {
        $targetStatus = 'published';
    } elseif ($submitAction === 'schedule') {
        $targetStatus = 'scheduled';
    } elseif ($submitAction === 'draft') {
        $targetStatus = 'draft';
    }
    if (in_array($targetStatus, ['published', 'scheduled'], true)) {
        bms_require_content_file_access($section, $file, 'publish_content', $page);
    }
    $scheduledAtUtc = null;
    if ($targetStatus === 'scheduled') {
        try {
            $scheduledAtUtc = bms_scheduled_input_to_utc_keeping((string)($_POST['stream_scheduled_at'] ?? bms_utc_to_scheduled_input((string)($page['scheduled_at'] ?? ''))), $section === 'scheduled' ? (string)($page['scheduled_at'] ?? '') : '');
            $_POST['stream_scheduled_at_utc'] = $scheduledAtUtc;
        } catch (Throwable $e) {
            bms_log_admin_exception('edit', $e);

            $refuse(bms_admin_exception_message($e, 'Scheduling failed. Please try again.'));
        }
    }
    $targetSection = $targetStatus === 'published' ? 'published' : ($targetStatus === 'scheduled' ? 'scheduled' : 'drafts');
    $slugProblem = bms_stream_typed_slug_problem(bms_request_text($_POST, 'stream_slug'), (string)($page['slug'] ?? ''));
    if ($slugProblem !== '') {
        $refuse($slugProblem);
    }
    $raw = bms_build_markdown_from_request($targetStatus, (string)($page['slug'] ?? ''), $page);
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);

    if (trim($raw) === '') {
        $refuse('Stream post cannot be empty.');
    }

    if (strlen($raw) > 1024 * 1024 * 2) {
        $refuse('Stream post is too large. Keep files under 2 MB.');
    }

    try {
        $updatedPage = bms_parse_markdown_string($raw);
        $updatedPage['post_id'] = (int)($page['post_id'] ?? $page['id'] ?? 0);
        $updatedPage['id'] = $updatedPage['post_id'];
        // A post that is public, or is to be, needs some text, media, a link
        // card or a place. An emptied draft keeps a line to start from, which
        // is no text either, but not for a link card that this save takes off.
        $cardGoes = bms_link_preview_from_page($page)['url'] !== '' && bms_link_preview_from_page($updatedPage)['url'] === '';
        if (($cardGoes || $targetStatus !== 'draft' || $section !== 'drafts') && bms_document_holds_nothing(['body' => bms_request_text($_POST, 'body_markdown')])
            && bms_link_preview_from_page($updatedPage)['url'] === '' && bms_place_from_page($updatedPage) === null
            && bms_normalize_media_gallery($updatedPage['media_gallery'] ?? [], (string)($updatedPage['featured_media'] ?? '')) === []) {
            $refuse('Stream post cannot be empty.');
        }
        $newFilename = $updatedPage['slug'] . '.md';
        $oldSlug = bms_slugify((string)($page['slug'] ?? pathinfo($file, PATHINFO_FILENAME)));
        $newSlug = bms_slugify((string)($updatedPage['slug'] ?? $newFilename));

        $sameRecord = $newSlug === $oldSlug;
        $targetStatus = $targetStatus ?? ($section === 'published' ? 'published' : ($section === 'scheduled' ? 'scheduled' : 'draft'));
        if (!$sameRecord && bms_find_database_content_by_slug_status($newSlug, $targetStatus, 'stream')) {
            $refuse('Another ' . ($targetStatus === 'published' ? 'published stream post' : ($targetStatus === 'scheduled' ? 'scheduled stream post' : 'draft')) . ' already uses this slug.');
        }

        if (!$sameRecord) {
            foreach (['draft', 'published', 'scheduled'] as $conflictStatus) {
                if ($conflictStatus !== $targetStatus && bms_find_database_content_by_slug_status($newSlug, $conflictStatus, 'stream')) {
                    $refuse('Another stream post already uses this slug. Change the slug or edit the existing post.');
                }
            }
        }

        // Publishing under a scheduled post's slug, or scheduling under a
        // published post's, is refused with a message that names that post.
        $holder = $targetStatus !== $type ? bms_stream_slug_blocker($newSlug, $targetStatus, $postId) : null;
        if ($holder !== null) {
            $refuse(bms_stream_slug_blocker_message($holder));
        }

        if ($targetStatus === 'published') {
            if ($section === 'published' && $oldSlug !== $newSlug && empty($_POST['confirm_slug_change'])) {
                $refuse('Confirm the live URL change before saving this published Stream Post.', 'warning');
            }
            $page = bms_editor_save_held_post($page, 'published', static fn() => bms_sync_stream_metadata($updatedPage, 'published', $newFilename, $originalAuthorId), 'bms_editor_form_is_current');
            $folderFile = bms_markdown_folder_file_after_save($page, 'Stream Post');
            bms_editor_note_saved($postId);
            bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''), $file, $postId);
            bms_clear_submitted_autosave($file, $postId);
            bms_flash('Updated “' . bms_stream_listed_title($updatedPage) . '”. The live stream post is current through dynamic rendering.', 'success');
            if ($folderFile !== null) {
                bms_flash($folderFile['message'], $folderFile['type']);
            }
            bms_redirect($editUrl);
        }
        if ($targetStatus === 'scheduled') {
            $page = bms_editor_save_held_post($page, 'draft', static fn() => bms_schedule_post_page($updatedPage, 'scheduled', $newFilename, $originalAuthorId, (string)$scheduledAtUtc), 'bms_editor_form_is_current');
            bms_editor_note_saved($postId);
            bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''), $file, $postId);
            bms_clear_submitted_autosave($file, $postId);
            bms_flash('Scheduled “' . bms_stream_listed_title($updatedPage) . '” for ' . bms_format_scheduled_datetime((string)$scheduledAtUtc) . '.', 'success');
            bms_settle_markdown_folder_files([$page]);
            bms_redirect($editUrl);
        }
        $page = bms_editor_save_held_post($page, 'draft', static fn() => bms_sync_stream_metadata($updatedPage, 'drafts', $newFilename, $originalAuthorId), 'bms_editor_form_is_current');
        $folderFile = bms_markdown_folder_file_after_save($page, 'Stream Post');
        bms_editor_note_saved($postId);
        bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''), $file, $postId);
        bms_clear_submitted_autosave($file, $postId);
        bms_flash($section === 'scheduled' ? 'Schedule canceled. Draft saved.' : 'Draft saved. “' . bms_stream_listed_title($updatedPage) . '” is ready to preview or publish.', 'success');
        if ($folderFile !== null) {
            bms_flash($folderFile['message'], $folderFile['type']);
        }
        bms_redirect($editUrl);
    } catch (Throwable $e) {
        bms_log_admin_exception('edit', $e);

        // Another action changed the post at the same moment.
        $now = $e instanceof BmsStreamPostChanged ? bms_find_database_content_by_id($postId, ['drafts', 'published', 'scheduled']) : null;
        if ($now !== null && bms_request_text($_POST, 'content_hash') !== '') {
            bms_editor_refuse($editUrl, $now, '', 'warning', true);
        }
        $refuse(bms_admin_exception_message($e, 'Save failed. Please try again.'));
    }
}

bms_editor_resume_from_trash($editUrl, $postId);
$page = bms_editor_with_refused($page);
$saveLabel = $section === 'published' ? 'Update Post' : ($section === 'scheduled' ? 'Save Scheduled Post' : 'Save Draft');

$headerActions = [bms_editor_screen_controls_action()];
// The editor goes out whole or not at all: half of it, saved, would drop what the other half held.
ob_start();
bms_admin_header('Edit Stream Post: ' . bms_stream_listed_title($page), $headerActions);
bms_editor_changed_notice($page, $saveLabel);
?>
<section class="editor-panel editor-composer-panel">
  <div class="composer-top-row" aria-label="Editor options">
    <p class="editor-page-helper"><span class="editor-page-helper-pill"><?= $section === 'published' ? 'Published' : ($section === 'scheduled' ? 'Scheduled' : 'Draft') ?></span> Editing database content record: <code><?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?></code></p>
  </div>

  <form id="stream-editor-form" method="post" class="editor-form editor-layout-form" data-editor-file="<?= htmlspecialchars($file, ENT_QUOTES, 'UTF-8') ?>" data-editor-post-created="<?= htmlspecialchars((string)($page['created_at'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"<?= isset($page['typed']) ? ' data-editor-unsaved' : '' ?>>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="post_id" value="<?= $postId ?>">
    <input type="hidden" name="autosave_key" value="<?= htmlspecialchars(bms_editor_autosave_key($postId), ENT_QUOTES, 'UTF-8') ?>">
    <?= bms_editor_version_inputs($page) ?>
    <?= bms_stream_as_made_inputs($page) ?>
    <div class="editor-workspace">
      <div class="editor-primary-column">
        <?php bms_stream_title_fields($page); ?>
        <?php bms_dual_editor($page['body'], $page); ?>
      </div>
      <aside class="editor-sidebar-column">
        <?php bms_publish_sidebar($section, $saveLabel, $section === 'published' ? 'Updates the live database source immediately.' : ($section === 'scheduled' ? 'Keeps this post scheduled. You can reschedule, publish now, or cancel back to draft.' : 'Saves the draft in the database. Publish and trash actions are available here after the draft is saved.'), [
            'mode' => 'edit',
            'file' => $file,
            'page' => $page,
        ]); ?>
        <?php bms_stream_url_fields($page, $section); ?>
        <?php bms_stream_settings_fields($page, $section); ?>
        <?php bms_stream_location_fields($page); ?>
        <?php bms_stream_link_card_fields($page); ?>
        <?php bms_stream_media_fields($page); ?>
        <?php bms_stream_revision_fields($page); ?>
      </aside>
    </div>
  </form>

  <?php bms_editor_mobile_action_bar($section, $section === 'published' ? 'Update' : ($section === 'scheduled' ? 'Save' : 'Save Draft'), [
      'file' => $file,
      'page' => $page,
  ]); ?>

  <div class="editor-hidden-action-forms" aria-hidden="true">
    <?php if ($section !== 'published'): ?>
      <form id="publish-draft-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('publish.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_id" value="<?= $postId ?>">
        <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="autosave_key" value="<?= htmlspecialchars(bms_editor_autosave_key($postId), ENT_QUOTES, 'UTF-8') ?>">
      </form>
    <?php else: ?>
      <form id="pin-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('pin.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_id" value="<?= $postId ?>">
        <input type="hidden" name="action" value="<?= bms_is_pinned_stream_post($page) ? 'unpin' : 'pin' ?>">
        <input type="hidden" name="return_to" value="<?= htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') ?>">
      </form>
      <form id="unpublish-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('unpublish.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="post_id" value="<?= $postId ?>">
      </form>
      <?php if (bms_activitypub_post_federation_status($page) === 'withheld'): ?>
        <form id="send-to-followers-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('send-to-followers.php'), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
          <input type="hidden" name="post_id" value="<?= $postId ?>">
        </form>
      <?php endif; ?>
    <?php endif; ?>
    <form id="trash-post-action-form" method="post" action="<?= htmlspecialchars(bms_admin_url('delete.php'), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="post_id" value="<?= $postId ?>">
    </form>
  </div>
</section>
<?php bms_editor_script_tag(); ?>
<?php bms_place_picker_script_tags(); ?>
<?php bms_admin_footer(); ?>
