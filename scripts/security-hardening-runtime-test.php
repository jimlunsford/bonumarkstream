<?php
/**
 * Security hardening HTTP regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions, mail captures, and the loopback HTTP server
 * are temporary.
 *
 * Covers, through real HTTP requests: the minimal unauthenticated API status,
 * theme ZIP SVG refusal and visible validation errors, the config-only
 * Sendmail path with working message delivery, absolute verification links,
 * and Markdown output in a rendered post and Profile.
 *
 * Also checks: a theme whose stylesheet names an address outside the theme,
 * refused, and not loaded where it is installed already, with the reason in
 * Themes and System Check; Install Theme where _bonumark_stream/themes is not writable
 * by PHP (it says themes are deployed by hand there, its controls are
 * disabled, and a theme ZIP posted anyway installs nothing; skipped when the
 * test runs with permission to write to any folder); the private layout
 * files of a theme ZIP (only the declared ones are installed, and a layout
 * that does not pass validation refuses the theme with the reason); the
 * public Profile lookups and the sitemap without the account email, the
 * sitemap date of a Profile from its own last change, and the sitemap
 * stylesheet's Profile type; and the legacy templates a theme without
 * layouts gets: Home's notices, pinned posts and feed in that order in one
 * Stream posts section, the Stream card's inner and main wrappers, the
 * Profile hero section, and the same Profile head metadata as under the
 * bundled theme.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_security_runtime_zip(array $files): string
{
    $path = bts_temp_file('security-zip', '.zip');
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build a test ZIP.');
    }
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    @unlink($path);
    return $bytes;
}

function bms_security_runtime_theme_manifest(string $slug, string $screenshot, array $images, array $css): string
{
    return (string)json_encode([
        'name' => 'Runtime Fixture ' . $slug, 'slug' => $slug, 'version' => '1.0.0', 'author' => 'Bonumark test',
        'description' => 'Disposable theme for the security runtime test.', 'screenshot' => $screenshot,
        'assets' => ['css' => $css, 'images' => $images, 'fonts' => []],
    ], JSON_UNESCAPED_SLASHES);
}

/** Attribute names on every element of an HTML document fragment. */
function bms_security_runtime_attribute_names(string $html): array
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $names = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && $element->hasAttributes()) {
            foreach ($element->attributes as $attribute) {
                $names[strtolower($attribute->name)] = true;
            }
        }
    }
    return array_keys($names);
}

function bms_security_runtime_capture(string $path): string
{
    clearstatcache(true, $path);
    return is_file($path) ? (string)file_get_contents($path) : '';
}

/** A page as a document for XPath. */
function bms_security_runtime_xpath(string $html): DOMXPath
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/** An XPath test for an element with the class $class. */
function bms_security_runtime_class(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}

/** A node's text, with white space collapsed; '' for no node. */
function bms_security_runtime_text(?DOMNode $node): string
{
    return $node === null ? '' : trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
}

/** The messages of an Admin page's notices of $type (success, warning, error). @return list<string> */
function bms_security_runtime_notices(string $html, string $type): array
{
    $xpath = bms_security_runtime_xpath($html);
    $messages = [];
    foreach ($xpath->query('//div[' . bms_security_runtime_class('flash') . '][' . bms_security_runtime_class($type) . ']//div[' . bms_security_runtime_class('notice-copy') . ']/p') ?: [] as $message) {
        $messages[] = bms_security_runtime_text($message);
    }
    return $messages;
}

/** The content of the head tag <meta $attribute="$name">; null when the head has none. */
function bms_security_runtime_meta(DOMXPath $xpath, string $attribute, string $name): ?string
{
    $tag = $xpath->query('//head/meta[@' . $attribute . '="' . $name . '"]')->item(0);
    return $tag instanceof DOMElement ? $tag->getAttribute('content') : null;
}

/** A PNG image of $width × $height. */
function bms_security_runtime_png(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int)imagecolorallocate($image, 30, 40, 60));
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 3), intdiv($height, 2), (int)imagecolorallocate($image, 200, 180, 120));
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

/** The files named $name under $directory, at any depth. @return list<string> */
function bms_security_runtime_find(string $directory, string $name): array
{
    if (!is_dir($directory)) {
        return [];
    }
    $found = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getFilename() === $name) {
            $found[] = $file->getPathname();
        }
    }
    return $found;
}

