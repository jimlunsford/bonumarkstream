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
 * rows, quotes with blocks inside and nested quotes, bulleted and numbered
 * lists nested and mixed at any depth, with each marker, with tabs, and
 * starting at any number, indented items that are not nested, lists in
 * quotes, paragraphs written over several lines, code spans, bold and italic in both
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
 * - each list in the Visual pane must be the list the server renders: the
 *   same kind, first number, nesting, and item text; for the cases with
 *   nested lists or numbered lists that do not start at 1, the lists
 *   corpus_lists() names (Work 59C);
 * - each link, image, and media element in the Visual pane and in the
 *   Preview pane must point where the server's does (Work 59C, M15);
 * - each line break in the Visual pane and in the Preview pane must be
 *   where the server renders one (Work 65A);
 * - the alt text and title of each image, and the title of each link, in
 *   the Visual pane and in the Preview pane must read as the server's do
 *   (Work 65A);
 * - shown again in Markdown with no edit: it must be byte-identical;
 * - a letter is typed and deleted in the Visual pane: byte-identical;
 * - the paragraph before it, the paragraph after it, and the edits the case
 *   names inside it are made, one at a time: only the edited line changes.
 *
 * The whole corpus, opened in the Visual pane of a Stream Post and of a Page,
 * must show every list as the public Stream Post and Page show it, and the
 * Visual and Preview panes must point every link, image, and media element
 * where the public page does, show each line break where it does, and show
 * the alt text and titles it does.
 *
 * Then the real Admin forms: a body holding the whole corpus is saved as a
 * Stream Post with Update Post and as a Page with Save, from Visual
 * mode with no edit, after a letter typed and deleted, and after an edit to
 * its first paragraph. The stored bodies must be byte-identical or differ by
 * the edit alone, and the public pages must render as before the edit, apart
 * from the edit: titles, list items, and code languages included.
 *
 * Last, links made in the Visual pane of a Stream Post, and saved with
 * Update Post, must be stored with their URLs, never "#" (Work 59C, M15):
 * a paragraph of links copied and pasted with Chrome's own copy and paste,
 * a link pasted from another page, a link pasted as Markdown text, and links
 * to https, mailto, and relative URLs made with the link control, in Visual
 * and in Markdown mode.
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

