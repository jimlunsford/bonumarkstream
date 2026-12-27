<?php
/**
 * Profiles: finding a public profile and its address, the author shown
 * with a post, a profile's counts, and its identity: reading it, saving it
 * and changing it from the Account page.
 *
 * Images, links, photos, the Account page's activity and the public profile
 * page are in the profiles-*.php files, by topic. This file loads them
 * first, so they are all defined before anything else runs, as when they
 * were all in this file.
 */
require_once __DIR__ . '/profiles-images.php';
require_once __DIR__ . '/profiles-image-markup.php';
require_once __DIR__ . '/profiles-links.php';
require_once __DIR__ . '/profiles-photos.php';
require_once __DIR__ . '/profiles-account.php';
require_once __DIR__ . '/profiles-page.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/markdown.php';

function bms_public_profile_url_for_user(array $user): string
{
    $username = bms_normalize_username((string)($user['username'] ?? ''));
    if ($username !== '') {
        return bms_url_path('profile/' . rawurlencode($username));
    }

    $id = (int)($user['id'] ?? 0);
    if ($id > 0) {
        return bms_url_path('profile.php?id=' . $id);
    }

    return bms_url_path('profile');
}

/**
 * Whether the visitor of this page may see the Profile of $user. A private
 * one is its owner's and the Admin's to see. The pages of a Static Site
 * Export are for visitors, whoever makes it.
 */
function bms_profile_user_is_viewable(array $user): bool
{
    if ((string)($user['status'] ?? '') !== 'active') {
        return false;
    }

    if ((string)($user['profile_visibility'] ?? 'public') !== 'private') {
        return true;
    }

    if (function_exists('bms_static_site_export_rendering') && bms_static_site_export_rendering()) {
        return false;
    }

    $current = bms_current_user();
    return (int)($current['id'] ?? 0) === (int)($user['id'] ?? 0) || bms_current_user_can('manage_users');
}

function bms_find_public_user_by_id(int $id): ?array
{
    if ($id < 1) {
        return null;
    }
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT id, username, display_name, role, status, bio, website, social_links, profile_visibility, avatar_path, created_at, updated_at FROM ' . bms_table('users') . ' WHERE id = :id AND status = :status LIMIT 1');
    $stmt->execute([
        'id' => $id,
        'status' => 'active',
    ]);
    $user = $stmt->fetch();
    if (!is_array($user)) {
        return null;
    }

    return bms_profile_user_is_viewable($user) ? $user : null;
}

function bms_find_public_user_by_username(string $username): ?array
{
    bms_require_installed();
    $stmt = bms_db()->prepare('SELECT id, username, display_name, role, status, bio, website, social_links, profile_visibility, avatar_path, created_at, updated_at FROM ' . bms_table('users') . ' WHERE username = :username AND status = :status LIMIT 1');
    $stmt->execute([
        'username' => bms_normalize_username($username),
        'status' => 'active',
    ]);
    $user = $stmt->fetch();
    if (!is_array($user)) {
        return null;
    }
    return bms_profile_user_is_viewable($user) ? $user : null;
}

/**
 * What an account's avatar shows without a picture: the first letter of each
 * of the first two words of its name, in any script. A word without a letter
 * or a digit, such as an emoji, counts only when the name has no other.
 */
function bms_user_initials(array $user): string
{
    $name = trim((string)($user['display_name'] ?? $user['username'] ?? ''));
    if ($name === '') {
        return 'B';
    }
    $initials = [];
    foreach (preg_split('/\s+/u', $name) ?: [] as $word) {
        if (count($initials) < 2 && preg_match('/[\p{L}\p{N}]\p{M}*/u', $word, $letter) === 1) {
            $initials[] = function_exists('mb_convert_case') ? mb_convert_case($letter[0], MB_CASE_TITLE_SIMPLE, 'UTF-8') : strtoupper($letter[0]);
        }
    }
    return $initials !== [] ? implode('', $initials) : bms_text_substr($name, 0, 1);
}

