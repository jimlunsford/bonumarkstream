<?php
/**
 * Markdown reference test (Work 65A).
 *
 * docs/MARKDOWN.md tells owners how Bonumark Stream turns Markdown into
 * HTML. This test keeps the page and the renderer in step: each sentence of
 * the page is a key of $claims below, with the checks that show it holds.
 *
 * - Each sentence of docs/MARKDOWN.md outside code blocks, headings, tables,
 *   and the list of sections must be a key of $claims, and each key must be
 *   a sentence of the page, so a sentence added, changed, or removed fails
 *   until its checks are added, changed, or removed here.
 * - ref_is() renders the Markdown with bms_markdown_to_html($markdown,
 *   false), as the API and the Profile do, and compares the whole HTML;
 *   ref_public() renders it as a Stream post or a Page is published, and
 *   ref_has() and ref_lacks() look for part of the HTML.
 * - ref_see() names the code or the test that holds a sentence the renderer
 *   alone cannot show: which callers leave out a first heading, what the
 *   editor writes, and what the media library finds.
 * - ref_none() marks a sentence that leads in to an example or a list and
 *   states no rule of its own.
 *
 * BMS_MARKDOWN_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit, and BMS_MARKDOWN_TEST_DOC the
 * page to read. Needs no database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$repository = dirname(__DIR__);
$source = (string)getenv('BMS_MARKDOWN_TEST_SOURCE') ?: $repository;
$documentPath = (string)getenv('BMS_MARKDOWN_TEST_DOC') ?: $repository . '/docs/MARKDOWN.md';
require $source . '/_bonumark_stream/app/markdown.php';

/** The whole HTML, as the API and the Profile render it. */
function ref_is(string $markdown, string $html): array
{
    return ['is', $markdown, $html];
}

/** The whole HTML, as a Stream post or a Page is published. */
function ref_public(string $markdown, string $html): array
{
    return ['public', $markdown, $html];
}

/** Part of the HTML, as the API and the Profile render it. */
function ref_has(string $markdown, string $needle): array
{
    return ['has', $markdown, $needle];
}

/** Something the HTML must not hold, as the API and the Profile render it. */
function ref_lacks(string $markdown, string $needle): array
{
    return ['lacks', $markdown, $needle];
}

/** A file of the application, or a test in scripts/, that holds the sentence. */
function ref_see(string $path, string $needle): array
{
    return ['see', $path, $needle];
}

/** A sentence that states no rule of its own. */
function ref_none(string $why): array
{
    return ['none', $why, ''];
}

/** A table as the renderer wraps it. */
function ref_table(string $inner): string
{
    return '<div class="markdown-table-wrap"><table>' . $inner . '</table></div>';
}

/** An address part with parentheses nested $depth deep. */
function ref_nested(int $depth): string
{
    return str_repeat('(', $depth) . 'x' . str_repeat(')', $depth);
}

/**
 * The sentences of the page: each line of text outside code blocks,
 * headings, tables, and the list of sections, without its list marker or
 * bold label, split after a full stop, question mark, or exclamation mark
 * that ends a sentence. A full stop inside backticks ends none.
 */
function ref_sentences(string $document): array
{
    $sentences = [];
    $fence = null;
    foreach (explode("\n", str_replace("\r\n", "\n", $document)) as $line) {
        if ($fence !== null) {
            if (preg_match('/^' . preg_quote($fence, '/') . '\s*$/', $line) === 1) {
                $fence = null;
            }
            continue;
        }
        if (preg_match('/^(`{3,}|~{3,})/', $line, $match) === 1) {
            $fence = $match[1];
            continue;
        }
        if (trim($line) === '' || str_starts_with($line, '#') || str_starts_with($line, '|')) {
            continue;
        }
        if (preg_match('/^- \[[^\]]+\]\(#[^)]+\)(?::| |,|\[|\]|\(|\)|#|[a-z-])*$/', $line) === 1) {
            continue;
        }
        $text = (string)preg_replace(['/^- /', '/^\*\*[^*]+\*\* /'], '', $line);
        $codes = [];
        $masked = (string)preg_replace_callback('/(`+)(?:(?!\1).)+?\1/', static function (array $match) use (&$codes): string {
            $codes[] = $match[0];
            return "\u{E000}" . (count($codes) - 1) . "\u{E001}";
        }, $text);
        foreach ((array)preg_split('/(?<=[.?!])\s+(?=[A-Z\x{E000}"])/u', $masked) as $part) {
            $part = (string)preg_replace_callback('/\x{E000}(\d+)\x{E001}/u', static fn(array $match): string => $codes[(int)$match[1]], (string)$part);
            $sentences[] = ref_normal($part);
        }
    }
    return $sentences;
}

function ref_normal(string $text): string
{
    return trim((string)preg_replace('/\s+/u', ' ', $text));
}

