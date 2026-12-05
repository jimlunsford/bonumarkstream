<?php
/**
 * Text for titles, descriptions, and feeds from HTML (Work 59D, L46).
 *
 * bms_stream_clean_text_for_seo(), behind bms_plain_excerpt(), and the
 * Pages list's bms_pages_admin_preview_text() took ">" out of the text
 * before its tags, so strip_tags() read the rest of the text as one tag:
 * "Intro <ul><li>a</li></ul> tail" read "Intro". Both now take the tags out
 * first, with the blocks, list items, and table cells apart (Work 59C's
 * bms_html_block_spaces()), and keep the text.
 *
 * Work 59D, L54: they, and bms_seo_clean_title() behind every document title
 * and og:title, read "<" and a letter or digit as the start of a tag, so
 * "I <3 this" read "I" and "a<b then" lost its end; and tags in a code span
 * came out with the rest, so "Use `<div>` here" read "Use here". A "<" that
 * begins no tag now stays, a code span keeps its text, and a title or
 * description the save makes from the text is shown as it is, not cleaned of
 * tags again.
 *
 * In a disposable install, for Stream Posts saved by the composer, with a
 * list, with paragraphs, inline tags, and a table, with "<3", with "a<b"
 * and no ">", with a tag in a code span, and with a meta description of
 * their owner's that has a tag in it, or "<3":
 *
 * - the title, search title, and meta description the save generates;
 * - the public post's <title>, meta description, og:title, and
 *   og:description;
 * - the items of both feeds, /stream/feed.xml and /feed.xml: title and
 *   description;
 * - Admin → Content: the post's title and preview text;
 *
 * for a Stream Post with media whose text starts with HTML: no noindex
 * robots tag, and the sitemap lists it; and for Pages saved by Admin → New
 * Page, with a list, with "<3" in the text and the title, with a tag in a
 * code span, with a meta description that has a tag in it, and with no
 * stored description (as an imported Page can have):
 *
 * - the meta description the save stores;
 * - the public Page's meta description and og:description, and og:title;
 * - Admin → Pages: the Page's preview text.
 *
 * BMS_SEO_TEXT_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires BMS_DB_* with
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_SEO_TEXT_TEST_SOURCE') ?: dirname(__DIR__);

/** A value as the check's label shows it. */
function seo_text_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null';
}

/** Checks that $actual is $expected, and shows what it is. */
function seo_text_expect(mixed $actual, string $expected, string $what): void
{
    bts_check($actual === $expected, $what . ' reads ' . seo_text_show($expected) . ($actual === $expected ? '' : ' (got ' . seo_text_show($actual) . ')'));
}

