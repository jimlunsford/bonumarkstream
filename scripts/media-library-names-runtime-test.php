<?php
/**
 * Media Library names: HTTP regression test (Work 66C).
 *
 * An image finds a Media Library file by name. On a disposable install with
 * the Remote API on, whose library holds files under new names, with the
 * names they were uploaded with:
 *
 * - The owner's own content: an image finds a file by its /media/ address,
 *   by the name the library keeps it under, or by the name it was uploaded
 *   with, matched whole; the newest of several files with one upload name
 *   wins. A name that only starts like a stored name, a name holding % or _,
 *   a name holding *, and the name of a file the library does not record
 *   find nothing.
 * - A refused address written //host/media/... shows this site's file at
 *   that path only when the file exists.
 * - A Commenter's profile: its About text finds a file only by the name the
 *   library keeps it under or by its /media/ address, never by the name it
 *   was uploaded with. The owner's profile keeps the upload name.
 * - The Remote API refuses, with HTTP 422 and saving nothing, content whose
 *   image names a library file by the name it was uploaded with, as a draft
 *   and as a published post. Content that names files by their stored names
 *   or their /media/ addresses is published and shows those files.
 *
 * BMS_MEDIA_NAMES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_MEDIA_NAMES_TEST_SOURCE') ?: dirname(__DIR__), '/');

$site = bts_site_start([
    'source' => $source,
    'config' => [
        'site_name' => 'Media Names Fixture', 'site_tagline' => 'Media names',
        'remote_posting_enabled' => '1', 'remote_posting_direct_publish_enabled' => '1',
        'remote_posting_rate_limit_per_minute' => '600',
    ],
    'accounts' => ['commenter' => 'commenter'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');

// The library: each file is kept under a new name, in media/2026/12/.
$png = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII=');
$files = [
    // key => [stored name, upload name]
    'passport' => ['bms-0a0a0a0a0a0a0a0a0a0a0a0a.png', 'passport-scan.png'],
    'holiday' => ['bms-0b0b0b0b0b0b0b0b0b0b0b0b.png', 'holiday.png'],
    'cliff' => ['bms-0c0c0c0c0c0c0c0c0c0c0c0c.png', 'cliff.png'],
    'harbor-older' => ['bms-0d0d0d0d0d0d0d0d0d0d0d0d.png', 'harbor.png'],
    'harbor-newer' => ['bms-0e0e0e0e0e0e0e0e0e0e0e0e.png', 'harbor.png'],
];
$paths = (array)bts_run($site, <<<'PHP'
    $folder = __DIR__ . '/media/2026/12';
    if (!is_dir($folder)) {
        mkdir($folder, 0755, true);
    }
    $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
    $insert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, privacy_status, privacy_note, created_at, updated_at) VALUES (?, ?, ?, 'image/png', ?, 1, 1, 'Fixture', '', ?, 'cleaned', '', ?, ?)");
    $paths = [];
    $n = 0;
    foreach ($arguments['files'] as $key => [$stored, $upload]) {
        $path = 'media/2026/12/' . $stored;
        file_put_contents(__DIR__ . '/' . $path, base64_decode($arguments['png']));
        $at = sprintf('2026-12-%02d 12:00:00', ++$n);
        $insert->execute([$stored, $upload, $path, filesize(__DIR__ . '/' . $path), $owner, $at, $at]);
        $paths[$key] = $path;
    }
    // A file on disk that the library does not record.
    file_put_contents($folder . '/orphan-photo.png', base64_decode($arguments['png']));
    bts_out($paths);
    PHP, ['files' => $files, 'png' => base64_encode($png)]);
bts_expect(count($paths) === count($files), 'The library holds ' . count($files) . ' files under new names (' . bts_show($paths) . ')');

/** The src of each image of $html, in order. */
$sources = static function (string $html): array {
    preg_match_all('/<img\b[^>]*?\bsrc="([^"]*)"/i', $html, $matches);
    return $matches[1];
};

