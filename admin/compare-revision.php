<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();

/**
 * Compare matches the lines between the first and last lines both texts
 * share one by one with a table of every pair of them. A table past this
 * many pairs, about 1,000 lines a side, would take more memory than a page
 * should (Work 66D).
 */
const BMS_COMPARE_MAX_PAIRS = 1000000;

/**
 * The lines of $old and $new as [kind, line] pairs: same, removed or added.
 * The lines both texts start and end with are the same; the lines between
 * them are matched one by one while their table stays within
 * BMS_COMPARE_MAX_PAIRS pairs, and past that are shown as removed and then
 * added, with $matched set to false.
 *
 * Every loop counts up, an index that runs from the end is worked out from
 * the count, and each number read back from the table is cast to int: PHP
 * 8.4 and 8.5 with opcache's JIT in function mode found the wrong lines at
 * the end while that loop counted down (a PHP bug; see
 * docs/COMPATIBILITY.md).
 */
function bms_diff_lines(string $old, string $new, ?bool &$matched = null): array
{
    $a = preg_split('/\R/', $old) ?: [];
    $b = preg_split('/\R/', $new) ?: [];
    $countA = count($a);
    $countB = count($b);
    $shorter = min($countA, $countB);
    $start = 0;
    while ($start < $shorter && $a[$start] === $b[$start]) {
        $start++;
    }
    // The lines both texts end with, counted from the end.
    $suffix = 0;
    while ($suffix < $shorter - $start && $a[$countA - 1 - $suffix] === $b[$countB - 1 - $suffix]) {
        $suffix++;
    }
    $endA = $countA - $suffix;
    $endB = $countB - $suffix;
    $out = [];
    for ($k = 0; $k < $start; $k++) {
        $out[] = ['same', $a[$k]];
    }
    $a2 = array_slice($a, $start, $endA - $start);
    $b2 = array_slice($b, $start, $endB - $start);
    $m = count($a2);
    $n = count($b2);
    $matched = ($m + 1) * ($n + 1) <= BMS_COMPARE_MAX_PAIRS;
    if ($matched) {
        // $dp[$i][$j]: the most lines $a2 from $i and $b2 from $j share, in order.
        $dp = array_fill(0, $m + 1, array_fill(0, $n + 1, 0));
        for ($fromEnd = 1; $fromEnd <= $m; $fromEnd++) {
            $i = $m - $fromEnd;
            for ($fromRight = 1; $fromRight <= $n; $fromRight++) {
                $j = $n - $fromRight;
                $dp[$i][$j] = $a2[$i] === $b2[$j]
                    ? (int)$dp[$i + 1][$j + 1] + 1
                    : max((int)$dp[$i + 1][$j], (int)$dp[$i][$j + 1]);
            }
        }
        $i = 0;
        $j = 0;
        while ($i < $m && $j < $n) {
            if ($a2[$i] === $b2[$j]) { $out[] = ['same', $a2[$i]]; $i++; $j++; }
            elseif ((int)$dp[$i + 1][$j] >= (int)$dp[$i][$j + 1]) { $out[] = ['removed', $a2[$i]]; $i++; }
            else { $out[] = ['added', $b2[$j]]; $j++; }
        }
        while ($i < $m) { $out[] = ['removed', $a2[$i++]]; }
        while ($j < $n) { $out[] = ['added', $b2[$j++]]; }
    } else {
        foreach ($a2 as $line) { $out[] = ['removed', $line]; }
        foreach ($b2 as $line) { $out[] = ['added', $line]; }
    }
    for ($k = $endA; $k < $countA; $k++) {
        $out[] = ['same', $a[$k]];
    }
    return $out;
}

