<?php
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';

/** Submission receipts are session UI state, never a second content store. */
function bms_composer_request_key(): string
{
    $key = bin2hex(random_bytes(16));
    $_SESSION['bms_composer_requests'][$key] = ['state' => 'ready', 'user_id' => bms_current_user_id(), 'created' => time()];
    // A form that nothing was saved from is forgotten after a day, unless a
    // kept text goes by its key. What a form saved is known for as long as
    // the session lasts, the newest 100 of them, so that the same form sent
    // again days later isn't saved again. An uncertain request remains blocked.
    $kept = array_column(bms_composer_recoveries(), 'composer_request_key');
    $complete = [];
    foreach ($_SESSION['bms_composer_requests'] as $id => $entry) {
        $state = $entry['state'] ?? '';
        if ($state === 'complete') {
            $complete[] = $id;
        } elseif ($state !== 'working' && (int)($entry['created'] ?? 0) < time() - 86400 && !in_array($id, $kept, true)) {
            unset($_SESSION['bms_composer_requests'][$id]);
        }
    }
    foreach (array_slice($complete, 0, -100) as $id) {
        unset($_SESSION['bms_composer_requests'][$id]);
    }
    return $key;
}

/** The largest request PHP takes, in bytes (post_max_size), or 0 without a limit. */
function bms_composer_upload_limit(): int
{
    return max(0, (int)bms_php_ini_bytes(trim((string)ini_get('post_max_size'))));
}

/** Whether PHP dropped this request's fields and files because it was larger than that. */
function bms_composer_request_too_large(): bool
{
    $limit = bms_composer_upload_limit();
    return $_POST === [] && $_FILES === [] && $limit > 0 && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > $limit;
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
        // The session goes on, or the save stops: without it the post would
        // have no author, and its save could not be noted.
        for ($try = 0; $try < 3 && session_status() !== PHP_SESSION_ACTIVE; $try++) {
            usleep($try * 100000);
            bms_start_secure_session();
        }
        if (session_status() !== PHP_SESSION_ACTIVE || ($_SESSION['bms_composer_requests'][$key]['state'] ?? '') !== 'working' || bms_current_user_id() !== $entry['user_id']) {
            throw new RuntimeException('Your sign-in could not be read again. Your post has not been submitted.');
        }
    }
    return null;
}

function bms_composer_complete_request(string $key, string $returnTo): void
{
    $entry = ['state' => 'complete', 'return_to' => $returnTo] + (array)($_SESSION['bms_composer_requests'][$key] ?? []);
    // The last one saved is the last one forgotten (bms_composer_request_key()).
    unset($_SESSION['bms_composer_requests'][$key]);
    $_SESSION['bms_composer_requests'][$key] = $entry;
    bms_composer_discard($key);
}

/** Forget the text kept under $key, and only that one. False when none is, as after it was posted. */
function bms_composer_discard(string $key): bool
{
    $kept = bms_composer_recoveries();
    $left = array_filter($kept, static fn(array $text): bool => ($text['composer_request_key'] ?? '') !== $key);
    bms_composer_store_recoveries($left);
    return count($left) < count($kept);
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
    // A text refused again keeps its place, and what it says of the share it
    // came from; a new one waits after the others. One of this composer's
    // whose save was never confirmed, which may be posted and can't be sent
    // again, gives way to a new one, so that it doesn't hold the composer.
    $kept = bms_composer_recoveries();
    $place = array_search($key, array_column($kept, 'composer_request_key'), true);
    if ($place === false) {
        $kept = array_values(array_filter($kept, static fn(array $other): bool => !bms_composer_unconfirmed($other)
            || !bms_composer_text_is_of($other, (string)($recovery['return_to'] ?? ''), (string)($recovery['activitypub_reply_object_uri'] ?? ''))));
        $kept[] = $recovery;
    } else {
        $kept[$place] = $recovery + array_intersect_key($kept[$place], ['share' => 1]);
    }
    bms_composer_store_recoveries($kept);
}

