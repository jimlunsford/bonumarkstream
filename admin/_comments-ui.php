<?php
// Admin pages include this file; a direct request for it is refused.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../_bonumark_stream/app/comments.php';
require_once __DIR__ . '/_layout.php';

/** A comment's stored time, which the database keeps in UTC, on the site's clock. */
function bms_comments_admin_date(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        return 'Unknown';
    }

    return bms_format_stored_datetime($value);
}

function bms_comments_admin_status_class(string $status): string
{
    return match ($status) {
        'approved' => 'published',
        'trash' => 'trash',
        default => 'draft',
    };
}

function bms_comments_admin_return_url(string $status, string $query = '', int $page = 1): string
{
    $args = ['status' => $status];
    if ($query !== '') {
        $args['q'] = $query;
    }
    if ($page > 1) {
        $args['page'] = $page;
    }
    return bms_admin_url('comments.php?' . http_build_query($args));
}

/** Same-route confirmation shared by single and bulk native form submissions. */
function bms_comments_admin_delete_confirmation(string $returnUrl, array $ids, bool $bulk): void
{
    $safeReturnUrl = htmlspecialchars($returnUrl, ENT_QUOTES, 'UTF-8');
    $csrf = htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8');
    $previews = [];
    foreach (array_slice($ids, 0, 5) as $id) {
        $comment = bms_find_comment_by_id((int)$id);
        if (!$comment) {
            $previews[] = ['author' => 'Comment no longer available', 'excerpt' => 'This selection cannot be deleted.'];
            continue;
        }
        $body = trim((string)($comment['body'] ?? ''));
        $excerpt = bms_text_substr($body, 0, 160);
        $previews[] = [
            'author' => trim((string)($comment['display_name'] ?? '')) ?: 'Commenter',
            'excerpt' => $excerpt . ($excerpt !== $body ? '…' : ''),
        ];
    }
    bms_admin_header('Comments');
    ?>
    <section class="comments-delete-confirmation" aria-labelledby="comments_delete_title">
      <h2 id="comments_delete_title">Permanently delete <?= count($ids) === 1 ? 'this comment' : count($ids) . ' comments' ?>?</h2>
      <p>The selected comments will be removed permanently. This cannot be undone. Only comments currently in Trash can be deleted.</p>
      <ul class="comments-delete-previews">
        <?php foreach ($previews as $preview): ?>
          <li><strong><bdi><?= htmlspecialchars($preview['author'], ENT_QUOTES, 'UTF-8') ?></bdi></strong><p><?= htmlspecialchars($preview['excerpt'], ENT_QUOTES, 'UTF-8') ?></p></li>
        <?php endforeach; ?>
      </ul>
      <?php if (count($ids) > count($previews)): ?><p class="field-help">And <?= count($ids) - count($previews) ?> more selected comments.</p><?php endif; ?>
      <form method="post" action="<?= $safeReturnUrl ?>">
        <input type="hidden" name="csrf_token" value="<?= $csrf ?>">
        <input type="hidden" name="moderation_action" value="<?= $bulk ? 'bulk_delete' : 'delete' ?>">
        <input type="hidden" name="confirm_delete" value="1">
        <?php foreach ($ids as $id): ?>
          <input type="hidden" name="<?= $bulk ? 'selected[]' : 'comment_id' ?>" value="<?= (int)$id ?>">
        <?php endforeach; ?>
        <div class="comments-confirm-actions">
          <button type="submit" class="comments-confirm-delete">Delete permanently</button>
          <a class="button-link secondary" href="<?= $safeReturnUrl ?>">Cancel</a>
        </div>
      </form>
    </section>
    <?php
    bms_admin_footer();
}
