<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');

/** The newest publication event ActivityPub has recorded, or 0. */
function bms_import_markdown_newest_event(): int
{
    return (int)bms_db()->query('SELECT MAX(id) FROM ' . bms_table('activitypub_publication_events'))->fetchColumn();
}

/** How many Stream Posts have a delivery to a follower from the events after $after. */
function bms_import_markdown_queued_posts(int $after): int
{
    $statement = bms_db()->prepare('SELECT COUNT(DISTINCT e.post_id) FROM ' . bms_table('activitypub_publication_events') . ' AS e INNER JOIN ' . bms_table('activitypub_deliveries') . ' AS d ON d.event_id = e.id WHERE e.id > ?');
    $statement->execute([$after]);
    return (int)$statement->fetchColumn();
}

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
        $newestEvent = $federate ? bms_import_markdown_newest_event() : 0;
        $imported = bms_import_markdown_content_to_database($force, $federate, $report);
        $message = 'Markdown import complete. Imported or refreshed ' . (int)$imported . ' content record(s).';
        if ($federate) {
            // A post followers have as it is, one that stays on this site, and
            // a draft are not sent.
            $queued = bms_import_markdown_queued_posts($newestEvent);
            $message .= $queued > 0
                ? ' ' . $queued . ' Stream Post(s) were queued for your fediverse followers.'
                : ' No Stream Post was queued for your fediverse followers.';
        } elseif ($federationLive) {
            $message .= ' Nothing was sent to your fediverse followers.';
        }
        if ($report['same'] > 0) {
            $message .= ' ' . $report['same'] . ' file(s) were passed over, because their posts hold the same.';
        }
        bms_flash($message, 'success');
        // The posts files replaced, the files left out, with the reason, those
        // given another address, and those converted to UTF-8. A long list
        // names the first ten.
        $more = static fn(array $names): string => count($names) > 10 ? ' And ' . (count($names) - 10) . ' more.' : '';
        $posts = static fn(array $files, string $between): string => implode(', ', array_map(static fn(string $name, string $post): string => $name . $between . $post, array_keys(array_slice($files, 0, 10, true)), array_slice($files, 0, 10)));
        if (!empty($report['replaced'])) {
            bms_flash(count($report['replaced']) . ' post(s) held something else than their files, and hold what the files hold now: ' . $posts($report['replaced'], ' replaced ') . '.' . $more($report['replaced']) . ' What each held before is kept: choose Revisions beside it in its list to compare it or put it back.', 'warning');
        }
        if (!empty($report['held'])) {
            bms_flash(count($report['held']) . ' file(s) were left out, because a post has their address and holds something else: ' . $posts($report['held'], ' and ') . '.' . $more($report['held']) . ' To replace what those posts hold with their files, select Force re-import.', 'warning');
        }
        if (!empty($report['gone'])) {
            bms_flash(count($report['gone']) . ' file(s) were left out, because they were in the folder before and no post has their addresses any more, as when you deleted one: ' . implode(', ', array_slice($report['gone'], 0, 10)) . '.' . $more($report['gone']) . ' To import one again, change its file, or select Force re-import.', 'info');
        }
        if (!empty($report['refused'])) {
            $refused = [];
            foreach (array_slice($report['refused'], 0, 10, true) as $name => $reason) {
                $refused[] = $name . ': ' . $reason;
            }
            bms_flash(count($report['refused']) . ' file(s) were not imported. ' . implode(' ', $refused) . $more($report['refused']) . ' Once that is changed, import again.', 'warning');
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
        if (!empty($report['addressed'])) {
            bms_flash(count($report['addressed']) . ' file(s) have the address of another file, so their posts got others: ' . $posts($report['addressed'], ' the slug ') . '.' . $more($report['addressed']), 'info');
        }
        if (!empty($report['drafted'])) {
            bms_flash(count($report['drafted']) . ' file(s) in a published/ folder came in as drafts: ' . $posts($report['drafted'], ' ') . '.' . $more($report['drafted']), 'info');
        }
        if (!empty($report['undated'])) {
            bms_flash(count($report['undated']) . ' file(s) name a date that can\'t be read, and were dated today: ' . implode(', ', array_slice($report['undated'], 0, 10)) . '.' . $more($report['undated']), 'warning');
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
  <dl class="system-facts"><div><dt>Source</dt><dd>Trusted <code>.md</code> files placed with FTP or SFTP in <code>_bonumark_stream/content/</code>: <?= $markdownFolders['drafts'] ?> and <?= $markdownFolders['published'] ?> for Stream Posts, <?= $markdownFolders['pages/drafts'] ?> and <?= $markdownFolders['pages/published'] ?> for Pages. A file in <code>drafts/</code> imports as a draft; one in <code>published/</code> is published, unless it says that it isn’t public, such as <code>draft: true</code>, or has a date still to come.</dd></div><div><dt>Destination</dt><dd>Database content records. The database remains the runtime source of truth.</dd></div><div><dt>Normal import</dt><dd>Imports the files that are new. A file whose post holds the same is passed over, and one whose address a post has with something else is left out and named.</dd></div></dl>
  <section class="system-section"><h2>Import private folders</h2>
    <form method="post" class="system-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
      <label class="system-checkbox"><input type="checkbox" name="force_import" value="1" aria-describedby="force-import-help"><span>Force re-import</span></label>
      <p class="field-help" id="force-import-help">The files win: each replaces what the post at its address holds now, your later edits included. What a post held is kept in Revisions, and the result names every post that was replaced.</p>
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
