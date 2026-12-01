<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/importers.php';
require_once __DIR__ . '/../_bonumark_stream/app/temporary-files.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');
bms_sweep_stale_temporary_files();

$previewResult = null;
$previewToken = '';

/** @param list<string> $details */
function bms_import_flash_detail_summary(array $details): string
{
    $filtered = [];
    foreach ($details as $detail) {
        $detail = trim((string)$detail);
        if ($detail !== '' && (str_contains($detail, 'Could not import media') || str_contains($detail, 'media'))) {
            $filtered[] = $detail;
        }
        if (count($filtered) >= 3) {
            break;
        }
    }
    if (!$filtered) {
        return 'No detailed media error was returned.';
    }
    return implode(' ', $filtered);
}

/** Flash text for the one-time media library restore of a Bonumark export. */
function bms_import_restore_flash_notes(array $restore): string
{
    $notes = '';
    $restored = (int)($restore['media_restored'] ?? 0) + (int)($restore['media_reused'] ?? 0);
    if ($restored > 0) {
        $notes .= ' Restored ' . $restored . ' media library file(s).';
    }
    $removed = count(is_array($restore['media_removed'] ?? null) ? $restore['media_removed'] : []);
    if ($removed > 0) {
        $notes .= ' Left out ' . $removed . ' media library file(s) and removed references to them, as chosen.';
    }
    $problems = (int)($restore['media_failed'] ?? 0) + (int)($restore['media_missing'] ?? 0);
    if ($problems > 0) {
        $warnings = array_slice(array_map('strval', is_array($restore['media_warnings'] ?? null) ? $restore['media_warnings'] : []), 0, 3);
        $notes .= ' ' . $problems . ' media file(s) could not be restored' . ($warnings ? ': ' . implode(' ', $warnings) : '.');
    }
    return $notes;
}

/** Flash text for items whose schedule or publication time changed on import. */
function bms_import_item_flash_notes(array $summary): string
{
    $notes = '';
    $drafted = array_map('strval', is_array($summary['scheduled_as_draft'] ?? null) ? $summary['scheduled_as_draft'] : []);
    if ($drafted !== []) {
        $shown = array_slice($drafted, 0, 5);
        $notes .= ' ' . count($drafted) . ' scheduled item(s) were imported as drafts because their scheduled time was missing or had already passed: ' . implode(', ', $shown) . (count($drafted) > count($shown) ? ', and others' : '') . '.';
    }
    $protected = array_map('strval', is_array($summary['protected_as_draft'] ?? null) ? $summary['protected_as_draft'] : []);
    if ($protected !== []) {
        $notes .= ' ' . count($protected) . ' password-protected item(s) were imported as drafts, because Bonumark Stream has no post passwords.';
    }
    $notPublic = array_map('strval', is_array($summary['not_public_as_draft'] ?? null) ? $summary['not_public_as_draft'] : []);
    if ($notPublic !== []) {
        $notes .= ' ' . count($notPublic) . ' item(s) that were not public in their source, such as private, draft, pending, or scheduled WordPress posts, were imported as drafts.';
    }
    if ((int)($summary['times_approximate'] ?? 0) > 0) {
        $notes .= ' ' . (int)$summary['times_approximate'] . ' publication time(s) could not be stored exactly because of this site\'s pre-0.5.23 timestamp history.';
    }
    return $notes;
}

