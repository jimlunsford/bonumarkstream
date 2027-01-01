<?php
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/outbound-request.php';

function bms_import_remote_image_max_bytes(): int
{
    return 8 * 1024 * 1024;
}

/**
 * The warning an import of $source with remote images gives when this
 * server's PHP cURL cannot fetch them, by the transport's own check
 * (bms_outbound_curl_state()); '' when it can.
 */
function bms_import_remote_media_curl_warning(string $source): string
{
    $state = bms_outbound_curl_state();
    if ($state === 'missing') {
        return 'This server does not have the PHP cURL extension enabled. Remote ' . $source . ' media import will fail until cURL is enabled by the host.';
    }
    if ($state === 'old') {
        return 'This server\'s PHP cURL is built with a libcurl older than 7.49. Remote ' . $source . ' media import will fail until the host updates cURL.';
    }
    return '';
}

/**
 * The remote images of $body, as an import with Import media into Media
 * copies them (bms_import_apply_media_policy_to_body()): an address without
 * angle brackets can hold spaces, as an image's address can.
 *
 * @return list<string>
 */
function bms_import_extract_remote_image_urls(string $body): array
{
    $urls = [];
    foreach (bms_markdown_references($body, '[^)\r\n]+?') as $reference) {
        $url = trim($reference['url'], " \t\n\r\0\x0B\"'");
        if ($reference['image'] && !$reference['code'] && bms_import_is_remote_http_url($url)) {
            $urls[] = $url;
        }
    }
    return array_values(array_unique($urls));
}

