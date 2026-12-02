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
 * each file's own time.
 *
 * The folders System Check names. System Check names the folders Markdown
 * Folders reads, and a file placed in each of them is imported: drafts/ as a
 * draft, published/ as published, pages/ as Pages. The Markdown Folders
 * screen names the same folders, and System Check warns about a file left in
 * _bonumark_stream/content/import-markdown/, which earlier versions of the
 * check named but Markdown Folders has never read.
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

bts_finish('Markdown import test');
