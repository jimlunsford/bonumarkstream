<?php
/**
 * Stream order equivalence: HTTP regression test (Work 52).
 *
 * Home, the archive, the feeds, the sitemap, search, and Admin -> Content
 * read their posts one page at a time from the database. They must list the
 * same posts in the same order as before, when PHP loaded every post and
 * sorted it with bms_sort_stream_posts().
 *
 * A disposable install in America/New_York holds about seventy posts that
 * exercise every rule of that order: scheduled times from the column and
 * from the front matter, published times on both sides of the v0.5.23
 * storage cutover, including times a daylight saving change skips or
 * repeats, creation times in each stored form, ties settled by file name and
 * then by the database order, values only PHP reads (an ISO 8601 time, a
 * zero date, a missing Markdown path), replies to remote posts, pinned
 * posts, drafts, scheduled posts, and Trash. Every page of Home, the
 * archive, both feeds, the sitemap, search, and each Admin -> Content tab,
 * sort, and search is fetched over HTTP, and the posts it lists are compared
 * with the posts the pre-Work 52 code lists for the same data, computed
 * inside the install: Home, the archive, the feeds, and search over every
 * record of bms_list_content_records() sorted with bms_sort_stream_posts(),
 * as the functions Work 53 removed with Static Site Export's full-array
 * path computed them (they are kept here as the reference),
 * bms_render_xml_sitemap() over those records, and the Admin -> Content
 * filtering and sorting as it was.
 *
 * Pinned posts (Work 62C): Home lists them first, the most recently pinned
 * first and, of two pinned at the same moment, the one added later; a
 * pinned post saved again keeps its pin and the time it was pinned, and one
 * moved back to drafts loses both, staying unpinned when it is published
 * again. Local Places, on a second site: a post published at a place shows
 * the place's name and city on Home, its page, the archive and search, and
 * no public page, feed or sitemap gives the place's coordinates.
 *
 * BMS_EQUIVALENCE_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. BMS_EQUIVALENCE_REPORT
 * optionally names a directory that receives every list fetched over HTTP,
 * so the lists of two trees can be compared. Requires BMS_DB_HOST,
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

$source = (string)getenv('BMS_EQUIVALENCE_TEST_SOURCE') ?: dirname(__DIR__);
$reportDirectory = (string)getenv('BMS_EQUIVALENCE_REPORT');
const EQUIVALENCE_PER_PAGE = 7;
const EQUIVALENCE_TIMEZONE = 'America/New_York';
const EQUIVALENCE_CUTOVER = '2024-06-01 00:00:00';
// Text copied from a post finds it, in any script, as before; how the two
// lowercase differs is reported in
// docs/development/history/upgrading-v0.8.7-to-v0.8.13.md.
const EQUIVALENCE_SEARCHES = ['ordinary', 'tide report', 'water harbor', 'zebulon', '100%', 'snake_case', 'wow!', 'CAFÉ', 'zephyr', 'c:\\temp', 'İstanbul', 'ΟΔΟΣ', 'ᲐᲑᲒ', 'nothing matches this', ''];
const EQUIVALENCE_ADMIN_SEARCHES = ['', 'ordinary', 'CAFÉ', '100%', 'zebulon'];

/** The posts of the fixture: slug => columns that differ from an ordinary published post. */
function equivalence_fixture_posts(): array
{
    $posts = [
        // Published on the UTC clock, after the cutover.
        'june-ten' => ['published_at' => '2024-06-10 12:00:00'],
        'june-nine' => ['published_at' => '2024-06-09 08:30:00', 'is_pinned' => 1, 'pinned_at' => '2024-07-03 10:00:00'],
        'june-eight-morning' => ['published_at' => '2024-06-08 05:00:00'],
        'edited-scheduled' => ['published_at' => '2024-06-01 00:30:00', 'front' => ['scheduled_at' => '2024-06-08 06:00:00']],
        'scheduler-published' => ['published_at' => '2024-06-07 15:00:00', 'scheduled_at' => '2024-06-07 15:00:00', 'front' => ['scheduled_at' => '2024-06-07 15:00:00', 'stream_created_at' => '2024-06-07 15:00:00']],
        'iso-scheduled' => ['published_at' => '2024-06-02 00:00:00', 'front' => ['scheduled_at' => '2024-06-06T10:00:00Z']],
        'space-scheduled' => ['published_at' => '2024-06-03 10:00:00', 'front' => ['scheduled_at' => ' ']],
        'tab-scheduled' => ['published_at' => '2024-06-03 11:00:00', 'front' => ['scheduled_at' => "\t"]],
        'bool-scheduled' => ['published_at' => '2024-06-03 12:00:00', 'front' => ['scheduled_at' => false]],
        'reply-one' => ['published_at' => '2024-06-06 18:00:00', 'reply' => true],
        'tie-alpha' => ['published_at' => '2024-06-05 09:00:00'],
        'tie-beta' => ['published_at' => '2024-06-05 09:00:00'],
        'tie-gamma' => ['published_at' => '2024-06-05 09:00:00'],
        'tie-delta' => ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => null],
        'tie-folder' => ['published_at' => '2024-06-05 09:00:00', 'markdown_path' => 'content/published/'],
        'dup-one' => ['published_at' => '2024-06-04 09:00:00', 'markdown_path' => 'content/published/dup.md', 'created_at' => '2024-05-01 00:00:00'],
        'dup-two' => ['published_at' => '2024-06-04 09:00:00', 'markdown_path' => 'content/imported/dup.md', 'created_at' => '2024-05-02 00:00:00'],
        'pub-null' => ['published_at' => null, 'front' => ['stream_created_at' => '2024-06-02 09:15:00']],
        'u-first' => ['published_at' => '2024-06-01 01:00:00'],
        'noindex-post' => ['published_at' => '2024-06-12 10:00:00', 'front' => ['robots' => 'noindex,follow']],
        'media-only' => ['published_at' => '2024-06-12 11:00:00', 'content_body' => '', 'front' => ['featured_media' => '/media/photo.jpg']],
        // Search looks in the address, the description and the text, joined,
        // and not in the Internal title: 'zebulon' is in this title alone.
        'morning-tide' => ['published_at' => '2024-06-13 07:00:00', 'title' => 'Morning tide', 'slug_override' => 'report-on-the-water', 'description' => 'Harbor notes'],
        'internal-named' => ['published_at' => '2024-06-13 07:30:00', 'title' => 'Zebulon second call'],
        'percent' => ['published_at' => '2024-06-13 08:00:00', 'content_body' => "\nWe gave 100% effort, wow!\n"],
        'percent-word' => ['published_at' => '2024-06-13 09:00:00', 'content_body' => "\nA 100 percent ordinary day.\n"],
        'snake' => ['published_at' => '2024-06-13 10:00:00', 'content_body' => "\nThe snake_case value.\n"],
        'snake-x' => ['published_at' => '2024-06-13 11:00:00', 'content_body' => "\nThe snakeXcase value.\n"],
        'cafe' => ['published_at' => '2024-06-13 12:00:00', 'content_body' => "\nCafé ZEPHYR notes in C:\\temp.\n"],
        'scripts' => ['published_at' => '2024-06-13 13:00:00', 'content_body' => "\nİstanbul, ΟΔΟΣ, \u{03B4}\u{03C1}\u{03CC}\u{03BC}\u{03BF}\u{03C2}, and ᲐᲑᲒ.\n"],
        // Published on the site's clock, before the cutover.
        'late-may' => ['published_at' => '2024-05-31 23:00:00'],
        'fallback-early' => ['published_at' => '2023-11-05 01:10:00'],
        'fallback-mid' => ['published_at' => '2023-11-05 01:30:00', 'is_pinned' => 1, 'pinned_at' => '2024-07-02 10:00:00'],
        'fallback-last' => ['published_at' => '2023-11-05 01:59:59'],
        'fallback-after' => ['published_at' => '2023-11-05 02:00:00'],
        'gap-before' => ['published_at' => '2023-03-12 01:59:59'],
        'gap-inside' => ['published_at' => '2023-03-12 02:30:00'],
        'gap-after' => ['published_at' => '2023-03-12 03:00:00', 'is_pinned' => 1, 'pinned_at' => '2024-07-02 10:00:00'],
        'moon' => ['published_at' => '1969-07-20 20:17:00'],
        'new-year' => ['published_at' => '2010-01-01 00:00:00'],
        'reply-two' => ['published_at' => '2022-01-01 12:00:00', 'reply' => true],
        'zero-date' => ['published_at' => '0000-00-00 00:00:00'],
        // Drafts, sorted in Admin by their creation time.
        'draft-canon' => ['status' => 'draft', 'published_at' => null, 'front' => ['stream_created_at' => '2024-06-03 08:00:00']],
        'draft-date' => ['status' => 'draft', 'published_at' => null, 'front' => ['stream_created_at' => '2024-06-04']],
        'draft-iso' => ['status' => 'draft', 'published_at' => null, 'front' => ['stream_created_at' => '2024-06-05T10:00:00']],
        'draft-empty' => ['status' => 'draft', 'published_at' => '2024-05-01 10:00:00', 'front' => ['stream_created_at' => '']],
        'draft-empty-nopub' => ['status' => 'draft', 'published_at' => null, 'date_published' => '2024-02-02', 'front' => ['stream_created_at' => '']],
        'draft-missing' => ['status' => 'draft', 'published_at' => null, 'created_at' => '2024-03-03 03:03:03', 'front' => []],
        'draft-number' => ['status' => 'draft', 'published_at' => null, 'front' => ['stream_created_at' => 20240101]],
        'draft-shout' => ['status' => 'draft', 'published_at' => null, 'content_body' => "\nCAFÉ in capitals, and 100% sure.\n", 'front' => ['stream_created_at' => '2024-06-03 08:00:00']],
        'draft-gap' => ['status' => 'draft', 'published_at' => null, 'front' => ['stream_created_at' => '2023-03-12 02:30:00']],
        // Scheduled posts.
        'sched-a' => ['status' => 'scheduled', 'published_at' => null, 'scheduled_at' => '2030-01-02 10:00:00', 'front' => ['scheduled_at' => '2030-01-02 10:00:00']],
        'sched-b' => ['status' => 'scheduled', 'published_at' => null, 'scheduled_at' => '2030-01-01 10:00:00', 'front' => ['scheduled_at' => '2030-01-01 10:00:00']],
        'sched-c' => ['status' => 'scheduled', 'published_at' => null, 'front' => ['scheduled_at' => '2030-01-03 10:00:00']],
        'sched-d' => ['status' => 'scheduled', 'published_at' => null, 'front' => ['stream_created_at' => '2029-12-31 23:00:00']],
    ];
    // Ordinary posts, enough for several archive pages.
    for ($index = 1; $index <= 16; $index++) {
        $posts[sprintf('filler-%02d', $index)] = ['published_at' => gmdate('Y-m-d H:i:s', strtotime('2024-06-14 00:00:00 UTC') + $index * 7919)];
    }
    return $posts;
}

