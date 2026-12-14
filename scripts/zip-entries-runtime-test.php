<?php
/**
 * One check of ZIP entries, runtime test (Work 64B).
 *
 * Upgrade packages, theme packages, and the Bonumark export, Bluesky and
 * Twitter/X archives the importers read all check their entries with
 * zip-entries.php. Each check runs through every caller it applies to,
 * inside a disposable install, with the caller's own limits and messages:
 *
 * - A name is unsafe when it is empty, starts with a slash or a drive
 *   letter, has a .. segment, or holds "../"; a backslash counts as a slash.
 * - Upgrade and theme packages: how many entries, how long and how deep a
 *   name, a symbolic link, the size of one entry and of all of them as the
 *   ZIP declares them, each at its limit and one past it; a link or, for a
 *   theme, a file it may not hold, left after the extraction; and the files
 *   a theme may hold.
 * - Upgrade and theme packages whose entries hold more than they declare:
 *   the bytes written are held to the same limits (Work 66C).
 * - The importers read an entry only up to its size, as the ZIP declares it
 *   and as it is read; they skip an entry with an unsafe name, and the
 *   Bluesky and Twitter/X importers say so; a restore copies media only from
 *   the export's media folder, and leaves nothing of one it could not copy.
 *
 * ZIPs that must declare a size their data does not have, or hold a link,
 * are written by hand.
 *
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables and temporary folders are
 * created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

const BZT_MIB = 1048576;

/**
 * Write a ZIP of stored entries by hand: each [name, data, the size it
 * declares (its own when null), a Unix file mode (none when null)].
 */
function bzt_zip_by_hand(string $path, array $entries): string
{
    $out = '';
    $central = '';
    foreach ($entries as $entry) {
        [$name, $data, $declared, $mode] = $entry + [null, '', null, null];
        $name = (string)$name;
        $data = (string)$data;
        $crc = crc32($data);
        $size = strlen($data);
        $declared ??= $size;
        $offset = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 0, 0, 0, $crc, $size, $declared, strlen($name), 0) . $name . $data;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, $mode !== null ? (3 << 8) | 20 : 20, 20, 0, 0, 0, 0, $crc, $size, $declared, strlen($name), 0, 0, 0, 0, $mode !== null ? ($mode << 16) : 0, $offset) . $name;
    }
    $out .= $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($out), 0);
    file_put_contents($path, $out);
    return $path;
}

/**
 * Write a ZIP of deflated entries by hand: each [name, data, the size it
 * declares]. The data is compressed, so a ZIP of a few kilobytes can hold
 * megabytes while it declares a few bytes.
 */
function bzt_deflated_zip_by_hand(string $path, array $entries): string
{
    $out = '';
    $central = '';
    foreach ($entries as [$name, $data, $declared]) {
        $compressed = (string)gzdeflate((string)$data, 9);
        $crc = crc32((string)$data);
        $offset = strlen($out);
        $out .= pack('VvvvvvVVVvv', 0x04034b50, 20, 0, 8, 0, 0, $crc, strlen($compressed), (int)$declared, strlen((string)$name), 0) . $name . $compressed;
        $central .= pack('VvvvvvvVVVvvvvvVV', 0x02014b50, 20, 20, 0, 8, 0, 0, $crc, strlen($compressed), (int)$declared, strlen((string)$name), 0, 0, 0, 0, 0, $offset) . $name;
    }
    $out .= $central . pack('VvvvvVVv', 0x06054b50, 0, 0, count($entries), count($entries), strlen($central), strlen($out), 0);
    file_put_contents($path, $out);
    return $path;
}

/** Write a ZIP with ZipArchive: name => contents, or ['file' => a file to add]. */
function bzt_zip(string $path, array $entries): string
{
    $zip = new ZipArchive();
    if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not write ' . $path);
    }
    foreach ($entries as $name => $contents) {
        is_array($contents) ? $zip->addFile($contents['file'], (string)$name) : $zip->addFromString((string)$name, $contents);
    }
    $zip->close();
    return $path;
}

