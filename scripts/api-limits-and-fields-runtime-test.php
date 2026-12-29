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
 * - A field of another kind than docs/openapi/bonumark-stream-api.json gives
 *   is refused by its name with 422 invalid_field and stores nothing: every
 *   field, sent as every other kind. A field that is null, or an empty text
 *   where none is taken, was not sent. An unknown field is ignored.
 * - The PowerShell examples of docs/REMOTE-POSTING-CLIENTS.md send their
 *   JSON as UTF-8 and say so, and the site takes such a body, with accents
 *   and emoji, for a post and for an image.
 * - A value the site can't store, or no post can have, is refused by its
 *   name before anything is stored: a date that is no day or is to come, a
 *   time the calendar or the database doesn't have, a file name or caption
 *   that is not UTF-8, a file name over 255 characters, a scheduled_at for a
 *   post that isn't scheduled. The corrected request can use the same key. A
 *   slug of 190 letters that is taken gets the next free one.
 * - An image too large for PHP is said to be, with the sizes, and a file
 *   refused for its type names only the image types.
 * - An image is taken as what is in it, whatever its name's ending: through
 *   the API, an import, Media in Admin and the composer. The stored file has
 *   the right ending. A file that is no image is still refused by its name,
 *   and a file put back from an export keeps its name's rule.
 * - Alt text with code marks shows its image, in the Markdown the API writes
 *   and in the Markdown Media in Admin gives.
 * - A video, a sound and a document named by their ids show as what Media in
 *   Admin writes for them, with the words sent for them.
 * - A gallery shows the library's words for a picture it names, and the
 *   answer gives those. An image the request brings keeps its own.
 * - The read API takes modified_after as it writes a time, gives a post's
 *   public title and not its Internal title, and gives the text as sent.
 * - Two requests with one key and different contents, each with a number too
 *   large for PHP, are told apart.
 * - Admin refuses a token whose expiration date has passed, counts a token's
 *   name in letters, and says what publishing needs.
 * - While an upgrade puts its files in place, every address of the API
 *   answers with JSON.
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

/** Post a multipart form to POST /api/v1/media, written byte by byte, so names and values can be anything. */
$form = static function (string $id, string $bearer, array $fields, array $files): array {
    $boundary = 'alf' . bin2hex(random_bytes(8));
    $body = '';
    foreach ($fields as $name => $value) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"\r\n\r\n{$value}\r\n";
    }
    foreach ($files as $name => [$filename, $bytes]) {
        $body .= "--{$boundary}\r\nContent-Disposition: form-data; name=\"{$name}\"; filename=\"{$filename}\"\r\nContent-Type: application/octet-stream\r\n\r\n{$bytes}\r\n";
    }
    $cookies = [];
    $response = bts_request($id, ALF_MEDIA, $cookies, null, ['method' => 'POST', 'body' => $body . "--{$boundary}--\r\n", 'headers' => ['Content-Type: multipart/form-data; boundary=' . $boundary, 'Authorization: Bearer ' . $bearer]]);
    return $response + ['json' => json_decode((string)$response['body'], true)];
};

