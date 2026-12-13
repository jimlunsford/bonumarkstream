<?php

/**
 * What Bonumark makes from a post's text: its title, its search engine title
 * and description, and its slug, kept unique. functions.php loads this
 * file.
 */

require_once __DIR__ . '/functions.php';

function bms_stream_clean_text_for_seo(string $text): string
{
    $text = preg_replace('/```.*?```/s', ' ', $text) ?? $text;
    $text = preg_replace('/~~~.*?~~~/s', ' ', $text) ?? $text;
    // The parentheses after a link's or an image's text are read as the
    // public page reads them, with their address and title, so an address
    // with parentheses, as in [Foo](https://example.com/Foo_(bar)), leaves
    // none of itself behind. Text the page does not read as a link or an
    // image is read to the first ")", as before, and so is all of it while
    // bms_stream_text_made_before_65d() runs.
    if (!empty($GLOBALS['bms_stream_text_before_65d'])) {
        $parentheses = '\([^\)]*\)';
    } else {
        require_once __DIR__ . '/markdown.php';
        $parentheses = '\((?:(?:' . bms_markdown_angle_pattern() . '|' . bms_markdown_address_pattern() . ')(?:\s+"[^"]*")?|[^\)]*+)\)';
    }
    // Code spans keep their text as written, as the public page shows it.
    $text = bms_text_keep_code_spans($text, static function (string $text) use ($parentheses): string {
        // Tags come out first: the Markdown marks below take out ">", and a
        // tag left without it would take the rest of the text with it.
        // Blocks, list items, and table cells keep their text apart, and a
        // "<" that begins no tag, as in "I <3 this", stays.
        $text = bms_html_strip_tags(bms_html_block_spaces($text));
        $text = preg_replace('/^\s{0,3}#{1,6}\s+/m', '', $text) ?? $text;
        $text = preg_replace('/!\[[^\]]*\]' . $parentheses . '/', ' ', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]' . $parentheses . '/', '$1', $text) ?? $text;
        $text = preg_replace('/^[\s>*_`#~\-+=|]+/m', ' ', $text) ?? $text;
        $text = preg_replace('/[`*_>#~|]+/', ' ', $text) ?? $text;
        return html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    });
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}

/**
 * What $make returns while bms_stream_clean_text_for_seo() reads the
 * parentheses after a link's or an image's text to the first ")", as the
 * text helpers did before Work 65D: the title or description a save made
 * then. From a post whose address held parentheses, it kept the rest of the
 * address, as in "Foo) is great.".
 */
function bms_stream_text_made_before_65d(callable $make): string
{
    $previous = !empty($GLOBALS['bms_stream_text_before_65d']);
    $GLOBALS['bms_stream_text_before_65d'] = true;
    try {
        return (string)$make();
    } finally {
        $GLOBALS['bms_stream_text_before_65d'] = $previous;
    }
}

/**
 * Whether $value is the text $make generates from a post, such as its meta
 * description, as the helpers make it now or made it before Work 65D
 * (bms_stream_text_made_before_65d()). A value a save made before is still
 * recognized as one the save made, so it is shown, and kept, as it is.
 */
function bms_stream_text_is_generated(string $value, callable $make): bool
{
    return $value === (string)$make() || $value === bms_stream_text_made_before_65d($make);
}

function bms_stream_first_heading_text(string $body): string
{
    if (preg_match('/^\s{0,3}#\s+(.+)$/m', $body, $match) !== 1) {
        return '';
    }

    return bms_stream_clean_text_for_seo((string)$match[1]);
}

