<?php
/**
 * The site is UTF-8 whatever character set the host gives PHP: HTTP and
 * browser regression test (Work 76).
 *
 * PHP adds its default_charset setting to an answer that names no character
 * set, and a browser reads the page, and sends its forms, by what the answer
 * says. On a host that sets it to ISO-8859-1:
 *
 * - every HTML page the site sends, public, Admin and the installer's, names
 *   UTF-8 itself, and so do its notices;
 * - JSON, the feeds, the sitemap, the CSV, images and downloads keep the
 *   types they have;
 * - saving Site Identity with accents and quotes in the tagline keeps them,
 *   as a browser sends the form for the character set the page names, and in
 *   Chrome;
 * - a page's title is cut as UTF-8 text.
 *
 * The same is checked with the setting in PHP's own settings, on PHP's
 * built-in server, and locked, so the site can't change it, under PHP-FPM
 * behind Nginx with the shipped server block.
 *
 * BMS_CHARACTER_SET_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit.
 * BMS_CHARACTER_SET_TEST_REQUIRE=1 fails the test when PHP-FPM or Nginx is
 * missing, instead of skipping that part. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
require __DIR__ . '/fixtures/fpm-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_CHARACTER_SET_TEST_SOURCE') ?: dirname(__DIR__), '/');
const CS_HTML = 'text/html; charset=utf-8';
const CS_NAME = 'Größe café';
const CS_TAGLINE = 'Größe café, naïve “quotes” – déjà vu';

/** A site with accents in its name, its tagline, a post and a Page. */
function cs_site(string $source, array $options): string
{
    $site = bts_site_start($options + ['source' => $source, 'accounts' => ['reader' => 'commenter'], 'config' => ['site_name' => CS_NAME, 'analytics_enabled' => '1']]);
    bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'accents', 'title' => 'Übergröße', 'description' => '', 'body' => "Un café très serré, “déjà vu”.", 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], 'published', 'accents.md', $owner);
        bms_upsert_database_content(['slug' => 'preise', 'title' => 'Übersicht der Preise – ' . $arguments['name'], 'description' => '', 'body' => 'Preise für Kaffee.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 08:00:00', 'content_type' => 'page', 'post_type' => 'page'], bms_section_for_content('page', 'published'), 'preise.md', $owner);
        bms_set_setting('site_tagline', $arguments['tagline']);
        bms_set_setting('homepage_mode', 'stream');
        bms_set_setting('registration_mode', 'open');
        bms_set_setting('pwa_enabled', '1');
        bts_out(true);
        PHP, ['name' => CS_NAME, 'tagline' => CS_TAGLINE]);
    return $site;
}

/** The types an answer names: one, or several when more than one is sent. */
function cs_type(array $answer): string
{
    $types = [];
    foreach ($answer['headers'] as $line) {
        if (stripos($line, 'Content-Type:') === 0) {
            $types[] = strtolower(preg_replace('/;\s*/', '; ', trim(substr($line, 13))) ?? '');
        }
    }
    return implode(' and ', $types);
}

/** Whether a body is a page or a part of one. */
function cs_is_html(string $body): bool
{
    return preg_match('/^\s*<(?:!doctype html|html|section|div|form|article|aside|main)\b/i', $body) === 1;
}

/**
 * Send a page's form as a browser does: what is typed goes out in the
 * character set the page's answer names.
 */
function cs_send_form(string $site, string $path, array &$jar, string $marker, array $typed): array
{
    $page = bts_request($site, $path, $jar);
    $charset = preg_match('/charset=([A-Za-z0-9_-]+)/i', bts_header($page, 'Content-Type'), $match) === 1 ? strtoupper($match[1]) : 'UTF-8';
    if ($charset !== 'UTF-8') {
        // A browser reads ISO-8859-1 as Windows-1252.
        $typed = array_map(static fn(string $value): string => mb_convert_encoding($value, $charset === 'ISO-8859-1' ? 'Windows-1252' : $charset, 'UTF-8'), $typed);
    }
    return bts_request($site, $path, $jar, array_merge(bts_form_fields($page['body'], $marker), $typed));
}