// Two fake Sendmail programs: the one config.php names, and one an Admin
// form submission might try to select. Each records its arguments and the
// message it reads from standard input.
$mail = bts_temp_dir('mail');
$configSendmail = $mail . '/config-sendmail';
$adminSendmail = $mail . '/admin-sendmail';
foreach ([$configSendmail => 'config', $adminSendmail => 'admin'] as $program => $label) {
    file_put_contents($program, "#!/bin/sh\nn=\$(date +%s%N)\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($mail . '/' . $label) . "-\$n.argv\ncat > " . escapeshellarg($mail . '/' . $label) . "-\$n.eml\nexit 0\n");
    chmod($program, 0700);
}

// OPcache off: the test rewrites config.php and needs each request to read it.
$site = bts_site_start([
    'config' => ['site_name' => 'Security Fixture', 'mail_sendmail_path' => $configSendmail],
    'php_ini' => ['opcache.enable=0', 'upload_max_filesize=8M', 'post_max_size=9M'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
// The configuration as written, rewritten below with other security salts.
$config = require $root . '/_bonumark_stream/config.php';
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$setting = static function (string $key) use ($pdo, $prefix): ?string {
    $statement = $pdo->prepare("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key=?");
    $statement->execute([$key]);
    $value = $statement->fetchColumn();
    return $value === false ? null : (string)$value;
};
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$owner = bts_login($site);

// #54: the unauthenticated status payload carries no version or config.
$guest = [];
$status = bts_request($site, '/api/v1/status.php', $guest);
$statusJson = json_decode($status['body'], true);
bts_check($status['status'] === 200 && is_array($statusJson) && array_keys($statusJson) === ['ok', 'api', 'authenticated'], 'Unauthenticated API status returns only ok, api, and authenticated');
bts_check(!str_contains($status['body'], bms_version()) && !str_contains($status['body'], 'remote_posting_enabled'), 'Unauthenticated API status discloses no version or API setting');

$remote = bts_request($site, '/admin/remote-posting.php', $owner);
$csrf = bts_token($remote['body']);
bts_request($site, '/admin/remote-posting.php', $owner, ['csrf_token' => $csrf, 'action' => 'save_settings', 'remote_posting_enabled' => 1, 'remote_posting_rate_limit_per_minute' => 60, 'current_password' => BTS_OWNER_PASSWORD]);
$created = bts_request($site, '/admin/remote-posting.php', $owner, ['csrf_token' => $csrf, 'action' => 'create_token', 'token_name' => 'Security fixture', 'scopes' => ['status:read'], 'expires_date' => '2099-01-01', 'current_password' => BTS_OWNER_PASSWORD]);
preg_match('/<textarea[^>]*id="new_api_token"[^>]*>([^<]+)<\/textarea>/', $created['body'], $tokenMatch);
$apiToken = html_entity_decode($tokenMatch[1] ?? '', ENT_QUOTES, 'UTF-8');
$authenticated = bts_request($site, '/api/v1/status.php', $guest, null, ['headers' => ['Authorization: Bearer ' . $apiToken]]);
$authenticatedJson = json_decode($authenticated['body'], true);
bts_check($apiToken !== '' && $authenticated['status'] === 200 && ($authenticatedJson['version'] ?? '') === bms_version() && ($authenticatedJson['authenticated'] ?? false) === true, 'Authenticated API status still reports the version and settings');
$anonymousAgain = json_decode(bts_request($site, '/api/v1/status.php', $guest)['body'], true);
bts_check(is_array($anonymousAgain) && !array_key_exists('version', $anonymousAgain), 'Unauthenticated API status stays minimal while the API is enabled');

// H1 and #56: theme ZIP refusals reach the owner with the real reason.
$installPage = bts_request($site, '/admin/theme-install.php', $owner);
$csrf = bts_token($installPage['body']);
$svgZip = bms_security_runtime_zip([
    'svg-runtime/theme.json' => bms_security_runtime_theme_manifest('svg-runtime', 'assets/images/evil.svg', ['assets/images/evil.svg'], ['assets/css/theme.css']),
    'svg-runtime/assets/css/theme.css' => "body { color: #000; }\n",
    'svg-runtime/assets/images/evil.svg' => '<svg xmlns="http://www.w3.org/2000/svg"><script>document.title="x"</script></svg>',
]);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => $csrf, 'activate_theme' => '1'], ['files' => ['theme_zip' => ['svg-runtime.zip', 'application/zip', $svgZip]]]);
$after = bts_request($site, '/admin/theme-install.php', $owner);
bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme-install.php') && str_contains($after['body'], 'SVG images are not allowed in themes'), 'Admin theme upload refuses an SVG theme with a clear message');
bts_check(!is_dir($root . '/_bonumark_stream/themes/svg-runtime') && !is_dir($root . '/assets/themes/svg-runtime') && $setting('active_public_theme') !== 'svg-runtime', 'Refused SVG theme is neither installed nor activated');

$missingAssetZip = bms_security_runtime_zip([
    'missing-asset/theme.json' => bms_security_runtime_theme_manifest('missing-asset', '', [], ['assets/css/theme.css', 'assets/css/missing.css']),
    'missing-asset/assets/css/theme.css' => "body { color: #000; }\n",
]);
$csrf = bts_token($after['body']);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => $csrf], ['files' => ['theme_zip' => ['missing-asset.zip', 'application/zip', $missingAssetZip]]]);
$after = bts_request($site, '/admin/theme-install.php', $owner);
bts_check(str_contains($after['body'], 'Theme package is missing a declared asset: assets/css/missing.css'), 'A post-extraction validation error reaches the owner instead of a generic failure');
bts_check(!str_contains(bms_security_runtime_capture($root . '/http.log'), 'Invalid or uninitialized Zip object'), 'The theme installer closes its ZIP exactly once');

$validZip = bms_security_runtime_zip([
    'png-runtime/theme.json' => bms_security_runtime_theme_manifest('png-runtime', 'assets/images/screenshot.png', ['assets/images/screenshot.png'], ['assets/css/theme.css']),
    'png-runtime/assets/css/theme.css' => "body { color: #000; }\n",
    'png-runtime/assets/images/screenshot.png' => (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII='),
]);
$csrf = bts_token($after['body']);
$upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => $csrf], ['files' => ['theme_zip' => ['png-runtime.zip', 'application/zip', $validZip]]]);
bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme.php') && is_file($root . '/assets/themes/png-runtime/assets/images/screenshot.png'), 'A PNG theme still installs through Admin');

