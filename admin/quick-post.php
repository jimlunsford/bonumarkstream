<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/media.php';
require_once __DIR__ . '/../_bonumark_stream/app/link-preview.php';
require_once __DIR__ . '/../_bonumark_stream/app/scheduler.php';
require_once __DIR__ . '/../_bonumark_stream/app/places.php';
require_once __DIR__ . '/../_bonumark_stream/app/composer.php';
bms_require_login();
bms_require_capability('edit_content');

$returnTo = bms_stream_safe_return_url((string)($_POST['return_to'] ?? ($_SERVER['HTTP_REFERER'] ?? bms_url_path())));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bms_redirect($returnTo);
}

// PHP drops all of a request that is larger than it takes, the form token too.
if (bms_composer_request_too_large()) {
    bms_composer_response(false, $returnTo, 'The attached files are too large together. This site takes ' . bms_format_bytes(bms_composer_upload_limit(), 'tenths') . ' in one post. Nothing was posted. Remove one or more, or post them separately.', 413);
}

bms_verify_csrf();

// Discard, beside a text the composer brought back: that text is forgotten,
// and what waits behind it comes next.
$discard = bms_request_text($_POST, 'composer_discard');
if ($discard !== '') {
    try {
        $discarded = bms_composer_discard($discard, bms_composer_page($_POST));
        if ($discarded === null) {
            bms_flash('That text was changed in another tab or browser since, so it was not discarded. It stands here as it is now.', 'info');
        } else {
            bms_flash($discarded ? 'The text was discarded.' : 'There was nothing left to discard: that text was posted or discarded already.', $discarded ? 'success' : 'info');
        }
    } catch (Throwable $e) {
        bms_log_admin_exception('quick-post', $e);
        bms_admin_flash_exception($e, 'The text could not be discarded. It is still kept. Try again in a moment.');
    }
    bms_composer_response(true, $returnTo);
}

// The composer's script asks whether the words of a text were saved, whose
// answer never came, before it brings them back.
if (isset($_POST['composer_saved'])) {
    bms_json_headers('no-store', false, 'UTF-8');
    echo json_encode(['ok' => true, 'saved' => bms_composer_was_saved(bms_request_text($_POST, 'composer_saved'), bms_composer_words($_POST))]);
    exit;
}

$hiddenSubmitAction = strtolower(trim((string)($_POST['stream_submit_action'] ?? 'publish')));
$buttonSubmitAction = strtolower(trim((string)($_POST['stream_submit_action_button'] ?? '')));
$submitAction = $hiddenSubmitAction === 'schedule' ? 'schedule' : ($buttonSubmitAction !== '' ? $buttonSubmitAction : $hiddenSubmitAction);
if (!in_array($submitAction, ['publish', 'schedule', 'draft', 'continue'], true)) {
    $submitAction = 'publish';
}
if (in_array($submitAction, ['publish', 'schedule'], true)) {
    bms_require_capability('publish_content');
}

$targetStatus = $submitAction === 'schedule' ? 'scheduled' : (in_array($submitAction, ['draft', 'continue'], true) ? 'draft' : 'published');
$targetSection = $targetStatus === 'scheduled' ? 'scheduled' : ($targetStatus === 'draft' ? 'drafts' : 'published');
$replyObjectUri = trim((string)($_POST['activitypub_reply_object_uri'] ?? ''));
$featuredMedia = '';
$mediaGallery = [];
$uploadedMedia = [];
$requestKey = bms_request_text($_POST, 'composer_request_key');
$sent = bms_composer_sent($_POST, $_FILES);
$words = bms_composer_words($_POST);
$requestStarted = false;
$transactionStarted = false;
$commitAttempted = false;

