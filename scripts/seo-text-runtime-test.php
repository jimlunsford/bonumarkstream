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
 * Work 65D: the same for a link or an image whose address holds
 * parentheses, and a link whose title does, which give the link's text
 * without the rest of the address or title; and a Stream Post and a Page
 * that hold what a save stored before, from such an address ("Use <div>
 * with x) here"), show it as they did, and showing them rewrites neither.
 *
 * Work 66D: a Stream Post holding control characters and U+FFFE, which
 * XML 1.0 does not allow: both feeds leave them out, read as XML, and keep
 * the rest of its text.
 *
 * Work 66H: a check-in, a Stream Post with no text and no media posted with
 * a place through the composer, is given its title, search title, meta
 * description and slug from its place as the post shows it, in each display
 * mode: the city for City only, the area for Approximate area, and the
 * place's name only for Place name and city; its page and feed items name
 * nothing else of the place. A check-in v0.8.7 named after its place keeps
 * what it stored: migration 0036 changes nothing in it.
 *
 * Work 66H: feed readers read an item's description as HTML, so each feed
 * gives the description escaped, and read as HTML it is the text the post's
 * meta description shows, with no element in it: for tags in code spans,
 * "a<b", a typed "&lt;b&gt;", and text in which a character XML does not
 * allow sits between "]]" and ">", which a feed leaves out before it wraps
 * the text, so the feed reads as XML with each item as it was written.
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

/** Plain text as a feed's description gives it: escaped, since feed readers read it as HTML. */
function seo_text_feed_html(string $text): string
{
    return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** $html read as an HTML document's body: the names of its elements, and its text. */
function seo_text_read_html(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<!DOCTYPE html><html><head><meta charset="utf-8"></head><body>' . $html . '</body></html>');
    libxml_clear_errors();
    $body = $document->getElementsByTagName('body')->item(0);
    $elements = [];
    if ($body !== null) {
        foreach ($body->getElementsByTagName('*') as $element) {
            $elements[] = $element->nodeName;
        }
    }
    return ['elements' => $elements, 'text' => $body !== null ? $body->textContent : ''];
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
    // Work 65D: an address or a title with parentheses is read to its end.
    'seo-paren-link' => ['Read [Foo](https://example.com/Foo_(bar)) today', '', 'Read Foo today', 'a link whose address holds parentheses'],
    'seo-paren-image' => ['See ![a photo](https://example.com/a_(1).jpg) here', '', 'See here', 'an image whose address holds parentheses'],
    'seo-paren-title' => ['Read [the notes](https://example.com/notes "Notes (draft)") now', '', 'Read the notes now', 'a link whose title holds parentheses'],
    // Work 93: an underscore inside a word is text, as the page shows it.
    'seo-underscores' => ['Set max_input_vars _to_ 5000, __not__ a__b', '', 'Set max_input_vars to 5000, not a__b', 'words with underscores in them'],
    'seo-described-underscores' => ['Body of another post', 'About _max_input_vars_ and `a_b`', 'About max_input_vars and a_b', 'a meta description with underscores in a word'],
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
            bts_check_same((string)($row['title'] ?? ''), $expected, 'The title the save generates from ' . $what);
            bts_check_same((string)($row['seo_title'] ?? $frontMatter['seo_title'] ?? ''), $expected, 'The search title the save generates from ' . $what);
            bts_check_same((string)($row['description'] ?? ''), $expected, 'The meta description the save generates from ' . $what);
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
            bts_check(str_contains((string)$head['title'], $expected), 'The post\'s <title> holds ' . bts_show($expected) . ' (' . $what . '; got ' . bts_show($head['title']) . ')');
            bts_check_same($head['og:title'], $expected, 'The post\'s og:title, from ' . $what);
        }
        bts_check_same($head['description'], $expected, 'The post\'s meta description, from ' . $what);
        bts_check_same($head['og:description'], $expected, 'The post\'s og:description, from ' . $what);
        foreach ($feeds as $path => $xml) {
            $item = seo_text_feed_item($xml, '/stream/' . $slug . '/');
            if ($description === '') {
                bts_check_same($item['title'] ?? null, $expected, 'The title of its item in ' . $path . ', from ' . $what);
            }
            bts_check_same($item['description'] ?? null, seo_text_feed_html($expected), 'The description of its item in ' . $path . ', escaped as HTML, from ' . $what);
        }
        // Admin → Content names a post by its id (Work 65F).
        $postId = (int)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'stream'])['id'] ?? 0);
        $record = seo_text_record($content, 'edit.php?id=' . $postId . '"');
        if ($description === '') {
            bts_check_same($record['title'] ?? null, $expected, 'Its title in Admin → Content, from ' . $what);
            bts_check_same($record['preview'] ?? null, $expected, 'Its preview text in Admin → Content, from ' . $what);
        }
    }
});

