<?php
/**
 * Markdown import regression test (Work 55A).
 *
 * Every import goes through the real Admin screens of disposable installs
 * over loopback HTTP: Admin → Import → Markdown Folders, and Admin → Import
 * for an uploaded file.
 *
 * Markdown Folders publication dates. Markdown Folders stores each file's own
 * publication time in UTC, as an uploaded Markdown file with "Preserve
 * imported dates" does: a Bonumark published_at, a creation time, a date
 * alone, and a date with an offset, in Stream Posts and a Page, on sites in
 * Asia/Tokyo and America/Los_Angeles. A time that names its offset reads the
 * same on both; one without is read on the site's clock. A file that names no
 * time is published at the time of the import, and a forced re-import keeps
 * each file's own time. A draft file dated ahead, of a Stream Post or a Page,
 * keeps no time that is still to come: it counts as never public and is
 * dated when it is imported. So does a draft an earlier version gave such a
 * time, once its file is imported again (Work 77B).
 *
 * The folders System Check names. System Check names the folders Markdown
 * Folders reads, and a file placed in each of them is imported: drafts/ as a
 * draft, published/ as published, pages/ as Pages. The Markdown Folders
 * screen names the same folders, and System Check warns about a file left in
 * _bonumark_stream/content/import-markdown/, which earlier versions of the
 * check named but Markdown Folders has never read.
 *
 * Markdown with a byte order mark or in Latin-1. The same files, as Windows
 * editors save them, are imported through Admin → Import, Markdown Folders,
 * and a Bonumark export: UTF-8 with a byte order mark keeps its front matter;
 * Windows-1252 (Latin-1) with CRLF line ends keeps it and is converted to
 * UTF-8, and the import says so; UTF-16 is refused with the reason.
 *
 * Saving in Admin keeps a waiting Markdown file. Saving a Stream Post, a
 * draft or a Page in its Admin editor removes the Markdown Folders file it
 * was imported from, unchanged since, and moves a file that differs, such as
 * a newer file waiting to be imported, into set-aside/ beside it, with its
 * bytes, under a name not yet taken there. The editor says which. A forced
 * re-import afterwards keeps every Admin edit.
 *
 * Deleting a trashed post keeps a waiting Markdown file (Work 65D). A Stream
 * Post, a draft and a Page imported from Markdown Folders are moved to Trash
 * in Admin, newer files wait at their places, and each item is deleted for
 * good: one by one, with Empty Trash, and from Page Trash. Each waiting file
 * keeps its bytes, the Admin says what was deleted, and a forced re-import
 * reads each waiting file.
 *
 * A slug a post has in the other status (Work 69). A published file whose
 * slug a scheduled Stream Post has is not imported: the import names the
 * file and the post, as publishing it in Admin would be refused, and a
 * forced re-import leaves it out again. So is a draft file with that slug,
 * which would make a second post of it. A published file whose slug only a
 * draft has is imported by a forced re-import.
 *
 * Nothing a post held is lost (Work 86D). Without Force, an import brings in
 * new files each time, passes over a file whose post holds the same, and
 * leaves out one whose address a post or a Page has with something else,
 * naming both. A file whose post was moved to Trash or deleted isn't new. With
 * Force, the file replaces the post, what the post held is kept in Revisions
 * and the post is named; where the revision can't be kept, the post stays.
 * Quick edit, on the Stream and in Content, scheduling, publishing one draft
 * or several, and a scheduled post that goes out settle the post's file, so
 * Force makes no second draft of a post.
 *
 * Files as other programs write them (Work 86D). Files with one title, or
 * none, each make a post, at the address their names make where another file
 * has theirs, and keep it in later imports. A file in published/ that says it
 * isn't public, or whose date is still to come, comes in as a draft and is
 * named. A file the site can't store is left out and named, and the rest come
 * in. Lists on one line, quotation marks, values on several lines, a date in
 * the file's name and Hugo's "+++" block are read. A file without a text has
 * none: its settings block is never shown.
 *
 * A first line with spaces before its # shows (Work 65D). Markdown Folders
 * keeps a file's text as written, so a Stream Post and a Page whose first
 * line is "  # ..." are stored with those spaces. That line shows as text,
 * "# ...", on the Stream Post's page, on Home, in /stream/feed.xml and on
 * the Page, as it does further down. A first line that starts with "#"
 * is still left out, and a first "  ## ..." line is still a heading, with
 * its id.
 *
 * BMS_MARKDOWN_FOLDERS_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_MARKDOWN_FOLDERS_TEST_SOURCE') ?: dirname(__DIR__);

/** Write one Markdown file into a section folder of the site's private content folder. */
function mdf_write(string $site, string $section, string $filename, string $bytes): void
{
    $folder = bts_site($site)['root'] . '/_bonumark_stream/content/' . $section;
    if (!is_dir($folder)) {
        mkdir($folder, 0700, true);
    }
    file_put_contents($folder . '/' . $filename, $bytes);
}

/** Run Admin → Import → Markdown Folders and return the page that shows its result. */
function mdf_import_folders(string $site, array &$cookies, array $options = []): array
{
    $page = bts_request($site, '/admin/import-markdown.php', $cookies);
    $result = bts_request($site, '/admin/import-markdown.php', $cookies, ['csrf_token' => bts_token($page['body'])] + $options);
    if ($result['status'] !== 302) {
        return $result;
    }
    return bts_request($site, '/admin/import-markdown.php', $cookies);
}

/** The flash notices of an Admin page, as text. */
function mdf_notices(array $page): string
{
    preg_match_all('/<div class="flash notice[^"]*"[^>]*>(.*?)<\/div><\/div>/s', $page['body'], $matches);
    return trim(html_entity_decode(strip_tags(implode(' ', $matches[1] ?? [])), ENT_QUOTES, 'UTF-8'));
}

/**
 * The posts with these slugs as the site reads them: status, type, title,
 * body, tags, and the publication instant in UTC ('' when it has none).
 *
 * @return array<string,array{status:string,type:string,title:string,body:string,tags:list<string>,published:string}>
 */
function mdf_posts(string $site, array $slugs): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/portability.php';
        $found = [];
        $stmt = $pdo->prepare('SELECT * FROM `' . $prefix . 'posts` WHERE slug = ? ORDER BY id ASC LIMIT 1');
        foreach ($arguments['slugs'] as $slug) {
            $stmt->execute([$slug]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $instant = bms_portability_published_instant($row);
                $frontMatter = json_decode((string)$row['content_front_matter'], true);
                $found[$slug] = [
                    'status' => (string)$row['status'], 'type' => (string)$row['post_type'], 'title' => (string)$row['title'],
                    'body' => trim((string)$row['content_body']), 'tags' => array_values((array)($frontMatter['tags'] ?? [])),
                    'published' => $instant === '' ? '' : str_replace(['T', 'Z'], [' ', ''], $instant),
                ];
            }
        }
        bts_out($found);
        PHP, ['slugs' => $slugs]);
}

bts_section('Markdown Folders publication dates', static function () use ($source): void {
    $files = [
        // slug => [section, front matter, label, UTC instant on a site in Asia/Tokyo, on a site in America/Los_Angeles]
        'folder-dated' => ['published', "date: 2024-06-01", 'A Stream Post with a date alone, read at midnight on the site clock', '2024-05-31 15:00:00', '2024-06-01 07:00:00'],
        'folder-instant' => ['published', "date: 2024-06-02\nstream_created_at: \"2024-06-02 09:00:00\"\npublished_at: \"2024-06-02T15:30:00Z\"", 'A Stream Post with a Bonumark published_at', '2024-06-02 15:30:00', '2024-06-02 15:30:00'],
        'folder-created' => ['published', "date: 2024-06-03\nstream_created_at: \"2024-06-03 10:00:00\"", 'A Stream Post with a creation time, read on the site clock', '2024-06-03 01:00:00', '2024-06-03 17:00:00'],
        'folder-page' => ['pages/published', "content_type: page\ndate: 2024-07-04", 'A Page with a date alone, read at midnight on the site clock', '2024-07-03 15:00:00', '2024-07-04 07:00:00'],
    ];
    // Added for the forced re-import: a date with a time and an offset, as
    // static site generators write it.
    $offset = ['published', "date: 2024-03-10T08:30:00-05:00", 'A Stream Post whose date names a time and an offset', '2024-03-10 13:30:00', '2024-03-10 13:30:00'];
    $write = static function (string $site, string $slug, array $file): void {
        mdf_write($site, $file[0], $slug . '.md', "---\ntitle: " . ucwords(str_replace('-', ' ', $slug)) . "\nslug: {$slug}\nstatus: published\n{$file[1]}\n---\n\nA file in {$file[0]}.\n");
    };
    foreach (['Asia/Tokyo' => 3, 'America/Los_Angeles' => 4] as $timezone => $column) {
        $site = bts_site_start(['source' => $source, 'timezone' => $timezone]);
        $owner = bts_login($site);
        foreach ($files as $slug => $file) {
            $write($site, $slug, $file);
        }
        mdf_write($site, 'published', 'folder-undated.md', "---\ntitle: Folder undated\nslug: folder-undated\nstatus: published\n---\n\nNo date at all.\n");
        $before = gmdate('Y-m-d H:i:s', time() - 5);
        mdf_import_folders($site, $owner);
        $after = gmdate('Y-m-d H:i:s', time() + 5);

        $slugs = array_merge(array_keys($files), ['folder-undated']);
        $posts = mdf_posts($site, $slugs);
        foreach ($files as $slug => $file) {
            $stored = $posts[$slug]['published'] ?? '(no post)';
            bts_check(($posts[$slug]['status'] ?? '') === 'published' && $stored === $file[$column], $timezone . ' site: ' . $file[2] . ' is published at ' . $file[$column] . ' UTC (stored ' . $stored . ')');
        }
        $undated = $posts['folder-undated']['published'] ?? '';
        bts_check($undated >= $before && $undated <= $after, $timezone . ' site: a file that names no time is published at the time of the import (stored ' . ($undated ?: '(none)') . ')');

        // A forced re-import refreshes the records, keeps each file's own
        // time, and reads a date that names a time and an offset.
        $write($site, 'folder-offset', $offset);
        $page = mdf_import_folders($site, $owner, ['force_import' => '1']);
        $again = mdf_posts($site, array_merge($slugs, ['folder-offset']));
        $stored = $again['folder-offset']['published'] ?? '(no post)';
        bts_check(($again['folder-offset']['status'] ?? '') === 'published' && $stored === $offset[$column], $timezone . ' site: ' . $offset[2] . ' is published at ' . $offset[$column] . ' UTC (stored ' . $stored . '; ' . mdf_notices($page) . ')');
        $kept = true;
        foreach ($files as $slug => $file) {
            $kept = $kept && ($again[$slug]['published'] ?? '') === $file[$column];
        }
        bts_check($kept && ($again['folder-undated']['published'] ?? '') === $undated, $timezone . ' site: a forced re-import keeps each file\'s publication time');
        bts_site_stop($site);
    }
});

