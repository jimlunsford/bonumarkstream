<?php
/**
 * What the owner types is saved, or comes back (Work 85A): the full editor
 * of Stream Posts and Pages, New Page, the composer and the Stream's Quick
 * edit, on a disposable install.
 *
 * Over HTTP:
 *
 * - A save over a version newer than the one the editor was opened on, in its
 *   content or its status, writes nothing and brings the editor back with
 *   everything that was typed; a second one saves over it, with the other
 *   version in Revisions. The held row is checked too. A form that sends no
 *   hash, as one opened before an upgrade, saves as before.
 * - Each save that is refused keeps what was typed, in the post, the Page and
 *   New Page.
 * - A save of a post or a Page that went to Trash meanwhile says so, and
 *   once it is restored its editor has what was typed. New Page sent twice
 *   makes one Page. An autosave of an editor opened before the last save
 *   doesn't take the place of a newer one's, also not once its own save was
 *   refused for that and its form came back.
 * - Schedule without a time is refused, in the editor, Admin Quick Edit and
 *   the composer.
 * - An emptied post is refused when it is, or is to be, published or
 *   scheduled, and not when it has a link card, media or a place.
 * - The editor says when the text was last saved, in UTC: publishing and
 *   pinning do not count.
 * - The composer counts a line break as one character, and answers a request
 *   larger than PHP takes.
 * - bms_link_preview_first_url() reads an address whole, and without the
 *   marks of bold or italics around it.
 *
 * In Chrome, scripts/editor-writing-browser-test.cjs does the rest with key
 * presses, clicks and the clipboard: bold with italics inside, bold that ends
 * in a web address, typing in bold and italics, code boxes, pastes and undo,
 * Bullets and Numbers, media and rules, a text longer than its pane, a button
 * whose save was stopped, one post in two editors and on two devices, Discard
 * beside a newer copy, what is typed on after a refused save, Back to the
 * editor, New Page after Back, the kept copy, Quick edit, the composer, a site
 * that doesn't answer, texts written while signed out in two tabs and what
 * stood beside them, two accounts in one browser, and a text the composer keeps
 * in two browsers.
 *
 * CI runs it in three parts, by its one argument: writing, all that is over
 * HTTP and what is typed in the editor; editor, what the full editor keeps; and
 * composer, what the composer and Quick edit do. Without one, it runs all.
 *
 * BMS_EDITOR_WRITING_TEST_SOURCE optionally selects the application tree to
 * test. Requires Chrome and playwright-core (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1. BMS_EDITOR_WRITING_REPORT optionally names a folder
 * for the browser log.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$part = (string)($argv[1] ?? '');
if (!in_array($part, ['', 'writing', 'editor', 'composer'], true) || $argc > 2) {
    fwrite(STDERR, "Usage: php scripts/editor-writing-runtime-test.php [writing|editor|composer]\n");
    exit(2);
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_EDITOR_WRITING_TEST_SOURCE') ?: dirname(__DIR__);
$site = bts_site_start(['source' => $source, 'config' => ['timezone' => 'America/Indianapolis'], 'accounts' => ['second' => 'commenter', 'guest' => 'commenter'], 'php_ini' => ['post_max_size=1M', 'upload_max_filesize=1M']]);
$owner = bts_login($site);
$ids = bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
    require_once __DIR__ . '/_bonumark_stream/app/pages.php';
    require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $make = static function (string $slug, string $status, string $body = 'Some text.', string $type = 'stream', array $more = []) use ($owner): int {
        $at = $status === 'scheduled' ? gmdate('Y-m-d H:i:00', time() + 3 * 86400) : '';
        $page = bms_parse_markdown_string(bms_build_markdown_document($more + ['title' => ucfirst($slug), 'slug' => $slug, 'status' => $status, 'content_type' => $type, 'date' => date('Y-m-d'), 'stream_created_at' => date('Y-m-d H:i:s'), 'scheduled_at' => $at], $body));
        return match (true) {
            $type === 'page' => bms_insert_new_page($page, $status === 'published' ? 'pages/published' : 'pages/drafts', $slug . '.md', $owner),
            $status === 'scheduled' => bms_schedule_post_page($page, 'scheduled', $slug . '.md', $owner, $at),
            default => bms_upsert_database_content($page, $status === 'published' ? 'published' : 'drafts', $slug . '.md', $owner),
        };
    };
    $ids = [];
    foreach (['code' => 'draft', 'paste' => 'draft', 'intent' => 'draft', 'intentScheduled' => 'scheduled', 'twopost' => 'draft', 'quick' => 'published', 'stale' => 'draft', 'other' => 'draft', 'out' => 'scheduled', 'refused' => 'draft', 'emptied' => 'published', 'time' => 'scheduled', 'copies' => 'published'] as $name => $status) {
        $ids[$name] = $make('writing-' . strtolower($name), $status);
    }
    foreach (['trashed' => 'published', 'autosaved' => 'draft', 'typedon' => 'draft', 'backed' => 'draft', 'devices' => 'draft'] as $name => $status) {
        $ids[$name] = $make('writing-' . $name, $status);
    }
    foreach (['intentPage', 'twoPage', 'keptPage', 'stalePage', 'refusedPage', 'trashedPage', 'autosavedPage', 'typedonPage', 'backedPage', 'devicesPage'] as $name) {
        $ids[$name] = $make('writing-' . strtolower($name), 'draft', 'Some text.', 'page');
    }
    $make('harbor', 'published', 'Some text.', 'page');
    $ids['numbered'] = $make('harbor-2', 'draft', 'Some text.', 'page', ['title' => 'Harbor']);
    $ids['card'] = $make('writing-card', 'published', 'See https://example.com/a', 'stream', ['link_preview_url' => 'https://example.com/b', 'link_preview_title' => 'A card']);
    require_once __DIR__ . '/_bonumark_stream/app/places.php';
    $ids['place'] = (int)bms_place_save(['name' => 'Community Health Center of the Whole of Bartholomew County', 'category' => 'healthcare', 'locality' => 'Columbus', 'region' => 'Indiana', 'latitude' => '39.2', 'longitude' => '-85.9', 'default_display_mode' => 'exact'])['id'];
    $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, uploaded_by, created_at, updated_at) VALUES (?, ?, ?, 'image/png', 1000, 1600, 1200, ?, NOW(), NOW())")
        ->execute(['bms-0123456789abcdef0123456789abcdef.png', str_repeat('LongPhotoName_', 6) . '.png', 'media/2026/12/bms-0123456789abcdef0123456789abcdef.png', $owner]);
    $ids['media'] = (int)$pdo->lastInsertId();
    $pdo->exec("UPDATE `{$prefix}posts` SET created_at = created_at - INTERVAL 3 DAY, updated_at = updated_at - INTERVAL 3 DAY");
    // Another account that can post, beside one that can't.
    $pdo->exec("UPDATE `{$prefix}users` SET role = 'admin' WHERE username = 'second'");
    bts_out($ids);
    PHP);

/** The texts of the revisions of the post with the id $id. */
$revisions = static function (int $id) use ($site): array {
    $statement = bts_pdo()->prepare('SELECT content_body FROM `' . bts_site($site)['prefix'] . 'revisions` WHERE post_id = ?');
    $statement->execute([$id]);
    return array_map('trim', $statement->fetchAll(PDO::FETCH_COLUMN));
};
/** The posts row with the id $id. */
$row = static fn(int $id): array => bts_row($site, 'posts', 'id = ?', [$id]);
$body = static fn(int $id): string => trim((string)$row($id)['content_body']);
$url = static fn(int $id): string => '/admin/' . ((string)$row($id)['post_type'] === 'page' ? 'page-edit' : 'edit') . '.php?id=' . $id;
/** The editor's form at $address, as it opens. */
$form = static function (string $address) use ($site, &$owner): array {
    return bts_form_fields(bts_request($site, $address, $owner)['body'], 'name="body_markdown"');
};
/** Sends $fields to $address; returns the page it leads to: its address, path and query, its HTML, and its form. */
$send = static function (string $address, array $fields) use ($site, &$owner): array {
    $answer = bts_request($site, $address, $owner, $fields);
    $to = (string)$answer['location'];
    $next = $to === '' ? $answer : bts_request($site, (string)parse_url($to, PHP_URL_PATH) . '?' . (string)parse_url($to, PHP_URL_QUERY), $owner);
    return ['to' => (string)parse_url($to, PHP_URL_PATH) . '?' . (string)parse_url($to, PHP_URL_QUERY), 'html' => (string)$next['body'],
        'form' => str_contains((string)$next['body'], 'name="body_markdown"') ? bts_form_fields((string)$next['body'], 'name="body_markdown"') : []];
};
$holds = static fn(array $form, array $typed): bool => array_intersect_key($form, $typed) == $typed;
/** A section over HTTP, in the parts that have them. */
$http = static fn(string $title, callable $run): mixed => in_array($part, ['', 'writing'], true) ? bts_section($title, $run) : null;

