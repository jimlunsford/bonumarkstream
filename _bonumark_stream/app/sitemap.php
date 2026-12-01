<?php
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/profiles.php';

function bms_sitemap_enabled(): bool
{
    return (string)bms_setting_or_config('sitemap_enabled', '1') === '1';
}

function bms_sitemap_include_stream_posts(): bool
{
    return (string)bms_setting_or_config('sitemap_include_stream_posts', '1') === '1';
}

function bms_sitemap_include_pages(): bool
{
    return (string)bms_setting_or_config('sitemap_include_pages', '1') === '1';
}

function bms_sitemap_include_profiles(): bool
{
    return (string)bms_setting_or_config('sitemap_include_profiles', '0') === '1';
}


function bms_sitemap_absolute_url(string $pathOrUrl): string
{
    $pathOrUrl = trim($pathOrUrl);
    if ($pathOrUrl === '') {
        return bms_site_url('');
    }
    if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $pathOrUrl) === 1) {
        return $pathOrUrl;
    }
    if (str_starts_with($pathOrUrl, '/')) {
        // A root-relative path, as bms_url_path() returns it, already starts
        // with the site's folder.
        $origin = bms_site_origin_url();
        return $origin !== '' ? $origin . $pathOrUrl : $pathOrUrl;
    }
    return bms_site_url($pathOrUrl);
}

function bms_sitemap_timestamp(string $raw, ?DateTimeZone $timezone = null): ?int
{
    $raw = trim($raw);
    if ($raw === '') {
        return null;
    }
    try {
        // An offset in the value takes precedence over the field's default zone.
        return (new DateTimeImmutable($raw, $timezone ?? bms_site_timezone()))->getTimestamp();
    } catch (Throwable $e) {
        return null;
    }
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
    if ($type === 'page' && function_exists('bms_page_robots_directive')) {
        return !str_contains(strtolower(bms_page_robots_directive($item)), 'noindex');
    }
    if ($type === 'stream' && function_exists('bms_stream_robots_directive')) {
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
            // fall back to the user record timestamp below.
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
            $slug = bms_slugify((string)($post['slug'] ?? ''));
            if ($slug === '') {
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
            $slug = bms_slugify((string)($page['slug'] ?? ''));
            if ($slug === '') {
                continue;
            }
            bms_sitemap_add_url($urls, bms_site_url(bms_page_relative_directory_for_page($page) . '/'), bms_sitemap_lastmod_from_content($page), 'monthly', '0.7');
        }
    }

    if (bms_sitemap_include_profiles()) {
        foreach (bms_sitemap_public_users() as $user) {
            $profileUrl = bms_public_profile_url_for_user($user);
            bms_sitemap_add_url($urls, bms_sitemap_absolute_url($profileUrl), bms_sitemap_profile_lastmod($user), 'monthly', '0.4');
        }
    }

    return array_values($urls);
}

function bms_render_sitemap_xsl(): string
{
    $stylesheetHref = bms_xml_escape(bms_asset_url('assets/sitemap.css'));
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
        <title>Bonumark Stream Sitemap</title>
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

/**
 * Call $callback with each row of $sql read one at a time over a second
 * connection, so a table of any size takes constant memory.
 */
function bms_sitemap_each_row(string $sql, array $params, callable $callback): void
{
    if (!bms_database_content_enabled() || !bms_database_content_columns_ready()) {
        return;
    }
    $pdo = bms_stream_unbuffered_db();
    try {
        $statement = $pdo->prepare($sql);
        $statement->execute($params);
        while (($row = $statement->fetch(PDO::FETCH_ASSOC)) !== false) {
            if ($callback($row) === false) {
                break;
            }
        }
        $statement->closeCursor();
    } finally {
        $pdo = null;
    }
}

/**
 * Each published Page record, in the order bms_list_page_records('published')
 * lists them, one at a time.
 */
function bms_sitemap_each_page(callable $callback): void
{
    bms_sitemap_each_row('SELECT * FROM ' . bms_table('posts') . " WHERE status = 'published' AND post_type = 'page' ORDER BY COALESCE(published_at, created_at) DESC, id DESC", [], static function (array $row) use ($callback) {
        $page = bms_database_row_to_content_page($row);
        if (bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'page')) !== 'page') {
            return true;
        }
        return $callback($page);
    });
}

