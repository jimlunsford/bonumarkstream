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
bts_require_database();

$baselineSource = rtrim((string)getenv('BMS_ADMIN_BASELINE_SOURCE'), '/');
$currentSource = rtrim((string)getenv('BMS_ADMIN_CURRENT_SOURCE') ?: dirname(__DIR__), '/');
$report = rtrim((string)getenv('BMS_ADMIN_SCREENSHOT_REPORT') ?: sys_get_temp_dir() . '/bms-admin-screenshots-' . bin2hex(random_bytes(4)), '/');
$expected = array_filter(array_map('trim', explode(',', (string)getenv('BMS_ADMIN_SCREENSHOT_EXPECTED'))));
if ($baselineSource === '' || !is_file($baselineSource . '/admin/_layout.php')) {
    fwrite(STDERR, "Set BMS_ADMIN_BASELINE_SOURCE to the application tree to compare against.\n");
    exit(2);
}
@mkdir($report, 0700, true);

/** The application files of a tree that can change what the Admin draws, with their SHA-256. */
function bsc_tree_digest(string $root): string
{
    $hashes = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        $path = substr($file->getPathname(), strlen($root) + 1);
        if (preg_match('#^(?:\.git|scripts|docs|\.github|node_modules)/#', $path) === 1 || !$file->isFile()) {
            continue;
        }
        $hashes[$path] = hash_file('sha256', $file->getPathname());
    }
    ksort($hashes);
    return hash('sha256', json_encode($hashes));
}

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

/**
 * The pixels two PNG files differ in: their count, the largest change of one
 * color channel, and their bounding box, and an image of the difference
 * written to $diffPath.
 */
function bsc_compare_png(string $before, string $after, string $diffPath): array
{
    $a = @imagecreatefrompng($before);
    $b = @imagecreatefrompng($after);
    if ($a === false || $b === false) {
        return ['pixels' => -1, 'note' => 'unreadable'];
    }
    $width = max(imagesx($a), imagesx($b));
    $height = max(imagesy($a), imagesy($b));
    $diff = imagecreatetruecolor($width, $height);
    $red = imagecolorallocate($diff, 255, 0, 0);
    $count = 0;
    $delta = 0;
    $box = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $pa = ($x < imagesx($a) && $y < imagesy($a)) ? imagecolorat($a, $x, $y) : -1;
            $pb = ($x < imagesx($b) && $y < imagesy($b)) ? imagecolorat($b, $x, $y) : -1;
            if ($pa !== $pb) {
                $count++;
                if ($pa >= 0 && $pb >= 0) {
                    $delta = max($delta, abs(($pa >> 16 & 255) - ($pb >> 16 & 255)), abs(($pa >> 8 & 255) - ($pb >> 8 & 255)), abs(($pa & 255) - ($pb & 255)));
                } else {
                    $delta = 255;
                }
                imagesetpixel($diff, $x, $y, $red);
                $box = [min($box[0], $x), min($box[1], $y), max($box[2], $x), max($box[3], $y)];
            } elseif ($pa >= 0) {
                // The unchanged page, faint.
                $gray = intdiv((($pa >> 16) & 255) + (($pa >> 8) & 255) + ($pa & 255), 12);
                imagesetpixel($diff, $x, $y, imagecolorallocate($diff, $gray, $gray, $gray));
            }
        }
    }
    if ($count > 0) {
        imagepng($diff, $diffPath);
    }
    return ['pixels' => $count, 'largest_channel_change' => $delta, 'size' => [imagesx($a), imagesy($a), imagesx($b), imagesy($b)], 'box' => $count > 0 ? $box : null];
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

$differences = [];
$compared = 0;
foreach (bat_configurations() as $configuration) {
    $before = $baseline[$configuration] ?? null;
    $after = $current[$configuration] ?? null;
    if (!is_array($before) || !is_array($after)) {
        continue;
    }
    $states = array_values(array_unique(array_merge($before['states'], $after['states'])));
    foreach ($states as $state) {
        foreach (['desktop', 'phone'] as $size) {
            $name = $state . '@' . $size;
            $a = $baselineDirectory . '/' . $name . '.png';
            $b = $currentDirectory . '/' . $name . '.png';
            if (!is_file($a) && !is_file($b)) {
                continue;
            }
            $compared++;
            $entry = [];
            if (!is_file($a) || !is_file($b)) {
                $entry['screenshot'] = is_file($a) ? 'missing from the current tour' : 'missing from the baseline tour';
            } elseif (hash_file('sha256', $a) !== hash_file('sha256', $b)) {
                $pixels = bsc_compare_png($a, $b, $report . '/diff-' . $name . '.png');
                if ($pixels['pixels'] !== 0) {
                    $entry['screenshot'] = $pixels;
                }
            }
            $styleBefore = (array)($before['styles'][$name] ?? []);
            $styleAfter = (array)($after['styles'][$name] ?? []);
            $changed = [];
            foreach (array_unique(array_merge(array_keys($styleBefore), array_keys($styleAfter))) as $element) {
                if (($styleBefore[$element] ?? null) !== ($styleAfter[$element] ?? null)) {
                    $changed[] = $element;
                }
            }
            if ($changed !== []) {
                $entry['styles'] = ['elements' => count($changed), 'first' => array_slice($changed, 0, 5)];
            }
            if ($entry !== []) {
                $differences[$name] = $entry;
            }
        }
    }
}
file_put_contents($report . '/differences.json', json_encode($differences, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
$unexpected = array_filter($differences, static fn(string $name): bool => !in_array(explode('@', $name)[0], $expected, true), ARRAY_FILTER_USE_KEY);
foreach ($differences as $name => $entry) {
    fwrite(STDOUT, (isset($unexpected[$name]) ? 'DIFFERENT ' : 'EXPECTED  ') . $name . ': ' . json_encode($entry, JSON_UNESCAPED_SLASHES) . "\n");
}
bts_check($compared > 0, 'Compared ' . $compared . ' screenshots and their computed styles');
bts_check($unexpected === [], 'Every state draws the same pixels and computed styles in both trees (' . count($unexpected) . ' different; report in ' . $report . ')');
bts_finish('Admin screenshot comparison');
