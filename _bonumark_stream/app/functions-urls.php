<?php

/**
 * Addresses: the site's folder and URL, and the addresses of its Stream,
 * posts, Pages, assets and Admin screens. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_base_path(): string
{
    $basePath = trim((string)bms_setting_or_config('base_path'));
    if ($basePath === '' || $basePath === '/') {
        // Before installation no base path is configured yet. Use the folder
        // the request runs from, so the installer, its redirects, and its
        // session cookie stay inside a subfolder install.
        return bms_is_installed() ? '' : bms_request_base_path();
    }
    return '/' . trim($basePath, '/');
}

/**
 * Whether the web server runs this install from the folder its base path
 * names. It runs it from another when the base path was changed by hand,
 * such as behind a proxy that changes the path, or when the page was opened
 * through a second folder name for the install, such as a symbolic link to
 * its folder. The editor's copies in the browser carry the path the server
 * gives its Admin page (bms_editor_autosave_key()), and the composer's and
 * Quick edit's the base path: where the two differ, the pages that load
 * assets/sign-out.js tell it so (data-every-copy), and the next sign-out
 * from this install in that browser, and each one while such a page stays
 * open, deletes every copy, as it did before copies carried a path.
 */
function bms_request_at_base_path(): bool
{
    return bms_request_base_path() === bms_base_path();
}

function bms_url_path(string $path = ''): string
{
    $base = bms_base_path();
    $path = str_replace('\\', '/', trim($path));
    if ($path === '' || $path === '/') {
        return $base !== '' ? $base . '/' : '/';
    }

    $fragment = '';
    $query = '';
    $pathOnly = $path;

    $fragmentPosition = strpos($pathOnly, '#');
    if ($fragmentPosition !== false) {
        $fragment = substr($pathOnly, $fragmentPosition);
        $pathOnly = substr($pathOnly, 0, $fragmentPosition);
    }

    $queryPosition = strpos($pathOnly, '?');
    if ($queryPosition !== false) {
        $query = substr($pathOnly, $queryPosition);
        $pathOnly = substr($pathOnly, 0, $queryPosition);
    }

    $hasTrailingSlash = str_ends_with($pathOnly, '/');
    $pathOnly = trim($pathOnly, '/');

    if ($pathOnly === '') {
        $url = $base !== '' ? $base . '/' : '/';
        return $url . $query . $fragment;
    }

    $url = ($base !== '' ? $base : '') . '/' . $pathOnly;
    if ($hasTrailingSlash) {
        $url .= '/';
    }

    return $url . $query . $fragment;
}

function bms_admin_url(string $path = ''): string
{
    return bms_url_path('admin' . ($path ? '/' . ltrim($path, '/') : ''));
}

/**
 * $returnTo as a path on this site, inside the site's folder, with its query
 * and without a fragment; $fallback (the site's home by default) for
 * anything else, such as another site's address.
 */
function bms_stream_safe_return_url(string $returnTo = '', ?string $fallback = null): string
{
    $fallback ??= bms_url_path();
    $returnTo = trim(str_replace('\\', '/', $returnTo));
    if ($returnTo === '') {
        return $fallback;
    }

    // Only an absolute path: no scheme, no host, and no control characters.
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $returnTo) === 1 || str_starts_with($returnTo, '//') || preg_match('/[\x00-\x1F\x7F]/', $returnTo) === 1) {
        return $fallback;
    }

    $base = bms_base_path();
    $path = parse_url($returnTo, PHP_URL_PATH);
    if (!is_string($path) || $path === '' || !str_starts_with($path, '/') || str_starts_with($path, '//')) {
        return $fallback;
    }

    if ($base !== '' && !str_starts_with($path, $base . '/') && $path !== $base) {
        return $fallback;
    }

    $query = parse_url($returnTo, PHP_URL_QUERY);
    return $path . (is_string($query) && $query !== '' ? '?' . $query : '');
}

function bms_asset_url(string $path): string
{
    $url = bms_url_path($path);
    $version = rawurlencode(bms_version());
    $url .= (str_contains($url, '?') ? '&' : '?') . 'v=' . $version;
    // Same-version development deployments must not reuse stale PWA/browser assets.
    static $fingerprints = [];
    if (preg_match('~^assets/[a-zA-Z0-9_./-]+\.(?:css|js)$~D', $path) === 1 && !str_contains($path, '..')) {
        if (!array_key_exists($path, $fingerprints)) {
            $file = bms_public_path($path);
            $fingerprints[$path] = is_file($file) ? substr((string)hash_file('sha256', $file), 0, 16) : '';
        }
        if ($fingerprints[$path] !== '') {
            $url .= '&h=' . $fingerprints[$path];
        }
    }
    return $url;
}