// A theme whose stylesheet names an address outside the theme is refused with
// the file and the address, and one that is installed already isn't loaded.
bts_section('A theme that loads from outside itself', static function () use ($site, $root, &$owner, $setting): void {
    $text = static fn(string $html): string => trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    $zip = static fn(string $css): string => bms_security_runtime_zip([
        'font-runtime/theme.json' => bms_security_runtime_theme_manifest('font-runtime', '', [], ['assets/css/theme.css']),
        'font-runtime/assets/css/theme.css' => $css,
    ]);
    $install = static function (string $css) use ($site, &$owner, $zip): array {
        $form = ['csrf_token' => bts_token(bts_request($site, '/admin/theme-install.php', $owner)['body']), 'activate_theme' => '1', 'replace_existing' => '1'];
        $upload = bts_request($site, '/admin/theme-install.php', $owner, $form, ['files' => ['theme_zip' => ['font-runtime.zip', 'application/zip', $zip($css)]]]);
        return [$upload, bts_request($site, $upload['location'] === '' ? '/admin/theme-install.php' : (string)parse_url($upload['location'], PHP_URL_PATH), $owner)['body']];
    };
    $public = static function () use ($site): string {
        $visitor = [];
        return bts_request($site, '/', $visitor)['body'];
    };
    $row = static function () use ($site, &$owner, $text): string {
        $page = $text(bts_request($site, '/admin/system-check.php', $owner)['body']);
        $at = strpos($page, 'Public theme');
        return $at === false ? '' : substr($page, $at, 700);
    };
    $was = $setting('active_public_theme');
    $outside = "@import url('https://fonts.example/paper.css');\nbody { color: #000; }\n";
    [$upload, $after] = $install($outside);
    $said = 'assets/css/theme.css names an address outside the theme: https://fonts.example/paper.css.';
    bts_check($upload['status'] === 302 && str_contains($text($after), $said), 'Install Theme refuses it and names the stylesheet and the address');
    bts_check(!is_dir($root . '/_bonumark_stream/themes/font-runtime') && !is_dir($root . '/assets/themes/font-runtime') && $setting('active_public_theme') === $was, 'It is neither installed nor activated');
    $right = "@import 'paper.css';\nbody { color: #000; background: url(data:image/gif;base64,R0lGODlhAQABAAAAACw=); }\n";
    $install($right);
    bts_check($setting('active_public_theme') === 'font-runtime' && str_contains($public(), 'assets/themes/font-runtime/assets/css/theme.css') && str_contains($row(), 'is active, and Theme Health finds nothing wrong with it.'), 'Without the address it is installed and in use, and System Check says so');

    // As one installed before this rule, or by hand.
    file_put_contents($root . '/assets/themes/font-runtime/assets/css/theme.css', $outside);
    $page = $public();
    bts_check(!str_contains($page, 'assets/themes/font-runtime/') && str_contains($page, 'assets/themes/default/assets/css/theme.css'), 'Once its stylesheet names the address, the site shows Midnight Ledger');
    $themes = $text(bts_request($site, '/admin/theme.php', $owner)['body']);
    bts_check(str_contains($themes, 'is chosen, but the site can\'t use it.') && str_contains($themes, $said), 'Themes says that the chosen theme isn\'t used, and why');
    bts_check(str_contains($row(), 'is chosen, but the site can\'t use it and shows Midnight Ledger instead.') && str_contains($row(), $said), 'So does System Check (' . substr($row(), 0, 160) . ')');
    // An update puts it right, and it is in use again.
    $install($right);
    bts_check(str_contains($public(), 'assets/themes/font-runtime/assets/css/theme.css') && !str_contains($text(bts_request($site, '/admin/theme.php', $owner)['body']), 'is chosen, but the site can\'t use it.'), 'An update without the address is in use again');
    // A stylesheet theme.json doesn't declare can be imported.
    file_put_contents($root . '/assets/themes/font-runtime/assets/css/paper.css', 'a { background: url(//a.example/x) }');
    bts_check(!str_contains($public(), 'assets/themes/font-runtime/') && str_contains($text(bts_request($site, '/admin/theme.php', $owner)['body']), 'assets/css/paper.css names an address outside the theme: //a.example/x.'), 'So does an address in a stylesheet beside it that theme.json doesn\'t declare count');
    bts_run($site, "bms_set_setting('active_public_theme', " . var_export((string)($was ?? 'default'), true) . ');');
    bts_remove_tree($root . '/assets/themes/font-runtime');
    bts_remove_tree($root . '/_bonumark_stream/themes/font-runtime');
});