// Work 66D: a feed leaves out the characters XML 1.0 does not allow, such as
// a pasted control character, so feed readers still read the whole feed.
bts_section('A Stream Post with characters XML does not allow', static function () use ($site): void {
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "Bell \x07 and form feed \x0C and \u{FFFE} kept text";
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, 'seo-control', 'published', 'stream', ?, ?, '{}', 'Stream', 'stream', 'content/published/seo-control.md', NULL, '2026-01-06', NULL, ?, '2026-01-06 09:00:00', '2026-01-06 09:00:00', '2026-01-06 09:00:00')")
            ->execute([$owner, "Control \x01 title", "Escape \x1B description", $body, hash('sha256', $body)]);
        bts_out(true);
        PHP);
    $visitor = [];
    foreach (['/stream/feed.xml', '/feed.xml'] as $path) {
        $xml = (string)bts_request($site, $path, $visitor)['body'];
        $forbidden = preg_match_all('/[\x00-\x08\x0B\x0C\x0E-\x1F]|\x{FFFE}/u', $xml);
        $feed = @simplexml_load_string($xml);
        $encoded = '';
        if ($feed instanceof SimpleXMLElement) {
            foreach ($feed->channel->item as $item) {
                if (str_ends_with((string)$item->link, '/stream/seo-control/')) {
                    $encoded = (string)$item->children('http://purl.org/rss/1.0/modules/content/')->encoded;
                }
            }
        }
        bts_check($forbidden === 0 && $feed instanceof SimpleXMLElement, $path . ' holds no character XML 1.0 does not allow, and reads as XML (' . (int)$forbidden . ' found)');
        bts_check(str_contains($encoded, 'Bell  and form feed  and  kept text'), 'The post\'s item in ' . $path . ' keeps the rest of its text (' . bts_show($encoded) . ')');
    }
});

