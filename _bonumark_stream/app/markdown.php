<?php
function bms_markdown_normalize_public_spacing(string $text, string $space = ' '): string
{
    return str_replace(["\xC2\xA0", '&nbsp;', '&#160;', '&#xA0;', '&#xa0;'], $space, $text);
}

function bms_markdown_to_html(string $markdown, bool $stripFirstH1 = true): string
{
    return bms_markdown_render($markdown, $stripFirstH1, false);
}

/**
 * The blocks of $markdown as HTML. $quoted is true inside a quote, whose
 * lines reach here with the > marker removed and the rest of the line,
 * trailing spaces included, as written: a paragraph line there can end in
 * a line break, and a code line loses its trailing white space, as it
 * always has. $written is the same text with each non-breaking space as a
 * tab; it is made from $markdown when null.
 *
 * $headings holds the headings of the whole text, quotes included
 * (bms_markdown_heading()). The outermost call starts it, passes it to the
 * quotes inside, and writes out the headings it held back once it has them
 * all (bms_markdown_heading_ids_out()).
 */
function bms_markdown_render(string $markdown, bool $stripFirstH1, bool $quoted, ?string $written = null, ?array &$headings = null): string
{
    $outermost = $headings === null;
    if ($outermost) {
        $headings = ['ids' => [], 'held' => [], 'nonce' => ''];
    }
    $markdown = str_replace(["\r\n", "\r"], "\n", $markdown);
    // Every rule reads a non-breaking space as a space but a line break,
    // which takes regular spaces, as in CommonMark. $written keeps the
    // lines with each non-breaking space as a tab, for that: the tidying of
    // imported images reads a tab as it reads a space, so the two keep the
    // same lines.
    $written = explode("\n", bms_markdown_normalize_imported_html_images(bms_markdown_normalize_public_spacing($written ?? $markdown, "\t")));
    $markdown = bms_markdown_normalize_public_spacing($markdown);
    $markdown = bms_markdown_normalize_imported_html_images($markdown);

    if ($stripFirstH1) {
        // A first line of just "#" takes its text from the next line with
        // text, as bms_stream_first_heading_text() reads it, and the two are
        // left out together. The "#" starts its line, after blank lines if
        // any: with spaces or a tab before it, the line is text, as it is
        // further down and as bms_first_heading(), which gives a document
        // its title, reads it.
        $markdown = preg_replace('/\A(?:\s*\n)?#\s+.+\n?/', '', $markdown, 1) ?? $markdown;
        $written = array_slice($written, count($written) - substr_count($markdown, "\n") - 1);
    }

    $lines = explode("\n", $markdown);
    $html = [];
    $i = 0;
    $count = count($lines);

    while ($i < $count) {
        $line = rtrim($lines[$i]);

        if (trim($line) === '') {
            $i++;
            continue;
        }

        if (preg_match('/^```([A-Za-z0-9_-]+)?\s*$/', trim($line), $m)) {
            $language = $m[1] ?? '';
            $code = [];
            $i++;
            while ($i < $count && !preg_match('/^```\s*$/', trim($lines[$i]))) {
                $code[] = $quoted ? rtrim($lines[$i]) : $lines[$i];
                $i++;
            }
            $i++;
            $class = $language ? ' class="language-' . htmlspecialchars($language, ENT_QUOTES, 'UTF-8') . '"' : '';
            $html[] = '<pre><code' . $class . '>' . htmlspecialchars(implode("\n", $code), ENT_NOQUOTES, 'UTF-8') . '</code></pre>';
            continue;
        }

        if (preg_match('/^(#{1,6})\s+(.+)$/', $line, $m)) {
            $html[] = bms_markdown_heading(strlen($m[1]), trim($m[2]), $headings);
            $i++;
            continue;
        }

        if (preg_match('/^\s*[-*_]{3,}\s*$/', $line)) {
            $html[] = '<hr>';
            $i++;
            continue;
        }

        if (bms_is_table_start($lines, $i)) {
            [$tableHtml, $next] = bms_parse_table($lines, $i);
            $html[] = $tableHtml;
            $i = $next;
            continue;
        }

        if (preg_match('/^>\s?(.*)$/', $line)) {
            $quote = [];
            $quoteWritten = [];
            while ($i < $count && preg_match('/^>\s?(.*)$/', $lines[$i], $m)) {
                $quote[] = $m[1];
                $quoteWritten[] = preg_replace('/^>\s?/', '', $written[$i], 1) ?? '';
                $i++;
            }
            $html[] = '<blockquote>' . bms_markdown_render(implode("\n", $quote), false, true, implode("\n", $quoteWritten), $headings) . '</blockquote>';
            continue;
        }

        if (bms_markdown_list_item($line) !== null) {
            [$listHtml, $i] = bms_markdown_parse_list($lines, $i);
            $html[] = $listHtml;
            continue;
        }

        $paragraph = [$lines[$i]];
        $ends = [$written[$i]];
        $i++;
        while ($i < $count) {
            $next = rtrim($lines[$i]);
            if (trim($next) === '') {
                $i++;
                break;
            }
            if (preg_match('/^(#{1,6})\s+/', $next) || preg_match('/^```/', trim($next)) || preg_match('/^>\s?/', $next) || preg_match('/^\s*[-*+]\s+/', $next) || preg_match('/^\s*\d+\.\s+/', $next) || bms_is_table_start($lines, $i)) {
                break;
            }
            $paragraph[] = $lines[$i];
            $ends[] = $written[$i];
            $i++;
        }
        $html[] = '<p>' . bms_inline_markdown(bms_markdown_paragraph_text($paragraph, $ends)) . '</p>';
    }

    $html = implode("\n", $html);
    return $outermost ? bms_markdown_heading_ids_out($html, $headings) : $html;
}

/**
 * A heading's HTML, with its id (bms_heading_ids()). A heading whose id
 * changed keeps its old id too, as a second anchor: an empty element at the
 * start of the heading, which shows nothing and holds no text, so a link to
 * the old id lands on the heading. Such a heading is held back as a
 * placeholder in $headings until every heading of the text is known: where
 * its new id is the id another heading has, it keeps its old id alone, so
 * a link to that other heading still lands on it.
 */
