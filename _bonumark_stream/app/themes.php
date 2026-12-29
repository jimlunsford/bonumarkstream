<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/pwa.php';
require_once __DIR__ . '/theme-layouts.php';
require_once __DIR__ . '/theme-stylesheets.php';

function bms_theme_slug(string $slug): string
{
    $slug = bms_theme_slug_or_empty($slug);
    return $slug !== '' ? $slug : 'default';
}

function bms_theme_slug_or_empty(string $slug): string
{
    $slug = strtolower(trim($slug));
    $slug = preg_replace('/[^a-z0-9_-]+/', '-', $slug) ?? '';
    $slug = trim($slug, '-_');
    return $slug !== '' ? substr($slug, 0, 64) : '';
}

function bms_theme_setting_key(string $key): string
{
    $key = strtolower(trim($key));
    $key = preg_replace('/[^a-z0-9_]+/', '_', $key) ?? '';
    $key = trim($key, '_');
    return $key !== '' ? substr($key, 0, 64) : '';
}

function bms_themes_path(string $path = ''): string
{
    return bms_root_path('themes' . ($path ? '/' . ltrim($path, '/') : ''));
}

function bms_public_theme_asset_path(string $path = ''): string
{
    return bms_public_path('assets/themes' . ($path ? '/' . ltrim($path, '/') : ''));
}

function bms_theme_asset_reference(string $assetPath): string
{
    $assetPath = trim(str_replace('\\', '/', $assetPath));
    if ($assetPath === '' || str_contains($assetPath, chr(0))) {
        return '';
    }
    if (str_starts_with($assetPath, '/') || preg_match('#^[A-Za-z]:#', $assetPath) === 1) {
        return '';
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $assetPath) === 1 || str_starts_with($assetPath, '//')) {
        return '';
    }
    if (preg_match('#(^|/)\.\.(/|$)#', $assetPath) === 1) {
        return '';
    }
    return substr($assetPath, 0, 255);
}


function bms_theme_template_reference(string $template): string
{
    $template = strtolower(trim(str_replace('\\', '/', $template)));
    $template = basename($template);
    $template = preg_replace('/[^a-z0-9_-]+/', '-', $template) ?? '';
    $template = trim($template, '-_');
    return $template !== '' ? substr($template, 0, 64) : '';
}

function bms_theme_asset_allowed_extension(string $asset, string $type): bool
{
    $extension = strtolower(pathinfo($asset, PATHINFO_EXTENSION));
    return match ($type) {
        'css' => $extension === 'css',
        'images' => in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp', 'ico'], true),
        'fonts' => in_array($extension, ['woff', 'woff2'], true),
        'screenshot' => in_array($extension, ['png', 'jpg', 'jpeg', 'gif', 'webp'], true),
        default => false,
    };
}

/**
 * SVG images and screenshots are refused in theme packages. A theme installed
 * before that rule keeps working, and Theme Health reports the SVG files.
 */
function bms_theme_asset_is_legacy_svg(string $asset, string $type): bool
{
    return in_array($type, ['images', 'screenshot'], true)
        && strtolower(pathinfo($asset, PATHINFO_EXTENSION)) === 'svg';
}

/** True for an allowed asset type, or an SVG kept by an already-installed theme. */
function bms_theme_asset_allowed_installed_extension(string $asset, string $type): bool
{
    return bms_theme_asset_allowed_extension($asset, $type) || bms_theme_asset_is_legacy_svg($asset, $type);
}

/** Return the SVG images and screenshot a theme manifest declares. */
function bms_theme_manifest_svg_assets(array $manifest): array
{
    $svg = [];
    $assets = is_array($manifest['assets'] ?? null) ? $manifest['assets'] : [];
    foreach ((array)($assets['images'] ?? []) as $asset) {
        $asset = bms_theme_asset_reference((string)$asset);
        if ($asset !== '' && bms_theme_asset_is_legacy_svg($asset, 'images')) {
            $svg[] = $asset;
        }
    }
    $screenshot = bms_theme_asset_reference((string)($manifest['screenshot'] ?? ''));
    if ($screenshot !== '' && bms_theme_asset_is_legacy_svg($screenshot, 'screenshot')) {
        $svg[] = $screenshot;
    }
    return array_values(array_unique($svg));
}

function bms_theme_svg_not_allowed_message(string $asset): string
{
    return 'SVG images are not allowed in themes. Replace ' . $asset . ' with a PNG, JPEG, GIF, or WebP image.';
}

function bms_theme_asset_group_label(string $type): string
{
    return match ($type) {
        'css' => 'CSS',
        'images' => 'image',
        'fonts' => 'font',
        default => strtoupper($type),
    };
}

function bms_normalize_theme_assets(array $rawAssets): array
{
    $assets = ['css' => [], 'images' => [], 'fonts' => []];
    foreach (array_keys($assets) as $type) {
        $rawList = $rawAssets[$type] ?? [];
        if (!is_array($rawList)) {
            continue;
        }
        foreach ($rawList as $asset) {
            $reference = bms_theme_asset_reference((string)$asset);
            if ($reference !== '' && bms_theme_asset_allowed_installed_extension($reference, $type) && !in_array($reference, $assets[$type], true)) {
                $assets[$type][] = $reference;
            }
        }
    }
    return $assets;
}

function bms_theme_manifest_asset_errors(array $decoded): array
{
    $errors = [];
    foreach (['templates', 'view_slots', 'required_templates', 'view', 'core_view'] as $legacyKey) {
        if (array_key_exists($legacyKey, $decoded)) {
            $errors[] = 'theme.json cannot include legacy layout key: ' . $legacyKey . '. Themes are code-free presentation packages.';
        }
    }
    $assets = $decoded['assets'] ?? [];
    if ($assets !== [] && !is_array($assets)) {
        return ['theme.json assets must be an object.'];
    }

    if (is_array($assets)) {
        if (!empty($assets['js'] ?? [])) {
            $errors[] = 'Theme JavaScript is not allowed. Bonumark Stream core owns all behavior.';
        }
        foreach (['css', 'images', 'fonts'] as $type) {
            if (!array_key_exists($type, $assets)) {
                continue;
            }
            if (!is_array($assets[$type])) {
                $errors[] = 'theme.json ' . bms_theme_asset_group_label($type) . ' assets must be a list.';
                continue;
            }
            foreach ($assets[$type] as $asset) {
                $raw = trim((string)$asset);
                if ($raw === '' || bms_theme_asset_reference($raw) === '' || !bms_theme_asset_allowed_installed_extension($raw, $type)) {
                    $errors[] = 'Invalid ' . bms_theme_asset_group_label($type) . ' asset path in theme.json.';
                }
            }
        }
    }

    $rawScreenshot = trim((string)($decoded['screenshot'] ?? ''));
    if ($rawScreenshot !== '' && (bms_theme_asset_reference($rawScreenshot) === '' || !bms_theme_asset_allowed_installed_extension($rawScreenshot, 'screenshot'))) {
        $errors[] = 'Invalid screenshot path in theme.json.';
    }

    return array_values(array_unique($errors));
}

