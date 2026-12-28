<?php
/**
 * Bonumark Stream optional Remote API database smoke test.
 *
 * This CLI-only test uses a real MySQL/MariaDB database, copies the current
 * package to a temporary workspace, creates a temporary Bonumark config with a
 * random bms_api_ci_* table prefix, installs the schema, seeds an admin user,
 * and checks core Remote API behavior without adding endpoints or changing
 * production data.
 *
 * Over HTTP (Work 62C): each of the four route files under api/v1/ answers
 * through its own handler, and index.php answers the four API routes before
 * it checks that the site is installed. A Stream post made through the API
 * with media stores the media's Markdown in its body, after the text or
 * before it; media alone makes a post and nothing at all does not; gallery
 * mode stores up to four photos as the post's gallery, in order, and refuses
 * more photos, other media, no photo and an unknown display mode.
 *
 * Required environment variables:
 *   BMS_DB_HOST
 *   BMS_DB_NAME
 *   BMS_DB_USER
 *   BMS_DB_PASS, may be empty
 *   BMS_DB_DANGER_RESET=1
 *
 * Each scenario's tables and temporary copy are removed through
 * scripts/fixtures/disposable-site.php, also when the scenario is stopped.
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require_once __DIR__ . '/api-test-server.php';
require __DIR__ . '/fixtures/disposable-site.php';

$scenario = (string)(getenv('BMS_API_SMOKE_SCENARIO') ?: '');
if ($scenario !== '') {
    bms_api_smoke_run_child($scenario);
    exit(0);
}

bts_require_database();

$scenarios = [
    'disabled_api',
    'missing_token',
    'invalid_token',
    'stream_read',
    'durable_post_lifecycle',
    'publishing_safety',
    'activitypub_observer',
    'activitypub_publication',
    'activitypub_inbox',
    'activitypub_stage5',
    'activitypub_stage5_disabled',
    'activitypub_stage6',
    'activitypub_stage6_disabled',
    'deployment_check',
    'draft_create',
    'publish_scope',
    'publish_confirmation',
    'media_scope',
    'idempotency_replay',
    'idempotency_conflict',
    'route_files',
    'post_media',
];

foreach ($scenarios as $name) {
    $env = array_merge($_ENV, getenv());
    $env['BMS_API_SMOKE_SCENARIO'] = $name;
    $run = bts_capture([PHP_BINARY, __FILE__], null, 600, $env, dirname(__DIR__));
    $stdout = $run['stdout'];
    $stderr = $run['stderr'];
    $status = $run['status'];
    if ($status !== 0) {
        fwrite(STDERR, "Remote API database smoke scenario failed: {$name}\n");
        if ($stdout !== '') {
            fwrite(STDERR, $stdout);
        }
        if ($stderr !== '') {
            fwrite(STDERR, $stderr);
        }
        exit($status > 0 ? $status : 1);
    }
}

fwrite(STDOUT, "Remote API database smoke test passed. Scenarios: " . implode(', ', $scenarios) . "\n");

function bms_api_smoke_run_child(string $scenario): void
{
    bts_require_database();

    $sourceRoot = dirname(__DIR__);
    $tempRoot = bts_temp_dir('api-smoke') . '/site';
    $prefix = 'bms_api_ci_' . strtolower(bin2hex(random_bytes(4))) . '_';
    bts_track('tables', $prefix);

    bms_api_smoke_copy_tree($sourceRoot, $tempRoot);
    if ($scenario === 'deployment_check') {
        $manifestPath = $tempRoot . '/_bonumark_stream/RELEASE-MANIFEST.json';
        $manifest = json_decode((string)file_get_contents($manifestPath), true);
        $files = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($tempRoot, FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile()) { continue; }
            $relative = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), strlen($tempRoot) + 1));
            if ($relative === '_bonumark_stream/RELEASE-MANIFEST.json') { continue; }
            $files[] = ['path' => $relative, 'sha256' => hash_file('sha256', $file->getPathname())];
        }
        usort($files, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
        $manifest['files'] = $files;
        file_put_contents($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
    }

    $configPath = $tempRoot . '/_bonumark_stream/config.php';
    $lockPath = $tempRoot . '/_bonumark_stream/installed.lock';
    $config = [
        'site_name' => 'Bonumark API Smoke',
        'site_tagline' => 'Temporary API smoke test install.',
        'version' => trim((string)file_get_contents($tempRoot . '/VERSION')),
        'base_url' => 'https://example.test',
        'base_path' => '',
        'public_path' => '',
        'security_salt' => 'api-smoke-' . bin2hex(random_bytes(12)),
        'timezone' => 'UTC',
        'database' => [
            'host' => (string)getenv('BMS_DB_HOST'),
            'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'),
            'password' => (string)(getenv('BMS_DB_PASS') === false ? '' : getenv('BMS_DB_PASS')),
            'charset' => (string)(getenv('BMS_DB_CHARSET') ?: 'utf8mb4'),
            'prefix' => $prefix,
        ],
    ];
    file_put_contents($configPath, "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($lockPath);

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    $_SERVER['HTTP_USER_AGENT'] = 'Bonumark API Smoke Test';
    $_SERVER['REQUEST_URI'] = '/api/v1/status';
    $_SERVER['REQUEST_METHOD'] = 'POST';

    require_once $tempRoot . '/_bonumark_stream/app/api.php';
    require_once $tempRoot . '/_bonumark_stream/app/renderer.php';
    require_once $tempRoot . '/_bonumark_stream/app/importers.php';
    require_once $tempRoot . '/_bonumark_stream/app/following.php';

    bms_install_schema(bms_db(), $prefix);
    bms_db_insert_initial_data([
        'site_name' => 'Bonumark API Smoke',
        'site_tagline' => 'Temporary API smoke test install.',
        'timezone' => 'UTC',
        'base_url' => 'https://example.test',
        'base_path' => '',
        'public_path' => '',
    ], [
        'username' => 'admin',
        'display_name' => 'Admin',
        'email' => 'admin@example.test',
        'password' => bin2hex(random_bytes(12)),
    ]);

    bms_api_smoke_set_setting('remote_posting_enabled', $scenario === 'disabled_api' ? '0' : '1');
    bms_api_smoke_set_setting('remote_posting_direct_publish_enabled', '1');
    bms_api_smoke_set_setting('remote_posting_publish_confirmation_required', '1');
    bms_api_smoke_set_setting('remote_media_upload_enabled', '1');
    bms_api_smoke_set_setting('activitypub_enabled', in_array($scenario, ['activitypub_observer', 'activitypub_publication', 'activitypub_inbox', 'activitypub_stage5', 'activitypub_stage6'], true) ? '1' : '0');
    bms_api_smoke_set_setting('activitypub_follow_policy', 'manual');

    $GLOBALS['bms_api_smoke_temp_root'] = $tempRoot;
    bms_api_smoke_run_scenario($scenario);
    if (in_array($scenario, ['activitypub_inbox', 'activitypub_stage5', 'activitypub_stage6', 'activitypub_publication'], true)) {
        $readers = [
            static fn(int $n, int $o): array => bms_activitypub_follower_rows('', $n, $o),
            static fn(int $n, int $o): array => bms_activitypub_remote_reply_rows('', $n, $o),
            static fn(int $n, int $o): array => bms_activitypub_following_rows($n, $o),
            static fn(int $n, int $o): array => bms_activitypub_publication_delivery_rows($n, $o),
            static fn(int $n, int $o): array => bms_activitypub_operational_delivery_rows($n, $o),
        ];
        foreach ($readers as $reader) {
            $all = $reader(50, 0);
            foreach ([0, 1, 10] as $offset) {
                if (array_column($reader(3, $offset), 'id') !== array_column(array_slice($all, $offset, 3), 'id')) {
                    throw new RuntimeException('ActivityPub Admin pagination skipped, duplicated, or misordered records.');
                }
            }
        }
    }

    $activityPubEvents = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
    $activityPubDeliveries = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_deliveries'))->fetchColumn();
    if ($scenario === 'activitypub_observer') {
        $completedEvents = (int)bms_db()->query("SELECT COUNT(*) FROM " . bms_table('activitypub_publication_events') . " WHERE status = 'completed' AND processed_at IS NOT NULL AND activity_uri IS NOT NULL AND payload_json IS NOT NULL")->fetchColumn();
        $localObjects = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_local_objects'))->fetchColumn();
        if ($activityPubEvents !== 2 || $completedEvents !== 2 || $localObjects !== 1 || $activityPubDeliveries !== 0) {
            throw new RuntimeException('Stage 4 did not record exactly one Create and one changed Update without fan-out when there are no followers.');
        }
    } elseif ($scenario === 'activitypub_inbox') {
        $responseDeliveries = (int)bms_db()->query("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'follower_response' AND event_id IS NULL AND status = 'delivered'")->fetchColumn();
        $publicationDeliveries = (int)bms_db()->query("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication' OR event_id IS NOT NULL")->fetchColumn();
        $observedEvents = (int)bms_db()->query("SELECT COUNT(*) FROM " . bms_table('activitypub_publication_events') . " WHERE status = 'observed' AND processed_at IS NOT NULL")->fetchColumn();
        if ($activityPubEvents !== 1 || $observedEvents !== 1 || $activityPubDeliveries !== 1 || $responseDeliveries !== 1 || $publicationDeliveries !== 0) {
            throw new RuntimeException('The Stage 3 response queue was not isolated from historical observed publication events.');
        }
    } elseif ($scenario === 'activitypub_stage5') {
        $completedEvents = (int)bms_db()->query("SELECT COUNT(*) FROM " . bms_table('activitypub_publication_events') . " WHERE status = 'completed' AND processed_at IS NOT NULL")->fetchColumn();
        if ($activityPubEvents !== 3 || $completedEvents !== 3 || $activityPubDeliveries !== 0) {
            throw new RuntimeException('Stage 5 did not preserve its normal Create, Delete, Create fixture without delivery fan-out.');
        }
    } elseif ($scenario === 'activitypub_stage6') {
        $unfinished = (int)bms_db()->query("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE status IN ('pending', 'retry', 'processing')")->fetchColumn();
        $ownerActions = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_owner_action_log'))->fetchColumn();
        $followActions = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_follow_log'))->fetchColumn();
        if ($activityPubEvents < 1 || $activityPubDeliveries < 1 || $unfinished !== 0 || $ownerActions < 4 || $followActions < 4) {
            throw new RuntimeException('Stage 6 did not leave a completed durable publication and owner-action checkpoint.');
        }
    } elseif ($scenario !== 'activitypub_publication' && ($activityPubEvents !== 0 || $activityPubDeliveries !== 0)) {
        throw new RuntimeException('Default-off Remote API behavior created ActivityPub events or deliveries.');
    }
}

function bms_api_smoke_run_scenario(string $scenario): void
{
    switch ($scenario) {
        case 'publishing_safety':
            require_once __DIR__ . '/publishing-safety-scenario.php';
            bms_api_smoke_publishing_safety();
            return;
        case 'disabled_api':
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid';
            bms_api_smoke_expect_api_exception('remote_posting_disabled', function (): void {
                bms_api_authenticate(['status:read']);
            });
            return;

        case 'missing_token':
            unset($_SERVER['HTTP_AUTHORIZATION']);
            bms_api_smoke_expect_api_exception('missing_bearer_token', function (): void {
                bms_api_authenticate(['status:read']);
            });
            return;

        case 'invalid_token':
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer invalid-token';
            bms_api_smoke_expect_api_exception('invalid_bearer_token', function (): void {
                bms_api_authenticate(['status:read']);
            });
            return;

        case 'stream_read':
            $tokenData = bms_api_create_token('Read token', ['status:read', 'stream:read'], null, 1);
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$tokenData['plain_token'];
            bms_api_authenticate(['stream:read']);
            $authorId = 1;
            $postId = bms_upsert_database_content([
                'title' => 'Readable post',
                'slug' => 'readable-post',
                'status' => 'published',
                'content_type' => 'stream',
                'post_type' => 'stream',
                'date' => '2026-07-28',
                'description' => 'Read API smoke post.',
                'category' => 'Stream',
                'tags' => ['api'],
                'body' => 'Readable Stream content.',
                'front_matter' => [],
            ], 'published', 'readable-post.md', $authorId);
            $draftId = bms_upsert_database_content([
                'title' => 'Private draft',
                'slug' => 'private-draft',
                'status' => 'draft',
                'content_type' => 'stream',
                'post_type' => 'stream',
                'date' => '2026-07-28',
                'description' => 'This draft must not be returned by stream:read.',
                'category' => 'Stream',
                'tags' => ['private'],
                'body' => 'Private draft content.',
                'front_matter' => [],
            ], 'drafts', 'private-draft.md', $authorId);
            $_GET = ['status' => 'published', 'per_page' => '100', 'page' => '1', 'orderby' => 'id', 'order' => 'asc', 'include_html' => '1'];
            $catalog = bms_api_read_stream_posts();
            if ((int)($catalog['pagination']['total'] ?? 0) !== 1 || (int)($catalog['posts'][0]['id'] ?? 0) !== $postId) {
                throw new RuntimeException('Read token did not retrieve the complete Stream catalog.');
            }
            if (($catalog['posts'][0]['content']['markdown'] ?? '') !== 'Readable Stream content.' || trim((string)($catalog['posts'][0]['content']['html'] ?? '')) === '') {
                throw new RuntimeException('Read API did not preserve Markdown and optional rendered HTML.');
            }
            $outboxPosts = bms_activitypub_published_stream_posts(1, 20);
            if (bms_activitypub_published_stream_count() !== 1 || count($outboxPosts) !== 1 || (int)($outboxPosts[0]['post_id'] ?? 0) !== $postId) {
                throw new RuntimeException('The read-only ActivityPub outbox repository did not expose the existing public Stream post.');
            }
            $_GET = ['id' => (string)$postId];
            $single = bms_api_read_stream_posts();
            if (empty($single['single']) || (int)($single['post']['id'] ?? 0) !== $postId) {
                throw new RuntimeException('Read API did not retrieve a stable published Stream post by ID.');
            }
            $_GET = ['id' => (string)$draftId];
            bms_api_smoke_expect_api_exception('stream_post_not_found', function (): void {
                bms_api_read_stream_posts();
            });
            $_GET = ['status' => 'draft'];
            bms_api_smoke_expect_api_exception('invalid_status', function (): void {
                bms_api_read_stream_posts();
            });
            return;

        case 'durable_post_lifecycle':
            bms_api_smoke_verify_durable_post_lifecycle();
            return;

        case 'activitypub_observer':
            $postId = bms_upsert_database_content([
                'title' => 'Observed post',
                'slug' => 'observed-post',
                'status' => 'published',
                'content_type' => 'stream',
                'post_type' => 'stream',
                'date' => '2026-08-27',
                'description' => '',
                'category' => 'Stream',
                'tags' => [],
                'body' => 'Initial observed content.',
                'front_matter' => [],
            ], 'published', 'observed-post.md', 1);
            $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
            $stmt->execute(['id' => $postId]);
            $row = $stmt->fetch();
            if (!is_array($row)) {
                throw new RuntimeException('The observer fixture post was not created.');
            }
            $page = bms_database_row_to_content_page($row);
            $updated = bms_update_stream_post_body($page, 'Changed observed content.');
            bms_update_stream_post_body($updated, 'Changed observed content.');
            return;

        case 'activitypub_publication':
            bms_api_smoke_verify_activitypub_publication();
            return;

        case 'activitypub_inbox':
            bms_activitypub_create_signing_key();
            $remoteKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            if ($remoteKey === false) {
                throw new RuntimeException('The remote actor fixture key could not be generated.');
            }
            $remotePrivate = '';
            openssl_pkey_export($remoteKey, $remotePrivate);
            $remoteDetails = openssl_pkey_get_details($remoteKey);
            $remotePublic = is_array($remoteDetails) ? (string)$remoteDetails['key'] : '';
            $remoteActorUri = 'https://93.184.216.34/actor';
            $remoteDocument = [
                'id' => $remoteActorUri,
                'type' => 'Person',
                'preferredUsername' => 'remote',
                'name' => 'Remote Fixture',
                'inbox' => 'https://93.184.216.34/inbox',
                'publicKey' => ['id' => $remoteActorUri . '#main-key', 'owner' => $remoteActorUri, 'publicKeyPem' => $remotePublic],
            ];
            $fetchCount = 0;
            $fetcher = static function (string $url) use (&$remoteDocument, &$fetchCount): array {
                $fetchCount++;
                return ['document' => $remoteDocument, 'url' => $url];
            };
            $resolver = static fn(string $host): array => ['93.184.216.34'];
            $now = time();
            $follow = [
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $remoteActorUri . '/activities/follow-1',
                'type' => 'Follow',
                'actor' => $remoteActorUri,
                'object' => bms_activitypub_actor_url(),
            ];
            $request = bms_api_smoke_signed_activity_request($follow, $remoteActorUri . '#main-key', $remotePrivate, $now);
            $received = bms_activitypub_receive_inbox($request, $fetcher, $resolver, $now);
            if ((string)($received['result_code'] ?? '') !== 'follow_pending') {
                throw new RuntimeException('A valid signed Follow did not enter manual moderation.');
            }
            $receiptCount = (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts'))->fetchColumn();
            $follower = bms_db()->query('SELECT * FROM ' . bms_table('activitypub_followers') . ' LIMIT 1')->fetch();
            if ($receiptCount !== 1 || !is_array($follower) || (string)$follower['state'] !== 'pending') {
                throw new RuntimeException('The valid Follow was not durably deduplicated and stored.');
            }

            bms_api_smoke_expect_security_exception(409, static function () use ($request, $fetcher, $resolver, $now): void {
                bms_activitypub_receive_inbox($request, $fetcher, $resolver, $now);
            });
            $malformedDigest = bms_api_smoke_signed_activity_request($follow, $remoteActorUri . '#main-key', $remotePrivate, $now + 1);
            $malformedDigest['headers']['digest'] = 'SHA-256=' . base64_encode(hash('sha256', 'malformed', true));
            bms_api_smoke_expect_security_exception(400, static function () use ($malformedDigest, $fetcher, $resolver, $now): void {
                bms_activitypub_receive_inbox($malformedDigest, $fetcher, $resolver, $now + 1);
            });
            if ($fetchCount !== 1) {
                throw new RuntimeException('A non-cryptographic signature failure caused an unnecessary remote actor refresh.');
            }
            $freshDuplicate = bms_api_smoke_rfc9421_activity_request($follow, $remoteActorUri . '#main-key', $remotePrivate, $now + 1);
            $duplicate = bms_activitypub_receive_inbox($freshDuplicate, $fetcher, $resolver, $now + 1);
            if ((string)($duplicate['result_code'] ?? '') !== 'duplicate_activity'
                || (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_inbox_receipts'))->fetchColumn() !== 1) {
                throw new RuntimeException('A duplicate activity with a fresh signature was not handled idempotently.');
            }

            $observed = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_publication_events') . ' (post_id, event_type, source, content_hash, state_json, status, created_at, processed_at) VALUES (NULL, :event_type, :source, :content_hash, :state_json, :status, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
            $observed->execute(['event_type' => 'update', 'source' => 'stage3_isolation_fixture', 'content_hash' => hash('sha256', 'fixture'), 'state_json' => '{}', 'status' => 'observed']);
            bms_activitypub_moderate_follower((int)$follower['id'], 'approve');
            $queued = bms_db()->query('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' LIMIT 1')->fetch();
            if (!is_array($queued) || (string)$queued['delivery_type'] !== 'follower_response' || $queued['event_id'] !== null) {
                throw new RuntimeException('Follower approval did not create an isolated response delivery.');
            }
            $transport = static fn(array $target, array $options): array => ['status' => 202, 'headers' => ['content-type' => ['application/activity+json']], 'body' => '', 'primary_ip' => '93.184.216.34'];
            $deliveryResult = bms_activitypub_run_response_deliveries(20, $transport, $resolver);
            if ((int)($deliveryResult['count'] ?? 0) !== 1) {
                throw new RuntimeException('The signed Accept response was not delivered through the queue.');
            }

            $undo = [
                '@context' => 'https://www.w3.org/ns/activitystreams',
                'id' => $remoteActorUri . '/activities/undo-follow-1',
                'type' => 'Undo',
                'actor' => $remoteActorUri,
                'object' => $follow,
            ];
            $undoResult = bms_activitypub_receive_inbox(
                bms_api_smoke_signed_activity_request($undo, $remoteActorUri . '#main-key', $remotePrivate, $now + 2),
                $fetcher,
                $resolver,
                $now + 2
            );
            $followerState = (string)bms_db()->query('SELECT state FROM ' . bms_table('activitypub_followers') . ' LIMIT 1')->fetchColumn();
            if ((string)($undoResult['result_code'] ?? '') !== 'follow_undone' || $followerState !== 'removed'
                || bms_activitypub_collection_actor_uris('followers') !== []) {
                throw new RuntimeException('Undo of Follow did not remove the follower without another delivery.');
            }

            $remoteActorId = (int)bms_db()->query('SELECT id FROM ' . bms_table('activitypub_remote_actors') . ' LIMIT 1')->fetchColumn();
            $localFollowUri = bms_activitypub_absolute_url('/activitypub/activities/follow/test-outbound');
            $followingInsert = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_following') . ' (remote_actor_id, actor_uri, follow_activity_uri, state, created_at, updated_at) VALUES (:remote_actor_id, :actor_uri, :follow_activity_uri, :state, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
            $followingInsert->execute(['remote_actor_id' => $remoteActorId, 'actor_uri' => $remoteActorUri, 'follow_activity_uri' => $localFollowUri, 'state' => 'pending']);
            $accept = ['id' => $remoteActorUri . '/activities/accept-1', 'type' => 'Accept', 'actor' => $remoteActorUri, 'object' => $localFollowUri];
            bms_activitypub_receive_inbox(bms_api_smoke_signed_activity_request($accept, $remoteActorUri . '#main-key', $remotePrivate, $now + 3), $fetcher, $resolver, $now + 3);
            if ((string)bms_db()->query('SELECT state FROM ' . bms_table('activitypub_following') . ' LIMIT 1')->fetchColumn() !== 'accepted') {
                throw new RuntimeException('A valid Accept did not update the matching following relationship.');
            }
            $reject = ['id' => $remoteActorUri . '/activities/reject-1', 'type' => 'Reject', 'actor' => $remoteActorUri, 'object' => $localFollowUri];
            bms_activitypub_receive_inbox(bms_api_smoke_signed_activity_request($reject, $remoteActorUri . '#main-key', $remotePrivate, $now + 4), $fetcher, $resolver, $now + 4);
            if ((string)bms_db()->query('SELECT state FROM ' . bms_table('activitypub_following') . ' LIMIT 1')->fetchColumn() !== 'rejected') {
                throw new RuntimeException('A valid Reject did not update the matching following relationship.');
            }

            $unsupported = ['id' => $remoteActorUri . '/activities/like-1', 'type' => 'Like', 'actor' => $remoteActorUri, 'object' => bms_activitypub_object_url(999)];
            $ignored = bms_activitypub_receive_inbox(bms_api_smoke_signed_activity_request($unsupported, $remoteActorUri . '#main-key', $remotePrivate, $now + 5), $fetcher, $resolver, $now + 5);
            if ((string)($ignored['result_code'] ?? '') !== 'like_unknown_target') {
                throw new RuntimeException('A signed interaction with an unknown local object was not retained as ignored.');
            }

            $spoofed = ['id' => $remoteActorUri . '/activities/spoofed-1', 'type' => 'Follow', 'actor' => 'https://93.184.216.34/other-actor', 'object' => bms_activitypub_actor_url()];
            bms_api_smoke_expect_security_exception(502, static function () use ($spoofed, $remoteActorUri, $remotePrivate, $fetcher, $resolver, $now): void {
                bms_activitypub_receive_inbox(bms_api_smoke_signed_activity_request($spoofed, $remoteActorUri . '#main-key', $remotePrivate, $now + 6), $fetcher, $resolver, $now + 6);
            });

            $rotatedKey = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
            $rotatedPrivate = '';
            if ($rotatedKey === false || !openssl_pkey_export($rotatedKey, $rotatedPrivate)) {
                throw new RuntimeException('The rotated remote actor key could not be generated.');
            }
            $rotatedDetails = openssl_pkey_get_details($rotatedKey);
            $remoteDocument['publicKey'] = [
                'id' => $remoteActorUri . '#rotated-key',
                'owner' => $remoteActorUri,
                'publicKeyPem' => is_array($rotatedDetails) ? (string)$rotatedDetails['key'] : '',
            ];
            $rotatedActivity = ['id' => $remoteActorUri . '/activities/like-rotated-key', 'type' => 'Like', 'actor' => $remoteActorUri, 'object' => bms_activitypub_object_url(999)];
            $rotatedResult = bms_activitypub_receive_inbox(
                bms_api_smoke_rfc9421_activity_request($rotatedActivity, $remoteActorUri . '#rotated-key', $rotatedPrivate, $now + 7),
                $fetcher,
                $resolver,
                $now + 7
            );
            $rotatedCachedActor = bms_activitypub_cached_remote_actor($remoteActorUri, true);
            if ((string)($rotatedResult['result_code'] ?? '') !== 'like_unknown_target'
                || !is_array($rotatedCachedActor)
                || (string)$rotatedCachedActor['public_key_id'] !== $remoteActorUri . '#rotated-key') {
                throw new RuntimeException('A legitimate authenticated remote key-ID rotation was not refreshed safely.');
            }
            bms_api_smoke_activitypub_route_responses((string)($GLOBALS['bms_api_smoke_temp_root'] ?? ''));
            return;

        case 'activitypub_stage5':
            bms_api_smoke_verify_activitypub_stage5();
            return;

        case 'activitypub_stage5_disabled':
            bms_api_smoke_expect_security_exception(404, static fn() => bms_activitypub_receive_inbox([]));
            return;

        case 'activitypub_stage6':
            bms_api_smoke_verify_activitypub_stage6();
            return;

        case 'activitypub_stage6_disabled':
            bms_api_smoke_verify_activitypub_stage6_disabled();
            return;

        case 'deployment_check':
            bms_ensure_runtime_directories();
            bms_api_smoke_verify_deployment_check((string)($GLOBALS['bms_api_smoke_temp_root'] ?? ''));
            return;

        case 'draft_create':
            $tokenData = bms_api_create_token('Draft token', ['status:read', 'stream:draft'], null, 1);
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$tokenData['plain_token'];
            $token = bms_api_authenticate(['stream:draft']);
            $post = bms_api_create_remote_stream_post([
                'content' => 'Remote API smoke draft.',
                'status' => 'draft',
            ], $token, 'draft');
            if (($post['status'] ?? '') !== 'draft' || (int)($post['post_id'] ?? 0) < 1) {
                throw new RuntimeException('Draft token did not create a draft post.');
            }
            return;

        case 'publish_scope':
            $tokenData = bms_api_create_token('Draft only token', ['status:read', 'stream:draft'], null, 1);
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$tokenData['plain_token'];
            bms_api_smoke_expect_api_exception('missing_scope', function (): void {
                bms_api_authenticate(['stream:draft', 'stream:publish']);
            });
            return;

        case 'publish_confirmation':
            $tokenData = bms_api_create_token('Publish token', ['status:read', 'stream:draft', 'stream:publish'], null, 1);
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$tokenData['plain_token'];
            $token = bms_api_authenticate(['stream:draft', 'stream:publish']);
            bms_api_smoke_expect_api_exception('publish_confirmation_required', function () use ($token): void {
                bms_api_create_remote_stream_post([
                    'content' => 'Remote API smoke publish without confirmation.',
                    'status' => 'published',
                ], $token, 'published');
            });
            return;

        case 'media_scope':
            $tokenData = bms_api_create_token('Draft only token', ['status:read', 'stream:draft'], null, 1);
            $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$tokenData['plain_token'];
            bms_api_smoke_expect_api_exception('missing_scope', function (): void {
                bms_api_authenticate(['media:upload']);
            });
            return;

        case 'idempotency_replay':
            $tokenData = bms_api_create_token('Idempotency token', ['status:read', 'stream:draft'], null, 1);
            $tokenId = (int)(($tokenData['token']['id'] ?? 0));
            if ($tokenId < 1) {
                throw new RuntimeException('Token ID was not created for idempotency test.');
            }
            $key = 'smoke-replay';
            $hash = 'hash-replay';
            if (bms_api_idempotency_begin($tokenId, $key, $hash) !== null) {
                throw new RuntimeException('New idempotency key unexpectedly returned a stored response.');
            }
            bms_api_idempotency_store($tokenId, $key, $hash, ['ok' => true, 'smoke' => 'replay'], 201);
            $stored = bms_api_idempotency_begin($tokenId, $key, $hash);
            if (!is_array($stored) || (int)($stored['status'] ?? 0) !== 201 || (($stored['payload']['smoke'] ?? '') !== 'replay')) {
                throw new RuntimeException('Idempotency replay did not return the stored response.');
            }
            return;

        case 'idempotency_conflict':
            $tokenData = bms_api_create_token('Idempotency token', ['status:read', 'stream:draft'], null, 1);
            $tokenId = (int)(($tokenData['token']['id'] ?? 0));
            if ($tokenId < 1) {
                throw new RuntimeException('Token ID was not created for idempotency conflict test.');
            }
            $key = 'smoke-conflict';
            bms_api_idempotency_begin($tokenId, $key, 'hash-one');
            bms_api_idempotency_store($tokenId, $key, 'hash-one', ['ok' => true], 201);
            bms_api_smoke_expect_api_exception('idempotency_key_conflict', function () use ($tokenId, $key): void {
                bms_api_idempotency_begin($tokenId, $key, 'hash-two');
            });
            return;

        case 'route_files':
            bms_api_smoke_verify_route_files((string)($GLOBALS['bms_api_smoke_temp_root'] ?? ''));
            return;

        case 'post_media':
            bms_api_smoke_verify_post_media((string)($GLOBALS['bms_api_smoke_temp_root'] ?? ''));
            return;
    }

    throw new RuntimeException('Unknown API smoke scenario: ' . $scenario);
}

function bms_api_smoke_verify_deployment_check(string $tempRoot): void
{
    $script = rtrim($tempRoot, '/\\') . '/scripts/deployment-check.php';
    if ($tempRoot === '' || !is_file($script)) {
        throw new RuntimeException('The installed-site deployment-check fixture is missing.');
    }

    $run = bts_capture([PHP_BINARY, $script], null, 300, array_merge($_ENV, getenv()), $tempRoot);
    $stdout = $run['stdout'];
    $stderr = $run['stderr'];
    $status = $run['status'];

    if ($status !== 0
        || !str_contains((string)$stdout, 'Deployment check passed.')
        || !str_contains((string)$stdout, 'Pending database migrations: PASS (0)')
        || !str_contains((string)$stdout, 'Obsolete package files: PASS (0 found)')) {
        throw new RuntimeException('Installed-site deployment check failed. ' . trim((string)$stdout . "\n" . (string)$stderr));
    }
}

function bms_api_smoke_verify_durable_post_lifecycle(): void
{
    $pdo = bms_db();
    $mediaPath = 'media/lifecycle-image.jpg';
    $mediaInsert = $pdo->prepare('INSERT INTO ' . bms_table('media') . ' (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, image_variants_json, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at, trashed_at, trashed_by) VALUES (:filename, :original_filename, :public_path, :mime_type, :file_size, :width, :height, :alt_text, :caption, :uploaded_by, :file_hash, :variants, :privacy_status, :privacy_note, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL, NULL)');
    $mediaInsert->execute([
        'filename' => 'lifecycle-image.jpg',
        'original_filename' => 'Lifecycle Image.jpg',
        'public_path' => $mediaPath,
        'mime_type' => 'image/jpeg',
        'file_size' => 12345,
        'width' => 1200,
        'height' => 800,
        'alt_text' => 'Lifecycle image alt text',
        'caption' => 'Lifecycle image caption',
        'uploaded_by' => 1,
        'file_hash' => hash('sha256', 'lifecycle-image'),
        'variants' => '{}',
        'privacy_status' => 'clean',
        'privacy_note' => '',
    ]);

    $draft = bms_database_content_page_for_status([
        'title' => 'Durable identity post',
        'slug' => 'durable-identity-post',
        'content_type' => 'stream',
        'post_type' => 'stream',
        'date' => '2026-08-28',
        'description' => 'Lifecycle regression fixture.',
        'category' => 'Stream',
        'tags' => ['identity'],
        'body' => 'Initial lifecycle body.',
        'front_matter' => [],
        'featured_media' => $mediaPath,
        'media_gallery' => [$mediaPath],
        'stream_created_at' => '2026-08-28 01:00:00',
    ], 'draft', 'stream');
    $postId = bms_upsert_database_content($draft, 'drafts', 'durable-identity-post.md', 1);
    if ($postId < 1) {
        throw new RuntimeException('The durable lifecycle draft was not created.');
    }

    $published = bms_publish_file('durable-identity-post.md');
    if ((int)($published['post_id'] ?? $published['id'] ?? 0) !== $postId) {
        throw new RuntimeException('Draft publication replaced the durable post identity.');
    }

    $pdo->prepare('INSERT INTO ' . bms_table('comments') . ' (post_slug, post_id, user_id, parent_id, body, status, ip_hash, user_agent_hash, created_at, updated_at, approved_at) VALUES (:slug, :post_id, 1, NULL, :body, :status, :ip_hash, :agent_hash, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())')->execute([
        'slug' => 'durable-identity-post',
        'post_id' => $postId,
        'body' => 'Identity-linked comment.',
        'status' => 'approved',
        'ip_hash' => hash('sha256', 'lifecycle-ip'),
        'agent_hash' => hash('sha256', 'lifecycle-agent'),
    ]);
    $pdo->prepare('INSERT INTO ' . bms_table('stream_likes') . ' (post_id, post_slug, visitor_hash, created_at) VALUES (:post_id, :slug, :visitor_hash, UTC_TIMESTAMP())')->execute([
        'post_id' => $postId,
        'slug' => 'durable-identity-post',
        'visitor_hash' => hash('sha256', 'lifecycle-like'),
    ]);

    $page = bms_find_database_content_by_slug_status('durable-identity-post', 'published', 'stream');
    if (!is_array($page)) {
        throw new RuntimeException('The published lifecycle fixture could not be loaded.');
    }
    bms_record_revision_from_page($page, 'published', 'durable-identity-post.md', 1);
    $edited = bms_update_stream_post_body($page, 'Material lifecycle edit.');
    if ((int)($edited['post_id'] ?? 0) !== $postId) {
        throw new RuntimeException('A body edit changed the durable post identity.');
    }

    $renamed = bms_database_content_page_for_status(array_replace($edited, ['slug' => 'durable-identity-renamed']), 'published', 'stream');
    $renamedId = bms_upsert_database_content($renamed, 'published', 'durable-identity-renamed.md', 1);
    if ($renamedId !== $postId || bms_find_database_content_by_slug_status('durable-identity-post', 'published', 'stream') !== null) {
        throw new RuntimeException('A slug change recreated the post or left a stale published row.');
    }
    $linkedComments = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('comments') . ' WHERE post_id = ' . $postId . " AND post_slug = 'durable-identity-renamed'")->fetchColumn();
    $linkedLikes = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('stream_likes') . ' WHERE post_id = ' . $postId . " AND post_slug = 'durable-identity-renamed'")->fetchColumn();
    $linkedRevisions = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('revisions') . ' WHERE post_id = ' . $postId)->fetchColumn();
    if ($linkedComments !== 1 || $linkedLikes !== 1 || $linkedRevisions < 1) {
        throw new RuntimeException('Comments, likes, or revisions were detached by a slug change.');
    }

    $quickEdited = bms_update_stream_post_body($renamed, 'Quick edit lifecycle body.');
    $scheduledAt = gmdate('Y-m-d H:i:s', time() + 3600);
    $scheduledId = bms_schedule_post_page($quickEdited, 'scheduled', 'durable-identity-renamed.md', 1, $scheduledAt);
    if ($scheduledId !== $postId || bms_activitypub_published_stream_count() !== 0) {
        throw new RuntimeException('Scheduling changed post identity or exposed scheduled content publicly.');
    }
    $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET scheduled_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id')->execute(['id' => $postId]);
    if (bms_run_due_scheduled_posts(20)['published'] !== 1) {
        throw new RuntimeException('The due scheduled post was not published.');
    }
    $scheduledPublished = bms_activitypub_find_published_stream_post($postId);
    if (!is_array($scheduledPublished) || (int)($scheduledPublished['post_id'] ?? 0) !== $postId) {
        throw new RuntimeException('Scheduled publication did not preserve durable identity.');
    }

    $feed = bms_render_rss_feed_from_database('stream');
    if (!str_contains($feed, '/stream/durable-identity-renamed/') || str_contains($feed, '/stream/durable-identity-post/')) {
        throw new RuntimeException('The public feed did not follow the canonical slug change.');
    }
    $rawExport = bms_database_content_raw($scheduledPublished);
    if (!str_contains($rawExport, 'durable-identity-renamed') || !str_contains($rawExport, $mediaPath)) {
        throw new RuntimeException('The database export representation lost the current slug or media attachment.');
    }

    $unpublished = bms_unpublish_file('durable-identity-renamed.md');
    if ((int)($unpublished['post_id'] ?? 0) !== $postId || bms_activitypub_published_stream_count() !== 0) {
        throw new RuntimeException('Unpublish changed post identity or left the post publicly visible.');
    }
    $republished = bms_publish_file('durable-identity-renamed.md');
    if ((int)($republished['post_id'] ?? 0) !== $postId) {
        throw new RuntimeException('Republish replaced the durable post identity.');
    }

    bms_delete_content_file('published', 'durable-identity-renamed.md');
    $trash = $pdo->query('SELECT * FROM ' . bms_table('trash') . ' ORDER BY id DESC LIMIT 1')->fetch();
    $trashedPost = $pdo->query('SELECT * FROM ' . bms_table('posts') . ' WHERE id = ' . $postId)->fetch();
    if (!is_array($trash) || (int)($trash['post_id'] ?? 0) !== $postId || !is_array($trashedPost) || (string)$trashedPost['status'] !== 'trash'
        || bms_activitypub_published_stream_count() !== 0 || bms_api_smoke_public_post_count() !== 0) {
        throw new RuntimeException('Trash did not preserve identity or hide the post from public repositories.');
    }
    $restoredPublished = bms_restore_trash_item((int)$trash['id']);
    if ((int)($restoredPublished['post_id'] ?? 0) !== $postId || (string)($restoredPublished['restored_status'] ?? '') !== 'published') {
        throw new RuntimeException('Restore to published did not preserve durable identity.');
    }

    bms_unpublish_file('durable-identity-renamed.md');
    for ($cycle = 0; $cycle < 2; $cycle++) {
        bms_delete_content_file('draft', 'durable-identity-renamed.md');
        $cycleTrash = $pdo->query('SELECT * FROM ' . bms_table('trash') . ' ORDER BY id DESC LIMIT 1')->fetch();
        if (!is_array($cycleTrash) || (int)($cycleTrash['post_id'] ?? 0) !== $postId) {
            throw new RuntimeException('A repeated trash cycle lost the durable post reference.');
        }
        $cycleRestore = bms_restore_trash_item((int)$cycleTrash['id']);
        if ((int)($cycleRestore['post_id'] ?? 0) !== $postId || (string)($cycleRestore['restored_status'] ?? '') !== 'draft') {
            throw new RuntimeException('A repeated draft restore changed post identity.');
        }
    }

    $current = $pdo->query('SELECT * FROM ' . bms_table('posts') . ' WHERE id = ' . $postId)->fetch();
    $currentPage = is_array($current) ? bms_database_row_to_content_page($current) : null;
    if (!is_array($currentPage) || bms_normalize_media_gallery($currentPage['media_gallery'] ?? [], (string)($currentPage['featured_media'] ?? '')) !== [$mediaPath]) {
        throw new RuntimeException('Media attachment state did not survive the reversible lifecycle.');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE id = ' . $postId)->fetchColumn() !== 1) {
        throw new RuntimeException('The reversible lifecycle created duplicate or stale post rows.');
    }

    $importItem = bms_import_make_item([
        'title' => 'Imported lifecycle control',
        'slug' => 'imported-lifecycle-control',
        'body' => 'Imported lifecycle content.',
        'status' => 'published',
        'content_type' => 'stream',
        'date' => '2026-08-28',
        'created_at' => '2026-08-28 02:00:00',
    ]);
    $importResult = bms_api_smoke_import([$importItem], 'published', true, 'skip');
    if ((int)($importResult['imported'] ?? 0) !== 1 || (int)($importResult['published'] ?? 0) !== 1) {
        throw new RuntimeException('Import behavior regressed during the durable identity correction.');
    }

    bms_delete_content_file('draft', 'durable-identity-renamed.md');
    $finalTrash = $pdo->query('SELECT * FROM ' . bms_table('trash') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    if (!is_array($finalTrash)) {
        throw new RuntimeException('The final permanent-deletion fixture was not placed in Trash.');
    }
    bms_delete_trash_item_permanently((int)$finalTrash['id']);
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE id = ' . $postId)->fetchColumn() !== 0) {
        throw new RuntimeException('Permanent deletion did not remove the post row.');
    }
}

function bms_api_smoke_verify_activitypub_publication(): void
{
    $pdo = bms_db();
    $localKey = bms_activitypub_create_signing_key();
    $publicKey = (string)$localKey['public_key_pem'];
    $resolver = static fn(string $host): array => ['93.184.216.34'];

    $actorInsert = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_remote_actors') . ' (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (:actor_uri, \'Person\', :username, :display_name, :inbox_url, :shared_inbox_url, :public_key_id, :public_key_pem, :key_owner_uri, :document_json, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $followerInsert = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_followers') . ' (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, response_activity_uri, followed_at, moderated_at, created_at, updated_at) VALUES (:remote_actor_id, :actor_uri, :follow_uri, 1, \'accepted\', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $actorIds = [];
    foreach ([
        ['one', 'https://93.184.216.34/inbox/one', 'https://93.184.216.34/inbox/shared', true],
        ['two', 'https://93.184.216.34/inbox/two', 'https://93.184.216.34/inbox/shared', true],
        ['three', 'https://93.184.216.34/inbox/three', null, false],
    ] as [$username, $inbox, $sharedInbox, $rfc9421]) {
        $actorUri = 'https://93.184.216.34/actors/' . $username;
        $document = [
            'id' => $actorUri,
            'type' => 'Person',
            'preferredUsername' => $username,
            'inbox' => $inbox,
            'endpoints' => array_filter([
                'sharedInbox' => $sharedInbox,
                'signatureAlgorithms' => $rfc9421 ? ['rfc9421'] : null,
            ], static fn(mixed $value): bool => $value !== null),
            'publicKey' => ['id' => $actorUri . '#main-key', 'owner' => $actorUri, 'publicKeyPem' => $publicKey],
        ];
        $actorInsert->execute([
            'actor_uri' => $actorUri,
            'username' => $username,
            'display_name' => ucfirst($username),
            'inbox_url' => $inbox,
            'shared_inbox_url' => $sharedInbox,
            'public_key_id' => $actorUri . '#main-key',
            'public_key_pem' => $publicKey,
            'key_owner_uri' => $actorUri,
            'document_json' => json_encode($document, JSON_UNESCAPED_SLASHES),
        ]);
        $actorId = (int)$pdo->lastInsertId();
        $actorIds[$username] = $actorId;
        $followerInsert->execute(['remote_actor_id' => $actorId, 'actor_uri' => $actorUri, 'follow_uri' => $actorUri . '/activities/follow']);
    }

    $mediaPaths = [];
    $mediaInsert = $pdo->prepare('INSERT INTO ' . bms_table('media') . ' (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, image_variants_json, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at, trashed_at, trashed_by) VALUES (:filename, :original_filename, :public_path, \'image/jpeg\', 100, :width, :height, :alt_text, \'\', 1, :file_hash, \'{}\', \'clean\', \'\', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL, NULL)');
    for ($index = 1; $index <= 4; $index++) {
        $path = 'media/activitypub-stage4-' . $index . '.jpg';
        $file = bms_public_path($path);
        if (!is_dir(dirname($file)) && !mkdir(dirname($file), 0775, true) && !is_dir(dirname($file))) {
            throw new RuntimeException('The Stage 4 media fixture directory could not be created.');
        }
        file_put_contents($file, 'stage4-media-' . $index);
        $mediaInsert->execute([
            'filename' => basename($path),
            'original_filename' => 'Stage 4 Image ' . $index . '.jpg',
            'public_path' => $path,
            'width' => 1000 + $index,
            'height' => 700 + $index,
            'alt_text' => 'Stage 4 alt text ' . $index,
            'file_hash' => hash('sha256', 'stage4-media-' . $index),
        ]);
        $mediaPaths[] = $path;
    }

    $published = bms_database_content_page_for_status([
        'title' => 'Federated lifecycle post',
        'slug' => 'federated-lifecycle-post',
        'content_type' => 'stream',
        'post_type' => 'stream',
        'date' => '2026-08-28',
        'description' => '',
        'category' => 'Stream',
        'tags' => [],
        'body' => 'First federated publication.',
        'front_matter' => [],
        'featured_media' => $mediaPaths[0],
        'media_gallery' => $mediaPaths,
        'stream_created_at' => '2026-08-28 03:00:00',
    ], 'published', 'stream');
    $postId = bms_upsert_database_content($published, 'published', 'federated-lifecycle-post.md', 1);
    $objectId = bms_activitypub_generation_object_url($postId, 1);
    $firstEvent = $pdo->query('SELECT * FROM ' . bms_table('activitypub_publication_events') . ' ORDER BY id ASC LIMIT 1')->fetch();
    $firstPayload = is_array($firstEvent) ? json_decode((string)$firstEvent['payload_json'], true) : null;
    $attachments = is_array($firstPayload) ? ($firstPayload['object']['attachment'] ?? []) : [];
    $generationOneCreateObject = bms_activitypub_local_object_generation($postId, 1);
    $generationOnePublished = is_array($firstPayload) ? (string)($firstPayload['object']['published'] ?? '') : '';
    if (!is_array($firstEvent) || (int)($firstEvent['publication_generation'] ?? 0) !== 1
        || (string)($firstEvent['object_uri'] ?? '') !== $objectId
        || (string)$firstPayload['type'] !== 'Create' || (string)$firstPayload['object']['id'] !== $objectId
        || !is_array($generationOneCreateObject) || $generationOnePublished === ''
        || $generationOnePublished !== bms_activitypub_datetime((string)($generationOneCreateObject['published_at'] ?? ''))
        || count((array)$attachments) !== 4 || (string)($attachments[0]['name'] ?? '') !== 'Stage 4 alt text 1'
        || (int)($attachments[0]['width'] ?? 0) !== 1001 || (int)($attachments[0]['height'] ?? 0) !== 701) {
        throw new RuntimeException('The first Stage 4 Create did not preserve durable identity and complete media metadata.');
    }
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_deliveries') . ' WHERE event_id = ' . (int)$firstEvent['id'])->fetchColumn() !== 2) {
        throw new RuntimeException('Shared inbox fan-out did not deduplicate three followers into two HTTP deliveries.');
    }
    for ($attachmentCount = 1; $attachmentCount <= 4; $attachmentCount++) {
        $attachmentPage = array_replace($published, [
            'post_id' => $postId,
            'id' => $postId,
            'featured_media' => $mediaPaths[0],
            'media_gallery' => array_slice($mediaPaths, 0, $attachmentCount),
        ]);
        $attachmentObject = bms_activitypub_post_object($attachmentPage, null, false);
        if (count((array)($attachmentObject['attachment'] ?? [])) !== $attachmentCount) {
            throw new RuntimeException('ActivityStreams serialization did not preserve a ' . $attachmentCount . '-item media gallery.');
        }
    }

    $current = bms_activitypub_find_stream_post($postId);
    if (!is_array($current)) {
        throw new RuntimeException('The federated fixture could not be reloaded.');
    }
    bms_upsert_database_content($current, 'published', 'federated-lifecycle-post.md', 1);
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn() !== 1) {
        throw new RuntimeException('An identical published save created a duplicate activity.');
    }
    $edited = bms_update_stream_post_body($current, 'Material federated update.');
    $renamed = bms_database_content_page_for_status(array_replace($edited, ['slug' => 'federated-lifecycle-renamed']), 'published', 'stream');
    if (bms_upsert_database_content($renamed, 'published', 'federated-lifecycle-renamed.md', 1) !== $postId) {
        throw new RuntimeException('A federated slug update changed the durable post identity.');
    }
    $generationOneUpdate = $pdo->query('SELECT * FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    $generationOneUpdatePayload = is_array($generationOneUpdate) ? json_decode((string)$generationOneUpdate['payload_json'], true) : null;
    if (!is_array($generationOneUpdate) || (int)$generationOneUpdate['publication_generation'] !== 1
        || (string)($generationOneUpdatePayload['type'] ?? '') !== 'Update'
        || (string)($generationOneUpdatePayload['object']['id'] ?? '') !== $objectId
        || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = ' . $postId)->fetchColumn() !== 1) {
        throw new RuntimeException('A published edit or slug change escaped ActivityPub generation 1.');
    }
    $aliasCount = (int)$pdo->query("SELECT COUNT(*) FROM " . bms_table('activitypub_permalink_aliases') . " WHERE post_id = " . $postId . " AND slug = 'federated-lifecycle-post'")->fetchColumn();
    if ($aliasCount !== 1
        || bms_activitypub_permalink_alias_target('federated-lifecycle-post') !== bms_stream_url('federated-lifecycle-renamed')
        || bms_database_slug_exists('federated-lifecycle-post', 'federated-lifecycle-renamed', 'stream')
        || !bms_database_slug_exists('federated-lifecycle-post', 'unrelated-current-slug', 'stream')) {
        throw new RuntimeException('A federated slug update did not preserve and reserve its prior public permalink.');
    }
    $unpublished = bms_unpublish_file('federated-lifecycle-renamed.md');
    if (bms_activitypub_permalink_alias_target('federated-lifecycle-post') !== '') {
        throw new RuntimeException('An unpublished federated post remained reachable through its prior permalink.');
    }
    $generationOneDelete = $pdo->query('SELECT * FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    $generationOneDeletePayload = is_array($generationOneDelete) ? json_decode((string)$generationOneDelete['payload_json'], true) : null;
    $generationOneObject = bms_activitypub_local_object_generation($postId, 1);
    $generationOneTombstone = is_array($generationOneObject) ? bms_activitypub_local_tombstone_document($generationOneObject) : [];
    if (!is_array($generationOneDelete) || (int)$generationOneDelete['publication_generation'] !== 1
        || (string)($generationOneDeletePayload['type'] ?? '') !== 'Delete'
        || (string)($generationOneDeletePayload['object']['id'] ?? '') !== $objectId
        || !is_array($generationOneObject) || trim((string)($generationOneObject['deleted_at'] ?? '')) === ''
        || (string)($generationOneTombstone['id'] ?? '') !== $objectId
        || (string)($generationOneTombstone['type'] ?? '') !== 'Tombstone') {
        throw new RuntimeException('Delete did not permanently retire ActivityPub generation 1 as a Tombstone.');
    }
    $generationOneDeleteDelivery = $pdo->query('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' WHERE event_id = ' . (int)$generationOneDelete['id'] . ' ORDER BY id ASC LIMIT 1')->fetch();
    $republished = bms_publish_file((string)$unpublished['filename']);
    if (bms_activitypub_permalink_alias_target('federated-lifecycle-post') !== bms_stream_url('federated-lifecycle-renamed')) {
        throw new RuntimeException('A republished federated post did not restore its prior permalink redirect.');
    }
    $objectIdTwo = bms_activitypub_generation_object_url($postId, 2);
    $generationTwoCreate = $pdo->query('SELECT * FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    $generationTwoCreatePayload = is_array($generationTwoCreate) ? json_decode((string)$generationTwoCreate['payload_json'], true) : null;
    $generationTwoObject = bms_activitypub_local_object_generation($postId, 2);
    $generationTwoPublished = is_array($generationTwoCreatePayload) ? (string)($generationTwoCreatePayload['object']['published'] ?? '') : '';
    if ((int)($republished['post_id'] ?? 0) !== $postId || !is_array($generationTwoCreate)
        || (int)$generationTwoCreate['publication_generation'] !== 2
        || (string)($generationTwoCreatePayload['type'] ?? '') !== 'Create'
        || (string)($generationTwoCreatePayload['object']['id'] ?? '') !== $objectIdTwo
        || $objectIdTwo === $objectId || !is_array($generationTwoObject)
        || $generationTwoPublished === ''
        || $generationTwoPublished !== bms_activitypub_datetime((string)($generationTwoObject['published_at'] ?? ''))
        || trim((string)($generationTwoObject['deleted_at'] ?? '')) !== ''
        || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = ' . $postId)->fetchColumn() !== 2) {
        throw new RuntimeException('Republish did not create a distinct ActivityPub generation 2 for the same Bonumark post.');
    }
    $outboxPosts = bms_activitypub_published_stream_posts(1, 20);
    $outboxCreate = count($outboxPosts) === 1 ? bms_activitypub_create_activity($outboxPosts[0], null, false) : [];
    if ((string)($outboxCreate['id'] ?? '') !== (string)$generationTwoCreate['activity_uri']
        || (string)($outboxCreate['object']['id'] ?? '') !== $objectIdTwo) {
        throw new RuntimeException('The outbox did not represent the current ActivityPub publication generation.');
    }
    $stalePayloads = [];
    $staleTransport = static function (array $target, array $options) use (&$stalePayloads): array {
        $stalePayloads[] = json_decode((string)($options['body'] ?? ''), true);
        return ['status' => 202, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
    };
    if (!is_array($generationOneDeleteDelivery)) {
        throw new RuntimeException('The generation 1 retry fixture did not retain immutable delivery work.');
    }
    bms_activitypub_deliver_publication_row($generationOneDeleteDelivery, bms_activitypub_active_signing_key(true), $staleTransport, $resolver);
    if ((string)($stalePayloads[0]['object']['id'] ?? '') !== $objectId
        || (string)($stalePayloads[0]['object']['id'] ?? '') === $objectIdTwo) {
        throw new RuntimeException('A stale generation 1 delivery targeted the current generation.');
    }
    $tamperedRetry = array_replace($generationOneDeleteDelivery, [
        'publication_generation' => 2,
        'object_uri' => $objectIdTwo,
    ]);
    $tamperedRejected = false;
    try {
        bms_activitypub_deliver_publication_row($tamperedRetry, bms_activitypub_active_signing_key(true), $staleTransport, $resolver);
    } catch (RuntimeException $e) {
        $tamperedRejected = str_contains($e->getMessage(), 'immutable generation event');
    }
    if (!$tamperedRejected || count($stalePayloads) !== 1) {
        throw new RuntimeException('Generation metadata could be changed to retarget stale delivery work.');
    }

    $generationTwoPage = bms_activitypub_find_stream_post($postId);
    $generationTwoPage = is_array($generationTwoPage)
        ? bms_update_stream_post_body($generationTwoPage, 'Generation 2 material update.')
        : null;
    $generationTwoUpdate = $pdo->query('SELECT * FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    $generationTwoUpdatePayload = is_array($generationTwoUpdate) ? json_decode((string)$generationTwoUpdate['payload_json'], true) : null;
    if (!is_array($generationTwoPage) || !is_array($generationTwoUpdate)
        || (int)$generationTwoUpdate['publication_generation'] !== 2
        || (string)($generationTwoUpdatePayload['type'] ?? '') !== 'Update'
        || (string)($generationTwoUpdatePayload['object']['id'] ?? '') !== $objectIdTwo
        || (string)($generationTwoUpdatePayload['object']['published'] ?? '') !== $generationTwoPublished
        || trim((string)((bms_activitypub_local_object_generation($postId, 1)['deleted_at'] ?? ''))) === '') {
        throw new RuntimeException('An edit after republish did not update generation 2 exclusively.');
    }

    bms_delete_content_file('published', (string)$republished['filename']);
    $trash = $pdo->query('SELECT * FROM ' . bms_table('trash') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    if (!is_array($trash)) {
        throw new RuntimeException('The federated fixture did not retain its Trash reference.');
    }
    $restored = bms_restore_trash_item((int)$trash['id']);
    if ((int)($restored['post_id'] ?? 0) !== $postId || (string)($restored['restored_status'] ?? '') !== 'published') {
        throw new RuntimeException('A federated restore did not reuse the true local object identity.');
    }
    $objectIdThree = bms_activitypub_generation_object_url($postId, 3);
    $generationThreeCreate = $pdo->query('SELECT * FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    $generationThreePayload = is_array($generationThreeCreate) ? json_decode((string)$generationThreeCreate['payload_json'], true) : null;
    if (!is_array($generationThreeCreate) || (int)$generationThreeCreate['publication_generation'] !== 3
        || (string)($generationThreePayload['type'] ?? '') !== 'Create'
        || (string)($generationThreePayload['object']['id'] ?? '') !== $objectIdThree
        || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = ' . $postId)->fetchColumn() !== 3) {
        throw new RuntimeException('A second Delete and republish cycle did not create generation 3.');
    }
    bms_delete_content_file('published', (string)$restored['filename']);
    $finalTrash = $pdo->query('SELECT * FROM ' . bms_table('trash') . ' WHERE post_id = ' . $postId . ' ORDER BY id DESC LIMIT 1')->fetch();
    $history = $pdo->query('SELECT publication_generation, object_uri, event_type, payload_json FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $postId . " AND status <> 'observed' ORDER BY id")->fetchAll();
    $historyCounts = [];
    foreach ($history as $historyEvent) {
        $historyGeneration = (int)($historyEvent['publication_generation'] ?? 0);
        $historyObjectUri = (string)($historyEvent['object_uri'] ?? '');
        $historyPayload = json_decode((string)($historyEvent['payload_json'] ?? ''), true);
        $expectedHistoryUri = bms_activitypub_generation_object_url($postId, $historyGeneration);
        if ($historyGeneration < 1 || $historyObjectUri !== $expectedHistoryUri
            || (string)($historyPayload['object']['id'] ?? '') !== $expectedHistoryUri) {
            throw new RuntimeException('Immutable ActivityPub history crossed publication generation identities.');
        }
        $historyKey = $historyGeneration . ':' . (string)$historyEvent['event_type'];
        $historyCounts[$historyKey] = ($historyCounts[$historyKey] ?? 0) + 1;
    }
    foreach ([1, 2, 3] as $historyGeneration) {
        if (($historyCounts[$historyGeneration . ':published'] ?? 0) !== 1
            || ($historyCounts[$historyGeneration . ':unpublished'] ?? 0) + ($historyCounts[$historyGeneration . ':deleted'] ?? 0) !== 1) {
            throw new RuntimeException('ActivityPub history did not preserve exactly one Create and one Delete for generation ' . $historyGeneration . '.');
        }
    }
    $eventsBeforePermanentDelete = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
    bms_delete_trash_item_permanently((int)$finalTrash['id']);
    $eventsAfterPermanentDelete = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
    $tombstone = bms_activitypub_local_object($postId);
    if ($eventsBeforePermanentDelete !== $eventsAfterPermanentDelete || !is_array($tombstone) || (string)$tombstone['object_uri'] !== $objectIdThree || trim((string)$tombstone['deleted_at']) === '') {
        throw new RuntimeException('Permanent deletion duplicated Delete or lost the durable tombstone.');
    }

    $scheduled = bms_database_content_page_for_status([
        'title' => 'Scheduled federation post', 'slug' => 'scheduled-federation-post', 'content_type' => 'stream', 'post_type' => 'stream',
        'date' => '2026-08-28', 'description' => '', 'category' => 'Stream', 'tags' => [], 'body' => 'Scheduled federation body.', 'front_matter' => [],
    ], 'scheduled', 'stream');
    $scheduledId = bms_upsert_database_content($scheduled, 'scheduled', 'scheduled-federation-post.md', 1);
    $beforeDue = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
    $pdo->prepare('UPDATE ' . bms_table('posts') . ' SET scheduled_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE) WHERE id = :id')->execute(['id' => $scheduledId]);
    bms_run_due_scheduled_posts(10);
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn() !== $beforeDue + 1) {
        throw new RuntimeException('Scheduled federation ran before due or failed to create exactly one Create when published.');
    }

    $eventsBeforeRemoteApi = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
    $tokenData = bms_api_create_token('Stage 4 publish token', ['status:read', 'stream:draft', 'stream:publish'], null, 1);
    $_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . (string)$tokenData['plain_token'];
    $token = bms_api_authenticate(['stream:draft', 'stream:publish']);
    $remotePost = bms_api_create_remote_stream_post([
        'content' => 'Remote API Stage 4 publication.',
        'status' => 'published',
        'slug' => 'remote-api-stage4-publication',
        'confirm_publish' => true,
    ], $token, 'published');
    if ((int)($remotePost['post_id'] ?? 0) < 1
        || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn() !== $eventsBeforeRemoteApi + 1) {
        throw new RuntimeException('A confirmed Remote API publication did not create exactly one durable Create.');
    }

    // Imports never federate by default (#64): an imported publication records
    // nothing and is stored withheld. Only the owner's opt-in for an import
    // records its publications, exactly one durable Create each.
    $eventsBeforeImport = (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
    $importItem = bms_import_make_item([
        'title' => 'Stage 4 imported publication',
        'slug' => 'stage4-imported-publication',
        'body' => 'Imported Stage 4 publication.',
        'status' => 'published',
        'content_type' => 'stream',
        'date' => '2026-08-28',
        'created_at' => '2026-08-28 04:00:00',
    ]);
    $importResult = bms_api_smoke_import([$importItem], 'published', true, 'skip');
    $withheld = $pdo->query('SELECT federation_withheld FROM ' . bms_table('posts') . " WHERE slug = 'stage4-imported-publication' LIMIT 1")->fetchColumn();
    if ((int)($importResult['published'] ?? 0) !== 1
        || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn() !== $eventsBeforeImport
        || (int)$withheld !== 1) {
        throw new RuntimeException('An imported publication federated, or was not withheld, without the owner opting in.');
    }
    $optedInItem = bms_import_make_item([
        'title' => 'Stage 4 opted-in import',
        'slug' => 'stage4-opted-in-import',
        'body' => 'Imported Stage 4 publication the owner chose to send.',
        'status' => 'published',
        'content_type' => 'stream',
        'date' => '2026-08-28',
        'created_at' => '2026-08-28 04:05:00',
    ]);
    $optedInResult = bms_api_smoke_import([$optedInItem], 'published', true, 'skip', true);
    if ((int)($optedInResult['published'] ?? 0) !== 1
        || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn() !== $eventsBeforeImport + 1) {
        throw new RuntimeException('An imported publication the owner opted in to did not create exactly one durable Create.');
    }

    $observed = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_publication_events') . ' (post_id, event_type, source, content_hash, state_json, status, created_at, processed_at) VALUES (NULL, \'historical\', \'stage2_fixture\', :hash, \'{}\', \'observed\', UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $observed->execute(['hash' => hash('sha256', 'historical-observed')]);
    $observedId = (int)$pdo->lastInsertId();

    $attemptsBeforeMissingKey = (int)$pdo->query("SELECT COALESCE(SUM(attempt_count), 0) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication'")->fetchColumn();
    $pdo->exec("UPDATE " . bms_table('activitypub_keys') . " SET status = 'retired' WHERE status = 'active'");
    $missingKey = bms_activitypub_run_publication_deliveries(20, null, $resolver);
    $attemptsAfterMissingKey = (int)$pdo->query("SELECT COALESCE(SUM(attempt_count), 0) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication'")->fetchColumn();
    if (!empty($missingKey['ok']) || $attemptsBeforeMissingKey !== $attemptsAfterMissingKey) {
        throw new RuntimeException('A missing signing key claimed publication work or created a scheduled hot loop.');
    }
    $pdo->prepare("UPDATE " . bms_table('activitypub_keys') . " SET status = 'active' WHERE id = :id")->execute(['id' => (int)$localKey['id']]);

    $signatureKinds = [];
    $transport = static function (array $target, array $options) use (&$signatureKinds): array {
        $headers = implode("\n", array_map('strval', (array)($options['headers'] ?? [])));
        $signatureKinds[] = str_contains(strtolower($headers), 'signature-input:') ? 'rfc9421' : 'legacy';
        return ['status' => 202, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
    };
    do {
        $result = bms_activitypub_run_publication_deliveries(20, $transport, $resolver);
    } while ((int)($result['count'] ?? 0) > 0);
    if (!in_array('legacy', $signatureKinds, true) || !in_array('rfc9421', $signatureKinds, true)) {
        throw new RuntimeException('Adaptive delivery did not exercise both legacy and RFC 9421 outbound signatures.');
    }
    if ((int)$pdo->query("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication' AND event_id IS NOT NULL AND status NOT IN ('delivered', 'superseded')")->fetchColumn() !== 0) {
        throw new RuntimeException('Bounded publication delivery did not complete every queued endpoint.');
    }
    // A Create or an Update of a post withdrawn since is superseded, never
    // sent, and every Delete is sent (Work 77B).
    $withdrawn = $pdo->query("SELECT d.status, e.event_type, COALESCE(lo.deleted_at, '') AS deleted_at, COALESCE(p.status, 'none') AS post_status FROM " . bms_table('activitypub_deliveries') . ' d INNER JOIN ' . bms_table('activitypub_publication_events') . ' e ON e.id = d.event_id LEFT JOIN ' . bms_table('activitypub_local_objects') . ' lo ON lo.object_uri = d.object_uri LEFT JOIN ' . bms_table('posts') . " p ON p.id = e.post_id WHERE d.delivery_type = 'publication'")->fetchAll();
    $sent = ['delivered' => 0, 'superseded' => 0];
    foreach ($withdrawn as $row) {
        $live = (string)$row['deleted_at'] === '' && (string)$row['post_status'] === 'published';
        $expected = $live || in_array((string)$row['event_type'], ['unpublished', 'deleted'], true) ? 'delivered' : 'superseded';
        if ((string)$row['status'] !== $expected) {
            throw new RuntimeException('A ' . $row['event_type'] . ' delivery of a ' . ($live ? 'live' : 'withdrawn') . ' publication is ' . $row['status'] . '.');
        }
        $sent[$expected]++;
    }
    if (min($sent) < 1) {
        throw new RuntimeException('The delivery fixture did not hold both a delivered and a superseded activity.');
    }
    if ((string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_publication_events') . ' WHERE id = ' . $observedId)->fetchColumn() !== 'observed') {
        throw new RuntimeException('The publication worker reactivated a historical observed event.');
    }
    $duplicateRun = bms_activitypub_run_publication_deliveries(20, $transport, $resolver);
    if ((int)($duplicateRun['count'] ?? 0) !== 0) {
        throw new RuntimeException('A duplicate worker run redelivered completed activities.');
    }

    $deliveryId = (int)$pdo->query("SELECT id FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication' AND status = 'delivered' ORDER BY id ASC LIMIT 1")->fetchColumn();
    $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'processing', last_attempt_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 16 MINUTE) WHERE id = :id")->execute(['id' => $deliveryId]);
    bms_activitypub_run_publication_deliveries(1, $transport, $resolver);
    if ((string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $deliveryId)->fetchColumn() !== 'delivered') {
        throw new RuntimeException('Stale processing work was not recovered safely.');
    }

    $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', available_at = UTC_TIMESTAMP(), attempt_count = 0 WHERE id = :id")->execute(['id' => $deliveryId]);
    $rateLimited = static fn(array $target, array $options): array => ['status' => 429, 'headers' => ['retry-after' => ['120']], 'body' => '', 'primary_ip' => '93.184.216.34'];
    bms_activitypub_run_publication_deliveries(1, $rateLimited, $resolver);
    $rateRow = $pdo->query('SELECT status, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), available_at) AS wait_seconds FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $deliveryId)->fetch();
    if (!is_array($rateRow) || (string)$rateRow['status'] !== 'retry' || (int)$rateRow['wait_seconds'] < 100) {
        throw new RuntimeException('HTTP 429 Retry-After was not retained as bounded retry work.');
    }
    $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET available_at = UTC_TIMESTAMP() WHERE id = :id")->execute(['id' => $deliveryId]);
    bms_activitypub_run_publication_deliveries(1, $transport, $resolver);

    foreach ([[503, 'retry'], [410, 'dead']] as [$statusCode, $expectedStatus]) {
        $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', available_at = UTC_TIMESTAMP(), attempt_count = 0 WHERE id = :id")->execute(['id' => $deliveryId]);
        $failureTransport = static fn(array $target, array $options): array => ['status' => $statusCode, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
        bms_activitypub_run_publication_deliveries(1, $failureTransport, $resolver);
        if ((string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $deliveryId)->fetchColumn() !== $expectedStatus) {
            throw new RuntimeException('Publication retry classification failed for HTTP ' . $statusCode . '.');
        }
    }
    if (!bms_activitypub_manual_retry_publication_delivery($deliveryId)) {
        throw new RuntimeException('A dead publication delivery could not be retried safely in place.');
    }
    bms_activitypub_run_publication_deliveries(1, $transport, $resolver);

    $privateDelivery = $pdo->prepare("SELECT id FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication' AND status = 'delivered' AND recipient_actor_ids_json = :actor_ids ORDER BY id ASC LIMIT 1");
    $privateDelivery->execute(['actor_ids' => json_encode([(int)$actorIds['three']])]);
    $privateDeliveryId = (int)$privateDelivery->fetchColumn();
    $pdo->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET inbox_url = :inbox, shared_inbox_url = NULL, expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE id = :id')->execute(['inbox' => 'https://127.0.0.1/private-inbox', 'id' => (int)$actorIds['three']]);
    $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', available_at = UTC_TIMESTAMP(), attempt_count = 0 WHERE id = :id")->execute(['id' => $privateDeliveryId]);
    $privateTransportCalls = 0;
    $mustNotConnect = static function (array $target, array $options) use (&$privateTransportCalls): array {
        $privateTransportCalls++;
        return ['status' => 202, 'headers' => [], 'body' => '', 'primary_ip' => '127.0.0.1'];
    };
    // The delivery follows the stored inbox, to a row of its own, and is
    // refused there before anything connects.
    bms_activitypub_run_publication_deliveries(1, $mustNotConnect, $resolver);
    bms_activitypub_run_publication_deliveries(1, $mustNotConnect, $resolver);
    $privateRows = $pdo->query('SELECT status, last_error FROM ' . bms_table('activitypub_deliveries') . " WHERE inbox_url = 'https://127.0.0.1/private-inbox'")->fetchAll();
    if ($privateTransportCalls !== 0 || count($privateRows) !== 1 || (string)$privateRows[0]['status'] !== 'retry') {
        throw new RuntimeException('A cached private-network inbox reached the outbound transport.');
    }
    $pdo->exec('DELETE FROM ' . bms_table('activitypub_deliveries') . " WHERE inbox_url = 'https://127.0.0.1/private-inbox'");
    $pdo->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET inbox_url = :inbox, expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE id = :id')->execute(['inbox' => 'https://93.184.216.34/inbox/three', 'id' => (int)$actorIds['three']]);
    $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', available_at = UTC_TIMESTAMP(), attempt_count = 0 WHERE id = :id")->execute(['id' => $privateDeliveryId]);
    $unreachable = static function (array $target, array $options): array {
        throw new BmsActivityPubSecurityException('The fixture inbox is unreachable.', 502);
    };
    bms_activitypub_run_publication_deliveries(1, $unreachable, $resolver);
    if ((string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $privateDeliveryId)->fetchColumn() !== 'retry') {
        throw new RuntimeException('An unreachable follower inbox was not retained for bounded retry.');
    }

    $pdo->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET shared_inbox_url = :shared_inbox, inbox_url = :inbox, document_json = JSON_SET(document_json, \'$.inbox\', :document_inbox), expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE id = :id')->execute([
        'shared_inbox' => 'https://93.184.216.34/inbox/one-new',
        'inbox' => 'https://93.184.216.34/inbox/one-new',
        'document_inbox' => 'https://93.184.216.34/inbox/one-new',
        'id' => (int)$actorIds['one'],
    ]);
    $scheduledPage = bms_activitypub_find_stream_post($scheduledId);
    bms_update_stream_post_body((array)$scheduledPage, 'Scheduled post changed after publication.');
    $latestEventId = (int)$pdo->query('SELECT id FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . $scheduledId . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    $latestDelivery = $pdo->query('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' WHERE event_id = ' . $latestEventId . ' ORDER BY id ASC LIMIT 1')->fetch();
    if (!is_array($latestDelivery)) {
        throw new RuntimeException('The actor inbox-change fixture did not create delivery work.');
    }
    bms_activitypub_reconcile_delivery_target($latestDelivery);
    if ((int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_deliveries') . ' WHERE event_id = ' . $latestEventId)->fetchColumn() !== 3) {
        throw new RuntimeException('An accepted follower inbox change was not split from its former shared inbox safely.');
    }

    $rfcDelivery = $pdo->query("SELECT * FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication' AND signature_mode = 'rfc9421' ORDER BY id DESC LIMIT 1")->fetch();
    if (is_array($rfcDelivery)) {
        $fallbackCalls = [];
        $fallbackTransport = static function (array $target, array $options) use (&$fallbackCalls): array {
            $headers = implode("\n", array_map('strval', (array)($options['headers'] ?? [])));
            $rfc = str_contains(strtolower($headers), 'signature-input:');
            $fallbackCalls[] = $rfc ? 'rfc9421' : 'legacy';
            return ['status' => $rfc ? 401 : 202, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
        };
        $fallbackResponse = bms_activitypub_deliver_publication_row($rfcDelivery, bms_activitypub_active_signing_key(true), $fallbackTransport, $resolver);
        if ((int)($fallbackResponse['status'] ?? 0) !== 202 || $fallbackCalls !== ['rfc9421', 'legacy']) {
            throw new RuntimeException('RFC 9421 authentication rejection did not receive one bounded legacy fallback.');
        }
    }
}

/**
 * Import $items as Admin → Import does: stored as a preview, then committed
 * by one step of the import's own loop. Returns the step's summary.
 *
 * @param list<BMS_ImportItem> $items
 */
