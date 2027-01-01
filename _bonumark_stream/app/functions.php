<?php
/**
 * Configuration: config.php and its defaults, the defaults of the settings,
 * whether the site is installed, and its version.
 *
 * The rest of the shared functions are in the functions-*.php files, by
 * topic. This file loads them first, so they are all defined before
 * anything else runs, as when they were all in this file.
 */

// While an upgrade puts its files in place, or the old ones back, which takes a
// moment, some are the old release's and some the new one's. Every page waits then, before anything
// else is loaded: this answer needs no other file. The upgrader's marker says
// so (upgrader.php). Admin → Upgrade never waits here (upgrade-under-way.php),
// and nothing does for a marker older than ten minutes: a stopped upgrade must
// not keep a working site shut. A client of the API gets JSON, as docs/API.md
// says of each of its answers.
if (PHP_SAPI !== 'cli' && !defined('BMS_UPGRADE_UNDER_WAY_LOADED')
    && is_file(dirname(__DIR__) . '/data/upgrade-recovery.json')
    && abs(time() - (int)@filemtime(dirname(__DIR__) . '/data/upgrade-recovery.json')) < 600
    && preg_match('/"step":\s*"(?:placing|putting_back)"/', (string)@file_get_contents(dirname(__DIR__) . '/data/upgrade-recovery.json')) === 1) {
    http_response_code(503);
    header('Retry-After: 30');
    header('Cache-Control: no-store');
    if (preg_match('~/api/v1(?:/|$)~i', rawurldecode((string)strtok((string)($_SERVER['REQUEST_URI'] ?? ''), '?'))) === 1
        || (is_string($_GET['__bonumark_route'] ?? null) && strncmp($_GET['__bonumark_route'], 'api_', 4) === 0)) {
        header('Content-Type: application/json; charset=utf-8');
        header('X-Content-Type-Options: nosniff');
        exit('{"ok":false,"error":{"code":"site_updating","message":"This site is being updated. Nothing was done: send the request again in a moment."}}' . "\n");
    }
    header('Content-Type: text/html; charset=UTF-8');
    exit('<!doctype html><html lang="en"><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>Back in a moment</title><h1>Back in a moment</h1><p>This site is being updated. Try again in a minute.</p></html>');
}

// A web request never shows PHP's own error messages to visitors, whatever
// the host's display_errors: they can name files and queries. The error log
// keeps them. The command line keeps its own setting.
if (PHP_SAPI !== 'cli') {
    ini_set('display_errors', '0');
}
// A stack trace names the functions that were called, and never what they
// were given, on the command line too.
ini_set('zend.exception_ignore_args', '1');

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

// From here on, a failure nothing catches is answered, not printed.
if (PHP_SAPI !== 'cli') {
    bms_answer_failures();
}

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
        'version' => '0.8.14',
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

/**
 * config.php can't be read: PHP can't run it, or a file it loads, may not
 * open it, or gets no settings from it, or no database's, on an installed
 * site, or the file ends the request. $reason says which, and the
 * exception's file and line are the place. PHP's own message is not kept: a
 * value in config.php is never repeated on a page or in the log.
 * bms_config() has logged the failure.
 */
final class BmsConfigUnreadable extends RuntimeException
{
    public bool $logged = false;

    public function __construct(public readonly string $reason, string $file, int $line)
    {
        parent::__construct('_bonumark_stream/config.php can\'t be read. The server\'s error log has the detail.');
        $this->file = $file;
        $this->line = $line;
    }

    /** The reason and the place, for the error log and the command line. */
    public function detail(): string
    {
        return $this->reason . ' in ' . $this->file . ($this->line > 0 ? ' on line ' . $this->line : '');
    }
}

/**
 * What this request knows of config.php: 'config', once it has loaded;
 * 'failure', when it can't be read; 'loading', while PHP runs it; 'stopped',
 * the failure that ended the request there; 'status' and 'level', the
 * answer's HTTP status and the output buffers before it; 'printed', whether the file printed something that was
 * left out; 'answer', what it printed as an answer of its own; and 'noted',
 * the places in it whose warnings are logged.
 */
function &bms_config_state(): array
{
    static $state = ['config' => null, 'failure' => null, 'loading' => false, 'stopped' => null, 'status' => null, 'level' => 0, 'printed' => false, 'answer' => '', 'noted' => []];
    return $state;
}

/**
 * The site's configuration: config.php over its defaults.
 *
 * On an installed site, a config.php that can't be read is a failure, never
 * a site that was not set up: BmsConfigUnreadable is thrown, here and to
 * every later caller in the request, and the file is not loaded again. The
 * error log names the kind of error, the file and the line, once. A site
 * without installed.lock goes on with the defaults, and so to the installer.
 */
