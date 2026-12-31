<?php
/**
 * Upgrades that are stopped, and what of the owner's they keep: HTTP
 * regression test against disposable installs
 * (scripts/fixtures/disposable-site.php).
 *
 * The first site is installed from a release package of this tree and is
 * upgraded with its own upgrader to packages with higher numbers, which
 * change its main .htaccess, drop a file, add one, and have a database
 * migration. The owner has lines of their own above and below Bonumark
 * Stream's rules in .htaccess, a picture in assets/ and a script in admin/.
 *
 * - An upgrade stopped while it copies the new files beside the old ones
 *   leaves the site as it was, and its pages open.
 * - One stopped while it puts them in place has every page answer 503 with
 *   Retry-After, but Admin → Upgrade, which puts the remaining files in place,
 *   and signing in to reach it. A marker older than ten minutes keeps no page
 *   shut.
 * - The owner-run script puts the remaining files in place too, and with
 *   --check changes nothing. A file of the owner's whose name only a second
 *   package brings is in the backup before it is replaced.
 * - One stopped in a database migration goes on. While it still runs, the
 *   page says so and a second one is refused.
 * - Each time the same package can be uploaded and run again, and finishes the
 *   upgrade; a package of another version is refused. The upgrade keeps the
 *   backup the first attempt made, and leaves neither a waiting copy nor an
 *   unpacked package behind.
 * - The owner's lines come back around the new rules, and the owner's files
 *   stay. A file the installed release shipped, and the new one doesn't, goes.
 * - Run Upgrade sent twice, and a browser that is gone before the answer, both
 *   end with the finishing step run and the owner told.
 *
 * - The backup holds what the releases shipped behind a link to a folder, and
 *   nothing else such a link leads to, the site itself included (Work 87). An
 *   upgrade that is stopped or fails leaves no copies there (Work 93).
 *
 * Then: the finishing step with the backup an earlier version's upgrader
 * made, for each main .htaccess a release shipped; a site that stops
 * answering with the owner's lines, and with the new rules; the same answers
 * with PHP's JIT in each mode as without it; the rights of new
 * files under a strict umask; the row Package integrity in System Check; a
 * server whose upload limit is too small; and that the files the owner-run
 * helper loads next to an older site's functions call only functions v0.6.0
 * has.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/release-package.php';
bts_require_database();

const BUI_ABOVE = "# The owner's redirect\nRewriteEngine On\nRewriteCond %{HTTP:X-Test} ^old$\nRewriteRule ^ https://example.test%{REQUEST_URI} [R=301,L]\n\n";
const BUI_BELOW = "\n# php -- BEGIN cPanel-generated handler, do not edit\n<IfModule mime_module>\n  AddHandler application/x-httpd-ea-php83 .php .php8 .phtml\n</IfModule>\n# php -- END cPanel-generated handler, do not edit\n";

/** What the upgrade's marker says, or []. */
function bui_marker(string $root): array
{
    $state = json_decode((string)@file_get_contents($root . '/_bonumark_stream/data/upgrade-recovery.json'), true);
    return is_array($state) ? $state : [];
}

/** The copies that wait beside the files they are to replace. */
function bui_waiting(string $root): array
{
    $waiting = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (str_starts_with($file->getFilename(), '.bms-upgrade-')) {
            $waiting[] = $file->getPathname();
        }
    }
    return $waiting;
}

/** Wait until $ready() holds, for at most $seconds. */
function bui_until(callable $ready, float $seconds = 30): bool
{
    for ($until = microtime(true) + $seconds; microtime(true) < $until; usleep(500)) {
        clearstatcache();
        if ($ready()) {
            return true;
        }
    }
    return false;
}

/** Start the site's owner-run helper with $zip, and kill it the moment $ready() holds. */
function bui_stop_helper(string $root, string $zip, callable $ready): bool
{
    $allowRoot = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['--allow-root'] : [];
    $process = bts_start(array_merge([PHP_BINARY, $root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup'], $allowRoot, [$zip]), bts_temp_file('helper', '.log'), $root);
    $stopped = bui_until($ready);
    proc_terminate($process, 9);
    bts_stop($process);
    clearstatcache();
    return $stopped;
}

/** Each Admin notice on a page, as "<title>: <message>". */
function bui_notices(string $body): array
{
    preg_match_all('#<div class="flash notice [a-z]+" role="[a-z]+"><span class="notice-icon" aria-hidden="true">[^<]*</span><div class="notice-copy"><strong>([^<]*)</strong><p>(.*?)</p></div></div>#s', $body, $matches, PREG_SET_ORDER);
    return array_map(static fn(array $match): string => html_entity_decode($match[1] . ': ' . $match[2], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches);
}

/** Upload $zip to Admin → Upgrade; the page that answers. */
function bui_upload(string $site, array &$owner, string $zip): array
{
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    $answer = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($page['body'])], ['files' => ['upgrade_zip' => [basename($zip), 'application/zip', (string)file_get_contents($zip)]]]);
    return $answer['status'] === 302 ? bts_request($site, '/admin/upgrade.php', $owner) : $answer;
}

/** Upload $zip, run it, and follow the upgrade to the Dashboard; what the owner is told there. */
function bui_upgrade(string $site, array &$owner, string $zip): array
{
    $checked = bui_upload($site, $owner, $zip);
    $answer = bts_request($site, '/admin/upgrade.php', $owner, bts_form_fields($checked['body'], 'name="confirm_upgrade"') + ['confirm_upgrade' => '1']);
    for ($step = 0; $answer['status'] === 302 && $step < 5; $step++) {
        $answer = bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $answer['location']), $owner);
    }
    return bui_notices($answer['body']);
}

/** The text of a System Check row, with its status first, or ''. */
function bui_check_row(string $body, string $label): string
{
    preg_match_all('#<article class="system-check-row">(.*?)</article>#s', $body, $rows);
    foreach ($rows[1] as $row) {
        $text = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $row)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if (preg_match('/^[A-Z]+ ' . preg_quote($label, '/') . ' /', $text) === 1) {
            return $text;
        }
    }
    return '';
}

/** The site's main pages, by their status. */
function bui_pages(string $site): array
{
    $guest = [];
    return array_map(static fn(string $path): int => bts_request($site, $path, $guest)['status'], ['/', '/feed.xml', '/api/v1/status', '/admin/login.php', '/manifest.php']);
}

$work = bts_temp_dir('interrupted');
$source = dirname(__DIR__);
$rules = (string)file_get_contents($source . '/.htaccess');
$version = trim((string)file_get_contents($source . '/_bonumark_stream/VERSION'));
$same = btp_release_package($source, $work, $version);
/** A later release: other rules in .htaccess, a file dropped, one added, some changed or, with $manyFiles, most of the application's, a migration, and the files in $more. */
$later = static function (string $number, string $migration = "return ['DO 0'];", bool $manyFiles = false, array $more = []) use ($same, $work, $rules): array {
    $newRules = str_replace("Options -Indexes\n", "Options -Indexes\n# Rules of {$number}\n", $rules);
    $changed = [];
    foreach ($manyFiles ? glob($same['root'] . '/_bonumark_stream/app/*.php') ?: [] : [] as $file) {
        $changed['_bonumark_stream/app/' . basename($file)] = file_get_contents($file) . "\n// {$number}\n";
    }
    return btp_release_package($same['root'], $more === [] ? $work : bts_temp_dir('interrupted-more'), $number, $more + $changed + [
        '.htaccess' => $newRules,
        '_bonumark_stream/app/server-rules/root.htaccess' => $newRules,
        '_bonumark_stream/app/interrupted/added.php' => "<?php\n// Added by {$number}.\n",
        '_bonumark_stream/migrations/99' . substr(str_replace('.', '', $number), -2) . '_interrupted.php' => "<?php\n{$migration}\n",
        'docs/THEMING.md' => null,
        'docs/interrupted.txt' => 'The release brings one.',
        'admin/help.php' => file_get_contents($same['root'] . '/admin/help.php') . "<!-- {$number} -->\n",
    ]);
};
$serverIni = ['display_errors=0', 'opcache.enable=0', 'memory_limit=256M'];

$site = bts_site_start(['source' => $same['root'], 'config' => ['site_name' => 'Interrupted Upgrade Fixture'], 'php_ini' => $serverIni]);
$root = bts_site($site)['root'];
$pdo = bts_pdo();
$prefix = bts_site($site)['prefix'];
bts_run($site, 'bms_ensure_runtime_directories();');
$owner = bts_sign_in($site)['cookies'];
file_put_contents($root . '/.htaccess', BUI_ABOVE . $rules . BUI_BELOW);
file_put_contents($root . '/assets/my-logo.svg', '<svg xmlns="http://www.w3.org/2000/svg"/>');
file_put_contents($root . '/admin/my-notes.php', "<?php\n// The owner's.\n");
file_put_contents($root . '/docs/interrupted.txt', 'The owner had one of this name.');
$backups = static fn(): array => array_map('basename', glob($root . '/_bonumark_stream/backups/upgrades/[0-9]*') ?: []);
/** Whether the site is whole at $package: every file, .htaccess with the owner's lines, and nothing left over. */
$whole = static function (array $package) use ($root): array {
    $wrong = [];
    foreach (json_decode((string)file_get_contents($package['root'] . '/_bonumark_stream/RELEASE-MANIFEST.json'), true)['files'] as $file) {
        if (!str_starts_with($file['path'], 'media/') && $file['path'] !== '.htaccess' && preg_match('#^_bonumark_stream/(?:data|backups|tmp)/#', $file['path']) !== 1 && @hash_file('sha256', $root . '/' . $file['path']) !== $file['sha256']) {
            $wrong[] = $file['path'];
        }
    }
    if ((string)file_get_contents($root . '/.htaccess') !== BUI_ABOVE . file_get_contents($package['root'] . '/.htaccess') . BUI_BELOW) {
        $wrong[] = '.htaccess';
    }
    return array_merge($wrong, bui_waiting($root), glob($root . '/_bonumark_stream/tmp/upgrades/[0-9]*') ?: [], array_filter(['docs/THEMING.md'], static fn(string $gone): bool => file_exists($root . '/' . $gone)),
        array_filter(['assets/my-logo.svg', 'admin/my-notes.php'], static fn(string $own): bool => !is_file($root . '/' . $own)), bui_marker($root) === [] ? [] : ['the marker']);
};

