<?php
/**
 * Import memory: HTTP regression test (Work 55A).
 *
 * Disposable installs served with memory_limit=128M and max_execution_time=30
 * preview and import, through Admin → Import from the import folder:
 *
 * - A WordPress export, a Twitter/X archive, and a generic JSON file of about
 *   BMS_IMPORT_MEMORY_MB megabytes (100 by default). Every item is imported
 *   exactly once, no request goes above a fixed memory ceiling, and the
 *   preview takes the memory a file a quarter of the size takes: memory does
 *   not grow with the file. A preview writes its items to the database in
 *   batches of up to 4 MB, so files smaller than a batch take less.
 * - A Bonumark export whose media manifest is larger than 8 MB, about 16,000
 *   files: the preview reads all of it and keeps each file's details.
 *
 * Each request's peak PHP memory, and the peak resident memory of the process
 * serving it, are printed, so a run against an earlier tree records its
 * numbers. Resident memory includes what the server process kept from earlier
 * requests and what libxml and ZipArchive allocate outside PHP's limit. A
 * file of about 1 MB is previewed first, so the scripts a preview runs are
 * compiled, and cached when OPcache is on, before anything is measured.
 *
 * BMS_IMPORT_MEMORY_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, to record its numbers.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_IMPORT_MEMORY_TEST_SOURCE') ?: dirname(__DIR__);
$largeBytes = max(10, (int)(getenv('BMS_IMPORT_MEMORY_MB') ?: 100)) * 1048576;
const IMPORT_MEMORY_SMALL_BYTES = 1048576;
const IMPORT_MEMORY_ITEM_BYTES = 20000;
const IMPORT_MEMORY_CEILING = 32 * 1048576;
/** How much more the full-size preview may take than the quarter-size one. */
const IMPORT_MEMORY_GROWTH = 2 * 1048576;

/** The request hook: each request's peak PHP memory, peak resident memory, CPU and wall time, and fatal error. */
function import_memory_hook(): string
{
    return <<<'PHP'
        <?php
        $GLOBALS['__memory_start'] = microtime(true);
        $GLOBALS['__memory_usage'] = getrusage();
        // Start this request's resident peak from what the process holds now.
        @file_put_contents('/proc/self/clear_refs', '5');
        register_shutdown_function(static function (): void {
            if (str_ends_with((string)($_SERVER['SCRIPT_FILENAME'] ?? ''), '-router.php')) {
                return;
            }
            $now = getrusage();
            $seconds = static fn(array $u): float => $u['ru_utime.tv_sec'] + $u['ru_utime.tv_usec'] / 1e6 + $u['ru_stime.tv_sec'] + $u['ru_stime.tv_usec'] / 1e6;
            $status = (string)@file_get_contents('/proc/self/status');
            $resident = preg_match('/^VmHWM:\s+(\d+) kB/m', $status, $match) === 1 ? (int)$match[1] * 1024 : 0;
            $error = error_get_last();
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/measure.log', json_encode([
                'uri' => (string)($_SERVER['REQUEST_URI'] ?? ''),
                'method' => (string)($_SERVER['REQUEST_METHOD'] ?? ''),
                'action' => (string)($_POST['import_action'] ?? ''),
                'peak' => memory_get_peak_usage(),
                'resident' => $resident,
                'cpu' => round($seconds($now) - $seconds($GLOBALS['__memory_usage']), 2),
                'wall' => round(microtime(true) - $GLOBALS['__memory_start'], 2),
                'fatal' => $error && in_array($error['type'], [E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR], true) ? $error['message'] : '',
            ]) . "\n", FILE_APPEND | LOCK_EX);
        });
        PHP;
}

/** @return list<array<string,mixed>> the requests measured since the last call */
function import_memory_measurements(string $site): array
{
    $file = bts_site($site)['root'] . '/measure.log';
    $lines = is_file($file) ? (file($file, FILE_IGNORE_NEW_LINES) ?: []) : [];
    @unlink($file);
    return array_values(array_map(static fn(string $line): array => (array)json_decode($line, true), $lines));
}

