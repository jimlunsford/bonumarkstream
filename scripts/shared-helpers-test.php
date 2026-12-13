<?php
/**
 * Byte sizes, slugs and timestamps: what each caller gets. No database or
 * server is used.
 *
 * Before Work 65G several copies made each of these. Work 65G gave each one
 * implementation. scripts/fixtures/shared-helpers-pins.json holds what each
 * caller got from its copy at Work 65F's merge (bf5ea7a); this test checks
 * that every caller still gets exactly that. On an earlier tree it reads the
 * copies, on a later one the one implementation, so it passes on both.
 *
 * - bytes: the import limits, the export's media summary and the upload
 *   ceiling (compact), media sizes, the editor and the API's upload messages
 *   (media), the X archive's staged bytes (twitter), and the WordPress post
 *   too large to read (wordpress).
 * - slugs: posts, terms, Page slug candidates, import keys, update package
 *   names, and theme names.
 * - times: import previews, scheduled-task history, the Stream's sort time,
 *   the sitemap, and the ActivityPub check for a recent task runner.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

date_default_timezone_set('America/Phoenix');
$root = dirname(__DIR__);
foreach (['database', 'media', 'import-preview', 'upgrader', 'themes', 'scheduler', 'sitemap', 'activitypub', 'importers'] as $file) {
    require_once $root . '/_bonumark_stream/app/' . $file . '.php';
}
$pins = json_decode((string)file_get_contents(__DIR__ . '/fixtures/shared-helpers-pins.json'), true, 512, JSON_THROW_ON_ERROR);

$checks = 0;
$failures = [];
function shared_helpers_same(mixed $actual, mixed $expected, string $label): void
{
    global $checks, $failures;
    $checks++;
    if ($actual === $expected) {
        return;
    }
    $failures[] = $label . ': expected ' . var_export($expected, true) . ', got ' . var_export($actual, true);
    fwrite(STDOUT, 'FAIL ' . end($failures) . "\n");
}

$oneFormatter = function_exists('bms_format_bytes');
$twitterCopy = method_exists('BMS_TwitterArchiveImporter', 'humanBytes') ? new ReflectionMethod('BMS_TwitterArchiveImporter', 'humanBytes') : null;
$twitterCopy?->setAccessible(true);
$twitter = (new ReflectionClass('BMS_TwitterArchiveImporter'))->newInstanceWithoutConstructor();
$bytes = [
    'compact' => static fn(int $b): string => $oneFormatter ? bms_format_bytes($b) : bms_format_bytes_compact($b),
    'media' => static fn(int $b): string => $oneFormatter ? bms_format_bytes($b, 'tenths') : bms_media_human_size($b),
    'twitter' => static fn(int $b): string => $twitterCopy ? $twitterCopy->invoke($twitter, $b) : bms_format_bytes($b, 'tenths'),
    // Before Work 65G the WordPress importer formatted this inline.
    'wordpress' => static fn(int $b): string => $oneFormatter ? bms_format_bytes($b, 'megabytes') : number_format($b / 1048576, 1) . ' MB',
];
foreach ($pins['bytes'] as $pin) {
    foreach ($bytes as $caller => $format) {
        shared_helpers_same($format((int)$pin['bytes']), $pin[$caller], 'Bytes ' . $pin['bytes'] . ' for ' . $caller);
    }
}
if ($oneFormatter) {
    // The importers call the one implementation in the style they used.
    $source = static fn(string $file): string => (string)file_get_contents($root . '/_bonumark_stream/app/importers/' . $file);
    shared_helpers_same(substr_count($source('TwitterArchiveImporter.php'), "bms_format_bytes(\$stagedBytes, 'tenths')"), 1, 'The X archive importer formats staged bytes in tenths');
    shared_helpers_same(substr_count($source('WordPressWxrImporter.php'), "bms_format_bytes(strlen(\$xmlItem), 'megabytes')"), 1, 'The WordPress importer formats a post too large to read in megabytes');
}

$untitled = static fn(string $slug): string => preg_match('/^untitled-\d{8}-\d{6}$/', $slug) === 1 ? 'untitled-<date>-<time>' : $slug;
$oneSlug = function_exists('bms_slug_text');
$slugs = [
    'post' => static fn(string $s): string => $untitled(bms_slugify($s)),
    'term' => static fn(string $s): string => $untitled(function_exists('bms_term_slug') ? bms_term_slug($s) : bms_slugify($s)),
    'page' => static fn(string $s): string => $oneSlug ? bms_slug_text($s) : bms_page_clean_slug_candidate($s),
    'import' => static fn(string $s): string => $oneSlug ? bms_slug_text($s) : bms_import_slug_key($s),
    'package' => static fn(string $s): string => bms_upgrade_normalize_package_name($s),
    'theme' => static fn(string $s): string => bms_theme_slug($s),
    'theme_or_empty' => static fn(string $s): string => bms_theme_slug_or_empty($s),
];
foreach ($pins['slugs'] as $pin) {
    foreach ($slugs as $caller => $slug) {
        shared_helpers_same($slug((string)$pin['text']), $pin[$caller], 'Slug of ' . json_encode($pin['text'], JSON_UNESCAPED_UNICODE) . ' for ' . $caller);
    }
}

$utc = new DateTimeZone('UTC');
$indianapolis = new DateTimeZone('America/Indiana/Indianapolis');
$times = [
    'import_preview' => static fn(string $t): ?int => bms_import_preview_timestamp($t),
    'task_history' => static fn(string $t): ?int => bms_scheduled_tasks_history_timestamp(['completed_at' => $t]),
    'sort' => static fn(string $t): ?int => bms_datetime_sort_timestamp($t),
    'sort_utc' => static fn(string $t): ?int => bms_datetime_sort_timestamp($t, $utc),
    'sort_indianapolis' => static fn(string $t): ?int => bms_datetime_sort_timestamp($t, $indianapolis),
    'sitemap' => static fn(string $t): ?int => bms_sitemap_timestamp($t),
    'sitemap_indianapolis' => static fn(string $t): ?int => bms_sitemap_timestamp($t, $indianapolis),
];
foreach ($pins['times'] as $pin) {
    foreach ($times as $caller => $time) {
        shared_helpers_same($time((string)$pin['value']), $pin[$caller], 'Time of ' . json_encode($pin['value']) . ' for ' . $caller);
    }
}
// An import preview time of only spaces reads as main's code read it, which
// depends on PHP: DateTimeImmutable reads it as now on PHP 8.3, and not on
// PHP 8.4 or 8.5. The others read 0.
$mainPreviewTimestamp = static function (string $value): int {
    try {
        return $value !== '' ? (new DateTimeImmutable($value, new DateTimeZone('UTC')))->getTimestamp() : 0;
    } catch (Throwable $e) {
        return 0;
    }
};
$before = time();
$spaces = bms_import_preview_timestamp('  ');
$mainSpaces = $mainPreviewTimestamp('  ');
$after = time();
$readsAsNow = static fn(int $time): bool => $time >= $before && $time <= $after + 1;
shared_helpers_same(
    $readsAsNow($mainSpaces) ? $readsAsNow($spaces) : $spaces === $mainSpaces,
    true,
    'An import preview time of only spaces reads as main\'s code reads it on PHP ' . PHP_VERSION . ' (' . ($readsAsNow($mainSpaces) ? 'now' : (string)$mainSpaces) . ')'
);
shared_helpers_same(bms_scheduled_tasks_history_timestamp(['completed_at' => '  ']), 0, 'A task history time of only spaces reads 0');
foreach ($pins['task_runs'] as $pin) {
    $run = ['source' => 'server_cron', 'status' => 'completed', 'completed_at' => $pin['completed_at']];
    shared_helpers_same(bms_activitypub_recent_durable_task_history([$run], 900, 1767225600), $pin['recent'], 'A task run at ' . json_encode($pin['completed_at']) . ' is recent');
    shared_helpers_same(bms_activitypub_recent_durable_task_history([$run], 900, 600), $pin['recent_near_epoch'], 'A task run at ' . json_encode($pin['completed_at']) . ' is recent near 1970');
}

fwrite(STDOUT, 'Shared helpers: ' . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
