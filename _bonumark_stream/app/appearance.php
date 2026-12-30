<?php
// First, so that a page waits while an upgrade puts its files in place.
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/themes.php';

function bms_public_theme_class(string $context = ''): string
{
    $themeSlug = bms_active_public_theme_slug();
    $themeSlug = preg_replace('/[^a-z0-9_-]+/i', '-', $themeSlug) ?: 'default';
    $context = preg_replace('/[^a-z0-9_-]+/i', '-', $context) ?: 'site';
    $classes = 'bonumark-public public-theme-' . strtolower($themeSlug) . ' context-' . strtolower($context);
    if (bms_public_preview_mode()) {
        $classes .= ' bonumark-preview-mode is-preview-mode';
    }
    return trim($classes);
}

function bms_site_footer_text(): string
{
    return trim((string)bms_setting_or_config('site_footer_text', ''));
}

function bms_show_powered_by(): bool
{
    return (string)bms_setting_or_config('show_powered_by') === '1';
}






/**
 * The two settings that hold a Site identity image: the favicon, or the
 * share image that link previews show for a page without an image of its
 * own. Each is a Media Library image, kept by its id and its path.
 *
 * @return array{0:string,1:string} the setting of its id, then of its path
 */
function bms_site_identity_image_settings(string $kind): array
{
    return match ($kind) {
        'favicon' => ['site_favicon_media_id', 'site_favicon_path'],
        'share_image' => ['site_share_image_media_id', 'site_share_image_path'],
    };
}

function bms_site_identity_image_media_id(string $kind): int
{
    return max(0, (int)bms_setting_or_config(bms_site_identity_image_settings($kind)[0]));
}

function bms_site_identity_image_path(string $kind): string
{
    $path = trim((string)bms_setting_or_config(bms_site_identity_image_settings($kind)[1]));
    $path = str_replace('\\', '/', $path);
    $path = trim($path, '/');
    if ($path === '' || str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
        return '';
    }
    return str_starts_with($path, 'media/') ? $path : '';
}

/** Whether a Media Library item can be a Site identity image: an active JPG, PNG, GIF or WebP image in media/. */
function bms_site_identity_image_is_usable(array $media): bool
{
    if (bms_media_is_trashed($media)) {
        return false;
    }
    $publicPath = trim((string)($media['public_path'] ?? ''));
    $mime = strtolower(trim((string)($media['mime_type'] ?? '')));
    if ($publicPath === '' || !str_starts_with($publicPath, 'media/')) {
        return false;
    }
    if ($mime !== '' && !str_starts_with($mime, 'image/')) {
        return false;
    }
    $extension = strtolower(pathinfo($publicPath, PATHINFO_EXTENSION));
    return in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true);
}

function bms_site_identity_image_media(string $kind): ?array
{
    $id = bms_site_identity_image_media_id($kind);
    if ($id > 0) {
        $media = bms_media_find($id);
        if (is_array($media) && bms_site_identity_image_is_usable($media)) {
            return $media;
        }
    }

    $path = bms_site_identity_image_path($kind);
    if ($path !== '') {
        $media = bms_media_find_by_public_path($path);
        if (is_array($media) && bms_site_identity_image_is_usable($media)) {
            return $media;
        }
    }

    return null;
}

/**
 * A Site identity image as pages show it: its Media Library item, or, while
 * that item is not usable, as when it is in Trash, the file still at the
 * stored path. alt is the item's alt text. An image that is set to nothing,
 * or whose file is gone, has an empty url.
 */
function bms_site_identity_image_view_data(string $kind): array
{
    $media = bms_site_identity_image_media($kind);
    if (!$media) {
        $path = bms_site_identity_image_path($kind);
        if ($path !== '') {
            $file = bms_public_path($path);
            if ($file !== '' && is_file($file)) {
                $info = @getimagesize($file);
                $width = is_array($info) ? (int)($info[0] ?? 0) : 0;
                $height = is_array($info) ? (int)($info[1] ?? 0) : 0;
                $mime = is_array($info) ? (string)($info['mime'] ?? '') : '';
                $isSquare = $width > 0 && $height > 0 && abs($width - $height) <= 2;
                return [
                    'media' => null,
                    'id' => 0,
                    'url' => bms_url_path($path),
                    'path' => $path,
                    'mime' => $mime,
                    'width' => $width,
                    'height' => $height,
                    'alt' => '',
                    'is_square' => $isSquare,
                    'apple_touch_icon' => $isSquare && $width >= 180 && $height >= 180,
                ];
            }
        }
        return [
            'media' => null,
            'id' => 0,
            'url' => '',
            'path' => '',
            'mime' => '',
            'width' => 0,
            'height' => 0,
            'alt' => '',
            'is_square' => false,
            'apple_touch_icon' => false,
        ];
    }

    $width = max(0, (int)($media['width'] ?? 0));
    $height = max(0, (int)($media['height'] ?? 0));
    $isSquare = $width > 0 && $height > 0 && abs($width - $height) <= 2;
    return [
        'media' => $media,
        'id' => (int)($media['id'] ?? 0),
        'url' => bms_media_public_url_for_item($media),
        'path' => (string)($media['public_path'] ?? ''),
        'mime' => (string)($media['mime_type'] ?? ''),
        'width' => $width,
        'height' => $height,
        'alt' => trim((string)($media['alt_text'] ?? '')),
        'is_square' => $isSquare,
        'apple_touch_icon' => $isSquare && $width >= 180 && $height >= 180,
    ];
}

function bms_site_favicon_view_data(): array
{
    return bms_site_identity_image_view_data('favicon');
}

/**
 * The site's icon tags for a page's head: the Site Identity favicon, or the
 * empty icon of bms_site_favicon_placeholder_tags().
 */
