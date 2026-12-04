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
 * BMS_MARKDOWN_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Needs no database.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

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
];

$snapshot = json_decode((string)file_get_contents(__DIR__ . '/fixtures/markdown-corpus-html.json'), true);
$before = is_array($snapshot['cases'] ?? null) ? $snapshot['cases'] : [];
$runs = corpus_runs();
renderer_check(count($runs) > 30 && count($before) === count($runs), 'The 7afeee0 rendering of every corpus case is on file (' . count($before) . ' of ' . count($runs) . ')');

$same = [];
$different = [];
foreach ($runs as $run) {
    $id = $run['id'];
    $now = ['public' => bms_markdown_to_html($run['markdown']), 'plain' => bms_markdown_to_html($run['markdown'], false)];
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

echo 'Markdown renderer corpus test: ' . $passed . ' passed, ' . $failed . ' failed.' . "\n";
exit($failed === 0 ? 0 : 1);