function bms_markdown_heading(int $level, string $text, array &$headings): string
{
    [$id, $old] = bms_heading_ids($text);
    $headings['ids'][$old ?? $id] = true;
    $inner = bms_inline_markdown($text);
    if ($old === null) {
        return '<h' . $level . ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '">' . $inner . '</h' . $level . '>';
    }
    if ($headings['nonce'] === '') {
        $headings['nonce'] = bms_markdown_placeholder_nonce();
    }
    // A key spelled as the inline placeholders are: the text of a code
    // block may hold the marker, but cannot guess the nonce.
    $key = bms_markdown_placeholder_key($headings['nonce'] . 'h', count($headings['held']));
    $headings['held'][$key] = [$level, $id, $old, $inner];
    return $key;
}

/**
 * The HTML of a text with the headings bms_markdown_heading() held back
 * written out, each with its new id and its old one as a second anchor, or
 * with its old id alone where another heading of the text has the new one.
 */
function bms_markdown_heading_ids_out(string $html, array $headings): string
{
    if ($headings['held'] === []) {
        return $html;
    }
    $out = [];
    foreach ($headings['held'] as $key => [$level, $id, $old, $inner]) {
        $open = isset($headings['ids'][$id])
            ? '<h' . $level . ' id="' . htmlspecialchars($old, ENT_QUOTES, 'UTF-8') . '">'
            : '<h' . $level . ' id="' . htmlspecialchars($id, ENT_QUOTES, 'UTF-8') . '"><span id="' . htmlspecialchars($old, ENT_QUOTES, 'UTF-8') . '"></span>';
        $out[$key] = $open . $inner . '</h' . $level . '>';
    }
    // One pass: a heading's HTML is never searched for further keys.
    return strtr($html, $out);
}

/**
 * The text of a paragraph from its lines: each line trimmed, and joined to
 * the next by a new line, a line break, where the line as written
 * ($written, by default the line itself) ends in two or more regular
 * spaces, or else by a space. A non-breaking space does not count toward a
 * break, as in CommonMark. The last line never ends in a break.
 *
 * Inside the angle brackets of a link's or an image's address, as in
 * [text](<address>), the join is "\r" instead of a space: such an address
 * is on one line, as CommonMark reads it, and cannot hold "\r"
 * (bms_markdown_angle_pattern()). The inline rules read it as a space
 * everywhere else (bms_markdown_one_line()).
 *
 * @param list<string> $lines
 * @param list<string>|null $written
 */
function bms_markdown_paragraph_text(array $lines, ?array $written = null): string
{
    $text = '';
    $last = count($lines) - 1;
    foreach ($lines as $index => $line) {
        $text .= trim($line);
        if ($index < $last) {
            $text .= preg_match('/ {2,}$/', $written[$index] ?? $line) === 1 ? "\n" : "\r";
        }
    }
    // White space before the "<" is not the address: there the join is a
    // space, as an image's address is trimmed.
    return preg_replace_callback('/\]\([ \t\r\x0B\0]*+<[^<>\n]*+>|\r/', static function (array $m): string {
        $open = strpos($m[0], '<');
        return $open === false ? ' ' : str_replace("\r", ' ', substr($m[0], 0, $open)) . substr($m[0], $open);
    }, $text) ?? str_replace("\r", ' ', $text);
}

/**
 * A list item is one line: any indentation, then -, *, or + for a bulleted
 * item or a number and a full stop for a numbered one, then at least one
 * space or tab, then the item's text. Returns the column its marker starts
 * at, the column its text starts at, its kind, its number without leading
 * zeros, and its text; null when the line is not a list item. A tab reaches
 * the next multiple of four columns; any other character counts one.
 *
 * @return array{indent: int, text_column: int, ordered: bool, number: string, text: string}|null
 */
function bms_markdown_list_item(string $line): ?array
{
    if (preg_match('/^(\s*)([-*+]|(\d+)\.)(\s+)(.+)$/', $line, $m) !== 1) {
        return null;
    }
    $indent = bms_markdown_columns($m[1], 0);
    $number = ltrim($m[3], '0');
    return [
        'indent' => $indent,
        'text_column' => bms_markdown_columns($m[4], $indent + strlen($m[2])),
        'ordered' => $m[3] !== '',
        'number' => $m[3] === '' ? '' : ($number === '' ? '0' : $number),
        'text' => trim($m[5]),
    ];
}

/** The column reached by writing $whitespace from column $column. */
function bms_markdown_columns(string $whitespace, int $column): int
{
    $length = strlen($whitespace);
    for ($index = 0; $index < $length; $index++) {
        $column += $whitespace[$index] === "\t" ? 4 - ($column % 4) : 1;
    }
    return $column;
}

/**
 * The list whose first item is line $i: its HTML and the line after it.
 *
 * - A blank line, or any other line that is not a list item, ends the list.
 * - An item nests under the item above it when its marker starts at or past
 *   the column where that item's text starts: two spaces in under "- ",
 *   three under "1. ", four under "10. ". More indentation nests it under
 *   the same item. An item indented less belongs to the nearest item above
 *   whose text column it reaches, or to the outermost list.
 * - Bulleted and numbered lists mix at any depth. In the outermost list, an
 *   item of the other kind ends the list. Under an item, it starts a new
 *   list there.
 * - A numbered list starts at its first item's number.
 *
 * @return array{0: string, 1: int}
 */
function bms_markdown_parse_list(array $lines, int $i): array
{
    $count = count($lines);
    // Each item with its nested lists, and each list with its kind, first
    // number, and items. List 0 is the outermost.
    $items = [];
    $lists = [];
    // The items a later item can nest under, outermost first.
    $open = [];
    while ($i < $count) {
        $item = bms_markdown_list_item(rtrim($lines[$i]));
        if ($item === null) {
            break;
        }
        while ($open !== [] && $items[$open[count($open) - 1]]['text_column'] > $item['indent']) {
            array_pop($open);
        }
        if ($open === []) {
            if ($lists !== [] && $lists[0]['ordered'] !== $item['ordered']) {
                break;
            }
            if ($lists === []) {
                $lists[] = ['ordered' => $item['ordered'], 'start' => $item['number'], 'items' => []];
            }
            $list = 0;
        } else {
            $parent = $open[count($open) - 1];
            $nested = $items[$parent]['lists'];
            $list = $nested === [] ? null : $nested[count($nested) - 1];
            if ($list === null || $lists[$list]['ordered'] !== $item['ordered']) {
                $list = count($lists);
                $lists[] = ['ordered' => $item['ordered'], 'start' => $item['number'], 'items' => []];
                $items[$parent]['lists'][] = $list;
            }
        }
        $items[] = $item + ['lists' => []];
        $lists[$list]['items'][] = count($items) - 1;
        $open[] = count($items) - 1;
        $i++;
    }

    return [bms_markdown_list_html($lists, $items, 0), $i];
}