$site = bts_site_start();
$work = bts_temp_dir('zip-entries');
$mib10 = $work . '/ten-mib.bin';
file_put_contents($mib10, str_repeat('u', 10 * BZT_MIB));
$mib5 = $work . '/five-mib.bin';
file_put_contents($mib5, str_repeat('t', 5 * BZT_MIB));

bts_section('Upgrade and theme packages', static function () use ($site, $work, $mib10, $mib5): void {
    // [caller, what the ZIP holds, a ZIP, what to plant where it extracts, the message or the files extracted]
    $cases = [];
    $callers = [
        'upgrade' => ['prefix' => 'Upgrade package', 'unsafe' => 'Unsafe ZIP package path detected.', 'entries' => 700, 'entry' => 10, 'total' => 50, 'depth' => 12, 'file' => $mib10, 'extension' => 'php'],
        'theme' => ['prefix' => 'Theme package', 'unsafe' => 'Unsafe ZIP path detected.', 'entries' => 250, 'entry' => 5, 'total' => 15, 'depth' => 10, 'file' => $mib5, 'extension' => 'css'],
    ];
    foreach ($callers as $caller => $limits) {
        $p = $limits['prefix'];
        $zip = static fn(string $label, array $entries): string => bzt_zip($work . '/' . $caller . '-' . md5($label) . '.zip', $entries);
        $byHand = static fn(string $label, array $entries): string => bzt_zip_by_hand($work . '/' . $caller . '-' . md5($label) . '.zip', $entries);
        $ok = 'pkg/style.css';
        foreach (['../escape.css', '/absolute.css', 'C:/drive.css', 'c:escape.css', 'pkg\\..\\..\\escape.css', 'pkg/../../escape.css', 'pkg/..', '..', 'pkg/x../escape.css', 'pkg\\x..\\escape.css'] as $name) {
            $cases[] = [$caller, 'an entry named ' . $name, $zip($name, [$ok => 'a{}', $name => 'b{}']), '', $limits['unsafe']];
        }
        $cases[] = [$caller, 'an entry with an empty name', $byHand('empty name', [[$ok, 'a{}'], ['', 'b{}']]), '', $limits['unsafe']];
        $long = 'pkg/' . str_repeat('n', 235 - strlen($limits['extension'])) . '.' . $limits['extension'];
        $cases[] = [$caller, 'a name of 240 characters', $zip('240', [$long => 'a{}']), '', 'extracted 1'];
        $cases[] = [$caller, 'a name of 241 characters', $zip('241', ['p' . $long => 'a{}']), '', $p . ' contains paths that are too deep or too long.'];
        $deep = implode('/', array_fill(0, $limits['depth'], 'd')) . '/f.css';
        $cases[] = [$caller, 'a file ' . $limits['depth'] . ' folders deep', $zip('deep', [$deep => 'a{}']), '', 'extracted 1'];
        $cases[] = [$caller, 'a file ' . ($limits['depth'] + 1) . ' folders deep', $zip('deeper', ['d/' . $deep => 'a{}']), '', $p . ' contains paths that are too deep or too long.'];
        $cases[] = [$caller, 'a symbolic link', $byHand('link', [[$ok, 'a{}'], ['pkg/link.css', 'style.css', null, 0120777]]), '', $p . ' contains a symbolic link, which is not allowed.'];
        $cases[] = [$caller, 'an entry of ' . $limits['entry'] . ' MiB', $zip('entry at limit', ['pkg/big.css' => ['file' => $limits['file']]]), '', 'extracted 1'];
        $cases[] = [$caller, 'an entry that declares ' . $limits['entry'] . ' MiB and a byte', $byHand('entry past limit', [[$ok, 'a{}'], ['pkg/big.css', 'b{}', $limits['entry'] * BZT_MIB + 1]]), '', $p . ' contains a file larger than the allowed limit.'];
        $full = [];
        for ($i = 0; $i < $limits['total'] / $limits['entry']; $i++) {
            $full['pkg/part' . $i . '.css'] = ['file' => $limits['file']];
        }
        $cases[] = [$caller, 'entries of ' . $limits['total'] . ' MiB in all', $zip('total at limit', $full), '', 'extracted ' . count($full)];
        $over = [];
        foreach (array_keys($full) as $name) {
            $over[] = [$name, 'a{}', $limits['entry'] * BZT_MIB];
        }
        $over[] = ['pkg/more.css', 'b{}', 1];
        $cases[] = [$caller, 'entries that declare ' . $limits['total'] . ' MiB and a byte in all', $byHand('total past limit', $over), '', $p . ' expands beyond the allowed size limit.'];
        $many = [];
        for ($i = 0; $i < $limits['entries']; $i++) {
            $many['pkg/f' . $i . '.css'] = 'x{}';
        }
        $cases[] = [$caller, $limits['entries'] . ' entries', $zip('entries at limit', $many), '', 'extracted ' . $limits['entries']];
        $cases[] = [$caller, ($limits['entries'] + 1) . ' entries', $zip('entries past limit', $many + ['pkg/one-more.css' => 'x{}']), '', $p . ' has an unsafe number of files.'];
        $cases[] = [$caller, 'no entries', $byHand('no entries', []), '', $p . ' has an unsafe number of files.'];
        $cases[] = [$caller, 'a link left where it extracts', $zip('planted link', [$ok => 'a{}']), 'link', $p . ' extracted a symbolic link, which is not allowed.'];
        $cases[] = [$caller, 'a folder it cannot extract into', $zip('no folder', [$ok => 'a{}']), 'not a folder', $caller === 'upgrade' ? 'Could not extract the upgrade package.' : 'Could not extract the theme package.'];
        $cases[] = [$caller, 'files with double slashes and backslashes', $zip('slashes', ['pkg//a.css' => 'a{}', 'pkg\\b.css' => 'b{}']), '', 'extracted 2'];
    }
    // What a theme may hold, before and after extraction.
    $theme = static fn(string $label, array $entries): string => bzt_zip($work . '/theme-' . md5($label) . '.zip', $entries);
    $cases[] = ['theme', 'an SVG file', $theme('svg', ['pkg/style.css' => 'a{}', 'pkg/logo.svg' => '<svg/>']), '', 'the SVG message'];
    $cases[] = ['theme', 'a PHP file', $theme('php', ['pkg/style.css' => 'a{}', 'pkg/functions.php' => '<?php']), '', 'Theme package contains a file type or path that is not allowed: functions.php'];
    $cases[] = ['theme', 'a file it may not hold, left where it extracts', $theme('planted file', ['pkg/style.css' => 'a{}']), 'file', 'Theme package extracted a file that is not allowed: planted.php'];

    $results = bts_run($site, <<<'PHP'
require_once __DIR__ . '/_bonumark_stream/app/upgrader.php';
require_once __DIR__ . '/_bonumark_stream/app/theme-installer.php';
$remove = static function (string $path) use (&$remove): void {
    if (is_link($path) || is_file($path)) {
        unlink($path);
        return;
    }
    if (is_dir($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    }
};
$out = [];
foreach ($arguments['cases'] as $index => [$caller, $label, $path, $plant]) {
    $folder = sys_get_temp_dir() . '/bzt-' . bin2hex(random_bytes(6));
    mkdir($folder, 0700, true);
    $destination = $folder . '/into';
    if ($plant === 'not a folder') {
        file_put_contents($folder . '/file', 'x');
        $destination = $folder . '/file/into';
    } else {
        mkdir($destination, 0700, true);
    }
    if ($plant === 'link') {
        file_put_contents($folder . '/outside.css', 'x');
        symlink($folder . '/outside.css', $destination . '/planted.css');
    }
    if ($plant === 'file') {
        file_put_contents($destination . '/planted.php', '<?php');
    }
    $zip = new ZipArchive();
    $opened = $zip->open($path);
    try {
        if ($opened !== true) {
            throw new RuntimeException('The ZIP did not open: ' . $opened);
        }
        $caller === 'upgrade' ? bms_upgrade_safe_extract($zip, $destination) : bms_theme_installer_safe_extract($zip, $destination);
        $files = 0;
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($destination, FilesystemIterator::SKIP_DOTS)) as $item) {
            $files += $item->isFile() ? 1 : 0;
        }
        $out[$index] = 'extracted ' . $files;
    } catch (Throwable $e) {
        $out[$index] = $e->getMessage();
    } finally {
        if ($opened === true) {
            $zip->close();
        }
        $remove($folder);
    }
}
$out['the SVG message'] = bms_theme_svg_not_allowed_message('pkg/logo.svg');
bts_out($out);
PHP, ['cases' => array_map(static fn(array $case): array => [$case[0], $case[1], $case[2], $case[3]], $cases)]);

    foreach ($cases as $index => [$caller, $label, , , $expected]) {
        $expected = $expected === 'the SVG message' ? (string)($results['the SVG message'] ?? '') : $expected;
        $got = (string)($results[$index] ?? 'no result');
        bts_check($got === $expected, ($caller === 'upgrade' ? 'An ' : 'A ') . $caller . ' package with ' . $label . ': ' . bts_show($got));
    }
});

