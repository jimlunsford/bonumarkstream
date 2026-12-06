<?php
/**
 * Plain text from HTML test (Work 59C, L45).
 *
 * Text taken from HTML must keep its blocks apart: paragraphs, headings,
 * list items, table cells, and lines end with a space, so
 * "<li>a</li><li>b</li>" reads "a b", never "ab". Inline tags, such as
 * <strong> and <a>, still join the text around them.
 *
 * In a disposable install:
 *
 * - the public Profile's description, og:description, and structured data,
 *   from a bio written as a list with a nested item and a table; and the
 *   description from About text, then from a headline, when the bio is
 *   empty;
 * - bms_plain_text() and bms_site_identity_plain_text(), which read the site
 *   name, tagline, and footer text, and bms_seo_clean_title(), which reads a
 *   title for <title> and og:title;
 * - text from another ActivityPub server: a reply's text, which Admin →
 *   ActivityPub shows; the HTML kept for it, where the divs, headings, table
 *   cells, definition terms, and rules that are taken out leave a space,
 *   while HTML with nothing taken out is kept as before; and the HTML made
 *   from it without the DOM extension;
 * - the title and description of a link preview;
 * - imports: a Generic JSON body, which keeps its blocks as Markdown blocks
 *   (Work 59F, L50), its quote as a quote (L62), and a WordPress description and body, with its
 *   headings, table cells, which keep their table (Work 59F, L51), list
 *   items, and link labels;
 * - Admin: the Dashboard's title for a scheduled Stream Post with no title,
 *   and the import preview's excerpts of a JSON file and of a Markdown file
 *   with HTML in it;
 * - the Account page's excerpts of the owner's comments: one written as
 *   HTML paragraphs, and one with "<3" in it (Work 59D, L55);
 * - "I <3 this" in full (Work 59F, L57): the site name as plain text (the
 *   web app manifest's name and short name); the tagline Admin saves, and
 *   the tagline as the public header, the home page's description and
 *   title, the feed, and the manifest show it; the Dashboard's title for a
 *   scheduled Stream Post with no title, where a code span keeps its text
 *   too; and the import preview's excerpt of a Markdown file;
 * - the editor, in Chrome (scripts/plain-text-blocks-browser-test.cjs): the
 *   word count of a Visual pane with a list, a nested item, and a table, and
 *   after Enter and Shift+Enter are typed there; and the Markdown that HTML
 *   pasted into an empty Visual pane becomes, and that Update Post saves: a
 *   definition list, a details element, a table in a list item, a line
 *   break in inline code, and a code block laid out as a list.
 *
 * BMS_PLAIN_TEXT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_* with
 * BMS_DB_DANGER_RESET=1, Node.js with playwright-core (NODE_PATH), and
 * Chrome (BMS_BROWSER_EXECUTABLE, or /usr/bin/google-chrome).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PLAIN_TEXT_TEST_SOURCE') ?: dirname(__DIR__);

/** A value as the check's label shows it. */
function plain_text_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null';
}

/** Checks that $actual is $expected, and shows what it is. */
function plain_text_expect(mixed $actual, string $expected, string $what): void
{
    bts_check($actual === $expected, $what . ' reads ' . plain_text_show($expected) . ($actual === $expected ? '' : ' (got ' . plain_text_show($actual) . ')'));
}