// Work 66H: feed readers read an item's description as HTML.
bts_section('Feed descriptions read as HTML', static function () use ($site): void {
    $posts = [
        'seo-feed-code' => ['Use the `<details>` element, never `<img src="x.png">`, then stop.', 'Use the <details> element, never <img src="x.png">, then stop.', 'tags in code spans'],
        'seo-feed-less' => ['Check if a<b then stop', 'Check if a<b then stop', 'the text "a<b"'],
        'seo-feed-entity' => ['A typed &lt;b&gt; entity', 'A typed <b> entity', 'a typed "&lt;b&gt;"'],
        'seo-feed-cdata' => ["Text `x]]\x01><probe-el>y</probe-el><![CDATA[` end", 'Text x]]><probe-el>y</probe-el><![CDATA[ end', 'a character XML does not allow between "]]" and ">"'],
    ];
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Feed text', ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2026-01-07', NULL, ?, '2026-01-07 09:00:00', '2026-01-07 09:00:00', '2026-01-07 09:00:00')");
        foreach ($arguments['posts'] as $slug => $body) {
            $insert->execute([$owner, $slug, $body, 'content/published/' . $slug . '.md', hash('sha256', $body)]);
        }
        bts_out(true);
        PHP, ['posts' => array_map(static fn(array $post): string => $post[0], $posts)]);
    $visitor = [];
    foreach (['/stream/feed.xml', '/feed.xml'] as $path) {
        $xml = (string)bts_request($site, $path, $visitor)['body'];
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $read = $document->loadXML($xml);
        libxml_clear_errors();
        bts_check($read && $document->getElementsByTagName('probe-el')->length === 0, $path . ' reads as XML, with no element made from a post\'s text');
        foreach ($posts as $slug => [, $expected, $what]) {
            $item = seo_text_feed_item($xml, '/stream/' . $slug . '/');
            $description = (string)($item['description'] ?? '');
            $html = seo_text_read_html($description);
            bts_check_same($description, seo_text_feed_html($expected), 'The description of its item in ' . $path . ', escaped as HTML, from ' . $what);
            bts_check($html['elements'] === [] && $html['text'] === $expected, 'Read as HTML, the description of its item in ' . $path . ' is its text, with no element, from ' . $what . ' (' . implode(', ', $html['elements']) . ')');
        }
        $children = [];
        foreach ($document->getElementsByTagName('item') as $item) {
            if (str_contains((string)$item->getElementsByTagName('link')->item(0)?->textContent, '/stream/seo-feed-cdata/')) {
                foreach ($item->childNodes as $child) {
                    if ($child instanceof DOMElement) {
                        $children[] = $child->nodeName;
                    }
                }
            }
        }
        bts_check($children === ['title', 'link', 'guid', 'pubDate', 'description', 'content:encoded'], 'The item of the post with ' . $posts['seo-feed-cdata'][2] . ' in ' . $path . ' holds what an item holds (' . implode(', ', $children) . ')');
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
    bts_check_same($head['description'], 'Caption of the photo', 'The meta description of a post with media and the text "<p>Caption</p> of the photo"');
    bts_check($head['robots'] === null, 'The post has text, so the index policy adds no noindex robots tag' . ($head['robots'] === null ? '' : ' (got ' . bts_show($head['robots']) . ')'));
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
        // Work 65D.
        'seo-page-parentheses' => ['Page with a link', 'Read [Foo](https://example.com/Foo_(bar)) today', '', 'Read Foo today', 'a link whose address holds parentheses'],
        // Work 93.
        'seo-page-underscores' => ['Page with max_input_vars', 'Set _max_input_vars_ to 5000', '', 'Set max_input_vars to 5000', 'a word with underscores in it'],
    ];
    foreach ($pages as $slug => [$title, $body, $description, $expected, $what]) {
        $form = bts_request($site, '/admin/page-new.php', $owner);
        $response = bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token((string)$form['body']), 'page_title' => $title, 'page_slug' => $slug,
            'body_markdown' => $body, 'page_description' => $description, 'page_submit_action' => 'publish']);
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'page']);
        bts_check($response['status'] === 302 && (string)($row['status'] ?? '') === 'published', 'Admin → New Page publishes the Page with ' . $what);
        if ($description === '') {
            bts_check_same((string)($row['description'] ?? ''), $expected, 'The meta description the save stores for a Page with ' . $what);
        }
    }
    // A Page with no stored description reads its body.
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET description = '' WHERE slug = 'seo-page-blank' AND post_type = 'page'")->execute();

    $visitor = [];
    $list = (string)bts_request($site, '/admin/pages.php', $owner)['body'];
    foreach ($pages as $slug => [$title, , , $expected, $what]) {
        $head = seo_text_head((string)bts_request($site, '/pages/' . $slug . '/', $visitor)['body']);
        bts_check_same($head['description'], $expected, 'The Page\'s meta description, from ' . $what);
        bts_check_same($head['og:description'], $expected, 'The Page\'s og:description, from ' . $what);
        bts_check_same($head['og:title'], $title, 'The Page\'s og:title, from ' . $what);
        $record = seo_text_record($list, '/pages/' . $slug . '/</code>');
        bts_check_same($record['preview'] ?? null, $expected, 'Its preview text in Admin → Pages, from ' . $what);
    }
});

