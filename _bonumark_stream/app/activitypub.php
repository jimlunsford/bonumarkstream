<?php

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/secrets.php';
require_once __DIR__ . '/activitypub-security.php';
require_once __DIR__ . '/activitypub-serialization.php';
require_once __DIR__ . '/activitypub-delivery.php';
require_once __DIR__ . '/activitypub-interactions.php';
require_once __DIR__ . '/activitypub-owner.php';
require_once __DIR__ . '/activitypub-operations.php';
require_once __DIR__ . '/activitypub-inbox.php';

/**
 * ActivityPub foundation.
 *
 * These helpers provide the default-off capability boundary, encrypted
 * signing-key storage, and durable local federation state. Remote publication
 * delivery remains isolated in the scheduled worker.
 */

function bms_activitypub_enabled(): bool
{
    return (string)bms_setting_or_config('activitypub_enabled') === '1';
}

function bms_activitypub_actor_retirement(): ?array
{
    if (!bms_is_installed() || !bms_has_database_config()) {
        return null;
    }
    try {
        $stmt = bms_db()->query("SELECT * FROM " . bms_table('activitypub_local_actor_lifecycle') . " WHERE lifecycle_state = 'retired' ORDER BY id DESC LIMIT 1");
        $row = $stmt ? $stmt->fetch() : false;
        return is_array($row) ? $row : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_activitypub_actor_retirement', $e);
        return null;
    }
}

function bms_activitypub_actor_is_retired(): bool
{
    return is_array(bms_activitypub_actor_retirement());
}

function bms_activitypub_operational_state(): string
{
    if (bms_activitypub_actor_is_retired()) {
        return 'retired';
    }
    if (!bms_activitypub_enabled()) {
        return (string)bms_setting_or_config('activitypub_deactivated', '0') === '1' ? 'deactivated' : 'disabled';
    }
    return (string)bms_setting_or_config('activitypub_paused', '0') === '1' ? 'paused' : 'active';
}

function bms_activitypub_delivery_suspended(): bool
{
    return (string)bms_setting_or_config('activitypub_delivery_suspended', '0') === '1';
}

function bms_activitypub_accepts_inbox(): bool
{
    return bms_activitypub_enabled() && bms_activitypub_operational_state() === 'active';
}

function bms_activitypub_records_publications(): bool
{
    return bms_activitypub_enabled() && bms_activitypub_operational_state() === 'active';
}

