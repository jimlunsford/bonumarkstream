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

/** What an Admin page and the sign-in page add to the script tag of assets/sign-out.js, with a space before it, or ''. */
function bms_sign_out_script_attribute(): string
{
    if (bms_request_at_base_path()) {
        return '';
    }
    // Loaded from the folder Admin is open in, the script can't read the
    // site's own from its address.
    return bms_admin_opened_folder() === null ? ' data-every-copy' : ' data-every-copy="' . htmlspecialchars(bms_url_path(), ENT_QUOTES, 'UTF-8') . '"';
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
    if (bms_admin_opened_folder() !== null) {
        // From any Admin page to another, whatever folder both are in.
        return '../admin/' . ltrim($path, '/');
    }
    return bms_url_path('admin' . ($path ? '/' . ltrim($path, '/') : ''));
}

/**
 * The folder Admin is open in when the site's address names another, such as
 * '' for a site that moved from /blog to the root, or null when Admin is open
 * where the address says, and on every page outside Admin. Admin and its
 * sign-in then link to each other and to their styles and scripts by relative
 * addresses, so they work there until the owner changes the address in
 * Admin → General (bms_use_open_site_address()). Everything else goes on
 * using the stored address: pages, feeds, mail, exports and what a save
 * stores.
 *
 * A server or a proxy can also run the site from another folder than the one
 * visitors see, with the base path set by hand. The browser is then at the
 * stored folder, and nothing changes there. The address the server was asked
 * for says so, or the page the request came from (bms_admin_came_from()), now
 * or earlier in the session (bms_note_admin_folder()), or a cookie that the
 * browser sends only to the stored folder.
 */
function bms_admin_opened_folder(): ?string
{
    if (PHP_SAPI === 'cli' || !bms_is_installed()) {
        return null;
    }
    $open = bms_request_base_path();
    $stored = bms_base_path();
    $script = realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (rawurldecode($open) === rawurldecode($stored) || !is_string($script) || dirname($script) !== realpath(dirname(__DIR__, 2) . '/admin')) {
        return null;
    }
    if (bms_folder_of_path((string)parse_url((string)($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH), $open, $stored) !== $open) {
        return null;
    }
    $from = bms_admin_came_from($open, $stored);
    if ($from !== null) {
        return $from === $open ? $open : null;
    }
    if (($_SESSION['bms_admin_served_from'] ?? null) === $open) {
        return null;
    }
    // Neither cookie is sent to $open: the browser is at the stored folder.
    // The remembered device's has one name in every folder, so another site
    // at the address above can have left one: it has to name a device here.
    if (!bms_folder_holds($stored, $open)) {
        if (bms_cookie_text(bms_session_cookie_name($stored)) !== '') {
            return null;
        }
        static $namesDevice = null;
        if (bms_cookie_text(bms_remember_cookie_name($stored)) !== '') {
            require_once __DIR__ . '/auth-remember.php';
            // Asked once in a request, which can change or end the device.
            $namesDevice ??= bms_remember_cookie_names_device(bms_remember_cookie_name($stored));
        }
        if ($namesDevice === true) {
            return null;
        }
    }
    return $open;
}

/**
 * The one of the folders $open and $stored that the page this request came
 * from is in, by its Referer, or null when that doesn't say. A link or a form
 * on any page of the host can lead to Admin, so for a page the browser opens
 * only another Admin page counts. A script asks for the page it runs on, so
 * for its requests every page does. Browsers name the kind of request over
 * HTTPS only; without that, only a page asks for HTML.
 */
function bms_admin_came_from(string $open, string $stored): ?string
{
    $from = parse_url((string)($_SERVER['HTTP_REFERER'] ?? ''));
    if (!is_array($from) || !isset($from['host'], $from['path'])
        || strcasecmp($from['host'] . (isset($from['port']) ? ':' . $from['port'] : ''), trim((string)($_SERVER['HTTP_HOST'] ?? ''))) !== 0) {
        return null;
    }
    $folder = bms_folder_of_path($from['path'], $open, $stored);
    $mode = (string)($_SERVER['HTTP_SEC_FETCH_MODE'] ?? '');
    $opensPage = $mode !== '' ? $mode === 'navigate' : str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'text/html');
    if ($folder === null || ($opensPage && !bms_folder_holds(rawurldecode($folder) . '/admin', rawurldecode($from['path'])))) {
        return null;
    }
    return $folder;
}

