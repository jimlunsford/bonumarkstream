<?php
/**
 * Upgrade disposable sites from earlier releases to a new release package,
 * each with the upgrader of the release it runs, then crawl them.
 *
 *   php scripts/release/upgrade-from.php [--path=PATH] [--to=NEW.zip | --build=REVISION] [--supported] [--last] [VERSION...]
 *   php scripts/release/upgrade-from.php [--path=PATH] PREVIOUS.zip NEW.zip
 *
 * The sources. VERSION names a build in BUILDS.json, such as 0.8.3;
 * --supported adds every public release in the supported upgrade range,
 * v0.5.0 and newer (docs/UPGRADING.md), that is each version of the ledger
 * that a GitHub release carries and that is older than NEW; and --last adds
 * the ledger's newest build older than NEW. A source is the delivered ZIP: rebuilt from the entry's
 * build commit with scripts/release/build.sh, or, for a build no commit
 * reproduces, read from the folder BMS_RELEASE_ZIPS names or downloaded
 * from its GitHub release. Its SHA-256 and size must be the ledger's, or
 * nothing runs. PREVIOUS.zip is a ZIP at hand, used as it is. An older site
 * upgrades with the manual deployment (docs/server/MANUAL-DEPLOYMENT.md),
 * which this script does not run.
 *
 * The target. NEW is --to, a release package such as the candidate of the
 * strict release steps, or else a test package of REVISION, HEAD unless
 * --build names another commit: in a disposable clone of this repository,
 * bump.php moves the commit's version to the next patch version after the
 * ledger's last build, or after the commit's own version where that is
 * later, and build.sh builds the ZIP from a commit of the clone. The clone and the
 * ZIP are removed at the end. A test package is never pushed or delivered,
 * and uses up no version number.
 *
 * PATH is how each site upgrades, by the documented paths of its release:
 *
 *   own    the source's owner-run helper, scripts/deploy-update.php, run in
 *          the site's folder, where the source has one (v0.7.2 and later),
 *          and Admin > Upgrade otherwise. The default.
 *   admin  Admin > Upgrade, over HTTP, as the owner uses it.
 *   both   each source in two sites: one with its helper, where it has one,
 *          and one with Admin > Upgrade.
 *
 * Each site is a disposable install (scripts/fixtures/disposable-site.php):
 * the source is served on a loopback port, installed through its own
 * installer, and given posts, a draft, a Page, a post in Trash, media and a
 * custom theme, made active, and where the source offers them a Local
 * Place, a commenter and a comment, through its own Admin and public forms.
 * Two posts have text whose title the source made short, and the post in
 * Trash too: migrations 0036 and 0037 make those titles again. Then the
 * upgrade runs, and:
 *
 * - it completes on the first attempt and shows the owner no error: the
 *   helper exits 0 and its closing deployment check passes; Admin >
 *   Upgrade redirects to the upgraded code, which reports the upgrade
 *   complete with no error or warning. If the upgrade stops and asks for
 *   the same package again, that counts as a failure; the retry it asks
 *   for then runs once, and confirms resuming the recovery with this
 *   package where the upgrader asks the owner to, so the report shows
 *   whether the recovery completes;
 * - the site holds NEW's version and every package-managed file of NEW's
 *   manifest, as NEW's bms_package_managed_software_path() defines them,
 *   and no package-managed file of the source's package that NEW does not
 *   hold, such as the tests in scripts/ that earlier releases held;
 *   how many of those the upgrade backup keeps is reported;
 * - php scripts/run-migrations.php --check finds no pending migration;
 * - every post, Page and copy in Trash is still there with its text, every
 *   Stream Post stores its place in the Stream order, and a title that the
 *   source made short has been made again;
 * - the media item, the commenter, the comment and the Local Place keep
 *   every column they had, as it was; every setting keeps its value, but
 *   for those the migrations change on purpose and those the site rewrites
 *   as it runs; and every file in the media folders, config.php and the
 *   custom theme's files keep their bytes (scripts/release/upgrade-records.php);
 * - the entry-points crawl requests every entry point with ActivityPub off
 *   and then on, and fails on any answer of 500 or more and on any PHP
 *   error, warning, notice or deprecation, including in the CLI tools.
 *
 * A source whose installer asks for a newer PHP than this one is skipped,
 * and the skip and its reason are printed. Nothing is skipped silently.
 *
 * Nothing outside the temporary folders and their random bms_t* tables is
 * touched, and both are removed at the end. Never point it at an installed
 * site.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1, git, and curl for a download. Exit codes: 0
 * passed, 1 failed, 2 usage.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require __DIR__ . '/lib.php';
require dirname(__DIR__) . '/fixtures/entry-points.php';
require __DIR__ . '/upgrade-records.php';

const BMU_USAGE = "Usage:\n"
    . "  php scripts/release/upgrade-from.php [--path=own|admin|both] [--to=NEW.zip | --build=REVISION] [--supported] [--last] [VERSION...]\n"
    . "  php scripts/release/upgrade-from.php [--path=own|admin|both] PREVIOUS.zip NEW.zip";
/** The first version the supported upgrade range holds (docs/UPGRADING.md). */
const BMU_SUPPORTED_FROM = '0.5.0';
const BMU_DOWNLOADS = 'https://github.com/jimlunsford/bonumarkstream/releases/download/';
/** How an upgrader that stopped after its migrations began asks for the same package again. */
const BMU_RETRY = '/\\bretry (?:this exact|the same)\\b(?:[^.]|\\.\\d)*\\bpackage\\b/i';
/**
 * The posts each site gets before its upgrade, by slug: the text and what
 * the composer does with it. Releases that take no slug from the composer
 * make one from the text, so a post is found by its text. Up to v0.8.7, a
 * title made from the text of upgrade-heart, upgrade-tag and upgrade-trash
 * lost what follows the "<" or the tag.
 */