function bms_import_is_remote_http_url(string $url): bool
{
    $url = trim($url);
    if ($url === '') {
        return false;
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    $host = trim((string)($parts['host'] ?? ''));
    return in_array($scheme, ['http', 'https'], true) && $host !== '';
}

/** How long a remote image may take to arrive, its redirects included, in seconds. */
const BMS_IMPORT_REMOTE_IMAGE_SECONDS = 20;

/**
 * What bms_outbound_request() accepts for a remote image: http or https on
 * the standard ports, within 5 seconds to connect and
 * BMS_IMPORT_REMOTE_IMAGE_SECONDS for a request, at most
 * bms_import_remote_image_max_bytes(), and up to 3 redirects.
 */
function bms_import_remote_image_request_options(): array
{
    return [
        'schemes' => ['http', 'https'],
        'ports' => [80, 443],
        'fragment' => true,
        'user_agent' => 'Bonumark Stream Importer',
        'connect_timeout' => 5,
        'timeout' => BMS_IMPORT_REMOTE_IMAGE_SECONDS,
        'max_bytes' => bms_import_remote_image_max_bytes(),
        'oversize' => 'fail',
        'max_redirects' => 3,
        'relative_redirects' => true,
    ];
}

/** @return array{scheme:string,host:string,port:int,ips:list<string>}|null */
function bms_import_remote_image_fetch_target(string $url): ?array
{
    if (!bms_import_is_remote_http_url($url)) {
        return null;
    }
    try {
        $target = bms_outbound_target($url, bms_import_remote_image_request_options());
    } catch (BmsOutboundRequestException $e) {
        return null;
    }
    return ['scheme' => $target['scheme'], 'host' => trim($target['host'], '[]'), 'port' => $target['port'], 'ips' => $target['addresses']];
}

function bms_import_remote_image_url_is_safe(string $url): bool
{
    return bms_import_remote_image_fetch_target($url) !== null;
}

/** A remote image whose server didn't answer: it can't be found or reached, or it takes too long. */
final class BMS_ImportServerSilent extends RuntimeException
{
}

/**
 * Download the image at $url into a temporary file. The request and its
 * redirects end together by $deadline, a microtime(true), or after
 * BMS_IMPORT_REMOTE_IMAGE_SECONDS. $transport and $resolver stand in for
 * cURL and DNS, as bms_outbound_request() describes. Throws
 * BMS_ImportServerSilent when the server didn't answer.
 *
 * @return array{path:string,mime:string,size:int,filename:string}
 */
function bms_import_download_remote_image(string $url, ?callable $transport = null, ?callable $resolver = null, ?float $deadline = null): array
{
    if (!bms_import_is_remote_http_url($url)) {
        throw new RuntimeException('Remote image URL was rejected for safety.');
    }
    try {
        $response = bms_outbound_request($url, ['transport' => $transport, 'resolver' => $resolver, 'deadline' => $deadline ?? microtime(true) + BMS_IMPORT_REMOTE_IMAGE_SECONDS] + bms_import_remote_image_request_options());
    } catch (BmsOutboundRequestException $e) {
        $reason = $e->curlReason();
        $message = match ($e->reason()) {
            'url', 'scheme', 'host', 'credentials', 'fragment', 'port', 'local_name', 'unresolved', 'not_public' => $e->redirects() > 0
                ? 'Remote image redirect target was rejected for safety.'
                : 'Remote image URL was rejected for safety.',
            'redirect_location', 'redirect_form' => 'Remote image redirect target was rejected for safety.',
            'redirect_limit' => 'Remote image redirected too many times.',
            'curl' => 'Safe remote media imports require the PHP cURL extension. Ask the host to enable cURL.',
            'curl_version' => 'Safe remote media imports require PHP cURL built with libcurl 7.49 or later. Ask the host to update cURL.',
            'init' => 'Could not initialize remote image download.',
            'options' => 'This server\'s PHP cURL refused a setting safe remote media imports need' . ($reason !== '' ? ': ' . $reason : '') . '. Ask the host to update cURL.',
            'connected_address' => 'Remote image request connected to an unsafe address.',
            'too_large' => 'Remote image exceeds the import size limit.',
            default => $reason !== '' ? 'Remote image download failed: ' . $reason . '.' : 'Remote image download failed.',
        };
        throw in_array($e->reason(), ['unresolved', 'transfer'], true)
            ? new BMS_ImportServerSilent($message, 0, $e->getPrevious() ?? $e)
            : new RuntimeException($message, 0, $e->getPrevious() ?? $e);
    }

    $status = (int)($response['status'] ?? 0);
    if ($status > 0 && ($status < 200 || $status >= 300)) {
        throw new RuntimeException('Remote image returned HTTP ' . $status . '.');
    }
    $finalUrl = (string)($response['url'] ?? $url);
    $mime = strtolower(trim((string)($response['content_type'] ?? '')));
    if ($mime === '') {
        $mime = strtolower(trim((string)($response['headers']['content-type'][0] ?? '')));
    }
    $data = (string)($response['body'] ?? '');
    if ($data === '') {
        throw new RuntimeException('Remote image was empty.');
    }

    if (str_contains($mime, ';')) {
        $mime = trim(strstr($mime, ';', true) ?: $mime);
    }

    $tmp = tempnam(sys_get_temp_dir(), 'bms-import-media-');
    if ($tmp === false) {
        throw new RuntimeException('Could not create a temporary file for imported media.');
    }
    file_put_contents($tmp, $data);

    if ($mime === '' && function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $mime = strtolower((string)finfo_file($finfo, $tmp));
            unset($finfo);
        }
    }

    // What is in the file says what it is, before its address and the server's word.
    $extension = bms_media_image_extension_of_file($tmp);
    if ($extension !== '') {
        $mime = bms_media_expected_mime_for_extension($extension);
    }
    $extension = $extension !== '' ? $extension : bms_import_image_extension_from_url_or_mime($finalUrl, $mime);
    if ($extension === '') {
        @unlink($tmp);
        throw new RuntimeException('Remote file is not a supported image type.');
    }

    return [
        'path' => $tmp,
        'mime' => $mime !== '' ? $mime : bms_media_expected_mime_for_extension($extension),
        'size' => filesize($tmp) ?: strlen($data),
        'filename' => bms_import_remote_image_filename($finalUrl, $extension),
    ];
}

function bms_import_image_extension_from_url_or_mime(string $url, string $mime): string
{
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: '');
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $allowed = ['jpg', 'jpeg', 'png', 'gif', 'webp'];
    if (in_array($extension, $allowed, true)) {
        return $extension;
    }
    return match (strtolower(trim($mime))) {
        'image/jpeg', 'image/pjpeg' => 'jpg',
        'image/png' => 'png',
        'image/gif' => 'gif',
        'image/webp' => 'webp',
        default => '',
    };
}

