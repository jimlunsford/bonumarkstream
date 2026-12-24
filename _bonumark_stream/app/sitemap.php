<?php
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/profiles.php';
require_once __DIR__ . '/appearance.php';
require_once __DIR__ . '/sitemap-edition.php';
require_once __DIR__ . '/throttle.php';

function bms_sitemap_enabled(): bool
{
    return (string)bms_setting_or_config('sitemap_enabled') === '1';
}

function bms_sitemap_include_stream_posts(): bool
{
    return (string)bms_setting_or_config('sitemap_include_stream_posts') === '1';
}

function bms_sitemap_include_pages(): bool
{
    return (string)bms_setting_or_config('sitemap_include_pages') === '1';
}

function bms_sitemap_include_profiles(): bool
{
    return (string)bms_setting_or_config('sitemap_include_profiles') === '1';
}


function bms_sitemap_timestamp(string $raw, ?DateTimeZone $timezone = null): ?int
{
    // An offset in the value takes precedence over the field's default zone.
    return bms_parse_timestamp(trim($raw), $timezone ?? bms_site_timezone());
}

function bms_sitemap_datetime(string $raw, ?DateTimeZone $timezone = null): string
{
    return date('c', bms_sitemap_timestamp($raw, $timezone) ?? time());
}

function bms_sitemap_content_timestamp(array $item, string $key): ?int
{
    $raw = trim((string)($item[$key] ?? ($item['front_matter'][$key] ?? '')));
    $timezone = bms_site_timezone();
    if (in_array($key, ['updated_at', 'created_at'], true)) {
        // These database fields are written through the UTC database connection.
        $timezone = bms_utc_timezone();
    } elseif ($key === 'published_at') {
        $timezone = bms_stream_published_at_is_utc(['published_at' => $raw])
            ? bms_utc_timezone() : bms_site_timezone();
    } elseif ($key === 'stream_created_at') {
        // Hydrated records mirror scheduled_at/published_at into this field;
        // authored/imported fallback values otherwise remain site-local.
        $status = (string)($item['status'] ?? $item['content_status'] ?? '');
        $scheduled = trim((string)($item['scheduled_at'] ?? ($item['front_matter']['scheduled_at'] ?? '')));
        $published = trim((string)($item['published_at'] ?? ''));
        if (in_array($status, ['published', 'scheduled'], true) && $scheduled !== '' && $raw === $scheduled) {
            $timezone = bms_utc_timezone();
        } elseif ($status === 'published' && $published !== '' && $raw === $published) {
            $timezone = bms_stream_published_at_is_utc($item) ? bms_utc_timezone() : bms_site_timezone();
        }
    }
    return bms_sitemap_timestamp($raw, $timezone);
}

function bms_sitemap_lastmod_from_content(array $item): string
{
    foreach (['updated_at', 'published_at', 'stream_created_at', 'date_published', 'date', 'created_at'] as $key) {
        $value = trim((string)($item[$key] ?? ($item['front_matter'][$key] ?? '')));
        if ($value !== '') {
            return date('c', bms_sitemap_content_timestamp($item, $key) ?? time());
        }
    }
    return bms_sitemap_datetime('');
}

function bms_sitemap_content_is_indexable(array $item, string $type): bool
{
    if ($type === 'page') {
        return !str_contains(strtolower(bms_page_robots_directive($item)), 'noindex');
    }
    if ($type === 'stream') {
        return !str_contains(strtolower(bms_stream_robots_directive($item)), 'noindex');
    }
    $robots = strtolower(trim((string)($item['robots'] ?? ($item['front_matter']['robots'] ?? ''))));
    return $robots === '' || !str_contains($robots, 'noindex');
}

function bms_sitemap_add_url(array &$urls, string $loc, string $lastmod = '', string $changefreq = '', string $priority = ''): void
{
    $loc = trim($loc);
    if ($loc === '') {
        return;
    }
    $key = strtolower($loc);
    if (isset($urls[$key])) {
        return;
    }
    $urls[$key] = [
        'loc' => $loc,
        'lastmod' => $lastmod !== '' ? bms_sitemap_datetime($lastmod) : '',
        'changefreq' => $changefreq,
        'priority' => $priority,
    ];
}