/** The message for a browser upload PHP did not accept. */
function bms_import_upload_error_message(int $error): string
{
    $folder = 'put it in the import folder, ' . bms_import_folder_relative_path() . ', with FTP or SFTP, and choose it under From the import folder';
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        $limit = bms_import_browser_upload_limit()['bytes'];
        return 'The file is larger than this server accepts in a browser upload' . ($limit > 0 ? ' (' . bms_format_bytes_compact($limit) . ')' : '') . '. To import it, ' . $folder . '.';
    }
    if ($error === UPLOAD_ERR_PARTIAL) {
        return 'The upload did not finish. Try again, or ' . $folder . '.';
    }
    if ($error === UPLOAD_ERR_NO_FILE) {
        return 'Choose a Markdown, JSON, WordPress XML, Bonumark export ZIP, Twitter/X archive ZIP, or Bluesky archive file to import.';
    }
    return 'The server could not store the upload. Ask your host to check PHP\'s upload settings, or ' . $folder . '.';
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A request larger than PHP's post_max_size arrives with no fields at
    // all, not even the form token. Say why instead of refusing the token.
    if (bms_import_request_exceeded_post_limit()) {
        bms_flash(bms_import_upload_error_message(UPLOAD_ERR_INI_SIZE), 'error');
        bms_redirect(bms_admin_url('import.php'));
    }
    bms_verify_csrf();
    $action = (string)($_POST['import_action'] ?? '');

    if ($action === 'clear') {
        bms_import_clear_preview();
        bms_flash('Import preview cleared.', 'success');
        bms_redirect(bms_admin_url('import.php'));
    }

    if ($action === 'preview') {
        if ((string)($_POST['import_source'] ?? '') === 'folder') {
            $folderName = (string)($_POST['import_folder_file'] ?? '');
            $folderProblem = bms_import_folder_file_problem($folderName);
            if ($folderProblem !== '') {
                bms_flash($folderProblem, 'error');
                bms_redirect(bms_admin_url('import.php'));
            }
            $file = bms_import_folder_file($folderName);
        } else {
            $file = $_FILES['import_file'] ?? null;
            $uploadError = is_array($file) ? (int)($file['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
            if ($uploadError !== UPLOAD_ERR_OK) {
                bms_flash(bms_import_upload_error_message($uploadError), 'error');
                bms_redirect(bms_admin_url('import.php'));
            }
        }

        $importer = bms_import_detect_importer($file);
        if (!$importer) {
            bms_flash('Unsupported import file. Use .md, .markdown, .txt, .json, a WordPress .xml export, a Bonumark export .zip, a Twitter/X archive .zip, or a Bluesky archive file.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        // A Bonumark export is read one media file at a time, so it can be
        // any size. Other formats are read in one piece.
        if (!$importer instanceof BMS_BonumarkExportImporter && (int)($file['size'] ?? 0) > bms_import_max_upload_bytes()) {
            bms_flash('This file is larger than Import reads for its format (' . bms_format_bytes_compact(bms_import_max_upload_bytes()) . '). Split it into smaller files and import each one.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        $result = $importer->importPreview($file);
        // An export kept for its media restore is removed when no preview is stored.
        $discardKeptExport = static function () use ($result): void {
            $token = (string)($result->mediaLibrary['token'] ?? '');
            if (preg_match('/^[a-f0-9]{24}$/', $token) === 1) {
                bms_import_cleanup_staging_token($token);
            }
        };
        if ($result->errors) {
            $discardKeptExport();
            bms_import_clear_preview();
            bms_flash(implode(' ', $result->errors), 'error');
            bms_redirect(bms_admin_url('import.php'));
        }
        if (!$result->hasItems()) {
            $discardKeptExport();
            bms_import_clear_preview();
            bms_flash('The file was readable, but no importable stream posts were found.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        try {
            $previewToken = bms_import_store_preview($result, (string)($file['name'] ?? 'import'));
        } catch (Throwable $e) {
            $discardKeptExport();
            bms_import_clear_preview();
            bms_log_admin_exception('import', $e);

            bms_flash('Import preview could not be staged. Please try again.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }
        bms_flash('Import preview created. Review the sample before confirming the import.', 'success');
    }

    if ($action === 'import') {
        $preview = bms_import_get_preview();
        $token = (string)($_POST['preview_token'] ?? '');
        if (!$preview || !hash_equals((string)($preview['token'] ?? ''), $token)) {
            bms_flash('Import preview expired. Upload the file again and create a fresh preview.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        $items = $preview['items'] ?? [];
        if (!is_array($items) || !$items) {
            bms_flash('Import preview has no items to import.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        $targetStatus = (string)($_POST['target_status'] ?? 'draft');
        $preserveDates = !empty($_POST['preserve_dates']);
        // Imported posts reach followers only when the owner asks, and only
        // while ActivityPub is recording publications.
        $federationLive = bms_activitypub_records_publications();
        $federate = $federationLive && !empty($_POST['federate']);
        $duplicatePolicy = (string)($_POST['duplicate_policy'] ?? 'skip');
        $progress = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
        $isBlueskyImport = stripos((string)($preview['importer'] ?? ''), 'Bluesky') !== false;
        $defaultStart = max(1, (int)($progress['next_start'] ?? 1));
        $rangeStart = $isBlueskyImport ? 1 : max(1, (int)($_POST['range_start'] ?? $defaultStart));
        $batchSize = $isBlueskyImport ? 0 : max(0, (int)($_POST['batch_size'] ?? ($_POST['range_limit'] ?? 0)));
        $selectedItems = bms_import_select_items($items, $rangeStart, $batchSize);
        if (!$selectedItems) {
            bms_flash('The selected import batch has no items. Adjust the start item or batch size and try again.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        try {
            $mediaPolicy = $isBlueskyImport ? 'remote' : (string)($_POST['media_policy'] ?? 'remote');
            $mediaPolicy = in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote';
            // The media library and Local Places references are prepared before
            // the first batch and reused by later batches. A large media library
            // is restored over several requests, each stopping after about ten
            // seconds; the owner continues until it is done.
            $firstRestore = empty($preview['restore']['prepared']);
            if ($firstRestore) {
                $started = microtime(true);
                $mediaBefore = (int)($preview['restore']['media_next'] ?? 0);
                $restore = bms_import_prepare_restore($preview, $mediaPolicy, $started + bms_import_step_seconds());
                $preview['restore'] = $restore;
                $mediaWork = (int)($restore['media_next'] ?? 0) > $mediaBefore;
                if (empty($restore['prepared']) || ($mediaWork && microtime(true) - $started > bms_import_step_seconds() / 2)) {
                    // Keep the choices, so Continue Import uses them again.
                    bms_import_update_preview_progress($preview, [
                        'last_target_status' => $targetStatus,
                        'last_duplicate_policy' => $duplicatePolicy,
                        'last_media_policy' => (string)($restore['media_policy'] ?? $mediaPolicy),
                        'last_preserve_dates' => $preserveDates ? 1 : 0,
                        'last_federate' => $federate ? 1 : 0,
                        'last_batch_size' => $batchSize,
                    ]);
                    if (empty($restore['prepared'])) {
                        bms_flash('Restoring the media library: ' . (int)$restore['media_next'] . ' of ' . (int)$restore['media_total'] . ' file(s) done. Select Continue Import to restore the rest.', 'info');
                    } else {
                        bms_flash('Media library restore finished.' . bms_import_restore_flash_notes($restore) . ' Select Continue Import to import the posts.', 'success');
                    }
                    bms_redirect(bms_admin_url('import.php') . '#import-confirm');
                }
                bms_import_save_preview_payload($preview);
            } else {
                $restore = $preview['restore'];
            }
            $summary = bms_import_commit_items($selectedItems, $targetStatus, $preserveDates, $duplicatePolicy, $mediaPolicy, $restore, $federate);
            $restoreNotes = $firstRestore ? bms_import_restore_flash_notes($restore) : '';
            $itemNotes = bms_import_item_flash_notes($summary);
            if ($federationLive) {
                $itemNotes .= $federate
                    ? ' Published Stream Posts from this batch were queued for your fediverse followers.'
                    : ' Nothing from this batch was sent to your fediverse followers.';
            }
            $totalItems = count($items);
            $batchCount = count($selectedItems);
            $batchEnd = min($totalItems, $rangeStart + $batchCount - 1);
            $nextStart = $batchEnd + 1;
            $processedTotal = max((int)($progress['processed_total'] ?? 0), $batchEnd);
            $importedTotal = (int)($progress['imported_total'] ?? 0) + (int)$summary['imported'];
            $skippedTotal = (int)($progress['skipped_total'] ?? 0) + (int)$summary['skipped'];
            $message = 'Import batch complete. Processed item ' . $rangeStart . ' through ' . $batchEnd . ' of ' . $totalItems . '. Imported ' . $summary['imported'] . ' item(s).';
            if ($summary['skipped'] > 0) {
                $message .= ' Skipped ' . $summary['skipped'] . ' duplicate item(s).';
            }
            if (($summary['media_imported'] ?? 0) > 0) {
                $message .= ' Imported ' . $summary['media_imported'] . ' image file(s).';
            }
            if (($summary['media_removed'] ?? 0) > 0) {
                $message .= ' Removed ' . $summary['media_removed'] . ' image reference(s).';
            }
            if (($summary['media_failed'] ?? 0) > 0) {
                $message .= ' Could not import ' . $summary['media_failed'] . ' image file(s); details: ' . bms_import_flash_detail_summary($summary['details'] ?? []);
            }
            $message .= $restoreNotes . $itemNotes;

            if ($nextStart <= $totalItems) {
                bms_import_update_preview_progress($preview, [
                    'next_start' => $nextStart,
                    'processed_total' => $processedTotal,
                    'imported_total' => $importedTotal,
                    'skipped_total' => $skippedTotal,
                    'last_batch_size' => $batchSize,
                    'last_batch_end' => $batchEnd,
                    'last_target_status' => $targetStatus,
                    'last_duplicate_policy' => $duplicatePolicy,
                    'last_media_policy' => $mediaPolicy,
                    'last_preserve_dates' => $preserveDates ? 1 : 0,
                    'last_federate' => $federate ? 1 : 0,
                ]);
                $message .= ' Continue with item ' . $nextStart . ' when ready. Total imported so far: ' . $importedTotal . '.';
                bms_flash($message, 'success');
                bms_redirect(bms_admin_url('import.php'));
            }

            bms_import_clear_preview();
            $message = 'Import complete. Processed all ' . $totalItems . ' prepared item(s). Imported ' . $importedTotal . ' item(s).';
            if ($skippedTotal > 0) {
                $message .= ' Skipped ' . $skippedTotal . ' duplicate item(s).';
            }
            if (($summary['media_imported'] ?? 0) > 0) {
                $message .= ' Imported ' . $summary['media_imported'] . ' image file(s) in the final batch.';
            }
            if (($summary['media_failed'] ?? 0) > 0) {
                $message .= ' Some media could not be imported; details: ' . bms_import_flash_detail_summary($summary['details'] ?? []);
            }
            $message .= $restoreNotes . $itemNotes;
            bms_flash($message, 'success');
            $redirectStatus = $targetStatus === 'original' ? 'all' : ($targetStatus === 'published' ? 'published' : 'draft');
            bms_redirect(bms_admin_url('content.php' . ($redirectStatus === 'all' ? '' : '?status=' . $redirectStatus)));
        } catch (BMS_ImportSourceUnavailable $e) {
            bms_flash(bms_import_source_unavailable_message((int)$e->getCode()), 'error');
            bms_redirect(bms_admin_url('import.php'));
        } catch (Throwable $e) {
            bms_log_admin_exception('import', $e);

            bms_flash('Import failed. Please try again.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }
    }
}
$preview = bms_import_get_preview();
$formatLimitLabel = bms_format_bytes_compact(bms_import_max_upload_bytes());
$uploadLimit = bms_import_browser_upload_limit();
$uploadLimitLabel = $uploadLimit['bytes'] > 0 ? bms_format_bytes_compact($uploadLimit['bytes']) : '';
$uploadLimitSource = 'PHP upload_max_filesize ' . ($uploadLimit['upload_max'] !== '' ? $uploadLimit['upload_max'] : 'not set') . ', post_max_size ' . ($uploadLimit['post_max'] !== '' ? $uploadLimit['post_max'] : 'not set');
$importFolder = bms_import_folder_listing();
$importFolderLabel = bms_import_folder_relative_path();
// The web server can refuse an oversized upload before PHP runs. The Nginx
// example sends that refusal back here; see docs/server/NGINX.md.
$uploadRefusedByServer = (string)($_GET['upload'] ?? '') === 'too-large';

bms_admin_header('Import', [
    ['label' => 'Markdown Folders', 'href' => bms_admin_url('import-markdown.php'), 'style' => 'secondary'],
    ['label' => 'Export', 'href' => bms_admin_url('export.php'), 'style' => 'secondary'],
]);
?>
<div class="system-workspace">
<?php if ($uploadRefusedByServer): ?>
  <div class="notice-stack"><div class="flash notice error" role="alert"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>The file was too large to upload</strong><p>Your web server refused the upload before Bonumark Stream received it. To import the file, put it in the import folder, <?= htmlspecialchars($importFolderLabel, ENT_QUOTES, 'UTF-8') ?>, with FTP or SFTP, and choose it under From the import folder.</p></div></div></div>
<?php endif; ?>
<p class="system-intro">Create a private preview, review incoming items, then explicitly confirm the database import.</p>
<ol class="system-stages" aria-label="Import stages"><li>Upload</li><li>Review preview</li><li>Confirm import</li></ol>
<section class="system-section import-panel">
  <div class="operations-panel-heading"><div><h2>1. Upload and create preview</h2><p class="meta">Supported: Markdown, generic JSON, WordPress WXR/XML, Bonumark export ZIP, Twitter/X archive ZIP, and Bluesky CAR. A Bonumark export can be any size. Other files can be up to <?= htmlspecialchars($formatLimitLabel, ENT_QUOTES, 'UTF-8') ?>.</p></div><span class="operation-risk-label is-safe">No content written</span></div>
  <form method="post" enctype="multipart/form-data" class="settings-form import-upload-form import-source" data-import-upload-form data-import-upload-limit="<?= (int)$uploadLimit['bytes'] ?>" data-import-upload-limit-label="<?= htmlspecialchars($uploadLimitLabel, ENT_QUOTES, 'UTF-8') ?>" data-import-folder="<?= htmlspecialchars($importFolderLabel, ENT_QUOTES, 'UTF-8') ?>">
    <h3>From this device</h3>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="import_action" value="preview">
    <input type="hidden" name="import_source" value="upload">
    <label class="settings-field">
      <span>Import file</span>
      <input type="file" name="import_file" accept=".md,.markdown,.txt,.json,.xml,.zip,.car,application/json,application/xml,text/xml,application/zip,application/x-zip-compressed,application/vnd.ipld.car,text/markdown,text/plain" aria-describedby="import-upload-help" required<?= $uploadLimit['enabled'] ? '' : ' disabled' ?>>
      <small id="import-upload-help"><?php if (!$uploadLimit['enabled']): ?>Browser uploads are turned off on this server. Use the import folder.<?php else: ?>This server accepts browser uploads <?= $uploadLimitLabel !== '' ? 'up to ' . htmlspecialchars($uploadLimitLabel, ENT_QUOTES, 'UTF-8') : 'without a PHP size limit' ?> (<?= htmlspecialchars($uploadLimitSource, ENT_QUOTES, 'UTF-8') ?>). Your web server can allow less, which Bonumark Stream cannot detect. For a larger file, use the import folder.<?php endif; ?></small>
    </label>
    <p class="field-help import-source-warning" data-import-upload-message role="alert" hidden></p>
    <p class="field-help">Use exports you control. The importer reads the file, normalizes items, and stores a private temporary preview outside the browser session.</p>
    <button type="submit"<?= $uploadLimit['enabled'] ? '' : ' disabled' ?>>Create Preview</button>
  </form>
  <form method="post" class="settings-form import-upload-form import-source">
    <h3>From the import folder</h3>
    <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
    <input type="hidden" name="import_action" value="preview">
    <input type="hidden" name="import_source" value="folder">
    <p class="field-help">For a file larger than a browser upload. With FTP or SFTP, create the folder <code><?= htmlspecialchars($importFolderLabel, ENT_QUOTES, 'UTF-8') ?></code> in your site if it is not there yet, put the file in it, then reload this page and choose the file. Bonumark Stream only reads files directly inside this folder and never changes them.</p>
    <?php if (!$importFolder['exists']): ?>
      <p class="meta">The import folder does not exist yet.</p>
    <?php elseif (!$importFolder['readable']): ?>
      <p class="meta import-source-warning">Bonumark Stream cannot read the import folder. Give the web server read permission for it.</p>
    <?php elseif ($importFolder['files'] === []): ?>
      <p class="meta">The import folder has no files Import can read.</p>
    <?php else: ?>
      <label class="settings-field">
        <span>File in the import folder</span>
        <select name="import_folder_file" required>
          <?php foreach ($importFolder['files'] as $folderFile): ?>
            <option value="<?= htmlspecialchars($folderFile['name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($folderFile['name'] . ' (' . bms_format_bytes_compact($folderFile['size']) . ', ' . bms_format_scheduled_datetime(gmdate('Y-m-d H:i:s', $folderFile['modified'])) . ')' . ($folderFile['readable'] ? '' : ' — not readable'), ENT_QUOTES, 'UTF-8') ?></option>
          <?php endforeach; ?>
        </select>
      </label>
      <p class="field-help">Remove the file from the folder when the import is finished. A Full export includes a private copy of the database.</p>
      <button type="submit">Create Preview</button>
    <?php endif; ?>
  </form>
</section>

<?php if ($preview): ?>
  <?php
  $items = is_array($preview['items'] ?? null) ? $preview['items'] : [];
  $warnings = is_array($preview['warnings'] ?? null) ? $preview['warnings'] : [];
  $token = (string)($preview['token'] ?? '');
  $previewRemoteImageCount = 0;
  $previewStagedImageCount = 0;
  foreach ($items as $previewItem) {
      if (is_array($previewItem)) {
          $previewBody = (string)($previewItem['body'] ?? '');
          $previewRemoteImageCount += count(bms_import_extract_remote_image_urls($previewBody));
          $previewStagedImageCount += count(bms_import_extract_staged_media_urls($previewBody));
          $previewFeaturedMedia = trim((string)($previewItem['featured_media'] ?? ''));
          if ($previewFeaturedMedia !== '') {
              if (bms_import_is_staged_media_url($previewFeaturedMedia)) {
                  $previewStagedImageCount++;
              } elseif (bms_import_is_remote_http_url($previewFeaturedMedia)) {
                  $previewRemoteImageCount++;
              }
          }
      }
  }
  $previewLibraryCount = count(is_array($preview['media_library']['items'] ?? null) ? $preview['media_library']['items'] : []);
  $previewImageCount = $previewRemoteImageCount + $previewStagedImageCount + $previewLibraryCount;
  $defaultMediaPolicy = $previewImageCount > 0 ? 'import' : 'remote';
  $progress = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
  $isBlueskyPreview = stripos((string)($preview['importer'] ?? ''), 'Bluesky') !== false;
  $nextStart = max(1, min(max(1, count($items)), (int)($progress['next_start'] ?? 1)));
  $processedTotal = max(0, min(count($items), (int)($progress['processed_total'] ?? 0)));
  $importedTotal = max(0, (int)($progress['imported_total'] ?? 0));
  $skippedTotal = max(0, (int)($progress['skipped_total'] ?? 0));
  $defaultOptions = bms_import_default_options($preview);
  $isBonumarkPreview = bms_import_preview_is_bonumark_export($preview);
  $selectedTargetStatus = $defaultOptions['target_status'];
  $selectedDuplicatePolicy = in_array((string)($progress['last_duplicate_policy'] ?? 'skip'), ['skip', 'rename'], true) ? (string)($progress['last_duplicate_policy'] ?? 'skip') : 'skip';
  $selectedMediaPolicy = in_array((string)($progress['last_media_policy'] ?? $defaultMediaPolicy), ['remote', 'import', 'skip'], true) ? (string)($progress['last_media_policy'] ?? $defaultMediaPolicy) : $defaultMediaPolicy;
  $preserveDatesChecked = $defaultOptions['preserve_dates'];
  $federationLive = bms_activitypub_records_publications();
  $federateChecked = $federationLive && $defaultOptions['federate'];
  $defaultBatchSize = (int)($progress['last_batch_size'] ?? 0);
  // A media library restore that has started continues where it stopped.
  $restoreState = is_array($preview['restore'] ?? null) ? $preview['restore'] : [];
  $restoreStarted = isset($restoreState['media_next']);
  $restoreInProgress = $restoreStarted && empty($restoreState['prepared']);
  $buttonLabel = $nextStart > 1 && !$isBlueskyPreview ? 'Import Next Batch' : ($restoreStarted ? 'Continue Import' : 'Confirm Import');
  $previewDisplayLimit = 50;
  $displayItems = array_slice($items, 0, $previewDisplayLimit);
  $hiddenPreviewCount = max(0, count($items) - count($displayItems));
  ?>
  <section class="system-section import-preview-panel">
    <div class="import-preview-heading">
      <div>
        <h2>2. Review <?= count($items) ?> prepared item(s)</h2>
        <p class="meta">Source: <?= htmlspecialchars((string)($preview['filename'] ?? 'import'), ENT_QUOTES, 'UTF-8') ?> via <?= htmlspecialchars((string)($preview['importer'] ?? 'Importer'), ENT_QUOTES, 'UTF-8') ?>.</p>
        <?php if ($processedTotal > 0): ?>
          <p class="meta">Progress: <?= (int)$processedTotal ?> of <?= count($items) ?> prepared item(s) processed. Imported so far: <?= (int)$importedTotal ?>. Skipped so far: <?= (int)$skippedTotal ?>.</p>
        <?php endif; ?>
        <?php if ($hiddenPreviewCount > 0): ?>
          <?php if ($isBlueskyPreview): ?>
            <p class="meta">Showing the first <?= count($displayItems) ?> item(s) as a sample. Confirm Import will import all <?= count($items) ?> prepared Bluesky post(s) without splitting the CAR file.</p>
          <?php else: ?>
            <p class="meta">Showing the first <?= count($displayItems) ?> item(s) as a sample. Optional batch controls below can import the prepared set without splitting the archive.</p>
          <?php endif; ?>
        <?php endif; ?>
      </div>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="import_action" value="clear">
        <button type="submit" class="button-link secondary">Clear Preview</button>
      </form>
    </div>

    <?php if ($warnings): ?>
      <div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Importer warnings</strong><?php foreach ($warnings as $warning): ?><p><?= htmlspecialchars((string)$warning, ENT_QUOTES, 'UTF-8') ?></p><?php endforeach; ?></div></div></div>
    <?php endif; ?>

    <p class="meta">Displaying <?= count($displayItems) ?> of <?= count($items) ?> staged item(s). <a class="system-text-link" href="#import-confirm">Go to import options</a></p>
    <div class="import-preview-list">
      <?php foreach ($displayItems as $index => $item): ?>
        <?php
        $body = (string)($item['body'] ?? '');
        $excerpt = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? $body);
        if (function_exists('mb_substr')) {
            $excerpt = bms_text_substr($excerpt, 0, 220);
        } else {
            $excerpt = substr($excerpt, 0, 220);
        }
        $itemWarnings = is_array($item['warnings'] ?? null) ? $item['warnings'] : [];
        $remoteImages = bms_import_extract_remote_image_urls($body);
        $stagedImages = bms_import_extract_staged_media_urls($body);
        $previewFeaturedMedia = trim((string)($item['featured_media'] ?? ''));
        $featuredRemoteImage = $previewFeaturedMedia !== '' && bms_import_is_remote_http_url($previewFeaturedMedia);
        $featuredStagedImage = $previewFeaturedMedia !== '' && bms_import_is_staged_media_url($previewFeaturedMedia);
        ?>
        <article class="import-preview-item">
          <div class="import-preview-meta">
            <span>#<?= (int)$index + 1 ?></span>
            <span><?= htmlspecialchars((string)($item['date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <span><?= htmlspecialchars((string)($item['source'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <span>Status: <?= htmlspecialchars((string)($item['status'] ?? 'draft'), ENT_QUOTES, 'UTF-8') ?></span>
          </div>
          <h3><?= htmlspecialchars((string)($item['title'] ?? 'Untitled'), ENT_QUOTES, 'UTF-8') ?></h3>
          <p class="meta">Slug: <?= htmlspecialchars((string)($item['slug'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
          <?php if ($excerpt !== ''): ?><p><?= htmlspecialchars($excerpt, ENT_QUOTES, 'UTF-8') ?><?= strlen($excerpt) >= 220 ? '…' : '' ?></p><?php endif; ?>
          <?php if ($remoteImages): ?><p class="meta">Inline remote images detected: <?= count($remoteImages) ?></p><?php endif; ?>
          <?php if ($featuredRemoteImage): ?><p class="meta">Featured remote image detected</p><?php endif; ?>
          <?php if ($stagedImages): ?><p class="meta">Archive media staged: <?= count($stagedImages) ?></p><?php endif; ?>
          <?php if ($featuredStagedImage): ?><p class="meta">Featured archive media staged</p><?php endif; ?>
          <?php if ($itemWarnings): ?><p class="meta warning-text"><?= htmlspecialchars(implode(' ', array_map('strval', $itemWarnings)), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        </article>
      <?php endforeach; ?>
      <?php if ($hiddenPreviewCount > 0): ?>
        <article class="import-preview-item import-preview-more">
          <h3><?= (int)$hiddenPreviewCount ?> additional item(s) prepared</h3>
          <?php if ($isBlueskyPreview): ?>
            <p class="meta">They are not displayed here to keep the admin screen responsive, but Confirm Import will process the full prepared Bluesky set.</p>
          <?php else: ?>
            <p class="meta">They are not displayed here to keep the admin screen responsive, but the optional batch controls can continue through the full prepared set.</p>
          <?php endif; ?>
        </article>
      <?php endif; ?>
    </div>
    <div class="import-options-card system-confirm" id="import-confirm"><div class="operations-panel-heading"><div><h2>3. Confirm the database import</h2><p class="meta">Publishing immediately, renaming duplicates, importing remote media, or forcing a large batch changes what is written. Review each choice before continuing.</p></div><span class="operation-risk-label is-sensitive">Writes database</span></div>
      <form method="post" class="settings-form import-confirm-form">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="import_action" value="import">
        <input type="hidden" name="preview_token" value="<?= htmlspecialchars($token, ENT_QUOTES, 'UTF-8') ?>">
        <div class="settings-grid compact-settings-grid">
          <label class="settings-field">
            <span>Import status</span>
            <select name="target_status">
              <option value="draft"<?= $selectedTargetStatus === 'draft' ? ' selected' : '' ?>>Import as drafts</option>
              <option value="published"<?= $selectedTargetStatus === 'published' ? ' selected' : '' ?>>Publish immediately</option>
              <option value="original"<?= $selectedTargetStatus === 'original' ? ' selected' : '' ?>>Use detected status</option>
            </select>
            <?php if ($isBonumarkPreview): ?><small>Preselected for a Bonumark export, so published, draft, and scheduled items keep their status.</small><?php endif; ?>
          </label>
          <label class="settings-field">
            <span>Duplicate policy</span>
            <select name="duplicate_policy">
              <option value="skip"<?= $selectedDuplicatePolicy === 'skip' ? ' selected' : '' ?>>Skip duplicate slugs</option>
              <option value="rename"<?= $selectedDuplicatePolicy === 'rename' ? ' selected' : '' ?>>Rename duplicate slugs</option>
            </select>
          </label>
          <?php if ($isBlueskyPreview): ?>
            <input type="hidden" name="range_start" value="1">
            <input type="hidden" name="batch_size" value="0">
            <input type="hidden" name="media_policy" value="remote">
            <div class="settings-field import-note-field">
              <span>Bluesky CAR import</span>
              <small>Bluesky exports are CAR files. Bonumark imports Bluesky text, timestamps, hashtags, and links from the CAR file. Media import is not available from Bluesky CAR exports at this time.</small>
            </div>
          <?php else: ?>
            <label class="settings-field">
              <span>Start item</span>
              <input type="number" name="range_start" value="<?= (int)$nextStart ?>" min="1" max="<?= max(1, count($items)) ?>">
              <small>This automatically advances after each batch. Leave it alone unless you intentionally want to retry or skip to a different prepared item.</small>
            </label>
            <label class="settings-field">
              <span>Batch size</span>
              <input type="number" name="batch_size" value="<?= (int)$defaultBatchSize ?>" min="0" max="<?= max(0, count($items)) ?>">
              <small>Use 0 to import all remaining prepared items.</small>
            </label>
            <?php if ($restoreInProgress): ?>
              <input type="hidden" name="media_policy" value="<?= htmlspecialchars($selectedMediaPolicy, ENT_QUOTES, 'UTF-8') ?>">
              <div class="settings-field import-note-field">
                <span>Media handling</span>
                <small><?= $selectedMediaPolicy === 'skip' ? 'Remove media references' : 'Import media into Media' ?>, as chosen when the media restore started.</small>
              </div>
            <?php else: ?>
              <label class="settings-field">
                <span>Media handling<?= $previewImageCount > 0 ? ' (' . (int)$previewImageCount . ' detected)' : '' ?></span>
                <select name="media_policy">
                  <option value="import"<?= $selectedMediaPolicy === 'import' ? ' selected' : '' ?>>Import media into Media</option>
                  <option value="remote"<?= $selectedMediaPolicy === 'remote' ? ' selected' : '' ?>>Leave remote media URLs</option>
                  <option value="skip"<?= $selectedMediaPolicy === 'skip' ? ' selected' : '' ?>>Remove remote media references</option>
                </select>
                <small>When media is detected, importing it into Media is selected by default. WordPress remote images are downloaded safely. Twitter/X archive media is staged locally.</small>
              </label>
            <?php endif; ?>
          <?php endif; ?>
          <label class="settings-field checkbox-field">
            <input type="checkbox" name="preserve_dates" value="1"<?= $preserveDatesChecked ? ' checked' : '' ?>>
            <span>Preserve imported dates when available</span>
          </label>
        </div>
        <?php if ($federationLive): ?>
          <div class="import-federation-option">
            <label class="settings-field checkbox-field">
              <input type="checkbox" name="federate" value="1" aria-describedby="import-federate-help"<?= $federateChecked ? ' checked' : '' ?>>
              <span>Send imported posts to your fediverse followers</span>
            </label>
            <p class="field-help" id="import-federate-help">Off: nothing is sent to your followers now, and the Stream Posts this import publishes stay on this site, even when you later edit, unpublish, or delete them. On: each Stream Post this import publishes reaches your followers as a new post dated today and can appear in their home timelines. Either way, imported drafts and scheduled posts are sent when they are published, like your other posts. Pages are never sent.</p>
          </div>
        <?php endif; ?>
        <?php if ($restoreInProgress): ?>
          <p class="meta" role="status">Media library: <?= (int)$restoreState['media_next'] ?> of <?= (int)($restoreState['media_total'] ?? 0) ?> file(s) restored. Continue Import restores the rest, about ten seconds at a time, then imports the posts.</p>
        <?php elseif ($restoreStarted && $processedTotal === 0 && (int)($restoreState['media_total'] ?? 0) > 0): ?>
          <p class="meta" role="status">Media library restored. Continue Import imports the posts.</p>
        <?php endif; ?>
        <button type="submit"><?= htmlspecialchars($buttonLabel, ENT_QUOTES, 'UTF-8') ?></button>
      </form>
    </div>

  </section>
<?php endif; ?>

<details class="system-section import-format-panel"><summary>Supported formats and limitations</summary>
  <div class="operations-panel-heading"><div><h2>Import formats</h2><p class="meta">Use archives you created, exported, or trust. Unsupported executable files are not accepted.</p></div><span class="operation-risk-label">Reference</span></div>
  <p class="meta">The Bonumark importer accepts Bonumark Stream export ZIP files created by System > Export. It restores Stream Posts and Pages from <code>markdown/posts</code> and <code>markdown/pages</code> with their slugs, statuses, dates and publication times, descriptions, tags, SEO title and robots setting, link previews, locations, galleries, and pin state. From a Full export it restores every media library file, including files no post uses, at its original path with its original file name, description, and caption. Use detected status and Preserve imported dates are preselected for a Bonumark export, so published, draft, and scheduled states and their dates are kept; a scheduled post whose time is missing or has passed imports as a draft. Other formats import as drafts unless you choose otherwise.</p>
  <p class="meta">Import is content-only, not a restore from backup. Comments, commenter accounts, settings, analytics, Profiles, and the Local Places directory are not restored, and the database SQL in an export is never executed. Use server backups of the database and site files for full recovery.</p>
  <p class="meta">The WordPress importer accepts standard WordPress export XML files from Tools > Export in WordPress. It imports posts only, skips pages, attachments, revisions, menu items, trashed posts, and auto-drafts, converts common HTML into Markdown-style content, preserves WordPress categories and tags as Bonumark Stream tags, and can optionally import remote WordPress images into Bonumark Stream Media during confirmed import. Large exports no longer need to be split manually; Bonumark stores the full prepared import privately and shows a smaller preview sample with optional batch controls.</p>
  <p class="meta">The Twitter/X importer accepts downloaded archive ZIP files. It looks for tweet data files such as <code>data/tweets.js</code>, imports authored posts, skips retweets and unsupported account data, preserves original dates, converts tweet text into Markdown-style content, turns hashtags into tags, and stages supported local archive images for Media import during confirmation. Large archives no longer need to be split manually; Bonumark stores the full prepared import privately and shows a smaller preview sample with optional batch controls.</p>
  <p class="meta">The Bluesky importer treats AT Protocol repository <code>.car</code> files as the primary export format. It reads <code>app.bsky.feed.post</code> records, skips replies and repost records, preserves original dates, converts post text into Markdown-style content, turns hashtags into tags, and preserves links found in post text or external link cards. Large Bluesky archives do not need to be split manually; Bonumark stores the full prepared import privately, shows a smaller preview sample, and imports the prepared posts when confirmed. Bluesky CAR exports currently import text, timestamps, hashtags, and links only. Media import is not available from Bluesky CAR exports at this time.</p>
  <p class="meta">The JSON importer accepts an array of posts or an object containing <code>posts</code>, <code>items</code>, <code>entries</code>, <code>data</code>, or <code>records</code>. Common fields like <code>title</code>, <code>slug</code>, <code>body</code>, <code>content</code>, <code>text</code>, <code>date</code>, <code>created_at</code>, <code>status</code>, and <code>tags</code> are normalized.</p>
</details>
</div>
<?php bms_admin_footer(); ?>
