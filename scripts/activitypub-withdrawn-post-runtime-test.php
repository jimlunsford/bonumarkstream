<?php
/**
 * A withdrawn post is not sent to followers again: ActivityPub runtime test
 * (Work 77A).
 *
 * A change to a post is stored, and then announced: with ActivityPub on, a
 * Create, an Update or a Delete is recorded for followers. The owner has the
 * post open in two browsers. The first one's change is stored, and before
 * its turn to be recorded comes, the second one moves the post to Drafts or
 * to Trash. The test holds the first one's turn until the second is done, so
 * the order is the same in every run:
 *
 * - An edit whose turn comes after the withdrawal, or between it and its
 *   Delete, records nothing: followers get the Create and the Delete, and
 *   the site serves neither the post nor its activities.
 * - A Publish whose turn comes after the withdrawal records no Create.
 * - Send to Followers says that only a published post can be sent, when the
 *   post is moved to Drafts at that moment, and records nothing.
 * - Published again, the post is sent as a new one, with the text it has.
 * - An edit with nothing in between sends its Update.
 *
 * BMS_ACTIVITYPUB_WITHDRAWN_TEST_SOURCE optionally selects the application
 * tree to test, for example a checkout of an earlier commit. Requires
 * BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_ACTIVITYPUB_WITHDRAWN_TEST_SOURCE') ?: dirname(__DIR__);

// While <folder>/<screen>.hold exists, what a form sent to that Admin screen
// announces waits, once it is stored: <folder>/<screen>.waiting says so.
$turns = bts_temp_dir('turns');
$hook = bts_temp_file('hold-a-turn', '.php');
file_put_contents($hook, "<?php\nif ((\$_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {\n    (static function (string \$screen): void {\n"
    . "        if (is_file(\$screen . '.hold')) {\n            \$GLOBALS['bms_publication_transition_handlers']['test-turn'] = static function () use (\$screen): void {\n"
    . "                touch(\$screen . '.waiting');\n                for (\$wait = 0; \$wait < 3000 && is_file(\$screen . '.hold'); \$wait++) {\n                    usleep(10000);\n                    clearstatcache();\n                }\n            };\n        }\n"
    . "    })(" . var_export($turns, true) . " . '/' . basename((string)\$_SERVER['SCRIPT_NAME'], '.php'));\n}\n");

// ActivityPub answers only for an HTTPS site address.
$site = bts_site_start(['source' => $source, 'php_ini' => ['auto_prepend_file=' . $hook], 'config' => ['base_url' => 'https://stream.example', 'activitypub_enabled' => '1', 'activitypub_paused' => '0', 'activitypub_delivery_suspended' => '0']]);
$browsers = [bts_login($site), bts_login($site)];
// One follower, so each activity has a delivery.
bts_run($site, <<<'PHP'
    $pdo->exec('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES ('https://follower.example/users/reader', 'Person', 'reader', 'Reader', 'https://follower.example/users/reader/inbox', '', 'https://follower.example/users/reader#main-key', 'key', 'https://follower.example/users/reader', '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
    $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_followers` (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, followed_at, created_at, updated_at) VALUES (?, 'https://follower.example/users/reader', 'https://follower.example/activities/follow/1', 1, 'accepted', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([(int)$pdo->lastInsertId()]);
    bts_out(true);
    PHP);

/** Publish a new Stream Post in the composer; its id. */
function aw_post(string $site, array &$owner, string $body, string $action = 'publish'): int
{
    static $number = 0;
    $slug = 'lock-keeper-' . ++$number;
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_body' => $body, 'stream_submit_action' => $action, 'stream_slug' => $slug]);
    $id = (int)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
    bts_expect($id > 0, 'The composer saves the post');
    return $id;
}

/** The Admin screen and the form of a change to the post, from a page the browser has open. */
function aw_form(string $site, array &$owner, int $id, string $change, string $text = ''): array
{
    $form = ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body']), 'post_id' => (string)$id, 'type' => (string)(bts_row($site, 'posts', 'id = ?', [$id])['status'] ?? '')];
    return match ($change) {
        'edit' => ['stream-quick-edit', $form + ['body' => $text, 'content_hash' => (string)bts_run($site, 'bts_out(hash(\'sha256\', (string)bms_find_database_content_by_id((int)$arguments[\'id\'], [\'published\'])[\'raw\']));', ['id' => $id])]],
        'drafts' => ['unpublish', $form],
        'trash' => ['delete', $form],
        'publish' => ['publish', $form],
    };
}

/** Send a change and return its answer's status. */
function aw_do(string $site, array &$owner, int $id, string $change, string $text = ''): int
{
    [$screen, $form] = aw_form($site, $owner, $id, $change, $text);
    return bts_request($site, '/admin/' . $screen . '.php', $owner, $form, ['headers' => ['Accept: application/json']])['status'];
}

