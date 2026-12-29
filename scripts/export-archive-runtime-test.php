<?php
/**
 * Actual export archive acceptance and failure checks against a disposable install
 * (scripts/fixtures/disposable-site.php).
 * Uses real authenticated HTTP downloads, the core renderer and synthetic records.
 * --archive-only runs the same content assertions against an unchanged baseline.
 * BMS_EXPORT_TEST_SOURCE optionally selects that baseline; never use an installed tree.
 * BMS_EXPORT_TEST_REPORT writes manifests/assertions only, never archive or SQL bytes.
 * With the public menu and its account links on, it checks that the live menu
 * keeps them and the owner's Static Site Export leaves them out, and that the
 * export builder puts the render state back after each static phase.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_EXPORT_TEST_SOURCE') ?: dirname(__DIR__);
$archiveOnly = in_array('--archive-only', $argv, true);
$report = ['assertions' => [], 'archives' => []];

/** bts_check(), with the result kept for the BMS_EXPORT_TEST_REPORT report. */
function bms_export_check(bool $condition, string $label): void
{
    $GLOBALS['report']['assertions'][] = ['label' => $label, 'passed' => $condition];
    bts_check($condition, $label);
}

// The report is written however the test ends.
register_shutdown_function(static function (): void {
    $report = $GLOBALS['report'];
    $report['passed'] = count(array_filter($report['assertions'], static fn(array $assertion): bool => $assertion['passed']));
    $report['failed'] = array_column(array_filter($report['assertions'], static fn(array $assertion): bool => !$assertion['passed']), 'label');
    $reportPath = (string)getenv('BMS_EXPORT_TEST_REPORT');
    if ($reportPath !== '') { file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)); }
});