/**
 * The newest time of any published Stream Post or Page, as
 * bms_sitemap_latest_lastmod() computes it over all of them. Every row's
 * dates are read, one row at a time; the bodies are not.
 */
function bms_sitemap_latest_from_database(): string
{
    $latest = 0;
    $read = static function (array $item) use (&$latest): bool {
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
        return true;
    };
    $columns = 'id, author_id, title, slug, status, post_type, description, content_front_matter, category, category_slug, markdown_path, date_published, content_hash, created_at, updated_at, published_at, scheduled_at, is_pinned, pinned_at';
    // The records of bms_list_content_records('published'), then those of
    // bms_list_page_records('published'); order does not matter here.
    bms_sitemap_each_row('SELECT ' . $columns . ' FROM ' . bms_table('posts') . " WHERE status = 'published' AND post_type = 'stream'", [], static fn(array $row): bool => $read(bms_database_row_to_content_page($row)));
    bms_sitemap_each_row('SELECT ' . $columns . ' FROM ' . bms_table('posts') . " WHERE status = 'published' AND post_type = 'page'", [], static function (array $row) use ($read): bool {
        $page = bms_database_row_to_content_page($row);
        return bms_normalize_content_type((string)($page['content_type'] ?? $page['post_type'] ?? 'page')) === 'page' ? $read($page) : true;
    });
    return $latest > 0 ? date('c', $latest) : date('c');
}

/**
 * Every URL of the sitemap in order, handed to $emit($loc, $lastmod,
 * $changefreq, $priority) until it returns false, as bms_sitemap_url_entries()
 * lists them, but reading one row at a time. $latest null reads the latest
 * time only when the first two URLs are wanted ($needLatest).
 *
 * The posts table's unique key makes every Stream Post URL unique, so only
 * Home, the archive, Pages, and Profiles are checked for repeats.
 */
function bms_sitemap_each_url(callable $emit, ?string $latest = null, bool $needLatest = true): void
{
    $seen = [];
    $add = static function (string $loc, string $lastmod, string $changefreq, string $priority, bool $remember = true) use (&$seen, $emit): bool {
        $loc = trim($loc);
        if ($loc === '') {
            return true;
        }
        $key = strtolower($loc);
        if (isset($seen[$key])) {
            return true;
        }
        if ($remember) {
            $seen[$key] = true;
        }
        return $emit($loc, $lastmod !== '' ? bms_sitemap_datetime($lastmod) : '', $changefreq, $priority) !== false;
    };
    if ($needLatest) {
        $latest = $latest ?? bms_sitemap_latest_from_database();
    }
    if (!$add(bms_site_url(''), (string)$latest, 'daily', '1.0') || !$add(bms_site_url('stream/'), (string)$latest, 'daily', '0.9')) {
        return;
    }
    $stopped = false;
    if (bms_sitemap_include_stream_posts()) {
        bms_stream_query_each(['statuses' => ['published']], ['*'], static function (array $row) use ($add, &$stopped): bool {
            $post = bms_database_row_to_content_page($row);
            if (!bms_is_stream_post($post) || !bms_sitemap_content_is_indexable($post, 'stream')) {
                return true;
            }
            $slug = bms_slugify((string)($post['slug'] ?? ''));
            if ($slug === '') {
                return true;
            }
            if (!$add(bms_site_url(bms_stream_relative_directory_for_post($post) . '/'), bms_sitemap_lastmod_from_content($post), 'weekly', '0.8', false)) {
                $stopped = true;
                return false;
            }
            return true;
        });
    }
    if (!$stopped && bms_sitemap_include_pages()) {
        bms_sitemap_each_page(static function (array $page) use ($add, &$stopped): bool {
            if (!bms_sitemap_content_is_indexable($page, 'page')) {
                return true;
            }
            $slug = bms_slugify((string)($page['slug'] ?? ''));
            if ($slug === '') {
                return true;
            }
            if (!$add(bms_site_url(bms_page_relative_directory_for_page($page) . '/'), bms_sitemap_lastmod_from_content($page), 'monthly', '0.7')) {
                $stopped = true;
                return false;
            }
            return true;
        });
    }
    if (!$stopped && bms_sitemap_include_profiles()) {
        foreach (bms_sitemap_public_users() as $user) {
            $profileUrl = bms_public_profile_url_for_user($user);
            if (!$add(bms_sitemap_absolute_url($profileUrl), bms_sitemap_profile_lastmod($user), 'monthly', '0.4')) {
                return;
            }
        }
    }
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
 * What the sitemap route serves for ?page=$page (0 for no page): every URL,
 * a sitemap index, one file of the index, or nothing. A site whose
 * candidate URLs fit one file is never counted, so that common case reads
 * the posts once.
 *
 * @return array{kind:string,from:int,to:?int,files:int,latest:?string}
 */
function bms_sitemap_plan(int $page): array
{
    $limit = bms_sitemap_url_limit();
    $candidates = 2;
    if (bms_sitemap_include_stream_posts()) {
        $candidates += bms_stream_query_count(['statuses' => ['published']]);
    }
    if (bms_sitemap_include_pages() && bms_database_content_enabled() && bms_database_content_columns_ready()) {
        $candidates += (int)bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('posts') . " WHERE status = 'published' AND post_type = 'page'")->fetchColumn();
    }
    if (bms_sitemap_include_profiles()) {
        $candidates += count(bms_sitemap_public_users());
    }
    $whole = ['kind' => $page <= 1 ? 'urlset' : 'missing', 'from' => 0, 'to' => null, 'files' => 1, 'latest' => null];
    if ($candidates <= $limit) {
        return $whole;
    }
    $latest = bms_sitemap_latest_from_database();
    $total = 0;
    bms_sitemap_each_url(static function () use (&$total): bool {
        $total++;
        return true;
    }, $latest);
    if ($total <= $limit) {
        return ['latest' => $latest] + $whole;
    }
    $files = (int)ceil($total / $limit);
    if ($page === 0) {
        return ['kind' => 'index', 'from' => 0, 'to' => null, 'files' => $files, 'latest' => $latest];
    }
    if ($page > $files) {
        return ['kind' => 'missing', 'from' => 0, 'to' => null, 'files' => $files, 'latest' => $latest];
    }
    return ['kind' => 'urlset', 'from' => ($page - 1) * $limit, 'to' => $page * $limit, 'files' => $files, 'latest' => $latest];
}