function import_memory_notices(string $html): string
{
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** The import folder of a site, where the owner puts files with FTP or SFTP. */
function import_memory_folder(string $site): string
{
    $folder = bts_site($site)['root'] . '/_bonumark_stream/imports';
    if (!is_dir($folder)) {
        mkdir($folder, 0700, true);
    }
    return $folder;
}

/** Create a preview of a file in the import folder; returns the Import page that follows. */
function import_memory_preview(string $site, array &$cookies, string $name): array
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    return bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => $name], ['timeout' => 600]);
}

/**
 * Confirm the preview and continue until it ends, as the owner does.
 *
 * @return array{steps:int,final:string}
 */
function import_memory_confirm(string $site, array &$cookies, array $options, int $limit = 200): array
{
    $final = '';
    for ($steps = 0; $steps < $limit; $steps++) {
        $page = bts_request($site, '/admin/import.php', $cookies, null, ['timeout' => 600]);
        if (!str_contains($page['body'], 'name="preview_token"')) {
            return ['steps' => $steps, 'final' => $final !== '' ? $final : import_memory_notices($page['body'])];
        }
        $response = bts_request($site, '/admin/import.php', $cookies, array_merge(bts_form_fields($page['body'], 'name="preview_token"'), $options), ['timeout' => 600]);
        if ($response['status'] !== 302) {
            throw new RuntimeException('An import step answered HTTP ' . $response['status'] . '.');
        }
        $location = $response['location'];
        if (!str_contains($location, '/admin/import.php')) {
            $after = bts_request($site, (string)parse_url($location, PHP_URL_PATH) . (parse_url($location, PHP_URL_QUERY) ? '?' . parse_url($location, PHP_URL_QUERY) : ''), $cookies);
            return ['steps' => $steps + 1, 'final' => import_memory_notices($after['body'])];
        }
        $options = array_diff_key($options, ['range_start' => true]);
    }
    throw new RuntimeException('The import did not finish within ' . $limit . ' steps.');
}

function import_memory_count(string $site, string $where): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . 'posts` WHERE ' . $where)->fetchColumn();
}

function import_memory_mb(int $bytes): string
{
    return number_format($bytes / 1048576, 1) . ' MB';
}

/** Text of about $bytes bytes for item $index, different for each item. */
function import_memory_text(int $index, int $bytes): string
{
    $sentence = 'Item ' . $index . ' says hello to the stream, with “quotes”, an ampersand & and accents: é ü ñ. ';
    return substr(str_repeat($sentence, intdiv($bytes, strlen($sentence)) + 1), 0, $bytes);
}

/**
 * Write a WordPress export of about $bytes bytes: posts with tags, and an
 * attachment after every fifth post that the post names as its featured
 * image. Returns the number of posts.
 */
