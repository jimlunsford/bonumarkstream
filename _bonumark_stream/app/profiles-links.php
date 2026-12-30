<?php

/**
 * A profile's links and featured items: checking them, the form's rows,
 * and the items shown. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

/** The most characters the address of a Profile link or of featured work has. */
const BMS_PROFILE_LINK_LIMIT = 2048;

/**
 * The web address $url as a Profile stores it, as a browser sends it
 * (bms_web_address_in_ascii()): with https:// when it names no scheme, and
 * at most $limit characters. '' for none.
 */
function bms_profile_normalize_public_url(string $url, string $label = 'URL', int $limit = BMS_PROFILE_LINK_LIMIT): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
    $url = bms_web_address_in_ascii($url);
    if (bms_text_length($url) > $limit) {
        throw new RuntimeException(ucfirst($label) . ' is too long. Keep it under ' . $limit . ' characters.');
    }
    if (!filter_var($url, FILTER_VALIDATE_URL)) {
        throw new RuntimeException('Enter a valid ' . strtolower($label) . ' or leave it blank.');
    }
    $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        throw new RuntimeException($label . ' must use http or https.');
    }
    return $url;
}

/**
 * The links of the form's rows ('label', 'url'), checked. A row without
 * either is none. An address that is in $stored, the Profile's links as they
 * are stored, stays as it is: one from before a limit stops no save.
 */
function bms_profile_normalize_links_input(array $rows, array $stored = []): array
{
    $links = [];
    $known = array_map(static fn(mixed $link): string => is_array($link) ? trim((string)($link['url'] ?? '')) : '', $stored);
    foreach ($rows as $row) {
        $label = bms_profile_text_with_limit($row['label'], 60, 'Profile link label');
        $urlRaw = trim($row['url']);
        if ($label === '' && $urlRaw === '') {
            continue;
        }
        if ($label === '') {
            throw new RuntimeException('Each profile link needs a label.');
        }
        if ($urlRaw === '') {
            throw new RuntimeException('Each profile link needs a URL.');
        }
        if (!in_array($urlRaw, $known, true)) {
            if (bms_text_length((preg_match('#^https?://#i', $urlRaw) === 1 ? '' : 'https://') . $urlRaw) > BMS_PROFILE_LINK_LIMIT) {
                throw new RuntimeException('The URL of the Profile link "' . $label . '" is too long. Keep it under ' . BMS_PROFILE_LINK_LIMIT . ' characters.');
            }
            $urlRaw = bms_profile_normalize_public_url($urlRaw, 'profile link URL');
        }
        $links[] = [
            'label' => $label,
            'url' => $urlRaw,
        ];
    }

    return $links;
}

function bms_profile_safe_links(array $links): array
{
    $safe = [];
    foreach ($links as $link) {
        if (!is_array($link)) {
            continue;
        }
        $label = trim((string)($link['label'] ?? ''));
        $url = trim((string)($link['url'] ?? ''));
        if ($label === '' || $url === '' || bms_text_length($url) > BMS_PROFILE_LINK_LIMIT || !filter_var($url, FILTER_VALIDATE_URL)) {
            continue;
        }
        $scheme = strtolower((string)(parse_url($url, PHP_URL_SCHEME) ?? ''));
        if (!in_array($scheme, ['http', 'https'], true)) {
            continue;
        }
        $safe[] = ['label' => $label, 'url' => $url];
        if (count($safe) >= 8) {
            break;
        }
    }
    return $safe;
}

/** The rows of $links in the Edit Profile form: at least one. */
function bms_profile_link_form_rows(array $links): array
{
    $rows = [];
    foreach ($links as $link) {
        if (!is_array($link) || count($rows) >= 8) {
            continue;
        }
        $label = trim((string)($link['label'] ?? ''));
        $url = trim((string)($link['url'] ?? ''));
        if ($label === '' && $url === '') {
            continue;
        }
        $rows[] = [
            'label' => $label,
            'url' => $url,
        ];
    }

    // Keep the editor compact. Saved links are the only rows shown once a
    // Profile has links. A single starter row is kept only for an empty
    // Profile so adding the first link still works without JavaScript.
    if ($rows === []) {
        $rows[] = ['label' => '', 'url' => ''];
    }

    return $rows;
}

function bms_profile_featured_type(string $type): string
{
    $type = strtolower(trim($type));
    return in_array($type, ['stream', 'page', 'external'], true) ? $type : 'external';
}

function bms_profile_featured_type_label(string $type): string
{
    return match (bms_profile_featured_type($type)) {
        'stream' => 'Stream post',
        'page' => 'Page',
        default => 'External link',
    };
}

function bms_profile_featured_internal_content(string $type, string $target): ?array
{
    $type = bms_profile_featured_type($type);
    $slug = bms_slugify($target);
    if (in_array($type, ['stream', 'page'], true)) {
        return bms_find_database_content_by_slug_status($slug, 'published', $type);
    }
    return null;
}

/**
 * The Featured work of the form's rows ('type', 'target', 'title',
 * 'description'), checked. An empty row is none. The address of an item that
 * is in $stored, the Profile's Featured work so far, isn't checked again: a
 * post or a Page that isn't published any more, or not at that address,
 * stays, and the Profile leaves it out until it is
 * (bms_profile_resolved_featured_items()).
 */
