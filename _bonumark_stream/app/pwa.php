<?php
require_once __DIR__ . '/functions.php';


function bms_pwa_limit_text(string $value, int $limit): string
{
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return bms_text_length($value) > $limit ? bms_text_substr($value, 0, $limit) : $value;
    }
    return strlen($value) > $limit ? substr($value, 0, $limit) : $value;
}

function bms_pwa_enabled(): bool
{
    return (string)bms_setting_or_config('pwa_enabled') === '1';
}

function bms_pwa_share_target_enabled(): bool
{
    return bms_pwa_enabled() && (string)bms_setting_or_config('pwa_share_target_enabled') === '1';
}

function bms_pwa_theme_color(): string
{
    $color = trim((string)bms_setting_or_config('pwa_theme_color'));
    return preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? $color : '#000000';
}

function bms_pwa_background_color(): string
{
    $color = trim((string)bms_setting_or_config('pwa_background_color'));
    return preg_match('/^#[0-9a-fA-F]{6}$/', $color) === 1 ? $color : '#000000';
}

function bms_pwa_app_name(): string
{
    $name = trim(bms_plain_text((string)bms_setting_or_config('site_name')));
    return $name !== '' ? bms_pwa_limit_text($name, 80) : 'Bonumark Stream';
}

function bms_pwa_short_name(): string
{
    $name = trim(bms_plain_text((string)bms_setting_or_config('site_name')));
    if ($name === '') {
        return 'Bonumark';
    }
    return bms_pwa_limit_text($name, 24);
}

function bms_pwa_description(): string
{
    $description = trim(bms_plain_text((string)bms_setting_or_config('site_tagline')));
    if ($description === '') {
        $description = 'A self-hosted microblog CMS for publishing short-form posts on a site you control.';
    }
    return bms_pwa_limit_text($description, 220);
}

function bms_pwa_manifest_url(): string
{
    return bms_url_path('manifest.php');
}

function bms_pwa_service_worker_url(): string
{
    return bms_url_path('sw.js');
}

function bms_pwa_scope_url(): string
{
    return bms_url_path();
}

function bms_pwa_script_url(): string
{
    return bms_asset_url('assets/pwa.js');
}


function bms_pwa_fallback_icon_url(int $size): string
{
    $fallbackSize = $size >= 512 ? 512 : 192;
    $path = 'assets/icons/bonumark-icon-' . $fallbackSize . '.png';
    $url = bms_url_path($path);
    // Browsers keep the icon for a year under its address, so the address
    // carries a fingerprint of the file's bytes and changes when they do.
    $file = bms_public_path($path);
    $fingerprint = is_file($file) && is_readable($file) ? substr((string)hash_file('sha256', $file), 0, 16) : '';
    return $fingerprint === '' ? $url : $url . (str_contains($url, '?') ? '&' : '?') . 'h=' . $fingerprint;
}

