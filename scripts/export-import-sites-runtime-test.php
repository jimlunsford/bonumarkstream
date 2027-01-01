<?php
/**
 * Export and import between different sites: HTTP regression test (Work 53).
 *
 * Disposable installs in different timezones and folders:
 *
 * - A, at the root, in America/Phoenix (UTC-7, no daylight saving time);
 * - B, in /blog, in Asia/Kolkata (UTC+5:30);
 * - C, at the root, in America/St_Johns (UTC-3:30, UTC-2:30 in summer).
 *
 * A's Full export is imported on B through Admin → Import over HTTP, and B's
 * Full export on C. Each import keeps every record's status, text, tags,
 * publication, schedule and pin instants, and its creation time as the same
 * instant on the new site's clock; the Stream keeps its order; the media is
 * restored and served from the new site's folder.
 *
 * An export as versions before Work 53 wrote it, with creation times on the
 * clock of the site it came from and no offset, is read as before: the clock
 * value is kept as it is. BMS_SITES_TEST_PREVIOUS_SOURCE optionally names
 * the application tree of an earlier version, such as a checkout of the
 * commit before this change; its own Full export is then imported too.
 *
 * BMS_SITES_TEST_SOURCE optionally selects the application tree to test.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_SITES_TEST_SOURCE') ?: dirname(__DIR__);
$previous = rtrim((string)getenv('BMS_SITES_TEST_PREVIOUS_SOURCE'), '/');

/**
 * The content of site A, written with the install's own functions. Times
 * are UTC except stream_created_at, which a site stores on its own clock.
 */
