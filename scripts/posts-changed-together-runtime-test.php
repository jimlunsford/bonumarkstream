<?php
/**
 * Two changes to one post at the same moment: HTTP regression test
 * (Work 76).
 *
 * The owner uses two browsers, and one post gets two changes at once. Each
 * of Publish, Move to Drafts, Move to Trash, both quick edits and the full
 * editor's save holds the post's row before it writes, and works from the
 * row as it then is:
 *
 * - a change that comes after one that kept the post where it was builds on
 *   it: a post edited and moved to Drafts or Trash is there with the new
 *   text;
 * - a change that finds the post moved meanwhile, such as a Publish that
 *   finds it in Trash, does nothing, and says that the post was changed;
 * - no answer says that a change was made when it wasn't, or the reverse.
 *
 * So does the scheduled run that publishes a post at its time: a save that
 * moves the post to a later day at that moment keeps it scheduled, and one
 * that comes after it is told that the post was changed.
 *
 * Each case holds the post's row from a database connection of the test,
 * sends the first change, waits until it waits for the row, sends the
 * second, waits until it waits too, and lets the row go. The database then
 * gives the row to the one that has waited longer, so each case runs the
 * same way every time, with no timing. Each pair runs in both orders.
 *
 * A post's revision, its row and its tags are also stored together or not
 * at all: where the database refuses the tags, Publish and Move to Drafts
 * say they failed, the post is as it was, no revision is left, and
 * ActivityPub announces nothing. What is announced is stored by then:
 * another connection sees it. Where the database doesn't confirm a change,
 * the message says so.
 *
 * And a new post whose category another save adds at the same moment, as on a
 * new site with two first posts, is posted, with that category.
 *
 * BMS_POSTS_CHANGED_TOGETHER_TEST_SOURCE optionally selects the application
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

$source = rtrim((string)getenv('BMS_POSTS_CHANGED_TOGETHER_TEST_SOURCE') ?: dirname(__DIR__), '/');
const PT_OLD = 'The harbor at dusk.';
const PT_NEW = 'The harbor at dawn, written in the other browser.';
const PT_CHANGED = 'This post was changed at the same moment, so nothing was done to it here. Check the post, then try again.';

$site = bts_site_start(['source' => $source]);
$browsers = [bts_login($site), bts_login($site)];

/** A site table's name, quoted. */
function pt_table(string $site, string $table): string
{
    return '`' . bts_site($site)['prefix'] . $table . '`';
}

/** A new Stream Post, or Page, in $status with PT_OLD as its text; its id. */
function pt_post(string $site, string $status, string $type = 'stream'): int
{
    static $number = 0;
    $number++;
    return (int)bts_run($site, <<<'PHP'
        $slug = $arguments['type'] . '-' . $arguments['number'];
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $page = ['slug' => $slug, 'title' => 'Post ' . $arguments['number'], 'description' => 'A post.', 'body' => $arguments['body'], 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => $arguments['type'], 'post_type' => $arguments['type']];
        if ($arguments['status'] === 'scheduled') {
            require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
            bms_schedule_post_page($page, 'scheduled', $slug . '.md', $owner, gmdate('Y-m-d H:i:s', time() + 3600));
        } else {
            bms_upsert_database_content($page, bms_section_for_content($arguments['type'], $arguments['status']), $slug . '.md', $owner);
        }
        $id = $pdo->prepare('SELECT id FROM `' . $prefix . 'posts` WHERE slug = ? AND post_type = ?');
        $id->execute([$slug, $arguments['type']]);
        bts_out((int)$id->fetchColumn());
        PHP, ['number' => $number, 'status' => $status, 'type' => $type, 'body' => PT_OLD]);
}

/**
 * Where the post with $postId is: its row's status and text, the text of
 * each Trash record it has, whether a visitor can open it, and the texts of
 * its revisions, oldest first.
 */