function bms_stream_home_url(): string
{
    return bms_url_path();
}

function bms_stream_composer_url(): string
{
    return bms_url_path('?compose=1#stream-composer');
}

function bms_stream_relative_directory(string $slug, string $category = ''): string
{
    return 'stream/' . bms_slugify($slug);
}

function bms_stream_url(string $slug, string $category = ''): string
{
    return bms_url_path(bms_stream_relative_directory($slug, $category) . '/');
}

function bms_stream_relative_directory_for_post(array $page): string
{
    return 'stream/' . bms_slugify((string)($page['slug'] ?? ''));
}

function bms_stream_url_for_post(array $page): string
{
    return bms_url_path(bms_stream_relative_directory_for_post($page) . '/');
}

function bms_page_relative_directory(string $slug): string
{
    return 'pages/' . bms_slugify($slug);
}

function bms_page_relative_directory_for_page(array $page): string
{
    return bms_page_relative_directory((string)($page['slug'] ?? ''));
}

function bms_page_url(string $slug): string
{
    return bms_url_path(bms_page_relative_directory($slug) . '/');
}

function bms_page_url_for_page(array $page): string
{
    return bms_page_url((string)($page['slug'] ?? ''));
}

/**
 * The configured site URL without the site's folder: https://example.com for
 * a site installed at https://example.com/blog.
 *
 * The installer stores the site URL with its folder as base_url
 * (https://example.com/blog) and the folder again as base_path (/blog).
 * bms_url_path() already starts with the folder, so absolute URLs join this
 * origin with it. A site URL configured without its folder is returned
 * unchanged, so both forms give the same absolute URLs.
 */
function bms_site_origin_url(): string
{
    $base = rtrim((string)bms_setting_or_config('base_url'), '/');
    $basePath = bms_base_path();
    if ($base === '' || $basePath === '') {
        return $base;
    }
    $path = parse_url($base, PHP_URL_PATH);
    if (is_string($path) && rtrim($path, '/') === $basePath && str_ends_with($base, $basePath)) {
        return substr($base, 0, -strlen($basePath));
    }
    return $base;
}

/**
 * The absolute URL of a path within the site, such as 'feed.xml' or
 * 'stream/a-post/'. The path is relative to the site, never to the domain:
 * pass 'feed.xml', not bms_url_path('feed.xml').
 */
function bms_site_url(string $path = ''): string
{
    $origin = bms_site_origin_url();
    $urlPath = bms_url_path($path);
    return $origin !== '' ? $origin . $urlPath : $urlPath;
}

/**
 * The absolute URL of an address the site already holds: a full http(s)
 * address is returned as it is, and a path, with or without the site's
 * folder in front (as bms_url_path() returns it), is joined to the site URL.
 * An empty address stays empty. Share tags, Profile links and the sitemap
 * use it. ActivityPub keeps its own join, to the site URL its serializers
 * are given (bms_activitypub_absolute_url()), which gives a local address in
 * a post the folder once in the same way (bms_activitypub_absolutize_html()).
 */
function bms_site_absolute_url(string $pathOrUrl): string
{
    $pathOrUrl = trim($pathOrUrl);
    if ($pathOrUrl === '') {
        return '';
    }
    if (preg_match('#^https?://#i', $pathOrUrl) === 1) {
        return $pathOrUrl;
    }

    $basePath = bms_base_path();
    if ($basePath !== '' && ($pathOrUrl === $basePath || str_starts_with($pathOrUrl, $basePath . '/'))) {
        $pathOrUrl = substr($pathOrUrl, strlen($basePath));
    }
    return bms_site_url(ltrim($pathOrUrl, '/'));
}

function bms_query_string(array $params): string
{
    $clean = [];
    foreach ($params as $key => $value) {
        if ($value === null || $value === '') {
            continue;
        }
        $clean[$key] = $value;
    }
    $query = http_build_query($clean);
    return $query !== '' ? '?' . $query : '';
}