const BMU_POSTS = [
    'entry-point-first' => ["Entry point first, with a [link](https://example.com/) and **bold** text.\n\n- one\n- two", 'publish'],
    'entry-point-second' => ['Entry point second, with a picture.', 'publish'],
    'entry-point-third' => ['Entry point third, so the Stream has more than one post.', 'publish'],
    'upgrade-heart' => ['Upgrade heart: I <3 this', 'publish'],
    'upgrade-tag' => ['Upgrade tag <ul><li>a</li></ul> tail', 'publish'],
    'upgrade-trash' => ['Upgrade trash <3 kept in Trash', 'publish'],
    'entry-point-draft' => ['Entry point draft, which is not public.', 'draft'],
];

$path = 'own';
$to = '';
$build = '';
$supported = false;
$last = false;
$versions = [];
$zips = [];
$arguments = array_slice($argv, 1);
while ($arguments !== []) {
    $argument = (string)array_shift($arguments);
    if (preg_match('/^--(path|to|build)(?:=(.*))?$/s', $argument, $match) === 1) {
        $value = array_key_exists(2, $match) ? $match[2] : (string)array_shift($arguments);
        if ($value === '') {
            bmr_fail(BMU_USAGE, 2);
        }
        match ($match[1]) {
            'path' => $path = $value,
            'to' => $to = $value,
            default => $build = $value,
        };
    } elseif ($argument === '--supported') {
        $supported = true;
    } elseif ($argument === '--last') {
        $last = true;
    } elseif (bmr_version_valid($argument)) {
        $versions[] = $argument;
    } elseif (!str_starts_with($argument, '-') && str_ends_with(strtolower($argument), '.zip')) {
        $zips[] = $argument;
    } else {
        bmr_fail(BMU_USAGE, 2);
    }
}
if (!in_array($path, ['own', 'admin', 'both'], true)
    || ($zips !== [] && (count($zips) !== 2 || $versions !== [] || $supported || $last || $to !== '' || $build !== ''))
    || ($zips === [] && $versions === [] && !$supported && !$last)
    || ($to !== '' && $build !== '')) {
    bmr_fail(BMU_USAGE, 2);
}
bts_require_database();

/**
 * Extract a release ZIP into a new temporary folder and return the package
 * root, the one folder the ZIP holds, with its version.
 *
 * @return array{root:string,version:string,zip:string,sha256:string}
 */
function bmu_extract(string $zipPath, string $label): array
{
    $zipPath = realpath($zipPath) ?: '';
    $zip = new ZipArchive();
    if ($zipPath === '' || $zip->open($zipPath) !== true) {
        bmr_fail('Not a readable ZIP: ' . $zipPath, 2);
    }
    $tops = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $tops[explode('/', (string)$zip->getNameIndex($index), 2)[0]] = true;
    }
    if (count($tops) !== 1 || preg_match('/^bonumark-stream-v[0-9]+\.[0-9]+\.[0-9]+$/', (string)array_key_first($tops)) !== 1) {
        bmr_fail(basename($zipPath) . ' is not a release package: it should hold the one folder bonumark-stream-vVERSION/.', 2);
    }
    $folder = bmr_temp_dir('upgrade-' . $label);
    if (!$zip->extractTo($folder)) {
        bmr_fail('Could not extract ' . $zipPath . '.');
    }
    $zip->close();
    $root = $folder . '/' . array_key_first($tops);
    return ['root' => $root, 'version' => bmr_tree_version($root), 'zip' => $zipPath, 'sha256' => (string)hash_file('sha256', $zipPath)];
}

/**
 * The ledger's entry for $version: the build a GitHub release of that
 * version carries, or else the one delivered build of that version.
 */
function bmu_ledger_entry(array $builds, string $version): array
{
    $matching = array_values(array_filter($builds, static fn(array $build): bool => (string)$build['version'] === $version));
    foreach ($matching as $build) {
        if (in_array('GitHub release v' . $version, (array)($build['delivered_to'] ?? []), true)) {
            return $build;
        }
    }
    if (count($matching) !== 1) {
        bmr_fail('BUILDS.json ' . ($matching === [] ? 'has no build of v' . $version : 'has several builds of v' . $version . ' and no GitHub release of it') . ', so its bytes cannot be checked.', 2);
    }
    return $matching[0];
}

/**
 * The delivered ZIP of a ledger entry, its SHA-256 and size checked against
 * the entry: rebuilt from its build commit, or read from BMS_RELEASE_ZIPS,
 * or downloaded from its GitHub release.
 *
 * @return array{zip:string,how:string}
 */
function bmu_source_zip(array $entry): array
{
    $version = (string)$entry['version'];
    $name = (string)$entry['zip'];
    $commit = (string)($entry['build_commit'] ?? '');
    if ($commit !== '') {
        $resolved = bmr_resolve_commit(bmr_root(), $commit, true);
        if ($resolved === '') {
            bmr_fail('v' . $version . "'s build commit " . $commit . ' is not here and could not be fetched from origin.');
        }
        $built = bmr_build(bmr_root(), $resolved, null, true);
        if (!$built['ok']) {
            bmr_fail('Could not rebuild v' . $version . ' from ' . $commit . ":\n" . $built['error']);
        }
        $zip = $built['zip'];
        $how = 'rebuilt from its build commit ' . substr($commit, 0, 12);
    } else {
        $release = '';
        foreach ((array)($entry['delivered_to'] ?? []) as $place) {
            if (preg_match('/^GitHub release (v[0-9A-Za-z.-]+)$/', (string)$place, $match) === 1) {
                $release = $match[1];
                break;
            }
        }
        $cache = rtrim((string)getenv('BMS_RELEASE_ZIPS'), '/');
        if ($cache !== '' && is_file($cache . '/' . $name)) {
            $zip = $cache . '/' . $name;
            $how = 'read from BMS_RELEASE_ZIPS';
        } elseif ($release !== '') {
            $zip = bmr_temp_dir('source-v' . $version) . '/' . $name;
            $url = BMU_DOWNLOADS . rawurlencode($release) . '/' . rawurlencode($name);
            [$code, , $stderr] = bmr_run(['curl', '--fail', '--silent', '--show-error', '--location', '--retry', '3', '--output', $zip, $url]);
            if ($code !== 0) {
                bmr_fail('Could not download v' . $version . ' from its GitHub release, ' . $url . ': ' . trim($stderr));
            }
            $how = 'downloaded from GitHub release ' . $release;
        } else {
            bmr_fail('v' . $version . ' has no build commit and no GitHub release, so its delivered bytes cannot be obtained.');
        }
    }
    $sha256 = (string)hash_file('sha256', $zip);
    $size = (int)filesize($zip);
    if (!hash_equals((string)$entry['sha256'], $sha256) || $size !== (int)$entry['size']) {
        bmr_fail('v' . $version . ' (' . $how . ') is not the delivered build: SHA-256 ' . $sha256 . ', ' . $size . ' bytes; BUILDS.json records ' . $entry['sha256'] . ', ' . $entry['size'] . ' bytes.');
    }
    return ['zip' => $zip, 'how' => $how . '; SHA-256 and size match BUILDS.json'];
}