bts_section('A field of the wrong kind is refused with its name', static function () use ($root, $send, $form, $site, $full, $refused, $code, $said, $answer, $count, $png): void {
    $schemas = json_decode((string)file_get_contents($root . '/docs/openapi/bonumark-stream-api.json'), true)['components']['schemas'];
    $kind = static function (array $schema) use (&$kind): string {
        $named = basename((string)($schema['$ref'] ?? ''));
        return match (true) {
            $named !== '' => 'object',
            ($schema['type'] ?? '') === 'array' => 'array',
            default => (string)$schema['type'],
        };
    };
    $image = base64_encode($png());
    $values = ['string' => 'text', 'integer' => 17, 'boolean' => true, 'array' => ['text'], 'object' => ['id' => 17], 'number' => 1.5];
    // The answers to $field of $base sent as every kind but $kind that are not the refusal.
    $wrong = static function (string $path, array $base, string $field, string $kind, string $within) use ($values, $send, $code, $said): array {
        $bad = [];
        foreach ($values as $other => $value) {
            if ($other === $kind) {
                continue;
            }
            $payload = $base;
            if ($within === '') {
                $payload[$field] = $value;
            } else {
                $payload[$within] = [[$field => $value] + ($base[$within][0] ?? [])];
            }
            $name = $within === '' ? $field : $within . '[0].' . $field;
            $response = $send($path, $payload);
            if ($response['status'] !== 422 || $code($response) !== 'invalid_field' || !str_starts_with($said($response), $name . ' must be ')) {
                $bad[] = $name . ' as ' . $other . ': HTTP ' . $response['status'] . ' ' . $said($response);
            }
        }
        return $bad;
    };
    $before = [$count('posts'), $count('media')];
    $bad = [];
    $tried = 0;
    foreach ([
        [ALF_POSTS, 'CreateStreamPostRequest', ['content' => 'Hello', 'status' => 'draft'], ''],
        [ALF_POSTS, 'EmbeddedMediaReference', ['content' => 'Hello', 'media_items' => [['media_id' => 1]]], 'media_items'],
        [ALF_POSTS, 'EmbeddedMediaUpload', ['content' => 'Hello', 'media_uploads' => [['filename' => 'a.png', 'content_base64' => $image]]], 'media_uploads'],
        [ALF_POSTS, 'ImportMediaRequest', ['content' => 'Hello', 'media_imports' => [['image_url' => 'http://127.0.0.1/a.png']]], 'media_imports'],
        [ALF_MEDIA, 'UploadMediaJsonRequest', ['filename' => 'a.png', 'content_base64' => $image], ''],
        [ALF_IMPORT, 'ImportMediaRequest', ['image_url' => 'http://127.0.0.1/a.png'], ''],
    ] as [$path, $schema, $base, $within]) {
        foreach ($schemas[$schema]['properties'] as $field => $property) {
            $tried++;
            array_push($bad, ...$wrong($path, $base, $field, $kind($property), $within));
        }
    }
    bts_check($tried > 60 && $bad === [], 'Each of the ' . $tried . ' fields of the OpenAPI file, sent as every other kind, is refused by its name (' . bts_show(array_slice($bad, 0, 6)) . ')');
    foreach ([
        'a list of ids with an object in it' => [['media_ids' => [1, ['id' => 2]]], 'media_ids[1] must be a whole number from 1 up.'],
        'an id as text' => [['media_id' => '17'], 'media_id must be a whole number from 1 up.'],
        'the id 0' => [['media_id' => 0], 'media_id must be a whole number from 1 up.'],
        'a list for one upload' => [['media_upload' => [['filename' => 'a.png']]], 'media_upload must be an object.'],
        'an object for a list of addresses' => [['media_urls' => ['a' => '/media/a.png']], 'media_urls must be a list.'],
        'an import that is nothing' => [['media_imports' => [null]], 'media_imports[0] must be an object, or an address as text.'],
        'the words of an image at an address' => [['image_url' => 'http://127.0.0.1/a.png', 'alt_text' => ['A', 'B']], 'alt_text must be text.'],
    ] as $what => [$fields, $message]) {
        $refused('A post with ' . $what, $send(ALF_POSTS, ['content' => 'Hello'] + $fields), 422, 'invalid_field', $message);
    }
    $refused('A form whose alt text is a list', $form($site, $full, ['alt_text[]' => 'A'], ['media_file' => ['a.png', $png()]]), 422, 'invalid_field', 'alt_text must be text.');
    $refused('A form with a list of files', $form($site, $full, [], ['media_file[]' => ['a.png', $png()]]), 422, 'invalid_field', 'media_file must be one file.');
    foreach (['published', 'draft'] as $status) {
        $refused('A ' . $status . ' post with a time to come', $send(ALF_POSTS, ['content' => 'For later', 'status' => $status, 'confirm_publish' => true, 'scheduled_at' => '2030-06-25T09:30']), 422, 'invalid_field', 'scheduled_at is for a scheduled post.');
    }
    bts_check([$count('posts'), $count('media')] === $before, 'None of them stored anything');
    $uploaded = $send(ALF_MEDIA, ['filename' => 'a.png', 'content_base64' => $image, 'caption' => null]);
    $id = $uploaded['json']['media']['media_id'] ?? 0;
    $taken = $send(ALF_POSTS, ['content' => null, 'body' => 'Fields left empty', 'title' => null, 'media_id' => '', 'media_ids' => (float)$id === 0.0 ? [] : [(float)$id], 'media_items' => null, 'media_import' => '', 'confirm_publish' => '', 'scheduled_at' => '',
        'tags' => ['a', 'b'], 'caption' => ['unknown here'], 'anything' => ['else' => 1]]);
    bts_check($taken['status'] === 201 && ($taken['json']['post']['embedded_media'][0]['media_id'] ?? null) === $id, 'Fields that are null or empty, 17.0 for 17, and fields the API doesn\'t know are taken (' . $answer($taken) . ')');
});