function bms_sitemap_latest_lastmod(array $items): string
{
    $latest = 0;
    foreach ($items as $item) {
        if (!is_array($item)) {
            continue;
        }
        foreach (['updated_at', 'published_at', 'stream_created_at', 'date_published', 'date', 'created_at'] as $key) {
            $raw = trim((string)($item[$key] ?? ($item['front_matter'][$key] ?? '')));
            if ($raw === '') {
                continue;
            }
            $time = bms_sitemap_content_timestamp($item, $key);
            if ($time !== null && $time > $latest) {
                $latest = $time;
            }
        }
    }
    return $latest > 0 ? date('c', $latest) : date('c');
}

function bms_sitemap_public_users(): array
{
    if (!bms_is_installed()) {
        return [];
    }
    try {
        $stmt = bms_db()->prepare('SELECT id, username, display_name, role, status, bio, website, social_links, profile_visibility, avatar_path, created_at, updated_at FROM ' . bms_table('users') . ' WHERE status = :status AND profile_visibility <> :visibility ORDER BY updated_at DESC, id ASC LIMIT 500');
        $stmt->execute(['status' => 'active', 'visibility' => 'private']);
        $users = [];
        foreach ($stmt->fetchAll() ?: [] as $user) {
            if (is_array($user) && bms_profile_user_is_viewable($user)) {
                $users[] = $user;
            }
        }
        return $users;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_sitemap_public_users', $e);
        return [];
    }
}


function bms_sitemap_profile_lastmod(array $user): string
{
    $userId = (int)($user['id'] ?? 0);
    if ($userId > 0 && bms_is_installed()) {
        try {
            $stmt = bms_db()->prepare('SELECT updated_at FROM ' . bms_table('user_profiles') . ' WHERE user_id = :user_id LIMIT 1');
            $stmt->execute(['user_id' => $userId]);
            $profileUpdated = trim((string)$stmt->fetchColumn());
            if ($profileUpdated !== '') {
                return bms_sitemap_datetime($profileUpdated, bms_utc_timezone());
            }
        } catch (Throwable $e) {
            // Older upgraded installs that have not created user_profiles yet
            // fall back to the user record timestamp below. Any other failure
            // is the sitemap's (bms_answer_public_route()).
            bms_public_route_keeps_failure($e);
        }
    }

    return bms_sitemap_datetime((string)($user['updated_at'] ?? $user['created_at'] ?? ''), bms_utc_timezone());
}

function bms_sitemap_url_entries(?array $streamPosts = null, ?array $pages = null): array
{
    $streamPosts = $streamPosts ?? bms_list_content_records('published');
    $pages = $pages ?? bms_list_page_records('published');
    $urls = [];
    $combined = array_merge($streamPosts, $pages);
    $latest = bms_sitemap_latest_lastmod($combined);

    bms_sitemap_add_url($urls, bms_site_url(''), $latest, 'daily', '1.0');
    bms_sitemap_add_url($urls, bms_site_url('stream/'), $latest, 'daily', '0.9');

    if (bms_sitemap_include_stream_posts()) {
        foreach (bms_sort_stream_posts(bms_filter_stream_posts($streamPosts)) as $post) {
            if (!bms_sitemap_content_is_indexable($post, 'stream')) {
                continue;
            }
            bms_sitemap_add_url($urls, bms_site_url(bms_stream_relative_directory_for_post($post) . '/'), bms_sitemap_lastmod_from_content($post), 'weekly', '0.8');
        }
    }

    if (bms_sitemap_include_pages()) {
        foreach ($pages as $page) {
            if (!bms_sitemap_content_is_indexable($page, 'page')) {
                continue;
            }
            bms_sitemap_add_url($urls, bms_site_url(bms_page_relative_directory_for_page($page) . '/'), bms_sitemap_lastmod_from_content($page), 'monthly', '0.7');
        }
    }

    if (bms_sitemap_include_profiles()) {
        foreach (bms_sitemap_public_users() as $user) {
            $profileUrl = bms_public_profile_url_for_user($user);
            bms_sitemap_add_url($urls, bms_site_absolute_url($profileUrl), bms_sitemap_profile_lastmod($user), 'monthly', '0.4');
        }
    }

    return array_values($urls);
}