function bms_site_favicon_tags(): string
{
    $favicon = bms_site_favicon_view_data();
    $url = trim((string)($favicon['url'] ?? ''));
    if ($url === '') {
        return bms_site_favicon_placeholder_tags();
    }

    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    $mime = trim((string)($favicon['mime'] ?? ''));
    $typeAttribute = $mime !== '' ? ' type="' . htmlspecialchars($mime, ENT_QUOTES, 'UTF-8') . '"' : '';
    $tags = '  <link rel="icon" href="' . $safeUrl . '"' . $typeAttribute . '>' . "\n";
    $tags .= '  <link rel="shortcut icon" href="' . $safeUrl . '"' . $typeAttribute . '>' . "\n";
    if (!empty($favicon['apple_touch_icon'])) {
        $tags .= '  <link rel="apple-touch-icon" href="' . $safeUrl . '">' . "\n";
    }
    return $tags;
}

/**
 * With no Site Identity favicon, a page that names no icon makes the
 * browser ask the site for /favicon.ico, which Bonumark Stream does not
 * have, and the browser shows its own icon after the miss. An empty icon
 * shows that same browser icon without the request. A site in a folder,
 * where /favicon.ico belongs to the address above it, a site with its own
 * favicon.ico beside index.php, and a static site export, whose host may
 * serve one, name no icon, as before.
 */
function bms_site_favicon_placeholder_tags(): string
{
    if (bms_base_path() !== ''
        || is_file(bms_public_path('favicon.ico'))
        || (function_exists('bms_static_site_export_rendering') && bms_static_site_export_rendering())) {
        return '';
    }
    return '  <link rel="icon" href="data:,">' . "\n";
}

/**
 * The Site identity share image, for link previews of a page without an
 * image of its own: its absolute address and the alt text of its Media
 * Library item. [] when none is set.
 *
 * @return array{url?:string,alt?:string}
 */
function bms_site_share_image(): array
{
    $image = bms_site_identity_image_view_data('share_image');
    $url = bms_site_absolute_url((string)($image['url'] ?? ''));
    return $url === '' ? [] : ['url' => $url, 'alt' => (string)($image['alt'] ?? '')];
}

/**
 * A public page's image tags for link previews: og:image and twitter:image,
 * each with its alt text when there is one, and twitter:card. $image is the
 * page's own image, ['url' => its absolute address, 'alt' => its text]; a
 * page without one uses the Site identity share image. With neither, the
 * page names no image and its card is a summary.
 */
function bms_public_share_image_tags(array $image = []): string
{
    if (trim((string)($image['url'] ?? '')) === '') {
        $image = bms_site_share_image();
    }
    $url = trim((string)($image['url'] ?? ''));
    if ($url === '') {
        return '<meta name="twitter:card" content="summary">';
    }
    $safeUrl = htmlspecialchars($url, ENT_QUOTES, 'UTF-8');
    $alt = trim((string)($image['alt'] ?? ''));
    $safeAlt = htmlspecialchars($alt, ENT_QUOTES, 'UTF-8');
    $tags = ['<meta property="og:image" content="' . $safeUrl . '">'];
    if ($alt !== '') {
        $tags[] = '<meta property="og:image:alt" content="' . $safeAlt . '">';
    }
    $tags[] = '<meta name="twitter:card" content="summary_large_image">';
    $tags[] = '<meta name="twitter:image" content="' . $safeUrl . '">';
    if ($alt !== '') {
        $tags[] = '<meta name="twitter:image:alt" content="' . $safeAlt . '">';
    }
    return implode("\n  ", $tags);
}

/**
 * The head of the pages that stand outside the Admin shell and share the
 * sign-in screen's look: the sign-in page and the installer. It names the
 * site's icon as every other page does (bms_site_favicon_tags()), and ends
 * with the opening body tag. $headTags go before the stylesheets, $scripts
 * after them.
 */
function bms_sign_in_page_head(string $title, string $headTags = '', string $scripts = ''): string
{
    $styleUrl = htmlspecialchars(bms_admin_asset_url('assets/style.css'), ENT_QUOTES, 'UTF-8');
    $adminStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin.css'), ENT_QUOTES, 'UTF-8');
    $adminShellStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-shell.css'), ENT_QUOTES, 'UTF-8');
    return "<!doctype html>\n<html lang=\"en\">\n<head>\n"
        . "  <meta charset=\"utf-8\">\n"
        . "  <meta name=\"viewport\" content=\"width=device-width, initial-scale=1\">\n"
        . '  <title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . "</title>\n"
        . bms_site_favicon_tags() . $headTags
        . '  <link rel="stylesheet" href="' . $styleUrl . "\">\n"
        . '  <link rel="stylesheet" href="' . $adminStyleUrl . "\">\n"
        . '  <link rel="stylesheet" href="' . $adminShellStyleUrl . "\">\n"
        . $scripts
        . "</head>\n<body class=\"bonumark-admin-login\">\n";
}

function bms_default_navigation_items(): array
{
    return [
        ['label' => 'Home', 'url' => '/', 'target' => '_self', 'order' => 10, 'source' => 'system'],
    ];
}

function bms_public_navigation_enabled(): bool
{
    return (string)bms_setting_or_config('primary_navigation_enabled', '0') === '1';
}

function bms_save_public_navigation_enabled(bool $enabled): void
{
    bms_set_setting('primary_navigation_enabled', $enabled ? '1' : '0');
}

function bms_public_navigation_account_links_enabled(): bool
{
    return (string)bms_setting_or_config('public_navigation_account_links_enabled') === '1';
}

function bms_save_public_navigation_account_links_enabled(bool $enabled): void
{
    bms_set_setting('public_navigation_account_links_enabled', $enabled ? '1' : '0');
}