$http('A save over a newer version stops', static function () use ($ids, $row, $body, $revisions, $url, $form, $send, $holds): void {
    foreach (['stale' => 'post', 'stalePage' => 'Page'] as $name => $noun) {
        $id = $ids[$name];
        $prefix = $noun === 'Page' ? 'page' : 'stream';
        $typed = ['body_markdown' => 'The older editor.', $prefix . '_title' => 'Older', $prefix . '_description' => 'Typed here.', $prefix . '_date' => '2026-01-05', $prefix . '_robots' => 'noindex,follow'];
        $older = $form($url($id));
        $send($url($id), ['body_markdown' => 'The newer editor.'] + $form($url($id)));
        $kept = $revisions($id);
        $refused = $send($url($id), $typed + $older);
        bts_check($body($id) === 'The newer editor.' && $revisions($id) === $kept, $noun . ': nothing is written, and no revision is kept');
        bts_check($holds($refused['form'], $typed) && str_contains($refused['html'], 'This ' . $noun . ' changed elsewhere since you opened the editor.') && str_contains($refused['html'], 'preview.php?id=' . $id), $noun . ': the editor comes back with what was typed, says why, and links the stored version');
        $saved = $send($refused['to'], $refused['form']);
        bts_check($body($id) === 'The older editor.' && (string)$row($id)['title'] === 'Older' && (string)$row($id)['date_published'] === '2026-01-05' && !str_contains($saved['to'], 'typed='), $noun . ': a second save goes over it');
        bts_check(in_array('The newer editor.', $revisions($id), true), $noun . ': and the other version is in Revisions');
        $before = $form($url($id));
        unset($before['content_hash']);
        $send($url($id), ['body_markdown' => 'Again.'] + $form($url($id)));
        $send($url($id), ['body_markdown' => 'Opened before an upgrade.'] + $before);
        bts_check($body($id) === 'Opened before an upgrade.', $noun . ': a form that sends no hash saves as before');
    }
});

$http('The same form sent twice', static function () use ($site, &$owner, $ids, $row, $body, $url, $form, $send): void {
    foreach (['twopost' => 'post', 'twoPage' => 'Page'] as $name => $noun) {
        $id = $ids[$name];
        $open = $form($url($id));
        $send($url($id), ['body_markdown' => 'Pressed once.'] + $open);
        $again = $send($url($id), ['body_markdown' => 'Pressed twice.'] + $open);
        bts_check($body($id) === 'Pressed twice.' && !str_contains($again['html'], 'data-editor-changed'), $noun . ': a second press is no change from elsewhere');
        $send($url($id), ['body_markdown' => 'Pressed once more.', 'stream_submit_action' => 'publish'] + $open);
        bts_check($body($id) === 'Pressed once more.' && (string)$row($id)['status'] === 'published', $noun . ': another button of the same form does what it says');
        $send($noun === 'Page' ? '/admin/page-unpublish.php' : '/admin/unpublish.php', ['csrf_token' => $open['csrf_token'], 'post_id' => (string)$id]);
        $open = $form($url($id));
        $send($url($id), ['body_markdown' => 'Pressed once.'] + $open);
        $send($url($id), ['body_markdown' => 'From elsewhere.'] + $form($url($id)));
        $again = $send($url($id), ['body_markdown' => 'Pressed a third time.'] + $open);
        bts_check($body($id) === 'From elsewhere.' && str_contains($again['html'], 'data-editor-changed'), $noun . ': one after another editor\'s save is stopped');
    }
    $id = $ids['code'];
    $open = $form($url($id));
    $send($url($id), ['stream_submit_action' => 'publish'] + $open);
    $again = $send($url($id), ['stream_submit_action' => 'publish'] + $open);
    bts_check((string)$row($id)['status'] === 'published' && !str_contains($again['html'], 'data-editor-changed'), 'Post Now pressed twice publishes, and says no more');
    $again = $send($url($id), ['body_markdown' => 'A private thought.'] + $open);
    bts_check($body($id) === 'Some text.' && str_contains($again['html'], 'was published since you opened the editor'), 'Save Draft from that form does not change the post that is out');
    $send('/admin/unpublish.php', ['csrf_token' => $open['csrf_token'], 'post_id' => (string)$id]);
    bts_expect((string)$row($id)['status'] === 'draft', 'The post is a draft again');
});

