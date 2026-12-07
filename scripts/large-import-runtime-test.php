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
 *   within the memory and time limits. Every media file comes back byte for
 *   byte at its path, with its record, and every post comes back.
 * - Import never reads outside the import folder: a path, a symbolic link, a
 *   file in a subfolder, a hidden file, and an unsupported type are refused
 *   and never listed. A folder file that changes after its preview is
 *   refused until a new preview is made.
 *
 * BMS_LARGE_IMPORT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit; never an installed
 * site. BMS_LARGE_IMPORT_TEST_MB sets the size of the large media library
 * (default 384). BMS_LARGE_IMPORT_TEST_KEEP=1 keeps the temporary files.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_bigimp_ci_* tables are created and
 * removed. Needs about three times the media library size in free disk.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}
if ((string)getenv('BMS_DB_DANGER_RESET') !== '1') {
    fwrite(STDERR, "Refusing to run without BMS_DB_DANGER_RESET=1.\n");
    exit(1);
}
foreach (['BMS_DB_HOST', 'BMS_DB_NAME', 'BMS_DB_USER'] as $required) {
    if ((string)getenv($required) === '') {
        fwrite(STDERR, $required . " is required.\n");
        exit(1);
    }
}
if (!class_exists('ZipArchive') || !function_exists('imagecreatetruecolor')) {
    fwrite(STDERR, "The large import test needs the zip and gd extensions.\n");
    exit(1);
}

$source = (string)getenv('BMS_LARGE_IMPORT_TEST_SOURCE') ?: dirname(__DIR__);
$work = sys_get_temp_dir() . '/bms-large-import-' . bin2hex(random_bytes(6));
$librarySizeMb = max(64, (int)(getenv('BMS_LARGE_IMPORT_TEST_MB') ?: 384));
$sites = [];
$pdo = null;
$checks = 0;
$failures = [];
const BIGIMP_PASSWORD = 'Large-Import-Owner-50!';

function bigimp_expect(bool $condition, string $label): void
{
    global $checks, $failures;
    $checks++;
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
    if (!$condition) {
        $failures[] = $label;
    }
}

function bigimp_section(string $label, callable $callback): void
{
    fwrite(STDOUT, "\n== {$label}\n");
    try {
        $callback();
    } catch (Throwable $e) {
        bigimp_expect(false, $label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ' @' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    }
}

function bigimp_remove_tree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        @unlink($path);
        return;
    }
    if (!is_dir($path)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $file) {
        $file->isDir() && !$file->isLink() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
    }
    @rmdir($path);
}

function bigimp_mb(int $bytes): string
{
    return number_format($bytes / 1048576, 1) . ' MB';
}

/** @return array{status:int,location:string} */
function bigimp_headers(array $headerLines, array &$cookies): array
{
    preg_match('#^HTTP/\S+\s+(\d{3})#', $headerLines[0] ?? '', $status);
    $location = '';
    foreach ($headerLines as $header) {
        if (preg_match('/^Set-Cookie:\s*([^=;]+)=([^;]*)/i', $header, $match)) {
            if ($match[2] === '' || $match[2] === 'deleted') {
                unset($cookies[$match[1]]);
            } else {
                $cookies[$match[1]] = $match[2];
            }
        }
        if (stripos($header, 'Location:') === 0) {
            $location = trim(substr($header, 9));
        }
    }
    return ['status' => (int)($status[1] ?? 0), 'location' => $location];
}

/**
 * @param array<string,mixed> $site
 * @return array{status:int,body:string,location:string}
 */