function bms_public_theme_available_core_views(): array
{
    $views = [];
    $root = bms_root_path('app/views');
    if (is_dir($root)) {
        foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $entry) {
            $slug = bms_theme_slug_or_empty($entry);
            if ($slug === '' || $slug !== $entry || !is_dir($root . '/' . $entry . '/templates')) {
                continue;
            }
            $views[] = $slug;
        }
    }
    return $views ?: ['default'];
}

function bms_public_theme_core_view_slug(array $theme): string
{
    return 'default';
}

function bms_public_theme_core_view_errors(array $theme): array
{
    if (!in_array('default', bms_public_theme_available_core_views(), true)) {
        return ['Bonumark Stream core is missing the default public view layer.'];
    }
    return [];
}

function bms_public_theme_asset_file_path(string $slug, string $asset): string
{
    $asset = bms_theme_asset_reference($asset);
    if ($asset === '') {
        return '';
    }
    return bms_public_theme_asset_path(bms_theme_slug($slug) . '/' . $asset);
}

/**
 * What the folder $path of a theme holds that no theme may: scripts, HTML and
 * server configuration. A folder in it that can't be read, or that is gone by
 * the time it is, as while the theme is being updated, is an error of the
 * theme too, which names it: a page that looks through the themes goes on.
 */
function bms_theme_directory_disallowed_code_errors(string $path): array
{
    $errors = [];
    if (!is_dir($path)) {
        return $errors;
    }

    $badExtensions = ['php', 'phtml', 'phar', 'js', 'mjs', 'cjs', 'html', 'htm'];
    $root = rtrim(str_replace('\\', '/', $path), '/');
    $files = [];
    $folders = [$root];
    while (($folder = array_pop($folders)) !== null) {
        $entries = @scandir($folder);
        if ($entries === false) {
            $errors[] = 'The folder ' . bms_site_path_label($folder) . ' can\'t be read. Give PHP the right to read it.';
            continue;
        }
        foreach (array_diff($entries, ['.', '..']) as $entry) {
            if (is_dir($folder . '/' . $entry) && !is_link($folder . '/' . $entry)) {
                $folders[] = $folder . '/' . $entry;
            } else {
                $files[] = new SplFileInfo($folder . '/' . $entry);
            }
        }
    }
    foreach ($files as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $extension = strtolower($file->getExtension());
        // A name in the theme that holds a script extension anywhere, as
        // x.php.css does, is refused as a script file is.
        $relative = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
        if (in_array($extension, $badExtensions, true) || bms_path_has_script_extension($relative)) {
            $errors[] = 'Themes must be code-free. Executable or script files are not allowed: ' . $file->getFilename();
        }
        $basename = strtolower($file->getBasename());
        if ($basename === '.htaccess' || str_starts_with($basename, '.user') || str_starts_with($basename, 'php.ini')) {
            $errors[] = 'Themes cannot include server configuration files: ' . $file->getFilename();
        }
        if (count($errors) >= 5) {
            break;
        }
    }
    return array_values(array_unique($errors));
}

function bms_public_theme_package_health_at_paths(array $theme, string $privateThemeRoot, string $publicAssetRoot): array
{
    $errors = is_array($theme['manifest_errors'] ?? null) ? array_values((array)$theme['manifest_errors']) : [];
    $warnings = [];
    foreach ((array)($theme['not_given'] ?? []) as $field) {
        $warnings[] = 'theme.json gives no ' . $field . ($field === 'name' ? ', so the theme goes by its slug.' : '.');
    }

    $errors = array_merge($errors, bms_theme_directory_disallowed_code_errors($privateThemeRoot));
    $errors = array_merge($errors, bms_theme_directory_disallowed_code_errors($publicAssetRoot));
    $errors = array_merge($errors, bms_public_theme_core_view_errors($theme));
    $errors = array_merge($errors, bms_theme_layout_file_errors($theme, $privateThemeRoot));

    $assets = is_array($theme['assets'] ?? null) ? $theme['assets'] : [];
    $errors = array_merge($errors, bms_theme_stylesheets_errors($publicAssetRoot, array_values(array_filter(array_map(static fn($asset): string => bms_theme_asset_reference((string)$asset), (array)($assets['css'] ?? []))))));
    // Install Theme copies only the files theme.json declares, and a page
    // loads only the stylesheets it declares, so a theme that declares none
    // installs and activates without any of its own styles.
    if (array_filter((array)($assets['css'] ?? []), static fn($asset): bool => trim((string)$asset) !== '') === []) {
        $warnings[] = 'theme.json declares no stylesheet, so the theme adds no styles of its own. List its CSS files under "assets": {"css": [...]}.';
    }
    foreach (['css', 'images', 'fonts'] as $type) {
        foreach ((array)($assets[$type] ?? []) as $asset) {
            $asset = bms_theme_asset_reference((string)$asset);
            if ($asset === '' || !bms_theme_asset_allowed_installed_extension($asset, $type)) {
                $errors[] = 'Invalid ' . bms_theme_asset_group_label($type) . ' asset path in theme.json.';
                continue;
            }
            $assetPath = rtrim($publicAssetRoot, '/\\') . '/' . $asset;
            if (!is_file($assetPath)) {
                $errors[] = 'Missing declared ' . bms_theme_asset_group_label($type) . ' asset: ' . $asset;
            }
        }
    }

    $screenshot = bms_theme_asset_reference((string)($theme['screenshot'] ?? ''));
    if ($screenshot !== '') {
        $screenshotPath = rtrim($publicAssetRoot, '/\\') . '/' . $screenshot;
        if (!is_file($screenshotPath)) {
            $errors[] = 'Missing declared screenshot: ' . $screenshot;
        }
    } else {
        $warnings[] = 'No screenshot is declared in theme.json.';
    }

    foreach (bms_theme_manifest_svg_assets($theme) as $svgAsset) {
        $warnings[] = 'This installed theme uses an SVG image: ' . $svgAsset . '. It keeps working, but theme packages can no longer include SVG files. Replace it with a PNG, JPEG, GIF, or WebP image before installing an update of this theme.';
    }

    $status = empty($errors) ? 'valid' : 'invalid';
    return [
        'valid' => $status === 'valid',
        'status' => $status,
        'label' => $status === 'valid' ? 'Safe to activate' : 'Not safe to activate',
        'errors' => array_values(array_unique($errors)),
        'warnings' => array_values(array_unique($warnings)),
        'core_view' => bms_public_theme_core_view_slug($theme),
        'renderer' => bms_theme_layout_renderer_label($theme),
        'layout_aware' => !empty($theme['layout_aware']),
        'layout_schema' => $theme['layout_schema'] ?? null,
        'layout_surfaces' => bms_theme_layout_declared_surfaces($theme),
    ];
}

