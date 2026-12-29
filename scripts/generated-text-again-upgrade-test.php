<?php
/**
 * Upgrade regression test for migration 0045 (the titles and descriptions
 * migrations 0036 and 0037 passed over, Work 90B).
 *
 * v0.8.5 and earlier stored a backslash before each quotation mark of a
 * title, search title or description a save made from a post's text, and one
 * more round at each save, so a post that says He said "no" was called
 * He said \"no\", and one with a "<" after the quote was cut short there as
 * well. And a post whose text began with a tag got a title with a date, such
 * as "Media post from Nov 20, 2025", which its time, stored in UTC by the old
 * full editor, puts on the next day in the evening. Both looked like the
 * owner's to 0036 and 0037.
 *
 * In a disposable site past 0044, with posts, a Page and copies in Trash that
 * hold what v0.8.3 and v0.8.7 stored, it runs the owner-run migration helper
 * and checks that 0045 is the only pending migration, and that it:
 *
 * - makes those values again, in the columns and in the front matter, with
 *   what saving the post now would store, and the content hash follows;
 * - keeps every value the owner wrote, also one that reads like such a value
 *   in a post made after the site left v0.8.5, one that is what the old
 *   helpers would have made, typed since 0036 ran, and one made from text
 *   edited since;
 * - changes no slug, time, text or other column, and no other table;
 * - changes nothing when run again;
 *
 * and that the public page and the feed show the values.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

const GA_MIGRATION = '0045_generated_text_again';
const GA_SITE_NAME = 'Upgrade 0045 Fixture';
/** When the site left v0.8.5: when migration 0029 ran. */
const GA_LEFT_V085 = '2025-11-30 12:00:00';

/** A JSON value for a check's label. */
function ga_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: 'null';
}

/**
 * The posts: text, the title, search title and description stored before,
 * and after (null for the same), when it was made (created_at, in UTC), the
 * time its front matter keeps, its date, its type, and whether it is in Trash.
 */
function ga_cases(): array
{
    $dated = ['Media post from Nov 20, 2025', 'Media post from Nov 20, 2025', 'Short-form stream post from ' . GA_SITE_NAME . ' on November 20, 2025.'];
    $quotes = ['body' => 'He said "no" and left the room.', 'before' => ['He said \"no\" and left the room', 'He said \"no\" and left the room', 'He said \"no\" and left the room.'],
        'after' => ['He said "no" and left the room', 'He said "no" and left the room', 'He said "no" and left the room.']];
    $evening = ['body' => "<p>Moved from the old blog.</p>\n\nMore.", 'before' => $dated, 'after' => ['Moved from the old blog', 'Moved from the old blog', 'Moved from the old blog. More.'],
        // Eight in the evening of November 20 in Indiana.
        'created_at' => '2025-11-21 01:00:00', 'front_time' => '2025-11-21 01:00:00', 'date' => '2025-11-20'];
    return [
        'ga-quotes' => $quotes + ['what' => 'quotation marks'],
        'ga-quotes-twice' => ['before' => ['He said \\\\\"no\\\\\" and left the room', 'He said \\\\\"no\\\\\" and left the room', 'He said \\\\\"no\\\\\" and left the room.'], 'what' => 'quotation marks, saved twice'] + $quotes,
        'ga-quotes-cut' => ['body' => 'She said "hi" and I <3 this town.', 'before' => ['She said \"hi\" and I', 'She said \"hi\" and I', 'She said \"hi\" and I'],
            'after' => ['She said "hi" and I <3 this town', 'She said "hi" and I <3 this town', 'She said "hi" and I <3 this town.'], 'what' => 'quotation marks and a "<" after them'],
        'ga-quotes-own-title' => ['before' => ['My own title', 'He said \"no\" and left the room', 'He said \"no\" and left the room.'], 'after' => [null, 'He said "no" and left the room', 'He said "no" and left the room.'], 'what' => 'quotation marks and a title the owner wrote'] + $quotes,
        'ga-evening' => $evening + ['what' => 'a tag first, posted in the evening'],
        'ga-evening-imported' => ['created_at' => '2025-12-20 15:00:00', 'what' => 'a tag first, posted in the evening and imported later'] + $evening,
        'ga-page' => ['body' => "He said \"no\" to it all.\n\nMore <b>x</b> of it.", 'type' => 'page', 'before' => ['The Songs', '', 'He said \"no\" to it all. More'], 'after' => [null, null, 'He said "no" to it all. More x of it.'], 'what' => 'quotation marks, a Page'],
        // Brought by an export of a site that ran v0.8.5: all three alike.
        'ga-brought' => ['created_at' => '2025-12-20 15:00:00', 'front_time' => '2025-12-20 10:00:00', 'what' => 'quotation marks in all three, made since the site left v0.8.5'] + $quotes,
        // The owner's.
        'ga-own-backslash' => ['created_at' => '2025-12-20 15:00:00', 'front_time' => '2025-12-20 10:00:00', 'before' => ['He said \"no\" and left the room', 'Another', 'My words'], 'after' => [null, null, null], 'what' => 'a title with backslashes the owner typed since'] + $quotes,
        // What the old helpers would have made, typed since 0036 ran.
        'ga-own-short' => ['body' => 'Moving day <em>at last</em>! Photos below.', 'before' => ['Moving day', 'Moving day', 'Moving day'], 'after' => [null, null, null], 'created_at' => '2026-02-10 15:00:00', 'what' => 'a short title the owner typed since'],
        'ga-own-short-page' => ['body' => 'Dinner <3 for two, by the harbour.', 'type' => 'page', 'before' => ['Dinner', '', 'Dinner'], 'after' => [null, null, null], 'created_at' => '2026-02-10 15:00:00', 'what' => 'a short description the owner typed since, a Page'],
        'ga-own-date' => ['before' => ['Media post from Nov 18, 2025', 'Media post from Nov 18, 2025', 'My words'], 'after' => [null, null, null], 'what' => 'a title with a date of the owner\'s'] + $evening,
        'ga-edited' => ['body' => 'He said "yes" after all.', 'before' => $quotes['before'], 'after' => [null, null, null], 'what' => 'text edited since'],
        'ga-right' => ['before' => $quotes['after'], 'after' => [null, null, null], 'what' => 'values that are right'] + $quotes,
        'ga-trash-quotes' => ['trash' => true, 'what' => 'quotation marks, in Trash'] + $quotes,
        'ga-trash-evening' => ['trash' => true, 'what' => 'a tag first, posted in the evening, in Trash'] + $evening,
    ];
}

