<?php
/**
 * v0.8.7's editor conversion, as a frozen PHP port (Work 59E, M17).
 *
 * When a post was saved from v0.8.7's full Admin editor, its Markdown went
 * through these steps, and the saved text is what came out of them:
 *
 * 1. PHP rendered the stored Markdown to HTML (bms_markdown_to_html(), first
 *    heading kept) and wrote it into the visual editor of the page;
 * 2. the browser parsed that HTML, and the editor's script turned the visual
 *    editor back into Markdown (htmlToMarkdown()) as it started, whatever
 *    the mode. A save from Markdown or Preview mode sent that Markdown;
 * 3. in Visual mode the script also turned that Markdown into HTML again
 *    (markdownToHtml()) and, when the form was sent, turned the visual
 *    editor back into Markdown. Switching modes, or restoring an autosave,
 *    could run this step again before the save.
 *
 * This file repeats those steps in PHP, as v0.8.7 (2e25085) wrote them, so
 * Editor Recovery can tell whether a block of a post is exactly what v0.8.7
 * made of a block of an earlier revision. It must never be "fixed": its job
 * is to give the bytes v0.8.7 gave, faults included. The renderer and media
 * functions below are v0.8.7's own, renamed; the JavaScript is translated
 * line by line. scripts/editor-recovery-differential-test.php runs v0.8.7's
 * own PHP and JavaScript in Chrome on a corpus and on generated documents
 * and compares the results with this port byte for byte.
 *
 * The browser's HTML parser is reproduced for the HTML these steps write:
 * the tags v0.8.7's renderer and editor produce, with misnested and unclosed
 * emphasis handled as the HTML standard says (the adoption agency algorithm
 * and the reconstruction of active formatting elements). Anything else, such
 * as an unexpected tag or character reference, makes the port answer null
 * instead of guessing; Editor Recovery then lists the block as unsure.
 *
 * Image addresses depend on the site: v0.8.7 looked an image up in the media
 * library and on disk. The port does the same against the site as it is now.
 *
 * Earlier builds. Every build from v0.5.0 to v0.8.7 saved a post through the
 * same editor script and the same steps; only the renderer of step 1
 * changed, in v0.8.6. The renderer of v0.5.0 to v0.8.5 (the same
 * markdown.php in all of them, 52607fd for v0.8.5) is kept below too: three
 * of its functions differ from v0.8.7's, and they are copied as they were,
 * renamed bms_v085_*. The differential test runs v0.5.0, v0.5.42 and v0.8.5
 * themselves, which between them hold every editor script of those builds,
 * against the port as it runs that renderer.
 */

require_once __DIR__ . '/database.php';

/**
 * The renderers the port runs, by the last build that shipped each:
 * 'v0.8.7' for v0.8.6 and v0.8.7, 'v0.8.5' for v0.5.0 to v0.8.5.
 */
const BMS_V087_RENDERERS = ['v0.8.7', 'v0.8.5'];

/** JavaScript's whitespace (String.prototype.trim() and \s), as the body of a PCRE class for the u modifier. */
const BMS_V087_JS_SPACE = '\x{09}-\x{0D}\x{20}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}\x{FEFF}';

/** The longest Markdown the port reads, in bytes: a body save takes at most 2 MB. */
const BMS_V087_MAX_BYTES = 2097152;

/** Input the port does not reproduce exactly; the caller treats it as unknown. */
final class BmsV087Unsupported extends RuntimeException
{
}

/**
 * What v0.8.7's editor saved for $markdown, and which blocks each part of
 * it came from, or null when the port cannot say exactly.
 *
 * 'texts' holds the saved Markdown (before the save trimmed it and framed it
 * with line breaks): index 0 for a save from Markdown or Preview mode, 1 for
 * a save from Visual mode, and 2 and on when the visual editor was filled
 * again before the save. Rounds stop when one changes nothing more.
 * 'blocks' holds, for each block v0.8.7's renderer read, its first and last
 * line in $markdown (lines split at \n, \r\n or \r, from 0). 'groups' splits
 * the blocks into runs whose output can be told apart: each group has from
 * and to (block indexes) and texts (its part of each saved text, the parts
 * joined by a blank line giving the whole). A group's text can be empty: an
 * image v0.8.7 dropped.
 *
 * $renderers names the renderers that filled the visual editor, from
 * BMS_V087_RENDERERS: by default v0.8.7's alone. With more than one, 'texts'
 * holds the texts of each in turn, its rounds as above; a renderer whose
 * first text and parts are those of one before it adds nothing, since the
 * steps after it are the same. 'renderers' gives the renderer of each text,
 * and the groups split every text. The answer is null when the port cannot
 * say exactly for any of them.
 *
 * @param list<string> $renderers
 * @return ?array{texts: list<string>, renderers: list<string>, blocks: list<array{0: int, 1: int}>, groups: list<array{from: int, to: int, texts: list<string>}>}
 */
function bms_v087_editor_outputs(string $markdown, int $visualRounds = 3, array $renderers = ['v0.8.7']): ?array
{
    if ($renderers === [] || array_diff($renderers, BMS_V087_RENDERERS) !== []) {
        throw new InvalidArgumentException('Unknown renderer.');
    }
    if (strlen($markdown) > BMS_V087_MAX_BYTES || str_contains($markdown, "\0") || !mb_check_encoding($markdown, 'UTF-8')) {
        return null;
    }
    $variants = [];
    $from = [];
    $blocks = null;
    $rendered = [];
    $stages = [];
    try {
        foreach (array_values(array_unique($renderers)) as $renderer) {
            $render = bms_v087_render($markdown, $renderer);
            if ($blocks === null) {
                $blocks = $render['blocks'];
            } elseif ($render['blocks'] !== $blocks) {
                throw new BmsV087Unsupported('The renderers read different blocks.');
            }
            if (isset($rendered[$render['html']])) {
                // The same HTML as a renderer before: the same texts.
                continue;
            }
            $rendered[$render['html']] = true;
            $units = [];
            foreach ($render['units'] as $index) {
                $units[] = [$index, $index];
            }
            $tree = BmsV087Parser::parse($render['html'], $render['starts']);
            $stage = bms_v087_stage($tree, $units, count($blocks));
            unset($tree);
            if (in_array($stage, $stages, true)) {
                continue;
            }
            $stages[] = $stage;
            $own = [$stage];
            for ($round = 1; $round <= $visualRounds; $round++) {
                $previous = $own[count($own) - 1];
                $next = bms_v087_visual_round($previous);
                if ($next['text'] === $previous['text']) {
                    break;
                }
                $own[] = $next;
            }
            foreach ($own as $variant) {
                $variants[] = $variant;
                $from[] = $renderer;
            }
        }
    } catch (BmsV087Unsupported $e) {
        return null;
    }

    // One split into groups for every variant: the coarsest of theirs.
    $reach = [];
    foreach ($variants as $variant) {
        foreach ($variant['parts'] as $part) {
            $reach[$part['from']] = max($reach[$part['from']] ?? $part['from'], $part['to']);
        }
    }
    $groups = [];
    $count = count($blocks);
    $start = 0;
    while ($start < $count) {
        $end = $reach[$start] ?? $start;
        for ($i = $start; $i <= $end; $i++) {
            $end = max($end, $reach[$i] ?? $i);
        }
        $groups[] = ['from' => $start, 'to' => $end, 'texts' => []];
        $start = $end + 1;
    }
    $texts = [];
    foreach ($variants as $k => $variant) {
        $texts[] = $variant['text'];
        $g = 0;
        $pieces = [];
        foreach ($variant['parts'] as $part) {
            while ($groups[$g]['to'] < $part['from']) {
                $groups[$g]['texts'][$k] = implode("\n\n", $pieces);
                $pieces = [];
                $g++;
            }
            if ($part['text'] !== '') {
                $pieces[] = $part['text'];
            }
        }
        for (; $g < count($groups); $g++) {
            $groups[$g]['texts'][$k] = implode("\n\n", $pieces);
            $pieces = [];
        }
    }
    return ['texts' => $texts, 'renderers' => $from, 'blocks' => $blocks, 'groups' => $groups];
}

/**
 * The renderer that bms_v087_render() is running: one of
 * BMS_V087_RENDERERS. $renderer, when given, becomes it.
 */
function bms_v087_renderer(?string $renderer = null): string
{
    static $current = 'v0.8.7';
    if ($renderer !== null) {
        $current = $renderer;
    }
    return $current;
}

/**
 * $renderer's renderer on $markdown, with where each block came from: the
 * HTML the editor was filled with; blocks, the first and last line in
 * $markdown of each block; and for each block the renderer wrote (a unit),
 * the offset in the HTML where its HTML starts and the block it belongs to.
 * Units whose lines overlap, such as an imported figure on a line with a
 * quote mark, count as one block. The renderers differ only in inline text,
 * so they read the same blocks.
 *
 * @return array{html: string, blocks: list<array{0: int, 1: int}>, units: list<int>, starts: list<int>}
 */
function bms_v087_render(string $markdown, string $renderer = 'v0.8.7'): array
{
    if (!in_array($renderer, BMS_V087_RENDERERS, true)) {
        throw new InvalidArgumentException('Unknown renderer.');
    }
    // bms_markdown_to_html($markdown, false), as the editor called it.
    $text = str_replace(["\r\n", "\r"], "\n", $markdown);
    $text = bms_v087_markdown_normalize_public_spacing($text);
    [$text, $lineMap] = bms_v087_markdown_normalize_imported_html_images_mapped($text);
    $found = [];
    $before = bms_v087_renderer($renderer);
    try {
        $html = bms_v087_markdown_block_html(explode("\n", $text), $found);
    } finally {
        bms_v087_renderer($before);
    }
    $blocks = [];
    $units = [];
    $starts = [];
    $offset = 0;
    foreach ($found as [$first, $last, $length]) {
        $range = [$lineMap[$first][0], $lineMap[$last][1]];
        $previous = count($blocks) - 1;
        if ($previous >= 0 && $range[0] <= $blocks[$previous][1]) {
            // The line map put this block on a line of the one before: one block.
            if ($range[0] < $blocks[$previous][0]) {
                throw new BmsV087Unsupported('Blocks out of order.');
            }
            $blocks[$previous][1] = max($blocks[$previous][1], $range[1]);
        } else {
            $blocks[] = $range;
        }
        $units[] = count($blocks) - 1;
        $starts[] = $offset;
        $offset += $length + 1;
    }
    return ['html' => $html, 'blocks' => $blocks, 'units' => $units, 'starts' => $starts];
}

/*
 * v0.8.7's renderer: _bonumark_stream/app/markdown.php at 2e25085, renamed.
 * Only the line map, the block records and the placeholder nonce are added;
 * a nonce never reaches the output, so a fixed one gives the same bytes.
 */

function bms_v087_markdown_normalize_public_spacing(string $text): string
{
    return str_replace(["\xC2\xA0", '&nbsp;', '&#160;', '&#xA0;', '&#xa0;'], ' ', $text);
}

function bms_v087_markdown_to_html(string $markdown, bool $stripFirstH1 = true): string
{
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    $markdown = bms_v087_markdown_normalize_public_spacing($markdown);
    $markdown = bms_v087_markdown_normalize_imported_html_images($markdown);

    if ($stripFirstH1) {
        $markdown = preg_replace('/\A\s*#\s+.+\n?/', '', $markdown, 1) ?? $markdown;
    }

    $blocks = null;
    return bms_v087_markdown_block_html(explode("\n", $markdown), $blocks);
}

/**
 * The block loop of v0.8.7's bms_markdown_to_html(). When $blocks is an
 * array it receives each block's first line, last line and HTML length.
 */
function bms_v087_markdown_block_html(array $lines, ?array &$blocks): string
{
    $record = is_array($blocks);
    $html = [];
    $i = 0;
    $count = count($lines);

    while ($i < $count) {
        $line = rtrim($lines[$i]);

        if (trim($line) === '') {
            $i++;
            continue;
        }

        $first = $i;
        $last = $i;

        if (preg_match('/^```([A-Za-z0-9_-]+)?\s*$/', trim($line), $m)) {
            $language = $m[1] ?? '';
            $code = [];
            $i++;
            while ($i < $count && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $code[] = $lines[$i];
                $i++;
            }
            $last = min($i, $count - 1);
            $i++;
            $class = $language ? ' class="language-' . htmlspecialchars($language, ENT_QUOTES, 'UTF-8') . '"' : '';
            $html[] = '<pre><code' . $class . '>' . htmlspecialchars(implode("\n", $code), ENT_NOQUOTES, 'UTF-8') . '</code></pre>';
        } elseif (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
            $level = strlen($m[1]);
            $text = trim($m[2]);
            $id = bms_v087_heading_id($text);
            $html[] = '<h' . $level . ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">' . bms_v087_inline($text) . '</h' . $level . '>';
            $i++;
        } elseif (preg_match('/^\s*[-*_]{3,}\s*$/', $line)) {
            $html[] = '<hr>';
            $i++;
        } elseif (bms_v087_is_table_start($lines, $i)) {
            [$tableHtml, $next] = bms_v087_parse_table($lines, $i);
            $html[] = $tableHtml;
            $last = $next - 1;
            $i = $next;
        } elseif (preg_match('/^>\s?(.*)$/', $line)) {
            $quote = [];
            while ($i < $count && preg_match('/^>\s?(.*)$/', rtrim($lines[$i]), $m)) {
                $quote[] = $m[1];
                $i++;
            }
            $last = $i - 1;
            $html[] = '<blockquote>' . bms_v087_markdown_to_html(implode("\n", $quote), false) . '</blockquote>';
        } elseif (preg_match('/^\s*[-*+]\s+(.+)$/', $line)) {
            $items = [];
            while ($i < $count && preg_match('/^\s*[-*+]\s+(.+)$/', rtrim($lines[$i]), $m)) {
                $items[] = '<li>' . bms_v087_inline(trim($m[1])) . '</li>';
                $i++;
            }
            $last = $i - 1;
            $html[] = '<ul>' . implode('', $items) . '</ul>';
        } elseif (preg_match('/^\s*\d+\.\s+(.+)$/', $line)) {
            $items = [];
            while ($i < $count && preg_match('/^\s*\d+\.\s+(.+)$/', rtrim($lines[$i]), $m)) {
                $items[] = '<li>' . bms_v087_inline(trim($m[1])) . '</li>';
                $i++;
            }
            $last = $i - 1;
            $html[] = '<ol>' . implode('', $items) . '</ol>';
        } else {
            $paragraph = [$line];
            $i++;
            while ($i < $count) {
                $next = rtrim($lines[$i]);
                if (trim($next) === '') {
                    $i++;
                    break;
                }
                if (preg_match('/^(#{1,6})\s+/', $next) || preg_match('/^```/', trim($next)) || preg_match('/^>\s?/', $next) || preg_match('/^\s*[-*+]\s+/', $next) || preg_match('/^\s*\d+\.\s+/', $next) || bms_v087_is_table_start($lines, $i)) {
                    break;
                }
                $paragraph[] = $next;
                $last = $i;
                $i++;
            }
            $html[] = '<p>' . bms_v087_inline(implode(' ', array_map('trim', $paragraph))) . '</p>';
        }

        if ($record) {
            $blocks[] = [$first, $last, strlen($html[count($html) - 1])];
        }
    }

    return implode("\n", $html);
}

