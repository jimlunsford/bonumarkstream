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
 * - The API reads the content as it is written and as the post's page shows
 *   it, which leaves out a first line of just "#" with the line after it:
 *   an image that the written text holds in code, opened on that line,
 *   shows on the page, so the API refuses it too.
 * - Captions are content too. For a token without media:read, the API
 *   refuses, with HTTP 422, storing no post and no media, a post whose
 *   embed has a caption with an image that names a library file by its
 *   upload name: an upload's caption, as Markdown and as a raw <img>, also
 *   after content whose first line is just "#" and whose next line opens a
 *   code block; a caption given with a reference to the token's own upload;
 *   the caption that upload was stored with; and, checked the way a request
 *   checks it with a file in place of the download, an import's caption. A
 *   caption that names a file by its stored name is published and shows
 *   that file.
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
        'remote_posting_rate_limit_per_minute' => '600', 'remote_media_upload_enabled' => '1',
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
    'notes' => ['bms-0a0a0a0a0a0a0a0a0a0a0a0a.png', 'field-notes.png'],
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
        'upload name, on another host' => ['![P](https://example.com/photos/field-notes.png)', '/' . $paths['notes']],
        'upload name, as written in another case and with a space' => ['![P](Field Notes.png)', '/' . $paths['notes']],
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
    $about = "![P](https://cdn.example.org/field-notes.png)\n\n![B](https://cdn.example.org/b.png)\n\n![H](" . basename($paths['holiday']) . ")\n\n![C](/" . $paths['cliff'] . ")";
    $commenter = $profile('commenter', $about);
    $shown = $sources($commenter['body']);
    bts_expect($commenter['status'] === 200, 'The Commenter\'s profile answers (HTTP ' . $commenter['status'] . ')');
    bts_check(!str_contains($commenter['body'], basename($paths['notes'])), 'The Commenter\'s About text names a file by its upload name, and the profile does not show that file');
    bts_check(in_array('https://cdn.example.org/field-notes.png', $shown, true) && in_array('https://cdn.example.org/b.png', $shown, true), 'The Commenter\'s images named by an upload name, and by a name that only starts like stored names, show their written addresses (' . bts_show($shown) . ')');
    bts_check(in_array('/' . $paths['holiday'], $shown, true) && in_array('/' . $paths['cliff'], $shown, true), 'The Commenter\'s images named by a stored name and by a /media/ address show those files (' . bts_show($shown) . ')');

    $owner = $profile('owner', "![P](https://cdn.example.org/field-notes.png)");
    bts_check($owner['status'] === 200 && in_array('/' . $paths['notes'], $sources($owner['body']), true), 'The owner\'s About text names a file by its upload name, and the owner\'s profile shows that file (' . bts_show($sources($owner['body'])) . ')');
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
        'a published post' => ['content' => "Notes\n\n![P](https://cdn.example.org/field-notes.png)", 'status' => 'published', 'confirm_publish' => true],
        'a draft' => ['content' => "Notes\n\n![P](field-notes.png)", 'status' => 'draft'],
        'a raw <img> tag' => ['content' => '<img src="https://cdn.example.org/field-notes.png" alt="P">', 'status' => 'published', 'confirm_publish' => true],
        // The post's page leaves out a first line of just "#" with the line
        // after it, so what the written text holds in code shows there.
        'content whose first line is just "#", before a code block' => ['content' => "#\n```\n![P](field-notes.png)\n```", 'status' => 'published', 'confirm_publish' => true],
        'content whose first line is just "#", before a code block that names a language' => ['content' => "#\n```js\n![P](field-notes.png)\n```", 'status' => 'published', 'confirm_publish' => true],
        'content whose first line is just "#", before code across lines' => ['content' => "#\n`x\n![P](field-notes.png)\nx`", 'status' => 'published', 'confirm_publish' => true],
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