function bms_render_sitemap_xsl(): string
{
    $stylesheetHref = bms_xml_escape(bms_asset_url('assets/sitemap.css'));
    // The site's icon, as every page names it, in XML syntax. A brace in an
    // attribute of the XSL would start an expression, so each is doubled.
    $iconTags = strtr(rtrim(bms_site_favicon_tags(true)), ['{' => '{{', '}' => '}}']);
    $iconTags = $iconTags !== '' ? "\n        " . trim(str_replace("\n  ", "\n        ", $iconTags)) : '';
    return <<<XSL
<?xml version="1.0" encoding="UTF-8"?>
<xsl:stylesheet version="1.0"
    xmlns:xsl="http://www.w3.org/1999/XSL/Transform"
    xmlns:sitemap="http://www.sitemaps.org/schemas/sitemap/0.9">
  <xsl:output method="html" encoding="UTF-8" indent="yes"/>
  <xsl:template match="/">
    <html lang="en">
      <head>
        <meta charset="UTF-8"/>
        <meta name="viewport" content="width=device-width, initial-scale=1"/>
        <title>Bonumark Stream Sitemap</title>{$iconTags}
        <link rel="stylesheet" href="{$stylesheetHref}"/>
      </head>
      <body>
        <main class="bonumark-sitemap-shell">
          <header class="bonumark-sitemap-hero">
            <p class="bonumark-sitemap-kicker">Bonumark Stream</p>
            <h1>XML Sitemap</h1>
            <p class="bonumark-sitemap-lede">A live index of public URLs available for search engines and human review.</p>
            <div class="bonumark-sitemap-stats" aria-label="Sitemap summary">
              <span><strong><xsl:value-of select="count(sitemap:urlset/sitemap:url)"/></strong> indexed URLs</span>
              <span>Generated from published public content</span>
            </div>
          </header>
          <section class="bonumark-sitemap-card" aria-label="Sitemap URL list">
            <div class="bonumark-sitemap-table-wrap">
              <table class="bonumark-sitemap-table">
                <thead>
                  <tr>
                    <th scope="col">Type</th>
                    <th scope="col">URL</th>
                    <th scope="col">Last Modified</th>
                  </tr>
                </thead>
                <tbody>
                  <xsl:for-each select="sitemap:urlset/sitemap:url">
                    <tr>
                      <td data-label="Type">
                        <span class="bonumark-sitemap-type">
                          <xsl:choose>
                            <xsl:when test="substring(sitemap:loc, string-length(sitemap:loc) - 7) = '/stream/'">Stream</xsl:when>
                            <xsl:when test="contains(sitemap:loc, '/stream/')">Post</xsl:when>
                            <xsl:when test="contains(sitemap:loc, '/pages/')">Page</xsl:when>
                            <xsl:when test="contains(sitemap:loc, '/profile/') or contains(sitemap:loc, '/profile.php')">Profile</xsl:when>
                            <xsl:otherwise>Home</xsl:otherwise>
                          </xsl:choose>
                        </span>
                      </td>
                      <td data-label="URL">
                        <a href="{sitemap:loc}"><xsl:value-of select="sitemap:loc"/></a>
                      </td>
                      <td data-label="Last Modified">
                        <span class="bonumark-sitemap-date"><xsl:value-of select="sitemap:lastmod"/></span>
                      </td>
                    </tr>
                  </xsl:for-each>
                </tbody>
              </table>
            </div>
          </section>
          <footer class="bonumark-sitemap-footer">
            Sitemap styling is for browser review only. Crawlers read the XML source.
          </footer>
        </main>
      </body>
    </html>
  </xsl:template>
</xsl:stylesheet>
XSL;
}

function bms_render_xml_sitemap(?array $streamPosts = null, ?array $pages = null): string
{
    $entries = bms_sitemap_url_entries($streamPosts, $pages);
    $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<?xml-stylesheet type="text/xsl" href="' . bms_xml_escape(bms_url_path('sitemap.xsl')) . '"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    foreach ($entries as $entry) {
        $xml .= '  <url>' . "\n"
            . '    <loc>' . bms_xml_escape((string)$entry['loc']) . '</loc>' . "\n";
        if ((string)$entry['lastmod'] !== '') {
            $xml .= '    <lastmod>' . bms_xml_escape((string)$entry['lastmod']) . '</lastmod>' . "\n";
        }
        if ((string)$entry['changefreq'] !== '') {
            $xml .= '    <changefreq>' . bms_xml_escape((string)$entry['changefreq']) . '</changefreq>' . "\n";
        }
        if ((string)$entry['priority'] !== '') {
            $xml .= '    <priority>' . bms_xml_escape((string)$entry['priority']) . '</priority>' . "\n";
        }
        $xml .= '  </url>' . "\n";
    }
    return $xml . '</urlset>' . "\n";
}

