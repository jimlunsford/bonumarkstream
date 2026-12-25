<?php
/**
 * What followers are sent of a post that is withdrawn, edited, or published
 * at the same moment as another: ActivityPub runtime test (Works 77A and
 * 77B).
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
 * - Published again before the withdrawal's turn comes, in either order of
 *   their turns, the post stays with followers as it is stored: the
 *   withdrawal records nothing, and the Publish an Update only when the post
 *   differs from what they were sent. A Create the queue passed over while
 *   the post was withdrawn is sent then.
 * - A post's first Publish sends it once, also when an edit, or a withdrawal
 *   and another Publish, stored at the same moment, are recorded before it.
 *
 * A stand-in for a follower's server then takes what the queue sends:
 *
 * - A Create or an Update is sent only while its post is published. Where
 *   the server didn't take it, or the queue hadn't run yet, and the post was
 *   withdrawn since, the server gets the Delete alone. Admin's list of
 *   deliveries says why the other wasn't sent, and so does a retry there.
 * - A later try sends the text the post has by then, as the activity's own
 *   address serves it, and never text an edit took out, in whatever order
 *   two edits were recorded. What is stored for it stays as it was.
 *
 * And where the database ends the recording of one of two posts published at
 * the same moment, it is recorded again: both are announced.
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
$browsers = [bts_login($site), bts_login($site), bts_login($site)];
// One follower, so each activity has a delivery, and a key to sign it with.
bts_run($site, <<<'PHP'
    bms_activitypub_create_signing_key();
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
        'restore' => ['restore', $form + ['trash_id' => (string)(bts_row($site, 'trash', 'post_id = ?', [$id])['id'] ?? 0)]],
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

/**
 * Run the queue once, each delivery that waits for a later try included,
 * with a follower's server that answers $status: what the server was sent of
 * the post, in order, each activity as its type and the text in it.
 */
