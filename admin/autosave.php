<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
bms_require_login();
bms_json_headers('');

function bms_autosave_require_existing_file_access(string $section, string $filename): void
{
    $section = $section === 'published' ? 'published' : 'drafts';
    $filename = basename($filename);
    if ($filename === '') {
        return;
    }
    $page = bms_find_database_content_by_markdown_path($section, $filename);
    if (!$page) {
        return;
    }
    bms_require_content_file_access($section, $filename, 'edit_content', $page);
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $key = (string)($_GET['key'] ?? '');
        $autosave = bms_get_autosave($key);
        if (!$autosave) {
            echo json_encode(['ok' => true, 'autosave' => null]);
            exit;
        }
        $autosaveFields = is_array($autosave['fields'] ?? null) ? $autosave['fields'] : [];
        bms_autosave_require_existing_file_access(
            (string)($autosaveFields['section'] ?? $autosave['section'] ?? 'drafts'),
            (string)($autosaveFields['filename'] ?? $autosave['filename'] ?? '')
        );
        echo json_encode([
            'ok' => true,
            'autosave' => [
                'title' => (string)($autosave['title'] ?? ''),
                'slug' => (string)($autosave['slug'] ?? ''),
                'markdown' => (string)($autosave['markdown'] ?? ''),
                'updated_at' => (string)($autosave['updated_at'] ?? ''),
                'fields' => is_array($autosave['fields'] ?? null) ? $autosave['fields'] : [],
            ],
        ]);
        exit;
    }

    bms_verify_csrf();
    $action = (string)($_POST['action'] ?? 'save');
    $key = (string)($_POST['key'] ?? '');
    // Before a save leaves the editor, it asks whether the browser is still
    // signed in and its form token still accepted (assets/editor.js).
    if ($action === 'check') {
        echo json_encode(['ok' => true]);
        exit;
    }
    if ($action === 'delete') {
        bms_delete_autosave($key);
        echo json_encode(['ok' => true]);
        exit;
    }

    $markdown = (string)($_POST['markdown'] ?? '');
    if (strlen($markdown) > 1024 * 1024 * 2) {
        throw new RuntimeException('Autosave is too large.');
    }
    // The editor names its post by its id (Work 65F); an editor opened before
    // sent the post's file. Either way the backup keeps the file's name.
    $filename = basename((string)($_POST['filename'] ?? ''));
    $postId = bms_request_content_id($_POST, 'post_id');
    if ($postId > 0) {
        $post = bms_find_database_content_by_id($postId, ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published']);
        $filename = $post !== null ? (string)$post['filename'] : '';
    }
    $fields = [
        'title' => (string)($_POST['title'] ?? ''),
        'slug' => (string)($_POST['slug'] ?? ''),
        'section' => (string)($_POST['section'] ?? 'drafts'),
        'filename' => $filename,
        'date' => (string)($_POST['date'] ?? ''),
        'content_type' => 'stream',
        'description' => (string)($_POST['description'] ?? ''),
        'category' => 'Stream',
        'tags' => '',
    ];
    bms_autosave_require_existing_file_access((string)$fields['section'], (string)$fields['filename']);
    bms_save_autosave($key, $fields, $markdown);
    echo json_encode(['ok' => true, 'saved_at' => date('c')]);
} catch (Throwable $e) {
    bms_log_admin_exception('autosave', $e);
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => bms_admin_exception_message($e, 'Could not save the editor backup. Please try again.')]);
}
