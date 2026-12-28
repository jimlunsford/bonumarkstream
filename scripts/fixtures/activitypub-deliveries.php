<?php
/**
 * In-process fixtures for tests of what the site sends other servers: a
 * disposable install (scripts/fixtures/activitypub-inbox.php) with followers,
 * posts and notes, and stand-ins for the profile fetcher, the DNS resolver
 * and the transport, which keep what they were asked. Nothing leaves the
 * machine. Load disposable-site.php and activitypub-inbox.php first.
 */
declare(strict_types=1);

/** Install a site for a test on bms_<label>_ci_* tables, from $source, with the stand-ins. */
function apd_start(string $source, string $label): string
{
    $root = apx_install($source, $label);
    require_once $root . '/_bonumark_stream/app/database-content-save.php';
    require_once $root . '/_bonumark_stream/app/renderer.php';
    $GLOBALS['apd_key'] = apx_key_pair();
    // What each profile answers: a document, or an HTTP status; and each
    // inbox, 202 unless it is here: a status, or 0 for a server that doesn't
    // answer. apd_headers holds the headers an inbox answers with.
    foreach (['apd_answers', 'apd_headers', 'apd_profiles', 'apd_posted', 'apd_bodies', 'apd_fetched'] as $list) {
        $GLOBALS[$list] = [];
    }
    $GLOBALS['apd_resolver'] = static fn(string $host): array => ['93.184.216.34'];
    $GLOBALS['apd_fetcher'] = static function (string $url): array {
        $GLOBALS['apd_fetched'][] = $url;
        $answer = $GLOBALS['apd_profiles'][$url] ?? 404;
        if (is_array($answer)) {
            return ['document' => $answer, 'url' => $url];
        }
        throw new BmsActivityPubSecurityException('The remote actor document was not available.', in_array($answer, [404, 410], true) ? $answer : 502, $answer === 0 ? 'no_answer' : '');
    };
    $GLOBALS['apd_transport'] = static function (array $target, array $options): array {
        $url = (string)$target['url'];
        $body = json_decode((string)($options['body'] ?? ''), true);
        $GLOBALS['apd_posted'][] = (string)($body['type'] ?? '') . ' ' . $url;
        $GLOBALS['apd_bodies'][] = $body;
        $answer = $GLOBALS['apd_answers'][$url] ?? 202;
        if ($answer === 0) {
            throw new BmsOutboundRequestException('transfer', 'Timeout was reached');
        }
        return ['status' => $answer, 'headers' => $GLOBALS['apd_headers'][$url] ?? [], 'body' => '', 'primary_ip' => '93.184.216.34'];
    };
    return $root;
}

/** The site's rows for $sql, with {p} as the table prefix; for any other statement, how many rows changed. */
function apd_sql(string $sql, array $values = []): array|int
{
    $stmt = bms_db()->prepare(str_replace('{p}', bms_table_prefix(), $sql));
    $stmt->execute($values);
    return $stmt->columnCount() > 0 ? $stmt->fetchAll(PDO::FETCH_ASSOC) : $stmt->rowCount();
}

/** Insert $row into the site's $table; its id. */
function apd_insert(string $table, array $row): int
{
    apd_sql('INSERT INTO {p}' . $table . ' (' . implode(', ', array_keys($row)) . ') VALUES (:' . implode(', :', array_keys($row)) . ')', $row);
    return (int)bms_db()->lastInsertId();
}

/** A UTC time $seconds from now, as the site stores it. */
function apd_time(int $seconds): string
{
    return gmdate('Y-m-d H:i:s', time() + $seconds);
}

/**
 * An accepted follower at https://$host/users/$name, whose profile the site
 * fetched two hours ago. $shared is the shared inbox it names, by default its
 * server's. Returns its actor id.
 */
function apd_follower(string $host, string $name, ?string $shared = null, string $state = 'accepted'): int
{
    $uri = "https://{$host}/users/{$name}";
    $shared ??= "https://{$host}/inbox";
    $GLOBALS['apd_profiles'][$uri] = ['endpoints' => ['sharedInbox' => $shared], 'inbox' => $uri . '/inbox'] + apx_actor_document($uri, $GLOBALS['apd_key']['public']);
    $id = apd_insert('activitypub_remote_actors', ['actor_uri' => $uri, 'actor_type' => 'Person', 'preferred_username' => $name, 'display_name' => ucfirst($name), 'inbox_url' => $uri . '/inbox', 'shared_inbox_url' => $shared,
        'public_key_id' => $uri . '#main-key', 'public_key_pem' => $GLOBALS['apd_key']['public'], 'key_owner_uri' => $uri, 'document_json' => '{}', 'fetched_at' => apd_time(-7200), 'expires_at' => apd_time(-3600), 'created_at' => apd_time(-86400), 'updated_at' => apd_time(-7200)]);
    apd_insert('activitypub_followers', ['remote_actor_id' => $id, 'actor_uri' => $uri, 'follow_activity_uri' => "https://{$host}/follows/{$name}", 'follow_receipt_id' => 1, 'state' => $state, 'followed_at' => apd_time(-86400), 'created_at' => apd_time(-86400), 'updated_at' => apd_time(-86400)]);
    return $id;
}

