<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

// Delete the revisions of a post or a Page that is gone for good. The list
// offers it for no other, and bms_delete_revisions_of_gone_post() checks again.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $ofPage = bms_request_text($_POST, 'type') === 'page';
    if ($ofPage) {
        bms_require_capability('manage_pages');
    }
    $of = [bms_request_content_id($_POST, 'post_id'), trim(bms_request_text($_POST, 'slug')), $ofPage ? 'page' : 'stream'];
    try {
        $title = (string)(bms_revisions_of_gone_post(...$of)['title'] ?? '');
        $deleted = bms_delete_revisions_of_gone_post(...$of);
        bms_flash('Permanently deleted ' . ($deleted === 1 ? 'the revision' : 'all ' . $deleted . ' revisions') . ' of “' . $title . '”.', 'success');
    } catch (Throwable $e) {
        bms_log_admin_exception('revisions-delete', $e);
        bms_admin_flash_exception($e, 'The revisions could not be deleted. Please try again.');
    }
    bms_redirect(bms_admin_url('revisions.php' . ($ofPage ? '?type=page' : '')));
}

// A post's revisions are addressed by its id (Work 65F): post_id lists the
// revisions of that Stream Post or Page, in any status. The older address by
// slug, with type=page for a Page, redirects to the post's id, or still lists
// the revisions with that slug when no post has it.
$byPostId = isset($_GET['post_id']);
$postId = $byPostId ? bms_request_content_id($_GET, 'post_id') : 0;
$listPost = $byPostId ? bms_revision_list_post($postId) : null;
// What is left of a post that was deleted for good has its id too.
$gone = $byPostId && $listPost === null ? bms_revisions_of_gone_post($postId) : null;
if ($gone !== null) {
    $listPost = ['slug' => '', 'post_type' => $gone['post_type']];
}
$slug = $byPostId ? (string)($listPost['slug'] ?? '') : trim((string)($_GET['slug'] ?? ''));
$viewId = (int)($_GET['view'] ?? 0);
$viewRevision = $viewId > 0 ? bms_get_revision($viewId) : null;
if ($viewRevision) {
    bms_require_revision_access($viewRevision);
}
// The revisions of Stream Posts, or with type=page of Pages; a revision
// that is open is listed with its own kind.
$postType = $listPost !== null ? (string)$listPost['post_type'] : (isset($_GET['type']) ? ((string)$_GET['type'] === 'page' ? 'page' : 'stream') : ($viewRevision ? bms_revision_post_type($viewRevision) : 'stream'));
$isPage = $postType === 'page';
if ($isPage) {
    bms_require_capability('manage_pages');
}
if (!$byPostId && $slug !== '') {
    bms_admin_redirect_to_content_id('revisions.php', bms_revision_list_post_id($slug, $postType), ['type', 'slug'], 'post_id');
}
if (!$byPostId && $slug !== '') {
    $gone = bms_revisions_of_gone_post(0, $slug, $postType);
}
// An id that names no post lists nothing. A post's revisions are those that
// name it by its id, and those kept without its id under its slug.
$requestedPage = max(1, (int)(filter_var($_GET['page'] ?? 1, FILTER_VALIDATE_INT) ?: 1));
$list = $byPostId && $listPost === null
    ? ['items' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1]
    : bms_revisions_page($slug !== '' ? $slug : null, $postType, $listPost !== null ? $postId : 0, 50, $requestedPage);
$revisions = $list['items'];
$firstShown = ($list['page'] - 1) * 50 + 1;
$listUrl = static function (array $query) use ($isPage, $listPost, $postId): string {
    $query = $listPost !== null
        ? ['post_id' => (string)$postId, 'view' => (string)($query['view'] ?? ''), 'page' => (string)($query['page'] ?? '')]
        : ['type' => $isPage ? 'page' : ''] + $query;
    $query = array_filter($query, static fn(string $value): bool => $value !== '');
    return bms_admin_url('revisions.php' . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''));
};

