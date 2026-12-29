<?php
/**
 * Security hardening regression test. Needs no database.
 *
 * Covers theme SVG refusal and the passive-file server rules, Markdown
 * placeholder escaping, the shared outbound address guard, Sendmail
 * hardening, the media PHP denial, the minimal API status payload, the
 * dot-directory and WebFinger rules, and the related public fixes. Also the
 * SMTP password encryption, upgrade recovery bound to its package, the
 * current-password check for your own Admin reset, the uniform public
 * sign-in failure, and the password check that costs the same work with or
 * without an account. Also the repository-only boundary in a repository tree and
 * in a release package, the upgrade finish step that installs media/.htaccess
 * and removes repository files, the mode of an upgrade backup's copy of
 * config.php, and the addresses System Check probes.
 *
 * Every check is reported, so a run against an older tree shows exactly which
 * protections are missing. Theme installation and config-dependent checks run
 * in a child process inside a disposable copy of the application, so this test
 * never writes to the tree under test. The checks, temporary folders and
 * loopback servers come from scripts/fixtures/disposable-site.php.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

$root = dirname(__DIR__);

// Child mode: run one isolated check inside a disposable copy of the tree.
if (($argv[1] ?? '') === '--child') {
    bms_sec_child((string)($argv[2] ?? ''), (string)($argv[3] ?? ''));
    exit(0);
}

// Only the parent process loads the harness.
require __DIR__ . '/fixtures/disposable-site.php';
require_once $root . '/_bonumark_stream/app/functions.php';
require_once $root . '/_bonumark_stream/app/markdown.php';
require_once $root . '/_bonumark_stream/app/link-preview.php';
require_once $root . '/_bonumark_stream/app/import-media.php';
require_once $root . '/_bonumark_stream/app/activitypub-inbox.php';
require_once $root . '/_bonumark_stream/app/mail.php';
require_once $root . '/_bonumark_stream/app/api.php';
require_once $root . '/_bonumark_stream/app/upgrader.php';
require_once __DIR__ . '/fixtures/export-ignore.php';

/** bts_check(), with the section in front of the label: "[section] label". */
function bms_sec_check(string $section, string $label, bool $condition): void
{
    bts_check($condition, '[' . $section . '] ' . $label);
}

/** Run a section, reporting an unexpected exception as one failure. */
function bms_sec_section(string $section, callable $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        bms_sec_check($section, 'section completed without an unexpected ' . get_class($e) . ': ' . $e->getMessage(), false);
    }
}

function bms_sec_file(string $relative): string
{
    global $root;
    $path = $root . '/' . $relative;
    return is_file($path) ? (string)file_get_contents($path) : '';
}

/**
 * Check one tree's repository-only boundary, as label => passed.
 *
 * .gitattributes is the one list of repository-only paths, read by
 * scripts/fixtures/export-ignore.php. In a repository tree it must be in the
 * form that reader accepts, export-ignore itself, and name only paths the
 * tree has, since a misspelled line would leave the real path in every
 * package. A release package built with git archive has no .gitattributes,
 * and every file it holds must be one its release manifest lists: the
 * manifest is made without the repository-only paths, so a package that
 * still holds one, or any other file, fails. A repository tree that lost
 * .gitattributes is checked as a package and fails the same way.
 */
function bms_sec_repository_only_boundary(string $tree): array
{
    if (is_file($tree . '/.gitattributes')) {
        try {
            $paths = bm_export_ignored_paths($tree) ?? [];
        } catch (RuntimeException $e) {
            return ['.gitattributes is in the form the release tools read: ' . $e->getMessage() => false];
        }
        $checks = ['.gitattributes is in the form the release tools read' => true, '.gitattributes export-ignores itself' => in_array('.gitattributes', $paths, true)];
        foreach ($paths as $path) {
            $checks['/' . $path . ', which .gitattributes export-ignores, is in this repository tree'] = bm_export_ignored_present($tree, $path);
        }
        return $checks;
    }
    $manifest = json_decode((string)@file_get_contents($tree . '/_bonumark_stream/RELEASE-MANIFEST.json'), true);
    $listed = [];
    foreach (is_array($manifest['files'] ?? null) ? $manifest['files'] : [] as $entry) {
        $listed[(string)($entry['path'] ?? '')] = true;
    }
    $unlisted = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tree, FilesystemIterator::SKIP_DOTS)) as $item) {
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($tree) + 1));
        if ($relative !== '_bonumark_stream/RELEASE-MANIFEST.json' && !isset($listed[$relative])) {
            $unlisted[] = $relative;
        }
    }
    sort($unlisted);
    return [
        'Release package has a release manifest that lists its files' => $listed !== [],
        'Release package holds only files its release manifest lists' . ($unlisted === [] ? '' : '; it also holds ' . implode(', ', array_slice($unlisted, 0, 5))) => $unlisted === [],
    ];
}

/** Build a ZIP from a map of relative path => bytes. */
function bms_sec_zip(string $path, array $files): void
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not create a test ZIP.');
    }
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
}