bts_section('Stopped while it copies the new files beside the old ones', static function () use ($site, $root, $later, &$owner, $whole, $backups, $version, $pdo, $prefix): void {
    $package = $later('99.0.1', "return ['DO 0'];", true);
    $other = $later('99.0.2');
    $stopped = bui_stop_helper($root, $package['zip'], static fn(): bool => (glob($root . '/_bonumark_stream/app/.bms-upgrade-*') ?: []) !== []);
    $marker = bui_marker($root);
    bts_check($stopped && ($marker['status'] ?? '') === 'copy_in_progress' && ($marker['step'] ?? '') === 'staging' && ($marker['package_sha256'] ?? '') === hash_file('sha256', $package['zip']) && ($marker['from_version'] ?? '') === $version && ($marker['to_version'] ?? '') === '99.0.1',
        'The marker says which package the upgrade was run with, by its SHA-256, and the step it was at');
    bts_check(trim((string)file_get_contents($root . '/VERSION')) === $version && is_file($root . '/docs/THEMING.md') && !file_exists($root . '/_bonumark_stream/app/interrupted/added.php') && bui_pages($site) === [200, 200, 200, 200, 200],
        'The site is as it was, and its pages open');
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check(str_contains($page['body'], '<h2>An upgrade was stopped and must be run again.</h2>') && str_contains($page['body'], 'Upload the same v99.0.1 package again and run it: it goes on from there.'), 'Admin → Upgrade says that the upgrade was stopped, and to run the same package again');
    $check = bts_request($site, '/admin/system-check.php', $owner)['body'];
    bts_check(str_starts_with(bui_check_row($check, 'Database migration state'), 'FAIL Database migration state An upgrade to v99.0.1 stopped before all of its files were in place') && str_starts_with(bui_check_row($check, 'Package integrity'), 'FAIL Package integrity An upgrade stopped before all of its files were in place'), 'System Check says so too');
    bts_check(preg_grep('/^Needs attention: A previous upgrade requires recovery for v99\.0\.1\. Retry that exact release package/', bui_notices(bui_upload($site, $owner, $other['zip'])['body'])) !== [], 'A package of another version is refused');
    $first = $backups();
    $again = bui_stop_helper($root, $package['zip'], static function () use ($root): bool {
        // The copies the first attempt left go before this one makes its own.
        static $gone = false;
        $copies = glob($root . '/_bonumark_stream/app/.bms-upgrade-*') ?: [];
        $gone = $gone || $copies === [];
        return $gone && $copies !== [];
    });
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check($again && $page['status'] === 200 && str_contains($page['body'], '<h2>An upgrade was stopped and must be run again.</h2>') && bui_waiting($root) !== [] && trim((string)file_get_contents($root . '/VERSION')) === $version && !file_exists($root . '/_bonumark_stream/app/interrupted/added.php') && bui_pages($site) === [200, 200, 200, 200, 200],
        'Stopped at the same step a second time, the site is still as it was, also once Admin → Upgrade was opened: copies that are not all made are never put in place');
    $told = bui_upgrade($site, $owner, $package['zip']);
    bts_check(preg_grep('/^Done: Upgrade complete\. Bonumark Stream moved from v' . preg_quote($version, '/') . ' to v99\.0\.1\. Software backup created and 1 migration\(s\) ran\./', $told) !== [], 'The same package, uploaded again, finishes the upgrade');
    bts_check($whole($package) === [], 'Every file is the new release\'s, with the owner\'s lines around the new rules in .htaccess and the owner\'s files in place' . (($wrong = $whole($package)) === [] ? '' : ' (' . implode(', ', array_slice($wrong, 0, 8)) . ')'));
    bts_check(count($first) === 1 && $backups() === $first, 'It kept the backup the stopped upgrade had made, and made no other');
    $kept = $root . '/_bonumark_stream/backups/upgrades/' . $first[0];
    bts_check(!file_exists($kept . '/assets/my-logo.svg') && !file_exists($kept . '/admin/my-notes.php') && (string)@file_get_contents($kept . '/docs/interrupted.txt') === 'The owner had one of this name.' && (string)file_get_contents($root . '/docs/interrupted.txt') === 'The release brings one.',
        'The owner\'s files, which it does not touch, are not in the backup; one whose name the new release uses is');
    bts_check(in_array('Done: Kept the lines you or your host added to the main .htaccess: 4 above and 5 below Bonumark Stream\'s own rules, which are this release\'s.', $told, true)
        && in_array('Note: Files in the release\'s folders that no release shipped were kept as yours: admin/my-notes.php and assets/my-logo.svg. System Check goes on naming them.', $told, true), 'The owner is told that the lines and the files were kept');
    $history = $pdo->query("SELECT from_version, to_version, status FROM `{$prefix}upgrade_history` ORDER BY id")->fetchAll(PDO::FETCH_NUM);
    bts_check($history === [[$version, '99.0.1', 'complete']], 'Upgrade history holds the one upgrade, from the version it started at');
});

bts_section('Stopped while it puts the new files in place', static function () use ($site, $root, $later, &$owner, $whole, $backups, $version): void {
    $package = $later('99.0.3');
    $before = $backups();
    $stopped = bui_stop_helper($root, $package['zip'], static fn(): bool => (bui_marker($root)['step'] ?? '') === 'placing');
    // The upgrade was still waiting for requests that began on the old files:
    // one copy is put in place here, as it would have been next.
    $added = array_values(array_filter(bui_waiting($root), static fn(string $copy): bool => str_ends_with($copy, '-added.php')));
    $help = array_values(array_filter(bui_waiting($root), static fn(string $copy): bool => str_ends_with($copy, '-help.php')));
    bts_check($stopped && count($help) === 1 && rename($help[0], $root . '/admin/help.php'), 'The upgrade was stopped with some files in place and others waiting');
    $guest = [];
    $home = bts_request($site, '/', $guest);
    bts_check($home['status'] === 503 && (int)bts_header($home, 'Retry-After') > 0 && str_contains($home['body'], 'This site is being updated.') && str_contains(bts_header($home, 'Cache-Control'), 'no-store'), 'A page answers 503 with Retry-After, and says that the site is being updated');
    bts_check(array_unique(bui_pages($site)) === [503] && bts_request($site, '/admin/', $owner)['status'] === 503, 'So do the feed, the API, the manifest, the sign-in page and Admin');
    $api = bts_request($site, '/api/v1/status', $guest);
    bts_check($api['status'] === 503 && (json_decode($api['body'], true)['error']['code'] ?? '') === 'site_updating', 'The API says so in JSON, as each of its answers is');
    touch($root . '/_bonumark_stream/data/upgrade-recovery.json', time() - 601);
    bts_check(array_unique(bui_pages($site)) === [200], 'Ten minutes later the pages open, whatever the marker says');
    touch($root . '/_bonumark_stream/data/upgrade-recovery.json');
    bts_check(bts_request($site, '/admin/login.php?return_to=%2Fadmin%2Fupgrade.php', $guest)['status'] === 200, 'Signing in to reach Admin → Upgrade works meanwhile');
    file_put_contents($root . '/_bonumark_stream/app/.bms-upgrade-notes.php', 'Not a copy the upgrade made.');
    // As a stop while old files are put back would leave one.
    file_put_contents($root . '/_bonumark_stream/app/.bms-upgrade-0123456789abcdef-auth.php', '');
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check($page['status'] === 200 && str_contains($page['body'], '<h2>An upgrade was stopped and must be run again.</h2>'), 'Admin → Upgrade opens, and says that the upgrade was stopped');
    $waiting = bui_waiting($root);
    sort($waiting);
    bts_check($waiting === [$root . '/_bonumark_stream/app/.bms-upgrade-0123456789abcdef-auth.php', $root . '/_bonumark_stream/app/.bms-upgrade-notes.php'] && is_file($root . '/_bonumark_stream/app/interrupted/added.php') && ($added !== [])
        && (string)file_get_contents($root . '/_bonumark_stream/PACKAGE.json') === (string)file_get_contents($package['root'] . '/_bonumark_stream/PACKAGE.json'), 'Opening it has put the waiting copies in place, so Admin runs one release\'s code, and no copy of another attempt');
    bts_check((bui_marker($root)['status'] ?? '') === 'recovery_required' && array_unique(bui_pages($site)) === [200], 'The other pages open again');
    // The marker of an upgrade that was stopped while it put files back.
    $marker = (string)file_get_contents($root . '/_bonumark_stream/data/upgrade-recovery.json');
    file_put_contents($root . '/_bonumark_stream/data/upgrade-recovery.json', json_encode(['status' => 'copy_in_progress', 'step' => 'putting_back', 'token' => '0123456789abcdef'] + bui_marker($root)));
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check($page['status'] === 200 && array_unique(bui_pages($site)) === [503] && filesize($root . '/_bonumark_stream/app/auth.php') > 0, 'After a stop while files were put back, Admin → Upgrade opens and puts nothing in place, and the other pages wait');
    file_put_contents($root . '/_bonumark_stream/data/upgrade-recovery.json', $marker);
    unlink($root . '/_bonumark_stream/app/.bms-upgrade-notes.php');
    $told = bui_upgrade($site, $owner, $package['zip']);
    bts_check(preg_grep('/^Done: Upgrade complete\. Bonumark Stream moved from v99\.0\.1 to v99\.0\.3\. .* 1 migration\(s\) ran\./', $told) !== [] && $whole($package) === [], 'The same package finishes it, though the version numbers are equal, and every file is as it should be' . (($wrong = $whole($package)) === [] ? '' : ' (' . implode(', ', array_slice($wrong, 0, 8)) . ')'));
    bts_check(count(array_diff($backups(), $before)) === 1, 'One backup was made for both attempts');
    $kept = $root . '/_bonumark_stream/backups/upgrades/' . array_values(array_diff($backups(), $before))[0];
    bts_check(trim((string)file_get_contents($kept . '/VERSION')) === '99.0.1' && str_contains((string)file_get_contents($kept . '/admin/help.php'), '<!-- 99.0.1 -->') && str_starts_with((string)file_get_contents($kept . '/.htaccess'), BUI_ABOVE), 'It holds the software as it was before the first attempt');
});