$site = bts_site_start([
    'source' => $source,
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Export Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'comments_enabled' => '0'],
    'accounts' => ['commenter' => 'commenter'],
    'php_ini' => ['opcache.enable=0', 'display_errors=1'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
ini_set('session.save_path', $root . '/sessions');
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bms_export_check(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
$sessionTokens = [];
// The owner signs in remembered, so the export is checked against both of
// the owner's cookies.
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username, BTS_OWNER_PASSWORD, ['remember' => $username === 'owner']);
    $sessionTokens[$username] = $login['token'];
    bms_export_check($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}

require_once $root . '/_bonumark_stream/app/pages.php';
$owner =& $sessions['owner'];
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();

$report['runtime'] = ['php' => PHP_VERSION, 'database' => $pdo->getAttribute(PDO::ATTR_SERVER_VERSION)];
$fixtures = [
    ['public-post', 'Published Stream Title', 'Published stream body with **faithful words**.', 'published', 'stream'],
    ['public-page', 'Published Page Title', 'Published page body with **faithful words**.', 'published', 'page'],
    ['private-draft', 'PRIVATE DRAFT TITLE', 'PRIVATE DRAFT BODY', 'draft', 'stream'],
    ['future-post', 'PRIVATE SCHEDULED TITLE', 'PRIVATE SCHEDULED BODY', 'scheduled', 'stream'],
    ['private-page', 'PRIVATE PAGE TITLE', 'PRIVATE PAGE BODY', 'draft', 'page'],
];
foreach ($fixtures as [$slug, $title, $body, $status, $type]) {
    $fields = ['title' => $title, 'seo_title' => $title, 'slug' => $slug, 'status' => $status,
        'content_type' => $type, 'date' => '2026-01-02', 'featured_media' => $slug === 'public-post' ? 'media/synthetic.png' : ''];
    if ($status === 'scheduled') { $fields['scheduled_at'] = '2099-01-02 12:00:00'; }
    $page = bms_parse_markdown_string(bms_build_markdown_document($fields, $body));
    $section = $type === 'page' ? 'pages/' . ($status === 'draft' ? 'drafts' : 'published') : ($status === 'draft' ? 'drafts' : $status);
    bms_upsert_database_content($page, $section, $slug . '.md', $ownerId);
}
// Generated, non-owner media and a stored file version, both intentionally tiny.
$media = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+aWQAAAABJRU5ErkJggg==');
file_put_contents($root . '/media/synthetic.png', $media);
$mediaInsert = $pdo->prepare("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, alt_text, caption, uploaded_by, created_at, updated_at) VALUES ('synthetic.png', 'synthetic.png', 'media/synthetic.png', 'image/png', ?, 'Synthetic pixel', '', ?, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
$mediaInsert->execute([strlen($media), $ownerId]);
bms_export_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn() === 1, 'Synthetic attachment has a database Media record');
bms_write_file(bms_content_path('versions/public-post/synthetic.md'), "Synthetic stored version.\n");

$exportPath = $root . '/admin/export.php';
$originalExport = (string)file_get_contents($exportPath);
$rendererPath = $root . '/_bonumark_stream/app/renderer.php';
$originalRenderer = (string)file_get_contents($rendererPath);
$form = bts_request($site, '/admin/export.php', $owner);
$token = bts_token($form['body']);
$post = static function (string $kind) use ($site, &$owner, $token): array {
    return bts_request($site, '/admin/export.php', $owner, ['csrf_token' => $token, 'export_kind' => $kind]);
};
$clean = static function (string $label) use ($root): void {
    bms_export_check((glob($root . '/_bonumark_stream/tmp/exports/*') ?: []) === [], $label . ': temporary ZIP output removed');
};
$inspect = static function (array $response, string $kind, string $label) use ($root, $token, &$owner, $media, $clean): array {
    $headers = implode("\n", $response['headers']);
    bms_export_check($response['status'] === 200, $label . ': HTTP 200');
    bms_export_check(str_contains($headers, 'Content-Type: application/zip'), $label . ': ZIP MIME');
    bms_export_check(preg_match('/Content-Disposition: attachment; filename="bonumark-stream-export-' . $kind . '-\d{8}-\d{6}\.zip"/', $headers) === 1, $label . ': download filename contract');
    bms_export_check(preg_match('/Content-Length: (\d+)/i', $headers, $length) === 1 && (int)$length[1] === strlen($response['body']), $label . ': exact download length');
    bms_export_check(str_contains(strtolower($headers), 'no-store'), $label . ': private no-store response');
    $path = $root . '/received.zip';
    file_put_contents($path, $response['body']);
    $archive = new ZipArchive();
    $opened = $archive->open($path, ZipArchive::CHECKCONS) === true;
    bms_export_check($opened, $label . ': downloaded bytes open with ZIP consistency check');
    $entries = [];
    $manifest = [];
    if ($opened) {
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $name = $archive->getNameIndex($i);
            $bytes = $archive->getFromIndex($i);
            bms_export_check(is_string($bytes), $label . ': readable entry ' . $name);
            $entries[$name] = (string)$bytes;
            $manifest[] = ['path' => $name, 'bytes' => strlen((string)$bytes), 'sha256' => hash('sha256', (string)$bytes)];
        }
        $archive->close();
    }
    unlink($path);
    usort($manifest, static fn($a, $b) => strcmp($a['path'], $b['path']));
    $GLOBALS['report']['archives'][$label] = ['status' => $response['status'], 'entry_count' => count($manifest), 'entries' => $manifest];
    bms_export_check(str_contains($entries['EXPORT.txt'] ?? '', "Type: {$kind}\nVersion: " . bms_version()), $label . ': export metadata retained');
    $allowed = match ($kind) {
        'static' => ['static/', 'EXPORT.txt'],
        'full' => ['static/', 'markdown/', 'content/versions/', 'media/', 'database/', 'EXPORT.txt'],
        'markdown' => ['markdown/', 'content/versions/', 'EXPORT.txt'],
        'media' => ['media/', 'EXPORT.txt'],
        'database' => ['database/', 'EXPORT.txt'],
    };
    $unexpected = array_filter(array_keys($entries), static function ($name) use ($allowed): bool {
        foreach ($allowed as $prefix) { if (str_starts_with($name, $prefix)) { return false; } }
        return true;
    });
    bms_export_check($unexpected === [], $label . ': existing archive category layout only');
    if ($kind === 'static' || $kind === 'full') {
        foreach (['index.html', 'stream/index.html', 'stream/public-post/index.html', 'pages/public-page/index.html', 'feed.xml', 'stream/feed.xml', 'sitemap.xml', 'robots.txt', 'assets/style.css', 'assets/stream.js', 'assets/themes/default/assets/css/theme.css'] as $required) {
            bms_export_check(isset($entries['static/' . $required]) && $entries['static/' . $required] !== '', $label . ': includes ' . $required);
        }
        bms_export_check(!isset($entries['static/sitemap.xsl']), $label . ': no sitemap.xsl');
        // A static server ignores the query: each file the static homepage
        // links must be in the copy at its path, and a fingerprint in its
        // address must name the copied bytes.
        preg_match_all('/<(?:link|script)\b[^>]*\b(?:href|src)="(\/assets\/[^"?#]+)(\?[^"#]*)?"/', $entries['static/index.html'] ?? '', $links, PREG_SET_ORDER);
        $unresolved = [];
        $themeSheets = 0;
        foreach ($links as $link) {
            $file = 'static' . $link[1];
            parse_str(ltrim(html_entity_decode($link[2] ?? '', ENT_QUOTES | ENT_HTML5), '?'), $query);
            $fingerprint = (string)($query['h'] ?? '');
            if (!isset($entries[$file]) || ($fingerprint !== '' && $fingerprint !== substr(hash('sha256', $entries[$file]), 0, 16))) {
                $unresolved[] = $link[1] . ($link[2] ?? '');
            }
            if (str_starts_with($link[1], '/assets/themes/') && str_ends_with($link[1], '.css') && $fingerprint !== '') {
                $themeSheets++;
            }
        }
        bms_export_check($links !== [] && $unresolved === [], $label . ': every file the static homepage links is in the static copy, under the fingerprint of its bytes' . ($unresolved === [] ? ' (' . count($links) . ' files)' : ' (' . implode(', ', $unresolved) . ')'));
        bms_export_check($themeSheets > 0, $label . ': the static homepage links the theme stylesheet by the fingerprint of its bytes');
        bms_export_check(str_contains($entries['static/index.html'] ?? '', 'Published stream body with <strong>faithful words</strong>.'), $label . ': homepage faithful body');
        bms_export_check(str_contains($entries['static/stream/public-post/index.html'] ?? '', 'Published Stream Title') && str_contains($entries['static/stream/public-post/index.html'] ?? '', 'Published stream body with <strong>faithful words</strong>.'), $label . ': Stream title and body');
        bms_export_check(str_contains($entries['static/pages/public-page/index.html'] ?? '', 'Published Page Title') && str_contains($entries['static/pages/public-page/index.html'] ?? '', 'Published page body with <strong>faithful words</strong>.'), $label . ': Page title and body');
        if ($kind === 'static') {
            bms_export_check(($entries['static/media/synthetic.png'] ?? '') === $media, $label . ': static media byte fidelity');
        } else {
            // A Full export carries each media file once, in media/.
            $staticMedia = array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'static/media/'));
            bms_export_check($staticMedia === [], $label . ': media is stored once, not again under static/media/');
            bms_export_check(str_contains($entries['EXPORT.txt'] ?? '', 'copy media/ to static/media/'), $label . ': EXPORT.txt says where the static copy finds its media');
        }
        bms_export_check(str_contains($entries['static/index.html'] ?? '', 'href="/stream/public-post/"') && str_contains($entries['static/index.html'] ?? '', '/media/synthetic.png'), $label . ': existing root-relative public links');
        foreach (['static/feed.xml', 'static/stream/feed.xml', 'static/sitemap.xml'] as $xml) {
            bms_export_check(isset($entries[$xml]) && @simplexml_load_string($entries[$xml]) !== false, $label . ': valid ' . $xml);
            bms_export_check(str_contains($entries[$xml] ?? '', '/stream/public-post/'), $label . ': public URL in ' . $xml);
        }
        $html = implode("\n", array_filter($entries, static fn($key) => str_ends_with($key, '.html'), ARRAY_FILTER_USE_KEY));
        foreach (['PRIVATE DRAFT', 'PRIVATE SCHEDULED', 'PRIVATE PAGE', 'PRIVATE SESSION NOTICE', 'name="csrf_token"', 'data-stream-quick-edit-form', 'data-stream-quick-edit-open', 'data-stream-trash-form', 'Edit Page', 'Open full editor', 'stream-composer-mount', 'owner@example.test', $token] as $private) {
            bms_export_check(!str_contains($html, $private), $label . ': HTML excludes ' . (strlen($private) > 50 ? 'session CSRF token' : $private));
        }
        foreach ($owner as $cookie) { bms_export_check(!str_contains($html, $cookie), $label . ': HTML excludes session cookie'); }
        bms_export_check(!isset($entries['static/stream/private-draft/index.html']) && !isset($entries['static/stream/future-post/index.html']) && !isset($entries['static/pages/private-page/index.html']), $label . ': unpublished paths excluded');
        $publicText = implode("\n", array_filter($entries, static fn($key) => str_starts_with($key, 'static/') && preg_match('/\.(html|xml|txt)$/', $key), ARRAY_FILTER_USE_KEY));
        bms_export_check(!str_contains($publicText, 'PRIVATE DRAFT') && !str_contains($publicText, 'PRIVATE SCHEDULED') && !str_contains($publicText, 'PRIVATE PAGE'), $label . ': feeds/discovery also exclude unpublished content');
    }
    if ($kind === 'markdown' || $kind === 'full') {
        $manifestData = json_decode($entries['markdown/manifest.json'] ?? '', true);
        bms_export_check(($manifestData['source'] ?? '') === 'database-first-content-records' && count($manifestData['items'] ?? []) === 5, $label . ': all database-first Markdown items');
        foreach (['posts/published/public-post.md', 'posts/drafts/private-draft.md', 'posts/scheduled/future-post.md', 'pages/published/public-page.md', 'pages/drafts/private-page.md'] as $required) {
            bms_export_check(isset($entries['markdown/' . $required]), $label . ': Markdown path ' . $required);
        }
        bms_export_check(str_contains($entries['markdown/posts/drafts/private-draft.md'] ?? '', 'PRIVATE DRAFT BODY'), $label . ': private Markdown retained');
        bms_export_check(($entries['content/versions/public-post/synthetic.md'] ?? '') === "Synthetic stored version.\n", $label . ': stored content version retained');
        bms_export_check(isset($entries['markdown/README.txt']), $label . ': Markdown README retained');
    }
    if ($kind === 'media' || $kind === 'full') { bms_export_check(($entries['media/synthetic.png'] ?? '') === $media, $label . ': media byte fidelity'); }
    if ($kind === 'database' || $kind === 'full') {
        $sql = $entries['database/bonumark.sql'] ?? '';
        bms_export_check(str_contains($sql, 'INSERT INTO') && str_contains($sql, 'password_hash') && str_contains($sql, 'owner@example.test') && str_contains($sql, 'PRIVATE DRAFT BODY'), $label . ': private SQL categories retained');
        bms_export_check(str_contains($sql, 'Keep this file private: it may contain'), $label . ': SQL confidentiality warning retained');
        bms_export_check(str_contains($sql, 'not a backup') && !str_contains($sql, 'private backup'), $label . ': SQL header says the export is not a backup');
    }
    $clean($label);
    return $entries;
};

