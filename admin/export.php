<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/media.php';
require_once __DIR__ . '/../_bonumark_stream/app/portability.php';
require_once __DIR__ . '/../_bonumark_stream/app/export-builder.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');

// Keep other export formats available if an installation is missing renderer files.
$staticRendererReady = false;
ob_start();
try {
    if (is_file(__DIR__ . '/../_bonumark_stream/app/renderer.php')
        && is_file(__DIR__ . '/../_bonumark_stream/app/pages.php')
        && is_file(__DIR__ . '/../_bonumark_stream/app/sitemap.php')) {
        require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
        require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
        require_once __DIR__ . '/../_bonumark_stream/app/sitemap.php';
        $staticRendererReady = true;
    }
} catch (Throwable $e) {
    $staticRendererReady = false;
} finally {
    ob_end_clean();
}

$exportKindLabels = ['markdown' => 'Markdown', 'static' => 'Static Site', 'media' => 'Media', 'database' => 'Database', 'full' => 'Full package'];

/**
 * Work on the export for about ten seconds. When it is finished, send the
 * ZIP and remove it; otherwise come back to Export, where the owner
 * continues. A failed step removes everything the export had written.
 *
 * A step assets/admin-steps.js sent gets its result as JSON instead, and
 * admin-steps.js sends the next one (bms_admin_step_json()). An export
 * finished that way is kept until admin-steps.js sends the Continue Export
 * form itself, which this answers with the download.
 */