function bigimp_request(array $site, string $path, array &$cookies, ?array $form = null, int $timeout = 300, ?string $rawBody = null, string $contentType = ''): array
{
    $headers = ['User-Agent: Bonumark Large Import Regression', 'Connection: close'];
    if ($cookies !== []) {
        $headers[] = 'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies));
    }
    $options = ['method' => $form === null && $rawBody === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => $timeout];
    if ($rawBody !== null) {
        $headers[] = 'Content-Type: ' . $contentType;
        $options['content'] = $rawBody;
    } elseif ($form !== null) {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        $options['content'] = http_build_query($form);
    }
    $options['header'] = implode("\r\n", $headers);
    // Headers come from the stream; PHP 8.5 deprecates the variable file_get_contents() fills.
    $stream = @fopen($site['base'] . $path, 'rb', false, stream_context_create(['http' => $options]));
    $body = $stream === false ? false : stream_get_contents($stream);
    $responseHeaders = $stream === false ? [] : (array)(stream_get_meta_data($stream)['wrapper_data'] ?? []);
    if ($stream !== false) {
        fclose($stream);
    }
    if ($body === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('HTTP request failed: ' . $path);
    }
    return bigimp_headers($responseHeaders, $cookies) + ['body' => $body];
}

/** POST a form and stream the response body to $destination. */
function bigimp_download(array $site, string $path, array &$cookies, array $form, string $destination): array
{
    $headers = ['User-Agent: Bonumark Large Import Regression', 'Connection: close', 'Content-Type: application/x-www-form-urlencoded',
        'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies))];
    $context = stream_context_create(['http' => ['method' => 'POST', 'content' => http_build_query($form), 'header' => implode("\r\n", $headers), 'ignore_errors' => true, 'follow_location' => 0, 'timeout' => 600]]);
    $input = @fopen($site['base'] . $path, 'rb', false, $context);
    $responseHeaders = $input === false ? [] : (array)(stream_get_meta_data($input)['wrapper_data'] ?? []);
    if ($input === false || !isset($responseHeaders[0])) {
        throw new RuntimeException('Download failed: ' . $path);
    }
    $result = bigimp_headers($responseHeaders, $cookies);
    $output = fopen($destination, 'wb');
    $bytes = stream_copy_to_stream($input, $output);
    fclose($input);
    fclose($output);
    return $result + ['bytes' => (int)$bytes];
}

/** A multipart Import upload of $bytes under $filename. */
function bigimp_upload(array $site, array &$cookies, string $filename, string $bytes): array
{
    $page = bigimp_request($site, '/admin/import.php', $cookies);
    $boundary = 'bms-bigimp-' . bin2hex(random_bytes(12));
    $body = '';
    foreach (['csrf_token' => bigimp_token($page['body']), 'import_action' => 'preview', 'import_source' => 'upload'] as $key => $value) {
        $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"$key\"\r\n\r\n$value\r\n";
    }
    $body .= "--$boundary\r\nContent-Disposition: form-data; name=\"import_file\"; filename=\"$filename\"\r\nContent-Type: application/zip\r\n\r\n$bytes\r\n--$boundary--\r\n";
    return bigimp_request($site, '/admin/import.php', $cookies, null, 300, $body, 'multipart/form-data; boundary=' . $boundary);
}

function bigimp_token(string $html): string
{
    if (!preg_match('/name="csrf_token"\s+value="([^"]+)"/', $html, $match)) {
        throw new RuntimeException('Missing CSRF token in rendered form.');
    }
    return html_entity_decode($match[1], ENT_QUOTES, 'UTF-8');
}

/** Every named field of the first form that contains $marker, as a browser submits it. */
function bigimp_form_fields(string $html, string $marker): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    foreach ($document->getElementsByTagName('form') as $form) {
        if (!str_contains($document->saveHTML($form), $marker)) {
            continue;
        }
        $fields = [];
        $xpath = new DOMXPath($document);
        foreach ($xpath->query('.//input[@name] | .//select[@name]', $form) as $element) {
            $name = $element->getAttribute('name');
            if (strtolower($element->nodeName) === 'input') {
                $type = strtolower($element->getAttribute('type'));
                if ((in_array($type, ['checkbox', 'radio'], true) && !$element->hasAttribute('checked')) || in_array($type, ['submit', 'button', 'file'], true)) {
                    continue;
                }
                $fields[$name] = $element->getAttribute('value');
                continue;
            }
            $selected = '';
            foreach ($element->getElementsByTagName('option') as $index => $option) {
                if ($index === 0 || $option->hasAttribute('selected')) {
                    $selected = $option->getAttribute('value');
                }
                if ($option->hasAttribute('selected')) {
                    break;
                }
            }
            $fields[$name] = $selected;
        }
        return $fields;
    }
    throw new RuntimeException('No form contains ' . $marker . '.');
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
        $fields = array_merge(bigimp_form_fields($page['body'], 'name="preview_token"'), $options);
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

function bigimp_fixture(array $site, string $command, array $arguments = []): array
{
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'memory_limit=256M', $site['root'] . '/bigimp-fixture.php', $command, json_encode($arguments)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $site['root']);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the fixture command ' . $command . '.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    $decoded = json_decode((string)$output, true);
    if ($status !== 0 || !is_array($decoded)) {
        throw new RuntimeException('Fixture command ' . $command . ' failed: ' . trim((string)$errors . ' ' . (string)$output));
    }
    return $decoded;
}