function bms_author_for_stream_page(array $page): array
{
    $fallback = [
        'id' => 0,
        'username' => '',
        'display_name' => (string)bms_setting_or_config('author_name'),
        'role' => 'admin',
        'profile_visibility' => 'private',
        'avatar_path' => '',
        'social_links' => '',
    ];

    if (!bms_is_installed()) {
        return $fallback;
    }

    try {
        $slug = bms_slugify((string)($page['slug'] ?? ''));
        $stmt = bms_db()->prepare('SELECT u.id, u.username, u.display_name, u.role, u.status, u.bio, u.website, u.social_links, u.profile_visibility, u.avatar_path, u.created_at, u.updated_at FROM ' . bms_table('posts') . ' p INNER JOIN ' . bms_table('users') . ' u ON u.id = p.author_id WHERE p.slug = :slug AND p.status = :status AND p.post_type = :post_type AND u.status = :user_status LIMIT 1');
        $stmt->execute(['slug' => $slug, 'status' => 'published', 'post_type' => 'stream', 'user_status' => 'active']);
        $user = $stmt->fetch();
        return is_array($user) ? $user : $fallback;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_author_for_stream_page', $e);
        return $fallback;
    }
}

function bms_profile_post_count(int $userId): int
{
    try {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE author_id = :author_id AND status = :status AND post_type = :post_type');
        $stmt->execute(['author_id' => $userId, 'status' => 'published', 'post_type' => 'stream']);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_profile_post_count', $e);
        return 0;
    }
}

function bms_profile_comment_count(int $userId): int
{
    try {
        $stmt = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('comments') . ' WHERE user_id = :user_id AND status = :status');
        $stmt->execute(['user_id' => $userId, 'status' => 'approved']);
        return (int)$stmt->fetchColumn();
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_profile_comment_count', $e);
        return 0;
    }
}

function bms_profile_member_since_label(array $user): string
{
    $raw = trim((string)($user['created_at'] ?? ''));
    if ($raw === '') {
        return '';
    }
    // Stored in UTC, and shown on the site's clock, as on the account page.
    try {
        return (new DateTimeImmutable($raw, bms_utc_timezone()))->setTimezone(bms_site_timezone())->format('M j, Y');
    } catch (Throwable $e) {
        return '';
    }
}




function bms_profile_identity_defaults(): array
{
    return [
        'headline' => '',
        'about_markdown' => '',
        'location' => '',
        'now_text' => '',
        'cover_image_path' => '',
        'links' => [],
        'interests' => [],
        'featured_items' => [],
        'profile_photos' => [],
        'show_post_count' => false,
        'show_comment_count' => false,
        'show_member_since' => false,
    ];
}

function bms_profile_json_list(mixed $raw): array
{
    if (is_array($raw)) {
        return array_values($raw);
    }
    $decoded = json_decode(trim((string)$raw), true);
    return is_array($decoded) ? array_values($decoded) : [];
}

/**
 * The stored Profile of the account $userId, or the defaults when it never
 * saved one. Throws when it can't be read: what is shown or saved in its
 * place would be blank. A site whose files are ahead of its migrations may
 * have no table for it yet, and has the Profile the account's row holds.
 * The links an early version kept in the account's own row count only for an
 * account without a stored Profile: migration 0015 copied them into it.
 */
function bms_stored_profile_identity(int $userId, ?array $user = null): array
{
    $identity = bms_profile_identity_defaults();
    if ($userId < 1 || !bms_is_installed()) {
        return $identity;
    }

    try {
        $stmt = bms_db()->prepare('SELECT headline, about_markdown, location, now_text, cover_image_path, links_json, interests_json, featured_items_json, profile_photos_json, show_post_count, show_comment_count, show_member_since FROM ' . bms_table('user_profiles') . ' WHERE user_id = :user_id LIMIT 1');
        $stmt->execute(['user_id' => $userId]);
        $row = $stmt->fetch();
        if (is_array($row)) {
            $user = null;
            $identity['headline'] = trim((string)($row['headline'] ?? ''));
            $identity['about_markdown'] = trim((string)($row['about_markdown'] ?? ''));
            $identity['location'] = trim((string)($row['location'] ?? ''));
            $identity['now_text'] = trim((string)($row['now_text'] ?? ''));
            $identity['cover_image_path'] = trim((string)($row['cover_image_path'] ?? ''));
            $identity['links'] = bms_profile_json_list($row['links_json'] ?? '[]');
            $identity['interests'] = bms_profile_json_list($row['interests_json'] ?? '[]');
            $identity['featured_items'] = bms_profile_json_list($row['featured_items_json'] ?? '[]');
            $identity['profile_photos'] = bms_profile_json_list($row['profile_photos_json'] ?? '[]');
            $identity['show_post_count'] = (int)($row['show_post_count'] ?? 0) === 1;
            $identity['show_comment_count'] = (int)($row['show_comment_count'] ?? 0) === 1;
            $identity['show_member_since'] = (int)($row['show_member_since'] ?? 0) === 1;
        }
    } catch (PDOException $e) {
        if (!bms_pending_migration_adds_what_is_missing($e)) {
            throw $e;
        }
    }

    if (is_array($user)) {
        $identity['links'] = bms_profile_social_links_for_user($user);
    }

    return $identity;
}