$http('A scheduled post goes out while its editor is open', static function () use ($site, $ids, $row, $body, $url, $form, $send): void {
    $id = $ids['out'];
    $open = $form($url($id));
    bts_run($site, '$pdo->exec("UPDATE `{$prefix}posts` SET scheduled_at = UTC_TIMESTAMP() - INTERVAL 1 MINUTE WHERE id = ' . $id . '"); require_once __DIR__ . "/_bonumark_stream/app/renderer.php"; require_once __DIR__ . "/_bonumark_stream/app/scheduler.php"; bms_run_due_scheduled_posts();');
    bts_expect((string)$row($id)['status'] === 'published', 'The post is out');
    $refused = $send($url($id), ['body_markdown' => 'With one more line.'] + $open);
    bts_check($body($id) === 'Some text.' && str_contains($refused['html'], 'This post was published since you opened the editor, as it was scheduled.') && ($refused['form']['body_markdown'] ?? '') === 'With one more line.', 'Save says that it went out, and has what was typed');
    $send($refused['to'], $refused['form']);
    bts_check((string)$row($id)['status'] === 'published' && $body($id) === 'With one more line.', 'A second save updates the published post');
});

$http('The held row is checked', static function () use ($site, $ids): void {
    $seen = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/editor.php';
        $page = bms_find_database_content_by_id((int)$arguments[0], ['drafts', 'published', 'scheduled']);
        $_POST = ['content_hash' => bms_editor_content_hash($page)];
        $pdo->prepare("UPDATE `{$prefix}posts` SET content_body = 'Changed at the same moment.' WHERE id = ?")->execute([$page['post_id']]);
        $ran = false;
        try {
            bms_editor_save_held_post($page, 'draft', static function () use (&$ran): void { $ran = true; }, 'bms_editor_form_is_current');
            $error = '';
        } catch (Throwable $e) {
            $error = get_class($e);
        }
        bts_out([$ran, $error]);
        PHP, [$ids['other']]);
    bts_check_same($seen, [false, 'BmsStreamPostChanged'], 'A post changed between the read and the write is not written over:');
});

$http('A refused save keeps what was typed', static function () use ($site, &$owner, $ids, $row, $body, $url, $form, $send, $holds): void {
    $id = $ids['refused'];
    $typed = ['body_markdown' => "Rewritten.\n\n- a list", 'stream_title' => 'A new title', 'stream_slug' => 'writing-paste', 'stream_date' => '2026-01-05', 'stream_description' => 'Typed.', 'stream_seo_title' => 'Typed too', 'stream_robots' => 'noindex,follow', 'media_gallery[]' => '/media/a.jpg', 'featured_media' => '/media/a.jpg'];
    $sent = $typed + $form($url($id));
    unset($sent['media_gallery[]']);
    $refused = $send($url($id), $sent + ['media_gallery' => ['/media/a.jpg', '/media/b.jpg']]);
    bts_check($holds($refused['form'], array_diff_key($typed, ['media_gallery[]' => 1])) && str_contains($refused['html'], 'Another draft already uses this slug.') && $body($id) === 'Some text.', 'A taken Slug: every field comes back, and nothing is written');
    bts_check(substr_count($refused['html'], 'name="media_gallery[]"') === 2 && str_contains($refused['html'], 'data-original-slug="writing-refused"'), 'The gallery comes back too, and the address stays the stored one');
    $again = bts_request($site, $refused['to'], $owner)['body'];
    bts_check(str_contains($again, 'Rewritten.') && str_contains($again, 'data-editor-unsaved') && $body($id) === 'Some text.', 'A reload shows it again and sends nothing');
    $saved = $send($refused['to'], ['stream_slug' => 'writing-free', 'media_gallery' => ['/media/a.jpg', '/media/b.jpg']] + $refused['form']);
    bts_check($body($id) === "Rewritten.\n\n- a list" && (string)$row($id)['slug'] === 'writing-free' && !str_contains(bts_request($site, $refused['to'], $owner)['body'], 'data-editor-unsaved'), 'With another Slug it is saved, and the refused form is forgotten');
    bts_check(!str_contains(bts_request($site, str_replace('id=' . $id, 'id=' . $ids['other'], $refused['to']), $owner)['body'], 'data-editor-unsaved'), 'Another post\'s editor never shows it');

    $id = $ids['refusedPage'];
    $typed = ['page_title' => '', 'page_slug' => 'typed-slug', 'page_description' => 'Typed.', 'page_seo_title' => 'Typed too', 'page_date' => '2026-01-05', 'page_robots' => 'noindex,follow', 'body_markdown' => 'Rewritten.'];
    $refused = $send($url($id), $typed + $form($url($id)));
    bts_check($holds($refused['form'], $typed) && str_contains($refused['html'], 'Page title is required.'), 'A Page without a title comes back with every field');
    $made = $row($id);
    bts_check(($refused['form']['page_as_made[slug]'] ?? '') === (string)$made['slug'], 'and still says which Slug the site had made');
    $new = $send('/admin/page-new.php', $typed + $form('/admin/page-new.php'));
    bts_check($holds($new['form'], $typed) && str_starts_with($new['to'], '/admin/page-new.php?typed='), 'So does New Page');
    $new = $send('/admin/page-new.php', ['page_title' => 'Taken', 'page_slug' => 'writing-stalepage', 'body_markdown' => ''] + $new['form']);
    bts_check($holds($new['form'], ['page_title' => 'Taken', 'page_slug' => 'writing-stalepage', 'page_description' => 'Typed.']) && str_contains($new['html'], 'Page body cannot be empty.'), 'And without a text');
});

