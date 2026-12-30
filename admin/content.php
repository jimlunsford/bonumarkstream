<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

function bms_content_status_label(string $status): string
{
    return match ($status) {
        'published' => 'Published',
        'pinned' => 'Pinned',
        'scheduled' => 'Scheduled',
        'trash' => 'Trash',
        default => 'Draft',
    };
}

function bms_content_selected_items(): array
{
    $selected = $_POST['selected'] ?? [];
    if (!is_array($selected)) {
        return [];
    }
    $items = [];
    foreach ($selected as $value) {
        $parts = explode('|', (string)$value, 2);
        if (count($parts) !== 2) {
            continue;
        }
        if ($parts[0] === 'trash') {
            $id = (int)$parts[1];
            if ($id > 0) {
                $items[] = ['type' => 'trash', 'id' => $id];
            }
            continue;
        }
        $type = in_array($parts[0], ['published', 'scheduled'], true) ? $parts[0] : 'draft';
        // A post is selected by its id (Work 65F); a list opened before
        // selects it by its file, which always ends in .md.
        if (preg_match('/^[1-9][0-9]{0,17}$/', $parts[1]) === 1) {
            $items[] = ['type' => $type, 'post_id' => (int)$parts[1], 'file' => ''];
            continue;
        }
        $file = basename($parts[1]);
        if ($file !== '') {
            $items[] = ['type' => $type, 'post_id' => 0, 'file' => $file];
        }
    }
    return $items;
}

/**
 * The post a bulk item names by its id, while it is in one of $sections, as
 * [the post, its file]; [null, ''] when it is not. An item from a list opened
 * before names its file, which the action looks up as it did: [null, file].
 */
function bms_content_selected_post(array $item, array $sections): array
{
    if ((int)$item['post_id'] < 1) {
        return [null, (string)$item['file']];
    }
    $page = bms_find_database_content_by_id((int)$item['post_id'], $sections);
    return [$page, $page !== null ? (string)$page['filename'] : ''];
}

