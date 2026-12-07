<?php
/**
 * Editor round-trip regression test (Work 51).
 *
 * The Markdown field is the body the editor saves. The Visual pane shows a
 * rendering of it that cannot hold everything Markdown can, so the editor
 * may write the pane back into the field only after the owner edits in it.
 *
 * A disposable install holds Stream Posts and a Page whose bodies contain a
 * nested list, an ordered list that starts at 3, link and image titles, and a
 * fenced code block with a language, and Markdown the Visual pane shows but
 * writes back otherwise: underscore emphasis, star bullets, a list numbered
 * with parentheses, a setext heading, a reference link, a backslash line
 * break, a tilde fence, indented code, an autolink, and a table's alignment
 * row. A write-back without an edit changes those, so the saves below can
 * tell whether the editor wrote the pane back. Chrome then opens the real
 * editors and:
 *
 * - saves a Stream Post from Visual mode without editing it,
 * - switches Markdown, Visual, Preview, Visual and saves without editing,
 * - saves a Page from Visual mode without editing it,
 * - reopens a Stream Post in the remembered Markdown mode and saves it,
 * - adds a paragraph in Markdown mode and saves,
 * - adds words in the Visual pane and saves.
 *
 * Every save without an edit must leave the stored body byte-identical. The
 * Markdown edit must be stored exactly as typed, and the Visual edit must
 * still reach the stored body.
 *
 * BMS_EDITOR_ROUNDTRIP_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with BMS_DB_DANGER_RESET=1.
 * BMS_EDITOR_ROUNDTRIP_REPORT optionally names a directory for the browser
 * log and a screenshot.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

const ROUNDTRIP_BODY = "Intro with a [titled link](https://example.com/docs \"Docs title\") and ![A diagram](/media/diagram.png \"Diagram title\").\n\n"
    . "- Parent item\n  - Nested child\n  - Second nested child\n- Second parent\n\n"
    . "3. Third step\n4. Fourth step\n5. Fifth step\n\n"
    . "```php\n<?php echo 'fenced';\n```\n\n"
    . "Closing paragraph.\n\n"
    . "Emphasis with *stars* and __underscores__.\n\n"
    . "* Star bullet\n* Second star bullet\n\n"
    . "1) Paren step\n2) Second paren step\n\n"
    . "Setext heading\n======\n\n"
    . "A [reference link][ref] here.\n\n[ref]: https://example.com/ref \"Ref title\"\n\n"
    . "Line with a hard break\\\nnext line.\n\n"
    . "~~~js\ntilde fence\n~~~\n\n"
    . "    indented code\n\n"
    . "<https://example.com/auto>\n\n"
    . "| Left | Right |\n|:-----|------:|\n| a    | b     |\n\n"
    . "Last paragraph.";
const ROUNDTRIP_SIMPLE_BODY = "First paragraph.\n\nSecond paragraph.";

/** Every Bonumark write path stores a body as it parses it out of a document: with one newline before and after. */
function roundtrip_stored(string $body): string
{
    return "\n" . $body . "\n";
}

$source = (string)getenv('BMS_EDITOR_ROUNDTRIP_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_EDITOR_ROUNDTRIP_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_EDITOR_ROUNDTRIP_REPORT') : sys_get_temp_dir() . '/bms-editor-roundtrip-' . bin2hex(random_bytes(4));

function roundtrip_body(string $site, string $slug, string $type = 'stream'): ?string
{
    $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type]);
    return $row === [] ? null : (string)$row['content_body'];
}

function roundtrip_show(?string $stored, string $expected): string
{
    if ($stored === $expected) {
        return 'byte-identical';
    }
    return 'stored ' . json_encode($stored, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

bts_section('Editor round trip', static function () use ($source, $report): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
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
        PHP, ['records' => [
        ['roundtrip-visual', 'stream', roundtrip_stored(ROUNDTRIP_BODY)],
        ['roundtrip-modes', 'stream', roundtrip_stored(ROUNDTRIP_BODY)],
        ['roundtrip-page', 'page', roundtrip_stored(ROUNDTRIP_BODY)],
        ['roundtrip-markdown', 'stream', roundtrip_stored(ROUNDTRIP_BODY)],
        ['roundtrip-markdown-edit', 'stream', roundtrip_stored(ROUNDTRIP_BODY)],
        ['roundtrip-visual-edit', 'stream', roundtrip_stored(ROUNDTRIP_SIMPLE_BODY)],
    ]]);

    $log = $report . '/browser.log';
    @mkdir($report, 0700, true);
    $status = bts_command(['node', __DIR__ . '/editor-roundtrip-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report], $log)['status'];
    $steps = json_decode((string)@file_get_contents($report . '/results.json'), true)['steps'] ?? [];
    if (!bts_check($status === 0 && count($steps) === 6, 'Chrome completed all six editor saves (' . implode(', ', $steps) . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }

    $saved = static function (string $slug, string $type = 'stream') use ($site): bool {
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type]);
        return (string)($row['updated_at'] ?? '') !== '2026-01-05 09:00:00';
    };
    $original = roundtrip_stored(ROUNDTRIP_BODY);
    foreach ([
        ['roundtrip-visual', 'stream', 'A Visual-mode save with no edits leaves the Stream Post body byte-identical'],
        ['roundtrip-modes', 'stream', 'Switching Markdown, Visual, Preview, Visual and saving with no edits leaves the body byte-identical'],
        ['roundtrip-page', 'page', 'A Visual-mode save with no edits leaves the Page body byte-identical'],
        ['roundtrip-markdown', 'stream', 'Opening in the remembered Markdown mode and saving with no edits leaves the body byte-identical'],
    ] as [$slug, $type, $label]) {
        $stored = roundtrip_body($site, $slug, $type);
        bts_check($saved($slug, $type) && $stored === $original, $label . ' (' . ($saved($slug, $type) ? roundtrip_show($stored, $original) : 'not saved') . ')');
    }
    $edited = roundtrip_body($site, 'roundtrip-markdown-edit');
    $expectedEdit = roundtrip_stored(ROUNDTRIP_BODY . "\n\nAdded in Markdown.");
    bts_check($saved('roundtrip-markdown-edit') && $edited === $expectedEdit, 'A Markdown-mode edit is stored exactly as typed, with the rest of the body unchanged (' . roundtrip_show($edited, $expectedEdit) . ')');
    $visualEdit = roundtrip_body($site, 'roundtrip-visual-edit');
    $expectedVisual = roundtrip_stored(ROUNDTRIP_SIMPLE_BODY . ' Added in Visual.');
    bts_check($saved('roundtrip-visual-edit') && $visualEdit === $expectedVisual, 'An edit in the Visual pane is still written back to the body (' . roundtrip_show($visualEdit, $expectedVisual) . ')');

    $revisions = (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "revisions` WHERE slug = 'roundtrip-visual'")->fetchColumn();
    bts_check($revisions === 1, 'The save still records the previous version as a revision (' . $revisions . ')');
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Editor round-trip test');
