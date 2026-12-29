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
 * And the feeds show a post's photos (Work 92). On a site in a folder, whose
 * posts were sent with the composer, content:encoded of an item holds:
 *
 * - the post's text, or the line a post without words has, then its photos,
 *   one to four, in their order, each with its description;
 * - a file, a sound or a video as a link, by its description, by the name a
 *   person gave it, or by what it is, never by the name the site stores;
 * - only full addresses, also for the pictures and links in the text and for
 *   a picture's smaller sizes, and each of the site's own answers.
 *
 * Its title, link, guid, date and place in the feed are as they were, and the
 * Static Site Export's feeds hold the same.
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

/** The items of the feed $xml, by the last part of their link: the title, the guid, and content:encoded. */
function fm_feed(string $xml): array
{
    $items = [];
    foreach (simplexml_load_string($xml)->channel->item as $item) {
        $items[basename(rtrim((string)$item->link, '/'))] = ['title' => (string)$item->title, 'guid' => (string)$item->guid,
            'html' => (string)$item->children('http://purl.org/rss/1.0/modules/content/')->encoded];
    }
    return $items;
}

/** Each address in $html: of its links, pictures and players, and of a picture's smaller sizes. */
function fm_addresses(string $html): array
{
    preg_match_all('/<[^>]*?\s(?:src|href)="([^"]*)"/', $html, $plain);
    preg_match_all('/\ssrcset="([^"]*)"/', $html, $sets);
    $sizes = array_map(static fn(string $one): string => (string)strtok(trim($one), ' '), $sets[1] === [] ? [] : explode(',', implode(',', $sets[1])));
    return array_merge($plain[1], $sizes);
}