function bms_normalize_navigation_item(array $item, int $position = 0): ?array
{
    $label = trim((string)($item['label'] ?? ''));
    $url = trim((string)($item['url'] ?? ''));
    if ($label === '' || $url === '') {
        return null;
    }

    $target = (string)($item['target'] ?? '_self');
    $source = preg_replace('/[^a-z0-9_-]+/i', '-', (string)($item['source'] ?? 'custom')) ?: 'custom';
    $objectType = preg_replace('/[^a-z0-9_-]+/i', '-', (string)($item['object_type'] ?? '')) ?: '';
    $objectSlug = preg_replace('/[^a-z0-9_-]+/i', '-', (string)($item['object_slug'] ?? '')) ?: '';

    return [
        'label' => bms_text_substr($label, 0, 80),
        'url' => bms_navigation_site_relative_url(bms_sanitize_navigation_url($url)),
        'target' => $target === '_blank' ? '_blank' : '_self',
        'order' => ($position + 1) * 10,
        'source' => substr(strtolower($source), 0, 40),
        'object_type' => substr(strtolower($objectType), 0, 40),
        'object_slug' => substr(strtolower($objectSlug), 0, 190),
        '_position' => $position,
    ];
}

/**
 * A navigation path relative to the site, as items are kept. Items built at
 * runtime with bms_url_path(), such as Sign in, Dashboard, My Profile, the
 * owner's Profile, and Following, already start with the folder of a site
 * installed in one, and so may a path the owner entered. The folder is
 * removed here, and bms_resolve_navigation_url() adds it back once.
 */
function bms_navigation_site_relative_url(string $url): string
{
    $base = bms_base_path();
    if ($base === '' || !str_starts_with($url, '/')) {
        return $url;
    }
    $rest = substr($url, strlen($base));
    if (!str_starts_with($url, $base) || ($rest !== '' && !in_array($rest[0], ['/', '?', '#'], true))) {
        return $url;
    }
    return $rest === '' || $rest[0] !== '/' ? '/' . $rest : $rest;
}

function bms_sort_navigation_items(array $items): array
{
    usort($items, function (array $a, array $b): int {
        $orderCompare = ((int)($a['order'] ?? 0)) <=> ((int)($b['order'] ?? 0));
        if ($orderCompare !== 0) {
            return $orderCompare;
        }
        return ((int)($a['_position'] ?? 0)) <=> ((int)($b['_position'] ?? 0));
    });

    return array_values(array_map(function (array $item): array {
        unset($item['_position']);
        return $item;
    }, $items));
}

function bms_navigation_items(): array
{
    $raw = (string)bms_setting_or_config('primary_navigation', '');
    if ($raw === '') {
        return bms_sort_navigation_items(bms_default_navigation_items());
    }

    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        return bms_sort_navigation_items(bms_default_navigation_items());
    }

    $items = [];
    foreach ($decoded as $index => $item) {
        if (!is_array($item)) {
            continue;
        }
        $normalized = bms_normalize_navigation_item($item, (int)$index);
        if ($normalized !== null) {
            $items[] = $normalized;
        }
    }

    return bms_sort_navigation_items($items);
}

function bms_navigation_url_key(string $url): string
{
    $resolved = bms_resolve_navigation_url($url);
    $parts = parse_url($resolved);
    if (!is_array($parts)) {
        return strtolower(trim($resolved));
    }

    $prefix = '';
    if (!empty($parts['scheme']) || !empty($parts['host'])) {
        $prefix = strtolower((string)($parts['scheme'] ?? '')) . '://' . strtolower((string)($parts['host'] ?? ''));
    }

    $path = (string)($parts['path'] ?? '/');
    $path = '/' . trim($path, '/');
    if ($path === '/') {
        $path = '/';
    }

    $query = (string)($parts['query'] ?? '');
    if ($query !== '') {
        parse_str($query, $queryParts);
        unset($queryParts['csrf_token'], $queryParts['_csrf']);
        ksort($queryParts);
        $query = http_build_query($queryParts, '', '&', PHP_QUERY_RFC3986);
    }

    $fragment = (string)($parts['fragment'] ?? '');
    return strtolower($prefix . $path . ($query !== '' ? '?' . $query : '') . ($fragment !== '' ? '#' . $fragment : ''));
}

function bms_navigation_has_url(array $items, string $url): bool
{
    $needle = bms_navigation_url_key($url);
    foreach ($items as $item) {
        if (bms_navigation_url_key((string)($item['url'] ?? '')) === $needle) {
            return true;
        }
    }
    return false;
}

/**
 * A host as a browser asks for it: percent-decoded, in lower case, without
 * a dot at its end, and, where PHP has intl, an internationalized name in
 * punycode.
 */
function bms_navigation_host(string $host): string
{
    $host = rawurldecode($host);
    if (function_exists('idn_to_ascii') && preg_match('/[^\x00-\x7F]/', $host) === 1) {
        $host = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) ?: $host;
    }
    return strtolower(str_ends_with($host, '.') ? substr($host, 0, -1) : $host);
}

/**
 * Whether the full address $url is one of this site's, for the menu: 'own'
 * when its host is the site's, in any spelling bms_navigation_host() knows,
 * 'www' when the two differ by www. at the start, which can be another site,
 * and '' for any other address. The scheme and the port count as in
 * bms_is_site_address(), which compares the host letter by letter.
 */
function bms_navigation_site_address(string $url): string
{
    $site = (string)parse_url(bms_site_url(), PHP_URL_HOST);
    $host = (string)parse_url($url, PHP_URL_HOST);
    $names = array_map('bms_navigation_host', [$host, $site]);
    if ($host === '' || preg_replace('/^www\./', '', $names[0]) !== preg_replace('/^www\./', '', $names[1])) {
        return '';
    }
    $url = preg_replace_callback('~^(https?://(?:[^/?#]*@)?)[^/?#:]*~i', static fn(array $match): string => $match[1] . $site, $url) ?? $url;
    return !bms_is_site_address($url) ? '' : ($names[0] === $names[1] ? 'own' : 'www');
}

