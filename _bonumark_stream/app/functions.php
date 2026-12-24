<?php
/**
 * Configuration: config.php and its defaults, the defaults of the settings,
 * whether the site is installed, and its version.
 *
 * The rest of the shared functions are in the functions-*.php files, by
 * topic. This file loads them first, so they are all defined before
 * anything else runs, as when they were all in this file.
 */

// A web request never shows PHP's own error messages to visitors, whatever
// the host's display_errors: they can name files and queries. The error log
// keeps them. The command line keeps its own setting.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
}

// The site's pages, its text and its database are UTF-8, whatever character
// set the host gives PHP. PHP counts and cuts text as UTF-8 from here on. Its
// default_charset, which PHP adds to an answer that names no character set,
// is one a host can lock, so each page names UTF-8 itself as well
// (bms_send_security_headers()).
ini_set('default_charset', 'UTF-8');
if (function_exists('mb_internal_encoding')) {
    mb_internal_encoding('UTF-8');
}

require_once __DIR__ . '/functions-time.php';
require_once __DIR__ . '/functions-text.php';
require_once __DIR__ . '/functions-files.php';
require_once __DIR__ . '/functions-capabilities.php';
require_once __DIR__ . '/functions-urls.php';
require_once __DIR__ . '/functions-generated-text.php';
require_once __DIR__ . '/functions-seo.php';
require_once __DIR__ . '/functions-content.php';
require_once __DIR__ . '/functions-front-matter.php';
require_once __DIR__ . '/functions-stream.php';
require_once __DIR__ . '/functions-requests.php';
require_once __DIR__ . '/functions-errors.php';
require_once __DIR__ . '/functions-security.php';
require_once __DIR__ . '/functions-system-check.php';

// A session PHP started on its own before this code ran, as with
// session.auto_start, ends here, before anything uses a session, and the
// site starts its own only when a request needs one.
bms_end_session_started_by_php();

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
        'version' => '0.8.11',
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