/**
 * Send the sitemap document $plan describes, writing each entry as it is
 * read, so the response takes constant memory however many posts there are.
 */
function bms_send_xml_sitemap(array $plan): void
{
    if ($plan['kind'] === 'index') {
        echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<sitemapindex xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
        for ($file = 1; $file <= $plan['files']; $file++) {
            echo '  <sitemap>' . "\n" . '    <loc>' . bms_xml_escape(bms_site_url('sitemap.xml?page=' . $file)) . '</loc>' . "\n"
                . '    <lastmod>' . bms_xml_escape(bms_sitemap_datetime((string)$plan['latest'])) . '</lastmod>' . "\n" . '  </sitemap>' . "\n";
        }
        echo '</sitemapindex>' . "\n";
        return;
    }
    echo '<?xml version="1.0" encoding="UTF-8"?>' . "\n"
        . '<?xml-stylesheet type="text/xsl" href="' . bms_xml_escape(bms_url_path('sitemap.xsl')) . '"?>' . "\n"
        . '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";
    $position = 0;
    $from = (int)$plan['from'];
    $to = $plan['to'];
    bms_sitemap_each_url(static function (string $loc, string $lastmod, string $changefreq, string $priority) use (&$position, $from, $to): bool {
        $current = $position++;
        if ($to !== null && $current >= $to) {
            return false;
        }
        if ($current >= $from) {
            echo bms_sitemap_url_xml($loc, $lastmod, $changefreq, $priority);
        }
        return true;
    }, $plan['latest'], $from === 0);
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

function bms_generate_static_sitemap(?array $streamPosts = null, ?array $pages = null, ?string $targetRoot = null): void
{
    if (!bms_sitemap_enabled()) {
        return;
    }
    $streamPosts = $streamPosts ?? bms_list_content_records('published');
    $pages = $pages ?? bms_list_page_records('published');
    bms_write_file(bms_static_site_export_path('sitemap.xml', $targetRoot), bms_render_xml_sitemap($streamPosts, $pages));
    bms_write_file(bms_static_site_export_path('sitemap.xsl', $targetRoot), bms_render_sitemap_xsl());
    bms_write_file(bms_static_site_export_path('robots.txt', $targetRoot), bms_render_robots_txt());
}
