<?php

/**
 * System Check: its probes of the site's own address and the rows it
 * shows. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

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
 * The settings of PHP's session cookie that the host locks, so no site can
 * change them: set with php_admin_value or php_admin_flag, in a PHP-FPM
 * pool or under mod_php. php_value, php.ini and .user.ini don't lock a
 * setting. Bonumark Stream sends its own session cookie whatever these are
 * (bms_send_session_cookie()). PHP's session.cookie_domain is left out: the
 * site's cookie follows it, locked or not.
 *
 * @return list<string>
 */
function bms_locked_session_cookie_settings(): array
{
    if (!function_exists('ini_get_all')) {
        return [];
    }
    $settings = @ini_get_all('session');
    if (!is_array($settings)) {
        return [];
    }
    $locked = [];
    foreach (['session.name', 'session.use_cookies', 'session.cookie_lifetime', 'session.cookie_path', 'session.cookie_secure', 'session.cookie_httponly', 'session.cookie_samesite'] as $setting) {
        $access = $settings[$setting]['access'] ?? null;
        if (is_int($access) && ($access & INI_USER) === 0) {
            $locked[] = $setting;
        }
    }
    return $locked;
}

/**
 * What it means that PHP's upload progress, session.upload_progress.enabled,
 * is on (bms_session_upload_progress_on()), as System Check and the
 * installer say it.
 */
function bms_session_upload_progress_notice(): string
{
    return 'session.upload_progress.enabled is on: for an upload that asks for its progress, PHP can write a session file under a session ID the upload names, or one PHP makes, before Bonumark Stream runs. Bonumark Stream never uses these files, and they stay until the host\'s session cleanup removes them. Current PHP releases also refuse every change to a session setting while it is on; Bonumark Stream changes none, and checks each session itself. Turn session.upload_progress.enabled off in PHP\'s settings unless other software on this site needs it.';
}

/**
 * Whether PHP's display_errors is on in this request. The site turns it off
 * as each web request starts (functions.php), so it is on only where the
 * host keeps it on, as php_admin_flag or php_admin_value do. PHP's messages
 * then stay off the pages all the same (bms_answer_failures()), but for one
 * PHP gives before the site's code runs. PHP reads on, yes, true, stdout, stderr and any
 * number but 0 as on, and a web request prints even stderr's on the page.
 */
function bms_php_shows_errors(): bool
{
    $value = strtolower(trim((string)ini_get('display_errors')));
    if (in_array($value, ['on', 'yes', 'true', 'stdout', 'stderr'], true)) {
        return true;
    }
    // PHP keeps the number in a byte.
    return ((int)$value & 0xFF) !== 0;
}

/**
 * System Check's rows. $packageFiles adds the one that reads every file of
 * the release (bms_package_integrity_check_item()).
 */
