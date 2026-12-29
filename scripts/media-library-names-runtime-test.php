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
 * - The names in one text are looked up together: a post of the owner's or
 *   of the Remote API's with hundreds of pictures the library does not have
 *   asks the database a few times, and so does the API's check of one. The
 *   pictures it does have show, wherever they stand (Work 90A).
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
 * - Files a Remote API token stored (Work 68): the owner uploads
 *   IMG_0001.png in Admin and publishes a post that names it by that upload
 *   name; a token with only media:upload then sends a file named
 *   IMG_0001.png. The owner's post still shows the owner's file on its page,
 *   on the Stream, in both feeds, in the copy sent to ActivityPub, in the
 *   read API's html and in the editor's panes. A token's file records the
 *   token, through the media endpoint, a post's own upload and an import,
 *   and the owner's posts find it by its stored name and its /media/
 *   address, never by the name it was uploaded with. The API still refuses
 *   content naming any file by its upload name. Before migration 0043 adds
 *   the column that records the token, an upload name finds every file.
 *
 * - A Profile with many pictures: its page looks each name up in the library
 *   once, and 50 names in all. A name past them shows as it is written, and
 *   a file named by its /media/ address shows wherever it stands (Work 85B).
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

bts_section('A Profile with many pictures', static function () use ($site, $profile, $paths, $sources): void {
    $picture = static fn(string $name): string => '![](' . $name . ')';
    $names = static fn(int $from, int $to): string => implode("\n", array_map(static fn(int $n): string => $picture('none-' . $n . '.png'), range($from, $to)));
    // The questions to the database that making the page takes.
    $reads = static fn(string $username): int => (int)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $_SERVER['REQUEST_URI'] = '/profile/' . $arguments[0];
        $user = bms_find_public_user_by_username($arguments[0]);
        bms_profile_page_html($user);
        $count = static fn(): int => (int)bms_db()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        $before = $count();
        bms_profile_page_html($user);
        bts_out($count() - $before);
        PHP, [$username]);
    $profile('commenter', 'No picture.');
    $without = $reads('commenter');
    $stored = basename($paths['holiday']);
    foreach (['one name written 500 times' => [str_repeat($picture('x.png'), 500), 1], '300 names' => [$names(1, 300), 50]] as $what => [$about, $most]) {
        $page = $profile('commenter', $about);
        $taken = $reads('commenter') - $without;
        bts_check($page['status'] === 200 && $taken <= $most && $taken > 0, 'About with ' . $what . ': making the page asks the library ' . $taken . ' times, at most ' . $most);
        bts_check(count($sources($page['body'])) >= 300, 'and shows every picture as one (' . count($sources($page['body'])) . ')');
    }
    // Before and after the fiftieth name.
    $shown = $sources($profile('commenter', $picture($stored) . "\n" . $names(1, 60) . "\n" . $picture($stored) . "\n" . $picture(basename($paths['notes'])) . "\n" . $picture('/' . $paths['cliff']))['body']);
    bts_check_same(array_slice($shown, -3), ['/' . $paths['holiday'], basename($paths['notes']), '/' . $paths['cliff']], 'After 60 other names, one looked up before, one not looked up, and a /media/ address: what the last three show');
});