bts_section('The PowerShell examples', static function () use ($root, $site, $full, $get, $png): void {
    $examples = preg_match_all('/```powershell\n(.*?)```/s', (string)file_get_contents($root . '/docs/REMOTE-POSTING-CLIENTS.md'), $blocks) > 0 ? $blocks[1] : [];
    $json = array_filter($examples, static fn(string $example): bool => str_contains($example, 'ConvertTo-Json'));
    $right = array_filter($json, static fn(string $example): bool => str_contains($example, '$Body = [System.Text.Encoding]::UTF8.GetBytes($Json)') && str_contains($example, '-ContentType "application/json; charset=utf-8"') && !str_contains($example, '"Content-Type" ='));
    bts_check(count($examples) >= 5 && count($json) === 3 && count($right) === 3, 'Each of the ' . count($json) . ' that send JSON sends UTF-8 bytes and says so (' . count($right) . ')');
    $text = 'Grüße aus Köln 🚢 東京';
    $answers = [];
    foreach ([ALF_POSTS => ['content' => $text, 'status' => 'published', 'confirm_publish' => true], ALF_MEDIA => ['filename' => 'example.png', 'content_base64' => base64_encode($png()), 'alt_text' => $text]] as $path => $payload) {
        $cookies = [];
        $answers[] = json_decode(bts_request($site, $path, $cookies, null, ['method' => 'POST', 'body' => (string)json_encode($payload, JSON_UNESCAPED_UNICODE), 'headers' => ['Content-Type: application/json; charset=utf-8', 'Authorization: Bearer ' . $full]])['body'], true);
    }
    bts_check_same([$get(ALF_POSTS . '?id=' . ($answers[0]['post']['post_id'] ?? 0))['json']['post']['content']['markdown'] ?? null, $answers[1]['media']['alt_text'] ?? null], [$text, $text], 'The words of a post and of an image sent so');
});

bts_section('A value the site can\'t store is refused with its name', static function () use ($site, $full, $send, $form, $get, $refused, $answer, $count, $png): void {
    $image = ['filename' => 'photo.png', 'content_base64' => base64_encode($png(40, 30, 7))];
    $before = [$count('posts'), $count('media')];
    $day = static fn(string $when): string => (new DateTimeImmutable($when, new DateTimeZone('UTC')))->format('Y-m-d');
    $scheduled = ['content' => 'For later', 'status' => 'scheduled'];
    foreach ([
        'the date 2026-02-31' => [['date' => '2026-02-31'], 'invalid_date', 'date'],
        'the date 0000-00-00' => [['date' => '0000-00-00'], 'invalid_date', 'date'],
        'the date June 10' => [['date' => 'June 10'], 'invalid_date', 'YYYY-MM-DD'],
        'the date 9999-12-31' => [['date' => '9999-12-31'], 'invalid_date', 'a day to come'],
        'a date three days ahead' => [['date' => $day('+3 days')], 'invalid_date', 'a day to come'],
        'a schedule for February 30' => [$scheduled + ['scheduled_at' => '2030-02-30T09:30'], 'invalid_scheduled_at', 'scheduled_at'],
        'a schedule at 24:00' => [$scheduled + ['publish_at' => '2030-02-20 24:00'], 'invalid_scheduled_at', 'scheduled_at'],
    ] as $what => [$fields, $error, $word]) {
        $refused('A post with ' . $what, $send(ALF_POSTS, $fields + ['content' => 'x', 'media_uploads' => [$image]], '', ['Idempotency-Key: values']), 422, $error, $word);
    }
    $refused('A file name that is not UTF-8', $form($site, $full, [], ['media_file' => ["caf\xE9.png", $png()]]), 422, 'invalid_field', 'file name', 'UTF-8');
    $refused('A caption that is not UTF-8', $form($site, $full, ['caption' => "caf\xE9"], ['media_file' => ['a.png', $png()]]), 422, 'invalid_field', 'caption must be UTF-8 text.');
    foreach (['An import named' => [ALF_IMPORT, ['image_url' => 'https://93.184.216.34/a.png', 'filename' => str_repeat('é', 252) . '.png']], 'An upload named' => [ALF_MEDIA, ['filename' => str_repeat('é', 252) . '.png'] + $image]] as $what => [$path, $payload]) {
        $refused($what . ' with 256 letters', $send($path, $payload), 422, 'invalid_field', 'file name', '255 characters');
    }
    bts_check([$count('posts'), $count('media')] === $before, 'None of them stored anything');
    $fixed = $send(ALF_POSTS, ['content' => 'x', 'date' => $day('today'), 'media_uploads' => [$image]], '', ['Idempotency-Key: values']);
    bts_check($fixed['status'] === 201, 'The corrected post is taken with the same key (' . $answer($fixed) . ')');
    $named = $send(ALF_MEDIA, ['filename' => str_repeat('é', 251) . '.png'] + $image);
    bts_check($named['status'] === 201 && ($named['json']['media']['original_filename'] ?? '') === str_repeat('é', 251) . '.png', 'A name of 255 letters is kept whole (' . $answer($named) . ')');
    $tomorrow = $send(ALF_POSTS, ['content' => 'x', 'date' => $day('+1 day')]);
    $old = $send(ALF_POSTS, ['content' => 'x', 'date' => '1931-05-04']);
    bts_check($tomorrow['status'] === 201 && $old['status'] === 201, 'Tomorrow, which is today further east, and a day long ago are taken (' . $answer($tomorrow) . ', ' . $answer($old) . ')');
    $later = $send(ALF_POSTS, $scheduled + ['scheduled_at' => '2030-02-28T09:30:15', 'date' => '2030-02-28']);
    bts_check(($later['json']['post']['scheduled_at'] ?? '') === '2030-02-28 09:30:15', 'A schedule with its own day as date is taken (' . $answer($later) . ')');

    // A slug as long as the posts table keeps.
    $slugs = [];
    foreach ([190, 190, 190, 189, 189, 200] as $length) {
        $slugs[] = (string)($send(ALF_POSTS, ['content' => 'x', 'slug' => str_repeat('b', $length)])['json']['post']['slug'] ?? '');
    }
    bts_check_same($slugs, [str_repeat('b', 190), str_repeat('b', 180), str_repeat('b', 180) . '-2', str_repeat('b', 189), str_repeat('b', 180) . '-3', str_repeat('b', 180) . '-4'], 'Slugs of 189 letters and more, taken again and again,');
});