function bms_pwa_icon_source(): array
{
    if (!function_exists('bms_site_favicon_view_data')) {
        return [];
    }

    $favicon = bms_site_favicon_view_data();
    $path = trim(str_replace('\\', '/', (string)($favicon['path'] ?? '')), '/');
    if ($path === '' || !str_starts_with($path, 'media/') || str_contains($path, "\0") || preg_match('#(^|/)\\.\\.(/|$)#', $path) === 1) {
        return [];
    }

    $file = bms_public_path($path);
    if (!is_file($file) || !is_readable($file)) {
        return [];
    }

    $info = @getimagesize($file);
    $width = is_array($info) ? (int)($info[0] ?? 0) : 0;
    $height = is_array($info) ? (int)($info[1] ?? 0) : 0;
    $mime = strtolower(trim((string)(is_array($info) ? ($info['mime'] ?? '') : '')));
    if ($width < 1 || $height < 1 || !in_array($mime, ['image/jpeg', 'image/pjpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
        return [];
    }

    return [
        'path' => $path,
        'file' => $file,
        'mime' => $mime,
        'width' => $width,
        'height' => $height,
    ];
}

function bms_pwa_icon_gd_loader(string $mime): string
{
    return match (strtolower($mime)) {
        'image/jpeg', 'image/pjpeg' => 'imagecreatefromjpeg',
        'image/png' => 'imagecreatefrompng',
        'image/gif' => 'imagecreatefromgif',
        'image/webp' => 'imagecreatefromwebp',
        default => '',
    };
}

function bms_pwa_can_render_site_icon(array $source = []): bool
{
    if (!$source) {
        return false;
    }

    $loader = bms_pwa_icon_gd_loader((string)($source['mime'] ?? ''));
    $gdReady = $loader !== ''
        && function_exists($loader)
        && function_exists('imagecreatetruecolor')
        && function_exists('imagecopyresampled')
        && function_exists('imagepng');

    return $gdReady || class_exists('Imagick');
}

/** The memory a request that makes an app icon holds beside the favicon it opens. */
const BMS_PWA_ICON_MEMORY = 8388608;

/** The memory there is to open a favicon in: PHP's memory_limit, or where it has none the limit uploads have, less what the request holds. */
function bms_pwa_icon_memory(): int
{
    $limit = bms_php_ini_bytes((string)ini_get('memory_limit'));
    return max(0, ($limit === null || $limit <= 0 ? BMS_MEDIA_MEMORY_WITHOUT_LIMIT : $limit) - BMS_PWA_ICON_MEMORY);
}

/** The most megapixels a favicon can have to be made into an app icon. */
function bms_pwa_icon_megapixel_limit(): float
{
    return floor(bms_pwa_icon_memory() / bms_media_image_decode_bytes(1000, 100)) / 10;
}

/**
 * Whether the favicon is too large for this server to make into an app icon.
 * The icon address answers by it, and so does Admin -> Site Identity, so the
 * two agree. A server without an image library hands the favicon itself to
 * the browser, so no favicon is too large for it.
 */
function bms_pwa_favicon_too_large(array $source): bool
{
    if (!bms_pwa_can_render_site_icon($source)) {
        return false;
    }
    return bms_media_image_decode_bytes((int)($source['width'] ?? 0), (int)($source['height'] ?? 0)) > bms_pwa_icon_memory();
}

/** What Admin says of a favicon that is too large for an app icon, or ''. */
function bms_pwa_favicon_too_large_message(): string
{
    $source = bms_pwa_icon_source();
    if (!$source || !bms_pwa_favicon_too_large($source)) {
        return '';
    }
    return 'This favicon is too large to be made into an app icon: ' . $source['width'] . ' × ' . $source['height'] . ' pixels, where this server can use at most '
        . number_format(bms_pwa_icon_megapixel_limit(), 1) . ' megapixels. The installed app shows the Bonumark icon. Choose a smaller image.';
}

function bms_pwa_site_icon_version(array $source): string
{
    $path = (string)($source['path'] ?? '');
    $file = (string)($source['file'] ?? '');
    $stamp = is_file($file) ? (string)@filemtime($file) : '0';
    $bytes = is_file($file) ? (string)@filesize($file) : '0';
    return substr(hash('sha256', $path . '|' . $stamp . '|' . $bytes), 0, 16);
}

/**
 * The version in a generated icon's address. Browsers keep a generated icon
 * for a year under its address, so the address changes with the favicon and
 * with the background color the icon is drawn on.
 */
function bms_pwa_generated_icon_version(array $source): string
{
    return substr(hash('sha256', bms_pwa_site_icon_version($source) . '|' . strtolower(bms_pwa_background_color())), 0, 16);
}

function bms_pwa_site_icon_direct_url(array $source): string
{
    $path = trim(str_replace('\\', '/', (string)($source['path'] ?? '')), '/');
    if ($path === '' || !str_starts_with($path, 'media/')) {
        return '';
    }

    $url = bms_url_path($path);
    $separator = str_contains($url, '?') ? '&' : '?';
    return $url . $separator . 'v=' . rawurlencode(bms_pwa_site_icon_version($source));
}

function bms_pwa_site_icon_native_size(array $source): string
{
    $width = max(0, (int)($source['width'] ?? 0));
    $height = max(0, (int)($source['height'] ?? 0));
    return $width > 0 && $height > 0 ? $width . 'x' . $height : 'any';
}

function bms_pwa_icon_url(int $size): string
{
    $size = max(1, $size);
    $source = bms_pwa_icon_source();
    if ($source && bms_pwa_can_render_site_icon($source)) {
        return bms_url_path('pwa-icon.php?size=' . $size . '&v=' . rawurlencode(bms_pwa_generated_icon_version($source)));
    }

    // A selected Site Identity favicon must still be the installed-app icon on
    // minimal shared-hosting PHP builds that do not provide GD or Imagick.
    $directUrl = $source ? bms_pwa_site_icon_direct_url($source) : '';
    if ($directUrl !== '') {
        return $directUrl;
    }

    return bms_pwa_fallback_icon_url($size);
}

function bms_pwa_apple_touch_icon_url(): string
{
    return bms_pwa_icon_url(180);
}

function bms_pwa_manifest_icons(): array
{
    $source = bms_pwa_icon_source();
    if ($source && !bms_pwa_can_render_site_icon($source)) {
        $directUrl = bms_pwa_site_icon_direct_url($source);
        if ($directUrl !== '') {
            return [
                [
                    'src' => $directUrl,
                    'sizes' => bms_pwa_site_icon_native_size($source),
                    'type' => (string)($source['mime'] ?? 'image/png'),
                    // Do not claim maskable safe-zone support for an original
                    // favicon that Bonumark could not crop and pad itself.
                    'purpose' => 'any',
                ],
            ];
        }
    }

    return [
        [
            'src' => bms_pwa_icon_url(192),
            'sizes' => '192x192',
            'type' => 'image/png',
            'purpose' => 'any',
        ],
        [
            'src' => bms_pwa_icon_url(512),
            'sizes' => '512x512',
            'type' => 'image/png',
            'purpose' => 'any maskable',
        ],
    ];
}

function bms_pwa_icon_size_from_request(): int
{
    $size = (int)($_GET['size'] ?? 192);
    return in_array($size, [180, 192, 512], true) ? $size : 192;
}

function bms_pwa_icon_background_rgb(): array
{
    $color = ltrim(bms_pwa_background_color(), '#');
    if (!preg_match('/^[0-9a-fA-F]{6}$/', $color)) {
        $color = '000000';
    }
    return [
        hexdec(substr($color, 0, 2)),
        hexdec(substr($color, 2, 2)),
        hexdec(substr($color, 4, 2)),
    ];
}

function bms_pwa_render_site_icon_with_gd(array $source, int $size): bool
{
    $loader = bms_pwa_icon_gd_loader((string)($source['mime'] ?? ''));
    $file = (string)($source['file'] ?? '');
    $sourceWidth = (int)($source['width'] ?? 0);
    $sourceHeight = (int)($source['height'] ?? 0);
    if ($loader === '' || !function_exists($loader) || !function_exists('imagecreatetruecolor') || !function_exists('imagecopyresampled') || !function_exists('imagepng') || !is_file($file) || $sourceWidth < 1 || $sourceHeight < 1
        || !bms_media_can_decode($file, $sourceWidth, $sourceHeight)) {
        return false;
    }

    $image = @$loader($file);
    if (!$image) {
        return false;
    }

    $canvas = imagecreatetruecolor($size, $size);
    if (!$canvas) {
        unset($image);
        return false;
    }

    [$red, $green, $blue] = bms_pwa_icon_background_rgb();
    $background = imagecolorallocate($canvas, $red, $green, $blue);
    if ($background !== false) {
        imagefill($canvas, 0, 0, $background);
    }
    imagealphablending($canvas, true);

    $scale = max($size / $sourceWidth, $size / $sourceHeight);
    $cropWidth = max(1, (int)round($size / $scale));
    $cropHeight = max(1, (int)round($size / $scale));
    $sourceX = max(0, (int)floor(($sourceWidth - $cropWidth) / 2));
    $sourceY = max(0, (int)floor(($sourceHeight - $cropHeight) / 2));

    $copied = imagecopyresampled($canvas, $image, 0, 0, $sourceX, $sourceY, $size, $size, $cropWidth, $cropHeight);
    unset($image);
    if (!$copied) {
        unset($canvas);
        return false;
    }

    $written = imagepng($canvas, null, 6);
    unset($canvas);
    return (bool)$written;
}

function bms_pwa_render_site_icon_with_imagick(array $source, int $size): bool
{
    $file = (string)($source['file'] ?? '');
    if (!is_file($file)) {
        return false;
    }

    try {
        return bms_media_with_imagick($file, static function (Imagick $image) use ($size): bool {
            $image->setImageBackgroundColor(bms_pwa_background_color());
            $image->cropThumbnailImage($size, $size);
            $image->setImageFormat('png');
            echo $image->getImagesBlob();
            return true;
        }) === true;
    } catch (Throwable $e) {
        return false;
    }
}

function bms_pwa_output_fallback_icon(int $size): void
{
    $fallback = bms_public_path('assets/icons/bonumark-icon-' . ($size >= 512 ? 512 : 192) . '.png');
    if (is_file($fallback) && is_readable($fallback)) {
        readfile($fallback);
        return;
    }
    http_response_code(404);
}

/** The name of a kept app icon: what it is of (bms_pwa_kept_icon_name()), its size, and more while it is being written. */
const BMS_PWA_KEPT_ICON = '/^([a-f0-9]{16})-(?:180|192|512)\.png(\.[a-f0-9]{16})?$/D';

/** How long a request waits for another one to draw an app icon, in seconds. */
const BMS_PWA_ICON_WAIT_SECONDS = 10;

/** The folder of the kept app icons, private as all of _bonumark_stream/ is. */
function bms_pwa_kept_icon_folder(): string
{
    return bms_root_path('tmp/app-icons');
}

/** The name the app icons are kept under now: made from the favicon $source, the background color and the build. */
function bms_pwa_kept_icon_name(array $source): string
{
    return substr(hash('sha256', bms_pwa_generated_icon_version($source) . '|' . bms_version()), 0, 16);
}

/**
 * The site's own icon at $size, as a PNG, or null when it can't be made.
 *
 * Drawing one opens the whole favicon, so each size is drawn when it is first
 * asked for and kept, until the favicon or the background color changes. What
 * else the address holds changes nothing. One request at a time draws, under a
 * database lock; the others wait for what it keeps. Where nothing can be kept,
 * each draws its own, one after the other.
 */
function bms_pwa_site_icon_png(int $size): ?string
{
    $source = bms_pwa_icon_source();
    if (!$source || !bms_pwa_can_render_site_icon($source) || bms_pwa_favicon_too_large($source)) {
        return null;
    }
    $name = bms_pwa_kept_icon_name($source);
    $path = bms_pwa_kept_icon_folder() . '/' . $name . '-' . $size . '.png';
    $kept = static function () use ($path): ?string {
        $png = is_file($path) ? (string)@file_get_contents($path) : '';
        return str_starts_with($png, "\x89PNG\r\n\x1a\n") ? $png : null;
    };
    $icon = $kept();
    if ($icon !== null) {
        return $icon;
    }
    require_once __DIR__ . '/database.php';
    $pdo = bms_db();
    $lock = $pdo->quote('bms_app_icon_' . substr(hash('sha256', (string)(bms_db_config()['name'] ?? '') . '|' . bms_table_prefix()), 0, 24));
    if ((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', ' . BMS_PWA_ICON_WAIT_SECONDS . ')')->fetchColumn() !== 1) {
        return $kept();
    }
    try {
        // Another request can have kept it meanwhile.
        $icon = $kept();
        if ($icon === null && ($icon = bms_pwa_draw_site_icon($source, $size)) !== null) {
            bms_pwa_keep_icon($name, $path, $icon);
        }
        return $icon;
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    }
}

/** Keep the app icon $icon at $path, whole or not at all, and remove those of another favicon or color than $name is of. */
function bms_pwa_keep_icon(string $name, string $path, string $icon): void
{
    $folder = dirname($path);
    if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
        return;
    }
    $new = $path . '.' . bin2hex(random_bytes(8));
    if (@file_put_contents($new, $icon) !== strlen($icon) || !@chmod($new, 0600) || !@rename($new, $path)) {
        @unlink($new);
        return;
    }
    bms_pwa_remove_kept_icons($name);
}

/**
 * Remove the kept app icons but those named $except, and any a request left
 * half written: only those older than $before, a Unix time, when it is given.
 * Returns how many.
 */
function bms_pwa_remove_kept_icons(string $except, ?int $before = null): int
{
    $folder = bms_pwa_kept_icon_folder();
    $removed = 0;
    foreach (is_dir($folder) && !is_link($folder) ? (@scandir($folder) ?: []) : [] as $file) {
        $path = $folder . '/' . $file;
        if (preg_match(BMS_PWA_KEPT_ICON, $file, $part) === 1 && ($part[1] !== $except || isset($part[2]))
            && !is_link($path) && ($before === null || (int)@filemtime($path) < $before) && @unlink($path)) {
            $removed++;
        }
    }
    return $removed;
}

/** The site's own icon at $size drawn from the favicon $source, as a PNG, or null when that fails. */
function bms_pwa_draw_site_icon(array $source, int $size): ?string
{
    foreach (['bms_pwa_render_site_icon_with_gd', 'bms_pwa_render_site_icon_with_imagick'] as $render) {
        ob_start();
        $made = false;
        try {
            $made = $render($source, $size);
        } finally {
            $png = (string)ob_get_clean();
        }
        if ($made && $png !== '') {
            return $png;
        }
    }
    return null;
}

/**
 * Send the app icon at $size. Browsers keep the site's own icon for a year
 * under its address. The Bonumark icon, in the place of one that can't be
 * made now, is not kept, so the site's own takes its address as soon as it
 * can be made. While the database can't be read, no icon is sent
 * (bms_answer_failure()).
 */
function bms_pwa_output_icon(int $size): void
{
    $size = in_array($size, [180, 192, 512], true) ? $size : 192;
    // Which icon it is decides the headers, so it is made first.
    $icon = bms_pwa_site_icon_png($size);
    header('Content-Type: image/png');
    header('X-Content-Type-Options: nosniff');
    if ($icon !== null) {
        header('Cache-Control: public, max-age=31536000, immutable');
        echo $icon;
        return;
    }
    header('Cache-Control: no-store');
    // With its own Expires, Apache's mod_expires leaves the answer alone.
    header('Expires: Thu, 01 Jan 1970 00:00:00 GMT');
    bms_pwa_output_fallback_icon($size);
}

function bms_pwa_meta_tags(): string
{
    if (!bms_pwa_enabled()) {
        if (isset($_GET['bms-pwa-clear'])) {
            $scriptUrl = htmlspecialchars(bms_pwa_script_url(), ENT_QUOTES, 'UTF-8');
            return '  <script src="' . $scriptUrl . '" defer></script>' . "\n";
        }
        return '';
    }

    $manifest = htmlspecialchars(bms_pwa_manifest_url(), ENT_QUOTES, 'UTF-8');
    $themeColor = htmlspecialchars(bms_pwa_theme_color(), ENT_QUOTES, 'UTF-8');
    $name = htmlspecialchars(bms_pwa_app_name(), ENT_QUOTES, 'UTF-8');
    $swUrl = htmlspecialchars(bms_pwa_service_worker_url(), ENT_QUOTES, 'UTF-8');
    $scopeUrl = htmlspecialchars(bms_pwa_scope_url(), ENT_QUOTES, 'UTF-8');
    $scriptUrl = htmlspecialchars(bms_pwa_script_url(), ENT_QUOTES, 'UTF-8');
    $iconUrl = htmlspecialchars(bms_pwa_apple_touch_icon_url(), ENT_QUOTES, 'UTF-8');

    return '  <link rel="manifest" href="' . $manifest . '">' . "\n"
        . '  <meta name="theme-color" content="' . $themeColor . '">' . "\n"
        . '  <meta name="application-name" content="' . $name . '">' . "\n"
        . '  <meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
        . '  <meta name="apple-mobile-web-app-title" content="' . $name . '">' . "\n"
        . '  <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">' . "\n"
        . '  <meta name="mobile-web-app-capable" content="yes">' . "\n"
        . '  <meta name="bonumark-service-worker" content="' . $swUrl . '">' . "\n"
        . '  <meta name="bonumark-service-worker-scope" content="' . $scopeUrl . '">' . "\n"
        . '  <link rel="apple-touch-icon" href="' . $iconUrl . '">' . "\n"
        . '  <script src="' . $scriptUrl . '" defer></script>' . "\n";
}

function bms_public_head_has_pwa_tags(string $headHtml): bool
{
    return preg_match('/<link\s+[^>]*rel=["\']?manifest(?:["\']|\s|>)/i', $headHtml) === 1;
}

function bms_inject_public_pwa_tags(string $html): string
{
    if ($html === '' || !bms_pwa_enabled()) {
        return $html;
    }
    if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $matches) !== 1) {
        return $html;
    }
    $headHtml = (string)($matches[1] ?? '');
    if (bms_public_head_has_pwa_tags($headHtml)) {
        return $html;
    }
    $tags = bms_pwa_meta_tags();
    if (trim($tags) === '') {
        return $html;
    }
    return bms_html_replace_text('/<\/head>/i', rtrim($tags) . "\n</head>", $html);
}

