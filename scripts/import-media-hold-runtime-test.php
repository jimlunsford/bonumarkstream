<?php
/**
 * Imported media held until saved: HTTP regression test (Work 55A).
 *
 * An import that stopped between copying a media file and saving its
 * record, at a host's time or memory limit or in a crash, left the file in
 * media/ with no record. Disposable installs import through Admin → Import
 * over real HTTP, and the process serving the import is stopped with
 * SIGKILL after it has written its first media file, while that file's
 * record waits: the test holds a lock on the media table until then.
 *
 * - A Twitter/X archive whose tweet has two photos. After the sweep, every
 *   file in media/ has a record, and nothing the import held is left.
 *   Continuing the import imports the tweet once, with each photo once.
 * - A Bonumark Full export with a media library of two images. After the
 *   stop and a sweep, no file in media/ lacks a record; continuing at once
 *   restores each file once, under its own name, and nothing the stopped
 *   request held is left.
 * - The same restore, where the database saves the first file's record
 *   after the request stopped: the next sweep moves the file into place,
 *   and it is served.
 * - While an item is written, its held photo is found, and a federated
 *   import's post lists it as an attachment.
 * - What stopped requests leave in the private hold folder: a file whose
 *   record was saved (the same path and SHA-256) is moved into place at
 *   once. A file with no record, or a record of other bytes, is kept for a
 *   day and then removed. A held file never replaces a file in media/, and
 *   a symbolic link is never followed.
 *
 * The sweep runs whenever Admin → Import opens; a day is passed by moving the
 * times of the held files back two days.
 *
 * BMS_IMPORT_MEDIA_HOLD_TEST_SOURCE optionally selects the application tree
 * to test, for example a checkout of an earlier commit, to show what it
 * does. Requires the posix extension, BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER,
 * BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t* tables are
 * created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();
if (!function_exists('posix_kill')) {
    fwrite(STDERR, "The posix extension is required.\n");
    exit(1);
}

$source = (string)getenv('BMS_IMPORT_MEDIA_HOLD_TEST_SOURCE') ?: dirname(__DIR__);
const HOLD_FOLDER = '_bonumark_stream/import-staging/media-hold';

/** The request hook: the process serving an import confirmation names itself. */
function hold_request_hook(): string
{
    return <<<'PHP'
        <?php
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && str_contains((string)($_SERVER['REQUEST_URI'] ?? ''), '/admin/import.php')) {
            file_put_contents(rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/') . '/import-worker.pid', (string)getmypid());
        }
        PHP;
}

/** The files and links under $folder: relative path => full path. @return array<string,string> */
function hold_files(string $folder): array
{
    clearstatcache(true);
    if (!is_dir($folder)) {
        return [];
    }
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS)) as $item) {
        if ($item->isLink() || $item->isFile()) {
            $files[substr($item->getPathname(), strlen($folder) + 1)] = $item->getPathname();
        }
    }
    ksort($files);
    return $files;
}

/** Every file in the site's media/ folder, as media/..., without the folder's own .htaccess and .gitkeep. @return list<string> */
function hold_media_files(string $site): array
{
    $files = [];
    foreach (array_keys(hold_files(bts_site($site)['root'] . '/media')) as $relative) {
        if (!in_array($relative, ['.htaccess', '.gitkeep'], true)) {
            $files[] = 'media/' . $relative;
        }
    }
    return $files;
}

/** The files the hold folder has: what stopped requests left there. @return list<string> */
function hold_held_files(string $site): array
{
    return array_keys(hold_files(bts_site($site)['root'] . '/' . HOLD_FOLDER));
}

/** Collect every media/ path in a decoded JSON value. @param list<string> $paths */
function hold_collect_paths(mixed $value, array &$paths): void
{
    if (is_string($value) && str_starts_with($value, 'media/')) {
        $paths[] = $value;
    } elseif (is_array($value)) {
        foreach ($value as $inner) {
            hold_collect_paths($inner, $paths);
        }
    }
}

/**
 * The files in media/ that no media record names. A record names its file
 * and its recorded variants; a responsive size in media/_generated/ belongs
 * to the original it was made from.
 *
 * @return list<string>
 */
