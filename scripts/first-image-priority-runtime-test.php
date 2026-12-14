<?php
/**
 * The first image of the Stream, and of a single post, loads first (Work
 * 66C).
 *
 * The first image of a list of Stream cards, and of a single post, loads at
 * once with high priority (loading="eager" fetchpriority="high"); every
 * other image loads lazily. That was done by rewriting the finished HTML of
 * the first <img> tag with patterns that ignored quotes, so an image whose
 * alt text held "loading=x" lost the quote that closed it, and its title's
 * words became attributes of their own. The priority now goes to the image
 * generators, which write it as they make the image. In a disposable
 * install:
 *
 * - the Stream's first image, whose alt text and title hold attribute-like
 *   words, keeps exactly its attributes, loads at once, and is the only one
 *   with high priority;
 * - a single post's first image does the same, in its text, as its media
 *   attachment, and as the first photo of its gallery, whose other photos
 *   load lazily.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start(['config' => ['site_name' => 'Image Priority Fixture', 'site_tagline' => 'Images']]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');

// Four small photos in the media library's folder.
$folder = bts_site($site)['root'] . '/media/2026/01';
bts_expect(is_dir($folder) || mkdir($folder, 0755, true), 'The media folder exists');
foreach (['one', 'two', 'three', 'four'] as $index => $name) {
    $image = imagecreatetruecolor(40, 30);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40 * $index, 90, 160));
    imagepng($image, $folder . '/' . $name . '.png');
}

bts_run($site, <<<'PHP'
$owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
// Newest first: the Stream shows the tricky photo's post first.
bms_upsert_database_content(['slug' => 'tricky-photo', 'title' => 'Tricky photo', 'description' => '', 'body' => "A photo.\n\n![a loading=x](/media/2026/01/one.png \"t autofocus tabindex=1 data-z=1 q\")\n\nAnd a second.\n\n![second](/media/2026/01/two.png)", 'date' => '2026-03-04', 'stream_created_at' => '2026-03-04 09:00:00'], 'published', 'tricky-photo.md', $owner);
bms_upsert_database_content(['slug' => 'later-photo', 'title' => 'Later photo', 'description' => '', 'body' => "Another photo.\n\n![later](/media/2026/01/three.png)", 'date' => '2026-03-03', 'stream_created_at' => '2026-03-03 09:00:00'], 'published', 'later-photo.md', $owner);
bms_upsert_database_content(['slug' => 'attached-photo', 'title' => 'Attached photo', 'description' => '', 'body' => 'A post with its photo attached.', 'featured_media' => 'media/2026/01/four.png', 'date' => '2026-03-02', 'stream_created_at' => '2026-03-02 09:00:00'], 'published', 'attached-photo.md', $owner);
bms_upsert_database_content(['slug' => 'photo-gallery', 'title' => 'Photo gallery', 'description' => '', 'body' => 'Three photos.', 'featured_media' => 'media/2026/01/two.png', 'media_gallery' => ['media/2026/01/two.png', 'media/2026/01/three.png', 'media/2026/01/four.png'], 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00'], 'published', 'photo-gallery.md', $owner);
// Each post is published at a fixed time, so the order does not depend on
// the clock's second when each was saved. The places are computed again
// from these values, as the direct UPDATE does not refresh them.
foreach (['tricky-photo' => '2026-03-04 09:00:00', 'later-photo' => '2026-03-03 09:00:00', 'attached-photo' => '2026-03-02 09:00:00', 'photo-gallery' => '2026-03-01 09:00:00'] as $slug => $time) {
    $pdo->prepare('UPDATE `' . $prefix . 'posts` SET created_at = ?, published_at = ? WHERE slug = ?')->execute([$time, $time, $slug]);
}
bms_stream_sort_keys_refresh_all();
bts_out(['owner' => $owner]);
PHP);

/**
 * The <img> elements of $html inside the element with class $class, each as
 * its attributes in order.
 */
$images = static function (string $html, string $class): array {
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $found = [];
    foreach ($xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")]//img') ?: [] as $image) {
        $attributes = [];
        foreach ($image->attributes as $attribute) {
            $attributes[$attribute->name] = $attribute->value;
        }
        $found[] = $attributes;
    }
    return $found;
};
$priority = static fn(array $image): bool => ($image['loading'] ?? '') === 'eager' && ($image['fetchpriority'] ?? '') === 'high';
$lazy = static fn(array $image): bool => ($image['loading'] ?? '') === 'lazy' && !isset($image['fetchpriority']);
$expectedNames = ['src', 'alt', 'loading', 'decoding', 'width', 'height', 'fetchpriority', 'title'];

bts_section('The Stream\'s first image loads first, with its attributes as written', static function () use ($site, $images, $priority, $lazy, $expectedNames): void {
    $cookies = [];
    $response = bts_request($site, '/stream/', $cookies);
    $found = $images((string)$response['body'], 'stream-card');
    bts_expect($response['status'] === 200 && count($found) >= 4, 'The Stream shows the posts\' images (HTTP ' . $response['status'] . ', ' . count($found) . ' images)');
    $first = $found[0];
    $names = array_keys($first);
    sort($names);
    $expected = $expectedNames;
    sort($expected);
    bts_check($names === $expected, 'The first image has exactly its own attributes (' . implode(' ', array_keys($first)) . ')');
    bts_check(($first['alt'] ?? '') === 'a loading=x' && ($first['title'] ?? '') === 't autofocus tabindex=1 data-z=1 q', 'Its alt text and title are as written (' . json_encode(['alt' => $first['alt'] ?? null, 'title' => $first['title'] ?? null]) . ')');
    bts_check($priority($first) && ($first['decoding'] ?? '') === 'async', 'It loads at once, with high priority (' . json_encode(['loading' => $first['loading'] ?? null, 'fetchpriority' => $first['fetchpriority'] ?? null]) . ')');
    $others = array_slice($found, 1);
    bts_check($others !== [] && count(array_filter($others, $lazy)) === count($others), 'Every other image loads lazily, without high priority (' . count(array_filter($others, $lazy)) . ' of ' . count($others) . ')');
});

bts_section('A single post\'s first image loads first', static function () use ($site, $images, $priority, $lazy): void {
    foreach ([
        '/stream/tricky-photo/' => 'A post with photos in its text',
        '/stream/attached-photo/' => 'A post with an attached photo',
        '/stream/photo-gallery/' => 'A post with a gallery',
    ] as $path => $label) {
        $cookies = [];
        $response = bts_request($site, $path, $cookies);
        $found = $images((string)$response['body'], 'stream-card');
        bts_check($response['status'] === 200 && $found !== [] && $priority($found[0]), $label . ': its first image loads at once, with high priority (HTTP ' . $response['status'] . ', ' . json_encode($found[0] ?? []) . ')');
        $others = array_slice($found, 1);
        bts_check(count(array_filter($others, $lazy)) === count($others), $label . ': its other images load lazily (' . count($others) . ')');
    }
});

bts_finish('First image priority test');