function aw_queue(string $site, int $id, int $status = 202): array
{
    return (array)bts_run($site, <<<'PHP'
        $pdo->exec('UPDATE `' . $prefix . "activitypub_deliveries` SET available_at = UTC_TIMESTAMP() WHERE status IN ('pending', 'retry')");
        $sent = [];
        $server = static function (array $target, array $options) use (&$sent, $arguments): array {
            $activity = (array)json_decode((string)$options['body'], true);
            if (preg_match('#/activitypub/objects/' . (int)$arguments['id'] . '(?:/|$)#', (string)($activity['object']['id'] ?? '')) === 1) {
                $sent[] = trim($activity['type'] . ' ' . strip_tags((string)($activity['object']['content'] ?? '')));
            }
            return ['status' => (int)$arguments['status'], 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
        };
        bms_activitypub_run_publication_deliveries(100, $server, static fn(string $host): array => ['93.184.216.34']);
        bts_out($sent);
        PHP, ['id' => $id, 'status' => $status]);
}

/** The deliveries of the post, oldest first, each as its event, its status, its tries and what the list says of it. */
function aw_deliveries(string $site, int $id): array
{
    $prefix = bts_site($site)['prefix'];
    $statement = bts_pdo()->prepare('SELECT e.event_type, d.status, d.attempt_count, d.last_error FROM `' . $prefix . 'activitypub_deliveries` d INNER JOIN `' . $prefix . 'activitypub_publication_events` e ON e.id = d.event_id WHERE e.post_id = ? ORDER BY d.id');
    $statement->execute([$id]);
    return array_map(static fn(array $row): string => rtrim($row['event_type'] . ' ' . $row['status'] . ' ' . $row['attempt_count'] . ' ' . $row['last_error']), $statement->fetchAll(PDO::FETCH_ASSOC));
}

/** The text of the notice Admin shows next. */
function aw_notice(string $site, array &$owner): string
{
    return preg_match('/<div class="flash notice[^"]*".*?<p>(.*?)<\/p>/s', bts_request($site, '/admin/activitypub.php', $owner)['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
}

const AW_WITHDRAWN = 'Not sent: the post is no longer published.';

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

foreach (['drafts' => 'Move to Drafts', 'trash' => 'Move to Trash'] as $withdrawal => $label) {
    bts_section('What a follower\'s server is sent after ' . $label, static function () use ($site, &$browsers, $withdrawal, $label): void {
        $id = aw_post($site, $browsers[0], 'The ferry leaves at noon.');
        bts_expect(aw_queue($site, $id, 503) === ['Create The ferry leaves at noon.'], 'A server that is down is sent the Create');
        aw_do($site, $browsers[0], $id, $withdrawal);
        bts_check_same(aw_queue($site, $id), ['Delete'], 'What it is sent once it is back, after ' . $label . ',');
        bts_check_same(aw_queue($site, $id), [], 'And at the next run');
        bts_check_same(aw_deliveries($site, $id), ['published superseded 1 ' . AW_WITHDRAWN, 'unpublished delivered 1'], 'The post\'s deliveries');
        $list = bts_request($site, '/admin/activitypub.php', $browsers[0])['body'];
        bts_check(preg_match('/Published post #' . $id . '<.*?>SUPERSEDED<.*?' . preg_quote(AW_WITHDRAWN, '/') . '/s', $list) === 1, 'Admin\'s list of deliveries says why the Create wasn\'t sent');

        $id = aw_post($site, $browsers[0], 'The ferry waits.');
        aw_do($site, $browsers[0], $id, 'edit', 'The ferry waits an hour.');
        aw_do($site, $browsers[0], $id, $withdrawal);
        bts_check_same(aw_queue($site, $id), ['Delete'], 'What it is sent of a post published, edited and withdrawn before the queue\'s first run');
        bts_check_same(aw_deliveries($site, $id), ['published superseded 0 ' . AW_WITHDRAWN, 'updated superseded 0 ' . AW_WITHDRAWN, 'unpublished delivered 1'], 'That post\'s deliveries');

        // Published again, it goes out as a new post, and an old try stays out.
        aw_do($site, $browsers[0], $id, $withdrawal === 'trash' ? 'restore' : 'publish');
        bts_check_same(aw_queue($site, $id), ['Create The ferry waits an hour.'], 'What it is sent once the post is published again');
    });
}

bts_section('A retry in Admin', static function () use ($site, &$browsers): void {
    foreach (['retry_publication', 'retry_delivery'] as $action) {
        $id = aw_post($site, $browsers[0], 'Tickets are at the kiosk.');
        aw_queue($site, $id, 410);
        aw_do($site, $browsers[0], $id, 'edit', 'Tickets are on board.');
        aw_queue($site, $id, 410);
        $prefix = bts_site($site)['prefix'];
        $deliveries = bts_pdo()->query('SELECT d.id FROM `' . $prefix . 'activitypub_deliveries` d INNER JOIN `' . $prefix . "activitypub_publication_events` e ON e.id = d.event_id WHERE e.post_id = {$id} AND d.status = 'dead' ORDER BY d.id")->fetchAll(PDO::FETCH_COLUMN);
        bts_expect(count($deliveries) === 2, 'The server refused the Create and the Update for good');
        $retry = static function (string $delivery) use ($site, &$browsers, $action): string {
            bts_request($site, '/admin/activitypub.php', $browsers[0], ['csrf_token' => bts_token(bts_request($site, '/admin/activitypub.php', $browsers[0])['body']), 'activitypub_action' => $action, 'delivery_id' => $delivery]);
            return aw_notice($site, $browsers[0]);
        };
        bts_check_same($retry((string)$deliveries[0]), $action === 'retry_delivery' ? 'The delivery was queued for retry.' : 'Publication delivery queued for a safe retry.', 'While the post is published, a retry of the Create says');
        bts_check_same(aw_queue($site, $id), ['Create Tickets are on board.'], 'It sends the text the post has by then:');
        aw_do($site, $browsers[0], $id, 'drafts');
        bts_check_same($retry((string)$deliveries[1]), AW_WITHDRAWN, 'Once the post is in Drafts, a retry of the Update says');
        bts_check_same(aw_queue($site, $id), ['Delete'], 'What the server is sent then');
        bts_check_same(array_slice(aw_deliveries($site, $id), 1, 1), ['updated superseded 1 ' . AW_WITHDRAWN], 'The Update in the list');
    }
});

bts_section('A later try after an edit', static function () use ($site, $turns, &$browsers): void {
    $prefix = bts_site($site)['prefix'];
    $id = aw_post($site, $browsers[0], 'Meet Kowalski at the pier.');
    bts_expect(aw_queue($site, $id, 503) === ['Create Meet Kowalski at the pier.'], 'A server that is down is sent the Create');
    aw_do($site, $browsers[0], $id, 'edit', 'Meet at the pier.');
    bts_check_same(aw_queue($site, $id), ['Create Meet at the pier.', 'Update Meet at the pier.'], 'What it is sent once it is back, after an edit,');
    $stored = (string)bts_pdo()->query("SELECT payload_json FROM `{$prefix}activitypub_publication_events` WHERE post_id = {$id} ORDER BY id LIMIT 1")->fetchColumn();
    bts_check(str_contains($stored, 'Kowalski'), 'What is stored for the Create stays as it was');

    // An Update tried again after a newer one, and an edit made while
    // ActivityPub was paused, which stores no Update.
    aw_do($site, $browsers[0], $id, 'edit', 'Meet at Kowalski\'s house.');
    bts_expect(aw_queue($site, $id, 503) === ['Update Meet at Kowalski\'s house.'], 'The server is down for an Update');
    aw_do($site, $browsers[0], $id, 'edit', 'Meet at the station.');
    bts_check_same(aw_queue($site, $id, 503), ['Update Meet at the station.', 'Update Meet at the station.'], 'What the next run sends, after a second edit');
    $paused = static fn(string $value) => bts_run($site, "bms_set_setting('activitypub_paused', (string)\$arguments['paused']); bts_out(true);", ['paused' => $value]);
    $paused('1');
    aw_do($site, $browsers[0], $id, 'edit', 'Meet at the library.');
    $paused('0');
    bts_check_same(aw_queue($site, $id), ['Update Meet at the library.', 'Update Meet at the library.'], 'And after a third, made while ActivityPub was paused');

    // Two edits at the same moment, the second one recorded first, and then
    // the text of the first one again, while ActivityPub is paused.
    $id = aw_post($site, $browsers[0], 'Tea at noon.');
    $edit = aw_hold($site, $turns, $browsers[0], $id, 'edit', 'Tea at one.');
    $form = bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id, $browsers[1])['body'], 'name="stream_title"');
    bts_request($site, '/admin/edit.php?id=' . $id, $browsers[1], array_merge($form, ['body_markdown' => 'Tea at Kowalski\'s.']));
    aw_release($turns, $edit);
    bts_check_same([aw_sent($site, $id), aw_queue($site, $id, 503)], [['Create', 'Update', 'Update'], ['Create Tea at Kowalski\'s.', 'Update Tea at Kowalski\'s.', 'Update Tea at Kowalski\'s.']], 'Two edits, the second one recorded first: what was recorded, and what a server that is down is sent');
    $paused('1');
    aw_do($site, $browsers[0], $id, 'edit', 'Tea at one.');
    $paused('0');
    $visitor = [];
    $object = bts_request($site, '/activitypub/objects/' . $id, $visitor, null, ['headers' => ['Accept: application/activity+json']])['body'];
    bts_check_same([aw_queue($site, $id), str_contains($object, 'Tea at one.'), str_contains($object, 'Kowalski')], [['Create Tea at one.', 'Update Tea at one.', 'Update Tea at one.'], true, false], 'With the first one\'s text again: what the server is sent once it is back, and whether the post\'s own address has that text, and the other');

    // The body is the one the activity's address serves.
    $id = aw_post($site, $browsers[0], 'Seen from the "north" tower & <b>below</b>.');
    aw_do($site, $browsers[0], $id, 'edit', 'Seen from the "south" tower & é 山.');
    $same = bts_run($site, <<<'PHP'
        $sent = '';
        $row = $pdo->query('SELECT d.* FROM `' . $prefix . 'activitypub_deliveries` d INNER JOIN `' . $prefix . 'activitypub_publication_events` e ON e.id = d.event_id WHERE e.post_id = ' . (int)$arguments['id'] . ' ORDER BY d.id LIMIT 1')->fetch();
        bms_activitypub_deliver_publication_row($row, bms_activitypub_active_signing_key(true), static function (array $target, array $options) use (&$sent): array {
            $sent = (string)$options['body'];
            return ['status' => 202, 'headers' => [], 'body' => '', 'primary_ip' => '93.184.216.34'];
        }, static fn(string $host): array => ['93.184.216.34']);
        bts_out($sent);
        PHP, ['id' => $id]);
    $visitor = [];
    $served = bts_request($site, '/activitypub/activities/create/' . $id, $visitor, null, ['headers' => ['Accept: application/activity+json']]);
    bts_check($served['status'] === 200 && $served['body'] === $same && str_contains($same, 'south'), 'What is sent is, byte for byte, what the Create\'s own address serves');
});

foreach (['drafts' => ['Move to Drafts', 'publish', 'Publish'], 'trash' => ['Move to Trash', 'restore', 'Restore']] as $withdrawal => [$label, $back, $backLabel]) {
    bts_section($label . ' and ' . $backLabel . ' at the same moment', static function () use ($site, $turns, &$browsers, $withdrawal, $label, $back, $backLabel): void {
        foreach (['withdrawal' => $label . '\'s turn first', 'publish' => $backLabel . '\'s turn first'] as $first => $order) {
            // A server that has the post, and one that was down for it.
            foreach ([202 => 'a server that has the post', 503 => 'one that was down for it', 0 => 'one the queue runs for while the post is withdrawn'] as $status => $server) {
                $text = 'The bridge is open, ' . $first . ' ' . $status . '.';
                $id = aw_post($site, $browsers[0], $text);
                if ($status !== 0) {
                    aw_queue($site, $id, $status);
                }
                $held = ['withdrawal' => aw_hold($site, $turns, $browsers[0], $id, $withdrawal)];
                if ($status === 0) {
                    bts_check_same(aw_queue($site, $id), [], 'Withdrawn, and not yet recorded, the post is not sent (' . $order . ')');
                }
                $held['publish'] = aw_hold($site, $turns, $browsers[1], $id, $back);
                foreach ($first === 'withdrawal' ? ['withdrawal', 'publish'] : ['publish', 'withdrawal'] as $turn) {
                    aw_release($turns, $held[$turn]);
                }
                bts_check_same([bts_row($site, 'posts', 'id = ?', [$id])['status'], aw_sent($site, $id)], ['published', ['Create']], $order . ', for ' . $server . ': the post\'s status, and what was recorded for followers');
                bts_check_same(aw_queue($site, $id), $status === 202 ? [] : ['Create ' . $text], $order . ', for ' . $server . ': what the server is sent then');
                bts_check(count(aw_served($site, $id, $text)) >= 2, $order . ': the post\'s object and the outbox still serve it');
            }
            // The post was edited between the two.
            $id = aw_post($site, $browsers[0], 'The bridge is closed.');
            aw_queue($site, $id);
            $held = ['withdrawal' => aw_hold($site, $turns, $browsers[0], $id, $withdrawal)];
            if ($withdrawal === 'drafts') {
                $form = bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id, $browsers[1])['body'], 'name="stream_title"');
                bts_request($site, '/admin/edit.php?id=' . $id, $browsers[1], array_merge($form, ['body_markdown' => 'The bridge is mended.']));
            } else {
                bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'trash` SET content_body = ? WHERE post_id = ?')->execute(['The bridge is mended.', $id]);
            }
            $held['publish'] = aw_hold($site, $turns, $browsers[1], $id, $back);
            foreach ($first === 'withdrawal' ? ['withdrawal', 'publish'] : ['publish', 'withdrawal'] as $turn) {
                aw_release($turns, $held[$turn]);
            }
            bts_check_same([aw_sent($site, $id), aw_queue($site, $id)], [['Create', 'Update'], ['Update The bridge is mended.']], $order . ', with another text: what was recorded, and what the server is sent');
        }
        // Withdrawn once more, in a third browser, before either turn comes:
        // the Delete goes out.
        $id = aw_post($site, $browsers[0], 'The bridge is gone.');
        aw_queue($site, $id);
        $first = aw_hold($site, $turns, $browsers[0], $id, $withdrawal);
        $publish = aw_hold($site, $turns, $browsers[1], $id, $back);
        aw_do($site, $browsers[2], $id, $withdrawal === 'drafts' ? 'trash' : 'drafts');
        aw_release($turns, $publish);
        aw_release($turns, $first);
        bts_check_same([aw_sent($site, $id), aw_queue($site, $id), aw_served($site, $id, 'The bridge is gone.')], [['Create', 'Delete'], ['Delete'], []], 'Withdrawn a second time before either turn came: what was recorded, what the server is sent, and where it still finds the post');
    });
}