bts_section('Markdown Folders drafts dated ahead', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'Asia/Tokyo']);
    $owner = bts_login($site);
    $clock = static fn(string $format): string => (new DateTimeImmutable('now', new DateTimeZone('Asia/Tokyo')))->format($format);
    $started = [$clock('Y-m-d'), $clock('Y-m-d H:i:s')];
    $files = [
        'folder-later' => ['drafts', 'date: 2031-06-01', 'today', ''],
        'folder-later-page' => ['pages/drafts', "content_type: page\ndate: 2031-06-02\nstream_created_at: \"2031-06-02 09:00:00\"\npublished_at: \"2031-06-02T00:00:00Z\"", 'today', 'now'],
        // Written before, for a time still to come.
        'folder-planned' => ['drafts', "date: 2024-06-03\nstream_created_at: \"2024-06-03 10:00:00\"\npublished_at: \"2031-06-03T01:00:00Z\"", '2024-06-03', '2024-06-03 10:00:00'],
        'folder-earlier' => ['drafts', 'date: 2024-06-04', '2024-06-04', ''],
    ];
    foreach ($files as $slug => [$section, $dates]) {
        mdf_write($site, $section, $slug . '.md', "---\ntitle: " . ucwords(str_replace('-', ' ', $slug)) . "\nslug: {$slug}\nstatus: draft\n{$dates}\n---\n\nA file in {$section}.\n");
    }
    $expected = [];
    foreach ($files as $slug => [, , $date, $created]) {
        // A file that says it is a draft and names no publication time was never public.
        $expected[$slug] = ['draft', '', $date, $created];
    }
    $stored = static function () use ($site, $files, $clock, $started): array {
        $posts = mdf_posts($site, array_keys($files));
        $stored = [];
        foreach (array_keys($files) as $slug) {
            $row = bts_row($site, 'posts', 'slug = ?', [$slug]);
            $created = (string)(((array)json_decode((string)($row['content_front_matter'] ?? ''), true))['stream_created_at'] ?? '');
            $date = (string)($row['date_published'] ?? '');
            $stored[$slug] = [$posts[$slug]['status'] ?? '(no post)', $posts[$slug]['published'] ?? '', in_array($date, [$started[0], $clock('Y-m-d')], true) ? 'today' : $date, $created >= $started[1] && $created <= $clock('Y-m-d H:i:s') ? 'now' : $created];
        }
        return $stored;
    };
    mdf_import_folders($site, $owner);
    bts_check_same($stored(), $expected, 'The status, the publication time, the date and the creation time each draft is stored with');
    // As an earlier version stored them.
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET published_at = '2031-06-01 00:00:00' WHERE slug IN ('folder-later', 'folder-later-page')");
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same($stored(), $expected, 'Imported again over drafts that had a time still to come, they are stored');
    // One in the drafts folder that says nothing of its status keeps its date.
    mdf_write($site, 'drafts', 'folder-dated.md', "---\ntitle: Folder dated\nslug: folder-dated\ndate: 2024-06-05\n---\n\nFrom a blog.\n");
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same(mdf_posts($site, ['folder-dated'])['folder-dated']['published'] ?? '(no post)', '2024-06-04 15:00:00', 'A dated file that doesn\'t say it is a draft keeps its publication time');
    // Its first save in Admin puts the file aside: it holds a date the draft
    // doesn't. The file of any other draft is removed.
    foreach (['folder-later' => true, 'folder-planned' => false] as $slug => $kept) {
        $editor = '/admin/edit.php?id=' . (int)bts_row($site, 'posts', 'slug = ?', [$slug])['id'];
        $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
        bts_request($site, $editor, $owner, ['body_markdown' => 'Edited in Admin.', 'stream_submit_action' => 'save'] + $fields);
        $notices = mdf_notices(bts_request($site, $editor, $owner));
        $folder = '_bonumark_stream/content/drafts/';
        $aside = bts_site($site)['root'] . '/' . $folder . 'set-aside/' . $slug . '.md';
        bts_check(is_file($aside) === $kept && !is_file(bts_site($site)['root'] . '/' . $folder . $slug . '.md') && str_contains($notices, $kept
            ? 'The Markdown file ' . $folder . $slug . '.md differed from this Stream Post only in its date, so it was kept: it is now ' . $folder . 'set-aside/' . $slug . '.md'
            : 'Removed the Markdown file ' . $folder . $slug . '.md'), $slug . ': what its first save does with the file, and says (' . $notices . ')');
    }
    bts_site_stop($site);
});

/**
 * The System Check rows of a page: status, label, and message.
 *
 * @return list<array{status:string,label:string,message:string}>
 */
function mdf_check_rows(array $page): array
{
    preg_match_all('/<article class="system-check-row">\s*<span[^>]*>(.*?)<\/span>\s*<div><h3>(.*?)<\/h3><p>(.*?)<\/p>/s', $page['body'], $matches, PREG_SET_ORDER);
    return array_map(static fn(array $match): array => [
        'status' => trim($match[1]),
        'label' => html_entity_decode($match[2], ENT_QUOTES, 'UTF-8'),
        'message' => html_entity_decode($match[3], ENT_QUOTES, 'UTF-8'),
    ], $matches);
}

/** The System Check row about Markdown files, or null. */
function mdf_markdown_row(string $site, array &$cookies): ?array
{
    foreach (mdf_check_rows(bts_request($site, '/admin/system-check.php', $cookies)) as $row) {
        if (stripos($row['label'], 'markdown') !== false) {
            return $row;
        }
    }
    return null;
}