/**
 * A test package of $revision, bumped to the version after the ledger's
 * last in a disposable clone, built with build.sh. Returns the ZIP's path.
 */
function bmu_test_package(string $revision): string
{
    $commit = bmr_resolve_commit(bmr_root(), $revision);
    if ($commit === '') {
        bmr_fail('No such commit here: ' . $revision, 2);
    }
    $folder = bmr_temp_dir('test-package');
    $clone = $folder . '/clone';
    [$code, , $stderr] = bmr_run(['git', 'clone', '--quiet', '--no-checkout', bmr_root(), $clone]);
    if ($code !== 0) {
        bmr_fail('Could not clone this repository to build a test package: ' . trim($stderr));
    }
    // A clone of a shallow checkout, as CI's is, holds only what its branches
    // reach. build.sh first rebuilds the last delivered build, whose commit
    // the checkout may hold apart from them.
    bmr_share_objects($clone, bmr_root());
    bmr_git($clone, ['checkout', '--quiet', '--detach', $commit]);
    $version = bmr_next_patch_version($clone);
    [$code, $stdout, $stderr] = bmr_run([PHP_BINARY, $clone . '/scripts/release/bump.php', $version], $clone);
    if ($code !== 0) {
        bmr_fail('bump.php could not move the test package to v' . $version . ":\n" . trim($stderr . "\n" . $stdout));
    }
    bmr_git($clone, ['add', '--all']);
    bmr_git($clone, ['-c', 'user.name=Bonumark test package', '-c', 'user.email=test-package@example.invalid', '-c', 'commit.gpgsign=false',
        'commit', '--quiet', '--no-verify', '--message', 'Test package v' . $version . ' of ' . $commit . ': never pushed or delivered']);
    $built = bmr_build($clone, 'HEAD', null, true);
    if (!$built['ok']) {
        bmr_fail('Could not build the test package:' . "\n" . $built['error']);
    }
    $zip = $folder . '/' . $built['name'];
    rename($built['zip'], $zip);
    bmr_remove_tree($clone);
    fwrite(STDOUT, 'Test package: v' . $version . ' of ' . substr($commit, 0, 12) . ', bumped and built in a disposable clone, which is removed; never pushed or delivered.' . "\n");
    return $zip;
}

/** The PHP version a release's installer asks for at least, from its server check. */
function bmu_php_floor(string $root): string
{
    $installer = (string)@file_get_contents($root . '/install.php');
    return preg_match('/needs PHP ([0-9]+\.[0-9]+)\+/', $installer, $match) === 1 ? $match[1] : '8.1';
}

/** A LIKE pattern that matches text holding $text. */
function bmu_like(string $text): string
{
    return '%' . str_replace(['\\', '%', '_'], ['\\\\', '\%', '\_'], $text) . '%';
}

/** The post, or [] when none holds the first line of $text. */
function bmu_post(array $site, string $text, string $table = 'posts'): array
{
    return bts_row($site['id'], $table, "post_type = 'stream' AND content_body LIKE ?", [bmu_like(strtok($text, "\n"))]);
}

/**
 * Give a site of any public release the records the upgrade changes and the
 * crawl reads, through its own Admin and public forms: what each release
 * offers. A feature a release does not have is said, not failed.
 */