const SITES_SEED = <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/media.php';
    require_once __DIR__ . '/_bonumark_stream/app/pages.php';
    require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $scratch = __DIR__ . '/fixture-media';
    @mkdir($scratch, 0700, true);
    $images = [];
    foreach (['dawn.jpg' => [200, 90, 40], 'river.png' => [30, 120, 200]] as $name => $rgb) {
        $image = imagecreatetruecolor(800, 500);
        imagefilledrectangle($image, 0, 0, 800, 500, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
        imagefilledellipse($image, 400, 250, 300, 200, imagecolorallocate($image, 255 - $rgb[0], 255 - $rgb[1], 255 - $rgb[2]));
        str_ends_with($name, '.png') ? imagepng($image, $scratch . '/' . $name) : imagejpeg($image, $scratch . '/' . $name, 88);
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $images[$name] = bms_media_upload(['name' => $name, 'type' => bms_media_expected_mime_for_extension($extension), 'tmp_name' => $scratch . '/' . $name, 'error' => UPLOAD_ERR_OK, 'size' => filesize($scratch . '/' . $name)], 'Alt for ' . $name, 'Caption for ' . $name, ['uploaded_by' => $owner, 'generate_derivatives' => true]);
    }
    $dawn = $images['dawn.jpg'];
    $river = $images['river.png'];
    $page = static fn(array $fields, string $body): array => bms_parse_markdown_string(bms_build_markdown_document($fields, $body));
    $records = [
        // A draft created between two published posts: it keeps its place
        // only when its creation time is the same instant on the new site.
        ['first-light', 'published', 'stream', ['title' => 'First light', 'description' => 'Before sunrise.', 'date' => '2026-01-05', 'stream_created_at' => '2026-01-05 22:30:00', 'tags' => ['dawn', 'notes']], "The sky before sunrise.\n\n" . bms_media_markdown($dawn), '2026-01-06 06:00:00'],
        ['late-draft', 'draft', 'stream', ['title' => 'Late draft', 'description' => 'Written near midnight.', 'date' => '2026-01-05', 'stream_created_at' => '2026-01-05 23:45:00', 'tags' => ['notes']], 'Not finished yet.', ''],
        ['second-light', 'published', 'stream', ['title' => 'Second light', 'description' => 'After sunrise.', 'date' => '2026-01-06', 'stream_created_at' => '2026-01-06 00:10:00', 'featured_media' => (string)$river['public_path'], 'media_gallery' => [(string)$dawn['public_path'], (string)$river['public_path']]], 'The river after sunrise.', '2026-01-06 07:15:00'],
        ['summer-note', 'published', 'stream', ['title' => 'Summer note', 'description' => 'A warm evening.', 'date' => '2025-07-01', 'stream_created_at' => '2025-07-01 20:15:00', 'tags' => ['summer']], 'A warm evening by the water.', '2025-07-02 03:20:00'],
        ['autumn-draft', 'draft', 'stream', ['title' => 'Autumn draft', 'description' => 'Leaves.', 'date' => '2025-11-02', 'stream_created_at' => '2025-11-02 01:30:00'], 'Leaves on the path.', ''],
        ['about', 'published', 'page', ['title' => 'About', 'description' => 'About this site.', 'date' => '2025-01-10'], 'About this site.', '2025-01-10 09:00:00'],
        ['colophon', 'draft', 'page', ['title' => 'Colophon', 'description' => 'How it is made.', 'date' => '2025-02-11'], 'Made with care.', ''],
    ];
    foreach ($records as [$slug, $status, $type, $fields, $body, $publishedAt]) {
        $fields += ['slug' => $slug, 'status' => $status, 'content_type' => $type];
        $section = $type === 'page' ? 'pages/' . ($status === 'published' ? 'published' : 'drafts') : ($status === 'published' ? 'published' : 'drafts');
        bms_upsert_database_content($page($fields, $body), $section, $slug . '.md', $owner);
        if ($publishedAt !== '') {
            $pdo->prepare('UPDATE `' . $prefix . 'posts` SET published_at = ? WHERE slug = ? AND post_type = ?')->execute([$publishedAt, $slug, $type]);
        }
    }
    bms_schedule_post_page($page(['title' => 'Future plan', 'slug' => 'future-plan', 'status' => 'scheduled', 'content_type' => 'stream', 'description' => 'Not yet.', 'date' => '2026-01-07', 'stream_created_at' => '2026-01-04 18:00:00', 'scheduled_at' => '2099-01-02 19:00:00'], 'Coming later.'), 'scheduled', 'future-plan.md', $owner, '2099-01-02 19:00:00');
    $pdo->prepare('UPDATE `' . $prefix . "posts` SET is_pinned = 1, pinned_at = '2025-07-03 01:02:03' WHERE slug = 'summer-note'")->execute();
    bms_set_setting('stream_published_at_utc_cutover', '2020-01-01 00:00:00');
    // Every write refreshes a post's stored place; the direct UPDATEs above
    // did not, so the places are computed again from the stored values.
    bms_stream_sort_keys_refresh_all();
    bts_out(['dawn' => (string)$dawn['public_path'], 'river' => (string)$river['public_path']]);
    PHP;

/** Every content record of a site, with the values the comparison needs. */
const SITES_RECORDS = <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/pages.php';
    require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
    $public = [];
    foreach (['published', 'pages/published'] as $section) {
        foreach (bms_list_content_records($section) as $page) {
            $timestamp = bms_stream_public_datetime_timestamp($page);
            $public[(string)$page['content_type'] . ':' . (string)$page['slug']] = $timestamp === null ? '' : gmdate('Y-m-d\TH:i:s\Z', $timestamp);
        }
    }
    $records = [];
    foreach ($pdo->query('SELECT * FROM `' . $prefix . 'posts` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $front = json_decode((string)$row['content_front_matter'], true) ?: [];
        $tags = $pdo->prepare('SELECT t.name FROM `' . $prefix . 'post_terms` pt JOIN `' . $prefix . "terms` t ON t.id = pt.term_id WHERE pt.post_id = ? AND t.term_type = 'tag' ORDER BY t.name");
        $tags->execute([(int)$row['id']]);
        $created = trim((string)($front['stream_created_at'] ?? ''));
        $key = $row['post_type'] . ':' . $row['slug'];
        $records[$key] = [
            'status' => (string)$row['status'], 'title' => (string)$row['title'], 'description' => (string)$row['description'], 'body' => (string)$row['content_body'],
            'date' => (string)$row['date_published'], 'tags' => implode(', ', $tags->fetchAll(PDO::FETCH_COLUMN)),
            'public_time' => $public[$key] ?? '', 'scheduled_at' => (string)$row['scheduled_at'], 'is_pinned' => (int)$row['is_pinned'], 'pinned_at' => (string)$row['pinned_at'],
            'featured_media' => (string)($front['featured_media'] ?? ''), 'media_gallery' => array_values((array)($front['media_gallery'] ?? [])),
            'created' => $created,
            'created_instant' => preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $created) === 1 ? gmdate('Y-m-d\TH:i:s\Z', (new DateTimeImmutable($created, bms_site_timezone()))->getTimestamp()) : '',
        ];
    }
    $order = $pdo->query('SELECT slug FROM `' . $prefix . "posts` WHERE post_type = 'stream' ORDER BY sort_time DESC, sort_file DESC, sort_tie DESC")->fetchAll(PDO::FETCH_COLUMN);
    bts_out(['records' => $records, 'order' => $order, 'timezone' => bms_site_timezone()->getName()]);
    PHP;

/** A path of a site for bts_request(), from a Location header or a URL the site wrote. */
function sites_local_path(string $site, string $url): string
{
    $path = (string)parse_url($url, PHP_URL_PATH);
    $query = (string)parse_url($url, PHP_URL_QUERY);
    $folder = bts_site($site)['path'];
    if ($folder !== '' && str_starts_with($path, $folder . '/')) {
        $path = substr($path, strlen($folder));
    }
    return $path . ($query !== '' ? '?' . $query : '');
}

/** A Full export through Admin → Export, continued in steps when it needs more than one. */
function sites_export(string $site, array &$cookies): string
{
    $form = bts_request($site, '/admin/export.php', $cookies);
    $response = bts_request($site, '/admin/export.php', $cookies, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
    for ($steps = 1; $response['status'] === 302 && $steps < 100; $steps++) {
        $page = bts_request($site, '/admin/export.php', $cookies);
        if (!str_contains($page['body'], 'name="export_action" value="continue"')) {
            break;
        }
        $response = bts_request($site, '/admin/export.php', $cookies, bts_form_fields($page['body'], 'name="export_action" value="continue"'), ['timeout' => 300]);
    }
    if ($response['status'] !== 200 || !str_starts_with($response['body'], 'PK')) {
        throw new RuntimeException('The Full export did not download (HTTP ' . $response['status'] . ').');
    }
    return $response['body'];
}

/**
 * Import an export through Admin → Import with "Use detected status",
 * "Preserve dates" and its media, as the owner moving a site does.
 *
 * @return array{preview:string,final:string}
 */
function sites_import(string $site, array &$cookies, string $zip): array
{
    $form = bts_request($site, '/admin/import.php', $cookies);
    $preview = bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($form['body']), 'import_action' => 'preview', 'import_source' => 'upload'], ['files' => ['import_file' => ['export.zip', 'application/zip', $zip]], 'timeout' => 300]);
    $previewBody = $preview['status'] === 302 ? bts_request($site, sites_local_path($site, $preview['location']), $cookies)['body'] : $preview['body'];
    $options = ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'];
    $final = '';
    for ($steps = 0; $steps < 50; $steps++) {
        $page = bts_request($site, '/admin/import.php', $cookies, null, ['timeout' => 300]);
        if (!str_contains($page['body'], 'name="preview_token"')) {
            break;
        }
        $response = bts_request($site, '/admin/import.php', $cookies, array_merge(bts_form_fields($page['body'], 'name="preview_token"'), $options), ['timeout' => 300]);
        if ($response['status'] !== 302) {
            throw new RuntimeException('An import step answered HTTP ' . $response['status'] . '.');
        }
        $after = bts_request($site, sites_local_path($site, $response['location']), $cookies);
        preg_match_all('#<div class="(?:flash )?notice[^"]*"[^>]*>.*?</div></div>#s', $after['body'], $notices);
        $final = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags(implode(' ', $notices[0])), ENT_QUOTES, 'UTF-8')) ?? '');
        unset($options['range_start']);
    }
    return ['preview' => $previewBody, 'final' => $final];
}