bts_section('Packages whose entries hold more than they declare', static function () use ($site, $work): void {
    // [caller, what the ZIP holds, a ZIP, the limit in bytes, the message it is refused with]
    $cases = [];
    $callers = [
        'upgrade' => ['prefix' => 'Upgrade package', 'entry' => 10, 'total' => 50, 'name' => 'pkg/big.php'],
        'theme' => ['prefix' => 'Theme package', 'entry' => 5, 'total' => 15, 'name' => 'pkg/big.css'],
    ];
    foreach ($callers as $caller => $limits) {
        $p = $limits['prefix'];
        $path = static fn(string $label): string => $work . '/' . $caller . '-' . md5($label) . '-deflated.zip';
        $entry = $limits['entry'] * BZT_MIB;
        $cases[] = [$caller, 'an entry that declares 3 bytes and holds ' . $limits['entry'] . ' MiB and a byte', bzt_deflated_zip_by_hand($path('entry'), [[$limits['name'], str_repeat('u', $entry + 1), 3]]), $entry, $p . ' contains a file larger than the allowed limit.'];
        // Entries of one MiB less than the entry limit each, one more than
        // the total limit holds, each declaring 3 bytes.
        $each = $entry - BZT_MIB;
        $many = [];
        for ($i = 0; $i <= intdiv($limits['total'] * BZT_MIB, $each); $i++) {
            $many[] = [str_replace('big', 'part' . $i, $limits['name']), str_repeat('t', $each), 3];
        }
        $cases[] = [$caller, count($many) . ' entries that declare 3 bytes each and hold ' . ($each / BZT_MIB) . ' MiB each', bzt_deflated_zip_by_hand($path('total'), $many), $limits['total'] * BZT_MIB, $p . ' expands beyond the allowed size limit.'];
    }

    $results = bts_run($site, <<<'PHP'
require_once __DIR__ . '/_bonumark_stream/app/upgrader.php';
require_once __DIR__ . '/_bonumark_stream/app/theme-installer.php';
$out = ['libzip' => defined('ZipArchive::LIBZIP_VERSION') ? ZipArchive::LIBZIP_VERSION : 'unknown'];
foreach ($arguments['cases'] as $index => [$caller, $path]) {
    $destination = sys_get_temp_dir() . '/bzt-' . bin2hex(random_bytes(6));
    mkdir($destination, 0700, true);
    $zip = new ZipArchive();
    $opened = $zip->open($path);
    $outcome = 'extracted';
    try {
        if ($opened !== true) {
            throw new RuntimeException('The ZIP did not open: ' . $opened);
        }
        $caller === 'upgrade' ? bms_upgrade_safe_extract($zip, $destination) : bms_theme_installer_safe_extract($zip, $destination);
    } catch (Throwable $e) {
        $outcome = $e->getMessage();
    }
    if ($opened === true) {
        $zip->close();
    }
    // What is left where it extracted, before the caller removes it.
    $bytes = 0;
    $largest = 0;
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($destination, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $item) {
        if ($item->isFile()) {
            $bytes += $item->getSize();
            $largest = max($largest, $item->getSize());
            unlink($item->getPathname());
        } else {
            rmdir($item->getPathname());
        }
    }
    rmdir($destination);
    $out[$index] = ['outcome' => $outcome, 'bytes' => $bytes, 'largest' => $largest];
}
bts_out($out);
PHP, ['cases' => array_map(static fn(array $case): array => [$case[0], $case[2]], $cases)]);

    foreach ($cases as $index => [$caller, $label, $zipPath, $limit, $expected]) {
        $got = $results[$index] ?? ['outcome' => 'no result', 'bytes' => -1, 'largest' => -1];
        // A libzip that stops reading an entry at the size it declares
        // reports the read as failed, and the package as one it could not
        // extract: that refuses it too.
        $refusals = [$expected, $caller === 'upgrade' ? 'Could not extract the upgrade package.' : 'Could not extract the theme package.'];
        bts_check(in_array($got['outcome'], $refusals, true) && $got['bytes'] <= $limit && $got['largest'] <= $limit,
            ($caller === 'upgrade' ? 'An ' : 'A ') . $caller . ' package of ' . filesize($zipPath) . ' bytes with ' . $label . ' is refused, with no more than its limit written: '
            . bts_show($got) . ', libzip ' . bts_show($results['libzip'] ?? ''));
    }
});

