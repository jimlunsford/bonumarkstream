<?php
/**
 * Scheduled-post federation regression test.
 *
 * A due scheduled Stream Post can be published by server cron
 * (scripts/run-scheduled-tasks.php), by web cron (/api/v1/cron), or by the
 * public-traffic fallback on a front-end request. Those entry points load
 * only the scheduler, so the ActivityPub handler must load what it needs to
 * serialize the post. This test publishes one due post through each entry
 * point with ActivityPub enabled and local fixture followers, and checks that
 * each records exactly one Create, queued once to each accepted inbox, with
 * the post's photo in its content and attachments.
 *
 * On those paths an earlier step of the publication happens to load the
 * Markdown renderer too, so they alone cannot show that the handler loads
 * what it needs. The last part does (Work 62C): in a process that has loaded
 * only what the cron entry points load when they start, scheduler.php, it
 * publishes a due post and dispatches its publication transition as the
 * scheduler does, and the Create must carry the post rendered.
 *
 * Nothing leaves the machine. Delivery is suspended, the documented state in
 * which publications are recorded and queued but no worker claims them.
 *
 * BMS_SCHEDULED_FEDERATION_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit; never an
 * installed site.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_SCHEDULED_FEDERATION_TEST_SOURCE') ?: dirname(__DIR__);
$cliOutput = '';

function schedfed_setting(string $key, string $value): void
{
    global $pdo, $prefix;
    $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
}

/** Write a scheduled Stream Post whose time has just passed. */
function schedfed_due_post(string $slug, string $mediaPath, int $ownerId): int
{
    global $pdo, $prefix;
    $body = 'A scheduled post published by ' . $slug . ".\n\n![A harbor at dusk](/" . $mediaPath . ')';
    $front = json_encode(['featured_media' => $mediaPath, 'media_gallery' => [$mediaPath]], JSON_UNESCAPED_SLASHES);
    $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'scheduled', 'stream', '', ?, ?, 'Stream', 'stream', ?, UTC_DATE(), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE), ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)")
        ->execute([$ownerId, ucfirst(str_replace('-', ' ', $slug)), $slug, $body, $front, 'content/scheduled/' . $slug . '.md', hash('sha256', $body)]);
    $postId = (int)$pdo->lastInsertId();
    // The public-traffic fallback runs at most every 30 seconds.
    schedfed_setting('scheduled_tasks_last_run_at', '0');
    return $postId;
}

/** Check that the post was published and federated exactly once. */
function schedfed_check(string $label, int $postId, string $mediaPath, array $accepted): void
{
    global $pdo, $prefix, $base;
    $status = (string)$pdo->query('SELECT status FROM `' . $prefix . 'posts` WHERE id = ' . $postId)->fetchColumn();
    bts_check($status === 'published', "{$label}: the due scheduled post is published");
    $events = $pdo->query('SELECT id, event_type, payload_json FROM `' . $prefix . "activitypub_publication_events` WHERE status <> 'observed' AND post_id = " . $postId)->fetchAll(PDO::FETCH_ASSOC);
    $payload = json_decode((string)($events[0]['payload_json'] ?? ''), true);
    bts_check(count($events) === 1 && (string)$events[0]['event_type'] === 'published' && (string)($payload['type'] ?? '') === 'Create', "{$label}: exactly one Create is recorded (" . count($events) . ' found)');
    $mediaUrl = $base . '/' . $mediaPath;
    $content = (string)($payload['object']['content'] ?? '');
    $attachment = is_array($payload['object']['attachment'][0] ?? null) ? $payload['object']['attachment'][0] : [];
    bts_check(str_contains($content, '<img') && str_contains($content, 'src="' . $mediaUrl . '"') && (string)($attachment['url'] ?? '') === $mediaUrl && (string)($attachment['mediaType'] ?? '') === 'image/png' && (int)($attachment['width'] ?? 0) > 0, "{$label}: the Create carries the post's photo in its content and attachments");
    $inboxes = [];
    if ($events !== []) {
        $inboxes = $pdo->query('SELECT inbox_url FROM `' . $prefix . "activitypub_deliveries` WHERE delivery_type = 'publication' AND event_id = " . (int)$events[0]['id'] . ' ORDER BY inbox_url')->fetchAll(PDO::FETCH_COLUMN);
    }
    bts_check($inboxes === $accepted, "{$label}: the Create is queued once to each accepted inbox and never to the pending follower");
}

