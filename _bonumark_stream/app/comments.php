<?php
// First, so that a page waits while an upgrade puts its files in place.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/profiles.php';
require_once __DIR__ . '/activitypub-interactions.php';
require_once __DIR__ . '/public-interactions.php';
require_once __DIR__ . '/throttle.php';

function bms_comments_enabled(): bool
{
    return (string)bms_setting_or_config('comments_enabled') === '1';
}

function bms_comment_registration_enabled(): bool
{
    if (function_exists('bms_public_registration_enabled') && function_exists('bms_registration_default_role')) {
        return bms_public_registration_enabled() && bms_registration_default_role() === 'commenter';
    }
    return (string)bms_setting_or_config('comment_registration_enabled') === '1';
}

function bms_comment_ip_hash(): string
{
    // The same network key as sign-in throttling: an IPv4 address, or the
    // /64 network of an IPv6 address.
    return bms_salted_hash('network', bms_client_network_key(bms_client_address()));
}

/** Thrown when a commenter or network has posted too many recent comments. */
final class BmsCommentRateLimitException extends RuntimeException
{
    public function __construct(string $message, private int $retryAfterSeconds)
    {
        parent::__construct($message);
    }

    public function retryAfterSeconds(): int
    {
        return $this->retryAfterSeconds;
    }
}

/**
 * Comment rate limits. Each rule allows at most `max` comments in the last
 * `window` seconds, per account or per network. Every comment saved counts,
 * whatever happens to it later, so spam moved to Trash still counts. The
 * site owner is not limited, and the owner's comments count toward their
 * network's limits.
 *
 * @return list<array{scope:string,window:int,max:int}>
 */
function bms_comment_rate_limits(): array
{
    return [
        ['scope' => 'account', 'window' => 600, 'max' => 5],
        ['scope' => 'account', 'window' => 86400, 'max' => 50],
        ['scope' => 'network', 'window' => 600, 'max' => 10],
        ['scope' => 'network', 'window' => 86400, 'max' => 100],
    ];
}

/**
 * Take a place for one comment under the comment limits, or refuse it with
 * BmsCommentRateLimitException. The comment is recorded first, then counted
 * with the comments before it, so comments sent at the same moment cannot
 * all pass a limit. Returns the id of its hit, which
 * bms_comment_throttle_release() removes if the comment is not saved after
 * all. A comment by someone who is not limited is recorded without a check.
 * The comments are kept in the shared rate limit store, under the account
 * and the network; see throttle.php.
 *
 * When the store cannot be used, including before migration 0039 has
 * created it, comments from limited accounts are refused with a general
 * message, as when their count could not be read; the owner's go through.
 */
function bms_comment_throttle_reserve(int $userId, bool $limited): int
{
    $rules = bms_comment_rate_limits();
    $keys = [(string)$userId, bms_client_network_key(bms_client_address())];
    $keep = max(array_map(static fn(array $rule): int => (int)$rule['window'], $rules));
    try {
        $id = bms_throttle_record('comment', $keys, $keep);
        if (!$limited) {
            return $id;
        }
        foreach ($rules as $rule) {
            $window = (int)$rule['window'];
            $ruleKeys = $rule['scope'] === 'account' ? [$keys[0], null] : [null, $keys[1]];
            try {
                $count = bms_throttle_count('comment', $ruleKeys, $window);
            } catch (Throwable $e) {
                bms_throttle_release_quietly($id);
                throw $e;
            }
            if ($count['hits'] <= (int)$rule['max']) {
                continue;
            }
            bms_throttle_release_quietly($id);
            $retryAfter = max(60, $window - $count['oldest_age']);
            $wait = $retryAfter < 3600
                ? (int)ceil($retryAfter / 60) . ' minute' . ((int)ceil($retryAfter / 60) === 1 ? '' : 's')
                : (int)ceil($retryAfter / 3600) . ' hour' . ((int)ceil($retryAfter / 3600) === 1 ? '' : 's');
            throw new BmsCommentRateLimitException('You have posted several comments in a short time. Try again in about ' . $wait . '.', $retryAfter);
        }
        return $id;
    } catch (BmsThrottleUnavailableException $e) {
        if (!$limited) {
            return 0;
        }
        bms_log_sanitized_exception('comment-throttle', $e);
        throw new RuntimeException('Comment could not be saved. Check the form and try again.');
    }
}