bts_section('Markdown Folders reads the folders System Check names', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $row = mdf_markdown_row($site, $owner);
    bts_check($row !== null, 'System Check has a row about Markdown files (' . ($row['label'] ?? 'none') . ')');
    preg_match_all('#_bonumark_stream/content/[a-z/-]*[a-z-]#', (string)($row['message'] ?? ''), $named);
    $folders = array_values(array_unique($named[0]));
    bts_check($folders !== [], 'That row names the folders to use: ' . implode(', ', $folders));

    // A published file and a draft in every folder the row names.
    $placed = [];
    foreach ($folders as $index => $folder) {
        $section = substr($folder, strlen('_bonumark_stream/content/'));
        $slug = 'named-folder-' . ($index + 1);
        mdf_write($site, $section, $slug . '.md', "---\ntitle: Named folder " . ($index + 1) . "\nslug: {$slug}\nstatus: published\ndate: 2024-05-05\n---\n\nPlaced in {$folder}/.\n");
        $placed[$slug] = $folder;
    }
    $page = mdf_import_folders($site, $owner);
    $posts = mdf_posts($site, array_keys($placed));
    foreach ($placed as $slug => $folder) {
        $type = str_contains($folder, '/pages/') ? 'page' : 'stream';
        $status = str_ends_with($folder, 'drafts') ? 'draft' : 'published';
        $found = $posts[$slug] ?? null;
        bts_check(is_array($found) && $found['type'] === $type && $found['status'] === $status, 'Markdown Folders imports the file in ' . $folder . '/, which System Check names, as a ' . $status . ' ' . ($type === 'page' ? 'Page' : 'Stream Post') . ' (' . (is_array($found) ? $found['status'] . ' ' . $found['type'] : 'not imported: ' . mdf_notices($page)) . ')');
    }

    // Markdown Folders names the same folders on its own screen.
    $screen = html_entity_decode(strip_tags(bts_request($site, '/admin/import-markdown.php', $owner)['body']), ENT_QUOTES, 'UTF-8');
    $missing = array_values(array_filter($folders, static fn(string $folder): bool => !str_contains($screen, '_bonumark_stream/content/') || !str_contains($screen, ' ' . substr($folder, strlen('_bonumark_stream/content/')) . '/')));
    bts_check($folders !== [] && $missing === [], 'The Markdown Folders screen names the same folders' . ($missing === [] ? '' : ' (missing ' . implode(', ', $missing) . ')'));

    // Files left where earlier versions of System Check pointed are named.
    mdf_write($site, 'import-markdown', 'left-behind.md', "---\ntitle: Left behind\nslug: left-behind\nstatus: published\n---\n\nPlaced where System Check used to point.\n");
    $row = mdf_markdown_row($site, $owner);
    bts_check(($row['status'] ?? '') === 'WARN' && str_contains((string)($row['message'] ?? ''), '1 Markdown file(s) in _bonumark_stream/content/import-markdown/ are not imported'), 'System Check warns that a file left in _bonumark_stream/content/import-markdown/ is not imported (' . ($row['status'] ?? 'no row') . ': ' . ($row['message'] ?? '') . ')');
    bts_site_stop($site);
});

/** Upload a file to Admin → Import and return the page that shows its preview. */
function mdf_preview(string $site, array &$cookies, string $filename, string $type, string $bytes): array
{
    $page = bts_request($site, '/admin/import.php', $cookies);
    bts_request($site, '/admin/import.php', $cookies, ['csrf_token' => bts_token($page['body']), 'import_action' => 'preview'], ['files' => ['import_file' => [$filename, $type, $bytes]], 'timeout' => 120]);
    return bts_request($site, '/admin/import.php', $cookies);
}

/** Confirm the preview on $page as published, keeping dates; false when it has no confirmation form. */
function mdf_confirm(string $site, array &$cookies, array $page): bool
{
    if (preg_match('/name="preview_token"\s+value="([^"]+)"/', $page['body'], $match) !== 1) {
        return false;
    }
    $result = bts_request($site, '/admin/import.php', $cookies, [
        'csrf_token' => bts_token($page['body']), 'import_action' => 'import', 'preview_token' => html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'),
        'target_status' => 'original', 'duplicate_policy' => 'rename', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0',
    ], ['timeout' => 120]);
    return $result['status'] === 302;
}

/** The import preview's warnings and errors, as text. */
function mdf_preview_text(array $page): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($page['body']), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** UTF-16LE text with its byte order mark, for ASCII $text. */
function mdf_utf16(string $text): string
{
    return "\xFF\xFE" . implode('', array_map(static fn(string $character): string => $character . "\x00", str_split($text)));
}

/** A minimal Bonumark export ZIP holding these content/published/ entries. */
function mdf_export_zip(array $entries): string
{
    $path = tempnam(sys_get_temp_dir(), 'bms-export-');
    $zip = new ZipArchive();
    $zip->open($path, ZipArchive::OVERWRITE);
    $zip->addFromString('EXPORT.txt', "Bonumark Stream export\nType: markdown\nVersion: 0.8.7\n");
    foreach ($entries as $name => $bytes) {
        $zip->addFromString('content/published/' . $name, $bytes);
    }
    $zip->close();
    $bytes = (string)file_get_contents($path);
    unlink($path);
    return $bytes;
}

bts_section('Markdown with a byte order mark or in Latin-1', static function () use ($source): void {
    // The same three files, as Windows editors save them: UTF-8 with a byte
    // order mark, Windows-1252 (Latin-1) with CRLF line ends, and UTF-16.
    $bom = static fn(string $slug): string => "\xEF\xBB\xBF---\ntitle: Marked " . $slug . "\nslug: {$slug}\nstatus: published\ndate: 2024-06-05\ntags:\n  - alpha\n---\n\nBody after a byte order mark.\n";
    $latin = static fn(string $slug): string => "---\r\ntitle: Caf\xE9 \x93{$slug}\x94\r\nslug: {$slug}\r\nstatus: published\r\ndate: 2024-06-06\r\n---\r\n\r\nNa\xEFve body \x96 en dash.\r\n";
    $utf16 = static fn(string $slug): string => mdf_utf16("---\ntitle: Wide {$slug}\nslug: {$slug}\nstatus: published\n---\n\nUTF-16 body.\n");

    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);

    // Admin → Import, one upload each.
    $page = mdf_preview($site, $owner, 'marked.md', 'text/markdown', $bom('upload-bom'));
    mdf_confirm($site, $owner, $page);
    $page = mdf_preview($site, $owner, 'latin.md', 'text/markdown', $latin('upload-latin'));
    $latinPreview = mdf_preview_text($page);
    mdf_confirm($site, $owner, $page);
    $page = mdf_preview($site, $owner, 'wide.md', 'text/markdown', $utf16('upload-wide'));
    $widePreview = mdf_preview_text($page);
    $wideConfirmed = mdf_confirm($site, $owner, $page);

    // Markdown Folders, the same files.
    mdf_write($site, 'published', 'folder-bom.md', $bom('folder-bom'));
    mdf_write($site, 'published', 'folder-latin.md', $latin('folder-latin'));
    mdf_write($site, 'published', 'folder-wide.md', $utf16('folder-wide'));
    $folders = mdf_notices(mdf_import_folders($site, $owner));

    // A Bonumark export with the same entries.
    $page = mdf_preview($site, $owner, 'bonumark-export.zip', 'application/zip', mdf_export_zip(['export-bom.md' => $bom('export-bom'), 'export-latin.md' => $latin('export-latin'), 'export-wide.md' => $utf16('export-wide')]));
    $exportPreview = mdf_preview_text($page);
    mdf_confirm($site, $owner, $page);

    $posts = mdf_posts($site, ['upload-bom', 'upload-latin', 'upload-wide', 'folder-bom', 'folder-latin', 'folder-wide', 'export-bom', 'export-latin', 'export-wide']);
    $slugs = (array)bts_run($site, 'bts_out($pdo->query("SELECT slug FROM `" . $prefix . "posts` ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));');
    foreach (['upload' => 'Admin → Import', 'folder' => 'Markdown Folders', 'export' => 'A Bonumark export'] as $key => $label) {
        $marked = $posts[$key . '-bom'] ?? null;
        bts_check(is_array($marked) && $marked['title'] === 'Marked ' . $key . '-bom' && $marked['status'] === 'published' && $marked['tags'] === ['alpha'] && $marked['body'] === 'Body after a byte order mark.', $label . ': a file with a UTF-8 byte order mark keeps its front matter (' . (is_array($marked) ? $marked['title'] . ', ' . $marked['status'] . ', tags ' . implode(',', $marked['tags']) : 'not found by its slug') . ')');
        $converted = $posts[$key . '-latin'] ?? null;
        bts_check(is_array($converted) && $converted['title'] === 'Café “' . $key . '-latin”' && $converted['status'] === 'published' && $converted['body'] === 'Naïve body – en dash.', $label . ': a Windows-1252 (Latin-1) file keeps its front matter and is converted to UTF-8 (' . (is_array($converted) ? $converted['title'] . ' / ' . $converted['body'] : 'not found by its slug') . ')');
        bts_check(!isset($posts[$key . '-wide']), $label . ': a UTF-16 file is not imported');
    }
    $expected = ['upload-bom', 'upload-latin', 'folder-bom', 'folder-latin', 'export-bom', 'export-latin'];
    sort($expected);
    $stored = array_map('strval', $slugs);
    sort($stored);
    bts_check($stored === $expected, 'Only those six posts were imported, nothing in their place (slugs: ' . implode(', ', array_map(static fn(string $slug): string => $slug === '' ? '(empty)' : $slug, $stored)) . ')');
    bts_check(str_contains($latinPreview, 'latin.md is not UTF-8. It was read as Windows-1252 (Latin-1) and converted to UTF-8'), 'Admin → Import: the preview says the Latin-1 file was converted');
    bts_check(!$wideConfirmed && str_contains($widePreview, 'wide.md could not be imported. It is saved as UTF-16. Save it as UTF-8 and import it again.'), 'Admin → Import: the UTF-16 file is refused with the reason');
    bts_check(str_contains($folders, 'published/folder-wide.md: It is saved as UTF-16. Save it as UTF-8 and import it again.') && str_contains($folders, 'converted to UTF-8; check their accented letters and punctuation: published/folder-latin.md.'), 'Markdown Folders names the refused UTF-16 file with the reason, and the converted Latin-1 file (' . $folders . ')');
    bts_check(str_contains($exportPreview, 'content/published/export-wide.md was not imported. It is saved as UTF-16.') && str_contains($exportPreview, 'content/published/export-latin.md is not UTF-8. It was read as Windows-1252'), 'A Bonumark export names the refused UTF-16 entry with the reason, and the converted Latin-1 entry');
    bts_site_stop($site);
});

