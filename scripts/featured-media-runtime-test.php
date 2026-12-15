<?php
/**
 * A post's featured audio and video on other sites show as links (Work
 * 66F).
 *
 * Pages play audio and video only from the site itself: the Content
 * Security Policy has no media-src, so its default-src 'self' applies. A
 * post whose featured media was an audio or video file on another site,
 * as imports keep it, showed an <audio> or <video> player that could not
 * play. It is now the link to the file that a post's other files get, the
 * file's name as its text. Audio and video the site holds keep their
 * player, by the rule posts' Markdown media links follow
 * (bms_markdown_media_on_site()): a relative address, or a full address on
 * the site's own host and port. In a disposable install, on the Stream and
 * on each post's own page:
 *
 * - a video and an audio file on another site are links, with their
 *   addresses and names escaped, and no player;
 * - a video the site holds, named by its path, an audio file the site
 *   holds, named by a full address on the site's host and port, and a video
 *   at a full address on the site's host and port outside the media library
 *   keep their players;
 * - a PDF on another site is the same link as before;
 * - the Content Security Policy is unchanged.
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

$site = bts_site_start(['config' => ['site_name' => 'Featured Media Fixture', 'site_tagline' => 'Media']]);
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$origin = bts_site($site)['origin'];

// A video and an audio file the site holds.
$folder = bts_site($site)['root'] . '/media/2026/01';
bts_expect(is_dir($folder) || mkdir($folder, 0755, true), 'The media folder exists');
file_put_contents($folder . '/talk.mp4', "A video the site holds.\n");
file_put_contents($folder . '/talk.mp3', "An audio file the site holds.\n");

$posts = [
    'remote-video' => 'https://media.remote.example/clips/harbor%20walk.mp4',
    'remote-audio' => 'https://media.remote.example/show.mp3?episode=2&t=1',
    'site-video' => 'media/2026/01/talk.mp4',
    'site-audio' => $origin . '/media/2026/01/talk.mp3',
    'site-video-elsewhere' => $origin . '/recordings/tour.webm',
    'remote-document' => 'https://media.remote.example/notes.pdf',
];
bts_run($site, <<<'PHP'
$owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
$day = 20;
foreach ($arguments['posts'] as $slug => $media) {
    $time = '2026-03-' . $day . ' 09:00:00';
    bms_upsert_database_content(['slug' => $slug, 'title' => ucfirst(str_replace('-', ' ', $slug)), 'description' => '', 'body' => 'A post with its media attached.', 'featured_media' => $media, 'date' => substr($time, 0, 10), 'stream_created_at' => $time], 'published', $slug . '.md', $owner);
    // A fixed publishing time, so the order does not depend on the clock.
    $pdo->prepare('UPDATE `' . $prefix . 'posts` SET created_at = ?, published_at = ? WHERE slug = ?')->execute([$time, $time, $slug]);
    $day--;
}
bms_stream_sort_keys_refresh_all();
bts_out(['owner' => $owner]);
PHP, ['posts' => $posts]);

/**
 * What the media block of the card for $slug in $html shows: kind (link,
 * audio, video, none or other), the address, the link's text, and the
 * block's markup for the report.
 *
 * @return array{kind:string,url:string,name:string,html:string}
 */
