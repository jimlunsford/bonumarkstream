<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';

bms_json_headers('no-store, no-cache, must-revalidate, max-age=0', true);

function bms_stream_quick_edit_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if (!bms_is_logged_in()) {
    bms_stream_quick_edit_json(['ok' => false, 'message' => 'Your session expired. Sign in again before saving.'], 401);
}

bms_refuse_page_of_another_account();

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bms_stream_quick_edit_json(['ok' => false, 'message' => 'POST required.'], 405);
}

try {
    bms_verify_csrf();

    // Checked before the post is looked up, so a refused request gets the
    // same answer whether the post exists or not.
    if (!bms_current_user_can('edit_content')) {
        bms_stream_quick_edit_json(['ok' => false, 'message' => 'You do not have permission to edit this post.'], 403);
    }

    // The card's form names the post by its id (Work 65F); a card from a
    // page opened before names it by its file.
    $postId = bms_request_content_id($_POST, 'post_id');
    $file = basename((string)($_POST['file'] ?? ''));
    if ($postId < 1 && $file === '') {
        bms_stream_quick_edit_json(['ok' => false, 'message' => 'Stream post was not identified.'], 400);
    }

    $page = bms_admin_request_content($postId, ['published'], 'published', $file);
    if (!$page || (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') !== 'stream') {
        bms_stream_quick_edit_json(['ok' => false, 'message' => 'Stream post was not found.'], 404);
    }

    $expectedHash = strtolower(trim((string)($_POST['content_hash'] ?? '')));
    $currentHash = hash('sha256', (string)($page['raw'] ?? bms_database_content_raw($page)));
    if ($expectedHash !== '' && !hash_equals($currentHash, $expectedHash)) {
        bms_stream_quick_edit_json([
            'ok' => false,
            'message' => 'This post changed after the page loaded, so your edit was not saved. Copy it before you reload the page.',
        ], 409);
    }

    $body = str_replace(["\r\n", "\r"], "\n", (string)($_POST['body'] ?? ''));
    $body = trim($body);
    if (strlen($body) > 1024 * 1024 * 2) {
        bms_stream_quick_edit_json(['ok' => false, 'message' => 'Stream post text is too large. Keep it under 2 MB.'], 422);
    }

    $hasMedia = trim((string)($page['featured_media'] ?? '')) !== ''
        || count(bms_normalize_media_gallery($page['media_gallery'] ?? [], (string)($page['featured_media'] ?? ''))) > 0;
    // A card that goes with its link in this save doesn't count.
    $hasLinkPreview = trim((string)($page['link_preview_url'] ?? '')) !== '' && bms_link_preview_stays($page, $body);
    $hasLocation = trim((string)($page['location_name'] ?? '')) !== '';
    if ($body === '' && !$hasMedia && !$hasLinkPreview && !$hasLocation) {
        bms_stream_quick_edit_json(['ok' => false, 'message' => 'A Stream Post cannot be completely empty.'], 422);
    }

    // The edit goes over the post as its held row has it: one that another
    // action changed after the page loaded, or moved out of the Stream, is
    // not written.
    $original = $page;
    $page = bms_change_held_post($page, static function (array $held) use ($body, $expectedHash): array {
        if ($expectedHash !== '' && !hash_equals(hash('sha256', (string)$held['raw']), $expectedHash)) {
            throw new BmsStreamPostChanged('This post changed after the page loaded, so your edit was not saved. Copy it before you reload the page.');
        }
        return bms_stream_quick_edit_post($held, $body);
    });
    // So Force re-import finds no file that is older than the post.
    bms_settle_markdown_folder_files([$original]);

    $newHash = hash('sha256', (string)($page['raw'] ?? bms_database_content_raw($page)));
    bms_stream_quick_edit_json([
        'ok' => true,
        'message' => 'Post updated.',
        'body' => (string)($page['body'] ?? $body),
        'body_html' => trim((string)($page['body'] ?? $body)) !== '' ? (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html((string)($page['body'] ?? $body))) : '',
        'link_preview' => trim((string)($page['link_preview_url'] ?? '')) !== '',
        'content_hash' => $newHash,
    ]);
} catch (Throwable $e) {
    bms_log_admin_exception('stream-quick-edit', $e);
    bms_stream_quick_edit_json(['ok' => false, 'message' => bms_admin_exception_message($e, 'Quick edit could not be saved. Please try again.')], $e instanceof BmsStreamPostChanged ? 409 : 500);
}