/**
 * The Pages of this site that $url, a menu item's address, names, as the
 * site's routes read it from a visitor's browser: their slugs, and whether
 * the address can be another site's ('elsewhere'). A Page's address is
 * /pages/<slug>/, with or without its last slash or index.html; page.php,
 * also with a path after it, and any address that names the page route, take
 * the slug from the query. It counts with the site's folder or without, as a
 * full address of this site (bms_navigation_site_address()), in other letter
 * case, percent-encoded, and with a query or a fragment. '' stands for a
 * slug no Page can have, and [] for the address of anything else.
 *
 * @return array{slugs:list<string>,elsewhere:bool}
 */
function bms_navigation_page_slugs(string $url): array
{
    $none = ['slugs' => [], 'elsewhere' => false];
    // A browser leaves tabs out of an address.
    $url = str_replace("\t", '', bms_resolve_navigation_url($url));
    $elsewhere = false;
    if (preg_match('~^https?://~i', $url) === 1) {
        $address = bms_navigation_site_address($url);
        if ($address === '') {
            return $none;
        }
        $elsewhere = $address === 'www';
        $url = (string)preg_replace('~^https?://[^/?#]*~i', '', $url);
    } elseif (!str_starts_with($url, '/')) {
        return $none;
    }
    [$path, $query] = explode('?', explode('#', $url, 2)[0], 2) + [1 => ''];
    // The browser resolves . and .. first; then the server decodes the path
    // and reads two slashes as one.
    $segments = [];
    foreach (explode('/', $path) as $segment) {
        $dots = str_ireplace('%2e', '.', $segment);
        if ($dots === '..') {
            array_pop($segments);
        } elseif ($dots !== '.') {
            $segments[] = $segment;
        }
    }
    $segments = array_values(array_filter(explode('/', rawurldecode(implode('/', $segments))), static fn(string $segment): bool => $segment !== ''));
    $folder = bms_base_path() !== '' ? explode('/', trim(rawurldecode(bms_base_path()), '/')) : [];
    if (array_slice($segments, 0, count($folder)) !== $folder) {
        return $none;
    }
    $segments = array_slice($segments, count($folder));
    $names = array_map('strtolower', $segments);
    $slugs = [];
    if (($names[0] ?? '') === 'pages' && (count($names) === 2 || (count($names) === 3 && in_array($names[2], ['index.html', 'index.php'], true)))) {
        $slugs[] = bms_slug_text($segments[1]);
    }
    parse_str($query, $parameters);
    // page.php is the page route, whatever route its query names. Elsewhere
    // the name is read as bms_dispatch_public_route() reads it.
    $route = $parameters['__bonumark_route'] ?? ($slugs !== [] ? 'page' : '');
    $route = ($names[0] ?? '') === 'page.php' ? 'page' : (is_string($route) ? strtolower(trim($route)) : '');
    $slug = $parameters['slug'] ?? (($names[0] ?? '') === 'stream' && count($names) === 2 ? $segments[1] : '');
    if ($route === 'page' && is_string($slug) && $slug !== '') {
        $slugs[] = bms_slug_text($slug);
    }
    return ['slugs' => array_values(array_unique($slugs)), 'elsewhere' => $elsewhere];
}

/** What each of $items names (bms_navigation_page_slugs()), by the item's key. */
function bms_navigation_items_named(array $items): array
{
    return array_map(static fn(array $item): array => bms_navigation_page_slugs((string)($item['url'] ?? '')), $items);
}

/**
 * The Pages $named, from bms_navigation_items_named(), stands for, each as
 * its title and its status, by its slug: the published one where a draft has
 * the same slug, and 'trash' for one that is only in Trash. The Pages of the
 * whole menu are read in one query, and Trash in a second one, only for what
 * asks for it: $reasons, Admin's list of the items, or a link that can be
 * another site's. A failed read is thrown.
 */
function bms_navigation_pages(array $named, bool $reasons = false): array
{
    $slugs = array_values(array_unique(array_merge([], ...array_column($named, 'slugs'))));
    if ($slugs === []) {
        return [];
    }
    $statement = bms_db()->prepare('SELECT slug, title, status FROM ' . bms_table('posts') . " WHERE post_type = 'page' AND slug IN (" . implode(', ', array_fill(0, count($slugs), '?')) . ')');
    $statement->execute($slugs);
    $pages = [];
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $slug = strtolower((string)$row['slug']);
        if (($pages[$slug]['status'] ?? '') !== 'published') {
            $pages[$slug] = ['title' => (string)$row['title'], 'status' => (string)$row['status']];
        }
    }
    $slugs = array_values(array_diff($reasons ? $slugs : array_merge([], ...array_column(array_filter($named, static fn(array $item): bool => $item['elsewhere']), 'slugs')), array_keys($pages)));
    if ($slugs !== []) {
        $statement = bms_db()->prepare('SELECT slug, title FROM ' . bms_table('trash') . " WHERE original_status IN ('page_draft', 'page_published') AND slug IN (" . implode(', ', array_fill(0, count($slugs), '?')) . ') ORDER BY deleted_at, id');
        $statement->execute($slugs);
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pages[strtolower((string)$row['slug'])] = ['title' => (string)$row['title'], 'status' => 'trash'];
        }
    }
    return $pages;
}

/**
 * The first slug that keeps an item of the menu from visitors, or null when
 * they see it: one of the Pages in $named, what the item names, isn't
 * published, by $pages (bms_navigation_pages()). A link that can be another
 * site's is kept from them only when this site has the Page.
 */
function bms_navigation_hiding_slug(array $named, array $pages): ?string
{
    foreach ($named['slugs'] as $slug) {
        $status = $pages[$slug]['status'] ?? '';
        if ($status !== 'published' && ($status !== '' || !$named['elsewhere'])) {
            return $slug;
        }
    }
    return null;
}