bts_section('A post with many pictures', static function () use ($site, $paths, $sources): void {
    // The names of a text are looked up together, whatever it holds: the
    // questions to the database that showing it, and checking it for the
    // Remote API, take.
    $names = implode('', array_map(static fn(int $n): string => '![](none-' . $n . '.png)', range(1, 240)));
    $stored = basename($paths['holiday']);
    $spelled = implode('', array_map(static fn(int $n): string => '![](' . strrev(sprintf('%08b', $n)) . '-none.png)![](FIELD-' . ($n % 2 ? 'notes' : 'Notes') . '.png)', range(1, 40)));
    $run = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $count = static fn(): int => (int)bms_db()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        $asked = static function (callable $work) use ($count): array {
            $before = $count();
            $result = $work();
            return [$count() - $before, $result];
        };
        // What every request asks once.
        bms_markdown_to_html('![](warm-up.png)');
        $check = static function (string $body): string {
            try {
                bms_api_check_media_names($body);
                return 'taken';
            } catch (BMS_Api_Exception $e) {
                return $e->apiCode;
            }
        };
        $out = [];
        foreach ($arguments['texts'] as $label => $text) {
            $out[$label] = [
                'owner' => $asked(static fn(): string => bms_markdown_to_html($text)),
                'api' => $asked(static fn(): string => (string)bms_content_with_media_names(['remote_api' => '1'], static fn(): string => bms_markdown_to_html($text))),
                'check' => $asked(static fn(): string => $check($text)),
            ];
        }
        $first = bms_with_first_image_priority(static fn(): string => bms_markdown_to_html($arguments['texts']['with one stored']));
        bts_out(['texts' => $out, 'eager' => substr_count($first, 'loading="eager"'), 'eager first' => strpos($first, 'loading="eager"') < strpos($first, 'loading="lazy"')]);
        PHP, ['texts' => ['none' => $names, 'with one stored' => '![](' . $stored . ')' . $names, 'with upload names' => $names . $spelled]]);
    $texts = (array)($run['texts'] ?? []);
    // A name many files were uploaded with, as image.jpg, in a post with 240
    // others: the newest of those files that exists shows.
    $shared = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $insert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, created_at, updated_at, api_token_id) VALUES (?, 'Image.JPG', ?, 'image/jpeg', NOW(), NOW(), ?)");
        $pdo->beginTransaction();
        for ($n = 1; $n <= 700; $n++) {
            $name = 'bms-shared-' . $n . '.jpg';
            // The newest are a token's, which the owner's posts don't find by this name.
            $insert->execute([$name, 'media/2026/02/' . $name, $n > 690 ? 7 : null]);
        }
        $pdo->commit();
        @mkdir(__DIR__ . '/media/2026/02', 0755, true);
        foreach ([600, 660, 695] as $n) {
            copy(__DIR__ . '/' . $arguments['photo'], __DIR__ . '/media/2026/02/bms-shared-' . $n . '.jpg');
        }
        bms_markdown_to_html('![](warm-up.png)');
        $count = static fn(): int => (int)bms_db()->query("SHOW SESSION STATUS LIKE 'Questions'")->fetch(PDO::FETCH_NUM)[1];
        $out = [];
        foreach (['library', 'stored', 'every'] as $rule) {
            $before = $count();
            $html = bms_media_with_name_rule($rule, static fn(): string => bms_markdown_to_html($arguments['text']));
            $out[$rule] = [$count() - $before, $html];
        }
        $before = $count();
        try {
            bms_api_check_media_names($arguments['text']);
            $answer = 'taken';
        } catch (BMS_Api_Exception $e) {
            $answer = $e->apiCode;
        }
        $out['check'] = [$count() - $before, $answer];
        $pdo->exec("DELETE FROM `{$prefix}media` WHERE filename LIKE 'bms-shared-%'");
        bts_out($out);
        PHP, ['text' => $names . '![](image.jpg)![](https://cdn.example.org/IMAGE.jpg)', 'photo' => $paths['holiday']]);
    foreach (['library' => '/media/2026/02/bms-shared-660.jpg', 'every' => '/media/2026/02/bms-shared-695.jpg', 'stored' => 'image.jpg'] as $rule => $shows) {
        [$asked, $html] = $shared[$rule] ?? [0, ''];
        bts_check($asked <= 12 && ($sources((string)$html)[240] ?? '') === $shows, 'By the rule "' . $rule . '", a name 700 files were uploaded with, after 240 others, shows ' . $shows . ' (' . bts_show($sources((string)$html)[240] ?? null) . '), and the post asks ' . $asked . ' times');
    }
    bts_check(($shared['check'][0] ?? 99) <= 16 && ($shared['check'][1] ?? '') === 'media_name_not_allowed', 'The Remote API\'s check of it asks ' . ($shared['check'][0] ?? '') . ' times, and refuses the name (' . ($shared['check'][1] ?? '') . ')');
    foreach (['none' => [240, 6], 'with one stored' => [241, 12], 'with upload names' => [320, 50]] as $label => [$pictures, $most]) {
        foreach (['owner' => 'the owner\'s', 'api' => 'the Remote API\'s'] as $whose => $what) {
            [$asked, $html] = $texts[$label][$whose] ?? [0, ''];
            bts_check($asked <= $most, 'A post of ' . $what . ' with ' . $pictures . ' pictures by name, ' . $label . ', asks the database ' . $asked . ' times, at most ' . $most);
            bts_check(count($sources((string)$html)) === $pictures, 'and shows every picture as one (' . count($sources((string)$html)) . ')');
        }
        [$asked, $answer] = $texts[$label]['check'] ?? [0, ''];
        bts_check($asked <= $most, 'The Remote API\'s check of it asks ' . $asked . ' times, at most ' . $most);
        bts_check_same($answer, $label === 'with upload names' ? 'media_name_not_allowed' : 'taken', 'and its answer');
    }
    foreach (['owner', 'api'] as $whose) {
        bts_check_same($sources((string)($texts['with one stored'][$whose][1] ?? ''))[0] ?? '', '/' . $paths['holiday'], 'The one picture the library has, among 240 it does not, in the post of the ' . $whose);
    }
    bts_check_same($sources((string)($texts['with upload names']['owner'][1] ?? ''))[319] ?? '', '/' . $paths['notes'], 'A picture by its upload name, after 319 others, in the owner\'s post');
    bts_check_same($sources((string)($texts['with upload names']['api'][1] ?? ''))[319] ?? '', 'FIELD-Notes.png', 'and in the Remote API\'s');
    bts_check(($run['eager'] ?? 0) === 1 && ($run['eager first'] ?? false) === true, 'The first picture, and only it, loads at once with high priority');
});