function bms_public_theme_package_health(array $theme): array
{
    $slug = bms_theme_slug((string)($theme['slug'] ?? 'default'));
    return bms_public_theme_package_health_at_paths(
        $theme,
        bms_themes_path($slug),
        bms_public_theme_asset_path($slug)
    );
}

function bms_public_theme_can_activate(array $theme): bool
{
    $health = is_array($theme['health'] ?? null) ? $theme['health'] : bms_public_theme_package_health($theme);
    return !empty($health['valid']);
}

function bms_public_theme_activation_error(array $theme): string
{
    $health = is_array($theme['health'] ?? null) ? $theme['health'] : bms_public_theme_package_health($theme);
    $errors = is_array($health['errors'] ?? null) ? $health['errors'] : [];
    if (!$errors) {
        return '';
    }
    return 'The selected theme is not safe to activate: ' . implode(' ', $errors);
}

/** The settings a theme.json declares, each with its texts at a length the page and the database hold, cut between letters. */
function bms_normalize_theme_settings_schema(array $rawSettings): array
{
    $cut = static fn(mixed $text, int $length): string => bms_text_substr(trim((string)$text), 0, $length);
    $schema = [];
    foreach ($rawSettings as $rawKey => $definition) {
        if (!is_array($definition)) {
            continue;
        }

        $keySource = is_string($rawKey) ? $rawKey : (string)($definition['key'] ?? '');
        $key = bms_theme_setting_key($keySource);
        if ($key === '') {
            continue;
        }

        $type = strtolower(trim((string)($definition['type'] ?? 'text')));
        if (!in_array($type, ['text', 'textarea', 'checkbox', 'select'], true)) {
            $type = 'text';
        }

        $options = [];
        if ($type === 'select' && is_array($definition['options'] ?? null)) {
            foreach ($definition['options'] as $optionKey => $optionLabel) {
                $value = is_string($optionKey) ? $optionKey : (string)$optionLabel;
                $value = $cut($value, 120);
                $label = $cut($optionLabel, 120);
                if ($value !== '' && $label !== '') {
                    $options[$value] = $label;
                }
            }
            if (!$options) {
                $type = 'text';
            }
        }

        $default = $definition['default'] ?? ($type === 'checkbox' ? '0' : '');
        if ($type === 'checkbox') {
            $default = !empty($default) && (string)$default !== '0' ? '1' : '0';
        } elseif ($type === 'select') {
            // An option's value is cut above, so its default is too.
            $default = array_key_exists((string)$default, $options) ? (string)$default : $cut($default, 120);
            if (!array_key_exists($default, $options)) {
                $default = (string)array_key_first($options);
            }
        } else {
            $default = $cut($default, $type === 'textarea' ? 1000 : 255);
        }

        $schema[$key] = [
            'key' => $key,
            'type' => $type,
            'label' => $cut($definition['label'] ?? ucwords(str_replace('_', ' ', $key)), 120),
            'description' => $cut($definition['description'] ?? '', 255),
            'default' => $default,
            'options' => $options,
        ];
    }

    return $schema;
}

function bms_read_theme_manifest_file(string $manifestPath, ?string $expectedSlug = null): ?array
{
    if (!is_file($manifestPath)) {
        return null;
    }

    $decoded = json_decode((string)file_get_contents($manifestPath), true);
    if (!is_array($decoded)) {
        return null;
    }

    $manifestSlug = bms_theme_slug_or_empty((string)($decoded['slug'] ?? ''));
    if ($manifestSlug === '') {
        return null;
    }

    $expected = $expectedSlug !== null ? bms_theme_slug_or_empty($expectedSlug) : $manifestSlug;
    if ($expected === '' || $manifestSlug !== $expected) {
        return null;
    }

    $decoded['slug'] = $manifestSlug;
    // What it leaves out stays blank, and Theme Health says so. A theme without a name goes by its slug.
    $decoded['not_given'] = [];
    foreach (['name', 'version', 'author', 'description'] as $field) {
        $decoded[$field] = is_scalar($decoded[$field] ?? null) ? trim((string)$decoded[$field]) : '';
        if ($decoded[$field] === '') {
            $decoded['not_given'][] = $field;
        }
    }
    $decoded['name'] = $decoded['name'] !== '' ? $decoded['name'] : $manifestSlug;
    $decoded['manifest_errors'] = array_values(array_unique(array_merge(
        bms_theme_manifest_asset_errors($decoded),
        bms_theme_layout_manifest_errors($decoded)
    )));
    $decoded['screenshot'] = bms_theme_asset_reference((string)($decoded['screenshot'] ?? ''));
    $decoded['supports'] = is_array($decoded['supports'] ?? null) ? $decoded['supports'] : [];
    $decoded['assets'] = is_array($decoded['assets'] ?? null) ? bms_normalize_theme_assets($decoded['assets']) : ['css' => [], 'images' => [], 'fonts' => []];
    $decoded['settings'] = is_array($decoded['settings'] ?? null) ? bms_normalize_theme_settings_schema($decoded['settings']) : [];
    $layoutManifest = bms_normalize_theme_layout_manifest($decoded);
    $decoded['layout_schema'] = $layoutManifest['layout_schema'];
    $decoded['layouts'] = $layoutManifest['layouts'];
    $decoded['layout_aware'] = $layoutManifest['layout_aware'];

    return $decoded;
}

function bms_read_theme_manifest(string $slug): ?array
{
    $slug = bms_theme_slug($slug);
    return bms_read_theme_manifest_file(bms_themes_path($slug . '/theme.json'), $slug);
}

function bms_public_theme_retired_bundled_slugs(): array
{
    return ['profile-editorial', 'profile-split'];
}

function bms_public_theme_is_retired_bundled_manifest(array $theme): bool
{
    $slug = bms_theme_slug_or_empty((string)($theme['slug'] ?? ''));
    if ($slug === '' || !in_array($slug, bms_public_theme_retired_bundled_slugs(), true)) {
        return false;
    }
    return strtolower(trim((string)($theme['package'] ?? ''))) === 'bundled-declarative-proof-theme';
}

/**
 * Retire old package-owned proof themes left behind by an upgrader that was
 * loaded before v0.5.110 knew those themes were being removed. Only the exact
 * former Bonumark package marker is eligible. A custom theme using the same
 * slug is never treated as a retired bundled leftover.
 */
