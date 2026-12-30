<?php
require_once __DIR__ . '/../_bonumark_stream/app/upgrade-under-way.php';
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/upgrader.php';
require_once __DIR__ . '/../_bonumark_stream/app/mail.php';
require_once __DIR__ . '/../_bonumark_stream/app/temporary-files.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_sweep_stale_temporary_files();

$precheck = null;
$upgradeRecovery = bms_upgrade_recovery_state_current();

/** The result of a complete upgrade whose last step is still to run, from this browser or another, or []. */
function bms_upgrade_page_completed(): array
{
    if (!bms_upgrade_finish_is_waiting()) {
        return [];
    }
    $completed = $_SESSION['completed_upgrade'] ?? null;
    return is_array($completed) && $completed !== [] ? $completed : bms_upgrade_waiting_finish();
}

/** Say that the ZIP is too large for this server, or that PHP takes no uploads here, and how to upgrade with it. */
function bms_upgrade_page_too_large(): never
{
    $limit = bms_release_upload_limit();
    bms_flash('The ZIP was not uploaded. '
        . ($limit > 0
            ? 'It is larger than this server takes: ' . bms_format_bytes($limit) . '. Ask your host to raise upload_max_filesize and post_max_size in PHP\'s settings,'
            : 'PHP takes no uploads on this server, because its setting file_uploads is off. Ask your host to turn file_uploads on,')
        . ' or put the ZIP on the server and run php scripts/deploy-update.php /path/to/release.zip as the account that owns the site\'s files.', 'error');
    bms_redirect(bms_admin_url('upgrade.php'));
}

