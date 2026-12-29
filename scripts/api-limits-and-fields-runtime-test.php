<?php
/**
 * Remote API: what one token's requests may take, and the fields a request
 * sends (Work 90A). Against a disposable site:
 *
 * - An import has one deadline for the image and its redirects, and a
 *   request one for all the images it imports. Two requests import at the
 *   same moment; the next gets 429 media_import_busy with Retry-After, has
 *   stored nothing, and can be sent again with its key.
 * - A post whose text many others have gets the next number after them with
 *   a few dozen questions to the database.
 * - A token stores at most 1 GB of media in 24 hours, smaller sizes counted.
 *   Past it an upload, an import and a post that brings an image get 429
 *   media_daily_limit with Retry-After, and nothing is stored.
 * - A request whose address holds bytes that are no text, or is very long, is
 *   in the audit log as any other is.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'config' => ['site_name' => 'API Fields Fixture', 'site_tagline' => 'API fields', 'remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1', 'remote_posting_rate_limit_per_minute' => '600'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$newToken = static fn(string $name, array $scopes): string => (string)(bms_api_create_token($name, $scopes, null, $ownerId)['plain_token'] ?? '');
$full = $newToken('Full probe', ['status:read', 'stream:read', 'stream:draft', 'stream:publish', 'media:upload', 'media:read']);
bts_expect(bts_site_answers($site) && strlen($full) > 30, 'Isolated loopback server starts and the token exists');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

const ALF_POSTS = '/api/v1/stream/posts';
const ALF_MEDIA = '/api/v1/media';
const ALF_IMPORT = '/api/v1/media/import';

/** A request to $path with the JSON $payload, or the body itself; the response with its decoded JSON. */
$send = static function (string $path, array|string $payload, string $bearer = '', array $headers = []) use ($site, $full): array {
    $cookies = [];
    $response = bts_request($site, $path, $cookies, null, [
        'method' => 'POST', 'body' => is_string($payload) ? $payload : (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION),
        'headers' => ['Content-Type: application/json', 'Authorization: Bearer ' . ($bearer !== '' ? $bearer : $full), ...$headers],
    ]);
    return $response + ['json' => json_decode((string)$response['body'], true)];
};
$get = static function (string $path, string $bearer = '') use ($site, $full): array {
    $cookies = [];
    $response = bts_request($site, $path, $cookies, null, ['headers' => ['Authorization: Bearer ' . ($bearer !== '' ? $bearer : $full)]]);
    return $response + ['json' => json_decode((string)$response['body'], true)];
};
$code = static fn(array $response): string => (string)($response['json']['error']['code'] ?? '');
$said = static fn(array $response): string => (string)($response['json']['error']['message'] ?? '');
$answer = static fn(array $response): string => 'HTTP ' . $response['status'] . ($code($response) !== '' ? ' ' . $code($response) . ': ' . $said($response) : '');
$count = static fn(string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}{$table}`")->fetchColumn();
/** Check that $response is a refusal with $status and $expectedCode whose message holds each of $words. */
$refused = static function (string $label, array $response, int $status, string $expectedCode, string ...$words) use ($code, $said, $answer): bool {
    $named = array_filter($words, static fn(string $word): bool => !str_contains($said($response), $word)) === [];
    return bts_check($response['status'] === $status && $code($response) === $expectedCode && $named, $label . ' (' . $answer($response) . ')');
};
/** A PNG of $width by $height, whose colour $shade makes its own. */
$png = static function (int $width = 40, int $height = 30, int $shade = 90): string {
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, $shade % 256, 120, 40));
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
};

bts_section('An import has one deadline, its redirects included', static function (): void {
    $resolver = static fn(string $host): array => ['93.184.216.34'];
    $asked = [];
    // Each server takes three tenths of a second, and leads on to the next.
    $transport = static function (array $target, array $options) use (&$asked): array {
        $asked[] = (float)($options['deadline'] ?? 0);
        usleep(300000);
        return ['status' => 302, 'headers' => ['location' => ['/next' . count($asked) . '.png']], 'body' => '', 'content_type' => '', 'primary_ip' => '93.184.216.34'];
    };
    $attempt = static function (?float $deadline) use ($transport, $resolver, &$asked): string {
        $asked = [];
        try {
            bms_import_download_remote_image('https://public.example/a.png', $transport, $resolver, $deadline);
            return 'taken';
        } catch (RuntimeException $e) {
            return $e->getMessage();
        }
    };
    $before = microtime(true);
    $said = $attempt(null);
    bts_check(count($asked) === 4 && count(array_unique($asked)) === 1 && abs($asked[0] - $before - BMS_IMPORT_REMOTE_IMAGE_SECONDS) < 1, 'An import and its three redirects have one deadline, ' . BMS_IMPORT_REMOTE_IMAGE_SECONDS . ' seconds from its start (' . $said . ')');
    $said = $attempt(microtime(true) + 0.5);
    bts_check(count($asked) === 2 && $said === 'Remote image download failed: Timeout was reached.', 'With half a second left, the third server is not asked (' . count($asked) . ' asked, ' . $said . ')');
});

bts_section('Two requests import at the same moment, and the next is refused', static function () use ($site, $send, $refused, $code, $answer, $count, $prefix): void {
    // Two requests that wait for a slow server, as their locks show it.
    $waiting = bts_pdo();
    $lock = static fn(int $place): string => $waiting->quote('bms_api_import_' . substr(hash('sha256', (string)getenv('BMS_DB_NAME') . '|' . $prefix . '|' . $place), 0, 32));
    foreach ([1, 2] as $place) {
        bts_expect((int)$waiting->query('SELECT GET_LOCK(' . $lock($place) . ', 0)')->fetchColumn() === 1, 'Place ' . $place . ' is free before');
    }
    $import = ['image_url' => 'http://127.0.0.1/photo.png'];
    $post = ['content' => 'A photo from elsewhere', 'status' => 'draft', 'media_imports' => [$import]];
    $before = [$count('posts'), $count('media')];
    foreach (['An import' => [ALF_IMPORT, $import, []], 'A post that imports' => [ALF_POSTS, $post, ['Idempotency-Key: busy']]] as $label => [$path, $payload, $headers]) {
        $response = $send($path, $payload, '', $headers);
        $refused($label . ' while two others wait for their images is refused', $response, 429, 'media_import_busy');
        bts_check((int)bts_header($response, 'Retry-After') >= 1, 'and is told when to try again (' . bts_header($response, 'Retry-After') . ' seconds)');
    }
    bts_check($send(ALF_POSTS, ['content' => 'No photo', 'status' => 'draft'])['status'] === 201, 'A post without an import is taken meanwhile');
    bts_check([$count('posts') - 1, $count('media')] === $before, 'and the refused ones have stored nothing');
    $waiting->query('SELECT RELEASE_LOCK(' . $lock(1) . ')')->fetchAll();
    // The address is refused for safety once the request has its place.
    $refused('An import once one of them is done has its turn', $send(ALF_IMPORT, $import), 422, 'unsafe_media_import_url');
    $refused('and so has the post, with the same key', $send(ALF_POSTS, $post, '', ['Idempotency-Key: busy']), 422, 'unsafe_media_import_url');
    $refused('A second import after it too: the place was given back', $send(ALF_IMPORT, $import), 422, 'unsafe_media_import_url');
    $waiting->query('SELECT RELEASE_LOCK(' . $lock(2) . ')')->fetchAll();
});

bts_section('A post whose text many others have', static function () use ($site, $pdo, $prefix, $send, $answer): void {
    $post = ['content' => 'Backup finished.', 'status' => 'draft'];
    $slug = static fn(array $response): string => (string)($response['json']['post']['slug'] ?? '');
    bts_check($slug($send(ALF_POSTS, $post)) === 'backup-finished' && $slug($send(ALF_POSTS, $post)) === 'backup-finished-2', 'The first two are backup-finished and backup-finished-2');
    $columns = implode(',', array_diff($pdo->query("SHOW COLUMNS FROM `{$prefix}posts`")->fetchAll(PDO::FETCH_COLUMN), ['id', 'slug', 'object_uuid']));
    $copy = static function (int $from, int $to) use ($pdo, $prefix): void {
        $row = $pdo->query("SELECT * FROM `{$prefix}posts` WHERE slug = 'backup-finished'")->fetch(PDO::FETCH_ASSOC);
        unset($row['id']);
        foreach (array_chunk(range($from, $to), 500) as $numbers) {
            $values = [];
            foreach ($numbers as $number) {
                array_push($values, ...array_values(['slug' => 'backup-finished-' . $number, 'markdown_path' => null, 'html_path' => null] + $row));
            }
            $names = array_keys(['slug' => '', 'markdown_path' => null, 'html_path' => null] + $row);
            $pdo->prepare("INSERT INTO `{$prefix}posts` (`" . implode('`,`', $names) . '`) VALUES ' . implode(',', array_fill(0, count($numbers), '(' . implode(',', array_fill(0, count($names), '?')) . ')')))->execute($values);
        }
    };
    $copy(3, 3000);
    $asked = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/functions.php';
        bms_stream_unique_slug('something-else');
        $count = static fn(): int => (int)bms_db()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        $before = $count();
        $slug = bms_stream_unique_slug('backup-finished');
        bts_out([$slug, $count() - $before]);
        PHP);
    bts_check($asked[0] === 'backup-finished-3001' && $asked[1] < 400, 'After 3,000 with the same text, the next address is found with a few dozen tries (' . bts_show($asked) . ')');
    bts_check($slug($send(ALF_POSTS, $post)) === 'backup-finished-3001', 'and the next post gets it');
    $page = bts_run($site, 'bts_out([bms_page_unique_slug("backup-finished"), bms_stream_unique_slug("backup-finished", "backup-finished-7")]);');
    bts_check_same($page, ['backup-finished-3002', 'backup-finished-7'], 'A Page\'s address from the same words, and the address of the post that has number 7,');
    $pdo->exec("DELETE FROM `{$prefix}posts` WHERE slug LIKE 'backup-finished%'");
    // Numbers in the first twenty are given again as before, and a year or a date at the end of an address is no number of the site's.
    $taken = array_fill_keys(['a', 'a-2', 'a-3', 'a-5', 'b', 'b-2', 'b-2026', 'b-20261229', 'c'], true) + array_fill_keys(array_map(static fn(int $n): string => 'd-' . $n, [...range(2, 30), 2026, 20261229]), true) + ['d' => true];
    $given = [];
    foreach (['a', 'b', 'c', 'd', 'e'] as $base) {
        $given[] = bms_first_free_slug($base, static fn(string $slug): bool => isset($taken[$slug]));
    }
    bts_check_same($given, ['a-4', 'b-3', 'c-2', 'd-31', 'e'], 'The free address next to a, b, c, d and e');
});

