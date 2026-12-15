<?php
/**
 * Remote API posts (Work 66A): a request creates a new post, and never
 * changes a post that exists.
 *
 * Bonumark keeps a post's front matter one value to a line, and ends a line
 * at every character \R matches in UTF-8 mode: CR, LF, vertical tab, form
 * feed, NEL (U+0085), and the line and paragraph separators (U+2028,
 * U+2029). Against a disposable site with the Remote API on, it checks:
 *
 * - Writing and reading a document agree: each of those characters, in each
 *   value the document writer quotes, comes back as a space in the same
 *   key, and no other key appears; a value holding a letter whose last
 *   byte is 0x85, such as "Å---", stays whole.
 * - Each of those characters, sent in each text field the API keeps in a
 *   post's front matter (title, slug, description, excerpt, seo_title,
 *   robots, and the content, which titles and descriptions are made from),
 *   followed by text shaped like other keys that name an existing post:
 *   each request creates one new post that holds the field's text with the
 *   character as a space and only the keys Bonumark writes, remote_api "1",
 *   the mark of a post the API created, among them. A draft
 *   token's requests leave the existing draft as it was, and a publishing
 *   token's leave the existing published post as it was, with no revision.
 * - A request that asks for the slug of an existing draft, or of an
 *   existing published post, gets the next free slug.
 * - A request whose slug another post takes after it was chosen, and
 *   before the request saves, gets the next free slug.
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
    'config' => [
        'site_name' => 'API New Posts Fixture', 'site_tagline' => 'API new posts',
        'remote_posting_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1',
        // No limit of the API's is reached: the test sends many requests in a minute.
        'remote_posting_rate_limit_per_minute' => '600',
    ],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$draftToken = (string)(bms_api_create_token('Drafts only', ['status:read', 'stream:draft'], null, $ownerId)['plain_token'] ?? '');
$publishToken = (string)(bms_api_create_token('Publishing', ['status:read', 'stream:draft', 'stream:publish'], null, $ownerId)['plain_token'] ?? '');
bts_expect(bts_site_answers($site) && strlen($draftToken) > 30 && strlen($publishToken) > 30, 'Isolated loopback server starts and both tokens exist');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$breaks = [
    'CR' => "\r", 'LF' => "\n", 'CR LF' => "\r\n", 'vertical tab' => "\x0B", 'form feed' => "\x0C",
    'NEL (U+0085)' => "\u{0085}", 'line separator (U+2028)' => "\u{2028}", 'paragraph separator (U+2029)' => "\u{2029}",
];

/** POST /api/v1/stream/posts with $token: status and decoded JSON. */
$create = static function (array $payload, string $token) use ($site): array {
    $cookies = [];
    $response = bts_request($site, '/api/v1/stream/posts.php', $cookies, null, [
        'method' => 'POST', 'body' => (string)json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
        'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
    ]);
    $json = json_decode($response['body'], true);
    return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
};
$describe = static fn(array $response): string => 'HTTP ' . $response['status'] . ' ' . substr(preg_replace('/\s+/', ' ', $response['body']) ?? '', 0, 200);
$post = static function (int $id) use ($pdo, $prefix): array {
    $statement = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE id = ?");
    $statement->execute([$id]);
    $row = $statement->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : [];
};
$count = static fn(string $table): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}{$table}`")->fetchColumn();
/** The parts of a post row a change would show in. */
$state = static fn(array $row): array => array_intersect_key($row, array_flip(['title', 'slug', 'status', 'description', 'content_body', 'content_front_matter', 'content_hash', 'updated_at', 'published_at', 'markdown_path']));
// The keys Bonumark writes in the front matter of a post the API creates,
// with remote_api, the mark of a post the API created.
$writtenKeys = ['title', 'slug', 'status', 'content_type', 'date', 'description', 'category', 'tags', 'featured_media', 'media_gallery', 'stream_created_at', 'scheduled_at', 'seo_title', 'robots', 'remote_api'];

bts_section('Writing and reading a document agree on where a line ends', static function () use ($breaks): void {
    // Every value the document writer quotes, in a document of its own.
    $fields = [
        'title' => 'Title', 'description' => 'Description', 'featured_media' => '/media/2026/01/one.jpg', 'stream_created_at' => '2026-01-02 03:04:05',
        'scheduled_at' => '2026-02-03 04:05:06', 'seo_title' => 'Search title', 'robots' => 'noindex,follow',
        'link_preview_url' => 'https://example.test/page', 'link_preview_title' => 'Preview title', 'link_preview_description' => 'Preview text',
        'link_preview_image' => 'https://example.test/image.jpg', 'link_preview_site_name' => 'Example', 'location_place_id' => '7',
        'location_name' => 'Cafe', 'location_category' => 'Coffee', 'location_area' => 'Downtown', 'location_locality' => 'Phoenix',
        'location_region' => 'Arizona', 'location_country' => 'United States', 'location_display_mode' => 'name',
    ];
    foreach ($breaks as $name => $break) {
        foreach (array_keys($fields) as $key) {
            $value = 'Before' . $break . 'slug: other' . $break . 'status: published' . $break . 'location_place_id: 9';
            $document = bms_build_markdown_document(['slug' => 'kept', 'status' => 'draft'] + array_replace($fields, [$key => $value]) + ['tags' => ['One' . $break . 'robots: noindex']], 'Body');
            $parsed = bms_parse_markdown_string($document);
            $expected = 'Before slug: other status: published location_place_id: 9';
            bts_check($parsed['slug'] === 'kept' && $parsed['status'] === 'draft' && ($parsed['front_matter'][$key] ?? null) === $expected
                && $parsed['tags'] === ['One robots: noindex'] && $parsed['body'] === "\nBody\n"
                && array_diff(array_keys($parsed['front_matter']), array_keys($fields), ['title', 'slug', 'status', 'content_type', 'date', 'category', 'tags']) === [],
                $name . ' in ' . $key . ' is a space in the same key, and adds no key');
        }
    }
    // The last byte of Å (C3 85), ą (C4 85) and 々 (E3 80 85) is the byte of NEL (0x85).
    foreach (['Å---' => 'Å---x', 'ą---' => 'Ką---x', '々---' => '々---x'] as $label => $title) {
        $parsed = bms_parse_markdown_string(bms_build_markdown_document(['title' => $title, 'slug' => 'kept', 'status' => 'draft', 'description' => 'Kept'], 'Body'));
        bts_check($parsed['title'] === $title && $parsed['slug'] === 'kept' && $parsed['description'] === 'Kept' && $parsed['body'] === "\nBody\n",
            'A title holding ' . $label . ' stays whole, and the front matter ends where it was written to (' . bts_show($parsed['title']) . ', ' . bts_show($parsed['slug']) . ')');
    }
});

// The posts the requests below name: a draft and a published post.
$existingDraft = $create(['content' => 'The existing draft keeps its text.', 'slug' => 'existing-draft', 'status' => 'draft'], $publishToken);
$existingPost = $create(['content' => 'The existing published post keeps its text.', 'slug' => 'existing-post', 'status' => 'published', 'confirm_publish' => true], $publishToken);
$draftId = (int)($existingDraft['json']['post']['post_id'] ?? 0);
$postId = (int)($existingPost['json']['post']['post_id'] ?? 0);
bts_expect($existingDraft['status'] === 201 && $existingPost['status'] === 201 && $draftId > 0 && $postId > 0
    && ($post($draftId)['slug'] ?? '') === 'existing-draft' && ($post($postId)['slug'] ?? '') === 'existing-post' && ($post($postId)['status'] ?? '') === 'published',
    'A draft existing-draft and a published post existing-post exist (' . $describe($existingDraft) . '; ' . $describe($existingPost) . ')');
$draftBefore = $state($post($draftId));
$postBefore = $state($post($postId));
$revisionsBefore = $count('revisions');

/**
 * Send $value in $field with $token, asking for $status, and check that the
 * request made one new post that holds $value with each break as a space.
 */
$sendShaped = static function (string $label, string $field, string $value, string $token, string $status) use ($create, $describe, $post, $count, $writtenKeys): void {
    $before = $count('posts');
    $payload = ['content' => 'Text of a new post.', 'status' => $status] + ($status === 'published' ? ['confirm_publish' => true] : []);
    $payload[$field] = $field === 'content' ? $value . ' and more text' : $value;
    $response = $create($payload, $token);
    $newId = (int)($response['json']['post']['post_id'] ?? 0);
    $row = $newId > 0 ? $post($newId) : [];
    $front = json_decode((string)($row['content_front_matter'] ?? ''), true);
    $front = is_array($front) ? $front : [];
    $flat = trim(str_replace(["\r\n", "\r", "\n", "\x0B", "\x0C", "\u{0085}", "\u{2028}", "\u{2029}"], ' ', $value));
    $stored = match ($field) {
        'title' => [(string)($row['title'] ?? '')],
        'description', 'excerpt' => [(string)($row['description'] ?? '')],
        'seo_title', 'robots' => [(string)($front[$field] ?? '')],
        'slug' => [(string)($row['slug'] ?? '')],
        // The title, search title and description are made from the text.
        'content' => [(string)($row['title'] ?? ''), (string)($front['seo_title'] ?? ''), (string)($row['description'] ?? '')],
    };
    $holds = match ($field) {
        // Each request asks for the same slug: later ones get the next free one.
        'slug' => preg_match('/^' . preg_quote(bms_slugify($flat), '/') . '(?:-\d+)?$/D', $stored[0]) === 1,
        'content' => array_filter($stored, static fn(string $text): bool => preg_match('/[\r\n\x0B\x0C\x{0085}\x{2028}\x{2029}]/u', $text) === 1 || !str_contains($text, 'Before')) === [],
        default => $stored[0] === $flat,
    };
    // The stored front matter lists every key Bonumark knows; only those it wrote hold a value.
    $held = array_keys(array_filter($front, static fn(mixed $value): bool => $value !== '' && $value !== [] && $value !== null));
    bts_check($response['status'] === 201 && $newId > 0 && $count('posts') === $before + 1 && ($row['status'] ?? '') === $status
        && array_diff($held, $writtenKeys) === [] && ($front['remote_api'] ?? null) === '1' && $holds,
        $label . ': one new ' . $status . ' post, holding the text with a space, only the keys Bonumark writes, and remote_api "1" (' . $describe($response) . '; ' . bts_show($stored) . ')');
};

bts_section('Line ends in every API text field create a new post and change no other', static function () use ($breaks, $sendShaped, $draftToken, $publishToken): void {
    // Each value fits the shortest field, robots, with its 80 characters.
    foreach ($breaks as $name => $break) {
        foreach (['title', 'slug', 'description', 'excerpt', 'seo_title', 'robots', 'content'] as $field) {
            $draftValue = 'Before' . $break . 'slug: existing-draft' . $break . 'status: draft' . $break . 'remote_api: 0';
            $sendShaped('Drafts only token, ' . $name . ' in ' . $field, $field, $draftValue, $draftToken, 'draft');
            $postValue = 'Before' . $break . 'slug: existing-post' . $break . 'status: published' . $break . 'location_place_id: 9';
            $sendShaped('Publishing token, ' . $name . ' in ' . $field, $field, $postValue, $publishToken, 'published');
        }
    }
});

bts_check($state($post($draftId)) === $draftBefore, 'The existing draft is unchanged after every drafts-only request');
bts_check($state($post($postId)) === $postBefore, 'The existing published post is unchanged after every publishing request');
bts_check($count('revisions') === $revisionsBefore, 'No revision was recorded: no request changed a post');

bts_section('A slug that is taken gives the next free slug', static function () use ($create, $describe, $post, $state, $draftId, $postId, $draftToken, $publishToken): void {
    $draftBefore = $state($post($draftId));
    $postBefore = $state($post($postId));
    $draft = $create(['content' => 'A new draft that asks for a taken slug.', 'slug' => 'existing-draft', 'status' => 'draft'], $draftToken);
    $draftRow = $post((int)($draft['json']['post']['post_id'] ?? 0));
    bts_check($draft['status'] === 201 && ($draftRow['slug'] ?? '') === 'existing-draft-2' && (int)($draftRow['id'] ?? 0) !== $draftId && $state($post($draftId)) === $draftBefore,
        'A drafts-only token that asks for existing-draft gets a new draft, existing-draft-2, and the draft is unchanged (' . $describe($draft) . ')');
    $published = $create(['content' => 'A new post that asks for a taken slug.', 'slug' => 'existing-post', 'status' => 'published', 'confirm_publish' => true], $publishToken);
    $publishedRow = $post((int)($published['json']['post']['post_id'] ?? 0));
    bts_check($published['status'] === 201 && ($publishedRow['slug'] ?? '') === 'existing-post-2' && ($publishedRow['status'] ?? '') === 'published'
        && (int)($publishedRow['id'] ?? 0) !== $postId && $state($post($postId)) === $postBefore,
        'A publishing token that asks for existing-post gets a new published post, existing-post-2, and the post is unchanged (' . $describe($published) . ')');
});

bts_section('A slug taken while the request saves gives the next free slug', static function () use ($site, $prefix, $create, $describe, $post, $publishToken): void {
    // The test's own transaction holds a published post with the slug the
    // request asks for, uncommitted: the request does not see it when it
    // chooses the slug, and its insert waits for the row's key. Once the
    // insert waits, the test commits the post, and the slug is taken.
    $connection = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->beginTransaction();
    $connection->prepare("INSERT INTO `{$prefix}posts` (title, slug, status, post_type, content_body, content_front_matter, created_at, updated_at, published_at) VALUES ('Taken meanwhile', 'taken-meanwhile', 'published', 'stream', 'Saved by another request.', '{}', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute();
    $takenId = (int)$connection->lastInsertId();
    $address = bts_site($site)['address'];
    $body = (string)json_encode(['content' => 'Saved while the slug is taken.', 'slug' => 'taken-meanwhile', 'status' => 'published', 'confirm_publish' => true]);
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $errorMessage, 5.0);
    bts_expect($socket !== false, 'The request is sent');
    stream_set_timeout($socket, 60);
    fwrite($socket, 'POST ' . bts_site($site)['path'] . "/api/v1/stream/posts.php HTTP/1.0\r\nHost: {$address}\r\nAuthorization: Bearer {$publishToken}\r\nContent-Type: application/json\r\nContent-Length: " . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    $deadline = microtime(true) + 20;
    $waiting = false;
    while (!$waiting && microtime(true) < $deadline) {
        foreach ($connection->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $process) {
            if (preg_match('/^INSERT INTO `?' . preg_quote($prefix, '/') . 'posts/i', (string)($process['Info'] ?? '')) === 1) {
                $waiting = true;
            }
        }
        usleep(25000);
    }
    $connection->commit();
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $answer] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    $json = json_decode($answer, true);
    $response = ['status' => (int)($status[1] ?? 0), 'json' => is_array($json) ? $json : [], 'body' => $answer];
    $row = $post((int)($response['json']['post']['post_id'] ?? 0));
    bts_check($waiting, 'The request\'s insert waited for the post the test held');
    bts_check($response['status'] === 201 && ($row['slug'] ?? '') === 'taken-meanwhile-2' && (int)($row['id'] ?? 0) !== $takenId
        && ($post($takenId)['title'] ?? '') === 'Taken meanwhile',
        'The request gets a new post with the next free slug, taken-meanwhile-2, and the other post is unchanged (' . $describe($response) . ')');
});

bts_finish('API new posts test');