function bmu_add_records(array $site, array &$owner): void
{
    $id = $site['id'];
    $root = bts_site($id)['root'];
    $label = $site['label'];
    $upload = ep_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => bts_token(ep_request($site, '/admin/media.php', $owner)['body']), 'alt_text' => 'A dot'],
        ['files' => ['media_file' => ['dot.png', 'image/png', base64_decode(EP_PNG)]]]);
    $media = bts_row($id, 'media', '1 = 1');
    bts_check($media !== [], $label . ': Admin → Media stores an upload (HTTP ' . $upload['status'] . ')');
    foreach (BMU_POSTS as $slug => [$text, $action]) {
        if ($slug === 'entry-point-second' && $media !== []) {
            $text .= "\n\n![A dot](/" . ltrim((string)$media['public_path'], '/') . ')';
        }
        $composer = ep_request($site, '/admin/stream-composer.php', $owner);
        $form = bts_form_fields($composer['body'], 'name="stream_body"');
        if ($action === 'draft' && !array_key_exists('stream_submit_action', $form)) {
            fwrite(STDOUT, '  NOTE v' . trim((string)file_get_contents($root . '/VERSION')) . "'s composer saves no drafts; the site has none.\n");
            continue;
        }
        ep_request($site, '/admin/quick-post.php', $owner, array_replace($form, ['stream_body' => $text, 'stream_slug' => $slug, 'stream_description' => '',
            'stream_submit_action' => $action, 'stream_scheduled_at' => '']));
        $post = bmu_post($site, $text);
        if ($action === 'draft' && (string)($post['status'] ?? '') === 'published') {
            fwrite(STDOUT, '  NOTE v' . trim((string)file_get_contents($root . '/VERSION')) . "'s composer publishes a post it is asked to save as a draft; the site has no draft.\n");
            continue;
        }
        bts_check((string)($post['status'] ?? '') === ($action === 'draft' ? 'draft' : 'published'), $label . ': the composer ' . ($action === 'draft' ? 'saves the draft ' : 'publishes ') . $slug
            . ($post === [] ? '' : ' (slug ' . $post['slug'] . ', title "' . $post['title'] . '")'));
    }
    // The post for Trash, moved there as the Content screen does.
    $trash = bmu_post($site, BMU_POSTS['upgrade-trash'][0]);
    $content = ep_request($site, '/admin/content.php', $owner);
    $file = basename((string)($trash['markdown_path'] ?? ''));
    ep_request($site, '/admin/delete.php', $owner, ['csrf_token' => bts_token($content['body']), 'type' => 'published', 'file' => $file !== '' ? $file : ($trash['slug'] ?? '') . '.md']);
    $copy = bmu_post($site, BMU_POSTS['upgrade-trash'][0], 'trash');
    // Earlier releases remove the post's row; later ones keep it, with the status trash.
    $left = bmu_post($site, BMU_POSTS['upgrade-trash'][0]);
    bts_check($trash !== [] && $copy !== [] && ($left === [] || $left['status'] === 'trash'), $label . ': Admin moves upgrade-trash to Trash' . ($copy === [] ? '' : ' (title "' . $copy['title'] . '")'));
    $pageForm = ep_request($site, '/admin/page-new.php', $owner);
    $page = ep_request($site, '/admin/page-new.php', $owner, array_replace(bts_form_fields($pageForm['body'], 'name="body_markdown"'), ['page_title' => 'About the entry points',
        'page_slug' => 'entry-point-page', 'body_markdown' => "## A heading\n\nThe Page body.", 'page_description' => '', 'page_submit_action' => 'publish']));
    bts_check(in_array($page['status'], [200, 302, 303], true) && bts_row($id, 'posts', "post_type = 'page' AND title = ?", ['About the entry points']) !== [], $label . ': Admin → New Page publishes a Page');
    if (is_file($root . '/admin/place-edit.php')) {
        $placeForm = ep_request($site, '/admin/place-edit.php', $owner);
        ep_request($site, '/admin/place-edit.php', $owner, array_merge(bts_form_fields($placeForm['body'], 'name="name"'), ['name' => 'Entry Point Cafe', 'locality' => 'Phoenix', 'latitude' => '33.4484', 'longitude' => '-112.0740']));
        bts_check(bts_row($id, 'places', '1 = 1') !== [], $label . ': Admin → Places adds a Local Place');
    }
    if (is_file($root . '/admin/user-new.php')) {
        bmu_add_commenter($site, $owner);
        $commenter = bts_login($id, 'commenter', EP_COMMENTER_PASSWORD);
        $first = bmu_post($site, BMU_POSTS['entry-point-first'][0]);
        $comments = ep_request($site, '/comments.php?slug=' . rawurlencode((string)($first['slug'] ?? '')), $commenter);
        ep_request($site, '/comments.php', $commenter, ['csrf_token' => bts_token($comments['body']), 'slug' => (string)($first['slug'] ?? ''), 'body' => 'A comment on the first post.']);
        bts_check(bts_row($id, 'comments', '1 = 1') !== [], $label . ': the commenter comments on a post');
    } else {
        fwrite(STDOUT, '  NOTE v' . trim((string)file_get_contents($root . '/VERSION')) . " has no Admin → New User; the commenter is added after the upgrade.\n");
    }
    bmu_add_custom_theme($site, $owner);
    ep_set_setting($site, 'analytics_enabled', '1');
}

/** A commenter, through Admin → New User, active and verified. */
function bmu_add_commenter(array $site, array &$owner): void
{
    $id = $site['id'];
    $userForm = ep_request($site, '/admin/user-new.php', $owner);
    ep_request($site, '/admin/user-new.php', $owner, array_replace(bts_form_fields($userForm['body'], 'name="new_commenter_username"'), ['new_commenter_username' => 'commenter',
        'new_commenter_display_name' => 'A Commenter', 'new_commenter_email' => 'commenter@example.test', 'new_commenter_password' => EP_COMMENTER_PASSWORD]));
    bts_check(bts_row($id, 'users', 'username = ?', ['commenter']) !== [], $site['label'] . ': Admin → New User adds a commenter');
    $verified = bts_pdo()->query('SHOW COLUMNS FROM `' . bts_site($id)['prefix'] . "users` LIKE 'email_verified_at'")->fetch() !== false;
    bts_pdo()->prepare('UPDATE `' . bts_site($id)['prefix'] . "users` SET " . ($verified ? 'email_verified_at = UTC_TIMESTAMP(), ' : '') . "status = 'active' WHERE username = 'commenter'")->execute();
}

/**
 * The site's posts, copies in Trash, and migration ledger, and the other
 * records it keeps (bmu_records()), as the upgrade checks compare them.
 */
function bmu_state(array $site): array
{
    $prefix = bts_site($site['id'])['prefix'];
    $pdo = bts_pdo();
    return [
        'posts' => $pdo->query('SELECT id, post_type, slug, status, title, content_body FROM `' . $prefix . 'posts` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        'trash' => $pdo->query('SELECT id, slug, title, content_body FROM `' . $prefix . 'trash` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),
        'ledger' => $pdo->query('SELECT migration FROM `' . $prefix . 'migrations` ORDER BY migration')->fetchAll(PDO::FETCH_COLUMN),
        'records' => bmu_records($site),
    ];
}

/** A redirect's target as a path on the site, or '' when it leaves the site. */
function bmu_location(array $site, string $location): string
{
    $info = bts_site($site['id']);
    foreach ([$info['base'], 'https://' . substr($info['base'], 7)] as $base) {
        if (str_starts_with($location, $base . '/')) {
            return substr($location, strlen($base));
        }
    }
    return str_starts_with($location, '/') && !str_starts_with($location, '//') ? $location : '';
}