function bms_pwa_manifest_data(): array
{
    $manifest = [
        'name' => bms_pwa_app_name(),
        'short_name' => bms_pwa_short_name(),
        'description' => bms_pwa_description(),
        'id' => bms_url_path(),
        'start_url' => bms_url_path(),
        'scope' => bms_url_path(),
        'display' => 'standalone',
        'display_override' => ['standalone', 'minimal-ui', 'browser'],
        'theme_color' => bms_pwa_theme_color(),
        'background_color' => bms_pwa_background_color(),
        'orientation' => 'any',
        'icons' => bms_pwa_manifest_icons(),
    ];

    if (bms_pwa_share_target_enabled()) {
        $manifest['share_target'] = [
            'action' => bms_admin_url('share-target.php'),
            'method' => 'POST',
            'enctype' => 'application/x-www-form-urlencoded',
            'params' => [
                'title' => 'title',
                'text' => 'text',
                'url' => 'url',
            ],
        ];
    }

    return $manifest;
}

/**
 * $value as a share keeps it: as it was shared, with nothing decoded, but for
 * line breaks made one kind, control characters taken out, the ends trimmed
 * and the text cut to $limit characters. A share is cleaned once as it
 * arrives and once as the composer takes it, and the second time changes
 * nothing.
 */
function bms_share_target_clean_text(string $value, int $limit): string
{
    $value = str_replace(["\r\n", "\r"], "\n", $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
    $value = trim($value);
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        if (bms_text_length($value) > $limit) {
            $value = bms_text_substr($value, 0, $limit);
        }
    } elseif (strlen($value) > $limit) {
        $value = substr($value, 0, $limit);
    }
    return rtrim($value);
}

