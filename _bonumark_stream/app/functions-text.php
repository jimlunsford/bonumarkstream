<?php

/**
 * Text: plain text from HTML, the HTML Site Identity allows, lengths and
 * case of UTF-8 text, usernames and slugs. functions.php loads this file.
 */

require_once __DIR__ . '/functions.php';

/**
 * The HTML elements whose text stays apart from the text beside it when
 * tags are taken out: blocks, list items, table cells, and line breaks, as
 * alternatives in a regular expression.
 */
const BMS_HTML_BLOCK_TAGS = 'address|article|aside|blockquote|br|caption|dd|details|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul';

/**
 * HTML with a space between the text of two blocks, list items, table
 * cells, or lines, so that strip_tags() cannot run them together:
 * "<li>a</li><li>b</li>" gives "a b", not "ab". A space is added only
 * after a run of tags that begins or ends one of them and has text on
 * both sides; inline tags such as <strong> and <a> get none. $blocks names
 * the tags that count, as alternatives in a regular expression.
 */
function bms_html_block_spaces(string $html, string $blocks = BMS_HTML_BLOCK_TAGS): string
{
    if (!str_contains($html, '<')) {
        return $html;
    }
    $result = preg_replace_callback('#(?:<[^<>]*>)+#', static function (array $match) use ($html, $blocks): string {
        [$tags, $at] = $match[0];
        $after = $at + strlen($tags);
        if ($at === 0 || $after >= strlen($html) || str_contains(" \t\n\r\f\v", $html[$at - 1]) || str_contains(" \t\n\r\f\v", $html[$after])) {
            return $tags;
        }
        $block = preg_match('#<\s*/?\s*(?:' . $blocks . ')\b#i', $tags) === 1;
        return $block ? $tags . ' ' : $tags;
    }, $html, flags: PREG_OFFSET_CAPTURE);
    return $result ?? $html;
}

/**
 * $html without its tags and comments, as strip_tags() gives it, except
 * that a "<" that begins no tag stays, with the text after it. strip_tags()
 * reads "<3 this" in "I <3 this", or "<b then" with no ">" after it, as a
 * tag that runs to the next ">" or to the end. Here a tag is "<" and a
 * letter, or "</" and a letter, up to the next ">" outside quotes; a
 * comment runs from "<!--" to "-->", and "<!" or "<?" to the next ">".
 */
function bms_html_strip_tags(string $html): string
{
    if (!str_contains($html, '<')) {
        return $html;
    }
    $text = preg_replace('#<!--.*?-->|<[!?][^<>]*>|</?[A-Za-z](?:[^<>"\']|"[^"]*"|\'[^\']*\')*>#s', '', $html);
    return $text ?? strip_tags($html);
}

/**
 * $text with $clean applied to all but its code spans, whose text is then
 * put back as written, without the backticks: tags, entities, and Markdown
 * marks in a code span stay, as the public page shows them, so
 * "Use `<div>` here" keeps "<div>". A code span runs from a backtick to the
 * next, as bms_inline_markdown() reads it.
 */
function bms_text_keep_code_spans(string $text, callable $clean): string
{
    if (!str_contains($text, '`')) {
        return $clean($text);
    }
    // Two private-use characters mark each span's place. Authored text
    // loses them first, so it cannot spell a mark.
    $text = str_replace(["\u{E000}", "\u{E001}"], '', $text);
    $spans = [];
    $text = preg_replace_callback('/`([^`]+)`/', static function (array $match) use (&$spans): string {
        $mark = "\u{E000}" . count($spans) . "\u{E001}";
        $spans[$mark] = $match[1];
        return $mark;
    }, $text) ?? $text;
    return strtr($clean($text), $spans);
}

/**
 * $text as one line of plain text: tags out, entities decoded, white space
 * collapsed. A "<" that begins no tag stays, with the text after it, so a
 * site name or tagline such as "I <3 this" reads in full.
 */