function bms_config(bool $reload = false): array
{
    $state = &bms_config_state();
    if ($reload) {
        $state['config'] = $state['failure'] = null;
    }
    if ($state['failure'] !== null) {
        throw $state['failure'];
    }
    if ($state['config'] !== null) {
        return $state['config'];
    }
    $config = bms_default_config();
    if ($state['loading']) {
        // config.php calls one of the site's own functions.
        return $config;
    }
    if (bms_config_exists()) {
        try {
            $config = array_replace_recursive($config, bms_load_config_file());
        } catch (BmsConfigUnreadable $e) {
            bms_log_sanitized_exception('config.php', $e, 'configuration can\'t be read');
            if (is_file(bms_installed_lock_path())) {
                bms_fail_without_config($e);
            }
        }
    } elseif (is_file(bms_installed_lock_path())) {
        $gone = new BmsConfigUnreadable('The file is not there', bms_config_path(), 0);
        bms_log_sanitized_exception('config.php', $gone, 'configuration can\'t be read');
        bms_fail_without_config($gone);
    }
    $timezone = $config['timezone'] ?? 'UTC';
    if (!is_string($timezone) || !@date_default_timezone_set($timezone)) {
        bms_log_config_note('PHP doesn\'t know the timezone', bms_config_path(), 0);
    }
    return $state['config'] = $config;
}

/** Every caller in this request gets $e: the site is installed, and its config.php can't be read. */
function bms_fail_without_config(BmsConfigUnreadable $e): never
{
    if (PHP_SAPI === 'cli') {
        set_exception_handler('bms_end_command_without_config');
    }
    throw bms_config_state()['failure'] = $e;
}

/**
 * Run config.php and return the settings it gives.
 *
 * PHP's own words about the file, or about a file it loads, never reach a
 * page or the error log, so no value in it is repeated there. A warning, a
 * notice or a deprecation is logged by its kind and its place, and loading
 * goes on. Neither does what the file prints, which is all of it when its
 * first line, <?php, is missing (bms_hold_config_output()). An output buffer
 * the file opens stays, such as one that compresses the page, unless there
 * is something in it.
 */
function bms_load_config_file(): array
{
    static $watched = false;
    $state = &bms_config_state();
    $path = bms_config_path();
    if (!$watched) {
        $watched = true;
        register_shutdown_function(static function (): void {
            $stopped = bms_config_stopped_request();
            if ($stopped !== null && PHP_SAPI === 'cli') {
                bms_end_command_without_config($stopped);
            }
        });
    }
    // PHP gives a handler no error that stops it, and no warning about the
    // code as it reads the file. It is told to say nothing about those.
    $reporting = error_reporting();
    $quiet = $reporting & ~(BMS_ERRORS_THAT_STOP_PHP | E_COMPILE_WARNING);
    set_error_handler(static function (int $type, string $message, string $file, int $line): bool {
        if (!bms_config_state()['loading']) {
            return false;
        }
        if (($type & BMS_ERRORS_THAT_STOP_PHP) !== 0) {
            // One that the file raises itself, with trigger_error().
            throw new ErrorException('', 0, $type, $file, $line);
        }
        if ((error_reporting() & $type) !== 0) {
            bms_log_config_note('PHP raised ' . bms_php_error_name($type), $file, $line);
        }
        return true;
    });
    error_reporting($quiet);
    error_clear_last();
    $state['level'] = $level = ob_get_level();
    $state['status'] = http_response_code();
    $state['printed'] = false;
    $state['answer'] = '';
    $state['loading'] = true;
    ob_start('bms_hold_config_output', 1);
    try {
        if (!is_readable($path)) {
            throw new BmsConfigUnreadable('PHP may not open the file', $path, 0);
        }
        $loaded = require $path;
    } catch (BmsConfigUnreadable $e) {
        throw $e;
    } catch (Throwable $e) {
        // An error at the file's first step is raised here, not in it.
        $inside = $e->getFile() !== __FILE__;
        // The error itself goes no further, with its message and its trace.
        throw new BmsConfigUnreadable('PHP stopped at an error (' . get_class($e) . ')', $inside ? $e->getFile() : $path, $inside ? $e->getLine() : 0);
    } finally {
        $state['loading'] = false;
        // The file didn't end the request, so none of it was an answer.
        $state['printed'] = $state['printed'] || bms_is_text($state['answer']);
        $state['answer'] = '';
        $open = array_slice(ob_get_status(true), $level);
        $held = array_sum(array_column($open, 'buffer_used')) > 0;
        if ($held || ($open !== [] && end($open)['name'] === 'bms_hold_config_output')) {
            while (ob_get_level() > $level) {
                $state['printed'] = $state['printed'] || bms_is_text((string)ob_get_contents());
                if (!@ob_end_clean()) {
                    break;
                }
            }
        }
        restore_error_handler();
        if (error_reporting() === $quiet) {
            error_reporting($reporting);
        }
    }
    $last = error_get_last();
    if (is_array($last) && $last['type'] === E_COMPILE_WARNING) {
        bms_log_config_note('PHP raised E_COMPILE_WARNING', $last['file'], $last['line']);
    }
    $database = is_array($loaded) ? ($loaded['database'] ?? null) : null;
    if (is_file(bms_installed_lock_path()) && (!is_array($database) || empty($database['host']) || empty($database['name']) || empty($database['user']))) {
        throw new BmsConfigUnreadable(is_array($loaded) ? 'The file names no database' : 'The file gave no settings', $path, 1);
    }
    if ($state['printed']) {
        bms_log_config_note('Text outside PHP code was left out', $path, 0);
    }
    return is_array($loaded) ? $loaded : [];
}

