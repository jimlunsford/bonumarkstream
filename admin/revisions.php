<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

// A post's revisions are addressed by its id (Work 65F): post_id lists the
// revisions of that Stream Post or Page, in any status. The older address by
// slug, with type=page for a Page, redirects to the post's id, or still lists
// the revisions with that slug when no post has it.
$byPostId = isset($_GET['post_id']);
$postId = $byPostId ? bms_request_content_id($_GET, 'post_id') : 0;
$listPost = $byPostId ? bms_revision_list_post($postId) : null;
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
$title = ($isPage ? 'Page revisions' : 'Revisions') . ($slug !== '' ? ': ' . $slug : '');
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
          $displayTitle = ($isPage ? trim((string)($revision['title'] ?? '')) : bms_stream_listed_title($revision)) ?: (string)$revision['slug'];
        ?>
        <tr>
          <td class="title-column">
            <strong><?= htmlspecialchars($displayTitle, ENT_QUOTES, 'UTF-8') ?></strong>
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