bts_section('Titles and descriptions stored before, from an address with parentheses', static function () use ($site, &$owner): void {
    // Before Work 65D a save read a link's address to its first ")", so it
    // stored the rest of the address: "Use <div> with x) here". A post and a
    // Page saved then keep what they stored, and show it as it is, as they
    // did: as text the save made, not cleaned of tags again.
    $body = 'Use `<div>` with [x](https://example.com/a_(b)) here';
    $stored = 'Use <div> with x) here';
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
        'stream_body' => $body, 'stream_description' => '', 'stream_submit_action' => 'publish', 'stream_slug' => 'seo-stored-before', 'stream_scheduled_at' => '']);
    bts_request($site, '/', $owner);
    $form = bts_request($site, '/admin/page-new.php', $owner);
    bts_request($site, '/admin/page-new.php', $owner, ['csrf_token' => bts_token((string)$form['body']), 'page_title' => 'Page stored before', 'page_slug' => 'seo-page-stored-before',
        'body_markdown' => $body, 'page_description' => '', 'page_submit_action' => 'publish']);
    bts_run($site, <<<'PHP'
        $read = $pdo->prepare('SELECT id, content_front_matter FROM `' . $prefix . 'posts` WHERE slug = ? AND post_type = ?');
        $update = $pdo->prepare('UPDATE `' . $prefix . 'posts` SET title = ?, description = ?, content_front_matter = ? WHERE id = ?');
        foreach ([['seo-stored-before', 'stream'], ['seo-page-stored-before', 'page']] as [$slug, $type]) {
            $read->execute([$slug, $type]);
            $row = $read->fetch(PDO::FETCH_ASSOC);
            $front = json_decode((string)$row['content_front_matter'], true) ?: [];
            $front['description'] = $arguments['stored'];
            if ($type === 'stream') {
                $front['title'] = $front['seo_title'] = $arguments['stored'];
            }
            $update->execute([$type === 'stream' ? $arguments['stored'] : (string)$front['title'], $arguments['stored'], json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), (int)$row['id']]);
        }
        bts_out(true);
        PHP, ['stored' => $stored]);
    $before = [bts_row($site, 'posts', 'slug = ? AND post_type = ?', ['seo-stored-before', 'stream']), bts_row($site, 'posts', 'slug = ? AND post_type = ?', ['seo-page-stored-before', 'page'])];

    $visitor = [];
    $head = seo_text_head((string)bts_request($site, '/stream/seo-stored-before/', $visitor)['body']);
    bts_check_same($head['description'], $stored, 'The post\'s meta description is the one stored before');
    bts_check_same($head['og:description'], $stored, 'The post\'s og:description is the one stored before');
    bts_check_same($head['og:title'], $stored, 'The post\'s og:title is the search title stored before');
    bts_check(str_contains((string)$head['title'], $stored), 'The post\'s <title> holds the search title stored before (got ' . bts_show($head['title']) . ')');
    $item = seo_text_feed_item((string)bts_request($site, '/stream/feed.xml', $visitor)['body'], '/stream/seo-stored-before/');
    bts_check_same($item['description'] ?? null, seo_text_feed_html($stored), 'Its item in /stream/feed.xml has the description stored before, escaped as HTML');
    $head = seo_text_head((string)bts_request($site, '/pages/seo-page-stored-before/', $visitor)['body']);
    bts_check_same($head['description'], $stored, 'The Page\'s meta description is the one stored before');
    $record = seo_text_record((string)bts_request($site, '/admin/pages.php', $owner)['body'], '/pages/seo-page-stored-before/</code>');
    bts_check_same($record['preview'] ?? null, $stored, 'Its preview text in Admin → Pages is the description stored before');
    $after = [bts_row($site, 'posts', 'slug = ? AND post_type = ?', ['seo-stored-before', 'stream']), bts_row($site, 'posts', 'slug = ? AND post_type = ?', ['seo-page-stored-before', 'page'])];
    bts_check($after === $before, 'Showing them rewrites neither');
});