$http('A save of a post that went to Trash meanwhile', static function () use ($site, &$owner, $ids, $row, $body, $url, $form, $send, $holds): void {
    foreach (['trashed' => 'post', 'trashedPage' => 'Page'] as $name => $noun) {
        $id = $ids[$name];
        $isPage = $noun === 'Page';
        $address = $url($id);
        $title = $isPage ? 'page_title' : 'stream_title';
        $typed = ['body_markdown' => 'Typed while it went to Trash.', $title => 'Typed title'];
        $open = $form($address);
        $plain = $form($address);
        bts_request($site, $isPage ? '/admin/page-delete.php' : '/admin/delete.php', $owner, ['csrf_token' => $open['csrf_token'], 'post_id' => (string)$id, 'type' => $isPage ? 'draft' : 'published']);
        $trash = bts_row($site, 'trash', 'post_id = ?', [$id]);
        bts_expect($trash !== [], $noun . ': it is in Trash');
        $answer = $send($address, $typed + $open);
        bts_check(str_contains($answer['html'], 'This ' . $noun . ' is in Trash') && str_contains($answer['html'], 'nothing was saved. What you typed is kept') && preg_match('#<a[^>]*href="[^"]*/admin/' . ($isPage ? 'pages' : 'content') . '\.php\?status=trash"[^>]*>\s*Open Trash#', $answer['html']) === 1, $noun . ': the save says that it is in Trash, and leads there');
        bts_check(!str_contains(json_encode(bts_row($site, 'trash', 'post_id = ?', [$id])), 'Typed while') && !str_contains($answer['html'], 'could not be found'), $noun . ': and nothing is written');
        $visit = bts_request($site, $address, $owner);
        bts_check($visit['status'] === 404 && str_contains($visit['body'], 'Restore it from Trash to edit it.'), $noun . ': its editor says so too, when nothing was typed');
        bts_request($site, $isPage ? '/admin/page-restore.php' : '/admin/restore.php', $owner, ['csrf_token' => $open['csrf_token'], 'trash_id' => (string)$trash['id']]);
        // A script that reads the editor for its token takes nothing.
        bts_request($site, $address, $owner, null, ['headers' => ['X-Requested-With: XMLHttpRequest']]);
        $first = bts_request($site, $address, $owner);
        $back = (string)parse_url((string)$first['location'], PHP_URL_PATH) . '?' . (string)parse_url((string)$first['location'], PHP_URL_QUERY);
        $html = $first['status'] === 302 ? bts_request($site, $back, $owner)['body'] : '';
        $again = $html !== '' ? bts_form_fields($html, 'name="body_markdown"') : [];
        bts_check($holds($again, $typed) && str_contains($html, 'This is what you typed before it went to Trash. It is not saved yet.') && str_contains($html, 'data-editor-unsaved'), $noun . ': restored, its editor opens with what was typed');
        bts_check(($form($address)['body_markdown'] ?? '') === ($plain['body_markdown'] ?? null), $noun . ': opened once more, it has the stored version');
        $send($back, $again);
        bts_check($body($id) === 'Typed while it went to Trash.' && (string)$row($id)['title'] === 'Typed title', $noun . ': and what was typed can be saved');
    }
});

$http('New Page sent twice', static function () use ($site, &$owner, $form, $send): void {
    $pages = static fn(string $title): array => array_map('strval', array_column(bts_pdo()->query('SELECT slug FROM `' . bts_site($site)['prefix'] . "posts` WHERE post_type = 'page' AND title = " . bts_pdo()->quote($title) . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'slug'));
    $filled = ['page_title' => 'Same form', 'body_markdown' => 'The text.', 'page_submit_action' => 'draft'] + $form('/admin/page-new.php');
    $first = $send('/admin/page-new.php', $filled);
    $second = $send('/admin/page-new.php', $filled);
    $third = $send('/admin/page-new.php', ['page_submit_action' => 'publish'] + $filled);
    bts_check_same($pages('Same form'), ['same-form'], 'The same form sent again makes no second Page:');
    bts_check($first['to'] === $second['to'] && $second['to'] === $third['to'] && str_contains($second['html'], 'This Page was saved already. Here it is.'), 'It leads to the Page the first one made, and says so');
    $send('/admin/page-new.php', ['body_markdown' => 'Another text.'] + $filled);
    $send('/admin/page-new.php', ['page_title' => 'Same form', 'body_markdown' => 'The text.', 'page_submit_action' => 'draft'] + $form('/admin/page-new.php'));
    bts_check_same($pages('Same form'), ['same-form', 'same-form-2', 'same-form-3'], 'Another text, or New Page opened again, makes another:');
});

$http('An autosave says which version it was opened on', static function () use ($site, &$owner, $ids, $body, $url, $form, $send): void {
    foreach (['autosaved' => 'post', 'autosavedPage' => 'Page'] as $name => $noun) {
        $id = $ids[$name];
        $autosave = static function (array $form, string $text, array $without = []) use ($site, &$owner, $id): array {
            $sent = ['csrf_token' => $form['csrf_token'], 'action' => 'save', 'key' => $form['autosave_key'], 'post_id' => (string)$id, 'markdown' => $text, 'content_hash' => $form['content_hash'], 'editor_key' => $form['editor_key'], 'type' => $form['type'], 'editor_behind' => $form['editor_behind'] ?? '', 'autosave_editor' => $form['autosave_editor'] ?? ''];
            return (array)json_decode(bts_request($site, '/admin/autosave.php', $owner, array_diff_key($sent, array_flip($without)))['body'], true);
        };
        // It wrote nothing, and the time the browser keeps its text with is the server's.
        $changed = static fn(array $answer): bool => array_diff_key($answer, ['now' => 1]) === ['ok' => false, 'changed' => true] && abs((int)strtotime((string)($answer['now'] ?? '')) - time()) < 60;
        $kept = static fn(array $form): string => (string)(json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($form['autosave_key']), $owner)['body'], true)['autosave']['markdown'] ?? '');
        $older = $form($url($id));
        bts_check($autosave($older, 'Typed in the older one.')['ok'] === true && $kept($older) === 'Typed in the older one.', $noun . ': an autosave on the stored version is kept');
        $send($url($id), ['body_markdown' => 'Saved in the newer one.'] + $form($url($id)));
        $newer = $form($url($id));
        $answer = $autosave($older, 'More in the older one.');
        bts_check(($answer['ok'] ?? null) === true && ($answer['older'] ?? null) === true && $kept($newer) === 'More in the older one.', $noun . ': one of an editor opened before the last save is kept while no other editor has one here, and the answer says that the ' . $noun . ' changed (' . bts_show($answer) . ')');
        $autosave($newer, 'Typed in the newer one.');
        $answer = $autosave($older, 'More in the older one.');
        bts_check($changed($answer) && $kept($newer) === 'Typed in the newer one.', $noun . ': it doesn\'t write over the newer one\'s, and is told so (' . bts_show($answer) . ')');
        bts_check(($autosave($older, 'From before an upgrade.', ['content_hash', 'editor_key', 'type'])['ok'] ?? null) === true && $kept($newer) === 'From before an upgrade.', $noun . ': an editor opened before an upgrade says no version, and is kept as before');
        // Its save is refused, and the form comes back to be saved over the
        // newer version. Until it is, it is still the older one.
        $autosave($newer, 'Still in the newer one.');
        $back = $send($url($id), ['body_markdown' => 'More in the older one.'] + $older);
        $answers = [$autosave($back['form'], 'More, half a minute later.')];
        // Refused once more, for another reason.
        $again = $send($back['to'], ($noun === 'Page' ? ['page_title' => ''] : ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => '']) + $back['form']);
        $answers[] = $autosave($again['form'], 'More, a minute later.');
        bts_check(array_map($changed, $answers) === [true, true] && str_contains($back['html'], 'data-editor-changed') && $body($id) === 'Saved in the newer one.' && $kept($newer) === 'Still in the newer one.', $noun . ': nor is one of its form that came back once its save was refused (' . bts_show($answers) . ')');
        // One kept before the last save is of no use any more, so the older
        // editor's takes its place.
        bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "autosaves` SET updated_at = '2020-01-01 00:00:00'");
        bts_check(($autosave($again['form'], 'More, later.')['ok'] ?? null) === true && $kept($newer) === 'More, later.' && ($autosave($again['form'], 'More, later still.')['ok'] ?? null) === true, $noun . ': it is kept where only one from before the last save is, and goes on there');
        $send($again['to'], ($noun === 'Page' ? ['page_title' => 'Saved over it'] : []) + $again['form']);
        bts_check($body($id) === 'More in the older one.' && ($autosave($form($url($id)), 'And on.')['ok'] ?? null) === true, $noun . ': saved over it, its editor is the newer one');
        // Discard names the copy it was shown, by its time and its editor.
        $one = $form($url($id));
        $autosave($one, 'The copy that was shown.');
        $key = $one['autosave_key'];
        $there = static fn(): array => (array)(json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($key), $owner)['body'], true)['autosave'] ?? []);
        $delete = static fn(array $named): array => (array)json_decode(bts_request($site, '/admin/autosave.php', $owner, ['csrf_token' => $one['csrf_token'], 'action' => 'delete', 'key' => $key] + $named)['body'], true);
        $shown = ['copy_time' => (string)$there()['updated_at'], 'copy_editor' => $one['autosave_editor']];
        bts_check(($delete(['copy_time' => '2020-01-01 00:00:00'] + $shown)['autosave']['markdown'] ?? '') === 'The copy that was shown.' && ($delete(['copy_editor' => 'abcdef0123456789'] + $shown)['autosave']['markdown'] ?? '') === 'The copy that was shown.' && $there() !== [], $noun . ': one of another time or another editor is not deleted, and the answer has the one that is there');
        $answer = $delete($shown);
        bts_check(($answer['ok'] ?? null) === true && array_key_exists('autosave', $answer) && $answer['autosave'] === null && $there() === [], $noun . ': the one that was shown is');
        $autosave($form($url($id)), 'Of another editor.');
        bts_check($delete([]) === ['ok' => true] && $there() === [], $noun . ': an editor opened before an upgrade says neither, and what is there goes, as before');
        // The answer to its own save never came: it is no older for that.
        $open = $form($url($id));
        $send($url($id), ['body_markdown' => 'Saved, and the answer was lost.'] + $open);
        bts_check(($autosave($open, 'Typed after that.')['ok'] ?? null) === true, $noun . ': after its own save an editor is no older');
    }
});