bts_section('The schedule at the end of the calendar', static function () use ($refused): void {
    // Where the site is behind UTC, the last hours of 9999 are in the year 10000 there.
    $west = bts_site_start(['timezone' => 'America/New_York', 'config' => ['remote_posting_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1']]);
    try {
        $token = (string)bts_run($west, 'require_once __DIR__ . "/_bonumark_stream/app/api.php"; bts_out(bms_api_create_token("West", ["stream:draft", "stream:publish"], null, 1)["plain_token"]);');
        $cookies = [];
        $response = bts_request($west, ALF_POSTS, $cookies, null, ['method' => 'POST', 'body' => '{"content":"x","scheduled_at":"9999-12-31T23:59"}', 'headers' => ['Content-Type: application/json', 'Authorization: Bearer ' . $token]]);
        $refused('A schedule for the last minute of 9999 in New York', $response + ['json' => json_decode($response['body'], true)], 422, 'invalid_scheduled_at', 'year 10000');
    } finally {
        bts_site_stop($west);
    }
});

bts_section('An image too large for PHP, and the types the API takes', static function () use ($form, $refused, $png): void {
    $small = bts_site_start(['config' => ['remote_posting_enabled' => '1', 'remote_media_upload_enabled' => '1'], 'php_ini' => ['upload_max_filesize=1M', 'post_max_size=2M']]);
    try {
        $token = (string)bts_run($small, 'require_once __DIR__ . "/_bonumark_stream/app/api.php"; bts_out(bms_api_create_token("Small", ["media:upload"], null, 1)["plain_token"]);');
        $refused('A file of 1.5 MB where PHP takes 1 MB', $form($small, $token, [], ['media_file' => ['IMG_4021.jpg', $png() . str_repeat('x', 1572864)]]), 422, 'media_upload_invalid', 'too large', '1 MB');
        $refused('A request of 2.5 MB where PHP takes 2 MB', $form($small, $token, ['alt_text' => 'A photo'], ['media_file' => ['IMG_4022.jpg', $png() . str_repeat('x', 2621440)]]), 413, 'payload_too_large', '2.5 MB', '2 MB');
        $refused('A form without a file', $form($small, $token, ['alt_text' => 'A photo'], []), 422, 'media_file_required');
        foreach (['IMG_4023.HEIC' => "\0\0\0\x18ftypheic\0\0\0\0mif1heic", 'notes.pdf' => "%PDF-1.4\n%%EOF"] as $name => $bytes) {
            $response = $form($small, $token, [], ['media_file' => [$name, $bytes]]);
            $refused('A file named ' . $name, $response, 422, 'media_upload_invalid');
            bts_check(!str_contains((string)$response['body'], 'DOCX') && ($name === 'notes.pdf' || str_contains((string)$response['body'], 'JPG, PNG, GIF, and WebP')), 'and is told of no type the API refuses');
        }
    } finally {
        bts_site_stop($small);
    }
});