function import_memory_write_wordpress(string $path, int $bytes): int
{
    $handle = fopen($path, 'wb');
    fwrite($handle, "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>\n<rss version=\"2.0\" xmlns:excerpt=\"http://wordpress.org/export/1.2/excerpt/\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:wp=\"http://wordpress.org/export/1.2/\">\n<channel>\n\t<title>Memory test</title>\n\t<wp:wxr_version>1.2</wp:wxr_version>\n");
    $posts = 0;
    for ($written = 0; $written < $bytes; $posts++) {
        $id = 1000 + $posts * 2;
        $thumbnail = $posts % 5 === 0 ? "\t\t<wp:postmeta>\n\t\t\t<wp:meta_key><![CDATA[_thumbnail_id]]></wp:meta_key>\n\t\t\t<wp:meta_value><![CDATA[" . ($id + 1) . "]]></wp:meta_value>\n\t\t</wp:postmeta>\n" : '';
        $item = "\t<item>\n\t\t<title><![CDATA[WordPress post {$posts}]]></title>\n\t\t<dc:creator><![CDATA[owner]]></dc:creator>\n\t\t<description></description>\n"
            . "\t\t<content:encoded><![CDATA[<p>" . import_memory_text($posts, IMPORT_MEMORY_ITEM_BYTES) . "</p>]]></content:encoded>\n\t\t<excerpt:encoded><![CDATA[]]></excerpt:encoded>\n"
            . "\t\t<wp:post_id>{$id}</wp:post_id>\n\t\t<wp:post_date><![CDATA[2024-05-01 12:00:00]]></wp:post_date>\n\t\t<wp:post_date_gmt><![CDATA[2024-05-01 19:00:00]]></wp:post_date_gmt>\n"
            . "\t\t<wp:post_name><![CDATA[wordpress-post-{$posts}]]></wp:post_name>\n\t\t<wp:status><![CDATA[publish]]></wp:status>\n\t\t<wp:post_type><![CDATA[post]]></wp:post_type>\n\t\t<wp:post_password><![CDATA[]]></wp:post_password>\n"
            . "\t\t<category domain=\"post_tag\" nicename=\"memory\"><![CDATA[memory]]></category>\n" . $thumbnail . "\t</item>\n";
        if ($thumbnail !== '') {
            $item .= "\t<item>\n\t\t<title><![CDATA[Image {$posts}]]></title>\n\t\t<wp:post_id>" . ($id + 1) . "</wp:post_id>\n\t\t<wp:status><![CDATA[inherit]]></wp:status>\n\t\t<wp:post_type><![CDATA[attachment]]></wp:post_type>\n\t\t<wp:attachment_url><![CDATA[https://example.com/wp-content/uploads/image-{$posts}.jpg]]></wp:attachment_url>\n\t</item>\n";
        }
        $written += fwrite($handle, $item);
    }
    fwrite($handle, "</channel>\n</rss>\n");
    fclose($handle);
    return $posts;
}

/** Write a JSON file of about $bytes bytes: {"posts": [...]}. Returns the number of records. */
function import_memory_write_json(string $path, int $bytes): int
{
    $handle = fopen($path, 'wb');
    fwrite($handle, '{"source": "memory test", "posts": [');
    $records = 0;
    for ($written = 0; $written < $bytes; $records++) {
        $written += fwrite($handle, ($records > 0 ? ",\n" : "\n") . json_encode(['title' => 'JSON record ' . $records, 'slug' => 'json-record-' . $records, 'body' => import_memory_text($records, IMPORT_MEMORY_ITEM_BYTES), 'date' => '2024-05-01T12:00:00Z', 'status' => 'published', 'tags' => ['memory']], JSON_UNESCAPED_UNICODE));
    }
    fwrite($handle, "\n]}\n");
    fclose($handle);
    return $records;
}

/**
 * Write a Twitter/X archive of about $bytes bytes, stored without
 * compression so the archive is as large as its tweet data. Each tweet
 * carries about 20 KB the importer does not use. Returns the number of tweets.
 */
function import_memory_write_twitter(string $path, int $bytes, string $work): int
{
    $data = $work . '/tweets-' . bin2hex(random_bytes(4)) . '.js';
    $handle = fopen($data, 'wb');
    fwrite($handle, 'window.YTD.tweets.part0 = [');
    $tweets = 0;
    for ($written = 0; $written < $bytes; $tweets++) {
        $id = (string)(1700000000000000000 + $tweets);
        $written += fwrite($handle, ($tweets > 0 ? ",\n" : "\n") . json_encode(['tweet' => [
            'id_str' => $id,
            'id' => $id,
            'created_at' => 'Wed May 01 12:00:00 +0000 2024',
            'full_text' => 'Tweet ' . $tweets . ' about #memory',
            'entities' => ['hashtags' => [['text' => 'memory']], 'urls' => [], 'media' => []],
            'source' => import_memory_text($tweets, IMPORT_MEMORY_ITEM_BYTES),
        ]], JSON_UNESCAPED_UNICODE));
    }
    fwrite($handle, "\n];\n");
    fclose($handle);
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('data/account.js', 'window.YTD.account.part0 = []');
    $zip->addFile($data, 'data/tweets.js');
    $zip->setCompressionName('data/tweets.js', ZipArchive::CM_STORE);
    $zip->close();
    unlink($data);
    return $tweets;
}