/**
 * Keep in a signed-in session that its browser is at the stored folder while
 * the server runs Admin from another, as behind a proxy that changes the
 * path, once a form sent there says so (bms_admin_came_from()). An address
 * typed later names no page it came from. Called for a form whose token was
 * right: only this site's own pages have one.
 */
function bms_note_admin_folder(): void
{
    $open = bms_request_base_path();
    $stored = bms_base_path();
    if (session_status() !== PHP_SESSION_ACTIVE || rawurldecode($open) === rawurldecode($stored)) {
        return;
    }
    $from = bms_admin_came_from($open, $stored);
    if ($from === $stored) {
        $_SESSION['bms_admin_served_from'] = $open;
    } elseif ($from !== null) {
        unset($_SESSION['bms_admin_served_from']);
    }
}

/**
 * Which of the folders $first and $second the address path $path is in, or
 * null for neither. Where one is inside the other, it is the inner one.
 */
function bms_folder_of_path(string $path, string $first, string $second): ?string
{
    $path = rawurldecode((string)preg_replace('#/{2,}#', '/', $path));
    $inner = strlen(rawurldecode($first)) >= strlen(rawurldecode($second)) ? $first : $second;
    foreach ([$inner, $inner === $first ? $second : $first] as $folder) {
        if (bms_folder_holds(rawurldecode($folder), $path)) {
            return $folder;
        }
    }
    return null;
}

/** Whether the folder $inner is $folder or inside it, as a cookie's path counts it. */
function bms_folder_holds(string $folder, string $inner): bool
{
    return str_starts_with(rtrim($inner, '/') . '/', rtrim($folder, '/') . '/');
}

/**
 * The folder this site's session and remembered-device cookies are for: the
 * site's own, or the one Admin is open in where a browser there would not
 * send a cookie for the site's (bms_admin_opened_folder()).
 */