bts_section('Stopped while it changes the database', static function () use ($site, $root, $later, &$owner, $whole): void {
    $package = $later('99.0.4', "return ['DO SLEEP(3)'];");
    $second = bts_sign_in($site)['cookies'];
    $checked = bui_upload($site, $second, $package['zip']);
    $running = null;
    $stopped = bui_stop_helper($root, $package['zip'], static function () use ($root, $site, &$second, $checked, &$running): bool {
        if ((bui_marker($root)['status'] ?? '') !== 'migration_in_progress') {
            return false;
        }
        // Once the migration runner holds the lock.
        usleep(500000);
        $page = bts_request($site, '/admin/upgrade.php', $second);
        $pressed = bts_request($site, '/admin/upgrade.php', $second, bts_form_fields($checked['body'], 'name="confirm_upgrade"') + ['confirm_upgrade' => '1']);
        $running = [$page['body'], bui_notices(bts_request($site, '/admin/upgrade.php', $second)['body']), $pressed['status']];
        return true;
    });
    bts_check($stopped && str_contains((string)($running[0] ?? ''), '<h2>An upgrade is running now.</h2>'), 'While it runs, Admin → Upgrade in another browser says so');
    bts_check(preg_grep('/^Needs attention: Another upgrade or database migration is running\. Wait until it has finished, then try again\. Nothing was changed\.$/', (array)($running[1] ?? [])) !== [], 'Run Upgrade there is refused, and changes nothing');
    bts_check((bui_marker($root)['status'] ?? '') === 'migration_in_progress' && trim((string)file_get_contents($root . '/VERSION')) === '99.0.4', 'It was stopped in the migration, with its files in place');
    $page = bts_request($site, '/admin/upgrade.php', $owner)['body'];
    bts_check(str_contains($page, 'An upgrade was stopped while it changed the database.') && str_contains($page, 'Upload the same v99.0.4 package again and run it'), 'Admin → Upgrade says so, and to run the same package again');
    $told = bui_upgrade($site, $owner, $package['zip']);
    bts_check(preg_grep('/^Done: Upgrade complete\. Bonumark Stream moved from v99\.0\.3 to v99\.0\.4\. .* 1 migration\(s\) ran\./', $told) !== [] && $whole($package) === [], 'The same package finishes the upgrade' . (($wrong = $whole($package)) === [] ? '' : ' (' . implode(', ', array_slice($wrong, 0, 8)) . ')'));
});

bts_section('A file that can be neither replaced nor put back', static function () use ($site, $root, $later, &$owner, $whole, $backups): void {
    $package = $later('99.0.41', "return ['DO 0'];", true);
    $before = $backups();
    $form = bts_form_fields(bui_upload($site, $owner, $package['zip'])['body'], 'name="confirm_upgrade"') + ['confirm_upgrade' => '1'];
    $running = bts_send($site, '/admin/upgrade.php', $owner, $form);
    // While the upgrade waits for requests that began on the old files, a
    // folder takes the place of one of them.
    $placing = bui_until(static fn(): bool => (bui_marker($root)['step'] ?? '') === 'placing');
    rename($root . '/admin/help.php', $root . '/admin/help-away.php');
    mkdir($root . '/admin/help.php/taken', 0755, true);
    $run = bts_answer($running);
    clearstatcache();
    $page = bts_request($site, '/admin/upgrade.php', $owner)['body'];
    $told = bui_notices($page)[0] ?? '';
    bts_check($placing && $run['status'] === 302 && str_starts_with($told, 'Needs attention: Upgrade failed before database migration began, and 1 file(s) could not be put back: admin/help.php. The site may hold files of both versions. Upload the same package again and run it: it goes on from there.'),
        'The owner is told which file could not be put back, and to run the same package again' . (str_contains($told, 'help.php') ? '' : ' (' . $told . ')'));
    $app = array_filter(glob($root . '/_bonumark_stream/app/*.php') ?: [], static fn(string $file): bool => str_contains((string)file_get_contents($file), '// 99.0.41'));
    bts_check($app === [] && trim((string)file_get_contents($root . '/VERSION')) === '99.0.4' && is_file($root . '/docs/THEMING.md') === false && bui_waiting($root) === [], 'Every other file is back as it was');
    bts_check((bui_marker($root)['status'] ?? '') === 'recovery_required' && (bui_marker($root)['phase'] ?? '') === 'software_copy' && str_contains($page, '<h2>An upgrade was stopped and must be run again.</h2>') && array_unique(bui_pages($site)) === [200], 'The marker stays, and the pages open');
    bts_remove_tree($root . '/admin/help.php');
    unlink($root . '/admin/help-away.php');
    $told = bui_upgrade($site, $owner, $package['zip']);
    bts_check(preg_grep('/^Done: Upgrade complete\. Bonumark Stream moved from v99\.0\.4 to v99\.0\.41\./', $told) !== [] && $whole($package) === [] && count(array_diff($backups(), $before)) === 1, 'With the folder gone, the same package finishes the upgrade, with the backup the first attempt made' . (($wrong = $whole($package)) === [] ? '' : ' (' . implode(', ', array_slice($wrong, 0, 8)) . ')'));
});

bts_section('Run Upgrade sent twice, and a browser that is gone', static function () use ($site, $root, $later, &$owner, $whole): void {
    $package = $later('99.0.50');
    file_put_contents($root . '/CLAUDE.md', "A file the finishing step removes\n");
    $form = bts_form_fields(bui_upload($site, $owner, $package['zip'])['body'], 'name="confirm_upgrade"') + ['confirm_upgrade' => '1'];
    $first = bts_send($site, '/admin/upgrade.php', $owner, $form);
    usleep(60000);
    $second = bts_answer(bts_send($site, '/admin/upgrade.php', $owner, $form));
    bts_answer($first);
    for ($step = 0; $second['status'] >= 300 && $second['status'] < 400 && $step < 6; $step++) {
        $second = bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $second['location']), $owner);
    }
    $told = bui_notices($second['body']);
    bts_check(preg_grep('/^Done: Upgrade complete\. Bonumark Stream moved from v99\.0\.41 to v99\.0\.50\./', $told) !== [] && preg_grep('/expired/', $told) === [], 'Sent twice, the second answer leads to the finished upgrade, and says nothing of an expired one');
    bts_check(!file_exists($root . '/CLAUDE.md') && $whole($package) === [] && !file_exists($root . '/_bonumark_stream/data/upgrade-finish.json'), 'The finishing step has run, once');
    $record = $root . '/_bonumark_stream/data/upgrade-finish.json';
    file_put_contents($record, '{"to": "99.0');
    bts_check(bts_request($site, '/admin/', $owner)['status'] === 200, 'A damaged record of a waiting step keeps no one out of Admin');
    file_put_contents($record, json_encode(['from' => '99.0.41', 'to' => '99.0.50', 'backup' => '']));
    $tries = bts_run($site, "require_once bms_root_path('app/upgrader.php'); \$tries = []; for (\$i = 0; \$i < 3; \$i++) { bms_upgrade_try_waiting_finish(); \$tries[] = bms_upgrade_waiting_finish()['tries'] ?? null; } bts_out(\$tries);");
    bts_check($tries === [1, 2, null], 'A step that is stopped waits for the next visit, but for its third try, so one that always fails keeps no one out either');
    // A finishing step ended by a PHP error, in the browser that began it.
    $mail = (string)file_get_contents($root . '/_bonumark_stream/app/mail.php');
    file_put_contents($root . '/_bonumark_stream/app/mail.php', str_replace("function bms_mail_protect_stored_smtp_password(): string\n{\n", "function bms_mail_protect_stored_smtp_password(): string\n{\n    trigger_error('Stopped here', E_USER_ERROR);\n", $mail, $broken));
    file_put_contents($root . '/CLAUDE.md', "A file the finishing step removes\n");
    file_put_contents($record, json_encode(['from' => '99.0.41', 'to' => '99.0.50', 'backup' => '']));
    $ended = bts_request($site, '/admin/upgrade.php?post_upgrade=1', $owner)['status'];
    file_put_contents($root . '/_bonumark_stream/app/mail.php', $mail);
    $next = bts_request($site, '/admin/', $owner);
    bts_request($site, '/admin/upgrade.php?post_upgrade=1', $owner);
    bts_check($broken === 1 && $ended === 500 && $next['status'] === 302 && str_ends_with($next['location'], '/admin/upgrade.php?post_upgrade=1') && !file_exists($root . '/CLAUDE.md') && !file_exists($record) && bts_request($site, '/admin/', $owner)['status'] === 200, 'One that a PHP error ended runs again in the same browser');
    $again = bts_request($site, '/admin/upgrade.php', $owner, $form);
    bts_check($again['status'] === 302 && in_array('Note: Bonumark Stream v99.0.50 is installed already. Nothing was changed.', bui_notices(bts_request($site, '/admin/upgrade.php', $owner)['body']), true), 'Sent once more after that, it says that the version is installed already');
    $unknown = bts_request($site, '/admin/upgrade.php', $owner, ['package_version' => '99.9.9'] + $form);
    bts_check($unknown['status'] === 302 && in_array('Warning: Upgrade confirmation expired. Upload the Bonumark Stream release ZIP again.', bui_notices(bts_request($site, '/admin/upgrade.php', $owner)['body']), true), 'Expired is what it says of a package that was not installed');

    $package = $later('99.0.60');
    file_put_contents($root . '/CLAUDE.md', "A file the finishing step removes\n");
    $form = bts_form_fields(bui_upload($site, $owner, $package['zip'])['body'], 'name="confirm_upgrade"') + ['confirm_upgrade' => '1'];
    $gone = bts_send($site, '/admin/upgrade.php', $owner, $form);
    bui_until(static fn(): bool => bui_marker($root) !== []);
    fclose($gone);
    bts_check(bui_until(static fn(): bool => is_file($root . '/_bonumark_stream/data/upgrade-finish.json') && bui_marker($root) === []), 'The upgrade goes on when the browser that ran it is gone');
    $elsewhere = bts_sign_in($site)['cookies'];
    $dashboard = bts_request($site, '/admin/', $elsewhere);
    bts_check($dashboard['status'] === 302 && str_ends_with($dashboard['location'], '/admin/upgrade.php?post_upgrade=1'), 'The owner\'s next visit to Admin, in any browser, goes to the finishing step');
    bts_request($site, '/admin/upgrade.php?post_upgrade=1', $elsewhere);
    $dashboard = bts_request($site, '/admin/', $elsewhere);
    bts_check($dashboard['status'] === 200 && preg_grep('/^Done: Upgrade complete\. Bonumark Stream moved from v99\.0\.50 to v99\.0\.60\./', bui_notices($dashboard['body'])) !== [] && !file_exists($root . '/CLAUDE.md') && $whole($package) === [], 'It says that the upgrade is complete, and the finishing step has run');
});

