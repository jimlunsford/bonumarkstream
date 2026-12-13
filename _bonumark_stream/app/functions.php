<?php

function bms_public_preview_mode(): bool
{
    return !empty($GLOBALS['bms_public_preview_mode']);
}

function bms_with_public_preview_mode(callable $callback): mixed
{
    $previous = !empty($GLOBALS['bms_public_preview_mode']);
    $GLOBALS['bms_public_preview_mode'] = true;
    try {
        return $callback();
    } finally {
        $GLOBALS['bms_public_preview_mode'] = $previous;
    }
}

function bms_config_path(): string
{
    return dirname(__DIR__) . '/config.php';
}

function bms_installed_lock_path(): string
{
    return dirname(__DIR__) . '/installed.lock';
}

/**
 * The default of each setting that config.php can also hold: the one list of
 * them. A site keeps its settings in the database. A new site stores these
 * there: install.php and bms_db_insert_initial_data(), which tests use, store
 * bms_initial_settings(), which starts from this list. While the database has
 * no row for one of them, bms_setting_or_config() uses the site's config.php,
 * then this list.
 */
function bms_default_settings(): array
{
    return [
        'site_name' => 'Bonumark Stream',
        'site_tagline' => 'A self-hosted microblog CMS for publishing short-form posts on a site you control.',
        'active_public_theme' => 'default',
        'show_powered_by' => '1',
        'site_favicon_media_id' => '0',
        'site_favicon_path' => '',
        'site_share_image_media_id' => '0',
        'site_share_image_path' => '',
        'public_navigation_account_links_enabled' => '1',
        'remote_posting_enabled' => '0',
        'remote_posting_direct_publish_enabled' => '0',
        'remote_posting_default_status' => 'draft',
        'remote_posting_publish_confirmation_required' => '1',
        'remote_posting_rate_limit_per_minute' => '60',
        'remote_media_upload_enabled' => '0',
        'activitypub_enabled' => '0',
        'activitypub_follow_policy' => 'manual',
        'pwa_enabled' => '1',
        'pwa_share_target_enabled' => '1',
        'pwa_theme_color' => '#000000',
        'pwa_background_color' => '#000000',
        'remember_login_enabled' => '1',
        'remember_login_days' => '30',
        'scheduled_tasks_expected_interval_minutes' => '5',
        'scheduled_tasks_public_traffic_enabled' => '1',
        'scheduled_tasks_heartbeat_enabled' => '1',
        'scheduled_tasks_web_cron_enabled' => '0',
        'analytics_enabled' => '0',
        'analytics_retention_days' => '90',
        'analytics_last_cleanup_date' => '',
        'author_name' => 'Admin',
        'base_path' => '',
        'base_url' => '',
        'public_path' => '',
        'stream_posts_per_page' => '20',
        'stream_show_dates' => '1',
        'stream_index_policy' => 'smart',
        'sitemap_enabled' => '1',
        'sitemap_include_stream_posts' => '1',
        'sitemap_include_pages' => '1',
        'sitemap_include_profiles' => '0',
        'content_storage_mode' => 'database',
        'comments_enabled' => '1',
        'comment_registration_enabled' => '0',
        'comments_default_status' => 'approved',
        'registration_mode' => 'disabled',
        'registration_default_role' => 'commenter',
        'registration_require_email_verification' => '1',
        'registration_require_admin_approval' => '0',
        'registration_honeypot_enabled' => '1',
        'media_upload_limit_mb' => '32',
        'media_privacy_mode' => 'best_effort',
        'mail_transport' => 'disabled',
        'mail_from_name' => 'Bonumark Stream',
        'mail_from_email' => '',
        'mail_reply_to' => '',
        'mail_smtp_host' => '',
        'mail_smtp_port' => '587',
        'mail_smtp_encryption' => 'tls',
        'mail_smtp_username' => '',
        'mail_smtp_password' => '',
        'timezone' => 'UTC',
    ];
}

/**
 * The defaults of config.php: the settings above, and the keys only
 * config.php holds, which config.sample.php documents.
 */
function bms_default_config(): array
{
    return bms_default_settings() + [
        'version' => '0.8.7',
        'mail_sendmail_path' => '/usr/sbin/sendmail',
        'security_salt' => '',
        // Reverse proxies whose X-Forwarded-For is used; see config.sample.php.
        'trusted_proxies' => [],
        'database' => [
            'host' => '',
            'name' => '',
            'user' => '',
            'password' => '',
            'charset' => 'utf8mb4',
            'prefix' => 'bms_',
        ],
    ];
}

function bms_config_exists(): bool
{
    return is_file(bms_config_path());
}

function bms_config(bool $reload = false): array
{
    static $config = null;
    if ($reload) {
        $config = null;
    }
    if ($config === null) {
        $config = bms_default_config();
        if (bms_config_exists()) {
            $loaded = require bms_config_path();
            if (is_array($loaded)) {
                $config = array_replace_recursive($config, $loaded);
            }
        }
        date_default_timezone_set($config['timezone'] ?? 'UTC');
    }
    return $config;
}

function bms_is_installed(): bool
{
    $config = bms_config();
    $db = $config['database'] ?? [];
    return is_file(bms_installed_lock_path()) && is_array($db) && !empty($db['host']) && !empty($db['name']) && !empty($db['user']);
}

function bms_require_installed(): void
{
    if (!bms_is_installed()) {
        bms_redirect(bms_url_path('install.php'));
    }
}

function bms_setting_or_config(string $key, mixed $default = ''): mixed
{
    if (function_exists('bms_setting') && bms_is_installed()) {
        try {
            return bms_setting($key, bms_config()[$key] ?? $default);
        } catch (Throwable $e) {
            return bms_config()[$key] ?? $default;
        }
    }
    return bms_config()[$key] ?? $default;
}

function bms_site_timezone_name(): string
{
    $timezone = trim((string)bms_setting_or_config('timezone'));
    if ($timezone === '') {
        $timezone = 'UTC';
    }
    try {
        new DateTimeZone($timezone);
        return $timezone;
    } catch (Throwable $e) {
        return 'UTC';
    }
}

/**
 * Make PHP's runtime clock match the persisted site timezone.
 *
 * The database remains on UTC for canonical timestamps. This only controls
 * local authoring defaults and legacy date()/strtotime() call sites.
 */
function bms_apply_site_timezone(?string $timezone = null): string
{
    $timezone = trim($timezone ?? bms_site_timezone_name());
    if ($timezone === '') {
        $timezone = 'UTC';
    }
    try {
        new DateTimeZone($timezone);
    } catch (Throwable $e) {
        $timezone = 'UTC';
    }
    date_default_timezone_set($timezone);
    return $timezone;
}

/**
 * Timestamp storage changed in v0.5.23. Earlier published_at values were
 * written as site-local clock values, while v0.5.23+ values are canonical UTC.
 * The one-time migration records the upgrade boundary without rewriting posts.
 */
function bms_stream_published_at_utc_cutover(): string
{
    $value = trim((string)bms_setting_or_config('stream_published_at_utc_cutover', '1970-01-01 00:00:00'));
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $value)) {
        return '1970-01-01 00:00:00';
    }
    try {
        return (new DateTimeImmutable($value, bms_utc_timezone()))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        return '1970-01-01 00:00:00';
    }
}

function bms_stream_published_at_is_utc(array $page): bool
{
    $publishedAt = trim((string)($page['published_at'] ?? ''));
    if ($publishedAt === '') {
        return false;
    }
    try {
        $published = new DateTimeImmutable($publishedAt, bms_utc_timezone());
        $cutover = new DateTimeImmutable(bms_stream_published_at_utc_cutover(), bms_utc_timezone());
        return $published->getTimestamp() >= $cutover->getTimestamp();
    } catch (Throwable $e) {
        // Preserve the historical local-time behavior for malformed legacy values.
        return false;
    }
}

function bms_site_timezone(): DateTimeZone
{
    return new DateTimeZone(bms_site_timezone_name());
}

function bms_utc_timezone(): DateTimeZone
{
    return new DateTimeZone('UTC');
}

function bms_scheduled_input_to_utc(string $value): ?string
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    $value = str_replace('T', ' ', $value);
    if (!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/', $value)) {
        throw new RuntimeException('Enter a valid schedule date and time.');
    }
    try {
        $local = new DateTimeImmutable($value, bms_site_timezone());
    } catch (Throwable $e) {
        throw new RuntimeException('Enter a valid schedule date and time.');
    }
    $utc = $local->setTimezone(bms_utc_timezone());
    if ($utc->getTimestamp() <= time() + 60) {
        throw new RuntimeException('Scheduled time must be in the future.');
    }
    return $utc->format('Y-m-d H:i:s');
}

function bms_utc_to_scheduled_input(string $utc): string
{
    $utc = trim($utc);
    if ($utc === '' || $utc === '0000-00-00 00:00:00') {
        return '';
    }
    try {
        $date = new DateTimeImmutable($utc, bms_utc_timezone());
        return $date->setTimezone(bms_site_timezone())->format('Y-m-d\TH:i');
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * A stored time, shown in the site's timezone: "Dec 2, 2026 1:30 PM
 * America/Phoenix". Every Admin screen shows stored times through this.
 *
 * The database session is pinned to UTC, so stored times are UTC. A value
 * stored on the site's clock instead, such as an API token's expiry, passes
 * that zone as $storedIn. A value that names its own offset keeps it. An
 * empty or zero time returns ''. A time that cannot be read is returned as
 * stored, followed by the zone it was stored in.
 */
function bms_format_stored_datetime(string $value, ?DateTimeZone $storedIn = null): string
{
    $value = trim($value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return '';
    }
    $storedIn ??= bms_utc_timezone();
    try {
        $date = new DateTimeImmutable($value, $storedIn);
        return $date->setTimezone(bms_site_timezone())->format('M j, Y g:i A') . ' ' . bms_site_timezone_name();
    } catch (Throwable $e) {
        return $value . ' ' . $storedIn->getName();
    }
}

function bms_format_scheduled_datetime(string $utc): string
{
    return bms_format_stored_datetime($utc);
}



/**
 * The HTML elements whose text stays apart from the text beside it when
 * tags are taken out: blocks, list items, table cells, and line breaks, as
 * alternatives in a regular expression.
 */
const BMS_HTML_BLOCK_TAGS = 'address|article|aside|blockquote|br|caption|dd|details|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul';

/**
 * HTML with a space between the text of two blocks, list items, table
 * cells, or lines, so that strip_tags() cannot run them together:
 * "<li>a</li><li>b</li>" gives "a b", not "ab". A space is added only
 * after a run of tags that begins or ends one of them and has text on
 * both sides; inline tags such as <strong> and <a> get none. $blocks names
 * the tags that count, as alternatives in a regular expression.
 */
function bms_html_block_spaces(string $html, string $blocks = BMS_HTML_BLOCK_TAGS): string
{
    if (!str_contains($html, '<')) {
        return $html;
    }
    $result = preg_replace_callback('#(?:<[^<>]*>)+#', static function (array $match) use ($html, $blocks): string {
        [$tags, $at] = $match[0];
        $after = $at + strlen($tags);
        if ($at === 0 || $after >= strlen($html) || str_contains(" \t\n\r\f\v", $html[$at - 1]) || str_contains(" \t\n\r\f\v", $html[$after])) {
            return $tags;
        }
        $block = preg_match('#<\s*/?\s*(?:' . $blocks . ')\b#i', $tags) === 1;
        return $block ? $tags . ' ' : $tags;
    }, $html, flags: PREG_OFFSET_CAPTURE);
    return $result ?? $html;
}

/**
 * $html without its tags and comments, as strip_tags() gives it, except
 * that a "<" that begins no tag stays, with the text after it. strip_tags()
 * reads "<3 this" in "I <3 this", or "<b then" with no ">" after it, as a
 * tag that runs to the next ">" or to the end. Here a tag is "<" and a
 * letter, or "</" and a letter, up to the next ">" outside quotes; a
 * comment runs from "<!--" to "-->", and "<!" or "<?" to the next ">".
 */
function bms_html_strip_tags(string $html): string
{
    if (!str_contains($html, '<')) {
        return $html;
    }
    $text = preg_replace('#<!--.*?-->|<[!?][^<>]*>|</?[A-Za-z](?:[^<>"\']|"[^"]*"|\'[^\']*\')*>#s', '', $html);
    return $text ?? strip_tags($html);
}

/**
 * $text with $clean applied to all but its code spans, whose text is then
 * put back as written, without the backticks: tags, entities, and Markdown
 * marks in a code span stay, as the public page shows them, so
 * "Use `<div>` here" keeps "<div>". A code span runs from a backtick to the
 * next, as bms_inline_markdown() reads it.
 */
function bms_text_keep_code_spans(string $text, callable $clean): string
{
    if (!str_contains($text, '`')) {
        return $clean($text);
    }
    // Two private-use characters mark each span's place. Authored text
    // loses them first, so it cannot spell a mark.
    $text = str_replace(["\u{E000}", "\u{E001}"], '', $text);
    $spans = [];
    $text = preg_replace_callback('/`([^`]+)`/', static function (array $match) use (&$spans): string {
        $mark = "\u{E000}" . count($spans) . "\u{E001}";
        $spans[$mark] = $match[1];
        return $mark;
    }, $text) ?? $text;
    return strtr($clean($text), $spans);
}

/**
 * $text as one line of plain text: tags out, entities decoded, white space
 * collapsed. A "<" that begins no tag stays, with the text after it, so a
 * site name or tagline such as "I <3 this" reads in full.
 */
function bms_plain_text(string $text): string
{
    $text = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}


/**
 * The text between the links of a tagline or footer, as bms_plain_text()
 * reads it, with the white space at its ends kept.
 */
function bms_site_identity_text_segment(string $text): string
{
    $text = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return $text;
}

function bms_site_identity_allowed_link_url(string $url): string
{
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '') {
        return '';
    }

    if (str_starts_with($url, '/')) {
        return preg_match('#^/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*(?:\?[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*)?(?:\#[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*)?$#', $url) === 1 ? $url : '';
    }

    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }

    return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
}

