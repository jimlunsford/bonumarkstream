<?php

/**
 * Markdown documents: reading a file or a string, its front matter and its
 * first heading, and writing a document. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

/** The front matter fields of a Stream Post's link card. */
const BMS_LINK_PREVIEW_FIELDS = ['link_preview_url', 'link_preview_title', 'link_preview_description', 'link_preview_image', 'link_preview_site_name'];

/** A Markdown file to import, parsed (bms_parse_imported_markdown()). */
function bms_parse_markdown_file(string $file): array
{
    $raw = file_get_contents($file);
    if ($raw === false) {
        throw new RuntimeException('Could not read Markdown file.');
    }
    return bms_parse_imported_markdown($raw, basename($file));
}

/** Windows-1252 text as UTF-8. Every byte has a character, so nothing is lost. */
function bms_windows_1252_to_utf8(string $bytes): string
{
    static $map = null;
    if ($map === null) {
        // Windows-1252 differs from Latin-1 (ISO-8859-1) only in 0x80-0x9F,
        // where it has typographic characters. Its five undefined bytes keep
        // their Latin-1 meaning, as browsers read them.
        $special = [0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D,
            0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178];
        $map = [];
        for ($byte = 0x80; $byte <= 0xFF; $byte++) {
            $code = $special[$byte] ?? $byte;
            $map[chr($byte)] = $code < 0x800
                ? chr(0xC0 | ($code >> 6)) . chr(0x80 | ($code & 0x3F))
                : chr(0xE0 | ($code >> 12)) . chr(0x80 | (($code >> 6) & 0x3F)) . chr(0x80 | ($code & 0x3F));
        }
    }
    return strtr($bytes, $map);
}

/**
 * Markdown bytes as UTF-8 text. A UTF-8 byte order mark is removed. Text
 * that is not UTF-8 is read as Windows-1252, which includes Latin-1, and
 * converted; 'converted' then names that encoding, so the owner can be told.
 * Text Bonumark cannot read, such as UTF-16, is refused: 'problem' says why.
 *
 * @return array{text:string,converted:string,problem:string}
 */
function bms_markdown_text(string $bytes): array
{
    foreach (["\x00\x00\xFE\xFF" => 'UTF-32', "\xFF\xFE\x00\x00" => 'UTF-32', "\xFE\xFF" => 'UTF-16', "\xFF\xFE" => 'UTF-16'] as $mark => $encoding) {
        if (str_starts_with($bytes, $mark)) {
            return ['text' => $bytes, 'converted' => '', 'problem' => 'It is saved as ' . $encoding . '. Save it as UTF-8 and import it again.'];
        }
    }
    $marked = str_starts_with($bytes, "\xEF\xBB\xBF");
    $text = $marked ? substr($bytes, 3) : $bytes;
    if (str_contains($text, "\x00")) {
        return ['text' => $text, 'converted' => '', 'problem' => 'It contains NUL bytes, so it is not plain text. Save it as UTF-8 text and import it again.'];
    }
    if (preg_match('//u', $text) === 1) {
        return ['text' => $text, 'converted' => '', 'problem' => ''];
    }
    if ($marked) {
        return ['text' => $text, 'converted' => '', 'problem' => 'It starts with a UTF-8 byte order mark but is not valid UTF-8. Save it as UTF-8 and import it again.'];
    }
    return ['text' => bms_windows_1252_to_utf8($text), 'converted' => 'Windows-1252', 'problem' => ''];
}

/** What an import tells the owner about a Markdown file it converted from $encoding. */
function bms_markdown_converted_notice(string $name, string $encoding): string
{
    return $name . ' is not UTF-8. It was read as ' . $encoding . ' (Latin-1) and converted to UTF-8; check its accented letters and punctuation.';
}

/**
 * Parse a Markdown document with its front matter. A UTF-8 byte order mark
 * and text in another encoding are handled by bms_markdown_text(); the
 * result's 'encoding_converted' and 'encoding_problem' report what it did.
 */