$status = $_GET['status'] ?? 'all';
$status = in_array($status, ['all', 'draft', 'scheduled', 'published', 'pinned', 'trash'], true) ? $status : 'all';
$statusRedirect = $status !== 'all' ? '?status=' . rawurlencode($status) : '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    if (function_exists('set_time_limit')) {
        @set_time_limit(240);
    }
    $bulkAction = (string)($_POST['bulk_action'] ?? '');
    $allowedBulkActions = ['publish', 'publish_now', 'unpublish', 'trash', 'restore', 'delete_permanent'];
    $selected = bms_content_selected_items();
    $done = 0;
    $leftScheduled = 0;
    $restored = [];
    $withdrawn = [];
    $failed = 0;
    $failedReason = '';
    $moved = [];

    if (!in_array($bulkAction, $allowedBulkActions, true)) {
        bms_flash('Nothing changed. Choose a bulk action first.', 'info');
        bms_redirect(bms_admin_url('content.php' . $statusRedirect));
    }

    foreach ($selected as $item) {
        try {
            // "Publish selected drafts" takes drafts only: a scheduled post
            // keeps its time. The Scheduled tab's "Publish selected now"
            // takes scheduled posts only.
            if ($bulkAction === 'publish' && $item['type'] === 'scheduled') {
                $leftScheduled++;
            } elseif ($bulkAction === 'publish' && $item['type'] === 'draft') {
                [$page, $file] = bms_content_selected_post($item, ['drafts']);
                if ($item['post_id'] < 1) {
                    $page = bms_find_database_content_by_markdown_path('drafts', $file);
                }
                // Scheduled since the list was opened.
                if ($page === null && ($item['post_id'] > 0
                    ? bms_find_database_content_by_id((int)$item['post_id'], ['scheduled'])
                    : bms_find_database_content_by_markdown_path('scheduled', $file)) !== null) {
                    $leftScheduled++;
                    continue;
                }
                bms_require_content_file_access('drafts', $file, 'publish_content');
                if ($page === null) {
                    throw new RuntimeException('Draft or scheduled post not found.');
                }
                bms_publish_file($file, $page);
                $moved[] = $page;
                $done++;
            } elseif ($bulkAction === 'publish_now' && $item['type'] === 'scheduled') {
                [$page, $file] = bms_content_selected_post($item, ['scheduled']);
                if ($item['post_id'] < 1) {
                    $page = bms_find_database_content_by_markdown_path('scheduled', $file);
                }
                bms_require_content_file_access('scheduled', $file, 'publish_content');
                if ($page === null) {
                    throw new RuntimeException('Scheduled post not found.');
                }
                bms_publish_file($file, $page);
                $moved[] = $page;
                $done++;
            } elseif ($bulkAction === 'unpublish' && $item['type'] === 'published') {
                [$page, $file] = bms_content_selected_post($item, ['published']);
                bms_require_content_file_access('published', $file, 'publish_content');
                if ($item['post_id'] > 0 && $page === null) {
                    throw new RuntimeException('Published stream post not found.');
                }
                $page ??= bms_find_database_content_by_markdown_path('published', $file);
                $withdrawn[] = (int)(bms_unpublish_file($file, $page)['post_id'] ?? 0);
                $moved[] = $page;
                $done++;
            } elseif ($bulkAction === 'trash' && in_array($item['type'], ['draft', 'scheduled', 'published'], true)) {
                $section = $item['type'] === 'published' ? 'published' : ($item['type'] === 'scheduled' ? 'scheduled' : 'drafts');
                [$page, $file] = bms_content_selected_post($item, [$section]);
                bms_require_content_file_access($section, $file, 'edit_content');
                if ($item['post_id'] > 0 && $page === null) {
                    throw new RuntimeException('Content record not found.');
                }
                $trashed = bms_delete_content_file($item['type'], $file, $page);
                if ($item['type'] === 'published') {
                    $withdrawn[] = (int)($trashed['post_id'] ?? 0);
                }
                $done++;
            } elseif ($bulkAction === 'restore' && $item['type'] === 'trash') {
                bms_require_trash_item_access((int)$item['id']);
                $restored[] = bms_restore_trash_item((int)$item['id']);
                $done++;
            } elseif ($bulkAction === 'delete_permanent' && $item['type'] === 'trash') {
                bms_require_trash_item_access((int)$item['id']);
                bms_delete_trash_item_permanently((int)$item['id']);
                $done++;
            }
        } catch (Throwable $e) {
            bms_log_admin_exception('content-bulk', $e);
            $failed++;
            if ($failedReason === '') {
                $failedReason = bms_admin_exception_message($e, '');
            }
        }
    }


    $failedText = $failed . ' selected item' . ($failed === 1 ? '' : 's') . ' could not be changed.'
        . ($failedReason !== '' ? ' ' . ($failed === 1 ? '' : 'The first reason: ') . $failedReason : '');
    $leftText = $leftScheduled > 0
        ? $leftScheduled . ' scheduled post' . ($leftScheduled === 1 ? ' was left as it is.' : 's were left as they are.')
        : '';
    if ($done > 0) {
        $label = match ($bulkAction) {
            'publish', 'publish_now' => 'published',
            'unpublish' => 'moved to drafts',
            'trash' => 'moved to Trash',
            'restore' => 'restored',
            'delete_permanent' => 'permanently deleted',
            default => 'updated',
        };
        $message = 'Bulk action complete. ' . $done . ' post' . ($done === 1 ? '' : 's') . ' ' . $label . '.' . bms_activitypub_withdrawal_notice($withdrawn);
        $pastSchedule = bms_restored_past_schedule_notice($restored);
        if ($pastSchedule !== '') {
            $message .= ' ' . $pastSchedule;
        }
        if ($leftText !== '') {
            $message .= ' ' . $leftText;
        }
        if ($failed > 0) {
            $message .= ' ' . $failedText;
        }
        bms_flash($message, $failed > 0 || $pastSchedule !== '' ? 'warning' : 'success');
    } elseif ($failed > 0) {
        bms_flash('Nothing changed. ' . $failedText . ($leftText !== '' ? ' ' . $leftText : ''), 'warning');
    } elseif ($leftText !== '') {
        bms_flash('Nothing changed. ' . $leftText . ' To publish a scheduled post now, use “Publish selected now” on the Scheduled tab.', 'info');
    } else {
        bms_flash('Nothing changed. Select stream posts first, then choose a bulk action.', 'info');
    }
    // So Force re-import finds no file that is older than its post.
    bms_settle_markdown_folder_files($moved);
    bms_redirect(bms_admin_url('content.php' . $statusRedirect));
}
$q = trim((string)($_GET['q'] ?? ''));
$sort = (string)($_GET['sort'] ?? 'date_desc');
$sort = in_array($sort, ['date_desc', 'date_asc'], true) ? $sort : 'date_desc';

