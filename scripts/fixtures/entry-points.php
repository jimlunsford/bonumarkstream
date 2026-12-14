<?php
/**
 * The entry-points crawl, shared by scripts/entry-points-runtime-test.php
 * and scripts/release/upgrade-from.php (Work 60, Work 61).
 *
 * ep_site() starts a disposable site with scripts/fixtures/disposable-site.php
 * whose PHP logs every error, warning, notice and deprecation to a file of
 * its own. ep_install() installs it through its own installer, step by step,
 * as a browser does, and ep_add_records() gives it records of every kind the
 * crawl reads, through its own Admin and public forms. ep_crawl_site()
 * requests every entry point, as a visitor, the commenter and the owner, and
 * runs the owner's CLI tools; ep_activitypub_on() turns ActivityPub on, as a
 * site behind an HTTPS proxy has it. Every check is a bts_check().
 *
 * A site that runs an earlier release before its upgrade names it in its
 * 'earlier' entry: on PHP 8.4 and later, the deprecations of that release's
 * own code are reported, not failed (ep_split_earlier_deprecations()).
 *
 * Every HTML answer of a crawl is also held to the page rules (Work 62C):
 * it carries the Content Security Policy, and its markup holds no inline
 * script, no event handler attribute and no javascript: address. See
 * ep_page_rules().
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. CLI only.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require_once __DIR__ . '/disposable-site.php';

const EP_PASSWORD = 'Entry-Points-Owner-60!';
const EP_COMMENTER_PASSWORD = 'Entry-Points-Commenter-60!';
// A 1x1 PNG.
const EP_PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAwS2OUAAAAABJRU5ErkJggg==';

$GLOBALS['ep_requests'] = 0;
$GLOBALS['ep_statuses'] = [];
// The site whose HTML answers are held to the page rules, and what they broke.
$GLOBALS['ep_pages'] = null;

/**
 * The PHP settings every request and CLI tool runs with: every error is
 * logged, none is shown. OPcache checks each file's time on every request,
 * so a request always runs the files on disk: a test checks what each
 * version's code does, not how long a host's OPcache keeps earlier code.
 */
function ep_ini(string $errorLog): array
{
    return ['error_reporting=-1', 'display_errors=0', 'display_startup_errors=0', 'log_errors=1', 'html_errors=0', 'error_log=' . $errorLog, 'opcache.revalidate_freq=0'];
}

/**
 * A file the router requires and PHP prepends to every other request, that
 * writes the request's loaded PHP files to $log, a JSON line each.
 */
