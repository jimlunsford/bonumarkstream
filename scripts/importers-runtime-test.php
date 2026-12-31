<?php
/**
 * Importer regression test (Work 51).
 *
 * Every file goes through the real Admin → Import screens of disposable
 * installs over loopback HTTP: upload, preview, confirm.
 *
 * Publication dates. With "Preserve imported dates", every importer stores
 * the item's own publication time, in UTC, as the post's publication time:
 * Generic JSON (an offset, a Unix timestamp, and a time without an offset),
 * WordPress (post_date_gmt, not the WordPress site's post_date), a Twitter/X
 * archive, a Bluesky CAR, and Markdown (a Bonumark published_at, a creation
 * time, a date alone). The sources sit in other timezones than the two
 * target sites, Asia/Tokyo and America/Los_Angeles: a time that names its
 * offset reads the same on both, and a time without one is read on the target
 * site's clock. A WordPress draft that was never published gets no
 * publication time, and an import without "Preserve imported dates" keeps the
 * time of the import.
 *
 * Slugs. Posts the source gives no slug for get one made from their title,
 * and the import keeps them apart: three posts with the same title, and
 * posts whose titles have no Latin letters, all import with "Skip duplicate
 * slugs", the default. A title with no Latin letter or digit gives a slug
 * named for the post's date, not one generic slug they would all share.
 *
 * Password-protected WordPress posts. WordPress shows such a post only to
 * readers who enter its password, and Bonumark has no post passwords. The
 * preview says how many there are and why they import as drafts, and they do,
 * even when the owner chooses "Import as published"; the public site never
 * shows them. Posts without a password publish as chosen.
 *
 * WordPress post status. WordPress shows everyone only a published post. An
 * export with one published, private, draft, pending, and scheduled post is
 * imported once with "Publish immediately" and once with "Use detected
 * status". The preview counts the four that are not public and says why they
 * import as drafts, and they do: only the published post is public, and a
 * signed-out request for each of the others gets no post.
 *
 * A time that is still to come (Work 77B). A draft an import brings keeps no
 * time that is still to come: a post scheduled in WordPress, a private one
 * with such a date, and a draft of Generic JSON, of a Markdown file and of a
 * Bonumark export count as never public, and are dated when they are
 * imported. Given another title and text and published, the scheduled
 * post's address follows, and its page, the lists, the feeds, the sitemap
 * and the Remote API date it that day and name nothing of the first title.
 * A private post, and a draft that was out in WordPress, keep their
 * WordPress date and address, and the preview and the import's result say of
 * a private post that its address comes from WordPress, and to check Slug
 * before publishing it. A date the owner gave a draft of a Bonumark export
 * stays.
 *
 * Imported tags (Work 77B). A tag is found by its name, ignoring letter
 * case, never by its slug alone: C++ and C#, names in Japanese, emoji, and
 * Café and Cafe each stay one tag of their own through an import, the Remote
 * API's read, an export, and that export's import on another site, and News
 * and news are one tag. A second name with the same slug gets a number, and
 * a name without a Latin letter or digit gets a slug made from it, the same
 * on both sites. A tag an earlier version stored under another slug is used
 * and stays as it is. A post an earlier import gave the wrong tag gets its
 * own again when Admin's Quick Edit or the full editor saves it.
 *
 * An imported post's tags in the full editor (Work 77C). A save there, with
 * each of its buttons, and its Preview keep the two tags a post was imported
 * with: the Remote API and the Markdown, Database and Full exports name both.
 * A post whose tags an earlier version's save took has them again after
 * Restore Over Current, and keeps them when its newer text is saved over that.
 *
 * Import preview warnings. The preview shows the importer's warnings in the
 * Admin's warning notice, which the Admin stylesheet draws, with each
 * warning, such as the password and status warnings, in its own paragraph.
 *
 * A WordPress post too large to read. A post of about 1.2 MB between two
 * others is skipped, and the preview says it is too large to read and names
 * it; the posts before and after it are prepared.
 *
 * WordPress lists, tables, and definition lists (Work 59F, L51). A post
 * with a list nested in a list item, a numbered list starting at 3, a table,
 * and a definition list imports with that structure and all its text, and
 * the public page shows it. A second post holds what a Markdown table cannot
 * show as the HTML did: cells spanning columns and rows, a caption,
 * paragraphs, a list, and a line break in cells, a "|" in a cell, and a
 * definition list in a definition. Every word of it is stored and shown.
 *
 * WordPress text after a "<" (Work 59F, L60). Classic-editor posts with a
 * heading "I &lt;3 this", a link labeled "I &lt;3 this", an image whose alt
 * text is "I &lt;3 this", a raw "I <3 this" and a typed "Vec&lt;T&gt;" in
 * paragraphs, and a heading "Vec&lt;T&gt;", and a block-editor post with
 * each of these, import with all their text, and the text after them too:
 * the HTML in the export's CDATA is read as written, not decoded first. An
 * excerpt with a raw "<3" is stored as the post's description in full. The
 * public pages show the text.
 *
 * Generic JSON bodies (Work 59F, L50). A record's markdown field is Markdown
 * and its text field plain text: both are stored as written, so "Vec<T>"
 * and "I <3 this" stay, and the public page shows them as written. An HTML
 * body becomes Markdown blocks: its paragraphs apart, a line break kept as
 * a line break (Work 65A), and its lists as lists, with a nested list and a
 * numbered list's start number; the public page shows those blocks.
 *
 * Generic JSON links and images (Work 59F, L61). In an HTML body laid out
 * in blocks, and in one with only inline tags, a link becomes a Markdown
 * link with its title, and an image a Markdown image, a linked image
 * included, in paragraphs, a list item, and a table cell. Addresses are
 * kept as the renderer reads them: a parenthesis is percent-encoded, and a
 * mailto: or relative address stays; a javascript: or ../ link keeps only
 * its text, and a data: image is left out. The public page shows the links
 * and images.
 *
 * Generic JSON quotes, code blocks, and rules (Work 59F, L62). In an HTML
 * body, a quote with two paragraphs and a quote in it becomes a Markdown
 * quote; a code block becomes a fenced code block that keeps its spaces,
 * tab, and lines, with the language of its language-* class, or none when
 * the renderer cannot read that name (c++); and a rule becomes "---". In a
 * code block with a line of "```", where the renderer ends a code block,
 * the code after it goes in a new code block, so the rest of the post is
 * not read as code. In a list item, a quote and a code block stay one line.
 * The public page shows the quotes, code blocks, and rule.
 *
 * Line breaks (Work 65A). A <br> in a WordPress post, and in a Generic JSON
 * HTML body with blocks and with only inline tags, is stored as a line
 * break: two spaces at the end of its line. A <br> written with attributes
 * or as <br />, and one followed by a new line, is one break; two in a row
 * end the paragraph; one at the start or end of a paragraph, or before a
 * block, adds nothing; one in a link's text, a heading, a list item, or a
 * table cell is a space; one in a quote stays in the quote. The public
 * pages show each break.
 *
 * Linked images (Work 65A). An image inside a link, in a Generic JSON HTML
 * body, follows the media choice as an image does: Import media into Media
 * copies it into Media with its alt text, Remove remote media references
 * removes it and the link takes its alt text, or its address, as its label,
 * and Leave remote media URLs keeps it. The link keeps its address and
 * title. The public page gives a copied image inside a link the attributes
 * a copied image gets, and shows a library image named by an address on
 * another site as the library file, alone and inside a link.
 *
 * Addresses with parentheses (Work 65A). In a Generic JSON Markdown body,
 * an image or link whose address holds balanced parentheses is read whole:
 * each media choice copies, removes, or keeps the whole image, each link
 * keeps its whole address, and a gallery image that could not be copied
 * keeps its whole address. The public page shows each image and link with
 * its whole address.
 *
 * Addresses in angle brackets (Work 65A). In a Generic JSON Markdown body,
 * an image or link whose address is in angle brackets, with spaces and
 * parentheses, is read as the public page reads it: each media choice
 * copies, removes, or keeps the image, and each link keeps its address as
 * written. The image is fetched from the address the public page shows,
 * where each space is written as %20, since a download refuses a space.
 * The public page shows each image and link, each space in its address
 * written as %20. The media library reads %20 as a space: an image named
 * by such an address shows the library file, with its width, height, and
 * srcset, as the address written with %20 does, and a library file whose
 * own name has a space is written with %20 too.
 *
 * Addresses with spaces without angle brackets (Work 65D). An image's
 * address can hold spaces without angle brackets, and is read as one in
 * angle brackets is: the preview counts each such remote image, Import media
 * into Media copies it, fetched from the address written with %20, and the
 * public page shows it there. A library file whose own name has a space is
 * written with %20, named without angle brackets, by its path or by its
 * path written with %20.
 *
 * Spaces in srcset (Work 65E). A library file whose own name has a space,
 * with sizes made for it, writes the space as %20 in each srcset entry, as
 * in src.
 *
 * Downloads before the transaction (Work 66D). With Import media into
 * Media, an item's remote images, in its text and its gallery, are all
 * downloaded before the item's database transaction starts, each address
 * once. An item skipped as a duplicate downloads none. A download that
 * fails leaves its image at its address, with a warning, as before, and an
 * item that fails after its downloads leaves none of their temporary files.
 *
 * What an import says and keeps (Work 86D). An item its source marks as a
 * draft, private, scheduled or not published is a draft with every choice of
 * status, from Generic JSON, Markdown and a Bonumark export; a scheduled post
 * of an export stays scheduled with Use detected status. A post left without
 * anything to show is a draft without a text, never "Start writing here.". The
 * result counts the items that were renamed, skipped and lost media, over all
 * batches, and the preview stays with a list of each until Clear Preview. An
 * item without an address of its own is not imported twice. A date in
 * milliseconds is read, one that can't be read is named, a post whose first
 * photo is left out names the next, and a place number that leaves no room
 * for others is replaced.
 *
 * Images of a slow server (Work 93). A post's remote images are fetched over
 * as many steps as they take, each once, also when the server ends the
 * request that waits for one. A server that didn't answer three times in a
 * row isn't asked again in that import. The rest of Admin doesn't wait for a
 * step, and one whose preview was cleared, or whose owner signed out, stops.
 *
 * BMS_IMPORTERS_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 *
 * WordPress, X, and Bluesky (Work 86C). A WordPress post's links, pictures,
 * quotes, code, captions, galleries and players come in through one converter,
 * and a JSON body keeps its bold, italics and code. A published post without a
 * GMT date keeps its own date, one with a percent-encoded address gets one by
 * its date, and importing a file again adds no draft. An X archive's videos
 * and photos are read from the archive as each post is written, its own
 * threads come in, and one in a folder is found. Bluesky's own threads come in,
 * 100,000 likes fit in 128 MB, a file cut short says so, and a post is known
 * again after a change of time zone. Long HTML is read in one pass.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_IMPORTERS_TEST_SOURCE') ?: dirname(__DIR__);

/** Upload a file to Admin → Import and return the preview page. */
function importers_preview(string $site, array &$cookies, string $filename, string $type, string $bytes): array
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    $upload = bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview'], ['files' => ['import_file' => [$filename, $type, $bytes]], 'timeout' => 120]);
    if (!in_array($upload['status'], [200, 302], true)) {
        throw new RuntimeException('The preview upload of ' . $filename . ' answered HTTP ' . $upload['status'] . '.');
    }
    // The preview is kept with the session, so the Import screen shows it.
    return bts_request($site, '/admin/import.php', $cookies);
}

/** Confirm the staged preview with the given options and return the response. */
function importers_confirm(string $site, array &$cookies, array $preview, array $options): array
{
    if (preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) !== 1) {
        preg_match('/<div class="flash[^"]*"[^>]*>(.*?)<\/div>\s*<\/div>/s', $preview['body'], $flash);
        throw new RuntimeException('The import preview has no confirmation form: ' . trim(strip_tags($flash[1] ?? '')));
    }
    return bts_request($site, '/admin/import.php', $cookies, [
        'csrf_token' => bts_token($preview['body']),
        'import_action' => 'import',
        'preview_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'),
    ] + $options + ['target_status' => 'original', 'duplicate_policy' => 'rename', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'], ['timeout' => 120]);
}

/**
 * Replace the remote image download of a temporary application with a
 * double: each remote image is a 640 by 480 PNG, but an address with
 * "unreachable" in it fails, as a download that cannot reach its host does,
 * and so does an address a download refuses, such as one with a space.
 */
function importers_download_double(string $root): void
{
    $image = imagecreatetruecolor(640, 480);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
    imagepng($image, $root . '/_bonumark_stream/import-download-double.png');
    $path = $root . '/_bonumark_stream/app/import-media.php';
    $code = (string)file_get_contents($path);
    $download = '$download = bms_import_download_remote_image($href);';
    if (substr_count($code, $download) !== 1) {
        throw new RuntimeException('Cannot instrument the remote image download.');
    }
    file_put_contents($path, str_replace($download, '$download = (static function (string $url): array { bms_outbound_url($url, bms_import_remote_image_request_options()); if (str_contains($url, \'unreachable\')) { throw new RuntimeException(\'The image could not be downloaded.\'); } $copy = (string)tempnam(sys_get_temp_dir(), \'bms-import-double-\'); copy(dirname(__DIR__) . \'/import-download-double.png\', $copy); return [\'path\' => $copy, \'mime\' => \'image/png\', \'size\' => (int)filesize($copy), \'filename\' => \'download.png\']; })($href);', $code));
}

/** Import one file through Admin → Import. */
function importers_import(string $site, array &$cookies, string $filename, string $type, string $bytes, array $options = []): array
{
    $result = importers_confirm($site, $cookies, importers_preview($site, $cookies, $filename, $type, $bytes), $options);
    if ($result['status'] !== 302) {
        throw new RuntimeException('Importing ' . $filename . ' answered HTTP ' . $result['status'] . '.');
    }
    return $result;
}

/**
 * The posts with these slugs or titles as the site reads them: status, stored
 * date, and the publication instant in UTC ('' when it has none).
 *
 * @return array<string,array{status:string,date:string,published:string}>
 */
function importers_posts(string $site, array $keys): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/portability.php';
        $found = [];
        $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE slug = ? OR title = ? ORDER BY id ASC LIMIT 1');
        foreach ($arguments['keys'] as $key) {
            $stmt->execute([$key, $key]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $instant = bms_portability_published_instant($row);
                $found[$key] = ['status' => (string)$row['status'], 'date' => (string)$row['date_published'], 'published' => $instant === '' ? '' : str_replace(['T', 'Z'], [' ', ''], $instant)];
            }
        }
        bts_out($found);
        PHP, ['keys' => $keys]);
}

function importers_cbor(mixed $value): string
{
    $length = static fn(int $major, int $n): string => $n < 24 ? chr(($major << 5) | $n) : ($n < 256 ? chr(($major << 5) | 24) . chr($n) : chr(($major << 5) | 25) . pack('n', $n));
    if (is_int($value)) {
        return $length(0, $value);
    }
    if (is_string($value)) {
        return $length(3, strlen($value)) . $value;
    }
    $out = $length(5, count($value));
    foreach ($value as $key => $item) {
        $out .= importers_cbor((string)$key) . importers_cbor($item);
    }
    return $out;
}

function importers_varint(int $value): string
{
    $out = '';
    do {
        $out .= chr(($value & 127) | ($value > 127 ? 128 : 0));
        $value >>= 7;
    } while ($value);
    return $out;
}

/** A Bluesky repository CAR holding one app.bsky.feed.post record per [text, createdAt]. */
function importers_car(array $posts): string
{
    $header = importers_cbor(['version' => 1]);
    $out = importers_varint(strlen($header)) . $header;
    foreach ($posts as [$text, $createdAt]) {
        $data = importers_cbor(['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => $createdAt]);
        $block = "\x01\x71\x12\x20" . hash('sha256', $data, true) . $data;
        $out .= importers_varint(strlen($block)) . $block;
    }
    return $out;
}

/** A Twitter/X archive ZIP with one data/tweets.js file. */
function importers_twitter_zip(array $tweets): string
{
    $path = tempnam(sys_get_temp_dir(), 'bms-tweets-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('data/tweets.js', 'window.YTD.tweets.part0 = ' . json_encode(array_map(static fn(array $tweet): array => ['tweet' => $tweet], $tweets), JSON_UNESCAPED_SLASHES) . ';');
    $zip->close();
    $bytes = (string)file_get_contents($path);
    unlink($path);
    return $bytes;
}

/** A WordPress WXR export of the given posts. */
function importers_wxr(array $posts): string
{
    $items = '';
    foreach ($posts as $post) {
        $items .= "<item>\n<title>{$post['title']}</title>\n<pubDate>{$post['pubDate']}</pubDate>\n<dc:creator><![CDATA[writer]]></dc:creator>\n"
            . "<content:encoded><![CDATA[" . ($post['html'] ?? "<p>{$post['body']}</p>") . "]]></content:encoded>\n<excerpt:encoded><![CDATA[" . ($post['excerpt'] ?? '') . "]]></excerpt:encoded>\n"
            . "<wp:post_id>{$post['id']}</wp:post_id>\n<wp:post_date><![CDATA[{$post['post_date']}]]></wp:post_date>\n<wp:post_date_gmt><![CDATA[{$post['post_date_gmt']}]]></wp:post_date_gmt>\n"
            . "<wp:post_name><![CDATA[{$post['slug']}]]></wp:post_name>\n<wp:status><![CDATA[{$post['status']}]]></wp:status>\n<wp:post_type><![CDATA[post]]></wp:post_type>\n"
            . "<wp:post_password><![CDATA[" . ($post['password'] ?? '') . "]]></wp:post_password>\n"
            . implode('', array_map(static fn(string $tag): string => '<category domain="post_tag" nicename="' . rawurlencode($tag) . '"><![CDATA[' . $tag . "]]></category>\n", $post['tags'] ?? [])) . "</item>\n";
    }
    return "<?xml version=\"1.0\" encoding=\"UTF-8\" ?>\n<rss version=\"2.0\" xmlns:excerpt=\"http://wordpress.org/export/1.2/excerpt/\" xmlns:content=\"http://purl.org/rss/1.0/modules/content/\" xmlns:dc=\"http://purl.org/dc/elements/1.1/\" xmlns:wp=\"http://wordpress.org/export/1.2/\">\n<channel>\n<title>Fixture blog</title>\n<wp:wxr_version>1.2</wp:wxr_version>\n{$items}</channel>\n</rss>\n";
}

/** Import one fixture of every format into a fresh site in $timezone and return what it stored. */
function importers_import_dates(string $source, string $timezone): array
{
    $site = bts_site_start(['source' => $source, 'timezone' => $timezone]);
    $owner = bts_login($site);

    importers_import($site, $owner, 'posts.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'JSON with an offset', 'slug' => 'json-offset', 'body' => 'From a JSON export.', 'date' => '2024-03-10T08:30:00-05:00', 'status' => 'published'],
        ['title' => 'JSON with a Unix timestamp', 'slug' => 'json-timestamp', 'body' => 'Unix time.', 'timestamp' => 1700000000, 'status' => 'published'],
        ['title' => 'JSON without an offset', 'slug' => 'json-local', 'body' => 'No offset.', 'date' => '2024-02-10 08:30:00', 'status' => 'published'],
    ]]));
    importers_import($site, $owner, 'wordpress.xml', 'text/xml', importers_wxr([
        // Written at 22:00 in Los Angeles (UTC-8), which is 06:00 the next day in UTC.
        ['id' => 11, 'title' => 'WordPress published', 'slug' => 'wordpress-published', 'body' => 'Written in Los Angeles.', 'pubDate' => 'Mon, 11 Mar 2024 06:00:00 +0000', 'post_date' => '2024-03-10 22:00:00', 'post_date_gmt' => '2024-03-11 06:00:00', 'status' => 'publish'],
        ['id' => 12, 'title' => 'WordPress draft', 'slug' => 'wordpress-draft', 'body' => 'Never published.', 'pubDate' => 'Thu, 01 Jan 1970 00:00:00 +0000', 'post_date' => '2024-04-01 09:00:00', 'post_date_gmt' => '0000-00-00 00:00:00', 'status' => 'draft'],
    ]));
    importers_import($site, $owner, 'twitter-archive.zip', 'application/zip', importers_twitter_zip([
        ['id_str' => '1050118621198921728', 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => 'Hello from the Twitter archive.'],
    ]));
    importers_import($site, $owner, 'repo.car', 'application/vnd.ipld.car', importers_car([
        ['Bluesky in UTC.', '2024-01-01T12:00:00.000Z'],
        ['Bluesky with an offset.', '2024-01-02T09:15:30.123+02:00'],
    ]));
    importers_import($site, $owner, 'dated.md', 'text/markdown', "---\ntitle: Markdown dated\nslug: markdown-dated\nstatus: published\ndate: 2024-06-01\n---\n\nA date alone.\n");
    importers_import($site, $owner, 'instant.md', 'text/markdown', "---\ntitle: Markdown instant\nslug: markdown-instant\nstatus: published\ndate: 2024-06-02\nstream_created_at: \"2024-06-02 09:00:00\"\npublished_at: \"2024-06-02T15:30:00Z\"\n---\n\nA Bonumark publication instant.\n");
    importers_import($site, $owner, 'created.md', 'text/markdown', "---\ntitle: Markdown created\nslug: markdown-created\nstatus: published\ndate: 2024-06-03\nstream_created_at: \"2024-06-03 10:00:00\"\n---\n\nA creation time without an offset.\n");
    $before = gmdate('Y-m-d H:i:s', time() - 5);
    importers_import($site, $owner, 'undated-choice.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'JSON without preserved dates', 'slug' => 'json-not-preserved', 'body' => 'Dates not preserved.', 'date' => '2020-05-05T05:05:05Z', 'status' => 'published'],
    ]]), ['preserve_dates' => '0']);
    $after = gmdate('Y-m-d H:i:s', time() + 5);

    $posts = importers_posts($site, ['json-offset', 'json-timestamp', 'json-local', 'wordpress-published', 'wordpress-draft', 'twitter-x-1050118621198921728', 'Bluesky in UTC.', 'Bluesky with an offset.', 'markdown-dated', 'markdown-instant', 'markdown-created', 'json-not-preserved']);
    bts_site_stop($site);
    return ['posts' => $posts, 'window' => [$before, $after]];
}

bts_section('Publication dates', static function () use ($source): void {
    $expected = [
        // key => [label, UTC instant on a site in Asia/Tokyo, on a site in America/Los_Angeles]
        'json-offset' => ['Generic JSON with an offset', '2024-03-10 13:30:00', '2024-03-10 13:30:00'],
        'json-timestamp' => ['Generic JSON with a Unix timestamp', '2023-11-14 22:13:20', '2023-11-14 22:13:20'],
        'json-local' => ['Generic JSON without an offset, read on the site clock', '2024-02-09 23:30:00', '2024-02-10 16:30:00'],
        'wordpress-published' => ['WordPress, from post_date_gmt', '2024-03-11 06:00:00', '2024-03-11 06:00:00'],
        'twitter-x-1050118621198921728' => ['Twitter/X archive', '2018-10-10 20:19:24', '2018-10-10 20:19:24'],
        'Bluesky in UTC.' => ['Bluesky CAR in UTC', '2024-01-01 12:00:00', '2024-01-01 12:00:00'],
        'Bluesky with an offset.' => ['Bluesky CAR with an offset', '2024-01-02 07:15:30', '2024-01-02 07:15:30'],
        'markdown-dated' => ['Markdown with a date alone, read at midnight on the site clock', '2024-05-31 15:00:00', '2024-06-01 07:00:00'],
        'markdown-instant' => ['Markdown with a Bonumark published_at', '2024-06-02 15:30:00', '2024-06-02 15:30:00'],
        'markdown-created' => ['Markdown with a creation time, read on the site clock', '2024-06-03 01:00:00', '2024-06-03 17:00:00'],
    ];
    foreach (['Asia/Tokyo' => 1, 'America/Los_Angeles' => 2] as $timezone => $column) {
        $result = importers_import_dates($source, $timezone);
        $posts = $result['posts'];
        foreach ($expected as $key => $values) {
            $stored = $posts[$key]['published'] ?? '(no post)';
            bts_check(($posts[$key]['status'] ?? '') === 'published' && $stored === $values[$column], $timezone . ' site: ' . $values[0] . ' is published at ' . $values[$column] . ' UTC (stored ' . $stored . ')');
        }
        $wordpressDate = $timezone === 'Asia/Tokyo' ? '2024-03-11' : '2024-03-10';
        bts_check(($posts['wordpress-published']['date'] ?? '') === $wordpressDate, $timezone . ' site: the WordPress post is dated ' . $wordpressDate . ' on the site clock (stored ' . ($posts['wordpress-published']['date'] ?? '(no post)') . ')');
        bts_check(($posts['wordpress-draft']['status'] ?? '') === 'draft' && ($posts['wordpress-draft']['published'] ?? 'x') === '', $timezone . ' site: a WordPress draft that was never published has no publication time (stored ' . ($posts['wordpress-draft']['published'] ?? '(no post)') . ')');
        $notPreserved = $posts['json-not-preserved']['published'] ?? '';
        bts_check($notPreserved >= $result['window'][0] && $notPreserved <= $result['window'][1], $timezone . ' site: without "Preserve imported dates" the post is published at the time of the import (stored ' . ($notPreserved ?: '(none)') . ')');
    }
});

bts_section('Slugs', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $records = [
        ['title' => 'Good morning', 'body' => 'First morning.', 'date' => '2024-03-01T07:00:00Z', 'status' => 'published'],
        ['title' => 'Good morning', 'body' => 'Second morning.', 'date' => '2024-03-02T07:00:00Z', 'status' => 'published'],
        ['title' => 'Good morning', 'body' => 'Third morning.', 'date' => '2024-03-03T07:00:00Z', 'status' => 'published'],
        ['title' => '日本語のタイトル', 'body' => '本文です。', 'date' => '2024-03-10T09:00:00Z', 'status' => 'published'],
        ['title' => 'Привет, мир', 'body' => 'Текст.', 'date' => '2024-03-10T18:00:00Z', 'status' => 'published'],
        ['title' => '🎉🎉', 'body' => '🎂', 'date' => '2024-03-11T09:00:00Z', 'status' => 'published'],
    ];
    $response = importers_import($site, $owner, 'same-titles.json', 'application/json', (string)json_encode(['posts' => $records], JSON_UNESCAPED_UNICODE), ['duplicate_policy' => 'skip']);
    $rows = bts_pdo()->query('SELECT slug, title, content_body FROM `' . bts_site($site)['prefix'] . "posts` WHERE post_type = 'stream' ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
    $slugs = array_column($rows, 'slug');
    bts_check(count($rows) === 6, 'All six posts import with "Skip duplicate slugs" (' . count($rows) . ' imported: ' . implode(', ', $slugs) . ')');
    bts_check(count(array_unique($slugs)) === count($slugs), 'Every imported post has its own slug');
    $morning = array_values(array_filter($rows, static fn(array $row): bool => $row['title'] === 'Good morning'));
    bts_check(array_column($morning, 'slug') === ['good-morning', 'good-morning-2', 'good-morning-3'], 'Three posts titled "Good morning" become good-morning, good-morning-2, and good-morning-3 (' . implode(', ', array_column($morning, 'slug')) . ')');
    $bySlug = array_column($rows, 'title', 'slug');
    bts_check(($bySlug['post-2024-03-10'] ?? '') === '日本語のタイトル' && ($bySlug['post-2024-03-10-2'] ?? '') === 'Привет, мир' && ($bySlug['post-2024-03-11'] ?? '') === '🎉🎉',
        'Titles with no Latin letters get slugs named for their dates: post-2024-03-10, post-2024-03-10-2, post-2024-03-11');
    bts_check(!in_array('stream-post', $slugs, true), 'No imported post gets the generic slug stream-post');

    // The slug made for a date stays put when the owner later saves the post.
    // Admin addresses the post by its id (Work 65F).
    $editorPath = '/admin/edit.php?id=' . (int)(bts_row($site, 'posts', 'markdown_path = ?', ['content/published/post-2024-03-10.md'])['id'] ?? 0);
    $editor = bts_request($site, $editorPath, $owner);
    $fields = bts_form_fields($editor['body'], 'name="body_markdown"');
    $fields['stream_submit_action'] = 'save';
    bts_request($site, $editorPath, $owner, $fields);
    $kept = bts_row($site, 'posts', 'title = ?', ['日本語のタイトル']);
    bts_check(($kept['slug'] ?? '') === 'post-2024-03-10', 'Saving that post in the editor keeps its slug (' . ($kept['slug'] ?? '(no post)') . ')');
    bts_site_stop($site);
});

bts_section('Password-protected WordPress posts', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $export = importers_wxr([
        ['id' => 21, 'title' => 'Open letter', 'slug' => 'open-letter', 'body' => 'Everyone may read this.', 'pubDate' => 'Fri, 01 Mar 2024 10:00:00 +0000', 'post_date' => '2024-03-01 10:00:00', 'post_date_gmt' => '2024-03-01 10:00:00', 'status' => 'publish'],
        ['id' => 22, 'title' => 'Family news', 'slug' => 'family-news', 'body' => 'Only for the family.', 'pubDate' => 'Sat, 02 Mar 2024 10:00:00 +0000', 'post_date' => '2024-03-02 10:00:00', 'post_date_gmt' => '2024-03-02 10:00:00', 'status' => 'publish', 'password' => 'hunter2'],
        ['id' => 23, 'title' => 'Draft with a password', 'slug' => 'draft-with-a-password', 'body' => 'Not finished.', 'pubDate' => 'Sun, 03 Mar 2024 10:00:00 +0000', 'post_date' => '2024-03-03 10:00:00', 'post_date_gmt' => '0000-00-00 00:00:00', 'status' => 'draft', 'password' => 'secret'],
    ]);
    $preview = importers_preview($site, $owner, 'protected.xml', 'text/xml', $export);
    $text = html_entity_decode(strip_tags($preview['body']), ENT_QUOTES, 'UTF-8');
    bts_check(str_contains($text, '2 WordPress post(s) have a password') && str_contains($text, 'Bonumark Stream has no post passwords') && str_contains($text, 'import as drafts'),
        'The preview says that 2 posts have a password and import as drafts, and why');
    $result = importers_confirm($site, $owner, $preview, ['target_status' => 'published', 'duplicate_policy' => 'skip']);
    bts_check($result['status'] === 302, 'Admin Import accepts the export with "Import as published"');
    $open = bts_row($site, 'posts', 'slug = ?', ['open-letter']);
    $family = bts_row($site, 'posts', 'slug = ?', ['family-news']);
    $draft = bts_row($site, 'posts', 'slug = ?', ['draft-with-a-password']);
    bts_check(($open['status'] ?? '') === 'published', 'A post without a password is published as chosen (' . ($open['status'] ?? 'missing') . ')');
    bts_check(($family['status'] ?? '') === 'draft' && ($draft['status'] ?? '') === 'draft', 'Both posts with a password are drafts despite "Import as published" (' . ($family['status'] ?? 'missing') . ', ' . ($draft['status'] ?? 'missing') . ')');
    $visitor = [];
    $home = bts_request($site, '/', $visitor);
    $permalink = bts_request($site, '/stream/family-news/', $visitor);
    $feed = bts_request($site, '/feed.xml', $visitor);
    bts_check($home['status'] === 200 && str_contains($home['body'], 'Everyone may read this.') && !str_contains($home['body'], 'Only for the family'),
        'The public Stream shows the open post and not the password-protected one');
    bts_check($permalink['status'] === 404 && !str_contains($feed['body'], 'Only for the family'), 'The password-protected post has no public page (HTTP ' . $permalink['status'] . ') and is not in the feed');
    bts_site_stop($site);
});

