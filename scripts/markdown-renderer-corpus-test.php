<?php
/**
 * Markdown renderer corpus test (Work 59A, M14).
 *
 * bms_inline_markdown() used to apply bold and italic to the HTML it had
 * already built, so an underscore or asterisk in a link address, a link
 * title, a media link, or a bare URL became <em> or <strong> inside the
 * attribute, and the public link broke: [docs](https://example.com/a_b_c)
 * pointed at https://example.com/a<em>b</em>c.
 *
 * - Every case of the Markdown corpus (scripts/fixtures/markdown-corpus.php)
 *   must render byte-identical HTML to what 7afeee0 rendered
 *   (scripts/fixtures/markdown-corpus-html.json), apart from the cases named
 *   below as changed.
 * - The changed cases must render working links: each address, title, and
 *   bare-URL text exactly as written.
 * - Further inputs check links, media links, and bare URLs with underscores
 *   and asterisks, emphasis around and inside link labels, and code spans and
 *   images inside labels.
 *
 * Work 59C (L41): lists used to render flat and always from 1, so an
 * indented item showed as one more item of the list above it and
 * "3. Third" showed as 1.
 *
 * - The corpus cases with nested lists or numbered lists that do not start
 *   at 1 must render exactly as named below, and differently from 7afeee0.
 * - Further inputs check each nesting and numbering rule of
 *   bms_markdown_parse_list(): bulleted lists in bulleted lists, numbered in
 *   bulleted and the reverse, three levels and more, the indentation an item
 *   needs under "- ", "1. ", and "10. ", tabs, a numbered list's first number
 *   at the top and nested, a list right after a paragraph, and two lists
 *   separated by a blank line.
 * - Indented lines that are not under a list item must render as they did
 *   before (the HTML named below is what 7036ef3 rendered).
 *
 * Work 59C (M15): mdCleanUrl() in assets/editor.js, the editor's copy of
 * bms_clean_url(), took "https:/" for a host and a port, so the Visual and
 * Preview panes pointed every absolute http and https link at "#".
 *
 * - Node.js runs mdCleanUrl() from assets/editor.js over absolute http and
 *   https URLs, mailto:, javascript:, data: and other schemes, host:port,
 *   URLs that start with //, paths with ./ and ../, #anchors, relative and
 *   site paths, encoded paths, whitespace and control characters, non-ASCII
 *   URLs, and 6000 generated ones; each answer must equal bms_clean_url()'s.
 *   Needs the node command.
 *
 * Work 59D: a tel: address is a link, on the public page and in the panes.
 *
 * - bms_clean_url() and mdCleanUrl() keep tel: addresses, in any letter
 *   case, short numbers such as tel:911 included, and still point ./ and
 *   ../ addresses at #.
 * - The corpus case inline-tel renders its phone links, and its ./ and ../
 *   links still point at #.
 * - mdCleanUrl() agrees with bms_clean_url() on tel: addresses and on the
 *   generated URLs, which now include ones that start with tel:.
 *
 * Work 65A: what readers see in a post.
 *
 * - Item 1, line breaks: a paragraph line that ends in two or more spaces
 *   ends in a line break, as the editor writes a typed one. The corpus
 *   cases paragraph-lines and paragraph-breaks must render 7afeee0's HTML
 *   with their breaks, and further inputs check spaces and tabs, the last
 *   line, quotes, code in a quote, bold, code spans, links, images, raw
 *   images, bare links, and escaping; where a break falls inside a code
 *   span, an attribute, a title, or a link's text, it reads as a space, as
 *   before.
 * - Item 2, escaping: an image's alt text and title and a link's title show
 *   as written: & as &, not &amp;. The corpus case inline-escaping must
 *   render 7afeee0's HTML with each of them escaped once. Each field Work
 *   65A touches is checked with quotes, <, >, &, an entity typed as text,
 *   and javascript: and data: as text; javascript: and data: addresses
 *   still point nowhere.
 * - Item 4, parentheses: an address with balanced parentheses, nested up
 *   to 32 deep, is read whole in links, images, images inside links, and
 *   media links; one with a parenthesis left open, or nested deeper, ends
 *   at its first ")", as before. The corpus cases link-parentheses and
 *   inline-unsafe must render 7afeee0's HTML with each address whole and
 *   no ")" left over. Further inputs check titles, nesting, escaping, and
 *   javascript: and data: addresses, addresses of 50,000 characters and of
 *   20,000 pairs, and that where PCRE gives up, each address ends at its
 *   first ")". Node.js checks that MD_ADDRESS in assets/editor.js reads the
 *   same address as bms_markdown_address_pattern() from 6,000 generated
 *   inputs and from pairs 31 to 33 deep.
 *
 * BMS_MARKDOWN_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Needs no database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
$source = (string)getenv('BMS_MARKDOWN_TEST_SOURCE') ?: dirname(__DIR__);
require $source . '/_bonumark_stream/app/markdown.php';
require __DIR__ . '/fixtures/markdown-corpus.php';

$passed = 0;
$failed = 0;
function renderer_check(bool $condition, string $label): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo 'PASS ' . $label . "\n";
        return;
    }
    $failed++;
    echo 'FAIL ' . $label . "\n";
}

/** The links in an HTML fragment: [href or src, title or null, text, HTML inside]. */
function renderer_links(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
    libxml_clear_errors();
    $links = [];
    foreach (['a' => 'href', 'audio' => 'src', 'video' => 'src'] as $tag => $attribute) {
        foreach ($document->getElementsByTagName($tag) as $node) {
            $inner = '';
            foreach ($node->childNodes as $child) {
                $inner .= $document->saveHTML($child);
            }
            $links[] = [$node->getAttribute($attribute), $node->hasAttribute('title') ? $node->getAttribute('title') : null, $node->textContent, $inner];
        }
    }
    return $links;
}

// The corpus cases this work changes, and the links each must render.
$changed = [
    'inline-underscore-urls' => [
        ['https://example.com/setup_guide_v2', 'Setup_title', 'setup guide', 'setup guide'],
        ['https://example.com/a_b_c/', null, 'https://example.com/a_b_c/', 'https://example.com/a_b_c/'],
    ],
    // Work 59D: phone links are links; ./ and ../ still point at #.
    'inline-tel' => [
        ['tel:+15550100', null, 'the office', 'the office'],
        ['tel:911', null, 'emergency', 'emergency'],
        ['TEL:+1-555-0100;ext=12', null, 'the desk', 'the desk'],
        ['#', null, 'up a level', 'up a level'],
        ['#', null, 'next door', 'next door'],
    ],
];