$onPage = $list['page'] > 1 ? (string)$list['page'] : '';
$shownSlug = $slug !== '' ? $slug : (string)($gone['slug'] ?? '');
$title = ($isPage ? 'Page revisions' : 'Revisions') . ($shownSlug !== '' ? ': ' . $shownSlug : '');
bms_admin_header($title, $isPage ? [
    ['label' => 'Pages', 'href' => bms_admin_url('pages.php'), 'style' => 'secondary'],
    ['label' => 'Trash', 'href' => bms_admin_url('pages.php?status=trash'), 'style' => 'secondary'],
] : [
    ['label' => 'Stream Posts', 'href' => bms_admin_url('content.php'), 'style' => 'secondary'],
    ['label' => 'Trash', 'href' => bms_admin_url('content.php?status=trash'), 'style' => 'secondary'],
], $isPage ? 'page-edit.php' : '');
?>
<?php if ($viewRevision): ?>
  <?php
    // A revision without its text in the database may have it in its file
    // under content/revisions/, read as Restore reads it.
    $revisionSource = (string)($viewRevision['content_body'] ?? '');
    if ($revisionSource === '') {
        $revisionSource = (string)bms_revision_file_text((string)($viewRevision['markdown_path'] ?? ''));
    }
    // Restore is offered only for a revision with something to restore.
    $canRestore = bms_revision_has_content($viewRevision);
    $viewedPost = $canRestore ? bms_revision_compared_post($viewRevision) : null;
    if ($viewedPost !== null) {
        bms_require_content_file_access((string)$viewedPost['section'], (string)$viewedPost['filename'], 'edit_content', $viewedPost);
    }
  ?>
  <?= $viewedPost !== null ? bms_revision_other_changes_markup($viewRevision, $viewedPost) : '' ?>
  <section class="panel revision-view-panel">
    <div class="section-header-row">
      <div>
        <h2>Revision Content</h2>
        <p class="meta"><?= htmlspecialchars(bms_format_stored_datetime((string)$viewRevision['created_at']), ENT_QUOTES, 'UTF-8') ?> · <?= htmlspecialchars((string)($viewRevision['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
      </div>
      <?php if ($canRestore): ?>
      <form method="post" action="<?= htmlspecialchars(bms_admin_url('restore-revision.php'), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="revision_id" value="<?= (int)$viewRevision['id'] ?>">
        <button type="submit" class="primary-button">Restore as Draft</button>
      </form>
      <form method="post" action="<?= htmlspecialchars(bms_admin_url('restore-revision.php'), ENT_QUOTES, 'UTF-8') ?>" data-confirm="Restore this revision over the current content? Bonumark Stream will archive the current version first.">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="revision_id" value="<?= (int)$viewRevision['id'] ?>">
        <input type="hidden" name="restore_mode" value="current">
        <button type="submit" class="secondary-button">Restore Over Current</button>
      </form>
      <?php endif; ?>
    </div>
    <?php if ($revisionSource === ''): ?>
      <div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Warning</strong><p>This revision content is unavailable.</p></div></div></div>
    <?php else: ?>
      <textarea class="revision-source-view" readonly><?= htmlspecialchars($revisionSource, ENT_QUOTES, 'UTF-8') ?></textarea>
    <?php endif; ?>
  </section>
<?php endif; ?>

<?php if ($gone !== null): ?>
  <?php
    $goneCount = $gone['count'] === 1 ? '1 revision' : $gone['count'] . ' revisions';
    // A draft made from one keeps the address because it was public, which only they say.
    $addressFollows = $gone['address_of'] === '' ? '' : 'Without them the address of “' . $gone['address_of'] . '”, which was public, follows its ' . ($isPage ? 'title' : 'words') . ' again until it is published.';
  ?>
  <section class="panel revision-gone-panel">
    <h2>This <?= $isPage ? 'Page' : 'post' ?> was deleted for good</h2>
    <p><?= $gone['count'] === 1 ? 'One revision is' : $gone['count'] . ' revisions are' ?> left of “<?= htmlspecialchars($gone['title'], ENT_QUOTES, 'UTF-8') ?>”. Restore as Draft makes a new <?= $isPage ? 'Page' : 'post' ?> from one. They stay here, and in a Full export, until you delete them.<?= $addressFollows !== '' ? ' ' . htmlspecialchars($addressFollows, ENT_QUOTES, 'UTF-8') : '' ?></p>
    <form method="post" action="<?= htmlspecialchars(bms_admin_url('revisions.php'), ENT_QUOTES, 'UTF-8') ?>" data-confirm="Permanently delete <?= htmlspecialchars($gone['count'] === 1 ? 'the last revision' : 'all ' . $goneCount, ENT_QUOTES, 'UTF-8') ?> of “<?= htmlspecialchars($gone['title'], ENT_QUOTES, 'UTF-8') ?>”? This cannot be undone. Nothing is left of it then.<?= $addressFollows !== '' ? ' ' . htmlspecialchars($addressFollows, ENT_QUOTES, 'UTF-8') : '' ?>">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="type" value="<?= $isPage ? 'page' : 'stream' ?>">
      <?php if ($byPostId): ?><input type="hidden" name="post_id" value="<?= $postId ?>"><?php else: ?><input type="hidden" name="slug" value="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>"><?php endif; ?>
      <button type="submit" class="danger">Delete <?= $goneCount ?> permanently</button>
    </form>
  </section>
<?php endif; ?>

<section class="panel content-list-panel">
  <?php if (!$revisions): ?>
    <div class="empty-state">
      <h2>No revisions found.</h2>
      <p><?= $isPage ? 'Revisions appear after a Page is saved. A Page keeps one each time it is saved; saves made before Pages kept revisions have none.' : 'Revisions appear after drafts or published Stream Posts are edited.' ?></p>
    </div>
  <?php else: ?>
    <p class="content-results-summary"><?= $list['total_pages'] > 1 ? 'Revisions ' . $firstShown . ' to ' . ($firstShown + count($revisions) - 1) . ' of ' . $list['total'] : ($list['total'] === 1 ? '1 revision' : $list['total'] . ' revisions') ?>, newest first.</p>
    <table class="admin-table content-table">
      <thead><tr><th><?= $isPage ? 'Page' : 'Stream Post' ?></th><th>Status</th><th>Author</th><th>Created</th><th>Content</th></tr></thead>
      <tbody>
      <?php foreach ($revisions as $revision): ?>
        <?php
          $exists = !empty($revision['has_content']);
          $revisionPostId = (int)($revision['post_id'] ?? 0);
          $displayTitle = ($isPage ? trim((string)($revision['title'] ?? '')) : bms_stream_listed_title($revision)) ?: (string)$revision['slug'];
        ?>
        <tr>
          <td class="title-column">
            <strong><?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') ?></strong>
            <?php if (!empty($revision['post_gone']) && $gone === null): ?>
              <p class="meta">This <?= $isPage ? 'Page' : 'post' ?> was deleted for good. <a href="<?= htmlspecialchars(bms_admin_url('revisions.php?' . ($revisionPostId > 0 ? 'post_id=' . $revisionPostId : http_build_query(($isPage ? ['type' => 'page'] : []) + ['slug' => (string)$revision['slug']], '', '&', PHP_QUERY_RFC3986))), ENT_QUOTES, 'UTF-8') ?>">See or delete its revisions</a></p>
            <?php endif; ?>
            <div class="row-actions">
              <a href="<?= htmlspecialchars($listUrl(['view' => (string)(int)$revision['id'], 'slug' => $slug, 'page' => $onPage]), ENT_QUOTES, 'UTF-8') ?>">View Content</a>
              <span>|</span>
              <a href="<?= htmlspecialchars(bms_admin_url('compare-revision.php?id=' . (int)$revision['id']), ENT_QUOTES, 'UTF-8') ?>">Compare</a>
              <?php if ($exists): ?>
                <span>|</span>
                <form class="inline-form row-form" method="post" action="<?= htmlspecialchars(bms_admin_url('restore-revision.php'), ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="revision_id" value="<?= (int)$revision['id'] ?>">
                  <button type="submit" class="link-button state-link">Restore as Draft</button>
                </form>
                <span>|</span>
                <form class="inline-form row-form" method="post" action="<?= htmlspecialchars(bms_admin_url('restore-revision.php'), ENT_QUOTES, 'UTF-8') ?>" data-confirm="Restore this revision over the current content? Bonumark Stream will archive the current version first.">
                  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
                  <input type="hidden" name="revision_id" value="<?= (int)$revision['id'] ?>">
                  <input type="hidden" name="restore_mode" value="current">
                  <button type="submit" class="link-button state-link">Restore Current</button>
                </form>
              <?php endif; ?>
            </div>
          </td>
          <td><span class="status-pill <?= htmlspecialchars((string)($revision['status'] ?? 'draft'), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars(ucfirst((string)($revision['status'] ?? 'draft')), ENT_QUOTES, 'UTF-8') ?></span></td>
          <td><?= htmlspecialchars((string)($revision['author_name'] ?? 'Unknown'), ENT_QUOTES, 'UTF-8') ?></td>
          <td><?= htmlspecialchars(bms_format_stored_datetime((string)$revision['created_at']), ENT_QUOTES, 'UTF-8') ?></td>
          <td><?= $exists ? '<span class="static-pill generated">Available</span>' : '<span class="static-pill warning">Unavailable</span>' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?= bms_admin_page_links($list['page'], $list['total_pages'], static fn(int $page): string => $listUrl(['slug' => $slug, 'page' => $page > 1 ? (string)$page : '']), 'Revision pages') ?>
  <?php endif; ?>
</section>
<?php bms_admin_footer(); ?>