/**
 * Admin > Upgrade, as the owner uses it: upload the package, run the
 * upgrade, and follow the redirects to the page the upgraded code shows,
 * signing in again where the upgrade ended the session. Returns that page,
 * the redirects, and whether the upgrade ran.
 *
 * @return array{ran:bool,page:array,trail:list<string>,signed_in_again:bool,refused:string}
 */
function bmu_admin_upgrade(array $site, array &$owner, string $zip): array
{
    $result = ['ran' => false, 'page' => [], 'trail' => [], 'signed_in_again' => false, 'refused' => ''];
    $form = ep_request($site, '/admin/upgrade.php', $owner);
    $precheck = ep_request($site, '/admin/upgrade.php', $owner, ['csrf_token' => bts_token($form['body'])], ['files' => ['upgrade_zip' => [basename($zip), 'application/zip', (string)file_get_contents($zip)]]]);
    if ($precheck['status'] !== 200 || !str_contains($precheck['body'], 'name="confirm_upgrade"')) {
        $result['refused'] = 'Admin > Upgrade did not offer the upgrade (HTTP ' . $precheck['status'] . ')'
            . bmu_notices_text(bmu_notices($precheck['location'] !== '' ? ep_request($site, bmu_location($site, $precheck['location']), $owner)['body'] : $precheck['body']));
        return $result;
    }
    $confirm = ['csrf_token' => bts_token($precheck['body']), 'confirm_upgrade' => '1'];
    if (str_contains($precheck['body'], 'name="acknowledge_different_package"')) {
        // Resuming a recovery that an earlier upgrader recorded without the
        // package's SHA-256: the page asks the owner to confirm the package.
        fwrite(STDOUT, "  Admin > Upgrade asks to confirm resuming the recovery with this package; the owner confirms.\n");
        $confirm['acknowledge_different_package'] = '1';
    }
    $response = ep_request($site, '/admin/upgrade.php', $owner, $confirm, ['timeout' => 600]);
    $result['ran'] = $response['status'] === 302 && str_contains($response['location'], 'post_upgrade=1');
    for ($hops = 0; $response['status'] >= 300 && $response['status'] < 400 && $hops < 8; $hops++) {
        $next = bmu_location($site, $response['location']);
        if ($next === '') {
            break;
        }
        $result['trail'][] = $next;
        if (str_contains($next, '/admin/login.php') && !$result['signed_in_again']) {
            // The upgraded code did not keep the session the upgrade ran in
            // signed in: it reads another session cookie, or the session
            // carries no install fingerprint. Sign in again in the same
            // browser, as the owner does, and follow the sign-in page back
            // to the page the upgrade opened.
            $result['signed_in_again'] = true;
            $form = ep_request($site, $next, $owner);
            $response = ep_request($site, $next, $owner, array_merge(bts_form_fields($form['body'], 'name="username"'), ['username' => 'owner', 'password' => EP_PASSWORD]));
            continue;
        }
        $response = ep_request($site, $next, $owner, null, ['timeout' => 600]);
    }
    $result['page'] = $response;
    return $result;
}

/**
 * The notices on an Admin page, in the markup of every release since v0.5.0,
 * each as "type: text", such as "error: Upgrade check failed."
 *
 * @return list<string>
 */
function bmu_notices(string $html): array
{
    preg_match_all('/<div class="flash notice ([a-z]+)"[^>]*>.*?<p>(.*?)<\/p>/s', $html, $matches, PREG_SET_ORDER);
    return array_values(array_unique(array_map(static fn(array $match): string => $match[1] . ': ' . trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES, 'UTF-8')), $matches)));
}

/** Notices as " (type: text; ...)", or '' when there are none. */
function bmu_notices_text(array $notices): string
{
    return $notices === [] ? '' : ' (' . implode('; ', $notices) . ')';
}

/** Point the site's router at the shipped Apache rules the upgrade installed, and restart it. */
function bmu_restart_with_new_rules(array $site): void
{
    $info = bts_site($site['id']);
    file_put_contents($info['router'], bts_router_source($info['root'], '', $info['path']));
    bts_site_restart($site['id']);
}

/**
 * Install $previous in a disposable site, give it records, upgrade it to
 * $new with $upgrader, the helper or Admin, and check the result.
 */