/** The newest publication event ActivityPub has recorded, or 0. */
function bms_activitypub_newest_publication_event(): int
{
    return (int)bms_db()->query('SELECT MAX(id) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
}

/** How many Stream Posts have a delivery to a follower from the publication events after $after. */
function bms_activitypub_queued_posts(int $after): int
{
    $statement = bms_db()->prepare('SELECT COUNT(DISTINCT e.post_id) FROM ' . bms_table('activitypub_publication_events') . ' AS e INNER JOIN ' . bms_table('activitypub_deliveries') . ' AS d ON d.event_id = e.id WHERE e.id > ?');
    $statement->execute([$after]);
    return (int)$statement->fetchColumn();
}

/**
 * What an import says of the followers, for Import and Markdown Folders: how
 * many Stream Posts it queued for them, when the owner chose to send them. A
 * post followers have as it is, one that stays on this site, and a draft are
 * not sent. $from is what the count is of, such as " from this import".
 */
function bms_activitypub_import_queue_text(bool $federate, int $queued, string $from = ''): string
{
    if ($queued > 0) {
        return ' ' . $queued . ' Stream Post(s)' . $from . ' were queued for your fediverse followers.';
    }
    return $federate
        ? ' No Stream Post' . $from . ' was queued for your fediverse followers.'
        : ' Nothing' . $from . ' was sent to your fediverse followers.';
}

function bms_activitypub_runs_deliveries(): bool
{
    return bms_activitypub_enabled()
        && bms_activitypub_operational_state() === 'active'
        && !bms_activitypub_delivery_suspended();
}

function bms_activitypub_has_federation_history(): bool
{
    foreach (['activitypub_publication_events', 'activitypub_followers', 'activitypub_following', 'activitypub_inbox_receipts'] as $table) {
        $stmt = bms_db()->query('SELECT 1 FROM ' . bms_table($table) . ' LIMIT 1');
        if ($stmt && $stmt->fetchColumn() !== false) {
            return true;
        }
    }
    return false;
}

function bms_activitypub_configured_base_url(?string $baseUrl = null): array
{
    $baseUrl = trim($baseUrl ?? (string)bms_setting_or_config('base_url'));
    if ($baseUrl === '') {
        return ['ok' => false, 'message' => 'A canonical base URL must be configured before ActivityPub can be enabled.'];
    }
    $parts = parse_url($baseUrl);
    if (!is_array($parts)
        || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || trim((string)($parts['host'] ?? '')) === ''
        || isset($parts['user'])
        || isset($parts['pass'])
        || isset($parts['query'])
        || isset($parts['fragment'])) {
        return ['ok' => false, 'message' => 'ActivityPub requires an absolute canonical HTTPS URL without credentials, a query string, or a fragment.'];
    }
    return ['ok' => true, 'message' => 'The configured canonical site URL is suitable for ActivityPub identity.'];
}

function bms_activitypub_webfinger_routing_capability(?string $baseUrl = null, ?string $basePath = null): array
{
    $url = bms_activitypub_configured_base_url($baseUrl);
    if (empty($url['ok'])) {
        return $url;
    }
    $basePath = trim($basePath ?? (string)bms_setting_or_config('base_path'));
    $urlPath = trim((string)(parse_url(trim($baseUrl ?? (string)bms_setting_or_config('base_url')), PHP_URL_PATH) ?? ''), '/');
    if (trim($basePath, '/') !== '' || $urlPath !== '') {
        return [
            'ok' => false,
            'message' => 'This installation uses a subdirectory. WebFinger must still be mapped at the domain root before ActivityPub can be enabled.',
        ];
    }
    return ['ok' => true, 'message' => 'The installation can serve WebFinger discovery from the domain root.'];
}

function bms_activitypub_scheduled_runner_capability(): array
{
    if (!function_exists('bms_scheduled_tasks_status')) {
        return ['ok' => false, 'message' => 'The scheduled-task runner is unavailable.'];
    }
    $status = bms_scheduled_tasks_status();
    $lastSource = (string)($status['last_source'] ?? '');
    $lastStatus = (string)($status['last_status'] ?? '');
    $durableSource = in_array($lastSource, ['server_cron', 'web_cron'], true);
    $expectedMinutes = max(1, (int)($status['expected_interval_minutes'] ?? 5));
    $thresholdSeconds = max(900, $expectedMinutes * 60 * 3);
    $history = function_exists('bms_scheduled_tasks_history') ? bms_scheduled_tasks_history(100) : [];
    $recentDurableHistory = bms_activitypub_recent_durable_task_history($history, $thresholdSeconds);
    if (!empty($status['web_cron_enabled'])
        || (($status['status'] ?? '') === 'healthy' && $durableSource && $lastStatus === 'completed')
        || $recentDurableHistory) {
        return ['ok' => true, 'message' => 'A dependable scheduled-task runner is configured or has run recently.'];
    }
    return ['ok' => false, 'message' => 'Configure server cron or authenticated web cron before enabling federation delivery. Browser and public-traffic fallbacks are not dependable delivery workers.'];
}

function bms_activitypub_recent_durable_task_history(array $history, int $thresholdSeconds, ?int $now = null): bool
{
    $now = $now ?? time();
    $thresholdSeconds = max(1, $thresholdSeconds);
    foreach ($history as $run) {
        if (!is_array($run)
            || !in_array((string)($run['source'] ?? ''), ['server_cron', 'web_cron'], true)
            || (string)($run['status'] ?? '') !== 'completed') {
            continue;
        }
        $timestamp = bms_parse_timestamp(trim((string)($run['completed_at'] ?? '')), bms_utc_timezone());
        if ($timestamp !== null && $timestamp <= $now + 300 && max(0, $now - $timestamp) <= $thresholdSeconds) {
            return true;
        }
    }
    return false;
}

/**
 * System Check's row for ActivityPub's outbound requests, or, for a retired
 * actor, for its final Actor Delete delivery. They need PHP cURL built with
 * libcurl 7.49 or later (bms_outbound_curl_state()).
 */
function bms_activitypub_outbound_http_check_item(bool $retired): array
{
    $state = bms_outbound_curl_state();
    if ($retired) {
        return ['label' => 'Retired actor outbound HTTP', 'status' => $state === 'ready' ? 'pass' : 'fail', 'message' => match ($state) {
            'ready' => 'PHP cURL remains available for final Actor Delete delivery.',
            'old' => 'PHP cURL built with libcurl 7.49 or later is required to finish Actor Delete delivery.',
            default => 'PHP cURL is required to finish Actor Delete delivery.',
        }];
    }
    return ['label' => 'ActivityPub outbound HTTP', 'status' => $state === 'ready' ? 'pass' : 'fail', 'message' => match ($state) {
        'ready' => 'PHP cURL is available for signed federation requests.',
        'old' => 'ActivityPub requires PHP cURL built with libcurl 7.49 or later for outbound federation requests.',
        default => 'ActivityPub requires PHP cURL for outbound federation requests.',
    }];
}

function bms_activitypub_system_check_items(): array
{
    if (bms_activitypub_actor_is_retired()) {
        $retirement = bms_activitypub_actor_retirement();
        $pending = 0;
        if (is_array($retirement)) {
            $stmt = bms_db()->prepare("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'actor_delete' AND activity_uri = :activity_uri AND status IN ('pending', 'retry', 'processing', 'dead')");
            $stmt->execute(['activity_uri' => (string)$retirement['delete_activity_uri']]);
            $pending = (int)$stmt->fetchColumn();
        }
        $keyHealth = bms_activitypub_signing_key_health();
        $runner = bms_activitypub_scheduled_runner_capability();
        return [
            ['label' => 'ActivityPub actor identity', 'status' => 'warn', 'message' => 'The site actor URI is permanently retired. It cannot be re-enabled, and actor discovery now returns a Tombstone.'],
            ['label' => 'Actor Delete delivery', 'status' => $pending === 0 ? 'pass' : 'warn', 'message' => $pending === 0 ? 'Final Actor Delete delivery has no unfinished or dead targets.' : $pending . ' final Actor Delete target(s) remain unfinished or require review.'],
            ['label' => 'Retired actor signing key', 'status' => !empty($keyHealth['ok']) ? 'pass' : 'fail', 'message' => (string)$keyHealth['message']],
            bms_activitypub_outbound_http_check_item(true),
            ['label' => 'Retired actor scheduled delivery', 'status' => $pending === 0 || !empty($runner['ok']) ? 'pass' : 'warn', 'message' => $pending === 0 ? 'No final Actor Delete work remains.' : (string)$runner['message']],
        ];
    }
    if (!bms_activitypub_enabled()) {
        return [[
            'label' => 'ActivityPub',
            'status' => 'pass',
            'message' => 'ActivityPub is disabled. Normal Bonumark publishing is unaffected.',
        ]];
    }

    $url = bms_activitypub_configured_base_url();
    $routing = bms_activitypub_webfinger_routing_capability();
    $openssl = function_exists('openssl_pkey_new')
        && function_exists('openssl_pkey_export')
        && function_exists('openssl_encrypt')
        && function_exists('openssl_decrypt');
    $saltUsable = bms_secret_salt() !== '';
    $runner = bms_activitypub_scheduled_runner_capability();
    try {
        $owner = bms_activitypub_public_owner_user();
    } catch (Throwable $e) {
        $owner = null;
    }
    $keyHealth = bms_activitypub_signing_key_health();
    $operationalState = bms_activitypub_operational_state();
    $deliverySuspended = bms_activitypub_delivery_suspended();
    $queueIssues = bms_activitypub_queue_issues(500);

    return [
        ['label' => 'ActivityPub canonical URL', 'status' => !empty($url['ok']) ? 'pass' : 'fail', 'message' => (string)$url['message']],
        ['label' => 'ActivityPub operational state', 'status' => $operationalState === 'active' && !$deliverySuspended ? 'pass' : 'warn', 'message' => $operationalState === 'paused' ? 'Federation is paused. Identity remains discoverable, but inbox processing, publication recording, and delivery are stopped.' : ($deliverySuspended ? 'Outbound federation delivery is suspended. Discovery, inbox processing, and durable local activity recording continue.' : 'Federation is active.')],
        ['label' => 'ActivityPub WebFinger routing', 'status' => !empty($routing['ok']) ? 'pass' : 'fail', 'message' => (string)$routing['message']],
        ['label' => 'ActivityPub owner identity', 'status' => is_array($owner) ? 'pass' : 'fail', 'message' => is_array($owner) ? 'The public Admin profile is available as the stable site actor.' : 'ActivityPub requires an active Admin account with a public Profile.'],
        ['label' => 'ActivityPub cryptography', 'status' => $openssl && $saltUsable ? 'pass' : 'fail', 'message' => $openssl && $saltUsable ? 'OpenSSL and the installation secret are available for protected signing keys.' : 'ActivityPub requires OpenSSL and a high-entropy installation security salt.'],
        ['label' => 'ActivityPub signing identity', 'status' => !empty($keyHealth['ok']) ? 'pass' : 'warn', 'message' => (string)$keyHealth['message']],
        bms_activitypub_outbound_http_check_item(false),
        ['label' => 'ActivityPub request headers', 'status' => function_exists('getallheaders') || isset($_SERVER) ? 'pass' : 'warn', 'message' => 'Bonumark reads Signature, Signature-Input, Digest, Content-Digest, Authorization, Host, Content-Type, and Content-Length from the PHP request environment. Reverse proxies must forward them unchanged.'],
        ['label' => 'ActivityPub scheduled delivery', 'status' => !empty($runner['ok']) ? 'pass' : 'warn', 'message' => (string)$runner['message']],
        ['label' => 'ActivityPub queue consistency', 'status' => $queueIssues === [] ? 'pass' : 'warn', 'message' => $queueIssues === [] ? 'No stuck, orphaned, malformed, unsafe, or duplicate delivery rows were detected.' : count($queueIssues) . ' delivery consistency finding(s) require review in Admin ActivityPub operations.'],
    ];
}

function bms_activitypub_key_encryption_key(): string
{
    $key = bms_secret_key('activitypub-key');
    if ($key === '') {
        throw new RuntimeException('A high-entropy installation security salt is required to protect ActivityPub signing keys.');
    }
    return $key;
}

/** Seal a signing key's private half with $encryptionKey (secrets.php). */
function bms_activitypub_encrypt_private_key_with_key(string $privateKey, string $encryptionKey): string
{
    try {
        return bms_secret_seal($privateKey, $encryptionKey, 'bonumark-stream-activitypub-key-v1');
    } catch (BmsSecretException $e) {
        throw match ($e->reason()) {
            'openssl' => new RuntimeException('OpenSSL encryption is unavailable.'),
            'key' => new InvalidArgumentException('ActivityPub private-key encryption requires a 32-byte key.'),
            'encode' => new RuntimeException('The encrypted ActivityPub private key could not be encoded.'),
            default => new RuntimeException('The ActivityPub private key could not be encrypted.'),
        };
    }
}

function bms_activitypub_encrypt_private_key(string $privateKey): string
{
    return bms_activitypub_encrypt_private_key_with_key($privateKey, bms_activitypub_key_encryption_key());
}

/** Open a signing key's private half sealed with $encryptionKey (secrets.php). */
function bms_activitypub_decrypt_private_key_with_key(string $payload, string $encryptionKey): string
{
    try {
        return bms_secret_open($payload, $encryptionKey, 'bonumark-stream-activitypub-key-v1');
    } catch (BmsSecretException $e) {
        throw match ($e->reason()) {
            'openssl' => new RuntimeException('OpenSSL decryption is unavailable.'),
            'format' => new RuntimeException('The encrypted ActivityPub private key format is invalid.'),
            'damaged' => new RuntimeException('The encrypted ActivityPub private key payload is invalid.'),
            'key' => new InvalidArgumentException('ActivityPub private-key decryption requires a 32-byte key.'),
            default => new RuntimeException('The ActivityPub private key could not be decrypted.'),
        };
    }
}

function bms_activitypub_decrypt_private_key(string $payload): string
{
    return bms_activitypub_decrypt_private_key_with_key($payload, bms_activitypub_key_encryption_key());
}

function bms_activitypub_generate_signing_key(): array
{
    if (!function_exists('openssl_pkey_new') || !function_exists('openssl_pkey_export')) {
        throw new RuntimeException('OpenSSL key generation is unavailable.');
    }
    $resource = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    if ($resource === false) {
        throw new RuntimeException('The ActivityPub signing key could not be generated.');
    }
    $privateKey = '';
    if (!openssl_pkey_export($resource, $privateKey)) {
        throw new RuntimeException('The ActivityPub private key could not be exported.');
    }
    $details = openssl_pkey_get_details($resource);
    $publicKey = is_array($details) ? trim((string)($details['key'] ?? '')) : '';
    if ($publicKey === '') {
        throw new RuntimeException('The ActivityPub public key could not be exported.');
    }
    $probe = random_bytes(32);
    $signature = '';
    if (!openssl_sign($probe, $signature, $privateKey, OPENSSL_ALGO_SHA256)
        || openssl_verify($probe, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
        throw new RuntimeException('The generated ActivityPub signing key did not pass its cryptographic self-test.');
    }
    return ['algorithm' => 'rsa-sha256', 'public_key_pem' => $publicKey, 'private_key_pem' => $privateKey];
}

function bms_activitypub_create_signing_key(): array
{
    if (bms_activitypub_actor_is_retired()) {
        throw new RuntimeException('The retired ActivityPub actor cannot receive a new signing key.');
    }
    $key = bms_activitypub_generate_signing_key();
    $token = bin2hex(random_bytes(16));
    $pdo = bms_db();
    $pdo->beginTransaction();
    try {
        $pdo->exec("UPDATE " . bms_table('activitypub_keys') . " SET status = 'retired', retired_at = UTC_TIMESTAMP() WHERE status = 'active'");
        $stmt = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_keys') . ' (key_token, algorithm, public_key_pem, private_key_encrypted, status, created_at, retired_at) VALUES (:key_token, :algorithm, :public_key_pem, :private_key_encrypted, :status, UTC_TIMESTAMP(), NULL)');
        $stmt->execute([
            'key_token' => $token,
            'algorithm' => (string)$key['algorithm'],
            'public_key_pem' => (string)$key['public_key_pem'],
            'private_key_encrypted' => bms_activitypub_encrypt_private_key((string)$key['private_key_pem']),
            'status' => 'active',
        ]);
        $id = (int)$pdo->lastInsertId();
        $pdo->commit();
        return ['id' => $id, 'key_token' => $token, 'algorithm' => (string)$key['algorithm'], 'public_key_pem' => (string)$key['public_key_pem'], 'status' => 'active'];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function bms_activitypub_active_signing_key(bool $includePrivate = false): ?array
{
    $stmt = bms_db()->query("SELECT * FROM " . bms_table('activitypub_keys') . " WHERE status = 'active' ORDER BY id DESC LIMIT 1");
    $key = $stmt ? $stmt->fetch() : false;
    if (!is_array($key)) {
        return null;
    }
    if ($includePrivate) {
        $key['private_key_pem'] = bms_activitypub_decrypt_private_key((string)($key['private_key_encrypted'] ?? ''));
    }
    unset($key['private_key_encrypted']);
    return $key;
}

function bms_activitypub_signing_key_health(): array
{
    try {
        $key = bms_activitypub_active_signing_key(true);
        if (!is_array($key)) {
            return ['ok' => false, 'code' => 'missing', 'message' => 'No active ActivityPub signing key exists.'];
        }
        $privateKey = trim((string)($key['private_key_pem'] ?? ''));
        $publicKey = trim((string)($key['public_key_pem'] ?? ''));
        $probe = random_bytes(32);
        $signature = '';
        if ($privateKey === '' || $publicKey === ''
            || !openssl_sign($probe, $signature, $privateKey, OPENSSL_ALGO_SHA256)
            || openssl_verify($probe, $signature, $publicKey, OPENSSL_ALGO_SHA256) !== 1) {
            return ['ok' => false, 'code' => 'unusable', 'message' => 'The active ActivityPub signing key is unusable or its key pair does not match. Rotate it to recover delivery.'];
        }
        return ['ok' => true, 'code' => 'healthy', 'message' => 'The active ActivityPub signing key decrypted successfully and passed a sign/verify self-test.'];
    } catch (Throwable $e) {
        return ['ok' => false, 'code' => 'unusable', 'message' => 'The active ActivityPub signing key cannot be decrypted or used. Rotate it to recover delivery.'];
    }
}

function bms_activitypub_signing_key_rows(int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    $stmt = bms_db()->query('SELECT id, key_token, algorithm, status, created_at, retired_at FROM ' . bms_table('activitypub_keys') . ' ORDER BY id DESC LIMIT ' . $limit);
    return $stmt ? ($stmt->fetchAll() ?: []) : [];
}

function bms_activitypub_public_owner_user(): ?array
{
    if (!bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->query('SELECT id, username, display_name, role, status, bio, website, social_links, profile_visibility, avatar_path, created_at, updated_at FROM ' . bms_table('users') . " WHERE role = 'admin' AND status = 'active' AND profile_visibility <> 'private' ORDER BY id ASC LIMIT 1");
    $owner = $stmt ? $stmt->fetch() : false;
    return is_array($owner) ? $owner : null;
}

/**
 * What the choice of who sees $user's Profile does to the site's ActivityPub
 * account, said beside that choice, or '' when it does nothing: ActivityPub is
 * off, or the Profile is a commenter's.
 */
function bms_activitypub_profile_visibility_note(array $user): string
{
    return bms_activitypub_enabled() && (string)($user['role'] ?? '') === 'admin'
        ? 'ActivityPub is on: while your Profile is private, people on other servers can’t find or follow you. Your posts still go to the followers you have.' : '';
}

function bms_activitypub_published_stream_count(): int
{
    $stmt = bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('posts') . " p WHERE p.post_type = 'stream' AND p.status = 'published' AND NOT EXISTS (SELECT 1 FROM " . bms_table('activitypub_local_objects') . " lo WHERE lo.post_id = p.id AND lo.deleted_at IS NOT NULL AND lo.publication_generation = (SELECT MAX(current_lo.publication_generation) FROM " . bms_table('activitypub_local_objects') . ' current_lo WHERE current_lo.post_id = p.id))');
    return $stmt ? max(0, (int)$stmt->fetchColumn()) : 0;
}

function bms_activitypub_published_stream_posts(int $page = 1, int $perPage = 20): array
{
    $page = max(1, $page);
    $perPage = max(1, min(100, $perPage));
    $offset = ($page - 1) * $perPage;
    $stmt = bms_db()->query('SELECT p.* FROM ' . bms_table('posts') . " p WHERE p.post_type = 'stream' AND p.status = 'published' AND NOT EXISTS (SELECT 1 FROM " . bms_table('activitypub_local_objects') . " lo WHERE lo.post_id = p.id AND lo.deleted_at IS NOT NULL AND lo.publication_generation = (SELECT MAX(current_lo.publication_generation) FROM " . bms_table('activitypub_local_objects') . " current_lo WHERE current_lo.post_id = p.id)) ORDER BY COALESCE(p.published_at, p.created_at) DESC, p.id DESC LIMIT {$perPage} OFFSET {$offset}");
    $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
    $pages = [];
    foreach (array_filter($rows, 'is_array') as $row) {
        $page = bms_database_row_to_content_page($row);
        $postId = (int)($row['id'] ?? 0);
        $localObject = bms_activitypub_local_object($postId);
        if (is_array($localObject) && trim((string)($localObject['deleted_at'] ?? '')) === '') {
            $generation = max(1, (int)($localObject['publication_generation'] ?? 1));
            $page['activitypub_object_uri'] = (string)$localObject['object_uri'];
            $page['activitypub_publication_generation'] = $generation;
            $event = bms_db()->prepare("SELECT activity_uri FROM " . bms_table('activitypub_publication_events') . " WHERE post_id = :post_id AND publication_generation = :generation AND event_type = 'published' AND status <> 'observed' ORDER BY id ASC LIMIT 1");
            $event->execute(['post_id' => $postId, 'generation' => $generation]);
            $activityUri = trim((string)($event->fetchColumn() ?: ''));
            if ($activityUri !== '') {
                $page['activitypub_create_activity_uri'] = $activityUri;
            }
        }
        $pages[] = $page;
    }
    return $pages;
}

function bms_activitypub_find_published_stream_post(int $postId): ?array
{
    if ($postId < 1) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id AND post_type = :post_type AND status = :status LIMIT 1');
    $stmt->execute([
        'id' => $postId,
        'post_type' => 'stream',
        'status' => 'published',
    ]);
    $row = $stmt->fetch();
    return is_array($row) ? bms_database_row_to_content_page($row) : null;
}

function bms_activitypub_record_publication_transition(array $transition): void
{
    if ((string)($transition['post_type'] ?? '') !== 'stream') {
        return;
    }
    bms_activitypub_count_import_as_told($transition);
    if (!bms_activitypub_records_publications()) {
        if (is_array(bms_activitypub_local_object((int)($transition['post_id'] ?? 0)))) {
            bms_activitypub_start_catch_up();
        }
        bms_activitypub_withhold_unrecorded_publication($transition);
        return;
    }
    if (bms_activitypub_transition_is_withheld($transition)) {
        return;
    }
    bms_activitypub_record_actionable_publication_transition($transition);
}

/**
 * When an import that isn't to be sent changes a published post followers
 * have, count the post as told as the import leaves it: what they were told
 * is then compared with this text, so neither Resume nor a save that changes
 * nothing sends the import's text to them. The next edit by the owner differs
 * from it, and is told with the whole post. Where a change of the owner's own
 * still waits for Resume, nothing is counted, and the post is told then.
 */
function bms_activitypub_count_import_as_told(array $transition): void
{
    $import = $transition['import'] ?? null;
    $before = $transition['before'] ?? null;
    $after = $transition['after'] ?? null;
    if (!is_array($import) || !empty($import['federate']) || !is_array($before) || !is_array($after)
        || (string)$before['status'] !== 'published' || (string)$after['status'] !== 'published') {
        return;
    }
    $object = bms_activitypub_local_object((int)($transition['post_id'] ?? 0));
    if (!is_array($object) || trim((string)($object['deleted_at'] ?? '')) !== '') {
        return;
    }
    $waits = !bms_activitypub_records_publications() || (string)bms_setting('activitypub_catch_up', '') !== '';
    if ($waits && (string)$before['updated_at'] >= (string)bms_setting('activitypub_paused_at', '')
        && !bms_activitypub_state_is_told($object, $before, (string)($transition['before_earlier_hash'] ?? ''))) {
        return;
    }
    // The time stays: an edit stored in the same moment is still looked at.
    bms_db()->prepare('UPDATE ' . bms_table('activitypub_local_objects') . ' SET content_hash = :content_hash WHERE id = :id AND deleted_at IS NULL')
        ->execute(['content_hash' => (string)$after['content_hash'], 'id' => (int)$object['id']]);
}

/**
 * Whether followers were told of a post as $state (bms_publication_state())
 * has it, by $object, the stored row of what they were told. The hash an
 * earlier version stored leaves the place of a check-in out: $earlierHash is
 * that one of $state. It says that nothing changed only of a post that wasn't
 * saved since: any other may show its place another way now, and is told.
 */
function bms_activitypub_state_is_told(array $object, array $state, string $earlierHash): bool
{
    $told = (string)$object['content_hash'];
    $slug = rawurldecode(basename((string)parse_url((string)$object['last_human_url'], PHP_URL_PATH)));
    return (hash_equals($told, (string)$state['content_hash'])
            || ((string)$state['updated_at'] <= (string)$object['updated_at'] && hash_equals($told, $earlierHash)))
        && ($slug === '' || hash_equals($slug, (string)$state['slug']));
}

/**
 * Have the scheduled tasks look at every post followers have, once
 * ActivityPub records publications again (bms_activitypub_catch_up()). The
 * setting holds the last local object looked at, and is empty when there is
 * nothing to do.
 */
function bms_activitypub_start_catch_up(): void
{
    bms_set_setting('activitypub_catch_up', '0');
}

/**
 * Admin turned ActivityPub on or off, or paused or resumed it: $recorded says
 * whether it recorded publications before. The time a pause began is kept, so
 * that only posts changed since are looked at after it.
 */
function bms_activitypub_recording_changed(bool $recorded): void
{
    $records = bms_activitypub_records_publications();
    if ($recorded && !$records && (string)bms_setting('activitypub_catch_up', '') === '') {
        bms_set_setting('activitypub_paused_at', gmdate('Y-m-d H:i:s'));
    } elseif (!$recorded && $records) {
        bms_activitypub_start_catch_up();
    }
}

/**
 * After a pause, tell followers of the posts they have that changed
 * meanwhile, at most $limit posts looked at in a run: a Delete for one that
 * isn't published any more, and an Update for one whose text, pictures or
 * address was changed. A post published meanwhile is not sent. One that
 * wasn't changed since the pause began, or since followers were last told, is
 * passed over, so a version that renders posts a little differently sends
 * nothing for it. So is one that only an import changed which wasn't to be
 * sent (bms_activitypub_count_import_as_told()).
 */
function bms_activitypub_catch_up(int $limit = 50): array
{
    $after = (string)bms_setting('activitypub_catch_up', '');
    if ($after === '' || !bms_activitypub_records_publications()) {
        return ['ok' => true, 'count' => 0, 'message' => ''];
    }
    $limit = max(1, min(500, $limit));
    $since = (string)bms_setting('activitypub_paused_at', '');
    $stmt = bms_db()->prepare('SELECT o.id, o.post_id, o.content_hash, o.last_human_url, o.updated_at, p.id AS published_id FROM ' . bms_table('activitypub_local_objects') . ' o LEFT JOIN ' . bms_table('posts') . " p ON p.id = o.post_id AND p.post_type = 'stream' AND p.status = 'published'"
        . ' WHERE o.id > :after AND o.deleted_at IS NULL AND (p.id IS NULL OR (p.updated_at >= o.updated_at AND p.updated_at >= :since)) ORDER BY o.id ASC LIMIT ' . $limit);
    $stmt->execute(['after' => (int)$after, 'since' => $since !== '' ? $since : '1000-01-01 00:00:00']);
    $rows = $stmt->fetchAll() ?: [];
    $told = 0;
    $failed = str_ends_with($after, '!');
    foreach ($rows as $row) {
        try {
            $told += bms_activitypub_catch_up_post($row) ? 1 : 0;
        } catch (Throwable $e) {
            $failed = true;
            error_log('Bonumark Stream could not tell followers of a post changed during a pause: ' . $e->getMessage());
        }
    }
    if (count($rows) === $limit) {
        bms_set_setting('activitypub_catch_up', (int)end($rows)['id'] . ($failed ? '!' : ''));
    } elseif ($failed) {
        // Those that were told are passed over the next time.
        bms_activitypub_start_catch_up();
    } else {
        bms_set_setting('activitypub_catch_up', '');
        bms_set_setting('activitypub_paused_at', '');
    }
    return ['ok' => !$failed, 'count' => $told, 'message' => ($told > 0 ? 'Followers are told of ' . $told . ' post' . ($told === 1 ? '' : 's') . ' changed while ActivityPub was paused.' : '')
        . ($failed ? ' A post changed while ActivityPub was paused could not be announced. The next run tries again.' : '')];
}

/** One post of bms_activitypub_catch_up(): whether an Update or a Delete was recorded for it. */
function bms_activitypub_catch_up_post(array $row): bool
{
    $postId = (int)$row['post_id'];
    $slug = rawurldecode(basename((string)parse_url((string)$row['last_human_url'], PHP_URL_PATH)));
    $before = ['post_id' => $postId, 'post_type' => 'stream', 'status' => 'published', 'slug' => $slug, 'content_hash' => (string)$row['content_hash']];
    $post = $row['published_id'] !== null ? bms_activitypub_find_published_stream_post($postId) : null;
    if ($post === null) {
        return bms_activitypub_record_actionable_publication_transition(['event_type' => 'unpublished', 'source' => 'resumed', 'post_id' => $postId, 'post_type' => 'stream', 'slug' => $slug, 'content_hash' => $before['content_hash'], 'before' => $before, 'after' => null]);
    }
    $state = (array)bms_publication_state($post);
    if (bms_activitypub_state_is_told($row, $state, (string)(bms_publication_state($post, false)['content_hash'] ?? ''))) {
        return false;
    }
    // A Publish of a post followers have is an Update, when it differs from
    // what they were sent (bms_activitypub_store_publication_transition()).
    return bms_activitypub_record_actionable_publication_transition(['event_type' => 'published', 'source' => 'resumed', 'post_id' => $postId, 'post_type' => 'stream', 'slug' => (string)$state['slug'], 'content_hash' => (string)$state['content_hash'], 'before' => $before, 'after' => $state]);
}

/**
 * What Admin adds when posts are moved to Drafts or Trash while ActivityPub is
 * paused: that followers, who have one of $postIds, hear of it later.
 *
 * @param list<int> $postIds
 */
function bms_activitypub_withdrawal_notice(array $postIds): string
{
    if (bms_activitypub_operational_state() !== 'paused') {
        return '';
    }
    foreach ($postIds as $postId) {
        $object = bms_activitypub_local_object((int)$postId);
        if (is_array($object) && trim((string)($object['deleted_at'] ?? '')) === '') {
            return ' ActivityPub is paused: your fediverse followers hear of it after you resume it.';
        }
    }
    return '';
}

/**
 * Followers receive a Stream Post when it is published while ActivityPub
 * records publications, or when the owner sends it to them as a new post.
 *
 * A post is withheld, and records no Create, Update, or Delete when it is
 * edited, unpublished, republished, restored, trashed, or deleted, when:
 *
 * - an import the owner did not choose to federate wrote it already
 *   published, or the transition is made by such an import;
 * - it was public while ActivityPub was not recording publications, before
 *   ActivityPub was enabled or while it was paused, and has never federated
 *   (see bms_activitypub_withhold_unrecorded_publication() and migration
 *   0031); or
 * - it is edited, unpublished, or deleted without ever having federated:
 *   followers never received it, so there is nothing to update or delete.
 *
 * Such a post is marked once it is moved to Drafts or Trash, so it stays
 * withheld when it is published again. An edit doesn't mark it, nor does a
 * withdrawal when the post is published again by the time it is recorded: a
 * Publish stored at the same moment can have yet to be recorded, and sends
 * the post as it is by then. Without one, the editor still says that
 * followers never got the post (bms_activitypub_post_federation_status()).
 *
 * A Stream Post that has never federated and is not withheld, such as a new
 * draft, an imported draft, or a scheduled post, sends Create when it is
 * published. A post that has federated keeps the normal lifecycle, and so
 * does a withheld post that somehow has a live generation, so remote copies
 * are still updated and deleted.
 */
function bms_activitypub_transition_is_withheld(array $transition): bool
{
    $import = $transition['import'] ?? null;
    if (is_array($import) && empty($import['federate'])) {
        return true;
    }
    $postId = (int)($transition['post_id'] ?? 0);
    if ($postId < 1) {
        return false;
    }
    if (bms_post_federation_withheld($postId)) {
        $localObject = bms_activitypub_local_object($postId);
        return !is_array($localObject) || trim((string)($localObject['deleted_at'] ?? '')) !== '';
    }
    if ((string)($transition['event_type'] ?? '') === 'published' || bms_activitypub_post_has_publication_history($postId)) {
        return false;
    }
    if ((string)($transition['event_type'] ?? '') !== 'updated') {
        bms_set_post_federation_withheld($postId, true, true);
    }
    return true;
}

/**
 * True once a Stream Post has a publication generation: a local ActivityPub
 * object, or publication activity recorded for delivery. Observed-only events
 * from before delivery existed do not count. A post without one never reached
 * followers.
 */
function bms_activitypub_post_has_publication_history(int $postId): bool
{
    if ($postId < 1 || !bms_is_installed()) {
        return false;
    }
    if (is_array(bms_activitypub_local_object($postId))) {
        return true;
    }
    $stmt = bms_db()->prepare('SELECT 1 FROM ' . bms_table('activitypub_publication_events') . " WHERE post_id = :post_id AND status <> 'observed' LIMIT 1");
    $stmt->execute(['post_id' => $postId]);
    return $stmt->fetchColumn() !== false;
}

/**
 * A Stream Post that is public while ActivityPub is not recording
 * publications never reaches followers then. Unless it has federated before,
 * it is withheld, so turning ActivityPub on or resuming it later does not send
 * it when it is edited, unpublished, republished, restored, or trashed.
 */
function bms_activitypub_withhold_unrecorded_publication(array $transition): void
{
    $postId = (int)($transition['post_id'] ?? 0);
    if ($postId < 1 || (string)($transition['event_type'] ?? '') === 'deleted' || !bms_posts_federation_withheld_ready()) {
        return;
    }
    if (bms_post_federation_withheld($postId) || bms_activitypub_post_has_publication_history($postId)) {
        return;
    }
    bms_set_post_federation_withheld($postId, true);
}

/**
 * 'withheld' when ActivityPub records publications and followers never
 * received this Stream Post, so nothing is sent for it until the owner sends
 * it as a new post; otherwise ''. Drafts and scheduled posts report
 * 'withheld' only when publishing them sends nothing.
 */
function bms_activitypub_post_federation_status(array $page): string
{
    $postId = (int)($page['post_id'] ?? $page['id'] ?? 0);
    $postType = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream');
    if ($postId < 1 || $postType !== 'stream' || !bms_activitypub_records_publications()) {
        return '';
    }
    if (bms_post_federation_withheld($postId)) {
        $localObject = bms_activitypub_local_object($postId);
        return !is_array($localObject) || trim((string)($localObject['deleted_at'] ?? '')) !== '' ? 'withheld' : '';
    }
    $status = (string)($page['status'] ?? $page['content_status'] ?? '');
    return $status === 'published' && !bms_activitypub_post_has_publication_history($postId) ? 'withheld' : '';
}

/**
 * Send a published Stream Post that followers never received to them as a
 * new post: its withheld state is cleared and one Create is recorded for
 * delivery, dated now. From then on it federates like any other post.
 *
 * @return array<string,mixed> the post
 */
function bms_activitypub_send_post_as_new(int $postId): array
{
    if (!bms_activitypub_records_publications()) {
        throw new RuntimeException('ActivityPub is not recording publications.');
    }
    $page = bms_activitypub_find_published_stream_post($postId);
    if (!is_array($page)) {
        throw new RuntimeException('Only a published Stream Post can be sent to followers.');
    }
    if (bms_activitypub_post_federation_status($page) !== 'withheld') {
        throw new RuntimeException('Followers already received this Stream Post.');
    }
    $state = bms_publication_state($page);
    bms_activitypub_retry_after_deadlock(static function () use ($postId, $state): void {
        $pdo = bms_db();
        $pdo->beginTransaction();
        try {
            bms_set_post_federation_withheld($postId, false);
            $recorded = bms_activitypub_record_actionable_publication_transition([
                'event_type' => 'published',
                'source' => 'send_as_new',
                'post_id' => $postId,
                'post_type' => 'stream',
                'slug' => (string)($state['slug'] ?? ''),
                'content_hash' => (string)($state['content_hash'] ?? ''),
                'before' => null,
                'after' => $state,
            ]);
            if (!$recorded) {
                // It was moved to Drafts or Trash since it was read above.
                throw new RuntimeException('Only a published Stream Post can be sent to followers.');
            }
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    });
    return $page;
}

bms_register_publication_transition_handler('activitypub', 'bms_activitypub_record_publication_transition');