function bms_cookie_folder(): string
{
    $stored = bms_base_path();
    $open = bms_admin_opened_folder();
    return $open === null || bms_folder_holds($stored, $open) ? $stored : $open;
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

    // As Admin's own pages name each other where it is open in another folder.
    // Where the browser turns out to be at the site's own, as behind a proxy
    // that changes the path, it is the same page there.
    if (preg_match('~^\.\./admin/((?:[a-z0-9-]+\.php)?(?:\?[^\x00-\x20#\x7F]*)?)$~D', $returnTo, $match) === 1) {
        return bms_admin_opened_folder() !== null ? $returnTo : bms_admin_url($match[1]);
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

/**
 * The web address $url written in ASCII, as a browser sends it: a host with
 * other letters in its punycode form, where PHP can write it, and every other
 * letter outside ASCII percent-encoded. An address that is ASCII already is
 * returned as it is.
 */
function bms_web_address_in_ascii(string $url): string
{
    if (preg_match('/[^\x00-\x7F]/', $url) !== 1 || preg_match('~^(https?://)([^/?#]*)(.*)$~is', $url, $parts) !== 1) {
        return $url;
    }
    [, $scheme, $authority, $rest] = $parts;
    $encode = static fn(string $part): string => (string)preg_replace_callback('/[^\x00-\x7F]+/', static fn(array $match): string => rawurlencode($match[0]), $part);
    $at = strrpos($authority, '@');
    $user = $at === false ? '' : substr($authority, 0, $at + 1);
    $host = $at === false ? $authority : substr($authority, $at + 1);
    $port = preg_match('/:\d*$/D', $host, $match) === 1 ? $match[0] : '';
    $host = substr($host, 0, strlen($host) - strlen($port));
    if (preg_match('/[^\x00-\x7F]/', $host) === 1 && function_exists('idn_to_ascii')) {
        $ascii = idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46);
        $host = is_string($ascii) && $ascii !== '' ? $ascii : $host;
    }
    return $scheme . $encode($user) . $host . $port . $encode($rest);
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

/**
 * The address of a style or script that an Admin page or the sign-in page
 * loads for itself: bms_asset_url(), or a relative one where Admin is open in
 * another folder than the site's address names (bms_admin_opened_folder()).
 */
function bms_admin_asset_url(string $path): string
{
    $url = bms_asset_url($path);
    return bms_admin_opened_folder() !== null ? '../' . substr($url, strlen(bms_url_path())) : $url;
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
    [$open, $port] = bms_request_host();
    $host = strtolower((string)(parse_url($address, PHP_URL_HOST) ?: ''));
    if ($open === '' || $host !== $open) {
        return 'host';
    }
    return $port !== null || bms_portless_address_host($address, 'http') === '' ? 'port' : 'ready';
}

/**
 * The host this request names, in lower case, and the port after it, or ''
 * where it names no port of its own and null where it names none. The host
 * is '' when there is none, or when it isn't written as one.
 *
 * @return array{0:string,1:?string}
 */
function bms_request_host(): array
{
    if (preg_match('/^(\[[0-9a-f:.]+\]|[^\s:\/?#@\[\]\\\\]+)(?::(\d*))?$/Di', trim((string)($_SERVER['HTTP_HOST'] ?? '')), $match) !== 1) {
        return ['', null];
    }
    return [strtolower($match[1]), $match[2] ?? null];
}

/**
 * The address Admin is open at when the site's address names another host or
 * folder, as after the site moved, or null. 'stored' is the site's address,
 * 'open' the one Admin is open at, and 'folder' the folder in that one. At
 * the same host the address stays https where it is: the web server may not
 * say so to PHP.
 *
 * It only compares: the site takes the new address when the owner changes it
 * (bms_use_open_site_address()).
 *
 * @return array{stored:string,open:string,folder:string}|null
 */
function bms_site_move(): ?array
{
    if (PHP_SAPI === 'cli' || !bms_is_installed()) {
        return null;
    }
    [$host, $port] = bms_request_host();
    if ($host === '') {
        return null;
    }
    $stored = rtrim(bms_site_url(), '/');
    $address = parse_url($stored);
    $address = is_array($address) && isset($address['host']) ? $address : [];
    // A scheme's own port is none, also where a proxy names it.
    $portOf = static fn(string $written): string => in_array($written, ['', '80', '443'], true) ? '' : $written;
    $port = $portOf((string)$port);
    $sameName = $address !== [] && strcasecmp($address['host'], $host) === 0;
    $samePlace = $address === [] || ($sameName && ($portOf((string)($address['port'] ?? '')) === $port || bms_site_https_state() === 'port'));
    $folder = bms_admin_opened_folder();
    if ($samePlace && $folder === null) {
        return null;
    }
    $folder ??= bms_base_path();
    $https = bms_is_https() || ($sameName && strtolower((string)($address['scheme'] ?? '')) === 'https');
    return [
        'stored' => $stored,
        'open' => ($https ? 'https' : 'http') . '://' . $host . ($port !== '' ? ':' . $port : '') . $folder,
        'folder' => $folder,
    ];
}

/** What System Check says while Admin is open at another address than the site's (bms_site_move()), or ''. */
function bms_site_move_notice(): string
{
    $move = bms_site_move();
    if ($move === null) {
        return '';
    }
    return 'Admin is open at ' . $move['open'] . ', and the site\'s address is ' . ($move['stored'] !== '' ? $move['stored'] : 'not set')
        . '. Links, the feeds, the sitemap and the links in the site\'s mail use the site\'s address. If the site moved here, change it in Admin → Settings → General.';
}

/**
 * What System Check and Admin → General say while bms_site_https_state() is
 * not '': that the site's address still says http, and what changes it. A
 * site that moved gets the notice about its whole address instead
 * (bms_site_move()).
 */
function bms_site_https_notice(): string
{
    $state = bms_site_https_state();
    if ($state === '' || bms_site_move() !== null) {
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
