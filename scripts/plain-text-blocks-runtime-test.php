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
 * - "I <3 this" in full where text is taken from HTML (Work 59F, L63): a
 *   place Admin saves, in Admin → Places; a link preview's title,
 *   description, and site name, from a fetched page and as Quick Post saves
 *   them, on the public page; the public Profile's description; text from
 *   another ActivityPub server (a name, a content warning, alt text, and a
 *   reply's text), and the HTML made from a reply without the DOM
 *   extension; a reply's lines in Admin → ActivityPub; and the plain-text
 *   part of an HTML mail, with a stand-in for PHPMailer;
 * - the editor, in Chrome (scripts/plain-text-blocks-browser-test.cjs): the
 *   word count of a Visual pane with a list, a nested item, and a table, and
 *   after Enter and Shift+Enter are typed there; the line break Shift+Enter
 *   types, in Markdown mode, in the Visual pane shown again from that
 *   Markdown, as Update Post saves it, and on the public page (Work 65A);
 *   and the Markdown that HTML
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

bts_section('Plain text from HTML', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $html = '<h2>Heading</h2><p>First paragraph</p><p>Line one<br>line two</p><ul><li>Item one</li><li>Item two<ul><li>Nested item</li></ul></li></ul>'
        . '<table><tr><th>Name</th><th>Value</th></tr><tr><td>Cell c</td><td>Cell d</td></tr></table><blockquote><p>Quoted</p></blockquote><div>Last</div>';
    $text = 'Heading First paragraph Line one line two Item one Item two Nested item Name Value Cell c Cell d Quoted Last';
    // A Generic JSON body keeps the same blocks as Markdown (Work 59F, L50),
    // and its quote as a quote (L62).
    $markdown = "## Heading\n\nFirst paragraph\n\nLine one  \nline two\n\n- Item one\n- Item two\n  - Nested item\n\n| Name | Value |\n| --- | --- |\n| Cell c | Cell d |\n\n> Quoted\n\nLast";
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

    bts_check_same($results['plain'] ?? null, $text, 'bms_plain_text() of headings, paragraphs, a line break, nested list items, table cells, a quote, and a div');
    bts_check_same($results['plain inline'] ?? null, $inlineText, 'bms_plain_text() of text with <strong>, <em>, and <a> inside words');
    bts_check_same($results['identity'] ?? null, $text, 'The site identity text (site name, tagline, footer)');
    bts_check_same($results['about'] ?? null, 'About: First Second A B c d', 'The Profile description from About text with a numbered list and a table');
    bts_check_same($results['headline'] ?? null, 'Writer Baker Runner', 'The Profile description from a headline with a list');
    bts_check_same($results['remote'] ?? null, $remoteText, "A remote reply's text");
    bts_check_same($results['remote sanitized'] ?? null, $remoteText, "The text stored with a remote reply's sanitized HTML");
    bts_check_same($results['remote html'] ?? null, $remoteHtml, "A remote reply's sanitized HTML, with nothing taken out, as before");
    bts_check_same($results['remote blocks html'] ?? null, 'First Second Heading<p>Para</p>A B 1 2 Term Def Before after', "A remote reply's sanitized HTML, from divs, a heading, a table, a definition list, and a rule");
    bts_check_same($results['seo title'] ?? null, 'Morning run & swim', 'bms_seo_clean_title() of a title with a line break');
    bts_check_same($results['remote fallback'] ?? null, '<p>Title Subtitle Cell c Cell d</p>', 'The HTML made from a remote reply without the DOM extension');
    bts_check_same($results['link preview'] ?? null, $text, "A link preview's title or description");
    bts_check_same($results['json body'] ?? null, $markdown, 'A Generic JSON import body');
    $wordpress = $results['wordpress'] ?? [];
    bts_check_same($wordpress['description'] ?? null, 'Excerpt one Excerpt two', 'A WordPress import description, from its excerpt');
    $body = (string)($wordpress['body'] ?? '');
    // A WordPress table is a Markdown table (Work 59F, L51).
    foreach (['## Head line' => 'a heading with a line break', "| Cell c | Cell d |\n| --- | --- |" => 'table cells', '- Para one Para two' => 'a list item of two paragraphs', '[Link label](https://example.com/)' => 'a link label with a line break'] as $needle => $what) {
        bts_check(str_contains($body, $needle), 'A WordPress import body keeps ' . $what . ' apart: ' . bts_show($needle) . (str_contains($body, $needle) ? '' : ' (body ' . bts_show($body) . ')'));
    }

    // The public Profile's description, from a bio.
    bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "users` SET bio = ? WHERE username = 'owner'")
        ->execute(["Things I make:\n\n- Bread\n- Coffee\n  - Pour-over\n\n| Day | Bake |\n|---|---|\n| Mon | Rye |"]);
    $visitor = [];
    $profile = bts_request($site, '/profile/owner', $visitor);
    $description = 'Things I make: Bread Coffee Pour-over Day Bake Mon Rye';
    $found = preg_match('#<meta name="description" content="([^"]*)"#', (string)$profile['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    bts_check_same($found, $description, 'The public Profile\'s meta description, from a bio with a list, a nested item, and a table');
    $og = preg_match('#<meta property="og:description" content="([^"]*)"#', (string)$profile['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    bts_check_same($og, $description, 'The public Profile\'s og:description');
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
    bts_check_same($title, 'First item Second item', 'The Dashboard\'s title for a scheduled Stream Post with no title and an HTML list for a body');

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
        bts_check(in_array($expected, $excerpts, true), 'The Account page\'s excerpt of a comment written ' . bts_show($body) . ' reads ' . bts_show($expected) . (in_array($expected, $excerpts, true) ? '' : ' (excerpts ' . bts_show($excerpts) . ')'));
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
        bts_check_same($shown, $expected, 'The import preview\'s excerpt of ' . $what);
    }

    // The editor, in Chrome: word counts, and HTML pasted into the Visual pane.
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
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
    $status = bts_command(['node', __DIR__ . '/plain-text-blocks-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [] && ($result['errors'] ?? []) === [], 'Chrome ran the editor checks' . (($result['errors'] ?? []) === [] ? '' : ' (' . implode('; ', (array)$result['errors']) . ')'))) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $counted = (array)($result['counted'] ?? []);
    bts_check_same($counted['words'] ?? null, '10 words', 'The Visual pane\'s word count for a paragraph of three words, a list of three items with one nested, and a table of four cells (' . ($counted['characters'] ?? 'no character count') . ')');
    $typed = (array)($result['typed'] ?? []);
    bts_check_same($typed['words'] ?? null, '3 words', 'The Visual pane\'s word count after Enter, "Beta", Shift+Enter, and "Gamma" are typed after "Alpha" (' . ($typed['characters'] ?? 'no character count') . ')');
    // Work 65A: the line break typed with Shift+Enter shows everywhere.
    $typedMarkdown = (string)($typed['markdown'] ?? '');
    bts_check(str_contains($typedMarkdown, "Alpha\n\nBeta  \nGamma"), 'Markdown mode writes the line break typed with Shift+Enter as two spaces at the end of its line: ' . bts_show($typedMarkdown));
    $typedVisual = (string)($typed['visual'] ?? '');
    bts_check(preg_match('#^Beta<br>\s*Gamma$#', $typedVisual) === 1, 'The Visual pane shows that line break again when it is shown from that Markdown: ' . bts_show($typedVisual));
    $typedStored = (string)(bts_row($site, 'posts', 'slug = ?', ['typed-post'])['content_body'] ?? '');
    bts_check(($typed['saved'] ?? false) === true && str_contains($typedStored, "Alpha\n\nBeta  \nGamma"), 'Update Post saves it: ' . bts_show($typedStored));
    $reader = [];
    $typedPage = (string)bts_request($site, '/stream/typed-post/', $reader)['body'];
    bts_check(str_contains($typedPage, "<p>Alpha</p>") && str_contains($typedPage, "<p>Beta<br>\nGamma</p>"), 'The public page shows it as a line break in the second paragraph');
    $markdown = (string)($result['pasted']['markdown'] ?? '');
    $stored = (string)(bts_row($site, 'posts', 'slug = ?', ['pasted-post'])['content_body'] ?? '');
    foreach ([
        'Term Definition' => 'a definition term and its description',
        'Summary Details text' => "a details element's summary and text",
        '- Item A B C D' => 'a list item and the cells of a table in it',
        'Use `one two` here' => 'the lines of inline code',
        "```\nline one\nline two\n```" => 'a code block laid out as a list, one item a line',
    ] as $needle => $what) {
        bts_check(str_contains($markdown, $needle), 'HTML pasted into an empty Visual pane keeps ' . $what . ' apart in Markdown mode: ' . bts_show($needle) . (str_contains($markdown, $needle) ? '' : ' (Markdown ' . bts_show($markdown) . ')'));
        bts_check(str_contains($stored, $needle), 'Update Post saves the same: ' . bts_show($needle) . (str_contains($stored, $needle) ? '' : ' (saved ' . bts_show($stored) . ')'));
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
        $form = array_replace(bts_form_fields((string)$page['body'], 'name="site_admin_email"'), ['site_name' => $name, 'site_tagline' => $tagline, 'timezone' => 'UTC']);
        $saved = bts_request($site, '/admin/settings.php', $owner, $form);
        bts_check($saved['status'] === 302, 'Admin → General settings saves the site name ' . bts_show($name) . ' and the tagline ' . bts_show($tagline));
    };

    // The site name as plain text.
    $save($heart, 'Plain tagline');
    $manifest = json_decode((string)bts_request($site, '/manifest.php', $visitor)['body'], true) ?: [];
    bts_check_same($manifest['name'] ?? null, $heart, 'The web app manifest\'s name, from the site name ' . bts_show($heart) . ',');
    bts_check_same($manifest['short_name'] ?? null, $heart, 'The web app manifest\'s short name');

    // The tagline: saved in full, and in full as plain text.
    $save('Heart site', $heart);
    $read = bts_pdo()->prepare('SELECT setting_value FROM `' . bts_site($site)['prefix'] . "settings` WHERE setting_key = 'site_tagline'");
    $read->execute();
    $stored = $read->fetchColumn();
    bts_check_same(is_string($stored) ? html_entity_decode($stored, ENT_QUOTES | ENT_HTML5, 'UTF-8') : null, $heart, 'The tagline Admin saves, as text,');
    $home = (string)bts_request($site, '/', $visitor)['body'];
    bts_check_same($find($home, '#<p class="site-tagline">([^<]*)</p>#'), $heart, 'The tagline in the public header');
    bts_check_same($find($home, '#<meta name="description" content="([^"]*)"#'), $heart, 'The home page\'s description, from the tagline,');
    bts_check_same($find($home, '#<title>([^<]*)</title>#'), 'Heart site | ' . $heart, 'The home page\'s title, with the tagline,');
    $feed = (string)bts_request($site, '/feed.xml', $visitor)['body'];
    bts_check_same($find($feed, '#<channel>.*?<description>([^<]*)</description>#s'), $heart, 'The feed\'s description, from the tagline,');
    $manifest = json_decode((string)bts_request($site, '/manifest.php', $visitor)['body'], true) ?: [];
    bts_check_same($manifest['description'] ?? null, $heart, 'The web app manifest\'s description, from the tagline,');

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
        bts_check(in_array($expected, $titles, true), 'The Dashboard\'s title for a scheduled Stream Post with no title and the body ' . bts_show($body) . ' reads ' . bts_show($expected) . (in_array($expected, $titles, true) ? '' : ' (titles ' . bts_show($titles) . ')'));
    }

    // Admin: the import preview's excerpt of a Markdown file.
    $page = bts_request($site, '/admin/import.php', $owner);
    $preview = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token((string)$page['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => ['heart.md', 'application/octet-stream', "---\ntitle: Heart\nslug: heart\nstatus: published\n---\n{$heart}\n"]]]);
    if ($preview['status'] === 302) {
        $preview = bts_request($site, '/admin/import.php', $owner);
    }
    bts_check_same($find((string)$preview['body'], '#<div class="import-preview-list">.*?<p>([^<]*)</p>#s'), $heart, 'The import preview\'s excerpt of a Markdown file with the text ' . bts_show($heart) . ',');
    bts_site_stop($site);
});

bts_section('"<3" where text is taken from HTML (Work 59F, L63)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $visitor = [];
    $heart = 'I <3 this';
    $find = static function (string $html, string $pattern): ?string {
        return preg_match($pattern, $html, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8') : null;
    };

    $results = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/mail.php';
        require_once __DIR__ . '/_bonumark_stream/app/link-preview.php';
        require_once __DIR__ . '/_bonumark_stream/app/places.php';
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        require_once __DIR__ . '/_bonumark_stream/app/activitypub-interactions.php';
        require_once __DIR__ . '/admin/_activitypub-ui.php';
        $heart = $arguments['heart'];
        $escaped = htmlspecialchars($heart, ENT_QUOTES, 'UTF-8');
        $results = [];

        // PHPMailer is not bundled: a stand-in keeps what it is given.
        final class BmsPlainTextMailer
        {
            public static ?self $last = null;
            public string $Host = '';
            public int $Port = 0;
            public string $CharSet = '';
            public string $SMTPSecure = '';
            public bool $SMTPAuth = false;
            public string $Username = '';
            public string $Password = '';
            public string $Subject = '';
            public string $Body = '';
            public string $AltBody = '';
            public function __construct(bool $exceptions = false) { self::$last = $this; }
            public function isSMTP(): void {}
            public function isHTML(bool $html = true): void {}
            public function setFrom(string $address, string $name = ''): bool { return true; }
            public function addReplyTo(string $address): bool { return true; }
            public function addAddress(string $address): bool { return true; }
            public function addCC(string $address): bool { return true; }
            public function addBCC(string $address): bool { return true; }
            public function addStringAttachment(string $content, string $name, string $encoding = 'base64', string $type = ''): bool { return true; }
            public function send(): bool { return true; }
        }
        class_alias(BmsPlainTextMailer::class, 'PHPMailer\\PHPMailer\\PHPMailer');
        bms_mail_send_phpmailer(['mail_smtp_host' => 'smtp.example.invalid', 'mail_smtp_port' => 587, 'mail_smtp_encryption' => 'tls'],
            ['from_email' => 'owner@example.com', 'to' => ['reader@example.com'], 'subject' => 'Heart', 'body' => '<p>' . $heart . '</p>', 'body_format' => 'html']);
        $results['mail'] = BmsPlainTextMailer::$last?->AltBody;

        $results['link preview'] = bms_link_preview_trim_text($heart);
        $fetched = bms_link_preview_from_html('https://example.com/heart', '<html><head><title>' . $escaped . '</title><meta property="og:description" content="' . $escaped . '"><meta property="og:site_name" content="' . $escaped . '"></head><body></body></html>');
        $results['fetched'] = [$fetched['title'], $fetched['description'], $fetched['site_name']];
        $results['place'] = bms_place_clean_text($heart, 190);
        $results['profile'] = bms_profile_metadata_plain_text($heart);
        $results['remote'] = bms_activitypub_remote_plain_text($heart, 255);
        $results['remote reply'] = bms_activitypub_sanitize_remote_html('<p>' . $heart . '</p>')['text'];
        $results['remote fallback'] = bms_activitypub_sanitize_remote_html_fallback('<span>' . $heart . '</span>', '');
        $results['reply lines'] = bms_ap_admin_reply_lines(['content_html' => '<p>' . $heart . '</p><p>after</p>', 'content_text' => '']);

        // Two pending replies for Admin → ActivityPub: one as the inbox
        // stores it, and one whose stored HTML has a "<" that begins no tag.
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $body = 'A post with replies.';
        $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'Replied post', 'replied-post', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/replied-post.md', NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')")
            ->execute([$owner, $body, hash('sha256', $body)]);
        $post = (int)$pdo->lastInsertId();
        $actor = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_actors` (actor_uri, actor_type, preferred_username, display_name, inbox_url, shared_inbox_url, public_key_id, public_key_pem, key_owner_uri, document_json, fetched_at, expires_at, created_at, updated_at) VALUES (?, 'Person', ?, ?, ?, NULL, ?, 'fixture', ?, '{}', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY), UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $reply = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_remote_replies` (remote_actor_id, actor_uri, remote_object_uri, create_activity_uri, last_activity_uri, created_receipt_id, last_receipt_id, target_post_id, target_publication_generation, target_object_uri, parent_reply_id, in_reply_to_uri, content_html, content_text, content_hash, moderation_state, lifecycle_state, remote_published_at, remote_updated_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, 1, ?, 1, ?, NULL, ?, ?, ?, ?, 'pending', 'active', UTC_TIMESTAMP(), NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $sanitized = bms_activitypub_sanitize_remote_html('<p>' . $heart . '</p><p>after</p>');
        foreach (['https://social.example/users/inbox' => [$sanitized['html'], $sanitized['text']], 'https://social.example/users/raw' => ['<p>' . $heart . '</p><p>after</p>', '']] as $actorUri => [$html, $text]) {
            $name = basename($actorUri);
            $actor->execute([$actorUri, $name, ucfirst($name), $actorUri . '/inbox', $actorUri . '#main-key', $actorUri]);
            $object = $actorUri . '/statuses/1';
            $reply->execute([(int)$pdo->lastInsertId(), $actorUri, $object, $object . '/activity', $object . '/activity', $post, 'https://local.test/objects/1', 'https://local.test/objects/1', $html, $text, hash('sha256', $html . $text)]);
        }
        $pdo->prepare('UPDATE `' . $prefix . "users` SET bio = ? WHERE username = 'owner'")->execute([$heart]);
        bts_out($results);
        PHP, ['heart' => $heart]);

    bts_check_same($results['mail'] ?? null, $heart, 'The plain-text part of an HTML mail (PHPMailer\'s AltBody) of "<p>' . $heart . '</p>"');
    bts_check_same($results['link preview'] ?? null, $heart, 'bms_link_preview_trim_text() of ' . bts_show($heart));
    foreach (['title', 'description', 'site name'] as $index => $what) {
        bts_check_same($results['fetched'][$index] ?? null, $heart, 'The ' . $what . ' of a link preview read from a page that has ' . bts_show($heart) . ' there');
    }
    bts_check_same($results['place'] ?? null, $heart, 'bms_place_clean_text() of ' . bts_show($heart));
    bts_check_same($results['profile'] ?? null, $heart, 'bms_profile_metadata_plain_text() of ' . bts_show($heart));
    bts_check_same($results['remote'] ?? null, $heart, 'A name, content warning, or alt text from another ActivityPub server, ' . bts_show($heart) . ',');
    bts_check_same($results['remote reply'] ?? null, $heart, 'The text kept for a remote reply of "<p>' . $heart . '</p>"');
    bts_check_same($results['remote fallback'] ?? null, '<p>I &lt;3 this</p>', 'The HTML made from a remote reply of "<span>' . $heart . '</span>" without the DOM extension');
    bts_check_same($results['reply lines'] ?? null, $heart . "\nafter", 'bms_ap_admin_reply_lines() of HTML with a "<" that begins no tag');

    // Admin → Places: the place as Admin saves it, and as the list shows it.
    $places = bts_request($site, '/admin/places.php', $owner);
    $saved = bts_request($site, '/admin/places-save.php', $owner, ['csrf_token' => bts_token((string)$places['body']), 'name' => $heart, 'category' => 'other', 'area_label' => $heart, 'locality' => $heart, 'region' => $heart, 'country' => $heart, 'latitude' => '33.4484', 'longitude' => '-112.0740', 'default_display_mode' => 'exact']);
    $place = (array)((json_decode((string)$saved['body'], true) ?: [])['place'] ?? []);
    foreach (['name', 'area_label', 'locality', 'region', 'country'] as $field) {
        bts_check_same($place[$field] ?? null, $heart, 'The place\'s ' . $field . ' as Admin saves it');
    }
    $list = (string)bts_request($site, '/admin/places.php', $owner)['body'];
    bts_check_same($find($list, '#<h2><a href="[^"]*place-edit\.php\?id=[0-9]+">([^<]*)</a></h2>#'), $heart, 'The place\'s name in Admin → Places');

    // Quick Post: a link preview as the composer sends it, on the public page.
    $composer = bts_request($site, '/admin/stream-composer.php', $owner);
    $key = $find((string)$composer['body'], '/name="composer_request_key"\s+value="([^"]+)"/') ?? '';
    $posted = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token((string)$composer['body']), 'composer_request_key' => $key, 'stream_body' => 'A post with a link preview.', 'stream_submit_action' => 'publish', 'stream_slug' => 'heart-preview',
        'link_preview_enabled' => '1', 'link_preview_url' => 'https://example.com/heart', 'link_preview_title' => $heart, 'link_preview_description' => $heart, 'link_preview_site_name' => $heart, 'link_preview_image' => '']);
    bts_check(in_array($posted['status'], [200, 302, 303], true), 'Quick Post publishes a post with a link preview (HTTP ' . $posted['status'] . ')');
    $card = (string)bts_request($site, '/stream/heart-preview/', $visitor)['body'];
    foreach (['title', 'description', 'site'] as $part) {
        bts_check_same($find($card, '#<span class="stream-link-preview-' . $part . ' ledger-link-preview-' . $part . '">([^<]*)</span>#'), $heart, 'The public link preview\'s ' . $part);
    }

    // The public Profile's description, from the bio.
    $profile = (string)bts_request($site, '/profile/owner', $visitor)['body'];
    bts_check_same($find($profile, '#<meta name="description" content="([^"]*)"#'), $heart, 'The public Profile\'s meta description, from the bio ' . bts_show($heart) . ',');

    // Admin → ActivityPub: each reply's lines.
    $activitypub = (string)bts_request($site, '/admin/activitypub.php', $owner)['body'];
    foreach (['inbox' => 'as the inbox stores it', 'raw' => 'whose stored HTML has a "<" that begins no tag'] as $name => $what) {
        $shown = $find($activitypub, '#<small>' . preg_quote('https://social.example/users/' . $name, '#') . '</small><p>(.*?)</p>#s');
        $shown = $shown === null ? null : (string)preg_replace('#<br\s*/?>\R?#', "\n", $shown);
        bts_check_same($shown, $heart . "\nafter", 'Admin → ActivityPub shows a reply ' . $what . ' as');
    }
    bts_site_stop($site);
});

bts_finish('Plain text from HTML test');