function bms_site_identity_anchor_attributes(string $rawAttributes): array
{
    $attributes = [];
    if (preg_match_all('/([a-zA-Z][a-zA-Z0-9:-]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/', $rawAttributes, $matches, PREG_SET_ORDER) !== false) {
        foreach ($matches as $match) {
            $name = strtolower((string)$match[1]);
            $value = (string)($match[3] ?? $match[4] ?? $match[5] ?? '');
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return $attributes;
}

function bms_sanitize_site_identity_html(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $output = '';
    $offset = 0;
    $pattern = '/<a\s+([^>]*)>(.*?)<\/a>/is';
    if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
        return htmlspecialchars(bms_plain_text($html), ENT_QUOTES, 'UTF-8');
    }

    foreach ($matches as $match) {
        $start = (int)$match[0][1];
        $length = strlen((string)$match[0][0]);
        $before = substr($html, $offset, $start - $offset);
        $output .= htmlspecialchars(bms_site_identity_text_segment($before), ENT_QUOTES, 'UTF-8');

        $attributes = bms_site_identity_anchor_attributes((string)$match[1][0]);
        $href = bms_site_identity_allowed_link_url((string)($attributes['href'] ?? ''));
        $label = bms_plain_text((string)$match[2][0]);
        if ($href !== '' && $label !== '') {
            $title = bms_plain_text((string)($attributes['title'] ?? ''));
            $target = (string)($attributes['target'] ?? '');
            $target = in_array($target, ['_blank', '_self'], true) ? $target : '';
            $rel = bms_plain_text((string)($attributes['rel'] ?? ''));
            $relParts = preg_split('/\s+/', strtolower($rel), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($target === '_blank') {
                $relParts = array_merge($relParts, ['noopener', 'noreferrer']);
            }
            $relParts = array_values(array_unique(array_filter($relParts, static fn($part) => preg_match('/^[a-z0-9_-]+$/', $part) === 1)));

            $output .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"';
            if ($title !== '') {
                $output .= ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"';
            }
            if ($target !== '') {
                $output .= ' target="' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '"';
            }
            if ($relParts) {
                $output .= ' rel="' . htmlspecialchars(implode(' ', $relParts), ENT_QUOTES, 'UTF-8') . '"';
            }
            $output .= '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
        } else {
            $output .= htmlspecialchars($label !== '' ? $label : bms_plain_text((string)$match[0][0]), ENT_QUOTES, 'UTF-8');
        }
        $offset = $start + $length;
    }

    $remaining = substr($html, $offset);
    $output .= htmlspecialchars(bms_site_identity_text_segment($remaining), ENT_QUOTES, 'UTF-8');
    $output = preg_replace('/\s+/', ' ', $output) ?? $output;
    return trim($output);
}

function bms_site_identity_plain_text(string $html): string
{
    return bms_plain_text($html);
}

function bms_root_path(string $path = ''): string
{
    return dirname(__DIR__) . ($path ? '/' . ltrim($path, '/') : '');
}

function bms_public_path(string $path = ''): string
{
    $configured = trim((string)bms_setting_or_config('public_path'));
    $publicRoot = $configured !== '' ? rtrim($configured, '/\\') : dirname(dirname(__DIR__));
    return $publicRoot . ($path ? '/' . ltrim($path, '/') : '');
}

/**
 * A file or folder named for the owner by its place inside the site, such
 * as _bonumark_stream/backups/upgrades/20260101-120000, never by the server
 * folders around the site. A path outside the site, such as the system
 * temporary folder, is named by its last part only.
 */
function bms_site_path_label(string $path): string
{
    $path = rtrim(str_replace('\\', '/', $path), '/');
    foreach ([dirname(bms_root_path()), bms_public_path()] as $root) {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        if ($root !== '' && str_starts_with($path, $root . '/')) {
            return substr($path, strlen($root) + 1);
        }
    }
    return basename($path);
}

function bms_content_path(string $path = ''): string
{
    return bms_root_path('content' . ($path ? '/' . ltrim($path, '/') : ''));
}

/**
 * Return the runtime directories Bonumark Stream expects the PHP process to
 * be able to create and write during normal operation.
 *
 * Installer provisioning and System Check diagnostics intentionally share
 * this definition so hosting requirements cannot silently drift apart.
 *
 * Earlier versions also created _bonumark_stream/content/versions/, which
 * no published release since v0.3.2 writes to, and tmp/static-site-exports/,
 * which exports no longer use. Neither is created now. A Markdown or Full
 * export still carries any files left in content/versions/, and the cleanup
 * of stale temporary files still clears old exports from
 * tmp/static-site-exports/.
 *
 * @return array<string,array{label:string,relative_path:string,path:string,purpose:string}>
 */
function bms_runtime_directory_definitions(): array
{
    return [
        'private_data' => [
            'label' => 'Private data writable',
            'relative_path' => '_bonumark_stream/data',
            'path' => bms_root_path('data'),
            'purpose' => 'Private application runtime data.',
        ],
        'private_tmp' => [
            'label' => 'Private temporary storage writable',
            'relative_path' => '_bonumark_stream/tmp',
            'path' => bms_root_path('tmp'),
            'purpose' => 'Locks, rate limits, theme staging, profile exports, and other temporary runtime files.',
        ],
        'temporary_exports' => [
            'label' => 'Temporary export storage writable',
            'relative_path' => '_bonumark_stream/tmp/exports',
            'path' => bms_root_path('tmp/exports'),
            'purpose' => 'Temporary package export files.',
        ],
        'upgrade_temp' => [
            'label' => 'Upgrade temp writable',
            'relative_path' => '_bonumark_stream/tmp/upgrades',
            'path' => bms_root_path('tmp/upgrades'),
            'purpose' => 'Admin ZIP upgrade extraction and validation.',
        ],
        'upgrade_backups' => [
            'label' => 'Upgrade backups writable',
            'relative_path' => '_bonumark_stream/backups/upgrades',
            'path' => bms_root_path('backups/upgrades'),
            'purpose' => 'Pre-upgrade software backups.',
        ],
        'import_staging' => [
            'label' => 'Import staging writable',
            'relative_path' => '_bonumark_stream/import-staging',
            'path' => bms_root_path('import-staging'),
            'purpose' => 'Private media and archive staging during imports.',
        ],
        'public_media' => [
            'label' => 'Public media writable',
            'relative_path' => 'media',
            'path' => bms_public_path('media'),
            'purpose' => 'Validated public uploads and generated media variants.',
        ],
    ];
}

/**
 * Report runtime-directory state without changing the filesystem.
 *
 * @return array<string,array{label:string,relative_path:string,path:string,purpose:string,exists:bool,writable:bool}>
 */
function bms_runtime_directory_status(): array
{
    $results = [];
    foreach (bms_runtime_directory_definitions() as $key => $definition) {
        $path = (string)$definition['path'];
        $exists = is_dir($path);
        $results[$key] = $definition + [
            'exists' => $exists,
            'writable' => $exists && is_writable($path),
        ];
    }
    return $results;
}

/**
 * Create missing runtime directories and report their current write state.
 *
 * @return array<string,array{label:string,relative_path:string,path:string,purpose:string,exists:bool,writable:bool,created:bool}>
 */
function bms_ensure_runtime_directories(): array
{
    $created = [];
    foreach (bms_runtime_directory_definitions() as $key => $definition) {
        $path = (string)$definition['path'];
        $created[$key] = false;
        if (!is_dir($path)) {
            $created[$key] = @mkdir($path, 0755, true);
        }
    }

    $results = [];
    foreach (bms_runtime_directory_status() as $key => $status) {
        $results[$key] = $status + ['created' => !empty($created[$key])];
    }
    return $results;
}

/**
 * Return true when a relative path is package-managed application software.
 * Runtime/owner data and public uploads are intentionally outside this set.
 */
function bms_package_managed_software_path(string $relative): bool
{
    $relative = str_replace('\\', '/', ltrim(trim($relative), '/'));
    if ($relative === '') {
        return false;
    }

    foreach (['admin/', 'api/', 'assets/', 'docs/', 'scripts/', '_bonumark_stream/app/', '_bonumark_stream/migrations/', '_bonumark_stream/themes/', '_bonumark_stream/tools/'] as $prefix) {
        if (str_starts_with($relative, $prefix)) {
            return true;
        }
    }

    return isset(bms_package_managed_files()[$relative]);
}

/**
 * The package-managed files outside the folders above: each file at the
 * root and directly in _bonumark_stream/ that a release package holds, and
 * media/.htaccess. scripts/smoke-test.php checks this list against the files
 * a package holds, both ways.
 *
 * @return array<string,true>
 */
function bms_package_managed_files(): array
{
    return [
        '.htaccess' => true,
        '.gitignore' => true,
        'CHANGELOG.md' => true,
        'CONTRIBUTING.md' => true,
        'LICENSE' => true,
        'README.md' => true,
        'SECURITY.md' => true,
        'VERSION' => true,
        'account.php' => true,
        'analytics.php' => true,
        'comments.php' => true,
        'index.php' => true,
        'install.php' => true,
        'manifest.php' => true,
        // The media folder is owner data. Only its server rules file is package-managed.
        'media/.htaccess' => true,
        'page.php' => true,
        'pwa-icon.php' => true,
        'profile.php' => true,
        'profile-export.php' => true,
        'search.php' => true,
        'stream-like.php' => true,
        'sw.js' => true,
        '_bonumark_stream/.htaccess' => true,
        '_bonumark_stream/CHANGELOG.md' => true,
        '_bonumark_stream/PACKAGE.json' => true,
        '_bonumark_stream/RELEASE-MANIFEST.json' => true,
        '_bonumark_stream/VERSION' => true,
        '_bonumark_stream/config.sample.php' => true,
        '_bonumark_stream/migrations/README.md' => true,
        '_bonumark_stream/themes/README.md' => true,
    ];
}

/**
 * Return package-managed file paths recorded by the installed release manifest.
 *
 * @return list<string>
 */
function bms_installed_release_manifest_paths(): array
{
    $manifestPath = bms_root_path('RELEASE-MANIFEST.json');
    if (!is_file($manifestPath)) {
        return [];
    }

    $manifest = json_decode((string)@file_get_contents($manifestPath), true);
    if (!is_array($manifest) || !is_array($manifest['files'] ?? null)) {
        return [];
    }

    $paths = [];
    foreach ($manifest['files'] as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $relative = str_replace('\\', '/', ltrim(trim((string)($entry['path'] ?? '')), '/'));
        if ($relative !== '' && bms_package_managed_software_path($relative)) {
            $paths[$relative] = true;
        }
    }

    // The manifest validates the package but is intentionally not self-listed.
    $paths['_bonumark_stream/RELEASE-MANIFEST.json'] = true;
    $paths = array_keys($paths);
    sort($paths);
    return $paths;
}

function bms_nearest_existing_parent_directory(string $path): string
{
    $candidate = dirname($path);
    while ($candidate !== '' && $candidate !== '.' && !is_dir($candidate)) {
        $parent = dirname($candidate);
        if ($parent === $candidate) {
            break;
        }
        $candidate = $parent;
    }
    return is_dir($candidate) ? $candidate : '';
}

/**
 * Report whether the PHP process can safely perform automatic software replacement.
 *
 * Automatic upgrades need more than writable runtime storage: existing managed
 * files must be writable and their containing directories must allow replacement,
 * cleanup, and rollback. Locked-down software trees are valid installations; they
 * simply require an owner-run or hosting-layer deployment workflow.
 *
 * @param list<string>|null $relativePaths Candidate current/target package paths.
 * @return array{status:string,available:bool,checked:int,blocked:list<array{relative_path:string,reason:string}>}
 */
function bms_automatic_upgrade_capability(?array $relativePaths = null): array
{
    $relativePaths = $relativePaths ?? bms_installed_release_manifest_paths();
    if ($relativePaths === []) {
        return [
            'status' => 'unknown',
            'available' => false,
            'checked' => 0,
            'blocked' => [],
        ];
    }

    $paths = [];
    foreach ($relativePaths as $relative) {
        $relative = str_replace('\\', '/', ltrim(trim((string)$relative), '/'));
        // The upgrade's file copy never writes inside media/. The post-upgrade
        // step installs media/.htaccess, or reports a media folder it cannot
        // write, so that folder never makes software upgrades unavailable.
        if ($relative !== '' && $relative !== 'media/.htaccess' && bms_package_managed_software_path($relative)) {
            $paths[$relative] = true;
        }
    }
    $paths = array_keys($paths);
    sort($paths);

    $blocked = [];
    $blockedIndex = [];
    $addBlocked = static function (string $relative, string $reason) use (&$blocked, &$blockedIndex): void {
        if (isset($blockedIndex[$relative])) {
            $index = $blockedIndex[$relative];
            if (!str_contains((string)$blocked[$index]['reason'], $reason)) {
                $blocked[$index]['reason'] .= ' ' . $reason;
            }
            return;
        }
        $blockedIndex[$relative] = count($blocked);
        $blocked[] = ['relative_path' => $relative, 'reason' => $reason];
    };

    $publicRoot = rtrim(bms_public_path(), '/\\');
    foreach ($paths as $relative) {
        $destination = $publicRoot . '/' . $relative;
        $parent = dirname($destination);

        clearstatcache(true, $destination);
        clearstatcache(true, $parent);

        if (is_link($destination)) {
            $addBlocked($relative, 'Package-managed software path is a symbolic link.');
            continue;
        }

        if (file_exists($destination)) {
            if (!is_file($destination)) {
                $addBlocked($relative, 'Package-managed file path is not a regular file.');
                continue;
            }
            if (!is_writable($destination)) {
                $addBlocked($relative, 'Existing package-managed file is not writable by PHP.');
            }
            if (!is_dir($parent) || !is_writable($parent)) {
                $addBlocked($relative, 'Containing directory is not writable for software replacement, cleanup, and rollback.');
            }
            continue;
        }

        $existingParent = bms_nearest_existing_parent_directory($destination);
        if ($existingParent === '' || !is_writable($existingParent)) {
            $addBlocked($relative, 'Nearest existing parent directory is not writable for a new package-managed file.');
        }
    }

    return [
        'status' => $blocked === [] ? 'available' : 'unavailable',
        'available' => $blocked === [],
        'checked' => count($paths),
        'blocked' => $blocked,
    ];
}

/**
 * Identify the web server family exposed to PHP.
 *
 * @return array{family:string,label:string,software:string,status:string,message:string}
 */
function bms_web_server_capability(): array
{
    $software = trim((string)($_SERVER['SERVER_SOFTWARE'] ?? ''));
    $lower = strtolower($software);

    if ($software === '') {
        return [
            'family' => 'unknown',
            'label' => 'Unknown',
            'software' => '',
            'status' => 'warning',
            'message' => 'Web server software could not be detected. Confirm that Bonumark routing and private-path protections are configured for this host.',
        ];
    }

    if (str_contains($lower, 'litespeed')) {
        return [
            'family' => 'litespeed',
            'label' => 'LiteSpeed',
            'software' => $software,
            'status' => 'pass',
            'message' => 'LiteSpeed detected. Bonumark ships Apache-compatible .htaccess routing and private-path protections.',
        ];
    }

    if (str_contains($lower, 'apache')) {
        return [
            'family' => 'apache',
            'label' => 'Apache',
            'software' => $software,
            'status' => 'pass',
            'message' => 'Apache detected. Bonumark ships .htaccess routing and private-path protections.',
        ];
    }

    if (str_contains($lower, 'nginx')) {
        return [
            'family' => 'nginx',
            'label' => 'Nginx',
            'software' => $software,
            'status' => 'pass',
            'message' => 'Nginx detected. Bonumark includes a tested configuration example under docs/server/. Verify the separate Public URL mode and Private folder exposure checks on this installation.',
        ];
    }

    return [
        'family' => 'other',
        'label' => $software,
        'software' => $software,
        'status' => 'warning',
        'message' => 'Web server detected as ' . $software . '. Configure routing and private-path protections equivalent to the shipped Apache/LiteSpeed and Nginx examples.',
    ];
}

/**
 * Parse a PHP shorthand byte value such as 2M, 128M, or 1G.
 * Returns null when the value cannot be interpreted.
 */
function bms_php_ini_bytes(string $value): ?int
{
    $value = trim($value);
    if ($value === '') {
        return null;
    }
    if (!preg_match('/^(-?\d+(?:\.\d+)?)\s*([kmgtpe]?)(?:b)?$/i', $value, $matches)) {
        return null;
    }

    $number = (float)$matches[1];
    $unit = strtolower((string)($matches[2] ?? ''));
    $powers = ['' => 0, 'k' => 1, 'm' => 2, 'g' => 3, 't' => 4, 'p' => 5, 'e' => 6];
    if (!array_key_exists($unit, $powers)) {
        return null;
    }

    $bytes = $number * (1024 ** $powers[$unit]);
    if (!is_finite($bytes) || $bytes > PHP_INT_MAX || $bytes < PHP_INT_MIN) {
        return null;
    }
    return (int)floor($bytes);
}

/**
 * $bytes as a size people read. 'compact' counts up to PB and drops the
 * tenths from 10 up: 950 B, 1.5 KB, 12 MB, 1.5 GB. 'tenths' counts up to MB
 * and keeps the tenths: 1.5 KB, 12.3 MB, 1536 MB. 'megabytes' counts in MB
 * with one decimal and a thousands comma: 0.8 MB, 1,536.0 MB.
 */
function bms_format_bytes(int $bytes, string $style = 'compact'): string
{
    if ($style === 'megabytes') {
        return number_format($bytes / 1048576, 1) . ' MB';
    }
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    $units = $style === 'tenths' ? ['KB', 'MB'] : ['KB', 'MB', 'GB', 'TB', 'PB'];
    $value = (float)$bytes;
    foreach ($units as $unit) {
        $value /= 1024;
        if ($value < 1024 || $unit === end($units)) {
            break;
        }
    }
    $rounded = $style !== 'tenths' && $value >= 10 ? round($value, 0) : round($value, 1);
    return rtrim(rtrim(number_format($rounded, 1, '.', ''), '0'), '.') . ' ' . $unit;
}

/**
 * Report the effective media upload ceiling imposed by Bonumark and PHP.
 * post_max_size=0 is treated as unlimited per PHP behavior.
 *
 * @return array{status:string,effective_bytes:int,bonumark_bytes:int,upload_max_bytes:?int,post_max_bytes:?int,message:string}
 */
function bms_upload_limit_capability(): array
{
    $bonumarkMb = max(1, min(128, (int)bms_setting_or_config('media_upload_limit_mb')));
    $bonumarkBytes = $bonumarkMb * 1024 * 1024;

    $uploadRaw = (string)ini_get('upload_max_filesize');
    $postRaw = (string)ini_get('post_max_size');
    $uploadBytes = bms_php_ini_bytes($uploadRaw);
    $postBytesParsed = bms_php_ini_bytes($postRaw);
    $postBytes = $postBytesParsed === 0 ? null : $postBytesParsed;

    $limits = [$bonumarkBytes];
    if ($uploadBytes !== null && $uploadBytes >= 0) {
        $limits[] = $uploadBytes;
    }
    if ($postBytes !== null && $postBytes >= 0) {
        $limits[] = $postBytes;
    }
    $effective = min($limits);

    $status = $effective >= $bonumarkBytes ? 'pass' : 'warning';
    $parts = [
        'Bonumark limit ' . $bonumarkMb . ' MB',
        'PHP upload_max_filesize ' . ($uploadRaw !== '' ? $uploadRaw : 'unknown'),
        'PHP post_max_size ' . ($postRaw !== '' ? $postRaw : 'unknown'),
    ];
    $message = implode('; ', $parts) . '. Effective PHP/Bonumark file ceiling is no higher than ' . bms_format_bytes($effective) . '. A web server or reverse proxy can impose a lower request limit.';
    if ($status !== 'pass') {
        $message .= ' The hosting PHP limits are lower than the configured Bonumark media limit.';
    }

    return [
        'status' => $status,
        'effective_bytes' => $effective,
        'bonumark_bytes' => $bonumarkBytes,
        'upload_max_bytes' => $uploadBytes,
        'post_max_bytes' => $postBytes,
        'message' => $message,
    ];
}

/**
 * Report whether Admin can install/update theme ZIPs directly.
 * Core theme use does not require these directories to be writable.
 *
 * @return array{status:string,available:bool,blocked:list<string>,message:string}
 */
function bms_theme_zip_install_capability(): array
{
    $blocked = [];
    if (!class_exists('ZipArchive')) {
        $blocked[] = 'ZipArchive is unavailable.';
    }

    $targets = [
        '_bonumark_stream/tmp' => bms_root_path('tmp'),
        '_bonumark_stream/themes' => bms_root_path('themes'),
        'assets/themes' => bms_public_path('assets/themes'),
    ];
    foreach ($targets as $relative => $path) {
        $candidate = is_dir($path) ? $path : bms_nearest_existing_parent_directory($path);
        if ($candidate === '' || !is_writable($candidate)) {
            $blocked[] = $relative . ' is not writable by PHP.';
        }
    }

    $available = $blocked === [];
    return [
        'status' => $available ? 'available' : 'unavailable',
        'available' => $available,
        'blocked' => $blocked,
        'message' => $available
            ? 'Admin theme ZIP installation is available.'
            : 'Core theme operation is supported, but Admin theme ZIP installation is unavailable. ' . implode(' ', $blocked) . ' Install or update optional themes through an external/manual deployment workflow.',
    ];
}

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
    $slug = bms_slugify($slug);
    return $slug !== '' ? 'stream/' . $slug : 'stream';
}

function bms_stream_url(string $slug, string $category = ''): string
{
    $slug = bms_slugify($slug);
    if ($slug === '') {
        return bms_stream_home_url();
    }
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


function bms_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : count(preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

function bms_text_substr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return $length === null
            ? (string)mb_substr($value, $start, null, 'UTF-8')
            : (string)mb_substr($value, $start, $length, 'UTF-8');
    }
    $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return implode('', array_slice($characters, $start, $length));
}

function bms_text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

function bms_normalize_username(string $username): string
{
    $username = strtolower(trim($username));
    $username = preg_replace('/[^a-z0-9._-]+/', '-', $username) ?? '';
    $username = trim($username, '.-_');
    return $username !== '' ? substr($username, 0, 64) : 'admin';
}

/**
 * $text in lowercase, each run of characters other than a-z and 0-9 made one
 * hyphen, with no hyphen at either end. It can be ''.
 */
function bms_slug_text(string $text): string
{
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($text))) ?? '', '-');
}