// Work 95: an autosave names the copy its editor was shown last, by its time
// and its editor, or none. One that another editor has kept since stays, and
// is the answer. A save names it too, and leaves such a copy to be offered.
$http('A text of another editor stays until it was shown', static function () use ($site, &$owner, $ids, $url, $form, $send): void {
    $table = '`' . bts_site($site)['prefix'] . 'autosaves`';
    foreach (['devices' => 'post', 'devicesPage' => 'Page', '' => 'New Page'] as $name => $noun) {
        $address = $name === '' ? '/admin/page-new.php' : $url($ids[$name]);
        [$desk, $phone] = [$form($address), $form($address)];
        // New Page keeps its key in its script; it is made from the address.
        $key = $desk['autosave_key'] ?? 'bonumark-autosave:' . parse_url(bts_site($site)['base'] . $address, PHP_URL_PATH) . ':new-stream-post';
        $fields = static fn(array $form, string $text, array $shown): array => ['csrf_token' => $form['csrf_token'], 'action' => 'save', 'key' => $key, 'post_id' => (string)($ids[$name] ?? ''), 'markdown' => $text, 'autosave_editor' => $form['autosave_editor'],
            'content_hash' => $form['content_hash'] ?? '', 'editor_key' => $form['editor_key'], 'type' => $form['type'] ?? '', 'copy_time' => $shown['updated_at'] ?? '', 'copy_editor' => $shown['fields']['autosave_editor'] ?? ''];
        $autosave = static fn(array $form, string $text, array $shown = []): array => (array)json_decode(bts_request($site, '/admin/autosave.php', $owner, $fields($form, $text, $shown))['body'], true);
        $there = static fn(): array => (array)(json_decode(bts_request($site, '/admin/autosave.php?key=' . rawurlencode($key), $owner)['body'], true)['autosave'] ?? []);
        $kept = static fn(array $answer): array => [$answer['ok'] ?? null, $answer['newer'] ?? false, $answer['autosave']['markdown'] ?? '', $there()['markdown'] ?? ''];
        $autosave($desk, 'From the desk.');
        bts_check_same($kept($autosave($phone, 'From the phone.')), [false, true, 'From the desk.', 'From the desk.'], $noun . ': another editor\'s autosave doesn\'t take the place of a text it wasn\'t shown, and is answered with that:');
        $shown = $there();
        bts_check_same([$kept($autosave($phone, 'From the phone.', $shown)), $kept($autosave($desk, 'More from the desk.'))], [[true, false, '', 'From the phone.'], [false, true, 'From the phone.', 'From the phone.']], $noun . ': once it was, it does, and then the first one\'s doesn\'t:');
        bts_check_same([$kept($autosave($desk, 'More from the desk.', $shown)), $kept($autosave($desk, 'From the phone.'))], [[false, true, 'From the phone.', 'From the phone.'], [true, false, '', 'From the phone.']], $noun . ': nor with the copy it was shown before that, and the same text is no other:');
        // The other editor's autosave ends while this one waits for its row.
        $shown = $there();
        $pdo = bts_pdo();
        $pdo->beginTransaction();
        $row = $pdo->query('SELECT id, fields_json FROM ' . $table . ' WHERE markdown = ' . $pdo->quote('From the phone.') . ' FOR UPDATE')->fetch(PDO::FETCH_ASSOC);
        $waiting = bts_send($site, '/admin/autosave.php', $owner, $fields($desk, 'At the same moment.', $shown));
        usleep(400000);
        $pdo->prepare('UPDATE ' . $table . ' SET markdown = ?, fields_json = ?, updated_at = NOW() WHERE id = ?')->execute(['A little earlier.', json_encode(['autosave_editor' => $phone['autosave_editor']] + (array)json_decode((string)$row['fields_json'], true)), $row['id']]);
        $pdo->commit();
        bts_check_same($kept((array)json_decode(bts_answer($waiting)['body'], true)), [false, true, 'A little earlier.', 'A little earlier.'], $noun . ': one that is kept at the same moment stays as well:');
        $pdo->exec('DELETE FROM ' . $table);
        $sockets = [];
        foreach (range(1, 4) as $number) {
            $sockets[] = bts_send($site, '/admin/autosave.php', $owner, $fields(['autosave_editor' => str_repeat((string)$number, 16)] + $desk, 'Text ' . $number, []));
        }
        $answers = array_map(static fn($socket): array => (array)json_decode(bts_answer($socket)['body'], true), $sockets);
        $first = array_keys(array_filter($answers, static fn(array $answer): bool => ($answer['ok'] ?? null) === true));
        bts_check(count($first) === 1 && count(array_filter($answers, static fn(array $answer): bool => ($answer['newer'] ?? null) === true)) === 3 && ($there()['markdown'] ?? '') === 'Text ' . ($first[0] + 1), $noun . ': of four editors that keep their first text at once, one does, and the others are told so (' . bts_show($answers) . ')');
        // A save that wasn't shown the copy leaves it, and says that it is of
        // an older version now. One that was shown it takes it along.
        $pdo->exec('DELETE FROM ' . $table);
        $save = static fn(string $text, array $shown): array => $send($address, ['body_markdown' => $text, $noun === 'post' ? 'stream_title' : 'page_title' => $text, 'autosave_key' => $key, 'autosave_shown_time' => $shown['updated_at'] ?? '', 'autosave_shown_editor' => $shown['fields']['autosave_editor'] ?? ''] + $form($address));
        $autosave($form($address), 'Of an editor nobody has seen.');
        $save('Saved beside ' . $noun, []);
        $left = $there();
        bts_check_same([$left['markdown'] ?? '', $left['fields']['older'] ?? false, $name === '' || str_replace(' ', 'T', (string)($left['updated_at'] ?? '')) . 'Z' >= $form($address)['autosave_saved_at']], ['Of an editor nobody has seen.', $name !== '', true], $noun . ': a save leaves the text of another editor that it wasn\'t shown, to be offered after it:');
        $save('Saved over ' . $noun, $left);
        bts_check_same($there(), [], $noun . ': and one that was shown it takes it along:');
    }
});