function bms_profile_normalize_featured_input(array $rows, array $stored = []): array
{
    $items = [];
    $known = array_map(static fn(mixed $item): string => is_array($item) ? bms_profile_featured_type((string)($item['type'] ?? '')) . ' ' . trim((string)($item['target'] ?? '')) : '', $stored);
    foreach ($rows as $row) {
        $type = bms_profile_featured_type($row['type']);
        $targetRaw = trim($row['target']);
        $title = bms_profile_text_with_limit($row['title'], 140, 'Featured work title');
        $description = bms_profile_text_with_limit($row['description'], 320, 'Featured work description');

        if ($targetRaw === '' && $title === '' && $description === '') {
            continue;
        }
        if ($targetRaw === '') {
            throw new RuntimeException('Each featured item needs a target.');
        }

        if ($type === 'external') {
            if ($title === '') {
                throw new RuntimeException('External featured links need a title.');
            }
            $target = in_array($type . ' ' . $targetRaw, $known, true) ? $targetRaw : bms_profile_normalize_public_url($targetRaw, 'featured link URL');
        } else {
            $target = bms_slugify($targetRaw);
            if (!in_array($type . ' ' . $target, $known, true) && !bms_profile_featured_internal_content($type, $target)) {
                throw new RuntimeException($type === 'page' ? 'Choose a published Page for featured work.' : 'Choose a published Stream post for featured work.');
            }
        }

        $items[] = [
            'type' => $type,
            'target' => $target,
            'title' => $title,
            'description' => $description,
        ];
    }

    return $items;
}

/** The rows of the Featured work $items in the Edit Profile form: at least one. 'hidden' says that the Profile doesn't show an item. */
function bms_profile_featured_form_rows(array $items): array
{
    $rows = [];
    foreach ($items as $item) {
        if (!is_array($item) || count($rows) >= 4) {
            continue;
        }
        $type = bms_profile_featured_type((string)($item['type'] ?? 'external'));
        $target = trim((string)($item['target'] ?? ''));
        $title = trim((string)($item['title'] ?? ''));
        $description = trim((string)($item['description'] ?? ''));
        if ($target === '' && $title === '' && $description === '') {
            continue;
        }
        $hidden = $type === 'external' ? bms_text_length($target) > BMS_PROFILE_LINK_LIMIT : $target !== '' && !bms_profile_featured_internal_content($type, $target);
        $rows[] = compact('type', 'target', 'title', 'description', 'hidden');
    }
    if ($rows === []) {
        $rows[] = ['type' => 'external', 'target' => '', 'title' => '', 'description' => '', 'hidden' => false];
    }
    return $rows;
}

/**
 * The published posts and Pages the Profile form offers for Featured work,
 * the newest $limit of each kind, each by its address, with the title its
 * own page has. The form stores the address alone: an item's title is what
 * the member types.
 */
function bms_profile_featured_content_options(int $limit = 250): array
{
    $options = ['stream' => [], 'page' => []];
    if (!bms_is_installed()) {
        return $options;
    }
    $limit = max(1, min(500, $limit));
    require_once __DIR__ . '/renderer.php';
    try {
        $stmt = bms_db()->prepare("SELECT title, slug, post_type, published_at, created_at, scheduled_at, status, content_front_matter, LEFT(content_body, 4000) AS content_body FROM " . bms_table('posts') . " WHERE status = 'published' AND post_type = ? ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT " . $limit);
        foreach (array_keys($options) as $type) {
            $stmt->execute([$type]);
            foreach (($stmt->fetchAll() ?: []) as $row) {
                $slug = bms_slugify((string)($row['slug'] ?? ''));
                // The start of a post's text is all its title can come from.
                $title = $type === 'page' ? trim((string)($row['title'] ?? '')) : bms_stream_public_title(bms_database_row_to_content_page($row));
                $options[$type][] = ['slug' => $slug, 'title' => $title !== '' ? $title : 'Untitled Page'];
            }
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_profile_featured_content_options', $e);
        return ['stream' => [], 'page' => []];
    }
    return $options;
}

function bms_profile_resolved_featured_items(array $items): array
{
    require_once __DIR__ . '/renderer.php';
    $resolved = [];
    foreach ($items as $item) {
        if (!is_array($item) || count($resolved) >= 4) {
            continue;
        }
        $type = bms_profile_featured_type((string)($item['type'] ?? 'external'));
        $target = trim((string)($item['target'] ?? ''));
        $title = trim((string)($item['title'] ?? ''));
        $description = trim((string)($item['description'] ?? ''));
        $url = '';
        $external = false;

        if ($type === 'external') {
            if ($target === '' || bms_text_length($target) > BMS_PROFILE_LINK_LIMIT || !filter_var($target, FILTER_VALIDATE_URL)) {
                continue;
            }
            $scheme = strtolower((string)(parse_url($target, PHP_URL_SCHEME) ?? ''));
            if (!in_array($scheme, ['http', 'https'], true) || $title === '') {
                continue;
            }
            $url = $target;
            $external = true;
        } else {
            $content = bms_profile_featured_internal_content($type, $target);
            if (!$content) {
                continue;
            }
            if ($title === '') {
                $title = $type === 'page' ? trim((string)($content['title'] ?? '')) ?: 'Page' : bms_stream_public_title($content);
            }
            $url = $type === 'page'
                ? bms_page_url_for_page($content)
                : bms_stream_url_for_post($content);
            if ($url === '') {
                continue;
            }
        }

        $resolved[] = [
            'type' => $type,
            'type_label' => bms_profile_featured_type_label($type),
            'target' => $target,
            'title' => $title,
            'description' => $description,
            'url' => $url,
            'external' => $external,
        ];
    }
    return $resolved;
}
