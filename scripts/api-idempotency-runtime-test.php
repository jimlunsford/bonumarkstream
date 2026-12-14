<?php
/**
 * Remote API idempotency (Work 64B): a retried request creates one post.
 *
 * POST /api/v1/stream/posts is the one endpoint that takes an idempotency
 * key (the Idempotency-Key header, or idempotency_key or client_request_id
 * in the body); the test checks that no other code reads or records one.
 * Against a disposable site it checks:
 *
 * - while a request with a key is still creating its post, a retry with
 *   the same key and content gets 409 idempotency_key_processing, and one
 *   with other content 409 idempotency_key_conflict, and neither changes
 *   the first request's record: once the first request finishes there is
 *   one post and one stored answer, and a retry gets that answer again;
 * - a request that records its key just after another one did, between
 *   its look and its own record, gets 409 and leaves the other's record;
 * - requests sent at the same moment with one key create one post;
 * - a request that fails before its post may have been saved releases its
 *   own record, so the same request can be sent again;
 * - a request that fails after its post was saved keeps its record with
 *   its own answer, so a retry with the key gets that answer again and
 *   creates no second post (Work 66E).
 *
 * The first request is held while it creates its post: the test's own
 * database transaction holds an uncommitted post with the slug the request
 * asks for, so the request's insert waits until the test rolls it back.
 * The same is done with an uncommitted idempotency record for the second.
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
    'config' => ['site_name' => 'API Idempotency Fixture', 'site_tagline' => 'API idempotency', 'remote_posting_enabled' => '1'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
$address = bts_site($site)['address'];
$path = bts_site($site)['path'] . '/api/v1/stream/posts.php';

require $root . '/_bonumark_stream/app/api.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];
$created = bms_api_create_token('Idempotency probe', ['status:read', 'stream:draft'], null, $ownerId);
$token = (string)($created['plain_token'] ?? '');
$tokenId = (int)($created['token']['id'] ?? $created['id'] ?? 0);
if ($tokenId < 1) {
    $tokenId = (int)$pdo->query("SELECT MAX(id) FROM `{$prefix}api_tokens`")->fetchColumn();
}
// No limit of the API's is reached: the test sends many requests in a minute.
$pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES ('remote_posting_rate_limit_per_minute', '600', UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute();

bts_expect(bts_site_answers($site) && strlen($token) > 30 && $tokenId > 0, 'Isolated loopback server starts and a draft token exists');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

/** A database connection of the test's own, for a transaction the site's requests wait for. */
$connect = static function (): PDO {
    $connection = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $connection->exec("SET time_zone = '+00:00'");
    return $connection;
};

/** Send a post request and return its socket without reading the answer. */
$send = static function (array $payload, string $key) use ($address, $path, $token) {
    $body = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
    $socket = stream_socket_client('tcp://' . $address, $errorNumber, $errorMessage, 5.0);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the site: ' . $errorMessage);
    }
    stream_set_timeout($socket, 30);
    fwrite($socket, "POST {$path} HTTP/1.0\r\nHost: {$address}\r\nAuthorization: Bearer {$token}\r\nContent-Type: application/json\r\n"
        . ($key !== '' ? "Idempotency-Key: {$key}\r\n" : '') . 'Content-Length: ' . strlen($body) . "\r\nConnection: close\r\n\r\n" . $body);
    return $socket;
};
/** Read the answer of a request $send() sent: status, JSON body and the body as sent. */
$read = static function ($socket): array {
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    return ['status' => (int)($status[1] ?? 0), 'json' => json_decode($body, true), 'body' => $body];
};
$request = static fn(array $payload, string $key): array => $read($send($payload, $key));
$code = static fn(array $response): string => (string)($response['json']['error']['code'] ?? '');
$describe = static fn(array $response): string => 'HTTP ' . $response['status'] . ($code($response) !== '' ? ' ' . $code($response) : '');

