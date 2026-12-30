<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pwa.php';
require_once __DIR__ . '/../_bonumark_stream/app/composer.php';

bms_require_installed();

$signedIn = bms_is_logged_in();
if (!bms_pwa_share_target_enabled()) {
    bms_share_target_refuse('Mobile share target is disabled in Stream settings.', 'info', 403, $signedIn);
}

$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$pendingToken = $method === 'GET' && is_string($_GET['pending'] ?? null) ? $_GET['pending'] : '';

// Web Share Target POSTs originate outside the app, so they cannot carry the
// app CSRF token. They never publish content. A share is rate-limited, then
// sent to the authenticated front composer. A signed-in sender's share waits
// in their session. A signed-out sender has no session, and none is started:
// their share waits in pending_shares behind a one-time token, which the
// sign-in page carries back here (see bms_share_target_hold()), and it
// opens only in a session that signed in after it was sent. A refused
// sender is told why, on a page of its own when signed out.
if ($method === 'POST') {
    // A share another website's page sends is refused. One from a phone's
    // share sheet is started by no website: a browser can say so with an
    // Origin of null, together with Sec-Fetch-Site: none, which it sends for
    // no request a page makes.
    $startedByNoSite = trim((string)($_SERVER['HTTP_ORIGIN'] ?? '')) === 'null'
        && strtolower(trim((string)($_SERVER['HTTP_SEC_FETCH_SITE'] ?? ''))) === 'none';
    if (!$startedByNoSite && !bms_request_origin_is_same_site_or_absent()) {
        bms_abort_request('Invalid share request origin.', 403);
    }

    if (bms_share_target_rate_limited()) {
        bms_share_target_refuse('Too many mobile share attempts. Try again in a few minutes.', 'error', 429, $signedIn);
    }

    $incoming = bms_share_target_payload_from_array($_POST);
    if (bms_share_target_payload_is_empty($incoming)) {
        bms_share_target_refuse('No shared text or URL was received. Use the front composer to write a normal stream post.', 'info', 400, $signedIn);
    }

    if (!$signedIn) {
        try {
            $token = bms_share_target_hold($incoming);
        } catch (Throwable $e) {
            bms_log_sanitized_exception('share-target', $e);
            $token = '';
        }
        // Not kept: it could not be, or as many shares as may wait already
        // do (bms_share_target_wait_limit()).
        if ($token === '') {
            bms_share_target_refuse('What you shared could not be kept while you sign in. Sign in first, then share it again.', 'error', 503, false);
        }
        bms_redirect(bms_admin_url('login.php?return_to=' . rawurlencode(bms_admin_url('share-target.php?pending=' . $token))));
    }
    // Shared again while the composer still holds it, it has its place already.
    if (!bms_composer_keeps_share(bms_share_target_body_from_payload($incoming), false) && !bms_share_target_store_pending($incoming)) {
        bms_share_target_refuse('This one was not kept: ' . bms_share_target_pending_limit() . ' shares are waiting already. Post them first, then share it again.', 'error', 429, true);
    }
} elseif ($pendingToken === '') {
    http_response_code(405);
    header('Allow: GET, POST');
    exit('Method not allowed.');
}

bms_require_login();
bms_require_capability('publish_content');

if ($method !== 'POST') {
    // The return from sign-in: the share the token holds, taken once, for
    // a session that signed in after it was sent.
    // Taking a held share deletes it, so there has to be room for it first.
    // It stays at this address, to open once one of the others is posted.
    if (count(bms_share_target_pending_shares()) >= bms_share_target_pending_limit()) {
        bms_share_target_refuse('This one is not opened yet: ' . bms_share_target_pending_limit() . ' shares are waiting already. Post one, then reload this page. It waits 15 minutes from when it was shared.', 'error', 429, false);
    }
    try {
        $taken = bms_share_target_take_held($pendingToken, bms_session_signed_in_at());
    } catch (Throwable $e) {
        bms_log_admin_exception('share-target', $e);
        bms_admin_flash_exception($e, 'What was shared could not be read. Share it again.');
        bms_redirect(bms_url_path());
    }
    if ($taken['signed_in_before']) {
        bms_flash('What was shared was not opened: it was sent while signed out, after this browser signed in. Share it again.', 'info');
        bms_redirect(bms_url_path());
    }
    if (bms_share_target_payload_is_empty($taken['share'])) {
        bms_flash('What was shared is no longer waiting: a share waits 15 minutes for sign-in, and reaches the composer once. Share it again.', 'info');
        bms_redirect(bms_url_path());
    }
    if (!bms_composer_keeps_share(bms_share_target_body_from_payload($taken['share']), true)) {
        bms_share_target_store_pending($taken['share'], true);
    }
}

bms_redirect(bms_share_target_front_composer_url());
