<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/media.php';
require_once __DIR__ . '/../_bonumark_stream/app/portability.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');

// Keep other export formats available if an installation is missing renderer files.
$staticRendererReady = false;
ob_start();
try {
    if (is_file(__DIR__ . '/../_bonumark_stream/app/renderer.php')
        && is_file(__DIR__ . '/../_bonumark_stream/app/pages.php')) {
        require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
        $staticRendererReady = function_exists('bms_generate_static_site_export')
            && function_exists('bms_generate_static_page_exports');
    }
} catch (Throwable $e) {
    $staticRendererReady = false;
} finally {
    ob_end_clean();
}

/**
 * Add every file under $baseDir. With $storeCompressed, files whose format is
 * already compressed, such as photos, audio, and video, are stored as they
 * are instead of compressed again, which saves time on large media folders.
 */
function bms_export_add_directory(ZipArchive $zip, string $baseDir, string $zipPrefix = '', bool $storeCompressed = false): void
{
    if (!is_dir($baseDir)) {
        return;
    }
    $baseDir = rtrim($baseDir, '/\\');
    $stored = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'mp3', 'm4a', 'ogg', 'mp4', 'webm', 'mov', 'pdf', 'docx', 'zip'];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($baseDir, FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        $path = $file->getPathname();
        $relative = ltrim(str_replace('\\', '/', substr($path, strlen($baseDir))), '/');
        $name = trim($zipPrefix . '/' . $relative, '/');
        if (!$zip->addFile($path, $name)) {
            throw new RuntimeException('Could not add a file to the export ZIP.');
        }
        if ($storeCompressed && in_array(strtolower(pathinfo($name, PATHINFO_EXTENSION)), $stored, true)) {
            $zip->setCompressionName($name, ZipArchive::CM_STORE);
        }
    }
}


function bms_export_add_string(ZipArchive $zip, string $name, string $contents): void
{
    if (!$zip->addFromString($name, $contents)) {
        throw new RuntimeException('Could not add content to the export ZIP.');
    }
}