/** The Markdown documents of an export, by path. @return array<string,string> */
function sites_documents(string $zip): array
{
    $file = tempnam(sys_get_temp_dir(), 'bms-sites-');
    file_put_contents($file, $zip);
    $archive = new ZipArchive();
    if ($archive->open($file, ZipArchive::CHECKCONS) !== true) {
        unlink($file);
        throw new RuntimeException('The export does not open with a consistency check.');
    }
    $documents = [];
    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = (string)$archive->getNameIndex($index);
        if (str_starts_with($name, 'markdown/') && str_ends_with($name, '.md')) {
            $documents[$name] = (string)$archive->getFromIndex($index);
        }
    }
    $archive->close();
    unlink($file);
    return $documents;
}

/** The export as versions before Work 53 wrote it: creation times on the source site's clock, without an offset. */
function sites_without_offsets(string $zip): string
{
    $file = tempnam(sys_get_temp_dir(), 'bms-sites-');
    file_put_contents($file, $zip);
    $archive = new ZipArchive();
    $archive->open($file);
    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = (string)$archive->getNameIndex($index);
        if (str_starts_with($name, 'markdown/') && str_ends_with($name, '.md')) {
            $document = (string)$archive->getFromIndex($index);
            $older = preg_replace('/^(stream_created_at: "?)(\d{4}-\d{2}-\d{2})T(\d{2}:\d{2}:\d{2})[+-]\d{2}:\d{2}("?)$/m', '$1$2 $3$4', $document) ?? $document;
            if ($older !== $document) {
                $archive->addFromString($name, $older);
            }
        }
    }
    $archive->close();
    $bytes = (string)file_get_contents($file);
    unlink($file);
    return $bytes;
}