/** A slug for $text: bms_slug_text(), or untitled-<date>-<time> when that is ''. */
function bms_slugify(string $text): string
{
    $text = bms_slug_text($text);
    return $text !== '' ? $text : 'untitled-' . date('Ymd-His');
}

function bms_stream_clean_text_for_seo(string $text): string
{
    $text = preg_replace('/```.*?```/s', ' ', $text) ?? $text;
    $text = preg_replace('/~~~.*?~~~/s', ' ', $text) ?? $text;
    // The parentheses after a link's or an image's text are read as the
    // public page reads them, with their address and title, so an address
    // with parentheses, as in [Foo](https://example.com/Foo_(bar)), leaves
    // none of itself behind. Text the page does not read as a link or an
    // image is read to the first ")", as before, and so is all of it while
    // bms_stream_text_made_before_65d() runs.
    if (!empty($GLOBALS['bms_stream_text_before_65d'])) {
        $parentheses = '\([^\)]*\)';
    } else {
        require_once __DIR__ . '/markdown.php';
        $parentheses = '\((?:(?:' . bms_markdown_angle_pattern() . '|' . bms_markdown_address_pattern() . ')(?:\s+"[^"]*")?|[^\)]*+)\)';
    }
    // Code spans keep their text as written, as the public page shows it.
    $text = bms_text_keep_code_spans($text, static function (string $text) use ($parentheses): string {
        // Tags come out first: the Markdown marks below take out ">", and a
        // tag left without it would take the rest of the text with it.
        // Blocks, list items, and table cells keep their text apart, and a
        // "<" that begins no tag, as in "I <3 this", stays.
        $text = bms_html_strip_tags(bms_html_block_spaces($text));
        $text = preg_replace('/^\s{0,3}#{1,6}\s+/m', '', $text) ?? $text;
        $text = preg_replace('/!\[[^\]]*\]' . $parentheses . '/', ' ', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]' . $parentheses . '/', '$1', $text) ?? $text;
        $text = preg_replace('/^[\s>*_`#~\-+=|]+/m', ' ', $text) ?? $text;
        $text = preg_replace('/[`*_>#~|]+/', ' ', $text) ?? $text;
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    });
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * What $make returns while bms_stream_clean_text_for_seo() reads the
 * parentheses after a link's or an image's text to the first ")", as the
 * text helpers did before Work 65D: the title or description a save made
 * then. From a post whose address held parentheses, it kept the rest of the
 * address, as in "Foo) is great.".
 */
function bms_stream_text_made_before_65d(callable $make): string
{
    $previous = !empty($GLOBALS['bms_stream_text_before_65d']);
    $GLOBALS['bms_stream_text_before_65d'] = true;
    try {
        return (string)$make();
    } finally {
        $GLOBALS['bms_stream_text_before_65d'] = $previous;
    }
}

/**
 * Whether $value is the text $make generates from a post, such as its meta
 * description, as the helpers make it now or made it before Work 65D
 * (bms_stream_text_made_before_65d()). A value a save made before is still
 * recognized as one the save made, so it is shown, and kept, as it is.
 */
function bms_stream_text_is_generated(string $value, callable $make): bool
{
    return $value === (string)$make() || $value === bms_stream_text_made_before_65d($make);
}

function bms_stream_first_heading_text(string $body): string
{
    if (preg_match('/^\s{0,3}#\s+(.+)$/m', $body, $match) !== 1) {
        return '';
    }

    return bms_stream_clean_text_for_seo((string)$match[1]);
}

function bms_stream_slug_candidate_from_text(string $text, int $maxWords = 10, int $maxLength = 72): string
{
    $text = bms_stream_clean_text_for_seo($text);
    if ($text === '') {
        return '';
    }

    $words = preg_split('/\s+/', $text) ?: [];
    $selected = [];
    foreach ($words as $word) {
        $word = trim((string)$word);
        if ($word === '') {
            continue;
        }

        $selected[] = $word;
        if (count($selected) >= $maxWords) {
            break;
        }
    }

    $candidate = bms_slugify(implode(' ', $selected));
    if ($candidate === '' || str_starts_with($candidate, 'untitled-')) {
        return '';
    }

    if (strlen($candidate) <= $maxLength) {
        return $candidate;
    }

    $candidate = substr($candidate, 0, $maxLength);
    $candidate = preg_replace('/-[^-]*$/', '', $candidate) ?: $candidate;
    return trim($candidate, '-');
}

function bms_stream_limit_text(string $text, int $limit, string $suffix = '…'): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    if ($text === '' || $limit < 1) {
        return '';
    }

    $length = bms_text_length($text);
    if ($length <= $limit) {
        return $text;
    }

    $cut = bms_text_substr($text, 0, max(0, $limit - bms_text_length($suffix)));
    $cut = preg_replace('/\s+\S*$/u', '', $cut) ?: $cut;
    return rtrim($cut, " \t\n\r\0\x0B.,;:!?") . $suffix;
}


function bms_seo_clean_title(string $title): string
{
    $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title = trim(bms_html_strip_tags(bms_html_block_spaces($title)));
    $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
    return trim($title);
}

function bms_seo_site_title(): string
{
    $siteTitle = bms_seo_clean_title((string)bms_setting_or_config('site_name'));
    return $siteTitle !== '' ? $siteTitle : 'Bonumark Stream';
}

function bms_seo_site_tagline(): string
{
    return bms_seo_clean_title(bms_site_identity_plain_text((string)bms_setting_or_config('site_tagline')));
}

function bms_seo_title_lower(string $title): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : strtolower($title);
}

/**
 * $title without the site title before or after it. A $plain title, such as
 * one made from a Stream Post's text, keeps its text as it is: cleaning it
 * would take out tag-like text a code span kept, such as "<div>". Any other
 * title has its tags taken out and its entities decoded.
 */
function bms_seo_strip_site_title(string $title, ?string $siteTitle = null, bool $plain = false): string
{
    $title = $plain ? trim(preg_replace('/\s+/u', ' ', $title) ?? $title) : bms_seo_clean_title($title);
    $siteTitle = bms_seo_clean_title($siteTitle ?? bms_seo_site_title());
    if ($title === '' || $siteTitle === '') {
        return $title;
    }

    $separators = [' | ', ' - ', ' – ', ' — ', ' · ', ' • ', ': '];
    $changed = true;
    while ($changed && $title !== '') {
        $changed = false;
        foreach ($separators as $separator) {
            $suffix = $separator . $siteTitle;
            $prefix = $siteTitle . $separator;
            $titleLower = bms_seo_title_lower($title);
            $suffixLower = bms_seo_title_lower($suffix);
            $prefixLower = bms_seo_title_lower($prefix);

            if (str_ends_with($titleLower, $suffixLower)) {
                $title = trim((string)(function_exists('mb_substr') ? mb_substr($title, 0, -1 * (function_exists('mb_strlen') ? mb_strlen($suffix) : strlen($suffix)), 'UTF-8') : substr($title, 0, -1 * strlen($suffix))));
                $changed = true;
                break;
            }
            if (str_starts_with($titleLower, $prefixLower)) {
                $title = trim((string)(function_exists('mb_substr') ? mb_substr($title, (function_exists('mb_strlen') ? mb_strlen($prefix) : strlen($prefix)), null, 'UTF-8') : substr($title, strlen($prefix))));
                $changed = true;
                break;
            }
        }
    }

    return bms_seo_title_lower($title) === bms_seo_title_lower($siteTitle) ? '' : $title;
}

function bms_seo_join_title_parts(array $parts, int $limit = 70): string
{
    $clean = [];
    foreach ($parts as $part) {
        $part = bms_seo_clean_title((string)$part);
        if ($part !== '') {
            $clean[] = $part;
        }
    }
    if (!$clean) {
        return '';
    }

    $title = implode(' | ', $clean);
    return bms_stream_limit_text($title, $limit, '…');
}

/** The document title for $primaryTitle; $plain as bms_seo_strip_site_title() reads it. */
function bms_seo_document_title(string $primaryTitle = '', int $limit = 70, bool $plain = false): string
{
    $siteTitle = bms_seo_site_title();
    $primaryTitle = bms_seo_strip_site_title($primaryTitle, $siteTitle, $plain);

    if ($primaryTitle === '') {
        return bms_stream_limit_text($siteTitle, $limit, '…');
    }

    $separator = ' | ';
    $siteLength = function_exists('mb_strlen') ? mb_strlen($siteTitle, 'UTF-8') : strlen($siteTitle);
    $separatorLength = function_exists('mb_strlen') ? mb_strlen($separator, 'UTF-8') : strlen($separator);
    $availableForPrimary = $limit - $siteLength - $separatorLength;

    if ($siteTitle !== '' && $availableForPrimary >= 18) {
        return bms_stream_limit_text($primaryTitle, $availableForPrimary, '…') . $separator . $siteTitle;
    }

    return bms_stream_limit_text($primaryTitle, $limit, '…');
}

function bms_seo_home_title(int $limit = 70): string
{
    $siteTitle = bms_seo_site_title();
    $tagline = bms_seo_strip_site_title(bms_seo_site_tagline(), $siteTitle);

    if ($tagline === '') {
        return bms_stream_limit_text($siteTitle, $limit, '…');
    }

    $separator = ' | ';
    $siteLength = function_exists('mb_strlen') ? mb_strlen($siteTitle, 'UTF-8') : strlen($siteTitle);
    $separatorLength = function_exists('mb_strlen') ? mb_strlen($separator, 'UTF-8') : strlen($separator);
    $availableForTagline = $limit - $siteLength - $separatorLength;

    if ($availableForTagline >= 18) {
        return $siteTitle . $separator . bms_stream_limit_text($tagline, $availableForTagline, '…');
    }

    return bms_stream_limit_text($siteTitle, $limit, '…');
}

function bms_public_seo_view_data(string $template, array $data): array
{
    $template = strtolower(trim($template));

    /*
     * Only complete public documents own document SEO.
     *
     * Fragment templates such as link-preview, card, media, location,
     * composer, comments, pagination, and empty states receive domain data
     * that can legitimately contain a `title` key. Running those fragments
     * through document-title SEO rewrites that domain title and can append
     * the local Bonumark site name. Keep fragment payloads untouched.
     */
    $documentTemplates = ['layout', 'home', 'archive', 'single', 'page', 'profile', 'account', 'search'];
    if (!in_array($template, $documentTemplates, true)) {
        return $data;
    }

    $siteTitle = bms_seo_site_title();
    $primary = '';
    $documentTitle = '';
    $socialTitle = '';

    // seo_title_plain marks a seo_title_primary that is plain text, such as
    // a search title made from a Stream Post's text.
    $plain = !empty($data['seo_title_plain']);
    $providedPrimary = bms_seo_strip_site_title((string)($data['seo_title_primary'] ?? ''), $siteTitle, $plain);

    if ($template === 'home') {
        $documentTitle = bms_seo_home_title();
        $socialTitle = $siteTitle;
        $primary = $siteTitle;
    } elseif ($providedPrimary !== '') {
        $primary = $providedPrimary;
    } elseif ($template === 'archive') {
        $pageNumber = max(1, (int)($data['page_number'] ?? 1));
        $primary = $pageNumber > 1 ? 'Stream, Page ' . $pageNumber : 'Stream';
    } elseif ($template === 'single') {
        $primary = bms_seo_strip_site_title((string)($data['page_title'] ?? $data['title'] ?? 'Stream post'), $siteTitle);
    } elseif ($template === 'page') {
        $primary = bms_seo_strip_site_title((string)($data['page_title'] ?? $data['title'] ?? 'Page'), $siteTitle);
    } elseif ($template === 'search') {
        $query = trim((string)($data['query'] ?? ''));
        $primary = $query !== '' ? 'Search results for ' . $query : 'Search';
    } elseif ($template === 'profile') {
        $primary = bms_seo_strip_site_title((string)($data['display_name'] ?? $data['title'] ?? 'Profile'), $siteTitle);
        if ($primary === '') {
            $primary = 'Profile';
        }
    } elseif ($template === 'account') {
        // The Profile editor, as its heading says; every other account screen.
        $primary = !empty($data['user']) && (string)($data['account_section'] ?? '') === 'profile' ? 'Edit Profile' : 'Account';
    } else {
        $primary = bms_seo_strip_site_title((string)($data['page_title'] ?? $data['title'] ?? ''), $siteTitle);
    }

    if ($documentTitle === '') {
        $documentTitle = bms_seo_document_title($primary, 70, $plain && $primary === $providedPrimary);
    }
    if ($socialTitle === '') {
        $socialTitle = $primary !== '' ? $primary : $documentTitle;
    }

    $data['seo_title_primary'] = $data['seo_title_primary'] ?? $primary;
    $data['seo_document_title'] = $data['seo_document_title'] ?? $documentTitle;
    $data['seo_social_title'] = $data['seo_social_title'] ?? $socialTitle;
    $data['title'] = $data['seo_document_title'];

    return $data;
}

function bms_stream_first_sentence(string $body): string
{
    $text = bms_stream_clean_text_for_seo($body);
    if ($text === '') {
        return '';
    }

    if (preg_match('/^(.{20,110}?[.!?])\s/u', $text, $match) === 1) {
        return trim($match[1]);
    }

    return bms_stream_limit_text($text, 90, '');
}

function bms_stream_generated_post_title(string $body, string $createdAt = '', string $featuredMedia = '', array $media = [], int $limit = 70): string
{
    $candidate = bms_stream_first_sentence($body);
    if ($candidate !== '') {
        $candidate = trim($candidate, " \t\n\r\0\x0B.,;:!?");
        return bms_stream_limit_text($candidate, $limit, '…');
    }

    $mediaName = trim((string)($media['original_filename'] ?? $media['filename'] ?? ''));
    if ($mediaName === '' && $featuredMedia !== '') {
        $mediaName = basename($featuredMedia);
    }
    if ($mediaName !== '') {
        $mediaName = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $mediaName) ?? $mediaName;
        $mediaName = str_replace(['-', '_'], ' ', $mediaName);
        $mediaName = trim(preg_replace('/\s+/', ' ', $mediaName) ?? $mediaName);
        if ($mediaName !== '') {
            return bms_stream_limit_text($mediaName, $limit, '…');
        }
    }

    $time = strtotime($createdAt) ?: time();
    return 'Media post from ' . date('M j, Y', $time);
}

function bms_stream_generated_seo_title(string $body, string $createdAt = '', string $featuredMedia = '', array $media = []): string
{
    $postTitle = trim(bms_stream_generated_post_title($body, $createdAt, $featuredMedia, $media, 70));
    if ($postTitle === '') {
        $postTitle = 'Stream update';
    }

    // The post title is plain text: a tag-like code span it keeps stays.
    return bms_stream_limit_text(bms_seo_strip_site_title($postTitle, null, true), 70, '…');
}

/**
 * The description bms_stream_generated_description() makes from a Stream
 * Post's text, or '' when the post has no text to make one from.
 */
function bms_stream_text_description(string $body, int $limit = 160): string
{
    $text = bms_stream_clean_text_for_seo($body);
    return $text !== '' ? bms_stream_limit_text($text, $limit, '…') : '';
}

function bms_stream_generated_description(string $body, string $createdAt = '', string $featuredMedia = '', int $limit = 160): string
{
    $text = bms_stream_text_description($body, $limit);
    if ($text !== '') {
        return $text;
    }

    $site = (string)bms_setting_or_config('site_name');
    $time = strtotime($createdAt) ?: time();
    if (trim($featuredMedia) !== '') {
        return 'Media post from ' . $site . ' on ' . date('F j, Y', $time) . '.';
    }
    return 'Short-form stream post from ' . $site . ' on ' . date('F j, Y', $time) . '.';
}

function bms_stream_slug_base(string $body, string $createdAt = '', array $media = [], string $title = ''): string
{
    $candidate = bms_stream_slug_text_candidate($body, $media, $title);
    return $candidate !== '' ? $candidate : 'stream-post';
}

/**
 * The slug a Stream Post's title, first heading, first sentence, or media
 * file name gives, in that order, or '' when none of them has a Latin letter
 * or digit to make one.
 */