function bms_import_remote_image_filename(string $url, string $extension): string
{
    $query = (string)(parse_url($url, PHP_URL_QUERY) ?: '');
    if ($query !== '') {
        parse_str($query, $params);
        $cid = isset($params['cid']) ? preg_replace('/[^a-z0-9._-]/i', '-', (string)$params['cid']) : '';
        if (is_string($cid) && trim($cid, '-.') !== '') {
            return 'bluesky-' . trim($cid, '-.') . '.' . $extension;
        }
    }

    // The library keeps 255 characters of a name, and only text.
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: '');
    $name = mb_scrub(urldecode(basename($path)), 'UTF-8');
    $name = $name !== '' ? $name : 'imported-image.' . $extension;
    $currentExtension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
    if ($currentExtension === '' || bms_text_length($name) > 255) {
        $name = bms_text_substr((string)pathinfo($name, PATHINFO_FILENAME), 0, 240) . '.' . ($currentExtension !== '' && strlen($currentExtension) < 10 ? $currentExtension : $extension);
    }
    return $name;
}


function bms_import_staging_root(string $token = ''): string
{
    $root = bms_root_path('import-staging');
    if ($token !== '') {
        $token = preg_replace('/[^a-f0-9]/i', '', $token) ?? '';
        return $root . ($token !== '' ? '/' . $token : '');
    }
    return $root;
}

function bms_import_staging_token(): string
{
    return bin2hex(random_bytes(12));
}

function bms_import_staged_media_url(string $token, string $relativePath): string
{
    $token = preg_replace('/[^a-f0-9]/i', '', $token) ?? '';
    $relativePath = trim(str_replace('\\', '/', $relativePath), '/');
    $relativePath = preg_replace('#/+#', '/', $relativePath) ?? $relativePath;
    $relativePath = str_replace(['../', '..\\'], '', $relativePath);
    return 'bms-import-media://' . $token . '/' . rawurlencode($relativePath);
}

function bms_import_staging_path(string $token, string $relativePath): string
{
    $token = preg_replace('/[^a-f0-9]/i', '', $token) ?? '';
    $relativePath = rawurldecode(trim(str_replace('\\', '/', $relativePath), '/'));
    $relativePath = preg_replace('#/+#', '/', $relativePath) ?? $relativePath;
    $relativePath = str_replace(['../', '..\\'], '', $relativePath);
    return bms_import_staging_root($token) . '/' . basename($relativePath);
}

function bms_import_is_staged_media_url(string $url): bool
{
    return preg_match('#^bms-import-media://[a-f0-9]{24}/[^\s)]+$#i', trim($url)) === 1;
}

/** @return array{token:string,relative:string,path:string} */
function bms_import_parse_staged_media_url(string $url): array
{
    $url = trim($url);
    if (preg_match('#^bms-import-media://([a-f0-9]{24})/([^\s)]+)$#i', $url, $match) !== 1) {
        return ['token' => '', 'relative' => '', 'path' => ''];
    }
    $token = strtolower((string)$match[1]);
    $relative = rawurldecode((string)$match[2]);
    return ['token' => $token, 'relative' => basename($relative), 'path' => bms_import_staging_path($token, $relative)];
}

/** @return list<string> */
function bms_import_extract_staged_media_urls(string $body): array
{
    $urls = [];
    foreach (bms_markdown_references($body, '[^)\r\n]+?') as $reference) {
        $url = trim($reference['url']);
        if (bms_import_is_staged_media_url($url)) {
            $urls[] = $url;
        }
    }
    return array_values(array_unique($urls));
}