/** A clock value of one timezone as the clock value of the same instant in another. */
function sites_clock(string $value, string $from, string $to): string
{
    return (new DateTimeImmutable($value, new DateTimeZone($from)))->setTimezone(new DateTimeZone($to))->format('Y-m-d H:i:s');
}

/**
 * Compare the records of two sites: every value is the same, the creation
 * time is the same instant, and media URLs differ only by the site folder.
 */
function sites_compare(string $label, array $before, string $fromFolder, array $after, string $toFolder): void
{
    $mismatches = [];
    $createdChecked = 0;
    foreach ($before['records'] as $key => $record) {
        $other = $after['records'][$key] ?? null;
        if (!is_array($other)) {
            $mismatches[] = $key . ' is missing';
            continue;
        }
        $expected = $record;
        // The body links its media at the folder of the site it is on.
        $expected['body'] = str_replace('(' . $fromFolder . '/media/', '(' . $toFolder . '/media/', $record['body']);
        // The creation time is the same instant on the new site's clock.
        $expected['created'] = $record['created'] === '' ? '' : sites_clock($record['created'], $before['timezone'], $after['timezone']);
        $createdChecked += $record['created'] !== '' ? 1 : 0;
        foreach ($expected as $field => $value) {
            if (($other[$field] ?? null) !== $value) {
                $mismatches[] = $key . ' ' . $field . ': expected ' . json_encode($value, JSON_UNESCAPED_SLASHES) . ', found ' . json_encode($other[$field] ?? null, JSON_UNESCAPED_SLASHES);
            }
        }
    }
    bts_check($mismatches === [] && count($after['records']) === count($before['records']), $label . ': all ' . count($before['records']) . ' records keep their status, text, tags, dates, publication, schedule and pin, media, and creation instant (' . $createdChecked . ' creation times)' . ($mismatches === [] ? '' : ' — ' . implode('; ', array_slice($mismatches, 0, 6))));
    bts_check($after['order'] === $before['order'], $label . ': the Stream keeps its order, the drafts included (' . implode(', ', $after['order']) . ')');
}

/** The media a record's body links is served by the site, with the bytes of the original file. */
function sites_media_served(string $label, string $site, array $records, string $original): void
{
    $folder = bts_site($site)['path'];
    $owner = [];
    preg_match('/!\[[^\]]*\]\(([^)\s]+)\)/', (string)($records['records']['stream:first-light']['body'] ?? ''), $match);
    $url = (string)($match[1] ?? '');
    $file = bts_request($site, sites_local_path($site, $url), $owner);
    $post = bts_request($site, '/stream/first-light/', $owner);
    $found = ['url in its folder' => str_starts_with($url, $folder . '/media/'), 'image answers' => $file['status'] === 200, 'same bytes' => $file['body'] === $original,
        'post answers' => $post['status'] === 200, 'post shows its text' => str_contains($post['body'], 'The sky before sunrise.'), 'post shows the image' => str_contains($post['body'], htmlspecialchars($url, ENT_QUOTES))];
    bts_check(!in_array(false, $found, true), $label . ': the post is served at ' . ($folder === '' ? 'the root' : $folder) . ' and its image at ' . $url . ', byte for byte'
        . (in_array(false, $found, true) ? ' (not: ' . implode(', ', array_keys(array_filter($found, static fn(bool $ok): bool => !$ok))) . '; post HTTP ' . $post['status'] . ', image HTTP ' . $file['status'] . ')' : ''));
}