// Install Theme follows the hosting capability: where PHP cannot write
// _bonumark_stream/themes, it says theme ZIPs are deployed by hand there,
// disables its controls, and a theme ZIP posted anyway installs nothing.
bts_section('Install Theme where _bonumark_stream/themes is not writable', static function () use ($site, $root, &$owner, $setting): void {
    $themes = $root . '/_bonumark_stream/themes';
    $mode = fileperms($themes) & 0777;
    $active = $setting('active_public_theme');
    chmod($themes, 0555);
    clearstatcache(true, $themes);
    $unwritable = !is_writable($themes);
    $controls = ['//input[@id="theme_zip"]', '//input[@id="replace_existing"]', '//input[@id="activate_theme"]', '//form[.//input[@id="theme_zip"]]//button[@type="submit"]'];
    try {
        if ($unwritable) {
            $page = bts_request($site, '/admin/theme-install.php', $owner);
            $xpath = bms_security_runtime_xpath($page['body']);
            $notice = $xpath->query('//section[h2[normalize-space()="Theme ZIP installation requires manual deployment here."]]')->item(0);
            bts_check($page['status'] === 200 && str_contains(bms_security_runtime_text($notice), 'Admin theme ZIP installation is unavailable. _bonumark_stream/themes is not writable by PHP.'), 'Install Theme says theme ZIPs need manual deployment here, naming the folder PHP cannot write');
            $disabled = array_map(static function (string $query) use ($xpath): bool {
                $control = $xpath->query($query)->item(0);
                return $control instanceof DOMElement && $control->hasAttribute('disabled');
            }, $controls);
            bts_check_same($disabled, [true, true, true, true], 'Whether the theme ZIP input, Update existing theme, Activate after install and Install Theme are disabled');
            $zip = bms_security_runtime_zip([
                'blocked-runtime/theme.json' => bms_security_runtime_theme_manifest('blocked-runtime', '', [], ['assets/css/theme.css']),
                'blocked-runtime/assets/css/theme.css' => "body { color: #000; }\n",
            ]);
            $posted = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => bts_token($page['body']), 'activate_theme' => '1'], ['files' => ['theme_zip' => ['blocked-runtime.zip', 'application/zip', $zip]]]);
            $warnings = bms_security_runtime_notices(bts_request($site, '/admin/theme-install.php', $owner)['body'], 'warning');
            bts_check($posted['status'] === 302 && str_contains($posted['location'], 'theme-install.php') && count($warnings) === 1 && str_contains($warnings[0], '_bonumark_stream/themes is not writable by PHP.'), 'A theme ZIP posted anyway returns to Install Theme with the reason');
            clearstatcache();
            bts_check(!is_dir($themes . '/blocked-runtime') && !is_dir($root . '/assets/themes/blocked-runtime') && $setting('active_public_theme') === $active, 'A theme ZIP posted anyway is neither installed nor activated');
        }
    } finally {
        chmod($themes, $mode);
        clearstatcache(true, $themes);
    }
    if (!$unwritable) {
        bts_skip('Install Theme where _bonumark_stream/themes is not writable', 'The test runs with permission to write to any folder, so the themes folder cannot be made unwritable.');
        return;
    }
    $page = bts_request($site, '/admin/theme-install.php', $owner);
    $xpath = bms_security_runtime_xpath($page['body']);
    $enabled = array_map(static function (string $query) use ($xpath): bool {
        $control = $xpath->query($query)->item(0);
        return $control instanceof DOMElement && !$control->hasAttribute('disabled');
    }, $controls);
    bts_check(!str_contains($page['body'], 'Theme ZIP installation requires manual deployment here.') && $enabled === [true, true, true, true], 'Once PHP can write the folder again, Install Theme offers its controls');
});

// A theme ZIP may carry private JSON layouts: the installer validates them
// and installs only the layout files theme.json declares, and refuses a
// theme whose layout does not pass validation, with the reason.
bts_section('Theme layouts installed through Admin', static function () use ($site, $root, &$owner): void {
    $layout = static fn(array $components): string => (string)json_encode(['surface' => 'home', 'root' => ['type' => 'group', 'name' => 'fixture-home', 'children' => array_map(static fn(string $name): array => ['type' => 'component', 'name' => $name], $components)]], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    $package = static function (string $slug, string $home) use ($layout): string {
        $manifest = (array)json_decode(bms_security_runtime_theme_manifest($slug, '', [], ['assets/css/theme.css']), true);
        $manifest['layout_schema'] = 1;
        $manifest['layouts'] = ['home' => 'layouts/home.json'];
        return bms_security_runtime_zip([
            $slug . '/theme.json' => (string)json_encode($manifest, JSON_UNESCAPED_SLASHES),
            $slug . '/assets/css/theme.css' => "body { color: #000; }\n",
            $slug . '/layouts/home.json' => $home,
            // A layout theme.json does not declare.
            $slug . '/layouts/extra.json' => $layout(['home.feed', 'home.notices', 'home.composer', 'home.pinned-posts', 'home.pagination']),
        ]);
    };
    $home = $layout(['home.notices', 'home.composer', 'home.pinned-posts', 'home.feed', 'home.pagination']);
    $page = bts_request($site, '/admin/theme-install.php', $owner);
    $upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => bts_token($page['body'])], ['files' => ['theme_zip' => ['layout-runtime.zip', 'application/zip', $package('layout-runtime', $home)]]]);
    $private = $root . '/_bonumark_stream/themes/layout-runtime';
    $public = $root . '/assets/themes/layout-runtime';
    clearstatcache();
    bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme.php') && is_file($private . '/theme.json') && bms_security_runtime_capture($private . '/layouts/home.json') === $home, 'A theme\'s declared layout is installed with its private files, as uploaded');
    bts_check(!file_exists($private . '/layouts/extra.json') && bms_security_runtime_find($private, 'extra.json') === [] && bms_security_runtime_find($public, 'extra.json') === [] && !file_exists($public . '/layouts'), 'A layout file theme.json does not declare is not installed, privately or publicly');

    // The same theme with a Home layout that lacks the feed.
    $page = bts_request($site, '/admin/theme-install.php', $owner);
    $upload = bts_request($site, '/admin/theme-install.php', $owner, ['csrf_token' => bts_token($page['body'])], ['files' => ['theme_zip' => ['layout-broken.zip', 'application/zip', $package('layout-broken', $layout(['home.notices', 'home.composer', 'home.pinned-posts', 'home.pagination']))]]]);
    $errors = bms_security_runtime_notices(bts_request($site, '/admin/theme-install.php', $owner)['body'], 'error');
    bts_check($upload['status'] === 302 && str_contains($upload['location'], 'theme-install.php') && $errors === ['Theme install failed. Theme layout did not pass validation: layouts/home.json: Layout is missing required component: home.feed.'], 'A theme whose layout does not pass validation is refused with the reason');
    clearstatcache();
    bts_check(!file_exists($root . '/_bonumark_stream/themes/layout-broken') && !file_exists($root . '/assets/themes/layout-broken'), 'The refused theme is not installed');
});

