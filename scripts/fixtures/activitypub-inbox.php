<?php
/**
 * In-process ActivityPub inbox fixtures for database tests: a disposable
 * install with ActivityPub on, RSA key pairs, actor documents, and signed
 * inbox requests. The actor fetcher and the DNS resolver the tests pass are
 * local: nothing leaves the machine and no real federation server is
 * contacted. Load scripts/fixtures/disposable-site.php first; it removes
 * the tables and the folder afterwards.
 */
declare(strict_types=1);

/**
 * Copy the application tree $source to a temporary folder, install it on
 * random bms_<label>_ci_* tables with ActivityPub on and a signing key, and
 * load its inbox and scheduler. Returns the install's root.
 */
function apx_install(string $source, string $label): string
{
    $root = bts_temp_dir($label) . '/site';
    $prefix = 'bms_' . $label . '_ci_' . bin2hex(random_bytes(4)) . '_';
    bts_track('tables', $prefix);
    mkdir($root, 0700);
    bts_copy_tree($source, $root);
    if (!is_dir($root . '/_bonumark_stream/data')) {
        mkdir($root . '/_bonumark_stream/data', 0700, true);
    }
    $site = ['site_name' => 'Inbox Fixture', 'site_tagline' => '', 'timezone' => 'UTC', 'base_url' => 'https://example.test', 'base_path' => '', 'public_path' => ''];
    $config = $site + [
        'security_salt' => bin2hex(random_bytes(24)),
        'database' => ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'), 'user' => (string)getenv('BMS_DB_USER'),
            'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $prefix],
    ];
    file_put_contents($root . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($root . '/_bonumark_stream/installed.lock');
    require_once $root . '/_bonumark_stream/app/database.php';
    require_once $root . '/_bonumark_stream/app/activitypub-inbox.php';
    require_once $root . '/_bonumark_stream/app/scheduler.php';
    $pdo = bms_db();
    bms_install_schema($pdo, $prefix);
    bms_db_insert_initial_data($site, ['username' => 'owner', 'display_name' => 'Owner', 'email' => 'owner@example.test', 'password' => bin2hex(random_bytes(12))]);
    apx_setting('activitypub_enabled', '1');
    bms_activitypub_create_signing_key();
    fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");
    return $root;
}

/** Store a site setting, as Admin does. */
function apx_setting(string $key, string $value): void
{
    bms_set_setting($key, $value);
}

/** @return array{private:string,public:string} */
function apx_key_pair(): array
{
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
    $private = '';
    if ($key === false || !openssl_pkey_export($key, $private)) {
        throw new RuntimeException('A fixture RSA key could not be generated.');
    }
    $details = openssl_pkey_get_details($key);
    return ['private' => $private, 'public' => is_array($details) ? (string)$details['key'] : ''];
}

/**
 * A remote actor's document, with its key. Its inbox is on an address, not
 * a name, so that a response to it needs no DNS.
 */
function apx_actor_document(string $actorUri, string $publicKey): array
{
    return [
        'id' => $actorUri, 'type' => 'Person', 'preferredUsername' => basename($actorUri), 'name' => 'Fixture actor',
        'inbox' => apx_inbox($actorUri),
        'publicKey' => ['id' => $actorUri . '#main-key', 'owner' => $actorUri, 'publicKeyPem' => $publicKey],
    ];
}

/** The inbox of a fixture actor. */
function apx_inbox(string $actorUri): string
{
    return 'https://93.184.216.34/inboxes/' . substr(hash('sha256', $actorUri), 0, 16);
}

/** An address of $bytes bytes: $prefix, then $fill as often as it fits, then "a" to the length. */
function apx_sized(string $prefix, int $bytes, string $fill = 'a'): string
{
    $address = $prefix;
    while (strlen($address) + strlen($fill) <= $bytes) {
        $address .= $fill;
    }
    return $address . str_repeat('a', max(0, $bytes - strlen($address)));
}

/** An inbox request carrying $activity, signed with $privateKey as $actorUri's main key. */
function apx_request(array $activity, string $actorUri, string $privateKey, int $now, string $remoteAddress): array
{
    $body = (string)json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $headers = [
        'host' => 'example.test',
        'date' => gmdate('D, d M Y H:i:s', $now) . ' GMT',
        'digest' => 'SHA-256=' . base64_encode(hash('sha256', $body, true)),
        'content-type' => 'application/activity+json',
        'content-length' => (string)strlen($body),
    ];
    $lines = ['(request-target): post /activitypub/inbox'];
    foreach (['host', 'date', 'digest'] as $name) {
        $lines[] = $name . ': ' . $headers[$name];
    }
    $signature = '';
    if (!openssl_sign(implode("\n", $lines), $signature, $privateKey, OPENSSL_ALGO_SHA256)) {
        throw new RuntimeException('A fixture request could not be signed.');
    }
    $headers['signature'] = 'keyId="' . $actorUri . '#main-key",algorithm="rsa-sha256",headers="(request-target) host date digest",signature="' . base64_encode($signature) . '"';
    return ['method' => 'POST', 'request_target' => '/activitypub/inbox', 'body' => $body, 'headers' => $headers, 'remote_address' => $remoteAddress];
}

/**
 * Send $request to the inbox as the route does: 202 with the result code,
 * or the status and message it was refused with.
 *
 * @return array{status:int,result:string}
 */
function apx_receive(array $request, callable $fetcher, callable $resolver, int $now): array
{
    try {
        $result = bms_activitypub_receive_inbox($request, $fetcher, $resolver, $now);
        return ['status' => 202, 'result' => (string)($result['result_code'] ?? '')];
    } catch (BmsActivityPubSecurityException $e) {
        return ['status' => $e->httpStatus(), 'result' => $e->getMessage()];
    }
}