function bms_stream_slug_text_candidate(string $body, array $media = [], string $title = ''): string
{
    $titleCandidate = trim($title);
    if ($titleCandidate !== '' && !bms_stream_title_needs_generation($titleCandidate)) {
        $candidate = bms_stream_slug_candidate_from_text($titleCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $headingCandidate = bms_stream_first_heading_text($body);
    if ($headingCandidate !== '') {
        $candidate = bms_stream_slug_candidate_from_text($headingCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $sentenceCandidate = bms_stream_first_sentence($body);
    if ($sentenceCandidate !== '') {
        $candidate = bms_stream_slug_candidate_from_text($sentenceCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $mediaName = trim((string)($media['original_filename'] ?? $media['filename'] ?? ''));
    if ($mediaName !== '') {
        $mediaName = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $mediaName) ?? $mediaName;
        $mediaName = str_replace(['-', '_'], ' ', $mediaName);
        $candidate = bms_stream_slug_candidate_from_text($mediaName, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function bms_stream_unique_slug(string $baseSlug, string $currentSlug = ''): string
{
    $baseSlug = bms_slugify($baseSlug);
    if ($baseSlug === '') {
        $baseSlug = 'stream-post-' . date('Ymd');
    }

    return bms_first_free_slug($baseSlug, bms_slug_held_by(['stream'], bms_slugify($currentSlug)));
}

/** $base, or the first of $base-2, $base-3, ... that $taken answers false for. */
function bms_first_free_slug(string $base, Closure $taken): string
{
    $slug = $base;
    for ($counter = 2; $taken($slug); $counter++) {
        $slug = $base . '-' . $counter;
    }
    return $slug;
}

/**
 * Answers whether a slug is held by content of $types ('stream', 'page')
 * other than the post at $currentSlug. A file waiting in a Markdown Folders
 * folder holds its slug too: its import replaces a post with the same slug
 * and status.
 *
 * @param list<string> $types
 * @return Closure(string):bool
 */
function bms_slug_held_by(array $types, string $currentSlug): Closure
{
    return static function (string $slug) use ($types, $currentSlug): bool {
        if ($currentSlug !== '' && $slug === $currentSlug) {
            return false;
        }
        foreach ($types as $type) {
            $folder = $type === 'page' ? 'pages/' : '';
            if ((function_exists('bms_database_slug_exists') && bms_database_slug_exists($slug, $currentSlug, $type))
                || is_file(bms_content_path($folder . 'published/' . $slug . '.md'))
                || is_file(bms_content_path($folder . 'drafts/' . $slug . '.md'))) {
                return true;
            }
        }
        return false;
    };
}

function bms_page_generated_seo_title(string $title): string
{
    $pageTitle = trim($title);
    if ($pageTitle === '') {
        $pageTitle = 'Untitled Page';
    }

    return bms_stream_limit_text(bms_seo_strip_site_title($pageTitle), 70, '…');
}

function bms_page_unique_slug(string $baseSlug, string $currentSlug = ''): string
{
    $baseSlug = bms_slug_text($baseSlug);
    if ($baseSlug === '') {
        $baseSlug = 'page';
    }

    $reserved = ['admin', 'assets', 'install', 'stream', 'media', 'feed', 'account', 'profile', 'author', 'comments', 'search', 'page'];
    if (in_array($baseSlug, $reserved, true)) {
        $baseSlug = 'page-' . $baseSlug;
    }

    // A Page slug must also differ from every Stream Post slug.
    return bms_first_free_slug($baseSlug, bms_slug_held_by(['page', 'stream'], bms_slugify($currentSlug)));
}

function bms_page_status_section(string $status): string
{
    return $status === 'published' ? 'pages/published' : 'pages/drafts';
}

function bms_page_slug_needs_generation(string $slug): bool
{
    $rawSlug = trim($slug);
    if ($rawSlug === '') {
        return true;
    }

    $cleanSlug = bms_slug_text($rawSlug);
    if ($cleanSlug === '' || in_array($cleanSlug, ['untitled', 'generated-on-save'], true)) {
        return true;
    }

    return preg_match('/^untitled-\d{8}(?:-\d{6})?$/', $cleanSlug) === 1;
}

function bms_page_prepare_metadata_fields(array $fields, string $body, string $currentSlug = ''): array
{
    require_once __DIR__ . '/renderer.php';
    $title = trim((string)($fields['title'] ?? ''));
    if ($title === '') {
        $title = bms_first_heading($body) ?: 'Untitled Page';
    }

    $slugInput = trim((string)($fields['slug'] ?? ''));
    $slug = bms_page_slug_needs_generation($slugInput) ? bms_page_unique_slug($title, $currentSlug) : bms_page_unique_slug($slugInput, $currentSlug);

    $seoTitle = trim((string)($fields['seo_title'] ?? ''));
    if ($seoTitle === bms_page_generated_seo_title($title) || $seoTitle === $title) {
        $seoTitle = '';
    }

    $description = trim((string)($fields['description'] ?? ''));
    if ($description === '') {
        $description = bms_plain_excerpt($body, 160);
    }

    $fields['title'] = $title;
    $fields['slug'] = $slug;
    $fields['seo_title'] = $seoTitle;
    $fields['description'] = $description;
    $fields['content_type'] = 'page';
    $fields['category'] = 'Page';
    $fields['tags'] = '';

    return $fields;
}

function bms_build_page_markdown_from_request(string $forcedStatus = 'draft', string $currentSlug = ''): string
{
    $body = (string)($_POST['body_markdown'] ?? '');
    $fields = [
        'title' => (string)($_POST['page_title'] ?? ''),
        'slug' => (string)($_POST['page_slug'] ?? ''),
        'status' => $forcedStatus,
        'date' => (string)($_POST['page_date'] ?? date('Y-m-d')),
        'content_type' => 'page',
        'description' => (string)($_POST['page_description'] ?? ''),
        'category' => 'Page',
        'tags' => '',
        'seo_title' => (string)($_POST['page_seo_title'] ?? ''),
        'robots' => (string)($_POST['page_robots'] ?? ''),
    ];
    $fields = bms_page_prepare_metadata_fields($fields, $body, $currentSlug);
    return bms_build_markdown_document($fields, $body);
}

function bms_list_page_records(string $status = 'published'): array
{
    $section = $status === 'published' ? 'pages/published' : 'pages/drafts';
    return array_values(array_filter(bms_list_content_records($section), function (array $page): bool {
        return bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'page')) === 'page';
    }));
}




function bms_stream_slug_needs_generation(string $slug): bool
{
    $slug = bms_slugify($slug);
    if ($slug === '') {
        return true;
    }

    if (in_array($slug, ['untitled', 'generated-on-save'], true)) {
        return true;
    }

    return preg_match('/^(stream|stream-post|untitled)-\d{8}(?:-\d{6})?$/', $slug) === 1;
}

function bms_stream_title_needs_generation(string $title): bool
{
    $title = trim($title);
    if ($title === '' || strtolower($title) === 'untitled') {
        return true;
    }

    return preg_match('/^Stream Post:\s+/i', $title) === 1;
}

function bms_stream_media_context_from_path(string $featuredMedia): array
{
    $featuredMedia = trim($featuredMedia);
    if ($featuredMedia === '') {
        return [];
    }

    return ['filename' => basename($featuredMedia)];
}

function bms_stream_prepare_metadata_fields(array $fields, string $body, string $currentSlug = ''): array
{
    $createdAt = trim((string)($fields['stream_created_at'] ?? $fields['created_at'] ?? $fields['date'] ?? date('Y-m-d H:i:s')));
    $featuredMedia = trim((string)($fields['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($fields['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
        $fields['featured_media'] = $featuredMedia;
        $fields['media_gallery'] = $mediaGallery;
    }
    $mediaContext = bms_stream_media_context_from_path($featuredMedia);
    $metadataBody = $body;
    if (trim($metadataBody) === '' && $featuredMedia === '') {
        $locationLabel = trim((string)($fields['location_name'] ?? $fields['location_area'] ?? $fields['location_locality'] ?? ''));
        if ($locationLabel !== '') {
            $metadataBody = 'Checked in at ' . $locationLabel . '.';
        }
    }

    $manualTitle = trim((string)($fields['title'] ?? ''));
    $title = $manualTitle;
    if (bms_stream_title_needs_generation($title)) {
        $title = bms_stream_admin_title_from_body($metadataBody, $createdAt, $featuredMedia, $mediaContext);
    }

    $slugInput = trim((string)($fields['slug'] ?? ''));
    if (bms_stream_slug_needs_generation($slugInput)) {
        $slug = bms_stream_unique_slug(bms_stream_slug_base($metadataBody, $createdAt, $mediaContext, $manualTitle), $currentSlug);
    } else {
        $slug = bms_slugify($slugInput);
    }

    $seoTitle = trim((string)($fields['seo_title'] ?? ''));
    if ($seoTitle === '') {
        $seoTitle = bms_stream_generated_seo_title($metadataBody, $createdAt, $featuredMedia, $mediaContext);
    }

    $description = trim((string)($fields['description'] ?? ''));
    if ($description === '') {
        $description = bms_stream_generated_description($metadataBody, $createdAt, $featuredMedia);
    }

    $fields['title'] = $title;
    $fields['slug'] = $slug;
    $fields['seo_title'] = $seoTitle;
    $fields['description'] = $description;
    $fields['stream_created_at'] = $createdAt;

    return $fields;
}



function bms_parse_markdown_file(string $file): array
{
    $raw = file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Could not read Markdown file.');
    }
    return bms_parse_markdown_string($raw);
}

/** Windows-1252 text as UTF-8. Every byte has a character, so nothing is lost. */
function bms_windows_1252_to_utf8(string $bytes): string
{
    static $map = null;
    if ($map === null) {
        // Windows-1252 differs from Latin-1 (ISO-8859-1) only in 0x80-0x9F,
        // where it has typographic characters. Its five undefined bytes keep
        // their Latin-1 meaning, as browsers read them.
        $special = [0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D,
            0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178];
        $map = [];
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $code = $special[$byte] ?? $byte;
            $map[chr($byte)] = $code < 0x800
                ? chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F))
                : chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
        }
    }
    return strtr($bytes, $map);
}

/**
 * Markdown bytes as UTF-8 text. A UTF-8 byte order mark is removed. Text
 * that is not UTF-8 is read as Windows-1252, which includes Latin-1, and
 * converted; 'converted' then names that encoding, so the owner can be told.
 * Text Bonumark cannot read, such as UTF-16, is refused: 'problem' says why.
 *
 * @return array{text:string,converted:string,problem:string}
 */
function bms_markdown_text(string $bytes): array
{
    foreach (["\x00\x00\xFE\xFF" => 'UTF-32', "\xFF\xFE\x00\x00" => 'UTF-32', "\xFE\xFF" => 'UTF-16', "\xFF\xFE" => 'UTF-16'] as $mark => $encoding) {
        if (str_starts_with($bytes, $mark)) {
            return ['text' => $bytes, 'converted' => '', 'problem' => 'It is saved as ' . $encoding . '. Save it as UTF-8 and import it again.'];
        }
    }
    $marked = str_starts_with($bytes, "\xEF\xBB\xBF");
    $text = $marked ? substr($bytes, 3) : $bytes;
    if (str_contains($text, "\x00")) {
        return ['text' => $text, 'converted' => '', 'problem' => 'It contains NUL bytes, so it is not plain text. Save it as UTF-8 text and import it again.'];
    }
    if (preg_match('//u', $text) === 1) {
        return ['text' => $text, 'converted' => '', 'problem' => ''];
    }
    if ($marked) {
        return ['text' => $text, 'converted' => '', 'problem' => 'It starts with a UTF-8 byte order mark but is not valid UTF-8. Save it as UTF-8 and import it again.'];
    }
    return ['text' => bms_windows_1252_to_utf8($text), 'converted' => 'Windows-1252', 'problem' => ''];
}

/** What an import tells the owner about a Markdown file it converted from $encoding. */
function bms_markdown_converted_notice(string $name, string $encoding): string
{
    return $name . ' is not UTF-8. It was read as ' . $encoding . ' (Latin-1) and converted to UTF-8; check its accented letters and punctuation.';
}

/**
 * Parse a Markdown document with its front matter. A UTF-8 byte order mark
 * and text in another encoding are handled by bms_markdown_text(); the
 * result's 'encoding_converted' and 'encoding_problem' report what it did.
 */
function bms_parse_markdown_string(string $raw): array
{
    $decoded = bms_markdown_text($raw);
    $raw = $decoded['text'];
    $frontMatter = [];
    $body = $raw;

    if (preg_match('/\A---\R(.*?)\R---\R?(.*)\z/s', $raw, $matches)) {
        $frontMatterRaw = trim($matches[1]);
        $body = $matches[2];
        $frontMatter = bms_parse_front_matter($frontMatterRaw);
    }

    $title = $frontMatter['title'] ?? bms_first_heading($body) ?? 'Untitled';
    $slug = $frontMatter['slug'] ?? bms_slugify($title);
    $description = $frontMatter['description'] ?? '';
    $date = $frontMatter['date'] ?? date('Y-m-d');
    $category = $frontMatter['category'] ?? 'Stream';
    $status = $frontMatter['status'] ?? 'draft';
    $contentType = bms_normalize_content_type((string)($frontMatter['content_type'] ?? $frontMatter['post_type'] ?? 'stream'));
    $tags = bms_normalize_terms($frontMatter['tags'] ?? []);
    $featuredMedia = trim((string)($frontMatter['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], $featuredMedia);
    if ($featuredMedia === '' && $mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }
    $streamCreatedAt = trim((string)($frontMatter['stream_created_at'] ?? $frontMatter['created_at'] ?? ''));
    $seoTitle = trim((string)($frontMatter['seo_title'] ?? ''));
    $robots = trim((string)($frontMatter['robots'] ?? ''));
    $linkPreviewUrl = trim((string)($frontMatter['link_preview_url'] ?? ''));
    $linkPreviewTitle = trim((string)($frontMatter['link_preview_title'] ?? ''));
    $linkPreviewDescription = trim((string)($frontMatter['link_preview_description'] ?? ''));
    $linkPreviewImage = trim((string)($frontMatter['link_preview_image'] ?? ''));
    $linkPreviewSiteName = trim((string)($frontMatter['link_preview_site_name'] ?? ''));
    $locationPlaceId = trim((string)($frontMatter['location_place_id'] ?? ''));
    $locationName = trim((string)($frontMatter['location_name'] ?? ''));
    $locationCategory = trim((string)($frontMatter['location_category'] ?? ''));
    $locationArea = trim((string)($frontMatter['location_area'] ?? ''));
    $locationLocality = trim((string)($frontMatter['location_locality'] ?? ''));
    $locationRegion = trim((string)($frontMatter['location_region'] ?? ''));
    $locationCountry = trim((string)($frontMatter['location_country'] ?? ''));
    $locationDisplayMode = trim((string)($frontMatter['location_display_mode'] ?? ''));

    $category = trim((string)(is_array($category) ? reset($category) : $category));
    if ($category === '') {
        $category = 'Stream';
    }

    return [
        'front_matter' => $frontMatter,
        'body' => $body,
        'title' => trim((string)$title),
        'slug' => bms_slugify((string)$slug),
        'description' => trim((string)$description),
        'date' => trim((string)$date),
        'category' => $category,
        'category_slug' => bms_slugify($category),
        'tags' => $tags,
        'tag_slugs' => array_map('bms_slugify', $tags),
        'status' => trim((string)$status),
        'content_type' => $contentType,
        'post_type' => $contentType,
        'featured_media' => $featuredMedia,
        'media_gallery' => $mediaGallery,
        'stream_created_at' => $streamCreatedAt,
        'seo_title' => $seoTitle,
        'robots' => $robots,
        'link_preview_url' => $linkPreviewUrl,
        'link_preview_title' => $linkPreviewTitle,
        'link_preview_description' => $linkPreviewDescription,
        'link_preview_image' => $linkPreviewImage,
        'link_preview_site_name' => $linkPreviewSiteName,
        'location_place_id' => $locationPlaceId,
        'location_name' => $locationName,
        'location_category' => $locationCategory,
        'location_area' => $locationArea,
        'location_locality' => $locationLocality,
        'location_region' => $locationRegion,
        'location_country' => $locationCountry,
        'location_display_mode' => $locationDisplayMode,
        'raw' => $raw,
        'encoding_converted' => $decoded['converted'],
        'encoding_problem' => $decoded['problem'],
    ];
}

/**
 * Read one front matter value. A value written by bms_front_matter_quote()
 * is a double-quoted string with backslash and quote escaped; it is decoded
 * exactly, so build and parse round-trip without changing the text. Any
 * other value keeps the earlier lenient handling of surrounding quotes.
 */
function bms_parse_front_matter_value(string $value): string
{
    $value = trim($value);
    $length = strlen($value);
    if ($length >= 2 && $value[0] === '"' && $value[$length - 1] === '"') {
        $escapes = 0;
        for ($index = $length - 2; $index >= 1 && $value[$index] === '\\'; $index--) {
            $escapes++;
        }
        if ($escapes % 2 === 0) {
            $inner = substr($value, 1, -1);
            $decoded = preg_replace_callback('/\\\\(["\\\\])/', static fn(array $match): string => $match[1], $inner);
            return is_string($decoded) ? $decoded : $inner;
        }
    }
    return trim($value, '"\'');
}

function bms_parse_front_matter(string $raw): array
{
    $data = [];
    $lines = preg_split('/\R/u', $raw) ?: [];
    $currentKey = null;

    foreach ($lines as $line) {
        if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $m)) {
            $currentKey = $m[1];
            $data[$currentKey] = bms_parse_front_matter_value($m[2]);
            continue;
        }

        if ($currentKey && preg_match('/^\s*-\s*(.+)$/', $line, $m)) {
            if (!is_array($data[$currentKey])) {
                $data[$currentKey] = $data[$currentKey] === '' ? [] : [$data[$currentKey]];
            }
            $data[$currentKey][] = bms_parse_front_matter_value($m[1]);
        }
    }

    return $data;
}

function bms_normalize_terms(mixed $value): array
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        $terms = preg_split('/\s*,\s*/', $value) ?: [];
    } elseif (is_array($value)) {
        $terms = $value;
    } else {
        $terms = [];
    }

    $clean = [];
    foreach ($terms as $term) {
        if (is_array($term)) {
            continue;
        }
        $term = trim((string)$term);
        $term = trim($term, '"\'');
        if ($term === '') {
            continue;
        }
        $key = strtolower($term);
        if (!isset($clean[$key])) {
            $clean[$key] = $term;
        }
    }

    return array_values($clean);
}


function bms_normalize_media_gallery(mixed $value, string $featuredMedia = ''): array
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            $items = [];
        } elseif (str_starts_with($value, '[')) {
            $decoded = json_decode($value, true);
            $items = is_array($decoded) ? $decoded : [$value];
        } else {
            $items = [$value];
        }
    } elseif (is_array($value)) {
        $items = $value;
    } else {
        $items = [];
    }

    $featuredMedia = trim(str_replace('\\', '/', $featuredMedia));
    if ($featuredMedia !== '') {
        array_unshift($items, $featuredMedia);
    }

    $clean = [];
    foreach ($items as $item) {
        if (is_array($item) || is_object($item)) {
            continue;
        }
        $item = trim(str_replace('\\', '/', (string)$item));
        $item = trim($item, "\r\n\t ");
        if ($item === '' || str_contains($item, "\0") || preg_match('/[\r\n]/', $item) === 1) {
            continue;
        }
        $key = strtolower($item);
        if (!isset($clean[$key])) {
            $clean[$key] = $item;
        }
        if (count($clean) >= 4) {
            break;
        }
    }

    return array_values($clean);
}