function bms_share_target_clean_url(string $url): string
{
    $limit = bms_share_target_limits()['url'];
    $url = bms_share_target_clean_text($url, $limit);
    if ($url === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $url)) {
        return '';
    }
    $url = bms_web_address_in_ascii($url);
    // One that grows past the limit once it is encoded can't be kept whole.
    return strlen($url) <= $limit && filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
}

/** The most characters a share keeps of its title, its text, and its web address. */
function bms_share_target_limits(): array
{
    return ['title' => 300, 'text' => 10000, 'url' => 2048];
}

function bms_share_target_payload_from_array(array $source): array
{
    $limits = bms_share_target_limits();
    $title = bms_share_target_clean_text(bms_request_text($source, 'title'), $limits['title']);
    $text = bms_share_target_clean_text(bms_request_text($source, 'text'), $limits['text']);
    $url = bms_share_target_clean_url(bms_request_text($source, 'url'));
    return [
        'title' => $title,
        'text' => $text,
        'url' => $url,
    ];
}

function bms_share_target_payload_is_empty(array $payload): bool
{
    return trim((string)($payload['title'] ?? '')) === ''
        && trim((string)($payload['text'] ?? '')) === ''
        && trim((string)($payload['url'] ?? '')) === '';
}

function bms_share_target_body_from_payload(array $payload): string
{
    $title = trim((string)($payload['title'] ?? ''));
    $text = trim((string)($payload['text'] ?? ''));
    $url = trim((string)($payload['url'] ?? ''));
    $parts = [];

    if ($title !== '' && ($text === '' || !str_contains($text, $title))) {
        $parts[] = $title;
    }
    if ($text !== '') {
        $parts[] = $text;
    }
    if ($url !== '' && !str_contains($text, $url)) {
        $parts[] = $url;
    }

    return trim(implode("\n\n", $parts));
}

