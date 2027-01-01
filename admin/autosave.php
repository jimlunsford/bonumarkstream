<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/editor.php';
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

/** The Stream Post or Page $key names by its id (bms_editor_autosave_key()), or null. */
function bms_autosave_post(string $key): ?array
{
    return preg_match('/:post:([1-9][0-9]*)$/D', $key, $match) === 1 ? bms_find_database_content_by_id((int)$match[1], ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published']) : null;
}

/** The copy the editor is offered under $key, as it is answered, or null when there is none. */
function bms_autosave_offered(string $key): ?array
{
    $autosave = bms_get_autosave($key);
    // An earlier version, or an editor it opened, kept the copy under the
    // post's file. The later of the two is offered. One older than the
    // post is of another post, which had that file's name before.
    $post = bms_autosave_post($key);
    $earlier = $post !== null ? bms_get_autosave(bms_autosave_key_by_file($key, (string)$post['filename'])) : null;
    if ($earlier !== null && $earlier['updated_at'] >= $post['created_at'] && ($autosave === null || $earlier['updated_at'] > $autosave['updated_at'])) {
        $autosave = $earlier;
    }
    if (!$autosave) {
        return null;
    }
    $fields = is_array($autosave['fields'] ?? null) ? $autosave['fields'] : [];
    bms_autosave_require_existing_file_access(
        (string)($fields['section'] ?? $autosave['section'] ?? 'drafts'),
        (string)($fields['filename'] ?? $autosave['filename'] ?? '')
    );
    return [
        'title' => (string)($autosave['title'] ?? ''),
        'slug' => (string)($autosave['slug'] ?? ''),
        'markdown' => (string)($autosave['markdown'] ?? ''),
        'updated_at' => (string)($autosave['updated_at'] ?? ''),
        'fields' => $fields,
    ];
}

try {
    if ($_SERVER['REQUEST_METHOD'] === 'GET') {
        $key = (string)($_GET['key'] ?? '');
        $autosave = bms_autosave_offered($key);
        // An editor that asks for its own copy says its name. Where that isn't
        // here any more, it is told what the post holds now.
        $editor = bms_request_text($_GET, 'editor');
        $post = $editor !== '' && (string)($autosave['fields']['autosave_editor'] ?? '') !== $editor ? bms_autosave_post($key) : null;
        if ($post !== null) {
            bms_require_content_file_access((string)$post['section'], (string)$post['filename'], 'edit_content', $post);
        }
        echo json_encode(['ok' => true, 'autosave' => $autosave, 'now' => bms_autosave_now()] + ($post !== null ? ['stored' => ['markdown' => (string)($post['body'] ?? ''), 'saved_at' => bms_editor_autosave_saved_at($post)]] : []));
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
        // The editor says which copy it was shown, by its time and its editor.
        // One that was kept since stays, and is the answer. An editor opened
        // before an upgrade doesn't say, and means whatever is there.
        $time = isset($_POST['copy_time']) ? bms_request_text($_POST, 'copy_time') : null;
        foreach (array_unique([$key, bms_autosave_key_by_file($key, (string)(bms_autosave_post($key)['filename'] ?? ''))]) as $each) {
            bms_delete_autosave($each, $time, bms_request_text($_POST, 'copy_editor'));
        }
        echo json_encode(['ok' => true] + ($time !== null ? ['autosave' => bms_autosave_offered($key), 'now' => bms_autosave_now()] : []));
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
    $editor = bms_request_text($_POST, 'autosave_editor');
    $older = false;
    $post = null;
    if ($postId > 0) {
        $post = bms_find_database_content_by_id($postId, ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published']);
        $filename = $post !== null ? (string)$post['filename'] : '';
        // An editor opened on an older version than the stored one, or whose
        // save was refused for that (editor_behind), doesn't write over what
        // another editor has kept here since the post was saved. It keeps its
        // text in the browser (assets/editor.js), and its save says what changed.
        $older = $post !== null && (bms_request_text($_POST, 'editor_behind') === '1' || !bms_editor_form_is_current($post));
        $kept = $older ? bms_get_autosave($key) : null;
        if ($kept !== null && (string)($kept['fields']['autosave_editor'] ?? '') !== $editor && str_replace(' ', 'T', (string)$kept['updated_at']) . 'Z' >= bms_editor_autosave_saved_at($post)) {
            echo json_encode(['ok' => false, 'changed' => true, 'now' => bms_autosave_now()]);
            exit;
        }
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
        // Whose text it is, whether it was written over an older version, and
        // whether it was here before: its editor has it still.
        'autosave_editor' => $editor,
        'older' => $older,
        'again' => bms_request_text($_POST, 'again') === '1',
    ];
    bms_autosave_require_existing_file_access((string)$fields['section'], (string)$fields['filename']);
    // An editor says which copy it was shown last, or that it was shown none.
    // One that another editor has kept here since stays, and is the answer:
    // this editor offers it, and keeps its own text in the browser. One from
    // before the text was last saved is of no use any more, and one that was
    // sent again gives way. An editor opened before an upgrade doesn't say, and
    // writes over whatever is there.
    $stays = isset($_POST['copy_time']) ? static fn(array $there): bool => empty($there['fields']['again']) && bms_autosave_is_unseen($there, $editor, bms_request_text($_POST, 'copy_time'), bms_request_text($_POST, 'copy_editor'))
        && (string)$there['markdown'] !== $markdown && ($post === null || str_replace(' ', 'T', (string)$there['updated_at']) . 'Z' >= bms_editor_autosave_saved_at($post)) : null;
    if (!bms_save_autosave($key, $fields, $markdown, $stays)) {
        echo json_encode(['ok' => false, 'newer' => true, 'autosave' => bms_autosave_offered($key), 'now' => bms_autosave_now()]);
        exit;
    }
    echo json_encode(['ok' => true, 'saved_at' => date('c'), 'older' => $older, 'now' => bms_autosave_now()]);
} catch (Throwable $e) {
    bms_log_admin_exception('autosave', $e);
    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => bms_admin_exception_message($e, 'Could not save the editor backup. Please try again.')]);
}