$completedUpgrade = bms_upgrade_page_completed();
if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !empty($_GET['post_upgrade']) && $completedUpgrade !== []) {
    unset($_SESSION['completed_upgrade']);
    // The upgraders up to v0.8.11 leave no record of the step.
    if (bms_upgrade_waiting_finish() === []) {
        bms_upgrade_write_waiting_finish($completedUpgrade);
    }
    // Where its tries can't be counted, this browser runs the step once.
    $counted = bms_upgrade_try_waiting_finish();
    $record = (string)@md5_file(bms_upgrade_waiting_finish_path());
    if (!$counted) {
        $_SESSION['finished_upgrade'] = $record;
    }
    // Kept now, so that a step the server ends each time stops being tried.
    session_write_close();
    bms_start_secure_session();

    // The upgrader ran the SQL migrations. This request runs the upgraded
    // code, and bms_require_login() has finished the PHP steps the upgrader
    // left; a failure is already reported.
    $migrationCount = count($completedUpgrade['migrations'] ?? []) + count(bms_finish_migration_steps()['ran']);
    bms_flash('Upgrade complete. Bonumark Stream moved from v' . (string)($completedUpgrade['from'] ?? 'unknown') . ' to v' . (string)($completedUpgrade['to'] ?? bms_version()) . '. Software backup created and ' . $migrationCount . ' migration(s) ran. The upgrader does not back up the database.' . (empty($completedUpgrade['keeps_old_code'])
        ? ' Dynamic public routes now use the upgraded code.'
        : ' PHP on this server still runs the code from before, because it keeps it in memory and lets no site tell it to read the files again. Restart PHP now, in your hosting control panel or by asking your host. Until then, the site runs old code on the new version\'s files.'), empty($completedUpgrade['keeps_old_code']) ? 'success' : 'warning');

    // An SMTP password saved by an earlier version without encryption is
    // encrypted now, by the upgraded code.
    bms_mail_protect_stored_smtp_password();

    $runtimeDirectories = bms_ensure_runtime_directories();
    $runtimeFailures = array_values(array_filter(
        $runtimeDirectories,
        static fn(array $directory): bool => empty($directory['writable'])
    ));
    if ($runtimeFailures !== []) {
        $failedPaths = array_map(
            static fn(array $directory): string => (string)($directory['relative_path'] ?? 'runtime storage'),
            $runtimeFailures
        );
        bms_flash('Upgrade completed, but some runtime storage still needs hosting attention: ' . implode(', ', $failedPaths) . '. Run System Check for details.', 'warning');
    }

    // No upgrader writes inside media/ while it copies package files, so the
    // upgraded code installs media/.htaccess here, or reports a media folder
    // it cannot write, and removes repository files that release packages no
    // longer include.
    foreach (bms_upgrade_finish_site_files_notices(bms_upgrade_finish_site_files((string)($completedUpgrade['backup'] ?? ''))) as $notice) {
        bms_flash($notice['message'], $notice['type']);
    }
    $_SESSION['finished_upgrade'] = $record;
    bms_upgrade_clear_waiting_finish();

    bms_redirect(bms_admin_url());
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A request larger than PHP's post_max_size arrives with no fields at
    // all, its request token included.
    $postLimit = bms_php_ini_bytes(trim((string)ini_get('post_max_size')));
    if ($_POST === [] && $_FILES === [] && $postLimit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $postLimit) {
        bms_upgrade_page_too_large();
    }
    bms_verify_csrf();

    if (!empty($_POST['cancel_upgrade'])) {
        bms_upgrade_clear_pending();
        bms_flash('Pending upgrade canceled. No software files were changed.', 'info');
        bms_redirect(bms_admin_url('upgrade.php'));
    }

    if (!empty($_POST['confirm_upgrade'])) {
        $pending = $_SESSION['pending_upgrade'] ?? null;
        if (!is_array($pending) || empty($pending['zip_path']) || !is_file((string)$pending['zip_path'])) {
            // Run Upgrade was pressed twice: the first press ran it.
            if ($completedUpgrade !== []) {
                bms_redirect(bms_admin_url('upgrade.php?post_upgrade=1'));
            }
            if (!$upgradeRecovery && bms_request_text($_POST, 'package_version') === bms_version()) {
                bms_flash('Bonumark Stream v' . bms_version() . ' is installed already. Nothing was changed.', 'info');
                bms_redirect(bms_admin_url('upgrade.php'));
            }
            bms_flash('Upgrade confirmation expired. Upload the Bonumark Stream release ZIP again.', 'warning');
            bms_redirect(bms_admin_url('upgrade.php'));
        }

        // The upgrade goes on when the browser closes the connection, and has
        // the time Admin gives a bulk action.
        ignore_user_abort(true);
        if (function_exists('set_time_limit')) {
            @set_time_limit(240);
        }
        bms_db_wait_for_long_work();
        try {
            $result = bms_upgrade_install((string)$pending['zip_path'], [
                'acknowledge_different_recovery_package' => !empty($_POST['acknowledge_different_package']),
            ]);
            $_SESSION['completed_upgrade'] = $result;
            bms_upgrade_clear_pending();
            bms_redirect(bms_admin_url('upgrade.php?post_upgrade=1'));
        } catch (BmsUpgradeRecoveryPackageException $e) {
            // Nothing was changed. The package stays staged so the owner can
            // acknowledge it or upload the original package instead.
            bms_flash(bms_upgrade_recovery_different_package_message(), 'error');
            bms_redirect(bms_admin_url('upgrade.php'));
        } catch (Throwable $e) {
            bms_log_admin_exception('upgrade', $e);

            $recovery = bms_upgrade_recovery_state_current();
            $fallback = 'Upgrade failed before database migration began. Review System Check and the server error log before trying again.';
            bms_flash($recovery && !bms_upgrade_recovery_is_among_files($recovery) && !bms_upgrade_another_is_running() ? bms_upgrade_recovery_message($recovery) : bms_admin_exception_message($e, $fallback), 'error');
            bms_redirect(bms_admin_url('upgrade.php'));
        }
    }

    if (in_array($_FILES['upgrade_zip']['error'] ?? null, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true) || bms_release_upload_limit() <= 0) {
        bms_upgrade_page_too_large();
    }
    if (empty($_FILES['upgrade_zip']) || $_FILES['upgrade_zip']['error'] !== UPLOAD_ERR_OK) {
        bms_flash('Upload failed. Choose a Bonumark Stream release ZIP and try again.', 'error');
        bms_redirect(bms_admin_url('upgrade.php'));
    }

    $file = $_FILES['upgrade_zip'];
    $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if ($extension !== 'zip') {
        bms_flash('Only Bonumark Stream .zip release packages are allowed.', 'error');
        bms_redirect(bms_admin_url('upgrade.php'));
    }

    if (($file['size'] ?? 0) > 1024 * 1024 * 20) {
        bms_upgrade_page_too_large();
    }

    try {
        bms_upgrade_clear_pending();
        $precheck = bms_upgrade_precheck_package((string)$file['tmp_name'], (string)$file['name']);
        bms_flash('Upgrade package checked. Review the status below before running the upgrade.', 'info');
    } catch (Throwable $e) {
        bms_upgrade_clear_pending();
        bms_log_admin_exception('upgrade', $e);

        bms_admin_flash_exception($e, 'Upgrade check failed. Please try again.');
        bms_redirect(bms_admin_url('upgrade.php'));
    }
} elseif (!empty($_SESSION['pending_upgrade']) && is_array($_SESSION['pending_upgrade'])) {
    $pending = $_SESSION['pending_upgrade'];
    if (!empty($pending['zip_path']) && is_file((string)$pending['zip_path'])) {
        $precheck = $pending;
    } else {
        unset($_SESSION['pending_upgrade']);
    }
}