/**
 * Keep $payload in the session for the composer, after the shares that wait
 * already: each reaches the composer once, the oldest first, and stays there
 * until it is posted or discarded (bms_composer_keep_share()). One that waits
 * already with the same words isn't kept twice. $sentSignedOut marks a share
 * sent while signed out, which waited for this session to sign in: the
 * composer says where its text came from
 * (bms_share_target_pending_sent_signed_out()). False when as many wait as
 * may (bms_share_target_pending_limit()): then it isn't kept.
 */
function bms_share_target_store_pending(array $payload, bool $sentSignedOut = false): bool
{
    $shares = bms_share_target_pending_shares();
    $share = array_map('strval', array_replace(['title' => '', 'text' => '', 'url' => ''], array_intersect_key($payload, ['title' => 1, 'text' => 1, 'url' => 1])));
    foreach ($shares as $place => $waiting) {
        if (array_intersect_key($waiting, $share) === $share) {
            // Shared again, it waits from now, in its own turn.
            $shares[$place]['created_at'] = time();
            $shares[$place]['sent_signed_out'] = $sentSignedOut || ($waiting['sent_signed_out'] ?? false) === true;
            $_SESSION['bms_share_target_pending'] = $shares;
            return true;
        }
    }
    if (count($shares) >= bms_share_target_pending_limit()) {
        return false;
    }
    $_SESSION['bms_share_target_pending'] = array_merge($shares, [$share + ['created_at' => time(), 'sent_signed_out' => $sentSignedOut]]);
    return true;
}