function pt_state(string $site, int $postId): array
{
    $row = bts_row($site, 'posts', 'id = ?', [$postId]);
    $trash = bts_pdo()->prepare('SELECT content_body, slug FROM ' . pt_table($site, 'trash') . ' WHERE post_id = ? ORDER BY id');
    $trash->execute([$postId]);
    $revisions = bts_pdo()->prepare('SELECT content_body FROM ' . pt_table($site, 'revisions') . ' WHERE post_id = ? ORDER BY id');
    $revisions->execute([$postId]);
    $jar = [];
    // A trashed post's row holds its slug with a mark after it.
    $slug = (string)strtok((string)($row['slug'] ?? ''), '~');
    return [
        'status' => (string)($row['status'] ?? 'none'),
        'text' => trim((string)($row['content_body'] ?? '')),
        'trash' => array_map('trim', array_column($trash->fetchAll(PDO::FETCH_ASSOC), 'content_body')),
        'public' => $slug !== '' && bts_request($site, '/stream/' . $slug . '/', $jar)['status'] === 200,
        'revisions' => array_map('trim', $revisions->fetchAll(PDO::FETCH_COLUMN)),
    ];
}

/** The path and the form of a change to a post, from a page the browser $jar has open. */
function pt_form(string $site, array &$jar, string $kind, int $postId): array
{
    $row = bts_row($site, 'posts', 'id = ?', [$postId]);
    $status = (string)$row['status'];
    if ($kind === 'due') {
        // A visitor's request, which runs the scheduled tasks.
        return ['/robots.txt', null];
    }
    if (in_array($kind, ['editor', 'editor-later', 'admin-quick', 'admin-quick-later'], true)) {
        $editor = str_starts_with($kind, 'editor');
        $path = '/admin/' . ($editor ? 'edit.php' : 'quick-edit.php') . '?id=' . $postId;
        $form = bts_form_fields(bts_request($site, $path, $jar)['body'], $editor ? 'id="stream-editor-form"' : 'name="stream_title"');
        $later = str_ends_with($kind, '-later') ? ['stream_scheduled_at' => '2031-05-05T10:00'] + ($editor ? ['stream_submit_action' => 'schedule'] : ['stream_status' => 'scheduled']) : [];
        return [$path, array_merge($form, $editor ? ['body_markdown' => PT_NEW] : ['stream_title' => 'A new title'], $later)];
    }
    if ($kind === 'page-editor') {
        $path = '/admin/page-edit.php?id=' . $postId;
        return [$path, array_merge(bts_form_fields(bts_request($site, $path, $jar)['body'], 'name="page_title"'), ['body_markdown' => PT_NEW])];
    }
    $form = ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $jar)['body']), 'post_id' => (string)$postId];
    return match ($kind) {
        'publish' => ['/admin/publish.php', $form + ['type' => $status, 'return' => 'content']],
        'drafts' => ['/admin/unpublish.php', $form],
        'trash' => ['/admin/delete.php', $form + ['type' => $status]],
        'page-trash' => ['/admin/page-delete.php', $form + ['type' => $status]],
        'quick', 'stream-trash' => [$kind === 'quick' ? '/admin/stream-quick-edit.php' : '/admin/stream-trash.php', $form + [
            'content_hash' => (string)bts_run($site, 'bts_out(hash(\'sha256\', (string)bms_find_database_content_by_id((int)$arguments[\'id\'], [\'published\'])[\'raw\']));', ['id' => $postId]),
        ] + ($kind === 'quick' ? ['body' => PT_NEW] : [])],
    };
}

/** Send a form, or a visitor's GET request when it is null, without waiting for the answer. @return resource */
function pt_send(string $site, string $path, array $cookies, ?array $form)
{
    $address = bts_site($site)['address'];
    $socket = stream_socket_client('tcp://' . $address, $number, $error, 10);
    if ($socket === false) {
        throw new RuntimeException('Could not connect to the test site: ' . $error);
    }
    if ($form === null) {
        fwrite($socket, implode("\r\n", ['GET ' . $path . ' HTTP/1.0', 'Host: ' . $address, 'Connection: close']) . "\r\n\r\n");
        return $socket;
    }
    $body = http_build_query($form);
    fwrite($socket, implode("\r\n", ['POST ' . $path . ' HTTP/1.0', 'Host: ' . $address, 'User-Agent: Bonumark Disposable Site Regression', 'Connection: close', 'X-Requested-With: XMLHttpRequest',
        'Cookie: ' . implode('; ', array_map(static fn(string $key, string $value): string => $key . '=' . $value, array_keys($cookies), $cookies)),
        'Content-Type: application/x-www-form-urlencoded', 'Content-Length: ' . strlen($body)]) . "\r\n\r\n" . $body);
    return $socket;
}

