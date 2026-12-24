<?php
/**
 * Large export and import regression test (#63).
 *
 * Two disposable sites run on PHP's built-in server with ordinary hosting
 * limits: memory_limit 128M, upload_max_filesize 2M and post_max_size 8M (the
 * PHP defaults), and a short max_execution_time on the importing site.
 *
 * - The exporting site holds a media library of more than 300 MB. Admin →
 *   Export → Full stores each media file once, in media/, and nothing under
 *   static/media/, and the export finishes within the memory limit.
 * - The importing site reports its browser upload limit. An upload larger
 *   than upload_max_filesize and a request larger than post_max_size each
 *   come back to Import with a message that names the import folder, not a
 *   blank or token error.
 * - An export in the older layout, with media both in static/media/ and in
 *   media/, imports through a browser upload, and each file is restored once.
 * - The large export, placed in the private import folder as the owner would
 *   over FTP or SFTP, is chosen in Admin and imported in resumable steps
 *   within the memory and time limits, or in one where the machine is fast
 *   enough to finish in it. Every media file comes back byte for
 *   byte at its path, with its record, and every post comes back.
 * - Import never reads outside the import folder: a path, a symbolic link, a
 *   file in a subfolder, a hidden file, and an unsupported type are refused
 *   and never listed. A folder file that changes after its preview is
 *   refused until a new preview is made.
 *
 * BMS_LARGE_IMPORT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit; never an installed
 * site. BMS_LARGE_IMPORT_TEST_MB sets the size of the large media library
 * (default 384). BMS_TEST_SITE_KEEP=1 keeps the temporary files.
 *
 * Runs against disposable installs (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Needs about three times the media library size in free disk.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();
if (!class_exists('ZipArchive') || !function_exists('imagecreatetruecolor')) {
    fwrite(STDERR, "The large import test needs the zip and gd extensions.\n");
    exit(1);
}

$source = (string)getenv('BMS_LARGE_IMPORT_TEST_SOURCE') ?: dirname(__DIR__);
$librarySizeMb = max(64, (int)(getenv('BMS_LARGE_IMPORT_TEST_MB') ?: 384));
$sites = [];

function bigimp_mb(int $bytes): string
{
    return number_format($bytes / 1048576, 1) . ' MB';
}

/**
 * One request to a test site with bts_request(), with this test's time
 * limit: 300 s unless given.
 *
 * @param array<string,mixed> $site
 * @return array{status:int,headers:list<string>,body:string,location:string}
 */
function bigimp_request(array $site, string $path, array &$cookies, ?array $form = null, int $timeout = 300): array
{
    return bts_request($site['id'], $path, $cookies, $form, ['timeout' => $timeout]);
}

/** A multipart Import upload of $bytes under $filename. */
function bigimp_upload(array $site, array &$cookies, string $filename, string $bytes): array
{
    $page = bigimp_request($site, '/admin/import.php', $cookies);
    return bts_request($site['id'], '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => [$filename, 'application/zip', $bytes]], 'timeout' => 300]);
}

/** The flash or notice text on an Admin page, as plain text. */
function bigimp_notices(string $html): string
{
    preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div></div>#s', $html, $matches);
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $matches[0])), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** True when the Import page holds a confirmable preview. */
function bigimp_has_preview(string $html): bool
{
    return str_contains($html, 'name="preview_token"');
}

/**
 * Confirm the staged import, then continue until it finishes.
 *
 * @return array{steps:int,seconds:list<float>,final:string}
 */