/** How many shares may wait in a session for the composer: 20. */
function bms_share_target_pending_limit(): int
{
    return 20;
}

/**
 * The shares waiting in the session, the oldest first, without those that
 * waited past their time. One the composer said comes next keeps waiting
 * (bms_share_target_promise_pending()). A session from an earlier version
 * holds one share, not a list.
 *
 * @return list<array<string,mixed>>
 */
function bms_share_target_pending_shares(): array
{
    $shares = $_SESSION['bms_share_target_pending'] ?? [];
    $shares = is_array($shares) ? (isset($shares['created_at']) ? [$shares] : array_values(array_filter($shares, 'is_array'))) : [];
    $oldest = time() - bms_share_target_wait_seconds();
    $shares = array_values(array_filter($shares, static fn(array $share): bool => isset($share['promised']) || (int)($share['created_at'] ?? 0) >= $oldest));
    unset($_SESSION['bms_share_target_pending']);
    if ($shares !== []) {
        $_SESSION['bms_share_target_pending'] = $shares;
    }
    return $shares;
}

/**
 * The composer said that what was shared comes next: the waiting shares wait
 * for it, however long the text before them takes. Each is marked with this
 * request, so that a page no one sees takes the promise back
 * (bms_put_back_notices()).
 */
function bms_share_target_promise_pending(): void
{
    $request = $GLOBALS['bms_share_promise'] ??= bin2hex(random_bytes(8));
    $shares = array_map(static fn(array $share): array => $share + ['promised' => $request], bms_share_target_pending_shares());
    if ($shares !== []) {
        $_SESSION['bms_share_target_pending'] = $shares;
    }
}

/** Whether the share the composer gets next was sent while signed out. */
function bms_share_target_pending_sent_signed_out(): bool
{
    return (bms_share_target_pending_shares()[0]['sent_signed_out'] ?? false) === true;
}

/** The share the composer gets next, or [] when none waits. */
function bms_share_target_pending_payload(): array
{
    $shares = bms_share_target_pending_shares();
    return $shares === [] ? [] : bms_share_target_payload_from_array($shares[0]);
}

function bms_share_target_front_composer_url(): string
{
    return bms_url_path('?bms-shared=1');
}

/** The oldest waiting share, for this page's composer, which keeps it (bms_composer_keep_share()). It waits again when the page doesn't go out (bms_put_back_notices()). */
function bms_share_target_take_pending_payload(): array
{
    $payload = bms_share_target_pending_payload();
    if ($payload !== []) {
        // The whole entry goes back, before the others, with its time and its signed-out mark.
        $GLOBALS['bms_taken_notices']['bms_share_target_pending'][] = array_shift($_SESSION['bms_share_target_pending']);
        if ($_SESSION['bms_share_target_pending'] === []) {
            unset($_SESSION['bms_share_target_pending']);
        }
    }
    return $payload;
}

/** How long a share waits to reach the composer: 15 minutes. */
function bms_share_target_wait_seconds(): int
{
    return 900;
}