function bms_api_smoke_import(array $items, string $targetStatus, bool $preserveDates, string $duplicatePolicy, bool $federate = false): array
{
    $writer = BMS_ImportPreviewWriter::begin('api-smoke-import.json', 'Generic JSON');
    $result = new BMS_ImportResult('Generic JSON', $writer);
    foreach ($items as $item) {
        $result->addItem($item);
    }
    $writer->finish($result);
    $preview = bms_import_preview_find($writer->token());
    if ($preview === null) {
        throw new RuntimeException('The import preview was not stored.');
    }
    $context = bms_import_commit_context($targetStatus, $preserveDates, $duplicatePolicy, 'remote', [], $federate, [(string)($preview['details']['earliest_published_at'] ?? '')], (int)$preview['id']);
    $step = bms_import_commit_step($preview, $context, 1, 0, microtime(true) + 60);
    bms_import_preview_delete($preview);
    return $step['summary'];
}

/**
 * Save a reply draft to $targetUri as Admin's composer does
 * (admin/quick-post.php): a Stream Post, saved with its reply target.
 *
 * @return array{post_id:int,slug:string,filename:string}
 */
function bms_api_smoke_reply_draft(string $targetUri, string $slug, string $title, string $body): array
{
    $page = bms_parse_markdown_string(bms_build_markdown_document([
        'title' => $title, 'slug' => $slug, 'status' => 'draft', 'content_type' => 'stream',
        'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [],
        'stream_created_at' => gmdate('Y-m-d H:i:s'),
    ], $body));
    $postId = bms_activitypub_save_owner_reply_post($page, 'drafts', $slug . '.md', bms_current_user_id(), $targetUri);
    return ['post_id' => $postId, 'slug' => $slug, 'filename' => $slug . '.md'];
}