// Seed a private flash through the session file, never a public test endpoint.
$seedNotice = static function () use ($root, &$owner): void {
    $sessionId = $owner[bms_session_cookie_name()] ?? '';
    if (!preg_match('/^[A-Za-z0-9,-]+$/', $sessionId)) { throw new RuntimeException('Missing synthetic session.'); }
    $script = $root . '/seed-notice.php';
    file_put_contents($script, '<?php session_save_path(' . var_export($root . '/sessions', true) . '); session_id(' . var_export($sessionId, true) . '); session_start(); $_SESSION["flash"][] = ["type"=>"error","message"=>"PRIVATE SESSION NOTICE"]; session_write_close();');
    if (bts_command([PHP_BINARY, $script], $root . '/seed.log', 60)['status'] !== 0) { throw new RuntimeException('Could not seed private flash.'); }
    unlink($script);
};
foreach (['markdown', 'media', 'database', 'static', 'full'] as $kind) {
    $seedNotice();
    $response = $post($kind);
    if ($kind === 'markdown') { $roundTripBytes = $response['body']; }
    $inspect($response, $kind, $kind);
}
// Requests rejected before work must not allocate archive files.
foreach (['markdown', 'media', 'database', 'static', 'full'] as $kind) {
    foreach ([null, 'invalid'] as $invalid) {
        $fields = ['export_kind' => $kind];
        if ($invalid !== null) { $fields['csrf_token'] = $invalid; }
        $response = bts_request($site, '/admin/export.php', $owner, $fields);
        bms_export_check($response['status'] === 403, $kind . ': missing/invalid CSRF denied');
    }
    $response = bts_request($site, '/admin/export.php', $sessions['commenter'], ['csrf_token' => $sessionTokens['commenter'], 'export_kind' => $kind]);
    bms_export_check($response['status'] === 403, $kind . ': authenticated commenter denied');
    $response = bts_request($site, '/admin/export.php', $guest, ['csrf_token' => $token, 'export_kind' => $kind]);
    bms_export_check($response['status'] === 302 && str_ends_with($response['location'], '/admin/login.php'), $kind . ': guest redirected to login');
    $clean($kind . ' authorization');
}