/** Every row of every table, for finding what changed. */
function ga_snapshot(string $site): array
{
    return (array)bts_run($site, <<<'PHP'
        $tables = [];
        foreach ($pdo->query("SHOW TABLES LIKE '" . str_replace('_', '\\_', $prefix) . "%'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
            $rows = $pdo->query('SELECT * FROM `' . $table . '`')->fetchAll(PDO::FETCH_ASSOC);
            $tables[substr($table, strlen($prefix))] = $rows;
        }
        bts_out($tables);
        PHP);
}

/** The title, search title and description a row holds, and whether its front matter and hash agree with them. */
function ga_values(array $row): array
{
    $front = json_decode((string)$row['content_front_matter'], true) ?: [];
    $values = [(string)$row['title'], (string)($front['seo_title'] ?? ''), (string)($row['description'] ?? $front['description'] ?? '')];
    $agrees = ($front['title'] ?? null) === $values[0] && ($front['description'] ?? null) === $values[2]
        && $row['content_hash'] === hash('sha256', $row['content_body'] . "\n" . $row['content_front_matter']);
    return [$values, $agrees];
}

$site = bts_site_start(['config' => ['site_name' => GA_SITE_NAME, 'timezone' => 'America/Indiana/Indianapolis']]);

bts_section('The upgrade runs migration 0045', static function () use ($site): void {
    $cases = ga_cases();
    $ids = bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('UPDATE `' . $prefix . "migrations` SET ran_at = ? WHERE migration = '0029_accounts_sessions_and_limits'")->execute([$arguments['left']]);
        $pdo->prepare('DELETE FROM `' . $prefix . 'migrations` WHERE migration = ?')->execute([$arguments['migration']]);
        $post = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_source, storage_mode, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at, federation_withheld)'
            . " VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'database', 'database', ?, ?, ?, ?, ?, ?, ?, ?, 1)");
        $trash = $pdo->prepare('INSERT INTO `' . $prefix . 'trash` (post_id, title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at)'
            . " VALUES (?, ?, ?, 'published', ?, ?, ?, 'stream', ?, ?, 'database', ?, ?, ?, '2025-11-29 10:00:00')");
        $ids = [];
        foreach ($arguments['cases'] as $slug => $case) {
            $type = $case['type'] ?? 'stream';
            $inTrash = !empty($case['trash']);
            $created = $case['created_at'] ?? '2025-11-10 15:00:00';
            $date = $case['date'] ?? substr($created, 0, 10);
            [$title, $seoTitle, $description] = $case['before'];
            $body = "\n" . $case['body'] . "\n";
            // The front matter v0.8.3 and v0.8.7 stored.
            $front = json_encode(['title' => $title, 'slug' => $slug, 'status' => 'published', 'content_type' => $type, 'date' => $date, 'description' => $description, 'category' => $type === 'page' ? 'Page' : 'Stream', 'tags' => '',
                'stream_created_at' => $type === 'page' ? '' : ($case['front_time'] ?? $created), 'seo_title' => $seoTitle, 'robots' => '', 'featured_media' => '', 'media_gallery' => []], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $hash = hash('sha256', $body . "\n" . $front);
            $post->execute([$owner, $title, $slug, $inTrash ? 'trash' : 'published', $type, $description, $body, $front, $type === 'page' ? 'Page' : 'Stream', $type, 'content/' . ($type === 'page' ? 'pages/published' : 'published') . '/' . $slug . '.md', $date, $hash, $created, $created, $case['front_time'] ?? $created]);
            $ids[$slug] = (int)$pdo->lastInsertId();
            if ($inTrash) {
                $trash->execute([$ids[$slug], $title, $slug, $slug . '.md', '20251129-050000-published-' . $slug . '.md', 'content/trash/' . $slug . '.md', $body, $front, $hash, $owner, $owner]);
            }
        }
        bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        bts_out($ids);
        PHP, ['cases' => $cases, 'left' => GA_LEFT_V085, 'migration' => GA_MIGRATION]);
    $pending = bts_run($site, 'bts_out(bms_pending_migration_names($pdo));');
    bts_check($pending === [GA_MIGRATION], '0045 is the only pending migration (' . ga_show($pending) . ')');

    $before = ga_snapshot($site);
    $helper = bts_capture([PHP_BINARY, '-d', 'memory_limit=128M', bts_site($site)['root'] . '/scripts/run-migrations.php', '--run', '--confirm-backup', '--from-version=0.8.11']);
    $after = ga_snapshot($site);
    bts_check($helper['status'] === 0 && str_contains($helper['stdout'], GA_MIGRATION), 'The owner-run helper runs 0045 with memory_limit=128M' . ($helper['status'] === 0 ? '' : ': ' . $helper['stdout'] . $helper['stderr']));

    $rows = static fn(array $snapshot, string $table, string $key): array => array_column($snapshot[$table], null, $key);
    [$posts, $was] = [$rows($after, 'posts', 'id'), $rows($before, 'posts', 'id')];
    [$copies, $copyWas] = [$rows($after, 'trash', 'post_id'), $rows($before, 'trash', 'post_id')];
    foreach ($cases as $slug => $case) {
        $id = (int)$ids[$slug];
        $want = array_map(static fn(?string $after, string $before): string => $after ?? $before, $case['after'], $case['before']);
        foreach (!empty($case['trash']) ? ['' => [$posts[$id], $was[$id]], ', the copy' => [$copies[$id], $copyWas[$id]]] : ['' => [$posts[$id], $was[$id]]] as $where => [$row, $old]) {
            [$values, $agrees] = ga_values($row);
            $free = ['title' => 1, 'description' => 1, 'content_front_matter' => 1, 'content_hash' => 1, 'in_sitemap' => 1];
            $front = json_decode((string)$row['content_front_matter'], true);
            $oldFront = json_decode((string)$old['content_front_matter'], true);
            bts_check($values === $want && $agrees && array_diff_key($row, $free) === array_diff_key($old, $free) && array_diff_key($front, ['title' => 1, 'seo_title' => 1, 'description' => 1]) === array_diff_key($oldFront, ['title' => 1, 'seo_title' => 1, 'description' => 1]),
                ucfirst($case['what']) . $where . ': ' . ga_show($want) . ', and nothing else of it changes' . ($values === $want ? '' : ' (got ' . ga_show($values) . ')'));
        }
    }
    unset($before['posts'], $after['posts'], $before['trash'], $after['trash'], $before['migrations'], $after['migrations'], $before['upgrade_history'], $after['upgrade_history']);
    $changed = array_keys(array_filter($after, static fn(array $rows, string $table): bool => $rows !== ($before[$table] ?? null), ARRAY_FILTER_USE_BOTH));
    bts_check($changed === [], 'No other table changes (' . ga_show($changed) . ')');

    $visitor = [];
    $page = (string)bts_request($site, '/stream/ga-quotes/', $visitor)['body'];
    bts_check(preg_match('/<title>(.*?)<\/title>/s', $page, $title) === 1 && str_contains(html_entity_decode($title[1], ENT_QUOTES, 'UTF-8'), 'He said "no" and left the room') && !str_contains($page, 'said \\'),
        'The public page shows the title without backslashes (' . ($title[1] ?? '') . ')');
    $feed = (string)bts_request($site, '/stream/feed.xml', $visitor)['body'];
    bts_check(str_contains($feed, 'Moved from the old blog') && substr_count($feed, 'Media post from') === 1, 'The feed names the evening posts by their words, and keeps the owner\'s own dated title');
});

bts_section('Running it again changes nothing', static function () use ($site): void {
    $before = ga_snapshot($site);
    bts_run($site, '(require __DIR__ . "/_bonumark_stream/migrations/php/' . GA_MIGRATION . '.php")($pdo, $prefix); bts_out(true);');
    bts_check(ga_snapshot($site) === $before, 'Its step, run again, changes nothing');
});

bts_site_stop($site);
bts_finish('Migration 0045 upgrade test');