function bms_public_theme_cleanup_retired_bundled_leftovers(): array
{
    static $ran = false;
    if ($ran) {
        return [];
    }
    $ran = true;

    $removed = [];
    foreach (bms_public_theme_retired_bundled_slugs() as $slug) {
        $privatePath = bms_themes_path($slug);
        $manifest = bms_read_theme_manifest_file($privatePath . '/theme.json', $slug);
        if (!is_array($manifest) || !bms_public_theme_is_retired_bundled_manifest($manifest)) {
            continue;
        }

        if (function_exists('bms_set_setting')
            && (string)bms_setting_or_config('active_public_theme') === $slug) {
            try {
                bms_set_setting('active_public_theme', 'default');
            } catch (Throwable $e) {
                bms_log_admin_exception('retired-bundled-theme-active-reset', $e);
            }
        }

        foreach ([
            [$privatePath, bms_themes_path(), 'retired bundled theme'],
            [bms_public_theme_asset_path($slug), bms_public_theme_asset_path(), 'retired bundled theme assets'],
        ] as [$target, $root, $label]) {
            if (!is_dir($target)) {
                continue;
            }
            try {
                bms_public_theme_delete_directory_tree($target, $root, $label);
                $removed[] = $target;
            } catch (Throwable $e) {
                bms_log_admin_exception('retired-bundled-theme-cleanup', $e);
            }
        }

        bms_delete_setting_record(bms_public_theme_settings_storage_key($slug));
        bms_public_theme_files_changed();
    }

    return $removed;
}

function bms_public_theme_discovery_issues(): array
{
    $issues = [];
    $root = bms_themes_path();
    if (!is_dir($root)) {
        return $issues;
    }

    foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $entry) {
        $path = $root . '/' . $entry;
        if (!is_dir($path)) {
            continue;
        }
        $slug = bms_theme_slug($entry);
        if ($slug !== $entry) {
            $issues[] = [
                'slug' => $entry,
                'message' => 'Theme folder name contains unsupported characters. Use lowercase letters, numbers, hyphens, or underscores.',
            ];
            continue;
        }
        $manifestPath = $path . '/theme.json';
        if (!is_file($manifestPath)) {
            // One that is listed, or whose folder gives no list, is there and can't be read.
            $issues[] = [
                'slug' => $entry,
                'message' => in_array('theme.json', @scandir($path) ?: ['theme.json'], true)
                    ? 'The folder ' . bms_site_path_label($path) . ' can\'t be read. Give PHP the right to read it.'
                    : 'Missing theme.json manifest.',
            ];
            continue;
        }
        $decoded = json_decode((string)file_get_contents($manifestPath), true);
        if (!is_array($decoded)) {
            $issues[] = [
                'slug' => $entry,
                'message' => 'theme.json is not valid JSON.',
            ];
            continue;
        }
        $manifestSlug = bms_theme_slug_or_empty((string)($decoded['slug'] ?? ''));
        if ($manifestSlug === '') {
            $issues[] = [
                'slug' => $entry,
                'message' => 'theme.json is missing a valid slug.',
            ];
            continue;
        }
        if ($manifestSlug !== $slug) {
            $issues[] = [
                'slug' => $entry,
                'message' => 'theme.json slug does not match the theme folder name.',
            ];
        }
    }

    return $issues;
}

/**
 * The installed themes, by slug, each with what Theme Health finds. A page
 * asks for them many times and looks through their files once: the answer
 * stands for the request, until the request itself changes a theme's files
 * (bms_public_theme_files_changed()). Which theme is the active one is a
 * setting, read each time (bms_active_public_theme_slug()).
 */
function bms_public_theme_packages(): array
{
    bms_public_theme_cleanup_retired_bundled_leftovers();
    return $GLOBALS['bms_public_theme_files_read']['packages'] ??= bms_public_theme_read_packages();
}

/**
 * Forget what this request has read of the themes' files. Whatever changes
 * them says so: an install or an update, a delete, and the clean-up of
 * retired themes.
 */
function bms_public_theme_files_changed(): void
{
    unset($GLOBALS['bms_public_theme_files_read']);
    clearstatcache();
}

function bms_public_theme_read_packages(): array
{
    $themes = [];
    $root = bms_themes_path();
    if (is_dir($root)) {
        foreach (array_diff(scandir($root) ?: [], ['.', '..']) as $entry) {
            $slug = bms_theme_slug($entry);
            if ($slug !== $entry || !is_dir($root . '/' . $entry)) {
                continue;
            }
            $manifest = bms_read_theme_manifest($slug);
            if ($manifest !== null && !bms_public_theme_is_retired_bundled_manifest($manifest)) {
                $manifest['health'] = bms_public_theme_package_health($manifest);
                $themes[$slug] = $manifest;
            }
        }
    }

    if (!isset($themes['default'])) {
        $themes['default'] = [
            'slug' => 'default',
            'name' => 'Midnight Ledger',
            'version' => '1.0.0',
            'author' => 'Bonumark',
            'description' => 'The default Bonumark Stream public theme, a restrained dark editorial design for readable short-form publishing.',
            'screenshot' => '',
            'supports' => ['profiles' => true, 'comments' => true, 'avatars' => true, 'media' => true],
            'assets' => ['css' => [], 'images' => [], 'fonts' => []],
            'settings' => [],
        ];
        $themes['default']['health'] = bms_public_theme_package_health($themes['default']);
    }

    ksort($themes);
    return $themes;
}

function bms_active_public_theme_slug(): string
{
    $configured = (string)bms_setting_or_config('active_public_theme');
    $slug = bms_theme_slug($configured);
    $themes = bms_public_theme_packages();
    if (isset($themes[$slug]) && bms_public_theme_can_activate($themes[$slug])) {
        return $slug;
    }
    if (isset($themes['default']) && bms_public_theme_can_activate($themes['default'])) {
        return 'default';
    }
    return 'default';
}

function bms_active_public_theme(): array
{
    $themes = bms_public_theme_packages();
    $slug = bms_active_public_theme_slug();
    return $themes[$slug] ?? $themes['default'] ?? reset($themes);
}

/**
 * The theme chosen in Admin while the site can't use it and shows Midnight
 * Ledger in its place: its name, and what Theme Health finds wrong with it.
 * Null while the chosen theme is the active one.
 *
 * @return array{name:string,errors:list<string>}|null
 */
function bms_public_theme_not_loaded(): ?array
{
    $chosen = bms_theme_slug((string)bms_setting_or_config('active_public_theme'));
    if ($chosen === bms_active_public_theme_slug()) {
        return null;
    }
    $theme = bms_public_theme_packages()[$chosen] ?? null;
    return $theme === null
        ? ['name' => $chosen, 'errors' => ['Its folder, ' . bms_site_path_label(bms_themes_path($chosen)) . ', or its theme.json is missing or can\'t be read.']]
        : ['name' => (string)$theme['name'], 'errors' => array_values((array)($theme['health']['errors'] ?? []))];
}