bts_section('Names the database counts equal', static function () use ($site): void {
    // A Mac writes an accent in a file's name as a character of its own. A
    // name with a wide space at its end counts as the name without it, so the
    // newest of the two, which is gone from the disk, doesn't hide the other.
    // Alone and beside other names, each name of a text finds the file that
    // it finds when it is looked up by itself.
    $uploads = ["Mo\u{308}we.png", "Cafe\u{301} am See.png", "nin\u{303}o.png", "emoji\u{200d}joined.png", 'Straße.png', 'Übung_1%.png', '100!.png', "か\u{3099}っこう.png"];
    $written = ['Möwe.png', 'Café am See.png', 'NIÑO.png', 'emojijoined.png', 'strasse.png', 'ubung_1%.png', '100!.png', 'がっこう.png'];
    $found = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        $insert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, created_at, updated_at) VALUES (?, ?, ?, 'image/png', NOW(), NOW())");
        foreach ($arguments['uploads'] as $n => $name) {
            $path = 'media/2026/01/bms-equal-' . $n . '.png';
            @mkdir(__DIR__ . '/media/2026/01', 0755, true);
            file_put_contents(__DIR__ . '/' . $path, 'data');
            $insert->execute([basename($path), $name, $path]);
        }
        foreach (["Mo\u{308}we.png\u{3000}", "100!.png\u{a0}", "Straße.png\u{3000}"] as $n => $name) {
            $insert->execute(['bms-equal-wide-' . $n . '.png', $name, 'media/2026/01/bms-equal-wide-' . $n . '.png']);
        }
        $written = $arguments['written'];
        $together = array_map('bms_media_first_path', bms_media_paths_by_name($written, 'library') ?? []);
        $out = ['together' => array_values($together), 'alone' => [], 'pairs' => []];
        foreach ($written as $n => $name) {
            $out['alone'][] = bms_media_look_up_filename($name, 'library');
            $out['pairs'][] = bms_media_first_path(bms_media_paths_by_name([$name, 'another-' . $n . '.png'], 'library')[0] ?? []);
        }
        $pdo->exec("DELETE FROM `{$prefix}media` WHERE filename LIKE 'bms-equal-%'");
        bts_out($out);
        PHP, ['uploads' => $uploads, 'written' => $written]);
    $expected = array_map(static fn(int $n): string => 'media/2026/01/bms-equal-' . $n . '.png', array_keys($uploads));
    foreach (['alone' => 'each looked up by itself', 'pairs' => 'each beside one other', 'together' => 'all together'] as $how => $label) {
        bts_check_same($found[$how] ?? null, $expected, 'The files that ' . implode(', ', $written) . ' find, ' . $label . ',');
    }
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

