<?php
/**
 * Remote reply text in Admin → ActivityPub (Work 59D, L53).
 *
 * Admin → ActivityPub showed a remote reply's stored text with nl2br(), but
 * that text has a space between the reply's blocks (Work 59C, L45), and
 * replies stored by v0.8.7 and earlier have nothing there at all, so a
 * reply of paragraphs and a list read as one line. The text now comes from
 * the sanitized HTML kept for the reply (bms_ap_admin_reply_lines()), with
 * each paragraph, list item, and line on a line of its own.
 *
 * In a disposable install, Admin → ActivityPub shows:
 *
 * - a reply stored by this version, with two paragraphs, a line break, and
 *   a list, one line for each;
 * - the same reply stored as v0.8.7 stored it, with its text run together,
 *   the same way;
 * - a reply with no HTML kept, its stored text as it is.
 *
 * Nothing stored changes: the page only reads.
 *
 * Approve is for the reply the page showed (Work 87): one changed since is
 * not approved, and the page says so and shows it as it is now. Reject works.
 *
 * BMS_REPLY_LINES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_* with
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_REPLY_LINES_TEST_SOURCE') ?: dirname(__DIR__);

/**
 * The text Admin → ActivityPub shows for the reply from $actorUri: its lines,
 * from the paragraph after the actor's address, or null when none is shown.
 */
function reply_lines_shown(string $html, string $actorUri): ?array
{
    $address = htmlspecialchars($actorUri, ENT_QUOTES, 'UTF-8');
    if (preg_match('#<small>' . preg_quote($address, '#') . '</small><p>(.*?)</p>#s', $html, $match) !== 1) {
        return null;
    }
    $lines = preg_split('#<br\s*/?>\R?#', $match[1]) ?: [];
    return array_map(static fn(string $line): string => html_entity_decode($line, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $lines);
}

bts_section('Remote reply text in Admin → ActivityPub', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $remote = '<p><span class="h-card"><a href="https://social.example/@alice" class="u-url mention">@<span>alice</span></a></span> Hello there</p><p>Second paragraph<br />next line</p><ul><li>one</li><li>two</li></ul>';
    $replies = [
        'https://social.example/users/current' => ['stored by this version', null, null],
        'https://social.example/users/older' => ['stored by v0.8.7, its text run together',
            '<p><a href="https://social.example/@alice" rel="nofollow noopener noreferrer">@alice</a> Hello there</p><p>Second paragraph<br>next line</p><ul><li>one</li><li>two</li></ul>',
            '@alice Hello thereSecond paragraphnext lineonetwo'],
        'https://social.example/users/plain' => ['with no HTML kept', '', 'Plain text only'],
    ];
    $stored = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/activitypub-interactions.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = 'A post with replies.';
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Replied post', 'replied-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/replied-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        $post = (int)$pdo->lastInsertId();
        $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, NULL, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $reply = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_replies` (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, parent_reply_id, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, remote_published_at, remote_updated_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, ?, 1, ?, NULL, ?, ?, ?, ?, 'pending', 'active', UTC_TIMESTAMP(), NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $stored = [];
        foreach ($arguments['replies'] as $actorUri => [, $html, $text]) {
            if ($html === null) {
                // As the inbox stores a reply: the sanitized HTML and its text.
                $content = bms_activitypub_sanitize_remote_html($arguments['remote']);
                [$html, $text] = [$content['html'], $content['text']];
            }
            $name = basename($actorUri);
            $actor->execute([$actorUri, $name, ucfirst($name), $actorUri . '/inbox', $actorUri . '#main-key', $actorUri]);
            $object = $actorUri . '/statuses/1';
            $reply->execute([(int)$pdo->lastInsertId(), $actorUri, $object, $object . '/activity', $object . '/activity', $post, 'https://local.test/objects/1', 'https://local.test/objects/1', $html, $text, hash('sha256', $html . $text)]);
            $stored[$actorUri] = [$html, $text];
        }
        bts_out($stored);
        PHP, ['replies' => $replies, 'remote' => $remote]);

    $owner = bts_login($site);
    $page = bts_request($site, '/admin/activitypub.php', $owner);
    bts_check($page['status'] === 200, 'Admin → ActivityPub opens');
    $expected = ['@alice Hello there', 'Second paragraph', 'next line', 'one', 'two'];
    foreach ($replies as $actorUri => [$what]) {
        $shown = reply_lines_shown((string)$page['body'], $actorUri);
        $want = $actorUri === 'https://social.example/users/plain' ? ['Plain text only'] : $expected;
        bts_check($shown === $want, 'A reply ' . $what . ' shows ' . bts_show($want) . ($shown === $want ? '' : ' (got ' . bts_show($shown) . ')'));
    }

    // The page only reads: what each reply keeps is unchanged.
    foreach ($stored as $actorUri => [$html, $text]) {
        $row = bts_row($site, 'activitypub_remote_replies', 'actor_uri = ?', [$actorUri]);
        bts_check((string)($row['content_html'] ?? '') === $html && (string)($row['content_text'] ?? '') === $text, 'The reply from ' . basename($actorUri) . ' keeps its stored HTML and text');
    }

    // A reply its author changes between opening the page and the press.
    $form = static function (string $html, string $actorUri): array {
        $record = preg_match('#<article class="ap-record" id="ap-reply-\d+">(?:(?!</article>).)*?' . preg_quote($actorUri, '#') . '.*?</article>#s', $html, $match) === 1 ? $match[0] : '';
        preg_match_all('/<input type="hidden" name="(activitypub_action|reply_id|reply_shown)" value="([^"]*)"/', strstr($record, 'Approve', true) ?: '', $fields);
        return array_combine($fields[1], $fields[2]);
    };
    $actorUri = 'https://social.example/users/current';
    $fields = $form((string)$page['body'], $actorUri);
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "activitypub_remote_replies` SET content_html = '<p>Something else now</p>', content_text = 'Something else now' WHERE actor_uri = ?")->execute([$actorUri]);
    $state = static fn(): string => (string)bts_row($site, 'activitypub_remote_replies', 'actor_uri = ?', [$actorUri])['moderation_state'];
    $press = static function (string $moderation, array $fields) use ($site, &$owner, &$page): string {
        $answer = bts_request($site, '/admin/activitypub.php', $owner, ['csrf_token' => bts_token($page['body']), 'moderation' => $moderation] + $fields);
        $to = (string)preg_replace('/^https?:\/\/[^\/]+/', '', $answer['location']);
        $page = bts_request($site, (string)strtok($to, '#'), $owner);
        return $to;
    };
    $to = $press('approve', $fields);
    bts_check($state() === 'pending', 'A reply that changed after the page was opened is not approved');
    bts_check($to === '/admin/activitypub.php?reply_changed=' . $fields['reply_id'] . '#ap-reply-' . $fields['reply_id'] && substr_count($page['body'], 'This is how it reads now.') === 1 && str_contains($page['body'], 'This reply changed after you opened the page, so it wasn’t approved.') && reply_lines_shown((string)preg_replace('#<p><strong>This reply changed.*?</p>#s', '', $page['body']), $actorUri) === ['Something else now'], 'The page says that it changed, and shows it as it is now (' . $to . ')');
    $press('approve', $form((string)$page['body'], $actorUri));
    bts_check($state() === 'approved' && str_contains($page['body'], 'Remote reply moderation state updated.'), 'Read again, it is approved');
    $press('reject', $fields);
    bts_check($state() === 'rejected', 'Reject asks for nothing');
    bts_site_stop($site);
});

bts_finish('Remote reply text in Admin → ActivityPub test');