bts_section('Captions in Remote API posts', static function () use ($site, $prefix, $paths, $sources): void {
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        bts_out((string)(bms_api_create_token('Uploads', ['status:read', 'stream:draft', 'stream:publish', 'media:upload'], null, $owner)['plain_token'] ?? ''));
        PHP);
    bts_expect(strlen($token) > 30, 'A token that can publish and upload, without media:read, exists');
    $send = static function (string $path, array $payload) use ($site, $token): array {
        $jar = [];
        $response = bts_request($site, $path, $jar, null, [
            'method' => 'POST', 'body' => (string)json_encode($payload, JSON_UNESCAPED_SLASHES),
            'headers' => ['Authorization: Bearer ' . $token, 'Content-Type: application/json'],
        ]);
        $json = json_decode($response['body'], true);
        return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
    };
    // A real image: the API refuses a known one-pixel placeholder.
    $image = (string)bts_run($site, <<<'PHP'
        $canvas = imagecreatetruecolor(12, 9);
        imagefilledrectangle($canvas, 0, 0, 11, 8, imagecolorallocate($canvas, 40, 120, 200));
        ob_start();
        imagepng($canvas);
        bts_out(base64_encode((string)ob_get_clean()));
        PHP);
    $upload = static fn(string $caption): array => ['filename' => 'harbor-walk.png', 'content_base64' => $image, 'alt_text' => 'Harbor walk', 'caption' => $caption];
    $count = static fn(string $table): int => (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}' . $table . '`")->fetchColumn());');
    $refusedBy = static function (array $answer): bool {
        $error = is_array($answer['json']['error'] ?? null) ? $answer['json']['error'] : [];
        return $answer['status'] === 422 && (string)($error['code'] ?? '') === 'media_name_not_allowed';
    };

    // The token's own upload, through the media endpoint, to reference.
    $own = $send('/api/v1/media.php', $upload('Taken at noon.'));
    $ownId = (int)($own['json']['media']['media_id'] ?? 0);
    bts_expect(in_array($own['status'], [200, 201], true) && $ownId > 0, 'The token uploads an image of its own (' . bts_show(substr($own['body'], 0, 200)) . ')');
    $ownNamed = $send('/api/v1/media.php', $upload('![x](field-notes.png)'));
    $ownNamedId = (int)($ownNamed['json']['media']['media_id'] ?? 0);
    bts_expect(in_array($ownNamed['status'], [200, 201], true) && $ownNamedId > 0, 'The token uploads an image of its own whose stored caption names a library file by its upload name (' . bts_show(substr($ownNamed['body'], 0, 200)) . ')');

    $posts = $count('posts');
    $media = $count('media');
    foreach ([
        "an upload's caption, as Markdown" => ['content' => 'Walk', 'media_upload' => $upload('![x](field-notes.png)')],
        "an upload's caption, as a raw <img>" => ['content' => 'Walk', 'media_upload' => $upload('<img src="field-notes.png" alt="">')],
        "an upload's caption, by an address on another site" => ['content' => 'Walk', 'media_upload' => $upload('![x](https://cdn.example.org/field-notes.png)')],
        'a caption given with a reference to its own upload' => ['content' => 'Walk', 'media_items' => [['media_id' => $ownId, 'caption' => '![x](field-notes.png)']]],
        'the caption its own upload was stored with' => ['content' => 'Walk', 'media_id' => $ownNamedId],
        "an upload's caption, in a draft" => ['content' => 'Walk', 'media_upload' => $upload('![x](field-notes.png)'), 'status' => 'draft'],
        // A code block opened on the second line runs to the end of the
        // written text, captions included; the post's page leaves that line
        // out with a first line of just "#".
        "an upload's caption, after content whose first line is just \"#\" and opens a code block" => ['content' => "#\n```", 'media_upload' => $upload('![x](field-notes.png)')],
        "an upload's caption, as a raw <img>, after content whose first line is just \"#\" and opens a code block" => ['content' => "#\n```", 'media_upload' => $upload('<img src="field-notes.png" alt="">')],
    ] as $label => $payload) {
        $payload += ['status' => 'published', 'confirm_publish' => true];
        $answer = $send('/api/v1/stream/posts.php', $payload);
        bts_check($refusedBy($answer), 'The API refuses a post whose image in ' . $label . ' names a library file by its upload name, with HTTP 422 media_name_not_allowed (HTTP ' . $answer['status'] . ', ' . bts_show(substr($answer['body'], 0, 200)) . ')');
    }
    bts_check($count('posts') === $posts, 'The refused posts save no post');
    bts_check($count('media') === $media, 'The refused posts store no media');

    // An import's caption: the request downloads the image first, which a
    // test cannot do from a public host, so its downloaded file is stood in
    // for and the post is checked as bms_api_create_remote_stream_post()
    // checks it before anything is stored.
    $import = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $results = [];
        foreach (['named' => '![x](field-notes.png)', 'raw' => '<img src="field-notes.png" alt="">', 'stored' => '![x](' . $arguments['stored'] . ')'] as $key => $caption) {
            $file = tempnam(sys_get_temp_dir(), 'bms-import-');
            file_put_contents($file, base64_decode($arguments['image']));
            $payload = ['image_url' => 'https://images.example.org/harbor-walk.png', 'alt_text' => 'Harbor walk', 'caption' => $caption];
            $plan = ['display' => 'inline', 'position' => 'after', 'items' => [[
                'payload' => $payload, 'source' => 'imported', 'url' => $payload['image_url'],
                'file' => ['name' => 'harbor-walk.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)],
            ]]];
            $plan['items'][0]['embed'] = bms_api_planned_embed($payload, $plan['items'][0]['file'], 'imported');
            try {
                bms_api_check_remote_post_body('Walk', array_column($plan['items'], 'embed'), $plan['display'], $plan['position']);
                $results[$key] = 'accepted';
            } catch (BMS_Api_Exception $e) {
                $results[$key] = $e->statusCode . ' ' . $e->apiCode;
            } finally {
                @unlink($file);
            }
        }
        bts_out($results);
        PHP, ['image' => $image, 'stored' => basename($paths['holiday'])]);
    bts_check(($import['named'] ?? '') === '422 media_name_not_allowed', "The API refuses a post whose image in an import's caption names a library file by its upload name (" . bts_show($import['named'] ?? null) . ')');
    bts_check(($import['raw'] ?? '') === '422 media_name_not_allowed', "The API refuses a post whose raw <img> in an import's caption names a library file by its upload name (" . bts_show($import['raw'] ?? null) . ')');
    bts_check(($import['stored'] ?? '') === 'accepted', "The API accepts a post whose image in an import's caption names a library file by its stored name (" . bts_show($import['stored'] ?? null) . ')');

    $accepted = $send('/api/v1/stream/posts.php', ['content' => 'Walk', 'media_upload' => $upload('![H](' . basename($paths['holiday']) . ')'), 'status' => 'published', 'confirm_publish' => true]);
    $url = (string)($accepted['json']['post']['public_url'] ?? '');
    bts_expect(in_array($accepted['status'], [200, 201], true) && $url !== '', "The API publishes a post whose upload's caption names a library file by its stored name (" . bts_show(substr($accepted['body'], 0, 200)) . ')');
    $jar = [];
    $page = bts_request($site, (string)parse_url($url, PHP_URL_PATH), $jar);
    bts_check($page['status'] === 200 && in_array('/' . $paths['holiday'], $sources($page['body']), true), "The published post shows the file its upload's caption names by its stored name (" . bts_show($sources($page['body'])) . ')');
    bts_check(!in_array('/' . $paths['notes'], $sources($page['body']), true), 'The published post shows no file named by its upload name');
});

bts_finish('Media library names test');
