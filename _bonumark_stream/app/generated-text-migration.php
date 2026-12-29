<?php
/**
 * Migration 0036: titles and descriptions made from a post's text by the
 * helpers of v0.8.7 and earlier.
 *
 * When those fields are blank, saving a Stream Post stores the title, the
 * search title, and the meta description made from its text, and saving a
 * Page its meta description. Through v0.8.7 the text they were made from
 * lost everything from its first HTML tag on, because ">" was taken out
 * before the tags: "Intro <ul><li>a</li></ul> tail" read "Intro", and text
 * that began with a tag read as nothing, so the post was given a title such
 * as "Media post from Dec 5, 2026". A "<" that began no tag took the rest
 * of the text with it ("I <3 this" read "I"), and a code span lost text that
 * looked like a tag ("Use `<div>` here" read "Use here").
 *
 * The bms_generated_text_old_*() functions are copies of that generator as
 * v0.8.7 had it, kept as they are so the migration recognizes what it
 * stored whatever the current helpers become. The search title is
 * recognized as v0.8.7 made it and as the source after it did, which kept
 * the text of two HTML blocks apart.
 *
 * A stored value is made again, with the current generator and as saving
 * the post now would make it, only when it equals exactly what the old
 * generator makes from the post's current text, on any of the dates the
 * post is known by, and the current generator makes something different,
 * also as it read links before Work 65D (bms_stream_text_made_before_65d()).
 * So is one that v0.8.5 and earlier spelled with a backslash before each
 * quotation mark, such as He said \"no\", in a post made while the site ran
 * such a version. A value the owner wrote, one an import brought, and one
 * made from text edited since stay as they are. So does one that differs
 * only in the rest of a link's address with parentheses, such as "Foo) is
 * great.", which is shown as it is, and a title that is only the name the
 * site gave the post's photo. Slugs, dates, and every other value stay too,
 * and nothing is sent to ActivityPub followers. Whether the sitemap lists
 * each post is then computed again, since a post with media whose text read
 * as nothing was marked noindex.
 *
 * Sites ran this, and 0037 for Trash, before the rule knew the dates and
 * that spelling. Migration 0045 runs both once more for those two alone.
 *
 * Restoring a revision applies the same rule, bms_generated_text_changes(),
 * to the values it restores, read from the revision's own text
 * (bms_revision_page_for_restore() in database.php). Stored revisions are
 * not changed.
 */

require_once __DIR__ . '/functions.php';

/** v0.8.7's bms_stream_clean_text_for_seo(). */
function bms_generated_text_old_clean(string $text): string
{
    $text = preg_replace('/```.*?```/s', ' ', $text) ?? $text;
    $text = preg_replace('/~~~.*?~~~/s', ' ', $text) ?? $text;
    $text = preg_replace('/^\s{0,3}#{1,6}\s+/m', '', $text) ?? $text;
    $text = preg_replace('/!\[[^\]]*\]\([^\)]*\)/', ' ', $text) ?? $text;
    $text = preg_replace('/\[([^\]]+)\]\([^\)]*\)/', '$1', $text) ?? $text;
    $text = preg_replace('/`([^`]+)`/', '$1', $text) ?? $text;
    $text = preg_replace('/^[\s>*_`#~\-+=|]+/m', ' ', $text) ?? $text;
    $text = preg_replace('/[`*_>#~|]+/', ' ', $text) ?? $text;
    $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = preg_replace('/\s+/', ' ', $text) ?? $text;
    return trim($text);
}

/** v0.8.7's bms_text_length(). */
function bms_generated_text_old_length(string $value): int
{
    return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : count(preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: []);
}

