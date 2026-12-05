<?php
/**
 * Editor fidelity test (Work 59D).
 *
 * In a disposable install, with Chrome (scripts/editor-fidelity-browser-test.cjs):
 *
 * - L49, the Link button. Addresses typed into it, in the Visual pane and in
 *   Markdown mode, are saved as typed: mailto:, ./x, ../x, //host, an
 *   anchor with a space, tel:, and addresses with a space or parentheses,
 *   which are percent-encoded so the Markdown link stays one link. With
 *   nothing selected, the Visual pane puts the address in as a link to
 *   itself. The Visual pane links where the public page links, before and
 *   after the post is saved.
 * - Phone links. A tel: address written in a post, such as tel:+15550100 or
 *   tel:911, is a link on the public page, in the feed, in the copy sent to
 *   ActivityPub followers, and in the Visual and Preview panes. ./ and ../
 *   addresses still point at # there.
 * - L47, HTML pasted into the middle of a paragraph in the Visual pane. A
 *   pasted list, code block, and table are saved as blocks of their own,
 *   with the halves of the paragraph before and after them; pasted at the
 *   end of a paragraph, a list adds no empty paragraph; pasted into the
 *   empty paragraph Enter makes, a list takes its place; a pasted phrase
 *   stays in its paragraph, or in its list item. Typing after the paste
 *   goes on where the pasted HTML ends.
 * - L48, the word and character counts. Visual and Markdown modes show the
 *   same counts for the same post: list markers, heading and quote marks,
 *   link addresses, images, table rules, code fences, and HTML tags are no
 *   words and no characters, and the "Imported HTML. Edit it in Markdown
 *   mode." label is never counted. The characters are those of the words
 *   and one space between each two. Typing a list item in Markdown mode adds
 *   one word, also in a post over 20,000 characters, which Markdown mode
 *   counts once typing pauses.
 *
 * BMS_EDITOR_FIDELITY_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_EDITOR_FIDELITY_TEST_SOURCE') ?: dirname(__DIR__);

/** A value as the check's label shows it. */
function editor_fidelity_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null';
}

/** The links of a public page: link text => href, for the texts in $texts. */
function editor_fidelity_public_links(string $html, array $texts): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $links = [];
    foreach ($document->getElementsByTagName('a') as $link) {
        $text = trim($link->textContent);
        if (in_array($text, $texts, true) && !array_key_exists($text, $links)) {
            $links[$text] = $link->getAttribute('href');
        }
    }
    return $links;
}

/** Inserts published Stream Posts, slug => body. */
function editor_fidelity_posts(string $site, array $posts): void
{
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        foreach ($arguments['posts'] as $slug => $body) {
            $insert->execute([$owner, ucwords(str_replace('-', ' ', $slug)), $slug, $body, 'content/published/' . $slug . '.md', hash('sha256', $body)]);
        }
        if (function_exists('bms_stream_sort_keys_fill')) {
            bms_stream_sort_keys_fill($pdo, '`' . $prefix . 'posts`');
        }
        bts_out(true);
        PHP, ['posts' => $posts]);
}