bts_section('WordPress post status', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    // One post of each status WordPress gives a post, none with a password:
    // [post_date_gmt, label]. Drafts and pending posts have no GMT date.
    $statuses = [
        'publish' => ['2024-04-01 10:00:00', 'published'],
        'private' => ['2024-04-02 10:00:00', 'private'],
        'draft' => ['0000-00-00 00:00:00', 'draft'],
        'pending' => ['0000-00-00 00:00:00', 'pending'],
        'future' => ['2031-04-05 10:00:00', 'scheduled'],
    ];
    $runs = ['a' => ['published', 'Publish immediately'], 'b' => ['original', 'Use detected status']];
    $id = 30;
    foreach ($runs as $run => [$target, $choice]) {
        $posts = [];
        foreach ($statuses as $status => [$gmt, $label]) {
            $id++;
            $date = $gmt === '0000-00-00 00:00:00' ? '2024-04-03 10:00:00' : $gmt;
            $posts[] = ['id' => $id, 'title' => 'Status ' . $status . ' ' . $run, 'slug' => 'status-' . $status . '-' . $run, 'body' => 'The ' . $label . ' post of run ' . $run . '.',
                'pubDate' => gmdate('D, d M Y H:i:s', (int)strtotime($date . ' UTC')) . ' +0000', 'post_date' => $date, 'post_date_gmt' => $gmt, 'status' => $status];
        }
        $preview = importers_preview($site, $owner, 'statuses-' . $run . '.xml', 'text/xml', importers_wxr($posts));
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($preview['body']), ENT_QUOTES, 'UTF-8')) ?? '';
        bts_check(str_contains($text, '4 WordPress post(s) are not public in WordPress (1 private, 1 draft, 1 pending review, 1 scheduled), so they import as drafts, whatever status you choose below'),
            'The preview counts the private, draft, pending, and scheduled posts and says why they import as drafts (' . $choice . ')');
        $result = importers_confirm($site, $owner, $preview, ['target_status' => $target, 'duplicate_policy' => 'skip']);
        bts_check($result['status'] === 302, 'Admin Import accepts the export with "' . $choice . '"');
        if ($target === 'published') {
            $landing = bts_request($site, '/admin/import.php', $owner);
            $flash = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($landing['body']), ENT_QUOTES, 'UTF-8')) ?? '';
            bts_check(str_contains($flash, '4 item(s) that were not public in their source'), 'After the import, the notice says 4 posts became drafts because they were not public');
        }

        $stored = [];
        foreach (array_keys($statuses) as $status) {
            $stored[$status] = (string)(bts_row($site, 'posts', 'slug = ?', ['status-' . $status . '-' . $run])['status'] ?? 'missing');
        }
        $expected = ['publish' => 'published', 'private' => 'draft', 'draft' => 'draft', 'pending' => 'draft', 'future' => 'draft'];
        bts_check($stored === $expected, 'With "' . $choice . '", only the published WordPress post is published; the others are drafts (' . implode(', ', array_map(static fn($k, $v) => $k . ': ' . $v, array_keys($stored), $stored)) . ')');

        // A signed-out visitor.
        $visitor = [];
        $public = bts_request($site, '/stream/status-publish-' . $run . '/', $visitor);
        bts_check($public['status'] === 200 && str_contains($public['body'], 'The published post of run ' . $run . '.'), 'Signed out, the published post has its public page (HTTP ' . $public['status'] . ', "' . $choice . '")');
        $home = bts_request($site, '/', $visitor)['body'] . bts_request($site, '/stream/', $visitor)['body'] . bts_request($site, '/feed.xml', $visitor)['body'];
        $shown = [];
        foreach (['private', 'draft', 'pending', 'future'] as $status) {
            $label = $statuses[$status][1];
            $page = bts_request($site, '/stream/status-' . $status . '-' . $run . '/', $visitor);
            if ($page['status'] !== 404 || str_contains($page['body'], 'The ' . $label . ' post of run ' . $run . '.') || str_contains($home, 'The ' . $label . ' post of run ' . $run . '.')) {
                $shown[] = $status . ' (HTTP ' . $page['status'] . ')';
            }
        }
        bts_check($shown === [], 'Signed out, a request for each private, draft, pending, or scheduled post gets no post, and none is listed or in the feed ("' . $choice . '")' . ($shown === [] ? '' : ': ' . implode(', ', $shown)));
    }
    bts_site_stop($site);
});

bts_section('A time that is still to come, and the address of a private post', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'America/Los_Angeles']);
    $owner = bts_login($site);
    $clock = static fn(string $format): string => (new DateTimeImmutable('now', new DateTimeZone('America/Los_Angeles')))->format($format);
    $started = [$clock('Y-m-d'), $clock('Y-m-d H:i:s')];
    // title => [slug, status in WordPress, post_date_gmt, post_date on a clock in New York]
    $posts = [
        'Garden party plans' => ['garden-party-plans', 'private', '2024-04-02 17:00:00', '2024-04-02 13:00:00'],
        'Old news' => ['old-news', 'draft', '2024-03-05 18:00:00', '2024-03-05 13:00:00'],
        'Open letter' => ['open-letter', 'publish', '2024-03-01 18:00:00', '2024-03-01 13:00:00'],
        'Summer fair' => ['summer-fair', 'future', '2031-02-03 18:00:00', '2031-02-03 13:00:00'],
        'Letter for later' => ['letter-for-later', 'private', '2031-02-04 18:00:00', '2031-02-04 13:00:00'],
    ];
    $items = [];
    foreach ($posts as $title => [$slug, $status, $gmt, $local]) {
        $items[] = ['id' => 71 + count($items), 'title' => $title, 'slug' => $slug, 'body' => 'First words of ' . $slug . '.', 'pubDate' => gmdate('D, d M Y H:i:s', (int)strtotime($gmt . ' UTC')) . ' +0000', 'post_date' => $local, 'post_date_gmt' => $gmt, 'status' => $status];
    }
    $check = 'comes from WordPress: check Slug before you publish it.';
    $text = static fn(string $html): string => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
    $said = static function (array $preview) use ($text): array {
        preg_match_all('#<article class="import-preview-item[^"]*">.*?<h3>([^<]*)</h3>(.*?)</article>#s', $preview['body'], $articles, PREG_SET_ORDER);
        $said = [];
        foreach ($articles as $article) {
            $said[$text($article[1])] = preg_match('#<p class="meta warning-text">([^<]*)</p>#', $article[2], $match) === 1 ? $text($match[1]) : '';
        }
        return $said;
    };
    $preview = importers_preview($site, $owner, 'scheduled.xml', 'text/xml', importers_wxr([$items[2], $items[3]]));
    bts_check(!str_contains($text($preview['body']), $check), 'Without a private post, the preview says nothing of an address from WordPress');
    $preview = importers_preview($site, $owner, 'times.xml', 'text/xml', importers_wxr($items));
    $draft = 'It imports as a draft, whatever status you choose.';
    $author = 'Original WordPress author: writer.';
    bts_check_same($said($preview), [
        'Garden party plans' => 'This post is private in WordPress. ' . $draft . ' Its address ' . $check . ' ' . $author,
        'Old news' => 'This post is a draft in WordPress. ' . $draft . ' ' . $author,
        'Open letter' => $author,
        'Summer fair' => 'This post is scheduled in WordPress. ' . $draft . ' ' . $author,
        'Letter for later' => 'This post is private in WordPress. ' . $draft . ' Its address ' . $check . ' ' . $author,
    ], 'What the preview says of each post');
    bts_check(str_contains($text($preview['body']), '4 WordPress post(s) are not public in WordPress (2 private, 1 draft, 1 scheduled), so they import as drafts, whatever status you choose below, and stay private until you publish them. The address of a private one ' . $check), 'The preview\'s warning says it for the private ones too');
    importers_confirm($site, $owner, $preview, ['target_status' => 'published', 'duplicate_policy' => 'skip']);
    $kept = 'Private WordPress posts keep the address WordPress gave them: check Slug before you publish one.';
    bts_check(str_contains($text(bts_request($site, '/admin/import.php', $owner)['body']), 'scheduled posts, were imported as drafts. ' . $kept), 'So does the import\'s result');
    // With drafts chosen, as the form opens.
    foreach (['private' => [true, 'So does the result of a private post imported with "Import as drafts"'], 'draft' => [false, 'The result of a draft says nothing of it']] as $status => [$says, $label]) {
        importers_confirm($site, $owner, importers_preview($site, $owner, 'one-' . $status . '.xml', 'text/xml', importers_wxr([['id' => 90, 'title' => 'One ' . $status, 'slug' => 'one-' . $status, 'status' => $status] + $items[0]])), ['target_status' => 'draft', 'duplicate_policy' => 'skip']);
        $result = $text(bts_request($site, '/admin/import.php', $owner)['body']);
        bts_check(str_contains($result, 'Imported 1 item(s).' . ($says ? ' ' . $kept : '')) && str_contains($result, $kept) === $says, $label);
    }

    // The other formats.
    importers_import($site, $owner, 'later.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'Boat trip', 'slug' => 'boat-trip', 'body' => 'Planned.', 'date' => '2031-05-06T10:00:00Z', 'status' => 'draft'],
        ['title' => 'Past trip', 'slug' => 'past-trip', 'body' => 'Written before.', 'date' => '2024-05-06T10:00:00Z', 'status' => 'draft'],
    ]]));
    importers_import($site, $owner, 'quay-walk.md', 'text/markdown', "---\ntitle: Quay walk\nslug: quay-walk\nstatus: draft\ndate: 2031-06-07\n---\n\nPlanned.\n");
    $path = bts_temp_file('export', '.zip');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $zip->addFromString('EXPORT.txt', "Bonumark Stream export\nType: markdown\nVersion: 0.8.11\n");
    $zip->addFromString('content/drafts/harbour-tour.md', "---\ntitle: Harbour tour\nslug: harbour-tour\nstatus: draft\ndate: 2031-07-08\nstream_created_at: \"2031-07-08T09:00:00-07:00\"\npublished_at: \"2031-07-08T16:00:00Z\"\n---\n\nPlanned.\n");
    $zip->addFromString('content/drafts/owner-dated.md', "---\ntitle: Owner dated\nslug: owner-dated\nstatus: draft\ndate: 2031-12-24\nstream_created_at: \"2024-07-08T09:00:00-07:00\"\n---\n\nDated by its owner.\n");
    $zip->close();
    importers_import($site, $owner, 'export.zip', 'application/zip', (string)file_get_contents($path));

    // Each post's publication time in UTC, its date, and its creation time on the site's clock.
    $slugs = ['garden-party-plans', 'old-news', 'open-letter', 'summer-fair', 'letter-for-later', 'boat-trip', 'past-trip', 'quay-walk', 'harbour-tour', 'owner-dated'];
    $published = importers_posts($site, $slugs);
    $times = [];
    foreach ($slugs as $slug) {
        $row = bts_row($site, 'posts', 'slug = ?', [$slug]);
        $front = (array)json_decode((string)($row['content_front_matter'] ?? ''), true);
        $date = (string)($row['date_published'] ?? '') . ((string)($front['date'] ?? '') === (string)($row['date_published'] ?? '') ? '' : ', and ' . ($front['date'] ?? 'none') . ' in its front matter');
        $created = (string)($front['stream_created_at'] ?? '');
        $times[$slug] = [$published[$slug]['published'] ?? '(no post)', in_array($date, [$started[0], $clock('Y-m-d')], true) ? 'today' : $date, $created >= $started[1] && $created <= $clock('Y-m-d H:i:s') ? 'now' : $created];
    }
    bts_check_same($times, [
        'garden-party-plans' => ['2024-04-02 17:00:00', '2024-04-02', '2024-04-02 10:00:00'],
        'old-news' => ['2024-03-05 18:00:00', '2024-03-05', '2024-03-05 10:00:00'],
        'open-letter' => ['2024-03-01 18:00:00', '2024-03-01', '2024-03-01 10:00:00'],
        'summer-fair' => ['', 'today', 'now'],
        'letter-for-later' => ['', 'today', 'now'],
        'boat-trip' => ['', 'today', 'now'],
        // It says it is a draft, and names no publication time.
        'past-trip' => ['', '2024-05-06', '2024-05-06 03:00:00'],
        'quay-walk' => ['', 'today', 'now'],
        'harbour-tour' => ['', 'today', 'now'],
        'owner-dated' => ['', '2031-12-24', '2024-07-08 09:00:00'],
    ], 'The publication time, the date and the creation time each post is stored with');

    // A draft keeps no publication time only where its source says it was
    // never public: a file that only has a date, as from another blog, keeps
    // it, imported as a draft too.
    importers_import($site, $owner, 'never-out.md', 'text/markdown', "---\ntitle: Never out\nslug: never-out\ndraft: true\ndate: 2024-03-09\n---\n\nUnwritten.\n");
    importers_import($site, $owner, 'dated-only.md', 'text/markdown', "---\ntitle: Dated only\nslug: dated-only\ndate: 2024-03-09\n---\n\nFrom a blog.\n", ['target_status' => 'draft']);
    importers_import($site, $owner, 'was-out.md', 'text/markdown', "---\ntitle: Was out\nslug: was-out\nstatus: published\ndate: 2024-03-09\n---\n\nFrom a blog.\n", ['target_status' => 'draft']);
    importers_import($site, $owner, 'named.json', 'application/json', (string)json_encode(['posts' => [['title' => 'Named time', 'slug' => 'named-time', 'body' => 'Out once.', 'date_published' => '2024-03-09T10:00:00Z', 'status' => 'draft']]]));
    $kept = importers_posts($site, ['never-out', 'dated-only', 'was-out', 'named-time']);
    bts_check_same(array_map(static fn(array $post): bool => $post['published'] !== '', $kept), ['never-out' => false, 'dated-only' => true, 'was-out' => true, 'named-time' => true], 'Which drafts have a publication time');

    // Another title and text, then Publish.
    $shown = [];
    foreach (['summer-fair' => 'Harvest supper', 'garden-party-plans' => 'Lawn notes', 'old-news' => 'Fresh words'] as $slug => $title) {
        $id = (int)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
        $editor = '/admin/edit.php?id=' . $id;
        $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
        bts_request($site, $editor, $owner, array_merge($fields, ['stream_title' => $title, 'body_markdown' => $title . ', and nothing else.', 'stream_submit_action' => 'save']));
        $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
        bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $fields['csrf_token'], 'post_id' => (string)$id]);
        $address = (string)(bts_row($site, 'posts', "id = ? AND status = 'published'", [$id])['slug'] ?? '(not published)');
        $visitor = [];
        $page = bts_request($site, '/stream/' . $address . '/', $visitor);
        preg_match('/<time[^>]*datetime="(\d{4}-\d{2}-\d{2})/', $page['body'], $time);
        $shown[$slug] = [$address, $page['status'], in_array($time[1] ?? '', [$started[0], $clock('Y-m-d')], true) ? 'today' : ($time[1] ?? '')];
    }
    bts_check_same($shown, [
        'summer-fair' => ['harvest-supper', 200, 'today'],
        'garden-party-plans' => ['garden-party-plans', 200, '2024-04-02'],
        'old-news' => ['old-news', 200, '2024-03-05'],
    ], 'Given another title and text and published: the address, the answer, and the day the page shows');
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bms_set_setting('remote_posting_enabled', '1');
        $made = bms_api_create_token('Reader', ['stream:read'], null, (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn());
        bts_out((string)($made['plain_token'] ?? ''));
        PHP);
    $named = [];
    foreach (['/stream/harvest-supper/', '/', '/stream/', '/feed.xml', '/stream/feed.xml', '/sitemap.xml', '/api/v1/stream/posts'] as $path) {
        $visitor = [];
        $answer = bts_request($site, $path, $visitor, null, str_starts_with($path, '/api/') ? ['headers' => ['Authorization: Bearer ' . $token]] : []);
        // The read API's content_hash is a salted hash, new in every run, so
        // any digits can be in it.
        $body = preg_replace('/"content_hash"\s*:\s*"[^"]*"/', '"content_hash":""', $answer['body']);
        $named[$path] = $answer['status'] . (preg_match_all('/2031|summer.fair/i', (string)$body, $found) > 0 ? ': ' . implode(', ', array_unique($found[0])) : '');
    }
    bts_check_same($named, array_fill_keys(array_keys($named), '200'), 'Every page answers, and none names the coming time or the scheduled post\'s first title');
    bts_site_stop($site);
});

/** An export from Admin -> System -> Export, as its owner downloads it. */
function importers_export(string $site, array &$cookies, string $kind = 'markdown'): string
{
    $response = bts_request($site, '/admin/export.php', $cookies, ['csrf_token' => bts_token(bts_request($site, '/admin/export.php', $cookies)['body']), 'export_kind' => $kind], ['timeout' => 120]);
    for ($steps = 1; $response['status'] === 302 && $steps < 20; $steps++) {
        $response = bts_request($site, '/admin/export.php', $cookies, bts_form_fields(bts_request($site, '/admin/export.php', $cookies)['body'], 'name="export_action" value="continue"'), ['timeout' => 120]);
    }
    if (!str_starts_with($response['body'], 'PK')) {
        throw new RuntimeException('The export did not download (HTTP ' . $response['status'] . ').');
    }
    return $response['body'];
}

bts_section('Imported tags', static function () use ($source): void {
    $names = ['C++', 'C#', 'News', '日本', '東京', '🎉', '🎂', 'Café', 'Cafe'];
    $sorted = static function (array $tags): array {
        sort($tags, SORT_STRING);
        return $tags;
    };
    // The tags of each published post as the Remote API gives them: its slug => their names; and each name's slug.
    $read = static function (string $site) use ($sorted): array {
        $token = (string)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/api.php';
            bms_set_setting('remote_posting_enabled', '1');
            $made = bms_api_create_token('Reader', ['stream:read'], null, (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn());
            bts_out((string)($made['plain_token'] ?? ''));
            PHP);
        $visitor = [];
        $answer = bts_request($site, '/api/v1/stream/posts?per_page=100', $visitor, null, ['headers' => ['Authorization: Bearer ' . $token]]);
        $tags = $slugs = [];
        foreach ((array)(json_decode($answer['body'], true)['posts'] ?? []) as $post) {
            $tags[$post['slug']] = $sorted(array_column($post['tags'], 'name'));
            $slugs += array_column($post['tags'], 'slug', 'name');
        }
        ksort($tags);
        return ['tags' => $tags, 'slugs' => $slugs];
    };

    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $terms = '`' . bts_site($site)['prefix'] . 'terms`';
    // As earlier versions stored a tag without a Latin letter or digit: one row for each second it was saved in.
    bts_pdo()->exec("INSERT INTO {$terms} (term_type, name, slug, created_at, updated_at) VALUES ('tag', '大阪', 'untitled-20260101-000000', NOW(), NOW()), ('tag', '大阪', 'untitled-20260101-000001', NOW(), NOW())");
    $posts = $expected = [];
    foreach ($names as $number => $name) {
        $posts[] = ['slug' => 'one-' . $number, 'tags' => [$name]];
        $expected['one-' . $number] = [$name];
    }
    $posts[] = ['slug' => 'all', 'tags' => $names];
    $posts[] = ['slug' => 'lower', 'tags' => ['news', 'c++']];
    $posts[] = ['slug' => 'stored', 'tags' => ['大阪']];
    $expected += ['all' => $sorted($names), 'lower' => $sorted(['News', 'C++']), 'stored' => ['大阪']];
    importers_import($site, $owner, 'tags.json', 'application/json', (string)json_encode(['posts' => array_map(static fn(array $post): array => $post + ['title' => ucfirst($post['slug']), 'markdown' => 'Tagged.', 'date' => '2024-05-01T10:00:00Z', 'status' => 'published'], $posts)]));
    importers_import($site, $owner, 'tags.xml', 'text/xml', importers_wxr(array_map(static fn(int $number): array => ['id' => 80 + $number, 'title' => 'WordPress ' . $number, 'slug' => 'wordpress-' . $number, 'body' => 'Tagged.', 'pubDate' => 'Mon, 01 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-01 10:00:00', 'post_date_gmt' => '2024-04-01 10:00:00', 'status' => 'publish', 'tags' => [$names[$number]]], array_keys($names))));
    importers_import($site, $owner, 'tags.md', 'text/markdown', "---\ntitle: Markdown tags\nslug: markdown-tags\nstatus: published\ndate: 2024-06-01\ntags:\n  - \"C#\"\n  - \"東京\"\n  - \"🎂\"\n---\n\nTagged.\n");
    foreach ($names as $number => $name) {
        $expected['wordpress-' . $number] = [$name];
    }
    $expected['markdown-tags'] = $sorted(['C#', '東京', '🎂']);
    ksort($expected);
    $first = $read($site);
    bts_check_same($first['tags'], $expected, 'The tags of each imported post, as the Remote API gives them');
    $slugs = $made = [];
    foreach (['C++', 'C#', 'News', 'Café', 'Cafe', '日本', '🎉', '大阪'] as $name) {
        $slugs[$name] = $first['slugs'][$name] ?? '(none)';
        if (preg_match('/^term-[0-9a-f]{16}$/D', $slugs[$name]) === 1) {
            $made[$name] = $slugs[$name];
            $slugs[$name] = 'made from it';
        }
    }
    bts_check_same($slugs, ['C++' => 'c', 'C#' => 'c-2', 'News' => 'news', 'Café' => 'caf', 'Cafe' => 'cafe', '日本' => 'made from it', '🎉' => 'made from it', '大阪' => 'untitled-20260101-000000'], 'The slug of each of these names');
    $counts = array_count_values(bts_pdo()->query("SELECT name FROM {$terms} WHERE term_type = 'tag'")->fetchAll(PDO::FETCH_COLUMN));
    bts_check_same(array_filter($counts, static fn(int $count): bool => $count > 1), ['大阪' => 2], 'The names stored more than once: only the one that was before');

    // The export, and its import on another site.
    $export = importers_export($site, $owner);
    $path = bts_temp_file('tags', '.zip');
    file_put_contents($path, $export);
    $zip = new ZipArchive();
    bts_expect($zip->open($path) === true, 'The export opens');
    $written = [];
    for ($index = 0; $index < $zip->numFiles; $index++) {
        $name = (string)$zip->getNameIndex($index);
        if (preg_match('#^markdown/posts/published/(.+)\.md$#', $name, $match) === 1) {
            $found = (array)bts_run($site, 'bts_out(bms_parse_markdown_string($arguments[\'text\'])[\'tags\']);', ['text' => (string)$zip->getFromIndex($index)]);
            $written[$match[1]] = $sorted($found);
        }
    }
    $zip->close();
    ksort($written);
    bts_check_same($written, $expected, 'The tags of each post in the export');
    $other = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $otherOwner = bts_login($other);
    importers_import($other, $otherOwner, 'export.zip', 'application/zip', $export);
    $second = $read($other);
    bts_check_same($second['tags'], $expected, 'The tags of each post on the other site');
    bts_check_same([count($made), array_intersect_key(array_replace($made, $second['slugs']), $made)], [2, $made], 'The slugs made from a name, on that site too');
    bts_site_stop($other);

    // As an earlier import mixed tags up: two posts linked to another post's tag.
    $table = '`' . bts_site($site)['prefix'] . 'post_terms`';
    $id = static fn(string $slug): int => (int)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
    $japan = (int)bts_pdo()->query("SELECT id FROM {$terms} WHERE term_type = 'tag' AND name COLLATE utf8mb4_bin = '日本'")->fetchColumn();
    bts_pdo()->exec("UPDATE {$table} SET term_id = {$japan} WHERE is_primary = 0 AND post_id IN (" . $id('one-4') . ', ' . $id('one-6') . ')');
    $form = bts_form_fields(bts_request($site, '/admin/quick-edit.php?id=' . $id('one-4'), $owner)['body'], 'name="stream_title"');
    bts_request($site, '/admin/quick-edit.php?id=' . $id('one-4'), $owner, $form);
    $tags = $read($site)['tags'];
    bts_check_same([$tags['one-4'] ?? null, $tags['one-6'] ?? null], [['東京'], ['日本']], 'Of two posts an earlier import gave the tag of another post, the one Quick Edit saved has its own again, and the other one has');
    $form = bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id('one-6'), $owner)['body'], 'id="stream-editor-form"');
    bts_request($site, '/admin/edit.php?id=' . $id('one-6'), $owner, $form);
    bts_check_same($read($site)['tags']['one-6'] ?? null, ['🎂'], 'Once the full editor saved that one, it has');
    bts_site_stop($site);
});

bts_section('An imported post\'s tags in the full editor', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    // Each button of the editor: the status the post is imported or put in, what the button sends, and the post's status then.
    $buttons = [
        'save-draft' => ['draft', [], 'draft'],
        'draft-post-now' => ['draft', ['stream_submit_action' => 'publish'], 'published'],
        'draft-schedule' => ['draft', ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => '2031-05-05T10:00'], 'scheduled'],
        'update-post' => ['published', [], 'published'],
        'save-scheduled' => ['scheduled', [], 'scheduled'],
        'reschedule' => ['scheduled', ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => '2032-06-06T11:00'], 'scheduled'],
        'scheduled-post-now' => ['scheduled', ['stream_submit_action' => 'publish'], 'published'],
        'cancel-schedule' => ['scheduled', ['stream_submit_action' => 'draft'], 'draft'],
    ];
    $tags = ['Harbor, old', 'Tide: low'];
    foreach (['draft', 'published'] as $status) {
        $items = [];
        foreach ($buttons as $slug => [$from]) {
            if (($from === 'published') === ($status === 'published')) {
                $items[] = ['title' => ucfirst(str_replace('-', ' ', $slug)), 'slug' => $slug, 'markdown' => 'Imported.', 'date' => '2024-05-01T10:00:00Z', 'status' => $status, 'tags' => $tags];
            }
        }
        importers_import($site, $owner, $status . '.json', 'application/json', (string)json_encode(['posts' => $items]));
    }
    $id = static fn(string $slug): int => (int)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
    $save = static function (string $slug, array $change) use ($site, &$owner, $id): array {
        $path = '/admin/edit.php?id=' . $id($slug);
        $form = bts_form_fields(bts_request($site, $path, $owner)['body'], 'id="stream-editor-form"');
        bts_request($site, $path, $owner, array_replace($form, $change));
        return $form;
    };
    $stored = static function () use ($prefix): array {
        $found = [];
        foreach (bts_pdo()->query("SELECT p.slug, p.status, t.name FROM `{$prefix}posts` p LEFT JOIN `{$prefix}post_terms` pt ON pt.post_id = p.id LEFT JOIN `{$prefix}terms` t ON t.id = pt.term_id AND t.term_type = 'tag' WHERE pt.is_primary = 0 OR pt.post_id IS NULL OR t.id IS NULL ORDER BY p.slug, t.name")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $found[$row['slug']] ??= [$row['status'], []];
            if ($row['name'] !== null) {
                $found[$row['slug']][1][] = $row['name'];
            }
        }
        ksort($found);
        return $found;
    };
    foreach ($buttons as $slug => [$from]) {
        if ($from === 'scheduled') {
            // Scheduled in Admin's Quick Edit, which keeps the tags.
            $path = '/admin/quick-edit.php?id=' . $id($slug);
            $form = bts_form_fields(bts_request($site, $path, $owner)['body'], 'name="stream_title"');
            bts_request($site, $path, $owner, array_replace($form, ['stream_status' => 'scheduled', 'stream_scheduled_at' => '2031-05-05T10:00']));
        }
    }
    $before = $after = [];
    foreach ($buttons as $slug => [$from, , $to]) {
        $before[$slug] = [$from, $tags];
        $after[$slug] = [$to, $tags];
    }
    ksort($before);
    ksort($after);
    bts_check_same($stored(), $before, 'The imported posts, with their two tags');
    $form = bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id('update-post'), $owner)['body'], 'id="stream-editor-form"');
    $preview = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/preview.php';
        $_POST = $arguments['form'];
        $_SESSION['bms_user_id'] = 1;
        $post = bms_find_database_content_by_id((int)$arguments['id'], ['published']);
        bts_out(bms_parse_markdown_string(bms_build_markdown_from_request('published', 'update-post', $post))['tags']);
        PHP, ['form' => $form, 'id' => $id('update-post')]);
    bts_check_same($preview, $tags, 'The tags of the post Preview makes from the form');
    foreach ($buttons as $slug => [, $change]) {
        $save($slug, $change + ['body_markdown' => 'Edited with ' . $slug . '.']);
    }
    bts_check_same($stored(), $after, 'Each post\'s status and tags once its button has saved it');
    $edited = bts_pdo()->query("SELECT slug FROM `{$prefix}posts` WHERE content_body LIKE '%Edited with %' ORDER BY slug")->fetchAll(PDO::FETCH_COLUMN);
    bts_check_same($edited, array_keys($after), 'The posts that have their new text');

    // The Remote API lists published posts.
    $token = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/api.php';
        bms_set_setting('remote_posting_enabled', '1');
        $made = bms_api_create_token('Reader', ['stream:read'], null, (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn());
        bts_out((string)($made['plain_token'] ?? ''));
        PHP);
    $visitor = [];
    $named = [];
    foreach ((array)(json_decode(bts_request($site, '/api/v1/stream/posts?per_page=100', $visitor, null, ['headers' => ['Authorization: Bearer ' . $token]])['body'], true)['posts'] ?? []) as $post) {
        $named[$post['slug']] = array_column($post['tags'], 'name');
        sort($named[$post['slug']]);
    }
    ksort($named);
    bts_check_same($named, array_map(static fn(array $post): array => $post[1], array_filter($after, static fn(array $post): bool => $post[0] === 'published')), 'The tags the Remote API gives');

    foreach (['markdown', 'full', 'database'] as $kind) {
        $path = bts_temp_file('tags-' . $kind, '.zip');
        file_put_contents($path, importers_export($site, $owner, $kind));
        $zip = new ZipArchive();
        bts_expect($zip->open($path) === true, 'The ' . $kind . ' export opens');
        if ($kind !== 'database') {
            $written = [];
            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (preg_match('#^markdown/posts/[a-z]+/(.+)\.md$#', (string)$zip->getNameIndex($index), $match) === 1) {
                    $written[$match[1]] = (array)bts_run($site, 'bts_out(bms_parse_markdown_string($arguments[\'text\'])[\'tags\']);', ['text' => (string)$zip->getFromIndex($index)]);
                    sort($written[$match[1]]);
                }
            }
            ksort($written);
            bts_check_same($written, array_map(static fn(array $post): array => $post[1], $after), 'The tags in the Markdown files of the ' . $kind . ' export');
        }
        if ($kind !== 'markdown') {
            $sql = (string)$zip->getFromName('database/bonumark.sql');
            // The front matter of each post and of its revisions names both.
            $named = substr_count($sql, '\\"tags\\":[\\"Harbor, old\\",\\"Tide: low\\"]');
            bts_check($named >= count($buttons) && $named === substr_count($sql, '\\"tags\\":'), 'Each post in the database of the ' . $kind . ' export has both tags (' . $named . ' of ' . substr_count($sql, '\\"tags\\":') . ' lists of tags, revisions\' included)');
        }
        $zip->close();
    }

    // A save made before the upgrade took a post's tags; Restore Over Current
    // brings them back, with the text from then, and the editor then keeps them.
    $text = 'Written after the tags were gone.';
    bts_run($site, <<<'PHP'
        $post = bms_find_database_content_by_id((int)$arguments['id'], ['published']);
        bms_record_revision_from_page($post, 'published', (string)$post['filename'], null);
        $post['tags'] = $post['front_matter']['tags'] = [];
        $post['body'] = $arguments['text'];
        unset($post['raw']);
        bms_upsert_database_content($post, 'published', (string)$post['filename'], null);
        bts_out(true);
        PHP, ['id' => $id('update-post'), 'text' => $text]);
    $its = static fn(): array => [trim((string)bts_row($site, 'posts', 'slug = ?', ['update-post'])['content_body']), $stored()['update-post'][1]];
    bts_check_same($its(), [$text, []], 'A post whose tags an earlier save took: its text and tags');
    $revision = (int)bts_pdo()->query("SELECT MAX(id) FROM `{$prefix}revisions` WHERE post_id = " . $id('update-post'))->fetchColumn();
    $page = bts_request($site, '/admin/revisions.php?post_id=' . $id('update-post'), $owner)['body'];
    bts_request($site, '/admin/restore-revision.php', $owner, ['csrf_token' => bts_token($page), 'revision_id' => (string)$revision, 'restore_mode' => 'current']);
    bts_check_same($its(), ['Edited with update-post.', $tags], 'Once Restore Over Current put back the revision from before that save');
    $save('update-post', ['body_markdown' => $text]);
    bts_check_same($its(), [$text, $tags], 'Once its newer text is saved over that in the full editor');
    bts_site_stop($site);
});

