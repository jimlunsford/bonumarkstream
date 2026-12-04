<?php
/**
 * Shared pieces of the screenshot comparisons: the Admin screens (Work 57,
 * scripts/admin-screenshot-compare.php) and the public pages (Work 58,
 * scripts/public-screenshot-compare.php).
 *
 * bsc_tree_digest() fingerprints the application files of a tree, so a
 * stored baseline tour is used again only for the same tree.
 * bsc_compare_png() counts the pixels two screenshots differ in.
 * bsc_differences() compares two tours, state by state at both sizes: the
 * full-page screenshot and the computed style of every element.
 */
declare(strict_types=1);

/** The application files of a tree that can change what a page draws, with their SHA-256. */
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

/**
 * Compare two tours of the same configurations, every state at both sizes:
 * its screenshot (in $baselineDirectory and $currentDirectory) and the
 * computed style of every element. Difference images go to $report.
 *
 * @return array{0: array<string, array>, 1: int} the differences by "state@size", and the number of screenshots compared
 */
function bsc_differences(array $configurations, array $baseline, array $current, string $baselineDirectory, string $currentDirectory, string $report): array
{
    $differences = [];
    $compared = 0;
    foreach ($configurations as $configuration) {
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
    return [$differences, $compared];
}