// Work 65A: the corpus cases this Work changes, each as 7afeee0 rendered
// it with the pieces of its HTML named here replaced, from => to, in both
// modes.
$work65a = [
    // Item 1: a line that ends in two spaces ends in a line break.
    'paragraph-lines' => ['last line with two trailing spaces final line.' => "last line with two trailing spaces<br>\nfinal line."],
    'paragraph-breaks' => [
        'Break line one with <strong>bold across</strong> a break break line three' => "Break line one<br>\nwith <strong>bold<br>\nacross</strong> a break<br>\nbreak line three",
        'Quoted break next quoted line' => "Quoted break<br>\nnext quoted line",
    ],
    // Item 2: alt text and titles are escaped once.
    'inline-escaping' => [
        'alt="Tom &amp;amp; Jerry &quot;live&quot; &amp;lt;3"' => 'alt="Tom &amp; Jerry &quot;live&quot; &lt;3"',
        'title="Cats &amp;amp; &amp;lt;mice&amp;gt; &#039;n&#039; more"' => 'title="Cats &amp; &lt;mice&gt; &#039;n&#039; more"',
        'title="Q&amp;amp;A &amp;lt;draft&amp;gt; &#039;one&#039;"' => 'title="Q&amp;A &lt;draft&gt; &#039;one&#039;"',
        'alt="a &amp;amp;amp; b"' => 'alt="a &amp;amp; b"',
        'title="x &amp;gt; y"' => 'title="x &gt; y"',
    ],
    // Item 4: an address with balanced parentheses keeps its ")".
    'inline-unsafe' => ['<a href="#">script link</a>) stays safe' => '<a href="#">script link</a> stays safe'],
    'link-parentheses' => [
        '<a href="https://example.com/wiki/Foo_(bar">Foo page</a>)' => '<a href="https://example.com/wiki/Foo_(bar)">Foo page</a>',
        '<a href="https://example.com/a(b(c">nested</a>)d "Nested (title)")' => '<a href="https://example.com/a(b(c))d" title="Nested (title)">nested</a>',
        '<img src="https://example.com/chart_(2024" alt="Chart (2024)" loading="lazy" decoding="async">.png "Chart")' => '<img src="https://example.com/chart_(2024).png" alt="Chart (2024)" loading="lazy" decoding="async" title="Chart">',
        '<a href="https://example.com/maps_(world"><img src="https://example.com/map_(world" alt="Map" loading="lazy" decoding="async">.png)</a>)' => '<a href="https://example.com/maps_(world)"><img src="https://example.com/map_(world).png" alt="Map" loading="lazy" decoding="async"></a>',
        '<a href="https://example.com/notes_(draft">the notes</a>).)' => '<a href="https://example.com/notes_(draft)">the notes</a>.)',
    ],
];

$snapshot = json_decode((string)file_get_contents(__DIR__ . '/fixtures/markdown-corpus-html.json'), true);
$before = is_array($snapshot['cases'] ?? null) ? $snapshot['cases'] : [];
$runs = corpus_runs();
renderer_check(count($runs) > 30 && count($before) === count($runs), 'The 7afeee0 rendering of every corpus case is on file (' . count($before) . ' of ' . count($runs) . ')');

$lists = corpus_lists();
$same = [];
$different = [];
foreach ($runs as $run) {
    $id = $run['id'];
    $now = ['public' => bms_markdown_to_html($run['markdown']), 'plain' => bms_markdown_to_html($run['markdown'], false)];
    if (isset($lists[$id])) {
        // The cases Work 59C changes, and the lists each must render between
        // the Alpha and Omega paragraphs, with and without the first H1.
        $expected = '<p>' . CORPUS_ALPHA . '</p>' . "\n" . $lists[$id] . "\n" . '<p>' . CORPUS_OMEGA . '</p>';
        renderer_check($now['public'] === $expected && $now['plain'] === $expected, 'Corpus case ' . $id . ' renders its lists nested and numbered as written' . ($now['public'] === $expected ? '' : ' (' . json_encode($now['public'], JSON_UNESCAPED_SLASHES) . ')'));
        renderer_check(($before[$id]['public'] ?? null) !== null && $before[$id]['public'] !== $now['public'], 'Corpus case ' . $id . ' rendered its lists flat or from 1 at 7afeee0 and renders differently now');
        continue;
    }
    if (isset($work65a[$id])) {
        foreach (['public', 'plain'] as $mode) {
            $was = (string)($before[$id][$mode] ?? '');
            $found = array_filter(array_keys($work65a[$id]), static fn(string $from): bool => substr_count($was, $from) === 1);
            $expected = strtr($was, $work65a[$id]);
            renderer_check(count($found) === count($work65a[$id]) && $now[$mode] === $expected, 'Corpus case ' . $id . ' (' . $mode . ') renders as at 7afeee0, but for what Work 65A changes' . ($now[$mode] === $expected ? '' : ' (' . json_encode($now[$mode], JSON_UNESCAPED_SLASHES) . ')'));
        }
        continue;
    }
    if (isset($changed[$id])) {
        foreach (['public', 'plain'] as $mode) {
            renderer_check(renderer_links($now[$mode]) === $changed[$id], 'Corpus case ' . $id . ' (' . $mode . ') renders working links: ' . json_encode(renderer_links($now[$mode]), JSON_UNESCAPED_SLASHES));
        }
        renderer_check(($before[$id]['public'] ?? null) !== null && $before[$id]['public'] !== $now['public'], 'Corpus case ' . $id . ' rendered broken links at 7afeee0 and renders differently now');
        continue;
    }
    if (($before[$id] ?? null) === $now) {
        $same[] = $id;
    } else {
        $different[] = $id;
    }
}
renderer_check($different === [] && $same !== [], 'Every other corpus case renders byte-identical HTML to 7afeee0, with and without the first H1 (' . count($same) . ' cases' . ($different === [] ? '' : '; different: ' . implode(', ', $different)) . ')');