/** The decoded content of the first tag in $html that $pattern finds, or null. */
function seo_text_match(string $html, string $pattern): ?string
{
    return preg_match($pattern, $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
}

/** The public page's title and description tags. */
function seo_text_head(string $html): array
{
    return [
        'title' => seo_text_match($html, '#<title>([^<]*)</title>#'),
        'description' => seo_text_match($html, '#<meta name="description" content="([^"]*)"#'),
        'og:title' => seo_text_match($html, '#<meta property="og:title" content="([^"]*)"#'),
        'og:description' => seo_text_match($html, '#<meta property="og:description" content="([^"]*)"#'),
        'robots' => seo_text_match($html, '#<meta name="robots" content="([^"]*)"#'),
    ];
}

/** The feed item whose link ends with $path: its title and description. */
function seo_text_feed_item(string $xml, string $path): ?array
{
    $feed = @simplexml_load_string($xml);
    if (!$feed instanceof SimpleXMLElement) {
        return null;
    }
    foreach ($feed->channel->item as $item) {
        if (str_ends_with((string)$item->link, $path)) {
            return ['title' => (string)$item->title, 'description' => (string)$item->description];
        }
    }
    return null;
}

/** The record of an Admin list that holds $marker: its title and preview text. */
function seo_text_record(string $html, string $marker): ?array
{
    foreach (preg_split('#<article class="content-record#', $html) ?: [] as $index => $record) {
        if ($index === 0 || !str_contains($record, $marker)) {
            continue;
        }
        $record = (string)preg_replace('#</article>.*#s', '', $record);
        return [
            'title' => seo_text_match($record, '#<h2>(?:<a [^>]*>)?([^<]*)#'),
            'preview' => seo_text_match($record, '#<p class="content-record-preview">([^<]*)</p>#'),
        ];
    }
    return null;
}

$site = bts_site_start(['source' => $source]);
$owner = bts_login($site);

$posts = [
    'seo-list' => ['Intro <ul><li>a</li></ul> tail', '', 'Intro a tail', 'a list'],
    'seo-blocks' => ['<p>Hello</p> world <strong>bold</strong> word <table><tr><td>Cell c</td><td>Cell d</td></tr></table> end', '', 'Hello world bold word Cell c Cell d end', 'paragraphs, inline tags, and a table'],
    'seo-described' => ['Plain body text', 'Desc <em>kept</em> after', 'Desc kept after', 'a meta description with a tag in it'],
    // L54.
    'seo-heart' => ['I <3 this', '', 'I <3 this', 'the text "I <3 this"'],
    'seo-less' => ['Check if a<b then stop', '', 'Check if a<b then stop', 'the text "a<b" with no ">" after it'],
    'seo-code' => ['Use `<div>` here', '', 'Use <div> here', 'a tag in a code span'],
    'seo-described-heart' => ['Body of a post with a description', 'We <3 tests', 'We <3 tests', 'a meta description with "<3" in it'],
];

bts_section('Stream Posts saved by the composer', static function () use ($site, &$owner, $posts): void {
    foreach ($posts as $slug => [$body, $description, $expected, $what]) {
        $composer = bts_request($site, '/admin/stream-composer.php', $owner);
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $response = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
            'stream_body' => $body, 'stream_description' => $description, 'stream_submit_action' => 'publish', 'stream_slug' => $slug, 'stream_scheduled_at' => '']);
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'stream']);
        if (!bts_check(in_array($response['status'], [200, 302, 303], true) && (string)($row['status'] ?? '') === 'published', 'The composer publishes the post with ' . $what)) {
            continue;
        }
        if ($description === '') {
            $frontMatter = json_decode((string)($row['content_front_matter'] ?? '{}'), true) ?: [];
            seo_text_expect((string)($row['title'] ?? ''), $expected, 'The title the save generates from ' . $what);
            seo_text_expect((string)($row['seo_title'] ?? $frontMatter['seo_title'] ?? ''), $expected, 'The search title the save generates from ' . $what);
            seo_text_expect((string)($row['description'] ?? ''), $expected, 'The meta description the save generates from ' . $what);
        }
    }
    // Read the composer's own message, so it does not linger for a later page.
    bts_request($site, '/', $owner);
});

bts_section('The public posts, the feeds, and Admin → Content', static function () use ($site, &$owner, $posts): void {
    $visitor = [];
    $feeds = [];
    foreach (['/stream/feed.xml', '/feed.xml'] as $path) {
        $response = bts_request($site, $path, $visitor);
        bts_check($response['status'] === 200, $path . ' answers');
        $feeds[$path] = (string)$response['body'];
    }
    $content = (string)bts_request($site, '/admin/content.php?status=published', $owner)['body'];
    foreach ($posts as $slug => [, $description, $expected, $what]) {
        $page = bts_request($site, '/stream/' . $slug . '/', $visitor);
        $head = seo_text_head((string)$page['body']);
        if ($description === '') {
            bts_check(str_contains((string)$head['title'], $expected), 'The post\'s <title> holds ' . seo_text_show($expected) . ' (' . $what . '; got ' . seo_text_show($head['title']) . ')');
            seo_text_expect($head['og:title'], $expected, 'The post\'s og:title, from ' . $what);
        }
        seo_text_expect($head['description'], $expected, 'The post\'s meta description, from ' . $what);
        seo_text_expect($head['og:description'], $expected, 'The post\'s og:description, from ' . $what);
        foreach ($feeds as $path => $xml) {
            $item = seo_text_feed_item($xml, '/stream/' . $slug . '/');
            if ($description === '') {
                seo_text_expect($item['title'] ?? null, $expected, 'The title of its item in ' . $path . ', from ' . $what);
            }
            seo_text_expect($item['description'] ?? null, $expected, 'The description of its item in ' . $path . ', from ' . $what);
        }
        $record = seo_text_record($content, 'file=' . $slug . '.md');
        if ($description === '') {
            seo_text_expect($record['title'] ?? null, $expected, 'Its title in Admin → Content, from ' . $what);
            seo_text_expect($record['preview'] ?? null, $expected, 'Its preview text in Admin → Content, from ' . $what);
        }
    }
});