function ref_show(string $text): string
{
    return (string)json_encode($text, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

$claims = [
    'Stream posts, Pages, and the Profile\'s About text are written in Markdown.' => [
        ref_none('Where Markdown is written.'),
    ],
    'This page lists the rules Bonumark Stream applies when it turns that Markdown into HTML: on public pages, in RSS feeds, in ActivityPub posts, and in the API\'s `html` field.' => [
        ref_see('_bonumark_stream/app/renderer.php', '$bodyHtml = $body !== \'\' ? bms_markdown_to_html($body) : \'\';'),
        ref_see('_bonumark_stream/app/pages.php', '$bodyHtml = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html((string)($page[\'body\'] ?? \'\'), true));'),
        ref_see('_bonumark_stream/app/renderer.php', '$text = bms_markdown_to_html((string)($page[\'body\'] ?? \'\')) ?:'),
        ref_see('_bonumark_stream/app/activitypub-serialization.php', '$content = (string)bms_content_with_media_names($page, static fn(): string => bms_activitypub_absolutize_html(bms_markdown_to_html((string)($page[\'body\'] ?? \'\'), true), $baseUrl));'),
        ref_see('_bonumark_stream/app/api.php', '$content[\'html\'] = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html($body, false));'),
    ],
    'Anything this page does not list is shown as typed.' => [
        ref_is('^sup^, ==mark==, {.class}, and :emoji:', '<p>^sup^, ==mark==, {.class}, and :emoji:</p>'),
    ],
    'Blank lines separate blocks.' => [
        ref_is("a\n\nb", "<p>a</p>\n<p>b</p>"),
        ref_is("## h\n\n- l", "<h2 id=\"h\">h</h2>\n<ul><li>l</li></ul>"),
    ],
    'Bonumark reads each block from its first line and checks, in this order, for a code fence, a heading, a horizontal rule, a table, a blockquote, and a list item.' => [
        ref_is("```\n# x\n```", '<pre><code># x</code></pre>'),
        ref_is('# ---', '<h1 id="section">---</h1>'),
        ref_is('# - x', '<h1 id="x">- x</h1>'),
        ref_is('***', '<hr>'),
        ref_has("> a | b\n--- | ---", '<th>&gt; a</th>'),
        ref_has("- a | b\n--- | ---", '<th>- a</th>'),
        ref_is('> - x', '<blockquote><ul><li>x</li></ul></blockquote>'),
    ],
    'Any other line starts a paragraph.' => [
        ref_is('Plain text', '<p>Plain text</p>'),
    ],
    'Lines next to each other form one paragraph: Bonumark joins them with a space.' => [
        ref_is("a\nb\nc", '<p>a b c</p>'),
    ],
    'A blank line starts a new paragraph.' => [
        ref_is("a\n\nb", "<p>a</p>\n<p>b</p>"),
        ref_is("a\n \nb", "<p>a</p>\n<p>b</p>"),
    ],
    'A line that ends in two or more spaces ends in a line break: the next line starts on a new line of the same paragraph.' => [
        ref_is("a  \nb", "<p>a<br>\nb</p>"),
        ref_is("a     \nb", "<p>a<br>\nb</p>"),
        ref_is("a  \nb  \nc", "<p>a<br>\nb<br>\nc</p>"),
        ref_is("> a  \n> b", "<blockquote><p>a<br>\nb</p></blockquote>"),
    ],
    'The editor writes a line break typed in the Visual pane this way, and two after each other as the end of the paragraph.' => [
        ref_see('scripts/plain-text-blocks-runtime-test.php', 'Markdown mode writes the line break typed with Shift+Enter as two spaces at the end of its line'),
        ref_see('scripts/editor-writing-browser-test.cjs', 'Two line breaks in the middle of a text leave the paragraphs beside them'),
    ],
    'Only regular spaces count: one space, a tab, a non-breaking space (typed, or written as `&nbsp;`, `&#160;`, or `&#xA0;`), or a backslash at the end of a line makes no break, and the backslash is shown.' => [
        ref_is("a \nb", '<p>a b</p>'),
        ref_is("a\t\nb", '<p>a b</p>'),
        ref_is("a\u{00A0}\u{00A0}\nb", '<p>a b</p>'),
        ref_is("a&nbsp;&nbsp;\nb", '<p>a b</p>'),
        ref_is("a&#160;&#160;\nb", '<p>a b</p>'),
        ref_is("a&#xA0;&#xA0;\nb", '<p>a b</p>'),
        ref_is("a\\\nb", '<p>a\\ b</p>'),
    ],
    'The last line of a paragraph has no break.' => [
        ref_is('a  ', '<p>a</p>'),
        ref_is("a  \n\nb", "<p>a</p>\n<p>b</p>"),
    ],
    'A heading, a list item, and a table cell are one line each.' => [
        ref_is("## a  \nb", "<h2 id=\"a\">a</h2>\n<p>b</p>"),
        ref_is("- a  \nb", "<ul><li>a</li></ul>\n<p>b</p>"),
        ref_lacks("| a | b |\n| --- | --- |\n| c  \nd | e |", '<br>'),
    ],
    'In the Visual pane, Shift+Enter ends a heading or a list item, as Enter does.' => [
        ref_see('scripts/editor-writing-browser-test.cjs', ' does what Enter does'),
    ],
    'Where a line break falls inside code, a link\'s label, an image\'s alt text, or a title, it shows as a space.' => [
        ref_is("`a  \nb`", '<p><code>a b</code></p>'),
        ref_is("[a  \nb](/x)", '<p><a href="/x">a b</a></p>'),
        ref_is("![a  \nb](/x.png)", '<p><img src="/x.png" alt="a b" loading="lazy" decoding="async"></p>'),
        ref_is("[x](/y \"t  \nu\")", '<p><a href="/y" title="t u">x</a></p>'),
    ],
    'A paragraph ends where the next line starts a heading, a code fence, a blockquote, a list item, or a table, even without a blank line.' => [
        ref_is("a\n# b", "<p>a</p>\n<h1 id=\"b\">b</h1>"),
        ref_is("a\n```\nx\n```", "<p>a</p>\n<pre><code>x</code></pre>"),
        ref_is("a\n> b", "<p>a</p>\n<blockquote><p>b</p></blockquote>"),
        ref_is("a\n- b", "<p>a</p>\n<ul><li>b</li></ul>"),
        ref_has("a\n| x | y |\n| --- | --- |", "<p>a</p>\n<div class=\"markdown-table-wrap\"><table>"),
    ],
    'A line that starts with three backticks after any indentation ends it too, even when it is not a fence: `a` above a line of four backticks makes two paragraphs.' => [
        ref_is("a\n````", "<p>a</p>\n<p>````</p>"),
        ref_is("a\n   ````\nb", "<p>a</p>\n<p>```` b</p>"),
        ref_is("a\n``` php", "<p>a</p>\n<p>``` php</p>"),
        ref_is("a\n```c++", "<p>a</p>\n<p>```c++</p>"),
        // A line of ~~~ does not start with backticks: it joins the paragraph.
        ref_is("a\n~~~", '<p>a ~~~</p>'),
    ],
    'A line of `---` directly under a paragraph line joins the paragraph as text.' => [
        ref_is("a\n---", '<p>a ---</p>'),
    ],
    'Leave a blank line above a horizontal rule.' => [
        ref_is("a\n\n---", "<p>a</p>\n<hr>"),
    ],
    'A line that starts with a number, a full stop, and a space is a list item, even under a paragraph line: `2026. was a good year` becomes a numbered list that starts at 2026.' => [
        ref_is("x\n2026. was a good year", "<p>x</p>\n<ol start=\"2026\"><li>was a good year</li></ol>"),
    ],
    'A line that starts with `-`, `*`, or `+` and a space is a list item too.' => [
        ref_is("x\n- y", "<p>x</p>\n<ul><li>y</li></ul>"),
        ref_is("x\n* y", "<p>x</p>\n<ul><li>y</li></ul>"),
        ref_is("x\n+ y", "<p>x</p>\n<ul><li>y</li></ul>"),
    ],
    'One to six `#` characters at the very start of a line, then a space or a tab, then the text, make a heading of that level.' => [
        ref_is('# a', '<h1 id="a">a</h1>'),
        ref_is('###### f', '<h6 id="f">f</h6>'),
        ref_is("##\tt", '<h2 id="t">t</h2>'),
    ],
    '`#tag`, with no space after the `#`, is shown as text, and so are a heading with spaces before its `#` and a line of seven or more `#` characters.' => [
        ref_is('#tag', '<p>#tag</p>'),
        ref_is(' # x', '<p># x</p>'),
        ref_is('####### x', '<p>####### x</p>'),
    ],
    '`#` characters at the end of the line are part of the heading\'s text.' => [
        ref_is('## a ##', '<h2 id="a">a ##</h2>'),
    ],
    'A heading can hold emphasis, code, and links.' => [
        ref_is('## *e* `c` [l](/x)', '<h2 id="e-c-l"><span id="e-c-l-x"></span><em>e</em> <code>c</code> <a href="/x">l</a></h2>'),
    ],
    'Each heading gets an `id`, so a link can point at it: `[See above](#a-level-2-heading)`.' => [
        ref_is('## A level-2 heading', '<h2 id="a-level-2-heading">A level-2 heading</h2>'),
        ref_is('[See above](#a-level-2-heading)', '<p><a href="#a-level-2-heading">See above</a></p>'),
    ],
    'The id is the heading\'s text as typed, lowercased, with each run of characters other than A–Z, a–z, and 0–9 turned into one `-`, and no `-` at either end; it is `section` when nothing is left.' => [
        ref_is('## Hello, World!', '<h2 id="hello-world">Hello, World!</h2>'),
        ref_is('## *Two*  words', '<h2 id="two-words"><em>Two</em>  words</h2>'),
        ref_is('## !!!', '<h2 id="section">!!!</h2>'),
    ],
    '`## Café & Crème` gets the id `caf-cr-me`.' => [
        ref_is('## Café & Crème', '<h2 id="caf-cr-me">Café &amp; Crème</h2>'),
    ],
    'A link counts as its label alone, without its address and title: `## See [the guide](https://example.com/guide) below` gets the id `see-the-guide-below`.' => [
        ref_has('## See [the guide](https://example.com/guide) below', '<h2 id="see-the-guide-below">'),
        ref_has('## [x](https://example.com/a_(b) "Tip")', '<h2 id="x">'),
        ref_has('## Read [the draft](<https://example.com/my draft.html> "Draft") now', '<h2 id="read-the-draft-now">'),
        ref_has('## Hear [the clip](/media/clip.mp3)', '<h2 id="hear-the-clip">'),
        ref_has('## foo[bar](/x)baz', '<h2 id="foo-bar-baz">'),
        // A link in code is not a link, and an image keeps its address.
        ref_is('## `[x](/y)` z', '<h2 id="x-y-z"><code>[x](/y)</code> z</h2>'),
        ref_has('## ![A harbor](/h.jpg) at dusk', '<h2 id="a-harbor-h-jpg-at-dusk">'),
        ref_see('scripts/markdown-renderer-corpus-test.php', 'a heading without images, media, or tags gets the id of the text it shows'),
    ],
    'In the id, an HTML tag counts as a space, though the heading shows it as typed: `## Foo<br>Bar` gets the id `foo-bar`.' => [
        ref_is('## Foo<br>Bar', '<h2 id="foo-bar"><span id="foobar"></span>Foo&lt;br&gt;Bar</h2>'),
        ref_has('## <b>Bold</b>&<i>it</i>', '<h2 id="bold-it">'),
        ref_has('## Foo<!-- note -->Bar', '<h2 id="foo-bar">'),
        ref_has('## Foo <br> Bar', '<h2 id="foo-bar">'),
    ],
    'A `<` that is not followed by a space or a tab starts such a tag, even where none is meant, and the tag runs to its `>`, or to the end of the heading: `## Sizes 5<10` gets the id `sizes-5`, and `## Sizes 5 < 10` gets `sizes-5-10`.' => [
        ref_is('## Sizes 5<10', '<h2 id="sizes-5">Sizes 5&lt;10</h2>'),
        ref_is('## Sizes 5 < 10', '<h2 id="sizes-5-10">Sizes 5 &lt; 10</h2>'),
        ref_has('## Sizes 5<10 > 3 up', '<h2 id="sizes-5-3-up">'),
        ref_has("## a\t<\tb", '<h2 id="a-b">'),
        ref_has('## <3 hearts', '<h2 id="section">'),
        // Code counts in the id, so a < there starts a tag too.
        ref_has('## `a<b` c', '<h2 id="a">'),
    ],
    'Two headings with the same text get the same id.' => [
        ref_is("## Same\n\n## Same", "<h2 id=\"same\">Same</h2>\n<h2 id=\"same\">Same</h2>"),
        ref_is("## Foo<br>Bar\n\n## Foo<br>Bar", "<h2 id=\"foo-bar\"><span id=\"foobar\"></span>Foo&lt;br&gt;Bar</h2>\n<h2 id=\"foo-bar\"><span id=\"foobar\"></span>Foo&lt;br&gt;Bar</h2>"),
    ],
    'Earlier versions put a link\'s address and title in the id, and joined the words on the two sides of a tag: `## Foo<br>Bar` got the id `foobar`.' => [
        ref_has('## Foo<br>Bar', '<span id="foobar"></span>'),
        ref_has('## See [docs](https://example.com/a "Tip")', '<span id="see-docs-https-example-com-a-tip"></span>'),
        ref_has('## [x](https://example.com/a_(b))', '<span id="x-https-example-com-a-b"></span>'),
        ref_see('scripts/markdown-renderer-corpus-test.php', "/fixtures/markdown-heading-ids.json"),
    ],
    'A heading whose id changed so keeps its earlier id as a second anchor, an empty element at its start that shows nothing, so a link to `#foobar` still lands on the heading.' => [
        ref_is('## Foo<br>Bar', '<h2 id="foo-bar"><span id="foobar"></span>Foo&lt;br&gt;Bar</h2>'),
        ref_is('[Foo](#foobar)', '<p><a href="#foobar">Foo</a></p>'),
        ref_is('## See [docs](/docs/)', '<h2 id="see-docs"><span id="see-docs-docs"></span>See <a href="/docs/">docs</a></h2>'),
        // A heading whose id did not change has no second anchor.
        ref_is('## Foo Bar', '<h2 id="foo-bar">Foo Bar</h2>'),
        ref_is('## Read [the draft](<https://example.com/my draft.html>)', '<h2 id="read-the-draft">Read <a href="https://example.com/my%20draft.html">the draft</a></h2>'),
    ],
    'Where the new id is the id of another heading in the same post, Page, or About text, the heading keeps its earlier id alone, so a link to that other heading still lands on it.' => [
        ref_is("## Foo Bar\n\n## Foo<br>Bar", "<h2 id=\"foo-bar\">Foo Bar</h2>\n<h2 id=\"foobar\">Foo&lt;br&gt;Bar</h2>"),
        ref_is("## Foo<br>Bar\n\n## Foo Bar", "<h2 id=\"foobar\">Foo&lt;br&gt;Bar</h2>\n<h2 id=\"foo-bar\">Foo Bar</h2>"),
        ref_is("> ## Foo<br>Bar\n\n## Foo Bar", "<blockquote><h2 id=\"foobar\">Foo&lt;br&gt;Bar</h2></blockquote>\n<h2 id=\"foo-bar\">Foo Bar</h2>"),
        ref_public("# Foo Bar\n\n## Foo<br>Bar", '<h2 id="foo-bar"><span id="foobar"></span>Foo&lt;br&gt;Bar</h2>'),
    ],
    'A Stream post or a Page that starts with a level-1 heading (`# Title`) is published without that heading: the public page, the RSS feed, and ActivityPub leave it out.' => [
        ref_public("# Title\n\nBody", '<p>Body</p>'),
        ref_public("# Title\nBody", '<p>Body</p>'),
        ref_public("#\tTitle\n\nBody", '<p>Body</p>'),
        // Only a level-1 heading: a first line such as ## Title or #tag
        // shows, as the v0.8.8 upgrade notes say (Work 66H).
        ref_public("## Title\n\nBody", "<h2 id=\"title\">Title</h2>\n<p>Body</p>"),
        ref_public("#tag\n\nBody", "<p>#tag</p>\n<p>Body</p>"),
        ref_see('_bonumark_stream/app/renderer.php', '$bodyHtml = $body !== \'\' ? bms_markdown_to_html($body) : \'\';'),
        ref_see('_bonumark_stream/app/pages.php', '$bodyHtml = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html((string)($page[\'body\'] ?? \'\'), true));'),
        ref_see('_bonumark_stream/app/renderer.php', '$text = bms_markdown_to_html((string)($page[\'body\'] ?? \'\')) ?:'),
        ref_see('_bonumark_stream/app/activitypub-serialization.php', '$content = (string)bms_content_with_media_names($page, static fn(): string => bms_activitypub_absolutize_html(bms_markdown_to_html((string)($page[\'body\'] ?? \'\'), true), $baseUrl));'),
    ],
    'Blank lines before it do not change that.' => [
        ref_public("\n\n# Title\n\nBody", '<p>Body</p>'),
        ref_public("\n \n# Title\nBody", '<p>Body</p>'),
    ],
    'Spaces or a tab before its `#` do: that line is text, as it is anywhere else, so `  # Title` is published as `# Title`, and a Page without a title of its own does not take it as its title.' => [
        ref_public("  # Title\n\nBody", "<p># Title</p>\n<p>Body</p>"),
        ref_public("   # Title\nBody", '<p># Title Body</p>'),
        ref_public("\t# Title\n\nBody", "<p># Title</p>\n<p>Body</p>"),
        ref_public("\n \n  # Title\nBody", '<p># Title Body</p>'),
        ref_public("  #\nHarbor notes\n\nThe tide was out.", "<p># Harbor notes</p>\n<p>The tide was out.</p>"),
        ref_is("  # Title\n\nBody", "<p># Title</p>\n<p>Body</p>"),
        ref_see('_bonumark_stream/app/functions-front-matter.php', "if (preg_match('/^#\\s+(.+)\$/m', \$body, \$m)) {"),
        ref_see('_bonumark_stream/app/functions-content.php', "\$title = bms_first_heading(\$body) ?: 'Untitled Page';"),
    ],
    'A first line of `#` with no text after it takes its text from the next line with text, even after blank lines: `#` on one line and `Harbor notes` on the next are left out together, as `# Harbor notes` is.' => [
        ref_public("#\nHarbor notes\n\nThe tide was out.", '<p>The tide was out.</p>'),
        ref_public("# Harbor notes\n\nThe tide was out.", '<p>The tide was out.</p>'),
        ref_public("#\n\nHarbor notes\n\nThe tide was out.", '<p>The tide was out.</p>'),
        ref_public("#   \nHarbor notes\nThe tide was out.", '<p>The tide was out.</p>'),
    ],
    'A post that is only `#` shows the `#`.' => [
        ref_public('#', '<p>#</p>'),
        ref_public("#\n\n", '<p>#</p>'),
    ],
    'The API\'s `html` field keeps the heading, and the Profile\'s About text keeps a level-1 heading at its start.' => [
        ref_is("# Title\n\nBody", "<h1 id=\"title\">Title</h1>\n<p>Body</p>"),
        ref_is("#\nHarbor notes", '<p># Harbor notes</p>'),
        ref_see('_bonumark_stream/app/api.php', '$content[\'html\'] = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html($body, false));'),
        ref_see('_bonumark_stream/app/profiles-page.php', '$aboutHtml = $aboutMarkdown !== \'\' ? (string)bms_markdown_to_html($aboutMarkdown, false) : \'\';'),
    ],
    'Emphasis works in paragraphs, headings, list items, table cells, and link labels.' => [
        ref_is('*p*', '<p><em>p</em></p>'),
        ref_has('## *h*', '<em>h</em>'),
        ref_has('- *l*', '<li><em>l</em></li>'),
        ref_has("| *t* | u |\n| --- | --- |", '<th><em>t</em></th>'),
        ref_has('[*a*](/x)', '<a href="/x"><em>a</em></a>'),
        ref_is('**b** __c__ *i* _j_ ***x***', '<p><strong>b</strong> <strong>c</strong> <em>i</em> <em>j</em> <em><strong>x</strong></em></p>'),
    ],
    'It can run over the lines of one paragraph, but not from one list item or table cell into the next.' => [
        ref_is("*a\nb*", '<p><em>a b</em></p>'),
        ref_is("- *a\n- b*", '<ul><li>*a</li><li>b*</li></ul>'),
        ref_has("| *a | b* |\n| --- | --- |", '<th>*a</th><th>b*</th>'),
    ],
    'An underscore inside a word, with a letter or a digit of any script on both sides, is text: `max_input_vars`, `@john_doe`, and `#my_long_tag` show as typed, and so does a run of them, as in `a__b`.' => [
        ref_is('max_input_vars', '<p>max_input_vars</p>'),
        ref_is('@john_doe and @jane_roe', '<p>@john_doe and @jane_roe</p>'),
        ref_is('#my_long_tag', '<p>#my_long_tag</p>'),
        ref_is('a__b and c__d', '<p>a__b and c__d</p>'),
        ref_is("дом_и_сад 1_2_3", "<p>дом_и_сад 1_2_3</p>"),
    ],
    'It can stand in bold or italic text: `_a_b_` shows "a_b" in italics.' => [
        ref_is('_a_b_', '<p><em>a_b</em></p>'),
        ref_is('__a_b__', '<p><strong>a_b</strong></p>'),
    ],
    'To make a part of a word italic or bold, use asterisks: in `un*believ*able`, "believ" is shown in italics.' => [
        ref_is('un*believ*able', '<p>un<em>believ</em>able</p>'),
        ref_is('un**believ**able', '<p>un<strong>believ</strong>able</p>'),
        ref_is('un_believ_able', '<p>un_believ_able</p>'),
    ],
    'Earlier versions read a pair of underscores inside words as italics too.' => [
        ref_see('scripts/markdown-renderer-corpus-test.php', "'max<em>input</em>vars' => 'max_input_vars'"),
    ],
    'Any other pair counts wherever it is, inside words and around spaces: in `2 * 3 * 4`, " 3 " is shown in italics.' => [
        ref_is('2 * 3 * 4', '<p>2 <em> 3 </em> 4</p>'),
        ref_is('a _ b _ c', '<p>a <em> b </em> c</p>'),
    ],
    'Put such text in backticks to show it as typed.' => [
        ref_is('`2 * 3 * 4`', '<p><code>2 * 3 * 4</code></p>'),
    ],
    'Code, a link, or an image beside an underscore is no letter: in `[a link](https://example.com)_word_`, "word" is shown in italics.' => [
        ref_is('[a link](https://example.com)_word_', '<p><a href="https://example.com">a link</a><em>word</em></p>'),
        ref_is('`c`_word_`d`', '<p><code>c</code><em>word</em><code>d</code></p>'),
    ],
    'A `*` or `_` without a partner is shown as typed.' => [
        ref_is('a * b', '<p>a * b</p>'),
        ref_is('a_b', '<p>a_b</p>'),
    ],
    'Emphasis never applies inside code, link addresses, or bare addresses.' => [
        ref_is('`*a*`', '<p><code>*a*</code></p>'),
        ref_has('[x](https://example.com/a_b_c)', 'href="https://example.com/a_b_c"'),
        ref_has('https://example.com/a_b_c', '>https://example.com/a_b_c</a>'),
    ],
    'A backslash does not escape: `\\*` shows the backslash, and the `*` still pairs up.' => [
        ref_is('\\*a*', '<p>\\<em>a</em></p>'),
    ],
    'Text between single backticks, such as `` `bms_markdown_to_html()` ``, is shown in a code font exactly as typed: no Markdown applies inside it.' => [
        ref_is('`bms_markdown_to_html()`', '<p><code>bms_markdown_to_html()</code></p>'),
        ref_is('`**a** <b> &amp; [l](/x)`', '<p><code>**a** &lt;b&gt; &amp;amp; [l](/x)</code></p>'),
    ],
    'A non-breaking space, a reference such as `&nbsp;`, and HTML inside it stay as typed too, even the imported HTML that is tidied elsewhere (see [HTML and special characters](#html-and-special-characters)).' => [
        ref_is("`a\u{00A0}b &nbsp; &#160; &#xA0;`", "<p><code>a\u{00A0}b &amp;nbsp; &amp;#160; &amp;#xA0;</code></p>"),
        ref_is('`<noscript>n</noscript> <!-- wp:image --> <picture><img src="/p.png"></picture>`', '<p><code>&lt;noscript&gt;n&lt;/noscript&gt; &lt;!-- wp:image --&gt; &lt;picture&gt;&lt;img src=&quot;/p.png&quot;&gt;&lt;/picture&gt;</code></p>'),
        ref_is("`<figure>\n<img src=\"/f.png\"></figure>`", '<p><code>&lt;figure&gt; &lt;img src=&quot;/f.png&quot;&gt;&lt;/figure&gt;</code></p>'),
    ],
    'A code span cannot hold a backtick, because double backticks are not supported.' => [
        ref_is('``a``', '<p>`<code>a</code>`</p>'),
    ],
    'A code block:' => [
        ref_none('Leads in to an example.'),
    ],
    'A code block starts with a line of three backticks and ends at the next line of three backticks.' => [
        ref_is("```\na\n```\nb", "<pre><code>a</code></pre>\n<p>b</p>"),
    ],
    'The fence lines may be indented.' => [
        ref_is("  ```\nx\n  ```", '<pre><code>x</code></pre>'),
    ],
    'A language name may follow the opening backticks directly, written with letters, digits, `-`, and `_`.' => [
        ref_has("```objective-c_2\nx\n```", '<code class="language-objective-c_2">'),
    ],
    'It is added to the block as `class="language-php"`.' => [
        ref_is("```php\necho 'Hello';\n```", "<pre><code class=\"language-php\">echo 'Hello';</code></pre>"),
    ],
    'Every line inside is kept as typed, indentation included, and no Markdown applies.' => [
        ref_is("```\n  # x\n- *y*\n```", "<pre><code>  # x\n- *y*</code></pre>"),
    ],
    'Non-breaking spaces, references such as `&nbsp;`, and HTML stay as typed too, as in a code span.' => [
        ref_is("```\na\u{00A0}b&nbsp;c\n<noscript>n</noscript>\n<figure><img src=\"/f.png\"></figure>\n```", "<pre><code>a\u{00A0}b&amp;nbsp;c\n&lt;noscript&gt;n&lt;/noscript&gt;\n&lt;figure&gt;&lt;img src=\"/f.png\"&gt;&lt;/figure&gt;</code></pre>"),
        ref_is("> ```\n> a&nbsp;b\n> ```", '<blockquote><pre><code>a&amp;nbsp;b</code></pre></blockquote>'),
    ],
    'A block without a closing fence runs to the end of the text.' => [
        ref_is("```\na\n\nb", "<pre><code>a\n\nb</code></pre>"),
    ],
    'These lines are not fences: `~~~`, four backticks, a space before the language name (```` ``` php ````), and a language name with other characters (```` ```c++ ````).' => [
        ref_is('~~~', '<p>~~~</p>'),
        ref_is('````', '<p>````</p>'),
        ref_is('``` php', '<p>``` php</p>'),
        ref_is('```c++', '<p>```c++</p>'),
    ],
    'Such a line is shown as text, and the line of three backticks meant to close the block opens a new block instead.' => [
        ref_is("``` php\nx\n```\ny", "<p>``` php x</p>\n<pre><code>y</code></pre>"),
    ],
    'Indenting lines does not make a code block: indented lines are ordinary text.' => [
        ref_is('    code', '<p>code</p>'),
        ref_is("x\n\n    code", "<p>x</p>\n<p>code</p>"),
    ],
    'A line that starts with `>` is quoted.' => [
        ref_is('> a', '<blockquote><p>a</p></blockquote>'),
    ],
    'A space or a tab right after the `>` is dropped.' => [
        ref_is(">\ta", '<blockquote><p>a</p></blockquote>'),
        ref_is('>a', '<blockquote><p>a</p></blockquote>'),
        ref_is(">  ```\n> x\n> ```", '<blockquote><pre><code>x</code></pre></blockquote>'),
    ],
    'Lines next to each other that start with `>` make one quote.' => [
        ref_is("> a\n> b", '<blockquote><p>a b</p></blockquote>'),
    ],
    'Inside a quote, every rule on this page applies: paragraphs, headings, lists, code, tables, and quotes inside quotes.' => [
        ref_is("> ## h\n> - l\n> > q", "<blockquote><h2 id=\"h\">h</h2>\n<ul><li>l</li></ul>\n<blockquote><p>q</p></blockquote></blockquote>"),
        ref_has("> ```\n> code\n> ```", '<pre><code>code</code></pre>'),
        ref_has("> | a | b |\n> | --- | --- |", '<table>'),
    ],
    'A level-1 heading at the start of a quote is kept.' => [
        ref_public('> # T', '<blockquote><h1 id="t">T</h1></blockquote>'),
    ],
    'A `>` with nothing after it separates two paragraphs of the same quote.' => [
        ref_is("> a\n>\n> b", "<blockquote><p>a</p>\n<p>b</p></blockquote>"),
    ],
    'A line without `>` ends the quote.' => [
        ref_is("> a\nb", "<blockquote><p>a</p></blockquote>\n<p>b</p>"),
    ],
    'A blank line ends it too, so two quotes with a blank line between them stay two quotes.' => [
        ref_is("> a\n\n> b", "<blockquote><p>a</p></blockquote>\n<blockquote><p>b</p></blockquote>"),
    ],
    'Quotes nest up to 32 levels.' => [
        ref_is(str_repeat('> ', 32) . 'x', str_repeat('<blockquote>', 32) . '<p>x</p>' . str_repeat('</blockquote>', 32)),
    ],
    'A `>` past the 32nd is text.' => [
        ref_is(str_repeat('>', 34) . ' x', str_repeat('<blockquote>', 32) . '<p>&gt;&gt; x</p>' . str_repeat('</blockquote>', 32)),
    ],
    'A `>` with spaces before it is shown as text.' => [
        ref_is(' > x', '<p>&gt; x</p>'),
    ],
    'A bulleted item is `-`, `*`, or `+`, then a space or a tab, then the item\'s text.' => [
        ref_is("- a\n*\tb\n+ c", '<ul><li>a</li><li>b</li><li>c</li></ul>'),
    ],
    'A numbered item is a number and a full stop, then a space or a tab, then the text.' => [
        ref_is("1. a\n2.\tb", '<ol><li>a</li><li>b</li></ol>'),
    ],
    '`1)` does not make an item, and neither does a marker with no text after it.' => [
        ref_is('1) a', '<p>1) a</p>'),
        ref_is('- ', '<p>-</p>'),
        ref_is('1.', '<p>1.</p>'),
    ],
    'Each item is one line.' => [
        ref_is("- a\nb", "<ul><li>a</li></ul>\n<p>b</p>"),
    ],
    'Any other line under an item ends the list, so a second line of text becomes a paragraph after the list.' => [
        ref_is("- a\n  more", "<ul><li>a</li></ul>\n<p>more</p>"),
        ref_is("1. a\nb", "<ol><li>a</li></ol>\n<p>b</p>"),
    ],
    'A blank line ends the list too, so a blank line between items makes two lists.' => [
        ref_is("- a\n\n- b", "<ul><li>a</li></ul>\n<ul><li>b</li></ul>"),
    ],
    'An item can hold emphasis, code, links, and images.' => [
        ref_is('- *e* `c` [l](/x) ![i](/i.png)', '<ul><li><em>e</em> <code>c</code> <a href="/x">l</a> <img src="/i.png" alt="i" loading="lazy" decoding="async"></li></ul>'),
    ],
    'An item nests under the item above it when its marker starts at or past the column where that item\'s text starts: two spaces in under `- `, three under `1. `, and four under `10. `.' => [
        ref_is("- a\n  - b", '<ul><li>a<ul><li>b</li></ul></li></ul>'),
        ref_is("1. a\n   - b", '<ol><li>a<ul><li>b</li></ul></li></ol>'),
        ref_is("10. a\n    - b", '<ol start="10"><li>a<ul><li>b</li></ul></li></ol>'),
        ref_is("1. a\n  - b", "<ol><li>a</li></ol>\n<ul><li>b</li></ul>"),
    ],
    'More spaces nest it under that same item.' => [
        ref_is("- a\n      - b", '<ul><li>a<ul><li>b</li></ul></li></ul>'),
    ],
    'An item with fewer spaces goes back to the nearest item above whose text column it reaches, or to the outermost list.' => [
        ref_is("- a\n  - b\n    - c\n  - d\n- e", '<ul><li>a<ul><li>b<ul><li>c</li></ul></li><li>d</li></ul></li><li>e</li></ul>'),
        ref_is("- a\n  - b\n - c", '<ul><li>a<ul><li>b</li></ul></li><li>c</li></ul>'),
    ],
    'A tab moves to the next multiple of four columns.' => [
        ref_is("- a\n\t- b", '<ul><li>a<ul><li>b</li></ul></li></ul>'),
    ],
    'Bulleted and numbered lists mix at any depth.' => [
        ref_is("- a\n  1. b\n     - c", '<ul><li>a<ol><li>b<ul><li>c</li></ul></li></ol></li></ul>'),
    ],
    'Under an item, an item of the other kind starts a new list nested there.' => [
        ref_is("- a\n  1. b", '<ul><li>a<ol><li>b</li></ol></li></ul>'),
    ],
    'In the outermost list, an item of the other kind ends the list and starts a new one.' => [
        ref_is("- a\n1. b", "<ul><li>a</li></ul>\n<ol><li>b</li></ol>"),
    ],
    'A numbered list starts at its first item\'s number: a list that starts with `3.` counts 3, 4, 5.' => [
        ref_is("3. a\n4. b\n5. c", '<ol start="3"><li>a</li><li>b</li><li>c</li></ol>'),
    ],
    'The numbers of the later items are ignored, so `1.`, `1.`, `1.` counts 1, 2, 3.' => [
        ref_is("1. a\n1. b\n1. c", '<ol><li>a</li><li>b</li><li>c</li></ol>'),
    ],
    'Leading zeros are dropped, so `007.` starts at 7.' => [
        ref_is('007. a', '<ol start="7"><li>a</li></ol>'),
    ],
    'A nested numbered list starts at its own first number, and so does a list after a blank line: `1.`, a blank line, then `2.` shows 1 and 2.' => [
        ref_is("1. a\n   5. b", '<ol><li>a<ol start="5"><li>b</li></ol></li></ol>'),
        ref_is("1. a\n\n2. b", "<ol><li>a</li></ol>\n<ol start=\"2\"><li>b</li></ol>"),
    ],
    'A line of three or more `-`, `*`, or `_` characters, in any mix and with nothing else on the line, makes a horizontal rule.' => [
        ref_is('---', '<hr>'),
        ref_is('***', '<hr>'),
        ref_is('___', '<hr>'),
        ref_is('-*_-', '<hr>'),
        ref_is('--- x', '<p>--- x</p>'),
    ],
    'Spaces may come before and after them, but not between them: `- - -` is a list item.' => [
        ref_is('  ----  ', '<hr>'),
        ref_is('- - -', '<ul><li>- -</li></ul>'),
    ],
    'Directly under a paragraph line, `---` joins the paragraph as text.' => [
        ref_is("a\n---", '<p>a ---</p>'),
    ],
    'Leave a blank line above it.' => [
        ref_is("a\n\n---", "<p>a</p>\n<hr>"),
    ],
    'A table starts with a header line that holds a `|`, directly followed by a separator line: groups of three or more `-`, with a `|` between groups.' => [
        ref_is("| a | b |\n| --- | --- |", ref_table('<thead><tr><th>a</th><th>b</th></tr></thead><tbody></tbody>')),
        ref_lacks("| a | b |\n| -- | -- |", '<table>'),
        ref_lacks("| a | b |\n\n| --- | --- |", '<table>'),
    ],
    'The separator line needs at least two groups, but the header line alone sets the columns: `| Notes |` above `| --- | --- |` makes a table of one column.' => [
        ref_lacks("| a |\n| --- |", '<table>'),
        ref_is("| Notes |\n| --- | --- |\n| Crisp |", ref_table('<thead><tr><th>Notes</th></tr></thead><tbody><tr><td>Crisp</td></tr></tbody>')),
        ref_is("a | b | c\n--- | ---\n1 | 2 | 3", ref_table('<thead><tr><th>a</th><th>b</th><th>c</th></tr></thead><tbody><tr><td>1</td><td>2</td><td>3</td></tr></tbody>')),
        ref_is("a | b\n--- | --- | ---\n1 | 2 | 3", ref_table('<thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>1</td><td>2</td></tr></tbody>')),
    ],
    'The `|` at the start and end of each line is optional.' => [
        ref_is("a | b\n--- | ---\nc | d", ref_table('<thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>c</td><td>d</td></tr></tbody>')),
    ],
    'Rows follow, one per line, up to a blank line or a line without a `|`.' => [
        ref_is("a | b\n--- | ---\nc | d\ntext", ref_table('<thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>c</td><td>d</td></tr></tbody>') . "\n<p>text</p>"),
        ref_is("a | b\n--- | ---\nc | d\n\ne | f", ref_table('<thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>c</td><td>d</td></tr></tbody>') . "\n<p>e | f</p>"),
    ],
    'Each row gets as many cells as the header has: missing cells are left empty, and extra cells are dropped.' => [
        ref_is("a | b\n--- | ---\n| c |\nd | e | f", ref_table('<thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td>c</td><td></td></tr><tr><td>d</td><td>e</td></tr></tbody>')),
    ],
    'The tables of one text are given up to 5,000 of those empty cells.' => [
        ref_has(implode('|', array_fill(0, 101, 'h')) . "\n---|---\n" . str_repeat("|\n", 50), '<td></td></tr></tbody></table>'),
    ],
    'A table that would bring the text past them is shown as its text.' => [
        ref_is(implode('|', array_fill(0, 5002, 'h')) . "\n---|---\n|", '<p>' . implode('|', array_fill(0, 5002, 'h')) . ' ---|--- |</p>'),
    ],
    'Cells hold emphasis, code, links, and images.' => [
        ref_has("a | b\n--- | ---\n*e* `c` [l](/x) | ![i](/i.png)", '<td><em>e</em> <code>c</code> <a href="/x">l</a></td><td><img src="/i.png"'),
    ],
    'A `|` always separates cells, even inside backticks.' => [
        ref_has("a | b\n--- | ---\n`x | y` | z", '<td>`x</td><td>y`</td>'),
    ],
    'Colons in the separator line (`:---`, `:---:`, `---:`) are allowed, but they do not change the alignment.' => [
        ref_is("a | b | c\n:--- | :---: | ---:", ref_table('<thead><tr><th>a</th><th>b</th><th>c</th></tr></thead><tbody></tbody>')),
    ],
    'A table can start directly under a paragraph line.' => [
        ref_has("p\na | b\n--- | ---", "<p>p</p>\n<div class=\"markdown-table-wrap\">"),
    ],
    'A link is the label in square brackets, then the address in parentheses, with an optional title in double quotes after a space.' => [
        ref_is('[Example](https://example.com/ "A tooltip")', '<p><a href="https://example.com/" title="A tooltip">Example</a></p>'),
        ref_is('[Example](https://example.com/)', '<p><a href="https://example.com/">Example</a></p>'),
    ],
    'The title becomes the link\'s tooltip.' => [
        ref_has('[a](/x "Tip")', ' title="Tip"'),
    ],
    'The label can hold emphasis, code, and an image, but no square brackets: `[a [b] c](/x)` stays text.' => [
        ref_is('[*e* `c` ![i](/i.png)](/x)', '<p><a href="/x"><em>e</em> <code>c</code> <img src="/i.png" alt="i" loading="lazy" decoding="async"></a></p>'),
        ref_is('[a]b](/x)', '<p>[a]b](/x)</p>'),
        ref_is('[a [b] c](/x)', '<p>[a [b] c](/x)</p>'),
        ref_is('[a [b](/x)', '<p>[a <a href="/x">b</a></p>'),
    ],
    'Brackets around a link show as typed: `[[note](/x)]` shows the link "note" in square brackets.' => [
        ref_is('[[note](/x)]', '<p>[<a href="/x">note</a>]</p>'),
        ref_is('[sic][[source](/x)]', '<p>[sic][<a href="/x">source</a>]</p>'),
        ref_is('[[a](/x) and [b](/y)]', '<p>[<a href="/x">a</a> and <a href="/y">b</a>]</p>'),
    ],
    'The address cannot hold a space: write it as `%20`, or put the address in angle brackets.' => [
        ref_is('[a](/x y)', '<p>[a](/x y)</p>'),
        ref_has('[a](/x%20y)', 'href="/x%20y"'),
        ref_has('[a](</x y>)', 'href="/x%20y"'),
    ],
    'It can hold parentheses in pairs, nested up to 32 deep: `[Foo](https://example.com/Foo_(bar))` links `https://example.com/Foo_(bar)`.' => [
        ref_has('[Foo](https://example.com/Foo_(bar))', 'href="https://example.com/Foo_(bar)"'),
        ref_has('[d](/' . ref_nested(32) . ')', 'href="/' . ref_nested(32) . '"'),
        ref_lacks('[d](/' . ref_nested(33) . ')', 'href="/' . ref_nested(33) . '"'),
    ],
    'Where a `(` is left open, the address ends at the first `)`: write a parenthesis without its pair as `%28` or `%29`.' => [
        ref_is('[a](/b(c) d', '<p><a href="/b(c">a</a> d</p>'),
        ref_has('[a](/b%28c)', 'href="/b%28c"'),
        ref_has('[a](/b%29c)', 'href="/b%29c"'),
    ],
    'An address in angle brackets, as in `[Draft](<https://example.com/my draft.html>)`, can hold spaces and parentheses, in pairs or not, but not `<` or `>`.' => [
        ref_has('[Draft](<https://example.com/my draft.html>)', 'href="https://example.com/my%20draft.html"'),
        ref_has('[a](</x (y>)', 'href="/x%20(y"'),
        ref_has('[a](</x) y>)', 'href="/x)%20y"'),
        ref_is('[a](</x<y>)', '<p><a href="#">a</a></p>'),
        ref_is('[a](</x>y>)', '<p><a href="#">a</a></p>'),
    ],
    'It is on one line: a link or an image whose address in angle brackets runs on to the next line, or holds a line break, stays text.' => [
        ref_is("[a](</x\ny>)", '<p>[a](&lt;/x y&gt;)</p>'),
        ref_is("![b](</m\nn.png>)", '<p>![b](&lt;/m n.png&gt;)</p>'),
        ref_is("[a](</x  \ny>)", "<p>[a](&lt;/x<br>\ny&gt;)</p>"),
    ],
    'The brackets are not part of the address, and neither are spaces at its start and end.' => [
        ref_is('[a](</x>)', '<p><a href="/x">a</a></p>'),
        ref_is('[a](<  /x y  >)', '<p><a href="/x%20y">a</a></p>'),
    ],
    'Each space inside it is written as `%20`, and each tab as `%09`: that link points at `https://example.com/my%20draft.html`.' => [
        ref_is('[Draft](<https://example.com/my draft.html>)', '<p><a href="https://example.com/my%20draft.html">Draft</a></p>'),
        ref_has('[a](<a  b c>)', 'href="a%20%20b%20c"'),
        ref_has('[a](<my notes.mp3>)', 'src="my%20notes.mp3"'),
        ref_is("[Draft](<https://example.com/my\tdraft.html>)", '<p><a href="https://example.com/my%09draft.html">Draft</a></p>'),
        ref_has("[a](</docs/a\tb.html>)", 'href="/docs/a%09b.html"'),
        ref_has("[a](<docs/a\t\tb.html>)", 'href="docs/a%09%09b.html"'),
        ref_has("[a](<my\tnotes.mp3>)", 'src="my%09notes.mp3"'),
        ref_is("![i](</m/a\tb.png>)", '<p><img src="/m/a%09b.png" alt="i" loading="lazy" decoding="async"></p>'),
        ref_has("[a](<\thttps://example.com/x\t>)", 'href="https://example.com/x"'),
    ],
    'A link to a file on the site whose address ends in `.mp3`, `.m4a`, `.wav`, or `.ogg` becomes an audio player, and one that ends in `.mp4`, `.webm`, or `.mov` becomes a video player, in any letter case and with or without a query string.' => [
        ref_is('[s](/a.MP3?x=1 "t")', '<p><audio controls preload="metadata" src="/a.MP3?x=1"></audio></p>'),
        ref_has('[w](/w.wav)', '<audio'),
        ref_has('[g](/g.ogg)', '<audio'),
        ref_has('[f](/f.m4a)', '<audio'),
        ref_has('[p](/p.mp4)', '<video'),
        ref_has('[v](/v.WEBM)', '<video'),
        ref_has('[m](/m.mov#t=1)', '<video'),
    ],
    'The player takes the place of the label and the title.' => [
        ref_is('[s](/a.mp3 "t")', '<p><audio controls preload="metadata" src="/a.mp3"></audio></p>'),
        ref_is('[v](/v.mp4)', '<p><video controls preload="metadata" src="/v.mp4"></video></p>'),
    ],
    'A file is on the site when its address is relative, such as `/media/talk.mp3`, or a full address on the site\'s own host and port, such as `https://example.com/media/talk.mp3` for a site at `https://example.com`.' => [
        ref_is('[Talk](/media/talk.mp3)', '<p><audio controls preload="metadata" src="/media/talk.mp3"></audio></p>'),
        ref_has('[Talk](media/talk.mp3)', '<audio controls preload="metadata" src="media/talk.mp3">'),
        // The renderer on its own has no site address; with one, the
        // public page and the editor's panes are checked here.
        ref_see('_bonumark_stream/app/markdown.php', 'function bms_markdown_media_on_site(string $href): bool'),
        ref_see('scripts/editor-markdown-corpus-runtime-test.php', "The server plays a video at the site\\'s own address"),
    ],
    'Whether the address says `http://` or `https://` makes no difference: a site at an `https://` address plays its files stored with an `http://` one from their `https://` address.' => [
        // The renderer on its own has no site address; the public page and
        // the editor's Visual pane are checked in Chrome here.
        ref_see('_bonumark_stream/app/markdown.php', 'bms_is_site_address($href)'),
        ref_see('scripts/https-pages-runtime-test.php', "plays the site\\'s own file, stored with its http address"),
    ],
    'A link to an audio or video file anywhere else stays a link, with its label and title, because pages play audio and video only from their own site.' => [
        ref_is('[Talk](https://example.com/talk.mp3 "t")', '<p><a href="https://example.com/talk.mp3" title="t">Talk</a></p>'),
        ref_is('[A *clip*](http://example.com/clip.webm)', '<p><a href="http://example.com/clip.webm">A <em>clip</em></a></p>'),
        ref_is('[Mail](mailto:me@example.com?subject=a.mp3)', '<p><a href="mailto:me@example.com?subject=a.mp3">Mail</a></p>'),
    ],
    'Text that starts with `http://` or `https://`, in any letter case, becomes a link to itself.' => [
        ref_is('see https://example.com/x', '<p>see <a href="https://example.com/x">https://example.com/x</a></p>'),
        ref_is('see HTTP://example.com/x', '<p>see <a href="HTTP://example.com/x">HTTP://example.com/x</a></p>'),
    ],
    'Other text, such as `www.example.com` or an email address, stays text: link an email address with `[label](mailto:name@example.com)`.' => [
        ref_is('www.example.com name@example.com', '<p>www.example.com name@example.com</p>'),
        ref_is('[label](mailto:name@example.com)', '<p><a href="mailto:name@example.com">label</a></p>'),
    ],
    'The address runs to the next space, quotation mark (`"`), or angle bracket (`<` or `>`): `<https://example.com/>` links `https://example.com/`, and the brackets show as typed.' => [
        ref_is('https://example.com/a b', '<p><a href="https://example.com/a">https://example.com/a</a> b</p>'),
        ref_is('https://example.com/a"b', '<p><a href="https://example.com/a">https://example.com/a</a>"b</p>'),
        ref_is('<https://example.com/>', '<p>&lt;<a href="https://example.com/">https://example.com/</a>&gt;</p>'),
    ],
    'A `.`, `,`, `;`, `:`, `!`, `?`, `)`, or `]` at its end is left out of it, unless that `)` or `]` closes one opened inside the address: `(see https://example.com/a_(b))` links `https://example.com/a_(b)`.' => [
        ref_is('https://example.com/x.', '<p><a href="https://example.com/x">https://example.com/x</a>.</p>'),
        ref_is('https://example.com/x?!', '<p><a href="https://example.com/x">https://example.com/x</a>?!</p>'),
        ref_is('(see https://example.com/a_(b))', '<p>(see <a href="https://example.com/a_(b)">https://example.com/a_(b)</a>)</p>'),
        ref_is('[see https://example.com/a]', '<p>[see <a href="https://example.com/a">https://example.com/a</a>]</p>'),
    ],
    'An address ends before the asterisks or underscores that close bold or italics opened before it: `**see https://example.com/a**, then` shows "see https://example.com/a" in bold, with `https://example.com/a` as the link.' => [
        ref_is('**see https://example.com/a**, then', '<p><strong>see <a href="https://example.com/a">https://example.com/a</a></strong>, then</p>'),
        ref_is('_see https://example.com/a_', '<p><em>see <a href="https://example.com/a">https://example.com/a</a></em></p>'),
    ],
    'What follows those marks is text, also without a space, as in `**https://example.com/a**です`.' => [
        ref_is('**https://example.com/a**です', '<p><strong><a href="https://example.com/a">https://example.com/a</a></strong>です</p>'),
    ],
    'Without such an opening an address keeps its own marks: `*see* https://example.com/*` links `https://example.com/*`.' => [
        ref_is('*see* https://example.com/*', '<p><em>see</em> <a href="https://example.com/*">https://example.com/*</a></p>'),
        ref_is('https://example.com/a_', '<p><a href="https://example.com/a_">https://example.com/a_</a></p>'),
    ],
    'One `*` or `**` between parts of an address belongs to it in bold and italics too, as in `*https://web.archive.org/web/*/example.com*`, and so do marks at its end beyond those that close, or where the next marks after it close: `**https://example.com/***` and `*see https://example.com/* now*` link `https://example.com/*`.' => [
        ref_is('*https://web.archive.org/web/*/example.com*', '<p><em><a href="https://web.archive.org/web/*/example.com">https://web.archive.org/web/*/example.com</a></em></p>'),
        ref_is('**https://example.com/**/a**', '<p><strong><a href="https://example.com/**/a">https://example.com/**/a</a></strong></p>'),
        ref_is('**https://example.com/***', '<p><strong><a href="https://example.com/*">https://example.com/*</a></strong></p>'),
        ref_is('*see https://example.com/* now*', '<p><em>see <a href="https://example.com/*">https://example.com/*</a> now</em></p>'),
    ],
    'A mark before a space, or one that belongs to the word before it, opens nothing around an address: in `Rated 5* at https://example.com/*` and `@anna_ at https://example.com/anna_` the addresses keep theirs.' => [
        ref_is('Rated 5* at https://example.com/*', '<p>Rated 5* at <a href="https://example.com/*">https://example.com/*</a></p>'),
        ref_is('@anna_ at https://example.com/anna_', '<p>@anna_ at <a href="https://example.com/anna_">https://example.com/anna_</a></p>'),
        ref_is('2 * 3 is 6, see https://example.com/a*b', '<p>2 * 3 is 6, see <a href="https://example.com/a*b">https://example.com/a*b</a></p>'),
    ],
    'An address right after a letter from A to Z, a digit from 0 to 9, or `_` stays text, as in `seehttps://example.com`.' => [
        ref_is('seehttps://example.com 1https://example.com _https://example.com', '<p>seehttps://example.com 1https://example.com _https://example.com</p>'),
    ],
    'After a letter of another script or one with an accent it is a link: `東京https://example.com` links `https://example.com`.' => [
        ref_is('東京https://example.com', '<p>東京<a href="https://example.com">https://example.com</a></p>'),
        ref_is('caféhttps://example.com', '<p>café<a href="https://example.com">https://example.com</a></p>'),
    ],
    'An address inside code is not linked.' => [
        ref_is('`https://example.com/`', '<p><code>https://example.com/</code></p>'),
    ],
    'An image is `!`, then the alt text in square brackets, then the address in parentheses, with an optional title in double quotes after a space.' => [
        ref_is('![A harbor at dusk](/media/2026/01/harbor.jpg "Evening")', '<p><img src="/media/2026/01/harbor.jpg" alt="A harbor at dusk" loading="lazy" decoding="async" title="Evening"></p>'),
    ],
    'The alt text can be empty, but cannot hold `]`.' => [
        ref_is('![](/i.png)', '<p><img src="/i.png" alt="" loading="lazy" decoding="async"></p>'),
        ref_lacks('![a]b](/i.png)', 'alt="a]b"'),
    ],
    'An address without spaces can hold parentheses in pairs, as a link\'s can: `![Chart](/media/chart_(2024).png)`.' => [
        ref_has('![Chart](/media/chart_(2024).png)', 'src="/media/chart_(2024).png"'),
    ],
    'Otherwise the address ends at the first `)`.' => [
        ref_has('![c](/m/c(2.png) x', 'src="/m/c(2.png"'),
        ref_is('![c](/m/a b (c).png)', '<p><img src="/m/a%20b%20(c" alt="c" loading="lazy" decoding="async">.png)</p>'),
    ],
    'Such an address can hold spaces, unlike a link\'s, and each space is written as `%20`, as in angle brackets: `![A harbor](/media/2026/01/harbor at dusk.jpg)` shows the image at `/media/2026/01/harbor%20at%20dusk.jpg`.' => [
        ref_is('![A harbor](/media/2026/01/harbor at dusk.jpg)', '<p><img src="/media/2026/01/harbor%20at%20dusk.jpg" alt="A harbor" loading="lazy" decoding="async"></p>'),
        ref_is('![A harbor](/media/2026/01/harbor at dusk.jpg "Dusk")', '<p><img src="/media/2026/01/harbor%20at%20dusk.jpg" alt="A harbor" loading="lazy" decoding="async" title="Dusk"></p>'),
        ref_has('![A harbor]( https://example.com/my photos/harbor.jpg )', 'src="https://example.com/my%20photos/harbor.jpg"'),
        ref_has("![A harbor](/media/2026/01/harbor at\ndusk.jpg)", 'src="/media/2026/01/harbor%20at%20dusk.jpg"'),
        ref_is('[A harbor](/media/2026/01/harbor at dusk.jpg)', '<p>[A harbor](/media/2026/01/harbor at dusk.jpg)</p>'),
    ],
    'An address in angle brackets can hold spaces and parentheses, as a link\'s can, and each space is written as `%20`: `![A harbor](</media/2026/01/harbor at dusk.jpg>)` shows the image at `/media/2026/01/harbor%20at%20dusk.jpg`.' => [
        ref_is('![A harbor](</media/2026/01/harbor at dusk.jpg>)', '<p><img src="/media/2026/01/harbor%20at%20dusk.jpg" alt="A harbor" loading="lazy" decoding="async"></p>'),
        ref_has('![a](</m/a (b.png>)', 'src="/m/a%20(b.png"'),
    ],
    'When the image\'s address is the `/media/` address of a file in the site\'s media library, or its file name is the name the library keeps that file under, or the name that file was uploaded with, the image shows that file, wherever its address points.' => [
        ref_see('scripts/importers-runtime-test.php', 'A library image inside a link shows the library file'),
        ref_see('scripts/admin-media-runtime-test.php', 'An image named by the original upload name of a library file shows that file'),
        ref_see('scripts/media-library-names-runtime-test.php', "'upload name, on another host'"),
        ref_see('scripts/media-library-names-runtime-test.php', "'stored name'"),
        ref_see('scripts/media-library-names-runtime-test.php', "'/media/ address'"),
    ],
    'A file the Remote API stored is the exception: only its `/media/` address and the name the library keeps it under find it, never the name it was uploaded with, so a file sent through the API never takes the place of one of yours.' => [
        ref_see('_bonumark_stream/app/media-lookup.php', "' AND api_token_id IS NULL'"),
        ref_see('scripts/media-library-names-runtime-test.php', 'After the token\\\'s upload, the owner\\\'s post page still shows the owner\\\'s file'),
        ref_see('scripts/media-library-names-runtime-test.php', 'The owner\\\'s post finds the token\\\'s file by its stored name and by its /media/ address'),
        ref_see('scripts/media-library-names-runtime-test.php', 'The owner\\\'s post does not find a token\\\'s file by the name it was uploaded with'),
    ],
    'A file the Remote API stored before v0.8.8, or restored by an import, does not record that, and its upload name finds it as before.' => [
        // Migration 0043, new in v0.8.8, adds the column that records the
        // token, and a restore's record names no token.
        ref_see('_bonumark_stream/migrations/0043_media_api_token.php', 'media stored before this migration, record none'),
        ref_see('_bonumark_stream/app/portability.php', "' (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, image_variants_json, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at, trashed_at, trashed_by)"),
        ref_see('scripts/media-library-names-runtime-test.php', 'Its page shows the owner\\\'s upload, found by its upload name'),
    ],
    'A name matches only whole: a file whose name merely starts with it is not shown.' => [
        ref_see('scripts/media-library-names-runtime-test.php', "'a name that only starts like stored names'"),
        ref_see('scripts/media-library-names-runtime-test.php', "'a name holding %'"),
    ],
    'When several files match, the image shows the file at its address\'s `/media/` path or in the year and month folders its address names, and otherwise the newest.' => [
        // A file at the address's own /media/ path, or in the year and month
        // folders it names, is looked for first, then the newest by name.
        ref_see('_bonumark_stream/app/media-lookup.php', "\$candidates[] = trim(substr('/' . \$path, \$position + 1), '/');"),
        ref_see('_bonumark_stream/app/media-lookup.php', "if (preg_match('#(?:^|/)(\\d{4})/(\\d{2})/#', \$path, \$match) === 1) {"),
        ref_see('_bonumark_stream/app/media-lookup.php', "\$candidates[] = 'media/' . \$folder . \$basename;"),
        ref_see('_bonumark_stream/app/media-lookup.php', 'ORDER BY id DESC'),
        ref_see('scripts/media-library-names-runtime-test.php', "'upload name of two files'"),
    ],
    'A `%20` in the address counts as a space there, and each space in the file\'s own address is written as `%20`: `![Old](/media/2019/03/old%20harbor.png)` shows the library file `old harbor.png` at `/media/2019/03/old%20harbor.png`.' => [
        ref_see('scripts/importers-runtime-test.php', 'A file the library names harbor-at-dusk.png, named as Harbor at Dusk.png in angle brackets, shows that file, as the address written with %20'),
        ref_see('scripts/importers-runtime-test.php', 'A library file whose own name has a space, named without angle brackets by its path with a space or with %20, is written with %20, with its width and height'),
        ref_see('scripts/importers-runtime-test.php', 'A library file whose own name has a space, named in angle brackets by its path or by its name, is written with %20, with its width and height'),
    ],
    'In the About text of a Commenter\'s profile, in content sent through the Remote API, and in a post the Remote API created, whose front matter holds `remote_api: "1"`, only a file\'s `/media/` address and the name the library keeps it under find it; the name it was uploaded with does not.' => [
        ref_see('scripts/media-library-names-runtime-test.php', 'The Commenter\\\'s About text names a file by its upload name, and the profile does not show that file'),
        ref_see('scripts/media-library-names-runtime-test.php', 'The Commenter\\\'s images named by a stored name and by a /media/ address show those files'),
        ref_see('scripts/media-library-names-runtime-test.php', 'The post the API created is marked as one, remote_api: "1" in its stored front matter'),
        ref_see('scripts/media-library-names-runtime-test.php', 'After the owner uploads files with those names, the token\\\'s post page still shows the images as written'),
    ],
    'The Remote API refuses content with an image that names a library file any other way.' => [
        ref_see('scripts/media-library-names-runtime-test.php', 'whose image names a library file by its upload name, with HTTP 422 media_name_not_allowed'),
    ],
    'Otherwise, an image whose address is refused (see [Addresses](#addresses)) is left out.' => [
        ref_is('x ![a](javascript:alert(1)) y', '<p>x  y</p>'),
        ref_is('x ![a](//elsewhere.example/a.png) y', '<p>x  y</p>'),
    ],
    'A refused address whose path holds `/media/`, such as `//example.com/media/2026/01/harbor.jpg`, shows the site\'s file at that path only when the file exists.' => [
        ref_see('scripts/media-library-names-runtime-test.php', 'An image at //host/media/ whose file does not exist here is left out'),
        ref_see('scripts/media-library-names-runtime-test.php', 'An image at //host/media/ whose file exists here shows that file'),
    ],
    'An `<img>` tag in the text becomes an image too.' => [
        ref_is('<img src="/a.png" alt="A" title="T">', '<p><img src="/a.png" alt="A" loading="lazy" decoding="async" title="T"></p>'),
    ],
    'Its attributes are read alike in double and in single quotes: `<img src=\'/media/2026/01/harbor.jpg\' alt=\'A harbor\'>` shows the same image as `<img src="/media/2026/01/harbor.jpg" alt="A harbor">`.' => [
        ref_is("<img src='/media/2026/01/harbor.jpg' alt='A harbor'>", '<p><img src="/media/2026/01/harbor.jpg" alt="A harbor" loading="lazy" decoding="async"></p>'),
        ref_is('<img src="/media/2026/01/harbor.jpg" alt="A harbor">', '<p><img src="/media/2026/01/harbor.jpg" alt="A harbor" loading="lazy" decoding="async"></p>'),
        ref_is("<img src='/a.png' alt='A' title='T'>", '<p><img src="/a.png" alt="A" loading="lazy" decoding="async" title="T"></p>'),
        ref_has("<img data-src='/b.png' alt='B'>", 'src="/b.png"'),
        ref_has("<img srcset='/g.png 1x, /h.png 2x' alt='G'>", 'src="/g.png"'),
        ref_has("<img src='/a.png' data-src='/b.png' alt='A'>", 'src="/a.png"'),
        ref_has("<img src=\"/a.png\" alt='Mixed' title=\"T\">", 'src="/a.png" alt="Mixed" loading="lazy" decoding="async" title="T"'),
        // The same escaping: a value is read with its entities, and written
        // escaped once.
        ref_has("<img src='/q.png' alt='Say \"hi\" &amp; wave' title='Q&amp;A <draft'>", 'alt="Say &quot;hi&quot; &amp; wave" loading="lazy" decoding="async" title="Q&amp;A &lt;draft"'),
        ref_has('<img src="/q.png" alt="Say &quot;hi&quot; &amp; wave" title="Q&amp;A <draft">', 'alt="Say &quot;hi&quot; &amp; wave" loading="lazy" decoding="async" title="Q&amp;A &lt;draft"'),
        ref_is("<img src='javascript:alert(1)' alt='x'>", '<p></p>'),
        ref_is("<img alt='none'>", '<p></p>'),
    ],
    'A value without quotes counts as empty, so `<img src=/media/2026/01/harbor.jpg>` has no address and is removed.' => [
        ref_is('<img src=/media/2026/01/harbor.jpg>', '<p></p>'),
        ref_has('<img src=/a.png data-src="/b.png" alt="B">', 'src="/b.png"'),
        ref_is('<img src="/a.png" alt=Harbor title=T>', '<p><img src="/a.png" alt="Imported image" loading="lazy" decoding="async"></p>'),
    ],
    'Each attribute is read where its name first appears as a word followed by `=`, even inside a longer name or another attribute\'s value: in `<img data-src="/a.jpg" src="/b.jpg">`, `src` is `/a.jpg`, and a `data-title` before `title` is read as the title.' => [
        ref_has('<img data-src="/a.jpg" src="/b.jpg">', 'src="/a.jpg"'),
        ref_has('<img data-lazy-src="/c.png" src="/a.png" alt="A">', 'src="/c.png"'),
        ref_has('<img src="/a.png" data-title="DT" title="T">', 'title="DT"'),
        ref_has('<img src="/a.png" title="T" data-title="DT">', 'title="T"'),
        ref_has('<img src="/a.png" data-alt="DA" alt="A">', 'alt="DA"'),
        ref_has("<img alt='a src=\"/b.png\" c' src=\"/a.png\">", 'src="/b.png"'),
        // Only as a word: xtitle is not title.
        ref_has('<img src="/a.png" xtitle="X" title="T">', 'title="T"'),
    ],
    'Its address comes from `src`, or else from `data-src`, `data-lazy-src`, `data-original`, `data-full-url`, `data-large-file`, or the first entry of `srcset`.' => [
        ref_has('<img data-src="/b.png" alt="B">', 'src="/b.png"'),
        ref_has('<img data-lazy-src="/c.png" alt="C">', 'src="/c.png"'),
        ref_has('<img data-original="/d.png" alt="D">', 'src="/d.png"'),
        ref_has('<img data-full-url="/e.png" alt="E">', 'src="/e.png"'),
        ref_has('<img data-large-file="/f.png" alt="F">', 'src="/f.png"'),
        ref_has('<img srcset="/g.png 1x, /h.png 2x" alt="G">', 'src="/g.png"'),
        ref_has('<img src="/a.png" data-src="/b.png" alt="A">', 'src="/a.png"'),
    ],
    'Its `alt` and `title` are kept, and a missing or empty `alt` becomes "Imported image".' => [
        ref_has('<img src="/i.png" alt="I" title="T">', 'alt="I" loading="lazy" decoding="async" title="T"'),
        ref_has('<img src="/i.png">', 'alt="Imported image"'),
        ref_has('<img src="/i.png" alt="">', 'alt="Imported image"'),
    ],
    'An `<img>` tag without an address is removed.' => [
        ref_is('<img alt="none">', '<p></p>'),
    ],
    'Written in place of a link\'s or an image\'s address, an `<img>` tag is that address, in angle brackets, whatever it starts with: a link or an image whose address is written `<img/logo.png>` points at `img/logo.png`.' => [
        ref_is('[The logo](<img/logo.png>)', '<p><a href="img/logo.png">The logo</a></p>'),
        ref_is('[x](<img.png>)', '<p><a href="img.png">x</a></p>'),
        ref_is('[x](<IMG.png> "T")', '<p><a href="IMG.png" title="T">x</a></p>'),
        ref_is('![Logo](<img/logo.png> "Logo")', '<p><img src="img/logo.png" alt="Logo" loading="lazy" decoding="async" title="Logo"></p>'),
        ref_is("![Logo](\n<img/logo.png>)", '<p><img src="img/logo.png" alt="Logo" loading="lazy" decoding="async"></p>'),
        ref_is('[A clip](<img/clip.mp3>)', '<p><audio controls preload="metadata" src="img/clip.mp3"></audio></p>'),
        // As any address in angle brackets: its spaces are written as %20,
        // and one that is refused points at #.
        ref_has('[x](<img src=/m/a.jpg>)', 'href="img%20src=/m/a.jpg"'),
        ref_is('[x](<img src="/m/a.jpg">)', '<p><a href="#">x</a></p>'),
        // Elsewhere, and where no link or image takes it, it is a tag.
        ref_is('A <img src="/m/a.jpg" alt="A"> and [b](<img/b.png>).', '<p>A <img src="/m/a.jpg" alt="A" loading="lazy" decoding="async"> and <a href="img/b.png">b</a>.</p>'),
        ref_is('[](<img src="/m/a.jpg">)', '<p>[](<img src="/m/a.jpg" alt="Imported image" loading="lazy" decoding="async">)</p>'),
        ref_is('[x]( <img src="/m/a.jpg">)', '<p>[x]( <img src="/m/a.jpg" alt="Imported image" loading="lazy" decoding="async">)</p>'),
        ref_is('[x](<img src="/m/a.jpg"> "`t`")', '<p>[x](<img src="/m/a.jpg" alt="Imported image" loading="lazy" decoding="async"> "<code>t</code>")</p>'),
        ref_is('`[x](<img.png>)`', '<p><code>[x](&lt;img.png&gt;)</code></p>'),
    ],
    'To make an image a link, put it in a link\'s label: `[![A harbor at dusk](/media/2026/01/harbor.jpg)](https://example.com/)`.' => [
        ref_is('[![A harbor at dusk](/media/2026/01/harbor.jpg)](https://example.com/)', '<p><a href="https://example.com/"><img src="/media/2026/01/harbor.jpg" alt="A harbor at dusk" loading="lazy" decoding="async"></a></p>'),
    ],
    'Links and images accept these addresses:' => [
        ref_none('Leads in to the list of addresses.'),
    ],
    '`http:`, `https:`, `mailto:`, and `tel:` addresses, in any letter case;' => [
        ref_has('[a](HTTP://x.example/)', 'href="HTTP://x.example/"'),
        ref_has('[a](https://x.example/)', 'href="https://x.example/"'),
        ref_has('[a](mailto:n@example.com)', 'href="mailto:n@example.com"'),
        ref_has('[a](TEL:+1555)', 'href="TEL:+1555"'),
    ],
    'addresses on the site that start with `/`, such as `/about/`;' => [
        ref_has('[a](/about/)', 'href="/about/"'),
    ],
    'relative addresses that start with A–Z, a–z, or 0–9 and hold only those characters and `.`, `_`, `~`, `/`, `?`, `#`, `=`, `&`, `%`, `+`, and `-`, such as `media/2026/01/harbor.jpg`;' => [
        ref_has('[a](media/2026/01/harbor.jpg)', 'href="media/2026/01/harbor.jpg"'),
        ref_has('[a](a1._~/?#=&%+-)', 'href="a1._~/?#=&amp;%+-"'),
        ref_has('[a](a!b)', 'href="#"'),
        ref_has('[a](_a)', 'href="#"'),
    ],
    'a `#` followed by A–Z, a–z, 0–9, `_`, `-`, `:`, or `.`, such as `#a-level-2-heading`.' => [
        ref_has('[a](#a-level-2_heading:1.2)', 'href="#a-level-2_heading:1.2"'),
        ref_has('[a](#a!)', 'href="#"'),
    ],
    'A backslash in an address counts as `/`, and in an address in angle brackets or an image\'s address in parentheses, each space counts as `%20` and each tab as `%09`.' => [
        ref_has('[a](\\about\\)', 'href="/about/"'),
        ref_has('[a](<docs/my notes.html>)', 'href="docs/my%20notes.html"'),
        ref_has('![a](docs/my notes.png)', 'src="docs/my%20notes.png"'),
        ref_is('<img src="docs/my notes.png">', '<p></p>'),
        ref_has("[a](<docs/my\tnotes.html>)", 'href="docs/my%09notes.html"'),
        ref_has("![a](docs/my\tnotes.png)", 'src="docs/my%09notes.png"'),
    ],
    'Every other address is refused: a link to a refused address keeps its label but points at `#`, and an image with one is left out, unless it names a file of the media library (see [Images](#images)).' => [
        ref_is('[a](javascript:alert(1))', '<p><a href="#">a</a></p>'),
        ref_is('![a](data:image/png,x)', '<p></p>'),
        // The library is asked before a refused address leaves an image out.
        ref_see('_bonumark_stream/app/markdown.php', '$resolved = bms_media_resolve_existing_public_relative_from_url($rawSrc);'),
        ref_see('scripts/media-library-names-runtime-test.php', 'An image at //host/media/ whose file exists here shows that file'),
    ],
    'Refused addresses include other schemes, such as `javascript:`, `data:`, and `ftp:`; addresses that start with `//`; and addresses without a scheme whose path starts with `./` or has a `..` part, also when it is written as `%2e%2e`.' => [
        ref_has('[a](data:text/html,x)', 'href="#"'),
        ref_has('[a](ftp://x.example/)', 'href="#"'),
        ref_has('[a](//x.example/)', 'href="#"'),
        ref_has('[a](./x)', 'href="#"'),
        ref_has('[a](/a/../b)', 'href="#"'),
        ref_has('[a](a/../b)', 'href="#"'),
        ref_has('[a](/a/%2e%2e/b)', 'href="#"'),
        ref_has('[a](<javascript:alert(1) x>)', 'href="#"'),
        // An address with a scheme keeps its .. parts, and a query is not
        // part of the path.
        ref_has('[a](https://example.com/a/../b)', 'href="https://example.com/a/../b"'),
        ref_has('[a](HTTP://example.com/a/%2e%2e/b)', 'href="HTTP://example.com/a/%2e%2e/b"'),
        ref_has('[a](/a?x=../b)', 'href="/a?x=../b"'),
    ],
    'Text is shown as typed: `<`, `>`, and `&` are escaped, so an HTML tag appears as text.' => [
        ref_is('a <b>c</b> & d', '<p>a &lt;b&gt;c&lt;/b&gt; &amp; d</p>'),
    ],
    'This holds for alt text and titles too: `![Q&A](/media/qa.png "Q&A <draft>")` shows `Q&A` and `Q&A <draft>`.' => [
        ref_is('![Q&A](/media/qa.png "Q&A <draft>")', '<p><img src="/media/qa.png" alt="Q&amp;A" loading="lazy" decoding="async" title="Q&amp;A &lt;draft&gt;"></p>'),
        ref_has('[l](/x "Q&A")', 'title="Q&amp;A"'),
    ],
    'The exceptions are `<img>` tags (see [Images](#images)) and the imported HTML tidied below.' => [
        ref_has('<img src="/a.png" alt="A">', '<img src="/a.png" alt="A"'),
        ref_is('<picture><img src="/p.png" alt="P"></picture>', '<p><img src="/p.png" alt="P" loading="lazy" decoding="async"></p>'),
    ],
    'Character references such as `&amp;`, `&copy;`, and `&#8212;` are shown as typed, in the alt text and titles of Markdown images and links too: type the character itself.' => [
        ref_is('&amp; &copy; &#8212;', '<p>&amp;amp; &amp;copy; &amp;#8212;</p>'),
        ref_has('![&copy;](/i.png "&amp;")', 'alt="&amp;copy;"'),
        ref_has('![&copy;](/i.png "&amp;")', 'title="&amp;amp;"'),
        ref_has('[l](/x "&copy;")', 'title="&amp;copy;"'),
    ],
    'The exception is the non-breaking space outside code: the character itself, `&nbsp;`, `&#160;`, and `&#xA0;` all become ordinary spaces.' => [
        ref_is("a\u{00A0}b&nbsp;c&#160;d&#xA0;e", '<p>a b c d e</p>'),
        ref_is("a&nbsp;b `c&nbsp;d`", '<p>a b <code>c&amp;nbsp;d</code></p>'),
    ],
    'In an `<img>` tag, references in the attributes become their characters, as in HTML: `<img src="/a.png" alt="&copy; 2026">` has the alt text `© 2026`.' => [
        ref_is('<img src="/a.png" alt="&copy; 2026">', '<p><img src="/a.png" alt="© 2026" loading="lazy" decoding="async"></p>'),
        ref_has('<img src="/a.png" alt="A" title="Q&amp;A &#8212; x">', 'title="Q&amp;A — x"'),
        // Read with its reference and written escaped once: the same address.
        ref_has('<img src="/a.png?x=1&amp;y=2" alt="A">', 'src="/a.png?x=1&amp;y=2"'),
    ],
    'Quotation marks, apostrophes, and dashes are shown as typed.' => [
        ref_is("\"q\" 'a' -- ---x", "<p>\"q\" 'a' -- ---x</p>"),
    ],
    'Nothing becomes a curly quote or a dash.' => [
        ref_is("It's \"fine\" -- or --- not...", "<p>It's \"fine\" -- or --- not...</p>"),
    ],
    'An HTML comment is shown as text.' => [
        ref_is('<!-- c -->', '<p>&lt;!-- c --&gt;</p>'),
    ],
    'Before the Markdown is read, imported HTML outside code is tidied: `<noscript>` elements and WordPress image comments (`<!-- wp:image -->`) are removed, a `<picture>` element becomes its image, and a `<figure>` element that holds images becomes just those images, without its caption.' => [
        ref_has("```\n<noscript>n</noscript>\n```", '&lt;noscript&gt;n&lt;/noscript&gt;'),
        ref_lacks('<noscript><img src="/n.png"></noscript>x', 'n.png'),
        ref_lacks("<!-- wp:image -->\n<img src=\"/w.png\" alt=\"w\">\n<!-- /wp:image -->", 'wp:image'),
        ref_has('<picture><source srcset="/s.webp"><img src="/p.png" alt="P"></picture>', 'src="/p.png"'),
        ref_lacks('<picture><source srcset="/s.webp"><img src="/p.png" alt="P"></picture>', 'picture'),
        ref_lacks('<figure><img src="/f.png" alt="F"><figcaption>Cap</figcaption></figure>', 'Cap'),
        ref_has('<figure><img src="/f.png" alt="F"><figcaption>Cap</figcaption></figure>', 'src="/f.png"'),
    ],
    'Code inside such an element goes with it.' => [
        ref_is('<noscript>`n&nbsp;`</noscript>x', '<p>x</p>'),
        ref_is('<figure>`c`<img src="/f.png" alt="F"></figure>', '<p><img src="/f.png" alt="F" loading="lazy" decoding="async"></p>'),
    ],
    'A `<picture>` element that holds no image is removed with everything in it, and a `<figure>` element that holds none loses only its own tags.' => [
        ref_is('before <picture>Text *em* `c`</picture> after', '<p>before  after</p>'),
        ref_is("<picture>\n\nPara one\n\n- item\n\n</picture>\nafter", '<p>after</p>'),
        ref_is('a <figure>Text *em* `c`</figure> b', '<p>a Text <em>em</em> <code>c</code> b</p>'),
        ref_is('<figure><blockquote>Quote</blockquote><figcaption>Cap</figcaption></figure>', '<p>&lt;blockquote&gt;Quote&lt;/blockquote&gt;&lt;figcaption&gt;Cap&lt;/figcaption&gt;</p>'),
    ],
    'Strikethrough (`~~text~~`), reference links (`[label][1]`), footnotes (`[^1]`), and task-list boxes (`- [ ]`): shown as typed.' => [
        ref_is('~~s~~ [l][1] [^1]', '<p>~~s~~ [l][1] [^1]</p>'),
        ref_is('- [ ] task', '<ul><li>[ ] task</li></ul>'),
    ],
    'Headings underlined with `===` or `---`: the underline joins the paragraph as text.' => [
        ref_is("T\n===", '<p>T ===</p>'),
        ref_is("T\n---", '<p>T ---</p>'),
    ],
    'Backslash escapes: the backslash is shown, and the character after it keeps its meaning.' => [
        ref_is('\\# a \\*b*', '<p>\\# a \\<em>b</em></p>'),
    ],
    'A backslash at the end of a line as a line break: end the line with two spaces instead.' => [
        ref_is("a\\\nb", '<p>a\\ b</p>'),
        ref_is("a  \nb", "<p>a<br>\nb</p>"),
    ],
    'Indented code blocks: use a fence.' => [
        ref_is("x\n\n    code", "<p>x</p>\n<p>code</p>"),
        ref_is("```\n    code\n```", '<pre><code>    code</code></pre>'),
    ],
];

$passed = 0;
$failed = 0;
function ref_check(bool $condition, string $label, string $detail = ''): void
{
    global $passed, $failed;
    if ($condition) {
        $passed++;
        echo 'PASS ' . $label . "\n";
        return;
    }
    $failed++;
    echo 'FAIL ' . $label . ($detail !== '' ? "\n     " . $detail : '') . "\n";
}

$document = is_file($documentPath) ? (string)file_get_contents($documentPath) : '';
$sentences = ref_sentences($document);
$keys = [];
foreach (array_keys($claims) as $key) {
    $keys[ref_normal((string)$key)] = true;
}
$unchecked = array_values(array_filter($sentences, static fn(string $sentence): bool => !isset($keys[$sentence])));
$counted = array_count_values($sentences);
$stale = array_values(array_filter(array_keys($keys), static fn(string $key): bool => !isset($counted[$key])));
$repeated = array_keys(array_filter($counted, static fn(int $count): bool => $count > 1));
ref_check(count($sentences) > 100, 'The reference has its sentences: ' . count($sentences));
ref_check($unchecked === [], 'Each sentence of the reference has its checks here', 'Without checks: ' . implode(' | ', $unchecked));
ref_check($stale === [], 'Each sentence checked here is a sentence of the reference', 'Not in the reference: ' . implode(' | ', $stale));
ref_check($repeated === [], 'Each sentence of the reference appears once', 'Repeated: ' . implode(' | ', $repeated));

$files = [];
foreach ($claims as $sentence => $checks) {
    $short = (string)preg_replace('/^(.{69}).{2,}$/su', '$1…', $sentence);
    foreach ($checks as [$kind, $subject, $expected]) {
        if ($kind === 'none') {
            continue;
        }
        if ($kind === 'see') {
            $base = str_starts_with($subject, '_bonumark_stream/') ? $source : $repository;
            $files[$base . '/' . $subject] ??= is_file($base . '/' . $subject) ? (string)file_get_contents($base . '/' . $subject) : '';
            ref_check(str_contains($files[$base . '/' . $subject], $expected), $short . ' ' . $subject . ' holds ' . ref_show($expected));
            continue;
        }
        $html = bms_markdown_to_html($subject, $kind === 'public');
        $label = $short . ' ' . ref_show($subject);
        if ($kind === 'has') {
            ref_check(str_contains($html, $expected), $label . ' holds ' . ref_show($expected), 'Rendered: ' . ref_show($html));
        } elseif ($kind === 'lacks') {
            ref_check(!str_contains($html, $expected), $label . ' lacks ' . ref_show($expected), 'Rendered: ' . ref_show($html));
        } else {
            ref_check($html === $expected, $label . ($kind === 'public' ? ' is published as ' : ' renders ') . ref_show($expected), 'Rendered: ' . ref_show($html));
        }
    }
}

echo 'Markdown reference test: ' . $passed . ' passed, ' . $failed . ' failed.' . "\n";
exit($failed === 0 ? 0 : 1);