bts_section('The owner\'s own content', static function () use ($site, $paths, $sources): void {
    $cases = [
        'upload name, on another host' => ['![P](https://example.com/photos/passport-scan.png)', '/' . $paths['passport']],
        'upload name, as written in another case and with a space' => ['![P](Passport Scan.png)', '/' . $paths['passport']],
        'stored name' => ['![H](' . basename($paths['holiday']) . ')', '/' . $paths['holiday']],
        '/media/ address' => ['![C](/' . $paths['cliff'] . ')', '/' . $paths['cliff']],
        'upload name of two files' => ['![R](harbor.png)', '/' . $paths['harbor-newer']],
        'a name that only starts like stored names' => ['![B](https://cdn.example.org/b.png)', 'https://cdn.example.org/b.png'],
        'a name holding %' => ['![W](https://cdn.example.org/%25.png)', 'https://cdn.example.org/%25.png'],
        'a stored name with _ for each character' => ['![U](https://cdn.example.org/bms-________________________.png)', 'https://cdn.example.org/bms-________________________.png'],
        'the name of a file the library does not record' => ['![O](orphan-photo.png)', 'orphan-photo.png'],
    ];
    $rendered = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/markdown.php';
        $out = [];
        foreach ($arguments['cases'] as $label => [$markdown, $expected]) {
            $out[$label] = bms_markdown_to_html($markdown, false);
        }
        $out['*'] = bms_markdown_to_html('![S](*.png)', false);
        bts_out($out);
        PHP, ['cases' => $cases]);
    foreach ($cases as $label => [$markdown, $expected]) {
        $html = (string)($rendered[$label] ?? '');
        bts_check($sources($html) === [$expected], 'An image named by ' . $label . ' shows ' . $expected . ' (' . bts_show($html) . ')');
    }
    bts_check(!str_contains((string)($rendered['*'] ?? ''), '<img'), 'An image named *.png finds no file and, its address refused, is left out (' . bts_show($rendered['*'] ?? '') . ')');
});

bts_section('A refused //host/media/ address', static function () use ($site, $paths, $sources): void {
    $rendered = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/markdown.php';
        bts_out([
            'missing' => bms_markdown_to_html('![M](//cdn.example.org/media/2026/12/missing.png)', false),
            'existing' => bms_markdown_to_html('![E](//cdn.example.org/' . $arguments['path'] . ')', false),
        ]);
        PHP, ['path' => $paths['cliff']]);
    bts_check(!str_contains((string)($rendered['missing'] ?? ''), '<img'), 'An image at //host/media/ whose file does not exist here is left out (' . bts_show($rendered['missing'] ?? '') . ')');
    bts_check($sources((string)($rendered['existing'] ?? '')) === ['/' . $paths['cliff']], 'An image at //host/media/ whose file exists here shows that file (' . bts_show($rendered['existing'] ?? '') . ')');
});

/** The profile page of $username, after its About text is saved as $about. */
$profile = static function (string $username, string $about) use ($site): array {
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        $id = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = " . $pdo->quote($arguments['username']))->fetchColumn();
        bms_profile_identity_save($id, ['about_markdown' => $arguments['about']], ['about_markdown']);
        bts_out(true);
        PHP, ['username' => $username, 'about' => $about]);
    $jar = [];
    return bts_request($site, '/profile/' . $username, $jar);
};