/**
 * The output buffer config.php runs in. What the file prints is dropped as
 * it comes, but for what follows an HTTP status the file has set: that goes
 * out if the file then ends the request (bms_config_stopped_request()).
 * Below a buffer the file opened, this one stays, and passes on what comes
 * later.
 */
function bms_hold_config_output(string $text): string
{
    $state = &bms_config_state();
    if (!$state['loading']) {
        $text = $state['answer'] . $text;
        $state['answer'] = '';
        return $text;
    }
    if (bms_config_answers()) {
        $state['answer'] .= $text;
    } elseif (bms_is_text($text)) {
        $state['printed'] = true;
    }
    return '';
}

/** Whether config.php, as it loads, has set the answer's HTTP status, as a redirect to HTTPS does. There is none on the command line. */
function bms_config_answers(): bool
{
    return PHP_SAPI !== 'cli' && http_response_code() !== bms_config_state()['status'];
}

/** Whether $printed is more than a blank line, or the mark some editors begin a file with. It makes no copy of what may be a whole file. */
function bms_is_text(string $printed): bool
{
    return strspn($printed, "\xEF\xBB\xBF \t\r\n") < strlen($printed);
}

/**
 * The failure of a config.php that ended the request, or null: at an error
 * PHP stops at and nothing can catch, such as a comma too many, or at an
 * exit in the file. What answers for the request as it ends asks this first:
 * from then on bms_config() throws the failure, and the file is not loaded
 * again. A file that set the answer's HTTP status before its exit has
 * answered itself, as with a redirect to HTTPS: that is no failure.
 */
function bms_config_stopped_request(): ?BmsConfigUnreadable
{
    $state = &bms_config_state();
    if ($state['loading']) {
        $last = error_get_last();
        $error = is_array($last) && ($last['type'] & BMS_ERRORS_THAT_STOP_PHP) !== 0;
        $state['loading'] = false;
        if (!$error && bms_config_answers()) {
            // A redirect needs no text.
            while (preg_grep('/^Location:/i', headers_list()) !== [] && ob_get_level() > $state['level'] && @ob_end_clean()) {
                $state['answer'] = '';
            }
            if ($state['printed']) {
                bms_log_config_note('Text outside PHP code was left out', bms_config_path(), 0);
            }
            return null;
        }
        $state['answer'] = '';
        $state['stopped'] = $state['failure'] = $error
            ? new BmsConfigUnreadable('PHP stopped at an error (' . bms_php_error_name($last['type']) . ')', $last['file'], $last['line'])
            : new BmsConfigUnreadable('The file ended the request', bms_config_path(), 0);
        bms_log_sanitized_exception('config.php', $state['stopped'], 'configuration can\'t be read');
    }
    return $state['stopped'];
}

/** Log $note about a place in config.php, or in a file it loads, once in a request. */
function bms_log_config_note(string $note, string $file, int $line): void
{
    $state = &bms_config_state();
    $place = $file . ':' . ($line > 0 ? $line : $note);
    if (isset($state['noted'][$place])) {
        return;
    }
    $state['noted'][$place] = true;
    error_log('Bonumark Stream configuration [config.php]: ' . $note . ' in ' . $file . ($line > 0 ? ' on line ' . $line : ''));
}

/** The name of PHP's error type $type, such as E_WARNING. */
function bms_php_error_name(int $type): string
{
    return match ($type) {
        E_ERROR => 'E_ERROR',
        E_WARNING => 'E_WARNING',
        E_PARSE => 'E_PARSE',
        E_NOTICE => 'E_NOTICE',
        E_CORE_ERROR => 'E_CORE_ERROR',
        E_COMPILE_ERROR => 'E_COMPILE_ERROR',
        E_USER_ERROR => 'E_USER_ERROR',
        E_USER_WARNING => 'E_USER_WARNING',
        E_USER_NOTICE => 'E_USER_NOTICE',
        E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
        E_DEPRECATED => 'E_DEPRECATED',
        E_USER_DEPRECATED => 'E_USER_DEPRECATED',
        default => 'an error of type ' . $type,
    };
}

/**
 * What a command-line script says, and its exit status, when nothing in it
 * catches a config.php that can't be read.
 */
function bms_end_command_without_config(Throwable $e): void
{
    if (!$e instanceof BmsConfigUnreadable) {
        throw $e;
    }
    fwrite(STDERR, '_bonumark_stream/config.php can\'t be read: ' . $e->detail() . ".\n");
    exit(1);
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
        bms_redirect_to_installer();
    }
    bms_remove_left_setup_key();
}

/** Remove a setup key file that is on this installed site, where it opens nothing (bms_install_key_remove()). */
function bms_remove_left_setup_key(): void
{
    if (is_file(bms_root_path('setup-key.php'))) {
        require_once __DIR__ . '/install-key.php';
        bms_install_key_remove();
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