function bms_public_theme_asset_url(string $assetPath, ?string $slug = null): string
{
    $assetPath = trim(str_replace('\\', '/', $assetPath));
    $assetPath = ltrim($assetPath, '/');
    if ($assetPath === '' || preg_match('#(^|/)\.\.(/|$)#', $assetPath) === 1) {
        return '';
    }

    $themeSlug = bms_theme_slug($slug ?? bms_active_public_theme_slug());
    $url = bms_url_path('assets/themes/' . $themeSlug . '/' . $assetPath);
    // Browsers keep theme files for a year under their address, so the
    // address carries a fingerprint of the file's bytes: it changes when the
    // file changes, and only then, whatever the theme's version says.
    $fingerprint = bms_public_theme_asset_fingerprint($themeSlug, $assetPath);
    if ($fingerprint !== '') {
        return $url . (str_contains($url, '?') ? '&' : '?') . 'h=' . $fingerprint;
    }
    // A declared file that is missing (Theme Health reports it).
    $theme = bms_read_theme_manifest($themeSlug);
    $revision = trim((string)($theme['version'] ?? ''));
    if ($revision === '') {
        $revision = bms_version();
    }
    return $url . (str_contains($url, '?') ? '&' : '?') . 'v=' . rawurlencode($revision);
}

/** The first 16 hex digits of the SHA-256 of a theme's public asset file, or '' when there is no such file. */
function bms_public_theme_asset_fingerprint(string $themeSlug, string $assetPath): string
{
    $file = bms_public_theme_asset_path($themeSlug . '/' . $assetPath);
    return $GLOBALS['bms_public_theme_files_read']['fingerprints'][$file] ??= is_file($file) && is_readable($file) ? substr((string)hash_file('sha256', $file), 0, 16) : '';
}

function bms_public_theme_screenshot_url(array|string|null $theme = null): string
{
    if (is_string($theme)) {
        $theme = bms_read_theme_manifest($theme);
    }
    if (!is_array($theme)) {
        $theme = bms_active_public_theme();
    }

    $screenshot = (string)($theme['screenshot'] ?? '');
    if ($screenshot === '') {
        return '';
    }

    return bms_public_theme_asset_url($screenshot, (string)($theme['slug'] ?? bms_active_public_theme_slug()));
}

function bms_public_theme_settings_schema(?string $slug = null): array
{
    $theme = $slug !== null ? bms_read_theme_manifest($slug) : bms_active_public_theme();
    if (!is_array($theme)) {
        return [];
    }
    return is_array($theme['settings'] ?? null) ? $theme['settings'] : [];
}

function bms_public_theme_settings_storage_key(string $slug): string
{
    return 'public_theme_settings_' . bms_theme_slug($slug);
}

function bms_sanitize_public_theme_setting_value(array $definition, mixed $value): string
{
    $type = (string)($definition['type'] ?? 'text');
    if ($type === 'checkbox') {
        return !empty($value) && (string)$value !== '0' ? '1' : '0';
    }

    if ($type === 'select') {
        $value = (string)$value;
        $options = is_array($definition['options'] ?? null) ? $definition['options'] : [];
        if (!array_key_exists($value, $options)) {
            // Versions through v0.8.11 cut an option at 120 bytes, and stored it so.
            foreach (strlen($value) === 120 ? array_keys($options) : [] as $option) {
                if (str_starts_with((string)$option, $value)) {
                    return (string)$option;
                }
            }
            return (string)($definition['default'] ?? '');
        }
        return $value;
    }

    return bms_text_substr(trim((string)$value), 0, $type === 'textarea' ? 1000 : 255);
}

function bms_default_public_theme_settings(?string $slug = null): array
{
    $defaults = [];
    foreach (bms_public_theme_settings_schema($slug) as $key => $definition) {
        $defaults[$key] = (string)($definition['default'] ?? '');
    }
    return $defaults;
}

function bms_public_theme_settings(?string $slug = null): array
{
    $slug = bms_theme_slug($slug ?? bms_active_public_theme_slug());
    $schema = bms_public_theme_settings_schema($slug);
    $values = bms_default_public_theme_settings($slug);
    if (!$schema) {
        return $values;
    }

    $storedRaw = (string)bms_setting_or_config(bms_public_theme_settings_storage_key($slug), '');
    $stored = json_decode($storedRaw, true);
    if (is_array($stored)) {
        foreach ($schema as $key => $definition) {
            if (array_key_exists($key, $stored)) {
                $values[$key] = bms_sanitize_public_theme_setting_value($definition, $stored[$key]);
            }
        }
    }

    return $values;
}

function bms_save_public_theme_settings(string $slug, array $rawSettings): void
{
    require_once __DIR__ . '/database.php';
    $slug = bms_theme_slug($slug);
    $schema = bms_public_theme_settings_schema($slug);
    $values = [];
    $readable = true;
    foreach ($schema as $key => $definition) {
        if (array_key_exists($key, $rawSettings)) {
            $rawValue = is_scalar($rawSettings[$key]) ? $rawSettings[$key] : '';
        } elseif (($definition['type'] ?? '') === 'checkbox') {
            $rawValue = '0';
        } else {
            $rawValue = $definition['default'] ?? '';
        }
        // Some versions of PHP cut such text with a "?" in it, others leave it as it is.
        $readable = $readable && preg_match('//u', (string)$rawValue) === 1;
        $values[$key] = bms_sanitize_public_theme_setting_value($definition, $rawValue);
    }

    $encoded = json_encode($values, JSON_UNESCAPED_SLASHES);
    if (!$readable || !is_string($encoded)) {
        throw new RuntimeException('Theme settings were not saved because one of them holds text that is not UTF-8. The settings are as they were.');
    }
    bms_set_setting(bms_public_theme_settings_storage_key($slug), $encoded);
}

function bms_public_theme_supports_list(array $theme): array
{
    $supports = is_array($theme['supports'] ?? null) ? $theme['supports'] : [];
    $labels = [];
    foreach ($supports as $key => $enabled) {
        if (!$enabled) {
            continue;
        }
        $labelKey = strtolower((string)$key);
        $label = match ($labelKey) {
            'rss' => 'RSS',
            'theme_settings' => 'Theme Settings',
            default => ucwords(str_replace(['_', '-'], ' ', (string)$key)),
        };
        if ($label !== '') {
            $labels[] = $label;
        }
    }
    sort($labels);
    return $labels;
}


function bms_public_theme_bundled_slugs(): array
{
    return ['default'];
}

function bms_public_theme_is_bundled(string $slug): bool
{
    return in_array(bms_theme_slug($slug), bms_public_theme_bundled_slugs(), true);
}