// Work 95: a page names the account that opened it. Sent once another one has
// signed in there, with that one's token, it does nothing as that one.
$http('A page of one account does nothing as another', static function () use ($site, &$owner, $ids, $row, $body, $url, $form): void {
    $home = static fn(array &$cookies, string $holds): array => bts_form_fields(bts_request($site, $holds === 'data-stream-quick-edit-hash' ? '/stream/writing-quick/' : '/', $cookies)['body'], $holds);
    $rows = static fn(string $table): int => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . $table . '`')->fetchColumn();
    // The composer of the owner keeps a text: one that a Slug stopped.
    $kept = static fn(): array => bts_pdo()->query('SELECT user_id, markdown FROM `' . bts_site($site)['prefix'] . 'autosaves` ORDER BY user_id, draft_key')->fetchAll(PDO::FETCH_NUM);
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'autosaves`');
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'Kept for the owner.', 'stream_slug' => 'stream', 'stream_submit_action' => 'publish'] + $home($owner, 'name="stream_body"'));
    $waits = bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"');
    bts_check($waits['stream_body'] === 'Kept for the owner.' && $rows('autosaves') === 1, 'The owner\'s composer keeps a text: ' . json_encode([$waits['stream_body'], $rows('autosaves')]));
    foreach (['second' => true, 'guest' => false] as $name => $canPost) {
        $other = bts_login($site, $name);
        $token = (string)(bts_form_fields(bts_request($site, '/account.php', $other)['body'], 'value="logout"')['csrf_token'] ?? '');
        $post = $form($url($ids['other']));
        $page = $form($url($ids['stalePage']));
        $key = $post['autosave_key'];
        $sends = [
            'the composer' => ['/admin/quick-post.php', ['stream_body' => 'Written by the owner.', 'stream_submit_action' => 'publish'] + $home($owner, 'name="stream_body"')],
            'its Discard' => ['/admin/quick-post.php', ['composer_discard' => $waits['composer_request_key']] + $home($owner, 'name="composer_discard"')],
            'Quick edit' => ['/admin/stream-quick-edit.php', ['body' => 'Written by the owner.'] + $home($owner, 'data-stream-quick-edit-hash')],
            'an autosave' => ['/admin/autosave.php', ['action' => 'save', 'key' => $key, 'post_id' => (string)$ids['other'], 'markdown' => 'Written by the owner.'] + $post],
            'the question before a save' => ['/admin/autosave.php', ['action' => 'check'] + $post],
            'a save of a post' => [$url($ids['other']), ['body_markdown' => 'Written by the owner.'] + $post],
            'a save of a Page' => [$url($ids['stalePage']), ['body_markdown' => 'Written by the owner.'] + $page],
            'New Page' => ['/admin/page-new.php', ['page_title' => 'Written by the owner', 'body_markdown' => 'Written by the owner.', 'page_submit_action' => 'draft'] + $form('/admin/page-new.php')],
            'the kept copy' => ['/admin/autosave.php?key=' . rawurlencode($key) . '&form_account=' . $post['form_account'], null],
            'the editor\'s token' => [$url($ids['other']) . '&form_account=' . $post['form_account'], null],
            'the composer\'s token' => ['/admin/stream-composer.php?renew=1&form_account=' . $post['form_account'], null],
        ];
        $was = [$rows('posts'), $kept(), $body($ids['other']), $body($ids['stalePage']), $body($ids['quick'])];
        $answers = [];
        foreach ($sends as $what => [$address, $fields]) {
            $answer = bts_request($site, $address, $other, $fields === null ? null : ['csrf_token' => $token] + $fields, ['headers' => ['Accept: application/json']]);
            $answers[$what] = [$answer['status'], (array)json_decode($answer['body'], true)];
        }
        $says = 'This browser is signed in as “' . $name . '” now. Another account opened this page, so nothing was posted or saved. What you typed is still here. To go on, sign in again in another tab as the account that wrote it.';
        bts_check_same([array_unique($answers, SORT_REGULAR), [$rows('posts'), $kept(), $body($ids['other']), $body($ids['stalePage']), $body($ids['quick'])]], [['the composer' => [403, ['ok' => false, 'signed_in_as' => $name, 'message' => $says]]], $was],
            'A page the owner left open does nothing once ' . $name . ', who can' . ($canPost ? '' : '\'t') . ' post, is signed in, and is told who is:');
        $plain = bts_request($site, $url($ids['other']), $other, ['csrf_token' => $token, 'body_markdown' => 'Written by the owner.'] + $post, ['headers' => ['Accept: text/html,application/xhtml+xml']]);
        bts_check($plain['status'] === 403 && str_starts_with($plain['body'], 'This browser is signed in as “' . $name . '” now.') && str_contains($plain['body'], 'What you typed is still there when you go back.'), 'So is a form sent without its script (HTTP ' . $plain['status'] . ')');
        if ($canPost) {
            $sent = bts_request($site, '/admin/quick-post.php', $other, ['csrf_token' => $token, 'stream_body' => 'From before an upgrade.', 'stream_submit_action' => 'publish'] + array_diff_key($home($other, 'name="stream_body"'), ['form_account' => 1]), ['headers' => ['Accept: application/json']]);
            bts_check((json_decode($sent['body'], true)['ok'] ?? null) === true, 'A page opened before an upgrade names no account, and posts as before');
            bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "posts` WHERE content_body LIKE '%From before an upgrade.%'");
        }
    }
    bts_check_same(bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"')['stream_body'] ?? null, 'Kept for the owner.', 'and the owner\'s composer keeps what it kept:');
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'autosaves`');
});

