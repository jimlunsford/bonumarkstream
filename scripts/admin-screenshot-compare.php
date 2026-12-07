<?php
/**
 * Admin screenshot comparison (Work 57).
 *
 * Tours every Admin screen of two application trees in Chrome, with the same
 * synthetic records, at the same site ids and addresses, and compares what
 * they draw: a full-page screenshot of every state at 1440 x 900 and
 * 390 x 844, and the computed style of every element. The states are those
 * of scripts/admin-tour-browser.cjs: every Admin screen with its disclosures
 * open, hover and keyboard focus, the phone navigation drawer, dialogs and
 * menus, the editor's modes, notices, ActivityPub on, mail configured, an
 * upgrade review and an interrupted upgrade, and the installer's steps.
 *
 * Any difference fails the comparison unless its state is listed in
 * BMS_ADMIN_SCREENSHOT_EXPECTED (comma-separated state names), as an
 * intended change. A stylesheet change that removes only dead or overridden
 * rules draws every state the same.
 *
 *   BMS_ADMIN_BASELINE_SOURCE  the tree to compare against, such as a
 *                              checkout of an earlier commit (required)
 *   BMS_ADMIN_CURRENT_SOURCE   the tree to check; this checkout by default
 *   BMS_ADMIN_SCREENSHOT_REPORT  where to keep both tours and the
 *                              differences; a temporary directory by default.
 *                              A baseline tour already there, from the same
 *                              baseline tree, is used again.
 *
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/admin-tour.php';
require __DIR__ . '/fixtures/screenshot-compare.php';
bts_require_database();

$baselineSource = rtrim((string)getenv('BMS_ADMIN_BASELINE_SOURCE'), '/');
$currentSource = rtrim((string)getenv('BMS_ADMIN_CURRENT_SOURCE') ?: dirname(__DIR__), '/');
$report = rtrim((string)getenv('BMS_ADMIN_SCREENSHOT_REPORT') ?: bts_system_temp_dir() . '/bms-admin-screenshots-' . bin2hex(random_bytes(4)), '/');
$expected = array_filter(array_map('trim', explode(',', (string)getenv('BMS_ADMIN_SCREENSHOT_EXPECTED'))));
if ($baselineSource === '' || !is_file($baselineSource . '/admin/_layout.php')) {
    fwrite(STDERR, "Set BMS_ADMIN_BASELINE_SOURCE to the application tree to compare against.\n");
    exit(2);
}
@mkdir($report, 0700, true);

/** Tour a tree into $directory with screenshots and computed styles, at $places. */
function bsc_tour(string $source, string $directory, array $places): array
{
    $results = bat_tour_all($source, $directory, ['screenshots' => true, 'styles' => true], $places);
    foreach ($results as $configuration => $result) {
        bts_check(is_array($result) && $result['missing'] === [], 'Chrome toured the ' . $configuration . ' configuration of ' . $source
            . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing'])) . ')' : ''));
    }
    return $results;
}

$places = [];
$placesFile = $report . '/places.json';
$baselineDirectory = $report . '/baseline';
$currentDirectory = $report . '/current';
// The baseline is used again only for the same tree and the same tour.
$baselineDigest = hash('sha256', bsc_tree_digest($baselineSource) . hash_file('sha256', __DIR__ . '/admin-tour-browser.cjs') . hash_file('sha256', __DIR__ . '/fixtures/admin-tour.php'));
$stored = json_decode((string)@file_get_contents($placesFile), true);
$baseline = null;
if (is_array($stored) && ($stored['baseline_digest'] ?? '') === $baselineDigest) {
    // The baseline of this tree was toured before: use it again.
    $places = (array)$stored['places'];
    $baseline = [];
    foreach (bat_configurations() as $configuration) {
        $baseline[$configuration] = json_decode((string)@file_get_contents($baselineDirectory . '/results-' . $configuration . '.json'), true);
    }
    bts_check(!in_array(null, $baseline, true), 'The stored baseline tour of ' . $baselineSource . ' is complete');
} else {
    foreach (bat_configurations() as $configuration) {
        $places[$configuration] = ['id' => 's' . bin2hex(random_bytes(4)), 'address' => bts_free_address()];
    }
    bts_remove_tree($baselineDirectory);
    $baseline = bsc_tour($baselineSource, $baselineDirectory, $places);
    file_put_contents($placesFile, json_encode(['baseline_source' => $baselineSource, 'baseline_digest' => $baselineDigest, 'places' => $places], JSON_PRETTY_PRINT));
}
bts_remove_tree($currentDirectory);
$current = bsc_tour($currentSource, $currentDirectory, $places);

[$differences, $compared] = bsc_differences(bat_configurations(), $baseline, $current, $baselineDirectory, $currentDirectory, $report);
file_put_contents($report . '/differences.json', json_encode($differences, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$unexpected = array_filter($differences, static fn(string $name): bool => !in_array(explode('@', $name)[0], $expected, true), ARRAY_FILTER_USE_KEY);
foreach ($differences as $name => $entry) {
    fwrite(STDOUT, (isset($unexpected[$name]) ? 'DIFFERENT ' : 'EXPECTED  ') . $name . ': ' . json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n");
}
bts_check($compared > 0, 'Compared ' . $compared . ' screenshots and their computed styles');
bts_check($unexpected === [], 'Every state draws the same pixels and computed styles in both trees (' . count($unexpected) . ' different; report in ' . $report . ')');
bts_finish('Admin screenshot comparison');