function bms_public_theme_delete_status(string $slug): array
{
    $slug = bms_theme_slug_or_empty($slug);
    $packages = bms_public_theme_packages();
    $active = bms_active_public_theme_slug();
    $privatePath = $slug !== '' ? bms_themes_path($slug) : '';
    $publicAssetPath = $slug !== '' ? bms_public_theme_asset_path($slug) : '';

    $errors = [];
    if ($slug === '') {
        $errors[] = 'Invalid theme slug.';
    }
    if ($slug !== '' && !isset($packages[$slug]) && !is_dir($privatePath)) {
        $errors[] = 'Theme does not exist.';
    }
    if ($slug === $active) {
        $errors[] = 'The active theme cannot be deleted. Activate another valid theme first.';
    }
    if (bms_public_theme_is_bundled($slug)) {
        $errors[] = 'Protected themes cannot be deleted.';
    }

    return [
        'slug' => $slug,
        'can_delete' => empty($errors),
        'errors' => $errors,
        'private_path' => $privatePath,
        'public_asset_path' => $publicAssetPath,
    ];
}

function bms_public_theme_delete_error(string $slug): string
{
    $status = bms_public_theme_delete_status($slug);
    $errors = is_array($status['errors'] ?? null) ? $status['errors'] : [];
    return $errors ? implode(' ', $errors) : 'Theme cannot be deleted.';
}

function bms_public_theme_assert_safe_delete_target(string $target, string $root, string $label): void
{
    if (!is_dir($target)) {
        return;
    }

    $rootReal = realpath($root);
    $targetReal = realpath($target);
    if ($rootReal === false || $targetReal === false) {
        throw new RuntimeException('Could not resolve ' . $label . ' path safely.');
    }

    $rootReal = rtrim(str_replace('\\', '/', $rootReal), '/');
    $targetReal = rtrim(str_replace('\\', '/', $targetReal), '/');
    if ($targetReal === $rootReal || !str_starts_with($targetReal . '/', $rootReal . '/')) {
        throw new RuntimeException('Refusing to delete unsafe ' . $label . ' path.');
    }
}


function bms_public_theme_delete_directory_tree(string $dir, string $root, string $label): void
{
    if (!is_dir($dir)) {
        return;
    }

    bms_public_theme_assert_safe_delete_target($dir, $root, $label);
    foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $item) {
        $path = $dir . '/' . $item;
        if (is_link($path) || is_file($path)) {
            if (!unlink($path)) {
                throw new RuntimeException('Could not delete ' . $label . ' file: ' . $item);
            }
            continue;
        }
        if (is_dir($path)) {
            bms_public_theme_delete_directory_tree($path, $root, $label);
            continue;
        }
        if (file_exists($path) && !unlink($path)) {
            throw new RuntimeException('Could not delete ' . $label . ' item: ' . $item);
        }
    }

    if (!rmdir($dir)) {
        throw new RuntimeException('Could not remove ' . $label . ' directory.');
    }
}

function bms_delete_setting_record(string $key): void
{
    if (!bms_is_installed() || !function_exists('bms_db') || !function_exists('bms_table')) {
        return;
    }

    try {
        $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('settings') . ' WHERE setting_key = :setting_key');
        $stmt->execute(['setting_key' => $key]);
    } catch (Throwable $e) {
        // Deleting theme files is the important operation. A stale settings row is harmless.
    }
}

function bms_delete_public_theme(string $slug): array
{
    $status = bms_public_theme_delete_status($slug);
    if (empty($status['can_delete'])) {
        throw new RuntimeException(bms_public_theme_delete_error($slug));
    }

    $slug = (string)$status['slug'];
    $privatePath = (string)$status['private_path'];
    $publicAssetPath = (string)$status['public_asset_path'];
    $deleted = [];

    try {
        if (is_dir($privatePath)) {
            bms_public_theme_delete_directory_tree($privatePath, bms_themes_path(), 'theme');
            $deleted[] = '_bonumark_stream/themes/' . $slug;
        }

        if (is_dir($publicAssetPath)) {
            bms_public_theme_delete_directory_tree($publicAssetPath, bms_public_theme_asset_path(), 'theme assets');
            $deleted[] = 'assets/themes/' . $slug;
        }
    } finally {
        bms_public_theme_files_changed();
    }

    bms_delete_setting_record(bms_public_theme_settings_storage_key($slug));

    return [
        'slug' => $slug,
        'deleted' => $deleted,
    ];
}


function bms_public_theme_asset_inventory(array $theme): array
{
    $slug = bms_theme_slug((string)($theme['slug'] ?? 'default'));
    $rows = [];
    $assets = is_array($theme['assets'] ?? null) ? $theme['assets'] : ['css' => [], 'images' => [], 'fonts' => []];
    foreach (['css', 'images', 'fonts'] as $type) {
        foreach ((array)($assets[$type] ?? []) as $asset) {
            $asset = bms_theme_asset_reference((string)$asset);
            if ($asset === '') {
                continue;
            }
            $rows[] = [
                'type' => bms_theme_asset_group_label($type),
                'file' => $asset,
                'exists' => is_file(bms_public_theme_asset_file_path($slug, $asset)),
                'url' => bms_public_theme_asset_url($asset, $slug),
            ];
        }
    }

    $screenshot = bms_theme_asset_reference((string)($theme['screenshot'] ?? ''));
    if ($screenshot !== '') {
        $rows[] = [
            'type' => 'Screenshot',
            'file' => $screenshot,
            'exists' => is_file(bms_public_theme_asset_file_path($slug, $screenshot)),
            'url' => bms_public_theme_asset_url($screenshot, $slug),
        ];
    }

    return $rows;
}

function bms_public_theme_layout_inventory(array $theme): array
{
    $slug = bms_theme_slug((string)($theme['slug'] ?? 'default'));
    $rows = [];
    foreach ((array)($theme['layouts'] ?? []) as $surface => $reference) {
        $surface = strtolower(trim((string)$surface));
        $reference = bms_theme_layout_reference((string)$reference);
        if ($surface === '' || $reference === '') {
            continue;
        }
        $rows[] = [
            'surface' => $surface,
            'label' => bms_theme_layout_surface_label($surface),
            'file' => $reference,
            'exists' => is_file(bms_themes_path($slug . '/' . $reference)),
        ];
    }
    return $rows;
}

function bms_public_theme_status_class(array $theme): string
{
    $health = is_array($theme['health'] ?? null) ? $theme['health'] : bms_public_theme_package_health($theme);
    if (empty($health['valid'])) {
        return 'needs-attention';
    }
    $warnings = is_array($health['warnings'] ?? null) ? $health['warnings'] : [];
    return $warnings ? 'warning' : 'ready';
}

function bms_activate_public_theme(string $slug): array
{
    require_once __DIR__ . '/database.php';
    $slug = bms_theme_slug($slug);
    $packages = bms_public_theme_packages();
    if (!isset($packages[$slug])) {
        throw new RuntimeException('Theme does not exist.');
    }
    if (!bms_public_theme_can_activate($packages[$slug])) {
        throw new RuntimeException(bms_public_theme_activation_error($packages[$slug]));
    }

    bms_set_setting('active_public_theme', $slug);
    return $packages[$slug];
}

