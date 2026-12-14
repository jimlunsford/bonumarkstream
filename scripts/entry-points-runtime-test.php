<?php
/**
 * Entry points answer without a PHP error (Work 60).
 *
 * Crawls every entry point of the application on two disposable sites: one
 * installed by this source's installer, and one installed by v0.8.7's
 * installer, given posts, a Page, media, a Local Place, a comment, a
 * commenter and a Remote Posting token there, and upgraded to this source as
 * the owner-run upgrade does (the files copied over, then
 * scripts/run-migrations.php --run). Each site is crawled with ActivityPub
 * off and then on. PHP logs every error, warning, notice and deprecation
 * (error_reporting=-1), and the test fails on any of them, on any answer of
 * 500 or above, and on any PHP output in a CLI tool's error stream.
 *
 * The crawl requests:
 * - the installer, step by step, and once installed its refusal;
 * - every public route and page, as a visitor, as the owner and as a
 *   commenter, and every link on those pages that stays on the site;
 * - every Admin screen, admin/*.php, as the owner, and every link on them;
 * - the public forms: a comment, a Like, the analytics collector;
 * - the Remote Posting API, with and without a token;
 * - ActivityPub: WebFinger, the actor, outbox, followers, following, a
 *   post's object and Create activity, an unsigned inbox POST, and the
 *   owner's /following/ pages;
 * - scheduled tasks: web cron, Admin's runner and the CLI runner;
 * - the owner-run tools: run-migrations.php --check and deployment-check.php.
 *
 * Every HTML answer is held to the page rules of scripts/fixtures/entry-points.php
 * (Work 62C): it carries the Content Security Policy, and holds no inline
 * script, event handler attribute or javascript: address, including a post
 * whose Markdown holds such markup. On the fresh site that includes the
 * installer's pages.
 *
 *   BMS_ENTRY_POINTS_V087      a tree of v0.8.7 (commit 2e25085), required
 *   BMS_ENTRY_POINTS_SOURCE    the tree to check; this checkout by default
 *   BMS_ENTRY_POINTS_INCLUDES  optional folder: each request's loaded PHP
 *                              files are written there, a JSON line each,
 *                              to compare two trees
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/entry-points.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_ENTRY_POINTS_SOURCE') ?: dirname(__DIR__), '/');
$v087 = rtrim((string)getenv('BMS_ENTRY_POINTS_V087'), '/');
$includes = rtrim((string)getenv('BMS_ENTRY_POINTS_INCLUDES'), '/');
if ($v087 === '' || trim((string)@file_get_contents($v087 . '/VERSION')) !== '0.8.7') {
    fwrite(STDERR, "Set BMS_ENTRY_POINTS_V087 to a tree of v0.8.7 (commit 2e25085).\n");
    exit(2);
}
if ($includes !== '') {
    @mkdir($includes, 0700, true);
}

fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . "\nSource: " . $source . "\nv0.8.7: " . $v087 . "\n");

bts_section('A site installed by this source', static function () use ($source, $includes): void {
    $site = ep_site($source, 'fresh', $includes);
    // The installer's pages and the Admin forms that add records are held to the page rules too.
    ep_pages_begin($site);
    $owner = ep_install($site);
    ep_add_records($site, $owner);
    ep_crawl_site($site, $source, false);
    ep_activitypub_on($site);
    $site['label'] = 'fresh-ap';
    ep_crawl_site($site, $source, true);
    bts_site_stop($site['id']);
});

bts_section('A site installed by v0.8.7 and upgraded to this source', static function () use ($source, $v087, $includes): void {
    $site = ep_site($v087, 'upgraded', $includes);
    // The site runs v0.8.7 until this source is copied over it: on PHP 8.4
    // and later, the deprecations of v0.8.7's own code are noted, not failed
    // (ep_split_earlier_deprecations()).
    $site['earlier'] = '0.8.7';
    $owner = ep_install($site);
    ep_add_records($site, $owner);
    $site['earlier'] = '';
    $root = bts_site($site['id'])['root'];
    bts_copy_tree($source, $root);
    // As a package of this source records its files.
    ep_write_source_manifest($source, $root);
    [$code, $stdout, $stderr] = ep_cli($site, ['scripts/run-migrations.php', '--run', '--confirm-backup', '--from-version=0.8.7']);
    $diagnostics = ep_php_diagnostics($stdout . "\n" . $stderr);
    bts_check($code === 0 && $diagnostics === [], 'upgraded: scripts/run-migrations.php --run upgrades the site without a PHP diagnostic (exit ' . $code . ')'
        . ($diagnostics === [] ? '' : ":\n    " . implode("\n    ", $diagnostics)) . ($code === 0 ? '' : "\n" . $stdout . $stderr));
    bts_site_restart($site['id']);
    ep_crawl_site($site, $source, false);
    ep_activitypub_on($site);
    $site['label'] = 'upgraded-ap';
    ep_crawl_site($site, $source, true);
    bts_site_stop($site['id']);
});

$total = 0;
foreach ($GLOBALS['ep_statuses'] as $configuration => $statuses) {
    $total += count($statuses);
    $counts = array_count_values(array_map('strval', $statuses));
    ksort($counts);
    fwrite(STDOUT, $configuration . ': ' . count($statuses) . ' distinct requests; statuses ' . json_encode($counts) . "\n");
}
fwrite(STDOUT, 'Requests made: ' . $GLOBALS['ep_requests'] . "\n");
bts_finish('Entry points test');