bts_section('Plain text from HTML', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $html = '<h2>Heading</h2><p>First paragraph</p><p>Line one<br>line two</p><ul><li>Item one</li><li>Item two<ul><li>Nested item</li></ul></li></ul>'
        . '<table><tr><th>Name</th><th>Value</th></tr><tr><td>Cell c</td><td>Cell d</td></tr></table><blockquote><p>Quoted</p></blockquote><div>Last</div>';
    $text = 'Heading First paragraph Line one line two Item one Item two Nested item Name Value Cell c Cell d Quoted Last';
    // A Generic JSON body keeps the same blocks as Markdown (Work 59F, L50),
    // and its quote as a quote (L62).
    $markdown = "## Heading\n\nFirst paragraph\n\nLine one\nline two\n\n- Item one\n- Item two\n  - Nested item\n\n| Name | Value |\n| --- | --- |\n| Cell c | Cell d |\n\n> Quoted\n\nLast";
    $inline = 'Bold <strong>word</strong>s, <em>em</em>phasis, and a <a href="https://example.com/">link</a>ed word';
    $inlineText = 'Bold words, emphasis, and a linked word';
    $remote = '<p><span class="h-card"><a href="https://social.example/@alice" class="u-url mention">@<span>alice</span></a></span> Hello there</p><p>Second paragraph<br />next line</p><ul><li>one</li><li>two</li></ul>';
    $remoteText = '@alice Hello there Second paragraph next line one two';
    $remoteHtml = '<p><a href="https://social.example/@alice" rel="nofollow noopener noreferrer">@alice</a> Hello there</p><p>Second paragraph<br>next line</p><ul><li>one</li><li>two</li></ul>';
    $remoteBlocks = '<div>First</div><div>Second</div><h2>Heading</h2><p>Para</p><table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table><dl><dt>Term</dt><dd>Def</dd></dl>Before<hr>after';

    $results = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        require_once __DIR__ . '/_bonumark_stream/app/activitypub-interactions.php';
        require_once __DIR__ . '/_bonumark_stream/app/link-preview.php';
        require_once __DIR__ . '/_bonumark_stream/app/importers.php';
        $results = [
            'plain' => bms_plain_text($arguments['html']),
            'plain inline' => bms_plain_text($arguments['inline']),
            'identity' => bms_site_identity_plain_text($arguments['html']),
            'about' => bms_profile_metadata_description(['bio' => '', 'display_name' => 'Owner'], ['about_markdown' => "About:\n\n1. First\n2. Second\n\n| A | B |\n|---|---|\n| c | d |", 'headline' => '']),
            'headline' => bms_profile_metadata_description(['bio' => '', 'display_name' => 'Owner'], ['about_markdown' => '', 'headline' => "Writer\n\n* Baker\n* Runner"]),
            'remote' => bms_activitypub_remote_plain_text($arguments['remote'], 1000),
            'remote sanitized' => bms_activitypub_sanitize_remote_html($arguments['remote'])['text'],
            'remote html' => bms_activitypub_sanitize_remote_html($arguments['remote'])['html'],
            'remote blocks html' => bms_activitypub_sanitize_remote_html($arguments['blocks'])['html'],
            'seo title' => bms_seo_clean_title('Morning<br>run &amp; <b>swim</b>'),
            'remote fallback' => bms_activitypub_sanitize_remote_html_fallback('<h2>Title</h2><h3>Subtitle</h3><table><tr><td>Cell c</td><td>Cell d</td></tr></table>', ''),
            'link preview' => bms_link_preview_trim_text($arguments['html'], 0),
        ];

        $json = sys_get_temp_dir() . '/bms-plain-text-' . bin2hex(random_bytes(4)) . '.json';
        file_put_contents($json, json_encode(['posts' => [['title' => 'JSON item', 'slug' => 'json-item', 'body' => $arguments['html'], 'status' => 'published']]]));
        $items = (new BMS_JsonImporter())->importPreview(['tmp_name' => $json, 'name' => 'items.json'])->items;
        unlink($json);
        $results['json body'] = isset($items[0]) ? $items[0]->body : null;

        $wxr = sys_get_temp_dir() . '/bms-plain-text-' . bin2hex(random_bytes(4)) . '.xml';
        file_put_contents($wxr, "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>\n<rss version=\"2.0\" xmlns:excerpt=\"http://wordpress.org/export/1.2/excerpt/\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:wp=\"http://wordpress.org/export/1.2/\">\n<channel>\n<title>Fixture blog</title>\n<wp:wxr_version>1.2</wp:wxr_version>\n"
            . "<item>\n<title>WordPress item</title>\n<pubDate>Mon, 05 Jan 2026 09:00:00 +0000</pubDate>\n<dc:creator><![CDATA[writer]]></dc:creator>\n"
            . "<content:encoded><![CDATA[<h2><span>Head</span><br>line</h2><p>Before the table.</p><table><tr><td>Cell c</td><td>Cell d</td></tr></table><ul><li><p>Para one</p><p>Para two</p></li></ul><p><a href=\"https://example.com/\"><span>Link</span><br>label</a></p>]]></content:encoded>\n"
            . "<excerpt:encoded><![CDATA[<p>Excerpt one</p><p>Excerpt two</p>]]></excerpt:encoded>\n"
            . "<wp:post_id>7</wp:post_id>\n<wp:post_date><![CDATA[2026-01-05 09:00:00]]></wp:post_date>\n<wp:post_date_gmt><![CDATA[2026-01-05 09:00:00]]></wp:post_date_gmt>\n"
            . "<wp:post_name><![CDATA[wordpress-item]]></wp:post_name>\n<wp:status><![CDATA[publish]]></wp:status>\n<wp:post_type><![CDATA[post]]></wp:post_type>\n<wp:post_password><![CDATA[]]></wp:post_password>\n</item>\n</channel>\n</rss>\n");
        $items = (new BMS_WordPressWxrImporter())->importPreview(['tmp_name' => $wxr, 'name' => 'wordpress.xml'])->items;
        unlink($wxr);
        $results['wordpress'] = isset($items[0]) ? ['description' => $items[0]->description, 'body' => $items[0]->body] : null;
        bts_out($results);
        PHP, ['html' => $html, 'inline' => $inline, 'remote' => $remote, 'blocks' => $remoteBlocks]);

    plain_text_expect($results['plain'] ?? null, $text, 'bms_plain_text() of headings, paragraphs, a line break, nested list items, table cells, a quote, and a div');
    plain_text_expect($results['plain inline'] ?? null, $inlineText, 'bms_plain_text() of text with <strong>, <em>, and <a> inside words');
    plain_text_expect($results['identity'] ?? null, $text, 'The site identity text (site name, tagline, footer)');
    plain_text_expect($results['about'] ?? null, 'About: First Second A B c d', 'The Profile description from About text with a numbered list and a table');
    plain_text_expect($results['headline'] ?? null, 'Writer Baker Runner', 'The Profile description from a headline with a list');
    plain_text_expect($results['remote'] ?? null, $remoteText, "A remote reply's text");
    plain_text_expect($results['remote sanitized'] ?? null, $remoteText, "The text stored with a remote reply's sanitized HTML");
    plain_text_expect($results['remote html'] ?? null, $remoteHtml, "A remote reply's sanitized HTML, with nothing taken out, as before");
    plain_text_expect($results['remote blocks html'] ?? null, 'First Second Heading<p>Para</p>A B 1 2 Term Def Before after', "A remote reply's sanitized HTML, from divs, a heading, a table, a definition list, and a rule");
    plain_text_expect($results['seo title'] ?? null, 'Morning run & swim', 'bms_seo_clean_title() of a title with a line break');
    plain_text_expect($results['remote fallback'] ?? null, '<p>Title Subtitle Cell c Cell d</p>', 'The HTML made from a remote reply without the DOM extension');
    plain_text_expect($results['link preview'] ?? null, $text, "A link preview's title or description");
    plain_text_expect($results['json body'] ?? null, $markdown, 'A Generic JSON import body');
    $wordpress = $results['wordpress'] ?? [];
    plain_text_expect($wordpress['description'] ?? null, 'Excerpt one Excerpt two', 'A WordPress import description, from its excerpt');
    $body = (string)($wordpress['body'] ?? '');
    // A WordPress table is a Markdown table (Work 59F, L51).
    foreach (['## Head line' => 'a heading with a line break', "| Cell c | Cell d |\n| --- | --- |" => 'table cells', '- Para one Para two' => 'a list item of two paragraphs', '[Link label](https://example.com/)' => 'a link label with a line break'] as $needle => $what) {
        bts_check(str_contains($body, $needle), 'A WordPress import body keeps ' . $what . ' apart: ' . plain_text_show($needle) . (str_contains($body, $needle) ? '' : ' (body ' . plain_text_show($body) . ')'));
    }

    // The public Profile's description, from a bio.
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "users` SET bio = ? WHERE username = 'owner'")
        ->execute(["Things I make:\n\n- Bread\n- Coffee\n  - Pour-over\n\n| Day | Bake |\n|---|---|\n| Mon | Rye |"]);
    $visitor = [];
    $profile = bts_request($site, '/profile/owner', $visitor);
    $description = 'Things I make: Bread Coffee Pour-over Day Bake Mon Rye';
    $found = preg_match('#<meta name="description" content="([^"]*)"#', (string)$profile['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    plain_text_expect($found, $description, 'The public Profile\'s meta description, from a bio with a list, a nested item, and a table');
    $og = preg_match('#<meta property="og:description" content="([^"]*)"#', (string)$profile['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    plain_text_expect($og, $description, 'The public Profile\'s og:description');
    bts_check(str_contains((string)$profile['body'], '"description":"' . $description . '"'), 'The public Profile\'s structured data has the same description');

    // Admin: a scheduled Stream Post with no title, on the Dashboard.
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = "\n<ul><li>First item</li><li>Second item</li></ul>\n";
        $when = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, '', 'untitled-scheduled', 'scheduled', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/scheduled/untitled-scheduled.md', NULL, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)")
            ->execute([$owner, $body, substr($when, 0, 10), $when, hash('sha256', $body)]);
        bts_out(true);
        PHP);
    $owner = bts_login($site);
    $dashboard = bts_request($site, '/admin/', $owner);
    $title = preg_match('#<h3>([^<]*Second item[^<]*)</h3>#', (string)$dashboard['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    plain_text_expect($title, 'First item Second item', 'The Dashboard\'s title for a scheduled Stream Post with no title and an HTML list for a body');

    // The Account page's excerpts of the owner's comments (Work 59D, L55).
    $comments = ['<p>Bread</p><p>Coffee</p>' => 'Bread Coffee', 'I <3 this' => 'I <3 this'];
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, body, status, created_at, updated_at, approved_at) VALUES ('commented-post', NULL, ?, ?, 'approved', ?, ?, ?)");
        foreach (array_values($arguments['comments']) as $index => $body) {
            $when = '2026-01-0' . ($index + 1) . ' 09:00:00';
            $insert->execute([$owner, $body, $when, $when, $when]);
        }
        bts_out(true);
        PHP, ['comments' => array_keys($comments)]);
    $account = (string)bts_request($site, '/account.php', $owner)['body'];
    preg_match_all('#<article class="account-activity-item">.*?<p>([^<]*)</p>#s', $account, $matches);
    $excerpts = array_map(static fn(string $excerpt): string => html_entity_decode($excerpt, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1] ?? []);
    foreach ($comments as $body => $expected) {
        bts_check(in_array($expected, $excerpts, true), 'The Account page\'s excerpt of a comment written ' . plain_text_show($body) . ' reads ' . plain_text_show($expected) . (in_array($expected, $excerpts, true) ? '' : ' (excerpts ' . plain_text_show($excerpts) . ')'));
    }

    // Admin: the import preview's excerpts. A Generic JSON item's body is
    // Markdown (Work 59F, L50), so its excerpt shows the Markdown, as a
    // WordPress item's does.
    foreach ([
        ['items.json', (string)json_encode(['posts' => [['title' => 'JSON item', 'slug' => 'json-item', 'body' => $html, 'status' => 'published']]]), preg_replace('/\s+/', ' ', $markdown), 'a Generic JSON item'],
        ['raw.md', "---\ntitle: Raw HTML\nslug: raw-html\nstatus: published\n---\n<ul><li>Raw one</li><li>Raw two</li></ul><p>Raw three</p>\n", 'Raw one Raw two Raw three', 'a Markdown file with an HTML list'],
    ] as [$name, $bytes, $expected, $what]) {
        $page = bts_request($site, '/admin/import.php', $owner);
        $preview = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token((string)$page['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => [$name, 'application/octet-stream', $bytes]]]);
        if ($preview['status'] === 302) {
            $preview = bts_request($site, '/admin/import.php', $owner);
        }
        $shown = preg_match('#<div class="import-preview-list">.*?<p>([^<]*)</p>#s', (string)$preview['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
        plain_text_expect($shown, $expected, 'The import preview\'s excerpt of ' . $what);
    }

    // The editor, in Chrome: word counts, and HTML pasted into the Visual pane.
    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
        bts_site_stop($site);
        return;
    }
    $posts = [
        'counted' => "Intro words here.\n\n- apple\n- banana\n  - cherry\n\n| A | B |\n|---|---|\n| c | d |\n",
        'typed' => "Alpha\n",
        'pasted' => '',
    ];
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        foreach ($arguments['posts'] as $slug => $body) {
            $insert->execute([$owner, ucfirst($slug) . ' post', $slug . '-post', $body, 'content/published/' . $slug . '-post.md', hash('sha256', $body)]);
        }
        bts_out(true);
        PHP, ['posts' => $posts]);
    $report = sys_get_temp_dir() . '/bms-plain-text-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $arguments = json_encode(['password' => BTS_OWNER_PASSWORD, 'counted' => 'counted-post.md', 'typed' => 'typed-post.md', 'pasted' => 'pasted-post.md']);
    $browser = proc_open(['node', __DIR__ . '/plain-text-blocks-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], [0 => ['pipe', 'r'], 1 => ['file', $report . '/browser.log', 'w'], 2 => ['file', $report . '/browser.log', 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($browser);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [] && ($result['errors'] ?? []) === [], 'Chrome ran the editor checks' . (($result['errors'] ?? []) === [] ? '' : ' (' . implode('; ', (array)$result['errors']) . ')'))) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $counted = (array)($result['counted'] ?? []);
    plain_text_expect($counted['words'] ?? null, '10 words', 'The Visual pane\'s word count for a paragraph of three words, a list of three items with one nested, and a table of four cells (' . ($counted['characters'] ?? 'no character count') . ')');
    $typed = (array)($result['typed'] ?? []);
    plain_text_expect($typed['words'] ?? null, '3 words', 'The Visual pane\'s word count after Enter, "Beta", Shift+Enter, and "Gamma" are typed after "Alpha" (' . ($typed['characters'] ?? 'no character count') . ')');
    $markdown = (string)($result['pasted']['markdown'] ?? '');
    $stored = (string)(bts_row($site, 'posts', 'slug = ?', ['pasted-post'])['content_body'] ?? '');
    foreach ([
        'Term Definition' => 'a definition term and its description',
        'Summary Details text' => "a details element's summary and text",
        '- Item A B C D' => 'a list item and the cells of a table in it',
        'Use `one two` here' => 'the lines of inline code',
        "```\nline one\nline two\n```" => 'a code block laid out as a list, one item a line',
    ] as $needle => $what) {
        bts_check(str_contains($markdown, $needle), 'HTML pasted into an empty Visual pane keeps ' . $what . ' apart in Markdown mode: ' . plain_text_show($needle) . (str_contains($markdown, $needle) ? '' : ' (Markdown ' . plain_text_show($markdown) . ')'));
        bts_check(str_contains($stored, $needle), 'Update Post saves the same: ' . plain_text_show($needle) . (str_contains($stored, $needle) ? '' : ' (saved ' . plain_text_show($stored) . ')'));
    }
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_section('"<3" in the site name, tagline, Dashboard, and import preview (Work 59F, L57)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $visitor = [];
    $heart = 'I <3 this';
    $find = static function (string $html, string $pattern): ?string {
        return preg_match($pattern, $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    };
    $save = static function (string $name, string $tagline) use ($site, &$owner): void {
        $page = bts_request($site, '/admin/settings.php', $owner);
        $saved = bts_request($site, '/admin/settings.php', $owner, ['csrf_token' => bts_token((string)$page['body']), 'site_name' => $name, 'site_tagline' => $tagline, 'timezone' => 'UTC', 'site_admin_email' => '']);
        bts_check($saved['status'] === 302, 'Admin → General settings saves the site name ' . plain_text_show($name) . ' and the tagline ' . plain_text_show($tagline));
    };

    // The site name as plain text.
    $save($heart, 'Plain tagline');
    $manifest = json_decode((string)bts_request($site, '/manifest.php', $visitor)['body'], true) ?: [];
    plain_text_expect($manifest['name'] ?? null, $heart, 'The web app manifest\'s name, from the site name ' . plain_text_show($heart) . ',');
    plain_text_expect($manifest['short_name'] ?? null, $heart, 'The web app manifest\'s short name');

    // The tagline: saved in full, and in full as plain text.
    $save('Heart site', $heart);
    $read = bts_pdo()->prepare('SELECT setting_value FROM `' . bts_site($site)['prefix'] . "settings` WHERE setting_key = 'site_tagline'");
    $read->execute();
    $stored = $read->fetchColumn();
    plain_text_expect(is_string($stored) ? html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null, $heart, 'The tagline Admin saves, as text,');
    $home = (string)bts_request($site, '/', $visitor)['body'];
    plain_text_expect($find($home, '#<p class="site-tagline">([^<]*)</p>#'), $heart, 'The tagline in the public header');
    plain_text_expect($find($home, '#<meta name="description" content="([^"]*)"#'), $heart, 'The home page\'s description, from the tagline,');
    plain_text_expect($find($home, '#<title>([^<]*)</title>#'), 'Heart site | ' . $heart, 'The home page\'s title, with the tagline,');
    $feed = (string)bts_request($site, '/feed.xml', $visitor)['body'];
    plain_text_expect($find($feed, '#<channel>.*?<description>([^<]*)</description>#s'), $heart, 'The feed\'s description, from the tagline,');
    $manifest = json_decode((string)bts_request($site, '/manifest.php', $visitor)['body'], true) ?: [];
    plain_text_expect($manifest['description'] ?? null, $heart, 'The web app manifest\'s description, from the tagline,');

    // Admin: a scheduled Stream Post with no title, on the Dashboard.
    foreach ([$heart => $heart, 'Use `<div>` here' => 'Use <div> here'] as $body => $expected) {
        bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $pdo->exec('DELETE FROM `' . $prefix . "posts` WHERE slug = 'untitled-heart'");
            $body = "\n" . $arguments['body'] . "\n";
            $when = gmdate('Y-m-d H:i:s', time() + 30 * 86400);
            $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, '', 'untitled-heart', 'scheduled', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/scheduled/untitled-heart.md', NULL, ?, ?, ?, UTC_TIMESTAMP(), UTC_TIMESTAMP(), NULL)")
                ->execute([$owner, $body, substr($when, 0, 10), $when, hash('sha256', $body)]);
            bts_out(true);
            PHP, ['body' => $body]);
        preg_match_all('#<h3>([^<]*)</h3>#', (string)bts_request($site, '/admin/', $owner)['body'], $matches);
        $titles = array_map(static fn(string $title): string => html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $matches[1] ?? []);
        bts_check(in_array($expected, $titles, true), 'The Dashboard\'s title for a scheduled Stream Post with no title and the body ' . plain_text_show($body) . ' reads ' . plain_text_show($expected) . (in_array($expected, $titles, true) ? '' : ' (titles ' . plain_text_show($titles) . ')'));
    }

    // Admin: the import preview's excerpt of a Markdown file.
    $page = bts_request($site, '/admin/import.php', $owner);
    $preview = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token((string)$page['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => ['heart.md', 'application/octet-stream', "---\ntitle: Heart\nslug: heart\nstatus: published\n---\n{$heart}\n"]]]);
    if ($preview['status'] === 302) {
        $preview = bts_request($site, '/admin/import.php', $owner);
    }
    plain_text_expect($find((string)$preview['body'], '#<div class="import-preview-list">.*?<p>([^<]*)</p>#s'), $heart, 'The import preview\'s excerpt of a Markdown file with the text ' . plain_text_show($heart) . ',');
    bts_site_stop($site);
});

bts_finish('Plain text from HTML test');