function bms_public_theme_manager_summary(array $theme): array
{
    $health = is_array($theme['health'] ?? null) ? $theme['health'] : bms_public_theme_package_health($theme);
    $errors = is_array($health['errors'] ?? null) ? $health['errors'] : [];
    $warnings = is_array($health['warnings'] ?? null) ? $health['warnings'] : [];
    $assets = bms_public_theme_asset_inventory($theme);
    $layouts = bms_public_theme_layout_inventory($theme);
    $layoutSurfaces = bms_theme_layout_declared_surfaces($theme);

    return [
        'valid' => !empty($health['valid']),
        'label' => (string)($health['label'] ?? (!empty($health['valid']) ? 'Ready' : 'Needs attention')),
        'status_class' => bms_public_theme_status_class($theme),
        'errors' => $errors,
        'warnings' => $warnings,
        'asset_total' => count($assets),
        'asset_missing' => count(array_filter($assets, static fn($row) => empty($row['exists']))),
        'setting_total' => count((array)($theme['settings'] ?? [])),
        'support_total' => count(bms_public_theme_supports_list($theme)),
        'renderer' => bms_theme_layout_renderer_label($theme),
        'layout_aware' => !empty($theme['layout_aware']),
        'layout_schema' => $theme['layout_schema'] ?? null,
        'layout_total' => count($layouts),
        'layout_surfaces' => $layoutSurfaces,
    ];
}

function bms_public_theme_stylesheet_links(): string
{
    $theme = bms_active_public_theme();
    $css = $theme['assets']['css'] ?? [];
    if (!is_array($css)) {
        return '';
    }

    $links = '';
    foreach ($css as $asset) {
        $url = bms_public_theme_asset_url((string)$asset, (string)$theme['slug']);
        if ($url !== '') {
            $links .= '  <link rel="stylesheet" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">' . "\n";
        }
    }
    return $links;
}

function bms_public_theme_script_tags(): string
{
    // Presentation themes cannot ship JavaScript. Public behavior belongs to
    // Bonumark Stream core assets such as assets/stream.js.
    return '';
}

function bms_public_theme_template_path(string $template, ?string $slug = null): string
{
    $template = strtolower(trim($template));
    $template = preg_replace('/[^a-z0-9_-]+/', '-', $template) ?? '';
    $template = trim($template, '-_');
    $template = $template !== '' ? $template : 'layout';
    $coreView = bms_theme_slug($slug ?? 'default');
    return bms_root_path('app/views/' . $coreView . '/templates/' . $template . '.php');
}

function bms_public_head_has_favicon_tags(string $headHtml): bool
{
    return preg_match('/<link\s+[^>]*rel=["\']?(?:shortcut\s+)?icon(?:["\']|\s|>)/i', $headHtml) === 1
        || preg_match('/<link\s+[^>]*rel=["\']?apple-touch-icon(?:["\']|\s|>)/i', $headHtml) === 1;
}

function bms_inject_public_favicon_tags(string $html): string
{
    if ($html === '' || !function_exists('bms_site_favicon_tags')) {
        return $html;
    }

    $faviconTags = bms_site_favicon_tags();
    if (trim($faviconTags) === '') {
        return $html;
    }

    if (preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html, $matches) !== 1) {
        return $html;
    }

    $headHtml = (string)($matches[1] ?? '');
    if (bms_public_head_has_favicon_tags($headHtml)) {
        return $html;
    }

    return bms_html_replace_text('/<\/head>/i', rtrim($faviconTags) . "\n</head>", $html);
}


/**
 * $html with the first tag $pattern matches replaced by $replacement, or with
 * $replacement added before </head> when none does. $replacement is taken as
 * it is, page text and all (bms_html_replace_text()).
 */
function bms_public_head_replace_or_add_tag(string $html, string $pattern, string $replacement): string
{
    if (preg_match($pattern, $html) === 1) {
        return bms_html_replace_text($pattern, $replacement, $html);
    }

    return bms_html_replace_text('/<\/head>/i', $replacement . "\n</head>", $html);
}

function bms_inject_public_seo_head(string $html, array $data): string
{
    if ($html === '' || preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html) !== 1) {
        return $html;
    }

    $documentTitle = trim((string)($data['seo_document_title'] ?? ''));
    $socialTitle = trim((string)($data['seo_social_title'] ?? ''));
    if ($documentTitle === '') {
        $documentTitle = bms_seo_document_title((string)($data['title'] ?? $data['page_title'] ?? ''));
    }
    if ($socialTitle === '') {
        $socialTitle = $documentTitle;
    }

    if ($documentTitle !== '') {
        $safeTitle = htmlspecialchars($documentTitle, ENT_QUOTES, 'UTF-8');
        if (preg_match('/<title\b[^>]*>.*?<\/title>/is', $html) === 1) {
            $html = bms_html_replace_text('/<title\b[^>]*>.*?<\/title>/is', '<title>' . $safeTitle . '</title>', $html);
        } else {
            $html = preg_replace_callback('/<head\b([^>]*)>/i', static fn(array $head): string => '<head' . $head[1] . '>' . "\n  <title>" . $safeTitle . '</title>', $html, 1) ?? $html;
        }
    }

    if ($socialTitle !== '') {
        $safeSocialTitle = htmlspecialchars($socialTitle, ENT_QUOTES, 'UTF-8');
        $html = bms_public_head_replace_or_add_tag(
            $html,
            '/<meta\s+[^>]*property=["\']og:title["\'][^>]*>/i',
            '<meta property="og:title" content="' . $safeSocialTitle . '">'
        );
        $html = bms_public_head_replace_or_add_tag(
            $html,
            '/<meta\s+[^>]*name=["\']twitter:title["\'][^>]*>/i',
            '<meta name="twitter:title" content="' . $safeSocialTitle . '">'
        );
    }

    return $html;
}