bts_section('The importers', static function () use ($site, $work): void {
    $export = "Bonumark Stream export\nType: content\nVersion: 0.8.7\n";
    $post = static fn(string $title): string => "---\ntitle: " . $title . "\nslug: " . strtolower($title) . "\n---\nThe post " . $title . ".\n";
    $tweets = 'window.YTD.tweets.part0 = [{"tweet": {"id_str": "1234567", "full_text": "A tweet", "created_at": "Wed Jan 01 10:00:00 +0000 2025"}}]';
    $jpeg = "\xFF\xD8\xFF\xE0" . str_repeat("\x00", 60) . "\xFF\xD9";
    $imports = [
        'Bonumark export, unsafe names' => ['BMS_BonumarkExportImporter', bzt_zip($work . '/export-names.zip', [
            'EXPORT.txt' => $export,
            'content/published/good.md' => $post('Good'),
            '../content/published/up.md' => $post('Up'),
            'content/published/../../escape.md' => $post('Escape'),
            'C:/content/published/drive.md' => $post('Drive'),
            'content/published/x../dots.md' => $post('Dots'),
            'content\\published\\..\\..\\back.md' => $post('Back'),
            'media/2025/photo.png' => base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='),
            'media/../outside.png' => 'x',
            'media/2025/../../outside.png' => 'x',
            'media\\..\\..\\outside.png' => 'x',
        ]), 'export.zip'],
        'Bonumark export, an EXPORT.txt that declares more than 32 KiB' => ['BMS_BonumarkExportImporter', bzt_zip_by_hand($work . '/export-declared.zip', [
            ['EXPORT.txt', $export, 32769],
            ['content/published/good.md', $post('Good')],
        ]), 'export.zip'],
        'Bonumark export, an EXPORT.txt of 32 KiB' => ['BMS_BonumarkExportImporter', bzt_zip($work . '/export-at-limit.zip', [
            'EXPORT.txt' => str_pad($export, 32768, ' '),
            'content/published/good.md' => $post('Good'),
        ]), 'export.zip'],
        'Bonumark export, an EXPORT.txt longer than it declares' => ['BMS_BonumarkExportImporter', bzt_zip_by_hand($work . '/export-read.zip', [
            ['EXPORT.txt', str_pad($export, 40000, ' '), 100],
            ['content/published/good.md', $post('Good')],
        ]), 'export.zip'],
        'Bonumark export, a post that declares more than 4 MiB' => ['BMS_BonumarkExportImporter', bzt_zip_by_hand($work . '/export-post.zip', [
            ['EXPORT.txt', $export],
            ['content/published/good.md', $post('Good')],
            ['content/published/large.md', $post('Large'), 4194305],
        ]), 'export.zip'],
        'Bluesky, unsafe names' => ['BMS_BlueskyArchiveImporter', bzt_zip($work . '/bluesky-names.zip', [
            '../repo.car' => 'x', 'C:/repo.car' => 'x', 'a\\..\\repo.car' => 'x', '/repo.car' => 'x', 'x../repo.car' => 'x', 'folder.car/' => '',
        ]), 'bluesky.zip'],
        'Bluesky, a CAR that declares more than 128 MB' => ['BMS_BlueskyArchiveImporter', bzt_zip_by_hand($work . '/bluesky-declared.zip', [['repo.car', 'not a car', 128000001]]), 'bluesky.zip'],
        'Bluesky, a CAR that declares 128 MB' => ['BMS_BlueskyArchiveImporter', bzt_zip_by_hand($work . '/bluesky-at-limit.zip', [['repo.car', 'not a car', 128000000]]), 'bluesky.zip'],
        'Twitter/X, unsafe names' => ['BMS_TwitterArchiveImporter', bzt_zip($work . '/twitter-names.zip', [
            'data/tweets.js' => $tweets, 'data/../tweets.js' => $tweets, '../data/tweets.js' => $tweets, 'C:/data/tweets.js' => $tweets, '/data/tweets-part1.js' => $tweets, 'data\\..\\..\\tweets.js' => $tweets,
        ]), 'twitter.zip'],
        'Twitter/X, an image that declares more than 8 MiB' => ['BMS_TwitterArchiveImporter', bzt_zip_by_hand($work . '/twitter-declared.zip', [
            ['data/tweets.js', $tweets], ['data/tweets_media/1234567-a.jpg', $jpeg], ['data/tweets_media/1234567-b.jpg', $jpeg, 8 * BZT_MIB + 1],
        ]), 'twitter.zip'],
        'Twitter/X, an image longer than it declares' => ['BMS_TwitterArchiveImporter', bzt_zip_by_hand($work . '/twitter-read.zip', [
            ['data/tweets.js', $tweets], ['data/tweets_media/1234567-c.jpg', $jpeg . str_repeat("\x00", 8 * BZT_MIB), strlen($jpeg)],
        ]), 'twitter.zip'],
    ];
    $media = bzt_zip_by_hand($work . '/media.zip', [
        ['media/a.png', str_repeat('p', 100)],
        ['media/empty.png', ''],
        ['media/lie.png', str_repeat('l', 100), 10],
        ['export/media/a.png', str_repeat('q', 100)],
        ['markdown/x.md', 'x'],
    ]);
    // [entry, at most, the export's folder, the result]
    $entries = [
        ['media/a.png', 100, '', 'staged 100 bytes, 600'],
        ['media/a.png', 99, '', 'The export does not include a readable copy of a.png.'],
        ['media/empty.png', 100, '', 'The export does not include a readable copy of empty.png.'],
        ['media/missing.png', 100, '', 'The export does not include a readable copy of missing.png.'],
        ['media/lie.png', 50, '', 'Could not read lie.png from the export.'],
        ['export/media/a.png', 100, 'export/', 'staged 100 bytes, 600'],
        ['media/a.png', 100, 'export/', 'The export names a media file outside its media folder.'],
        ['markdown/x.md', 100, '', 'The export names a media file outside its media folder.'],
        ['media/../media/a.png', 100, '', 'The export names a media file outside its media folder.'],
        ['/media/a.png', 100, '', 'The export names a media file outside its media folder.'],
        ['C:/media/a.png', 100, '', 'The export names a media file outside its media folder.'],
        ['media/x../a.png', 100, '', 'The export names a media file outside its media folder.'],
        ['media\\..\\media\\a.png', 100, '', 'The export names a media file outside its media folder.'],
        ['media\\a.png', 100, '', 'staged 100 bytes, 600'],
    ];

    $results = bts_run($site, <<<'PHP'
require_once __DIR__ . '/_bonumark_stream/app/importers.php';
foreach (['BonumarkExportImporter', 'BlueskyArchiveImporter', 'TwitterArchiveImporter'] as $class) {
    require_once __DIR__ . '/_bonumark_stream/app/importers/' . $class . '.php';
}
$out = ['imports' => [], 'entries' => []];
foreach ($arguments['imports'] as $label => [$class, $path, $name]) {
    $result = (new $class())->importPreview(['name' => $name, 'tmp_name' => $path]);
    $out['imports'][$label] = [
        'items' => array_map(static fn(BMS_ImportItem $item): string => $item->title, $result->items),
        'warnings' => array_merge($result->allWarnings(), ...array_map(static fn(BMS_ImportItem $item): array => $item->warnings, $result->items)),
        'errors' => $result->errors,
        'media' => array_map(static fn(array $media): string => (string)($media['public_path'] ?? $media['path'] ?? ''), (array)($result->mediaLibrary['items'] ?? [])),
    ];
}
$zip = new ZipArchive();
$zip->open($arguments['media']);
foreach ($arguments['entries'] as $index => [$entry, $max, $root]) {
    $token = bms_import_staging_token();
    try {
        $staged = bms_import_extract_archive_entry($zip, $entry, $token, $max, $root);
        $path = bms_import_staging_path($token, $staged);
        $out['entries'][$index] = 'staged ' . filesize($path) . ' bytes, ' . decoct(fileperms($path) & 0777);
    } catch (RuntimeException $e) {
        $out['entries'][$index] = $e->getMessage();
    }
    $out['left'][$index] = count(glob(bms_import_staging_root($token) . '/*') ?: []);
    bms_import_cleanup_staging_token($token);
}
$zip->close();
bts_out($out);
PHP, ['imports' => $imports, 'media' => $media, 'entries' => array_map(static fn(array $entry): array => array_slice($entry, 0, 3), $entries)]);

    $import = static fn(string $label): array => (array)($results['imports'][$label] ?? []);
    $named = static fn(array $warnings): array => array_values(array_filter($warnings, static fn(string $warning): bool => str_starts_with($warning, 'Skipped unsafe archive path: ')));

    $restore = $import('Bonumark export, unsafe names');
    bts_check(($restore['items'] ?? null) === ['Good'] && ($restore['errors'] ?? null) === [], 'A restore reads only the post whose entry has a safe name: ' . bts_show($restore['items'] ?? null));
    bts_check(($restore['media'] ?? null) === ['media/2025/photo.png'], 'A restore lists only the media file in its media folder: ' . bts_show($restore['media'] ?? null));
    foreach (['an EXPORT.txt that declares more than 32 KiB', 'an EXPORT.txt longer than it declares'] as $case) {
        $restore = $import('Bonumark export, ' . $case);
        bts_check(($restore['errors'] ?? null) === ['This ZIP does not appear to be a Bonumark Stream export.'] && ($restore['items'] ?? null) === [], 'A restore of ' . $case . ' does not read it: ' . bts_show($restore['errors'] ?? null));
    }
    $restore = $import('Bonumark export, an EXPORT.txt of 32 KiB');
    bts_check(($restore['items'] ?? null) === ['Good'], 'A restore reads an EXPORT.txt of 32 KiB: ' . bts_show($restore['items'] ?? null));
    $restore = $import('Bonumark export, a post that declares more than 4 MiB');
    bts_check(($restore['items'] ?? null) === ['Good'], 'A restore does not read a post that declares more than 4 MiB: ' . bts_show($restore['items'] ?? null));

    $bluesky = $import('Bluesky, unsafe names');
    bts_check($named($bluesky['warnings'] ?? []) === ['Skipped unsafe archive path: ../repo.car.', 'Skipped unsafe archive path: C:/repo.car.', 'Skipped unsafe archive path: a/../repo.car.', 'Skipped unsafe archive path: repo.car.', 'Skipped unsafe archive path: x../repo.car.'],
        'A Bluesky archive names each entry it skips for its name: ' . bts_show($named($bluesky['warnings'] ?? [])));
    bts_check(str_starts_with((string)($bluesky['errors'][0] ?? ''), 'No Bluesky repository CAR file was found.'), 'A Bluesky archive with only those has no CAR file: ' . bts_show($bluesky['errors'] ?? null));
    $bluesky = $import('Bluesky, a CAR that declares more than 128 MB');
    bts_check(($bluesky['errors'][0] ?? '') === 'Bluesky archive import failed during preview: Archive file is too large to parse safely: repo.car.', 'A Bluesky CAR that declares more than 128 MB is not read: ' . bts_show($bluesky['errors'] ?? null));
    $bluesky = $import('Bluesky, a CAR that declares 128 MB');
    bts_check(!str_contains(implode(' ', (array)($bluesky['errors'] ?? [])), 'too large') && ($bluesky['errors'] ?? []) !== [], 'A Bluesky CAR that declares 128 MB is read: ' . bts_show($bluesky['errors'] ?? null));

    $twitter = $import('Twitter/X, unsafe names');
    bts_check($named($twitter['warnings'] ?? []) === ['Skipped unsafe archive path: data/../tweets.js.', 'Skipped unsafe archive path: ../data/tweets.js.', 'Skipped unsafe archive path: C:/data/tweets.js.', 'Skipped unsafe archive path: data/tweets-part1.js.', 'Skipped unsafe archive path: data/../../tweets.js.'],
        'A Twitter/X archive names each entry it skips for its name: ' . bts_show($named($twitter['warnings'] ?? [])));
    bts_check(($twitter['items'] ?? null) === ['Twitter/X post 1234567'], 'A Twitter/X archive reads the data file with a safe name: ' . bts_show($twitter['items'] ?? null));
    $twitter = $import('Twitter/X, an image that declares more than 8 MiB');
    bts_check(in_array('Skipped oversized archive media file: 1234567-b.jpg.', (array)($twitter['warnings'] ?? []), true) && ($twitter['items'] ?? null) === ['Twitter/X post 1234567'], 'A Twitter/X image that declares more than 8 MiB is skipped: ' . bts_show($twitter['warnings'] ?? null));
    $twitter = $import('Twitter/X, an image longer than it declares');
    bts_check(($twitter['errors'][0] ?? '') === 'Twitter/X archive import failed during preview: Archive data file exceeded the safe read limit: data/tweets_media/1234567-c.jpg.', 'A Twitter/X image longer than it declares is read no further than 8 MiB: ' . bts_show($twitter['errors'] ?? null));

    foreach ($entries as $index => [$entry, $max, $root, $expected]) {
        $got = (string)($results['entries'][$index] ?? 'no result');
        bts_check($got === $expected && ($results['left'][$index] ?? -1) === (str_starts_with($expected, 'staged') ? 1 : 0), 'A restore copying ' . bts_show($entry) . ($root !== '' ? ' from the folder ' . $root : '') . ' at most ' . $max . ' bytes: ' . bts_show($got));
    }
});