/** What a sent form answered: its status, and its message, a flash or a JSON answer's. */
function pt_answer(string $site, $socket, array &$jar): array
{
    stream_set_timeout($socket, 90);
    $raw = (string)stream_get_contents($socket);
    fclose($socket);
    [$head, $body] = array_pad(explode("\r\n\r\n", $raw, 2), 2, '');
    preg_match('/^HTTP\/\S+\s+(\d{3})/', $head, $status);
    $json = json_decode($body, true);
    if (is_array($json)) {
        return ['status' => (int)($status[1] ?? 0), 'message' => (string)($json['message'] ?? ''), 'ok' => ($json['ok'] ?? false) === true];
    }
    $page = bts_request($site, '/admin/content.php', $jar)['body'];
    preg_match('/<div class="flash notice (\w+)".*?<p>(.*?)<\/p>/s', $page, $flash);
    return ['status' => (int)($status[1] ?? 0), 'message' => html_entity_decode($flash[2] ?? '', ENT_QUOTES, 'UTF-8'), 'ok' => ($flash[1] ?? '') === 'success'];
}

/** Wait until $waiting connections of the site wait for its table $name; false when that takes 20 seconds. */
function pt_wait_for(string $site, int $waiting, string $name = 'posts'): bool
{
    $table = trim(pt_table($site, $name), '`');
    $own = (int)bts_pdo()->query('SELECT CONNECTION_ID()')->fetchColumn();
    $seen = [];
    $until = microtime(true) + 20;
    do {
        $now = [];
        foreach (bts_pdo()->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC) as $process) {
            $info = (string)($process['Info'] ?? '');
            if ((int)$process['Id'] !== $own && str_contains($info, $table) && preg_match('/^\s*(?:UPDATE|DELETE|INSERT)\b|FOR UPDATE\s*$/i', $info) === 1) {
                // The same statement, seen three times in a row, is waiting.
                $key = $process['Id'] . ' ' . $info;
                $now[$key] = ($seen[$key] ?? 0) + 1;
            }
        }
        $seen = $now;
        if (count(array_filter($seen, static fn(int $times): bool => $times >= 3)) >= $waiting) {
            return true;
        }
        usleep(30000);
    } while (microtime(true) < $until);
    return false;
}

/**
 * Send $first and $second, each from its own browser and from a page it had
 * open, so that both read the post before either writes it, and $first
 * writes first. $ready runs once both pages are open.
 *
 * @return array{0:array,1:array} Their answers.
 */
function pt_meet(string $site, array &$browsers, int $postId, string $first, string $second, ?callable $ready = null): array
{
    $forms = [];
    foreach ([$first, $second] as $index => $kind) {
        $forms[$index] = pt_form($site, $browsers[$index], $kind, $postId);
    }
    if ($ready !== null) {
        $ready();
    }
    $pdo = bts_pdo();
    $pdo->beginTransaction();
    try {
        $hold = $pdo->prepare('SELECT id FROM ' . pt_table($site, 'posts') . ' WHERE id = ? FOR UPDATE');
        $hold->execute([$postId]);
        $hold->fetchAll();
        $sockets = [];
        foreach ($forms as $index => [$path, $form]) {
            $sockets[$index] = pt_send($site, $path, $browsers[$index], $form);
            bts_expect(pt_wait_for($site, $index + 1), ($index === 0 ? $first : $second) . ' has read the post and waits for its row');
        }
    } finally {
        $pdo->commit();
    }
    return [pt_answer($site, $sockets[0], $browsers[0]), pt_answer($site, $sockets[1], $browsers[1])];
}