// L2: Admin cannot choose the Sendmail program; the config.php program
// receives the complete message.
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$csrf = bts_token($mailPage['body']);
bts_check(!str_contains($mailPage['body'], 'name="mail_sendmail_path"') && str_contains($mailPage['body'], htmlspecialchars($configSendmail, ENT_QUOTES, 'UTF-8')), 'Admin Mail shows the config.php Sendmail path read-only');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => $csrf, 'mail_action' => 'save', 'mail_transport' => 'sendmail', 'mail_from_name' => 'Security Fixture', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => '', 'mail_smtp_host' => '', 'mail_smtp_port' => 587, 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => '', 'mail_smtp_password' => '', 'mail_sendmail_path' => $adminSendmail, 'current_password' => BTS_OWNER_PASSWORD]);
bts_check($setting('mail_transport') === 'sendmail' && $setting('mail_sendmail_path') !== $adminSendmail, 'A submitted Sendmail path is not stored');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => $csrf, 'mail_action' => 'test', 'test_recipient' => 'recipient@example.test']);
$configMessages = glob($mail . '/config-*.eml') ?: [];
$adminRuns = glob($mail . '/admin-*.argv') ?: [];
$testMessage = $configMessages ? bms_security_runtime_capture((string)end($configMessages)) : '';
bts_check($adminRuns === [], 'The Admin-submitted Sendmail program never runs');
bts_check(str_contains($testMessage, 'Subject: Bonumark Stream Test Email') && str_contains($testMessage, 'Bonumark Stream can send mail'), 'The config.php Sendmail program receives the complete test message');

// Migration 0029 deletes a path an earlier version stored in settings.
// Should one remain, it is neither shown nor used.
$insertSetting->execute(['mail_sendmail_path', $adminSendmail]);
$mailPage = bts_request($site, '/admin/mail.php', $owner);
bts_check(!str_contains($mailPage['body'], 'An earlier version saved') && !str_contains($mailPage['body'], htmlspecialchars($adminSendmail, ENT_QUOTES, 'UTF-8')), 'Admin Mail shows no notice for a stored Sendmail path');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => bts_token($mailPage['body']), 'mail_action' => 'test', 'test_recipient' => 'recipient@example.test']);
bts_check((glob($mail . '/admin-*.argv') ?: []) === [], 'A legacy stored Sendmail path never runs');

// #49: the SMTP password is stored encrypted with a key derived from the
// security salt in config.php, and no export includes it. A password an
// earlier version stored without encryption keeps working and is
// encrypted when Mail reads it.
$legacySecret = 'legacy-smtp-' . bin2hex(random_bytes(8));
$insertSetting->execute(['mail_smtp_password', $legacySecret]);
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$stored = (string)$setting('mail_smtp_password');
bts_check(str_starts_with($stored, 'bms-enc:v1:') && !str_contains($stored, $legacySecret), 'A plaintext SMTP password from an earlier version is encrypted when Admin Mail reads it');
bts_check(str_contains($mailPage['body'], 'A password is stored encrypted'), 'Admin Mail reports the SMTP password as stored encrypted');
require_once $root . '/_bonumark_stream/app/mail.php';
bts_check(function_exists('bms_mail_decrypt_secret') && bms_mail_decrypt_secret($stored) === $legacySecret, 'The encrypted legacy password decrypts to the original for the SMTP transport');
$freshSecret = 'fresh-smtp-' . bin2hex(random_bytes(8));
$mailForm = ['csrf_token' => bts_token($mailPage['body']), 'mail_action' => 'save', 'mail_transport' => 'sendmail', 'mail_from_name' => 'Security Fixture', 'mail_from_email' => 'sender@example.test', 'mail_reply_to' => '', 'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => 587, 'mail_smtp_encryption' => 'tls', 'mail_smtp_username' => 'fixture', 'current_password' => BTS_OWNER_PASSWORD];
bts_request($site, '/admin/mail.php', $owner, $mailForm + ['mail_smtp_password' => $freshSecret]);
$stored = (string)$setting('mail_smtp_password');
bts_check(str_starts_with($stored, 'bms-enc:v1:') && !str_contains($stored, $freshSecret) && bms_mail_decrypt_secret($stored) === $freshSecret, 'Saving a new SMTP password in Admin Mail stores it encrypted');
$exportPage = bts_request($site, '/admin/export.php', $owner);
foreach (['database', 'full'] as $kind) {
    $export = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($exportPage['body']), 'export_kind' => $kind]);
    $zipFile = $root . '/export-' . $kind . '.zip';
    file_put_contents($zipFile, $export['body']);
    $archive = new ZipArchive();
    $contents = '';
    if ($archive->open($zipFile) === true) {
        for ($index = 0; $index < $archive->numFiles; $index++) {
            $contents .= (string)$archive->getFromIndex($index);
        }
        $archive->close();
    }
    unlink($zipFile);
    bts_check($contents !== '' && str_contains($contents, 'mail_smtp_host') && !str_contains($contents, "'mail_smtp_password'") && !str_contains($contents, $freshSecret) && !str_contains($contents, substr($stored, 11, 40)), ucfirst($kind) . ' export never includes the SMTP password, encrypted or plain');
}
// A password encrypted with another security salt cannot be read. Admin
// Mail and System Check say so; nothing is sent with a wrong password.
$configPath = $root . '/_bonumark_stream/config.php';
file_put_contents($configPath, "<?php\nreturn " . var_export(['security_salt' => bin2hex(random_bytes(24))] + $config, true) . ";\n");
// A session carries a fingerprint made with the salt, so the owner signs in
// again after each change of the salt.
$owner = bts_login($site);
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$checkPage = bts_request($site, '/admin/system-check.php', $owner);
bts_check(str_contains($mailPage['body'], 'Enter the SMTP password again.') && str_contains($checkPage['body'], 'SMTP password storage') && str_contains($checkPage['body'], 'cannot be decrypted'), 'A password encrypted with another security salt is reported in Admin Mail and System Check');
// Without a usable salt the password is not stored at all.
file_put_contents($configPath, "<?php\nreturn " . var_export(['security_salt' => 'too-short-salt'] + $config, true) . ";\n");
$owner = bts_login($site);
$mailPage = bts_request($site, '/admin/mail.php', $owner);
$before = (string)$setting('mail_smtp_password');
bts_request($site, '/admin/mail.php', $owner, ['csrf_token' => bts_token($mailPage['body'])] + $mailForm + ['mail_smtp_password' => 'weak-salt-secret']);
$after = bts_request($site, '/admin/mail.php', $owner);
bts_check((string)$setting('mail_smtp_password') === $before && str_contains($after['body'], 'The SMTP password was not saved.'), 'Without a security salt of 32+ characters a new SMTP password is refused, not stored in plain text');
file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
$owner = bts_login($site);
$checkPage = bts_request($site, '/admin/system-check.php', $owner);
bts_check(str_contains($checkPage['body'], 'The saved SMTP password is stored encrypted.'), 'System Check reports the encrypted password once the original salt is back');