/** v0.8.7's bms_text_substr(). */
function bms_generated_text_old_substr(string $value, int $start, ?int $length = null): string
{
    if (function_exists('mb_substr')) {
        return $length === null
            ? (string)mb_substr($value, $start, null, 'UTF-8')
            : (string)mb_substr($value, $start, $length, 'UTF-8');
    }
    $characters = preg_split('//u', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return implode('', array_slice($characters, $start, $length));
}

/** v0.8.7's bms_stream_limit_text(). */
function bms_generated_text_old_limit(string $text, int $limit, string $suffix = '…'): string
{
    $text = trim(preg_replace('/\s+/', ' ', $text) ?? $text);
    if ($text === '' || $limit < 1) {
        return '';
    }

    $length = bms_generated_text_old_length($text);
    if ($length <= $limit) {
        return $text;
    }

    $cut = bms_generated_text_old_substr($text, 0, max(0, $limit - bms_generated_text_old_length($suffix)));
    $cut = preg_replace('/\s+\S*$/u', '', $cut) ?: $cut;
    return rtrim($cut, " \t\n\r\0\x0B.,;:!?") . $suffix;
}

/** v0.8.7's bms_stream_first_sentence(). */
function bms_generated_text_old_first_sentence(string $body): string
{
    $text = bms_generated_text_old_clean($body);
    if ($text === '') {
        return '';
    }

    if (preg_match('/^(.{20,110}?[.!?])\s/u', $text, $match) === 1) {
        return trim($match[1]);
    }

    return bms_generated_text_old_limit($text, 90, '');
}

/** v0.8.7's bms_stream_generated_post_title(): the title a save stored. */
function bms_generated_text_old_post_title(string $body, string $createdAt = '', string $featuredMedia = '', array $media = [], int $limit = 70): string
{
    $candidate = bms_generated_text_old_first_sentence($body);
    if ($candidate !== '') {
        $candidate = trim($candidate, " \t\n\r\0\x0B.,;:!?");
        return bms_generated_text_old_limit($candidate, $limit, '…');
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
            return bms_generated_text_old_limit($mediaName, $limit, '…');
        }
    }

    $time = strtotime($createdAt) ?: time();
    return 'Media post from ' . date('M j, Y', $time);
}

/**
 * bms_html_block_spaces() with the block tags it knew when the source after
 * v0.8.7 added it.
 */