/**
 * $items as visitors see them: without each one whose Page isn't published,
 * whether it was added as a Page or typed as a link
 * (bms_navigation_page_slugs()). It is there again once the Page is
 * published. When the Pages can't be read, the page being made fails
 * (bms_log_lookup_failure()), and so does the static export: neither shows a
 * shorter menu. The notice in the page's place, and the page a form is
 * answered with, which must say what became of it, name no Page, as nothing
 * says that it is published.
 */
function bms_navigation_items_shown(array $items): array
{
    $named = bms_navigation_items_named($items);
    try {
        $pages = bms_navigation_pages($named);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_navigation_pages', $e);
        if (function_exists('bms_static_site_export_rendering') && bms_static_site_export_rendering()) {
            throw $e;
        }
        return array_values(array_filter($items, static fn(int|string $key): bool => $named[$key]['slugs'] === [], ARRAY_FILTER_USE_KEY));
    }
    return array_values(array_filter($items, static fn(int|string $key): bool => bms_navigation_hiding_slug($named[$key], $pages) === null, ARRAY_FILTER_USE_KEY));
}

/**
 * Why visitors don't see an item of the menu, for Admin's list of them: a
 * sentence for each of $items, by its key, or '' for one they see
 * (bms_navigation_items_shown()). Null when the Pages can't be read.
 */
function bms_navigation_hidden_notes(array $items): ?array
{
    $named = bms_navigation_items_named($items);
    try {
        $pages = bms_navigation_pages($named, true);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_navigation_hidden_notes', $e);
        return null;
    }
    return array_map(static function (array $item) use ($pages): string {
        $slug = bms_navigation_hiding_slug($item, $pages);
        if ($slug === null) {
            return '';
        }
        if (!isset($pages[$slug])) {
            return 'No Page has this address. Change the URL to a published Page\'s, or remove the item.';
        }
        return 'The Page “' . bms_post_name_for_message($pages[$slug]) . '” is ' . ($pages[$slug]['status'] === 'trash'
            ? 'in Trash. Visitors see this item again once it is restored and published.'
            : 'a draft. Visitors see this item again once it is published.');
    }, $named);
}

/**
 * What Admin adds when a change to the Page that had $slug keeps its item in
 * the menu from visitors, or leaves it with an old address: '' when the menu
 * has none, and when another Page is published at that address, which the
 * item then shows. $status is what the Page is now: 'draft', 'trash', or,
 * with the new slug $newSlug, 'published' or 'draft'.
 */
function bms_navigation_page_change_note(string $slug, string $status, string $newSlug = ''): string
{
    $named = array_filter(bms_navigation_items_named(bms_navigation_items()), static fn(array $item): bool => in_array($slug, $item['slugs'], true));
    if ($named === []) {
        return '';
    }
    $pages = [];
    try {
        $pages = bms_navigation_pages([['slugs' => [$slug], 'elsewhere' => true]]);
        if (($pages[$slug]['status'] ?? '') === 'published') {
            return '';
        }
    } catch (Throwable $e) {
        // The change is saved, and the note holds without what can't be read.
        bms_log_lookup_failure('bms_navigation_page_change_note', $e);
    }
    if ($newSlug === '') {
        return 'The menu has this Page. Visitors don\'t see that item until the Page is ' . ($status === 'trash' ? 'restored and published.' : 'published again.');
    }
    $change = 'hange its URL to /' . bms_page_relative_directory($newSlug) . '/ in Settings → Navigation';
    $old = 'The menu still has this Page\'s old address, /' . bms_page_relative_directory($slug) . '/. ';
    if (array_filter($named, static fn(array $item): bool => bms_navigation_hiding_slug($item, $pages) !== null) === []) {
        // Links with or without www., which can be another site's.
        return $old . 'Visitors see that item, with the old address: c' . $change . ', or remove the item.';
    }
    return $old . ($status === 'published' ? 'Visitors don\'t see that item now: c' . $change . '.' : 'C' . $change . ', so visitors see that item once the Page is published.');
}

function bms_public_navigation_account_items(): array
{
    if (!function_exists('bms_is_logged_in')) {
        return [];
    }

    $items = [];
    if (!bms_is_logged_in()) {
        $items[] = [
            'label' => 'Sign in',
            'url' => bms_url_path('account.php'),
            'target' => '_self',
            'source' => 'system-account',
        ];

        $registrationEnabled = function_exists('bms_public_registration_enabled') && bms_public_registration_enabled();
        if ($registrationEnabled) {
            $items[] = [
                'label' => 'Create account',
                'url' => bms_url_path('account.php#create-account'),
                'target' => '_self',
                'source' => 'system-account',
            ];
        }

        return $items;
    }

    $user = function_exists('bms_current_user') ? bms_current_user() : [];
    $canViewAdmin = function_exists('bms_current_user_can') && bms_current_user_can('view_admin');
    $items[] = [
        'label' => $canViewAdmin ? 'Dashboard' : 'Account',
        // The Admin folder with its slash, which web servers serve without a redirect.
        'url' => $canViewAdmin ? bms_url_path('admin/') : bms_url_path('account.php'),
        'target' => '_self',
        'source' => 'system-account',
    ];

    if (is_array($user) && (int)($user['id'] ?? 0) > 0 && function_exists('bms_public_profile_url_for_user')) {
        $items[] = [
            'label' => 'My Profile',
            'url' => bms_public_profile_url_for_user($user),
            'target' => '_self',
            'source' => 'system-account',
        ];
    }

    // Sign out remains a CSRF-protected POST action on the account page.
    // Public navigation items are links, so they must not create a logout URL.

    return $items;
}