/**
 * How many shares sent while signed out may wait for sign-in at once, across
 * the site: 200. A share that waited past its time does not count.
 */
function bms_share_target_wait_limit(): int
{
    return 200;
}

/*
 * A share sent while signed out waits for its sender to sign in.
 *
 * The share target starts no session for a sender who is signed out, so
 * their share cannot wait in one. It waits in pending_shares (migration
 * 0040) instead, behind a one-time token: bms_share_target_hold() stores it
 * and returns the token, the sign-in page carries the token back in the
 * address it returns to, share-target.php?pending=<token>, and once the
 * sender has signed in, bms_share_target_take_held() takes the share and
 * deletes it. A share waits bms_share_target_wait_seconds() and is taken
 * once, and it reaches the composer only in a session that signed in after
 * it was sent. At most bms_share_target_wait_limit() shares wait at once;
 * a share sent while that many wait is not kept, and its sender is asked to
 * sign in first. A row holds only what the share target accepts, cleaned by
 * bms_share_target_payload_from_array(): a title of up to 300 characters,
 * text of up to 10,000, and a web address of up to 2,048
 * (bms_share_target_limits()). It is kept and taken as it is, so the
 * composer gets what a signed-in sender's share gives it. The table keeps
 * the SHA-256 hash of the token, never the token, as for the other one-time
 * tokens Bonumark sends. Each share request deletes the shares that have
 * waited past their time.
 */

/**
 * Keep $payload, a share bms_share_target_payload_from_array() cleaned, for
 * a sender who is signed out, and return the token that takes it back after
 * sign-in: 64 hexadecimal characters. Returns '' when the share is not
 * kept because bms_share_target_wait_limit() shares already wait. Throws
 * when a value is not text or is longer than bms_share_target_limits(), and
 * when the share cannot be kept, such as before migration 0040 has created
 * its table.
 */
function bms_share_target_hold(array $payload): string
{
    require_once __DIR__ . '/database.php';
    foreach (bms_share_target_limits() as $field => $limit) {
        $value = $payload[$field] ?? '';
        if (!is_string($value) || bms_text_length($value) > $limit) {
            throw new InvalidArgumentException('A share\'s ' . $field . ' must be text of at most ' . $limit . ' characters.');
        }
        $payload[$field] = $value;
    }
    bms_share_target_prune_held();
    $pdo = bms_db();
    $token = bin2hex(random_bytes(32));
    // When the share was sent, by the clock that also times sign-in
    // (bms_session_signed_in_at()), so the two compare without the database
    // server's clock in between.
    $sent = time();
    $stmt = $pdo->prepare('INSERT INTO ' . bms_table('pending_shares') . ' (token_hash, title, body_text, url, created_at, expires_at) VALUES (:token_hash, :title, :body_text, :url, :created_at, :expires_at)');
    $stmt->execute([
        'token_hash' => hash('sha256', $token),
        'title' => $payload['title'],
        'body_text' => $payload['text'],
        'url' => $payload['url'],
        'created_at' => gmdate('Y-m-d H:i:s', $sent),
        'expires_at' => gmdate('Y-m-d H:i:s', $sent + bms_share_target_wait_seconds()),
    ]);
    $id = (int)$pdo->lastInsertId();
    // The share is kept first and the shares that wait counted after, as
    // bms_throttle_take() records a hit before it counts the hits: of shares
    // sent at the same moment, none takes a place past the limit.
    $waiting = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('pending_shares') . ' WHERE expires_at > UTC_TIMESTAMP()')->fetchColumn();
    if ($waiting > bms_share_target_wait_limit()) {
        $pdo->prepare('DELETE FROM ' . bms_table('pending_shares') . ' WHERE id = :id')->execute(['id' => $id]);
        return '';
    }
    return $token;
}

/** Whether $token has the form bms_share_target_hold() gives a token. */
function bms_share_target_is_hold_token(string $token): bool
{
    return preg_match('/^[a-f0-9]{64}$/D', $token) === 1;
}

/**
 * Take the share $token holds for a session that signed in at $signedInAt,
 * a Unix time (bms_session_signed_in_at()). A share is taken once, whatever
 * comes of it: it is deleted as it is read. It reaches the composer only
 * when the session signed in after the share was sent, as the sign-in the
 * share waited for does. A session that was already signed in gets nothing
 * from it.
 *
 * Returns ['share' => the title, text and web address, 'signed_in_before'
 * => false] when the share is taken; ['share' => [], 'signed_in_before' =>
 * true] when the session signed in before the share was sent; and
 * ['share' => [], 'signed_in_before' => false] when the token holds no
 * share, as when its share was already taken or waited past its time.
 * Throws when the table cannot be read.
 */