bts_section('A check-in is named after its place as the post shows it', static function () use ($site, &$owner): void {
    // Work 66H: a Stream Post with no text and no media, posted with a place
    // through the composer, is given its title, search title, meta
    // description and slug from "Checked in at" and the place as the post
    // shows it: the city for City only, the area for Approximate area, and
    // the place's name only for Place name and city. Before, it was the
    // place's name whatever the post showed.
    $editor = bts_request($site, '/admin/place-edit.php', $owner);
    $saved = bts_request($site, '/admin/places-save.php', $owner, ['csrf_token' => bts_token((string)$editor['body']), 'name' => 'Mercy Hospital Oncology', 'category' => 'other',
        'area_label' => 'Medical District', 'locality' => 'Springfield', 'region' => 'Illinois', 'country' => 'United States', 'latitude' => '39.7817', 'longitude' => '-89.6501', 'default_display_mode' => 'exact']);
    $placeId = (int)(json_decode((string)$saved['body'], true)['place']['id'] ?? 0);
    bts_expect($saved['status'] === 200 && $placeId > 0, 'Admin saves the place Mercy Hospital Oncology, in the Medical District of Springfield, Illinois (HTTP ' . $saved['status'] . ')');
    $hidden = static fn(string $text): bool => str_contains($text, 'Mercy') || str_contains($text, 'Oncology') || str_contains($text, 'mercy') || str_contains($text, 'oncology');
    // The title and the search title leave out the text's last period.
    $cases = [
        'city' => ['City only', 'checked-in-at-springfield', 'Springfield', ['Mercy Hospital Oncology', 'Medical District']],
        'area' => ['Approximate area', 'checked-in-at-medical-district', 'Medical District', ['Mercy Hospital Oncology']],
        'exact' => ['Place name and city', 'checked-in-at-mercy-hospital-oncology', 'Mercy Hospital Oncology', []],
    ];
    $visitor = [];
    foreach ($cases as $mode => [$label, $slug, $shown, $notShown]) {
        $title = 'Checked in at ' . $shown;
        $text = $title . '.';
        $composer = bts_request($site, '/admin/stream-composer.php', $owner);
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
        $response = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
            'stream_body' => '', 'stream_description' => '', 'stream_submit_action' => 'publish', 'stream_slug' => '', 'stream_scheduled_at' => '',
            'location_control_present' => '1', 'location_place_id' => (string)$placeId, 'location_display_mode' => $mode]);
        bts_request($site, '/', $owner);
        $row = bts_row($site, 'posts', 'id > ? AND post_type = ?', [$last, 'stream'], 'id DESC');
        $frontMatter = json_decode((string)($row['content_front_matter'] ?? '{}'), true) ?: [];
        if (!bts_check(in_array($response['status'], [200, 302, 303], true) && (string)($row['status'] ?? '') === 'published' && ($frontMatter['location_display_mode'] ?? '') === $mode,
            'The composer publishes a check-in with no text and no media, shown as ' . $label . ' (HTTP ' . $response['status'] . ')')) {
            continue;
        }
        $made = ['title' => (string)($row['title'] ?? ''), 'search title' => (string)($frontMatter['seo_title'] ?? ''), 'meta description' => (string)($row['description'] ?? ''), 'slug' => (string)($row['slug'] ?? '')];
        bts_check($made === ['title' => $title, 'search title' => $title, 'meta description' => $text, 'slug' => $slug],
            $label . ': the save makes the title and search title ' . bts_show($title) . ', the meta description ' . bts_show($text) . ', and the slug ' . $slug . ' (' . bts_show($made) . ')');

        $page = bts_request($site, '/stream/' . (string)($row['slug'] ?? '') . '/', $visitor);
        $head = seo_text_head((string)$page['body']);
        $body = (string)$page['body'];
        bts_check($page['status'] === 200 && str_contains((string)$head['title'], $title) && $head['og:title'] === $title && $head['description'] === $text && $head['og:description'] === $text
            && str_contains($body, $shown) && array_filter($notShown, static fn(string $part): bool => str_contains($body, $part)) === [],
            $label . ': the post\'s page shows ' . $shown . ' in its <title>, description and social tags and in its location, and nothing else of the place' . ($notShown !== [] ? ', not ' . implode(' or ', $notShown) : '') . ' (' . bts_show($head['title']) . ')');
        foreach (['/stream/feed.xml', '/feed.xml'] as $path) {
            $item = seo_text_feed_item((string)bts_request($site, $path, $visitor)['body'], '/stream/' . (string)($row['slug'] ?? '') . '/');
            bts_check(($item['title'] ?? null) === $title && ($item['description'] ?? null) === seo_text_feed_html($text) && ($mode === 'exact' || !$hidden(implode(' ', (array)$item))),
                $label . ': its item in ' . $path . ' is titled ' . bts_show($title) . ' and described ' . bts_show($text) . ' (' . bts_show($item) . ')');
        }
    }

    // Posts saved before keep their titles, descriptions and slugs: migration
    // 0036 reads a check-in's text from its place's name, as v0.8.7 made it,
    // and so finds nothing to make again.
    $kept = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/generated-text-migration.php';
        $front = $arguments['front'];
        [$text, $createdAt, $featured, $media] = bms_generated_text_stream_inputs($front, '');
        $front['seo_title'] = bms_generated_text_old_seo_title($text, $createdAt, $featured, $media, false);
        $row = ['post_type' => 'stream', 'content_body' => '', 'content_front_matter' => json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'title' => bms_generated_text_old_post_title($text, $createdAt, $featured, $media, 70), 'description' => bms_generated_text_old_description($text, $createdAt, $featured)];
        bts_out(['text' => $text, 'title' => $row['title'], 'changes' => bms_generated_text_changes($row)]);
        PHP, ['front' => ['stream_created_at' => '2026-11-02 09:00:00', 'location_place_id' => (string)$placeId, 'location_name' => 'Mercy Hospital Oncology', 'location_category' => 'other',
            'location_area' => 'Medical District', 'location_locality' => 'Springfield', 'location_region' => 'Illinois', 'location_country' => 'United States', 'location_display_mode' => 'city']]);
    bts_check(($kept['text'] ?? '') === 'Checked in at Mercy Hospital Oncology.' && str_contains((string)($kept['title'] ?? ''), 'Mercy Hospital Oncology') && ($kept['changes'] ?? null) === [],
        'A check-in shown as City only that v0.8.7 named after its place keeps its title, search title and description: migration 0036 changes nothing in it (' . bts_show($kept) . ')');
});