bts_section('An image is taken as what is in it', static function () use ($site, $root, $full, $form, $send, $refused, $answer, $count, $png): void {
    $canvas = imagecreatetruecolor(30, 20);
    $as = static function (callable $write) use ($canvas): string {
        ob_start();
        $write($canvas);
        return (string)ob_get_clean();
    };
    $images = ['png' => $png(), 'webp' => $as('imagewebp'), 'jpg' => $as('imagejpeg'), 'gif' => $as('imagegif')];
    foreach ([['photo.jpg', 'webp'], ['photo.jpg', 'png'], ['IMG_4021', 'jpg'], ['photo.php', 'png'], ['photo.png', 'gif'], ['photo.jpeg', 'jpg'], ['clip.mp4', 'png'], ['a v1.2', 'webp']] as [$name, $type]) {
        $response = $form($site, $full, [], ['media_file' => [$name, $images[$type]]]);
        $media = $response['json']['media'] ?? [];
        $stored = $root . '/' . ($media['public_path'] ?? 'none');
        $ending = $name === 'photo.jpeg' ? 'jpeg' : $type;
        bts_check($response['status'] === 201 && str_ends_with((string)$media['filename'], '.' . $ending) && $media['original_filename'] === $name && $media['mime_type'] === bms_media_expected_mime_for_extension($type)
            && is_file($stored) && (@getimagesize($stored)['mime'] ?? '') === $media['mime_type'], 'A ' . strtoupper($type) . ' sent as ' . $name . ' is stored as .' . $ending . ' (' . $answer($response) . ', ' . bts_show($media['filename'] ?? null) . ')');
    }
    $refused('A script named photo.png', $form($site, $full, [], ['media_file' => ['photo.png', '<?php echo 1;']]), 422, 'media_upload_invalid', 'valid image');
    $refused('A script named photo.php', $form($site, $full, [], ['media_file' => ['photo.php', '<?php echo 1;']]), 422, 'media_upload_invalid', 'Unsupported');

    // An import: the image of another server, by its bytes, whatever its address and the server say.
    $imports = [];
    foreach ([['https://public.example/photo.jpg', 'image/jpeg', 'webp'], ['https://public.example/image.php?id=4', 'text/html', 'png'], ['https://public.example/pic.axd', 'image/gif', 'gif'], ['https://public.example/photo', 'image/png', 'jpg']] as [$url, $said, $type]) {
        $file = bms_import_download_remote_image($url, static fn(): array => ['status' => 200, 'headers' => [], 'body' => $images[$type], 'content_type' => $said, 'primary_ip' => '93.184.216.34'], static fn(): array => ['93.184.216.34']);
        $valid = bms_media_validate_upload(['name' => $file['filename'], 'tmp_name' => $file['path'], 'error' => UPLOAD_ERR_OK, 'size' => $file['size']], true);
        $imports[] = $file['mime'] . ' .' . $valid['extension'];
        unlink($file['path']);
    }
    bts_check_same($imports, ['image/webp .webp', 'image/png .png', 'image/gif .gif', 'image/jpeg .jpg'], 'What four imports are, and the ending they are stored with,');
    foreach (['https://public.example/' . str_repeat('a', 300) . '.png' => 244, 'https://public.example/caf%E9.png' => 8] as $url => $length) {
        $file = bms_import_download_remote_image($url, static fn(): array => ['status' => 200, 'headers' => [], 'body' => $images['png'], 'content_type' => 'image/png', 'primary_ip' => '93.184.216.34'], static fn(): array => ['93.184.216.34']);
        unlink($file['path']);
        bts_check(mb_check_encoding($file['filename'], 'UTF-8') && mb_strlen($file['filename']) === $length && str_ends_with($file['filename'], '.png'), 'A name in an address that the library could not keep is made one it can (' . mb_substr($file['filename'], -12) . ', ' . mb_strlen($file['filename']) . ' letters)');
    }

    // In Admin: Upload Media and the composer.
    $owner = bts_login($site);
    foreach (['/admin/media-upload.php' => ['/admin/media-upload.php', 'media_file', []], '/admin/quick-post.php' => ['/admin/stream-composer.php', 'stream_media', ['stream_body' => 'A WebP by another name', 'stream_submit_action' => 'publish']]] as $path => [$page, $field, $fields]) {
        $body = bts_request($site, $page, $owner)['body'];
        if (preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $body, $key) === 1) {
            $fields['composer_request_key'] = html_entity_decode($key[1], ENT_QUOTES, 'UTF-8');
        }
        $before = $count('media');
        $response = bts_request($site, $path, $owner, ['csrf_token' => bts_token($body)] + $fields, ['files' => [$field => ['holiday.jpg', 'image/jpeg', $images['webp']]]]);
        $row = bts_row($site, 'media', '1 = 1', [], 'id DESC');
        bts_check($count('media') === $before + 1 && str_ends_with((string)$row['filename'], '.webp') && $row['original_filename'] === 'holiday.jpg', $path . ' takes a WebP named holiday.jpg as a WebP (HTTP ' . $response['status'] . ', ' . bts_show($row['filename'] ?? null) . ')');
    }

    // A caller that keeps the file's name still goes by it, as the restore of an export does.
    $path = bts_temp_file('by-name', '.bin');
    file_put_contents($path, $images['png']);
    foreach (['photo.php' => 'Unsupported media type.', 'photo.jpg' => 'Media type did not match the file extension.'] as $name => $expected) {
        try {
            bms_media_validate_upload(['name' => $name, 'tmp_name' => $path, 'error' => UPLOAD_ERR_OK, 'size' => filesize($path)]);
            $message = 'taken';
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        bts_check(str_starts_with($message, $expected), 'Checked by its name, a PNG named ' . $name . ' is refused (' . $message . ')');
    }
});

