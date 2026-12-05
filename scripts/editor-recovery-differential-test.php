<?php
/**
 * Editor Recovery differential test (Work 59E, M17).
 *
 * Editor Recovery decides that a block of a post is v0.8.7's rewrite of a
 * block of an earlier revision by running _bonumark_stream/app/editor-v087.php,
 * a PHP port of what v0.8.7's editor did to a post's Markdown on a save. This
 * test proves the port against v0.8.7 itself:
 *
 * - A disposable install of v0.8.7 (2e25085) holds the corpus of
 *   scripts/fixtures/editor-recovery-documents.php and seeded generated
 *   documents as Stream Posts. Chrome opens each in v0.8.7's own editor page
 *   and reads what the editor would send: from Markdown or Preview mode,
 *   from Visual mode, and after two more trips through Markdown mode and
 *   back (scripts/editor-recovery-differential-browser-test.cjs).
 * - A disposable install of this tree, with the same media files, media
 *   records and address, runs the port on the same documents. Every text
 *   must be identical, byte for byte; the port may not decline any of them.
 * - Each group of blocks the port reports gives, run alone, the same texts
 *   it gives inside its post: the property Editor Recovery relies on to
 *   compare a post block by block.
 * - The corpus is also saved through v0.8.7's own Update button from
 *   Markdown and Visual mode, twice from Visual mode, and v0.8.7 stores what
 *   the port says it stores. Those saves are the fixtures of
 *   scripts/editor-recovery-runtime-test.php
 *   (scripts/fixtures/editor-recovery-v087.json): the test fails if they no
 *   longer match. BMS_EDITOR_RECOVERY_WRITE_FIXTURE=1 writes that file anew.
 *
 * BMS_EDITOR_RECOVERY_V087_SOURCE names a checkout of v0.8.7 (2e25085); the
 * test checks the files it runs. BMS_EDITOR_RECOVERY_GENERATED (default
 * 400) sets how many documents are generated, BMS_EDITOR_RECOVERY_SEED
 * (default 5917) their seed. BMS_EDITOR_RECOVERY_TEST_SOURCE optionally
 * selects the application tree whose port is tested, by default this
 * checkout. Requires BMS_DB_* with BMS_DB_DANGER_RESET=1,
 * Node.js with playwright-core (NODE_PATH), and Chrome
 * (BMS_BROWSER_EXECUTABLE, or /usr/bin/google-chrome).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/editor-recovery-documents.php';
bts_require_database();

const EDR_V087_FILES = [
    'VERSION' => '02939ea165d14df175ec4d4212b9937ec97bd5d4d79133a013a0ced33cc17aa6',
    'assets/editor.js' => 'f150b4dbcd5f5e07422b8993606e620333b62b9d9f007746af70c8760a30d5fb',
    '_bonumark_stream/app/markdown.php' => '9c17e1fa9e847b9810bb787f9af0bfae3d63ae170e5d525ae6cfc5b674635081',
    '_bonumark_stream/app/media.php' => '6e7e534709e1a37d90829b87563d3478422078b7f585502f25cb3e547f3ebc2c',
    '_bonumark_stream/app/editor.php' => 'f17cea8dff90db5fbca345caba0cf756bf77564f658a6802effc19f10c9d28aa',
    '_bonumark_stream/app/functions.php' => '45184907a9e475f8ebeff8140db38bb67e7e181129ab39a5c18cd8598937e4ed',
    'admin/edit.php' => '41f4abc5b4fad64a9b72264ea1ca1da76c2a78817be0e66fea4a3409041b930a',
];
const EDR_FIXTURE = __DIR__ . '/fixtures/editor-recovery-v087.json';

$v087 = rtrim((string)getenv('BMS_EDITOR_RECOVERY_V087_SOURCE'), '/');
$generatedCount = max(0, (int)(getenv('BMS_EDITOR_RECOVERY_GENERATED') ?: 400));
$seed = (int)(getenv('BMS_EDITOR_RECOVERY_SEED') ?: 5917);
$writeFixture = getenv('BMS_EDITOR_RECOVERY_WRITE_FIXTURE') === '1';
$source = (string)getenv('BMS_EDITOR_RECOVERY_TEST_SOURCE') ?: dirname(__DIR__);

/** A value as a check's label shows it. */
function edr_show(mixed $value): string
{
    return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) ?: 'null';
}