bts_section('Editor fidelity', static function () use ($source): void {
    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);

    // L49: word => [address typed into the Link button, address saved].
    $links = [
        'Alpha' => ['mailto:owner@example.test', 'mailto:owner@example.test'],
        'Bravo' => ['./x', './x'],
        'Charlie' => ['../x', '../x'],
        'Delta' => ['//host.example/path', '//host.example/path'],
        'Echo' => ['#bad anchor', '#bad%20anchor'],
        'Foxtrot' => ['https://example.test/a b', 'https://example.test/a%20b'],
        'Golf' => ['https://example.test/wiki/Foo_(bar)', 'https://example.test/wiki/Foo_%28bar%29'],
        'Hotel' => ['  tel:+15550100 ', 'tel:+15550100'],
    ];
    $solo = 'mailto:solo@example.test';
    $words = implode(' ', array_keys($links)) . ' end.';
    // Phone links: link text => [address written in the post, where the
    // public page, the feed, the copy sent to followers, and the panes
    // point it].
    $phone = [
        'the office' => ['tel:+15550100', 'tel:+15550100'],
        'emergency' => ['tel:911', 'tel:911'],
        'the desk' => ['TEL:+1-555-0100;ext=12', 'TEL:+1-555-0100;ext=12'],
        'up a level' => ['../x', '#'],
        'next door' => ['./x', '#'],
    ];
    $phoneBody = 'Call ' . implode(', ', array_map(static fn(string $text, array $link): string => '[' . $text . '](' . $link[0] . ')', array_keys($phone), $phone)) . '.';
    $phoneExpected = array_map(static fn(array $link): string => $link[1], $phone);
    ksort($phoneExpected);
    // L47: slug => [body, text the caret goes after, HTML pasted, typed
    // after, the blocks saved, and whether Enter is pressed before the
    // paste].
    $pastes = [
        'paste-list' => ["First half second half.", 'First half', '<ul><li>one</li><li>two</li></ul>', '', ['First half', "- one\n- two", 'second half.']],
        'paste-code' => ["Code before code after.", 'Code before', "<pre><code>line one\nline two</code></pre>", '', ['Code before', "```\nline one\nline two\n```", 'code after.']],
        'paste-table' => ["Table before table after.", 'Table before', '<table><thead><tr><th>A</th><th>B</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody></table>', '', ['Table before', "| A | B |\n| --- | --- |\n| 1 | 2 |", 'table after.']],
        'paste-end' => ["End of paragraph.", 'End of paragraph.', '<ul><li>last item</li></ul>', '', ['End of paragraph.', '- last item']],
        'paste-start' => ["Start of paragraph.", '', '<ul><li>first item</li></ul>', 'Typed ', ['- first item', 'Typed Start of paragraph.']],
        'paste-phrase' => ["Inline here stays.", 'Inline here', '<b>bold phrase</b>', '', ['Inline here**bold phrase** stays.']],
        'paste-item-phrase' => ["- first item\n- second item", 'first', '<b>bold phrase</b>', '', ["- first**bold phrase** item\n- second item"]],
        'paste-enter' => ["Enter here.", 'Enter here.', '<ul><li>one</li><li>two</li></ul>', '', ['Enter here.', "- one\n- two"], true],
    ];
    // L48: slug => [body, the number of words the Visual pane shows, and
    // their text, one space apart]. An imported figure is shown in the
    // Visual pane as a protected block, with its label.
    $figure = '<figure class="wp-block-image"><img src="/media/missing.png" alt="Figure alt"><figcaption>Figure caption</figcaption></figure>';
    $countPosts = [
        'count-mixed' => ["## Title words\n\nIntro with **bold** and *em* text.\n\n- a\n- b\n\n1. first\n\n> quoted text\n\n"
            . "A [two words](https://example.test/) link and ![alt text](/media/missing.png) image.\n\n| H1 | H2 |\n|---|---|\n| c1 | c2 |\n\n"
            . "```\ncode line\n```\n\n" . $figure, 25, 'Title words Intro with bold and em text. a b first quoted text A two words link and image. H1 H2 c1 c2 code line'],
        'count-list' => ["- a", 1, 'a'],
        'count-figure' => ["Before text.\n\n" . $figure . "\n\nAfter text.", 4, 'Before text. After text.'],
        // Over 20,000 characters, Markdown mode counts once typing pauses.
        'count-long' => [implode(' ', array_fill(0, 4000, 'words')), 4000, implode(' ', array_fill(0, 4000, 'words'))],
    ];
    $posts = ['links-visual' => "\n" . $words . "\n", 'links-markdown' => "\n" . $words . "\n", 'phone-links' => "\n" . $phoneBody . "\n"];
    foreach ($countPosts as $slug => [$body]) {
        $posts[$slug] = "\n" . $body . "\n";
    }
    foreach ($pastes as $slug => [$body]) {
        $posts[$slug] = "\n" . $body . "\n";
    }
    editor_fidelity_posts($site, $posts);

    $report = sys_get_temp_dir() . '/bms-editor-fidelity-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $arguments = json_encode([
        'password' => BTS_OWNER_PASSWORD,
        'links' => array_map(static fn(string $word, array $address): array => [$word, $address[0]], array_keys($links), $links),
        'end' => 'end.',
        'solo' => $solo,
        'visual' => 'links-visual.md',
        'markdown' => 'links-markdown.md',
        'phone' => 'phone-links.md',
        'counts' => array_map(static fn(string $slug): string => $slug . '.md', array_keys($countPosts)),
        'pastes' => array_map(static fn(string $slug, array $paste): array => ['file' => $slug . '.md', 'after' => $paste[1], 'html' => $paste[2], 'typed' => $paste[3], 'enter' => (bool)($paste[5] ?? false)], array_keys($pastes), $pastes),
    ]);
    $browser = proc_open(['node', __DIR__ . '/editor-fidelity-browser-test.cjs', bts_site($site)['base'], (string)$arguments, $report], [0 => ['pipe', 'r'], 1 => ['file', $report . '/browser.log', 'w'], 2 => ['file', $report . '/browser.log', 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($browser);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [] && ($result['errors'] ?? []) === [], 'Chrome ran the editor checks' . (($result['errors'] ?? []) === [] ? '' : ' (' . implode('; ', (array)$result['errors']) . ')'))) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }

    foreach (['visual' => ['the Visual pane', '[' . $solo . '](' . $solo . ')'], 'markdown' => ['Markdown mode', '[link text](' . $solo . ')']] as $mode => [$where, $soloMarkdown]) {
        $slug = 'links-' . $mode;
        $shown = (string)($result[$mode]['markdown'] ?? '');
        $stored = (string)(bts_row($site, 'posts', 'slug = ?', [$slug])['content_body'] ?? '');
        foreach ($links as $word => [$typed, $saved]) {
            $markdown = '[' . $word . '](' . $saved . ')';
            bts_check(str_contains($shown, $markdown) && str_contains($stored, $markdown), 'The Link button in ' . $where . ' saves ' . editor_fidelity_show($typed) . ' as ' . editor_fidelity_show($markdown)
                . (str_contains($stored, $markdown) ? '' : ' (Markdown mode ' . editor_fidelity_show($shown) . ', saved ' . editor_fidelity_show($stored) . ')'));
        }
        bts_check(str_contains($stored, 'end.' . $soloMarkdown), 'With nothing selected, the Link button in ' . $where . ' saves ' . editor_fidelity_show($soloMarkdown) . (str_contains($stored, 'end.' . $soloMarkdown) ? '' : ' (saved ' . editor_fidelity_show($stored) . ')'));

        // The panes link where the public page links.
        $public = bts_request($site, '/stream/' . $slug . '/', $owner);
        $texts = array_merge(array_keys($links), [$mode === 'visual' ? $solo : 'link text']);
        $publicLinks = editor_fidelity_public_links((string)$public['body'], $texts);
        bts_check($public['status'] === 200 && count($publicLinks) === count($texts), 'The public page of the post made in ' . $where . ' shows its ' . count($texts) . ' links (HTTP ' . $public['status'] . ', ' . editor_fidelity_show($publicLinks) . ')');
        $panes = $mode === 'visual'
            ? ['the Visual pane, once the words are linked' => (array)($result['visual']['pane'] ?? []), 'the Visual pane, when the saved post is opened again' => (array)($result['visual']['reopened'] ?? [])]
            : ['the Visual pane, after Markdown mode' => (array)($result['markdown']['pane'] ?? [])];
        foreach ($panes as $pane => $paneLinks) {
            $paneLinks = array_intersect_key($paneLinks, array_flip($texts));
            ksort($paneLinks);
            $expected = $publicLinks;
            ksort($expected);
            bts_check($paneLinks === $expected, ucfirst($pane) . ' links where the public page links: ' . editor_fidelity_show($expected) . ($paneLinks === $expected ? '' : ' (pane ' . editor_fidelity_show($paneLinks) . ')'));
        }
    }

    // Phone links: the public page, the feeds, the copy sent to followers,
    // and both panes link tel:, and still point ./ and ../ at #.
    $texts = array_keys($phone);
    $public = bts_request($site, '/stream/phone-links/', $owner);
    $publicLinks = editor_fidelity_public_links((string)$public['body'], $texts);
    ksort($publicLinks);
    bts_check($public['status'] === 200 && $publicLinks === $phoneExpected, 'The public page links ' . editor_fidelity_show($phoneExpected)
        . ($publicLinks === $phoneExpected ? '' : ' (HTTP ' . $public['status'] . ', ' . editor_fidelity_show($publicLinks) . ')'));
    foreach (['/feed.xml', '/stream/feed.xml'] as $feedPath) {
        $feed = (string)bts_request($site, $feedPath, $owner)['body'];
        $feedLinks = [];
        foreach ($phone as $text => [, $href]) {
            if (str_contains($feed, '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>')) {
                $feedLinks[$text] = $href;
            }
        }
        ksort($feedLinks);
        bts_check($feedLinks === $phoneExpected, 'The feed item in ' . $feedPath . ' links the same' . ($feedLinks === $phoneExpected ? '' : ' (found ' . editor_fidelity_show($feedLinks) . ')'));
    }
    $federated = (string)bts_run($site, <<<'PHP'
        $row = $pdo->query('SELECT * FROM `' . $prefix . "posts` WHERE slug = 'phone-links'")->fetch(PDO::FETCH_ASSOC);
        bts_out((string)(bms_activitypub_post_object(bms_database_row_to_content_page($row), 'https://example.test')['content'] ?? ''));
        PHP);
    $federatedLinks = editor_fidelity_public_links($federated, $texts);
    ksort($federatedLinks);
    bts_check($federatedLinks === $phoneExpected, 'The copy sent to ActivityPub followers links the same' . ($federatedLinks === $phoneExpected ? '' : ' (' . editor_fidelity_show($federatedLinks) . ')'));
    foreach (['visual' => 'The Visual pane', 'preview' => 'The Preview pane'] as $pane => $label) {
        $paneLinks = array_intersect_key((array)($result['phone'][$pane] ?? []), $phoneExpected);
        ksort($paneLinks);
        bts_check($paneLinks === $phoneExpected, $label . ' links the same' . ($paneLinks === $phoneExpected ? '' : ' (' . editor_fidelity_show($paneLinks) . ')'));
    }

    foreach ($countPosts as $slug => [$body, $expected, $shownText]) {
        $counts = (array)($result['counts'][$slug . '.md'] ?? []);
        $words = static fn(string $mode): string => (string)($counts[$mode]['words'] ?? 'no count');
        $characters = static fn(string $mode): string => (string)($counts[$mode]['characters'] ?? 'no count');
        $label = $expected . ' word' . ($expected === 1 ? '' : 's');
        $shownBody = strlen($body) > 300 ? 'a post of ' . number_format(strlen($body)) . ' characters' : editor_fidelity_show($body);
        bts_check($words('visual') === $label, 'The Visual pane counts ' . $label . ' in ' . $shownBody . ' (' . $words('visual') . ')');
        bts_check($words('markdown') === $label, 'Markdown mode counts the same ' . $label . ' (' . $words('markdown') . ')');
        $more = ($expected + 1) . ' words';
        bts_check($words('typed') === $more, 'Typing a list item "- c" in Markdown mode makes it ' . $more . ' (' . $words('typed') . ')');
        // L48: characters are counted in the same text, in both modes.
        $length = strlen($shownText);
        $chars = $length . ' character' . ($length === 1 ? '' : 's');
        $shownLabel = $length > 120 ? 'its ' . $label . ', one space apart' : editor_fidelity_show($shownText);
        bts_check($characters('visual') === $chars, 'The Visual pane counts ' . $chars . ', those of ' . $shownLabel . ' (' . $characters('visual') . ')');
        bts_check($characters('markdown') === $chars, 'Markdown mode counts the same ' . $chars . ' (' . $characters('markdown') . ')');
        $moreChars = ($length + 2) . ' characters';
        bts_check($characters('typed') === $moreChars, 'Typing a list item "- c" in Markdown mode makes it ' . $moreChars . ' (' . $characters('typed') . ')');
    }

    foreach ($pastes as $slug => [$body, $after, $html, $typed, $blocks]) {
        $enter = (bool)($pastes[$slug][5] ?? false);
        $shown = (string)($result['pastes'][$slug . '.md']['markdown'] ?? '');
        $stored = (string)(bts_row($site, 'posts', 'slug = ?', [$slug])['content_body'] ?? '');
        $savedBlocks = preg_split('/\n[ \t]*\n/', trim(str_replace("\r\n", "\n", $stored))) ?: [];
        $shownBlocks = preg_split('/\n[ \t]*\n/', trim($shown)) ?: [];
        bts_check($savedBlocks === $blocks && $shownBlocks === $blocks, editor_fidelity_show($html) . ' pasted ' . ($after === '' ? 'at the start of' : ($enter ? 'into the paragraph Enter makes after ' : 'after ') . editor_fidelity_show($after) . ' in') . ' ' . editor_fidelity_show($body)
            . ($typed === '' ? '' : ', then ' . editor_fidelity_show($typed) . ' typed,') . ' is saved as the blocks ' . editor_fidelity_show($blocks)
            . ($savedBlocks === $blocks && $shownBlocks === $blocks ? '' : ' (Markdown mode ' . editor_fidelity_show($shown) . ', saved ' . editor_fidelity_show($stored) . ')'));
    }
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Editor fidelity test');