bts_section('A post published for the first time, and changed at the same moment', static function () use ($site, $turns, &$browsers): void {
    $withheld = static fn(int $id): int => (int)bts_row($site, 'posts', 'id = ?', [$id])['federation_withheld'];
    $id = aw_post($site, $browsers[0], 'The first bell.', 'draft');
    $publish = aw_hold($site, $turns, $browsers[0], $id, 'publish');
    bts_check(aw_do($site, $browsers[1], $id, 'edit', 'The first bell rings.') === 200 && aw_sent($site, $id) === [], 'An edit in the other browser is recorded first, and sends nothing');
    aw_release($turns, $publish);
    bts_check_same([aw_sent($site, $id), aw_queue($site, $id), $withheld($id)], [['Create'], ['Create The first bell rings.'], 0], 'Once the Publish\'s turn came: what was recorded, what the server is sent, and whether the post is marked as never sent');
    aw_do($site, $browsers[1], $id, 'edit', 'The first bell rings at one.');
    bts_check_same(aw_queue($site, $id), ['Update The first bell rings at one.'], 'What it is sent after a later edit');

    // Moved to Trash and restored before any of the three was recorded.
    foreach ([['trash', 'publish', 'restore'], ['trash', 'restore', 'publish'], ['restore', 'publish', 'trash']] as $order) {
        $id = aw_post($site, $browsers[0], 'The second bell.', 'draft');
        $held = [];
        foreach (['publish', 'trash', 'restore'] as $number => $change) {
            $held[$change] = aw_hold($site, $turns, $browsers[$number], $id, $change);
        }
        foreach ($order as $turn) {
            aw_release($turns, $held[$turn]);
        }
        bts_check_same([bts_row($site, 'posts', 'id = ?', [$id])['status'], aw_sent($site, $id), aw_queue($site, $id), $withheld($id)], ['published', ['Create'], ['Create The second bell.'], 0], 'Published, moved to Trash and restored, recorded as ' . implode(', ', $order) . ': the post\'s status, what was recorded, what the server is sent, and whether the post is marked as never sent');
    }

    // An edit recorded while the post is in Trash, before the Publish.
    $id = aw_post($site, $browsers[0], 'The third bell.', 'draft');
    $publish = aw_hold($site, $turns, $browsers[0], $id, 'publish');
    $edit = aw_hold($site, $turns, $browsers[1], $id, 'edit', 'The third bell rings.');
    $trash = aw_hold($site, $turns, $browsers[2], $id, 'trash');
    aw_release($turns, $edit);
    $restore = aw_hold($site, $turns, $browsers[1], $id, 'restore');
    foreach ([$trash, $restore, $publish] as $held) {
        aw_release($turns, $held);
    }
    bts_check_same([aw_sent($site, $id), aw_queue($site, $id), $withheld($id)], [['Create'], ['Create The third bell rings.'], 0], 'Edited too, and the edit recorded while the post was in Trash: what was recorded, what the server is sent, and whether the post is marked as never sent');

    // One that followers never got, as when it was public before ActivityPub
    // recorded anything, stays theirs to be sent only as a new post.
    $id = aw_post($site, $browsers[0], 'The old bell.', 'draft');
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET status = 'published', published_at = '2020-01-01 00:00:00' WHERE id = " . $id);
    aw_do($site, $browsers[0], $id, 'edit', 'The old bell rings.');
    $offered = str_contains(bts_request($site, '/admin/edit.php?id=' . $id, $browsers[0])['body'], 'send-to-followers-action-form');
    aw_do($site, $browsers[0], $id, 'drafts');
    aw_do($site, $browsers[0], $id, 'publish');
    bts_check_same([$offered, aw_sent($site, $id), $withheld($id)], [true, [], 1], 'A public post followers never got, edited, moved to Drafts and published again: whether the editor offers to send it, what was recorded, and whether it is marked');
});

