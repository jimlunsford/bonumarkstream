<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/importers.php';
require_once __DIR__ . '/../_bonumark_stream/app/temporary-files.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('view_system');
bms_sweep_stale_temporary_files();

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
    $removed = (int)($restore['media_removed'] ?? 0);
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

/** How far the revision restore of a Bonumark Full export has come. */
function bms_import_revision_progress_text(array $restore): string
{
    $read = (int)($restore['revisions_restored'] ?? 0) + (int)($restore['revisions_unattached'] ?? 0) + (int)($restore['revisions_present'] ?? 0) + (int)($restore['revisions_left_out'] ?? 0) + (int)($restore['revisions_failed'] ?? 0);
    return 'Revisions: ' . number_format($read) . ' of ' . number_format((int)($restore['revisions_total'] ?? 0)) . ' read.';
}

/** Flash text for the revisions a Bonumark Full export carries, once they are restored; '' when it carries none. */
function bms_import_revision_flash_notes(array $restore): string
{
    if ((int)($restore['revisions_total'] ?? 0) < 1 || empty($restore['revisions_done'])) {
        return '';
    }
    $unattached = (int)($restore['revisions_unattached'] ?? 0);
    $notes = ' Restored ' . number_format((int)($restore['revisions_restored'] ?? 0) + $unattached) . ' revision(s)'
        . ($unattached > 0 ? ', ' . number_format($unattached) . ' of them of posts the export does not carry, such as posts in Trash, listed under their slug' : '') . '.';
    $present = (int)($restore['revisions_present'] ?? 0);
    if ($present > 0) {
        $notes .= ' ' . number_format($present) . ' revision(s) were already on this site.';
    }
    $leftOut = (int)($restore['revisions_left_out'] ?? 0);
    if ($leftOut > 0) {
        $notes .= ' Left out ' . number_format($leftOut) . ' revision(s) of items that were not imported.';
    }
    $failed = (int)($restore['revisions_failed'] ?? 0);
    if ($failed > 0) {
        $notes .= ' ' . number_format($failed) . ' revision(s) could not be read and were not restored.';
    }
    return $notes;
}

/**
 * What a step's messages report about its items and media, in a form that
 * adds up over steps (bms_import_step_notes_add()): counts, the first five
 * names of the scheduled items imported as drafts, and the first three
 * details of media that could not be imported.
 */
function bms_import_step_notes(array $summary): array
{
    $scheduled = array_map('strval', is_array($summary['scheduled_as_draft'] ?? null) ? $summary['scheduled_as_draft'] : []);
    $mediaDetails = [];
    foreach (is_array($summary['details'] ?? null) ? $summary['details'] : [] as $detail) {
        $detail = trim((string)$detail);
        if ($detail !== '' && str_contains($detail, 'media') && count($mediaDetails) < 3) {
            $mediaDetails[] = $detail;
        }
    }
    return [
        'scheduled_as_draft' => count($scheduled),
        'scheduled_names' => array_slice($scheduled, 0, 5),
        'empty_as_draft' => is_array($summary['empty_as_draft'] ?? null) ? count($summary['empty_as_draft']) : 0,
        'empty_names' => array_slice(array_map('strval', (array)($summary['empty_as_draft'] ?? [])), 0, 5),
        'protected_as_draft' => is_array($summary['protected_as_draft'] ?? null) ? count($summary['protected_as_draft']) : 0,
        'not_public_as_draft' => is_array($summary['not_public_as_draft'] ?? null) ? count($summary['not_public_as_draft']) : 0,
        'ahead_as_draft' => is_array($summary['ahead_as_draft'] ?? null) ? count($summary['ahead_as_draft']) : 0,
        'ahead_names' => array_slice(array_map('strval', (array)($summary['ahead_as_draft'] ?? [])), 0, 5),
        'private_as_draft' => is_array($summary['private_as_draft'] ?? null) ? count($summary['private_as_draft']) : 0,
        'times_approximate' => (int)($summary['times_approximate'] ?? 0),
        'media_imported' => (int)($summary['media_imported'] ?? 0),
        'media_removed' => (int)($summary['media_removed'] ?? 0),
        'media_failed' => (int)($summary['media_failed'] ?? 0),
        'media_details' => $mediaDetails,
        // The Stream Posts queued for followers, which the import page counts.
        'queued' => (int)($summary['queued'] ?? 0),
    ];
}

/** The notes of two runs of steps (bms_import_step_notes()), added up. */
function bms_import_step_notes_add(array $first, array $second): array
{
    $total = [];
    foreach (['scheduled_as_draft', 'empty_as_draft', 'protected_as_draft', 'not_public_as_draft', 'ahead_as_draft', 'private_as_draft', 'times_approximate', 'media_imported', 'media_removed', 'media_failed', 'queued'] as $count) {
        $total[$count] = (int)($first[$count] ?? 0) + (int)($second[$count] ?? 0);
    }
    $total['scheduled_names'] = array_slice(array_merge((array)($first['scheduled_names'] ?? []), (array)($second['scheduled_names'] ?? [])), 0, 5);
    $total['empty_names'] = array_slice(array_merge((array)($first['empty_names'] ?? []), (array)($second['empty_names'] ?? [])), 0, 5);
    $total['ahead_names'] = array_slice(array_merge((array)($first['ahead_names'] ?? []), (array)($second['ahead_names'] ?? [])), 0, 5);
    $total['media_details'] = array_slice(array_merge((array)($first['media_details'] ?? []), (array)($second['media_details'] ?? [])), 0, 3);
    return $total;
}