function bms_sec_theme_manifest(string $slug, string $screenshot, array $images): string
{
    return (string)json_encode([
        'name' => 'Security Fixture ' . $slug,
        'slug' => $slug,
        'version' => '1.0.0',
        'author' => 'Bonumark test',
        'description' => 'Disposable theme for the security regression test.',
        'screenshot' => $screenshot,
        'assets' => ['css' => ['assets/css/theme.css'], 'images' => $images, 'fonts' => []],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
}

function bms_sec_png(): string
{
    return (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII=');
}

/** Attributes of every element in an HTML fragment, as [tag, name, value] rows. */
function bms_sec_html_attributes(string $html): array
{
    $document = new DOMDocument('1.0', 'UTF-8');
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><div id="bms-security-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    $rows = [];
    foreach ($document->getElementsByTagName('*') as $element) {
        if ($element instanceof DOMElement && $element->hasAttributes()) {
            foreach ($element->attributes as $attribute) {
                $rows[] = [strtolower($element->tagName), strtolower($attribute->name), (string)$attribute->value];
            }
        }
    }
    return $rows;
}

/** Attribute names core Markdown may emit. Anything else was injected. */
function bms_sec_markdown_attribute_allowed(string $name): bool
{
    return in_array($name, ['id', 'href', 'src', 'alt', 'title', 'loading', 'decoding', 'fetchpriority', 'sizes', 'srcset', 'width', 'height', 'controls', 'preload', 'class'], true);
}

/** Every address of a CIDR range worth sampling: first, an inner one, and last. */
function bms_sec_cidr_samples(string $cidr): array
{
    [$network, $bits] = explode('/', $cidr, 2);
    $packed = inet_pton($network);
    $bits = (int)$bits;
    $length = strlen($packed);
    $first = '';
    $last = '';
    $inner = '';
    for ($i = 0; $i < $length; $i++) {
        $hostBits = max(0, min(8, ($i + 1) * 8 - $bits));
        $mask = $hostBits >= 8 ? 0x00 : ((0xFF << $hostBits) & 0xFF);
        $byte = ord($packed[$i]) & $mask;
        $hostMask = (~$mask) & 0xFF;
        $first .= chr($byte);
        $last .= chr($byte | $hostMask);
        $inner .= chr($byte | ($hostMask & ($i === $length - 1 ? 0x05 : 0x5A)));
    }
    return array_values(array_unique([inet_ntop($first), inet_ntop($inner), inet_ntop($last)]));
}

/** Embed an IPv4 address in the three IPv6 forms that carry one. */
function bms_sec_ipv4_wrapped_forms(string $ipv4): array
{
    $octets = array_map('intval', explode('.', $ipv4));
    $high = sprintf('%x', ($octets[0] << 8) | $octets[1]);
    $low = sprintf('%x', ($octets[2] << 8) | $octets[3]);
    return [
        'IPv4-mapped' => '::ffff:' . $ipv4,
        'NAT64' => '64:ff9b::' . $high . ':' . $low,
        '6to4' => '2002:' . $high . ':' . $low . '::1',
    ];
}

/** Run one isolated child check and decode its JSON report. */
function bms_sec_run_child(string $tree, string $check): array
{
    global $root;
    $command = [PHP_BINARY, $root . '/scripts/security-hardening-test.php', '--child', $tree, $check];
    $run = bts_capture($command);
    $stdout = $run['stdout'];
    $stderr = $run['stderr'];
    $decoded = json_decode(trim($stdout), true);
    if (!is_array($decoded)) {
        throw new RuntimeException('Child check ' . $check . ' returned no report. ' . trim($stdout . ' ' . $stderr));
    }
    return $decoded;
}

/**
 * Child process body. Loads the application from the disposable tree, so any
 * file the code writes stays inside that tree.
 */
function bms_sec_child(string $tree, string $check): void
{
    $report = [];
    try {
        require_once $tree . '/_bonumark_stream/app/functions.php';
        require_once $tree . '/_bonumark_stream/app/theme-installer.php';
        require_once $tree . '/_bonumark_stream/app/registration.php';
        $fixtures = $tree . '/fixtures';

        if ($check === 'theme-install-svg') {
            // A ZIP that ships an SVG must be refused before extraction.
            $zipPath = $fixtures . '/svg-theme.zip';
            $zip = new ZipArchive();
            $zip->open($zipPath);
            $message = '';
            try {
                bms_theme_installer_safe_extract($zip, $fixtures . '/extract-svg');
            } catch (Throwable $e) {
                $message = $e->getMessage();
            }
            $zip->close();
            $report['zip_message'] = $message;
            $report['zip_extracted_svg'] = is_file($fixtures . '/extract-svg/svg-theme/assets/images/evil.svg');

            // A manifest that declares an SVG screenshot must be refused even
            // when no SVG file is shipped.
            $message = '';
            try {
                bms_theme_installer_install_candidate([
                    'manifest' => $fixtures . '/declared-svg/theme.json',
                    'private_root' => $fixtures . '/declared-svg',
                    'public_root' => $fixtures . '/declared-svg',
                    'package_root' => $fixtures . '/declared-svg',
                ]);
            } catch (Throwable $e) {
                $message = $e->getMessage();
            }
            $report['manifest_message'] = $message;
            $report['declared_svg_installed'] = is_dir(bms_themes_path('declared-svg')) || is_dir(bms_public_theme_asset_path('declared-svg'));
            $report['allowed_svg'] = bms_theme_installer_is_allowed_file('assets/images/screenshot.svg');
            $report['allowed_png'] = bms_theme_installer_is_allowed_file('assets/images/screenshot.png');
        } elseif ($check === 'theme-legacy-svg') {
            // A theme installed before SVG was refused keeps working and active.
            $manifest = bms_read_theme_manifest('legacy-svg');
            $health = is_array($manifest) ? bms_public_theme_package_health($manifest) : [];
            $report['manifest_read'] = is_array($manifest);
            $report['manifest_errors'] = is_array($manifest) ? array_values((array)($manifest['manifest_errors'] ?? [])) : ['unreadable'];
            $report['valid'] = !empty($health['valid']);
            $report['warnings'] = array_values((array)($health['warnings'] ?? []));
            $report['active_slug'] = bms_active_public_theme_slug();
            $report['screenshot_url'] = bms_public_theme_screenshot_url('legacy-svg');
        } elseif ($check === 'theme-stylesheets') {
            // What Theme Health says of a theme with each stylesheet.
            foreach (json_decode((string)file_get_contents($fixtures . '/stylesheets.json'), true) as $name => $css) {
                $folder = $fixtures . '/stylesheet-' . $name . '/assets/css';
                mkdir($folder, 0700, true);
                file_put_contents($folder . '/theme.css', base64_decode($css));
                $report[$name] = bms_theme_stylesheets_errors(dirname($folder, 2), ['assets/css/theme.css']);
            }
            // A folder that is a link, and one that leads back to itself.
            mkdir($fixtures . '/linked/assets/css', 0700, true);
            mkdir($fixtures . '/elsewhere', 0700, true);
            file_put_contents($fixtures . '/linked/assets/css/theme.css', '@import "more/paper.css";');
            file_put_contents($fixtures . '/elsewhere/paper.css', 'a { background: url(https://a.example/x) }');
            symlink($fixtures . '/elsewhere', $fixtures . '/linked/assets/css/more');
            symlink($fixtures . '/linked', $fixtures . '/elsewhere/back');
            $report['linked'] = bms_theme_stylesheets_errors($fixtures . '/linked', ['assets/css/theme.css']);
        } elseif ($check === 'bundled-theme') {
            $manifest = bms_read_theme_manifest('default');
            $health = is_array($manifest) ? bms_public_theme_package_health($manifest) : [];
            $report['screenshot'] = (string)($manifest['screenshot'] ?? '');
            $report['images'] = array_values((array)($manifest['assets']['images'] ?? []));
            $report['valid'] = !empty($health['valid']);
            $report['warnings'] = array_values((array)($health['warnings'] ?? []));
        } elseif ($check === 'verification-url') {
            $report['url'] = bms_registration_verification_url('token123');
        } elseif ($check === 'smtp-secret') {
            // The SMTP password is encrypted with a key from config.php's salt.
            $secret = 'pa"ss\\word ✓';
            $stored = bms_mail_encrypt_secret($secret);
            $report['prefixed'] = str_starts_with($stored, 'bms-enc:v1:');
            $report['no_plain'] = !str_contains($stored, 'pa"ss');
            $report['decrypts'] = bms_mail_decrypt_secret($stored) === $secret;
            $report['fresh_iv'] = bms_mail_encrypt_secret($secret) !== $stored;
            $report['plaintext_passthrough'] = bms_mail_decrypt_secret('legacy-plain-value') === 'legacy-plain-value';
            $payload = json_decode(substr($stored, strlen('bms-enc:v1:')), true);
            $ciphertext = base64_decode((string)($payload['ciphertext'] ?? ''), true);
            $ciphertext[0] = chr(ord($ciphertext[0]) ^ 1);
            $payload['ciphertext'] = base64_encode($ciphertext);
            try {
                bms_mail_decrypt_secret('bms-enc:v1:' . json_encode($payload));
                $report['tamper_refused'] = false;
            } catch (Throwable $e) {
                $report['tamper_refused'] = true;
            }
            $configPath = $tree . '/_bonumark_stream/config.php';
            $config = require $configPath;
            file_put_contents($configPath, "<?php\nreturn " . var_export(['security_salt' => bin2hex(random_bytes(16))] + $config, true) . ";\n");
            bms_config(true);
            try {
                bms_mail_decrypt_secret($stored);
                $report['other_salt_refused'] = false;
            } catch (Throwable $e) {
                $report['other_salt_refused'] = true;
            }
            file_put_contents($configPath, "<?php\nreturn " . var_export(['security_salt' => 'short-salt'] + $config, true) . ";\n");
            bms_config(true);
            $report['short_salt_unavailable'] = !bms_mail_secret_storage_available();
            try {
                bms_mail_encrypt_secret('x');
                $report['short_salt_refused'] = false;
            } catch (Throwable $e) {
                $report['short_salt_refused'] = true;
            }
            file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
            bms_config(true);
        } elseif ($check === 'recovery-package') {
            // Upgrade recovery resumes with the exact package that started it.
            require_once $tree . '/_bonumark_stream/app/upgrader.php';
            if (!is_dir($tree . '/_bonumark_stream/data')) {
                mkdir($tree . '/_bonumark_stream/data', 0700, true);
            }
            $marker = bms_upgrade_recovery_marker_path();
            $digest = hash('sha256', 'package bytes');
            $other = hash('sha256', 'other package bytes');
            $status = static function (string $version, string $sha): string {
                try {
                    return bms_upgrade_recovery_package_status($version, $sha);
                } catch (Throwable $e) {
                    return 'refused';
                }
            };
            $report['none'] = $status('9.9.9', $digest);
            bms_write_upgrade_recovery_state(['status' => 'recovery_required', 'from_version' => '9.9.8', 'to_version' => '9.9.9', 'backup_path' => 'backup', 'package_sha256' => $digest]);
            $report['recorded'] = (string)(bms_upgrade_recovery_state()['package_sha256'] ?? '') === $digest;
            $report['match'] = $status('9.9.9', $digest);
            $report['different'] = $status('9.9.9', $other);
            $report['other_version'] = $status('9.9.10', $digest);
            $report['package_match'] = [$status('9.9.9', $digest), $status('9.9.9', $other), $status('9.9.9', ''), $status('9.9.10', $digest)];
            try {
                bms_upgrade_assert_recovery_allows_package('9.9.9', $other);
                $report['different_refused'] = false;
            } catch (Throwable $e) {
                $report['different_refused'] = $e instanceof BmsUpgradeRecoveryPackageException;
            }
            $report['different_acknowledged'] = bms_upgrade_assert_recovery_allows_package('9.9.9', $other, true);
            $report['match_allowed'] = bms_upgrade_assert_recovery_allows_package('9.9.9', $digest);
            file_put_contents($marker, json_encode(['status' => 'recovery_required', 'from_version' => '9.9.8', 'to_version' => '9.9.9', 'backup_path' => 'backup']));
            $report['legacy'] = $status('9.9.9', $digest);
            file_put_contents($marker, json_encode(['status' => 'migration_in_progress', 'to_version' => '9.9.9', 'package_sha256' => $digest]));
            // A stopped upgrade leaves its marker so; one that runs holds the
            // migration lock.
            $report['stopped'] = [$status('9.9.9', $digest), $status('9.9.9', $other), $status('9.9.10', $digest)];
            if (!is_dir($tree . '/_bonumark_stream/tmp')) {
                mkdir($tree . '/_bonumark_stream/tmp', 0700, true);
            }
            $running = proc_open([PHP_BINARY, '-r', '$lock = fopen($argv[1], "c"); flock($lock, LOCK_EX); echo "held\n"; fgets(STDIN);', $tree . '/_bonumark_stream/tmp/migration.lock'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
            fgets($pipes[1]);
            $report['in_progress'] = $status('9.9.9', $digest);
            fclose($pipes[0]);
            proc_close($running);
            bms_upgrade_write_recovery_marker(['status' => 'recovery_required', 'from_version' => '9.9.8', 'to_version' => '9.9.9', 'backup_path' => 'backup', 'package_sha256' => $digest]);
            $report['written'] = (string)(json_decode((string)file_get_contents($marker), true)['package_sha256'] ?? '') === $digest;
            bms_clear_upgrade_recovery_state();
        } elseif ($check === 'finish-site-files') {
            // The upgraded code finishes the site files after an upgrade.
            require_once $tree . '/_bonumark_stream/app/upgrader.php';
            $backup = is_file($tree . '/backup-root.txt') ? trim((string)file_get_contents($tree . '/backup-root.txt')) : '';
            $result = bms_upgrade_finish_site_files($backup);
            $report['result'] = $result;
            $report['notices'] = bms_upgrade_finish_site_files_notices($result);
            $report['state_after'] = bms_server_rules_file_state('media/.htaccess')['status'];
        } else {
            $report['error'] = 'unknown check';
        }
    } catch (Throwable $e) {
        $report['exception'] = get_class($e) . ': ' . $e->getMessage();
    }
    fwrite(STDOUT, (string)json_encode($report, JSON_UNESCAPED_SLASHES) . "\n");
}

// ---------------------------------------------------------------------------
// H1: themes cannot ship SVG; installed SVG keeps working; passive-file rules.
// ---------------------------------------------------------------------------
$tree = bts_temp_dir('tree');
foreach (['_bonumark_stream/app', '_bonumark_stream/themes', 'assets/themes'] as $folder) {
    mkdir($tree . '/' . $folder, 0700, true);
    bts_copy_tree($root . '/' . $folder, $tree . '/' . $folder);
}
copy($root . '/_bonumark_stream/VERSION', $tree . '/_bonumark_stream/VERSION');
mkdir($tree . '/_bonumark_stream/tmp', 0700, true);
mkdir($tree . '/fixtures/declared-svg/assets/css', 0700, true);

// Config only, no installed.lock: settings resolve from config.php.
file_put_contents($tree . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export([
    'active_public_theme' => 'legacy-svg',
    'base_url' => 'https://example.test',
    'base_path' => '',
    'security_salt' => bin2hex(random_bytes(16)),
], true) . ";\n");

$evilSvg = '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"><script>document.title = "x";</script></svg>';
bms_sec_zip($tree . '/fixtures/svg-theme.zip', [
    'svg-theme/theme.json' => bms_sec_theme_manifest('svg-theme', 'assets/images/evil.svg', ['assets/images/evil.svg']),
    'svg-theme/assets/css/theme.css' => "body { color: #000; }\n",
    'svg-theme/assets/images/evil.svg' => $evilSvg,
]);
file_put_contents($tree . '/fixtures/declared-svg/theme.json', bms_sec_theme_manifest('declared-svg', 'assets/images/screenshot.svg', []));
file_put_contents($tree . '/fixtures/declared-svg/assets/css/theme.css', "body { color: #000; }\n");

// A theme installed before the SVG rule, as Microblog Stream 2.1.4 is.
mkdir($tree . '/_bonumark_stream/themes/legacy-svg', 0700, true);
mkdir($tree . '/assets/themes/legacy-svg/assets/css', 0700, true);
mkdir($tree . '/assets/themes/legacy-svg/assets/images', 0700, true);
file_put_contents($tree . '/_bonumark_stream/themes/legacy-svg/theme.json', bms_sec_theme_manifest('legacy-svg', 'assets/images/screenshot.svg', ['assets/images/screenshot.svg']));
file_put_contents($tree . '/assets/themes/legacy-svg/assets/css/theme.css', "body { color: #000; }\n");
file_put_contents($tree . '/assets/themes/legacy-svg/assets/images/screenshot.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');
// An SVG file its theme.json does not declare.
file_put_contents($tree . '/assets/themes/legacy-svg/assets/images/undeclared.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>');

bms_sec_section('H1', static function () use ($tree): void {
    $install = bms_sec_run_child($tree, 'theme-install-svg');
    bms_sec_check('H1', 'Theme ZIP containing an SVG is refused', str_contains((string)($install['zip_message'] ?? ''), 'SVG'));
    bms_sec_check('H1', 'Refused SVG theme ZIP extracts nothing', empty($install['zip_extracted_svg']));
    bms_sec_check('H1', 'Refusal names the SVG file and the allowed formats', str_contains((string)($install['zip_message'] ?? ''), 'evil.svg') && str_contains((string)($install['zip_message'] ?? ''), 'PNG'));
    bms_sec_check('H1', 'Theme manifest declaring an SVG screenshot is refused', str_contains((string)($install['manifest_message'] ?? ''), 'SVG'));
    bms_sec_check('H1', 'Refused SVG manifest installs nothing', empty($install['declared_svg_installed']));
    bms_sec_check('H1', 'SVG is not an allowed theme package file', ($install['allowed_svg'] ?? true) === false);
    bms_sec_check('H1', 'PNG remains an allowed theme package file', ($install['allowed_png'] ?? false) === true);

    $legacy = bms_sec_run_child($tree, 'theme-legacy-svg');
    bms_sec_check('H1', 'Installed theme with an SVG screenshot still parses without manifest errors', !empty($legacy['manifest_read']) && ($legacy['manifest_errors'] ?? ['x']) === []);
    bms_sec_check('H1', 'Installed theme with an SVG screenshot stays safe to activate', !empty($legacy['valid']));
    bms_sec_check('H1', 'Installed theme with an SVG screenshot stays the active theme', ($legacy['active_slug'] ?? '') === 'legacy-svg');
    bms_sec_check('H1', 'Installed theme with an SVG screenshot keeps its screenshot URL', str_contains((string)($legacy['screenshot_url'] ?? ''), 'assets/images/screenshot.svg'));
    $svgWarnings = array_filter((array)($legacy['warnings'] ?? []), static fn($warning): bool => str_contains((string)$warning, 'SVG') && str_contains((string)$warning, 'screenshot.svg'));
    bms_sec_check('H1', 'Theme Health warns about the installed SVG file', $svgWarnings !== []);
    // Work 66H: as docs/THEMING.md says, only an SVG image or screenshot the
    // theme's theme.json declares gets a warning.
    $undeclaredWarnings = array_filter((array)($legacy['warnings'] ?? []), static fn($warning): bool => str_contains((string)$warning, 'undeclared.svg'));
    bms_sec_check('H1', 'Theme Health warns about an SVG file only when theme.json declares it', $undeclaredWarnings === [] && count(array_filter((array)($legacy['warnings'] ?? []), static fn($warning): bool => str_contains((string)$warning, 'SVG'))) === 1);

    $bundled = bms_sec_run_child($tree, 'bundled-theme');
    bms_sec_check('H1', 'Midnight Ledger declares a PNG screenshot', ($bundled['screenshot'] ?? '') === 'assets/images/screenshot.png' && ($bundled['images'] ?? []) === ['assets/images/screenshot.png']);
    bms_sec_check('H1', 'Midnight Ledger passes Theme Health with no SVG warning', !empty($bundled['valid']) && !array_filter((array)($bundled['warnings'] ?? []), static fn($w): bool => str_contains((string)$w, 'SVG')));
});

// A theme's stylesheets load files of the theme and data: addresses alone.
// Each stylesheet, and what Theme Health names in it: an address, or a part
// of the sentence. null for one that is right.
$stylesheets = [
    // Files of the theme.
    "@charset \"utf-8\"; @import 'more/base.css' screen; a { background: url(../images/a.png), URL( \"../fonts/../images/b.png?v=1#x\" ), url('') }" => null,
    'a { background: url(data:image/svg+xml;utf8,<svg xmlns=%22http://www.w3.org/2000/svg%22/>); mask: url(#cut) }' => null,
    'a { background: image-set("../images/a.webp" 1x type("image/webp"), url(../images/a.png) 2x, linear-gradient(red, var(--tint)) 3x) }' => null,
    // Text that is no address.
    '/* url(https://a.example/x) @import "//a.example/y"; */ a[href^="https://a.example"]::after { content: "url(https://a.example/x)" }' => null,
    '@namespace svg url(http://www.w3.org/2000/svg); @namespace "http://www.w3.org/1999/xhtml"; .url\\( { color: red } a { background: myurl(//a.example/x) }' => null,
    // Addresses outside the theme, in each way to write them.
    'a { background: url(https://a.example/x.png) }' => 'https://a.example/x.png',
    'a { background: URL( "HTTPS://A.example/x.png" ) }' => 'HTTPS://A.example/x.png',
    "@import '//a.example/x.css' screen;" => '//a.example/x.css',
    "@IMPORT/**/url(//a.example/x.css);" => '//a.example/x.css',
    'a { background: \\75rl(https://a.example/x) }' => 'https://a.example/x',
    'a { background: u\\000072 l("\\68ttps\\3a //a.example/x") }' => 'https://a.example/x',
    "a { background: \\55\nRL('ht\\\ntp://a.example/x') }" => 'http://a.example/x',
    "@\\69mport \"h\\74\ntp://a.example/x\";" => 'http://a.example/x',
    'a { background: url(\\\\\\\\a.example/x) }' => '\\\\a.example/x',
    'a { background: url("/\\\\a.example/x") }' => '/\\a.example/x',
    'a { background: url(" \\9 ht\\a tp:a.example/x") }' => 'tp:a.example/x',
    'a { background: image-set("https://a.example/x" 1x) }' => 'https://a.example/x',
    'a { background: -WEBKIT-image-set( /* a ) */ \'//a.example/x\' 1x) }' => '//a.example/x',
    '@font-face { src: src("https://a.example/x.woff2"), local("Paper") }' => 'https://a.example/x.woff2',
    'a { --paper: url(https://a.example/x); background: var(--paper) }' => 'https://a.example/x',
    "a::after { content: 'it\\'s /*' } b { background: url(https://a.example/x) } /* ' */" => 'https://a.example/x',
    "a { content: \"left open\n; background: url(https://a.example/x) } b { content: \"\" }" => 'https://a.example/x',
    '@namespace x {} a { background: url(https://a.example/x) }' => 'https://a.example/x',
    '<!--@import "https://a.example/x.css";-->' => 'https://a.example/x.css',
    'a { background: url(a"b) } b { background: url(https://a.example/x) }' => 'https://a.example/x',
    // On the site, and outside the theme.
    'a { background: url(/media/2026/01/a.jpg) }' => '/media/2026/01/a.jpg',
    'a { background: url(../../../other/assets/images/a.png) }' => '../../../other/assets/images/a.png',
    'a { background: url(..\\\\%2e%2e/%2E./a.png) }' => '..\\%2e%2e/%2E./a.png',
    // What can't be checked.
    'a { --paper: "https://a.example/x"; background: image-set(var(--paper) 1x) }' => 'image-set(var())',
    '@import "data:text/css,a%7Bcolor:red%7D";' => 'imports a stylesheet written in a data: address',
    "\xFF\xFEa\x00 \x00{\x00}\x00" => 'is not in UTF-8',
    '@charset "shift_jis"; a { color: red }' => 'is not in UTF-8',
    '@import "../fonts/paper.txt";' => 'imports a file that is not a .css file, which can\'t be checked: ../fonts/paper.txt.',
    '@import "../fonts/paper.css.woff2?as=a.css";' => 'imports a file that is not a .css file, which can\'t be checked: ../fonts/paper.css.woff2?as=a.css.',
    '@import "Paper.CSS?v=2#x"; @import url( paper.css );' => null,
    'a { background: url(about:blank) }' => null,
    // Longer than PHP reads in one piece: refused, or read whole, and never let through.
    'a { background: url("' . str_repeat('\\20 ', 400000) . 'https://a.example/x") }' => 'can\'t be checked',
    'a { background: url(' . str_repeat('\\20 ', 400000) . 'https://a.example/x) }' => 'can\'t be checked',
    '@import' . str_repeat('/**/', 500000) . '"https://a.example/x.css";' => 'can\'t be checked',
    '@font-face { src: url(data:font/woff2;base64,' . str_repeat('QUJD', 400000) . ') }' => null,
];
file_put_contents($tree . '/fixtures/stylesheets.json', json_encode(array_map(static fn($css): string => base64_encode((string)$css), array_combine(array_keys(array_keys($stylesheets)), array_keys($stylesheets)))));

bms_sec_section('H1', static function () use ($tree, $stylesheets): void {
    $seen = bms_sec_run_child($tree, 'theme-stylesheets');
    $wrong = [];
    foreach (array_values($stylesheets) as $index => $named) {
        $errors = $seen[$index] ?? ['nothing was said'];
        if ($named === null ? $errors !== [] : count($errors) !== 1 || !str_starts_with((string)$errors[0], 'assets/css/theme.css ') || !(str_contains((string)$errors[0], $named) || ($named === 'can\'t be checked' && str_contains((string)$errors[0], 'https://a.example/x')))) {
            $wrong[] = substr((string)array_keys($stylesheets)[$index], 0, 200) . ' => ' . json_encode($errors, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        }
    }
    bms_sec_check('H1', 'Theme Health names each address outside the theme in a stylesheet, as a browser reads it, and nothing else, in ' . (count($stylesheets) - count($wrong)) . ' of ' . count($stylesheets) . ' stylesheets' . ($wrong === [] ? '' : '; not: ' . implode("\n    ", $wrong)), $wrong === []);
    bms_sec_check('H1', 'It reads those in a folder that is a link too (' . json_encode($seen['linked'] ?? null, JSON_UNESCAPED_SLASHES) . ')', count((array)($seen['linked'] ?? [])) === 1 && str_starts_with((string)$seen['linked'][0], 'assets/css/more/paper.css names an address outside the theme: https://a.example/x.'));
});

bms_sec_section('H1', static function () use ($root): void {
    $svgFiles = [];
    foreach (['_bonumark_stream/themes/default', 'assets/themes/default'] as $themeRoot) {
        if (!is_dir($root . '/' . $themeRoot)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $themeRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (strtolower($file->getExtension()) === 'svg') {
                $svgFiles[] = $file->getPathname();
            }
        }
    }
    bms_sec_check('H1', 'Midnight Ledger ships no SVG files', $svgFiles === []);
    bms_sec_check('H1', 'Midnight Ledger ships the PNG screenshot in its public folder', is_file($root . '/assets/themes/default/assets/images/screenshot.png'));

    $themePolicy = "Header always set Content-Security-Policy \"default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox\"";
    $mediaPolicy = "Header always set Content-Security-Policy \"default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox\"";
    $nosniff = 'Header always set X-Content-Type-Options "nosniff"';
    foreach (['assets/themes/.htaccess' => $themePolicy, 'media/.htaccess' => $mediaPolicy] as $rules => $policy) {
        $source = bms_sec_file($rules);
        bms_sec_check('H1', $rules . ' sets the passive-file Content-Security-Policy', str_contains($source, $policy));
        bms_sec_check('H1', $rules . ' sets X-Content-Type-Options nosniff', str_contains($source, $nosniff));
    }

    $nginx = bms_sec_file('docs/server/bonumark-stream-nginx.conf');
    $nginxThemePolicy = "add_header Content-Security-Policy \"default-src 'none'; img-src 'self' data:; style-src 'unsafe-inline'; sandbox\" always;";
    $nginxMediaPolicy = "add_header Content-Security-Policy \"default-src 'none'; img-src 'self' data:; media-src 'self'; style-src 'unsafe-inline'; sandbox\" always;";
    $themes = strpos($nginx, 'location ~ ^/assets/themes/ {');
    $media = strpos($nginx, 'location ~ ^/media/ {');
    $dotfiles = strpos($nginx, 'location ~ /\.(?!well-known(?:/|$)) {');
    $mediaPhp = strpos($nginx, 'location ~* ^/media/.*\.(?:php\d?|phtml|pht|phps|phar|cgi|pl)(?:[./]|$) {');
    $themesPhp = strpos($nginx, 'location ~* ^/assets/themes/.*\.(?:php\d?|phtml|pht|phps|phar|cgi|pl)(?:[./]|$) {');
    $php = strpos($nginx, 'location ~ \.php$ {');
    $cache = strpos($nginx, 'location ~* \.(?:css|js|mjs|jpg|jpeg|png|gif|webp|svg|ico|avif|woff|woff2)$ {');
    bms_sec_check('H1', 'Nginx example has passive-file locations for /assets/themes/ and /media/', $themes !== false && $media !== false);
    bms_sec_check('H1', 'Nginx passive-file locations send the policy and nosniff', substr_count($nginx, $nginxThemePolicy) >= 1 && substr_count($nginx, $nginxMediaPolicy) >= 2 && substr_count($nginx, 'add_header X-Content-Type-Options "nosniff" always;') >= 3);
    bms_sec_check('H1', 'Nginx passive-file locations follow the dotfile and script-name denials', $themes !== false && $media !== false && $dotfiles !== false && $mediaPhp !== false && $themesPhp !== false && $dotfiles < $themes && $mediaPhp < $themes && $mediaPhp < $media && $themesPhp < $themes && $themesPhp < $media);
    // The two denials refuse a script extension anywhere in a name, in a
    // folder's name too, and nothing else.
    foreach (['/media/2026/01/shell.php', '/media/2026/01/report.php.pdf', '/media/a.PHTML', '/media/x.phar/y.png', '/media/run.pl', '/media/run.cgi', '/assets/themes/t/style.php.css', '/assets/themes/t/a.pht', '/assets/themes/t/b.phps.css', '/assets/themes/t/c.php5'] as $uri) {
        bms_sec_check('H1', 'Nginx refuses ' . $uri, preg_match('#^/(?:media|assets/themes)/.*\.(?:php\d?|phtml|pht|phps|phar|cgi|pl)(?:[./]|$)#i', $uri) === 1);
    }
    foreach (['/media/2026/01/photo.jpg', '/media/php.png', '/media/notes.plain.txt', '/media/report-php.pdf', '/assets/themes/t/style.css', '/assets/themes/t/php.css'] as $uri) {
        bms_sec_check('H1', 'Nginx serves ' . $uri, preg_match('#^/(?:media|assets/themes)/.*\.(?:php\d?|phtml|pht|phps|phar|cgi|pl)(?:[./]|$)#i', $uri) !== 1);
    }
    bms_sec_check('H1', 'Nginx passive-file locations precede the PHP and cache locations', $themes !== false && $media !== false && $php !== false && $cache !== false && $themes < $php && $media < $php && $themes < $cache && $media < $cache);
});

// ---------------------------------------------------------------------------
// M1: Markdown placeholders cannot reach an attribute.
// ---------------------------------------------------------------------------
bms_sec_section('M1', static function (): void {
    $payloads = [
        '`" onmouseover="x` [a](/x%%CODE0%%)',
        '`" onmouseover="x` https://example.com/%%CODE0%%',
        '`" autofocus onfocus="y` ![alt](/m%%CODE0%%.png)',
        '[a](/x`" onmouseover="y`)',
        '[a](/x "t`" onclick="z`")',
        '![a`" onerror="q`](/i.png)',
        '<img src="/x`" onerror="w`.png">',
        'https://example.com/`" data-stream-composer-mount data-stream-composer-endpoint="https://evil.example/`',
        '`" data-x="1` %%RAWIMAGE0%% %%IMAGE0%% %%CODE0%%',
        '`" onmouseover="x` [`a`](/x%%CODE1%% "%%CODE0%%")',
    ];
    foreach ($payloads as $index => $payload) {
        foreach (['inline' => bms_inline_markdown($payload), 'block' => bms_markdown_to_html($payload, false)] as $mode => $html) {
            $injected = array_filter(bms_sec_html_attributes($html), static fn(array $row): bool => !bms_sec_markdown_attribute_allowed($row[1]));
            // Authored text may spell %%CODE0%% inside a URL. Substituted
            // markup, quotes, or the placeholder marker must never get there.
            $brokenUrls = array_filter(bms_sec_html_attributes($html), static fn(array $row): bool => in_array($row[1], ['href', 'src'], true) && preg_match('/["<>\x1A]/', $row[2]) === 1);
            bms_sec_check('M1', 'Payload ' . ($index + 1) . ' (' . $mode . ') produces no injected attribute', $injected === []);
            bms_sec_check('M1', 'Payload ' . ($index + 1) . ' (' . $mode . ') keeps substituted markup out of URLs', $brokenUrls === []);
        }
    }

    $literal = bms_inline_markdown('`<b>` and %%CODE0%% literal');
    bms_sec_check('M1', 'Authored text that spells an old placeholder key stays literal', str_contains($literal, '%%CODE0%%') && substr_count($literal, '<code>') === 1);
    $code = bms_inline_markdown('`a"b\'c`');
    bms_sec_check('M1', 'Code span content escapes quotes', str_contains($code, '<code>a&quot;b&#039;c</code>'));

    // Ordinary Markdown is unchanged.
    bms_sec_check('M1', 'Code inside link text still renders', bms_inline_markdown('[`code` label](/x)') === '<a href="/x"><code>code</code> label</a>');
    bms_sec_check('M1', 'Image inside a link still renders', bms_inline_markdown('[![alt](/i.png)](https://e.example)') === '<a href="https://e.example"><img src="/i.png" alt="alt" loading="lazy" decoding="async"></a>');
    bms_sec_check('M1', 'Autolinks next to code spans still render', bms_inline_markdown('Visit https://example.com/path and `x`') === 'Visit <a href="https://example.com/path">https://example.com/path</a> and <code>x</code>');
    bms_sec_check('M1', 'Emphasis still renders', bms_inline_markdown('**bold** and _em_') === '<strong>bold</strong> and <em>em</em>');
});

// ---------------------------------------------------------------------------
// M4: one outbound address guard with an explicit denylist on every fetcher.
// Every fetcher requests through outbound-request.php (Work 64B), so each one
// is driven from its own URL: an address the guard refuses is never requested.
// ---------------------------------------------------------------------------
bms_sec_section('M4', static function (): void {
    // Whether $fetcher requests a URL whose host is $address. The transport
    // stands in for cURL: it records the request, and answers none.
    $requests = static function (string $fetcher, string $address): bool {
        $host = str_contains($address, ':') && !str_starts_with($address, '[') ? '[' . $address . ']' : $address;
        $requested = false;
        $transport = static function (array $target, array $request) use (&$requested): array {
            $requested = true;
            throw new BmsOutboundRequestException('transfer');
        };
        try {
            match ($fetcher) {
                'link preview' => bms_link_preview_fetch_html('http://' . $host . '/', 262144, $transport),
                'remote media import' => bms_import_download_remote_image('http://' . $host . '/image.png', $transport),
                'ActivityPub' => bms_activitypub_http_request('https://' . $host . '/actor', [], $transport),
            };
        } catch (RuntimeException $e) {
        }
        return $requested;
    };
    $guards = [
        'shared guard' => 'bms_network_ip_is_public',
        'ActivityPub' => 'bms_activitypub_ip_is_public',
    ];
    foreach (['link preview', 'remote media import', 'ActivityPub'] as $fetcher) {
        $guards[$fetcher . ' request'] = static fn(string $address): bool => $requests($fetcher, $address);
    }
    bms_sec_check('M4', 'A shared outbound address guard exists', function_exists('bms_network_ip_is_public') && function_exists('bms_network_resolve_public_host') && function_exists('bms_outbound_request'));

    // This table is independent of the implementation's own denylist.
    $denied = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
        '::/128', '::1/128', '::/96', '::ffff:0:0:0/96', '64:ff9b:1::/48', '100::/64', '2001::/23', '2001::/32',
        '2001:2::/48', '2001:db8::/32', '3fff::/20', '5f00::/16', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
        '::/8', '400::/6', '4000::/2', '8000::/1',
    ];
    $deniedIpv4Samples = [];
    foreach ($denied as $cidr) {
        foreach (bms_sec_cidr_samples($cidr) as $sample) {
            if (str_contains($sample, '.') && !str_contains($sample, ':')) {
                $deniedIpv4Samples[] = $sample;
            }
            foreach ($guards as $name => $guard) {
                bms_sec_check('M4', $name . ' refuses ' . $sample . ' (' . $cidr . ')', $guard($sample) === false);
            }
        }
    }

    // IPv6 forms that carry an IPv4 destination are unwrapped and rechecked.
    foreach (array_values(array_unique($deniedIpv4Samples)) as $ipv4) {
        foreach (bms_sec_ipv4_wrapped_forms($ipv4) as $form => $wrapped) {
            foreach ($guards as $name => $guard) {
                bms_sec_check('M4', $name . ' refuses ' . $form . ' ' . $wrapped . ' (' . $ipv4 . ')', $guard($wrapped) === false);
            }
        }
    }

    $public = ['8.8.8.8', '1.1.1.1', '93.184.216.34', '192.31.196.1', '2606:4700:4700::1111', '2001:4860:4860::8888', '2620:0:2d0:200::7'];
    foreach (bms_sec_ipv4_wrapped_forms('8.8.8.8') as $wrapped) {
        $public[] = $wrapped;
    }
    foreach ($public as $address) {
        foreach ($guards as $name => $guard) {
            bms_sec_check('M4', $name . ' accepts public address ' . $address, $guard($address) === true);
        }
    }

    foreach (['localhost', 'printer.local', 'db.internal', 'nas.home.arpa', 'svc.localhost', 'fe80::1%eth0', '127.1', ''] as $notAddress) {
        foreach ($guards as $name => $guard) {
            if (str_ends_with($name, ' request')) {
                continue;
            }
            bms_sec_check('M4', $name . ' refuses non-address input ' . json_encode($notAddress), $guard($notAddress) === false);
        }
    }
    // As a URL's host, a local name is refused before any lookup.
    foreach (['localhost', 'printer.local', 'db.internal', 'nas.home.arpa', 'svc.localhost', '127.1'] as $localName) {
        foreach (['link preview', 'remote media import', 'ActivityPub'] as $fetcher) {
            bms_sec_check('M4', $fetcher . ' does not request host ' . $localName, !$requests($fetcher, $localName));
        }
    }

    // URL-level entry points refuse the same destinations before any request.
    foreach (['http://[::ffff:127.0.0.1]/', 'http://[::ffff:169.254.169.254]/latest/meta-data/', 'http://100.64.0.1/', 'http://[64:ff9b::7f00:1]/', 'http://198.18.0.1/', 'http://[2002:7f00:1::1]/'] as $url) {
        $refused = '';
        try {
            bms_link_preview_fetch_html($url);
        } catch (RuntimeException $e) {
            $refused = $e->getMessage();
        }
        bms_sec_check('M4', 'Link preview refuses ' . $url, $refused === 'That URL cannot be previewed safely.');
        bms_sec_check('M4', 'Remote media import refuses ' . $url, bms_import_remote_image_fetch_target($url . 'image.png') === null);
        $httpsUrl = 'https://' . substr($url, strlen('http://'));
        $refused = false;
        try {
            bms_activitypub_validate_remote_url($httpsUrl . 'actor', static fn(string $host): array => ['93.184.216.34']);
        } catch (BmsActivityPubSecurityException $e) {
            $refused = true;
        }
        bms_sec_check('M4', 'ActivityPub refuses ' . $httpsUrl, $refused);
    }
    $refused = false;
    try {
        bms_activitypub_validate_remote_url('https://remote.example/actor', static fn(string $host): array => ['93.184.216.34', '::ffff:10.0.0.1']);
    } catch (BmsActivityPubSecurityException $e) {
        $refused = true;
    }
    bms_sec_check('M4', 'ActivityPub refuses a host when any resolved address is not public', $refused);
    bms_sec_check('M4', 'ActivityPub accepts a host that resolves only to public addresses', is_array(bms_activitypub_validate_remote_url('https://remote.example/actor', static fn(string $host): array => ['93.184.216.34', '2606:4700:4700::1111'])));
    bms_sec_check('M4', 'The guard does not depend on FILTER_FLAG_GLOBAL_RANGE', !str_contains(bms_sec_file('_bonumark_stream/app/network-guard.php') . bms_sec_file('_bonumark_stream/app/outbound-request.php') . bms_sec_file('_bonumark_stream/app/activitypub-security.php'), 'FILTER_FLAG_GLOBAL_RANGE'));
    fwrite(STDOUT, 'M4 runtime: PHP ' . PHP_VERSION . ', FILTER_FLAG_GLOBAL_RANGE ' . (defined('FILTER_FLAG_GLOBAL_RANGE') ? 'defined' : 'not defined') . "\n");
});

// ---------------------------------------------------------------------------
// L2: Sendmail path from config.php only; correct pipes; safe recipients.
// ---------------------------------------------------------------------------
bms_sec_section('L2', static function (): void {
    $work = bts_temp_dir('sendmail');
    $capture = $work . '/stdin.txt';
    $argvFile = $work . '/argv.txt';
    $fake = $work . '/fake-sendmail';
    file_put_contents($fake, "#!/bin/sh\nprintf '%s\\n' \"\$@\" > " . escapeshellarg($argvFile) . "\ncat > " . escapeshellarg($capture) . "\nexit 0\n");
    chmod($fake, 0700);

    $settings = ['mail_sendmail_path' => $fake, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Fixture', 'mail_reply_to' => ''];
    $message = bms_mail_message_from_settings($settings, 'rcpt@example.test', 'Security fixture subject', "Fixture body line\n", 'plain_text');
    $sent = bms_mail_send_sendmail($settings, $message);
    $stdin = is_file($capture) ? (string)file_get_contents($capture) : '';
    bms_sec_check('L2', 'Sendmail receives the message on standard input', str_contains($stdin, 'Subject: Security fixture subject') && str_contains($stdin, 'Fixture body line'));
    bms_sec_check('L2', 'Sendmail receives -i and the recipient as separate arguments', is_file($argvFile) && trim((string)file_get_contents($argvFile)) === "-i\nrcpt@example.test");
    bms_sec_check('L2', 'Sendmail success is reported', ($sent['transport'] ?? '') === 'sendmail');

    foreach (['a/b@example.test', '-oQ/tmp/x@example.test', '-be@example.test', '|cmd@example.test'] as $badRecipient) {
        @unlink($argvFile);
        $unsafe = $message;
        $unsafe['to'] = [$badRecipient];
        $refused = false;
        try {
            bms_mail_send_sendmail($settings, $unsafe);
        } catch (RuntimeException $e) {
            $refused = true;
        }
        bms_sec_check('L2', 'Sendmail refuses recipient ' . $badRecipient . ' without starting the program', $refused && !is_file($argvFile));
    }

    $relative = false;
    try {
        bms_mail_send_sendmail(['mail_sendmail_path' => 'fake-sendmail'] + $settings, $message);
    } catch (RuntimeException $e) {
        $relative = true;
    }
    bms_sec_check('L2', 'Sendmail refuses a relative program path', $relative);

    $admin = bms_sec_file('admin/mail.php');
    bms_sec_check('L2', 'Admin Mail has no Sendmail path input', !str_contains($admin, 'name="mail_sendmail_path"'));
    bms_sec_check('L2', 'Admin Mail never saves a Sendmail path', !str_contains($admin, "bms_set_setting('mail_sendmail_path'"));
    bms_sec_check('L2', 'Mail settings take the Sendmail path from config.php', function_exists('bms_mail_sendmail_path') && (bms_mail_settings()['mail_sendmail_path'] ?? '') === bms_mail_sendmail_path());
    bms_sec_check('L2', 'Fresh installs no longer store a Sendmail path setting', !str_contains(bms_sec_file('_bonumark_stream/app/installer.php'), "'mail_sendmail_path' =>") && !str_contains(bms_sec_file('_bonumark_stream/app/database.php'), "'mail_sendmail_path' =>"));
    bms_sec_check('L2', 'config.php keeps a safe default Sendmail path', str_contains(bms_sec_file('_bonumark_stream/config.sample.php'), "'mail_sendmail_path' => '/usr/sbin/sendmail'") && (bms_default_config()['mail_sendmail_path'] ?? '') === '/usr/sbin/sendmail');
});

// ---------------------------------------------------------------------------
// L3: PHP never runs from media/; the post-upgrade step installs media/.htaccess.
// ---------------------------------------------------------------------------
bms_sec_section('L3', static function () use ($root): void {
    $rules = bms_sec_file('media/.htaccess');
    $list = '.php .php3 .php4 .php5 .php6 .php7 .php8 .phtml .pht .phps .phar .cgi .pl';
    foreach (['media/.htaccess' => 'media.htaccess', 'assets/themes/.htaccess' => 'theme-assets.htaccess'] as $file => $copy) {
        $source = bms_sec_file($file);
        bms_sec_check('L3', $file . ' denies a script extension anywhere in a name', str_contains($source, '<FilesMatch "(?i)\.(php\d?|phtml|pht|phps|phar|cgi|pl)(\.|$)">') && str_contains($source, 'Require all denied') && str_contains($source, 'Deny from all'));
        bms_sec_check('L3', $file . ' removes every handler and type of a script extension', str_contains($source, "RemoveHandler {$list}\n") && str_contains($source, "RemoveType {$list}\n") && str_contains($source, '<IfModule mod_mime.c>'));
        bms_sec_check('L3', $file . ' turns the PHP engine off where mod_php allows it', substr_count($source, 'php_flag engine off') === 2 && str_contains($source, '<IfModule mod_php.c>') && str_contains($source, '<IfModule mod_php7.c>'));
        bms_sec_check('L3', 'The managed copy of ' . $file . ' is byte-identical to it', $source !== '' && bms_sec_file('_bonumark_stream/app/server-rules/' . $copy) === $source);
        if (preg_match('/<FilesMatch "([^"]+)">/', $source, $match) !== 1) {
            bms_sec_check('L3', $file . ' declares a FilesMatch pattern', false);
            continue;
        }
        $pattern = '#' . $match[1] . '#';
        $denied = ['shell.php', 'shell.PHP', 'shell.php5', 'shell.php8', 'shell.phtml', 'shell.phar', 'x.php.css', 'y.phtml.css', 'logo.php.png', 'report.php.pdf', 'a.pht', 'b.phps', 'c.cgi', 'd.pl', 'e.PL.txt'];
        $allowed = ['photo.jpg', 'clip.mp4', 'notes.txt', 'paper.pdf', 'php.png', 'notes.plain.txt', 'report-php.pdf', 'style.css'];
        bms_sec_check('L3', $file . ' pattern denies ' . implode(', ', $denied), array_filter($denied, static fn(string $name): bool => preg_match($pattern, $name) !== 1) === []);
        bms_sec_check('L3', $file . ' pattern allows ' . implode(', ', $allowed), array_filter($allowed, static fn(string $name): bool => preg_match($pattern, $name) === 1) === []);
        // Every name the installer and import refuse is refused here too.
        $names = array_map(static fn(string $extension): string => 'name.' . $extension . '.css', bms_script_file_extensions());
        bms_sec_check('L3', $file . ' pattern denies every name the theme installer and import refuse', array_filter($names, static fn(string $name): bool => !bms_path_has_script_extension($name) || preg_match($pattern, $name) !== 1) === []);
    }
    bms_sec_check('L3', 'media/.htaccess is package-managed', bms_package_managed_software_path('media/.htaccess'));
    bms_sec_check('L3', 'Other media files stay owner data', !bms_package_managed_software_path('media/photo.jpg') && !bms_package_managed_software_path('media/.gitkeep'));

    $package = bts_temp_dir('package');
    mkdir($package . '/_bonumark_stream', 0700, true);
    file_put_contents($package . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => '99.0.0', 'files' => [
        ['path' => 'index.php', 'sha256' => str_repeat('a', 64)],
        ['path' => 'media/.gitkeep', 'sha256' => str_repeat('b', 64)],
        ['path' => 'media/.htaccess', 'sha256' => str_repeat('c', 64)],
    ]]));
    $items = bms_upgrade_software_items($package);
    bms_sec_check('L3', 'The upgrade file copy never writes inside media/', $items !== [] && !array_filter($items, static fn(string $item): bool => $item === 'media' || str_starts_with($item, 'media/')));
    bms_sec_check('L3', 'The upgrade file copy still installs other package files', in_array('index.php', $items, true));

    // The post-upgrade step installs media/.htaccess, so the media folder
    // never decides whether software upgrades are available.
    $mediaOnly = bms_automatic_upgrade_capability(['media/.htaccess']);
    bms_sec_check('L3', 'Upgrade write access never depends on media/.htaccess', (int)($mediaOnly['checked'] ?? -1) === 0 && !empty($mediaOnly['available']));
    $withSoftware = bms_automatic_upgrade_capability(['index.php', 'media/.htaccess']);
    bms_sec_check('L3', 'Upgrade write access still checks the other package files', (int)($withSoftware['checked'] ?? -1) === 1);

    // Upgraders before media/.htaccess existed skip media/ entirely, so the
    // release carries a managed copy where every upgrader installs it.
    $source = '_bonumark_stream/app/server-rules/media.htaccess';
    bms_sec_check('L3', 'The release carries a managed copy of media/.htaccess under _bonumark_stream/app/', is_file($root . '/' . $source) && bms_package_managed_software_path($source));

    // The copies earlier releases shipped, which an upgrade replaces.
    foreach (['media/.htaccess' => 'media-v0.8.7.htaccess', 'assets/themes/.htaccess' => 'theme-assets-v0.8.7.htaccess'] as $file => $fixture) {
        $earlier = hash_file('sha256', __DIR__ . '/fixtures/server-rules/' . $fixture);
        bms_sec_check('L3', 'The v0.8.7 copy of ' . $file . ' is listed as an earlier release\'s copy', in_array($earlier, bms_server_rules_earlier_copies($file), true));
    }
});

// ---------------------------------------------------------------------------
// Upgrade finish: the upgraded code installs or repairs media/.htaccess and
// removes CLAUDE.md and .gitattributes from the site root. Uploads are never
// changed.
// ---------------------------------------------------------------------------

/** A disposable installed site for the upgrade finish step. */
function bms_sec_finish_site(string $label, array $manifestExtra = []): string
{
    global $root;
    $site = bts_temp_dir('finish-' . $label);
    mkdir($site . '/_bonumark_stream/app', 0700, true);
    bts_copy_tree($root . '/_bonumark_stream/app', $site . '/_bonumark_stream/app');
    copy($root . '/_bonumark_stream/VERSION', $site . '/_bonumark_stream/VERSION');
    foreach (['_bonumark_stream/backups/upgrades', 'media/2026/11', 'media/_generated/2026/11', 'docs', '.github/workflows', 'assets/themes/custom'] as $directory) {
        mkdir($site . '/' . $directory, 0755, true);
    }
    file_put_contents($site . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export(['base_url' => 'https://example.test', 'base_path' => ''], true) . ";\n");
    // The installed release lists media/.htaccess and never the repository files.
    $files = [['path' => 'index.php', 'sha256' => str_repeat('a', 64)], ['path' => 'media/.htaccess', 'sha256' => hash_file('sha256', $root . '/media/.htaccess')]];
    foreach ($manifestExtra as $path => $sha256) {
        $files[] = ['path' => $path, 'sha256' => $sha256];
    }
    file_put_contents($site . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => '99.0.0', 'files' => $files]));
    // Uploaded media, including names an owner could upload or a tool could leave.
    $uploads = [
        'media/2026/11/photo.jpg' => random_bytes(4096),
        'media/2026/11/clip.mp4' => random_bytes(2048),
        'media/_generated/2026/11/photo-480w.jpg' => random_bytes(1024),
        'media/.gitkeep' => '',
        'media/CLAUDE.md' => "# Uploaded notes\n",
        'media/.gitattributes' => "* text=auto\n",
        'media/.htaccess.bak' => "# Owner's own copy\n",
    ];
    foreach ($uploads as $relative => $bytes) {
        file_put_contents($site . '/' . $relative, $bytes);
        touch($site . '/' . $relative, 1700000000);
    }
    // Repository files a fresh v0.8.4 or v0.8.5 install left in the site root,
    // and look-alikes that must stay.
    $keep = [
        'docs/CLAUDE.md' => "# Docs\n", '_bonumark_stream/CLAUDE.md' => "# Private\n", 'assets/themes/custom/CLAUDE.md' => "# Theme\n",
        'CLAUDE.md.bak' => "# Backup\n", 'claude.md' => "# Lowercase\n", '.github/workflows/compatibility.yml' => "name: CI\n", 'README.md' => "# Readme\n",
    ];
    foreach (['CLAUDE.md' => "# Contributor notes\n", '.gitattributes' => "/CLAUDE.md export-ignore\n"] + $keep as $relative => $bytes) {
        file_put_contents($site . '/' . $relative, $bytes);
    }
    return $site;
}

/** SHA-256 and modification time of every file under media/ except .htaccess. */
function bms_sec_media_snapshot(string $site): array
{
    $snapshot = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($site . '/media', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($site) + 1);
        if ($relative !== 'media/.htaccess') {
            clearstatcache(true, $item->getPathname());
            $snapshot[$relative] = hash_file('sha256', $item->getPathname()) . ' ' . filemtime($item->getPathname());
        }
    }
    ksort($snapshot);
    return $snapshot;
}

/** The repository files that must stay, with their bytes. */
function bms_sec_finish_kept(): array
{
    return ['docs/CLAUDE.md', '_bonumark_stream/CLAUDE.md', 'assets/themes/custom/CLAUDE.md', 'CLAUDE.md.bak', 'claude.md', '.github/workflows/compatibility.yml', 'README.md'];
}

bms_sec_section('Upgrade finish', static function () use ($root): void {
    $expected = (string)file_get_contents($root . '/media/.htaccess');
    $running = function_exists('posix_geteuid') ? posix_geteuid() : -1;

    // An older upgrader left no media/.htaccess.
    $site = bms_sec_finish_site('missing');
    $before = bms_sec_media_snapshot($site);
    $report = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'Missing media/.htaccess is installed', ($report['result']['media_rules']['status'] ?? '') === 'installed' && ($report['state_after'] ?? '') === 'current');
    bms_sec_check('Upgrade finish', 'The installed media/.htaccess is the release copy, byte for byte', (string)@file_get_contents($site . '/media/.htaccess') === $expected);
    bms_sec_check('Upgrade finish', 'Every uploaded media file is byte-identical and keeps its modification time', bms_sec_media_snapshot($site) === $before);
    bms_sec_check('Upgrade finish', 'No other file appears in media/', array_keys(bms_sec_media_snapshot($site)) === array_keys($before) && glob($site . '/media/.htaccess.*.tmp') === []);
    bms_sec_check('Upgrade finish', 'Root CLAUDE.md and .gitattributes are removed', !file_exists($site . '/CLAUDE.md') && !file_exists($site . '/.gitattributes') && ($report['result']['repository_only']['removed'] ?? []) === ['CLAUDE.md', '.gitattributes']);
    $backup = (string)($report['result']['repository_only']['backup'] ?? '');
    bms_sec_check('Upgrade finish', 'Removed files are kept in a private upgrade backup', $backup !== '' && str_starts_with($backup, realpath($site . '/_bonumark_stream/backups/upgrades') . '/') && (string)@file_get_contents($backup . '/_removed-software/CLAUDE.md') === "# Contributor notes\n" && is_file($backup . '/_removed-software/.gitattributes'));
    $kept = true;
    foreach (bms_sec_finish_kept() as $relative) {
        $kept = $kept && is_file($site . '/' . $relative);
    }
    bms_sec_check('Upgrade finish', 'Look-alike paths stay: nested and differently named CLAUDE.md, .github/, README.md', $kept && is_file($site . '/media/CLAUDE.md') && is_file($site . '/media/.gitattributes'));
    $messages = implode(' | ', array_map(static fn(array $notice): string => $notice['type'] . ': ' . $notice['message'], (array)($report['notices'] ?? [])));
    bms_sec_check('Upgrade finish', 'The owner is told what was installed and removed', str_contains($messages, 'success: Installed media/.htaccess from this release.') && str_contains($messages, 'info: Removed CLAUDE.md and .gitattributes from the site root.'));

    // A second run changes nothing.
    $backups = glob($site . '/_bonumark_stream/backups/upgrades/*') ?: [];
    $again = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'A second run finds media/.htaccess current and removes nothing', ($again['result']['media_rules']['status'] ?? '') === 'current' && ($again['result']['repository_only']['removed'] ?? null) === [] && ($again['notices'] ?? null) === []);
    bms_sec_check('Upgrade finish', 'A second run creates no backup folder', (glob($site . '/_bonumark_stream/backups/upgrades/*') ?: []) === $backups);

    // A copy an earlier release shipped is replaced with this release's,
    // with Windows line endings too.
    $expectedTheme = (string)file_get_contents($root . '/assets/themes/.htaccess');
    $earlierMedia = (string)file_get_contents(__DIR__ . '/fixtures/server-rules/media-v0.8.7.htaccess');
    $earlierTheme = (string)file_get_contents(__DIR__ . '/fixtures/server-rules/theme-assets-v0.8.7.htaccess');
    file_put_contents($site . '/media/.htaccess', $earlierMedia);
    file_put_contents($site . '/assets/themes/.htaccess', str_replace("\n", "\r\n", $earlierTheme));
    $before = bms_sec_media_snapshot($site);
    $updated = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'An earlier release\'s media/.htaccess is updated to this release\'s copy', ($updated['result']['media_rules']['status'] ?? '') === 'updated' && (string)file_get_contents($site . '/media/.htaccess') === $expected);
    bms_sec_check('Upgrade finish', 'An earlier release\'s assets/themes/.htaccess with Windows line endings is updated too', ($updated['result']['theme_rules']['status'] ?? '') === 'updated' && (string)file_get_contents($site . '/assets/themes/.htaccess') === $expectedTheme);
    $messages = implode(' | ', array_map(static fn(array $notice): string => $notice['type'] . ': ' . $notice['message'], (array)($updated['notices'] ?? [])));
    bms_sec_check('Upgrade finish', 'The owner is told both files were updated', str_contains($messages, 'success: Updated media/.htaccess to this release\'s copy.') && str_contains($messages, 'success: Updated assets/themes/.htaccess to this release\'s copy.'));
    bms_sec_check('Upgrade finish', 'Updating leaves uploaded media byte-identical', bms_sec_media_snapshot($site) === $before);

    // A copy the owner edited is left as it is, and reported.
    file_put_contents($site . '/media/.htaccess', $expected . "# Owner change\n");
    file_put_contents($site . '/assets/themes/.htaccess', $earlierTheme . "# Owner change\n");
    $backups = glob($site . '/_bonumark_stream/backups/upgrades/*') ?: [];
    $edited = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'An edited media/.htaccess is left as it is', ($edited['result']['media_rules']['status'] ?? '') === 'edited' && (string)file_get_contents($site . '/media/.htaccess') === $expected . "# Owner change\n");
    bms_sec_check('Upgrade finish', 'An edited assets/themes/.htaccess is left as it is', ($edited['result']['theme_rules']['status'] ?? '') === 'edited' && (string)file_get_contents($site . '/assets/themes/.htaccess') === $earlierTheme . "# Owner change\n");
    $messages = implode(' | ', array_map(static fn(array $notice): string => $notice['type'] . ': ' . $notice['message'], (array)($edited['notices'] ?? [])));
    bms_sec_check('Upgrade finish', 'The owner is told each edited file was kept and where this release\'s copy is', str_contains($messages, 'warning: media/.htaccess was edited on this site, so the upgrade kept it.') && str_contains($messages, '_bonumark_stream/app/server-rules/media.htaccess')
        && str_contains($messages, 'warning: assets/themes/.htaccess was edited on this site, so the upgrade kept it.') && str_contains($messages, '_bonumark_stream/app/server-rules/theme-assets.htaccess'));
    bms_sec_check('Upgrade finish', 'Leaving them makes no backup', (glob($site . '/_bonumark_stream/backups/upgrades/*') ?: []) === $backups);

    // Every upgrade copies the package's assets/themes/.htaccess over the
    // site's. The copy the owner had edited, in the upgrade's own backup, is
    // put back; an earlier release's copy there is not.
    $upgradeBackup = $site . '/_bonumark_stream/backups/upgrades/20990101-000000';
    mkdir($upgradeBackup . '/assets/themes', 0755, true);
    file_put_contents($site . '/backup-root.txt', $upgradeBackup);
    file_put_contents($site . '/media/.htaccess', $expected);
    file_put_contents($upgradeBackup . '/assets/themes/.htaccess', $earlierTheme);
    file_put_contents($site . '/assets/themes/.htaccess', $expectedTheme);
    $copied = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'An earlier release\'s assets/themes/.htaccess the upgrade replaced stays replaced', ($copied['result']['theme_rules']['status'] ?? '') === 'current' && (string)file_get_contents($site . '/assets/themes/.htaccess') === $expectedTheme);
    file_put_contents($upgradeBackup . '/assets/themes/.htaccess', $earlierTheme . "# Owner change\n");
    $copied = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'The edited assets/themes/.htaccess the upgrade replaced is put back from its backup', ($copied['result']['theme_rules']['status'] ?? '') === 'edited' && (string)file_get_contents($site . '/assets/themes/.htaccess') === $earlierTheme . "# Owner change\n");
    $again = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'Finishing again changes nothing', ($again['result']['theme_rules']['status'] ?? '') === 'edited' && (string)file_get_contents($site . '/assets/themes/.htaccess') === $earlierTheme . "# Owner change\n");

    // The finish step of v0.8.7's owner-run helper replaced a media/.htaccess
    // that was not its release's copy, and kept the copy in the upgrade's
    // backup. The copy the owner had edited is put back; an earlier
    // release's copy there is not.
    mkdir($upgradeBackup . '/media', 0755, true);
    file_put_contents($upgradeBackup . '/media/.htaccess', $earlierMedia);
    $before = bms_sec_media_snapshot($site);
    $copied = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'An earlier release\'s media/.htaccess that v0.8.7\'s finish step replaced stays replaced', ($copied['result']['media_rules']['status'] ?? '') === 'current' && (string)file_get_contents($site . '/media/.htaccess') === $expected);
    file_put_contents($upgradeBackup . '/media/.htaccess', $expected . "# Owner change\n");
    $copied = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'The edited media/.htaccess that v0.8.7\'s finish step replaced is put back from the upgrade backup', ($copied['result']['media_rules']['status'] ?? '') === 'edited' && (string)file_get_contents($site . '/media/.htaccess') === $expected . "# Owner change\n");
    bms_sec_check('Upgrade finish', 'Putting it back leaves uploaded media byte-identical, and no other file appears in media/', bms_sec_media_snapshot($site) === $before && glob($site . '/media/.htaccess.*.tmp') === []);
    file_put_contents($site . '/media/.htaccess', $expected);
    unlink($upgradeBackup . '/media/.htaccess');
    rmdir($upgradeBackup . '/media');

    // A backup path outside the private backups folder is never read.
    file_put_contents($site . '/assets/themes/.htaccess', $expectedTheme);
    mkdir($site . '/media/assets/themes', 0755, true);
    file_put_contents($site . '/media/assets/themes/.htaccess', "# Not a backup\n");
    file_put_contents($site . '/backup-root.txt', $site . '/media');
    $outside = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'A backup path outside the private backups folder is not used', ($outside['result']['theme_rules']['status'] ?? '') === 'current' && (string)file_get_contents($site . '/assets/themes/.htaccess') === $expectedTheme);
    unlink($site . '/media/assets/themes/.htaccess');
    rmdir($site . '/media/assets/themes');
    rmdir($site . '/media/assets');
    unlink($site . '/backup-root.txt');

    // Only regular files at the exact paths, only when the release no longer
    // lists them, and never in a Git checkout.
    $site = bms_sec_finish_site('kept', ['CLAUDE.md' => hash('sha256', "# Contributor notes\n")]);
    unlink($site . '/.gitattributes');
    mkdir($site . '/.gitattributes', 0755);
    $report = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'A CLAUDE.md the installed release still lists stays', is_file($site . '/CLAUDE.md'));
    bms_sec_check('Upgrade finish', 'A directory named .gitattributes stays', is_dir($site . '/.gitattributes') && ($report['result']['repository_only']['removed'] ?? null) === []);
    $site = bms_sec_finish_site('symlink');
    unlink($site . '/CLAUDE.md');
    symlink($site . '/README.md', $site . '/CLAUDE.md');
    mkdir($site . '/.git', 0755);
    $report = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'A Git checkout keeps its repository files', is_link($site . '/CLAUDE.md') && is_file($site . '/.gitattributes') && ($report['result']['repository_only']['removed'] ?? null) === []);
    rmdir($site . '/.git');
    $report = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'A symbolic link named CLAUDE.md is never followed or removed', is_link($site . '/CLAUDE.md') && (string)file_get_contents($site . '/README.md') === "# Readme\n" && ($report['result']['repository_only']['removed'] ?? null) === ['.gitattributes']);

    // A managed copy that does not match the release manifest is not installed.
    $site = bms_sec_finish_site('mismatch');
    file_put_contents($site . '/_bonumark_stream/app/server-rules/media.htaccess', "# Not the release copy\n");
    $report = bms_sec_run_child($site, 'finish-site-files');
    bms_sec_check('Upgrade finish', 'A managed copy that differs from the release manifest is not installed', ($report['result']['media_rules']['status'] ?? '') === 'unavailable' && !file_exists($site . '/media/.htaccess'));
    bms_sec_check('Upgrade finish', 'The owner is told to copy media/.htaccess from the ZIP', str_contains((string)json_encode($report['notices'] ?? [], JSON_UNESCAPED_SLASHES), 'Copy media/.htaccess from the release ZIP'));

    // A media folder the upgrading account cannot write is reported, not changed.
    if ($running === 0) {
        fwrite(STDOUT, "NOTE [Upgrade finish] Running as root, which can write any folder; the unwritable media folder check runs only as another user.\n");
        return;
    }
    $site = bms_sec_finish_site('unwritable');
    $before = bms_sec_media_snapshot($site);
    chmod($site . '/media', 0555);
    $report = bms_sec_run_child($site, 'finish-site-files');
    chmod($site . '/media', 0755);
    bms_sec_check('Upgrade finish', 'An unwritable media folder is reported', ($report['result']['media_rules']['status'] ?? '') === 'not_writable' && !file_exists($site . '/media/.htaccess'));
    bms_sec_check('Upgrade finish', 'The report says the folder is not writable and how to finish by hand', str_contains((string)json_encode($report['notices'] ?? [], JSON_UNESCAPED_SLASHES), 'cannot write to the media folder. Uploaded media was not changed. Copy media/.htaccess from the release ZIP'));
    bms_sec_check('Upgrade finish', 'An unwritable media folder leaves uploads byte-identical', bms_sec_media_snapshot($site) === $before);
    bms_sec_check('Upgrade finish', 'Repository files are still removed when media/ is unwritable', !file_exists($site . '/CLAUDE.md') && !file_exists($site . '/.gitattributes'));
});