function bms_v087_media_type_from_url(string $url): string
{
    $path = strtolower((string)(parse_url($url, PHP_URL_PATH) ?? $url));
    if (preg_match('/\.(mp3|m4a|wav|ogg)$/', $path)) {
        return 'audio';
    }
    if (preg_match('/\.(mp4|webm|mov)$/', $path)) {
        return 'video';
    }
    return 'file';
}

function bms_v087_media_label_text(string $label, string $fallback = 'Media'): string
{
    $label = trim(preg_replace('/[\r\n\[\]]+/', ' ', $label) ?? $label);
    return $label !== '' ? $label : $fallback;
}

function bms_v087_autolink_plain_urls(string $html): string
{
    $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        throw new BmsV087Unsupported('Autolink split failed.');
    }

    $insideAnchor = false;
    foreach ($parts as $index => $part) {
        if ($part === '') {
            continue;
        }

        if (str_starts_with($part, '<')) {
            if (preg_match('/^<a\s/i', $part) === 1) {
                $insideAnchor = true;
            } elseif (preg_match('/^<\/a>/i', $part) === 1) {
                $insideAnchor = false;
            }
            continue;
        }

        if ($insideAnchor) {
            continue;
        }

        $parts[$index] = preg_replace_callback('~\bhttps?://[^\s<\x{1A}]+~iu', static function (array $m): string {
            $urlText = (string)$m[0];
            $trailing = '';

            while ($urlText !== '' && preg_match('/[\.,;:!?\)\]]$/u', $urlText) === 1) {
                $last = substr($urlText, -1);
                if (($last === ')' && substr_count($urlText, '(') >= substr_count($urlText, ')')) || ($last === ']' && substr_count($urlText, '[') >= substr_count($urlText, ']'))) {
                    break;
                }
                $trailing = $last . $trailing;
                $urlText = substr($urlText, 0, strlen($urlText) - 1);
            }

            $href = bms_v087_clean_url(htmlspecialchars_decode($urlText, ENT_QUOTES));
            if ($href === '#') {
                return $urlText . $trailing;
            }

            return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $urlText . '</a>' . $trailing;
        }, $part) ?? throw new BmsV087Unsupported('Autolink failed.');
    }

    return implode('', $parts);
}

function bms_v087_markdown_image_source_from_attributes(string $attributes): string
{
    $candidates = ['src', 'data-src', 'data-lazy-src', 'data-original', 'data-full-url', 'data-large-file'];
    foreach ($candidates as $name) {
        $value = bms_v087_markdown_attribute_value($attributes, $name);
        if ($value !== '') {
            return $value;
        }
    }

    $srcset = bms_v087_markdown_attribute_value($attributes, 'srcset');
    if ($srcset !== '') {
        $parts = array_filter(array_map('trim', explode(',', $srcset)));
        foreach ($parts as $part) {
            $candidate = trim((string)preg_replace('/\s+\d+[wx]$/i', '', $part));
            if ($candidate !== '') {
                return $candidate;
            }
        }
    }

    return '';
}

/** The four rewrites of v0.8.7's bms_markdown_normalize_imported_html_images(), in order. */
function bms_v087_imported_html_image_rewrites(): array
{
    return [
        ['#<!--\s*/?wp:image[^>]*-->#i', static fn(array $matches): string => ''],
        ['#<noscript\b[^>]*>.*?</noscript>#is', static fn(array $matches): string => ''],
        ['#<picture\b[^>]*>(.*?)</picture>#is', static function (array $matches): string {
            $inner = (string)($matches[1] ?? '');
            if (preg_match('#<img\b[^>]*>#is', $inner, $img) === 1) {
                return "\n\n" . (string)$img[0] . "\n\n";
            }
            return '';
        }],
        ['#<figure\b[^>]*>(.*?)</figure>#is', static function (array $matches): string {
            $inner = (string)($matches[1] ?? '');
            if (preg_match_all('#<img\b[^>]*>#is', $inner, $imgs) > 0) {
                return "\n\n" . implode("\n\n", $imgs[0]) . "\n\n";
            }
            return $inner;
        }],
    ];
}

function bms_v087_markdown_normalize_imported_html_images(string $markdown): string
{
    foreach (bms_v087_imported_html_image_rewrites() as [$pattern, $callback]) {
        $markdown = preg_replace_callback($pattern, $callback, $markdown) ?? $markdown;
    }
    return $markdown;
}

/**
 * bms_v087_markdown_normalize_imported_html_images(), with a map from each
 * line of the result to the first and last line of $markdown it came from.
 *
 * @return array{0: string, 1: list<array{0: int, 1: int}>}
 */
function bms_v087_markdown_normalize_imported_html_images_mapped(string $markdown): array
{
    $map = [];
    $lines = substr_count($markdown, "\n") + 1;
    for ($i = 0; $i < $lines; $i++) {
        $map[] = [$i, $i];
    }
    foreach (bms_v087_imported_html_image_rewrites() as [$pattern, $callback]) {
        $found = preg_match_all($pattern, $markdown, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE);
        if ($found === false) {
            throw new BmsV087Unsupported('Image rewrite failed.');
        }
        if ($found === 0) {
            continue;
        }
        $text = '';
        $newMap = [];
        $current = null;
        $oldLine = 0;
        $position = 0;
        $add = static function (array $range) use (&$current): void {
            $current = $current === null ? $range : [min($current[0], $range[0]), max($current[1], $range[1])];
        };
        foreach ($matches as $match) {
            [$whole, $start] = $match[0];
            $plain = [];
            foreach ($match as $key => $group) {
                $plain[$key] = $group[1] < 0 ? '' : $group[0];
            }
            // The unchanged text before the match, line by line.
            $pieces = explode("\n", substr($markdown, $position, $start - $position));
            foreach ($pieces as $k => $piece) {
                $add($map[$oldLine]);
                if ($k < count($pieces) - 1) {
                    $newMap[] = $current;
                    $current = null;
                    $oldLine++;
                }
            }
            $text .= substr($markdown, $position, $start - $position);
            // The replacement stands for every line the match touched.
            $endLine = $oldLine + substr_count($whole, "\n");
            $range = [$map[$oldLine][0], $map[$oldLine][1]];
            for ($l = $oldLine; $l <= $endLine; $l++) {
                $range = [min($range[0], $map[$l][0]), max($range[1], $map[$l][1])];
            }
            $replacement = $callback($plain);
            $pieces = explode("\n", $replacement);
            foreach ($pieces as $k => $piece) {
                $add($range);
                if ($k < count($pieces) - 1) {
                    $newMap[] = $current;
                    $current = null;
                }
            }
            $add($range);
            $text .= $replacement;
            $oldLine = $endLine;
            $position = $start + strlen($whole);
        }
        $pieces = explode("\n", substr($markdown, $position));
        foreach ($pieces as $k => $piece) {
            $add($map[$oldLine]);
            if ($k < count($pieces) - 1) {
                $newMap[] = $current;
                $current = null;
                $oldLine++;
            }
        }
        $text .= substr($markdown, $position);
        $newMap[] = $current ?? $map[$oldLine];
        if (count($newMap) !== substr_count($text, "\n") + 1 || preg_replace_callback($pattern, $callback, $markdown) !== $text) {
            throw new BmsV087Unsupported('Image rewrite map failed.');
        }
        $markdown = $text;
        $map = $newMap;
    }
    return [$markdown, $map];
}

function bms_v087_markdown_image_html(string $src, string $alt = '', string $title = ''): string
{
    $rawSrc = html_entity_decode(trim($src), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $cleanSrc = bms_v087_clean_url($rawSrc);

    $resolved = bms_v087_media_resolve_existing_public_relative_from_url($rawSrc);
    if ($resolved !== '') {
        $cleanSrc = bms_url_path($resolved);
    }

    if ($cleanSrc === '#') {
        $relative = bms_v087_media_public_relative_from_url($rawSrc);
        if ($relative !== '') {
            $cleanSrc = bms_url_path($relative);
        }
    }

    $altEscaped = htmlspecialchars($alt, ENT_QUOTES, 'UTF-8');
    $titleAttr = $title !== '' ? ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"' : '';

    if ($cleanSrc === '#') {
        return '';
    }

    // v0.8.7 wrote the attributes with bms_media_image_attributes(). The
    // editor reads only src and alt; width, height, srcset, sizes, loading
    // and decoding never reach the Markdown, so they are left out here.
    $source = bms_v087_media_image_src($cleanSrc);
    $altText = html_entity_decode($altEscaped, ENT_QUOTES, 'UTF-8');
    return '<img src="' . htmlspecialchars($source, ENT_QUOTES, 'UTF-8') . '" alt="' . htmlspecialchars($altText, ENT_QUOTES, 'UTF-8') . '"' . $titleAttr . '>';
}

function bms_v087_markdown_attribute_value(string $attributes, string $name): string
{
    if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/i', $attributes, $match) !== 1) {
        return '';
    }
    return html_entity_decode((string)($match[2] ?? $match[3] ?? $match[4] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function bms_v087_markdown_placeholder_key(int $index): string
{
    return "\x1A" . 'bmsph' . '000000000000000000000000' . 'n' . $index . "\x1A";
}

function bms_v087_markdown_normalize_raw_images(string $text, array &$placeholders): string
{
    return preg_replace_callback('#<img\b([^>]*)>#i', static function (array $matches) use (&$placeholders): string {
        $attributes = (string)($matches[1] ?? '');
        if (str_contains($attributes, "\x1A")) {
            return (string)$matches[0];
        }
        $src = bms_v087_markdown_image_source_from_attributes($attributes);
        if ($src === '') {
            return '';
        }
        $alt = bms_v087_markdown_attribute_value($attributes, 'alt');
        $title = bms_v087_markdown_attribute_value($attributes, 'title');
        $key = bms_v087_markdown_placeholder_key(count($placeholders));
        $placeholders[$key] = bms_v087_markdown_image_html($src, $alt !== '' ? $alt : 'Imported image', $title);
        return $key;
    }, $text) ?? throw new BmsV087Unsupported('Raw image rewrite failed.');
}

function bms_v087_inline_markdown(string $text): string
{
    $marker = "\x1A";
    $text = str_replace($marker, '', $text);
    $placeholders = [];
    $text = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$placeholders) {
        $key = bms_v087_markdown_placeholder_key(count($placeholders));
        $placeholders[$key] = '<code>' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</code>';
        return $key;
    }, $text) ?? throw new BmsV087Unsupported('Code span rewrite failed.');

    $text = bms_v087_markdown_normalize_raw_images($text, $placeholders);

    $text = htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');

    $text = preg_replace_callback('/!\[([^\]]*)\]\((<[^>]+>|[^\r\n)]+?)(?:\s+"([^"]*)")?\)/', function ($m) use (&$placeholders) {
        if (str_contains((string)$m[0], "\x1A")) {
            return (string)$m[0];
        }
        $src = trim((string)$m[2]);
        if (str_starts_with($src, '<') && str_ends_with($src, '>')) {
            $src = substr($src, 1, -1);
        }
        $key = bms_v087_markdown_placeholder_key(count($placeholders));
        $placeholders[$key] = bms_v087_markdown_image_html($src, (string)$m[1], isset($m[3]) ? (string)$m[3] : '');
        return $key;
    }, $text) ?? throw new BmsV087Unsupported('Image rewrite failed.');

    $text = preg_replace_callback('/\[([^\]]+)\]\(([^\s)]+)(?:\s+"([^"]*)")?\)/', function ($m) {
        if (str_contains((string)$m[2], "\x1A") || str_contains((string)($m[3] ?? ''), "\x1A")) {
            return (string)$m[0];
        }
        $label = bms_v087_media_label_text((string)$m[1]);
        $href = bms_v087_clean_url(htmlspecialchars_decode($m[2], ENT_QUOTES));
        $type = bms_v087_media_type_from_url($href);
        if ($type === 'audio') {
            return '<audio controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></audio>';
        }
        if ($type === 'video') {
            return '<video controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></video>';
        }
        $title = isset($m[3]) ? ' title="' . htmlspecialchars($m[3], ENT_QUOTES, 'UTF-8') . '"' : '';
        return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' . $title . '>' . $label . '</a>';
    }, $text) ?? throw new BmsV087Unsupported('Link rewrite failed.');

    $text = bms_v087_autolink_plain_urls($text);

    $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $text = preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $text = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $text = preg_replace('/(?<!_)_([^_]+)_(?!_)/', '<em>$1</em>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');

    $text = strtr($text, $placeholders);

    return str_replace($marker, '', $text);
}

/** Inline Markdown, as the renderer of bms_v087_renderer() wrote it. */
function bms_v087_inline(string $text): string
{
    return bms_v087_renderer() === 'v0.8.5' ? bms_v085_inline_markdown($text) : bms_v087_inline_markdown($text);
}

/*
 * The renderer of v0.5.0 to v0.8.5 where it differs from v0.8.7's:
 * _bonumark_stream/app/markdown.php at 52607fd, the same file in every build
 * from v0.5.0 to v0.8.5, renamed. Its placeholder keys, such as %%CODE0%%,
 * could be written as text; a web address ran on into a placeholder written
 * right after it; a placeholder was put back inside a link's address or
 * title; and keys were put back one at a time, each also inside what the
 * keys before it put back. Inline code kept its quotes, which the browser
 * reads the same. Everything else is v0.8.7's renderer above.
 */

function bms_v085_autolink_plain_urls(string $html): string
{
    $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        throw new BmsV087Unsupported('Autolink split failed.');
    }

    $insideAnchor = false;
    foreach ($parts as $index => $part) {
        if ($part === '') {
            continue;
        }

        if (str_starts_with($part, '<')) {
            if (preg_match('/^<a\s/i', $part) === 1) {
                $insideAnchor = true;
            } elseif (preg_match('/^<\/a>/i', $part) === 1) {
                $insideAnchor = false;
            }
            continue;
        }

        if ($insideAnchor) {
            continue;
        }

        $parts[$index] = preg_replace_callback('~\bhttps?://[^\s<]+~iu', static function (array $m): string {
            $urlText = (string)$m[0];
            $trailing = '';

            while ($urlText !== '' && preg_match('/[\.,;:!?\)\]]$/u', $urlText) === 1) {
                $last = substr($urlText, -1);
                if (($last === ')' && substr_count($urlText, '(') >= substr_count($urlText, ')')) || ($last === ']' && substr_count($urlText, '[') >= substr_count($urlText, ']'))) {
                    break;
                }
                $trailing = $last . $trailing;
                $urlText = substr($urlText, 0, strlen($urlText) - 1);
            }

            $href = bms_v087_clean_url(htmlspecialchars_decode($urlText, ENT_QUOTES));
            if ($href === '#') {
                return $urlText . $trailing;
            }

            return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . $urlText . '</a>' . $trailing;
        }, $part) ?? throw new BmsV087Unsupported('Autolink failed.');
    }

    return implode('', $parts);
}