// An upgrade another browser or the owner-run script is running now.
$upgradeRunning = $upgradeRecovery && $upgradeRecovery['status'] !== 'recovery_required' && bms_upgrade_another_is_running();
$uploadLimit = bms_release_upload_limit();
$uploadLimitText = $uploadLimit <= 0
    ? 'PHP takes no uploads on this server, because its setting file_uploads is off. Ask your host to turn it on, or put the ZIP on the server and run php scripts/deploy-update.php /path/to/release.zip.'
    : 'Maximum ' . bms_format_bytes($uploadLimit) . ($uploadLimit < 20 * 1024 * 1024 ? ', this server\'s limit for uploads. A larger ZIP is installed with php scripts/deploy-update.php /path/to/release.zip.' : '.');
$installedUpgradeCapability = bms_automatic_upgrade_capability();

$upgradeHistory = [];
try {
    $upgradeHistory = bms_db()->query('SELECT * FROM ' . bms_table('upgrade_history') . ' ORDER BY ran_at DESC LIMIT 8')->fetchAll() ?: [];
} catch (Throwable $e) {
    $upgradeHistory = [];
}

bms_admin_header('Upgrade', [
    ['label' => 'System Check', 'href' => bms_admin_url('system-check.php'), 'style' => 'secondary'],
]);
?>
<div class="system-workspace">
<p class="system-intro">Inspect a trusted release package before authorizing software replacement.</p>
<dl class="system-summary"><div><dt>Installed version</dt><dd>v<?= htmlspecialchars(bms_version(), ENT_QUOTES, 'UTF-8') ?></dd></div><div><dt>Package</dt><dd><?= $precheck ? 'Precheck available' : 'Not uploaded' ?></dd></div><div><dt>Web upgrade</dt><dd><?= !empty($installedUpgradeCapability['available']) ? 'Write access available' : 'Unavailable' ?></dd></div></dl>
<?php if ($upgradeRecovery): ?>
<section class="system-warning system-recovery upgrade-recovery-panel" role="alert"><div class="operations-panel-heading"><div><h2><?= $upgradeRunning ? 'An upgrade is running now.' : (bms_upgrade_recovery_is_among_files($upgradeRecovery) ? 'An upgrade was stopped and must be run again.' : 'Database migration recovery must be resumed.') ?></h2><p><?= htmlspecialchars($upgradeRunning ? 'Wait until it has finished, then open this page again.' : bms_upgrade_recovery_message($upgradeRecovery), ENT_QUOTES, 'UTF-8') ?></p><?php if (!$upgradeRunning && $precheck && hash_equals(bms_upgrade_recovery_recorded_sha256($upgradeRecovery), (string)($precheck['zip_sha256'] ?? ''))): ?><p>That package is still here: press Run Upgrade below.</p><?php endif; ?><p class="meta">Recorded target: <strong>v<?= htmlspecialchars((string)($upgradeRecovery['to_version'] ?? 'unknown'), ENT_QUOTES, 'UTF-8') ?></strong>. Backup: <code class="operations-technical-value"><?= htmlspecialchars(basename((string)($upgradeRecovery['backup_path'] ?? '')), ENT_QUOTES, 'UTF-8') ?></code></p><?php $recordedPackage = bms_upgrade_recovery_recorded_sha256($upgradeRecovery); ?><p class="meta"><?php if ($recordedPackage !== ''): ?>Recorded package SHA-256: <code class="operations-technical-value"><?= htmlspecialchars($recordedPackage, ENT_QUOTES, 'UTF-8') ?></code>. Only that exact ZIP resumes recovery without an extra confirmation.<?php else: ?>This recovery record does not identify the package, so resuming needs an extra confirmation.<?php endif; ?></p></div><span class="operation-risk-label is-destructive">Do not use another package</span></div></section>
<?php endif; ?>