/**
 * The most URLs one sitemap file lists, as the sitemap protocol allows. A
 * site with more is served a sitemap index whose files are
 * sitemap.xml?page=1, ?page=2, and so on. Tests may define
 * BMS_SITEMAP_URL_LIMIT to reach an index with a small site.
 */
function bms_sitemap_url_limit(): int
{
    return defined('BMS_SITEMAP_URL_LIMIT') ? max(1, (int)BMS_SITEMAP_URL_LIMIT) : 50000;
}

/** The rows the sitemap reads at a time, which bounds its memory. */
const BMS_SITEMAP_BATCH = 200;

/**
 * The columns the sitemap reads of a post: everything its URL and lastmod
 * need, and not the body.
 */
function bms_sitemap_post_columns(): array
{
    return ['id', 'author_id', 'title', 'slug', 'status', 'post_type', 'description', 'content_front_matter', 'category', 'category_slug', 'markdown_path', 'html_path', 'date_published', 'content_hash', 'created_at', 'updated_at', 'published_at', 'scheduled_at', 'is_pinned', 'pinned_at'];
}

/**
 * Each published Page record, in the order bms_list_page_records('published')
 * lists them, a batch at a time.
 */
function bms_sitemap_each_page(callable $callback): void
{
    $statement = bms_db()->prepare('SELECT ' . implode(', ', bms_sitemap_post_columns()) . ' FROM ' . bms_table('posts')
        . " WHERE status = 'published' AND post_type = 'page' ORDER BY COALESCE(published_at, created_at) DESC, id DESC LIMIT " . BMS_SITEMAP_BATCH . " OFFSET ?");
    $offset = 0;
    do {
        $statement->execute([$offset]);
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            $page = bms_database_row_to_content_page($row);
            if (bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'page')) === 'page' && $callback($page) === false) {
                return;
            }
        }
        $offset += BMS_SITEMAP_BATCH;
    } while (count($rows) === BMS_SITEMAP_BATCH);
}

/**
 * The newest time of any published Stream Post or Page, as
 * bms_sitemap_latest_lastmod() computes it over all of them, from one query:
 * the newest value of each date, in the timezone that date is read in. A
 * publication time is read in UTC from the cutover on, and in the site's
 * timezone before it (bms_stream_published_at_is_utc()).
 *
 * A post with neither a publication nor a scheduled time takes its place in
 * the Stream from its front matter, as can one published before the cutover
 * from a schedule. Only those, which few sites have, are read one by one.
 */