bts_section('Saving in Admin keeps a waiting Markdown file', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $content = bts_site($site)['root'] . '/_bonumark_stream/content/';
    $markdown = static fn(string $slug, string $status, string $extra, string $body): string => "---\ntitle: " . ucwords(str_replace('-', ' ', $slug)) . "\nslug: {$slug}\nstatus: {$status}\n{$extra}date: 2024-08-01\n---\n\n{$body}\n";
    // slug => [section, status, extra front matter, whether a newer file waits at its place]
    $items = [
        'kept-post' => ['published', 'published', '', false],
        'waiting-post' => ['published', 'published', '', true],
        'waiting-draft' => ['drafts', 'draft', '', true],
        'kept-page' => ['pages/published', 'published', "content_type: page\n", false],
        'waiting-page' => ['pages/published', 'published', "content_type: page\n", true],
    ];
    foreach ($items as $slug => [$section, $status, $extra]) {
        mdf_write($site, $section, $slug . '.md', $markdown($slug, $status, $extra, 'Imported text of ' . $slug . '.'));
    }
    $imported = mdf_import_folders($site, $owner);
    $posts = mdf_posts($site, array_keys($items));
    bts_check(count($posts) === count($items), 'Markdown Folders imports the five files (' . count($posts) . ' imported; ' . mdf_notices($imported) . ')');

    // Newer files, never imported, wait at three of their places. A file
    // set aside earlier already has the name of the first.
    $waiting = [];
    foreach ($items as $slug => [$section, $status, $extra, $waits]) {
        if ($waits) {
            $waiting[$slug] = $markdown($slug, $status, $extra, 'Waiting text of ' . $slug . '.');
            mdf_write($site, $section, $slug . '.md', $waiting[$slug]);
        }
    }
    mdf_write($site, 'published/set-aside', 'waiting-post.md', 'A file set aside earlier.');

    // Each is saved in its Admin editor with new text.
    foreach ($items as $slug => [$section, $status, $extra, $waits]) {
        $postId = (int)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, str_starts_with($section, 'pages/') ? 'page' : 'stream'])['id'] ?? 0);
        $editor = (str_starts_with($section, 'pages/') ? '/admin/page-edit.php' : '/admin/edit.php') . '?id=' . $postId;
        $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
        $fields['body_markdown'] = 'Edited in Admin: ' . $slug . '.';
        $fields['stream_submit_action'] = 'save';
        $saved = bts_request($site, $editor, $owner, $fields);
        $notices = $saved['status'] === 302 ? mdf_notices(bts_request($site, $editor, $owner)) : 'HTTP ' . $saved['status'];
        $place = '_bonumark_stream/content/' . $section . '/' . $slug . '.md';
        if (!$waits) {
            bts_check(!file_exists($content . $section . '/' . $slug . '.md') && str_contains($notices, 'Removed the Markdown file ' . $place . ': it held what this'),
                $slug . ': saving removes the file it was imported from, unchanged since, and says so (' . $notices . ')');
            continue;
        }
        $aside = $section . '/set-aside/' . $slug . ($slug === 'waiting-post' ? '-2' : '') . '.md';
        bts_check(!file_exists($content . $section . '/' . $slug . '.md') && @file_get_contents($content . $aside) === $waiting[$slug],
            $slug . ': saving keeps the waiting file, with its bytes, in ' . $aside);
        bts_check(str_contains($notices, 'The Markdown file ' . $place . ' differed from this ' . (str_starts_with($section, 'pages/') ? 'Page' : 'Stream Post') . ', so it was kept: it is now _bonumark_stream/content/' . $aside . ', where Markdown Folders does not import it.'),
            $slug . ': the editor names where the waiting file went (' . $notices . ')');
    }
    bts_check(@file_get_contents($content . 'published/set-aside/waiting-post.md') === 'A file set aside earlier.', 'A file set aside earlier keeps its name and bytes');

    // A forced re-import afterwards brings no file's text back over an edit.
    $forced = mdf_import_folders($site, $owner, ['force_import' => '1']);
    $after = mdf_posts($site, array_keys($items));
    $count = (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `" . $prefix . "posts`")->fetchColumn());');
    foreach ($items as $slug => [$section, $status]) {
        $found = $after[$slug] ?? null;
        bts_check(is_array($found) && $found['body'] === 'Edited in Admin: ' . $slug . '.' && $found['status'] === $status,
            $slug . ': a forced re-import keeps the Admin edit (' . (is_array($found) ? $found['status'] . ': ' . $found['body'] : 'not found') . '; ' . mdf_notices($forced) . ')');
    }
    bts_check($count === count($items), 'The forced re-import created no other post (' . $count . ' posts)');
    bts_site_stop($site);
});

bts_section('Deleting a trashed post keeps a waiting Markdown file', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $content = bts_site($site)['root'] . '/_bonumark_stream/content/';
    $markdown = static fn(string $slug, string $status, string $extra, string $body): string => "---\ntitle: " . ucwords(str_replace('-', ' ', $slug)) . "\nslug: {$slug}\nstatus: {$status}\n{$extra}date: 2024-08-01\n---\n\n{$body}\n";
    // slug => [section, status, extra front matter]
    $items = [
        'gone-post' => ['published', 'published', ''],
        'gone-draft' => ['drafts', 'draft', ''],
        'gone-page' => ['pages/published', 'published', "content_type: page\n"],
    ];
    foreach ($items as $slug => [$section, $status, $extra]) {
        mdf_write($site, $section, $slug . '.md', $markdown($slug, $status, $extra, 'Imported text of ' . $slug . '.'));
    }
    $imported = mdf_import_folders($site, $owner);
    bts_check(count(mdf_posts($site, array_keys($items))) === count($items), 'Markdown Folders imports the three files (' . mdf_notices($imported) . ')');

    // Each is moved to Trash in Admin, and a newer file then waits at its place.
    $waiting = [];
    foreach ($items as $slug => [$section, $status, $extra]) {
        $page = str_starts_with($section, 'pages/');
        $token = bts_token(bts_request($site, $page ? '/admin/pages.php' : '/admin/content.php', $owner)['body']);
        $moved = bts_request($site, $page ? '/admin/page-delete.php' : '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => $status === 'draft' ? 'draft' : 'published', 'file' => $slug . '.md']);
        bts_check($moved['status'] === 302, $slug . ': moved to Trash (HTTP ' . $moved['status'] . ')');
        $waiting[$slug] = $markdown($slug, $status, $extra, 'Waiting text of ' . $slug . '.');
        mdf_write($site, $section, $slug . '.md', $waiting[$slug]);
    }
    $trash = (array)bts_run($site, 'bts_out($pdo->query("SELECT id, slug FROM `" . $prefix . "trash` ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR));');
    $ids = array_flip(array_map('strval', $trash));
    bts_check(count($ids) === count($items), 'Trash holds the three items (' . bts_show($trash) . ')');

    // Each leaves Trash for good: one by one, with Empty Trash, and from Page Trash.
    $token = bts_token(bts_request($site, '/admin/content.php?status=trash', $owner)['body']);
    $deleted = bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)($ids['gone-post'] ?? 0)]);
    $notices = ['gone-post' => $deleted['status'] === 302 ? mdf_notices(bts_request($site, '/admin/content.php?status=trash', $owner)) : 'HTTP ' . $deleted['status']];
    $token = bts_token(bts_request($site, '/admin/content.php?status=trash', $owner)['body']);
    $deleted = bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'empty_trash' => '1']);
    $notices['gone-draft'] = $deleted['status'] === 302 ? mdf_notices(bts_request($site, '/admin/content.php?status=trash', $owner)) : 'HTTP ' . $deleted['status'];
    $token = bts_token(bts_request($site, '/admin/pages.php?status=trash', $owner)['body']);
    $deleted = bts_request($site, '/admin/page-delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)($ids['gone-page'] ?? 0)]);
    $notices['gone-page'] = $deleted['status'] === 302 ? mdf_notices(bts_request($site, '/admin/pages.php?status=trash', $owner)) : 'HTTP ' . $deleted['status'];
    $said = ['gone-post' => 'Permanently deleted “Gone Post”.', 'gone-draft' => 'Trash emptied. 1 item permanently deleted.', 'gone-page' => 'Permanently deleted page “Gone Page”.'];

    $left = (int)bts_run($site, 'bts_out((int)$pdo->query("SELECT COUNT(*) FROM `" . $prefix . "trash`")->fetchColumn());');
    foreach ($items as $slug => [$section]) {
        bts_check(str_contains($notices[$slug], $said[$slug]), $slug . ': the Admin says what was deleted (' . $notices[$slug] . ')');
        bts_check(@file_get_contents($content . $section . '/' . $slug . '.md') === $waiting[$slug], $slug . ': deleting it for good keeps the file waiting at ' . $section . '/' . $slug . '.md, with its bytes');
    }
    bts_check($left === 0 && mdf_posts($site, array_keys($items)) === [], 'Trash is empty and the three items are gone (' . $left . ' left in Trash)');

    // A forced re-import reads each waiting file.
    $again = mdf_import_folders($site, $owner, ['force_import' => '1']);
    $posts = mdf_posts($site, array_keys($items));
    foreach ($items as $slug => [$section, $status]) {
        $found = $posts[$slug] ?? null;
        bts_check(is_array($found) && $found['body'] === 'Waiting text of ' . $slug . '.' && $found['status'] === $status, $slug . ': a forced re-import reads the waiting file (' . (is_array($found) ? $found['status'] . ': ' . $found['body'] : 'not found') . '; ' . mdf_notices($again) . ')');
    }
    bts_site_stop($site);
});