function bms_stream_slug_candidate_from_text(string $text, int $maxWords = 10, int $maxLength = 72): string
{
    $text = bms_stream_clean_text_for_seo($text);
    if ($text === '') {
        return '';
    }

    $words = preg_split('/\s+/', $text) ?: [];
    $selected = [];
    foreach ($words as $word) {
        $word = trim((string)$word);
        if ($word === '') {
            continue;
        }

        $selected[] = $word;
        if (count($selected) >= $maxWords) {
            break;
        }
    }

    $candidate = bms_slugify(implode(' ', $selected));
    if ($candidate === '' || str_starts_with($candidate, 'untitled-')) {
        return '';
    }

    if (strlen($candidate) <= $maxLength) {
        return $candidate;
    }

    $candidate = substr($candidate, 0, $maxLength);
    $candidate = preg_replace('/-[^-]*$/', '', $candidate) ?: $candidate;
    return trim($candidate, '-');
}

function bms_stream_limit_text(string $text, int $limit, string $suffix = '…'): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    if ($text === '' || $limit < 1) {
        return '';
    }

    $length = bms_text_length($text);
    if ($length <= $limit) {
        return $text;
    }

    $cut = bms_text_substr($text, 0, max(0, $limit - bms_text_length($suffix)));
    $cut = preg_replace('/\s+\S*$/u', '', $cut) ?: $cut;
    return rtrim($cut, " \t\n\r\0\x0B.,;:!?") . $suffix;
}

function bms_stream_first_sentence(string $body): string
{
    $text = bms_stream_clean_text_for_seo($body);
    if ($text === '') {
        return '';
    }

    if (preg_match('/^(.{20,110}?[.!?])\s/u', $text, $match) === 1) {
        return trim($match[1]);
    }

    return bms_stream_limit_text($text, 90, '');
}

function bms_stream_generated_post_title(string $body, string $createdAt = '', string $featuredMedia = '', array $media = [], int $limit = 70): string
{
    $candidate = bms_stream_first_sentence($body);
    if ($candidate !== '') {
        $candidate = trim($candidate, " \t\n\r\0\x0B.,;:!?");
        return bms_stream_limit_text($candidate, $limit, '…');
    }

    $mediaName = trim((string)($media['original_filename'] ?? $media['filename'] ?? ''));
    if ($mediaName === '' && $featuredMedia !== '') {
        $mediaName = basename($featuredMedia);
    }
    if ($mediaName !== '') {
        $mediaName = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $mediaName) ?? $mediaName;
        $mediaName = str_replace(['-', '_'], ' ', $mediaName);
        $mediaName = trim(preg_replace('/\s+/', ' ', $mediaName) ?? $mediaName);
        if ($mediaName !== '') {
            return bms_stream_limit_text($mediaName, $limit, '…');
        }
    }

    $time = strtotime($createdAt) ?: time();
    return 'Media post from ' . date('M j, Y', $time);
}

function bms_stream_generated_seo_title(string $body, string $createdAt = '', string $featuredMedia = '', array $media = []): string
{
    $postTitle = trim(bms_stream_generated_post_title($body, $createdAt, $featuredMedia, $media, 70));
    if ($postTitle === '') {
        $postTitle = 'Stream update';
    }

    // The post title is plain text: a tag-like code span it keeps stays.
    return bms_stream_limit_text(bms_seo_strip_site_title($postTitle, null, true), 70, '…');
}

/**
 * The description bms_stream_generated_description() makes from a Stream
 * Post's text, or '' when the post has no text to make one from.
 */
function bms_stream_text_description(string $body, int $limit = 160): string
{
    $text = bms_stream_clean_text_for_seo($body);
    return $text !== '' ? bms_stream_limit_text($text, $limit, '…') : '';
}

function bms_stream_generated_description(string $body, string $createdAt = '', string $featuredMedia = '', int $limit = 160): string
{
    $text = bms_stream_text_description($body, $limit);
    if ($text !== '') {
        return $text;
    }

    $site = (string)bms_setting_or_config('site_name');
    $time = strtotime($createdAt) ?: time();
    if (trim($featuredMedia) !== '') {
        return 'Media post from ' . $site . ' on ' . date('F j, Y', $time) . '.';
    }
    return 'Short-form stream post from ' . $site . ' on ' . date('F j, Y', $time) . '.';
}