function bigimp_confirm_until_done(array $site, array &$cookies, array $options): array
{
    $steps = 0;
    $seconds = [];
    $final = '';
    for ($attempt = 0; $attempt < 200; $attempt++) {
        $page = bigimp_request($site, '/admin/import.php', $cookies);
        if (!bigimp_has_preview($page['body'])) {
            throw new RuntimeException('The import has no preview to continue: ' . bigimp_notices($page['body']));
        }
        $fields = array_merge(bts_form_fields($page['body'], 'name="preview_token"'), $options);
        $started = microtime(true);
        $response = bigimp_request($site, '/admin/import.php', $cookies, $fields, 600);
        $seconds[] = round(microtime(true) - $started, 2);
        $steps++;
        if ($response['status'] !== 302) {
            throw new RuntimeException('An import step answered HTTP ' . $response['status'] . ': ' . substr(strip_tags($response['body']), 0, 300));
        }
        if (!str_contains($response['location'], 'import.php')) {
            $final = bigimp_notices(bigimp_request($site, parse_url($response['location'], PHP_URL_PATH) . (parse_url($response['location'], PHP_URL_QUERY) ? '?' . parse_url($response['location'], PHP_URL_QUERY) : ''), $cookies)['body']);
            return ['steps' => $steps, 'seconds' => $seconds, 'final' => $final];
        }
        $after = bigimp_request($site, '/admin/import.php', $cookies);
        $final = bigimp_notices($after['body']);
        if (!bigimp_has_preview($after['body'])) {
            return ['steps' => $steps, 'seconds' => $seconds, 'final' => $final];
        }
        if (!str_contains($final, 'Continue Import') && !str_contains($final, 'Import batch complete')) {
            throw new RuntimeException('The import stopped: ' . $final);
        }
    }
    throw new RuntimeException('The import did not finish within 200 steps.');
}

/** Run a fixture command inside the site's own application code. */
function bigimp_fixture(array $site, string $command, array $arguments = []): array
{
    $decoded = bts_run($site['id'], BIGIMP_FIXTURE, ['command' => $command] + $arguments);
    if (!is_array($decoded)) {
        throw new RuntimeException('Fixture command ' . $command . ' failed: ' . json_encode($decoded));
    }
    return $decoded;
}

