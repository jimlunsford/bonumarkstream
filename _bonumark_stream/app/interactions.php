<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/public-interactions.php';

function bms_stream_like_cookie_name(): string
{
    return 'bms_stream_like_key';
}

/**
 * This browser's like key, from its like cookie, or '' when it has none.
 * With $create, a browser without one gets a new key and the cookie is
 * set. Only liking a post creates it, so viewing pages sets no like cookie.
 */
function bms_stream_like_cookie_value(bool $create = false): string
{
    $cookieName = bms_stream_like_cookie_name();
    $existing = (string)($_COOKIE[$cookieName] ?? '');
    if (preg_match('/^[A-Fa-f0-9]{64}$/', $existing) === 1) {
        return strtolower($existing);
    }
    if (!$create) {
        return '';
    }

    try {
        $value = bin2hex(random_bytes(32));
    } catch (Throwable $e) {
        $value = hash('sha256', uniqid('bms-like-', true) . '|' . bms_client_address() . '|' . microtime(true));
    }

    $secure = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off');
    setcookie($cookieName, $value, [
        'expires' => time() + 31536000,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE[$cookieName] = $value;
    return $value;
}

/** The stored form of this browser's like key; '' when it has none and $create is false. */
function bms_stream_like_visitor_hash(bool $create = false): string
{
    $key = bms_stream_like_cookie_value($create);
    if ($key === '') {
        return '';
    }
    $salt = (string)(bms_config()['security_salt'] ?? 'bonumark-stream');
    return hash('sha256', $key . '|' . $salt);
}

function bms_stream_like_ip_hash(): string
{
    $ip = bms_client_address();
    $salt = (string)(bms_config()['security_salt'] ?? 'bonumark-stream');
    return hash('sha256', $ip . '|' . $salt);
}

function bms_stream_ensure_like_attempts_table(): void
{
    static $done = false;
    if ($done || !bms_is_installed() || !bms_has_database_config()) {
        return;
    }

    $sql = "CREATE TABLE IF NOT EXISTS `" . bms_table('stream_like_attempts') . "` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `post_slug` VARCHAR(190) NOT NULL,
      `visitor_hash` CHAR(64) NOT NULL,
      `ip_hash` CHAR(64) NOT NULL,
      `attempted_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      KEY `post_slug` (`post_slug`),
      KEY `visitor_hash` (`visitor_hash`),
      KEY `ip_hash` (`ip_hash`),
      KEY `attempted_at` (`attempted_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    try {
        bms_db()->exec($sql);
        $done = true;
    } catch (Throwable $e) {
        throw new RuntimeException('Stream like rate-limit table is not available. Run the Bonumark Stream upgrade.');
    }
}

function bms_stream_like_enforce_rate_limit(string $slug, string $visitorHash): void
{
    bms_stream_ensure_like_attempts_table();
    $ipHash = bms_stream_like_ip_hash();

    try {
        bms_db()->exec('DELETE FROM ' . bms_table('stream_like_attempts') . ' WHERE attempted_at < (NOW() - INTERVAL 1 DAY)');

        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('stream_like_attempts') . ' WHERE (visitor_hash = :visitor_hash OR ip_hash = :ip_hash) AND attempted_at >= (NOW() - INTERVAL 60 SECOND)');
        $stmt->execute(['visitor_hash' => $visitorHash, 'ip_hash' => $ipHash]);
        if ((int)$stmt->fetchColumn() >= 30) {
            throw new RuntimeException('Too many like attempts. Try again in a moment.');
        }

        $insert = bms_db()->prepare('INSERT INTO ' . bms_table('stream_like_attempts') . ' (post_slug, visitor_hash, ip_hash, attempted_at) VALUES (:post_slug, :visitor_hash, :ip_hash, NOW())');
        $insert->execute(['post_slug' => bms_slugify($slug), 'visitor_hash' => $visitorHash, 'ip_hash' => $ipHash]);
    } catch (RuntimeException $e) {
        throw $e;
    } catch (Throwable $e) {
        // Likes should not fail just because the lightweight attempt log is unavailable.
    }
}


function bms_stream_like_label(int $count): string
{
    return number_format(max(0, $count)) . ' ' . ($count === 1 ? 'like' : 'likes');
}

function bms_stream_ensure_likes_table(): void
{
    static $done = false;
    if ($done || !bms_is_installed() || !bms_has_database_config()) {
        return;
    }

    $sql = "CREATE TABLE IF NOT EXISTS `" . bms_table('stream_likes') . "` (
      `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
      `post_id` BIGINT UNSIGNED NOT NULL,
      `post_slug` VARCHAR(190) NOT NULL,
      `visitor_hash` CHAR(64) NOT NULL,
      `created_at` DATETIME NOT NULL,
      PRIMARY KEY (`id`),
      UNIQUE KEY `post_visitor` (`post_id`, `visitor_hash`),
      KEY `post_id` (`post_id`),
      KEY `post_slug` (`post_slug`),
      KEY `created_at` (`created_at`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    try {
        bms_db()->exec($sql);
        $done = true;
    } catch (Throwable $e) {
        throw new RuntimeException('Stream likes table is not available. Run the Bonumark Stream upgrade.');
    }
}

function bms_stream_post_record_by_slug(string $slug): ?array
{
    if (!bms_is_installed() || !bms_has_database_config()) {
        return null;
    }

    $slug = bms_slugify($slug);
    if ($slug === '') {
        return null;
    }

    try {
        $stmt = bms_db()->prepare('SELECT id, slug, status, post_type FROM ' . bms_table('posts') . ' WHERE slug = :slug AND status = :status AND post_type = :post_type LIMIT 1');
        $stmt->execute(['slug' => $slug, 'status' => 'published', 'post_type' => 'stream']);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        return $row;
    } catch (Throwable $e) {
        return null;
    }
}

function bms_stream_like_count_for_slug(string $slug): int
{
    return bms_public_interaction_counts_for_slug($slug)['likes'];
}

function bms_stream_visitor_liked_slug(string $slug): bool
{
    $post = bms_stream_post_record_by_slug($slug);
    $visitorHash = bms_stream_like_visitor_hash();
    if (!$post || $visitorHash === '') {
        return false;
    }

    try {
        bms_stream_ensure_likes_table();
        $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('stream_likes') . ' WHERE post_id = :post_id AND visitor_hash = :visitor_hash LIMIT 1');
        $stmt->execute([
            'post_id' => (int)$post['id'],
            'visitor_hash' => $visitorHash,
        ]);
        return $stmt->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function bms_stream_like_status_for_slugs(array $slugs): array
{
    $cleanSlugs = [];
    foreach ($slugs as $slug) {
        $slug = bms_slugify((string)$slug);
        if ($slug !== '') {
            $cleanSlugs[$slug] = true;
        }
    }
    $cleanSlugs = array_keys($cleanSlugs);

    if (!$cleanSlugs || !bms_is_installed() || !bms_has_database_config()) {
        return [];
    }

    try {
        bms_stream_ensure_likes_table();
        $placeholders = [];
        $params = ['status' => 'published', 'post_type' => 'stream'];
        foreach ($cleanSlugs as $index => $slug) {
            $key = 'slug' . $index;
            $placeholders[] = ':' . $key;
            $params[$key] = $slug;
        }

        $stmt = bms_db()->prepare('SELECT id, slug FROM ' . bms_table('posts') . ' WHERE status = :status AND post_type = :post_type AND slug IN (' . implode(',', $placeholders) . ')');
        $stmt->execute($params);
        $posts = [];
        $ids = [];
        foreach ($stmt->fetchAll() as $row) {
            $slug = (string)$row['slug'];
            $id = (int)$row['id'];
            $posts[$slug] = ['id' => $id, 'slug' => $slug];
            $ids[$id] = $slug;
        }

        $liked = [];
        // A browser without a like key has liked nothing.
        $visitorHash = bms_stream_like_visitor_hash();
        if ($ids && $visitorHash !== '') {
            $idPlaceholders = [];
            $idParams = [];
            $i = 0;
            foreach (array_keys($ids) as $id) {
                $key = 'id' . $i++;
                $idPlaceholders[] = ':' . $key;
                $idParams[$key] = $id;
            }

            $likedParams = $idParams;
            $likedParams['visitor_hash'] = $visitorHash;
            $likedStmt = bms_db()->prepare('SELECT post_id FROM ' . bms_table('stream_likes') . ' WHERE visitor_hash = :visitor_hash AND post_id IN (' . implode(',', $idPlaceholders) . ')');
            $likedStmt->execute($likedParams);
            foreach ($likedStmt->fetchAll() as $row) {
                $liked[(int)$row['post_id']] = true;
            }
        }

        $publicCounts = bms_public_interaction_counts_for_slugs($cleanSlugs);
        $status = [];
        foreach ($cleanSlugs as $slug) {
            $post = $posts[$slug] ?? null;
            $count = (int)($publicCounts[$slug]['likes'] ?? 0);
            $isLiked = $post ? !empty($liked[(int)$post['id']]) : false;
            $status[$slug] = [
                'slug' => $slug,
                'liked' => $isLiked,
                'count' => $count,
                'label' => bms_stream_like_label($count),
                'comments' => (int)($publicCounts[$slug]['comments'] ?? 0),
            ];
        }

        return $status;
    } catch (Throwable $e) {
        return [];
    }
}

function bms_stream_register_like(string $slug): array
{
    $post = bms_stream_post_record_by_slug($slug);
    if (!$post) {
        throw new RuntimeException('Stream post not found.');
    }

    // Liking is what gives a browser its like key and cookie.
    $visitorHash = bms_stream_like_visitor_hash(true);
    bms_stream_like_enforce_rate_limit($slug, $visitorHash);

    try {
        bms_stream_ensure_likes_table();
        $stmt = bms_db()->prepare('INSERT IGNORE INTO ' . bms_table('stream_likes') . ' (post_id, post_slug, visitor_hash, created_at) VALUES (:post_id, :post_slug, :visitor_hash, NOW())');
        $stmt->execute([
            'post_id' => (int)$post['id'],
            'post_slug' => (string)$post['slug'],
            'visitor_hash' => $visitorHash,
        ]);
    } catch (Throwable $e) {
        throw new RuntimeException('Like could not be saved. Run the Bonumark Stream upgrade, then try again.');
    }

    $status = bms_stream_like_status_for_slugs([(string)$post['slug']]);
    return $status[(string)$post['slug']] ?? [
        'slug' => (string)$post['slug'],
        'liked' => true,
        'count' => bms_stream_like_count_for_slug((string)$post['slug']),
        'label' => bms_stream_like_label(bms_stream_like_count_for_slug((string)$post['slug'])),
    ];
}
