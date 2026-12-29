<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/scheduler.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

// Quick Edit names the post by its id (Work 65F), as the editor does: its
// form also sends the status it was opened in, and an address or a form
// with the section and the file still works.
$postId = bms_request_content_id($_GET);
$requestedType = $_GET['type'] ?? ($_POST['type'] ?? null);
$type = $requestedType ?? 'draft';
$type = in_array($type, ['published', 'scheduled'], true) ? $type : 'draft';
$file = basename($_GET['file'] ?? ($_POST['file'] ?? ''));
$section = match ($type) {
    'published' => 'published',
    'scheduled' => 'scheduled',
    default => 'drafts',
};

$page = bms_admin_request_content($postId, $requestedType !== null ? [$section] : ['drafts', 'published', 'scheduled'], $section, $file);
if (!$page) {
    bms_admin_error_page('Stream post not found', 'The requested Stream Post could not be found.', 404);
}
$postId = (int)$page['post_id'];
$section = (string)$page['section'];
$type = $section === 'drafts' ? 'draft' : $section;
$file = (string)$page['filename'];
$quickEditUrl = bms_admin_url('quick-edit.php?id=' . $postId);

bms_require_content_file_access($section, $file, 'edit_content', $page);
bms_admin_redirect_to_content_id('quick-edit.php', $postId);
$originalAuthorId = bms_content_author_id_for_file($section, $file);
if ($originalAuthorId === null && (int)($page['author_id'] ?? 0) > 0) {
    $originalAuthorId = (int)$page['author_id'];
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $targetStatus = (string)($_POST['stream_status'] ?? $type);
    $targetStatus = in_array($targetStatus, ['published', 'scheduled'], true) ? $targetStatus : 'draft';
    $targetSection = match ($targetStatus) {
        'published' => 'published',
        'scheduled' => 'scheduled',
        default => 'drafts',
    };
    $scheduledAtUtc = null;
    if (in_array($targetStatus, ['published', 'scheduled'], true)) {
        bms_require_content_file_access($section, $file, 'publish_content', $page);
    }
    if ($targetStatus === 'scheduled') {
        try {
            $scheduledAtUtc = bms_scheduled_input_to_utc_keeping((string)($_POST['stream_scheduled_at'] ?? ''), $section === 'scheduled' ? (string)($page['scheduled_at'] ?? '') : '');
            if ($scheduledAtUtc === null) {
                throw new RuntimeException('Choose a future scheduled publish time.');
            }
        } catch (Throwable $e) {
            bms_log_admin_exception('quick-edit', $e);

            bms_admin_flash_exception($e, 'Quick edit failed. Please try again.');
            bms_redirect($quickEditUrl);
        }
    }

    // Quick Edit changes only its own fields. Every other value, such as a
    // Local Place or a link preview, stays as the post stores it. A field
    // the owner left as the site made it follows the post as it is saved.
    $changes = [
        'title' => (string)($_POST['stream_title'] ?? $page['title']),
        'slug' => (string)($_POST['stream_slug'] ?? $page['slug']),
        'status' => $targetStatus,
        'date' => (string)($_POST['stream_date'] ?? $page['date']),
        'description' => (string)($_POST['stream_description'] ?? ($page['description'] ?? '')),
        'seo_title' => (string)($_POST['stream_seo_title'] ?? ($page['seo_title'] ?? '')),
        'robots' => (string)($_POST['stream_robots'] ?? ($page['robots'] ?? '')),
        'scheduled_at' => $targetStatus === 'scheduled' ? (string)$scheduledAtUtc : '',
    ];

    try {
        // The fields go over the post as its held row has it, so what
        // another action changed since it was read, such as its text, stays.
        bms_change_held_post($page, static function (array $page) use ($changes, $file, $type, $postId, $targetStatus, $targetSection, $originalAuthorId, $scheduledAtUtc): void {
            $slugProblem = bms_stream_typed_slug_problem($changes['slug'], (string)($page['slug'] ?? ''));
            if ($slugProblem !== '') {
                throw new RuntimeException($slugProblem);
            }
            $updated = bms_stored_content_page_with($page, $changes, 'stream',
                static fn(array $fields): array => bms_stream_prepare_saved_post_fields($fields, (string)($page['body'] ?? ''), $page, bms_as_made_from_request('stream_as_made')));
            // An emptied draft holds only the line it was given to start from.
            if ($targetStatus !== 'draft' && $type === 'draft' && bms_document_holds_nothing($updated)) {
                throw new RuntimeException('Stream post cannot be empty.');
            }
            $updated['post_id'] = (int)($page['post_id'] ?? $page['id'] ?? 0);
            $updated['id'] = $updated['post_id'];
            $newFilename = $updated['slug'] . '.md';
            $oldSlug = bms_slugify((string)($page['slug'] ?? pathinfo($file, PATHINFO_FILENAME)));
            $newSlug = bms_slugify((string)($updated['slug'] ?? pathinfo($newFilename, PATHINFO_FILENAME)));

            if ($newSlug !== $oldSlug && bms_find_database_content_by_slug_status($newSlug, $targetStatus, 'stream')) {
                throw new RuntimeException('Another stream post already uses this slug in the target status.');
            }

            if ($newSlug !== $oldSlug) {
                foreach (['draft', 'published', 'scheduled'] as $conflictStatus) {
                    if ($conflictStatus !== $targetStatus && bms_find_database_content_by_slug_status($newSlug, $conflictStatus, 'stream')) {
                        throw new RuntimeException('Another stream post already uses this slug.');
                    }
                }
            }

            // Publishing under a scheduled post's slug, or scheduling under a
            // published post's, is refused with a message that names that post.
            $holder = $targetStatus !== $type ? bms_stream_slug_blocker($newSlug, $targetStatus, $postId) : null;
            if ($holder !== null) {
                throw new RuntimeException(bms_stream_slug_blocker_message($holder));
            }

            if ($type === 'published') {
                bms_record_revision_from_page($page, 'published', $file, $originalAuthorId);
            }

            if ($targetStatus === 'scheduled') {
                bms_schedule_post_page($updated, 'scheduled', $newFilename, $originalAuthorId, (string)$scheduledAtUtc);
            } else {
                bms_sync_stream_metadata($updated, $targetSection, $newFilename, $originalAuthorId);
            }
        });
        bms_keep_earlier_autosave($page);
        if ($targetStatus === 'published') {
            bms_flash('Quick edit saved. The live stream post is current through dynamic rendering.', 'success');
            bms_settle_markdown_folder_files([$page]);
            bms_redirect($quickEditUrl);
        }
        if ($targetStatus === 'scheduled') {
            bms_flash('Quick edit saved. Scheduled for ' . bms_format_scheduled_datetime((string)$scheduledAtUtc) . '.', 'success');
            bms_settle_markdown_folder_files([$page]);
            bms_redirect($quickEditUrl);
        }
        bms_flash($section === 'scheduled' ? 'Schedule canceled. Draft details were updated.' : 'Quick edit saved. Draft details were updated.', 'success');
        bms_settle_markdown_folder_files([$page]);
        bms_redirect($quickEditUrl);
    } catch (Throwable $e) {
        bms_log_admin_exception('quick-edit', $e);

        bms_admin_flash_exception($e, 'Quick edit failed. Please try again.');
        bms_redirect($quickEditUrl);
    }
}