bts_section('Import preview warnings', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $preview = importers_preview($site, $owner, 'warnings.xml', 'text/xml', importers_wxr([
        ['id' => 51, 'title' => 'Open post', 'slug' => 'open-post', 'body' => 'Open.', 'pubDate' => 'Mon, 01 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-01 10:00:00', 'post_date_gmt' => '2024-04-01 10:00:00', 'status' => 'publish'],
        ['id' => 52, 'title' => 'Members post', 'slug' => 'members-post', 'body' => 'Members.', 'pubDate' => 'Tue, 02 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-02 10:00:00', 'post_date_gmt' => '2024-04-02 10:00:00', 'status' => 'publish', 'password' => 'secret'],
        ['id' => 53, 'title' => 'Private post', 'slug' => 'private-post', 'body' => 'Private.', 'pubDate' => 'Wed, 03 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-03 10:00:00', 'post_date_gmt' => '2024-04-03 10:00:00', 'status' => 'private'],
    ]));
    // The Admin stylesheet draws a flash notice, not a bare notice: the box
    // must be one, with each warning in its own paragraph.
    $found = preg_match('#<div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Importer warnings</strong>((?:<p>[^<]*</p>)+)</div></div></div>#', $preview['body'], $box) === 1;
    preg_match_all('#<p>([^<]*)</p>#', (string)($box[1] ?? ''), $paragraphs);
    $messages = array_map(static fn(string $p): string => html_entity_decode($p, ENT_QUOTES, 'UTF-8'), $paragraphs[1]);
    $password = array_values(array_filter($messages, static fn(string $m): bool => str_starts_with($m, '1 WordPress post(s) have a password.')));
    $status = array_values(array_filter($messages, static fn(string $m): bool => str_starts_with($m, '1 WordPress post(s) are not public in WordPress (1 private)')));
    bts_check($found, 'The preview shows its warnings in the Admin warning notice');
    bts_check(count($messages) >= 3 && count($password) === 1 && count($status) === 1, 'Each warning has its own paragraph, the password and status warnings included (' . count($messages) . ' paragraphs)');
    $css = (string)@file_get_contents(bts_site($site)['root'] . '/assets/admin-shell.css');
    bts_check(preg_match('#body\.bonumark-admin \.flash\.notice\.warning\s*\{[^}]*border-left-color:\s*var\(--admin-warning\)#', $css) === 1 && preg_match('#body\.bonumark-admin \.flash\.notice\s*\{[^}]*background:\s*var\(--admin-surface-2\)#', $css) === 1,
        'The Admin stylesheet draws that notice with the --admin-* tokens');
    bts_site_stop($site);
});

bts_section('A WordPress post too large to read', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    // About 1.2 MB of text: past what PHP's default pcre.backtrack_limit lets
    // the importer read from one field.
    $long = str_repeat('A long paragraph about the archive. ', 34000);
    $preview = importers_preview($site, $owner, 'long.xml', 'text/xml', importers_wxr([
        ['id' => 61, 'title' => 'Before the long post', 'slug' => 'before-long', 'body' => 'Before.', 'pubDate' => 'Mon, 01 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-01 10:00:00', 'post_date_gmt' => '2024-04-01 10:00:00', 'status' => 'publish'],
        ['id' => 62, 'title' => 'The very long post', 'slug' => 'very-long', 'body' => $long, 'pubDate' => 'Tue, 02 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-02 10:00:00', 'post_date_gmt' => '2024-04-02 10:00:00', 'status' => 'publish'],
        ['id' => 63, 'title' => 'After the long post', 'slug' => 'after-long', 'body' => 'After.', 'pubDate' => 'Wed, 03 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-03 10:00:00', 'post_date_gmt' => '2024-04-03 10:00:00', 'status' => 'publish'],
    ]));
    preg_match_all('#<p>([^<]*)</p>#', (string)(preg_match('#<strong>Importer warnings</strong>(.*?)</div>#s', $preview['body'], $box) === 1 ? $box[1] : ''), $paragraphs);
    $messages = array_map(static fn(string $p): string => html_entity_decode($p, ENT_QUOTES, 'UTF-8'), $paragraphs[1]);
    $skipped = array_values(array_filter($messages, static fn(string $m): bool => str_starts_with($m, 'Skipped WordPress post 2')));
    fwrite(STDOUT, '  ' . ($skipped[0] ?? 'No warning names post 2.') . "\n");
    bts_check(count($skipped) === 1 && preg_match('#^Skipped WordPress post 2, "The very long post", because it is too large to read \(1\.\d MB\)\.$#', $skipped[0]) === 1, 'The preview says the post is too large to read, and names it');
    bts_check(!str_contains(implode(' ', $messages), 'no importable body'), 'The warning does not say the post had no body');
    bts_check(preg_match('#Review 2 prepared item\(s\)#', $preview['body']) === 1, 'The posts before and after it are prepared');
    bts_site_stop($site);
});

/** The slug and status of every Stream Post, by slug. @return list<array{slug:string,status:string}> */
function importers_statuses(string $site): array
{
    return bts_pdo()->query('SELECT slug, status FROM `' . bts_site($site)['prefix'] . "posts` WHERE post_type = 'stream' ORDER BY slug")->fetchAll(PDO::FETCH_ASSOC);
}

/** The stored body of each post with these slugs, without the new line stored before and after it. @return array<string,string> */
function importers_bodies(string $site, array $slugs): array
{
    $stmt = bts_pdo()->prepare('SELECT slug, content_body FROM `' . bts_site($site)['prefix'] . 'posts` WHERE slug IN (' . implode(', ', array_fill(0, count($slugs), '?')) . ')');
    $stmt->execute($slugs);
    return array_map(static fn(string $body): string => trim($body, "\n"), array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'content_body', 'slug'));
}

bts_section('Generic JSON bodies (Work 59F, L50)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $markdown = "Rust's `Vec<T>` holds a list. Vec<T> and Option<Box<T>> are generic, and I <3 this.\n\n- One\n- Two";
    $text = 'Plain text: Vec<T> & Option<Box<T>>, a<b then, and I <3 this.';
    $html = '<p>First paragraph</p><p>Line one<br>line two</p><ul><li>Item one</li><li>Item two<ul><li>Nested item</li></ul></li></ul><ol start="3"><li>Third</li><li>Fourth</li></ol><p>Last paragraph</p>';
    $blocks = "First paragraph\n\nLine one  \nline two\n\n- Item one\n- Item two\n  - Nested item\n\n3. Third\n4. Fourth\n\nLast paragraph";
    importers_import($site, $owner, 'bodies.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'JSON markdown field', 'slug' => 'json-markdown-field', 'markdown' => $markdown, 'date' => '2024-05-01T10:00:00Z', 'status' => 'published'],
        ['title' => 'JSON text field', 'slug' => 'json-text-field', 'text' => $text, 'date' => '2024-05-02T10:00:00Z', 'status' => 'published'],
        ['title' => 'JSON HTML body', 'slug' => 'json-html-body', 'body' => $html, 'date' => '2024-05-03T10:00:00Z', 'status' => 'published'],
    ]]));
    $bodies = importers_bodies($site, ['json-markdown-field', 'json-text-field', 'json-html-body']);
    foreach ([['json-markdown-field', $markdown, 'The markdown field is stored as written'], ['json-text-field', $text, 'The text field is stored as written'], ['json-html-body', $blocks, 'The HTML body is stored as Markdown blocks']] as [$slug, $expected, $what]) {
        $stored = $bodies[$slug] ?? null;
        bts_check($stored === $expected, $what . ': ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));
    }

    $visitor = [];
    $pages = [];
    foreach (['json-markdown-field', 'json-text-field', 'json-html-body'] as $slug) {
        $response = bts_request($site, '/stream/' . $slug . '/', $visitor);
        $pages[$slug] = $response['status'] === 200 ? (string)$response['body'] : '';
    }
    foreach ([
        ['json-markdown-field', '<code>Vec&lt;T&gt;</code>', 'the code span <code>Vec<T></code>'],
        ['json-markdown-field', 'Vec&lt;T&gt; and Option&lt;Box&lt;T&gt;&gt; are generic, and I &lt;3 this.', 'Vec<T>, Option<Box<T>>, and "I <3 this" as written'],
        ['json-markdown-field', '<ul><li>One</li><li>Two</li></ul>', 'its Markdown list'],
        ['json-text-field', 'Plain text: Vec&lt;T&gt; &amp; Option&lt;Box&lt;T&gt;&gt;, a&lt;b then, and I &lt;3 this.', 'the text as written'],
        ['json-html-body', '<p>First paragraph</p>', 'the first paragraph on its own'],
        ['json-html-body', "<p>Line one<br>\nline two</p>", 'the paragraph with its line break, apart from the others'],
        ['json-html-body', '<ul><li>Item one</li><li>Item two<ul><li>Nested item</li></ul></li></ul>', 'the list, with its nested list'],
        ['json-html-body', '<ol start="3"><li>Third</li><li>Fourth</li></ol>', 'the numbered list, starting at 3'],
        ['json-html-body', '<p>Last paragraph</p>', 'the last paragraph on its own'],
    ] as [$slug, $needle, $what]) {
        bts_check(str_contains($pages[$slug], $needle), 'The public page of ' . $slug . ' shows ' . $what . ': ' . $needle);
    }
    bts_site_stop($site);
});

bts_section('WordPress lists, tables, and definition lists (Work 59F, L51)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $structured = '<p>Before the lists.</p>'
        . '<ul><li>Fruit<ul><li>Apple</li><li>Pear<ol><li>Conference</li><li>Comice</li></ol></li></ul></li><li>Bread</li></ul>'
        . '<ol start="3"><li>Third step</li><li>Fourth step</li></ol>'
        . '<table><thead><tr><th>Name</th><th>Amount</th></tr></thead><tbody><tr><td>Flour</td><td>500 g</td></tr><tr><td>Water</td><td>350 g</td></tr></tbody></table>'
        . '<dl><dt>Levain</dt><dd>A starter of flour and water.</dd><dt>Autolyse</dt><dd>Resting flour and water before salt.</dd></dl>'
        . '<p>After the definitions.</p>';
    $structuredMarkdown = "Before the lists.\n\n- Fruit\n  - Apple\n  - Pear\n    1. Conference\n    2. Comice\n- Bread\n\n3. Third step\n4. Fourth step\n\n"
        . "| Name | Amount |\n| --- | --- |\n| Flour | 500 g |\n| Water | 350 g |\n\n"
        . "**Levain**\n\nA starter of flour and water.\n\n**Autolyse**\n\nResting flour and water before salt.\n\nAfter the definitions.";
    $unmapped = '<table><caption>Prices</caption><tr><th colspan="2">Item and size</th><th>Price</th></tr><tr><td rowspan="2">Coffee</td><td>Small</td><td>$2</td></tr><tr><td>Large</td><td>$3</td></tr></table>'
        . '<table><tr><td><p>First paragraph in a cell</p><p>Second paragraph</p></td><td><ul><li>Cell item one</li><li>Cell item two</li></ul></td></tr><tr><td>Line one<br>line two</td><td>Plain cell</td></tr></table>'
        . '<table><tr><th>Expression</th><th>Meaning</th></tr><tr><td>a | b</td><td>a or b</td></tr></table>'
        . '<dl><dt>Outer term</dt><dd>Outer definition<dl><dt>Inner term</dt><dd>Inner definition</dd></dl></dd></dl>';
    $unmappedMarkdown = "Prices\n\n| Item and size |  | Price |\n| --- | --- | --- |\n| Coffee | Small | $2 |\n|  | Large | $3 |\n\n"
        . "| First paragraph in a cell Second paragraph | Cell item one Cell item two |\n| --- | --- |\n| Line one line two | Plain cell |\n\n"
        . "Expression | Meaning\n\na | b | a or b\n\n"
        . "**Outer term**\n\nOuter definition\n\n**Inner term**\n\nInner definition";
    importers_import($site, $owner, 'structures.xml', 'text/xml', importers_wxr([
        ['id' => 71, 'title' => 'Structured post', 'slug' => 'structured-post', 'html' => $structured, 'pubDate' => 'Mon, 01 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-01 10:00:00', 'post_date_gmt' => '2024-04-01 10:00:00', 'status' => 'publish'],
        ['id' => 72, 'title' => 'Unmapped post', 'slug' => 'unmapped-post', 'html' => $unmapped, 'pubDate' => 'Tue, 02 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-02 10:00:00', 'post_date_gmt' => '2024-04-02 10:00:00', 'status' => 'publish'],
    ]));
    $bodies = importers_bodies($site, ['structured-post', 'unmapped-post']);
    foreach ([['structured-post', $structuredMarkdown, 'A nested list, a list starting at 3, a table, and a definition list are stored as Markdown with that structure'], ['unmapped-post', $unmappedMarkdown, 'Spanning cells, blocks and a line break in cells, a "|" in a cell, and a nested definition list are stored with all their text']] as [$slug, $expected, $what]) {
        $stored = $bodies[$slug] ?? null;
        bts_check($stored === $expected, $what . ': ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));
    }

    $visitor = [];
    $pages = [];
    foreach (['structured-post', 'unmapped-post'] as $slug) {
        $response = bts_request($site, '/stream/' . $slug . '/', $visitor);
        $pages[$slug] = $response['status'] === 200 ? (string)$response['body'] : '';
    }
    foreach ([
        ['structured-post', '<ul><li>Fruit<ul><li>Apple</li><li>Pear<ol><li>Conference</li><li>Comice</li></ol></li></ul></li><li>Bread</li></ul>', 'the list nested in a list item, and the numbered list nested in that'],
        ['structured-post', '<ol start="3"><li>Third step</li><li>Fourth step</li></ol>', 'the numbered list starting at 3'],
        ['structured-post', '<table><thead><tr><th>Name</th><th>Amount</th></tr></thead><tbody><tr><td>Flour</td><td>500 g</td></tr><tr><td>Water</td><td>350 g</td></tr></tbody></table>', 'the table'],
        ['structured-post', '<p><strong>Levain</strong></p>' . "\n" . '<p>A starter of flour and water.</p>' . "\n" . '<p><strong>Autolyse</strong></p>' . "\n" . '<p>Resting flour and water before salt.</p>', 'each term in bold, followed by its definition'],
        ['unmapped-post', '<p>Prices</p>', 'the caption above the table'],
        ['unmapped-post', '<thead><tr><th>Item and size</th><th></th><th>Price</th></tr></thead><tbody><tr><td>Coffee</td><td>Small</td><td>$2</td></tr><tr><td></td><td>Large</td><td>$3</td></tr></tbody>', 'spanning cells with their text in their first column and row'],
        ['unmapped-post', '<thead><tr><th>First paragraph in a cell Second paragraph</th><th>Cell item one Cell item two</th></tr></thead><tbody><tr><td>Line one line two</td><td>Plain cell</td></tr></tbody>', 'the paragraphs, list, and line break in cells as one line each'],
        ['unmapped-post', '<p>Expression | Meaning</p>' . "\n" . '<p>a | b | a or b</p>', 'the table with "|" in a cell as a paragraph a row'],
        ['unmapped-post', '<p><strong>Outer term</strong></p>' . "\n" . '<p>Outer definition</p>' . "\n" . '<p><strong>Inner term</strong></p>' . "\n" . '<p>Inner definition</p>', 'the definition list in a definition after it'],
    ] as [$slug, $needle, $what]) {
        bts_check(str_contains($pages[$slug], $needle), 'The public page of ' . $slug . ' shows ' . $what . ': ' . $needle);
    }
    bts_site_stop($site);
});

bts_section('WordPress text after a "<" (Work 59F, L60)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $blockEditor = "<!-- wp:heading -->\n<h2 class=\"wp-block-heading\">I &lt;3 this</h2>\n<!-- /wp:heading -->\n\n"
        . "<!-- wp:paragraph -->\n<p>Typed I &lt;3 this, raw I <3 this, and <a href=\"https://example.com/linked\">I &lt;3 links</a> too.</p>\n<!-- /wp:paragraph -->\n\n"
        . "<!-- wp:heading {\"level\":3} -->\n<h3 class=\"wp-block-heading\">Vec&lt;T&gt; in Rust</h3>\n<!-- /wp:heading -->\n\n"
        . "<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://example.com/block-heart.jpg\" alt=\"I &lt;3 images\"/></figure>\n<!-- /wp:image -->\n\n"
        . "<!-- wp:paragraph -->\n<p>Block after.</p>\n<!-- /wp:paragraph -->";
    // slug => [WordPress HTML, the Markdown it should store, what it holds]
    $cases = [
        'heart-heading' => ['<h2>I &lt;3 this</h2><p>after</p>', "## I <3 this\n\nafter", 'A heading "I &lt;3 this" and the paragraph after it'],
        // A classic-editor post as WordPress stores it: paragraphs a blank line apart, without <p>.
        'heart-classic' => ["I <3 this, raw.\n\nTyped Vec&lt;T&gt; in text.\n\n<h3>Vec&lt;T&gt; and Option&lt;Box&lt;T&gt;&gt;</h3>\nClassic after.\n\nLast line.", "I <3 this, raw.\n\nTyped Vec<T> in text.\n\n### Vec<T> and Option<Box<T>>\n\nClassic after.\n\nLast line.", 'A raw "<3" and a typed "Vec&lt;T&gt;" in paragraphs, a heading "Vec&lt;T&gt;", and the paragraphs after them'],
        'heart-link' => ['<p>See <a href="https://example.com/heart">I &lt;3 this</a> today.</p><p>after</p>', "See [I <3 this](https://example.com/heart) today.\n\nafter", 'A link labeled "I &lt;3 this" and the paragraph after it'],
        'heart-image' => ['<p><img src="https://example.com/heart.jpg" alt="I &lt;3 this"></p><p>after</p>', "![I <3 this](https://example.com/heart.jpg)\n\nafter", 'An image with the alt text "I &lt;3 this" and the paragraph after it'],
        'heart-block-editor' => [$blockEditor, "## I <3 this\n\nTyped I <3 this, raw I <3 this, and [I <3 links](https://example.com/linked) too.\n\n### Vec<T> in Rust\n\n![I <3 images](https://example.com/block-heart.jpg)\n\nBlock after.", 'A block-editor post with each of these'],
    ];
    $posts = [];
    $id = 80;
    foreach ($cases as $slug => [$html]) {
        $id++;
        $day = sprintf('%02d', $id - 79);
        $posts[] = ['id' => $id, 'title' => 'Post ' . $slug, 'slug' => $slug, 'html' => $html, 'excerpt' => $slug === 'heart-classic' ? 'I <3 excerpts, raw.' : '', 'pubDate' => 'Mon, ' . $day . ' Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-' . $day . ' 10:00:00', 'post_date_gmt' => '2024-04-' . $day . ' 10:00:00', 'status' => 'publish'];
    }
    importers_import($site, $owner, 'hearts.xml', 'text/xml', importers_wxr($posts));
    $bodies = importers_bodies($site, array_keys($cases));
    foreach ($cases as $slug => [, $expected, $what]) {
        $stored = $bodies[$slug] ?? null;
        bts_check($stored === $expected, $what . ' are stored in full: ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));
    }
    $stmt = bts_pdo()->prepare('SELECT description FROM `' . bts_site($site)['prefix'] . 'posts` WHERE slug = ?');
    $stmt->execute(['heart-classic']);
    $description = $stmt->fetchColumn();
    bts_check($description === 'I <3 excerpts, raw.', 'An excerpt with a raw "<3" is stored as the description in full: "I <3 excerpts, raw."' . ($description === 'I <3 excerpts, raw.' ? '' : ' (stored ' . bts_show($description) . ')'));

    $visitor = [];
    $pages = [];
    foreach (array_keys($cases) as $slug) {
        $response = bts_request($site, '/stream/' . $slug . '/', $visitor);
        $pages[$slug] = $response['status'] === 200 ? (string)$response['body'] : '';
    }
    foreach ([
        ['heart-heading', 'I &lt;3 this</h2>', 'the heading'],
        ['heart-heading', '<p>after</p>', 'the paragraph after the heading'],
        ['heart-classic', '<p>I &lt;3 this, raw.</p>', 'the raw "<3" paragraph'],
        ['heart-classic', '<p>Typed Vec&lt;T&gt; in text.</p>', 'the typed "Vec<T>" paragraph'],
        ['heart-classic', 'Vec&lt;T&gt; and Option&lt;Box&lt;T&gt;&gt;</h3>', 'the heading "Vec<T>"'],
        ['heart-classic', '<p>Classic after.</p>', 'the paragraph after the heading'],
        ['heart-classic', '<p>Last line.</p>', 'the last paragraph'],
        ['heart-link', '<a href="https://example.com/heart"', 'the link'],
        ['heart-link', '>I &lt;3 this</a> today.</p>', 'the link\'s label and the text after it'],
        ['heart-image', 'src="https://example.com/heart.jpg"', 'the image'],
        ['heart-image', '<p>after</p>', 'the paragraph after the image'],
        ['heart-block-editor', 'I &lt;3 this</h2>', 'the heading'],
        ['heart-block-editor', 'Typed I &lt;3 this, raw I &lt;3 this, and <a href="https://example.com/linked"', 'the paragraph'],
        ['heart-block-editor', '>I &lt;3 links</a> too.</p>', 'the link\'s label and the text after it'],
        ['heart-block-editor', 'Vec&lt;T&gt; in Rust</h3>', 'the heading "Vec<T>"'],
        ['heart-block-editor', 'src="https://example.com/block-heart.jpg"', 'the image'],
        ['heart-block-editor', '<p>Block after.</p>', 'the last paragraph'],
    ] as [$slug, $needle, $what]) {
        bts_check(str_contains($pages[$slug], $needle), 'The public page of ' . $slug . ' shows ' . $what . ': ' . $needle);
    }
    bts_site_stop($site);
});

bts_section('Generic JSON links and images (Work 59F, L61)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $blocks = '<p>See <a href="https://example.com/heart" title="A heart">I &lt;3 this</a> and <a href="https://en.wikipedia.org/wiki/Rust_(programming_language)">Rust</a>.</p>'
        . '<p><img src="https://example.com/photo.jpg" alt="A photo"></p>'
        . '<p><a href="https://example.com/gallery"><img src="https://example.com/thumb.jpg" alt="Thumbnail"></a></p>'
        . '<p><a href="mailto:owner@example.com">Write to me</a>, or <a href="/about/">read about me</a>.</p>'
        . '<p><a href="javascript:alert(1)">Not a link</a>, <a href="../up/">not one either</a>, and <img src="data:image/png;base64,AAAA" alt="Inline data">no image.</p>'
        . '<ul><li><a href="https://example.com/item">Linked item</a></li></ul>'
        . '<table><tr><th>Site</th><th>Address</th></tr><tr><td>Example</td><td><a href="https://example.com/">example.com</a></td></tr></table>';
    $blocksMarkdown = "See [I <3 this](https://example.com/heart \"A heart\") and [Rust](https://en.wikipedia.org/wiki/Rust_%28programming_language%29).\n\n"
        . "![A photo](https://example.com/photo.jpg)\n\n"
        . "[![Thumbnail](https://example.com/thumb.jpg)](https://example.com/gallery)\n\n"
        . "[Write to me](mailto:owner@example.com), or [read about me](/about/).\n\n"
        . "Not a link, not one either, and no image.\n\n"
        . "- [Linked item](https://example.com/item)\n\n"
        . "| Site | Address |\n| --- | --- |\n| Example | [example.com](https://example.com/) |";
    $inline = 'Read <a href="https://example.com/post">my post</a>, see <img src="https://example.com/inline.png" alt="Inline image">, and <a href="https://example.com/big"><img src="https://example.com/small.png" alt="Small"></a>.';
    $inlineMarkdown = 'Read [my post](https://example.com/post), see ![Inline image](https://example.com/inline.png), and [![Small](https://example.com/small.png)](https://example.com/big).';
    importers_import($site, $owner, 'links.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'JSON links in blocks', 'slug' => 'json-links-blocks', 'body' => $blocks, 'date' => '2024-05-04T10:00:00Z', 'status' => 'published'],
        ['title' => 'JSON links inline', 'slug' => 'json-links-inline', 'content' => $inline, 'date' => '2024-05-05T10:00:00Z', 'status' => 'published'],
    ]]));
    $bodies = importers_bodies($site, ['json-links-blocks', 'json-links-inline']);
    foreach ([['json-links-blocks', $blocksMarkdown, 'An HTML body in blocks keeps its links and images as Markdown'], ['json-links-inline', $inlineMarkdown, 'An HTML body with inline tags keeps its links and images as Markdown']] as [$slug, $expected, $what]) {
        $stored = $bodies[$slug] ?? null;
        bts_check($stored === $expected, $what . ': ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));
    }

    $visitor = [];
    $pages = [];
    foreach (['json-links-blocks', 'json-links-inline'] as $slug) {
        $response = bts_request($site, '/stream/' . $slug . '/', $visitor);
        $pages[$slug] = $response['status'] === 200 ? (string)$response['body'] : '';
    }
    foreach ([
        ['json-links-blocks', '<a href="https://example.com/heart" title="A heart">I &lt;3 this</a>', 'the link with its title'],
        ['json-links-blocks', '<a href="https://en.wikipedia.org/wiki/Rust_%28programming_language%29">Rust</a>', 'the link whose address has parentheses'],
        ['json-links-blocks', '<img src="https://example.com/photo.jpg" alt="A photo"', 'the image'],
        ['json-links-blocks', '<a href="https://example.com/gallery"><img src="https://example.com/thumb.jpg" alt="Thumbnail"', 'the linked image'],
        ['json-links-blocks', '<a href="mailto:owner@example.com">Write to me</a>, or <a href="/about/">read about me</a>.', 'the mailto: and relative links'],
        ['json-links-blocks', '<p>Not a link, not one either, and no image.</p>', 'the text of the links it does not link, without the data: image'],
        ['json-links-blocks', '<li><a href="https://example.com/item">Linked item</a></li>', 'the link in a list item'],
        ['json-links-blocks', '<td><a href="https://example.com/">example.com</a></td>', 'the link in a table cell'],
        ['json-links-inline', 'Read <a href="https://example.com/post">my post</a>, see <img src="https://example.com/inline.png" alt="Inline image"', 'the link and image'],
        ['json-links-inline', '<a href="https://example.com/big"><img src="https://example.com/small.png" alt="Small"', 'the linked image'],
    ] as [$slug, $needle, $what]) {
        bts_check(str_contains($pages[$slug], $needle), 'The public page of ' . $slug . ' shows ' . $what . ': ' . $needle);
    }
    bts_check(!str_contains($pages['json-links-blocks'], 'javascript:') && !str_contains($pages['json-links-blocks'], 'data:image'), 'The public page of json-links-blocks has no javascript: link or data: image');
    bts_site_stop($site);
});