function bms_share_target_take_held(string $token, int $signedInAt): array
{
    require_once __DIR__ . '/database.php';
    $none = ['share' => [], 'signed_in_before' => false];
    bms_share_target_prune_held();
    if (!bms_share_target_is_hold_token($token)) {
        return $none;
    }
    $pdo = bms_db();
    $stmt = $pdo->prepare('SELECT id, title, body_text, url, created_at FROM ' . bms_table('pending_shares') . ' WHERE token_hash = :token_hash AND expires_at > UTC_TIMESTAMP() LIMIT 1');
    $stmt->execute(['token_hash' => hash('sha256', $token)]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);
    $stmt->closeCursor();
    if (!is_array($row)) {
        return $none;
    }
    // Of two requests with the same token, only the one whose delete
    // removes the row takes the share.
    $delete = $pdo->prepare('DELETE FROM ' . bms_table('pending_shares') . ' WHERE id = :id');
    $delete->execute(['id' => (int)$row['id']]);
    if ($delete->rowCount() !== 1) {
        return $none;
    }
    $sent = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)$row['created_at'], new DateTimeZone('UTC'));
    if ($sent === false || $signedInAt < $sent->getTimestamp()) {
        return ['share' => [], 'signed_in_before' => true];
    }
    return ['share' => ['title' => (string)$row['title'], 'text' => (string)$row['body_text'], 'url' => (string)$row['url']], 'signed_in_before' => false];
}

/**
 * Whether $returnTo is the way back to a held share,
 * share-target.php?pending=<token>, so the sign-in page can say what
 * signing in is for.
 */
function bms_share_target_return_is_held(string $returnTo): bool
{
    $path = parse_url($returnTo, PHP_URL_PATH);
    parse_str((string)parse_url($returnTo, PHP_URL_QUERY), $query);
    return $path === bms_admin_url('share-target.php') && bms_share_target_is_hold_token(is_string($query['pending'] ?? null) ? $query['pending'] : '');
}

/**
 * Delete up to $limit shares that waited past their time. Holding and
 * taking a share call this, and it never fails the request: a share left
 * behind is deleted by a later request. The ids are read first and deleted
 * by id, as bms_throttle_prune() does.
 */
function bms_share_target_prune_held(int $limit = 100): int
{
    require_once __DIR__ . '/database.php';
    try {
        $pdo = bms_db();
        $stmt = $pdo->query('SELECT id FROM ' . bms_table('pending_shares') . ' WHERE expires_at <= UTC_TIMESTAMP() ORDER BY expires_at ASC LIMIT ' . max(1, $limit));
        $ids = array_map('intval', $stmt ? ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
        if ($ids === []) {
            return 0;
        }
        return (int)$pdo->exec('DELETE FROM ' . bms_table('pending_shares') . ' WHERE id IN (' . implode(',', $ids) . ') AND expires_at <= UTC_TIMESTAMP()');
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Refuse a share and say why. A sender who is signed in is sent to the
 * Stream, which shows $message as a $type notice, as before. A sender who is
 * signed out has no session to carry a notice, and gets none, so the answer
 * is a page of its own with $message and HTTP $status.
 */
function bms_share_target_refuse(string $message, string $type, int $status, bool $signedIn): never
{
    if ($signedIn) {
        bms_flash($message, $type);
        bms_redirect(bms_url_path());
    }
    $escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
    $site = trim((string)bms_setting_or_config('site_name')) ?: 'the site';
    http_response_code($status);
    header('Content-Type: text/html; charset=utf-8');
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="robots" content="noindex">
  <title>Share not received</title>
  <link rel="stylesheet" href="<?= $escape(bms_asset_url('assets/style.css')) ?>">
  <link rel="stylesheet" href="<?= $escape(bms_asset_url('assets/admin.css')) ?>">
  <link rel="stylesheet" href="<?= $escape(bms_asset_url('assets/admin-shell.css')) ?>">
</head>
<body class="bonumark-admin-login">
  <main class="admin-wrap narrow">
    <h1>Share not received</h1>
    <div class="flash error" role="alert"><?= $escape($message) ?></div>
    <p class="meta"><a href="<?= $escape(bms_url_path()) ?>">Back to <?= $escape($site) ?></a> &middot; <a href="<?= $escape(bms_admin_url('login.php')) ?>">Log in</a></p>
  </main>
</body>
</html>
<?php
    exit;
}

/**
 * Shares to the mobile share target are limited per network, as
 * bms_client_network_key() names it (every IPv6 address of one /64 is one
 * network): at most 30 in five minutes. Every share is counted, including
 * one that is refused. The shares are kept in the shared rate limit store; see
 * throttle.php. When the store cannot be used, including before migration
 * 0039 has created it, shares are refused, as when their state file could
 * not be written.
 */
function bms_share_target_rate_limited(): bool
{
    // Loaded here: every page that shows the site's theme loads this file.
    require_once __DIR__ . '/throttle.php';
    try {
        return !bms_throttle_take('share_target', [bms_client_network_key(bms_client_address())], 30, 300, ['keep_refused' => true])['allowed'];
    } catch (BmsThrottleUnavailableException $e) {
        error_log('Bonumark Stream share target rate limit storage is unavailable.');
        return true;
    }
}