function bms_plain_text(string $text): string
{
    $text = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * The text between the links of a tagline or footer, as bms_plain_text()
 * reads it, with the white space at its ends kept.
 */
function bms_site_identity_text_segment(string $text): string
{
    $text = html_entity_decode(bms_html_strip_tags(bms_html_block_spaces($text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return $text;
}

function bms_site_identity_allowed_link_url(string $url): string
{
    $url = trim(html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    if ($url === '') {
        return '';
    }

    if (str_starts_with($url, '/')) {
        return preg_match('#^/[A-Za-z0-9._~!$&\'()*+,;=:@%/-]*(?:\?[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*)?(?:\#[A-Za-z0-9._~!$&\'()*+,;=:@%/?-]*)?$#', $url) === 1 ? $url : '';
    }

    $parts = parse_url($url);
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, ['http', 'https'], true)) {
        return '';
    }

    return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
}

function bms_site_identity_anchor_attributes(string $rawAttributes): array
{
    $attributes = [];
    // A value in single quotes or in none is read as one in double quotes is:
    // PREG_UNMATCHED_AS_NULL leaves the groups that didn't match null, so ??
    // goes on to the one that did.
    if (preg_match_all('/([a-zA-Z][a-zA-Z0-9:-]*)\s*=\s*("([^"]*)"|\'([^\']*)\'|([^\s>]+))/', $rawAttributes, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL) !== false) {
        foreach ($matches as $match) {
            $name = strtolower((string)$match[1]);
            $value = (string)($match[3] ?? $match[4] ?? $match[5] ?? '');
            $attributes[$name] = html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    return $attributes;
}

function bms_sanitize_site_identity_html(string $html): string
{
    $html = trim($html);
    if ($html === '') {
        return '';
    }

    $output = '';
    $offset = 0;
    $pattern = '/<a\s+([^>]*)>(.*?)<\/a>/is';
    if (preg_match_all($pattern, $html, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER) === false) {
        return htmlspecialchars(bms_plain_text($html), ENT_QUOTES, 'UTF-8');
    }

    foreach ($matches as $match) {
        $start = (int)$match[0][1];
        $length = strlen((string)$match[0][0]);
        $before = substr($html, $offset, $start - $offset);
        $output .= htmlspecialchars(bms_site_identity_text_segment($before), ENT_QUOTES, 'UTF-8');

        $attributes = bms_site_identity_anchor_attributes((string)$match[1][0]);
        $href = bms_site_identity_allowed_link_url((string)($attributes['href'] ?? ''));
        $label = bms_plain_text((string)$match[2][0]);
        if ($href !== '' && $label !== '') {
            $title = bms_plain_text((string)($attributes['title'] ?? ''));
            $target = (string)($attributes['target'] ?? '');
            $target = in_array($target, ['_blank', '_self'], true) ? $target : '';
            $rel = bms_plain_text((string)($attributes['rel'] ?? ''));
            $relParts = preg_split('/\s+/', strtolower($rel), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            if ($target === '_blank') {
                $relParts = array_merge($relParts, ['noopener', 'noreferrer']);
            }
            $relParts = array_values(array_unique(array_filter($relParts, static fn($part) => preg_match('/^[a-z0-9_-]+$/', $part) === 1)));

            $output .= '<a href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '"';
            if ($title !== '') {
                $output .= ' title="' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '"';
            }
            if ($target !== '') {
                $output .= ' target="' . htmlspecialchars($target, ENT_QUOTES, 'UTF-8') . '"';
            }
            if ($relParts) {
                $output .= ' rel="' . htmlspecialchars(implode(' ', $relParts), ENT_QUOTES, 'UTF-8') . '"';
            }
            $output .= '>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</a>';
        } else {
            $output .= htmlspecialchars($label !== '' ? $label : bms_plain_text((string)$match[0][0]), ENT_QUOTES, 'UTF-8');
        }
        $offset = $start + $length;
    }

    $remaining = substr($html, $offset);
    $output .= htmlspecialchars(bms_site_identity_text_segment($remaining), ENT_QUOTES, 'UTF-8');
    $output = preg_replace('/\s+/', ' ', $output) ?? $output;
    return trim($output);
}

/**
 * A tagline or footer text as its field shows it: $stored, which is HTML
 * (bms_sanitize_site_identity_html()), with & and quotation marks as they
 * were typed. Where saving that would store something else, as with a typed
 * "&lt;", it is shown as it is stored.
 */
function bms_site_identity_field_text(string $stored): string
{
    $shown = (string)preg_replace_callback('/<[^>]*>|&(?:amp|quot|#0?39);/', static fn(array $part): string => $part[0][0] === '<' ? $part[0] : html_entity_decode($part[0], ENT_QUOTES | ENT_HTML5, 'UTF-8'), $stored);
    return bms_sanitize_site_identity_html($shown) === bms_sanitize_site_identity_html($stored) ? $shown : $stored;
}

function bms_site_identity_plain_text(string $html): string
{
    return bms_plain_text($html);
}

/**
 * $html with the first $limit matches of $pattern replaced by $text, taken
 * as it is. preg_replace() reads $0, $1, \1 and the like in a replacement as
 * parts of the match, so a page title such as "Save $10" lost its "$10";
 * here every character of $text stays text.
 */
function bms_html_replace_text(string $pattern, string $text, string $html, int $limit = 1): string
{
    return preg_replace_callback($pattern, static fn(): string => $text, $html, $limit) ?? $html;
}

function bms_text_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : count(preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

function bms_text_substr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return $length === null
            ? (string)mb_substr($value, $start, null, 'UTF-8')
            : (string)mb_substr($value, $start, $length, 'UTF-8');
    }
    $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return implode('', array_slice($characters, $start, $length));
}

/**
 * The start of the UTF-8 text $value that is at most $bytes bytes long and
 * ends at a character boundary: a character the cut would split is left
 * out whole. $value is returned as it is when it is no longer than that.
 */
function bms_text_cut_bytes(string $value, int $bytes): string
{
    $bytes = max(0, $bytes);
    if (strlen($value) <= $bytes) {
        return $value;
    }
    if (function_exists('mb_strcut')) {
        return (string)mb_strcut($value, 0, $bytes, 'UTF-8');
    }
    $cut = substr($value, 0, $bytes);
    // The bytes after the cut's last lead byte: when they are fewer than the
    // character it starts needs, that character is left out.
    $start = strlen($cut);
    while ($start > 0 && (ord($cut[$start - 1]) & 0xC0) === 0x80) {
        $start--;
    }
    if ($start === 0) {
        return $cut;
    }
    $lead = ord($cut[$start - 1]);
    $length = $lead >= 0xF0 ? 4 : ($lead >= 0xE0 ? 3 : ($lead >= 0xC0 ? 2 : 1));
    return strlen($cut) - ($start - 1) < $length ? substr($cut, 0, $start - 1) : $cut;
}

function bms_text_lower(string $value): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);
}

/**
 * A display name in one line, as it is saved and shown: each control
 * character, line separator (U+2028) and paragraph separator (U+2029)
 * becomes a space, each run of spaces one space, and the spaces at either
 * end are removed. Bytes that are not UTF-8 become question marks first.
 *
 * Characters that turn the direction text runs in (U+061C, U+200E, U+200F,
 * U+202A to U+202E, U+2066 to U+2069) and characters with no shape (U+00AD,
 * U+200B, U+2060 to U+2064, U+FEFF) are taken out. The joiners (U+200C,
 * U+200D), variation selectors and tag characters stay: some scripts and
 * emoji need them.
 */
function bms_normalize_display_name(string $name): string
{
    if (function_exists('mb_check_encoding') && !mb_check_encoding($name, 'UTF-8')) {
        $name = (string)mb_scrub($name, 'UTF-8');
    }
    $name = (string)preg_replace('/[\x{061C}\x{200E}\x{200F}\x{202A}-\x{202E}\x{2066}-\x{2069}\x{00AD}\x{200B}\x{2060}-\x{2064}\x{FEFF}]/u', '', $name);
    $name = preg_replace('/[\p{Cc}\x{2028}\x{2029}]/u', ' ', $name) ?? (string)preg_replace('/[\x00-\x1F\x7F]/', ' ', $name);
    return trim((string)preg_replace('/ {2,}/', ' ', $name));
}

/**
 * The display name $name gives (bms_normalize_display_name()). A
 * RuntimeException says why when it has nothing to see, or is longer than
 * the 120 characters an account's display name holds. A name of only spaces,
 * joiners, selectors, fillers or blanks has nothing to see. Registration,
 * Admin's account screens and the profile save each check a name with it.
 */
function bms_display_name_from_input(string $name): string
{
    $name = bms_normalize_display_name($name);
    // What is left to see, without spaces, joiners, variation selectors,
    // tag characters, Hangul fillers, the blank Braille pattern and other
    // characters that draw nothing.
    $seen = (string)preg_replace('/[\p{Z}\x{034F}\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200C}\x{200D}\x{2065}\x{206A}-\x{206F}\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FFA0}\x{FFF0}-\x{FFFB}\x{13430}-\x{13440}\x{16FE4}\x{1BCA0}-\x{1BCA3}\x{1D159}\x{1D173}-\x{1D17A}\x{E0000}-\x{E0FFF}]/u', '', $name);
    if ($name === '' || $seen === '') {
        throw new RuntimeException('Display name cannot be empty.');
    }
    if (bms_text_length($name) > 120) {
        throw new RuntimeException('Display name is too long. Keep it under 120 characters.');
    }
    return $name;
}

function bms_normalize_username(string $username): string
{
    $username = strtolower(trim($username));
    $username = preg_replace('/[^a-z0-9._-]+/', '-', $username) ?? '';
    $username = trim($username, '.-_');
    return $username !== '' ? substr($username, 0, 64) : 'admin';
}

/**
 * $text in lowercase, each run of characters other than a-z and 0-9 made one
 * hyphen, with no hyphen at either end. It can be ''.
 */
function bms_slug_text(string $text): string
{
    return trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(trim($text))) ?? '', '-');
}

/** A slug for $text: bms_slug_text(), or untitled-<date>-<time> when that is ''. */
function bms_slugify(string $text): string
{
    $text = bms_slug_text($text);
    return $text !== '' ? $text : 'untitled-' . date('Ymd-His');
}

/**
 * The slug the row of the Stream Post with the id $postId holds in Trash:
 * its own with a mark after it that no slug can hold, and the id. So the
 * post leaves its address to others, and two posts in Trash can have had the
 * same one. Its Trash record keeps the real slug, which Restore gives back.
 */
function bms_slug_in_trash(string $slug, int $postId): string
{
    $mark = '~trash~' . $postId;
    return substr(bms_slug_before_trash($slug), 0, 190 - strlen($mark)) . $mark;
}

/** The slug of a post's row without the mark bms_slug_in_trash() gives it. */
function bms_slug_before_trash(string $slug): string
{
    return (string)preg_replace('/~trash~[0-9]+$/D', '', $slug);
}