function hold_unrecorded(string $site): array
{
    $recorded = [];
    foreach (bts_pdo()->query('SELECT public_path, image_variants_json FROM `' . bts_site($site)['prefix'] . 'media`')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $paths = [(string)$row['public_path']];
        hold_collect_paths(json_decode((string)$row['image_variants_json'], true), $paths);
        foreach ($paths as $path) {
            $recorded[$path] = true;
        }
    }
    $unrecorded = [];
    foreach (hold_media_files($site) as $path) {
        $original = preg_replace('#^media/_generated/(.*)-\d+w(\.[A-Za-z0-9]+)$#', 'media/$1$2', $path) ?? $path;
        if (!isset($recorded[$path]) && !isset($recorded[$original])) {
            $unrecorded[] = $path;
        }
    }
    return $unrecorded;
}

/** Move the times of the held files and folders back two days, as if a day had passed. Links are left as they are. */
function hold_age_held_files(string $site): void
{
    $folder = bts_site($site)['root'] . '/' . HOLD_FOLDER;
    if (!is_dir($folder)) {
        return;
    }
    $then = time() - 2 * 86400;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($folder, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        if (!$item->isLink()) {
            touch($item->getPathname(), $then);
        }
    }
}

/** Open Admin → Import, which sweeps what stopped requests left. */
function hold_sweep(string $site, array &$cookies): void
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    if ($page['status'] !== 200) {
        throw new RuntimeException('Admin → Import answered HTTP ' . $page['status'] . '.');
    }
    clearstatcache(true);
}

function hold_count(string $site, string $table, string $where = '1 = 1'): int
{
    return (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . $table . '` WHERE ' . $where)->fetchColumn();
}

/** A path of a site for bts_request(), from a Location header. */
function hold_local_path(string $url): string
{
    $path = (string)parse_url($url, PHP_URL_PATH);
    $query = (string)parse_url($url, PHP_URL_QUERY);
    return $path . ($query !== '' ? '?' . $query : '');
}

/** Upload an import file and return the Import page with its preview. */
function hold_preview(string $site, array &$cookies, string $name, string $bytes): array
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => [$name, 'application/zip', $bytes]], 'timeout' => 300]);
    return bts_request($site, '/admin/import.php', $cookies, null, ['timeout' => 300]);
}

/** The fields of the preview's confirmation form, with $options. */
function hold_confirmation(string $html, array $options): array
{
    return array_merge(bts_form_fields($html, 'name="preview_token"'), $options);
}

/** Confirm and continue the preview until it ends, as the owner does. Returns the last notice. */
function hold_continue(string $site, array &$cookies, array $options): string
{
    $final = '';
    for ($steps = 0; $steps < 50; $steps++) {
        $page = bts_request($site, '/admin/import.php', $cookies, null, ['timeout' => 300]);
        if (!str_contains($page['body'], 'name="preview_token"')) {
            return $final;
        }
        $response = bts_request($site, '/admin/import.php', $cookies, hold_confirmation($page['body'], $options), ['timeout' => 300]);
        if ($response['status'] !== 302) {
            throw new RuntimeException('An import step answered HTTP ' . $response['status'] . '.');
        }
        $after = bts_request($site, hold_local_path($response['location']), $cookies);
        preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div></div>#s', $after['body'], $notices);
        $final = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[0])), ENT_QUOTES, 'UTF-8')) ?? '');
        unset($options['range_start']);
    }
    throw new RuntimeException('The import did not finish within 50 steps.');
}

/**
 * Send the confirmation $form and stop the process serving it with SIGKILL,
 * as a host's limit or a crash does, after it has written its first media
 * file and while that file's record waits: the test holds a lock on the
 * media table until the process is stopped. Its database connection is then
 * ended too, so the record is never saved; with $recordSaved, the statement
 * the database already has is left to finish, as a database does when the
 * request that sent it stops. The server is restarted.
 *
 * @return array{waited:bool,stopped:bool,written:list<string>}
 */