/** Remove a comment's hit when the comment was not saved after all. */
function bms_comment_throttle_release(int $id): void
{
    bms_throttle_release_quietly($id);
}

/** Optional: hold a commenter's comments for review until one is approved. */
function bms_comment_hold_first_comment_enabled(): bool
{
    return (string)bms_setting_or_config('comments_hold_first_comment', '0') === '1';
}

function bms_comment_author_has_approved_comment(int $userId): bool
{
    $stmt = bms_db()->prepare('SELECT 1 FROM ' . bms_table('comments') . " WHERE user_id = :user_id AND status = 'approved' LIMIT 1");
    $stmt->execute(['user_id' => $userId]);
    return $stmt->fetchColumn() !== false;
}

function bms_comment_user_agent_hash(): string
{
    return bms_salted_hash('browser', substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255));
}

function bms_comment_status_label(string $status): string
{
    return match ($status) {
        'approved' => 'Approved',
        'pending' => 'Pending',
        'trash' => 'Trash',
        default => 'Pending',
    };
}

function bms_comment_normalize_status(string $status): string
{
    return in_array($status, ['approved', 'pending', 'trash'], true) ? $status : 'pending';
}

/**
 * The published Stream Post with $slug, which comments are made on. A
 * published Page can have the same slug; comments never go to a Page.
 */
function bms_find_published_post_for_comment(string $slug): ?array
{
    $slug = bms_slugify($slug);
    try {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['slug' => $slug, 'status' => 'published', 'post_type' => 'stream']);
        $post = $stmt->fetch();
        return is_array($post) ? $post : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_find_published_post_for_comment', $e);
        return null;
    }
}

function bms_comment_label(int $count): string
{
    return $count === 1 ? '1 Comment' : $count . ' Comments';
}

function bms_list_comments_for_slug(string $slug, bool $includeModeration = false): array
{
    if (!bms_is_installed()) {
        return [];
    }
    $post = bms_find_published_post_for_comment($slug);
    if (!$post || (string)$post['post_type'] !== 'stream') {
        return [];
    }
    $earlier = bms_comments_from_earlier_ids([(int)$post['id']])[(int)$post['id']] ?? [];
    $where = $includeModeration ? 'c.status IN (\'approved\',\'pending\')' : 'c.status = \'approved\'';
    $sql = 'SELECT c.*, u.username, u.display_name, u.role, u.profile_visibility, u.avatar_path, u.status AS user_status FROM ' . bms_table('comments') . ' c INNER JOIN ' . bms_table('users') . ' u ON u.id = c.user_id WHERE (c.post_id = :post_id' . ($earlier === [] ? '' : ' OR c.id IN (' . implode(', ', $earlier) . ')') . ') AND ' . $where . ' ORDER BY c.created_at ASC, c.id ASC';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute(['post_id' => (int)$post['id']]);
    return $stmt->fetchAll() ?: [];
}

/** The key of one comment form: what it posts is stored once, however often the form is sent (bms_comment_sent_before()). */
function bms_comment_request_key(): string
{
    return bin2hex(random_bytes(16));
}

/** What a comment form posted, to tell the same comment sent again from another one under the same key. */
function bms_comment_sent(string $slug, string $body): string
{
    return hash('sha256', bms_slugify($slug) . "\n" . str_replace(["\r\n", "\r"], "\n", trim($body)));
}

/**
 * The status that this very comment, sent before from the form with $key, was
 * stored with, or null when the session knows of none. A form is sent again
 * after an answer that never arrived, or from the browser's Back. Other words
 * under the same key are another comment.
 */
function bms_comment_sent_before(string $key, string $slug, string $body): ?string
{
    $entry = $_SESSION['bms_comments_sent'][$key] ?? null;
    return is_array($entry) && ($entry['user_id'] ?? null) === bms_current_user_id() && ($entry['sent'] ?? '') === bms_comment_sent($slug, $body)
        ? (string)($entry['status'] ?? '') : null;
}