function ep_include_hook(string $log, string $configuration): string
{
    $hook = bts_temp_file('entry-points-hook', '.php');
    $code = <<<'PHP'
        <?php
        // Written by scripts/entry-points-runtime-test.php.
        $__epKey = '__ep_hook_' . md5((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
        if (!isset($GLOBALS[$__epKey])) {
            $GLOBALS[$__epKey] = true;
            register_shutdown_function(static function (): void {
                $root = rtrim((string)($_SERVER['DOCUMENT_ROOT'] ?? ''), '/');
                $files = [];
                foreach (get_included_files() as $file) {
                    if ($file === __FILE__ || str_ends_with($file, '-router.php') || !str_starts_with($file, $root . '/')) {
                        continue;
                    }
                    $files[] = substr($file, strlen($root) + 1);
                }
                if ($files === []) {
                    return; // the router passed this request on to a file
                }
                $line = json_encode(['configuration' => EP_CONFIGURATION, 'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
                    'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''), 'files' => $files], JSON_UNESCAPED_SLASHES);
                file_put_contents(EP_LOG, $line . "\n", FILE_APPEND | LOCK_EX);
            });
        }
        PHP;
    file_put_contents($hook, strtr($code, ['EP_LOG' => var_export($log, true), 'EP_CONFIGURATION' => var_export($configuration, true)]));
    return $hook;
}

/** Start a site with no database tables, whose server logs every PHP error to its own file. */
function ep_site(string $tree, string $label, string $includes): array
{
    $id = 's' . bin2hex(random_bytes(4));
    $errorLog = bts_temp_file('entry-points-' . $id . '-php-errors', '.log');
    $ini = ep_ini($errorLog);
    $options = ['source' => $tree, 'id' => $id, 'install' => false, 'php_ini' => $ini];
    if ($includes !== '') {
        $hook = ep_include_hook($includes . '/' . $label . '.jsonl', $label);
        $options['request_hook'] = $hook;
        $options['php_ini'][] = 'auto_prepend_file=' . $hook;
    }
    bts_site_start($options);
    return ['id' => $id, 'error_log' => $errorLog, 'label' => $label];
}

/**
 * One request; any answer of 500 or more is a failure. While the site's
 * answers are checked (ep_pages_begin()), an HTML answer is held to the page
 * rules.
 */
function ep_request(array $site, string $path, array &$cookies, ?array $form = null, array $options = []): array
{
    $GLOBALS['ep_requests']++;
    $response = bts_request($site['id'], $path, $cookies, $form, $options);
    $method = $form === null && empty($options['files']) ? (string)($options['method'] ?? 'GET') : 'POST';
    $GLOBALS['ep_statuses'][$site['label']][$method . ' ' . $path] = $response['status'];
    if ($response['status'] >= 500 || $response['status'] === 0) {
        bts_check(false, $site['label'] . ': ' . $method . ' ' . $path . ' answers below 500 (HTTP ' . $response['status'] . ')');
    }
    if (($GLOBALS['ep_pages']['id'] ?? '') === $site['id']) {
        ep_page_rules($method . ' ' . $path, $response);
    }
    return $response;
}

/**
 * Hold every HTML answer to $site's requests to the page rules, until
 * ep_pages_report(). ep_crawl_site() checks its crawl; a caller may start
 * earlier, as before the installer runs.
 */
function ep_pages_begin(array $site): void
{
    if (($GLOBALS['ep_pages']['id'] ?? '') !== $site['id']) {
        $GLOBALS['ep_pages'] = ['id' => $site['id'], 'answers' => 0, 'policy' => [], 'markup' => []];
    }
}

/**
 * The page rules, for one answer with an HTML body. The answer carries a
 * Content Security Policy that lets scripts load only from the site itself
 * (script-src 'self', or 'none'; no inline script, eval, nonce, hash or other
 * host), and has object-src 'none', base-uri 'self' and frame-ancestors
 * 'none'. Its markup holds no event handler attribute (on...), no
 * javascript: address, and no script element without src, except one that
 * only holds data: application/ld+json or application/json.
 */
function ep_page_rules(string $request, array $response): void
{
    if ($response['body'] === '' || !str_contains(strtolower(bts_header($response, 'Content-Type')), 'text/html')) {
        return;
    }
    $pages =& $GLOBALS['ep_pages'];
    $pages['answers']++;

    $directives = [];
    foreach (explode(';', bts_header($response, 'Content-Security-Policy')) as $directive) {
        $tokens = preg_split('/\s+/', trim($directive)) ?: [];
        $name = strtolower((string)array_shift($tokens));
        if ($name !== '' && !isset($directives[$name])) {
            $directives[$name] = $tokens;
        }
    }
    $effective = static fn(string $name): array => $directives[$name] ?? $directives['default-src'] ?? [];
    $wrong = [];
    if ($directives === []) {
        $wrong[] = 'no Content-Security-Policy';
    } else {
        if (!in_array($effective('script-src'), [["'self'"], ["'none'"]], true)) {
            $wrong[] = 'script-src ' . (implode(' ', $effective('script-src')) ?: '(none)');
        }
        if ($effective('object-src') !== ["'none'"]) {
            $wrong[] = 'object-src ' . (implode(' ', $effective('object-src')) ?: '(none)');
        }
        if (!in_array($directives['base-uri'] ?? [], [["'self'"], ["'none'"]], true)) {
            $wrong[] = 'base-uri ' . (implode(' ', $directives['base-uri'] ?? []) ?: '(none)');
        }
        if (($directives['frame-ancestors'] ?? []) !== ["'none'"]) {
            $wrong[] = 'frame-ancestors ' . (implode(' ', $directives['frame-ancestors'] ?? []) ?: '(none)');
        }
    }
    if ($wrong !== []) {
        $pages['policy'][] = $request . ' (HTTP ' . $response['status'] . '): ' . implode(', ', $wrong);
    }

    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $response['body']);
    libxml_clear_errors();
    $found = [];
    foreach ((new DOMXPath($document))->query('//*') ?: [] as $element) {
        if (!$element instanceof DOMElement) {
            continue;
        }
        foreach ($element->attributes ?? [] as $attribute) {
            $name = strtolower($attribute->nodeName);
            if (str_starts_with($name, 'on')) {
                $found[] = '<' . $element->tagName . ' ' . $name . '>';
            } elseif (in_array($name, ['href', 'src', 'action', 'formaction', 'xlink:href'], true)
                && str_starts_with(strtolower(preg_replace('/[\x00-\x20]+/', '', $attribute->nodeValue) ?? ''), 'javascript:')) {
                $found[] = '<' . $element->tagName . ' ' . $name . '="javascript:…">';
            }
        }
        if (strtolower($element->tagName) === 'script' && !$element->hasAttribute('src')
            && !in_array(strtolower(trim($element->getAttribute('type'))), ['application/ld+json', 'application/json'], true)) {
            $found[] = '<script' . ($element->hasAttribute('type') ? ' type="' . $element->getAttribute('type') . '"' : '') . '> without src';
        }
    }
    if ($found !== []) {
        $pages['markup'][] = $request . ': ' . implode(', ', array_unique($found));
    }
}

/** Report the page rules for the answers since ep_pages_begin(), and stop checking them. */
function ep_pages_report(array $site, string $label): void
{
    $pages = $GLOBALS['ep_pages'] ?? null;
    $GLOBALS['ep_pages'] = null;
    if (($pages['id'] ?? '') !== $site['id']) {
        return;
    }
    $list = static fn(array $items): string => $items === [] ? '' : ' (' . count($items) . "):\n    " . implode("\n    ", array_slice($items, 0, 20));
    bts_check($pages['answers'] > 0 && $pages['policy'] === [], $label . ': every HTML answer (' . $pages['answers'] . ') carries the Content Security Policy' . $list($pages['policy']));
    bts_check($pages['answers'] > 0 && $pages['markup'] === [], $label . ': no HTML answer holds an inline script, an event handler attribute or a javascript: address' . $list($pages['markup']));
}

/**
 * The lines logged since the last call: PHP's own diagnostics, which start
 * "PHP Fatal error", "PHP Warning", "PHP Notice", "PHP Deprecated" and so on,
 * and the messages Bonumark logs itself, such as a refused form.
 *
 * @return array{php: list<string>, application: list<string>}
 */
function ep_errors(array $site): array
{
    clearstatcache(true, $site['error_log']);
    $text = is_file($site['error_log']) ? (string)file_get_contents($site['error_log']) : '';
    file_put_contents($site['error_log'], '');
    $lines = ['php' => [], 'application' => []];
    // A logged entry starts with its date; the lines after it, such as a stack trace, belong to it.
    foreach (preg_split('/\n(?=\[\d{2}-[A-Za-z]{3}-\d{4} )/', $text) ?: [] as $entry) {
        $entry = trim($entry);
        if ($entry !== '') {
            $lines[preg_match('/^\[[^\]]+\] PHP /', $entry) === 1 ? 'php' : 'application'][] = $entry;
        }
    }
    return $lines;
}

/**
 * The newest release whose own code PHP 8.4 and later report deprecations
 * for. v0.8.7 and earlier releases call what PHP 8.5 deprecates, such as
 * curl_close() and imagedestroy(), and read the $http_response_header
 * variable, which PHP 8.5 reports each time it compiles functions.php; this
 * release's code does none of that.
 */
const EP_LAST_RELEASE_WITH_DEPRECATIONS = '0.8.7';

/**
 * Split a site's PHP diagnostics into those that fail and the deprecations
 * excused: on PHP 8.4 and later, while the site still runs an earlier
 * release up to EP_LAST_RELEASE_WITH_DEPRECATIONS (its 'earlier' entry),
 * that release's deprecations are excused, since nothing can change its
 * code. An error, warning or notice always fails, and once the site runs
 * this release ('earlier' empty), so does every deprecation.
 *
 * @return array{0: list<string>, 1: list<string>}
 */
function ep_split_earlier_deprecations(array $site, array $diagnostics): array
{
    $earlier = (string)($site['earlier'] ?? '');
    if (PHP_VERSION_ID < 80400 || $earlier === '' || version_compare($earlier, EP_LAST_RELEASE_WITH_DEPRECATIONS, '>')) {
        return [array_values($diagnostics), []];
    }
    $failing = [];
    $excused = [];
    foreach ($diagnostics as $line) {
        if (preg_match('/^(?:\[[^\]]+\] )?(?:PHP )?Deprecated:/i', ltrim($line)) === 1) {
            $excused[] = $line;
        } else {
            $failing[] = $line;
        }
    }
    return [$failing, $excused];
}

/** Report the deprecations ep_split_earlier_deprecations() excused, each message once. */
function ep_report_excused(array $site, string $what, array $excused): void
{
    if ($excused === []) {
        return;
    }
    $messages = array_values(array_unique(array_map(static fn(string $line): string => trim((string)preg_replace('/^\[[^\]]+\] /', '', trim($line))), $excused)));
    fwrite(STDOUT, '  NOTE ' . $site['label'] . ': ' . $what . ' logs ' . count($excused) . ' deprecation' . (count($excused) === 1 ? '' : 's') . ' of v' . $site['earlier']
        . "'s own code on PHP " . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . ', which that release cannot change, and which the site no longer runs once it is upgraded:' . "\n    "
        . implode("\n    ", array_slice($messages, 0, 10)) . (count($messages) > 10 ? "\n    and " . (count($messages) - 10) . ' more' : '') . "\n");
}

function ep_check_no_errors(array $site, string $what): void
{
    $logged = ep_errors($site);
    [$errors, $excused] = ep_split_earlier_deprecations($site, $logged['php']);
    bts_check($errors === [], $site['label'] . ': ' . $what . ' logs no PHP error, warning, notice or deprecation'
        . ($excused === [] ? '' : ' but those of v' . $site['earlier'] . "'s own code, noted below")
        . ($errors === [] ? '' : " (" . count($errors) . "):\n    " . implode("\n    ", array_slice($errors, 0, 40))));
    ep_report_excused($site, $what, $excused);
    foreach ($logged['application'] as $line) {
        fwrite(STDOUT, '  logged by Bonumark: ' . $line . "\n");
    }
}

/**
 * Write into the site at $root the release manifest a package of $source
 * holds: every file of $source, with its SHA-256. The manifest kept in a
 * source tree records the files of the last build, so a packaged file
 * changed since, such as a folder rules file, does not match it, and an
 * upgrade to the source would find this release's copy of that file
 * damaged.
 */
function ep_write_source_manifest(string $source, string $root): void
{
    $skip = ['.git', 'node_modules', '_bonumark_stream/RELEASE-MANIFEST.json'];
    $files = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source, $skip): bool {
        return !$file->isLink() && !in_array(str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1)), $skip, true);
    }));
    foreach ($iterator as $file) {
        if ($file->isFile()) {
            $files[] = ['path' => str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1)), 'sha256' => (string)hash_file('sha256', $file->getPathname())];
        }
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    $version = trim((string)@file_get_contents($source . '/VERSION'));
    file_put_contents($root . '/_bonumark_stream/RELEASE-MANIFEST.json', (string)json_encode(['name' => 'bonumark-stream', 'version' => $version, 'files' => $files], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
}

/** Run one of the site's CLI tools with every error shown on stderr; return [exit code, stdout, stderr]. */
function ep_cli(array $site, array $arguments): array
{
    $root = bts_site($site['id'])['root'];
    $command = [PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', '-d', 'log_errors=0', '-d', 'html_errors=0'];
    foreach ($arguments as $argument) {
        $command[] = $argument;
    }
    $run = bts_capture($command, null, 600, null, $root);
    return [$run['status'], $run['stdout'], $run['stderr']];
}

/** The PHP diagnostics in a CLI tool's output: lines PHP writes for an error, warning, notice or deprecation. */
function ep_php_diagnostics(string $output): array
{
    preg_match_all('/^(?:PHP )?(?:Fatal error|Parse error|Warning|Notice|Deprecated|Strict Standards|Recoverable fatal error|Uncaught)\b.*$/mi', $output, $matches);
    return $matches[0];
}

/**
 * Install a site through its own installer, as a browser does, and return
 * the owner's cookies. The installer must ask for the setup key, unless
 * $anyRelease allows the installer of any public release: one that asks for
 * no setup key, as releases up to v0.8.3 do, goes straight to its server
 * check.
 */
function ep_install(array $site, bool $anyRelease = false): array
{
    $info = bts_site($site['id']);
    $visitor = [];
    $first = ep_request($site, '/install.php', $visitor);
    $asks = str_contains($first['body'], 'name="setup_key"');
    $token = static fn(string $html): string => preg_match('/name="install_token" value="([^"]+)"/', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES, 'UTF-8') : '';
    if (!$anyRelease || $asks) {
        bts_check($first['status'] === 200 && $asks, $site['label'] . ': the installer asks for the setup key');
        $keyFile = (string)@file_get_contents($info['root'] . '/_bonumark_stream/setup-key.php');
        if (preg_match('/^ \* Setup key: ([A-Za-z0-9-]+)\s*$/m', $keyFile, $match) !== 1) {
            throw new RuntimeException('The installer wrote no setup key.');
        }
        $key = ep_request($site, '/install.php?step=key', $visitor, ['install_token' => $token($first['body']), 'setup_key' => $match[1]]);
        bts_check($key['status'] === 302, $site['label'] . ': the installer accepts the setup key');
    }
    $check = ep_request($site, '/install.php', $visitor);
    bts_check($check['status'] === 200 && str_contains($check['body'], 'step=database'), $site['label'] . ': the installer shows its server check');
    $databaseForm = ep_request($site, '/install.php?step=database', $visitor);
    $database = ep_request($site, '/install.php?step=database', $visitor, ['install_token' => $token($databaseForm['body']), 'db_host' => (string)getenv('BMS_DB_HOST'),
        'db_name' => (string)getenv('BMS_DB_NAME'), 'db_user' => (string)getenv('BMS_DB_USER'), 'db_password' => (string)getenv('BMS_DB_PASS'), 'table_prefix' => $info['prefix']]);
    bts_check($database['status'] === 302 && str_contains($database['location'], 'step=setup'), $site['label'] . ': the installer accepts the database');
    $setupForm = ep_request($site, '/install.php?step=setup', $visitor);
    $setup = ep_request($site, '/install.php?step=setup', $visitor, ['install_token' => $token($setupForm['body']), 'site_name' => 'Entry Points ' . $site['label'],
        'site_tagline' => 'Every entry point', 'timezone' => 'America/Phoenix', 'username' => 'owner', 'display_name' => 'Site Owner', 'email' => 'owner@example.test',
        'password' => EP_PASSWORD, 'confirm_password' => EP_PASSWORD, 'private_storage_verified' => '1']);
    bts_check($setup['status'] === 302 && is_file($info['root'] . '/_bonumark_stream/installed.lock'), $site['label'] . ': the installer installs the site');
    $again = ep_request($site, '/install.php', $visitor);
    bts_check(!str_contains($again['body'], 'name="setup_key"') && !str_contains($again['body'], 'name="db_host"'), $site['label'] . ': the installer refuses to run again');
    ep_request($site, '/install.php?step=database', $visitor);
    ep_check_no_errors($site, 'The installer');
    return bts_login($site['id'], 'owner', EP_PASSWORD);
}

/** Give a site records of every kind the crawl reads, through its own Admin and public forms. */
function ep_add_records(array $site, array &$owner): void
{
    $id = $site['id'];
    $composer = ep_request($site, '/admin/stream-composer.php', $owner);
    $requestKey = static function (string $html): string {
        return preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    };
    $upload = ep_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => bts_token(ep_request($site, '/admin/media.php', $owner)['body']), 'alt_text' => 'A dot'],
        ['files' => ['media_file' => ['dot.png', 'image/png', base64_decode(EP_PNG)]]]);
    $media = bts_row($id, 'media', '1 = 1');
    bts_check($media !== [], $site['label'] . ': Admin → Media stores an upload (HTTP ' . $upload['status'] . ')');
    $posts = [
        'entry-point-first' => "The first post, with a [link](https://example.com/) and **bold** text.\n\n- one\n- two",
        'entry-point-second' => "A second post.\n\n" . ($media !== [] ? '![A dot](/' . ltrim((string)$media['public_path'], '/') . ')' : ''),
        'entry-point-third' => 'A third post, so the Stream has more than one page of nothing.',
        // Markup in a post is shown as text or cleaned: the page rules hold for it too.
        'entry-point-markup' => 'Markup in a post: <span onclick="void 0">a span</span>, <img src="/media/entry-point-none.png" onerror="void 0" alt="None">, and [a link](javascript:void).',
    ];
    foreach ($posts as $slug => $body) {
        $composer = ep_request($site, '/admin/stream-composer.php', $owner);
        $response = ep_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $requestKey($composer['body']),
            'stream_body' => $body, 'stream_description' => '', 'stream_submit_action' => 'publish', 'stream_slug' => $slug, 'stream_scheduled_at' => '']);
        bts_check(in_array($response['status'], [200, 302, 303], true) && (string)(bts_row($id, 'posts', 'slug = ?', [$slug])['status'] ?? '') === 'published', $site['label'] . ': the composer publishes ' . $slug);
    }
    $composer = ep_request($site, '/admin/stream-composer.php', $owner);
    ep_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $requestKey($composer['body']),
        'stream_body' => 'A draft that is not public.', 'stream_description' => '', 'stream_submit_action' => 'draft', 'stream_slug' => 'entry-point-draft', 'stream_scheduled_at' => '']);
    $pageForm = ep_request($site, '/admin/page-new.php', $owner);
    $page = ep_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token($pageForm['body']), 'page_title' => 'About the entry points', 'page_slug' => 'entry-point-page',
        'body_markdown' => "## A heading\n\nThe Page body.", 'page_description' => '', 'page_submit_action' => 'publish']);
    bts_check($page['status'] === 302 && (string)(bts_row($id, 'posts', 'slug = ?', ['entry-point-page'])['status'] ?? '') === 'published', $site['label'] . ': Admin → New Page publishes a Page');
    // A Local Place, a commenter, and a Remote Posting token.
    $placeForm = ep_request($site, '/admin/place-edit.php', $owner);
    $fields = array_merge(bts_form_fields($placeForm['body'], 'name="name"'), ['name' => 'Entry Point Cafe', 'locality' => 'Phoenix', 'latitude' => '33.4484', 'longitude' => '-112.0740']);
    ep_request($site, '/admin/place-edit.php', $owner, $fields);
    bts_check(bts_row($id, 'places', '1 = 1') !== [], $site['label'] . ': Admin → Places adds a Local Place');
    $userForm = ep_request($site, '/admin/user-new.php', $owner);
    ep_request($site, '/admin/user-new.php', $owner, ['csrf_token' => bts_token($userForm['body']), 'new_commenter_username' => 'commenter',
        'new_commenter_display_name' => 'A Commenter', 'new_commenter_email' => 'commenter@example.test', 'new_commenter_password' => EP_COMMENTER_PASSWORD]);
    bts_check(bts_row($id, 'users', 'username = ?', ['commenter']) !== [], $site['label'] . ': Admin → New User adds a commenter');
    bts_pdo()->prepare('UPDATE `' . bts_site($id)['prefix'] . "users` SET email_verified_at = UTC_TIMESTAMP(), status = 'active' WHERE username = 'commenter'")->execute();
    ep_set_setting($site, 'remote_posting_enabled', '1');
    $tokenForm = ep_request($site, '/admin/remote-posting.php', $owner);
    if (str_contains($tokenForm['body'], 'name="token_label"')) {
        $fields = bts_form_fields($tokenForm['body'], 'name="token_label"');
        $fields['token_label'] = 'Entry points';
        ep_request($site, '/admin/remote-posting.php', $owner, $fields);
    }
    // A comment from the commenter on the first post, and analytics on.
    $commenter = bts_login($id, 'commenter', EP_COMMENTER_PASSWORD);
    $comments = ep_request($site, '/comments.php?slug=entry-point-first', $commenter);
    ep_request($site, '/comments.php', $commenter, ['csrf_token' => bts_token($comments['body']), 'slug' => 'entry-point-first', 'body' => 'A comment on the first post.']);
    bts_check(bts_row($id, 'comments', '1 = 1') !== [], $site['label'] . ': the commenter comments on a post');
    ep_set_setting($site, 'analytics_enabled', '1');
    ep_check_no_errors($site, 'Adding records through Admin');
}

