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
 * Work 88B: links in square brackets, as in [[note](address)]. The "[" before
 * a link shows on the public page, as in the editor's panes: the corpus case
 * link-in-brackets, and 12,000 generated texts that the page and
 * mdRenderMarkdown() must read alike. Among them are addresses right after a
 * letter outside A to Z, which are links (the corpus case
 * address-after-letters).
 *
 * Work 89: bold and italics that end in a bare address. The address ends
 * before the marks that close what was opened before it, and an address
 * without such an opening keeps its own: the corpus case address-in-marks,
 * each kind of mark around an address in every place, and 12,000 generated
 * texts in six scripts that the page and mdRenderMarkdown() must read alike.
 *
 * Work 65A: what readers see in a post.
 *
 * - Item 1, line breaks: a paragraph line that ends in two or more spaces
 *   ends in a line break, as the editor writes a typed one. Only regular
 *   spaces count, as in CommonMark: a non-breaking space, typed or written
 *   as &nbsp;, &#160;, or &#xA0;, does not. The corpus cases
 *   paragraph-lines, paragraph-breaks, and paragraph-nbsp-ends must render
 *   7afeee0's HTML with their breaks, and further inputs check spaces,
 *   tabs, and non-breaking spaces, the last line, quotes, code in a quote,
 *   bold, code spans, links, images, raw images, bare links, imported
 *   image HTML, and escaping; where a break falls inside a code span, an
 *   attribute, a title, or a link's text, it reads as a space, as before.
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
 * - Item 5, two rules made plain: an address in angle brackets, as in
 *   [text](<address>), is read, spaces and parentheses included, in links,
 *   images, images inside links, and media links, on one line, as
 *   CommonMark reads it: one that runs on to the next line is not read, and
 *   its link or image stays text. Each space in it is written as %20 in
 *   href and src, as CommonMark writes it, and spaces at its ends are left
 *   out, as before. A bare address ends before a quotation mark or an
 *   angle bracket, and one that ends in & keeps it, shown once.
 *   The corpus cases
 *   link-angle-brackets, link-angle-lines, and bare-address-ends must
 *   render 7afeee0's HTML with each of these. The first line keeps the
 *   rule 213602e has: on the public page, a first line of just # takes its
 *   text from the next line with text, and the two are left out together,
 *   so the corpus case leading-lone-hash renders 7afeee0's HTML unchanged.
 *   Further inputs check titles, escaping with quotes, <, >, and &,
 *   javascript: and data: addresses, and long addresses. Node.js checks
 *   that MD_ANGLE and MD_BARE_ADDRESS in assets/editor.js read what the
 *   server reads from 6,000 generated inputs each, MD_ANGLE in a
 *   paragraph's text as the editor holds it, where neither reads an
 *   address whose brackets hold a new line, and that mdAngleUrl() writes
 *   what bms_markdown_angle_url() writes from 6,000 more.
 * - Item 6, heading ids: they stay as they were, so links to a heading's
 *   anchor keep working. An id is made from the heading as written, its
 *   link addresses and titles included, whatever the heading shows. Every
 *   corpus case must keep the headings and ids 7afeee0 gave it, with and
 *   without the first H1, and headings with links, with each address and
 *   title items 1 to 5 change, must keep the ids 213602e gave them.
 *
 * Work 65D:
 *
 * - Item 2: a raw <img> tag's attributes in single quotes are read as in
 *   double quotes. The corpus case inline-img-quotes must render 7afeee0's
 *   HTML with its two single-quoted images shown.
 * - Item 3: on the public page, a first line with spaces or a tab before
 *   its # is text, as it is further down and as bms_first_heading()
 *   reads it, so it is no longer left out. A # at the start of the first
 *   line, after blank lines too, is left out as before. The corpus case
 *   leading-indented-title must render 7afeee0's HTML with its first line
 *   shown on the public page.
 * - Item 4: the editor reads long runs of spaces in time that grows in
 *   step with them, with the same results. Node.js runs each helper of
 *   assets/editor.js that replaced a pattern whose time grew with the
 *   square of such a run, and MD_IMAGE and MD_TABLE_DIVIDER, over 8,000
 *   generated texts each, against the patterns before them, and then on
 *   runs of 40,000 and 160,000 spaces, with mdRenderMarkdown().
 * - Item 5: the editor shows the images the public page shows where an
 *   image's address without angle brackets goes on over the next line, and
 *   where an address in angle brackets starts on the line after the "(".
 *   The corpus case image-address-lines holds both, and an address over a
 *   line break, which stays text. Node.js runs mdRenderMarkdown() on 6,000
 *   generated paragraphs, and each must show the images, with the same
 *   address, alt text, and title, that bms_markdown_to_html() shows.
 * - Item 6: an <img> tag written in place of a link's or an image's address
 *   is that address, in angle brackets, whatever it starts with, and one
 *   that no link or image takes is an image, as elsewhere. The corpus case
 *   inline-img-addresses must render 7afeee0's HTML with its link, image,
 *   and audio player shown. Node.js runs mdRenderMarkdown() on 6,000
 *   generated paragraphs with such tags, and each must show the images,
 *   links, and media players, with the same addresses, text, and titles,
 *   that bms_markdown_to_html() shows.
 * - Item 8: each space in an image's address without angle brackets is
 *   written as %20, as in angle brackets. The corpus case
 *   image-address-lines must render 7afeee0's HTML with its wrapped
 *   address written so; the angle bracket checks below hold one written on
 *   one line.
 * - Item 9: each tab in an address in angle brackets, or in an image's
 *   address, is written as %09, as each space is written as %20, by
 *   bms_markdown_to_html() and by mdRenderMarkdown().
 *
 * Work 65G, item 5: heading ids.
 *
 * - A heading's id is made from its text as written, with each link as its
 *   label alone, without its address and title, and with each tag read as
 *   a space. A heading whose id this changes, one that held a link's
 *   address or title or joined two words across a tag, keeps its old id as
 *   a second anchor: an empty element at the start of the heading, which
 *   shows nothing. Where the new id is the id another heading of the same
 *   text has, the heading keeps its old id alone.
 * - Every corpus case keeps the ids 7afeee0 gave it, as its id or as its
 *   second anchor; only the corpus case heading-inline gets a new id.
 * - The 842 headings of scripts/fixtures/markdown-heading-ids.json must
 *   render the ids bf5ea7a gave them, each as its id and with no second
 *   anchor, apart from the 338 the file names a new id for, which must have
 *   the new id and the old one as their second anchor.
 * - A heading without images, media, or tags gets the id of the text it
 *   shows, on the pinned headings and on 4,000 generated ones. With each
 *   tag read as a space, 20,000 generated headings keep the letters and
 *   digits of their old ids, in order.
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
    // Item 5: an address in angle brackets is read, spaces and parentheses
    // included, and each space is written as %20.
    'link-angle-brackets' => [
        'See [the draft](&lt;<a href="https://example.com/docs/my">https://example.com/docs/my</a> draft (v2)&gt; "Draft &amp; &lt;notes&gt;") and [Episode two](&lt;/media/episode two.mp3&gt;) here.' => 'See <a href="https://example.com/docs/my%20draft%20(v2)" title="Draft &amp; &lt;notes&gt;">the draft</a> and <audio controls preload="metadata" src="/media/episode%20two.mp3"></audio> here.',
        '<p> and <a href="#">.png&gt;)</a> after.</p>' => '<p><img src="/media/2026/01/harbor%20at%20dusk.jpg" alt="A harbor &amp; a boat" loading="lazy" decoding="async" title="Evening (late)"> and <a href="https://example.com/maps"><img src="https://example.com/map%20(world).png" alt="Map" loading="lazy" decoding="async"></a> after.</p>',
    ],
    // Item 5: an address in angle brackets runs on to the next line of its
    // paragraph, where the new line reads as a space; after a line break
    // (item 1) it is text.
    // An image whose address in angle brackets runs on to the next line
    // stays text, as its link does, and as the editor shows it: 7afeee0
    // left the image out.
    'link-angle-lines' => [
        '"Split") and  here.' => '"Split") and ![a split image](&lt;/media/2026/01/split half.jpg&gt;) here.',
        '<a href="https://example.com/a">https://example.com/a</a> b.html&gt;) stays text.' => '<a href="https://example.com/a">https://example.com/a</a><br>' . "\n" . 'b.html&gt;) stays text.',
    ],
    // Work 65D's case for its item 5, as this Work's rules read it: an
    // image's address in angle brackets is read (item 5), here on the line
    // after the "(", and an image whose address holds a line break (item 1)
    // stays text. 7afeee0 left the first out and showed the second.
    'image-address-lines' => [
        'and  here.' => 'and <img src="/media/2026/01/pier.jpg" alt="a pier" loading="lazy" decoding="async"> here.',
        '<p>A <img src="/media/2026/01/broken photo.jpg" alt="broken image" loading="lazy" decoding="async"> stays text.' => '<p>A ![broken image](/media/2026/01/broken<br>' . "\n" . 'photo.jpg) stays text.',
    ],
    // Item 1: only regular spaces end a line in a line break, not
    // non-breaking spaces, typed or written as &nbsp; or &#160;.
    'paragraph-nbsp-ends' => [
        'after one last line' => "after one<br>\nlast line",
        'after one quoted end' => "after one<br>\nquoted end",
    ],
    // Item 5: a bare address ends before a quotation mark or an angle
    // bracket, and one that ends in & keeps it, shown once.
    'bare-address-ends' => [
        '&lt;<a href="https://example.com/wrapped&amp;gt">https://example.com/wrapped&gt</a>;' => '&lt;<a href="https://example.com/wrapped">https://example.com/wrapped</a>&gt;',
        '<a href="https://example.com/said&quot;hello&quot;">https://example.com/said"hello"</a>' => '<a href="https://example.com/said">https://example.com/said</a>"hello"',
        '<a href="https://example.com/tag&lt;b&amp;gt">https://example.com/tag&lt;b&gt</a>;' => '<a href="https://example.com/tag">https://example.com/tag</a>&lt;b&gt;',
        '<a href="https://example.com/q&amp;amp">https://example.com/q&amp</a>;' => '<a href="https://example.com/q&amp;">https://example.com/q&amp;</a>',
    ],
];

// Work 65D: the corpus cases this Work changes, as Work 65A's above. A
// case both Works change takes Work 65A's pieces first.
$work65d = [
    // Item 2: a raw <img> tag's attributes in single quotes are read as in
    // double quotes.
    'inline-img-quotes' => [
        'Single: , double:' => 'Single: <img src="/media/single.jpg" alt="Single &amp; &quot;quoted&quot;" loading="lazy" decoding="async" title="Single title">, double:',
        'and lazy . End' => 'and lazy <img src="/media/lazy-single.jpg" alt="Lazy" loading="lazy" decoding="async">. End',
    ],
    // Item 3: on the public page, a first line with spaces before its # is
    // text, as it is further down; without the first H1 left out, nothing
    // changes.
    'leading-indented-title' => [
        'public' => ['<p>Alpha paragraph.</p>' => "<p># Leading title</p>\n<p>Alpha paragraph.</p>"],
        'plain' => [],
    ],
    // Item 8: each space in an image's address without angle brackets is
    // written as %20, here where the address goes on over the next line,
    // which the page joins to it with a space.
    'image-address-lines' => [
        'src="/media/2026/01/wrapped photo.jpg"' => 'src="/media/2026/01/wrapped%20photo.jpg"',
    ],
    // Item 6: an <img> tag in place of a link's or an image's address is
    // that address, in angle brackets.
    'inline-img-addresses' => [
        'See [the logo](),  and [a clip](),' => 'See <a href="img/logo.png">the logo</a>, <img src="img/logo.png" alt="Logo" loading="lazy" decoding="async" title="Logo"> and <audio controls preload="metadata" src="img/clip.mp3"></audio>,',
    ],
];

// Work 65G: the corpus cases this Work changes, as Work 65A's above.
$work65g = [
    // Item 5: a heading's id leaves out a link's address and title, and the
    // heading keeps its old id as a second, empty anchor at its start.
    'heading-inline' => [
        '<h2 id="heading-with-link-https-example-com-h-h-title-and-code-end">' => '<h2 id="heading-with-link-and-code-end"><span id="heading-with-link-https-example-com-h-h-title-and-code-end"></span>',
    ],
];

// Work 66D: the corpus cases this Work changes, as Work 65A's above.
$work66d = [
    // Item 6: code keeps a non-breaking space as typed.
    'code-nbsp' => ['<code>keep this line' => "<code>keep\u{00A0}this line"],
    // Item 7: a video on another site is a plain link with its text.
    'inline-remote-media' => ['<video controls preload="metadata" src="https://example.com/media/remote-clip.mp4"></video>' => '<a href="https://example.com/media/remote-clip.mp4">A remote clip</a>'],
];

// Work 87: the corpus cases this Work changes, as Work 65A's above. An
// underscore inside a word, which paired up before, shows as typed.
$work87 = [
    'inline-emphasis' => ['snake<em>case</em>word' => 'snake_case_word'],
    'inline-word-underscores' => [
        'max<em>input</em>vars' => 'max_input_vars',
        '@john<em>doe and @jane</em>roe' => '@john_doe and @jane_roe',
        '#my<em>long</em>tag' => '#my_long_tag',
        'wp<em>content/up</em>loads/' => 'wp_content/up_loads/',
        '<em>a</em>b<em> and <code>x_y</code></em>z<em> count, <strong>but </em>not_ here</strong>' => '<em>a_b</em> and <code>x_y</code><em>z</em> count, <strong>but <em>not</em> here</strong>',
    ],
    'word-underscores-everywhere' => [
        'A my<em>long</em>tag <em>here</em>' => 'A my_long_tag <em>here</em>',
        'An up<em>load</em>s item' => 'An up_load_s item',
        '<th>max<em>input</em>vars</th>' => '<th>max_input_vars</th>',
        '<td>a<em>b</em>c</td><td>__d_e__</td>' => '<td>a_b_c</td><td><strong>d_e</strong></td>',
        '<a href="/a<em>b</em>c">snake<em>case</em>link' => '<a href="/a_b_c">snake_case_link',
        "caf\u{00E9}<em>du</em>coin" => "caf\u{00E9}_du_coin",
        "\u{0434}\u{043E}\u{043C}<em>\u{0438}</em>\u{0441}\u{0430}\u{0434}" => "\u{0434}\u{043E}\u{043C}_\u{0438}_\u{0441}\u{0430}\u{0434}",
    ],
];

// Work 88B: the corpus cases this Work changes, as Work 65A's above. A square
// bracket before a link, which was left out, shows as typed, and an address
// right after a letter outside A to Z is a link.
$work88b = [
    'address-after-letters' => [
        "\u{4EAC}https://example.com/tokyo" => "\u{4EAC}<a href=\"https://example.com/tokyo\">https://example.com/tokyo</a>",
        "\u{00E9}https://example.com/cafe" => "\u{00E9}<a href=\"https://example.com/cafe\">https://example.com/cafe</a>",
        "\u{0442}https://example.com/site" => "\u{0442}<a href=\"https://example.com/site\">https://example.com/site</a>",
    ],
    'link-in-brackets' => [
        'A <a href="https://example.com/note">note</a>]' => 'A [<a href="https://example.com/note">note</a>]',
        '[sic]<a href="https://example.com/source">' => '[sic][<a href="https://example.com/source">',
        ', <a href="/one">one</a>' => ', [<a href="/one">one</a>',
        '<a href="/three">see  three</a> for more]' => '[see <a href="/three">three</a> for more]',
        ', <a href="/four">' => ', [<a href="/four">',
        '<a href="/five">alone  five</a>' => '[ alone <a href="/five">five</a>',
        '<th><a href="/cell">' => '<th>[<a href="/cell">',
        '<a href="/e">d  e</a>]' => '[d <a href="/e">e</a>]',
    ],
];