/**
 * Store a comment by the account that is signed in, and return its status.
 * $requestKey is the form's own (bms_comment_request_key()), or '' for a form
 * without one, as one opened before an upgrade.
 */
function bms_create_comment(string $slug, string $body, string $requestKey = ''): string
{
    $requestKey = preg_match('/^[a-f0-9]{32}$/D', $requestKey) === 1 ? $requestKey : '';
    $sentBefore = $requestKey !== '' ? bms_comment_sent_before($requestKey, $slug, $body) : null;
    if ($sentBefore !== null) {
        return $sentBefore;
    }
    if (!bms_comments_enabled()) {
        throw new RuntimeException('Comments are closed.');
    }
    $user = bms_current_user();
    if ((int)($user['id'] ?? 0) < 1 || !bms_current_user_can('comment')) {
        throw new RuntimeException('Sign in with a comment account before commenting.');
    }
    $post = bms_find_published_post_for_comment($slug);
    if (!$post) {
        throw new RuntimeException('That Stream Post is not available for comments.');
    }
    $body = trim($body);
    if ($body === '') {
        throw new RuntimeException('Comment cannot be empty.');
    }
    // Characters, with a line break as one, as the form's own field counts.
    if (bms_text_length(str_replace(["\r\n", "\r"], "\n", $body)) > 5000) {
        throw new RuntimeException('Comment is too long. Keep it under 5000 characters.');
    }
    $isModerator = bms_current_user_can('manage_comments');
    $throttle = bms_comment_throttle_reserve((int)$user['id'], !$isModerator);
    try {
        $status = bms_comment_normalize_status((string)bms_setting_or_config('comments_default_status'));
        if ($status === 'approved' && !$isModerator && bms_comment_hold_first_comment_enabled() && !bms_comment_author_has_approved_comment((int)$user['id'])) {
            $status = 'pending';
        }
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('comments') . ' (post_slug, post_id, user_id, parent_id, body, status, ip_hash, user_agent_hash, created_at, updated_at, approved_at) VALUES (:post_slug, :post_id, :user_id, NULL, :body, :status, :ip_hash, :user_agent_hash, NOW(), NOW(), :approved_at)');
        $stmt->execute([
            'post_slug' => bms_slugify($slug),
            'post_id' => (int)($post['id'] ?? 0),
            'user_id' => (int)$user['id'],
            'body' => $body,
            'status' => $status,
            'ip_hash' => bms_comment_ip_hash(),
            'user_agent_hash' => bms_comment_user_agent_hash(),
            'approved_at' => $status === 'approved' ? gmdate('Y-m-d H:i:s') : null,
        ]);
    } catch (Throwable $e) {
        bms_comment_throttle_release($throttle);
        throw $e;
    }
    if ($requestKey !== '') {
        $_SESSION['bms_comments_sent'][$requestKey] = ['user_id' => bms_current_user_id(), 'sent' => bms_comment_sent($slug, $body), 'status' => $status];
        $_SESSION['bms_comments_sent'] = array_slice($_SESSION['bms_comments_sent'], -100, null, true);
    }
    return $status;
}

function bms_find_comment_by_id(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT c.*, u.username, u.display_name, u.role, u.profile_visibility, u.avatar_path FROM ' . bms_table('comments') . ' c INNER JOIN ' . bms_table('users') . ' u ON u.id = c.user_id WHERE c.id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_update_comment_status(int $id, string $status): void
{
    $status = bms_comment_normalize_status($status);
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('comments') . ' SET status = :status, updated_at = NOW(), approved_at = CASE WHEN :approval_status = \'approved\' THEN COALESCE(approved_at, NOW()) ELSE approved_at END WHERE id = :id');
    $stmt->execute(['status' => $status, 'approval_status' => $status, 'id' => $id]);
}

function bms_delete_comment_permanently(int $id): void
{
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('comments') . ' WHERE id = :id AND status = :status');
    $stmt->execute(['id' => $id, 'status' => 'trash']);
    if ($stmt->rowCount() < 1) {
        throw new RuntimeException('Only comments in Trash can be deleted permanently.');
    }
}