$http('Schedule needs a time', static function () use ($site, &$owner, $ids, $row, $url, $form, $send): void {
    $words = 'Choose a future scheduled publish time.';
    $refused = $send($url($ids['refused']), ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => '', 'body_markdown' => 'To go out.'] + $form($url($ids['refused'])));
    bts_check(str_contains($refused['html'], $words) && (string)$row($ids['refused'])['status'] === 'draft' && $refused['form']['body_markdown'] === 'To go out.', 'Schedule with no time is refused, and the text stays');
    $was = (string)$row($ids['time'])['scheduled_at'];
    $refused = $send($url($ids['time']), ['stream_scheduled_at' => ''] + $form($url($ids['time'])));
    bts_check(str_contains($refused['html'], $words) && (string)$row($ids['time'])['scheduled_at'] === $was, 'Reschedule with the time cleared is refused, and the post keeps its time');
    $home = bts_request($site, '/', $owner)['body'];
    $composer = bts_form_fields($home, 'name="stream_body"');
    $answer = bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'From the composer.', 'stream_submit_action' => 'schedule', 'stream_scheduled_at' => ''] + $composer, ['headers' => ['Accept: application/json']]);
    bts_check(str_contains((string)$answer['body'], $words) && bts_row($site, 'posts', "content_body LIKE '%From the composer.%'") === [], 'From the composer too: ' . substr((string)$answer['body'], 0, 120));
});

$http('An emptied post', static function () use ($site, &$owner, $ids, $row, $body, $url, $form, $send): void {
    $empty = 'Stream post cannot be empty.';
    $refused = $send($url($ids['emptied']), ['body_markdown' => ''] + $form($url($ids['emptied'])));
    bts_check(str_contains($refused['html'], $empty) && $body($ids['emptied']) === 'Some text.', 'A published post is not emptied');
    foreach (['publish' => [], 'schedule' => ['stream_scheduled_at' => date('Y-m-d\TH:i', time() + 9 * 86400)]] as $action => $more) {
        $refused = $send($url($ids['stale']), ['body_markdown' => " \n", 'stream_submit_action' => $action] + $more + $form($url($ids['stale'])));
        bts_check(str_contains($refused['html'], $empty) && (string)$row($ids['stale'])['status'] === 'draft', 'A draft emptied is not sent out: ' . $action);
    }
    $open = $form($url($ids['stale']));
    $send($url($ids['stale']), ['body_markdown' => ''] + $open);
    $again = $send($url($ids['stale']), ['body_markdown' => ''] + $open);
    bts_check(str_contains($body($ids['stale']), 'Start writing here.') && !str_contains($again['html'], 'data-editor-changed'), 'An emptied draft is saved as before, pressed twice too');
    // The line it was given to start from is no text.
    $draft = $ids['stale'];
    $token = static fn(): string => bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $answers = [
        'Post Now' => bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token(), 'post_id' => (string)$draft, 'type' => 'draft', 'return' => 'content']),
        'Publish selected drafts' => bts_request($site, '/admin/content.php?status=draft', $owner, ['csrf_token' => $token(), 'bulk_action' => 'publish', 'selected[]' => 'draft|' . $draft]),
        'Quick edit' => bts_request($site, '/admin/quick-edit.php?id=' . $draft, $owner, ['stream_status' => 'published'] + bts_form_fields(bts_request($site, '/admin/quick-edit.php?id=' . $draft, $owner)['body'], 'name="stream_title"')),
        'the editor' => $send($url($draft), ['stream_submit_action' => 'publish'] + $form($url($draft))),
    ];
    foreach (array_keys($answers) as $way) {
        bts_check((string)$row($draft)['status'] === 'draft', 'Nor is it sent out by ' . $way);
    }
    bts_check(str_contains(bts_request($site, '/admin/content.php', $owner)['body'], $empty) || str_contains((string)$answers['the editor']['html'], $empty), 'It is told why');
    // Scheduled by an earlier version, it stays scheduled when its time comes, and is named.
    bts_run($site, '$pdo->exec("UPDATE `{$prefix}posts` SET status = \'scheduled\', scheduled_at = \'2025-01-01 00:00:00\' WHERE id = ' . $draft . '"); require_once __DIR__ . "/_bonumark_stream/app/scheduler.php"; bms_run_due_scheduled_posts(); bts_out(1);');
    $skipped = bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/scheduler.php"; bts_out(array_column((array)bms_scheduled_posts_skipped(), "reason", "id"));');
    bts_check((string)$row($draft)['status'] === 'scheduled' && str_contains((string)($skipped[$draft] ?? ''), 'It holds no text and nothing else to show.'), 'Nor by the scheduled tasks, which say why (' . bts_show($skipped) . ')');
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET status = 'draft', scheduled_at = NULL WHERE id = " . $draft);
    $send($url($ids['card']), ['body_markdown' => ''] + $form($url($ids['card'])));
    bts_check($body($ids['card']) === '' && str_contains((string)$row($ids['card'])['content_front_matter'], 'https://example.com/b'), 'A published post with a link card can be without text, and stays so');
});

$http('When the text was last saved', static function () use ($site, &$owner, $ids, $row, $url, $form, $send): void {
    $id = $ids['copies'];
    $saved = static fn(): int => (int)strtotime((string)($form($url($id))['autosave_saved_at'] ?? ''));
    $made = strtotime((string)$row($id)['created_at'] . ' UTC');
    bts_check_same($saved(), $made, 'A post saved once was saved when it was made:');
    bts_run($site, '$pdo->exec("UPDATE `{$prefix}posts` SET updated_at = NOW(), is_pinned = 1, pinned_at = NOW() WHERE id = ' . $id . '");');
    bts_check_same($saved(), $made, 'A pin does not count:');
    $now = time();
    $send($url($id), ['body_markdown' => 'Saved again.'] + $form($url($id)));
    bts_check(abs($saved() - $now) < 60, 'A save of another text does, in UTC');
    $page = $form($url($ids['twoPage']))['autosave_saved_at'] ?? '';
    bts_check(preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string)$page) === 1, 'The Page editor says it too: ' . $page);
});