<?php if (($installedUpgradeCapability['status'] ?? '') === 'unavailable'): $installedBlocked = $installedUpgradeCapability['blocked'] ?? []; ?>
<section class="system-section"><div class="operations-panel-heading"><div><h2>Web-based software upgrades are unavailable on this installation.</h2><p class="meta">Bonumark Stream can run normally with a locked-down application tree. The web/PHP process cannot safely replace package-managed software. Keep those permissions locked and run <code>php scripts/deploy-update.php /path/to/release.zip</code> as the application owner when shell access is available; otherwise use the documented hosting-layer/manual deployment workflow.</p><?php if ($installedBlocked): ?><p class="meta"><strong>First blocked path:</strong> <code><?= htmlspecialchars((string)($installedBlocked[0]['relative_path'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code><?php if (count($installedBlocked) > 1): ?> (+<?= count($installedBlocked) - 1 ?> more)<?php endif; ?></p><?php endif; ?></div><span class="operation-risk-label is-warning">Web upgrade unavailable</span></div></section>
<?php endif; ?>

<div class="system-upgrade-flow">
  <div class="operations-workflow-main">
    <section class="system-section upgrade-upload-panel">
      <div class="operations-panel-heading"><div><h2>1. Upload and check a trusted release ZIP</h2><p class="meta">The package is staged and validated before the Run Upgrade action is available.</p></div><span class="operation-risk-label is-safe">Precheck only</span></div>
      <form method="post" enctype="multipart/form-data" class="operations-workflow-main upgrade-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <label class="operations-upload-card" for="upgrade_zip"><strong>Bonumark Stream release ZIP</strong><input id="upgrade_zip" type="file" name="upgrade_zip" accept=".zip,application/zip" required><small class="meta"><?= htmlspecialchars($uploadLimitText, ENT_QUOTES, 'UTF-8') ?> Release ZIPs contain executable PHP; upload only a package you created or trust.</small></label>
        <div class="operations-form-actions"><button type="submit">Upload and Check Package</button></div>
      </form>
    </section>

    <?php if ($precheck): ?>
    <section class="system-section upgrade-check-panel">
      <div class="operations-panel-heading"><div><h2>2. Review and authorize the upgrade</h2><?php $precheckRecoveryPackage = (string)($precheck['recovery_package'] ?? (!empty($precheck['recovery_resume']) ? 'match' : '')); ?><p>Package v<?= htmlspecialchars((string)$precheck['package_version'], ENT_QUOTES, 'UTF-8') ?><?= $precheckRecoveryPackage === 'match' ? ' matches the recovery target.' : ($precheckRecoveryPackage === 'different' ? ' has the recovery target version.' : ' has passed validation.') ?></p><p class="meta"><?= $precheckRecoveryPackage === 'match' ? 'This package matches the recorded recovery target.' : ($precheckRecoveryPackage === 'different' ? 'It is not the package recorded when migrations started. Confirm below before resuming with it.' : 'The package passed validation. Review backup and migration state before running it.') ?></p><?php if (!empty($precheck['release_notes'])): ?><p class="meta"><strong>Release notes:</strong> <?= htmlspecialchars((string)$precheck['release_notes'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?></div><span class="operation-risk-label is-destructive">Final confirmation</span></div>
      <?php $precheckAutomatic = !empty($precheck['automatic_upgrade']['available']); $precheckBlocked = $precheck['automatic_upgrade']['blocked'] ?? []; ?>
      <div class="upgrade-status-grid"><div class="upgrade-status-card pass"><span>Current version</span><strong>v<?= htmlspecialchars((string)$precheck['current_version'], ENT_QUOTES, 'UTF-8') ?></strong></div><div class="upgrade-status-card pass"><span>Uploaded version</span><strong>v<?= htmlspecialchars((string)$precheck['package_version'], ENT_QUOTES, 'UTF-8') ?></strong></div><div class="upgrade-status-card <?= !empty($precheck['backup_ready']) ? 'pass' : 'fail' ?>"><span>Backup folder</span><strong><?= !empty($precheck['backup_ready']) ? 'Writable' : 'Not writable' ?></strong></div><div class="upgrade-status-card <?= $precheckAutomatic ? 'pass' : 'fail' ?>"><span>Software write access</span><strong><?= $precheckAutomatic ? 'Ready' : 'Manual required' ?></strong></div><div class="upgrade-status-card pass"><span>Migration status</span><strong><?= count($precheck['pending_migrations'] ?? []) ?> pending</strong></div><div class="upgrade-status-card pass"><span>Public output</span><strong><?= (int)($precheck['published_count'] ?? 0) ?> post(s)</strong></div></div>
      <p class="system-note">Backup folder writability does not verify an external database backup or recovery. Confirm your backup and recovery path before running the upgrade.</p>
      <details class="upgrade-details upgrade-precheck-details"><summary>Advanced package and migration details</summary><div><p><strong>Uploaded package:</strong> <?= htmlspecialchars((string)$precheck['uploaded_name'], ENT_QUOTES, 'UTF-8') ?></p><?php if (!$precheckAutomatic && $precheckBlocked): ?><p><strong>Automatic-upgrade blocker:</strong> <code><?= htmlspecialchars((string)($precheckBlocked[0]['relative_path'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code><?php if (count($precheckBlocked) > 1): ?> (+<?= count($precheckBlocked) - 1 ?> more)<?php endif; ?></p><?php endif; ?><?php if (!empty($precheck['pending_migrations'])): ?><div class="upgrade-migrations-list"><h3>Pending migrations</h3><ul><?php foreach ($precheck['pending_migrations'] as $migration): ?><li><code><?= htmlspecialchars((string)$migration, ENT_QUOTES, 'UTF-8') ?></code></li><?php endforeach; ?></ul></div><?php else: ?><p class="meta">No database migrations appear pending.</p><?php endif; ?><p>Running the upgrade creates a software backup, replaces package-managed software, removes obsolete package files, preserves config and runtime data, then runs migrations.</p></div></details>
      <p class="system-warning">Run Upgrade replaces package-managed software and may run database migrations. Cancel Package only discards this pending upload; it does not roll back an installed upgrade.</p>
      <?php if ($precheckRecoveryPackage === 'different'): $recordedPackage = (string)($precheck['recovery_package_sha256'] ?? ''); ?>
      <div class="system-warning system-recovery upgrade-different-package" role="alert">
        <strong>This is not the package that started the interrupted upgrade.</strong>
        <p>It has the recovery target version, but its SHA-256 differs from the package recorded when the database migrations started<?= $recordedPackage === '' ? ', or no package was recorded' : '' ?>. Resuming with different files can leave the software and the database out of step. Upload the original package if you still have it.</p>
        <dl class="system-facts"><div><dt>Recorded package</dt><dd><?php if ($recordedPackage !== ''): ?><code class="operations-technical-value"><?= htmlspecialchars($recordedPackage, ENT_QUOTES, 'UTF-8') ?></code><?php else: ?>Not recorded. An earlier version or the manual migration workflow wrote this recovery record.<?php endif; ?></dd></div><div><dt>This package</dt><dd><code class="operations-technical-value"><?= htmlspecialchars((string)($precheck['zip_sha256'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></dd></div></dl>
        <label class="settings-option-card"><input type="checkbox" name="acknowledge_different_package" value="1" form="upgrade-confirm-form"><span class="settings-option-copy"><strong>I understand this is a different package, and I want to resume recovery with it.</strong></span></label>
      </div>
      <?php endif; ?>
      <form method="post" id="upgrade-confirm-form" class="operations-form-actions upgrade-confirm-actions" data-submit-once><input type="hidden" name="package_version" value="<?= htmlspecialchars((string)$precheck['package_version'], ENT_QUOTES, 'UTF-8') ?>"><input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>"><button type="submit" name="confirm_upgrade" value="1" class="danger-button" <?= empty($precheck['backup_ready']) || !$precheckAutomatic ? 'disabled' : '' ?>>Run Upgrade</button><button type="submit" name="cancel_upgrade" value="1" class="secondary-button">Cancel Package</button></form>
      <?php $upgradeBlocked = empty($precheck['backup_ready']) || !$precheckAutomatic; ?>
      <p class="field-help <?= $upgradeBlocked ? 'warning-text' : '' ?>"><?= empty($precheck['backup_ready']) ? 'Upgrade is blocked until the backup folder is writable.' : (!$precheckAutomatic ? 'The package is valid, but web-based upgrade is unavailable because PHP cannot safely replace application software. Use the owner-run CLI upgrade as the application owner, or the documented manual/hosting-layer workflow when shell access is unavailable.' : 'A software backup will be created before software files are replaced. The upgrader does not back up the database.') ?></p>
    </section>
    <?php endif; ?>
  </div>
  <aside class="system-upgrade-reference">
    <section class="system-section"><div class="operations-panel-heading"><h2>What an upgrade protects</h2></div><dl class="operations-fact-list"><div><dt>Protected</dt><dd>Config, install lock, runtime data, uploads, media, custom themes, and the three newest upgrade backups. Older upgrade backups are removed when an upgrade completes.</dd></div><div><dt>Kept in .htaccess</dt><dd>Lines that you or your host added to the site's main <code>.htaccess</code>, above or below Bonumark Stream's rules. A line changed inside those rules is not put back, and you are told which.</dd></div><div><dt>Kept in its folders</dt><dd>Files of your own in <code>assets/</code>, <code>docs/</code>, <code>admin/</code>, <code>api/</code> and <code>scripts/</code>.</dd></div><div><dt>Replaced</dt><dd>Package-managed PHP, assets, docs, migrations, bundled themes, and version markers.</dd></div><div><dt>Before migrations</dt><dd>Software-copy failures restore the previous files. An upgrade that was stopped goes on when you run the same package again.</dd></div><div><dt>After migrations begin</dt><dd>The newer files remain. Follow the recorded recovery guidance and retry the same target release; do not switch to an older package.</dd></div></dl></section>
    <section class="system-warning"><div class="operations-panel-heading"><div><h2>Release ZIPs contain executable PHP.</h2><p class="meta">Manifest and path validation cannot make a malicious trusted-admin package safe.</p></div></div></section>
  </aside>
  <section class="system-section"><div class="operations-record-heading"><div><h2>Recent upgrade attempts</h2><p class="meta">Recorded software updates and outcomes.</p></div><span class="static-pill draft"><?= count($upgradeHistory) ?> RECORD<?= count($upgradeHistory) === 1 ? '' : 'S' ?></span></div><?php if (!$upgradeHistory): ?><div class="operations-empty-state"><h3>No upgrade history returned.</h3><p class="meta">Recorded attempts appear here when available. An empty list does not verify that no prior upgrade occurred.</p></div><?php else: ?><div class="operations-record-header operations-upgrade-record"><span>Version change</span><span>Status</span><span>Ran</span></div><div class="operations-record-list"><?php foreach ($upgradeHistory as $row): ?><article class="operations-record operations-upgrade-record"><div class="operations-record-cell is-version-change"><span class="operations-mobile-label">Version change</span><strong><span>v<?= htmlspecialchars((string)$row['from_version'], ENT_QUOTES, 'UTF-8') ?></span><span aria-hidden="true">→</span><span>v<?= htmlspecialchars((string)$row['to_version'], ENT_QUOTES, 'UTF-8') ?></span></strong></div><div class="operations-record-cell"><span class="operations-mobile-label">Status</span><span class="static-pill <?= in_array(strtolower((string)$row['status']), ['complete', 'completed'], true) ? 'generated' : 'warning' ?>"><?= htmlspecialchars(strtoupper((string)$row['status']), ENT_QUOTES, 'UTF-8') ?></span></div><div class="operations-record-cell"><span class="operations-mobile-label">Ran</span><?= htmlspecialchars(bms_format_stored_datetime((string)$row['ran_at']), ENT_QUOTES, 'UTF-8') ?></div></article><?php endforeach; ?></div><?php endif; ?></section>
</div>

</div>
<?php bms_admin_footer(); ?>