$zones = ['A' => 'America/Phoenix', 'B' => 'Asia/Kolkata', 'C' => 'America/St_Johns'];
$sites = [];
$data = [];

bts_section('A (root, Phoenix) to B (/blog, Kolkata)', static function () use ($source, $zones, &$sites, &$data): void {
    $sites['A'] = bts_site_start(['source' => $source, 'timezone' => $zones['A']]);
    $sites['B'] = bts_site_start(['source' => $source, 'timezone' => $zones['B'], 'path' => '/blog']);
    $data['media'] = (array)bts_run($sites['A'], SITES_SEED);
    $data['A'] = (array)bts_run($sites['A'], SITES_RECORDS);
    bts_check(($data['A']['records']['stream:late-draft']['created'] ?? '') === '2026-01-05 23:45:00' && ($data['A']['order'][2] ?? '') === 'late-draft', 'A stores the late draft at 23:45 on its clock, between the two posts of that night');

    $owner = bts_login($sites['A']);
    $data['zip:A'] = sites_export($sites['A'], $owner);
    $documents = sites_documents($data['zip:A']);
    bts_check(preg_match('/^stream_created_at: "?2026-01-05T23:45:00-07:00"?$/m', $documents['markdown/posts/drafts/late-draft.md'] ?? '') === 1
        && preg_match('/^stream_created_at: "?2025-07-01T20:15:00-07:00"?$/m', $documents['markdown/posts/published/summer-note.md'] ?? '') === 1,
        'The export names each creation time with its UTC offset (2026-01-05T23:45:00-07:00)');

    $owner = bts_login($sites['B']);
    $import = sites_import($sites['B'], $owner, $data['zip:A']);
    bts_check(str_contains($import['final'], 'Import complete'), 'B imports A\'s export: ' . substr($import['final'], 0, 120));
    $data['B'] = (array)bts_run($sites['B'], SITES_RECORDS);
    bts_check(($data['B']['records']['stream:late-draft']['created'] ?? '') === '2026-01-06 12:15:00', 'The late draft, 23:45 in Phoenix, is 12:15 the next day on B\'s clock in Kolkata (' . ($data['B']['records']['stream:late-draft']['created'] ?? 'missing') . ')');
    sites_compare('A to B', $data['A'], '', $data['B'], '/blog');
    sites_media_served('B', $sites['B'], $data['B'], (string)file_get_contents(bts_site($sites['A'])['root'] . '/' . $data['media']['dawn']));
});

bts_section('B (/blog, Kolkata) to C (root, St. John\'s)', static function () use ($source, $zones, &$sites, &$data): void {
    if (!isset($data['B'])) {
        throw new RuntimeException('B was not imported.');
    }
    $owner = bts_login($sites['B']);
    $zip = sites_export($sites['B'], $owner);
    $documents = sites_documents($zip);
    bts_check(preg_match('/^stream_created_at: "?2026-01-06T12:15:00\+05:30"?$/m', $documents['markdown/posts/drafts/late-draft.md'] ?? '') === 1, 'B\'s export names the late draft 2026-01-06T12:15:00+05:30, the same instant');

    $sites['C'] = bts_site_start(['source' => $source, 'timezone' => $zones['C']]);
    $owner = bts_login($sites['C']);
    $import = sites_import($sites['C'], $owner, $zip);
    bts_check(str_contains($import['final'], 'Import complete'), 'C imports B\'s export: ' . substr($import['final'], 0, 120));
    $data['C'] = (array)bts_run($sites['C'], SITES_RECORDS);
    sites_compare('B to C', $data['B'], '/blog', $data['C'], '');
    sites_compare('A to C, through B', $data['A'], '', $data['C'], '');
    bts_check(($data['C']['records']['stream:summer-note']['created'] ?? '') === '2025-07-02 00:45:00' && ($data['C']['records']['stream:late-draft']['created'] ?? '') === '2026-01-06 03:15:00',
        'C\'s clock follows its daylight saving time: 20:15 in Phoenix in July is 00:45 in St. John\'s, 23:45 in January is 03:15');
    sites_media_served('C', $sites['C'], $data['C'], (string)file_get_contents(bts_site($sites['A'])['root'] . '/' . $data['media']['dawn']));
});