bts_section('What a post shows for the media it names', static function () use ($site, $prefix, $pdo, $root, $send, $form, $full, $answer, $png): void {
    $shows = static function (array $response) use ($site): string {
        $cookies = [];
        return html_entity_decode(bts_request($site, (string)parse_url((string)($response['json']['post']['public_url'] ?? '/none'), PHP_URL_PATH), $cookies)['body'], ENT_QUOTES | ENT_HTML5);
    };
    $publish = ['status' => 'published', 'confirm_publish' => true];
    $own = $form($site, $full, ['alt_text' => 'The library\'s words', 'caption' => 'Its caption'], ['media_file' => ['own.png', $png(60, 40, 11)]])['json']['media'];

    // Code marks.
    $alt = 'The `config.php` file in an `editor';
    $post = $send(ALF_POSTS, $publish + ['content' => 'Alt text with code marks', 'media_items' => [['media_id' => $own['media_id'], 'alt_text' => $alt]]]);
    bts_check(preg_match('/<img[^>]*alt="The \'config\.php\' file in an \'editor"/', $shows($post)) === 1 && ($post['json']['post']['embedded_media'][0]['alt_text'] ?? '') === $alt, 'An image whose alt text has code marks shows, and the answer gives the alt text as sent (' . $answer($post) . ')');
    $admin = bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/media.php"; require_once __DIR__ . "/_bonumark_stream/app/markdown.php"; bts_out(bms_markdown_to_html(bms_media_markdown(["alt_text" => $arguments[0]] + bms_media_find($arguments[1]))));', [$alt, $own['media_id']]);
    bts_check(str_contains((string)$admin, 'alt="The &#039;config.php&#039; file in an &#039;editor"'), 'and so does the Markdown Media in Admin gives (' . bts_show(substr((string)$admin, 0, 160)) . ')');

    // Files that are no image, put in the library as Admin stores them.
    $insert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, alt_text, created_at, updated_at) VALUES (?, ?, ?, ?, 4, ?, NOW(), NOW())");
    $ids = [];
    foreach (['clip.mp4' => 'video/mp4', 'tune.mp3' => 'audio/mpeg', 'notes.pdf' => 'application/pdf'] as $name => $mime) {
        $path = 'media/2026/03/bms-' . $name;
        @mkdir(dirname($root . '/' . $path), 0755, true);
        file_put_contents($root . '/' . $path, 'data');
        $insert->execute([basename($path), $name, $path, $mime, 'About ' . $name]);
        $ids[$name] = (int)$pdo->lastInsertId();
    }
    $post = $send(ALF_POSTS, $publish + ['content' => 'Three files', 'media_ids' => [$ids['clip.mp4'], $ids['notes.pdf']], 'media_items' => [['media_id' => $ids['tune.mp3'], 'alt_text' => 'My own words']]]);
    $page = $shows($post);
    bts_check($post['status'] === 201 && preg_match('/<video[^>]*src="[^"]*bms-clip\.mp4"/', $page) === 1 && preg_match('/<audio[^>]*src="[^"]*bms-tune\.mp3"/', $page) === 1 && preg_match('/<a [^>]*href="[^"]*bms-notes\.pdf"[^>]*>About notes\.pdf</', $page) === 1 && preg_match('/<img[^>]*bms-(?:clip|tune|notes)/', $page) !== 1,
        'A video and a sound named by their ids play, a PDF is a link, and none is an image (' . $answer($post) . ')');
    $markdown = array_column($post['json']['post']['embedded_media'] ?? [], 'markdown');
    bts_check_same($markdown, ['[Audio: My own words](/media/2026/03/bms-tune.mp3)', '[Video: About clip.mp4](/media/2026/03/bms-clip.mp4)', '[About notes.pdf](/media/2026/03/bms-notes.pdf)'], 'Their Markdown, with the words sent for one,');

    // A gallery.
    $post = $send(ALF_POSTS, $publish + ['content' => 'A gallery', 'media_display' => 'gallery', 'media_items' => [['media_id' => $own['media_id'], 'alt_text' => 'Words sent', 'caption' => 'Caption sent']],
        'media_uploads' => [['filename' => 'new.png', 'content_base64' => base64_encode($png(60, 40, 12)), 'alt_text' => 'Words of the new one', 'caption' => 'Its own caption']]]);
    $words = array_map(static fn(array $item): array => [$item['alt_text'], $item['caption']], $post['json']['post']['embedded_media'] ?? []);
    $page = $shows($post);
    bts_check_same($words, [['The library\'s words', 'Its caption'], ['Words of the new one', 'Its own caption']], 'The words the answer gives for a gallery\'s two pictures');
    bts_check(str_contains($page, 'alt="The library\'s words"') && str_contains($page, 'alt="Words of the new one"') && !str_contains($page, 'Words sent'), 'and the page shows the same');
});