/** Check the end of a case: each change's answer, and where the post is. */
function pt_check(string $label, array $answers, array $expected, array $state, array $where): void
{
    foreach (['first', 'second'] as $index => $place) {
        [$ok, $message] = $expected[$index];
        bts_check($answers[$index]['ok'] === $ok && str_contains($answers[$index]['message'], $message), $label . ': the ' . $place . ' says "' . $answers[$index]['message'] . '"'
            . ($answers[$index]['ok'] === $ok && str_contains($answers[$index]['message'], $message) ? '' : ', not "' . $message . '"'));
    }
    foreach ($where as $what => $value) {
        bts_check_same($state[$what], $value, $label . ': ' . ['status' => 'the post\'s status', 'text' => 'its text', 'trash' => 'the text of its Trash records', 'public' => 'whether visitors can open it', 'revisions' => 'its revisions'][$what]);
    }
}

bts_section('Publish and Move to Trash', static function () use ($site, &$browsers): void {
    $post = pt_post($site, 'draft');
    pt_check('Publish first', pt_meet($site, $browsers, $post, 'publish', 'trash'), [[true, 'is live'], [false, PT_CHANGED]],
        pt_state($site, $post), ['status' => 'published', 'trash' => [], 'public' => true]);
    $post = pt_post($site, 'draft');
    pt_check('Move to Trash first', pt_meet($site, $browsers, $post, 'trash', 'publish'), [[true, 'to Trash'], [false, PT_CHANGED]],
        pt_state($site, $post), ['status' => 'trash', 'trash' => [PT_OLD], 'public' => false]);
});

bts_section('A quick edit and Move to Drafts', static function () use ($site, &$browsers): void {
    $post = pt_post($site, 'published');
    pt_check('The quick edit first', pt_meet($site, $browsers, $post, 'quick', 'drafts'), [[true, 'Post updated.'], [true, 'back to drafts']],
        pt_state($site, $post), ['status' => 'draft', 'text' => PT_NEW, 'trash' => [], 'public' => false, 'revisions' => [PT_OLD, PT_NEW]]);
    $post = pt_post($site, 'published');
    pt_check('Move to Drafts first', pt_meet($site, $browsers, $post, 'drafts', 'quick'), [[true, 'back to drafts'], [false, PT_CHANGED]],
        pt_state($site, $post), ['status' => 'draft', 'text' => PT_OLD, 'trash' => [], 'public' => false, 'revisions' => [PT_OLD]]);
});

bts_section('A quick edit and Move to Trash', static function () use ($site, &$browsers): void {
    $post = pt_post($site, 'published');
    pt_check('The quick edit first', pt_meet($site, $browsers, $post, 'quick', 'trash'), [[true, 'Post updated.'], [true, 'to Trash']],
        pt_state($site, $post), ['status' => 'trash', 'text' => PT_NEW, 'trash' => [PT_NEW], 'public' => false]);
    $post = pt_post($site, 'published');
    pt_check('Move to Trash first', pt_meet($site, $browsers, $post, 'trash', 'quick'), [[true, 'to Trash'], [false, PT_CHANGED]],
        pt_state($site, $post), ['status' => 'trash', 'text' => PT_OLD, 'trash' => [PT_OLD], 'public' => false, 'revisions' => []]);
    // The Stream's own Move to Trash carries what the page showed.
    $post = pt_post($site, 'published');
    pt_check('The quick edit first, then the Stream\'s Move to Trash', pt_meet($site, $browsers, $post, 'quick', 'stream-trash'), [[true, 'Post updated.'], [false, 'This post changed after the page loaded.']],
        pt_state($site, $post), ['status' => 'published', 'text' => PT_NEW, 'trash' => [], 'public' => true]);
});