function equivalence_seed(string $site): void
{
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        // A zero date is stored the way an older server stored it.
        $pdo->exec("SET SESSION sql_mode = ''");
        $columns = ['author_id', 'title', 'slug', 'status', 'post_type', 'description', 'content_body', 'content_front_matter', 'category', 'category_slug', 'markdown_path', 'html_path', 'date_published', 'scheduled_at', 'content_hash', 'created_at', 'updated_at', 'published_at', 'is_pinned', 'pinned_at'];
        $insert = $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')');
        $reply = $pdo->prepare('INSERT INTO `' . $prefix . "activitypub_reply_targets` (post_id, remote_object_id, remote_actor_id, actor_uri, in_reply_to_uri, created_at, updated_at) VALUES (?, ?, 1, 'https://remote.example/users/a', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $sequence = 0;
        foreach ($arguments['posts'] as $slug => $post) {
            $sequence++;
            $status = (string)($post['status'] ?? 'published');
            $realSlug = (string)($post['slug_override'] ?? $slug);
            $section = $status === 'published' ? 'published' : ($status === 'scheduled' ? 'scheduled' : 'drafts');
            $front = array_merge(['title' => $realSlug, 'slug' => $realSlug, 'description' => '', 'featured_media' => '', 'scheduled_at' => '', 'robots' => ''], (array)($post['front'] ?? []));
            $publishedAt = array_key_exists('published_at', $post) ? $post['published_at'] : '2024-06-01 12:00:00';
            $row = [
                $owner,
                (string)($post['title'] ?? ucwords(str_replace('-', ' ', $slug))),
                $realSlug,
                $status,
                'stream',
                (string)($post['description'] ?? ''),
                array_key_exists('content_body', $post) ? $post['content_body'] : "\nAn ordinary note numbered " . $sequence . ".\n",
                json_encode($front, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
                'Stream',
                'stream',
                array_key_exists('markdown_path', $post) ? $post['markdown_path'] : 'content/' . $section . '/' . $realSlug . '.md',
                null,
                $post['date_published'] ?? ($publishedAt !== null && $publishedAt !== '0000-00-00 00:00:00' ? substr((string)$publishedAt, 0, 10) : null),
                $post['scheduled_at'] ?? null,
                'x',
                $post['created_at'] ?? gmdate('Y-m-d H:i:s', strtotime('2024-01-01 00:00:00 UTC') + $sequence * 3600),
                gmdate('Y-m-d H:i:s', strtotime('2024-07-01 00:00:00 UTC') + $sequence * 60),
                $publishedAt,
                (int)($post['is_pinned'] ?? 0),
                $post['pinned_at'] ?? null,
            ];
            $insert->execute($row);
            $id = (int)$pdo->lastInsertId();
            if (!empty($post['reply'])) {
                $reply->execute([$id, $id, 'https://remote.example/notes/' . $id]);
            }
        }
        $page = $pdo->prepare('INSERT INTO `' . $prefix . "posts` (author_id, title, slug, status, post_type, description, content_body, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at) VALUES (?, ?, ?, ?, 'page', '', ?, ?, 'Page', 'page', ?, '2024-05-05', 'x', '2024-05-05 00:00:00', ?, ?)");
        $page->execute([$owner, 'About', 'about', 'published', "\nAbout this site.\n", '{}', 'content/pages/published/about.md', '2024-07-09 00:00:00', '2024-05-05 00:00:00']);
        $page->execute([$owner, 'Hidden page', 'hidden-page', 'published', "\nNot for search engines.\n", '{"robots":"noindex"}', 'content/pages/published/hidden-page.md', '2024-07-08 00:00:00', '2024-05-06 00:00:00']);
        $page->execute([$owner, 'Draft page', 'draft-page', 'draft', "\nUnfinished.\n", '{}', 'content/pages/drafts/draft-page.md', '2024-07-07 00:00:00', null]);
        $trash = $pdo->prepare('INSERT INTO `' . $prefix . "trash` (title, slug, original_status, original_filename, trash_filename, markdown_path, post_type, content_body, content_front_matter, content_source, content_hash, original_author_id, deleted_by, deleted_at) VALUES (?, ?, 'draft', ?, ?, ?, 'stream', ?, ?, 'database', 'x', ?, ?, ?)");
        foreach ([['Trashed one', '2024-07-01 10:00:00', 'An ordinary thing.'], ['Trashed two', '2024-07-01 10:00:00', 'CAFÉ thing.'], ['Trashed three', '2024-07-02 10:00:00', 'Another ordinary thing.']] as $index => [$title, $deleted, $body]) {
            $slug = 'trashed-' . ($index + 1);
            $trash->execute([$title, $slug, $slug . '.md', $slug . '.md', 'content/trash/' . $slug . '.md', "\n" . $body . "\n", '{"description":"Trashed"}', $owner, $owner, $deleted]);
        }
        $setting = $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)');
        foreach ($arguments['settings'] as $key => $value) {
            $setting->execute([$key, (string)$value]);
        }
        bts_out(true);
        PHP, ['posts' => equivalence_fixture_posts(), 'settings' => [
            'stream_posts_per_page' => EQUIVALENCE_PER_PAGE,
            'stream_published_at_utc_cutover' => EQUIVALENCE_CUTOVER,
            'sitemap_include_profiles' => '1',
        ]]);
}

