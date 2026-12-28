<?php
/**
 * The Markdown corpus (Work 59A): every construct bms_markdown_to_html() and
 * bms_inline_markdown() in _bonumark_stream/app/markdown.php render. Used by
 * scripts/editor-markdown-corpus-runtime-test.php (the editors in Chrome) and
 * scripts/markdown-renderer-corpus-test.php (the server renderer).
 */
declare(strict_types=1);

const CORPUS_ALPHA = 'Alpha paragraph.';
const CORPUS_OMEGA = 'Omega paragraph.';

/**
 * The corpus. Each case is [id, Markdown, edits, whole]. The Markdown sits
 * between the Alpha and Omega paragraphs unless whole is true. An edit is
 * [selector, text, typed, find, replace]: the caret goes right after text in
 * the first element of the Visual pane that matches selector and holds text,
 * typed is typed there, and the Markdown must then read as before with its
 * first find replaced by replace.
 */
function corpus_cases(): array
{
    $nbsp = "\u{00A0}";
    return [
        ['headings', "# Heading one\n\n## Heading two\n\n### Heading three\n\n#### Heading four\n\n##### Heading five\n\n###### Heading six", [
            ['h3', 'Heading three', ' edited', "### Heading three\n", "### Heading three edited\n"],
        ]],
        ['heading-variants', "##   Spaced heading  \n## Closing hashes ##\n#Not a heading\n####### Seven hashes\n#\tTab heading", [
            ['h2', 'Spaced heading', ' edited', "##   Spaced heading  \n", "##   Spaced heading edited\n"],
            ['h1', 'Tab heading', ' edited', "#\tTab heading", "#\tTab heading edited"],
        ]],
        ['heading-inline', "## Heading with [link](https://example.com/h \"H title\") and `code` end", [
            ['h2', ' end', ' edited', '`code` end', '`code` end edited'],
        ]],
        ['rules', "---\n\n***\n\n___\n\n  ----------  \n\n* * *", []],
        ['code-language', "```php\n<?php echo 'fenced';\n\n// # not a heading\n- not a list\n> not a quote\n| not | a table |\n```", [
            ['pre', "echo 'fenced';", ' // edited', "<?php echo 'fenced';\n", "<?php echo 'fenced'; // edited\n"],
        ]],
        ['code-plain', "```\nplain fence, no language\n    indented line\n```\n\n```js   \nconst x = 1;   \n```   \n\n```\n```", [
            ['pre', 'indented line', '!', "    indented line\n", "    indented line!\n"],
            ['pre', 'const x = 1;', ' // js', "const x = 1;   \n", "const x = 1; // js   \n"],
        ]],
        ['code-indented-fence', "  ```ruby\n  puts 1\n  ```\n\n~~~\nnot a fence\n~~~", [
            ['pre', 'puts 1', ' + 1', "  puts 1\n", "  puts 1 + 1\n"],
        ]],
        ['code-unclosed', CORPUS_ALPHA . "\n\n```python\nprint('open')\n\nstill code", [
            ['pre', "print('open')", ' # edited', "print('open')\n", "print('open') # edited\n"],
        ], true],
        ['code-nbsp', "```\nkeep{$nbsp}this line\nedit this line\n```", [
            ['pre', 'edit this line', ' now', "edit this line\n", "edit this line now\n"],
        ]],
        ['table-pipes', "| Name | Value |\n| --- | ---: |\n| Alpha cell | 1 |\n| Beta cell | **2** |", [
            ['td', 'Alpha cell', ' edited', '| Alpha cell | 1 |', '| Alpha cell edited | 1 |'],
        ]],
        ['table-bare', "Name | Value\n:--- | :---:\nNo pipes | here\nExtra | cells | dropped\nShort row|\nMissing cell", [
            ['td', 'No pipes', ' edited', 'No pipes | here', 'No pipes edited | here'],
            ['td', 'Extra', ' edited', 'Extra | cells | dropped', 'Extra edited | cells | dropped'],
        ]],
        ['table-inline', "| Col | Link |\n| :---: | --- |\n| `x` | [t](https://example.com/t \"T title\") |", [
            ['th', 'Col', 's', '| Col | Link |', '| Cols | Link |'],
        ]],
        ['quote', "> Quoted line one\n> quoted line two\n>\n> > Nested quote\n>\n> - Quoted list item\n> ## Quoted heading\n>No space quote", [
            ['blockquote p', 'quoted line two', ' edited', "> quoted line two\n", "> quoted line two edited\n"],
            ['blockquote blockquote p', 'Nested quote', ' edited', '> > Nested quote', '> > Nested quote edited'],
            ['blockquote li', 'Quoted list item', ' edited', '> - Quoted list item', '> - Quoted list item edited'],
            ['blockquote p', 'No space quote', ' edited', '>No space quote', '> No space quote edited'],
        ]],
        ['quote-code', "> ```js\n> quoted(code);\n> ```\n> After the quoted code.", [
            ['blockquote pre', 'quoted(code);', ' // edited', '> quoted(code);', '> quoted(code); // edited'],
        ]],
        ['ul-markers', "- Dash item\n* Star item\n+ Plus item\n\n-   Wide marker item\n-\tTab marker item", [
            ['li', 'Star item', ' edited', '* Star item', '* Star item edited'],
            ['li', 'Wide marker item', ' edited', '-   Wide marker item', '-   Wide marker item edited'],
        ]],
        ['ul-nested', "- Parent item\n  - Nested child\n    - Deep grandchild\n  - Second nested child\n- Second parent\n\t- Tab-indented child", [
            ['li', 'Nested child', ' edited', '  - Nested child', '  - Nested child edited'],
            ['li', 'Second parent', ' edited', '- Second parent', '- Second parent edited'],
            ['li', 'Deep grandchild', ' edited', '    - Deep grandchild', '    - Deep grandchild edited'],
        ]],
        ['ol-start', "3. Third step\n4. Fourth step\n5. Fifth step", [
            ['li', 'Fourth step', ' edited', '4. Fourth step', '4. Fourth step edited'],
        ]],
        ['ol-variants', "1. One\n1. Also one\n10. Ten\n   1. Nested ordered\n- Bullet after ordered\n\n1) Paren item is a paragraph", [
            ['li', 'Ten', ' edited', '10. Ten', '10. Ten edited'],
            ['li', 'Nested ordered', ' edited', '   1. Nested ordered', '   1. Nested ordered edited'],
        ]],
        ['list-inline', "- Item with `code`, [link](https://example.com/x \"X title\") end one\n- Item two with ![img](/media/i.png \"I title\")", [
            ['li', 'end one', ' edited', 'end one', 'end one edited'],
        ]],
        // Work 59C: nested lists, bulleted and numbered mixed at any depth, and
        // numbered lists that start at their first number.
        ['list-mixed', "1. Gather the tools\n   - Hammer\n   - Saw\n2. Build the frame\n   3. Measure twice\n   4. Cut once\n      * Check the angle\n3. Paint it", [
            ['li', 'Saw', ' edited', '   - Saw', '   - Saw edited'],
            ['li', 'Build the frame', ' edited', '2. Build the frame', '2. Build the frame edited'],
            ['li', 'Cut once', ' edited', '   4. Cut once', '   4. Cut once edited'],
            ['li', 'Check the angle', ' edited', '      * Check the angle', '      * Check the angle edited'],
        ]],
        ['list-start-numbers', "5. Fifth item\n6. Sixth item\n   0. Nested from zero\n   1. Nested next\n\n007. Leading zeros\n\n1. Starts at one", [
            ['li', 'Fifth item', ' edited', '5. Fifth item', '5. Fifth item edited'],
            ['li', 'Nested from zero', ' edited', '   0. Nested from zero', '   0. Nested from zero edited'],
            ['li', 'Leading zeros', ' edited', '007. Leading zeros', '007. Leading zeros edited'],
        ]],
        ['list-deep', "- Level one\n  - Level two\n    - Level three\n      1. Level four\n- Back to one\n\t+ Tab child\n\t\t* Tab grandchild\n  - Two spaces under one", [
            ['li', 'Level four', ' edited', '      1. Level four', '      1. Level four edited'],
            ['li', 'Tab grandchild', ' edited', "\t\t* Tab grandchild", "\t\t* Tab grandchild edited"],
            ['li', 'Two spaces under one', ' edited', '  - Two spaces under one', '  - Two spaces under one edited'],
        ]],
        ['list-after-paragraph', "Lead-in line\n- Item under the lead-in\n  1. Its first step\n\n- After a blank line\n  - Its child", [
            ['li', 'Its first step', ' edited', '  1. Its first step', '  1. Its first step edited'],
            ['li', 'Its child', ' edited', '  - Its child', '  - Its child edited'],
        ]],
        ['list-indented-not-nested', "Not a list\n\n    - Indented item, no list above\n  - Its sibling\n\n1. Numbered\n  - Two spaces are not enough under 1.", [
            ['li', 'Its sibling', ' edited', '  - Its sibling', '  - Its sibling edited'],
            ['li', 'under 1.', ' edited', '  - Two spaces are not enough under 1.', '  - Two spaces are not enough under 1. edited'],
        ]],
        ['quote-nested-list', "> - Quoted parent\n>   - Quoted child\n>     3. Quoted grandchild", [
            ['blockquote li', 'Quoted child', ' edited', '>   - Quoted child', '>   - Quoted child edited'],
            ['blockquote li', 'Quoted grandchild', ' edited', '>     3. Quoted grandchild', '>     3. Quoted grandchild edited'],
        ]],
        ['paragraph-lines', "First line of a wrapped paragraph\nsecond line of it\n   indented third line\nlast line with two trailing spaces  \nfinal line.", [
            ['p', 'final line.', ' Edited.', 'final line.', 'final line. Edited.'],
            ['p', 'second line of it', ' too', "second line of it\n", "second line of it too\n"],
        ]],
        // Work 65A: a line that ends in two or more spaces ends in a line
        // break, in a paragraph, across bold, and in a quote; a code line in
        // a quote still loses its trailing spaces.
        ['paragraph-breaks', "Break line one  \nwith **bold  \nacross** a break   \nbreak line three\n\n> Quoted break  \n> next quoted line\n>\n> ```\n> quoted code  \n> ```", [
            ['p', 'Break line one', ' edited', "Break line one  \n", "Break line one edited  \n"],
            ['strong', 'across', ' x', 'across**', 'across x**'],
            ['p', 'break line three', '!', 'break line three', 'break line three!'],
            ['blockquote p', 'next quoted line', ' edited', '> next quoted line', '> next quoted line edited'],
            ['blockquote pre', 'quoted code', '!', "> quoted code  \n", "> quoted code!\n"],
        ]],
        // Work 65A: only regular spaces end a line in a line break: a line
        // that ends in non-breaking spaces, typed or written as &nbsp;, does
        // not, and two spaces after one do.
        ['paragraph-nbsp-ends', "Ends in two non-breaking spaces{$nbsp}{$nbsp}\nends in one and a space{$nbsp} \nends in a space and one&nbsp;\nends in two spaces after one&nbsp;  \nlast line\n\n> Quoted&nbsp;&#160;\n> quoted two spaces after one{$nbsp}  \n> quoted end", [
            ['p', 'last line', '!', 'last line', 'last line!'],
            ['blockquote p', 'quoted end', '!', '> quoted end', '> quoted end!'],
        ]],
        // Work 65A: alt text and titles show each character as written:
        // &, <, >, and quotes, and an entity typed as text.
        ['inline-escaping', "![Tom & Jerry \"live\" <3](https://example.com/tom.png \"Cats & <mice> 'n' more\")\n\nSee [the notes](https://example.com/notes \"Q&A <draft> 'one'\") & more.\n\n![a &amp; b](https://example.com/amp.png \"x > y\") last line", [
            ['p', '& more.', ' Edited.', '& more.', '& more. Edited.'],
            ['a', 'the', ' x', '[the notes](', '[the x notes]('],
            ['p', 'last line', '!', 'last line', 'last line!'],
        ]],
        // Work 65A: an address with balanced parentheses keeps its ")": links,
        // a nested address with a title, an image, an image inside a link,
        // and a link inside parentheses.
        ['link-parentheses', "See [Foo page](https://example.com/wiki/Foo_(bar)) and [nested](https://example.com/a(b(c))d \"Nested (title)\") here.\n\n![Chart (2024)](https://example.com/chart_(2024).png \"Chart\") and [![Map](https://example.com/map_(world).png)](https://example.com/maps_(world)) after.\n\n(See [the notes](https://example.com/notes_(draft)).) End of parentheses.", [
            ['a', 'Foo', ' x', '[Foo page](', '[Foo x page]('],
            ['p', 'here.', '!', 'here.', 'here.!'],
            ['p', 'after.', ' Edited.', 'after.', 'after. Edited.'],
            ['p', 'End of parentheses.', ' Edited.', 'End of parentheses.', 'End of parentheses. Edited.'],
        ]],
        // Work 65A: an address in angle brackets, with spaces and parentheses,
        // in a link with a title, a media link, an image with a title, and an
        // image inside a link.
        ['link-angle-brackets', "See [the draft](<https://example.com/docs/my draft (v2)> \"Draft & <notes>\") and [Episode two](</media/episode two.mp3>) here.\n\n![A harbor & a boat](</media/2026/01/harbor at dusk.jpg> \"Evening (late)\") and [![Map](<https://example.com/map (world).png>)](<https://example.com/maps>) after.", [
            ['a', 'the', ' x', '[the draft](', '[the x draft]('],
            ['p', 'here.', '!', 'here.', 'here.!'],
            ['p', 'after.', ' Edited.', 'after.', 'after. Edited.'],
        ]],
        // Work 65A: an address in angle brackets is on one line, as
        // CommonMark reads it: a link or an image whose address in angle
        // brackets runs on to the next line, or holds a line break, stays
        // text.
        ['link-angle-lines', "A [split address](<https://example.com/docs/split\nhalf.html> \"Split\") and ![a split image](</media/2026/01/split\nhalf.jpg>) here.\n\nA [broken address](<https://example.com/a  \nb.html>) stays text.", [
            ['p', 'here.', '!', 'here.', 'here.!'],
        ]],
        // Work 65D: an image's address without angle brackets goes on over
        // the next line, which joins it with a space, but not over a line
        // break; an address in angle brackets can start on the line after
        // the "(".
        ['image-address-lines', "A ![wrapped image](/media/2026/01/wrapped\nphoto.jpg \"Wrapped\") and ![a pier](\n</media/2026/01/pier.jpg>) here.\n\nA ![broken image](/media/2026/01/broken  \nphoto.jpg) stays text. End of lines.", [
            ['p', 'here.', '!', 'here.', 'here.!'],
            ['p', 'End of lines.', ' Edited.', 'End of lines.', 'End of lines. Edited.'],
        ]],
        // Work 65A: a bare address ends before a quotation mark or an angle
        // bracket, and one that ends in & keeps it.
        ['bare-address-ends', "Wrapped <https://example.com/wrapped> and https://example.com/said\"hello\" and https://example.com/tag<b> and https://example.com/q& end of addresses.", [
            ['p', 'end of addresses.', ' Edited.', 'end of addresses.', 'end of addresses. Edited.'],
        ]],
        ['inline-links', "Intro with a [titled link](https://example.com/docs \"Docs title\") and ![A diagram](/media/diagram.png \"Diagram title\"), a [plain link](https://example.com/plain), an [empty title](https://example.com/e \"\"), ![](/media/no-alt.png) and a [**bold label**](/local/path#frag). End of inline.", [
            ['p', 'End of inline.', ' Edited.', 'End of inline.', 'End of inline. Edited.'],
            ['a', 'plain', 'er', '[plain link](', '[plainer link]('],
            ['a', 'titled', ' nice', '[titled link](', '[titled nice link]('],
        ]],
        ['inline-emphasis', "Some **bold** and __also bold__, *italic* and _also italic_, **bold with *italic* inside**, `code *not italic*`, and snake_case_word. End of emphasis.", [
            ['p', 'End of emphasis.', ' Edited.', 'End of emphasis.', 'End of emphasis. Edited.'],
            ['strong', 'bold', 'er', '**bold**', '**bolder**'],
            ['em', 'also italic', 's', '_also italic_', '_also italics_'],
        ]],
        // Work 87: an underscore inside a word is text. Italics written with
        // underscores that come to stand against a letter are written with
        // asterisks.
        ['inline-word-underscores', "Set max_input_vars, ask @john_doe and @jane_roe, and tag #my_long_tag. In wp_content/up_loads/, _Whole_ and __strong__ words, _a_b_ and `x_y`_z_ count, **but _not_ here**. End of word underscores.", [
            ['p', 'End of word underscores.', ' Edited.', 'End of word underscores.', 'End of word underscores. Edited.'],
            ['p', 'max_input', 's', 'max_input_vars', 'max_inputs_vars'],
            ['em', 'Whole', 's', '_Whole_', '_Wholes_'],
            ['p', 'up_loads/, ', 'x', '_Whole_', 'x*Whole*'],
            ['p', ' words, ', 'x', '_a_b_', 'x*a_b*'],
            ['strong', 'but ', 'x', '**but _not_ here**', '**but x*****not*** **here**'],
        ]],
        ['word-underscores-everywhere', "## A my_long_tag _here_\n\n- An up_load_s item, _in_ italics\n\n| max_input_vars | _Two_ |\n| --- | --- |\n| a_b_c | __d_e__ |\n\nA [snake_case_link _it_](/a_b_c), caf\u{00E9}_du_coin and \u{0434}\u{043E}\u{043C}_\u{0438}_\u{0441}\u{0430}\u{0434}. End of everywhere.", [
            ['p', 'End of everywhere.', ' Edited.', 'End of everywhere.', 'End of everywhere. Edited.'],
            ['h2', 'A my_long', 'er', 'my_long_tag', 'my_longer_tag'],
            ['li', 'item, ', 'x', '_in_', 'x*in*'],
            ['a', 'snake_case_link ', 'x', '_it_', 'x*it*'],
        ]],
        ['inline-media', "Listen: [Episode one](/media/episode.mp3) and watch [A clip](/media/clip.mp4 \"Clip title\"). Raw image: <img src=\"/media/raw.jpg\" alt=\"Raw alt\" title=\"Raw title\"> and lazy <img data-src=\"/media/lazy.jpg\" alt=\"\">. End of media.", [
            ['p', 'End of media.', ' Edited.', 'End of media.', 'End of media. Edited.'],
        ]],
        // Work 65D: a raw <img> tag's attributes in single quotes are read as
        // in double quotes.
        ['inline-img-quotes', "Single: <img src='/media/single.jpg' alt='Single &amp; \"quoted\"' title='Single title'>, double: <img src=\"/media/double.jpg\" alt=\"Double\"> and lazy <img data-src='/media/lazy-single.jpg' alt='Lazy'>. End of quotes.", [
            ['p', 'End of quotes.', ' Edited.', 'End of quotes.', 'End of quotes. Edited.'],
        ]],
        // Work 65D: an <img> tag in place of a link's or an image's address
        // is that address, in angle brackets; elsewhere it is an image.
        ['inline-img-addresses', "See [the logo](<img/logo.png>), ![Logo](<img/logo.png> \"Logo\") and [a clip](<img/clip.mp3>), with a raw <img src=\"/media/raw.jpg\" alt=\"Raw\"> image. End of img addresses.", [
            ['p', 'End of img addresses.', ' Edited.', 'End of img addresses.', 'End of img addresses. Edited.'],
        ]],
        // Images and media at absolute addresses (Work 59C, M15).
        ['inline-remote-media', "Remote: ![A remote photo](https://example.com/photos/remote.png \"Remote title\"), a raw <img src=\"https://example.com/raw-remote.jpg\" alt=\"Raw remote\"> and [A remote clip](https://example.com/media/remote-clip.mp4). End of remote media.", [
            ['p', 'End of remote media.', ' Edited.', 'End of remote media.', 'End of remote media. Edited.'],
        ]],
        ['inline-autolinks', "Visit https://example.com/path?x=1&y=2. Or (https://example.com/a(b)) and https://example.com/trailing, then [mail me](mailto:someone@example.com) and [anchor](#section-2). End of links.", [
            ['p', 'End of links.', ' Edited.', 'End of links.', 'End of links. Edited.'],
        ]],
        // Work 88B: an address right after a letter outside A to Z is a link.
        ['address-after-letters', "\u{6771}\u{4EAC}https://example.com/tokyo and caf\u{00E9}https://example.com/cafe, \u{0441}\u{043C}.\u{0441}\u{0430}\u{0439}\u{0442}https://example.com/site, but seehttps://example.com/see, 2https://example.com/two and _https://example.com/three stay text. End of addresses after letters.", [
            ['p', 'End of addresses after letters.', ' Edited.', 'End of addresses after letters.', 'End of addresses after letters. Edited.'],
            ['p', ', but ', 'still ', ', but see', ', but still see'],
        ]],
        // Work 89: an address ends before the marks that close bold or italics
        // opened before it, and keeps its own marks without such an opening.
        ['address-in-marks', "**see https://example.com/a** and **see https://example.com/b**, then **see https://example.com/c.** and ***https://example.com/d*** or _see https://example.com/e_ or __see https://example.com/f__.\n\n**\u{6771}\u{4EAC}https://example.com/g**\u{3067}\u{3059}, **https://example.com/h**,**https://example.com/i** and **one https://example.com/j and [two_](/k_l) `**` https://example.com/m**\n\nhttps://web.archive.org/web/*/example.com, https://example.com/*, *see* https://web.archive.org/web/*/example.com, https://example.com/n_ and https://example.com/__o__ keep theirs, *and https://web.archive.org/web/*/example.com does too*, as **https://example.com/***.\n\n- **see https://example.com/p**\n- *https://example.com/q*\n\n> _see https://example.com/r_\n\n## A **https://example.com/s**\n\n| **https://example.com/t** | b |\n| --- | --- |\n| `**https://example.com/u**` | *see https://example.com/v* |\n\nEnd of addresses in marks.", [
            ['p', 'End of addresses in marks.', ' Edited.', 'End of addresses in marks.', 'End of addresses in marks. Edited.'],
            ['p', ' or ', 'else ', ' or _see', ' or else _see'],
            ['p', ', then ', 'on ', ', then **see', ', then on **see'],
        ]],
        // Work 88B: a square bracket before a link is text, on the page as in
        // the panes. One with brackets in its label stays text.
        ['link-in-brackets', "A [[note](https://example.com/note)] and [sic][[source](https://example.com/source)], [[one](/one) and [two](/two)], [see [three](/three) for more], [[![Map](/media/map.png)](/four)], [ alone [five](/five), `[`[six](/six) and [a [b] c](/seven).\n\n- [ ] [task](/task)\n- [x][done](/done)\n\n| [[cell](/cell)] | b |\n| --- | --- |\n| c | [d [e](/e)] |\n\nEnd of brackets.", [
            ['p', 'End of brackets.', ' Edited.', 'End of brackets.', 'End of brackets. Edited.'],
            ['a', 'sour', 'x', '[source](', '[sourxce]('],
            ['p', ' for more]', '.', 'for more]', 'for more].'],
        ]],
        // Underscores in an address are not emphasis: an edited label keeps
        // the address and title exactly as written.
        ['inline-underscore-urls', "Read the [setup guide](https://example.com/setup_guide_v2 \"Setup_title\") or https://example.com/a_b_c/ today. End of underscores.", [
            ['p', 'End of underscores.', ' Edited.', 'End of underscores.', 'End of underscores. Edited.'],
            ['a', 'setup', ' full', '[setup guide](', '[setup full guide]('],
        ]],
        // Phone links are links; ./ and ../ addresses still point at # (Work 59D).
        ['inline-tel', "Call [the office](tel:+15550100), dial [emergency](tel:911) or [the desk](TEL:+1-555-0100;ext=12), but [up a level](../x) and [next door](./x) stay unlinked. End of phone links.", [
            ['p', 'End of phone links.', ' Edited.', 'End of phone links.', 'End of phone links. Edited.'],
        ]],
        ['inline-unsafe',"Unsafe [script link](javascript:alert(1)) stays safe, <b>tags</b> show as text, 5 < 6 & 7 > 3, caf\u{00E9} \u{00FC}n\u{00EF}code \u{2713} \u{1F642}. End of unsafe.", [
            ['p', 'End of unsafe.', ' Edited.', 'End of unsafe.', 'End of unsafe. Edited.'],
        ]],
        ['nbsp', "Non-breaking{$nbsp}space and&nbsp;entity&#160;forms.\nEnd of spacing.", [
            ['p', 'End of spacing.', ' Edited.', 'End of spacing.', 'End of spacing. Edited.'],
        ]],
        ['media-only', "![Solo image](/media/solo.jpg \"Solo title\")\n\n[Solo audio](/media/solo.mp3)", []],
        ['html-figure', "<figure class=\"wp-block-image\"><img src=\"/media/fig.jpg\" alt=\"Figure alt\"><figcaption>Figure caption</figcaption></figure>", []],
        ['html-picture', "<picture><source srcset=\"/media/pic.webp\" type=\"image/webp\"><img src=\"/media/pic.jpg\" alt=\"Picture alt\"></picture>", []],
        ['html-wordpress', "<!-- wp:image {\"id\":7} -->\n<figure class=\"wp-block-image\"><img data-src=\"/media/lazy-fig.jpg\" alt=\"Lazy figure\"><noscript><img src=\"/media/lazy-fig.jpg\" alt=\"Lazy figure\"></noscript></figure>\n<!-- /wp:image -->", []],
        ['adjacent-blocks', CORPUS_ALPHA . "\n- List right after\n## Heading right after\n> Quote right after\n```\ncode right after\n```\n| A | B |\n| --- | --- |\n| 1 | 2 |\n" . CORPUS_OMEGA, [], true],
        ['spacing', "\n\n  " . CORPUS_ALPHA . "\n\n\n\nMiddle paragraph.   \n\t\n" . CORPUS_OMEGA . "\n\n\n", [], true],
        ['leading-title', "# Leading title\n\n" . CORPUS_ALPHA . "\n\n" . CORPUS_OMEGA, [], true],
        // Work 65A: a lone # on the first line takes its text from the line
        // after it, as it did before.
        ['leading-lone-hash', "#\n" . CORPUS_ALPHA . "\n\n" . CORPUS_OMEGA, [], true],
        // Work 65D: with spaces before its #, the first line is text, as it
        // is further down.
        ['leading-indented-title', "  # Leading title\n\n" . CORPUS_ALPHA . "\n\n" . CORPUS_OMEGA, [], true],
    ];
}