function bmu_upgrade(array $previous, array $new, string $upgrader): void
{
    $how = $upgrader === 'helper' ? "its owner-run helper" : 'Admin > Upgrade';
    bts_section('A site installed from v' . $previous['version'] . ' and upgraded to v' . $new['version'] . ' with ' . $how, static function () use ($previous, $new, $upgrader): void {
        $label = 'v' . $previous['version'] . '-' . $upgrader;
        $site = ep_site($previous['root'], $label, '');
        // The site runs the earlier release until the upgrade: on PHP 8.4 and
        // later, the deprecations of that release's own code are noted, not
        // failed (ep_split_earlier_deprecations()).
        $site['earlier'] = $previous['version'];
        $root = bts_site($site['id'])['root'];
        bts_check(trim((string)file_get_contents($root . '/VERSION')) === $previous['version'], 'The site runs v' . $previous['version'] . ' before the upgrade');
        $owner = ep_install($site, true);
        bmu_add_records($site, $owner);
        $before = bmu_state($site);
        ep_check_no_errors($site, 'v' . $previous['version'] . ' with its records, before the upgrade,');

        if ($upgrader === 'helper') {
            // The source's own owner-run helper installs the new package, as
            // an owner runs it in the site's folder.
            $arguments = ['scripts/deploy-update.php', $new['zip'], '--yes', '--confirm-db-backup'];
            if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
                $arguments[] = '--allow-root';
            }
            $completed = static fn(int $code, string $stdout): bool => $code === 0 && str_contains($stdout, 'Bonumark Stream upgrade completed.');
            $started = microtime(true);
            [$code, $stdout, $stderr] = ep_cli($site, $arguments);
            fwrite(STDOUT, '  ' . str_replace("\n", "\n  ", trim($stdout . "\n" . $stderr)) . "\n");
            [$diagnostics, $excused] = ep_split_earlier_deprecations($site, ep_php_diagnostics($stdout . "\n" . $stderr));
            ep_report_excused($site, 'v' . $previous['version'] . "'s owner-run helper", $excused);
            bts_check($completed($code, $stdout) && str_contains($stdout, 'Version: v' . $previous['version'] . ' -> v' . $new['version']),
                'v' . $previous['version'] . "'s scripts/deploy-update.php upgrades the site to v" . $new['version'] . ' on the first attempt (exit ' . $code . ', ' . number_format(microtime(true) - $started, 1) . ' s)');
            bts_check($code === 0 && str_contains($stdout, 'Deployment check passed.') && !str_contains($stdout . $stderr, 'FAIL:'),
                'Its closing deployment check finishes the upgrade and passes, so the owner is shown no error');
            bts_check($diagnostics === [], 'The upgrade prints no PHP error, warning, notice or deprecation' . ($excused === [] ? '' : ' but those of v' . $previous['version'] . "'s own code, noted above")
                . ($diagnostics === [] ? '' : ":\n    " . implode("\n    ", $diagnostics)));
            if (!$completed($code, $stdout) && preg_match(BMU_RETRY, $stdout . $stderr) === 1) {
                // The upgrader kept the new files and asks for the same package
                // again. Run the retry it asks for, once, to report whether the
                // recovery completes. The first attempt has already failed above.
                fwrite(STDOUT, "  The upgrader asks for the same package again. Retrying once, as it asks, to see whether the recovery completes:\n");
                [$code, $stdout, $stderr] = ep_cli($site, $arguments);
                fwrite(STDOUT, '  ' . str_replace("\n", "\n  ", trim($stdout . "\n" . $stderr)) . "\n");
                if (!$completed($code, $stdout) && str_contains($stdout . $stderr, '--accept-different-recovery-package')) {
                    // An earlier upgrader recorded the recovery without the
                    // package's SHA-256: run the helper again as it says.
                    fwrite(STDOUT, "  The helper asks to confirm resuming the recovery with this package; the owner reruns it with --accept-different-recovery-package:\n");
                    [$code, $stdout, $stderr] = ep_cli($site, array_merge($arguments, ['--accept-different-recovery-package']));
                    fwrite(STDOUT, '  ' . str_replace("\n", "\n  ", trim($stdout . "\n" . $stderr)) . "\n");
                }
                bts_check($completed($code, $stdout), 'Retrying the same package, as the upgrader asks, completes the upgrade (exit ' . $code . ')');
            }
        } else {
            $owner = bts_login($site['id'], 'owner', EP_PASSWORD);
            $started = microtime(true);
            $upgrade = bmu_admin_upgrade($site, $owner, $new['zip']);
            $page = $upgrade['page'];
            $notices = bmu_notices((string)($page['body'] ?? ''));
            fwrite(STDOUT, '  Admin > Upgrade: ' . ($upgrade['refused'] !== '' ? $upgrade['refused'] : 'redirects ' . implode(' -> ', $upgrade['trail']) . bmu_notices_text($notices)) . "\n");
            bts_check($upgrade['ran'], 'v' . $previous['version'] . "'s Admin > Upgrade upgrades the site to v" . $new['version'] . ' on the first attempt and redirects to the upgraded code ('
                . number_format(microtime(true) - $started, 1) . ' s)' . ($upgrade['refused'] !== '' ? ': ' . $upgrade['refused'] : ''));
            if ($upgrade['signed_in_again']) {
                fwrite(STDOUT, '  NOTE The upgraded code did not keep v' . $previous['version'] . "'s session signed in, so the owner signs in again after the upgrade"
                    . (str_contains((string)($page['body'] ?? ''), 'Upgrade complete.') ? ".\n" : ", and the page does not say it completed.\n"));
            }
            $errors = preg_grep('/^(?:error|warning): /', $notices);
            bts_check($upgrade['ran'] && ($page['status'] ?? 0) === 200 && $errors === [] && ($upgrade['signed_in_again'] || str_contains((string)$page['body'], 'Upgrade complete.')),
                'The upgraded code shows the owner the upgrade complete, with no error or warning' . bmu_notices_text($notices));
            ep_check_no_errors($site, 'Admin > Upgrade');
            if (!$upgrade['ran'] && preg_match(BMU_RETRY, html_entity_decode(strip_tags((string)($page['body'] ?? '')), ENT_QUOTES, 'UTF-8')) === 1) {
                // As with the helper: the upgrader kept the new files and asks
                // for the same package again. Run the retry once, to report
                // whether the recovery completes.
                fwrite(STDOUT, "  Admin > Upgrade asks for the same package again. Retrying once, as it asks, to see whether the recovery completes:\n");
                $retry = bmu_admin_upgrade($site, $owner, $new['zip']);
                fwrite(STDOUT, '  Admin > Upgrade: ' . ($retry['refused'] !== '' ? $retry['refused'] : 'redirects ' . implode(' -> ', $retry['trail']) . bmu_notices_text(bmu_notices((string)($retry['page']['body'] ?? '')))) . "\n");
                bts_check($retry['ran'], 'Retrying the same package, as the upgrader asks, completes the upgrade');
                ep_check_no_errors($site, 'The retry');
            }
        }
        // From here the site runs the new release, and nothing is excused.
        $site['earlier'] = '';
        bmu_restart_with_new_rules($site);

        // The site now holds the new package: its version and every
        // package-managed file of its manifest, as the new package defines them.
        $manifest = json_decode((string)@file_get_contents($new['root'] . '/' . BMR_MANIFEST), true);
        $paths = array_map(static fn(array $entry): string => (string)($entry['path'] ?? ''), is_array($manifest['files'] ?? null) ? $manifest['files'] : []);
        [$filterCode, $filtered, $filterErrors] = bmr_run([PHP_BINARY, '-d', 'display_errors=stderr', '-r',
            'require $argv[1]; echo json_encode(array_values(array_filter(json_decode(stream_get_contents(STDIN), true), "bms_package_managed_software_path")));',
            $new['root'] . '/_bonumark_stream/app/functions.php'], null, (string)json_encode($paths));
        $managed = json_decode($filtered, true);
        if ($filterCode !== 0 || !is_array($managed) || $managed === []) {
            bmr_fail('Could not ask v' . $new['version'] . "'s bms_package_managed_software_path() which manifest files are package-managed: " . trim($filterErrors . $filtered));
        }
        $sha256 = array_column(is_array($manifest['files'] ?? null) ? $manifest['files'] : [], 'sha256', 'path');
        $different = [];
        foreach ($managed as $relative) {
            $file = $root . '/' . $relative;
            if (!is_file($file) || !hash_equals((string)($sha256[$relative] ?? ''), (string)hash_file('sha256', $file))) {
                $different[] = $relative;
            }
        }
        bts_check(trim((string)file_get_contents($root . '/VERSION')) === $new['version'] && $different === [],
            'The site holds v' . $new['version'] . ' and all ' . count($managed) . ' package-managed files of its manifest; the other '
            . (count($paths) - count($managed)) . ' are runtime folders the site keeps'
            . ($different === [] ? '' : ': ' . count($different) . ' missing or different' . (count($different) > 20 ? ', such as ' : ': ') . implode(', ', array_slice($different, 0, 20))));

        // A file the earlier package held and the new one does not, such as
        // a test in scripts/ of a release that still shipped its tests, is
        // gone from the site's package-managed folders. Where the upgrader
        // keeps one in its backup's _removed-software/ is reported.
        $listed = array_fill_keys($paths, true);
        $retired = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($previous['root'], FilesystemIterator::SKIP_DOTS)) as $item) {
            $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($previous['root']) + 1));
            if ($item->isFile() && $relative !== BMR_MANIFEST && !isset($listed[$relative])) {
                $retired[] = $relative;
            }
        }
        [$filterCode, $filtered, $filterErrors] = bmr_run([PHP_BINARY, '-d', 'display_errors=stderr', '-r',
            'require $argv[1]; echo json_encode(array_values(array_filter(json_decode(stream_get_contents(STDIN), true), "bms_package_managed_software_path")));',
            $new['root'] . '/_bonumark_stream/app/functions.php'], null, (string)json_encode($retired));
        $retired = json_decode($filtered, true);
        if ($filterCode !== 0 || !is_array($retired)) {
            bmr_fail('Could not ask v' . $new['version'] . "'s bms_package_managed_software_path() which of v" . $previous['version'] . "'s files are package-managed: " . trim($filterErrors . $filtered));
        }
        sort($retired, SORT_STRING);
        $left = array_values(array_filter($retired, static fn(string $relative): bool => file_exists($root . '/' . $relative)));
        $tests = array_values(array_filter($retired, static fn(string $relative): bool => str_starts_with($relative, 'scripts/')));
        $backedUp = array_values(array_filter($retired, static fn(string $relative): bool => glob($root . '/_bonumark_stream/backups/upgrades/*/_removed-software/' . $relative) !== []));
        bts_check($left === [],
            'The ' . count($retired) . ' package-managed files of v' . $previous['version'] . "'s package that v" . $new['version'] . ' does not hold, '
            . count($tests) . ' of them in scripts/, are gone from the site; the upgrade backup keeps ' . count($backedUp) . ' of them in _removed-software/'
            . ($left === [] ? '' : ': ' . count($left) . ' remain' . (count($left) > 20 ? ', such as ' : ': ') . implode(', ', array_slice($left, 0, 20))));

        [$code, $stdout, $stderr] = ep_cli($site, ['scripts/run-migrations.php', '--check']);
        bts_check($code === 0 && str_contains($stdout, 'Pending migrations: 0') && str_contains($stdout, 'Database migration state is current.') && !str_contains($stdout, 'Recovery state:')
            && ep_php_diagnostics($stdout . "\n" . $stderr) === [],
            'php scripts/run-migrations.php --check finds no pending migration and no recovery state (exit ' . $code . ')' . "\n    " . str_replace("\n", "\n    ", trim($stdout . "\n" . $stderr)));

        // Every record is still there, and the migrations changed what they change.
        $after = bmu_state($site);
        $kept = static fn(array $rows): array => array_map(static fn(array $row): array => [$row['id'], $row['slug'], $row['content_body']] + (isset($row['status']) ? [3 => $row['status']] : []), $rows);
        bts_check($kept($after['posts']) === $kept($before['posts']) && $kept($after['trash']) === $kept($before['trash']),
            'Every one of the ' . count($before['posts']) . ' posts and Pages and the ' . count($before['trash']) . ' copies in Trash keeps its slug, status and text');
        $changes = bmu_records_changes($before['records'], $after['records']);
        $onPurpose = bmu_settings_changed_on_purpose($before['records'], $after['records']);
        bts_check($changes === [], 'The upgrade keeps ' . bmu_records_summary($before['records']) . ', each as it was'
            . ($onPurpose === [] ? '' : ', apart from the settings its migrations change on purpose: ' . implode(', ', $onPurpose))
            . ($changes === [] ? '' : ":\n    " . implode("\n    ", $changes)));
        try {
            $unkeyed = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site['id'])['prefix'] . "posts` WHERE post_type = 'stream' AND sort_time IS NULL")->fetchColumn();
        } catch (PDOException) {
            $unkeyed = -1;
        }
        bts_check($unkeyed === 0, 'Every Stream Post stores its place in the Stream order' . ($unkeyed < 0 ? ': the posts table has no place to store it' : ''));
        foreach (['upgrade-heart' => 'posts', 'upgrade-tag' => 'posts', 'upgrade-trash' => 'trash'] as $slug => $table) {
            $text = BMU_POSTS[$slug][0];
            $find = static function (array $rows) use ($text): array {
                foreach ($rows as $row) {
                    if (str_starts_with(ltrim((string)$row['content_body']), $text)) {
                        return $row;
                    }
                }
                return [];
            };
            $was = (string)($find($before[$table])['title'] ?? '');
            $now = (string)($find($after[$table])['title'] ?? '');
            $word = $slug === 'upgrade-tag' ? 'tail' : '<3';
            bts_check($now !== '' && str_contains($now, $word),
                $slug . ($table === 'trash' ? ', in Trash,' : '') . ' has the title its text makes now: "' . $now . '"' . ($was === $now ? '' : ', was "' . $was . '"'));
        }
        $ledger = array_diff($after['ledger'], $before['ledger']);
        fwrite(STDOUT, '  The upgrade ran ' . count($ledger) . ' migrations: ' . implode(', ', $ledger) . "\n");

        if (bts_row($site['id'], 'users', 'username = ?', ['commenter']) === []) {
            $owner = bts_login($site['id'], 'owner', EP_PASSWORD);
            bmu_add_commenter($site, $owner);
        }
        ep_crawl_site($site, $root, false);
        ep_activitypub_on($site);
        $site['label'] .= '-ap';
        ep_crawl_site($site, $root, true);
        bts_site_stop($site['id']);
    });
}

