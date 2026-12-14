<?php
/**
 * Restored images under Strict privacy: HTTP regression test (Work 66C).
 *
 * A Bonumark export marks each media file with the privacy status its site
 * gave it. With Strict privacy on, Import no longer trusts a file marked as
 * cleaned: it cleans every image again, as an upload is cleaned. On
 * disposable installs:
 *
 * - A source site whose media library holds three JPEGs that carry a GPS
 *   position, each marked as cleaned, downloads a Full export.
 * - A site in Strict privacy mode imports it. An image it restores, one
 *   already in place with the exported bytes but without a record, and one
 *   put back under a record of its own whose file was missing, all end up
 *   without the position, and the records say this site cleaned them.
 * - A site in Best effort mode imports it as before: a file marked as
 *   cleaned keeps its exported bytes.
 *
 * BMS_RESTORE_PRIVACY_TEST_SOURCE optionally selects the application tree to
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

const RIP_MARKER = 'BMS-RESTORE-LOCATION-3C7A';

/**
 * A JPEG $width × $height whose Exif block holds a GPS latitude and
 * longitude, and RIP_MARKER as its image description.
 */
function rip_jpeg(int $width, int $height, array $rgb): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int)imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int)imagecolorallocate($image, 220, 180, 120));
    ob_start();
    imagejpeg($image, null, 90);
    $jpeg = (string)ob_get_clean();

    // TIFF, little-endian: IFD0 holds the description and where the GPS IFD
    // is; the GPS IFD holds a latitude and a longitude.
    $entry = static fn(int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
    $rationals = static fn(array $parts): string => implode('', array_map(static fn(array $part): string => pack('VV', $part[0], $part[1]), $parts));
    $text = RIP_MARKER . "\0";
    $gps = 8 + 2 + 2 * 12 + 4;
    $textAt = $gps + 2 + 4 * 12 + 4;
    $latitudeAt = $textAt + strlen($text);
    $longitudeAt = $latitudeAt + 24;
    $tiff = 'II' . pack('vV', 42, 8)
        . pack('v', 2) . $entry(0x010E, 2, strlen($text), pack('V', $textAt)) . $entry(0x8825, 4, 1, pack('V', $gps)) . pack('V', 0)
        . pack('v', 4) . $entry(0x0001, 2, 2, "N\0") . $entry(0x0002, 5, 3, pack('V', $latitudeAt)) . $entry(0x0003, 2, 2, "W\0") . $entry(0x0004, 5, 3, pack('V', $longitudeAt)) . pack('V', 0)
        . $text . $rationals([[10, 1], [20, 1], [3000, 100]]) . $rationals([[20, 1], [30, 1], [4000, 100]]);
    $segment = "Exif\0\0" . $tiff;
    return "\xFF\xD8\xFF\xE1" . pack('n', strlen($segment) + 2) . $segment . substr($jpeg, 2);
}

/** Whether image bytes still carry what the fixture images were made with. */
function rip_carries_location(string $bytes): bool
{
    return str_contains($bytes, RIP_MARKER) || str_contains($bytes, "Exif\0\0");
}

/** Set a site's media privacy mode, as Admin → Settings saves it. */
function rip_set_mode(string $site, string $mode): void
{
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()')
            ->execute(['media_privacy_mode', $arguments['mode']]);
        bts_out(true);
        PHP, ['mode' => $mode]);
}

