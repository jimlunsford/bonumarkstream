<?php
require_once __DIR__ . '/_bonumark_stream/app/functions.php';
bms_answer_public_route('profile_export', static function (): void {
    require_once __DIR__ . '/_bonumark_stream/app/routes.php';
    require_once __DIR__ . '/_bonumark_stream/app/profile-portability.php';

    if (!bms_is_installed()) {
        bms_redirect(bms_url_path('install.php'));
    }
    if (!bms_is_logged_in()) {
        bms_redirect(bms_url_path('account.php'));
    }
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        bms_redirect(bms_url_path('account.php?section=profile'));
    }

    bms_verify_csrf();

    try {
        $export = bms_create_current_user_profile_export_zip();
    } catch (Throwable $e) {
        // The Profile page says why, as the account page does for its own
        // actions; a failed export leaves no file behind.
        $_SESSION['bms_account_notice'] = [
            'message' => bms_public_safe_exception_notice($e, 'The Profile export could not be completed. Try again or contact the site admin.'),
            'type' => 'error',
        ];
        bms_redirect(bms_url_path('account.php?section=profile'));
    }
    $path = (string)($export['path'] ?? '');
    $filename = (string)($export['filename'] ?? 'bonumark-profile.zip');

    // The finished ZIP goes out as it is read, not held back in memory.
    if (bms_finish_public_route()) {
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . str_replace('"', '', $filename) . '"');
        header('Content-Length: ' . (string)filesize($path));
        header('Cache-Control: no-store, private');
        header('X-Content-Type-Options: nosniff');
        readfile($path);
    }
    @unlink($path);
});
