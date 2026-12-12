<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/editor-recovery.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');

$before = max(0, (int)($_POST['before'] ?? $_GET['before'] ?? 0));
$screenUrl = static fn(int $before): string => bms_admin_url('editor-recovery.php' . ($before > 0 ? '?before=' . $before : ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $postId = (int)($_POST['post_id'] ?? 0);
    $ordinals = array_map('intval', array_filter(explode(',', (string)($_POST['blocks'] ?? '')), static fn(string $value): bool => ctype_digit($value)));
    try {
        bms_require_capability('edit_content');
        $row = bms_editor_recovery_row($postId);
        if ($row !== null && in_array((string)$row['status'], ['published', 'scheduled'], true)) {
            bms_require_capability('publish_content');
        }
        if ($row !== null && (string)$row['post_type'] === 'page') {
            bms_require_capability('manage_pages');
        }
        if ($ordinals === []) {
            throw new BmsEditorRecoveryRefused('Choose a block to restore. Nothing was restored.');
        }
        $result = bms_editor_recovery_restore($postId, $ordinals, (string)($_POST['content_hash'] ?? ''), (string)($_POST['plan'] ?? ''));
        bms_flash('Restored ' . $result['restored'] . ' block' . ($result['restored'] === 1 ? '' : 's') . ' in “' . $result['title'] . '”. The version before the restore is kept as a revision.', 'success');
    } catch (Throwable $e) {
        // A refused restore says why in its own words (BmsEditorRecoveryRefused);
        // any other failure shows the general message.
        bms_log_admin_exception('editor-recovery', $e);
        bms_admin_flash_exception($e, 'The restore failed. Nothing was restored.');
    }
    bms_redirect($screenUrl($before));
}

$screen = null;
$loadError = '';
try {
    $screen = bms_editor_recovery_page($before);
} catch (Throwable $e) {
    bms_log_admin_exception('editor-recovery', $e);
    $loadError = bms_admin_exception_message($e, 'The posts could not be checked. Nothing was changed. Try again, and check System Check if it keeps failing.');
}

$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$statusLabel = static fn(array $item): string => match ($item['status']) { 'published' => 'Published', 'scheduled' => 'Scheduled', default => 'Draft' };
$typeLabel = static fn(array $item): string => $item['post_type'] === 'page' ? 'Page' : 'Stream Post';
$editUrl = static function (array $item): string {
    if ($item['post_type'] === 'page') {
        return bms_admin_url('page-edit.php?type=' . ($item['status'] === 'published' ? 'published' : 'draft') . '&file=' . rawurlencode($item['filename']));
    }
    return bms_admin_url('edit.php?type=' . rawurlencode($item['status']) . '&file=' . rawurlencode($item['filename']));
};
$revisionUrl = static fn(array $item, array $revision): string => bms_admin_url('revisions.php?' . ($item['post_type'] === 'page' ? 'type=page&' : '') . 'view=' . (int)($revision['id'] ?? 0) . '&slug=' . rawurlencode($item['slug']));
$revisionsUrl = static fn(array $item): string => bms_admin_url('revisions.php?' . ($item['post_type'] === 'page' ? 'type=page&' : '') . 'slug=' . rawurlencode($item['slug']));
$title = static fn(array $item): string => $item['title'] !== '' ? $item['title'] : 'Untitled';
$where = static function (array $block): string {
    if ($block['insert'] !== null) {
        return 'Removed from the post';
    }
    return $block['from'] === $block['to'] ? 'Line ' . ($block['from'] + 1) : 'Lines ' . ($block['from'] + 1) . ' to ' . ($block['to'] + 1);
};
$reasons = [
    'edited' => 'This block was also edited after the editor of v0.5.0 to v0.8.7 rewrote it, so it is not restored: compare the revision with the post and edit the post.',
    'edited_in_save' => 'This block was also edited in the save that rewrote it, so it is not restored: compare the revision with the post and edit the post.',
    'ambiguous' => 'This block lines up with more than one earlier block, so it is not restored: compare the revision with the post.',
    'moved' => 'This block is in another place than in the revision, so it is not restored: compare the revision with the post.',
    'removed' => 'The editor of v0.5.0 to v0.8.7 removed blocks like this one, but it may also have been deleted on purpose, so it is not put back: compare the revision with the post.',
    'address' => 'A link in this block was given an address that this revision does not have, so it is not restored: compare the revision with the post.',
];
$restoreForm = static function (array $item, array $plan, string $label, string $description) use ($escape, $before): string {
    return '<form method="post" class="inline-form">'
        . '<input type="hidden" name="csrf_token" value="' . $escape(bms_csrf_token()) . '">'
        . '<input type="hidden" name="post_id" value="' . (int)$item['post_id'] . '">'
        . '<input type="hidden" name="blocks" value="' . $escape(implode(',', array_keys($plan))) . '">'
        . '<input type="hidden" name="content_hash" value="' . $escape($item['content_hash']) . '">'
        . '<input type="hidden" name="plan" value="' . $escape(bms_editor_recovery_plan_fingerprint((int)$item['post_id'], $plan)) . '">'
        . '<input type="hidden" name="before" value="' . (int)$before . '">'
        . '<button type="submit" class="button-link secondary">' . $escape($label) . '<span class="screen-reader-text"> ' . $escape($description) . '</span></button>'
        . '</form>';
};
$text = static fn(string $value, bool $cut): string => '<pre class="diff-view">' . htmlspecialchars($value . ($cut ? "\n…" : ''), ENT_QUOTES, 'UTF-8') . '</pre>';

$found = (int)($screen['found'] ?? 0);
$unsure = (int)($screen['unsure'] ?? 0);
$first = (int)($screen['newer_posts'] ?? 0) + 1;
$last = (int)($screen['newer_posts'] ?? 0) + (int)($screen['examined'] ?? 0);

bms_admin_header('Recovery');
echo bms_admin_recovery_views('editor-recovery.php');
?>
<div class="system-workspace">
  <p class="system-intro">Blocks of your Stream Posts and Pages that the editor of v0.5.0 to v0.8.7 rewrote when a post was saved from the full editor, such as nested lists made flat, lists numbered again from 1, link and image titles, code languages and alternative text changed, and hard-wrapped lines joined, with the block as an earlier revision of the same post had it. Reading this page changes nothing. A block changes only when you choose Restore.</p>
  <p class="system-note">A Page has revisions only of the saves made since Pages began keeping them, so a Page edited before has no earlier version to compare. Links written as <code>#</code> are also listed under <a href="<?= $escape(bms_admin_url('link-recovery.php')) ?>">Links</a>; restoring a block here puts back its links’ addresses too.</p>
  <?php if ($screen === null): ?>
    <div class="notice-stack"><div class="flash notice error" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Posts could not be read</strong><p><?= $escape($loadError) ?></p></div></div></div>
  <?php else: ?>
    <dl class="system-summary">
      <div><dt>Posts and Pages with revisions</dt><dd><?= (int)$screen['total_posts'] ?></dd></div>
      <div><dt>Checked on this page</dt><dd><?= $screen['examined'] > 0 ? ($first === $last ? 'Post ' . $first : 'Posts ' . $first . ' to ' . $last) . ', newest first' : 'None' ?></dd></div>
      <div><dt>Rewritten blocks on this page</dt><dd><?= $found ?> found, <?= $unsure ?> unsure</dd></div>
    </dl>

    <?php if ($screen['items'] === [] && $screen['before'] === 0 && !$screen['more']): ?>
    <section class="system-section" id="rewritten-blocks">
      <div class="settings-empty-state"><h2>No rewritten blocks were found.</h2><p class="meta"><?= (int)$screen['total_posts'] === 0 ? 'No Stream Post or Page has a revision, so there is nothing to compare.' : 'No Stream Post or Page holds a block that the editor of v0.5.0 to v0.8.7 made of a block in one of its revisions.' ?></p></div>
    </section>
    <?php else: ?>
    <section class="system-section" id="rewritten-blocks" aria-labelledby="rewritten-blocks-heading">
      <div class="settings-record-heading"><div><h2 id="rewritten-blocks-heading">Rewritten blocks</h2><p class="meta">Each block is shown as it is now and as the earlier revision had it. A block is found when the post holds exactly what the editor of v0.5.0 to v0.8.7 made of the earlier block; Restore puts the earlier block back and changes nothing else. The version before the restore is kept as a revision. A block marked unsure is not restored: compare the revision with the post and choose.</p></div><span class="operation-risk-label is-sensitive">Restore writes the post</span></div>
      <?php if ($screen['items'] === []): ?>
        <div class="settings-empty-state"><h3>None in these posts.</h3><p class="meta">No post checked on this page holds a block that the editor of v0.5.0 to v0.8.7 rewrote.<?= $screen['more'] ? ' Older posts are checked on the next page.' : '' ?></p></div>
      <?php else: ?>
        <div class="import-preview-list">
        <?php foreach ($screen['items'] as $item): ?>
          <?php
          $foundBlocks = array_values(array_filter($item['blocks'], static fn(array $block): bool => $block['state'] === 'found'));
          $all = bms_editor_recovery_plan($item['blocks'], array_column($foundBlocks, 'ordinal'));
          ?>
          <article class="import-preview-item" id="editor-recovery-item-<?= (int)$item['post_id'] ?>">
            <div class="import-preview-meta"><span><?= $escape($typeLabel($item)) ?></span><span><?= $escape($statusLabel($item)) ?></span></div>
            <h3><?= $escape($title($item)) ?></h3>
            <div class="settings-inline-actions">
              <a class="system-text-link" href="<?= $escape($editUrl($item)) ?>">Open in the editor<span class="screen-reader-text">: <?= $escape($title($item)) ?></span></a>
              <?php if (count($all) > 1): ?>
                <?= $restoreForm($item, $all, 'Restore all ' . count($all) . ' blocks', 'in “' . $title($item) . '”') ?>
              <?php endif; ?>
            </div>
            <?php if (!empty($item['revisions_capped'])): ?><p class="system-note">Only this post’s newest revisions were compared: it has more than this screen reads for one post. A block the editor of v0.5.0 to v0.8.7 rewrote in an older save is not listed here; its older revisions are in <a href="<?= $escape($revisionsUrl($item)) ?>">Revisions</a>.</p><?php endif; ?>
            <?php if (!empty($item['unreadable'])): ?><p class="system-note">One of this post’s revisions holds text this check cannot convert as the editor of v0.5.0 to v0.8.7 did, so revisions older than it were not compared.</p><?php endif; ?>
            <?php foreach ($item['blocks'] as $block): ?>
              <?php $revision = (array)$block['revision']; $number = (int)$block['ordinal'] + 1; ?>
              <div class="system-check-row" id="editor-recovery-<?= (int)$item['post_id'] ?>-block-<?= $number ?>">
                <span class="static-pill <?= $block['state'] === 'found' ? 'generated' : 'warning' ?>"><?= $block['state'] === 'found' ? 'FOUND' : 'UNSURE' ?></span>
                <div>
                  <h4>Block <?= $number ?><span class="screen-reader-text"> of “<?= $escape($title($item)) ?>”</span></h4>
                  <dl class="system-facts">
                    <div><dt>Where</dt><dd><?= $escape($where($block)) ?></dd></div>
                    <div><dt>What changed</dt><dd><?= $escape(implode(', ', $block['changes'])) ?></dd></div>
                    <div><dt>Now</dt><dd><?= $block['insert'] !== null ? 'Not in the post' : $text((string)$block['current'], (bool)$block['current_cut']) ?></dd></div>
                    <div><dt>Original</dt><dd><?= $text((string)$block['original'], (bool)$block['original_cut']) ?></dd></div>
                    <div><dt>Earlier revision</dt><dd><a class="system-text-link" href="<?= $escape($revisionUrl($item, $revision)) ?>"><?= $escape(bms_format_stored_datetime((string)($revision['created_at'] ?? '')) ?: 'Revision ' . (int)($revision['id'] ?? 0)) ?></a></dd></div>
                  </dl>
                  <?php if ($block['original_cut'] || $block['current_cut']): ?><p class="system-note">The text is shortened here; Compare Revision shows all of it.</p><?php endif; ?>
                  <div class="settings-inline-actions">
                    <?php if ($block['state'] === 'found' && isset($all[(int)$block['ordinal']])): ?>
                      <?= $restoreForm($item, [(int)$block['ordinal'] => $all[(int)$block['ordinal']]], 'Restore', 'block ' . $number . ' of “' . $title($item) . '”') ?>
                    <?php endif; ?>
                    <a class="system-text-link" href="<?= $escape(bms_admin_url('compare-revision.php?id=' . (int)($revision['id'] ?? 0))) ?>">Compare Revision<span class="screen-reader-text">: block <?= $number ?> of “<?= $escape($title($item)) ?>”</span></a>
                  </div>
                  <?php if ($block['state'] === 'unsure'): ?><p class="meta"><?= $escape($reasons[$block['reason']] ?? 'This block is not restored: compare the revision with the post.') ?></p><?php endif; ?>
                </div>
              </div>
            <?php endforeach; ?>
          </article>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>
    <?php endif; ?>

    <?php if ($screen['before'] > 0 || $screen['more']): ?>
      <nav class="import-pagination" aria-label="Editor recovery pages">
        <?php if ($screen['before'] > 0): ?><a class="button-link secondary" href="<?= $escape($screenUrl(0)) ?>">Newest posts</a><?php else: ?><span></span><?php endif; ?>
        <span><?= (int)$screen['examined'] ?> of <?= (int)$screen['total_posts'] ?> posts checked on this page</span>
        <?php if ($screen['more']): ?><a class="button-link secondary" rel="next" href="<?= $escape($screenUrl((int)$screen['next'])) ?>">Older posts</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php bms_admin_footer(); ?>