/** Flash text for items whose schedule or publication time changed on import, from bms_import_step_notes(). */
function bms_import_notes_text(array $notes): string
{
    $text = '';
    if ($notes['scheduled_as_draft'] > 0) {
        $text .= ' ' . $notes['scheduled_as_draft'] . ' scheduled item(s) were imported as drafts because their scheduled time was missing or had already passed: ' . implode(', ', $notes['scheduled_names']) . ($notes['scheduled_as_draft'] > count($notes['scheduled_names']) ? ', and others' : '') . '.';
    }
    if ($notes['empty_as_draft'] > 0) {
        $text .= ' ' . $notes['empty_as_draft'] . ' item(s) hold no text and nothing else to show, so they are drafts: ' . implode(', ', $notes['empty_names']) . ($notes['empty_as_draft'] > count($notes['empty_names']) ? ', and others' : '') . '.';
    }
    if ($notes['protected_as_draft'] > 0) {
        $text .= ' ' . $notes['protected_as_draft'] . ' password-protected item(s) were imported as drafts, because Bonumark Stream has no post passwords.';
    }
    if ($notes['not_public_as_draft'] > 0) {
        $text .= ' ' . $notes['not_public_as_draft'] . ' item(s) that were not public in their source, such as private, draft, pending, or scheduled posts, were imported as drafts.';
    }
    if ($notes['ahead_as_draft'] > 0) {
        $text .= ' ' . $notes['ahead_as_draft'] . ' item(s) have a date that is still to come, so they were imported as drafts: ' . implode(', ', $notes['ahead_names']) . ($notes['ahead_as_draft'] > count($notes['ahead_names']) ? ', and others' : '') . '.';
    }
    if ($notes['private_as_draft'] > 0) {
        $text .= ' Private WordPress posts keep the address WordPress gave them: check Slug before you publish one.';
    }
    if ($notes['times_approximate'] > 0) {
        $text .= ' ' . $notes['times_approximate'] . ' publication time(s) could not be stored exactly because of this site\'s pre-0.5.23 timestamp history.';
    }
    return $text;
}

/**
 * Keep a step's notes for the import's last step, which reports what every
 * step and every batch did, in one message (bms_import_auto_notes_take()).
 * Notes kept for another preview are dropped.
 */
function bms_import_auto_notes_keep(int $previewId, array $notes, string $restoreNotes): void
{
    $kept = $_SESSION['bms_import_step_notes'] ?? null;
    if (!is_array($kept) || (int)($kept['preview'] ?? 0) !== $previewId) {
        $kept = ['preview' => $previewId, 'notes' => [], 'restore' => ''];
    }
    $kept['notes'] = bms_import_step_notes_add((array)$kept['notes'], $notes);
    $kept['restore'] .= $restoreNotes;
    $_SESSION['bms_import_step_notes'] = $kept;
}

/** The notes kept for $previewId (bms_import_auto_notes_keep()), removed from the session, or null. */
function bms_import_auto_notes_take(int $previewId): ?array
{
    $kept = $_SESSION['bms_import_step_notes'] ?? null;
    unset($_SESSION['bms_import_step_notes']);
    return is_array($kept) && (int)($kept['preview'] ?? 0) === $previewId ? $kept : null;
}

/**
 * Items that could not be imported, by number and name with the reason, for
 * a flash message.
 *
 * @param list<array{position:int,label:string,reason:string}> $failures
 */
function bms_import_failure_flash_notes(array $failures, int $total): string
{
    if ($total < 1) {
        return '';
    }
    $shown = array_map(static fn(array $failure): string => '#' . (int)$failure['position'] . ' “' . $failure['label'] . '”: ' . rtrim($failure['reason'], '.') . '.', array_slice($failures, 0, 5));
    return ' ' . $total . ' item(s) could not be imported and were skipped: ' . implode(' ', $shown) . ($total > count($shown) ? ' The list below names every one.' : '');
}

/** The message for a browser upload PHP did not accept. */
function bms_import_upload_error_message(int $error): string
{
    $folder = 'put it in the import folder, ' . bms_import_folder_relative_path() . ', with FTP or SFTP, and choose it under From the import folder';
    if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
        $limit = bms_import_browser_upload_limit()['bytes'];
        return 'The file is larger than this server accepts in a browser upload' . ($limit > 0 ? ' (' . bms_format_bytes($limit) . ')' : '') . '. To import it, ' . $folder . '.';
    }
    if ($error === UPLOAD_ERR_PARTIAL) {
        return 'The upload did not finish. Try again, or ' . $folder . '.';
    }
    if ($error === UPLOAD_ERR_NO_FILE) {
        return 'Choose a Markdown, JSON, WordPress XML, Bonumark export ZIP, Twitter/X archive ZIP, or Bluesky archive file to import.';
    }
    return 'The server could not store the upload. Ask your host to check PHP\'s upload settings, or ' . $folder . '.';
}

/** Which item's remote images a step is fetching, and how many are there, from bms_import_commit_step(), or ''. */
function bms_import_pictures_text(array $step): string
{
    $pictures = (array)($step['pictures'] ?? []);
    return empty($pictures['total']) ? '' : ' Fetching the images of item ' . (int)$pictures['position'] . ': ' . (int)$pictures['done'] . ' of ' . (int)$pictures['total'] . '.';
}

/** How far an import has come: the preview's progress line. */
function bms_import_progress_text(array $counts, int $totalItems): string
{
    $processed = $counts['imported'] + $counts['skipped'] + $counts['failed'];
    return 'Progress: ' . $processed . ' of ' . $totalItems . ' prepared item(s) processed. Imported so far: ' . $counts['imported'] . '. Skipped so far: ' . $counts['skipped'] . '.' . ($counts['failed'] > 0 ? ' Not imported: ' . $counts['failed'] . '.' : '');
}

/**
 * End an import request: flash $message and open $url. A step
 * assets/admin-steps.js sent is answered with $state instead
 * (bms_admin_step_json()): when it is 'done', admin-steps.js opens $url,
 * which shows the flash; when it is 'stopped', admin-steps.js shows
 * $message on the preview, with Continue Import when $canContinue.
 */
function bms_import_step_end(string $state, string $message, string $type, string $url, bool $canContinue = true): never
{
    if (bms_admin_step_wants_json()) {
        if ($state === 'done') {
            bms_flash($message, $type);
            bms_admin_step_json('done', ['url' => $url]);
        }
        bms_admin_step_json('stopped', ['message' => $message, 'can_continue' => $canContinue]);
    }
    bms_flash($message, $type);
    bms_redirect($url);
}

/**
 * Answer a step assets/admin-steps.js sent that leaves more to do:
 * admin-steps.js shows $progress and sends the next step. The step's
 * $notes, such as items imported as drafts, are kept as a flash for the page
 * the import ends on, unless the same note is already waiting there.
 */