function bms_parse_markdown_string(string $raw): array
{
    $decoded = bms_markdown_text($raw);
    $raw = $decoded['text'];
    $frontMatter = [];
    $body = $raw;

    // UTF-8 text is read by characters, as bms_parse_front_matter() reads
    // its lines, so the two end a line at the same characters. Read by
    // bytes, the last byte of a letter such as Å or ą counts as a line end,
    // and a value holding "Å---" would end the front matter there.
    $utf8 = preg_match('//u', $raw) === 1;
    if (preg_match($utf8 ? '/\A---\R(.*?)\R---\R?(.*)\z/su' : '/\A---\R(.*?)\R---\R?(.*)\z/s', $raw, $matches)) {
        $frontMatterRaw = trim($matches[1]);
        $body = $matches[2];
        $frontMatter = bms_parse_front_matter($frontMatterRaw);
    }
    return bms_markdown_document($decoded, $frontMatter, $body);
}

/**
 * What bms_parse_markdown_string() returns for a document with this front
 * matter and body; $decoded is its text, from bms_markdown_text(). Without a
 * title or a first heading, the title is $untitled.
 */
function bms_markdown_document(array $decoded, array $frontMatter, string $body, string $untitled = 'Untitled'): array
{
    $raw = $decoded['text'];
    $title = $frontMatter['title'] ?? bms_first_heading($body) ?? $untitled;
    $slug = $frontMatter['slug'] ?? bms_slugify($title);
    $description = $frontMatter['description'] ?? '';
    $date = $frontMatter['date'] ?? date('Y-m-d');
    $category = $frontMatter['category'] ?? 'Stream';
    $status = $frontMatter['status'] ?? 'draft';
    $contentType = bms_normalize_content_type((string)($frontMatter['content_type'] ?? $frontMatter['post_type'] ?? 'stream'));
    $tags = bms_normalize_terms($frontMatter['tags'] ?? []);
    $featuredMedia = trim((string)($frontMatter['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], $featuredMedia);
    if ($featuredMedia === '' && $mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }
    $streamCreatedAt = trim((string)($frontMatter['stream_created_at'] ?? $frontMatter['created_at'] ?? ''));
    $seoTitle = trim((string)($frontMatter['seo_title'] ?? ''));
    $robots = trim((string)($frontMatter['robots'] ?? ''));
    $linkPreviewUrl = trim((string)($frontMatter['link_preview_url'] ?? ''));
    $linkPreviewTitle = trim((string)($frontMatter['link_preview_title'] ?? ''));
    $linkPreviewDescription = trim((string)($frontMatter['link_preview_description'] ?? ''));
    $linkPreviewImage = trim((string)($frontMatter['link_preview_image'] ?? ''));
    $linkPreviewSiteName = trim((string)($frontMatter['link_preview_site_name'] ?? ''));
    $locationPlaceId = trim((string)($frontMatter['location_place_id'] ?? ''));
    $locationName = trim((string)($frontMatter['location_name'] ?? ''));
    $locationCategory = trim((string)($frontMatter['location_category'] ?? ''));
    $locationArea = trim((string)($frontMatter['location_area'] ?? ''));
    $locationLocality = trim((string)($frontMatter['location_locality'] ?? ''));
    $locationRegion = trim((string)($frontMatter['location_region'] ?? ''));
    $locationCountry = trim((string)($frontMatter['location_country'] ?? ''));
    $locationDisplayMode = trim((string)($frontMatter['location_display_mode'] ?? ''));

    $category = trim((string)(is_array($category) ? reset($category) : $category));
    if ($category === '') {
        $category = 'Stream';
    }

    return [
        'front_matter' => $frontMatter,
        'body' => $body,
        'title' => trim((string)$title),
        'slug' => bms_slugify((string)$slug),
        'description' => trim((string)$description),
        'date' => trim((string)$date),
        'category' => $category,
        'category_slug' => bms_slugify($category),
        'tags' => $tags,
        'tag_slugs' => array_map('bms_slugify', $tags),
        'status' => trim((string)$status),
        'content_type' => $contentType,
        'post_type' => $contentType,
        'featured_media' => $featuredMedia,
        'media_gallery' => $mediaGallery,
        'stream_created_at' => $streamCreatedAt,
        'seo_title' => $seoTitle,
        'robots' => $robots,
        'link_preview_url' => $linkPreviewUrl,
        'link_preview_title' => $linkPreviewTitle,
        'link_preview_description' => $linkPreviewDescription,
        'link_preview_image' => $linkPreviewImage,
        'link_preview_site_name' => $linkPreviewSiteName,
        'location_place_id' => $locationPlaceId,
        'location_name' => $locationName,
        'location_category' => $locationCategory,
        'location_area' => $locationArea,
        'location_locality' => $locationLocality,
        'location_region' => $locationRegion,
        'location_country' => $locationCountry,
        'location_display_mode' => $locationDisplayMode,
        'raw' => $raw,
        'encoding_converted' => $decoded['converted'],
        'encoding_problem' => $decoded['problem'],
    ];
}

/**
 * Parse a Markdown file to import, whoever wrote it, named $name. It reads
 * all bms_parse_markdown_string() reads, which reads the posts stored here,
 * and what other programs write besides: a list on one line, "[a, b]"; a
 * value on the lines below its key, after ">" or "|", as one line; quotation
 * marks as part of a value, but for a pair around all of it; a "+++" block's
 * simple lines, as Hugo writes them; and a date the file's name starts with,
 * as Jekyll writes it, where the file names no other.
 *
 * A file without a title or a heading has its name as its title. Its text is
 * what follows its settings block, also when nothing does. 'partly' is true
 * where a "+++" block holds a line that isn't read.
 */
function bms_parse_imported_markdown(string $raw, string $name = ''): array
{
    $decoded = bms_markdown_text($raw);
    $text = $decoded['text'];
    $frontMatter = [];
    $body = $text;
    $partly = false;
    // By characters, as in bms_parse_markdown_string().
    $mode = preg_match('//u', $text) === 1 ? 'u' : '';
    foreach (['---' => '---', '+++' => '\\+\\+\\+'] as $fence => $pattern) {
        if (preg_match('/\\A' . $pattern . '[ \\t]*(\\R)/' . $mode, $text, $open) !== 1) {
            continue;
        }
        // The line end that ends the first line can be the one before the last.
        $from = strlen($open[0]) - strlen($open[1]);
        if (preg_match('/\\R' . $pattern . '[ \\t]*(?:\\R|\\z)/' . $mode, $text, $close, PREG_OFFSET_CAPTURE, $from) === 1) {
            $block = substr($text, $from, $close[0][1] - $from);
            $body = substr($text, $close[0][1] + strlen($close[0][0]));
            $frontMatter = $fence === '---' ? bms_parse_imported_front_matter($block) : bms_parse_toml_front_matter($block, $partly);
        } elseif ($fence === '+++') {
            $partly = true;
        }
    }
    $named = bms_markdown_file_name_parts($name);
    if ($named['date'] !== '' && !array_filter(['date', 'stream_created_at', 'created_at', 'published_at'], static fn(string $key): bool => trim(is_scalar($frontMatter[$key] ?? '') ? (string)($frontMatter[$key] ?? '') : '') !== '')) {
        $frontMatter['date'] = $named['date'];
    }
    foreach (['title', 'slug'] as $key) {
        // A key without a value names none.
        if (is_array($frontMatter[$key] ?? null) || trim((string)($frontMatter[$key] ?? '')) === '') {
            unset($frontMatter[$key]);
        }
    }
    return ['partly' => $partly] + bms_markdown_document($decoded, $frontMatter, $body, $named['title'] !== '' ? $named['title'] : 'Untitled');
}

/**
 * What a Markdown file's name says: the title it gives, with spaces for "-"
 * and "_", and the date it starts with, as in 2024-03-10-a-walk.md, or ''.
 *
 * @return array{title:string,date:string}
 */
function bms_markdown_file_name_parts(string $name): array
{
    $base = preg_replace('/\.(?:md|markdown|txt)$/i', '', basename($name)) ?? '';
    $date = '';
    if (preg_match('/^(\d{4})-(\d{1,2})-(\d{1,2})[-_ ]+(?=\S)(.+)$/s', $base, $match) === 1 && checkdate((int)$match[2], (int)$match[3], (int)$match[1])) {
        $date = sprintf('%04d-%02d-%02d', (int)$match[1], (int)$match[2], (int)$match[3]);
        $base = $match[4];
    }
    return ['title' => trim(str_replace(['-', '_'], ' ', $base)), 'date' => $date];
}

/** The keys of a settings block whose value can be a list on one line. */
const BMS_FRONT_MATTER_LIST_KEYS = ['tags', 'category', 'categories', 'keywords', 'media_gallery'];

/** The "---" block of a Markdown file to import, as bms_parse_imported_markdown() reads it. */
function bms_parse_imported_front_matter(string $raw): array
{
    $data = [];
    $lines = preg_split('/\R/u', $raw) ?: [];
    $currentKey = null;
    for ($index = 0, $count = count($lines); $index < $count; $index++) {
        $line = $lines[$index];
        if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $match) === 1) {
            $currentKey = $match[1];
            $value = trim($match[2]);
            if (preg_match('/^[>|][-+0-9]*(?:\s+#.*)?$/', $value) === 1) {
                // The lines below that stand further in are the value.
                $words = [];
                while ($index + 1 < $count && (trim($lines[$index + 1]) === '' || preg_match('/^[ \t]/', $lines[$index + 1]) === 1)) {
                    $words[] = trim($lines[++$index]);
                }
                $data[$currentKey] = trim(implode(' ', array_filter($words, static fn(string $word): bool => $word !== '')));
                continue;
            }
            if (str_starts_with($value, '[') && in_array(strtolower($currentKey), BMS_FRONT_MATTER_LIST_KEYS, true)) {
                for ($next = $index; !str_contains($value, ']') && $next + 1 < $count && preg_match('/^(?:[ \t]|\]|$)/', $lines[$next + 1]) === 1;) {
                    $value .= ' ' . trim($lines[++$next]);
                }
                $list = bms_parse_list_on_one_line($value);
                if ($list !== null) {
                    $data[$currentKey] = $list;
                    $index = max($index, $next);
                    continue;
                }
                $value = trim($match[2]);
            }
            $data[$currentKey] = bms_parse_imported_front_matter_value($value);
            continue;
        }
        if ($currentKey !== null && preg_match('/^\s*-\s*(.+)$/', $line, $match) === 1) {
            if (!is_array($data[$currentKey])) {
                $data[$currentKey] = $data[$currentKey] === '' ? [] : [$data[$currentKey]];
            }
            $data[$currentKey][] = bms_parse_imported_front_matter_value($match[1]);
        }
    }
    return $data;
}

/** One value of a settings block to import: without the quotation marks around all of it, and with any others. */
function bms_parse_imported_front_matter_value(string $value): string
{
    $value = trim($value);
    $length = strlen($value);
    if ($length < 2 || $value[0] !== $value[$length - 1] || !in_array($value[0], ['"', "'"], true)) {
        return $value;
    }
    return $value[0] === "'" ? str_replace("''", "'", substr($value, 1, -1)) : bms_parse_front_matter_value($value);
}

/**
 * The values of a list on one line, such as [travel, "photos, old"], or null
 * when $value is no such list.
 *
 * @return list<string>|null
 */
function bms_parse_list_on_one_line(string $value): ?array
{
    if (preg_match('/^\[(.*)\](?:\s*#.*)?$/s', trim($value), $match) !== 1) {
        return null;
    }
    $list = [];
    $rest = trim($match[1]);
    while ($rest !== '') {
        if (preg_match('/^(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\'|[^,\[\]]*)\s*(?:,\s*|$)/s', $rest, $item) !== 1 || $item[0] === '') {
            return null;
        }
        $entry = bms_parse_imported_front_matter_value(rtrim(rtrim($item[0]), ','));
        if ($entry !== '') {
            $list[] = $entry;
        }
        $rest = substr($rest, strlen($item[0]));
    }
    return $list;
}

/**
 * The simple lines of a "+++" block, as Hugo writes them: a key, "=" and a
 * text, a date, a number, true or false, or a list of them. The tables below
 * them, such as [params], are left out, but for the tags of [taxonomies].
 * $partly is set where another line can't be read.
 */
function bms_parse_toml_front_matter(string $raw, bool &$partly): array
{
    $data = [];
    $lines = preg_split('/\R/u', $raw) ?: [];
    $table = '';
    for ($index = 0, $count = count($lines); $index < $count; $index++) {
        $line = trim($lines[$index]);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        if (preg_match('/^\[+\s*([^\[\]]+?)\s*\]+\s*(?:#.*)?$/', $line, $match) === 1) {
            $table = strtolower(trim($match[1], '"\''));
            continue;
        }
        if ($table !== '' && $table !== 'taxonomies') {
            continue;
        }
        if (preg_match('/^["\']?([A-Za-z0-9_-]+)["\']?\s*=\s*(.+)$/', $line, $match) !== 1) {
            $partly = true;
            continue;
        }
        [, $key, $value] = $match;
        if ($value[0] === '[') {
            while (!str_contains($value, ']') && $index + 1 < $count) {
                $value .= ' ' . trim($lines[++$index]);
            }
            $list = bms_parse_list_on_one_line($value);
            $partly = $partly || $list === null;
            $data[$key] = $list ?? '';
        } elseif (preg_match('/^(?:"{3}|\'{3})/', $value) === 1) {
            $partly = true;
        } elseif (preg_match('/^("(?:[^"\\\\]|\\\\.)*"|\'[^\']*\')\s*(?:#.*)?$/', $value, $quoted) === 1) {
            $data[$key] = $quoted[1][0] === "'" ? substr($quoted[1], 1, -1) : bms_parse_front_matter_value($quoted[1]);
        } elseif (preg_match('/^(true|false|[-+0-9][-+0-9A-Za-z:.]*(?: [0-9][-+0-9A-Za-z:.]*)?)\s*(?:#.*)?$/', $value, $plain) === 1) {
            $data[$key] = $plain[1];
        } else {
            $partly = true;
        }
    }
    return $data;
}

/**
 * Read one front matter value. A value written by bms_front_matter_quote()
 * is a double-quoted string with backslash and quote escaped; it is decoded
 * exactly, so build and parse round-trip without changing the text. Any
 * other value keeps the earlier lenient handling of surrounding quotes.
 */
function bms_parse_front_matter_value(string $value): string
{
    $value = trim($value);
    $length = strlen($value);
    if ($length >= 2 && $value[0] === '"' && $value[$length - 1] === '"') {
        // The backslashes before the closing quote, counted up from it: PHP's
        // JIT miscompiled loops that count down (docs/COMPATIBILITY.md).
        $escapes = 0;
        while ($escapes < $length - 2 && $value[$length - 2 - $escapes] === '\\') {
            $escapes++;
        }
        if ($escapes % 2 === 0) {
            $inner = substr($value, 1, -1);
            $decoded = preg_replace_callback('/\\\\(["\\\\])/', static fn(array $match): string => $match[1], $inner);
            return is_string($decoded) ? $decoded : $inner;
        }
    }
    return trim($value, '"\'');
}

function bms_parse_front_matter(string $raw): array
{
    $data = [];
    $lines = preg_split('/\R/u', $raw) ?: [];
    $currentKey = null;

    foreach ($lines as $line) {
        if (preg_match('/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $m)) {
            $currentKey = $m[1];
            $data[$currentKey] = bms_parse_front_matter_value($m[2]);
            continue;
        }

        if ($currentKey && preg_match('/^\s*-\s*(.+)$/', $line, $m)) {
            if (!is_array($data[$currentKey])) {
                $data[$currentKey] = $data[$currentKey] === '' ? [] : [$data[$currentKey]];
            }
            $data[$currentKey][] = bms_parse_front_matter_value($m[1]);
        }
    }

    return $data;
}

/**
 * The terms of $value, each once: a list of them, whose names stay as they
 * are, or a text with commas between them, where a pair of quotation marks
 * around a name isn't part of it.
 */
function bms_normalize_terms(mixed $value): array
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            return [];
        }
        $terms = array_map('bms_parse_imported_front_matter_value', preg_split('/\s*,\s*/', $value) ?: []);
    } elseif (is_array($value)) {
        $terms = $value;
    } else {
        $terms = [];
    }

    $clean = [];
    foreach ($terms as $term) {
        if (is_array($term)) {
            continue;
        }
        $term = trim((string)$term);
        if ($term === '') {
            continue;
        }
        $key = strtolower($term);
        if (!isset($clean[$key])) {
            $clean[$key] = $term;
        }
    }

    return array_values($clean);
}

