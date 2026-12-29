<?php
/**
 * Content portability unit test. Needs no database.
 *
 * Covers the pieces an Export → Import round trip depends on: front matter
 * that reads back exactly what was written, publication instants and their
 * storage on a site with a pre-0.5.23 timestamp cutover, media paths and the
 * rewriting of references to restored media, the export document's
 * publication fields, and the import item's carried fields.
 *
 * Work 65A: an image inside a link is found as an image, and its link as a
 * link, wherever imports and exports read a body's media: the media choice
 * of an import, the files a Bonumark export's posts use and their alt text,
 * and the references a restore repoints or removes. Alt text and labels are
 * read within their paragraph, so a stray "[" or "![" in a long text leaves
 * every image after it found and every later paragraph in place.
 *
 * Work 65A: an image or link whose address holds balanced parentheses is
 * read whole, as the public page reads it, by the media choice, the
 * preview, and the restore.
 *
 * Work 65A: an image or link whose address is in angle brackets, as in
 * ![alt](<address>), is read as the public page reads it, spaces and
 * parentheses included, by the media choice, the preview, the files an
 * export carries, and the restore. Such an address is on one line: where it
 * runs on to the next line, none of them reads an image or link.
 *
 * Every check is reported, so a run against an older tree shows exactly which
 * pieces are missing.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

define('BMS_STATELESS_PROTOCOL_REQUEST', true);
$root = dirname(__DIR__);
require_once $root . '/_bonumark_stream/app/functions.php';
require_once $root . '/_bonumark_stream/app/database.php';
if (is_file($root . '/_bonumark_stream/app/portability.php')) {
    require_once $root . '/_bonumark_stream/app/portability.php';
}
require_once $root . '/_bonumark_stream/app/importers/ImportItem.php';
require_once $root . '/_bonumark_stream/app/importers.php';

$results = ['pass' => 0, 'fail' => 0, 'failed' => []];

function bms_port_check(string $label, bool $condition): void
{
    global $results;
    $results[$condition ? 'pass' : 'fail']++;
    if (!$condition) {
        $results['failed'][] = $label;
    }
    fwrite(STDOUT, ($condition ? 'PASS ' : 'FAIL ') . $label . "\n");
}

function bms_port_section(string $label, callable $callback): void
{
    try {
        $callback();
    } catch (Throwable $e) {
        bms_port_check($label . ' ran without error (' . get_class($e) . ': ' . $e->getMessage() . ')', false);
    }
}

bms_port_section('Front matter', static function (): void {
    $values = [
        'quotes' => 'Launch "Day" notes',
        'backslash' => 'C:\\path\\to\\file',
        'apostrophes' => "It's 'single'",
        'mixed' => 'Say \\"hi\\" \\\\ there',
        'edge quotes' => '"Quoted at both ends"',
        'colon and hash' => 'Time: 10:30 # not a comment',
        'unicode' => 'Café — “curly” ✓',
        'trailing backslash' => 'ends with \\',
    ];
    foreach ($values as $label => $value) {
        $raw = bms_build_markdown_document([
            'title' => $value, 'slug' => 'x', 'seo_title' => $value, 'robots' => 'noindex, nofollow',
            'link_preview_title' => $value, 'link_preview_description' => $value, 'location_name' => $value,
        ], 'Body');
        $parsed = bms_parse_markdown_string($raw);
        bms_port_check('Front matter round-trips a value with ' . $label, $parsed['title'] === $value && $parsed['seo_title'] === $value && $parsed['link_preview_title'] === $value && $parsed['link_preview_description'] === $value && $parsed['location_name'] === $value);
    }
    // Tags trim quotes at their ends when normalized; quotes inside survive.
    $raw = bms_build_markdown_document(['title' => 'Tagged', 'slug' => 'tagged', 'tags' => ['one "quoted" tag', 'two\\back']], 'Body');
    bms_port_check('Front matter round-trips quoted and backslashed tags', bms_parse_markdown_string($raw)['tags'] === ['one "quoted" tag', 'two\\back']);
    // Hand-written files keep the earlier lenient reading.
    $handWritten = bms_parse_markdown_string("---\ntitle: 'single quoted'\ndescription: plain text\nslug: \"C:\\path\"\n---\nBody\n");
    bms_port_check('Hand-written single-quoted and bare values read as before', $handWritten['title'] === 'single quoted' && $handWritten['description'] === 'plain text');
    bms_port_check('An unknown escape in a hand-written value is kept as written', $handWritten['front_matter']['slug'] === 'C:\\path');
});

bms_port_section('Publication instants', static function (): void {
    if (!function_exists('bms_portability_utc_from_value')) {
        bms_port_check('Export instants can be read', false);
        return;
    }
    bms_port_check('An ISO 8601 UTC instant is read as UTC', bms_portability_utc_from_value('2025-03-04T05:06:07Z') === '2025-03-04 05:06:07');
    bms_port_check('An instant with an offset is converted to UTC', bms_portability_utc_from_value('2025-03-04T05:06:07+02:00') === '2025-03-04 03:06:07');
    bms_port_check('A stored value without an offset is read as UTC', bms_portability_utc_from_value('2025-03-04 05:06:07') === '2025-03-04 05:06:07');
    bms_port_check('An impossible date is refused, not rolled over', bms_portability_utc_from_value('2025-02-30T00:00:00Z') === '');
    bms_port_check('Empty, zero, and malformed values are refused', bms_portability_utc_from_value('') === '' && bms_portability_utc_from_value('0000-00-00 00:00:00') === '' && bms_portability_utc_from_value('yesterday') === '');
    bms_port_check('A stored UTC value is exported as ISO 8601 UTC', bms_portability_iso_from_utc('2025-03-04 05:06:07') === '2025-03-04T05:06:07Z');

    $newYork = new DateTimeZone('America/New_York');
    $after = bms_portability_published_at_storage('2026-11-27 10:00:00', '2026-11-27 09:00:00', $newYork);
    bms_port_check('A time after the cutover is stored as UTC', $after === ['value' => '2026-11-27 10:00:00', 'exact' => true]);
    $before = bms_portability_published_at_storage('2025-06-07 08:09:10', '2026-11-27 09:00:00', $newYork);
    bms_port_check('A time before the cutover is stored as the site-local clock value that reads back as the same instant', $before === ['value' => '2025-06-07 04:09:10', 'exact' => true]);
    // 2025-11-02 05:30 UTC is 01:30 EDT, the first of two 01:30 readings.
    $firstFallBack = bms_portability_published_at_storage('2025-11-02 05:30:00', '2026-11-27 09:00:00', $newYork);
    bms_port_check('The first reading of a repeated local hour is stored exactly', $firstFallBack === ['value' => '2025-11-02 01:30:00', 'exact' => true]);
    // 06:30 UTC is 01:30 EST, which a local clock value cannot tell apart.
    $secondFallBack = bms_portability_published_at_storage('2025-11-02 06:30:00', '2026-11-27 09:00:00', $newYork);
    bms_port_check('A local clock value that cannot name the instant is reported as not exact', $secondFallBack['exact'] === false);
    $tokyo = new DateTimeZone('Asia/Tokyo');
    $nearCutover = bms_portability_published_at_storage('2026-11-27 08:00:00', '2026-11-27 09:00:00', $tokyo);
    bms_port_check('Just before the cutover, a local value that would read as UTC is reported as not exact', $nearCutover['exact'] === false);
});

bms_port_section('Media paths', static function (): void {
    if (!function_exists('bms_portability_clean_media_path')) {
        bms_port_check('Media paths can be checked', false);
        return;
    }
    bms_port_check('A library path is accepted', bms_portability_clean_media_path('/media/2026/11/bms-abc.jpg') === 'media/2026/11/bms-abc.jpg');
    foreach (['media/../config.php', 'media/2026/../../x.jpg', 'media/.htaccess', 'uploads/x.jpg', 'media/2026/a b.jpg', "media/x\0.jpg"] as $unsafe) {
        bms_port_check('An unsafe media path is refused: ' . json_encode($unsafe), bms_portability_clean_media_path($unsafe) === '');
    }
    bms_port_check('Library, derivative, profile, and other files are told apart',
        bms_portability_media_category('media/2026/11/a.jpg') === 'library'
        && bms_portability_media_category('media/_generated/2026/11/a-480w.jpg') === 'derivative'
        && bms_portability_media_category('media/avatars/a.jpg') === 'profile'
        && bms_portability_media_category('media/profile-photos/1/a.jpg') === 'profile'
        && bms_portability_media_category('media/2026/11/a.php') === 'other');
    bms_port_check('A media URL on any host maps to its media path', bms_portability_media_path_from_url('https://old.example/blog/media/2026/11/a.jpg') === 'media/2026/11/a.jpg' && bms_portability_media_path_from_url('/media/2026/11/a.jpg') === 'media/2026/11/a.jpg' && bms_portability_media_path_from_url('https://example.org/og.png') === '');
    $referenced = bms_portability_referenced_media("Text ![Alt one](/media/2026/11/a.jpg) and [a file](/media/2026/11/b.pdf) and ![remote](https://example.org/r.png)", ['media/2026/11/c.png']);
    bms_port_check('Referenced media lists body images, links, and gallery items', array_keys($referenced) === ['media/2026/11/a.jpg', 'media/2026/11/b.pdf', 'media/2026/11/c.png'] && $referenced['media/2026/11/a.jpg'] === 'Alt one');
    $body = "Keep ![Alt](/media/2026/11/a.jpg \"Title\") and move [file](/media/2026/11/b.pdf) but not ![r](https://example.org/r.png)";
    $rewritten = bms_portability_rewrite_media_references($body, ['media/2026/11/a.jpg' => 'media/2026/11/a.jpg', 'media/2026/11/b.pdf' => 'media/2026/11/new.pdf']);
    bms_port_check('Rewriting leaves an unchanged reference byte for byte', str_contains($rewritten, '![Alt](/media/2026/11/a.jpg "Title")'));
    bms_port_check('Rewriting points a moved file at its new path', str_contains($rewritten, '[file](/media/2026/11/new.pdf)') && str_contains($rewritten, '![r](https://example.org/r.png)'));
    bms_port_check('A gallery media path stays a media path', bms_portability_rewrite_media_value('media/2026/11/b.pdf', ['media/2026/11/b.pdf' => 'media/2026/11/new.pdf']) === 'media/2026/11/new.pdf' && bms_portability_rewrite_media_value('media/2026/11/a.jpg', ['media/2026/11/a.jpg' => 'media/2026/11/a.jpg']) === 'media/2026/11/a.jpg');
});

bms_port_section('Creation times between sites', static function (): void {
    if (!function_exists('bms_portability_local_time_from_value') || !function_exists('bms_portability_local_time_with_offset')) {
        bms_port_check('Creation times are exported with their UTC offset and read as the same moment', false);
        return;
    }
    // Without a database the site's timezone is the configured default,
    // UTC. The HTTP test of exports between sites covers other timezones.
    $site = bms_site_timezone();
    $clock = static fn(string $instant): string => (new DateTimeImmutable($instant))->setTimezone($site)->format('Y-m-d H:i:s');
    bms_port_check('A stored creation time is exported with the site\'s UTC offset', bms_portability_local_time_with_offset('2026-01-05 23:45:00') === '2026-01-05T23:45:00' . (new DateTimeImmutable('2026-01-05 23:45:00', $site))->format('P'));
    bms_port_check('An exported creation time is read as the same moment on this site\'s clock', bms_portability_local_time_from_value('2026-01-05T23:45:00-07:00') === $clock('2026-01-05T23:45:00-07:00')
        && bms_portability_local_time_from_value('2026-01-06T12:15:00+05:30') === $clock('2026-01-06T12:15:00+05:30')
        && bms_portability_local_time_from_value('2026-01-06T06:45:00Z') === $clock('2026-01-06T06:45:00Z'));
    bms_port_check('A creation time without an offset, as earlier exports wrote it, is kept as written', bms_portability_local_time_from_value('2026-01-05 23:45:00') === '2026-01-05 23:45:00'
        && bms_portability_local_time_from_value('') === '' && bms_portability_local_time_from_value('tomorrow') === 'tomorrow');
    bms_port_check('A creation time that names no real date is kept as written', bms_portability_local_time_from_value('2026-02-30T10:00:00+00:00') === '2026-02-30T10:00:00+00:00'
        && bms_portability_local_time_with_offset('2026-02-30 10:00:00') === '2026-02-30 10:00:00');
});

bms_port_section('Export document', static function (): void {
    if (!function_exists('bms_portability_export_document')) {
        bms_port_check('The export document carries publication fields', false);
        return;
    }
    $page = [
        'post_id' => 0, 'title' => 'Pinned "post"', 'slug' => 'pinned-post', 'status' => 'published', 'content_type' => 'stream', 'post_type' => 'stream',
        'date' => '2025-03-04', 'description' => 'Desc', 'tags' => ['news'], 'published_at' => '2025-03-04 05:06:07', 'is_pinned' => true, 'pinned_at' => '2025-03-05 06:07:08',
        'stream_created_at' => '2025-03-04 05:06:07', 'front_matter' => ['stream_created_at' => '2025-03-04 00:06:07'], 'seo_title' => 'SEO "x"', 'body' => 'Body text.',
    ];
    $raw = bms_portability_export_document($page);
    $parsed = bms_parse_markdown_string($raw);
    bms_port_check('The export document reads back as Markdown with its body', trim((string)$parsed['body']) === 'Body text.' && $parsed['title'] === 'Pinned "post"' && $parsed['seo_title'] === 'SEO "x"');
    bms_port_check('The export document carries the publication instant and pin state', ($parsed['front_matter']['published_at'] ?? '') === '2025-03-04T05:06:07Z' && ($parsed['front_matter']['pinned'] ?? '') === '1' && ($parsed['front_matter']['pinned_at'] ?? '') === '2025-03-05T06:07:08Z');
    // The stored creation time is a clock value of this site; the export
    // names it with the site's UTC offset, so another site reads the same
    // moment.
    $offset = (new DateTimeImmutable('2025-03-04 00:06:07', bms_site_timezone()))->format('P');
    bms_port_check('The export document carries the stored creation time with this site\'s UTC offset, not the publication time', $parsed['stream_created_at'] === '2025-03-04T00:06:07' . $offset);
    $draft = bms_portability_export_document(['status' => 'draft', 'is_pinned' => true, 'published_at' => '', 'pinned_at' => '2025-03-05 06:07:08'] + $page);
    bms_port_check('A draft carries no pin state or publication instant it does not have', !str_contains($draft, 'pinned:') && !str_contains($draft, 'published_at:'));
});

bms_port_section('Import item', static function (): void {
    $item = new BMS_ImportItem('T', 's', 'B', '2025-01-01', '2025-01-01 00:00:00', '', 'published', '', '', [], [], 'stream', [], ['seo_title' => 'SEO', 'is_pinned' => '1', 'unknown_key' => 'x', 'robots' => ['not', 'scalar']]);
    $copy = BMS_ImportItem::fromArray(json_decode((string)json_encode($item->toArray()), true));
    bms_port_check('Carried fields survive the stored preview', $copy->meta === ['seo_title' => 'SEO', 'is_pinned' => '1']);
    bms_port_check('Only known carried fields are kept', !isset($copy->meta['unknown_key']) && !isset($copy->meta['robots']));
});

bms_port_section('Import defaults', static function (): void {
    $defaults = static fn(array $preview): array => function_exists('bms_import_default_options')
        ? bms_import_default_options($preview)
        : ['target_status' => 'draft', 'preserve_dates' => !isset($preview['progress']['last_preserve_dates']) || (int)$preview['progress']['last_preserve_dates'] === 1];
    $bonumark = $defaults(['importer' => (new BMS_BonumarkExportImporter())->label()]);
    bms_port_check('A Bonumark export preselects Use detected status', $bonumark['target_status'] === 'original');
    bms_port_check('A Bonumark export preselects Preserve dates', $bonumark['preserve_dates'] === true);
    $others = [];
    foreach ([new BMS_MarkdownImporter(), new BMS_JsonImporter(), new BMS_WordPressWxrImporter(), new BMS_TwitterArchiveImporter(), new BMS_BlueskyArchiveImporter()] as $importer) {
        $others[$importer->label()] = $defaults(['importer' => $importer->label()]);
    }
    bms_port_check('Other formats keep the Draft default', array_unique(array_column($others, 'target_status')) === ['draft']);
    bms_port_check('Other formats keep Preserve dates as before', array_unique(array_column($others, 'preserve_dates')) === [true]);
    $later = $defaults(['importer' => (new BMS_BonumarkExportImporter())->label(), 'progress' => ['last_target_status' => 'draft', 'last_preserve_dates' => 0]]);
    bms_port_check('A later batch keeps the options the owner chose', $later['target_status'] === 'draft' && $later['preserve_dates'] === false);
    $invalid = $defaults(['importer' => (new BMS_BonumarkExportImporter())->label(), 'progress' => ['last_target_status' => 'unknown']]);
    bms_port_check('An unknown stored status falls back to the format default', $invalid['target_status'] === 'original');
});

bms_port_section('Linked images (Work 65A)', static function (): void {
    if (!function_exists('bms_markdown_rewrite_references')) {
        bms_port_check('An image inside a link is found as an image, and its link as a link', false);
        return;
    }
    // An image inside a link is an image, and the link around it a link, as
    // the public page reads them.
    $body = "A [![Harbor & <dusk> \"q\"](/media/2026/11/a.jpg \"T & <t>\")](/media/2026/11/b.jpg \"L & <l>\") and [![One](/media/2026/11/c.jpg) ![Two](https://example.org/r.png)](https://example.com/x) end";
    $referenced = bms_portability_referenced_media($body, []);
    bms_port_check('Referenced media lists an image inside a link with its alt text, and the link\'s address', $referenced === ['media/2026/11/a.jpg' => 'Harbor & <dusk> "q"', 'media/2026/11/b.jpg' => '', 'media/2026/11/c.jpg' => 'One']);
    $rewritten = bms_portability_rewrite_media_references($body, ['media/2026/11/a.jpg' => 'media/2026/11/a-1.jpg', 'media/2026/11/b.jpg' => 'media/2026/11/b-1.jpg', 'media/2026/11/c.jpg' => 'media/2026/11/c.jpg']);
    bms_port_check('Rewriting points an image inside a link and the link at their restored files, and keeps every other character', $rewritten === "A [![Harbor & <dusk> \"q\"](/media/2026/11/a-1.jpg \"T & <t>\")](/media/2026/11/b-1.jpg \"L & <l>\") and [![One](/media/2026/11/c.jpg) ![Two](https://example.org/r.png)](https://example.com/x) end");
    bms_port_check('Removing a left-out image inside a link keeps the link, labeled with the alt text', bms_import_remove_media_references($body, ['media/2026/11/a.jpg']) === "A [Harbor & <dusk> \"q\"](/media/2026/11/b.jpg \"L & <l>\") and [![One](/media/2026/11/c.jpg) ![Two](https://example.org/r.png)](https://example.com/x) end");
    bms_port_check('Removing a left-out file a link points at keeps the image in its label', bms_import_remove_media_references($body, ['media/2026/11/b.jpg']) === "A ![Harbor & <dusk> \"q\"](/media/2026/11/a.jpg \"T & <t>\") and [![One](/media/2026/11/c.jpg) ![Two](https://example.org/r.png)](https://example.com/x) end");
    bms_port_check('Removing one of two images inside a link keeps the other', bms_import_remove_media_references($body, ['media/2026/11/c.jpg']) === "A [![Harbor & <dusk> \"q\"](/media/2026/11/a.jpg \"T & <t>\")](/media/2026/11/b.jpg \"L & <l>\") and [ ![Two](https://example.org/r.png)](https://example.com/x) end");
    bms_port_check('A body with nothing to change is kept byte for byte', bms_import_remove_media_references($body, ['media/2026/11/zzz.jpg']) === $body && bms_portability_rewrite_media_references($body, ['media/2026/11/zzz.jpg' => 'media/2026/11/y.jpg']) === $body);
    bms_port_check('A "[" that opens no link stays text', bms_import_remove_media_references("[![A](/media/2026/11/a.jpg) no close", ['media/2026/11/a.jpg']) === '[ no close');
    // A "[" that no "]" closes for a long way still leaves every image after
    // it found: the label is read without using PCRE's stack.
    $stray = '[' . str_repeat('A long line of text, and more! ', 1000) . "\n\n";
    $long = $stray . '![Late](/media/2026/11/a.jpg) [![Linked](/media/2026/11/c.jpg)](/media/2026/11/b.jpg)';
    // Alt text and labels stay in their paragraph, as on the public page: a
    // "![" that opens no image never takes the paragraphs after it along.
    bms_port_check('A "![" that opens no image keeps the paragraphs after it when the next image is removed', bms_import_remove_media_references("Wow![sic\n\nKept text.\n\n![Gone](/media/2026/11/a.jpg)", ['media/2026/11/a.jpg']) === "Wow![sic\n\nKept text."
        && bms_portability_referenced_media("[Note\n\n![Named](/media/2026/11/a.jpg)](/media/2026/11/b.jpg)", []) === ['media/2026/11/a.jpg' => 'Named']);
    bms_port_check('A stray "[" in a long text leaves the images after it found and rewritten', bms_portability_referenced_media($long, []) === ['media/2026/11/a.jpg' => 'Late', 'media/2026/11/c.jpg' => 'Linked', 'media/2026/11/b.jpg' => '']
        && bms_portability_rewrite_media_references($long, ['media/2026/11/a.jpg' => 'media/2026/11/a-1.jpg']) === $stray . '![Late](/media/2026/11/a-1.jpg) [![Linked](/media/2026/11/c.jpg)](/media/2026/11/b.jpg)'
        && bms_import_remove_media_references($long, ['media/2026/11/c.jpg']) === $stray . '![Late](/media/2026/11/a.jpg) [Linked](/media/2026/11/b.jpg)');

    // The media choice: an image inside a link follows it as any image does.
    $remote = "[![Remote & <r> \"q\"](https://remote.example/r.png \"T\")](javascript:alert(1)) and [![Data](data:image/png;base64,AAAA)](data:text/html;base64,PHNjcmlwdD4=) and ![Plain](https://remote.example/p.png)";
    $policy = static function (string $choice) use ($remote): array {
        $cache = ['https://remote.example/r.png' => '/media/2026/11/r.png', 'https://remote.example/p.png' => '/media/2026/11/p.png'];
        return bms_import_apply_media_policy_to_body($remote, $choice, $cache);
    };
    $imported = $policy('import');
    bms_port_check('Import media into Media points an image inside a link at its copy, and the link keeps its address', $imported['body'] === "[![Remote & <r> \"q\"](/media/2026/11/r.png \"T\")](javascript:alert(1)) and [![Data](data:image/png;base64,AAAA)](data:text/html;base64,PHNjcmlwdD4=) and ![Plain](/media/2026/11/p.png)");
    // Alt text with code marks would be code, and the page would show "!" and
    // a link. A file link's label shows them as code.
    $cache = ['https://remote.example/r.png' => '/media/2026/11/r.png', 'bms-import-media://0123456789abcdef01234567/notes.pdf' => '/media/2026/11/notes.pdf'];
    $marked = bms_import_apply_media_policy_to_body('![The `ls` command, a ` and ``x``](https://remote.example/r.png "T") and [Notes on `ls` here](bms-import-media://0123456789abcdef01234567/notes.pdf)', 'import', $cache)['body'];
    bms_port_check('An image copied into Media has an apostrophe for each code mark in its alt text, and a file\'s link keeps them (' . $marked . ')', $marked === "![The 'ls' command, a ' and ''x''](/media/2026/11/r.png \"T\") and [Notes on `ls` here](/media/2026/11/notes.pdf)");
    if (function_exists('bms_markdown_to_html')) {
        $html = bms_markdown_to_html($marked, false);
        bms_port_check('The public page shows that image, and the link with its code', str_contains($html, "<img src=\"/media/2026/11/r.png\" alt=\"The &#039;ls&#039; command, a &#039; and &#039;&#039;x&#039;&#039;\"") && str_contains($html, '<a href="/media/2026/11/notes.pdf">Notes on <code>ls</code> here</a>'));
    }
    // So are the marks of a picture an import leaves where it is, and those of
    // a title, a link's as well (Work 92).
    require_once dirname(__DIR__) . '/_bonumark_stream/app/importers/HtmlMarkdown.php';
    $written = BMS_HtmlMarkdown::linksAndImages('<img src="https://remote.example/r.png" alt="The `ls` command, a ` and ``x``" title="Its `-l` option"> and <a href="https://example.com/x" title="The `ls` page">a <code>link</code></a>');
    if (function_exists('bms_markdown_to_html')) {
        $html = bms_markdown_to_html(trim((string)preg_replace('/[\x{FDD0}-\x{FDEF}]/u', '', $written)), false);
        bms_port_check('A picture an import leaves where it is, and a link, show with an apostrophe for each code mark in alt text and titles (' . $html . ')', preg_match('#<img src="https://remote\.example/r\.png" alt="The &\#039;ls&\#039; command, a &\#039; and &\#039;&\#039;x&\#039;&\#039;"[^>]* title="Its &\#039;-l&\#039; option">#', $html) === 1 && preg_match('#<a href="https://example\.com/x" title="The &\#039;ls&\#039; page"[^>]*>a <code>link</code></a>#', $html) === 1);
    }
    $skipped = $policy('skip');
    bms_port_check('Remove remote media references removes an image inside a link and keeps the link, labeled with the alt text', $skipped['body'] === "[Remote & <r> \"q\"](javascript:alert(1)) and [![Data](data:image/png;base64,AAAA)](data:text/html;base64,PHNjcmlwdD4=) and" && $skipped['removed'] === 2);
    bms_port_check('Leave remote media URLs keeps it as written', $policy('remote')['body'] === $remote);
    $noCache = [];
    $longSkipped = bms_import_apply_media_policy_to_body($stray . '![Plain](https://remote.example/p.png) [![Remote](https://remote.example/r.png)](https://example.com/x)', 'skip', $noCache);
    bms_port_check('A stray "[" in a long text leaves the media choice applied to the images after it', $longSkipped['body'] === $stray . ' [Remote](https://example.com/x)' && $longSkipped['removed'] === 2);
    bms_port_check('The preview counts the remote image inside a link', bms_import_extract_remote_image_urls($remote) === ['https://remote.example/r.png', 'https://remote.example/p.png']);
    $staged = 'bms-import-media://0123456789abcdef01234567/photo%201.jpg';
    bms_port_check('Staged media inside a link is found', bms_import_extract_staged_media_urls('[![Photo](' . $staged . ')](https://example.com/)') === [$staged]);
    $cache = [$staged => '/media/2026/11/photo-1.jpg'];
    bms_port_check('Staged media inside a link becomes its copy, and the link stays', bms_import_apply_media_policy_to_body('[![Photo](' . $staged . ')](https://example.com/)', 'remote', $cache)['body'] === '[![Photo](/media/2026/11/photo-1.jpg)](https://example.com/)');

    // What the public page shows for those bodies: each character as
    // written, escaped once, and no javascript: or data: address.
    if (function_exists('bms_markdown_to_html')) {
        $html = bms_markdown_to_html($skipped['body'] . "\n\n" . $imported['body'], false);
        bms_port_check('The public page escapes the label and alt text once and links no javascript: or data: address', str_contains($html, '<a href="#">Remote &amp; &lt;r&gt; "q"</a>') && str_contains($html, 'alt="Remote &amp; &lt;r&gt; &quot;q&quot;"') && !str_contains($html, 'javascript:') && !str_contains($html, 'data:'));
    }
});

bms_port_section('Addresses with parentheses (Work 65A)', static function (): void {
    if (!function_exists('bms_markdown_address_pattern')) {
        bms_port_check('An address with balanced parentheses is read whole, as the public page reads it', false);
        return;
    }
    // An image or link whose address holds balanced parentheses is read
    // whole, as the public page reads it; one with a parenthesis left open
    // ends at its first ")", as before.
    $remote = "![Chart (2024)](https://remote.example/chart_(2024).png \"Chart\") and [![Map](https://remote.example/map_(world).png)](https://example.com/maps_(world)) and ![Open](https://remote.example/open_(1.png) end";
    $read = array_map(static fn(array $reference): array => [$reference['image'], $reference['url']], bms_markdown_references($remote));
    bms_port_check('Images and links are read with their whole addresses', $read === [[true, 'https://remote.example/chart_(2024).png'], [true, 'https://remote.example/map_(world).png'], [false, 'https://example.com/maps_(world)'], [true, 'https://remote.example/open_(1.png']]);
    bms_port_check('The preview counts each remote image by its whole address', bms_import_extract_remote_image_urls($remote) === ['https://remote.example/chart_(2024).png', 'https://remote.example/map_(world).png', 'https://remote.example/open_(1.png']);
    $cache = ['https://remote.example/chart_(2024).png' => '/media/2026/11/c.png', 'https://remote.example/map_(world).png' => '/media/2026/11/m.png', 'https://remote.example/open_(1.png' => '/media/2026/11/o.png'];
    bms_port_check('Import media into Media points each image at its copy, and the link keeps its whole address', bms_import_apply_media_policy_to_body($remote, 'import', $cache)['body'] === '![Chart (2024)](/media/2026/11/c.png "Chart") and [![Map](/media/2026/11/m.png)](https://example.com/maps_(world)) and ![Open](/media/2026/11/o.png) end');
    $noCache = [];
    $skipped = bms_import_apply_media_policy_to_body($remote, 'skip', $noCache);
    bms_port_check('Remove remote media references removes each image whole', $skipped['body'] === 'and [Map](https://example.com/maps_(world)) and  end' && $skipped['removed'] === 3);
    if (function_exists('bms_markdown_to_html')) {
        bms_port_check('The public page reads the same addresses', bms_markdown_to_html($remote, false) === '<p><img src="https://remote.example/chart_(2024).png" alt="Chart (2024)" loading="lazy" decoding="async" title="Chart"> and <a href="https://example.com/maps_(world)"><img src="https://remote.example/map_(world).png" alt="Map" loading="lazy" decoding="async"></a> and <img src="https://remote.example/open_(1.png" alt="Open" loading="lazy" decoding="async"> end</p>');
    }
});

bms_port_section('Addresses in angle brackets (Work 65A)', static function (): void {
    if (!function_exists('bms_markdown_angle_pattern')) {
        bms_port_check('An address in angle brackets is read, as the public page reads it', false);
        return;
    }
    // An image or link whose address is in angle brackets is read as the
    // public page reads it: the address without its brackets, spaces and
    // parentheses included. The public page writes each space as %20, and
    // an image is fetched from that address.
    $remote = "![Chart](<https://remote.example/chart (2024).png> \"Chart\") and [![Map](<https://remote.example/map.png>)](<https://example.com/maps (world)>) and ![Local](</media/2026/11/a.jpg>) end";
    $read = array_map(static fn(array $reference): array => [$reference['image'], $reference['url']], bms_markdown_references($remote));
    bms_port_check('Images and links are read with their addresses, without the brackets', $read === [[true, 'https://remote.example/chart (2024).png'], [true, 'https://remote.example/map.png'], [false, 'https://example.com/maps (world)'], [true, '/media/2026/11/a.jpg']]);
    $hrefs = array_map(static fn(array $reference): string => $reference['href'] ?? '', bms_markdown_references($remote . ' and ![Ends](< https://remote.example/a  b.png >) and [Plain](https://example.com/plain)'));
    bms_port_check('Each is fetched and linked at the address the public page shows: in angle brackets, each space as %20', $hrefs === ['https://remote.example/chart%20(2024).png', 'https://remote.example/map.png', 'https://example.com/maps%20(world)', '/media/2026/11/a.jpg', 'https://remote.example/a%20%20b.png', 'https://example.com/plain']);
    bms_port_check('The preview counts each remote image in angle brackets', bms_import_extract_remote_image_urls($remote) === ['https://remote.example/chart (2024).png', 'https://remote.example/map.png']);
    $cache = ['https://remote.example/chart (2024).png' => '/media/2026/11/c.png', 'https://remote.example/map.png' => '/media/2026/11/m.png'];
    bms_port_check('Import media into Media points each remote image at its copy, and the link keeps its address as written', bms_import_apply_media_policy_to_body($remote, 'import', $cache)['body'] === '![Chart](/media/2026/11/c.png "Chart") and [![Map](/media/2026/11/m.png)](<https://example.com/maps (world)>) and ![Local](</media/2026/11/a.jpg>) end');
    $noCache = [];
    $skipped = bms_import_apply_media_policy_to_body($remote, 'skip', $noCache);
    bms_port_check('Remove remote media references removes each remote image in angle brackets', $skipped['body'] === 'and [Map](<https://example.com/maps (world)>) and ![Local](</media/2026/11/a.jpg>) end' && $skipped['removed'] === 2);
    $body = "![A photo](</media/2026/11/a.jpg> \"T\") and [a file](</media/2026/11/b.pdf>) end";
    bms_port_check('An export carries the files that addresses in angle brackets use', bms_portability_referenced_media($body, []) === ['media/2026/11/a.jpg' => 'A photo', 'media/2026/11/b.pdf' => '']);
    bms_port_check('A restore points a moved file at its new path, and keeps a reference whose file kept its path as written', bms_portability_rewrite_media_references($body, ['media/2026/11/a.jpg' => 'media/2026/11/a-1.jpg', 'media/2026/11/b.pdf' => 'media/2026/11/b.pdf']) === "![A photo](/media/2026/11/a-1.jpg \"T\") and [a file](</media/2026/11/b.pdf>) end");
    bms_port_check('A restore removes a left-out file in angle brackets', bms_import_remove_media_references($body, ['media/2026/11/a.jpg']) === 'and [a file](</media/2026/11/b.pdf>) end');
    // An address in angle brackets is on one line: imports, the public page,
    // and the editor read no image or link where it runs on to the next line.
    $split = "![Split](<https://remote.example/split\nhalf.png>) and [split](<https://example.com/split\nhalf.html>) end";
    bms_port_check('An image or link whose address in angle brackets runs on to the next line is not read, and stays as written', bms_markdown_references($split) === [] && bms_import_extract_remote_image_urls($split) === [] && bms_import_apply_media_policy_to_body($split, 'skip', $noCache)['body'] === $split && bms_portability_referenced_media($split, []) === []);
    if (function_exists('bms_markdown_to_html')) {
        bms_port_check('The public page shows such an image and link as text', bms_markdown_to_html($split, false) === '<p>![Split](&lt;<a href="https://remote.example/split">https://remote.example/split</a> half.png&gt;) and [split](&lt;<a href="https://example.com/split">https://example.com/split</a> half.html&gt;) end</p>');
        bms_port_check('The public page reads the same addresses, and writes each space as %20', bms_markdown_to_html("![Chart](<https://remote.example/chart (2024).png> \"Chart\") and [![Map](<https://remote.example/map.png>)](<https://example.com/maps (world)>)", false) === '<p><img src="https://remote.example/chart%20(2024).png" alt="Chart" loading="lazy" decoding="async" title="Chart"> and <a href="https://example.com/maps%20(world)"><img src="https://remote.example/map.png" alt="Map" loading="lazy" decoding="async"></a></p>');
    }
});

fwrite(STDOUT, sprintf("\nContent portability test: %d passed, %d failed.\n", $results['pass'], $results['fail']));
if ($results['fail'] > 0) {
    foreach ($results['failed'] as $failed) {
        fwrite(STDERR, 'FAILED ' . $failed . "\n");
    }
    exit(1);
}