function bms_markdown_list_html(array $lists, array $items, int $list): string
{
    $tag = $lists[$list]['ordered'] ? 'ol' : 'ul';
    $start = $lists[$list]['ordered'] && $lists[$list]['start'] !== '1' ? ' start="' . $lists[$list]['start'] . '"' : '';
    $html = '<' . $tag . $start . '>';
    foreach ($lists[$list]['items'] as $index) {
        $html .= '<li>' . bms_inline_markdown($items[$index]['text']);
        foreach ($items[$index]['lists'] as $nested) {
            $html .= bms_markdown_list_html($lists, $items, $nested);
        }
        $html .= '</li>';
    }
    return $html . '</' . $tag . '>';
}


function bms_media_type_from_url(string $url): string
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

function bms_media_label_text(string $label, string $fallback = 'Media'): string
{
    $label = trim(preg_replace('/[\r\n\[\]]+/', ' ', $label) ?? $label);
    return $label !== '' ? $label : $fallback;
}


/**
 * Links bare http and https URLs in HTML text, outside existing anchors.
 * With $placeholders, each link is stored there under a placeholder key and
 * the key is returned in its place, so later inline passes such as emphasis
 * never reach the address or the link text.
 */
function bms_autolink_plain_urls(string $html, ?array &$placeholders = null, string $nonce = ''): string
{
    $parts = preg_split('/(<[^>]+>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE);
    if (!is_array($parts)) {
        return $html;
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

        // An autolink never extends into an inline Markdown placeholder. The
        // placeholder marker is excluded from the URL so a placeholder key can
        // never become part of an href. The address ends before a quotation
        // mark or an angle bracket, which reach here escaped, as &lt; and &gt;.
        $parts[$index] = preg_replace_callback('~\bhttps?://(?:[^\s<&"\x{1A}]++|&(?!lt;|gt;))++~iu', static function (array $m) use (&$placeholders, $nonce): string {
            // The address as written, escaped once again for the page below.
            $urlText = htmlspecialchars_decode((string)$m[0], ENT_NOQUOTES);
            $trailing = '';

            while ($urlText !== '' && preg_match('/[\.,;:!?\)\]]$/u', $urlText) === 1) {
                $last = substr($urlText, -1);
                if (($last === ')' && substr_count($urlText, '(') >= substr_count($urlText, ')')) || ($last === ']' && substr_count($urlText, '[') >= substr_count($urlText, ']'))) {
                    break;
                }
                $trailing = $last . $trailing;
                $urlText = substr($urlText, 0, strlen($urlText) - 1);
            }

            $href = bms_clean_url($urlText);
            if ($href === '#') {
                return (string)$m[0];
            }

            $link = '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($urlText, ENT_NOQUOTES, 'UTF-8') . '</a>';
            if ($placeholders === null) {
                return $link . $trailing;
            }
            $key = bms_markdown_placeholder_key($nonce !== '' ? $nonce : bms_markdown_placeholder_nonce(), count($placeholders));
            $placeholders[$key] = $link;
            return $key . $trailing;
        }, $part) ?? $part;
    }

    return implode('', $parts);
}


function bms_markdown_image_source_from_attributes(string $attributes): string
{
    $candidates = ['src', 'data-src', 'data-lazy-src', 'data-original', 'data-full-url', 'data-large-file'];
    foreach ($candidates as $name) {
        $value = bms_markdown_attribute_value($attributes, $name);
        if ($value !== '') {
            return $value;
        }
    }

    $srcset = bms_markdown_attribute_value($attributes, 'srcset');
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

function bms_markdown_normalize_imported_html_images(string $markdown): string
{
    $markdown = preg_replace('#<!--\s*/?wp:image[^>]*-->#i', '', $markdown) ?? $markdown;
    $markdown = preg_replace('#<noscript\b[^>]*>.*?</noscript>#is', '', $markdown) ?? $markdown;

    $markdown = preg_replace_callback('#<picture\b[^>]*>(.*?)</picture>#is', static function (array $matches): string {
        $inner = (string)($matches[1] ?? '');
        if (preg_match('#<img\b[^>]*>#is', $inner, $img) === 1) {
            return "

" . (string)$img[0] . "

";
        }
        return '';
    }, $markdown) ?? $markdown;

    $markdown = preg_replace_callback('#<figure\b[^>]*>(.*?)</figure>#is', static function (array $matches): string {
        $inner = (string)($matches[1] ?? '');
        if (preg_match_all('#<img\b[^>]*>#is', $inner, $imgs) > 0) {
            return "

" . implode("

", $imgs[0]) . "

";
        }
        return $inner;
    }, $markdown) ?? $markdown;

    return $markdown;
}

/**
 * Whether the first image of a list of Stream cards, or of a single post,
 * is still to be made. bms_with_first_image_priority() opens it around the
 * rendering; while it is open, the first image generator to ask
 * (bms_image_priority_take()) gets it and writes its image to load at once
 * with high priority. $open sets it.
 */
function bms_image_priority_open(?bool $open = null): bool
{
    static $state = false;
    if ($open !== null) {
        $state = $open;
    }
    return $state;
}

/**
 * Whether the image a generator is making is the first of its list or
 * post: true once, while bms_with_first_image_priority() renders. That
 * image loads at once, with high priority (loading="eager"
 * fetchpriority="high"); every other image loads lazily.
 */
function bms_image_priority_take(): bool
{
    if (!bms_image_priority_open()) {
        return false;
    }
    bms_image_priority_open(false);
    return true;
}

/**
 * What $render returns, with the first image it makes written to load at
 * once, with high priority. The image generators write it so as they make
 * it; the finished HTML is not changed.
 */
function bms_with_first_image_priority(callable $render): string
{
    bms_image_priority_open(true);
    try {
        return (string)$render();
    } finally {
        bms_image_priority_open(false);
    }
}

/**
 * An image's HTML. $alt and $title are plain text, escaped here once; $src
 * may hold the HTML entities of escaped inline text. Each space in src is
 * written as %20, as in an image's address (bms_markdown_angle_url()), also
 * where the media library names its file by its path.
 */
function bms_markdown_image_html(string $src, string $alt = '', string $title = ''): string
{
    $rawSrc = html_entity_decode(trim($src), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $cleanSrc = bms_clean_url($rawSrc);

    if (function_exists('bms_media_resolve_existing_public_relative_from_url') && function_exists('bms_url_path')) {
        $resolved = bms_media_resolve_existing_public_relative_from_url($rawSrc);
        if ($resolved !== '') {
            $cleanSrc = bms_url_path($resolved);
        }
    }

    // An address the page refuses, such as //host/media/..., shows this
    // site's file at its /media/ path only when that file exists.
    if ($cleanSrc === '#' && function_exists('bms_media_public_relative_from_url') && function_exists('bms_media_file_exists')) {
        $relative = bms_media_public_relative_from_url($rawSrc);
        if ($relative !== '' && bms_media_file_exists($relative) && function_exists('bms_url_path')) {
            $cleanSrc = bms_url_path($relative);
        }
    }

    $altEscaped = htmlspecialchars($alt, ENT_QUOTES, 'UTF-8');
    $titleAttr = $title !== '' ? ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"' : '';

    if ($cleanSrc === '#') {
        return '';
    }

    if (function_exists('bms_media_image_attributes')) {
        $attributes = bms_media_image_attributes($cleanSrc, $alt, [
            'loading' => 'lazy',
            'decoding' => 'async',
            'sizes' => '(max-width: 720px) calc(100vw - 2rem), min(100vw - 4rem, 900px)',
        ]);
        // The library writes the path of the file it finds as it is, a space
        // as a space.
        $attributes = preg_replace_callback('/(?<![^ ])src="([^"]*)"/', static fn(array $m): string => 'src="' . str_replace(' ', '%20', $m[1]) . '"', $attributes, 1) ?? $attributes;
        return '<img ' . $attributes . $titleAttr . '>';
    }

    $loading = bms_image_priority_take() ? 'loading="eager" fetchpriority="high"' : 'loading="lazy"';
    return '<img src="' . htmlspecialchars(str_replace(' ', '%20', $cleanSrc), ENT_QUOTES, 'UTF-8') . '" alt="' . $altEscaped . '" ' . $loading . ' decoding="async"' . $titleAttr . '>';
}

/**
 * The value of attribute $name of a raw <img> tag, written in double or
 * single quotes, read alike, or '' when it has none. A value without quotes
 * is found, so the attribute counts as written, but it is not read.
 */
function bms_markdown_attribute_value(string $attributes, string $name): string
{
    if (preg_match('/\b' . preg_quote($name, '/') . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|[^\s>]+)/i', $attributes, $match, PREG_UNMATCHED_AS_NULL) !== 1) {
        return '';
    }
    return html_entity_decode((string)($match[1] ?? $match[2] ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

/**
 * Inline Markdown placeholders are bracketed by this control character. It is
 * removed from authored text before rendering, so only core can produce it.
 */
function bms_markdown_placeholder_marker(): string
{
    return "\x1A";
}

/** Return a random per-render namespace for inline placeholder keys. */
function bms_markdown_placeholder_nonce(): string
{
    return bin2hex(random_bytes(12));
}

function bms_markdown_placeholder_key(string $nonce, int $index): string
{
    $marker = bms_markdown_placeholder_marker();
    return $marker . 'bmsph' . $nonce . 'n' . $index . $marker;
}

/** True when a value that will become a URL or attribute holds a placeholder. */
function bms_markdown_contains_placeholder(string $value): bool
{
    return str_contains($value, bms_markdown_placeholder_marker());
}

/**
 * Raw <img> tags in inline text become images, each held as a placeholder.
 * An <img> tag written where a link's or an image's address goes, in angle
 * brackets, as in [Logo](<img/logo.png>), is that address, whatever it
 * starts with: it is left as text for the image and link rules, and
 * bms_markdown_normalize_raw_images_left() reads it as a tag where neither
 * takes it. That place is "](", white space if any, the tag on one line
 * without "<" inside it, then a title or white space if any, and ")".
 */
function bms_markdown_normalize_raw_images(string $text, array &$placeholders, string $nonce = ''): string
{
    if ($nonce === '') {
        $nonce = bms_markdown_placeholder_nonce();
    }
    return preg_replace_callback(bms_markdown_raw_image_pattern(), static function (array $matches) use (&$placeholders, $nonce): string {
        if (($matches[1] ?? '') !== '') {
            return (string)$matches[0];
        }
        return bms_markdown_raw_image((string)$matches[0], (string)($matches[2] ?? ''), $placeholders, $nonce);
    }, $text) ?? $text;
}

/**
 * The pattern bms_markdown_normalize_raw_images() finds raw <img> tags
 * with: group 1 is the "](" of an address's place before one, and group 2
 * its attributes.
 */
function bms_markdown_raw_image_pattern(): string
{
    return '#(\]\([ \t\x0B\0]*+(?=<[^<>\r\n]*+>(?:\s+"[^"]*"|[ \t\x0B\0]*+)\)))?<img\b([^>]*)>#i';
}

/**
 * The <img> tags bms_markdown_normalize_raw_images() left in an address's
 * place that no image or link took as its address, in the text the inline
 * rules escaped: each is read as a tag, as anywhere else. The tags are found
 * as that function finds them, so a tag it read is never read again; one it
 * left unchanged, read again, is left unchanged again.
 */
function bms_markdown_normalize_raw_images_left(string $text, array &$placeholders, string $nonce): string
{
    if (stripos($text, '&lt;img') === false) {
        return $text;
    }
    return preg_replace_callback('/(\]\([ \t\x0B\0]*+)?&lt;img\b(?:[^&]++|&(?!gt;))*+&gt;/i', static function (array $matches) use (&$placeholders, $nonce): string {
        $place = (string)($matches[1] ?? '');
        if ($place === '') {
            return (string)$matches[0];
        }
        $written = substr((string)$matches[0], strlen($place));
        $tag = htmlspecialchars_decode($written, ENT_NOQUOTES);
        $image = bms_markdown_raw_image($tag, substr($tag, 4, -1), $placeholders, $nonce);
        return $place . ($image === $tag ? $written : $image);
    }, $text) ?? $text;
}

/**
 * A raw <img> tag as an image placeholder, '' when it has no address, or
 * $tag itself when its attributes hold a placeholder.
 */
function bms_markdown_raw_image(string $tag, string $attributes, array &$placeholders, string $nonce): string
{
    $src = bms_markdown_raw_image_source($attributes);
    if ($src === null) {
        // A placeholder inside raw image attributes is left as text.
        return $tag;
    }
    if ($src === '') {
        return '';
    }
    $attributes = bms_markdown_one_line($attributes);
    $alt = bms_markdown_attribute_value($attributes, 'alt');
    $title = bms_markdown_attribute_value($attributes, 'title');
    $key = bms_markdown_placeholder_key($nonce, count($placeholders));
    $placeholders[$key] = bms_markdown_image_html($src, $alt !== '' ? $alt : 'Imported image', $title);
    return $key;
}

/**
 * The address of a raw <img> tag, from its attributes: '' when it has none,
 * so bms_markdown_raw_image() removes the tag, or null when its attributes
 * hold a placeholder, so the tag is left as text.
 */
function bms_markdown_raw_image_source(string $attributes): ?string
{
    $attributes = bms_markdown_one_line($attributes);
    if (bms_markdown_contains_placeholder($attributes)) {
        return null;
    }
    return bms_markdown_image_source_from_attributes($attributes);
}

/**
 * Inline text reaches the inline rules with a new line only where a
 * paragraph line ended in a line break, and with "\r" where a line join
 * falls inside an address in angle brackets (bms_markdown_paragraph_text()).
 * Where either falls inside a code span, an attribute, or a title, it reads
 * as a space there, as every line join once did.
 */
function bms_markdown_one_line(string $value): string
{
    return str_replace(["\n", "\r"], ' ', $value);
}

/**
 * The pattern of a link's or an image's address, as CommonMark reads one: no
 * white space, and parentheses only in balanced pairs, nested up to 32 deep,
 * so [Foo](https://example.com/Foo_(bar)) links the whole address. The other
 * characters are read in possessive runs, so an address of any length takes
 * one step per pair of parentheses. The editor builds the same pattern
 * (MD_ADDRESS in assets/editor.js).
 */
function bms_markdown_address_pattern(): string
{
    static $pattern = '';
    if ($pattern === '') {
        $inside = '[^\s()]*+';
        for ($depth = 1; $depth < 32; $depth++) {
            $inside = '[^\s()]*+(?:\(' . $inside . '\)[^\s()]*+)*+';
        }
        // The look-ahead keeps an empty address, as in [text](), from matching.
        $pattern = '(?=[^\s)])[^\s()]*+(?:\(' . $inside . '\)[^\s()]*+)*+';
    }
    return $pattern;
}

/**
 * The pattern of a link's or an image's address written in angle brackets,
 * as CommonMark reads [text](<address>): it can hold spaces and any
 * parentheses, but not "<", ">", or a new line, so it is on one line. With
 * $escaped, it reads the text the inline rules escaped, where the brackets
 * are &lt; and &gt; and a paragraph's lines are joined there with "\r"
 * (bms_markdown_paragraph_text()). The editor reads the same (MD_ANGLE in
 * assets/editor.js), and so do imports.
 */
function bms_markdown_angle_pattern(bool $escaped = false): string
{
    return $escaped ? '&lt;(?:[^\r\n&]++|&amp;)*+&gt;' : '<[^<>\r\n]*+>';
}

/**
 * A link's or an image's address as written, without the angle brackets of
 * an address written in them (bms_markdown_angle_pattern()).
 */
function bms_markdown_angle_address(string $written, bool $escaped = false): string
{
    if (preg_match('/\A(?:' . bms_markdown_angle_pattern($escaped) . ')\z/', $written) !== 1) {
        return $written;
    }
    return $escaped ? substr($written, 4, -4) : substr($written, 1, -1);
}

/**
 * A link's or an image's address as href or src take it: without the angle
 * brackets of an address written in them and without spaces at its ends,
 * and with each space left in it written as %20, as CommonMark writes one in
 * angle brackets, and each tab as %09, which a browser would otherwise drop.
 * Without angle brackets, only an image's address can hold a space or a tab
 * (bms_inline_markdown()), and it is written alike. Media library matching
 * reads %20 as a space, so a library file is found as before.
 */
function bms_markdown_angle_url(string $written, bool $escaped = false): string
{
    return str_replace([' ', "\t"], ['%20', '%09'], trim(bms_markdown_angle_address($written, $escaped)));
}

/**
 * Inline text as written, from the text the inline rules escaped
 * (htmlspecialchars() with ENT_NOQUOTES): for a value that is escaped again
 * where it is used, such as an attribute, so it is escaped once.
 */
function bms_markdown_unescape(string $value): string
{
    return htmlspecialchars_decode($value, ENT_NOQUOTES);
}

/**
 * Rewrites the Markdown images and links of $body, reading them as the
 * public page does: an image inside a link's label, as in
 * [![alt](/media/photo.jpg)](https://example.com/), is an image, and the
 * link around it is a link whose label holds that image. Imports and
 * exports use it to find the media a body uses.
 *
 * $rewrite gets each image and each link in the order they are written, an
 * image inside a label before its link, as an array:
 * - image: true for an image, false for a link;
 * - whole: the image or link as written, with the images in a link's label
 *   as $rewrite left them;
 * - label: an image's alt text, or a link's label with its images as
 *   $rewrite left them. A label that held only images and was left empty is
 *   their alt text, or the link's address when they have none, so a link
 *   keeps a label;
 * - url: the address as written, without the angle brackets of an address
 *   written in them (bms_markdown_angle_address());
 * - href: the address as the public page writes it in href or src, and as
 *   an image is fetched from it (bms_markdown_angle_url()): each space is
 *   written as %20, and each tab as %09;
 * - title: the title as written with the space before it, or '';
 * - images: for a link, the images in its label as $rewrite left them,
 *   those it removed left out.
 * It returns the text to put in its place, or null to keep it.
 *
 * An address in angle brackets, or with balanced parentheses, is read as
 * the public page reads it (bms_markdown_angle_pattern(),
 * bms_markdown_address_pattern()); $url is the pattern of any other
 * address, [^)\s]+ by default.
 */
function bms_markdown_rewrite_references(string $body, callable $rewrite, string $url = '[^)\s]+'): string
{
    $url = bms_markdown_angle_pattern() . '|' . bms_markdown_address_pattern() . '|' . $url;
    $title = '((?:\s+"[^"]*")?)';
    // Alt text and a link's label stay in their paragraph, as on the public
    // page: they never run across a blank line. Text is read in possessive
    // runs, and each step is kept once taken, so a label of any length takes
    // no stack (a stray "[" in a long text).
    $line = '\n(?![ \t\r\x00\x0B]*\n)';
    $alt = '(?:[^\]\n]++|' . $line . ')*+';
    $image = '!\[(' . $alt . ')\]\((' . $url . ')' . $title . '\)';
    // A link's label holds whole images, and text that is not a "]" and does
    // not start one, so an image is never read as a link's label and address.
    $label = '((?:[^\]!\n]++|' . $line . '|!(?!\[)|!\[' . $alt . '\]\((?:' . $url . ')(?:\s+"[^"]*")?\))*+)';
    $images = static function (string $text) use ($image, $rewrite): array {
        $kept = [];
        $alts = [];
        $text = preg_replace_callback('/' . $image . '/', static function (array $m) use ($rewrite, &$kept, &$alts): string {
            $alts[] = trim((string)$m[1]);
            $result = $rewrite(['image' => true, 'whole' => (string)$m[0], 'label' => (string)$m[1], 'url' => bms_markdown_angle_address((string)$m[2]), 'href' => bms_markdown_angle_url((string)$m[2]), 'title' => (string)$m[3], 'images' => []]);
            $result = $result ?? (string)$m[0];
            if ($result !== '') {
                $kept[] = $result;
            }
            return $result;
        }, $text) ?? $text;
        return [$text, $kept, $alts];
    };
    return preg_replace_callback('/' . $image . '|\[' . $label . '\]\((' . $url . ')' . $title . '\)/', static function (array $m) use ($rewrite, $images): string {
        if (str_starts_with((string)$m[0], '!')) {
            return $images((string)$m[0])[0];
        }
        [$written, $address, $titlePart] = [(string)$m[4], (string)$m[5], (string)($m[6] ?? '')];
        [$text, $kept, $alts] = $images($written);
        if (trim($text) === '' && trim($written) !== '') {
            $named = trim(implode(' ', array_filter($alts, static fn(string $alt): bool => $alt !== '')));
            $text = str_replace(["\r", "\n", '[', ']'], [' ', ' ', '', ''], $named !== '' ? $named : bms_markdown_angle_address($address));
        }
        $whole = '[' . $text . '](' . $address . $titlePart . ')';
        return $rewrite(['image' => false, 'whole' => $whole, 'label' => $text, 'url' => bms_markdown_angle_address($address), 'href' => bms_markdown_angle_url($address), 'title' => $titlePart, 'images' => $kept]) ?? $whole;
    }, $body) ?? $body;
}

/**
 * The Markdown images and links of $body, in the order they are written, as
 * bms_markdown_rewrite_references() reads them.
 *
 * @return list<array{image:bool,whole:string,label:string,url:string,href:string,title:string,images:list<string>}>
 */
function bms_markdown_references(string $body, string $url = '[^)\s]+'): array
{
    $references = [];
    bms_markdown_rewrite_references($body, static function (array $reference) use (&$references): ?string {
        $references[] = $reference;
        return null;
    }, $url);
    return $references;
}

/**
 * The patterns bms_inline_markdown() reads inline text with, in the order
 * it reads them: code spans in the text as written, and then, in the text
 * it escaped, images and links. Each of images and links has two: the
 * second is read where PCRE gives up on the first, and the text is kept as
 * it is where PCRE gives up on both. bms_markdown_link_destinations() reads
 * with the same patterns.
 *
 * @return array{code: string, image: array{0: string, 1: string}, link: array{0: string, 1: string}}
 */
function bms_markdown_inline_patterns(): array
{
    static $patterns = null;
    if ($patterns === null) {
        $angle = bms_markdown_angle_pattern(true);
        $address = bms_markdown_address_pattern();
        $patterns = [
            'code' => '/`([^`]+)`/',
            'image' => [
                '/!\[([^\]]*)\]\((' . $angle . '|' . $address . '|[^\r\n)]+?)(?:\s+"([^"]*)")?\)/',
                '/!\[([^\]]*)\]\((' . $angle . '|[^\r\n)]+?)(?:\s+"([^"]*)")?\)/',
            ],
            'link' => [
                '/\[([^\]]+)\]\((' . $angle . '|' . $address . '|[^\s)]+)(?:\s+"([^"]*)")?\)/',
                '/\[([^\]]+)\]\((' . $angle . '|[^\s)]+)(?:\s+"([^"]*)")?\)/',
            ],
        ];
    }
    return $patterns;
}

/**
 * Whether an image the image pattern found is an image: placeholders are
 * never accepted inside an image's address, alt text, or title, so one that
 * holds one stays text.
 */
function bms_markdown_image_taken(array $match): bool
{
    return !bms_markdown_contains_placeholder((string)$match[0]);
}

/**
 * Whether a link the link pattern found is a link: placeholders are never
 * accepted inside a link's address or title, so one that holds one stays
 * text. The label may hold one, because it is element content, not an
 * attribute.
 */
function bms_markdown_link_taken(array $match): bool
{
    return !bms_markdown_contains_placeholder((string)$match[2]) && !bms_markdown_contains_placeholder((string)($match[3] ?? ''));
}

function bms_inline_markdown(string $text): string
{
    // Placeholder keys use a random per-call namespace and a marker character
    // that authored text cannot contain, so text can never spell a key.
    $marker = bms_markdown_placeholder_marker();
    $text = str_replace($marker, '', $text);
    $nonce = bms_markdown_placeholder_nonce();
    $placeholders = [];
    $patterns = bms_markdown_inline_patterns();
    $text = preg_replace_callback($patterns['code'], function ($m) use (&$placeholders, $nonce) {
        $key = bms_markdown_placeholder_key($nonce, count($placeholders));
        $placeholders[$key] = '<code>' . htmlspecialchars(bms_markdown_one_line($m[1]), ENT_QUOTES, 'UTF-8') . '</code>';
        return $key;
    }, $text) ?? $text;

    $text = bms_markdown_normalize_raw_images($text, $placeholders, $nonce);

    $text = htmlspecialchars($text, ENT_NOQUOTES, 'UTF-8');

    // An address may hold balanced parentheses. Where they do not balance,
    // the address ends at its first ")", the reading kept from before. Should
    // PCRE give up on an address, that reading is used for the whole text.
    // An address in angle brackets may hold spaces and any parentheses. An
    // image's address may hold spaces without them too. Each space is written
    // as %20, and each tab as %09 (bms_markdown_angle_url()).
    $renderImage = function ($m) use (&$placeholders, $nonce) {
        if (!bms_markdown_image_taken($m)) {
            return (string)$m[0];
        }
        $written = trim((string)$m[2]);
        $src = bms_markdown_angle_url($written, true);
        $key = bms_markdown_placeholder_key($nonce, count($placeholders));
        // The alt text and title were escaped with the rest of the text, and
        // are escaped again as attributes: the first escaping is undone, so
        // each shows as written.
        $placeholders[$key] = bms_markdown_image_html($src, bms_markdown_unescape(bms_markdown_one_line((string)$m[1])), isset($m[3]) ? bms_markdown_unescape(bms_markdown_one_line((string)$m[3])) : '');
        return $key;
    };
    $text = preg_replace_callback($patterns['image'][0], $renderImage, $text)
        ?? preg_replace_callback($patterns['image'][1], $renderImage, $text)
        ?? $text;

    // Links and media links are stored as placeholders too, so emphasis never
    // reaches an address or a title. Emphasis applies to the label alone,
    // before the code spans and images inside it are filled in.
    $renderLink = function ($m) use (&$placeholders, $nonce) {
        if (!bms_markdown_link_taken($m)) {
            return (string)$m[0];
        }
        $label = bms_media_label_text((string)$m[1]);
        $href = bms_clean_url(htmlspecialchars_decode(bms_markdown_angle_url((string)$m[2], true), ENT_QUOTES));
        $type = bms_media_type_from_url($href);
        if ($type === 'audio') {
            $html = '<audio controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></audio>';
        } elseif ($type === 'video') {
            $html = '<video controls preload="metadata" src="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"></video>';
        } else {
            $title = isset($m[3]) ? ' title="' . htmlspecialchars(bms_markdown_unescape(bms_markdown_one_line($m[3])), ENT_QUOTES, 'UTF-8') . '"' : '';
            $html = '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"' . $title . '>' . strtr(bms_markdown_emphasis($label), $placeholders) . '</a>';
        }
        $key = bms_markdown_placeholder_key($nonce, count($placeholders));
        $placeholders[$key] = $html;
        return $key;
    };
    $text = preg_replace_callback($patterns['link'][0], $renderLink, $text)
        ?? preg_replace_callback($patterns['link'][1], $renderLink, $text)
        ?? $text;

    // An <img> tag in an address's place that no image or link took.
    $text = bms_markdown_normalize_raw_images_left($text, $placeholders, $nonce);

    $text = bms_autolink_plain_urls($text, $placeholders, $nonce);

    $text = bms_markdown_emphasis($text);

    // A new line is left only where a paragraph line ended in a line break,
    // and "\r" only where a line join fell inside the angle brackets of an
    // address that was not read: there it is a space.
    $text = str_replace(["\n", "\r"], ["<br>\n", ' '], $text);

    // One pass: a substituted value is never searched for further keys.
    $text = strtr($text, $placeholders);

    return str_replace($marker, '', $text);
}

/** Bold and italic, in both spellings, over escaped inline text. */
function bms_markdown_emphasis(string $text): string
{
    $text = preg_replace('/\*\*([^*]+)\*\*/', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/__([^_]+)__/', '<strong>$1</strong>', $text) ?? $text;
    $text = preg_replace('/(?<!\*)\*([^*]+)\*(?!\*)/', '<em>$1</em>', $text) ?? $text;
    return preg_replace('/(?<!_)_([^_]+)_(?!_)/', '<em>$1</em>', $text) ?? $text;
}

function bms_clean_url(string $url): string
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

    // A phone number opens the visitor's phone app. Checked before
    // parse_url(), which reads a short number such as tel:911 as a host
    // and a port.
    if (preg_match('/^tel:/i', $url) === 1) {
        return $url;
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

/**
 * The id a heading had before Work 65G, from its text as written: the text
 * without its tags, lowercased, with each run of characters other than A-Z,
 * a-z, and 0-9 one "-", and no "-" at either end; "section" when nothing is
 * left. A link's address and title are part of it, and a tag between two
 * words joins them. bms_heading_ids() gives a heading's ids now.
 */
function bms_heading_id(string $text): string
{
    $text = strip_tags($text);
    $text = preg_replace('/[^A-Za-z0-9]+/', '-', $text) ?? $text;
    return strtolower(trim($text, '-')) ?: 'section';
}

/**
 * The ids of a heading, from its text as written: [id, old id or null].
 *
 * The id is made as bms_heading_id() makes it, from the text with each
 * link written as its label alone, in its square brackets, without its
 * address and title, and with each tag read as a space, so the words on its
 * two sides stay apart: "See [the guide](https://example.com/guide) below"
 * gets see-the-guide-below, and "Foo<br>Bar" foo-bar. Where that differs
 * from the id bms_heading_id() gives, which the heading had before, that
 * one is its old id; otherwise the old id is null.
 *
 * Links are read as bms_inline_markdown() reads them
 * (bms_markdown_link_destinations()). Tags are what strip_tags() removes: a
 * space goes before each run of "<" after the first character and after
 * each run of ">", and strip_tags() keeps such a space where it removes a
 * tag, and keeps every other character as it did. A space beside a "<" or
 * a ">" that stays text does not change the id.
 *
 * @return array{0: string, 1: ?string}
 */
function bms_heading_ids(string $text): array
{
    $old = bms_heading_id($text);
    // Without a "[" there is no link, and without a "<" no tag.
    if (strpbrk($text, '[<') === false) {
        return [$old, null];
    }
    $kept = '';
    $at = 0;
    foreach (bms_markdown_link_destinations($text) as [$start, $length]) {
        $kept .= substr($text, $at, $start - $at);
        $at = $start + $length;
    }
    $kept .= substr($text, $at);
    $spaced = preg_replace(['/(?<=.)(?<!<)</s', '/>(?!>)/'], [' <', '> '], $kept) ?? $kept;
    $id = bms_heading_id($spaced);
    return [$id, $id === $old ? null : $old];
}

/**
 * Where the links of inline text are, as bms_inline_markdown() reads them:
 * for each link, in order, the offset in $text of the "(" after its label,
 * and the length from there to its ")", its address and title between them.
 *
 * It takes the steps bms_inline_markdown() takes before it reads links,
 * with the same patterns and the same choices: the placeholder marker is
 * removed, code spans and raw <img> tags are held as placeholders, the text
 * is escaped, and images are held as placeholders. Beside the text it
 * reads, it keeps the offset in $text that each byte came from, so each
 * link it reads is found where it is written.
 *
 * @return list<array{0: int, 1: int}>
 */
function bms_markdown_link_destinations(string $text): array
{
    $marker = bms_markdown_placeholder_marker();
    $read = str_replace($marker, '', $text);
    $from = [];
    for ($i = 0, $length = strlen($text); $i < $length; $i++) {
        if ($text[$i] !== $marker) {
            $from[] = $i;
        }
    }
    // Placeholders as bms_inline_markdown() makes them, of the same length,
    // so the patterns read the same text.
    $nonce = bms_markdown_placeholder_nonce();
    $count = 0;
    $hold = static function () use ($nonce, &$count): string {
        return bms_markdown_placeholder_key($nonce, $count++);
    };
    $patterns = bms_markdown_inline_patterns();

    [$read, $from] = bms_markdown_mapped_replace([$patterns['code']], static fn(array $m): string => $hold(), $read, $from);
    [$read, $from] = bms_markdown_mapped_replace([bms_markdown_raw_image_pattern()], static function (array $m) use ($hold): string {
        if (($m[1] ?? '') !== '') {
            return $m[0];
        }
        $src = bms_markdown_raw_image_source($m[2] ?? '');
        return $src === null ? $m[0] : ($src === '' ? '' : $hold());
    }, $read, $from);

    $escaped = htmlspecialchars($read, ENT_NOQUOTES, 'UTF-8');
    $escapedFrom = [];
    for ($i = 0, $length = strlen($read); $i < $length; $i++) {
        array_push($escapedFrom, ...array_fill(0, ['&' => 5, '<' => 4, '>' => 4][$read[$i]] ?? 1, $from[$i]));
    }
    if (strlen($escaped) !== count($escapedFrom)) {
        // Text that is not UTF-8 escapes to '', which holds no link.
        return [];
    }

    [$read, $from] = bms_markdown_mapped_replace($patterns['image'], static fn(array $m): string => bms_markdown_image_taken($m) ? $hold() : $m[0], $escaped, $escapedFrom);
    $links = [];
    foreach (bms_markdown_mapped_replace($patterns['link'], static fn(array $m): string => bms_markdown_link_taken($m) ? $hold() : $m[0], $read, $from)[2] as $taken) {
        // The "(" follows "[", the label, and "]"; the ")" ends the match.
        $open = $taken[1][1] + strlen($taken[1][0]) + 1;
        $close = $taken[0][1] + strlen($taken[0][0]) - 1;
        $links[] = [$from[$open], $from[$close] - $from[$open] + 1];
    }
    return $links;
}

/**
 * preg_replace_callback() with the first of $patterns PCRE does not give up
 * on, as bms_inline_markdown() calls it, over $read, where $from holds the
 * offset in the written text of each byte of $read. $replace gets the
 * groups of each match, as preg_replace_callback() gives them, and returns
 * its replacement. Returns the new text, the offset of each of its bytes,
 * where the bytes of a replacement take the offset of the start of their
 * match, and each match replaced, with the offset of each group. Where PCRE
 * gives up on every pattern, the text is kept as it is.
 *
 * @param list<string> $patterns
 * @param list<int> $from
 * @return array{0: string, 1: list<int>, 2: list<array<int|string, array{0: string, 1: int}>>}
 */
function bms_markdown_mapped_replace(array $patterns, callable $replace, string $read, array $from): array
{
    foreach ($patterns as $pattern) {
        $edits = [];
        $result = preg_replace_callback($pattern, static function (array $m) use ($replace, &$edits): string {
            $replacement = $replace(array_map(static fn(array $group): string => $group[0], $m));
            if ($replacement !== $m[0][0]) {
                $edits[] = [$m, $replacement];
            }
            return $replacement;
        }, $read, -1, $count, PREG_OFFSET_CAPTURE);
        if ($result === null) {
            continue;
        }
        $map = [];
        $at = 0;
        foreach ($edits as [$m, $replacement]) {
            [$whole, $offset] = $m[0];
            array_push($map, ...array_slice($from, $at, $offset - $at));
            if ($replacement !== '') {
                array_push($map, ...array_fill(0, strlen($replacement), $from[$offset]));
            }
            $at = $offset + strlen($whole);
        }
        array_push($map, ...array_slice($from, $at));
        return [$result, $map, array_map(static fn(array $edit): array => $edit[0], $edits)];
    }
    return [$read, $from, []];
}

function bms_is_table_start(array $lines, int $i): bool
{
    if (!isset($lines[$i + 1])) {
        return false;
    }
    return str_contains($lines[$i], '|') && preg_match('/^\s*\|?\s*:?-{3,}:?\s*(\|\s*:?-{3,}:?\s*)+\|?\s*$/', $lines[$i + 1]);
}

function bms_parse_table(array $lines, int $i): array
{
    $headers = bms_split_table_row($lines[$i]);
    $i += 2;
    $rows = [];
    $count = count($lines);
    while ($i < $count && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
        $rows[] = bms_split_table_row($lines[$i]);
        $i++;
    }

    $html = '<div class="markdown-table-wrap"><table><thead><tr>';
    foreach ($headers as $header) {
        $html .= '<th>' . bms_inline_markdown(trim($header)) . '</th>';
    }
    $html .= '</tr></thead><tbody>';
    foreach ($rows as $row) {
        $html .= '<tr>';
        foreach ($headers as $index => $_) {
            $cell = $row[$index] ?? '';
            $html .= '<td>' . bms_inline_markdown(trim($cell)) . '</td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody></table></div>';

    return [$html, $i];
}

function bms_split_table_row(string $line): array
{
    $line = trim($line);
    $line = trim($line, '|');
    return array_map('trim', explode('|', $line));
}