// ---------------------------------------------------------------------------
// System Check: the private-folder probe requests the site's own folder, the
// Public URL mode probe does not repeat a subfolder, and media/.htaccess is
// reported.
// ---------------------------------------------------------------------------
bms_sec_section('System Check', static function () use ($root): void {
    $fixtures = bts_temp_dir('system-check');
    $version = trim((string)file_get_contents($root . '/_bonumark_stream/VERSION'));
    $rules = (string)file_get_contents($root . '/media/.htaccess');

    // The probed web server: records each request and answers only the
    // installed folder's private VERSION file and its status route.
    file_put_contents($fixtures . '/probed.php', '<?php
$uri = (string)$_SERVER["REQUEST_URI"];
file_put_contents(' . var_export($fixtures . '/requests.log', true) . ', $uri . "\n", FILE_APPEND | LOCK_EX);
$mode = json_decode((string)file_get_contents(' . var_export($fixtures . '/mode.json', true) . '), true);
if ($uri === $mode["folder"] . "/_bonumark_stream/VERSION") {
    if ($mode["private"] === "exposed") { header("Content-Type: text/plain"); echo ' . var_export($version . "\n", true) . '; } else { http_response_code(403); }
    return true;
}
if ($uri === $mode["folder"] . "/api/v1/status") { header("Content-Type: application/json"); echo "{\"ok\":true,\"api\":\"bonumark-stream\",\"authenticated\":false}"; return true; }
http_response_code(404);
return true;
');
    file_put_contents($fixtures . '/mode.json', '{"folder":"","private":"protected"}');
    $probed = bts_serve([$fixtures . '/probed.php'], $fixtures . '/probed.log', ['opcache.enable=0']);

    // Two installed sites, at the web root and in /blog, each answering
    // System Check and the installer's probe as a real web request.
    $harness = '<?php
require __DIR__ . "/../_bonumark_stream/app/functions.php";
$_SERVER["SERVER_SOFTWARE"] = (string)($_GET["software"] ?? "Apache/2.4");
$rows = [];
foreach (bms_security_status() as $row) { $rows[(string)$row["label"]] = ["status" => (string)$row["status"], "message" => (string)$row["message"]]; }
header("Content-Type: application/json");
echo json_encode(["rows" => $rows]);
';
    $installer = '<?php
require __DIR__ . "/_bonumark_stream/app/functions.php";
header("Content-Type: application/json");
echo json_encode(["installer_base_url" => bms_install_base_url_from_request(), "request_site_url" => function_exists("bms_request_site_url") ? bms_request_site_url() : "", "probe" => bms_probe_private_folder_exposure()]);
';
    foreach (['' => $fixtures . '/www', '/blog' => $fixtures . '/www/blog'] as $folder => $site) {
        mkdir($site . '/_bonumark_stream/app', 0700, true);
        bts_copy_tree($root . '/_bonumark_stream/app', $site . '/_bonumark_stream/app');
        copy($root . '/_bonumark_stream/VERSION', $site . '/_bonumark_stream/VERSION');
        mkdir($site . '/admin', 0755, true);
        mkdir($site . '/media', 0755, true);
        file_put_contents($site . '/admin/system-check.php', $harness);
        file_put_contents($site . '/install.php', $installer);
        file_put_contents($site . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => $version, 'files' => [['path' => 'media/.htaccess', 'sha256' => hash('sha256', $rules)]]]));
        file_put_contents($site . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export(['base_url' => 'http://' . $probed . $folder, 'base_path' => $folder], true) . ";\n");
    }
    $sites = bts_serve(['-t', $fixtures . '/www'], $fixtures . '/sites.log', ['opcache.enable=0']);

    // Request a site script with the probed server as the Host, as a
    // browser on that host would, and record what the probes requested.
    $request = static function (string $folder, string $private, string $path) use ($fixtures, $sites, $probed): array {
        file_put_contents($fixtures . '/mode.json', (string)json_encode(['folder' => $folder, 'private' => $private]));
        file_put_contents($fixtures . '/requests.log', '');
        $body = @file_get_contents('http://' . $sites . $folder . $path, false, stream_context_create(['http' => ['header' => "Host: " . $probed . "\r\nConnection: close", 'timeout' => 30, 'ignore_errors' => true]]));
        $report = json_decode((string)$body, true);
        if (!is_array($report)) {
            bms_sec_check('System Check', 'The site answers ' . $folder . $path . ' (' . substr(trim(strip_tags((string)$body)), 0, 200) . ')', false);
            $report = [];
        }
        $report['requests'] = array_values(array_filter(explode("\n", (string)file_get_contents($fixtures . '/requests.log'))));
        return $report;
    };

    foreach (['' => 'a root install', '/blog' => 'a /blog install'] as $folder => $install) {
        $exposed = $request($folder, 'exposed', '/admin/system-check.php');
        bms_sec_check('System Check', 'Private folder probe requests ' . $folder . '/_bonumark_stream/VERSION in ' . $install, in_array($folder . '/_bonumark_stream/VERSION', $exposed['requests'] ?? [], true) && !in_array($folder . '/admin/_bonumark_stream/VERSION', $exposed['requests'] ?? [], true));
        bms_sec_check('System Check', 'A readable private folder fails System Check in ' . $install, ($exposed['rows']['Private folder exposure']['status'] ?? '') === 'fail');
        bms_sec_check('System Check', 'Public URL mode requests ' . $folder . '/api/v1/status in ' . $install, in_array($folder . '/api/v1/status', $exposed['requests'] ?? [], true) && ($folder === '' || !in_array($folder . $folder . '/api/v1/status', $exposed['requests'] ?? [], true)));
        bms_sec_check('System Check', 'Public URL mode passes when the route answers in ' . $install, ($exposed['rows']['Public URL mode']['status'] ?? '') === 'pass');
        $protected = $request($folder, 'protected', '/admin/system-check.php');
        bms_sec_check('System Check', 'A protected private folder passes System Check in ' . $install, ($protected['rows']['Private folder exposure']['status'] ?? '') === 'pass' && str_contains((string)($protected['rows']['Private folder exposure']['message'] ?? ''), 'HTTP 403'));
        $setup = $request($folder, 'exposed', '/install.php');
        bms_sec_check('System Check', 'Admin and the installer probe the same private URL in ' . $install, ($setup['installer_base_url'] ?? '') === 'http://' . $probed . $folder && ($setup['request_site_url'] ?? '') === 'http://' . $probed . $folder && ($setup['requests'] ?? []) === [$folder . '/_bonumark_stream/VERSION'] && ($setup['probe']['status'] ?? '') === 'exposed');
    }

    // Work 66D: Bonumark Stream requires mbstring. System Check reports it,
    // and the installer refuses to install without it. A PHP started without
    // its ini files lacks mbstring where mbstring is a shared extension.
    $row = $request('', 'protected', '/admin/system-check.php')['rows']['PHP mbstring'] ?? [];
    bms_sec_check('System Check', 'System Check passes its PHP mbstring row on a PHP with mbstring: ' . json_encode($row), ($row['status'] ?? '') === 'pass' && ($row['message'] ?? '') === 'mbstring is available.');
    bms_sec_check('System Check', 'The installer finds no required extension missing on a PHP with them', bms_missing_extensions_error() === '');
    bms_sec_check('System Check', 'The installer\'s database step refuses with bms_missing_extensions_error(), and its server check lists mbstring', str_contains((string)file_get_contents($root . '/_bonumark_stream/app/installer.php'), '$extensionError = bms_missing_extensions_error();') && str_contains((string)file_get_contents($root . '/_bonumark_stream/app/installer.php'), '<li>PHP mbstring: '));
    $bare = bts_capture([PHP_BINARY, '-n', '-r', '
        require $argv[1] . "/_bonumark_stream/app/functions.php";
        require_once $argv[1] . "/_bonumark_stream/app/database.php";
        $row = [];
        foreach (bms_security_status() as $item) {
            if ($item["label"] === "PHP mbstring") { $row = $item; }
        }
        echo json_encode(["mbstring" => extension_loaded("mbstring"), "row" => $row, "installer" => bms_missing_extensions_error()]);', $root]);
    $bare = json_decode((string)$bare['stdout'], true);
    if (is_array($bare) && ($bare['mbstring'] ?? true) === false) {
        bms_sec_check('System Check', 'Without mbstring, System Check fails its PHP mbstring row: ' . json_encode($bare['row'] ?? null), ($bare['row']['status'] ?? '') === 'fail' && str_contains((string)($bare['row']['message'] ?? ''), 'Bonumark Stream requires it'));
        bms_sec_check('System Check', 'Without mbstring, the installer refuses: ' . json_encode($bare['installer'] ?? null), str_contains((string)($bare['installer'] ?? ''), 'The PHP mbstring extension is not enabled on this server.'));
    } else {
        bts_skip('[System Check] Without mbstring, System Check and the installer refuse', is_array($bare) ? 'mbstring is built into this PHP' : 'PHP without its ini files did not answer');
    }

    // media/.htaccess and assets/themes/.htaccess compared with the release copy.
    $themeRules = (string)file_get_contents($root . '/assets/themes/.htaccess');
    $earlier = [
        'media/.htaccess' => (string)file_get_contents(__DIR__ . '/fixtures/server-rules/media-v0.8.7.htaccess'),
        'assets/themes/.htaccess' => (string)file_get_contents(__DIR__ . '/fixtures/server-rules/theme-assets-v0.8.7.htaccess'),
    ];
    foreach (['media/.htaccess' => ['Media folder rules', $rules], 'assets/themes/.htaccess' => ['Theme folder rules', $themeRules]] as $file => [$label, $current]) {
        $states = [
            'missing' => [null, 'Apache/2.4', 'fail', $file . ' is missing.'],
            'earlier' => [$earlier[$file], 'Apache/2.4', 'fail', $file . ' is not this release\'s copy. It was not edited on this site, so finishing an upgrade replaces it.'],
            'edited' => [$current . "# Changed\n", 'Apache/2.4', 'fail', $file . ' was edited on this site, so upgrades keep it.'],
            'current' => [$current, 'Apache/2.4', 'pass', $file . ' matches this release.'],
            'missing on Nginx' => [null, 'nginx/1.24', 'warn', $file . ' is missing. Nginx does not read it'],
            'edited on Nginx' => [$current . "# Changed\n", 'nginx/1.24', 'warn', $file . ' was edited on this site, so upgrades keep it. Nginx does not read it'],
        ];
        @mkdir(dirname($fixtures . '/www/' . $file), 0755, true);
        foreach ($states as $state => [$bytes, $software, $status, $message]) {
            @unlink($fixtures . '/www/' . $file);
            if ($bytes !== null) {
                file_put_contents($fixtures . '/www/' . $file, $bytes);
            }
            $row = $request('', 'protected', '/admin/system-check.php?software=' . rawurlencode($software))['rows'][$label] ?? [];
            bms_sec_check('System Check', $label . ' reports ' . $state . ' ' . $file . ' as ' . $status, ($row['status'] ?? '') === $status && str_starts_with((string)($row['message'] ?? ''), $message));
        }
        file_put_contents($fixtures . '/www/' . $file, $current . "# Changed\n");
        $row = $request('', 'protected', '/admin/system-check.php?software=Apache%2F2.4')['rows'][$label] ?? [];
        bms_sec_check('System Check', $label . ' tells the owner where this release\'s copy of an edited ' . $file . ' is', str_contains((string)($row['message'] ?? ''), 'Compare it with _bonumark_stream/app/server-rules/' . ($file === 'media/.htaccess' ? 'media.htaccess' : 'theme-assets.htaccess')));
        file_put_contents($fixtures . '/www/' . $file, $current);
    }
});

// ---------------------------------------------------------------------------
// #54, #55: minimal API status; dot-directories denied except .well-known.
// ---------------------------------------------------------------------------
bms_sec_section('#54', static function (): void {
    $payload = bms_api_status_payload(null);
    bms_sec_check('#54', 'Unauthenticated status returns only ok, api, and authenticated', array_keys($payload) === ['ok', 'api', 'authenticated']);
    bms_sec_check('#54', 'Unauthenticated status keeps the System Check probe marker', ($payload['ok'] ?? false) === true && ($payload['api'] ?? '') === 'bonumark-stream' && bms_public_url_probe_response(200, (string)json_encode($payload))['status'] === 'pass');
    bms_sec_check('#54', 'Unauthenticated status omits the version', !array_key_exists('version', $payload) && !str_contains((string)json_encode($payload), bms_version()));
    $authenticated = bms_api_status_payload(['id' => 7, 'token_name' => 'Fixture', 'scopes_json' => '["status:read"]', 'expires_at' => '']);
    bms_sec_check('#54', 'Authenticated status still reports the version and API settings', ($authenticated['version'] ?? '') === bms_version() && array_key_exists('remote_posting_enabled', $authenticated) && ($authenticated['authenticated'] ?? false) === true);

    // This tree: a repository tree or an extracted release package.
    global $root;
    $boundary = bms_sec_repository_only_boundary($root);
    bms_sec_check('#54', 'This tree is checked as a ' . (is_file($root . '/.gitattributes') ? 'repository tree' : 'release package'), $boundary !== []);
    foreach ($boundary as $label => $passed) {
        bms_sec_check('#54', $label, $passed);
    }

    // The same check on disposable trees, so both branches stay tested
    // whichever kind of tree this run is in.
    $fixtures = bts_temp_dir('repository-only');
    $tree = static function (string $name, array $files) use ($fixtures): string {
        $path = $fixtures . '/' . $name;
        foreach ($files as $relative => $bytes) {
            if (!is_dir(dirname($path . '/' . $relative))) {
                mkdir(dirname($path . '/' . $relative), 0700, true);
            }
            file_put_contents($path . '/' . $relative, $bytes);
        }
        return $path;
    };
    $attributes = "/.gitattributes export-ignore\n/.github/ export-ignore\n/BUILDS.json export-ignore\n/CLAUDE.md export-ignore\n/docs/development/ export-ignore\n/scripts/release/ export-ignore\n";
    $repositoryOnly = ['.github/workflows/compatibility.yml' => "name: CI\n", 'BUILDS.json' => "{}\n", 'CLAUDE.md' => "# Notes\n", 'docs/development/notes.md' => "# Notes\n", 'scripts/release/manifest.php' => "<?php\n"];
    $package = ['VERSION' => "0.0.0\n", 'README.md' => "# Bonumark Stream\n", 'docs/INSTALL.md' => "# Install\n"];
    $package['_bonumark_stream/RELEASE-MANIFEST.json'] = (string)json_encode(['files' => array_map(static fn(string $path): array => ['path' => $path, 'sha256' => hash('sha256', $package[$path])], array_keys($package))]);
    $passes = static fn(array $checks): bool => $checks !== [] && !in_array(false, $checks, true);
    $repository = static fn(string $name, string $attributes): array => bms_sec_repository_only_boundary($tree($name, $package + $repositoryOnly + ['.gitattributes' => $attributes]));

    bms_sec_check('#54', 'A repository tree whose .gitattributes export-ignores itself and only paths the tree has passes', $passes($repository('repository', $attributes)));
    bms_sec_check('#54', 'An extracted release package that holds only the files its manifest lists passes', $passes(bms_sec_repository_only_boundary($tree('package', $package))));
    bms_sec_check('#54', 'A repository tree that lost .gitattributes fails', !$passes(bms_sec_repository_only_boundary($tree('repository-without-attributes', $package + $repositoryOnly))));
    bms_sec_check('#54', 'A .gitattributes that does not export-ignore itself fails', !$passes($repository('repository-not-itself', str_replace("/.gitattributes export-ignore\n", '', $attributes))));
    bms_sec_check('#54', 'A misspelled .gitattributes line, naming a path the tree does not have, fails', !$passes($repository('repository-misspelled', str_replace('/CLAUDE.md ', '/CLAUDE.MD ', $attributes))));
    bms_sec_check('#54', 'An export-ignore line the release tools do not read fails', !$passes($repository('repository-pattern', $attributes . "*.md export-ignore\n")));
    bms_sec_check('#54', 'A release package without a manifest fails', !$passes(bms_sec_repository_only_boundary($tree('package-without-manifest', array_diff_key($package, ['_bonumark_stream/RELEASE-MANIFEST.json' => true])))));
    foreach ($repositoryOnly as $relative => $bytes) {
        bms_sec_check('#54', 'A release package that still contains ' . $relative . ' fails', !$passes(bms_sec_repository_only_boundary($tree('package-with-' . md5($relative), $package + [$relative => $bytes]))));
    }
});

bms_sec_section('#55', static function (): void {
    $htaccess = bms_sec_file('.htaccess');
    $dotPattern = '';
    if (preg_match('/<FilesMatch "(\^\\\\\.[^"]*)">/', $htaccess, $match) === 1) {
        $dotPattern = '#' . $match[1] . '#';
    }
    bms_sec_check('#55', 'Root .htaccess has a dotfile FilesMatch rule', $dotPattern !== '');
    if ($dotPattern !== '') {
        bms_sec_check('#55', 'Dotfile rule does not block .well-known', preg_match($dotPattern, '.well-known') !== 1);
        foreach (['.htaccess', '.env', '.git', '.github', '.well-knownx', '.gitattributes'] as $name) {
            bms_sec_check('#55', 'Dotfile rule still denies ' . $name, preg_match($dotPattern, $name) === 1);
        }
    }
    $rewritePattern = '';
    if (preg_match('/^\s*RewriteRule\s+(\S+)\s+-\s+\[F\]\s*$/m', $htaccess, $match) === 1) {
        $rewritePattern = '#' . $match[1] . '#';
    }
    bms_sec_check('#54', 'Root .htaccess denies dot-directories', $rewritePattern !== '');
    if ($rewritePattern !== '') {
        foreach (['.github/workflows/compatibility.yml', '.git/config', 'assets/.hidden/x.css', '.env'] as $path) {
            bms_sec_check('#54', 'Dot-directory rule denies ' . $path, preg_match($rewritePattern, $path) === 1);
        }
        foreach (['.well-known/webfinger', '.well-known/acme-challenge/token', 'stream/post-slug', 'assets/stream.js'] as $path) {
            bms_sec_check('#55', 'Dot-directory rule allows ' . $path, preg_match($rewritePattern, $path) !== 1);
        }
        $denyPosition = strpos($htaccess, 'RewriteRule ' . trim($rewritePattern, '#') . ' - [F]');
        $webfingerPosition = strpos($htaccess, 'RewriteRule ^\.well-known/webfinger/?$');
        bms_sec_check('#54', 'Dot-directory denial runs before the route rules', $denyPosition !== false && $webfingerPosition !== false && $denyPosition < $webfingerPosition);
    }
});

// ---------------------------------------------------------------------------
// #57, #51, #44: absolute verification link, honest backup wording, tokens.
// ---------------------------------------------------------------------------
$tree = bts_temp_dir('verify');
mkdir($tree . '/_bonumark_stream/app', 0700, true);
bts_copy_tree($root . '/_bonumark_stream/app', $tree . '/_bonumark_stream/app');
copy($root . '/_bonumark_stream/VERSION', $tree . '/_bonumark_stream/VERSION');
file_put_contents($tree . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export(['base_url' => 'https://example.test', 'base_path' => '', 'security_salt' => bin2hex(random_bytes(16))], true) . ";\n");
bms_sec_section('#57', static function () use ($tree): void {
    $report = bms_sec_run_child($tree, 'verification-url');
    bms_sec_check('#57', 'Verification email link is absolute from the stored base URL', ($report['url'] ?? '') === 'https://example.test/account.php?action=verify&token=token123');
});

// #49: the SMTP password is encrypted at rest.
bms_sec_section('#49', static function () use ($tree): void {
    $report = bms_sec_run_child($tree, 'smtp-secret');
    bms_sec_check('#49', 'An encrypted SMTP password is marked and does not contain the password', !empty($report['prefixed']) && !empty($report['no_plain']));
    bms_sec_check('#49', 'It decrypts to the exact password, with a fresh nonce each time', !empty($report['decrypts']) && !empty($report['fresh_iv']));
    bms_sec_check('#49', 'A password an earlier version saved unencrypted still reads as itself', !empty($report['plaintext_passthrough']));
    bms_sec_check('#49', 'A changed ciphertext is refused', !empty($report['tamper_refused']));
    bms_sec_check('#49', 'Another installation salt cannot decrypt it', !empty($report['other_salt_refused']));
    bms_sec_check('#49', 'Without a 32-character salt nothing is encrypted or stored', !empty($report['short_salt_unavailable']) && !empty($report['short_salt_refused']));
});

// #50: upgrade recovery is bound to the package that started it.
bms_sec_section('#50', static function () use ($tree): void {
    $report = bms_sec_run_child($tree, 'recovery-package');
    bms_sec_check('#50', 'Without a recovery record any package may proceed', ($report['none'] ?? '') === 'none');
    bms_sec_check('#50', 'The recovery record keeps the package SHA-256', !empty($report['recorded']));
    bms_sec_check('#50', 'The exact recorded package matches', ($report['match'] ?? '') === 'match' && !empty($report['match_allowed']));
    bms_sec_check('#50', 'Another package with the same version needs acknowledgement', ($report['different'] ?? '') === 'different' && !empty($report['different_refused']) && !empty($report['different_acknowledged']));
    bms_sec_check('#50', 'Another version is still refused', ($report['other_version'] ?? '') === 'refused');
    bms_sec_check('#50', 'Only the same version and digest match', ($report['package_match'] ?? []) === ['match', 'different', 'different', 'refused']);
    bms_sec_check('#50', 'A record without a digest needs acknowledgement', ($report['legacy'] ?? '') === 'different');
    bms_sec_check('#50', 'A migration still in progress is refused', ($report['in_progress'] ?? '') === 'refused');
    bms_sec_check('#50', 'After one that was stopped the same package goes on, another of that version needs the acknowledgement, and another version is refused', ($report['stopped'] ?? []) === ['match', 'different', 'refused']);
    bms_sec_check('#50', 'The recovery marker writer keeps the digest', !empty($report['written']));
});

bms_sec_section('#49', static function (): void {
    // The export builder writes the database copy of Database and Full exports.
    $export = bms_sec_file('_bonumark_stream/app/export-builder.php');
    bms_sec_check('#49', 'Database and Full exports leave out the SMTP password setting', str_contains($export, "return ['mail_smtp_password'];") && str_contains($export, 'in_array((string)($row[\'setting_key\'] ?? \'\'), $secretSettings, true)'));
    // Work 54: the password is encrypted before any mail setting is
    // written, so a password that cannot be stored changes nothing.
    $mailAdmin = bms_sec_file('admin/mail.php');
    $encryptAt = strpos($mailAdmin, "bms_mail_encrypt_secret(\$smtpPassword)");
    bms_sec_check('#49', 'Admin Mail stores a new SMTP password encrypted, encrypted before any mail setting is saved', $encryptAt !== false
        && str_contains($mailAdmin, "bms_set_setting('mail_smtp_password', \$storedPassword);")
        && $encryptAt < (int)strpos($mailAdmin, "bms_set_setting('mail_transport', \$transport);"));
});

bms_sec_section('L13', static function (): void {
    $auth = bms_sec_file('_bonumark_stream/app/auth-user-admin.php');
    bms_sec_check('L13', 'Resetting your own password in Admin verifies the current password', str_contains($auth, 'function bms_admin_reset_user_password(int $id, string $password, string $confirmPassword, string $currentPassword = \'\'): void') && str_contains($auth, 'Enter your current password to reset your own password.'));
    bms_sec_check('L13', 'Admin → Accounts asks for it on your own account', str_contains(bms_sec_file('admin/user-edit.php'), 'name="reset_current_password"'));
});

bms_sec_section('L14', static function (): void {
    $routes = bms_sec_file('_bonumark_stream/app/routes.php');
    $login = substr($routes, (int)strpos($routes, "if (\$action === 'login') {"), 900);
    bms_sec_check('L14', 'Public sign-in checks no account state before the password', !str_contains($login, 'bms_find_user_by_username_any') && !str_contains($login, 'That account') && str_contains($login, 'bms_public_sign_in_failure_message()'));
    bms_sec_check('L14', 'Public sign-in shows one message that depends only on site settings', function_exists('bms_public_sign_in_failure_message') || str_contains(bms_sec_file('_bonumark_stream/app/registration.php'), 'function bms_public_sign_in_failure_message(): string'));
    // Sign-in checks the password of a username no active account has against
    // the dummy hash; scripts/sign-in-runtime-test.php times the sign-ins.
    $dummy = bms_password_dummy_hash();
    bms_sec_check('L14', 'The dummy hash is a bcrypt hash at the cost PHP gives a new password', (password_get_info($dummy)['algoName'] ?? '') === 'bcrypt' && !password_needs_rehash($dummy, PASSWORD_DEFAULT));
    bms_sec_check('L14', 'No password matches when there is no account', !bms_password_matches('', '') && !bms_password_matches('Wrong-Passphrase-66b', '') && !bms_password_matches('bonumark-stream: no account has this username', ''));
    $known = password_hash('Known-Passphrase-66b', PASSWORD_DEFAULT);
    bms_sec_check('L14', 'A password matches its own hash', bms_password_matches('Known-Passphrase-66b', $known) && !bms_password_matches('Wrong-Passphrase-66b', $known));
    bms_sec_check('L14', 'A password with a NUL byte matches no hash, even with the right password before it', !bms_password_matches("Known-Passphrase-66b\0more", $known) && !bms_password_matches("\0", $known));
    $cpu = static function (): int {
        $usage = getrusage();
        return ((int)$usage['ru_utime.tv_sec'] + (int)$usage['ru_stime.tv_sec']) * 1000000 + (int)$usage['ru_utime.tv_usec'] + (int)$usage['ru_stime.tv_usec'];
    };
    $median = static function (string $hash) use ($cpu): float {
        $times = [];
        for ($round = 0; $round < 5; $round++) {
            $start = $cpu();
            bms_password_matches('Wrong-Passphrase-66b', $hash);
            $times[] = $cpu() - $start;
        }
        sort($times);
        return $times[2] / 1000;
    };
    [$unknown, $wrong] = [$median(''), $median($known)];
    bms_sec_check('L14', sprintf('Checking a password when there is no account uses about the processor time of a wrong password (median %.1f ms and %.1f ms)', $unknown, $wrong), $wrong > 0 && $unknown >= $wrong / 2 && $unknown <= $wrong * 2);
    // A hash made at a lower bcrypt cost, as PHP made them before 8.4 raised
    // the cost, until the account signs in again (Work 71).
    $default = (int)(password_get_info($known)['options']['cost'] ?? 10);
    foreach (array_unique([4, max(4, $default - 2)]) as $cost) {
        $older = password_hash('Known-Passphrase-66b', PASSWORD_BCRYPT, ['cost' => $cost]);
        bms_sec_check('L14', 'A password matches its own hash of cost ' . $cost, bms_password_matches('Known-Passphrase-66b', $older) && !bms_password_matches('Wrong-Passphrase-66b', $older));
        [$unknown, $wrong] = [$median(''), $median($older)];
        bms_sec_check('L14', sprintf('A wrong password for a hash of cost %d fails no faster than a check when there is no account (median %.1f ms and %.1f ms)', $cost, $wrong, $unknown), $unknown > 0 && $wrong >= $unknown / 2 && $wrong <= $unknown * 2);
    }
    // The rest of a failed check, alone: nothing for a bcrypt hash at the
    // default cost whatever its prefix, or for an Argon2 hash, and the rest
    // of the dummy's work for a hash at a lower cost or of another kind.
    $rest = static function (string $hash) use ($cpu): float {
        $times = [];
        for ($round = 0; $round < 5; $round++) {
            $start = $cpu();
            bms_password_failed_check_rest('Wrong-Passphrase-66b', $hash);
            $times[] = $cpu() - $start;
        }
        sort($times);
        return $times[2] / 1000;
    };
    $unknown = $median('');
    foreach (['2a', '2b', '2x', '2y'] as $prefix) {
        $atDefault = '$' . $prefix . substr($known, 3);
        $lower = '$' . $prefix . substr(password_hash('Known-Passphrase-66b', PASSWORD_BCRYPT, ['cost' => 4]), 3);
        bms_sec_check('L14', 'A $' . $prefix . '$ hash matches its own password', bms_password_matches('Known-Passphrase-66b', $atDefault) && bms_password_matches('Known-Passphrase-66b', $lower));
        $time = $rest($atDefault);
        bms_sec_check('L14', sprintf('A wrong password for a $%s$ hash at the default cost adds no check (%.1f ms, a check when there is no account %.1f ms)', $prefix, $time, $unknown), $unknown > 0 && $time <= $unknown / 4);
        [$wrong, $unknown] = [$median($lower), $median('')];
        bms_sec_check('L14', sprintf('A wrong password for a $%s$ hash of cost 4 fails no faster than a check when there is no account (median %.1f ms and %.1f ms)', $prefix, $wrong, $unknown), $unknown > 0 && $wrong >= $unknown / 2 && $wrong <= $unknown * 2);
    }
    if (defined('PASSWORD_ARGON2ID')) {
        $argon = password_hash('Known-Passphrase-66b', PASSWORD_ARGON2ID);
        $time = $rest($argon);
        bms_sec_check('L14', sprintf('A wrong password for an Argon2 hash adds no check (%.1f ms, a check when there is no account %.1f ms)', $time, $unknown), $unknown > 0 && $time <= $unknown / 4);
    }
    $md5 = crypt('Known-Passphrase-66b', '$1$bmstest$');
    $time = $rest($md5);
    bms_sec_check('L14', sprintf('A wrong password for a hash of another kind does the dummy\'s check as well (%.1f ms, a check when there is no account %.1f ms)', $time, $unknown), $unknown > 0 && $time >= $unknown / 2 && $time <= $unknown * 2);
});

bms_sec_section('L2', static function (): void {
    bms_sec_check('L2', 'Admin Mail no longer has the unreachable stored Sendmail path notice', !function_exists('bms_mail_legacy_sendmail_setting') && !str_contains(bms_sec_file('admin/mail.php'), 'An earlier version saved'));
});

// ---------------------------------------------------------------------------
// DSN: the database host and name cannot add PDO DSN parameters.
// ---------------------------------------------------------------------------
bms_sec_section('DSN', static function (): void {
    require_once dirname(__DIR__) . '/_bonumark_stream/app/database.php';
    $ready = function_exists('bms_db_dsn') && function_exists('bms_database_host_input_error') && function_exists('bms_database_name_input_error');
    bms_sec_check('DSN', 'One DSN builder and installer validators exist', $ready);
    if (!$ready) {
        return;
    }
    $dsn = static fn(string $host, string $name = 'bonumark', string $charset = 'utf8mb4'): string => bms_db_dsn(['host' => $host, 'name' => $name, 'charset' => $charset]);
    $refused = static function (callable $callback, string $needle = ''): bool {
        try {
            $callback();
        } catch (RuntimeException $e) {
            return $needle === '' || str_contains($e->getMessage(), $needle);
        }
        return false;
    };
    // Existing configurations keep the exact DSN they produced before.
    foreach (['localhost', '127.0.0.1', 'db.example.com', '127.0.0.1:3307', 'db.example.com:3307', '[::1]:3307', '::1', 'mysql_db'] as $host) {
        bms_sec_check('DSN', 'config.php host ' . $host . ' keeps its DSN', $dsn($host) === 'mysql:host=' . $host . ';dbname=bonumark;charset=utf8mb4');
    }
    bms_sec_check('DSN', 'config.php host with ;port= is refused with a clear message', $refused(static fn() => $dsn('127.0.0.1;port=3307'), 'write it as host:port'));
    bms_sec_check('DSN', 'config.php host with ;unix_socket= is refused', $refused(static fn() => $dsn('localhost;unix_socket=/tmp/mysql.sock'), 'semicolon'));
    bms_sec_check('DSN', 'config.php database name with ;port= is refused', $refused(static fn() => $dsn('localhost', 'bonumark;port=3307'), 'database name'));
    bms_sec_check('DSN', 'config.php charset with a semicolon is refused', $refused(static fn() => $dsn('localhost', 'bonumark', 'utf8mb4;port=1'), 'charset'));

    $accepted = ['localhost', 'db.example.com', 'mysql-server.internal', 'mysql_db', 'db1', '127.0.0.1', '127.0.0.1:3307', 'db.example.com:65535', '[::1]', '[::1]:3307', '[2001:db8::5]:3306', '[::ffff:192.0.2.1]'];
    foreach ($accepted as $host) {
        bms_sec_check('DSN', 'Installer accepts host ' . $host, bms_database_host_input_error($host) === '');
    }
    $rejected = ['127.0.0.1;port=3307', 'localhost;unix_socket=/tmp/mysql.sock', '127.0.0.1:3307;dbname=other', '::1', '[::1', '[zz::1]:3306', '[fe80::1%eth0]',
        'db.example.com:0', 'db.example.com:65536', 'db.example.com:03306', ':3306', 'db.example.com:', '999.1.1.1', '1.2.3', 'a..b', '-db.example.com', 'db-.example.com',
        'db example.com', 'user@db.example.com', 'db.example.com/x', 'localhost:/tmp/mysql.sock', 'db.example.com.', "localhost\n", ''];
    foreach ($rejected as $host) {
        bms_sec_check('DSN', 'Installer refuses host ' . json_encode($host), bms_database_host_input_error($host) !== '');
    }
    bms_sec_check('DSN', 'An out-of-range port gets the port message', str_contains(bms_database_host_input_error('db.example.com:70000'), 'from 1 to 65535'));
    foreach (['bonumark_ci', 'cpaneluser_blog', 'my-blog', 'db$1', 'données', str_repeat('a', 64)] as $name) {
        bms_sec_check('DSN', 'Installer accepts database name ' . $name, bms_database_name_input_error($name) === '');
    }
    foreach (['bonumark;port=3307', 'bonumark;unix_socket=/tmp/x', 'my blog', 'my.blog', 'my/blog', "blog\0", '', str_repeat('a', 65)] as $name) {
        bms_sec_check('DSN', 'Installer refuses database name ' . json_encode($name), bms_database_name_input_error($name) !== '');
    }
    $installer = bms_sec_file('_bonumark_stream/app/installer.php');
    bms_sec_check('DSN', 'The installer validates host and name before it connects', strpos($installer, 'bms_database_host_input_error(') !== false
        && strpos($installer, 'bms_database_host_input_error(') < strpos($installer, 'bms_db_test_connection($db)'));
    bms_sec_check('DSN', 'No code builds a MySQL DSN by hand outside bms_db_dsn()', substr_count(bms_sec_file('_bonumark_stream/app/database.php') . $installer, 'mysql:host=') === 1);
});

// ---------------------------------------------------------------------------
// #66: before installation, URLs stay inside the folder the request runs from.
// ---------------------------------------------------------------------------
bms_sec_section('#66', static function () use ($root): void {
    $ready = function_exists('bms_request_base_path') && function_exists('bms_base_path_for_script');
    bms_sec_check('#66', 'The request folder helpers exist', $ready);
    if (!$ready) {
        return;
    }
    $cases = [
        ['/install.php', 'install.php', ''],
        ['/index.php', 'index.php', ''],
        ['/admin/login.php', 'admin/login.php', ''],
        ['/blog/install.php', 'install.php', '/blog'],
        ['/blog/index.php', 'index.php', '/blog'],
        ['/blog/admin/login.php', 'admin/login.php', '/blog'],
        ['/sites/my-blog/admin/index.php', 'admin/index.php', '/sites/my-blog'],
        ['/BLOG/Admin/Login.php', 'admin/login.php', '/BLOG'],
    ];
    foreach ($cases as [$scriptName, $relativeFile, $expected]) {
        $actual = bms_base_path_for_script($scriptName, $root . '/' . $relativeFile, $root);
        bms_sec_check('#66', $scriptName . ' runs in folder "' . $expected . '"', $actual === $expected);
    }
    bms_sec_check('#66', 'A script outside the application folder falls back to its own folder', bms_base_path_for_script('/other/tool.php', '/nonexistent/tool.php', $root) === '/other');
    bms_sec_check('#66', 'Command-line runs report no folder', bms_request_base_path() === '');
    $functions = bms_sec_file('_bonumark_stream/app/functions-urls.php');
    bms_sec_check('#66', 'Before installation the base path comes from the request', preg_match('/function bms_base_path\(\): string\s*\{[^}]*bms_is_installed\(\) \? \'\' : bms_request_base_path\(\)/s', $functions) === 1);
});

bms_sec_section('#51', static function (): void {
    $upgrade = bms_sec_file('admin/upgrade.php');
    bms_sec_check('#51', 'Upgrade completion says Software backup created', str_contains($upgrade, 'Software backup created'));
    bms_sec_check('#51', 'Upgrade completion says the database is not backed up', str_contains($upgrade, 'The upgrader does not back up the database.'));
    bms_sec_check('#51', 'Upgrade no longer reports a bare Backup created', !str_contains($upgrade, ". Backup created and "));
});

bms_sec_section('Upgrade backup', static function (): void {
    // An upgrade backup's copy of config.php gets the live file's mode within
    // 0640: it is never readable by more accounts than the live file, nor by
    // accounts outside its owner and group. A copy at 0400 is still written.
    foreach ([0600 => 0600, 0640 => 0640, 0644 => 0640, 0604 => 0600, 0400 => 0400] as $live => $expected) {
        $site = bts_temp_dir('upgrade-backup-config');
        mkdir($site . '/_bonumark_stream', 0755);
        $config = $site . '/_bonumark_stream/config.php';
        $text = "<?php\nreturn ['site_name' => 'Config at " . sprintf('%04o', $live) . "'];\n";
        file_put_contents($config, $text);
        chmod($config, $live);
        $backup = $site . '/_bonumark_stream/backups/upgrades/20261215-120000';
        bms_upgrade_backup_existing([], $backup, $site);
        $copy = $backup . '/_bonumark_stream/config.php';
        clearstatcache();
        $mode = is_file($copy) ? fileperms($copy) & 0777 : -1;
        bms_sec_check('Upgrade backup', sprintf('A live config.php at %04o is copied into the upgrade backup at %04o, text and all (%s)', $live, $expected, $mode < 0 ? 'no copy' : sprintf('%04o', $mode)),
            $mode === $expected && (string)file_get_contents($copy) === $text && (fileperms($config) & 0777) === $live);
    }

    // Work 66H: and no file that holds the copy, or will, is ever wider than
    // that mode, from the moment it is made: an account that opens a file
    // keeps reading what is written into it after its mode changes. Each step
    // of the backup is watched (scripts/fixtures/file-mode-observer.php),
    // under the umask 0022, the usual one, under which a new file is made at
    // 0644. The copy is long enough to be written in several parts.
    require_once __DIR__ . '/fixtures/file-mode-observer.php';
    foreach ([0600 => 0600, 0640 => 0640, 0644 => 0640, 0400 => 0400] as $live => $expected) {
        $site = bts_temp_dir('upgrade-backup-config-watched');
        mkdir($site . '/_bonumark_stream', 0755);
        $config = $site . '/_bonumark_stream/config.php';
        $text = "<?php\nreturn ['database' => ['password' => 'Backup-Copy-Password-66H']];\n" . str_repeat("// A line that makes the copy longer than one write.\n", 400);
        file_put_contents($config, $text);
        chmod($config, $live);
        $backup = $site . '/_bonumark_stream/backups/upgrades/20261215-130000';
        $copy = $backup . '/_bonumark_stream/config.php';
        $umask = umask(0022);
        BtsFileModeObserver::watch([$backup . '/_bonumark_stream']);
        try {
            bms_upgrade_backup_existing([], $backup, $site);
        } finally {
            $notes = BtsFileModeObserver::stop();
            umask($umask);
        }
        $history = bts_file_mode_history($notes, $copy);
        $wider = bts_file_mode_wider($history, $expected);
        $last = (array)($notes[array_key_last($notes)]['files'] ?? []);
        bms_sec_check('Upgrade backup', sprintf('A live config.php at %04o: the backup copy is never wider than %04o while it is written (%d steps of it watched%s)', $live, $expected, count($history), $wider === [] ? '' : '; ' . implode('; ', $wider)),
            count($history) >= 3 && $wider === [] && (string)file_get_contents($copy) === $text);
        bms_sec_check('Upgrade backup', sprintf('A live config.php at %04o: the copy is the only file left in its folder (%s)', $live, implode(', ', array_map('basename', array_keys($last)))), array_keys($last) === [$copy]);
    }
});

bms_sec_section('Private files', static function (): void {
    // Work 66H: bms_write_private_file(), which writes config.php at install
    // and its copy in an upgrade backup, never makes a file that holds the
    // contents wider than the mode asked for, from the moment it is made,
    // under the usual umask and under none at all. A file already at the
    // path is replaced, not written into.
    require_once __DIR__ . '/fixtures/file-mode-observer.php';
    $secret = "<?php\nreturn ['database' => ['password' => 'Private-File-Password-66H']];\n" . str_repeat("// A line that makes the file longer than one write.\n", 400);
    foreach ([[0640, 0022], [0640, 0], [0600, 0022], [0400, 0022], [0400, 0]] as [$mode, $mask]) {
        foreach (['a new file' => false, 'a file already there at 0644' => true] as $case => $existing) {
            $folder = bts_temp_dir('private-file') . '/_bonumark_stream';
            mkdir($folder, 0755);
            $path = $folder . '/config.php';
            $earlier = '';
            $earlierInode = 0;
            if ($existing) {
                $earlier = "<?php\nreturn ['site_name' => 'Earlier'];\n";
                file_put_contents($path, $earlier);
                chmod($path, 0644);
                clearstatcache();
                $earlierInode = (int)fileinode($path);
            }
            $umask = umask($mask);
            BtsFileModeObserver::watch([$folder]);
            try {
                bms_write_private_file($path, $secret, $mode);
            } finally {
                $notes = BtsFileModeObserver::stop();
                umask($umask);
            }
            clearstatcache();
            $history = bts_file_mode_history($notes, $path);
            $wider = bts_file_mode_wider($history, $mode);
            $label = sprintf('%s, at %04o with the umask %04o', $case, $mode, $mask);
            bms_sec_check('Private files', 'Writing ' . $label . ': the file is never wider than its mode while it is written (' . count($history) . ' steps watched' . ($wider === [] ? '' : '; ' . implode('; ', $wider)) . ')',
                count($history) >= 3 && $wider === []);
            bms_sec_check('Private files', 'Writing ' . $label . ': the file ends at its mode with the whole text, alone in its folder',
                is_file($path) && (fileperms($path) & 0777) === $mode && (string)file_get_contents($path) === $secret && array_values(array_diff(scandir($folder) ?: [], ['.', '..'])) === ['config.php']);
            if ($existing) {
                $writtenInto = false;
                foreach ($notes as $note) {
                    foreach ((array)$note['files'] as $file) {
                        $writtenInto = $writtenInto || ((int)$file['inode'] === $earlierInode && (int)$file['size'] !== strlen($earlier));
                    }
                }
                bms_sec_check('Private files', 'Writing ' . $label . ': the file already there is replaced, never written into', !$writtenInto && (int)fileinode($path) !== $earlierInode);
            }
        }
    }

    // A folder it cannot write to: nothing is written, and it says so. Only
    // an account other than root is refused.
    if (function_exists('posix_geteuid') && posix_geteuid() !== 0) {
        $folder = bts_temp_dir('private-file-locked');
        chmod($folder, 0555);
        $elsewhere = glob(sys_get_temp_dir() . '/.bms-*') ?: [];
        $message = '';
        try {
            bms_write_private_file($folder . '/config.php', $secret, 0640);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        chmod($folder, 0700);
        bms_sec_check('Private files', 'A folder it cannot write to: nothing is written, there or in the system\'s temporary folder, and the error says to check the folder (' . $message . ')',
            str_starts_with($message, 'Could not write ') && str_contains($message, 'Check that its folder is writable')
            && array_values(array_diff(scandir($folder) ?: [], ['.', '..'])) === [] && (glob(sys_get_temp_dir() . '/.bms-*') ?: []) === $elsewhere);
    }
});

bms_sec_section('#44', static function (): void {
    $css = bms_sec_file('assets/admin.css');
    $rule = '';
    if (preg_match('/body\.bonumark-admin \.upgrade-details > div \{([^}]*)\}/', $css, $match) === 1) {
        $rule = $match[1];
    }
    bms_sec_check('#44', 'Upgrade details divider uses the Admin border token', str_contains($rule, 'border-top: 1px solid var(--admin-border);') && !str_contains($rule, 'rgba('));
});

bts_finish('Security hardening test');