/** The data-stream-url of every Stream card in a document, in order. */
function equivalence_card_urls(string $html): array
{
    preg_match_all('/<article\b[^>]*\bdata-stream-card\b[^>]*\bdata-stream-url="([^"]*)"/', $html, $matches);
    return array_map(static fn(string $url): string => html_entity_decode($url, ENT_QUOTES, 'UTF-8'), $matches[1]);
}

/** A URL as a path, so lists from different ports compare. */
function equivalence_path(string $url): string
{
    $path = (string)parse_url($url, PHP_URL_PATH);
    $query = (string)parse_url($url, PHP_URL_QUERY);
    return $path . ($query !== '' ? '?' . $query : '');
}

/** The Load More link of a document, as a path, or ''. */
function equivalence_older_url(string $html): string
{
    if (preg_match('/<div class="pagination-older"><a href="([^"]*)"/', $html, $match) !== 1) {
        return '';
    }
    return equivalence_path(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'));
}

/** <link> of each feed item, and <loc> and <lastmod> of each sitemap entry. */
function equivalence_xml_list(string $xml, string $mode): array
{
    $document = new DOMDocument();
    if (!@$document->loadXML($xml)) {
        return ['(not XML)'];
    }
    $list = [];
    if ($mode === 'feed') {
        foreach ($document->getElementsByTagName('item') as $item) {
            $list[] = equivalence_path((string)$item->getElementsByTagName('link')->item(0)?->textContent);
        }
        return $list;
    }
    foreach ($document->getElementsByTagName('url') as $entry) {
        $list[] = equivalence_path((string)$entry->getElementsByTagName('loc')->item(0)?->textContent)
            . ' ' . (string)$entry->getElementsByTagName('lastmod')->item(0)?->textContent;
    }
    return $list;
}

/** The selection value (type|file or trash|id) of every Admin -> Content record, in order. */
function equivalence_admin_items(string $html): array
{
    preg_match_all('/name="selected\[\]" value="([^"]*)"/', $html, $matches);
    return array_map(static fn(string $value): string => html_entity_decode($value, ENT_QUOTES, 'UTF-8'), $matches[1]);
}

function equivalence_admin_next(string $html): string
{
    if (preg_match('/<a class="button-link secondary" rel="next" href="([^"]*)"/', $html, $match) !== 1) {
        return '';
    }
    return equivalence_path(html_entity_decode($match[1], ENT_QUOTES, 'UTF-8'));
}

/** Every list fetched over HTTP: name => list. */
function equivalence_http_lists(string $site, array $owner): array
{
    $lists = [];
    $visitor = [];
    $get = static function (string $path, array $cookies = []) use ($site): array {
        $response = bts_request($site, $path, $cookies);
        if ($response['status'] !== 200) {
            throw new RuntimeException($path . ' answered HTTP ' . $response['status']);
        }
        return $response;
    };

    $home = $get('/');
    $lists['home'] = equivalence_card_urls($home['body']);
    // The archive, by its page addresses and by following Load More.
    $lists['archive /stream/'] = equivalence_card_urls($get('/stream/')['body']);
    $followed = [];
    $path = equivalence_older_url($home['body']);
    for ($guard = 0; $path !== '' && $guard < 50; $guard++) {
        $page = $get($path)['body'];
        $followed[] = $path;
        $lists['Load More ' . $path] = equivalence_card_urls($page);
        $path = equivalence_older_url($page);
    }
    $lists['Load More links'] = $followed;
    for ($number = 1; $number <= count($followed) + 2; $number++) {
        $lists['archive /stream/page/' . $number . '/'] = equivalence_card_urls($get('/stream/page/' . $number . '/')['body']);
    }
    $lists['feed.xml'] = equivalence_xml_list($get('/feed.xml')['body'], 'feed');
    $lists['stream/feed.xml'] = equivalence_xml_list($get('/stream/feed.xml')['body'], 'feed');
    $lists['sitemap.xml'] = equivalence_xml_list($get('/sitemap.xml')['body'], 'sitemap');
    foreach (EQUIVALENCE_SEARCHES as $query) {
        $results = [];
        $path = '/search.php?q=' . rawurlencode($query);
        for ($guard = 0; $path !== '' && $guard < 50; $guard++) {
            $page = $get($path)['body'];
            $results = array_merge($results, equivalence_card_urls($page));
            $path = equivalence_older_url($page);
        }
        $lists['search "' . $query . '"'] = $results;
    }
    foreach (['all', 'draft', 'scheduled', 'published', 'pinned', 'trash'] as $status) {
        foreach (['date_desc', 'date_asc'] as $sort) {
            foreach (EQUIVALENCE_ADMIN_SEARCHES as $query) {
                $items = [];
                $path = '/admin/content.php?' . http_build_query(['status' => $status, 'sort' => $sort, 'q' => $query]);
                for ($guard = 0; $path !== '' && $guard < 50; $guard++) {
                    $page = $get($path, $owner)['body'];
                    $items = array_merge($items, equivalence_admin_items($page));
                    $path = equivalence_admin_next($page);
                }
                $lists['admin ' . $status . ' ' . $sort . ' "' . $query . '"'] = $items;
            }
        }
    }
    return $lists;
}

/** The same lists, from the functions the pre-Work 52 code used, computed inside the install. */
function equivalence_expected_lists(string $site, int $archivePages): array
{
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/routes.php';
        require_once __DIR__ . '/_bonumark_stream/app/auth.php';
        $cards = static function (string $html): array {
            preg_match_all('/<article\b[^>]*\bdata-stream-card\b[^>]*\bdata-stream-url="([^"]*)"/', $html, $matches);
            return array_map(static fn(string $url): string => html_entity_decode($url, ENT_QUOTES, 'UTF-8'), $matches[1]);
        };
        $path = static function (string $url): string {
            $query = (string)parse_url($url, PHP_URL_QUERY);
            return (string)parse_url($url, PHP_URL_PATH) . ($query !== '' ? '?' . $query : '');
        };
        $xml = static function (string $text, string $mode) use ($path): array {
            $document = new DOMDocument();
            $document->loadXML($text);
            $list = [];
            if ($mode === 'feed') {
                foreach ($document->getElementsByTagName('item') as $item) {
                    $list[] = $path((string)$item->getElementsByTagName('link')->item(0)?->textContent);
                }
                return $list;
            }
            foreach ($document->getElementsByTagName('url') as $entry) {
                $list[] = $path((string)$entry->getElementsByTagName('loc')->item(0)?->textContent) . ' ' . (string)$entry->getElementsByTagName('lastmod')->item(0)?->textContent;
            }
            return $list;
        };
        // The reference: every record loaded and sorted in PHP, as
        // bms_render_stream_index(), bms_render_rss_feed(), and
        // bms_filter_stream_posts_for_search() did before Work 53 removed
        // them, but for the Internal title, which search leaves out since
        // Work 78.
        $streamIndex = static function (array $pages, int $pageNumber, string $context): string {
            $perPage = bms_stream_posts_per_page();
            $all = bms_sort_stream_posts(bms_filter_main_stream_posts($pages));
            $totalPages = max(1, (int)ceil(count($all) / max(1, $perPage)));
            $pageNumber = min(max(1, $pageNumber), $totalPages);
            return bms_render_stream_index_view(array_slice($all, ($pageNumber - 1) * $perPage, $perPage), count($all), false, $pageNumber, $totalPages, $context);
        };
        $rssFeed = static fn(array $pages, string $type): string => bms_render_rss_feed_items(array_slice(bms_sort_stream_posts(bms_filter_stream_posts($pages)), 0, bms_rss_feed_item_count()), $type);
        $search = static function (array $pages, string $query): array {
            $needle = mb_strtolower(trim($query));
            return array_values(array_filter(bms_sort_stream_posts(bms_filter_stream_posts($pages)), static function (array $page) use ($needle): bool {
                $haystack = mb_strtolower(implode(' ', [(string)($page['slug'] ?? ''), (string)($page['description'] ?? ''), (string)($page['body'] ?? '')]));
                return $needle !== '' && str_contains($haystack, $needle);
            }));
        };
        $published = bms_list_content_records('published');
        $lists = [];
        $lists['home'] = $cards($streamIndex($published, 1, 'home'));
        $lists['archive /stream/'] = $cards($streamIndex($published, 1, 'archive'));
        for ($number = 1; $number <= $arguments['archive_pages'] + 2; $number++) {
            $lists['archive /stream/page/' . $number . '/'] = $cards($streamIndex($published, $number, 'archive'));
        }
        $lists['feed.xml'] = $xml($rssFeed($published, 'root'), 'feed');
        $lists['stream/feed.xml'] = $xml($rssFeed($published, 'stream'), 'feed');
        $lists['sitemap.xml'] = $xml(bms_render_xml_sitemap($published, bms_list_page_records('published')), 'sitemap');
        foreach ($arguments['searches'] as $query) {
            $lists['search "' . $query . '"'] = array_map(static fn(array $post): string => bms_stream_url_for_post($post), $search($published, $query));
        }

        // Admin -> Content as it filtered and sorted before Work 52.
        $drafts = bms_filter_stream_posts(bms_list_content_records('drafts'));
        $scheduled = bms_filter_stream_posts(bms_list_content_records('scheduled'));
        $publishedPosts = bms_filter_stream_posts($published);
        $trash = bms_filter_stream_posts(bms_list_trash_items());
        $all = [];
        foreach ([['draft', $drafts], ['scheduled', $scheduled], ['published', $publishedPosts]] as [$status, $items]) {
            foreach ($items as $item) {
                $item['content_status'] = $status;
                $all[] = $item;
            }
        }
        foreach (['all', 'draft', 'scheduled', 'published', 'pinned', 'trash'] as $status) {
            foreach (['date_desc', 'date_asc'] as $sort) {
                foreach ($arguments['admin_searches'] as $q) {
                    $items = array_values(array_filter($status === 'trash' ? $trash : $all, static function (array $item) use ($status, $q): bool {
                        $itemStatus = (string)($item['content_status'] ?? 'draft');
                        if ($status === 'pinned') {
                            if (!bms_is_pinned_stream_post($item)) {
                                return false;
                            }
                        } elseif ($status !== 'all' && $itemStatus !== $status) {
                            return false;
                        }
                        if ($q !== '') {
                            $haystack = strtolower(implode(' ', [(string)($item['title'] ?? ''), (string)($item['description'] ?? ''), (string)($item['body'] ?? ''), (string)($item['slug'] ?? '')]));
                            if (!str_contains($haystack, strtolower($q))) {
                                return false;
                            }
                        }
                        return true;
                    }));
                    if ($status === 'trash') {
                        usort($items, static function (array $a, array $b) use ($sort): int {
                            $left = (string)($a['deleted_at'] ?? $a['date'] ?? '');
                            $right = (string)($b['deleted_at'] ?? $b['date'] ?? '');
                            return $sort === 'date_asc' ? strcmp($left, $right) : strcmp($right, $left);
                        });
                    } elseif ($status === 'pinned') {
                        usort($items, static fn(array $left, array $right): int => strcmp((string)($right['pinned_at'] ?? ''), (string)($left['pinned_at'] ?? '')));
                    } else {
                        $items = bms_sort_stream_posts($items);
                        if ($sort === 'date_asc') {
                            $items = array_reverse($items);
                        }
                    }
                    $lists['admin ' . $status . ' ' . $sort . ' "' . $q . '"'] = array_map(static function (array $item): string {
                        $itemStatus = (string)($item['content_status'] ?? 'draft');
                        $type = $itemStatus === 'published' ? 'published' : ($itemStatus === 'scheduled' ? 'scheduled' : ($itemStatus === 'trash' ? 'trash' : 'draft'));
                        // Admin selects a post by its id (Work 65F).
                        return $type . '|' . ($type === 'trash' ? (string)(int)$item['trash_id'] : (string)(int)($item['post_id'] ?? 0));
                    }, $items);
                }
            }
        }
        bts_out($lists);
        PHP, ['archive_pages' => $archivePages, 'searches' => EQUIVALENCE_SEARCHES, 'admin_searches' => EQUIVALENCE_ADMIN_SEARCHES]);
}