/** Where two texts first differ, for a failure's label. */
function edr_difference(string $expected, string $actual): string
{
    $at = 0;
    $length = min(strlen($expected), strlen($actual));
    while ($at < $length && $expected[$at] === $actual[$at]) {
        $at++;
    }
    $from = max(0, $at - 30);
    return 'at byte ' . $at . ': v0.8.7 ' . edr_show(mb_strcut($expected, $from, 80)) . ', port ' . edr_show(mb_strcut($actual, $from, 80));
}

/** Insert published Stream Posts into the v0.8.7 install: slug => body. */
function edr_v087_posts(string $site, array $posts): void
{
    foreach (array_chunk($posts, 200, true) as $chunk) {
        bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, 'published', 'stream', '', ?, '{}', 'Stream', 'stream', ?, NULL, '2026-01-05', NULL, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', '2026-01-05 09:00:00')");
            foreach ($arguments['posts'] as $slug => $body) {
                $insert->execute([$owner, 'Post ' . $slug, $slug, $body, 'content/published/' . $slug . '.md', hash('sha256', $body)]);
            }
            bts_out(true);
            PHP, ['posts' => $chunk]);
    }
}

/** Run the browser script; returns its results. */
function edr_browser(string $site, array $arguments, string $report): array
{
    $file = $report . '/arguments.json';
    file_put_contents($file, json_encode($arguments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    $browser = proc_open(['node', __DIR__ . '/editor-recovery-differential-browser-test.cjs', bts_site($site)['base'], $file, $report], [0 => ['pipe', 'r'], 1 => ['file', $report . '/browser.log', 'w'], 2 => ['file', $report . '/browser.log', 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($browser);
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    $result['status'] = $status;
    return $result;
}

bts_section('Editor Recovery differential test', static function () use ($v087, $generatedCount, $seed, $writeFixture, $source): void {
    if (!bts_check($v087 !== '' && is_dir($v087), 'BMS_EDITOR_RECOVERY_V087_SOURCE names a checkout of v0.8.7')) {
        return;
    }
    foreach (EDR_V087_FILES as $file => $hash) {
        if (!bts_check(is_file($v087 . '/' . $file) && hash_file('sha256', $v087 . '/' . $file) === $hash, 'The checkout holds v0.8.7\'s ' . $file)) {
            return;
        }
    }
    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    if (!bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }

    // v0.8.7, opening its editor in Markdown mode.
    $old = bts_site_start(['source' => $v087, 'config' => ['default_editor_mode' => 'markdown']]);
    $base = bts_site($old)['base'];
    bts_run($old, edr_media_code(), ['media' => edr_media()]);
    $corpus = edr_corpus($base);
    $documents = $corpus + edr_generate($seed, $generatedCount, $base);
    $slugs = [];
    $posts = [];
    foreach (array_keys($documents) as $index => $name) {
        $slugs[$name] = sprintf('d%05d', $index);
        $posts[$slugs[$name]] = $documents[$name];
    }
    // The corpus again, to be saved from each mode.
    $saves = [];
    foreach ($corpus as $name => $body) {
        foreach (['markdown' => 'm', 'visual' => 'v', 'visual-twice' => 'w'] as $mode => $letter) {
            $slug = $letter . sprintf('%04d', count($saves));
            $posts[$slug] = $body;
            $saves[] = ['name' => $name, 'mode' => $mode, 'slug' => $slug];
        }
    }
    edr_v087_posts($old, $posts);

    $report = sys_get_temp_dir() . '/bms-editor-recovery-differential-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $saveList = [];
    foreach ($saves as $save) {
        $saveList[] = ['file' => $save['slug'] . '.md', 'mode' => $save['mode'] === 'markdown' ? 'markdown' : 'visual'];
    }
    // A second save of each visual-twice post, from Visual mode again.
    foreach ($saves as $save) {
        if ($save['mode'] === 'visual-twice') {
            $saveList[] = ['file' => $save['slug'] . '.md', 'mode' => 'visual'];
        }
    }
    $started = microtime(true);
    $result = edr_browser($old, ['password' => BTS_OWNER_PASSWORD, 'converts' => array_map(static fn(string $slug): string => $slug . '.md', array_values($slugs)), 'saves' => $saveList], $report);
    fwrite(STDOUT, 'Chrome read ' . count($result['converts'] ?? []) . ' documents and made ' . count($result['saves'] ?? []) . ' saves in ' . round(microtime(true) - $started, 1) . " s.\n");
    if (!bts_check($result['status'] === 0 && ($result['errors'] ?? []) === [] && count($result['converts'] ?? []) === count($slugs), 'Chrome ran v0.8.7\'s editor on every document' . (($result['errors'] ?? []) === [] ? '' : ' (' . implode('; ', array_slice((array)$result['errors'], 0, 5)) . ')'))) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }
    $stored = bts_run($old, <<<'PHP'
        $out = [];
        $select = $pdo->prepare('SELECT content_body FROM `' . $prefix . 'posts` WHERE slug = ?');
        foreach ($arguments['slugs'] as $slug) {
            $select->execute([$slug]);
            $out[$slug] = (string)$select->fetchColumn();
        }
        bts_out($out);
        PHP, ['slugs' => array_column($saves, 'slug')]);
    bts_site_stop($old);

    // This tree, with the same media and the same address, runs the port.
    $new = bts_site_start(['source' => $source, 'config' => ['base_url' => $base]]);
    bts_run($new, edr_media_code(), ['media' => edr_media()]);
    $port = [];
    foreach (array_chunk($documents, 100, true) as $chunk) {
        $port += (array)bts_run($new, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/editor-v087.php';
            $out = [];
            foreach ($arguments['documents'] as $name => $body) {
                $outputs = bms_v087_editor_outputs($body);
                $alone = [];
                if ($outputs !== null) {
                    // Each group, run alone.
                    $lines = preg_split('/\r\n|\r|\n/', $body);
                    foreach ($outputs['groups'] as $group) {
                        $first = $outputs['blocks'][$group['from']][0];
                        $last = $outputs['blocks'][$group['to']][1];
                        $own = bms_v087_editor_outputs(implode("\n", array_slice($lines, $first, $last - $first + 1)));
                        $alone[] = $own === null ? null : $own['texts'];
                    }
                }
                $out[$name] = ['outputs' => $outputs, 'alone' => $alone];
            }
            bts_out($out);
            PHP, ['documents' => $chunk]);
    }
    // A second save from Visual mode opens what the first stored.
    $again = [];
    foreach ($corpus as $name => $body) {
        $texts = $port[$name]['outputs']['texts'] ?? [];
        if ($texts !== []) {
            $again[$name] = "\n" . $texts[min(1, count($texts) - 1)] . "\n";
        }
    }
    $againTexts = (array)bts_run($new, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/editor-v087.php';
        $out = [];
        foreach ($arguments['documents'] as $name => $body) {
            $out[$name] = bms_v087_editor_outputs($body)['texts'] ?? null;
        }
        bts_out($out);
        PHP, ['documents' => $again]);
    bts_site_stop($new);

    // Compare.
    $mismatches = [];
    $declined = [];
    $groupFaults = [];
    $variantCounts = [];
    foreach ($documents as $name => $body) {
        $read = $result['converts'][$slugs[$name] . '.md'] ?? null;
        $outputs = $port[$name]['outputs'] ?? null;
        if (!is_array($read)) {
            continue;
        }
        if ($outputs === null) {
            $declined[] = $name;
            continue;
        }
        $texts = $outputs['texts'];
        $variantCounts[count($texts)] = ($variantCounts[count($texts)] ?? 0) + 1;
        foreach ($read as $k => $text) {
            $expected = (string)$text;
            $actual = (string)$texts[min($k, count($texts) - 1)];
            if ($expected !== $actual) {
                $mismatches[] = $name . ' text ' . $k . ' ' . edr_difference($expected, $actual) . ' in ' . edr_show($body);
                break;
            }
        }
        // The groups add up to each text, and each group run alone gives its own texts.
        foreach ($texts as $k => $text) {
            $pieces = array_values(array_filter(array_map(static fn(array $group): string => (string)$group['texts'][$k], $outputs['groups']), static fn(string $piece): bool => $piece !== ''));
            if (implode("\n\n", $pieces) !== $text) {
                $groupFaults[] = $name . ': the groups of text ' . $k . ' do not add up to it';
            }
        }
        foreach ($outputs['groups'] as $g => $group) {
            $own = $port[$name]['alone'][$g] ?? null;
            foreach ($group['texts'] as $k => $text) {
                $alone = $own === null ? null : (string)$own[min($k, count($own) - 1)];
                if ($alone !== $text) {
                    $groupFaults[] = $name . ': group ' . $g . ' alone gives ' . edr_show($alone) . ' for text ' . $k . ', not ' . edr_show($text);
                    break;
                }
            }
        }
    }
    $total = count($documents);
    fwrite(STDOUT, 'Texts per document (Markdown, Visual, further rounds): ' . edr_show($variantCounts) . "\n");
    bts_check($declined === [], 'The port answers for every document (' . count($declined) . ' of ' . $total . ' declined' . ($declined === [] ? '' : ': ' . implode(', ', array_slice($declined, 0, 10))) . ')');
    bts_check($mismatches === [], 'The port gives v0.8.7\'s texts for all ' . $total . ' documents, ' . count($corpus) . ' of the corpus and ' . $generatedCount . ' generated from seed ' . $seed . ' (' . count($mismatches) . ' differ)');
    foreach (array_slice($mismatches, 0, 15) as $mismatch) {
        fwrite(STDOUT, '  ' . $mismatch . "\n");
    }
    bts_check($groupFaults === [], 'Every group of blocks gives the same texts alone as in its post (' . count($groupFaults) . ' faults)');
    foreach (array_slice($groupFaults, 0, 10) as $fault) {
        fwrite(STDOUT, '  ' . $fault . "\n");
    }

    // The saves v0.8.7 stored, against the port and the committed fixture.
    $fixture = ['commit' => '2e25085412ccd0e58c1f90eb0117fccd57a56cc9', 'note' => 'Written by scripts/editor-recovery-differential-test.php from what v0.8.7\'s own editor sent and its own save stored. {base} stands for the address of the site.', 'items' => []];
    $saveFaults = [];
    foreach ($saves as $save) {
        $body = $corpus[$save['name']];
        $saved = (string)($stored[$save['slug']] ?? '');
        $outputs = $port[$save['name']]['outputs'] ?? null;
        $texts = $outputs['texts'] ?? [];
        $expected = match ($save['mode']) {
            'markdown' => $texts[0] ?? null,
            'visual' => $texts[min(1, count($texts) - 1)] ?? null,
            default => null,
        };
        if ($save['mode'] === 'visual-twice') {
            $second = $againTexts[$save['name']] ?? null;
            $expected = is_array($second) && $second !== [] ? (string)$second[min(1, count($second) - 1)] : null;
        }
        if ($expected === null || $saved !== "\n" . $expected . "\n") {
            $saveFaults[] = $save['name'] . ' (' . $save['mode'] . '): v0.8.7 stored ' . edr_show($saved) . ', the port says ' . edr_show($expected === null ? null : "\n" . $expected . "\n");
        }
        $fixture['items'][$save['name']][$save['mode']] = str_replace($base, '{base}', $saved);
        $fixture['items'][$save['name']]['original'] = str_replace($base, '{base}', $body);
    }
    bts_check($saveFaults === [], 'v0.8.7 stores what the port says for the corpus saved from Markdown mode, from Visual mode, and twice from Visual mode (' . count($saveFaults) . ' differ)');
    foreach (array_slice($saveFaults, 0, 10) as $fault) {
        fwrite(STDOUT, '  ' . $fault . "\n");
    }
    $encoded = json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    if ($writeFixture) {
        file_put_contents(EDR_FIXTURE, $encoded);
        fwrite(STDOUT, 'Wrote ' . EDR_FIXTURE . "\n");
    }
    bts_check(is_file(EDR_FIXTURE) && (string)file_get_contents(EDR_FIXTURE) === $encoded, 'scripts/fixtures/editor-recovery-v087.json holds exactly what v0.8.7 stored for the corpus');
    if (getenv('BMS_TEST_SITE_KEEP') !== '1') {
        bts_remove_tree($report);
    }
});

bts_finish('Editor Recovery differential test');