function bms_v085_markdown_normalize_raw_images(string $text, array &$placeholders): string
{
    return preg_replace_callback('#<img\b([^>]*)>#i', static function (array $matches) use (&$placeholders): string {
        $attributes = (string)($matches[1] ?? '');
        $src = bms_v087_markdown_image_source_from_attributes($attributes);
        if ($src === '') {
            return '';
        }
        $alt = bms_v087_markdown_attribute_value($attributes, 'alt');
        $title = bms_v087_markdown_attribute_value($attributes, 'title');
        $key = '%%RAWIMAGE' . count($placeholders) . '%%';
        $placeholders[$key] = bms_v087_markdown_image_html($src, $alt !== '' ? $alt : 'Imported image', $title);
        return $key;
    }, $text) ?? throw new BmsV087Unsupported('Raw image rewrite failed.');
}

function bms_v085_inline_markdown(string $text): string
{
    $placeholders = [];
    $text = preg_replace_callback('/`([^`]+)`/', function ($m) use (&$placeholders) {
        $key = '%%CODE' . count($placeholders) . '%%';
        $placeholders[$key] = '<code>' . htmlspecialchars($m[1], ENT_NOQUOTES, 'UTF-8') . '</code>';
        return $key;
    }, $text) ?? throw new BmsV087Unsupported('Code span rewrite failed.');

    $text = bms_v085_markdown_normalize_raw_images($text, $placeholders);

    $text = htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');

    $text = preg_replace_callback('/!\[([^\]]*)\]\((<[^>]+>|[^\r\n)]+?)(?:\s+"([^"]*)")?\)/', function ($m) use (&$placeholders) {
        $src = trim((string)$m[2]);
        if (str_starts_with($src, '<') && str_ends_with($src, '>')) {
            $src = substr($src, 1, -1);
        }
        $key = '%%IMAGE' . count($placeholders) . '%%';
        $placeholders[$key] = bms_v087_markdown_image_html($src, (string)$m[1], isset($m[3]) ? (string)$m[3] : '');
        return $key;
    }, $text) ?? throw new BmsV087Unsupported('Image rewrite failed.');

    $text = preg_replace_callback('/\[([^\]]+)\]\(([^\s)]+)(?:\s+"([^"]*)")?\)/', function ($m) {
        $label = bms_v087_media_label_text((string)$m[1]);
        $href = bms_v087_clean_url(htmlspecialchars_decode($m[2], ENT_QUOTES));
        $type = bms_v087_media_type_from_url($href);
        if ($type === 'audio') {
            return '<audio controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></audio>';
        }
        if ($type === 'video') {
            return '<video controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></video>';
        }
        $title = isset($m[3]) ? ' title="' . htmlspecialchars($m[3], ENT_QUOTES, 'UTF-8') . '"' : '';
        return '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' . $title . '>' . $label . '</a>';
    }, $text) ?? throw new BmsV087Unsupported('Link rewrite failed.');

    $text = bms_v085_autolink_plain_urls($text);

    $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $text = preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $text = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $text = preg_replace('/(?<!_)_([^_]+)_(?!_)/', '<em>$1</em>', $text) ?? throw new BmsV087Unsupported('Emphasis failed.');

    foreach ($placeholders as $key => $value) {
        $text = str_replace($key, $value, $text);
    }

    return $text;
}

function bms_v087_clean_url(string $url): string
{
    $url = trim(str_replace('\\', '/', $url));
    if ($url === '' || str_contains($url, "\0") || preg_match('/[\r\n]/', $url)) {
        return '#';
    }

    if (str_starts_with($url, '#')) {
        return preg_match('/^#[A-Za-z0-9_\-:.]+$/', $url) === 1 ? $url : '#';
    }

    if (str_starts_with($url, '//')) {
        return '#';
    }

    $scheme = parse_url($url, PHP_URL_SCHEME);
    if (is_string($scheme) && $scheme !== '') {
        return in_array(strtolower($scheme), ['http', 'https', 'mailto'], true) ? $url : '#';
    }

    $decoded = rawurldecode($url);
    $path = parse_url($decoded, PHP_URL_PATH);
    $path = is_string($path) ? $path : $decoded;
    if (str_starts_with($path, './') || str_starts_with($path, '../') || preg_match('#(^|/)\.\.(/|$)#', $path) === 1) {
        return '#';
    }

    if (str_starts_with($url, '/') || preg_match('/^[A-Za-z0-9][A-Za-z0-9._~\/\?#=&%+\-]*$/', $url) === 1) {
        return $url;
    }

    return '#';
}

function bms_v087_heading_id(string $text): string
{
    $text = strip_tags($text);
    $text = preg_replace('/[^A-Za-z0-9]+/', '-', $text) ?? $text;
    return strtolower(trim($text, '-')) ?: 'section';
}

function bms_v087_is_table_start(array $lines, int $i): bool
{
    if (!isset($lines[$i + 1])) {
        return false;
    }
    return str_contains($lines[$i], '|') && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/', $lines[$i + 1]);
}

function bms_v087_parse_table(array $lines, int $i): array
{
    $headers = bms_v087_split_table_row($lines[$i]);
    $i += 2;
    $rows = [];
    $count = count($lines);
    while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
        $rows[] = bms_v087_split_table_row($lines[$i]);
        $i++;
    }

    $html = '<div class="markdown-table-wrap"><table><thead><tr>';
    foreach ($headers as $header) {
        $html .= '<th>' . bms_v087_inline(trim($header)) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($headers as $index => $_) {
            $cell = $row[$index] ?? '';
            $html .= '<td>' . bms_v087_inline(trim($cell)) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table></div>';

    return [$html, $i];
}

function bms_v087_split_table_row(string $line): array
{
    $line = trim($line);
    $line = trim($line, '|');
    return array_map('trim', explode('|', $line));
}

/*
 * v0.8.7's media look-ups: _bonumark_stream/app/media.php and functions.php
 * at 2e25085, renamed. They read the site's media library and files as they
 * are now. Results are kept for the request, since a page reads the same
 * image many times.
 */

/** v0.8.7's bms_site_url(): the configured base URL, then the path. */
function bms_v087_site_url(string $path = ''): string
{
    $base = rtrim((string)bms_setting_or_config('base_url', ''), '/');
    $urlPath = bms_url_path($path);
    return $base !== '' ? $base . $urlPath : $urlPath;
}

/** The src bms_media_image_attributes() wrote for $url in v0.8.7. */
function bms_v087_media_image_src(string $url): string
{
    $rawUrl = html_entity_decode(trim($url), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $resolved = bms_v087_media_resolve_existing_public_relative_from_url($rawUrl);
    if ($resolved !== '') {
        return bms_url_path($resolved);
    }
    $relative = bms_v087_media_public_relative_from_url($rawUrl);
    if ($relative !== '') {
        return bms_url_path($relative);
    }
    $clean = bms_v087_clean_url($rawUrl);
    return $clean !== '#' ? $clean : $rawUrl;
}

/** Forget the media look-ups kept for this request. */
function bms_v087_media_cache_clear(): void
{
    bms_v087_media_cache(null);
}

/** The media look-ups kept for this request; null clears them. */
function bms_v087_media_cache(?array $replace = []): array
{
    static $cache = ['existing' => [], 'relative' => []];
    if ($replace === null) {
        $cache = ['existing' => [], 'relative' => []];
    } elseif ($replace !== []) {
        $cache = $replace;
    }
    return $cache;
}

function bms_v087_media_filename_lookup_key(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '') {
        return '';
    }

    $extension = strtolower((string)pathinfo($filename, PATHINFO_EXTENSION));
    $name = (string)pathinfo($filename, PATHINFO_FILENAME);
    $slug = function_exists('bms_slugify') ? bms_slugify($name) : strtolower((string)preg_replace('/[^A-Za-z0-9]+/', '-', $name));
    $slug = trim($slug, '-');
    if ($slug === '') {
        return '';
    }

    return $slug . ($extension !== '' ? '.' . $extension : '');
}

function bms_v087_media_filename_lookup_stem(string $filename): string
{
    $key = bms_v087_media_filename_lookup_key($filename);
    if ($key === '') {
        return '';
    }

    return (string)pathinfo($key, PATHINFO_FILENAME);
}

function bms_v087_media_candidate_public_paths_from_url(string $url): array
{
    $url = trim(str_replace('\\', '/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if ($url === '' || str_contains($url, "\0")) {
        return [];
    }

    $candidates = [];
    $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
    $path = rawurldecode(str_replace('\\', '/', $path));
    $path = ltrim($path, '/');
    $basePath = trim(bms_base_path(), '/');
    if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
        $path = substr($path, strlen($basePath) + 1);
    }

    if (str_starts_with($path, 'media/')) {
        $candidates[] = trim($path, '/');
    }

    $position = strpos('/' . $path, '/media/');
    if ($position !== false) {
        $candidates[] = trim(substr('/' . $path, $position + 1), '/');
    }

    $basename = basename($path);
    if ($basename !== '') {
        $normalized = bms_v087_media_filename_lookup_key($basename);
        if (preg_match('#(?:^|/)(\d{4})/(\d{2})/#', $path, $match) === 1) {
            $folder = $match[1] . '/' . $match[2] . '/';
            $candidates[] = 'media/' . $folder . $basename;
            if ($normalized !== '') {
                $candidates[] = 'media/' . $folder . $normalized;
            }
        }

        if ($normalized !== '') {
            $candidates[] = 'media/' . $normalized;
        }
    }

    $safe = [];
    foreach (array_unique($candidates) as $candidate) {
        $candidate = trim(str_replace('\\', '/', $candidate), '/');
        if ($candidate === '' || !str_starts_with($candidate, 'media/') || str_starts_with($candidate, 'media/_generated/')) {
            continue;
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $candidate) === 1 || preg_match('/[\r\n]/', $candidate) === 1) {
            continue;
        }
        $safe[] = $candidate;
    }
    return array_values(array_unique($safe));
}