const BIGIMP_FIXTURE = <<<'PHP'
// Disposable large import fixture. Runs only inside a temporary install,
// with a memory limit of its own.
ini_set('memory_limit', '256M');
$owner = static fn(): int => (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
$addMedia = static function (string $path, string $mime, string $original, string $privacy, ?array $variants = null) use ($pdo, $prefix, $owner): void {
    $file = bms_public_path($path);
    $info = str_starts_with($mime, 'image/') ? getimagesize($file) : false;
    $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, image_variants_json, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, '', ?, ?, ?, ?, '', UTC_TIMESTAMP(), '2026-01-10 10:00:00', '2026-01-10 10:00:00')")
        ->execute([basename($path), $original, $path, $mime, filesize($file), $info ? $info[0] : null, $info ? $info[1] : null, 'Fixture ' . basename($path), $owner(), hash_file('sha256', $file), $variants ? json_encode($variants, JSON_UNESCAPED_SLASHES) : null, $privacy]);
};
$addPost = static function (string $slug, string $status, string $type, string $body, array $frontMatter = []) use ($pdo, $prefix, $owner): void {
    $section = $type === 'page' ? 'pages/' . ($status === 'published' ? 'published' : 'drafts') : ($status === 'published' ? 'published' : 'drafts');
    $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, ?, '', ?, ?, ?, ?, ?, NULL, '2026-01-10', ?, '2026-01-10 10:00:00', '2026-01-10 10:00:00', ?)")
        ->execute([$owner(), ucfirst(str_replace('-', ' ', $slug)), $slug, $status, $type, $body, json_encode($frontMatter, JSON_UNESCAPED_SLASHES), $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream', 'content/' . $section . '/' . $slug . '.md', hash('sha256', $body), $status === 'published' ? '2026-01-10 10:00:00' : null]);
};

switch ((string)($arguments['command'] ?? '')) {
    case 'seed-small':
        // A photo with a responsive size, a small PDF, and posts that use them.
        foreach (['media/2026/01', 'media/_generated/2026/01'] as $directory) {
            @mkdir(bms_public_path($directory), 0755, true);
        }
        foreach ([[640, 480, 'media/2026/01/photo.jpg'], [320, 240, 'media/_generated/2026/01/photo-320w.jpg']] as [$width, $height, $path]) {
            $image = imagecreatetruecolor($width, $height);
            for ($y = 0; $y < $height; $y += 16) {
                imagefilledrectangle($image, 0, $y, $width, $y + 15, imagecolorallocate($image, ($y * 3) % 256, 90, 200 - ($y % 150)));
            }
            imagejpeg($image, bms_public_path($path), 88);
            unset($image);
        }
        file_put_contents(bms_public_path('media/2026/01/guide.pdf'), "%PDF-1.4\n" . random_bytes(120000));
        $addMedia('media/2026/01/photo.jpg', 'image/jpeg', 'IMG_0101.JPG', 'cleaned', ['320w' => ['path' => 'media/_generated/2026/01/photo-320w.jpg', 'width' => 320, 'height' => 240]]);
        $addMedia('media/2026/01/guide.pdf', 'application/pdf', 'Field Guide.pdf', 'not_applicable');
        $addPost('small-photo-post', 'published', 'stream', "A photo.\n\n![A photo](/media/2026/01/photo.jpg)", ['featured_media' => 'media/2026/01/photo.jpg']);
        $addPost('small-guide-post', 'published', 'stream', 'Read the [field guide](/media/2026/01/guide.pdf).');
        $addPost('small-draft', 'draft', 'stream', 'A draft that stays a draft.');
        $addPost('small-page', 'published', 'page', 'A page.');
        bts_out(['seeded' => true]);
        break;

    case 'seed-large':
        // A media library of large PDF files, each under the default media
        // upload limit. Each file has its own random content.
        @mkdir(bms_public_path('media/2026/02'), 0755, true);
        $count = (int)$arguments['count'];
        $megabytes = (int)$arguments['megabytes'];
        $links = [];
        for ($index = 1; $index <= $count; $index++) {
            $path = sprintf('media/2026/02/archive-%02d.pdf', $index);
            $handle = fopen(bms_public_path($path), 'wb');
            fwrite($handle, "%PDF-1.4\n% Bonumark large import fixture " . $index . "\n");
            $block = random_bytes(1048576);
            for ($mb = 0; $mb < $megabytes; $mb++) {
                fwrite($handle, pack('N', $index * 100000 + $mb) . substr($block, 4));
            }
            fclose($handle);
            $addMedia($path, 'application/pdf', sprintf('Archive %02d.pdf', $index), 'not_applicable');
            $links[] = '[Archive ' . $index . '](/media/' . substr($path, 6) . ')';
        }
        $addPost('large-library-post', 'published', 'stream', "The archive:\n\n" . implode("\n", $links));
        bts_out(['seeded' => $count]);
        break;

    case 'media-hashes':
        // Every media library file and its record, by path.
        $files = [];
        $root = bms_public_path('media');
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            $relative = 'media/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root))), '/');
            if ($file->isFile() && !str_starts_with(basename($relative), '.')) {
                $files[$relative] = ['size' => $file->getSize(), 'sha256' => hash_file('sha256', $file->getPathname())];
            }
        }
        ksort($files);
        $records = [];
        foreach ($pdo->query('SELECT public_path, file_hash, original_filename, image_variants_json FROM `' . $prefix . 'media` ORDER BY public_path')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[(string)$row['public_path']] = ['hash' => (string)$row['file_hash'], 'original' => (string)$row['original_filename'], 'variants' => array_keys(json_decode((string)($row['image_variants_json'] ?? ''), true) ?: [])];
        }
        $posts = [];
        foreach ($pdo->query('SELECT slug, status, post_type, content_body, content_front_matter FROM `' . $prefix . 'posts` ORDER BY slug')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $frontMatter = json_decode((string)$row['content_front_matter'], true) ?: [];
            $posts[(string)$row['slug']] = [(string)$row['status'], (string)$row['post_type'], hash('sha256', trim((string)$row['content_body'])), (string)($frontMatter['featured_media'] ?? '')];
        }
        bts_out(['files' => $files, 'records' => $records, 'posts' => $posts]);
        break;

    default:
        fwrite(STDERR, "Unknown fixture command.\n");
        exit(2);
}
PHP;

/**
 * A disposable site with the given PHP limits on its loopback PHP server,
 * and its owner signed in.
 *
 * @param array<string,string> $ini
 * @return array<string,mixed>
 */