bts_section('The feeds show a post\'s photos', static function (): void {
    $site = bts_site_start(['path' => '/blog']);
    $base = bts_site($site)['base'];
    $owner = bts_login($site);
    $photo = static function (int $red): array {
        $image = imagecreatetruecolor(1000, 600);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, $red, 90, 160));
        ob_start();
        imagejpeg($image);
        return ['pier-' . $red . '.jpg', 'image/jpeg', (string)ob_get_clean()];
    };
    $send = static function (string $text, array $files) use ($site, &$owner): array {
        $form = bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"');
        $sent = [];
        foreach ($files as $number => $file) {
            $sent["stream_media[{$number}]"] = $file;
        }
        bts_request($site, '/admin/quick-post.php', $owner, array_merge($form, ['stream_body' => $text, 'stream_submit_action' => 'publish']), ['files' => $sent]);
        $post = bts_row($site, 'posts', '1 = 1', [], 'id DESC');
        return ['slug' => (string)$post['slug'], 'media' => (array)(json_decode((string)$post['content_front_matter'], true)['media_gallery'] ?? [])];
    };
    $describe = static function (string $path, string $words) use ($site): void {
        bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'media` SET alt_text = ? WHERE public_path = ?')->execute([$words, ltrim((string)preg_replace('#^/blog/#', '', $path), '/')]);
    };
    $four = $send('Four at the pier.', [$photo(10), $photo(20), $photo(30), $photo(40)]);
    $describe($four['media'][1], 'Fog & "gulls" <over> the pier');
    $alone = $send('', [$photo(50)]);
    $describe($alone['media'][0], 'The pier alone');
    $file = $send('My notes.', [['notes.txt', 'text/plain', "Notes from the pier.\n"]]);
    $described = $send('More notes.', [['more.txt', 'text/plain', "More notes.\n"]]);
    $describe($described['media'][0], 'Notes from the second day');
    $library = '/blog/' . ltrim((string)preg_replace('#^/blog/#', '', $four['media'][0]), '/');
    $inText = $send('![In the text](' . $library . ') and [About](/pages/about/), [the same](/blog/pages/about/), [elsewhere](https://example.com/x) and [the shop](/shop/?a=1), with `src="/x.png"` in code.', []);
    $folder = bts_site($site)['root'] . '/media/2026/01';
    is_dir($folder) || mkdir($folder, 0755, true);
    file_put_contents($folder . '/bms-0123456789abcdef01234567.mp4', "A video.\n");
    file_put_contents($folder . '/harbor tour.mp4', "A video.\n");
    foreach (['video' => 'bms-0123456789abcdef01234567.mp4', 'named-video' => 'harbor tour.mp4'] as $slug => $name) {
        bts_run($site, "bms_upsert_database_content(['slug' => \$arguments['slug'], 'title' => 'A tour', 'description' => '', 'body' => 'A tour of the harbor.', 'featured_media' => 'media/2026/01/' . \$arguments['name'], 'date' => date('Y-m-d'), 'stream_created_at' => date('Y-m-d H:i:s')], 'published', \$arguments['slug'] . '.md', (int)\$pdo->query('SELECT id FROM `' . \$prefix . 'users` LIMIT 1')->fetchColumn()); bts_out(true);", ['slug' => $slug, 'name' => $name]);
    }

    $jar = [];
    $feed = bts_request($site, '/feed.xml', $jar)['body'];
    $items = fm_feed($feed);
    bts_check_same(count($items), 7, 'Posts in the feed');
    $shown = static function (string $html): array {
        preg_match_all('/<img ([^>]*)>/', $html, $images);
        return array_map(static function (string $attributes): array {
            preg_match('/(?<![^ ])src="([^"]*)"/', $attributes, $source);
            preg_match('/(?<![^ ])alt="([^"]*)"/', $attributes, $words);
            return [$source[1] ?? '', html_entity_decode($words[1] ?? 'none', ENT_QUOTES | ENT_HTML5, 'UTF-8')];
        }, $images[1]);
    };
    $address = static fn(string $path): string => $base . '/' . ltrim((string)preg_replace('#^/blog/#', '', $path), '/');
    $html = $items[$four['slug']]['html'];
    bts_check(str_starts_with($html, '<p>Four at the pier.</p>'), 'The text comes first');
    bts_check_same($shown($html), [[$address($four['media'][0]), ''], [$address($four['media'][1]), 'Fog & "gulls" <over> the pier'], [$address($four['media'][2]), ''], [$address($four['media'][3]), '']], 'Its four photos, in their order, with their descriptions');
    $html = $items[$alone['slug']]['html'];
    bts_check(preg_match('#^<p>Media post from [^<]+\.</p>\s*<p><img #', $html) === 1, 'A photo without words keeps its line of text, with the photo under it');
    bts_check_same($shown($html), [[$address($alone['media'][0]), 'The pier alone']], 'That photo');
    $link = static fn(string $slug): string => preg_match('#<a href="([^"]*)">([^<]*)</a>#', $items[$slug]['html'], $match) === 1 ? $match[2] . ' at ' . basename($match[1]) : 'no link';
    bts_check_same([$link($file['slug']), $link($described['slug']), $link('video'), $link('named-video')],
        ['File (TXT) at ' . basename($file['media'][0]), 'Notes from the second day at ' . basename($described['media'][0]), 'Video (MP4) at bms-0123456789abcdef01234567.mp4', 'harbor tour.mp4 at harbor%20tour.mp4'], 'Files are links, by a name people can read');
    $html = $items[$inText['slug']]['html'];
    bts_check(str_contains($html, '<a href="' . $base . '/pages/about/">About</a>, <a href="' . $base . '/pages/about/">the same</a>, <a href="https://example.com/x">elsewhere</a> and <a href="' . bts_site($site)['origin'] . '/shop/?a=1">the shop</a>') && str_contains($html, 'src=&quot;/x.png&quot;'), 'The links of a post\'s own text are full, with the folder once, one that names nothing of the site\'s goes where it goes on the page, and code stays as it is');

    $sizes = 0;
    $wrong = [];
    foreach ($items as $slug => $item) {
        $sizes += substr_count($item['html'], 'srcset=');
        foreach (fm_addresses($item['html']) as $one) {
            if (!str_starts_with($one, $base . '/') && !in_array($one, ['https://example.com/x', bts_site($site)['origin'] . '/shop/?a=1'], true)) {
                $wrong[] = $slug . ': ' . $one;
            } elseif (str_starts_with($one, $base . '/media/') && ($answer = bts_request($site, substr($one, strlen(bts_site($site)['base'])), $jar)['status']) !== 200) {
                $wrong[] = $slug . ': ' . $one . ' answers HTTP ' . $answer;
            }
        }
    }
    bts_check($wrong === [] && $sizes >= 5, 'Every address in the feed is a full one, and each file answers (' . (implode(', ', $wrong) ?: $sizes . ' pictures with smaller sizes') . ')');
    bts_check_same([$items[$four['slug']]['title'], $items[$four['slug']]['guid']], ['Four at the pier', $base . '/stream/' . $four['slug'] . '/'], 'The title and the guid');
    $exported = bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/renderer.php'; bms_set_static_site_export_rendering(true); bts_out(bms_render_rss_feed_from_database('root'));");
    bts_check(fm_feed((string)$exported) === $items, 'The Static Site Export\'s feed holds the same');
    bts_site_stop($site);
});

bts_finish('Featured media test');