function bms_normalize_media_gallery(mixed $value, string $featuredMedia = ''): array
{
    if (is_string($value)) {
        $value = trim($value);
        if ($value === '') {
            $items = [];
        } elseif (str_starts_with($value, '[')) {
            $decoded = json_decode($value, true);
            $items = is_array($decoded) ? $decoded : [$value];
        } else {
            $items = [$value];
        }
    } elseif (is_array($value)) {
        $items = $value;
    } else {
        $items = [];
    }

    $featuredMedia = trim(str_replace('\\', '/', $featuredMedia));
    if ($featuredMedia !== '') {
        array_unshift($items, $featuredMedia);
    }

    $clean = [];
    foreach ($items as $item) {
        if (is_array($item) || is_object($item)) {
            continue;
        }
        $item = trim(str_replace('\\', '/', (string)$item));
        $item = trim($item, "\r\n\t ");
        if ($item === '' || str_contains($item, "\0") || preg_match('/[\r\n]/', $item) === 1) {
            continue;
        }
        $key = strtolower($item);
        if (!isset($clean[$key])) {
            $clean[$key] = $item;
        }
        if (count($clean) >= 4) {
            break;
        }
    }

    return array_values($clean);
}

/**
 * One front matter value: double-quoted, with backslash and quote escaped,
 * on one line. Each character that ends a line where bms_parse_markdown_string()
 * and bms_parse_front_matter() read one, every character \R matches in
 * UTF-8 mode, becomes a space, so a value can never start a line of its own
 * and be read as another key. A CR LF pair becomes one space.
 */