/**
 * The corpus cases with nested lists, or numbered lists that do not start
 * at 1, and the HTML each must render between its Alpha and Omega
 * paragraphs (Work 59C). Before Work 59C, they rendered flat and from 1.
 */
function corpus_lists(): array
{
    return [
        'ul-nested' => '<ul><li>Parent item<ul><li>Nested child<ul><li>Deep grandchild</li></ul></li><li>Second nested child</li></ul></li><li>Second parent<ul><li>Tab-indented child</li></ul></li></ul>',
        'ol-start' => '<ol start="3"><li>Third step</li><li>Fourth step</li><li>Fifth step</li></ol>',
        'list-mixed' => '<ol><li>Gather the tools<ul><li>Hammer</li><li>Saw</li></ul></li><li>Build the frame<ol start="3"><li>Measure twice</li><li>Cut once<ul><li>Check the angle</li></ul></li></ol></li><li>Paint it</li></ol>',
        'list-start-numbers' => '<ol start="5"><li>Fifth item</li><li>Sixth item<ol start="0"><li>Nested from zero</li><li>Nested next</li></ol></li></ol>' . "\n" . '<ol start="7"><li>Leading zeros</li></ol>' . "\n" . '<ol><li>Starts at one</li></ol>',
        'list-deep' => '<ul><li>Level one<ul><li>Level two<ul><li>Level three<ol><li>Level four</li></ol></li></ul></li></ul></li><li>Back to one<ul><li>Tab child<ul><li>Tab grandchild</li></ul></li><li>Two spaces under one</li></ul></li></ul>',
        'list-after-paragraph' => '<p>Lead-in line</p>' . "\n" . '<ul><li>Item under the lead-in<ol><li>Its first step</li></ol></li></ul>' . "\n" . '<ul><li>After a blank line<ul><li>Its child</li></ul></li></ul>',
        'quote-nested-list' => '<blockquote><ul><li>Quoted parent<ul><li>Quoted child<ol start="3"><li>Quoted grandchild</li></ol></li></ul></li></ul></blockquote>',
    ];
}