function bms_sitemap_latest_from_database(): string
{
    $published = bms_table('posts') . " WHERE status = 'published' AND post_type IN ('stream', 'page')";
    $dated = "scheduled_at IS NULL AND (published_at IS NULL OR (published_at < :cutover_dated AND content_front_matter LIKE '%scheduled_at%'))";
    $cutover = bms_stream_published_at_utc_cutover();
    $statement = bms_db()->prepare('SELECT MAX(updated_at) AS updated_at, MAX(created_at) AS created_at, MAX(scheduled_at) AS scheduled_at,'
        . ' MAX(CASE WHEN published_at >= :cutover_utc THEN published_at END) AS published_utc,'
        . ' MAX(CASE WHEN published_at < :cutover_local THEN published_at END) AS published_local,'
        . ' MAX(date_published) AS date_published,'
        . ' MAX(CASE WHEN COALESCE(YEAR(date_published), 0) = 0 THEN DATE(COALESCE(published_at, created_at)) END) AS listed_date,'
        . ' SUM(CASE WHEN ' . $dated . ' THEN 1 ELSE 0 END) AS dated_apart'
        . ' FROM ' . $published);
    $statement->execute(['cutover_utc' => $cutover, 'cutover_local' => $cutover, 'cutover_dated' => $cutover]);
    $newest = $statement->fetch(PDO::FETCH_ASSOC) ?: [];
    $times = [];
    foreach (['updated_at' => true, 'created_at' => true, 'scheduled_at' => true, 'published_utc' => true, 'published_local' => false, 'date_published' => false, 'listed_date' => false] as $column => $utc) {
        $raw = trim((string)($newest[$column] ?? ''));
        $times[] = $raw === '' ? 0 : (int)bms_sitemap_timestamp($raw, $utc ? bms_utc_timezone() : bms_site_timezone());
    }
    if ((int)($newest['dated_apart'] ?? 0) > 0) {
        $statement = bms_db()->prepare('SELECT ' . implode(', ', bms_sitemap_post_columns()) . ' FROM ' . $published
            . ' AND id > :after AND ' . $dated . ' ORDER BY id LIMIT ' . BMS_SITEMAP_BATCH);
        $after = 0;
        do {
            $statement->execute(['after' => $after, 'cutover_dated' => $cutover]);
            $rows = $statement->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $row) {
                $times[] = (int)bms_sitemap_content_timestamp(bms_database_row_to_content_page($row), 'stream_created_at');
                $after = (int)$row['id'];
            }
        } while (count($rows) === BMS_SITEMAP_BATCH);
    }
    $latest = max($times);
    return $latest > 0 ? date('c', $latest) : date('c');
}

/**
 * The URLs that follow the posts, as [loc, lastmod, changefreq, priority]:
 * the Pages, then the Profiles, without repeats, and without Home or the
 * archive. A site has few of them, so they are held.
 */
function bms_sitemap_tail_urls(): array
{
    $seen = [strtolower(bms_site_url('')) => true, strtolower(bms_site_url('stream/')) => true];
    $urls = [];
    $add = static function (string $loc, string $lastmod, string $changefreq, string $priority) use (&$seen, &$urls): void {
        $loc = trim($loc);
        $key = strtolower($loc);
        if ($loc === '' || isset($seen[$key])) {
            return;
        }
        $seen[$key] = true;
        $urls[] = [$loc, $lastmod !== '' ? bms_sitemap_datetime($lastmod) : '', $changefreq, $priority];
    };
    if (bms_sitemap_include_pages()) {
        bms_sitemap_each_page(static function (array $page) use ($add): bool {
            if (bms_sitemap_content_is_indexable($page, 'page')) {
                $add(bms_site_url(bms_page_relative_directory_for_page($page) . '/'), bms_sitemap_lastmod_from_content($page), 'monthly', '0.7');
            }
            return true;
        });
    }
    if (bms_sitemap_include_profiles()) {
        foreach (bms_sitemap_public_users() as $user) {
            $add(bms_site_absolute_url(bms_public_profile_url_for_user($user)), bms_sitemap_profile_lastmod($user), 'monthly', '0.4');
        }
    }
    return $urls;
}

/** One <url> entry, as bms_render_xml_sitemap() writes it. */
function bms_sitemap_url_xml(string $loc, string $lastmod, string $changefreq, string $priority): string
{
    $xml = '  <url>' . "\n" . '    <loc>' . bms_xml_escape($loc) . '</loc>' . "\n";
    if ($lastmod !== '') {
        $xml .= '    <lastmod>' . bms_xml_escape($lastmod) . '</lastmod>' . "\n";
    }
    if ($changefreq !== '') {
        $xml .= '    <changefreq>' . bms_xml_escape($changefreq) . '</changefreq>' . "\n";
    }
    if ($priority !== '') {
        $xml .= '    <priority>' . bms_xml_escape($priority) . '</priority>' . "\n";
    }
    return $xml . '  </url>' . "\n";
}

/**
 * What sitemap.xml holds: every URL, or, past bms_sitemap_url_limit() of
 * them, a sitemap index. Its URLs are Home and the archive, then the posts
 * the sitemap lists in the Stream order, then the Pages and Profiles. The
 * posts it lists are counted from their stored in_sitemap flag, so the plan
 * reads no post.
 *
 * @return array{kind:string,from:int,to:?int,files:int,posts:int,tail:array}
 */