// Each tab reads one page of its posts from the database, in the order the
// list was sorted in before (see stream-order.php), and COUNT(*) for the tab
// counts; the search and the sort apply in the query.
$perPage = 25;
$requestedPage = max(1, (int)(filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
$counts = array_map('bms_lookup_or_null', [
    'draft' => static fn(): int => bms_stream_query_count(['statuses' => ['draft']]),
    'scheduled' => static fn(): int => bms_stream_query_count(['statuses' => ['scheduled']]),
    'published' => static fn(): int => bms_stream_query_count(['statuses' => ['published']]),
    'pinned' => static fn(): int => bms_stream_query_count(['statuses' => ['published'], 'pinned' => true]),
    'trash' => static fn(): int => bms_trash_count(),
]);
$counts['all'] = isset($counts['draft'], $counts['scheduled'], $counts['published']) ? $counts['draft'] + $counts['scheduled'] + $counts['published'] : null;
if ($status === 'trash') {
    $list = bms_lookup_or_null(static fn(): array => bms_trash_query_page($q, $sort === 'date_asc', $perPage, $requestedPage));
    $items = $list['items'] ?? [];
} else {
    $list = bms_lookup_or_null(static fn(): array => bms_stream_query_paged([
        'statuses' => $status === 'all' ? ['draft', 'scheduled', 'published'] : ($status === 'pinned' ? ['published'] : [$status]),
        'pinned' => $status === 'pinned',
        'admin_search' => $q,
        // Pinned posts are always listed newest pin first.
        'oldest_first' => $status !== 'pinned' && $sort === 'date_asc',
        'label_status' => true,
    ], $perPage, $requestedPage));
    $items = $list['pages'] ?? [];
}
if ($list === null) {
    bms_admin_list_unread_status();
}
$items = bms_filter_content_items_for_current_user($items);
$totalItems = $list['total'] ?? 0;
$totalPages = $list['total_pages'] ?? 1;
$currentPage = $list['page'] ?? 1;
$pageOffset = ($currentPage - 1) * $perPage;
$pageUrl = static fn (int $page): string => bms_admin_url('content.php' . bms_query_string([
    'status' => $status !== 'all' ? $status : '',
    'q' => $q,
    'sort' => $sort,
    'page' => $page,
]));
$canEmptyTrash = true;
bms_admin_header('Content');
?>
<div class="content-view-context">
  <p class="content-timezone">Dates: <?= htmlspecialchars(bms_site_timezone_name(), ENT_QUOTES, 'UTF-8') ?></p>
</div>
<nav class="content-filter" aria-label="Stream post status filters">
  <a class="<?= $status === 'all' ? 'active' : '' ?>"<?= $status === 'all' ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars(bms_admin_url('content.php'), ENT_QUOTES, 'UTF-8') ?>">All <span><?= $counts['all'] ?? '–' ?></span></a>
  <a class="<?= $status === 'draft' ? 'active' : '' ?>"<?= $status === 'draft' ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars(bms_admin_url('content.php?status=draft'), ENT_QUOTES, 'UTF-8') ?>">Drafts <span><?= $counts['draft'] ?? '–' ?></span></a>
  <a class="<?= $status === 'scheduled' ? 'active' : '' ?>"<?= $status === 'scheduled' ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars(bms_admin_url('content.php?status=scheduled'), ENT_QUOTES, 'UTF-8') ?>">Scheduled <span><?= $counts['scheduled'] ?? '–' ?></span></a>
  <a class="<?= $status === 'published' ? 'active' : '' ?>"<?= $status === 'published' ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars(bms_admin_url('content.php?status=published'), ENT_QUOTES, 'UTF-8') ?>">Published <span><?= $counts['published'] ?? '–' ?></span></a>
  <a class="<?= $status === 'pinned' ? 'active' : '' ?>"<?= $status === 'pinned' ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars(bms_admin_url('content.php?status=pinned'), ENT_QUOTES, 'UTF-8') ?>">Pinned <span><?= $counts['pinned'] ?? '–' ?></span></a>
  <a class="<?= $status === 'trash' ? 'active' : '' ?>"<?= $status === 'trash' ? ' aria-current="page"' : '' ?> href="<?= htmlspecialchars(bms_admin_url('content.php?status=trash'), ENT_QUOTES, 'UTF-8') ?>">Trash <span><?= $counts['trash'] ?? '–' ?></span></a>
</nav>


<?php if ($status === 'trash' && $counts['trash'] > 0 && $canEmptyTrash): ?>
  <form method="post" action="<?= htmlspecialchars(bms_admin_url('delete-permanent.php'), ENT_QUOTES, 'UTF-8') ?>" class="trash-empty-form" data-confirm="Permanently delete <?= (int)$counts['trash'] === 1 ? '1 post' : 'all ' . (int)$counts['trash'] . ' posts' ?> in Trash? This cannot be undone. Older versions stay in Admin → Revisions, where you can delete them too.">
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="empty_trash" value="1">
    <button type="submit" class="danger">Empty Trash</button>
  </form>
<?php endif; ?>

<section class="content-list-panel content-record-panel" aria-label="Manage Stream posts">
  <div class="content-list-search-region">
    <form class="content-search-form" method="get">
      <input type="hidden" name="status" value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
      <div class="content-search-field">
        <label for="content_q">Search posts</label>
        <input id="content_q" type="search" name="q" value="<?= htmlspecialchars($q, ENT_QUOTES, 'UTF-8') ?>" placeholder="Title, text, or slug">
      </div>
      <div class="content-sort-field">
        <label for="content_sort">Sort</label>
        <?php if ($status === 'pinned'): ?>
          <input type="hidden" name="sort" value="<?= htmlspecialchars($sort, ENT_QUOTES, 'UTF-8') ?>">
          <select id="content_sort" disabled aria-describedby="content-pinned-order"><option>Newest pin first</option></select>
        <?php else: ?>
          <select id="content_sort" name="sort">
            <option value="date_desc"<?= $sort === 'date_desc' ? ' selected' : '' ?>>Newest first</option>
            <option value="date_asc"<?= $sort === 'date_asc' ? ' selected' : '' ?>>Oldest first</option>
          </select>
        <?php endif; ?>
      </div>
      <div class="content-search-actions">
        <button type="submit" class="secondary">Search</button>
        <?php if ($q !== ''): ?>
          <a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('content.php' . bms_query_string(['status' => $status !== 'all' ? $status : '', 'sort' => $sort])), ENT_QUOTES, 'UTF-8') ?>">Clear search</a>
        <?php endif; ?>
      </div>
    </form>
    <?php if ($status === 'pinned'): ?><p id="content-pinned-order" class="content-results-summary">Pinned posts are ordered by when they were pinned, newest first.</p><?php endif; ?>
  </div>

  <?php if ($list === null): ?>
    <?= bms_admin_list_unread($status === 'trash' ? 'Trash' : 'This list') ?>
  <?php elseif (!$items): ?>
    <div class="empty-state content-list-empty-state">
      <h2><?= $q !== '' ? 'No matching posts.' : ($status === 'trash' ? 'Trash is empty.' : 'No posts in this view.') ?></h2>
      <p><?= $q !== '' ? 'Try different search terms or clear the search to see all posts in this view.' : ($status === 'trash' ? 'Posts moved to Trash will appear here.' : ($status === 'all' ? 'Create your first Stream post from the Stream composer. Save a draft there when you need the full editor.' : 'Choose another status to find your posts.')) ?></p>
      <a href="<?= htmlspecialchars(bms_admin_url('revisions.php'), ENT_QUOTES, 'UTF-8') ?>">Revisions</a>
    </div>
  <?php else: ?>
    <div class="content-list-controlbar">
      <form id="bulk-content-form" method="post" class="bulk-content-form content-list-bulk-form" data-confirm-delete="Permanently delete {count}? This cannot be undone. Older versions stay in Admin → Revisions, where you can delete them too.">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <label class="content-list-select-all">
          <input type="checkbox" data-select-all data-select-scope="#stream-content-list">
          <span>Select this page</span>
        </label>
        <div class="content-bulk-field">
        <label for="content_bulk_action">Bulk action</label>
        <select id="content_bulk_action" name="bulk_action">
          <option value="">Bulk actions</option>
          <?php if ($status === 'trash'): ?>
            <option value="restore">Restore selected</option>
            <option value="delete_permanent">Delete selected permanently</option>
          <?php elseif ($status === 'scheduled'): ?>
            <option value="publish_now">Publish selected now</option>
            <option value="unpublish">Move selected published posts to drafts</option>
            <option value="trash">Move selected to Trash</option>
          <?php else: ?>
            <option value="publish">Publish selected drafts</option>
            <option value="unpublish">Move selected published posts to drafts</option>
            <option value="trash">Move selected to Trash</option>
          <?php endif; ?>
        </select>
        </div>
        <button type="submit" class="secondary">Apply</button>
      </form>
      <div class="content-list-summary">
        <a href="<?= htmlspecialchars(bms_admin_url('revisions.php'), ENT_QUOTES, 'UTF-8') ?>">Revisions</a>
      </div>
    </div>
    <noscript><p class="content-results-summary">Select posts individually, then choose a bulk action and Apply.</p></noscript>

    <div class="content-record-header" aria-hidden="true">
      <span></span>
      <span>Post</span>
      <span>Status</span>
      <span>Date</span>
      <span>Actions</span>
    </div>
    <div id="stream-content-list" class="content-record-list" role="list" aria-label="Stream posts">
      <?php foreach ($items as $item): ?>
        <?php
          $itemStatus = (string)($item['content_status'] ?? 'draft');
          $itemType = $itemStatus === 'published' ? 'published' : ($itemStatus === 'scheduled' ? 'scheduled' : ($itemStatus === 'trash' ? 'trash' : 'draft'));
          $file = (string)($item['filename'] ?? '');
          $postId = (int)($item['post_id'] ?? 0);
          $canPublishItem = $itemStatus !== 'trash' ? bms_current_user_can('publish_content', bms_content_subject_for_file($itemStatus === 'published' ? 'published' : ($itemStatus === 'scheduled' ? 'scheduled' : 'drafts'), $file, $item)) : false;
          $itemTitle = bms_stream_listed_title($item);
          // A title an old version made from the text is listed as the text's start.
          if ($itemTitle === '' || bms_stream_title_made_before_v050($itemTitle, (string)($item['body'] ?? ''))) {
              $itemTitle = bms_stream_admin_title_from_body((string)($item['body'] ?? ''), (string)($item['stream_created_at'] ?? $item['date'] ?? ''));
          }
          $itemPreview = bms_stream_preview_text($item, 120);
          $hasMedia = trim((string)($item['featured_media'] ?? $item['front_matter']['featured_media'] ?? '')) !== '';
          $isPinned = bms_is_pinned_stream_post($item);
          $displayDate = $itemStatus === 'trash'
              ? bms_format_stored_datetime((string)($item['deleted_at'] ?? ''))
              : bms_stream_display_date($item);
          $editUrl = $itemStatus === 'trash' ? '' : bms_admin_url('edit.php?id=' . $postId);
        ?>
        <article class="content-record content-record-<?= htmlspecialchars($itemStatus, ENT_QUOTES, 'UTF-8') ?>" role="listitem">
          <label class="content-record-select">
            <input type="checkbox" form="bulk-content-form" name="selected[]" value="<?= htmlspecialchars($itemType . '|' . ($itemType === 'trash' ? (int)$item['trash_id'] : $postId), ENT_QUOTES, 'UTF-8') ?>" aria-label="Select <?= htmlspecialchars($itemTitle, ENT_QUOTES, 'UTF-8') ?>">
          </label>

          <div class="content-record-main">
            <div class="content-record-title-row">
              <?php if ($itemStatus === 'trash'): ?>
                <h2><?= htmlspecialchars($itemTitle, ENT_QUOTES, 'UTF-8') ?></h2>
              <?php else: ?>
                <h2><a href="<?= htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($itemTitle, ENT_QUOTES, 'UTF-8') ?></a></h2>
              <?php endif; ?>
            </div>

            <?php if ($itemPreview !== ''): ?>
              <p class="content-record-preview"><?= htmlspecialchars($itemPreview, ENT_QUOTES, 'UTF-8') ?></p>
            <?php elseif ($hasMedia): ?>
              <p class="content-record-preview content-record-preview-muted">Media post</p>
            <?php endif; ?>

            <?php if ($isPinned || $hasMedia || $itemStatus === 'trash'): ?>
            <div class="content-record-meta">
              <?php if ($isPinned): ?><span class="content-record-chip pinned">Pinned</span><?php endif; ?>
              <?php if ($hasMedia): ?><span class="content-record-chip media">Media</span><?php endif; ?>
              <?php if ($itemStatus === 'trash'): ?>
                <span class="content-record-chip neutral">Originally <?= htmlspecialchars(ucfirst((string)($item['original_status'] ?? 'draft')), ENT_QUOTES, 'UTF-8') ?></span>
              <?php endif; ?>
            </div>
            <?php endif; ?>
          </div>

          <div class="content-record-status">
            <span class="status-pill <?= htmlspecialchars($itemStatus, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(bms_content_status_label($itemStatus), ENT_QUOTES, 'UTF-8') ?></span>
          </div>

          <div class="content-record-date">
            <span class="content-record-date-label"><?= match ($itemStatus) { 'trash' => 'Deleted', 'scheduled' => 'Scheduled for', 'published' => 'Published', default => 'Date' } ?></span>
            <time><?= htmlspecialchars($displayDate !== '' ? $displayDate : 'Unknown', ENT_QUOTES, 'UTF-8') ?></time>
          </div>

          <div class="content-record-actions">
            <?php if ($itemStatus !== 'trash'): ?><a class="content-record-edit button-link secondary" href="<?= htmlspecialchars($editUrl, ENT_QUOTES, 'UTF-8') ?>">Edit<span class="screen-reader-text"> <?= htmlspecialchars($itemTitle, ENT_QUOTES, 'UTF-8') ?></span></a><?php endif; ?>
            <details class="content-actions-menu" data-content-actions>
              <summary>Actions<span class="screen-reader-text"> for <?= htmlspecialchars($itemTitle, ENT_QUOTES, 'UTF-8') ?></span></summary>
              <div class="content-actions-menu-panel">
                <?php if ($itemStatus === 'trash'): ?>
                  <form method="post" action="<?= htmlspecialchars(bms_admin_url('restore.php'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="trash_id" value="<?= (int)$item['trash_id'] ?>">
                    <button type="submit" class="content-action-button state-link">Restore</button>
                  </form>
                  <form method="post" action="<?= htmlspecialchars(bms_admin_url('delete-permanent.php'), ENT_QUOTES, 'UTF-8') ?>" data-confirm="Permanently delete 1 post? This cannot be undone. Older versions stay in Admin → Revisions, where you can delete them too.">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="trash_id" value="<?= (int)$item['trash_id'] ?>">
                    <button type="submit" class="content-action-button danger-link">Delete permanently</button>
                  </form>
                <?php else: ?>
                  <a href="<?= htmlspecialchars(bms_admin_url('quick-edit.php?id=' . $postId), ENT_QUOTES, 'UTF-8') ?>">Quick edit</a>
                  <a href="<?= htmlspecialchars(bms_admin_url('preview.php?id=' . $postId), ENT_QUOTES, 'UTF-8') ?>">Preview</a>
                  <a href="<?= htmlspecialchars(bms_admin_url('revisions.php?post_id=' . $postId), ENT_QUOTES, 'UTF-8') ?>">Revisions</a>
                  <?php if ($itemStatus === 'published'): ?>
                    <a href="<?= htmlspecialchars(bms_stream_url_for_post($item), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">View post</a>
                    <?php if ($canPublishItem): ?>
                      <form method="post" action="<?= htmlspecialchars(bms_admin_url('pin.php'), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="post_id" value="<?= $postId ?>">
                        <input type="hidden" name="action" value="<?= $isPinned ? 'unpin' : 'pin' ?>">
                        <input type="hidden" name="return_to" value="<?= htmlspecialchars(bms_admin_url('content.php?status=' . rawurlencode($status)), ENT_QUOTES, 'UTF-8') ?>">
                        <button type="submit" class="content-action-button state-link"><?= $isPinned ? 'Unpin from Stream' : 'Pin to Stream' ?></button>
                      </form>
                      <form method="post" action="<?= htmlspecialchars(bms_admin_url('unpublish.php'), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                        <input type="hidden" name="post_id" value="<?= $postId ?>">
                        <button type="submit" class="content-action-button state-link">Move to drafts</button>
                      </form>
                    <?php endif; ?>
                  <?php elseif ($canPublishItem): ?>
                    <form method="post" action="<?= htmlspecialchars(bms_admin_url('publish.php'), ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="post_id" value="<?= $postId ?>">
                      <input type="hidden" name="type" value="<?= htmlspecialchars($itemType, ENT_QUOTES, 'UTF-8') ?>">
                      <input type="hidden" name="return" value="content">
                      <button type="submit" class="content-action-button state-link">Publish</button>
                    </form>
                  <?php endif; ?>
                  <form method="post" action="<?= htmlspecialchars(bms_admin_url('delete.php'), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="type" value="<?= htmlspecialchars($itemType, ENT_QUOTES, 'UTF-8') ?>">
                    <input type="hidden" name="post_id" value="<?= $postId ?>">
                    <button type="submit" class="content-action-button danger-link">Move to Trash</button>
                  </form>
                <?php endif; ?>
              </div>
            </details>
          </div>
        </article>
      <?php endforeach; ?>
    </div>
    <?= bms_admin_page_links($currentPage, $totalPages, $pageUrl, 'Stream post pagination') ?>
    <p class="content-results-summary">Showing <?= $pageOffset + 1 ?> to <?= $pageOffset + count($items) ?> of <?= $totalItems ?> post<?= $totalItems === 1 ? '' : 's' ?><?= $q !== '' ? ' matching your search' : '' ?>. Selection applies to this page.</p>
  <?php endif; ?>
  <p class="content-results-summary">All excludes Trash. Pinned posts are also included in Published.</p>
</section>
<?php bms_admin_footer(); ?>
