<?php
/**
 * Dead theme CSS runtime test (Work 58).
 *
 * A rule of the bundled theme's stylesheet is provably dead when all three
 * hold:
 *
 * - no markup can match it: no class, id or attribute it needs appears in the
 *   runtime PHP, JavaScript or JSON (scripts/fixtures/theme-css.php, with the
 *   analyzer of scripts/fixtures/admin-css.php, where a name built at
 *   runtime from a known prefix or suffix counts as present);
 * - Chrome's CSS coverage never sees it match on any public page, at
 *   1440 x 900 and 390 x 844, with the menus, composer panels, quick edit and
 *   forms open, and with every hover, focus and active state of the theme's
 *   rules forced on (scripts/public-tour-browser.cjs);
 * - nothing uses a custom property it defines.
 *
 * The test tours the public pages of disposable installs in Chrome, in each
 * configuration of scripts/fixtures/public-tour.php: comments open, comments
 * closed, Following with ActivityPub on, and Midnight Ledger's theme
 * settings. It checks that no rule of Midnight Ledger's stylesheet is
 * provably dead, and that Chrome never matched a rule the static scan finds
 * unmatched, which would make the scan unsound.
 *
 * BMS_THEME_CSS_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. BMS_THEME_CSS_REPORT
 * optionally names a directory to keep the browser logs and results.
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
require __DIR__ . '/fixtures/theme-css.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_THEME_CSS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_THEME_CSS_REPORT') !== '';
$report = rtrim($keepReport ? (string)getenv('BMS_THEME_CSS_REPORT') : sys_get_temp_dir() . '/bms-theme-css-' . bin2hex(random_bytes(4)), '/');
@mkdir($report, 0700, true);

$resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
fclose($pipes[0]);
stream_get_contents($pipes[1]);
stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
    bts_finish('Dead theme CSS runtime test');
}

$results = bpt_tour_all($source, $report, ['coverage' => true]);
foreach ($results as $configuration => $result) {
    bts_check(is_array($result) && $result['missing'] === [], 'Chrome toured the ' . $configuration . ' configuration'
        . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing'])) . ')' : ''));
}
$stylesheets = btc_theme_stylesheets($source);
bts_check($stylesheets !== [], 'Midnight Ledger declares its stylesheets (' . implode(', ', $stylesheets) . ')');
foreach ($stylesheets as $file) {
    $findings = btc_runtime_findings($source, $file, $results);
    bts_check($findings['states'] > 100 && $findings['covered'] > 0, 'The tour recorded every public state and the rules of ' . $file . ' it matched ('
        . $findings['states'] . ' states, ' . $findings['covered'] . ' rules matched)');
    $unsound = $findings['unsound'];
    $dead = $findings['dead'];
    file_put_contents($report . '/dead.txt', implode("\n", $dead) . "\n", FILE_APPEND);
    bts_check($unsound === [], 'Chrome never matched a rule of ' . $file . ' that the static scan finds no markup for (' . count($unsound) . ($unsound === [] ? '' : ': ' . implode('; ', array_slice($unsound, 0, 5))) . ')');
    bts_check($dead === [], 'No rule of ' . $file . ' is provably dead (' . count($dead) . ($dead === [] ? '' : ', such as ' . implode('; ', array_slice($dead, 0, 8))) . ')');
}

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Dead theme CSS runtime test');