function bms_public_navigation_items(bool $includeAccountItems = true): array
{
    $items = bms_navigation_items();
    if (!$items) {
        $items = bms_default_navigation_items();
    }
    $items = bms_navigation_items_shown($items);
    // Numbered again once hidden items are out, so the site's own links
    // below come after all of these.
    foreach ($items as $position => $item) {
        $items[$position]['order'] = ($position + 1) * 10;
    }

    // Bonumark Stream has one publishing owner and one existing Stream. The
    // owner's public Profile is the identity counterpart to that Stream, not a
    // second feed. Add it as a normal navigation destination when it is public.
    // A Static Site Export holds no Profile page for it to lead to.
    $staticExport = function_exists('bms_static_site_export_rendering') && bms_static_site_export_rendering();
    if (!$staticExport && function_exists('bms_public_site_owner_user') && function_exists('bms_public_profile_url_for_user')) {
        $owner = bms_public_site_owner_user();
        if (is_array($owner)) {
            $ownerProfileUrl = bms_public_profile_url_for_user($owner);
            if ($ownerProfileUrl !== '' && !bms_navigation_has_url($items, $ownerProfileUrl)) {
                $normalized = bms_normalize_navigation_item([
                    'label' => 'Profile',
                    'url' => $ownerProfileUrl,
                    'target' => '_self',
                    'source' => 'system-profile',
                ], count($items));
                if ($normalized !== null) {
                    $items[] = $normalized;
                }
            }
        }
    }

    $followingVisible = $includeAccountItems
        && bms_activitypub_enabled()
        && function_exists('bms_current_user_can') && bms_current_user_can('view_admin')
        && !$staticExport;
    if ($followingVisible && !bms_navigation_has_url($items, bms_url_path('following/'))) {
        $normalized = bms_normalize_navigation_item([
            'label' => 'Following',
            'url' => bms_url_path('following/'),
            'target' => '_self',
            'source' => 'system-following',
        ], count($items));
        if ($normalized !== null) {
            $items[] = $normalized;
        }
    }

    if ($includeAccountItems && bms_public_navigation_account_links_enabled()) {
        foreach (bms_public_navigation_account_items() as $accountItem) {
            $normalized = bms_normalize_navigation_item($accountItem, count($items));
            if ($normalized === null || bms_navigation_has_url($items, (string)$normalized['url'])) {
                continue;
            }
            $items[] = $normalized;
        }
    }

    return bms_sort_navigation_items($items);
}

/** What a menu item's address can start with, when it isn't a path of this site. */
const BMS_NAVIGATION_SCHEMES = ['http', 'https', 'mailto', 'tel', 'sms'];

/**
 * Why Navigation can't use $url, an address as it was typed, or '' when it
 * can: what bms_sanitize_navigation_url() would make another address of is
 * refused, with what to type in its place. So is one that looks like another
 * site's, an email address or a phone number without what it starts with,
 * since it would lead to a page of this site that isn't there.
 */
function bms_navigation_url_problem(string $url): string
{
    $url = trim(str_replace('\\', '/', $url));
    if ($url === '') {
        return 'An item needs an address.';
    }
    if (preg_match('/[\x00-\x1F\x7F]/', $url) === 1) {
        return 'An address is one line, without tabs.';
    }
    if (str_starts_with($url, '#')) {
        return bms_sanitize_navigation_url($url) === $url ? '' : 'After #, an address has only letters, digits, dashes, underscores, dots and colons, and no spaces.';
    }
    if (str_starts_with($url, '//')) {
        return 'Write the address in full, such as https://' . (ltrim($url, '/') ?: 'example.com') . '.';
    }
    $firstPart = preg_split('~[/?#]~', $url, 2)[0];
    if (preg_match('/^[^\s@:]+@[^\s@:]+\.[^\s@:]+$/D', $url) === 1) {
        return 'For an email address, write mailto:' . $url . '.';
    }
    if (preg_match('/^\+[\d\s().-]{5,}$/D', $url) === 1) {
        return 'For a phone number, write tel:' . $url . '.';
    }
    // A name with a dot is another site's, unless it ends as a file does.
    if (preg_match('/^(?:(?:[\p{L}\p{N}_-]+\.)+(?!(?:' . BMS_NAVIGATION_FILE_ENDINGS . ')$)\p{L}[\p{L}\p{N}-]+|\d{1,3}(?:\.\d{1,3}){3})(?::\d+)?$/iuD', $firstPart) === 1) {
        return 'For another site, write https://' . $url . '. For a page or a file of this site, start with a slash: /' . $url . '.';
    }
    if (preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $match) === 1) {
        $scheme = strtolower($match[1]);
        if (!in_array($scheme, BMS_NAVIGATION_SCHEMES, true)) {
            return 'A menu item can’t use an address that starts with ' . $match[1] . ':. It can be a web address, a path on this site, or start with mailto:, tel: or sms:.';
        }
        $rest = substr($url, strlen($match[0]));
        if (in_array($scheme, ['http', 'https'], true) && preg_match('~^//[^\s/?#]+(?:[/?#]|$)~', $rest) !== 1) {
            return 'This is no whole web address. One reads https://example.com/page.';
        }
        return trim($rest) === '' ? 'Nothing comes after ' . $match[0] : '';
    }
    return bms_sanitize_navigation_url($url) === '/' && $url !== '/' ? 'A path on this site starts at its top, such as /about/. It can’t have ./ or ../ in it.' : '';
}

/** How the name of a file ends, where a menu item's address without a slash in front could also be another site's. */
const BMS_NAVIGATION_FILE_ENDINGS = 'xml|txt|php|html?|json|pdf|jpe?g|png|gif|webp|avif|svg|ico|css|js|webmanifest|csv|mp3|m4a|mp4|webm|ogg|epub|docx?|xlsx?|odt|ics|vcf|rss|atom|opml';