/** Every case as the editor test runs it, with the Alpha and Omega edits added. */
function corpus_runs(): array
{
    $runs = [];
    foreach (corpus_cases() as $case) {
        [$id, $markdown, $edits] = $case;
        $whole = $case[3] ?? false;
        $body = $whole ? $markdown : CORPUS_ALPHA . "\n\n" . $markdown . "\n\n" . CORPUS_OMEGA;
        $all = [];
        if (str_contains($body, CORPUS_ALPHA)) {
            $all[] = ['p', CORPUS_ALPHA, ' Edited.', CORPUS_ALPHA, 'Alpha paragraph. Edited.'];
        }
        if (str_contains($body, CORPUS_OMEGA)) {
            $all[] = ['p', CORPUS_OMEGA, ' Edited.', CORPUS_OMEGA, 'Omega paragraph. Edited.'];
        }
        foreach (array_merge($all, $edits) as $edit) {
            if (!str_contains($body, $edit[3])) {
                throw new RuntimeException('Corpus case ' . $id . ' does not hold ' . json_encode($edit[3]));
            }
        }
        $runs[] = ['id' => $id, 'markdown' => $body, 'edits' => array_map(static fn(array $edit): array => [
            'selector' => $edit[0], 'text' => $edit[1], 'typed' => $edit[2], 'find' => $edit[3], 'replace' => $edit[4],
        ], array_merge($all, $edits))];
    }
    return $runs;
}

/** The whole corpus as one body, for the Admin form saves. */
function corpus_body(): string
{
    $parts = [CORPUS_ALPHA];
    foreach (corpus_cases() as $case) {
        if (($case[3] ?? false) === true) {
            continue;
        }
        $parts[] = $case[1];
        $parts[] = 'Between ' . $case[0] . '.';
    }
    $parts[] = CORPUS_OMEGA;
    return implode("\n\n", $parts);
}