$headerActions = [
    ['label' => 'All Stream Posts', 'href' => bms_admin_url('content.php'), 'style' => 'secondary'],
    ['label' => 'Full Editor', 'href' => bms_admin_url('edit.php?id=' . $postId), 'style' => 'primary'],
];
if ($type === 'published') {
    $headerActions[] = bms_view_stream_post_action($page, 'View Post');
}
bms_admin_header('Quick Edit', $headerActions);
?>
<section class="panel page-intro-panel">
  <h2><?= htmlspecialchars(bms_stream_listed_title($page), ENT_QUOTES, 'UTF-8') ?></h2>
  <p class="meta">Change stream post details without opening the full editor.</p>
</section>

<section class="panel settings-panel quick-edit-panel">
  <form method="post">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="type" value="<?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="post_id" value="<?= $postId ?>">
    <?= bms_stream_as_made_inputs($page) ?>

    <label for="stream_title">Internal title</label>
    <input type="text" id="stream_title" name="stream_title" value="<?= htmlspecialchars($page['title'], ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Generated as post text | site title if blank" aria-describedby="stream-title-help">
    <p class="field-help" id="stream-title-help">Optional. Leave blank to generate an internal title from the post text or media. When Slug is blank, the post's public address is made from this title.</p>

    <label for="stream_slug">Slug</label>
    <input type="text" id="stream_slug" name="stream_slug" value="<?= htmlspecialchars($page['slug'], ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Generated on save">
    <p class="field-help">Leave blank to generate a URL slug. Changing this on a published post changes the public URL.</p>

    <label for="stream_status">Status</label>
    <select id="stream_status" name="stream_status">
      <option value="draft" <?= $type === 'draft' ? 'selected' : '' ?>>Draft</option>
      <?php if ($type === 'published' || $type === 'scheduled' || bms_current_user_can('publish_content', bms_content_subject_for_file($section, $file, $page))): ?>
        <option value="published" <?= $type === 'published' ? 'selected' : '' ?>>Published</option>
        <option value="scheduled" <?= $type === 'scheduled' ? 'selected' : '' ?>>Scheduled</option>
      <?php endif; ?>
    </select>

    <label for="stream_date">Date</label>
    <input type="date" id="stream_date" name="stream_date" value="<?= htmlspecialchars((string)$page['date'], ENT_QUOTES, 'UTF-8') ?>" required>

    <?php if ($type === 'scheduled' || bms_current_user_can('publish_content', bms_content_subject_for_file($section, $file, $page))): ?>
      <?php $scheduledInput = bms_utc_to_scheduled_input((string)($page['scheduled_at'] ?? '')); ?>
      <label for="stream_scheduled_at">Scheduled publish time</label>
      <input type="datetime-local" id="stream_scheduled_at" name="stream_scheduled_at" value="<?= htmlspecialchars($scheduledInput, ENT_QUOTES, 'UTF-8') ?>">
      <p class="field-help">Required only when status is Scheduled. Uses site timezone: <strong><?= htmlspecialchars(bms_site_timezone_name(), ENT_QUOTES, 'UTF-8') ?></strong>.</p>
    <?php endif; ?>

    <label for="stream_description">Meta description</label>
    <textarea class="small-textarea" id="stream_description" name="stream_description" maxlength="300"><?= htmlspecialchars((string)($page['description'] ?? ''), ENT_QUOTES, 'UTF-8') ?></textarea>
    <p class="field-help">Optional. Leave blank to generate one from post text or media.</p>

    <label for="stream_seo_title">Search title</label>
    <input type="text" id="stream_seo_title" name="stream_seo_title" value="<?= htmlspecialchars((string)($page['seo_title'] ?? ''), ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Generated as post text | site title if blank">

    <label for="stream_robots">Search indexing</label>
    <?php $robots = (string)($page['robots'] ?? ''); ?>
    <select id="stream_robots" name="stream_robots">
      <option value="" <?= $robots === '' ? 'selected' : '' ?>>Use reading setting</option>
      <option value="index,follow" <?= $robots === 'index,follow' ? 'selected' : '' ?>>Index this post</option>
      <option value="noindex,follow" <?= $robots === 'noindex,follow' ? 'selected' : '' ?>>Noindex this post</option>
    </select>

    <div class="form-actions-row">
      <button type="submit">Save Quick Edit</button>
      <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('content.php'), ENT_QUOTES, 'UTF-8') ?>">Cancel</a>
      <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('edit.php?id=' . $postId), ENT_QUOTES, 'UTF-8') ?>">Open Full Editor</a>
    </div>
  </form>
</section>
<?php bms_admin_footer(); ?>