/** Every case on a site already served. */
function cs_check_site(string $site): void
{
    $prefix = bts_site($site)['prefix'];
    $post = (int)bts_row($site, 'posts', "slug = 'accents'")['id'];
    $pageId = (int)bts_row($site, 'posts', "slug = 'preise'")['id'];
    $visitor = [];

    // Public pages.
    foreach (['/' => 200, '/stream/' => 200, '/stream/accents/' => 200, '/pages/preise/' => 200, '/search/?q=caf%C3%A9' => 200, '/profile/owner/' => 200, '/account.php' => 200, '/account.php?action=forgot' => 200,
        '/comments.php?slug=accents' => 200, '/stream/nothing-here/' => 404, '/pages/nothing-here/' => 404, '/profile/nobody/' => 404] as $path => $status) {
        $answer = bts_request($site, $path, $visitor);
        bts_check($answer['status'] === $status && cs_is_html($answer['body']) && cs_type($answer) === CS_HTML && mb_check_encoding($answer['body'], 'UTF-8'), $path . ' names UTF-8 (HTTP ' . $answer['status'] . ', ' . cs_type($answer) . ')');
    }
    $home = bts_request($site, '/', $visitor);
    bts_check(str_contains($home['body'], CS_NAME) && str_contains($home['body'], 'Un café très serré, “déjà vu”.'), 'Home holds the accents and quotes as they are');
    $title = preg_match('#<title>([^<]*)</title>#', bts_request($site, '/pages/preise/', $visitor)['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
    bts_check($title === 'Übersicht der Preise | ' . CS_NAME, 'A Page\'s title that ends in the site\'s name is cut as text (' . $title . ')');

    // Every Admin page the owner can open.
    $owner = bts_login($site);
    $query = ['edit.php' => '?id=' . $post, 'quick-edit.php' => '?id=' . $post, 'preview.php' => '?id=' . $post, 'revisions.php' => '?post_id=' . $post, 'page-edit.php' => '?id=' . $pageId,
        'user-edit.php' => '?id=' . (int)bts_row($site, 'users', "username = 'reader'")['id']];
    $wrong = [];
    $pages = 0;
    foreach (glob(bts_site($site)['root'] . '/admin/*.php') ?: [] as $file) {
        $name = basename($file);
        if ($name[0] === '_' || $name === 'logout.php') {
            continue;
        }
        $jar = $owner;
        $answer = bts_request($site, '/admin/' . $name . ($query[$name] ?? ''), $jar);
        $pages += cs_is_html($answer['body']) ? 1 : 0;
        if ((cs_is_html($answer['body']) && cs_type($answer) !== CS_HTML) || str_contains(cs_type($answer), '8859') || str_contains(cs_type($answer), ' and ')) {
            $wrong[] = $name . ' (' . cs_type($answer) . ')';
        }
    }
    bts_check($pages > 35 && $wrong === [], 'All ' . $pages . ' Admin pages the owner can open name UTF-8' . ($wrong === [] ? '' : ': not ' . implode(', ', $wrong)));

    // Everything that is no page keeps its type.
    foreach (['/feed.xml' => 'application/rss+xml; charset=utf-8', '/stream/feed.xml' => 'application/rss+xml; charset=utf-8', '/sitemap.xml' => 'application/xml; charset=utf-8', '/sitemap.xsl' => 'text/xsl; charset=utf-8',
        '/robots.txt' => 'text/plain; charset=utf-8', '/manifest.php' => 'application/manifest+json; charset=utf-8', '/pwa-icon.php?size=192' => 'image/png', '/stream-like.php?slugs=accents' => 'application/json; charset=utf-8',
        '/api/v1/status' => 'application/json; charset=utf-8'] as $path => $type) {
        $answer = bts_request($site, $path, $visitor);
        bts_check(cs_type($answer) === $type, $path . ' keeps its type (' . cs_type($answer) . ')');
    }
    $token = bts_token(bts_request($site, '/admin/analytics.php', $owner)['body']);
    $csv = bts_request($site, '/admin/analytics.php', $owner, ['csrf_token' => $token, 'analytics_action' => 'export_csv', 'range' => '30d']);
    bts_check(cs_type($csv) === 'text/csv; charset=utf-8' && str_starts_with($csv['body'], 'report_date,'), 'The Analytics CSV keeps its type (' . cs_type($csv) . ')');
    $export = cs_export($site, $owner);
    bts_check(cs_type($export) === 'application/zip' && str_starts_with($export['body'], 'PK'), 'An export keeps its type (' . cs_type($export) . ')');

    // Site Identity, as a browser sends it.
    $saved = CS_TAGLINE . '!';
    cs_send_form($site, '/admin/site-identity.php', $owner, 'name="site_tagline"', ['site_tagline' => $saved]);
    $stored = (string)(bts_row($site, 'settings', "setting_key = 'site_tagline'", [], 'setting_key ASC')['setting_value'] ?? '');
    bts_check($stored === $saved, 'Saving Site Identity keeps the tagline typed into it (' . ($stored === '' ? 'nothing stored' : $stored) . ')');
    bts_pdo()->prepare('UPDATE `' . $prefix . "settings` SET setting_value = ? WHERE setting_key = 'site_tagline'")->execute([CS_TAGLINE]);
}

/** Download a Media export, step by step as the page's script asks for it. */
function cs_export(string $site, array &$owner): array
{
    $page = bts_request($site, '/admin/export.php', $owner);
    $answer = bts_request($site, '/admin/export.php', $owner, array_merge(bts_form_fields($page['body'], 'value="markdown"'), ['export_kind' => 'markdown', 'kind' => 'markdown']));
    for ($step = 0; $step < 20 && cs_type($answer) !== 'application/zip'; $step++) {
        $next = $answer['location'] !== '' ? (string)parse_url($answer['location'], PHP_URL_PATH) . ((string)parse_url($answer['location'], PHP_URL_QUERY) !== '' ? '?' . parse_url($answer['location'], PHP_URL_QUERY) : '') : '';
        if ($next === '') {
            break;
        }
        $answer = bts_request($site, $next, $owner);
    }
    return $answer;
}

bts_section('Where PHP\'s settings name ISO-8859-1, the site is UTF-8', static function () use ($source): void {
    $site = cs_site($source, ['php_ini' => ['default_charset=ISO-8859-1', 'display_errors=1']]);
    cs_check_site($site);

    $report = bts_temp_dir('character-set');
    if (bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
        $typed = 'Crème brûlée, 5 €, „Zoë” …';
        $run = bts_command(['node', __DIR__ . '/character-set-browser-test.cjs', bts_site($site)['base'], BTS_OWNER_PASSWORD, $report, $typed], $report . '/browser.log', 120);
        $result = json_decode((string)@file_get_contents($report . '/result.json'), true) ?: [];
        $steps = (array)($result['steps'] ?? []);
        if (!bts_check($run['status'] === 0 && isset($steps['saved']), 'Chrome completed every step (' . implode(', ', array_keys($steps)) . (($result['error'] ?? '') !== '' ? '; ' . $result['error'] : '') . ')')) {
            fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log') . "\n");
        }
        bts_check(($steps['home']['charset'] ?? '') === 'UTF-8' && str_contains((string)($steps['home']['text'] ?? ''), 'Un café très serré, “déjà vu”.'), 'Chrome reads Home as UTF-8 and shows its accents right (' . ($steps['home']['charset'] ?? '') . ')');
        bts_check(($steps['form']['before'] ?? '') === CS_TAGLINE, 'Site Identity shows the tagline as it is stored (' . ($steps['form']['before'] ?? '') . ')');
        $stored = (string)(bts_row($site, 'settings', "setting_key = 'site_tagline'", [], 'setting_key ASC')['setting_value'] ?? '');
        bts_check($stored === $typed && ($steps['saved']['after'] ?? '') === $typed, 'A tagline typed there in Chrome is kept (' . $stored . ')');
    }
    bts_site_stop($site);
});

bts_section('The installer names UTF-8 as well', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'install' => false, 'php_ini' => ['default_charset=ISO-8859-1']]);
    $visitor = [];
    foreach (['/install.php', '/install.php?step=database', '/install.php?step=setup', '/install.php?step=complete'] as $path) {
        $answer = bts_request($site, $path, $visitor);
        if ($answer['status'] === 302) {
            continue;
        }
        bts_check(cs_is_html($answer['body']) && cs_type($answer) === CS_HTML, $path . ' names UTF-8 (HTTP ' . $answer['status'] . ', ' . cs_type($answer) . ')');
    }
    $refused = bts_request($site, '/install.php', $visitor, ['install_token' => 'not-the-token', 'step' => 'database']);
    bts_check(cs_is_html($refused['body']) && cs_type($refused) === CS_HTML, 'The installer\'s notice of a refused request names UTF-8 (HTTP ' . $refused['status'] . ', ' . cs_type($refused) . ')');
    bts_site_stop($site);
});

bts_section('Under PHP-FPM behind Nginx, with ISO-8859-1 locked, the site is UTF-8', static function () use ($source): void {
    if (bts_fpm_missing('The character set under PHP-FPM', (string)getenv('BMS_CHARACTER_SET_TEST_REQUIRE')) !== '') {
        return;
    }
    $site = cs_site($source, ['address' => bts_free_address(), 'serve' => false]);
    try {
        bts_fpm_serve($site, ['php_admin_value[default_charset] = ISO-8859-1'], static fn(string $log) => cs_check_site($site));
    } finally {
        bts_site_stop($site);
    }
});

bts_finish('Character set regression test');