function bms_front_matter_quote(string $value): string
{
    $value = str_replace(["\r\n", "\r", "\n"], ' ', trim($value));
    $value = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    return '"' . $value . '"';
}

function bms_build_markdown_document(array $fields, string $body): string
{
    $title = trim((string)($fields['title'] ?? 'Untitled'));
    if ($title === '') {
        $title = 'Untitled';
    }

    $slug = bms_slugify((string)($fields['slug'] ?? $title));
    $status = trim((string)($fields['status'] ?? 'draft'));
    if (!in_array($status, ['draft', 'published', 'scheduled'], true)) {
        $status = 'draft';
    }

    $date = trim((string)($fields['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }

    $description = trim((string)($fields['description'] ?? ''));
    $contentType = bms_normalize_content_type((string)($fields['content_type'] ?? $fields['post_type'] ?? 'stream'));
    $category = $contentType === 'page' ? 'Page' : 'Stream';

    $tags = bms_normalize_terms($fields['tags'] ?? []);
    $featuredMedia = trim((string)($fields['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($fields['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
        $fields['featured_media'] = $featuredMedia;
    }

    $lines = [
        '---',
        'title: ' . bms_front_matter_quote($title),
        'slug: ' . bms_front_matter_quote($slug),
        'status: ' . bms_front_matter_quote($status),
        'content_type: ' . bms_front_matter_quote($contentType),
        'date: ' . $date,
        'description: ' . bms_front_matter_quote($description),
        'category: ' . bms_front_matter_quote($category),
    ];

    if ($tags) {
        $lines[] = 'tags:';
        foreach ($tags as $tag) {
            $lines[] = '  - ' . bms_front_matter_quote($tag);
        }
    } else {
        $lines[] = 'tags: ""';
    }

    foreach (['featured_media', 'stream_created_at', 'scheduled_at', 'seo_title', 'robots', 'link_preview_url', 'link_preview_title', 'link_preview_description', 'link_preview_image', 'link_preview_site_name', 'location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode'] as $streamKey) {
        $streamValue = trim((string)($fields[$streamKey] ?? ''));
        if ($streamValue !== '') {
            $lines[] = $streamKey . ': ' . bms_front_matter_quote($streamValue);
        }
    }

    if (count($mediaGallery) > 1) {
        $lines[] = 'media_gallery:';
        foreach ($mediaGallery as $galleryItem) {
            $lines[] = '  - ' . bms_front_matter_quote((string)$galleryItem);
        }
    }

    $lines[] = '---';

    $body = str_replace(["\r\n", "\r"], "\n", trim($body));
    if ($body === '') {
        $hasStreamMedia = $contentType === 'stream' && trim((string)($fields['featured_media'] ?? '')) !== '';
        $hasStreamLocation = $contentType === 'stream' && (int)($fields['location_place_id'] ?? 0) > 0;
        if (!$hasStreamMedia && !$hasStreamLocation) {
            $body = '# ' . $title . "\n\nStart writing here.";
        }
    }

    return implode("\n", $lines) . "\n\n" . $body . ($body !== '' ? "\n" : '');
}

function bms_existing_stream_front_matter_for_slug(string $slug): array
{
    $slug = bms_slugify($slug);
    if ($slug === '' || !function_exists('bms_find_database_content_by_slug_status')) {
        return [];
    }
    foreach (['published', 'scheduled', 'draft'] as $status) {
        try {
            $page = bms_find_database_content_by_slug_status($slug, $status, 'stream');
            if ($page && is_array($page['front_matter'] ?? null)) {
                return $page['front_matter'];
            }
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_existing_stream_front_matter_for_slug', $e);
            return [];
        }
    }
    return [];
}

function bms_stream_link_preview_request_fields(string $currentSlug = ''): array
{
    $keys = ['link_preview_url', 'link_preview_title', 'link_preview_description', 'link_preview_image', 'link_preview_site_name'];
    if (array_key_exists('link_preview_enabled', $_POST)) {
        if ((string)($_POST['link_preview_enabled'] ?? '0') !== '1') {
            return [];
        }
        $fields = [];
        foreach ($keys as $key) {
            $fields[$key] = trim((string)($_POST[$key] ?? ''));
        }
        return trim((string)$fields['link_preview_url']) !== '' ? $fields : [];
    }

    $existing = bms_existing_stream_front_matter_for_slug($currentSlug);
    $fields = [];
    foreach ($keys as $key) {
        $fields[$key] = trim((string)($existing[$key] ?? ''));
    }
    return trim((string)$fields['link_preview_url']) !== '' ? $fields : [];
}

function bms_build_markdown_from_request(string $forcedStatus = 'draft', string $currentSlug = ''): string
{
    $body = (string)($_POST['body_markdown'] ?? '');
    $fields = [
        'title' => (string)($_POST['stream_title'] ?? ''),
        'slug' => (string)($_POST['stream_slug'] ?? ''),
        'status' => $forcedStatus,
        'date' => (string)($_POST['stream_date'] ?? date('Y-m-d')),
        'content_type' => 'stream',
        'description' => (string)($_POST['stream_description'] ?? ''),
        'category' => 'Stream',
        'tags' => '',
        'featured_media' => (string)($_POST['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($_POST['media_gallery'] ?? [], (string)($_POST['featured_media'] ?? '')),
        'stream_created_at' => (string)($_POST['stream_created_at'] ?? ($_POST['stream_date'] ?? date('Y-m-d H:i:s'))),
        'scheduled_at' => (string)($_POST['stream_scheduled_at_utc'] ?? ''),
        'seo_title' => (string)($_POST['stream_seo_title'] ?? ''),
        'robots' => (string)($_POST['stream_robots'] ?? ''),
    ];
    $fields = array_merge($fields, bms_stream_link_preview_request_fields($currentSlug));
    if (function_exists('bms_place_request_fields')) {
        $fields = array_merge($fields, bms_place_request_fields($currentSlug));
    }
    $fields = bms_stream_prepare_metadata_fields($fields, $body, $currentSlug);

    return bms_build_markdown_document($fields, $body);
}

function bms_first_heading(string $body): ?string
{
    if (preg_match('/^#\s+(.+)$/m', $body, $m)) {
        return trim($m[1]);
    }
    return null;
}

/**
 * The folders Markdown Folders imports, by the section each holds, with their
 * paths from the site root. The import and System Check both read this list,
 * so the folders System Check names are the folders that are imported.
 *
 * @return array<string,string>
 */
function bms_markdown_folder_sections(): array
{
    return [
        'drafts' => '_bonumark_stream/content/drafts',
        'published' => '_bonumark_stream/content/published',
        'pages/drafts' => '_bonumark_stream/content/pages/drafts',
        'pages/published' => '_bonumark_stream/content/pages/published',
    ];
}

/**
 * System Check's report of the folders Markdown Folders imports. It warns
 * about a folder PHP cannot read, and about Markdown files left in
 * _bonumark_stream/content/import-markdown/, which earlier versions of this
 * check named but Markdown Folders has never read.
 *
 * @return array{label:string,status:string,message:string}
 */
function bms_markdown_folders_check_item(): array
{
    $folders = bms_markdown_folder_sections();
    $message = 'Markdown Folders imports the .md files in ' . $folders['drafts'] . '/ and ' . $folders['published'] . '/ as Stream Posts, and in '
        . $folders['pages/drafts'] . '/ and ' . $folders['pages/published'] . '/ as Pages, each as a draft or published by its folder. Create a folder with FTP or SFTP if it is not there yet.';
    $problems = [];
    foreach ($folders as $section => $relative) {
        $path = bms_content_path($section);
        if (is_dir($path) && !is_readable($path)) {
            $problems[] = $relative . '/ is not readable by the PHP process, so its files are not imported.';
        }
    }
    $unread = glob(bms_content_path('import-markdown') . '/*.md') ?: [];
    if ($unread !== []) {
        $problems[] = count($unread) . ' Markdown file(s) in _bonumark_stream/content/import-markdown/ are not imported. Move them into one of these folders.';
    }
    return [
        'label' => 'Markdown Folders',
        'status' => $problems === [] ? 'pass' : 'warn',
        'message' => $message . ($problems === [] ? '' : ' ' . implode(' ', $problems)),
    ];
}

/**
 * The Markdown files of one Markdown Folders folder, parsed. $notes names, by
 * section/filename, each file left out with the reason ('refused') and each
 * file converted to UTF-8 with the encoding it was read as ('converted').
 */
function bms_list_import_markdown_files(string $section, ?array &$notes = null): array
{
    $notes = ['refused' => [], 'converted' => []];
    $dir = bms_content_path($section);
    if (!is_dir($dir)) {
        return [];
    }

    $files = glob($dir . '/*.md') ?: [];
    $items = [];
    foreach ($files as $file) {
        $name = $section . '/' . basename($file);
        try {
            $parsed = bms_parse_markdown_file($file);
        } catch (Throwable $e) {
            $notes['refused'][$name] = 'It could not be read. Check that the PHP process can read it.';
            continue;
        }
        if ($parsed['encoding_problem'] !== '') {
            $notes['refused'][$name] = $parsed['encoding_problem'];
            continue;
        }
        if ($parsed['encoding_converted'] !== '') {
            $notes['converted'][$name] = $parsed['encoding_converted'];
        }
        $parsed['filename'] = basename($file);
        $parsed['path'] = $file;
        $parsed['section'] = $section;
        $parsed['content_storage'] = 'import-markdown';
        $items[] = $parsed;
    }

    usort($items, function ($a, $b) {
        return strcmp($b['date'] ?? '', $a['date'] ?? '');
    });

    return $items;
}

function bms_list_content_records(string $section): array
{
    if (function_exists('bms_database_content_enabled') && function_exists('bms_database_content_columns_ready') && bms_database_content_enabled() && bms_database_content_columns_ready()) {
        try {
            return bms_list_database_content_for_section($section);
        } catch (Throwable $e) {
            return [];
        }
    }

    return [];
}


function bms_write_file(string $path, string $contents): void
{
    $dir = dirname($path);
    if (!is_dir($dir) && !mkdir($dir, 0755, true)) {
        throw new RuntimeException('Could not create the folder ' . bms_site_path_label($dir) . '. Check that its parent folder is writable.');
    }
    if (file_put_contents($path, $contents) === false) {
        throw new RuntimeException('Could not write ' . bms_site_path_label($path) . '. Check that its folder is writable and the server has free space.');
    }
}

function bms_delete_directory(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = array_diff(scandir($dir) ?: [], ['.', '..']);
    foreach ($items as $item) {
        $path = $dir . '/' . $item;
        is_dir($path) ? bms_delete_directory($path) : unlink($path);
    }
    rmdir($dir);
}


function bms_normalize_content_type(string $type): string
{
    $type = strtolower(trim($type));
    if ($type === 'page') {
        return 'page';
    }
    // Legacy content-type values are tolerated and treated as stream posts.
    return 'stream';
}


function bms_homepage_mode(): string
{
    return 'stream';
}

function bms_stream_show_dates(): bool
{
    return (string)bms_setting_or_config('stream_show_dates') === '1';
}


function bms_stream_index_policy(): string
{
    $policy = (string)bms_setting_or_config('stream_index_policy');
    return in_array($policy, ['all', 'smart', 'noindex'], true) ? $policy : 'smart';
}



function bms_stream_posts_per_page(): int
{
    $count = (int)bms_setting_or_config('stream_posts_per_page');
    if ($count < 1) {
        return 1;
    }
    if ($count > 100) {
        return 100;
    }
    return $count;
}

function bms_is_stream_post(array $page): bool
{
    return bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'stream')) === 'stream';
}

function bms_filter_stream_posts(array $pages): array
{
    return array_values(array_filter($pages, 'bms_is_stream_post'));
}

/** Reply placement is independent of publication/federation eligibility. */
function bms_filter_main_stream_posts(array $pages): array
{
    $pages = bms_filter_stream_posts($pages);
    if (!$pages || !bms_is_installed() || !function_exists('bms_db')
        || !bms_database_table_exists(bms_db(), bms_table('activitypub_reply_targets'))) {
        return $pages;
    }
    $replyIds = array_fill_keys(array_map('intval', bms_db()->query('SELECT post_id FROM ' . bms_table('activitypub_reply_targets'))->fetchAll(PDO::FETCH_COLUMN)), true);
    return array_values(array_filter($pages, static fn(array $page): bool => !isset($replyIds[(int)($page['post_id'] ?? $page['id'] ?? 0)])));
}

/**
 * $value as a Unix time, read in $timezone (PHP's default zone when null)
 * unless it names its own offset; null when $value is '' or not a date.
 */
function bms_parse_timestamp(string $value, ?DateTimeZone $timezone = null): ?int
{
    if ($value === '') {
        return null;
    }
    try {
        return (new DateTimeImmutable($value, $timezone))->getTimestamp();
    } catch (Throwable $e) {
        return null;
    }
}

function bms_datetime_sort_timestamp(string $raw, ?DateTimeZone $timezone = null): int
{
    $raw = trim($raw);
    return bms_parse_timestamp($raw, $timezone) ?? (int)strtotime($raw);
}

function bms_stream_sort_timestamp(array $page): int
{
    $status = (string)($page['content_status'] ?? $page['status'] ?? '');
    $scheduledAt = trim((string)($page['scheduled_at'] ?? ($page['front_matter']['scheduled_at'] ?? '')));
    $publishedAt = trim((string)($page['published_at'] ?? ''));

    if (($status === 'scheduled' || $status === 'published') && $scheduledAt !== '') {
        return bms_datetime_sort_timestamp($scheduledAt, bms_utc_timezone());
    }

    if ($status === 'published' && $publishedAt !== '') {
        return bms_datetime_sort_timestamp(
            $publishedAt,
            bms_stream_published_at_is_utc($page) ? bms_utc_timezone() : bms_site_timezone()
        );
    }

    $raw = trim((string)($page['stream_created_at'] ?? $page['front_matter']['stream_created_at'] ?? ''));
    if ($raw === '') {
        $raw = $publishedAt !== '' ? $publishedAt : (string)($page['date'] ?? '');
    }
    return bms_datetime_sort_timestamp($raw);
}

function bms_sort_stream_posts(array $pages): array
{
    usort($pages, function (array $a, array $b): int {
        $aTime = bms_stream_sort_timestamp($a);
        $bTime = bms_stream_sort_timestamp($b);
        if ($aTime !== $bTime) {
            return $bTime <=> $aTime;
        }
        return strcmp((string)($b['filename'] ?? ''), (string)($a['filename'] ?? ''));
    });
    return $pages;
}

function bms_stream_preview_text(array $page, int $limit = 90): string
{
    $body = bms_stream_clean_text_for_seo((string)($page['body'] ?? ''));
    if ($body === '') {
        return trim((string)($page['description'] ?? '')) ?: 'Media post';
    }
    return bms_stream_limit_text($body, $limit, '…');
}

function bms_stream_admin_title_from_body(string $body, string $createdAt = '', string $featuredMedia = '', array $media = []): string
{
    return bms_stream_generated_post_title($body, $createdAt, $featuredMedia, $media, 70);
}


function bms_autosave_enabled(): bool
{
    return (string)bms_setting_or_config('autosave_enabled', '1') === '1';
}


function bms_default_editor_mode(): string
{
    $mode = (string)bms_setting_or_config('default_editor_mode', 'visual');
    return in_array($mode, ['visual', 'markdown'], true) ? $mode : 'visual';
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

function bms_version(): string
{
    $versionFile = bms_root_path('VERSION');
    if (is_file($versionFile)) {
        $version = trim((string)file_get_contents($versionFile));
        if ($version !== '') {
            return $version;
        }
    }

    $configured = trim((string)(bms_config()['version'] ?? ''));
    if ($configured !== '') {
        return $configured;
    }

    return 'unknown';
}


function bms_abort_request(string $message, int $status = 400): void
{
    http_response_code($status);
    if (!headers_sent()) {
        header('Content-Type: text/plain; charset=utf-8');
    }
    echo $message;
    exit;
}

function bms_flash(string $message, string $type = 'info'): void
{
    $_SESSION['flash'][] = ['message' => $message, 'type' => $type];
}

function bms_get_flash(): array
{
    $messages = $_SESSION['flash'] ?? [];
    unset($_SESSION['flash']);
    return $messages;
}

/**
 * Note that the server saved a post the editor may have kept a browser copy
 * of. When autosave fails, the editor keeps a full copy of the post in the
 * browser's localStorage under its autosave key. Once the post is saved, the
 * next Admin page names that key, and assets/admin.js deletes the copy. The
 * key is noted with the older key the same editor screen used.
 */
function bms_note_saved_editor_copy(string $key): void
{
    $key = trim($key);
    if (session_status() !== PHP_SESSION_ACTIVE || preg_match('/^bonumark-autosave:[^\s"\'<>\\\\]{1,300}$/', $key) !== 1) {
        return;
    }
    $keys = is_array($_SESSION['bms_saved_editor_copies'] ?? null) ? $_SESSION['bms_saved_editor_copies'] : [];
    $keys[] = $key;
    if (preg_match('/^(bonumark-autosave:.+?):(?:file:.+|new-stream-post)$/', $key, $older) === 1) {
        $keys[] = $older[1];
    }
    $_SESSION['bms_saved_editor_copies'] = array_slice(array_values(array_unique(array_filter($keys, 'is_string'))), -20);
}

/** The editor copies noted since the last Admin page, which are then forgotten. */
function bms_take_saved_editor_copies(): array
{
    $keys = is_array($_SESSION['bms_saved_editor_copies'] ?? null) ? $_SESSION['bms_saved_editor_copies'] : [];
    unset($_SESSION['bms_saved_editor_copies']);
    return array_values(array_filter($keys, 'is_string'));
}

/**
 * Deletes the signed-in user's server autosave of the post just saved: the
 * record under the autosave_key its editor sent. Call it only once the save
 * has succeeded. The key must name that post, by its file ($file, as the
 * editor opened it) or, for a new post, as a new post, so a save never
 * deletes another post's autosave.
 */
function bms_clear_submitted_autosave(string $file = ''): void
{
    $key = trim((string)($_POST['autosave_key'] ?? ''));
    $names = $file !== '' ? ':file:' . basename($file) : ':new-stream-post';
    if (preg_match('/^bonumark-autosave:\/[^\s:"\'<>\\\\]*' . preg_quote($names, '/') . '$/', $key) !== 1 || !function_exists('bms_delete_autosave')) {
        return;
    }
    bms_delete_autosave($key);
}

/**
 * The address fragment that sends the page loaded after a successful
 * sign-out the code the sign-out form sent, so assets/sign-out.js there
 * deletes the editor's browser copies. Empty when the form sent no code.
 */
function bms_signed_out_fragment(): string
{
    $code = (string)($_POST['sign_out_code'] ?? '');
    return preg_match('/^[0-9a-f]{32}$/', $code) === 1 ? '#bonumark-signed-out=' . $code : '';
}


/**
 * True when the visitor reached this site over HTTPS.
 *
 * The web server says so in PHP's HTTPS variable for a connection it took
 * over TLS. Behind a reverse proxy that ends TLS itself, the proxy says so
 * in X-Forwarded-Proto, which is honored only from a proxy listed in
 * config.php's trusted_proxies: from any other address, it is a header the
 * client chose, and is ignored.
 */
function bms_is_https(): bool
{
    return bms_is_https_from(
        (string)($_SERVER['HTTPS'] ?? ''),
        (string)($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''),
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        bms_trusted_proxy_ranges(bms_config()['trusted_proxies'] ?? [])
    );
}

/**
 * Whether a request is HTTPS, from PHP's HTTPS variable $https, the
 * X-Forwarded-Proto value $forwardedProto, and the connecting address
 * $remoteAddress. X-Forwarded-Proto counts only when $remoteAddress is in
 * $trustedProxies. When proxies list a protocol each, as in "https, http",
 * the first is the one the visitor used.
 *
 * @param list<array{0:string,1:int}> $trustedProxies From bms_trusted_proxy_ranges().
 */
function bms_is_https_from(string $https, string $forwardedProto, string $remoteAddress, array $trustedProxies): bool
{
    if ($https !== '' && $https !== '0' && $https !== 'off') {
        return true;
    }
    if (trim($forwardedProto) === '' || $trustedProxies === [] || !bms_address_in_ranges(trim($remoteAddress), $trustedProxies)) {
        return false;
    }
    return strtolower(trim(explode(',', $forwardedProto)[0])) === 'https';
}

function bms_session_cookie_path(): string
{
    $base = bms_base_path();
    return $base !== '' ? rtrim($base, '/') . '/' : '/';
}

function bms_session_cookie_name(): string
{
    $base = bms_base_path();
    if ($base === '') {
        return 'bms_session_root';
    }
    return 'bms_session_' . substr(hash('sha256', $base), 0, 16);
}

/**
 * Accept same-site browser requests and browser/OS handoffs with no Origin.
 * A hostile cross-site form supplies an untrusted Origin or Sec-Fetch-Site.
 */
function bms_request_origin_is_same_site_or_absent(): bool
{
    $origin = trim((string)($_SERVER['HTTP_ORIGIN'] ?? ''));
    if ($origin === '') {
        $fetchSite = strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? '')));
        return $fetchSite !== 'cross-site';
    }

    $host = strtolower(trim((string)($_SERVER['HTTP_HOST'] ?? '')));
    if ($host === '') {
        return false;
    }
    $scheme = bms_is_https() ? 'https' : 'http';
    $expected = $scheme . '://' . $host;
    return hash_equals($expected, rtrim($origin, '/'));
}

/**
 * Log an exception without secrets. Admin screens show the owner a short
 * reason, so the detail that explains a failure (a server path, a database
 * error, a transport error) is kept here: each earlier exception it was
 * thrown from is logged after it, with its class.
 */
function bms_log_sanitized_exception(string $context, Throwable $e, string $kind = 'admin error'): void
{
    $context = preg_replace('/[^a-z0-9._-]+/i', '-', trim($context)) ?: 'application';
    $parts = [];
    for ($current = $e, $depth = 0; $current !== null && $depth < 5; $current = $current->getPrevious(), $depth++) {
        $message = str_replace(["\r", "\n"], ' ', trim($current->getMessage()));
        $message = preg_replace('/\b(password|pass|token|secret|api[_ -]?key|cron[_ -]?key|authorization|cookie|session(?:[_ -]?id)?)\s*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1=[redacted]', $message) ?? $message;
        $message = preg_replace('/\b(?:bms[a-z0-9_-]{10,}|[a-f0-9]{48,})\b/i', '[redacted]', $message) ?? $message;
        if (strlen($message) > 900) {
            $message = substr($message, 0, 900) . '…';
        }
        $parts[] = $depth === 0 ? $message : 'Caused by ' . get_class($current) . ': ' . $message;
    }
    error_log('Bonumark Stream ' . $kind . ' [' . $context . ']: ' . implode(' | ', $parts));
}

function bms_log_admin_exception(string $context, Throwable $e): void
{
    bms_log_sanitized_exception($context, $e);
}

/**
 * A lookup that answers a database error with its default, such as a
 * setting's fallback, no post, or an empty list, keeps the page working:
 * the error log says why it shows less. Each lookup is logged once a
 * request, as "Bonumark Stream lookup failed [lookup]: ...", with secrets
 * redacted (bms_log_sanitized_exception()).
 */
function bms_log_lookup_failure(string $lookup, Throwable $e): void
{
    static $logged = [];
    if (isset($logged[$lookup])) {
        return;
    }
    $logged[$lookup] = true;
    bms_log_sanitized_exception($lookup, $e, 'lookup failed');
}

/**
 * The message of a failure that Bonumark wrote for people to read, or ''.
 *
 * Bonumark throws a RuntimeException or an InvalidArgumentException, or one
 * of its own subclasses of either, with a message written for the owner or a
 * Remote API client, such as why a package, an image or a field was refused.
 * A database error (PDOException, itself a RuntimeException), another
 * subclass PHP or a library raises, an error PHP raises, and anything else
 * can carry internal detail, so its message is never shown or stored for
 * people: Admin screens, Remote API answers, ActivityPub records, System
 * Check and import results show a general message instead, and the error
 * log keeps the detail.
 */
function bms_bonumark_exception_message(Throwable $e): string
{
    $class = get_class($e);
    $bonumarkClass = stripos($class, 'bms') === 0;
    $ownMessage = ($e instanceof RuntimeException && !$e instanceof PDOException && ($class === RuntimeException::class || $bonumarkClass))
        || ($e instanceof InvalidArgumentException && ($class === InvalidArgumentException::class || $bonumarkClass));
    return $ownMessage ? trim($e->getMessage()) : '';
}

/**
 * The message an Admin screen shows for an action that failed: Bonumark's
 * own (bms_bonumark_exception_message()), or the screen's general $fallback.
 * The Admin catch that calls it logs the failure.
 */
function bms_admin_exception_message(Throwable $e, string $fallback): string
{
    $message = bms_bonumark_exception_message($e);
    return $message !== '' ? $message : $fallback;
}

/**
 * The message a record or a result keeps for a failure outside an Admin
 * screen's own catch, such as an ActivityPub delivery or an import result:
 * Bonumark's own message, or $fallback. A failure that gets $fallback is
 * logged in full under $logContext, so its detail is not lost.
 */
function bms_failure_message(Throwable $e, string $fallback, string $logContext): string
{
    $message = bms_bonumark_exception_message($e);
    if ($message !== '') {
        return $message;
    }
    bms_log_sanitized_exception($logContext, $e);
    return $fallback;
}

/** Flash bms_admin_exception_message() for a failed Admin action. */
function bms_admin_flash_exception(Throwable $e, string $fallback, string $type = 'error'): void
{
    bms_flash(bms_admin_exception_message($e, $fallback), $type);
}

/**
 * True when assets/admin-steps.js sent this step of an export or an import
 * itself, asking with Accept: application/json for the step's result
 * instead of a flash and a redirect. A form sent without JavaScript asks
 * for a page.
 */
function bms_admin_step_wants_json(): bool
{
    return str_contains(strtolower((string)($_SERVER['HTTP_ACCEPT'] ?? '')), 'application/json');
}

/**
 * Send the headers of a JSON answer: its Content-Type, its Cache-Control
 * unless $cacheControl is '', and Pragma: no-cache for older caches when
 * $pragma is true. The composer and the analytics collector spell the
 * charset UTF-8, as they always have; every other answer says utf-8.
 */
function bms_json_headers(string $cacheControl = 'no-store', bool $pragma = false, string $charset = 'utf-8'): void
{
    header('Content-Type: application/json; charset=' . $charset);
    if ($cacheControl !== '') {
        header('Cache-Control: ' . $cacheControl);
    }
    if ($pragma) {
        header('Pragma: no-cache');
    }
}

/**
 * Answer a step assets/admin-steps.js sent, and stop. $state is what
 * admin-steps.js does next: 'continue' sends the next step, 'ready'
 * downloads the finished export, 'done' opens $payload['url'], where a flash
 * says how it ended, and 'stopped' shows $payload['message'] and offers
 * Continue when $payload['can_continue'] is true.
 */
function bms_admin_step_json(string $state, array $payload = []): never
{
    bms_json_headers('no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode(['state' => $state] + $payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function bms_start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');

    $secure = bms_is_https();
    session_name(bms_session_cookie_name());
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => bms_session_cookie_path(),
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function bms_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }

    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: same-origin');
    header('Permissions-Policy: geolocation=(self), microphone=(), camera=()');
    header("Content-Security-Policy: default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data: blob: https: http:; style-src 'self'; script-src 'self'");
}

function bms_password_policy_error(string $password, string $username = '', string $email = ''): ?string
{
    $passwordLength = strlen($password);
    if ($passwordLength < 12) {
        return 'Password must be at least 12 characters.';
    }

    if ($passwordLength > 128) {
        return 'Password must be 128 characters or fewer.';
    }

    $lowerPassword = strtolower($password);
    $common = [
        'password', 'password1', 'password12', 'password123', 'admin123456',
        'changeme', 'change-this-password', 'qwerty123456', 'letmein123456',
        'bonumark123', '123456789012', '111111111111', 'aaaaaaaaaaaa'
    ];
    foreach ($common as $bad) {
        if ($lowerPassword === $bad || str_contains($lowerPassword, $bad)) {
            return 'Password is too common. Use a stronger unique password.';
        }
    }

    $normalizedUsername = strtolower(trim($username));
    if ($normalizedUsername !== '' && $lowerPassword === $normalizedUsername) {
        return 'Password cannot match the username.';
    }

    $normalizedEmail = strtolower(trim($email));
    if ($normalizedEmail !== '' && $lowerPassword === $normalizedEmail) {
        return 'Password cannot match the email address.';
    }

    if ($passwordLength < 20) {
        $classes = 0;
        $classes += preg_match('/[a-z]/', $password) ? 1 : 0;
        $classes += preg_match('/[A-Z]/', $password) ? 1 : 0;
        $classes += preg_match('/[0-9]/', $password) ? 1 : 0;
        $classes += preg_match('/[^A-Za-z0-9]/', $password) ? 1 : 0;
        if ($classes < 3) {
            return 'Password must use at least three of these: lowercase letters, uppercase letters, numbers, and symbols. A 20+ character passphrase is also accepted.';
        }
    }

    return null;
}

function bms_validate_password_policy(string $password, string $username = '', string $email = ''): void
{
    $error = bms_password_policy_error($password, $username, $email);
    if ($error !== null) {
        throw new RuntimeException($error);
    }
}

/**
 * The security salt from _bonumark_stream/config.php, or '' when none is
 * set. The installer writes a random one of 64 characters. Every salted hash
 * comes from it, through bms_salted_hash(), and so do the keys that protect
 * the SMTP password, the ActivityPub signing key and form tokens. Nothing
 * ever changes it: System Check reports one that is missing or short.
 */
function bms_security_salt(): string
{
    $salt = bms_config()['security_salt'] ?? '';
    return is_scalar($salt) ? (string)$salt : '';
}

/**
 * The salted hash of $value for $purpose: of a client address or network, a
 * browser's User-Agent, a like key, an API token, or a rate-limit key. This
 * is the only place they are made.
 *
 * Each purpose keeps the construction it has always had, so a hash stored by
 * an earlier version still matches the hash made now, and without a salt
 * each is made as it always was. scripts/salted-hash-test.php checks every
 * stored one against the hashes earlier versions made.
 */
function bms_salted_hash(string $purpose, string $value): string
{
    $salt = bms_security_salt();
    return match ($purpose) {
        // Stored: comments.ip_hash ('network'), comments.user_agent_hash and
        // remembered devices stored before they were bound to the browser
        // family and platform ('browser'), and stream_likes.visitor_hash
        // ('like-key').
        'network', 'browser', 'like-key' => hash('sha256', $value . '|' . $salt),
        // Stored: password_reset_tokens.requested_ip_hash.
        'password-recovery' => hash('sha256', $value . '|password-recovery|' . $salt),
        // Stored: remember_tokens.user_agent_hash, of "family\0platform".
        'remembered-device' => hash('sha256', "remembered-device\0" . $value . "\0" . $salt),
        // Stored: api_audit_log.ip_hash, api_tokens.last_used_ip_hash and
        // api_audit_log.user_agent_hash.
        'api-address', 'api-browser' => hash_hmac('sha256', $value, $salt),
        // Stored: api_tokens.token_hash. Without a salt it has always been
        // made with its own key, so tokens created then keep working.
        'api-token' => hash_hmac('sha256', $value, $salt !== '' ? $salt : 'bonumark-stream-api'),
        // The keys of rate limits, kept in throttle_hits for their window;
        // see throttle.php.
        'throttle' => hash_hmac('sha256', "throttle\0" . $value, $salt),
        default => throw new InvalidArgumentException('Unknown salted hash purpose: ' . $purpose),
    };
}

/**
 * The network a request comes from, for rate limits. An IPv4 address is used
 * as it is. An IPv6 address counts as its /64 network, because one subscriber
 * usually controls a whole /64. This is the same rule sign-in throttling uses.
 */
function bms_client_network_key(string $ip): string
{
    $ip = trim($ip);
    $packed = $ip !== '' ? @inet_pton($ip) : false;
    if (!is_string($packed)) {
        return $ip !== '' ? $ip : 'unknown';
    }
    if (strlen($packed) === 16) {
        if (str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
            return (string)inet_ntop(substr($packed, 12));
        }
        return (string)inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
    return (string)inet_ntop($packed);
}

/**
 * The address of the client that sent this request. Every rate limit counts
 * requests by it: sign-in, comments, registration, verification resends,
 * password reset, search, the Remote API, Likes, the share target, the setup
 * key, and the ActivityPub inbox.
 *
 * It is REMOTE_ADDR, the address that connected to the web server, unless
 * that address is a reverse proxy listed in config.php's trusted_proxies.
 * Then the client is read from X-Forwarded-For. Returns '' when the address
 * is unknown.
 */
function bms_client_address(): string
{
    return bms_client_address_from(
        (string)($_SERVER['REMOTE_ADDR'] ?? ''),
        (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''),
        bms_trusted_proxy_ranges(bms_config()['trusted_proxies'] ?? [])
    );
}

/**
 * The client address for a connection from $remoteAddress that carried
 * $forwardedFor as X-Forwarded-For.
 *
 * X-Forwarded-For is used only when $remoteAddress is a trusted proxy. Its
 * entries are read from right to left, the order the proxies added them:
 * each trusted proxy is skipped, and the first address that is not one is
 * the client. Entries to the left of it are never used. When the header is
 * missing, or an entry is not an IP address, the last trusted proxy reached
 * stands in for the client.
 *
 * @param list<array{0:string,1:int}> $trustedProxies From bms_trusted_proxy_ranges().
 */
function bms_client_address_from(string $remoteAddress, string $forwardedFor, array $trustedProxies): string
{
    $client = trim($remoteAddress);
    if ($trustedProxies === [] || !bms_address_in_ranges($client, $trustedProxies)) {
        return $client;
    }
    foreach (array_reverse(explode(',', $forwardedFor)) as $entry) {
        $address = bms_forwarded_entry_address($entry);
        if ($address === '') {
            break;
        }
        $client = $address;
        if (!bms_address_in_ranges($address, $trustedProxies)) {
            break;
        }
    }
    return $client;
}

/**
 * The IP address in one X-Forwarded-For entry, or '' when it holds none.
 * A port ("192.0.2.1:443", "[2001:db8::1]:443") is dropped, and an
 * IPv4-mapped IPv6 address is given as IPv4.
 */
function bms_forwarded_entry_address(string $entry): string
{
    $entry = trim($entry);
    if (preg_match('/^\[([0-9A-Fa-f:.]+)\](?::\d{1,5})?$/D', $entry, $match) === 1) {
        $entry = $match[1];
    } elseif (preg_match('/^(\d{1,3}(?:\.\d{1,3}){3}):\d{1,5}$/D', $entry, $match) === 1) {
        $entry = $match[1];
    }
    $packed = $entry !== '' ? @inet_pton($entry) : false;
    if (!is_string($packed)) {
        return '';
    }
    if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $packed = substr($packed, 12);
    }
    return (string)inet_ntop($packed);
}

/**
 * The trusted proxy addresses and CIDR ranges listed in config.php, as
 * [packed network, prefix length] pairs. The setting is a list such as
 * ['192.0.2.10', '10.0.0.0/8', '2001:db8::/32']; a comma-separated string
 * is accepted too. Entries that are not an address or a range are ignored.
 *
 * @return list<array{0:string,1:int}>
 */
function bms_trusted_proxy_ranges(mixed $listed): array
{
    if (is_string($listed)) {
        $listed = preg_split('/[\s,]+/', $listed, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }
    $ranges = [];
    foreach (is_array($listed) ? $listed : [] as $entry) {
        if (!is_string($entry)) {
            continue;
        }
        $parts = explode('/', trim($entry), 2);
        $packed = $parts[0] !== '' ? @inet_pton($parts[0]) : false;
        if (!is_string($packed)) {
            continue;
        }
        $maximum = strlen($packed) * 8;
        $bits = $parts[1] ?? (string)$maximum;
        if (!ctype_digit($bits) || (int)$bits > $maximum) {
            continue;
        }
        $ranges[] = [$packed, (int)$bits];
    }
    return $ranges;
}

/**
 * True when $address is inside one of $ranges. An IPv4-mapped IPv6 address
 * also matches the IPv4 ranges.
 *
 * @param list<array{0:string,1:int}> $ranges
 */
function bms_address_in_ranges(string $address, array $ranges): bool
{
    $packed = $address !== '' ? @inet_pton($address) : false;
    if (!is_string($packed)) {
        return false;
    }
    $candidates = [$packed];
    if (strlen($packed) === 16 && str_starts_with($packed, str_repeat("\0", 10) . "\xff\xff")) {
        $candidates[] = substr($packed, 12);
    }
    foreach ($ranges as [$network, $bits]) {
        foreach ($candidates as $candidate) {
            if (strlen($candidate) !== strlen($network)) {
                continue;
            }
            $whole = intdiv($bits, 8);
            if (substr($candidate, 0, $whole) !== substr($network, 0, $whole)) {
                continue;
            }
            $rest = $bits % 8;
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ($rest === 0 || (ord($candidate[$whole]) & $mask) === (ord($network[$whole]) & $mask)) {
                return true;
            }
        }
    }
    return false;
}

function bms_request_origin(): string
{
    $scheme = bms_is_https() ? 'https' : 'http';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    return $host !== '' ? $scheme . '://' . $host : '';
}

/**
 * The URL path of the Bonumark folder for this web request, such as /blog
 * for a site in a subfolder, worked out from where the running script sits
 * in the application folder. It needs no configuration, so it is right
 * before installation, from Admin scripts as well as the front controller.
 * Command-line runs have no request path and get ''.
 */
function bms_request_base_path(): string
{
    if (PHP_SAPI === 'cli') {
        return '';
    }
    return bms_base_path_for_script((string)($_SERVER['SCRIPT_NAME'] ?? ''), (string)($_SERVER['SCRIPT_FILENAME'] ?? ''), dirname(__DIR__, 2));
}

/**
 * The folder part of a script's URL path, given the script's file and the
 * application folder: /blog for /blog/admin/login.php when the file is
 * <application>/admin/login.php.
 */
function bms_base_path_for_script(string $scriptName, string $scriptFile, string $applicationFolder): string
{
    $scriptName = str_replace('\\', '/', $scriptName);
    if (!str_starts_with($scriptName, '/')) {
        return '';
    }
    $base = dirname($scriptName);
    $appRoot = realpath($applicationFolder);
    $scriptPath = $scriptFile !== '' ? realpath($scriptFile) : false;
    if (is_string($appRoot) && is_string($scriptPath)) {
        $appRoot = rtrim(str_replace('\\', '/', $appRoot), '/');
        $scriptPath = str_replace('\\', '/', $scriptPath);
        // For /blog/admin/login.php this is /admin/login.php, so the
        // folder is what comes before it: /blog.
        $relative = str_starts_with($scriptPath, $appRoot . '/') ? substr($scriptPath, strlen($appRoot)) : '';
        if ($relative !== '' && strlen($scriptName) >= strlen($relative)
            && strcasecmp(substr($scriptName, -strlen($relative)), $relative) === 0) {
            $base = substr($scriptName, 0, -strlen($relative));
        }
    }
    $base = trim(str_replace('\\', '/', $base), '/');
    return $base === '' || $base === '.' ? '' : '/' . $base;
}

function bms_install_base_url_from_request(): string
{
    $origin = bms_request_origin();
    if ($origin === '') {
        return '';
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $dir = rtrim(dirname($script), '/\\');
    if ($dir === '.' || $dir === '/') {
        $dir = '';
    }
    return $origin . $dir;
}

function bms_private_folder_probe_response(int $httpStatus, string $body, string $expectedMarker): array
{
    if (in_array($httpStatus, [401, 403, 404, 410], true)) {
        return [
            'status' => 'protected',
            'message' => 'The _bonumark_stream private folder rejected direct HTTP access (HTTP ' . $httpStatus . ').',
        ];
    }

    if ($httpStatus >= 200 && $httpStatus < 300) {
        if ($expectedMarker !== '' && trim($body) === trim($expectedMarker)) {
            return [
                'status' => 'exposed',
                'message' => 'The _bonumark_stream private folder is publicly reachable. Installation should not continue until server rules block it.',
            ];
        }
        return [
            'status' => 'unknown',
            'message' => 'The private-path request returned HTTP ' . $httpStatus . ' without the expected private-file contents. Verify that the web server explicitly blocks _bonumark_stream.',
        ];
    }

    if ($httpStatus >= 300 && $httpStatus < 400) {
        return [
            'status' => 'unknown',
            'message' => 'The private-path request was redirected (HTTP ' . $httpStatus . '). Verify that the web server explicitly blocks _bonumark_stream.',
        ];
    }

    if ($httpStatus >= 400 && $httpStatus < 500) {
        return [
            'status' => 'unknown',
            'message' => 'The private-path request returned HTTP ' . $httpStatus . '. Verify that the web server explicitly blocks _bonumark_stream.',
        ];
    }

    return [
        'status' => 'unknown',
        'message' => $httpStatus > 0
            ? 'The private-path request returned HTTP ' . $httpStatus . '. Verify that the web server explicitly blocks _bonumark_stream.'
            : 'Bonumark Stream could not obtain an HTTP response while testing private-folder exposure.',
    ];
}

function bms_readonly_http_probe(string $url): array
{
    if (function_exists('curl_init')) {
        $handle = curl_init($url);
        if ($handle !== false) {
            curl_setopt_array($handle, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_TIMEOUT => 4,
                CURLOPT_USERAGENT => 'BonumarkStreamSecurityProbe/2.0',
                CURLOPT_HEADER => false,
            ]);
            $body = curl_exec($handle);
            $error = curl_error($handle);
            $status = (int)curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
            unset($handle);
            if ($body !== false) {
                return ['ok' => true, 'status' => $status, 'body' => (string)$body, 'transport' => 'curl', 'error' => ''];
            }
            return ['ok' => false, 'status' => $status, 'body' => '', 'transport' => 'curl', 'error' => $error !== '' ? $error : 'cURL request failed.'];
        }
    }

    if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
        return ['ok' => false, 'status' => 0, 'body' => '', 'transport' => 'none', 'error' => 'Neither PHP cURL nor allow_url_fopen is available for the read-only HTTP probe.'];
    }

    $context = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 4,
            'ignore_errors' => true,
            'follow_location' => 0,
            'max_redirects' => 0,
            'header' => "User-Agent: BonumarkStreamSecurityProbe/2.0\r\n",
        ],
    ]);
    // The response headers come from the stream itself; PHP 8.5 deprecates
    // the $http_response_header variable that file_get_contents() fills.
    $stream = @fopen($url, 'rb', false, $context);
    $body = $stream === false ? false : stream_get_contents($stream);
    $headers = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    $status = 0;
    foreach ($headers as $header) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#i', (string)$header, $matches) === 1) {
            $status = (int)$matches[1];
        }
    }
    if ($body === false && $status === 0) {
        $last = error_get_last();
        return ['ok' => false, 'status' => 0, 'body' => '', 'transport' => 'stream', 'error' => (string)($last['message'] ?? 'HTTP probe failed.')];
    }
    return ['ok' => true, 'status' => $status, 'body' => is_string($body) ? $body : '', 'transport' => 'stream', 'error' => ''];
}