bts_section('Posts the Remote API created', static function () use ($site, $prefix, $sources): void {
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        bts_out((string)(bms_api_create_token('Camera', ['status:read', 'stream:read', 'stream:draft', 'stream:publish'], null, $owner)['plain_token'] ?? ''));
        PHP);
    bts_expect(strlen($token) > 30, 'A token that can publish and read posts exists');
    $api = static function (string $path, ?array $payload = null) use ($site, $token): array {
        $jar = [];
        $options = ['headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json']];
        if ($payload !== null) {
            $options['method'] = 'POST';
            $options['body'] = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
            $options['headers'][] = 'Content-Type: application/json';
        }
        $response = bts_request($site, $path, $jar, null, $options);
        $json = json_decode($response['body'], true);
        return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
    };
    $row = static fn(int $id): array => bts_row($site, 'posts', 'id = ?', [$id]);
    $marked = static function (array $row): bool {
        $frontMatter = json_decode((string)($row['content_front_matter'] ?? ''), true);
        return is_array($frontMatter) && ($frontMatter['remote_api'] ?? null) === '1';
    };

    // Names a camera gives its files, which no library file has yet: the
    // post is published, and its images show as written.
    $written = ['https://cdn.example.org/photos/IMG_0001.jpg', 'IMG_0002.jpg'];
    $content = "Camera roll\n\n![x](" . $written[0] . ")\n\n![y](" . $written[1] . ')';
    $created = $api('/api/v1/stream/posts.php', ['content' => $content, 'status' => 'published', 'confirm_publish' => true]);
    $postId = (int)($created['json']['post']['post_id'] ?? 0);
    $url = (string)parse_url((string)($created['json']['post']['public_url'] ?? ''), PHP_URL_PATH);
    bts_expect(in_array($created['status'], [200, 201], true) && $postId > 0 && $url !== '', 'The API publishes a post whose images name files no library file has yet (' . bts_show(substr($created['body'], 0, 300)) . ')');
    bts_check($marked($row($postId)), 'The post the API created is marked as one, remote_api: "1" in its stored front matter');
    $jar = [];
    bts_check($sources(bts_request($site, $url, $jar)['body']) === $written, 'Its page shows the images as written');

    // The owner then uploads files with those names in Admin.
    $owner = bts_login($site, 'owner');
    $photo = (string)bts_run($site, <<<'PHP'
        $canvas = imagecreatetruecolor(16, 12);
        imagefilledrectangle($canvas, 0, 0, 15, 11, imagecolorallocate($canvas, 180, 60, 40));
        ob_start();
        imagejpeg($canvas, null, 90);
        bts_out(base64_encode((string)ob_get_clean()));
        PHP);
    $uploadToken = bts_token(bts_request($site, '/admin/media-upload.php', $owner)['body']);
    $ownerFiles = [];
    foreach (['IMG_0001.jpg', 'IMG_0002.jpg'] as $name) {
        $uploaded = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => $uploadToken], ['files' => ['media_file' => [$name, 'image/jpeg', base64_decode($photo)]]]);
        $path = (string)(bts_row($site, 'media', 'original_filename = ?', [$name], 'id DESC')['public_path'] ?? '');
        bts_expect($uploaded['status'] === 302 && $path !== '', 'The owner uploads ' . $name . ' in Admin (HTTP ' . $uploaded['status'] . ', ' . $path . ')');
        $ownerFiles[] = basename($path);
    }
    $showsOwnerFile = static fn(string $text): bool => str_contains($text, $ownerFiles[0]) || str_contains($text, $ownerFiles[1]);

    // The token's post still shows the images as written, wherever it is shown.
    $jar = [];
    $page = bts_request($site, $url, $jar);
    bts_check($page['status'] === 200 && $sources($page['body']) === $written, 'After the owner uploads files with those names, the token\'s post page still shows the images as written (' . bts_show($sources($page['body'])) . ')');
    $jar = [];
    $home = bts_request($site, '/', $jar);
    bts_check($home['status'] === 200 && str_contains($home['body'], $written[0]) && !$showsOwnerFile($home['body']), 'The home page\'s card of the post shows them as written, and no file of the owner\'s');
    foreach (['/feed.xml', '/stream/feed.xml'] as $feedPath) {
        $jar = [];
        $feed = bts_request($site, $feedPath, $jar);
        bts_check($feed['status'] === 200 && str_contains($feed['body'], $written[0]) && !$showsOwnerFile($feed['body']), 'The feed ' . $feedPath . ' shows them as written, and no file of the owner\'s');
    }
    $federated = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        bts_out((string)(bms_activitypub_post_object(bms_find_database_content_by_id((int)$arguments['id'], ['published']), 'https://example.test')['content'] ?? ''));
        PHP, ['id' => $postId]);
    bts_check(str_contains($federated, $written[0]) && !$showsOwnerFile($federated), 'The copy sent to ActivityPub followers shows them as written (' . bts_show($sources($federated)) . ')');
    $read = $api('/api/v1/stream/posts.php?id=' . $postId . '&include_html=1');
    $readHtml = (string)($read['json']['post']['content']['html'] ?? '');
    bts_check($read['status'] === 200 && $sources($readHtml) === $written, 'The read API\'s HTML shows them as written (' . bts_show($sources($readHtml)) . ')');

    // The editor's panes show the post as it is shown, so the Visual pane,
    // saved as it was shown, keeps the images as written.
    $panes = static function (string $html) use ($sources): array {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $xpath = new DOMXPath($document);
        $read = static fn(string $query): array => ($node = $xpath->query($query)->item(0)) === null ? ['missing'] : $sources($document->saveHTML($node));
        return ['visual' => $read('//*[@id="visual-editor"]'), 'preview' => $read('//*[@data-editor-preview]')];
    };
    $editor = bts_request($site, '/admin/edit.php?id=' . $postId, $owner);
    bts_check($editor['status'] === 200 && $panes($editor['body']) === ['visual' => $written, 'preview' => $written], 'The editor\'s Visual and Preview panes show them as written (' . bts_show($panes($editor['body'])) . ')');
    $form = bts_form_fields($editor['body'], 'id="stream-editor-form"');
    $preview = bts_request($site, '/admin/preview-current.php', $owner, $form);
    bts_check($preview['status'] === 200 && $sources($preview['body']) === $written, 'Preview in New Tab shows them as written (' . bts_show($sources($preview['body'])) . ')');

    // The owner's saves keep the mark: the full editor, whose form does not
    // hold it, and Quick edit.
    $saved = bts_request($site, '/admin/edit.php?id=' . $postId, $owner, $form);
    bts_check($saved['status'] === 302 && $marked($row($postId)), 'Saving the post in the full editor keeps its mark (HTTP ' . $saved['status'] . ')');
    $jar = [];
    bts_check($sources(bts_request($site, $url, $jar)['body']) === $written, 'After that save, its page still shows the images as written');
    $quick = bts_request($site, '/admin/stream-quick-edit.php', $owner, ['csrf_token' => bts_token($editor['body']), 'post_id' => (string)$postId, 'body' => $content . "\n\nEdited."], ['headers' => ['Accept: application/json', 'X-Requested-With: XMLHttpRequest']]);
    $quickJson = json_decode($quick['body'], true);
    $quickHtml = is_array($quickJson) ? (string)($quickJson['body_html'] ?? '') : '';
    bts_check($quick['status'] === 200 && $sources($quickHtml) === $written && $marked($row($postId)), 'Quick edit saves the post, shows its images as written, and keeps its mark (' . bts_show($sources($quickHtml)) . ')');

    // An export carries the mark, and an import keeps it.
    $imported = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/_bonumark_stream/app/portability.php';
        require_once __DIR__ . '/_bonumark_stream/app/importers/MarkdownImporter.php';
        $document = bms_portability_export_document(bms_find_database_content_by_id((int)$arguments['id'], ['published']));
        $file = tempnam(sys_get_temp_dir(), 'bms-import-');
        file_put_contents($file, preg_replace('/^slug: .*$/m', 'slug: "camera-roll-imported"', $document, 1));
        $preview = (new BMS_MarkdownImporter())->importPreview(['name' => 'camera-roll.md', 'tmp_name' => $file]);
        @unlink($file);
        $context = bms_import_commit_context('published', true, 'skip', 'remote');
        $summary = bms_import_empty_summary();
        $result = isset($preview->items[0]) ? bms_import_commit_item($preview->items[0], $context, $summary) : [];
        bts_out(['document' => $document, 'post_id' => (int)($result['post_id'] ?? 0)]);
        PHP, ['id' => $postId]);
    bts_check(str_contains((string)($imported['document'] ?? ''), "\nremote_api: \"1\"\n"), 'The post\'s export document carries remote_api: "1"');
    $importedId = (int)($imported['post_id'] ?? 0);
    bts_check($importedId > 0 && $marked($row($importedId)), 'A Markdown import of that document keeps the mark (post ' . $importedId . ')');
    $jar = [];
    $importedPage = bts_request($site, '/stream/camera-roll-imported/', $jar);
    bts_check($importedPage['status'] === 200 && $sources($importedPage['body']) === $written, 'The imported post shows the images as written (' . bts_show($sources($importedPage['body'])) . ')');

    // The owner's own posts keep finding library files by upload name.
    $ownPost = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => 'My camera', 'slug' => 'my-camera', 'status' => 'published', 'content_type' => 'stream', 'date' => '2026-12-15'], $arguments['content']));
        bms_upsert_database_content($page, 'published', 'my-camera.md', $owner);
        bts_out('/stream/my-camera/');
        PHP, ['content' => $content]);
    $jar = [];
    $own = bts_request($site, $ownPost, $jar);
    bts_check($own['status'] === 200 && array_map('basename', $sources($own['body'])) === $ownerFiles, 'The owner\'s own post with the same images shows the owner\'s files, found by their upload names (' . bts_show($sources($own['body'])) . ')');
});

