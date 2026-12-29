<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/database.php';
bms_require_login();
bms_verify_csrf();

$empty = !empty($_POST['empty_trash']);
$id = (int)($_POST['trash_id'] ?? 0);
try {
    if ($empty) {
        bms_require_capability('restore_trash');
        $count = bms_empty_trash($left);
        bms_flash('Trash emptied. ' . $count . ' item' . ($count === 1 ? '' : 's') . ' permanently deleted.' . ($left > 0 ? ' ' . $left . ($left === 1 ? ' post was' : ' posts were') . ' no longer in Trash.' : ''), 'success');
    } else {
        bms_require_trash_item_access($id);
        $item = bms_delete_trash_item_permanently($id);
        bms_flash('Permanently deleted “' . (bms_stream_listed_title($item) ?: 'content') . '”.', 'success');
    }
} catch (Throwable $e) {
    bms_log_admin_exception('delete-permanent', $e);

    bms_admin_flash_exception($e, 'Permanent delete failed. Please try again.');
}
bms_redirect(bms_admin_url('content.php?status=trash'));
