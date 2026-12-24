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
 * address is returned as it is, but for one of this site stored with http
 * before its address said https (bms_site_address_over_https()), and a path,
 * with or without the site's folder in front (as bms_url_path() returns it),
 * is joined to the site URL.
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
        return bms_site_address_over_https($pathOrUrl);
    }

    $basePath = bms_base_path();
    if ($basePath !== '' && ($pathOrUrl === $basePath || str_starts_with($pathOrUrl, $basePath . '/'))) {
        $pathOrUrl = substr($pathOrUrl, strlen($basePath));
    }
    return bms_site_url(ltrim($pathOrUrl, '/'));
}

/**
 * Whether $url is a full http or https address of this site: on the host of
 * the site's address, and at its port, or each at its own scheme's port.
 * Which of the two schemes it says is not compared. A site that moved to
 * HTTPS keeps the http addresses its posts and media were stored with, and
 * they are still its own. With $inFolder, the address must also be inside
 * the folder of a site installed in one. A site without a full address has
 * none.
 */
function bms_is_site_address(string $url, bool $inFolder = false): bool
{
    $address = parse_url(trim($url));
    $site = parse_url(bms_site_url());
    if (!is_array($address) || !is_array($site)) {
        return false;
    }
    $ports = ['http' => 80, 'https' => 443];
    $scheme = strtolower((string)($address['scheme'] ?? ''));
    $siteScheme = strtolower((string)($site['scheme'] ?? ''));
    $host = (string)($address['host'] ?? '');
    if (!isset($ports[$scheme], $ports[$siteScheme]) || $host === '' || strcasecmp($host, (string)($site['host'] ?? '')) !== 0) {
        return false;
    }
    $port = $address['port'] ?? $ports[$scheme];
    $sitePort = $site['port'] ?? $ports[$siteScheme];
    if ($port !== $sitePort && ($port !== $ports[$scheme] || $sitePort !== $ports[$siteScheme])) {
        return false;
    }
    return !$inFolder || str_starts_with(rawurldecode((string)($address['path'] ?? '/')), rtrim(rawurldecode((string)($site['path'] ?? '')), '/') . '/');
}

/**
 * $url as the site gives it out. Once the site's address says https, an
 * address of this site stored with http (bms_is_site_address()) is given
 * with https: a page opened over HTTPS plays only audio and video at https
 * addresses. Every other address is returned as it is.
 */
function bms_site_address_over_https(string $url): string
{
    if (preg_match('#^http://#i', $url) !== 1 || preg_match('#^https://#i', bms_site_origin_url()) !== 1 || !bms_is_site_address($url)) {
        return $url;
    }
    return preg_replace('~^http://([^/?#]*?)(?::80)?(?=[/?#]|$)~i', 'https://$1', $url) ?? $url;
}

/**
 * The setting that records where HTTPS works: the host of the site's
 * address, once the owner opened an Admin page there over HTTPS while the
 * address said http (bms_record_site_https_for_owner()). It names the host,
 * so it says nothing about another one the site moves to.
 */
const BMS_SITE_HTTPS_HOST_SETTING = 'site_https_host';

/** The host $address names, in lower case, when it is a full address with $scheme and no port, or ''. */
function bms_portless_address_host(string $address, string $scheme): string
{
    $parts = parse_url($address);
    if (!is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== $scheme || isset($parts['port'])) {
        return '';
    }
    return strtolower((string)($parts['host'] ?? ''));
}

/**
 * What an Admin page opened over HTTPS (bms_is_https()) can do about a
 * site's address that still says http:
 * - 'ready': the page is open at the address's own host, and neither names
 *   a port, so the address can say https (bms_use_https_site_address());
 * - 'port': the address, or the one the page is open at, names a port;
 * - 'host': the page is open at another host;
 * - '': nothing. The address doesn't say http, or the page isn't open over
 *   HTTPS.
 */
function bms_site_https_state(): string
{
    $address = (string)bms_setting_or_config('base_url');
    if (preg_match('#^http://[^/]#i', $address) !== 1 || !bms_is_https()) {
        return '';
    }
    $open = preg_match('/^(\[[0-9a-f:.]+\]|[^\s:\/?#@\[\]\\\\]+)(:\d*)?$/Di', trim((string)($_SERVER['HTTP_HOST'] ?? '')), $match) === 1 ? strtolower($match[1]) : '';
    $host = strtolower((string)(parse_url($address, PHP_URL_HOST) ?: ''));
    if ($open === '' || $host !== $open) {
        return 'host';
    }
    return isset($match[2]) || bms_portless_address_host($address, 'http') === '' ? 'port' : 'ready';
}

/**
 * What System Check and Admin → General say while bms_site_https_state() is
 * not '': that the site's address still says http, and what changes it.
 */
function bms_site_https_notice(): string
{
    $state = bms_site_https_state();
    if ($state === '') {
        return '';
    }
    $address = (string)bms_setting_or_config('base_url');
    $still = 'the site\'s address still says ' . $address . ', so canonical and share addresses, the feeds and the sitemap do too.';
    return match ($state) {
        'ready' => 'Admin is open over HTTPS, and ' . $still . ' Change it to https in Admin → Settings → General.',
        'port' => 'Admin is open over HTTPS at ' . trim((string)($_SERVER['HTTP_HOST'] ?? '')) . ', and ' . $still . ' The site changes its address to https only where neither the address nor the one Admin is open at names a port.',
        default => 'Admin is open over HTTPS at another host, and ' . $still . ' To change it to https, open Admin at https://' . (string)(parse_url($address, PHP_URL_HOST) ?: '') . '.',
    };
}

/**
 * Whether the site's address said http until the owner changed it to https
 * (bms_use_https_site_address()): the record the change leaves names its
 * host.
 */
function bms_site_address_was_http(): bool
{
    $host = bms_portless_address_host((string)bms_setting_or_config('base_url'), 'https');
    return $host !== '' && (string)bms_setting_or_config(BMS_SITE_HTTPS_HOST_SETTING) === $host;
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