function bms_inject_profile_identity_metadata_head(string $html, array $data): string
{
    $metadata = is_array($data['profile_metadata'] ?? null) ? $data['profile_metadata'] : [];
    if (!$metadata || $html === '' || preg_match('/<head\b[^>]*>(.*?)<\/head>/is', $html) !== 1) {
        return $html;
    }

    $description = trim((string)($metadata['description'] ?? $data['description'] ?? ''));
    $canonical = trim((string)($metadata['canonical'] ?? $data['canonical'] ?? ''));
    $ogType = trim((string)($metadata['og_type'] ?? 'profile')) ?: 'profile';
    $siteName = trim((string)($data['site_name'] ?? ''));
    $username = trim((string)($metadata['username'] ?? ''));
    $authorName = trim((string)($metadata['author_name'] ?? ''));
    $imageUrl = trim((string)($metadata['image_url'] ?? ''));
    $imageAlt = trim((string)($metadata['image_alt'] ?? ''));
    $twitterCard = trim((string)($metadata['twitter_card'] ?? '')) ?: ($imageUrl !== '' ? 'summary_large_image' : 'summary');
    $robots = trim((string)($metadata['robots'] ?? ''));

    if ($description !== '') {
        $safe = htmlspecialchars($description, ENT_QUOTES, 'UTF-8');
        $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*name=["\']description["\'][^>]*>/i', '<meta name="description" content="' . $safe . '">');
        $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*property=["\']og:description["\'][^>]*>/i', '<meta property="og:description" content="' . $safe . '">');
        $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*name=["\']twitter:description["\'][^>]*>/i', '<meta name="twitter:description" content="' . $safe . '">');
    }

    if ($canonical !== '') {
        $safe = htmlspecialchars($canonical, ENT_QUOTES, 'UTF-8');
        $html = bms_public_head_replace_or_add_tag($html, '/<link\s+[^>]*rel=["\']canonical["\'][^>]*>/i', '<link rel="canonical" href="' . $safe . '">');
        $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*property=["\']og:url["\'][^>]*>/i', '<meta property="og:url" content="' . $safe . '">');
    }

    $html = bms_public_head_replace_or_add_tag(
        $html,
        '/<meta\s+[^>]*property=["\']og:type["\'][^>]*>/i',
        '<meta property="og:type" content="' . htmlspecialchars($ogType, ENT_QUOTES, 'UTF-8') . '">'
    );
    $html = bms_public_head_replace_or_add_tag(
        $html,
        '/<meta\s+[^>]*name=["\']twitter:card["\'][^>]*>/i',
        '<meta name="twitter:card" content="' . htmlspecialchars($twitterCard, ENT_QUOTES, 'UTF-8') . '">'
    );

    if ($siteName !== '') {
        $html = bms_public_head_replace_or_add_tag(
            $html,
            '/<meta\s+[^>]*property=["\']og:site_name["\'][^>]*>/i',
            '<meta property="og:site_name" content="' . htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') . '">'
        );
    }
    if ($username !== '') {
        $html = bms_public_head_replace_or_add_tag(
            $html,
            '/<meta\s+[^>]*property=["\']profile:username["\'][^>]*>/i',
            '<meta property="profile:username" content="' . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . '">'
        );
    }
    if ($authorName !== '') {
        $html = bms_public_head_replace_or_add_tag(
            $html,
            '/<meta\s+[^>]*name=["\']author["\'][^>]*>/i',
            '<meta name="author" content="' . htmlspecialchars($authorName, ENT_QUOTES, 'UTF-8') . '">'
        );
    }

    if ($imageUrl !== '') {
        $safeImage = htmlspecialchars($imageUrl, ENT_QUOTES, 'UTF-8');
        $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*property=["\']og:image["\'][^>]*>/i', '<meta property="og:image" content="' . $safeImage . '">');
        $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*name=["\']twitter:image["\'][^>]*>/i', '<meta name="twitter:image" content="' . $safeImage . '">');
        if ($imageAlt !== '') {
            $safeAlt = htmlspecialchars($imageAlt, ENT_QUOTES, 'UTF-8');
            $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*property=["\']og:image:alt["\'][^>]*>/i', '<meta property="og:image:alt" content="' . $safeAlt . '">');
            $html = bms_public_head_replace_or_add_tag($html, '/<meta\s+[^>]*name=["\']twitter:image:alt["\'][^>]*>/i', '<meta name="twitter:image:alt" content="' . $safeAlt . '">');
        }
    }

    if ($robots !== '') {
        $html = bms_public_head_replace_or_add_tag(
            $html,
            '/<meta\s+[^>]*name=["\']robots["\'][^>]*>/i',
            '<meta name="robots" content="' . htmlspecialchars($robots, ENT_QUOTES, 'UTF-8') . '">'
        );
    }

    $structured = is_array($metadata['structured_data'] ?? null) ? $metadata['structured_data'] : [];
    $html = preg_replace('/\s*<script\b[^>]*data-bonumark-profile-metadata[^>]*>.*?<\/script>/is', '', $html) ?? $html;
    if ($structured) {
        $json = json_encode($structured, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
        if (is_string($json) && $json !== '') {
            $script = '<script type="application/ld+json" data-bonumark-profile-metadata>' . $json . '</script>';
            $html = bms_html_replace_text('/<\/head>/i', '  ' . $script . "\n</head>", $html);
        }
    }

    return $html;
}

function bms_render_public_theme_template(string $template, array $data = []): ?string
{
    $template = bms_theme_template_reference($template);
    if ($template === '') {
        $template = 'layout';
    }

    $activeTheme = bms_active_public_theme();
    $activeSlug = bms_theme_slug((string)($activeTheme['slug'] ?? bms_active_public_theme_slug()));
    $coreView = bms_public_theme_core_view_slug($activeTheme);
    $path = bms_public_theme_template_path($template, $coreView);

    if (!is_file($path)) {
        $fallbackPath = bms_public_theme_template_path($template, 'default');
        if (is_file($fallbackPath)) {
            $path = $fallbackPath;
            $coreView = 'default';
        }
    }

    if (!is_file($path)) {
        throw new RuntimeException('Bonumark Stream core is missing required render file: app/views/' . $coreView . '/templates/' . $template . '.php');
    }

    $data['theme'] = $data['theme'] ?? $activeTheme;
    $data['theme_settings'] = $data['theme_settings'] ?? bms_public_theme_settings($activeSlug);
    $data['theme_core_view'] = $data['theme_core_view'] ?? $coreView;
    $data['favicon_tags'] = $data['favicon_tags'] ?? (function_exists('bms_site_favicon_tags') ? bms_site_favicon_tags() : '');
    $data['pwa_tags'] = $data['pwa_tags'] ?? bms_pwa_meta_tags();
    // assets/stream.js uses what assets/shared.js defines: a document that
    // loads it loads assets/shared.js first. Its element names the address
    // of the owner's tools, assets/stream-owner.js, which it loads only when
    // the page shows one of them.
    if ((string)($data['script_url'] ?? '') !== '' && !isset($data['shared_script_url'])) {
        $data['shared_script_url'] = bms_asset_url('assets/shared.js');
    }
    if ((string)($data['script_url'] ?? '') !== '' && !isset($data['owner_script_url'])) {
        $data['owner_script_url'] = bms_asset_url('assets/stream-owner.js');
    }
    $privateSurface = !empty($data['private_surface']);
    if (!$privateSurface) {
        $data = bms_public_seo_view_data($template, $data);
    }

    $bms_theme_data = $data;
    ob_start();
    include $path;
    $html = (string)ob_get_clean();
    if (!$privateSurface) {
        $html = bms_inject_public_seo_head($html, $data);
    }
    if ($template === 'profile') {
        $html = bms_inject_profile_identity_metadata_head($html, $data);
    }
    $html = bms_inject_public_favicon_tags($html);
    $html = bms_inject_public_pwa_tags($html);
    return !$privateSurface && function_exists('bms_inject_public_analytics_script') ? bms_inject_public_analytics_script($html) : $html;
}