bts_section('A file whose slug a post has in the other status is not imported', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, html_path, date_published, scheduled_at, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, 'stream', '', ?, '{}', 'Stream', 'stream', NULL, NULL, '2026-01-05', ?, ?, '2026-01-05 09:00:00', '2026-01-05 09:00:00', NULL)");
        foreach ([['Waiting Post', 'held-slug', 'scheduled', '2099-01-01 09:00:00'], ['Draft Holder', 'draft-only-slug', 'draft', null]] as [$title, $slug, $status, $at]) {
            $body = "\nThe site's own " . $status . " post.\n";
            $insert->execute([$owner, $title, $slug, $status, $body, $at, hash('sha256', $body)]);
        }
        PHP);
    $markdown = static fn(string $title, string $slug, string $status, string $body): string => "---\ntitle: {$title}\nslug: {$slug}\nstatus: {$status}\ndate: 2024-08-01\n---\n\n{$body}\n";
    mdf_write($site, 'published', 'held-slug.md', $markdown('Held File', 'held-slug', 'published', 'A published file with the scheduled post\'s slug.'));
    mdf_write($site, 'drafts', 'held-slug.md', $markdown('Held Draft', 'held-slug', 'draft', 'A draft file with the scheduled post\'s slug.'));
    mdf_write($site, 'published', 'draft-only-slug.md', $markdown('Published Over A Draft', 'draft-only-slug', 'published', 'A published file whose slug only a draft has.'));
    mdf_write($site, 'published', 'free-slug.md', $markdown('Free File', 'free-slug', 'published', 'A published file with a slug no post has.'));

    /** The posts with $slug: their status and title, in order. */
    $posts = static fn(string $slug): array => (array)bts_run($site, 'bts_out(array_map(static fn(array $row): string => $row["status"] . ": " . $row["title"], $pdo->query("SELECT status, title FROM `" . $prefix . "posts` WHERE slug = " . $pdo->quote($arguments["slug"]) . " ORDER BY status, id")->fetchAll(PDO::FETCH_ASSOC)));', ['slug' => $slug]);
    $expected = 'published/held-slug.md: The scheduled post “Waiting Post” already uses its slug. Change that post\'s slug or this file\'s slug first.';
    foreach (['the import' => [], 'a forced re-import' => ['force_import' => '1']] as $run => $options) {
        $page = mdf_import_folders($site, $owner, $options);
        $notices = mdf_notices($page);
        bts_check(str_contains($notices, $expected) && str_contains($notices, 'drafts/held-slug.md: The scheduled post “Waiting Post” already uses its slug.'), ucfirst($run) . ' says neither file with the scheduled post\'s slug was imported, and names that post (' . $notices . ')');
        bts_check($posts('held-slug') === ['scheduled: Waiting Post'], ucfirst($run) . ' leaves the scheduled post the only post with its slug (' . implode(', ', $posts('held-slug')) . ')');
        bts_check($posts('draft-only-slug') === ($options === [] ? ['draft: Draft Holder'] : ['draft: Draft Holder', 'published: Published Over A Draft']), ucfirst($run) . ($options === [] ? ' leaves out' : ' imports') . ' a published file whose slug only a draft has (' . implode(', ', $posts('draft-only-slug')) . ')');
        $beside = '1 file(s) came in as posts of their own, beside a draft that has the same address and holds something else: published/draft-only-slug.md beside the draft “Draft Holder”.';
        bts_check(str_contains($notices, $beside) === ($options !== []), ucfirst($run) . ($options === [] ? ' has nothing to say of that' : ' says so, and names the draft') . ' (' . $notices . ')');
        bts_check($posts('free-slug') === ['published: Free File'], ucfirst($run) . ' imports a published file whose slug no post has, once (' . implode(', ', $posts('free-slug')) . ')');
    }
    // The post is there now, and the file is its file.
    $notices = mdf_notices(mdf_import_folders($site, $owner, ['force_import' => '1']));
    bts_check(!str_contains($notices, 'Draft Holder') && $posts('draft-only-slug') === ['draft: Draft Holder', 'published: Published Over A Draft'], 'Forced once more, the file goes over its own post, and the draft is not named (' . $notices . ')');
    bts_site_stop($site);
});

/** Every revision's text of the site, oldest first. */
function mdf_revisions(string $site): array
{
    return array_map('trim', array_column(bts_pdo()->query('SELECT content_body FROM `' . bts_site($site)['prefix'] . 'revisions` ORDER BY id')->fetchAll(PDO::FETCH_ASSOC), 'content_body'));
}

bts_section('An import loses nothing a post held', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    $content = bts_site($site)['root'] . '/_bonumark_stream/content/';
    $file = static fn(string $title, string $slug, string $body): string => "---\ntitle: {$title}\nslug: {$slug}\ndate: 2024-08-01\n---\n\n{$body}\n";
    $body = static fn(string $slug, string $type = 'stream'): string => trim((string)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type])['content_body'] ?? '(none)'));

    // A post and a Page written on this site, and files with their addresses.
    $fields = bts_form_fields(bts_request($site, '/', $owner)['body'], 'name="stream_body"');
    bts_request($site, '/admin/quick-post.php', $owner, ['stream_body' => 'My own words about the harbor.', 'stream_slug' => 'harbor', 'stream_submit_action' => 'publish'] + $fields);
    $fields = bts_form_fields(bts_request($site, '/admin/page-new.php', $owner)['body'], 'stream-editor-form');
    unset($fields['media_file']);
    bts_request($site, '/admin/page-new.php', $owner, ['page_title' => 'About', 'body_markdown' => 'My own Page.', 'stream_submit_action' => 'publish'] + $fields);
    bts_check($body('harbor') === 'My own words about the harbor.' && $body('about', 'page') === 'My own Page.', 'A post and a Page are written on the site');
    mdf_write($site, 'published', 'harbor.md', $file('Harbor', 'harbor', 'An old file about another harbor.'));
    mdf_write($site, 'pages/published', 'about.md', $file('About', 'about', 'An old Page.'));
    mdf_write($site, 'published', 'typo.md', $file('Typo', 'typo', 'Text with a tpyo.'));
    mdf_write($site, 'published', 'second.md', $file('Second', 'second', 'Another tpyo.'));
    $said = mdf_notices(mdf_import_folders($site, $owner));
    bts_check($body('harbor') === 'My own words about the harbor.' && $body('about', 'page') === 'My own Page.', 'An import leaves both as they are');
    bts_check(str_contains($said, '2 file(s) were left out, because a post has their address and holds something else: ') && str_contains($said, 'published/harbor.md and the published post “My own words') && str_contains($said, 'pages/published/about.md and the published Page “About”'), 'It names both files, each with what has its address (' . $said . ')');

    // A new file later needs no Force, and a file whose post holds the same is passed over.
    mdf_write($site, 'published', 'later.md', $file('Later', 'later', 'A file added later.'));
    $said = mdf_notices(mdf_import_folders($site, $owner));
    bts_check($body('later') === 'A file added later.' && str_contains($said, 'Imported or refreshed 1 content record(s). 2 file(s) were passed over, because their posts hold the same.'), 'A second import without Force brings in the new file alone (' . $said . ')');

    // Both quick edits settle the file of the post they change.
    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    $edited = bts_request($site, '/admin/stream-quick-edit.php', $owner, ['csrf_token' => $token, 'post_id' => (string)bts_row($site, 'posts', 'slug = ?', ['typo'])['id'], 'file' => 'typo.md', 'body' => 'Text corrected on the Stream.']);
    bts_check($edited['status'] === 200 && !is_file($content . 'published/typo.md') && !is_dir($content . 'published/set-aside'), 'Quick edit on the Stream removes the file the post was imported from (HTTP ' . $edited['status'] . ')');
    mdf_write($site, 'published', 'second.md', $file('Second', 'second', 'A newer file.'));
    $editor = '/admin/quick-edit.php?id=' . (int)bts_row($site, 'posts', 'slug = ?', ['second'])['id'];
    $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="stream_title"');
    bts_request($site, $editor, $owner, ['stream_title' => 'Second, corrected'] + $fields);
    $said = mdf_notices(bts_request($site, $editor, $owner));
    bts_check((string)bts_row($site, 'posts', 'slug = ?', ['second'])['title'] === 'Second, corrected' && is_file($content . 'published/set-aside/second.md') && str_contains($said, 'differed from this Stream Post, so it was kept'), 'Quick edit in Content sets aside a newer file at its place, and says so (' . $said . ')');

    // With Force the files win, and what they replace is kept and named.
    $said = mdf_notices(mdf_import_folders($site, $owner, ['force_import' => '1']));
    bts_check($body('harbor') === 'An old file about another harbor.' && $body('about', 'page') === 'An old Page.', 'With Force, both files are in');
    bts_check($body('typo') === 'Text corrected on the Stream.' && (string)bts_row($site, 'posts', 'slug = ?', ['second'])['title'] === 'Second, corrected', 'Neither corrected post is changed');
    bts_check(in_array('My own words about the harbor.', mdf_revisions($site), true) && in_array('My own Page.', mdf_revisions($site), true), 'What the post and the Page held is in Revisions');
    bts_check(str_contains($said, '2 post(s) held something else than their files') && str_contains($said, 'published/harbor.md replaced the published post “') && str_contains($said, 'pages/published/about.md replaced the published Page “About”'), 'The result names both (' . $said . ')');
    $kept = count(mdf_revisions($site));
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check(count(mdf_revisions($site)) === $kept, 'Forced again over posts that hold the same, it keeps no more revisions');
    $revisions = bts_request($site, '/admin/revisions.php?post_id=' . (int)bts_row($site, 'posts', 'slug = ?', ['harbor'])['id'], $owner)['body'];
    bts_check(str_contains($revisions, 'My own words about the harbor'), 'The post\'s Revisions shows what it held');

    // Where the revision can't be kept, the post isn't changed.
    mdf_write($site, 'published', 'harbor.md', $file('Harbor', 'harbor', 'A third text.'));
    $column = static fn(string $from, string $to) => bts_pdo()->exec("ALTER TABLE `{$prefix}revisions` RENAME COLUMN {$from} TO {$to}");
    $column('original_filename', 'not_there');
    $said = mdf_notices(mdf_import_folders($site, $owner, ['force_import' => '1']));
    $column('not_there', 'original_filename');
    bts_check($body('harbor') === 'An old file about another harbor.', 'A post whose revision can\'t be kept stays as it is (' . $said . ')');
    bts_site_stop($site);
});