function bms_sanitize_navigation_url(string $url): string
{
    $url = trim(str_replace('\\', '/', $url));
    if ($url === '') {
        return '/';
    }

    if (str_contains($url, "\0") || preg_match('/[\r\n]/', $url)) {
        return '/';
    }

    if (str_starts_with($url, '#')) {
        return preg_match('/^#[A-Za-z0-9_\-:.]+$/', $url) === 1 ? $url : '/';
    }

    if (str_starts_with($url, '//')) {
        return '/';
    }

    // PHP reads a short number, as in tel:911, as the port of a host.
    if (preg_match('/^(?:tel|sms):/i', $url) === 1) {
        return $url;
    }

    $scheme = parse_url($url, PHP_URL_SCHEME);
    if (is_string($scheme) && $scheme !== '') {
        $scheme = strtolower($scheme);
        if (!in_array($scheme, BMS_NAVIGATION_SCHEMES, true)) {
            return '/';
        }
        return $url;
    }

    $decoded = rawurldecode($url);
    $path = parse_url($decoded, PHP_URL_PATH);
    $path = is_string($path) ? $path : $decoded;
    if (str_starts_with($path, './') || str_starts_with($path, '../') || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
        return '/';
    }

    return '/' . ltrim($url, '/');
}

function bms_resolve_navigation_url(string $url): string
{
    // A path may already name the site's folder; it is named once.
    $url = bms_navigation_site_relative_url(bms_sanitize_navigation_url($url));
    if ($url === '/') {
        return bms_url_path();
    }
    if (str_starts_with($url, '#') || preg_match('#^(https?://|mailto:|tel:|sms:)#i', $url) === 1) {
        return $url;
    }
    return bms_url_path(ltrim($url, '/'));
}

function bms_normalize_navigation_path(string $path): string
{
    $path = parse_url($path, PHP_URL_PATH);
    $path = is_string($path) ? $path : '/';
    $path = '/' . trim($path, '/');
    if ($path !== '/') {
        $path .= '/';
    }
    return $path;
}

function bms_current_navigation_path(?string $currentPath = null): string
{
    if ($currentPath !== null && trim($currentPath) !== '') {
        $path = $currentPath;
    } else {
        $path = (string)($_SERVER['REQUEST_URI'] ?? '/');
    }

    if (preg_match('#^(https?://|mailto:)#i', $path) === 1) {
        return bms_normalize_navigation_path($path);
    }

    $base = parse_url(bms_url_path(), PHP_URL_PATH);
    $base = is_string($base) ? trim($base, '/') : '';
    $normalized = bms_normalize_navigation_path($path);
    if ($base !== '' && trim($normalized, '/') === $base) {
        // The site's folder itself is the site's home.
        return '/';
    }
    if ($base !== '' && str_starts_with(trim($normalized, '/'), $base . '/')) {
        $normalized = '/' . substr(trim($normalized, '/'), strlen($base) + 1);
        if ($normalized !== '/') {
            $normalized = '/' . trim($normalized, '/') . '/';
        }
    }
    return $normalized;
}

function bms_navigation_item_is_active(array $item, ?string $currentPath = null): bool
{
    $url = (string)($item['url'] ?? '');
    if ($url === '' || str_starts_with($url, '#') || preg_match('#^(https?://|mailto:|tel:|sms:)#i', $url) === 1) {
        return false;
    }

    $itemPath = bms_current_navigation_path(bms_resolve_navigation_url($url));
    $current = bms_current_navigation_path($currentPath);

    if ($itemPath === '/') {
        return $current === '/';
    }

    return $current === $itemPath;
}

/** How many items the menu holds. */
const BMS_NAVIGATION_MAX_ITEMS = 100;

/**
 * Store $items as the menu. Throws, and the stored menu stays, when there
 * are more than it holds, and when they can't be written, as when a label or
 * a URL isn't valid UTF-8.
 */
function bms_save_navigation_items(array $items): void
{
    $normalizedItems = [];
    $position = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        $normalized = bms_normalize_navigation_item($item, $position);
        if ($normalized === null) {
            continue;
        }
        $normalizedItems[] = $normalized;
        $position++;
    }
    if (count($normalizedItems) > BMS_NAVIGATION_MAX_ITEMS) {
        throw new RuntimeException('The menu holds ' . BMS_NAVIGATION_MAX_ITEMS . ' items, and it is full, so nothing was added. Remove an item first.');
    }

    $menu = json_encode(bms_sort_navigation_items($normalizedItems), JSON_UNESCAPED_SLASHES);
    // The items as they came count too: where a label isn't valid UTF-8,
    // cutting it writes a question mark there.
    if ($menu === false || json_encode($items) === false) {
        throw new RuntimeException('The menu was not saved, and stays as it was: a label or a URL in it has characters this site can\'t store. Type it again, then save.');
    }
    bms_set_setting('primary_navigation', $menu);
}

/**
 * Add an item to the menu as it is stored, in one transaction: $item gets
 * the menu's items and returns the one to add, $save gets them with it at
 * the end. The menu's row in the settings is held from the read to the
 * write, so of two items added at the same moment the second is added to a
 * menu that has the first. A site that never saved a menu has no such row:
 * it is made first, with what the site shows without one.
 */
function bms_add_navigation_item(callable $item, callable $save): void
{
    $cache = &bms_setting_cache();
    try {
        bms_content_transaction(static function () use ($item, $save, &$cache): void {
            $pdo = bms_db();
            $settings = bms_table('settings');
            $pdo->prepare('INSERT INTO ' . $settings . " (setting_key, setting_value, updated_at) VALUES ('primary_navigation', ?, NOW()) ON DUPLICATE KEY UPDATE setting_key = setting_key")
                ->execute([(string)(bms_config()['primary_navigation'] ?? '')]);
            // This request may have read the menu before it held it.
            $cache['primary_navigation'] = $pdo->query('SELECT setting_value FROM ' . $settings . " WHERE setting_key = 'primary_navigation' FOR UPDATE")->fetchColumn();
            $items = bms_navigation_items();
            $items[] = $item($items);
            $save($items);
        }, 'Check the menu before you try again.');
    } catch (Throwable $e) {
        // What was written is undone, so it is read again.
        $cache = [];
        throw $e;
    }
}