function bigimp_site(string $name, array $ini): array
{
    global $source;
    $settings = ['display_errors=0', 'log_errors=1'];
    foreach ($ini as $key => $value) {
        $settings[] = $key . '=' . $value;
    }
    $id = bts_site_start([
        'source' => $source,
        'config' => ['site_name' => 'Large Import ' . ucfirst($name)],
        'php_ini' => $settings,
        'environment' => ['PHP_CLI_SERVER_WORKERS' => '2'],
    ]);
    return ['id' => $id, 'name' => $name, 'root' => bts_site($id)['root'], 'base' => bts_site($id)['base'], 'cookies' => bts_login($id, 'owner')];
}

/**
 * Whether a ZIP entry is a media file in $folder, media/ or static/media/.
 * The folder's .htaccess is not one: opening an Admin page installs it in
 * the site's media/, as on every site, and a Full export carries it there.
 */
function bigimp_is_media_entry(string $name, string $folder): bool
{
    return str_starts_with($name, $folder) && !str_ends_with($name, '/') && $name !== $folder . '.htaccess';
}

/** Rewrite a Full export in the layout earlier versions wrote: media in static/media/ and in media/. */
function bigimp_older_layout(string $from, string $to): int
{
    copy($from, $to);
    $zip = new ZipArchive();
    if ($zip->open($to) !== true) {
        throw new RuntimeException('Could not open the export to rewrite.');
    }
    $copies = 0;
    $names = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $names[] = (string)$zip->getNameIndex($index);
    }
    foreach ($names as $name) {
        if (bigimp_is_media_entry($name, 'media/')) {
            $zip->addFromString('static/' . $name, (string)$zip->getFromName($name));
            $copies++;
        }
    }
    $info = preg_replace('/^Version: .*$/m', 'Version: 0.8.7', (string)$zip->getFromName('EXPORT.txt')) ?? '';
    $zip->addFromString('EXPORT.txt', preg_replace('/^Media: .*\n/m', '', $info) ?? $info);
    $zip->close();
    return $copies;
}

/** @return array{media:int,static_media:int,names:array<string,int>} */
function bigimp_zip_layout(string $path): array
{
    $zip = new ZipArchive();
    if ($zip->open($path) !== true) {
        throw new RuntimeException('Could not open ' . basename($path) . '.');
    }
    $layout = ['media' => 0, 'static_media' => 0, 'names' => []];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $stat = $zip->statIndex($index);
        $name = (string)$stat['name'];
        $layout['names'][$name] = (int)$stat['size'];
        if (bigimp_is_media_entry($name, 'media/')) {
            $layout['media']++;
        } elseif (bigimp_is_media_entry($name, 'static/media/')) {
            $layout['static_media']++;
        }
    }
    $zip->close();
    return $layout;
}