function bms_sitemap_plan(): array
{
    if (!bms_stream_sort_keys_ready()) {
        // Until migration 0033 has run, the sitemap is built as before.
        return ['kind' => 'legacy', 'from' => 0, 'to' => null, 'files' => 1, 'posts' => 0, 'tail' => []];
    }
    bms_stream_sort_keys_fill_missing();
    $posts = bms_sitemap_include_stream_posts() ? bms_stream_query_count(['statuses' => ['published'], 'in_sitemap' => true]) : 0;
    $tail = bms_sitemap_tail_urls();
    $files = max(1, (int)ceil((2 + $posts + count($tail)) / bms_sitemap_url_limit()));
    return ['kind' => $files === 1 ? 'urlset' : 'index', 'from' => 0, 'to' => null, 'files' => $files, 'posts' => $posts, 'tail' => $tail];
}

/**
 * What file $file of the sitemap index $plan describes holds: the next
 * bms_sitemap_url_limit() of its URLs.
 */
function bms_sitemap_plan_file(array $plan, int $file): array
{
    $limit = bms_sitemap_url_limit();
    return ['kind' => 'urlset', 'from' => ($file - 1) * $limit, 'to' => $file * $limit] + $plan;
}

/** How long a finished sitemap document is kept, in seconds: as long as its headers let caches keep it (bms_send_public_cache_headers()). */
const BMS_SITEMAP_KEPT_SECONDS = 300;

/** How long a request waits for another one to finish the sitemap, in seconds. */
const BMS_SITEMAP_WAIT_SECONDS = 10;

/**
 * The sitemap document an address asks for: sitemap.xml itself ($page 0), or
 * sitemap.xml?page=$page.
 *
 * Making one reads every post, so a finished document is kept in a private
 * folder for BMS_SITEMAP_KEPT_SECONDS and given to every request in that
 * time, whatever else its address holds. A change to what the sitemap lists
 * ends that at once (bms_sitemap_kept_name()).
 *
 * One request at a time makes a document, under a database lock. Meanwhile
 * the others get the one kept before, when nothing has changed since, or
 * wait for the new one. The documents made for one network are limited as
 * its searches are, for a site that can't keep them.
 *
 * Returns the HTTP status, with the open file or the text of the document,
 * or with the seconds to wait before asking again.
 *
 * @return array{status:int,file?:resource,text?:string,fresh?:bool,retry_after?:int}
 */
function bms_sitemap_document(int $page): array
{
    $kept = bms_sitemap_kept_document(bms_sitemap_kept_name(), $page);
    if (!empty($kept['fresh'])) {
        return $kept;
    }
    $pdo = bms_db();
    $lock = $pdo->quote('bms_sitemap_' . substr(hash('sha256', (string)(bms_db_config()['name'] ?? '') . '|' . bms_table_prefix()), 0, 24));
    $folder = bms_sitemap_kept_folder();
    $wait = $kept === null && is_writable(is_dir($folder) ? $folder : dirname($folder)) ? BMS_SITEMAP_WAIT_SECONDS : 0;
    if ((int)$pdo->query('SELECT GET_LOCK(' . $lock . ', ' . $wait . ')')->fetchColumn() !== 1) {
        return $kept ?? ['status' => 503, 'retry_after' => BMS_SITEMAP_WAIT_SECONDS];
    }
    try {
        // Another request can have finished it meanwhile, or changed a post.
        $name = bms_sitemap_kept_name();
        $kept = bms_sitemap_kept_document($name, $page);
        if (!empty($kept['fresh'])) {
            return $kept;
        }
        $retryAfter = bms_sitemap_rate_limit_retry_after();
        return $retryAfter > 0 ? ['status' => 429, 'retry_after' => $retryAfter] : bms_sitemap_make_document($name, $page);
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    }
}

/**
 * The name the sitemap's documents are kept under now: made from its edition
 * (bms_sitemap_changed()), and from the build and each setting its text
 * comes from, all read from the database again. A document kept under
 * another name is out of date.
 */