function bms_import_cleanup_staging_token(string $token): void
{
    $dir = bms_import_staging_root($token);
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if (!is_array($items)) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_file($path)) {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

/**
 * Record, in the staging folder $token, the archive a preview keeps and the
 * archive's entry of each file its posts name, so each file is read from the
 * archive as its post is written.
 *
 * @param array{kind:string,name:string,size:int,modified:int} $archive from bms_import_keep_archive()
 * @param array<string,string> $entries the entry of each staged name
 */
function bms_import_stage_archive_entries(string $token, array $archive, array $entries): void
{
    $directory = bms_import_staging_root($token);
    if (!@bms_make_folder($directory)) {
        throw new RuntimeException('Could not create the private import staging folder.');
    }
    $json = (string)json_encode(['archive' => $archive, 'entries' => $entries], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    if (file_put_contents($directory . '/archive.json', $json) !== strlen($json)) {
        throw new RuntimeException('Could not keep the list of the archive\'s files.');
    }
    @chmod($directory . '/archive.json', 0600);
}

/**
 * Copy the staged file $relative of $token out of the archive its preview
 * kept, to $path. Returns false for a file that is staged by itself, or that
 * the archive doesn't hold.
 */
function bms_import_read_staged_from_archive(string $token, string $relative, string $path): bool
{
    require_once __DIR__ . '/importers-restore.php';
    require_once __DIR__ . '/zip-entries.php';
    static $lists = [];
    if (!array_key_exists($token, $lists)) {
        $list = bms_import_staging_root($token) . '/archive.json';
        $lists[$token] = is_file($list) ? json_decode((string)file_get_contents($list), true) : null;
    }
    $entry = (string)($lists[$token]['entries'][$relative] ?? '');
    if ($entry === '') {
        return false;
    }
    $zip = bms_import_open_media_archive(['token' => $token, 'archive' => $lists[$token]['archive'] ?? []]);
    if ($zip === null) {
        return false;
    }
    try {
        bms_zip_copy_entry($zip, $entry, $path, bms_current_media_upload_limit_bytes());
    } catch (BmsZipEntryException $e) {
        @unlink($path);
        throw new RuntimeException($e->reason() === 'declared_size' || $e->reason() === 'size'
            ? 'It is larger than this site\'s upload limit.'
            : 'It could not be read from the archive.');
    } finally {
        $zip->close();
    }
    return true;
}

function bms_import_staged_file_to_media(string $url, string $alt): string
{
    $parsed = bms_import_parse_staged_media_url($url);
    $path = $parsed['path'];
    $fromArchive = $path !== '' && !is_file($path) && bms_import_read_staged_from_archive($parsed['token'], $parsed['relative'], $path);
    if ($path === '' || !is_file($path)) {
        throw new RuntimeException('Staged archive media file was not found. Recreate the import preview and try again.');
    }
    try {
        return bms_import_staged_path_to_media($path, $alt);
    } finally {
        // The copy read from the archive for this post.
        if ($fromArchive && is_file($path)) {
            @unlink($path);
        }
    }
}

function bms_import_staged_path_to_media(string $path, string $alt): string
{
    $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));
    $allowed = bms_allowed_media_extensions();
    if (!isset($allowed[$extension]) && bms_media_image_extension_of_file($path) === '') {
        throw new RuntimeException('Staged archive media was not a supported media type.');
    }

    $mime = bms_media_expected_mime_for_extension($extension);
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo) {
            $detected = strtolower((string)finfo_file($finfo, $path));
            unset($finfo);
            if ($detected !== '') {
                $mime = $detected;
            }
        }
    }

    $media = bms_media_upload([
        'name' => basename($path),
        'type' => $mime,
        'tmp_name' => $path,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($path) ?: 0,
    ], $alt !== '' ? $alt : 'Imported media', 'Imported from archive', ['generate_derivatives' => false]);

    $localUrl = bms_media_public_url_for_item($media);
    if ($localUrl === '') {
        throw new RuntimeException('Imported archive media did not return a public URL.');
    }
    return $localUrl;
}

/** @param array<string,string> $cache @return array{body:string,imported:int,removed:int,failed:int,warnings:list<string>} */
function bms_import_local_url_to_media_path(string $url): string
{
    $url = trim(str_replace('\\', '/', $url));
    if ($url === '') {
        return '';
    }
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
    $path = rawurldecode(str_replace('\\', '/', $path));
    $basePath = bms_base_path();
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath));
    }
    $path = ltrim($path, '/');
    if (str_starts_with($path, 'media/')) {
        return $path;
    }
    $position = strpos($path, '/media/');
    if ($position !== false) {
        return substr($path, $position + 1);
    }
    return '';
}

/**
 * The remote images of $body that bms_import_apply_media_policy_to_body()
 * copies with Import media into Media: each image on another site, but for
 * one in code, whose address is not in $cache yet, by its address, with the address it is
 * fetched from, where each space is written as %20.
 *
 * @param array<string,string> $cache
 * @return array<string,string> address => address to fetch
 */
function bms_import_remote_image_fetches(string $body, array $cache): array
{
    $fetches = [];
    bms_markdown_rewrite_references($body, static function (array $reference) use ($cache, &$fetches): ?string {
        $url = trim($reference['url']);
        if ($reference['image'] && !$reference['code'] && bms_import_is_remote_http_url($url) && !isset($cache[$url]) && !isset($fetches[$url])) {
            $fetches[$url] = trim($reference['href']);
        }
        return null;
    }, '[^)\r\n]+?');
    return $fetches;
}

/** The preview an import step works on is gone: it was cleared, or its owner signed out, meanwhile. */
final class BMS_ImportPreviewGone extends RuntimeException
{
    public const MESSAGE = 'The import stopped, since its preview was cleared while it ran. The items it had written by then are here.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }
}