/**
 * Preview and import one file from the import folder; returns the numbers.
 *
 * @return array{preview:array<string,mixed>,steps:list<array<string,mixed>>,page:string,final:string}
 */
function import_memory_run(string $site, array &$cookies, string $name, bool $confirm): array
{
    import_memory_measurements($site);
    $page = import_memory_preview($site, $cookies, $name);
    $preview = array_values(array_filter(import_memory_measurements($site), static fn(array $r): bool => $r['action'] === 'preview'))[0] ?? [];
    $final = '';
    $steps = [];
    if ($confirm && str_contains($page['body'], 'name="preview_token"')) {
        $final = import_memory_confirm($site, $cookies, ['target_status' => 'published', 'duplicate_policy' => 'skip', 'preserve_dates' => '1'])['final'];
        $steps = array_values(array_filter(import_memory_measurements($site), static fn(array $r): bool => $r['action'] === 'import'));
    }
    return ['preview' => $preview, 'steps' => $steps, 'page' => $page['body'], 'final' => $final];
}

function import_memory_report(string $label, int $bytes, int $items, array $run): void
{
    $preview = $run['preview'];
    $line = sprintf('     %s, %s, %s item(s): preview %s PHP, %s resident, %.1f s CPU', $label, import_memory_mb($bytes), number_format($items), import_memory_mb((int)($preview['peak'] ?? 0)), import_memory_mb((int)($preview['resident'] ?? 0)), (float)($preview['cpu'] ?? 0));
    if (($preview['fatal'] ?? '') !== '') {
        $line .= ' (stopped: ' . $preview['fatal'] . ')';
    }
    if ($run['steps'] !== []) {
        $line .= sprintf('; %d import step(s), at most %s PHP, %s resident', count($run['steps']), import_memory_mb(max(array_column($run['steps'], 'peak'))), import_memory_mb(max(array_column($run['steps'], 'resident'))));
    }
    fwrite(STDOUT, $line . "\n");
}

$hook = sys_get_temp_dir() . '/bms-import-memory-hook-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($hook, import_memory_hook());
// OPcache leaves alone a script changed in the last two seconds by default,
// and a disposable install is a fresh copy: cache every script at once, so
// each request is measured the same way.
$limits = ['memory_limit=128M', 'max_execution_time=30', 'opcache.file_update_protection=0', 'auto_prepend_file=' . $hook];
$work = sys_get_temp_dir() . '/bms-import-memory-' . bin2hex(random_bytes(4));
mkdir($work, 0700);

$formats = [
    'WordPress' => ['file' => 'memory.xml', 'write' => static fn(string $path, int $bytes): int => import_memory_write_wordpress($path, $bytes), 'where' => "slug LIKE 'wordpress-post-%'", 'prepared' => 'WordPress post(s) for import.'],
    'Twitter/X' => ['file' => 'memory-twitter.zip', 'write' => static fn(string $path, int $bytes): int => import_memory_write_twitter($path, $bytes, $work), 'where' => "slug LIKE 'twitter-x-%'", 'prepared' => 'Twitter/X post(s) for import.'],
    'JSON' => ['file' => 'memory.json', 'write' => static fn(string $path, int $bytes): int => import_memory_write_json($path, $bytes), 'where' => "slug LIKE 'json-record-%'", 'prepared' => 'JSON record(s) for import.'],
];