function bms_sitemap_kept_name(): string
{
    bms_setting_forget();
    bms_apply_site_timezone();
    return substr(hash('sha256', implode("\n", [
        (string)bms_setting(BMS_SITEMAP_EDITION_SETTING, ''),
        bms_version(),
        bms_site_url(''),
        bms_url_path('sitemap.xsl'),
        bms_site_timezone_name(),
        bms_stream_published_at_utc_cutover(),
        (string)bms_setting_or_config('stream_index_policy'),
        (int)bms_sitemap_include_stream_posts() . (int)bms_sitemap_include_pages() . (int)bms_sitemap_include_profiles(),
        (string)bms_sitemap_url_limit(),
    ])), 0, 32);
}

/**
 * The document of sitemap.xml?page=$page kept under $name, open after its
 * first line, or null when it is not kept. sitemap.xml itself says how many
 * files the sitemap has, so an address past the last one needs nothing else.
 */
function bms_sitemap_kept_document(string $name, int $page): ?array
{
    $whole = bms_sitemap_open_kept($name, 0);
    if ($whole === null || $page === 0 || $whole['files'] === 1 || $page > $whole['files']) {
        return $whole !== null && $page > $whole['files'] ? ['status' => 404, 'fresh' => $whole['fresh']] : $whole;
    }
    return bms_sitemap_open_kept($name, $page);
}

/** The kept file $page of the sitemap, open after its first line, which says when it was begun and how many files the sitemap has, or null. */
function bms_sitemap_open_kept(string $name, int $page): ?array
{
    $path = bms_sitemap_kept_folder() . '/' . $name . '-' . $page . '.xml';
    $file = is_file($path) ? @fopen($path, 'rb') : false;
    if ($file === false) {
        return null;
    }
    $first = json_decode((string)fgets($file, 200), true);
    if (!is_array($first) || !is_int($first['begun'] ?? null) || !is_int($first['files'] ?? null)) {
        return null;
    }
    $age = time() - $first['begun'];
    return ['status' => 200, 'file' => $file, 'files' => $first['files'], 'fresh' => $age >= 0 && $age < BMS_SITEMAP_KEPT_SECONDS];
}

/**
 * Make the document of sitemap.xml?page=$page and keep it under $name. With
 * a file of an index, sitemap.xml itself is made too when it is not kept:
 * it answers the next request for a file the sitemap doesn't have.
 */
function bms_sitemap_make_document(string $name, int $page): array
{
    // A document's age counts from before anything it holds was read.
    $begun = time();
    $plan = bms_sitemap_plan();
    $listed = $page > 1 || $plan['files'] > 1 ? $page : 0;
    $file = $listed > 0 && !empty(bms_sitemap_open_kept($name, 0)['fresh']) ? null : bms_sitemap_keep($name, 0, $plan, $begun);
    if ($listed > $plan['files']) {
        return ['status' => 404];
    }
    if ($listed > 0) {
        $plan = bms_sitemap_plan_file($plan, $listed);
        $file = bms_sitemap_keep($name, $listed, $plan, $begun);
    }
    if ($file !== null) {
        return ['status' => 200, 'file' => $file];
    }
    ob_start();
    bms_send_xml_sitemap($plan);
    return ['status' => 200, 'text' => (string)ob_get_clean()];
}

/**
 * Write the document $plan describes to the kept file $page under $name, as
 * it is read, so it takes constant memory, and remove the files kept under
 * another name. Returns the file, open after its first line, or null where
 * it can't be kept. A document made with a failed read is never kept: the
 * page's failure (bms_answer_public_route()) is thrown on.
 *
 * @return resource|null
 */
function bms_sitemap_keep(string $name, int $page, array $plan, int $begun): mixed
{
    $folder = bms_sitemap_kept_folder();
    if (!is_dir($folder) && !@mkdir($folder, 0700, true) && !is_dir($folder)) {
        return null;
    }
    $path = $folder . '/' . $name . '-' . $page . '.xml';
    $new = $path . '.' . bin2hex(random_bytes(8));
    $file = @fopen($new, 'x+b');
    if ($file === false) {
        return null;
    }
    $kept = false;
    try {
        $first = json_encode(['begun' => $begun, 'files' => $plan['files']]) . "\n";
        $written = @chmod($new, 0600) && fwrite($file, $first) === strlen($first);
        ob_start(static function (string $text) use ($file, &$written): string {
            $written = $written && ($text === '' || fwrite($file, $text) === strlen($text));
            return '';
        }, 65536);
        try {
            bms_send_xml_sitemap($plan);
        } finally {
            ob_end_flush();
        }
        $failure = bms_public_route_failure();
        if ($failure !== null) {
            throw $failure;
        }
        $kept = $written && fflush($file) && @rename($new, $path);
    } finally {
        if (!$kept) {
            @unlink($new);
        }
    }
    if (!$kept || fseek($file, strlen($first)) !== 0) {
        fclose($file);
        return null;
    }
    bms_sitemap_remove_kept($name);
    return $file;
}