function bms_import_step_continue(string $progress, string $notes, string $type, array $extra = []): never
{
    $notes = trim($notes);
    $waiting = array_map(static fn($flash): string => (string)($flash['message'] ?? ''), is_array($_SESSION['flash'] ?? null) ? $_SESSION['flash'] : []);
    if ($notes !== '' && !in_array($notes, $waiting, true)) {
        bms_flash($notes, $type);
    }
    bms_admin_step_json('continue', ['progress' => $progress] + $extra);
}

/** The Import page, showing page $page of the preview's items, filtered by $filter. */
function bms_import_page_url(int $page = 1, string $filter = '', string $anchor = 'import-preview'): string
{
    $query = [];
    if ($filter !== '') {
        $query['items'] = $filter;
    }
    if ($page > 1) {
        $query['preview_page'] = $page;
    }
    return bms_admin_url('import.php' . ($query !== [] ? '?' . http_build_query($query) : '')) . ($anchor !== '' ? '#' . $anchor : '');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // A request larger than PHP's post_max_size arrives with no fields at
    // all, not even the form token. Say why instead of refusing the token.
    if (bms_import_request_exceeded_post_limit()) {
        bms_flash(bms_import_upload_error_message(UPLOAD_ERR_INI_SIZE), 'error');
        bms_redirect(bms_admin_url('import.php'));
    }
    bms_verify_csrf();
    bms_db_wait_for_long_work();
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
        // any size. Other formats keep the limit: Markdown and Bluesky files
        // are read in one piece, and WordPress, JSON, and Twitter/X files a
        // piece at a time.
        if (!$importer instanceof BMS_BonumarkExportImporter && (int)($file['size'] ?? 0) > bms_import_max_upload_bytes()) {
            bms_flash('This file is larger than Import reads for its format (' . bms_format_bytes(bms_import_max_upload_bytes()) . '). Split it into smaller files and import each one.', 'error');
            bms_redirect(bms_admin_url('import.php'));
        }

        // The session's earlier preview goes first. The new one is bound to
        // the session as soon as it starts, so a preview that stops part way,
        // at a time or memory limit, is found and removed.
        bms_import_clear_preview();
        try {
            $writer = BMS_ImportPreviewWriter::begin((string)($file['name'] ?? 'import'), $importer->label());
        } catch (Throwable $e) {
            bms_log_admin_exception('import', $e);
            bms_admin_flash_exception($e, 'Import preview could not be staged. Please try again.');
            bms_redirect(bms_admin_url('import.php'));
        }
        bms_import_preview_bind($writer->token());
        $result = null;
        $discard = static function () use ($writer, &$result): void {
            $tokens = $writer->stagingTokens();
            $libraryToken = $result instanceof BMS_ImportResult ? (string)($result->mediaLibrary['token'] ?? '') : '';
            if (preg_match('/^[a-f0-9]{24}$/', $libraryToken) === 1) {
                $tokens[] = $libraryToken;
            }
            bms_import_preview_discard_unfinished($writer->previewId(), $tokens);
            unset($_SESSION[bms_import_preview_session_key()]);
        };
        try {
            $result = $importer->importPreview($file, $writer);
            if ($result->errors) {
                $discard();
                bms_flash(implode(' ', $result->errors), 'error');
                bms_redirect(bms_admin_url('import.php'));
            }
            if (!$result->hasItems()) {
                $discard();
                bms_flash('The file was readable, but no importable stream posts were found.', 'error');
                bms_redirect(bms_admin_url('import.php'));
            }
            $writer->finish($result);
        } catch (Throwable $e) {
            $discard();
            bms_log_admin_exception('import', $e);
            bms_admin_flash_exception($e, 'Import preview could not be staged. Please try again.');
            bms_redirect(bms_admin_url('import.php'));
        }
        bms_flash('Import preview created. Review the items before confirming the import.', 'success');
    }

    if ($action === 'import') {
        $preview = bms_import_get_preview();
        $token = (string)($_POST['preview_token'] ?? '');
        if (!$preview || !hash_equals((string)($preview['token'] ?? ''), $token)) {
            if (bms_admin_step_wants_json()) {
                bms_admin_step_json('stopped', ['message' => 'Import preview expired. Upload the file again and create a fresh preview.', 'can_continue' => false]);
            }
            // A preview from an earlier version has already said why it was discarded.
            if (empty($_SESSION['flash'])) {
                bms_flash('Import preview expired. Upload the file again and create a fresh preview.', 'error');
            }
            bms_redirect(bms_admin_url('import.php'));
        }
        $totalItems = (int)$preview['item_count'];
        if ($totalItems < 1) {
            bms_import_step_end('stopped', 'Import preview has no items to import.', 'error', bms_admin_url('import.php'), false);
        }

        $targetStatus = (string)($_POST['target_status'] ?? 'draft');
        $preserveDates = !empty($_POST['preserve_dates']);
        // Imported posts reach followers only when the owner asks, and only
        // while ActivityPub is recording publications.
        $federationLive = bms_activitypub_records_publications();
        $federate = $federationLive && !empty($_POST['federate']);
        $duplicatePolicy = (string)($_POST['duplicate_policy'] ?? 'skip');
        $previewId = (int)$preview['id'];
        $isBlueskyImport = stripos((string)($preview['importer'] ?? ''), 'Bluesky') !== false;
        // A Bluesky CAR file is imported as one set, from where it stopped.
        $rangeStart = $isBlueskyImport ? max(1, (int)$preview['next_position']) : max(1, (int)($_POST['range_start'] ?? $preview['next_position']));
        $batchSize = $isBlueskyImport ? 0 : max(0, (int)($_POST['batch_size'] ?? ($_POST['range_limit'] ?? 0)));
        // Every item is written and the revisions the export carries are
        // still being restored: the next step goes on with them.
        $revisionsOnly = (int)$preview['next_position'] > $totalItems && bms_import_revisions_pending($preview);
        if (bms_import_preview_files_released($preview)) {
            // As from a tab left open.
            bms_import_step_end('stopped', 'This import is finished, and its file is no longer on the server. To import what is left, create the preview again: with Skip duplicate slugs, the items already imported are not repeated.', 'error', bms_admin_url('import.php'), false);
        }
        if ($rangeStart > $totalItems && !$revisionsOnly) {
            bms_import_step_end('stopped', 'The selected import batch has no items. Adjust the start item or batch size and try again.', 'error', bms_admin_url('import.php'));
        }

        try {
            $mediaPolicy = $isBlueskyImport ? 'remote' : (string)($_POST['media_policy'] ?? 'remote');
            $mediaPolicy = in_array($mediaPolicy, ['remote', 'import', 'skip'], true) ? $mediaPolicy : 'remote';
            $started = microtime(true);
            $deadline = $started + bms_import_step_seconds();
            $choices = [
                'last_target_status' => $targetStatus,
                'last_duplicate_policy' => $duplicatePolicy,
                'last_preserve_dates' => $preserveDates ? 1 : 0,
                'last_federate' => $federate ? 1 : 0,
                'last_batch_size' => $batchSize,
            ];
            // The media library and Local Places references are prepared before
            // the first item and reused by later steps. A large media library is
            // restored over several requests, each stopping after about ten
            // seconds; the owner continues until it is done.
            $firstRestore = empty($preview['restore']['prepared']);
            if ($firstRestore) {
                $mediaBefore = (int)($preview['restore']['media_next'] ?? 0);
                $restore = bms_import_prepare_restore($preview, $mediaPolicy, $deadline);
                bms_import_preview_save_restore($previewId, $restore);
                $mediaWork = (int)($restore['media_next'] ?? 0) > $mediaBefore;
                if (empty($restore['prepared']) || ($mediaWork && microtime(true) - $started > bms_import_step_seconds() / 2)) {
                    // Keep the choices, so Continue Import uses them again.
                    bms_import_preview_save_progress($previewId, array_merge($preview['progress'], $choices, ['last_media_policy' => (string)($restore['media_policy'] ?? $mediaPolicy)]));
                    if (empty($restore['prepared'])) {
                        if (bms_admin_step_wants_json()) {
                            bms_import_step_continue('Media library: ' . (int)$restore['media_next'] . ' of ' . (int)$restore['media_total'] . ' file(s) restored.', '', 'info');
                        }
                        bms_flash('Restoring the media library: ' . (int)$restore['media_next'] . ' of ' . (int)$restore['media_total'] . ' file(s) done. Select Continue Import to restore the rest.', 'info');
                    } else {
                        if (bms_admin_step_wants_json()) {
                            bms_import_step_continue('Media library restored.', 'Media library restore finished.' . bms_import_restore_flash_notes($restore), 'success');
                        }
                        bms_flash('Media library restore finished.' . bms_import_restore_flash_notes($restore) . ' Select Continue Import to import the posts.', 'success');
                    }
                    bms_redirect(bms_admin_url('import.php') . '#import-confirm');
                }
            } else {
                $restore = $preview['restore'];
            }
            $context = bms_import_commit_context($targetStatus, $preserveDates, $duplicatePolicy, $mediaPolicy, $restore, $federate, [(string)($preview['details']['earliest_published_at'] ?? '')], $previewId);
            $newestEvent = $federate ? bms_activitypub_newest_publication_event() : 0;
            $step = $revisionsOnly
                ? ['summary' => bms_import_empty_summary(), 'first' => 0, 'last' => (int)$preview['next_position'] - 1, 'attempted' => 0, 'next' => (int)$preview['next_position']]
                // The rest of Admin doesn't wait for it, as it can wait for
                // other servers.
                : bms_without_session(static fn(): array => bms_import_commit_step($preview, $context, $rangeStart, $batchSize, $deadline));
            $summary = $step['summary'];
            bms_import_preview_save_progress($previewId, array_merge($preview['progress'], $choices, ['last_media_policy' => $mediaPolicy, 'started' => 1, 'last_batch_end' => $step['last']]));
            $counts = bms_import_preview_status_counts($previewId);
            $processed = $counts['imported'] + $counts['skipped'] + $counts['failed'];

            $restoreNotes = $firstRestore ? bms_import_restore_flash_notes($restore) : '';
            $stepNotes = bms_import_step_notes($summary + ['queued' => $federate ? bms_activitypub_queued_posts($newestEvent) : 0]);
            $itemNotes = bms_import_notes_text($stepNotes);
            if ($federationLive) {
                $itemNotes .= bms_activitypub_import_queue_text($federate, $stepNotes['queued'], ' from this step');
            }
            $stepFailures = bms_import_failure_flash_notes($summary['failures'], (int)$summary['failed']);
            $mediaNotes = '';
            if (($summary['media_imported'] ?? 0) > 0) {
                $mediaNotes .= ' Imported ' . $summary['media_imported'] . ' image file(s).';
            }
            if (($summary['media_removed'] ?? 0) > 0) {
                $mediaNotes .= ' Removed ' . $summary['media_removed'] . ' image reference(s).';
            }

            if ($step['next'] <= $totalItems) {
                // admin-steps.js goes on by itself; a batch the owner chose
                // ends where they continue.
                if (bms_admin_step_wants_json() && $batchSize === 0) {
                    bms_import_auto_notes_keep($previewId, $stepNotes, $restoreNotes);
                    bms_import_step_continue(bms_import_progress_text($counts, $totalItems) . bms_import_pictures_text($step), '', 'info', ['next' => $step['next']]);
                }
                bms_import_auto_notes_keep($previewId, $stepNotes, $restoreNotes);
                $pictures = bms_import_pictures_text($step);
                $message = $step['attempted'] === 0 && $pictures !== ''
                    ? 'Import step complete.'
                    : ($batchSize > 0 && $pictures === '' ? 'Import batch complete.' : 'Import step complete.') . ' Processed item ' . max(1, $step['first']) . ' through ' . max($step['first'], $step['last']) . ' of ' . $totalItems . '. Imported ' . $summary['imported'] . ' item(s).';
                if ($summary['skipped'] > 0) {
                    $message .= ' Skipped ' . $summary['skipped'] . ' duplicate item(s).';
                }
                $message .= $mediaNotes;
                if (($summary['media_failed'] ?? 0) > 0) {
                    $message .= ' Could not import ' . $summary['media_failed'] . ' image file(s); details: ' . bms_import_flash_detail_summary($summary['details'] ?? []);
                }
                $message .= $stepFailures . $restoreNotes . $itemNotes . $pictures;
                $message .= ' Select Continue Import to go on from item ' . $step['next'] . '. Total imported so far: ' . $counts['imported'] . '.';
                bms_import_step_end('done', $message, $summary['failed'] > 0 ? 'warning' : 'success', bms_admin_url('import.php') . '#import-confirm');
            }

            // Every item is written. The revisions the export carries go to
            // the posts written, about ten seconds at a time.
            if (bms_import_revisions_pending(['restore' => $restore] + $preview)) {
                $restore = bms_import_restore_revisions_step($preview, $restore, $deadline);
                bms_import_preview_save_restore($previewId, $restore);
                if (empty($restore['revisions_done'])) {
                    // The notes of this step wait for the end of the import.
                    bms_import_auto_notes_keep($previewId, $stepNotes, $restoreNotes);
                    if (bms_admin_step_wants_json()) {
                        bms_import_step_continue(bms_import_revision_progress_text($restore), '', 'info');
                    }
                    bms_import_step_end('done', 'Every prepared item is processed. Restoring the revisions of the imported posts: ' . bms_import_revision_progress_text($restore) . ' Select Continue Import to restore the rest.', 'info', bms_admin_url('import.php') . '#import-confirm');
                }
            }

            // The notes of the earlier steps and batches.
            $kept = bms_import_auto_notes_take($previewId);
            if ($kept !== null) {
                $stepNotes = bms_import_step_notes_add((array)$kept['notes'], $stepNotes);
                $restoreNotes = (string)$kept['restore'] . $restoreNotes;
            }
            $itemNotes = bms_import_notes_text($stepNotes);
            if ($federationLive) {
                $itemNotes .= bms_activitypub_import_queue_text($federate, $stepNotes['queued'], ' from this import');
            }
            $message = 'Import complete. Processed all ' . $totalItems . ' prepared item(s). Imported ' . $counts['imported'] . ' item(s).';
            $results = bms_import_preview_result_counts($previewId);
            if ($counts['skipped'] > 0) {
                $message .= ' Skipped ' . $counts['skipped'] . ' duplicate item(s).';
            }
            if ($results['renamed'] > 0) {
                $message .= ' ' . $results['renamed'] . ' item(s) got another address, because a post here has theirs or the Stream archive keeps it.';
            }
            if ($counts['pending'] > 0) {
                $message .= ' ' . $counts['pending'] . ' item(s) before the chosen start item were not imported.';
            }
            if ($stepNotes['media_imported'] > 0) {
                $message .= ' Imported ' . $stepNotes['media_imported'] . ' image file(s).';
            }
            if ($kept !== null && $stepNotes['media_removed'] > 0) {
                $message .= ' Removed ' . $stepNotes['media_removed'] . ' image reference(s).';
            }
            if ($stepNotes['media_failed'] > 0) {
                $message .= ' ' . $stepNotes['media_failed'] . ' photo(s) or other media file(s) could not be imported; details: ' . bms_import_flash_detail_summary($stepNotes['media_details']);
            }
            $message .= $restoreNotes . bms_import_revision_flash_notes($restore) . $itemNotes;
            if (array_sum($results) > 0) {
                // The preview stays, so the owner can see every item that was
                // not imported, or not as its source has it, and why.
                $message .= bms_import_failure_flash_notes(bms_import_preview_failures($previewId, 5), $counts['failed']);
                if ($counts['failed'] === 0) {
                    $message .= ' The list below shows them until you select Clear Preview.';
                }
                bms_import_preview_save_progress($previewId, array_merge($preview['progress'], $choices, ['last_media_policy' => $mediaPolicy, 'started' => 1, 'finished' => 1]));
                bms_import_preview_release_files($preview);
                bms_import_step_end('done', $message, 'warning', bms_import_page_url(1, (string)array_key_first(array_filter($results))));
            }
            bms_import_finish_preview($preview);
            $redirectStatus = $targetStatus === 'original' ? 'all' : ($targetStatus === 'published' ? 'published' : 'draft');
            bms_import_step_end('done', $message, 'success', bms_admin_url('content.php' . ($redirectStatus === 'all' ? '' : '?status=' . $redirectStatus)));
        } catch (BMS_ImportPreviewGone) {
            bms_import_step_end('stopped', BMS_ImportPreviewGone::MESSAGE, 'warning', bms_admin_url('import.php'), false);
        } catch (BMS_ImportSourceUnavailable $e) {
            bms_import_step_end('stopped', bms_import_source_unavailable_message((int)$e->getCode()), 'error', bms_admin_url('import.php'));
        } catch (Throwable $e) {
            bms_log_admin_exception('import', $e);
            bms_import_step_end('stopped', bms_admin_exception_message($e, 'The import stopped before it finished. Items already imported are kept; select Continue Import to go on.'), 'error', bms_admin_url('import.php') . '#import-confirm');
        }
    }
}
$preview = bms_import_get_preview();
if ($preview && bms_import_preview_is_over($preview)) {
    // A step that stopped right behind the last item left them.
    bms_import_preview_release_files($preview);
}
$formatLimitLabel = bms_format_bytes(bms_import_max_upload_bytes());
$uploadLimit = bms_import_browser_upload_limit();
$uploadLimitLabel = $uploadLimit['bytes'] > 0 ? bms_format_bytes($uploadLimit['bytes']) : '';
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
    <p class="field-help">Use exports you control. The importer reads the file, normalizes items, and stores a private preview in the database. Nothing is published until you confirm.</p>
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
            <option value="<?= htmlspecialchars($folderFile['name'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($folderFile['name'] . ' (' . bms_format_bytes($folderFile['size']) . ', ' . bms_format_scheduled_datetime(gmdate('Y-m-d H:i:s', $folderFile['modified'])) . ')' . ($folderFile['readable'] ? '' : ' — not readable'), ENT_QUOTES, 'UTF-8') ?></option>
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
  $previewId = (int)$preview['id'];
  bms_import_preview_touch($previewId);
  $totalItems = (int)$preview['item_count'];
  $details = is_array($preview['details'] ?? null) ? $preview['details'] : [];
  $warnings = array_map('strval', is_array($details['warnings'] ?? null) ? $details['warnings'] : []);
  $token = (string)$preview['token'];
  $previewLibraryCount = (int)$preview['media_count'];
  $previewImageCount = (int)($details['remote_images'] ?? 0) + (int)($details['staged_images'] ?? 0) + $previewLibraryCount;
  $defaultMediaPolicy = $previewImageCount > 0 ? 'import' : 'remote';
  $progress = is_array($preview['progress'] ?? null) ? $preview['progress'] : [];
  $isBlueskyPreview = stripos((string)($preview['importer'] ?? ''), 'Bluesky') !== false;
  $counts = bms_import_preview_status_counts($previewId);
  $processedTotal = $counts['imported'] + $counts['skipped'] + $counts['failed'];
  $nextStart = max(1, min(max(1, $totalItems), (int)$preview['next_position']));
  $revisionsPending = bms_import_revisions_pending($preview);
  $finished = bms_import_preview_is_over($preview);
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
  $itemsWritten = (int)$preview['next_position'] > $totalItems;
  $buttonLabel = $processedTotal > 0 && $defaultBatchSize > 0 && !$isBlueskyPreview && !$itemsWritten ? 'Import Next Batch' : ($restoreStarted || $processedTotal > 0 ? 'Continue Import' : 'Confirm Import');
  $results = bms_import_preview_result_counts($previewId);
  $filterCounts = ['problems' => (int)$preview['problem_count']] + $results;
  $filter = is_string($_GET['items'] ?? null) && ($filterCounts[$_GET['items']] ?? 0) > 0 ? $_GET['items'] : '';
  $requestedPage = isset($_GET['preview_page']) && preg_match('/^[0-9]{1,9}$/D', (string)$_GET['preview_page']) === 1 ? (int)$_GET['preview_page'] : 1;
  $itemsPage = bms_import_preview_items_page($preview, $requestedPage, $filter);
  $displayItems = $itemsPage['items'];
  $pageFirst = $displayItems !== [] ? (int)$displayItems[0]['position'] : 0;
  $pageLast = $displayItems !== [] ? (int)$displayItems[count($displayItems) - 1]['position'] : 0;
  $problemList = (int)$preview['problem_count'] > 0 ? bms_import_preview_failures($previewId, 10, true) : [];
  $failedList = $counts['failed'] > 0 ? bms_import_preview_failures($previewId, 10) : [];
  $statusLabels = ['imported' => 'Imported', 'skipped' => 'Skipped', 'failed' => 'Not imported'];
  ?>
  <section class="system-section import-preview-panel" id="import-preview">
    <div class="import-preview-heading">
      <div>
        <h2>2. Review <?= $totalItems ?> prepared item(s)</h2>
        <p class="meta">Source: <?= htmlspecialchars((string)($preview['filename'] ?? 'import'), ENT_QUOTES, 'UTF-8') ?> via <?= htmlspecialchars((string)($preview['importer'] ?? 'Importer'), ENT_QUOTES, 'UTF-8') ?>.</p>
        <?php if ($processedTotal > 0): ?>
          <p class="meta"><?= htmlspecialchars(bms_import_progress_text($counts, $totalItems), ENT_QUOTES, 'UTF-8') ?></p>
        <?php endif; ?>
      </div>
      <form method="post">
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <input type="hidden" name="import_action" value="clear">
        <button type="submit" class="button-link secondary">Clear Preview</button>
      </form>
    </div>

    <?php if ($warnings): ?>
      <div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Importer warnings</strong><?php foreach ($warnings as $warning): ?><p><?= htmlspecialchars($warning, ENT_QUOTES, 'UTF-8') ?></p><?php endforeach; ?></div></div></div>
    <?php endif; ?>

    <?php if ($failedList !== []): ?>
      <div class="notice-stack"><div class="flash notice error" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong><?= (int)$counts['failed'] ?> item(s) could not be imported</strong>
        <ul class="import-problem-list">
          <?php foreach ($failedList as $failure): ?><li><span class="import-problem-name">#<?= (int)$failure['position'] ?> <?= htmlspecialchars($failure['label'], ENT_QUOTES, 'UTF-8') ?></span> <?= htmlspecialchars($failure['reason'], ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?>
        </ul>
        <?php if ($counts['failed'] > count($failedList) && $filter !== 'failed'): ?><p><a class="system-text-link" href="<?= htmlspecialchars(bms_import_page_url(1, 'failed'), ENT_QUOTES, 'UTF-8') ?>">Show every item that was not imported</a></p><?php endif; ?>
        <?php if ($finished): ?><p>The rest was imported or skipped. Fix these items in the source file and import it again; with Skip duplicate slugs, the items already imported are not repeated. Clear Preview when you are done.</p><?php endif; ?>
      </div></div></div>
    <?php elseif ($problemList !== []): ?>
      <div class="notice-stack"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong><?= (int)$preview['problem_count'] ?> item(s) cannot be imported as they are</strong><p>The import skips them and imports the rest. To import them, fix them in the source file and create the preview again.</p>
        <ul class="import-problem-list">
          <?php foreach ($problemList as $problem): ?><li><span class="import-problem-name">#<?= (int)$problem['position'] ?> <?= htmlspecialchars($problem['label'], ENT_QUOTES, 'UTF-8') ?></span> <?= htmlspecialchars($problem['reason'], ENT_QUOTES, 'UTF-8') ?></li><?php endforeach; ?>
        </ul>
        <?php if ((int)$preview['problem_count'] > count($problemList) && $filter !== 'problems'): ?><p><a class="system-text-link" href="<?= htmlspecialchars(bms_import_page_url(1, 'problems'), ENT_QUOTES, 'UTF-8') ?>">Show every item that cannot be imported</a></p><?php endif; ?>
      </div></div></div>
    <?php endif; ?>

    <?php if ($finished && array_sum($results) > 0): ?>
      <p class="meta import-result-filters">The import is finished. Show:
        <?php foreach (['failed' => 'not imported', 'renamed' => 'got another address', 'skipped' => 'skipped', 'media' => 'media not copied', 'empty' => 'nothing to show'] as $name => $label): ?>
          <?php if ($results[$name] > 0): ?><a class="system-text-link" href="<?= htmlspecialchars(bms_import_page_url(1, $name), ENT_QUOTES, 'UTF-8') ?>"<?= $filter === $name ? ' aria-current="true"' : '' ?>><?= htmlspecialchars($label, ENT_QUOTES, 'UTF-8') ?> (<?= (int)$results[$name] ?>)</a><?php endif; ?>
        <?php endforeach; ?>
        Select Clear Preview when you are done.</p>
    <?php endif; ?>

    <p class="meta">Displaying <?= count($displayItems) ?> of <?= $filter === '' ? $totalItems . ' staged item(s)' : $itemsPage['total'] . ' ' . bms_import_preview_filters()[$filter]['label'] ?><?= $displayItems !== [] && ($itemsPage['pages'] > 1 || $filter !== '') ? ': item ' . $pageFirst . ($pageLast !== $pageFirst ? ' to ' . $pageLast : '') : '' ?>.<?php if ($filter !== ''): ?> <a class="system-text-link" href="<?= htmlspecialchars(bms_import_page_url(), ENT_QUOTES, 'UTF-8') ?>">Show all items</a><?php endif; ?><?php if (!$finished): ?> <a class="system-text-link" href="#import-confirm">Go to import options</a><?php endif; ?></p>
    <div class="import-preview-list">
      <?php foreach ($displayItems as $entry): ?>
        <?php
        $item = $entry['item'];
        $body = (string)($item['body'] ?? '');
        // A "<" that begins no tag, as in "I <3 this", stays.
        $excerpt = trim(preg_replace('/\s+/', ' ', bms_html_strip_tags(bms_html_block_spaces($body))) ?? $body);
        $excerpt = bms_text_substr($excerpt, 0, 220);
        $itemWarnings = is_array($item['warnings'] ?? null) ? $item['warnings'] : [];
        $remoteImages = bms_import_extract_remote_image_urls($body);
        $stagedImages = bms_import_extract_staged_media_urls($body);
        $previewFeaturedMedia = trim((string)($item['featured_media'] ?? ''));
        $featuredRemoteImage = $previewFeaturedMedia !== '' && bms_import_is_remote_http_url($previewFeaturedMedia);
        $featuredStagedImage = $previewFeaturedMedia !== '' && bms_import_is_staged_media_url($previewFeaturedMedia);
        ?>
        <article class="import-preview-item<?= $entry['problems'] !== [] || $entry['status'] === 'failed' ? ' has-problem' : '' ?>">
          <div class="import-preview-meta">
            <span>#<?= (int)$entry['position'] ?></span>
            <span><?= htmlspecialchars((string)($item['date'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <span><?= htmlspecialchars((string)($item['source'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span>
            <span>Status: <?= htmlspecialchars((string)($item['status'] ?? 'draft'), ENT_QUOTES, 'UTF-8') ?></span>
            <?php if ($entry['status'] !== ''): ?><span class="import-result-label is-<?= htmlspecialchars($entry['status'], ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($statusLabels[$entry['status']] ?? $entry['status'], ENT_QUOTES, 'UTF-8') ?></span><?php endif; ?>
          </div>
          <h3><?= htmlspecialchars((string)($item['title'] ?? '') !== '' ? (string)$item['title'] : 'Untitled', ENT_QUOTES, 'UTF-8') ?></h3>
          <p class="meta">Slug: <?= htmlspecialchars((string)($item['slug'] ?? ''), ENT_QUOTES, 'UTF-8') ?></p>
          <?php if ($excerpt !== ''): ?><p><?= htmlspecialchars($excerpt, ENT_QUOTES, 'UTF-8') ?><?= bms_text_length($excerpt) >= 220 ? '…' : '' ?></p><?php endif; ?>
          <?php if ($remoteImages): ?><p class="meta">Inline remote images detected: <?= count($remoteImages) ?></p><?php endif; ?>
          <?php if ($featuredRemoteImage): ?><p class="meta">Featured remote image detected</p><?php endif; ?>
          <?php if ($stagedImages): ?><p class="meta">Archive media staged: <?= count($stagedImages) ?></p><?php endif; ?>
          <?php if ($featuredStagedImage): ?><p class="meta">Featured archive media staged</p><?php endif; ?>
          <?php if ($itemWarnings): ?><p class="meta warning-text"><?= htmlspecialchars(implode(' ', array_map('strval', $itemWarnings)), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
          <?php if ($entry['problems'] !== [] && $entry['status'] === ''): ?><p class="import-item-problem"><strong>Cannot be imported as it is.</strong> <?= htmlspecialchars(implode(' ', $entry['problems']), ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
          <?php if ($entry['status'] === 'failed'): ?><p class="import-item-problem"><strong>Not imported.</strong> <?= htmlspecialchars($entry['result'], ENT_QUOTES, 'UTF-8') ?></p><?php elseif ($entry['result'] !== ''): ?><p class="meta"><?= htmlspecialchars($entry['result'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
        </article>
      <?php endforeach; ?>
    </div>
    <?php if ($itemsPage['pages'] > 1): ?>
      <nav class="import-pagination" aria-label="Preview pages">
        <?php if ($itemsPage['page'] > 1): ?><a class="button-link secondary" rel="prev" href="<?= htmlspecialchars(bms_import_page_url($itemsPage['page'] - 1, $filter), ENT_QUOTES, 'UTF-8') ?>">Previous</a><?php endif; ?>
        <span>Page <?= (int)$itemsPage['page'] ?> of <?= (int)$itemsPage['pages'] ?></span>
        <?php if ($itemsPage['page'] < $itemsPage['pages']): ?><a class="button-link secondary" rel="next" href="<?= htmlspecialchars(bms_import_page_url($itemsPage['page'] + 1, $filter), ENT_QUOTES, 'UTF-8') ?>">Next</a><?php endif; ?>
      </nav>
    <?php endif; ?>
    <?php if (!$finished): ?>
    <div class="import-options-card system-confirm" id="import-confirm" data-step-run="import"><div class="operations-panel-heading"><div><h2>3. Confirm the database import</h2><p class="meta">Publishing immediately, renaming duplicates, importing remote media, or forcing a large batch changes what is written. Review each choice before continuing. A large import runs in steps of about ten seconds; each item is written once, even when a step stops part way.</p></div><span class="operation-risk-label is-sensitive">Writes database</span></div>
      <form method="post" class="settings-form import-confirm-form" data-step-form>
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
            <input type="hidden" name="range_start" value="<?= (int)$nextStart ?>">
            <input type="hidden" name="batch_size" value="0">
            <input type="hidden" name="media_policy" value="remote">
            <div class="settings-field import-note-field">
              <span>Bluesky CAR import</span>
              <small>Bluesky exports are CAR files. Bonumark imports Bluesky text, timestamps, hashtags, and links from the CAR file. Media import is not available from Bluesky CAR exports at this time.</small>
            </div>
          <?php else: ?>
            <label class="settings-field">
              <span>Start item</span>
              <input type="number" name="range_start" value="<?= (int)$nextStart ?>" min="1" max="<?= max(1, $totalItems) ?>">
              <small>This advances after each step. Items already imported are never imported again, so starting earlier only retries items that were not imported.</small>
            </label>
            <label class="settings-field">
              <span>Batch size</span>
              <input type="number" name="batch_size" value="<?= (int)$defaultBatchSize ?>" min="0" max="<?= max(0, $totalItems) ?>">
              <small>Use 0 to import all remaining prepared items, about ten seconds at a time.</small>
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
                <small>When media is detected, importing it into Media is selected by default. WordPress remote images are downloaded safely. Twitter/X archive photos and videos are read from the archive as each post is written.</small>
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
        <?php
        // The status line also shows the progress while assets/admin-steps.js runs the steps.
        $stepStatus = '';
        if ($restoreInProgress) {
            $stepStatus = 'Media library: ' . (int)$restoreState['media_next'] . ' of ' . (int)($restoreState['media_total'] ?? 0) . ' file(s) restored. Continue Import restores the rest, about ten seconds at a time, then imports the posts.';
        } elseif ($revisionsPending && $itemsWritten) {
            $stepStatus = 'Every prepared item is processed. ' . bms_import_revision_progress_text($restoreState + ['revisions_total' => (int)($details['revisions']['count'] ?? 0)]) . ' Continue Import restores the rest of the revisions, about ten seconds at a time.';
        } elseif ($restoreStarted && $processedTotal === 0 && (int)($restoreState['media_total'] ?? 0) > 0) {
            $stepStatus = 'Media library restored. Continue Import imports the posts.';
        }
        ?>
        <p class="meta" role="status" data-step-status><?= htmlspecialchars($stepStatus, ENT_QUOTES, 'UTF-8') ?></p>
        <?= bms_admin_step_error_notice() ?>
        <button type="submit" data-step-continue><?= htmlspecialchars($buttonLabel, ENT_QUOTES, 'UTF-8') ?></button>
      </form>
      <?php // Pause stays outside the form, so the form's only button confirms the import. ?>
      <button type="button" class="secondary-button" data-step-pause hidden>Pause</button>
    </div>
    <?php endif; ?>

  </section>
<?php endif; ?>

<details class="system-section import-format-panel"><summary>Supported formats and limitations</summary>
  <div class="operations-panel-heading"><div><h2>Import formats</h2><p class="meta">Use archives you created, exported, or trust. Unsupported executable files are not accepted.</p></div><span class="operation-risk-label">Reference</span></div>
  <p class="meta">The Bonumark importer accepts Bonumark Stream export ZIP files created by System > Export, including an export that was unzipped and zipped again inside one folder. It restores Stream Posts and Pages from <code>markdown/posts</code> and <code>markdown/pages</code> with their slugs, statuses, dates and publication times, descriptions, tags, SEO title and robots setting, link previews, locations, galleries, and pin state. From a Full export it restores every media library file, including files no post uses, at its original path with its original file name, description, and caption. Use detected status and Preserve imported dates are preselected for a Bonumark export, so published, draft, and scheduled states and their dates are kept; a scheduled post whose time is missing or has passed imports as a draft. Other formats import as drafts unless you choose otherwise.</p>
  <p class="meta">Import is content-only, not a restore from backup. Comments, commenter accounts, settings, analytics, Profiles, and the Local Places directory are not restored, and the database SQL in an export is never executed. Use server backups of the database and site files for full recovery.</p>
  <p class="meta">Before you confirm, the preview checks each item against what Bonumark Stream stores: titles up to 255 characters, slugs and tags up to 190, and descriptions up to 64 KB. An item that does not fit is named with the reason and skipped, and the rest are imported.</p>
  <p class="meta">The WordPress importer accepts standard WordPress export XML files from Tools > Export in WordPress. It imports posts only, skips pages, attachments, revisions, menu items, trashed posts, and auto-drafts, converts common HTML into Markdown-style content, preserves WordPress categories and tags as Bonumark Stream tags, and can optionally import remote WordPress images into Bonumark Stream Media during confirmed import. Large exports do not need to be split; every post in the export is prepared, and the preview shows them 50 at a time.</p>
  <p class="meta">The Twitter/X importer accepts downloaded archive ZIP files. It looks for tweet data files such as <code>data/tweets.js</code>, imports authored posts and your own threads, leaves out retweets, replies to other people, and unsupported account data, preserves original dates, converts tweet text into Markdown-style content, turns hashtags into tags, and copies the archive&#39;s photos and videos into Media as each post is written. Every authored post is prepared, and the preview shows them 50 at a time.</p>
  <p class="meta">The Bluesky importer treats AT Protocol repository <code>.car</code> files as the primary export format. It reads <code>app.bsky.feed.post</code> records, keeps your own threads, leaves out replies to other people and repost records, preserves original dates, converts post text into Markdown-style content, turns hashtags into tags, and preserves links found in post text or external link cards. Large Bluesky archives do not need to be split. Bluesky CAR exports currently import text, timestamps, hashtags, and links only. Media import is not available from Bluesky CAR exports at this time.</p>
  <p class="meta">The JSON importer accepts an array of posts or an object containing <code>posts</code>, <code>items</code>, <code>entries</code>, <code>data</code>, or <code>records</code>. Common fields like <code>title</code>, <code>slug</code>, <code>body</code>, <code>content</code>, <code>text</code>, <code>date</code>, <code>created_at</code>, <code>status</code>, and <code>tags</code> are normalized.</p>
</details>
</div>
<script src="<?= htmlspecialchars(bms_admin_asset_url('assets/admin-steps.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php bms_admin_footer(); ?>