bts_section('A file whose post is gone is not new', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    foreach (['trashed', 'deleted', 'stays'] as $slug) {
        mdf_write($site, 'published', $slug . '.md', "---\ntitle: " . ucfirst($slug) . "\nslug: {$slug}\ndate: 2024-08-01\n---\n\nText of {$slug}.\n");
    }
    mdf_import_folders($site, $owner);
    foreach (['trashed', 'deleted'] as $slug) {
        $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
        bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'file' => $slug . '.md']);
    }
    $token = bts_token(bts_request($site, '/admin/content.php?status=trash', $owner)['body']);
    bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)bts_row($site, 'trash', 'slug = ?', ['deleted'])['id']]);
    $said = mdf_notices(mdf_import_folders($site, $owner));
    $public = array_column(bts_pdo()->query('SELECT slug FROM `' . bts_site($site)['prefix'] . "posts` WHERE status = 'published' ORDER BY slug")->fetchAll(PDO::FETCH_ASSOC), 'slug');
    bts_check_same($public, ['stays'], 'After one post was moved to Trash and one deleted for good, the posts another import leaves published');
    bts_check(str_contains($said, 'published/deleted.md') && str_contains($said, 'no post has their addresses any more') && str_contains($said, 'published/trashed.md: The post “Trashed” in Trash has its address.'), 'It names both files, with the reason (' . $said . ')');
    // The server's own time of a file changes with its rights, or when the site moves.
    sleep(1);
    chmod(bts_site($site)['root'] . '/_bonumark_stream/content/published/deleted.md', 0644);
    mdf_import_folders($site, $owner);
    bts_check(bts_row($site, 'posts', 'slug = ?', ['deleted']) === [], 'Nor once the rights of its file were changed');
    // As an earlier version left it, which kept no list of the files.
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "settings` WHERE setting_key = 'markdown_folders_seen'");
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "settings` SET updated_at = NOW() WHERE setting_key = 'database_first_import_complete'");
    mdf_import_folders($site, $owner);
    bts_check(bts_row($site, 'posts', 'slug = ?', ['deleted']) === [], 'So does the first import after an upgrade');
    // With something else in it, it is new.
    mdf_write($site, 'published', 'deleted.md', "---\ntitle: Deleted\nslug: deleted\ndate: 2024-08-01\n---\n\nWritten again.\n");
    mdf_import_folders($site, $owner);
    bts_check_same(trim((string)(bts_row($site, 'posts', 'slug = ?', ['deleted'])['content_body'] ?? '')), 'Written again.', 'A file that was changed since is imported: its post');
    // A file left out because a post has its slug is new once that is changed.
    mdf_write($site, 'drafts', 'stays.md', "---\ntitle: Another\nslug: stays\n---\n\nA draft with a published post's slug.\n");
    mdf_import_folders($site, $owner);
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET slug = 'stays-elsewhere' WHERE slug = 'stays'");
    mdf_import_folders($site, $owner);
    bts_check_same((string)(bts_row($site, 'posts', "slug = 'stays'")['status'] ?? ''), 'draft', 'Left out for its slug, and imported again once the post has another: the status of its own post');
    bts_site_stop($site);
});

bts_section('Posts an earlier version made of files it read otherwise', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    mdf_write($site, 'published', 'no-title.md', "Words without a title.\n");
    mdf_write($site, 'published', 'toml.md', "+++\ntitle = 'Toml'\n+++\n\nWords.\n");
    mdf_write($site, 'published', 'listed.md', "---\ntitle: Listed\ntags: [a, b]\n---\nWords.\n");
    // As v0.8.11 stored them.
    bts_run($site, <<<'PHP'
        foreach (['no-title', 'toml', 'listed'] as $index => $name) {
            $page = bms_parse_markdown_string((string)file_get_contents(bms_content_path('published/' . $name . '.md')));
            $page['slug'] = $page['title'] === 'Untitled' ? 'untitled' . ($index > 0 ? '-' . $index : '') : $page['slug'];
            bms_upsert_database_content($page, 'published', $name . '.md', 1);
        }
        bms_set_setting('database_first_import_complete', '1');
        bts_out(1);
        PHP);
    $posts = static fn(): array => array_column(bts_pdo()->query("SELECT slug, title FROM `{$prefix}posts` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC), 'title', 'slug');
    $was = $posts();
    $said = mdf_notices(mdf_import_folders($site, $owner));
    bts_check($posts() === $was && str_contains($said, '3 file(s) were passed over, because their posts hold the same.'), 'An import knows each file\'s post (' . $said . ')');
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same($posts(), ['untitled' => 'no title', 'untitled-1' => 'Toml', 'listed' => 'Listed'], 'With Force, each post is refreshed at its address, and none is made twice');
    bts_site_stop($site);
});

bts_section('Publishing a draft settles its file', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $prefix = bts_site($site)['prefix'];
    $drafts = bts_site($site)['root'] . '/_bonumark_stream/content/drafts/';
    $slugs = ['by-list', 'in-bulk', 'by-time', 'by-editor', 'by-quick-edit'];
    foreach ($slugs as $slug) {
        mdf_write($site, 'drafts', $slug . '.md', "---\ntitle: " . ucwords(str_replace('-', ' ', $slug)) . "\nslug: {$slug}\nstatus: draft\ndate: 2024-08-01\n---\n\nText of {$slug}.\n");
    }
    mdf_write($site, 'pages/drafts', 'a-page.md', "---\ntitle: A page\nslug: a-page\ndate: 2024-08-01\n---\n\nText of a Page.\n");
    mdf_import_folders($site, $owner);
    $id = static fn(string $slug): string => (string)(bts_row($site, 'posts', 'slug = ?', [$slug])['id'] ?? 0);
    $token = static function (string $path = '/admin/content.php') use ($site, &$owner): string {
        return bts_token(bts_request($site, $path, $owner)['body']);
    };
    bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token(), 'post_id' => $id('by-list'), 'type' => 'draft', 'return' => 'content']);
    $list = bts_request($site, '/admin/content.php?status=draft', $owner)['body'];
    preg_match('/<input[^>]*type="checkbox"[^>]*name="([^"]+)"[^>]*value="([^"]*\b' . $id('in-bulk') . '\b[^"]*)"/', $list, $box);
    bts_request($site, '/admin/content.php?status=draft', $owner, ['csrf_token' => bts_token($list), 'bulk_action' => 'publish', $box[1] ?? 'none' => $box[2] ?? '']);
    foreach (['by-time' => 'publish', 'by-editor' => 'save'] as $slug => $then) {
        $editor = '/admin/edit.php?id=' . $id($slug);
        $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
        bts_request($site, $editor, $owner, ['stream_submit_action' => 'schedule', 'stream_scheduled_at' => gmdate('Y-m-d\TH:i', time() + 3600)] + $fields);
    }
    // Scheduled by an earlier version, which left the draft's file.
    mdf_write($site, 'drafts', 'by-time.md', "---\ntitle: By Time\nslug: by-time\nstatus: draft\ndescription: Only in the file\ndate: 2024-08-01\n---\n\nText of by-time.\n");
    bts_pdo()->exec("UPDATE `{$prefix}posts` SET scheduled_at = '2025-01-01 00:00:00' WHERE slug = 'by-time'");
    bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/scheduler.php'; bms_run_due_scheduled_posts(); bts_out(1);");
    $editor = '/admin/quick-edit.php?id=' . $id('by-quick-edit');
    $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="stream_title"');
    bts_request($site, $editor, $owner, ['stream_status' => 'published'] + $fields);
    bts_request($site, '/admin/page-publish.php', $owner, ['csrf_token' => $token('/admin/pages.php'), 'post_id' => $id('a-page')]);
    $status = static fn(): array => array_column(bts_pdo()->query("SELECT slug, GROUP_CONCAT(status) AS status FROM `{$prefix}posts` GROUP BY slug ORDER BY slug")->fetchAll(PDO::FETCH_ASSOC), 'status', 'slug');
    $expected = ['a-page' => 'published', 'by-editor' => 'scheduled', 'by-list' => 'published', 'by-quick-edit' => 'published', 'by-time' => 'published', 'in-bulk' => 'published'];
    bts_check_same($status(), $expected, 'Published from the list, in bulk, by time, by Quick edit, and scheduled in the editor, each post\'s status');
    bts_check_same(array_values(array_map('basename', glob($drafts . '*.md') ?: [])), [], 'The files left in drafts/');
    bts_check(str_contains((string)@file_get_contents($drafts . 'set-aside/by-time.md'), 'Only in the file'), 'The file of a post that was scheduled is set aside, not deleted: it can hold what the post doesn\'t');
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same($status(), $expected, 'After Force re-import, each post\'s status');
    // A file an earlier version left behind makes no second draft either.
    mdf_write($site, 'drafts', 'by-list.md', "---\ntitle: By List\nslug: by-list\nstatus: draft\ndate: 2024-08-01\n---\n\nText of by-list.\n");
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same($status(), $expected, 'With a published draft\'s file left behind, each post\'s status after Force');
    // Moved back to Drafts, a post isn't published again by its file.
    mdf_write($site, 'published', 'by-list.md', "---\ntitle: By List\nslug: by-list\ndate: 2024-08-01\n---\n\nText of by-list.\n");
    bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => $token(), 'post_id' => $id('by-list')]);
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same($status()['by-list'], 'draft', 'The status of a post moved back to Drafts, after Force');
    mdf_write($site, 'published', 'by-list.md', "---\ntitle: By List\nslug: by-list\ndate: 2024-08-01\n---\n\nText of by-list.\n");
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same($status()['by-list'], 'draft', 'Its status where an earlier version left its file');
    bts_site_stop($site);
});