if (!$archiveOnly) {
    // Admin Help describes exports the way the Export page does.
    $help = bts_request($site, '/admin/help.php', $owner);
    bms_export_check($help['status'] === 200 && str_contains($help['body'], 'An export is not a backup') && !str_contains($help['body'], 'private backup'), 'Admin Help says an export is not a backup');

    $reject = static function (string $kind, string $label) use ($post, $site, &$owner, $clean): void {
        $response = $post($kind);
        $headers = strtolower(implode("\n", $response['headers']));
        bms_export_check($response['status'] === 302 && str_ends_with($response['location'], '/admin/export.php'), $label . ': explicit failure redirect');
        bms_export_check(!str_contains($headers, 'application/zip') && !str_contains($headers, 'content-disposition:') && !str_contains($headers, 'content-length:'), $label . ': no download headers');
        bms_export_check($response['body'] === '', $label . ': no partial ZIP or diagnostics delivered');
        $form = bts_request($site, '/admin/export.php', $owner);
        bms_export_check(str_contains($form['body'], 'Export failed. No download was created.'), $label . ': error shown to owner');
        $clean($label);
    };
    // All fault doubles are installed in the temporary application only:
    // each replaces one exact line of the export builder.
    $builderPath = $root . '/_bonumark_stream/app/export-builder.php';
    $originalBuilder = (string)file_get_contents($builderPath);
    $fault = static function (string $search, string $replace) use ($builderPath, $originalBuilder): void {
        $instrumented = str_replace($search, $replace, $originalBuilder, $replaced);
        if ($replaced !== 1) { throw new RuntimeException('Cannot instrument the export builder at: ' . $search); }
        file_put_contents($builderPath, $instrumented);
    };
    $faults = [
        // The renderer throws after part of the static site is written.
        'generation throws after partial output' => ["                \$cursor['done'] = (int)\$cursor['done'] + 1;\n                return true;\n            }, (int)\$cursor['done'], 50);", "                \$cursor['done'] = (int)\$cursor['done'] + 1;\n                throw new RuntimeException('Injected renderer failure after partial output.');\n            }, (int)\$cursor['done'], 50);"],
        // The renderer returns without a homepage.
        'generation returns without homepage' => ["\$home = bms_render_stream_index_from_database(false, 1, 'home');", "\$home = '';"],
        // The archive cannot be opened, a listed file is gone when it is
        // added, and the archive cannot be finished.
        'ZIP open' => ["\$archive = fopen(\$archivePath, 'c+b');", "\$archive = false;"],
        'ZIP missing-file' => ["\$zip->addFile(\$entry, \$base . '/' . \$relative, \$compress);", "\$zip->addFile(\$entry, \$base . '/missing-' . \$relative, \$compress);"],
        'ZIP close' => ["\$copied = stream_copy_to_stream(\$this->central, \$this->archive);", "\$copied = -1;"],
    ];
    foreach (['static', 'full'] as $kind) {
        rename($rendererPath, $rendererPath . '.held');
        try {
            $reject($kind, $kind . ' renderer unavailable');
            bms_export_check($post('media')['status'] === 200, 'Missing renderer does not block Media export');
        } finally { rename($rendererPath . '.held', $rendererPath); }
        foreach ($faults as $label => [$search, $replace]) {
            $fault($search, $replace);
            try { $reject($kind, $kind . ' ' . $label); } finally { file_put_contents($builderPath, $originalBuilder); }
        }
        $inspect($post($kind), $kind, $kind . ' recovery after failure');
    }
    // Empty Stream still produces the index, Page, feeds and discovery files.
    $pdo->exec("UPDATE `{$prefix}posts` SET status='draft' WHERE slug='public-post'");
    foreach (['static', 'full'] as $kind) {
        $response = $post($kind);
        file_put_contents($root . '/empty.zip', $response['body']);
        $archive = new ZipArchive();
        $opened = $archive->open($root . '/empty.zip', ZipArchive::CHECKCONS) === true;
        bms_export_check($response['status'] === 200 && $opened, $kind . ': empty Stream archive succeeds');
        if ($opened) {
            foreach (['static/index.html', 'static/stream/index.html', 'static/pages/public-page/index.html', 'static/feed.xml', 'static/sitemap.xml'] as $entry) {
                bms_export_check($archive->locateName($entry) !== false, $kind . ': empty Stream includes ' . $entry);
            }
            bms_export_check($archive->locateName('static/stream/public-post/index.html') === false && str_contains((string)$archive->getFromName('static/index.html'), 'No stream posts'), $kind . ': no fabricated Stream content');
            $archive->close();
        }
        unlink($root . '/empty.zip');
        $clean($kind . ' empty Stream');
    }
    $reject('../invalid', 'Invalid export type');
    // Restore the fixture for dynamic and import/export regression checks.
    $pdo->exec("UPDATE `{$prefix}posts` SET status='published' WHERE slug='public-post'");
    $seedNotice();
    $dynamic = bts_request($site, '/index.php', $owner);
    bms_export_check($dynamic['status'] === 200 && str_contains($dynamic['body'], 'data-stream-quick-edit-form') && str_contains($dynamic['body'], 'PRIVATE SESSION NOTICE'), 'Normal authenticated dynamic rendering retains editing and private notices');
    $dynamic = bts_request($site, '/index.php?__bonumark_route=page&slug=public-page', $owner);
    bms_export_check($dynamic['status'] === 200 && str_contains($dynamic['body'], 'Edit Page'), 'Normal authenticated dynamic Page retains editing');

    // With the public menu and its account links on, the live site shows each
    // visitor their account links; the Static Site Export, made by the owner,
    // shows the menu without them.
    $menu = static function (string $html): array {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        libxml_clear_errors();
        $links = [];
        foreach ((new DOMXPath($document))->query('//nav[@id="site-primary-nav"]//a') as $link) {
            $links[] = trim((string)preg_replace('/\s+/u', ' ', $link->textContent)) . ' -> ' . $link->getAttribute('href');
        }
        return $links;
    };
    $navigation = bts_request($site, '/admin/navigation.php', $owner);
    $navigation = bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token($navigation['body']), 'nav_action' => 'add_custom', 'custom_label' => 'Exported link', 'custom_url' => '/pages/public-page/', 'custom_target' => '_self', 'primary_navigation_enabled' => '1', 'public_navigation_account_links_enabled' => '1']);
    bms_export_check($navigation['status'] === 302 && $pdo->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key='public_navigation_account_links_enabled'")->fetchColumn() === '1', 'Navigation turns on the public menu with account links');
    $liveOwner = $menu(bts_request($site, '/', $owner)['body']);
    $liveGuest = $menu(bts_request($site, '/', $guest)['body']);
    bts_check_same([$liveOwner, $liveGuest], [['Home -> /', 'Exported link -> /pages/public-page/', 'Profile -> /profile/owner', 'Dashboard -> /admin/'], ['Home -> /', 'Exported link -> /pages/public-page/', 'Profile -> /profile/owner', 'Sign in -> /account.php']], 'The live menu shows the owner and a guest their account links');
    $response = $post('static');
    file_put_contents($root . '/navigation.zip', $response['body']);
    $archive = new ZipArchive();
    $staticMenus = [];
    if ($archive->open($root . '/navigation.zip', ZipArchive::CHECKCONS) === true) {
        for ($i = 0; $i < $archive->numFiles; $i++) {
            if (str_ends_with((string)$archive->getNameIndex($i), '.html')) {
                $staticMenus[json_encode($menu((string)$archive->getFromIndex($i)))][] = $archive->getNameIndex($i);
            }
        }
        $archive->close();
    }
    unlink($root . '/navigation.zip');
    $clean('static navigation');
    bts_check_same(array_map('json_decode', array_keys($staticMenus)), [['Home -> /', 'Exported link -> /pages/public-page/']], 'Every page of the owner\'s Static Site Export shows the menu without account links, and without the Profile, which it has no page of (' . count($staticMenus[array_key_first($staticMenus) ?? ''] ?? []) . ' pages)');
    // The export builder renders with the static state on and puts back the
    // state it found, when a phase stops early and when it fails.
    $renderState = bts_run($site, <<<'PHP'
require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
require_once __DIR__ . '/_bonumark_stream/app/export-builder.php';
$menu = static function (): array {
    preg_match('/<nav\b[^>]*id="site-primary-nav"[^>]*>(.*?)<\/nav>/s', bms_render_public_header('page'), $nav);
    preg_match_all('/<a\b[^>]*>(.*?)<\/a>/s', $nav[1] ?? '', $links);
    return array_map(static fn(string $label): string => trim(html_entity_decode(strip_tags($label), ENT_QUOTES, 'UTF-8')), $links[1]);
};
$directory = __DIR__ . '/_bonumark_stream/tmp/render-state';
@mkdir($directory, 0700, true);
$phase = static function (callable $timeUp, bool $previous) use ($directory): array {
    bms_set_static_site_export_rendering($previous);
    $zip = BMS_ZipWriter::open($directory . '/export.zip', $directory . '/central.bin', []);
    $cursor = [];
    try {
        $finished = bms_export_static_phase('static_posts', $cursor, $zip, $directory, $timeUp);
        $outcome = $finished ? 'finished' : 'stopped';
    } catch (RuntimeException $e) {
        $outcome = $e->getMessage();
    }
    $zip->close();
    $after = bms_static_site_export_rendering();
    bms_set_static_site_export_rendering(false);
    return [$outcome, $after];
};
$during = [];
$result = ['before' => $menu()];
$result['stops'] = $phase(static function () use (&$during, $menu): bool { $during = [bms_static_site_export_rendering(), $menu()]; return true; }, false);
$result['during'] = $during;
$result['finishes'] = $phase(static fn(): bool => false, false);
$result['fails'] = $phase(static function (): bool { throw new RuntimeException('Synthetic stop'); }, false);
$result['nested'] = $phase(static fn(): bool => true, true);
$result['after'] = $menu();
array_map('unlink', glob($directory . '/*') ?: []);
rmdir($directory);
bts_out($result);
PHP);
    bts_check_same($renderState, [
        'before' => ['Home', 'Exported link', 'Profile', 'Sign in'],
        'stops' => ['stopped', false],
        'during' => [true, ['Home', 'Exported link']],
        'finishes' => ['finished', false],
        'fails' => ['Synthetic stop', false],
        'nested' => ['stopped', true],
        'after' => ['Home', 'Exported link', 'Profile', 'Sign in'],
    ], 'Static rendering leaves account links and the Profile out of the menu and puts the render state back after a phase stops, finishes, fails or runs nested');
    foreach (['tools', 'system-check', 'scheduled-tasks', 'export', 'import', 'import-markdown', 'upgrade', 'help'] as $route) {
        $response = bts_request($site, '/admin/' . $route . '.php', $owner);
        bms_export_check($response['status'] === 200, 'System route remains available: ' . $route);
        $response = bts_request($site, '/admin/' . $route . '.php', $sessions['commenter']);
        bms_export_check($response['status'] === 403, 'System route remains owner-only: ' . $route);
    }
    $before = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();
    $preview = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => $token, 'import_action' => 'preview'], ['files' => ['import_file' => ['synthetic-markdown.zip', 'application/zip', $roundTripBytes]]]);
    bms_export_check($preview['status'] === 200 && preg_match('/name="preview_token"\s+value="([^"]+)"/', $preview['body'], $match) === 1, 'Actual Markdown export can be uploaded to native importer preview');
    bms_export_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn() === $before, 'Import preview does not commit content');
    if (empty($match[1])) { throw new RuntimeException('Missing import preview token.'); }
    $previewToken = $match[1];
    $fields = ['import_action' => 'import', 'preview_token' => $previewToken, 'target_status' => 'draft', 'duplicate_policy' => 'rename', 'media_policy' => 'remote', 'preserve_dates' => '1', 'range_start' => '1', 'batch_size' => '0'];
    $denied = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => 'invalid'] + $fields);
    bms_export_check($denied['status'] === 403 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn() === $before, 'Import confirmation still requires valid CSRF');
    $imported = bts_request($site, '/admin/import.php', $owner, ['csrf_token' => $token] + $fields);
    $count = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts`")->fetchColumn();
    bms_export_check($imported['status'] === 302 && $count > $before, 'Explicit confirmation imports exported Markdown through existing importer');
    bms_export_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts` WHERE content_body LIKE '%faithful words%' AND status='draft'")->fetchColumn() > 0, 'Markdown round trip retains content in database records');
    // Every post got another slug, so the preview stays to show them.
    bms_export_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}import_previews`")->fetchColumn() === 1, 'A finished import that renamed posts keeps its preview');
    bts_request($site, '/admin/import.php', $owner, ['csrf_token' => $token, 'import_action' => 'clear']);
    bms_export_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}import_previews`")->fetchColumn() === 0 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}import_preview_items`")->fetchColumn() === 0, 'Clear Preview removes its private preview rows');
}
bms_export_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Export adds no migrations');
$report['completed'] = true;

// The harness removes the install when the test ends; this test also checks that it is gone.
bts_site_stop($site);
bms_export_check(!is_dir($root), 'Disposable installation removed');
$remaining = array_filter($pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN), static fn($table) => str_starts_with($table, $prefix));
bms_export_check($remaining === [], 'Only task tables removed, none remain');

bts_finish('Export archive regression');
