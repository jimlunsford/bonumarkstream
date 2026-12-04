<?php
/**
 * Editor Markdown corpus test (Work 59A).
 *
 * The Stream Post and Page editors open in Visual mode, and an edit there is
 * written back into the Markdown body. Only what the owner edited may change.
 *
 * The corpus holds every construct bms_markdown_to_html() and
 * bms_inline_markdown() in _bonumark_stream/app/markdown.php render: each
 * heading level, rules, fenced code with and without a language and left
 * open, tables with and without outer pipes, alignment, and short or long
 * rows, quotes with blocks inside and nested quotes, bullet lists with each
 * marker and with indented items, ordered lists with any first number,
 * paragraphs written over several lines, code spans, bold and italic in both
 * spellings, links and images with and without titles, audio and video
 * links, raw <img> tags, bare links, unsafe links, HTML-looking text,
 * non-breaking spaces, imported HTML images (figure, picture, noscript, and
 * wp:image comments), blocks written with no blank line between them, and
 * extra blank lines. Each case sits between an "Alpha paragraph." and an
 * "Omega paragraph." unless it says otherwise.
 *
 * In Chrome, in the Stream Post editor and in the Page editor, each case is
 * put in the Markdown field and shown in the Visual pane, then:
 *
 * - shown again in Markdown with no edit: it must be byte-identical;
 * - a letter is typed and deleted in the Visual pane: byte-identical;
 * - the paragraph before it, the paragraph after it, and the edits the case
 *   names inside it are made, one at a time: only the edited line changes.
 *
 * Then the real Admin forms: a body holding the whole corpus is saved as a
 * Stream Post with Update Post and as a Page with Save, from Visual
 * mode with no edit, after a letter typed and deleted, and after an edit to
 * its first paragraph. The stored bodies must be byte-identical or differ by
 * the edit alone, and the public pages must render as before the edit, apart
 * from the edit: titles, list items, and code languages included.
 *
 * BMS_EDITOR_CORPUS_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with BMS_DB_DANGER_RESET=1.
 * BMS_EDITOR_CORPUS_REPORT optionally names a directory to keep the browser
 * log, the results, and screenshots in.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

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

function corpus_replace_first(string $text, string $find, string $replace): string
{
    $at = strpos($text, $find);
    return $at === false ? $text : substr_replace($text, $replace, $at, strlen($find));
}

/** Every Bonumark write path stores a body with one newline before and after it. */
function corpus_stored(string $body): string
{
    return "\n" . $body . "\n";
}