bts_section('System Check\'s Package integrity', static function () use ($site, $root, &$owner): void {
    $row = static fn(): string => bui_check_row(bts_request($site, '/admin/system-check.php', $owner)['body'], 'Package integrity');
    $clean = $row();
    bts_check(preg_match('/^WARN Package integrity All \d{3} files of this release are in place and as it ships them\. In its folders are files no release shipped, which upgrades keep as yours: admin\/my-notes\.php and assets\/my-logo\.svg\. Delete any you did not put there\.$/', $clean) === 1, 'It compares every file with the release, takes the owner\'s lines in .htaccess for what they are, and warns of a script no release shipped' . ' (' . substr($clean, 0, 200) . ')');
    rename($root . '/admin/my-notes.php', $root . '/admin/my-notes.txt');
    bts_check(str_starts_with($row(), 'PASS Package integrity ') && str_contains($row(), 'admin/my-notes.txt'), 'A file of the owner\'s that can\'t run is named, without a warning');
    rename($root . '/admin/my-notes.txt', $root . '/admin/my-notes.php');
    $theme = (string)file_get_contents($root . '/_bonumark_stream/app/themes.php');
    file_put_contents($root . '/docs/THEMING.md', "Left over\n");
    unlink($root . '/LICENSE');
    file_put_contents($root . '/_bonumark_stream/app/themes.php', $theme . "\n// Cut or changed\n");
    file_put_contents($root . '/docs/HISTORY.md', "A file v0.7.2 shipped\n");
    $damaged = $row();
    bts_check(str_starts_with($damaged, 'FAIL Package integrity 1 of the release\'s ') && str_contains($damaged, ' files is not as this release ships it: _bonumark_stream/app/themes.php.') && str_contains($damaged, ' files is missing: LICENSE.') && str_contains($damaged, 'Copy them from this release\'s ZIP, bonumark-stream-v99.0.60.zip') && str_contains($damaged, 'Left over from an earlier release, to delete: docs/HISTORY.md.'),
        'It names a changed file, a missing one and one an earlier release left, and says how to put them right');
    bts_check(!str_contains(bts_request($site, '/admin/tools.php', $owner)['body'], 'Package integrity'), 'Only System Check reads every file, not the System overview');
    unlink($root . '/docs/HISTORY.md');
    unlink($root . '/docs/THEMING.md');
    file_put_contents($root . '/_bonumark_stream/app/themes.php', $theme);
    copy($GLOBALS['same']['root'] . '/LICENSE', $root . '/LICENSE');
});