bts_section('An export from before Work 53, without offsets', static function () use ($source, $zones, &$sites, &$data): void {
    if (!isset($data['zip:A'])) {
        throw new RuntimeException('A was not exported.');
    }
    $older = sites_without_offsets($data['zip:A']);
    $documents = sites_documents($older);
    bts_check(preg_match('/^stream_created_at: "?2026-01-05 23:45:00"?$/m', $documents['markdown/posts/drafts/late-draft.md'] ?? '') === 1, 'The older export writes the late draft at 2026-01-05 23:45:00, without an offset');
    $sites['D'] = bts_site_start(['source' => $source, 'timezone' => $zones['B']]);
    $owner = bts_login($sites['D']);
    $import = sites_import($sites['D'], $owner, $older);
    $records = (array)bts_run($sites['D'], SITES_RECORDS);
    $kept = array_filter($data['A']['records'], static fn(array $record, string $key): bool => ($records['records'][$key]['created'] ?? null) !== $record['created'], ARRAY_FILTER_USE_BOTH);
    bts_check(str_contains($import['final'], 'Import complete') && $kept === [] && count($records['records']) === count($data['A']['records']), 'Every creation time of the older export keeps its clock value, as it did before');
    $published = array_filter($data['A']['records'], static fn(array $record, string $key): bool => ($records['records'][$key]['public_time'] ?? null) !== $record['public_time'], ARRAY_FILTER_USE_BOTH);
    bts_check($published === [], 'Its publication instants are the same as on A');
    bts_site_stop($sites['D']);
});

bts_section('A post edited once it was out, and one its schedule published', static function () use (&$sites, $source, $zones): void {
    // The full editor and the schedule keep the publish time, in UTC, where a
    // post's own time was. The page shows 20:20 in Phoenix.
    $site = $sites['A'];
    $owner = bts_login($site);
    $id = (int)(bts_row($site, 'posts', "slug = 'summer-note'")['id'] ?? 0);
    $path = '/admin/edit.php?id=' . $id;
    $saved = bts_request($site, $path, $owner, ['body_markdown' => 'A warm evening by the water, edited.'] + bts_form_fields(bts_request($site, $path, $owner)['body'], 'name="body_markdown"'));
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET scheduled_at = '2025-08-01 15:00:00' WHERE slug = 'future-plan'");
    $kept = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
        bms_run_due_scheduled_posts(5);
        $kept = [];
        foreach ($pdo->query('SELECT slug, status, published_at, content_front_matter FROM `' . $prefix . "posts` WHERE slug IN ('summer-note', 'future-plan') ORDER BY slug DESC")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $kept[$row['slug']] = [$row['status'], $row['published_at'], json_decode((string)$row['content_front_matter'], true)['stream_created_at'] ?? ''];
        }
        bts_out($kept);
        PHP);
    $out = $kept['future-plan'][1] ?? '';
    bts_expect($saved['status'] === 302 && ($kept['summer-note'] ?? null) === ['published', '2025-07-02 03:20:00', '2025-07-02 03:20:00'] && ($kept['future-plan'] ?? null) === ['published', $out, $out], 'Both hold their publish time in UTC');
    $documents = sites_documents(sites_export($site, $owner));
    $times = static function (string $slug) use ($documents): array {
        $document = $documents['markdown/posts/published/' . $slug . '.md'] ?? '';
        return array_map(static fn(string $name): string => preg_match('/^' . $name . ': "?([^"\n]*)"?$/m', $document, $match) === 1 ? $match[1] : '', ['stream_created_at', 'published_at']);
    };
    bts_check_same($times('summer-note'), ['2025-07-01T20:20:00-07:00', '2025-07-02T03:20:00Z'], 'The edited post\'s file gives the time its page shows, and its publish time');
    bts_check_same($times('future-plan')[0], (new DateTimeImmutable($out, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($zones['A']))->format('Y-m-d\TH:i:sP'), 'So does the other one\'s');
    // A post that was not edited keeps the time it was made.
    bts_check_same($times('first-light')[0], '2026-01-05T22:30:00-07:00', 'The file of a post nobody edited gives the time it was made');
    $sites['E'] = bts_site_start(['source' => $source, 'timezone' => $zones['B']]);
    $other = bts_login($sites['E']);
    sites_import($sites['E'], $other, sites_export($site, $owner));
    $records = (array)bts_run($sites['E'], SITES_RECORDS);
    bts_check(($records['records']['stream:summer-note']['created_instant'] ?? '') === '2025-07-02T03:20:00Z' && ($records['records']['stream:summer-note']['public_time'] ?? '') === '2025-07-02T03:20:00Z', 'Imported in Kolkata, the edited post\'s own time is that moment too');
    bts_site_stop($sites['E']);
});

