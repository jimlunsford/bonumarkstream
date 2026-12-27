<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';

/** Submission receipts are session UI state, never a second content store. */
function bms_composer_request_key(): string
{
    $key = bin2hex(random_bytes(16));
    $_SESSION['bms_composer_requests'][$key] = ['state' => 'ready', 'user_id' => bms_current_user_id(), 'created' => time()];
    // Bound old ready/completed forms. An uncertain request remains blocked.
    foreach ($_SESSION['bms_composer_requests'] as $id => $entry) {
        if (($entry['state'] ?? '') !== 'working' && (int)($entry['created'] ?? 0) < time() - 86400) {
            unset($_SESSION['bms_composer_requests'][$id]);
        }
    }
    return $key;
}

/**
 * What the owner wrote and attached in a composer, so that a form sent twice
 * is told from another text under the same key. What the page fills in by
 * itself, such as a link card, is no part of it.
 */
function bms_composer_sent(array $input, array $files): string
{
    $written = [];
    foreach (['stream_body', 'stream_title', 'stream_slug', 'stream_description', 'stream_seo_title', 'location_place_id', 'activitypub_reply_object_uri'] as $field) {
        $written[] = is_string($input[$field] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input[$field])) : '';
    }
    $attached = array_map(static fn(array $file): array => [$file['name'] ?? '', $file['size'] ?? 0], array_filter($files, 'is_array'));
    return hash('sha256', (string)json_encode([$written, $attached], JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Where the save $key names led when it is done already, or null to save now.
 * A completed key answers only for what it saved ($sent, bms_composer_sent()):
 * another text under it is kept, and saved when it is sent again.
 */
function bms_composer_begin_request(string $key, string $sent = ''): ?string
{
    $entry = $_SESSION['bms_composer_requests'][$key] ?? null;
    if (!is_array($entry) || ($entry['user_id'] ?? null) !== bms_current_user_id()) {
        throw new InvalidArgumentException('This composer has expired. Copy your text, reload the page, and try again.');
    }
    if (($entry['state'] ?? '') === 'complete') {
        if ($sent === '' || !isset($entry['sent']) || $entry['sent'] === $sent) {
            return (string)$entry['return_to'];
        }
        $_SESSION['bms_composer_requests'][$key] = ['state' => 'ready', 'user_id' => bms_current_user_id(), 'created' => time()];
        throw new InvalidArgumentException('Another text was already saved from this form, and this one was not. It is still here. Send it again to save it too.');
    }
    if (($entry['state'] ?? '') !== 'ready') {
        throw new InvalidArgumentException('The previous save could not be confirmed. Check your Stream and Drafts before starting another post. Your text is still here.');
    }
    $_SESSION['bms_composer_requests'][$key]['state'] = 'working';
    $_SESSION['bms_composer_requests'][$key]['sent'] = $sent;
    // Persist the guard before a database write. A worker failure must not enable a blind retry.
    if (session_status() === PHP_SESSION_ACTIVE) {
        if (!session_write_close()) {
            throw new RuntimeException('The save guard could not be stored. Your post has not been submitted.');
        }
        bms_start_secure_session();
    }
    return null;
}

function bms_composer_complete_request(string $key, string $returnTo): void
{
    $_SESSION['bms_composer_requests'][$key]['state'] = 'complete';
    $_SESSION['bms_composer_requests'][$key]['return_to'] = $returnTo;
    bms_composer_store_recoveries(array_filter(bms_composer_recoveries(), static fn(array $kept): bool => ($kept['composer_request_key'] ?? '') !== $key));
}

function bms_composer_preserve_request(string $key, array $input, bool $safeToRetry): void
{
    if ($safeToRetry && isset($_SESSION['bms_composer_requests'][$key])) {
        $_SESSION['bms_composer_requests'][$key]['state'] = 'ready';
    }
    $fields = ['stream_body', 'stream_title', 'stream_slug', 'stream_description', 'stream_seo_title',
        'stream_robots', 'stream_scheduled_at', 'stream_submit_action', 'stream_schedule_enabled',
        'activitypub_reply_object_uri', 'location_place_id', 'location_display_mode',
        'link_preview_enabled', 'link_preview_url', 'link_preview_title', 'link_preview_description',
        'link_preview_image', 'link_preview_site_name', 'return_to'];
    $recovery = ['composer_request_key' => $key, 'user_id' => bms_current_user_id()];
    foreach ($fields as $field) {
        if (isset($input[$field]) && is_string($input[$field]) && strlen($input[$field]) <= 2 * 1024 * 1024) {
            $recovery[$field] = $input[$field];
        }
    }
    // A text refused again keeps its place; a new one waits after the others.
    $kept = bms_composer_recoveries();
    $place = array_search($key, array_column($kept, 'composer_request_key'), true);
    if ($place === false) {
        $kept[] = $recovery;
    } else {
        $kept[$place] = $recovery;
    }
    bms_composer_store_recoveries(array_slice($kept, -10));
    // With another text kept for the same composer, one whose save was never
    // confirmed doesn't hold that composer for good (bms_composer_recovery()).
    $here = bms_composer_recoveries_here((string)($recovery['return_to'] ?? ''), (string)($recovery['activitypub_reply_object_uri'] ?? ''));
    foreach (count($here) > 1 ? $here : [] as $other) {
        if (isset($_SESSION['bms_composer_requests'][$other['composer_request_key'] ?? ''])) {
            $_SESSION['bms_composer_requests'][$other['composer_request_key']]['followed'] = true;
        }
    }
}

/** The texts that were not posted, the oldest first. A session from an earlier version holds one, not a list. */
function bms_composer_recoveries(): array
{
    $kept = $_SESSION['bms_composer_recovery'] ?? [];
    $kept = is_array($kept) ? $kept : [];
    return isset($kept['composer_request_key']) ? [$kept] : array_values(array_filter($kept, 'is_array'));
}

function bms_composer_store_recoveries(array $recoveries): void
{
    unset($_SESSION['bms_composer_recovery']);
    if ($recoveries !== []) {
        $_SESSION['bms_composer_recovery'] = array_values($recoveries);
    }
}

/** The kept text goes by the new key, so that posting it clears it. */
function bms_composer_rekey_recovery(string $old, string $new): void
{
    bms_composer_store_recoveries(array_map(static fn(array $kept): array => ($kept['composer_request_key'] ?? '') === $old ? ['composer_request_key' => $new] + $kept : $kept, bms_composer_recoveries()));
}

/** The texts kept for this composer, the oldest first. */
function bms_composer_recoveries_here(string $returnTo, string $replyUri): array
{
    return array_values(array_filter(bms_composer_recoveries(), static fn(array $kept): bool => ($kept['user_id'] ?? null) === bms_current_user_id()
        && ($kept['return_to'] ?? '') === $returnTo
        && ($kept['activitypub_reply_object_uri'] ?? '') === $replyUri));
}

/** Whether the save of the kept text $kept was never confirmed, so that it can't be sent again. */
function bms_composer_unconfirmed(array $kept): bool
{
    return ($_SESSION['bms_composer_requests'][(string)($kept['composer_request_key'] ?? '')]['state'] ?? '') === 'working';
}

/**
 * The oldest text of this composer's that was not posted, or, when each was
 * blank, what the oldest held beside it. One whose save was never confirmed
 * comes after those that can be sent. Where it was kept beside another, it is
 * shown once and then forgotten, unless the page doesn't go out
 * (bms_put_back_notices()): it would hold the composer, and what waits for
 * it, for good.
 */
function bms_composer_recovery(string $returnTo, string $replyUri): array
{
    $here = bms_composer_recoveries_here($returnTo, $replyUri);
    $written = array_values(array_filter($here, static fn(array $kept): bool => trim((string)($kept['stream_body'] ?? '')) !== ''));
    $sendable = array_values(array_filter($written, static fn(array $kept): bool => !bms_composer_unconfirmed($kept)));
    $shown = $sendable[0] ?? $written[0] ?? $here[0] ?? [];
    $key = (string)($shown['composer_request_key'] ?? '');
    if ($shown !== [] && bms_composer_unconfirmed($shown) && !empty($_SESSION['bms_composer_requests'][$key]['followed'])) {
        $GLOBALS['bms_taken_notices']['bms_composer_recovery'][] = $shown;
        bms_composer_store_recoveries(array_filter(bms_composer_recoveries(), static fn(array $kept): bool => ($kept['composer_request_key'] ?? '') !== $key));
    }
    return $shown;
}

function bms_composer_response(bool $ok, string $returnTo, string $message = '', int $status = 422): never
{
    if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code($ok ? 200 : $status);
        bms_json_headers('no-store', false, 'UTF-8');
        echo json_encode(['ok' => $ok, 'redirect' => $ok ? $returnTo : null, 'message' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if ($message !== '') {
        bms_flash($message, $ok ? 'success' : 'error');
    }
    bms_redirect($returnTo);
}