bts_section('The owner-run script after a stop among the files', static function () use ($site, $root, $later, $whole, $backups): void {
    $allowRoot = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['--allow-root'] : [];
    $helper = static fn(string $zip, string ...$options): array => bts_capture(array_merge([PHP_BINARY, $root . '/scripts/deploy-update.php'], $options, $allowRoot, [$zip]), null, 300, null, $root);
    file_put_contents($root . '/assets/our-name.txt', "The owner's.\n");
    $before = $backups();
    $package = $later('99.0.65');
    $stopped = bui_stop_helper($root, $package['zip'], static fn(): bool => (bui_marker($root)['step'] ?? '') === 'placing');
    $waiting = bui_waiting($root);
    $help = array_values(array_filter($waiting, static fn(string $copy): bool => str_ends_with($copy, '-help.php')));
    rename($help[0], $root . '/admin/help.php');
    $check = $helper($package['zip'], '--check');
    bts_check($stopped && $check['status'] === 1 && str_contains($check['stderr'], 'If none is running, run the same package again, without --check: it goes on from there. Nothing was changed.') && count(bui_waiting($root)) === count($waiting) - 1, 'With --check it says that an upgrade was stopped, and changes nothing');
    // While it waits here, another process holds the lock, as an upgrade that runs does, and then ends.
    $marker = $root . '/_bonumark_stream/data/upgrade-recovery.json';
    $holder = proc_open([PHP_BINARY, '-r', '$lock = fopen($argv[1], "r"); flock($lock, LOCK_EX); echo "held\n"; usleep(800000); rename($argv[2], $argv[2] . "-away");', $root . '/_bonumark_stream/tmp/migration.lock', $marker], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    $run = $helper($package['zip'], '--yes', '--confirm-db-backup');
    proc_close($holder);
    rename($marker . '-away', $marker);
    bts_check($run['status'] === 1 && $run['stdout'] === '' && str_starts_with($run['stderr'], 'Another upgrade was running and changing the site\'s files.') && count(bui_waiting($root)) === count($waiting) - 1, 'Run while another upgrade puts its files in place, it waits, says so, and changes nothing');
    chmod($marker, 0664);
    $run = bts_capture(array_merge(['sh', '-c', 'umask 077; exec "$0" "$@"', PHP_BINARY, $root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup'], $allowRoot, [$package['zip']]), null, 300, null, $root);
    clearstatcache();
    bts_check((fileperms($marker) & 0777) === 0664, 'The marker it writes keeps its rights, whatever the umask, so Admin goes on reading it');
    bts_check($run['status'] === 1 && $run['stderr'] === '' && str_ends_with($run['stdout'], "The rest of them are in place now.\nRun the same command again to finish the upgrade.\n") && bui_waiting($root) === [] && trim((string)file_get_contents($root . '/VERSION')) === '99.0.65' && (bui_marker($root)['status'] ?? '') === 'recovery_required' && array_unique(bui_pages($site)) === [200],
        'Without it, the rest of the files are put in place, so the site holds one release\'s, and it says to run it again');
    $other = $later('99.0.65', "return ['DO 0'];", false, ['assets/our-name.txt' => "The release's.\n"]);
    $run = $helper($other['zip'], '--yes', '--confirm-db-backup', '--accept-different-recovery-package');
    $made = array_values(array_diff($backups(), $before));
    bts_check($run['status'] === 0 && $whole($other) === [] && count($made) === 1, 'Run again, here with another package of that version, it finishes the upgrade with the backup the first attempt made' . ($run['status'] === 0 ? '' : ': ' . substr($run['stdout'] . $run['stderr'], -400)));
    bts_check((string)file_get_contents($root . '/assets/our-name.txt') === "The release's.\n" && (string)@file_get_contents($root . '/_bonumark_stream/backups/upgrades/' . $made[0] . '/assets/our-name.txt') === "The owner's.\n", 'The owner\'s file whose name only that package brings is in the backup');
    unlink($root . '/assets/our-name.txt');
});

bts_section('Links in the software\'s folders', static function () use ($site, $root, $later, &$owner, $whole, $backups): void {
    $allowRoot = function_exists('posix_geteuid') && posix_geteuid() === 0 ? ['--allow-root'] : [];
    $away = bts_temp_dir('links');
    mkdir($away . '/films/deep', 0755, true);
    file_put_contents($away . '/films/big.bin', str_repeat('x', 300000));
    file_put_contents($away . '/films/deep/more.bin', 'x');
    // The owner's own: a link to films, one to the site itself, and one in a folder of the owner's.
    symlink($away . '/films', $root . '/assets/films');
    symlink($root, $root . '/docs/site');
    mkdir($root . '/assets/mine');
    symlink($root . '/assets', $root . '/assets/mine/up');
    // A folder releases ship, moved away with a link in its place, and things of the owner's in it.
    rename($root . '/docs/server', $away . '/server');
    symlink($away . '/server', $root . '/docs/server');
    file_put_contents($away . '/server/our-own.bin', str_repeat('y', 300000));
    symlink($away, $away . '/server/back');
    $shipped = array_map('basename', array_filter(glob($away . '/server/*') ?: [], 'is_file'));
    $shipped = array_values(array_diff($shipped, ['our-own.bin']));
    sort($shipped);
    // Links to files, one of them in a custom theme.
    symlink($away . '/films/big.bin', $root . '/assets/film.bin');
    mkdir($root . '/assets/themes/mine');
    symlink($away . '/films/big.bin', $root . '/assets/themes/mine/film.bin');
    $links = ['assets/films', 'docs/site', 'assets/mine/up', 'docs/server', 'assets/film.bin', 'assets/themes/mine/film.bin'];
    foreach (['Admin → Upgrade' => '99.0.66', 'The owner-run script' => '99.0.67'] as $way => $number) {
        $before = $backups();
        $package = $later($number);
        if ($way === 'Admin → Upgrade') {
            $said = implode(' ', bui_upgrade($site, $owner, $package['zip']));
        } else {
            $run = bts_capture(array_merge([PHP_BINARY, $root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup'], $allowRoot, [$package['zip']]), null, 300, null, $root);
            $said = $run['stdout'] . $run['stderr'];
        }
        $made = array_values(array_diff($backups(), $before));
        $backup = $root . '/_bonumark_stream/backups/upgrades/' . ($made[0] ?? 'none');
        bts_check(count($made) === 1 && $whole($package) === [], $way . ' upgrades a site with links to folders in it' . ($whole($package) === [] ? '' : ': ' . substr($said, -400)));
        $kept = array_map('basename', glob($backup . '/docs/server/*') ?: []);
        sort($kept);
        bts_check($kept === $shipped && $shipped !== [] && !is_link($backup . '/docs/server'), 'Its backup holds the files the release ships behind such a link, and no others (' . bts_show($kept) . ')');
        bts_check(!file_exists($backup . '/assets/films') && !file_exists($backup . '/docs/site') && !file_exists($backup . '/assets/mine') && is_file($backup . '/docs/ARCHITECTURE.md') && is_file($backup . '/assets/style.css'), 'It holds nothing of what the owner\'s own links lead to');
        bts_check(!file_exists($backup . '/assets/film.bin') && !file_exists($backup . '/assets/themes/mine/film.bin'), 'Nor what the owner\'s links to files lead to');
        $own = json_decode((string)@file_get_contents($backup . '/own-files.json'), true);
        bts_check(is_array($own) && array_diff(['assets/film.bin', 'assets/themes/mine/film.bin'], $own) === [], 'own-files.json names those links');
        bts_check(array_filter($links, static fn(string $link): bool => !is_link($root . '/' . $link)) === [] && is_file($away . '/films/big.bin') && is_file($away . '/server/our-own.bin'), 'The links and what they lead to stay');
    }
    // A file releases ship that is a link: Admin and the script refuse to
    // upgrade such a site, so the backup is made here.
    rename($root . '/docs/MARKDOWN.md', $away . '/MARKDOWN.md');
    symlink($away . '/MARKDOWN.md', $root . '/docs/MARKDOWN.md');
    $backup = (string)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/upgrader.php'; \$to = bms_upgrade_create_backup_folder(); bms_upgrade_make_backup(['docs', 'assets'], [], \$to, bms_public_path(), '1', '2'); bts_out(\$to);");
    bts_check(is_file($backup . '/docs/MARKDOWN.md') && !is_link($backup . '/docs/MARKDOWN.md') && md5_file($backup . '/docs/MARKDOWN.md') === md5_file($away . '/MARKDOWN.md') && !file_exists($backup . '/assets/film.bin'), 'A backup holds a shipped file that is a link by its content');
    unlink($root . '/docs/MARKDOWN.md');
    rename($away . '/MARKDOWN.md', $root . '/docs/MARKDOWN.md');

    // An upgrade that can't put its files in place puts everything back, the links included.
    $files = static function () use ($root): array {
        $found = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = substr($file->getPathname(), strlen($root) + 1);
            if (preg_match('#^_bonumark_stream/(tmp|data|backups)/|^http\\.log$#', $name) !== 1) {
                $found[$name] = $file->isLink() ? 'to ' . readlink($file->getPathname()) : md5_file($file->getPathname());
            }
        }
        ksort($found);
        return $found;
    };
    // A new file of the release whose place a folder has taken once the copies are made.
    $was = $files();
    $guide = (string)file_get_contents($away . '/server/NGINX.md');
    $behind = static fn(): array => array_map('basename', glob($away . '/server/.bms-upgrade-*') ?: []);
    $package = $later('99.0.68', "return ['DO 0'];", false, ['docs/zz-taken.txt' => 'new', 'docs/server/NGINX.md' => 'A guide of another release.']);
    $process = bts_start(array_merge([PHP_BINARY, $root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup'], $allowRoot, [$package['zip']]), $log = bts_temp_file('fails', '.log'), $root);
    $taken = bui_until(static fn(): bool => (bui_marker($root)['step'] ?? '') === 'placing');
    mkdir($root . '/docs/zz-taken.txt');
    bui_until(static fn(): bool => !proc_get_status($process)['running'], 60);
    bts_stop($process);
    rmdir($root . '/docs/zz-taken.txt');
    clearstatcache();
    $said = (string)file_get_contents($log);
    $now = $files();
    bts_check($taken && str_contains($said, 'restored only the software changed') && $now === $was, 'An upgrade that fails puts every file back, and the owner\'s links are untouched' . ($now === $was ? '' : ': ' . bts_show(array_slice(array_diff_assoc($now, $was) + array_diff_assoc($was, $now), 0, 5)) . substr($said, -300)));
    bts_check_same([$behind(), file_get_contents($away . '/server/NGINX.md') === $guide], [[], true], 'It leaves no copy behind the linked folder, and the file there is as it was:');
    // One that is stopped while it puts its files in place: the next page puts
    // the rest there, behind the link too. The same package then finishes it.
    $package = $later('99.0.68', "return ['DO 0'];", false, ['docs/server/NGINX.md' => 'The guide of 99.0.68.']);
    $stopped = bui_stop_helper($root, $package['zip'], static fn(): bool => (bui_marker($root)['step'] ?? '') === 'placing');
    $waited = $behind();
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check($stopped && count($waited) === 1 && $behind() === [] && file_get_contents($away . '/server/NGINX.md') === 'The guide of 99.0.68.' && bui_waiting($root) === [], 'Stopped while it puts its files in place, the next page puts the one behind the link there too (' . bts_show([$waited, $behind(), $page['status']]) . ')');
    bui_upgrade($site, $owner, $package['zip']);
    bts_check($whole($package) === [] && $behind() === [], 'The same package finishes it');
    // One that is stopped while it makes the copies.
    $package = $later('99.0.69', "return ['DO 0'];", true, ['docs/server/NGINX.md' => 'The guide of 99.0.69.']);
    $stopped = bui_stop_helper($root, $package['zip'], static fn(): bool => $behind() !== []);
    $waited = $behind();
    bui_upgrade($site, $owner, $package['zip']);
    bts_check($stopped && count($waited) === 1 && $behind() === [] && $whole($package) === [] && file_get_contents($away . '/server/NGINX.md') === 'The guide of 99.0.69.', 'Stopped while it makes its copies, and run again, it leaves none of the first ones there');
    foreach ($links as $link) {
        unlink($root . '/' . $link);
    }
    rmdir($root . '/assets/mine');
    rmdir($root . '/assets/themes/mine');
    unlink($away . '/server/back');
    unlink($away . '/server/our-own.bin');
    rename($away . '/server', $root . '/docs/server');
});

bts_section('A strict umask, and what is in an upgrade\'s way', static function () use ($site, $root, $later, $whole): void {
    $allowRoot = function_exists('posix_geteuid') && posix_geteuid() === 0 ? '--allow-root' : '';
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/_bonumark_stream/app', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        chmod($item->getPathname(), $item->isDir() ? 0750 : 0640);
    }
    $package = $later('99.0.70');
    unlink($root . '/_bonumark_stream/tmp/migration.lock');
    unlink($root . '/admin/help.php');
    bts_remove_tree($root . '/_bonumark_stream/app/interrupted');
    $modes = static fn(string $relative): int => (clearstatcache() ?? 0) + (fileperms($root . '/' . $relative) & 0777);
    $adminMode = $modes('admin/index.php');
    $run = bts_capture(['sh', '-c', 'umask 077; exec "$0" "$@"', PHP_BINARY, $root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup', ...array_filter([$allowRoot]), $package['zip']], null, 300, null, $root);
    bts_check($run['status'] === 0 && $whole($package) === [], 'The owner-run helper upgrades the site under umask 077' . ($run['status'] === 0 ? '' : ': ' . substr($run['stdout'] . $run['stderr'], -400)));
    bts_check($modes('admin/help.php') === $adminMode && $modes('_bonumark_stream/app/interrupted') === 0750 && $modes('_bonumark_stream/app/interrupted/added.php') === 0640, 'New files and folders have the rights of those beside them, whatever the umask');
    bts_check(($modes('_bonumark_stream/tmp/migration.lock') & 0444) === 0444, 'Other accounts may read the lock file it made, so they can take the lock after it');
    $next = $later('99.0.80');
    rename($root . '/docs/server', $root . '/docs/server-away');
    touch($root . '/docs/server');
    mkdir($root . '/admin/theme-details.php.away');
    rename($root . '/admin/theme-details.php', $root . '/admin/theme-details.php.away/file');
    mkdir($root . '/admin/theme-details.php');
    $check = bts_capture([PHP_BINARY, $root . '/scripts/deploy-update.php', '--check', ...array_filter([$allowRoot]), $next['zip']], null, 300, null, $root);
    bts_check($check['status'] === 1 && str_contains($check['stderr'], "BLOCKED: docs/server: The release has a folder where the site has a file.\n") && str_contains($check['stderr'], "BLOCKED: admin/theme-details.php: The release has a file where the site has a folder.\n") && str_contains($check['stderr'], 'Nothing was changed.'), '--check names everything in the way, not only the first of it');
    unlink($root . '/docs/server');
    rename($root . '/docs/server-away', $root . '/docs/server');
    rmdir($root . '/admin/theme-details.php');
    rename($root . '/admin/theme-details.php.away/file', $root . '/admin/theme-details.php');
    rmdir($root . '/admin/theme-details.php.away');
    if ($allowRoot === '') {
        chmod($root . '/_bonumark_stream/tmp/migration.lock', 0444);
        $check = bts_capture([PHP_BINARY, $root . '/scripts/deploy-update.php', '--yes', '--confirm-db-backup', $next['zip']], null, 300, null, $root);
        bts_check($check['status'] === 0 && $whole($next) === [], 'A lock file this account may only read does not stop an upgrade');
    } else {
        bts_skip('A lock file this account may only read does not stop an upgrade', 'root may write any file.');
    }
    file_put_contents($root . '/_bonumark_stream/app/mine.php', "<?php\n");
    $check = bts_capture([PHP_BINARY, $root . '/scripts/deployment-check.php'], null, 300, null, $root);
    bts_check($check['status'] === 0 && str_contains($check['stdout'], 'kept by upgrades as yours: _bonumark_stream/app/mine.php, admin/my-notes.php, assets/my-logo.svg.'), 'The deployment check passes with files of the owner\'s in place, and names each');
    // Folders only another account may open, as an export's working folder is.
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        bts_skip('A folder this account can\'t read is passed over and named', 'root may read any folder.');
    } else {
        // The last can be listed and not entered (Work 89).
        $closed = ['_bonumark_stream/tmp/upgrades/20261201-101010-1a2b3c4d', 'docs/closed', 'docs/listed'];
        foreach ($closed as $folder) {
            mkdir($root . '/' . $folder, 0700, true);
            file_put_contents($root . '/' . $folder . '/x.txt', 'x');
            chmod($root . '/' . $folder, $folder === 'docs/listed' ? 0600 : 0);
        }
        $check = bts_capture([PHP_BINARY, $root . '/scripts/deployment-check.php'], null, 300, null, $root);
        bts_check($check['status'] === 0 && $check['stderr'] === '' && str_contains($check['stdout'], "NOTE: Folders this account can't read were passed over, so files in them are not checked: " . implode(', ', $closed) . '.') && str_contains($check['stdout'], '_bonumark_stream/app/mine.php') && str_contains($check['stdout'], 'Deployment check passed.'), 'A folder this account can\'t read is passed over and named, and the check goes on and passes');
        $help = file_get_contents($root . '/admin/help.php');
        file_put_contents($root . '/admin/help.php', 'cut');
        $check = bts_capture([PHP_BINARY, $root . '/scripts/deployment-check.php'], null, 300, null, $root);
        bts_check($check['status'] === 1 && str_contains($check['stderr'], 'admin/help.php'), 'It still fails for a changed file of the release');
        file_put_contents($root . '/admin/help.php', $help);
        foreach ($closed as $folder) {
            chmod($root . '/' . $folder, 0700);
            unlink($root . '/' . $folder . '/x.txt');
            rmdir($root . '/' . $folder);
        }
    }
    unlink($root . '/_bonumark_stream/app/mine.php');
    // A page that looks at the lock can hold it as the upgrade hands over to the migrations.
    $holder = proc_open([PHP_BINARY, '-r', '$lock = fopen($argv[1], "r"); flock($lock, LOCK_EX); echo "held\n"; usleep(600000);', $root . '/_bonumark_stream/tmp/migration.lock'], [1 => ['pipe', 'w']], $pipes);
    fgets($pipes[1]);
    bts_check(bts_run($site, "require_once bms_root_path('app/upgrader.php'); bts_out(bms_upgrade_run_migrations('99.0.70'));") === [], 'A lock that is held for a moment does not stop the migrations');
    proc_close($holder);
    $space = bts_run($site, "require_once bms_root_path('app/upgrader.php'); try { bms_upgrade_require_space(PHP_INT_MAX); bts_out(''); } catch (RuntimeException \$e) { bts_out(\$e->getMessage()); }");
    bts_check(preg_match('/^There is too little free disk space for this upgrade\. It needs about \d+ MB, and the server has \d+ MB\. Free some space, then try again\. Nothing was changed\.$/', (string)$space) === 1, 'An upgrade that needs more disk space than there is names both');
});
bts_site_stop($site);

bts_section('A disk that fills while the new files are put in place', static function () use ($same, $serverIni, $later, $rules): void {
    // From that moment on, no other file of the site's upgrader can be written.
    $site = bts_site_start(['source' => $same['root'], 'php_ini' => $serverIni]);
    $root = bts_site($site)['root'];
    file_put_contents($root . '/.htaccess', $rules);
    $full = $root . '/_bonumark_stream/tmp/full';
    $upgrader = $root . '/_bonumark_stream/app/upgrader.php';
    $fill = static function () use ($upgrader): void {
        $code = (string)file_get_contents($upgrader);
        $is = "(is_file(bms_root_path('tmp/full')) || (preg_match('/\"step\": \"placing\"/', (string)@file_get_contents(bms_upgrade_marker_path())) === 1 && touch(bms_root_path('tmp/full'))))";
        $code = str_replace(['return @file_put_contents($path, $contents) === strlen($contents);', '|| @file_put_contents($temporary, $contents) !== strlen($contents)'], ["return !{$is} && @file_put_contents(\$path, \$contents) === strlen(\$contents);", "|| {$is} || @file_put_contents(\$temporary, \$contents) !== strlen(\$contents)"], $code, $replaced);
        bts_expect($replaced === 1, 'The disk can fill');
        file_put_contents($upgrader, $code);
    };
    $owner = bts_sign_in($site)['cookies'];
    $fill();
    $package = $later('99.0.90');
    $said = implode(' ', bui_upgrade($site, $owner, $package['zip']));
    clearstatcache();
    bts_check(is_file($full) && bui_pages($site) === [200, 200, 200, 200, 200] && trim((string)file_get_contents($root . '/VERSION')) === '99.0.90' && bui_marker($root) === [] && str_contains($said, 'Upgrade complete.'), 'The upgrade goes on without room for another file, and the site answers (' . bts_show([bui_pages($site), bui_marker($root)]) . ' ' . substr($said, 0, 200) . ')');
    // The database has no room either: it stops there.
    @unlink($full);
    $fill();
    $package = $later('99.0.91', "return ['DELETE FROM `{{prefix}}has_room`'];");
    $said = implode(' ', bui_upgrade($site, $owner, $package['zip']));
    bts_check(bui_pages($site) === [200, 200, 200, 200, 200] && (bui_marker($root)['status'] ?? '') === 'recovery_required', 'One that stops at the database leaves a site that answers, and the note that it stopped');
    bts_check(str_contains($said, 'stopped after the database migration phase began.') && str_contains($said, 'The server\'s disk is full, or your hosting account has used all of its space. Free some first.'), 'It names the disk (' . $said . ')');
    @unlink($full);
    $page = bts_request($site, '/admin/upgrade.php', $owner)['body'];
    bts_check(!str_contains($page, 'disk is full') && str_contains(html_entity_decode($page, ENT_QUOTES), 'If it stops there again, the reason is in the server\'s PHP error log.'), 'With room again, Upgrade names the disk no more');
    bts_pdo()->exec('CREATE TABLE `' . bts_site($site)['prefix'] . 'has_room` (id INT)');
    $said = implode(' ', bui_upgrade($site, $owner, $package['zip']));
    bts_check(str_contains($said, 'Upgrade complete.') && bui_marker($root) === [] && bui_pages($site) === [200, 200, 200, 200, 200], 'The same package finishes the upgrade then');
    bts_site_stop($site);
});

bts_section('Finishing an upgrade an earlier version\'s upgrader ran', static function () use ($same, $serverIni, $rules): void {
    $hook = bts_temp_file('hook', '.php');
    // Stands in for a server that can't work with what .htaccess holds.
    file_put_contents($hook, '<?php $bui = (string)@file_get_contents($_SERVER["DOCUMENT_ROOT"] . "/.htaccess"); if (str_contains($bui, "NeedsAPassword")) { http_response_code(401); exit("Unauthorized"); } if (str_contains($bui, "AnswersLate")) { sleep(5); } if (str_contains($bui, "FailsOnce") && @rmdir($_SERVER["DOCUMENT_ROOT"] . "/fails-once")) { http_response_code(500); exit("Internal Server Error"); } if (str_contains($bui, "ClosedForNow")) { http_response_code(503); exit("Back soon"); } if (str_contains($bui, "BreaksTheSite") || (is_file($_SERVER["DOCUMENT_ROOT"] . "/new-rules-fail") && !str_contains($bui, "sitemap_xsl"))) { http_response_code(500); exit("Internal Server Error"); }');
    $site = bts_site_start(['source' => $same['root'], 'php_ini' => $serverIni, 'request_hook' => $hook]);
    $root = bts_site($site)['root'];
    $upgrades = $root . '/_bonumark_stream/backups/upgrades';
    $finish = static function (string $old, array $removed = []) use ($site, $root, $upgrades, $rules): array {
        static $number = 0;
        $backup = sprintf('%s/20260101-1200%02d-000000', $upgrades, ++$number);
        mkdir($backup . '/_bonumark_stream', 0755, true);
        file_put_contents($backup . '/UPGRADE.txt', "Bonumark Stream upgrade\n");
        file_put_contents($backup . '/.htaccess', $old);
        file_put_contents($backup . '/_bonumark_stream/RELEASE-MANIFEST.json', json_encode(['files' => [['path' => 'scripts/an-old-tool.php', 'sha256' => str_repeat('a', 64)]]]));
        foreach ($removed as $relative) {
            is_dir(dirname($backup . '/_removed-software/' . $relative)) || mkdir(dirname($backup . '/_removed-software/' . $relative), 0755, true);
            file_put_contents($backup . '/_removed-software/' . $relative, 'was ' . $relative);
        }
        // As the upgraders up to v0.8.11 leave the site: with the release's file.
        file_put_contents($root . '/.htaccess', $rules);
        $result = (array)bts_run($site, "require_once bms_root_path('app/upgrader.php'); \$result = bms_upgrade_finish_site_files(\$arguments['backup']); bts_out(['result' => \$result, 'notices' => array_column(bms_upgrade_finish_site_files_notices(\$result), 'message')]);", ['backup' => $backup]);
        return $result + ['file' => (string)file_get_contents($root . '/.htaccess'), 'backup' => basename($backup)];
    };
    $earlier = glob($root . '/_bonumark_stream/app/server-rules/earlier/root-v*.htaccess') ?: [];
    $wrong = [];
    foreach (array_merge($earlier, [$root . '/_bonumark_stream/app/server-rules/root.htaccess']) as $copy) {
        $old = (string)file_get_contents($copy);
        foreach (['above and below' => [BUI_ABOVE, BUI_BELOW], 'above' => [BUI_ABOVE, ''], 'below' => ['', BUI_BELOW]] as $where => [$above, $below]) {
            if ($finish($above . $old . $below)['file'] !== $above . $rules . $below) {
                $wrong[] = basename($copy) . ' ' . $where;
            }
        }
    }
    bts_check(count($earlier) === 5 && $wrong === [], 'The owner\'s lines above and below come back around this release\'s rules, from the .htaccess of every release since v0.5.0' . ($wrong === [] ? '' : ' (not: ' . implode(', ', $wrong) . ')'));
    $old = (string)file_get_contents($root . '/_bonumark_stream/app/server-rules/earlier/root-v0.8.6.htaccess');
    $plain = $finish(str_replace("\n", "\r\n", $old));
    bts_check($plain['file'] === $rules && preg_grep('/htaccess/', $plain['notices']) === [], 'A file the owner had not changed, but for its line endings, needs no word');
    $windows = $finish(str_replace("\n", "\r\n", BUI_ABOVE . $old));
    bts_check($windows['file'] === str_replace("\n", "\r\n", BUI_ABOVE) . $rules, 'Lines with Windows line endings come back as they were');

    $inside = $finish(BUI_ABOVE . str_replace("  RewriteEngine On\n", "  RewriteEngine On\n  RewriteRule ^inside$ /elsewhere [R]\n", str_replace("DirectoryIndex index.php index.html\n", '', $old)));
    bts_check($inside['file'] === BUI_ABOVE . $rules
        && in_array('Lines changed inside Bonumark Stream\'s own rules in the main .htaccess were not put back: RewriteRule ^inside$ /elsewhere [R]. The file as it was is .htaccess in _bonumark_stream/backups/upgrades/' . $inside['backup'] . '. Put lines of your own above or below Bonumark Stream\'s rules, where upgrades keep them.', $inside['notices'], true)
        && in_array('Lines that had been taken out of Bonumark Stream\'s own rules in the main .htaccess are back: DirectoryIndex index.php index.html. The file as it was is .htaccess in _bonumark_stream/backups/upgrades/' . $inside['backup'] . '.', $inside['notices'], true),
        'A line changed inside the rules is not put back; the owner is told which, and where the file as it was is');
    $strange = $finish("RewriteEngine On\nRewriteRule ^ something-else.php\n");
    bts_check($strange['file'] === $rules && str_starts_with($strange['notices'][0] ?? '', 'The main .htaccess was changed so much that your lines could not be told from'), 'A file that holds no release\'s rules is replaced, and the owner is told');

    $closed = $finish("NeedsAPassword\n" . $old);
    bts_check($closed['file'] === "NeedsAPassword\n" . $rules && preg_grep('/^Kept the line you or your host added/', $closed['notices']) !== [], 'Lines that ask for a password come back: a site that answers 401 answers');
    $busy = $finish("AnswersLate\n" . $old);
    bts_check($busy['file'] === "AnswersLate\n" . $rules && preg_grep('/^Kept the line you or your host added/', $busy['notices']) !== [], 'Lines come back where the site answers too late to say anything of them');
    mkdir($root . '/fails-once');
    $passing = $finish("FailsOnce\n" . $old);
    bts_check($passing['file'] === "FailsOnce\n" . $rules && !file_exists($root . '/fails-once'), 'And where one answer is an error that passes');
    $shut = $finish("ClosedForNow\n" . $old);
    bts_check($shut['file'] === "ClosedForNow\n" . $rules, 'And where they close the site for a while, with a 503');
    $breaks = $finish("BreaksTheSite\n" . $old);
    $guest = [];
    bts_check($breaks['file'] === $rules && str_starts_with($breaks['notices'][0] ?? '', 'With the lines you or your host had added to the main .htaccess, the site stopped answering, so this release\'s file is in place without them.') && bts_request($site, '/', $guest)['status'] === 200,
        'Where the site stops answering with the owner\'s lines, this release\'s file goes in alone, and the owner is told');
    // A later upgrader leaves a file with the owner's lines in place for this step.
    touch($root . '/new-rules-fail');
    $backup = $upgrades . '/20260101-120100-000000';
    mkdir($backup . '/_bonumark_stream', 0755, true);
    file_put_contents($backup . '/UPGRADE.txt', '');
    file_put_contents($backup . '/.htaccess', BUI_ABOVE . $old);
    file_put_contents($root . '/.htaccess', BUI_ABOVE . $old);
    $status = bts_run($site, "require_once bms_root_path('app/upgrader.php'); bts_out(bms_upgrade_finish_site_files(\$arguments['backup'])['root_rules']['status']);", ['backup' => $backup]);
    bts_check($status === 'as_it_was' && (string)file_get_contents($root . '/.htaccess') === BUI_ABOVE . $old, 'Where it stops answering with this release\'s rules too, the file as it was comes back');
    unlink($root . '/new-rules-fail');

    $files = $finish($rules, ['assets/my-logo.svg', 'admin/tools/notes.php', 'scripts/an-old-tool.php', 'docs/HISTORY.md', '_bonumark_stream/app/not-public.php', 'assets/themes/profile-split/theme.css', 'assets/themes/default/mine.css', 'docs/themes/mine.txt']);
    $restored = $files['result']['own_files']['restored'];
    sort($restored);
    bts_check($restored === ['admin/tools/notes.php', 'assets/my-logo.svg', 'assets/themes/default/mine.css', 'docs/themes/mine.txt'], 'The owner\'s own files that upgrader took out come back, from the bundled theme\'s folder too');
    bts_check(preg_grep('/^The upgrade took files that no release shipped out of the software\'s private folders: _bonumark_stream\/app\/not-public\.php\. /', $files['notices']) !== [], 'One from the private folders is named, and stays in the backup');
    bts_check((string)@file_get_contents($root . '/assets/my-logo.svg') === 'was assets/my-logo.svg' && !file_exists($root . '/scripts/an-old-tool.php') && !file_exists($root . '/docs/HISTORY.md') && !file_exists($root . '/_bonumark_stream/app/not-public.php') && !file_exists($root . '/assets/themes/profile-split'),
        'What the replaced release or an earlier one had shipped stays out');

    mkdir($upgrades . '/20260201-120000-000000/admin', 0755, true);
    file_put_contents($upgrades . '/20260201-120000-000000/admin/half.php', 'half');
    $whole = array_map(static fn(string $folder): string => basename(dirname($folder)), glob($upgrades . '/*/UPGRADE.txt') ?: []);
    bts_run($site, "require_once bms_root_path('app/upgrader.php'); bms_upgrade_prune_backups();");
    bts_check(array_map(static fn(string $folder): string => basename(dirname($folder)), glob($upgrades . '/*/UPGRADE.txt') ?: []) === array_slice($whole, -3), 'A backup that was never finished does not count as one of the three that are kept');
    bts_site_stop($site);
});

bts_section('The owner\'s lines where PHP\'s JIT is on', static function () use ($source): void {
    // With opcache.jit=1235, PHP 8.1 to 8.3 ran the loop that finds a
    // release's rules in the file with its counter at 0 for one pass, where
    // they compiled it while it ran (docs/COMPATIBILITY.md). It could answer
    // that the whole file was the owner's. Here each text has functions of its
    // own, which the JIT compiles anew, and small texts before it, so that the
    // JIT begins at another place in the loops each time.
    $script = bts_temp_file('jit', '.php');
    file_put_contents($script, <<<'PHP'
<?php
error_reporting(E_ALL);
$said = [];
set_error_handler(static function (int $level, string $message) use (&$said): bool { $said[$message] = true; return true; });
function bms_root_path(string $path = ''): string { return $path; }
function bms_public_path(string $path = ''): string { return $path; }
[, $source, $folder, $texts] = $argv;
$code = (string)file_get_contents($source . '/_bonumark_stream/app/server-rules.php');
$releases = array_map('file_get_contents', glob($source . '/_bonumark_stream/app/server-rules/{earlier/root-v*,root}.htaccess', GLOB_BRACE));
$words = ["RewriteEngine On\n", "\n", "# mine\n", "<IfModule mod_rewrite.c>\n", "</IfModule>\n", "  RewriteRule ^x$ /y [L]\r\n", "Options -Indexes\n", "a\n", "b\n", "0\n", "AddHandler x\n"];
$some = static function (int $most) use ($words): string {
    $text = '';
    for ($count = mt_rand(0, $most); $count > 0; $count--) {
        $text .= $words[array_rand($words)];
    }
    return $text;
};
$changed = static function (string $rules, int $most) use ($words): string {
    $lines = preg_split('/(?<=\n)/', $rules, -1, PREG_SPLIT_NO_EMPTY);
    for ($count = mt_rand(0, $most); $count > 0 && $lines !== []; $count--) {
        array_splice($lines, mt_rand(0, count($lines) - 1), mt_rand(0, 1), mt_rand(0, 1) ? [$words[array_rand($words)]] : []);
    }
    return implode('', $lines);
};
for ($text = 0; $text < (int)$texts; $text++) {
    mt_srand($text);
    $said = [];
    $file = $folder . '/' . getmypid() . '-' . $text . '.php';
    file_put_contents($file, str_replace('bms_server_rules_', 'text_' . $text . '_', $code));
    require $file;
    unlink($file);
    $find = 'text_' . $text . '_find';
    $found = [];
    for ($small = mt_rand(0, 12); $small > 0; $small--) {
        $rules = $some(14);
        $found[] = $find($some(5) . $changed($rules, 2) . $some(5), $rules);
    }
    $rules = $releases[array_rand($releases)];
    $found[] = $find($some(9) . $changed(mt_rand(0, 3) > 0 ? $rules : $releases[array_rand($releases)], 14) . $some(9), $rules);
    echo md5(json_encode($found)), $said === [] ? '' : ' ' . implode(', ', array_keys($said)), ' ', count(array_filter($found)), "\n";
}
$jit = function_exists('opcache_get_status') ? (opcache_get_status(false) ?: [])['jit'] ?? [] : [];
echo json_encode(['on' => !empty($jit['on']), 'compiled' => (int)($jit['buffer_size'] ?? 0) - (int)($jit['buffer_free'] ?? 0)]), "\n";
PHP);
    $folder = bts_temp_dir('jit');
    $answers = static function (string $jit) use ($script, $source, $folder): array {
        $settings = ['memory_limit=-1', 'opcache.enable=1', 'opcache.enable_cli=1', 'opcache.file_update_protection=0', 'opcache.memory_consumption=256', 'opcache.max_accelerated_files=4000', 'opcache.jit=' . $jit, 'opcache.jit_buffer_size=' . ($jit === 'disable' ? '0' : '64M')];
        $run = bts_capture(array_merge([PHP_BINARY], ...array_map(static fn(string $setting): array => ['-d', $setting], $settings), ...[[$script, $source, $folder, '400']]));
        $lines = explode("\n", trim($run['stdout']));
        return [json_decode((string)array_pop($lines), true), $lines];
    };
    [$state, $right] = $answers('disable');
    bts_check(count($right) === 400 && preg_grep('/^[0-9a-f]{32} \d+$/D', $right) === $right && empty($state['on']), 'With the JIT off, the rules are looked for in 400 texts, each after some small ones, without a warning');
    foreach (['1235', 'function', 'tracing'] as $jit) {
        [$state, $lines] = $answers($jit);
        if (count($lines) === 400 && empty($state['on'])) {
            bts_skip('With opcache.jit=' . $jit, 'this PHP did not turn the JIT on');
            continue;
        }
        $other = array_keys(array_diff_assoc($right, $lines));
        bts_check(count($lines) === 400 && $other === [] && ($state['compiled'] ?? 0) > 0, 'With opcache.jit=' . $jit . ' each answer is the same, without a warning'
            . ($other === [] ? '' : ' (not for ' . count($other) . ', such as ' . $other[0] . ': ' . ($lines[$other[0]] ?? 'nothing') . ')'));
    }

    // Whatever a loop did: what doesn't add up is no answer.
    $script = bts_temp_file('adds-up', '.php');
    file_put_contents($script, <<<'PHP'
<?php
function bms_root_path(string $path = ''): string { return $path; }
require $argv[1] . '/_bonumark_stream/app/server-rules.php';
$lines = ["mine\n", "one\n", "two\n", "new\n", "three\n", "mine too\n"];
$adds = static fn(int $start, int $end, array $added, array $removed): bool => bms_server_rules_adds_up(implode('', $lines), $lines, ['one', 'gone', 'two', 'three'], $start, $end, $added, $removed);
echo json_encode([
    $adds(1, 5, [3 => 'new'], [1 => 'gone']),
    [
        'a line of the owner\'s taken for the rules\'' => $adds(0, 5, [3 => 'new'], [1 => 'gone']),
        'one of the rules\' taken for the owner\'s' => $adds(1, 4, [3 => 'new'], [1 => 'gone']),
        'the whole file taken for the owner\'s' => $adds(0, 0, [], []),
        'an end before the start' => $adds(5, 1, [], [0 => 'one', 1 => 'gone', 2 => 'two', 3 => 'three']),
        'an end past the file' => $adds(1, 9, [3 => 'new', 5 => 'mine too'], [1 => 'gone']),
        'a start before the file' => $adds(-1, 5, [3 => 'new'], [1 => 'gone']),
        'a changed line that isn\'t named' => $adds(1, 5, [], [1 => 'gone']),
        'one that is named and isn\'t there' => $adds(1, 5, [3 => 'new', 5 => 'mine too'], [1 => 'gone']),
        'a line taken out that isn\'t named' => $adds(1, 5, [3 => 'new'], []),
        'another one named for it' => $adds(1, 5, [3 => 'new'], [2 => 'two']),
    ],
]);
PHP);
    [$adds, $wrong] = json_decode(bts_capture([PHP_BINARY, $script, $source])['stdout'], true) ?: [false, ['nothing' => true]];
    bts_check($adds === true && array_filter($wrong) === [], 'An answer that adds up to the file and the rules is taken, and no other' . (array_filter($wrong) === [] ? '' : ' (taken: ' . implode('; ', array_keys(array_filter($wrong))) . ')'));
});

bts_section('A server whose upload limit is too small', static function () use ($same): void {
    $site = bts_site_start(['source' => $same['root'], 'php_ini' => ['display_errors=0', 'opcache.enable=0', 'upload_max_filesize=1M', 'post_max_size=2M']]);
    $owner = bts_sign_in($site)['cookies'];
    $page = bts_request($site, '/admin/upgrade.php', $owner);
    bts_check(str_contains($page['body'], 'Maximum 1 MB, this server&#039;s limit for uploads.') && !str_contains($page['body'], 'Maximum 20 MB'), 'Admin → Upgrade shows the limit that holds, PHP\'s');
    foreach (['over upload_max_filesize' => 1500000, 'over post_max_size, which drops the whole form' => 2500000] as $how => $bytes) {
        $answer = bts_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($page['body'])], ['files' => ['upgrade_zip' => ['bonumark.zip', 'application/zip', str_repeat('x', $bytes)]]]);
        $told = bui_notices(bts_request($site, '/admin/upgrade.php', $owner)['body'])[0] ?? '';
        bts_check($answer['status'] === 302 && str_starts_with($told, 'Needs attention: The ZIP was not uploaded. It is larger than this server takes: 1 MB.') && str_contains($told, 'php scripts/deploy-update.php'), 'A ZIP ' . $how . ' is told the limit, and the owner-run script');
    }
    $row = bui_check_row(bts_request($site, '/admin/system-check.php', $owner)['body'], 'Web-based software upgrades');
    bts_check(str_starts_with($row, 'WARN ') && str_contains($row, 'PHP takes uploads of at most 1 MB here, which is too small for a release ZIP'), 'System Check\'s row on web-based upgrades says so');
    $path = bts_temp_file('repository', '.zip');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('bonumarkstream-main/BUILDS.json', '{}');
    $zip->addFromString('bonumarkstream-main/admin/index.php', '<?php');
    $zip->close();
    bts_check(in_array('Needs attention: This ZIP holds Bonumark Stream\'s source repository, not a release package. Use the file named bonumark-stream-v….zip.', bui_notices(bui_upload($site, $owner, $path)['body']), true), 'A ZIP of the source repository is told which file to use');
    bts_site_stop($site);

    $site = bts_site_start(['source' => $same['root'], 'php_ini' => ['display_errors=0', 'opcache.enable=0', 'file_uploads=0']]);
    $owner = bts_sign_in($site)['cookies'];
    $sizes = static fn(string $text): bool => str_contains($text, 'upload_max_filesize') || str_contains($text, 'post_max_size');
    $page = bts_request($site, '/admin/upgrade.php', $owner)['body'];
    bts_check(str_contains($page, 'PHP takes no uploads on this server, because its setting file_uploads is off.') && !$sizes($page), 'Where the host switched uploads off, Admin → Upgrade names file_uploads, and not the size limits');
    $told = implode(' ', bui_notices(bui_upload($site, $owner, $same['zip'])['body']));
    bts_check(str_starts_with($told, 'Needs attention: The ZIP was not uploaded. PHP takes no uploads on this server, because its setting file_uploads is off. Ask your host to turn file_uploads on, or put the ZIP on the server') && !$sizes($told), 'So does the answer to a ZIP sent all the same (' . $told . ')');
    $check = bts_request($site, '/admin/system-check.php', $owner)['body'];
    foreach (['Web-based software upgrades', 'Media upload ceiling'] as $label) {
        $row = bui_check_row($check, $label);
        bts_check(preg_match('/^WARN/', $row) === 1 && str_contains($row, 'Ask your host to turn file_uploads on.') && !$sizes($row), 'and System Check\'s row ' . $label . ' (' . $row . ')');
    }
    bts_site_stop($site);
});

bts_section('The owner-run helper beside an older site', static function () use ($source): void {
    // scripts/deploy-update.php of a new release loads these next to the
    // functions of the site it upgrades, back to v0.6.0's. Each name below is
    // one of v0.6.0's own.
    $files = ['_bonumark_stream/app/upgrader.php', '_bonumark_stream/app/server-rules.php', '_bonumark_stream/app/release-files.php', '_bonumark_stream/app/zip-entries.php'];
    $code = '';
    foreach ($files as $file) {
        foreach (token_get_all((string)file_get_contents($source . '/' . $file)) as $token) {
            $code .= is_array($token) ? (in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML], true) ? ' ' : $token[1]) : $token;
        }
    }
    preg_match_all('/\bfunction\s+&?(bms_\w+)\s*\(/', $code, $defined);
    preg_match_all('/(?<!function )(?<!&)\b(bms_\w+)\s*\(/', $code, $called);
    preg_match_all("/function_exists\('(bms_\w+)'\)/", $code, $asked);
    $known = ['bms_db', 'bms_has_database_config', 'bms_log_admin_exception', 'bms_public_path', 'bms_root_path', 'bms_run_migrations', 'bms_setting_or_config', 'bms_table', 'bms_table_prefix', 'bms_version'];
    // Admin's own pages alone call these.
    $adminOnly = ['bms_stream_query_count', 'bms_php_ini_bytes', 'bms_runtime_directory_definitions'];
    $missing = array_values(array_diff(array_unique($called[1]), $defined[1], $asked[1], $known, $adminOnly));
    bts_check($missing === [], 'The files it loads call only their own functions, v0.6.0\'s, or ones they have asked for first' . ($missing === [] ? '' : ': ' . implode(', ', $missing)));
});

bts_finish('Interrupted upgrade runtime test');