function hold_stop_at_first_record(string $site, array $cookies, array $form, bool $recordSaved = false): array
{
    $info = bts_site($site);
    $lock = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    // A locking read of the whole table, at REPEATABLE READ, also locks the
    // gap a new record goes in: the import's first media record waits.
    $lock->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $lock->beginTransaction();
    $lock->query('SELECT id FROM `' . $info['prefix'] . 'media` FOR UPDATE')->fetchAll();

    $socket = stream_socket_client('tcp://' . $info['address'], $error, $message, 5);
    if ($socket === false) {
        $lock->rollBack();
        throw new RuntimeException('Cannot reach the test site: ' . $message);
    }
    $pidFile = $info['root'] . '/import-worker.pid';
    @unlink($pidFile);
    $body = http_build_query($form);
    $cookie = implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    fwrite($socket, "POST /admin/import.php HTTP/1.1\r\nHost: {$info['address']}\r\nCookie: {$cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);

    // Wait until the request's first media record is waiting for the lock.
    // The process list has a statement's text while it is only prepared, too:
    // a request stopped then has not sent its record.
    $insert = '/^\s*INSERT\s+INTO\s+`?' . preg_quote($info['prefix'] . 'media', '/') . '`?\s*\(/i';
    $thread = 0;
    for ($deadline = microtime(true) + 120; $thread === 0 && microtime(true) < $deadline;) {
        foreach ($lock->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            if ($row['Command'] === 'Execute' && preg_match($insert, (string)($row['Info'] ?? '')) === 1) {
                $thread = (int)$row['Id'];
            }
        }
        if ($thread === 0) {
            usleep(20000);
        }
    }
    $written = array_merge(hold_media_files($site), array_map(static fn(string $path): string => HOLD_FOLDER . '/' . $path, hold_held_files($site)));
    $pid = (int)@file_get_contents($pidFile);
    $stopped = $thread > 0 && $pid > 1 && posix_kill($pid, 9);
    for ($wait = 0; $stopped && $wait < 200 && posix_kill($pid, 0); $wait++) {
        usleep(10000);
    }
    if ($thread > 0 && !$recordSaved) {
        try {
            $lock->exec('KILL ' . $thread);
        } catch (PDOException $e) {
            // "Unknown thread id": the database has already ended the
            // connection of the process that stopped, which is all this does.
            if ((int)($e->errorInfo[1] ?? 0) !== 1094) {
                throw $e;
            }
        }
    }
    $lock->rollBack();
    // The stopped request's database connection ends, and its transaction with it.
    for ($wait = 0; $thread > 0 && $wait < 200; $wait++) {
        if (!in_array($thread, array_map('intval', array_column($lock->query('SHOW PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC), 'Id')), true)) {
            break;
        }
        usleep(50000);
    }
    stream_set_timeout($socket, 30);
    stream_get_contents($socket);
    fclose($socket);
    bts_site_restart($site);
    return ['waited' => $thread > 0, 'stopped' => $stopped, 'written' => $written];
}

/** A JPEG of $width x $height in two colors. */
function hold_jpeg(int $width, int $height, array $rgb): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), imagecolorallocate($image, 255 - $rgb[0], 255 - $rgb[1], 255 - $rgb[2]));
    ob_start();
    imagejpeg($image, null, 88);
    return (string)ob_get_clean();
}

function hold_note(string $text): void
{
    fwrite(STDOUT, '  ' . $text . "\n");
}

/** A Full export through Admin → Export of a site with two images, their responsive sizes, and a post with both. @return array{zip:string,library:array<string,string>} */
function hold_export(string $source): array
{
    $origin = bts_site_start(['source' => $source]);
    $library = (array)bts_run($origin, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $scratch = __DIR__ . '/fixture-media';
        @mkdir($scratch, 0700, true);
        $library = [];
        $body = 'Two photos.';
        foreach (['dawn.jpg' => [200, 90, 40], 'river.jpg' => [30, 120, 200]] as $name => $rgb) {
            $image = imagecreatetruecolor(1600, 1000);
            imagefilledrectangle($image, 0, 0, 1600, 1000, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
            imagefilledellipse($image, 800, 500, 600, 400, imagecolorallocate($image, 255 - $rgb[0], 255 - $rgb[1], 255 - $rgb[2]));
            imagejpeg($image, $scratch . '/' . $name, 88);
            $media = bms_media_upload(['name' => $name, 'type' => 'image/jpeg', 'tmp_name' => $scratch . '/' . $name, 'error' => UPLOAD_ERR_OK, 'size' => filesize($scratch . '/' . $name)], 'Alt for ' . $name, 'Caption for ' . $name, ['uploaded_by' => $owner, 'generate_derivatives' => true]);
            $library[(string)$media['public_path']] = hash_file('sha256', __DIR__ . '/' . $media['public_path']);
            $body .= "\n\n" . bms_media_markdown($media);
        }
        $fields = ['title' => 'Two photos', 'slug' => 'two-photos', 'status' => 'published', 'content_type' => 'stream', 'description' => 'Two photos.', 'date' => '2026-01-05'];
        bms_upsert_database_content(bms_parse_markdown_string(bms_build_markdown_document($fields, $body)), 'published', 'two-photos.md', $owner);
        bts_out($library);
        PHP);
    $cookies = bts_login($origin);
    $form = bts_request($origin, '/admin/export.php', $cookies);
    $response = bts_request($origin, '/admin/export.php', $cookies, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    for ($steps = 1; $response['status'] === 302 && $steps < 50; $steps++) {
        $page = bts_request($origin, '/admin/export.php', $cookies);
        if (!str_contains($page['body'], 'name="export_action" value="continue"')) {
            break;
        }
        $response = bts_request($origin, '/admin/export.php', $cookies, bts_form_fields($page['body'], 'name="export_action" value="continue"'), ['timeout' => 300]);
    }
    bts_site_stop($origin);
    if ($response['status'] !== 200 || !str_starts_with($response['body'], 'PK')) {
        throw new RuntimeException('The Full export did not download (HTTP ' . $response['status'] . ').');
    }
    ksort($library);
    return ['zip' => $response['body'], 'library' => $library];
}

/** Whether each exported library file is in the site's media/ once, under its own name, with its bytes. */
function hold_library_restored(string $site, array $library): bool
{
    $rows = bts_pdo()->query('SELECT public_path FROM `' . bts_site($site)['prefix'] . 'media` ORDER BY public_path')->fetchAll(PDO::FETCH_COLUMN);
    if ($rows !== array_keys($library)) {
        return false;
    }
    clearstatcache(true);
    foreach ($library as $path => $hash) {
        $file = bts_site($site)['root'] . '/' . $path;
        if (!is_file($file) || hash_file('sha256', $file) !== $hash) {
            return false;
        }
    }
    return true;
}

$hook = sys_get_temp_dir() . '/bms-media-hold-hook-' . bin2hex(random_bytes(4)) . '.php';
file_put_contents($hook, hold_request_hook());

bts_section('A Twitter/X import stopped after its first photo was copied', static function () use ($source, $hook): void {
    $site = bts_site_start(['source' => $source, 'request_hook' => $hook]);
    $cookies = bts_login($site);

    $id = '1700000000000000123';
    $zipPath = tempnam(sys_get_temp_dir(), 'bms-media-hold-');
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('data/tweets.js', 'window.YTD.tweets.part0 = ' . json_encode([['tweet' => ['id_str' => $id, 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => 'Two photos from the archive.']]]) . ';');
    $zip->addFromString('data/tweets_media/' . $id . '-first.jpg', hold_jpeg(640, 480, [200, 90, 40]));
    $zip->addFromString('data/tweets_media/' . $id . '-second.jpg', hold_jpeg(640, 480, [30, 120, 200]));
    $zip->close();
    $archive = (string)file_get_contents($zipPath);
    unlink($zipPath);

    $options = ['media_policy' => 'import', 'duplicate_policy' => 'skip', 'range_start' => '1', 'batch_size' => '0'];
    $page = hold_preview($site, $cookies, 'twitter.zip', $archive);
    $stop = hold_stop_at_first_record($site, $cookies, hold_confirmation($page['body'], $options));
    bts_check($stop['waited'] && $stop['stopped'], 'The import was stopped while its first photo\'s record waited');
    bts_check($stop['written'] !== [], 'The first photo was copied before the import stopped (' . implode(', ', $stop['written']) . ')');
    bts_check(hold_count($site, 'posts', "post_type = 'stream'") === 0 && hold_count($site, 'media') === 0, 'The stopped import saved no post and no media record');
    $unrecorded = hold_unrecorded($site);
    hold_note('After the stop: ' . count($unrecorded) . ' file(s) in media/ without a record, ' . count(hold_held_files($site)) . ' held.');
    bts_check($unrecorded === [], 'No copied photo is in media/ without a record after the stop (' . implode(', ', $unrecorded) . ')');

    // The sweep keeps a held photo for a day, as its request may still run.
    hold_sweep($site, $cookies);
    bts_check(hold_unrecorded($site) === [] && hold_held_files($site) !== [], 'A sweep within the day keeps the held photo, and leaves no file in media/ without a record');
    hold_age_held_files($site);
    hold_sweep($site, $cookies);
    $unrecorded = hold_unrecorded($site);
    $held = hold_held_files($site);
    hold_note('After the sweep a day later: ' . count($unrecorded) . ' file(s) in media/ without a record, ' . count($held) . ' held.');
    bts_check($unrecorded === [], 'After the sweep, every file in media/ has a record (' . implode(', ', $unrecorded) . ')');
    bts_check($held === [], 'After the sweep, nothing the stopped import held is left (' . implode(', ', $held) . ')');

    // Continue Import: the tweet is imported once, with each photo once.
    $final = hold_continue($site, $cookies, $options);
    hold_note('Continue Import: ' . $final);
    $posts = bts_pdo()->query('SELECT content_body FROM `' . bts_site($site)['prefix'] . "posts` WHERE post_type = 'stream'")->fetchAll(PDO::FETCH_COLUMN);
    bts_check(count($posts) === 1, 'Continuing the import imported the tweet once (' . count($posts) . ')');
    $paths = bts_pdo()->query('SELECT public_path FROM `' . bts_site($site)['prefix'] . 'media` ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    bts_check(count($paths) === 2, 'Each photo was copied once: two media records (' . count($paths) . ')');
    $shown = $paths !== [] && count($posts) === 1;
    foreach ($paths as $path) {
        $shown = $shown && str_contains((string)$posts[0], '/' . $path) && is_file(bts_site($site)['root'] . '/' . $path);
    }
    bts_check($shown, 'The post shows both photos, and their files are in media/');
    $files = hold_media_files($site);
    bts_check(hold_unrecorded($site) === [] && count($files) === 2, 'media/ holds the two photos and nothing else (' . implode(', ', $files) . ')');
    bts_check(hold_held_files($site) === [], 'Nothing is left in the hold folder after the import');
    bts_site_stop($site);
});

$export = null;
bts_section('A Bonumark export\'s media library restore stopped after its first file', static function () use ($source, $hook, &$export): void {
    $export = hold_export($source);
    $site = bts_site_start(['source' => $source, 'request_hook' => $hook]);
    $cookies = bts_login($site);
    $options = ['target_status' => 'original', 'media_policy' => 'import', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'];
    $page = hold_preview($site, $cookies, 'export.zip', $export['zip']);
    $stop = hold_stop_at_first_record($site, $cookies, hold_confirmation($page['body'], $options));
    bts_check($stop['waited'] && $stop['stopped'], 'The restore was stopped while its first file\'s record waited');
    bts_check($stop['written'] !== [], 'The first file was restored before the import stopped (' . implode(', ', $stop['written']) . ')');
    bts_check(hold_count($site, 'media') === 0, 'The stopped restore saved no media record');
    hold_sweep($site, $cookies);
    $unrecorded = hold_unrecorded($site);
    hold_note('After the stop and a sweep: ' . count($unrecorded) . ' file(s) in media/ without a record, ' . count(hold_held_files($site)) . ' held.');
    bts_check($unrecorded === [], 'After the stop and a sweep, no restored file is in media/ without a record (' . implode(', ', $unrecorded) . ')');

    // Continue Import within the day, while the stopped request's files are held.
    $final = hold_continue($site, $cookies, $options);
    hold_note('Continue Import: ' . $final);
    $rows = bts_pdo()->query('SELECT public_path FROM `' . bts_site($site)['prefix'] . 'media` ORDER BY public_path')->fetchAll(PDO::FETCH_COLUMN);
    bts_check(hold_library_restored($site, $export['library']), 'Each library file was restored once, under its own name, with its bytes (' . implode(', ', $rows) . ')');
    bts_check(hold_count($site, 'posts', "post_type = 'stream'") === 1, 'The post was imported once');
    hold_sweep($site, $cookies);
    $unrecorded = hold_unrecorded($site);
    $held = hold_held_files($site);
    hold_note('After the import and a sweep: ' . count($unrecorded) . ' file(s) in media/ without a record, ' . count($held) . ' held.');
    bts_check($unrecorded === [], 'Every file in media/ has a record (' . implode(', ', $unrecorded) . ')');
    bts_check($held === [], 'Nothing the stopped restore held is left (' . implode(', ', $held) . ')');
    bts_check(hold_library_restored($site, $export['library']), 'The sweep left the restored files as they are');
    bts_site_stop($site);
});

bts_section('A restore stopped after its first file\'s record was saved', static function () use ($source, $hook, &$export): void {
    $export ??= hold_export($source);
    $site = bts_site_start(['source' => $source, 'request_hook' => $hook]);
    $cookies = bts_login($site);
    $options = ['target_status' => 'original', 'media_policy' => 'import', 'duplicate_policy' => 'skip', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'];
    $page = hold_preview($site, $cookies, 'export.zip', $export['zip']);
    $stop = hold_stop_at_first_record($site, $cookies, hold_confirmation($page['body'], $options), true);
    bts_check($stop['waited'] && $stop['stopped'], 'The restore was stopped while its first file\'s record waited');
    $paths = bts_pdo()->query('SELECT public_path FROM `' . bts_site($site)['prefix'] . 'media`')->fetchAll(PDO::FETCH_COLUMN);
    bts_check(count($paths) === 1, 'The database saved the first file\'s record after the request stopped (' . count($paths) . ')');
    $path = (string)($paths[0] ?? '');
    hold_note('After the stop: the record\'s file is ' . (is_file(bts_site($site)['root'] . '/' . $path) ? 'in media/' : 'not in media/') . ', ' . count(hold_held_files($site)) . ' file(s) held.');

    // The next sweep moves the held file into place at once.
    hold_sweep($site, $cookies);
    $file = bts_site($site)['root'] . '/' . $path;
    bts_check($path !== '' && is_file($file) && hash_file('sha256', $file) === ($export['library'][$path] ?? ''), 'After a sweep, the saved record\'s file is in media/ with the exported bytes');
    $served = bts_request($site, '/' . $path, $cookies);
    bts_check($served['status'] === 200 && hash('sha256', $served['body']) === ($export['library'][$path] ?? ''), 'The file is served at its address');
    bts_check(hold_unrecorded($site) === [] && hold_held_files($site) === [], 'Nothing is held, and every file in media/ has a record');

    $final = hold_continue($site, $cookies, $options);
    hold_note('Continue Import: ' . $final);
    $rows = bts_pdo()->query('SELECT public_path FROM `' . bts_site($site)['prefix'] . 'media` ORDER BY public_path')->fetchAll(PDO::FETCH_COLUMN);
    bts_check(hold_library_restored($site, $export['library']), 'Each library file was restored once, under its own name, with its bytes (' . implode(', ', $rows) . ')');
    hold_sweep($site, $cookies);
    bts_check(hold_unrecorded($site) === [] && hold_held_files($site) === [], 'After the import, nothing is held and every file in media/ has a record');
    bts_check(hold_count($site, 'posts', "post_type = 'stream'") === 1, 'The post was imported once');
    bts_site_stop($site);
});
bts_section('Held media count as there while their item is written', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $result = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/functions.php';
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/activitypub.php';
        $path = 'media/2026/02/held-photo.jpg';
        $page = ['featured_media' => $path, 'media_gallery' => [$path]];
        $result = bms_media_hold(static function () use ($arguments, $path, $page): array {
            file_put_contents(bms_media_write_target($path), base64_decode((string)$arguments['jpeg']));
            return [
                'in_media' => is_file(bms_public_path($path)),
                'found' => bms_media_resolve_existing_public_relative_from_url('/' . $path) === $path,
                'attachments' => count(bms_activitypub_post_attachments($page, 'https://example.test')),
            ];
        });
        clearstatcache(true);
        $result['placed'] = is_file(bms_public_path($path));
        bts_out($result);
        PHP, ['jpeg' => base64_encode(hold_jpeg(64, 48, [20, 40, 60]))]);
    bts_check(($result['in_media'] ?? true) === false && ($result['found'] ?? false) === true, 'While its item is written, a held photo is not in media/, and is found');
    bts_check(($result['attachments'] ?? 0) === 1, 'A federated import\'s post lists a held photo as an attachment');
    bts_check(($result['placed'] ?? false) === true, 'Once its item is saved, the photo is in media/');
    bts_site_stop($site);
});

bts_section('The sweep of what stopped requests held', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $root = bts_site($site)['root'];
    $cookies = bts_login($site);
    $bytes = [];
    foreach (['a' => [10, 20, 30], 'b' => [40, 50, 60], 'c' => [70, 80, 90], 'd' => [100, 110, 120], 'other' => [130, 140, 150], 'link' => [160, 170, 180]] as $name => $rgb) {
        $bytes[$name] = hold_jpeg(64, 48, $rgb);
    }
    $folders = [];
    foreach (['a', 'b', 'c', 'd', 'e'] as $name) {
        $folders[$name] = $root . '/' . HOLD_FOLDER . '/' . bin2hex(random_bytes(12));
        mkdir($folders[$name] . '/media/2026/01', 0700, true);
    }
    // a: its record was saved. b: no record. c: a record of other bytes.
    // d: its record was saved, but its place in media/ is taken. e: a link.
    foreach (['a', 'b', 'c', 'd'] as $name) {
        file_put_contents($folders[$name] . '/media/2026/01/held-' . $name . '.jpg', $bytes[$name]);
    }
    mkdir($root . '/media/2026/01', 0755, true);
    file_put_contents($root . '/media/2026/01/held-d.jpg', $bytes['other']);
    file_put_contents($root . '/link-target.jpg', $bytes['link']);
    symlink($root . '/link-target.jpg', $folders['e'] . '/media/2026/01/held-e.jpg');
    bts_run($site, <<<'PHP'
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, alt_text, caption, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES (?, ?, ?, 'image/jpeg', 100, 'Held', '', ?, 'cleaned', '', NOW(), NOW(), NOW())");
        foreach ($arguments as $name => $hash) {
            $insert->execute(['held-' . $name . '.jpg', 'held-' . $name . '.jpg', 'media/2026/01/held-' . $name . '.jpg', $hash]);
        }
        PHP, ['a' => hash('sha256', $bytes['a']), 'c' => hash('sha256', $bytes['other']), 'd' => hash('sha256', $bytes['d']), 'e' => hash('sha256', $bytes['link'])]);

    hold_sweep($site, $cookies);
    $placed = $root . '/media/2026/01/held-a.jpg';
    bts_check(is_file($placed) && file_get_contents($placed) === $bytes['a'] && !is_dir($folders['a']), 'A held file whose record was saved is moved into place at once');
    bts_check(is_dir($folders['b']) && is_dir($folders['c']) && is_dir($folders['e']), 'Held files without their record are kept within the day');
    bts_check(file_get_contents($root . '/media/2026/01/held-d.jpg') === $bytes['other'] && !is_dir($folders['d']), 'A held file never replaces a file in media/, and its copy is removed');
    bts_check(!file_exists($root . '/media/2026/01/held-c.jpg') && !file_exists($root . '/media/2026/01/held-e.jpg'), 'A file with a record of other bytes, and a link, are not moved into place');

    hold_age_held_files($site);
    hold_sweep($site, $cookies);
    bts_check(!is_dir($folders['b']) && !is_dir($folders['c']) && !is_dir($folders['e']), 'A day later, held files without their record are removed');
    bts_check(hold_held_files($site) === [], 'Nothing is left in the hold folder');
    bts_check(!file_exists($root . '/media/2026/01/held-b.jpg') && !file_exists($root . '/media/2026/01/held-c.jpg') && !file_exists($root . '/media/2026/01/held-e.jpg'), 'Nothing removed from the hold reached media/');
    bts_check(is_file($root . '/link-target.jpg') && file_get_contents($root . '/link-target.jpg') === $bytes['link'], 'The file a held link pointed to is untouched');
    bts_check(is_file($placed) && file_get_contents($placed) === $bytes['a'] && file_get_contents($root . '/media/2026/01/held-d.jpg') === $bytes['other'], 'Files in media/ are never removed or changed by the sweep');
    bts_site_stop($site);
});

@unlink($hook);
bts_finish('Import media hold test');