/**
 * The seconds until this request's network may have another sitemap document
 * made, or 0: at most 30 in a minute, an IPv6 /64 counting as one address,
 * as searches are limited (bms_search_rate_limit_retry_after()). When the
 * store of the limits can't be used, documents are made without it.
 */
function bms_sitemap_rate_limit_retry_after(): int
{
    try {
        $take = bms_throttle_take('sitemap', [bms_client_network_key(bms_client_address())], 30, 60);
    } catch (BmsThrottleUnavailableException $e) {
        return 0;
    }
    return $take['allowed'] ? 0 : $take['retry_after'];
}

/**
 * Write the sitemap document $plan describes to the output, each entry as it
 * is read, so it takes constant memory however many posts there are.
 * A file of an index starts at its first post through the index, without
 * reading the posts before it.
 */
function bms_send_xml_sitemap(array $plan): void
{
    if ($plan['kind'] === 'legacy') {
        echo bms_render_xml_sitemap();
        return;
    }
    if ($plan['kind'] === 'index') {
        $latest = bms_sitemap_latest_from_database();
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        for ($file = 1; $file <= $plan['files']; $file++) {
            echo '  <sitemap>' . "\n" . '    <loc>' . bms_xml_escape(bms_site_url('sitemap.xml?page=' . $file)) . '</loc>' . "\n"
                . '    <lastmod>' . bms_xml_escape(bms_sitemap_datetime($latest)) . '</lastmod>' . "\n" . '  </sitemap>' . "\n";
        }
        echo '</sitemapindex>' . "\n";
        return;
    }
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<?xml-stylesheet type="text/xsl" href="' . bms_xml_escape(bms_url_path('sitemap.xsl')) . '"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $from = (int)$plan['from'];
    $to = $plan['to'] === null ? PHP_INT_MAX : (int)$plan['to'];
    // Home and the archive, at positions 0 and 1.
    if ($from < 2) {
        $latest = bms_sitemap_latest_from_database();
        foreach ([[bms_site_url(''), 'daily', '1.0'], [bms_site_url('stream/'), 'daily', '0.9']] as $position => [$loc, $changefreq, $priority]) {
            if ($position >= $from && $position < $to) {
                echo bms_sitemap_url_xml($loc, bms_sitemap_datetime($latest), $changefreq, $priority);
            }
        }
    }
    // The posts, from position 2.
    $first = max(0, $from - 2);
    $last = min((int)$plan['posts'], $to - 2);
    if ($first < $last) {
        $wanted = $last - $first;
        bms_stream_query_each(['statuses' => ['published'], 'in_sitemap' => true], bms_sitemap_post_columns(), static function (array $row) use (&$wanted): bool {
            $post = bms_database_row_to_content_page($row);
            echo bms_sitemap_url_xml(bms_site_url(bms_stream_relative_directory_for_post($post) . '/'), bms_sitemap_datetime(bms_sitemap_lastmod_from_content($post)), 'weekly', '0.8');
            return --$wanted > 0;
        }, $first, BMS_SITEMAP_BATCH);
    }
    // The Pages and Profiles after them.
    foreach ($plan['tail'] as $index => [$loc, $lastmod, $changefreq, $priority]) {
        $position = 2 + (int)$plan['posts'] + $index;
        if ($position >= $from && $position < $to) {
            echo bms_sitemap_url_xml($loc, $lastmod, $changefreq, $priority);
        }
    }
    echo '</urlset>' . "\n";
}

function bms_render_robots_txt(): string
{
    $lines = [
        'User-agent: *',
        'Allow: /',
    ];
    if (bms_sitemap_enabled()) {
        $lines[] = '';
        $lines[] = 'Sitemap: ' . bms_site_url('sitemap.xml');
    }
    return implode("\n", $lines) . "\n";
}