bts_section('A Stream Post with media whose text starts with HTML', static function () use ($site): void {
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = '<p>Caption</p> of the photo';
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Photo', 'seo-media', 'published', 'stream', '', ?, ?, 'Stream', 'stream', 'content/published/seo-media.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
            ->execute([$owner, $body, json_encode(['featured_media' => 'media/2026/01/photo.jpg']), hash('sha256', $body)]);
        bts_out(true);
        PHP);
    $visitor = [];
    $head = seo_text_head((string)bts_request($site, '/stream/seo-media/', $visitor)['body']);
    seo_text_expect($head['description'], 'Caption of the photo', 'The meta description of a post with media and the text "<p>Caption</p> of the photo"');
    bts_check($head['robots'] === null, 'The post has text, so the index policy adds no noindex robots tag' . ($head['robots'] === null ? '' : ' (got ' . seo_text_show($head['robots']) . ')'));
    $sitemap = (string)bts_request($site, '/sitemap.xml', $visitor)['body'];
    bts_check(str_contains($sitemap, '/stream/seo-media/</loc>'), 'The sitemap lists the post');
});

bts_section('Pages saved by Admin → New Page, and Admin → Pages', static function () use ($site, &$owner): void {
    $pages = [
        'seo-page' => ['Page with a list', 'Intro <ul><li>a</li></ul> tail', '', 'Intro a tail', 'a list'],
        'seo-page-described' => ['Page with a description', 'Plain page body', 'Desc <em>kept</em> after', 'Desc kept after', 'a meta description with a tag in it'],
        'seo-page-blank' => ['Page with no description', '<p>Hello</p> world <strong>bold</strong> word <table><tr><td>Cell c</td><td>Cell d</td></tr></table> end', '', 'Hello world bold word Cell c Cell d end', 'no stored description and paragraphs, inline tags, and a table'],
        // L54.
        'seo-page-heart' => ['We <3 Pages', 'I <3 this', '', 'I <3 this', 'the title "We <3 Pages" and the text "I <3 this"'],
        'seo-page-code' => ['Page with code', 'Use `<div>` here', '', 'Use <div> here', 'a tag in a code span'],
    ];
    foreach ($pages as $slug => [$title, $body, $description, $expected, $what]) {
        $form = bts_request($site, '/admin/page-new.php', $owner);
        $response = bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token((string)$form['body']), 'page_title' => $title, 'page_slug' => $slug,
            'body_markdown' => $body, 'page_description' => $description, 'page_submit_action' => 'publish']);
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'page']);
        bts_check($response['status'] === 302 && (string)($row['status'] ?? '') === 'published', 'Admin → New Page publishes the Page with ' . $what);
        if ($description === '') {
            seo_text_expect((string)($row['description'] ?? ''), $expected, 'The meta description the save stores for a Page with ' . $what);
        }
    }
    // A Page with no stored description reads its body.
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET description = '' WHERE slug = 'seo-page-blank' AND post_type = 'page'")->execute();

    $visitor = [];
    $list = (string)bts_request($site, '/admin/pages.php', $owner)['body'];
    foreach ($pages as $slug => [$title, , , $expected, $what]) {
        $head = seo_text_head((string)bts_request($site, '/pages/' . $slug . '/', $visitor)['body']);
        seo_text_expect($head['description'], $expected, 'The Page\'s meta description, from ' . $what);
        seo_text_expect($head['og:description'], $expected, 'The Page\'s og:description, from ' . $what);
        seo_text_expect($head['og:title'], $title, 'The Page\'s og:title, from ' . $what);
        $record = seo_text_record($list, '/pages/' . $slug . '/</code>');
        seo_text_expect($record['preview'] ?? null, $expected, 'Its preview text in Admin → Pages, from ' . $what);
    }
});

bts_site_stop($site);
bts_finish('Text for titles, descriptions, and feeds from HTML test');