$records = static function (string $key) use ($pdo, $prefix, $tokenId): array {
    $statement = $pdo->prepare("SELECT id, request_hash, response_status, response_json FROM `{$prefix}api_idempotency_keys` WHERE token_id = ? AND idempotency_key = ?");
    $statement->execute([$tokenId, $key]);
    return $statement->fetchAll(PDO::FETCH_ASSOC) ?: [];
};
$postsTitled = static function (string $title) use ($pdo, $prefix): int {
    $statement = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}posts` WHERE title = ?");
    $statement->execute([$title]);
    return (int)$statement->fetchColumn();
};
/** Whether one of the site's database connections is running a statement that matches $pattern. */
$running = static function (string $pattern) use ($pdo): bool {
    foreach ($pdo->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        if (preg_match($pattern, (string)($row['Info'] ?? '')) === 1) {
            return true;
        }
    }
    return false;
};
/** Wait until $condition holds, at most $seconds. */
$until = static function (callable $condition, float $seconds = 10.0): bool {
    $deadline = microtime(true) + $seconds;
    while (!$condition()) {
        if (microtime(true) > $deadline) {
            return false;
        }
        usleep(25000);
    }
    return true;
};

bts_section('Only the post endpoint takes an idempotency key', static function () use ($root): void {
    // Each call of an idempotency helper, and each string naming the table, by file and function,
    // in the application's own PHP files.
    $helpers = ['bms_api_idempotency_key_from_payload', 'bms_api_idempotency_begin', 'bms_api_idempotency_store', 'bms_api_idempotency_release'];
    $callers = [];
    $tableNamed = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = substr((string)$file, strlen($root) + 1);
        if (!str_ends_with($relative, '.php') || preg_match('#^(scripts|media|sessions)/#', $relative) === 1) {
            continue;
        }
        $tokens = token_get_all((string)file_get_contents((string)$file));
        $function = '';
        foreach ($tokens as $index => $token) {
            if (!is_array($token)) {
                continue;
            }
            if ($token[0] === T_FUNCTION) {
                for ($next = $index + 1; isset($tokens[$next]); $next++) {
                    if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                        $function = $tokens[$next][1];
                        break;
                    }
                    if ($tokens[$next] === '(') {
                        break;
                    }
                }
            } elseif ($token[0] === T_STRING && in_array($token[1], $helpers, true) && ($tokens[$index + 1] ?? '') === '('
                && !(is_array($tokens[$index - 2] ?? null) && $tokens[$index - 2][0] === T_FUNCTION)) {
                $callers[$token[1]][] = $relative . ': ' . $function;
            } elseif (in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) && str_contains($token[1], 'api_idempotency_keys')) {
                $tableNamed[] = $relative . ($relative === '_bonumark_stream/app/api.php' ? ': ' . $function : '');
            }
        }
    }
    foreach ($helpers as $helper) {
        $found = array_values(array_unique($callers[$helper] ?? []));
        bts_check($found === ['_bonumark_stream/app/api.php: bms_api_handle_stream_posts_endpoint'], $helper . '() is called only by the post endpoint (' . implode('; ', $found) . ')');
    }
    $tableNamed = array_values(array_unique($tableNamed));
    sort($tableNamed);
    bts_check($tableNamed === ['_bonumark_stream/app/api.php: bms_api_idempotency_begin', '_bonumark_stream/app/api.php: bms_api_idempotency_release', '_bonumark_stream/app/api.php: bms_api_idempotency_store', '_bonumark_stream/app/export-builder.php', '_bonumark_stream/migrations/0003_remote_publish_controls.php'],
        'Besides its migration and the export\'s list of tables, only the idempotency helpers name the table (' . implode('; ', $tableNamed) . ')');
});

bts_section('Retries while the first request creates its post', static function () use ($connect, $send, $read, $request, $code, $describe, $records, $postsTitled, $until, $running, $prefix, $ownerId): void {
    $payload = ['title' => 'Overlap probe', 'slug' => 'overlap-probe', 'content' => 'One post, however often it is sent.'];
    $key = 'overlap-' . bin2hex(random_bytes(4));
    $blocker = $connect();
    $blocker->beginTransaction();
    // The insert of the first request waits for this uncommitted post with the slug it asks for.
    $blocker->prepare("INSERT INTO `{$prefix}posts` (author_id, title, slug, status, post_type, created_at, updated_at) VALUES (?, 'Blocker', 'overlap-probe', 'draft', 'stream', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$ownerId]);
    $first = $send($payload, $key);
    $held = $until(static fn(): bool => count($records($key)) === 1 && $running('/INSERT\s+INTO\s+`?' . preg_quote($prefix, '/') . 'posts`?/i'), 10.0);
    bts_check($held, 'The first request recorded its key as processing and waits to insert its post');
    $record = $records($key)[0] ?? [];
    bts_check(($record['response_json'] ?? null) === '' && (int)($record['response_status'] ?? -1) === 0, 'The record says processing');

    $retry = $request($payload, $key);
    bts_check($retry['status'] === 409 && $code($retry) === 'idempotency_key_processing', 'A retry while it waits gets 409 idempotency_key_processing (' . $describe($retry) . ')');
    bts_check($records($key) === [$record], 'The retry left the first request\'s record as it was');
    $again = $request($payload, $key);
    bts_check($again['status'] === 409 && $code($again) === 'idempotency_key_processing', 'A second retry gets 409 idempotency_key_processing too (' . $describe($again) . ')');
    bts_check($records($key) === [$record], 'The second retry left the record as it was');
    $other = $request(['title' => 'Overlap probe', 'slug' => 'overlap-probe', 'content' => 'Other content.'], $key);
    bts_check($other['status'] === 409 && $code($other) === 'idempotency_key_conflict', 'Other content with the key gets 409 idempotency_key_conflict (' . $describe($other) . ')');
    bts_check($records($key) === [$record], 'The conflicting request left the record as it was');

    $blocker->rollBack();
    $answer = $read($first);
    bts_check($answer['status'] === 201 && !empty($answer['json']['ok']) && (string)($answer['json']['post']['slug'] ?? '') === 'overlap-probe', 'The first request creates its post (' . $describe($answer) . ')');
    bts_check($postsTitled('Overlap probe') === 1, 'One post exists');
    $stored = $records($key);
    bts_check(count($stored) === 1 && (int)$stored[0]['response_status'] === 201 && json_decode((string)$stored[0]['response_json'], true) === $answer['json'], 'One answer is stored, the first request\'s');

    $replay = $request($payload, $key);
    bts_check($replay['status'] === 201 && $replay['json'] === $answer['json'], 'A retry after it finished gets the stored answer (' . $describe($replay) . ')');
    bts_check($postsTitled('Overlap probe') === 1, 'Still one post');
    $mismatch = $request(['title' => 'Overlap probe', 'slug' => 'overlap-probe', 'content' => 'Other content.'], $key);
    bts_check($mismatch['status'] === 409 && $code($mismatch) === 'idempotency_key_conflict', 'Other content with the finished key gets 409 idempotency_key_conflict (' . $describe($mismatch) . ')');
    bts_check(count($records($key)) === 1 && $records($key)[0]['response_json'] === $stored[0]['response_json'], 'The stored answer is unchanged');
});

bts_section('A request that records its key just after another', static function () use ($connect, $send, $read, $request, $code, $describe, $records, $postsTitled, $until, $running, $prefix, $tokenId): void {
    $payload = ['title' => 'Race probe', 'content' => 'Recorded by another request first.'];
    // The request hash the site makes for this content: from a request with another key.
    $probeKey = 'race-hash-' . bin2hex(random_bytes(4));
    $probe = $request($payload, $probeKey);
    $hash = (string)($records($probeKey)[0]['request_hash'] ?? '');
    bts_check($probe['status'] === 201 && strlen($hash) === 64, 'The request hash of the content is known (' . $describe($probe) . ')');

    $key = 'race-' . bin2hex(random_bytes(4));
    $other = $connect();
    $other->beginTransaction();
    // Another request's record of the key, not yet committed: the site's look does not see it,
    // and its own record waits for it.
    $other->prepare("INSERT INTO `{$prefix}api_idempotency_keys` (token_id, idempotency_key, request_hash, response_status, response_json, created_at, last_used_at, expires_at) VALUES (?, ?, ?, 0, '', UTC_TIMESTAMP(), UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 24 HOUR))")->execute([$tokenId, $key, $hash]);
    $socket = $send($payload, $key);
    $waits = $until(static fn(): bool => $running('/INSERT\s+(IGNORE\s+)?INTO\s+`?' . preg_quote($prefix, '/') . 'api_idempotency_keys`?/i'), 10.0);
    bts_check($waits, 'The request looked, found no record, and waits to record the key');
    $other->commit();
    $answer = $read($socket);
    bts_check($answer['status'] === 409 && $code($answer) === 'idempotency_key_processing', 'It gets 409 idempotency_key_processing (' . $describe($answer) . ')');
    $record = $records($key);
    bts_check(count($record) === 1 && $record[0]['request_hash'] === $hash && $record[0]['response_json'] === '', 'The other request\'s record is left as it was');
    bts_check($postsTitled('Race probe') === 1, 'It created no post');
});

bts_section('Requests sent at the same moment with one key', static function () use ($send, $read, $records, $postsTitled, $code): void {
    for ($round = 1; $round <= 5; $round++) {
        $title = 'Simultaneous probe ' . $round;
        $key = 'together-' . $round . '-' . bin2hex(random_bytes(4));
        $payload = ['title' => $title, 'content' => 'Sent four times at once, round ' . $round . '.'];
        $sockets = [];
        for ($copy = 0; $copy < 4; $copy++) {
            $sockets[] = $send($payload, $key);
        }
        $answers = array_map($read, $sockets);
        $created = array_values(array_filter($answers, static fn(array $answer): bool => $answer['status'] === 201));
        $waiting = array_filter($answers, static fn(array $answer): bool => $answer['status'] === 409 && $code($answer) === 'idempotency_key_processing');
        $same = $created !== [] && count(array_filter($created, static fn(array $answer): bool => $answer['json'] === $created[0]['json'])) === count($created);
        bts_check(count($created) + count($waiting) === 4 && $same, 'Round ' . $round . ': each request gets the one answer or 409 idempotency_key_processing (' . implode(', ', array_map(static fn(array $answer): string => (string)$answer['status'], $answers)) . ')');
        $stored = $records($key);
        bts_check($postsTitled($title) === 1 && count($stored) === 1 && (int)$stored[0]['response_status'] === 201, 'Round ' . $round . ': one post and one stored answer');
    }
});

bts_section('A request that fails releases its own record', static function () use ($request, $records, $code, $describe): void {
    $key = 'fails-' . bin2hex(random_bytes(4));
    $empty = ['title' => 'Empty probe', 'content' => ''];
    $first = $request($empty, $key);
    bts_check($first['status'] === 422 && $code($first) === 'content_required', 'A request without content is refused (' . $describe($first) . ')');
    bts_check($records($key) === [], 'It released its record');
    $second = $request($empty, $key);
    bts_check($second['status'] === 422 && $code($second) === 'content_required', 'The same request again gets the same answer, not 409 (' . $describe($second) . ')');
    $fixed = $request(['title' => 'Empty probe', 'content' => 'Now with content.'], $key);
    bts_check($fixed['status'] === 201, 'The key then serves a request that succeeds (' . $describe($fixed) . ')');
});

bts_section('A request that fails after its post was saved keeps its record', static function () use ($pdo, $prefix, $request, $records, $postsTitled, $code, $describe): void {
    $key = 'saved-' . bin2hex(random_bytes(4));
    $payload = ['title' => 'Saved probe', 'content' => 'Saved, then the request failed.'];
    // Without its post_terms table the site saves the post, then fails to link it to its category.
    $pdo->exec("RENAME TABLE `{$prefix}post_terms` TO `{$prefix}post_terms_away`");
    try {
        $first = $request($payload, $key);
    } finally {
        $pdo->exec("RENAME TABLE `{$prefix}post_terms_away` TO `{$prefix}post_terms`");
    }
    bts_check($first['status'] === 500 && $code($first) === 'server_error', 'The request fails after saving its post (' . $describe($first) . ')');
    bts_check($postsTitled('Saved probe') === 1, 'Its post was saved');
    $stored = $records($key);
    bts_check(count($stored) === 1 && (int)$stored[0]['response_status'] === 500 && json_decode((string)$stored[0]['response_json'], true) === $first['json'], 'It kept its record, with its own answer');

    $retry = $request($payload, $key);
    bts_check($retry['status'] === 500 && $retry['json'] === $first['json'], 'A retry with the key gets the stored answer (' . $describe($retry) . ')');
    bts_check($postsTitled('Saved probe') === 1, 'The retry created no second post');
    $other = $request(['title' => 'Saved probe', 'content' => 'Other content.'], $key);
    bts_check($other['status'] === 409 && $code($other) === 'idempotency_key_conflict', 'Other content with the key gets 409 idempotency_key_conflict (' . $describe($other) . ')');
    bts_check($records($key) === $stored, 'The stored answer is unchanged');
    $fresh = $request($payload, 'saved-new-' . bin2hex(random_bytes(4)));
    bts_check($fresh['status'] === 201 && $postsTitled('Saved probe') === 2, 'The same request with a new key creates a post (' . $describe($fresh) . ')');
});

bts_finish('API idempotency test');