bts_section('Files with one title or none', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $posts = static function () use ($site): array {
        return array_map('trim', array_column(bts_pdo()->query("SELECT CONCAT(post_type, ' ', slug) AS address, content_body FROM `" . bts_site($site)['prefix'] . 'posts` ORDER BY address')->fetchAll(PDO::FETCH_ASSOC), 'content_body', 'address'));
    };
    mdf_write($site, 'published', '2024-01-01-weekly.md', "---\ntitle: Weekly notes\n---\nWeek one.\n");
    mdf_write($site, 'published', '2024-01-08-weekly.md', "---\ntitle: Weekly notes\n---\nWeek two.\n");
    mdf_write($site, 'published', '2024-01-15-weekly.md', "---\ntitle: Weekly notes\n---\nWeek three.\n");
    mdf_write($site, 'published', 'Morning walk.md', "Morning words.\n");
    mdf_write($site, 'published', 'evening_walk.md', "Evening words.\n");
    mdf_write($site, 'published', 'one.md', "---\ntitle: One\nslug: shared\n---\nShared one.\n");
    mdf_write($site, 'published', 'two.md', "---\ntitle: Two\nslug: shared\n---\nShared two.\n");
    mdf_write($site, 'pages/published', 'first.md', "---\ntitle: A Page\n---\nPage one.\n");
    mdf_write($site, 'pages/published', 'second.md', "---\ntitle: A Page\n---\nPage two.\n");
    mdf_write($site, 'published', '東京.md', "---\ntitle: 東京\ndate: 2024-02-01\n---\nTokyo.\n");
    mdf_write($site, 'published', '大阪.md', "---\ntitle: 大阪\ndate: 2024-02-01\n---\nOsaka.\n");
    $said = mdf_notices(mdf_import_folders($site, $owner));
    $made = $posts();
    $expected = ['page a-page' => 'Page one.', 'page second' => 'Page two.', 'stream 2024-01-08-weekly' => 'Week three.', 'stream evening-walk' => 'Evening words.', 'stream morning-walk' => 'Morning words.',
        'stream post-2024-02-01' => 'Osaka.', 'stream post-2024-02-01-2' => 'Tokyo.', 'stream shared' => 'Shared one.', 'stream two' => 'Shared two.', 'stream weekly' => 'Week two.', 'stream weekly-notes' => 'Week one.'];
    $texts = array_values($made);
    sort($texts);
    $wanted = array_values($expected);
    sort($wanted);
    bts_check_same($texts, $wanted, 'The texts of the posts eleven files make');
    bts_check_same([$made['stream weekly-notes'] ?? '', $made['stream weekly'] ?? '', $made['stream shared'] ?? '', $made['stream two'] ?? '', $made['page a-page'] ?? '', $made['page second'] ?? '', $made['stream morning-walk'] ?? ''], ['Week one.', 'Week two.', 'Shared one.', 'Shared two.', 'Page one.', 'Page two.', 'Morning words.'], 'The first file has the address its title makes, another the one its name makes: their texts');
    bts_check((string)bts_row($site, 'posts', 'slug = ?', ['morning-walk'])['title'] === 'Morning walk' && (string)bts_row($site, 'posts', 'slug = ?', ['evening-walk'])['title'] === 'evening walk', 'A file without a title has its name as its title');
    bts_check(str_contains($said, 'Imported or refreshed 11 content record(s).') && str_contains($said, 'have the address of another file') && str_contains($said, 'published/two.md the slug two'), 'The result counts the posts, and names those with another address (' . $said . ')');

    // Again, with one file fewer: each file still finds its own post.
    unlink(bts_site($site)['root'] . '/_bonumark_stream/content/published/2024-01-01-weekly.md');
    unlink(bts_site($site)['root'] . '/_bonumark_stream/content/published/one.md');
    $said = mdf_notices(mdf_import_folders($site, $owner));
    bts_check($posts() === $made && str_contains($said, '9 file(s) were passed over'), 'Imported again without two of them, the others are passed over (' . $said . ')');
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check($posts() === $made && mdf_revisions($site) === [], 'So are they with Force: no post holds another one\'s text');
    bts_site_stop($site);
});

