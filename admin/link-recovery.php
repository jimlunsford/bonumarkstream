<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/link-recovery.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');

$requestedPage = max(1, (int)($_POST['page'] ?? $_GET['page'] ?? 1));
$screenUrl = static fn(int $page): string => bms_admin_url('link-recovery.php' . ($page > 1 ? '?page=' . $page : ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $postId = (int)($_POST['post_id'] ?? 0);
    $ordinals = array_map('intval', array_filter(explode(',', (string)($_POST['links'] ?? '')), static fn(string $value): bool => ctype_digit($value)));
    try {
        bms_require_capability('edit_content');
        $row = bms_link_recovery_row($postId);
        if ($row !== null && in_array((string)$row['status'], ['published', 'scheduled'], true)) {
            bms_require_capability('publish_content');
        }
        if ($row !== null && (string)$row['post_type'] === 'page') {
            bms_require_capability('manage_pages');
        }
        if ($ordinals === []) {
            throw new BmsLinkRecoveryRefused('Choose a link to restore. Nothing was restored.');
        }
        $result = bms_link_recovery_restore($postId, $ordinals, (string)($_POST['content_hash'] ?? ''), (string)($_POST['plan'] ?? ''));
        bms_flash('Restored ' . $result['restored'] . ' link' . ($result['restored'] === 1 ? '' : 's') . ' in “' . $result['title'] . '”. The version before the restore is kept as a revision.', 'success');
    } catch (Throwable $e) {
        // A refused restore says why in its own words (BmsLinkRecoveryRefused);
        // any other failure shows the general message.
        bms_log_admin_exception('link-recovery', $e);
        bms_admin_flash_exception($e, 'The restore failed. Nothing was restored.');
    }
    bms_redirect($screenUrl($requestedPage));
}

$screen = null;
$loadError = '';
try {
    $screen = bms_link_recovery_page($requestedPage);
} catch (Throwable $e) {
    bms_log_admin_exception('link-recovery', $e);
    $loadError = bms_admin_exception_message($e, 'The posts could not be checked. Nothing was changed. Try again, and check System Check if it keeps failing.');
}

$typeLabel = static fn(array $item): string => $item['post_type'] === 'page' ? 'Page' : 'Stream Post';
$statusLabel = static fn(array $item): string => match ($item['status']) { 'published' => 'Published', 'scheduled' => 'Scheduled', default => 'Draft' };
$editUrl = static fn(array $item): string => bms_admin_url(($item['post_type'] === 'page' ? 'page-edit.php' : 'edit.php') . '?id=' . (int)$item['post_id']);
$linkText = static function (array $link): string {
    $text = trim(preg_replace('/\s+/u', ' ', (string)$link['label']) ?? (string)$link['label']);
    if ($text === '') {
        return $link['kind'] === 'image' ? 'No alternative text' : 'No link text';
    }
    return bms_text_length($text) > 120 ? bms_text_substr($text, 0, 120) . '…' : $text;
};
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
// The sentence a link stands in, and the line before it where the sentence does not tell it from another.
$standsIn = static fn(string $sentence, string $after): string => match (true) {
    $sentence !== '' && $after !== '' => 'In “' . $sentence . '”, after “' . $after . '”',
    $sentence !== '' => 'In “' . $sentence . '”',
    $after !== '' => 'After “' . $after . '”',
    default => '',
};
// Each earlier address, with where it stood when that is not where the link stands now.
$earlierAddresses = static function (array $link) use ($escape, $standsIn): string {
    $addresses = $link['state'] === 'found' ? [(string)$link['original']] : (array)$link['candidates'];
    return implode(' or ', array_map(static function (string $address) use ($link, $escape, $standsIn): string {
        $then = $standsIn(...$link['places'][$address]);
        return '<code>' . $escape($address) . '</code>' . ($then !== '' && $then !== $standsIn($link['sentence'], $link['after']) ? '<p class="meta">' . $escape($then) . '</p>' : '');
    }, $addresses)) . (!empty($link['more']) ? ' or another address in that revision' : '');
};
$unsureReasons = [
    'moved' => 'This link is in another place in that revision, so it is not restored.',
    'words' => 'Other words are around this link in that revision, so it is not restored.',
    'uneven' => 'The links with this text do not line up one to one with that revision, so it is not restored.',
    'ambiguous' => 'More than one link with this text could be the one, so it is not restored.',
];
$restoreForm = static function (array $item, array $plan, string $label, string $description, string $class) use ($escape, $screen): string {
    return '<form method="post" class="inline-form">'
        . '<input type="hidden" name="csrf_token" value="' . $escape(bms_csrf_token()) . '">'
        . '<input type="hidden" name="post_id" value="' . (int)$item['post_id'] . '">'
        . '<input type="hidden" name="links" value="' . $escape(implode(',', array_keys($plan))) . '">'
        . '<input type="hidden" name="content_hash" value="' . $escape($item['content_hash']) . '">'
        . '<input type="hidden" name="plan" value="' . $escape(bms_link_recovery_plan_fingerprint((int)$item['post_id'], $plan)) . '">'
        . '<input type="hidden" name="page" value="' . (int)($screen['page'] ?? 1) . '">'
        . '<button type="submit" class="' . $escape($class) . '">' . $escape($label) . '<span class="screen-reader-text"> ' . $escape($description) . '</span></button>'
        . '</form>';
};

$withOriginal = [];
$unknown = [];
$foundCount = 0;
$unsureCount = 0;
$unknownCount = 0;
foreach ($screen['items'] ?? [] as $item) {
    $earlier = array_values(array_filter($item['links'], static fn(array $link): bool => $link['state'] !== 'unknown'));
    $missing = array_values(array_filter($item['links'], static fn(array $link): bool => $link['state'] === 'unknown'));
    if ($earlier !== []) {
        $withOriginal[] = ['item' => $item, 'links' => $earlier];
    }
    if ($missing !== []) {
        $unknown[] = ['item' => $item, 'links' => $missing];
    }
    foreach ($item['links'] as $link) {
        $foundCount += $link['state'] === 'found' ? 1 : 0;
        $unsureCount += $link['state'] === 'unsure' ? 1 : 0;
        $unknownCount += $link['state'] === 'unknown' ? 1 : 0;
    }
}
$multiplePages = $screen !== null && $screen['pages'] > 1;

bms_admin_header('Recovery');
echo bms_admin_recovery_views('link-recovery.php');
?>
<div class="system-workspace">
  <p class="system-intro">Links and images that point at <code>#</code> instead of an address, with the address an earlier revision of the same post had in their place. Reading this page changes nothing. A link changes only when you choose Restore.</p>
  <p class="system-note">Other changes the editor of v0.5.0 to v0.8.7 made to a post, such as flattened lists or dropped titles, are listed under <a href="<?= htmlspecialchars(bms_admin_url('editor-recovery.php'), ENT_QUOTES, 'UTF-8') ?>">Editor</a>.</p>
  <?php if ($screen === null): ?>
    <div class="notice-stack"><div class="flash notice error" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Links could not be read</strong><p><?= htmlspecialchars($loadError, ENT_QUOTES, 'UTF-8') ?></p></div></div></div>
  <?php elseif ($screen['total_items'] === 0): ?>
    <section class="system-section">
      <div class="settings-empty-state"><h2>No links point at #.</h2><p class="meta">Every link and image in your posts and Pages has an address, so there is nothing to recover.</p></div>
    </section>
  <?php else: ?>
    <dl class="system-summary">
      <div><dt>Posts and Pages with # links</dt><dd><?= (int)$screen['total_items'] ?></dd></div>
      <div><dt>Links pointing at #</dt><dd><?= (int)$screen['total_links'] ?></dd></div>
      <div><dt><?= $multiplePages ? 'On this page' : 'Earlier addresses' ?></dt><dd><?= $foundCount ?> found, <?= $unsureCount ?> unsure, <?= $unknownCount ?> unknown</dd></div>
    </dl>

    <section class="system-section" id="links-with-original" aria-labelledby="links-with-original-heading">
      <div class="settings-record-heading"><div><h2 id="links-with-original-heading">Links with an original</h2><p class="meta">An earlier revision had an address in the same place, next to the same link text. Restore puts that address back and changes nothing else. The version before the restore is kept as a revision. A link marked unsure is not restored: compare the sentences, open the post and choose.</p></div><span class="operation-risk-label is-sensitive">Restore writes the post</span></div>
      <?php if ($withOriginal === []): ?>
        <div class="settings-empty-state"><h3><?= $multiplePages ? 'None on this page.' : 'No earlier addresses were found.' ?></h3><p class="meta">No revision has an address in the place of <?= $multiplePages ? 'the links on this page' : 'these links' ?>. They are listed under Original unknown.</p></div>
      <?php else: ?>
        <div class="import-preview-list">
        <?php foreach ($withOriginal as ['item' => $item, 'links' => $links]): ?>
          <?php
          $restorable = bms_link_recovery_item_restorable($item);
          $plan = $restorable ? bms_link_recovery_plan($item['links'], array_column($links, 'ordinal')) : [];
          ?>
          <article class="import-preview-item" id="link-recovery-item-<?= (int)$item['post_id'] ?>">
            <div class="import-preview-meta"><span><?= $escape($typeLabel($item)) ?></span><span><?= $escape($statusLabel($item)) ?></span></div>
            <h3><?= $escape($item['title'] !== '' ? $item['title'] : 'Untitled') ?></h3>
            <div class="settings-inline-actions">
              <a class="system-text-link" href="<?= $escape($editUrl($item)) ?>">Open in the editor<span class="screen-reader-text">: <?= $escape($item['title']) ?></span></a>
              <?php if (count($plan) > 1): ?>
                <?= $restoreForm($item, $plan, 'Restore all ' . count($plan) . ' links', 'in “' . $item['title'] . '”', 'button-link secondary') ?>
              <?php endif; ?>
            </div>
            <?php if (!$restorable): ?>
              <p class="system-note">Pages keep revisions once the upgrade has finished, so Restore is not offered here yet: it could not keep the version before it. Put the address back in the Page editor.</p>
            <?php endif; ?>
            <div class="settings-record-header settings-history-record"><span>Link text</span><span>Earlier address</span><span>Now</span><span>Result</span><span>Earlier revision</span></div>
            <div class="settings-record-list">
              <?php foreach ($links as $link): ?>
                <?php $revision = (array)($link['revision'] ?? []); ?>
                <article class="settings-history-record">
                  <div class="settings-record-cell is-primary"><span class="settings-mobile-label">Link text</span><strong><?= $escape($linkText($link)) ?></strong><?php if ($link['kind'] === 'image'): ?><small>Image</small><?php endif; ?><?php $where = $standsIn($link['sentence'], $link['after']); ?><?php if ($where !== ''): ?><p class="meta"><?= $escape($where) ?></p><?php endif; ?></div>
                  <div class="settings-record-cell"><span class="settings-mobile-label">Earlier address</span><?= $earlierAddresses($link) ?></div>
                  <div class="settings-record-cell"><span class="settings-mobile-label">Now</span><code>#</code></div>
                  <div class="settings-record-cell"><span class="settings-mobile-label">Result</span><span class="static-pill <?= $link['state'] === 'found' ? 'generated' : 'warning' ?>"><?= $link['state'] === 'found' ? 'FOUND' : 'UNSURE' ?></span></div>
                  <div class="settings-record-cell"><span class="settings-mobile-label">Earlier revision</span>
                    <a class="system-text-link" href="<?= $escape(bms_admin_url('revisions.php?post_id=' . (int)$item['post_id'] . '&view=' . (int)($revision['id'] ?? 0))) ?>"><?= $escape(bms_format_stored_datetime((string)($revision['created_at'] ?? '')) ?: 'Revision ' . (int)($revision['id'] ?? 0)) ?></a>
                    <?php if ($link['state'] === 'found' && isset($plan[(int)$link['ordinal']])): ?>
                      <?= $restoreForm($item, [(int)$link['ordinal'] => $plan[(int)$link['ordinal']]], 'Restore', '“' . $linkText($link) . '” in “' . $item['title'] . '”', 'button-link secondary') ?>
                    <?php elseif ($link['state'] === 'unsure'): ?>
                      <p class="meta"><?= $escape($unsureReasons[$link['reason'] ?? ''] ?? $unsureReasons['ambiguous']) ?></p>
                    <?php endif; ?>
                  </div>
                </article>
              <?php endforeach; ?>
            </div>
          </article>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <section class="system-section" id="links-original-unknown" aria-labelledby="links-original-unknown-heading">
      <div class="settings-record-heading"><div><h2 id="links-original-unknown-heading">Original unknown</h2><p class="meta">No earlier revision has an address in the place of these links: a Page has revisions only of the saves made since Pages began keeping them, and a link may have been written as # from the start. If you know the address, put it back in the editor.</p></div></div>
      <?php if ($unknown === []): ?>
        <div class="settings-empty-state"><h3><?= $multiplePages ? 'None on this page.' : 'None.' ?></h3><p class="meta">An earlier address was found for every link <?= $multiplePages ? 'on this page' : 'that points at #' ?>.</p></div>
      <?php else: ?>
        <div class="import-preview-list">
        <?php foreach ($unknown as ['item' => $item, 'links' => $links]): ?>
          <article class="import-preview-item" id="link-recovery-unknown-<?= (int)$item['post_id'] ?>">
            <div class="import-preview-meta"><span><?= $escape($typeLabel($item)) ?></span><span><?= $escape($statusLabel($item)) ?></span></div>
            <h3><?= $escape($item['title'] !== '' ? $item['title'] : 'Untitled') ?></h3>
            <ul class="import-problem-list">
              <?php foreach ($links as $link): ?>
                <li><span class="import-problem-name"><?= $escape($linkText($link)) ?></span><?= $link['kind'] === 'image' ? ' (image)' : '' ?><?php $where = $standsIn($link['sentence'], $link['after']); ?><?= $where !== '' ? ', ' . $escape(lcfirst($where)) . ',' : '' ?> points at <code>#</code>.</li>
              <?php endforeach; ?>
            </ul>
            <?php if (!empty($item['revisions_capped'])): ?><p class="system-note">Only the newest <?= BMS_LINK_RECOVERY_MAX_REVISIONS ?> revisions of this post were read.</p><?php endif; ?>
            <a class="system-text-link" href="<?= $escape($editUrl($item)) ?>">Open in the editor<span class="screen-reader-text">: <?= $escape($item['title']) ?></span></a>
          </article>
        <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </section>

    <?php if ($multiplePages): ?>
      <nav class="import-pagination" aria-label="Link recovery pages">
        <?php if ($screen['page'] > 1): ?><a class="button-link secondary" rel="prev" href="<?= $escape($screenUrl($screen['page'] - 1)) ?>">Previous</a><?php endif; ?>
        <span>Page <?= (int)$screen['page'] ?> of <?= (int)$screen['pages'] ?></span>
        <?php if ($screen['page'] < $screen['pages']): ?><a class="button-link secondary" rel="next" href="<?= $escape($screenUrl($screen['page'] + 1)) ?>">Next</a><?php endif; ?>
      </nav>
    <?php endif; ?>
  <?php endif; ?>
</div>
<?php bms_admin_footer(); ?>