function bms_front_matter_quote(string $value): string
{
    $value = trim(str_replace(["\r\n", "\r", "\n", "\x0B", "\x0C", "\u{0085}", "\u{2028}", "\u{2029}"], ' ', $value));
    $value = str_replace(['\\', '"'], ['\\\\', '\\"'], $value);
    return '"' . $value . '"';
}

/**
 * The front matter keys bms_build_markdown_document() writes from the values
 * it is given; it also writes status and content_type, which every save sets.
 */
function bms_document_front_matter_keys(): array
{
    return ['title', 'slug', 'date', 'description', 'category', 'tags', 'featured_media', 'media_gallery', 'stream_created_at', 'scheduled_at', 'seo_title', 'robots', 'link_preview_url', 'link_preview_title', 'link_preview_description', 'link_preview_image', 'link_preview_site_name', 'location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode', 'remote_api'];
}

/**
 * Whether $page, a Stream Post or a Page, was created through the Remote
 * API: its front matter holds remote_api: "1". The API writes it on every
 * post it creates, and every save, export and import keeps it, so it stays
 * for as long as the post exists. A post the API created before the key
 * existed does not hold it. Such a post's images and links find Media
 * Library files only by their stored names (bms_content_with_media_names()).
 */
function bms_content_is_remote_api_post(array $page): bool
{
    $frontMatter = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $value = $frontMatter['remote_api'] ?? ($page['remote_api'] ?? '');
    return is_scalar($value) && trim((string)$value) === '1';
}