// Further inputs: [Markdown, the links it must render].
$inputs = [
    'An address with underscores' => ['[docs](https://example.com/a_b_c)', [['https://example.com/a_b_c', null, 'docs', 'docs']]],
    'An address with asterisks' => ['[stars](https://example.com/*x*/**y**)', [['https://example.com/*x*/**y**', null, 'stars', 'stars']]],
    'A title with underscores and asterisks' => ['[t](/x "a_b_c *d* __e__")', [['/x', 'a_b_c *d* __e__', 't', 't']]],
    'An audio link with underscores' => ['[Episode](/media/my_episode_1.mp3)', [['/media/my_episode_1.mp3', null, '', '']]],
    'A video link with underscores' => ['[Clip](/media/a_clip_v2.mp4 "Clip_title")', [['/media/a_clip_v2.mp4', null, '', '']]],
    'A bare URL with underscores before a full stop' => ['See https://example.com/a_b_c.', [['https://example.com/a_b_c', null, 'https://example.com/a_b_c', 'https://example.com/a_b_c']]],
    'A bare URL with asterisks' => ['See https://example.com/*a*b and more', [['https://example.com/*a*b', null, 'https://example.com/*a*b', 'https://example.com/*a*b']]],
    'Bold and italic in a label' => ['[**bold** and _em_ label](/a_b)', [['/a_b', null, 'bold and em label', '<strong>bold</strong> and <em>em</em> label']]],
    'A code span and an image in a label' => ['[`a_b_c` ![x_y](/i_j.png)](https://example.com/c_d)', [['https://example.com/c_d', null, 'a_b_c ', '<code>a_b_c</code> <img src="/i_j.png" alt="x_y" loading="lazy" decoding="async">']]],
];
foreach ($inputs as $label => [$markdown, $links]) {
    $html = bms_inline_markdown($markdown);
    renderer_check(renderer_links($html) === $links, $label . ' renders as written (' . $html . ')');
}

// Emphasis outside links still works, around a link too.
$emphasis = [
    '_see [docs](https://example.com/a_b)_' => '<em>see <a href="https://example.com/a_b">docs</a></em>',
    '**read https://example.com/a_b_c now**' => '<strong>read <a href="https://example.com/a_b_c">https://example.com/a_b_c</a> now</strong>',
    'snake_case and https://example.com/a_b' => 'snake_case and <a href="https://example.com/a_b">https://example.com/a_b</a>',
    '**bold** and _em_' => '<strong>bold</strong> and <em>em</em>',
];
foreach ($emphasis as $markdown => $expected) {
    $html = bms_inline_markdown($markdown);
    renderer_check($html === $expected, 'Emphasis renders around links: ' . $markdown . ' (' . $html . ')');
}

// Work 59C (L41): nested lists and list numbers. [Markdown, the HTML it must render.]
$nesting = [
    'A bulleted list in a bulleted list' => ["- a\n  - b\n- c", '<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>'],
    'A numbered list in a bulleted list' => ["- a\n  1. b\n  2. c", '<ul><li>a<ol><li>b</li><li>c</li></ol></li></ul>'],
    'A bulleted list in a numbered list' => ["1. a\n   - b\n2. c", '<ol><li>a<ul><li>b</li></ul></li><li>c</li></ol>'],
    'A numbered list in a numbered list' => ["1. a\n   1. b\n2. c", '<ol><li>a<ol><li>b</li></ol></li><li>c</li></ol>'],
    'Three levels, mixed' => ["- a\n  1. b\n     - c\n- d", '<ul><li>a<ol><li>b<ul><li>c</li></ul></li></ol></li><li>d</li></ul>'],
    'Six levels' => ["- 1\n  - 2\n    - 3\n      - 4\n        - 5\n          - 6", '<ul><li>1<ul><li>2<ul><li>3<ul><li>4<ul><li>5<ul><li>6</li></ul></li></ul></li></ul></li></ul></li></ul></li></ul>'],
    'Under "1. " an item needs three spaces' => ["1. a\n   - b", '<ol><li>a<ul><li>b</li></ul></li></ol>'],
    'Under "10. " an item needs four spaces' => ["10. a\n    - b", '<ol start="10"><li>a<ul><li>b</li></ul></li></ol>'],
    'Three spaces under "10. " make a sibling' => ["10. a\n   11. b", '<ol start="10"><li>a</li><li>b</li></ol>'],
    'A tab reaches the text of "1. "' => ["1. a\n\t- b", '<ol><li>a<ul><li>b</li></ul></li></ol>'],
    'A tab after the marker' => ["-\ta\n    - b\n  - c", '<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>'],
    'More indentation nests under the same item' => ["- a\n      - b\n  - c", '<ul><li>a<ul><li>b</li><li>c</li></ul></li></ul>'],
    'Less indentation goes to the nearest item it reaches' => ["- a\n  - b\n    - c\n   - d\n- e", '<ul><li>a<ul><li>b<ul><li>c</li></ul></li><li>d</li></ul></li><li>e</li></ul>'],
    'Another kind under an item starts a list there' => ["- a\n  1. b\n  - c", '<ul><li>a<ol><li>b</li></ol><ul><li>c</li></ul></li></ul>'],
    'Another kind in the outermost list ends it' => ["- a\n  - b\n1. c", '<ul><li>a<ul><li>b</li></ul></li></ul>' . "\n" . '<ol><li>c</li></ol>'],
    '-, *, and + are one kind' => ["- a\n  * b\n  + c", '<ul><li>a<ul><li>b</li><li>c</li></ul></li></ul>'],
    'A numbered list starts at its first number' => ["3. a\n4. b", '<ol start="3"><li>a</li><li>b</li></ol>'],
    'A nested numbered list starts at its first number' => ["1. a\n   5. b\n   6. c\n2. d", '<ol><li>a<ol start="5"><li>b</li><li>c</li></ol></li><li>d</li></ol>'],
    'Later numbers are not used' => ["2. a\n9. b\n1. c", '<ol start="2"><li>a</li><li>b</li><li>c</li></ol>'],
    'Leading zeros, and zero' => ["007. a\n\n0. b\n\n000. c", '<ol start="7"><li>a</li></ol>' . "\n" . '<ol start="0"><li>b</li></ol>' . "\n" . '<ol start="0"><li>c</li></ol>'],
    'A list right after a paragraph' => ["Para\n- a\n  - b", '<p>Para</p>' . "\n" . '<ul><li>a<ul><li>b</li></ul></li></ul>'],
    'Two lists separated by a blank line' => ["- a\n  - b\n\n  - c", '<ul><li>a<ul><li>b</li></ul></li></ul>' . "\n" . '<ul><li>c</li></ul>'],
    'A numbered list after a blank line starts at its own number' => ["1. a\n2. b\n\n3. c", '<ol><li>a</li><li>b</li></ol>' . "\n" . '<ol start="3"><li>c</li></ol>'],
    'Inline Markdown in nested items' => ["- **a**\n  - [b](/x_y \"T\")", '<ul><li><strong>a</strong><ul><li><a href="/x_y" title="T">b</a></li></ul></li></ul>'],
    'A nested list in a quote' => ["> 2. a\n>    - b", '<blockquote><ol start="2"><li>a<ul><li>b</li></ul></li></ol></blockquote>'],
];
foreach ($nesting as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}