function bms_export_markdown_from_database(ZipArchive $zip): int
{
    $count = 0;
    $manifest = [
        'generated_at' => date('c'),
        'source' => 'database-first-content-records',
        'version' => bms_version(),
        'format_version' => bms_portability_format_version(),
        'items' => [],
    ];
    $sections = [
        'published' => 'posts/published',
        'drafts' => 'posts/drafts',
        'scheduled' => 'posts/scheduled',
        'pages/published' => 'pages/published',
        'pages/drafts' => 'pages/drafts',
    ];
    foreach ($sections as $section => $zipDir) {
        foreach (bms_list_content_records($section) as $page) {
            $slug = bms_slugify((string)($page['slug'] ?? ''));
            if ($slug === '') {
                $slug = 'content-' . (++$count);
            }
            $filename = $slug . '.md';
            // The stored document plus the publication fields kept in database
            // columns: the publication instant and the pin state.
            $raw = bms_portability_export_document($page);
            $zipPath = 'markdown/' . trim($zipDir, '/') . '/' . $filename;
            bms_export_add_string($zip, $zipPath, $raw);
            $manifest['items'][] = [
                'path' => $zipPath,
                'title' => (string)($page['title'] ?? ''),
                'slug' => $slug,
                'status' => (string)($page['status'] ?? ''),
                'content_type' => (string)($page['content_type'] ?? $page['post_type'] ?? 'stream'),
                'date' => (string)($page['date'] ?? ''),
            ];
            $count++;
        }
    }
    bms_export_add_string($zip, 'markdown/manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    // Media library details, including files no post uses. A Full export also
    // carries the files; Import restores both.
    bms_export_add_string($zip, bms_portability_media_manifest_entry(), json_encode(bms_portability_media_manifest(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    bms_export_add_string($zip, 'markdown/README.txt', "This Markdown export was generated from database-first Bonumark Stream content records. Markdown is export output and import material only.\n\nThis is a content-only export, not a backup. It carries Stream Posts, Pages, and media library details. It does not carry comments, commenter accounts, settings, analytics, Profiles, the Local Places directory, or ActivityPub state. Use server backups of the database and site files for full recovery.\n");
    return $count;
}

/**
 * Settings that hold secrets. Their values are never written to an export.
 *
 * @return list<string>
 */
function bms_export_secret_setting_keys(): array
{
    return ['mail_smtp_password'];
}

function bms_export_database_tables(): array
{
    $prefix = bms_table_prefix();
    $like = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%';
    try {
        $stmt = bms_db()->query('SHOW TABLES LIKE ' . bms_db()->quote($like));
        $tables = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
        sort($tables, SORT_NATURAL);
        return $tables;
    } catch (Throwable $e) {
        $fallback = [
            'settings', 'users', 'posts', 'terms', 'post_terms', 'revisions', 'login_attempts',
            'upgrade_history', 'migrations', 'media', 'trash', 'autosaves', 'stream_likes',
            'stream_like_attempts', 'comments', 'mail_test_deliveries', 'registration_invites',
            'password_reset_tokens', 'password_reset_attempts', 'email_verification_attempts',
            'api_tokens', 'api_audit_log', 'api_rate_limit_attempts', 'api_idempotency_keys',
            'analytics_daily',
        ];
        return array_map('bms_table', $fallback);
    }
}

function bms_export_database_sql(): string
{
    $tables = bms_export_database_tables();
    $sql = "-- Bonumark Stream database export\n-- Generated: " . date('c') . "\n-- Warning: this private backup may contain password hashes, email addresses, API token hashes, security logs, and account data.\n-- The SMTP password is never included.\n\n";
    $settingsTable = bms_table('settings');
    $secretSettings = bms_export_secret_setting_keys();
    foreach ($tables as $table) {
        $safeTable = preg_replace('/[^A-Za-z0-9_]/', '', $table) ?: '';
        if ($safeTable === '' || !str_starts_with($safeTable, bms_table_prefix())) {
            continue;
        }
        try {
            $rows = bms_db()->query('SELECT * FROM `' . $safeTable . '`')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable $e) {
            continue;
        }
        $sql .= "-- Table: {$safeTable}\n";
        foreach ($rows as $row) {
            if ($safeTable === $settingsTable && in_array((string)($row['setting_key'] ?? ''), $secretSettings, true)) {
                continue;
            }
            $columns = array_map(fn($c) => '`' . str_replace('`', '``', $c) . '`', array_keys($row));
            $values = array_map(function ($value) {
                if ($value === null) { return 'NULL'; }
                return bms_db()->quote((string)$value);
            }, array_values($row));
            $sql .= 'INSERT INTO `' . $safeTable . '` (' . implode(', ', $columns) . ') VALUES (' . implode(', ', $values) . ");\n";
        }
        $sql .= "\n";
    }
    return $sql;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    $kind = (string)($_POST['export_kind'] ?? '');
    if (!class_exists('ZipArchive')) {
        bms_flash('Export requires PHP ZipArchive. Ask the host to enable it.', 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    $path = null;
    $staticTargetRoot = null;
    $zip = null;
    $download = null;
    $exportError = null;
    $filename = 'bonumark-stream-export-' . $kind . '-' . date('Ymd-His') . '.zip';
    // Buffer diagnostics until generation and finalization have both succeeded.
    // No download headers or bytes are emitted for a failed build.
    ob_start();
    try {
        if (!in_array($kind, ['markdown', 'static', 'media', 'database', 'full'], true)) {
            throw new RuntimeException('Unknown export type.');
        }
        if (($kind === 'static' || $kind === 'full') && !$staticRendererReady) {
            throw new RuntimeException('Static renderer unavailable.');
        }
        $tmp = bms_root_path('tmp/exports');
        if (!is_dir($tmp) && !mkdir($tmp, 0755, true)) {
            throw new RuntimeException('Could not create export directory.');
        }
        // Separate working names prevent simultaneous downloads from colliding.
        $path = tempnam($tmp, 'export-');
        if ($path === false || dirname($path) !== realpath($tmp)) {
            throw new RuntimeException('Could not create temporary export file.');
        }
        $zip = new ZipArchive();
        if ($zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create export ZIP.');
        }
        if ($kind === 'markdown' || $kind === 'full') {
            bms_export_markdown_from_database($zip);
            bms_export_add_directory($zip, bms_content_path('versions'), 'content/versions');
        }
        if ($kind === 'static' || $kind === 'full') {
            $staticTargetRoot = bms_static_site_export_root('export-' . bin2hex(random_bytes(12)));
            bms_generate_static_site_export($staticTargetRoot);
            // Zero posts is valid, but even an empty site must have a homepage.
            $index = bms_static_site_export_path('index.html', $staticTargetRoot);
            if (!is_file($index) || filesize($index) === 0) {
                throw new RuntimeException('Static generation did not produce a homepage.');
            }
            bms_export_add_directory($zip, $staticTargetRoot, 'static');
            bms_export_add_directory($zip, bms_public_path('assets'), 'static/assets');
            // A Full export carries the media files once, in media/ below.
            if ($kind === 'static') {
                bms_export_add_directory($zip, bms_public_path('media'), 'static/media', true);
            }
        }
        if ($kind === 'media' || $kind === 'full') {
            bms_export_add_directory($zip, bms_public_path('media'), 'media', true);
        }
        if ($kind === 'database' || $kind === 'full') {
            bms_export_add_string($zip, 'database/bonumark.sql', bms_export_database_sql());
        }
        $exportNote = $kind === 'full'
            ? "Media: stored once, in media/. To publish the static copy in static/, copy media/ to static/media/.\n"
            : '';
        bms_export_add_string($zip, 'EXPORT.txt', "Bonumark Stream export\nType: {$kind}\nVersion: " . bms_version() . "\nGenerated: " . date('c') . "\n" . $exportNote);
        // addFile() reads source bytes at close(), not when it is queued.
        if (!$zip->close()) {
            throw new RuntimeException('Could not finalize export ZIP.');
        }
        $zip = null;
        $download = fopen($path, 'rb');
        $stat = is_resource($download) ? fstat($download) : false;
        if ($stat === false || $stat['size'] < 1) {
            throw new RuntimeException('Could not read finalized export ZIP.');
        }
    } catch (Throwable $e) {
        bms_log_admin_exception('export', $e);
        $exportError = 'Export failed. No download was created. Check available storage and the export renderer, then try again.';
    } finally {
        // Release libzip before removing any queued files, including on failure.
        try {
            unset($zip);
            if ($staticTargetRoot !== null && is_dir($staticTargetRoot)) {
                bms_delete_directory($staticTargetRoot);
                if (is_dir($staticTargetRoot)) {
                    throw new RuntimeException('Could not clean static export output.');
                }
            }
        } catch (Throwable $e) {
            bms_log_admin_exception('export-cleanup', $e);
            $exportError = 'Export failed. No download was created. Temporary output could not be cleaned up.';
        } finally {
            ob_end_clean();
        }
    }
    if ($exportError !== null) {
        if (is_resource($download)) { fclose($download); }
        if (is_string($path) && is_file($path)) { unlink($path); }
        bms_flash($exportError, 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    try {
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        header('Content-Length: ' . $stat['size']);
        fpassthru($download);
    } finally {
        fclose($download);
        unlink($path);
    }
    exit;
}

bms_admin_header('Export');
$zipReady = class_exists('ZipArchive');
$staticReady = $staticRendererReady;
?>
<div class="system-workspace">
<p class="system-intro">Exports are content-only portability, not a backup. Import can bring an export's posts, Pages, and media into another Bonumark Stream site.</p>
<?php if (!$zipReady): ?>
<div class="system-warning"><h2>Exports unavailable</h2><p>PHP ZipArchive is unavailable. Your host must enable the Zip extension before any export can be created.</p></div>
<?php endif; ?>
<?php if (!$staticReady): ?>
<div class="system-warning"><h2>Static output unavailable</h2><p>The static renderer is unavailable in this request. Static Site and Full package downloads are disabled here because they cannot include the expected HTML output. Markdown, Media and Database remain available when ZipArchive is enabled.</p></div>
<?php endif; ?>
<section class="system-section export-scope"><h2>What Import can restore</h2>
<dl class="system-facts">
  <div><dt>Included</dt><dd>Stream Posts and Pages, including drafts and scheduled posts, with their dates and publication times, tags, SEO title and robots setting, link previews, locations, photo galleries, and pin state. Media library details: original file names, descriptions, and captions, including media no post uses. Full exports also carry the media files.</dd></div>
  <div><dt>Not included</dt><dd>Comments, commenter accounts, settings, and analytics. Profiles, the Local Places directory, and ActivityPub state are not included either. The SQL file in Database and Full exports is a private reference copy; Import never runs it.</dd></div>
  <div><dt>Full recovery</dt><dd>Keep server backups of the database and the site files, including <code>_bonumark_stream/config.php</code> and <code>media/</code>. Restoring those backups is the only way to recover everything.</dd></div>
</dl>
</section>
<section class="system-section"><h2>Portable content and public-facing outputs</h2><p class="meta">Review the contents before sharing. Markdown includes draft and scheduled content, stored content versions, and media library details such as original file names; public media can include files used by unpublished content.</p>
<div class="system-export-list">
<?php foreach ([
  'markdown' => ['Markdown', 'Stream Posts and Pages from database records, including drafts and scheduled posts, with front matter, publication times, pin state, media library details, and stored content versions. Media files are not included; use Full to move media too.'],
  'static' => ['Static Site', 'A portable HTML copy with feeds, assets and media, using the existing public renderer. The live site continues to render dynamically.'],
  'media' => ['Media', 'Files from the public media directory. Use to move or keep a copy of uploaded media. Import restores media from a Full export, not from this file alone.'],
] as $key => $copy): ?>
<form method="post" class="system-export-row">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="export_kind" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
  <div><h3><?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?></h3><p><?= htmlspecialchars($copy[1], ENT_QUOTES, 'UTF-8') ?></p></div>
  <button type="submit" class="secondary-button" <?= $zipReady && ($key !== 'static' || $staticReady) ? '' : 'disabled' ?>>Export <?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?></button>
</form>
<?php endforeach; ?>
</div></section>
<section class="system-section"><h2>Private database packages</h2>
<div class="system-warning"><strong>Sensitive account and security data</strong><p>Database and Full exports can contain password hashes, email addresses, private configuration-related records, API-token hashes, invites, reset records and security logs. They never include the SMTP password. Store them securely. Do not distribute them publicly.</p></div>
<div class="system-export-list">
<?php foreach ([
  'database' => ['Database', 'Database table contents as SQL INSERT records, for reference. This export does not include CREATE TABLE schema and is not a backup.'],
  'full' => ['Full package', 'Markdown, content versions, static output, media and the private database export in one ZIP. Media files are included once, in media/. Import restores its posts, Pages, and media. This is not a server snapshot or a backup of configuration.'],
] as $key => $copy): ?>
<form method="post" class="system-export-row">
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="export_kind" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
  <div><h3><?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?> <span class="operation-risk-label is-sensitive">Private</span></h3><p><?= htmlspecialchars($copy[1], ENT_QUOTES, 'UTF-8') ?></p></div>
  <button type="submit" class="secondary-button" <?= $zipReady && ($key !== 'full' || $staticReady) ? '' : 'disabled' ?>>Export <?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?></button>
</form>
<?php endforeach; ?>
</div></section>
<p class="system-note">Each export downloads as a ZIP. Bonumark removes its temporary export file after streaming the download. Import restores Stream Posts, Pages, and media from a Markdown or Full export; it does not execute the database SQL.</p>
</div>
<?php bms_admin_footer(); ?>