function ep_set_setting(array $site, string $key, string $value): void
{
    bts_pdo()->prepare('INSERT INTO `' . bts_site($site['id'])['prefix'] . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')
        ->execute([$key, $value]);
}

/** Add values to the site's config.php, as an owner edits it. */
function ep_config(array $site, array $values): void
{
    $path = bts_site($site['id'])['root'] . '/_bonumark_stream/config.php';
    $config = require $path;
    file_put_contents($path, "<?php\nreturn " . var_export(array_replace($config, $values), true) . ";\n");
    if (function_exists('opcache_invalidate')) {
        opcache_invalidate($path, true);
    }
}

/** Every link on a page that stays on the site and only reads. */
function ep_links(array $site, string $html): array
{
    $origin = bts_site($site['id'])['origin'];
    preg_match_all('/\bhref="([^"]+)"/', $html, $matches);
    $links = [];
    foreach ($matches[1] as $href) {
        $href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
        foreach ([$origin, 'https://' . substr($origin, 7)] as $prefix) {
            if (str_starts_with($href, $prefix . '/')) {
                $href = substr($href, strlen($prefix));
            }
        }
        $href = explode('#', $href, 2)[0];
        if ($href === '' || $href[0] !== '/' || str_starts_with($href, '//')) {
            continue;
        }
        $pathOnly = (string)parse_url($href, PHP_URL_PATH);
        // Files, sign-out, and the links that act on GET: revoking a token or an invitation.
        if (preg_match('#^/(?:media|assets|_bonumark_stream|scripts)/|\.(?:css|js|png|jpe?g|gif|webp|avif|svg|ico|xml|xsl|txt|zip|json)$#', $pathOnly) === 1
            || str_contains($pathOnly, 'logout') || preg_match('/[?&]revoke_/', $href) === 1) {
            continue;
        }
        $links[$href] = true;
    }
    return array_keys($links);
}

/** Request each path, then every link the pages hold, up to $limit requests. */
function ep_crawl(array $site, array &$cookies, array $paths, int $limit, string $scope = ''): int
{
    $seen = [];
    $queue = $paths;
    $count = 0;
    while ($queue !== [] && $count < $limit) {
        $path = array_shift($queue);
        if (isset($seen[$path])) {
            continue;
        }
        $seen[$path] = true;
        $count++;
        $response = ep_request($site, $path, $cookies);
        if (!str_contains(bts_header($response, 'Content-Type'), 'html')) {
            continue;
        }
        foreach (ep_links($site, $response['body']) as $link) {
            if (!isset($seen[$link]) && ($scope === '' || str_starts_with($link, $scope))) {
                $queue[] = $link;
            }
        }
    }
    return $count;
}

/** Every entry point file of the tree under $folder, as paths on the site. */
function ep_files(string $tree, string $folder): array
{
    $paths = [];
    foreach (glob($tree . '/' . ($folder === '' ? '' : $folder . '/') . '*.php') ?: [] as $file) {
        if (str_starts_with(basename($file), '_')) {
            continue;
        }
        $paths[] = '/' . ($folder === '' ? '' : $folder . '/') . basename($file);
    }
    sort($paths);
    return $paths;
}

/** Crawl every entry point of one site in its current configuration. */
function ep_crawl_site(array $site, string $tree, bool $activityPub): void
{
    $id = $site['id'];
    $info = bts_site($id);
    $headers = $activityPub ? ['X-Forwarded-Proto: https'] : [];
    $owner = bts_login($id, 'owner', EP_PASSWORD);
    $commenter = bts_login($id, 'commenter', EP_COMMENTER_PASSWORD);
    $visitor = [];
    $first = bts_row($id, 'posts', 'slug = ?', ['entry-point-first']);
    $postId = (int)($first['id'] ?? 0);
    $host = (string)parse_url($info['origin'], PHP_URL_HOST) . ':' . (string)parse_url($info['origin'], PHP_URL_PORT);

    $public = ['/', '/stream/', '/stream/page/2/', '/stream/?stream_page=2', '/stream/entry-point-first/', '/stream/entry-point-second/', '/stream/entry-point-markup/', '/stream/entry-point-missing/',
        '/pages/entry-point-page/', '/page.php?slug=entry-point-page', '/profile/', '/profile/owner/', '/profile/commenter/', '/profile.php', '/account/', '/account.php',
        '/account.php?section=profile', '/comments.php', '/search/?q=post', '/search.php?q=first', '/feed.xml', '/stream/feed.xml', '/sitemap.xml', '/sitemap.xsl', '/robots.txt',
        '/manifest.php', '/pwa-icon.php?size=192', '/following/', '/following/conversation/', '/profile-export.php', '/install.php', '/no-such-page/', '/sw.js'];
    $protocol = ['/.well-known/webfinger?resource=' . rawurlencode('acct:owner@' . $host), '/.well-known/webfinger?resource=' . rawurlencode('acct:nobody@' . $host),
        '/activitypub/actor', '/activitypub/outbox', '/activitypub/outbox?page=1', '/activitypub/followers', '/activitypub/following', '/activitypub/objects/' . $postId,
        '/activitypub/objects/' . $postId . '/generations/1', '/activitypub/activities/create/' . $postId, '/activitypub/activities/events/1',
        '/api/v1/status', '/api/v1/status.php', '/api/v1/stream/posts', '/api/v1/stream/posts.php', '/api/v1/media', '/api/v1/media.php', '/api/v1/media/import', '/api/v1/media/import.php',
        '/api/v1/cron', '/api/v1/cron.php'];
    $label = $site['label'] . ($activityPub ? ' with ActivityPub on' : ' with ActivityPub off');
    ep_pages_begin($site);

    $requests = 0;
    foreach ([[&$visitor, 'a visitor'], [&$commenter, 'the commenter'], [&$owner, 'the owner']] as [&$cookies, $who]) {
        foreach (array_merge($public, $protocol) as $path) {
            ep_request($site, $path, $cookies, null, ['headers' => array_merge($headers, str_starts_with($path, '/activitypub/') || str_contains($path, 'webfinger') ? ['Accept: application/activity+json'] : [])]);
            $requests++;
        }
        $requests += ep_crawl($site, $cookies, ['/', '/stream/entry-point-first/', '/profile/owner/'], 120);
    }
    // Every Admin screen and every link on them, as the owner; Admin as the commenter and a visitor.
    $admin = ep_files($tree, 'admin');
    $requests += ep_crawl($site, $owner, $admin, 600, '/admin/');
    foreach ($admin as $path) {
        if ($path !== '/admin/logout.php') {
            ep_request($site, $path, $commenter);
            ep_request($site, $path, $visitor);
            $requests += 2;
        }
    }
    foreach (ep_files($tree, '') as $path) {
        ep_request($site, $path, $visitor);
        $requests++;
    }
    // The public forms and protocol requests that write.
    $single = ep_request($site, '/stream/entry-point-first/', $visitor);
    ep_request($site, '/stream-like.php', $visitor, ['slug' => 'entry-point-first'], ['headers' => ['Accept: application/json', 'Origin: ' . $info['origin']]]);
    ep_request($site, '/analytics.php', $visitor, null, ['method' => 'POST', 'body' => json_encode(['path' => '/stream/entry-point-first/', 'referrer' => 'https://example.com/']),
        'headers' => ['Content-Type: application/json', 'Origin: ' . $info['origin']]]);
    ep_request($site, '/activitypub/inbox', $visitor, null, ['method' => 'POST', 'body' => json_encode(['type' => 'Follow', 'actor' => 'https://remote.example/users/a']),
        'headers' => array_merge($headers, ['Content-Type: application/activity+json'])]);
    ep_request($site, '/api/v1/stream/posts', $visitor, null, ['method' => 'POST', 'body' => json_encode(['body' => 'No token']), 'headers' => ['Content-Type: application/json']]);
    $requests += 5;
    $token = ep_api_token($site);
    if ($token !== '') {
        foreach (['/api/v1/status', '/api/v1/stream/posts', '/api/v1/media'] as $path) {
            ep_request($site, $path, $visitor, null, ['headers' => ['Authorization: Bearer ' . $token]]);
            $requests++;
        }
        ep_request($site, '/api/v1/stream/posts', $visitor, null, ['method' => 'POST', 'body' => json_encode(['body' => 'A post from the API', 'status' => 'draft']),
            'headers' => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
        $requests++;
    }
    // Scheduled tasks: Admin's runner and web cron.
    $tasks = ep_request($site, '/admin/scheduled-tasks.php', $owner);
    if (str_contains($tasks['body'], 'scheduled-runner.php')) {
        ep_request($site, '/admin/scheduled-runner.php', $owner, ['csrf_token' => bts_token($tasks['body'])]);
        $requests++;
    }
    ep_check_no_errors($site, $label . ': ' . $requests . ' requests');
    ep_pages_report($site, $label);

    // The CLI tools an owner runs.
    foreach ([['scripts/run-scheduled-tasks.php'], ['scripts/run-migrations.php', '--check'], ['scripts/deployment-check.php']] as $arguments) {
        if (!is_file($info['root'] . '/' . $arguments[0])) {
            continue;
        }
        [$code, $stdout, $stderr] = ep_cli($site, $arguments);
        $diagnostics = ep_php_diagnostics($stdout . "\n" . $stderr);
        bts_check($diagnostics === [], $label . ': php ' . implode(' ', $arguments) . ' prints no PHP error, warning, notice or deprecation (exit ' . $code . ')'
            . ($diagnostics === [] ? '' : ":\n    " . implode("\n    ", array_slice($diagnostics, 0, 20))));
    }
}

/** A Remote Posting token for the site, made with its own code. */
function ep_api_token(array $site): string
{
    try {
        $created = bts_run($site['id'], <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/api.php';
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $token = bms_api_create_token('Entry points crawl', ['status:read', 'posts:write', 'media:upload'], null, $owner);
            bts_out((string)($token['plain_token'] ?? ''));
            PHP);
        return is_string($created) ? $created : '';
    } catch (Throwable $e) {
        bts_check(false, $site['label'] . ': a Remote Posting token can be made (' . $e->getMessage() . ')');
        return '';
    }
}

/** Turn ActivityPub on, as a site behind an HTTPS proxy has it. */
function ep_activitypub_on(array $site): void
{
    $info = bts_site($site['id']);
    ep_config($site, ['trusted_proxies' => ['127.0.0.1']]);
    ep_set_setting($site, 'base_url', 'https://' . substr($info['origin'], 7));
    ep_set_setting($site, 'activitypub_enabled', '1');
    ep_set_setting($site, 'activitypub_paused', '0');
    $owner = bts_login($site['id'], 'owner', EP_PASSWORD);
    $page = ep_request($site, '/admin/activitypub.php', $owner, null, ['headers' => ['X-Forwarded-Proto: https']]);
    $form = preg_match('/<form[^>]*>(?:(?!<\/form>).)*name="activitypub_action" value="provision_key"(?:(?!<\/form>).)*<\/form>/s', $page['body'], $match) === 1 ? $match[0] : '';
    if ($form !== '') {
        ep_request($site, '/admin/activitypub.php', $owner, ['csrf_token' => bts_token($form), 'activitypub_action' => 'provision_key'], ['headers' => ['X-Forwarded-Proto: https']]);
    }
    $key = bts_pdo()->query('SELECT COUNT(*) FROM `' . $info['prefix'] . 'activitypub_keys`');
    bts_check($key !== false && (int)$key->fetchColumn() > 0, $site['label'] . ': ActivityPub is on, with a signing key');
    ep_check_no_errors($site, 'Turning ActivityPub on');
}