$http('The composer', static function () use ($site, &$owner): void {
    $post = static function (array $fields) use ($site, &$owner): array {
        $form = bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"');
        $answer = bts_request($site, '/admin/quick-post.php', $owner, $fields + $form, ['headers' => ['Accept: application/json']]);
        return [(int)$answer['status'], (array)json_decode((string)$answer['body'], true)];
    };
    $lines = implode("\r\n", array_map(static fn(int $i): string => sprintf('%02d', $i) . str_repeat('x', 97), range(0, 49)));
    [, $answer] = $post(['stream_body' => $lines, 'stream_description' => implode("\r\n", array_fill(0, 3, str_repeat('d', 99))), 'stream_submit_action' => 'draft']);
    bts_check(($answer['ok'] ?? false) === true, 'A text of 4,999 characters with 49 line breaks is taken, and a description of 299 with two (' . ($answer['message'] ?? '') . ')');
    [, $answer] = $post(['stream_body' => str_repeat('x', 5001), 'stream_submit_action' => 'draft']);
    bts_check(str_contains((string)($answer['message'] ?? ''), 'too long'), 'One of 5,001 characters is not');
    [$status, $answer] = $post(['stream_body' => 'Large.', 'padding' => str_repeat('x', 1200000)]);
    bts_check($status === 413 && ($answer['ok'] ?? null) === false && str_contains((string)($answer['message'] ?? ''), 'too large together. This site takes 1 MB in one post. Nothing was posted.'), 'A request larger than PHP takes is told so (' . $status . ': ' . ($answer['message'] ?? '') . ')');
});

// The address in bold or italics that a link card is made of, as the server
// and the composer find it.
$marked = [
    '**see https://127.0.0.1/1**' => 'https://127.0.0.1/1',
    'Then *https://127.0.0.1/2*, and more' => 'https://127.0.0.1/2',
    "First _this_.\n\n__see https://127.0.0.1/3.__" => 'https://127.0.0.1/3',
    '***see https://127.0.0.1/4*** now' => 'https://127.0.0.1/4',
    '_so **https://127.0.0.1/5**_' => 'https://127.0.0.1/5',
    "**\u{6771}\u{4EAC}https://127.0.0.1/6**\u{3067}\u{3059}" => 'https://127.0.0.1/6',
    '**(https://127.0.0.1/wiki/Bit_(horse)7)**' => 'https://127.0.0.1/wiki/Bit_(horse)7',
    // Those that are the address's own stay.
    '*so* https://127.0.0.1/web/8*' => 'https://127.0.0.1/web/8*',
    '*see https://127.0.0.1/9/* now*' => 'https://127.0.0.1/9/*',
    '2 * 3 and 5* https://127.0.0.1/10*' => 'https://127.0.0.1/10*',
    "**bold\n\nhttps://127.0.0.1/11**" => 'https://127.0.0.1/11**',
    '**see https://127.0.0.1/*/12/__init__ now**' => 'https://127.0.0.1/*/12/__init__',
    "_Reading https://127.0.0.1/13/Foo_\u{2013}_Bar today_" => "https://127.0.0.1/13/Foo_\u{2013}_Bar",
    "__see https://127.0.0.1/14/Foo_-_\u{65E5}\u{672C} now__" => "https://127.0.0.1/14/Foo_-_\u{65E5}\u{672C}",
    "_see https://127.0.0.1/15/Foo_\u{2013}_Bar_" => "https://127.0.0.1/15/Foo_\u{2013}_Bar",
    "**\u{8A73}\u{7D30}https://127.0.0.1/16**\u{3067}\u{3059}\u{3002}**\u{6B21}**" => 'https://127.0.0.1/16',
];
$http('The first address in a text', static function () use ($site, $marked): void {
    $expected = [
        'Read https://en.wikipedia.org/wiki/Bit_(horse) today' => 'https://en.wikipedia.org/wiki/Bit_(horse)',
        "See 'https://example.com/it's-here', ok" => "https://example.com/it's-here",
        '(https://example.com/a).' => 'https://example.com/a',
        '[text](https://example.com/a_(b) "Title")' => 'https://example.com/a_(b)',
        '[https://example.com/a](https://example.com/b)' => 'https://example.com/a',
        'https://example.com/a(b' => 'https://example.com/a',
        'https://example.com/?q=[1]&r={2}!' => 'https://example.com/?q=[1]&r={2}',
        'none' => '',
    ] + $marked;
    $seen = bts_run($site, 'require_once __DIR__ . "/_bonumark_stream/app/link-preview.php"; bts_out(array_map("bms_link_preview_first_url", $arguments[0]));', [array_keys($expected)]);
    bts_check_same($seen, array_values($expected), 'It is read whole, and nothing after it:');
});

bts_section('In Chrome', static function () use ($site, $ids, $marked, $part): void {
    $report = (string)getenv('BMS_EDITOR_WRITING_REPORT') ?: sys_get_temp_dir() . '/bms-editor-writing-' . bin2hex(random_bytes(4));
    @mkdir($report, 0700, true);
    $photos = [];
    foreach ([1, 2] as $number) {
        // Noise keeps each near 600 KB, so that two pass 1 MB.
        $image = imagecreatetruecolor(700, 500);
        mt_srand($number);
        for ($x = 0; $x < 700; $x++) {
            for ($y = 0; $y < 500; $y++) {
                imagesetpixel($image, $x, $y, mt_rand(0, 0xFFFFFF));
            }
        }
        $photos[] = $report . '/photo-' . $number . '.jpg';
        imagejpeg($image, $photos[$number - 1], 96);
    }
    bts_run($site, '$pdo->exec("DELETE FROM `{$prefix}throttle_hits`");');
    $arguments = json_encode(['password' => BTS_OWNER_PASSWORD, 'part' => $part, 'ids' => $ids, 'photos' => $photos, 'addresses' => $marked]);
    $status = bts_command(['node', __DIR__ . '/editor-writing-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], $report . '/browser.log', 600)['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    foreach ((array)($result['checks'] ?? []) as [$passed, $label, $seen]) {
        bts_check($passed, $label . ($passed ? '' : ' (' . $seen . ')'));
    }
    if (!bts_check($status === 0 && ($result['errors'] ?? null) === [] && count($result['checks'] ?? []) > 40, 'Every step ran, without a page error: ' . json_encode($result['errors'] ?? null))) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
});

bts_finish('Editor writing test');
