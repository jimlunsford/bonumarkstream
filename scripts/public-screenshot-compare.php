<?php
/**
 * Public page screenshot comparison (Work 58).
 *
 * Tours the public pages of two application trees in Chrome, with the same
 * synthetic records, at the same site ids and addresses, and compares what
 * they draw: a full-page screenshot of every state at 1440 x 900 and
 * 390 x 844, and the computed style of every element. The states are those
 * of scripts/public-tour-browser.cjs: home, archives, posts with an image, a
 * video, a quotation and code, a pinned post, Pages, Profiles, search, the
 * 404 pages, sign-in, registration and password recovery; a commenter's
 * comment form, account and Profile editor; the owner's composer and its
 * panels, a post's menu and quick edit, and the public notices; comments
 * closed; Following with ActivityPub on; and Midnight Ledger's theme
 * settings (accent, density, content width, Page dates, menu label).
 *
 * The comparison does not depend on the date: every record has a fixed date,
 * the page clock is fixed, and the comparison fails if any state shows the
 * date the tour ran, so a baseline toured on one day compares the same on
 * another.
 *
 * Any difference fails the comparison unless its state is listed in
 * BMS_PUBLIC_SCREENSHOT_EXPECTED (comma-separated state names), as an
 * intended change.
 *
 *   BMS_PUBLIC_BASELINE_SOURCE   the tree to compare against, such as a
 *                                checkout of an earlier commit (required)
 *   BMS_PUBLIC_CURRENT_SOURCE    the tree to check; this checkout by default
 *   BMS_PUBLIC_SCREENSHOT_REPORT where to keep both tours and the
 *                                differences; a temporary directory by
 *                                default. A baseline tour already there, from
 *                                the same baseline tree and tour, is used again.
 *
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
require __DIR__ . '/fixtures/screenshot-compare.php';
bts_require_database();

$baselineSource = rtrim((string)getenv('BMS_PUBLIC_BASELINE_SOURCE'), '/');
$currentSource = rtrim((string)getenv('BMS_PUBLIC_CURRENT_SOURCE') ?: dirname(__DIR__), '/');
$report = rtrim((string)getenv('BMS_PUBLIC_SCREENSHOT_REPORT') ?: bts_system_temp_dir() . '/bms-public-screenshots-' . bin2hex(random_bytes(4)), '/');
$expected = array_filter(array_map('trim', explode(',', (string)getenv('BMS_PUBLIC_SCREENSHOT_EXPECTED'))));
if ($baselineSource === '' || !is_file($baselineSource . '/index.php') || !is_dir($baselineSource . '/_bonumark_stream')) {
    fwrite(STDERR, "Set BMS_PUBLIC_BASELINE_SOURCE to the application tree to compare against.\n");
    exit(2);
}
@mkdir($report, 0700, true);

/** The date the tour runs, as a page could show it: yesterday, today and tomorrow in UTC, in the formats Bonumark uses. */
function bpsc_run_dates(): array
{
    $dates = [];
    foreach ([-1, 0, 1] as $offset) {
        $day = time() + $offset * 86400;
        foreach (['M j, Y', 'F j, Y', 'Y-m-d', 'j M Y', 'n/j/Y'] as $format) {
            $dates[] = gmdate($format, $day);
        }
    }
    return array_values(array_unique($dates));
}

/** Tour a tree into $directory with screenshots and computed styles, at $places, and check that no state shows the date. */
function bpsc_tour(string $source, string $directory, array $places): array
{
    $results = bpt_tour_all($source, $directory, ['screenshots' => true, 'styles' => true], $places);
    $dated = [];
    foreach ($results as $configuration => $result) {
        bts_check(is_array($result) && $result['missing'] === [] && $result['errors'] === [], 'Chrome toured the ' . $configuration . ' configuration of ' . $source
            . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing']))
            . ($result['errors'] === [] ? '' : ', errors: ' . implode('; ', array_slice($result['errors'], 0, 3))) . ')' : ''));
        foreach ((array)($result['texts'] ?? []) as $state => $text) {
            foreach (bpsc_run_dates() as $date) {
                if (str_contains((string)$text, $date)) {
                    $dated[] = $state . ' (' . $date . ')';
                }
            }
        }
    }
    bts_check($dated === [], 'No state of ' . $source . ' shows the date the tour ran (' . count($dated) . ($dated === [] ? '' : ': ' . implode(', ', array_slice($dated, 0, 6))) . ')');
    return $results;
}

$places = [];
$placesFile = $report . '/places.json';
$baselineDirectory = $report . '/baseline';
$currentDirectory = $report . '/current';
// The baseline is used again only for the same tree and the same tour.
$baselineDigest = hash('sha256', bsc_tree_digest($baselineSource) . hash_file('sha256', __DIR__ . '/public-tour-browser.cjs') . hash_file('sha256', __DIR__ . '/fixtures/public-tour.php'));
$stored = json_decode((string)@file_get_contents($placesFile), true);
$baseline = null;
if (is_array($stored) && ($stored['baseline_digest'] ?? '') === $baselineDigest) {
    // The baseline of this tree was toured before: use it again.
    $places = (array)$stored['places'];
    $baseline = [];
    foreach (bpt_configurations() as $configuration) {
        $baseline[$configuration] = json_decode((string)@file_get_contents($baselineDirectory . '/results-' . $configuration . '.json'), true);
    }
    bts_check(!in_array(null, $baseline, true), 'The stored baseline tour of ' . $baselineSource . ' is complete (toured ' . (string)($stored['toured_at'] ?? 'earlier') . ')');
} else {
    foreach (bpt_configurations() as $configuration) {
        $places[$configuration] = ['id' => 's' . bin2hex(random_bytes(4)), 'address' => bts_free_address()];
    }
    bts_remove_tree($baselineDirectory);
    $baseline = bpsc_tour($baselineSource, $baselineDirectory, $places);
    file_put_contents($placesFile, json_encode(['baseline_source' => $baselineSource, 'baseline_digest' => $baselineDigest, 'places' => $places, 'toured_at' => gmdate('Y-m-d H:i') . ' UTC'], JSON_PRETTY_PRINT));
}
bts_remove_tree($currentDirectory);
$current = bpsc_tour($currentSource, $currentDirectory, $places);

[$differences, $compared] = bsc_differences(bpt_configurations(), $baseline, $current, $baselineDirectory, $currentDirectory, $report);
file_put_contents($report . '/differences.json', json_encode($differences, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$unexpected = array_filter($differences, static fn(string $name): bool => !in_array(explode('@', $name)[0], $expected, true), ARRAY_FILTER_USE_KEY);
foreach ($differences as $name => $entry) {
    fwrite(STDOUT, (isset($unexpected[$name]) ? 'DIFFERENT ' : 'EXPECTED  ') . $name . ': ' . json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n");
}
bts_check($compared > 0, 'Compared ' . $compared . ' screenshots and their computed styles');
bts_check($unexpected === [], 'Every state draws the same pixels and computed styles in both trees (' . count($unexpected) . ' different; report in ' . $report . ')');
bts_finish('Public page screenshot comparison');