/**
 * The sitemap read as a sitemap index: with the URL limit lowered by the
 * test's router hook, sitemap.xml lists files whose URLs, read in order,
 * are the URLs of the whole sitemap.
 */
function equivalence_sitemap_index(string $site, int $limit): array
{
    $visitor = [];
    $headers = ['headers' => ['X-Bms-Sitemap-Limit: ' . $limit]];
    $index = bts_request($site, '/sitemap.xml', $visitor, null, $headers);
    $document = new DOMDocument();
    $files = [];
    if ($index['status'] === 200 && @$document->loadXML($index['body']) && $document->documentElement?->localName === 'sitemapindex') {
        foreach ($document->getElementsByTagName('loc') as $loc) {
            $files[] = equivalence_path((string)$loc->textContent);
        }
    }
    $entries = [];
    foreach ($files as $file) {
        $response = bts_request($site, $file, $visitor, null, $headers);
        $entries = array_merge($entries, $response['status'] === 200 ? equivalence_xml_list($response['body'], 'sitemap') : ['HTTP ' . $response['status']]);
    }
    $past = bts_request($site, '/sitemap.xml?page=' . (count($files) + 1), $visitor, null, $headers);
    return ['files' => $files, 'entries' => $entries, 'past_status' => $past['status']];
}