/**
 * Keep the share that the composer at $returnTo is about to show, as a text
 * that wasn't posted is kept: it comes back in the Stream's composers until
 * it is posted or discarded, and posting it in two of them posts it once.
 * $recovery is what a refused Post without words left in that composer, or
 * []; it takes the words in. The kept text is returned. When the page isn't
 * shown, the share waits again and nothing is kept (bms_put_back_notices()).
 */
function bms_composer_keep_share(string $body, bool $sentSignedOut, string $returnTo, array $recovery): array
{
    $GLOBALS['bms_texts_before_share'] = bms_composer_recoveries();
    $key = (string)($recovery['composer_request_key'] ?? '');
    $share = ['stream_body' => $body, 'share' => ['sent_signed_out' => $sentSignedOut]] + $recovery
        + ['composer_request_key' => $key !== '' ? $key : bms_composer_request_key(), 'user_id' => bms_current_user_id(), 'return_to' => $returnTo];
    $kept = array_filter(bms_composer_recoveries(), static fn(array $text): bool => ($text['composer_request_key'] ?? '') !== $share['composer_request_key']);
    bms_composer_store_recoveries([...$kept, $share]);
    return $share;
}

/** Whether a share with the words $body, which the composer keeps already as it was shared, needs no other place. */
function bms_composer_keeps_share(string $body, bool $sentSignedOut): bool
{
    $kept = bms_composer_recoveries();
    foreach ($kept as $place => $text) {
        if (isset($text['share']) && ($text['stream_body'] ?? '') === $body && ($text['user_id'] ?? null) === bms_current_user_id() && !bms_composer_unconfirmed($text)) {
            $kept[$place]['share']['sent_signed_out'] = $sentSignedOut || !empty($text['share']['sent_signed_out']);
            bms_composer_store_recoveries($kept);
            return true;
        }
    }
    return false;
}

/** The texts that were not posted, the oldest first. A session from an earlier version holds one, not a list. */
function bms_composer_recoveries(): array
{
    $kept = $_SESSION['bms_composer_recovery'] ?? [];
    $kept = is_array($kept) ? $kept : [];
    return isset($kept['composer_request_key']) ? [$kept] : array_values(array_filter($kept, 'is_array'));
}