try {
    $previousResult = bms_composer_begin_request($requestKey, $sent, $words, bms_composer_page($_POST), $_POST);
    if ($previousResult !== null) {
        if ($previousResult['elsewhere'] && str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
            // The composer's script goes on to where that save led, which says so.
            bms_flash('This text was saved already, from another tab or browser.', 'info');
        }
        bms_composer_response(true, $previousResult['to'], $previousResult['elsewhere'] ? 'This text was saved already, from another tab or browser.' : 'This submission was already saved.');
    }
    $requestStarted = true;
    // A line break is one character, as the composer's box counts it. The
    // browser sends it as two.
    foreach (['stream_body', 'stream_description'] as $field) {
        $_POST[$field] = str_replace(["\r\n", "\r"], "\n", bms_request_text($_POST, $field));
    }
    $body = trim((string)($_POST['stream_body'] ?? ''));
    $bodyLength = bms_text_length($body);
    if ($bodyLength > 5000) {
        throw new InvalidArgumentException('Stream post is too long. Keep it under 5,000 characters.');
    }

    $advancedFields = [
        'stream_title' => [180, 'Internal title'],
        'stream_slug' => [180, 'Slug'],
        'stream_description' => [300, 'Meta description'],
        'stream_seo_title' => [180, 'Search title'],
    ];
    foreach ($advancedFields as $field => [$limit, $label]) {
        $value = trim((string)($_POST[$field] ?? ''));
        $length = bms_text_length($value);
        if ($length > $limit) {
            throw new InvalidArgumentException($label . ' is too long. Keep it under ' . $limit . ' characters.');
        }
    }
    $robots = trim((string)($_POST['stream_robots'] ?? ''));
    if (!in_array($robots, ['', 'index,follow', 'noindex,follow'], true)) {
        $robots = '';
    }


    if (preg_match('//u', $body) !== 1) { throw new InvalidArgumentException('Post text must be valid UTF-8.'); }
    $locationFields = bms_place_request_fields();
    $uploadField = $_FILES['stream_media'] ?? ($_FILES['stream_image'] ?? null);
    $files = bms_media_upload_files($uploadField);
    if (count($files) > 4) {
        throw new RuntimeException('Attach no more than four photos to one stream post.');
    }

    $validatedFiles = [];
    foreach ($files as $file) {
        $error = (int)($file['error'] ?? UPLOAD_ERR_OK);
        if ($error === UPLOAD_ERR_INI_SIZE || $error === UPLOAD_ERR_FORM_SIZE) {
            throw new RuntimeException('One of the selected media files is too large for this server or the configured upload limit.');
        }
        $validatedFiles[] = bms_media_validate_upload($file, true);
    }
    if (count($validatedFiles) > 1) {
        foreach ($validatedFiles as $valid) {
            if (!str_starts_with((string)($valid['mime'] ?? ''), 'image/')) {
                throw new RuntimeException('Multiple attachments must all be image files. Audio, video, and documents remain single attachments.');
            }
        }
    }

    bms_db()->beginTransaction();
    $transactionStarted = true;
    foreach ($files as $file) {
        $media = bms_media_upload($file, '', '', ['image_only' => count($files) > 1]);
        $uploadedMedia[] = $media;
        $publicPath = trim((string)($media['public_path'] ?? ''));
        if ($publicPath !== '') {
            $mediaGallery[] = $publicPath;
        }
    }
    $mediaGallery = bms_normalize_media_gallery($mediaGallery);
    $featuredMedia = $mediaGallery ? (string)$mediaGallery[0] : '';

    if ($body === '' && $featuredMedia === '' && empty($locationFields['location_place_id'])) {
        throw new RuntimeException('Write something, attach media, or add a location before saving.');
    }

    $now = date('Y-m-d H:i:s');
    $scheduledAtUtc = null;
    if ($targetStatus === 'scheduled') {
        $scheduledAtUtc = bms_scheduled_input_to_utc((string)($_POST['stream_scheduled_at'] ?? ''));
        if ($scheduledAtUtc === null) {
            throw new RuntimeException('Choose a future scheduled publish time.');
        }
    }

    $fields = [
        'title' => trim((string)($_POST['stream_title'] ?? '')),
        'slug' => trim((string)($_POST['stream_slug'] ?? '')),
        'status' => $targetStatus,
        'content_type' => 'stream',
        'date' => date('Y-m-d'),
        'description' => trim((string)($_POST['stream_description'] ?? '')),
        'category' => 'Stream',
        'tags' => [],
        'featured_media' => $featuredMedia,
        'media_gallery' => $mediaGallery,
        'stream_created_at' => $now,
        'scheduled_at' => $scheduledAtUtc ?? '',
        'seo_title' => trim((string)($_POST['stream_seo_title'] ?? '')),
        'robots' => $robots,
    ];
    $fields = array_merge($fields, bms_link_preview_front_matter_fields(bms_link_preview_payload_from_request()));
    $fields = array_merge($fields, $locationFields);
    $slugProblem = bms_stream_typed_slug_problem($fields['slug']);
    if ($slugProblem !== '') {
        throw new RuntimeException($slugProblem);
    }
    $fields = bms_stream_prepare_metadata_fields($fields, $body);

    $raw = bms_build_markdown_document($fields, $body);
    $page = bms_parse_markdown_string($raw);
    $slug = bms_slugify((string)($page['slug'] ?? ''));

    foreach (['draft', 'published', 'scheduled'] as $existingStatus) {
        if (bms_find_database_content_by_slug_status($slug, $existingStatus, 'stream')) {
            throw new RuntimeException('Another stream post already uses this slug. Change the Advanced slug or edit the existing post.');
        }
    }

    $filename = $slug . '.md';
    if ($replyObjectUri !== '') {
        bms_activitypub_save_owner_reply_post($page, $targetSection, $filename, bms_current_user_id(), $replyObjectUri);
    } elseif ($targetStatus === 'scheduled') {
        bms_schedule_post_page($page, 'scheduled', $filename, bms_current_user_id(), (string)$scheduledAtUtc);
    } else {
        bms_sync_stream_metadata($page, $targetSection, $filename, bms_current_user_id());
    }

    $successReturn = $returnTo;
    if ($submitAction === 'continue') {
        // The full editor addresses the new draft by its id (Work 65F).
        $createdDraft = bms_find_database_content_by_markdown_path('drafts', $filename);
        $successReturn = $createdDraft ? bms_admin_content_edit_url($createdDraft) : bms_admin_url('edit.php?type=draft&file=' . rawurlencode($filename));
    }
    // A text the composer kept goes with the post that is made of it.
    bms_composer_settle_request($requestKey, $sent, $words, $successReturn, bms_composer_page($_POST)['page']);
    $commitAttempted = true;
    bms_db()->commit();
    $transactionStarted = false;
    bms_composer_complete_request($requestKey, $successReturn);

    if ($submitAction === 'continue') {
        bms_flash(($replyObjectUri !== '' ? 'Reply draft created.' : 'Draft created.') . ' Continue in the full editor for formatting, media-library insertion, preview, revisions, or longer writing.', 'success');
        bms_composer_response(true, $successReturn);
    }

    if ($targetStatus === 'scheduled') {
        bms_flash(($replyObjectUri !== '' ? 'Reply' : 'Stream post') . ' scheduled for ' . bms_format_scheduled_datetime((string)$scheduledAtUtc) . '.', 'success');
    } elseif ($targetStatus === 'draft') {
        bms_flash(($replyObjectUri !== '' ? 'Reply draft saved.' : 'Draft saved.') . ' Open Drafts in Admin when you are ready to continue editing or publish it.', 'success');
    } elseif (count($mediaGallery) > 1 && $body === '') {
        bms_flash(count($mediaGallery) . ' photos posted to the stream.', 'success');
    } else {
        bms_flash($replyObjectUri !== '' ? 'Reply posted.' : ($featuredMedia !== '' && $body === '' ? 'Media posted to the stream.' : 'Posted to the stream.'), 'success');
    }
} catch (Throwable $e) {
    $rolledBack = $transactionStarted && bms_composer_roll_back();
    $safeToRetry = $requestStarted && (!$commitAttempted || $rolledBack);
    // Words that were saved or discarded elsewhere don't come back: the page
    // that has them keeps them. Others are kept, under the key they go by now.
    $requestKey = $e instanceof BmsComposerTextGone ? $e->key : $requestKey;
    $kept = session_status() === PHP_SESSION_ACTIVE && !($e instanceof BmsComposerTextGone && $e->unchanged)
        && bms_composer_preserve_request($requestKey, $_POST, $safeToRetry);
    foreach (array_reverse($uploadedMedia) as $uploadedItem) {
        if ($safeToRetry) {
            bms_media_discard_new_upload($uploadedItem);
        }
    }
    bms_log_admin_exception('quick-post', $e);

    $message = bms_admin_exception_message($e, '');
    if (!$safeToRetry && $requestStarted) {
        $message = 'The save result could not be confirmed. Check your Stream and Drafts before starting another post. Your text is preserved.';
    }
    // Without its session this site can't keep the text: the answer says
    // nothing of it, and the composer's script keeps it in the browser.
    $here = session_status() === PHP_SESSION_ACTIVE;
    bms_composer_response(false, $returnTo, $message !== '' ? $message : 'The post could not be saved. Your text is preserved. Please try again.', $here ? 422 : 503, $here ? $requestKey : '', $kept);
}

bms_composer_response(true, $returnTo);