/**
 * This site's URL for the current web request: the request's scheme and host
 * plus the Bonumark folder, such as https://example.com/blog. It is the same
 * from the installer and from Admin scripts, and needs no configuration.
 * Command-line runs get ''.
 */
function bms_request_site_url(): string
{
    $origin = bms_request_origin();
    return $origin !== '' ? $origin . bms_request_base_path() : '';
}

function bms_probe_private_folder_exposure(?string $baseUrl = null): array
{
    // Without a URL, probe this site's folder as the installer does, never
    // the folder of the running script (Admin scripts run from /admin/).
    $baseUrl = $baseUrl !== null && trim($baseUrl) !== '' ? rtrim(trim($baseUrl), '/') : bms_request_site_url();
    if ($baseUrl === '') {
        return ['status' => 'unknown', 'message' => 'Could not determine the site URL to test private folder exposure.'];
    }

    $markerPath = bms_root_path('VERSION');
    $expectedMarker = is_file($markerPath) ? trim((string)@file_get_contents($markerPath)) : '';
    if ($expectedMarker === '') {
        return ['status' => 'unknown', 'message' => 'Could not read the installed private VERSION marker for the read-only exposure test.'];
    }

    $probeUrl = $baseUrl . '/_bonumark_stream/VERSION';
    $response = bms_readonly_http_probe($probeUrl);
    if (empty($response['ok'])) {
        $error = trim((string)($response['error'] ?? ''));
        return [
            'status' => 'unknown',
            'message' => 'Could not complete the read-only private folder exposure test.' . ($error !== '' ? ' ' . $error : ''),
        ];
    }

    return bms_private_folder_probe_response(
        (int)($response['status'] ?? 0),
        (string)($response['body'] ?? ''),
        $expectedMarker
    );
}