try {
    $work = bts_temp_dir('large-import');
    $limits = ['memory_limit' => '128M', 'upload_max_filesize' => '2M', 'post_max_size' => '8M'];
    $exporting = bigimp_site('exporting', $limits + ['max_execution_time' => '30']);
    $importing = bigimp_site('importing', $limits + ['max_execution_time' => '5']);
    $sites = [$exporting, $importing];
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . bts_pdo()->getAttribute(PDO::ATTR_SERVER_VERSION) . "\nSource: " . $source . "\nSites: memory_limit 128M, upload_max_filesize 2M, post_max_size 8M; max_execution_time 30 (exporting) and 5 (importing)\n");

    $state = ['older' => '', 'large' => ''];

    bts_section('Exports', static function () use (&$exporting, &$state, $work, $librarySizeMb): void {
        bigimp_fixture($exporting, 'seed-small');
        $form = bigimp_request($exporting, '/admin/export.php', $exporting['cookies']);
        $small = bts_request($exporting['id'], '/admin/export.php', $exporting['cookies'], ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['sink' => $work . '/small-full.zip', 'timeout' => 600]);
        bts_check($small['status'] === 200 && $small['bytes'] > 0, 'A small Full export downloads (' . bigimp_mb($small['bytes']) . ')');
        $copies = bigimp_older_layout($work . '/small-full.zip', $work . '/older-layout.zip');
        $older = bigimp_zip_layout($work . '/older-layout.zip');
        bts_check($copies === 3 && $older['media'] === 3 && $older['static_media'] === 3, 'The older-layout copy holds each of its 3 media files twice, in media/ and static/media/');
        $state['older'] = $work . '/older-layout.zip';

        $count = (int)ceil($librarySizeMb / 24);
        bigimp_fixture($exporting, 'seed-large', ['count' => $count, 'megabytes' => 24]);
        $form = bigimp_request($exporting, '/admin/export.php', $exporting['cookies']);
        $started = microtime(true);
        $large = bts_request($exporting['id'], '/admin/export.php', $exporting['cookies'], ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['sink' => $work . '/large-full.zip', 'timeout' => 600]);
        $elapsed = microtime(true) - $started;
        $layout = bigimp_zip_layout($work . '/large-full.zip');
        $library = bigimp_fixture($exporting, 'media-hashes');
        $librarySize = array_sum(array_column($library['files'], 'size'));
        bts_check($large['status'] === 200 && $librarySize > 300 * 1048576, 'The exporting site holds ' . count($library['files']) . ' media files, ' . bigimp_mb((int)$librarySize) . ' in all, and Admin → Export → Full downloads in ' . round($elapsed, 1) . ' s within memory_limit 128M');
        $once = true;
        foreach ($library['files'] as $path => $file) {
            $once = $once && ($layout['names'][$path] ?? -1) === $file['size'] && !isset($layout['names']['static/' . $path]);
        }
        bts_check($once && $layout['static_media'] === 0 && $layout['media'] === count($library['files']), 'The Full export stores each media file once, in media/, and none under static/media/');
        bts_check($large['bytes'] < $librarySize * 1.02 + 8 * 1048576, 'The Full export is about the size of the media library: ' . bigimp_mb($large['bytes']) . ' for ' . bigimp_mb((int)$librarySize) . ' of media');
        $state['large'] = $work . '/large-full.zip';
        $state['library'] = $library;
    });

    bts_section('Browser upload limits on the importing site', static function () use (&$importing): void {
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        preg_match('/data-import-upload-limit="(\d+)"/', $page['body'], $limit);
        bts_check((int)($limit[1] ?? 0) === 2 * 1048576 && str_contains($page['body'], 'This server accepts browser uploads up to 2 MB (PHP upload_max_filesize 2M, post_max_size 8M)'), 'Import shows the effective browser upload limit it detects: 2 MB, from upload_max_filesize 2M and post_max_size 8M');
        bts_check(str_contains($page['body'], 'From the import folder') && str_contains($page['body'], 'The import folder does not exist yet.') && str_contains($page['body'], '_bonumark_stream/imports/'), 'Import explains the import folder and says it does not exist yet');

        $over = bigimp_upload($importing, $importing['cookies'], 'too-big.zip', random_bytes(3 * 1048576));
        $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bts_check($over['status'] === 302 && str_contains(bigimp_notices($after['body']), 'The file is larger than this server accepts in a browser upload (2 MB). To import it, put it in the import folder, _bonumark_stream/imports/'), 'A 3 MB upload, over upload_max_filesize, comes back with a message that names the limit and the import folder');

        $overPost = bigimp_upload($importing, $importing['cookies'], 'far-too-big.zip', random_bytes(9 * 1048576));
        $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bts_check($overPost['status'] === 302 && !str_contains($overPost['body'], 'Invalid request token') && str_contains(bigimp_notices($after['body']), 'The file is larger than this server accepts in a browser upload'), 'A 9 MB request, over post_max_size, comes back with the same message instead of a token error');
        bts_check(!bigimp_has_preview($after['body']), 'Neither upload creates a preview');
    });

    bts_section('An export in the older layout', static function () use (&$importing, &$state): void {
        $upload = bigimp_upload($importing, $importing['cookies'], 'older-layout.zip', (string)file_get_contents($state['older']));
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bts_check(in_array($upload['status'], [200, 302], true) && bigimp_has_preview($page['body']) && str_contains($page['body'], 'from version 0.8.7'), 'The older-layout export uploads in a browser and makes a preview');
        $staged = glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/source.zip') ?: [];
        bts_check(count($staged) === 1, 'The uploaded export is kept in private import staging for its media restore');
        $result = bigimp_confirm_until_done($importing, $importing['cookies'], ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        bts_check(str_contains($result['final'], 'Import complete') && str_contains($result['final'], 'Restored 2 media library file(s)'), 'It imports, restoring its 2 media library files: ' . $result['final']);
        $restored = bigimp_fixture($importing, 'media-hashes');
        $expected = array_intersect_key($state['library']['files'], array_flip(['media/2026/01/photo.jpg', 'media/2026/01/guide.pdf', 'media/_generated/2026/01/photo-320w.jpg']));
        bts_check($restored['files'] === $expected, 'Each media file comes back once, byte for byte, with its responsive size, and nothing from static/media/ is restored again');
        bts_check(($restored['records']['media/2026/01/photo.jpg']['variants'] ?? []) === ['320w'] && count($restored['records']) === 2, 'The media library records come back with the responsive size');
        bts_check((glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/*') ?: []) === [], 'Finishing the import removes the kept export from staging');
    });

    bts_section('The import folder', static function () use (&$importing, &$state, $work): void {
        $folder = $importing['root'] . '/_bonumark_stream/imports';
        mkdir($folder, 0755);
        mkdir($folder . '/nested', 0755);
        rename($state['large'], $folder . '/large-full.zip');
        $state['large'] = $folder . '/large-full.zip';
        $outside = $work . '/outside.zip';
        copy($state['older'], $outside);
        symlink($outside, $folder . '/linked.zip');
        symlink($importing['root'] . '/_bonumark_stream/config.php', $folder . '/config.md');
        copy($state['older'], $folder . '/nested/inside-subfolder.zip');
        copy($state['older'], $folder . '/.hidden.zip');
        file_put_contents($folder . '/notes.php', '<?php echo "never read";');

        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        preg_match_all('/<option value="([^"]+)">/', $page['body'], $options);
        bts_check($options[1] === ['large-full.zip'] && str_contains($page['body'], 'large-full.zip ('), 'Import lists only the export in the folder, with its size and time: no symbolic links, subfolders, hidden files, or unsupported types');
        $token = bts_token($page['body']);
        $refusedAll = true;
        foreach (['../config.php', '../../_bonumark_stream/config.php', 'linked.zip', 'config.md', 'nested/inside-subfolder.zip', '.hidden.zip', 'notes.php', $outside, 'missing.zip'] as $name) {
            $response = bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => $token, 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => $name]);
            $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
            $refused = $response['status'] === 302 && !bigimp_has_preview($after['body']) && str_contains(bigimp_notices($after['body']), 'Choose a file from the import folder.');
            $refusedAll = $refusedAll && $refused;
            if (!$refused) {
                fwrite(STDOUT, '  not refused: ' . $name . "\n");
            }
        }
        bts_check($refusedAll, 'A path, a symbolic link, a subfolder file, a hidden file, an unsupported type, an outside path, and a missing name are each refused without a preview');
        bts_check(is_file($outside) && file_get_contents($folder . '/notes.php') === '<?php echo "never read";', 'Nothing outside the folder or in it was changed');
    });

    bts_section('A folder file that changes after its preview', static function () use (&$importing, &$state): void {
        $folder = $importing['root'] . '/_bonumark_stream/imports';
        copy($state['older'], $folder . '/changing.zip');
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => 'changing.zip']);
        $preview = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bts_check(bigimp_has_preview($preview['body']), 'A file in the import folder makes a preview');
        touch($folder . '/changing.zip', time() + 120);
        clearstatcache();
        $fields = array_merge(bts_form_fields($preview['body'], 'name="preview_token"'), ['target_status' => 'original', 'media_policy' => 'import', 'range_start' => '1', 'batch_size' => '0']);
        bigimp_request($importing, '/admin/import.php', $importing['cookies'], $fields);
        $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bts_check(str_contains(bigimp_notices($after['body']), 'has changed since the preview was created. Create a new preview.'), 'Confirming after the file changed is refused with a clear message');
        $clear = bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => bts_token($after['body']), 'import_action' => 'clear']);
        unlink($folder . '/changing.zip');
        bts_check($clear['status'] === 302, 'The preview is cleared');
    });

    bts_section('The large export from the import folder', static function () use (&$importing, &$state): void {
        $before = ['size' => filesize($state['large']), 'mtime' => filemtime($state['large']), 'sha256' => hash_file('sha256', $state['large'])];
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        $started = microtime(true);
        $chosen = bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => 'large-full.zip']);
        $previewSeconds = microtime(true) - $started;
        $preview = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bts_check(in_array($chosen['status'], [200, 302], true) && bigimp_has_preview($preview['body']) && str_contains($preview['body'], 'Source: large-full.zip'), 'Choosing the ' . bigimp_mb((int)$before['size']) . ' export in the import folder makes a preview in ' . number_format($previewSeconds, 2) . ' s');
        bts_check(preg_match('/Found \d+ media library file\(s\), [0-9.]+ [MG]B in all, to restore during confirmation/', $preview['body']) === 1, 'The preview reports the media to restore without copying it: ' . (preg_match('/Found [^.]+\./', $preview['body'], $found) ? $found[0] : 'no summary'));
        bts_check((glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/*') ?: []) === [], 'Nothing is copied into staging for a folder export');

        $result = bigimp_confirm_until_done($importing, $importing['cookies'], ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        fwrite(STDOUT, '  steps: ' . $result['steps'] . ', seconds per step: ' . implode(', ', $result['seconds']) . "\n");
        // The importer ends a step once it has used its share of the time
        // limit, so how many steps an import takes depends on the machine: a
        // fast one restores the whole library within the first.
        bts_check(max($result['seconds']) < 5.0, 'The import runs in ' . $result['steps'] . ' resumable step' . ($result['steps'] === 1 ? '' : 's') . ', each under max_execution_time 5 s (longest ' . max($result['seconds']) . ' s)');
        bts_check(str_contains($result['final'], 'Import complete'), 'The import completes: ' . $result['final']);

        $restored = bigimp_fixture($importing, 'media-hashes');
        $source = $state['library'];
        bts_check($restored['files'] === $source['files'], 'All ' . count($source['files']) . ' media files are back, byte for byte, at their paths (' . bigimp_mb((int)array_sum(array_column($restored['files'], 'size'))) . ')');
        $recordsMatch = true;
        foreach ($source['records'] as $path => $record) {
            $recordsMatch = $recordsMatch && ($restored['records'][$path]['hash'] ?? '') === $record['hash'] && ($restored['records'][$path]['original'] ?? '') === $record['original'];
        }
        bts_check($recordsMatch && count($restored['records']) === count($source['records']), 'Every media library record is back with its file hash and original file name');
        bts_check($restored['posts'] === $source['posts'], 'Every post, draft, and Page is back with its body and featured media');
        $after = ['size' => filesize($state['large']), 'mtime' => filemtime($state['large']), 'sha256' => hash_file('sha256', $state['large'])];
        bts_check($after === $before, 'The export in the import folder is left as it was');
        bts_check((glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/*') ?: []) === [], 'No staged copy is left behind');
    });

    $problems = [];
    foreach ($sites as $site) {
        $log = (string)@file_get_contents($site['root'] . '/http.log');
        foreach (preg_split('/\R/', $log) ?: [] as $line) {
            if (preg_match('/Allowed memory size|Maximum execution time|PHP (?:Fatal|Warning|Parse)|Uncaught/', $line) === 1
                && !str_contains($line, 'POST Content-Length of') ) {
                $problems[] = $site['name'] . ': ' . trim($line);
            }
        }
    }
    bts_check($problems === [], 'No request ran out of memory or time, and PHP logged no error (' . count($problems) . ' found)' . ($problems ? ': ' . implode(' | ', array_slice($problems, 0, 3)) : ''));
} catch (Throwable $e) {
    bts_check(false, 'The large import test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

bts_finish('Large export and import test');