// Work 95: a version keeps the time its post was made on the site's clock, and
// says so. It is that moment too on a site in another timezone.
bts_section('The time a version keeps', static function () use (&$sites, $source, $zones): void {
    $site = $sites['A'];
    $owner = bts_login($site);
    // Each version's own time, its clock, and that moment in UTC.
    $versions = static function (string $site): array {
        $found = [];
        foreach ((array)bts_run($site, <<<'PHP'
            $found = [];
            foreach ($pdo->query('SELECT slug, title, content_body, content_front_matter, content_hash FROM `' . $prefix . "revisions` WHERE post_type = 'stream' ORDER BY slug, created_at, id")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $values = (array)json_decode((string)$row['content_front_matter'], true);
                $clock = (string)($values['stream_created_at_clock'] ?? '');
                $made = (string)($values['stream_created_at'] ?? '');
                $found[$row['slug'] . ' ' . $clock] = [$made, (new DateTimeImmutable($made, $clock === 'utc' ? bms_utc_timezone() : bms_site_timezone()))->setTimezone(bms_utc_timezone())->format('Y-m-d H:i:s'),
                    $row['content_hash'] === hash('sha256', $row['content_body'] . "\n" . $row['content_front_matter'])];
            }
            bts_out($found);
            PHP) as $name => $times) {
            $found[$name] = $times;
        }
        return $found;
    };
    // A draft written late in the evening, changed, and the edited post once more: its version has the publish time, in UTC.
    foreach (['late-draft' => 'Changed.', 'summer-note' => 'Changed once more.'] as $slug => $words) {
        $path = '/admin/edit.php?id=' . (int)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
        bts_request($site, $path, $owner, ['body_markdown' => $words] + bts_form_fields(bts_request($site, $path, $owner)['body'], 'name="body_markdown"'));
    }
    // And one of a post that is gone.
    $revisions = '`' . bts_site($site)['prefix'] . 'revisions`';
    bts_pdo()->exec("INSERT INTO $revisions (post_id, post_type, slug, title, status, markdown_path, content_body, content_front_matter, content_source, content_hash, created_at) SELECT NULL, post_type, 'gone-draft', title, status, markdown_path, content_body, content_front_matter, content_source, content_hash, created_at FROM $revisions WHERE slug = 'late-draft' ORDER BY id LIMIT 1");
    $before = $versions($site);
    bts_expect(($before['late-draft site'] ?? null) === ['2026-01-05 23:45:00', '2026-01-06 06:45:00', true] && ($before['summer-note utc'][0] ?? '') === '2025-07-02 03:20:00', 'On A, a version of the draft has its own time, and one of the edited post its publish time in UTC (' . json_encode($before) . ')');
    $zip = sites_export($site, $owner);
    // As an earlier version wrote it, without the time and its offset.
    $file = tempnam(sys_get_temp_dir(), 'bms-sites-');
    file_put_contents($file, $zip);
    $archive = new ZipArchive();
    $archive->open($file);
    $said = [];
    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = (string)$archive->getNameIndex($index);
        $document = str_starts_with($name, 'revisions/') ? json_decode((string)$archive->getFromIndex($index), true) : null;
        if (is_array($document)) {
            $said[$document['slug'] . ' ' . (json_decode($document['front_matter'], true)['stream_created_at_clock'] ?? '')] = $document['stream_created_at'] ?? null;
            unset($document['stream_created_at']);
            $archive->addFromString($name, (string)json_encode($document));
        }
    }
    $archive->close();
    $earlier = (string)file_get_contents($file);
    unlink($file);
    bts_check_same([$said['late-draft site'] ?? null, $said['summer-note utc'] ?? null], ['2026-01-05T23:45:00-07:00', null], 'The export says that moment with its UTC offset, and nothing for one in UTC:');
    foreach (['this version' => $zip, 'an earlier one' => $earlier] as $which => $bytes) {
        $sites['F'] = bts_site_start(['source' => $source, 'timezone' => $zones['B']]);
        $other = bts_login($sites['F']);
        sites_import($sites['F'], $other, $bytes);
        $after = $versions($sites['F']);
        $expected = $which === 'this version' ? ['2026-01-06 12:15:00', '2026-01-06 06:45:00', true] : ['2026-01-05 23:45:00', '2026-01-05 18:15:00', true];
        bts_check_same([$after['late-draft site'] ?? null, $after['summer-note utc'] ?? null], [$expected, $before['summer-note utc']], 'From an export of ' . $which . ', in Kolkata the version has ' . ($which === 'this version' ? 'the same moment' : 'the same clock value, as before') . ', and the other one its publish time:');
        if ($which === 'this version') {
            $revision = (int)bts_pdo()->query('SELECT id FROM `' . bts_site($sites['F'])['prefix'] . "revisions` WHERE slug = 'late-draft' ORDER BY id DESC LIMIT 1")->fetchColumn();
            $page = bts_request($sites['F'], '/admin/revisions.php?view=' . $revision, $other);
            bts_request($sites['F'], '/admin/restore-revision.php', $other, ['restore_mode' => 'current'] + bts_form_fields($page['body'], 'value="current"'));
            $restored = json_decode((string)(bts_row($sites['F'], 'posts', 'slug = ?', ['late-draft'])['content_front_matter'] ?? ''), true)['stream_created_at'] ?? '';
            bts_check_same($restored, '2026-01-06 12:15:00', 'Restored there, the post has it too:');
        }
        // Whichever comes first, and with another time zone here meanwhile, no version comes twice.
        $count = static fn(): array => array_map(static fn(string $slug): int => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($sites['F'])['prefix'] . "revisions` WHERE slug = '" . $slug . "'")->fetchColumn(), ['gone-draft', 'late-draft']);
        $had = $count();
        sites_import($sites['F'], $other, $which === 'this version' ? $earlier : $zip);
        bts_run($sites['F'], "bms_set_setting('timezone', 'America/New_York');");
        foreach ([$zip, $earlier] as $again) {
            sites_import($sites['F'], $other, $again);
        }
        bts_check($had[0] === 1 && $count() === $had, 'Both exports imported again and again, from ' . $which . ' first: each version is there as often as before (' . bts_show($count()) . ')');
        bts_site_stop($sites['F']);
    }
});