function bms_stream_slug_base(string $body, string $createdAt = '', array $media = [], string $title = ''): string
{
    $candidate = bms_stream_slug_text_candidate($body, $media, $title);
    return $candidate !== '' ? $candidate : 'stream-post';
}

/**
 * The slug a Stream Post's title, first heading, first sentence, or media
 * file name gives, in that order, or '' when none of them has a Latin letter
 * or digit to make one.
 */
function bms_stream_slug_text_candidate(string $body, array $media = [], string $title = ''): string
{
    $titleCandidate = trim($title);
    if ($titleCandidate !== '' && !bms_stream_title_needs_generation($titleCandidate)) {
        $candidate = bms_stream_slug_candidate_from_text($titleCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $headingCandidate = bms_stream_first_heading_text($body);
    if ($headingCandidate !== '') {
        $candidate = bms_stream_slug_candidate_from_text($headingCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $sentenceCandidate = bms_stream_first_sentence($body);
    if ($sentenceCandidate !== '') {
        $candidate = bms_stream_slug_candidate_from_text($sentenceCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $mediaName = trim((string)($media['original_filename'] ?? $media['filename'] ?? ''));
    if ($mediaName !== '') {
        $mediaName = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $mediaName) ?? $mediaName;
        $mediaName = str_replace(['-', '_'], ' ', $mediaName);
        $candidate = bms_stream_slug_candidate_from_text($mediaName, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

function bms_stream_unique_slug(string $baseSlug, string $currentSlug = ''): string
{
    $baseSlug = bms_slugify($baseSlug);
    if ($baseSlug === '') {
        $baseSlug = 'stream-post-' . date('Ymd');
    }

    return bms_first_free_slug($baseSlug, bms_slug_held_by(['stream'], bms_slugify($currentSlug)));
}

/** $base, or the first of $base-2, $base-3, ... that $taken answers false for. */
function bms_first_free_slug(string $base, Closure $taken): string
{
    $slug = $base;
    for ($counter = 2; $taken($slug); $counter++) {
        $slug = $base . '-' . $counter;
    }
    return $slug;
}

/**
 * Answers whether a slug is held by content of $types ('stream', 'page')
 * other than the post at $currentSlug. A file waiting in a Markdown Folders
 * folder holds its slug too: its import replaces a post with the same slug
 * and status.
 *
 * @param list<string> $types
 * @return Closure(string):bool
 */
function bms_slug_held_by(array $types, string $currentSlug): Closure
{
    return static function (string $slug) use ($types, $currentSlug): bool {
        if ($currentSlug !== '' && $slug === $currentSlug) {
            return false;
        }
        foreach ($types as $type) {
            $folder = $type === 'page' ? 'pages/' : '';
            if ((function_exists('bms_database_slug_exists') && bms_database_slug_exists($slug, $currentSlug, $type))
                || is_file(bms_content_path($folder . 'published/' . $slug . '.md'))
                || is_file(bms_content_path($folder . 'drafts/' . $slug . '.md'))) {
                return true;
            }
        }
        return false;
    };
}

function bms_page_generated_seo_title(string $title): string
{
    $pageTitle = trim($title);
    if ($pageTitle === '') {
        $pageTitle = 'Untitled Page';
    }

    return bms_stream_limit_text(bms_seo_strip_site_title($pageTitle), 70, '…');
}

function bms_page_unique_slug(string $baseSlug, string $currentSlug = ''): string
{
    $baseSlug = bms_slug_text($baseSlug);
    if ($baseSlug === '') {
        $baseSlug = 'page';
    }

    $reserved = ['admin', 'assets', 'install', 'stream', 'media', 'feed', 'account', 'profile', 'author', 'comments', 'search', 'page'];
    if (in_array($baseSlug, $reserved, true)) {
        $baseSlug = 'page-' . $baseSlug;
    }

    // A Page slug must also differ from every Stream Post slug.
    return bms_first_free_slug($baseSlug, bms_slug_held_by(['page', 'stream'], bms_slugify($currentSlug)));
}