function bms_api_smoke_verify_activitypub_stage5(): void
{
    $pdo = bms_db();
    // Use the normal database publication lifecycle for both generations.
    // Keep ActivityPub enabled: settings are cached for the whole PHP request.
    $postId = bms_upsert_database_content([
        'title' => 'Stage 5 target', 'slug' => 'stage-5-target', 'status' => 'published',
        'content_type' => 'stream', 'post_type' => 'stream', 'date' => '2026-08-31',
        'description' => '', 'category' => 'Stream', 'tags' => [], 'body' => 'Stage 5 local content.', 'front_matter' => [],
    ], 'published', 'stage-5-target.md', 1);
    $unpublished = bms_unpublish_file('stage-5-target.md');
    $republished = bms_publish_file((string)$unpublished['filename']);
    if ((int)($republished['post_id'] ?? 0) !== $postId || !bms_activitypub_enabled()) {
        throw new RuntimeException('The Stage 5 publication fixture lost its local identity or enabled inbox.');
    }
    $reactionPage = bms_find_database_content_by_slug_status('stage-5-target', 'published', 'stream');
    if (!is_array($reactionPage) || $postId < 1 || (int)($reactionPage['post_id'] ?? 0) !== $postId
        || ($reactionPage['content_storage'] ?? '') !== 'database' || array_key_exists('id', $reactionPage)) {
        throw new RuntimeException('The real database-prepared Stream page lost its post_id identity contract.');
    }
    $assertOwnerReactions = static function (int $likes, int $boosts) use ($postId): void {
        $public = bms_stream_like_status_for_slugs(['stage-5-target'])['stage-5-target'];
        if ($public['count'] !== $likes + 1 || bms_stream_like_count_for_slug('stage-5-target') !== $likes + 1
            || array_keys($public) !== ['slug', 'liked', 'count', 'label', 'comments']) {
            throw new RuntimeException('Public Like totals disagree with the local plus remote lifecycle or expose extra data.');
        }
        // Re-enter the same lookup/conversion boundary used by public rendering.
        $page = bms_find_database_content_by_slug_status('stage-5-target', 'published', 'stream');
        if (!is_array($page) || (int)($page['post_id'] ?? 0) !== $postId) {
            throw new RuntimeException('Owner reactions did not receive the real prepared local post.');
        }
        $actor = ['name' => 'Alpha Remote', 'handle' => '@alpha@93.184.216.34'];
        $expected = $likes || $boosts ? ['likes' => $likes ? [$actor] : [], 'boosts' => $boosts ? [$actor] : []] : [];
        $session = $_SESSION ?? [];
        try {
            $_SESSION['bms_logged_in'] = true;
            $_SESSION['bms_user_id'] = 1;
            $_SESSION['bms_install'] = bms_session_install_fingerprint();
            if (bms_activitypub_post_reactions_view_data($page) !== $expected) {
                throw new RuntimeException('Real prepared-page owner reactions do not match the incoming lifecycle.');
            }
            $html = bms_render_stream_single($page);
            $hasSection = preg_match('/<section\b[^>]*aria-labelledby="remote-reactions-title"[^>]*>(.*?)<\/section>/s', $html, $section) === 1;
            if ($hasSection !== ($expected !== []) || !str_contains($html, 'Stage 5 local content.')) {
                throw new RuntimeException('Real Stream single rendering lost the local post or owner reaction section.');
            }
            if ($hasSection && (str_contains($section[1], '<h3>Likes</h3>') !== ($likes === 1)
                || str_contains($section[1], '<h3>Boosts</h3>') !== ($boosts === 1)
                || substr_count($section[1], '<strong>Alpha Remote</strong>') !== $likes + $boosts
                || substr_count($section[1], '<bdi>@alpha@93.184.216.34</bdi>') !== $likes + $boosts)) {
                throw new RuntimeException('Real owner single rendering duplicated or mislabeled the incoming actor.');
            }
        } finally {
            $_SESSION = $session;
        }
    };
    $retiredUri = bms_activitypub_object_url($postId);
    $currentUri = bms_activitypub_generation_object_url($postId, 2);
    $retiredGeneration = bms_activitypub_local_object_generation($postId, 1);
    $currentGeneration = bms_activitypub_current_local_generation_for_post($postId);
    if (!is_array($retiredGeneration) || (string)$retiredGeneration['object_uri'] !== $retiredUri
        || trim((string)($retiredGeneration['deleted_at'] ?? '')) === ''
        || !is_array($currentGeneration) || (int)$currentGeneration['publication_generation'] !== 2
        || (string)$currentGeneration['object_uri'] !== $currentUri
        || trim((string)($currentGeneration['deleted_at'] ?? '')) !== '') {
        throw new RuntimeException('The normal publication lifecycle did not prepare retired and current Stage 5 generations.');
    }

    $commentInsert = $pdo->prepare("INSERT INTO " . bms_table('comments') . " (post_slug, post_id, user_id, parent_id, body, status, ip_hash, user_agent_hash, created_at, updated_at, approved_at) VALUES ('stage-5-target', :post_id, 1, NULL, 'Local comment remains local.', 'approved', :ip_hash, :ua_hash, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $commentInsert->execute(['post_id' => $postId, 'ip_hash' => hash('sha256', 'stage5-ip'), 'ua_hash' => hash('sha256', 'stage5-ua')]);
    $commentInsert->execute(['post_id' => $postId, 'ip_hash' => hash('sha256', 'stage5-second'), 'ua_hash' => hash('sha256', 'stage5-second-ua')]);
    bms_stream_register_like('stage-5-target');
    $localCommentCount = bms_public_interaction_counts_for_slug('stage-5-target')['comments'];
    $localLikeCount = bms_stream_like_count_for_slug('stage-5-target');

    $actors = [];
    foreach (['alpha', 'beta'] as $name) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $private = '';
        if ($key === false || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('The Stage 5 actor key could not be generated.');
        }
        $details = openssl_pkey_get_details($key);
        $uri = 'https://93.184.216.34/actors/' . $name;
        $actors[$name] = [
            'uri' => $uri, 'key_id' => $uri . '#main-key', 'private' => $private,
            'document' => [
                'id' => $uri, 'type' => 'Person', 'preferredUsername' => $name,
                'name' => ucfirst($name) . ' Remote', 'inbox' => 'https://93.184.216.34/inbox/' . $name,
                'publicKey' => ['id' => $uri . '#main-key', 'owner' => $uri, 'publicKeyPem' => is_array($details) ? (string)$details['key'] : ''],
            ],
        ];
    }
    $fetcher = static function (string $url) use (&$actors): array {
        foreach ($actors as $actor) {
            if ($url === $actor['uri']) {
                return ['document' => $actor['document'], 'url' => $url];
            }
        }
        throw new RuntimeException('Unexpected Stage 5 actor fetch.');
    };
    $resolver = static fn(string $host): array => ['93.184.216.34'];
    $clock = time();
    $send = static function (array $activity, string $actorName = 'alpha') use (&$clock, &$actors, $fetcher, $resolver): array {
        $clock++;
        $actor = $actors[$actorName];
        return bms_activitypub_receive_inbox(
            bms_api_smoke_signed_activity_request($activity, (string)$actor['key_id'], (string)$actor['private'], $clock),
            $fetcher,
            $resolver,
            $clock
        );
    };
    $alphaUri = (string)$actors['alpha']['uri'];
    $betaUri = (string)$actors['beta']['uri'];
    $assertPublicComments = static function (int $expected): void {
        $view = bms_comments_view_data('stage-5-target');
        $page = bms_find_database_content_by_slug_status('stage-5-target', 'published', 'stream');
        $card = bms_stream_card_view_data($page, true);
        $status = bms_stream_like_status_for_slugs(['stage-5-target']);
        if ($view['count'] !== $expected || count($view['comments']) !== $expected
            || bms_public_interaction_counts_for_slug('stage-5-target')['comments'] !== $expected
            || $card['comments']['count'] !== $expected || $status['stage-5-target']['comments'] !== $expected) {
            throw new RuntimeException('Stream, permalink, Conversation and asynchronous public counts disagree.');
        }
        $markup = bms_render_comments_panel('stage-5-target');
        if (!str_contains($markup, 'data-public-comment-count="' . $expected . '"')) {
            throw new RuntimeException('Rendered comments lost the synchronization contract.');
        }
    };
    $replyUri = $alphaUri . '/notes/reply-1';
    $reply = [
        'id' => $alphaUri . '/activities/create-reply-1', 'type' => 'Create', 'actor' => $alphaUri,
        'object' => [
            'id' => $replyUri, 'type' => 'Note', 'attributedTo' => $alphaUri, 'inReplyTo' => $currentUri, 'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'published' => gmdate(DATE_ATOM, $clock),
            'content' => '<p>Hello <strong>federation</strong>.</p><script>alert(1)</script><p><a href="javascript:alert(1)" onclick="evil()">bad</a> <a href="https://remote.example/safe">safe</a></p>',
        ],
    ];
    $created = $send($reply);
    if (($created['result_code'] ?? '') !== 'reply_pending') {
        throw new RuntimeException('A valid current-generation remote reply did not enter moderation.');
    }
    $storedReply = bms_activitypub_remote_reply_by_uri($replyUri);
    if (!is_array($storedReply) || (int)$storedReply['target_publication_generation'] !== 2
        || str_contains((string)$storedReply['content_html'], '<script')
        || str_contains((string)$storedReply['content_html'], 'javascript:')
        || str_contains((string)$storedReply['content_html'], 'onclick')
        || !str_contains((string)$storedReply['content_html'], 'https://remote.example/safe')) {
        throw new RuntimeException('Remote reply identity, generation binding, or HTML sanitization failed.');
    }
    $assertPublicComments(2); // Pending remote replies never count.
    bms_activitypub_moderate_remote_reply((int)$storedReply['id'], 'approve', 1);
    $assertPublicComments(3);
    $presented = bms_comments_view_data('stage-5-target');
    if ($localCommentCount !== 2 || (int)$presented['count'] !== 3
        || count(array_filter((array)$presented['comments'], static fn(array $item): bool => ($item['source'] ?? '') === 'activitypub')) !== 1) {
        throw new RuntimeException('Approved remote replies were not presented beside, but separate from, local comments.');
    }

    $remoteMetadata = array_values(array_filter($presented['comments'], static fn(array $item): bool => $item['source'] === 'activitypub'))[0];
    if ($remoteMetadata['identity'] !== '@alpha@93.184.216.34'
        || !str_contains($remoteMetadata['datetime'], 'T') || !str_contains($remoteMetadata['datetime'], '+00:00')
        || preg_match('/^\d{4}-\d{2}-\d{2} /', $remoteMetadata['date_label']) === 1
        || isset($remoteMetadata['raw']['visibility_receipt'])) {
        throw new RuntimeException('Public comment metadata lost identity, human/machine dates, or receipt privacy.');
    }
    $privateReply = $reply;
    $privateReply['id'] = $alphaUri . '/activities/private-reply';
    $privateReply['object']['id'] = $alphaUri . '/notes/private-reply';
    $privateReply['object']['to'] = [bms_activitypub_actor_url()];
    $send($privateReply);
    $privateStored = bms_activitypub_remote_reply_by_uri($privateReply['object']['id']);
    bms_activitypub_moderate_remote_reply((int)$privateStored['id'], 'approve', 1);
    $assertPublicComments(3); // Moderator approval cannot make a private Note public.

    $nestedUri = $alphaUri . '/notes/reply-2';
    $nested = ['id' => $alphaUri . '/activities/create-reply-2', 'type' => 'Create', 'actor' => $alphaUri, 'object' => ['id' => $nestedUri, 'type' => 'Note', 'attributedTo' => $alphaUri, 'inReplyTo' => $replyUri, 'content' => '<p>Nested reply.</p>']];
    if (($send($nested)['result_code'] ?? '') !== 'reply_pending') {
        throw new RuntimeException('A nested reply did not inherit the exact root publication generation.');
    }
    $nestedStored = bms_activitypub_remote_reply_by_uri($nestedUri);
    if (!is_array($nestedStored) || (int)$nestedStored['parent_reply_id'] !== (int)$storedReply['id'] || (int)$nestedStored['target_publication_generation'] !== 2) {
        throw new RuntimeException('Nested reply identity was not preserved.');
    }

    $freshDuplicate = $reply;
    if (($send($freshDuplicate)['result_code'] ?? '') !== 'duplicate_activity') {
        throw new RuntimeException('Duplicate Create activity URI was not idempotent.');
    }
    $changedCreate = $reply;
    $changedCreate['id'] = $alphaUri . '/activities/create-reply-1-alias';
    if (($send($changedCreate)['result_code'] ?? '') !== 'reply_duplicate_object') {
        throw new RuntimeException('A changed Create URI bypassed remote object idempotency.');
    }

    $retiredReplyUri = $alphaUri . '/notes/retired-reply';
    $retiredReply = ['id' => $alphaUri . '/activities/create-retired-reply', 'type' => 'Create', 'actor' => $alphaUri, 'object' => ['id' => $retiredReplyUri, 'type' => 'Note', 'attributedTo' => $alphaUri, 'inReplyTo' => $retiredUri, 'content' => '<p>Retired generation reply.</p>']];
    if (($send($retiredReply)['result_code'] ?? '') !== 'reply_target_retired') {
        throw new RuntimeException('A reply to a retired generation was not deliberately retained as non-visible.');
    }
    $retiredStored = bms_activitypub_remote_reply_by_uri($retiredReplyUri);
    if (!is_array($retiredStored) || (int)$retiredStored['target_publication_generation'] !== 1 || (string)$retiredStored['moderation_state'] !== 'target_retired') {
        throw new RuntimeException('A retired-generation reply migrated or became visible.');
    }
    $unknown = ['id' => $alphaUri . '/activities/create-unknown', 'type' => 'Create', 'actor' => $alphaUri, 'object' => ['id' => $alphaUri . '/notes/unknown', 'type' => 'Note', 'attributedTo' => $alphaUri, 'inReplyTo' => bms_activitypub_generation_object_url(9999, 9), 'content' => '<p>Unknown.</p>']];
    if (($send($unknown)['result_code'] ?? '') !== 'reply_unknown_target') {
        throw new RuntimeException('A reply to an unknown local object was not ignored.');
    }

    $update = ['id' => $alphaUri . '/activities/update-reply-1', 'type' => 'Update', 'actor' => $alphaUri, 'object' => ['id' => $replyUri, 'type' => 'Note', 'attributedTo' => $alphaUri, 'inReplyTo' => $currentUri, 'to' => ['https://www.w3.org/ns/activitystreams#Public'], 'updated' => gmdate(DATE_ATOM, $clock), 'content' => '<p>Updated reply text.</p>']];
    if (($send($update)['result_code'] ?? '') !== 'reply_updated') {
        throw new RuntimeException('The owning actor could not update its accepted remote reply.');
    }
    $updatedStored = bms_activitypub_remote_reply_by_uri($replyUri);
    if (!is_array($updatedStored) || (string)$updatedStored['moderation_state'] !== 'pending' || !str_contains((string)$updatedStored['content_text'], 'Updated reply text')) {
        throw new RuntimeException('An approved remote reply that changed did not wait for approval again, or lost its sanitized content.');
    }
    $assertPublicComments(2);
    bms_activitypub_moderate_remote_reply((int)$updatedStored['id'], 'approve', 1);
    $assertPublicComments(3);
    $privateUpdate = $update;
    $privateUpdate['id'] = $alphaUri . '/activities/restrict-reply';
    $privateUpdate['object']['to'] = [$alphaUri . '/followers'];
    $send($privateUpdate);
    $assertPublicComments(2);
    $restorePublic = $update;
    $restorePublic['id'] = $alphaUri . '/activities/restore-public-reply';
    $send($restorePublic);
    $assertPublicComments(2);
    bms_activitypub_moderate_remote_reply((int)$updatedStored['id'], 'approve', 1);
    $assertPublicComments(3);
    $wrongUpdate = $update;
    $wrongUpdate['id'] = $betaUri . '/activities/wrong-update';
    $wrongUpdate['actor'] = $betaUri;
    $wrongUpdate['object']['attributedTo'] = $betaUri;
    bms_api_smoke_expect_security_exception(403, static fn() => $send($wrongUpdate, 'beta'));

    $wrongDelete = ['id' => $betaUri . '/activities/wrong-delete', 'type' => 'Delete', 'actor' => $betaUri, 'object' => $replyUri];
    bms_api_smoke_expect_security_exception(403, static fn() => $send($wrongDelete, 'beta'));
    $delete = ['id' => $alphaUri . '/activities/delete-reply-1', 'type' => 'Delete', 'actor' => $alphaUri, 'object' => $replyUri];
    if (($send($delete)['result_code'] ?? '') !== 'reply_deleted') {
        throw new RuntimeException('The owning actor could not delete its remote reply.');
    }
    $assertPublicComments(2);
    $afterDelete = $update;
    $afterDelete['id'] = $alphaUri . '/activities/update-after-delete';
    if (($send($afterDelete)['result_code'] ?? '') !== 'reply_update_after_delete') {
        throw new RuntimeException('Update after Delete was not rejected without resurrection.');
    }
    if ((string)bms_activitypub_remote_reply_by_uri($replyUri)['lifecycle_state'] !== 'deleted') {
        throw new RuntimeException('A deleted remote reply lost its tombstone state.');
    }

    // Active reactions of one type, as the owner's view of the post reads them.
    $reactions = static fn(string $type): int => count(array_filter(bms_activitypub_post_reaction_rows($postId, 2), static fn(array $row): bool => $row['interaction_type'] === $type));
    $assertOwnerReactions(0, 0);
    $like1 = ['id' => $alphaUri . '/activities/like-1', 'type' => 'Like', 'actor' => $alphaUri, 'object' => $currentUri];
    if (($send($like1)['result_code'] ?? '') !== 'like_recorded') {
        throw new RuntimeException('A valid inbound Like was not recorded.');
    }
    $likeDuplicate = $like1;
    $likeDuplicate['id'] = $alphaUri . '/activities/like-duplicate';
    if (($send($likeDuplicate)['result_code'] ?? '') !== 'like_duplicate' || $reactions('Like') !== 1) {
        throw new RuntimeException('A duplicate semantic Like created duplicate visible state.');
    }
    if (!(count(bms_activitypub_post_reaction_rows($postId, 2)) === 1 && bms_activitypub_post_reaction_rows($postId, 1) === [])) {
        throw new RuntimeException('Owner reaction presentation failed its generation, duplicate, or Undo check.');
    }
    $assertOwnerReactions(1, 0);
    $wrongUndoLike = ['id' => $betaUri . '/activities/undo-like-wrong', 'type' => 'Undo', 'actor' => $betaUri, 'object' => ['id' => $like1['id'], 'type' => 'Like', 'actor' => $betaUri, 'object' => $currentUri]];
    bms_api_smoke_expect_security_exception(403, static fn() => $send($wrongUndoLike, 'beta'));
    $undoLike = ['id' => $alphaUri . '/activities/undo-like-1', 'type' => 'Undo', 'actor' => $alphaUri, 'object' => $like1];
    if (($send($undoLike)['result_code'] ?? '') !== 'like_undone' || $reactions('Like') !== 0) {
        throw new RuntimeException('Undo Like did not remove only the exact owning interaction.');
    }
    if (!(bms_activitypub_post_reaction_rows($postId, 2) === [])) {
        throw new RuntimeException('Owner reaction presentation failed its generation, duplicate, or Undo check.');
    }
    $assertOwnerReactions(0, 0);
    $likeAgain = $like1;
    $likeAgain['id'] = $alphaUri . '/activities/like-again';
    if (($send($likeAgain)['result_code'] ?? '') !== 'like_recorded' || $reactions('Like') !== 1) {
        throw new RuntimeException('A new Like after Undo did not create one current interaction.');
    }
    $undoDuplicate = ['id' => $alphaUri . '/activities/undo-like-duplicate', 'type' => 'Undo', 'actor' => $alphaUri, 'object' => $likeDuplicate];
    if (($send($undoDuplicate)['result_code'] ?? '') !== 'like_undo_inactive' || $reactions('Like') !== 1) {
        throw new RuntimeException('Undo of a duplicate activity removed a different current Like.');
    }

    $announce = ['id' => $alphaUri . '/activities/announce-1', 'type' => 'Announce', 'actor' => $alphaUri, 'object' => $currentUri];
    if (($send($announce)['result_code'] ?? '') !== 'announce_recorded') {
        throw new RuntimeException('A valid Announce was not recorded.');
    }
    $announceDuplicate = $announce;
    $announceDuplicate['id'] = $alphaUri . '/activities/announce-duplicate';
    if (($send($announceDuplicate)['result_code'] ?? '') !== 'announce_duplicate') {
        throw new RuntimeException('A duplicate Announce was not idempotent.');
    }
    if (!(count(bms_activitypub_post_reaction_presentation(bms_activitypub_post_reaction_rows($postId, 2))['likes']) === 1 && count(bms_activitypub_post_reaction_presentation(bms_activitypub_post_reaction_rows($postId, 2))['boosts']) === 1)) {
        throw new RuntimeException('Owner reaction presentation failed its generation, duplicate, or Undo check.');
    }
    $assertOwnerReactions(1, 1);
    $undoCurrentLike = ['id' => $alphaUri . '/activities/undo-like-again', 'type' => 'Undo', 'actor' => $alphaUri, 'object' => $likeAgain];
    if (($send($undoCurrentLike)['result_code'] ?? '') !== 'like_undone') {
        throw new RuntimeException('The owner presentation fixture could not undo its current Like.');
    }
    $assertOwnerReactions(0, 1);
    $undoAnnounce = ['id' => $alphaUri . '/activities/undo-announce-1', 'type' => 'Undo', 'actor' => $alphaUri, 'object' => $announce];
    if (($send($undoAnnounce)['result_code'] ?? '') !== 'announce_undone' || $reactions('Announce') !== 0) {
        throw new RuntimeException('Undo Announce did not remove the exact owning interaction.');
    }

    $assertOwnerReactions(0, 0);
    // Restore one current Like for the remaining retired-target and access checks.
    $restoredLike = $like1;
    $restoredLike['id'] = $alphaUri . '/activities/like-restored';
    if (($send($restoredLike)['result_code'] ?? '') !== 'like_recorded') {
        throw new RuntimeException('The remaining owner access fixture could not restore its Like.');
    }
    if (!(count(bms_activitypub_post_reaction_rows($postId, 2)) === 1 && bms_activitypub_post_reaction_presentation(bms_activitypub_post_reaction_rows($postId, 2))['boosts'] === [])) {
        throw new RuntimeException('Owner reaction presentation failed its generation, duplicate, or Undo check.');
    }
    $assertOwnerReactions(1, 0);
    $retiredLike = ['id' => $alphaUri . '/activities/like-retired', 'type' => 'Like', 'actor' => $alphaUri, 'object' => $retiredUri];
    if (($send($retiredLike)['result_code'] ?? '') !== 'like_target_retired') {
        throw new RuntimeException('A Like against a retired generation was not isolated.');
    }
    $retiredInteraction = $pdo->query("SELECT * FROM " . bms_table('activitypub_remote_interactions') . " WHERE current_activity_uri = " . $pdo->quote($retiredLike['id']))->fetch();
    if (!is_array($retiredInteraction) || (int)$retiredInteraction['target_publication_generation'] !== 1 || (string)$retiredInteraction['state'] !== 'target_retired') {
        throw new RuntimeException('A retired-generation interaction migrated to the current generation.');
    }

    $retiredAnnounce = ['id' => $betaUri . '/activities/announce-retired', 'type' => 'Announce', 'actor' => $betaUri, 'object' => $retiredUri];
    if (($send($retiredAnnounce, 'beta')['result_code'] ?? '') !== 'announce_target_retired') {
        throw new RuntimeException('The retired-generation Boost fixture was not isolated.');
    }
    $assertOwnerReactions(1, 0);

    $malformed = ['id' => $alphaUri . '/activities/malformed-create', 'type' => 'Create', 'actor' => $alphaUri, 'object' => $alphaUri . '/notes/not-embedded'];
    bms_api_smoke_expect_security_exception(400, static fn() => $send($malformed));
    bms_activitypub_block_actor($betaUri, 'Stage 5 blocked actor fixture.');
    $blockedLike = ['id' => $betaUri . '/activities/blocked-like', 'type' => 'Like', 'actor' => $betaUri, 'object' => $currentUri];
    if (($send($blockedLike, 'beta')['result_code'] ?? '') !== 'blocked_actor') {
        throw new RuntimeException('A blocked actor was able to create a Stage 5 interaction.');
    }
    $pdo->prepare('INSERT INTO ' . bms_table('activitypub_blocks') . " (block_type, block_value, reason, created_at, updated_at) VALUES ('domain', 'blocked.example', '', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute();
    if (!bms_activitypub_actor_is_blocked('https://blocked.example/users/test')) {
        throw new RuntimeException('A blocked domain did not apply across Stage 5 activity types.');
    }

    $rateCount = $pdo->prepare("SELECT COUNT(*) FROM " . bms_table('activitypub_inbox_receipts') . " WHERE actor_uri = :actor_uri AND activity_type = 'Create' AND received_at >= DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)");
    $rateCount->execute(['actor_uri' => $alphaUri]);
    $createCount = (int)$rateCount->fetchColumn();
    // Each Create from alpha that stored a receipt holds its place under the
    // limit, and the refused and failed ones gave theirs back, so exactly
    // the rest of the 30 places are left.
    for ($index = $createCount; $index < 30; $index++) {
        bms_activitypub_enforce_stage5_rate_limit($alphaUri, 'Create');
    }
    bms_api_smoke_expect_security_exception(429, static fn() => bms_activitypub_enforce_stage5_rate_limit($alphaUri, 'Create'));
    bms_api_smoke_expect_security_exception(429, static fn() => bms_activitypub_enforce_stage5_rate_limit(strtoupper($alphaUri), 'Create'));
    if (bms_activitypub_enforce_stage5_rate_limit($alphaUri, 'Like') < 1 || bms_activitypub_enforce_stage5_rate_limit($betaUri, 'Create') < 1 || bms_activitypub_enforce_stage5_rate_limit($alphaUri, 'Follow') !== 0) {
        throw new RuntimeException('The inbound activity limit did not count each actor and type on its own.');
    }

    $replayActivity = ['id' => $alphaUri . '/activities/replay-check', 'type' => 'Like', 'actor' => $alphaUri, 'object' => $currentUri];
    $clock++;
    $replayRequest = bms_api_smoke_signed_activity_request($replayActivity, (string)$actors['alpha']['key_id'], (string)$actors['alpha']['private'], $clock);
    bms_activitypub_receive_inbox($replayRequest, $fetcher, $resolver, $clock);
    bms_api_smoke_expect_security_exception(409, static fn() => bms_activitypub_receive_inbox($replayRequest, $fetcher, $resolver, $clock));

    if (bms_public_interaction_counts_for_slug('stage-5-target')['comments'] !== $localCommentCount || bms_stream_like_count_for_slug('stage-5-target') !== $localLikeCount + 1) {
        throw new RuntimeException('Stage 5 changed local comments or anonymous local likes.');
    }
    $savedSession = $_SESSION ?? [];
    try {
        $_SESSION['bms_logged_in'] = true;
        $_SESSION['bms_user_id'] = 1;
        $_SESSION['bms_install'] = bms_session_install_fingerprint();
        if (bms_activitypub_post_reactions_view_data($reactionPage) === []) {
            throw new RuntimeException('The owner cannot see current incoming reactions.');
        }
        bms_set_static_site_export_rendering(true);
        if (bms_activitypub_post_reactions_view_data($reactionPage) !== []
            || str_contains(bms_render_stream_single($reactionPage), 'remote-reactions-title')) {
            throw new RuntimeException('Static export exposes owner reactions.');
        }
        bms_set_static_site_export_rendering(false);
        $previewShows = bms_with_public_preview_mode(static fn(): bool => bms_activitypub_post_reactions_view_data($reactionPage) !== []
            || str_contains(bms_render_stream_single($reactionPage), 'remote-reactions-title'));
        if ($previewShows) {
            throw new RuntimeException('Preview exposes owner reactions.');
        }
        $_SESSION = [];
        if (bms_activitypub_post_reactions_view_data($reactionPage) !== []
            || str_contains(bms_render_stream_single($reactionPage), 'remote-reactions-title')) {
            throw new RuntimeException('An anonymous visitor can see owner reactions.');
        }
        $pdo->exec("UPDATE " . bms_table('users') . " SET role = 'commenter' WHERE id = 1");
        $_SESSION['bms_logged_in'] = true;
        $_SESSION['bms_user_id'] = 1;
        $_SESSION['bms_install'] = bms_session_install_fingerprint();
        if (bms_activitypub_post_reactions_view_data($reactionPage) !== []
            || str_contains(bms_render_stream_single($reactionPage), 'remote-reactions-title')) {
            throw new RuntimeException('A Commenter can see owner reactions.');
        }
    } finally {
        $pdo->exec("UPDATE " . bms_table('users') . " SET role = 'admin' WHERE id = 1");
        $_SESSION = $savedSession;
        bms_set_static_site_export_rendering(false);
    }
    $pdo->prepare('INSERT INTO ' . bms_table('activitypub_blocks') . " (block_type, block_value, reason, created_at, updated_at) VALUES ('domain', :domain, '', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute(['domain' => bms_activitypub_actor_domain($alphaUri)]);
    if (bms_activitypub_post_reaction_rows($postId, 2) !== [] || bms_stream_like_count_for_slug('stage-5-target') !== $localLikeCount) {
        throw new RuntimeException('A blocked domain remains visible in owner reactions.');
    }
}

function bms_api_smoke_verify_activitypub_stage6(): void
{
    $pdo = bms_db();
    bms_activitypub_create_signing_key();
    $resolver = static fn(string $host): array => ['93.184.216.34'];
    $actors = [];
    foreach (['owner-target', 'wrong-actor', 'failed-target'] as $name) {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $private = '';
        if ($key === false || !openssl_pkey_export($key, $private)) {
            throw new RuntimeException('The Stage 6 actor key could not be generated.');
        }
        $details = openssl_pkey_get_details($key);
        $uri = 'https://93.184.216.34/actors/' . $name;
        $actors[$name] = [
            'uri' => $uri,
            'key_id' => $uri . '#main-key',
            'private' => $private,
            'document' => [
                'id' => $uri, 'type' => 'Person', 'preferredUsername' => $name,
                'name' => ucfirst($name), 'inbox' => 'https://93.184.216.34/inbox/' . $name,
                'icon' => ['type' => 'Image', 'url' => 'https://93.184.216.34/media/' . $name . '.jpg'],
                'publicKey' => ['id' => $uri . '#main-key', 'owner' => $uri, 'publicKeyPem' => is_array($details) ? (string)$details['key'] : ''],
            ],
        ];
    }
    $noteUri = 'https://93.184.216.34/notes/stage-6';
    $remoteNote = [
        'id' => $noteUri, 'type' => 'Note', 'attributedTo' => $actors['owner-target']['uri'],
        'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        'url' => 'https://93.184.216.34/@owner-target/stage-6',
        'published' => '2026-08-31T12:00:00Z',
        'content' => '<p>Stage 6 remote Note.</p><script>alert(1)</script>',
        'attachment' => [
            ['type' => 'Image', 'mediaType' => 'image/jpeg', 'url' => 'https://93.184.216.34/media/stage-6.jpg', 'name' => 'Stage 6 safe alt text.'],
            ['type' => 'Image', 'mediaType' => 'image/svg+xml', 'url' => 'https://93.184.216.34/media/active.svg', 'name' => 'Rejected active media.'],
        ],
    ];
    $fetchCounts = [];
    $fetcher = static function (string $url) use (&$actors, &$remoteNote, &$fetchCounts, $noteUri): array {
        $fetchCounts[$url] = (int)($fetchCounts[$url] ?? 0) + 1;
        foreach ($actors as $actor) {
            if ($url === $actor['uri']) {
                return ['document' => $actor['document'], 'url' => $url];
            }
        }
        if ($url === $noteUri) {
            return ['document' => $remoteNote, 'url' => $url];
        }
        throw new RuntimeException('Unexpected Stage 6 fetch.');
    };

    $webfingerFetcher = static function (string $url, string $resource) use (&$actors): array {
        if ($resource !== 'acct:owner-target@remote.example'
            || !str_starts_with($url, 'https://remote.example/.well-known/webfinger?resource=')) {
            throw new RuntimeException('Unexpected Stage 6 WebFinger request.');
        }
        return [
            'subject' => $resource,
            'links' => [[
                'rel' => 'self',
                'type' => 'application/activity+json',
                'href' => (string)$actors['owner-target']['uri'],
            ]],
        ];
    };

    $follow = bms_activitypub_follow_remote_actor('@owner-target@remote.example', $fetcher, $resolver, $webfingerFetcher);
    if (!empty($follow['duplicate']) || (string)($follow['following']['state'] ?? '') !== 'pending' || (int)($follow['delivery_id'] ?? 0) < 1) {
        throw new RuntimeException('Handle-based outbound Follow did not create one pending durable relationship.');
    }
    $duplicateFollow = bms_activitypub_follow_remote_actor('https://remote.example/@owner-target', $fetcher, $resolver, $webfingerFetcher);
    if (empty($duplicateFollow['duplicate']) || (int)$pdo->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_follow_log'))->fetchColumn() !== 1) {
        throw new RuntimeException('A profile URL did not resolve to the existing canonical Following relationship.');
    }
    try {
        bms_activitypub_follow_remote_actor('https://127.0.0.1/actor', $fetcher, static fn(string $host): array => ['127.0.0.1']);
        throw new RuntimeException('An owner Follow bypassed SSRF destination checks.');
    } catch (BmsActivityPubSecurityException $e) {
        if ($e->httpStatus() !== 400) {
            throw $e;
        }
    }

    $clock = time();
    $send = static function (array $activity, string $name) use (&$clock, &$actors, $fetcher, $resolver): array {
        $clock++;
        $actor = $actors[$name];
        return bms_activitypub_receive_inbox(
            bms_api_smoke_signed_activity_request($activity, (string)$actor['key_id'], (string)$actor['private'], $clock),
            $fetcher,
            $resolver,
            $clock
        );
    };
    $followUri = (string)$follow['following']['follow_activity_uri'];
    $wrongAccept = ['id' => $actors['wrong-actor']['uri'] . '/activities/accept-wrong', 'type' => 'Accept', 'actor' => $actors['wrong-actor']['uri'], 'object' => $followUri];
    if (($send($wrongAccept, 'wrong-actor')['result_code'] ?? '') !== 'response_unmatched'
        || (string)$pdo->query('SELECT state FROM ' . bms_table('activitypub_following'))->fetchColumn() !== 'pending') {
        throw new RuntimeException('A wrong-actor Accept changed Following state.');
    }
    $wrongReject = ['id' => $actors['wrong-actor']['uri'] . '/activities/reject-wrong', 'type' => 'Reject', 'actor' => $actors['wrong-actor']['uri'], 'object' => $followUri];
    if (($send($wrongReject, 'wrong-actor')['result_code'] ?? '') !== 'response_unmatched'
        || (string)$pdo->query('SELECT state FROM ' . bms_table('activitypub_following'))->fetchColumn() !== 'pending') {
        throw new RuntimeException('A wrong-actor Reject changed Following state.');
    }
    $reject = ['id' => $actors['owner-target']['uri'] . '/activities/reject', 'type' => 'Reject', 'actor' => $actors['owner-target']['uri'], 'object' => $followUri];
    if (($send($reject, 'owner-target')['result_code'] ?? '') !== 'following_rejected'
        || (string)$pdo->query('SELECT state FROM ' . bms_table('activitypub_following'))->fetchColumn() !== 'rejected') {
        throw new RuntimeException('The correct actor Reject did not complete Following.');
    }
    $follow = bms_activitypub_follow_remote_actor((string)$actors['owner-target']['uri'], $fetcher, $resolver);
    if (!empty($follow['duplicate']) || (string)$follow['following']['follow_activity_uri'] === $followUri) {
        throw new RuntimeException('A new Follow after Reject did not receive a new durable identity.');
    }
    $followUri = (string)$follow['following']['follow_activity_uri'];
    $accept = ['id' => $actors['owner-target']['uri'] . '/activities/accept', 'type' => 'Accept', 'actor' => $actors['owner-target']['uri'], 'object' => $followUri];
    if (($send($accept, 'owner-target')['result_code'] ?? '') !== 'following_accepted'
        || (string)$pdo->query('SELECT state FROM ' . bms_table('activitypub_following'))->fetchColumn() !== 'accepted') {
        throw new RuntimeException('The correct actor Accept did not complete Following.');
    }
    try {
        bms_activitypub_follow_remote_actor('https://93.184.216.34/actors/unavailable', $fetcher, $resolver);
        throw new RuntimeException('An unavailable actor produced a Following relationship.');
    } catch (RuntimeException $e) {
        if ($e->getMessage() === 'An unavailable actor produced a Following relationship.') {
            throw $e;
        }
    }

    $create = ['id' => $actors['owner-target']['uri'] . '/activities/create-note', 'type' => 'Create', 'actor' => $actors['owner-target']['uri'], 'object' => $remoteNote];
    if (($send($create, 'owner-target')['result_code'] ?? '') !== 'remote_note_cached') {
        throw new RuntimeException('A followed actor Note did not enter the private cache.');
    }
    $duplicateCreate = $create;
    $duplicateCreate['id'] = $actors['owner-target']['uri'] . '/activities/create-note-duplicate';
    if (($send($duplicateCreate, 'owner-target')['result_code'] ?? '') !== 'remote_note_create_duplicate') {
        throw new RuntimeException('A duplicate remote Note Create was not idempotent by object identity.');
    }
    $cached = bms_activitypub_fetch_remote_object($noteUri, false, $fetcher, $resolver);
    if ((string)$cached['actor_uri'] !== (string)$actors['owner-target']['uri'] || str_contains((string)$cached['content_html'], '<script') || count(bms_activitypub_remote_inbox_rows()) !== 1) {
        throw new RuntimeException('Remote Note identity, sanitation, or private Following visibility failed.');
    }
    $frontendRows = bms_activitypub_following_presentation_rows(bms_activitypub_remote_inbox_rows());
    $frontendRow = $frontendRows[0] ?? null;
    if (!is_array($frontendRow) || (string)$frontendRow['object_uri'] !== $noteUri
        || (string)$frontendRow['actor_avatar_url'] === '' || count((array)$frontendRow['media']) !== 1
        || (string)($frontendRow['media'][0]['alt_text'] ?? '') !== 'Stage 6 safe alt text.'
        || array_key_exists('document_json', $frontendRow) || array_key_exists('metadata_json', $frontendRow)) {
        throw new RuntimeException('The Stage 6.5 theme presentation model exposed invalid, unsafe, or raw remote state.');
    }
    // Pages play audio and video only from the site itself: Following gives
    // a player only to video and audio at the site's own address
    // (https://example.test here), and shows the rest as links (Work 66E).
    $mediaPresentation = bms_activitypub_following_presentation_row(['lifecycle_state' => 'active', 'metadata_json' => json_encode(['media' => [
        ['kind' => 'video', 'media_type' => 'video/mp4', 'url' => 'https://example.test/media/clip.mp4'],
        ['kind' => 'audio', 'media_type' => 'audio/mpeg', 'url' => 'https://example.test/media/clip.mp3'],
        ['kind' => 'video', 'media_type' => 'video/mp4', 'url' => 'https://media.remote.example/clip.mp4'],
        ['kind' => 'audio', 'media_type' => 'audio/mpeg', 'url' => 'https://example.test:8443/media/clip.mp3'],
        ['kind' => 'image', 'media_type' => 'image/png', 'url' => 'https://example.test/media/photo.png'],
    ]], JSON_UNESCAPED_SLASHES)]);
    if (array_column($mediaPresentation['media'], 'player') !== [true, true, false, false, false]) {
        throw new RuntimeException('Following gives a player to video or audio the site does not hold, or none to what it holds.');
    }
    $remoteNote['content'] = '<p>Stage 6 updated remote Note.</p>';
    $update = ['id' => $actors['owner-target']['uri'] . '/activities/update-note', 'type' => 'Update', 'actor' => $actors['owner-target']['uri'], 'object' => $remoteNote];
    if (($send($update, 'owner-target')['result_code'] ?? '') !== 'remote_note_updated') {
        throw new RuntimeException('A followed actor Note Update was not applied.');
    }
    $wrongUpdate = $update;
    $wrongUpdate['id'] = $actors['wrong-actor']['uri'] . '/activities/update-wrong';
    $wrongUpdate['actor'] = $actors['wrong-actor']['uri'];
    $wrongUpdate['object']['attributedTo'] = $actors['wrong-actor']['uri'];
    bms_api_smoke_expect_security_exception(403, static fn() => $send($wrongUpdate, 'wrong-actor'));
    $pdo->prepare('UPDATE ' . bms_table('activitypub_remote_objects') . ' SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE object_uri = :object_uri')->execute(['object_uri' => $noteUri]);
    $remoteNote['content'] = '<p>Stage 6 refreshed stale Note.</p>';
    $refreshed = bms_activitypub_fetch_remote_object($noteUri, false, $fetcher, $resolver);
    if (!str_contains((string)$refreshed['content_text'], 'refreshed stale Note')) {
        throw new RuntimeException('A stale cached remote Note was not safely refreshed.');
    }

    $localPostId = bms_upsert_database_content([
        'title' => 'Stage 6 local guard', 'slug' => 'stage-6-local-guard', 'status' => 'published',
        'content_type' => 'stream', 'post_type' => 'stream', 'date' => '2026-08-31', 'description' => '',
        'category' => 'Stream', 'tags' => [], 'body' => 'Local state guard.', 'front_matter' => [],
    ], 'published', 'stage-6-local-guard.md', 1);
    $commentInsert = $pdo->prepare("INSERT INTO " . bms_table('comments') . " (post_slug, post_id, user_id, parent_id, body, status, ip_hash, user_agent_hash, created_at, updated_at, approved_at) VALUES ('stage-6-local-guard', :post_id, 1, NULL, 'Local comment.', 'approved', :ip, :ua, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $commentInsert->execute(['post_id' => $localPostId, 'ip' => hash('sha256', 'stage6-ip'), 'ua' => hash('sha256', 'stage6-ua')]);
    $likeInsert = $pdo->prepare("INSERT INTO " . bms_table('stream_likes') . " (post_id, post_slug, visitor_hash, created_at) VALUES (:post_id, 'stage-6-local-guard', :visitor, UTC_TIMESTAMP())");
    $likeInsert->execute(['post_id' => $localPostId, 'visitor' => hash('sha256', 'stage6-like')]);
    $localComments = bms_public_interaction_counts_for_slug('stage-6-local-guard')['comments'];
    $localLikes = bms_stream_like_count_for_slug('stage-6-local-guard');

    $actorFetchesBefore = (int)($fetchCounts[$actors['owner-target']['uri']] ?? 0);
    $pdo->prepare('UPDATE ' . bms_table('activitypub_remote_actors') . ' SET expires_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE actor_uri = :actor_uri')->execute(['actor_uri' => (string)$actors['owner-target']['uri']]);
    $like = bms_activitypub_owner_interact('Like', $noteUri, $fetcher, $resolver);
    if ((int)($fetchCounts[$actors['owner-target']['uri']] ?? 0) <= $actorFetchesBefore) {
        throw new RuntimeException('An owner action reused an expired remote actor without safe refresh.');
    }
    $firstLikeUri = (string)$like['interaction']['current_activity_uri'];
    if (!empty($like['duplicate']) || empty(bms_activitypub_owner_interact('Like', $noteUri, $fetcher, $resolver)['duplicate'])) {
        throw new RuntimeException('Owner Like idempotency failed.');
    }
    $undoLike = bms_activitypub_owner_undo_interaction((int)$like['interaction']['id']);
    if (!empty($undoLike['duplicate']) || empty(bms_activitypub_owner_undo_interaction((int)$like['interaction']['id'])['duplicate'])) {
        throw new RuntimeException('Owner Undo Like idempotency failed.');
    }
    $likeAgain = bms_activitypub_owner_interact('Like', $noteUri, $fetcher, $resolver);
    if ((string)$likeAgain['interaction']['current_activity_uri'] === $firstLikeUri) {
        throw new RuntimeException('A new Like after Undo resurrected the old activity identity.');
    }
    $wrongActor = bms_activitypub_cached_remote_actor((string)$actors['wrong-actor']['uri'], true);
    if (!is_array($wrongActor)) {
        throw new RuntimeException('The Stage 6 follower fanout fixture actor was not cached.');
    }
    $followerInsert = $pdo->prepare("INSERT INTO " . bms_table('activitypub_followers') . " (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, response_activity_uri, followed_at, moderated_at, created_at, updated_at) VALUES (:remote_actor_id, :actor_uri, :follow_activity_uri, 1, 'accepted', NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $followerInsert->execute(['remote_actor_id' => (int)$wrongActor['id'], 'actor_uri' => (string)$wrongActor['actor_uri'], 'follow_activity_uri' => (string)$wrongActor['actor_uri'] . '/activities/follow-local']);
    $announce = bms_activitypub_owner_interact('Announce', $noteUri, $fetcher, $resolver);
    $firstAnnounceUri = (string)$announce['interaction']['current_activity_uri'];
    $announcePayload = bms_activitypub_owner_activity_document($firstAnnounceUri);
    $announceDeliveries = $pdo->prepare("SELECT COUNT(DISTINCT inbox_url) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'owner_activity' AND activity_uri = :activity_uri");
    $announceDeliveries->execute(['activity_uri' => $firstAnnounceUri]);
    if (($announcePayload['to'][0] ?? '') !== 'https://www.w3.org/ns/activitystreams#Public' || (int)$announceDeliveries->fetchColumn() !== 2) {
        throw new RuntimeException('Owner Announce did not fan out as one public durable boost to its author and accepted followers.');
    }
    if (empty(bms_activitypub_owner_interact('Announce', $noteUri, $fetcher, $resolver)['duplicate'])) {
        throw new RuntimeException('Owner Announce idempotency failed.');
    }
    bms_activitypub_owner_undo_interaction((int)$announce['interaction']['id']);
    $announceAgain = bms_activitypub_owner_interact('Announce', $noteUri, $fetcher, $resolver);
    if ((string)$announceAgain['interaction']['current_activity_uri'] === $firstAnnounceUri) {
        throw new RuntimeException('A new Announce after Undo resurrected the old activity identity.');
    }

    $reply = bms_api_smoke_reply_draft($noteUri, 'stage-6-owner-reply', 'Stage 6 owner reply', 'Owner reply body.');
    $replyPost = bms_activitypub_find_stream_post((int)$reply['post_id']);
    if (!is_array($replyPost) || (string)$replyPost['status'] !== 'draft' || (string)bms_activitypub_reply_target_for_post((int)$reply['post_id'])['in_reply_to_uri'] !== $noteUri) {
        throw new RuntimeException('Owner reply did not create a normal Bonumark draft with federation metadata.');
    }
    bms_publish_file((string)$reply['filename']);
    $generationOne = bms_activitypub_local_object_generation((int)$reply['post_id'], 1);
    $createPayload = is_array($generationOne) ? json_decode((string)$generationOne['last_object_json'], true) : null;
    if (!is_array($generationOne) || (string)($createPayload['inReplyTo'] ?? '') !== $noteUri) {
        throw new RuntimeException('Published owner reply lost inReplyTo or normal generation identity.');
    }
    $publicReplyPage = bms_find_database_content_by_slug_status((string)$reply['slug'], 'published', 'stream');
    $publishedPages = bms_list_content_records('published');
    if (!is_array($publicReplyPage) || !bms_is_stream_post($publicReplyPage)
        || bms_filter_main_stream_posts([$publicReplyPage]) !== []
        || !in_array((int)$reply['post_id'], array_column(bms_filter_stream_posts($publishedPages), 'post_id'), true)
        || str_contains(bms_render_stream_index_from_database(), bms_stream_url_for_post($publicReplyPage))) {
        throw new RuntimeException('A conversation reply appeared in the main Stream or lost normal content/permalink access.');
    }
    $replyTargets = $pdo->prepare('SELECT COUNT(*) FROM ' . bms_table('activitypub_deliveries') . ' d INNER JOIN ' . bms_table('activitypub_publication_events') . ' e ON e.id = d.event_id WHERE e.post_id = :post_id AND d.recipient_actor_ids_json = :recipient_actor_ids_json');
    $replyTargets->execute(['post_id' => (int)$reply['post_id'], 'recipient_actor_ids_json' => json_encode([(int)$follow['following']['remote_actor_id']], JSON_UNESCAPED_SLASHES)]);
    if ((int)$replyTargets->fetchColumn() < 1) {
        throw new RuntimeException('Owner reply publication did not include its exact remote target actor.');
    }
    $frontendReplyPage = bms_parse_markdown_string(bms_build_markdown_document([
        'title' => 'Stage 6.5 frontend owner reply', 'slug' => 'stage-6-5-frontend-owner-reply',
        'status' => 'published', 'content_type' => 'stream', 'date' => '2026-09-03',
        'description' => '', 'category' => 'Stream', 'tags' => [],
        'stream_created_at' => gmdate('Y-m-d H:i:s'),
    ], 'Frontend owner reply body.'));
    $frontendReplyId = bms_activitypub_save_owner_reply_post(
        $frontendReplyPage,
        'published',
        'stage-6-5-frontend-owner-reply.md',
        1,
        $noteUri
    );
    $frontendReplyPost = bms_activitypub_find_stream_post($frontendReplyId);
    $frontendGeneration = bms_activitypub_local_object_generation($frontendReplyId, 1);
    $frontendPayload = is_array($frontendGeneration) ? json_decode((string)$frontendGeneration['last_object_json'], true) : null;
    if (!is_array($frontendReplyPost) || (string)$frontendReplyPost['status'] !== 'published'
        || !is_array($frontendGeneration) || (string)($frontendPayload['inReplyTo'] ?? '') !== $noteUri
        || (string)(bms_activitypub_reply_target_for_post($frontendReplyId)['in_reply_to_uri'] ?? '') !== $noteUri) {
        throw new RuntimeException('Frontend owner reply publishing did not bind inReplyTo before the normal publication transition.');
    }
    $publishedReply = bms_activitypub_find_stream_post((int)$reply['post_id']);
    bms_update_stream_post_body((array)$publishedReply, 'Owner reply changed.');
    $latestType = (string)$pdo->query('SELECT event_type FROM ' . bms_table('activitypub_publication_events') . ' WHERE post_id = ' . (int)$reply['post_id'] . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
    if ($latestType !== 'updated') {
        throw new RuntimeException('Owner reply Update did not use the existing publication lifecycle.');
    }
    bms_unpublish_file((string)$reply['filename']);
    $retired = bms_activitypub_local_object_generation((int)$reply['post_id'], 1);
    if (!is_array($retired) || empty($retired['deleted_at'])) {
        throw new RuntimeException('Owner reply Delete did not retire its ActivityPub generation.');
    }
    bms_publish_file((string)$reply['filename']);
    $generationTwo = bms_activitypub_local_object_generation((int)$reply['post_id'], 2);
    $republishedPayload = is_array($generationTwo) ? json_decode((string)$generationTwo['last_object_json'], true) : null;
    if (!is_array($generationTwo) || (string)($republishedPayload['inReplyTo'] ?? '') !== $noteUri || (string)$generationTwo['object_uri'] === (string)$retired['object_uri']) {
        throw new RuntimeException('Republished owner reply did not create a new generation with the same remote target.');
    }

    $failedFollow = bms_activitypub_follow_remote_actor((string)$actors['failed-target']['uri'], $fetcher, $resolver);
    $transport = static fn(array $target, array $options): array => [
        'status' => str_contains((string)($target['url'] ?? ''), 'failed-target') ? 400 : 202,
        'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34',
    ];
    $ownerDelivery = bms_activitypub_run_owner_deliveries(100, $transport, $resolver);
    $publicationDelivery = bms_activitypub_run_publication_deliveries(100, $transport, $resolver, $fetcher);
    if ((int)$ownerDelivery['count'] < 1 || (int)$publicationDelivery['count'] < 1) {
        throw new RuntimeException('Stage 6 durable owner or reply publication delivery did not run.');
    }
    $failedState = $pdo->prepare('SELECT state, last_error FROM ' . bms_table('activitypub_following') . ' WHERE id = :id');
    $failedState->execute(['id' => (int)$failedFollow['following']['id']]);
    $failedState = $failedState->fetch();
    if (!is_array($failedState) || (string)$failedState['state'] !== 'failed' || trim((string)$failedState['last_error']) === '') {
        throw new RuntimeException('A permanent Follow delivery error did not produce an auditable failed state.');
    }
    $failedDeliveryId = (int)$pdo->query('SELECT id FROM ' . bms_table('activitypub_deliveries') . ' WHERE activity_uri = ' . $pdo->quote((string)$failedFollow['following']['follow_activity_uri']) . " AND status = 'dead' ORDER BY id DESC LIMIT 1")->fetchColumn();
    if ($failedDeliveryId < 1 || !bms_activitypub_retry_delivery($failedDeliveryId)
        || (string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $failedDeliveryId)->fetchColumn() !== 'retry'
        || !bms_activitypub_cancel_delivery($failedDeliveryId)
        || (string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $failedDeliveryId)->fetchColumn() !== 'cancelled') {
        throw new RuntimeException('Admin-safe immutable retry and permanent cancellation did not preserve a terminal delivery audit row.');
    }
    $stalePayload = json_encode(['id' => 'https://local.example/activitypub/activities/owner/stale/00000000000000000000000000000000', 'type' => 'Follow', 'actor' => bms_activitypub_actor_url(), 'object' => (string)$actors['wrong-actor']['uri']], JSON_UNESCAPED_SLASHES);
    $stale = $pdo->prepare("INSERT INTO " . bms_table('activitypub_deliveries') . " (delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, signature_mode, status, attempt_count, available_at, last_attempt_at, delivered_at, http_status, last_error, created_at, updated_at) VALUES ('owner_activity', NULL, NULL, NULL, :activity_uri, :payload_json, :dedupe_key, :inbox_url, :actor_ids, 'legacy', 'processing', 1, UTC_TIMESTAMP(), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 20 MINUTE), NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $stale->execute(['activity_uri' => 'https://local.example/activitypub/activities/owner/stale/00000000000000000000000000000000', 'payload_json' => $stalePayload, 'dedupe_key' => hash('sha256', 'stage7-stale-worker'), 'inbox_url' => (string)$actors['wrong-actor']['document']['inbox'], 'actor_ids' => json_encode([(int)$wrongActor['id']])]);
    $staleId = (int)$pdo->lastInsertId();
    $reconciliation = bms_activitypub_reconcile_queue();
    if ((int)$reconciliation['recovered'] < 1 || (string)$pdo->query('SELECT status FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = ' . $staleId)->fetchColumn() !== 'retry') {
        throw new RuntimeException('Queue reconciliation did not recover a stale processing claim without replacing its immutable activity.');
    }
    bms_activitypub_cancel_delivery($staleId);

    $wrongDelete = ['id' => $actors['wrong-actor']['uri'] . '/activities/delete-wrong', 'type' => 'Delete', 'actor' => $actors['wrong-actor']['uri'], 'object' => $noteUri];
    bms_api_smoke_expect_security_exception(403, static fn() => $send($wrongDelete, 'wrong-actor'));
    $delete = ['id' => $actors['owner-target']['uri'] . '/activities/delete-note', 'type' => 'Delete', 'actor' => $actors['owner-target']['uri'], 'object' => $noteUri];
    if (($send($delete, 'owner-target')['result_code'] ?? '') !== 'remote_note_deleted' || bms_activitypub_remote_inbox_rows() !== []) {
        throw new RuntimeException('A remote Note Delete did not retire it from the private inbox.');
    }
    $deletedConversation = bms_activitypub_following_conversation($noteUri);
    if (count($deletedConversation) !== 1 || (string)($deletedConversation[0]['lifecycle_state'] ?? '') !== 'deleted'
        || (string)($deletedConversation[0]['content_html'] ?? '') !== '' || (array)($deletedConversation[0]['media'] ?? []) !== []) {
        throw new RuntimeException('The private conversation view did not preserve a safe remote tombstone.');
    }
    $update['id'] = $actors['owner-target']['uri'] . '/activities/update-after-delete';
    if (($send($update, 'owner-target')['result_code'] ?? '') !== 'remote_note_update_after_delete') {
        throw new RuntimeException('A remote Note Update resurrected deleted cached content.');
    }
    $create['id'] = $actors['owner-target']['uri'] . '/activities/create-after-delete';
    if (($send($create, 'owner-target')['result_code'] ?? '') !== 'remote_note_create_after_delete') {
        throw new RuntimeException('A changed Create activity URI resurrected deleted cached content.');
    }
    bms_api_smoke_expect_security_exception(410, static fn() => bms_activitypub_fetch_remote_object($noteUri, true, $fetcher, $resolver));

    $followingId = (int)$follow['following']['id'];
    $unfollow = bms_activitypub_unfollow_remote_actor($followingId);
    if (!empty($unfollow['duplicate']) || empty(bms_activitypub_unfollow_remote_actor($followingId)['duplicate'])) {
        throw new RuntimeException('Undo Follow or duplicate Unfollow handling failed.');
    }
    $refollow = bms_activitypub_follow_remote_actor((string)$actors['owner-target']['uri'], $fetcher, $resolver);
    if ((string)$refollow['following']['follow_activity_uri'] === $followUri) {
        throw new RuntimeException('A new Follow after removal reused retired activity identity.');
    }

    bms_activitypub_block_actor((string)$actors['owner-target']['uri'], 'Stage 6 block fixture.');
    if (bms_activitypub_remote_inbox_rows() !== []) {
        throw new RuntimeException('A blocked actor remained visible in the private owner inbox.');
    }
    bms_api_smoke_expect_security_exception(403, static fn() => bms_activitypub_follow_remote_actor((string)$actors['owner-target']['uri'], $fetcher, $resolver));
    bms_api_smoke_expect_security_exception(410, static fn() => bms_activitypub_owner_interact('Like', $noteUri, $fetcher, $resolver));
    $blockedPending = $pdo->prepare("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'owner_activity' AND recipient_actor_ids_json = :recipient_actor_ids_json AND status IN ('pending', 'retry', 'processing')");
    $blockedPending->execute(['recipient_actor_ids_json' => json_encode([(int)$follow['following']['remote_actor_id']], JSON_UNESCAPED_SLASHES)]);
    if ((int)$blockedPending->fetchColumn() !== 0) {
        throw new RuntimeException('Blocking an actor left queued owner actions eligible for delivery.');
    }
    $remoteActorDelete = ['id' => $actors['wrong-actor']['uri'] . '/activities/delete-actor', 'type' => 'Delete', 'actor' => $actors['wrong-actor']['uri'], 'object' => $actors['wrong-actor']['uri']];
    if (($send($remoteActorDelete, 'wrong-actor')['result_code'] ?? '') !== 'remote_actor_deleted') {
        throw new RuntimeException('An authenticated remote Actor Delete was not processed.');
    }
    $deletedActorState = $pdo->query('SELECT lifecycle_state FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = ' . $pdo->quote((string)$actors['wrong-actor']['uri']))->fetchColumn();
    $deletedFollowerState = $pdo->query('SELECT state FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = ' . $pdo->quote((string)$actors['wrong-actor']['uri']))->fetchColumn();
    if ((string)$deletedActorState !== 'deleted' || (string)$deletedFollowerState !== 'removed'
        || bms_activitypub_cached_remote_actor((string)$actors['wrong-actor']['uri'], true) !== null) {
        throw new RuntimeException('Remote Actor Delete did not retain a non-resurrectable actor tombstone and retire active relationships.');
    }
    $blockedDomain = bms_activitypub_block_domain_for_actor((string)$actors['failed-target']['uri'], 'Stage 6 domain block fixture.');
    if ($blockedDomain !== '93.184.216.34' || !bms_activitypub_actor_is_blocked((string)$actors['wrong-actor']['uri'])) {
        throw new RuntimeException('A blocked domain remained eligible in Stage 6 owner workflows.');
    }
    bms_api_smoke_expect_security_exception(403, static fn() => bms_activitypub_follow_remote_actor((string)$actors['wrong-actor']['uri'], $fetcher, $resolver));
    if (bms_public_interaction_counts_for_slug('stage-6-local-guard')['comments'] !== $localComments || bms_stream_like_count_for_slug('stage-6-local-guard') !== $localLikes) {
        throw new RuntimeException('Stage 6 changed local comments or anonymous likes.');
    }
    if (str_contains((string)file_get_contents(__DIR__ . '/../_bonumark_stream/app/renderer.php'), 'activitypub_remote_objects')) {
        throw new RuntimeException('Stage 6 introduced a public remote timeline in the theme renderer.');
    }
}

function bms_api_smoke_verify_activitypub_stage6_disabled(): void
{
    foreach ([
        static fn() => bms_activitypub_follow_remote_actor('https://93.184.216.34/actors/disabled'),
        static fn() => bms_activitypub_owner_interact('Like', 'https://93.184.216.34/notes/disabled'),
        static fn() => bms_api_smoke_reply_draft('https://93.184.216.34/notes/disabled', 'disabled-reply', 'Disabled reply', 'Disabled reply.'),
    ] as $operation) {
        try {
            $operation();
            throw new RuntimeException('A Stage 6 owner action ran while ActivityPub was disabled.');
        } catch (RuntimeException $e) {
            if ($e->getMessage() !== 'ActivityPub is disabled.') {
                throw $e;
            }
        }
    }
}

/**
 * The four Remote API route files each answer through their own handler.
 * index.php answers the four API routes before it checks that the site is
 * installed: without the installed lock, the API routes answer JSON 503
 * not_installed, while the home page and a public route lead to the
 * installer.
 */
function bms_api_smoke_verify_route_files(string $root): void
{
    if ($root === '' || !is_file($root . '/index.php')) {
        throw new RuntimeException('The temporary route-test installation is unavailable.');
    }
    $postId = bms_upsert_database_content([
        'title' => 'Route post',
        'slug' => 'route-post',
        'status' => 'published',
        'content_type' => 'stream',
        'post_type' => 'stream',
        'date' => '2026-07-28',
        'description' => '',
        'category' => 'Stream',
        'tags' => [],
        'body' => 'Read through the route file.',
        'front_matter' => [],
    ], 'published', 'route-post.md', 1);
    $reader = bms_api_create_token('Route reader', ['status:read', 'stream:read'], null, 1);
    $writer = bms_api_create_token('Route writer', ['status:read', 'stream:draft', 'media:upload'], null, 1);
    $read = ['Accept: application/json', 'Authorization: Bearer ' . (string)$reader['plain_token']];
    $write = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . (string)$writer['plain_token']];
    $failures = [];
    $server = BmsApiTestServer::start($root);
    try {
        // Each route file, requested at its own address.
        $status = bms_api_smoke_http_request($server->base . '/api/v1/status.php', 'GET', ['Accept: application/json']);
        if ($status['status'] !== 200 || json_decode($status['body'], true) !== ['ok' => true, 'api' => 'bonumark-stream', 'authenticated' => false]) {
            $failures[] = 'api/v1/status.php answers the API status (' . bms_api_smoke_answer($status) . ')';
        }
        $list = bms_api_smoke_http_request($server->base . '/api/v1/stream/posts.php', 'GET', $read);
        $listed = (array)json_decode($list['body'], true);
        if ($list['status'] !== 200 || array_map('intval', array_column((array)($listed['posts'] ?? []), 'id')) !== [$postId] || ($list['headers']['x-bonumark-total'] ?? '') !== '1') {
            $failures[] = 'api/v1/stream/posts.php lists the published Stream posts (' . bms_api_smoke_answer($list) . ')';
        }
        $created = bms_api_smoke_http_request($server->base . '/api/v1/stream/posts.php', 'POST', $write, (string)json_encode(['content' => 'Drafted through the route file.', 'status' => 'draft']));
        $createdJson = (array)json_decode($created['body'], true);
        $draft = (array)($createdJson['post'] ?? []);
        $draftRow = bms_api_smoke_post_row((int)($draft['post_id'] ?? 0));
        if ($created['status'] !== 201 || ($draftRow['status'] ?? '') !== 'draft' || trim((string)($draftRow['content_body'] ?? '')) !== 'Drafted through the route file.') {
            $failures[] = 'api/v1/stream/posts.php saves a POSTed draft (' . bms_api_smoke_answer($created) . ')';
        }
        $upload = bms_api_smoke_http_request($server->base . '/api/v1/media.php', 'POST', $write, (string)json_encode(['filename' => 'route-photo.png', 'content_base64' => base64_encode(bms_api_smoke_png(1)), 'alt_text' => 'Route photo']));
        $uploadJson = (array)json_decode($upload['body'], true);
        $media = (array)($uploadJson['media'] ?? []);
        if ($upload['status'] !== 201 || ($media['mime_type'] ?? '') !== 'image/png' || !is_array(bms_media_find((int)($media['media_id'] ?? 0)))) {
            $failures[] = 'api/v1/media.php stores an uploaded photo in the media library (' . bms_api_smoke_answer($upload) . ')';
        }
        $import = bms_api_smoke_http_request($server->base . '/api/v1/media/import.php', 'POST', $write, '{}');
        if ($import['status'] !== 422 || bms_api_smoke_error_code($import) !== 'media_import_url_required') {
            $failures[] = 'api/v1/media/import.php asks for the address of the image to import (' . bms_api_smoke_answer($import) . ')';
        }

        // Without the installed lock, index.php leads the home page and a
        // public route to the installer, and answers the API routes itself.
        $lock = $root . '/_bonumark_stream/installed.lock';
        if (!rename($lock, $lock . '.moved')) {
            throw new RuntimeException('The installed lock could not be moved aside.');
        }
        try {
            foreach (['/index.php', '/index.php?__bonumark_route=feed'] as $path) {
                $public = bms_api_smoke_http_request($server->base . $path, 'GET', ['Accept: text/html']);
                if ($public['status'] !== 302 || !str_ends_with((string)parse_url((string)($public['headers']['location'] ?? ''), PHP_URL_PATH), '/install.php')) {
                    $failures[] = 'Before the site is installed, ' . $path . ' leads to the installer (' . bms_api_smoke_answer($public) . ')';
                }
            }
            $requests = [
                ['api_status', 'GET', ['Accept: application/json'], ''],
                ['api_stream_posts', 'GET', $read, ''],
                ['api_stream_posts', 'POST', $write, (string)json_encode(['content' => 'Sent before the site is installed.', 'status' => 'draft'])],
                ['api_media', 'POST', $write, '{}'],
                ['api_media_import', 'POST', $write, '{}'],
            ];
            foreach ($requests as [$route, $method, $headers, $body]) {
                $answer = bms_api_smoke_http_request($server->base . '/index.php?__bonumark_route=' . $route, $method, $headers, $body);
                if ($answer['status'] !== 503 || !str_starts_with(strtolower((string)($answer['headers']['content-type'] ?? '')), 'application/json') || bms_api_smoke_error_code($answer) !== 'not_installed') {
                    $failures[] = 'Before the site is installed, index.php answers ' . $method . ' ' . $route . ' as the API does: JSON 503 not_installed (' . bms_api_smoke_answer($answer) . ')';
                }
            }
        } finally {
            rename($lock . '.moved', $lock);
        }
    } finally {
        $server->stop();
    }
    if ($failures !== []) {
        throw new RuntimeException("Remote API route checks failed:\n- " . implode("\n- ", $failures));
    }
}

/**
 * A Stream post made through the Remote API with media: the media's Markdown
 * is part of the stored body, after the text or before it when asked; media
 * alone is a post, nothing at all is not; and gallery mode stores up to four
 * photos as the post's gallery, in the order given, and refuses more photos,
 * other media, no photo and an unknown display mode.
 */
function bms_api_smoke_verify_post_media(string $root): void
{
    if ($root === '' || !is_file($root . '/index.php')) {
        throw new RuntimeException('The temporary route-test installation is unavailable.');
    }
    // Room for every request below within one minute.
    bms_api_smoke_set_setting('remote_posting_rate_limit_per_minute', '600');
    // media:read: the PDF below is the owner's upload, not the token's.
    $writer = bms_api_create_token('Media writer', ['status:read', 'stream:draft', 'media:upload', 'media:read'], null, 1);
    $headers = ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . (string)$writer['plain_token']];
    $failures = [];
    $server = BmsApiTestServer::start($root);
    try {
        $send = static function (string $path, array $payload) use ($server, $headers): array {
            $response = bms_api_smoke_http_request($server->base . $path, 'POST', $headers, (string)json_encode($payload));
            $response['json'] = (array)json_decode((string)$response['body'], true);
            return $response;
        };
        $post = static fn(array $payload): array => $send('/api/v1/stream/posts.php', $payload + ['status' => 'draft']);
        // What the database holds for the post an answer names: its body,
        // without the line breaks around it, its gallery and featured media.
        $stored = static function (array $response): array {
            $row = bms_api_smoke_post_row((int)($response['json']['post']['post_id'] ?? 0));
            if ($row === []) {
                return ['body' => null, 'media_gallery' => null, 'featured_media' => null];
            }
            $page = bms_database_row_to_content_page($row);
            return ['body' => trim((string)$page['body']), 'media_gallery' => $page['media_gallery'], 'featured_media' => $page['featured_media']];
        };
        $count = static fn(): int => (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('posts'))->fetchColumn();

        // Five photos in the media library, and a PDF.
        $photos = [];
        for ($index = 1; $index <= 5; $index++) {
            $upload = $send('/api/v1/media.php', ['filename' => 'harbor-' . $index . '.png', 'content_base64' => base64_encode(bms_api_smoke_png($index)), 'alt_text' => 'Harbor photo ' . $index]);
            $photos[$index] = (array)($upload['json']['media'] ?? []);
            if ($upload['status'] !== 201 || (int)($photos[$index]['media_id'] ?? 0) < 1 || (string)($photos[$index]['markdown'] ?? '') === '') {
                throw new RuntimeException('A photo for the media posts was not uploaded (' . bms_api_smoke_answer($upload) . ')');
            }
        }
        $pdfFile = (string)tempnam(sys_get_temp_dir(), 'bms-api-pdf-');
        file_put_contents($pdfFile, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Pages /Kids [] /Count 0 >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n");
        $pdf = bms_media_upload(['name' => 'harbor-notes.pdf', 'type' => 'application/pdf', 'tmp_name' => $pdfFile, 'error' => UPLOAD_ERR_OK, 'size' => (int)filesize($pdfFile)], 'Harbor notes', '', ['uploaded_by' => 1]);
        @unlink($pdfFile);
        $id = static fn(int $index): int => (int)$photos[$index]['media_id'];
        $path = static fn(int $index): string => (string)$photos[$index]['public_path'];
        $markdown = static fn(int $index): string => (string)$photos[$index]['markdown'];

        // The media's Markdown is part of the stored body.
        $text = $post(['content' => 'Low tide at the harbor.', 'media_ids' => [$id(1)]]);
        if ($text['status'] !== 201 || $stored($text)['body'] !== "Low tide at the harbor.\n\n" . $markdown(1) || ($text['json']['post']['media_display'] ?? '') !== 'inline') {
            $failures[] = 'A post with text and a photo stores the photo\'s Markdown after the text (' . bms_api_smoke_answer($text) . '; stored ' . json_encode($stored($text)['body']) . ')';
        }
        $before = $post(['content' => 'The photo comes first.', 'media_ids' => [$id(2)], 'media_position' => 'before']);
        if ($before['status'] !== 201 || $stored($before)['body'] !== $markdown(2) . "\n\nThe photo comes first.") {
            $failures[] = 'With media_position before, the stored body starts with the photo (' . bms_api_smoke_answer($before) . '; stored ' . json_encode($stored($before)['body']) . ')';
        }
        $captioned = $post(['content' => 'A photo with a caption.', 'media_items' => [['media_id' => $id(3), 'caption' => 'Taken at dawn.']]]);
        if ($captioned['status'] !== 201 || $stored($captioned)['body'] !== "A photo with a caption.\n\n" . $markdown(3) . "\n\nTaken at dawn.") {
            $failures[] = 'A photo\'s caption follows it in the stored body (' . bms_api_smoke_answer($captioned) . '; stored ' . json_encode($stored($captioned)['body']) . ')';
        }
        $uploaded = $post(['content' => 'Uploaded with the post.', 'media_uploads' => [['filename' => 'pier.png', 'content_base64' => base64_encode(bms_api_smoke_png(6)), 'alt_text' => 'The pier']]]);
        $embedded = (array)($uploaded['json']['post']['embedded_media'][0] ?? []);
        if ($uploaded['status'] !== 201 || ($embedded['source'] ?? '') !== 'uploaded' || !is_array(bms_media_find((int)($embedded['media_id'] ?? 0)))
            || $stored($uploaded)['body'] !== "Uploaded with the post.\n\n![The pier](" . (string)($embedded['url'] ?? '') . ')') {
            $failures[] = 'A photo uploaded with a post is stored in the media library and its Markdown in the post\'s body (' . bms_api_smoke_answer($uploaded) . '; stored ' . json_encode($stored($uploaded)['body']) . ')';
        }

        // Media alone is a post; nothing at all is not.
        $alone = $post(['content' => '', 'media_ids' => [$id(4)]]);
        if ($alone['status'] !== 201 || $stored($alone)['body'] !== $markdown(4)) {
            $failures[] = 'A post of a photo alone is saved, its body the photo\'s Markdown (' . bms_api_smoke_answer($alone) . '; stored ' . json_encode($stored($alone)['body']) . ')';
        }
        $galleryAlone = $post(['media_display' => 'gallery', 'media_ids' => [$id(4), $id(5)]]);
        if ($galleryAlone['status'] !== 201 || $stored($galleryAlone)['body'] !== '' || $stored($galleryAlone)['media_gallery'] !== [$path(4), $path(5)]) {
            $failures[] = 'A gallery of photos alone is saved, with an empty body (' . bms_api_smoke_answer($galleryAlone) . ')';
        }
        $posts = $count();
        $nothing = $post(['content' => " \n "]);
        if ($nothing['status'] !== 422 || bms_api_smoke_error_code($nothing) !== 'content_required'
            || ($nothing['json']['error']['message'] ?? '') !== 'Content or embedded media is required.' || $count() !== $posts) {
            $failures[] = 'A post with neither text nor media is refused with "Content or embedded media is required." (' . bms_api_smoke_answer($nothing) . ')';
        }

        // Gallery mode.
        $gallery = $post(['content' => 'Two photos from the walk.', 'media_display' => 'gallery', 'media_ids' => [$id(2), $id(1)]]);
        $page = $stored($gallery);
        if ($gallery['status'] !== 201 || ($gallery['json']['post']['media_display'] ?? '') !== 'gallery' || ($gallery['json']['post']['media_gallery'] ?? null) !== [$path(2), $path(1)]
            || $page['body'] !== 'Two photos from the walk.' || $page['media_gallery'] !== [$path(2), $path(1)] || $page['featured_media'] !== $path(2)) {
            $failures[] = 'In gallery mode, the post stores its photos as its gallery, in the order given, and its text alone as its body (' . bms_api_smoke_answer($gallery) . '; stored ' . json_encode($page['media_gallery']) . ')';
        }
        $four = $post(['content' => 'Four photos.', 'media_display' => 'gallery', 'media_ids' => [$id(1), $id(2), $id(3), $id(4)]]);
        if ($four['status'] !== 201 || $stored($four)['media_gallery'] !== [$path(1), $path(2), $path(3), $path(4)]) {
            $failures[] = 'A gallery holds four photos (' . bms_api_smoke_answer($four) . ')';
        }
        $posts = $count();
        $refusals = [
            'media_gallery_limit' => ['A gallery of five photos', ['content' => 'Five photos.', 'media_display' => 'gallery', 'media_ids' => [$id(1), $id(2), $id(3), $id(4), $id(5)]]],
            'media_gallery_images_only' => ['A gallery with a PDF', ['content' => 'A photo and notes.', 'media_display' => 'gallery', 'media_ids' => [$id(1), (int)($pdf['id'] ?? 0)]]],
            'media_gallery_required' => ['A gallery without a photo', ['content' => 'No photos.', 'media_display' => 'gallery']],
            'invalid_media_display' => ['A display mode that is neither inline nor gallery', ['content' => 'A carousel.', 'media_display' => 'carousel', 'media_ids' => [$id(1)]]],
        ];
        foreach ($refusals as $code => [$label, $payload]) {
            $refused = $post($payload);
            if ($refused['status'] !== 422 || bms_api_smoke_error_code($refused) !== $code) {
                $failures[] = $label . ' is refused with ' . $code . ' (' . bms_api_smoke_answer($refused) . ')';
            }
        }
        if ($count() !== $posts) {
            $failures[] = 'A refused gallery saves no post (' . ($count() - $posts) . ' saved)';
        }
    } finally {
        $server->stop();
    }
    if ($failures !== []) {
        throw new RuntimeException("Remote API media post checks failed:\n- " . implode("\n- ", $failures));
    }
}

/** The posts table's row for $postId, or []. */
function bms_api_smoke_post_row(int $postId): array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $postId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : [];
}

/** The error code of an API answer, or ''. */
function bms_api_smoke_error_code(array $response): string
{
    $decoded = json_decode((string)($response['body'] ?? ''), true);
    return is_array($decoded) ? (string)($decoded['error']['code'] ?? '') : '';
}

/** An HTTP answer, briefly, for a failure message. */
function bms_api_smoke_answer(array $response): string
{
    $location = (string)($response['headers']['location'] ?? '');
    return 'HTTP ' . (int)($response['status'] ?? 0) . ($location !== '' ? ' to ' . $location : '') . ': ' . substr(trim((string)($response['body'] ?? '')), 0, 300);
}

/** A small PNG photo whose color depends on $shade. */
function bms_api_smoke_png(int $shade): string
{
    $image = imagecreatetruecolor(24, 16);
    imagefilledrectangle($image, 0, 0, 23, 15, imagecolorallocate($image, (37 * $shade) % 256, 120, 180));
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

function bms_api_smoke_public_post_count(): int
{
    $_GET = ['status' => 'published', 'per_page' => '100', 'page' => '1'];
    $result = bms_api_read_stream_posts();
    return (int)($result['pagination']['total'] ?? 0);
}

function bms_api_smoke_expect_api_exception(string $expectedCode, callable $callback): void
{
    try {
        $callback();
    } catch (BMS_Api_Exception $e) {
        if ($e->apiCode !== $expectedCode) {
            throw new RuntimeException("Expected API error {$expectedCode}, got {$e->apiCode}.");
        }
        return;
    }
    throw new RuntimeException("Expected API error {$expectedCode}, but no API exception was thrown.");
}

function bms_api_smoke_expect_security_exception(int $expectedStatus, callable $callback): void
{
    try {
        $callback();
    } catch (BmsActivityPubSecurityException $e) {
        if ($e->httpStatus() !== $expectedStatus) {
            throw new RuntimeException("Expected ActivityPub HTTP {$expectedStatus}, got {$e->httpStatus()}.");
        }
        return;
    }
    throw new RuntimeException("Expected ActivityPub HTTP {$expectedStatus}, but no security exception was thrown.");
}

function bms_api_smoke_signed_activity_request(array $activity, string $keyId, string $privateKey, int $timestamp): array
{
    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($body)) {
        throw new RuntimeException('The ActivityPub smoke activity could not be encoded.');
    }
    $date = gmdate('D, d M Y H:i:s', $timestamp) . ' GMT';
    $digest = 'SHA-256=' . base64_encode(hash('sha256', $body, true));
    $target = '/activitypub/inbox';
    $signing = "(request-target): post {$target}\nhost: example.test\ndate: {$date}\ndigest: {$digest}";
    $signature = '';
    if (!openssl_sign($signing, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('The ActivityPub smoke request could not be signed.');
    }
    return [
        'method' => 'POST',
        'request_target' => $target,
        'body' => $body,
        'headers' => [
            'host' => 'example.test',
            'date' => $date,
            'digest' => $digest,
            'content-type' => 'application/activity+json',
            'content-length' => (string)strlen($body),
            'signature' => 'keyId="' . $keyId . '",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="' . base64_encode($signature) . '"',
        ],
    ];
}

function bms_api_smoke_rfc9421_activity_request(array $activity, string $keyId, string $privateKey, int $timestamp): array
{
    $body = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($body)) {
        throw new RuntimeException('The RFC 9421 ActivityPub smoke activity could not be encoded.');
    }
    $target = '/activitypub/inbox';
    $targetUri = 'https://example.test' . $target;
    $contentDigest = 'sha-256=:' . base64_encode(hash('sha256', $body, true)) . ':';
    $signatureParams = '("@method" "@target-uri" "content-digest");created=' . $timestamp
        . ';keyid="' . $keyId . '";alg="rsa-v1_5-sha256"';
    $signing = '"@method": POST'
        . "\n\"@target-uri\": " . $targetUri
        . "\n\"content-digest\": " . $contentDigest
        . "\n\"@signature-params\": " . $signatureParams;
    $signature = '';
    if (!openssl_sign($signing, $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('The RFC 9421 ActivityPub smoke request could not be signed.');
    }
    return [
        'method' => 'POST',
        'request_target' => $target,
        'target_uri' => $targetUri,
        'body' => $body,
        'headers' => [
            'host' => 'example.test',
            'content-digest' => $contentDigest,
            'content-type' => 'application/activity+json',
            'content-length' => (string)strlen($body),
            'signature-input' => 'sig1=' . $signatureParams,
            'signature' => 'sig1=:' . base64_encode($signature) . ':',
        ],
    ];
}

function bms_api_smoke_http_request(string $url, string $method = 'GET', array $headers = [], string $requestBody = ''): array
{
    $parts = parse_url($url);
    $host = is_array($parts) ? (string)($parts['host'] ?? '') : '';
    $port = is_array($parts) ? (int)($parts['port'] ?? 80) : 0;
    $target = is_array($parts) ? (string)($parts['path'] ?? '/') : '/';
    if (is_array($parts) && isset($parts['query'])) {
        $target .= '?' . (string)$parts['query'];
    }
    $errorNumber = 0;
    $errorMessage = '';
    $socket = @stream_socket_client('tcp://' . $host . ':' . $port, $errorNumber, $errorMessage, 2);
    if (!is_resource($socket)) {
        throw new RuntimeException('The route smoke request failed: ' . $errorMessage);
    }
    stream_set_timeout($socket, 5);
    $requestHeaders = array_merge(['Host: ' . $host . ':' . $port, 'Connection: close', 'Content-Length: ' . strlen($requestBody)], $headers);
    $request = strtoupper($method) . ' ' . $target . " HTTP/1.1\r\n" . implode("\r\n", $requestHeaders) . "\r\n\r\n";
    fwrite($socket, $request . $requestBody);
    $raw = stream_get_contents($socket);
    fclose($socket);
    if (!is_string($raw) || !str_contains($raw, "\r\n\r\n")) {
        throw new RuntimeException('The route smoke server returned an invalid HTTP response.');
    }
    [$headerText, $body] = explode("\r\n\r\n", $raw, 2);
    preg_match('/^HTTP\/\d(?:\.\d)?\s+(\d{3})/i', $headerText, $statusMatch);
    $status = (int)($statusMatch[1] ?? 0);
    $responseHeaders = [];
    foreach (preg_split('/\r?\n/', $headerText) ?: [] as $line) {
        if (str_contains($line, ':')) {
            [$name, $value] = explode(':', $line, 2);
            $responseHeaders[strtolower(trim($name))] = trim($value);
        }
    }
    return ['status' => $status, 'headers' => $responseHeaders, 'body' => $body];
}

function bms_api_smoke_activitypub_route_responses(string $root): void
{
    if ($root === '' || !is_file($root . '/index.php')) {
        throw new RuntimeException('The temporary route-test installation is unavailable.');
    }
    $tombstoneInsert = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_local_objects') . ' (post_id, object_uri, object_type, content_hash, last_object_json, last_human_url, publication_generation, transition_sequence, published_at, updated_at, deleted_at, created_at) VALUES (998, :object_uri, \'Note\', \'\', NULL, NULL, 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $tombstoneInsert->execute(['object_uri' => bms_activitypub_generation_object_url(998, 1)]);
    // An object is served while its post is published, in its generation.
    bms_db()->prepare('INSERT INTO ' . bms_table('posts') . ' (id, title, slug, status, post_type, content_body, created_at, updated_at, published_at) VALUES (997, \'Active generation fixture\', \'active-generation-fixture\', \'published\', \'stream\', \'Active generation fixture.\', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())')->execute();
    $activeGenerationUri = bms_activitypub_generation_object_url(997, 2);
    $activeGenerationObject = json_encode(['id' => $activeGenerationUri, 'type' => 'Note', 'content' => '<p>Active generation fixture.</p>'], JSON_UNESCAPED_SLASHES);
    $activeInsert = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_local_objects') . ' (post_id, object_uri, object_type, content_hash, last_object_json, last_human_url, publication_generation, transition_sequence, published_at, updated_at, deleted_at, created_at) VALUES (997, :object_uri, \'Note\', :content_hash, :object_json, NULL, 2, 2, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL, UTC_TIMESTAMP())');
    $activeInsert->execute(['object_uri' => $activeGenerationUri, 'content_hash' => hash('sha256', 'active-generation-fixture'), 'object_json' => $activeGenerationObject]);
    $server = BmsApiTestServer::start($root, $root . '/index.php');
    $base = $server->base . '/index.php?__bonumark_route=';
    try {
        $actor = bms_api_smoke_http_request($base . 'activitypub_actor', 'GET', ['Accept: application/activity+json']);
        if ((int)$actor['status'] !== 200 || !str_starts_with(strtolower((string)($actor['headers']['content-type'] ?? '')), 'application/activity+json')
            || !str_contains((string)$actor['body'], '"inbox":"https://example.test/activitypub/inbox"')
            || str_contains((string)$actor['body'], 'private_key') || str_contains((string)$actor['body'], 'api-smoke-')) {
            throw new RuntimeException('The actor route failed ActivityPub negotiation or exposed private configuration.');
        }
        $jsonLd = bms_api_smoke_http_request($base . 'activitypub_actor', 'GET', ['Accept: application/ld+json; profile="https://www.w3.org/ns/activitystreams"']);
        if ((int)$jsonLd['status'] !== 200 || !str_starts_with(strtolower((string)($jsonLd['headers']['content-type'] ?? '')), 'application/ld+json')) {
            throw new RuntimeException('The actor route did not negotiate ActivityStreams JSON-LD.');
        }
        $ordinaryJson = bms_api_smoke_http_request($base . 'activitypub_actor', 'GET', ['Accept: application/json']);
        if ((int)$ordinaryJson['status'] !== 200 || !str_starts_with(strtolower((string)($ordinaryJson['headers']['content-type'] ?? '')), 'application/json')) {
            throw new RuntimeException('The actor route did not negotiate ordinary JSON.');
        }
        $head = bms_api_smoke_http_request($base . 'activitypub_actor', 'HEAD', ['Accept: application/activity+json']);
        if ((int)$head['status'] !== 200 || (string)$head['body'] !== '' || (int)($head['headers']['content-length'] ?? 0) < 1) {
            throw new RuntimeException('The actor HEAD response did not preserve GET metadata without a body.');
        }
        $method = bms_api_smoke_http_request($base . 'activitypub_actor', 'POST', ['Accept: application/activity+json']);
        if ((int)$method['status'] !== 405 || (string)($method['headers']['allow'] ?? '') !== 'GET, HEAD') {
            throw new RuntimeException('The read-only actor route did not reject an unsupported method.');
        }
        $unacceptable = bms_api_smoke_http_request($base . 'activitypub_actor', 'GET', ['Accept: text/html']);
        if ((int)$unacceptable['status'] !== 406) {
            throw new RuntimeException('The actor route did not reject an unacceptable media type.');
        }
        $webfingerUrl = $base . 'activitypub_webfinger&resource=' . rawurlencode('acct:admin@example.test');
        $jrd = bms_api_smoke_http_request($webfingerUrl, 'GET', ['Accept: application/jrd+json']);
        if ((int)$jrd['status'] !== 200 || !str_starts_with(strtolower((string)($jrd['headers']['content-type'] ?? '')), 'application/jrd+json')) {
            throw new RuntimeException('WebFinger did not return JRD for the owner identity.');
        }
        $foreign = bms_api_smoke_http_request($base . 'activitypub_webfinger&resource=' . rawurlencode('acct:other@example.test'), 'GET', ['Accept: application/jrd+json']);
        if ((int)$foreign['status'] !== 404) {
            throw new RuntimeException('WebFinger resolved an identity other than the intended owner.');
        }
        $inboxGet = bms_api_smoke_http_request($base . 'activitypub_inbox', 'GET', ['Accept: application/activity+json']);
        if ((int)$inboxGet['status'] !== 405 || (string)($inboxGet['headers']['allow'] ?? '') !== 'POST') {
            throw new RuntimeException('The signed inbox accepted a read method.');
        }
        $followers = bms_api_smoke_http_request($base . 'activitypub_followers', 'GET', ['Accept: application/activity+json']);
        if ((int)$followers['status'] !== 200 || !str_contains((string)$followers['body'], '"totalItems":0')) {
            throw new RuntimeException('The followers collection exposed a removed follower.');
        }
        $unpublished = bms_api_smoke_http_request($base . 'activitypub_object&post_id=999', 'GET', ['Accept: application/activity+json']);
        if ((int)$unpublished['status'] !== 404) {
            throw new RuntimeException('An unpublished or missing object was exposed.');
        }
        $tombstone = bms_api_smoke_http_request($base . 'activitypub_object&post_id=998', 'GET', ['Accept: application/activity+json']);
        $tombstoneDocument = json_decode((string)$tombstone['body'], true);
        if ((int)$tombstone['status'] !== 410 || (string)($tombstoneDocument['type'] ?? '') !== 'Tombstone'
            || (string)($tombstoneDocument['id'] ?? '') !== bms_activitypub_generation_object_url(998, 1)) {
            throw new RuntimeException('A retired publication generation did not dereference as a Tombstone with HTTP 410.');
        }
        $activeGeneration = bms_api_smoke_http_request($base . 'activitypub_object&post_id=997&generation=2', 'GET', ['Accept: application/activity+json']);
        $activeGenerationDocument = json_decode((string)$activeGeneration['body'], true);
        if ((int)$activeGeneration['status'] !== 200 || (string)($activeGenerationDocument['type'] ?? '') !== 'Note'
            || (string)($activeGenerationDocument['id'] ?? '') !== $activeGenerationUri) {
            throw new RuntimeException('An active later publication generation was not dereferenceable by its generation-aware URI.');
        }

        bms_api_smoke_set_setting('activitypub_enabled', '0');
        $disabledActor = bms_api_smoke_http_request($base . 'activitypub_actor', 'GET', ['Accept: application/activity+json']);
        $profile = bms_api_smoke_http_request($base . 'profile&user=admin', 'GET', ['Accept: text/html']);
        $apiStatus = bms_api_smoke_http_request($base . 'api_status', 'GET', ['Accept: application/json']);
        if ((int)$disabledActor['status'] !== 404 || (int)$profile['status'] !== 200 || (int)$apiStatus['status'] !== 200) {
            throw new RuntimeException('Disabling ActivityPub changed an existing Profile or Remote API route.');
        }
    } catch (Throwable $e) {
        fwrite(STDERR, $server->stop());
        throw $e;
    } finally {
        $server->stop();
    }
}

function bms_api_smoke_set_setting(string $key, string $value): void
{
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('settings') . ' (setting_key, setting_value, updated_at) VALUES (:setting_key, :setting_value, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()');
    $stmt->execute(['setting_key' => $key, 'setting_value' => $value]);
}

function bms_api_smoke_copy_tree(string $source, string $destination): void
{
    if (!mkdir($destination, 0700, true) && !is_dir($destination)) {
        throw new RuntimeException('Could not create temporary workspace.');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $relative = str_replace('\\', '/', substr($item->getPathname(), strlen($source) + 1));
        if ($relative === '_bonumark_stream/config.php' || $relative === '_bonumark_stream/installed.lock') {
            continue;
        }
        $target = $destination . DIRECTORY_SEPARATOR . $relative;
        if ($item->isDir()) {
            if (!is_dir($target) && !mkdir($target, 0700, true) && !is_dir($target)) {
                throw new RuntimeException('Could not create temporary directory: ' . $relative);
            }
        } elseif ($item->isFile()) {
            $targetDir = dirname($target);
            if (!is_dir($targetDir) && !mkdir($targetDir, 0700, true) && !is_dir($targetDir)) {
                throw new RuntimeException('Could not create temporary directory: ' . $targetDir);
            }
            if (!copy($item->getPathname(), $target)) {
                throw new RuntimeException('Could not copy file into temporary workspace: ' . $relative);
            }
        }
    }
}