bts_section('Generic JSON quotes, code blocks, and rules (Work 59F, L62)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $html = '<p>Before the quote.</p>'
        . '<blockquote><p>First quoted paragraph.</p><p>Second quoted paragraph.</p><blockquote><p>A quote in the quote.</p></blockquote></blockquote>'
        . "<pre><code class=\"language-php\">function heart(): string\n{\n    if (\$a &lt; 3) {\n\treturn 'I &lt;3 this';\n    }\n}\n</code></pre>"
        . '<hr>'
        . "<pre>\n  Two  spaces\n\tand a tab\n</pre>"
        . '<pre><code class="language-c++">int main() {}</code></pre>'
        . "<pre>Fence\n```\ninside</pre>"
        . '<ul><li>Item with <blockquote>a quote</blockquote> and <pre>code   here</pre></li></ul>'
        . '<p>After.</p>';
    $markdown = "Before the quote.\n\n> First quoted paragraph.\n>\n> Second quoted paragraph.\n>\n> > A quote in the quote.\n\n"
        . "```php\nfunction heart(): string\n{\n    if (\$a < 3) {\n\treturn 'I <3 this';\n    }\n}\n```\n\n---\n\n"
        . "```\n  Two  spaces\n\tand a tab\n```\n\n```\nint main() {}\n```\n\n```\nFence\n```\n```\ninside\n```\n\n"
        . "- Item with a quote and code here\n\nAfter.";
    importers_import($site, $owner, 'quotes.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'JSON quotes and code', 'slug' => 'json-quotes-code', 'body' => $html, 'date' => '2024-05-06T10:00:00Z', 'status' => 'published'],
    ]]));
    $stored = importers_bodies($site, ['json-quotes-code'])['json-quotes-code'] ?? null;
    bts_check($stored === $markdown, 'Quotes, code blocks, and a rule are stored as Markdown: ' . bts_show($markdown) . ($stored === $markdown ? '' : ' (stored ' . bts_show($stored) . ')'));

    $visitor = [];
    $response = bts_request($site, '/stream/json-quotes-code/', $visitor);
    $page = $response['status'] === 200 ? (string)$response['body'] : '';
    foreach ([
        ['<blockquote><p>First quoted paragraph.</p>' . "\n" . '<p>Second quoted paragraph.</p>' . "\n" . '<blockquote><p>A quote in the quote.</p></blockquote></blockquote>', 'the quote, with its two paragraphs and the quote in it'],
        ['<pre><code class="language-php">function heart(): string' . "\n{\n    if (\$a &lt; 3) {\n\treturn 'I &lt;3 this';\n    }\n}" . '</code></pre>', 'the PHP code block with its spaces, tab, and lines'],
        ['<hr>', 'the rule'],
        ['<pre><code>  Two  spaces' . "\n\t" . 'and a tab</code></pre>', 'the code block with no language, with its spaces and tab'],
        ['<pre><code>int main() {}</code></pre>', 'the C++ code block, without a language the renderer cannot read'],
        ['<pre><code>Fence</code></pre>' . "\n" . '<pre><code>inside</code></pre>', 'the code block with a line of ```, as two code blocks'],
        ['<li>Item with a quote and code here</li>', 'the list item with its quote and code block on one line'],
        ['<p>After.</p>', 'the paragraph after them'],
    ] as [$needle, $what]) {
        bts_check(str_contains($page, $needle), 'The public page shows ' . $what . ': ' . bts_show($needle));
    }
    bts_site_stop($site);
});

bts_section('Line breaks in imports (Work 65A)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    // [slug, HTML, the Markdown stored, the HTML each paragraph is shown as].
    $wordpress = [
        ['wp-break', '<p>Line one<br>line two<br />line three<br class="x">line four</p>', "Line one  \nline two  \nline three  \nline four", ["<p>Line one<br>\nline two<br>\nline three<br>\nline four</p>"]],
        ['wp-break-newline', "Classic line<br />\nnext line\n\nNext paragraph", "Classic line  \nnext line\n\nNext paragraph", ["<p>Classic line<br>\nnext line</p>", '<p>Next paragraph</p>']],
        ['wp-break-double', '<p>Before<br><br>after</p>', "Before\n\nafter", ['<p>Before</p>', '<p>after</p>']],
        ['wp-break-ends', '<p><br>Start and end<br></p><p>Before a list<br></p><ul><li>Item<br>one</li></ul>', "Start and end\n\nBefore a list\n\n- Item one", ['<p>Start and end</p>', '<p>Before a list</p>', '<ul><li>Item one</li></ul>']],
        ['wp-break-inline', '<h2>Head<br>line</h2><p><a href="https://example.com/">Link<br>label</a> then<br>more</p>', "## Head line\n\n[Link label](https://example.com/) then  \nmore", ['<h2 id="head-line">Head line</h2>', "<p><a href=\"https://example.com/\">Link label</a> then<br>\nmore</p>"]],
    ];
    $json = [
        ['json-break-inline', "Inline one<br>inline two<br/>\ninline three", "Inline one  \ninline two  \ninline three", ["<p>Inline one<br>\ninline two<br>\ninline three</p>"]],
        ['json-break-blocks', '<p>Block one<br>block two</p><blockquote><p>Quoted<br>lines</p></blockquote><table><tr><td>Cell<br>one</td><td>B</td></tr></table>', "Block one  \nblock two\n\n> Quoted  \n> lines\n\n| Cell one | B |\n| --- | --- |", ["<p>Block one<br>\nblock two</p>", "<blockquote><p>Quoted<br>\nlines</p></blockquote>", '<th>Cell one</th><th>B</th>']],
        ['json-break-link', '<a href="https://example.com/">Link<br>text</a> and<br>more', "[Link text](https://example.com/) and  \nmore", ["<p><a href=\"https://example.com/\">Link text</a> and<br>\nmore</p>"]],
    ];
    $posts = [];
    foreach ($wordpress as $index => [$slug, $html]) {
        $posts[] = ['id' => 81 + $index, 'title' => 'Break ' . $index, 'slug' => $slug, 'html' => $html, 'pubDate' => 'Mon, 01 Apr 2024 10:00:00 +0000', 'post_date' => '2024-04-01 10:00:00', 'post_date_gmt' => '2024-04-01 10:00:00', 'status' => 'publish'];
    }
    importers_import($site, $owner, 'breaks.xml', 'text/xml', importers_wxr($posts));
    $records = [];
    foreach ($json as $index => [$slug, $html]) {
        $records[] = ['title' => 'JSON break ' . $index, 'slug' => $slug, 'body' => $html, 'date' => '2024-05-01T10:00:00Z', 'status' => 'published'];
    }
    importers_import($site, $owner, 'breaks.json', 'application/json', (string)json_encode(['posts' => $records]));

    $cases = array_merge($wordpress, $json);
    $bodies = importers_bodies($site, array_column($cases, 0));
    $visitor = [];
    foreach ($cases as [$slug, $html, $markdown, $shown]) {
        $stored = $bodies[$slug] ?? null;
        bts_check($stored === $markdown, $slug . ': ' . bts_show($html) . ' is stored as ' . bts_show($markdown) . ($stored === $markdown ? '' : ' (stored ' . bts_show($stored) . ')'));
        $response = bts_request($site, '/stream/' . $slug . '/', $visitor);
        $page = $response['status'] === 200 ? (string)$response['body'] : '';
        foreach ($shown as $needle) {
            bts_check(str_contains($page, $needle), 'The public page of ' . $slug . ' shows ' . bts_show($needle));
        }
    }
    bts_site_stop($site);
});

bts_section('Linked images (Work 65A)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $root = bts_site($site)['root'];
    // The one download double, in the temporary application only: each
    // remote image is a 640 by 480 PNG, named as its address names it.
    $image = imagecreatetruecolor(640, 480);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
    imagepng($image, $root . '/_bonumark_stream/import-download-double.png');
    $path = $root . '/_bonumark_stream/app/import-media.php';
    $code = (string)file_get_contents($path);
    $download = '$download = bms_import_download_remote_image($href);';
    if (substr_count($code, $download) !== 1) {
        throw new RuntimeException('Cannot instrument the remote image download.');
    }
    file_put_contents($path, str_replace($download, '$download = (static function (string $url): array { $copy = (string)tempnam(sys_get_temp_dir(), \'bms-import-double-\'); copy(dirname(__DIR__) . \'/import-download-double.png\', $copy); return [\'path\' => $copy, \'mime\' => \'image/png\', \'size\' => (int)filesize($copy), \'filename\' => basename((string)parse_url($url, PHP_URL_PATH))]; })($href);', $code));
    $owner = bts_login($site);

    // A linked image and an image, imported with each media choice, after a
    // lead image, which the public page loads first.
    $html = '<p><img src="https://remote.example/lead-{n}.png" alt="Lead"></p>'
        . '<p>Before <a href="https://example.com/gallery" title="Gallery"><img src="https://remote.example/linked-{n}.png" alt="Linked harbor" title="Dusk"></a> after.</p>'
        . '<p><img src="https://remote.example/plain-{n}.png" alt="Plain harbor"></p>'
        . '<p><a href="https://example.com/empty"><img src="https://remote.example/unnamed-{n}.png" alt=""></a></p>';
    $records = [];
    foreach (['import', 'skip', 'remote'] as $index => $policy) {
        $records[$policy] = ['title' => 'Linked ' . $policy, 'slug' => 'linked-' . $policy, 'body' => str_replace('{n}', (string)$index, $html), 'date' => '2024-06-0' . ($index + 1) . 'T10:00:00Z', 'status' => 'published'];
        importers_import($site, $owner, 'linked-' . $policy . '.json', 'application/json', (string)json_encode(['posts' => [$records[$policy]]]), ['media_policy' => $policy]);
    }
    $bodies = importers_bodies($site, ['linked-import', 'linked-skip', 'linked-remote']);

    // Import media into Media: both images are copied, and the link keeps
    // its address and title.
    $stored = (string)($bodies['linked-import'] ?? '');
    $copied = preg_match('#^!\[Lead\]\(/media/[^)\s]+\.png\)\n\nBefore \[!\[Linked harbor\]\((/media/[^)\s]+\.png) "Dusk"\)\]\(https://example\.com/gallery "Gallery"\) after\.\n\n!\[Plain harbor\]\((/media/[^)\s]+\.png)\)\n\n\[!\[Imported media\]\((/media/[^)\s]+\.png)\)\]\(https://example\.com/empty\)$#', $stored, $media) === 1;
    bts_check($copied, 'Import media into Media copies an image inside a link into Media, as it copies an image, and the link keeps its address and title: ' . bts_show($stored));
    $library = (array)bts_run($site, <<<'PHP'
        bts_out($pdo->query('SELECT public_path, alt_text FROM `' . $prefix . 'media` ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC));
        PHP);
    $paths = array_column($library, 'alt_text', 'public_path');
    bts_check($copied && ($paths[ltrim($media[1], '/')] ?? null) === 'Linked harbor' && ($paths[ltrim($media[2], '/')] ?? null) === 'Plain harbor' && ($paths[ltrim($media[3], '/')] ?? null) === 'Imported image' && count($library) === 4, 'Media holds the linked images with their alt text, as it holds the images (' . count($library) . ' items: ' . bts_show($paths) . ')');

    // The public page gives the copied linked images what it gives the
    // copied image: the library file, its width and height, lazy loading.
    $visitor = [];
    $page = (string)bts_request($site, '/stream/linked-import/', $visitor)['body'];
    $shown = [];
    if (preg_match_all('#(<a href="[^"]*"(?: title="[^"]*")?>)?(<img [^>]*>)#', $page, $found, PREG_SET_ORDER) > 0) {
        foreach ($found as $tag) {
            if (preg_match('# alt="(Linked harbor|Plain harbor|Imported media)"#', $tag[2], $alt) === 1 && preg_match('# src="/media/[^"]+\.png"#', $tag[2]) === 1) {
                $shown[$alt[1]] = ['link' => $tag[1], 'img' => preg_replace('#\s(?:src|alt|title)="[^"]*"#', '', $tag[2])];
            }
        }
    }
    $plain = $shown['Plain harbor']['img'] ?? null;
    bts_check($plain !== null && str_contains($plain, 'width="640" height="480"') && str_contains($plain, 'loading="lazy"') && str_contains($plain, 'decoding="async"'), 'The public page shows the copied image from Media with its width, height, and lazy loading: ' . bts_show($plain));
    bts_check(($shown['Linked harbor']['img'] ?? '') === $plain && ($shown['Linked harbor']['link'] ?? '') === '<a href="https://example.com/gallery" title="Gallery">', 'The copied image inside a link has the same attributes, in its link: ' . bts_show($shown['Linked harbor'] ?? null));
    bts_check(($shown['Imported media']['img'] ?? '') === $plain && ($shown['Imported media']['link'] ?? '') === '<a href="https://example.com/empty">', 'So does the copied image without alt text, in its link: ' . bts_show($shown['Imported media'] ?? null));

    // Remove remote media references: the image goes, and a link keeps its
    // address with the image's alt text, or its address, as its label.
    $stored = (string)($bodies['linked-skip'] ?? '');
    $expected = "Before [Linked harbor](https://example.com/gallery \"Gallery\") after.\n\n[https://example.com/empty](https://example.com/empty)";
    bts_check($stored === $expected, 'Remove remote media references removes an image inside a link, as it removes an image, and keeps the link: ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));
    $page = (string)bts_request($site, '/stream/linked-skip/', $visitor)['body'];
    bts_check(str_contains($page, '<p>Before <a href="https://example.com/gallery" title="Gallery">Linked harbor</a> after.</p>') && !str_contains($page, 'remote.example'), 'The public page shows the link, labeled with the alt text, and no remote image');

    // Leave remote media URLs: nothing changes.
    $stored = (string)($bodies['linked-remote'] ?? '');
    $expected = "![Lead](https://remote.example/lead-2.png)\n\nBefore [![Linked harbor](https://remote.example/linked-2.png \"Dusk\")](https://example.com/gallery \"Gallery\") after.\n\n![Plain harbor](https://remote.example/plain-2.png)\n\n[![](https://remote.example/unnamed-2.png)](https://example.com/empty)";
    bts_check($stored === $expected, 'Leave remote media URLs keeps the linked image and the image as written: ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));

    // A library image and the same image inside a link, named by an address
    // on another site: the public page shows the library file for both, with
    // the same width, height, sizes, responsive sizes, and loading.
    $matched = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $file = __DIR__ . '/fixture-harbor.png';
        $image = imagecreatetruecolor(1600, 900);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 200, 90, 40));
        imagepng($image, $file);
        $media = bms_media_upload(['name' => 'harbor-library.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)], 'Library harbor', '', ['uploaded_by' => $owner, 'generate_derivatives' => true]);
        $name = basename((string)$media['public_path']);
        bts_out(['name' => $name, 'html' => bms_markdown_to_html("![Harbor](https://elsewhere.example/" . $name . ")\n\n[![Harbor](https://elsewhere.example/" . $name . ")](https://example.com/)", false)]);
        PHP);
    $html = (string)($matched['html'] ?? '');
    $parts = explode("\n", $html);
    $alone = preg_replace('#^<p>(<img [^>]*>)</p>$#', '$1', $parts[0] ?? '');
    $linked = preg_replace('#^<p><a href="https://example\.com/">(<img [^>]*>)</a></p>$#', '$1', $parts[1] ?? '');
    bts_check(count($parts) === 2 && $alone === $linked && str_contains($alone, 'srcset="') && str_contains($alone, 'sizes="') && str_contains($alone, 'width="1600" height="900"') && !str_contains($alone, 'elsewhere.example'), 'A library image inside a link shows the library file with the srcset, sizes, width, height, and loading an image gets: ' . bts_show($html));
    bts_site_stop($site);
});

bts_section('Addresses with parentheses (Work 65A)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    // The one download double, in the temporary application only.
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);

    // Markdown whose image and link addresses hold parentheses, with a
    // gallery image that cannot be downloaded, imported with each choice.
    $markdown = "![Chart (2024)](https://remote.example/chart_(2024).png \"Chart\") and [![Map](https://remote.example/map_(world).png)](https://example.com/maps_(world)) and [notes](https://example.com/notes_(draft)) end.";
    $gallery = ['https://remote.example/unreachable_(1).png'];
    foreach (['import', 'skip', 'remote'] as $index => $policy) {
        $record = ['title' => 'Parentheses ' . $policy, 'slug' => 'parentheses-' . $policy, 'markdown' => $markdown, 'media_gallery' => $gallery, 'date' => '2024-07-0' . ($index + 1) . 'T10:00:00Z', 'status' => 'published'];
        importers_import($site, $owner, 'parentheses-' . $policy . '.json', 'application/json', (string)json_encode(['posts' => [$record]]), ['media_policy' => $policy]);
    }
    $slugs = ['parentheses-import', 'parentheses-skip', 'parentheses-remote'];
    $bodies = importers_bodies($site, $slugs);
    $stmt = bts_pdo()->prepare('SELECT slug, content_front_matter FROM `' . bts_site($site)['prefix'] . 'posts` WHERE slug IN (?, ?, ?)');
    $stmt->execute($slugs);
    $galleries = array_map(static fn(?string $json): array => (array)((json_decode((string)$json, true) ?: [])['media_gallery'] ?? []), array_column($stmt->fetchAll(PDO::FETCH_ASSOC), 'content_front_matter', 'slug'));

    // Import media into Media copies each image whole, and each link keeps
    // its whole address; the gallery image that failed keeps its address.
    $stored = (string)($bodies['parentheses-import'] ?? '');
    bts_check(preg_match('#^!\[Chart \(2024\)\]\(/media/[^)\s]+\.png "Chart"\) and \[!\[Map\]\(/media/[^)\s]+\.png\)\]\(https://example\.com/maps_\(world\)\) and \[notes\]\(https://example\.com/notes_\(draft\)\) end\.$#', $stored) === 1, 'Import media into Media copies each image whose address holds parentheses, and each link keeps its whole address: ' . bts_show($stored));
    bts_check(($galleries['parentheses-import'] ?? null) === $gallery, 'A gallery image that could not be copied keeps its whole address: ' . bts_show($galleries['parentheses-import'] ?? null));

    // Remove remote media references removes each image whole.
    $stored = (string)($bodies['parentheses-skip'] ?? '');
    $expected = 'and [Map](https://example.com/maps_(world)) and [notes](https://example.com/notes_(draft)) end.';
    bts_check($stored === $expected && ($galleries['parentheses-skip'] ?? null) === [], 'Remove remote media references removes each such image whole, and the links keep their addresses: ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));

    // Leave remote media URLs keeps them, and the public page shows each
    // image and link with its whole address, escaped once.
    $stored = (string)($bodies['parentheses-remote'] ?? '');
    bts_check($stored === $markdown && ($galleries['parentheses-remote'] ?? null) === $gallery, 'Leave remote media URLs keeps them as written: ' . bts_show($stored));
    $visitor = [];
    $page = (string)bts_request($site, '/stream/parentheses-remote/', $visitor)['body'];
    bts_check(str_contains($page, '<img src="https://remote.example/chart_(2024).png" alt="Chart (2024)"') && str_contains($page, '<a href="https://example.com/maps_(world)"><img src="https://remote.example/map_(world).png" alt="Map"') && str_contains($page, '<a href="https://example.com/notes_(draft)">notes</a> end.'), 'The public page shows each image and link with its whole address');
    bts_site_stop($site);
});

bts_section('Addresses in angle brackets (Work 65A)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);

    // Markdown whose image and link addresses are in angle brackets, with
    // spaces and parentheses, imported with each choice.
    $markdown = "![Chart](<https://remote.example/chart (2024).png> \"Chart\") and [![Map](<https://remote.example/map.png>)](<https://example.com/maps (world)>) and [notes](<https://example.com/notes (draft)>) end.";
    foreach (['import', 'skip', 'remote'] as $index => $policy) {
        $record = ['title' => 'Angle brackets ' . $policy, 'slug' => 'angle-' . $policy, 'markdown' => $markdown, 'date' => '2024-08-0' . ($index + 1) . 'T10:00:00Z', 'status' => 'published'];
        importers_import($site, $owner, 'angle-' . $policy . '.json', 'application/json', (string)json_encode(['posts' => [$record]]), ['media_policy' => $policy]);
    }
    $bodies = importers_bodies($site, ['angle-import', 'angle-skip', 'angle-remote']);

    // Import media into Media copies each image, and each link keeps its
    // address as written.
    $stored = (string)($bodies['angle-import'] ?? '');
    bts_check(preg_match('#^!\[Chart\]\(/media/[^)\s]+\.png "Chart"\) and \[!\[Map\]\(/media/[^)\s]+\.png\)\]\(<https://example\.com/maps \(world\)>\) and \[notes\]\(<https://example\.com/notes \(draft\)>\) end\.$#', $stored) === 1, 'Import media into Media copies each image whose address is in angle brackets, and each link keeps its address as written: ' . bts_show($stored));

    // Remove remote media references removes each image.
    $stored = (string)($bodies['angle-skip'] ?? '');
    $expected = 'and [Map](<https://example.com/maps (world)>) and [notes](<https://example.com/notes (draft)>) end.';
    bts_check($stored === $expected, 'Remove remote media references removes each such image, and the links keep their addresses: ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));

    // Leave remote media URLs keeps them, and the public page shows each
    // image and link.
    $stored = (string)($bodies['angle-remote'] ?? '');
    bts_check($stored === $markdown, 'Leave remote media URLs keeps them as written: ' . bts_show($stored));
    $visitor = [];
    $page = (string)bts_request($site, '/stream/angle-remote/', $visitor)['body'];
    bts_check(str_contains($page, '<img src="https://remote.example/chart%20(2024).png" alt="Chart"') && str_contains($page, '<a href="https://example.com/maps%20(world)"><img src="https://remote.example/map.png" alt="Map"') && str_contains($page, '<a href="https://example.com/notes%20(draft)">notes</a> end.'), 'The public page shows each image and link, each space in its address written as %20');

    // Library images named by addresses in angle brackets with spaces: an
    // upload, named by its file name under a folder with a space; a file
    // the library names harbor-at-dusk.png, named as Harbor at Dusk.png;
    // and a file whose own name has a space, named by its path and by its
    // name.
    $matched = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $file = __DIR__ . '/fixture-dusk.png';
        $image = imagecreatetruecolor(1600, 900);
        imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 80, 160));
        imagepng($image, $file);
        $media = bms_media_upload(['name' => 'harbor.png', 'type' => 'image/png', 'tmp_name' => $file, 'error' => UPLOAD_ERR_OK, 'size' => filesize($file)], 'Harbor', '', ['uploaded_by' => $owner, 'generate_derivatives' => true]);
        $name = basename((string)$media['public_path']);
        @mkdir(bms_public_path('media/2019/03'), 0775, true);
        copy($file, bms_public_path('media/2019/03/harbor-at-dusk.png'));
        copy($file, bms_public_path('media/2019/03/old harbor.png'));
        // Work 66C: a name finds only a file the library records, so both
        // files are recorded in it, with their sizes (Work 65E).
        $record = static function (string $path, string $alt) use ($pdo, $prefix, $owner): int {
            $pdo->prepare('INSERT INTO `' . $prefix . 'media` (filename, original_filename, public_path, mime_type, file_size, width, height, alt_text, caption, uploaded_by, file_hash, privacy_status, privacy_note, privacy_checked_at, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1600, 900, ?, ?, ?, ?, ?, ?, NOW(), NOW(), NOW())')
                ->execute([basename($path), basename($path), $path, 'image/png', (int)filesize(bms_public_path($path)), $alt, '', $owner, bms_media_file_hash(bms_public_path($path)), 'unconfirmed', '']);
            return (int)$pdo->lastInsertId();
        };
        $record('media/2019/03/harbor-at-dusk.png', 'Dusk');
        $oldHarbor = $record('media/2019/03/old harbor.png', 'Old');
        $html = static fn(string $markdown): string => bms_markdown_to_html($markdown, false);
        bts_out([
            'stored' => (string)$media['public_path'],
            'upload' => [$html('![Dusk](<https://elsewhere.example/my photos/' . $name . '>)'), $html('![Dusk](https://elsewhere.example/my%20photos/' . $name . ')')],
            'named' => [$html('![Dusk](<https://elsewhere.example/Harbor at Dusk.png>)'), $html('![Dusk](https://elsewhere.example/Harbor%20at%20Dusk.png)')],
            'kept' => [$html('![Old](</media/2019/03/old harbor.png>)'), $html('![Old](<https://elsewhere.example/old harbor.png>)')],
            'plain' => [$html('![Old](/media/2019/03/old harbor.png)'), $html('![Old](/media/2019/03/old%20harbor.png)')],
            'sized' => (static function () use ($oldHarbor, $html): array {
                // Work 65E: the file in the media library, with its sizes.
                $report = bms_media_regenerate_image_variants($oldHarbor);
                return ['generated' => (int)($report['generated_now'] ?? 0), 'html' => [$html('![Old](/media/2019/03/old harbor.png)'), $html('![Old](</media/2019/03/old harbor.png>)')]];
            })(),
        ]);
        PHP);
    [$angle, $encoded] = array_map('strval', (array)($matched['upload'] ?? []) + ['', '']);
    $stored = ltrim((string)($matched['stored'] ?? ''), '/');
    bts_check($stored !== '' && $angle === $encoded && str_contains($angle, '<img src="/' . $stored . '" alt="Dusk"') && str_contains($angle, 'width="1600" height="900"') && str_contains($angle, 'srcset="'), 'An upload named by an address in angle brackets with spaces shows the library file, with its width, height, and srcset, as the address written with %20 does: ' . bts_show($matched['upload'] ?? null));
    [$angle, $encoded] = array_map('strval', (array)($matched['named'] ?? []) + ['', '']);
    bts_check($angle === $encoded && str_contains($angle, '<img src="/media/2019/03/harbor-at-dusk.png" alt="Dusk"') && str_contains($angle, 'width="1600" height="900"'), 'A file the library names harbor-at-dusk.png, named as Harbor at Dusk.png in angle brackets, shows that file, as the address written with %20 does: ' . bts_show($matched['named'] ?? null));
    $kept = (array)($matched['kept'] ?? []);
    bts_check(count($kept) === 2 && count(array_filter($kept, static fn($html): bool => str_contains((string)$html, '<img src="/media/2019/03/old%20harbor.png" alt="Old"') && str_contains((string)$html, 'width="1600" height="900"'))) === 2, 'A library file whose own name has a space, named in angle brackets by its path or by its name, is written with %20, with its width and height: ' . bts_show($kept));
    // Work 65D: without angle brackets too, by its path as written or with
    // %20 in it.
    $plain = (array)($matched['plain'] ?? []);
    bts_check(count($plain) === 2 && count(array_filter($plain, static fn($html): bool => str_contains((string)$html, '<img src="/media/2019/03/old%20harbor.png" alt="Old"') && str_contains((string)$html, 'width="1600" height="900"'))) === 2, 'A library file whose own name has a space, named without angle brackets by its path with a space or with %20, is written with %20, with its width and height: ' . bts_show($plain));
    // Work 65E: srcset parts each entry from its width at a space, so each
    // entry writes the space in the file's name as %20, as src does.
    $sized = (array)($matched['sized'] ?? []);
    $entries = [];
    foreach ((array)($sized['html'] ?? []) as $sizedHtml) {
        $entries[] = preg_match('/ srcset="([^"]*)"/', (string)$sizedHtml, $srcset) === 1 ? preg_split('/,\s+/', $srcset[1]) : [];
    }
    $wellFormed = static fn(array $list): bool => $list !== [] && count(array_filter($list, static fn(string $entry): bool => preg_match('#^/media/\S+ [0-9]+w$#', $entry) === 1)) === count($list);
    bts_check((int)($sized['generated'] ?? 0) > 0 && count($entries) === 2 && $entries[0] === $entries[1] && $wellFormed($entries[0])
        && in_array('/media/2019/03/old%20harbor.png 1600w', $entries[0], true)
        && str_contains((string)($sized['html'][0] ?? ''), '<img src="/media/2019/03/old%20harbor.png" alt="Old"'),
        'A library file whose own name has a space writes it as %20 in each srcset entry, as in src: ' . bts_show($sized));
    bts_site_stop($site);
});

bts_section('Addresses with spaces without angle brackets (Work 65D)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);

    // Markdown whose image addresses hold spaces without angle brackets, one
    // of them inside a link, imported with each choice.
    $markdown = "![Old harbor](https://remote.example/old harbor.png \"Old\") and [![Map](https://remote.example/map of the world.png)](https://example.com/maps) end.";
    foreach (['import', 'skip', 'remote'] as $index => $policy) {
        $record = ['title' => 'Spaces ' . $policy, 'slug' => 'spaces-' . $policy, 'markdown' => $markdown, 'date' => '2024-09-0' . ($index + 1) . 'T10:00:00Z', 'status' => 'published'];
        $preview = importers_preview($site, $owner, 'spaces-' . $policy . '.json', 'application/json', (string)json_encode(['posts' => [$record]]));
        if ($policy === 'import') {
            bts_check(str_contains($preview['body'], 'Inline remote images detected: 2'), 'The import preview counts each remote image whose address has spaces');
        }
        $result = importers_confirm($site, $owner, $preview, ['media_policy' => $policy]);
        if ($result['status'] !== 302) {
            throw new RuntimeException('Importing spaces-' . $policy . '.json answered HTTP ' . $result['status'] . '.');
        }
    }
    $bodies = importers_bodies($site, ['spaces-import', 'spaces-skip', 'spaces-remote']);

    // Import media into Media copies each image, fetched from its address
    // written with %20, as a download takes it.
    $stored = (string)($bodies['spaces-import'] ?? '');
    bts_check(preg_match('#^!\[Old harbor\]\(/media/[^)\s]+\.png "Old"\) and \[!\[Map\]\(/media/[^)\s]+\.png\)\]\(https://example\.com/maps\) end\.$#', $stored) === 1, 'Import media into Media copies each image whose address has spaces without angle brackets: ' . bts_show($stored));

    // Remove remote media references removes each image.
    $stored = (string)($bodies['spaces-skip'] ?? '');
    $expected = 'and [Map](https://example.com/maps) end.';
    bts_check($stored === $expected, 'Remove remote media references removes each such image: ' . bts_show($expected) . ($stored === $expected ? '' : ' (stored ' . bts_show($stored) . ')'));

    // Leave remote media URLs keeps them, and the public page shows each
    // image at its address written with %20.
    $stored = (string)($bodies['spaces-remote'] ?? '');
    bts_check($stored === $markdown, 'Leave remote media URLs keeps them as written: ' . bts_show($stored));
    $visitor = [];
    $page = (string)bts_request($site, '/stream/spaces-remote/', $visitor)['body'];
    bts_check(str_contains($page, '<img src="https://remote.example/old%20harbor.png" alt="Old harbor"') && str_contains($page, '<a href="https://example.com/maps"><img src="https://remote.example/map%20of%20the%20world.png" alt="Map"'), 'The public page shows each image whose address has spaces at its address written with %20');
    bts_site_stop($site);
});