function bms_admin_comment_status_counts(): array
{
    $counts = ['approved' => 0, 'pending' => 0, 'trash' => 0];
    $stmt = bms_db()->query('SELECT status, COUNT(*) AS total FROM ' . bms_table('comments') . ' GROUP BY status');
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $status = bms_comment_normalize_status((string)($row['status'] ?? ''));
        if (array_key_exists($status, $counts)) {
            $counts[$status] = (int)($row['total'] ?? 0);
        }
    }
    return $counts;
}

function bms_comment_normalize_ids(array $ids): array
{
    $normalized = [];
    foreach ($ids as $id) {
        $id = (int)$id;
        if ($id > 0) {
            $normalized[$id] = $id;
        }
    }
    return array_values($normalized);
}

function bms_update_comment_statuses(array $ids, string $status): int
{
    $ids = bms_comment_normalize_ids($ids);
    if (!$ids) {
        return 0;
    }
    $status = bms_comment_normalize_status($status);
    $params = ['status' => $status, 'approval_status' => $status];
    $placeholders = [];
    foreach ($ids as $index => $id) {
        $key = 'id_' . $index;
        $placeholders[] = ':' . $key;
        $params[$key] = $id;
    }
    $stmt = bms_db()->prepare(
        'UPDATE ' . bms_table('comments') .
        ' SET status = :status, updated_at = NOW(), approved_at = CASE WHEN :approval_status = \'approved\' THEN COALESCE(approved_at, NOW()) ELSE approved_at END' .
        ' WHERE id IN (' . implode(', ', $placeholders) . ')'
    );
    $stmt->execute($params);
    return $stmt->rowCount();
}

function bms_delete_trashed_comments_permanently(array $ids): int
{
    $ids = bms_comment_normalize_ids($ids);
    if (!$ids) {
        return 0;
    }
    $params = ['status' => 'trash'];
    $placeholders = [];
    foreach ($ids as $index => $id) {
        $key = 'id_' . $index;
        $placeholders[] = ':' . $key;
        $params[$key] = $id;
    }
    $stmt = bms_db()->prepare(
        'DELETE FROM ' . bms_table('comments') .
        ' WHERE status = :status AND id IN (' . implode(', ', $placeholders) . ')'
    );
    $stmt->execute($params);
    return $stmt->rowCount();
}

/**
 * One page of the comments that Admin lists with $status, newest first: only
 * those that $query finds, unless it is ''. A page past the last is the last.
 * A comment stays when its post is deleted for good, and post_gone says so:
 * a newer post can have the address it had. One from before posts kept their
 * ids can be of a post that is still here (bms_post_ids_last_since()).
 *
 * @return array{items:list<array>,total:int,page:int,total_pages:int}
 */
function bms_admin_comments_page(string $status, string $query = '', int $page = 1, int $perPage = 50): array
{
    $query = trim($query);
    $where = 'c.status = :status';
    $params = ['status' => bms_comment_normalize_status($status)];
    if ($query !== '') {
        $where .= ' AND (c.body LIKE :query_body OR u.display_name LIKE :query_display_name OR u.username LIKE :query_username OR p.title LIKE :query_post_title OR c.post_slug LIKE :query_post_slug)';
        $pattern = '%' . $query . '%';
        $params['query_body'] = $pattern;
        $params['query_display_name'] = $pattern;
        $params['query_username'] = $pattern;
        $params['query_post_title'] = $pattern;
        $params['query_post_slug'] = $pattern;
    }
    $from = ' FROM ' . bms_table('comments') . ' c '
        . 'INNER JOIN ' . bms_table('users') . ' u ON u.id = c.user_id '
        . 'LEFT JOIN ' . bms_table('posts') . ' p ON p.id = c.post_id '
        . 'WHERE ' . $where;
    $count = bms_db()->prepare('SELECT COUNT(*)' . $from);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $perPage = max(1, $perPage);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $totalPages));
    $stmt = bms_db()->prepare('SELECT c.*, u.username, u.display_name, u.role, u.profile_visibility, u.avatar_path, c.post_id > 0 AND p.id IS NULL AND c.created_at >= :ids_last_since AS post_gone, ' . bms_listed_post_columns('p')
        . $from . ' ORDER BY c.created_at DESC, c.id DESC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
    $stmt->execute($params + ['ids_last_since' => bms_post_ids_last_since() ?: '9999-12-31 00:00:00']);
    return ['items' => array_map('bms_with_listed_post_title', $stmt->fetchAll() ?: []), 'total' => $total, 'page' => $page, 'total_pages' => $totalPages];
}