bts_section('Profiles', static function () use ($profile, $paths, $sources): void {
    $about = "![P](https://cdn.example.org/passport-scan.png)\n\n![B](https://cdn.example.org/b.png)\n\n![H](" . basename($paths['holiday']) . ")\n\n![C](/" . $paths['cliff'] . ")";
    $commenter = $profile('commenter', $about);
    $shown = $sources($commenter['body']);
    bts_expect($commenter['status'] === 200, 'The Commenter\'s profile answers (HTTP ' . $commenter['status'] . ')');
    bts_check(!str_contains($commenter['body'], basename($paths['passport'])), 'The Commenter\'s About text names a file by its upload name, and the profile does not show that file');
    bts_check(in_array('https://cdn.example.org/passport-scan.png', $shown, true) && in_array('https://cdn.example.org/b.png', $shown, true), 'The Commenter\'s images named by an upload name, and by a name that only starts like stored names, show their written addresses (' . bts_show($shown) . ')');
    bts_check(in_array('/' . $paths['holiday'], $shown, true) && in_array('/' . $paths['cliff'], $shown, true), 'The Commenter\'s images named by a stored name and by a /media/ address show those files (' . bts_show($shown) . ')');

    $owner = $profile('owner', "![P](https://cdn.example.org/passport-scan.png)");
    bts_check($owner['status'] === 200 && in_array('/' . $paths['passport'], $sources($owner['body']), true), 'The owner\'s About text names a file by its upload name, and the owner\'s profile shows that file (' . bts_show($sources($owner['body'])) . ')');
});

bts_section('The Remote API', static function () use ($site, $prefix, $paths, $sources): void {
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        bts_out((string)(bms_api_create_token('Publishing', ['status:read', 'stream:draft', 'stream:publish'], null, $owner)['plain_token'] ?? ''));
        PHP);
    bts_expect(strlen($token) > 30, 'A publishing token exists');
    $create = static function (array $payload) use ($site, $token): array {
        $jar = [];
        $response = bts_request($site, '/api/v1/stream/posts.php', $jar, null, [
            'method' => 'POST', 'body' => (string)json_encode($payload, JSON_UNESCAPED_SLASHES),
            'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        ]);
        $json = json_decode($response['body'], true);
        return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
    };
    $posts = static fn(): int => (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn());');

    $before = $posts();
    foreach ([
        'a published post' => ['content' => "Scan\n\n![P](https://cdn.example.org/passport-scan.png)", 'status' => 'published', 'confirm_publish' => true],
        'a draft' => ['content' => "Scan\n\n![P](passport-scan.png)", 'status' => 'draft'],
        'a raw <img> tag' => ['content' => '<img src="https://cdn.example.org/passport-scan.png" alt="P">', 'status' => 'published', 'confirm_publish' => true],
    ] as $label => $payload) {
        $refused = $create($payload);
        $error = is_array($refused['json']['error'] ?? null) ? $refused['json']['error'] : [];
        bts_check($refused['status'] === 422 && (string)($error['code'] ?? '') === 'media_name_not_allowed', 'The API refuses ' . $label . ' whose image names a library file by its upload name, with HTTP 422 media_name_not_allowed (' . bts_show(substr($refused['body'], 0, 300)) . ')');
    }
    bts_check($posts() === $before, 'The refused requests save no post');

    $accepted = $create(['content' => "Kept\n\n![H](" . basename($paths['holiday']) . ")\n\n![C](/" . $paths['cliff'] . ")\n\n![B](https://cdn.example.org/b.png)", 'status' => 'published', 'confirm_publish' => true]);
    $url = (string)($accepted['json']['post']['public_url'] ?? '');
    bts_expect(in_array($accepted['status'], [200, 201], true) && $url !== '', 'The API publishes content whose images name files by stored name and /media/ address (' . bts_show(substr($accepted['body'], 0, 300)) . ')');
    $jar = [];
    $page = bts_request($site, (string)parse_url($url, PHP_URL_PATH), $jar);
    $shown = $sources($page['body']);
    bts_check($page['status'] === 200 && in_array('/' . $paths['holiday'], $shown, true) && in_array('/' . $paths['cliff'], $shown, true), 'The published post shows the files named by stored name and by /media/ address (' . bts_show($shown) . ')');
    bts_check(in_array('https://cdn.example.org/b.png', $shown, true), 'The published post shows an image whose name only starts like stored names at its written address (' . bts_show($shown) . ')');
});

bts_finish('Media library names test');