/** The staging folder that keeps the remote images an import has fetched for an item it hasn't written yet (BMS_ImportPictures). */
function bms_import_pictures_token(string $previewToken): string
{
    return substr(hash('sha256', 'pictures:' . $previewToken), 0, 24);
}

/**
 * The remote images an import copies into Media, fetched in steps. A step
 * fetches those of the item it has come to until its time is up, and keeps
 * each as it comes, in a private folder. It reads each there too, as Media
 * keeps it (bms_media_read_ahead()), so many large ones take as many steps as
 * they need, and the step that writes the item only stores them. The next
 * step goes on with the next one, also when the server ended the step
 * meanwhile. How often in a row a server kept a step waiting and didn't
 * answer counts for the whole import: after SILENT times it isn't asked
 * again. One that refuses at once, as while it starts again, costs nothing,
 * and is. Where each was copied to is kept for the whole import, so one that
 * a later item uses too isn't fetched again.
 */
final class BMS_ImportPictures
{
    /** How often in a row a server may not answer. */
    public const SILENT = 3;
    /** From how many seconds on a request without an answer kept the step waiting. */
    private const WAITED = 1.0;

    private string $folder;
    private bool $made;
    /** @var array{position:int,pictures:array<string,array<string,mixed>>,silent:array<string,int>,asking:array{0?:string,1?:string},ended:array<string,int>} */
    private array $state;
    /** @var array{position:int,done:int,total:int} */
    private array $waiting = ['position' => 0, 'done' => 0, 'total' => 0];

    public function __construct(string $previewToken)
    {
        $this->folder = bms_import_staging_root(bms_import_pictures_token($previewToken));
        $this->made = is_dir($this->folder);
        $kept = is_file($this->folder . '/pictures.json') ? json_decode((string)@file_get_contents($this->folder . '/pictures.json'), true) : null;
        $this->state = (is_array($kept) ? $kept : []) + ['position' => 0, 'pictures' => [], 'silent' => [], 'asking' => [], 'ended' => []];
    }

    /**
     * The images $fetches names (bms_import_item_remote_image_fetches()) for
     * the item at $position, each as bms_import_download_remote_images()
     * gives it, with what bms_media_read_ahead() read in it as read, or null
     * when $deadline (a microtime) came first and there is more to do. One is
     * fetched or read in any case, so every step gets on. Throws
     * BMS_ImportPreviewGone when the preview was cleared meanwhile, and what
     * is kept with it.
     *
     * @param array<string,string> $fetches address => address to fetch
     * @return array<string,array{path:string,mime:string,size:int,filename:string,read?:array<string,mixed>}|Throwable>|null
     */
    public function fetch(int $position, array $fetches, float $deadline): ?array
    {
        if ($this->state['asking'] !== []) {
            // The server ended the request that waited for this one, or read it.
            [$asked, $server] = $this->state['asking'];
            if ($server !== '') {
                $this->state['silent'][$server] = (int)($this->state['silent'][$server] ?? 0) + 1;
            }
            $this->state['ended'][$asked] = (int)($this->state['ended'][$asked] ?? 0) + 1;
            if ($this->state['ended'][$asked] > 1) {
                $this->state['pictures'][$asked] = ['error' => $server !== '' ? 'Its server takes longer to send it than this one lets a request run.' : 'Reading it takes more time or memory than this server lets a request have.'];
            }
            $this->state['asking'] = [];
        }
        if ($this->state['position'] !== $position) {
            $this->forget();
            $this->state['position'] = $position;
        }
        $images = [];
        $worked = false;
        $keeps = true;
        foreach ($fetches as $url => $href) {
            $key = hash('sha256', (string)$url);
            $image = $this->kept($key);
            if ($image === null) {
                $server = strtolower((string)parse_url((string)$href, PHP_URL_HOST));
                if ((int)($this->state['silent'][$server] ?? 0) >= self::SILENT) {
                    $images[$url] = new RuntimeException($server . ' did not answer ' . self::SILENT . ' times in a row, so this import asks it no more.');
                    continue;
                }
                // What can't be kept is fetched in one go, as the next step would
                // start again.
                if ($worked && $keeps && microtime(true) >= $deadline) {
                    $this->waiting = ['position' => $position, 'done' => count($images), 'total' => count($fetches)];
                    return null;
                }
                $worked = true;
                $this->state['asking'] = [$key, $server];
                $keeps = $this->save();
                $began = microtime(true);
                $image = bms_import_download_remote_images([$url => $href])[$url];
                $waited = microtime(true) - $began >= self::WAITED;
                if ($this->made && !is_dir($this->folder)) {
                    bms_import_discard_remote_images([$image]);
                    throw new BMS_ImportPreviewGone();
                }
                $this->state['asking'] = [];
                if (!$image instanceof BMS_ImportServerSilent) {
                    unset($this->state['silent'][$server]);
                } elseif ($waited) {
                    $this->state['silent'][$server] = (int)($this->state['silent'][$server] ?? 0) + 1;
                }
                unset($this->state['ended'][$key]);
                $image = $this->keep($key, $image);
                $keeps = $this->save() && $keeps && $this->kept($key) !== null;
            }
            // One that isn't kept is read as it is stored.
            if ($keeps && is_array($image) && !isset($image['read'])) {
                if ($worked && microtime(true) >= $deadline) {
                    $this->waiting = ['position' => $position, 'done' => count($images), 'total' => count($fetches)];
                    return null;
                }
                $worked = true;
                $image = $this->read($key, $image);
            }
            $images[$url] = $image;
        }
        return $images;
    }