/** Send a change whose turn is held, and wait until it is stored. @return array{0:string,1:resource} Its screen, and its open request. */
function aw_hold(string $site, string $turns, array &$owner, int $id, string $change, string $text = ''): array
{
    [$screen, $form] = aw_form($site, $owner, $id, $change, $text);
    @unlink($turns . '/' . $screen . '.waiting');
    touch($turns . '/' . $screen . '.hold');
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $number, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    $body = http_build_query($form);
    fwrite($socket, implode("\r\n", ['POST /admin/' . $screen . '.php HTTP/1.0', 'Host: ' . $address, 'Accept: application/json', 'Connection: close',
        'Cookie: ' . implode('; ', array_map(static fn(string $name, string $value): string => $name . '=' . $value, array_keys($owner), $owner)),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)]) . "\r\n\r\n" . $body);
    for ($wait = 0; $wait < 2000 && !is_file($turns . '/' . $screen . '.waiting'); $wait++) {
        usleep(10000);
        clearstatcache();
    }
    bts_expect(is_file($turns . '/' . $screen . '.waiting'), 'The change is stored, and its turn is held (' . $change . ')');
    return [$screen, $socket];
}

/** Let a held change's turn come, and return its answer's status once it is over. */
function aw_release(string $turns, array $held): int
{
    [$screen, $socket] = $held;
    unlink($turns . '/' . $screen . '.hold');
    stream_set_timeout($socket, 60);
    $answer = (string)stream_get_contents($socket);
    fclose($socket);
    return preg_match('/^HTTP\/\S+\s+(\d{3})/', $answer, $status) === 1 ? (int)$status[1] : 0;
}

/** What was recorded for the post, oldest first: each activity's type, and whether the follower has a delivery of it. */
function aw_sent(string $site, int $id): array
{
    $prefix = bts_site($site)['prefix'];
    $statement = bts_pdo()->prepare('SELECT e.payload_json, COUNT(d.id) AS deliveries FROM `' . $prefix . 'activitypub_publication_events` e LEFT JOIN `' . $prefix . "activitypub_deliveries` d ON d.event_id = e.id AND d.inbox_url = 'https://follower.example/users/reader/inbox' WHERE e.post_id = ? AND e.payload_json IS NOT NULL GROUP BY e.id, e.payload_json ORDER BY e.id");
    $statement->execute([$id]);
    return array_map(static fn(array $row): string => (json_decode((string)$row['payload_json'], true)['type'] ?? '?') . ((int)$row['deliveries'] === 1 ? '' : ', with ' . $row['deliveries'] . ' deliveries'), $statement->fetchAll(PDO::FETCH_ASSOC));
}

/** Where a remote server still finds $text or the post: its object, its activities and the outbox. */
function aw_served(string $site, int $id, string $text): array
{
    $prefix = bts_site($site)['prefix'];
    $statement = bts_pdo()->prepare('SELECT object_uri FROM `' . $prefix . 'activitypub_local_objects` WHERE post_id = ? UNION SELECT activity_uri FROM `' . $prefix . "activitypub_publication_events` WHERE post_id = ? AND activity_uri <> '' AND event_type NOT IN ('unpublished', 'deleted')");
    $statement->execute([$id, $id]);
    $found = [];
    foreach (array_merge(['/activitypub/objects/' . $id, '/activitypub/outbox?page=1'], array_map(static fn(string $uri): string => str_replace('https://stream.example', '', $uri), $statement->fetchAll(PDO::FETCH_COLUMN))) as $path) {
        $jar = [];
        $answer = bts_request($site, $path, $jar, null, ['headers' => ['Accept: application/activity+json']]);
        if (str_contains($answer['body'], $text) || (!str_contains($path, 'outbox') && $answer['status'] === 200)) {
            $found[] = $path . ' (HTTP ' . $answer['status'] . ')';
        }
    }
    return array_values(array_unique($found));
}