function bms_export_run_and_respond(array $job): never
{
    $json = bms_admin_step_wants_json();
    $wasDone = !empty($job['done']);
    $download = null;
    $failure = null;
    // Buffer diagnostics until the archive is finished. No download headers
    // or bytes are sent for a failed build.
    ob_start();
    try {
        if (empty($job['done'])) {
            $job = bms_export_job_step($job, microtime(true) + bms_export_step_seconds());
        }
        if (!empty($job['done'])) {
            $download = fopen(bms_export_job_archive_path($job), 'rb');
            $stat = is_resource($download) ? fstat($download) : false;
            if ($stat === false || $stat['size'] < 1) {
                throw new RuntimeException('Could not read finalized export ZIP.');
            }
        }
    } catch (Throwable $e) {
        $failure = $e;
    } finally {
        ob_end_clean();
    }
    if ($failure !== null) {
        if (is_resource($download)) {
            fclose($download);
        }
        $busy = str_contains($failure->getMessage(), 'already running');
        if (!$busy) {
            bms_log_admin_exception('export', $failure);
            bms_export_job_delete($job);
            unset($_SESSION[bms_export_job_session_key()]);
        }
        $reason = bms_admin_exception_message($failure, '');
        if ($reason === '' && bms_database_error_in($failure) !== null) {
            $reason = 'The database could not be read. Start the export again.';
        }
        $message = $busy && $reason !== '' ? $reason : 'Export failed. No download was created. ' . ($reason !== '' ? $reason : 'Check available storage and the export renderer, then try again.');
        if ($json) {
            bms_admin_step_json('stopped', ['message' => $message, 'can_continue' => $busy]);
        }
        bms_flash($message, 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    if (empty($job['done'])) {
        if ($json) {
            bms_admin_step_json('continue', ['progress' => bms_export_job_progress_text($job)]);
        }
        // admin-steps.js continues an export it started on the page it
        // opens, and shows the progress there.
        if (!empty($_POST['export_auto'])) {
            bms_redirect(bms_admin_url('export.php?continue=auto') . '#export-progress');
        }
        bms_flash('Building the export: ' . bms_export_job_progress_text($job) . ' Select Continue Export to go on.', 'info');
        bms_redirect(bms_admin_url('export.php') . '#export-progress');
    }
    if ($json) {
        fclose($download);
        bms_admin_step_json('ready', ['progress' => 'The export is ready. The download starts now.' . bms_export_left_out_text($job)]);
    }
    if (!empty($job['left_out']) && !$wasDone) {
        // Export names the files that are not in it first; the owner
        // downloads it from there.
        fclose($download);
        bms_redirect(bms_admin_url('export.php') . '#export-progress');
    }
    unset($_SESSION[bms_export_job_session_key()]);
    // The session is written now, so a long download keeps no lock on it.
    session_write_close();
    // The ZIP goes out from the open file, whose name is gone before the
    // first byte is sent. So a download that breaks off, which ends this
    // request where it is, leaves nothing on the server.
    bms_export_job_delete($job);
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^A-Za-z0-9._-]/', '', (string)$job['filename']) . '"');
    header('Content-Length: ' . $stat['size']);
    fpassthru($download);
    fclose($download);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    bms_db_wait_for_long_work();
    $action = (string)($_POST['export_action'] ?? 'start');
    if (!class_exists('ZipArchive')) {
        if (bms_admin_step_wants_json()) {
            bms_admin_step_json('stopped', ['message' => 'Export requires PHP ZipArchive. Ask the host to enable it.', 'can_continue' => false]);
        }
        bms_flash('Export requires PHP ZipArchive. Ask the host to enable it.', 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    if ($action === 'cancel') {
        bms_export_job_clear();
        bms_flash('Export canceled. Its temporary files were removed.', 'success');
        bms_redirect(bms_admin_url('export.php'));
    }
    if ($action === 'continue') {
        $job = bms_export_job_current();
        if ($job === null || !hash_equals((string)$job['token'], (string)($_POST['export_token'] ?? ''))) {
            if (bms_admin_step_wants_json()) {
                bms_admin_step_json('stopped', ['message' => 'This export is no longer available. Start the export again.', 'can_continue' => false]);
            }
            bms_flash('This export is no longer available. Start the export again.', 'error');
            bms_redirect(bms_admin_url('export.php'));
        }
        bms_export_run_and_respond($job);
    }
    $kind = (string)($_POST['export_kind'] ?? '');
    if (!in_array($kind, bms_export_kinds(), true)) {
        bms_flash('Export failed. No download was created. Check available storage and the export renderer, then try again.', 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    if (($kind === 'static' || $kind === 'full') && !$staticRendererReady) {
        bms_flash('Export failed. No download was created. Check available storage and the export renderer, then try again.', 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    // One export at a time: an unfinished one is replaced.
    bms_export_job_clear();
    try {
        $job = bms_export_job_start($kind);
    } catch (Throwable $e) {
        bms_log_admin_exception('export', $e);
        $reason = bms_admin_exception_message($e, '');
        bms_flash('Export failed. No download was created. ' . ($reason !== '' ? $reason : 'Check available storage and the export renderer, then try again.'), 'error');
        bms_redirect(bms_admin_url('export.php'));
    }
    bms_export_run_and_respond($job);
}

$exportJob = bms_export_job_current();
bms_admin_header('Export');
$zipReady = class_exists('ZipArchive');
$staticReady = $staticRendererReady;
?>
<div class="system-workspace">
<p class="system-intro">Import restores content only, so an export is not a backup: it brings an export's posts, Pages, revisions, and media into another Bonumark Stream site. The Database and Full exports hold a copy of the whole database, accounts and their password hashes included, so keep them private.</p>
<?php if (!$zipReady): ?>
<div class="system-warning"><h2>Exports unavailable</h2><p>PHP ZipArchive is unavailable. Your host must enable the Zip extension before any export can be created.</p></div>
<?php endif; ?>
<?php if (!$staticReady): ?>
<div class="system-warning"><h2>Static output unavailable</h2><p>The static renderer is unavailable in this request. Static Site and Full package downloads are disabled here because they cannot include the expected HTML output. Markdown, Media and Database remain available when ZipArchive is enabled.</p></div>
<?php endif; ?>
<?php if ($exportJob !== null): ?>
<?php $exportReady = !empty($exportJob['done']); ?>
<section class="system-section export-progress" id="export-progress" data-step-run="export">
  <div class="operations-panel-heading"><div><h2><?= htmlspecialchars($exportKindLabels[(string)$exportJob['kind']] ?? 'Export', ENT_QUOTES, 'UTF-8') ?> export <?= $exportReady ? 'ready' : 'in progress' ?></h2><p class="meta"><?= $exportReady ? 'The export is built. Download it, or cancel it to remove its temporary files.' : 'A large export is built about ten seconds at a time, so each request stays within the server\'s time limits. Continue until the download starts. Edits made while it runs may not be in the export.' ?></p></div><span class="operation-risk-label is-sensitive"><?= $exportReady ? 'Ready' : 'In progress' ?></span></div>
  <p class="meta" role="status" data-step-status><?= htmlspecialchars(bms_export_job_progress_text($exportJob), ENT_QUOTES, 'UTF-8') ?></p>
  <?php if (!empty($exportJob['left_out'])): ?><p class="meta"><?= htmlspecialchars(trim(bms_export_left_out_text($exportJob)), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
  <?= bms_admin_step_error_notice() ?>
  <div class="export-progress-actions">
    <form method="post" data-step-form>
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="export_action" value="continue">
      <input type="hidden" name="export_token" value="<?= htmlspecialchars((string)$exportJob['token'], ENT_QUOTES, 'UTF-8') ?>">
      <button type="submit" data-step-continue<?= $zipReady ? '' : ' disabled' ?>><?= $exportReady ? 'Download Export' : 'Continue Export' ?></button>
      <button type="button" class="secondary-button" data-step-pause hidden>Pause</button>
    </form>
    <form method="post" data-step-cancel>
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="export_action" value="cancel">
      <button type="submit" class="secondary-button">Cancel Export</button>
    </form>
  </div>
</section>
<?php endif; ?>
<section class="system-section export-scope"><h2>What Import can restore</h2>
<dl class="system-facts">
  <div><dt>Included</dt><dd>Stream Posts and Pages, including drafts and scheduled posts, with their dates and publication times, tags, SEO title and robots setting, link previews, locations, photo galleries, and pin state. Media library details: original file names, descriptions, and captions, including media no post uses. Full exports also carry the media files and the revisions of Stream Posts and Pages.</dd></div>
  <div><dt>Not included</dt><dd>Comments, commenter accounts, settings, and analytics. Profiles, the Local Places directory, and ActivityPub state are not included either. The SQL file in Database and Full exports is a private copy of the whole database; Import never runs it.</dd></div>
  <div><dt>Full recovery</dt><dd>Keep server backups of the database and the site files, including <code>_bonumark_stream/config.php</code> and <code>media/</code>. Restoring those backups is the only way to recover everything.</dd></div>
</dl>
</section>
<section class="system-section"><h2>Portable content and public-facing outputs</h2><p class="meta">Review the contents before sharing. Markdown includes draft and scheduled content, stored content versions, and media library details such as original file names; public media can include files used by unpublished content. Markdown and Full exports also hold the real name of a place whose post shows only its city or area.</p>
<div class="system-export-list">
<?php foreach ([
  'markdown' => ['Markdown', 'Stream Posts and Pages from database records, including drafts and scheduled posts, with front matter, publication times, pin state, media library details, and stored content versions. Media files are not included; use Full to move media too.'],
  'static' => ['Static Site', 'A portable HTML copy with feeds, assets and media, using the existing public renderer. The live site continues to render dynamically.'],
  'media' => ['Media', 'Files from the public media directory. Use to move or keep a copy of uploaded media. Import restores media from a Full export, not from this file alone.'],
] as $key => $copy): ?>
<form method="post" class="system-export-row" data-export-start>
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="export_kind" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
  <div><h3><?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?></h3><p><?= htmlspecialchars($copy[1], ENT_QUOTES, 'UTF-8') ?></p></div>
  <button type="submit" class="secondary-button" <?= $zipReady && ($key !== 'static' || $staticReady) ? '' : 'disabled' ?>>Export <?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?></button>
</form>
<?php endforeach; ?>
</div></section>
<section class="system-section"><h2>Private database packages</h2>
<div class="system-warning"><strong>Sensitive account and security data</strong><p>Database and Full exports hold a copy of the whole database: every account with its email address and password hash, comments, settings, analytics, API token hashes, invites, password reset records, and security logs. Only the SMTP password is left out. Keep them private: store them securely and never share them.</p></div>
<div class="system-export-list">
<?php foreach ([
  'database' => ['Database', 'Database table contents as SQL INSERT records, for reference. This export does not include CREATE TABLE schema and is not a backup.'],
  'full' => ['Full package', 'Markdown, content versions, revisions, static output, media and the private database export in one ZIP. Media files are included once, in media/. Import restores its posts, Pages, revisions, and media. This is not a server snapshot or a backup of configuration.'],
] as $key => $copy): ?>
<form method="post" class="system-export-row" data-export-start>
  <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
  <input type="hidden" name="export_kind" value="<?= htmlspecialchars($key, ENT_QUOTES, 'UTF-8') ?>">
  <div><h3><?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?> <span class="operation-risk-label is-sensitive">Private</span></h3><p><?= htmlspecialchars($copy[1], ENT_QUOTES, 'UTF-8') ?></p></div>
  <button type="submit" class="secondary-button" <?= $zipReady && ($key !== 'full' || $staticReady) ? '' : 'disabled' ?>>Export <?= htmlspecialchars($copy[0], ENT_QUOTES, 'UTF-8') ?></button>
</form>
<?php endforeach; ?>
</div></section>
<p class="system-note">Each export downloads as a ZIP. A large site's export is built in steps of about ten seconds until the download starts. Bonumark removes its temporary export files after streaming the download, when you cancel, and when an export fails. Import restores Stream Posts, Pages, and media from a Markdown or Full export, and revisions from a Full export; it does not execute the database SQL.</p>
</div>
<script src="<?= htmlspecialchars(bms_admin_asset_url('assets/admin-steps.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php bms_admin_footer(); ?>