bts_section('Admin\'s Quick Edit and the full editor', static function () use ($site, &$browsers): void {
    $title = static fn(int $post): string => (string)(bts_row($site, 'posts', 'id = ?', [$post])['title'] ?? '');
    $post = pt_post($site, 'published');
    pt_check('The Stream\'s quick edit first, then Admin\'s', pt_meet($site, $browsers, $post, 'quick', 'admin-quick'), [[true, 'Post updated.'], [true, 'Quick edit saved.']],
        pt_state($site, $post), ['status' => 'published', 'text' => PT_NEW, 'public' => true]);
    bts_check_same($title($post), 'A new title', 'The post\'s title then, from Admin\'s Quick Edit,');
    foreach (['admin-quick' => 'Admin\'s Quick Edit', 'editor' => 'The full editor\'s save'] as $kind => $label) {
        $post = pt_post($site, 'published');
        pt_check('Move to Trash first, then ' . lcfirst($label), pt_meet($site, $browsers, $post, 'trash', $kind), [[true, 'to Trash'], [false, PT_CHANGED]],
            pt_state($site, $post), ['status' => 'trash', 'trash' => [PT_OLD], 'public' => false]);
        $post = pt_post($site, 'published');
        pt_check($label . ' first, then Move to Drafts', pt_meet($site, $browsers, $post, $kind, 'drafts'), [[true, ''], [true, 'back to drafts']],
            pt_state($site, $post), ['status' => 'draft', 'text' => $kind === 'editor' ? PT_NEW : PT_OLD, 'public' => false]);
    }
    $post = pt_post($site, 'published');
    pt_check('The Stream\'s quick edit first, then the full editor\'s save', pt_meet($site, $browsers, $post, 'quick', 'editor'), [[true, 'Post updated.'], [true, 'Updated']],
        pt_state($site, $post), ['status' => 'published', 'text' => PT_NEW, 'revisions' => [PT_OLD, PT_NEW]]);
});

bts_section('A scheduled post moved to a later day as it goes out', static function () use ($site, &$browsers): void {
    $setting = static function (string $key, string $value) use ($site): void {
        bts_pdo()->prepare('INSERT INTO ' . pt_table($site, 'settings') . ' (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)')->execute([$key, $value]);
    };
    // The post's time has come, and the next visitor's request runs the tasks.
    $due = static fn(int $post): callable => static function () use ($site, $post, $setting): void {
        bts_pdo()->prepare('UPDATE ' . pt_table($site, 'posts') . ' SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 5 SECOND WHERE id = ?')->execute([$post]);
        $setting('scheduled_tasks_public_traffic_enabled', '1');
        $setting('scheduled_tasks_last_run_at', '0');
    };
    $details = static fn(int $post): array => array_values(array_intersect_key(bts_row($site, 'posts', 'id = ?', [$post]), ['title' => '', 'scheduled_at' => '']));
    foreach (['editor-later' => ['The full editor\'s save', 'Scheduled “', PT_NEW], 'admin-quick-later' => ['Admin\'s Quick Edit', 'Scheduled for', PT_OLD]] as $kind => [$label, $done, $text]) {
        $post = pt_post($site, 'scheduled');
        $answers = pt_meet($site, $browsers, $post, $kind, 'due', $due($post));
        $state = pt_state($site, $post);
        bts_check($answers[0]['ok'] && str_contains($answers[0]['message'], $done), $label . ' first: it says "' . $answers[0]['message'] . '"');
        bts_check_same([$state['status'], $state['text'], $state['public']], ['scheduled', $text, false], $label . ' first: the post\'s status, its text and whether visitors can open it');
        bts_check_same($details($post)[1], '2031-05-05 10:00:00', $label . ' first: the time it goes out');
        if ($kind === 'admin-quick-later') {
            bts_check_same($details($post)[0], 'A new title', $label . ' first: its title');
        }

        $post = pt_post($site, 'scheduled');
        $answers = pt_meet($site, $browsers, $post, 'due', $kind, $due($post));
        $state = pt_state($site, $post);
        bts_check(!$answers[1]['ok'] && $answers[1]['message'] === PT_CHANGED, 'The post goes out first: ' . lcfirst($label) . ' says "' . $answers[1]['message'] . '"');
        bts_check_same([$state['status'], $state['text'], $state['public']], ['published', PT_OLD, true], 'The post goes out first, then ' . lcfirst($label) . ': the post\'s status, its text and whether visitors can open it');
    }
    $setting('scheduled_tasks_public_traffic_enabled', '0');
});