/** Import $export through Admin → Import, as the owner confirms it. */
function rip_import(string $site, string $export): array
{
    $owner = bts_login($site, 'owner');
    $form = bts_request($site, '/admin/import.php', $owner);
    $token = bts_token($form['body']);
    $preview = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => $token, 'import_action' => 'preview'], ['files' => ['import_file' => ['full-export.zip', 'application/zip', $export]], 'timeout' => 120]);
    bts_expect($preview['status'] === 200 && preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) === 1, 'The Full export opens an import preview');
    $confirm = bts_request($site, '/admin/import.php', $owner, [
        'csrf_token' => $token, 'import_action' => 'import', 'preview_token' => html_entity_decode((string)$match[1], ENT_QUOTES, 'UTF-8'),
        'target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0',
    ], ['timeout' => 180]);
    bts_expect($confirm['status'] === 302, 'The import is confirmed');
    $path = (string)parse_url($confirm['location'], PHP_URL_PATH);
    $query = (string)parse_url($confirm['location'], PHP_URL_QUERY);
    $landing = bts_request($site, $path . ($query !== '' ? '?' . $query : ''), $owner);
    return ['text' => html_entity_decode(strip_tags($landing['body']), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
}

/** The media records of a site by path, and whether each file carries the position. */
function rip_media(string $site, array $paths): array
{
    return (array)bts_run($site, <<<'PHP'
        $out = [];
        foreach ($arguments['paths'] as $path) {
            $stmt = $pdo->prepare('SELECT privacy_status, privacy_note, file_hash FROM `' . $prefix . 'media` WHERE public_path = ?');
            $stmt->execute([$path]);
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $file = __DIR__ . '/' . $path;
            $bytes = is_file($file) ? (string)file_get_contents($file) : '';
            $out[$path] = [
                'records' => count($rows),
                'status' => (string)($rows[0]['privacy_status'] ?? ''),
                'recorded_hash' => (string)($rows[0]['file_hash'] ?? ''),
                'file' => $bytes !== '',
                'hash' => $bytes !== '' ? hash('sha256', $bytes) : '',
                'location' => str_contains($bytes, $arguments['marker']) || str_contains($bytes, "Exif\0\0"),
                'jpeg' => $bytes !== '' && (@getimagesizefromstring($bytes)['mime'] ?? '') === 'image/jpeg',
            ];
        }
        bts_out($out);
        PHP, ['paths' => $paths, 'marker' => RIP_MARKER]);
}

$source = (string)getenv('BMS_RESTORE_PRIVACY_TEST_SOURCE') ?: dirname(__DIR__);
$sites = [];
foreach (['source', 'strict', 'best_effort'] as $role) {
    $sites[$role] = bts_site_start(['source' => $source, 'config' => ['site_name' => 'Restore ' . $role, 'comments_enabled' => '0']]);
}

// Three images marked as cleaned, each still carrying a GPS position.
$paths = ['restored' => 'media/2026/11/restored-a1b2c3d4.jpg', 'in_place' => 'media/2026/11/in-place-e5f6a7b8.jpg', 'under_record' => 'media/2026/11/under-record-c9d0e1f2.jpg'];
$images = [];
foreach ($paths as $kind => $path) {
    $images[$kind] = rip_jpeg(640, 480, ['restored' => [30, 60, 90], 'in_place' => [90, 30, 60], 'under_record' => [60, 90, 30]][$kind]);
}
bts_expect(array_filter($images, static fn(string $bytes): bool => !rip_carries_location($bytes) || (@getimagesizefromstring($bytes)['mime'] ?? '') !== 'image/jpeg') === [], 'The fixture images are JPEGs carrying a GPS position');
bts_run($sites['source'], <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    foreach ($arguments['paths'] as $kind => $path) {
        $bytes = base64_decode($arguments['images'][$kind]);
        @mkdir(dirname(__DIR__ . '/' . $path), 0755, true);
        file_put_contents(__DIR__ . '/' . $path, $bytes);
        $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, created_at, updated_at) VALUES (?, ?, ?, 'image/jpeg', ?, 640, 480, ?, '', ?, ?, 'cleaned', 'Metadata removed by re-encoding the image.', '2026-11-20 10:00:00', '2026-11-20 10:00:00')")
            ->execute([basename($path), 'IMG_' . $kind . '.JPG', $path, strlen($bytes), 'A photo, ' . $kind, $owner, hash('sha256', $bytes)]);
    }
    $body = 'A note with a photo.';
    $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, 'A note', 'a-note', 'published', 'stream', '', ?, '{}', 'Stream', 'stream', 'content/published/a-note.md', NULL, '2026-11-20', NULL, ?, '2026-11-20 10:00:00', '2026-11-20 10:00:00', '2026-11-20 10:00:00')")
        ->execute([$owner, $body, hash('sha256', $body)]);
    bts_out(true);
    PHP, ['paths' => $paths, 'images' => array_map('base64_encode', $images)]);