bts_section('What the read API gives', static function () use ($site, $prefix, $pdo, $send, $get, $refused, $answer): void {
    $text = "First line.\n\n    kept as code\n\nLast line.";
    $post = $send(ALF_POSTS, ['content' => $text, 'status' => 'published', 'confirm_publish' => true, 'title' => 'Zebulon biopsy call', 'slug' => 'a-quiet-day']);
    $id = (int)($post['json']['post']['post_id'] ?? 0);
    $hash = $pdo->query("SELECT content_hash FROM `{$prefix}posts` WHERE id = {$id}")->fetchColumn();
    $one = $get(ALF_POSTS . '?id=' . $id . '&include_html=1');
    $listed = array_values(array_filter($get(ALF_POSTS . '?per_page=100')['json']['posts'] ?? [], static fn(array $item): bool => $item['id'] === $id))[0] ?? [];
    $read = $one['json']['post'] ?? [];
    bts_check(!str_contains((string)$one['body'], 'Zebulon') && !str_contains((string)json_encode($listed), 'Zebulon') && ($read['title'] ?? '') === 'First line. kept as code Last line' && ($listed['title'] ?? '') === $read['title'], 'The Internal title is in neither the post nor the list, and title is the page\'s own (' . bts_show($read['title'] ?? null) . ')');
    $cookies = [];
    bts_check(str_contains(bts_request($site, '/stream/a-quiet-day/', $cookies)['body'], '<title>' . ($read['title'] ?? 'none')), 'as the page\'s title begins');
    bts_check_same([$read['content']['markdown'] ?? null, $listed['content']['markdown'] ?? null], [$text, $text], 'The text read back, alone and in the list,');
    $key = hash_hkdf('sha256', (string)bms_config()['security_salt'], 32, 'bonumark-stream-api-content-hash-v1');
    bts_check(($read['content_hash'] ?? '') === hash_hmac('sha256', (string)$hash, $key), 'content_hash is made of the stored hash, as before');

    $modified = (string)($read['modified_at'] ?? '');
    $earlier = str_replace('+00:00', '', (new DateTimeImmutable($modified))->modify('-1 minute')->format(DATE_ATOM));
    foreach (['as the API writes it' => $modified, 'with %2B' => str_replace('+', '%2B', $modified), 'with Z' => str_replace('+00:00', 'Z', $modified), 'in another offset' => (new DateTimeImmutable($modified))->setTimezone(new DateTimeZone('+05:30'))->format(DATE_ATOM)] as $how => $value) {
        $answered = $get(ALF_POSTS . '?modified_after=' . $value);
        bts_check($answered['status'] === 200 && ($answered['json']['filters']['modified_after'] ?? '') === $modified, 'modified_after ' . $how . ', ' . $value . ', is that time (' . $answer($answered) . ')');
    }
    foreach (['2026-12-29%2001:30' => '2026-12-29T01:30:00+00:00', '2026-12-29' => '2026-12-29T00:00:00+00:00'] as $value => $meant) {
        bts_check_same($get(ALF_POSTS . '?modified_after=' . $value)['json']['filters']['modified_after'] ?? null, $meant, 'modified_after=' . $value);
    }
    $refused('modified_after with a word', $get(ALF_POSTS . '?modified_after=later'), 422, 'invalid_modified_after');
    $refused('modified_after as a list', $get(ALF_POSTS . '?modified_after[]=2026-12-29'), 422, 'invalid_modified_after');
});

