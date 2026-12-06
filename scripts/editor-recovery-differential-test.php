<?php
/**
 * Editor Recovery differential test (Work 59E, M17).
 *
 * Editor Recovery decides that a block of a post is an editor's rewrite of a
 * block of an earlier revision by running _bonumark_stream/app/editor-v087.php,
 * a PHP port of what the editor did to a post's Markdown on a save. Every
 * build from v0.5.0 to v0.8.7 saved through the same steps; the renderer
 * that filled the editor changed once, in v0.8.6, and the port holds both
 * renderers. This test proves the port against the builds themselves:
 * v0.8.7 (2e25085) for its renderer, and v0.8.5 (52607fd), v0.5.42
 * (800ee4d) and v0.5.0 (237c12a) for the renderer of v0.5.0 to v0.8.5.
 * Every build from v0.5.0 to v0.8.5 has the same renderer and one of the
 * editor scripts of those three.
 *
 * - A disposable install of each build holds the corpus of
 *   scripts/fixtures/editor-recovery-documents.php (edr_corpus() and
 *   edr_corpus_v085()) and seeded generated documents as Stream Posts.
 *   Chrome opens each in the build's own editor page and reads what the
 *   editor would send: from Markdown or Preview mode, from Visual mode, and
 *   after two more trips through Markdown mode and back
 *   (scripts/editor-recovery-differential-browser-test.cjs).
 * - A disposable install of this tree, with the same media files, media
 *   records and address, runs the port with the build's renderer on the
 *   same documents. Every text must be identical, byte for byte; the port may
 *   not decline any of them.
 * - Each group of blocks the port reports gives, run alone, the same texts
 *   it gives inside its post: the property Editor Recovery relies on to
 *   compare a post block by block. Editor Recovery runs both renderers at
 *   once; then each renderer must give its own texts, and each group alone
 *   each renderer's texts of that group.
 * - The corpus is also saved through the build's own Update button from
 *   Markdown and Visual mode, twice from Visual mode, and the build stores
 *   what the port says it stores. v0.8.7's saves of edr_corpus() and
 *   v0.8.5's saves of edr_corpus_v085() are the fixtures of
 *   scripts/editor-recovery-runtime-test.php
 *   (scripts/fixtures/editor-recovery-v087.json and
 *   scripts/fixtures/editor-recovery-v085.json): the test fails if they no
 *   longer match, and v0.5.0 and v0.5.42 must store what v0.8.5 stored.
 *   BMS_EDITOR_RECOVERY_WRITE_FIXTURE=1 writes those files anew.
 *
 * BMS_EDITOR_RECOVERY_BUILDS names a directory holding a checkout of each
 * build, named by its version (v0.8.7, v0.8.5, v0.5.42, v0.5.0); the test
 * checks the files it runs. BMS_EDITOR_RECOVERY_ONLY optionally runs some of
 * them, such as v0.8.5,v0.5.0. BMS_EDITOR_RECOVERY_GENERATED (default 400)
 * sets how many documents are generated, BMS_EDITOR_RECOVERY_SEED (default
 * 5917) their seed. BMS_EDITOR_RECOVERY_TEST_SOURCE optionally selects the
 * application tree whose port is tested, by default this checkout. Requires
 * BMS_DB_* with BMS_DB_DANGER_RESET=1, Node.js with playwright-core
 * (NODE_PATH), and Chrome (BMS_BROWSER_EXECUTABLE, or /usr/bin/google-chrome).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/editor-recovery-documents.php';
bts_require_database();

/** The builds the test runs: version => commit, the port's renderer for it, and the files it must hold (SHA-256). */
const EDR_BUILDS = [
    'v0.8.7' => ['commit' => '2e25085412ccd0e58c1f90eb0117fccd57a56cc9', 'renderer' => 'v0.8.7', 'files' => [
        'VERSION' => '02939ea165d14df175ec4d4212b9937ec97bd5d4d79133a013a0ced33cc17aa6',
        'assets/editor.js' => 'f150b4dbcd5f5e07422b8993606e620333b62b9d9f007746af70c8760a30d5fb',
        '_bonumark_stream/app/markdown.php' => '9c17e1fa9e847b9810bb787f9af0bfae3d63ae170e5d525ae6cfc5b674635081',
        '_bonumark_stream/app/media.php' => '6e7e534709e1a37d90829b87563d3478422078b7f585502f25cb3e547f3ebc2c',
        '_bonumark_stream/app/editor.php' => 'f17cea8dff90db5fbca345caba0cf756bf77564f658a6802effc19f10c9d28aa',
        '_bonumark_stream/app/functions.php' => '45184907a9e475f8ebeff8140db38bb67e7e181129ab39a5c18cd8598937e4ed',
        'admin/edit.php' => '41f4abc5b4fad64a9b72264ea1ca1da76c2a78817be0e66fea4a3409041b930a',
    ]],
    'v0.8.5' => ['commit' => '52607fd8d332af544250b936744bd09c4cd23f07', 'renderer' => 'v0.8.5', 'files' => [
        'VERSION' => 'a92b0248b8baacfaf54e8d59caaca7d5e6b9a0a25ee140c81ea973b4ae25142f',
        'assets/editor.js' => 'f150b4dbcd5f5e07422b8993606e620333b62b9d9f007746af70c8760a30d5fb',
        '_bonumark_stream/app/markdown.php' => '3f7e65c4bef02f6948c1779339616801db6a32ddc081505721a0f9d6fe1be242',
        '_bonumark_stream/app/media.php' => '6e7e534709e1a37d90829b87563d3478422078b7f585502f25cb3e547f3ebc2c',
        '_bonumark_stream/app/editor.php' => 'f17cea8dff90db5fbca345caba0cf756bf77564f658a6802effc19f10c9d28aa',
        '_bonumark_stream/app/functions.php' => '30d1ebfedc4ad1fe2540a54462f0bda8bc99a5b9731f3a787b4e036f35d282bc',
        'admin/edit.php' => '41f4abc5b4fad64a9b72264ea1ca1da76c2a78817be0e66fea4a3409041b930a',
    ]],
    'v0.5.42' => ['commit' => '800ee4d99a7738d5db49c29f702378af8ff2613a', 'renderer' => 'v0.8.5', 'files' => [
        'VERSION' => '23f6d7fd9a75660aa550c3c6b0d0df3aad131c9994b73b6cba96f9ca19a19f64',
        'assets/editor.js' => '616a0a61a56ba544726d2b2f9147acae4898267f12ffc03b9f167a62d4865e89',
        '_bonumark_stream/app/markdown.php' => '3f7e65c4bef02f6948c1779339616801db6a32ddc081505721a0f9d6fe1be242',
        '_bonumark_stream/app/media.php' => '0f2775c0eaad9356bc18641c4f2166993cd3d7fcc8123ca9f7d9a62a63ac1b55',
        '_bonumark_stream/app/editor.php' => '274ba75843924ab1ecb62098f26de40041113bfddd061d4e2514549c19f0ac8d',
        '_bonumark_stream/app/functions.php' => '66e4268702985f2f2c899d748cbbd152bb4e3b8385fc7d17bb15f93d4d3a947f',
        'admin/edit.php' => 'f9c46fa33a7acec4484bb5b8e7d8e6e132351103cf0316b1d95c51f76a4f0413',
    ]],
    'v0.5.0' => ['commit' => '237c12a2073513b0d3dd3e4970c7ba38fdf9694a', 'renderer' => 'v0.8.5', 'files' => [
        'VERSION' => 'a0ad50640139a524f86591157145bf1d4674ea9c065bfea21558f0f7b04430c8',
        'assets/editor.js' => '9b074b5c8f9e9cc8039b28be38329272f415d61954f9252fe4c39249c804bd98',
        '_bonumark_stream/app/markdown.php' => '3f7e65c4bef02f6948c1779339616801db6a32ddc081505721a0f9d6fe1be242',
        '_bonumark_stream/app/media.php' => 'a4c6e7d3ff44b25561b4cad64c803a34ee2056156d206c67a7ec579569619446',
        '_bonumark_stream/app/editor.php' => 'f3b437bf79125091288ec1da113ea2f4b963db8c184557d81ad026cba9763b11',
        '_bonumark_stream/app/functions.php' => '2fc6910a2cd6c23298b642ada1c316248e66ef532b650985a877d4ff8c1cca66',
        'admin/edit.php' => '3a616c56c3258341f54dfc03264c56be92065713e1877b1b1f67c145a5167663',
    ]],
];
/** The fixture each build's saves are compared with: v0.8.7's of edr_corpus(), and v0.8.5's of edr_corpus_v085(), which v0.5.0 and v0.5.42 also store. */
const EDR_FIXTURES = [
    'v0.8.7' => ['file' => __DIR__ . '/fixtures/editor-recovery-v087.json', 'corpus' => 'edr_corpus', 'writer' => 'v0.8.7'],
    'v0.8.5' => ['file' => __DIR__ . '/fixtures/editor-recovery-v085.json', 'corpus' => 'edr_corpus_v085', 'writer' => 'v0.8.5'],
    'v0.5.42' => ['file' => __DIR__ . '/fixtures/editor-recovery-v085.json', 'corpus' => 'edr_corpus_v085', 'writer' => 'v0.8.5'],
    'v0.5.0' => ['file' => __DIR__ . '/fixtures/editor-recovery-v085.json', 'corpus' => 'edr_corpus_v085', 'writer' => 'v0.8.5'],
];