bts_section('Approximate area never shows the place\'s name', static function () use ($site, &$owner): void {
    // Work 68: a place shown as Approximate area that has no area and no
    // city shows its region, else its country, never its name; with none of
    // them, the post shows no place. A check-in's title, search title, meta
    // description and slug follow what the post shows. Before, such a place
    // showed its name.
    $made = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bms_set_setting('remote_posting_enabled', '1');
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        bts_out(['token' => (string)(bms_api_create_token('Reader', ['stream:read'], null, $owner)['plain_token'] ?? '')]);
        PHP);
    $api = ['headers' => ['Authorization: Bearer ' . (string)($made['token'] ?? ''), 'Accept: application/json']];
    $visitor = [];
    $cases = [
        'a region and a country' => [['name' => 'Hartley Family Clinic', 'region' => 'Indiana', 'country' => 'United States'], 'Indiana', 'United States', 'checked-in-at-indiana', ['Hartley', 'Clinic']],
        'only a country' => [['name' => 'Saint Brigid Recovery House', 'country' => 'Ireland'], 'Ireland', '', 'checked-in-at-ireland', ['Brigid', 'Recovery']],
        'only a name' => [['name' => 'Quiet Room Annex'], '', '', '', ['Quiet Room', 'Annex', 'quiet-room']],
    ];
    foreach ($cases as $case => [$fields, $primary, $secondary, $slug, $hidden]) {
        $editor = bts_request($site, '/admin/place-edit.php', $owner);
        $saved = bts_request($site, '/admin/places-save.php', $owner, array_merge(['csrf_token' => bts_token((string)$editor['body']), 'category' => 'other',
            'area_label' => '', 'locality' => '', 'region' => '', 'country' => '', 'latitude' => '39.7684', 'longitude' => '-86.1581', 'default_display_mode' => 'exact'], $fields));
        $placeId = (int)(json_decode((string)$saved['body'], true)['place']['id'] ?? 0);
        if (!bts_check($saved['status'] === 200 && $placeId > 0, 'Admin saves ' . $fields['name'] . ', a place with ' . $case . ' and no area or city (HTTP ' . $saved['status'] . ')')) {
            continue;
        }
        $composer = bts_request($site, '/admin/stream-composer.php', $owner);
        $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
        $last = (int)(bts_row($site, 'posts', '1 = 1', [], 'id DESC')['id'] ?? 0);
        $response = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key,
            'stream_body' => '', 'stream_description' => '', 'stream_submit_action' => 'publish', 'stream_slug' => '', 'stream_scheduled_at' => '',
            'location_control_present' => '1', 'location_place_id' => (string)$placeId, 'location_display_mode' => 'area']);
        $row = bts_row($site, 'posts', 'id > ? AND post_type = ?', [$last, 'stream'], 'id DESC');
        $frontMatter = json_decode((string)($row['content_front_matter'] ?? '{}'), true) ?: [];
        if (!bts_check(in_array($response['status'], [200, 302, 303], true) && (string)($row['status'] ?? '') === 'published' && ($frontMatter['location_display_mode'] ?? '') === 'area',
            'The composer publishes a check-in at ' . $fields['name'] . ', shown as Approximate area (HTTP ' . $response['status'] . ')')) {
            continue;
        }
        $names = static function (string $text) use ($hidden): array {
            return array_values(array_filter($hidden, static fn(string $part): bool => stripos($text, $part) !== false));
        };
        $text = [(string)($row['title'] ?? ''), (string)($frontMatter['seo_title'] ?? ''), (string)($row['description'] ?? ''), (string)($row['slug'] ?? '')];
        if ($primary !== '') {
            bts_check($text === ['Checked in at ' . $primary, 'Checked in at ' . $primary, 'Checked in at ' . $primary . '.', $slug],
                'A check-in at a place with ' . $case . ', shown as Approximate area, is titled, described and given its slug from ' . $primary . ' (' . bts_show($text) . ')');
        } else {
            bts_check($names(implode(' ', $text)) === [] && !str_contains(implode(' ', $text), 'Checked in at'),
                'A check-in at a place with ' . $case . ', shown as Approximate area, takes no place text for its title, description or slug (' . bts_show($text) . ')');
        }
        $location = $primary === '' ? null : '<strong>' . $primary . '</strong>' . ($secondary !== '' ? '<span>' . $secondary . '</span>' : '');
        $path = '/stream/' . (string)($row['slug'] ?? '') . '/';
        foreach (['its page' => $path, 'the Stream' => '/stream/'] as $where => $address) {
            $page = bts_request($site, $address, $visitor);
            $body = (string)$page['body'];
            // Other posts on the Stream show places: there, only the name is
            // looked for.
            $shown = $location !== null ? str_contains($body, $location) : ($where !== 'its page' || !str_contains($body, 'stream-card-location'));
            bts_check($page['status'] === 200 && $shown && $names($body) === [],
                'A place with ' . $case . ', shown as Approximate area: ' . $where . ' shows ' . ($location === null ? 'no place' : bts_show($primary . ($secondary !== '' ? ', ' . $secondary : ''))) . ' and never its name (HTTP ' . $page['status'] . ', name ' . bts_show($names($body)) . ')');
        }
        foreach (['/stream/feed.xml', '/feed.xml'] as $feedPath) {
            $xml = (string)bts_request($site, $feedPath, $visitor)['body'];
            $item = seo_text_feed_item($xml, $path);
            bts_check($item !== null && $names($xml) === [] && ($primary === '' || ($item['title'] ?? null) === 'Checked in at ' . $primary),
                'A place with ' . $case . ', shown as Approximate area: ' . $feedPath . ' never names it (' . bts_show($item) . ')');
        }
        $cookies = [];
        $read = bts_request($site, '/api/v1/stream/posts?id=' . (int)($row['id'] ?? 0), $cookies, null, $api);
        $post = (array)(json_decode((string)$read['body'], true)['post'] ?? []);
        $expected = $primary === '' ? null : ['mode' => 'area', 'primary' => $primary, 'secondary' => $secondary];
        bts_check($read['status'] === 200 && ($post['metadata']['location'] ?? null) === $expected && $names((string)$read['body']) === [],
            'A place with ' . $case . ', shown as Approximate area: the read API gives the location ' . bts_show($expected) . ' and never its name (HTTP ' . $read['status'] . ', ' . bts_show($post['metadata']['location'] ?? null) . ')');
    }

    // The previews follow: Local Places' place editor (assets/admin-places.js)
    // and the Stream Post editor's place picker (assets/local-places.js) show
    // a place as Approximate area, and as City only (Work 69), with the
    // labels the post shows.
    $places = [
        ['name' => 'Hartley Family Clinic', 'region' => 'Indiana', 'country' => 'United States'],
        ['name' => 'Saint Brigid Recovery House', 'country' => 'Ireland'],
        ['name' => 'Quiet Room Annex'],
        ['name' => 'Mercy Hospital Oncology', 'area_label' => 'Medical District', 'locality' => 'Springfield', 'region' => 'Illinois', 'country' => 'United States'],
        ['name' => 'Corner Cafe', 'locality' => 'New York', 'region' => 'New York', 'country' => 'United States'],
        ['name' => 'Harbor Light', 'locality' => 'Portland', 'country' => 'United States'],
        ['name' => 'Island Inn', 'region' => 'Ireland', 'country' => 'Ireland'],
    ];
    $places = array_map(static fn(array $place): array => array_merge(['area_label' => '', 'locality' => '', 'region' => '', 'country' => '', 'default_display_mode' => 'area'], $place), $places);
    $expected = [
        'area' => [['Indiana', 'United States'], ['Ireland', ''], ['', ''], ['Medical District', 'Springfield, Illinois'], ['New York', 'New York'], ['Portland', 'United States'], ['Ireland', '']],
        'city' => [['Indiana', 'United States'], ['Ireland', ''], ['', ''], ['Springfield', 'Illinois'], ['New York', 'New York'], ['Portland', 'United States'], ['Ireland', '']],
    ];
    foreach ($expected as $mode => $labels) {
        $expectedLabels = array_map(static fn(array $labels): array => ['mode' => $mode, 'primary' => $labels[0], 'secondary' => $labels[1]], $labels);
        seo_text_place_previews($site, $places, $mode, $expectedLabels);
    }
});