bts_section('One check of ZIP entries', static function (): void {
    // Every file that reads a ZIP's entries leaves their names and links to
    // zip-entries.php: none has a check of its own.
    $root = dirname(__DIR__) . '/_bonumark_stream/app';
    $readers = [];
    $copies = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() !== 'php' || $file->getFilename() === 'zip-entries.php') {
            continue;
        }
        $code = (string)file_get_contents($file->getPathname());
        $relative = substr($file->getPathname(), strlen($root) + 1);
        if (preg_match('/->(getNameIndex|extractTo|getStream|statName)\(/', $code) !== 1) {
            continue;
        }
        $readers[] = $relative;
        foreach (['\\.\\.', "'../'", '0120000', 'getExternalAttributes'] as $marker) {
            if (str_contains($code, $marker)) {
                $copies[] = $relative . ' (' . $marker . ')';
            }
        }
    }
    sort($readers);
    bts_check($readers === ['importers/BlueskyArchiveImporter.php', 'importers/BonumarkExportImporter.php', 'importers/TwitterArchiveImporter.php'], 'Besides zip-entries.php, only the three archive importers read ZIP entries: ' . bts_show($readers));
    bts_check($copies === [], 'None of them checks entry names or links itself: ' . bts_show($copies));
});

bts_finish('ZIP entries test');