try {
    $site = bts_site_start([
        'source' => $source,
        'config' => [
            'site_name' => 'Scheduled Federation Fixture', 'scheduled_tasks_public_traffic_enabled' => '1',
            // Delivery suspended: publications are recorded and queued, and no
            // worker claims them, so nothing is sent anywhere.
            'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '1',
            'analytics_enabled' => '0',
        ],
    ]);
    $base = bts_site($site)['base'];
    $prefix = bts_site($site)['prefix'];
    $root = bts_site($site)['root'];
    $installed = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        $ownerId = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        // Local fixture followers only. No remote host is ever contacted.
        $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, ?, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $follower = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, ?, ?, 0, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        foreach ([
            ['https://alpha.fixture.test/users/ann', 'ann', 'https://alpha.fixture.test/users/ann/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
            ['https://alpha.fixture.test/users/ben', 'ben', 'https://alpha.fixture.test/users/ben/inbox', 'https://alpha.fixture.test/inbox', 'accepted'],
            ['https://charlie.fixture.test/users/cy', 'cy', 'https://charlie.fixture.test/users/cy/inbox', null, 'accepted'],
            ['https://delta.fixture.test/users/dee', 'dee', 'https://delta.fixture.test/users/dee/inbox', null, 'pending'],
        ] as [$uri, $name, $inbox, $shared, $state]) {
            $actor->execute([$uri, $name, ucfirst($name), $inbox, $shared, $uri . '#main-key', $uri]);
            $follower->execute([(int)$pdo->lastInsertId(), $uri, $uri . '#follow', $state]);
        }
        // One photo in the Media Library for the scheduled posts to use.
        $image = imagecreatetruecolor(160, 120);
        imagefilledrectangle($image, 0, 0, 160, 120, imagecolorallocate($image, 20, 70, 120));
        imagefilledellipse($image, 80, 60, 70, 50, imagecolorallocate($image, 240, 190, 70));
        $file = (string)$arguments['photo'];
        imagepng($image, $file);
        unset($image);
        $media = bms_media_upload(['name' => 'harbor-at-dusk.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)], 'A harbor at dusk', '', ['uploaded_by' => $ownerId, 'generate_derivatives' => false]);
        @unlink($file);
        bts_out(['owner_id' => $ownerId, 'media_path' => (string)($media['public_path'] ?? '')]);
        PHP, ['photo' => bts_temp_file('schedfed-photo', '.png')]);
    if (!is_array($installed) || (string)($installed['media_path'] ?? '') === '') {
        throw new RuntimeException('The fixture install failed: ' . json_encode($installed));
    }
    $ownerId = (int)$installed['owner_id'];
    $mediaPath = (string)$installed['media_path'];
    $pdo = bts_pdo();
    $cronKey = bin2hex(random_bytes(32));
    schedfed_setting('scheduled_tasks_web_cron_key_hash', password_hash($cronKey, PASSWORD_DEFAULT));
    schedfed_setting('scheduled_tasks_web_cron_enabled', '1');
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\nSource: {$source}\n");
    $accepted = ['https://alpha.fixture.test/inbox', 'https://charlie.fixture.test/users/cy/inbox'];

    fwrite(STDOUT, "\n== Server cron\n");
    $postId = schedfed_due_post('server-cron', $mediaPath, $ownerId);
    $run = [];
    $code = 0;
    exec('cd ' . escapeshellarg($root) . ' && ' . escapeshellarg(PHP_BINARY) . ' -d log_errors=1 -d error_log=' . escapeshellarg($root . '/cron.log') . ' scripts/run-scheduled-tasks.php 2>&1', $run, $code);
    $cliOutput .= implode("\n", $run) . "\n" . (string)@file_get_contents($root . '/cron.log');
    $result = json_decode((string)end($run), true);
    bts_check($code === 0 && (int)($result['scheduled_posts_published'] ?? 0) === 1, 'Server cron: scripts/run-scheduled-tasks.php reports one published post');
    schedfed_check('Server cron', $postId, $mediaPath, $accepted);

    fwrite(STDOUT, "\n== Web cron\n");
    $postId = schedfed_due_post('web-cron', $mediaPath, $ownerId);
    // /api/v1/cron is routed to the front controller's web_cron route.
    $cookies = [];
    $response = bts_request($site, '/index.php?__bonumark_route=web_cron', $cookies, null, ['headers' => ['X-Bonumark-Cron-Key: ' . $cronKey]]);
    $result = json_decode($response['body'], true);
    bts_check($response['status'] === 200 && (int)($result['scheduled_posts_published'] ?? 0) === 1, 'Web cron: the cron URL reports one published post (HTTP ' . $response['status'] . ')');
    schedfed_check('Web cron', $postId, $mediaPath, $accepted);

    fwrite(STDOUT, "\n== Public request\n");
    $postId = schedfed_due_post('public-request', $mediaPath, $ownerId);
    $cookies = [];
    $response = bts_request($site, '/', $cookies);
    bts_check($response['status'] === 200, 'Public request: a logged-out visit to Home answers 200');
    schedfed_check('Public request', $postId, $mediaPath, $accepted);

    fwrite(STDOUT, "\n== Only what the cron entry points load\n");
    $postId = schedfed_due_post('scheduler-only', $mediaPath, $ownerId);
    $only = (array)bts_run($site, <<<'PHP'
        // What scripts/run-scheduled-tasks.php and the cron route load when they start.
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        $renderer = realpath(__DIR__ . '/_bonumark_stream/app/markdown.php');
        $loaded = in_array($renderer, array_map('realpath', get_included_files()), true);
        // Publish the due post and dispatch its transition, as bms_publish_due_scheduled_posts() does.
        $select = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE id = ?');
        $select->execute([$arguments['id']]);
        $before = $select->fetch();
        $pdo->prepare('UPDATE `' . $prefix . "posts` SET status = 'published', markdown_path = REPLACE(markdown_path, 'content/scheduled/', 'content/published/'), published_at = scheduled_at, date_published = DATE(scheduled_at), updated_at = UTC_TIMESTAMP() WHERE id = ? AND status = 'scheduled'")
            ->execute([$arguments['id']]);
        $select->execute([$arguments['id']]);
        $after = $select->fetch();
        bms_dispatch_publication_transition($before, $after, ['source' => 'scheduled_tasks']);
        bts_out(['renderer_loaded_before' => $loaded]);
        PHP, ['id' => $postId]);
    if (($only['renderer_loaded_before'] ?? true) !== false) {
        bts_skip('Only what the cron entry points load', 'scheduler.php now loads the Markdown renderer itself, so this cannot show that the handler loads it');
    } else {
        schedfed_check('Only what the cron entry points load', $postId, $mediaPath, $accepted);
    }

    $logs = $cliOutput . (string)@file_get_contents($root . '/http.log');
    bts_check(!str_contains($logs, 'publication transition handler') && !str_contains($logs, 'Call to undefined function'), 'No publication transition handler failed on any entry point');
} catch (Throwable $e) {
    bts_check(false, 'The scheduled federation test ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')');
}

bts_finish('Scheduled federation test');
