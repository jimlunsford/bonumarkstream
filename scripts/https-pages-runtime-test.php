<?php
/**
 * A site that moved to HTTPS, in Chrome over HTTPS: browser regression test
 * (Work 76).
 *
 * A page opened over HTTPS plays only audio and video at https addresses of
 * its own site. A site installed over http can hold posts whose text names
 * its own files by their full http address. In Chrome, at an https address
 * without a port:
 *
 * - Admin → General, while the site's address says http, offers to change
 *   it to https, and does so with the owner's current password;
 * - a post whose text links an audio file of the site at its http address
 *   then plays it, with nothing refused by the page's Content Security
 *   Policy;
 * - the editor's Visual pane plays it too, and an edit to another paragraph
 *   saves the link as it was written, http address and all.
 *
 * scripts/site-https-runtime-test.php checks the rest over HTTP.
 *
 * BMS_HTTPS_PAGES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, and
 * BMS_HTTPS_PAGES_REPORT a directory to keep the browser log and results
 * in. Requires Chrome and the playwright-core module (NODE_PATH), PHP's
 * OpenSSL extension, which makes the test's certificate, and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_HTTPS_PAGES_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_HTTPS_PAGES_REPORT') !== '';
$report = $keepReport ? rtrim((string)getenv('BMS_HTTPS_PAGES_REPORT'), '/') : bts_temp_dir('https-pages');
if (!is_dir($report)) {
    mkdir($report, 0755, true);
}

$site = bts_site_start(['source' => $source, 'config' => ['base_url' => 'http://stream.example', 'trusted_proxies' => ['127.0.0.1']]]);
$body = "First paragraph.\n\nListen: [Harbor talk](http://stream.example/media/2026/01/talk.wav)";
$post = (int)bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    bms_upsert_database_content(['slug' => 'own-player', 'title' => 'Own player', 'description' => '', 'body' => $arguments['body'], 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00'], 'published', 'own-player.md', $owner);
    bts_out((int)$pdo->query('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'own-player'")->fetchColumn());
    PHP, ['body' => $body]);
// A tenth of a second of silence, as a WAV file.
$folder = bts_site($site)['root'] . '/media/2026/01';
bts_expect(is_dir($folder) || mkdir($folder, 0755, true), 'The media folder exists');
$samples = str_repeat("\x80", 800);
file_put_contents($folder . '/talk.wav', 'RIFF' . pack('V', 36 + strlen($samples)) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', strlen($samples)) . $samples);

bts_section('A site that moved to HTTPS, in Chrome', static function () use ($site, $post, $body, $report, $keepReport): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        return;
    }
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    $request = openssl_csr_new(['commonName' => 'stream.example'], $key, ['digest_alg' => 'sha256']);
    openssl_x509_export(openssl_csr_sign($request, null, $key, 2, ['digest_alg' => 'sha256']), $certificate);
    openssl_pkey_export($key, $private);
    $files = bts_temp_dir('certificate');
    file_put_contents($files . '/cert.pem', $certificate);
    file_put_contents($files . '/key.pem', $private);

    $log = $report . '/browser.log';
    $run = bts_command(['node', __DIR__ . '/https-pages-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report, $files . '/cert.pem', $files . '/key.pem', '/admin/edit.php?id=' . $post], $log, 120);
    $result = json_decode((string)@file_get_contents($report . '/result.json'), true) ?: [];
    $steps = (array)($result['steps'] ?? []);
    $expected = ['offer', 'empty', 'changed', 'page', 'editor', 'saved'];
    if (!bts_check($run['status'] === 0 && array_keys($steps) === $expected, 'Chrome completed every step' . ($run['timed_out'] ? ', and was stopped after 120 seconds' : '') . ' (' . implode(', ', array_keys($steps)) . (($result['error'] ?? '') !== '' ? '; ' . $result['error'] : '') . ')')) {
        fwrite(STDOUT, (string)file_get_contents($log) . "\n");
        return;
    }
    $plays = static fn(array $player): bool => ($player['found'] ?? false) === true && ($player['ready'] ?? false) === true && ($player['error'] ?? 1) === 0;
    bts_check(($steps['offer']['shown'] ?? false) === true && str_contains((string)($steps['offer']['text'] ?? ''), 'The site\'s address still says http.'), 'General at ' . ($steps['offer']['address'] ?? '') . ' offers to change the site\'s address');
    bts_check(($steps['empty']['shown'] ?? false) === true, 'With no password typed, the form is not sent');
    bts_check(str_contains((string)($steps['changed']['flash'] ?? ''), 'The site\'s address is now https://stream.example.') && ($steps['changed']['shown'] ?? true) === false && ($steps['changed']['details'] ?? '') === 'https://stream.example',
        'With the password, General says the address is now https, and offers nothing more');
    bts_check($plays((array)$steps['page']['player']) && ($steps['page']['refused'] ?? null) === [], 'The post\'s page plays the site\'s own file, stored with its http address, and refuses nothing (' . bts_show($steps['page']) . ')');
    bts_check($plays((array)$steps['editor']['player']) && ($steps['editor']['refused'] ?? null) === [], 'So does the editor\'s Visual pane (' . bts_show($steps['editor']) . ')');
    bts_check_same(trim((string)(bts_row($site, 'posts', 'id = ?', [$post])['content_body'] ?? '')), str_replace('First paragraph.', 'First paragraph. Edited.', $body), 'The post\'s text after an edit to its first paragraph');
    if ($keepReport) {
        fwrite(STDOUT, 'Kept ' . $report . "\n");
    }
});

bts_finish('Pages over HTTPS browser test');