// The sources: each version's delivered bytes, or the ZIP named.
$sources = [];
$notes = [];
if ($zips !== []) {
    $sources[] = bmu_extract($zips[0], 'previous') + ['how' => 'as given'];
    $new = bmu_extract($zips[1], 'new');
} else {
    $builds = bmr_ledger_builds(bmr_root() . '/' . BMR_LEDGER);
    $new = bmu_extract($to !== '' ? $to : bmu_test_package($build !== '' ? $build : 'HEAD'), 'new');
    $older = '';
    foreach ($builds as $entry) {
        $version = (string)$entry['version'];
        $isOlder = bmr_version_compare($version, $new['version']) < 0;
        if ($supported && bmr_version_compare($version, BMU_SUPPORTED_FROM) >= 0 && in_array('GitHub release v' . $version, (array)($entry['delivered_to'] ?? []), true)) {
            if ($isOlder) {
                $versions[] = $version;
            } else {
                // Once NEW's own version is released, the strict release steps
                // still build it: a release is never upgraded to itself.
                $notes[] = 'v' . $version . ' is a public release in the supported range, but not older than v' . $new['version'] . ', so no upgrade from it runs';
            }
        }
        if ($isOlder && ($older === '' || bmr_version_compare($version, $older) > 0)) {
            $older = $version;
        }
    }
    if ($last && $older !== '') {
        $versions[] = $older;
    }
    $versions = array_values(array_unique($versions));
    usort($versions, 'bmr_version_compare');
    foreach ($versions as $version) {
        $obtained = bmu_source_zip(bmu_ledger_entry($builds, $version));
        $sources[] = bmu_extract($obtained['zip'], 'v' . $version) + ['how' => $obtained['how']];
    }
}
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ', ' . bts_pdo()->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n"
    . 'New: v' . $new['version'] . ', ' . basename($new['zip']) . ', SHA-256 ' . $new['sha256'] . "\n");