function bms_v087_media_find_existing_public_path_by_filename(string $filename): string
{
    $filename = basename(rawurldecode(str_replace('\\', '/', html_entity_decode(trim($filename), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
    if ($filename === '') {
        return '';
    }

    $normalized = bms_v087_media_filename_lookup_key($filename);
    $stem = bms_v087_media_filename_lookup_stem($filename);
    $extension = strtolower((string)pathinfo($normalized !== '' ? $normalized : $filename, PATHINFO_EXTENSION));
    $directNames = array_values(array_unique(array_filter([$filename, $normalized])));

    if (bms_is_installed()) {
        try {
            $conditions = [];
            $params = [];
            foreach ($directNames as $index => $name) {
                $conditions[] = 'filename = :name' . $index;
                $conditions[] = 'original_filename = :name' . $index;
                $conditions[] = 'public_path LIKE :path' . $index;
                $params['name' . $index] = $name;
                $params['path' . $index] = '%/' . $name;
            }
            if ($stem !== '' && $extension !== '') {
                $conditions[] = 'public_path LIKE :stem_like';
                $conditions[] = 'filename LIKE :stem_name_like';
                $params['stem_like'] = '%/' . $stem . '%.' . $extension;
                $params['stem_name_like'] = $stem . '%.' . $extension;
            }

            if ($conditions) {
                $sql = 'SELECT public_path, filename, original_filename FROM ' . bms_table('media') . ' WHERE ' . implode(' OR ', $conditions) . ' ORDER BY id DESC LIMIT 50';
                $stmt = bms_db()->prepare($sql);
                $stmt->execute($params);
                $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                foreach ($rows as $row) {
                    $publicPath = trim((string)($row['public_path'] ?? ''));
                    if ($publicPath !== '' && str_starts_with($publicPath, 'media/') && is_file(bms_public_path($publicPath))) {
                        return $publicPath;
                    }
                }
            }
        } catch (Throwable $e) {
            // v0.8.7 fell back to the files when the database could not be read.
        }
    }

    $patterns = [];
    foreach ($directNames as $name) {
        $patterns[] = bms_public_path('media/*/*/' . $name);
        $patterns[] = bms_public_path('media/*/' . $name);
        $patterns[] = bms_public_path('media/' . $name);
    }
    if ($stem !== '' && $extension !== '') {
        $patterns[] = bms_public_path('media/*/*/' . $stem . '*.' . $extension);
        $patterns[] = bms_public_path('media/*/' . $stem . '*.' . $extension);
        $patterns[] = bms_public_path('media/' . $stem . '*.' . $extension);
    }

    foreach ($patterns as $pattern) {
        $matches = glob($pattern, GLOB_NOSORT);
        if (!is_array($matches)) {
            continue;
        }
        foreach ($matches as $file) {
            if (!is_file($file)) {
                continue;
            }
            $relative = str_replace('\\', '/', substr($file, strlen(rtrim(bms_public_path(), '/\\')) + 1));
            if (str_starts_with($relative, 'media/')) {
                return $relative;
            }
        }
    }

    return '';
}

function bms_v087_media_resolve_existing_public_relative_from_url(string $url): string
{
    $cache = bms_v087_media_cache();
    if (array_key_exists($url, $cache['existing'])) {
        return $cache['existing'][$url];
    }
    $result = (static function (string $url): string {
        $candidates = bms_v087_media_candidate_public_paths_from_url($url);
        foreach ($candidates as $candidate) {
            if (is_file(bms_public_path($candidate))) {
                return $candidate;
            }
        }

        $path = (string)(parse_url($url, PHP_URL_PATH) ?: $url);
        $basename = basename(rawurldecode(str_replace('\\', '/', $path)));
        if ($basename === '') {
            return '';
        }

        return bms_v087_media_find_existing_public_path_by_filename($basename);
    })($url);
    $cache = bms_v087_media_cache();
    $cache['existing'][$url] = $result;
    bms_v087_media_cache($cache);
    return $result;
}

function bms_v087_media_public_relative_from_url(string $url): string
{
    $cache = bms_v087_media_cache();
    if (array_key_exists($url, $cache['relative'])) {
        return $cache['relative'][$url];
    }
    $result = (static function (string $url): string {
        $url = trim(str_replace('\\', '/', html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        if ($url === '' || str_contains($url, "\0")) {
            return '';
        }

        $path = $url;
        $externalHost = false;
        if (preg_match('#^https?://#i', $url) === 1) {
            $site = rtrim(bms_v087_site_url(''), '/');
            if ($site !== '' && str_starts_with($url, $site . '/')) {
                $path = substr($url, strlen($site) + 1);
            } else {
                $externalHost = true;
                $pathOnly = parse_url($url, PHP_URL_PATH);
                $path = is_string($pathOnly) ? $pathOnly : '';
            }
        }

        $pathOnly = parse_url($path, PHP_URL_PATH);
        $path = is_string($pathOnly) ? $pathOnly : $path;
        $basePath = trim(bms_base_path(), '/');
        $path = ltrim(rawurldecode($path), '/');
        if ($basePath !== '' && str_starts_with($path, $basePath . '/')) {
            $path = substr($path, strlen($basePath) + 1);
        }

        $path = trim($path, '/');
        if (!str_starts_with($path, 'media/')) {
            $position = strpos('/' . $path, '/media/');
            if ($position !== false) {
                $path = substr('/' . $path, $position + 1);
            }
        }

        if (!str_starts_with($path, 'media/') || str_starts_with($path, 'media/_generated/')) {
            return '';
        }
        if (preg_match('#(^|/)\.\.(/|$)#', $path) === 1 || preg_match('/[\r\n]/', $path) === 1) {
            return '';
        }

        if ($externalHost && !is_file(bms_public_path($path))) {
            return '';
        }

        return $path;
    })($url);
    $cache = bms_v087_media_cache();
    $cache['relative'][$url] = $result;
    bms_v087_media_cache($cache);
    return $result;
}

/*
 * The browser: the HTML parser, for the HTML v0.8.7's renderer and editor
 * write. The tree it builds is the one the visual editor held.
 */

/** A node of the parsed tree: an element or text, with the units of input it came from. */
final class BmsV087Node
{
    /** @var list<BmsV087Node> */
    public array $children = [];
    public ?BmsV087Node $parent = null;
    public int $unitMin;
    public int $unitMax;

    /** @param array<string, string> $attributes */
    public function __construct(public bool $element, public string $name, public array $attributes, public string $text, int $unit)
    {
        $this->unitMin = $unit;
        $this->unitMax = $unit;
    }
}

/**
 * The HTML standard's tree construction for a fragment parsed in a div, as
 * innerHTML parses it, for the elements v0.8.7's HTML holds. It throws
 * BmsV087Unsupported for anything outside that set instead of guessing.
 */
final class BmsV087Parser
{
    private const SPECIAL = ['address' => 1, 'applet' => 1, 'area' => 1, 'article' => 1, 'aside' => 1, 'base' => 1, 'basefont' => 1, 'bgsound' => 1, 'blockquote' => 1, 'body' => 1, 'br' => 1, 'button' => 1, 'caption' => 1, 'center' => 1, 'col' => 1, 'colgroup' => 1, 'dd' => 1, 'details' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'dt' => 1, 'embed' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'form' => 1, 'frame' => 1, 'frameset' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'head' => 1, 'header' => 1, 'hgroup' => 1, 'hr' => 1, 'html' => 1, 'iframe' => 1, 'img' => 1, 'input' => 1, 'keygen' => 1, 'li' => 1, 'link' => 1, 'listing' => 1, 'main' => 1, 'marquee' => 1, 'menu' => 1, 'meta' => 1, 'nav' => 1, 'noembed' => 1, 'noframes' => 1, 'noscript' => 1, 'object' => 1, 'ol' => 1, 'p' => 1, 'param' => 1, 'plaintext' => 1, 'pre' => 1, 'script' => 1, 'search' => 1, 'section' => 1, 'select' => 1, 'source' => 1, 'style' => 1, 'summary' => 1, 'table' => 1, 'tbody' => 1, 'td' => 1, 'template' => 1, 'textarea' => 1, 'tfoot' => 1, 'th' => 1, 'thead' => 1, 'title' => 1, 'tr' => 1, 'track' => 1, 'ul' => 1, 'wbr' => 1, 'xmp' => 1];
    private const SCOPE = ['applet' => 1, 'caption' => 1, 'html' => 1, 'table' => 1, 'td' => 1, 'th' => 1, 'marquee' => 1, 'object' => 1, 'template' => 1];
    private const FORMATTING = ['a' => 1, 'b' => 1, 'big' => 1, 'code' => 1, 'em' => 1, 'font' => 1, 'i' => 1, 'nobr' => 1, 's' => 1, 'small' => 1, 'strike' => 1, 'strong' => 1, 'tt' => 1, 'u' => 1];
    private const IMPLIED_END = ['dd' => 1, 'dt' => 1, 'li' => 1, 'optgroup' => 1, 'option' => 1, 'p' => 1, 'rb' => 1, 'rp' => 1, 'rt' => 1, 'rtc' => 1];
    private const BLOCK_OPENERS = ['address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'center' => 1, 'details' => 1, 'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'header' => 1, 'hgroup' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'p' => 1, 'search' => 1, 'section' => 1, 'summary' => 1, 'ul' => 1];
    private const BLOCK_CLOSERS = ['address' => 1, 'article' => 1, 'aside' => 1, 'blockquote' => 1, 'button' => 1, 'center' => 1, 'details' => 1, 'dialog' => 1, 'dir' => 1, 'div' => 1, 'dl' => 1, 'fieldset' => 1, 'figcaption' => 1, 'figure' => 1, 'footer' => 1, 'header' => 1, 'hgroup' => 1, 'listing' => 1, 'main' => 1, 'menu' => 1, 'nav' => 1, 'ol' => 1, 'pre' => 1, 'search' => 1, 'section' => 1, 'summary' => 1, 'ul' => 1];
    private const HEADINGS = ['h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1];
    /** The elements v0.8.7's HTML can hold; any other tag is refused. */
    private const KNOWN = ['a' => 1, 'b' => 1, 'i' => 1, 'em' => 1, 'strong' => 1, 'code' => 1, 'span' => 1, 'img' => 1, 'br' => 1, 'audio' => 1, 'video' => 1, 'source' => 1, 'p' => 1, 'h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1, 'ul' => 1, 'ol' => 1, 'li' => 1, 'blockquote' => 1, 'pre' => 1, 'hr' => 1, 'div' => 1, 'table' => 1, 'thead' => 1, 'tbody' => 1, 'tfoot' => 1, 'tr' => 1, 'th' => 1, 'td' => 1];
    private const SPACE = "\t\n\f\r ";

    private BmsV087Node $root;
    /** @var list<BmsV087Node> */
    private array $stack;
    /** @var list<?array{node: BmsV087Node, name: string, attributes: array<string, string>, unit: int}> null is a marker */
    private array $formatting = [];
    private string $mode = 'body';
    private bool $skipNewline = false;
    private string $tableText = '';
    private int $tableTextUnit = 0;
    private string $tableReturnMode = '';

    private function __construct()
    {
        $this->root = new BmsV087Node(true, 'html', [], '', 0);
        $this->stack = [$this->root];
    }

    /**
     * Parse $html as innerHTML would, in a div. $unitStarts holds the offset
     * in $html where each unit of input starts, in order; every node records
     * the units its tokens came from.
     *
     * @param list<int> $unitStarts
     */
    public static function parse(string $html, array $unitStarts): BmsV087Node
    {
        if (str_contains($html, "\r") || str_contains($html, "\0")) {
            throw new BmsV087Unsupported('Carriage return or NUL in HTML.');
        }
        $parser = new self();
        $length = strlen($html);
        $position = 0;
        $unit = 0;
        $units = count($unitStarts);
        $text = '';
        $textUnit = 0;
        $unitAt = static function (int $offset) use (&$unit, $units, $unitStarts): int {
            while ($unit + 1 < $units && $unitStarts[$unit + 1] <= $offset) {
                $unit++;
            }
            return $unit;
        };
        while ($position < $length) {
            $char = $html[$position];
            if ($char === '<') {
                $next = $html[$position + 1] ?? '';
                $startsTag = self::letter($next) || ($next === '/' && self::letter($html[$position + 2] ?? ''));
                if ($startsTag) {
                    if ($text !== '') {
                        $parser->process(['type' => 'text', 'text' => $text, 'unit' => $textUnit]);
                        $text = '';
                    }
                    $tagUnit = $unitAt($position);
                    $token = self::tag($html, $position);
                    if ($token !== null) {
                        $token['unit'] = $tagUnit;
                        $parser->process($token);
                    }
                    continue;
                }
                if ($next === '/' && ($html[$position + 2] ?? '') === '>') {
                    // </> is ignored.
                    $position += 3;
                    continue;
                }
                if ($next === '!' || $next === '?' || $next === '/') {
                    throw new BmsV087Unsupported('A comment or declaration.');
                }
                // A < that starts no tag is text.
            }
            if ($text === '') {
                $textUnit = $unitAt($position);
            }
            if ($char === '&') {
                [$decoded, $position] = self::reference($html, $position, false);
                $text .= $decoded;
                continue;
            }
            if ($char === '<') {
                $text .= '<';
                $position++;
                continue;
            }
            $run = strcspn($html, '<&', $position);
            $text .= substr($html, $position, $run);
            $position += $run;
        }
        if ($text !== '') {
            $parser->process(['type' => 'text', 'text' => $text, 'unit' => $textUnit]);
        }
        $parser->process(['type' => 'eof', 'unit' => $unit]);
        return $parser->root;
    }

    /**
     * The tag token that starts at $position, as the HTML standard's
     * tokenizer reads it, attributes and all; $position moves past it. Null
     * when the input ends inside the tag: such a tag is dropped.
     */
    private static function tag(string $html, int &$position): ?array
    {
        $length = strlen($html);
        $end = $html[$position + 1] === '/';
        $i = $position + ($end ? 2 : 1);
        $state = 'name';
        $name = '';
        $attributes = [];
        $attribute = null;
        $value = '';
        $selfClosing = false;
        $commit = static function () use (&$attributes, &$attribute, &$value): void {
            if ($attribute !== null && !array_key_exists($attribute, $attributes)) {
                $attributes[$attribute] = $value;
            }
            $attribute = null;
            $value = '';
        };
        $lower = static fn(string $c): string => strtr($c, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
        while (true) {
            if ($i >= $length) {
                $position = $length;
                return null;
            }
            $c = $html[$i];
            $space = $c === "\t" || $c === "\n" || $c === "\f" || $c === ' ';
            switch ($state) {
                case 'name':
                    if ($space) {
                        $state = 'before attribute name';
                        $i++;
                    } elseif ($c === '/') {
                        $state = 'self-closing';
                        $i++;
                    } elseif ($c === '>') {
                        $i++;
                        break 2;
                    } else {
                        $name .= $lower($c);
                        $i++;
                    }
                    break;
                case 'before attribute name':
                    if ($space) {
                        $i++;
                    } elseif ($c === '/' || $c === '>') {
                        $state = 'after attribute name';
                    } elseif ($c === '=') {
                        $commit();
                        $attribute = '=';
                        $state = 'attribute name';
                        $i++;
                    } else {
                        $commit();
                        $attribute = '';
                        $state = 'attribute name';
                    }
                    break;
                case 'attribute name':
                    if ($space || $c === '/' || $c === '>') {
                        $state = 'after attribute name';
                    } elseif ($c === '=') {
                        $state = 'before attribute value';
                        $i++;
                    } else {
                        $attribute .= $lower($c);
                        $i++;
                    }
                    break;
                case 'after attribute name':
                    if ($space) {
                        $i++;
                    } elseif ($c === '/') {
                        $state = 'self-closing';
                        $i++;
                    } elseif ($c === '=') {
                        $state = 'before attribute value';
                        $i++;
                    } elseif ($c === '>') {
                        $i++;
                        break 2;
                    } else {
                        $commit();
                        $attribute = '';
                        $state = 'attribute name';
                    }
                    break;
                case 'before attribute value':
                    if ($space) {
                        $i++;
                    } elseif ($c === '"' || $c === "'") {
                        $state = $c;
                        $i++;
                    } elseif ($c === '>') {
                        $i++;
                        break 2;
                    } else {
                        $state = 'unquoted';
                    }
                    break;
                case '"':
                case "'":
                    if ($c === $state) {
                        $state = 'after attribute value';
                        $i++;
                    } elseif ($c === '&') {
                        [$decoded, $i] = self::reference($html, $i, true);
                        $value .= $decoded;
                    } else {
                        $run = strcspn($html, $state . '&', $i);
                        $value .= substr($html, $i, $run);
                        $i += $run;
                    }
                    break;
                case 'unquoted':
                    if ($space) {
                        $state = 'before attribute name';
                        $i++;
                    } elseif ($c === '&') {
                        [$decoded, $i] = self::reference($html, $i, true);
                        $value .= $decoded;
                    } elseif ($c === '>') {
                        $i++;
                        break 2;
                    } else {
                        $value .= $c;
                        $i++;
                    }
                    break;
                case 'after attribute value':
                    if ($space) {
                        $state = 'before attribute name';
                        $i++;
                    } elseif ($c === '/') {
                        $state = 'self-closing';
                        $i++;
                    } elseif ($c === '>') {
                        $i++;
                        break 2;
                    } else {
                        $state = 'before attribute name';
                    }
                    break;
                case 'self-closing':
                    if ($c === '>') {
                        $selfClosing = true;
                        $i++;
                        break 2;
                    }
                    $state = 'before attribute name';
                    break;
            }
        }
        $commit();
        $position = $i;
        if ($end) {
            return ['type' => 'end', 'name' => $name];
        }
        return ['type' => 'start', 'name' => $name, 'attributes' => $attributes, 'self' => $selfClosing];
    }

    /** Whether $c is one ASCII letter. */
    private static function letter(string $c): bool
    {
        return strlen($c) === 1 && strspn($c, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ') === 1;
    }

    /** The named references the HTML standard also reads without a semicolon. */
    private const LEGACY_REFERENCES = ['AElig', 'AMP', 'Aacute', 'Acirc', 'Agrave', 'Aring', 'Atilde', 'Auml', 'COPY', 'Ccedil', 'ETH', 'Eacute', 'Ecirc', 'Egrave', 'Euml', 'GT', 'Iacute', 'Icirc', 'Igrave', 'Iuml', 'LT', 'Ntilde', 'Oacute', 'Ocirc', 'Ograve', 'Oslash', 'Otilde', 'Ouml', 'QUOT', 'REG', 'THORN', 'Uacute', 'Ucirc', 'Ugrave', 'Uuml', 'Yacute', 'aacute', 'acirc', 'acute', 'aelig', 'agrave', 'amp', 'aring', 'atilde', 'auml', 'brvbar', 'ccedil', 'cedil', 'cent', 'copy', 'curren', 'deg', 'divide', 'eacute', 'ecirc', 'egrave', 'eth', 'euml', 'frac12', 'frac14', 'frac34', 'gt', 'iacute', 'icirc', 'iexcl', 'igrave', 'iquest', 'iuml', 'laquo', 'lt', 'macr', 'micro', 'middot', 'nbsp', 'not', 'ntilde', 'oacute', 'ocirc', 'ograve', 'ordf', 'ordm', 'oslash', 'otilde', 'ouml', 'para', 'plusmn', 'pound', 'quot', 'raquo', 'reg', 'sect', 'shy', 'sup1', 'sup2', 'sup3', 'szlig', 'thorn', 'times', 'uacute', 'ucirc', 'ugrave', 'uml', 'uuml', 'yacute', 'yen', 'yuml'];

    /** What the HTML standard puts for the numeric references 0x80 to 0x9F. */
    private const C1_REFERENCES = [0x80 => 0x20AC, 0x82 => 0x201A, 0x83 => 0x0192, 0x84 => 0x201E, 0x85 => 0x2026, 0x86 => 0x2020, 0x87 => 0x2021, 0x88 => 0x02C6, 0x89 => 0x2030, 0x8A => 0x0160, 0x8B => 0x2039, 0x8C => 0x0152, 0x8E => 0x017D, 0x91 => 0x2018, 0x92 => 0x2019, 0x93 => 0x201C, 0x94 => 0x201D, 0x95 => 0x2022, 0x96 => 0x2013, 0x97 => 0x2014, 0x98 => 0x02DC, 0x99 => 0x2122, 0x9A => 0x0161, 0x9B => 0x203A, 0x9C => 0x0153, 0x9E => 0x017E, 0x9F => 0x0178];

    /**
     * The character reference at $position (an ampersand), as the HTML
     * standard's tokenizer reads it in text or in an attribute value: the
     * text it stands for and the position after it.
     *
     * @return array{0: string, 1: int}
     */
    private static function reference(string $html, int $position, bool $inAttribute): array
    {
        $length = strlen($html);
        $i = $position + 1;
        if (($html[$i] ?? '') === '#') {
            $hex = in_array($html[$i + 1] ?? '', ['x', 'X'], true);
            $start = $i + ($hex ? 2 : 1);
            $digits = $hex ? strspn($html, '0123456789abcdefABCDEF', $start) : strspn($html, '0123456789', $start);
            if ($digits === 0) {
                // No digits: the characters are text.
                return [substr($html, $position, $start - $position), $start];
            }
            $number = substr($html, $start, $digits);
            $number = ltrim($number, '0');
            $code = strlen($number) > 7 ? 0x110000 : ($hex ? (int)hexdec($number === '' ? '0' : $number) : (int)($number === '' ? '0' : $number));
            $after = $start + $digits;
            if (($html[$after] ?? '') === ';') {
                $after++;
            }
            if ($code === 0 || $code > 0x10FFFF || ($code >= 0xD800 && $code <= 0xDFFF)) {
                $code = 0xFFFD;
            } elseif (isset(self::C1_REFERENCES[$code])) {
                $code = self::C1_REFERENCES[$code];
            }
            return [mb_chr($code, 'UTF-8'), $after];
        }
        $run = strspn($html, 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789', $i);
        if ($run === 0) {
            return ['&', $i];
        }
        $name = substr($html, $i, $run);
        if (($html[$i + $run] ?? '') === ';') {
            $decoded = html_entity_decode('&' . $name . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded !== '&' . $name . ';') {
                return [$decoded, $i + $run + 1];
            }
        }
        // The longest legacy name the run starts with, read without a semicolon.
        $match = '';
        foreach (self::LEGACY_REFERENCES as $legacy) {
            if (strlen($legacy) > strlen($match) && str_starts_with($name, $legacy)) {
                $match = $legacy;
            }
        }
        if ($match === '') {
            return ['&' . $name, $i + $run];
        }
        $next = $html[$i + strlen($match)] ?? '';
        if ($inAttribute && ($next === '=' || self::letter($next) || ($next !== '' && strspn($next, '0123456789') === 1))) {
            return ['&' . $match, $i + strlen($match)];
        }
        return [html_entity_decode('&' . $match . ';', ENT_QUOTES | ENT_HTML5, 'UTF-8'), $i + strlen($match)];
    }

    private function current(): BmsV087Node
    {
        return $this->stack[count($this->stack) - 1];
    }

    private function process(array $token): void
    {
        if ($token['type'] === 'start' && !isset(self::KNOWN[$token['name']])) {
            throw new BmsV087Unsupported('Element the port does not read: ' . $token['name']);
        }
        if ($token['type'] === 'text' && $this->skipNewline) {
            $this->skipNewline = false;
            if (str_starts_with($token['text'], "\n")) {
                $token['text'] = substr($token['text'], 1);
                if ($token['text'] === '') {
                    return;
                }
            }
        }
        $this->skipNewline = false;
        $this->dispatch($token);
    }

    private function dispatch(array $token): void
    {
        switch ($this->mode) {
            case 'body':
                $this->inBody($token);
                return;
            case 'table':
                $this->inTable($token);
                return;
            case 'table text':
                $this->inTableText($token);
                return;
            case 'table body':
                $this->inTableBody($token);
                return;
            case 'row':
                $this->inRow($token);
                return;
            case 'cell':
                $this->inCell($token);
                return;
        }
        throw new BmsV087Unsupported('Insertion mode.');
    }

    private function inBody(array $token): void
    {
        $type = $token['type'];
        if ($type === 'eof') {
            return;
        }
        if ($type === 'text') {
            $this->reconstruct();
            $this->insertText($token['text'], $token['unit']);
            return;
        }
        $name = $token['name'];
        if ($type === 'start') {
            if (isset(self::BLOCK_OPENERS[$name])) {
                if ($this->inScope('p', 'button')) {
                    $this->closeP();
                }
                $this->insertElement($token);
            } elseif (isset(self::HEADINGS[$name])) {
                if ($this->inScope('p', 'button')) {
                    $this->closeP();
                }
                if (isset(self::HEADINGS[$this->current()->name])) {
                    array_pop($this->stack);
                }
                $this->insertElement($token);
            } elseif ($name === 'pre') {
                if ($this->inScope('p', 'button')) {
                    $this->closeP();
                }
                $this->insertElement($token);
                $this->skipNewline = true;
            } elseif ($name === 'li') {
                for ($k = count($this->stack) - 1; $k >= 0; $k--) {
                    $node = $this->stack[$k];
                    if ($node->name === 'li') {
                        $this->generateImpliedEndTags('li');
                        $this->popUntil(['li' => 1]);
                        break;
                    }
                    if (isset(self::SPECIAL[$node->name]) && !in_array($node->name, ['address', 'div', 'p'], true)) {
                        break;
                    }
                }
                if ($this->inScope('p', 'button')) {
                    $this->closeP();
                }
                $this->insertElement($token);
            } elseif ($name === 'a') {
                for ($k = count($this->formatting) - 1; $k >= 0 && $this->formatting[$k] !== null; $k--) {
                    if ($this->formatting[$k]['name'] === 'a') {
                        $element = $this->formatting[$k]['node'];
                        $this->adoptionAgency('a');
                        $this->removeFormatting($element);
                        $index = array_search($element, $this->stack, true);
                        if ($index !== false) {
                            array_splice($this->stack, (int)$index, 1);
                        }
                        break;
                    }
                }
                $this->reconstruct();
                $this->pushFormatting($this->insertElement($token), $token);
            } elseif (isset(self::FORMATTING[$name])) {
                $this->reconstruct();
                $this->pushFormatting($this->insertElement($token), $token);
            } elseif ($name === 'table') {
                if ($this->inScope('p', 'button')) {
                    $this->closeP();
                }
                $this->insertElement($token);
                $this->mode = 'table';
            } elseif ($name === 'img' || $name === 'br') {
                $this->reconstruct();
                $this->insertElement($token);
                array_pop($this->stack);
            } elseif ($name === 'hr') {
                if ($this->inScope('p', 'button')) {
                    $this->closeP();
                }
                $this->insertElement($token);
                array_pop($this->stack);
            } elseif ($name === 'source') {
                $this->insertElement($token);
                array_pop($this->stack);
            } elseif (in_array($name, ['caption', 'col', 'colgroup', 'frame', 'head', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'], true)) {
                // A parse error: ignored.
            } else {
                // audio, video, span: any other start tag.
                $this->reconstruct();
                $this->insertElement($token);
            }
            return;
        }
        // An end tag.
        if ($name === 'p') {
            if (!$this->inScope('p', 'button')) {
                $this->insertElement(['name' => 'p', 'attributes' => [], 'unit' => $token['unit']]);
            }
            $this->closeP();
        } elseif (isset(self::BLOCK_CLOSERS[$name])) {
            if ($this->inScope($name, 'default')) {
                $this->generateImpliedEndTags('');
                $this->popUntil([$name => 1]);
            }
        } elseif ($name === 'li') {
            if ($this->inScope('li', 'list')) {
                $this->generateImpliedEndTags('li');
                $this->popUntil(['li' => 1]);
            }
        } elseif (isset(self::HEADINGS[$name])) {
            if ($this->inScopeAny(self::HEADINGS)) {
                $this->generateImpliedEndTags('');
                $this->popUntil(self::HEADINGS);
            }
        } elseif (isset(self::FORMATTING[$name])) {
            $this->adoptionAgency($name);
        } elseif ($name === 'br') {
            $this->reconstruct();
            $this->insertElement(['name' => 'br', 'attributes' => [], 'unit' => $token['unit']]);
            array_pop($this->stack);
        } elseif (in_array($name, ['body', 'html', 'caption', 'col', 'colgroup', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'], true)) {
            // A parse error: ignored.
        } else {
            $this->anyOtherEndTag($name);
        }
    }

    private function anyOtherEndTag(string $name): void
    {
        for ($k = count($this->stack) - 1; $k >= 0; $k--) {
            $node = $this->stack[$k];
            if ($node->name === $name) {
                $this->generateImpliedEndTags($name);
                array_splice($this->stack, $k);
                return;
            }
            if (isset(self::SPECIAL[$node->name])) {
                return;
            }
        }
    }

    private function inTable(array $token): void
    {
        $type = $token['type'];
        if ($type === 'text' && in_array($this->current()->name, ['table', 'tbody', 'tfoot', 'thead', 'tr'], true)) {
            $this->tableText = '';
            $this->tableTextUnit = $token['unit'];
            $this->tableReturnMode = $this->mode;
            $this->mode = 'table text';
            $this->dispatch($token);
            return;
        }
        if ($type === 'start') {
            $name = $token['name'];
            if ($name === 'tbody' || $name === 'thead' || $name === 'tfoot') {
                $this->clearStackTo(['table' => 1, 'template' => 1, 'html' => 1]);
                $this->insertElement($token);
                $this->mode = 'table body';
                return;
            }
            if ($name === 'td' || $name === 'th' || $name === 'tr') {
                $this->clearStackTo(['table' => 1, 'template' => 1, 'html' => 1]);
                $this->insertElement(['name' => 'tbody', 'attributes' => [], 'unit' => $token['unit']]);
                $this->mode = 'table body';
                $this->dispatch($token);
                return;
            }
            if ($name === 'table') {
                throw new BmsV087Unsupported('A table inside a table.');
            }
        } elseif ($type === 'end') {
            $name = $token['name'];
            if ($name === 'table') {
                if ($this->inScope('table', 'table')) {
                    $this->popUntil(['table' => 1]);
                    $this->resetMode();
                }
                return;
            }
            if (in_array($name, ['body', 'caption', 'col', 'colgroup', 'html', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'], true)) {
                return;
            }
        } elseif ($type === 'eof') {
            return;
        }
        throw new BmsV087Unsupported('Content the table would move out of itself.');
    }

    private function inTableText(array $token): void
    {
        if ($token['type'] === 'text') {
            $this->tableText .= $token['text'];
            return;
        }
        if ($this->tableText !== '') {
            if (strspn($this->tableText, self::SPACE) !== strlen($this->tableText)) {
                throw new BmsV087Unsupported('Text directly in a table.');
            }
            $this->insertText($this->tableText, $this->tableTextUnit);
        }
        $this->mode = $this->tableReturnMode;
        $this->dispatch($token);
    }

    private function inTableBody(array $token): void
    {
        $type = $token['type'];
        $name = $token['name'] ?? '';
        if ($type === 'start' && $name === 'tr') {
            $this->clearStackTo(['tbody' => 1, 'tfoot' => 1, 'thead' => 1, 'template' => 1, 'html' => 1]);
            $this->insertElement($token);
            $this->mode = 'row';
            return;
        }
        if ($type === 'start' && ($name === 'th' || $name === 'td')) {
            $this->clearStackTo(['tbody' => 1, 'tfoot' => 1, 'thead' => 1, 'template' => 1, 'html' => 1]);
            $this->insertElement(['name' => 'tr', 'attributes' => [], 'unit' => $token['unit']]);
            $this->mode = 'row';
            $this->dispatch($token);
            return;
        }
        if ($type === 'end' && ($name === 'tbody' || $name === 'tfoot' || $name === 'thead')) {
            if ($this->inScope($name, 'table')) {
                $this->clearStackTo(['tbody' => 1, 'tfoot' => 1, 'thead' => 1, 'template' => 1, 'html' => 1]);
                array_pop($this->stack);
                $this->mode = 'table';
            }
            return;
        }
        if (($type === 'start' && in_array($name, ['caption', 'col', 'colgroup', 'tbody', 'tfoot', 'thead'], true)) || ($type === 'end' && $name === 'table')) {
            if ($this->inScope('tbody', 'table') || $this->inScope('thead', 'table') || $this->inScope('tfoot', 'table')) {
                $this->clearStackTo(['tbody' => 1, 'tfoot' => 1, 'thead' => 1, 'template' => 1, 'html' => 1]);
                array_pop($this->stack);
                $this->mode = 'table';
                $this->dispatch($token);
            }
            return;
        }
        if ($type === 'end' && in_array($name, ['body', 'caption', 'col', 'colgroup', 'html', 'td', 'th', 'tr'], true)) {
            return;
        }
        $this->inTable($token);
    }

    private function inRow(array $token): void
    {
        $type = $token['type'];
        $name = $token['name'] ?? '';
        if ($type === 'start' && ($name === 'th' || $name === 'td')) {
            $this->clearStackTo(['tr' => 1, 'template' => 1, 'html' => 1]);
            $this->insertElement($token);
            $this->mode = 'cell';
            $this->formatting[] = null;
            return;
        }
        if ($type === 'end' && $name === 'tr') {
            if ($this->inScope('tr', 'table')) {
                $this->clearStackTo(['tr' => 1, 'template' => 1, 'html' => 1]);
                array_pop($this->stack);
                $this->mode = 'table body';
            }
            return;
        }
        if (($type === 'start' && in_array($name, ['caption', 'col', 'colgroup', 'tbody', 'tfoot', 'thead', 'tr'], true)) || ($type === 'end' && $name === 'table')) {
            if ($this->inScope('tr', 'table')) {
                $this->clearStackTo(['tr' => 1, 'template' => 1, 'html' => 1]);
                array_pop($this->stack);
                $this->mode = 'table body';
                $this->dispatch($token);
            }
            return;
        }
        if ($type === 'end' && ($name === 'tbody' || $name === 'tfoot' || $name === 'thead')) {
            if ($this->inScope($name, 'table') && $this->inScope('tr', 'table')) {
                $this->clearStackTo(['tr' => 1, 'template' => 1, 'html' => 1]);
                array_pop($this->stack);
                $this->mode = 'table body';
                $this->dispatch($token);
            }
            return;
        }
        if ($type === 'end' && in_array($name, ['body', 'caption', 'col', 'colgroup', 'html', 'td', 'th'], true)) {
            return;
        }
        $this->inTable($token);
    }

    private function inCell(array $token): void
    {
        $type = $token['type'];
        $name = $token['name'] ?? '';
        if ($type === 'end' && ($name === 'td' || $name === 'th')) {
            if ($this->inScope($name, 'table')) {
                $this->generateImpliedEndTags('');
                $this->popUntil([$name => 1]);
                $this->clearFormattingToMarker();
                $this->mode = 'row';
            }
            return;
        }
        if ($type === 'start' && in_array($name, ['caption', 'col', 'colgroup', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr'], true)) {
            if ($this->inScope('td', 'table') || $this->inScope('th', 'table')) {
                $this->closeCell();
                $this->dispatch($token);
            }
            return;
        }
        if ($type === 'end' && in_array($name, ['body', 'caption', 'col', 'colgroup', 'html'], true)) {
            return;
        }
        if ($type === 'end' && in_array($name, ['table', 'tbody', 'tfoot', 'thead', 'tr'], true)) {
            if ($this->inScope($name, 'table')) {
                $this->closeCell();
                $this->dispatch($token);
            }
            return;
        }
        $this->inBody($token);
    }

    private function closeCell(): void
    {
        $this->generateImpliedEndTags('');
        $this->popUntil(['td' => 1, 'th' => 1]);
        $this->clearFormattingToMarker();
        $this->mode = 'row';
    }

    private function resetMode(): void
    {
        for ($k = count($this->stack) - 1; $k >= 0; $k--) {
            $name = $this->stack[$k]->name;
            if ($k > 0 && ($name === 'td' || $name === 'th')) {
                $this->mode = 'cell';
                return;
            }
            if ($name === 'tr') {
                $this->mode = 'row';
                return;
            }
            if ($name === 'tbody' || $name === 'thead' || $name === 'tfoot') {
                $this->mode = 'table body';
                return;
            }
            if ($name === 'table') {
                $this->mode = 'table';
                return;
            }
        }
        $this->mode = 'body';
    }

    private function clearStackTo(array $names): void
    {
        while (!isset($names[$this->current()->name])) {
            array_pop($this->stack);
        }
    }

    private function inScope(string $name, string $scope): bool
    {
        for ($k = count($this->stack) - 1; $k >= 0; $k--) {
            $node = $this->stack[$k]->name;
            if ($node === $name) {
                return true;
            }
            if ($scope === 'table') {
                if ($node === 'html' || $node === 'table' || $node === 'template') {
                    return false;
                }
                continue;
            }
            if (isset(self::SCOPE[$node]) || ($scope === 'button' && $node === 'button') || ($scope === 'list' && ($node === 'ol' || $node === 'ul'))) {
                return false;
            }
        }
        return false;
    }

    private function inScopeAny(array $names): bool
    {
        for ($k = count($this->stack) - 1; $k >= 0; $k--) {
            $node = $this->stack[$k]->name;
            if (isset($names[$node])) {
                return true;
            }
            if (isset(self::SCOPE[$node])) {
                return false;
            }
        }
        return false;
    }

    private function generateImpliedEndTags(string $except): void
    {
        while (true) {
            $name = $this->current()->name;
            if (!isset(self::IMPLIED_END[$name]) || $name === $except) {
                return;
            }
            array_pop($this->stack);
        }
    }

    private function closeP(): void
    {
        $this->generateImpliedEndTags('p');
        $this->popUntil(['p' => 1]);
    }

    private function popUntil(array $names): void
    {
        while (count($this->stack) > 1) {
            $node = array_pop($this->stack);
            if (isset($names[$node->name])) {
                return;
            }
        }
    }

    private function insertElement(array $token): BmsV087Node
    {
        $node = new BmsV087Node(true, $token['name'], $token['attributes'], '', $token['unit']);
        $this->append($this->current(), $node);
        $this->stack[] = $node;
        return $node;
    }

    private function insertText(string $text, int $unit): void
    {
        $parent = $this->current();
        $last = $parent->children === [] ? null : $parent->children[count($parent->children) - 1];
        if ($last !== null && !$last->element) {
            $last->text .= $text;
            $last->unitMin = min($last->unitMin, $unit);
            $last->unitMax = max($last->unitMax, $unit);
            return;
        }
        $this->append($parent, new BmsV087Node(false, '#text', [], $text, $unit));
    }

    private function append(BmsV087Node $parent, BmsV087Node $node): void
    {
        if ($node->parent !== null) {
            $siblings = &$node->parent->children;
            $index = array_search($node, $siblings, true);
            if ($index !== false) {
                array_splice($siblings, (int)$index, 1);
            }
            unset($siblings);
        }
        $node->parent = $parent;
        $parent->children[] = $node;
    }

    private function pushFormatting(BmsV087Node $node, array $token): void
    {
        $same = [];
        for ($k = count($this->formatting) - 1; $k >= 0; $k--) {
            $entry = $this->formatting[$k];
            if ($entry === null) {
                break;
            }
            if ($entry['name'] === $token['name'] && self::sameAttributes($entry['attributes'], $token['attributes'])) {
                $same[] = $k;
            }
        }
        if (count($same) >= 3) {
            array_splice($this->formatting, $same[count($same) - 1], 1);
        }
        $this->formatting[] = ['node' => $node, 'name' => $token['name'], 'attributes' => $token['attributes'], 'unit' => $token['unit']];
    }

    private static function sameAttributes(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $name => $value) {
            if (!array_key_exists($name, $b) || $b[$name] !== $value) {
                return false;
            }
        }
        return true;
    }

    private function formattingIndex(BmsV087Node $node): int
    {
        foreach ($this->formatting as $k => $entry) {
            if ($entry !== null && $entry['node'] === $node) {
                return $k;
            }
        }
        return -1;
    }

    private function removeFormatting(BmsV087Node $node): void
    {
        $index = $this->formattingIndex($node);
        if ($index >= 0) {
            array_splice($this->formatting, $index, 1);
        }
    }

    private function clearFormattingToMarker(): void
    {
        while ($this->formatting !== []) {
            $entry = array_pop($this->formatting);
            if ($entry === null) {
                return;
            }
        }
    }

    private function inStack(BmsV087Node $node): bool
    {
        return in_array($node, $this->stack, true);
    }

    /** Reconstruct the active formatting elements. */
    private function reconstruct(): void
    {
        $count = count($this->formatting);
        if ($count === 0) {
            return;
        }
        $last = $this->formatting[$count - 1];
        if ($last === null || $this->inStack($last['node'])) {
            return;
        }
        $k = $count - 1;
        while ($k > 0) {
            $previous = $this->formatting[$k - 1];
            if ($previous === null || $this->inStack($previous['node'])) {
                break;
            }
            $k--;
        }
        for (; $k < $count; $k++) {
            $entry = $this->formatting[$k];
            $node = $this->insertElement(['name' => $entry['name'], 'attributes' => $entry['attributes'], 'unit' => $entry['unit']]);
            $this->formatting[$k]['node'] = $node;
        }
    }

    /** The adoption agency algorithm, for an end tag (or an a start tag) named $subject. */
    private function adoptionAgency(string $subject): void
    {
        $current = $this->current();
        if ($current->name === $subject && $this->formattingIndex($current) < 0) {
            array_pop($this->stack);
            return;
        }
        for ($outer = 0; $outer < 8; $outer++) {
            $formattingIndex = -1;
            for ($k = count($this->formatting) - 1; $k >= 0; $k--) {
                $entry = $this->formatting[$k];
                if ($entry === null) {
                    break;
                }
                if ($entry['name'] === $subject) {
                    $formattingIndex = $k;
                    break;
                }
            }
            if ($formattingIndex < 0) {
                $this->anyOtherEndTag($subject);
                return;
            }
            $formattingEntry = $this->formatting[$formattingIndex];
            $formattingElement = $formattingEntry['node'];
            $stackIndex = array_search($formattingElement, $this->stack, true);
            if ($stackIndex === false) {
                array_splice($this->formatting, $formattingIndex, 1);
                return;
            }
            $stackIndex = (int)$stackIndex;
            if (!$this->elementInScope($formattingElement)) {
                return;
            }
            $furthestIndex = -1;
            for ($k = $stackIndex + 1, $n = count($this->stack); $k < $n; $k++) {
                if (isset(self::SPECIAL[$this->stack[$k]->name])) {
                    $furthestIndex = $k;
                    break;
                }
            }
            if ($furthestIndex < 0) {
                array_splice($this->stack, $stackIndex);
                array_splice($this->formatting, $formattingIndex, 1);
                return;
            }
            $furthestBlock = $this->stack[$furthestIndex];
            $commonAncestor = $this->stack[$stackIndex - 1];
            $bookmark = $formattingIndex;
            $node = $furthestBlock;
            $lastNode = $furthestBlock;
            $nodeIndex = $furthestIndex;
            $inner = 0;
            while (true) {
                $inner++;
                $nodeIndex--;
                $node = $this->stack[$nodeIndex];
                if ($node === $formattingElement) {
                    break;
                }
                $nodeFormatting = $this->formattingIndex($node);
                if ($inner > 3 && $nodeFormatting >= 0) {
                    array_splice($this->formatting, $nodeFormatting, 1);
                    if ($nodeFormatting < $bookmark) {
                        $bookmark--;
                    }
                    $nodeFormatting = -1;
                }
                if ($nodeFormatting < 0) {
                    array_splice($this->stack, $nodeIndex, 1);
                    continue;
                }
                $entry = $this->formatting[$nodeFormatting];
                $clone = new BmsV087Node(true, $entry['name'], $entry['attributes'], '', $entry['unit']);
                $this->formatting[$nodeFormatting]['node'] = $clone;
                $this->stack[$nodeIndex] = $clone;
                $node = $clone;
                if ($lastNode === $furthestBlock) {
                    $bookmark = $nodeFormatting + 1;
                }
                $this->append($node, $lastNode);
                $lastNode = $node;
            }
            if (in_array($commonAncestor->name, ['table', 'tbody', 'tfoot', 'thead', 'tr'], true)) {
                throw new BmsV087Unsupported('Adoption into a table.');
            }
            $this->append($commonAncestor, $lastNode);
            $clone = new BmsV087Node(true, $formattingEntry['name'], $formattingEntry['attributes'], '', $formattingEntry['unit']);
            foreach ($furthestBlock->children as $child) {
                $child->parent = $clone;
                $clone->children[] = $child;
            }
            $furthestBlock->children = [];
            $this->append($furthestBlock, $clone);
            $newEntry = ['node' => $clone, 'name' => $formattingEntry['name'], 'attributes' => $formattingEntry['attributes'], 'unit' => $formattingEntry['unit']];
            $oldIndex = $this->formattingIndex($formattingElement);
            array_splice($this->formatting, $bookmark, 0, [$newEntry]);
            if ($oldIndex >= $bookmark) {
                $oldIndex++;
            }
            array_splice($this->formatting, $oldIndex, 1);
            $oldStack = array_search($formattingElement, $this->stack, true);
            array_splice($this->stack, (int)$oldStack, 1);
            $furthestStack = array_search($furthestBlock, $this->stack, true);
            array_splice($this->stack, (int)$furthestStack + 1, 0, [$clone]);
        }
    }

    private function elementInScope(BmsV087Node $element): bool
    {
        for ($k = count($this->stack) - 1; $k >= 0; $k--) {
            $node = $this->stack[$k];
            if ($node === $element) {
                return true;
            }
            if (isset(self::SCOPE[$node->name])) {
                return false;
            }
        }
        return false;
    }
}

/** The text of a node and everything in it, as textContent reads it. */
function bms_v087_node_text(BmsV087Node $node): string
{
    if (!$node->element) {
        return $node->text;
    }
    $text = '';
    foreach ($node->children as $child) {
        $text .= bms_v087_node_text($child);
    }
    return $text;
}

/** The first element named $name inside $node, in document order, as querySelector() finds it. */
function bms_v087_node_find(BmsV087Node $node, string $name): ?BmsV087Node
{
    foreach ($node->children as $child) {
        if (!$child->element) {
            continue;
        }
        if ($child->name === $name) {
            return $child;
        }
        $found = bms_v087_node_find($child, $name);
        if ($found !== null) {
            return $found;
        }
    }
    return null;
}

/** Every element named $name inside $node, in document order. */
function bms_v087_node_find_all(BmsV087Node $node, string $name, array &$found = []): array
{
    foreach ($node->children as $child) {
        if (!$child->element) {
            continue;
        }
        if ($child->name === $name) {
            $found[] = $child;
        }
        bms_v087_node_find_all($child, $name, $found);
    }
    return $found;
}

/** A node's tree as innerHTML would write it, for checks. */
function bms_v087_node_html(BmsV087Node $node): string
{
    $html = '';
    foreach ($node->children as $child) {
        if (!$child->element) {
            $html .= str_replace(['&', "\u{A0}", '<', '>'], ['&amp;', '&nbsp;', '&lt;', '&gt;'], $child->text);
            continue;
        }
        $html .= '<' . $child->name;
        foreach ($child->attributes as $name => $value) {
            $html .= ' ' . $name . '="' . str_replace(['&', "\u{A0}", '"', '<', '>'], ['&amp;', '&nbsp;', '&quot;', '&lt;', '&gt;'], $value) . '"';
        }
        $html .= '>';
        if (in_array($child->name, ['img', 'br', 'hr', 'source'], true)) {
            continue;
        }
        $html .= bms_v087_node_html($child) . '</' . $child->name . '>';
    }
    return $html;
}

/*
 * v0.8.7's editor script: assets/editor.js at 2e25085, translated. Each
 * function keeps the name of the one it repeats.
 */

function bms_v087_js_trim(string $value): string
{
    if ($value === '') {
        return '';
    }
    return preg_replace('/^[' . BMS_V087_JS_SPACE . ']+|[' . BMS_V087_JS_SPACE . ']+$/Du', '', $value) ?? throw new BmsV087Unsupported('Trim failed.');
}

/** value.replace(/\s+$/, '') */
function bms_v087_js_trim_end(string $value): string
{
    if ($value === '') {
        return '';
    }
    return preg_replace('/[' . BMS_V087_JS_SPACE . ']+$/Du', '', $value) ?? throw new BmsV087Unsupported('Trim failed.');
}

/** escapeHtml() */
function bms_v087_js_escape(string $value): string
{
    return str_replace(['&', '<', '>', '"', "'"], ['&amp;', '&lt;', '&gt;', '&quot;', '&#039;'], $value);
}

/** cleanUrl() */
function bms_v087_js_clean_url(string $url): string
{
    $value = bms_v087_js_trim($url);
    return preg_match('/^(https?:\/\/|\/|\.\/|\.\.\/|#)/i', $value) === 1 ? $value : '#';
}

/** mediaTypeFromMimeOrUrl('', url). The tests ignore case, so the URL is not lowercased first. */
function bms_v087_js_media_type(string $url): string
{
    $path = explode('#', explode('?', $url, 2)[0], 2)[0];
    if (preg_match('/\.(jpe?g|png|gif|webp)$/iD', $path) === 1) {
        return 'image';
    }
    if (preg_match('/\.(mp3|m4a|wav|ogg)$/iD', $path) === 1) {
        return 'audio';
    }
    if (preg_match('/\.(mp4|webm|mov)$/iD', $path) === 1) {
        return 'video';
    }
    return 'file';
}

/** cleanMediaLabel() */
function bms_v087_js_clean_media_label(string $label, string $fallback): string
{
    $value = $label !== '' ? $label : $fallback;
    $value = preg_replace('/[\r\n\[\]]/', ' ', $value) ?? $value;
    $value = preg_replace('/[' . BMS_V087_JS_SPACE . ']+/u', ' ', $value) ?? throw new BmsV087Unsupported('Label failed.');
    $value = bms_v087_js_trim($value);
    return $value !== '' ? $value : $fallback;
}

/** markdownSafeLabel() */
function bms_v087_js_markdown_safe_label(string $label, string $fallback): string
{
    return str_replace(['\\', '[', ']'], ['\\\\', '\\[', '\\]'], bms_v087_js_clean_media_label($label, $fallback));
}

/** String.prototype.replace(string, replacement): the first $search in $value, with $$, $&, $` and $' read in $replacement. */
function bms_v087_js_replace_first(string $value, string $search, string $replacement): string
{
    $position = strpos($value, $search);
    if ($position === false) {
        return $value;
    }
    if (str_contains($replacement, '$')) {
        $replacement = preg_replace_callback('/\$([$&`\'])/', static function (array $m) use ($value, $search, $position): string {
            return match ($m[1]) {
                '$' => '$',
                '&' => $search,
                '`' => substr($value, 0, $position),
                default => substr($value, $position + strlen($search)),
            };
        }, $replacement) ?? throw new BmsV087Unsupported('Replacement failed.');
    }
    return substr($value, 0, $position) . $replacement . substr($value, $position + strlen($search));
}

/** inlineMarkdownToHtml() */
function bms_v087_js_inline_markdown_to_html(string $text): string
{
    $space = BMS_V087_JS_SPACE;
    $value = bms_v087_js_escape($text);
    $code = [];
    $value = preg_replace_callback('/`([^`]+)`/', static function (array $m) use (&$code): string {
        $key = '%%CODE' . count($code) . '%%';
        $code[] = '<code>' . bms_v087_js_escape($m[1]) . '</code>';
        return $key;
    }, $value) ?? throw new BmsV087Unsupported('Code failed.');
    $value = preg_replace_callback('/!\[([^\]]*)\]\(([^' . $space . ')]+)(?:[' . $space . ']+"([^"]*)")?\)/u', static function (array $m): string {
        $safeSrc = bms_v087_js_clean_url($m[2]);
        $title = $m[3] ?? '';
        $titleAttr = $title !== '' ? ' title="' . bms_v087_js_escape($title) . '"' : '';
        return '<img src="' . bms_v087_js_escape($safeSrc) . '" alt="' . bms_v087_js_escape($m[1]) . '"' . $titleAttr . '>';
    }, $value) ?? throw new BmsV087Unsupported('Image failed.');
    $value = preg_replace_callback('/\[([^\]]+)\]\(([^' . $space . ')]+)(?:[' . $space . ']+"([^"]*)")?\)/u', static function (array $m): string {
        $label = $m[1];
        $safeHref = bms_v087_js_clean_url($m[2]);
        $type = bms_v087_js_media_type($safeHref);
        $title = $m[3] ?? '';
        $titleAttr = $title !== '' ? ' title="' . bms_v087_js_escape($title) . '"' : '';
        if ($type === 'audio') {
            return '<audio controls preload="metadata" src="' . bms_v087_js_escape($safeHref) . '" data-media-label="' . bms_v087_js_escape($label) . '"></audio>';
        }
        if ($type === 'video') {
            return '<video controls preload="metadata" src="' . bms_v087_js_escape($safeHref) . '" data-media-label="' . bms_v087_js_escape($label) . '"></video>';
        }
        return '<a href="' . bms_v087_js_escape($safeHref) . '"' . $titleAttr . '>' . $label . '</a>';
    }, $value) ?? throw new BmsV087Unsupported('Link failed.');
    $value = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $value) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $value = preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $value) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $value = preg_replace('/(^|[^*])\*([^*]+)\*(?!\*)/', '$1<em>$2</em>', $value) ?? throw new BmsV087Unsupported('Emphasis failed.');
    $value = preg_replace('/(^|[^_])_([^_]+)_(?!_)/', '$1<em>$2</em>', $value) ?? throw new BmsV087Unsupported('Emphasis failed.');
    foreach ($code as $index => $html) {
        $value = bms_v087_js_replace_first($value, '%%CODE' . $index . '%%', $html);
    }
    return $value;
}

/** isTableStart() */
function bms_v087_js_is_table_start(array $lines, int $i): bool
{
    $space = BMS_V087_JS_SPACE;
    return isset($lines[$i + 1]) && $lines[$i + 1] !== '' && str_contains($lines[$i], '|')
        && preg_match('/^[' . $space . ']*\|?[' . $space . ']*:?-{3,}:?[' . $space . ']*(\|[' . $space . ']*:?-{3,}:?[' . $space . ']*)+\|?[' . $space . ']*$/Du', $lines[$i + 1]) === 1;
}

/** splitTableRow() */
function bms_v087_js_split_table_row(string $line): array
{
    $line = bms_v087_js_trim($line);
    $line = preg_replace('/^\|/', '', $line) ?? $line;
    $line = preg_replace('/\|$/D', '', $line) ?? $line;
    return array_map('bms_v087_js_trim', explode('|', $line));
}

/**
 * markdownToHtml(). When $blocks is an array it receives each block's first
 * and last line.
 */
function bms_v087_js_markdown_to_html(string $markdown, ?array &$blocks = null): string
{
    $space = BMS_V087_JS_SPACE;
    $record = is_array($blocks);
    $lines = explode("\n", preg_replace('/\r\n?/', "\n", $markdown) ?? $markdown);
    $html = [];
    $i = 0;
    $count = count($lines);

    while ($i < $count) {
        $line = bms_v087_js_trim_end($lines[$i]);
        if (bms_v087_js_trim($line) === '') {
            $i++;
            continue;
        }
        $first = $i;
        $last = $i;

        if (preg_match('/^```([A-Za-z0-9_-]+)?[' . $space . ']*$/Du', bms_v087_js_trim($line)) === 1) {
            $code = [];
            $i++;
            while ($i < $count && preg_match('/^```[' . $space . ']*$/Du', bms_v087_js_trim($lines[$i])) !== 1) {
                $code[] = $lines[$i];
                $i++;
            }
            $last = min($i, $count - 1);
            $i++;
            $html[] = '<pre><code>' . bms_v087_js_escape(implode("\n", $code)) . '</code></pre>';
        } elseif (preg_match('/^(#{1,6})[' . $space . ']+([^\n\r\x{2028}\x{2029}]+)$/Du', $line, $heading) === 1) {
            $level = strlen($heading[1]);
            $html[] = '<h' . $level . '>' . bms_v087_js_inline_markdown_to_html(bms_v087_js_trim($heading[2])) . '</h' . $level . '>';
            $i++;
        } elseif (preg_match('/^[' . $space . ']*[-*_]{3,}[' . $space . ']*$/Du', $line) === 1) {
            $html[] = '<hr>';
            $i++;
        } elseif (bms_v087_js_is_table_start($lines, $i)) {
            $headers = bms_v087_js_split_table_row($lines[$i]);
            $i += 2;
            $rows = [];
            while ($i < $count && bms_v087_js_trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                $rows[] = bms_v087_js_split_table_row($lines[$i]);
                $i++;
            }
            $last = $i - 1;
            $table = '<table><thead><tr>';
            foreach ($headers as $cell) {
                $table .= '<th>' . bms_v087_js_inline_markdown_to_html($cell) . '</th>';
            }
            $table .= '</tr></thead><tbody>';
            foreach ($rows as $row) {
                $table .= '<tr>';
                foreach (array_keys($headers) as $index) {
                    $table .= '<td>' . bms_v087_js_inline_markdown_to_html($row[$index] ?? '') . '</td>';
                }
                $table .= '</tr>';
            }
            $table .= '</tbody></table>';
            $html[] = $table;
        } elseif (preg_match('/^>[' . $space . ']?/u', $line) === 1) {
            $quote = [];
            while ($i < $count && preg_match('/^>[' . $space . ']?/u', $lines[$i]) === 1) {
                $quote[] = preg_replace('/^>[' . $space . ']?/u', '', $lines[$i], 1) ?? throw new BmsV087Unsupported('Quote failed.');
                $i++;
            }
            $last = $i - 1;
            $html[] = '<blockquote>' . bms_v087_js_markdown_to_html(implode("\n", $quote)) . '</blockquote>';
        } elseif (preg_match('/^[' . $space . ']*[-*+][' . $space . ']+/u', $line) === 1) {
            $items = [];
            while ($i < $count && preg_match('/^[' . $space . ']*[-*+][' . $space . ']+/u', $lines[$i]) === 1) {
                $items[] = '<li>' . bms_v087_js_inline_markdown_to_html(bms_v087_js_trim(preg_replace('/^[' . $space . ']*[-*+][' . $space . ']+/u', '', $lines[$i], 1) ?? '')) . '</li>';
                $i++;
            }
            $last = $i - 1;
            $html[] = '<ul>' . implode('', $items) . '</ul>';
        } elseif (preg_match('/^[' . $space . ']*[0-9]+\.[' . $space . ']+/u', $line) === 1) {
            $items = [];
            while ($i < $count && preg_match('/^[' . $space . ']*[0-9]+\.[' . $space . ']+/u', $lines[$i]) === 1) {
                $items[] = '<li>' . bms_v087_js_inline_markdown_to_html(bms_v087_js_trim(preg_replace('/^[' . $space . ']*[0-9]+\.[' . $space . ']+/u', '', $lines[$i], 1) ?? '')) . '</li>';
                $i++;
            }
            $last = $i - 1;
            $html[] = '<ol>' . implode('', $items) . '</ol>';
        } else {
            $paragraph = [bms_v087_js_trim($line)];
            $i++;
            while ($i < $count) {
                $next = bms_v087_js_trim_end($lines[$i]);
                if (bms_v087_js_trim($next) === '') {
                    $i++;
                    break;
                }
                if (preg_match('/^(#{1,6})[' . $space . ']+/u', $next) === 1 || str_starts_with(bms_v087_js_trim($next), '```') || preg_match('/^>[' . $space . ']?/u', $next) === 1 || preg_match('/^[' . $space . ']*[-*+][' . $space . ']+/u', $next) === 1 || preg_match('/^[' . $space . ']*[0-9]+\.[' . $space . ']+/u', $next) === 1 || bms_v087_js_is_table_start($lines, $i)) {
                    break;
                }
                $paragraph[] = bms_v087_js_trim($next);
                $last = $i;
                $i++;
            }
            $html[] = '<p>' . bms_v087_js_inline_markdown_to_html(implode(' ', $paragraph)) . '</p>';
        }

        if ($record) {
            $blocks[] = [$first, $last, strlen($html[count($html) - 1])];
        }
    }

    return implode("\n", $html);
}

/** isBlockTag() */
function bms_v087_js_is_block_tag(string $tag): bool
{
    return in_array($tag, ['address', 'article', 'aside', 'blockquote', 'div', 'dl', 'fieldset', 'figcaption', 'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'li', 'main', 'nav', 'ol', 'p', 'pre', 'section', 'table', 'ul'], true);
}

/** textContent() of the script: the text, no-break spaces as spaces, trimmed. */
function bms_v087_js_text_content(BmsV087Node $node): string
{
    return bms_v087_js_trim(str_replace("\u{A0}", ' ', bms_v087_node_text($node)));
}

/** normalizeInlineText() */
function bms_v087_js_normalize_inline_text(string $value): string
{
    return preg_replace('/[' . BMS_V087_JS_SPACE . ']+/u', ' ', str_replace("\u{A0}", ' ', $value)) ?? throw new BmsV087Unsupported('Text failed.');
}

/** normalizeMarkdownOutput() */
function bms_v087_js_normalize_markdown_output(string $value): string
{
    $value = preg_replace('/\r\n?/', "\n", $value) ?? $value;
    $value = preg_replace('/[ \t]+\n/', "\n", $value) ?? $value;
    $value = preg_replace('/\n[ \t]+/', "\n", $value) ?? $value;
    $value = preg_replace('/\n{3,}/', "\n\n", $value) ?? $value;
    return bms_v087_js_trim($value);
}

/** inlineNodeToMarkdown() */
function bms_v087_js_inline_node(BmsV087Node $node): string
{
    if (!$node->element) {
        return bms_v087_js_normalize_inline_text($node->text);
    }
    $tag = $node->name;
    if ($tag === 'br') {
        return "  \n";
    }
    if (bms_v087_js_is_block_tag($tag) && $tag !== 'figcaption') {
        return bms_v087_js_block_node($node, 0);
    }
    if ($tag === 'strong' || $tag === 'b') {
        $value = bms_v087_js_trim(bms_v087_js_inline_children($node));
        return $value !== '' ? '**' . $value . '**' : '';
    }
    if ($tag === 'em' || $tag === 'i') {
        $value = bms_v087_js_trim(bms_v087_js_inline_children($node));
        return $value !== '' ? '*' . $value . '*' : '';
    }
    if ($tag === 'code') {
        return '`' . str_replace('`', '', bms_v087_js_text_content($node)) . '`';
    }
    if ($tag === 'a') {
        $href = bms_v087_js_clean_url(($node->attributes['href'] ?? '') !== '' ? $node->attributes['href'] : '#');
        $label = bms_v087_js_trim(bms_v087_js_inline_children($node));
        if ($label === '') {
            $label = $href !== '' ? $href : 'link';
        }
        return '[' . str_replace(['[', ']'], ['\\[', '\\]'], $label) . '](' . $href . ')';
    }
    if ($tag === 'img') {
        $alt = bms_v087_js_markdown_safe_label($node->attributes['alt'] ?? '', 'Image');
        $src = bms_v087_js_clean_url(($node->attributes['src'] ?? '') !== '' ? $node->attributes['src'] : '#');
        return '![' . $alt . '](' . $src . ')';
    }
    if ($tag === 'audio' || $tag === 'video') {
        return bms_v087_js_media_node($node);
    }
    return bms_v087_js_inline_children($node);
}

/** The audio and video branch of inlineNodeToMarkdown() and blockNodeToMarkdown(). */
function bms_v087_js_media_node(BmsV087Node $node): string
{
    $source = bms_v087_node_find($node, 'source');
    $src = $node->attributes['src'] ?? '';
    if ($src === '' && $source !== null) {
        $src = $source->attributes['src'] ?? '';
    }
    $src = bms_v087_js_clean_url($src !== '' ? $src : '#');
    $fallback = $node->name === 'audio' ? 'Audio' : 'Video';
    $label = bms_v087_js_markdown_safe_label(($node->attributes['data-media-label'] ?? '') !== '' ? $node->attributes['data-media-label'] : $fallback, $fallback);
    return '[' . $label . '](' . $src . ')';
}

/** inlineChildrenToMarkdown() */
function bms_v087_js_inline_children(BmsV087Node $node): string
{
    $value = '';
    foreach ($node->children as $child) {
        $value .= bms_v087_js_inline_node($child);
    }
    $value = preg_replace('/[ \t]{2,}/', ' ', $value) ?? $value;
    $value = preg_replace('/[ \t]+\n/', "\n", $value) ?? $value;
    return preg_replace('/\n[ \t]+/', "\n", $value) ?? $value;
}

/** blockNodeToMarkdown() */
function bms_v087_js_block_node(BmsV087Node $node, int $depth): string
{
    if (!$node->element) {
        return bms_v087_js_text_content($node);
    }
    $tag = $node->name;
    if ($tag === 'audio' || $tag === 'video') {
        return bms_v087_js_media_node($node);
    }
    if ($tag === 'img' || $tag === 'a') {
        return bms_v087_js_inline_node($node);
    }
    if (isset(['h1' => 1, 'h2' => 1, 'h3' => 1, 'h4' => 1, 'h5' => 1, 'h6' => 1][$tag])) {
        $value = bms_v087_js_trim(bms_v087_js_inline_children($node));
        return $value !== '' ? str_repeat('#', (int)substr($tag, 1)) . ' ' . $value : '';
    }
    if ($tag === 'p') {
        return bms_v087_js_trim(bms_v087_js_inline_children($node));
    }
    if (in_array($tag, ['div', 'section', 'article', 'main', 'header', 'footer'], true)) {
        foreach ($node->children as $child) {
            if ($child->element && bms_v087_js_is_block_tag($child->name)) {
                return bms_v087_js_trim(bms_v087_js_children($node, $depth));
            }
        }
        return bms_v087_js_trim(bms_v087_js_inline_children($node));
    }
    if ($tag === 'blockquote') {
        $value = bms_v087_js_trim(bms_v087_js_children($node, $depth));
        $lines = [];
        foreach (explode("\n", $value) as $line) {
            $lines[] = bms_v087_js_trim($line) !== '' ? '> ' . $line : '>';
        }
        return implode("\n", $lines);
    }
    if ($tag === 'ul' || $tag === 'ol') {
        $items = [];
        $index = 0;
        foreach ($node->children as $child) {
            if (!$child->element || $child->name !== 'li') {
                continue;
            }
            $value = str_replace("\n", "\n" . str_repeat('  ', $depth + 1), bms_v087_js_trim(bms_v087_js_children($child, $depth + 1)));
            $index++;
            $items[] = str_repeat('  ', $depth) . ($tag === 'ul' ? '- ' : $index . '. ') . $value;
        }
        return implode("\n", $items);
    }
    if ($tag === 'pre') {
        $code = bms_v087_node_find($node, 'code') ?? $node;
        return "```\n" . bms_v087_js_trim_end(bms_v087_node_text($code)) . "\n```";
    }
    if ($tag === 'hr') {
        return '---';
    }
    if ($tag === 'table') {
        $rows = [];
        foreach (bms_v087_node_find_all($node, 'tr') as $tr) {
            $cells = [];
            foreach ($tr->children as $cell) {
                if ($cell->element) {
                    $cells[] = str_replace('|', '\\|', bms_v087_js_trim(bms_v087_js_inline_children($cell)));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            return '';
        }
        $header = $rows[0];
        $lines = ['| ' . implode(' | ', $header) . ' |', '| ' . implode(' | ', array_fill(0, count($header), '---')) . ' |'];
        foreach (array_slice($rows, 1) as $row) {
            $cells = [];
            foreach (array_keys($header) as $index) {
                $cells[] = $row[$index] ?? '';
            }
            $lines[] = '| ' . implode(' | ', $cells) . ' |';
        }
        return implode("\n", $lines);
    }
    return bms_v087_js_trim(bms_v087_js_children($node, $depth));
}

/** childrenToMarkdown() */
function bms_v087_js_children(BmsV087Node $node, int $depth): string
{
    $values = [];
    foreach ($node->children as $child) {
        $value = bms_v087_js_block_node($child, $depth);
        if (bms_v087_js_trim($value) !== '') {
            $values[] = $value;
        }
    }
    return implode("\n\n", $values);
}

/*
 * The steps, with where each part of the output came from.
 */

/**
 * htmlToMarkdown() of a parsed tree, split into parts. $units gives, for
 * each unit of the parsed input, the first and last of the $count parts of
 * the step before that it came from. Returns the whole text and parts, each
 * with from and to (first and last part of the step before) and text.
 *
 * @param list<array{0: int, 1: int}> $units
 * @return array{text: string, parts: list<array{from: int, to: int, text: string}>}
 */
function bms_v087_stage(BmsV087Node $root, array $units, int $count): array
{
    $nodes = [];
    $reach = [];
    foreach ($root->children as $child) {
        [$low, $high] = bms_v087_node_units($child);
        $from = $units[$low][0];
        $to = $units[$high][1];
        $nodes[] = [$from, $to, bms_v087_js_block_node($child, 0)];
        $reach[$from] = max($reach[$from] ?? $from, $to);
    }
    // Parts: the runs of the step before that no node splits.
    $partOf = [];
    $parts = [];
    $start = 0;
    while ($start < $count) {
        $end = $reach[$start] ?? $start;
        for ($i = $start; $i <= $end; $i++) {
            $end = max($end, $reach[$i] ?? $i);
        }
        for ($i = $start; $i <= $end; $i++) {
            $partOf[$i] = count($parts);
        }
        $parts[] = ['from' => $start, 'to' => $end, 'values' => []];
        $start = $end + 1;
    }
    // Nodes must come in the order of their parts; join any parts they cross.
    $highest = -1;
    foreach ($nodes as [$from, $to, $value]) {
        $part = $partOf[$from] ?? 0;
        if ($part < $highest) {
            $parts = bms_v087_join_parts($parts, $part, $highest);
            $partOf = [];
            foreach ($parts as $index => $entry) {
                for ($i = $entry['from']; $i <= $entry['to']; $i++) {
                    $partOf[$i] = $index;
                }
            }
            $highest = $partOf[$from];
            continue;
        }
        $highest = $part;
    }
    $all = [];
    foreach ($nodes as [$from, $to, $value]) {
        if (bms_v087_js_trim($value) === '') {
            continue;
        }
        $all[] = $value;
        $parts[$partOf[$from]]['values'][] = $value;
    }
    $text = bms_v087_js_normalize_markdown_output(implode("\n\n", $all));
    $result = [];
    $pieces = [];
    foreach ($parts as $part) {
        $value = bms_v087_js_normalize_markdown_output(implode("\n\n", $part['values']));
        $result[] = ['from' => $part['from'], 'to' => $part['to'], 'text' => $value];
        if ($value !== '') {
            $pieces[] = $value;
        }
    }
    if (implode("\n\n", $pieces) !== $text) {
        // The parts do not add up to the whole: keep the whole as one part.
        $result = $count === 0 ? [] : [['from' => 0, 'to' => $count - 1, 'text' => $text]];
    }
    return ['text' => $text, 'parts' => $result];
}

/** The first and last unit of a node and everything in it. */
function bms_v087_node_units(BmsV087Node $node): array
{
    $low = $node->unitMin;
    $high = $node->unitMax;
    foreach ($node->children as $child) {
        [$childLow, $childHigh] = bms_v087_node_units($child);
        $low = min($low, $childLow);
        $high = max($high, $childHigh);
    }
    return [$low, $high];
}

/** $parts with the parts numbered $first to $last joined into one. */
function bms_v087_join_parts(array $parts, int $first, int $last): array
{
    $joined = ['from' => $parts[$first]['from'], 'to' => $parts[$last]['to'], 'values' => []];
    return array_merge(array_slice($parts, 0, $first), [$joined], array_slice($parts, $last + 1));
}

/**
 * One Visual round: markdownToHtml() of the saved text into the visual
 * editor, then htmlToMarkdown() of the visual editor. Its parts are given in
 * the blocks of the renderer, as the parts of $previous are.
 *
 * @param array{text: string, parts: list<array{from: int, to: int, text: string}>} $previous
 * @return array{text: string, parts: list<array{from: int, to: int, text: string}>}
 */
function bms_v087_visual_round(array $previous): array
{
    // Which part of $previous each line of its text belongs to.
    $lineParts = [];
    $any = false;
    foreach ($previous['parts'] as $index => $part) {
        if ($part['text'] === '') {
            continue;
        }
        if ($any) {
            $lineParts[] = -1;
        }
        $any = true;
        for ($k = substr_count($part['text'], "\n"); $k >= 0; $k--) {
            $lineParts[] = $index;
        }
    }
    $blocks = [];
    $html = bms_v087_js_markdown_to_html($previous['text'], $blocks);
    $units = [];
    $starts = [];
    $offset = 0;
    foreach ($blocks as [$first, $last, $length]) {
        $low = $lineParts[$first] ?? -1;
        $high = $lineParts[$last] ?? -1;
        for ($line = $last; $high < 0 && $line > $first; $line--) {
            $high = $lineParts[$line - 1] ?? -1;
        }
        if ($low < 0 || $high < 0) {
            throw new BmsV087Unsupported('A block outside the parts.');
        }
        $units[] = [$low, $high];
        $starts[] = $offset;
        $offset += $length + 1;
    }
    $count = count($previous['parts']);
    if ($units === []) {
        $tree = BmsV087Parser::parse('', [0]);
        $stage = ['text' => '', 'parts' => []];
        foreach ($previous['parts'] as $index => $part) {
            $stage['parts'][] = ['from' => $index, 'to' => $index, 'text' => ''];
        }
    } else {
        $tree = BmsV087Parser::parse($html, $starts);
        $stage = bms_v087_stage($tree, $units, $count);
    }
    $parts = [];
    foreach ($stage['parts'] as $part) {
        $parts[] = ['from' => $previous['parts'][$part['from']]['from'], 'to' => $previous['parts'][$part['to']]['to'], 'text' => $part['text']];
    }
    return ['text' => $stage['text'], 'parts' => $parts];
}