// Indented lines that are not under a list item render as they did at 7036ef3.
$asBefore = [
    'An indented item with no list above' => ["Para\n\n    - indented item", '<p>Para</p>' . "\n" . '<ul><li>indented item</li></ul>'],
    'An indented first item, then one at the margin' => ["   - a\n- b", '<ul><li>a</li><li>b</li></ul>'],
    'Two spaces under "1. " are not enough' => ["1. a\n  - b", '<ol><li>a</li></ol>' . "\n" . '<ul><li>b</li></ul>'],
    'An item indented less than a wide marker\'s text' => ["-     wide\n  - x", '<ul><li>wide</li><li>x</li></ul>'],
    'An indented line that is not an item ends the list' => ["- a\n  not an item", '<ul><li>a</li></ul>' . "\n" . '<p>not an item</p>'],
    'An indented line in a paragraph' => ["Para\n    indented line", '<p>Para indented line</p>'],
    'An indented paragraph' => ["    Indented paragraph", '<p>Indented paragraph</p>'],
    'A marker with no space is not an item' => ["-a\n1.b", '<p>-a 1.b</p>'],
];
foreach ($asBefore as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, $label . ' renders as before (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}

// Work 65A, item 1: line breaks. [Markdown, the HTML it must render.]
$breaks = [
    'Two spaces end a line in a break' => ["a  \nb", "<p>a<br>\nb</p>"],
    'More spaces end a line in one break' => ["a     \nb", "<p>a<br>\nb</p>"],
    'Spaces after a tab end a line in a break' => ["a\t  \nb", "<p>a<br>\nb</p>"],
    'One space does not' => ["a \nb", '<p>a b</p>'],
    'A tab does not' => ["a\t\nb", '<p>a b</p>'],
    'Spaces before a tab do not' => ["a  \t\nb", '<p>a b</p>'],
    'A backslash does not, and shows' => ["a\\\nb", '<p>a\\ b</p>'],
    'Each line of a paragraph can end in a break' => ["a  \nb  \nc\nd", "<p>a<br>\nb<br>\nc d</p>"],
    'The last line of a paragraph does not' => ["a  \n\nb", "<p>a</p>\n<p>b</p>"],
    'The last line of a body does not' => ['a  ', '<p>a</p>'],
    'A line before a heading is the last of its paragraph' => ["a  \n## H", "<p>a</p>\n" . '<h2 id="h">H</h2>'],
    'A line before a list is the last of its paragraph' => ["a  \n- b", "<p>a</p>\n<ul><li>b</li></ul>"],
    'The next line keeps its words, not its indentation' => ["a  \n    b", "<p>a<br>\nb</p>"],
    'A heading is one line' => ['## Head  ', '<h2 id="head">Head</h2>'],
    'A list item is one line' => ["- a  \n- b", '<ul><li>a</li><li>b</li></ul>'],
    'A table cell is one line' => ["| a  | b  |\n| --- | --- |\n| c  | d  |", '<div class="markdown-table-wrap"><table><thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>c</td><td>d</td></tr></tbody></table></div>'],
    'A break in a quote' => ["> a  \n> b", "<blockquote><p>a<br>\nb</p></blockquote>"],
    'A break in a nested quote' => ["> > a  \n> > b", "<blockquote><blockquote><p>a<br>\nb</p></blockquote></blockquote>"],
    'A code line in a quote still loses its trailing spaces' => ["> ```\n> code  \n> more\t\n> ```", '<blockquote><pre><code>code' . "\n" . 'more</code></pre></blockquote>'],
    'A code line outside a quote keeps them' => ["```\ncode  \n```", "<pre><code>code  </code></pre>"],
    'A break inside bold' => ["**a  \nb**", "<p><strong>a<br>\nb</strong></p>"],
    'A break inside italic' => ["_a  \nb_", "<p><em>a<br>\nb</em></p>"],
    'A break inside a code span is a space' => ["`a  \nb`", '<p><code>a b</code></p>'],
    'A break inside a link\'s text is a space' => ["[a  \nb](https://example.com/x)", '<p><a href="https://example.com/x">a b</a></p>'],
    'A break inside a link\'s title is a space' => ["[a](https://example.com/x \"t  \nu\")", '<p><a href="https://example.com/x" title="t u">a</a></p>'],
    'A break inside an image\'s alt text and title is a space' => ["![a  \nb](/i.png \"t  \nu\")", '<p><img src="/i.png" alt="a b" loading="lazy" decoding="async" title="t u"></p>'],
    'A break inside a raw image is a space' => ["<img src=\"/i.png\"  \nalt=\"a  \nb\">", '<p><img src="/i.png" alt="a b" loading="lazy" decoding="async"></p>'],
    'A bare link ends before a break' => ["See https://example.com/x  \nnext", "<p>See <a href=\"https://example.com/x\">https://example.com/x</a><br>\nnext</p>"],
    'Text around a break is escaped once' => ["5 < 6 &  \n<b>x</b> \"q\"", "<p>5 &lt; 6 &amp;<br>\n&lt;b&gt;x&lt;/b&gt; \"q\"</p>"],
    'A non-breaking space counts as a space' => ["a\u{00A0}\u{00A0}\nb", "<p>a<br>\nb</p>"],
];
foreach ($breaks as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Line breaks: ' . $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}

// Work 65A: each field this Work touches, with quotes, <, >, &, an entity
// typed as text, and javascript: and data: written as text, must show the
// value as written: escaped exactly once. [field => [Markdown with {v} for
// the value, the HTML it must render with {v} for the escaped value, the
// characters the field cannot hold]]
$escape = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
$fields = [
    'An image\'s alt text' => ['![{v}](https://example.com/i.png)', '<p><img src="https://example.com/i.png" alt="{v}" loading="lazy" decoding="async"></p>', ']'],
    'An image\'s title' => ['![i](https://example.com/i.png "{v}")', '<p><img src="https://example.com/i.png" alt="i" loading="lazy" decoding="async" title="{v}"></p>', '"'],
    'A link\'s title' => ['[l](https://example.com/ "{v}")', '<p><a href="https://example.com/" title="{v}">l</a></p>', '"'],
    'Text before a line break' => ["{v}  \nnext", "<p>{v}<br>\nnext</p>", ''],
];
$values = ['Tom & Jerry', '"double"', "'single'", '<b>bold</b>', 'a > b < c', '&amp; typed', '&lt;tag&gt;', 'javascript:alert(1)', 'data:text/html;base64,PHNjcmlwdD4='];
foreach ($fields as $field => [$markdown, $expected, $cannot]) {
    $wrong = [];
    $count = 0;
    foreach ($values as $value) {
        if ($cannot !== '' && strpbrk($value, $cannot) !== false) {
            continue;
        }
        $count++;
        $html = bms_markdown_to_html(str_replace('{v}', $value, $markdown), false);
        // Element content keeps quotes as written; attributes escape them.
        $shown = str_starts_with($field, 'Text') ? htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8') : $escape($value);
        if ($html !== str_replace('{v}', $shown, $expected)) {
            $wrong[] = $value . ' => ' . $html;
        }
    }
    renderer_check($wrong === [] && $count >= 6, 'Escaped once: ' . $field . ' shows each of ' . $count . ' values as written' . ($wrong === [] ? '' : ' (' . json_encode($wrong, JSON_UNESCAPED_SLASHES) . ')'));
}
// A raw image's attributes are HTML: an entity there is the character it
// names, and the value is escaped once.
foreach ([
    'alt="Tom & Jerry" title="it\'s"' => 'alt="Tom &amp; Jerry" loading="lazy" decoding="async" title="it&#039;s"',
    'alt="Tom &amp; Jerry &lt;b&gt;" title="&quot;q&quot;"' => 'alt="Tom &amp; Jerry &lt;b&gt;" loading="lazy" decoding="async" title="&quot;q&quot;"',
    'alt="javascript:alert(1)" title="data:text/html,x"' => 'alt="javascript:alert(1)" loading="lazy" decoding="async" title="data:text/html,x"',
] as $attributes => $expected) {
    $html = bms_markdown_to_html('<img src="https://example.com/i.png" ' . $attributes . '>', false);
    $expected = '<p><img src="https://example.com/i.png" ' . $expected . '></p>';
    renderer_check($html === $expected, 'Escaped once: a raw image with ' . $attributes . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}
// javascript: and data: addresses still point nowhere, and their alt text
// and titles are escaped once.
foreach ([
    ['[a & b](javascript:alert "T & <t>")', '<p><a href="#" title="T &amp; &lt;t&gt;">a &amp; b</a></p>'],
    ['[a & b](data:text/html;base64,PHNjcmlwdD4= "T & <t>")', '<p><a href="#" title="T &amp; &lt;t&gt;">a &amp; b</a></p>'],
    ['![a & b](javascript:alert "T & <t>")', '<p></p>'],
    ['![a & b](data:image/svg+xml;base64,PHN2Zz4= "T & <t>")', '<p></p>'],
    ['<img src="javascript:alert(1)" alt="a & b">', '<p></p>'],
    ['<img src="data:image/png;base64,AAAA" alt="a & b">', '<p></p>'],
] as [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Escaped once: ' . $markdown . ' points nowhere (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}

// Work 65A, item 4: an address with balanced parentheses, nested up to 32
// deep, is read whole, as CommonMark reads it, in links, images, images
// inside links, and media links. One with a parenthesis left open, or
// nested deeper, ends at its first ")", as before. [Markdown, the HTML it
// must render.]
$deep = static fn(int $depth): string => str_repeat('(', $depth) . 'x' . str_repeat(')', $depth);
$parens = [
    'A link' => ['[Foo](https://example.com/wiki/Foo_(bar))', '<p><a href="https://example.com/wiki/Foo_(bar)">Foo</a></p>'],
    'A link with a title' => ['[t](https://example.com/a_(b) "T (t)")', '<p><a href="https://example.com/a_(b)" title="T (t)">t</a></p>'],
    'Nested pairs' => ['[n](https://example.com/a(b(c))d)', '<p><a href="https://example.com/a(b(c))d">n</a></p>'],
    'Pairs side by side' => ['[p](https://example.com/(a)(b)c)', '<p><a href="https://example.com/(a)(b)c">p</a></p>'],
    'An empty pair' => ['[e](https://example.com/a())', '<p><a href="https://example.com/a()">e</a></p>'],
    'An image' => ['![Img](/media/a_(1).png)', '<p><img src="/media/a_(1).png" alt="Img" loading="lazy" decoding="async"></p>'],
    'An image with a title' => ['![Img](/media/a_(1).png "T (t)")', '<p><img src="/media/a_(1).png" alt="Img" loading="lazy" decoding="async" title="T (t)"></p>'],
    'An image inside a link' => ['[![Img](/media/a_(1).png)](https://example.com/b_(2))', '<p><a href="https://example.com/b_(2)"><img src="/media/a_(1).png" alt="Img" loading="lazy" decoding="async"></a></p>'],
    'An audio link' => ['[Episode](/media/show_(1).mp3)', '<p><audio controls preload="metadata" src="/media/show_(1).mp3"></audio></p>'],
    'Two links on a line' => ['[a](/x_(1)) and [b](/y_(2))', '<p><a href="/x_(1)">a</a> and <a href="/y_(2)">b</a></p>'],
    'A link inside parentheses' => ['(see [docs](https://example.com/a_(b)))', '<p>(see <a href="https://example.com/a_(b)">docs</a>)</p>'],
    'A link inside parentheses, its address plain' => ['(see [docs](https://example.com/))', '<p>(see <a href="https://example.com/">docs</a>)</p>'],
    'A parenthesis left open ends at the first )' => ['[open](https://example.com/a(b) more', '<p><a href="https://example.com/a(b">open</a> more</p>'],
    'An image with a parenthesis left open ends at the first )' => ['![open](/media/a(b.png) more', '<p><img src="/media/a(b.png" alt="open" loading="lazy" decoding="async"> more</p>'],
    'Pairs 32 deep are read whole' => ['[d](/' . $deep(32) . ')', '<p><a href="/' . $deep(32) . '">d</a></p>'],
    'Pairs 33 deep end at the first )' => ['[d](/' . $deep(33) . ')', '<p><a href="/' . str_repeat('(', 33) . 'x">d</a>' . str_repeat(')', 33) . '</p>'],
    'A space still ends an address' => ['[a](/x (y))', '<p>[a](/x (y))</p>'],
    'An empty address is no link' => ['[a]()', '<p>[a]()</p>'],
    'A javascript: address with a pair points nowhere, and leaves no )' => ['[x](javascript:alert(1)) after', '<p><a href="#">x</a> after</p>'],
    'A javascript: image with a pair is left out whole' => ['![x](javascript:alert(1)) after', '<p> after</p>'],
    'A data: address with a pair points nowhere' => ['[x](data:text/html,(x)) after', '<p><a href="#">x</a> after</p>'],
    'Escaped once: quotes and & in an address with a pair' => ['[a](https://example.com/a_(b)?q="x"&r=1 "t")', '<p><a href="https://example.com/a_(b)?q=&quot;x&quot;&amp;r=1" title="t">a</a></p>'],
    'Escaped once: < and > in an address with a pair' => ['[a](https://example.com/a_(<b>))', '<p><a href="https://example.com/a_(&lt;b&gt;)">a</a></p>'],
    'Escaped once: an entity typed in an address with a pair shows as typed' => ['![a](https://example.com/a_(&amp;).png)', '<p><img src="https://example.com/a_(&amp;amp;).png" alt="a" loading="lazy" decoding="async"></p>'],
    'Emphasis characters in an address with a pair' => ['[u](https://example.com/a_(b_c)*d*)', '<p><a href="https://example.com/a_(b_c)*d*">u</a></p>'],
];
foreach ($parens as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Parentheses: ' . $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}
// Long addresses, with and without pairs, are read whole: the address is
// read in runs, not one character at a time.
$long = 'https://example.com/' . str_repeat('a', 50000) . '_(b)';
$pairs = 'https://example.com/' . str_repeat('(x)', 20000);
$html = bms_markdown_to_html('[a](' . $long . ') and ![i](' . $pairs . ') and [c](https://example.com/c_(d))', false);
renderer_check($html === '<p><a href="' . $long . '">a</a> and <img src="' . $pairs . '" alt="i" loading="lazy" decoding="async"> and <a href="https://example.com/c_(d)">c</a></p>', 'Parentheses: a 50,000-character address and one with 20,000 pairs are read whole, and the link after them too');
// Where PCRE gives up on an address, the text is read as before: each
// address ends at its first ")".
$markdown = '[a](https://example.com/' . str_repeat('(x)', 400) . ') and ![i](/m/' . str_repeat('(y)', 400) . '.png) end';
$limit = ini_get('pcre.backtrack_limit');
ini_set('pcre.backtrack_limit', '100');
$html = bms_markdown_to_html($markdown, false);
ini_set('pcre.backtrack_limit', (string)$limit);
renderer_check($html === '<p><a href="https://example.com/(x">a</a>' . str_repeat('(x)', 399) . ') and <img src="/m/(y" alt="i" loading="lazy" decoding="async">' . str_repeat('(y)', 399) . '.png) end</p>', 'Parentheses: where PCRE gives up, each address ends at its first ")", as before');

// Work 59C (M15): the editor's copy of bms_clean_url(), mdCleanUrl() in
// assets/editor.js, must answer as the server does for every URL.

/** mdCleanUrl() of an editor.js for each URL, run by Node.js: the results, or the error. */
function renderer_editor_clean_urls(string $editor, array $urls): array
{
    $script = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const input = JSON.parse(fs.readFileSync(0, 'utf8'));
        const source = fs.readFileSync(input.editor, 'utf8');
        const from = source.indexOf('  // bms_clean_url(): where a link or an image may point.');
        const to = source.indexOf('  // bms_media_type_from_url()', from);
        const trim = source.match(/\n  function mdTrim\(value\) \{\n[\s\S]*?\n  \}\n/);
        if (from === -1 || to === -1 || !trim) { throw new Error('mdCleanUrl() or mdTrim() is missing from ' + input.editor); }
        const context = {};
        vm.runInNewContext(trim[0] + source.slice(from, to) + '\nthis.clean = mdCleanUrl;', context);
        process.stdout.write(JSON.stringify(input.urls.map((url) => context.clean(url))));
        JS;
    try {
        $run = bts_capture(['node', '-e', $script], json_encode(['editor' => $editor, 'urls' => $urls], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 120);
    } catch (RuntimeException $e) {
        return ['error' => 'Node.js did not start'];
    }
    $output = $run['stdout'];
    $errors = $run['stderr'];
    $status = $run['status'];
    $results = json_decode($output, true);
    if ($status !== 0 || !is_array($results) || count($results) !== count($urls)) {
        return ['error' => 'Node.js exited with ' . $status . ': ' . trim($errors)];
    }
    return ['results' => $results];
}

/**
 * The address MD_ADDRESS in an editor.js reads at the start of each input,
 * run by Node.js: for each input the address read, or null, or the error.
 */
function renderer_editor_addresses(string $editor, array $inputs): array
{
    $script = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const input = JSON.parse(fs.readFileSync(0, 'utf8'));
        const source = fs.readFileSync(input.editor, 'utf8');
        const found = source.match(/\n  const MD_ADDRESS = \(function \(\) \{\n[\s\S]*?\n  \}\)\(\);\n/);
        if (!found) { throw new Error('MD_ADDRESS is missing from ' + input.editor); }
        const context = {};
        vm.runInNewContext(found[0] + '\nthis.address = MD_ADDRESS;', context);
        const pattern = new RegExp('^(?:' + context.address + ')');
        process.stdout.write(JSON.stringify(input.inputs.map((value) => { const match = pattern.exec(value); return match ? match[0] : null; })));
        JS;
    try {
        $run = bts_capture(['node', '-e', $script], json_encode(['editor' => $editor, 'inputs' => $inputs], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 120);
    } catch (RuntimeException $e) {
        return ['error' => 'Node.js did not start'];
    }
    $results = json_decode($run['stdout'], true);
    if ($run['status'] !== 0 || !is_array($results) || count($results) !== count($inputs)) {
        return ['error' => 'Node.js exited with ' . $run['status'] . ': ' . trim($run['stderr'])];
    }
    return ['results' => $results];
}

$urlCases = [
    'absolute http and https URLs' => ['https://example.com', 'https://example.com/', 'http://example.com/a_b_c/?x=1&y=2#frag', 'HTTPS://EXAMPLE.COM/Path',
        'https://example.com:8080/path', 'https://user:pass@example.com/', 'https://[::1]:8080/x', 'https://example.com/a(b)', 'https://exa mple.com/a b',
        'https:/one-slash', 'https:', 'http:///three-slashes', 'https://example.com:99999/', 'https://example.com:abc/', 'https://h:1234' . "\u{00E9}" . '/'],
    'mailto: URLs' => ['mailto:owner@example.com', 'MAILTO:Owner@Example.com', 'mailto:', 'mailto:/path', 'mailto:123', 'mailto:12345678', 'mailto:///x'],
    'javascript: URLs' => ['javascript:alert(1)', 'JavaScript:alert(1)', '  javascript:alert(1)', "java\tscript:alert(1)", 'jav%61script:alert(1)', 'javascript&#58;alert(1)'],
    'data: URLs' => ['data:text/html,<script>alert(1)</script>', 'data:image/png;base64,iVBORw0KGgo=', 'DATA:text/plain,x'],
    'other schemes' => ['ftp://example.com/file', 'file:///etc/passwd', 'tel:+15555550100', 'vbscript:msgbox(1)', 'about:blank', '1abc:def'],
    'tel: URLs' => ['tel:+15550100', 'TEL:+1-555-0100;ext=12', 'Tel:5550100', 'tel:911', 'tel:555', 'tel:65535', 'tel:', 'tel:%2B15550100', 'tel://5550100', ' tel:+15550100 ',
        "tel:+1555\n0100", "tel:+1555\0", 'tele:123', 'xtel:123', 'tel+15550100', 'tel:../x', 'tel:./x'],
    'host:port' => ['localhost:8080', 'example.com:80/path', 'a.com:80', 'http:80', 'https:443/path', 'foo:12345', 'foo:123456', 'foo:99999', 'foo:0', ':80'],
    'URLs that start with //' => ['//example.com', '//example.com/path', '///path', '\\\\example.com'],
    'paths with ./ and ../' => ['../secret', './local', '..', '.', 'a/../b', 'a/..', '/x/../y', '/../x', 'a/b/../../c', '.../x', 'a/...', '?/../x', 'a?b=/../c'],
    '#anchors' => ['#top', '#section-2', '#a:b.c_d', '#', '#bad anchor', '#bad<tag>', '#/path'],
    'relative and site paths' => ['about', 'about/', 'page.html', 'page?x=1&y=2', 'page#frag', 'www.example.com', '/stream/', '/media/a b.png', '/media/clip.mp4',
        '~user', '_under', '-dash', 'a+b=c', '?query', 'path with space'],
    'encoded paths' => ['%2e%2e/secret', '%2E%2E%2Fsecret', 'a/%2e%2e/b', '.%2e/x', '%2e/x', '/a%2F..%2Fb', '%2F%2Fexample.com', 'caf%C3%A9', 'a%20b', '%FF', '%', '%G1',
        'a%3A./b', 'x%3A//host/./y', '/x:99999/..%0A', '/foo:80?a=/../'],
    'spaces, backslashes, and control characters' => ['', '   ', '  https://example.com  ', "https://example.com\n", "a\nb", "a\rb", "a\0b", "\0",
        'https:\\\\example.com\\path', '\\path', "\t/tabbed", "https://example.com/\u{00A0}"],
    'non-ASCII URLs' => ["https://\u{4F8B}\u{3048}.jp/\u{30D1}\u{30B9}", "https://example.com/\u{00E9}", "\u{00E9}", "/\u{00E9}", "\u{00E9}:80", "mailto:j\u{00F6}ran@example.com", "\u{1F642}"],
];

// Generated URLs, the same on every run: a scheme-like start, an
// authority-like middle, and a path-like end, and runs of short pieces.
mt_srand(5915);
$pick = static fn(array $list): string => $list[mt_rand(0, count($list) - 1)];
$starts = ['http://', 'https://', 'HTTP://', 'mailto:', 'tel:', 'TEL:', 'file://', 'file:///', 'x:', 'a b:', '/', '', 'http:', 'https:/', 'http:///', '%2F%2F', 'http%3A//', 'javascript:', ' https://', 'https:\\\\'];
$middles = ['', 'example.com', 'user@example.com', 'user:pw@example.com', '@', ':', 'h:', 'h:80', 'h:0', 'h:65535', 'h:65536', 'h:99999', 'h:123456', 'h:-1', 'h:+1', 'h: 1', 'h:1a', 'h:a',
    '[::1]', '[::1]:80', '[::1', '[x]:', "\u{00E9}.com", "h:1\u{00E9}", "h:1234\u{00E9}", 'a:b@c:d', 'h:%31'];
$ends = ['', '/', '/a', '/../x', '/./x', '/a/..', '/a/../b', '?q=1', '?/../x', '#f', '#/../x', '/a?b#c', '/%2e%2e/x', '/..%0A', "/..\n", '/a b', "/\u{00E9}", '/:80', '//x', '/%3A80'];
$pieces = ['http', 'https', 'mailto', 'javascript', 'file', 'x', 'a', 'localhost', 'example.com', '://', ':', '/', '//', '..', '.', '../', './', '%2e', '%2F', '%3A', '%0A', '%00', '%FF', '%',
    '?', '#', '@', '[', ']', '80', '65536', '123456', '0', '-1', ' ', "\t", "\n", "\0", '\\', '~', '_', '+', '=', '&', ';', '(', ')', '<', "\u{00E9}", "\u{65E5}"];
$generated = [];
for ($i = 0; $i < 3000; $i++) {
    $generated[] = $pick($starts) . $pick($middles) . $pick($ends) . (mt_rand(0, 3) === 0 ? $pick($ends) : '');
    $url = '';
    for ($j = mt_rand(1, 7); $j > 0; $j--) {
        $url .= $pick($pieces);
    }
    $generated[] = $url;
}
$urlCases[count($generated) . ' generated URLs'] = $generated;

// Work 59D: where each address must point, on the server and in the editor.
$pointed = [
    'tel:+15550100' => 'tel:+15550100', 'TEL:+1-555-0100;ext=12' => 'TEL:+1-555-0100;ext=12', 'tel:911' => 'tel:911', 'tel:555' => 'tel:555',
    ' tel:+15550100 ' => 'tel:+15550100', "tel:+1555\n0100" => '#', 'tele:123' => '#', 'mailto:owner@example.com' => 'mailto:owner@example.com',
    './x' => '#', '../x' => '#', 'a/../b' => '#', '//example.com' => '#', 'javascript:alert(1)' => '#',
];
$urlCases['addresses with a known answer'] = array_keys($pointed);

$allUrls = array_merge(...array_values($urlCases));
$editorRun = renderer_editor_clean_urls($source . '/assets/editor.js', $allUrls);
renderer_check(isset($editorRun['results']), 'Node.js runs mdCleanUrl() from assets/editor.js' . (isset($editorRun['error']) ? ' (' . $editorRun['error'] . ')' : ''));
$editorResults = $editorRun['results'] ?? [];
$at = 0;
foreach ($urlCases as $group => $urls) {
    $differences = [];
    foreach ($urls as $url) {
        $server = bms_clean_url($url);
        $editor = $editorResults[$at++] ?? null;
        if ($editor !== $server) {
            $differences[] = json_encode($url, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': server ' . json_encode($server, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                . ', editor ' . json_encode($editor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
    }
    renderer_check($editorResults !== [] && $differences === [], 'mdCleanUrl() and bms_clean_url() agree on ' . $group . ' (' . (count($urls) - count($differences)) . ' of ' . count($urls)
        . ($differences === [] ? '' : '; ' . implode('; ', array_slice($differences, 0, 6)) . (count($differences) > 6 ? '; and ' . (count($differences) - 6) . ' more' : '')) . ')');
}

$serverPointed = [];
$editorPointed = [];
$at = count($allUrls) - count($pointed);
foreach (array_keys($pointed) as $url) {
    $serverPointed[$url] = bms_clean_url($url);
    $editorPointed[$url] = $editorResults[$at++] ?? null;
}
renderer_check($serverPointed === $pointed, 'bms_clean_url() keeps tel: addresses and points ./ and ../ at #' . ($serverPointed === $pointed ? '' : ' (' . json_encode(array_diff_assoc($serverPointed, $pointed), JSON_UNESCAPED_SLASHES) . ')'));
renderer_check($editorPointed === $pointed, 'mdCleanUrl() keeps tel: addresses and points ./ and ../ at #' . ($editorPointed === $pointed ? '' : ' (' . json_encode(array_diff_assoc(array_map('strval', $editorPointed), $pointed), JSON_UNESCAPED_SLASHES) . ')'));

// Work 65A, item 4: the editor reads an address as the server does.
// MD_ADDRESS in assets/editor.js and bms_markdown_address_pattern() must
// read the same address at the start of each input: generated strings of
// parentheses, white space, quotes, <, &, brackets, and other characters,
// and pairs nested 31 to 33 deep.
mt_srand(6504);
$pieces = ['a', 'b', '/', '_', '.', '(', '(', ')', ')', '()', '(x)', ' ', "\t", "\n", "\r", "\x0B", "\f", '"', "'", '<', '>', '&', '&amp;', '[', ']', '!', '*', '\\', '%28', "\u{00E9}", "\u{00A0}", "\u{0085}", "\u{1F642}"];
$inputs = [];
for ($i = 0; $i < 6000; $i++) {
    $value = '';
    for ($j = mt_rand(1, 12); $j > 0; $j--) {
        $value .= $pieces[mt_rand(0, count($pieces) - 1)];
    }
    $inputs[] = $value;
}
foreach ([31, 32, 33] as $depth) {
    $inputs[] = 'h' . str_repeat('(', $depth) . 'x' . str_repeat(')', $depth) . ' "t")';
    $inputs[] = 'h' . str_repeat('(', $depth) . 'x' . str_repeat(')', $depth - 1);
}
$addressRun = renderer_editor_addresses($source . '/assets/editor.js', $inputs);
renderer_check(isset($addressRun['results']), 'Node.js runs MD_ADDRESS from assets/editor.js' . (isset($addressRun['error']) ? ' (' . $addressRun['error'] . ')' : ''));
$differences = [];
$read = 0;
foreach ($inputs as $index => $value) {
    $server = preg_match('/^(?:' . bms_markdown_address_pattern() . ')/', $value, $match) === 1 ? $match[0] : null;
    $editor = array_key_exists($index, $addressRun['results'] ?? []) ? $addressRun['results'][$index] : false;
    if ($server !== null && strpbrk($server, '()') !== false) {
        $read++;
    }
    if ($editor !== $server) {
        $differences[] = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': server ' . json_encode($server, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', editor ' . json_encode($editor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check(isset($addressRun['results']) && $differences === [] && $read > 500, 'MD_ADDRESS and bms_markdown_address_pattern() read the same address from ' . (count($inputs) - count($differences)) . ' of ' . count($inputs) . ' inputs, ' . $read . ' of them with parentheses'
    . ($differences === [] ? '' : '; ' . implode('; ', array_slice($differences, 0, 6))));

echo 'Markdown renderer corpus test: ' . $passed . ' passed, ' . $failed . ' failed.' . "\n";
exit($failed === 0 ? 0 : 1);