bts_section('Downloads before the transaction (Work 66D)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $root = bts_site($site)['root'];
    // The one download double, in the temporary application only. It notes
    // each download: its address, whether the database was in a
    // transaction, and the temporary file it gave. An address with
    // "unreachable" in it fails.
    $image = imagecreatetruecolor(640, 480);
    imagefill($image, 0, 0, (int)imagecolorallocate($image, 40, 120, 200));
    imagepng($image, $root . '/_bonumark_stream/import-download-double.png');
    $path = $root . '/_bonumark_stream/app/import-media.php';
    $code = (string)file_get_contents($path);
    $download = '$download = bms_import_download_remote_image($href);';
    if (substr_count($code, $download) !== 1) {
        throw new RuntimeException('Cannot instrument the remote image download.');
    }
    file_put_contents($path, str_replace($download, '$download = (static function (string $url): array { $copy = (string)tempnam(sys_get_temp_dir(), \'bms-import-double-\'); file_put_contents(dirname(__DIR__) . \'/import-download-log.json\', json_encode([\'url\' => $url, \'transaction\' => bms_db()->inTransaction(), \'copy\' => $copy]) . "\n", FILE_APPEND); if (str_contains($url, \'unreachable\')) { @unlink($copy); throw new RuntimeException(\'The image could not be downloaded.\'); } copy(dirname(__DIR__) . \'/import-download-double.png\', $copy); return [\'path\' => $copy, \'mime\' => \'image/png\', \'size\' => (int)filesize($copy), \'filename\' => basename((string)parse_url($url, PHP_URL_PATH))]; })($href);', $code));
    $log = static function () use ($root): array {
        $lines = is_file($root . '/_bonumark_stream/import-download-log.json') ? (array)file($root . '/_bonumark_stream/import-download-log.json', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : [];
        return array_map(static fn(string $line): array => (array)json_decode($line, true), $lines);
    };
    $owner = bts_login($site);

    // A post already holds the slug harbor-taken, and another one a slug
    // of 190 characters, as long as a slug can be.
    $long = str_repeat('l', 190);
    importers_import($site, $owner, 'taken.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'Taken', 'slug' => 'harbor-taken', 'markdown' => 'Already here.', 'date' => '2024-08-01T10:00:00Z', 'status' => 'published'],
        ['title' => 'Long', 'slug' => $long, 'markdown' => 'Already here too.', 'date' => '2024-08-01T11:00:00Z', 'status' => 'published'],
    ]]));

    // One item with two images, one of them twice, an image that cannot be
    // downloaded, and a gallery image; one skipped as a duplicate.
    $records = [
        ['title' => 'Harbor copied', 'slug' => 'harbor-copied', 'markdown' => "![Harbor](https://remote.example/harbor.png) and ![Harbor again](https://remote.example/harbor.png) and ![Gone](https://remote.example/unreachable.png) and ![Pier](https://remote.example/pier.png) end.", 'media_gallery' => ['https://remote.example/gallery-boat.png'], 'date' => '2024-08-02T10:00:00Z', 'status' => 'published'],
        ['title' => 'Harbor taken', 'slug' => 'harbor-taken', 'markdown' => '![Skipped](https://remote.example/skipped.png) end.', 'date' => '2024-08-03T10:00:00Z', 'status' => 'published'],
    ];
    $result = importers_import($site, $owner, 'downloads.json', 'application/json', (string)json_encode(['posts' => $records]), ['media_policy' => 'import', 'duplicate_policy' => 'skip']);
    $downloads = $log();
    $addresses = array_column($downloads, 'url');
    sort($addresses);
    $expected = ['https://remote.example/gallery-boat.png', 'https://remote.example/harbor.png', 'https://remote.example/pier.png', 'https://remote.example/unreachable.png'];
    bts_check($addresses === $expected, 'Each remote image of the item, in its text and its gallery, is downloaded once, and none of the item skipped as a duplicate: ' . bts_show($addresses));
    $inside = array_values(array_filter($downloads, static fn(array $entry): bool => ($entry['transaction'] ?? true) !== false));
    bts_check($downloads !== [] && $inside === [], 'Every download happens before the item\'s database transaction starts' . ($inside === [] ? '' : ' (in a transaction: ' . bts_show(array_column($inside, 'url')) . ')'));
    $body = (string)(importers_bodies($site, ['harbor-copied'])['harbor-copied'] ?? '');
    bts_check(preg_match('#^!\[Harbor\]\((/media/[^)\s]+\.png)\) and !\[Harbor again\]\(\1\) and !\[Gone\]\(https://remote\.example/unreachable\.png\) and !\[Pier\]\(/media/[^)\s]+\.png\) end\.$#', $body) === 1, 'The images are copied into Media, the image named twice once, and the one that could not be downloaded keeps its address: ' . bts_show($body));
    $stmt = bts_pdo()->prepare('SELECT content_front_matter FROM `' . bts_site($site)['prefix'] . 'posts` WHERE slug = ?');
    $stmt->execute(['harbor-copied']);
    $gallery = (array)((json_decode((string)$stmt->fetchColumn(), true) ?: [])['media_gallery'] ?? []);
    bts_check(count($gallery) === 1 && preg_match('#^media/[^\s]+\.png$#', (string)$gallery[0]) === 1, 'The gallery image is copied into Media: ' . bts_show($gallery));
    $library = (int)bts_run($site, "bts_out((int)\$pdo->query('SELECT COUNT(*) FROM `' . \$prefix . 'media`')->fetchColumn());");
    bts_check($library === 3, 'Media holds the three images that were downloaded (' . $library . ')');
    $page = bts_request($site, (string)$result['location'], $owner);
    bts_check(str_contains(html_entity_decode((string)$page['body'], ENT_QUOTES, 'UTF-8'), 'Could not import media https://remote.example/unreachable.png'), 'The import says which image could not be copied');

    // An item that fails after its downloads, here because renaming its
    // duplicate slug would make it too long, leaves no temporary file.
    importers_import($site, $owner, 'too-long.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'Too long', 'slug' => $long, 'markdown' => '![Lost](https://remote.example/lost.png) end.', 'date' => '2024-08-04T10:00:00Z', 'status' => 'published'],
    ]]), ['media_policy' => 'import', 'duplicate_policy' => 'rename']);
    $left = array_values(array_filter(array_column($log(), 'copy'), static fn(string $copy): bool => is_file($copy)));
    bts_check($left === [], 'No temporary file of a download is left, from an image copied, one that failed, or an item that failed' . ($left === [] ? '' : ' (left: ' . bts_show($left) . ')'));
    array_map(static fn(string $copy): bool => @unlink($copy), $left);
    bts_site_stop($site);
});

bts_section('The Stream archive\'s own addresses (Work 78)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $root = bts_site($site)['root'];
    $posts = '`' . bts_site($site)['prefix'] . 'posts`';
    $slugs = static fn(): array => bts_pdo()->query("SELECT CONCAT(status, ' ', slug, ' ', title) FROM {$posts} WHERE post_type = 'stream' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    // Two items at a time, so the preview shows what the first step did.
    $preview = importers_preview($site, $owner, 'addresses.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'One', 'slug' => 'page', 'body' => 'First.', 'date' => '2024-03-01T07:00:00Z', 'status' => 'published'],
        ['title' => 'Two', 'slug' => 'stream', 'body' => 'Second.', 'date' => '2024-03-02T07:00:00Z', 'status' => 'published'],
        ['title' => 'Three', 'slug' => 'Page', 'body' => 'Third.', 'date' => '2024-03-03T07:00:00Z', 'status' => 'draft'],
    ]]));
    importers_confirm($site, $owner, $preview, ['duplicate_policy' => 'skip', 'batch_size' => '2']);
    $preview = bts_request($site, '/admin/import.php', $owner);
    $result = $preview['body'];
    bts_check(str_contains($result, 'Imported with the slug page-2.') && str_contains($result, 'Imported with the slug stream-2.'), 'The import\'s result says so, as for a taken address');
    importers_confirm($site, $owner, $preview, ['duplicate_policy' => 'skip', 'batch_size' => '0', 'range_start' => '3']);
    bts_check_same($slugs(), ['published page-2 One', 'published stream-2 Two', 'draft page-3 Three'], 'Posts an import brings at page and stream get the next free addresses, with "Skip duplicate slugs" too:');

    // Again, after the owner's edit of one, and with other text for another
    // at the same title and time.
    bts_pdo()->exec("UPDATE {$posts} SET content_body = 'Edited by the owner.' WHERE slug = 'page-2'");
    importers_import($site, $owner, 'addresses-again.json', 'application/json', (string)json_encode(['posts' => [
        ['title' => 'One', 'slug' => 'page', 'body' => 'First.', 'date' => '2024-03-01T07:00:00Z', 'status' => 'published'],
        ['title' => '', 'slug' => 'stream', 'body' => 'Second, changed in the file.', 'date' => '2024-03-02T07:00:00Z', 'status' => 'published'],
    ]]), ['duplicate_policy' => 'skip']);
    bts_check(count($slugs()) === 3, 'Importing them again with "Skip duplicate slugs" makes no second post (' . implode(', ', $slugs()) . ')');

    // Two posts without text are two posts.
    bts_pdo()->exec("DELETE FROM {$posts} WHERE post_type = 'stream'");
    foreach (['A' => '2024-04-01T07:00:00Z', 'B' => '2024-04-05T07:00:00Z'] as $picture => $time) {
        importers_import($site, $owner, 'picture-' . $picture . '.json', 'application/json', (string)json_encode(['posts' => [
            ['title' => 'Picture ' . $picture, 'slug' => 'page', 'body' => '', 'featured_media' => 'https://images.example/' . $picture . '.png', 'date' => $time, 'status' => 'published'],
        ]]), ['duplicate_policy' => 'skip']);
    }
    bts_check_same($slugs(), ['published page-2 Picture A', 'published page-3 Picture B'], 'Two posts without text, at the same address in two imports, are both kept:');

    // Posts at page and page-2, as a site before this version can hold them,
    // exported or imported into an empty site: both are kept.
    foreach (['skip' => 'Skip', 'rename' => 'Rename'] as $policy => $name) {
        bts_pdo()->exec("DELETE FROM {$posts} WHERE post_type = 'stream'");
        importers_import($site, $owner, 'both-' . $policy . '.json', 'application/json', (string)json_encode(['posts' => [
            ['title' => 'Page', 'slug' => 'page', 'body' => 'The first of two.', 'date' => '2024-03-01T07:00:00Z', 'status' => 'draft'],
            ['title' => 'Page', 'slug' => 'page-2', 'body' => 'The second of two.', 'date' => '2024-03-02T07:00:00Z', 'status' => 'published'],
        ]]), ['duplicate_policy' => $policy]);
        bts_check_same($slugs(), ['draft page-3 Page', 'published page-2 Page'], 'With "' . $name . ' duplicate slugs", items at page and page-2 are both kept, page-2 at its own address:');
    }

    // Markdown Folders.
    bts_pdo()->exec("DELETE FROM {$posts} WHERE post_type = 'stream'");
    @mkdir($root . '/_bonumark_stream/content/published', 0700, true);
    @mkdir($root . '/_bonumark_stream/content/drafts', 0700, true);
    file_put_contents($root . '/_bonumark_stream/content/published/page.md', "---\ntitle: Folder page\nslug: page\ndate: 2024-04-01\n---\nFrom the folder.\n");
    file_put_contents($root . '/_bonumark_stream/content/drafts/stream.md', "---\ntitle: Folder stream\nslug: stream\ndate: 2024-04-02\n---\nA draft from the folder.\n");
    $folders = static function (bool $force) use ($site, &$owner): string {
        $page = bts_request($site, '/admin/import-markdown.php', $owner);
        bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token($page['body'])] + ($force ? ['force_import' => '1'] : []));
        return html_entity_decode(strip_tags(bts_request($site, '/admin/import-markdown.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
    };
    $said = $folders(true);
    bts_check_same($slugs(), ['published page-2 Folder page', 'draft stream-2 Folder stream'], 'Markdown Folders files at page and stream get the next free addresses:');
    bts_check(str_contains($said, 'published/page.md was imported with the slug page-2.') && str_contains($said, 'drafts/stream.md was imported with the slug stream-2.'), 'The result says so');
    $aside = $root . '/_bonumark_stream/content/published/set-aside/page.md';
    clearstatcache();
    bts_check(is_file($aside) && !is_file($root . '/_bonumark_stream/content/published/page.md') && str_contains($said, 'published/set-aside/page.md'), 'Their files are set aside, and the result says where');
    bts_pdo()->exec("UPDATE {$posts} SET content_body = 'Edited by the owner.' WHERE slug = 'page-2'");
    $folders(true);
    bts_check_same($slugs(), ['published page-2 Folder page', 'draft stream-2 Folder stream'], 'A forced re-import makes no second post:');
    bts_check((string)(bts_row($site, 'posts', 'slug = ?', ['page-2'])['content_body'] ?? '') === 'Edited by the owner.', 'and the owner\'s edit stays');

    // A file at stream takes no address another file names.
    bts_pdo()->exec("DELETE FROM {$posts} WHERE post_type = 'stream'");
    file_put_contents($root . '/_bonumark_stream/content/published/a.md', "---\ntitle: A\nslug: stream\ndate: 2024-03-02\n---\nText of a.\n");
    file_put_contents($root . '/_bonumark_stream/content/published/b.md', "---\ntitle: B\nslug: stream-2\ndate: 2024-03-01\n---\nText of b.\n");
    $folders(true);
    bts_check_same($slugs(), ['published stream-3 A', 'published stream-2 B'], 'Two files at stream and stream-2 make two posts:');
});

/** The posts of a site by slug, each with these columns. */
function importers_rows(string $site, string $columns = 'status'): array
{
    $rows = [];
    foreach (bts_pdo()->query("SELECT slug, {$columns} FROM `" . bts_site($site)['prefix'] . 'posts` ORDER BY slug')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $slug = $row['slug'];
        unset($row['slug']);
        $rows[$slug] = count($row) === 1 ? trim((string)reset($row)) : array_map(static fn(mixed $value): string => trim((string)$value), $row);
    }
    return $rows;
}

/** A page's text in one line. */
function importers_text(array $page): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page['body']), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** A Bonumark export of the current layout with these files. */
function importers_export_zip(array $files, string $version = '0.8.11', bool $current = true): string
{
    $path = tempnam(sys_get_temp_dir(), 'bms-export-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('EXPORT.txt', "Bonumark Stream export\nType: full\nVersion: {$version}\n");
    if ($current) {
        $zip->addFromString('markdown/manifest.json', '{"format_version": 2, "items": []}');
    }
    foreach ($files as $name => $bytes) {
        $zip->addFromString($name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    unlink($path);
    return $bytes;
}

bts_section('What a source marks as not public (Work 86D)', static function () use ($source): void {
    $json = (string)json_encode(['posts' => [
        ['title' => 'J public', 'slug' => 'j-public', 'body' => 'Words.', 'status' => 'published'], ['title' => 'J plain', 'slug' => 'j-plain', 'body' => 'Words.'],
        ['title' => 'J draft', 'slug' => 'j-draft', 'body' => 'Words.', 'status' => 'draft'], ['title' => 'J private', 'slug' => 'j-private', 'body' => 'Words.', 'status' => 'private'],
        ['title' => 'J scheduled', 'slug' => 'j-scheduled', 'body' => 'Words.', 'status' => 'scheduled'], ['title' => 'J flag', 'slug' => 'j-flag', 'body' => 'Words.', 'draft' => true],
        ['title' => 'J unpublished', 'slug' => 'j-unpublished', 'body' => 'Words.', 'published' => false], ['title' => 'J members', 'slug' => 'j-members', 'body' => 'Words.', 'visibility' => 'members'],
    ]]);
    $document = static fn(string $slug, string $status, string $more = ''): string => "---\ntitle: \"{$slug}\"\nslug: \"{$slug}\"\nstatus: \"{$status}\"\ncontent_type: \"stream\"\ndate: 2026-01-02\n{$more}---\n\nWords.\n";
    $export = importers_export_zip(['markdown/posts/drafts/b-draft.md' => $document('b-draft', 'draft'), 'markdown/posts/published/b-public.md' => $document('b-public', 'published'),
        'markdown/posts/scheduled/b-later.md' => $document('b-later', 'scheduled', "scheduled_at: \"2099-01-03 12:00:00\"\n")]);
    foreach (['published' => 'draft', 'original' => 'scheduled'] as $choice => $later) {
        $site = bts_site_start(['source' => $source]);
        $owner = bts_login($site);
        $preview = importers_preview($site, $owner, 'marks.json', 'application/json', $json);
        $said = importers_text($preview);
        bts_check(str_contains($said, '6 item(s) are drafts, private, scheduled or not published in this file, so they import as drafts') && str_contains($said, 'This record is marked as private. It imports as a draft, whatever status you choose.'), 'The preview counts what isn\'t public in the file, and says so beside each ("' . $choice . '")');
        importers_confirm($site, $owner, $preview, ['target_status' => $choice, 'duplicate_policy' => 'skip']);
        importers_import($site, $owner, 'm-draft.md', 'text/markdown', "---\ntitle: M draft\ndraft: true\n---\nWords.\n", ['target_status' => $choice, 'duplicate_policy' => 'skip']);
        importers_import($site, $owner, 'm-toml.md', 'text/markdown', "+++\ntitle = \"M toml\"\nx = {a = 1}\n+++\nWords.\n", ['target_status' => $choice, 'duplicate_policy' => 'skip']);
        importers_import($site, $owner, 'export.zip', 'application/zip', $export, ['target_status' => $choice, 'duplicate_policy' => 'skip']);
        $expected = ['b-draft' => 'draft', 'b-later' => $later, 'b-public' => 'published', 'j-draft' => 'draft', 'j-flag' => 'draft', 'j-members' => 'draft', 'j-plain' => $choice === 'published' ? 'published' : 'draft',
            'j-private' => 'draft', 'j-public' => 'published', 'j-scheduled' => 'draft', 'j-unpublished' => 'draft', 'm-draft' => 'draft', 'm-toml' => 'draft'];
        bts_check_same(importers_rows($site), $expected, 'With "' . $choice . '", each item\'s status');
        bts_site_stop($site);
    }
});

bts_section('What an import\'s result says (Work 86D)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC', 'config' => ['remote_media_import_enabled' => '1']]);
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    $shown = static fn(): array => (int)bts_pdo()->query("SELECT COUNT(*) FROM `{$prefix}import_previews`")->fetchColumn() > 0 ? ['kept'] : [];
    importers_import($site, $owner, 'first.json', 'application/json', (string)json_encode(['posts' => [['title' => 'Taken', 'slug' => 'taken', 'body' => 'The first.', 'status' => 'published']]]), ['target_status' => 'published']);
    bts_check_same($shown(), [], 'After an import where nothing was changed, the preview');

    // In two batches: a slug that is taken, a photo that can't be copied, a post of only that photo, and a private one.
    $posts = [
        ['title' => 'Taken', 'slug' => 'taken', 'body' => 'Another.', 'status' => 'published'],
        ['title' => 'Private', 'slug' => 'private-one', 'body' => 'Words.', 'status' => 'private'],
        ['title' => 'Photo', 'slug' => 'photo', 'body' => 'Words. ![A](https://images.example/unreachable.png)', 'status' => 'published'],
        ['title' => 'Fine', 'slug' => 'fine', 'body' => 'Words.', 'status' => 'published'],
    ];
    $options = ['target_status' => 'published', 'media_policy' => 'import', 'batch_size' => '3'];
    importers_confirm($site, $owner, importers_preview($site, $owner, 'four.json', 'application/json', (string)json_encode(['posts' => $posts])), $options);
    $page = bts_request($site, '/admin/import.php', $owner);
    $done = importers_confirm($site, $owner, $page, ['range_start' => '4'] + $options);
    $page = bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $done['location']), $owner);
    $said = importers_text($page);
    bts_check(str_contains($said, 'Import complete. Processed all 4 prepared item(s). Imported 4 item(s). 1 item(s) got another address') && str_contains($said, '1 photo(s) or other media file(s) could not be imported') && str_contains($said, '1 item(s) that were not public in their source'), 'The last message counts what both batches did (' . substr($said, (int)strpos($said, 'Import complete'), 600) . ')');
    bts_check($shown() === ['kept'] && !str_contains($page['body'], 'id="import-confirm"') && str_contains($said, 'Show: got another address (1) media not copied (1)'), 'The preview stays, with a list of each');
    $list = importers_text(bts_request($site, '/admin/import.php?items=renamed', $owner));
    bts_check(str_contains($list, 'Displaying 1 of 1 item(s) that got another address') && str_contains($list, 'Imported with the slug taken-2.'), 'One names the item with another address');
    $list = importers_text(bts_request($site, '/admin/import.php?items=media', $owner));
    bts_check(str_contains($list, 'Displaying 1 of 1 item(s) with media that was not copied') && str_contains($list, 'https://images.example/unreachable.png'), 'Another the one whose photo was not copied, with the photo');
    bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token($page['body']), 'import_action' => 'clear']);
    bts_check_same($shown(), [], 'After Clear Preview, the preview');

    // Again, skipping duplicates: a skipped item is counted as skipped only.
    $done = importers_import($site, $owner, 'four.json', 'application/json', (string)json_encode(['posts' => $posts]), ['target_status' => 'published', 'duplicate_policy' => 'skip']);
    $said = importers_text(bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $done['location']), $owner));
    bts_check(str_contains($said, 'Imported 0 item(s). Skipped 4 duplicate item(s).') && !str_contains($said, 'were not public in their source') && str_contains($said, 'Show: skipped (4)'), 'Imported again, every item is counted as skipped, and as nothing else');

    // WordPress: a featured image the file doesn't hold.
    $wxr = str_replace('</item>', "<wp:postmeta><wp:meta_key>_thumbnail_id</wp:meta_key><wp:meta_value>977</wp:meta_value></wp:postmeta>\n</item>",
        importers_wxr([['id' => 5, 'title' => 'With a photo', 'slug' => 'with-a-photo', 'body' => 'Words.', 'pubDate' => 'Fri, 01 Mar 2024 18:00:00 +0000', 'post_date' => '2024-03-01 13:00:00', 'post_date_gmt' => '2024-03-01 18:00:00', 'status' => 'publish']]));
    $preview = importers_preview($site, $owner, 'photo.xml', 'text/xml', $wxr);
    bts_check(str_contains(importers_text($preview), 'Its featured image is not in this file'), 'The preview says that a featured image is not in a WordPress file');
    $done = importers_confirm($site, $owner, $preview, ['target_status' => 'published']);
    $said = importers_text(bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $done['location']), $owner));
    bts_check(str_contains($said, '1 photo(s) or other media file(s) could not be imported') && str_contains($said, 'media not copied (1)'), 'So does the result');
    bts_site_stop($site);
});

bts_section('A post with nothing to show, and an exported photo left out (Work 86D)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $photo = "---\ntitle: \"%s\"\nslug: \"%s\"\nstatus: \"published\"\ncontent_type: \"stream\"\ndate: 2026-01-02\nfeatured_media: \"media/2026/01/a.jpg\"\nmedia_gallery:\n  - \"media/2026/01/a.jpg\"\n  - \"%s\"\n---\n\n%s";
    $image = imagecreatetruecolor(64, 48);
    ob_start();
    imagejpeg($image);
    $jpeg = (string)ob_get_clean();
    $export = importers_export_zip(['markdown/posts/published/only.md' => sprintf($photo, 'Only', 'only', 'media/2026/01/a.jpg', ''), 'markdown/posts/published/words.md' => sprintf($photo, 'Words', 'words', 'media/2026/02/c.jpg', "Words.\n"),
        'markdown/posts/drafts/line.md' => "---\ntitle: \"Line\"\nslug: \"line\"\nstatus: \"draft\"\ncontent_type: \"stream\"\ndate: 2026-01-02\n---\n\n# Line\n\nStart writing here.\n", 'media/2026/01/a.jpg' => $jpeg]);
    $done = importers_import($site, $owner, 'export.zip', 'application/zip', $export, ['target_status' => 'original', 'media_policy' => 'skip']);
    $rows = importers_rows($site, 'status, content_body, content_front_matter');
    bts_check_same(array_map(static fn(array $row): array => [$row['status'], $row['content_body'], (string)(json_decode($row['content_front_matter'], true)['featured_media'] ?? '')], $rows),
        ['line' => ['draft', '', ''], 'only' => ['draft', '', ''], 'words' => ['published', 'Words.', 'media/2026/02/c.jpg']], 'With Remove media references, each post\'s status, text and first photo');
    $said = importers_text(bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $done['location']), $owner));
    bts_check(str_contains($said, '2 item(s) hold no text and nothing else to show, so they are drafts: Line, Only.') || str_contains($said, '2 item(s) hold no text and nothing else to show, so they are drafts: Only, Line.'), 'The result names those left with nothing to show');
    bts_check(importers_export_zip([]) !== '' && !str_contains(importers_export($site, $owner), 'Start writing here.'), 'An export of them doesn\'t hold the line either');
    bts_site_stop($site);
});

bts_section('Items without an address of their own (Work 86D)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $posts = [['title' => 'Hello', 'body' => 'First hello.', 'date' => '2024-03-01T07:10:00Z'], ['title' => 'Hello', 'body' => 'Second hello.', 'date' => '2024-03-02T07:10:00Z'], ['body' => 'No title at all here.'], ['title' => '東京', 'body' => '一', 'date' => '2024-03-03'], ['title' => '大阪', 'body' => '二', 'date' => '2024-03-03']];
    $options = ['target_status' => 'published', 'duplicate_policy' => 'skip'];
    importers_import($site, $owner, 'none.json', 'application/json', (string)json_encode($posts), $options);
    $made = importers_rows($site, 'content_body');
    bts_check_same($made, ['hello' => 'First hello.', 'hello-2' => 'Second hello.', 'no-title-at-all-here' => 'No title at all here.', 'post-2024-03-03' => '一', 'post-2024-03-03-2' => '二'], 'The addresses the import makes');
    importers_import($site, $owner, 'none.json', 'application/json', (string)json_encode($posts), $options);
    bts_check_same(importers_rows($site, 'content_body'), $made, 'Imported again with Skip duplicate slugs, the posts');
    // One corrected in Admin meanwhile, and another file with other posts of these titles.
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET content_body = 'Corrected.' WHERE slug = 'hello'");
    importers_import($site, $owner, 'none.json', 'application/json', (string)json_encode($posts), $options);
    importers_import($site, $owner, 'other.json', 'application/json', (string)json_encode([['title' => 'Hello', 'body' => 'A third hello.', 'date' => '2024-05-01T07:10:00Z'], ['body' => 'Another without a title.']]), $options);
    bts_check_same(importers_rows($site, 'content_body'), ['another-without-a-title' => 'Another without a title.', 'hello' => 'Corrected.', 'hello-2' => 'Second hello.', 'hello-3' => 'A third hello.'] + array_diff_key($made, ['hello' => 1, 'hello-2' => 1]), 'A corrected post is known again, and a new post with the same title comes in');
    // Items of one file with the same words or the same time are all imported.
    $alike = [['title' => 'Note', 'body' => 'One.', 'date' => '2024-07-01T07:00:00Z'], ['title' => 'Note', 'body' => 'Two.', 'date' => '2024-07-01T07:00:00Z'], ['title' => 'Note', 'body' => 'Two.', 'date' => '2024-07-02T07:00:00Z'],
        ['title' => 'Trip', 'body' => 'Trip.', 'featured_media' => 'https://images.example/a.jpg', 'date' => '2024-07-01T07:00:00Z'], ['title' => 'Trip', 'body' => 'Trip.', 'featured_media' => 'https://images.example/b.jpg', 'date' => '2024-07-01T07:00:00Z']];
    $alikeCount = static fn(): int => (int)bts_pdo()->query('SELECT COUNT(*) FROM `' . bts_site($site)['prefix'] . "posts` WHERE title IN ('Note', 'Trip')")->fetchColumn();
    foreach (['First' => 5, 'Again' => 5] as $time => $expected) {
        importers_import($site, $owner, 'alike.json', 'application/json', (string)json_encode($alike), $options);
        bts_check_same($alikeCount(), $expected, $time . ', the posts five items that are alike make');
    }
    importers_import($site, $owner, 'undated.json', 'application/json', (string)json_encode(array_fill(0, 3, ['title' => 'Undated', 'body' => 'The same words.'])), $options);
    bts_check_same(count(array_filter(array_keys(importers_rows($site)), static fn(string $slug): bool => str_starts_with($slug, 'undated'))), 3, 'The posts three equal items without a time make');
    // Newer files with the same words on another day, and the older items after the new one.
    $photo = static fn(string $name, string $date): array => ['title' => 'New photo', 'body' => '', 'featured_media' => 'https://images.example/' . $name . '.jpg', 'date' => $date];
    $morning = static fn(string $date): array => ['title' => 'Good morning', 'body' => 'Good morning.', 'date' => $date];
    importers_import($site, $owner, 'older.json', 'application/json', (string)json_encode([$photo('a', '2024-02-01T08:00:00Z'), $morning('2024-06-01T07:00:00Z'), $morning('2024-06-02T07:00:00Z')]), $options);
    foreach ([1, 2] as $time) {
        importers_import($site, $owner, 'newer.json', 'application/json', (string)json_encode([$photo('b', '2024-02-09T08:00:00Z'), $photo('a', '2024-02-01T08:00:00Z'), $morning('2024-06-03T07:00:00Z'), $morning('2024-06-02T07:00:00Z'), $morning('2024-06-01T07:00:00Z')]), $options);
    }
    $found = bts_pdo()->query('SELECT title, published_at, content_front_matter FROM `' . bts_site($site)['prefix'] . "posts` WHERE title IN ('New photo', 'Good morning') ORDER BY title, published_at")->fetchAll(PDO::FETCH_ASSOC);
    bts_check_same(array_map(static fn(array $row): string => substr($row['published_at'], 0, 10) . ' ' . basename((string)(json_decode($row['content_front_matter'], true)['featured_media'] ?? '')), $found), ['2024-06-01 ', '2024-06-02 ', '2024-06-03 ', '2024-02-01 a.jpg', '2024-02-09 b.jpg'], 'Posts with the same words on other days are other posts, each there once');
    bts_site_stop($site);
});