    /**
     * Read the image $image, kept under $key, as Media keeps it.
     *
     * @param array{path:string,mime:string,size:int,filename:string} $image
     * @return array{path:string,mime:string,size:int,filename:string,read:array<string,mixed>}|Throwable
     */
    private function read(string $key, array $image): array|Throwable
    {
        $this->state['asking'] = [$key, ''];
        $this->save();
        $path = $this->folder . '/' . $key . '-read';
        try {
            $read = bms_media_read_ahead(bms_import_remote_image_file($image), $path);
        } catch (Throwable $e) {
            $read = $e;
        }
        if (!is_dir($this->folder)) {
            throw new BMS_ImportPreviewGone();
        }
        $this->state['asking'] = [];
        unset($this->state['ended'][$key]);
        if ($read instanceof Throwable) {
            $this->keep($key, $read);
            @unlink($path);
        } else {
            @chmod($path, 0600);
            $this->state['pictures'][$key]['read'] = $read;
        }
        $this->save();
        @unlink($image['path']);
        return $read instanceof Throwable ? $read : ['path' => $path, 'read' => $read] + $image;
    }

    /**
     * Where this import has copied images to already, by the address each came
     * from: those the Media Library still has.
     *
     * @return array<string,string>
     */
    public function copied(): array
    {
        $copied = [];
        foreach (is_file($this->folder . '/copied') ? (array)@file($this->folder . '/copied', FILE_IGNORE_NEW_LINES) : [] as $line) {
            $line = json_decode((string)$line, true);
            if (is_array($line) && is_string($line[0] ?? null) && is_string($line[1] ?? null)) {
                $copied[$line[0]] = $line[1];
            }
        }
        $paths = array_map('bms_import_local_url_to_media_path', $copied);
        $there = [];
        foreach (array_chunk(array_values(array_unique($paths)), 500) as $chunk) {
            $media = bms_db()->prepare('SELECT public_path FROM ' . bms_table('media') . " WHERE trashed_at IS NULL AND public_path IN (" . implode(', ', array_fill(0, count($chunk), '?')) . ')');
            $media->execute($chunk);
            $there += array_fill_keys($media->fetchAll(PDO::FETCH_COLUMN), true);
        }
        return array_filter($copied, static fn(string $url): bool => isset($there[$paths[$url]]) && bms_media_file_exists($paths[$url]), ARRAY_FILTER_USE_KEY);
    }