foreach ($formats as $label => $format) {
    bts_section($label . ' source of about ' . import_memory_mb($largeBytes) . ' at memory_limit=128M', static function () use ($source, $limits, $label, $format, $largeBytes): void {
        $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
        $cookies = bts_login($site);
        $folder = import_memory_folder($site);

        // About 1 MB first, so the scripts a preview runs are compiled before
        // anything is measured, then a quarter of the full size.
        $sized = [];
        foreach (['small' => IMPORT_MEMORY_SMALL_BYTES, 'quarter' => intdiv($largeBytes, 4)] as $size => $target) {
            $name = $size . '-' . $format['file'];
            $count = ($format['write'])($folder . '/' . $name, $target);
            $sized[$size] = ['bytes' => (int)filesize($folder . '/' . $name), 'run' => import_memory_run($site, $cookies, $name, false)];
            import_memory_report($label, $sized[$size]['bytes'], $count, $sized[$size]['run']);
            bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($sized[$size]['run']['page']), 'import_action' => 'clear']);
            @unlink($folder . '/' . $name);
        }
        $quarter = $sized['quarter'];

        $path = $folder . '/' . $format['file'];
        $items = ($format['write'])($path, $largeBytes);
        $bytes = (int)filesize($path);
        $large = import_memory_run($site, $cookies, $format['file'], true);
        import_memory_report($label, $bytes, $items, $large);
        @unlink($path);

        $preview = $large['preview'];
        bts_check(($preview['fatal'] ?? '') === '' && str_contains($large['page'], 'Prepared ' . number_format($items) . ' ' . $format['prepared']), 'The ' . import_memory_mb($bytes) . ' preview prepares all ' . number_format($items) . ' items' . (($preview['fatal'] ?? '') !== '' ? ' (stopped: ' . $preview['fatal'] . ')' : '') . ': ' . substr(import_memory_notices($large['page']), 0, 160));
        bts_check((int)($preview['peak'] ?? PHP_INT_MAX) <= IMPORT_MEMORY_CEILING, 'The preview stays within ' . import_memory_mb(IMPORT_MEMORY_CEILING) . ' of PHP memory: ' . import_memory_mb((int)($preview['peak'] ?? 0)));
        $quarterPeak = ($quarter['run']['preview']['fatal'] ?? '') === '' ? (int)($quarter['run']['preview']['peak'] ?? 0) : 0;
        bts_check($quarterPeak > 0 && (int)($preview['peak'] ?? PHP_INT_MAX) <= $quarterPeak + IMPORT_MEMORY_GROWTH, 'Its memory does not grow with the file: ' . import_memory_mb((int)($preview['peak'] ?? 0)) . ' for ' . import_memory_mb($bytes) . ', ' . import_memory_mb((int)($quarter['run']['preview']['peak'] ?? 0)) . ' for ' . import_memory_mb($quarter['bytes']));
        $imported = import_memory_count($site, $format['where']);
        $distinct = (int)bts_pdo()->query('SELECT COUNT(DISTINCT slug) FROM `' . bts_site($site)['prefix'] . 'posts` WHERE ' . $format['where'])->fetchColumn();
        bts_check($imported === $items && $distinct === $items, 'Every item is imported once: ' . number_format($imported) . ' of ' . number_format($items) . ' (' . count($large['steps']) . ' steps)');
        bts_check($large['steps'] !== [] && max(array_column($large['steps'], 'peak')) <= IMPORT_MEMORY_CEILING && !in_array(true, array_map(static fn(array $r): bool => $r['fatal'] !== '', $large['steps']), true), 'Each import step stays within ' . import_memory_mb(IMPORT_MEMORY_CEILING) . ' of PHP memory');
        bts_site_stop($site);
    });
}