bts_section('Dates and place numbers (Work 86D)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    $preview = importers_preview($site, $owner, 'dates.json', 'application/json', (string)json_encode([['title' => 'Ms', 'body' => 'Words.', 'date' => 1700000000123], ['title' => 'Words', 'body' => 'Words.', 'date' => 'the other day'], ['title' => 'Digits', 'body' => 'Words.', 'date' => '20240310083000']]));
    $said = importers_text($preview);
    bts_check(str_contains($said, '1 JSON record(s) have a date that can\'t be read, so they get the time of the import: #2 (the other day).'), 'The preview names the record whose date can\'t be read');
    importers_confirm($site, $owner, $preview, ['target_status' => 'published']);
    $posts = importers_posts($site, ['ms', 'digits']);
    bts_check_same([$posts['ms']['published'], $posts['digits']['published']], ['2023-11-14 22:13:20', '2024-03-10 08:30:00'], 'A date in milliseconds, and one of fourteen digits');

    $place = static fn(string $slug, string $id): string => "---\ntitle: \"{$slug}\"\nslug: \"{$slug}\"\nstatus: \"published\"\ncontent_type: \"stream\"\ndate: 2026-01-02\nlocation_place_id: \"{$id}\"\nlocation_name: \"Harbor {$slug}\"\nlocation_locality: \"Paoli\"\nlocation_display_mode: \"exact\"\n---\n\nWords.\n";
    importers_import($site, $owner, 'places.zip', 'application/zip', importers_export_zip(['markdown/posts/published/far.md' => $place('far', '9223372036854775807'), 'markdown/posts/published/near.md' => $place('near', '12')]));
    $ids = array_map(static fn(string $matter): int => (int)(json_decode($matter, true)['location_place_id'] ?? 0), array_intersect_key(importers_rows($site, 'content_front_matter'), ['far' => 1, 'near' => 1]));
    $next = (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/portability.php'; bts_out(bms_portability_reserve_place_id());");
    bts_check($ids['near'] === 12 && $ids['far'] > 0 && $ids['far'] < 1000 && $ids['far'] !== 12 && $next > 12 && $next < 1000, 'A place number of 19 digits becomes one of this site\'s, another stays, and the next place added gets a new one (' . bts_show($ids + ['next' => $next]) . ')');

    // So with a check-in's file uploaded by itself, and one in Markdown Folders (Work 88B): the next place added here takes no number of theirs, and one
    // that is another place here gets another.
    $numbers = static fn(array $slugs): array => array_map(static fn(string $matter): int => (int)(json_decode($matter, true)['location_place_id'] ?? 0), array_intersect_key(importers_rows($site, 'content_front_matter'), array_flip($slugs)));
    $add = static fn(): int => (int)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/places.php'; bts_out(bms_place_save(['name' => 'Mill', 'category' => 'other', 'locality' => 'Paoli', 'latitude' => '38.5', 'longitude' => '-86.4'])['id']);");
    importers_import($site, $owner, 'alone.md', 'text/markdown', $place('alone', '3000'));
    $own = $add();
    importers_import($site, $owner, 'taken.md', 'text/markdown', $place('taken', (string)$own));
    $seen = $numbers(['alone', 'taken']);
    bts_check($seen['alone'] === 3000 && $own > 3000 && $seen['taken'] > $own, 'An uploaded file\'s place number is kept apart from this site\'s (' . bts_show($seen + ['own' => $own]) . ')');
    bts_run($site, "file_put_contents(__DIR__ . '/_bonumark_stream/content/published/folder.md', \$arguments[0]);", [$place('folder', '5000')]);
    foreach ([[], ['force_import' => '1']] as $more) {
        bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/import-markdown.php', $owner)['body'])] + $more);
    }
    $next = $add();
    bts_check($numbers(['folder'])['folder'] === 5000 && $next > 5000, 'And one in Markdown Folders (' . bts_show($numbers(['folder']) + ['next' => $next]) . ')');
    $old = importers_text(importers_preview($site, $owner, 'old.zip', 'application/zip', importers_export_zip(['content/published/a.md' => $place('a', '')], '0.8.3', false)));
    bts_check(str_contains($old, 'It holds no tags of posts that were imported into that site. To bring them along, upgrade that site first, then export it again.'), 'The preview of an export made by an earlier version says that it holds no tags of imported posts');
    bts_site_stop($site);
});

/** A WordPress export of one item for each [id, type, title, html, name, status, extra elements]. */
function importers_wordpress_items(array $items): string
{
    $cd = static fn(string $value): string => '<![CDATA[' . $value . ']]>';
    $xml = '';
    foreach ($items as [$id, $type, $title, $html, $name, $status, $more]) {
        $gmt = $status === 'publish' ? '2023-05-07 01:30:00' : '0000-00-00 00:00:00';
        $xml .= "<item><title>{$cd($title)}</title><content:encoded>{$cd($html)}</content:encoded><wp:post_id>{$id}</wp:post_id><wp:post_date>{$cd('2023-05-06 21:30:00')}</wp:post_date><wp:post_date_gmt>{$cd($gmt)}</wp:post_date_gmt>"
            . "<wp:post_name>{$cd($name)}</wp:post_name><wp:status>{$cd($status)}</wp:status><wp:post_type>{$cd($type)}</wp:post_type>{$more}</item>\n";
    }
    return '<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/"><channel><wp:wxr_version>1.2</wp:wxr_version>' . $xml . '</channel></rss>';
}

// The sites here use names every PHP lists: an alias such as America/Indianapolis
// is missing from some systems' time zone data, and the site is then on UTC.
bts_section('WordPress text, pictures and players through one converter (Work 86C)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'America/New_York']);
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);
    $u = 'https://images.example';
    $attached = static fn(int $id, string $file, string $parent, int $order): array => [$id, 'attachment', $file, '', $file, 'inherit', "<wp:post_parent>{$parent}</wp:post_parent><wp:menu_order>{$order}</wp:menu_order><wp:attachment_url>{$GLOBALS['importers_u']}/{$file}</wp:attachment_url>"];
    $GLOBALS['importers_u'] = $u;
    $block = "<!-- wp:paragraph --><p>We <strong>walked</strong> to the <em>harbor</em>, <code>x_y</code>.</p><!-- /wp:paragraph -->\n"
        . "<figure><a href=\"$u/full.jpg\"><img src=\"$u/linked.jpg\" alt=\"Linked boats\"/></a><figcaption>Old harbor</figcaption></figure>\n"
        . "<figure><img src='$u/single.jpg' alt='Single' title='Evening'/></figure>\n<p><a href='https://example.com/q'>quoted</a> and <img src=$u/bare.jpg alt=Bare></p>\n"
        . "<blockquote><p>Ships are safe.</p></blockquote>\n<pre class=\"wp-block-code\"><code># deploy\ndef f(a):\n    return a\n\n\n    done</code></pre>\n"
        . "<figure><video controls src=\"$u/clip.mp4\"></video></figure>\n<figure><audio controls src=\"$u/talk.mp3\"></audio></figure>\n<p><iframe src=\"//player.example/v/1\"></iframe></p>\n<p>A note <a href=\"https://example.com/n\">[1]</a>.</p>\n"
        . "<a href=\"https://example.com/card\"><div>A linked card</div></a>";
    $classic = "First line.\nSecond line.<br />\nThird line.\n\n[caption id=\"attachment_14\" width=\"300\"]<img src=\"$u/caption.jpg\" alt=\"In a caption\" /> The boat in 1999[/caption]\n\n[gallery ids=\"15,16,99\"]\n\n[video]\n\n[audio mp3=\"$u/song.mp3\"][/audio]\n\n[contact-form id=\"1\"]\n\n<code>[gallery]</code>\n\n<iframe src=\"https://player.example/open\">\n\nLast line.";
    $gallery = "[gallery]";
    $xml = importers_wordpress_items([
        $attached(15, 'g1.jpg', '2', 2), $attached(16, 'g2.jpg', '2', 1), $attached(17, 'mine.mp4', '2', 0), $attached(21, 'a1.jpg', '3', 2), $attached(22, 'a2.jpg', '3', 1),
        [1, 'post', 'Blocks', $block, 'blocks', 'publish', ''],
        [2, 'post', 'Classic', $classic, 'classic', 'publish', ''],
        [3, 'post', 'Gallery only', $gallery, 'gallery-only', 'publish', ''],
        [4, 'post', 'Gone', '[gallery ids="404"]', 'gone', 'publish', ''],
    ]);
    $preview = importers_preview($site, $owner, 'wp.xml', 'text/xml', $xml);
    bts_check(str_contains(importers_text($preview), 'Its featured image') === false && str_contains(importers_text($preview), '2 photo(s), video(s) or sound file(s) that posts show are not in this file'), 'The preview counts what the file doesn\'t hold');
    $done = importers_confirm($site, $owner, $preview, ['target_status' => 'published', 'media_policy' => 'remote']);
    $said = importers_text(bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $done['location']), $owner));
    bts_check(str_contains($said, '2 photo(s) or other media file(s) could not be imported') && str_contains($said, '1 item(s) hold no text'), 'The result counts them, and names the post left with nothing: ' . bts_show($said));
    $bodies = importers_bodies($site, ['blocks', 'classic', 'gallery-only']);
    $b = (string)($bodies['blocks'] ?? '');
    bts_check_same($b, implode("\n\n", [
        'We **walked** to the *harbor*, `x_y`.',
        "[![Linked boats]($u/linked.jpg)]($u/full.jpg)", 'Old harbor',
        "![Single]($u/single.jpg \"Evening\")",
        "[quoted](https://example.com/q) and ![Bare]($u/bare.jpg)",
        '> Ships are safe.',
        "```\n# deploy\ndef f(a):\n    return a\n\n\n    done\n```",
        "[$u/clip.mp4]($u/clip.mp4)", "[$u/talk.mp3]($u/talk.mp3)", '[https://player.example/v/1](https://player.example/v/1)',
        'A note [(1)](https://example.com/n).',
        '[A linked card](https://example.com/card)',
    ]), 'A block post keeps its pictures, links, quotes, code and players');
    $html = bts_request($site, '/stream/blocks/', $owner)['body'];
    bts_check(str_contains($html, '<strong>walked</strong>') && str_contains($html, '<em>harbor</em>') && str_contains($html, '<code>x_y</code>') && str_contains($html, "# deploy\ndef f(a):\n    return a") && preg_match('#<a href="[^"]*full\.jpg"><img[^>]*alt="Linked boats"#', $html) === 1, 'The public page shows them so');
    bts_check_same((string)($bodies['classic'] ?? ''), implode("\n\n", [
        "First line.  \nSecond line.  \nThird line.",
        "![In a caption]($u/caption.jpg)", 'The boat in 1999',
        "![Image]($u/g1.jpg)", "![Image]($u/g2.jpg)",
        "[$u/mine.mp4]($u/mine.mp4)",
        "[$u/song.mp3]($u/song.mp3)",
        '[contact-form id="1"]', '`[gallery]`',
        '[https://player.example/open](https://player.example/open)', 'Last line.',
    ]), 'A classic post keeps its lines, captions, galleries and players, and other shortcodes');
    bts_check_same((string)($bodies['gallery-only'] ?? ''), "![Image]($u/a2.jpg)\n\n![Image]($u/a1.jpg)", 'A bare gallery shows the post\'s own pictures, in their order');

    // What a code block would hide, words in brackets, and pictures a page loads late.
    $odd = "<!-- wp:verse --><pre class=\"wp-block-verse\">Roses <a href=\"https://example.com/poem\">here</a>\nViolets</pre><!-- /wp:verse -->\n<pre><img src=\"$u/inpre.jpg\" alt=\"In pre\"></pre>\n<pre><code>see <a href=\"https://example.com/d\">docs</a></code></pre>\n<ul><li><pre><a href=\"https://example.com/l\">listed</a></pre></li></ul>\n<p>[Video] A clip, [audio/visual] kit, [[gallery]].</p>\n<p><img src=\"data:image/gif;base64,R0\" data-src=\"$u/lazy.jpg\" alt=\"Lazy [gallery]\"></p>\n<p><em>" . str_repeat('long ', 120000) . "</em></p>";
    importers_import($site, $owner, 'odd.xml', 'text/xml', importers_wordpress_items([[40, 'post', 'Odd', $odd, 'odd', 'publish', '']]));
    $stored = (string)(importers_bodies($site, ['odd'])['odd'] ?? '');
    bts_check_same(substr($stored, 0, (int)strpos($stored, '*long')), implode("\n\n", [
        "Roses [here](https://example.com/poem)  \nViolets", "![In pre]($u/inpre.jpg)", "```\nsee docs\n```", '[https://example.com/d](https://example.com/d)', '- [listed](https://example.com/l)',
        '[Video] A clip, [audio/visual] kit, [[gallery]].', "![Lazy (gallery)]($u/lazy.jpg)",
    ]) . "\n\n", 'Verse, preformatted text, words in brackets and late pictures keep what they hold');
    bts_check(strlen($stored) > 600000 && str_ends_with(rtrim($stored), 'long*'), 'A very long run of italics keeps its text (' . strlen($stored) . ' bytes)');

    // Copied into Media: a picture that is a link is copied and counted, and keeps its title.
    importers_import($site, $owner, 'copy.xml', 'text/xml', importers_wordpress_items([[30, 'post', 'Copy', "<p><a href=\"$u/full.jpg\"><img src=\"$u/one.jpg\" alt=\"One\" title=\"Dusk\"></a></p>\n<pre><code>a\n\n\n\nb</code></pre>", 'copy', 'publish', '']]), ['media_policy' => 'import']);
    $copy = (string)(importers_bodies($site, ['copy'])['copy'] ?? '');
    bts_check(preg_match('#^\[!\[One\]\(/media/[^)\s]+\.png "Dusk"\)\]\(https://images\.example/full\.jpg\)\n\n```\na\n\n\n\nb\n```$#', $copy) === 1, 'Import media into Media copies a linked picture with its title, and leaves a code block\'s blank lines: ' . bts_show($copy));

    // An address without quotes ends at a space, as a browser reads it (Work 88B).
    $bare = "<p><a href=$u/?p=12&q=a=b title=Old>Old</a> and <img src=$u/i.png?w=9 alt=Dusk> end</p>";
    importers_import($site, $owner, 'bare.xml', 'text/xml', importers_wordpress_items([[32, 'post', 'Bare', $bare, 'bare', 'publish', '']]));
    importers_import($site, $owner, 'bare.json', 'application/json', (string)json_encode([['title' => 'Bare blocks', 'slug' => 'bare-blocks', 'body' => $bare], ['title' => 'Bare inline', 'slug' => 'bare-inline', 'body' => strip_tags($bare, '<a><img>')]]));
    bts_check_same(importers_bodies($site, ['bare', 'bare-blocks', 'bare-inline']), array_fill_keys(['bare', 'bare-blocks', 'bare-inline'], "[Old]($u/?p=12&q=a=b \"Old\") and ![Dusk]($u/i.png?w=9) end"), 'An address without quotes keeps what follows its first "="');

    // A JSON body keeps bold, italics and code, with or without blocks.
    importers_import($site, $owner, 'marks.json', 'application/json', (string)json_encode([['title' => 'Blocks', 'slug' => 'json-blocks', 'body' => '<p><b>One</b> <i>two</i> <code>a_b_c</code></p>'], ['title' => 'Inline', 'slug' => 'json-inline', 'body' => 'un<b>believ</b>able, <b><i>both</i></b>, <i><b>both</b></i>, <code>Vec&lt;T&gt;</code><br>next <strong>2*3</strong>']]));
    bts_check_same(importers_bodies($site, ['json-blocks', 'json-inline']), ['json-blocks' => '**One** *two* `a_b_c`', 'json-inline' => "un**believ**able, **_both_**, ***both***, `Vec<T>`  \nnext 2*3"], 'A JSON body keeps bold, italics and code');

    // Bold in italics right before more italics, or after a space (Work 88B): the page shows them as it does those of a WordPress post.
    $beside = ['<em><strong>Note</strong></em><em>: read this</em> and more', '<i><b> Note</b></i> then text', 'x <i><b>Note </b></i>then', '<span><em>one</em></span><span><em>two</em></span>', '<strong><em>Note</em></strong><b>: read</b>', '<b>x</b><i><b>y</b></i>', '<strong><em>Note:</em></strong><strong> read <em>this</em> now</strong> please', '<i>one</i><b>a <i>b</i> c</b>', 'Hi <b> <br> </b>end', '<i><b><br>one<br></b></i>two', '<i><i><br></i> Note</i> then'];
    importers_import($site, $owner, 'beside.json', 'application/json', (string)json_encode(array_map(static fn(string $body, int $n): array => ['title' => 'Beside ' . $n, 'slug' => 'beside-' . $n, 'body' => $body], $beside, array_keys($beside))));
    bts_check_same(array_values(importers_bodies($site, array_map(static fn(int $n): string => 'beside-' . $n, array_keys($beside)))), ['***Note***_: read this_ and more', '***Note*** then text', 'x ***Note*** then', '*one*_two_', '**_Note_**__: read__', '**x**_**y**_', '**_Note:_** **read _this_ now** please', '*one***a _b_ c**', "Hi  \nend", "***one***  \ntwo", '*Note* then'], 'Marks side by side, and spaces inside two of them, read right in a JSON body without blocks');

    // Italics inside a word stay italics (Work 87): an underscore there is text, so asterisks mark them, in bold text too.
    $words = 'un<em>believ</em>able, <b>un<i>believ</i>able</b>, <i>a</i><i>b</i>c, <b>d</b><i>e</i>f, x<b>g <i>h</i>i</b>y, <b>go <a href="/a_b">l<i>in</i>k</a></b>, <b>in <i>all</i></b> max_input_vars';
    $marked = 'un*believ*able, **un*****believ*****able**, *ab*c, **d***e*f, x**g** ***h*****i**y, **go [l*in*k](/a_b)**, **in _all_** max_input_vars';
    importers_import($site, $owner, 'words.json', 'application/json', (string)json_encode([['title' => 'Word blocks', 'slug' => 'word-blocks', 'body' => '<p>' . $words . '</p>'], ['title' => 'Word inline', 'slug' => 'word-inline', 'body' => $words]]), ['target_status' => 'published']);
    importers_import($site, $owner, 'words.xml', 'text/xml', importers_wordpress_items([[31, 'post', 'Word press', '<p>' . $words . '</p><dl><dt>un<i>believ</i>able</dt><dd>So</dd></dl>', 'word-press', 'publish', '']]), ['target_status' => 'published']);
    bts_check_same(importers_bodies($site, ['word-blocks', 'word-inline', 'word-press']), ['word-blocks' => $marked, 'word-inline' => $marked, 'word-press' => $marked . "\n\n**un*****believ*****able**\n\nSo"], 'Italics inside a word are written with asterisks');
    importers_import($site, $owner, 'twice.json', 'application/json', (string)json_encode([['title' => 'Twice', 'slug' => 'twice', 'body' => '<b><i><strong>able</strong></i></b>, <i>a <em>b</em> c</i>']]));
    bts_check_same(importers_bodies($site, ['twice'])['twice'] ?? '', '**_able_**, *a b c*', 'Bold in bold, and italics in italics, are marked once');
    $reader = [];
    $page = bts_request($site, '/stream/word-press/', $reader)['body'];
    bts_check(str_contains($page, 'un<em>believ</em>able, <strong>un</strong><em><strong>believ</strong></em><strong>able</strong>, <em>ab</em>c, <strong>d</strong><em>e</em>f, x<strong>g</strong> <em><strong>h</strong></em><strong>i</strong>y, <strong>go <a href="/a_b">l<em>in</em>k</a></strong>, <strong>in <em>all</em></strong> max_input_vars'), 'The post shows them in italics');
    bts_site_stop($site);
});