/**
 * A database failure described for System Check: the SQLSTATE code, the
 * server's error number and a plain reason, as in "SQLSTATE[HY000] [1045]
 * The database did not accept the user name and password in
 * _bonumark_stream/config.php." The driver's own text is left out, because
 * it can name the database user, the host, the database and its tables; the
 * error log keeps it. A message Bonumark wrote is returned as it is.
 */
function bms_database_error_summary(Throwable $e): string
{
    $own = bms_bonumark_exception_message($e);
    if ($own !== '') {
        return $own;
    }
    bms_log_sanitized_exception('system-check', $e);
    if (!$e instanceof PDOException) {
        return 'An error on this site stopped the check. The server error log has the detail.';
    }
    // The SQLSTATE code and the error number come from errorInfo, or from
    // the message when PDO left errorInfo empty. Nothing else is read.
    $info = is_array($e->errorInfo) ? $e->errorInfo : [];
    $state = preg_match('/^[0-9A-Z]{5}$/', (string)($info[0] ?? '')) === 1 ? (string)$info[0] : '';
    $number = (int)($info[1] ?? 0);
    $text = $e->getMessage();
    if ($state === '' && preg_match('/SQLSTATE\[([0-9A-Z]{5})\]/', $text, $match) === 1) {
        $state = $match[1];
    }
    if ($number === 0 && preg_match('/SQLSTATE\[[0-9A-Z]{5}\](?: \[(\d+)\]|:[^:]*: (\d+) )/', $text, $match) === 1) {
        $number = (int)(($match[1] ?? '') !== '' ? $match[1] : ($match[2] ?? 0));
    }
    $reason = match ($number) {
        1045 => 'The database did not accept the user name and password in _bonumark_stream/config.php.',
        1044 => 'The database user may not use the database named in _bonumark_stream/config.php.',
        1049 => 'The database named in _bonumark_stream/config.php does not exist.',
        2002, 2003 => 'The database server did not answer at the host in _bonumark_stream/config.php.',
        2005 => 'The database host in _bonumark_stream/config.php could not be found.',
        2006, 2013 => 'The connection to the database server was lost.',
        1040 => 'The database server has too many connections.',
        1142, 1143 => 'The database user lacks a permission this check needs.',
        1146 => 'A table is missing. Run the database upgrade, or restore the database from a backup.',
        1054 => 'A column is missing. Run the database upgrade.',
        default => 'The database reported an error. The server error log has the detail.',
    };
    return ($state !== '' ? 'SQLSTATE[' . $state . ']' . ($number > 0 ? ' [' . $number . ']' : '') . ' ' : '') . $reason;
}

/** The length of the security salt the installer writes: 32 random bytes as hex. */
function bms_security_salt_installer_length(): int
{
    return 64;
}

/**
 * System Check row for the security salt in config.php. It is OK when the
 * salt is at least as long as the one the installer writes and is not the
 * placeholder in config.sample.php. It only reports: the salt is never
 * changed automatically, because changing it resets what was stored with it.
 *
 * @return array{label:string,status:string,message:string}
 */
function bms_security_salt_check_item(): array
{
    $salt = trim(bms_security_salt());
    $length = bms_security_salt_installer_length();
    if ($salt !== '' && $salt !== 'replace-during-install' && strlen($salt) >= $length) {
        return [
            'label' => 'Security salt',
            'status' => 'pass',
            'message' => '_bonumark_stream/config.php sets a security salt at least as long as the one the installer writes.',
        ];
    }
    $problem = match (true) {
        $salt === '' => 'No security salt is set in _bonumark_stream/config.php, so hashes of addresses, browsers and keys are made without one.',
        $salt === 'replace-during-install' => 'The security salt in _bonumark_stream/config.php is still the placeholder from config.sample.php.',
        default => 'The security salt in _bonumark_stream/config.php is shorter than the ' . $length . ' characters the installer writes.',
    };
    return [
        'label' => 'Security salt',
        'status' => 'warn',
        'message' => $problem . ' To set one, put a random value of at least ' . $length . ' characters in security_salt, for example the output of php -r \'echo bin2hex(random_bytes(32));\'. Bonumark Stream never changes the salt itself. Changing it resets what was stored with the old one: remembered devices must sign in again, API tokens must be created again, browsers can like a post they already liked, stored comment and API log hashes stop matching new ones, the SMTP password must be entered again, and an ActivityPub signing key must be rotated.',
    ];
}