bts_section('A Bonumark export whose media manifest is larger than 8 MB', static function () use ($source, $limits): void {
    $site = bts_site_start(['source' => $source, 'php_ini' => $limits]);
    $cookies = bts_login($site);
    $path = import_memory_folder($site) . '/media-manifest.zip';
    $png = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=');
    $listed = 16000;
    $items = [];
    for ($i = 0; $i < $listed; $i++) {
        $items[] = ['public_path' => sprintf('media/2020/01/listed-%05d.jpg', $i), 'original_filename' => sprintf('Listed photo %05d.jpg', $i), 'alt_text' => 'A photo the export lists, number ' . $i . ', with a description of what it shows.', 'caption' => 'Caption ' . $i . ' for the listed photo, as the owner wrote it in the media library.', 'file_hash' => hash('sha256', (string)$i), 'privacy_status' => 'cleaned', 'privacy_note' => 'Location metadata removed.', 'created_at' => '2020-01-01 12:00:00', 'updated_at' => '2020-01-02 12:00:00', 'trashed_at' => '', 'variants' => [['label' => 'thumb', 'path' => sprintf('media/_generated/listed-%05d-thumb.jpg', $i)]]];
    }
    $items[] = ['public_path' => 'media/2024/05/kept.png', 'original_filename' => 'Kept original.png', 'alt_text' => 'The alt text the manifest keeps', 'caption' => 'The caption the manifest keeps', 'file_hash' => hash('sha256', $png), 'privacy_status' => 'cleaned', 'privacy_note' => '', 'created_at' => '2024-05-01 12:00:00', 'updated_at' => '2024-05-01 12:00:00', 'trashed_at' => '', 'variants' => []];
    $manifest = (string)json_encode(['format' => 'bonumark-media-library', 'version' => 1, 'generated_at' => '2024-05-01T12:00:00Z', 'items' => $items], JSON_UNESCAPED_SLASHES);
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('EXPORT.txt', "Bonumark Stream export\nType: markdown\nVersion: 0.8.7\n");
    $zip->addFromString('markdown/manifest.json', '{"format_version": 2}');
    $zip->addFromString('markdown/posts/published/kept.md', "---\ntitle: Kept\nslug: kept-media-post\nstatus: published\ndate: 2024-05-01\n---\nA post.\n");
    $zip->addFromString('markdown/media.json', $manifest);
    $zip->addFromString('media/2024/05/kept.png', $png);
    $zip->close();
    unset($items);

    $run = import_memory_run($site, $cookies, 'media-manifest.zip', false);
    import_memory_report('Media manifest', strlen($manifest), $listed + 1, $run);
    $page = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($run['page']), ENT_QUOTES, 'UTF-8')) ?? '');
    bts_check(strlen($manifest) > 8 * 1048576 && str_contains($page, $listed . ' media file(s) listed in this export are not included in it'), 'The preview reads the whole ' . import_memory_mb(strlen($manifest)) . ' manifest and names the ' . $listed . ' files it lists that are not in the export');
    $row = bts_pdo()->query('SELECT item_json FROM `' . bts_site($site)['prefix'] . "import_preview_media` WHERE item_json LIKE '%media/2024/05/kept.png%'")->fetchColumn();
    $kept = is_string($row) ? (array)json_decode($row, true) : [];
    bts_check(($kept['alt_text'] ?? '') === 'The alt text the manifest keeps' && ($kept['caption'] ?? '') === 'The caption the manifest keeps' && ($kept['source'] ?? '') === 'manifest', 'The included file keeps the details the manifest records: ' . json_encode(array_intersect_key($kept, ['alt_text' => 1, 'caption' => 1, 'source' => 1])));
    bts_check((int)($run['preview']['peak'] ?? PHP_INT_MAX) <= IMPORT_MEMORY_CEILING, 'The preview stays within ' . import_memory_mb(IMPORT_MEMORY_CEILING) . ' of PHP memory: ' . import_memory_mb((int)($run['preview']['peak'] ?? 0)));
    bts_site_stop($site);
});

@unlink($hook);
bts_remove_tree($work);
bts_finish('Import memory test');