bts_section('Files a Remote API token stored', static function () use ($site, $prefix, $sources): void {
    $tokens = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
        $upload = bms_api_create_token('Phone uploads', ['status:read', 'media:upload'], null, $owner);
        $post = bms_api_create_token('Phone posts', ['status:read', 'stream:draft', 'stream:publish', 'media:upload'], null, $owner);
        $read = bms_api_create_token('Reader', ['status:read', 'stream:read'], null, $owner);
        bts_out([
            'upload' => (string)($upload['plain_token'] ?? ''), 'upload_id' => (int)($upload['token']['id'] ?? $upload['id'] ?? 0),
            'post' => (string)($post['plain_token'] ?? ''), 'post_id' => (int)($post['token']['id'] ?? $post['id'] ?? 0),
            'read' => (string)($read['plain_token'] ?? ''),
        ]);
        PHP);
    bts_expect(strlen((string)($tokens['upload'] ?? '')) > 30 && strlen((string)($tokens['post'] ?? '')) > 30 && strlen((string)($tokens['read'] ?? '')) > 30, 'A token with only media:upload, a token that can also publish, and a reading token exist');
    $api = static function (string $token, string $path, ?array $payload = null) use ($site): array {
        $jar = [];
        $options = ['headers' => ['Authorization: Bearer ' . $token, 'Accept: application/json']];
        if ($payload !== null) {
            $options['method'] = 'POST';
            $options['body'] = (string)json_encode($payload, JSON_UNESCAPED_SLASHES);
            $options['headers'][] = 'Content-Type: application/json';
        }
        $response = bts_request($site, $path, $jar, null, $options);
        $json = json_decode($response['body'], true);
        return ['status' => $response['status'], 'json' => is_array($json) ? $json : [], 'body' => $response['body']];
    };
    // Real images, each its own colour: the API refuses a known one-pixel
    // placeholder.
    $image = static fn(int $red): string => (string)bts_run($site, <<<'PHP'
        $canvas = imagecreatetruecolor(14, 10);
        imagefilledrectangle($canvas, 0, 0, 13, 9, imagecolorallocate($canvas, (int)$arguments['red'], 90, 160));
        ob_start();
        imagepng($canvas);
        bts_out(base64_encode((string)ob_get_clean()));
        PHP, ['red' => $red]);

    // The owner uploads IMG_0001.png in Admin, and a published post of the
    // owner's names it by that upload name.
    $owner = bts_login($site, 'owner');
    $uploadToken = bts_token(bts_request($site, '/admin/media-upload.php', $owner)['body']);
    $uploaded = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => $uploadToken], ['files' => ['media_file' => ['IMG_0001.png', 'image/png', base64_decode($image(30))]]]);
    $ownerRow = bts_row($site, 'media', 'original_filename = ?', ['IMG_0001.png'], 'id DESC');
    $ownerPath = (string)($ownerRow['public_path'] ?? '');
    bts_expect($uploaded['status'] === 302 && $ownerPath !== '' && ($ownerRow['api_token_id'] ?? null) === null, 'The owner uploads IMG_0001.png in Admin, which records no token (HTTP ' . $uploaded['status'] . ', ' . $ownerPath . ')');
    $post = static function (string $slug, string $content) use ($site): int {
        return (int)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
            $owner = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username = 'owner'")->fetchColumn();
            $page = bms_parse_markdown_string(bms_build_markdown_document(['title' => $arguments['slug'], 'slug' => $arguments['slug'], 'status' => 'published', 'content_type' => 'stream', 'date' => '2026-12-16'], $arguments['content']));
            bms_upsert_database_content($page, 'published', $arguments['slug'] . '.md', $owner);
            bts_out((int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug = " . $pdo->quote($arguments['slug']) . " AND status = 'published'")->fetchColumn());
            PHP, ['slug' => $slug, 'content' => $content]);
    };
    $postId = $post('my-phone-photo', "My photo\n\n![Mine](IMG_0001.png)");
    bts_expect($postId > 0, 'The owner publishes a post that names IMG_0001.png by its upload name');
    $jar = [];
    bts_check($sources(bts_request($site, '/stream/my-phone-photo/', $jar)['body']) === ['/' . $ownerPath], 'Its page shows the owner\'s upload, found by its upload name');

    // A token with only media:upload sends a file under the same name.
    $sent = $api((string)$tokens['upload'], '/api/v1/media.php', ['filename' => 'IMG_0001.png', 'content_base64' => $image(200), 'alt_text' => 'From the token']);
    $tokenMediaId = (int)($sent['json']['media']['media_id'] ?? 0);
    $tokenRow = bts_row($site, 'media', 'id = ?', [$tokenMediaId]);
    $tokenPath = (string)($tokenRow['public_path'] ?? '');
    bts_expect($sent['status'] === 201 && $tokenPath !== '' && $tokenPath !== $ownerPath, 'The token stores IMG_0001.png as a new library file (HTTP ' . $sent['status'] . ', ' . $tokenPath . ')');
    bts_check((int)($tokenRow['api_token_id'] ?? 0) === (int)$tokens['upload_id'] && (string)($tokenRow['original_filename'] ?? '') === 'IMG_0001.png', 'The token\'s file records the token that stored it, and keeps the name it was sent with (' . bts_show(['api_token_id' => $tokenRow['api_token_id'] ?? null, 'original_filename' => $tokenRow['original_filename'] ?? null]) . ')');

    // The owner's post still shows the owner's upload, wherever it is shown.
    $showsToken = static fn(string $text): bool => str_contains($text, basename($tokenPath));
    $showsOwner = static fn(string $text): bool => str_contains($text, basename($ownerPath));
    $jar = [];
    $page = bts_request($site, '/stream/my-phone-photo/', $jar);
    bts_check($page['status'] === 200 && $sources($page['body']) === ['/' . $ownerPath], 'After the token\'s upload, the owner\'s post page still shows the owner\'s file (' . bts_show($sources($page['body'])) . ')');
    $jar = [];
    $home = bts_request($site, '/', $jar);
    bts_check($home['status'] === 200 && $showsOwner($home['body']) && !$showsToken($home['body']), 'The Stream shows the owner\'s file in the post\'s card, and not the token\'s');
    foreach (['/feed.xml', '/stream/feed.xml'] as $feedPath) {
        $jar = [];
        $feed = bts_request($site, $feedPath, $jar);
        bts_check($feed['status'] === 200 && $showsOwner($feed['body']) && !$showsToken($feed['body']), 'The feed ' . $feedPath . ' shows the owner\'s file, and not the token\'s');
    }
    $federated = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        bts_out((string)(bms_activitypub_post_object(bms_find_database_content_by_id((int)$arguments['id'], ['published']), 'https://example.test')['content'] ?? ''));
        PHP, ['id' => $postId]);
    bts_check($showsOwner($federated) && !$showsToken($federated), 'The copy sent to ActivityPub followers shows the owner\'s file, and not the token\'s (' . bts_show($sources($federated)) . ')');
    $read = $api((string)$tokens['read'], '/api/v1/stream/posts.php?id=' . $postId . '&include_html=1');
    $readHtml = (string)($read['json']['post']['content']['html'] ?? '');
    bts_check($read['status'] === 200 && $sources($readHtml) === ['/' . $ownerPath], 'The read API\'s html shows the owner\'s file (' . bts_show($sources($readHtml)) . ')');
    $editor = bts_request($site, '/admin/edit.php?id=' . $postId, $owner);
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $editor['body']);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $pane = static fn(string $query): array => ($node = $xpath->query($query)->item(0)) === null ? ['missing'] : $sources($document->saveHTML($node));
    $panes = ['visual' => $pane('//*[@id="visual-editor"]'), 'preview' => $pane('//*[@data-editor-preview]')];
    bts_check($editor['status'] === 200 && $panes === ['visual' => ['/' . $ownerPath], 'preview' => ['/' . $ownerPath]], 'The editor\'s Visual and Preview panes show the owner\'s file (' . bts_show($panes) . ')');

    // A token's file is still found by its stored name and its /media/
    // address, but never by the name it was uploaded with.
    $tokenOnly = $api((string)$tokens['upload'], '/api/v1/media.php', ['filename' => 'from-the-phone.png', 'content_base64' => $image(120), 'alt_text' => 'Only the token']);
    $tokenOnlyPath = (string)(bts_row($site, 'media', 'id = ?', [(int)($tokenOnly['json']['media']['media_id'] ?? 0)])['public_path'] ?? '');
    bts_expect($tokenOnly['status'] === 201 && $tokenOnlyPath !== '', 'The token stores from-the-phone.png, a name no other file has (' . $tokenOnlyPath . ')');
    $named = $post('naming-token-files', "Named\n\n![S](" . basename($tokenPath) . ")\n\n![M](/" . $tokenPath . ")\n\n![U](from-the-phone.png)\n\n![K](https://cdn.example.org/From The Phone.png)");
    $jar = [];
    $namedShown = $sources(bts_request($site, '/stream/naming-token-files/', $jar)['body']);
    bts_check($named > 0 && array_slice($namedShown, 0, 2) === ['/' . $tokenPath, '/' . $tokenPath], 'The owner\'s post finds the token\'s file by its stored name and by its /media/ address (' . bts_show($namedShown) . ')');
    bts_check(array_slice($namedShown, 2) === ['from-the-phone.png', 'https://cdn.example.org/From%20The%20Phone.png'] && !in_array('/' . $tokenOnlyPath, $namedShown, true), 'The owner\'s post does not find a token\'s file by the name it was uploaded with, as written or in another case, and shows those images at their written addresses (' . bts_show($namedShown) . ')');

    // A post's own upload, and an import, record the token too.
    $inline = $api((string)$tokens['post'], '/api/v1/stream/posts.php', ['content' => 'A walk', 'status' => 'published', 'confirm_publish' => true, 'media_upload' => ['filename' => 'IMG_0001.png', 'content_base64' => $image(240), 'alt_text' => 'Inline']]);
    $inlineRow = bts_row($site, 'media', 'original_filename = ?', ['IMG_0001.png'], 'id DESC');
    bts_check(in_array($inline['status'], [200, 201], true) && (int)($inlineRow['api_token_id'] ?? 0) === (int)$tokens['post_id'] && ($inlineRow['public_path'] ?? '') !== $tokenPath, 'A post\'s own upload records the token that stored it (HTTP ' . $inline['status'] . ', ' . bts_show($inlineRow['api_token_id'] ?? null) . ')');
    $imported = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        // An import stores its download as an upload does; the downloaded
        // file is stood in for, as a test cannot fetch from a public host.
        $token = $pdo->query("SELECT * FROM `{$prefix}api_tokens` WHERE id = " . (int)$arguments['token'])->fetch(PDO::FETCH_ASSOC);
        $file = tempnam(sys_get_temp_dir(), 'bms-import-');
        file_put_contents($file, base64_decode($arguments['image']));
        $media = bms_api_create_remote_media(['image_url' => 'https://images.example.org/IMG_0001.png', 'alt_text' => 'Imported'], (array)$token, ['name' => 'IMG_0001.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file), '_bms_api_tmp' => true]);
        @unlink($file);
        $id = (int)($media['media_id'] ?? 0);
        bts_out(['id' => $id, 'api_token_id' => $pdo->query("SELECT api_token_id FROM `{$prefix}media` WHERE id = " . $id)->fetchColumn()]);
        PHP, ['token' => (int)$tokens['upload_id'], 'image' => $image(250)]);
    bts_check((int)($imported['id'] ?? 0) > 0 && (int)($imported['api_token_id'] ?? 0) === (int)$tokens['upload_id'], 'An import records the token that stored it (' . bts_show($imported) . ')');
    $jar = [];
    bts_check($sources(bts_request($site, '/stream/my-phone-photo/', $jar)['body']) === ['/' . $ownerPath], 'After the post\'s own upload and the import, the owner\'s post still shows the owner\'s file');

    // The API still refuses content naming any library file by the name it
    // was uploaded with, a file a token stored included.
    $refused = $api((string)$tokens['post'], '/api/v1/stream/posts.php', ['content' => "Mine\n\n![x](from-the-phone.png)", 'status' => 'published', 'confirm_publish' => true]);
    bts_check($refused['status'] === 422 && (string)($refused['json']['error']['code'] ?? '') === 'media_name_not_allowed', 'The API refuses content naming a token\'s file by the name it was uploaded with, with HTTP 422 media_name_not_allowed (HTTP ' . $refused['status'] . ')');

    // Before migration 0043 adds the column, no file records a token, so
    // the owner's posts find every file by the name it was uploaded with.
    $before = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/markdown.php';
        $pdo->exec("ALTER TABLE `{$prefix}media` DROP COLUMN api_token_id");
        try {
            bts_out(['html' => bms_markdown_to_html('![U](from-the-phone.png)', false)]);
        } finally {
            $pdo->exec("ALTER TABLE `{$prefix}media` ADD `api_token_id` BIGINT UNSIGNED NULL AFTER `uploaded_by`, ADD KEY `api_token_id` (`api_token_id`)");
        }
        PHP);
    bts_check($sources((string)($before['html'] ?? '')) === ['/' . $tokenOnlyPath], 'Before migration 0043, an upload name finds the file, as no file records a token (' . bts_show($sources((string)($before['html'] ?? ''))) . ')');
});

bts_finish('Media library names test');