bts_section('WordPress dates and addresses (Work 86C)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'America/New_York']);
    $owner = bts_login($site);
    $japanese = '東京の港を歩いた日のことを書いておきたいと思います';
    $long = strtolower(substr(rawurlencode($japanese), 0, 198));
    $rich = "<p>We <b>walked</b>.</p>\n<pre><code># x</code></pre>\n<p>[gallery ids=\"9\"]</p>";
    $xml = str_replace('<wp:post_date_gmt><![CDATA[2023-05-07 01:30:00]]></wp:post_date_gmt><wp:post_name><![CDATA[no-gmt]]>', '<wp:post_date_gmt><![CDATA[0000-00-00 00:00:00]]></wp:post_date_gmt><wp:post_name><![CDATA[no-gmt]]>', importers_wordpress_items([
        [1, 'post', 'No GMT', '<p>Words.</p>', 'no-gmt', 'publish', ''],
        [2, 'post', $japanese, '<p>港</p>', $long, 'publish', ''],
        [3, 'post', 'A draft of mine', $rich, '', 'draft', ''],
    ]));
    $preview = importers_preview($site, $owner, 'dates.xml', 'text/xml', $xml);
    bts_check(str_contains(importers_text($preview), '1 post(s) have an address written in another script, percent-encoded. Each gets an address by its date instead.'), 'The preview says that an address becomes one by date');
    importers_confirm($site, $owner, $preview, ['target_status' => 'original']);
    $rows = importers_rows($site, 'published_at');
    bts_check_same($rows['no-gmt'] ?? null, '2023-05-07 01:30:00', 'A published post without a GMT date gets its own, read on this site\'s clock');
    bts_check(isset($rows['post-2023-05-06']), 'The long percent-encoded address becomes one by the date (' . implode(', ', array_keys($rows)) . ')');

    // The same file once more, after the draft's text was stored another way, as by an earlier version.
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET content_body = 'We walked.' WHERE slug = 'a-draft-of-mine'");
    importers_import($site, $owner, 'dates.xml', 'text/xml', $xml, ['target_status' => 'original', 'duplicate_policy' => 'skip']);
    bts_check_same(array_keys(importers_rows($site)), array_keys($rows), 'Importing it again adds nothing, a draft without an address of its own included');
    // As an earlier version stored a draft without a title: under an address made of text it read another way.
    $untitled = importers_wordpress_items([[5, 'post', '', '<p>Harbor notes.</p>', '', 'draft', '']]);
    importers_import($site, $owner, 'untitled.xml', 'text/xml', $untitled, ['target_status' => 'original', 'duplicate_policy' => 'skip']);
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET slug = 'caption-id-x-harbor', content_body = '[caption id=x]Harbor notes[/caption]' WHERE slug = 'harbor-notes'");
    importers_import($site, $owner, 'untitled.xml', 'text/xml', $untitled, ['target_status' => 'original', 'duplicate_policy' => 'skip']);
    bts_check_same(count(importers_rows($site)), count($rows) + 1, 'A draft an earlier version stored under another address isn\'t added again');
    // Another draft made the same second: the same place in its file and no title, or the same title.
    foreach ([['other.xml', 5, '', 'Buy milk and bread.'], ['same-title.xml', 6, 'A draft of mine', 'Call the plumber tomorrow.']] as [$file, $id, $title, $words]) {
        importers_import($site, $owner, $file, 'text/xml', importers_wordpress_items([[$id, 'post', $title, '<p>' . $words . '</p>', '', 'draft', '']]), ['target_status' => 'original', 'duplicate_policy' => 'skip']);
    }
    bts_check_same(count(importers_rows($site)), count($rows) + 3, 'Another draft made the same second, with other words, comes in');
    // A gallery an earlier version kept as its shortcode, without a word, now reads as captions.
    $captioned = importers_wordpress_items([[61, 'attachment', 'h.jpg', '', 'h', 'inherit', '<wp:post_parent>7</wp:post_parent><excerpt:encoded><![CDATA[Boats at dawn]]></excerpt:encoded><wp:attachment_url>https://images.example/h.jpg</wp:attachment_url>'], [7, 'post', '', '[gallery ids="61"]', '', 'draft', '']]);
    importers_import($site, $owner, 'captioned.xml', 'text/xml', $captioned, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote']);
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET slug = 'gallery-ids-61', content_body = '[gallery ids=\"61\"]' WHERE content_body LIKE '%Boats at dawn%'");
    importers_import($site, $owner, 'captioned.xml', 'text/xml', $captioned, ['target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'remote']);
    bts_check_same(count(importers_rows($site)), count($rows) + 4, 'A gallery an earlier version kept as a shortcode isn\'t added again');

    // A "!" right before a link (Work 89) gets a space after it: without one, Markdown reads a picture. Each from WordPress and JSON.
    $both = static function (string $name, array $bodies) use ($site, $owner): array {
        $slugs = array_map(static fn(int $n): string => $name . '-' . $n, array_keys($bodies));
        importers_import($site, $owner, $name . '.json', 'application/json', (string)json_encode(array_map(static fn(string $slug, string $body): array => ['title' => 'Json ' . $slug, 'slug' => 'json-' . $slug, 'body' => $body], $slugs, $bodies)));
        importers_import($site, $owner, $name . '.xml', 'text/xml', importers_wordpress_items(array_map(static fn(int $n, string $slug, string $body): array => [900 + $n, 'post', 'Wp ' . $slug, $body, 'wp-' . $slug, 'publish', ''], array_keys($bodies), $slugs, $bodies)));
        $stored = importers_bodies($site, array_merge(...array_map(static fn(string $slug): array => ['json-' . $slug, 'wp-' . $slug], $slugs)));
        return array_map(static fn(string $from): array => array_map(static fn(string $slug): string => $stored[$from . '-' . $slug] ?? 'missing', $slugs), ['json', 'wp']);
    };
    $links = ['Look!<a href="' . $u . '/s">here</a>', 'Look!<span><a href="' . $u . '/s">here</a></span> now', '<b>Look!<a href="' . $u . '/s">here</a></b>', 'Look!<a href="' . $u . '/s"><img src="' . $u . '/i.png" alt="Dusk"></a>', 'Look!<b><a href="' . $u . '/s">here</a></b>', 'Look!<img src="' . $u . '/i.png" alt="Dusk">', '<code>a!</code><a href="' . $u . '/s">here</a>', '`a!<a href="' . $u . '/s">here</a>`'];
    $kept = ["Look! [here]($u/s)", "Look! [here]($u/s) now", "**Look! [here]($u/s)**", "Look! [![Dusk]($u/i.png)]($u/s)", "Look!**[here]($u/s)**", "Look!![Dusk]($u/i.png)", "`a!`[here]($u/s)", "`a![here]($u/s)`"];
    bts_check_same($both('after-mark', $links), [$kept, $kept], 'A "!" right before a link leaves it a link, and one before a picture stays');

    // Bold and italics side by side (Work 89) come out of a WordPress post as they do of a JSON file, and italics right after italics in bold are one.
    $shapes = ['<span><i>one</i></span><span><i>two</i></span>', '<i><b>one</b></i><i><b>two</b></i>', '<b><i>one</i></b><b><i>two</i></b>', '<b>so <i>one</i><i>two</i><i>three</i></b>', '<span><b>one</b></span><b>two</b>', '<i>one</i> <span><i>two</i></span>'];
    $kept = ['*one*_two_', '***one***_**two**_', '**_one_****_two_**', '**so _onetwothree_**', '**one**__two__', '*one* *two*'];
    bts_check_same($both('side', $shapes), [$kept, $kept], 'Italics and bold side by side show without their asterisks, from WordPress as from JSON');

    // Italics in italics (Work 93) are the outer ones', as bold in bold is. Where those can't have marks, for a star in their text, the ones in them keep theirs.
    $nested = ['We <em>d <i>e</i> f</em> now', '<i><em>a</em> b</i> c', '<em>a <b>b <i>c</i></b> d</em>', '<b>x <em>d <i>e</i> f</em></b>', '<em>a <a href="' . $u . '/s">b <i>c</i></a> d</em>', '<i>a <em>b <i>c</i> d</em> e</i>', '<em>2 * 3 <i>e</i></em>'];
    $kept = ['We *d e f* now', '*a b* c', '*a **b c** d*', '**x _d e f_**', "*a [b c]($u/s) d*", '*a b c d e*', '2 * 3 *e*'];
    bts_check_same($both('nested', $nested), [$kept, $kept], 'Italics in italics stay whole, from WordPress as from JSON');
    importers_import($site, $owner, 'nested-block.json', 'application/json', (string)json_encode([['title' => 'Nested block', 'slug' => 'nested-block', 'body' => '<p>' . $nested[0] . '</p><ul><li>' . $nested[1] . '</li></ul>']]));
    bts_check_same(importers_bodies($site, ['nested-block']), ['nested-block' => "We *d e f* now\n\n- *a b* c"], 'And in a JSON body with blocks');

    // A hard space at either end of bold or italics (Work 89) goes outside the marks, and stays in the text.
    $hard = ['<i>&nbsp;A thought</i>', '<i>A thought&#160;</i>of mine', "x<b>\u{00A0}one&#xA0; </b>y", '<b><i>&nbsp;both</i></b>', '<i>a&nbsp;b</i>', 'x <code>&nbsp;go</code> y', '<i>x<br><span class="s">&nbsp;</span></i>after'];
    $space = "\u{00A0}";
    $kept = ["$space*A thought*", "*A thought*{$space}of mine", "x$space**one**$space y", "$space**_both_**", "*a{$space}b*", "x `{$space}go` y", "*x*  \n{$space}after"];
    bts_check_same($both('hard', $hard), [$kept, $kept], 'A hard space at either end of bold or italics goes outside the marks');
    $visitor = [];
    $body = bts_request($site, '/stream/wp-hard-0/', $visitor)['body'];
    bts_check(str_contains($body, '<p><em>A thought</em></p>') && !str_contains($body, '<li>A thought'), 'So a paragraph that begins with one is no list');
    importers_import($site, $owner, 'hard-list.xml', 'text/xml', importers_wordpress_items([[950, 'post', 'Hard list', '<ul><li><i>&nbsp;One</i><ul><li>Two</li></ul></li></ul>', 'hard-list', 'publish', '']]));
    bts_check_same(importers_bodies($site, ['hard-list']), ['hard-list' => "- *One*\n  - Two"], 'And a list item that begins with one keeps the list in it');

    // A published post without an address of its own, whose title the owner changed and whose text an earlier version read without its bold and code (Work 88B).
    $record = static fn(string $title, string $body, string $date = '2024-05-06T07:08:09Z'): array => ['title' => $title, 'body' => $body, 'date' => $date, 'status' => 'published'];
    $again = static function (array $records) use ($site, &$owner): int {
        $before = count(importers_rows($site));
        importers_import($site, $owner, 'again.json', 'application/json', (string)json_encode($records), ['target_status' => 'original', 'duplicate_policy' => 'skip']);
        return count(importers_rows($site)) - $before;
    };
    $first = $record('Harbor walk', 'We <b>walked</b> to the <code>old_pier</code> and back before the rain.');
    bts_check_same($again([$first]), 1, 'A JSON item without an address comes in');
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET title = 'My own title', content_body = 'We walked to the old_pier and back before the rain.' WHERE slug = 'harbor-walk'");
    bts_check_same([$again([$first]), $again([$first])], [0, 0], 'Imported again, it isn\'t added, with another title here and its text read another way');
    // Another one made the same second, with other words or beside it in the file, comes in.
    bts_check_same($again([$record('Harbor walk', 'Buy milk, bread and a new umbrella.')]), 1, 'One with other words that has its second and address comes in');
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "posts` WHERE slug = 'harbor-walk-2'");
    bts_check_same($again([$first, $record('Harbor walk', 'We <b>walked</b> to the old pier and saw the rain.')]), 2, 'Where the file has two of that second and address, neither is taken for the post that is here');
    bts_site_stop($site);
});

/** A Twitter/X archive ZIP: its tweets, its account, and its media files, inside $folder. */
function importers_x_archive(array $tweets, array $media, string $folder = ''): string
{
    $path = tempnam(sys_get_temp_dir(), 'bms-x-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString($folder . 'data/account.js', 'window.YTD.account.part0 = [{"account": {"accountId": "555", "username": "owner"}}]');
    $zip->addFromString($folder . 'data/tweets.js', 'window.YTD.tweets.part0 = ' . json_encode(array_map(static fn(array $tweet): array => ['tweet' => $tweet], $tweets), JSON_UNESCAPED_SLASHES));
    foreach ($media as $name => $bytes) {
        $zip->addFromString($folder . 'data/tweets_media/' . $name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    unlink($path);
    return $bytes;
}

bts_section('X archives: videos, photos from the archive, threads, and a folder (Work 86C)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);
    $image = imagecreatetruecolor(320, 240);
    ob_start();
    imagejpeg($image);
    $jpeg = (string)ob_get_clean();
    // A photo of 3 MB: 24 of them are past the 64 MB an earlier version took from an archive.
    $large = substr($jpeg, 0, -2) . str_repeat("\xff\xfe\xff\xff" . str_repeat('x', 65533), 45) . "\xff\xd9";
    $mp4 = "\0\0\0\x18ftypmp42\0\0\0\0mp42isom" . str_repeat("\0", 4000);
    $tweet = static function (int $id, string $text, array $more = [], array $media = []): array {
        $tweet = array_replace(['id_str' => (string)(1050118621198921000 + $id), 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => $text, 'entities' => ['urls' => []]], $more);
        foreach ($media as [$short, $name, $type]) {
            $tweet['entities']['media'][] = ['url' => $short, 'type' => 'photo', 'media_url_https' => 'https://pbs.twimg.com/media/' . $name];
            $tweet['extended_entities']['media'][] = ['url' => $short, 'type' => $type, 'media_url_https' => 'https://pbs.twimg.com/media/' . $name,
                'video_info' => ['variants' => [['url' => 'https://video.twimg.com/vid/720x720/clip-' . $id . '.mp4?tag=1']]]];
        }
        return $tweet;
    };
    $reply = static fn(int $to, string $user, string $name): array => ['in_reply_to_status_id_str' => (string)(1050118621198921000 + $to), 'in_reply_to_user_id_str' => $user, 'in_reply_to_screen_name' => $name];
    $tweets = [
        $tweet(1, "Line one\nLine two"),
        $tweet(2, 'A film https://t.co/v', [], [['https://t.co/v', 'still.jpg', 'video']]),
        $tweet(3, 'No film here https://t.co/w', [], [['https://t.co/w', 'gone.jpg', 'video']]),
        $tweet(4, 'Thread 2 of my own', $reply(1, '555', 'owner')),
        $tweet(5, 'A reply to my deleted post', $reply(900, '555', 'owner')),
        $tweet(6, '@bob yes', $reply(901, '777', 'bob')),
        $tweet(7, 'And after that', $reply(6, '555', 'owner')),
        $tweet(8, "Cut short\u{2026} https://t.co/c", ['entities' => ['urls' => [['url' => 'https://t.co/c', 'expanded_url' => 'https://twitter.com/i/web/status/1050118621198921008']]]]),
    ];
    $media = [(string)(1050118621198921002) . '-clip-2.mp4' => $mp4];
    for ($i = 100; $i < 124; $i++) {
        $tweets[] = $tweet($i, "Photo {$i} https://t.co/{$i}", [], [["https://t.co/{$i}", "B{$i}.jpg", 'photo']]);
        $media[(string)(1050118621198921000 + $i) . "-B{$i}.jpg"] = $large;
    }
    // Too large for this server's browser upload, so it goes in the import folder.
    @mkdir(bts_site($site)['root'] . '/_bonumark_stream/imports', 0700, true);
    file_put_contents(bts_site($site)['root'] . '/_bonumark_stream/imports/x.zip', importers_x_archive($tweets, $media, 'twitter-2024/'));
    $page = bts_request($site, '/admin/import.php', $owner);
    bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview', 'import_source' => 'folder', 'import_folder_file' => 'x.zip'], ['timeout' => 120]);
    $preview = bts_request($site, '/admin/import.php', $owner);
    $said = importers_text($preview);
    bts_check(str_contains($said, 'Prepared 30 Twitter/X post(s)'), 'An archive inside a folder is read');
    bts_check(str_contains($said, 'Left out 2 reply(ies) to other people') && str_contains($said, '1 video(s) or GIF(s) that the archive doesn\'t hold') && str_contains($said, '1 post(s) end cut short, with a link back to X'), 'The preview counts the replies, videos and cut posts: ' . substr((string)strstr($said, 'Importer warnings'), 0, 900));
    bts_check_same(glob(bts_site($site)['root'] . '/_bonumark_stream/import-staging/*/*.jpg') ?: [], [], 'The preview copies no photo out of the archive');
    for ($step = 0; $step < 20; $step++) {
        $done = importers_confirm($site, $owner, $preview, ['target_status' => 'published', 'media_policy' => 'import']);
        $preview = bts_request($site, '/admin/import.php', $owner);
        if (!str_contains($preview['body'], 'Continue Import')) {
            break;
        }
    }
    $bodies = importers_bodies($site, array_map(static fn(int $i): string => 'twitter-x-' . (1050118621198921000 + $i), array_merge([1, 2, 3, 4, 5, 8], range(100, 123))));
    $body = static fn(int $i): string => (string)($bodies['twitter-x-' . (1050118621198921000 + $i)] ?? '');
    bts_check(preg_match('#^A film\n\n\[Tweet video\]\(/media/[^)\s]+\.mp4\)$#', $body(2)) === 1, 'A video comes from the archive and plays: ' . bts_show($body(2)));
    bts_check(str_contains(bts_request($site, '/stream/twitter-x-1050118621198921002/', $owner)['body'], '<video controls'), 'Its page has a player');
    bts_check(str_contains($body(3), '](https://pbs.twimg.com/media/gone.jpg)') || str_contains($body(3), '/media/'), 'One whose video is not in the archive keeps its still picture: ' . bts_show($body(3)));
    $own = 0;
    for ($i = 100; $i < 124; $i++) {
        $own += preg_match('#!\[[^\]]*\]\(/media/#', $body($i)) === 1 ? 1 : 0;
    }
    bts_check_same($own, 24, 'All 24 photos of 3 MB come from the archive');
    bts_check($body(1) === "Line one  \nLine two" && $body(4) === 'Thread 2 of my own' && $body(5) === 'A reply to my deleted post', 'A new line stays one, and the owner\'s own thread comes in: ' . bts_show([$body(1), $body(4), $body(5)]));
    $rows = importers_rows($site);
    bts_check(!isset($rows['twitter-x-1050118621198921006']) && !isset($rows['twitter-x-1050118621198921007']), 'Replies to others, and what follows them, stay out');
    bts_check_same(glob(bts_site($site)['root'] . '/_bonumark_stream/import-staging/*/*') ?: [], [], 'Once the import ends, nothing is left of what was staged');
    bts_site_stop($site);
});

bts_section('Bluesky: threads, quotes, videos, likes, a cut file, and a new time zone (Work 86C)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'America/New_York', 'php_ini' => ['memory_limit=128M']]);
    $owner = bts_login($site);
    $head = static fn(int $major, int $n): string => $n < 24 ? chr(($major << 5) | $n) : ($n < 256 ? chr(($major << 5) | 24) . chr($n) : ($n < 65536 ? chr(($major << 5) | 25) . pack('n', $n) : chr(($major << 5) | 26) . pack('N', $n)));
    $cbor = static function (mixed $value) use (&$cbor, $head): string {
        if (is_int($value)) {
            return $head(0, $value);
        }
        if (is_string($value)) {
            return $head(3, strlen($value)) . $value;
        }
        $out = $head(5, count($value));
        foreach ($value as $key => $item) {
            $out .= $cbor((string)$key) . $cbor($item);
        }
        return $out;
    };
    $base32 = static function (string $bytes): string {
        $bits = '';
        foreach (str_split($bytes) as $byte) {
            $bits .= sprintf('%08b', ord($byte));
        }
        $out = '';
        foreach (str_split($bits, 5) as $five) {
            $out .= 'abcdefghijklmnopqrstuvwxyz234567'[bindec(str_pad($five, 5, '0'))];
        }
        return 'b' . $out;
    };
    $blocks = '';
    $record = static function (array $value) use (&$blocks, $cbor, $base32): string {
        $data = $cbor($value);
        $cid = "\x01\x71\x12\x20" . hash('sha256', $data, true);
        $blocks .= importers_varint(strlen($cid) + strlen($data)) . $cid . $data;
        return $base32($cid);
    };
    $ref = static fn(string $did, string $cid): array => ['cid' => $cid, 'uri' => 'at://' . $did . '/app.bsky.feed.post/3k'];
    $post = static fn(string $text, array $more = []): array => ['$type' => 'app.bsky.feed.post', 'text' => $text, 'createdAt' => '2024-06-01T02:00:00.000Z'] + $more;
    $record(['did' => 'did:plc:me', 'data' => 'root', 'rev' => '3k', 'version' => 3]);
    $first = $record($post("Line one\nline two"));
    $second = $record($post('Thread two', ['reply' => ['root' => $ref('did:plc:me', $first), 'parent' => $ref('did:plc:me', $first)]]));
    $record($post('@bob yes', ['reply' => ['root' => $ref('did:plc:bob', 'bbob'), 'parent' => $ref('did:plc:bob', 'bbob')]]));
    $toBob = $record($post('To bob under mine', ['reply' => ['root' => $ref('did:plc:me', $first), 'parent' => $ref('did:plc:bob', 'bbob2')]]));
    $record($post('After bob', ['reply' => ['root' => $ref('did:plc:me', $first), 'parent' => $ref('did:plc:me', $toBob)]]));
    $record($post('Quoting', ['embed' => ['$type' => 'app.bsky.embed.record', 'record' => $ref('did:plc:alice', 'balice')]]));
    $record($post('A film', ['embed' => ['$type' => 'app.bsky.embed.video']]));
    $header = $cbor(['version' => 1]);
    $car = importers_varint(strlen($header)) . $header . $blocks;
    $likes = '';
    for ($i = 0; $i < 100000; $i++) {
        $data = $cbor(['$type' => 'app.bsky.feed.like', 'subject' => ['cid' => 'bafyreigh2akiscaildcqabsyg3dfr6chu3fgpregiymsck7e7aqa4s52zy', 'uri' => sprintf('at://did:plc:ewvi7nxzyoun6zhxrhs64oiz/app.bsky.feed.post/3k%011d', $i)], 'createdAt' => '2024-05-01T12:00:00.000Z']);
        $likes .= importers_varint(36 + strlen($data)) . "\x01\x71\x12\x20" . hash('sha256', $data, true) . $data;
    }
    $preview = importers_preview($site, $owner, 'repo.car', 'application/octet-stream', $car . $likes);
    $said = importers_text($preview);
    bts_check(str_contains($said, 'Prepared 4 Bluesky post(s)'), '100,000 likes fit in 128 MB');
    bts_check(str_contains($said, 'Left out 3 Bluesky reply(ies) to other people') && str_contains($said, '1 post(s) quote another post') && str_contains($said, '1 video(s) are not in a CAR export'), 'The preview counts replies to others, quotes and videos');
    bts_check(!str_contains($said, 'ends early'), 'A whole file says nothing of an early end');
    importers_confirm($site, $owner, $preview, ['target_status' => 'published']);
    $bodies = array_map(static fn(array $row): string => trim($row['content_body']), bts_pdo()->query('SELECT content_body FROM `' . bts_site($site)['prefix'] . 'posts` ORDER BY content_body')->fetchAll(PDO::FETCH_ASSOC));
    bts_check_same($bodies, ['A film', "Line one  \nline two", 'Quoting', 'Thread two'], 'The owner\'s own thread comes in, each post as one of its own, and a new line stays one');

    $cut = importers_text(importers_preview($site, $owner, 'cut.car', 'application/octet-stream', substr($car, 0, strlen($car) - 40)));
    bts_check(str_contains($cut, 'This CAR file ends early'), 'A file cut short says so in the preview');

    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "settings` SET setting_value = 'Europe/Berlin' WHERE setting_key = 'timezone'");
    $config = bts_site($site)['root'] . '/_bonumark_stream/config.php';
    file_put_contents($config, str_replace("'America/New_York'", "'Europe/Berlin'", (string)file_get_contents($config)));
    importers_import($site, $owner, 'repo.car', 'application/octet-stream', $car, ['target_status' => 'published', 'duplicate_policy' => 'skip']);
    bts_check_same(count(importers_rows($site)), 4, 'After a change of time zone, the same file adds nothing');
    bts_site_stop($site);
});

bts_section('Long HTML is read in one pass (Work 86C)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    foreach (['comments left open' => '<p>a</p>' . str_repeat('<!--', 45000), 'a cell 1,000 columns wide' => '<table><tr><td colspan="1000">x</td></tr>' . str_repeat('<tr><td>y</td></tr>', 3000) . '</table>'] as $what => $html) {
        $started = microtime(true);
        $preview = importers_preview($site, $owner, 'long.json', 'application/json', (string)json_encode([['title' => 'Long', 'body' => $html]]));
        $took = microtime(true) - $started;
        bts_check(str_contains($preview['body'], 'name="preview_token"') && $took < 5, sprintf('An HTML body of %s is previewed at once (%.1f s)', $what, $took));
    }
    $started = microtime(true);
    $preview = importers_preview($site, $owner, 'long.xml', 'text/xml', importers_wordpress_items([[1, 'post', 'Long', str_repeat('<script>x', 40000) . str_repeat('<!--', 30000), 'long', 'publish', '']]));
    $took = microtime(true) - $started;
    bts_check(str_contains($preview['body'], 'name="preview_token"') && $took < 5, sprintf('A WordPress post of scripts and comments left open is previewed at once (%.1f s)', $took));
    $table = importers_preview($site, $owner, 'wide.json', 'application/json', (string)json_encode([['title' => 'Wide', 'slug' => 'wide', 'body' => '<table><tr><td colspan="1000">Head</td></tr><tr><td>a</td><td>b</td></tr></table>']]));
    importers_confirm($site, $owner, $table, ['target_status' => 'published']);
    bts_check_same(importers_bodies($site, ['wide'])['wide'] ?? '', "| Head |  |\n| --- | --- |\n| a | b |", 'A cell spans no further than the table is wide');
    bts_site_stop($site);
});

bts_section('A date still to come, code, brackets, a check-in, and what an import leaves (Work 87)', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    importers_download_double(bts_site($site)['root']);
    $owner = bts_login($site);
    $visitor = [];
    $prefix = bts_site($site)['prefix'];
    $said = static fn(array $done): string => importers_text(bts_request($site, (string)preg_replace('#^https?://[^/]+#', '', $done['location']), $owner));
    $status = static fn(): array => array_column(importers_statuses($site), 'status', 'slug');

    // An item whose own date is still to come isn't public with Publish immediately, from any format.
    $next = gmdate('Y-m-d\TH:i:s\Z', time() + 86400 * 30);
    $done = importers_import($site, $owner, 'ahead.json', 'application/json', (string)json_encode([['title' => 'Ahead', 'slug' => 'ahead', 'body' => 'Words of tomorrow.', 'date' => $next], ['title' => 'Past', 'slug' => 'past', 'body' => 'Words.', 'date' => '2024-03-01'], ['title' => 'Undated', 'slug' => 'undated', 'body' => 'Words.'], ['title' => 'Marked', 'slug' => 'marked', 'body' => 'Words.', 'date' => $next, 'status' => 'published']]), ['target_status' => 'published']);
    bts_check(str_contains($said($done), '2 item(s) have a date that is still to come, so they were imported as drafts: Ahead, Marked.'), 'The result names the items of a JSON file whose date is still to come');
    $done = importers_import($site, $owner, 'ahead-file.md', 'text/markdown', "---\ntitle: Ahead file\nslug: ahead-file\ndate: 2099-01-01\n---\nWords.\n", ['target_status' => 'published']);
    bts_check(str_contains($said($done), '1 item(s) have a date that is still to come, so they were imported as drafts: Ahead file.'), 'And that of an uploaded Markdown file');
    importers_import($site, $owner, 'now.json', 'application/json', (string)json_encode([['title' => 'Not kept', 'slug' => 'not-kept', 'body' => 'Words.', 'date' => $next]]), ['target_status' => 'published', 'preserve_dates' => '']);
    importers_import($site, $owner, 'planned.md', 'text/markdown', "---\ntitle: Planned\nslug: planned\nstatus: scheduled\nscheduled_at: \"2099-01-01T09:00:00Z\"\n---\nWords.\n");
    bts_check_same($status(), ['ahead' => 'draft', 'ahead-file' => 'draft', 'marked' => 'draft', 'not-kept' => 'draft', 'past' => 'published', 'planned' => 'scheduled', 'undated' => 'published'], 'Those are drafts, a scheduled one stays scheduled, and the others are public');
    bts_check(bts_request($site, '/stream/ahead/', $visitor)['status'] === 404 && !str_contains(bts_request($site, '/', $visitor)['body'], 'Words of tomorrow.'), 'A visitor finds no post with a date still to come');

    // A check-in's Markdown file uploaded by itself keeps its place, and shows of it what the file says.
    $file = static fn(string $slug, string $mode): string => "---\ntitle: \"{$slug}\"\nslug: {$slug}\ndate: 2026-01-02\nlocation_place_id: \"12\"\nlocation_name: \"The Harbor Cafe\"\nlocation_category: cafe\nlocation_area: Riverside\nlocation_locality: Paoli\nlocation_region: Indiana\nlocation_country: USA\nlocation_display_mode: {$mode}\n---\n\nCoffee.\n";
    foreach (['exact', 'city'] as $mode) {
        importers_import($site, $owner, "check-in-{$mode}.md", 'text/markdown', $file('check-in-' . $mode, $mode), ['target_status' => 'published']);
        bts_run($site, "file_put_contents(__DIR__ . '/_bonumark_stream/content/published/folder-{$mode}.md', \$arguments['text']);", ['text' => $file('folder-' . $mode, $mode)]);
    }
    $page = bts_request($site, '/admin/import-markdown.php', $owner);
    bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token($page['body'])]);
    $places = static function (string $slug) use ($site): array {
        $matter = json_decode((string)(bts_row($site, 'posts', 'slug = ?', [$slug])['content_front_matter'] ?? ''), true) ?: [];
        return array_filter($matter, static fn(string $key): bool => str_starts_with($key, 'location_'), ARRAY_FILTER_USE_KEY);
    };
    bts_check($places('check-in-exact') === $places('folder-exact') && $places('check-in-city') === $places('folder-city') && ($places('check-in-city')['location_name'] ?? '') === 'The Harbor Cafe', 'It keeps the place Markdown Folders keeps (' . bts_show($places('check-in-city')) . ')');
    $exact = bts_request($site, '/stream/check-in-exact/', $visitor)['body'];
    $city = bts_request($site, '/stream/check-in-city/', $visitor)['body'];
    bts_check(str_contains($exact, 'The Harbor Cafe') && str_contains($city, 'Paoli'), 'Its page shows the place, or the city, as the file says');
    bts_check(!str_contains($city, 'The Harbor Cafe') && !str_contains($city, 'Riverside'), 'A place the file hides is not on its page');

    // A mode the site doesn't know shows the least, the city alone, uploaded or from Markdown Folders. No mode is the place's name and city, as before (Work 88B).
    foreach (['hidden' => 'hidden', 'none' => ''] as $name => $mode) {
        importers_import($site, $owner, "check-in-{$name}.md", 'text/markdown', $file('check-in-' . $name, $mode), ['target_status' => 'published']);
        bts_run($site, "file_put_contents(__DIR__ . '/_bonumark_stream/content/published/folder-{$name}.md', \$arguments['text']);", ['text' => $file('folder-' . $name, $mode)]);
    }
    bts_request($site, '/admin/import-markdown.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/import-markdown.php', $owner)['body'])]);
    foreach (['check-in-', 'folder-'] as $from) {
        $hidden = bts_request($site, '/stream/' . $from . 'hidden/', $visitor)['body'];
        bts_check(str_contains($hidden, 'Coffee.') && str_contains($hidden, 'Paoli') && !str_contains($hidden, 'The Harbor Cafe') && !str_contains($hidden, 'Riverside'), $from . 'hidden: a word the site doesn\'t know as the display mode shows the city alone');
        bts_check(str_contains(bts_request($site, '/stream/' . $from . 'none/', $visitor)['body'], 'The Harbor Cafe'), $from . 'none: a place without a display mode shows its name');
    }

    // The media choice leaves code as it is, and counts nothing in it.
    $u = 'https://images.example';
    $code = "Look:\n\n```\n![a]({$u}/block.jpg)\n\n\n\n[b]({$u}/b)\n```\n\nIn `![c]({$u}/span.jpg)` and\n\n> ```\n> ![d]({$u}/quoted.jpg)\n> ```\n\n![e]({$u}/shown.jpg) [`f`]({$u}/f)";
    foreach (['skip' => '', 'import' => '![e](/media/'] as $policy => $shown) {
        $preview = importers_preview($site, $owner, 'code.json', 'application/json', (string)json_encode([['title' => 'Code ' . $policy, 'slug' => 'code-' . $policy, 'markdown' => $code]]));
        bts_check(str_contains(importers_text($preview), 'Inline remote images detected: 1') && str_contains(importers_text($preview), 'Media handling (1 detected)'), 'The preview counts the one image that is not in code');
        $text = $said(importers_confirm($site, $owner, $preview, ['media_policy' => $policy]));
        $body = importers_bodies($site, ['code-' . $policy])['code-' . $policy] ?? '';
        $expected = str_replace("![e]({$u}/shown.jpg)", '#', $code);
        bts_check((string)preg_replace('#!\[e\]\(/media/[^)]+\)#', '#', $body) === ($policy === 'skip' ? str_replace('# [`f`]', ' [`f`]', $expected) : $expected), 'Code stays as it is with ' . $policy . ', and the image after it follows the choice: ' . bts_show($body));
        bts_check($policy === 'skip' || str_contains($text, 'Imported 1 image file(s).'), 'The result counts that one alone');
    }
    // A Bonumark export's photo that is left out, too.
    $export = "---\ntitle: \"Kept code\"\nslug: \"kept-code\"\nstatus: \"published\"\ncontent_type: \"stream\"\ndate: 2026-01-02\n---\n\n```\n![x](/media/2026/01/x.jpg)\n\n\n\nend\n```\n\n![x](/media/2026/01/x.jpg) shown\n";
    $manifest = (string)json_encode(['format_version' => 1, 'items' => [['path' => 'media/2026/01/x.jpg', 'original_filename' => 'x.jpg']]]);
    importers_import($site, $owner, 'code.zip', 'application/zip', importers_export_zip(['markdown/posts/published/kept-code.md' => $export, 'media/2026/01/x.jpg' => (string)file_get_contents(bts_site($site)['root'] . '/_bonumark_stream/import-download-double.png'), 'media-manifest.json' => $manifest]), ['media_policy' => 'skip']);
    bts_check_same(importers_bodies($site, ['kept-code'])['kept-code'] ?? '', "```\n![x](/media/2026/01/x.jpg)\n\n\n\nend\n```\n\n shown", 'A Bonumark export without its media keeps its code');

    // Square brackets around a link stay as the source has them (Work 88B), from WordPress and JSON, with blocks and without. A "!" before
    // them would make a picture of the link, so a space goes after it.
    $html = '<p>So it is [<a href="' . $u . '/s">source</a>], [see <b><a href="' . $u . '/t">that [one]</a></b> too], [note] and [<code>a[0]</code>] and [<img src="' . $u . '/p.jpg" alt="P">].</p><ul><li>[<a href="' . $u . '/l">1</a>]</li><li>[ ] <a href="' . $u . '/m">task</a></li></ul><p>As he said [sic][<a href="' . $u . '/s">source</a>], wow![see <a href="' . $u . '/t">this</a>], `![` and ![a] <a href="' . $u . '/v">b</a>.</p>';
    importers_import($site, $owner, 'brackets.xml', 'text/xml', importers_wordpress_items([[40, 'post', 'Brackets', $html, 'brackets', 'publish', '']]));
    bts_check_same(importers_bodies($site, ['brackets'])['brackets'] ?? '', $kept = "So it is [[source]({$u}/s)], [see **[that (one)]({$u}/t)** too], [note] and [`a[0]`] and [![P]({$u}/p.jpg)].\n\n- [[1]({$u}/l)]\n- [ ] [task]({$u}/m)\n\nAs he said [sic][[source]({$u}/s)], wow! [see [this]({$u}/t)], `![` and ![a] [b]({$u}/v).", 'Brackets around a link stay, and a space keeps a "!" from making a picture of it');
    $shows = '[<a href="' . $u . '/s">source</a>], [see <strong><a href="' . $u . '/t">that (one)</a></strong> too], [note]';
    $page = (string)bts_request($site, '/stream/brackets/', $visitor)['body'];
    bts_check(str_contains($page, 'So it is ' . $shows) && str_contains($page, 'As he said [sic][<a href="' . $u . '/s">source</a>], wow! [see <a href="' . $u . '/t">this</a>], <code>![</code> and ![a] <a href="' . $u . '/v">b</a>.'), 'The post shows them around the link');
    $inline = 'As he said [sic][<a href="' . $u . '/s">source</a>], wow![see <a href="' . $u . '/t">this</a>], and ![Mine](' . $u . '/m.png) and <a href="' . $u . '/v">b [c</a>.';
    importers_import($site, $owner, 'brackets.json', 'application/json', (string)json_encode([['title' => 'Blocks', 'slug' => 'json-brackets', 'body' => str_replace('that [one]', 'that (one)', $html)], ['title' => 'Inline', 'slug' => 'json-inline-brackets', 'body' => $inline]]));
    bts_check_same(importers_bodies($site, ['json-brackets', 'json-inline-brackets']), ['json-brackets' => $kept, 'json-inline-brackets' => "As he said [sic][[source]({$u}/s)], wow! [see [this]({$u}/t)], and ![Mine]({$u}/m.png) and [b (c]({$u}/v)."], 'They stay in a JSON body too, and a picture written as Markdown is one still');

    // Those between two backticks of its text stay as they are, whatever they stand around.
    $ticks = '<p>Use `$list[0]` in PHP.</p><p>It`s [one] and it`s [two].</p><p>A `[<a href="' . $u . '/s">b</a>]` c.</p>';
    importers_import($site, $owner, 'ticks.xml', 'text/xml', importers_wordpress_items([[41, 'post', 'Ticks', $ticks, 'ticks', 'publish', '']]));
    bts_check_same(importers_bodies($site, ['ticks'])['ticks'] ?? '', "Use `\$list[0]` in PHP.\n\nIt`s [one] and it`s [two].\n\nA `[[b]({$u}/s)]` c.", 'Brackets between backticks stay');

    // Once an import is over, the archive it kept goes, and its list stays.
    $staged = static fn(): array => array_map(static fn(string $path): string => basename($path), glob(bts_site($site)['root'] . '/_bonumark_stream/import-staging/*/{source.zip,archive.json}', GLOB_BRACE) ?: []);
    $tweet = static fn(int $id, string $name): array => ['id_str' => (string)(1050118621198921000 + $id), 'created_at' => 'Wed Oct 10 20:19:24 +0000 2018', 'full_text' => "Post {$id} https://t.co/p", 'entities' => ['urls' => [], 'media' => [['url' => 'https://t.co/p', 'type' => 'photo', 'media_url_https' => 'https://pbs.twimg.com/media/' . $name]]]];
    $jpeg = (string)file_get_contents(bts_site($site)['root'] . '/_bonumark_stream/import-download-double.png');
    $archive = static fn(int $first): string => importers_x_archive([$tweet($first, 'good.png'), $tweet($first + 1, 'bad.jpg')], [(1050118621198921000 + $first) . '-good.png' => $jpeg, (1050118621198921001 + $first) . '-bad.jpg' => 'not a picture']);
    $preview = importers_preview($site, $owner, 'x.zip', 'application/zip', $archive(500));
    $kept = $staged();
    sort($kept);
    bts_check_same($kept, ['archive.json', 'source.zip'], 'While the import runs, the X archive and its list are kept');
    $text = $said(importers_confirm($site, $owner, $preview, ['media_policy' => 'import']));
    bts_check(str_contains($text, '1 photo(s) or other media file(s) could not be imported') && str_contains($text, 'media not copied (1)') && str_contains($text, 'Clear Preview'), 'The result lists the photo that can\'t be used (' . $text . ')');
    bts_check_same($staged(), [], 'The archive and its list are gone');
    $list = importers_text(bts_request($site, '/admin/import.php?items=media', $owner));
    bts_check(str_contains($list, 'Some of its media was not copied.') && str_contains($list, 'Post 501'), 'The list stays, and works without the archive');
    // The same step sent again, as from a tab left open, writes nothing twice.
    $posts = count(importers_statuses($site));
    importers_confirm($site, $owner, $preview, ['media_policy' => 'import']);
    bts_check(count(importers_statuses($site)) === $posts, 'Confirmed again from a page left open, no post is made twice');

    // So it does when posts failed for a reason that could pass, and when posts before the chosen start were not imported (Work 88B). The list stays, and
    // a page left open is told that the import is finished.
    $preview = importers_preview($site, $owner, 'x.zip', 'application/zip', $archive(600));
    bts_pdo()->exec("ALTER TABLE `{$prefix}posts` ADD COLUMN not_given INT NOT NULL");
    $text = $said(importers_confirm($site, $owner, $preview, ['media_policy' => 'import']));
    bts_pdo()->exec("ALTER TABLE `{$prefix}posts` DROP COLUMN not_given");
    bts_check(str_contains($text, '2 item(s) could not be imported') && $staged() === [], 'The archive goes when posts failed (' . bts_show($staged()) . ')');
    $text = $said(importers_confirm($site, $owner, $preview, ['media_policy' => 'import']));
    bts_check(str_contains($text, 'This import is finished, and its file is no longer on the server.') && importers_bodies($site, ['twitter-x-1050118621198921600']) === [] && str_contains($text, 'not imported (2)'), 'Confirmed again from a page left open, it says so, writes nothing, and the list is there still');
    $preview = importers_preview($site, $owner, 'x.zip', 'application/zip', $archive(700));
    $text = $said(importers_confirm($site, $owner, $preview, ['media_policy' => 'import', 'range_start' => '2']));
    bts_check(str_contains($text, '1 item(s) before the chosen start item were not imported.') && $staged() === [], 'And when posts before the chosen start were not imported');

    // An import that isn't over keeps it, and Continue Import copies the photos.
    $preview = importers_preview($site, $owner, 'x.zip', 'application/zip', $archive(800));
    importers_confirm($site, $owner, $preview, ['media_policy' => 'import', 'batch_size' => '1']);
    bts_request($site, '/admin/import.php', $owner);
    bts_check(count($staged()) === 2, 'After a batch, with posts still to come, it is kept');
    $page = bts_request($site, '/admin/import.php', $owner);
    importers_confirm($site, $owner, $page, ['media_policy' => 'import', 'batch_size' => '1', 'range_start' => '2']);
    bts_check($staged() === [] && count(importers_bodies($site, ['twitter-x-1050118621198921800', 'twitter-x-1050118621198921801'])) === 2, 'The next batch goes on, and after the last it goes');

    // A step that stopped right behind the last post leaves it until Import is opened.
    $preview = importers_preview($site, $owner, 'x.zip', 'application/zip', $archive(900));
    bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/importers.php'; \$preview = bms_import_preview_find(\$pdo->query('SELECT token FROM ' . bms_table('import_previews') . ' ORDER BY id DESC LIMIT 1')->fetchColumn());"
        . " bms_import_commit_step(\$preview, bms_import_commit_context('published', true, 'skip', 'import', [], false, [], (int)\$preview['id']), 1, 0, microtime(true) + 60);");
    bts_check(count($staged()) === 2 && count(importers_bodies($site, ['twitter-x-1050118621198921900', 'twitter-x-1050118621198921901'])) === 2, 'A step stopped behind the last post leaves the archive');
    $page = bts_request($site, '/admin/import.php', $owner);
    bts_check($staged() === [] && !str_contains($page['body'], 'name="preview_token"') && str_contains(importers_text($page), 'Post 900'), 'It goes when Import is opened, and the list of its items stays');

    // A Bonumark export: one item that can't be imported, and one address that is taken.
    $post = static fn(string $title, string $slug): string => "---\ntitle: \"{$title}\"\nslug: \"{$slug}\"\nstatus: \"published\"\ncontent_type: \"stream\"\ndate: 2026-01-02\n---\n\nWords.\n";
    $text = $said(importers_import($site, $owner, 'site.zip', 'application/zip', importers_export_zip(['markdown/posts/published/past.md' => $post('Past', 'past'), 'markdown/posts/published/long.md' => $post(str_repeat('Long ', 60), 'long'), 'media/2026/01/x.jpg' => $jpeg, 'media-manifest.json' => $manifest])));
    bts_check(str_contains($text, 'could not be imported') && str_contains($text, 'got another address (1)') && $staged() === [], 'A Bonumark export that leaves a list is gone too (' . bts_show($staged()) . ')');

    // A photo of an export that can't be restored is left out, as one from X is (Work 88B): a post that was only that photo is a draft, and is named. A link to such a file stays, and
    // so does a photo the export lists without its file, which a Markdown export never holds.
    $broken = static fn(string $slug, string $more, string $body): string => "---\ntitle: \"{$slug}\"\nslug: \"{$slug}\"\nstatus: \"published\"\ncontent_type: \"stream\"\ndate: 2026-01-02\n{$more}---\n\n{$body}\n";
    $posts = ['only-photo' => $broken('only-photo', "featured_media: \"/media/2026/01/broken.jpg\"\n", ''), 'only-image' => $broken('only-image', '', '![B](/media/2026/01/broken.jpg)'), 'with-words' => $broken('with-words', "featured_media: \"/media/2026/01/broken.jpg\"\nmedia_gallery: [\"/media/2026/01/broken.jpg\", \"/media/2026/01/good.png\"]\n", 'Words ![B](/media/2026/01/broken.jpg) and [a file](/media/2026/01/broken.jpg), `![B](/media/2026/01/broken.jpg)`.'),
        'not-held' => $broken('not-held', '', '![M](/media/2026/01/missing.jpg)'), 'linked' => $broken('linked', '', "[a file](/media/2026/01/broken.jpg)\n\n\nEnd.")];
    $files = ['media/2026/01/broken.jpg' => 'not a picture', 'media/2026/01/good.png' => $jpeg, 'media-manifest.json' => (string)json_encode(['format_version' => 1, 'items' => array_map(static fn(string $name): array => ['path' => 'media/2026/01/' . $name, 'original_filename' => $name], ['broken.jpg', 'good.png', 'missing.jpg'])])];
    foreach ($posts as $slug => $markdown) { $files["markdown/posts/published/{$slug}.md"] = $markdown; }
    $text = $said(importers_import($site, $owner, 'broken.zip', 'application/zip', importers_export_zip($files)));
    bts_check(str_contains($text, '2 item(s) hold no text and nothing else to show, so they are drafts: ') && str_contains($text, 'only-photo') && str_contains($text, 'only-image') && str_contains($text, 'media not copied (3)'), 'The result names the posts that were only a photo that can\'t be restored, and counts those it was taken out of (' . $text . ')');
    bts_check_same(array_intersect_key($status(), $posts), ['linked' => 'published', 'not-held' => 'published', 'only-image' => 'draft', 'only-photo' => 'draft', 'with-words' => 'published'], 'Those two are drafts');
    $stored = importers_bodies($site, array_keys($posts));
    ksort($stored);
    bts_check_same($stored, ['linked' => "[a file](/media/2026/01/broken.jpg)\n\n\nEnd.", 'not-held' => '![M](/media/2026/01/missing.jpg)', 'only-image' => '', 'only-photo' => '', 'with-words' => 'Words  and [a file](/media/2026/01/broken.jpg), `![B](/media/2026/01/broken.jpg)`.'], 'The photo goes, and words, links and code stay');
    $matter = json_decode((string)(bts_row($site, 'posts', 'slug = ?', ['with-words'])['content_front_matter'] ?? ''), true) ?: [];
    bts_check_same([$matter['featured_media'] ?? null, $matter['media_gallery'] ?? []], ['/media/2026/01/good.png', ['/media/2026/01/good.png']], 'Of a gallery of two, the photo that was restored stays');
    // Where the site has a file at the photo's address, as after an earlier import, the post keeps the photo.
    bts_run($site, "@mkdir(__DIR__ . '/media/2020/03', 0755, true); copy(__DIR__ . '/_bonumark_stream/import-download-double.png', __DIR__ . '/media/2020/03/here.jpg');");
    importers_import($site, $owner, 'here.zip', 'application/zip', importers_export_zip(['markdown/posts/published/here.md' => $broken('here', '', '![H](/media/2020/03/here.jpg)'), 'media/2020/03/here.jpg' => 'not a picture', 'media-manifest.json' => (string)json_encode(['format_version' => 1, 'items' => [['path' => 'media/2020/03/here.jpg', 'original_filename' => 'here.jpg']]])]));
    bts_check(($status()['here'] ?? '') === 'published' && (importers_bodies($site, ['here'])['here'] ?? '') === '![H](/media/2020/03/here.jpg)', 'A photo the site has at its address stays when the export\'s copy is broken');
    bts_site_stop($site);
});

