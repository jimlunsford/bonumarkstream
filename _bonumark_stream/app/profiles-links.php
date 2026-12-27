<?php

/**
 * A profile's links and featured items: checking them, the form's rows,
 * and the items shown. profiles.php loads this file.
 */

require_once __DIR__ . '/profiles.php';

/** The most characters the address of a Profile link or of featured work has. */
const BMS_PROFILE_LINK_LIMIT = 2048;

function bms_profile_normalize_public_url(string $url, string $label = 'URL', int $limit = BMS_PROFILE_LINK_LIMIT): string
{
    $url = trim($url);
    if ($url === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'https://' . $url;
    }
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

function bms_profile_normalize_links_input(array $input): array
{
    $labels = is_array($input['label'] ?? null) ? array_values($input['label']) : [];
    $urls = is_array($input['url'] ?? null) ? array_values($input['url']) : [];
    $count = min(8, max(count($labels), count($urls)));
    $links = [];

    for ($i = 0; $i < $count; $i++) {
        $label = bms_profile_text_with_limit((string)($labels[$i] ?? ''), 60, 'Profile link label');
        $urlRaw = trim((string)($urls[$i] ?? ''));
        if ($label === '' && $urlRaw === '') {
            continue;
        }
        if ($label === '') {
            throw new RuntimeException('Each profile link needs a label.');
        }
        if ($urlRaw === '') {
            throw new RuntimeException('Each profile link needs a URL.');
        }
        $links[] = [
            'label' => $label,
            'url' => bms_profile_normalize_public_url($urlRaw, 'profile link URL'),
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

function bms_profile_link_form_rows(array $identity, int $rowCount = 8): array
{
    $rowCount = max(1, min(8, $rowCount));
    $rows = [];
    foreach (($identity['links'] ?? []) as $link) {
        if (!is_array($link) || count($rows) >= $rowCount) {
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

function bms_profile_normalize_featured_input(array $input): array
{
    $types = is_array($input['type'] ?? null) ? array_values($input['type']) : [];
    $targets = is_array($input['target'] ?? null) ? array_values($input['target']) : [];
    $titles = is_array($input['title'] ?? null) ? array_values($input['title']) : [];
    $descriptions = is_array($input['description'] ?? null) ? array_values($input['description']) : [];
    $count = min(4, max(count($types), count($targets), count($titles), count($descriptions)));
    $items = [];

    for ($i = 0; $i < $count; $i++) {
        $type = bms_profile_featured_type((string)($types[$i] ?? 'external'));
        $targetRaw = trim((string)($targets[$i] ?? ''));
        $title = bms_profile_text_with_limit((string)($titles[$i] ?? ''), 140, 'Featured work title');
        $description = bms_profile_text_with_limit((string)($descriptions[$i] ?? ''), 320, 'Featured work description');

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
            $target = bms_profile_normalize_public_url($targetRaw, 'featured link URL');
        } else {
            $target = bms_slugify($targetRaw);
            $content = bms_profile_featured_internal_content($type, $target);
            if (!$content) {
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

function bms_profile_featured_form_rows(array $identity, int $rowCount = 4): array
{
    $rowCount = max(1, min(4, $rowCount));
    $rows = [];
    foreach (($identity['featured_items'] ?? []) as $item) {
        if (!is_array($item) || count($rows) >= $rowCount) {
            continue;
        }
        $type = bms_profile_featured_type((string)($item['type'] ?? 'external'));
        $target = trim((string)($item['target'] ?? ''));
        $title = trim((string)($item['title'] ?? ''));
        $description = trim((string)($item['description'] ?? ''));
        if ($target === '' && $title === '' && $description === '') {
            continue;
        }
        $rows[] = compact('type', 'target', 'title', 'description');
    }
    if ($rows === []) {
        $rows[] = ['type' => 'external', 'target' => '', 'title' => '', 'description' => ''];
    }
    return $rows;
}

/**
 * The published posts and Pages the Profile form offers for Featured work,
 * each by its address, with the title its own page has. The form stores the
 * address alone: an item's title is what the member types.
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
        $stmt = bms_db()->query("SELECT title, slug, post_type, published_at, created_at, scheduled_at, status, content_front_matter, LEFT(content_body, 4000) AS content_body FROM " . bms_table('posts') . " WHERE status = 'published' AND post_type IN ('stream', 'page') ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT " . $limit);
        foreach (($stmt->fetchAll() ?: []) as $row) {
            if (!is_array($row)) {
                continue;
            }
            $type = (string)($row['post_type'] ?? '') === 'page' ? 'page' : 'stream';
            $slug = bms_slugify((string)($row['slug'] ?? ''));
            // The start of a post's text is all its title can come from.
            $title = $type === 'page' ? trim((string)($row['title'] ?? '')) : bms_stream_public_title(bms_database_row_to_content_page($row));
            $options[$type][] = ['slug' => $slug, 'title' => $title !== '' ? $title : 'Untitled Page'];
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