bts_section('Two posts published at the same moment', static function () use ($site, &$browsers): void {
    // The database ends one of two recordings that wait for each other. The
    // test stands in for the other one, and makes sure that the site's is the
    // one ended: it is the one with less to undo.
    $prefix = bts_site($site)['prefix'];
    $id = aw_post($site, $browsers[0], 'Two at once.', 'draft');
    $form = aw_form($site, $browsers[0], $id, 'publish')[1];
    $pdo = new PDO('mysql:host=' . getenv('BMS_DB_HOST') . ';dbname=' . getenv('BMS_DB_NAME') . ';charset=utf8mb4', (string)getenv('BMS_DB_USER'), (string)getenv('BMS_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $pdo->beginTransaction();
    $work = $pdo->prepare("INSERT INTO `{$prefix}analytics_daily` (report_date, page_path, page_views, updated_at) VALUES ('2026-01-01', ?, 1, UTC_TIMESTAMP())");
    for ($number = 1; $number <= 400; $number++) {
        $work->execute(['/two-at-once-' . $number]);
    }
    $place = $pdo->prepare("SELECT id FROM `{$prefix}activitypub_local_objects` WHERE post_id = ? ORDER BY publication_generation DESC, id DESC LIMIT 1 FOR UPDATE");
    $place->execute([$id + 1]);
    $place->fetchAll();
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $number, $error, 10);
    $body = http_build_query($form);
    fwrite($socket, implode("\r\n", ['POST /admin/publish.php HTTP/1.0', 'Host: ' . $address, 'Accept: application/json', 'Connection: close', 'Cookie: ' . implode('; ', array_map(static fn(string $name, string $value): string => $name . '=' . $value, array_keys($browsers[0]), $browsers[0])),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)]) . "\r\n\r\n" . $body);
    $waits = false;
    for ($try = 0; $try < 600 && !$waits; $try++) {
        usleep(20000);
        foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process) {
            $waits = $waits || str_starts_with((string)($process['Info'] ?? ''), "INSERT INTO {$prefix}activitypub_local_objects") || str_starts_with((string)($process['Info'] ?? ''), "INSERT INTO `{$prefix}activitypub_local_objects`");
        }
    }
    bts_expect($waits, 'The site\'s recording of the post waits for the other one\'s');
    $ended = false;
    try {
        $pdo->prepare("INSERT INTO `{$prefix}activitypub_local_objects` (post_id, object_uri, object_type, content_hash, publication_generation, transition_sequence, updated_at, created_at) VALUES (?, ?, 'Note', '', 1, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$id + 1, 'https://stream.example/activitypub/objects/' . ($id + 1)]);
    } catch (PDOException $e) {
        $ended = true;
    }
    bts_expect(!$ended, 'The database ends the site\'s recording, not the other one');
    $pdo->rollBack();
    stream_set_timeout($socket, 60);
    $answer = (string)stream_get_contents($socket);
    fclose($socket);
    bts_check(preg_match('/^HTTP\/\S+\s+302/', $answer) === 1 && (bts_row($site, 'posts', 'id = ?', [$id])['status'] ?? '') === 'published', 'The post is published');
    bts_check_same([aw_sent($site, $id), aw_queue($site, $id)], [['Create'], ['Create Two at once.']], 'What was recorded for followers, and what the server is sent');
});

bts_finish('ActivityPub withdrawn post test');