bts_section('A Page edited and moved to Trash', static function () use ($site, &$browsers): void {
    $page = pt_post($site, 'published', 'page');
    $answers = pt_meet($site, $browsers, $page, 'page-editor', 'page-trash');
    bts_check($answers[0]['status'] === 302 && $answers[1]['status'] === 302, 'Both are answered');
    bts_check_same(pt_state($site, $page)['trash'], [PT_NEW], 'The text of the Page\'s Trash record');
});

bts_section('Where the database refuses the tags, nothing changed, and the answer says so', static function () use ($site, &$browsers): void {
    $terms = trim(pt_table($site, 'post_terms'), '`');
    foreach (['publish' => ['draft', 'Publish failed. Please try again.', 'published', 'is live'], 'drafts' => ['published', 'Move to drafts failed. Please try again.', 'draft', 'back to drafts']] as $kind => [$status, $failed, $after, $done]) {
        $post = pt_post($site, $status);
        $before = bts_row($site, 'posts', 'id = ?', [$post]);
        [$path, $form] = pt_form($site, $browsers[0], $kind, $post);
        bts_pdo()->exec("RENAME TABLE `{$terms}` TO `{$terms}_away`");
        try {
            $answer = pt_answer($site, pt_send($site, $path, $browsers[0], $form), $browsers[0]);
        } finally {
            bts_pdo()->exec("RENAME TABLE `{$terms}_away` TO `{$terms}`");
        }
        bts_check(!$answer['ok'] && $answer['message'] === $failed, ucfirst($kind) . ' says "' . $answer['message'] . '"');
        bts_check(bts_row($site, 'posts', 'id = ?', [$post]) === $before, 'The post\'s row is as it was, to the letter');
        bts_check_same(pt_state($site, $post)['revisions'], [], 'Its revisions');
        $answer = pt_answer($site, pt_send($site, $path, $browsers[0], $form), $browsers[0]);
        $state = pt_state($site, $post);
        bts_check($answer['ok'] && str_contains($answer['message'], $done) && $state['status'] === $after, 'Sent again once the tags can be written, it works: "' . $answer['message'] . '"');
    }
});

bts_section('A new post whose category another save adds at the same moment', static function () use ($site, &$browsers): void {
    // As on a new site: no post has brought the composer's category yet.
    $terms = pt_table($site, 'terms');
    bts_pdo()->exec("DELETE FROM {$terms} WHERE term_type = 'category' AND slug = 'stream'");
    $composer = bts_request($site, '/admin/stream-composer.php', $browsers[0])['body'];
    bts_expect(preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer, $key) === 1, 'The composer is open');
    $form = ['csrf_token' => bts_token($composer), 'composer_request_key' => html_entity_decode($key[1], ENT_QUOTES, 'UTF-8'), 'stream_body' => PT_OLD, 'stream_slug' => 'first-of-two', 'stream_submit_action' => 'publish'];
    $pdo = bts_pdo();
    $pdo->beginTransaction();
    try {
        $pdo->exec("INSERT INTO {$terms} (term_type, name, slug, created_at, updated_at) VALUES ('category', 'Stream', 'stream', NOW(), NOW())");
        $category = (int)$pdo->lastInsertId();
        $socket = pt_send($site, '/admin/quick-post.php', $browsers[0], $form);
        bts_expect(pt_wait_for($site, 1, 'terms'), 'The new post waits for the category the other save adds');
    } finally {
        $pdo->commit();
    }
    $answer = pt_answer($site, $socket, $browsers[0]);
    bts_check($answer['ok'], 'The composer says "' . $answer['message'] . '"');
    $post = bts_row($site, 'posts', 'slug = ?', ['first-of-two']);
    bts_check(($post['status'] ?? '') === 'published' && trim((string)$post['content_body']) === PT_OLD, 'The post is published');
    $has = $pdo->prepare('SELECT term_id FROM ' . pt_table($site, 'post_terms') . ' WHERE post_id = ? AND is_primary = 1');
    $has->execute([(int)($post['id'] ?? 0)]);
    bts_check_same(array_map('intval', $has->fetchAll(PDO::FETCH_COLUMN)), [$category], 'Its category is the one the other save added');
    bts_check_same((int)$pdo->query("SELECT COUNT(*) FROM {$terms} WHERE term_type = 'category' AND slug = 'stream'")->fetchColumn(), 1, 'How many of that category there are');
});