$sourceOwner = bts_login($sites['source'], 'owner');
$exportForm = bts_request($sites['source'], '/admin/export.php', $sourceOwner);
$export = bts_request($sites['source'], '/admin/export.php', $sourceOwner, ['csrf_token' => bts_token($exportForm['body']), 'export_kind' => 'full'], ['timeout' => 120]);
bts_expect($export['status'] === 200 && str_starts_with($export['body'], 'PK'), 'The source site downloads a Full export');
$exported = [];
foreach ($images as $kind => $bytes) {
    $exported[$kind] = hash('sha256', $bytes);
}

bts_section('Strict privacy', static function () use ($sites, $paths, $images, $exported, $export): void {
    $site = $sites['strict'];
    rip_set_mode($site, 'strict');
    // One file already in place with the exported bytes, without a record,
    // and a record whose file is missing.
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        @mkdir(dirname(__DIR__ . '/' . $arguments['in_place']), 0755, true);
        file_put_contents(__DIR__ . '/' . $arguments['in_place'], base64_decode($arguments['in_place_bytes']));
        $pdo->prepare('INSERT INTO `' . $prefix . "media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, created_at, updated_at) VALUES (?, 'IMG_under_record.JPG', ?, 'image/jpeg', 1000, 640, 480, 'Kept record', '', ?, ?, 'cleaned', 'Metadata removed by re-encoding the image.', '2026-11-01 10:00:00', '2026-11-01 10:00:00')")
            ->execute([basename($arguments['under_record']), $arguments['under_record'], $owner, str_repeat('0', 64)]);
        bts_out(true);
        PHP, ['in_place' => $paths['in_place'], 'in_place_bytes' => base64_encode($images['in_place']), 'under_record' => $paths['under_record']]);

    $import = rip_import($site, $export['body']);
    bts_expect(str_contains($import['text'], 'Import complete'), 'The import completes');
    $media = rip_media($site, array_values($paths));

    $restored = $media[$paths['restored']] ?? [];
    bts_check(($restored['records'] ?? 0) === 1 && ($restored['file'] ?? false) && ($restored['jpeg'] ?? false) && !($restored['location'] ?? true)
        && ($restored['hash'] ?? '') !== $exported['restored'] && ($restored['status'] ?? '') === 'cleaned' && ($restored['recorded_hash'] ?? '') === ($restored['hash'] ?? ''),
        'An image the export marks as cleaned is cleaned again: it is restored without its position, and its record holds the new file (' . bts_show($restored) . ')');

    $inPlace = $media[$paths['in_place']] ?? [];
    bts_check(($inPlace['records'] ?? 0) === 1 && ($inPlace['file'] ?? false) && ($inPlace['jpeg'] ?? false) && !($inPlace['location'] ?? true)
        && ($inPlace['hash'] ?? '') !== $exported['in_place'] && ($inPlace['status'] ?? '') === 'cleaned',
        'An image already in place with the exported bytes and no record is cleaned where it is, and gets its record (' . bts_show($inPlace) . ')');

    $underRecord = $media[$paths['under_record']] ?? [];
    bts_check(($underRecord['records'] ?? 0) === 1 && ($underRecord['file'] ?? false) && ($underRecord['jpeg'] ?? false) && !($underRecord['location'] ?? true)
        && ($underRecord['recorded_hash'] ?? '') === str_repeat('0', 64),
        'An image put back under this site\'s record, holding other bytes than the record names, goes back cleaned, and the record stays as it was (' . bts_show($underRecord) . ')');
});

bts_section('Best effort', static function () use ($sites, $paths, $exported, $export): void {
    $site = $sites['best_effort'];
    rip_set_mode($site, 'best_effort');
    $import = rip_import($site, $export['body']);
    bts_expect(str_contains($import['text'], 'Import complete'), 'The import completes');
    $restored = rip_media($site, [$paths['restored']])[$paths['restored']] ?? [];
    bts_check(($restored['records'] ?? 0) === 1 && ($restored['hash'] ?? '') === $exported['restored'] && ($restored['status'] ?? '') === 'cleaned',
        'In Best effort an image the export marks as cleaned keeps its exported bytes, as before (' . bts_show($restored) . ')');
});

bts_finish('Restored image privacy test');