bts_section('One key and two contents JSON can\'t write back', static function () use ($send, $refused, $answer, $count): void {
    $body = static fn(string $text): string => '{"content":"' . $text . '","status":"draft","lat":1e999}';
    $before = $count('posts');
    $first = $send(ALF_POSTS, $body('The first text'), '', ['Idempotency-Key: large']);
    $refused('Another text under the key of the first', $send(ALF_POSTS, $body('Quite another'), '', ['Idempotency-Key: large']), 409, 'idempotency_key_conflict');
    $again = $send(ALF_POSTS, $body('The first text'), '', ['Idempotency-Key: large']);
    bts_check($first['status'] === 201 && $again['status'] === 201 && $again['body'] === $first['body'] && $count('posts') === $before + 1, 'The first text again gets its answer again, and there is one post (' . $answer($again) . ')');
});

bts_section('Tokens made in Admin', static function () use ($site, $prefix, $pdo, $send, $count): void {
    $owner = bts_login($site);
    $page = bts_request($site, '/admin/remote-posting.php', $owner)['body'];
    $make = static function (string $name, string $expires) use ($site, &$owner, $page): string {
        $body = bts_request($site, '/admin/remote-posting.php', $owner, ['csrf_token' => bts_token($page), 'action' => 'create_token', 'token_name' => $name, 'scopes[]' => 'stream:draft', 'expires_date' => $expires, 'current_password' => BTS_OWNER_PASSWORD])['body'];
        return preg_match('/id="new_api_token"[^>]*>([^<]+)</', $body, $token) === 1 ? $token[1] : trim(html_entity_decode(strip_tags((string)(preg_match('~<div class="flash[^>]*>.*?</div>~s', $body, $flash) === 1 ? $flash[0] : 'nothing')), ENT_QUOTES));
    };
    $before = $count('api_tokens');
    $said = $make('Yesterday', gmdate('Y-m-d', time() - 86400));
    bts_check($count('api_tokens') === $before && str_contains($said, 'That expiration date has passed'), 'An expiration date before today is refused, and no token is made (' . $said . ')');
    $said = $make('No such day', '2030-02-31');
    bts_check($count('api_tokens') === $before && str_contains($said, 'YYYY-MM-DD'), 'So is a day the calendar does not have (' . $said . ')');
    $token = $make('Today', gmdate('Y-m-d'));
    bts_check($send(ALF_POSTS, ['content' => 'Until tonight'], $token)['status'] === 201, 'A token that expires today works');
    $token = $make(str_repeat('🚢', 120), '');
    bts_check(str_starts_with($token, 'bmsrt_') && $pdo->query("SELECT token_name FROM `{$prefix}api_tokens` ORDER BY id DESC LIMIT 1")->fetchColumn() === str_repeat('🚢', 120), 'A name of 120 signs is taken');
    bts_check(str_contains($make(str_repeat('🚢', 121), ''), '120 characters'), 'and one of 121 is not');
    preg_match('~value="stream:publish".*?</label>~s', $page, $scope);
    bts_check(str_contains((string)($scope[0] ?? ''), 'It needs Create remote drafts too'), 'Publish remotely says that it needs Create remote drafts too');
});

bts_section('While an upgrade puts its files in place', static function () use ($site, $root, $full): void {
    $marker = $root . '/_bonumark_stream/data/upgrade-recovery.json';
    file_put_contents($marker, json_encode(['status' => 'copy_in_progress', 'step' => 'placing', 'token' => str_repeat('a', 16)], JSON_PRETTY_PRINT));
    try {
        $cookies = [];
        foreach (['/api/v1/status', '/api/v1/status.php', '/api/v1/stream/posts?per_page=1', '/api/v1/media/', '/api/v1/media/import.php', '/index.php?__bonumark_route=api_status'] as $path) {
            $response = bts_request($site, $path, $cookies, null, ['headers' => ['Authorization: Bearer ' . $full]]);
            $json = json_decode($response['body'], true);
            bts_check($response['status'] === 503 && ($json['ok'] ?? null) === false && ($json['error']['code'] ?? '') === 'site_updating' && str_starts_with(bts_header($response, 'Content-Type'), 'application/json') && bts_header($response, 'Retry-After') === '30',
                $path . ' answers with JSON (HTTP ' . $response['status'] . ' ' . bts_header($response, 'Content-Type') . ')');
        }
        foreach (['/', '/stream/', '/search/?q=/api/v1/status'] as $path) {
            $response = bts_request($site, $path, $cookies);
            bts_check($response['status'] === 503 && str_contains($response['body'], '<h1>Back in a moment</h1>') && str_starts_with(bts_header($response, 'Content-Type'), 'text/html'), $path . ' answers with the page, as before');
        }
    } finally {
        unlink($marker);
    }
    bts_check(bts_request($site, '/api/v1/status', $cookies)['status'] === 200, 'Then the API answers as before');
});

bts_finish('API limits and fields test');