    /** Note where images are copied to, for copied(), as their item is written. @param array<string,string> $copied */
    public function note(array $copied): void
    {
        $lines = implode('', array_map(static fn(string $url, string $local): string => json_encode([$url, $local], JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", array_keys($copied), $copied));
        if ($lines !== '' && is_dir($this->folder)) {
            @file_put_contents($this->folder . '/copied', $lines, FILE_APPEND);
            @chmod($this->folder . '/copied', 0600);
        }
    }

    /** The item fetch() returned null for, how many of its images are there, and how many it has. @return array{position:int,done:int,total:int} */
    public function waiting(): array
    {
        return $this->waiting;
    }

    /** The item is written, or can't be: what was kept for it goes. */
    public function done(): void
    {
        if ($this->state['pictures'] !== [] || $this->state['ended'] !== []) {
            $this->forget();
            $this->save();
        }
    }

    private function forget(): void
    {
        foreach ($this->state['pictures'] as $key => $kept) {
            if (!isset($kept['error'])) {
                @unlink($this->folder . '/' . $key);
                @unlink($this->folder . '/' . $key . '-read');
            }
        }
        $this->state['pictures'] = [];
        $this->state['ended'] = [];
    }

    /** What was kept under $key, as fetch() gives it, or null. @return array{path:string,mime:string,size:int,filename:string,read?:array<string,mixed>}|RuntimeException|null */
    private function kept(string $key): array|RuntimeException|null
    {
        $kept = $this->state['pictures'][$key] ?? null;
        if (isset($kept['error'])) {
            return new RuntimeException((string)$kept['error']);
        }
        $path = $this->folder . '/' . $key . (isset($kept['read']) ? '-read' : '');
        return is_array($kept) && is_file($path)
            ? ['path' => $path, 'mime' => (string)$kept['mime'], 'size' => (int)$kept['size'], 'filename' => (string)$kept['filename']] + $kept
            : null;
    }

    /** Keep $image, a downloaded one or what stopped its download, and return it as it is kept, or as it is where it can't be. */
    private function keep(string $key, array|Throwable $image): array|Throwable
    {
        if ($image instanceof Throwable) {
            $this->state['pictures'][$key] = ['error' => bms_failure_message($image, 'An error on this site stopped the copy. The server error log has the detail.', 'import-media')];
            return $image;
        }
        $path = $this->folder . '/' . $key;
        if (!is_dir($this->folder) || !@rename($image['path'], $path)) {
            return $image;
        }
        @chmod($path, 0600);
        $this->state['pictures'][$key] = ['mime' => $image['mime'], 'size' => $image['size'], 'filename' => $image['filename']];
        return ['path' => $path] + $image;
    }

    /** Write the state down, replacing the earlier one in one rename. False when that can't be done. */
    private function save(): bool
    {
        if (!is_dir($this->folder)) {
            if ($this->made || !@bms_make_folder($this->folder)) {
                return false;
            }
            $this->made = true;
        }
        $json = (string)json_encode($this->state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $file = $this->folder . '/pictures.json';
        if (@file_put_contents($file . '.new', $json) !== strlen($json) || !@rename($file . '.new', $file)) {
            @unlink($file . '.new');
            return false;
        }
        @chmod($file, 0600);
        return true;
    }
}

/**
 * Download remote images, from the addresses $fetches gives
 * (bms_import_remote_image_fetches()): each as a temporary file, as
 * bms_import_download_remote_image() gives it, or what stopped its
 * download. An import item's are downloaded before its transaction starts
 * (bms_import_commit_preview_item()), so no row stays locked while a
 * download waits for another site.
 *
 * @param array<string,string> $fetches address => address to fetch
 * @return array<string,array{path:string,mime:string,size:int,filename:string}|Throwable>
 */
function bms_import_download_remote_images(array $fetches): array
{
    $downloads = [];
    foreach ($fetches as $url => $href) {
        try {
            $download = bms_import_download_remote_image($href);
            $downloads[$url] = $download;
        } catch (Throwable $e) {
            $downloads[$url] = $e;
        }
    }
    return $downloads;
}

/** The downloaded image $download as bms_media_upload() takes a file. @param array{path:string,mime:string,size:int,filename:string} $download */
function bms_import_remote_image_file(array $download): array
{
    return ['name' => $download['filename'], 'type' => $download['mime'], 'tmp_name' => $download['path'], 'error' => UPLOAD_ERR_OK, 'size' => $download['size']];
}

/**
 * Remove the temporary files of downloads that were not copied into Media.
 *
 * @param array<string,array{path:string,mime:string,size:int,filename:string}|Throwable> $downloads
 */
function bms_import_discard_remote_images(array $downloads): void
{
    foreach ($downloads as $download) {
        if (is_array($download) && is_file((string)$download['path'])) {
            @unlink((string)$download['path']);
        }
    }
}

/**
 * Apply an import's media choice to the images and staged media of $body. A
 * remote image in code is text and stays, but staged media never does: its
 * address is no one's outside the import.
 * A remote image is copied from $downloads when it was downloaded already
 * (bms_import_download_remote_images()); one that was not is downloaded
 * now. A download or copy that failed fails each later reference to the
 * same address, without another download.
 *
 * @param array<string,string> $cache
 * @param array<string,array{path:string,mime:string,size:int,filename:string}|Throwable> $downloads
 * @return array{body:string,imported:int,removed:int,failed:int,warnings:list<string>}
 */
function bms_import_apply_media_policy_to_body(string $body, string $mediaPolicy, array &$cache, array &$downloads = []): array
{
    $mediaPolicy = in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote';
    $summary = ['body' => $body, 'imported' => 0, 'removed' => 0, 'failed' => 0, 'warnings' => []];

    // An image inside a link follows the media choice as any image does, and
    // the link keeps its address (bms_markdown_rewrite_references()).
    $summary['body'] = bms_markdown_rewrite_references($body, function (array $reference) use ($mediaPolicy, &$cache, &$summary, &$downloads): ?string {
        $isImageMarkup = $reference['image'];
        $alt = trim($reference['label']);
        $url = trim($reference['url']);
        // An image is fetched from the address the public page shows, where
        // each space is written as %20.
        $href = trim($reference['href']);
        $isRemote = $isImageMarkup && !$reference['code'] && bms_import_is_remote_http_url($url);
        $isStaged = bms_import_is_staged_media_url($url);

        if (!$isRemote && !$isStaged) {
            return null;
        }

        if ($mediaPolicy === 'skip') {
            $summary['removed']++;
            // A link to staged media goes; the images in its label stay.
            return implode(' ', $reference['images']);
        }

        if ($isRemote && $mediaPolicy === 'remote') {
            return null;
        }

        try {
            if (!isset($cache[$url])) {
                if ($isStaged) {
                    $localUrl = bms_import_staged_file_to_media($url, $alt);
                } else {
                    $download = $downloads[$url] ?? bms_import_download_remote_images([$url => $href])[$url];
                    if ($download instanceof Throwable) {
                        $downloads[$url] = $download;
                        throw $download;
                    }
                    try {
                        $media = bms_media_upload(bms_import_remote_image_file($download), $alt !== '' ? $alt : 'Imported image', 'Imported from remote import', ['generate_derivatives' => false, 'read' => $download['read'] ?? null]);
                    } catch (Throwable $e) {
                        $downloads[$url] = $e;
                        throw $e;
                    } finally {
                        if (is_file($download['path'])) {
                            @unlink($download['path']);
                        }
                    }
                    $localUrl = bms_media_public_url_for_item($media);
                    if ($localUrl === '') {
                        throw new RuntimeException('Imported media did not return a public URL.');
                    }
                }
                $cache[$url] = $localUrl;
                $summary['imported']++;
            }
            $safeLabel = str_replace(["\r", "\n", '[', ']'], [' ', ' ', '', ''], $alt !== '' ? $alt : 'Imported media');
            if ($isImageMarkup) {
                // Code marks in it would make it code, and no image.
                return '![' . str_replace('`', "'", $safeLabel) . '](' . $cache[$url] . $reference['title'] . ')';
            }
            // A link's label keeps the images in it as they are.
            return '[' . ($reference['images'] !== [] ? $reference['label'] : $safeLabel) . '](' . $cache[$url] . $reference['title'] . ')';
        } catch (BMS_ImportSourceUnavailable $e) {
            // The archive is gone or changed: the item fails, rather than
            // losing its media.
            throw $e;
        } catch (Throwable $e) {
            $summary['failed']++;
            $summary['warnings'][] = 'Could not import media ' . $url . ': ' . bms_failure_message($e, 'An error on this site stopped the copy. The server error log has the detail.', 'import-media');
            return $isStaged ? ($isImageMarkup ? '' : implode(' ', $reference['images'])) : null;
        }
    }, '[^)\r\n]+?');

    $summary['body'] = trim(bms_import_collapse_blank_lines($summary['body']));
    return $summary;
}

/** $body with runs of blank lines as one, but for those in a code block. */
function bms_import_collapse_blank_lines(string $body): string
{
    if (!str_contains($body, '```')) {
        return preg_replace('/\n{3,}/', "\n\n", $body) ?? $body;
    }
    $lines = [];
    $code = false;
    $blank = false;
    foreach (explode("\n", $body) as $line) {
        if ($code) {
            $code = preg_match('/^```\s*$/', trim($line)) !== 1;
            $lines[] = $line;
            continue;
        }
        if ($line === '' && $blank) {
            continue;
        }
        $blank = $line === '';
        $code = preg_match('/^```[A-Za-z0-9_-]*\s*$/', trim($line)) === 1;
        $lines[] = $line;
    }
    return implode("\n", $lines);
}


