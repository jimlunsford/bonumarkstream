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
        ['paragraph-lines', "First line of a wrapped paragraph\nsecond line of it\n   indented third line\nlast line with two trailing spaces  \nfinal line.", [
            ['p', 'final line.', ' Edited.', 'final line.', 'final line. Edited.'],
            ['p', 'second line of it', ' too', "second line of it\n", "second line of it too\n"],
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
        ['inline-media', "Listen: [Episode one](/media/episode.mp3) and watch [A clip](/media/clip.mp4 \"Clip title\"). Raw image: <img src=\"/media/raw.jpg\" alt=\"Raw alt\" title=\"Raw title\"> and lazy <img data-src=\"/media/lazy.jpg\" alt=\"\">. End of media.", [
            ['p', 'End of media.', ' Edited.', 'End of media.', 'End of media. Edited.'],
        ]],
        ['inline-autolinks', "Visit https://example.com/path?x=1&y=2. Or (https://example.com/a(b)) and https://example.com/trailing, then [mail me](mailto:someone@example.com) and [anchor](#section-2). End of links.", [
            ['p', 'End of links.', ' Edited.', 'End of links.', 'End of links. Edited.'],
        ]],
        // Underscores in an address are not emphasis: an edited label keeps
        // the address and title exactly as written.
        ['inline-underscore-urls', "Read the [setup guide](https://example.com/setup_guide_v2 \"Setup_title\") or https://example.com/a_b_c/ today. End of underscores.", [
            ['p', 'End of underscores.', ' Edited.', 'End of underscores.', 'End of underscores. Edited.'],
            ['a', 'setup', ' full', '[setup guide](', '[setup full guide]('],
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