$buildsRoot = rtrim((string)getenv('BMS_EDITOR_RECOVERY_BUILDS'), '/');
$only = array_values(array_filter(array_map('trim', explode(',', (string)getenv('BMS_EDITOR_RECOVERY_ONLY')))));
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
function edr_difference(string $build, string $expected, string $actual): string
{
    $at = 0;
    $length = min(strlen($expected), strlen($actual));
    while ($at < $length && $expected[$at] === $actual[$at]) {
        $at++;
    }
    $from = max(0, $at - 30);
    return 'at byte ' . $at . ': ' . $build . ' ' . edr_show(mb_strcut($expected, $from, 80)) . ', port ' . edr_show(mb_strcut($actual, $from, 80));
}

/**
 * Start a disposable install of $tree, the build $version, whose editor
 * opens in Markdown mode. v0.8.7 is installed as the fixture installs any
 * tree; an earlier build with its own schema and settings, and an owner in
 * the columns its users table has.
 */
function edr_build_start(string $version, string $tree): string
{
    $config = ['default_editor_mode' => 'markdown'];
    if ($version === 'v0.8.7') {
        return bts_site_start(['source' => $tree, 'config' => $config]);
    }
    $id = bts_site_start(['source' => $tree, 'install' => false]);
    $site = bts_site($id);
    $config += [
        'site_name' => 'Disposable Test Site', 'site_tagline' => 'Disposable', 'site_admin_email' => 'owner@example.test',
        'timezone' => 'UTC', 'base_url' => $site['base'], 'base_path' => $site['path'], 'security_salt' => bin2hex(random_bytes(24)),
        'scheduled_tasks_public_traffic_enabled' => '0', 'scheduled_tasks_heartbeat_enabled' => '0',
        'activitypub_enabled' => '0', 'pwa_enabled' => '0', 'mail_transport' => 'disabled', 'remote_media_import_enabled' => '0',
    ];
    $config['database'] = ['host' => (string)getenv('BMS_DB_HOST'), 'name' => (string)getenv('BMS_DB_NAME'),
        'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'charset' => 'utf8mb4', 'prefix' => $site['prefix']];
    file_put_contents($site['root'] . '/_bonumark_stream/config.php', "<?php\nreturn " . var_export($config, true) . ";\n");
    touch($site['root'] . '/_bonumark_stream/installed.lock');
    bts_run($id, <<<'PHP'
        bms_install_schema($pdo, $prefix);
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach (bms_config() as $key => $value) {
            if (is_string($value)) {
                $insert->execute([$key, $value]);
            }
        }
        $columns = $pdo->query('SHOW COLUMNS FROM `' . $prefix . 'users`')->fetchAll(PDO::FETCH_COLUMN);
        $row = array_intersect_key(['username' => 'owner', 'display_name' => 'Owner', 'email' => 'owner@example.test', 'password_hash' => password_hash((string)$arguments['password'], PASSWORD_DEFAULT), 'role' => 'admin', 'status' => 'active'], array_flip($columns));
        $names = array_keys($row);
        $placeholders = array_fill(0, count($row), '?');
        foreach (['email_verified_at', 'created_at', 'updated_at'] as $column) {
            if (in_array($column, $columns, true)) {
                $names[] = $column;
                $placeholders[] = 'UTC_TIMESTAMP()';
            }
        }
        $pdo->prepare('INSERT INTO `' . $prefix . 'users` (' . implode(', ', $names) . ') VALUES (' . implode(', ', $placeholders) . ')')->execute(array_values($row));
        bts_out(true);
        PHP, ['password' => BTS_OWNER_PASSWORD]);
    return $id;
}

/** Insert published Stream Posts into a build's install, in the columns its posts table has: slug => body. */
function edr_build_posts(string $site, array $posts): void
{
    foreach (array_chunk($posts, 200, true) as $chunk) {
        bts_run($site, <<<'PHP'
            $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
            $columns = array_flip($pdo->query('SHOW COLUMNS FROM `' . $prefix . 'posts`')->fetchAll(PDO::FETCH_COLUMN));
            $insert = null;
            foreach ($arguments['posts'] as $slug => $body) {
                $row = array_intersect_key(['author_id' => $owner, 'title' => 'Post ' . $slug, 'slug' => $slug, 'status' => 'published', 'post_type' => 'stream', 'description' => '',
                    'content_body' => $body, 'content_front_matter' => '{}', 'category' => 'Stream', 'category_slug' => 'stream', 'markdown_path' => 'content/published/' . $slug . '.md',
                    'html_path' => null, 'date_published' => '2026-01-05', 'scheduled_at' => null, 'content_hash' => hash('sha256', $body),
                    'created_at' => '2026-01-05 09:00:00', 'updated_at' => '2026-01-05 09:00:00', 'published_at' => '2026-01-05 09:00:00'], $columns);
                $insert ??= $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (' . implode(', ', array_keys($row)) . ') VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')');
                $insert->execute(array_values($row));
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

/**
 * The texts of $renderer in $outputs, which may hold the texts of several
 * renderers: of the whole text, or of group $group. A renderer that added
 * none of its own gives the first renderer's.
 */
function edr_renderer_texts(array $outputs, string $renderer, ?int $group = null): array
{
    $texts = [];
    foreach ((array)($outputs['renderers'] ?? []) as $k => $name) {
        if ($name === $renderer) {
            $texts[] = (string)($group === null ? $outputs['texts'][$k] : $outputs['groups'][$group]['texts'][$k]);
        }
    }
    $first = (string)($outputs['renderers'][0] ?? '');
    return $texts === [] && $first !== '' && $first !== $renderer ? edr_renderer_texts($outputs, $first, $group) : $texts;
}

/**
 * The port on $documents, in the install $site of this tree: with
 * $renderer alone, and each group run alone; and, with $both, with every
 * renderer at once, each renderer alone, and each group of that run alone.
 */
function edr_port(string $site, array $documents, string $renderer, bool $both): array
{
    $port = [];
    foreach (array_chunk($documents, 100, true) as $chunk) {
        $port += (array)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/editor-v087.php';
            $alone = static function (array $outputs, array $lines, array $renderers): array {
                $own = [];
                foreach ($outputs['groups'] as $group) {
                    $first = $outputs['blocks'][$group['from']][0];
                    $last = $outputs['blocks'][$group['to']][1];
                    $result = bms_v087_editor_outputs(implode("\n", array_slice($lines, $first, $last - $first + 1)), 3, $renderers);
                    $own[] = $result === null ? null : ['texts' => $result['texts'], 'renderers' => $result['renderers'] ?? []];
                }
                return $own;
            };
            $all = defined('BMS_V087_RENDERERS') ? BMS_V087_RENDERERS : null;
            $out = [];
            foreach ($arguments['documents'] as $name => $body) {
                $lines = preg_split('/\r\n|\r|\n/', $body);
                $outputs = bms_v087_editor_outputs($body, 3, [$arguments['renderer']]);
                $entry = ['outputs' => $outputs, 'alone' => $outputs === null ? [] : $alone($outputs, $lines, [$arguments['renderer']])];
                if ($arguments['both']) {
                    $merged = $all === null ? null : bms_v087_editor_outputs($body, 3, $all);
                    $entry['all'] = $all;
                    $entry['merged'] = $merged;
                    $entry['singles'] = [];
                    foreach ($all ?? [] as $each) {
                        $entry['singles'][$each] = bms_v087_editor_outputs($body, 3, [$each])['texts'] ?? null;
                    }
                    $entry['merged_alone'] = $merged === null ? [] : $alone($merged, $lines, $all);
                }
                $out[$name] = $entry;
            }
            bts_out($out);
            PHP, ['documents' => $chunk, 'renderer' => $renderer, 'both' => $both]);
    }
    return $port;
}

/**
 * Run one build against the port: its editor on every document in Chrome,
 * its saves of the corpus, and the port on the same documents. With $both,
 * also the port with every renderer at once.
 */
function edr_run_build(string $version, string $tree, string $source, int $generatedCount, int $seed, bool $writeFixture, bool $both): void
{
    $renderer = EDR_BUILDS[$version]['renderer'];
    $old = edr_build_start($version, $tree);
    $report = sys_get_temp_dir() . '/bms-editor-recovery-differential-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    try {
        $base = bts_site($old)['base'];
        bts_run($old, edr_media_code(), ['media' => edr_media()]);
        $saved = edr_corpus($base) + edr_corpus_v085($base);
        $documents = $saved + edr_generate($seed, $generatedCount, $base);
        $slugs = [];
        $posts = [];
        foreach (array_keys($documents) as $index => $name) {
            $slugs[$name] = sprintf('d%05d', $index);
            $posts[$slugs[$name]] = $documents[$name];
        }
        // The corpus again, to be saved from each mode.
        $saves = [];
        foreach ($saved as $name => $body) {
            foreach (['markdown' => 'm', 'visual' => 'v', 'visual-twice' => 'w'] as $mode => $letter) {
                $slug = $letter . sprintf('%04d', count($saves));
                $posts[$slug] = $body;
                $saves[] = ['name' => $name, 'mode' => $mode, 'slug' => $slug];
            }
        }
        edr_build_posts($old, $posts);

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
        fwrite(STDOUT, $version . ': Chrome read ' . count($result['converts'] ?? []) . ' documents and made ' . count($result['saves'] ?? []) . ' saves in ' . round(microtime(true) - $started, 1) . " s.\n");
        if (!bts_check($result['status'] === 0 && ($result['errors'] ?? []) === [] && count($result['converts'] ?? []) === count($slugs),
            'Chrome ran ' . $version . '\'s editor on every document' . (($result['errors'] ?? []) === [] ? '' : ' (' . implode('; ', array_slice((array)$result['errors'], 0, 5)) . ')'))) {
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
    } finally {
        bts_site_stop($old);
    }

    // This tree, with the same media and the same address, runs the port.
    $new = bts_site_start(['source' => $source, 'config' => ['base_url' => $base]]);
    try {
        bts_run($new, edr_media_code(), ['media' => edr_media()]);
        $port = edr_port($new, $documents, $renderer, $both);
        // A second save from Visual mode opens what the first stored.
        $again = [];
        foreach ($saved as $name => $body) {
            $texts = $port[$name]['outputs']['texts'] ?? [];
            if ($texts !== []) {
                $again[$name] = "\n" . $texts[min(1, count($texts) - 1)] . "\n";
            }
        }
        $againTexts = (array)bts_run($new, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/editor-v087.php';
            $out = [];
            foreach ($arguments['documents'] as $name => $body) {
                $out[$name] = bms_v087_editor_outputs($body, 3, [$arguments['renderer']])['texts'] ?? null;
            }
            bts_out($out);
            PHP, ['documents' => $again, 'renderer' => $renderer]);
    } finally {
        bts_site_stop($new);
    }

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
                $mismatches[] = $name . ' text ' . $k . ' ' . edr_difference($version, $expected, $actual) . ' in ' . edr_show($body);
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
            $own = $port[$name]['alone'][$g]['texts'] ?? null;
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
    fwrite(STDOUT, $version . ': texts per document (Markdown, Visual, further rounds): ' . edr_show($variantCounts) . "\n");
    bts_check($declined === [], 'The port with ' . $renderer . '\'s renderer answers for every document (' . count($declined) . ' of ' . $total . ' declined' . ($declined === [] ? '' : ': ' . implode(', ', array_slice($declined, 0, 10))) . ')');
    bts_check($mismatches === [], 'The port with ' . $renderer . '\'s renderer gives ' . $version . '\'s texts for all ' . $total . ' documents, ' . count($saved) . ' of the corpus and ' . $generatedCount . ' generated from seed ' . $seed . ' (' . count($mismatches) . ' differ)');
    foreach (array_slice($mismatches, 0, 15) as $mismatch) {
        fwrite(STDOUT, '  ' . $mismatch . "\n");
    }
    bts_check($groupFaults === [], 'With ' . $renderer . '\'s renderer, every group of blocks gives the same texts alone as in its post (' . count($groupFaults) . ' faults)');
    foreach (array_slice($groupFaults, 0, 10) as $fault) {
        fwrite(STDOUT, '  ' . $fault . "\n");
    }

    if ($both) {
        // Every renderer at once, as Editor Recovery runs the port.
        $faults = [];
        $differ = 0;
        foreach ($documents as $name => $body) {
            $entry = $port[$name] ?? [];
            $merged = $entry['merged'] ?? null;
            if (($entry['all'] ?? null) === null || $merged === null) {
                $faults[] = $name . ': the port gave no answer with every renderer at once';
                continue;
            }
            if (count(array_unique($merged['renderers'])) > 1) {
                $differ++;
            }
            foreach ($entry['all'] as $each) {
                if (edr_renderer_texts($merged, $each) !== ($entry['singles'][$each] ?? null)) {
                    $faults[] = $name . ': with every renderer, ' . $each . '\'s texts are ' . edr_show(edr_renderer_texts($merged, $each)) . ', not ' . edr_show($entry['singles'][$each] ?? null);
                }
            }
            foreach ($merged['texts'] as $k => $text) {
                $pieces = array_values(array_filter(array_map(static fn(array $group): string => (string)$group['texts'][$k], $merged['groups']), static fn(string $piece): bool => $piece !== ''));
                if (implode("\n\n", $pieces) !== $text) {
                    $faults[] = $name . ': with every renderer, the groups of text ' . $k . ' do not add up to it';
                }
            }
            foreach ($merged['groups'] as $g => $group) {
                $own = $entry['merged_alone'][$g] ?? null;
                foreach ($entry['all'] as $each) {
                    $expected = edr_renderer_texts($merged, $each, $g);
                    $alone = $own === null ? [] : edr_renderer_texts($own, $each);
                    foreach ($expected as $k => $text) {
                        if ($alone === [] || (string)$alone[min($k, count($alone) - 1)] !== $text) {
                            $faults[] = $name . ': with every renderer, group ' . $g . ' alone gives ' . edr_show($alone) . ' for ' . $each . ', not ' . edr_show($expected);
                            break 2;
                        }
                    }
                }
            }
        }
        bts_check($faults === [], 'With every renderer at once, as Editor Recovery runs the port, each renderer gives its own texts, the groups add up to every text, and each group alone gives each renderer\'s texts of it, for all ' . $total . ' documents (' . count($faults) . ' faults; the renderers read ' . $differ . ' of them differently)');
        foreach (array_slice($faults, 0, 10) as $fault) {
            fwrite(STDOUT, '  ' . $fault . "\n");
        }
    }

    // What the build stored, against the port and the committed fixture.
    $fixtureInfo = EDR_FIXTURES[$version];
    $fixtureCorpus = $fixtureInfo['corpus']($base);
    $items = [];
    $saveFaults = [];
    foreach ($saves as $save) {
        $body = $saved[$save['name']];
        $kept = (string)($stored[$save['slug']] ?? '');
        $texts = $port[$save['name']]['outputs']['texts'] ?? [];
        $expected = match ($save['mode']) {
            'markdown' => $texts[0] ?? null,
            'visual' => $texts[min(1, count($texts) - 1)] ?? null,
            default => null,
        };
        if ($save['mode'] === 'visual-twice') {
            $second = $againTexts[$save['name']] ?? null;
            $expected = is_array($second) && $second !== [] ? (string)$second[min(1, count($second) - 1)] : null;
        }
        if ($expected === null || $kept !== "\n" . $expected . "\n") {
            $saveFaults[] = $save['name'] . ' (' . $save['mode'] . '): ' . $version . ' stored ' . edr_show($kept) . ', the port says ' . edr_show($expected === null ? null : "\n" . $expected . "\n");
        }
        if (isset($fixtureCorpus[$save['name']])) {
            $items[$save['name']][$save['mode']] = str_replace($base, '{base}', $kept);
            $items[$save['name']]['original'] = str_replace($base, '{base}', $body);
        }
    }
    bts_check($saveFaults === [], $version . ' stores what the port says for the corpus saved from Markdown mode, from Visual mode, and twice from Visual mode (' . count($saveFaults) . ' of ' . count($saves) . ' differ)');
    foreach (array_slice($saveFaults, 0, 10) as $fault) {
        fwrite(STDOUT, '  ' . $fault . "\n");
    }
    $writer = $fixtureInfo['writer'];
    $fixture = ['commit' => EDR_BUILDS[$writer]['commit'], 'note' => 'Written by scripts/editor-recovery-differential-test.php from what ' . $writer . '\'s own editor sent and its own save stored'
        . ($writer === 'v0.8.5' ? ', which v0.5.0 and v0.5.42 store too' : '') . '. {base} stands for the address of the site.', 'items' => $items];
    $encoded = json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    if ($writeFixture && $writer === $version) {
        file_put_contents($fixtureInfo['file'], $encoded);
        fwrite(STDOUT, 'Wrote ' . $fixtureInfo['file'] . "\n");
    }
    bts_check(is_file($fixtureInfo['file']) && (string)file_get_contents($fixtureInfo['file']) === $encoded,
        'scripts/fixtures/' . basename($fixtureInfo['file']) . ' holds exactly what ' . $version . ' stored for ' . $fixtureInfo['corpus'] . '()');
    if (getenv('BMS_TEST_SITE_KEEP') !== '1') {
        bts_remove_tree($report);
    }
}

bts_section('Editor Recovery differential test', static function () use ($buildsRoot, $only, $generatedCount, $seed, $writeFixture, $source): void {
    $versions = $only === [] ? array_keys(EDR_BUILDS) : $only;
    if (!bts_check(array_diff($versions, array_keys(EDR_BUILDS)) === [], 'BMS_EDITOR_RECOVERY_ONLY names builds the test runs (' . implode(', ', array_keys(EDR_BUILDS)) . ')')) {
        return;
    }
    if (!bts_check($buildsRoot !== '' && is_dir($buildsRoot), 'BMS_EDITOR_RECOVERY_BUILDS names a directory of checkouts')) {
        return;
    }
    foreach ($versions as $version) {
        foreach (EDR_BUILDS[$version]['files'] as $file => $hash) {
            $path = $buildsRoot . '/' . $version . '/' . $file;
            if (!bts_check(is_file($path) && hash_file('sha256', $path) === $hash, 'The checkout ' . $version . ' holds ' . $version . '\'s ' . $file)) {
                return;
            }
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
    foreach ($versions as $index => $version) {
        edr_run_build($version, $buildsRoot . '/' . $version, $source, $generatedCount, $seed, $writeFixture, $index === 0);
    }
});

bts_finish('Editor Recovery differential test');