function bms_security_status(bool $packageFiles = false): array
{
    $items = [];
    $items[] = [
        'label' => 'PHP version',
        'status' => version_compare(PHP_VERSION, '8.1.0', '>=') ? 'pass' : 'fail',
        'message' => PHP_VERSION . (version_compare(PHP_VERSION, '8.2.0', '>=') ? ' is supported.' : (version_compare(PHP_VERSION, '8.1.0', '>=') ? ' is supported. PHP 8.2 or newer is recommended.' : ' is below the PHP 8.1 minimum target.')),
    ];
    $httpAddress = bms_site_https_notice();
    $items[] = [
        'label' => 'HTTPS',
        'status' => bms_is_https() && $httpAddress === '' ? 'pass' : 'warn',
        'message' => match (true) {
            $httpAddress !== '' => $httpAddress,
            bms_is_https() => 'Admin requests appear to be using HTTPS.',
            default => 'HTTPS was not detected. Use HTTPS for real sites.',
        },
    ];
    $move = bms_site_move();
    $items[] = [
        'label' => 'Site address',
        'status' => $move === null ? 'pass' : 'warn',
        'message' => $move === null ? 'The site\'s address is ' . (bms_site_url() !== '' ? rtrim(bms_site_url(), '/') : 'not set') . '.' : bms_site_move_notice(),
    ];
    $unknownTimezone = bms_unknown_site_timezone();
    $items[] = [
        'label' => 'Time zone',
        'status' => $unknownTimezone === '' ? 'pass' : 'warn',
        'message' => $unknownTimezone === '' ? 'The site runs on ' . bms_site_timezone_name() . '.' : bms_unknown_timezone_text($unknownTimezone),
    ] + ($unknownTimezone === '' ? [] : ['link' => ['page' => 'settings.php', 'label' => 'Choose a time zone in General']]);
    $autoStart = filter_var(ini_get('session.auto_start'), FILTER_VALIDATE_BOOLEAN);
    $uploadProgress = bms_session_upload_progress_on();
    require_once __DIR__ . '/server-rules.php';
    $locked = bms_locked_session_cookie_settings();
    $items[] = [
        'label' => 'PHP sessions',
        'status' => $autoStart || $uploadProgress ? 'warn' : 'pass',
        'message' => ($autoStart
            ? 'session.auto_start is on: PHP starts a session of its own on every request, before Bonumark Stream runs. Bonumark Stream ends that session without saving it, takes back its cookie, and uses its own session, with its own cookie settings, only when a request needs one. PHP still opens a session on every request, so turn session.auto_start off in PHP\'s settings unless other software on this site needs it.'
            : 'session.auto_start is off. Bonumark Stream starts its own session only when a request needs one.')
            . ($uploadProgress
                ? ' ' . bms_session_upload_progress_notice()
                : '')
            . ($locked !== []
                ? ' The host locks ' . bms_server_rules_list($locked) . ' in PHP\'s settings, so no site can change ' . (count($locked) === 1 ? 'it' : 'them') . '. Bonumark Stream sends its own session cookie anyway, in place of PHP\'s, with its own name and path, Secure on HTTPS, HttpOnly and SameSite=Lax.'
                : ''),
    ];
    $showsErrors = bms_php_shows_errors();
    $items[] = [
        'label' => 'PHP error messages',
        'status' => $showsErrors ? 'warn' : 'pass',
        'message' => $showsErrors
            ? 'display_errors is on: the host keeps it on, where Bonumark Stream turns it off as each request starts, as php_admin_flag or php_admin_value do. Bonumark Stream keeps PHP\'s messages off its pages from its first line on, and in the error log. One that PHP gives before that, as for a file it can\'t run, still shows, and can name the site\'s files and folders, to whoever opens the page. Turn display_errors off in PHP\'s settings.'
            : 'display_errors is off: PHP\'s warnings and errors are not shown on the site\'s pages. PHP\'s error log keeps them where the host turns log_errors on.',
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
    $mbstring = function_exists('bms_php_supports_mbstring') ? bms_php_supports_mbstring() : extension_loaded('mbstring');
    $items[] = [
        'label' => 'PHP mbstring',
        'status' => $mbstring ? 'pass' : 'fail',
        'message' => $mbstring ? 'mbstring is available.' : 'mbstring is not available. Bonumark Stream requires it: ask your host to enable it.',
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
            if (($recoveryState['phase'] ?? '') === 'software_copy') {
                $migrationStatus = 'fail';
                $migrationMessage = 'An upgrade to v' . ($recoveryState['to_version'] !== '' ? $recoveryState['to_version'] : 'unknown') . ' stopped before all of its files were in place, so its database changes have not run. Open Admin → Upgrade, upload the same package again and run it: it goes on from there.';
            } elseif ($recoveryState !== []) {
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
    $items[] = bms_folder_rules_check_item('assets/themes/.htaccess', (string)($webServer['family'] ?? 'unknown'));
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

    if ($packageFiles) {
        $items[] = bms_package_integrity_check_item();
    }
    $automaticUpgrade = bms_automatic_upgrade_capability();
    if (($automaticUpgrade['status'] ?? '') === 'available') {
        $upgradeMessage = 'Package-managed application files are writable by the web/PHP process. Admin ZIP software upgrades are available.';
        $upgradeStatus = 'pass';
        require_once __DIR__ . '/release-files.php';
        $uploadLimit = bms_release_upload_limit();
        if ($uploadLimit < bms_release_upload_room()) {
            $upgradeStatus = 'warn';
            $upgradeMessage = 'Package-managed application files are writable by the web/PHP process, but ' . ($uploadLimit > 0
                ? 'PHP takes uploads of at most ' . bms_format_bytes($uploadLimit) . ' here, which is too small for a release ZIP: they are about 2 MB and grow. Ask your host to raise upload_max_filesize and post_max_size to 8 MB or more.'
                : 'PHP takes no uploads here, so no release ZIP either, because its setting file_uploads is off. Ask your host to turn file_uploads on.')
                . ' Until then, put the ZIP on the server and run php scripts/deploy-update.php as the account that owns the site\'s files.';
        }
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
    // The libcurl PHP's cURL was built against, which outbound requests need
    // to be 7.49 or later (outbound-request.php).
    require_once __DIR__ . '/outbound-request.php';
    if (bms_outbound_curl_state() !== 'missing') {
        $items[] = bms_outbound_curl_check_item();
    }

    $themeInstall = bms_theme_zip_install_capability();
    $items[] = [
        'label' => 'Theme ZIP installation',
        'status' => !empty($themeInstall['available']) ? 'pass' : 'warn',
        'message' => (string)($themeInstall['message'] ?? 'Theme ZIP installation capability could not be determined.'),
    ];

    $items[] = bms_public_theme_check_item();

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
    // At the address Admin is open at: the site's own, or the one it moved to.
    $publicUrlProbe = bms_probe_public_url_mode($move['open'] ?? null);
    $items[] = [
        'label' => 'Public URL mode',
        'status' => (string)($publicUrlProbe['status'] ?? 'warn'),
        'message' => (string)($publicUrlProbe['message'] ?? 'Public URL routing could not be verified.'),
    ];
    // Due scheduled posts the last scheduled-task run could not publish
    // (scheduler.php, which System Check loads).
    if ($dbStatus === 'pass' && function_exists('bms_scheduled_posts_check_item')) {
        $items[] = bms_scheduled_posts_check_item();
    }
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
 * System Check row for the files of the installed release, each compared with
 * the release manifest (bms_release_files_report()). It reads every one of
 * them, so only the System Check screen shows it. Reports only.
 */
function bms_package_integrity_check_item(): array
{
    require_once __DIR__ . '/release-files.php';
    $label = 'Package integrity';
    if (function_exists('bms_upgrade_recovery_state') && (bms_upgrade_recovery_state()['phase'] ?? '') === 'software_copy') {
        return ['label' => $label, 'status' => 'fail', 'message' => 'An upgrade stopped before all of its files were in place, so files of both versions may be here. Run the same package again in Admin → Upgrade, then look at this row.'];
    }
    $report = bms_release_files_report();
    if ($report['checked'] === 0) {
        return ['label' => $label, 'status' => 'fail', 'message' => '_bonumark_stream/RELEASE-MANIFEST.json is missing or can\'t be read, so the software\'s files could not be checked. Copy it, and the rest of the release, from its ZIP.'];
    }
    $status = 'pass';
    $said = [];
    foreach (['different' => 'not as this release ships them', 'missing' => 'missing'] as $kind => $words) {
        $count = count($report[$kind]);
        if ($count > 0) {
            $status = 'fail';
            $said[] = $count . ' of the release\'s ' . $report['checked'] . ' files ' . ($count === 1 ? 'is ' : 'are ') . ($count === 1 && $kind === 'different' ? 'not as this release ships it' : $words) . ': ' . bms_release_file_list($report[$kind]) . '.';
        }
    }
    if ($said === []) {
        $said[] = 'All ' . $report['checked'] . ' files of this release are in place and as it ships them.';
    } else {
        $said[] = 'Copy ' . (count($report['different']) + count($report['missing']) === 1 ? 'it' : 'them') . ' from this release\'s ZIP, bonumark-stream-v' . bms_version() . '.zip, over the site\'s, with FTP or your host\'s file manager.'
            . (in_array('.htaccess', $report['different'], true) ? ' In .htaccess, keep lines of your own, above or below Bonumark Stream\'s rules.' : '');
    }
    if ($report['earlier'] !== []) {
        $status = $status === 'pass' ? 'warn' : $status;
        $said[] = 'Left over from an earlier release, to delete: ' . bms_release_file_list($report['earlier']) . '.';
    }
    if ($report['other'] !== []) {
        // A file that can run is worth a look: only the owner knows whether
        // it is theirs.
        $scripts = array_values(array_filter($report['other'], 'bms_path_has_script_extension'));
        $status = $status === 'pass' && $scripts !== [] ? 'warn' : $status;
        $said[] = 'In its folders are files no release shipped, which upgrades keep as yours: ' . bms_release_file_list(array_merge($scripts, array_diff($report['other'], $scripts))) . '. Delete any you did not put there.';
    }
    return ['label' => $label, 'status' => $status, 'message' => implode(' ', $said)];
}

/**
 * System Check row for media/.htaccess, compared with the release's managed
 * copy. Reports only; finishing an upgrade installs the file, or replaces a
 * copy an earlier release shipped, and leaves one edited on the site.
 */
function bms_media_rules_check_item(string $webServerFamily): array
{
    return bms_folder_rules_check_item('media/.htaccess', $webServerFamily);
}

/**
 * System Check row for the public theme: whether the site uses the one chosen
 * in Admin, and what Theme Health finds wrong with it where it can't.
 * Reports only.
 */
function bms_public_theme_check_item(): array
{
    require_once __DIR__ . '/themes.php';
    $row = ['label' => 'Public theme', 'status' => 'warn'];
    $left = bms_public_theme_not_loaded();
    if ($left !== null) {
        return $row + ['message' => 'The theme ' . $left['name'] . ' is chosen, but the site can\'t use it and shows Midnight Ledger instead. ' . implode(' ', $left['errors']) . ' Install a corrected version, or choose another theme in Admin → Settings → Themes.'];
    }
    $theme = bms_active_public_theme();
    $errors = (array)($theme['health']['errors'] ?? []);
    if ($errors !== []) {
        return $row + ['message' => 'The theme ' . (string)$theme['name'] . ' is active, and Theme Health finds something wrong with it. ' . implode(' ', $errors)];
    }
    return ['status' => 'pass'] + $row + ['message' => 'The theme ' . (string)$theme['name'] . ' is active, and Theme Health finds nothing wrong with it.'];
}

/**
 * System Check row for a folder rules file (bms_server_rules_folder_files()):
 * Media folder rules or Theme folder rules. Reports only.
 */
function bms_folder_rules_check_item(string $relative, string $webServerFamily): array
{
    require_once __DIR__ . '/server-rules.php';
    $media = $relative === 'media/.htaccess';
    $label = $media ? 'Media folder rules' : 'Theme folder rules';
    $folder = $media ? 'media/' : 'assets/themes/';
    $copy = bms_server_rules_files()[$relative] ?? '';
    $does = 'stops Apache and LiteSpeed from running any file in ' . $folder . ' as a script and sends restrictive headers for ' . ($media ? 'uploaded' : 'theme') . ' files.';
    $status = (string)(bms_server_rules_file_state($relative)['status'] ?? 'unavailable');
    if ($status === 'current') {
        return ['label' => $label, 'status' => 'pass', 'message' => $webServerFamily === 'nginx'
            ? $relative . ' matches this release. Nginx does not read it; the /' . $folder . ' location in the shipped server block applies the same rules.'
            : $relative . ' matches this release. It ' . $does];
    }
    $repair = ' Copy ' . $relative . ' from the release ZIP into the site\'s ' . rtrim($folder, '/') . ' folder, or run php scripts/run-migrations.php --run as the application owner.';
    if ($status === 'unavailable') {
        return ['label' => $label, 'status' => 'warn', 'message' => $relative . ' could not be checked because this release\'s copy of it is missing or does not match the release manifest.' . $repair];
    }
    $problem = match ($status) {
        'missing' => $relative . ' is missing.',
        'earlier' => $relative . ' is not this release\'s copy. It was not edited on this site, so finishing an upgrade replaces it.',
        'edited' => $relative . ' was edited on this site, so upgrades keep it.',
        default => $relative . ' is not a regular file.',
    };
    if ($status === 'edited') {
        $repair = ' Compare it with _bonumark_stream/app/server-rules/' . $copy . ' and add the rules it lacks, or replace it with that copy.';
    }
    if ($webServerFamily === 'nginx') {
        return ['label' => $label, 'status' => 'warn', 'message' => $problem . ' Nginx does not read it and applies the same rules through the /' . $folder . ' location in the shipped server block, but the file is part of the release.' . $repair];
    }
    return ['label' => $label, 'status' => 'fail', 'message' => $problem . ' This release\'s copy ' . $does . $repair];
}

/**
 * System Check row for the release's server rules files: the .htaccess file
 * of each folder the site has, outside media/ and assets/themes/, which
 * Media folder rules and Theme folder rules check. Reports only. Opening an
 * Admin page installs a missing one (bms_install_missing_server_rules_for_owner()),
 * so one this row finds missing could not be installed.
 */
function bms_server_rules_check_item(string $webServerFamily): array
{
    require_once __DIR__ . '/server-rules.php';
    $label = 'Server rules files';
    $missing = array_values(array_diff(bms_server_rules_missing(), bms_server_rules_folder_files()));
    if ($missing === []) {
        return ['label' => $label, 'status' => 'pass', 'message' => $webServerFamily === 'nginx'
            ? 'Every .htaccess file of this release outside media/ and assets/themes/ is in place. Nginx does not read them; the shipped server block applies the same rules.'
            : 'Every .htaccess file of this release outside media/ and assets/themes/ is in place.'];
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