/**
 * The stored Profile of the account $userId (bms_stored_profile_identity()),
 * or what the account's own row says when it can't be read: a public page is
 * not shown then (bms_answer_public_route()), and elsewhere the error log
 * says why.
 */
function bms_profile_identity_for_user(int $userId, ?array $user = null): array
{
    try {
        return bms_stored_profile_identity($userId, $user);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_profile_identity_for_user', $e);
        return array_replace(bms_profile_identity_defaults(), is_array($user) ? ['links' => bms_profile_social_links_for_user($user)] : []);
    }
}

/**
 * The stored Profile of the account $user, for what is about to change or
 * export it. Where it can't be read, that is refused, with $consequence to
 * say what was not done: nothing blank is written over the stored Profile.
 */
function bms_profile_identity_to_use(array $user, string $consequence): array
{
    try {
        return bms_stored_profile_identity((int)($user['id'] ?? 0), $user);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_stored_profile_identity', $e);
        throw new RuntimeException('Your Profile can\'t be read right now, so ' . $consequence . '. Try again in a few minutes.', 0, $e);
    }
}

/**
 * Write the account's user_profiles row from $identity, shaped as
 * bms_profile_identity_for_user() returns it. A new row gets every column;
 * an existing row only $columns.
 */
function bms_profile_identity_save(int $userId, array $identity, array $columns): void
{
    $values = [
        'user_id' => $userId,
        'headline' => (string)($identity['headline'] ?? ''),
        'about_markdown' => (string)($identity['about_markdown'] ?? ''),
        'location' => (string)($identity['location'] ?? ''),
        'now_text' => (string)($identity['now_text'] ?? ''),
        'cover_image_path' => (string)($identity['cover_image_path'] ?? ''),
        'links_json' => json_encode($identity['links'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        'interests_json' => json_encode($identity['interests'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        'featured_items_json' => json_encode($identity['featured_items'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        'profile_photos_json' => json_encode($identity['profile_photos'] ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '[]',
        'show_post_count' => !empty($identity['show_post_count']) ? 1 : 0,
        'show_comment_count' => !empty($identity['show_comment_count']) ? 1 : 0,
        'show_member_since' => !empty($identity['show_member_since']) ? 1 : 0,
    ];
    $updates = array_map(static fn(string $column): string => $column . ' = VALUES(' . $column . ')', $columns);
    $updates[] = 'updated_at = NOW()';
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('user_profiles') . ' (' . implode(', ', array_keys($values)) . ', created_at, updated_at)'
        . ' VALUES (:' . implode(', :', array_keys($values)) . ', NOW(), NOW())'
        . ' ON DUPLICATE KEY UPDATE ' . implode(', ', $updates));
    $stmt->execute($values);
}

/**
 * $value as a Profile field stores it, refused past $limit characters. A
 * line break is one character, as the form's own fields count it: a browser
 * sends each as two, and it is stored as one.
 */
function bms_profile_text_with_limit(string $value, int $limit, string $label): string
{
    $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
    if (bms_text_length($value) > $limit) {
        throw new RuntimeException($label . ' is too long. Keep it under ' . $limit . ' characters.');
    }
    return $value;
}

function bms_profile_normalize_interests(string $input): array
{
    $parts = preg_split('/[\r\n,]+/', $input) ?: [];
    $interests = [];
    $seen = [];

    foreach ($parts as $part) {
        $interest = bms_profile_text_with_limit((string)$part, 50, 'Interest');
        if ($interest === '') {
            continue;
        }
        $key = function_exists('mb_strtolower') ? mb_strtolower($interest) : strtolower($interest);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $interests[] = $interest;
        if (count($interests) >= 12) {
            break;
        }
    }
    return $interests;
}

function bms_profile_interests_form_value(array $identity): string
{
    $items = [];
    foreach (($identity['interests'] ?? []) as $interest) {
        $interest = trim((string)$interest);
        if ($interest !== '') {
            $items[] = $interest;
        }
    }
    return implode("\n", $items);
}

function bms_update_current_user_identity(
    string $displayName,
    string $bio,
    string $website,
    string $profileVisibility,
    string $headline,
    string $location,
    string $aboutMarkdown,
    string $nowText,
    array $linksInput,
    string $interestsInput,
    array $featuredInput,
    bool $showPostCount,
    bool $showCommentCount,
    bool $showMemberSince
): array {
    $current = bms_current_user();
    $currentId = (int)($current['id'] ?? 0);
    if ($currentId < 1) {
        throw new RuntimeException('You must be signed in to edit a profile.');
    }

    $displayName = bms_display_name_from_input($displayName);
    $bio = bms_profile_text_with_limit($bio, 1000, 'Profile bio');
    // As long as its column takes.
    $website = bms_profile_normalize_public_url($website, 'website URL', 255);
    $profileVisibility = $profileVisibility === 'private' ? 'private' : 'public';
    $headline = bms_profile_text_with_limit($headline, 180, 'Headline');
    $location = bms_profile_text_with_limit($location, 190, 'Location');
    $aboutMarkdown = bms_profile_text_with_limit($aboutMarkdown, 12000, 'About section');
    $nowText = bms_profile_text_with_limit($nowText, 800, 'Now section');
    $links = bms_profile_normalize_links_input($linksInput);
    $interests = bms_profile_normalize_interests($interestsInput);
    $featuredItems = bms_profile_normalize_featured_input($featuredInput);

    $pdo = bms_db();
    $startedTransaction = !$pdo->inTransaction();
    if ($startedTransaction) {
        $pdo->beginTransaction();
    }

    try {
        $existingIdentity = bms_profile_identity_to_use($current, 'nothing was changed');
        $listed = bms_sitemap_listed_profile($currentId);
        $stmt = $pdo->prepare('UPDATE ' . bms_table('users') . ' SET display_name = :display_name, bio = :bio, website = :website, profile_visibility = :profile_visibility, updated_at = NOW() WHERE id = :id');
        $stmt->execute([
            'display_name' => $displayName,
            'bio' => $bio,
            'website' => $website,
            'profile_visibility' => $profileVisibility,
            'id' => $currentId,
        ]);
        bms_sitemap_profile_changed($currentId, $listed);

        bms_profile_identity_save($currentId, array_replace($existingIdentity, [
            'headline' => $headline,
            'about_markdown' => $aboutMarkdown,
            'location' => $location,
            'now_text' => $nowText,
            'links' => $links,
            'interests' => $interests,
            'featured_items' => $featuredItems,
            'show_post_count' => $showPostCount,
            'show_comment_count' => $showCommentCount,
            'show_member_since' => $showMemberSince,
        ]), ['headline', 'about_markdown', 'location', 'now_text', 'links_json', 'interests_json', 'featured_items_json', 'show_post_count', 'show_comment_count', 'show_member_since']);

        if (bms_normalize_role((string)($current['role'] ?? 'commenter')) === 'admin') {
            bms_set_setting('author_name', $displayName);
        }

        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if ($startedTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    $updatedUser = bms_find_user_by_id($currentId) ?? bms_current_user();
    return [
        'user' => $updatedUser,
        'identity' => bms_profile_identity_for_user($currentId, $updatedUser),
    ];
}

function bms_public_site_owner_user(): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    try {
        $stmt = bms_db()->query('SELECT id, username, display_name, role, status, bio, website, social_links, profile_visibility, avatar_path, created_at, updated_at FROM ' . bms_table('users') . " WHERE role = 'admin' AND status = 'active' ORDER BY id ASC LIMIT 1");
        $user = $stmt->fetch();
        if (!is_array($user)) {
            return null;
        }
        return bms_profile_user_is_viewable($user) ? $user : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_public_site_owner_user', $e);
        return null;
    }
}