/**
 * The document of $fields with the text $body. A post or Page saved without
 * a text, media, place or link card gets a line to start from, but for one
 * an import writes ($startLine false): that is a line its source never held.
 */
function bms_build_markdown_document(array $fields, string $body, bool $startLine = true): string
{
    $title = trim((string)($fields['title'] ?? 'Untitled'));
    if ($title === '') {
        $title = 'Untitled';
    }

    $slug = bms_slugify((string)($fields['slug'] ?? $title));
    $status = trim((string)($fields['status'] ?? 'draft'));
    if (!in_array($status, ['draft', 'published', 'scheduled'], true)) {
        $status = 'draft';
    }

    $date = trim((string)($fields['date'] ?? date('Y-m-d')));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }

    $description = trim((string)($fields['description'] ?? ''));
    $contentType = bms_normalize_content_type((string)($fields['content_type'] ?? $fields['post_type'] ?? 'stream'));
    $category = $contentType === 'page' ? 'Page' : 'Stream';

    $tags = bms_normalize_terms($fields['tags'] ?? []);
    $featuredMedia = trim((string)($fields['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($fields['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
        $fields['featured_media'] = $featuredMedia;
    }

    $lines = [
        '---',
        'title: ' . bms_front_matter_quote($title),
        'slug: ' . bms_front_matter_quote($slug),
        'status: ' . bms_front_matter_quote($status),
        'content_type: ' . bms_front_matter_quote($contentType),
        'date: ' . $date,
        'description: ' . bms_front_matter_quote($description),
        'category: ' . bms_front_matter_quote($category),
    ];

    if ($tags) {
        $lines[] = 'tags:';
        foreach ($tags as $tag) {
            $lines[] = '  - ' . bms_front_matter_quote($tag);
        }
    } else {
        $lines[] = 'tags: ""';
    }

    foreach (['featured_media', 'stream_created_at', 'scheduled_at', 'seo_title', 'robots', 'link_preview_url', 'link_preview_title', 'link_preview_description', 'link_preview_image', 'link_preview_site_name', 'location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode'] as $streamKey) {
        $streamValue = trim((string)($fields[$streamKey] ?? ''));
        if ($streamValue !== '') {
            $lines[] = $streamKey . ': ' . bms_front_matter_quote($streamValue);
        }
    }

    if (count($mediaGallery) > 1) {
        $lines[] = 'media_gallery:';
        foreach ($mediaGallery as $galleryItem) {
            $lines[] = '  - ' . bms_front_matter_quote((string)$galleryItem);
        }
    }

    // A post the Remote API created (bms_content_is_remote_api_post()).
    if (trim((string)($fields['remote_api'] ?? '')) === '1') {
        $lines[] = 'remote_api: "1"';
    }

    $lines[] = '---';

    $body = str_replace(["\r\n", "\r"], "\n", trim($body));
    if ($body === '' && $startLine) {
        // Media, a place or a link card is a Stream Post without any text.
        $hasStreamMedia = $contentType === 'stream' && trim((string)($fields['featured_media'] ?? '')) !== '';
        $hasStreamLocation = $contentType === 'stream' && ((int)($fields['location_place_id'] ?? 0) > 0 || trim((string)($fields['location_name'] ?? '') . (string)($fields['location_locality'] ?? '')) !== '');
        $hasStreamCard = $contentType === 'stream' && trim((string)($fields['link_preview_url'] ?? '')) !== '';
        if (!$hasStreamMedia && !$hasStreamLocation && !$hasStreamCard) {
            $body = '# ' . $title . "\n\nStart writing here.";
        }
    }

    return implode("\n", $lines) . "\n\n" . $body . ($body !== '' ? "\n" : '');
}

/**
 * Whether $page, a parsed document or a stored item, holds nothing to show:
 * no text, media, place or link card. The line an emptied draft is given to
 * start from (bms_build_markdown_document()) is no text.
 */
function bms_document_holds_nothing(array $page): bool
{
    $value = static fn(string $key): string => trim((string)($page[$key] ?? ''));
    return (trim((string)($page['body'] ?? '')) === '' || preg_match('/\A\s*(?:#[^\r\n]*\R\s*)?Start writing here\.\s*\z/', (string)$page['body']) === 1)
        && bms_normalize_media_gallery($page['media_gallery'] ?? [], $value('featured_media')) === []
        && (int)$value('location_place_id') < 1 && $value('location_name') . $value('location_locality') === ''
        && $value('link_preview_url') === '';
}

function bms_first_heading(string $body): ?string
{
    if (preg_match('/^#\s+(.+)$/m', $body, $m)) {
        return trim($m[1]);
    }
    return null;
}