const BIGIMP_FIXTURE = <<<'PHP'
<?php
// Disposable large import fixture. Runs only inside a temporary install.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { exit; }
require __DIR__ . '/_bonumark_stream/app/database.php';
bms_apply_site_timezone();
$arguments = json_decode((string)($argv[2] ?? '[]'), true) ?: [];
$pdo = bms_db();
$prefix = bms_table_prefix();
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

switch ((string)($argv[1] ?? '')) {
    case 'install':
        bms_database_require_supported($pdo);
        bms_install_schema($pdo, $prefix);
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach (bms_config() as $key => $value) {
            if (is_string($value) && $key !== 'mail_sendmail_path') {
                $insert->execute([$key, $value]);
            }
        }
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES ('owner', 'Owner', 'owner@example.test', UTC_TIMESTAMP(), ?, 'admin', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        echo json_encode(['database' => (string)$pdo->getAttribute(PDO::ATTR_SERVER_VERSION)]);
        break;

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
        echo json_encode(['seeded' => true]);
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
        echo json_encode(['seeded' => $count]);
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
        echo json_encode(['files' => $files, 'records' => $records, 'posts' => $posts]);
        break;

    default:
        fwrite(STDERR, "Unknown fixture command.\n");
        exit(2);
}
PHP;

/**
 * A disposable site on its own loopback PHP server with the given PHP limits.
 *
 * @param array<string,string> $ini
 * @return array<string,mixed>
 */
function bigimp_site(string $name, array $ini): array
{
    global $source, $work;
    $root = $work . '/' . $name;
    mkdir($root, 0700, true);
    $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), static function (SplFileInfo $file) use ($source): bool {
        $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($source) + 1));
        return !$file->isLink()
            && !in_array($relative, [
                '.git', '_bonumark_stream/config.php', '_bonumark_stream/installed.lock',
                '_bonumark_stream/data', '_bonumark_stream/tmp', '_bonumark_stream/backups', '_bonumark_stream/import-staging',
                '_bonumark_stream/imports', '_bonumark_stream/content', 'media', 'index.html', 'stream', 'feed.xml', 'sitemap.xml', 'sitemap.xsl', 'robots.txt',
            ], true)
            && preg_match('/\.(?:log|sql|sqlite|zip|tar|tar\.gz|tgz)$/i', $relative) !== 1;
    }), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $file) {
        $target = $root . substr($file->getPathname(), strlen($source));
        $file->isDir() ? mkdir($target, 0700, true) : copy($file->getPathname(), $target);
    }
    foreach (['sessions', 'media', '_bonumark_stream/tmp', '_bonumark_stream/data', '_bonumark_stream/backups', '_bonumark_stream/content/published'] as $directory) {
        if (!is_dir($root . '/' . $directory)) {
            mkdir($root . '/' . $directory, 0700, true);
        }
    }
    file_put_contents($root . '/bigimp-fixture.php', BIGIMP_FIXTURE);
    $listener = stream_socket_server('tcp://127.0.0.1:0', $error, $errorMessage);
    if ($listener === false) {
        throw new RuntimeException('Cannot reserve a loopback port: ' . $errorMessage);
    }
    $address = stream_socket_get_name($listener, false);
    fclose($listener);
    $prefix = 'bms_bigimp_ci_' . bin2hex(random_bytes(4)) . '_';
    $config = [
        'site_name' => 'Large Import ' . ucfirst($name), 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => 'http://' . $address, 'base_path' => '', 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0', 'activitypub_enabled' => '0',
        'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'remote_media_import_enabled' => '0',
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($root . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($root . '/_bonumark_stream/installed.lock');
    $site = ['name' => $name, 'root' => $root, 'base' => 'http://' . $address, 'prefix' => $prefix, 'process' => null, 'cookies' => []];
    $installed = bigimp_fixture($site, 'install', ['password' => BIGIMP_PASSWORD]);
    $command = [PHP_BINARY, '-d', 'session.save_path=' . $root . '/sessions', '-d', 'display_errors=0', '-d', 'log_errors=1'];
    foreach ($ini as $key => $value) {
        array_push($command, '-d', $key . '=' . $value);
    }
    array_push($command, '-S', $address, '-t', $root);
    $process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', $root . '/http.log', 'a'], 2 => ['file', $root . '/http.log', 'a']], $pipes, $root, array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']));
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start the loopback server for ' . $name . '.');
    }
    fclose($pipes[0]);
    $site['process'] = $process;
    for ($attempt = 0; $attempt < 50; $attempt++) {
        $socket = @stream_socket_client('tcp://' . $address, $error, $errorMessage, 0.1);
        if ($socket !== false) {
            fclose($socket);
            break;
        }
        usleep(100000);
    }
    $login = bigimp_request($site, '/admin/login.php', $site['cookies']);
    $signedIn = bigimp_request($site, '/admin/login.php', $site['cookies'], ['csrf_token' => bigimp_token($login['body']), 'username' => 'owner', 'password' => BIGIMP_PASSWORD]);
    if ($signedIn['status'] !== 302) {
        throw new RuntimeException('The fixture owner could not sign in to ' . $name . '.');
    }
    $site['database'] = $installed['database'];
    return $site;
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
    mkdir($work, 0700, true);
    $limits = ['memory_limit' => '128M', 'upload_max_filesize' => '2M', 'post_max_size' => '8M'];
    $exporting = bigimp_site('exporting', $limits + ['max_execution_time' => '30']);
    $importing = bigimp_site('importing', $limits + ['max_execution_time' => '5']);
    $sites = [$exporting, $importing];
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $exporting['database'] . "\nSource: " . $source . "\nSites: memory_limit 128M, upload_max_filesize 2M, post_max_size 8M; max_execution_time 30 (exporting) and 5 (importing)\n");

    $state = ['older' => '', 'large' => ''];

    bigimp_section('Exports', static function () use (&$exporting, &$state, $work, $librarySizeMb): void {
        bigimp_fixture($exporting, 'seed-small');
        $form = bigimp_request($exporting, '/admin/export.php', $exporting['cookies']);
        $small = bigimp_download($exporting, '/admin/export.php', $exporting['cookies'], ['csrf_token' => bigimp_token($form['body']), 'export_kind' => 'full'], $work . '/small-full.zip');
        bigimp_expect($small['status'] === 200 && $small['bytes'] > 0, 'A small Full export downloads (' . bigimp_mb($small['bytes']) . ')');
        $copies = bigimp_older_layout($work . '/small-full.zip', $work . '/older-layout.zip');
        $older = bigimp_zip_layout($work . '/older-layout.zip');
        bigimp_expect($copies === 3 && $older['media'] === 3 && $older['static_media'] === 3, 'The older-layout copy holds each of its 3 media files twice, in media/ and static/media/');
        $state['older'] = $work . '/older-layout.zip';

        $count = (int)ceil($librarySizeMb / 24);
        bigimp_fixture($exporting, 'seed-large', ['count' => $count, 'megabytes' => 24]);
        $form = bigimp_request($exporting, '/admin/export.php', $exporting['cookies']);
        $started = microtime(true);
        $large = bigimp_download($exporting, '/admin/export.php', $exporting['cookies'], ['csrf_token' => bigimp_token($form['body']), 'export_kind' => 'full'], $work . '/large-full.zip');
        $elapsed = microtime(true) - $started;
        $layout = bigimp_zip_layout($work . '/large-full.zip');
        $library = bigimp_fixture($exporting, 'media-hashes');
        $librarySize = array_sum(array_column($library['files'], 'size'));
        bigimp_expect($large['status'] === 200 && $librarySize > 300 * 1048576, 'The exporting site holds ' . count($library['files']) . ' media files, ' . bigimp_mb((int)$librarySize) . ' in all, and Admin → Export → Full downloads in ' . round($elapsed, 1) . ' s within memory_limit 128M');
        $once = true;
        foreach ($library['files'] as $path => $file) {
            $once = $once && ($layout['names'][$path] ?? -1) === $file['size'] && !isset($layout['names']['static/' . $path]);
        }
        bigimp_expect($once && $layout['static_media'] === 0 && $layout['media'] === count($library['files']), 'The Full export stores each media file once, in media/, and none under static/media/');
        bigimp_expect($large['bytes'] < $librarySize * 1.02 + 8 * 1048576, 'The Full export is about the size of the media library: ' . bigimp_mb($large['bytes']) . ' for ' . bigimp_mb((int)$librarySize) . ' of media');
        $state['large'] = $work . '/large-full.zip';
        $state['library'] = $library;
    });

    bigimp_section('Browser upload limits on the importing site', static function () use (&$importing): void {
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        preg_match('/data-import-upload-limit="(\d+)"/', $page['body'], $limit);
        bigimp_expect((int)($limit[1] ?? 0) === 2 * 1048576 && str_contains($page['body'], 'This server accepts browser uploads up to 2 MB (PHP upload_max_filesize 2M, post_max_size 8M)'), 'Import shows the effective browser upload limit it detects: 2 MB, from upload_max_filesize 2M and post_max_size 8M');
        bigimp_expect(str_contains($page['body'], 'From the import folder') && str_contains($page['body'], 'The import folder does not exist yet.') && str_contains($page['body'], '_bonumark_stream/imports/'), 'Import explains the import folder and says it does not exist yet');

        $over = bigimp_upload($importing, $importing['cookies'], 'too-big.zip', random_bytes(3 * 1048576));
        $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_expect($over['status'] === 302 && str_contains(bigimp_notices($after['body']), 'The file is larger than this server accepts in a browser upload (2 MB). To import it, put it in the import folder, _bonumark_stream/imports/'), 'A 3 MB upload, over upload_max_filesize, comes back with a message that names the limit and the import folder');

        $overPost = bigimp_upload($importing, $importing['cookies'], 'far-too-big.zip', random_bytes(9 * 1048576));
        $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_expect($overPost['status'] === 302 && !str_contains($overPost['body'], 'Invalid request token') && str_contains(bigimp_notices($after['body']), 'The file is larger than this server accepts in a browser upload'), 'A 9 MB request, over post_max_size, comes back with the same message instead of a token error');
        bigimp_expect(!bigimp_has_preview($after['body']), 'Neither upload creates a preview');
    });

    bigimp_section('An export in the older layout', static function () use (&$importing, &$state): void {
        $upload = bigimp_upload($importing, $importing['cookies'], 'older-layout.zip', (string)file_get_contents($state['older']));
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_expect(in_array($upload['status'], [200, 302], true) && bigimp_has_preview($page['body']) && str_contains($page['body'], 'from version 0.8.7'), 'The older-layout export uploads in a browser and makes a preview');
        $staged = glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/source.zip') ?: [];
        bigimp_expect(count($staged) === 1, 'The uploaded export is kept in private import staging for its media restore');
        $result = bigimp_confirm_until_done($importing, $importing['cookies'], ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        bigimp_expect(str_contains($result['final'], 'Import complete') && str_contains($result['final'], 'Restored 2 media library file(s)'), 'It imports, restoring its 2 media library files: ' . $result['final']);
        $restored = bigimp_fixture($importing, 'media-hashes');
        $expected = array_intersect_key($state['library']['files'], array_flip(['media/2026/01/photo.jpg', 'media/2026/01/guide.pdf', 'media/_generated/2026/01/photo-320w.jpg']));
        bigimp_expect($restored['files'] === $expected, 'Each media file comes back once, byte for byte, with its responsive size, and nothing from static/media/ is restored again');
        bigimp_expect(($restored['records']['media/2026/01/photo.jpg']['variants'] ?? []) === ['320w'] && count($restored['records']) === 2, 'The media library records come back with the responsive size');
        bigimp_expect((glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/*') ?: []) === [], 'Finishing the import removes the kept export from staging');
    });

    bigimp_section('The import folder', static function () use (&$importing, &$state, $work): void {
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
        bigimp_expect($options[1] === ['large-full.zip'] && str_contains($page['body'], 'large-full.zip ('), 'Import lists only the export in the folder, with its size and time: no symbolic links, subfolders, hidden files, or unsupported types');
        $token = bigimp_token($page['body']);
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
        bigimp_expect($refusedAll, 'A path, a symbolic link, a subfolder file, a hidden file, an unsupported type, an outside path, and a missing name are each refused without a preview');
        bigimp_expect(is_file($outside) && file_get_contents($folder . '/notes.php') === '<?php echo "never read";', 'Nothing outside the folder or in it was changed');
    });

    bigimp_section('A folder file that changes after its preview', static function () use (&$importing, &$state): void {
        $folder = $importing['root'] . '/_bonumark_stream/imports';
        copy($state['older'], $folder . '/changing.zip');
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => bigimp_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => 'changing.zip']);
        $preview = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_expect(bigimp_has_preview($preview['body']), 'A file in the import folder makes a preview');
        touch($folder . '/changing.zip', time() + 120);
        clearstatcache();
        $fields = array_merge(bigimp_form_fields($preview['body'], 'name="preview_token"'), ['target_status' => 'original', 'media_policy' => 'import', 'range_start' => '1', 'batch_size' => '0']);
        bigimp_request($importing, '/admin/import.php', $importing['cookies'], $fields);
        $after = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_expect(str_contains(bigimp_notices($after['body']), 'has changed since the preview was created. Create a new preview.'), 'Confirming after the file changed is refused with a clear message');
        $clear = bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => bigimp_token($after['body']), 'import_action' => 'clear']);
        unlink($folder . '/changing.zip');
        bigimp_expect($clear['status'] === 302, 'The preview is cleared');
    });

    bigimp_section('The large export from the import folder', static function () use (&$importing, &$state): void {
        $before = ['size' => filesize($state['large']), 'mtime' => filemtime($state['large']), 'sha256' => hash_file('sha256', $state['large'])];
        $page = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        $started = microtime(true);
        $chosen = bigimp_request($importing, '/admin/import.php', $importing['cookies'], ['csrf_token' => bigimp_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => 'large-full.zip']);
        $previewSeconds = microtime(true) - $started;
        $preview = bigimp_request($importing, '/admin/import.php', $importing['cookies']);
        bigimp_expect(in_array($chosen['status'], [200, 302], true) && bigimp_has_preview($preview['body']) && str_contains($preview['body'], 'Source: large-full.zip'), 'Choosing the ' . bigimp_mb((int)$before['size']) . ' export in the import folder makes a preview in ' . number_format($previewSeconds, 2) . ' s');
        bigimp_expect(preg_match('/Found \d+ media library file\(s\), [0-9.]+ [MG]B in all, to restore during confirmation/', $preview['body']) === 1, 'The preview reports the media to restore without copying it: ' . (preg_match('/Found [^.]+\./', $preview['body'], $found) ? $found[0] : 'no summary'));
        bigimp_expect((glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/*') ?: []) === [], 'Nothing is copied into staging for a folder export');

        $result = bigimp_confirm_until_done($importing, $importing['cookies'], ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0']);
        fwrite(STDOUT, '  steps: ' . $result['steps'] . ', seconds per step: ' . implode(', ', $result['seconds']) . "\n");
        bigimp_expect($result['steps'] >= 2 && max($result['seconds']) < 5.0, 'The import runs in ' . $result['steps'] . ' resumable steps, each under max_execution_time 5 s (longest ' . max($result['seconds']) . ' s)');
        bigimp_expect(str_contains($result['final'], 'Import complete'), 'The import completes: ' . $result['final']);

        $restored = bigimp_fixture($importing, 'media-hashes');
        $source = $state['library'];
        bigimp_expect($restored['files'] === $source['files'], 'All ' . count($source['files']) . ' media files are back, byte for byte, at their paths (' . bigimp_mb((int)array_sum(array_column($restored['files'], 'size'))) . ')');
        $recordsMatch = true;
        foreach ($source['records'] as $path => $record) {
            $recordsMatch = $recordsMatch && ($restored['records'][$path]['hash'] ?? '') === $record['hash'] && ($restored['records'][$path]['original'] ?? '') === $record['original'];
        }
        bigimp_expect($recordsMatch && count($restored['records']) === count($source['records']), 'Every media library record is back with its file hash and original file name');
        bigimp_expect($restored['posts'] === $source['posts'], 'Every post, draft, and Page is back with its body and featured media');
        $after = ['size' => filesize($state['large']), 'mtime' => filemtime($state['large']), 'sha256' => hash_file('sha256', $state['large'])];
        bigimp_expect($after === $before, 'The export in the import folder is left as it was');
        bigimp_expect((glob($importing['root'] . '/_bonumark_stream/import-staging/[0-9a-f]*/*') ?: []) === [], 'No staged copy is left behind');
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
    bigimp_expect($problems === [], 'No request ran out of memory or time, and PHP logged no error (' . count($problems) . ' found)' . ($problems ? ': ' . implode(' | ', array_slice($problems, 0, 3)) : ''));
} catch (Throwable $e) {
    bigimp_expect(false, 'The large import test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
} finally {
    foreach ($sites as $site) {
        if (is_resource($site['process'] ?? null)) {
            proc_terminate($site['process']);
            proc_close($site['process']);
        }
    }
    if ($pdo instanceof PDO) {
        $tables = $pdo->query('SHOW TABLES LIKE ' . $pdo->quote('bms_bigimp_ci_%'));
        foreach ($tables ? $tables->fetchAll(PDO::FETCH_COLUMN) : [] as $table) {
            foreach ($sites as $site) {
                if (is_string($table) && str_starts_with($table, $site['prefix'])) {
                    $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '``', $table) . '`');
                }
            }
        }
    }
    if ((string)getenv('BMS_LARGE_IMPORT_TEST_KEEP') === '1') {
        fwrite(STDOUT, 'Kept: ' . $work . "\n");
    } else {
        bigimp_remove_tree($work);
    }
}

fwrite(STDOUT, "\nLarge export and import test: " . ($checks - count($failures)) . ' passed, ' . count($failures) . " failed.\n");
exit($failures === [] ? 0 : 1);