// Work 89: the corpus case this Work adds, which had tags inside its
// addresses at 7afeee0, as it renders between the Alpha and Omega paragraphs.
$linked = static fn(string $address): string => '<a href="' . $address . '">' . $address . '</a>';
$to = static fn(string $path): string => $linked('https://example.com/' . $path);
$archive = $linked('https://web.archive.org/web/*/example.com');
$work89 = [
    'address-in-marks' => '<p><strong>see ' . $to('a') . '</strong> and <strong>see ' . $to('b') . '</strong>, then <strong>see ' . $to('c') . '.</strong> and <em><strong>' . $to('d') . '</strong></em> or <em>see ' . $to('e') . '</em> or <strong>see ' . $to('f') . "</strong>.</p>\n"
        . "<p><strong>\u{6771}\u{4EAC}" . $to('g') . "</strong>\u{3067}\u{3059}, <strong>" . $to('h') . '</strong>,<strong>' . $to('i') . '</strong> and <strong>one ' . $to('j') . ' and <a href="/k_l">two_</a> <code>**</code> ' . $to('m') . "</strong></p>\n"
        . '<p>' . $archive . ', ' . $to('*') . ', <em>see</em> ' . $archive . ', ' . $to('n_') . ' and ' . $to('__o__') . ' keep theirs, <em>and ' . $archive . ' does too</em>, as <strong>' . $to('*') . "</strong>.</p>\n"
        . '<ul><li><strong>see ' . $to('p') . '</strong></li><li><em>' . $to('q') . "</em></li></ul>\n"
        . '<blockquote><p><em>see ' . $to('r') . "</em></p></blockquote>\n"
        . '<h2 id="a-https-example-com-s">A <strong>' . $to('s') . "</strong></h2>\n"
        . '<div class="markdown-table-wrap"><table><thead><tr><th><strong>' . $to('t') . '</strong></th><th>b</th></tr></thead><tbody><tr><td><code>**https://example.com/u**</code></td><td><em>see ' . $to('v') . "</em></td></tr></tbody></table></div>\n"
        . '<p>End of addresses in marks.</p>',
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
    if (isset($work89[$id])) {
        $expected = '<p>' . CORPUS_ALPHA . "</p>\n" . $work89[$id] . "\n<p>" . CORPUS_OMEGA . '</p>';
        renderer_check($now['public'] === $expected && $now['plain'] === $expected, 'Corpus case ' . $id . ' renders each address up to the marks that close around it, and the marks as bold and italics' . ($now['public'] === $expected ? '' : ' (' . json_encode($now['public'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')'));
        renderer_check(($before[$id]['public'] ?? null) !== null && $before[$id]['public'] !== $now['public'], 'Corpus case ' . $id . ' rendered broken links at 7afeee0 and renders differently now');
        continue;
    }
    if (isset($work65a[$id]) || isset($work65d[$id]) || isset($work65g[$id]) || isset($work66d[$id]) || isset($work87[$id]) || isset($work88b[$id])) {
        foreach (['public', 'plain'] as $mode) {
            $expected = (string)($before[$id][$mode] ?? '');
            $found = true;
            $works = [];
            foreach (['65A' => $work65a, '65D' => $work65d, '65G' => $work65g, '66D' => $work66d, '87' => $work87, '88B' => $work88b] as $work => $map) {
                if (!isset($map[$id])) {
                    continue;
                }
                // A case may name what changes in each mode apart.
                $pieces = is_array($map[$id]['public'] ?? null) ? $map[$id][$mode] : $map[$id];
                $was = $expected;
                $found = $found && count(array_filter(array_keys($pieces), static fn(string $from): bool => substr_count($was, $from) === 1)) === count($pieces);
                $expected = strtr($was, $pieces);
                $works[] = 'Work ' . $work;
            }
            renderer_check($found && $now[$mode] === $expected, 'Corpus case ' . $id . ' (' . $mode . ') renders as at 7afeee0, but for what ' . implode(' and ', $works) . ' changes' . ($now[$mode] === $expected ? '' : ' (' . json_encode($now[$mode], JSON_UNESCAPED_SLASHES) . ')'));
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

// Work 87: an underscore, or a run of them, with a letter or a digit on
// both sides is text. It neither opens nor closes bold or italics, and may
// stand inside them. Asterisks pair up inside words too.
$wordUnderscores = [
    'max_input_vars' => 'max_input_vars',
    '@john_doe and @jane_roe' => '@john_doe and @jane_roe',
    '#my_long_tag in wp_content/up_loads/' => '#my_long_tag in wp_content/up_loads/',
    'a__b__c, d___e___f and g____h____i' => 'a__b__c, d___e___f and g____h____i',
    '_word_ and __word__' => '<em>word</em> and <strong>word</strong>',
    '___word___' => '<em><strong>word</strong></em>',
    '____word____' => '__<strong>word</strong>__',
    '_a_b_' => '<em>a_b</em>',
    '__a_b__' => '<strong>a_b</strong>',
    '_a_b and c_d_' => '<em>a_b and c_d</em>',
    'un_believ_able and un*believ*able' => 'un_believ_able and un<em>believ</em>able',
    '**a_b** *c_d*' => '<strong>a_b</strong> <em>c_d</em>',
    '**_a_b_** *__c_d__*' => '<strong><em>a_b</em></strong> <em><strong>c_d</strong></em>',
    '_start_of' => '_start_of',
    'end_of_' => 'end_of_',
    'a _b_c d_ e' => 'a <em>b_c d</em> e',
    '(_a_), "_b_"; _c_.' => '(<em>a</em>), "<em>b</em>"; <em>c</em>.',
    'a-_b_-c/_d_/e' => 'a-<em>b</em>-c/<em>d</em>/e',
    '<_a_> &_b_&' => '&lt;<em>a</em>&gt; &amp;<em>b</em>&amp;',
    '[a link](https://example.com)_word_' => '<a href="https://example.com">a link</a><em>word</em>',
    '_word_[a link](/x)_word_' => '<em>word</em><a href="/x">a link</a><em>word</em>',
    '`c`_word_`d`' => '<code>c</code><em>word</em><code>d</code>',
    '_a_![b](/c.jpg)_d_' => '<em>a</em><img src="/c.jpg" alt="b" loading="lazy" decoding="async"><em>d</em>',
    '[a_b_c _d_](/x)' => '<a href="/x">a_b_c <em>d</em></a>',
    'x[_a_](/y)z' => 'x<a href="/y"><em>a</em></a>z',
    'https://example.com/a_b_c _d_' => '<a href="https://example.com/a_b_c">https://example.com/a_b_c</a> <em>d</em>',
    "caf\u{00E9}_\u{00E9}t\u{00E9}_x" => "caf\u{00E9}_\u{00E9}t\u{00E9}_x",
    "cafe\u{0301}_a_b" => "cafe\u{0301}_a_b",
    "\u{0434}\u{043E}\u{043C}_\u{0438}_\u{0441}\u{0430}\u{0434}" => "\u{0434}\u{043E}\u{043C}_\u{0438}_\u{0441}\u{0430}\u{0434}",
    "\u{6E2F}_\u{6771}\u{4EAC}_\u{6B69}" => "\u{6E2F}_\u{6771}\u{4EAC}_\u{6B69}",
    // A vowel sign after a letter is a part of the word.
    "\u{0928}\u{092E}\u{0938}\u{094D}\u{0924}\u{0947}_\u{0915}\u{093E}_\u{0918}\u{0930}" => "\u{0928}\u{092E}\u{0938}\u{094D}\u{0924}\u{0947}_\u{0915}\u{093E}_\u{0918}\u{0930}",
    "\u{0663}_\u{0664}_\u{0665} 1_2_3" => "\u{0663}_\u{0664}_\u{0665} 1_2_3",
    // An emoji is no letter, one made of a digit included.
    "\u{1F600}_a_\u{1F600} 1\u{FE0F}\u{20E3}_b_" => "\u{1F600}<em>a</em>\u{1F600} 1\u{FE0F}\u{20E3}<em>b</em>",
    "a_\nb_ c" => "a<em><br>\nb</em> c",
    // What begins inside bold or italic text ends inside it.
    '*a _b* c_' => '<em>a _b</em> c_',
];
foreach ($wordUnderscores as $markdown => $expected) {
    $html = bms_inline_markdown($markdown);
    renderer_check($html === $expected, 'Underscores in words: ' . json_encode($markdown, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' (' . $html . ')');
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
    // Only regular spaces end a line in a break, as in CommonMark: a
    // non-breaking space, typed or written as a reference, does not count,
    // though every other rule reads it as a space.
    'Two non-breaking spaces do not' => ["a\u{00A0}\u{00A0}\nb", '<p>a b</p>'],
    'A non-breaking space and a space do not' => ["a\u{00A0} \nb", '<p>a b</p>'],
    'A space and a non-breaking space do not' => ["a \u{00A0}\nb", '<p>a b</p>'],
    '&nbsp;, &#160;, &#xA0;, and &#xa0; do not' => ["a&nbsp;&nbsp;\nb&#160;&#160;\nc &#xA0;\nd&#xa0; \ne", '<p>a b c d e</p>'],
    'Two spaces after a non-breaking space do' => ["a\u{00A0}  \nb", "<p>a<br>\nb</p>"],
    'Two spaces after &nbsp; do' => ["a&nbsp;  \nb", "<p>a<br>\nb</p>"],
    'Spaces around a non-breaking space, two at the end, do' => ["a \u{00A0}  \nb", "<p>a<br>\nb</p>"],
    'In a quote, non-breaking spaces do not' => ["> a\u{00A0}\u{00A0}\n> b&nbsp; \n> c", '<blockquote><p>a b c</p></blockquote>'],
    'In a quote with a non-breaking space after each >, two spaces do' => [">\u{00A0}a  \n>&nbsp;b", "<blockquote><p>a<br>\nb</p></blockquote>"],
    'In a quote inside a quote, as written' => ["> > a\u{00A0} \n> > b  \n> > c", "<blockquote><blockquote><p>a b<br>\nc</p></blockquote></blockquote>"],
    'A non-breaking space still reads as a space elsewhere' => ["#\u{00A0}Head\n\n-&nbsp;item\n\n>&#160;quote", '<h1 id="head">Head</h1>' . "\n<ul><li>item</li></ul>\n<blockquote><p>quote</p></blockquote>"],
    'A code line keeps a non-breaking space as typed (Work 66D)' => ["```\ncode\u{00A0}&nbsp;\n```", "<pre><code>code\u{00A0}&amp;nbsp;</code></pre>"],
    'Lines stay in step where an imported picture becomes its image' => ["<picture><img src=\"/i.png\"></picture>\na\u{00A0}\u{00A0}\nb  \nc", '<p><img src="/i.png" alt="Imported image" loading="lazy" decoding="async"></p>' . "\n<p>a b<br>\nc</p>"],
    'Lines stay in step where an image comment holds a non-breaking space' => ["<!--&nbsp;wp:image -->\na&nbsp;&nbsp;\nb  \nc", "<p>a b<br>\nc</p>"],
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

// Work 65A, item 5: an address in angle brackets is read, as CommonMark
// reads [text](<address>): it can hold spaces and any parentheses, but not
// "<", ">", or a line break. Each space in it is written as %20 in href and
// src, as CommonMark writes it. [Markdown, the HTML it must render.]
$angles = [
    'A link' => ['[a](<https://example.com/a b (c)>)', '<p><a href="https://example.com/a%20b%20(c)">a</a></p>'],
    'A link with a title' => ['[t](<https://example.com/a b> "T (t)")', '<p><a href="https://example.com/a%20b" title="T (t)">t</a></p>'],
    'An image' => ['![Img](</media/a b (1).png>)', '<p><img src="/media/a%20b%20(1).png" alt="Img" loading="lazy" decoding="async"></p>'],
    'An image with a title' => ['![Img](</media/a b.png> "T (t)")', '<p><img src="/media/a%20b.png" alt="Img" loading="lazy" decoding="async" title="T (t)"></p>'],
    'An image inside a link' => ['[![Img](</media/a b.png>)](<https://example.com/b c>)', '<p><a href="https://example.com/b%20c"><img src="/media/a%20b.png" alt="Img" loading="lazy" decoding="async"></a></p>'],
    'An audio link' => ['[Episode](</media/my show (1).mp3>)', '<p><audio controls preload="metadata" src="/media/my%20show%20(1).mp3"></audio></p>'],
    'A video link' => ['[Clip](</media/a clip.mp4> "Clip")', '<p><video controls preload="metadata" src="/media/a%20clip.mp4"></video></p>'],
    'Each space, two in a row too' => ['[a](<https://example.com/a  b c>) and ![b](</media/x  y z.png>)', '<p><a href="https://example.com/a%20%20b%20c">a</a> and <img src="/media/x%20%20y%20z.png" alt="b" loading="lazy" decoding="async"></p>'],
    'A %20 typed stays as typed' => ['[a](<https://example.com/a%20b c>)', '<p><a href="https://example.com/a%20b%20c">a</a></p>'],
    'A relative address with a space now points there' => ['[a](<docs/my notes.html>) and ![b](<pics/a b.png>)', '<p><a href="docs/my%20notes.html">a</a> and <img src="pics/a%20b.png" alt="b" loading="lazy" decoding="async"></p>'],
    'A ../ address with a space still points nowhere' => ['[a](<../a b>) and [b](<%2e%2e/a b>) and ![c](<../c d.png>) end', '<p><a href="#">a</a> and <a href="#">b</a> and  end</p>'],
    'Spaces at the ends are left out, as before' => ['[a](<  /x y  >) and ![b](< /m n.png >)', '<p><a href="/x%20y">a</a> and <img src="/m%20n.png" alt="b" loading="lazy" decoding="async"></p>'],
    // Work 65D, item 8: as in angle brackets.
    'Without angle brackets, each space in an image address is written as %20 too' => ['![b](/media/a b.png)', '<p><img src="/media/a%20b.png" alt="b" loading="lazy" decoding="async"></p>'],
    'A parenthesis without its pair' => ['[a](<https://example.com/a(b>) after', '<p><a href="https://example.com/a(b">a</a> after</p>'],
    'An image with a ) without its pair' => ['![a](</media/a)b.png>) after', '<p><img src="/media/a)b.png" alt="a" loading="lazy" decoding="async"> after</p>'],
    'Spaces around the brackets and inside them' => ['[a](< https://example.com/ >) and ![b]( </media/b c.png> )', '<p><a href="https://example.com/">a</a> and <img src="/media/b%20c.png" alt="b" loading="lazy" decoding="async"></p>'],
    'An empty address points nowhere, as before' => ['[a](<>) and ![b](<>) after', '<p><a href="#">a</a> and  after</p>'],
    'A "<" inside is no angle address, as before' => ['[a](<x<y>)', '<p><a href="#">a</a></p>'],
    'A line break inside is no address' => ["[a](<x  \ny>)", "<p>[a](&lt;x<br>\ny&gt;)</p>"],
    // An address in angle brackets is on one line, as CommonMark reads it.
    'An address that runs on to the next line is not read' => ["[a](</x\ny>) and ![b](</m\nn.png>)", '<p>[a](&lt;/x y&gt;) and ![b](&lt;/m n.png&gt;)</p>'],
    'Nor one with a title after it' => ["[a](</x\ny> \"T\") and ![b](</m\nn.png> \"T\")", '<p>[a](&lt;/x y&gt; "T") and ![b](&lt;/m n.png&gt; "T")</p>'],
    'Nor one with a new line right after the "<"' => ["[a](<\n/x>) and ![b](<\n/m.png>)", '<p>[a](&lt; /x&gt;) and ![b](&lt; /m.png&gt;)</p>'],
    'Nor one inside a link' => ["[![b](</m\nn.png>)](<https://example.com/>)", '<p>[![b](&lt;/m n.png&gt;)](&lt;<a href="https://example.com/">https://example.com/</a>&gt;)</p>'],
    'Nor one in a quote' => ["> [a](</x\n> y>)", '<blockquote><p>[a](&lt;/x y&gt;)</p></blockquote>'],
    'A new line between the address and its title is a space, as before' => ["[a](<https://example.com/a b>\n\"T\")", '<p><a href="https://example.com/a%20b" title="T">a</a></p>'],
    'A new line between two addresses is a space' => ["[a](<x>)\n[b](<y>)", '<p><a href="x">a</a> <a href="y">b</a></p>'],
    'Text around an unread address keeps its emphasis and code' => ["**[a](</x\ny>)** and `[b](</z\nw>)`", '<p><strong>[a](&lt;/x y&gt;)</strong> and <code>[b](&lt;/z w&gt;)</code></p>'],
    'A raw image there reads as before' => ["[a](<img src=\"/i.png\"\nalt=\"x\">)", '<p>[a](<img src="/i.png" alt="x" loading="lazy" decoding="async">)</p>'],
    'Emphasis characters stay in the address' => ['[a](<https://example.com/*x* _y_>)', '<p><a href="https://example.com/*x*%20_y_">a</a></p>'],
    'In code, it is code' => ['`[a](<x>)`', '<p><code>[a](&lt;x&gt;)</code></p>'],
    'Code inside the brackets is no address, as before' => ['[a](<`x`>)', '<p>[a](&lt;<code>x</code>&gt;)</p>'],
    'A javascript: address points nowhere' => ['[a](<javascript:alert(1)>) after', '<p><a href="#">a</a> after</p>'],
    'A javascript: image is left out' => ['![a](<javascript:alert(1)>) after', '<p> after</p>'],
    'A data: address points nowhere' => ['[a](<data:text/html,x>) after', '<p><a href="#">a</a> after</p>'],
    'A data: image is left out' => ['![a](<data:image/png;base64,AAAA>) after', '<p> after</p>'],
    'A javascript: or data: address with spaces points nowhere' => ['[a](<javascript:alert(1) x>) [b](< javascript:alert(1)>) [c](<java script:alert(1)>) [d](<data:text/html,a b>) end', '<p><a href="#">a</a> <a href="#">b</a> <a href="#">c</a> <a href="#">d</a> end</p>'],
    'A javascript: or data: image with spaces is left out' => ['![a](<javascript:alert(1) x>)![b](<data:image/png;base64,AA AA>) end', '<p> end</p>'],
    'Escaped once: quotes, < and > typed as entities, and & with spaces' => ['[a](<https://example.com/a b?q="x y"&r=&lt;z&gt;>) and ![b](<https://example.com/c d?q="x y"&r=1>)', '<p><a href="https://example.com/a%20b?q=&quot;x%20y&quot;&amp;r=&amp;lt;z&amp;gt;">a</a> and <img src="https://example.com/c%20d?q=&quot;x%20y&quot;&amp;r=1" alt="b" loading="lazy" decoding="async"></p>'],
    'Escaped once: quotes and & in a link\'s address' => ['[a](<https://example.com/?q="x"&r=1> "t")', '<p><a href="https://example.com/?q=&quot;x&quot;&amp;r=1" title="t">a</a></p>'],
    'Escaped once: an apostrophe in a link\'s address' => ["[a](<https://example.com/'s>)", '<p><a href="https://example.com/&#039;s">a</a></p>'],
    'Escaped once: an entity typed in a link\'s address shows as typed' => ['[a](<https://example.com/&amp;>)', '<p><a href="https://example.com/&amp;amp;">a</a></p>'],
    'Escaped once: quotes and & in an image\'s address' => ['![a](<https://example.com/?q="x"&r=1>)', '<p><img src="https://example.com/?q=&quot;x&quot;&amp;r=1" alt="a" loading="lazy" decoding="async"></p>'],
    'Escaped once: an entity typed in an image\'s address shows as typed' => ['![a](<https://example.com/&amp;.png>)', '<p><img src="https://example.com/&amp;amp;.png" alt="a" loading="lazy" decoding="async"></p>'],
];
foreach ($angles as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Angle brackets: ' . $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}
$long = 'https://example.com/' . str_repeat('a&', 100000) . ' (b';
$html = bms_markdown_to_html('[a](<' . $long . '>) and ![i](<' . $long . '.png>) end', false);
$shown = htmlspecialchars(str_replace(' ', '%20', $long), ENT_QUOTES, 'UTF-8');
renderer_check($html === '<p><a href="' . $shown . '">a</a> and <img src="' . $shown . '.png" alt="i" loading="lazy" decoding="async"> end</p>', 'Angle brackets: addresses of 300,000 characters, with 100,000 "&", are read whole');

// Work 65A, item 5: a bare address ends before a space, a quotation mark,
// or an angle bracket, and its address and text are each escaped once.
$bare = [
    'A quotation mark ends it' => ['x https://example.com/x"y" z', '<p>x <a href="https://example.com/x">https://example.com/x</a>"y" z</p>'],
    'A "<" ends it' => ['x https://example.com/x<y> z', '<p>x <a href="https://example.com/x">https://example.com/x</a>&lt;y&gt; z</p>'],
    'A ">" ends it' => ['x https://example.com/x> z', '<p>x <a href="https://example.com/x">https://example.com/x</a>&gt; z</p>'],
    'An address in quotation marks' => ['x "https://example.com/q" z', '<p>x "<a href="https://example.com/q">https://example.com/q</a>" z</p>'],
    'An address in angle brackets' => ['x <https://example.com/q> z', '<p>x &lt;<a href="https://example.com/q">https://example.com/q</a>&gt; z</p>'],
    'An apostrophe stays part of it, as before' => ["x 'https://example.com/q' z", '<p>x \'<a href="https://example.com/q&#039;">https://example.com/q\'</a> z</p>'],
    'A & at its end stays, shown once' => ['x https://example.com/a&b& z', '<p>x <a href="https://example.com/a&amp;b&amp;">https://example.com/a&amp;b&amp;</a> z</p>'],
    'A full stop after a & is left out' => ['x https://example.com/a&. z', '<p>x <a href="https://example.com/a&amp;">https://example.com/a&amp;</a>. z</p>'],
    'An entity typed shows as typed, its ; left out' => ['x https://example.com/&lt;b&gt; z', '<p>x <a href="https://example.com/&amp;lt;b&amp;gt">https://example.com/&amp;lt;b&amp;gt</a>; z</p>'],
    'A quotation mark never reaches the address' => ['x https://x.example/"onmouseover="alert(1) z', '<p>x <a href="https://x.example/">https://x.example/</a>"onmouseover="alert(1) z</p>'],
    'A tag after it shows as text' => ['x https://example.com/<script>alert(1)</script> z', '<p>x <a href="https://example.com/">https://example.com/</a>&lt;script&gt;alert(1)&lt;/script&gt; z</p>'],
    'A ) closing a pair it opened stays, before a quotation mark' => ['x https://example.com/a_(b)" z', '<p>x <a href="https://example.com/a_(b)">https://example.com/a_(b)</a>" z</p>'],
];
foreach ($bare as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Bare addresses: ' . $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');
}
$long = 'https://example.com/' . str_repeat('a&', 200000);
$html = bms_markdown_to_html('x ' . $long . '"q" z', false);
$shown = htmlspecialchars($long, ENT_QUOTES, 'UTF-8');
renderer_check($html === '<p>x <a href="' . $shown . '">' . $shown . '</a>"q" z</p>', 'Bare addresses: an address of 400,000 characters, with 200,000 "&", is read whole');

// Work 65A: the first line keeps the rule 213602e has. On the public page,
// a first line of just # takes its text from the next line with text, even
// after blank lines, and the two are left out together; a post that is
// only # shows it. [Markdown, the public HTML, the HTML without the first
// H1 stripped.]
$leading = [
    'A lone # takes the next line' => ["#\nNext\n\nPara", '<p>Para</p>', "<p># Next</p>\n<p>Para</p>"],
    'A lone # takes the next line with text, after a blank line' => ["#\n\nPara", '', "<p>#</p>\n<p>Para</p>"],
    'A lone # takes one line of a paragraph' => ["#\n\n\nNext line\nmore\n\nPara", "<p>more</p>\n<p>Para</p>", "<p>#</p>\n<p>Next line more</p>\n<p>Para</p>"],
    'A # and a space' => ["# \nNext", '', '<p># Next</p>'],
    'A # and a tab' => ["#\t\nNext", '', '<p># Next</p>'],
    'A lone # after blank lines' => ["\n \n#\nNext", '', '<p># Next</p>'],
    // Work 65D, item 3: with spaces or a tab before it, the # is text, as it
    // is further down, so the line is not left out.
    'A lone # with spaces before it is text' => ["\n\n  #\nNext", '<p># Next</p>', '<p># Next</p>'],
    'A heading with spaces before it is text' => ["  # Title\nNext", '<p># Title Next</p>', '<p># Title Next</p>'],
    'A heading with three spaces before it is text' => ["   # Title\n\nNext", "<p># Title</p>\n<p>Next</p>", "<p># Title</p>\n<p>Next</p>"],
    'A heading with a tab before it is text' => ["\t# Title\n\nNext", "<p># Title</p>\n<p>Next</p>", "<p># Title</p>\n<p>Next</p>"],
    'A heading with a non-breaking space before it is text' => ["\u{00A0}# Title\n\nNext", "<p># Title</p>\n<p>Next</p>", "<p># Title</p>\n<p>Next</p>"],
    'A heading with spaces before it, after blank lines, is text' => ["\n \n  # Title\nNext", '<p># Title Next</p>', '<p># Title Next</p>'],
    'A heading after a blank line of spaces' => ["  \n# Title\nNext", '<p>Next</p>', "<h1 id=\"title\">Title</h1>\n<p>Next</p>"],
    'A post that is only #' => ['#', '<p>#</p>', '<p>#</p>'],
    'A lone # before blank lines only' => ["#\n\n", '<p>#</p>', '<p>#</p>'],
    'A lone # takes a heading after it' => ["#\n# Title\nNext", '<p>Next</p>', "<p>#</p>\n<h1 id=\"title\">Title</h1>\n<p>Next</p>"],
    'A lone # takes a list item after it' => ["#\n- item", '', "<p>#</p>\n<ul><li>item</li></ul>"],
    'A heading, as before' => ["# Title\nNext", '<p>Next</p>', "<h1 id=\"title\">Title</h1>\n<p>Next</p>"],
    'A heading after blank lines, as before' => ["\n\n# Title\n\nNext", '<p>Next</p>', "<h1 id=\"title\">Title</h1>\n<p>Next</p>"],
    '#Title is text, as before' => ["#Title\nNext", '<p>#Title Next</p>', '<p>#Title Next</p>'],
    'A level-2 heading stays, as before' => ["## Two\nNext", "<h2 id=\"two\">Two</h2>\n<p>Next</p>", "<h2 id=\"two\">Two</h2>\n<p>Next</p>"],
];
foreach ($leading as $label => [$markdown, $public, $plain]) {
    $now = [bms_markdown_to_html($markdown), bms_markdown_to_html($markdown, false)];
    renderer_check($now === [$public, $plain], 'First line: ' . $label . ' (' . json_encode($now, JSON_UNESCAPED_SLASHES) . ')');
}

// Work 65A, item 6: heading ids stay as they were, so links to a heading's
// anchor keep working. Work 65G, item 5: an id is made from the heading as
// written, with each link as its label alone and each tag as a space. A
// heading whose id held a link's address or title, or joined two words
// across a tag, keeps the id it had as a second, empty anchor at its start.
/** The headings in an HTML fragment: [level, id, second anchor or null, HTML inside]. */
function renderer_headings(string $html): array
{
    preg_match_all('/<h([1-6]) id="([^"]*)">(?:<span id="([^"]*)"><\/span>)?(.*?)<\/h\1>/s', $html, $found, PREG_SET_ORDER);
    return array_map(static fn(array $heading): array => [(int)$heading[1], $heading[2], $heading[3] !== '' ? $heading[3] : null, $heading[4]], $found);
}
// Each heading as [level, id], or [level, id, second anchor] where it has one.
$levelsAndIds = static fn(string $html): array => array_map(static fn(array $heading): array => $heading[2] === null ? [$heading[0], $heading[1]] : [$heading[0], $heading[1], $heading[2]], renderer_headings($html));
// Each heading as [level, the id it had before Work 65G]: its second anchor
// where it has one, else its id.
$earlierIds = static fn(string $html): array => array_map(static fn(array $heading): array => [$heading[0], $heading[2] ?? $heading[1]], renderer_headings($html));
$changedIds = [];
$anchored = [];
$headingCount = 0;
$linkedCount = 0;
foreach ($runs as $run) {
    foreach (['public' => true, 'plain' => false] as $mode => $strip) {
        $html = bms_markdown_to_html($run['markdown'], $strip);
        if ($earlierIds($html) !== $levelsAndIds((string)($before[$run['id']][$mode] ?? ''))) {
            $changedIds[] = $run['id'] . ' (' . $mode . ')';
        }
        foreach (renderer_headings($html) as $heading) {
            if ($heading[2] !== null) {
                $anchored[] = [$run['id'], $mode, $heading[1], $heading[2]];
            }
        }
        if (!$strip) {
            $headingCount += count(renderer_headings($html));
            $linkedCount += count(array_filter(renderer_headings($html), static fn(array $heading): bool => str_contains($heading[3], '<a ')));
        }
    }
}
renderer_check($changedIds === [] && $headingCount > 10 && $linkedCount > 0, 'Heading ids: every corpus case keeps the headings and ids 7afeee0 gave it, with and without the first H1, each as its id or its second anchor ('
    . $headingCount . ' headings, ' . $linkedCount . ' with a link' . ($changedIds === [] ? '' : '; changed: ' . implode(', ', $changedIds)) . ')');
$heading = ['heading-with-link-and-code-end', 'heading-with-link-https-example-com-h-h-title-and-code-end'];
renderer_check($anchored === [['heading-inline', 'public', ...$heading], ['heading-inline', 'plain', ...$heading]], 'Heading ids: in the corpus, only the heading with a link gets a new id, and keeps its old id as its second anchor (' . json_encode($anchored, JSON_UNESCAPED_SLASHES) . ')');
// [Markdown, the headings and ids it renders on the public page, and
// without the first H1 stripped]. An old id is as 213602e gave it.
$ids = [
    'An address with parentheses' => ['## See [the guide](https://example.com/guide_(v2)) below', [[2, 'see-the-guide-below', 'see-the-guide-https-example-com-guide-v2-below']]],
    'An address with nested parentheses' => ['### [Foo](https://example.com/wiki/Foo_(bar_(baz)))', [[3, 'foo', 'foo-https-example-com-wiki-foo-bar-baz']]],
    'An address with a parenthesis left open' => ['## [Open](https://example.com/a_(b) end', [[2, 'open-end', 'open-https-example-com-a-b-end']]],
    'A link with an address in angle brackets' => ['## Read [the draft](<https://example.com/my draft.html>)', [[2, 'read-the-draft']]],
    'An image with an address in angle brackets' => ['## ![A harbor](</media/2026/01/harbor at dusk.jpg>) at dusk', [[2, 'a-harbor-at-dusk']]],
    'A link with an address in angle brackets and a title' => ['## [Docs](<docs/page one.html> "One")', [[2, 'docs', 'docs-one']]],
    'A bare address before a quotation mark' => ['## Visit https://example.com/"now"', [[2, 'visit-https-example-com-now']]],
    'A bare address in angle brackets' => ['## See <https://example.com/>', [[2, 'see']]],
    'A bare address with &' => ['## Go to https://example.com/?a=1&b=2', [[2, 'go-to-https-example-com-a-1-b-2']]],
    'A link title with &' => ['## [Q&A](https://example.com/?a=1&b=2 "Tips & tricks")', [[2, 'q-a', 'q-a-https-example-com-a-1-b-2-tips-tricks']]],
    'Alt text with &, <, and >, and a title with &' => ['## ![Q&A <map>](https://example.com/q.png "Tom & Jerry")', [[2, 'q-a-https-example-com-q-png-tom-jerry']]],
    'An image inside a link' => ['## [![A harbor](/media/2026/01/harbor.jpg)](https://example.com/harbor)', [[2, 'a-harbor-media-2026-01-harbor-jpg', 'a-harbor-media-2026-01-harbor-jpg-https-example-com-harbor']]],
    'An image inside a link, both with parentheses' => ['## [![Map](/media/m_(1).png "Map & key")](https://example.com/map_(old))', [[2, 'map-media-m-1-png-map-key', 'map-media-m-1-png-map-key-https-example-com-map-old']]],
    'javascript: and data: addresses' => ['## [x](javascript:alert(1)) and ![y](data:text/html,z)', [[2, 'x-and-y-data-text-html-z', 'x-javascript-alert-1-and-y-data-text-html-z']]],
    'Two spaces at the end' => ["## Head  \nNext", [[2, 'head']]],
    'Two non-breaking spaces at the end' => ["## Head\u{00A0}\u{00A0}\nNext", [[2, 'head']]],
    'HTML and &' => ['## <b>Bold</b> & <i>it</i>', [[2, 'bold-it']]],
    'Quotation marks, &, and a tag' => ["## \"Quoted\" & 'single' <tag>", [[2, 'quoted-single']]],
    'Nothing but a tag' => ['## <br>', [[2, 'section']]],
    'A first H1 with a link, and the heading after it' => ["# Title [x](https://example.com/(y))\n## Two", [[2, 'two']], [[1, 'title-x', 'title-x-https-example-com-y'], [2, 'two']]],
    'The same heading twice' => ["# One\n# One", [[1, 'one']], [[1, 'one'], [1, 'one']]],
    // On the public page, a lone # on the first line takes this heading as
    // its text, as 213602e does, so it shows only without the first H1
    // stripped.
    'A heading after a lone # on the first line' => ["#\n## After the lone hash\nText", [], [[2, 'after-the-lone-hash']]],
    // Work 65G, item 5: the two kinds of heading that get a new id.
    'A tag between two words' => ['## Foo<br>Bar', [[2, 'foo-bar', 'foobar']]],
    'A link in a heading' => ['## See [the guide](https://example.com/guide) below', [[2, 'see-the-guide-below', 'see-the-guide-https-example-com-guide-below']]],
    'A tag with a space beside it' => ['## Foo <br>Bar', [[2, 'foo-bar']]],
    'A tag and a link' => ['## Foo<br>Bar [baz](https://example.com/b)', [[2, 'foo-bar-baz', 'foobar-baz-https-example-com-b']]],
    'A link in a quote' => ['> ## See [docs](/docs/)', [[2, 'see-docs', 'see-docs-docs']]],
    // Where the new id is the id another heading of the same text has, the
    // heading keeps its old id alone, so a link to the other heading still
    // lands on it. The other heading may come first or last, may be in a
    // quote, and may be the first H1, which counts only where it is shown.
    'A new id that another heading after it has' => ["## Foo<br>Bar\n\n## Foo Bar", [[2, 'foobar'], [2, 'foo-bar']]],
    'A new id that another heading before it has' => ["## Foo Bar\n\n## Foo<br>Bar", [[2, 'foo-bar'], [2, 'foobar']]],
    'A new id that a heading in a quote has' => ["## See [the guide](https://example.com/guide) below\n\n> ## See the guide below", [[2, 'see-the-guide-https-example-com-guide-below'], [2, 'see-the-guide-below']]],
    'A new id in a quote that a heading outside it has' => ["## See the guide below\n\n> ## See [the guide](https://example.com/guide) below", [[2, 'see-the-guide-below'], [2, 'see-the-guide-https-example-com-guide-below']]],
    'A new id that the first H1 has' => ["# Foo Bar\n\n## Foo<br>Bar", [[2, 'foo-bar', 'foobar']], [[1, 'foo-bar'], [2, 'foobar']]],
    'A new id that is the old id of another heading' => ["## [Foo](# \"Bar\")\n\n## Foo [Bar](/bar)", [[2, 'foo', 'foo-bar'], [2, 'foo-bar-bar']]],
    // An old id another heading has too stays: a link to it lands on the
    // first of them, as before.
    'An old id another heading has' => ["## Foo<br>Bar\n\n## FooBar", [[2, 'foo-bar', 'foobar'], [2, 'foobar']]],
    'An old id a heading before it has' => ["## FooBar\n\n## Foo<br>Bar", [[2, 'foobar'], [2, 'foo-bar', 'foobar']]],
    // The same heading twice, and two headings whose new ids are the same:
    // each gets the new id, as two headings with the same text do.
    'A changed heading twice' => ["## Foo<br>Bar\n\n## Foo<br>Bar", [[2, 'foo-bar', 'foobar'], [2, 'foo-bar', 'foobar']]],
    'Two changed headings with the same new id' => ["## Foo<br>Bar\n\n## [Foo](/x) Bar", [[2, 'foo-bar', 'foobar'], [2, 'foo-bar', 'foo-x-bar']]],
];
foreach ($ids as $label => $case) {
    [$markdown, $public] = $case;
    $plain = $case[2] ?? $public;
    $now = [$levelsAndIds(bms_markdown_to_html($markdown)), $levelsAndIds(bms_markdown_to_html($markdown, false))];
    renderer_check($now === [$public, $plain], 'Heading ids: ' . $label . ' (' . json_encode($now, JSON_UNESCAPED_SLASHES) . ')');
}
// The second anchor is an empty element at the start of the heading: it
// shows nothing, and the heading's text and the rest of its HTML stay as
// they were.
$whole = [
    '## Foo<br>Bar' => '<h2 id="foo-bar"><span id="foobar"></span>Foo&lt;br&gt;Bar</h2>',
    '## See [the guide](https://example.com/guide) below' => '<h2 id="see-the-guide-below"><span id="see-the-guide-https-example-com-guide-below"></span>See <a href="https://example.com/guide">the guide</a> below</h2>',
    "> ## Foo<br>Bar\n> text" => '<blockquote><h2 id="foo-bar"><span id="foobar"></span>Foo&lt;br&gt;Bar</h2>' . "\n" . '<p>text</p></blockquote>',
    "## Foo<br>Bar\n\n```\n## Foo Bar\n```" => '<h2 id="foo-bar"><span id="foobar"></span>Foo&lt;br&gt;Bar</h2>' . "\n" . "<pre><code>## Foo Bar</code></pre>",
];
foreach ($whole as $markdown => $expected) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Heading ids: ' . json_encode($markdown, JSON_UNESCAPED_SLASHES) . ' renders ' . json_encode($html, JSON_UNESCAPED_SLASHES));
}

// Work 65G, item 5: the ids of 842 headings, each as bf5ea7a gave it, and
// the new id of each heading that gets one. Every other heading keeps its
// id byte for byte and gets no second anchor; each heading that gets a new
// id keeps its old one as its second anchor. The headings are written by
// hand, for each rule of the id and each kind of text a heading holds, and
// generated: text with no "[" and no "<", which keeps its id; links, code,
// emphasis, and bare addresses, whose new id is made from the text the
// heading shows; tags, whose new id is made from the text with each tag
// written as a space; and images, media links, and tags written with spaces
// between them. Each heading is rendered alone, without the first H1
// stripped.
$pinned = json_decode((string)file_get_contents(__DIR__ . '/fixtures/markdown-heading-ids.json'), true);
$pinned = is_array($pinned['headings'] ?? null) ? $pinned['headings'] : [];
$pinMisses = [];
$pinChanged = 0;
foreach ($pinned as [$line, $oldId, $newId]) {
    $level = strspn($line, '#');
    $expected = $newId === null ? [[$level, $oldId]] : [[$level, $newId, $oldId]];
    $now = $levelsAndIds(bms_markdown_to_html($line, false));
    if ($now !== $expected) {
        $pinMisses[] = json_encode([$line, $now], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    $pinChanged += $newId === null ? 0 : 1;
}
renderer_check(count($pinned) >= 650 && $pinChanged > 100 && count($pinned) - $pinChanged > 400 && $pinMisses === [], 'Heading ids: ' . count($pinned) . ' headings keep the ids bf5ea7a gave them, ' . (count($pinned) - $pinChanged) . ' as their id and ' . $pinChanged . ' as their second anchor, under the new id'
    . ($pinMisses === [] ? '' : ' (' . count($pinMisses) . ' differ; first: ' . implode('; ', array_slice($pinMisses, 0, 5)) . ')'));

/** An id made from text, as the Markdown reference says: each run of characters other than A–Z, a–z, and 0–9 one "-", lowercased, "section" when nothing is left. */
function renderer_slug(string $text): string
{
    return strtolower(trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', $text), '-')) ?: 'section';
}
/**
 * The id of the one heading $line renders alone, and its text as shown,
 * with a space where each element starts and ends, as the Markdown has a
 * mark there (` * _ [ ] ( )) or a space; null when the heading holds an
 * image or a media player, or "![", or a tag outside a link's address, or
 * shows a "<".
 */
function renderer_heading_shown(string $line): ?array
{
    $headings = renderer_headings(bms_markdown_to_html($line, false));
    if (count($headings) !== 1 || preg_match('/<(?:img|audio|video)\b/', $headings[0][3]) === 1 || str_contains($line, '![') || str_contains((string)preg_replace('/\]\(\s*<[^<>]*>/', '', $line), '<')) {
        return null;
    }
    $shown = htmlspecialchars_decode((string)preg_replace('/<[^>]*>/', ' ', $headings[0][3]), ENT_QUOTES);
    return str_contains($shown, '<') ? null : [$headings[0][1], $shown];
}
// A link counts as its label: the id of a heading without images, media,
// or tags is made from the text the heading shows, each link's label but
// not its address or title. Checked on the pinned headings, and on 4,000
// generated ones with links next to code spans, emphasis, brackets,
// parentheses, quotation marks, and bare addresses.
$shownMisses = [];
$shownCount = 0;
foreach ($pinned as [$line]) {
    $shown = renderer_heading_shown($line);
    if ($shown !== null) {
        $shownCount++;
        if ($shown[0] !== renderer_slug($shown[1])) {
            $shownMisses[] = json_encode([$line, $shown], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
    }
}
mt_srand(65705);
$linkLabels = ['the guide', 'Foo', 'x', '`code` label', '**bold** label', 'a_b', 'Q&A', '1', 'https://example.com/l', '*it*', 'a ](b)', '`](x)`'];
$linkAddresses = ['https://example.com/guide', 'https://example.com/guide_(v2)', 'https://example.com/w/F_(b_(c))', '/about/', 'about', '#top', 'mailto:me@example.com', 'tel:911', 'javascript:alert(1)', '<https://example.com/my draft.html>', '<docs/page one.html>', '<a (b>', '/', '#', 'https://example.com/a_(b', 'x(y)z', '../up', '`x`', 'a b', '(', ')'];
$linkTitles = ['', '', ' "A tooltip"', ' "Tips & tricks"', ' "x](y)"', " 'single'"];
$linkOthers = ['Alpha', 'beta', '42', 'x', ',', '&', '&amp;', '"q"', '(', ')', '[', ']', '](', '`code`', '`[a](b)`', '**', '*it*', '_i_', 'https://example.com/', '(see https://example.com/a_(b))', '[not a link]', '[a] (b)', '!'];
$generatedShown = 0;
for ($n = 0; $n < 4000; $n++) {
    $text = '';
    for ($i = mt_rand(1, 6); $i > 0; $i--) {
        $piece = mt_rand(0, 2) === 0 ? $linkOthers[mt_rand(0, count($linkOthers) - 1)] : '[' . $linkLabels[mt_rand(0, count($linkLabels) - 1)] . '](' . $linkAddresses[mt_rand(0, count($linkAddresses) - 1)] . $linkTitles[mt_rand(0, count($linkTitles) - 1)] . ')';
        $text .= ($text === '' || mt_rand(0, 2) === 0 ? '' : ' ') . $piece;
    }
    $line = '## ' . $text;
    $shown = renderer_heading_shown($line);
    if ($shown === null) {
        continue;
    }
    $generatedShown++;
    if ($shown[0] !== renderer_slug($shown[1])) {
        $shownMisses[] = json_encode([$line, $shown], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check($shownMisses === [] && $shownCount > 300 && $generatedShown > 2500, 'Heading ids: a heading without images, media, or tags gets the id of the text it shows, each link as its label (' . $shownCount . ' pinned and ' . $generatedShown . ' generated headings'
    . ($shownMisses === [] ? '' : '; ' . count($shownMisses) . ' differ; first: ' . implode('; ', array_slice($shownMisses, 0, 5))) . ')');
// A tag counts as a space: the id of a heading without links keeps the
// letters and digits of the id it had, in the same order, and only adds a
// "-" where a tag stood between them. Checked on 20,000 generated headings
// of words, tags, comments, processing instructions, quotation marks, and
// stray < and >, read as PHP's strip_tags() reads them on each PHP version.
$tagPieces = ['a', 'B', '1', ' ', '<', '>', '<br>', '</b>', '<!--', '-->', '<?', '?>', '<!', '"', "'", '<a title=">">', '<<', '>>', '-', '=', 'p', '<?xml', '<!doctype'];
$tagMisses = [];
$tagChanged = 0;
for ($n = 0; $n < 20000; $n++) {
    $text = '';
    for ($i = mt_rand(1, 12); $i > 0; $i--) {
        $text .= $tagPieces[mt_rand(0, count($tagPieces) - 1)];
    }
    $headings = renderer_headings(bms_markdown_to_html('## x' . $text . 'y', false));
    if (count($headings) !== 1) {
        continue;
    }
    $newId = $headings[0][1];
    $oldId = $headings[0][2] ?? $newId;
    $tagChanged += $headings[0][2] === null ? 0 : 1;
    if (str_replace('-', '', $newId) !== str_replace('-', '', $oldId) || $oldId !== bms_heading_id('x' . $text . 'y') || ($headings[0][2] !== null && $newId === $oldId)) {
        $tagMisses[] = json_encode(['x' . $text . 'y', $newId, $headings[0][2]], JSON_UNESCAPED_SLASHES);
    }
}
renderer_check($tagMisses === [] && $tagChanged > 1000, 'Heading ids: with each tag read as a space, 20,000 generated headings keep the letters and digits of their old ids, in order (' . $tagChanged . ' get a new id'
    . ($tagMisses === [] ? '' : '; ' . count($tagMisses) . ' differ; first: ' . implode('; ', array_slice($tagMisses, 0, 5))) . ')');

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

/**
 * What MD_ANGLE and MD_BARE_ADDRESS in an editor.js read from each input,
 * and what its mdAngleUrl() writes, run by Node.js: MD_ANGLE at the start of
 * each angle input, the first bare address in each bare input, null where
 * they read none, and mdAngleUrl() of each address.
 */
function renderer_editor_angle_and_bare(string $editor, array $angles, array $bare, array $urls): array
{
    $script = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const input = JSON.parse(fs.readFileSync(0, 'utf8'));
        const source = fs.readFileSync(input.editor, 'utf8');
        const angle = source.match(/\n  const MD_ANGLE = '[^\n]*';\n/);
        const bare = source.match(/\n  const MD_BARE_ADDRESS = '[^\n]*';\n/);
        const whole = source.match(/\n  const MD_ANGLE_WHOLE = [^\n]*\n/);
        const trim = source.match(/\n  function mdTrim\(value\) \{\n[\s\S]*?\n  \}\n/);
        const url = source.match(/\n  function mdAngleUrl\(written\) \{\n[\s\S]*?\n  \}\n/);
        if (!angle || !bare || !whole || !trim || !url) { throw new Error('MD_ANGLE, MD_BARE_ADDRESS, MD_ANGLE_WHOLE, mdTrim() or mdAngleUrl() is missing from ' + input.editor); }
        const context = {};
        vm.runInNewContext(angle[0] + bare[0] + whole[0] + trim[0] + url[0] + '\nthis.angle = MD_ANGLE; this.bare = MD_BARE_ADDRESS; this.url = mdAngleUrl;', context);
        const read = (pattern, value) => { const match = pattern.exec(value); return match ? match[0] : null; };
        const anglePattern = new RegExp('^(?:' + context.angle + ')');
        const barePattern = new RegExp(context.bare, 'i');
        process.stdout.write(JSON.stringify({
            angles: input.angles.map((value) => read(anglePattern, value)),
            bare: input.bare.map((value) => read(barePattern, value)),
            urls: input.urls.map((value) => context.url(value)),
        }));
        JS;
    try {
        $run = bts_capture(['node', '-e', $script], json_encode(['editor' => $editor, 'angles' => $angles, 'bare' => $bare, 'urls' => $urls], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 120);
    } catch (RuntimeException $e) {
        return ['error' => 'Node.js did not start'];
    }
    $results = json_decode($run['stdout'], true);
    if ($run['status'] !== 0 || !is_array($results) || count($results['angles'] ?? []) !== count($angles) || count($results['bare'] ?? []) !== count($bare) || count($results['urls'] ?? []) !== count($urls)) {
        return ['error' => 'Node.js exited with ' . $run['status'] . ': ' . trim($run['stderr'])];
    }
    return $results;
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

// Work 65A, item 5: the editor reads an address in angle brackets, and
// where a bare address ends, as the server does. Each generated input is
// the lines of a paragraph. MD_ANGLE in assets/editor.js, at the start of
// the paragraph's text as the editor holds it, must read the address the
// pattern for escaped text reads at the start of the text the public page
// reads, escaped: the same lines, joined with a space, or with a new line
// after a line that ends in two or more spaces. In the editor's text a line
// keeps those spaces and every line ends in a new line, so a new line in
// what MD_ANGLE reads is a space on the public page. On one line,
// MD_ANGLE must also read what bms_markdown_angle_pattern() reads, as
// imports read a body. MD_BARE_ADDRESS must read the address the public
// page links, in generated addresses whose end no rule trims.
mt_srand(6505);
$pieces = ['a', 'b', '/', '.', ' ', "\t", "\n", "\n", "  \n", " \n", "\r", '"', "'", '<', '>', '<x>', '&', '&amp;', '&lt;', '&gt;', '&quot;', '(', ')', '[', ']', '*', '_', '`', '\\', "\u{00E9}", "\u{65E5}", "\x1A"];
$angleInputs = [];
for ($i = 0; $i < 6000; $i++) {
    $value = '<';
    for ($j = mt_rand(0, 10); $j > 0; $j--) {
        $value .= $pieces[mt_rand(0, count($pieces) - 1)];
    }
    $angleInputs[] = $value . (mt_rand(0, 1) === 1 ? '>' : '');
}
$tail = ['a', 'b', '/', '.', ',', ';', ':', '!', '?', '(', ')', '"', "'", '<', '>', '&', '&amp;', '&lt;', '&gt;', '&quot;', '%', '=', '#', ' ', "\t", '~', '-', '+', '@', '\\', "\u{00E9}", "\u{65E5}"];
$bareInputs = [];
for ($i = 0; $i < 6000; $i++) {
    $value = 'https://e.example/';
    for ($j = mt_rand(0, 10); $j > 0; $j--) {
        $value .= $tail[mt_rand(0, count($tail) - 1)];
    }
    $bareInputs[] = $value;
}
// Addresses as written, in angle brackets or not: what mdAngleUrl() writes
// must be what bms_markdown_angle_url() writes, as imports read a body, and
// what the public page writes from the escaped text.
$urlPieces = ['a', 'b', '/', '.', ' ', ' ', '  ', "\t", '%', '%20', '%2e', '(', ')', '&', '&amp;', '"', "'", ':', '?', '=', '#', "\u{00A0}", "\u{00E9}", "\u{65E5}"];
$urlInputs = [];
for ($i = 0; $i < 6000; $i++) {
    $value = '';
    for ($j = mt_rand(0, 10); $j > 0; $j--) {
        $value .= $urlPieces[mt_rand(0, count($urlPieces) - 1)];
    }
    $urlInputs[] = mt_rand(0, 3) === 0 ? $value : '<' . $value . '>';
}
// A paragraph's text as the editor holds it (mdParagraphText()): each line
// trimmed, keeping two or more spaces it ends in when it is not the last,
// and the lines joined with a new line. The public page reads the address
// after "](", where a line join inside the brackets is no space.
$editorText = static function (string $value): string {
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $value));
    $last = count($lines) - 1;
    foreach ($lines as $index => $line) {
        $lines[$index] = trim($line) . ($index < $last && preg_match('/ {2,}$/', $line, $spaces) === 1 ? $spaces[0] : '');
    }
    return implode("\n", $lines);
};
$editorReads = renderer_editor_angle_and_bare($source . '/assets/editor.js', array_map($editorText, $angleInputs), $bareInputs, $urlInputs);
renderer_check(isset($editorReads['angles']), 'Node.js runs MD_ANGLE, MD_BARE_ADDRESS, and mdAngleUrl() from assets/editor.js' . (isset($editorReads['error']) ? ' (' . $editorReads['error'] . ')' : ''));
$differences = [];
$read = 0;
$across = 0;
$oneLine = 0;
$paragraphs = 0;
foreach ($angleInputs as $index => $value) {
    $editor = array_key_exists($index, $editorReads['angles'] ?? []) ? $editorReads['angles'][$index] : false;
    $lines = explode("\n", str_replace(["\r\n", "\r"], "\n", $value));
    // A blank line ends a paragraph: such inputs are no paragraph's lines.
    if (count(array_filter($lines, static fn(string $line): bool => trim($line) === '')) > 0) {
        continue;
    }
    $paragraphs++;
    $text = htmlspecialchars(bms_markdown_paragraph_text(explode("\n", '](' . implode("\n", $lines))), ENT_NOQUOTES, 'UTF-8');
    $page = preg_match('/^\]\((' . bms_markdown_angle_pattern(true) . ')/', $text, $match) === 1 ? htmlspecialchars_decode($match[1], ENT_NOQUOTES) : null;
    $read += $page !== null ? 1 : 0;
    // Brackets that would hold a new line: neither reads an address there.
    $across += preg_match('/^<[^<>]*\n[^<>]*>/', implode("\n", $lines)) === 1 ? 1 : 0;
    $shown = $editor;
    $server = $page;
    if (count($lines) === 1 && !str_contains($value, "\r")) {
        $oneLine++;
        $server = preg_match('/^(?:' . bms_markdown_angle_pattern() . ')/', $value, $match) === 1 ? $match[0] : null;
    }
    if ($shown !== $page || $server !== $page) {
        $differences[] = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': public page ' . json_encode($page, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', imports ' . json_encode($server, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', editor ' . json_encode($editor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check(isset($editorReads['angles']) && $differences === [] && $paragraphs > 4000 && $read > 1000 && $across > 100, 'MD_ANGLE reads the address the public page reads from ' . ($paragraphs - count($differences)) . ' of ' . $paragraphs . ' paragraphs, ' . $read . ' of them in angle brackets, and neither reads one from the ' . $across . ' whose brackets hold a new line; and on one line, ' . $oneLine . ' inputs, what imports read'
    . ($differences === [] ? '' : '; ' . implode('; ', array_slice($differences, 0, 6))));
$differences = [];
$compared = 0;
foreach ($bareInputs as $index => $value) {
    $editor = array_key_exists($index, $editorReads['bare'] ?? []) ? $editorReads['bare'][$index] : false;
    if (!is_string($editor) || preg_match('/[.,;:!?)\]]$/', $editor) === 1) {
        continue;
    }
    $compared++;
    $links = renderer_links(bms_markdown_to_html('x ' . $value . ' y', false));
    $server = $links[0][2] ?? null;
    if ($editor !== $server) {
        $differences[] = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': server ' . json_encode($server, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', editor ' . json_encode($editor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check(isset($editorReads['bare']) && $differences === [] && $compared > 2000, 'MD_BARE_ADDRESS reads the address the public page links from ' . ($compared - count($differences)) . ' of ' . $compared . ' generated addresses'
    . ($differences === [] ? '' : '; ' . implode('; ', array_slice($differences, 0, 6))));

$differences = [];
$spaced = 0;
foreach ($urlInputs as $index => $value) {
    $editor = array_key_exists($index, $editorReads['urls'] ?? []) ? $editorReads['urls'][$index] : false;
    $server = function_exists('bms_markdown_angle_url') ? bms_markdown_angle_url($value) : null;
    $page = function_exists('bms_markdown_angle_url') ? htmlspecialchars_decode(bms_markdown_angle_url(htmlspecialchars($value, ENT_NOQUOTES, 'UTF-8'), true), ENT_NOQUOTES) : null;
    $spaced += str_starts_with($value, '<') && str_contains(trim(substr($value, 1, -1)), ' ') ? 1 : 0;
    if ($editor !== $server || $page !== $server || ($server !== null && str_starts_with($value, '<') && str_contains($server, ' '))) {
        $differences[] = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ': imports ' . json_encode($server, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', public page ' . json_encode($page, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', editor ' . json_encode($editor, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check(isset($editorReads['urls']) && $differences === [] && $spaced > 1000, 'mdAngleUrl() writes what bms_markdown_angle_url() writes, from the text as written and as escaped, for ' . (count($urlInputs) - count($differences)) . ' of ' . count($urlInputs) . ' addresses, and in the ' . $spaced . ' in angle brackets with a space inside, each space as %20'
    . ($differences === [] ? '' : '; ' . implode('; ', array_slice($differences, 0, 6))));

/**
 * Work 65D, item 4: what the editor's helpers for runs of spaces give, and
 * the time each takes, run by Node.js. Each helper of an editor.js named in
 * $old below must give, for each input, what the pattern it replaced gave;
 * MD_IMAGE and MD_TABLE_DIVIDER must read what the patterns before them
 * read. Then each reads runs of 40,000 and 160,000 spaces, and so does the
 * editor's renderer, mdRenderMarkdown(): the times are the fastest of three
 * runs, in milliseconds.
 */
function renderer_editor_spaces(string $editor, array $inputs, array $images): array
{
    $script = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const input = JSON.parse(fs.readFileSync(0, 'utf8'));
        const source = fs.readFileSync(input.editor, 'utf8');
        const lines = source.split('\n');
        const from = lines.findIndex((line) => line.startsWith('  const MD_SPACE = '));
        const to = lines.findIndex((line) => line.startsWith('  function markdownToHtml('));
        const escape = source.match(/\n  function escapeHtml\(value\) \{\n[\s\S]*?\n  \}\n/);
        const wrap = source.match(/\n  function mdWrapMarker\(content, marker, written\) \{\n[\s\S]*?\n  \}\n/);
        if (from < 0 || to < from || !escape || !wrap) { throw new Error('The Markdown helpers, escapeHtml() or mdWrapMarker() are missing from ' + input.editor); }
        const names = ['MD_SPACE', 'MD_ANGLE', 'MD_ADDRESS', 'MD_IMAGE', 'MD_TABLE_DIVIDER', 'mdTrim', 'mdRtrim', 'mdTrimSpaces', 'mdWhiteSpaceEnd', 'mdTrimPasted', 'mdLineBreakSpaces', 'mdHardBreakSpaces', 'mdOneLine', 'mdWithoutDescriptor', 'mdWrapMarker', 'mdRenderMarkdown'];
        const context = {};
        vm.runInNewContext(escape[0] + lines.slice(from, to).join('\n') + wrap[0] + '\nthis.md = {' + names.map((name) => name + ': typeof ' + name + ' === "undefined" ? null : ' + name).join(', ') + '};', context);
        const md = context.md;
        const missing = names.filter((name) => md[name] === null);
        if (missing.length > 0) { throw new Error(missing.join(', ') + ' missing from ' + input.editor); }
        const S = md.MD_SPACE;
        const oldImage = new RegExp('!\\[([^\\]]*)\\]\\((' + md.MD_ANGLE + '|' + md.MD_ADDRESS + '|[^\\r\\n)]+?)(?:' + S + '+"([^"]*)")?\\)', 'g');
        const oldDivider = new RegExp('^' + S + '*\\|?' + S + '*:?-{3,}:?' + S + '*(\\|' + S + '*:?-{3,}:?' + S + '*)+\\|?' + S + '*$');
        const mark = (spaces) => '[' + spaces.length + ']';
        // What each helper gave as a pattern, and what it gives now.
        const old = {
            mdTrim: [(v) => v.replace(/^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g, ''), (v) => md.mdTrim(v)],
            mdRtrim: [(v) => v.replace(/[ \t\n\r\0\x0B]+$/, ''), (v) => md.mdRtrim(v)],
            mdTrimSpaces: [(v) => v.replace(/^ +| +$/g, ''), (v) => md.mdTrimSpaces(v)],
            mdWhiteSpaceEnd: [(v) => v.replace(/\s+$/, ''), (v) => v.slice(0, md.mdWhiteSpaceEnd(v))],
            mdTrimPasted: [(v) => v.replace(/^\n+|\s+$/g, ''), (v) => md.mdTrimPasted(v)],
            mdLineBreakSpaces: [(v) => v.replace(/( {2,})\n/g, (whole, spaces) => mark(spaces) + '\n'), (v) => md.mdLineBreakSpaces(v, mark)],
            mdHardBreakSpaces: [(v) => { const lines = v.split('\n'); return lines.map((line, index) => { const spaces = index < lines.length - 1 ? line.replace(/\r$/, '').match(/ {2,}$/) : null; return spaces ? spaces[0] : ''; }).join('|'); },
                (v) => { const lines = v.split('\n'); return lines.map((line, index) => md.mdHardBreakSpaces(lines, index)).join('|'); }],
            mdOneLine: [(v) => v.replace(/ *\n/g, ' '), (v) => md.mdOneLine(v)],
            mdWithoutDescriptor: [(v) => v.replace(/[ \t\n\x0B\f\r]+\d+[wx]$/i, ''), (v) => md.mdWithoutDescriptor(v)],
            mdWrapMarker: [(v) => { const lead = v.match(/^[\s\u0000]*/)[0]; const core = v.slice(lead.length).replace(/[\s\u0000]+$/, ''); return core === '' ? v : lead + '**' + core + '**' + v.slice(lead.length + core.length); }, (v) => md.mdWrapMarker(v, '**')],
            MD_TABLE_DIVIDER: [(v) => oldDivider.test(v), (v) => md.MD_TABLE_DIVIDER.test(v)],
        };
        const same = {};
        Object.keys(old).forEach((name) => {
            same[name] = input.inputs.filter((value) => JSON.stringify(old[name][0](value)) !== JSON.stringify(old[name][1](value))).slice(0, 5);
        });
        const read = (pattern, value) => Array.from(value.matchAll(pattern), (match) => [match.index, match[0], match[1], match[2], match[3]]);
        const image = new RegExp(md.MD_IMAGE, 'g');
        const whole = new RegExp('^' + md.MD_IMAGE + '$');
        const oldWhole = new RegExp('^' + oldImage.source + '$');
        same.MD_IMAGE = input.images.filter((value) => JSON.stringify(read(oldImage, value)) !== JSON.stringify(read(image, value)) || JSON.stringify(oldWhole.exec(value)) !== JSON.stringify(whole.exec(value))).slice(0, 5);
        const images = input.images.filter((value) => read(oldImage, value).length > 0).length;
        // The time each takes to read runs of spaces.
        const time = (run) => { let best = Infinity; for (let i = 0; i < 3; i++) { const start = process.hrtime.bigint(); run(); best = Math.min(best, Number(process.hrtime.bigint() - start) / 1e6); } return best; };
        const runs = {
            mdTrim: (spaces) => md.mdTrim('x' + spaces + 'y'),
            mdRtrim: (spaces) => md.mdRtrim('x' + spaces + 'y'),
            mdTrimSpaces: (spaces) => md.mdTrimSpaces('x' + spaces + 'y'),
            mdWhiteSpaceEnd: (spaces) => md.mdWhiteSpaceEnd('x' + spaces + 'y'),
            mdTrimPasted: (spaces) => md.mdTrimPasted('x' + spaces + 'y'),
            mdLineBreakSpaces: (spaces) => md.mdLineBreakSpaces('x' + spaces + 'y\nz', mark),
            mdHardBreakSpaces: (spaces) => md.mdHardBreakSpaces(['x' + spaces + 'y', 'z'], 0),
            mdOneLine: (spaces) => md.mdOneLine('x' + spaces + 'y\nz'),
            mdWithoutDescriptor: (spaces) => md.mdWithoutDescriptor('/a.jpg' + spaces + 'x'),
            mdWrapMarker: (spaces) => md.mdWrapMarker('a' + spaces + 'b', '**'),
            'mdWrapMarker, a long text as it was written': (spaces) => { const long = 'a' + spaces.replace(/ /g, 'b') + 'c'; return md.mdWrapMarker(long, '**', '**' + long + '**'); },
            MD_TABLE_DIVIDER: (spaces) => md.MD_TABLE_DIVIDER.test(spaces + 'x'),
            MD_IMAGE: (spaces) => [('![a](/x' + spaces + 'y)').match(image), ('![a](/x' + spaces + 'y').match(image)],
            'mdRenderMarkdown, text': (spaces) => md.mdRenderMarkdown('x' + spaces + 'y'),
            'mdRenderMarkdown, code, a link, and an image': (spaces) => md.mdRenderMarkdown('a `x' + spaces + 'y` [b](<c' + spaces + 'd>) ![e](/f' + spaces + 'g.jpg) h'),
            'mdRenderMarkdown, a table': (spaces) => md.mdRenderMarkdown('| a |\n' + spaces + 'x'),
        };
        // Four times the spaces may take four times as long, and more for
        // what else the run took, but not sixteen times, as before.
        const within = (small, large) => small < 100 && large !== null && large < 8 * small + 25;
        const times = {};
        Object.keys(runs).forEach((name) => {
            // A machine busy with something else can slow one measurement, so
            // one over the limit is taken again, up to three times in all.
            for (let tries = 0; tries < 3 && !(times[name] || [])[2]; tries++) {
                const small = time(() => runs[name](' '.repeat(40000)));
                // A pattern that took too long here is not run on four times as much.
                const large = small < 100 ? time(() => runs[name](' '.repeat(160000))) : null;
                times[name] = [small, large, within(small, large)];
            }
        });
        process.stdout.write(JSON.stringify({same, images, times}));
        JS;
    try {
        $run = bts_capture(['node', '-e', $script], json_encode(['editor' => $editor, 'inputs' => $inputs, 'images' => $images], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 600);
    } catch (RuntimeException $e) {
        return ['error' => 'Node.js did not start'];
    }
    $results = json_decode($run['stdout'], true);
    if ($run['status'] !== 0 || !is_array($results) || !is_array($results['same'] ?? null) || !is_array($results['times'] ?? null)) {
        return ['error' => 'Node.js exited with ' . $run['status'] . ': ' . trim($run['stderr'])];
    }
    return $results;
}

// Work 65D, item 4: the editor reads long runs of spaces in time that grows
// in step with them, as it reads anything else, and with the same results.
// Patterns that found white space at the end of a text, or two or more
// spaces before a new line, tried again from each space of a run that did
// not end there, so their time grew with the square of the run: the helpers
// that replaced them count from the end. The patterns for an image's
// address and for a table's divider read a run of spaces once.
mt_srand(6504);
$spacePieces = [' ', ' ', '  ', '   ', "\t", "\n", " \n", "  \n", "\r", "\0", "\x0B", "\f", "\u{00A0}", "\u{2003}", 'a', 'b', '1', '2', 'w', 'x', 'X', '(', ')', '"', '|', '-', '---', ':', '*', '_', '.jpg', "\u{00E9}"];
$spaceInputs = [];
for ($i = 0; $i < 8000; $i++) {
    $value = '';
    for ($j = mt_rand(0, 14); $j > 0; $j--) {
        $value .= $spacePieces[mt_rand(0, count($spacePieces) - 1)];
    }
    $spaceInputs[] = $value;
}
// Images, where each new line follows a space: Work 65D, item 5 reads an
// address over the lines of its paragraph, which the pattern before did not.
$imagePieces = ['a', 'b', '/', '.', ' ', ' ', '  ', '   ', "\t", "\x0B", "\f", "\0", " \n", "  \n", "\r", '"', '"t"', '(', ')', '<', '>', '<a b>', '![x](', '](', '[', ']', '!', "\u{00A0}", "\u{00E9}"];
$imageInputs = [];
for ($i = 0; $i < 8000; $i++) {
    $value = mt_rand(0, 3) === 0 ? '' : '![x](';
    for ($j = mt_rand(0, 10); $j > 0; $j--) {
        $value .= $imagePieces[mt_rand(0, count($imagePieces) - 1)];
    }
    $imageInputs[] = $value . (mt_rand(0, 1) === 1 ? ')' : '');
}
$spaceRun = renderer_editor_spaces($source . '/assets/editor.js', $spaceInputs, $imageInputs);
renderer_check(isset($spaceRun['same']), 'Node.js runs the helpers for runs of spaces, MD_IMAGE, MD_TABLE_DIVIDER, and mdRenderMarkdown() from assets/editor.js' . (isset($spaceRun['error']) ? ' (' . $spaceRun['error'] . ')' : ''));
foreach ($spaceRun['same'] ?? [] as $name => $differences) {
    $count = $name === 'MD_IMAGE' ? count($imageInputs) : count($spaceInputs);
    renderer_check($differences === [], $name . ' gives what the pattern before it gave for ' . $count . ' generated texts' . ($name === 'MD_IMAGE' ? ', ' . (int)($spaceRun['images'] ?? 0) . ' of them with images' : '')
        . ($differences === [] ? '' : '; not for ' . implode(', ', array_map(static fn($value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $differences))));
}
renderer_check((int)($spaceRun['images'] ?? 0) > 1500, 'The generated texts hold images: ' . (int)($spaceRun['images'] ?? 0));
foreach ($spaceRun['times'] ?? [] as $name => [$small, $large, $within]) {
    renderer_check($within === true, $name . ' reads 40,000 spaces in ' . number_format((float)$small, 2) . ' ms and 160,000 in ' . ($large === null ? 'too long to try' : number_format((float)$large, 2) . ' ms'));
}

/**
 * The images in an HTML fragment: [src, alt, title or null]. A NUL byte is
 * read as U+FFFD, as browsers read it: libxml would stop at it.
 */
function renderer_images(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . str_replace("\0", "\u{FFFD}", $html) . '</body>', LIBXML_NOERROR);
    libxml_clear_errors();
    $images = [];
    foreach ($document->getElementsByTagName('img') as $node) {
        $images[] = [$node->getAttribute('src'), $node->getAttribute('alt'), $node->hasAttribute('title') ? $node->getAttribute('title') : null];
    }
    return $images;
}

/**
 * Work 65D, item 5: the HTML the editor's renderer, mdRenderMarkdown() in
 * $editor, gives for each of $inputs, as the Preview pane shows it.
 */
function renderer_editor_html(string $editor, array $inputs): array
{
    $script = <<<'JS'
        const fs = require('fs');
        const vm = require('vm');
        const input = JSON.parse(fs.readFileSync(0, 'utf8'));
        const source = fs.readFileSync(input.editor, 'utf8');
        const lines = source.split('\n');
        const from = lines.findIndex((line) => line.startsWith('  const MD_SPACE = '));
        const to = lines.findIndex((line) => line.startsWith('  function markdownToHtml('));
        const escape = source.match(/\n  function escapeHtml\(value\) \{\n[\s\S]*?\n  \}\n/);
        if (from < 0 || to < from || !escape) { throw new Error('The Markdown helpers or escapeHtml() are missing from ' + input.editor); }
        // mdDecodeEntities() reads a raw <img> tag's attributes with the
        // browser's textarea: here, the entities the inputs hold.
        const named = { amp: '&', lt: '<', gt: '>', quot: '"', apos: "'" };
        const decode = (value) => value.replace(/&(?:#(\d+)|#x([0-9a-f]+)|(amp|lt|gt|quot|apos));/gi, (whole, decimal, hex, name) => decimal ? String.fromCodePoint(Number(decimal)) : (hex ? String.fromCodePoint(parseInt(hex, 16)) : named[name.toLowerCase()]));
        const document = { createElement: () => { let value = ''; return { set innerHTML(html) { value = decode(html); }, get value() { return value; } }; } };
        const context = { document };
        vm.runInNewContext(escape[0] + lines.slice(from, to).join('\n') + '\nthis.render = mdRenderMarkdown;', context);
        process.stdout.write(JSON.stringify(input.inputs.map((value) => context.render(value))));
        JS;
    try {
        $run = bts_capture(['node', '-e', $script], json_encode(['editor' => $editor, 'inputs' => $inputs], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR), 600);
    } catch (RuntimeException $e) {
        return ['error' => 'Node.js did not start'];
    }
    $html = json_decode($run['stdout'], true);
    if ($run['status'] !== 0 || !is_array($html) || count($html) !== count($inputs)) {
        return ['error' => 'Node.js exited with ' . $run['status'] . ': ' . trim($run['stderr'])];
    }
    return ['html' => $html];
}

/** What an HTML fragment shows: each character but white space after the bold, italics, code, and link it is in, and each image. */
function renderer_shown_marks(string $html): string
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>', LIBXML_NOERROR);
    libxml_clear_errors();
    $shown = '';
    $walk = static function (DOMNode $parent, array $in) use (&$walk, &$shown): void {
        foreach ($parent->childNodes as $node) {
            if ($node instanceof DOMText) {
                foreach (mb_str_split((string)preg_replace('/\s+/u', '', $node->data)) as $character) {
                    $shown .= '<' . implode(' ', array_keys($in)) . '>' . $character;
                }
            } elseif ($node instanceof DOMElement && $node->nodeName === 'img') {
                $shown .= '<img ' . $node->getAttribute('src') . '>';
            } elseif ($node instanceof DOMElement) {
                $inside = $in + (in_array($node->nodeName, ['a', 'code', 'em', 'strong', 'th', 'h2', 'li'], true) ? [$node->nodeName => true] : []);
                ksort($inside);
                $walk($node, $inside);
            }
        }
    };
    $walk($document->getElementsByTagName('body')->item(0), []);
    return $shown;
}

// Work 87: the editor reads bold and italics as the public page does. Each
// of the texts above, and 12,000 generated ones, in a paragraph, a heading,
// a list item, a quote, or a table, shows the same text in bold, in
// italics, in code, and in links in mdRenderMarkdown() as in
// bms_markdown_to_html().
mt_srand(8701);
$markPieces = ['_', '_', '_', '__', '___', '____', '*', '**', '***', 'a', 'b', 'word', '1', "\u{00E9}", "e\u{0301}", "\u{0436}", "\u{4E2D}", "\u{0928}\u{093E}", "\u{00B2}", "\u{1D4B3}", "\u{1F600}", "1\u{FE0F}\u{20E3}", "\u{2764}\u{FE0F}", ' ', ' ', ' ', "\n", "  \n", '.', ',', '(', ')', '-', '/', '"', '&', '<', '>', '\\', "\u{00A0}", "\u{2014}",
    '`c_d`', '[l_i_n](/a_b)', '[_l_](/x "t_t_t")', '[a *b* _c_ d_e_f](/y)', '![i_m](/p_q.png)', ' https://example.com/q_w_e ', '@john_doe', 'snake_case_name', '#my_tag', '_a_', '_a b_', '__a__', '*a*', '**a _b_ c**'];
$markInputs = array_map('strval', array_keys($wordUnderscores));
while (count($markInputs) < 12000 + count($wordUnderscores)) {
    $value = '';
    for ($j = mt_rand(2, 10); $j > 0; $j--) {
        $value .= $markPieces[mt_rand(0, count($markPieces) - 1)];
    }
    $value = trim($value);
    if ($value === '' || preg_match('/\n\s*\n/', $value) === 1) {
        continue;
    }
    $line = str_replace("\n", ' ', $value);
    $markInputs[] = [$value, $value, $value, '## ' . $line, '- ' . $line, '> ' . $value, "| a_b_c | " . $line . " |\n| --- | --- |\n| " . $line . ' | x |'][mt_rand(0, 6)];
}
$markRenders = renderer_editor_html($source . '/assets/editor.js', $markInputs);
renderer_check(isset($markRenders['html']), 'Node.js runs mdRenderMarkdown() from assets/editor.js on texts with underscores and asterisks' . (isset($markRenders['error']) ? ' (' . $markRenders['error'] . ')' : ''));
$markMisses = [];
$marked = 0;
foreach ($markRenders['html'] ?? [] as $index => $editorHtml) {
    $page = renderer_shown_marks(bms_markdown_to_html($markInputs[$index], false));
    $marked += preg_match('/<[^>]*(?:em|strong)[^>]*>/', $page);
    if (renderer_shown_marks($editorHtml) !== $page) {
        $markMisses[] = json_encode([$markInputs[$index], bms_markdown_to_html($markInputs[$index], false), preg_replace('/ data-md="[^"]*"/', '', $editorHtml)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check($markMisses === [] && $marked > 5000, 'The editor reads bold and italics as the public page does, for ' . (count($markInputs) - count($markMisses)) . ' of ' . count($markInputs) . ' texts, ' . $marked . ' of them with some' . ($markMisses === [] ? '' : '; first: ' . implode('; ', array_slice($markMisses, 0, 5))));

// Work 88B: the editor reads links, and the brackets around them, as the
// public page does. 12,000 generated texts in six scripts, in a paragraph, a
// heading, a list item, a quote, or a table, show the same text in and out of
// links in mdRenderMarkdown() as in bms_markdown_to_html(), with the same
// addresses, and the page leaves out no "[" of the text. A link whose label
// is only spaces, which the page names "Media", and an image whose address is
// refused, which the panes show as written, are left out.
mt_srand(8802);
$linkPieces = ['[', '[', '[', ']', ']', ']', '(', ')', '!', ' ', ' ', '[a](/x)', '[b c](https://example.com/b "t")', '[*d*](/d)', '[`e`](/e)', '[![f](/f.png)](/g)', '![h](/h.png)', '[1]', '[ ]', '[x]', '[i](', '](/j)', '](', '`[`', '`k]`', '*', '_', '[]', '[](/l)',
    'word', "caf\u{00E9}", "e\u{0301}", "\u{0434}\u{043E}\u{043C}", "\u{6771}\u{4EAC}", "\u{0928}\u{093E}", "\u{03B1}\u{03B2}", "\u{05D0}\u{05D1}", "\u{FF11}", '7', '.', ',', "\n", 'https://example.com/z', 'http://example.com/w_w', 'HTTPS://EXAMPLE.COM/U'];
$linkInputs = ['[[note](/x)]', '[sic][[source](/x)]', '[[a](/a) [b](/b)]', '[see [a](/a) now]', '[[![a](/a.png)](/b)]', '[[[a](/a)]]', '[ [a](/a)', '[a [b] c](/d)', '[a [b](/c', '`[`[a](/a)', '- [ ] [a](/a)', '- [x][a](/a)', '[[](/a)', '![[a](/a)]'];
while (count($linkInputs) < 12000) {
    $value = '';
    for ($j = mt_rand(2, 10); $j > 0; $j--) {
        $value .= $linkPieces[mt_rand(0, count($linkPieces) - 1)];
    }
    $value = trim($value);
    if ($value === '' || preg_match('/\n\s*\n|\[\s*\]\(|!\[[^\]]*\]\((?!\/h\.png\))/', $value) === 1) {
        continue;
    }
    $line = str_replace("\n", ' ', $value);
    $linkInputs[] = [$value, $value, $value, '## ' . $line, '- ' . $line, '> ' . $value, '| a | ' . $line . " |\n| --- | --- |\n| " . $line . ' | x |'][mt_rand(0, 6)];
}
$linkRenders = renderer_editor_html($source . '/assets/editor.js', $linkInputs);
renderer_check(isset($linkRenders['html']), 'Node.js runs mdRenderMarkdown() from assets/editor.js on links in brackets' . (isset($linkRenders['error']) ? ' (' . $linkRenders['error'] . ')' : ''));
$linkMisses = [];
$linkLost = [];
$inBrackets = 0;
$afterLetters = 0;
$counted = 0;
foreach ($linkRenders['html'] ?? [] as $index => $editorHtml) {
    $pageHtml = bms_markdown_to_html($linkInputs[$index], false);
    $shown = renderer_shown_marks($pageHtml);
    $inBrackets += preg_match('/\[<a /', $pageHtml);
    $afterLetters += preg_match('/[^\x00-\x7F]<a href="https?:[^"]*">https?:/i', $pageHtml);
    $told = json_encode([$linkInputs[$index], $pageHtml, preg_replace('/ data-md="[^"]*"/', '', $editorHtml)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $pointsAt = static fn(string $html): array => array_map(static fn(array $element): array => [$element[0], $element[1], $element[3]], renderer_elements($html));
    if (renderer_shown_marks($editorHtml) !== $shown || $pointsAt($editorHtml) !== $pointsAt($pageHtml)) {
        $linkMisses[] = $told;
    }
    // Each "[" shows, or begins a link or an image. An address or an alt text that holds one hides it: those texts are passed over.
    if (preg_match('/\]\([^)]*\[|!\[[^\]]*\[/', $linkInputs[$index]) !== 1) {
        $counted++;
        if (substr_count($linkInputs[$index], '[') !== substr_count(strip_tags($pageHtml), '[') + preg_match_all('/<a href="([^"]*)"[^>]*>(?!\1<\/a>)|<img /', $pageHtml)) {
            $linkLost[] = $told;
        }
    }
}
renderer_check($linkMisses === [] && $inBrackets > 400 && $afterLetters > 400, 'The editor reads links and the brackets around them as the public page does, for ' . (count($linkInputs) - count($linkMisses)) . ' of ' . count($linkInputs) . ' texts, ' . $inBrackets . ' of them with a link in brackets and ' . $afterLetters . ' with an address right after a letter outside A to Z' . ($linkMisses === [] ? '' : '; first: ' . implode('; ', array_slice($linkMisses, 0, 5))));
renderer_check($linkLost === [] && $counted > 5000, 'The public page leaves out no "[" of ' . $counted . ' of them (' . count($linkLost) . ($linkLost === [] ? '' : '; first: ' . implode('; ', array_slice($linkLost, 0, 5))) . ')');

// Work 89: bold and italics around bare addresses. What the page must show of
// each text, and 12,000 generated texts in six scripts, in a paragraph, a
// heading, a list item, a quote, or a table, whose marks and addresses
// mdRenderMarkdown() reads as bms_markdown_to_html() does.
$a = $to('a');
$inMarks = [
    '**see https://example.com/a**' => '<strong>see ' . $a . '</strong>',
    '*see https://example.com/a*' => '<em>see ' . $a . '</em>',
    '***https://example.com/a***' => '<em><strong>' . $a . '</strong></em>',
    '_see https://example.com/a_' => '<em>see ' . $a . '</em>',
    '__see https://example.com/a__' => '<strong>see ' . $a . '</strong>',
    '**_see https://example.com/a_**' => '<strong><em>see ' . $a . '</em></strong>',
    '_**https://example.com/a**_' => '<em><strong>' . $a . '</strong></em>',
    '*see **https://example.com/a***' => '<em>see <strong>' . $a . '</strong></em>',
    '**see https://example.com/a**, then' => '<strong>see ' . $a . '</strong>, then',
    '**see https://example.com/a.**' => '<strong>see ' . $a . '.</strong>',
    '(**see https://example.com/a**)' => '(<strong>see ' . $a . '</strong>)',
    "**\u{6771}\u{4EAC}https://example.com/a**\u{3067}\u{3059}" => "<strong>\u{6771}\u{4EAC}" . $a . "</strong>\u{3067}\u{3059}",
    '**see https://example.com/a**now' => '<strong>see ' . $a . '</strong>now',
    '**https://example.com/a**/**https://example.com/b**' => '<strong>' . $a . '</strong>/<strong>' . $to('b') . '</strong>',
    '*https://example.com/a*,*https://example.com/b*' => '<em>' . $a . '</em>,<em>' . $to('b') . '</em>',
    "**see https://example.com/a\nand https://example.com/b**" => '<strong>see ' . $a . ' and ' . $to('b') . '</strong>',
    '**see https://example.com/a?b=1&c=2**' => '<strong>see <a href="https://example.com/a?b=1&amp;c=2">https://example.com/a?b=1&amp;c=2</a></strong>',
    '**https://example.com/a_(b)**' => '<strong>' . $to('a_(b)') . '</strong>',
    '**https://example.com/a_**' => '<strong>' . $to('a_') . '</strong>',
    '**https://example.com/***' => '<strong>' . $to('*') . '</strong>',
    '*https://web.archive.org/web/*/example.com*' => '<em>' . $archive . '</em>',
    '*see https://web.archive.org/web/*/example.com now*' => '<em>see ' . $archive . ' now</em>',
    '*see https://example.com/a*, or https://example.com/*' => '<em>see ' . $a . '</em>, or ' . $to('*'),
    '*see https://example.com/* now*' => '<em>see ' . $to('*') . ' now</em>',
    '*see https://example.com/* and *more*' => '<em>see ' . $to('') . '</em> and <em>more</em>',
    '*see https://example.com/a* and 2 * 3' => '<em>see ' . $a . '</em> and 2 * 3',
    'At @_anna and https://example.com/_anna_' => 'At @_anna and ' . $to('_anna_'),
    'Footnote* see https://web.archive.org/web/*/example.com/*' => 'Footnote* see ' . $linked('https://web.archive.org/web/*/example.com/*'),
    'In Python 2 ** 3, see https://example.com/#**' => 'In Python 2 ** 3, see ' . $to('#**'),
    "_voir https://example.com/Foo,_\u{00C9}tienne maintenant_" => '<em>voir ' . $to("Foo,_\u{00C9}tienne") . ' maintenant</em>',
    "_see https://example.com/Titanic_\u{2013}_Legend_" => '<em>see ' . $to("Titanic_\u{2013}_Legend") . '</em>',
    'n*m matrix, see https://example.com/find?q=foo* here' => 'n*m matrix, see ' . $to('find?q=foo*') . ' here',
    '__see https://example.com/a__ and https://example.com/#object.__init__ now' => '<strong>see ' . $a . '</strong> and ' . $to('#object.__init__') . ' now',
    "__see https://example.com/#object.__init__ now__\u{2014} then https://example.com/#object.__new__" => '<strong>see ' . $to('#object.__init__') . " now</strong>\u{2014} then " . $to('#object.__new__'),
    "*see https://example.com/* and https://example.com/a*\u{65E5} now*" => '<em>see ' . $to('*') . ' and ' . $to("a*\u{65E5}") . ' now</em>',
    "**\u{6771}\u{4EAC}https://example.com/** \u{6B21}\u{306F}\u{3001}**\u{5927}\u{962A}https://example.com/b**\u{3067}\u{3059}" => "<strong>\u{6771}\u{4EAC}" . $to('') . "</strong> \u{6B21}\u{306F}\u{3001}<strong>\u{5927}\u{962A}" . $to('b') . "</strong>\u{3067}\u{3059}",
    '_see https://example.com/a_ and https://example.com/St._Louis_ now' => '<em>see ' . $a . '</em> and ' . $to('St._Louis_') . ' now',
    "_voir https://example.com/Foo,_\u{00C9}tienne et https://example.com/Bar,_\u{00C9}mile_" => '<em>voir ' . $to("Foo,_\u{00C9}tienne") . ' et ' . $to("Bar,_\u{00C9}mile") . '</em>',
    "_voir https://example.com/Foo,_\u{00C9}tienne et https://example.com/Bar,_\u{00C9}mile maintenant_" => '<em>voir ' . $to("Foo,_\u{00C9}tienne") . ' et ' . $to("Bar,_\u{00C9}mile") . ' maintenant</em>',
    "_see https://example.com/__init__ and https://example.com/Foo,_\u{00C9}tienne now_" => '<em>see ' . $to('__init__') . ' and ' . $to("Foo,_\u{00C9}tienne") . ' now</em>',
    '_see https://example.com/Foo_-_Bar.jpg now_' => '<em>see ' . $to('Foo_-_Bar.jpg') . ' now</em>',
    "**\u{6771}\u{4EAC}https://example.com/a**\u{3067}\u{3059}\u{3002} \u{6B21}\u{306F}\u{3001}**\u{5927}\u{962A}https://example.com/b**\u{3067}\u{3059}\u{3002}" => "<strong>\u{6771}\u{4EAC}" . $a . "</strong>\u{3067}\u{3059}\u{3002} \u{6B21}\u{306F}\u{3001}<strong>\u{5927}\u{962A}" . $to('b') . "</strong>\u{3067}\u{3059}\u{3002}",
    "**https://example.com/a**\u{2013}**https://example.com/b**" => '<strong>' . $a . "</strong>\u{2013}<strong>" . $to('b') . '</strong>',
    '__see https://example.com/#object.__init__ now__' => '<strong>see ' . $to('#object.__init__') . ' now</strong>',
    '**see https://example.com/2**32 ok**' => '<strong>see ' . $to('2**32') . ' ok</strong>',
    '**see https://example.com/2**32**' => '<strong>see ' . $to('2**32') . '</strong>',
    '**https://example.com/a**and**b**' => '<strong>' . $a . '</strong>and<strong>b</strong>',
    '**see** https://example.com/*' => '<strong>see</strong> ' . $to('*'),
    '_see_ https://example.com/__b__' => '<em>see</em> ' . $to('__b__'),
    'https://example.com/a** and https://example.com/a_' => $to('a**') . ' and ' . $to('a_'),
];
$inMarksWrong = [];
foreach ($inMarks as $markdown => $expected) {
    $html = bms_markdown_to_html($markdown, false);
    if ($html !== '<p>' . $expected . '</p>') {
        $inMarksWrong[] = json_encode([$markdown, $html], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check($inMarksWrong === [], 'An address ends before the marks that close bold or italics opened before it, and keeps its own otherwise, in ' . (count($inMarks) - count($inMarksWrong)) . ' of ' . count($inMarks) . ' texts' . ($inMarksWrong === [] ? '' : '; ' . implode('; ', $inMarksWrong)));
// The time to read a long text grows with its length, not with its square.
$slow = [];
foreach (['https://a*b*c', '*https://a/*', 'https://a/*_', '**https://a**b', '_ https://a*b '] as $piece) {
    foreach (['', '*', '*_ '] as $start) {
        $began = microtime(true);
        bms_markdown_to_html($start . str_repeat($piece, intdiv(200000, strlen($piece))) . str_repeat(' _ _', 10000), false);
        if (microtime(true) - $began > 5) {
            $slow[] = $start . $piece;
        }
    }
}
renderer_check($slow === [], 'Texts of 200 KB with marks and addresses are rendered within 5 seconds each' . ($slow === [] ? '' : '; not: ' . implode(', ', $slow)));
// Work 90C: also where the marks after an address say nothing until the end,
// which each address of the text asks for.
$slow = [];
foreach (['*a |https://e.com/a/* |z*', '**a |https://e.com/a/** |z**', '_a |https://e.com/a/_ |z_', '*a |https://e.com/a/*b/* |z*', '*a |https://e.com/a* =* |z*', '**a |https://e.com/a=**b |', '*a |https://e.com/a* ** |z*'] as $text) {
    [$start, $piece, $end] = explode('|', $text);
    $fastest = INF;
    for ($run = 0; $run < 2; $run++) {
        $began = microtime(true);
        bms_markdown_to_html($start . str_repeat($piece, intdiv(200000, strlen($piece))) . $end, false);
        $fastest = min($fastest, microtime(true) - $began);
    }
    if ($fastest > 1) {
        $slow[] = $text . ' (' . round($fastest, 1) . ' s)';
    }
}
renderer_check($slow === [], 'Texts of 200 KB whose addresses all look to the end for the marks that close take under a second each' . ($slow === [] ? '' : '; not: ' . implode(', ', $slow)));
mt_srand(8901);
$addressPieces = ['https://e.com', 'https://e.com/a', 'https://e.com/a_b', 'https://e.com/*', 'https://e.com/*/x', 'https://e.com/2026*/x', 'https://e.com/_x', 'https://e.com/a_', 'https://e.com/a_(b)', "https://e.com/\u{6771}", 'HTTP://E.COM/A*B',
    '*', '**', '***', '_', '__', '*', '**', '_', '**', ' ', ' ', ' ', '.', ',', ')', '(', '-', '/', "'", '"', '<', '&', "\n", '`a*b_c`', '[l_m](/n_o)', '[*p*](/q)',
    'see', "caf\u{00E9}", "\u{0441}\u{043C}\u{043E}\u{0442}\u{0440}\u{0438}", "\u{6771}\u{4EAC}", "\u{3067}\u{3059}", "\u{0928}\u{093E}", "\u{05D0}\u{05D1}", '7'];
$addressInputs = array_map('strval', array_keys($inMarks));
while (count($addressInputs) < 12000) {
    $value = '';
    for ($j = mt_rand(2, 10); $j > 0; $j--) {
        $value .= $addressPieces[mt_rand(0, count($addressPieces) - 1)];
    }
    if (mt_rand(0, 2) === 0) {
        $mark = ['*', '**', '***', '_', '__'][mt_rand(0, 4)];
        $value = $addressPieces[mt_rand(20, count($addressPieces) - 1)] . $mark . 'see ' . $addressPieces[mt_rand(0, 10)] . $mark . $addressPieces[mt_rand(20, count($addressPieces) - 1)];
    }
    $value = trim($value);
    if ($value === '' || preg_match('/\n\s*\n/', $value) === 1) {
        continue;
    }
    $line = str_replace("\n", ' ', $value);
    $addressInputs[] = [$value, $value, $value, '## ' . $line, '- ' . $line, '> ' . $value, '| a | ' . $line . " |\n| --- | --- |\n| " . $line . ' | x |'][mt_rand(0, 6)];
}
$addressRenders = renderer_editor_html($source . '/assets/editor.js', $addressInputs);
renderer_check(isset($addressRenders['html']), 'Node.js runs mdRenderMarkdown() from assets/editor.js on addresses in bold and italics' . (isset($addressRenders['error']) ? ' (' . $addressRenders['error'] . ')' : ''));
$addressMisses = [];
$markedAddresses = 0;
foreach ($addressRenders['html'] ?? [] as $index => $editorHtml) {
    $pageHtml = bms_markdown_to_html($addressInputs[$index], false);
    $markedAddresses += preg_match('/<\/a><\/(?:strong|em)>/', $pageHtml);
    $addresses = static fn(string $html): array => array_map(static fn(array $element): array => [$element[0], $element[1]], renderer_elements($html));
    if (renderer_shown_marks($editorHtml) !== renderer_shown_marks($pageHtml) || $addresses($editorHtml) !== $addresses($pageHtml)) {
        $addressMisses[] = json_encode([$addressInputs[$index], $pageHtml, preg_replace('/ data-md="[^"]*"/', '', $editorHtml)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
renderer_check($addressMisses === [] && $markedAddresses > 2000, 'The editor reads addresses in bold and italics as the public page does, for ' . (count($addressInputs) - count($addressMisses)) . ' of ' . count($addressInputs) . ' texts, ' . $markedAddresses . ' of them with a link at the end of bold or italics' . ($addressMisses === [] ? '' : '; first: ' . implode('; ', array_slice($addressMisses, 0, 5))));

// Work 65D, item 5: the editor shows the images the public page shows. The
// public page joins the lines of a paragraph with a space, so an image's
// address without angle brackets goes on over the next line, and an
// address in angle brackets can start on the line after the "("; after a
// line break, it is text. Each generated input is a paragraph that starts
// with an image: mdRenderMarkdown() must show the images
// bms_markdown_to_html() shows, with the same address, alt text, and title.
mt_srand(6505);
$linePieces = ['![x](', "![x](\n", '/m/a', 'b', '.jpg', ' ', ' ', "\n", "\n", "  \n", '"t"', ' "t"', '"t")', ')', ')', '<', '>', "<\n", "\n>", '</m/a b.jpg>', "</m/a\nb.jpg>", '<https://e.example/a b>', 'https://e.example/p', '(', '[y](', '](', 'x', "\t", "\f", "\x0B", "\0", "\u{00A0}", '&', '&amp;', '`', "<img src='/m/i.jpg'>"];
$lineStarts = ['![x](', '![x](', "![x](\n", "![x](\n</m/c.jpg>", "![x](/m/c\nd.jpg", "![x](</m/c\nd.jpg>", "![x](<\n", "![x]( <"];
$lineInputs = [];
while (count($lineInputs) < 6000) {
    $value = $lineStarts[mt_rand(0, count($lineStarts) - 1)];
    for ($j = mt_rand(0, 10); $j > 0; $j--) {
        $value .= $linePieces[mt_rand(0, count($linePieces) - 1)];
    }
    $value .= mt_rand(0, 1) === 1 ? ')' : '';
    // One paragraph: no line is blank or starts another block.
    $paragraph = true;
    foreach (explode("\n", $value) as $line) {
        $paragraph = $paragraph && preg_match('/^(?:#|>|```|[-*+]\s|\d+\.\s|\|)/', trim($line)) !== 1 && trim($line) !== '';
    }
    if ($paragraph) {
        $lineInputs[] = $value;
    }
}
$lineRenders = renderer_editor_html($source . '/assets/editor.js', $lineInputs);
renderer_check(isset($lineRenders['html']), 'Node.js runs mdRenderMarkdown() from assets/editor.js' . (isset($lineRenders['error']) ? ' (' . $lineRenders['error'] . ')' : ''));
$differences = [];
$shown = 0;
$wrapped = 0;
$nextLine = 0;
$angleLines = 0;
foreach ($lineInputs as $index => $value) {
    $server = renderer_images(bms_markdown_to_html($value, false));
    if ($server !== renderer_images((string)($lineRenders['html'][$index] ?? ''))) {
        $differences[] = $value;
        continue;
    }
    // An address in angle brackets over two lines, with or without images.
    $angleLines += preg_match('/^!\[x\]\([ \t\n]*<[^<>]*\n[^<>]*>/', $value) === 1 ? 1 : 0;
    if ($server !== []) {
        $shown++;
        $wrapped += preg_match('/^!\[x\]\([^)]*\n/', $value) === 1 ? 1 : 0;
        $nextLine += preg_match('/^!\[x\]\(\n[ \t]*</', $value) === 1 ? 1 : 0;
    }
}
renderer_check(isset($lineRenders['html']) && $differences === [] && $shown > 400 && $wrapped > 150 && $nextLine > 10 && $angleLines > 300, 'mdRenderMarkdown() shows the images bms_markdown_to_html() shows, with the same address, alt text, and title, in ' . (count($lineInputs) - count($differences)) . ' of ' . count($lineInputs) . ' generated paragraphs: ' . $shown . ' with images, ' . $wrapped . ' of them with a new line before the first ")", and ' . $nextLine . ' that go on from "![x](" to a new line and "<"; ' . $angleLines . ' paragraphs start with an address in angle brackets over two lines'
    . ($differences === [] ? '' : '; not in ' . implode(', ', array_map(static fn($value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array_slice($differences, 0, 5)))));

// Work 68: an <img> tag whose address has no quotation marks. The public
// page and the API's html count the value as empty and leave the tag out;
// the panes show no image for it either, and show the tag as written, as
// they show every image the page leaves out. In quotation marks, both show
// it. A value without quotation marks counts as empty for each attribute:
// an address in quotation marks after it is used, and the alt text is the
// one the page gives.
$unquotedTag = '<img src=/media/2026/01/harbor.jpg alt=Harbor>';
$quotedTag = '<img src="/media/2026/01/harbor.jpg" alt="Harbor">';
$fallbackTag = '<img src=/media/2026/01/harbor.jpg data-src="/media/2026/01/dock.jpg" alt=Dock>';
$tagInputs = [$unquotedTag, $quotedTag, $fallbackTag];
$tagPanes = renderer_editor_html($source . '/assets/editor.js', $tagInputs);
$paneImages = array_map(static fn($html): array => array_map(static fn(array $image): string => $image[0] . ' ' . $image[1], renderer_images((string)$html)), (array)($tagPanes['html'] ?? []));
$pageImages = array_map(static fn(string $markdown): array => array_map(static fn(array $image): string => $image[0] . ' ' . $image[1], renderer_images(bms_markdown_to_html($markdown, false))), $tagInputs);
$unquotedAsWritten = str_contains((string)($tagPanes['html'][0] ?? ''), htmlspecialchars($unquotedTag, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
renderer_check($paneImages === $pageImages && $pageImages === [[], ['/media/2026/01/harbor.jpg Harbor'], ['/media/2026/01/dock.jpg Imported image']] && $unquotedAsWritten,
    'An <img> tag whose address has no quotation marks is left out of the editor\'s panes, as the public page and the API\'s html leave it out, and the panes show it as written; in quotation marks, both show it (panes ' . json_encode($paneImages, JSON_UNESCAPED_SLASHES) . ', page ' . json_encode($pageImages, JSON_UNESCAPED_SLASHES) . ($unquotedAsWritten ? '' : ', the tag is not shown as written') . ')');

/**
 * Work 65D, item 6: the images, and the links and media players with an
 * address other than #, in an HTML fragment, in order: [tag, address, alt
 * text or label, title or null]. A link to # is left out: the editor shows
 * an image whose address is refused as written, where a link to # can
 * start, and the public page leaves that image out.
 */
function renderer_elements(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8"><body>' . str_replace("\0", "\u{FFFD}", $html) . '</body>', LIBXML_NOERROR);
    libxml_clear_errors();
    $elements = [];
    foreach ((new DOMXPath($document))->query('//img | //a | //audio | //video') ?: [] as $node) {
        if (!$node instanceof DOMElement) {
            continue;
        }
        $tag = $node->tagName;
        $address = $node->getAttribute($tag === 'a' ? 'href' : 'src');
        if ($tag === 'a' && $address === '#') {
            continue;
        }
        $elements[] = [$tag, $address, $tag === 'img' ? $node->getAttribute('alt') : $node->textContent, $node->hasAttribute('title') ? $node->getAttribute('title') : null];
    }
    return $elements;
}

// Work 65D, item 6: an <img> tag written in place of a link's or an image's
// address is that address, in angle brackets, in the editor as on the
// public page, and a tag there that no link or image takes is an image in
// both. Each generated input is a paragraph that starts with such a place:
// mdRenderMarkdown() must show the images, links, and media players
// bms_markdown_to_html() shows, with the same addresses, text, and titles.
// Every <img> tag the inputs hold is closed, its attributes are quoted, and
// one without an address is in a link or an image that ends after it; no
// image is left open. The public page leaves out a tag without an address
// and an image whose address is refused, where the editor shows each as
// text, with the links and images in it, and only the editor reads an
// attribute without quotes.
mt_srand(6506);
$tagPieces = [')', ')', ' "t")', '"t"', ' "`t`")', ' ', ' ', "\n", "\n", "  \n", "\t", "\0", "\f", "\x0B", '[y](<img/c.png>)', '[w](<img src="/m/a.jpg">)', '![z](<img/d.png> "z")', '](', '`', '<img src="/m/c.jpg">', "<img alt='C' src='/m/c.jpg'>", 'x', '&', '"', ']', '(', '<', '[v](', '](<img src="/m/a.jpg">'];
$tagStarts = ['[x](<img.png>)', '[x](<img/logo.png> "t")', '![x](<img/logo.png>)', "[x](\n<img/logo.png>)", '[x]( <img/logo.png>)', '![x]( <img/logo.png> )', "![x](<img/logo.png>  \n\"t\")", "[x](<img/logo.png>\n)", '[x](<IMG.png> "`t`")', '[x](<img.mp3>)', "[x](<img.png>\t)", "![x](<img.png>\f)", '![x]( <img src="/m/a.jpg">', "![x](\n<img src='/m/b.jpg'>", '![x](<img alt="A" src="/m/c.jpg">', 'see ](<img src="/m/a.jpg">', '[](<img src="/m/b.jpg">', '[x](<img src="/m/a.jpg">', '[x](<img alt="A" src="/m/c.jpg"> "t"'];
$tagInputs = [];
while (count($tagInputs) < 6000) {
    $value = $tagStarts[mt_rand(0, count($tagStarts) - 1)];
    for ($j = mt_rand(0, 8); $j > 0; $j--) {
        $value .= $tagPieces[mt_rand(0, count($tagPieces) - 1)];
    }
    $value .= mt_rand(0, 1) === 1 ? ')' : '';
    // One paragraph: no line is blank or starts another block.
    $paragraph = true;
    foreach (explode("\n", $value) as $line) {
        $paragraph = $paragraph && preg_match('/^(?:#|>|```|[-*+]\s|\d+\.\s|\|)/', trim($line)) !== 1 && trim($line) !== '';
    }
    if ($paragraph) {
        $tagInputs[] = $value;
    }
}
$tagRenders = renderer_editor_html($source . '/assets/editor.js', $tagInputs);
renderer_check(isset($tagRenders['html']), 'Node.js runs mdRenderMarkdown() from assets/editor.js on the item 6 paragraphs' . (isset($tagRenders['error']) ? ' (' . $tagRenders['error'] . ')' : ''));
$differences = [];
$addresses = 0;
$tags = 0;
foreach ($tagInputs as $index => $value) {
    $server = renderer_elements(bms_markdown_to_html($value, false));
    if ($server !== renderer_elements((string)($tagRenders['html'][$index] ?? ''))) {
        $differences[] = $value;
        continue;
    }
    foreach ($server as $element) {
        // An address that starts with img, read from angle brackets; a raw
        // tag's image, read where no link or image took it.
        $addresses += preg_match('/^img\b/i', $element[1]) === 1 ? 1 : 0;
        $tags += $element[0] === 'img' && preg_match('#^/m/[abc]\.jpg$#', $element[1]) === 1 ? 1 : 0;
    }
}
renderer_check(isset($tagRenders['html']) && $differences === [] && $addresses > 1500 && $tags > 500, 'mdRenderMarkdown() shows the images, links, and media players bms_markdown_to_html() shows, with the same addresses, text, and titles, in ' . (count($tagInputs) - count($differences)) . ' of ' . count($tagInputs) . ' generated paragraphs with <img> tags in place of an address: ' . $addresses . ' addresses that start with img, and ' . $tags . ' images from tags no link or image took'
    . ($differences === [] ? '' : '; not in ' . implode(', ', array_map(static fn($value): string => json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), array_slice($differences, 0, 5)))));

// Work 65D, item 8: each space in an image's address is written as %20,
// without angle brackets as in them, and so is each space in the address of
// a file the page names, in the editor's Preview pane as on the public page.
$spaceInputs = [
    '![b](/media/a b.png)' => '/media/a%20b.png',
    '![b](/media/a b.png "T")' => '/media/a%20b.png',
    '![b]( https://e.example/my photos/a.png )' => 'https://e.example/my%20photos/a.png',
    "![b](/media/a\nb.png)" => '/media/a%20b.png',
    '![b](docs/my notes.png)' => 'docs/my%20notes.png',
    '![b](/media/a%20b.png)' => '/media/a%20b.png',
    '<img src="/media/a b.png" alt="R">' => '/media/a%20b.png',
];
$spaceRenders = renderer_editor_html($source . '/assets/editor.js', array_keys($spaceInputs));
$index = 0;
foreach ($spaceInputs as $value => $src) {
    $server = renderer_images(bms_markdown_to_html($value, false));
    $editor = renderer_images((string)($spaceRenders['html'][$index++] ?? ''));
    renderer_check(count($server) === 1 && ($server[0][0] ?? null) === $src && $editor === $server, 'The public page and mdRenderMarkdown() show ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' at ' . $src . ' (' . json_encode([$server, $editor], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
}

// Work 65D, item 9: each tab in an address in angle brackets, or in an
// image's address, is written as %09, as each space is written as %20, in
// the editor's Preview pane as on the public page.
$tabInputs = [
    "[a](<https://example.com/my\tdraft.html>)" => ['a', 'https://example.com/my%09draft.html'],
    "[a](</docs/a\tb.html>)" => ['a', '/docs/a%09b.html'],
    "[a](<docs/a\t b.html>)" => ['a', 'docs/a%09%20b.html'],
    "[a](<\thttps://example.com/x\t>)" => ['a', 'https://example.com/x'],
    "![b](</m/a\tb.png>)" => ['img', '/m/a%09b.png'],
    "![b](m/a\tb.png)" => ['img', 'm/a%09b.png'],
    "[c](<my\tclip.mp3>)" => ['audio', 'my%09clip.mp3'],
];
$tabRenders = renderer_editor_html($source . '/assets/editor.js', array_keys($tabInputs));
$index = 0;
foreach ($tabInputs as $value => [$tag, $address]) {
    $server = renderer_elements(bms_markdown_to_html($value, false));
    $editor = renderer_elements((string)($tabRenders['html'][$index++] ?? ''));
    renderer_check(count($server) === 1 && ($server[0][0] ?? null) === $tag && ($server[0][1] ?? null) === $address && $editor === $server, 'The public page and mdRenderMarkdown() show ' . json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' at ' . $address . ' (' . json_encode([$server, $editor], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
}

// Work 66D, item 6: the passes over the whole text, which read each
// non-breaking space as a space and tidy imported HTML, leave code as
// typed: each line of a code block, and the text of each code span, in a
// paragraph, a heading, a list item, a table cell, and a quote. Text
// outside code reads as before, imported HTML outside code is tidied as
// before, a heading keeps its id, and the first level-1 heading is left
// out as before. The editor's Preview pane, mdRenderMarkdown(), shows the
// same text, in code and out of it.
$codeInputs = [
    'A code span keeps &nbsp; and a non-breaking space' => ["A `&nbsp;` and `x\u{00A0}y`, a\u{00A0}b&nbsp;c", "<p>A <code>&amp;nbsp;</code> and <code>x\u{00A0}y</code>, a b c</p>"],
    'A code span keeps a noscript element and an image comment' => ['Use `<noscript>hidden</noscript>` and `<!-- wp:image -->` here.', '<p>Use <code>&lt;noscript&gt;hidden&lt;/noscript&gt;</code> and <code>&lt;!-- wp:image --&gt;</code> here.</p>'],
    'A code block keeps a figure, a picture, and &#160;' => ["```html\n<figure><img src=\"/a.png\"></figure>\n&#160;<picture><img src=\"/b.png\"></picture>\n```\nAfter&nbsp;it.", "<pre><code class=\"language-html\">&lt;figure&gt;&lt;img src=\"/a.png\"&gt;&lt;/figure&gt;\n&amp;#160;&lt;picture&gt;&lt;img src=\"/b.png\"&gt;&lt;/picture&gt;</code></pre>\n<p>After it.</p>"],
    'A figure outside code becomes its image' => ["<figure><img src=\"/a.png\" alt=\"A\"><figcaption>Cap</figcaption></figure>\n\nThen `<figure>x</figure>`.", "<p><img src=\"/a.png\" alt=\"A\" loading=\"lazy\" decoding=\"async\"></p>\n<p>Then <code>&lt;figure&gt;x&lt;/figure&gt;</code>.</p>"],
    'Code in a quote' => ["> ```\n> a&nbsp;b\n> ```\n> Then&nbsp;`c&nbsp;d`", "<blockquote><pre><code>a&amp;nbsp;b</code></pre>\n<p>Then <code>c&amp;nbsp;d</code></p></blockquote>"],
    'Code in a table cell' => ["| a | b |\n| --- | --- |\n| `x&nbsp;y` | z&nbsp;w |", '<div class="markdown-table-wrap"><table><thead><tr><th>a</th><th>b</th></tr></thead><tbody><tr><td><code>x&amp;nbsp;y</code></td><td>z w</td></tr></tbody></table></div>'],
    'Code in list items' => ["- One `&#160;` and&#160;more\n- `<!-- wp:image -->`", '<ul><li>One <code>&amp;#160;</code> and more</li><li><code>&lt;!-- wp:image --&gt;</code></li></ul>'],
    'Code in a heading, which keeps its id' => ['## Use `&nbsp;` here', '<h2 id="use-here">Use <code>&amp;nbsp;</code> here</h2>'],
    'A code span over two lines' => ["Start `one\ntwo&nbsp;three` end&nbsp;x", '<p>Start <code>one two&amp;nbsp;three</code> end x</p>'],
    'A noscript tag that opens in code removes nothing' => ["```\n<noscript>\n```\n\n</noscript> stays", "<pre><code>&lt;noscript&gt;</code></pre>\n<p>&lt;/noscript&gt; stays</p>"],
    'A noscript element outside code is removed with what it holds' => ['<noscript>`a&nbsp;`</noscript>Text', '<p>Text</p>'],
    'Line breaks are read as before' => ["a&nbsp;&nbsp;\nb `c&nbsp;&nbsp;\nd` e  \nf", "<p>a b <code>c&amp;nbsp;&amp;nbsp; d</code> e<br>\nf</p>"],
];
foreach ($codeInputs as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Code as typed: ' . $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
}
$html = bms_markdown_to_html("# Title `&nbsp;`\n\nBody `&nbsp;`");
renderer_check($html === '<p>Body <code>&amp;nbsp;</code></p>', 'Code as typed: the first level-1 heading is left out, and the code after it kept (' . json_encode($html, JSON_UNESCAPED_SLASHES) . ')');

/**
 * The text of $html, each code element's apart, as a reader sees it: out of
 * code, a run of new lines and spaces shows as one space.
 */
function renderer_code_text(string $html): array
{
    preg_match_all('#<code[^>]*>(.*?)</code>#s', $html, $code);
    $decode = static fn(string $value): string => html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    return ['code' => array_map($decode, $code[1]), 'text' => (string)preg_replace('/[ \t\r\n]+/', ' ', $decode((string)preg_replace('#<code[^>]*>.*?</code>#s', '', $html)))];
}
$codeRenders = renderer_editor_html($source . '/assets/editor.js', array_column(array_values($codeInputs), 0));
$differences = [];
foreach (array_values($codeInputs) as $index => [$markdown]) {
    if (renderer_code_text(bms_markdown_to_html($markdown, false)) !== renderer_code_text((string)($codeRenders['html'][$index] ?? ''))) {
        $differences[] = $markdown;
    }
}
renderer_check(isset($codeRenders['html']) && $differences === [], 'Code as typed: mdRenderMarkdown() shows the code and the text the public page shows in ' . (count($codeInputs) - count($differences)) . ' of ' . count($codeInputs) . ' inputs' . (isset($codeRenders['error']) ? ' (' . $codeRenders['error'] . ')' : '') . ($differences === [] ? '' : ': ' . json_encode($differences, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

// Work 66D, item 7: the Content Security Policy plays audio and video only
// from the site itself, so a link to an audio or video file elsewhere is a
// plain link with its text and title, as any other link. A file on the
// site keeps its player. On its own, without the site's address, the
// renderer counts every address with a scheme as elsewhere, and so does
// the editor's Preview pane without a page (the runtime check with a site
// is in editor-markdown-corpus-runtime-test.php).
$mediaInputs = [
    'Audio elsewhere' => ['[Episode two](https://cdn.example.net/ep2.mp3)', '<p><a href="https://cdn.example.net/ep2.mp3">Episode two</a></p>'],
    'Video elsewhere, with emphasis and a title' => ['[A *clip*](https://cdn.example.net/clip.mp4 "The clip")', '<p><a href="https://cdn.example.net/clip.mp4" title="The clip">A <em>clip</em></a></p>'],
    'Audio elsewhere in angle brackets' => ['[My show](<https://cdn.example.net/my show.ogg>)', '<p><a href="https://cdn.example.net/my%20show.ogg">My show</a></p>'],
    'An http address' => ['[Old](http://cdn.example.net/old.wav)', '<p><a href="http://cdn.example.net/old.wav">Old</a></p>'],
    'Audio and video on the site' => ['See [one](/media/one.m4a), [two](media/two.webm) and [three](https://cdn.example.net/three.mov).', '<p>See <audio controls preload="metadata" src="/media/one.m4a"></audio>, <video controls preload="metadata" src="media/two.webm"></video> and <a href="https://cdn.example.net/three.mov">three</a>.</p>'],
    'A mail address that ends in .mp3' => ['[Mail](mailto:me@example.com?subject=a.mp3)', '<p><a href="mailto:me@example.com?subject=a.mp3">Mail</a></p>'],
];
foreach ($mediaInputs as $label => [$markdown, $expected]) {
    $html = bms_markdown_to_html($markdown, false);
    renderer_check($html === $expected, 'Media elsewhere: ' . $label . ' (' . json_encode($html, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ')');
}
$mediaRenders = renderer_editor_html($source . '/assets/editor.js', array_column(array_values($mediaInputs), 0));
$differences = [];
foreach (array_values($mediaInputs) as $index => [$markdown]) {
    $editorHtml = (string)($mediaRenders['html'][$index] ?? '');
    $server = bms_markdown_to_html($markdown, false);
    if (renderer_elements($server) !== renderer_elements($editorHtml) || renderer_code_text($server)['text'] !== renderer_code_text($editorHtml)['text']) {
        $differences[] = $markdown;
    }
}
renderer_check(isset($mediaRenders['html']) && $differences === [], 'Media elsewhere: mdRenderMarkdown() shows the links, players and text the public page shows in ' . (count($mediaInputs) - count($differences)) . ' of ' . count($mediaInputs) . ' inputs' . (isset($mediaRenders['error']) ? ' (' . $mediaRenders['error'] . ')' : '') . ($differences === [] ? '' : ': ' . json_encode($differences, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));

// Work 85A: quotes nest up to 32 levels, and the tables of one text are
// given up to 5,000 empty cells, in the renderer and in the editor.
$counts = static fn(string $html): array => array_map(static fn(string $tag): int => substr_count($html, '<' . $tag), ['blockquote', 'table', 'td', 'code', 'p>']);
$short = static fn(int $columns, int $rows): string => implode('|', array_fill(0, $columns, 'h')) . "\n---|---\n" . rtrim(str_repeat("|\n", $rows));
$limitInputs = [
    '32 levels are 32 quotes' => [str_repeat('>', 32) . ' x', [32, 0, 0, 0, 1], 'x'],
    'the 33rd > is text' => [str_repeat('>', 33) . ' x', [32, 0, 0, 0, 1], '> x'],
    'a > past the limit starts no paragraph of its own' => [str_repeat('> ', 32) . "a `b\n" . str_repeat('> ', 32) . '> c` d', [32, 0, 0, 1, 1], 'a b > c d'],
    'a table with 5,000 empty cells is a table' => [$short(101, 50), [0, 1, 5050, 0, 0], str_repeat('h', 101)],
    'one with more is its text' => [$short(102, 50), [0, 0, 0, 0, 1], implode('|', array_fill(0, 102, 'h')) . ' ---|---' . str_repeat(' |', 50)],
    'the tables of a text count together, those in a quote too' => ['> ' . str_replace("\n", "\n> ", $short(61, 50)) . "\n\n" . $short(61, 50) . "\n\na|b\n---|---\n1|2", [1, 2, 3052, 0, 1], null],
    'a table shown as its text ends where the table does' => [$short(5002, 1) . "\nafter", [0, 0, 0, 0, 2], null],
];
foreach ($limitInputs as $label => [$markdown, $expected, $text]) {
    $html = bms_markdown_to_html($markdown, false);
    $shown = trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')));
    renderer_check($counts($html) === $expected && ($text === null || $shown === $text), 'Limits: ' . $label . ' (' . json_encode($counts($html)) . ')');
}
foreach (['4,900 > and a backtick' => str_repeat('>', 4900) . '`', '12,000 >' => str_repeat('>', 12000), 'a table 1,200 cells wide with 1,200 short rows' => $short(1200, 1200)] as $label => $markdown) {
    $fastest = INF;
    for ($run = 0; $run < 3; $run++) {
        $started = microtime(true);
        $html = bms_markdown_to_html($markdown, false);
        $fastest = min($fastest, microtime(true) - $started);
    }
    renderer_check($fastest < 0.5 && strlen($html) < 200000, 'Limits: ' . $label . ' take under half a second and little room (' . round($fastest, 3) . ' s, ' . strlen($html) . ' bytes)');
}
mt_srand(85);
$pick = static fn(array $from): mixed => $from[mt_rand(0, count($from) - 1)];
$generated = array_column(array_values($limitInputs), 0);
for ($i = 0; $i < 300; $i++) {
    $parts = [];
    for ($j = mt_rand(1, 4); $j > 0; $j--) {
        $parts[] = match (mt_rand(0, 4)) {
            0 => $short($pick([2, 5, 60, 300, 1200]), $pick([1, 3, 10, 40])),
            1 => str_repeat('>', $pick([1, 3, 31, 32, 33, 40, 90])) . $pick([' x `c`', '> y', '`z` | b']),
            2 => '> ' . str_replace("\n", "\n> ", $short($pick([3, 40, 400]), $pick([2, 20]))),
            3 => "para `co|de` >x\n" . str_repeat('> ', $pick([1, 31, 33])) . "q\nmore",
            default => "- a\n- `b`",
        };
    }
    $generated[] = implode($pick(["\n\n", "\n"]), $parts);
}
$limitRenders = renderer_editor_html($source . '/assets/editor.js', $generated);
$differences = 0;
foreach ($generated as $index => $markdown) {
    $server = bms_markdown_to_html($markdown, false);
    $editorHtml = str_replace('<p ', '<p>', (string)($limitRenders['html'][$index] ?? ''));
    $differences += $counts($server) !== $counts($editorHtml) || renderer_code_text($server) !== renderer_code_text($editorHtml) ? 1 : 0;
}
renderer_check(isset($limitRenders['html']) && $differences === 0, 'Limits: mdRenderMarkdown() shows the quotes, tables, code and text the public page shows in ' . (count($generated) - $differences) . ' of ' . count($generated) . ' texts at and past them');

echo 'Markdown renderer corpus test: ' . $passed . ' passed, ' . $failed . ' failed.' . "\n";
exit($failed === 0 ? 0 : 1);