function fm_card_media(string $html, string $slug): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    foreach ($xpath->query('//article[@data-stream-card]') ?: [] as $card) {
        if (!$card instanceof DOMElement || !str_ends_with(rtrim($card->getAttribute('data-stream-url'), '/'), '/' . $slug)) {
            continue;
        }
        $blocks = $xpath->query('.//*[contains(concat(" ", normalize-space(@class), " "), " stream-card-media ")]', $card);
        $block = $blocks !== false ? $blocks->item(0) : null;
        if (!$block instanceof DOMElement) {
            return ['kind' => 'none', 'url' => '', 'name' => '', 'html' => ''];
        }
        $markup = (string)$document->saveHTML($block);
        $players = $xpath->query('.//audio | .//video | .//source', $block);
        $links = $xpath->query('.//a[contains(concat(" ", normalize-space(@class), " "), " stream-doc-chip ")]', $block);
        if ($players !== false && $players->length === 1 && $links !== false && $links->length === 0) {
            $player = $players->item(0);
            return ['kind' => $player instanceof DOMElement ? $player->nodeName : 'other', 'url' => $player instanceof DOMElement ? $player->getAttribute('src') : '', 'name' => '', 'html' => $markup];
        }
        if ($players !== false && $players->length === 0 && $links !== false && $links->length === 1) {
            $link = $links->item(0);
            $spans = $link instanceof DOMElement ? $link->getElementsByTagName('span') : null;
            $name = $spans !== null && $spans->length === 2 ? trim((string)$spans->item(1)?->textContent) : '';
            return ['kind' => 'link', 'url' => $link instanceof DOMElement ? $link->getAttribute('href') : '', 'name' => $name, 'html' => $markup];
        }
        return ['kind' => 'other', 'url' => '', 'name' => '', 'html' => $markup];
    }
    return ['kind' => 'none', 'url' => '', 'name' => '', 'html' => ''];
}

$expected = [
    'remote-video' => ['link', 'https://media.remote.example/clips/harbor%20walk.mp4', 'harbor walk.mp4'],
    'remote-audio' => ['link', 'https://media.remote.example/show.mp3?episode=2&t=1', 'show.mp3'],
    'site-video' => ['video', '/media/2026/01/talk.mp4', ''],
    'site-audio' => ['audio', '/media/2026/01/talk.mp3', ''],
    'site-video-elsewhere' => ['video', $origin . '/recordings/tour.webm', ''],
    'remote-document' => ['link', 'https://media.remote.example/notes.pdf', 'notes.pdf'],
];
$labels = [
    'remote-video' => 'A video on another site',
    'remote-audio' => 'An audio file on another site, with a query',
    'site-video' => 'A video the site holds, named by its path',
    'site-audio' => 'An audio file the site holds, named by a full address on the site\'s host and port',
    'site-video-elsewhere' => 'A video at a full address on the site\'s host and port, outside the media library',
    'remote-document' => 'A PDF on another site',
];

/** Check what one card's media block shows against $expected. */
function fm_check_media(array $shows, array $expected, string $label): void
{
    [$kind, $url, $name] = $expected;
    if ($kind === 'link') {
        bts_check($shows['kind'] === 'link' && $shows['url'] === $url && $shows['name'] === $name,
            $label . ': a link to the file, named ' . $name . ', with no player (' . trim($shows['html']) . ')');
        return;
    }
    bts_check($shows['kind'] === $kind && $shows['url'] === $url,
        $label . ': its ' . $kind . ' player, as before (' . trim($shows['html']) . ')');
}

bts_section('The Stream', static function () use ($site, $expected, $labels): void {
    $cookies = [];
    $stream = bts_request($site, '/stream/', $cookies);
    bts_expect($stream['status'] === 200, 'The Stream answers (HTTP ' . $stream['status'] . ')');
    foreach ($expected as $slug => $shows) {
        fm_check_media(fm_card_media((string)$stream['body'], $slug), $shows, $labels[$slug]);
    }
});

bts_section('Each post\'s own page', static function () use ($site, $expected, $labels): void {
    foreach ($expected as $slug => $shows) {
        $cookies = [];
        $page = bts_request($site, '/stream/' . $slug . '/', $cookies);
        bts_check($page['status'] === 200, $labels[$slug] . ': its page answers (HTTP ' . $page['status'] . ')');
        fm_check_media(fm_card_media((string)$page['body'], $slug), $shows, $labels[$slug] . ', on its page');
    }
});

bts_section('The Content Security Policy', static function () use ($site): void {
    $cookies = [];
    $page = bts_request($site, '/stream/remote-video/', $cookies);
    bts_check_same(bts_header($page, 'content-security-policy'), "default-src 'self'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'; object-src 'none'; img-src 'self' data: blob: https: http:; style-src 'self'; script-src 'self'", 'The page\'s Content Security Policy');
});

bts_site_stop($site);
bts_finish('Featured media test');