if ($previous !== '') {
    bts_section('A Full export written by the earlier version at ' . $previous, static function () use ($previous, $source, $zones): void {
        $old = bts_site_start(['source' => $previous, 'timezone' => $zones['A']]);
        bts_run($old, SITES_SEED);
        $before = (array)bts_run($old, SITES_RECORDS);
        $owner = bts_login($old);
        $form = bts_request($old, '/admin/export.php', $owner);
        $export = bts_request($old, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'full'], ['timeout' => 300]);
        $documents = $export['status'] === 200 ? sites_documents($export['body']) : [];
        bts_check(preg_match('/^stream_created_at: "?2026-01-05 23:45:00"?$/m', $documents['markdown/posts/drafts/late-draft.md'] ?? '') === 1, 'The earlier version exports the late draft at 2026-01-05 23:45:00, without an offset');
        $target = bts_site_start(['source' => $source, 'timezone' => $zones['B']]);
        $owner = bts_login($target);
        $import = sites_import($target, $owner, $export['body']);
        $after = (array)bts_run($target, SITES_RECORDS);
        $changed = array_filter($before['records'], static fn(array $record, string $key): bool => ($after['records'][$key]['created'] ?? null) !== $record['created'], ARRAY_FILTER_USE_BOTH);
        bts_check(str_contains($import['final'], 'Import complete') && $changed === [] && count($after['records']) === count($before['records']), 'This version imports it with every creation time read as before');
        bts_site_stop($old);
        bts_site_stop($target);
    });
} else {
    bts_skip('A Full export written by an earlier version', 'BMS_SITES_TEST_PREVIOUS_SOURCE is unset.');
}

bts_finish('Export and import between sites test');