require __DIR__ . '/fixtures/markdown-corpus.php';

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
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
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
    // Stream Posts that links are made in, and what each must store.
    $links = [
        ['links-paste', 'paste', "Source with a [docs link](https://example.com/docs) and [mail](mailto:owner@example.com).\n\nCopied here.\n\nOutside here.\n\nText here.", [
            'a paragraph of links copied and pasted in the Visual pane' => ['[docs link](https://example.com/docs)', 2, '[mail](mailto:owner@example.com)', 2],
            'a link pasted from another page' => ['[an outside link](https://example.com/outside)', 1],
            'a link pasted as Markdown text' => ['[a pasted text link](https://example.com/text-paste)', 1],
        ]],
        ['links-control', 'control', 'Web link, mail link, and page link.', [
            'an https link made with the Visual link control' => ['[Web](https://example.com/control)', 1],
            'a mailto link made with the Visual link control' => ['[mail](mailto:owner@example.com)', 1],
            'a relative link made with the Visual link control' => ['[page](about/)', 1],
        ]],
        ['links-markdown-control', 'markdown-control', 'Write to me.', [
            'a mailto link made with the Markdown link control' => ['[me](mailto:owner@example.com)', 1],
        ]],
    ];
    foreach ($links as [$slug, , $markdown]) {
        $records[] = [$slug, 'stream', corpus_stored($markdown)];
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

    // Work 66D, item 7: a media link to the site's own address keeps its
    // player, and one to another site is a plain link with its text and
    // title, on the public page and in both panes, which run on the site.
    $origin = bts_site($site)['origin'];
    $runs[] = ['id' => 'media-addresses', 'markdown' => CORPUS_ALPHA . "\n\n[Clip here](" . $origin . bts_site($site)['path'] . "/media/clip-here.mp4) and [Clip elsewhere](https://cdn.example.net/clip.mp4 \"Elsewhere\"). End of media.\n\n" . CORPUS_OMEGA, 'edits' => [
        ['selector' => 'p', 'text' => CORPUS_ALPHA, 'typed' => ' Edited.', 'find' => CORPUS_ALPHA, 'replace' => 'Alpha paragraph. Edited.'],
        ['selector' => 'p', 'text' => 'End of media.', 'typed' => ' Edited.', 'find' => 'End of media.', 'replace' => 'End of media. Edited.'],
        ['selector' => 'p', 'text' => CORPUS_OMEGA, 'typed' => ' Edited.', 'find' => CORPUS_OMEGA, 'replace' => 'Omega paragraph. Edited.'],
    ]];

    // What the server renders for each case, without the first H1 stripped,
    // as the Visual pane shows it.
    $rendered = bts_run($site, <<<'PHP'
        if (!function_exists('bms_markdown_to_html')) {
            require __DIR__ . '/_bonumark_stream/app/markdown.php';
        }
        $html = [];
        foreach ($arguments['runs'] as $id => $markdown) {
            $html[$id] = bms_markdown_to_html($markdown, false);
        }
        bts_out($html);
        PHP, ['runs' => array_column($runs, 'markdown', 'id')]);
    $nested = corpus_lists();
    foreach ($runs as $index => $run) {
        $runs[$index]['html'] = (string)($rendered[$run['id']] ?? '');
        $runs[$index]['lists'] = $nested[$run['id']] ?? null;
    }
    $media = (string)($rendered['media-addresses'] ?? '');
    bts_check(str_contains($media, '<video controls preload="metadata" src="' . $origin . bts_site($site)['path'] . '/media/clip-here.mp4"></video>') && str_contains($media, '<a href="https://cdn.example.net/clip.mp4" title="Elsewhere">Clip elsewhere</a>') && substr_count($media, '<video') === 1,
        'The server plays a video at the site\'s own address and links one on another site with its text and title (' . json_encode($media, JSON_UNESCAPED_SLASHES) . ')');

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
    file_put_contents($report . '/cases.json', json_encode(['runs' => $runs, 'forms' => $forms, 'links' => array_map(static fn(array $link): array => [$link[0], $link[1]], $links)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $log = $report . '/browser.log';
    $status = bts_command(['node', __DIR__ . '/editor-markdown-corpus-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report], $log)['status'];
    $results = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $editors = $results['editors'] ?? [];
    $saved = $results['saved'] ?? [];
    $linked = array_filter($results['links'] ?? [], static fn($outcome): bool => is_array($outcome) && !isset($outcome['error']));
    if (!bts_check($status === 0 && count($editors) === 2 && count($saved) === count($forms) && count($linked) === count($links), 'Chrome ran the corpus in both editors and made every Admin form save (' . count($editors) . ' editors, ' . count($saved) . ' corpus saves, ' . count($linked) . ' of ' . count($links) . ' link saves)')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    // The corpus, case by case, in each editor.
    foreach (['stream' => 'Stream Post', 'page' => 'Page'] as $editor => $label) {
        foreach ($runs as $run) {
            $outcome = $editors[$editor][$run['id']] ?? [];
            $problems = [];
            $lists = $outcome['lists'] ?? null;
            if (!is_array($lists) || ($lists['pane'] ?? null) !== ($lists['server'] ?? [])) {
                $problems[] = 'the Visual pane shows ' . json_encode($lists['pane'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' where the server renders ' . json_encode($lists['server'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
            if ($run['lists'] !== null && (!is_array($lists) || ($lists['pane'] ?? null) !== ($lists['expected'] ?? []))) {
                $problems[] = 'the Visual pane shows ' . json_encode($lists['pane'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', not the nested and numbered ' . json_encode($lists['expected'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            }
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
            $targets = $outcome['targets'] ?? null;
            foreach (['pane' => 'the Visual pane', 'preview' => 'the Preview pane'] as $key => $name) {
                if (!is_array($targets) || ($targets[$key] ?? null) !== ($targets['server'] ?? [])) {
                    $problems[] = $name . ' points to ' . json_encode($targets[$key] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' where the server renders ' . json_encode($targets['server'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $breaks = $outcome['breaks'] ?? null;
            foreach (['pane' => 'the Visual pane', 'preview' => 'the Preview pane'] as $key => $name) {
                if (!is_array($breaks) || ($breaks[$key] ?? null) !== ($breaks['server'] ?? [])) {
                    $problems[] = $name . ' shows line breaks in ' . json_encode($breaks[$key] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' where the server renders them in ' . json_encode($breaks['server'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $texts = $outcome['texts'] ?? null;
            foreach (['pane' => 'the Visual pane', 'preview' => 'the Preview pane'] as $key => $name) {
                if (!is_array($texts) || ($texts[$key] ?? null) !== ($texts['server'] ?? [])) {
                    $problems[] = $name . ' shows alt text and titles ' . json_encode($texts[$key] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' where the server renders ' . json_encode($texts['server'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $textCount = count((array)($texts['server'] ?? []));
            $breakCount = count((array)($breaks['server'] ?? []));
            $targetCount = count((array)($targets['server'] ?? []));
            $listCount = count((array)($lists['server'] ?? []));
            bts_check($problems === [], $label . ' editor, ' . $run['id'] . ': ' . ($listCount > 0 ? 'the Visual pane shows its ' . $listCount . ' list' . ($listCount === 1 ? '' : 's') . ' as the server renders ' . ($listCount === 1 ? 'it' : 'them') . ($run['lists'] !== null ? ', nested and numbered as written' : '') . ', ' : '')
                . ($targetCount > 0 ? 'the Visual and Preview panes point its ' . $targetCount . ' link' . ($targetCount === 1 ? '' : 's') . ', image' . ($targetCount === 1 ? '' : 's') . ', and media where the server does, ' : '')
                . ($breakCount > 0 ? 'the Visual and Preview panes show the line breaks of its ' . $breakCount . ' block' . ($breakCount === 1 ? '' : 's') . ' where the server does, ' : '')
                . ($textCount > 0 ? 'the Visual and Preview panes show the alt text and titles of its ' . $textCount . ' image' . ($textCount === 1 ? '' : 's') . ' and titled link' . ($textCount === 1 ? '' : 's') . ' as the server does, ' : '')
                . 'no edit and a typed-and-deleted letter are byte-identical, and each of ' . count($run['edits']) . ' edits changes only its line' . ($problems === [] ? '' : ' (' . implode('; ', $problems) . ')'));
        }
    }

    // The whole corpus in the Visual pane and on the public page.
    foreach (['stream' => 'Stream Post', 'page' => 'Page'] as $type => $label) {
        $shown = $results['public_lists'][$type] ?? [];
        $pane = $shown['pane'] ?? null;
        bts_check(is_array($pane) && count($pane) > 10 && $pane === ($shown['public'] ?? null), 'The Visual pane of the whole corpus shows every list as the public ' . $label . ' shows it (' . (is_array($pane) ? count($pane) : 0) . ' lists'
            . (is_array($pane) && $pane === ($shown['public'] ?? null) ? '' : '; first difference: ' . json_encode(array_values(array_diff_assoc((array)$pane, (array)($shown['public'] ?? [])))[0] ?? 'count', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . ')');
        $broken = $results['public_breaks'][$type] ?? [];
        foreach (['pane' => 'Visual', 'preview' => 'Preview'] as $key => $name) {
            $same = is_array($broken['public'] ?? null) && count($broken['public']) >= 3 && ($broken[$key] ?? null) === $broken['public'];
            bts_check($same, 'The ' . $name . ' pane of the whole corpus shows each line break where the public ' . $label . ' does (' . (is_array($broken['public'] ?? null) ? count($broken['public']) : 0) . ' blocks with breaks'
                . ($same ? '' : '; shown ' . json_encode($broken[$key] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ', public ' . json_encode($broken['public'] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . ')');
        }
        $texts = $results['public_texts'][$type] ?? [];
        foreach (['pane' => 'Visual', 'preview' => 'Preview'] as $key => $name) {
            $same = is_array($texts['public'] ?? null) && count($texts['public']) >= 10 && ($texts[$key] ?? null) === $texts['public'];
            bts_check($same, 'The ' . $name . ' pane of the whole corpus shows the alt text and title of each image and the title of each link as the public ' . $label . ' does (' . (is_array($texts['public'] ?? null) ? count($texts['public']) : 0) . ' images and titled links'
                . ($same ? '' : '; first difference: ' . json_encode(array_values(array_diff_assoc((array)($texts[$key] ?? []), (array)($texts['public'] ?? [])))[0] ?? 'count', JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) . ')');
        }
        $pointed = $results['public_targets'][$type] ?? [];
        $public = $pointed['public'] ?? null;
        foreach (['pane' => 'Visual', 'preview' => 'Preview'] as $key => $name) {
            $shownTargets = $pointed[$key] ?? null;
            $differences = [];
            foreach ((array)$public as $index => $target) {
                if (($shownTargets[$index] ?? null) !== $target) {
                    $differences[] = json_encode($target, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . ' shown as ' . json_encode($shownTargets[$index] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }
            }
            $same = is_array($public) && count($public) > 20 && $shownTargets === $public;
            bts_check($same, 'The ' . $name . ' pane of the whole corpus points every link, image, and media element where the public ' . $label . ' does (' . (is_array($public) ? count($public) : 0) . ' targets'
                . ($same ? '' : '; ' . count($differences) . ' differ, first: ' . implode('; ', array_slice($differences, 0, 4)) . (is_array($shownTargets) && is_array($public) && count($shownTargets) !== count($public) ? '; ' . count($shownTargets) . ' shown' : '')) . ')');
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
            'ordered list from 3' => '<ol start="3"><li>Third step</li><li>Fourth step</li><li>Fifth step</li></ol>',
            'nested list items' => '<ul><li>Parent item<ul><li>Nested child<ul><li>Deep grandchild</li></ul></li><li>Second nested child</li></ul></li><li>Second parent<ul><li>Tab-indented child</li></ul></li></ul>',
            'mixed nested lists and their numbers' => '<ol><li>Gather the tools<ul><li>Hammer</li><li>Saw</li></ul></li><li>Build the frame<ol start="3"><li>Measure twice</li><li>Cut once<ul><li>Check the angle</li></ul></li></ol></li><li>Paint it</li></ol>',
            'table' => '<th>Name</th><th>Value</th>',
            'imported figure image' => 'alt="Figure alt"',
        ] as $name => $needle) {
            bts_check($after !== null && str_contains($after, $needle), 'The public ' . $label . ' keeps the ' . $name . ' after the Visual edit');
        }
    }

    $revisions = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "revisions` WHERE slug = 'corpus-edit'")->fetchColumn();
    bts_check($revisions === 1, 'The Visual-edit save records the previous version as a revision (' . $revisions . ')');

    // Links made in the editor, saved with Update Post.
    foreach ($links as [$slug, , $markdown, $expectations]) {
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'stream']);
        $stored = $row === [] ? '' : (string)$row['content_body'];
        $updated = (string)($row['updated_at'] ?? '') !== '2026-01-05 09:00:00';
        $error = (string)($results['links'][$slug]['error'] ?? '');
        foreach ($expectations as $what => $needles) {
            $missing = [];
            foreach (array_chunk($needles, 2) as [$needle, $count]) {
                if (substr_count($stored, $needle) !== $count) {
                    $missing[] = $needle . ' ' . $count . '×, found ' . substr_count($stored, $needle) . '×';
                }
            }
            bts_check($updated && $missing === [], 'Update Post stores ' . $what . ' with its URL (' . ($updated ? ($missing === [] ? 'stored' : implode('; ', $missing) . '; stored: ' . json_encode(trim($stored), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)) : 'not saved' . ($error !== '' ? ': ' . $error : '')) . ')');
        }
        $empty = preg_match_all('/\]\(#[^A-Za-z0-9_\-:.]/', $stored);
        bts_check($updated && $empty === 0, 'Update Post stores no link to "#" in ' . $slug . ' (' . ($updated ? $empty . ' found' . ($empty > 0 ? ': ' . json_encode(trim($stored), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : '') : 'not saved') . ')');
        $shownBody = corpus_public_body((string)bts_request($site, $publicPath($slug, 'stream'), $visitor)['body'], $publicClass('stream'));
        bts_check($shownBody !== null && !str_contains($shownBody, 'href="#"'), 'The public Stream Post ' . $slug . ' links nowhere to "#"');
    }
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Editor Markdown corpus test');
