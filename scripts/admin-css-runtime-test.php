<?php
/**
 * Dead Admin CSS runtime test (Work 57).
 *
 * A rule of the Admin stylesheets is provably dead when all three hold:
 *
 * - no markup can match it: no class, id or attribute it needs appears in the
 *   runtime PHP, JavaScript or JSON (scripts/fixtures/admin-css.php, where a
 *   name built at runtime from a known prefix or suffix counts as present);
 * - Chrome's CSS coverage never sees it match on any Admin screen, at
 *   1440 x 900 and 390 x 844, with disclosures, drawers, dialogs, menus and
 *   editor modes open (scripts/admin-tour-browser.cjs);
 * - nothing uses a custom property it defines.
 *
 * The test tours every Admin screen of disposable installs in Chrome: the
 * Admin with ActivityPub off and on, with mail configured, with an
 * interrupted upgrade, with an upgrade review, and the installer. The tour
 * runs on a copy of the tree in which every literal color of the Admin
 * stylesheets is a sentinel color of its own, so it also records which
 * color declarations are drawn. It checks that:
 *
 * - no Admin rule is provably dead, and Chrome never matched a rule the
 *   static scan finds unmatched (which would make the scan unsound);
 * - every literal color the Admin draws is a color of the Admin palette, the
 *   value of an --admin-* token of assets/admin-shell.css;
 * - the literal color declarations that are neither dead nor drawn on any
 *   toured screen are exactly the listed ones
 *   (scripts/fixtures/admin-css-unproven.json, with why each is left).
 *
 * BMS_ADMIN_CSS_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. BMS_ADMIN_CSS_REPORT
 * optionally names a directory to keep the browser logs and results.
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/admin-tour.php';
require __DIR__ . '/fixtures/admin-css.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_ADMIN_CSS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_ADMIN_CSS_REPORT') !== '';
$report = rtrim($keepReport ? (string)getenv('BMS_ADMIN_CSS_REPORT') : sys_get_temp_dir() . '/bms-admin-css-' . bin2hex(random_bytes(4)), '/');
@mkdir($report, 0700, true);

$resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fclose($pipes[0]);
stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
    bts_finish('Dead Admin CSS runtime test');
}

// The tree to tour: a copy whose Admin stylesheets draw sentinel colors.
$tree = $report . '/sentinel-tree';
bts_remove_tree($tree);
mkdir($tree, 0700, true);
bts_copy_tree($source, $tree);
$sentinels = [];
$next = 1;
foreach (bac_admin_stylesheets() as $file) {
    if (is_file($tree . '/' . $file)) {
        file_put_contents($tree . '/' . $file, bac_sentinel_sheet((string)file_get_contents($source . '/' . $file), $file, $next, $sentinels));
    }
}
file_put_contents($report . '/sentinels.json', json_encode($sentinels, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$results = bat_tour_all($tree, $report, ['coverage' => true, 'sentinels' => true]);
$findings = bac_runtime_findings($source, $results, $sentinels);
foreach ($results as $configuration => $result) {
    bts_check(is_array($result) && $result['missing'] === [], 'Chrome toured the ' . $configuration . ' configuration'
        . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing'])) . ')' : ''));
}
bts_check($findings['states'] > 200, 'The tour recorded every Admin state (' . $findings['states'] . ')');
$unsound = $findings['unsound'];
$dead = $findings['dead'];
bts_check($unsound === [], 'Chrome never matched a rule that the static scan finds no markup for (' . count($unsound) . ($unsound === [] ? '' : ': ' . implode('; ', array_slice($unsound, 0, 5))) . ')');
bts_check($dead === [], 'No Admin rule is provably dead (' . count($dead) . ($dead === [] ? '' : ', such as ' . implode('; ', array_slice($dead, 0, 8))) . ')');
$offPalette = $findings['off_palette'];
file_put_contents($report . '/off-palette.txt', implode("\n", $offPalette) . "\n");
bts_check($offPalette === [], 'Every literal color the Admin draws is an Admin palette color (' . count($offPalette) . ' off the palette'
    . ($offPalette === [] ? '' : ', such as ' . implode('; ', array_slice($offPalette, 0, 6))) . ')');
// The literal color declarations no toured screen draws and that are not
// dead, each with why it is left: scripts/fixtures/admin-css-unproven.json.
$listedUnproven = (array)(json_decode((string)file_get_contents(__DIR__ . '/fixtures/admin-css-unproven.json'), true)['declarations'] ?? []);
$unproven = $findings['unproven'];
file_put_contents($report . '/unproven.txt', implode("\n", array_map(static fn(string $key, string $why): string => $key . '    # ' . $why, array_keys($unproven), $unproven)) . "\n");
$unlisted = array_values(array_diff(array_keys($unproven), array_keys($listedUnproven)));
$stale = array_values(array_diff(array_keys($listedUnproven), array_keys($unproven)));
bts_check($unlisted === [], 'Every literal color declaration that no toured screen draws is listed as unproven (' . count($unlisted) . ' unlisted'
    . ($unlisted === [] ? '' : ', such as ' . implode('; ', array_slice($unlisted, 0, 6))) . '; all in ' . $report . '/unproven.txt)');
bts_check($stale === [], 'Every listed unproven declaration still exists and is still not drawn (' . count($stale) . ' stale'
    . ($stale === [] ? '' : ': ' . implode('; ', array_slice($stale, 0, 6))) . ')');

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Dead Admin CSS runtime test');