bts_section('What one token stores in a day', static function () use ($pdo, $prefix, $send, $refused, $answer, $count, $newToken, $png): void {
    $uploads = $newToken('Uploads probe', ['stream:draft', 'media:upload']);
    $other = $newToken('Other uploads probe', ['media:upload']);
    $id = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}api_tokens` WHERE token_name = 'Uploads probe'")->fetchColumn();
    $row = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, public_path, mime_type, file_size, image_variants_json, api_token_id, created_at, updated_at) VALUES (?, ?, 'image/png', ?, ?, ?, DATE_SUB(NOW(), INTERVAL ? MINUTE), NOW())");
    $megabyte = 1024 * 1024;
    $variants = static fn(int $bytes): string => (string)json_encode(['small' => ['path' => 'media/_generated/a.png', 'width' => 480, 'file_size' => $bytes], 'large' => ['path' => 'media/_generated/b.png', 'width' => 1200, 'file_size' => $bytes]]);
    foreach ([['old', 900 * $megabyte, null, 25 * 60], ['first', 100 * $megabyte, $variants(100 * $megabyte), 23 * 60], ['second', 700 * $megabyte, 'not JSON', 60]] as $index => [$name, $bytes, $json, $minutes]) {
        $row->execute([$name . '.png', 'media/2026/01/day-' . $name . '.png', $bytes, $json, $id, $minutes]);
    }
    $upload = static fn(int $shade): array => ['filename' => 'day.png', 'content_base64' => base64_encode($png(40, 30, $shade))];
    $response = $send(ALF_MEDIA, $upload(1), $uploads);
    bts_check($response['status'] === 201, 'With 1,000 MB stored in the last day, and more before it, an upload is taken (' . $answer($response) . ')');
    $row->execute(['third.png', 'media/2026/01/day-third.png', 24 * $megabyte, null, $id, 30]);
    $before = [$count('media'), $count('posts')];
    foreach ([
        'an upload' => [ALF_MEDIA, $upload(2)],
        'an import, before its image is asked for' => [ALF_IMPORT, ['image_url' => 'http://127.0.0.1/photo.png']],
        'a post with an upload' => [ALF_POSTS, ['content' => 'With a photo', 'media_uploads' => [$upload(3)]]],
        'a post with an import' => [ALF_POSTS, ['content' => 'With a photo', 'media_imports' => ['http://127.0.0.1/photo.png']]],
    ] as $what => [$path, $payload]) {
        $response = $send($path, $payload, $uploads);
        $wait = (int)bts_header($response, 'Retry-After');
        $refused('With 1 GB stored in the last day, ' . $what . ' is refused', $response, 429, 'media_daily_limit', '1 GB');
        bts_check($wait > 3500 && $wait <= 3601, 'and can be sent again once the first of it is a day old, in an hour (' . $wait . ' seconds)');
    }
    bts_check([$count('media'), $count('posts')] === $before, 'Nothing is stored for any of them');
    bts_check($send(ALF_POSTS, ['content' => 'Without a photo'], $uploads)['status'] === 201 && $send(ALF_MEDIA, $upload(4), $other)['status'] === 201, 'A post without an image is taken, and another token\'s upload');
    $pdo->exec("UPDATE `{$prefix}media` SET file_size = " . (100 * $megabyte - 200) . " WHERE filename = 'first.png'");
    $two = $send(ALF_POSTS, ['content' => 'With two photos', 'media_uploads' => [$upload(5), $upload(6)]], $uploads);
    $refused('A post whose second image would go past it is refused whole', $two, 429, 'media_daily_limit');
    bts_check($count('media') === $before[0] + 1, 'and stores neither');
    $pdo->exec("DELETE FROM `{$prefix}media` WHERE public_path LIKE 'media/2026/01/day-%'");
});

bts_section('Every request with a token is in the audit log', static function () use ($site, $ownerId): void {
    // Web servers hand on the bytes of an address as they came; the
    // disposable site's own server takes no such address, so the line is
    // written as the endpoint writes it.
    foreach ([
        'an ordinary address' => ['/api/v1/stream/posts', '/api/v1/stream/posts'],
        'an address with bytes that are no text' => ['%FF%FE/../api/v1/stream/posts', '/??/../api/v1/stream/posts'],
        'an address of 300 letters with accents' => ['blog/' . rawurlencode(str_repeat('é', 300)) . '/api', '/blog/' . str_repeat('é', 249)],
    ] as $what => [$address, $route]) {
        $line = bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/api.php';
            $_SERVER['REQUEST_METHOD'] = 'POST';
            $_SERVER['REQUEST_URI'] = '/' . ltrim(rawurldecode($arguments['address']), '/') . '?a=1';
            $id = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}api_tokens`")->fetchColumn();
            $before = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_audit_log`")->fetchColumn();
            bms_api_record_audit($id, 'remote_draft_created', true, 201, 'Remote draft created: logged');
            $row = $pdo->query("SELECT route FROM `{$prefix}api_audit_log` ORDER BY id DESC LIMIT 1")->fetchColumn();
            bts_out([(int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}api_audit_log`")->fetchColumn() - $before, (string)$row]);
            PHP, ['address' => $address]);
        bts_check_same($line, [1, $route], 'A request sent to ' . $what . ': its lines in the log, and their route,');
    }
});

bts_finish('API limits and fields test');