function bms_render_public_navigation_list(string $class = 'site-nav', string $id = 'site-primary-nav', ?string $currentPath = null, bool $includeAccountItems = true): string
{
    if (!bms_public_navigation_enabled()) {
        return '';
    }

    $items = bms_public_navigation_items($includeAccountItems);
    if (!$items) {
        return '';
    }

    $html = '<nav id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '" class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" aria-label="Primary menu">';
    $html .= '<ul class="site-nav-list">';
    foreach ($items as $item) {
        $active = bms_navigation_item_is_active($item, $currentPath);
        $liClass = $active ? ' class="is-active"' : '';
        $linkClass = $active ? ' class="is-active" aria-current="page"' : '';
        $label = htmlspecialchars((string)$item['label'], ENT_QUOTES, 'UTF-8');
        $url = htmlspecialchars(bms_resolve_navigation_url((string)$item['url']), ENT_QUOTES, 'UTF-8');
        $target = (string)($item['target'] ?? '_self') === '_blank' ? ' target="_blank" rel="noopener"' : '';
        $html .= '<li' . $liClass . '><a href="' . $url . '"' . $target . $linkClass . '>' . $label . '</a></li>';
    }
    $html .= '</ul></nav>';
    return $html;
}

function bms_navigation_prepare_page_item(array $page, string $label = ''): ?array
{
    $slug = bms_slugify((string)($page['slug'] ?? ''));

    $pageLabel = trim($label) !== '' ? trim($label) : trim((string)($page['title'] ?? 'Page'));
    if ($pageLabel === '') {
        $pageLabel = 'Page';
    }

    return [
        'label' => bms_text_substr($pageLabel, 0, 80),
        'url' => '/' . trim(bms_page_relative_directory($slug), '/') . '/',
        'target' => '_self',
        'source' => 'page',
        'object_type' => 'page',
        'object_slug' => $slug,
    ];
}

/**
 * The number of published Stream Posts the public header shows, the same on
 * every page: those Home lists, without the owner's replies to other people's
 * posts. The database counts them: loading every published post to count it
 * made each permalink, Page, and Profile read the whole archive.
 */
function bms_stream_published_count(?int $knownCount = null): int
{
    if ($knownCount !== null) {
        return max(0, $knownCount);
    }

    // As Home counts them (bms_render_stream_index_from_database()).
    require_once __DIR__ . '/database.php';
    return bms_stream_query_count(['statuses' => ['published'], 'main_stream' => true]);
}

function bms_stream_count_label(int $count): string
{
    return number_format($count) . ' ' . ($count === 1 ? 'post' : 'posts');
}

function bms_render_public_header(string $context = 'page', ?int $streamPostCount = null, ?string $currentPath = null): string
{
    $siteNameRaw = (string)bms_setting_or_config('site_name');
    $taglineRaw = (string)bms_setting_or_config('site_tagline');
    $taglineHtml = bms_sanitize_site_identity_html($taglineRaw);
    $homeUrlRaw = bms_url_path();
    $previewMode = bms_public_preview_mode();
    // A page shown because something couldn't be read names no number of posts.
    $showCount = !$previewMode && $context !== 'unavailable';
    $count = $showCount ? bms_stream_published_count($streamPostCount) : 0;
    $countLabelRaw = $showCount ? bms_stream_count_label($count) : '';
    $staticExport = function_exists('bms_static_site_export_rendering') && bms_static_site_export_rendering();
    $includeAccountNavigation = !$staticExport;
    $navHtml = $previewMode ? '' : bms_render_public_navigation_list('site-nav stream-site-nav', 'site-primary-nav', $currentPath, $includeAccountNavigation);
    $titleTag = $context === 'home' ? 'h1' : 'p';
    $themeSettings = bms_public_theme_settings();
    $menuLabel = trim((string)($themeSettings['menu_label'] ?? 'Menu')) ?: 'Menu';

    return bms_render_public_theme_template('header', [
        'context' => $previewMode ? 'preview' : $context,
        'preview_mode' => $previewMode,
        'preview_header_state' => $previewMode,
        'site_name' => $siteNameRaw,
        'tagline' => $taglineRaw,
        'tagline_html' => $taglineHtml,
        'home_url' => $homeUrlRaw,
        'count' => $count,
        'count_label' => $countLabelRaw,
        'show_count_chip' => $showCount,
        'show_public_menu' => !$previewMode,
        'navigation_html' => $previewMode ? '' : $navHtml,
        'navigation_current_path' => $previewMode ? null : $currentPath,
        'title_tag' => $titleTag,
        'menu_label' => $menuLabel,
        'theme_settings' => $themeSettings,
    ]);
}

function bms_public_footer_items(): array
{
    $items = [];

    $footerText = trim(bms_site_footer_text());
    $footerPlainText = trim(bms_site_identity_plain_text($footerText));
    $footerHtml = bms_sanitize_site_identity_html($footerText);
    if ($footerPlainText !== '' && trim(strip_tags($footerHtml, '<a>')) !== '') {
        $items[] = [
            'key' => 'custom',
            'text' => $footerPlainText,
            'html' => $footerHtml,
        ];
    }

    if (bms_show_powered_by()) {
        $items[] = [
            'key' => 'powered',
            'text' => 'Published with Bonumark Stream.',
            'html' => 'Published with <a href="https://bonumark.org" target="_blank" rel="noopener noreferrer">Bonumark Stream</a>.',
        ];
    }

    return $items;
}

function bms_render_public_footer(?string $currentPath = null): string
{
    $footerItems = bms_public_footer_items();
    $customItem = null;
    foreach ($footerItems as $item) {
        if (($item['key'] ?? '') === 'custom') {
            $customItem = $item;
            break;
        }
    }

    return bms_render_public_theme_template('footer', [
        'footer_text' => (string)($customItem['text'] ?? ''),
        'footer_html' => (string)($customItem['html'] ?? ''),
        'footer_items' => $footerItems,
        'footer_separator' => '',
        'show_powered_by' => bms_show_powered_by(),
    ]);
}