bts_section('What is announced is stored by then', static function () use ($site): void {
    $posts = [pt_post($site, 'draft'), pt_post($site, 'draft')];
    $seen = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $db = bms_db_config();
        $other = new PDO(bms_db_dsn($db), (string)$db['user'], (string)$db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $seen = [];
        bms_register_publication_transition_handler('probe', static function (array $transition) use ($other, $prefix, $pdo, &$seen): void {
            $row = $other->query('SELECT status FROM `' . $prefix . 'posts` WHERE id = ' . (int)$transition['post_id'])->fetchColumn();
            $seen[] = $transition['event_type'] . ', which another connection reads as ' . $row . ($pdo->inTransaction() ? ', in a transaction' : '');
        });
        [$first, $second] = $arguments['posts'];
        $find = static fn(int $id): ?array => bms_find_database_content_by_id($id, ['drafts', 'published']);
        bms_publish_file('', $find($first));
        bms_unpublish_file('', $find($first));
        bms_publish_file('', $find($first));
        bms_delete_content_file('', '', $find($first));
        // Refused: nothing is announced.
        $pdo->exec('RENAME TABLE `' . $prefix . 'post_terms` TO `' . $prefix . 'post_terms_away`');
        try {
            bms_publish_file('', $find($second));
            $seen[] = 'the refused publish returned';
        } catch (Throwable $e) {
            $seen[] = 'refused';
        } finally {
            $pdo->exec('RENAME TABLE `' . $prefix . 'post_terms_away` TO `' . $prefix . 'post_terms`');
        }
        // A handler that fails changes nothing about the post, or the answer.
        bms_register_publication_transition_handler('probe', static function (): void {
            throw new RuntimeException('A handler that fails.');
        });
        $published = bms_publish_file('', $find($second));
        $seen[] = 'published ' . ($published['status'] ?? '') . ' with a failing handler';
        bts_out($seen);
        PHP, ['posts' => $posts]);
    bts_check_same($seen, ['published, which another connection reads as published', 'unpublished, which another connection reads as draft', 'published, which another connection reads as published', 'unpublished, which another connection reads as trash',
        'refused', 'published published with a failing handler'], 'Publish, Move to Drafts, Publish, Move to Trash, a refused Publish, and one with a failing handler, as they are announced:');
});

bts_section('Where the database does not confirm a change, the message says so', static function () use ($site): void {
    $post = pt_post($site, 'draft');
    $message = (string)bts_run($site, <<<'PHP'
        $db = bms_db_config();
        $other = new PDO(bms_db_dsn($db), (string)$db['user'], (string)$db['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $connection = (int)$pdo->query('SELECT CONNECTION_ID()')->fetchColumn();
        try {
            bms_content_transaction(static function () use ($pdo, $prefix, $other, $connection, $arguments): void {
                $pdo->exec('UPDATE `' . $prefix . "posts` SET title = 'Lost' WHERE id = " . (int)$arguments['id']);
                $other->exec('KILL ' . $connection);
                usleep(200000);
            });
            bts_out('stored');
        } catch (Throwable $e) {
            bts_out(bms_admin_exception_message($e, 'a general message'));
        }
        PHP, ['id' => $post]);
    bts_check_same($message, 'The database did not confirm this change. Check the post before you try again.', 'The message once the connection is lost before the change is stored');
    bts_check((string)(bts_row($site, 'posts', 'id = ?', [$post])['title'] ?? '') !== 'Lost', 'The post is as it was');
});

bts_finish('Posts changed together test');