function bms_generated_text_old_block_spaces(string $html): string
{
    if (!str_contains($html, '<')) {
        return $html;
    }
    $blocks = 'address|article|aside|blockquote|br|caption|dd|details|div|dl|dt|figcaption|figure|footer|h[1-6]|header|hr|li|main|nav|ol|p|pre|section|summary|table|tbody|td|tfoot|th|thead|tr|ul';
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
 * v0.8.7's bms_seo_clean_title(), or with $blocks the source's after it,
 * which kept the text of two HTML blocks apart.
 */
function bms_generated_text_old_seo_clean_title(string $title, bool $blocks): string
{
    $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $title = trim(strip_tags($blocks ? bms_generated_text_old_block_spaces($title) : $title));
    $title = preg_replace('/\s+/u', ' ', $title) ?? $title;
    return trim($title);
}

/** v0.8.7's bms_seo_title_lower(). */
function bms_generated_text_old_lower(string $title): string
{
    return function_exists('mb_strtolower') ? mb_strtolower($title, 'UTF-8') : strtolower($title);
}

/** v0.8.7's bms_seo_site_title(); $blocks as for bms_generated_text_old_seo_clean_title(). */
function bms_generated_text_old_site_title(bool $blocks): string
{
    $siteTitle = bms_generated_text_old_seo_clean_title((string)bms_setting_or_config('site_name'), $blocks);
    return $siteTitle !== '' ? $siteTitle : 'Bonumark Stream';
}

/**
 * v0.8.7's bms_seo_strip_site_title() for the site's own title; $blocks as
 * for bms_generated_text_old_seo_clean_title().
 */
function bms_generated_text_old_strip_site_title(string $title, bool $blocks): string
{
    $title = bms_generated_text_old_seo_clean_title($title, $blocks);
    $siteTitle = bms_generated_text_old_seo_clean_title(bms_generated_text_old_site_title($blocks), $blocks);
    if ($title === '' || $siteTitle === '') {
        return $title;
    }

    $separators = [' | ', ' - ', ' – ', ' — ', ' · ', ' • ', ': '];
    $changed = true;
    while ($changed && $title !== '') {
        $changed = false;
        foreach ($separators as $separator) {
            $suffix = $separator . $siteTitle;
            $prefix = $siteTitle . $separator;
            $titleLower = bms_generated_text_old_lower($title);
            $suffixLower = bms_generated_text_old_lower($suffix);
            $prefixLower = bms_generated_text_old_lower($prefix);

            if (str_ends_with($titleLower, $suffixLower)) {
                $title = trim((string)(function_exists('mb_substr') ? mb_substr($title, 0, -1 * (function_exists('mb_strlen') ? mb_strlen($suffix) : strlen($suffix)), 'UTF-8') : substr($title, 0, -1 * strlen($suffix))));
                $changed = true;
                break;
            }
            if (str_starts_with($titleLower, $prefixLower)) {
                $title = trim((string)(function_exists('mb_substr') ? mb_substr($title, (function_exists('mb_strlen') ? mb_strlen($prefix) : strlen($prefix)), null, 'UTF-8') : substr($title, strlen($prefix))));
                $changed = true;
                break;
            }
        }
    }

    return bms_generated_text_old_lower($title) === bms_generated_text_old_lower($siteTitle) ? '' : $title;
}

/**
 * v0.8.7's bms_stream_generated_seo_title(): the search title a save
 * stored; $blocks as for bms_generated_text_old_seo_clean_title().
 */
function bms_generated_text_old_seo_title(string $body, string $createdAt, string $featuredMedia, array $media, bool $blocks): string
{
    $postTitle = trim(bms_generated_text_old_post_title($body, $createdAt, $featuredMedia, $media, 70));
    if ($postTitle === '') {
        $postTitle = 'Stream update';
    }

    return bms_generated_text_old_limit(bms_generated_text_old_strip_site_title($postTitle, $blocks), 70, '…');
}

/** v0.8.7's bms_stream_generated_description(): the meta description a save stored. */
function bms_generated_text_old_description(string $body, string $createdAt = '', string $featuredMedia = '', int $limit = 160): string
{
    $text = bms_generated_text_old_clean($body);
    if ($text !== '') {
        return bms_generated_text_old_limit($text, $limit, '…');
    }

    $site = (string)bms_setting_or_config('site_name');
    $time = strtotime($createdAt) ?: time();
    if (trim($featuredMedia) !== '') {
        return 'Media post from ' . $site . ' on ' . date('F j, Y', $time) . '.';
    }
    return 'Short-form stream post from ' . $site . ' on ' . date('F j, Y', $time) . '.';
}

/** v0.8.7's bms_plain_excerpt(): the meta description a Page's save stored. */
function bms_generated_text_old_excerpt(string $text, int $limit = 160): string
{
    $text = bms_generated_text_old_clean($text);
    if ($text === '') {
        return '';
    }
    return bms_generated_text_old_limit($text, $limit, '…');
}

/**
 * What a Stream Post's save gave the generator, worked out from the fields
 * it stored as bms_stream_prepare_metadata_fields() of v0.8.7 worked it out
 * from the fields it was given: [text, created at, featured media, media
 * context]. A post with no text and no media had text made from its place's
 * name, whatever its display mode. A save now uses the place only as the
 * post shows it (bms_place_check_in_text()), but posts saved before keep
 * their titles and descriptions, so they are read here as they were made.
 */
function bms_generated_text_stream_inputs(array $frontMatter, string $body): array
{
    $createdAt = trim((string)($frontMatter['stream_created_at'] ?? $frontMatter['created_at'] ?? $frontMatter['date'] ?? date('Y-m-d H:i:s')));
    $featuredMedia = trim((string)($frontMatter['featured_media'] ?? ''));
    $mediaGallery = bms_normalize_media_gallery($frontMatter['media_gallery'] ?? [], $featuredMedia);
    if ($mediaGallery) {
        $featuredMedia = (string)$mediaGallery[0];
    }
    $text = $body;
    if (trim($text) === '' && $featuredMedia === '') {
        $locationLabel = trim((string)($frontMatter['location_name'] ?? $frontMatter['location_area'] ?? $frontMatter['location_locality'] ?? ''));
        if ($locationLabel !== '') {
            $text = 'Checked in at ' . $locationLabel . '.';
        }
    }
    return [$text, $createdAt, $featuredMedia, bms_stream_media_context_from_path($featuredMedia)];
}

/**
 * The times a Stream Post is known by, as its row $row, its front matter and
 * $createdAt, what bms_generated_text_stream_inputs() gives, hold them. A
 * post with no text of its own to the old generator got a title with a date,
 * the site's own at the time. The full editor of v0.8.7 and earlier then
 * stored a published post's time in UTC in its front matter, which in the
 * evening, west of Greenwich, is the next day. So its other times count too:
 * its date, and those of its row, which are in UTC, on the site's clock.
 *
 * @return list<string>
 */
function bms_generated_text_dates(array $row, array $frontMatter, string $createdAt): array
{
    $dates = [$createdAt, (string)($row['date_published'] ?? ''), (string)($row['published_at'] ?? '')];
    if (is_scalar($frontMatter['date'] ?? null)) {
        $dates[] = (string)$frontMatter['date'];
    }
    foreach (['created_at', 'published_at', 'scheduled_at'] as $column) {
        $time = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', (string)($row[$column] ?? ''), bms_utc_timezone());
        if ($time !== false) {
            $dates[] = $time->setTimezone(bms_site_timezone())->format('Y-m-d H:i:s');
        }
    }
    return array_values(array_unique(array_filter(array_map('trim', $dates), static fn(string $date): bool => $date !== ''))) ?: [''];
}

/**
 * For one row of the posts table, the values to store: field => new value,
 * where 'title', 'description', and 'seo_title' (in the front matter) can
 * appear. Each is one the old generator made from the post's current text,
 * with any of the dates the post is known by (bms_generated_text_dates())
 * where the date is part of it, and the current generator makes differently,
 * now and as it read links before Work 65D; or one that either generator
 * makes as v0.8.5 and earlier spelled it, with a backslash before each
 * quotation mark (bms_text_is_spelled_through_v085()). A post made while the
 * site ran such a version can have one of those, and one that an export of
 * such a site brought, whose three values are all alike. In any other post
 * it is the owner's.
 *
 * With $passedOver, only what migrations 0036 and 0037 passed over before the
 * rule knew it counts: that spelling, and a date other than the one they
 * tried. Any other value the old generator makes is one the owner typed since
 * they ran, such as "Moving day" on "Moving day <em>at last</em>!".
 */
function bms_generated_text_changes(array $row, bool $passedOver = false): array
{
    require_once __DIR__ . '/renderer.php';
    $postType = (string)($row['post_type'] ?? '');
    $body = (string)($row['content_body'] ?? '');
    $frontMatter = json_decode((string)($row['content_front_matter'] ?? ''), true);
    $frontMatter = is_array($frontMatter) ? $frontMatter : [];
    $stored = ['description' => $row['description'] ?? null];
    if ($postType === 'stream') {
        [$text, $createdAt, $featuredMedia, $media] = bms_generated_text_stream_inputs($frontMatter, $body);
        $stored = ['title' => $row['title'] ?? null, 'seo_title' => $frontMatter['seo_title'] ?? null] + $stored;
        // The date is part of a value only where there is no text.
        $dates = bms_generated_text_old_clean($text) === '' ? bms_generated_text_dates($row, $frontMatter, $createdAt) : [$createdAt];
        $old = static fn(string $field, string $date): array => match ($field) {
            'title' => [bms_generated_text_old_post_title($text, $date, $featuredMedia, $media, 70)],
            'seo_title' => [
                bms_generated_text_old_seo_title($text, $date, $featuredMedia, $media, false),
                bms_generated_text_old_seo_title($text, $date, $featuredMedia, $media, true),
            ],
            'description' => [bms_generated_text_old_description($text, $date, $featuredMedia)],
        };
        $new = static fn(string $field, string $date): string => match ($field) {
            'title' => bms_stream_admin_title_from_body($text, $date, $featuredMedia, $media),
            'seo_title' => bms_stream_generated_seo_title($text, $date, $featuredMedia, $media),
            'description' => bms_stream_generated_description($text, $date, $featuredMedia),
        };
    } elseif ($postType === 'page') {
        $createdAt = '';
        $dates = [''];
        $old = static fn(string $field, string $date): array => [bms_generated_text_old_excerpt($body, 160)];
        $new = static fn(string $field, string $date): string => bms_plain_excerpt($body, 160);
    } else {
        return [];
    }

    // The stored name of a photo without text stays as it is: it counts as no
    // title wherever one is shown, by the day the post is shown with
    // (bms_stream_seo_title()), and the next text makes one.
    $name = $postType === 'stream' && bms_stream_clean_text_for_seo($text) === '' ? bms_stream_stored_name_words($featuredMedia) : '';
    $changes = [];
    $spelled = [];
    foreach ($stored as $field => $value) {
        if (!is_string($value) || ($name !== '' && $value === $name)) {
            continue;
        }
        foreach ($dates as $date) {
            $make = static fn(): string => $new($field, $date);
            $current = $make();
            $before = bms_stream_text_made_before_65d($make);
            if ($value === $current || $value === $before) {
                break;
            }
            if (in_array($value, $old($field, $date), true)) {
                if (!$passedOver || $date !== $createdAt) {
                    $changes[$field] = $current;
                }
                break;
            }
            if (bms_text_is_spelled_through_v085($value, [$current, $before], static fn(): array => $old($field, $date))) {
                $spelled[$field] = $current;
                break;
            }
        }
    }
    if ($spelled !== [] && (count($spelled) === 3 || bms_generated_text_made_through_v085($row, $frontMatter))) {
        $changes += $spelled;
    }
    return $changes;
}

/** Whether the post or Page of $row was made while this site ran v0.8.5 or earlier. */
function bms_generated_text_made_through_v085(array $row, array $frontMatter): bool
{
    $made = bms_stream_post_made_at(['created_at' => $row['created_at'] ?? '', 'front_matter' => $frontMatter]);
    return $made !== '' && $made <= bms_left_v085_at();
}

/**
 * Store $set, column => value, in the row of $table whose id is $row['id'],
 * while the row is still the one read: each column in $row holds, byte for
 * byte, what it held then. Returns false, with nothing written, when the row
 * was saved in between, or is gone.
 */
function bms_generated_text_store(PDO $pdo, string $table, array $row, array $set): bool
{
    $where = ['id = ?'];
    $params = [...array_values($set), (int)$row['id']];
    foreach ($row as $column => $value) {
        if ($column !== 'id') {
            $where[] = 'CAST(' . $column . ' AS BINARY) <=> CAST(? AS BINARY)';
            $params[] = $value === null ? null : (string)$value;
        }
    }
    $assignments = implode(', ', array_map(static fn(string $column): string => $column . ' = ?', array_keys($set)));
    $statement = $pdo->prepare('UPDATE ' . $table . ' SET ' . $assignments . ' WHERE ' . implode(' AND ', $where));
    $statement->execute($params);
    // Every value in $set is another one than the row's, so a row that
    // matched was changed.
    return $statement->rowCount() === 1;
}

/**
 * Work out what to store for $row with $changes, column => value and counts,
 * and store it with bms_generated_text_store(). A row saved since it was
 * read is read again with $read, and worked out again from what it holds
 * now; one that is gone is left. Adds what was stored to $counts.
 *
 * @param callable(array<string,mixed>):array{0:array<string,mixed>,1:list<string>} $changes
 * @param callable(int):?array<string,mixed> $read
 * @param array<string,int> $counts
 */
function bms_generated_text_store_changes(PDO $pdo, string $table, ?array $row, callable $changes, callable $read, array &$counts): void
{
    // A row saved again each time it is read is right by its last save.
    for ($attempt = 0; $row !== null && $attempt < 20; $attempt++) {
        [$set, $fields] = $changes($row);
        if ($set === []) {
            return;
        }
        if (bms_generated_text_store($pdo, $table, $row, $set)) {
            foreach ($fields as $field) {
                $counts[$field]++;
            }
            return;
        }
        $row = $read((int)$row['id']);
    }
}

/**
 * What migration 0036's step stores for one row of the posts table: column
 * => value, and the names of the values that change, for its counts;
 * $passedOver as for bms_generated_text_changes().
 *
 * @return array{0:array<string,mixed>,1:list<string>}
 */
function bms_generated_text_post_changes(array $row, bool $passedOver = false): array
{
    require_once __DIR__ . '/sitemap.php';
    $set = [];
    $fields = [];
    $changes = bms_generated_text_changes($row, $passedOver);
    if ($changes === [] && $passedOver) {
        return [[], []];
    }
    if ($changes !== []) {
        $before = (string)$row['content_front_matter'];
        $frontMatter = json_decode($before, true);
        $frontMatter = is_array($frontMatter) ? $frontMatter : [];
        $edited = $frontMatter;
        foreach ($changes as $field => $value) {
            $stored = $field === 'seo_title' ? $frontMatter['seo_title'] : $row[$field];
            if (array_key_exists($field, $edited) && $edited[$field] === $stored) {
                $edited[$field] = $value;
            }
        }
        $encoded = $edited !== $frontMatter ? json_encode($edited, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $before;
        if (!is_string($encoded)) {
            // Front matter that cannot be written again keeps every
            // value, so the columns keep theirs too.
            $changes = [];
            $encoded = $before;
        }
        foreach ($changes as $field => $value) {
            if ($field !== 'seo_title') {
                $row[$field] = $value;
                $set[$field] = $value;
            }
            $fields[] = $field;
        }
        if ($encoded !== $before) {
            $row['content_front_matter'] = $encoded;
            $set['content_front_matter'] = $encoded;
            $body = (string)$row['content_body'];
            if (hash_equals((string)($row['content_hash'] ?? ''), hash('sha256', $body . "\n" . $before))) {
                $set['content_hash'] = hash('sha256', $body . "\n" . $encoded);
            }
        }
    }
    // The sitemap's choice reads the post as it now stands. A post
    // with no stored place yet gets one, this with it, when a list
    // is next read.
    if ($row['in_sitemap'] !== null) {
        $listed = bms_stream_sitemap_lists(bms_database_row_to_content_page($row)) ? 1 : 0;
        if ($listed !== (int)$row['in_sitemap']) {
            $fields[] = 'in_sitemap';
            $set['in_sitemap'] = $listed;
        }
    }
    return [$set, $fields];
}

/**
 * Migration 0036's PHP step. Reads the posts table in batches of $batch
 * rows by id, so an archive of any size takes constant memory. For each
 * post and Page it stores the values bms_generated_text_changes() gives:
 * the title and description in their columns, and in the front matter,
 * where a save stores them too, along with the search title. The content
 * hash follows the front matter, as a save computes it, if it matched
 * before. Then it stores whether the sitemap lists the post, where that
 * changed. A post saved while the step runs keeps what that save stored: it
 * is written only while it is as it was read, and otherwise read again.
 * Repeating it changes nothing more. With $passedOver, as migration 0045
 * runs it, it changes only what it passed over before
 * (bms_generated_text_changes()), and the sitemap's choice only for those
 * posts. Returns how many values it changed: ['title' => n, 'seo_title' => n,
 * 'description' => n, 'in_sitemap' => n].
 */
function bms_generated_text_migrate(PDO $pdo, string $prefix, int $batch = 500, bool $passedOver = false): array
{
    require_once __DIR__ . '/sitemap.php';
    bms_setting_forget();
    bms_apply_site_timezone();

    $table = '`' . $prefix . 'posts`';
    $columns = 'SELECT id, author_id, title, slug, status, post_type, description, content_body, content_front_matter, content_hash, markdown_path, date_published, created_at, updated_at, published_at, scheduled_at, in_sitemap FROM ' . $table;
    $select = $pdo->prepare($columns . ' WHERE id > ? ORDER BY id LIMIT ' . max(1, $batch));
    $one = $pdo->prepare($columns . ' WHERE id = ?');
    $read = static function (int $id) use ($one): ?array {
        $one->execute([$id]);
        $row = $one->fetch(PDO::FETCH_ASSOC);
        $one->closeCursor();
        return is_array($row) ? $row : null;
    };
    $counts = ['title' => 0, 'seo_title' => 0, 'description' => 0, 'in_sitemap' => 0];
    $after = 0;
    while (true) {
        $select->execute([$after]);
        $rows = $select->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return $counts;
        }
        foreach ($rows as $row) {
            $after = (int)$row['id'];
            bms_generated_text_store_changes($pdo, $table, $row, static fn(array $row): array => bms_generated_text_post_changes($row, $passedOver), $read, $counts);
        }
    }
}
