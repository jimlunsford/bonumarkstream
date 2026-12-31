<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/renderer.php';
require_once __DIR__ . '/../_bonumark_stream/app/pwa.php';

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

// Static public pages fetch this endpoint to hydrate the front-end composer.
// It intentionally fails quietly instead of using the normal admin redirect flow.
if (!bms_is_installed() || !bms_is_logged_in()) {
    http_response_code(204);
    exit;
}

// Asked for by the form of a page that another account opened here.
bms_refuse_page_of_another_account();

$canEdit = bms_current_user_can('edit_content');
if (!$canEdit) {
    http_response_code(204);
    exit;
}

$returnTo = bms_stream_safe_return_url((string)($_GET['return_to'] ?? bms_url_path()));
// A composer asked for with renew=1 is read for its form token and request
// key alone and shown to no one, so what it took waits for one that is shown
// (renewComposer(), assets/stream-owner.js). The key is for the text of the
// form that asks, which names its own (bms_composer_renewed_key()), so it is
// never that of another text the composer keeps.
$renews = bms_request_text($_GET, 'renew') === '1';
$composer = bms_render_stream_composer($returnTo, $renews ? ['renews' => bms_request_text($_GET, 'key')] : []);
if ($renews || strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'HEAD') {
    bms_put_back_notices();
}
bms_page_is_shown();
echo $composer;