// #57: verification emails carry an absolute link from the stored base URL.
foreach (['registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0', 'registration_honeypot_enabled' => '1'] as $key => $value) {
    $insertSetting->execute([$key, $value]);
}
$visitor = [];
$accountPage = bts_request($site, '/index.php?__bonumark_route=account', $visitor);
$before = glob($mail . '/config-*.eml') ?: [];
bts_request($site, '/index.php?__bonumark_route=account', $visitor, ['csrf_token' => bts_token($accountPage['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'newreader', 'display_name' => 'New Reader', 'email' => 'reader@example.test', 'password' => 'Correct-Horse-Battery-57!', 'confirm_password' => 'Correct-Horse-Battery-57!']);
$newMessages = array_values(array_diff(glob($mail . '/config-*.eml') ?: [], $before));
$verification = $newMessages ? bms_security_runtime_capture($newMessages[0]) : '';
$verificationBody = stripos($verification, 'Content-Transfer-Encoding: quoted-printable') !== false ? quoted_printable_decode($verification) : $verification;
$verificationOk = preg_match('#' . preg_quote($base, '#') . '/account\.php\?action=verify&token=[a-f0-9]{64}#', $verificationBody) === 1;
bts_check($verificationOk, 'Verification email contains an absolute link from the stored base URL');
if (!$verificationOk) {
    fwrite(STDOUT, 'Captured verification message (' . count($newMessages) . " new):\n" . substr($verificationBody, 0, 1500) . "\n");
}

// Sendmail recipients that could be read as options or file paths are refused.
$unsafeVisitor = [];
$accountPage = bts_request($site, '/index.php?__bonumark_route=account', $unsafeVisitor);
$before = glob($mail . '/*.argv') ?: [];
bts_request($site, '/index.php?__bonumark_route=account', $unsafeVisitor, ['csrf_token' => bts_token($accountPage['body'], 'register'), 'action' => 'register', 'company_url' => '', 'username' => 'optionreader', 'display_name' => 'Option Reader', 'email' => '-oQ/tmp/x@example.test', 'password' => 'Correct-Horse-Battery-58!', 'confirm_password' => 'Correct-Horse-Battery-58!']);
$optionRuns = array_values(array_diff(glob($mail . '/*.argv') ?: [], $before));
$optionArgs = '';
foreach ($optionRuns as $run) {
    $optionArgs .= bms_security_runtime_capture($run);
}
// Addresses are lowercased before sending, so look for any option-shaped
// argument other than the -i flag core passes itself.
$optionShaped = array_filter(preg_split('/\R/', $optionArgs) ?: [], static fn(string $argument): bool => $argument !== '-i' && str_starts_with($argument, '-'));
bts_check($optionShaped === [], 'A registration email address shaped like a Sendmail option never reaches Sendmail');

// M1: rendered post and Profile Markdown carry no injected attribute.
$payload = '`" onmouseover="alert(1)` [a](/x%%CODE0%%) and `" data-stream-composer-mount data-stream-composer-endpoint="https://evil.example/` https://example.com/%%CODE1%%';
$pdo->prepare("INSERT INTO `{$prefix}posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$ownerId, 'Escaping fixture', 'escaping-fixture', 'published', 'stream', 'Escaping fixture', $payload, 'Stream', 'stream']);
$pdo->prepare("INSERT INTO `{$prefix}user_profiles` (user_id,headline,about_markdown,location,now_text,cover_image_path,links_json,interests_json,featured_items_json,profile_photos_json,show_post_count,show_comment_count,show_member_since,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,1,1,1,UTC_TIMESTAMP(),UTC_TIMESTAMP())")
    ->execute([$ownerId, '', $payload, '', '', '', '[]', '[]', '[]', '[]']);
foreach (['Stream post' => '/index.php?__bonumark_route=stream&slug=escaping-fixture', 'Profile About' => '/index.php?__bonumark_route=profile&user=owner'] as $label => $path) {
    $page = bts_request($site, $path, $guest);
    $names = bms_security_runtime_attribute_names($page['body']);
    bts_check($page['status'] === 200 && str_contains($page['body'], 'onmouseover=&quot;alert(1)'), $label . ' renders the code span as text');
    bts_check(!in_array('onmouseover', $names, true) && !str_contains($page['body'], 'data-stream-composer-endpoint="https://evil.example/'), $label . ' Markdown produces no injected attribute');
}

// Profiles in public: the Profile lookups and the sitemap read no account
// email, and the sitemap dates a Profile by its own last change.
bts_section('Profiles in the sitemap and the public Profile lookups', static function () use ($site, $base, $pdo, $prefix, $ownerId, $insertSetting): void {
    $email = 'r-owner-' . bin2hex(random_bytes(5)) . '@example.test';
    $pdo->prepare("UPDATE `{$prefix}users` SET email = ?, updated_at = '2025-01-02 03:04:05' WHERE id = ?")->execute([$email, $ownerId]);
    $pdo->prepare("UPDATE `{$prefix}user_profiles` SET updated_at = '2026-03-04 05:06:07' WHERE user_id = ?")->execute([$ownerId]);
    $insertSetting->execute(['sitemap_include_profiles', '1']);

    $keys = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/sitemap.php';
        $users = bms_sitemap_public_users();
        bts_out([
            'username' => array_keys((array)bms_find_public_user_by_username('owner')),
            'id' => array_keys((array)bms_find_public_user_by_id((int)$arguments['id'])),
            'sitemap' => $users === [] ? [] : array_values(array_unique(array_merge(...array_map('array_keys', $users)))),
        ]);
        PHP, ['id' => $ownerId]);
    foreach (['username' => 'by username', 'id' => 'by id', 'sitemap' => 'for the sitemap'] as $lookup => $label) {
        $columns = (array)($keys[$lookup] ?? []);
        bts_check(in_array('username', $columns, true) && !in_array('email', $columns, true), 'The public Profile lookup ' . $label . ' reads no email');
    }

    $guest = [];
    $profile = bts_request($site, '/profile/owner', $guest);
    $sitemap = bts_request($site, '/sitemap.xml', $guest);
    bts_check($profile['status'] === 200 && $sitemap['status'] === 200 && !str_contains($profile['body'], $email) && !str_contains($sitemap['body'], $email), 'Neither the public Profile nor the sitemap shows the owner\'s email address');

    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadXML(trim($sitemap['body']) !== '' ? $sitemap['body'] : '<urlset/>', LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $xpath = new DOMXPath($document);
    $xpath->registerNamespace('sitemap', 'http://www.sitemaps.org/schemas/sitemap/0.9');
    $lastmod = (string)$xpath->evaluate('string(//sitemap:url[sitemap:loc = "' . $base . '/profile/owner"]/sitemap:lastmod)');
    fwrite(STDOUT, '  The sitemap dates ' . $base . '/profile/owner ' . ($lastmod !== '' ? $lastmod : 'not at all') . "\n");
    bts_check($lastmod !== '' && strtotime($lastmod) === gmmktime(5, 6, 7, 3, 4, 2026), 'The sitemap dates a Profile by its own last change, not the account\'s');

});

// A theme without layouts gets core's legacy templates. Home lists the
// notices, the pinned posts and the feed, in that order, in one Stream
// posts section; each Stream card keeps its inner and main wrappers; the
// Profile keeps its hero section; and the Profile head carries the same
// metadata as under the bundled theme.
bts_section('A theme without layouts', static function () use ($site, $root, $base, $pdo, $prefix, $ownerId, &$owner, $setting): void {
    $declarative = bms_security_runtime_xpath(bts_request($site, '/', $owner)['body']);
    bts_check($declarative->query('//*[@data-bms-layout="home"]')->length === 1, 'Under the bundled theme, Home is composed from its declared layout');

    // A pinned post, and a cover for the Profile.
    $pdo->prepare("INSERT INTO `{$prefix}posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at,is_pinned,pinned_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),1,UTC_TIMESTAMP())")
        ->execute([$ownerId, 'Pinned fixture', 'pinned-fixture', 'published', 'stream', 'Pinned fixture', 'A pinned note.', 'Stream', 'stream']);
    $cover = 'media/profile-covers/' . $ownerId . '/cover-fixture.png';
    is_dir(dirname($root . '/' . $cover)) || mkdir(dirname($root . '/' . $cover), 0755, true);
    file_put_contents($root . '/' . $cover, bms_security_runtime_png(900, 300));
    $pdo->prepare("UPDATE `{$prefix}user_profiles` SET cover_image_path = ? WHERE user_id = ?")->execute([$cover, $ownerId]);
    $name = (string)$pdo->query("SELECT display_name FROM `{$prefix}users` WHERE id = " . $ownerId)->fetchColumn();

    $themes = bts_request($site, '/admin/theme.php', $owner);
    $activated = bts_request($site, '/admin/theme.php', $owner, ['csrf_token' => bts_token($themes['body']), 'theme_action' => 'activate', 'slug' => 'png-runtime']);
    bts_expect($activated['status'] === 302 && $setting('active_public_theme') === 'png-runtime', 'The theme without layouts is activated through Admin');

    // Home: notices, pinned posts, then the feed.
    $home = bts_request($site, '/', $owner);
    $xpath = bms_security_runtime_xpath($home['body']);
    $feeds = $xpath->query('//section[' . bms_security_runtime_class('stream-feed') . '][@aria-label="Stream posts"]');
    bts_check($home['status'] === 200 && $xpath->query('//*[@data-bms-layout]')->length === 0 && $feeds->length === 1, 'Home under a theme without layouts is its legacy template: one Stream posts section, no declared layout');
    $order = [];
    foreach ($feeds->length === 1 ? $xpath->query('./*', $feeds->item(0)) : [] as $child) {
        $kind = match (true) {
            $xpath->evaluate('boolean(self::*[' . bms_security_runtime_class('stream-public-notices') . '])', $child) => 'notices',
            $xpath->evaluate('boolean(self::section[' . bms_security_runtime_class('stream-pinned-posts') . '])', $child) => 'pinned posts',
            $xpath->evaluate('boolean(self::article[@data-stream-card])', $child) => 'feed',
            default => $child->nodeName,
        };
        if (end($order) !== $kind) {
            $order[] = $kind;
        }
    }
    bts_check_same($order, ['notices', 'pinned posts', 'feed'], 'The legacy Stream posts section, in order');
    $feed = $feeds->length === 1 ? $feeds->item(0) : null;
    $notices = $xpath->query('./*[' . bms_security_runtime_class('stream-public-notices') . ']//p', $feed);
    $pinned = array_map(static fn(DOMNode $card): string => $card instanceof DOMElement ? $card->getAttribute('data-stream-url') : '', iterator_to_array($xpath->query('./section//article[@data-stream-card]', $feed)));
    $listed = array_map(static fn(DOMNode $card): string => $card instanceof DOMElement ? $card->getAttribute('data-stream-url') : '', iterator_to_array($xpath->query('./article[@data-stream-card]', $feed)));
    bts_check(str_starts_with(bms_security_runtime_text($notices->item(0)), 'Theme activated: Runtime Fixture png-runtime.') && count($pinned) === 1 && str_contains($pinned[0], 'pinned-fixture') && $listed !== [] && count(array_filter($listed, static fn(string $url): bool => str_contains($url, 'escaping-fixture'))) === 1 && count(array_filter($listed, static fn(string $url): bool => str_contains($url, 'pinned-fixture'))) === 0, 'The notice is the theme activation, the pinned post is listed once under Pinned, and the feed lists the others');

    // Each Stream card: article > inner > avatar and main (header, body, actions).
    $shells = [];
    foreach ($xpath->query('//article[@data-stream-card]') ?: [] as $card) {
        $inner = $xpath->query('./div[@class="stream-card-inner"]', $card);
        $main = $inner->length === 1 ? $xpath->query('./div[@class="stream-card-main"]', $inner->item(0)) : null;
        $shells[] = $inner->length === 1 && $xpath->query('./*', $inner->item(0))->length === 2
            && $xpath->query('./*[1][self::div][' . bms_security_runtime_class('stream-card-avatar') . ']', $inner->item(0))->length === 1
            && $main !== null && $main->length === 1
            && $xpath->query('./div[' . bms_security_runtime_class('stream-card-headerline') . ']', $main->item(0))->length === 1
            && $xpath->query('./div[' . bms_security_runtime_class('stream-card-content') . ']', $main->item(0))->length === 1
            && $xpath->query('./div[' . bms_security_runtime_class('stream-card-meta') . ']', $main->item(0))->length >= 1;
    }
    bts_check(count($shells) >= 2 && !in_array(false, $shells, true), 'Each legacy Stream card wraps its avatar and its main column of header, body and actions in stream-card-inner');

    // The Profile: the hero section around the picture and the identity.
    $guest = [];
    $profile = bts_request($site, '/profile/owner', $guest);
    $xpath = bms_security_runtime_xpath($profile['body']);
    $heroes = $xpath->query('//section[' . bms_security_runtime_class('profile-hero') . '][@aria-labelledby="profile-name"]');
    $hero = $heroes->length === 1 ? $heroes->item(0) : null;
    bts_check($profile['status'] === 200 && $xpath->query('//*[@data-bms-layout]')->length === 0 && $hero !== null && $xpath->query('./div[' . bms_security_runtime_class('profile-hero-avatar') . '][@aria-hidden="true"]', $hero)->length === 1 && bms_security_runtime_text($xpath->query('.//h1[@id="profile-name"]', $hero)->item(0)) === $name, 'The legacy Profile keeps its hero section, labelled by the name, around the picture and the identity');

    // The Profile head, as under the bundled theme. URLs read relative to the site.
    $description = bms_security_runtime_meta($xpath, 'name', 'description');
    $canonical = $base . '/profile/owner';
    $tags = [
        'og:type' => bms_security_runtime_meta($xpath, 'property', 'og:type'), 'profile:username' => bms_security_runtime_meta($xpath, 'property', 'profile:username'),
        'twitter:card' => bms_security_runtime_meta($xpath, 'name', 'twitter:card'), 'og:url' => bms_security_runtime_meta($xpath, 'property', 'og:url'),
        'og:image' => bms_security_runtime_meta($xpath, 'property', 'og:image'), 'og:image:alt' => bms_security_runtime_meta($xpath, 'property', 'og:image:alt'), 'twitter:image:alt' => bms_security_runtime_meta($xpath, 'name', 'twitter:image:alt'),
    ];
    bts_check_same(array_map(static fn(?string $value): ?string => $value === null ? null : str_replace($base, '{site}', $value), $tags), [
        'og:type' => 'profile', 'profile:username' => 'owner',
        'twitter:card' => 'summary_large_image', 'og:url' => '{site}/profile/owner',
        // The cover is shown through its copy made without metadata (Work 66C).
        'og:image' => '{site}/media/_generated/profile-covers/' . $ownerId . '/cover-fixture-900w.png', 'og:image:alt' => $name . ' profile cover', 'twitter:image:alt' => $name . ' profile cover',
    ], 'The Profile head under a theme without layouts');
    bts_check((string)$description !== '' && bms_security_runtime_meta($xpath, 'property', 'og:description') === $description && bms_security_runtime_meta($xpath, 'name', 'twitter:description') === $description, 'Under a theme without layouts the Profile\'s description, Open Graph description and Twitter description agree');
    $scripts = $xpath->query('//head/script[@type="application/ld+json"][@data-bonumark-profile-metadata]');
    $data = $scripts->length === 1 ? json_decode((string)$scripts->item(0)->textContent, true) : null;
    bts_check((string)$description !== '' && is_array($data) && ($data['@type'] ?? '') === 'ProfilePage' && ($data['@id'] ?? '') === $canonical && ($data['mainEntity']['@type'] ?? '') === 'Person' && ($data['mainEntity']['alternateName'] ?? '') === '@owner', 'The Profile head under a theme without layouts carries its ProfilePage data');
});

if (bts_failed() && is_file($root . '/http.log')) {
    fwrite(STDERR, "HTTP server log:\n" . substr((string)file_get_contents($root . '/http.log'), -4000) . "\n");
}
bts_finish('Security hardening runtime test');