bts_section('A published file that is not public, and a bad one', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'America/Indianapolis']);
    $owner = bts_login($site);
    $files = [
        'jekyll' => "---\ntitle: Jekyll\npublished: false\ndate: 2024-03-01\n---\nWords.\n", 'hugo' => "---\ntitle: Hugo\ndraft: true # not yet\n---\nWords.\n", 'private' => "---\ntitle: Private\nstatus: private\n---\nWords.\n",
        'planned' => "---\ntitle: Planned\ndate: 2099-01-01\n---\nWords.\n", 'toml' => "+++\ntitle = \"Toml\"\ndraft = true\n+++\nWords.\n", 'odd-toml' => "+++\ntitle = \"Odd toml\"\nauthor = {name = \"A\"}\n+++\nWords.\n", 'empty' => "---\ntitle: Empty\n---\n",
        'public' => "---\ntitle: Public\nstatus: published\npublished: 2024-03-01\n---\nWords.\n", 'plain' => "---\ntitle: Plain\n---\nWords.\n",
        'long' => "---\ntitle: " . str_repeat('Long ', 60) . "\n---\nWords.\n", 'no-day' => "---\ntitle: No day\ndate: 2024-02-30\n---\nWords.\n", 'zz-last' => "---\ntitle: Zz last\n---\nWords.\n",
    ];
    foreach ($files as $name => $text) {
        mdf_write($site, 'published', $name . '.md', $text);
    }
    $said = mdf_notices(mdf_import_folders($site, $owner));
    $status = array_column(bts_pdo()->query('SELECT slug, status FROM `' . bts_site($site)['prefix'] . 'posts` ORDER BY slug')->fetchAll(PDO::FETCH_ASSOC), 'status', 'slug');
    bts_check_same($status, ['empty' => 'draft', 'hugo' => 'draft', 'jekyll' => 'draft', 'odd-toml' => 'draft', 'plain' => 'published', 'planned' => 'draft', 'private' => 'draft', 'public' => 'published', 'toml' => 'draft', 'zz-last' => 'published'], 'The status each file in published/ is imported with');
    bts_check(str_contains($said, '7 file(s) in a published/ folder came in as drafts:') && str_contains($said, 'published/jekyll.md is marked as not published') && str_contains($said, 'published/planned.md has a date that is still to come') && str_contains($said, 'published/odd-toml.md has a line in its +++ block'), 'Each draft is named with the reason (' . $said . ')');
    bts_check(str_contains($said, '2 file(s) were not imported.') && str_contains($said, 'published/long.md: Its title is 299 characters long.') && str_contains($said, 'published/no-day.md: Its date, 2024-02-30, is not a calendar date.'), 'Each file that can\'t be stored is named with the reason');
    $visitor = [];
    bts_check(!str_contains(bts_request($site, '/', $visitor)['body'], '/stream/planned/') && bts_request($site, '/stream/hugo/', $visitor)['status'] === 404, 'A visitor finds none of the drafts');
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check_same(array_column(bts_pdo()->query('SELECT slug, status FROM `' . bts_site($site)['prefix'] . 'posts` ORDER BY slug')->fetchAll(PDO::FETCH_ASSOC), 'status', 'slug'), $status, 'With Force, the statuses');
    // Published in Admin, such a draft's file is settled too.
    bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/content.php', $owner)['body']), 'post_id' => (string)bts_row($site, 'posts', 'slug = ?', ['hugo'])['id'], 'type' => 'draft', 'return' => 'content']);
    mdf_import_folders($site, $owner, ['force_import' => '1']);
    bts_check((string)bts_row($site, 'posts', 'slug = ?', ['hugo'])['status'] === 'published' && !is_file(bts_site($site)['root'] . '/_bonumark_stream/content/published/hugo.md'), 'A draft from published/ that is published in Admin stays published, and its file is settled');
    bts_site_stop($site);
});

bts_section('Settings blocks as other programs write them', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'timezone' => 'UTC']);
    $owner = bts_login($site);
    mdf_write($site, 'published', '2023-02-02-by-name.md', "---\ntitle: She said \"hi\"\ntags: [travel, \"photos, old\", 'it''s']\ndescription: >\n  Folded words\n  over lines\n---\nWords.\n");
    mdf_write($site, 'published', 'quoted.md', "---\ntitle: 'Quoted'\ntags:\n  - \"'quoted'\"\n  - He said \"hi\"\ncategory: [News]\n---\nWords.\n");
    mdf_write($site, 'published', 'toml.md', "+++\ntitle = 'Toml'\ndate = 2024-03-10T08:30:00-05:00\ntags = [\"a\", \"b\"]\n[params]\nx = 1\n+++\n\nToml words.\n");
    mdf_write($site, 'published', 'photo.md', "---\ntitle: Photo\nfeatured_media: media/2024/01/a.jpg\nlocation_name: \"A secret place\"\nlocation_locality: \"Paoli\"\nlocation_display_mode: city\n---\n");
    mdf_import_folders($site, $owner);
    $row = static fn(string $slug): array => bts_row($site, 'posts', 'slug = ?', [$slug]);
    $tags = static fn(string $slug): array => array_column(bts_pdo()->query('SELECT t.name FROM `' . bts_site($site)['prefix'] . 'post_terms` pt JOIN `' . bts_site($site)['prefix'] . "terms` t ON t.id = pt.term_id WHERE t.term_type = 'tag' AND pt.post_id = " . (int)$row($slug)['id'] . ' ORDER BY t.id')->fetchAll(PDO::FETCH_ASSOC), 'name');
    bts_check_same([(string)$row('she-said-hi')['title'], $tags('she-said-hi'), (string)$row('she-said-hi')['description'], (string)$row('she-said-hi')['published_at']], ['She said "hi"', ['travel', 'photos, old', "it's"], 'Folded words over lines', '2023-02-02 00:00:00'], 'A Jekyll file\'s title, tags, description and time');
    bts_check_same([(string)$row('quoted')['title'], $tags('quoted')], ['Quoted', ["'quoted'", 'He said "hi"']], 'Quotation marks in a title and in tags');
    bts_check_same([trim((string)$row('toml')['content_body']), $tags('toml'), (string)$row('toml')['published_at'], (string)$row('toml')['status']], ['Toml words.', ['a', 'b'], '2024-03-10 13:30:00', 'published'], 'A Hugo file\'s text, tags, time and status');
    bts_check_same(trim((string)$row('photo')['content_body']), '', 'The text of a file that has only a settings block');
    $visitor = [];
    $page = bts_request($site, '/stream/photo/', $visitor);
    bts_check($page['status'] === 200 && !str_contains($page['body'], 'A secret place'), 'Its page doesn\'t show the place it hides');

    // The same file, uploaded alone.
    $preview = mdf_preview($site, $owner, 'alone.md', 'text/markdown', "---\ntitle: Alone\nfeatured_media: media/2024/01/a.jpg\nlocation_name: \"A secret place\"\nlocation_locality: \"Paoli\"\nlocation_display_mode: city\n---\n");
    mdf_confirm($site, $owner, $preview);
    bts_check_same(trim((string)$row('alone')['content_body']), '', 'Uploaded alone, its text');
    bts_site_stop($site);
});

bts_section('A first line with spaces before its # shows', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    $file = static fn(string $title, string $slug, string $extra, string $body): string => "---\ntitle: {$title}\nslug: {$slug}\nstatus: published\n{$extra}date: 2024-08-01\n---\n\n{$body}\n";
    mdf_write($site, 'published', 'indented-title.md', $file('Indented title', 'indented-title', '', "  # Notes from the harbor\n\nThe tide was out."));
    mdf_write($site, 'published', 'tab-title.md', $file('Tab title', 'tab-title', '', "\t# Notes with a tab\n\nThe tide came in."));
    mdf_write($site, 'published', 'plain-title.md', $file('Plain title', 'plain-title', '', "# Left out as before\n\nOnly this shows."));
    mdf_write($site, 'published', 'indented-sub.md', $file('Indented sub', 'indented-sub', '', "  ## A smaller heading\n\nUnder it."));
    mdf_write($site, 'pages/published', 'indented-page.md', $file('Indented page', 'indented-page', "content_type: page\n", "  # About the harbor\n\nA Page."));
    $imported = mdf_import_folders($site, $owner);
    $stored = static fn(string $slug, string $type): string => ltrim((string)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, $type])['content_body'] ?? ''), "\n");
    bts_check(str_starts_with($stored('indented-title', 'stream'), '  # Notes from the harbor') && str_starts_with($stored('indented-page', 'page'), '  # About the harbor'),
        'Markdown Folders stores each first line with its spaces (' . mdf_notices($imported) . ')');
    $visitor = [];
    $article = static function (string $html): string {
        return preg_match('~<article\b.*?</article>~s', $html, $match) === 1 ? $match[0] : '';
    };
    $post = $article((string)bts_request($site, '/stream/indented-title/', $visitor)['body']);
    bts_check(str_contains($post, '<p># Notes from the harbor</p>') && str_contains($post, '<p>The tide was out.</p>'), 'The Stream Post\'s page shows its first line with spaces before its # as text');
    $tab = $article((string)bts_request($site, '/stream/tab-title/', $visitor)['body']);
    bts_check(str_contains($tab, '<p># Notes with a tab</p>') && str_contains($tab, '<p>The tide came in.</p>'), 'A first line with a tab before its # shows as text too');
    $home = (string)bts_request($site, '/', $visitor)['body'];
    bts_check(str_contains($home, '<p># Notes from the harbor</p>'), 'Home shows that first line as text in the post\'s card');
    $feed = (string)bts_request($site, '/stream/feed.xml', $visitor)['body'];
    bts_check(str_contains(html_entity_decode($feed, ENT_QUOTES | ENT_XML1, 'UTF-8'), '<p># Notes from the harbor</p>'), '/stream/feed.xml shows that first line as text');
    $page = (string)bts_request($site, '/pages/indented-page/', $visitor)['body'];
    bts_check(str_contains($page, '<p># About the harbor</p>') && str_contains($page, '<p>A Page.</p>'), 'The Page shows its first line with spaces before its # as text');
    $plain = $article((string)bts_request($site, '/stream/plain-title/', $visitor)['body']);
    bts_check(!str_contains($plain, 'Left out as before') && str_contains($plain, '<p>Only this shows.</p>'), 'A first line that starts with # is still left out');
    $sub = $article((string)bts_request($site, '/stream/indented-sub/', $visitor)['body']);
    bts_check(str_contains($sub, '<h2 id="a-smaller-heading">A smaller heading</h2>'), 'A first line with spaces before its ## is still a heading, with its id (' . bts_show(preg_match('~<h2\b[^>]*>.*?</h2>~s', $sub, $h2) === 1 ? $h2[0] : '') . ')');
    bts_site_stop($site);
});

bts_finish('Markdown import test');