/** UTC storage, site-local display, and an unambiguous machine datetime. */
function bms_comment_datetime_metadata(string $value): array
{
    if (trim($value) === '') {
        return ['datetime' => '', 'date_label' => 'Date unavailable'];
    }
    try {
        $date = new DateTimeImmutable($value, bms_utc_timezone());
        return ['datetime' => $date->format(DATE_ATOM), 'date_label' => $date->setTimezone(bms_site_timezone())->format('M j, Y g:i A')];
    } catch (Throwable $e) {
        return ['datetime' => '', 'date_label' => 'Date unavailable'];
    }
}

function bms_comments_view_data(string $slug, string $notice = ''): array
{
    $slug = bms_slugify($slug);
    $comments = [];
    foreach (bms_list_comments_for_slug($slug) as $comment) {
        $comments[] = [
            'author_name' => (string)($comment['display_name'] ?? 'Commenter'),
            'username' => (string)($comment['username'] ?? ''),
            // Only a Profile every visitor can open is linked, as on posts.
            'profile_url' => (string)($comment['user_status'] ?? '') === 'active' && (string)($comment['profile_visibility'] ?? 'public') === 'public'
                ? bms_public_profile_url_for_user(['id' => (int)($comment['user_id'] ?? 0)] + $comment) : '',
            'avatar_html' => bms_user_avatar_markup($comment, 'comment-avatar-image', 96, 96, false),
            'body' => (string)($comment['body'] ?? ''),
            'created_at' => (string)($comment['created_at'] ?? ''),
            'source' => 'local',
            'raw' => $comment,
        ];
    }

    $post = bms_find_published_post_for_comment($slug);
    $generation = bms_activitypub_enabled() && is_array($post)
        ? bms_activitypub_current_local_generation_for_post((int)$post['id'])
        : null;
    if (is_array($generation)) {
        foreach (bms_activitypub_approved_replies_for_post((int)$post['id'], (int)$generation['publication_generation']) as $reply) {
            $actorUri = (string)$reply['actor_uri'];
            $username = bms_activitypub_remote_plain_text((string)($reply['preferred_username'] ?? ''), 190);
            $domain = bms_activitypub_actor_domain($actorUri);
            $displayName = bms_activitypub_remote_plain_text((string)($reply['display_name'] ?? ''), 255);
            if ($displayName === '') {
                $displayName = $username !== '' ? $username : 'Remote participant';
            }
            $initial = bms_text_substr($displayName, 0, 1);
            $bodyHtml = (string)$reply['content_html'];
            if ($bodyHtml === '' && $reply['media'] !== []) {
                // Only a picture: pages show none from elsewhere, so it is a
                // link to the reply, with the picture's description.
                $kind = ['video' => 'Video', 'audio' => 'Audio'][$reply['media'][0]['kind']] ?? 'Picture';
                $description = (string)$reply['media'][0]['alt_text'];
                $bodyHtml = '<p><a href="' . htmlspecialchars(bms_activitypub_identifier_link_url((string)$reply['remote_object_uri']) ?: '#', ENT_QUOTES, 'UTF-8') . '" rel="nofollow noopener noreferrer">'
                    . htmlspecialchars($description !== '' ? $kind . ': ' . $description : $kind . ' on ' . $domain, ENT_QUOTES, 'UTF-8') . '</a></p>';
            }
            $comments[] = [
                'author_name' => $displayName,
                'username' => $username !== '' ? $username . ($domain !== '' ? '@' . $domain : '') : $domain,
                'profile_url' => bms_activitypub_identifier_link_url($actorUri) ?: '#',
                'avatar_html' => '<span class="stream-author-avatar stream-author-initials">' . htmlspecialchars(strtoupper($initial !== '' ? $initial : 'R'), ENT_QUOTES, 'UTF-8') . '</span>',
                'body' => (string)$reply['content_text'],
                'body_html' => $bodyHtml,
                'content_warning' => (string)$reply['content_warning'],
                'created_at' => (string)($reply['remote_published_at'] ?? '') ?: (string)$reply['created_at'],
                'identity' => $username !== '' ? '@' . $username . ($domain !== '' ? '@' . $domain : '') : $actorUri,
                'source' => 'activitypub',
                'publication_generation' => (int)$reply['target_publication_generation'],
                'raw' => $reply,
            ];
        }
    }
    usort($comments, static function (array $left, array $right): int {
        $time = strcmp((string)($left['created_at'] ?? ''), (string)($right['created_at'] ?? ''));
        return $time !== 0 ? $time : strcmp((string)($left['source'] ?? ''), (string)($right['source'] ?? ''));
    });

    foreach ($comments as &$comment) {
        $comment += bms_comment_datetime_metadata((string)$comment['created_at']);
        $comment['identity'] ??= (string)$comment['username'] !== '' ? '@' . (string)$comment['username'] : '';
        $comment['source_label'] = $comment['source'] === 'activitypub' ? 'Federated reply' : 'Local comment';
    }
    unset($comment);
    $count = count($comments);

    $commentReturnTo = bms_stream_url($slug) . '#comments';
    $canCreateCommentAccount = bms_comment_registration_enabled() && (!function_exists('bms_registration_require_email_verification') || !bms_registration_require_email_verification() || bms_registration_mail_ready());

    return [
        'slug' => $slug,
        'notice' => $notice,
        'comments_enabled' => bms_comments_enabled(),
        'count' => $count,
        'label' => bms_comment_label($count),
        'comments' => $comments,
        'can_comment' => bms_is_logged_in() && bms_current_user_can('comment'),
        // The form carries the account it posts as, so a comment refused
        // for its form token is sent again on its own only by that account.
        'account_id' => bms_is_logged_in() ? (int)(bms_current_user()['id'] ?? 0) : 0,
        'request_key' => bms_comment_request_key(),
        'can_create_comment_account' => $canCreateCommentAccount,
        'login_url' => bms_url_path('account.php?return_to=' . rawurlencode($commentReturnTo)),
        'register_url' => bms_url_path('account.php?action=register&return_to=' . rawurlencode($commentReturnTo) . '#create-account'),
        'csrf' => bms_csrf_token(),
        'comments_url' => bms_url_path('comments.php'),
    ];
}