/** A published Stream Post, saved as Admin saves it. Returns its id. */
function apd_publish(string $body): int
{
    static $number = 0;
    $slug = 'delivery-post-' . ++$number;
    $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => $slug, 'slug' => $slug, 'status' => 'published', 'content_type' => 'stream', 'date' => gmdate('Y-m-d'), 'description' => '', 'category' => 'Stream', 'tags' => [], 'stream_created_at' => gmdate('Y-m-d H:i:s')], $body));
    return bms_upsert_database_content(bms_database_content_page_for_status($page, 'published', 'stream'), 'published', $slug . '.md', 1);
}

/** Move the post $id to Drafts. */
function apd_withdraw(int $id): void
{
    $page = bms_find_database_content_by_id($id, ['published']);
    bms_unpublish_file((string)$page['filename'], $page);
}

/** What the stand-in for the other servers got since the last call: [type, address] each. */
function apd_sent(): array
{
    $sent = $GLOBALS['apd_posted'];
    $GLOBALS['apd_posted'] = [];
    return $sent;
}

/** The deliveries, each as "type inbox status". */
function apd_deliveries(string $where = '1 = 1', array $values = []): array
{
    return array_map(static fn(array $row): string => implode(' ', $row), apd_sql("SELECT JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.type')) AS type, inbox_url, status FROM {p}activitypub_deliveries WHERE {$where} ORDER BY id", $values));
}

/** One run of each kind of delivery, with every waiting try due. */
function apd_run(?BmsActivityPubDeliveryRun $run = null): void
{
    apd_sql("UPDATE {p}activitypub_deliveries SET available_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE status IN ('pending', 'retry')");
    $run ??= new BmsActivityPubDeliveryRun();
    bms_activitypub_run_owner_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher'], $run);
    bms_activitypub_run_publication_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher'], $run);
    bms_activitypub_run_response_deliveries(20, $GLOBALS['apd_transport'], $GLOBALS['apd_resolver'], $GLOBALS['apd_fetcher'], $run);
}

/** A note of the account at https://$host/users/$name in the site's cache, sent to $visibility. Returns its address. */
function apd_note(int $actorId, string $host, string $name, string $visibility = 'public'): string
{
    static $number = 0;
    $uri = "https://{$host}/notes/" . ++$number;
    apd_insert('activitypub_remote_objects', ['remote_actor_id' => $actorId, 'actor_uri' => "https://{$host}/users/{$name}", 'object_uri' => $uri, 'object_type' => 'Note', 'content_html' => '<p>Hi</p>', 'content_text' => 'Hi', 'content_hash' => hash('sha256', 'Hi'),
        'metadata_json' => (string)json_encode($visibility !== '' ? ['visibility' => $visibility] : new stdClass()), 'lifecycle_state' => 'active', 'fetched_at' => apd_time(0), 'expires_at' => apd_time(3600), 'created_at' => apd_time(0), 'updated_at' => apd_time(0)]);
    return $uri;
}

/** Start again with no followers and no deliveries. */
function apd_clear(): void
{
    foreach (['followers', 'following', 'follow_log', 'remote_actors', 'deliveries', 'blocks', 'owner_interactions', 'owner_action_log', 'remote_objects', 'remote_replies', 'remote_interactions', 'interaction_log', 'reply_targets'] as $table) {
        apd_sql('DELETE FROM {p}activitypub_' . $table);
    }
    foreach (['apd_answers', 'apd_profiles', 'apd_posted', 'apd_bodies', 'apd_fetched'] as $list) {
        $GLOBALS[$list] = [];
    }
}

/** Send $activity from the account $uri to the inbox, signed: "status result". */
function apd_receive(string $uri, array $activity): string
{
    static $number = 0;
    $now = time();
    $answer = apx_receive(apx_request($activity + ['@context' => 'https://www.w3.org/ns/activitystreams', 'id' => $uri . '/activities/' . ++$number, 'actor' => $uri], $uri, $GLOBALS['apd_key']['private'], $now, '203.0.113.5'), $GLOBALS['apd_fetcher'], $GLOBALS['apd_resolver'], $now);
    return $answer['status'] . ' ' . $answer['result'];
}