$id = (int)($_GET['id'] ?? 0);
$revision = $id > 0 ? bms_get_revision($id) : null;
if (!$revision) {
    bms_admin_error_page('Revision not found', 'The requested revision could not be found.', 404, [
        ['label' => 'Revisions', 'href' => bms_admin_url('revisions.php'), 'style' => 'primary'],
        ['label' => 'Dashboard', 'href' => bms_admin_url(), 'style' => 'secondary'],
    ]);
}
bms_require_revision_access($revision);
// A revision without its text in the database may have it in its file under
// content/revisions/, read as Restore reads it.
$revisionSource = (string)($revision['content_body'] ?? '');
if ($revisionSource === '') {
    $revisionSource = (string)bms_revision_file_text((string)($revision['markdown_path'] ?? ''));
}
$currentSource = '';
$currentLabel = '';
$slug = bms_slugify((string)$revision['slug']);
$postType = bms_revision_post_type($revision);
$revisionPostId = (int)($revision['post_id'] ?? 0);
// The current post is the one the revision belongs to, whatever its slug is
// now. A revision kept without its post's id is compared with the post of
// its type with its slug, published first.
$currentPost = $revisionPostId > 0 ? bms_revision_current_post($revision) : null;
foreach ($revisionPostId > 0 ? [] : ['published', 'draft'] as $status) {
    $currentPost = bms_find_database_content_by_slug_status($slug, $status, $postType);
    if ($currentPost) {
        break;
    }
}
if ($currentPost) {
    bms_require_content_file_access((string)$currentPost['section'], (string)$currentPost['filename'], 'edit_content', $currentPost);
    $currentSource = (string)($currentPost['body'] ?? '');
    $currentLabel = 'database ' . (string)$currentPost['status'] . ' record';
}
$diff = bms_diff_lines($revisionSource, $currentSource, $matched);
// The revisions of the post this revision belongs to, by the post's id; by
// slug only when the revision names no post that is there.
$revisionsPostId = $revisionPostId > 0 && bms_revision_list_post($revisionPostId) !== null
    ? $revisionPostId
    : bms_revision_list_post_id((string)$revision['slug'], $postType);
bms_admin_header('Compare Revision', [
    ['label' => 'Revisions', 'href' => bms_admin_url($revisionsPostId > 0 ? 'revisions.php?post_id=' . $revisionsPostId : 'revisions.php?' . ($postType === 'page' ? 'type=page&' : '') . 'slug=' . urlencode((string)$revision['slug'])), 'style' => 'secondary'],
], $postType === 'page' ? 'page-edit.php' : '');
?>
<section class="panel page-intro-panel"><p class="eyebrow">Revision comparison</p><h2><?= htmlspecialchars((string)($revision['title'] ?: $revision['slug']), ENT_QUOTES, 'UTF-8') ?></h2><p class="meta">Revision from <?= htmlspecialchars(bms_format_stored_datetime((string)$revision['created_at']), ENT_QUOTES, 'UTF-8') ?> compared to <?= htmlspecialchars($currentLabel !== '' ? $currentLabel : 'current content not found', ENT_QUOTES, 'UTF-8') ?>.</p></section>
<section class="panel revision-diff-panel">
  <?php if ($revisionSource === '' || $currentSource === ''): ?><div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Warning</strong><p>One side of the comparison is missing. The available content is shown below.</p></div></div></div><?php endif; ?>
  <?php if (!$matched): ?><div class="notice-stack"><div class="flash notice info" role="status"><span class="notice-icon" aria-hidden="true">i</span><div class="notice-copy"><strong>Note</strong><p>These versions differ in too many lines to match them one by one. The lines they start and end with are shown as unchanged, and the lines between them as removed and then added.</p></div></div></div><?php endif; ?>
  <pre class="diff-view"><?php foreach ($diff as [$type, $line]): ?><span class="diff-line <?= htmlspecialchars($type, ENT_QUOTES, 'UTF-8') ?>"><?= $type === 'added' ? '+ ' : ($type === 'removed' ? '- ' : '  ') ?><?= htmlspecialchars($line, ENT_QUOTES, 'UTF-8') ?></span>
<?php endforeach; ?></pre>
</section>
<?php if (bms_revision_has_content($revision)): ?>
<section class="panel revision-actions-panel">
  <form method="post" action="<?= htmlspecialchars(bms_admin_url('restore-revision.php'), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="revision_id" value="<?= (int)$revision['id'] ?>"><button type="submit">Restore Revision as New Draft</button></form>
  <form method="post" action="<?= htmlspecialchars(bms_admin_url('restore-revision.php'), ENT_QUOTES, 'UTF-8') ?>" data-confirm="Restore this revision over the current content? Bonumark Stream will archive the current version first."><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="revision_id" value="<?= (int)$revision['id'] ?>"><input type="hidden" name="restore_mode" value="current"><button type="submit" class="secondary-button">Restore Over Current</button></form>
</section>
<?php endif; ?>
<?php bms_admin_footer(); ?>
