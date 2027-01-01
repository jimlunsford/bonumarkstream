<?php

/**
 * The Account page's activity: a member's counts of posts and comments, and
 * their recent comments and posts. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

/** How many of the account's Stream Posts are published, drafts, and in all. Pages are not counted. */
function bms_account_post_counts(int $userId): array
{
    $counts = ['published' => 0, 'draft' => 0, 'total' => 0];
    if ($userId < 1 || !bms_is_installed()) {
        return $counts;
    }
    try {
        $stmt = bms_db()->prepare('SELECT status, COUNT(*) AS total FROM ' . bms_table('posts') . ' WHERE author_id = :author_id AND post_type = :post_type GROUP BY status');
        $stmt->execute(['author_id' => $userId, 'post_type' => 'stream']);
        foreach (($stmt->fetchAll() ?: []) as $row) {
            $status = (string)($row['status'] ?? '');
            $total = (int)($row['total'] ?? 0);
            if (array_key_exists($status, $counts)) {
                $counts[$status] = $total;
            }
            $counts['total'] += $total;
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_account_post_counts', $e);
        return ['published' => 0, 'draft' => 0, 'total' => 0];
    }
    return $counts;
}

function bms_account_comment_counts(int $userId): array
{
    $counts = ['approved' => 0, 'pending' => 0, 'trash' => 0, 'total' => 0];
    if ($userId < 1 || !bms_is_installed()) {
        return $counts;
    }
    try {
        $stmt = bms_db()->prepare('SELECT status, COUNT(*) AS total FROM ' . bms_table('comments') . ' WHERE user_id = :user_id GROUP BY status');
        $stmt->execute(['user_id' => $userId]);
        foreach (($stmt->fetchAll() ?: []) as $row) {
            $status = (string)($row['status'] ?? '');
            $total = (int)($row['total'] ?? 0);
            if (array_key_exists($status, $counts)) {
                $counts[$status] = $total;
            }
            $counts['total'] += $total;
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_account_comment_counts', $e);
        return ['approved' => 0, 'pending' => 0, 'trash' => 0, 'total' => 0];
    }
    return $counts;
}

/**
 * The member's own recent comments, for My comments. Each names its post, by
 * the title the post's page has, and links to it, only while the post is
 * published. Otherwise it says "Stream Post", and holds no address: what the
 * post reads now is the owner's.
 */
function bms_account_recent_comments(int $userId, int $limit = 10): array
{
    if ($userId < 1 || !bms_is_installed()) {
        return [];
    }
    $limit = max(1, min(250, $limit));
    require_once __DIR__ . '/renderer.php';
    try {
        $stmt = bms_db()->prepare('SELECT c.id, c.post_slug, c.body, c.status, c.created_at, c.updated_at, p.id AS published_id FROM ' . bms_table('comments') . ' c LEFT JOIN ' . bms_table('posts') . " p ON p.id = c.post_id AND p.status = 'published' AND p.post_type = 'stream'" . ' WHERE c.user_id = :user_id AND c.status IN (\'approved\', \'pending\') ORDER BY c.created_at DESC, c.id DESC LIMIT ' . $limit);
        $stmt->execute(['user_id' => $userId]);
        $rows = $stmt->fetchAll() ?: [];
        // One from before posts kept their ids is of the post that had its address.
        $slugs = array_values(array_unique(array_column(array_filter($rows, static fn(array $row): bool => (int)$row['published_id'] < 1), 'post_slug')));
        $since = $slugs === [] ? '' : bms_post_ids_last_since();
        $earlier = [];
        if ($since > '1970-01-01 00:00:00') {
            foreach (bms_comments_from_earlier_ids(array_values(bms_stream_posts_that_had($slugs, $since))) as $id => $comments) {
                $earlier += array_fill_keys($comments, $id);
            }
        }
        $items = [];
        $posts = [];
        foreach ($rows as $row) {
            $postId = (int)($row['published_id'] ?? 0) ?: (int)($earlier[(int)$row['id']] ?? 0);
            $post = $postId > 0 ? $posts[$postId] ??= bms_find_database_content_by_id($postId, ['published']) : null;
            $body = trim((string)($row['body'] ?? ''));
            $items[] = [
                'id' => (int)($row['id'] ?? 0),
                'post_title' => $post ? bms_stream_public_title($post) : 'Stream Post',
                'post_url' => $post ? bms_stream_url_for_post($post) . '#comments' : '',
                'body' => $body,
                'excerpt' => bms_account_activity_excerpt($body, 160),
                'status' => bms_comment_normalize_status((string)($row['status'] ?? 'pending')),
                'status_label' => bms_comment_status_label((string)($row['status'] ?? 'pending')),
                'created_at' => (string)($row['created_at'] ?? ''),
                'updated_at' => (string)($row['updated_at'] ?? ''),
            ];
        }
        return $items;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_account_recent_comments', $e);
        return [];
    }
}

/** The account's latest published and draft Stream Posts, for My stream posts. Pages are not listed. */
function bms_account_recent_stream_posts(int $userId, int $limit = 6): array
{
    if ($userId < 1 || !bms_is_installed()) {
        return [];
    }
    $limit = max(1, min(20, $limit));
    try {
        $stmt = bms_db()->prepare('SELECT id, title, slug, status, post_type, description, content_body, content_front_matter, created_at, updated_at, published_at, scheduled_at FROM ' . bms_table('posts') . ' WHERE author_id = :author_id AND post_type = :post_type AND status IN (\'published\', \'draft\') ORDER BY updated_at DESC, created_at DESC LIMIT ' . $limit);
        $stmt->execute(['author_id' => $userId, 'post_type' => 'stream']);
        $items = [];
        foreach (($stmt->fetchAll() ?: []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $slug = bms_slugify((string)($row['slug'] ?? ''));
            $status = (string)($row['status'] ?? 'draft') === 'published' ? 'published' : 'draft';
            $items[] = [
                'id' => (int)($row['id'] ?? 0),
                'title' => bms_stream_listed_title($row) ?: 'Stream Post',
                'slug' => $slug,
                'status' => $status,
                'status_label' => $status === 'published' ? 'Published' : 'Draft',
                'public_url' => $status === 'published' ? bms_stream_url($slug) : '',
                'edit_url' => bms_admin_content_edit_url(['post_id' => (int)($row['id'] ?? 0), 'post_type' => (string)($row['post_type'] ?? 'stream')]),
                'updated_at' => (string)($row['updated_at'] ?? ''),
                'created_at' => (string)($row['created_at'] ?? ''),
                'raw' => $row,
            ];
        }
        return $items;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_account_recent_stream_posts', $e);
        return [];
    }
}

function bms_account_activity_excerpt(string $body, int $limit = 160): string
{
    // Blocks keep their text apart, and a "<" that begins no tag stays, as
    // in "I <3 this".
    $text = trim(preg_replace('/\s+/', ' ', bms_html_strip_tags(bms_html_block_spaces($body))) ?? '');
    if ($text === '') {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return bms_text_length($text) > $limit ? rtrim(bms_text_substr($text, 0, max(0, $limit - 1))) . '…' : $text;
    }
    return strlen($text) > $limit ? rtrim(substr($text, 0, max(0, $limit - 1))) . '…' : $text;
}

function bms_account_dashboard_data(array $user): array
{
    $userId = (int)($user['id'] ?? 0);
    $role = bms_normalize_role((string)($user['role'] ?? 'commenter'));
    $visibility = (string)($user['profile_visibility'] ?? 'public') === 'private' ? 'private' : 'public';
    $emailVerified = trim((string)($user['email_verified_at'] ?? '')) !== '';
    $postCounts = bms_account_post_counts($userId);
    $commentCounts = bms_account_comment_counts($userId);

    return [
        'role_label' => bms_role_label($role),
        'status_label' => bms_user_status_label((string)($user['status'] ?? 'active')),
        'visibility_label' => $visibility === 'private' ? 'Private' : 'Public',
        'email_status_label' => $emailVerified ? 'Verified' : 'Unverified',
        'member_since' => (string)($user['created_at'] ?? ''),
        'post_counts' => $postCounts,
        'comment_counts' => $commentCounts,
        'profile_url' => bms_public_profile_url_for_user($user),
        'can_write_posts' => $role === 'admin',
        'can_comment' => in_array($role, ['admin', 'commenter'], true),
        'recent_comments' => bms_account_recent_comments($userId),
        'recent_posts' => bms_account_recent_stream_posts($userId),
    ];
}