/** Keep the texts $recoveries, the oldest first: the newest ten that weren't posted, and beside them the newest ten shares. */
function bms_composer_store_recoveries(array $recoveries): void
{
    $left = [10, 10];
    $recoveries = array_reverse(array_filter(array_reverse($recoveries), static function (array $text) use (&$left): bool {
        return $left[isset($text['share']) ? 1 : 0]-- > 0;
    }));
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

/** Whether the kept text $kept is of the composer at $returnTo. One that was shared is of each of the Stream's, and of no reply's. */
function bms_composer_text_is_of(array $kept, string $returnTo, string $replyUri): bool
{
    return ($kept['user_id'] ?? null) === bms_current_user_id()
        && ($kept['activitypub_reply_object_uri'] ?? '') === $replyUri
        && (($kept['return_to'] ?? '') === $returnTo || ($replyUri === '' && isset($kept['share'])));
}

/** The place the kept text $kept is to be posted with, as a post holds one, or [] when it has none, or the place is no longer there. */
function bms_composer_kept_place(array $kept): array
{
    require_once __DIR__ . '/places.php';
    $place = bms_place_get((int)($kept['location_place_id'] ?? 0));
    return $place !== null ? bms_place_snapshot_fields($place, (string)($kept['location_display_mode'] ?? '')) : [];
}

/** The texts kept for this composer, the oldest first. */
function bms_composer_recoveries_here(string $returnTo, string $replyUri): array
{
    return array_values(array_filter(bms_composer_recoveries(), static fn(array $kept): bool => bms_composer_text_is_of($kept, $returnTo, $replyUri)));
}

/** Whether the save of the kept text $kept was never confirmed, so that it can't be sent again. */
function bms_composer_unconfirmed(array $kept): bool
{
    return ($_SESSION['bms_composer_requests'][(string)($kept['composer_request_key'] ?? '')]['state'] ?? '') === 'working';
}

/**
 * The oldest text of this composer's that was not posted, or, when each was
 * blank, what the oldest held beside it. One whose save was never confirmed
 * comes after those that can be sent.
 */
function bms_composer_recovery(string $returnTo, string $replyUri): array
{
    $here = bms_composer_recoveries_here($returnTo, $replyUri);
    $written = array_values(array_filter($here, static fn(array $kept): bool => trim((string)($kept['stream_body'] ?? '')) !== ''));
    $sendable = array_values(array_filter($written, static fn(array $kept): bool => !bms_composer_unconfirmed($kept)));
    return $sendable[0] ?? $written[0] ?? $here[0] ?? [];
}

/**
 * What the composer says beside the text it brings back, $recovery, where its
 * Discard button is, and how: a message and a type. [] when there is none.
 * $shares more wait behind it; $justShared says that this is the first time
 * a share is shown.
 */
function bms_composer_kept_notice(array $recovery, string $returnTo, string $replyUri, int $shares, bool $justShared): array
{
    $words = trim((string)($recovery['stream_body'] ?? '')) !== '';
    $filledIn = array_filter(['stream_title', 'stream_slug', 'stream_description', 'stream_seo_title', 'stream_robots', 'stream_scheduled_at'], static fn(string $field): bool => trim((string)($recovery[$field] ?? '')) !== '');
    if ((int)($recovery['location_place_id'] ?? 0) > 0) {
        $filledIn[] = 'location_place_id';
    }
    if (!$words && $filledIn === []) {
        return [];
    }
    if ($justShared) {
        return ['type' => 'success', 'message' => 'Shared content is ready. Edit it, then hit Post.'
            . ($shares > 0 ? ' ' . ($shares === 1 ? 'Another share is' : $shares . ' more shares are') . ' waiting, and ' . ($shares === 1 ? 'comes' : 'come') . ' next.' : '')];
    }
    // Other texts that weren't posted come before what was shared.
    $others = array_filter(bms_composer_recoveries_here($returnTo, $replyUri), static fn(array $kept): bool => trim((string)($kept['stream_body'] ?? '')) !== ''
        && ($kept['composer_request_key'] ?? '') !== ($recovery['composer_request_key'] ?? ''));
    if (bms_composer_unconfirmed($recovery)) {
        // It can't be sent again from here: it may be posted.
        return ['type' => 'warning', 'message' => 'This text may not have been posted. Check your Stream and Drafts first. If it isn\'t there, copy it before you discard it.'
            . ($shares > 0 ? ($others === [] ? ' What you just shared comes next.' : ' What you just shared is still waiting.') : ($others !== [] ? ' Another text comes next.' : ''))];
    }
    $what = match (true) {
        !$words => 'What you filled in',
        $replyUri !== '' => 'This reply',
        isset($recovery['share']) => 'What you shared earlier',
        default => 'This text',
    };
    $next = match (true) {
        $shares > 0 && array_filter($others, 'bms_composer_unconfirmed') !== [] => '. What you just shared is still waiting.',
        $shares > 0 && $others !== [] => ', and the next one comes up. What you just shared comes after them.',
        $shares > 0 => ', and what you just shared comes next.',
        $others !== [] => ', and the next one comes up.',
        default => '.',
    };
    return ['type' => 'warning', 'message' => $what . ' was not posted yet. Post it or discard it' . $next];
}

function bms_composer_response(bool $ok, string $returnTo, string $message = '', int $status = 422): never
{
    if (str_contains((string)($_SERVER['HTTP_ACCEPT'] ?? ''), 'application/json')) {
        http_response_code($ok ? 200 : $status);
        bms_json_headers('no-store', false, 'UTF-8');
        echo json_encode(['ok' => $ok, 'redirect' => $ok ? $returnTo : null, 'message' => $message], JSON_INVALID_UTF8_SUBSTITUTE);
        exit;
    }
    if (!$ok && session_status() !== PHP_SESSION_ACTIVE) {
        // Nothing can be kept for the next page, so this one has the text.
        bms_abort_request(trim($message . "\n\nYour text, to copy:\n\n" . bms_request_text($_POST, 'stream_body')), 503);
    }
    if ($message !== '') {
        bms_flash($message, $ok ? 'success' : 'error');
    }
    bms_redirect($returnTo);
}