function corpus_show(?string $actual, string $expected): string
{
    if ($actual === $expected) {
        return 'byte-identical';
    }
    if ($actual === null) {
        return 'missing';
    }
    $at = 0;
    $limit = min(strlen($actual), strlen($expected));
    while ($at < $limit && $actual[$at] === $expected[$at]) {
        $at++;
    }
    $from = max(0, $at - 30);
    return 'differs at byte ' . $at . ': expected ' . json_encode(substr($expected, $from, 90), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
        . ', got ' . json_encode(substr($actual, $from, 90), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** The rendered body of a public Stream Post or Page. */
function corpus_public_body(string $html, string $class): ?string
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    $nodes = (new DOMXPath($document))->query('//div[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]');
    if ($nodes === false || $nodes->length === 0) {
        return null;
    }
    $inner = '';
    foreach ($nodes->item(0)->childNodes as $child) {
        $inner .= $document->saveHTML($child);
    }
    return trim($inner);
}

$source = (string)getenv('BMS_EDITOR_CORPUS_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_EDITOR_CORPUS_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_EDITOR_CORPUS_REPORT') : sys_get_temp_dir() . '/bms-editor-corpus-' . bin2hex(random_bytes(4));

bts_section('Editor Markdown corpus', static function () use ($source, $report): void {
    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }

    $runs = corpus_runs();
    $body = corpus_body();
    $forms = [
        ['corpus-markdown', 'stream', 'markdown'],
        ['corpus-save', 'stream', 'none'],
        ['corpus-touch', 'stream', 'touch'],
        ['corpus-edit', 'stream', 'edit'],
        ['corpus-page-markdown', 'page', 'markdown'],
        ['corpus-page-save', 'page', 'none'],
        ['corpus-page-touch', 'page', 'touch'],
        ['corpus-page-edit', 'page', 'edit'],
    ];
    $records = [['corpus-scratch', 'stream', corpus_stored(CORPUS_ALPHA)], ['corpus-page-scratch', 'page', corpus_stored(CORPUS_ALPHA)]];
    foreach ($forms as [$slug, $type]) {
        $records[] = [$slug, $type, corpus_stored($body)];
    }

    $site = bts_site_start(['source' => $source]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', ?, '', ?, '{}', ?, ?, ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
        foreach ($arguments['records'] as [$slug, $type, $body]) {
            $insert->execute([$owner, ucwords(str_replace('-', ' ', $slug)), $slug, $type, $body, $type === 'page' ? 'Page' : 'Stream', $type === 'page' ? 'page' : 'stream',
                'content/' . ($type === 'page' ? 'pages/published' : 'published') . '/' . $slug . '.md', hash('sha256', $body)]);
        }
        bts_out(['seeded' => count($arguments['records'])]);
        PHP, ['records' => $records]);

    $visitor = [];
    $publicPath = static fn(string $slug, string $type): string => $type === 'page' ? '/pages/' . $slug . '/' : '/stream/' . $slug . '/';
    $publicClass = static fn(string $type): string => $type === 'page' ? 'site-page-content' : 'stream-card-content';
    $before = [];
    foreach (['corpus-edit' => 'stream', 'corpus-page-edit' => 'page'] as $slug => $type) {
        $response = bts_request($site, $publicPath($slug, $type), $visitor);
        $before[$slug] = corpus_public_body((string)$response['body'], $publicClass($type));
        bts_check($before[$slug] !== null && str_contains($before[$slug], 'Alpha paragraph.'), 'The public ' . ($type === 'page' ? 'Page' : 'Stream Post') . ' shows the corpus before the edit');
    }

    @mkdir($report, 0700, true);
    file_put_contents($report . '/cases.json', json_encode(['runs' => $runs, 'forms' => $forms], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $log = $report . '/browser.log';
    $browser = proc_open(['node', __DIR__ . '/editor-markdown-corpus-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($browser);
    $results = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $editors = $results['editors'] ?? [];
    $saved = $results['saved'] ?? [];
    if (!bts_check($status === 0 && count($editors) === 2 && count($saved) === count($forms), 'Chrome ran the corpus in both editors and made every Admin form save (' . count($editors) . ' editors, ' . count($saved) . ' saves)')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    // The corpus, case by case, in each editor.
    foreach (['stream' => 'Stream Post', 'page' => 'Page'] as $editor => $label) {
        foreach ($runs as $run) {
            $outcome = $editors[$editor][$run['id']] ?? [];
            $problems = [];
            foreach (['none' => 'no edit', 'touch' => 'a letter typed and deleted'] as $variant => $name) {
                $actual = $outcome[$variant] ?? null;
                if ($actual !== $run['markdown']) {
                    $problems[] = $name . ': ' . corpus_show($actual, $run['markdown']);
                }
            }
            foreach ($run['edits'] as $index => $edit) {
                $expected = corpus_replace_first($run['markdown'], $edit['find'], $edit['replace']);
                $actual = $outcome['edits'][$index] ?? null;
                if ($actual !== $expected) {
                    $problems[] = 'edit after ' . json_encode($edit['text'], JSON_UNESCAPED_UNICODE) . ': ' . corpus_show(is_string($actual) ? $actual : null, $expected);
                }
            }
            bts_check($problems === [], $label . ' editor, ' . $run['id'] . ': no edit and a typed-and-deleted letter are byte-identical, and each of ' . count($run['edits']) . ' edits changes only its line' . ($problems === [] ? '' : ' (' . implode('; ', $problems) . ')'));
        }
    }

    // The real Admin forms.
    foreach ($forms as [$slug, $type, $variant]) {
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type]);
        $stored = $row === [] ? null : (string)$row['content_body'];
        $updated = (string)($row['updated_at'] ?? '') !== '2026-01-05 09:00:00';
        $expected = corpus_stored($variant === 'edit' ? corpus_replace_first($body, CORPUS_ALPHA, 'Alpha paragraph. Edited.') : $body);
        // A published Page's main button reads Save; a published Stream Post's, Update Post.
        $button = $type === 'page' ? 'The Page editor\'s Save' : 'Update Post';
        $what = [
            'markdown' => 'from Markdown mode with no edit',
            'none' => 'from Visual mode with no edit',
            'touch' => 'from Visual mode after a letter typed and deleted',
            'edit' => 'from Visual mode after an edit to the first paragraph',
        ][$variant];
        bts_check($updated && $stored === $expected, $button . ' ' . $what . ' stores ' . ($variant === 'edit' ? 'the edit and nothing else' : 'the body byte-identical') . ' (' . ($updated ? corpus_show($stored, $expected) : 'not saved') . ')');
    }

    // The public pages after the Visual edit.
    foreach (['corpus-edit' => 'stream', 'corpus-page-edit' => 'page'] as $slug => $type) {
        $label = $type === 'page' ? 'Page' : 'Stream Post';
        $after = corpus_public_body((string)bts_request($site, $publicPath($slug, $type), $visitor)['body'], $publicClass($type));
        $expected = $before[$slug] === null ? null : corpus_replace_first($before[$slug], '<p>Alpha paragraph.</p>', '<p>Alpha paragraph. Edited.</p>');
        bts_check($after !== null && $after === $expected, 'The public ' . $label . ' renders as before the Visual edit, apart from the edit (' . ($after === null || $expected === null ? 'missing' : corpus_show($after, $expected)) . ')');
        foreach ([
            'link title' => 'title="Docs title"',
            'image title' => 'title="Diagram title"',
            'video link' => '<video controls preload="metadata" src="/media/clip.mp4"></video>',
            'code language' => '<code class="language-php">',
            'ordered list from 3' => '<ol><li>Third step</li><li>Fourth step</li><li>Fifth step</li></ol>',
            'nested list items' => '<li>Parent item</li><li>Nested child</li><li>Deep grandchild</li><li>Second nested child</li><li>Second parent</li><li>Tab-indented child</li>',
            'table' => '<th>Name</th><th>Value</th>',
            'imported figure image' => 'alt="Figure alt"',
        ] as $name => $needle) {
            bts_check($after !== null && str_contains($after, $needle), 'The public ' . $label . ' keeps the ' . $name . ' after the Visual edit');
        }
    }

    $revisions = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "revisions` WHERE slug = 'corpus-edit'")->fetchColumn();
    bts_check($revisions === 1, 'The Visual-edit save records the previous version as a revision (' . $revisions . ')');
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Editor Markdown corpus test');