function bms_render_comments_panel(string $slug, string $notice = ''): string
{
    require_once __DIR__ . '/themes.php';
    return bms_render_public_theme_template('comments', bms_comments_view_data($slug, $notice));
}


function bms_comments_preview_view_data(array $page): array
{
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    return [
        'page' => $page,
        'slug' => $slug,
        'notice' => 'Comments are disabled in draft preview. Publish the post before using public comments.',
        'comments_enabled' => false,
        'count' => 0,
        'label' => 'Comments',
        'comments' => [],
        'can_comment' => false,
        'can_create_comment_account' => false,
        'login_url' => '#',
        'register_url' => '#',
        'csrf' => '',
        'comments_url' => '#',
        'preview_mode' => true,
    ];
}

function bms_render_comments_preview_panel(array $page): string
{
    require_once __DIR__ . '/themes.php';
    return bms_render_public_theme_template('comments', bms_comments_preview_view_data($page));
}

function bms_comments_mount_view_data(array $page): ?array
{
    if (!bms_comments_enabled()) {
        return null;
    }
    $slug = bms_slugify((string)($page['slug'] ?? ''));

    return [
        'page' => $page,
        'slug' => $slug,
        'endpoint' => bms_url_path('comments.php'),
        'noscript_url' => bms_url_path('comments.php?slug=' . rawurlencode($slug)),
        'loading_text' => 'Loading comments...',
        'noscript_text' => 'View comments',
    ];
}

function bms_render_comments_mount(array $page): string
{
    require_once __DIR__ . '/themes.php';
    if (bms_public_preview_mode()) {
        return bms_render_comments_preview_panel($page);
    }
    $view = bms_comments_mount_view_data($page);
    if ($view === null) {
        return '';
    }

    return bms_render_public_theme_template('comments-mount', $view);
}