foreach ($sources as $source) {
    fwrite(STDOUT, 'From: v' . $source['version'] . ', ' . basename($source['zip']) . ', SHA-256 ' . $source['sha256'] . ', ' . $source['how'] . "\n");
}
foreach ($notes as $note) {
    fwrite(STDOUT, 'NOTE ' . $note . ".\n");
}
$skipped = [];

$timings = [];
foreach ($sources as $source) {
    if (bmr_version_compare($new['version'], $source['version']) <= 0) {
        bmr_fail('Refused: the new package, v' . $new['version'] . ', must have a greater version than v' . $source['version'] . '. The upgrader refuses any other.', 2);
    }
    $floor = bmu_php_floor($source['root']);
    if (version_compare(PHP_VERSION, $floor, '<')) {
        $skipped[] = 'v' . $source['version'] . ': its installer needs PHP ' . $floor . ' or newer, and this is PHP ' . PHP_VERSION;
        fwrite(STDOUT, "\nSKIP v" . $source['version'] . ': its installer needs PHP ' . $floor . ' or newer, and this is PHP ' . PHP_VERSION . ".\n");
        continue;
    }
    $hasHelper = is_file($source['root'] . '/scripts/deploy-update.php');
    $upgraders = match ($path) {
        'admin' => ['admin'],
        'both' => $hasHelper ? ['helper', 'admin'] : ['admin'],
        default => [$hasHelper ? 'helper' : 'admin'],
    };
    if ($path === 'both' && !$hasHelper) {
        fwrite(STDOUT, "\nNOTE v" . $source['version'] . ' has no owner-run helper, so it upgrades with Admin > Upgrade only.' . "\n");
    }
    foreach ($upgraders as $upgrader) {
        $started = microtime(true);
        bmu_upgrade($source, $new, $upgrader);
        $timings[] = sprintf('v%s with %s: %.0f s', $source['version'], $upgrader === 'helper' ? 'the owner-run helper' : 'Admin > Upgrade', microtime(true) - $started);
    }
}

fwrite(STDOUT, "\n");
foreach ($GLOBALS['ep_statuses'] as $configuration => $statuses) {
    $counts = array_count_values(array_map('strval', $statuses));
    ksort($counts);
    fwrite(STDOUT, $configuration . ': ' . count($statuses) . ' distinct requests; statuses ' . json_encode($counts) . "\n");
}
fwrite(STDOUT, 'Requests made: ' . $GLOBALS['ep_requests'] . "\n");
foreach ($timings as $timing) {
    fwrite(STDOUT, 'Time: ' . $timing . "\n");
}
foreach ($skipped as $skip) {
    fwrite(STDOUT, 'Skipped: ' . $skip . "\n");
}
if ($timings === [] && $skipped !== []) {
    // Every source was skipped, each with its reason above: nothing failed.
    fwrite(STDOUT, "\nNo upgrade ran: every source was skipped.\n");
    exit(0);
}
bts_finish('Upgrades to v' . $new['version'] . ' from ' . implode(', ', array_map(static fn(array $source): string => 'v' . $source['version'], $sources)));