foreach (['drafts' => 'Move to Drafts', 'trash' => 'Move to Trash'] as $withdrawal => $label) {
    bts_section('A quick edit recorded after ' . $label, static function () use ($site, $turns, &$browsers, $withdrawal, $label): void {
        $id = aw_post($site, $browsers[0], 'The lock opens at noon.');
        bts_expect(aw_sent($site, $id) === ['Create'], 'Published, the post is sent to the follower (' . bts_show(aw_sent($site, $id)) . ')');
        $edit = aw_hold($site, $turns, $browsers[0], $id, 'edit', 'The lock opens at one.');
        bts_check(aw_do($site, $browsers[1], $id, $withdrawal) === 302 && aw_sent($site, $id) === ['Create', 'Delete'], $label . ' in the other browser sends the Delete');
        $status = aw_release($turns, $edit);
        $post = bts_row($site, 'posts', 'id = ?', [$id]);
        bts_check($status === 200 && $post['status'] === ($withdrawal === 'trash' ? 'trash' : 'draft') && trim((string)$post['content_body']) === 'The lock opens at one.', 'The edit was saved, and the post stays withdrawn (HTTP ' . $status . ', ' . $post['status'] . ')');
        bts_check_same(aw_sent($site, $id), ['Create', 'Delete'], 'What the follower was sent, once the edit\'s turn came,');
        bts_check_same([aw_served($site, $id, 'The lock opens at')], [[]], 'Where a remote server still finds it');
    });

    bts_section('A quick edit recorded between ' . $label . ' and its Delete', static function () use ($site, $turns, &$browsers, $withdrawal, $label): void {
        $id = aw_post($site, $browsers[0], 'The lock closes at six.');
        $edit = aw_hold($site, $turns, $browsers[0], $id, 'edit', 'The lock closes at seven.');
        $move = aw_hold($site, $turns, $browsers[1], $id, $withdrawal);
        $answers = [aw_release($turns, $edit), aw_sent($site, $id), aw_release($turns, $move)];
        bts_check($answers[0] === 200 && $answers[2] === 302, 'Both are answered');
        bts_check_same($answers[1], ['Create'], 'What the follower was sent, once the edit\'s turn came,');
        bts_check_same(aw_sent($site, $id), ['Create', 'Delete'], 'And once ' . $label . '\'s came');
        bts_check_same([aw_served($site, $id, 'The lock closes at')], [[]], 'Where a remote server still finds it');
    });
}

bts_section('A Publish recorded after Move to Drafts', static function () use ($site, $turns, &$browsers): void {
    $id = aw_post($site, $browsers[0], 'Boats wait on the left.');
    aw_do($site, $browsers[0], $id, 'drafts');
    bts_expect(aw_sent($site, $id) === ['Create', 'Delete'], 'The post was published and moved to Drafts');
    $publish = aw_hold($site, $turns, $browsers[0], $id, 'publish');
    bts_check(aw_do($site, $browsers[1], $id, 'drafts') === 302, 'It is moved to Drafts in the other browser');
    aw_release($turns, $publish);
    bts_check_same([bts_row($site, 'posts', 'id = ?', [$id])['status'], aw_sent($site, $id)], ['draft', ['Create', 'Delete']], 'Its status, and what the follower was sent, once the Publish\'s turn came,');
    // Published again, it goes out with the text it has by then.
    aw_do($site, $browsers[0], $id, 'publish');
    bts_check_same(aw_sent($site, $id), ['Create', 'Delete', 'Create'], 'What the follower was sent, once it is published again,');
    $edit = aw_do($site, $browsers[0], $id, 'edit', 'Boats wait on the right.');
    $served = [];
    $answer = bts_request($site, '/activitypub/outbox?page=1', $served, null, ['headers' => ['Accept: application/activity+json']]);
    bts_check($edit === 200 && aw_sent($site, $id) === ['Create', 'Delete', 'Create', 'Update'] && str_contains($answer['body'], 'Boats wait on the right.'), 'An edit then sends its Update (' . bts_show(aw_sent($site, $id)) . ')');
});

bts_section('Send to Followers as the post is moved to Drafts', static function () use ($site, &$browsers): void {
    $id = aw_post($site, $browsers[0], 'Seen by nobody abroad.', 'draft');
    $said = bts_run($site, <<<'PHP'
        $id = (int)$arguments['id'];
        // Published while ActivityPub was off, so it was never sent.
        $pdo->exec('UPDATE `' . $prefix . "posts` SET status = 'published', published_at = UTC_TIMESTAMP(), federation_withheld = 1 WHERE id = " . $id);
        // The post goes to Drafts just before Send to Followers writes.
        final class AwMovedStatement extends PDOStatement
        {
            public static ?Closure $before = null;
            protected function __construct()
            {
            }
            public function execute(?array $params = null): bool
            {
                if (self::$before !== null && str_contains($this->queryString, 'SET federation_withheld')) {
                    $before = self::$before;
                    self::$before = null;
                    $before();
                }
                return parent::execute($params);
            }
        }
        $db = bms_db_config();
        $other = new PDO(bms_db_dsn($db), (string)$db['user'], (string)$db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        AwMovedStatement::$before = static function () use ($other, $prefix, $id): void {
            $other->exec('UPDATE `' . $prefix . "posts` SET status = 'draft' WHERE id = " . $id);
        };
        $pdo->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AwMovedStatement::class, []]);
        try {
            bms_activitypub_send_post_as_new($id);
            bts_out('sent');
        } catch (RuntimeException $e) {
            bts_out($e->getMessage());
        }
        PHP, ['id' => $id]);
    bts_check_same($said, 'Only a published Stream Post can be sent to followers.', 'It says');
    bts_check_same([aw_sent($site, $id), (int)bts_row($site, 'posts', 'id = ?', [$id])['federation_withheld']], [[], 1], 'What the follower was sent, and whether the post is still marked as never sent');
});

bts_finish('ActivityPub withdrawn post test');