function bms_security_status(): array
{
    $items = [];
    $items[] = [
        'label' => 'PHP version',
        'status' => version_compare(PHP_VERSION, '8.1.0', '>=') ? 'pass' : 'fail',
        'message' => PHP_VERSION . (version_compare(PHP_VERSION, '8.2.0', '>=') ? ' is supported.' : (version_compare(PHP_VERSION, '8.1.0', '>=') ? ' is supported. PHP 8.2 or newer is recommended.' : ' is below the PHP 8.1 minimum target.')),
    ];
    $items[] = [
        'label' => 'HTTPS',
        'status' => bms_is_https() ? 'pass' : 'warn',
        'message' => bms_is_https() ? 'Admin requests appear to be using HTTPS.' : 'HTTPS was not detected. Use HTTPS for real sites.',
    ];
    $webServer = bms_web_server_capability();
    $items[] = [
        'label' => 'Web server',
        'status' => (string)($webServer['status'] ?? 'warning'),
        'message' => (string)($webServer['message'] ?? 'Web server capability could not be determined.'),
    ];
    $items[] = [
        'label' => 'PDO MySQL',
        'status' => function_exists('bms_db_supports_mysql') && bms_db_supports_mysql() ? 'pass' : 'fail',
        'message' => function_exists('bms_db_supports_mysql') && bms_db_supports_mysql() ? 'PDO MySQL is available.' : 'PDO MySQL is not available.',
    ];

    $dbStatus = 'warn';
    $dbMessage = 'Database configuration has not been verified.';
    if (function_exists('bms_has_database_config') && bms_has_database_config()) {
        try {
            if (function_exists('bms_db')) {
                bms_db()->query('SELECT 1');
                $dbStatus = 'pass';
                $dbMessage = 'Database connection is working.';
            }
        } catch (Throwable $e) {
            $dbStatus = 'fail';
            $dbMessage = 'Database connection failed: ' . bms_database_error_summary($e);
        }
    }
    $items[] = ['label' => 'Database connection', 'status' => $dbStatus, 'message' => $dbMessage];

    $databaseCompatibilityStatus = 'warn';
    $databaseCompatibilityMessage = 'Database server version has not been verified.';
    if ($dbStatus === 'pass' && function_exists('bms_database_server_compatibility')) {
        try {
            $databaseCompatibility = bms_database_server_compatibility(bms_db());
            $databaseCompatibilityStatus = !empty($databaseCompatibility['supported']) ? 'pass' : 'fail';
            $databaseCompatibilityMessage = (string)($databaseCompatibility['message'] ?? 'Database compatibility could not be determined.');
            if (!empty($databaseCompatibility['supported'])) {
                $databaseCompatibilityMessage .= ' For production, use a database release that is still receiving vendor security updates.';
            }
        } catch (Throwable $e) {
            $databaseCompatibilityStatus = 'warn';
            $databaseCompatibilityMessage = 'Database server version could not be determined: ' . bms_database_error_summary($e);
        }
    }
    $items[] = [
        'label' => 'Database server compatibility',
        'status' => $databaseCompatibilityStatus,
        'message' => $databaseCompatibilityMessage,
    ];

    $migrationStatus = 'warn';
    $migrationMessage = 'Database migration state could not be verified.';
    if ($dbStatus === 'pass' && function_exists('bms_pending_migration_names')) {
        try {
            $recoveryState = function_exists('bms_upgrade_recovery_state') ? bms_upgrade_recovery_state() : [];
            if ($recoveryState !== []) {
                $migrationStatus = 'fail';
                $migrationMessage = 'Database migration recovery is required for v' . (string)($recoveryState['to_version'] ?? 'unknown') . '. Complete the matching upgrade or owner-run migration workflow before normal operation.';
            } else {
                $pendingMigrations = bms_pending_migration_names(bms_db());
                if ($pendingMigrations === []) {
                    $migrationStatus = 'pass';
                    $migrationMessage = 'No database migrations are pending.';
                } else {
                    $migrationStatus = 'fail';
                    $sqlPending = array_diff($pendingMigrations, array_keys(bms_migration_step_files()));
                    $migrationMessage = 'Pending database migrations: ' . implode(', ', $pendingMigrations) . ($sqlPending === []
                        ? '. They are PHP steps an upgrade left, which run when you open an Admin page. php scripts/run-migrations.php --finish runs them from the command line, and the server error log has the detail of a step that failed.'
                        : '. Locked-down/manual deployments should use scripts/run-migrations.php after taking a database backup.');
                }
            }
        } catch (Throwable $e) {
            $migrationStatus = 'warn';
            $migrationMessage = 'Database migration state could not be verified: ' . bms_database_error_summary($e);
        }
    }
    $items[] = [
        'label' => 'Database migration state',
        'status' => $migrationStatus,
        'message' => $migrationMessage,
    ];

    // Earlier versions let several accounts share one email address. Those
    // addresses were left unchanged and unclaimed by the upgrade; the owner
    // decides which account keeps each one.
    if ($dbStatus === 'pass' && function_exists('bms_users_shared_email_groups')) {
        try {
            $sharedGroups = bms_users_shared_email_groups();
            if ($sharedGroups === []) {
                $items[] = ['label' => 'Account email addresses', 'status' => 'pass', 'message' => 'Each account email address belongs to one account.'];
            } else {
                $names = array_map(static fn(array $group): string => implode(', ', $group), $sharedGroups);
                $items[] = [
                    'label' => 'Account email addresses',
                    'status' => 'warn',
                    'message' => 'These accounts share an email address: ' . implode('; ', $names) . '. In each group, open the accounts in Accounts and change the address on all but one. Until then, password recovery by that address reaches only the oldest active account, and the address cannot be used by any new account.',
                ];
            }
        } catch (Throwable $e) {
            $items[] = ['label' => 'Account email addresses', 'status' => 'warn', 'message' => 'Account email addresses could not be checked: ' . bms_database_error_summary($e)];
        }
    }

    // The SMTP password is stored encrypted. A value an earlier version saved
    // without encryption is encrypted the next time Mail reads it. This check
    // only reports; it changes nothing.
    if ($dbStatus === 'pass' && function_exists('bms_mail_smtp_password_state')) {
        $smtpPasswordState = bms_mail_smtp_password_state();
        $items[] = match ($smtpPasswordState) {
            'unreadable' => ['label' => 'SMTP password storage', 'status' => 'warn', 'message' => 'The saved SMTP password cannot be decrypted with the security salt in config.php. Enter it again in Settings → Mail.'],
            'plaintext' => ['label' => 'SMTP password storage', 'status' => 'warn', 'message' => 'The saved SMTP password is not encrypted yet. It is encrypted when Mail next reads it, which needs PHP OpenSSL and a security_salt of at least 32 characters in config.php.'],
            'encrypted' => ['label' => 'SMTP password storage', 'status' => 'pass', 'message' => 'The saved SMTP password is stored encrypted. Exports never include it.'],
            default => ['label' => 'SMTP password storage', 'status' => 'pass', 'message' => 'No SMTP password is saved.'],
        };
    }

    $items[] = [
        'label' => 'Config file',
        'status' => is_file(bms_config_path()) ? 'pass' : 'warn',
        'message' => is_file(bms_config_path()) ? '_bonumark_stream/config.php exists.' : 'Config file has not been created yet.',
    ];
    if (is_file(bms_config_path())) {
        $items[] = bms_security_salt_check_item();
    }
    $probe = bms_probe_private_folder_exposure();
    $items[] = [
        'label' => 'Private folder exposure',
        'status' => $probe['status'] === 'protected' ? 'pass' : ($probe['status'] === 'exposed' ? 'fail' : 'warn'),
        'message' => $probe['message'],
    ];
    $items[] = bms_media_rules_check_item((string)($webServer['family'] ?? 'unknown'));
    $items[] = bms_server_rules_check_item((string)($webServer['family'] ?? 'unknown'));

    foreach (bms_runtime_directory_status() as $directory) {
        $writable = !empty($directory['writable']);
        $relativePath = (string)($directory['relative_path'] ?? 'runtime storage');
        $purpose = trim((string)($directory['purpose'] ?? ''));
        $items[] = [
            'label' => (string)($directory['label'] ?? 'Runtime storage writable'),
            'status' => $writable ? 'pass' : 'fail',
            'message' => $writable
                ? $relativePath . ' is writable.' . ($purpose !== '' ? ' ' . $purpose : '')
                : $relativePath . ' is not writable by the PHP process.' . ($purpose !== '' ? ' ' . $purpose : ''),
        ];
    }
    $items[] = bms_markdown_folders_check_item();

    $automaticUpgrade = bms_automatic_upgrade_capability();
    if (($automaticUpgrade['status'] ?? '') === 'available') {
        $upgradeMessage = 'Package-managed application files are writable by the web/PHP process. Admin ZIP software upgrades are available.';
        $upgradeStatus = 'pass';
    } elseif (($automaticUpgrade['status'] ?? '') === 'unknown') {
        $upgradeMessage = 'Web-based software upgrade capability could not be determined because the installed release manifest is unavailable or invalid.';
        $upgradeStatus = 'warn';
    } else {
        $blocked = $automaticUpgrade['blocked'] ?? [];
        $firstPath = (string)($blocked[0]['relative_path'] ?? 'package-managed application files');
        $extra = max(0, count($blocked) - 1);
        $upgradeMessage = 'Core operation is supported, but web-based software upgrades are unavailable because PHP cannot safely replace package-managed application files. First blocked path: ' . $firstPath . ($extra > 0 ? ' (+' . $extra . ' more).' : '.') . ' Keep the application tree locked and run php scripts/deploy-update.php as the application owner when shell access is available; otherwise use the documented manual/hosting-layer deployment workflow.';
        $upgradeStatus = 'warn';
    }
    $items[] = [
        'label' => 'Web-based software upgrades',
        'status' => $upgradeStatus,
        'message' => $upgradeMessage,
    ];

    $items[] = [
        'label' => 'ZipArchive',
        'status' => class_exists('ZipArchive') ? 'pass' : 'warn',
        'message' => class_exists('ZipArchive')
            ? 'ZipArchive is available for ZIP-based management and export features.'
            : 'ZipArchive is unavailable. Core publishing still works, but Admin ZIP upgrades, theme ZIP installation, and ZIP export features are unavailable.',
    ];
    $items[] = [
        'label' => 'cURL features',
        'status' => function_exists('curl_init') ? 'pass' : 'warn',
        'message' => function_exists('curl_init')
            ? 'PHP cURL is available for safe link previews, remote media import, and the preferred read-only HTTP diagnostic transport.'
            : 'PHP cURL is unavailable. Core publishing still works, but safe link previews and remote media import are unavailable; HTTP diagnostics fall back to allow_url_fopen when enabled.',
    ];

    $themeInstall = bms_theme_zip_install_capability();
    $items[] = [
        'label' => 'Theme ZIP installation',
        'status' => !empty($themeInstall['available']) ? 'pass' : 'warn',
        'message' => (string)($themeInstall['message'] ?? 'Theme ZIP installation capability could not be determined.'),
    ];

    $uploadCapability = bms_upload_limit_capability();
    $items[] = [
        'label' => 'Media upload ceiling',
        'status' => (string)($uploadCapability['status'] ?? 'warning'),
        'message' => (string)($uploadCapability['message'] ?? 'Media upload limits could not be determined.'),
    ];
    $items[] = [
        'label' => 'Image validation',
        'status' => function_exists('getimagesize') ? 'pass' : 'fail',
        'message' => function_exists('getimagesize') ? 'getimagesize is available for validating uploaded images.' : 'getimagesize is missing. Media uploads cannot be safely validated.',
    ];
    $imageProcessingAvailable = class_exists('Imagick') || function_exists('imagecreatetruecolor');
    $items[] = [
        'label' => 'Image processing',
        'status' => $imageProcessingAvailable ? 'pass' : 'warn',
        'message' => $imageProcessingAvailable
            ? (class_exists('Imagick') ? 'Imagick is available for image processing and generated variants.' : 'GD is available for image processing and generated variants.')
            : 'GD and Imagick are unavailable. Core publishing still works, but image metadata cleaning, generated variants, and generated PWA icons are limited.',
    ];
    $items[] = [
        'label' => 'File info',
        'status' => function_exists('finfo_open') ? 'pass' : 'warn',
        'message' => function_exists('finfo_open') ? 'Fileinfo is available for MIME checking uploads.' : 'Fileinfo is missing. Bonumark Stream will rely on image validation fallback checks.',
    ];
    $publicUrlProbe = bms_probe_public_url_mode();
    $items[] = [
        'label' => 'Public URL mode',
        'status' => (string)($publicUrlProbe['status'] ?? 'warn'),
        'message' => (string)($publicUrlProbe['message'] ?? 'Public URL routing could not be verified.'),
    ];
    if (function_exists('bms_activitypub_system_check_items')) {
        foreach (bms_activitypub_system_check_items() as $activityPubItem) {
            if (is_array($activityPubItem)) {
                $items[] = $activityPubItem;
            }
        }
    }
    return $items;
}

/**
 * System Check row for media/.htaccess, compared with the release's managed
 * copy. Reports only; the upgraded code installs or repairs the file when an
 * upgrade completes.
 */
function bms_media_rules_check_item(string $webServerFamily): array
{
    require_once __DIR__ . '/upgrader.php';
    $label = 'Media folder rules';
    $status = (string)(bms_upgrade_media_rules_state()['status'] ?? 'unavailable');
    if ($status === 'current') {
        return ['label' => $label, 'status' => 'pass', 'message' => $webServerFamily === 'nginx'
            ? 'media/.htaccess matches this release. Nginx does not read it; the /media/ location in the shipped server block applies the same rules.'
            : 'media/.htaccess matches this release. It stops Apache and LiteSpeed from running PHP in media/ and sends restrictive headers for uploaded files.'];
    }
    $repair = ' Copy media/.htaccess from the release ZIP into the site\'s media folder, or run php scripts/run-migrations.php --run as the application owner.';
    if ($status === 'unavailable') {
        return ['label' => $label, 'status' => 'warn', 'message' => 'media/.htaccess could not be checked because this release\'s copy of it is missing or does not match the release manifest.' . $repair];
    }
    $problem = match ($status) {
        'missing' => 'media/.htaccess is missing.',
        'modified' => 'media/.htaccess differs from this release\'s copy.',
        default => 'media/.htaccess is not a regular file.',
    };
    if ($webServerFamily === 'nginx') {
        return ['label' => $label, 'status' => 'warn', 'message' => $problem . ' Nginx does not read it and applies the same rules through the /media/ location in the shipped server block, but the file is part of the release.' . $repair];
    }
    return ['label' => $label, 'status' => 'fail', 'message' => $problem . ' On Apache and LiteSpeed it stops PHP from running in media/ and sends restrictive headers for uploaded files.' . $repair];
}

/**
 * System Check row for the release's server rules files: the .htaccess file
 * of each folder the site has, outside media/, which Media folder rules
 * checks. Reports only. Opening an Admin page installs a missing one
 * (bms_install_missing_server_rules_for_owner()), so one this row finds
 * missing could not be installed.
 */
function bms_server_rules_check_item(string $webServerFamily): array
{
    require_once __DIR__ . '/server-rules.php';
    $label = 'Server rules files';
    $missing = array_values(array_diff(bms_server_rules_missing(), ['media/.htaccess']));
    if ($missing === []) {
        return ['label' => $label, 'status' => 'pass', 'message' => $webServerFamily === 'nginx'
            ? 'Every .htaccess file of this release outside media/ is in place. Nginx does not read them; the shipped server block applies the same rules.'
            : 'Every .htaccess file of this release outside media/ is in place.'];
    }
    $one = count($missing) === 1;
    $message = bms_server_rules_list($missing) . ($one ? ' is' : ' are') . ' missing. Opening an Admin page installs a missing one from this release, but '
        . ($one ? 'this one' : 'these') . ' could not be installed: the PHP process cannot write to ' . ($one ? 'its folder' : 'their folders')
        . ', or this release\'s copy in _bonumark_stream/app/server-rules/ is missing or does not match the release manifest. Copy '
        . ($one ? 'it' : 'them') . ' from the release ZIP.';
    return ['label' => $label, 'status' => $webServerFamily === 'nginx' ? 'warn' : 'fail', 'message' => $message];
}

/**
 * Classify a read-only clean-route probe response.
 */
function bms_public_url_probe_response(int $httpStatus, string $body): array
{
    if ($httpStatus === 200) {
        $payload = json_decode($body, true);
        if (is_array($payload)
            && !empty($payload['ok'])
            && (string)($payload['api'] ?? '') === 'bonumark-stream') {
            return [
                'status' => 'pass',
                'message' => 'Bonumark clean URL routing reached the public API status endpoint successfully.',
            ];
        }
        return [
            'status' => 'fail',
            'message' => 'The clean-route probe returned HTTP 200 but did not return the Bonumark API status marker. Verify web-server routing rules.',
        ];
    }

    if ($httpStatus >= 300 && $httpStatus < 400) {
        return [
            'status' => 'warn',
            'message' => 'The clean-route probe was redirected (HTTP ' . $httpStatus . '). Verify the configured base URL and web-server routing rules.',
        ];
    }

    if ($httpStatus > 0) {
        return [
            'status' => 'fail',
            'message' => 'The Bonumark clean-route probe returned HTTP ' . $httpStatus . '. Verify Apache/LiteSpeed rewrite processing or the shipped Nginx route configuration.',
        ];
    }

    return [
        'status' => 'warn',
        'message' => 'Bonumark could not obtain an HTTP response while verifying clean URL routing.',
    ];
}

/**
 * Verify that a known Bonumark clean URL is reaching the application.
 */
function bms_probe_public_url_mode(?string $baseUrl = null): array
{
    $baseUrl = $baseUrl !== null && trim($baseUrl) !== ''
        ? rtrim(trim($baseUrl), '/')
        : rtrim((string)bms_setting_or_config('base_url'), '/');
    if ($baseUrl === '') {
        return [
            'status' => 'warn',
            'message' => 'Could not determine the configured site URL for the clean-route probe.',
        ];
    }

    // The configured base URL already ends with the site's folder, such as
    // https://example.com/blog, so only the route is added.
    $url = $baseUrl . '/api/v1/status';
    $response = bms_readonly_http_probe($url);
    if (empty($response['ok'])) {
        $error = trim((string)($response['error'] ?? ''));
        return [
            'status' => 'warn',
            'message' => 'Could not complete the read-only clean-route probe.' . ($error !== '' ? ' ' . $error : ''),
        ];
    }

    return bms_public_url_probe_response(
        (int)($response['status'] ?? 0),
        (string)($response['body'] ?? '')
    );
}

function bms_redirect(string $url): never
{
    header('Location: ' . $url);
    exit;
}
