<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');

$imported = null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    try {
        $force = !empty($_POST['force_import']);
        // Imported posts reach followers only when the owner asks, and only
        // while ActivityPub is recording publications.
        $federationLive = bms_activitypub_records_publications();
        $federate = $federationLive && !empty($_POST['federate']);
        $report = [];
        $imported = bms_import_markdown_content_to_database($force, $federate, $report);
        $message = 'Markdown import complete. Imported or refreshed ' . (int)$imported . ' content record(s).';
        if ($federationLive) {
            $message .= $federate
                ? ' Published Stream Posts were queued for your fediverse followers.'
                : ' Nothing was sent to your fediverse followers.';
        }
        bms_flash($message, 'success');
        // The files left out, with the reason, those given another address,
        // and those converted to UTF-8. A long list names the first ten.
        $more = static fn(array $names): string => count($names) > 10 ? ' And ' . (count($names) - 10) . ' more.' : '';
        if (!empty($report['refused'])) {
            $refused = [];
            foreach (array_slice($report['refused'], 0, 10, true) as $name => $reason) {
                $refused[] = $name . ': ' . $reason;
            }
            bms_flash(count($report['refused']) . ' file(s) were not imported. ' . implode(' ', $refused) . $more($report['refused']) . ' To import them once they are fixed, select Force re-import.', 'warning');
        }
        if (!empty($report['renamed'])) {
            $given = [];
            foreach (array_slice($report['renamed'], 0, 10, true) as $name => $renamed) {
                $given[] = $name . ' was imported with the slug ' . $renamed['slug'] . '.' . ($renamed['file'] !== ''
                    ? ' The file is now ' . $renamed['file'] . ', where Markdown Folders does not import it. To refresh that post from it, give it the slug ' . $renamed['slug'] . ', move it back and select Force re-import.'
                    : ' The file could not be set aside: give it the slug ' . $renamed['slug'] . ' before a Force re-import.');
            }
            bms_flash(implode(' ', $given) . $more($report['renamed']), 'info');
        }
        if (!empty($report['converted'])) {
            bms_flash(count($report['converted']) . ' file(s) were not UTF-8. They were read as Windows-1252 (Latin-1) and converted to UTF-8; check their accented letters and punctuation: ' . implode(', ', array_slice(array_keys($report['converted']), 0, 10)) . '.' . $more($report['converted']), 'warning');
        }
        if (!empty($report['times_approximate'])) {
            bms_flash('The publication time of ' . implode(', ', $report['times_approximate']) . ' could not be stored exactly on this site because of its pre-0.5.23 timestamp history.', 'warning');
        }
        bms_redirect(bms_admin_url('import-markdown.php'));
    } catch (Throwable $e) {
        bms_log_admin_exception('import-markdown', $e);
        $error = bms_admin_exception_message($e, 'Markdown import could not be completed. Please try again.');
        bms_flash($error, 'error');
    }
}

bms_admin_header('Import Markdown', [
    ['label' => 'Upload Import', 'href' => bms_admin_url('import.php'), 'style' => 'secondary'],
]);
?>
<div class="system-workspace">
  <p class="system-intro">Advanced migration from private Markdown folders directly into database records.</p>
  <div class="system-warning"><strong>This operation writes immediately.</strong><p>There is no preview or dry run here. For an ordinary uploaded file, use <a href="<?= htmlspecialchars(bms_admin_url('import.php'), ENT_QUOTES, 'UTF-8') ?>">Import</a> to stage and review content first.</p></div>
  <?php $markdownFolders = []; foreach (array_keys(bms_markdown_folder_sections()) as $section) { $markdownFolders[$section] = '<code>' . htmlspecialchars($section . '/', ENT_QUOTES, 'UTF-8') . '</code>'; } ?>
  <dl class="system-facts"><div><dt>Source</dt><dd>Trusted <code>.md</code> files placed with FTP or SFTP in <code>_bonumark_stream/content/</code>: <?= $markdownFolders['drafts'] ?> and <?= $markdownFolders['published'] ?> for Stream Posts, <?= $markdownFolders['pages/drafts'] ?> and <?= $markdownFolders['pages/published'] ?> for Pages. A file in <code>drafts/</code> imports as a draft; one in <code>published/</code> is published.</dd></div><div><dt>Destination</dt><dd>Database content records. The database remains the runtime source of truth.</dd></div><div><dt>Normal import</dt><dd>Skips the folder import after an earlier import was marked complete.</dd></div></dl>
  <section class="system-section"><h2>Import private folders</h2>
    <form method="post" class="system-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <label class="system-checkbox"><input type="checkbox" name="force_import" value="1" aria-describedby="force-import-help"><span>Force re-import</span></label>
      <p class="field-help" id="force-import-help">Re-read previously imported files. This may refresh existing database records from private files. Keep a backup before forcing a refresh.</p>
      <?php if (bms_activitypub_records_publications()): ?>
        <label class="system-checkbox"><input type="checkbox" name="federate" value="1" aria-describedby="import-federate-help"><span>Send imported posts to your fediverse followers</span></label>
        <p class="field-help" id="import-federate-help">Off: nothing is sent to your followers now, and the Stream Posts this import publishes stay on this site, even when you later edit, unpublish, or delete them. On: each Stream Post this import publishes reaches your followers as a new post dated today and can appear in their home timelines, and followers who already have a refreshed post receive the update. Either way, imported drafts are sent when they are published, like your other posts. Pages are never sent.</p>
      <?php endif; ?>
      <div class="operations-form-actions"><button type="submit">Import Markdown Folders</button><a class="button-link secondary" href="<?= htmlspecialchars(bms_admin_url('tools.php'), ENT_QUOTES, 'UTF-8') ?>">Cancel</a></div>
    </form>
  </section>
  <p class="system-note">After import, edit and publish through Bonumark Stream. Markdown remains a portability and migration format. <a href="<?= htmlspecialchars(bms_admin_url('export.php'), ENT_QUOTES, 'UTF-8') ?>">Review export options</a>.</p>
</div>
<?php bms_admin_footer(); ?>