bts_section('Stream order equivalence', static function () use ($source, $reportDirectory): void {
    // The router hook lowers the sitemap's URL limit for requests that ask.
    $hook = sys_get_temp_dir() . '/bms-equivalence-hook-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($hook, "<?php\nif (isset(\$_SERVER['HTTP_X_BMS_SITEMAP_LIMIT'])) {\n    define('BMS_SITEMAP_URL_LIMIT', (int)\$_SERVER['HTTP_X_BMS_SITEMAP_LIMIT']);\n}\n");
    $site = bts_site_start(['source' => $source, 'timezone' => EQUIVALENCE_TIMEZONE, 'request_hook' => $hook]);
    equivalence_seed($site);
    $owner = bts_login($site);
    $actual = equivalence_http_lists($site, $owner);
    $archivePages = count($actual['Load More links']);
    $expected = equivalence_expected_lists($site, $archivePages);

    bts_check($archivePages >= 5, 'The archive spans several pages (' . ($archivePages + 1) . ')');
    bts_check(count($actual['home']) > EQUIVALENCE_PER_PAGE, 'Home shows its pinned posts above the first page (' . count($actual['home']) . ' cards)');
    // The order of the pinned posts, from the fixture's pinned times: the
    // most recently pinned first, then of two pinned at the same moment the
    // one added later.
    $pinnedFirst = array_map(static fn(string $url): string => basename(rtrim($url, '/')), array_slice($actual['home'], 0, 3));
    bts_check($pinnedFirst === ['june-nine', 'gap-after', 'fallback-mid'], 'Home lists its pinned posts first, the most recently pinned first, and of two pinned at the same moment the one added later (' . implode(', ', $pinnedFirst) . ')');
    foreach ($expected as $name => $list) {
        $ok = bts_check(($actual[$name] ?? null) === $list, $name . ' lists the same ' . count($list) . ' posts in the same order');
        if (!$ok) {
            fwrite(STDOUT, '  expected: ' . json_encode($list, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
            fwrite(STDOUT, '  actual:   ' . json_encode($actual[$name] ?? null, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
    }
    // The archive's page addresses and its Load More pages agree.
    $byLink = [];
    foreach ($actual['Load More links'] as $link) {
        $byLink = array_merge($byLink, $actual['Load More ' . $link]);
    }
    $byNumber = [];
    for ($number = 2; $number <= $archivePages + 1; $number++) {
        $byNumber = array_merge($byNumber, $actual['archive /stream/page/' . $number . '/']);
    }
    bts_check($byLink === $byNumber, 'Load More reaches the same posts as /stream/page/N/');
    bts_check($actual['archive /stream/page/' . ($archivePages + 2) . '/'] === $actual['archive /stream/page/' . ($archivePages + 1) . '/'], 'A page past the last shows the last page');

    // Search shows how many posts match in all, and a page past the last
    // shows the last page, as the archive does.
    if (is_file($source . '/_bonumark_stream/app/stream-order.php')) {
        $visitor = [];
        $first = bts_request($site, '/search.php?q=ordinary', $visitor)['body'];
        $count = preg_match('/([0-9]+) results? for/', $first, $match) === 1 ? (int)$match[1] : -1;
        bts_check($count === count($expected['search "ordinary"']), 'Search says how many posts match in all (' . $count . ')');
        $pages = (int)ceil($count / EQUIVALENCE_PER_PAGE);
        $last = equivalence_card_urls(bts_request($site, '/search.php?q=ordinary&page=' . $pages, $visitor)['body']);
        $past = equivalence_card_urls(bts_request($site, '/search.php?q=ordinary&page=' . ($pages + 5), $visitor)['body']);
        bts_check($pages > 1 && $last !== [] && $past === $last && $last === array_slice($expected['search "ordinary"'], ($pages - 1) * EQUIVALENCE_PER_PAGE), 'A search page past the last shows the last page');

        // A Greek word that ends in sigma finds its post in either case, as
        // on PHP 8.3 and later: search treats the final form of sigma as
        // sigma, whichever form PHP's lowercase would give.
        $scripts = $expected['search "ΟΔΟΣ"'];
        foreach (["\u{03BF}\u{03B4}\u{03BF}\u{03C2}", "\u{0394}\u{03A1}\u{038C}\u{039C}\u{039F}\u{03A3}"] as $word) {
            $found = equivalence_card_urls(bts_request($site, '/search.php?q=' . rawurlencode($word), $visitor)['body']);
            bts_check(count($scripts) === 1 && $found === $scripts, 'Search for ' . $word . ' finds the post that has it in the other case');
        }
    }

    // Past the URL limit, sitemap.xml is an index of files that hold the
    // same URLs in the same order; other pages of it do not exist.
    if (function_exists('bms_sitemap_url_limit') || is_file($source . '/_bonumark_stream/app/stream-order.php')) {
        $limit = 10;
        $index = equivalence_sitemap_index($site, $limit);
        $expectedFiles = (int)ceil(count($expected['sitemap.xml']) / $limit);
        bts_check(count($index['files']) === $expectedFiles && $index['files'][0] === '/sitemap.xml?page=1', 'With ' . count($expected['sitemap.xml']) . ' URLs and a limit of ' . $limit . ', sitemap.xml is an index of ' . $expectedFiles . ' files (' . json_encode($index['files']) . ')');
        bts_check($index['entries'] === $expected['sitemap.xml'], 'The files of the sitemap index list every URL once, in order');
        bts_check($index['past_status'] === 404, 'A file past the last answers 404 (' . $index['past_status'] . ')');
        $visitor = [];
        bts_check(equivalence_xml_list(bts_request($site, '/sitemap.xml?page=1', $visitor)['body'], 'sitemap') === $expected['sitemap.xml'], 'Without an index, sitemap.xml?page=1 is the whole sitemap');
        bts_check(bts_request($site, '/sitemap.xml?page=2', $visitor)['status'] === 404 && bts_request($site, '/sitemap.xml?page=x', $visitor)['status'] === 404, 'Without an index, sitemap.xml?page=2 and ?page=x answer 404');
    } else {
        bts_skip('sitemap index', 'the tested source has no sitemap index.');
    }

    // A pinned post saved again keeps its pin and the time it was pinned;
    // moved back to drafts, it loses both, and published again it stays
    // unpinned.
    $pin = static function (string $slug) use ($site): array {
        $row = bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'stream'], 'id DESC');
        return ['status' => (string)($row['status'] ?? ''), 'is_pinned' => (int)($row['is_pinned'] ?? -1), 'pinned_at' => $row['pinned_at'] ?? null, 'body' => trim((string)($row['content_body'] ?? ''))];
    };
    // Admin addresses a post by its id (Work 65F).
    $editorOf = static fn(string $slug): string => '/admin/edit.php?id=' . (int)(bts_row($site, 'posts', 'slug = ? AND post_type = ?', [$slug, 'stream'], 'id DESC')['id'] ?? 0);
    $editor = $editorOf('june-nine');
    $fields = bts_form_fields(bts_request($site, $editor, $owner)['body'], 'name="body_markdown"');
    bts_request($site, $editor, $owner, ['body_markdown' => 'June nine, saved again.', 'stream_submit_action' => 'save'] + $fields);
    $saved = $pin('june-nine');
    bts_check($saved === ['status' => 'published', 'is_pinned' => 1, 'pinned_at' => '2024-07-03 10:00:00', 'body' => 'June nine, saved again.'],
        'A pinned post saved again in the editor stays pinned, from the time it was pinned (' . bts_show($saved) . ')');
    $content = bts_request($site, '/admin/content.php', $owner)['body'];
    bts_request($site, '/admin/unpublish.php', $owner, ['csrf_token' => bts_token($content), 'file' => 'gap-after.md']);
    $drafted = $pin('gap-after');
    bts_check($drafted['status'] === 'draft' && $drafted['is_pinned'] === 0 && $drafted['pinned_at'] === null, 'A pinned post moved back to drafts is no longer pinned (' . bts_show($drafted) . ')');
    $draftEditor = $editorOf('gap-after');
    $fields = bts_form_fields(bts_request($site, $draftEditor, $owner)['body'], 'name="body_markdown"');
    bts_request($site, $draftEditor, $owner, ['stream_submit_action' => 'publish'] + $fields);
    $republished = $pin('gap-after');
    $visitor = [];
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . bts_request($site, '/', $visitor)['body']);
    libxml_clear_errors();
    $pinnedCards = [];
    foreach ((new DOMXPath($document))->query('//article[@data-stream-card][contains(concat(" ", normalize-space(@class), " "), " stream-card-pinned ")]') ?: [] as $card) {
        $pinnedCards[] = $card instanceof DOMElement ? basename(rtrim($card->getAttribute('data-stream-url'), '/')) : '';
    }
    bts_check($republished['status'] === 'published' && $republished['is_pinned'] === 0 && $republished['pinned_at'] === null && $pinnedCards !== [] && !in_array('gap-after', $pinnedCards, true),
        'Published again, it stays unpinned: Home does not list it among its pinned posts (' . bts_show($republished) . ', pinned on Home: ' . implode(', ', $pinnedCards) . ')');

    if ($reportDirectory !== '') {
        if (!is_dir($reportDirectory)) {
            mkdir($reportDirectory, 0700, true);
        }
        file_put_contents($reportDirectory . '/lists.json', json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
    }
    bts_site_stop($site);
    @unlink($hook);
});

bts_section('A place\'s coordinates stay off public pages', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $owner = bts_login($site);
    // A place, shown by its name and city, and a post published there.
    $placeId = (int)bts_run($site, <<<'PHP'
        $pdo->exec('INSERT INTO `' . $prefix . "places` (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES ('Harbor Lookout', 'park', 'Old Harbor', 'Port Townsend', 'Washington', 'United States', 48.1170417, -122.7604473, 'exact', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        bts_out((int)$pdo->lastInsertId());
        PHP);
    $composer = bts_request($site, '/admin/stream-composer.php', $owner)['body'];
    $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer, $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer), 'composer_request_key' => $key, 'stream_body' => 'Watching the ferries come in.',
        'stream_submit_action' => 'publish', 'stream_slug' => 'at-the-lookout', 'location_control_present' => '1', 'location_place_id' => (string)$placeId, 'location_display_mode' => 'exact']);

    $visitor = [];
    $home = bts_request($site, '/', $visitor)['body'];
    $post = (string)(equivalence_card_urls($home)[0] ?? '/');
    $pages = ['Home' => $home];
    foreach (['the post\'s page' => equivalence_path($post), 'the archive' => '/stream/', 'search' => '/search.php?q=ferries', 'the site\'s feed' => '/feed.xml', 'the Stream\'s feed' => '/stream/feed.xml', 'the sitemap' => '/sitemap.xml'] as $name => $path) {
        $pages[$name] = bts_request($site, $path, $visitor)['body'];
    }
    foreach (['Home', 'the post\'s page', 'the archive', 'search'] as $name) {
        $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($pages[$name]), ENT_QUOTES, 'UTF-8'));
        bts_check(str_contains((string)$text, 'Harbor Lookout Port Townsend, Washington') || str_contains((string)$text, 'Harbor LookoutPort Townsend, Washington'), ucfirst($name) . ' shows where the post was published: the place\'s name and city');
    }
    foreach ($pages as $name => $body) {
        bts_check($body !== '' && preg_match('/48[.,]1[12]|122[.,]76/', $body) !== 1, ucfirst($name) . ' does not give the place\'s coordinates');
    }
    bts_site_stop($site);
});

bts_finish('Stream order equivalence test');
