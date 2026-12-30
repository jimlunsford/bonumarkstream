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
    require_once __DIR__ . '/markdown.php';
    // The parentheses after a link's or an image's text are read as the
    // public page reads them, with their address and title, so an address
    // with parentheses, as in [Foo](https://example.com/Foo_(bar)), leaves
    // none of itself behind. Text the page does not read as a link or an
    // image is read to the first ")", as before, and so is all of it while
    // bms_stream_text_made_before_65d() runs.
    if (!empty($GLOBALS['bms_stream_text_before_65d'])) {
        $parentheses = '\([^\)]*\)';
    } else {
        $parentheses = '\((?:(?:' . bms_markdown_angle_pattern() . '|' . bms_markdown_address_pattern() . ')(?:\s+"[^"]*")?|[^\)]*+)\)';
    }
    // An underscore inside a word is text, as in max_input_vars, and stays,
    // as the page shows it. None did before Work 93.
    $marks = '/[`*_>#~|]+/';
    if (empty($GLOBALS['bms_stream_text_before_65d']) && empty($GLOBALS['bms_stream_text_before_93']) && preg_match('//u', $text) === 1) {
        $marks = '/(?:' . substr(bms_markdown_word_underscores(), 1, -2) . ')(*SKIP)(*FAIL)|[`*_>#~|]/u';
    }
    // Code spans keep their text as written, as the public page shows it.
    $text = bms_text_keep_code_spans($text, static function (string $text) use ($parentheses, $marks): string {
        // Tags come out first: the Markdown marks below take out ">", and a
        // tag left without it would take the rest of the text with it.
        // Blocks, list items, and table cells keep their text apart, and a
        // "<" that begins no tag, as in "I <3 this", stays.
        $text = bms_html_strip_tags(bms_html_block_spaces($text));
        $text = preg_replace('/^\s{0,3}#{1,6}\s+/m', '', $text) ?? $text;
        $text = preg_replace('/!\[[^\]]*\]' . $parentheses . '/', ' ', $text) ?? $text;
        $text = preg_replace('/\[([^\]]+)\]' . $parentheses . '/', '$1', $text) ?? $text;
        $text = preg_replace('/^[\s>*_`#~\-+=|]+/m', ' ', $text) ?? $text;
        $text = preg_replace($marks, ' ', $text) ?? $text;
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
 * What $make returns while bms_stream_clean_text_for_seo() takes out every
 * underscore, as the text helpers did before Work 93: "max input vars" for
 * max_input_vars. An address is still made so.
 */
function bms_stream_text_made_before_93(callable $make): string
{
    $previous = !empty($GLOBALS['bms_stream_text_before_93']);
    $GLOBALS['bms_stream_text_before_93'] = true;
    try {
        return (string)$make();
    } finally {
        $GLOBALS['bms_stream_text_before_93'] = $previous;
    }
}

/**
 * What $make generates from a post, now, before Work 93, and before Work 65D
 * (bms_stream_text_made_before_93(), bms_stream_text_made_before_65d()).
 *
 * @return list<string>
 */
function bms_stream_text_made_since_v088(callable $make): array
{
    return [(string)$make(), bms_stream_text_made_before_93($make), bms_stream_text_made_before_65d($make)];
}

/**
 * Whether $value is the text $make generates from a post, such as its meta
 * description, as the helpers make it now or made it before
 * (bms_stream_text_made_since_v088()). A value a save made before is still
 * recognized as one the save made, so it is shown, and kept, as it is. In a
 * post made since, max input vars for max_input_vars is what the owner typed:
 * $before is false for one.
 */
function bms_stream_text_is_generated(string $value, callable $make, bool $before = true): bool
{
    return $value === (string)$make() || ($before && ($value === bms_stream_text_made_before_93($make) || $value === bms_stream_text_made_before_65d($make)));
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
    // Words apart, so that an address stays what it was: max-input-vars.
    $text = bms_stream_text_made_before_93(static fn(): string => bms_stream_clean_text_for_seo($text));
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
    if (str_starts_with($candidate, 'untitled-')) {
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
    // A word is cut between its parts where underscores hold them together,
    // as in a long address: before Work 93 those were spaces.
    $between = empty($GLOBALS['bms_stream_text_before_65d']) && empty($GLOBALS['bms_stream_text_before_93']) ? '/[\s_]+[^\s_]*$/u' : '/\s+\S*$/u';
    $cut = preg_replace($between, '', $cut) ?: $cut;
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

/**
 * The words in the name the site gives a file it stores
 * (bms_media_random_basename()), such as "bms 381004f54010c3f484320781", or
 * '' when $media, a path or an address, has any other name. Versions through
 * v0.8.11 made the title, the search title and the address of a post without
 * text from it. It says nothing to a reader, so it counts as no name now. A
 * file an import brings can have a name a person gave.
 */
function bms_stream_stored_name_words(string $media): string
{
    $name = basename(str_replace('\\', '/', trim($media)));
    return preg_match('/^(bms-[0-9a-f]{20,}(?:-[0-9]+)?)(?:\.[A-Za-z0-9]{1,8})?$/D', $name, $match) === 1 ? str_replace('-', ' ', $match[1]) : '';
}

/** The first photo or file the Stream Post $page holds, a path or an address, or ''. */
function bms_stream_first_media(array $page): string
{
    $stored = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $media = trim((string)($page['featured_media'] ?? $stored['featured_media'] ?? ''));
    $gallery = bms_normalize_media_gallery($page['media_gallery'] ?? $stored['media_gallery'] ?? [], $media);
    return $gallery !== [] ? (string)$gallery[0] : $media;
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
    if ($mediaName !== '' && bms_stream_stored_name_words($mediaName) === '') {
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

/**
 * The text a save makes a Stream Post's blank title, search title,
 * description and slug from: $body, or, for a check-in, which has neither
 * text nor media, the line bms_place_check_in_text() makes from its place in
 * $fields (location_*), as the post shows the place.
 */
function bms_stream_made_text(array $fields, string $body, string $featuredMedia): string
{
    if (trim($body) !== '' || $featuredMedia !== '') {
        return $body;
    }
    require_once __DIR__ . '/places.php';
    $checkIn = bms_place_check_in_text($fields);
    return $checkIn !== '' ? $checkIn : $body;
}

/**
 * What a save makes for a blank $field ('title', 'seo_title' or
 * 'description') of a Stream Post from $text (bms_stream_made_text()), as
 * the post then stores it: on one line, as its document holds it.
 */
function bms_stream_made_value(string $field, string $text, string $createdAt, string $featuredMedia): string
{
    $media = bms_stream_media_context_from_path($featuredMedia);
    $value = match ($field) {
        'title' => bms_stream_admin_title_from_body($text, $createdAt, $featuredMedia, $media),
        'seo_title' => bms_stream_generated_seo_title($text, $createdAt, $featuredMedia, $media),
        'description' => bms_stream_generated_description($text, $createdAt, $featuredMedia),
    };
    return trim(bms_parse_front_matter_value(bms_front_matter_quote($value)));
}

/**
 * What the values of the Stream Post $page, as it is stored, or of the
 * fields a save is about to store with $body, can have been made from:
 *
 * - texts: the text a save makes them from now, first; for a check-in, also
 *   the line its place gives in each other display mode, since the place may
 *   have been shown another way when they were made;
 * - dates: the times a post with no text and no media file name is dated by:
 *   its place in the Stream, the time its front matter keeps, its date, and
 *   the time it was first saved, as one that went out by its schedule since
 *   keeps none of the others;
 * - media: its first photo or file.
 *
 * @return array{texts:list<string>,dates:list<string>,media:string}
 */
function bms_stream_made_sources(array $page, string $body): array
{
    $stored = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $media = bms_stream_first_media($page);
    $place = [];
    foreach (['location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode'] as $key) {
        $place[$key] = $page[$key] ?? $stored[$key] ?? '';
    }
    $texts = [bms_stream_made_text($place, $body, $media)];
    if (trim($body) === '' && $media === '') {
        require_once __DIR__ . '/places.php';
        foreach (array_keys(bms_place_display_modes()) as $mode) {
            $texts[] = bms_place_check_in_text(['location_display_mode' => $mode] + $place);
        }
    }
    // The row keeps that time in UTC, and a value is dated by the site's clock.
    $saved = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($page['created_at'] ?? ''), bms_utc_timezone());
    $dates = array_map(static fn(mixed $date): string => is_scalar($date) ? trim((string)$date) : '', [$page['stream_created_at'] ?? '', $stored['stream_created_at'] ?? '', $page['date'] ?? '', $saved !== false ? $saved->setTimezone(bms_site_timezone())->format('Y-m-d H:i:s') : '']);
    return [
        'texts' => array_values(array_unique(array_merge([$texts[0]], array_filter($texts, static fn(string $text): bool => $text !== '')))),
        'dates' => array_values(array_unique(array_filter($dates, static fn(string $date): bool => $date !== ''))) ?: [''],
        'media' => $media,
    ];
}

/**
 * Which of the Stream Post $page's title, search title and description are
 * still what the site made: each that equals what a save makes from the post
 * as it is stored (bms_stream_made_sources()), as
 * bms_stream_text_is_generated() compares it. What versions through v0.8.11
 * made otherwise counts in a post made while the site ran one. Each is given
 * with what it was made from: the text's number in texts, and the date.
 *
 * So is one the helpers of v0.8.7 and earlier made without the text because
 * they found none where there is some, as in a post that begins with an HTML
 * tag: "Media post from Dec 5, 2026", with any of the dates the post is known
 * by (bms_stream_dates_through_v087()). It is marked v087. In a post no such
 * version can have saved, it is the owner's.
 *
 * So is a title or a search title that is only the name the site gave the
 * post's own first file (bms_stream_stored_name_words()), as versions through
 * v0.8.11 made both for a post without text. It is marked name, with the date
 * a new one gets. The name of another file is the owner's.
 *
 * @return array<string,array{text:int,date:string,v087?:true,name?:true}>
 */
function bms_stream_values_made(array $page): array
{
    $sources = bms_stream_made_sources($page, (string)($page['body'] ?? ''));
    $name = bms_stream_stored_name_words($sources['media']);
    // By the text's number, the dates those helpers can have put in.
    $dated = array_map(static fn(string $text): array => bms_stream_dates_through_v087($page, $text, $sources), $sources['texts']);
    $left = bms_left_v0811_at();
    $older = $left === '' || bms_stream_post_made_at($page) <= $left;
    $made = $earlier = $v087 = [];
    foreach (['title', 'seo_title', 'description'] as $field) {
        $value = trim((string)($page[$field] ?? ''));
        if ($value === '') {
            continue;
        }
        foreach ($sources['texts'] as $number => $text) {
            // The date is part of the value only when there is no text, or the
            // helpers of v0.8.7 and earlier found none.
            foreach ($dated[$number] ?: (bms_stream_clean_text_for_seo($text) !== '' ? [$sources['dates'][0]] : $sources['dates']) as $date) {
                $make = static fn(): string => bms_stream_made_value($field, $text, $date, $sources['media']);
                if (bms_stream_text_is_generated($value, $make, $older)) {
                    $made[$field] = ['text' => $number, 'date' => $date];
                    continue 3;
                }
                $old = static fn(): array => bms_stream_values_made_through_v087($field, $text, $date, $sources['media']);
                // With a photo, the title is the name of its file. One the
                // site gave it is the site's own; any other, the owner can
                // have typed, as every value that has no date in it.
                if ($dated[$number] !== [] && in_array($value, $old(), true)
                    && ($name !== '' || !in_array($value, bms_stream_values_made_through_v087($field, $text, '1970-01-01', $sources['media']), true))) {
                    $v087[$field] = ['text' => $number, 'date' => $date, 'v087' => true];
                    continue 3;
                }
                if (bms_text_is_spelled_through_v085($value, bms_stream_text_made_since_v088($make), $old)) {
                    $earlier[$field] = ['text' => $number, 'date' => $date];
                    continue 3;
                }
            }
        }
        if ($field === 'title' && bms_stream_title_made_before_v050($value, (string)($page['body'] ?? ''))) {
            $made[$field] = ['text' => -1, 'date' => $sources['dates'][0]];
        }
    }
    $since = array_filter($made, static fn(array $from): bool => $from['text'] >= 0);
    // Only a post made while the site ran v0.8.5 or earlier has such a value
    // of the site's, or one an export of such a site brought, whose three
    // values are all alike. Beside others, it is the owner's.
    if (count($earlier) === 3 || ($earlier !== [] && bms_stream_post_made_at($page) <= bms_left_v085_at())) {
        $made += $earlier;
    }
    // In the same way for v0.8.7. Beside a value made from the text since, a
    // title with a date is one the owner typed, but for one beside such a
    // description, which nobody types. With a photo, only the description
    // has a date.
    $before = $v087 + $earlier;
    if (count($before) === 3) {
        $made += $before;
    } elseif ($v087 !== [] && ($since === [] || $sources['media'] !== '' || (count($before) === 2 && isset($before['description']))) && bms_stream_post_made_at($page) <= bms_left_v087_at()) {
        $made += $v087;
    }
    $named = $name === '' ? [] : array_filter(['title', 'seo_title'], static fn(string $field): bool => trim((string)($page[$field] ?? '')) === $name);
    if (count($named) === 1 && bms_stream_clean_text_for_seo($sources['texts'][0]) === '') {
        // The site gave both the name, or, since, gives both the date
        // (bms_stream_values_made_again()): one with a date beside the name
        // is one the owner typed.
        unset($made[in_array('title', $named, true) ? 'seo_title' : 'title']);
    }
    foreach ($named as $field) {
        $made += [$field => ['text' => 0, 'date' => $made['description']['date'] ?? $sources['dates'][0], 'name' => true]];
    }
    return $made;
}

/**
 * The dates the helpers of v0.8.7 and earlier can have made the Stream Post
 * $page's values with, where they found no text in $text and today's do; none
 * where they found some, as they then made them from the text.
 * $sources is what bms_stream_made_sources() gives. The post's other dates
 * count too (bms_generated_text_dates()): one that an old export brought can
 * have the day it went out only in its publication time.
 *
 * @return list<string>
 */
function bms_stream_dates_through_v087(array $page, string $text, array $sources): array
{
    require_once __DIR__ . '/generated-text-migration.php';
    if (bms_stream_clean_text_for_seo($text) === '' || bms_generated_text_old_clean($text) !== '') {
        return [];
    }
    $dates = array_merge($sources['dates'], bms_generated_text_dates($page, (array)($page['front_matter'] ?? []), $sources['dates'][0]));
    // Those helpers read what is no date as today.
    return array_values(array_unique(array_filter($dates, static fn(string $date): bool => strtotime($date) !== false)));
}

/**
 * The Stream Post document $page with each value the site made
 * (bms_stream_values_made()) that v0.8.5 or earlier spelled otherwise as a
 * save stores it now. $madeAt is when the post it comes from was made, in UTC.
 * Restore as Draft and an import store it so, as they know when that was: the
 * post they write is dated now, and its own document may not say. One made
 * without the text (marked v087), or that is a file's name (marked name),
 * stays until the owner changes the text.
 */
function bms_stream_page_with_made_values(array $page, string $madeAt): array
{
    $dated = array_replace($page, ['created_at' => $madeAt]);
    $sources = bms_stream_made_sources($dated, (string)($page['body'] ?? ''));
    foreach (bms_stream_values_made($dated) as $field => $from) {
        // A title of versions before v0.5.0 is known by its beginning, in any post.
        if ($from['text'] < 0 || isset($from['v087']) || isset($from['name'])) {
            continue;
        }
        $make = static fn(): string => bms_stream_made_value($field, $sources['texts'][$from['text']], $from['date'], $sources['media']);
        if (bms_stream_text_is_generated(trim((string)$page[$field]), $make)) {
            continue;
        }
        $page[$field] = $make();
        if (array_key_exists($field, (array)($page['front_matter'] ?? []))) {
            $page['front_matter'][$field] = $page[$field];
        }
    }
    return $page;
}

/**
 * When the Stream Post $page was made, in UTC: when its row was, or, when that
 * is earlier, at the time its document keeps, which is on the site's clock
 * unless it names an offset. A post that Restore as Draft, an import or, in
 * versions before v0.8.0, Trash wrote again has a new row, and the document
 * it had.
 */
function bms_stream_post_made_at(array $page): string
{
    $stored = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $document = $stored['stream_created_at'] ?? $page['stream_created_at'] ?? '';
    $times = [(string)($page['created_at'] ?? '')];
    if (is_string($document) && preg_match('/^\s*\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}/', $document) === 1) {
        try {
            $times[] = (new DateTimeImmutable(trim($document), bms_site_timezone()))->setTimezone(bms_utc_timezone())->format('Y-m-d H:i:s');
        } catch (Throwable $e) {
            // Not a time: the row's own counts.
        }
    }
    return min(array_filter($times) ?: ['']);
}

/**
 * When this site left v0.8.5, or an earlier version: when migration 0029,
 * the first since, ran. A site installed later ran it as it was installed.
 * '' when that can't be read.
 */
function bms_left_v085_at(): string
{
    return bms_migration_ran_at('0029_accounts_sessions_and_limits');
}

/** The same for v0.8.7, which migration 0030 is the first since. */
function bms_left_v087_at(): string
{
    return bms_migration_ran_at('0030_imported_posts_federation_withheld');
}

/** The same for v0.8.11, which migration 0045 is the first since. */
function bms_left_v0811_at(): string
{
    return bms_migration_ran_at('0045_generated_text_again');
}

/**
 * Since when this site's posts keep their ids, as the database writes a time,
 * or '' when that can't be read. Before v0.8.0 a post got another one each
 * time it was published from Drafts or moved there, so what names an id from
 * then that no post has now can be of a post that is still here. A site first
 * installed with a later version never did that.
 */
function bms_post_ids_last_since(): string
{
    $lock = @file_get_contents(bms_installed_lock_path());
    $installed = is_string($lock) && preg_match('/^Version: *([0-9]+\.[0-9]+\.[0-9]+)/m', $lock, $version) === 1 ? $version[1] : '';
    return $installed !== '' && version_compare($installed, '0.8.0', '>=') ? '1970-01-01 00:00:00' : bms_migration_ran_at('0021_durable_post_identity');
}

/** When $migration ran on this site, or '' when that can't be read. */
function bms_migration_ran_at(string $migration): string
{
    static $at = [];
    if (!isset($at[$migration])) {
        require_once __DIR__ . '/database.php';
        try {
            $statement = bms_db()->prepare('SELECT ran_at FROM ' . bms_table('migrations') . ' WHERE migration = ?');
            $statement->execute([$migration]);
            $at[$migration] = (string)$statement->fetchColumn();
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_migration_ran_at', $e);
            $at[$migration] = '';
        }
    }
    return $at[$migration];
}

/**
 * $value as a save of a version through v0.8.5 stored it: with a backslash
 * before every quote and backslash, and without a quote or an apostrophe at
 * either end. He said "no" became He said \"no\, and at the next save
 * He said \\\"no\\.
 */
function bms_stream_value_through_v085(string $value): string
{
    // It wrote U+2028 as it was, and read the value back up to there, as to the end of a line.
    $written = str_replace(["\r\n", "\r", "\n"], ' ', trim($value));
    $lines = preg_split('/\R/u', $written, 2);
    return trim(trim(bms_front_matter_quote($lines === false ? $written : $lines[0]), '"\''));
}

/**
 * Whether $value is what a version through v0.8.5 stored, at some save, of
 * one of $made, or of what $old gives: the texts as the helpers of v0.8.7 and
 * earlier made them, which left out what looked like a tag, and read an
 * underscore in code as a space. One of those counts only where that spelling
 * changed it: as it is, migration 0036 made it again, or the owner wrote it.
 *
 * @param list<string> $made
 * @param callable():list<string> $old
 */
function bms_text_is_spelled_through_v085(string $value, array $made, callable $old): bool
{
    $spelled = static function (string $stored) use ($value): bool {
        // Each save adds backslashes, so a longer one than $value ends it.
        do {
            $before = $stored;
            $stored = bms_stream_value_through_v085($before);
            if ($stored === $value) {
                return true;
            }
        } while ($stored !== $before && strlen($stored) <= strlen($value));
        return false;
    };
    foreach ($made as $text) {
        if ($spelled($text)) {
            return true;
        }
    }
    foreach ($old() as $text) {
        if ($text !== $value && $spelled($text)) {
            return true;
        }
    }
    return false;
}

/**
 * What the helpers of v0.8.7 and earlier made for a blank $field ('title',
 * 'seo_title' or 'description') of a Stream Post from $text
 * (generated-text-migration.php).
 *
 * @return list<string>
 */
function bms_stream_values_made_through_v087(string $field, string $text, string $createdAt, string $featuredMedia): array
{
    require_once __DIR__ . '/generated-text-migration.php';
    $media = bms_stream_media_context_from_path($featuredMedia);
    return match ($field) {
        'title' => [bms_generated_text_old_post_title($text, $createdAt, $featuredMedia, $media, 70)],
        'seo_title' => [bms_generated_text_old_seo_title($text, $createdAt, $featuredMedia, $media, false), bms_generated_text_old_seo_title($text, $createdAt, $featuredMedia, $media, true)],
        'description' => [bms_generated_text_old_description($text, $createdAt, $featuredMedia)],
    };
}

/**
 * Whether $title is one that versions before v0.5.0 made: "Stream Post: "
 * and the start of the post's text. Any other title that begins so is the
 * owner's.
 */
function bms_stream_title_made_before_v050(string $title, string $body): bool
{
    if (preg_match('/^Stream Post:\s+(.*)$/isu', trim($title), $match) !== 1) {
        return false;
    }
    $start = strtolower(rtrim(trim($match[1]), " .\u{2026}"));
    return $start === '' || str_starts_with(strtolower(bms_stream_text_made_before_93(static fn(): string => bms_stream_clean_text_for_seo($body))), $start);
}

/**
 * The title, search title and description of the Stream Post $stored that
 * are still what the site made, and that $fields leave as they are stored,
 * made again from $fields and $body, what is being saved: field => value,
 * for each that is no longer what the site makes. One whose text, media and
 * place stay as they were is not made again, and keeps the date it was made
 * with. The stored name of a file (bms_stream_values_made()) stays as well,
 * but where $fields clears the title beside it to have that made: then both
 * are, as a save gives both.
 *
 * @return array<string,string>
 */
function bms_stream_values_made_again(array $stored, array $fields, string $body): array
{
    $made = bms_stream_values_made($stored);
    if ($made === []) {
        return [];
    }
    $before = bms_stream_made_sources($stored, (string)($stored['body'] ?? ''));
    $now = bms_stream_made_sources($fields, $body);
    $unchanged = $now['media'] === $before['media']
        && trim(str_replace(["\r\n", "\r"], "\n", $now['texts'][0])) === trim(str_replace(["\r\n", "\r"], "\n", $before['texts'][0]));
    $cleared = array_filter(['title', 'seo_title'], static fn(string $field): bool => trim((string)($stored[$field] ?? '')) !== '' && trim((string)($fields[$field] ?? '')) === '');
    $again = [];
    foreach ($made as $field => $from) {
        $value = trim((string)($stored[$field] ?? ''));
        if (trim((string)($fields[$field] ?? '')) !== $value || ($unchanged && $from['text'] === 0 && !(isset($from['name']) && $cleared !== []))) {
            continue;
        }
        $new = bms_stream_made_value($field, $now['texts'][0], $from['date'], $now['media']);
        if ($new !== $value) {
            $again[$field] = $new;
        }
    }
    return $again;
}

/**
 * The addresses the site makes from the Stream Post $page as it is stored,
 * each without the number it gets when others have it, with what it is made
 * from: 'text' for the post's text, its media or its place, 'place' for its
 * place shown another way, 'name' for the stored name of its first file, as
 * versions through v0.8.11 made one, 'title' for its title.
 *
 * @return list<array{base:string,from:string}>
 */
function bms_stream_slugs_from_post(array $page): array
{
    $sources = bms_stream_made_sources($page, (string)($page['body'] ?? ''));
    $media = bms_stream_media_context_from_path($sources['media']);
    $slugs = [];
    foreach ($sources['texts'] as $number => $text) {
        $make = static fn(): string => bms_slugify(bms_stream_slug_base($text, '', $media));
        foreach (array_unique([$make(), bms_stream_text_made_before_65d($make)]) as $base) {
            $slugs[] = ['base' => $base, 'from' => $number === 0 ? 'text' : 'place'];
        }
    }
    $name = bms_stream_stored_name_words($sources['media']);
    if ($name !== '') {
        $slugs[] = ['base' => bms_slugify($name), 'from' => 'name'];
    }
    $title = trim((string)($page['title'] ?? ''));
    if (!bms_stream_title_needs_generation($title)) {
        // The second is the editor's: it fills Slug in from the title as it
        // is typed while the post has no address of its own yet.
        foreach (array_unique([bms_slugify(bms_stream_slug_base($sources['texts'][0], '', $media, $title)), bms_slug_typed_from_title($title)]) as $base) {
            if ($base !== '') {
                $slugs[] = ['base' => $base, 'from' => 'title'];
            }
        }
    }
    return $slugs;
}

/**
 * What the site made the Stream Post $page's address from
 * (bms_stream_slugs_from_post()), or '' when the address is not one the site
 * makes from the post as it is stored.
 */
function bms_stream_slug_made_from(array $page): string
{
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    $postId = (int)($page['post_id'] ?? 0);
    foreach (bms_stream_slugs_from_post($page) as ['base' => $base, 'from' => $from]) {
        if (bms_stream_slug_is_made_of($slug, $base, $from === 'title' ? $postId : null)) {
            return $from;
        }
    }
    return '';
}

/**
 * What to number when the slug $slug of the Page or Stream Post $page is
 * taken: $slug itself, or, when it is one of the site's with a number
 * already, as in hello-2, that slug without it. So another gets hello-3 and
 * not hello-2-2, which nothing would know as the site's.
 */
function bms_slug_to_number(array $page, string $slug): string
{
    $page['slug'] = $slug;
    $isPage = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page';
    if (($isPage ? bms_page_slug_made_from($page) : bms_stream_slug_made_from($page)) === '') {
        return $slug;
    }
    if (bms_slug_without_revision_mark($slug) !== $slug) {
        return (string)preg_replace('/(-revision-\d{8}-\d{6})-\d+$/D', '$1', $slug);
    }
    $bases = $isPage ? array_values(bms_page_slugs_from_title((string)($page['title'] ?? ''))) : array_column(bms_stream_slugs_from_post($page), 'base');
    if (in_array($slug, $bases, true) || preg_match('/^(.+)-[0-9]+$/D', $slug, $match) !== 1) {
        return $slug;
    }
    return in_array($match[1], $bases, true) ? $match[1] : $slug;
}

/** What Restore as Draft keeps of a long address, so that its mark fits in the 190 letters the posts table holds. */
function bms_slug_cut_for_mark(string $slug): string
{
    return strlen($slug) <= 160 ? $slug : rtrim(substr($slug, 0, 160), '-');
}

/**
 * $slug without the mark Restore as Draft puts after one that is taken,
 * -revision-<date>-<time>, with the number a second one gets. A draft made
 * from the revision of such a draft has two of them.
 */
function bms_slug_without_revision_mark(string $slug): string
{
    return (string)preg_replace('/(?:-revision-\d{8}-\d{6}(?:-\d+)?)+$/D', '', $slug);
}

/**
 * Whether $slug is $base as the site gives it: $base itself, or with the
 * number it gets when other posts have the ones before it, as in $base-2
 * (bms_first_free_slug()), or as Restore as Draft marks it,
 * $base-revision-<date>-<time>.
 *
 * Any number counts for an address made from the post's text or its place,
 * whether or not another post still has, or had, the ones before it: that
 * post can be gone without a trace, and the words are the post's own. For
 * one made from its title, $titledPostId is the post's id, and a number
 * counts only while other posts have, or had, every slug before it. Without
 * a trace of one of them, nothing says who gave the number, and the slug
 * stays as the owner's.
 */
function bms_stream_slug_is_made_of(string $slug, string $base, ?int $titledPostId = null): bool
{
    $slug = bms_slug_without_revision_mark($slug);
    if ($slug === $base) {
        return true;
    }
    $number = str_starts_with($slug, $base . '-') ? substr($slug, strlen($base) + 1) : '';
    if (preg_match('/^(?:[2-9]|[1-9][0-9]+)$/D', $number) !== 1) {
        return false;
    }
    if ($titledPostId === null) {
        return true;
    }
    if (strlen($number) > 3) {
        return false;
    }
    $before = [$base];
    for ($earlier = 2; $earlier < (int)$number; $earlier++) {
        $before[] = $base . '-' . $earlier;
    }
    require_once __DIR__ . '/database.php';
    return bms_stream_slugs_were_held($before, $titledPostId);
}

/**
 * The address of the Stream Post $stored made again from $fields and $body,
 * what is being saved, or '' when it stays: when it is not one the site
 * made, when what it was made from has not changed, and when the post was
 * ever public (bms_post_was_public()). An address made from the text
 * follows the text, and one made from the title follows the title. One that
 * is the stored name of the first file gives way with that file, too: it
 * would name one the post no longer has, or no longer has first.
 */
function bms_stream_slug_made_again(array $stored, array $fields, string $body): string
{
    if ((string)($stored['status'] ?? '') === 'published') {
        return '';
    }
    require_once __DIR__ . '/database.php';
    $from = bms_stream_slug_made_from($stored);
    if ($from === '') {
        return '';
    }
    $before = bms_stream_made_sources($stored, (string)($stored['body'] ?? ''));
    $now = bms_stream_made_sources($fields, $body);
    $base = static fn(array $sources, string $title): string => bms_slugify(bms_stream_slug_base($sources['texts'][0], '', bms_stream_media_context_from_path($sources['media']), $title));
    $title = trim((string)($fields['title'] ?? ''));
    $same = $from === 'title'
        ? $base($now, $title) === $base($before, trim((string)($stored['title'] ?? '')))
        : ($from === 'text' || ($from === 'name' && $now['media'] === $before['media'])) && $base($now, '') === $base($before, '');
    if ($same || bms_post_was_public($stored)) {
        return '';
    }
    $titleMade = $from !== 'title' || $title === bms_stream_made_value('title', $now['texts'][0], $now['dates'][0], $now['media']);
    return bms_stream_unique_slug($base($now, $titleMade ? '' : $title), (string)($stored['slug'] ?? ''));
}

function bms_stream_slug_base(string $body, string $createdAt = '', array $media = [], string $title = ''): string
{
    $candidate = bms_stream_slug_text_candidate($body, $media, $title);
    return $candidate !== '' ? $candidate : 'stream-post';
}

/**
 * The slug a Stream Post's title, first heading, first sentence, or media
 * file name gives, in that order, or '' when none of them has a Latin letter
 * or digit to make one. The name the site gave the file counts as none
 * (bms_stream_stored_name_words()).
 */
function bms_stream_slug_text_candidate(string $body, array $media = [], string $title = ''): string
{
    $mediaName = trim((string)($media['original_filename'] ?? $media['filename'] ?? ''));
    $storedName = bms_stream_stored_name_words($mediaName);

    // A title that is only the stored name of the post's file is none either.
    $titleCandidate = trim($title);
    if ($titleCandidate !== '' && $titleCandidate !== $storedName && !bms_stream_title_needs_generation($titleCandidate)) {
        $candidate = bms_stream_slug_candidate_from_text($titleCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    // Words apart from the start, as in bms_stream_slug_candidate_from_text(),
    // so that the text is cut where it was.
    $headingCandidate = bms_stream_text_made_before_93(static fn(): string => bms_stream_first_heading_text($body));
    if ($headingCandidate !== '') {
        $candidate = bms_stream_slug_candidate_from_text($headingCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    $sentenceCandidate = bms_stream_text_made_before_93(static fn(): string => bms_stream_first_sentence($body));
    if ($sentenceCandidate !== '') {
        $candidate = bms_stream_slug_candidate_from_text($sentenceCandidate, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    if ($mediaName !== '' && $storedName === '') {
        $mediaName = preg_replace('/\.[A-Za-z0-9]{1,8}$/', '', $mediaName) ?? $mediaName;
        $mediaName = str_replace(['-', '_'], ' ', $mediaName);
        $candidate = bms_stream_slug_candidate_from_text($mediaName, 10, 72);
        if ($candidate !== '') {
            return $candidate;
        }
    }

    return '';
}

/**
 * Whether $slug is one the Stream archive keeps for itself: /stream/page/ and
 * /stream/stream/ show the archive (bms_stream_route_is_archive_request()), so
 * no Stream Post gets either. A post that has one already keeps it.
 */
function bms_stream_slug_is_reserved(string $slug): bool
{
    return $slug === 'page' || $slug === 'stream';
}

/**
 * Why the Slug an owner typed for a Stream Post can't be its address, or ''
 * when it can. $stored is the slug the post has now.
 */
function bms_stream_typed_slug_problem(string $typed, string $stored = ''): string
{
    if (trim($typed) === '') {
        return '';
    }
    $slug = bms_slugify($typed);
    if (!bms_stream_slug_is_reserved($slug) || ($stored !== '' && $slug === bms_slugify($stored))) {
        return '';
    }
    return 'The Slug “' . $slug . '” can\'t be used, because /stream/' . $slug . '/ shows the Stream archive. Choose another Slug.';
}

/** A free address for a Stream Post from $baseSlug; $currentSlug is the one the post has now. */
function bms_stream_unique_slug(string $baseSlug, string $currentSlug = ''): string
{
    $baseSlug = bms_slugify($baseSlug);
    $currentSlug = bms_slugify($currentSlug);
    $held = bms_slug_held_by(['stream'], $currentSlug);

    return bms_first_free_slug($baseSlug, static fn(string $slug): bool => (bms_stream_slug_is_reserved($slug) && $slug !== $currentSlug) || $held($slug));
}

/**
 * $base, or the first of $base-2, $base-3, ... up to $base-20 that $taken
 * answers false for. When all of them are taken, as after many posts with the
 * same text, the rest are not tried one by one: each step doubles until a
 * number is free, and the free one next to a taken one is found between the
 * last two. Where every number up to the last is in use, that is the one
 * after it. A few dozen questions find it among any number of posts.
 */
function bms_first_free_slug(string $base, Closure $taken): string
{
    if (!$taken($base)) {
        return $base;
    }
    for ($last = 2; $last <= 20; $last++) {
        if (!$taken($base . '-' . $last)) {
            return $base . '-' . $last;
        }
    }
    $last = 20;
    for ($step = 1; $taken($base . '-' . ($last + $step)); $step *= 2) {
        $last += $step;
        if ($last > 1000000000) {
            // No site has so many posts alike: the numbers tried here just happen to be taken. Any other does.
            $last = random_int(1000000000, 2000000000);
            $step = 1;
        }
    }
    for ($free = $last + $step; $free - $last > 1;) {
        $middle = intdiv($last + $free, 2);
        if ($taken($base . '-' . $middle)) {
            $last = $middle;
        } else {
            $free = $middle;
        }
    }
    return $base . '-' . $free;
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

/** The slug a Page gets from $text, its title or a Slug the owner typed, while nothing else has it. */
function bms_page_slug_base(string $text): string
{
    $baseSlug = bms_slug_text($text);
    if ($baseSlug === '') {
        $baseSlug = 'page';
    }

    $reserved = ['admin', 'assets', 'install', 'stream', 'media', 'feed', 'account', 'profile', 'author', 'comments', 'search', 'page'];
    return in_array($baseSlug, $reserved, true) ? 'page-' . $baseSlug : $baseSlug;
}

function bms_page_unique_slug(string $baseSlug, string $currentSlug = ''): string
{
    // A Page slug must also differ from every Stream Post slug.
    return bms_first_free_slug(bms_page_slug_base($baseSlug), bms_slug_held_by(['page', 'stream'], bms_slugify($currentSlug)));
}

/**
 * The slugs the site makes from a Page's $title: a save's, and the editor's,
 * which reads "&" as "and" when it fills Slug in as the title is typed, and
 * makes small letters of every script, so an "İ" leaves an "i".
 *
 * @return array{save:string,editor:string}
 */
function bms_page_slugs_from_title(string $title): array
{
    return ['save' => bms_page_slug_base($title), 'editor' => bms_page_slug_base(bms_slug_typed_from_title($title))];
}

/** What the editor's script fills Slug in with for $title (slugifyValue() in assets/editor.js), or ''. */
function bms_slug_typed_from_title(string $title): string
{
    return bms_slug_text(str_replace('&', ' and ', function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : $title));
}

/**
 * Which of bms_page_slugs_from_title() the address of the Page $page is made
 * from, 'save' or 'editor', or '' when it is not one the site makes from its
 * title as it is stored: then it's the owner's. The number a slug gets when
 * others have the ones before it, as in about-2, counts as the site's up to
 * 999, whether or not anything has them still. A longer one, such as a year,
 * is the owner's. The mark Restore as Draft adds is the site's, and says
 * nothing of the address before it.
 */
function bms_page_slug_made_from(array $page): string
{
    $stored = bms_slugify((string)($page['slug'] ?? ''));
    $slug = bms_slug_without_revision_mark($stored);
    foreach (bms_page_slugs_from_title((string)($page['title'] ?? '')) as $maker => $base) {
        // Restore as Draft cut a long address to make room for its mark.
        if ($slug !== $stored && $slug === bms_slug_cut_for_mark($base)) {
            return $maker;
        }
        foreach (array_unique([$base, bms_page_slug_beginning($base)]) as $made) {
            if (bms_stream_slug_is_made_of($slug, $made) && ($slug === $made || preg_match('/-\d{4,}$/D', $slug) !== 1)) {
                return $maker;
            }
        }
    }
    return '';
}

/**
 * The address of the Page $stored once its title is $title, or '' when it
 * stays: when it is not one the site made (bms_page_slug_made_from()), when
 * the title makes the same one, and when the Page was ever public
 * (bms_post_was_public()).
 */
function bms_page_slug_made_again(array $stored, string $title): string
{
    $maker = bms_page_slug_made_from($stored);
    if ($maker === '') {
        return '';
    }
    require_once __DIR__ . '/database.php';
    $now = bms_page_slugs_from_title($title)[$maker];
    if ($now === bms_page_slugs_from_title((string)($stored['title'] ?? ''))[$maker] || bms_post_was_public($stored)) {
        return '';
    }
    $slug = bms_page_unique_slug($now, (string)($stored['slug'] ?? ''));
    // The posts table keeps 190 letters of an address: a very long title gives
    // its beginning, with room for a number.
    return strlen($slug) > 190 ? bms_page_unique_slug(bms_page_slug_beginning($now), (string)($stored['slug'] ?? '')) : $slug;
}

/** What an address has of $base, a slug the site makes from a Page's title, when the whole one is too long to keep. */
function bms_page_slug_beginning(string $base): string
{
    return rtrim(substr($base, 0, 180), '-');
}

/** What a save makes for a Page's blank Meta Description from its text $body, as the Page then stores it. */
function bms_page_made_description(string $body): string
{
    require_once __DIR__ . '/renderer.php';
    return trim(bms_parse_front_matter_value(bms_front_matter_quote(bms_plain_excerpt($body, 160))));
}

/**
 * Whether the Page $page's Meta Description is still what the site made from
 * its text: what a save makes of it now or made before
 * (bms_stream_text_is_generated()), or what a version through v0.8.5 stored
 * of it (bms_stream_value_through_v085()), whenever the Page is dated: one
 * that Trash or Restore as Draft brought back is dated then.
 */
function bms_page_description_is_made(array $page): bool
{
    $value = trim((string)($page['description'] ?? ''));
    if ($value === '') {
        return false;
    }
    $make = static fn(): string => bms_page_made_description((string)($page['body'] ?? ''));
    if (bms_stream_text_is_generated($value, $make)) {
        return true;
    }
    return bms_text_is_spelled_through_v085($value, bms_stream_text_made_since_v088($make), static function () use ($page): array {
        require_once __DIR__ . '/generated-text-migration.php';
        return [bms_generated_text_old_excerpt((string)($page['body'] ?? ''), 160)];
    });
}

/**
 * What follows the text of the Stream Post or Page $page when $body takes its
 * place and nothing else changes, as after a restore in Recovery: field =>
 * value for each of a Stream Post's title, search title, description and slug,
 * or a Page's description, that is still what the site made and that $body
 * makes otherwise (bms_stream_values_made_again(),
 * bms_stream_slug_made_again(), bms_page_description_is_made()).
 *
 * @return array<string,string>
 */
function bms_values_made_from_body(array $page, string $body): array
{
    if ((string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page') {
        $made = bms_page_made_description($body);
        return bms_page_description_is_made($page) && $made !== trim((string)$page['description']) ? ['description' => $made] : [];
    }
    $values = bms_stream_values_made_again($page, $page, $body);
    $slug = bms_stream_slug_made_again($page, array_replace($page, $values), $body);
    return $values + ($slug !== '' ? ['slug' => $slug] : []);
}