/**
 * Local Places' preview and the Stream Post editor's place picker show each
 * of $places in $mode with $expectedLabels, the labels the server gives it.
 */
function seo_text_place_previews(string $site, array $places, string $mode, array $expectedLabels): void
{
    $shown = ['area' => 'Approximate area', 'city' => 'City only'][$mode];
    $server = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        bts_out(array_map(static fn(array $place): array => bms_place_public_labels($place, $arguments['mode']), $arguments['places']));
        PHP, ['places' => $places, 'mode' => $mode]);
    $script = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const input = JSON.parse(fs.readFileSync(0, 'utf8'));
        const read = (file, name) => {
          const found = fs.readFileSync(file, 'utf8').match(new RegExp('\\n([ ]*)function ' + name + '\\(place(?:, mode)?\\) \\{\\n[\\s\\S]*?\\n\\1\\}\\n'));
          if (!found) { throw new Error(name + ' is missing from ' + file); }
          return found[0];
        };
        const labels = {};
        for (const [script, name] of [['admin-places.js', 'publicLabels'], ['local-places.js', 'labelsFor']]) {
          const context = {};
          vm.runInNewContext(read(input.assets + '/' + script, 'locationLine') + read(input.assets + '/' + script, name) + '\nthis.labels = ' + name + ';', context);
          labels[script] = input.places.map((place) => { const shown = context.labels(place, input.mode); return { mode: shown.mode, primary: shown.primary, secondary: shown.secondary }; });
        }
        process.stdout.write(JSON.stringify(labels));
        JS;
    $previews = null;
    try {
        $run = bts_capture(['node', '-e', $script], json_encode(['assets' => bts_site($site)['root'] . '/assets', 'places' => $places, 'mode' => $mode], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 120);
        $previews = $run['status'] === 0 ? json_decode($run['stdout'], true) : trim($run['stderr']);
    } catch (RuntimeException $e) {
        bts_skip('The place previews show a place as ' . $shown . ' as the post does', 'Node.js did not start: ' . $e->getMessage());
    }
    if ($previews !== null) {
        bts_check(is_array($previews) && $server === $expectedLabels && ($previews['admin-places.js'] ?? null) === $expectedLabels && ($previews['local-places.js'] ?? null) === $expectedLabels,
            'Local Places\' preview and the Stream Post editor\'s place picker show each place as ' . $shown . ' as the post does, never by its name (server ' . bts_show(array_map(static fn(array $labels): string => $labels['primary'] . ' / ' . $labels['secondary'], $server)) . ', previews ' . bts_show($previews) . ')');
    }
}

bts_site_stop($site);
bts_finish('Text for titles, descriptions, and feeds from HTML test');