/**
 * Stand-ins for the servers a temporary application asks: slow.example.com
 * takes 0.9 seconds for an image, a name with "silent" in it, or that host,
 * never answers, which takes a second here, one with "refused" is refused at
 * once, and one with "ends" ends the request that asks for it, as a
 * host that stops long requests does. Returns what was asked, oldest first.
 */
function importers_other_servers(string $root): Closure
{
    $path = $root . '/_bonumark_stream/app/outbound-request.php';
    $code = str_replace(["\$transport : 'bms_outbound_curl_transport';", "\$options['resolver'] : null;"], ["\$transport : 'importers_transport';", "\$options['resolver'] : static fn(string \$host): array => ['93.184.216.34'];"], (string)file_get_contents($path), $replaced);
    if ($replaced !== 2) {
        throw new RuntimeException('Cannot put stand-ins in place of other servers.');
    }
    file_put_contents($path, $code . <<<'PHP'

        function importers_transport(array $target, array $request): array
        {
            file_put_contents(dirname(__DIR__) . '/import-requests.log', $target['url'] . "\n", FILE_APPEND);
            $host = (string)parse_url($target['url'], PHP_URL_HOST);
            $name = basename((string)parse_url($target['url'], PHP_URL_PATH));
            if ($host === 'slow.example.com') {
                usleep(900000);
            }
            if ($host === 'silent.example.com' || str_contains($name, 'silent')) {
                usleep(1100000);
                throw new BmsOutboundRequestException('transfer', 'Timeout was reached');
            }
            if (str_contains($name, 'refused')) {
                throw new BmsOutboundRequestException('transfer', 'Could not connect to server');
            }
            if (str_contains($name, 'ends')) {
                exit;
            }
            $image = imagecreatetruecolor(320, 240);
            imagefill($image, 0, 0, crc32($target['url']) & 0xFFFFFF);
            ob_start();
            imagepng($image);
            return ['status' => str_contains($name, 'missing') ? 404 : 200, 'headers' => [], 'body' => (string)ob_get_clean(), 'content_type' => 'image/png', 'primary_ip' => '93.184.216.34'];
        }
        PHP);
    return static fn(): array => is_file($root . '/_bonumark_stream/import-requests.log') ? (array)file($root . '/_bonumark_stream/import-requests.log', FILE_IGNORE_NEW_LINES) : [];
}

/** The fields Confirm Import sends for the preview page $preview, with Import media into Media. */
function importers_step_fields(array $preview): array
{
    preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match);
    return ['csrf_token' => bts_token($preview['body']), 'import_action' => 'import', 'preview_token' => html_entity_decode($match[1] ?? '', ENT_QUOTES, 'UTF-8'), 'target_status' => 'original', 'duplicate_policy' => 'skip', 'media_policy' => 'import', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'];
}

/**
 * Import $items as assets/admin-steps.js does, a step after another, up to
 * $most, a step without an answer sent again: each step's seconds and answer.
 */
function importers_steps(string $site, array &$cookies, array $items, int $most = 12): array
{
    $form = importers_step_fields(importers_preview($site, $cookies, 'steps.json', 'application/json', (string)json_encode(['posts' => $items])));
    $steps = [];
    while (count($steps) < $most) {
        $started = microtime(true);
        $response = bts_request($site, '/admin/import.php', $cookies, $form, ['headers' => ['Accept: application/json'], 'timeout' => 120]);
        $answer = (array)json_decode($response['body'], true);
        $steps[] = ['seconds' => microtime(true) - $started, 'state' => (string)($answer['state'] ?? ''), 'progress' => (string)($answer['progress'] ?? $answer['message'] ?? '')];
        if (in_array($answer['state'] ?? '', ['done', 'stopped'], true)) {
            break;
        }
        $form['range_start'] = (string)($answer['next'] ?? $form['range_start']);
    }
    return $steps;
}

bts_section('Images of a slow server (Work 93)', static function () use ($source): void {
    // A step takes two seconds.
    $site = bts_site_start(['source' => $source, 'php_ini' => ['max_execution_time=5']]);
    $root = bts_site($site)['root'];
    $asked = importers_other_servers($root);
    // While the site has a file named hold, a step waits right behind the items it wrote.
    $screen = (string)file_get_contents($root . '/admin/import.php');
    $held = str_replace("            \$summary = \$step['summary'];\n", "            for (\$wait = 0; \$wait < 200 && is_file(__DIR__ . '/hold'); \$wait++) { bms_without_session(static function (): void { usleep(50000); }); clearstatcache(); }\n            \$summary = \$step['summary'];\n", $screen);
    bts_expect($held !== $screen, 'A step can be held where its items are written');
    file_put_contents($root . '/admin/import.php', $held);
    $kept = static fn(): array => array_values(array_filter(glob($root . '/_bonumark_stream/import-staging/*', GLOB_ONLYDIR) ?: [], static fn(string $path): bool => preg_match('#/[a-f0-9]{24}$#D', $path) === 1));
    $post = static fn(string $slug, string $text): array => ['title' => ucfirst($slug), 'slug' => $slug, 'markdown' => $text, 'date' => '2024-08-01T10:00:00Z', 'status' => 'published'];
    $images = static fn(string $server, array $names): string => implode("\n\n", array_map(static fn(string $name): string => '![' . $name . '](https://' . $server . '/' . $name . '.png)', $names));
    $many = array_map(static fn(int $n): string => 'photo-' . $n, range(1, 7));
    $owner = bts_login($site);

    $steps = importers_steps($site, $owner, [$post('words', 'Words.'), $post('many', $images('slow.example.com', $many)), $post('more', 'More words.')]);
    $bodies = importers_bodies($site, ['words', 'many', 'more']);
    $longest = max(array_column($steps, 'seconds'));
    bts_check(count($steps) >= 3 && $longest < 4.5 && end($steps)['state'] === 'done', 'A post with seven images of a server that takes a second for each comes in over ' . count($steps) . ' steps, none longer than ' . round($longest, 1) . ' seconds');
    bts_check(str_contains($steps[0]['progress'], 'Fetching the images of item 2: ') && str_contains($steps[0]['progress'], ' of 7.'), 'A step says how many are there (' . $steps[0]['progress'] . ')');
    bts_check_same($asked(), array_map(static fn(string $name): string => 'https://slow.example.com/' . $name . '.png', $many), 'What is asked for, each image once');
    bts_check(preg_match_all('#!\[photo-\d\]\(/media/[^)\s]+\.png\)#', $bodies['many'] ?? '') === 7 && count($bodies) === 3, 'All seven are in Media, and the other posts are there (' . bts_show($bodies['many'] ?? '') . ')');
    bts_check_same($kept(), [], 'What the import keeps beside it, once it is over');

    // The server ends the request that waits for one of them, each time.
    $before = count($asked());
    $steps = importers_steps($site, $owner, [$post('ended', $images('one.example.com', ['first']) . "\n\n" . $images('two.example.com', ['ends-it']) . "\n\n" . $images('three.example.com', ['last'])), $post('after', 'After it.')], 6);
    $bodies = importers_bodies($site, ['ended', 'after']);
    bts_check(end($steps)['state'] === 'done' && count($bodies) === 2, 'A post with an image on which the server ends each request comes in all the same, after ' . count($steps) . ' steps');
    bts_check_same(array_slice($asked(), $before), ['https://one.example.com/first.png', 'https://two.example.com/ends-it.png', 'https://two.example.com/ends-it.png', 'https://three.example.com/last.png'], 'The images fetched before stay, and that one is asked for twice: what is asked for');
    bts_check(preg_match('#^!\[first\]\(/media/\S+\)\s+!\[ends-it\]\(https://two\.example\.com/ends-it\.png\)\s+!\[last\]\(/media/\S+\)$#', trim($bodies['ended'] ?? '')) === 1, 'It stays at its own address (' . bts_show($bodies['ended'] ?? '') . ')');

    // A server that doesn't answer, and one that answers now and then.
    $before = count($asked());
    $steps = importers_steps($site, $owner, [$post('quiet', $images('silent.example.com', ['a', 'b', 'c', 'd'])), $post('quieter', $images('silent.example.com', ['e']) . "\n\n" . $images('one.example.com', ['here', 'missing-1', 'missing-2', 'missing-3', 'still-here'])), $post('flaky', $images('flaky.example.com', ['silent-1', 'silent-2', 'good-1', 'silent-3', 'silent-4', 'good-2'])), $post('back', $images('back.example.com', ['refused-1', 'refused-2', 'refused-3', 'refused-4', 'good-1', 'good-2']))]);
    $counts = array_count_values(array_map(static fn(string $url): string => (string)parse_url($url, PHP_URL_HOST), array_slice($asked(), $before)));
    ksort($counts);
    bts_check_same($counts, ['back.example.com' => 6, 'flaky.example.com' => 6, 'one.example.com' => 5, 'silent.example.com' => 3], 'A server that didn\'t answer three times in a row isn\'t asked again in that import, one that answers in between, or refuses at once for a while, is: how often each is asked');
    $bodies = importers_bodies($site, ['quiet', 'quieter', 'flaky', 'back']);
    bts_check(substr_count($bodies['back'] ?? '', '/media/') === 2, 'The images of a server that was gone for a moment come in once it is back');
    bts_check(substr_count($bodies['quiet'] ?? '', '(https://silent.example.com/') === 4 && substr_count($bodies['quieter'] ?? '', '/media/') === 2 && substr_count($bodies['flaky'] ?? '', '/media/') === 2, 'Each post comes in, and an image that couldn\'t be copied stays at its address');
    $page = importers_text(bts_request($site, '/admin/import.php', $owner));
    bts_check(str_contains($page, 'silent.example.com did not answer 3 times in a row, so this import asks it no more.'), 'Import says why');

    // The rest of Admin while a step waits.
    $begin = static function (string $name, array $letters = ['a', 'b']) use ($site, &$owner, $post, $images, $asked): mixed {
        $slow = [$post($name . '-1', $images('slow.example.com', array_map(static fn(string $letter): string => $name . '-' . $letter, $letters))), $post($name . '-2', 'Words.')];
        $fields = importers_step_fields(importers_preview($site, $owner, 'during.json', 'application/json', (string)json_encode(['posts' => $slow])));
        $before = count($asked());
        $step = bts_send($site, '/admin/import.php', $owner, $fields);
        for ($wait = 0; $wait < 100 && count($asked()) === $before; $wait++) {
            usleep(50000);
        }
        return $step;
    };
    // One image, so that this step has the time to write the post too.
    $step = $begin('while', ['a']);
    $started = microtime(true);
    $dashboard = bts_request($site, '/admin/index.php', $owner);
    $seconds = microtime(true) - $started;
    $open = importers_bodies($site, ['while-1']) === [];
    bts_check($dashboard['status'] === 200 && $open && $seconds < 0.8, 'The Dashboard answers while the step still waits (' . round($seconds, 2) . ' seconds)');
    bts_check(bts_answer($step)['status'] === 302 && count(importers_bodies($site, ['while-1', 'while-2'])) === 2, 'And the step goes on');
    // Another file is uploaded as the import ends: its preview stays.
    file_put_contents($root . '/admin/hold', '');
    $step = bts_send($site, '/admin/import.php', $owner, importers_step_fields(importers_preview($site, $owner, 'first.json', 'application/json', (string)json_encode(['posts' => [$post('ends-now', 'Words.')]]))));
    for ($wait = 0; $wait < 200 && importers_bodies($site, ['ends-now']) === []; $wait++) {
        usleep(50000);
    }
    importers_preview($site, $owner, 'second.json', 'application/json', (string)json_encode(['posts' => [$post('comes-next', 'The next file.')]]));
    unlink($root . '/admin/hold');
    $answer = bts_answer($step);
    $page = importers_text(bts_request($site, '/admin/import.php', $owner));
    bts_check($answer['status'] === 302 && str_contains($page, 'Review 1 prepared item(s)') && str_contains($page, 'The next file.'), 'A file uploaded while the last step of an import ends keeps its preview (' . bts_show([$answer['status'], $answer['location']]) . ')');
    // Clear Preview meanwhile: the step writes nothing more.
    $step = $begin('cleared');
    $page = bts_request($site, '/admin/import.php', $owner);
    bts_request($site, '/admin/import.php', $owner, ['csrf_token' => bts_token($page['body']), 'import_action' => 'clear']);
    $gone = $kept();
    $answer = bts_answer($step);
    bts_check($answer['status'] === 302 && importers_bodies($site, ['cleared-1', 'cleared-2']) === [] && str_contains(importers_text(bts_request($site, '/admin/import.php', $owner)), 'The import stopped, since its preview was cleared while it ran.'), 'Clear Preview while a step waits stops it, and Import says so');
    bts_check($gone === [], 'What it kept went with the preview');
    // Signed out meanwhile.
    $step = $begin('signed-out');
    bts_request($site, '/admin/logout.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/index.php', $owner)['body'])]);
    $sessions = count(glob($root . '/sessions/sess_*') ?: []);
    $answer = bts_answer($step);
    bts_check(str_contains($answer['location'], 'login.php') && importers_bodies($site, ['signed-out-1', 'signed-out-2']) === [] && count(glob($root . '/sessions/sess_*') ?: []) === $sessions, 'Signed out while a step waits, it stops at the sign-in page, writes nothing more, and leaves no session (' . $answer['location'] . ')');
    bts_check_same($kept(), [], 'What is left of all these imports');
    bts_site_stop($site);
});

bts_section('Large images, and one that two posts use (Work 95)', static function () use ($source): void {
    // A step takes two seconds, and reading an image 0.7. One named breaks ends the request that reads it, as a server does that is out of memory.
    $site = bts_site_start(['source' => $source, 'php_ini' => ['max_execution_time=5']]);
    ['root' => $root, 'prefix' => $prefix] = bts_site($site);
    $asked = importers_other_servers($root);
    $file = $root . '/_bonumark_stream/app/media-privacy.php';
    $start = "function bms_media_privacy_store_upload(array \$valid, string \$destination): array\n{\n";
    $code = (string)file_get_contents($file);
    bts_expect(substr_count($code, $start) === 1, 'Reading an image can be made slow');
    file_put_contents($file, str_replace($start, $start . "    file_put_contents(dirname(__DIR__) . '/import-reads.log', \$_SERVER['REQUEST_TIME_FLOAT'] . ' ' . \$valid['original_name'] . \"\\n\", FILE_APPEND);\n    usleep(700000);\n    if (str_contains(\$valid['original_name'], 'breaks')) {\n        exit;\n    }\n", $code));
    // The images read since the last look, by the request that read them.
    $read = static function () use ($root): array {
        $log = $root . '/_bonumark_stream/import-reads.log';
        $reads = [];
        foreach (is_file($log) ? (array)file($log, FILE_IGNORE_NEW_LINES) : [] as $line) {
            [$request, $name] = explode(' ', (string)$line, 2);
            $reads[$request][] = pathinfo($name, PATHINFO_FILENAME);
        }
        @unlink($log);
        return array_values($reads);
    };
    $post = static fn(string $slug, array $names, string $server = 'one.example.com'): array => ['title' => ucfirst($slug), 'slug' => $slug, 'date' => '2024-08-01T10:00:00Z', 'status' => 'published',
        'markdown' => implode("\n\n", array_map(static fn(string $name): string => '![' . $name . '](https://' . $server . '/' . $name . '.png)', $names))];
    $media = static fn(): int => (int)bts_pdo()->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
    $photos = static fn(string $slug): array => preg_match_all('#!\[([^\]]*)\]\((/media/[^)\s]+\.png)\)#', (string)(importers_bodies($site, [$slug])[$slug] ?? ''), $found) > 0 ? array_combine($found[1], $found[2]) : [];
    $owner = bts_login($site);

    // Seven images that take longer to read than a step has time.
    $many = array_map(static fn(int $n): string => 'large-' . $n, range(1, 7));
    $steps = importers_steps($site, $owner, [$post('many', $many)]);
    $reads = $read();
    $most = max(array_map('count', $reads));
    bts_check(end($steps)['state'] === 'done' && array_merge(...$reads) === $many && $most <= 3, 'A post\'s seven large images are read over ' . count($reads) . ' steps, each once, and at most ' . $most . ' in one');
    bts_check(array_keys($photos('many')) === $many && count(array_unique($photos('many'))) === 7 && $media() === 7 && importers_bodies($site, ['many', 'many-2']) !== [] && !isset(importers_bodies($site, ['many-2'])['many-2']), 'The post is there once, with all seven in Media');
    $row = bts_row($site, 'media', 'public_path = ?', [ltrim((string)($photos('many')['large-3'] ?? ''), '/')]);
    bts_check_same([$row['privacy_status'] ?? '', (int)($row['width'] ?? 0), (int)($row['height'] ?? 0), ($row['file_hash'] ?? '') === hash_file('sha256', $root . '/' . ($row['public_path'] ?? '')), $row['alt_text'] ?? '', $row['original_filename'] ?? ''], ['cleaned', 320, 240, true, 'large-3', 'large-3.png'], 'One in Media is as an upload leaves it:');

    // One that the server can't read ends no more than two steps.
    $steps = importers_steps($site, $owner, [$post('broken', ['before', 'breaks', 'behind']), $post('next', ['next-1'])]);
    $page = importers_text(bts_request($site, '/admin/import.php', $owner));
    bts_check(end($steps)['state'] === 'done' && array_keys($photos('broken')) === ['before', 'behind'] && array_keys($photos('next')) === ['next-1'], 'An image that ends each request that reads it is left at its address, and the import goes on (' . count($steps) . ' steps)');
    bts_check(str_contains($page, 'Reading it takes more time or memory than this server lets a request have.'), 'Import says why');
    $read();

    // The same image in posts of different steps, and in one that can't be written.
    bts_pdo()->exec("ALTER TABLE `{$prefix}posts` ADD CONSTRAINT `{$prefix}refused` CHECK (slug <> 'refused')");
    [$before, $rows] = [count($asked()), $media()];
    $steps = importers_steps($site, $owner, [$post('first', ['shared', 'a', 'b', 'c']), $post('second', ['d', 'e', 'f', 'shared']), $post('refused', ['only']), $post('third', ['only', 'shared', 'g'])]);
    $requested = array_count_values(array_map(static fn(string $url): string => basename($url, '.png'), array_slice($asked(), $before)));
    ksort($requested);
    bts_check(end($steps)['state'] === 'done' && count($steps) > 2 && count($read()) > 2, 'Three posts with one image in common come in over ' . count($steps) . ' steps, and one is refused');
    bts_check_same($requested, ['a' => 1, 'b' => 1, 'c' => 1, 'd' => 1, 'e' => 1, 'f' => 1, 'g' => 1, 'only' => 2, 'shared' => 1], 'It is fetched once, and the one of the refused post again: how often each is asked for');
    $shared = array_map(static fn(string $slug): string => $photos($slug)['shared'] ?? '', ['first', 'second', 'third']);
    bts_check($shared[0] !== '' && count(array_unique($shared)) === 1 && $media() === $rows + 9 && isset($photos('third')['only']) && is_file($root . $photos('third')['only']), 'All three show the one file in Media, and nothing is there twice (' . bts_show([$shared, $media() - $rows]) . ')');

    // Deleted from Media between two steps, it is fetched again.
    $form = importers_step_fields(importers_preview($site, $owner, 'steps.json', 'application/json', (string)json_encode(['posts' => [$post('fourth', ['again', 'h', 'i', 'j']), $post('fifth', ['k', 'l', 'm', 'again'])]])));
    $before = count($asked());
    for ($step = 0, $deleted = false; $step < 12; $step++) {
        $answer = (array)json_decode(bts_request($site, '/admin/import.php', $owner, $form, ['headers' => ['Accept: application/json'], 'timeout' => 120])['body'], true);
        if (in_array($answer['state'] ?? '', ['done', 'stopped'], true)) {
            break;
        }
        $form['range_start'] = (string)($answer['next'] ?? $form['range_start']);
        if (!$deleted && $photos('fourth') !== []) {
            $deleted = importers_bodies($site, ['fifth']) === [];
            bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/media.php'; \$media = bms_media_find_by_public_path(\$arguments['path']); \$pdo->prepare('DELETE FROM `' . \$prefix . 'media` WHERE id = ?')->execute([\$media['id']]); unlink(__DIR__ . '/' . \$arguments['path']);", ['path' => ltrim($photos('fourth')['again'], '/')]);
        }
    }
    bts_check($deleted && count(array_filter(array_slice($asked(), $before), static fn(string $url): bool => str_ends_with($url, '/again.png'))) === 2 && is_file($root . ($photos('fifth')['again'] ?? '/none')), 'One that is gone from Media by the next step is fetched again');
    bts_check_same(glob($root . '/_bonumark_stream/import-staging/*/pictures.json'), [], 'What is left of these imports');
    bts_site_stop($site);
});

bts_finish('Importer test');
