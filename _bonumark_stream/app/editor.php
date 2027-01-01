<?php
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/places.php';

function bms_editor_request_path_for_autosave(): string
{
    $path = parse_url((string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH);
    return $path ?: '';
}

/**
 * The key the full editor keeps its copies of the post with $postId under,
 * on the server and in the browser. It names the post by its id: a draft
 * keeps its copies when its address changes, and the file named after it.
 */
function bms_editor_autosave_key(int $postId): string
{
    return 'bonumark-autosave:' . bms_editor_request_path_for_autosave() . ':post:' . $postId;
}

/**
 * When the text of $page, a Stream Post or a Page as it is stored, was last
 * saved, in UTC: the editor offers a kept copy only when it is newer. That
 * is when the newest revision with another text was kept, or when the post
 * was made. Its updated_at does not say it: publishing, a schedule that ran
 * and a pin move that one, and none of them makes a copy older.
 */
function bms_editor_autosave_saved_at(array $page): string
{
    $saved = (string)($page['created_at'] ?? '');
    try {
        $statement = bms_db()->prepare('SELECT MAX(created_at) FROM ' . bms_table('revisions') . " WHERE post_id = ? AND CAST(TRIM(BOTH '\n' FROM content_body) AS BINARY) <> CAST(? AS BINARY)");
        $statement->execute([(int)($page['post_id'] ?? 0), trim((string)($page['body'] ?? ''), "\n")]);
        $saved = max($saved, (string)$statement->fetchColumn());
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_editor_autosave_saved_at', $e, true);
    }
    return $saved !== '' ? str_replace(' ', 'T', $saved) . 'Z' : '';
}

/** The time now, by the clock that also times a post's saves and its autosaves: the database's. The browser times the copies it keeps by it. */
function bms_autosave_now(): string
{
    return bms_db()->query("SELECT LEFT(DATE_FORMAT(UTC_TIMESTAMP(3), '%Y-%m-%dT%H:%i:%s.%f'), 23)")->fetchColumn() . 'Z';
}

/** The hash of $page, as it is stored, that its editor's form sends back: its content and its status, as Quick edit's. */
function bms_editor_content_hash(array $page): string
{
    return hash('sha256', (string)($page['raw'] ?? bms_database_content_raw($page)));
}

/**
 * Whether the form being sent was opened on $page, a Stream Post or a Page
 * as it is stored now, or doesn't say, as one opened before an upgrade. One
 * whose own save was the last to change it counts too: a second press of the
 * same button, or one after an answer that never came. Where that save moved
 * the post out of the status the form was opened in, as Post Now does, only
 * the same press again does.
 */
function bms_editor_form_is_current(array $page): bool
{
    $opened = strtolower(trim(bms_request_text($_POST, 'content_hash')));
    $stored = bms_editor_content_hash($page);
    if ($opened === '' || hash_equals($stored, $opened)) {
        return true;
    }
    $saves = $_SESSION['bms_editor_saves'] ?? null;
    $own = is_array($saves) ? $saves[bms_request_text($_POST, 'editor_key')] ?? '' : '';
    if (!is_string($own) || !hash_equals($stored, $own)) {
        return false;
    }
    $asked = ['publish' => 'published', 'schedule' => 'scheduled', 'draft' => 'draft'][bms_request_text($_POST, 'stream_submit_action')] ?? '';
    return in_array((string)($page['status'] ?? ''), [$asked, bms_request_text($_POST, 'type')], true);
}

/**
 * The form being sent is saved, as the post with the id $postId, or a new
 * Page without one. What a refused save kept of it is forgotten, and so that
 * the same form sent again is known, the session keeps the version it made,
 * unless another save has changed the text by now.
 */
function bms_editor_note_saved(int $postId = 0): void
{
    bms_editor_forget_refused();
    $key = bms_request_text($_POST, 'editor_key');
    $stored = $postId > 0 && preg_match('/^[0-9a-f]{16}$/', $key) === 1
        ? bms_find_database_content_by_id($postId, ['drafts', 'published', 'scheduled', 'pages/drafts', 'pages/published'])
        : null;
    $text = static fn(string $body): string => trim(str_replace(["\r\n", "\r"], "\n", $body));
    $sent = $text(bms_request_text($_POST, 'body_markdown'));
    // An emptied draft is stored with a line to start from.
    if ($stored !== null && ($sent === '' || $text((string)$stored['body']) === $sent)) {
        $saves = is_array($_SESSION['bms_editor_saves'] ?? null) ? $_SESSION['bms_editor_saves'] : [];
        unset($saves[$key]);
        $_SESSION['bms_editor_saves'] = array_slice($saves + [$key => bms_editor_content_hash($stored)], -20, null, true);
    }
}

/**
 * The Page that New Page's form being sent made already, the first time it was
 * sent, or 0: a browser can send the same form again when the first answer
 * never came. Another text, title or other field makes another Page, and so
 * does New Page opened again, whose form has a key of its own (editor_key). A
 * form without one, as from before an upgrade, is taken as it comes.
 */
function bms_editor_page_made_already(): int
{
    $made = bms_request_text($_POST, 'editor_key') !== '' ? (int)($_SESSION['bms_editor_new_pages'][bms_editor_new_page_sent()] ?? 0) : 0;
    return $made > 0 && bms_find_database_content_by_id($made, ['pages/drafts', 'pages/published']) !== null ? $made : 0;
}

/** Keep, for bms_editor_page_made_already(), that the form being sent made the Page $postId: the newest 20. */
function bms_editor_note_page_made(int $postId): void
{
    $made = is_array($_SESSION['bms_editor_new_pages'] ?? null) ? $_SESSION['bms_editor_new_pages'] : [];
    $_SESSION['bms_editor_new_pages'] = array_slice([...$made, bms_editor_new_page_sent() => $postId], -20, null, true);
}

/** What tells New Page's form being sent from another: its key and all it holds, but for the button pressed. */
function bms_editor_new_page_sent(): string
{
    $sent = array_diff_key($_POST, ['csrf_token' => 1, 'autosave_key' => 1, 'stream_submit_action' => 1, 'page_submit_action' => 1]);
    ksort($sent);
    return hash('sha256', (string)json_encode($sent, JSON_INVALID_UTF8_SUBSTITUTE));
}

/**
 * Answer a save the editor's form asked for and that was refused: with the
 * editor again, holding everything that was typed. The form is kept in the
 * session, up to 8 MB of the newest ones, and the editor's address names it:
 * a reload shows it again and sends nothing. It says when it was refused, so
 * that what the owner typed after that, and the editor kept, is offered
 * (assets/editor.js); the same text refused once more keeps its name and its
 * time. The save that goes through forgets it (bms_editor_note_saved()).
 *
 * The hidden time a Stream Post was made (stream_created_at) is left to the
 * stored post: a post moved to Drafts since holds it on the site's clock.
 *
 * $stored is the post as it is stored now, or null for a new Page. With
 * $changed, it changed since the form was opened: the form then goes on from
 * it, so that a second save goes over it.
 */
function bms_editor_refuse(string $url, ?array $stored, string $message, string $type = 'error', bool $changed = false): never
{
    $sent = [];
    foreach ($_POST as $name => $value) {
        if (is_string($name) && !in_array($name, ['csrf_token', 'confirm_slug_change', 'editor_key', 'stream_created_at'], true) && (is_string($value) || is_array($value))) {
            $sent[$name] = is_array($value) ? array_filter($value, 'is_string') : $value;
        }
    }
    $isStream = $stored !== null && (string)($stored['post_type'] ?? 'stream') === 'stream';
    if ($isStream && isset($sent['location_control_present'])) {
        $sent['place'] = bms_place_request_fields($stored);
        $sent['card'] = bms_stream_link_preview_request_fields($stored, false);
    }
    if ($changed) {
        $sent['content_hash'] = bms_editor_content_hash($stored);
    }
    $form = ['user_id' => bms_current_user_id(), 'post_id' => (int)($stored['post_id'] ?? 0), 'changed' => $changed, 'sent' => $sent];
    $key = bms_request_text($_GET, 'typed');
    $before = $_SESSION['bms_refused_editors'][$key] ?? null;
    if (is_array($before) && ($before['user_id'] ?? null) === $form['user_id'] && ($before['post_id'] ?? null) === $form['post_id'] && ($before['sent']['body_markdown'] ?? null) === ($sent['body_markdown'] ?? '')) {
        $form['at'] = $before['at'] ?? '';
    } else {
        $key = bin2hex(random_bytes(8));
        try {
            $form['at'] = bms_autosave_now();
        } catch (Throwable $e) {
            bms_log_admin_exception('editor', $e);
            $form['at'] = '';
        }
    }
    bms_editor_forget_refused();
    $kept = is_array($_SESSION['bms_refused_editors'] ?? null) ? $_SESSION['bms_refused_editors'] : [];
    $kept[$key] = $form;
    while (count($kept) > 1 && strlen(serialize($kept)) > 8 * 1024 * 1024) {
        array_shift($kept);
    }
    $_SESSION['bms_refused_editors'] = $kept;
    if ($message !== '') {
        bms_flash($message, $type);
    }
    bms_redirect($url . (str_contains($url, '?') ? '&' : '?') . 'typed=' . $key);
}

/**
 * What the editor's address answers for the Stream Post, or the Page, with the
 * id $postId when it is in Trash, for bms_admin_error_page(), or [] when it
 * isn't. A save of a form that was opened before that is refused as any other:
 * what was typed is kept, and the page the browser goes to says where the post
 * is. Once it is restored, its editor opens with what was typed
 * (bms_editor_resume_from_trash()).
 */
function bms_editor_trashed_page(int $postId, bool $isPage): array
{
    if ($postId < 1) {
        return [];
    }
    $record = bms_db()->prepare('SELECT * FROM ' . bms_table('trash') . ' WHERE post_id = ? AND original_status ' . ($isPage ? 'IN' : 'NOT IN') . " ('page_draft', 'page_published') ORDER BY id DESC LIMIT 1");
    $record->execute([$postId]);
    $record = $record->fetch();
    if (!is_array($record)) {
        return [];
    }
    if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
        bms_verify_csrf();
        bms_editor_refuse(bms_admin_url(($isPage ? 'page-edit.php' : 'edit.php') . '?id=' . $postId), ['post_id' => $postId] + bms_trash_row_to_content_page($record, $isPage ? 'page' : 'stream'), '');
    }
    $noun = $isPage ? 'Page' : 'post';
    $key = bms_request_text($_GET, 'typed');
    $kept = $_SESSION['bms_refused_editors'][$key] ?? null;
    $typed = is_array($kept) && ($kept['user_id'] ?? null) === bms_current_user_id() && (int)($kept['post_id'] ?? 0) === $postId;
    if ($typed) {
        $_SESSION['bms_refused_editors'][$key]['in_trash'] = true;
    }
    return ['This ' . $noun . ' is in Trash', $typed
        ? 'It was moved to Trash after you opened the editor, so nothing was saved. What you typed is kept until you sign out: restore the ' . $noun . ' and open it, and it is there.'
        : 'Restore it from Trash to edit it.', 404, [
        ['label' => 'Open Trash', 'href' => bms_admin_url(($isPage ? 'pages.php' : 'content.php') . '?status=trash'), 'style' => 'primary'],
        ['label' => $isPage ? 'All Pages' : 'Stream Posts', 'href' => bms_admin_url($isPage ? 'pages.php' : 'content.php'), 'style' => 'secondary'],
    ]];
}

/**
 * Open the editor at $url with what was typed for the post $postId before it
 * went to Trash (bms_editor_trashed_page()), the first time it opens after
 * that. Another visit has the stored version.
 */
function bms_editor_resume_from_trash(string $url, int $postId): void
{
    if (isset($_GET['typed']) || bms_page_is_shown_to_no_one()) {
        return;
    }
    foreach (array_reverse((array)($_SESSION['bms_refused_editors'] ?? []), true) as $key => $kept) {
        if (!empty($kept['in_trash']) && ($kept['user_id'] ?? null) === bms_current_user_id() && (int)($kept['post_id'] ?? 0) === $postId) {
            unset($_SESSION['bms_refused_editors'][$key]['in_trash']);
            bms_flash('This is what you typed before it went to Trash. It is not saved yet.', 'warning');
            bms_redirect($url . '&typed=' . $key);
        }
    }
}

/** Forget the refused form the editor's address names, once what it holds is saved. */
function bms_editor_forget_refused(): void
{
    unset($_SESSION['bms_refused_editors'][bms_request_text($_GET, 'typed')]);
}

/**
 * $page with what the refused form that the editor's address names held for
 * it, in 'typed', by the name of each field; or $page as it is.
 */
function bms_editor_with_refused(array $page): array
{
    $kept = $_SESSION['bms_refused_editors'][bms_request_text($_GET, 'typed')] ?? null;
    if (!is_array($kept) || ($kept['user_id'] ?? null) !== bms_current_user_id() || (int)($kept['post_id'] ?? 0) !== (int)($page['post_id'] ?? 0)) {
        return $page;
    }
    $page['typed'] = (array)($kept['sent'] ?? []);
    $page['typed_over_change'] = !empty($kept['changed']);
    $page['typed_at'] = is_string($kept['at'] ?? null) ? $kept['at'] : '';
    return $page;
}

/** What the editor's form says of itself when it holds a refused save: when that was, or nothing where it isn't known. */
function bms_editor_unsaved_attribute(array $page): string
{
    return isset($page['typed']) ? ' data-editor-unsaved="' . htmlspecialchars((string)($page['typed_at'] ?? ''), ENT_QUOTES, 'UTF-8') . '"' : '';
}

/** What the refused form held in the field $name, or $stored where there is none. */
function bms_editor_typed(array $page, string $name, string $stored): string
{
    $typed = $page['typed'][$name] ?? null;
    return is_string($typed) ? $typed : $stored;
}

/** The form fields that say which version of $page the editor was opened on, and with which place and link card. */
function bms_editor_version_inputs(array $page): string
{
    $input = static fn(string $name, string $value): string => '<input type="hidden" name="' . $name . '" value="' . htmlspecialchars($value, ENT_QUOTES, 'UTF-8') . '">' . "\n";
    // The form comes back after the post changed elsewhere, to be saved over
    // it or not: until it is, it is still the older one (admin/autosave.php).
    $behind = !empty($page['typed_over_change']) || bms_editor_typed($page, 'editor_behind', '') === '1';
    return bms_form_account_input() . "\n" . $input('editor_key', bin2hex(random_bytes(8)))
        // Whose autosaves this editor's are, also when its form comes back.
        . $input('autosave_editor', bms_editor_typed($page, 'autosave_editor', bin2hex(random_bytes(8))))
        . $input('content_hash', bms_editor_typed($page, 'content_hash', bms_editor_content_hash($page)))
        . ($behind ? $input('editor_behind', '1') : '')
        . $input('autosave_saved_at', bms_editor_autosave_saved_at($page))
        // A Page has neither a place nor a link card.
        . ((string)($page['post_type'] ?? 'stream') === 'stream' ? bms_as_opened_input('location_as_opened', $page, BMS_PLACE_FIELDS) . bms_as_opened_input('link_card_as_opened', $page, BMS_LINK_PREVIEW_FIELDS) : '');
}

/**
 * What the owner reads above the editor when the post or Page changed
 * elsewhere since it was opened: that nothing was saved, where the stored
 * version is, and what a second save does.
 */
function bms_editor_changed_notice(array $page, string $saveLabel): void
{
    if (empty($page['typed_over_change'])) {
        return;
    }
    $noun = (string)($page['post_type'] ?? 'stream') === 'page' ? 'Page' : 'post';
    $status = (string)($page['status'] ?? 'draft');
    $opened = bms_editor_typed($page, 'type', $status);
    $what = 'This ' . $noun . ' changed elsewhere since you opened the editor.';
    if ($opened !== $status) {
        $what = $status === 'published'
            ? 'This ' . $noun . ' was published since you opened the editor' . ($opened === 'scheduled' ? ', as it was scheduled' : '') . '.'
            : 'This ' . $noun . ' is ' . ($status === 'scheduled' ? 'scheduled' : 'a draft') . ' now. It was ' . ($opened === 'draft' ? 'a draft' : $opened) . ' when you opened the editor.';
    }
    ?>
    <div class="notice-stack">
      <div class="flash notice warning" role="alert" data-editor-changed>
        <span class="notice-icon" aria-hidden="true">!</span>
        <div class="notice-copy">
          <strong><?= htmlspecialchars($what, ENT_QUOTES, 'UTF-8') ?></strong>
          <p>Nothing was saved. What you typed is still here. <a href="<?= htmlspecialchars(bms_admin_url('preview.php?id=' . (int)$page['post_id'] . '&frame=1'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">See the stored version</a>.</p>
          <p>Press <?= htmlspecialchars($saveLabel, ENT_QUOTES, 'UTF-8') ?> to save yours over it<?= $status === 'published' ? '. It goes live at once' : '' ?>. The other version stays in Revisions.</p>
        </div>
      </div>
    </div>
    <?php
}

function bms_editor_media_payload(array $media): array
{
    $url = bms_media_public_url_for_item($media);
    $alt = trim((string)($media['alt_text'] ?? ''));
    $label = trim((string)($media['original_filename'] ?? $media['filename'] ?? 'Media'));
    if ($alt === '') {
        $alt = $label;
    }
    $mime = bms_media_mime_type($media);
    $kind = bms_media_kind_label($media);
    $markdown = bms_media_markdown($media);

    return [
        'id' => (int)($media['id'] ?? 0),
        'url' => $url,
        'public_path' => trim((string)($media['public_path'] ?? '')),
        'alt' => $alt,
        'caption' => (string)($media['caption'] ?? ''),
        'label' => $label,
        'filename' => (string)($media['filename'] ?? ''),
        'mime' => $mime,
        'kind' => $kind,
        'markdown' => $markdown,
        'size' => bms_format_bytes((int)($media['file_size'] ?? 0), 'tenths'),
        'width' => (int)($media['width'] ?? 0),
        'height' => (int)($media['height'] ?? 0),
        'search' => strtolower(trim($label . ' ' . $alt . ' ' . (string)($media['caption'] ?? '') . ' ' . (string)($media['filename'] ?? '') . ' ' . $kind . ' ' . $mime)),
    ];
}

function bms_editor_media_item_button(array $media): void
{
    $payload = bms_editor_media_payload($media);
    $isImage = str_starts_with($payload['mime'], 'image/');
    $dimensions = ($payload['width'] > 0 && $payload['height'] > 0) ? ($payload['width'] . '×' . $payload['height'] . ' · ') : '';
    ?>
    <button type="button"
      class="media-picker-item"
      data-insert-media
      data-media-id="<?= (int)$payload['id'] ?>"
      data-media-url="<?= htmlspecialchars($payload['url'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-path="<?= htmlspecialchars($payload['public_path'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-alt="<?= htmlspecialchars($payload['alt'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-caption="<?= htmlspecialchars($payload['caption'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-label="<?= htmlspecialchars($payload['label'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-mime="<?= htmlspecialchars($payload['mime'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-kind="<?= htmlspecialchars($payload['kind'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-markdown="<?= htmlspecialchars($payload['markdown'], ENT_QUOTES, 'UTF-8') ?>"
      data-media-search-text="<?= htmlspecialchars($payload['search'], ENT_QUOTES, 'UTF-8') ?>">
      <span class="media-picker-thumb">
        <?php if ($isImage): ?>
          <img src="<?= htmlspecialchars($payload['url'], ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($payload['alt'], ENT_QUOTES, 'UTF-8') ?>" loading="lazy">
        <?php else: ?>
          <span class="media-file-badge"><?= htmlspecialchars($payload['kind'], ENT_QUOTES, 'UTF-8') ?></span>
        <?php endif; ?>
      </span>
      <span class="media-picker-item-title"><?= htmlspecialchars($payload['label'], ENT_QUOTES, 'UTF-8') ?></span>
      <span class="media-picker-item-meta"><?= htmlspecialchars($payload['kind'] . ' · ' . $dimensions . $payload['size'], ENT_QUOTES, 'UTF-8') ?></span>
    </button>
    <?php
}

function bms_editor_media_picker_markup(): void
{
    $items = bms_media_list(120);
    $accept = bms_allowed_media_accept_attribute();
    $allowed = bms_allowed_media_extensions_label();
    $endpoint = bms_admin_url('media-picker.php');
    ?>
    <div class="media-picker" data-media-picker data-media-endpoint="<?= htmlspecialchars($endpoint, ENT_QUOTES, 'UTF-8') ?>" data-media-csrf="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>" hidden aria-hidden="true">
      <div class="media-picker-backdrop" data-close-media-picker></div>
      <section class="media-picker-panel" role="dialog" aria-modal="true" aria-labelledby="media-picker-title" aria-describedby="media-picker-description" tabindex="-1">
        <header class="media-picker-header">
          <div>
            <h3 id="media-picker-title">Add Media</h3>
            <p class="meta" id="media-picker-description">Upload a new file or insert something already in the library without leaving the editor.</p>
          </div>
          <button type="button" class="secondary-button" data-close-media-picker aria-label="Close media window">Close</button>
        </header>

        <div class="media-picker-tabs" role="tablist" aria-label="Media tools">
          <button type="button" id="media-tab-upload" class="editor-tab active" role="tab" data-media-tab="upload" aria-selected="true" aria-controls="media-panel-upload">Upload Files</button>
          <button type="button" id="media-tab-library" class="editor-tab" role="tab" data-media-tab="library" aria-selected="false" aria-controls="media-panel-library">Media Library</button>
        </div>

        <div class="media-picker-panel-body">
          <section id="media-panel-upload" class="media-picker-tab-panel active" role="tabpanel" data-media-panel="upload" aria-labelledby="media-tab-upload">
            <div class="media-quick-upload" data-media-upload-form>
              <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
              <label for="media_quick_file">Media file</label>
              <div class="media-upload-dropzone" data-media-dropzone>
                <input id="media_quick_file" type="file" name="media_file" accept="<?= htmlspecialchars($accept, ENT_QUOTES, 'UTF-8') ?>">
                <strong>Drop a file here or choose one from your computer.</strong>
                <span>Supported formats: <?= htmlspecialchars($allowed, ENT_QUOTES, 'UTF-8') ?>. Maximum size: <?= (int)bms_current_media_upload_limit_mb() ?> MB.</span>
              </div>

              <div class="media-upload-meta-grid">
                <div>
                  <label for="media_quick_alt">Alt text / description</label>
                  <input id="media_quick_alt" type="text" name="alt_text" maxlength="255" placeholder="Describe the media">
                </div>
                <div>
                  <label for="media_quick_caption">Caption</label>
                  <input id="media_quick_caption" type="text" name="caption" maxlength="500" placeholder="Optional caption">
                </div>
              </div>

              <div class="media-upload-actions">
                <button type="button" class="primary-button" data-media-upload-insert>Upload and Insert</button>
                <button type="button" class="secondary-button" data-media-upload-only>Upload Only</button>
              </div>
              <p class="field-help" data-media-upload-status aria-live="polite"></p>
            </div>
          </section>

          <section id="media-panel-library" class="media-picker-tab-panel" role="tabpanel" data-media-panel="library" aria-labelledby="media-tab-library" hidden>
            <div class="media-picker-tools">
              <div>
                <label class="sr-only" for="media_picker_search">Search media</label>
                <input id="media_picker_search" type="search" data-media-search placeholder="Search media">
              </div>
              <div>
                <label for="media_picker_alt">Alt text / link text override</label>
                <input id="media_picker_alt" type="text" data-media-alt-input placeholder="Optional override before insert">
              </div>
              <div>
                <label for="media_picker_caption">Caption override</label>
                <input id="media_picker_caption" type="text" data-media-caption-input placeholder="Optional caption">
              </div>
            </div>

            <div class="media-library-status" data-media-library-status aria-live="polite"></div>
            <h4 class="media-picker-subhead">Recent uploads</h4>
            <div class="media-picker-grid" data-media-library-grid>
              <?php if (!$items): ?>
                <div class="empty-state compact-empty-state" data-media-empty-state>
                  <h3>No media yet.</h3>
                  <p class="meta">Upload a file from this window, then insert it directly into the post.</p>
                </div>
              <?php else: ?>
                <?php foreach ($items as $media): ?>
                  <?php bms_editor_media_item_button($media); ?>
                <?php endforeach; ?>
              <?php endif; ?>
            </div>
          </section>
        </div>
      </section>
    </div>
    <?php
}

function bms_stream_field_value(array $page, string $key, string $default = ''): string
{
    $typed = $page['typed'][in_array($key, ['featured_media'], true) ? $key : 'stream_' . preg_replace('/^stream_/', '', $key)] ?? null;
    if (is_string($typed)) {
        return $typed;
    }
    $value = $page[$key] ?? ($page['front_matter'][$key] ?? $default);
    if (is_array($value)) {
        $value = implode(', ', $value);
    }
    return (string)$value;
}


function bms_stream_title_fields(array $page): void
{
    $title = bms_stream_field_value($page, 'title', '');
    ?>
    <section class="editor-title-card" aria-label="Title">
      <label class="sr-only" for="stream_title">Title</label>
      <input class="editor-title-input" type="text" id="stream_title" name="stream_title" value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Generated from post text if blank" aria-describedby="stream-title-help">
      <p class="field-help" id="stream-title-help">Optional. Leave blank to generate an internal title from the post text or attached media without adding a prefix. When Slug is blank, the post's public address is made from this title.</p>
    </section>
    <?php
}

function bms_stream_url_fields(array $page, string $section = 'drafts'): void
{
    $slug = (string)($page['slug'] ?? '');
    $cleanSlug = $slug !== '' ? bms_slugify($slug) : 'generated-on-save';
    $displaySlug = $cleanSlug !== '' ? $cleanSlug : 'generated-on-save';
    $relativeBase = rtrim(bms_url_path('stream'), '/') . '/';
    $absoluteBase = rtrim(bms_site_url('stream'), '/') . '/';
    $relativeUrl = $relativeBase . $displaySlug . '/';
    $absoluteUrl = $absoluteBase . $displaySlug . '/';
    $hasSavedSlug = trim($slug) !== '' && $displaySlug !== 'generated-on-save';
    $isPublished = $section === 'published' && $hasSavedSlug;
    $urlLabel = !$hasSavedSlug ? 'URL Preview' : ($isPublished ? 'Final URL' : 'Draft URL');
    $urlHelp = !$hasSavedSlug
        ? 'Save the draft to create the final URL.'
        : ($isPublished ? 'This is the live public URL for this Stream Post.' : 'This draft preview URL exists for logged-in previewing. The post is not live until published.');
    // An address that is public, or was, stays when its post stops showing
    // the place it names. The card with that note opens with the editor,
    // whatever this browser remembers of it (assets/editor.js).
    $hiddenPlace = $hasSavedSlug && bms_post_was_public($page) ? bms_place_hidden_in_address($page) : '';
    ?>
    <section class="side-card permalink-card editor-secondary-card" data-editor-card="post-url" data-editor-default-collapsed="1"<?= $hiddenPlace !== '' ? ' data-editor-card-note' : '' ?> aria-label="Post URL">
      <h3>Post URL</h3>
      <div class="permalink-preview-row">
        <span><?= htmlspecialchars($urlLabel, ENT_QUOTES, 'UTF-8') ?></span>
        <code data-permalink-preview data-permalink-base="<?= htmlspecialchars($relativeBase, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($relativeUrl, ENT_QUOTES, 'UTF-8') ?></code>
      </div>

      <label for="stream_final_url"><?= htmlspecialchars($urlLabel, ENT_QUOTES, 'UTF-8') ?></label>
      <div class="permalink-copy-row">
        <input class="readonly-field permalink-final-url" type="text" id="stream_final_url" readonly value="<?= htmlspecialchars($absoluteUrl, ENT_QUOTES, 'UTF-8') ?>" data-final-url-input data-final-url-base="<?= htmlspecialchars($absoluteBase, ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($hasSavedSlug): ?>
          <button type="button" class="secondary-button compact-button" data-copy-target="stream_final_url">Copy</button>
        <?php endif; ?>
      </div>
      <p class="field-help permalink-status-help" data-permalink-status-help><?= htmlspecialchars($urlHelp, ENT_QUOTES, 'UTF-8') ?></p>

      <label for="stream_slug">Slug</label>
      <input class="editor-slug-input" type="text" id="stream_slug" name="stream_slug" value="<?= htmlspecialchars(bms_stream_field_value($page, 'slug'), ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Generated on save" data-original-slug="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>" data-is-published="<?= $isPublished ? '1' : '0' ?>"<?= $hiddenPlace !== '' ? ' aria-describedby="stream-slug-hidden-place"' : '' ?>>
      <p class="field-help">The slug controls the public Stream Post URL. Leave blank to generate a clean URL from the title, first heading, post text, or attached media.</p>
      <?php if ($hiddenPlace !== ''): ?>
        <div class="slug-change-warning" id="stream-slug-hidden-place">
          <strong>This address names “<?= htmlspecialchars($hiddenPlace, ENT_QUOTES, 'UTF-8') ?>”.</strong>
          <p>The post no longer shows that place. Its address <?= $isPublished ? 'is' : 'was' ?> public, and it stays as it is until you change Slug.</p>
        </div>
      <?php endif; ?>
      <?php if ($isPublished): ?>
        <div class="slug-change-warning" data-slug-change-warning hidden>
          <strong>Changing this slug changes the live URL.</strong>
          <p>Bonumark will update the saved URL after save. Make sure links pointing to the old URL are updated.</p>
          <label class="checkbox-line"><input type="checkbox" name="confirm_slug_change" value="1" data-confirm-slug-change> I understand this changes the live URL.</label>
        </div>
      <?php endif; ?>
    </section>
    <?php
}

function bms_stream_settings_fields(array $page, string $section): void
{
    $status = $section === 'published' ? 'published' : 'draft';
    ?>
    <section class="side-card editor-secondary-card" data-editor-card="stream-post" data-editor-default-collapsed="1" aria-label="Stream post settings">
      <h3>Stream Post</h3>
      <input type="hidden" name="stream_content_type" value="stream">
      <input type="hidden" name="stream_category" value="Stream">
      <input type="hidden" name="stream_tags" value="">

      <label for="stream_date">Date</label>
      <input type="date" id="stream_date" name="stream_date" value="<?= htmlspecialchars(bms_stream_field_value($page, 'date', date('Y-m-d')), ENT_QUOTES, 'UTF-8') ?>" required>

      <label for="stream_description">Meta description</label>
      <textarea class="small-textarea" id="stream_description" name="stream_description" maxlength="300"><?= htmlspecialchars(bms_stream_field_value($page, 'description', ''), ENT_QUOTES, 'UTF-8') ?></textarea>
      <p class="field-help">Optional. If empty, Bonumark Stream generates one from the post text or media.</p>

      <label for="stream_seo_title">Search title</label>
      <input type="text" id="stream_seo_title" name="stream_seo_title" value="<?= htmlspecialchars(bms_stream_field_value($page, 'seo_title', ''), ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Generated from post text if blank">
      <p class="field-help">Optional. Used for the HTML title, Open Graph title, and RSS title. If blank, Bonumark generates “post text | site title” and keeps it under 65 characters when possible.</p>

      <label for="stream_robots">Search indexing</label>
      <?php $robots = bms_stream_field_value($page, 'robots', ''); ?>
      <select id="stream_robots" name="stream_robots">
        <option value="" <?= $robots === '' ? 'selected' : '' ?>>Use reading setting</option>
        <option value="index,follow" <?= $robots === 'index,follow' ? 'selected' : '' ?>>Index this post</option>
        <option value="noindex,follow" <?= $robots === 'noindex,follow' ? 'selected' : '' ?>>Noindex this post</option>
      </select>
      <p class="field-help">Optional per-post override for individual stream post pages.</p>

      <input type="hidden" name="stream_status" value="<?= htmlspecialchars($status, ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="stream_created_at" value="<?= htmlspecialchars(bms_stream_field_value($page, 'stream_created_at', bms_stream_field_value($page, 'date', date('Y-m-d'))), ENT_QUOTES, 'UTF-8') ?>">
      <input type="hidden" name="featured_media" value="<?= htmlspecialchars(bms_stream_field_value($page, 'featured_media', ''), ENT_QUOTES, 'UTF-8') ?>">
    </section>
    <?php
}




/**
 * The editor's Revisions card for a Stream Post or a Page: how many
 * revisions it has, and a link to them.
 */
function bms_stream_revision_fields(array $page): void
{
    $slug = (string)($page['slug'] ?? '');
    $isPage = (string)($page['post_type'] ?? $page['content_type'] ?? 'stream') === 'page';
    // The post's revisions, by its id (Work 65F), as the Revisions screen lists them.
    $postId = (int)($page['post_id'] ?? 0);
    $count = 0;
    if ($postId > 0) {
        try {
            $count = bms_revision_count_for_post($postId, $slug, $isPage ? 'page' : 'stream');
        } catch (Throwable $e) {
            $count = 0;
        }
    }
    $query = $postId > 0
        ? ['post_id' => (string)$postId]
        : array_filter(['type' => $isPage ? 'page' : '', 'slug' => $slug], static fn(string $value): bool => $value !== '');
    $url = bms_admin_url('revisions.php' . ($query !== [] ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : ''));
    ?>
    <section class="side-card revisions-card editor-secondary-card" data-editor-card="revisions" data-editor-default-collapsed="1" aria-label="Revisions">
      <h3>Revisions</h3>
      <div class="source-row"><span>Saved versions</span><strong><?= (int)$count ?></strong></div>
      <p class="field-help">Bonumark Stream keeps database revision snapshots so you have a recovery path when content changes.<?= $isPage ? ' A Page keeps one each time it is saved; saves made before Pages kept revisions have none.' : '' ?></p>
      <a class="button-link secondary" href="<?= htmlspecialchars($url, ENT_QUOTES, 'UTF-8') ?>">View Revisions</a>
    </section>
    <?php
}

function bms_stream_editor_gallery_items(array $page): array
{
    $featured = (string)($page['typed']['featured_media'] ?? $page['featured_media'] ?? $page['front_matter']['featured_media'] ?? '');
    $raw = isset($page['typed']) ? $page['typed']['media_gallery'] ?? [] : $page['media_gallery'] ?? $page['front_matter']['media_gallery'] ?? [];
    $paths = bms_normalize_media_gallery($raw, $featured);
    $items = [];
    foreach ($paths as $path) {
        $path = trim((string)$path);
        if ($path === '') {
            continue;
        }
        $media = bms_media_find_by_public_path($path);
        $mime = is_array($media) ? strtolower((string)($media['mime_type'] ?? '')) : '';
        if ($mime === '') {
            $extension = strtolower((string)pathinfo((string)(parse_url($path, PHP_URL_PATH) ?: $path), PATHINFO_EXTENSION));
            $mime = in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true) ? 'image/' . ($extension === 'jpg' ? 'jpeg' : $extension) : '';
        }
        if (!str_starts_with($mime, 'image/')) {
            continue;
        }
        $url = is_array($media)
            ? bms_media_public_url_for_item($media)
            : (str_starts_with($path, 'http://') || str_starts_with($path, 'https://') ? $path : bms_url_path(ltrim($path, '/')));
        $items[] = [
            'path' => $path,
            'url' => $url,
            'alt' => trim((string)($media['alt_text'] ?? 'Stream post photo')),
        ];
        if (count($items) >= 4) {
            break;
        }
    }
    return $items;
}

/**
 * The editor's Link Card card, for a Stream Post that has one: what it links
 * to, and a way to take it off. It stays open: a card can hold a link that
 * is no longer in the text.
 */
function bms_stream_link_card_fields(array $page): void
{
    require_once __DIR__ . '/link-preview.php';
    if (isset($page['typed']['card'])) {
        $page = $page['typed']['card'] + array_fill_keys(BMS_LINK_PREVIEW_FIELDS, '') + $page;
    }
    $card = bms_link_preview_from_page($page);
    if ($card['url'] === '') {
        return;
    }
    ?>
    <section class="side-card editor-secondary-card editor-link-card" data-editor-card="link-card" data-editor-card-note aria-label="Link card">
      <h3>Link Card</h3>
      <?php if ($card['title'] !== ''): ?><p class="editor-link-card-title"><?= htmlspecialchars($card['title'], ENT_QUOTES, 'UTF-8') ?></p><?php endif; ?>
      <p class="editor-link-card-address"><?= htmlspecialchars($card['url'], ENT_QUOTES, 'UTF-8') ?></p>
      <label class="checkbox-line"><input type="checkbox" name="link_preview_remove" value="1"<?= bms_editor_typed($page, 'link_preview_remove', '') === '1' ? ' checked' : '' ?> aria-describedby="link-preview-remove-help"> Remove this link card</label>
      <p class="field-help" id="link-preview-remove-help">Saving takes it off the post. It also goes when you take its link out of the text.</p>
    </section>
    <?php
}

function bms_stream_media_fields(array $page = []): void
{
    $galleryItems = bms_stream_editor_gallery_items($page);
    ?>
    <section class="side-card media-helper-card editor-secondary-card" data-editor-card="media" data-editor-default-collapsed="1" aria-label="Media tools">
      <h3>Media</h3>
      <p class="field-help">Build a photo gallery with up to four images, or insert images, audio, video, and files into the post body.</p>
      <div class="editor-photo-gallery" data-editor-photo-gallery data-gallery-max="4">
        <div class="editor-photo-gallery-list" data-editor-photo-gallery-list>
          <?php foreach ($galleryItems as $index => $item): ?>
            <div class="editor-photo-gallery-item" data-gallery-item data-gallery-path="<?= htmlspecialchars((string)$item['path'], ENT_QUOTES, 'UTF-8') ?>" data-gallery-url="<?= htmlspecialchars((string)$item['url'], ENT_QUOTES, 'UTF-8') ?>" data-gallery-alt="<?= htmlspecialchars((string)$item['alt'], ENT_QUOTES, 'UTF-8') ?>">
              <img src="<?= htmlspecialchars((string)$item['url'], ENT_QUOTES, 'UTF-8') ?>" alt="" loading="lazy">
              <span>Photo <?= (int)($index + 1) ?></span>
            </div>
          <?php endforeach; ?>
        </div>
        <p class="field-help editor-photo-gallery-empty" data-editor-photo-gallery-empty<?= $galleryItems ? ' hidden' : '' ?>>No gallery photos selected.</p>
        <p class="field-help" data-editor-photo-gallery-count><?= count($galleryItems) ?> of 4 photos</p>
        <div data-editor-photo-gallery-fields>
          <?php foreach ($galleryItems as $item): ?><input type="hidden" name="media_gallery[]" value="<?= htmlspecialchars((string)$item['path'], ENT_QUOTES, 'UTF-8') ?>"><?php endforeach; ?>
        </div>
      </div>
      <div class="side-card-actions">
        <button type="button" class="secondary-button full-width-button" data-open-media-picker data-media-picker-mode="gallery">Add Gallery Photo</button>
        <button type="button" class="secondary-button full-width-button" data-open-media-picker data-media-picker-mode="body">Insert Media in Post</button>
        <a class="button-link secondary full-width-button" href="<?= htmlspecialchars(bms_admin_url('media.php'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Open Library</a>
      </div>
    </section>
    <?php
}


/**
 * The editor's Screen Controls as a header action. $revisions says whether
 * the editor shows a Revisions card: a Stream Post editor always lists it,
 * and a Page editor when it edits a saved Page (Pages keep revisions).
 */
function bms_editor_screen_controls_action(string $contentType = 'stream', ?bool $revisions = null): array
{
    ob_start();
    bms_editor_screen_controls($contentType, $revisions);
    return [
        'html' => ob_get_clean(),
        'class' => 'editor-screen-controls-action',
    ];
}


function bms_editor_screen_controls(string $contentType = 'stream', ?bool $revisions = null): void
{
    $isPageContent = $contentType === 'page';
    $revisions ??= !$isPageContent;
    ?>
    <section class="editor-screen-controls" data-editor-screen-controls-shell aria-label="Editor screen controls">
      <button type="button" class="secondary-button compact-button screen-controls-toggle" data-screen-controls-toggle aria-expanded="false" aria-controls="editor-screen-controls-panel">Screen Controls</button>
      <div id="editor-screen-controls-panel" class="screen-controls-panel" data-screen-controls hidden>
        <div class="screen-controls-header">
          <div>
            <strong>Editor Screen</strong>
            <span>Choose what stays visible while you write. Preferences are remembered in this browser.</span>
          </div>
          <button type="button" class="secondary-button compact-button" data-screen-controls-close>Close</button>
        </div>

        <div class="screen-controls-grid">
          <fieldset>
            <legend>Sidebar cards</legend>
            <?php if ($isPageContent): ?>
              <label><input type="checkbox" data-screen-card-toggle="page-url" checked> Page URL</label>
              <label><input type="checkbox" data-screen-card-toggle="page-settings" checked> Page Settings</label>
              <?php if ($revisions): ?><label><input type="checkbox" data-screen-card-toggle="revisions" checked> Revisions</label><?php endif; ?>
            <?php else: ?>
              <label><input type="checkbox" data-screen-card-toggle="post-url" checked> Post URL</label>
              <label><input type="checkbox" data-screen-card-toggle="stream-post" checked> Stream Post</label>
              <label><input type="checkbox" data-screen-card-toggle="media" checked> Media</label>
              <label><input type="checkbox" data-screen-card-toggle="location" checked> Location</label>
              <label><input type="checkbox" data-screen-card-toggle="revisions" checked> Revisions</label>
            <?php endif; ?>
            <p class="field-help">The Publish card always stays visible.</p>
          </fieldset>

          <fieldset>
            <legend>Editor chrome</legend>
            <label><input type="checkbox" data-screen-toggle="metrics" checked> Show word and character counts</label>
            <label><input type="checkbox" data-screen-toggle="previewTools" checked> Show preview refresh buttons</label>
          </fieldset>

          <fieldset>
            <legend>Layout</legend>
            <label for="editor_density">Density</label>
            <select id="editor_density" data-screen-density>
              <option value="comfortable">Comfortable</option>
              <option value="compact">Compact</option>
              <option value="spacious">Spacious</option>
            </select>
            <label for="editor_layout">Workspace</label>
            <select id="editor_layout" data-screen-layout>
              <option value="standard">Standard</option>
              <option value="wide">Wide writing area</option>
              <option value="single">Single column</option>
            </select>
          </fieldset>
        </div>

        <div class="screen-controls-actions">
          <button type="button" class="secondary-button compact-button" data-side-cards-open>Open all cards</button>
          <button type="button" class="secondary-button compact-button" data-side-cards-collapse>Collapse all cards</button>
          <button type="button" class="secondary-button compact-button" data-screen-controls-reset>Reset screen</button>
        </div>
      </div>
    </section>
    <?php
}

function bms_stream_schedule_fields(array $page = [], array $options = []): void
{
    $scheduledAt = (string)($page['scheduled_at'] ?? ($page['front_matter']['scheduled_at'] ?? ''));
    $storedInput = bms_utc_to_scheduled_input($scheduledAt);
    $inputValue = bms_editor_typed($page, 'stream_scheduled_at', $storedInput);
    $timezone = bms_site_timezone_name();
    $isScheduled = !empty($options['is_scheduled']);
    $open = !empty($options['open']) || $inputValue !== $storedInput || bms_editor_typed($page, 'stream_submit_action', '') === 'schedule';
    $summaryLabel = (string)($options['summary_label'] ?? ($isScheduled ? 'Reschedule' : 'Schedule for later'));
    $submitLabel = (string)($options['submit_label'] ?? ($isScheduled ? 'Reschedule' : 'Schedule'));
    $scheduledLabel = '';
    if ($isScheduled && $scheduledAt !== '') {
        $scheduledLabel = bms_format_scheduled_datetime($scheduledAt);
    }
    $classes = 'schedule-fields schedule-fields-polished' . ($isScheduled ? ' is-scheduled' : '');
    ?>
    <div class="<?= htmlspecialchars($classes, ENT_QUOTES, 'UTF-8') ?>" data-schedule-fields>
      <?php if ($isScheduled && $scheduledLabel !== ''): ?>
        <div class="scheduled-time-summary" aria-label="Scheduled publish time">
          <span>Scheduled for</span>
          <strong><?= htmlspecialchars($scheduledLabel, ENT_QUOTES, 'UTF-8') ?></strong>
        </div>
      <?php endif; ?>
      <details class="schedule-disclosure"<?= $open ? ' open' : '' ?>>
        <summary><?= htmlspecialchars($summaryLabel, ENT_QUOTES, 'UTF-8') ?></summary>
        <div class="schedule-disclosure-body">
          <label for="stream_scheduled_at">Publish time</label>
          <input type="datetime-local" id="stream_scheduled_at" name="stream_scheduled_at" value="<?= htmlspecialchars($inputValue, ENT_QUOTES, 'UTF-8') ?>">
          <p class="field-help">Uses site timezone: <strong><?= htmlspecialchars($timezone, ENT_QUOTES, 'UTF-8') ?></strong>. Choose a future date and time.</p>
          <button type="submit" form="stream-editor-form" formnovalidate class="secondary-button full-width-button schedule-submit-button" data-editor-submit-button name="stream_submit_action" value="schedule"><?= htmlspecialchars($submitLabel, ENT_QUOTES, 'UTF-8') ?></button>
        </div>
      </details>
    </div>
    <?php
}

function bms_publish_sidebar(string $section, string $buttonLabel, string $helperText, array $context = []): void
{
    $isPublished = str_contains($section, 'published');
    $isScheduled = trim($section, '/') === 'scheduled';
    $contentType = (string)($context['content_type'] ?? 'stream');
    $isPageContent = $contentType === 'page';
    $statusLabel = $isPublished ? 'Published' : ($isScheduled ? 'Scheduled' : 'Draft');
    $mode = (string)($context['mode'] ?? 'edit');
    $file = (string)($context['file'] ?? '');
    $page = is_array($context['page'] ?? null) ? $context['page'] : [];
    $isNew = $mode === 'new';
    $newDefaultStatus = (string)($context['default_status'] ?? ($isPublished ? 'published' : 'draft'));
    $canPublishThis = bms_current_user_can($isPageContent ? 'manage_pages' : 'publish_content');
    if (!$isPageContent && !$isNew && $file !== '') {
        $canPublishThis = bms_current_user_can('publish_content', bms_content_subject_for_file($section, $file, $page));
    }
    $previewPostId = !$isNew && $file !== '' ? (int)($page['post_id'] ?? 0) : 0;
    $showScheduleControls = !$isPageContent && $canPublishThis && !$isPublished;
    // Followers never received this Stream Post, so changes to it send them nothing.
    $federationWithheld = !$isPageContent && !$isNew && $page !== []
        && bms_activitypub_post_federation_status($page) === 'withheld';
    ?>
    <section class="side-card publish-card editor-publish-card" data-editor-card="publish" aria-label="Publish settings">
      <div class="publish-card-heading-row">
        <h3>Publish</h3>
        <span class="publish-status-badge publish-status-<?= htmlspecialchars(strtolower($statusLabel), ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($statusLabel, ENT_QUOTES, 'UTF-8') ?></span>
      </div>

      <?php if ($isScheduled && $showScheduleControls): ?>
        <?php bms_stream_schedule_fields($page, [
            'is_scheduled' => true,
            'summary_label' => 'Reschedule',
            'submit_label' => 'Reschedule',
        ]); ?>
      <?php endif; ?>

      <?php if ($isNew): ?>
        <div class="publish-card-actions publish-card-new-actions" aria-label="New content actions">
          <button type="submit" form="stream-editor-form" formnovalidate class="primary-button publish-main-button" data-editor-submit-button name="stream_submit_action" value="<?= $newDefaultStatus === 'published' ? 'publish' : 'draft' ?>"><?= htmlspecialchars($buttonLabel, ENT_QUOTES, 'UTF-8') ?></button>
          <?php if ($newDefaultStatus === 'published'): ?>
            <button type="submit" form="stream-editor-form" formnovalidate class="secondary-button full-width-button" data-editor-submit-button name="stream_submit_action" value="draft">Save Draft</button>
          <?php else: ?>
            <button type="submit" form="stream-editor-form" formnovalidate class="secondary-button positive-action full-width-button" data-editor-submit-button name="stream_submit_action" value="publish"><?= $isPageContent ? 'Publish Page' : 'Post Now' ?></button>
          <?php endif; ?>
        </div>
        <?php if ($showScheduleControls): ?>
          <?php bms_stream_schedule_fields($page, [
              'is_scheduled' => false,
              'open' => $newDefaultStatus === 'scheduled',
              'summary_label' => 'Schedule for later',
              'submit_label' => 'Schedule',
          ]); ?>
        <?php endif; ?>
      <?php else: ?>
        <div class="publish-preview-actions" aria-label="Preview actions">
          <?php if ($previewPostId > 0): ?>
            <a class="button-link secondary compact-button" href="<?= htmlspecialchars(bms_admin_url('preview.php?id=' . $previewPostId . '&frame=1'), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener">Preview</a>
          <?php endif; ?>
          <?php if ($isPublished && $page): ?>
            <a class="button-link secondary compact-button" href="<?= htmlspecialchars($isPageContent ? bms_page_url_for_page($page) : bms_stream_url_for_post($page), ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><?= $isPageContent ? 'View Page' : 'View Live' ?></a>
          <?php endif; ?>
        </div>

        <div class="publish-card-actions publish-primary-actions" aria-label="<?= $isPageContent ? 'Primary page actions' : 'Primary post actions' ?>">
          <button type="submit" form="stream-editor-form" formnovalidate class="primary-button publish-main-button" data-editor-submit-button><?= htmlspecialchars($buttonLabel, ENT_QUOTES, 'UTF-8') ?></button>
          <?php if (!$isPublished && $canPublishThis): ?>
            <button type="submit" form="stream-editor-form" formnovalidate class="secondary-button positive-action full-width-button" data-editor-submit-button name="stream_submit_action" value="publish"><?= $isPageContent ? 'Publish Page' : 'Post Now' ?></button>
          <?php endif; ?>
          <?php if ($isScheduled && $canPublishThis): ?>
            <button type="submit" form="stream-editor-form" formnovalidate class="secondary-button full-width-button" data-editor-submit-button name="stream_submit_action" value="draft">Cancel Schedule</button>
          <?php endif; ?>
        </div>

        <?php if (!$isPublished): ?>
          <p class="field-help publish-card-note">Preview uses the saved record. Save changes first when the <?= $isPageContent ? 'page' : 'post' ?> has unsaved edits.</p>
        <?php endif; ?>

        <?php if ($federationWithheld): ?>
          <p class="field-help publish-card-note" id="publish-federation-note">Not sent to your fediverse followers. <?= $isPublished ? 'Updating, moving it to drafts, or trashing it sends them nothing.' : 'Publishing it sends them nothing.' ?></p>
        <?php endif; ?>

        <?php if ($showScheduleControls && !$isScheduled): ?>
          <?php bms_stream_schedule_fields($page, [
              'is_scheduled' => false,
              'summary_label' => 'Schedule for later',
              'submit_label' => 'Schedule',
          ]); ?>
        <?php endif; ?>

        <details class="publish-more-actions">
          <summary>More actions</summary>
          <div class="publish-more-actions-body">
            <?php if ($isPublished && !$isPageContent && $file !== '' && $canPublishThis): ?>
              <button type="submit" class="secondary-button full-width-button" form="pin-post-action-form"><?= bms_is_pinned_stream_post($page) ? 'Unpin from Stream' : 'Pin to Stream' ?></button>
            <?php endif; ?>
            <?php if ($isPublished && $federationWithheld && $file !== '' && $canPublishThis): ?>
              <button type="submit" class="secondary-button full-width-button" form="send-to-followers-action-form" aria-describedby="send-to-followers-help">Send to Followers as New Post</button>
              <p class="field-help" id="send-to-followers-help">Your followers receive it as a new post dated today, and it can appear in their home timelines. After that, updates and removals reach them like any other post.</p>
            <?php endif; ?>
            <?php if ($isPublished && $canPublishThis): ?>
              <button type="submit" class="secondary-button full-width-button" form="unpublish-post-action-form"><?= $isPageContent ? 'Move Page to Drafts' : 'Move to Drafts' ?></button>
            <?php endif; ?>
            <button type="submit" class="secondary-button danger full-width-button" form="trash-post-action-form"><?= $isPageContent ? ($isPublished ? 'Move Page to Trash' : 'Move Draft Page to Trash') : ($isPublished ? 'Move Post to Trash' : ($isScheduled ? 'Move Scheduled Post to Trash' : 'Move Draft to Trash')) ?></button>
          </div>
        </details>
      <?php endif; ?>
    </section>
    <?php
}

function bms_editor_mobile_action_bar(string $section, string $buttonLabel, array $context = []): void
{
    $isPublished = str_contains($section, 'published');
    $isScheduled = trim($section, '/') === 'scheduled';
    $contentType = (string)($context['content_type'] ?? 'stream');
    $isPageContent = $contentType === 'page';
    $isNew = (string)($context['mode'] ?? 'edit') === 'new';
    $file = (string)($context['file'] ?? '');
    $page = is_array($context['page'] ?? null) ? $context['page'] : [];
    $canPublishThis = bms_current_user_can($isPageContent ? 'manage_pages' : 'publish_content');
    if (!$isPageContent && !$isNew && $file !== '') {
        $canPublishThis = bms_current_user_can('publish_content', bms_content_subject_for_file($section, $file, $page));
    }
    $publishLabel = $isPageContent ? 'Publish Page' : 'Post Now';
    $viewLabel = $isPageContent ? 'View Page' : 'View';
    $viewUrl = '';
    if ($isPublished && $page) {
        $viewUrl = $isPageContent
            ? bms_page_url_for_page($page)
            : bms_stream_url_for_post($page);
    }
    ?>
    <nav class="editor-mobile-action-bar<?= (!$isPublished && !$canPublishThis) ? ' is-two-action' : '' ?>" aria-label="Editor actions" data-editor-mobile-action-bar>
      <button type="submit" form="stream-editor-form" formnovalidate class="primary-button editor-mobile-save-button" data-editor-submit-button<?php if ($isNew): ?> name="stream_submit_action" value="draft"<?php endif; ?>><?= htmlspecialchars($buttonLabel, ENT_QUOTES, 'UTF-8') ?></button>
      <?php if (!$isPublished && $canPublishThis): ?>
        <button type="submit" form="stream-editor-form" formnovalidate class="secondary-button positive-action editor-mobile-publish-button" data-editor-submit-button name="stream_submit_action" value="publish"><?= htmlspecialchars($publishLabel, ENT_QUOTES, 'UTF-8') ?></button>
      <?php elseif ($viewUrl !== ''): ?>
        <a class="button-link secondary editor-mobile-view-button" href="<?= htmlspecialchars($viewUrl, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener"><?= htmlspecialchars($viewLabel, ENT_QUOTES, 'UTF-8') ?></a>
      <?php endif; ?>
      <button type="button" class="secondary-button editor-mobile-options-button" data-editor-jump-publish><?= $isScheduled ? 'Schedule' : 'Options' ?></button>
    </nav>
    <?php
}

/**
 * The editor's panes for $bodyMarkdown, the body of $page. The Visual and
 * Preview panes show its images as the post shows them, by the post's own
 * rule for library names (bms_content_with_media_names()): a Visual pane
 * saved as it was shown keeps them as written.
 */
function bms_dual_editor(string $bodyMarkdown, array $page = []): void
{
    $defaultMode = bms_default_editor_mode();
    $bodyMarkdown = bms_editor_typed($page, 'body_markdown', $bodyMarkdown);
    $initialHtml = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html($bodyMarkdown, false));
    ?>
    <div class="dual-editor" data-bonumark-editor data-autosave-enabled="<?= bms_autosave_enabled() ? '1' : '0' ?>" data-autosave-url="<?= htmlspecialchars(bms_admin_url('autosave.php'), ENT_QUOTES, 'UTF-8') ?>" data-default-mode="<?= htmlspecialchars($defaultMode, ENT_QUOTES, 'UTF-8') ?>">
      <div class="autosave-banner" data-autosave-banner hidden>
        <div class="autosave-banner-copy">
          <strong data-autosave-banner-title>Autosave recovery available.</strong>
          <span data-autosave-banner-text>You can restore the autosave or keep the saved version.</span>
        </div>
        <div class="autosave-banner-actions">
          <button type="button" class="secondary-button" data-autosave-restore>Restore autosave</button>
          <button type="button" class="secondary-button" data-autosave-discard>Discard</button>
        </div>
      </div>

      <div class="editor-status-strip" aria-label="Editor status">
        <div class="editor-save-state" data-editor-save-state role="status" aria-live="polite" aria-atomic="true">Autosave ready.</div>
        <div class="editor-metrics" data-editor-metrics aria-live="polite">
          <span data-editor-word-count>0 words</span>
          <span data-editor-character-count>0 characters</span>
        </div>
      </div>

      <div class="editor-chrome">
        <div class="editor-command-bar">
          <div class="editor-tabs" role="tablist" aria-label="Editor mode">
            <button type="button" id="editor-tab-visual" class="editor-tab active" role="tab" data-editor-mode="visual" aria-selected="true" aria-controls="editor-panel-visual">Visual</button>
            <button type="button" id="editor-tab-markdown" class="editor-tab" role="tab" data-editor-mode="markdown" aria-selected="false" aria-controls="editor-panel-markdown">Markdown</button>
            <button type="button" id="editor-tab-preview" class="editor-tab" role="tab" data-editor-mode="preview" aria-selected="false" aria-controls="editor-panel-preview">Preview</button>
          </div>
          <div class="editor-utility-actions" aria-label="Editor view tools">
            <button type="button" class="secondary-button compact-button" data-editor-preview-refresh data-screen-preview-tool aria-keyshortcuts="Control+Shift+P Meta+Shift+P">Refresh Preview</button>
            <button type="button" class="secondary-button compact-button" data-editor-focus-toggle aria-pressed="false" aria-keyshortcuts="Control+Shift+F Meta+Shift+F">Focus Mode</button>
            <button type="button" class="secondary-button compact-button" data-shortcuts-toggle aria-expanded="false" aria-controls="editor-shortcuts-panel" aria-keyshortcuts="Control+/ Meta+/">Shortcuts</button>
          </div>
        </div>

        <div class="visual-toolbar" data-editor-toolbar="visual" aria-label="Visual editor toolbar">
          <span class="toolbar-group">
            <button type="button" data-command="formatBlock" data-value="P" title="Paragraph">Paragraph</button>
            <button type="button" data-command="formatBlock" data-value="H2" title="Heading 2">H2</button>
            <button type="button" data-command="formatBlock" data-value="H3" title="Heading 3">H3</button>
          </span>
          <span class="toolbar-group">
            <button type="button" data-command="bold" aria-label="Bold" aria-pressed="false" title="Bold, Ctrl+B" aria-keyshortcuts="Control+B Meta+B"><strong>B</strong></button>
            <button type="button" data-command="italic" aria-label="Italic" aria-pressed="false" title="Italic, Ctrl+I" aria-keyshortcuts="Control+I Meta+I"><em>I</em></button>
            <button type="button" data-command="createLink" title="Insert link, Ctrl+K" aria-keyshortcuts="Control+K Meta+K">Link</button>
            <button type="button" class="media-toolbar-button" data-open-media-picker title="Add media, Ctrl+Shift+M" aria-keyshortcuts="Control+Shift+M Meta+Shift+M">Add Media</button>
          </span>
          <span class="toolbar-group">
            <button type="button" data-command="insertUnorderedList">Bullets</button>
            <button type="button" data-command="insertOrderedList">Numbers</button>
            <button type="button" data-command="formatBlock" data-value="BLOCKQUOTE">Quote</button>
            <button type="button" data-command="formatBlock" data-value="PRE">Code</button>
            <button type="button" data-command="insertHorizontalRule">Rule</button>
          </span>
        </div>

        <div class="visual-toolbar markdown-toolbar" data-editor-toolbar="markdown" hidden aria-label="Markdown editor toolbar">
          <span class="toolbar-group">
            <button type="button" data-markdown-command="heading" data-value="## ">H2</button>
            <button type="button" data-markdown-command="heading" data-value="### ">H3</button>
            <button type="button" data-markdown-command="bold" aria-label="Bold" title="Bold, Ctrl+B" aria-keyshortcuts="Control+B Meta+B"><strong>B</strong></button>
            <button type="button" data-markdown-command="italic" aria-label="Italic" title="Italic, Ctrl+I" aria-keyshortcuts="Control+I Meta+I"><em>I</em></button>
            <button type="button" data-markdown-command="link" title="Insert link, Ctrl+K" aria-keyshortcuts="Control+K Meta+K">Link</button>
            <button type="button" class="media-toolbar-button" data-open-media-picker title="Add media, Ctrl+Shift+M" aria-keyshortcuts="Control+Shift+M Meta+Shift+M">Add Media</button>
          </span>
          <span class="toolbar-group">
            <button type="button" data-markdown-command="unordered-list">Bullets</button>
            <button type="button" data-markdown-command="ordered-list">Numbers</button>
            <button type="button" data-markdown-command="quote">Quote</button>
            <button type="button" data-markdown-command="code">Code</button>
            <button type="button" data-markdown-command="rule">Rule</button>
          </span>
        </div>
      </div>

      <div id="editor-shortcuts-panel" class="editor-shortcuts-panel" data-shortcuts-panel role="dialog" aria-modal="true" aria-labelledby="editor-shortcuts-title" hidden>
        <div class="editor-shortcuts-card" tabindex="-1">
          <div class="editor-shortcuts-header">
            <h3 id="editor-shortcuts-title" class="heading-flush">Keyboard Shortcuts</h3>
            <button type="button" class="secondary-button compact-button" data-shortcuts-close aria-label="Close keyboard shortcuts">Close</button>
          </div>
          <dl class="editor-shortcuts-list">
            <div><dt>Ctrl/Cmd + S</dt><dd>Save the current content.</dd></div>
            <div><dt>Ctrl/Cmd + B</dt><dd>Bold selected text.</dd></div>
            <div><dt>Ctrl/Cmd + I</dt><dd>Italicize selected text.</dd></div>
            <div><dt>Ctrl/Cmd + K</dt><dd>Insert or edit a link.</dd></div>
            <div><dt>Ctrl/Cmd + Shift + M</dt><dd>Open Add Media.</dd></div>
            <div><dt>Ctrl/Cmd + Shift + P</dt><dd>Switch to Preview and refresh it.</dd></div>
            <div><dt>Ctrl/Cmd + Shift + F</dt><dd>Toggle Focus Mode.</dd></div>
            <div><dt>Ctrl/Cmd + /</dt><dd>Open this shortcut guide.</dd></div>
            <div><dt>Esc</dt><dd>Close dialogs or leave Focus Mode.</dd></div>
          </dl>
        </div>
      </div>

      <div id="editor-panel-visual" class="editor-mode-panel active" role="tabpanel" data-editor-panel="visual" aria-labelledby="editor-tab-visual">
        <label class="sr-only" for="visual-editor">Visual editor</label>
        <div id="visual-editor" class="visual-editor" contenteditable="true" spellcheck="true" role="textbox" aria-multiline="true" aria-label="Visual editor"><?= $initialHtml ?></div>
      </div>

      <div id="editor-panel-markdown" class="editor-mode-panel" role="tabpanel" data-editor-panel="markdown" aria-labelledby="editor-tab-markdown" hidden>
        <label class="sr-only" for="body_markdown">Markdown body</label>
        <textarea id="body_markdown" name="body_markdown" spellcheck="true" aria-label="Markdown body"><?= htmlspecialchars($bodyMarkdown, ENT_QUOTES, 'UTF-8') ?></textarea>
      </div>

      <div id="editor-panel-preview" class="editor-mode-panel" role="tabpanel" data-editor-panel="preview" aria-labelledby="editor-tab-preview" hidden>
        <div class="editor-preview-header">
          <div>
            <strong>Preview</strong>
            <span>Generated from the current editor content after Bonumark cleans the writing surface.</span>
          </div>
          <div class="editor-preview-actions">
            <button type="button" class="secondary-button compact-button" data-editor-preview-refresh data-screen-preview-tool>Refresh Preview</button>
            <button type="submit" form="stream-editor-form" class="secondary-button compact-button" formaction="<?= htmlspecialchars(bms_admin_url('preview-current.php'), ENT_QUOTES, 'UTF-8') ?>" formmethod="post" formtarget="_blank" data-public-preview-submit>Preview in New Tab</button>
          </div>
        </div>
        <div class="visual-preview" data-editor-preview><?= $initialHtml ?></div>
      </div>
    </div>
    <?php bms_editor_media_picker_markup(); ?>
    <?php
}

function bms_editor_script_tag(): void
{
    $src = htmlspecialchars(bms_admin_asset_url('assets/editor.js'), ENT_QUOTES, 'UTF-8');
    echo '<script src="' . $src . '" defer></script>';
}

function bms_page_field_value(array $page, string $key, string $default = ''): string
{
    if (is_string($page['typed']['page_' . $key] ?? null)) {
        return $page['typed']['page_' . $key];
    }
    $value = $page[$key] ?? ($page['front_matter'][$key] ?? $default);
    if (is_array($value)) {
        return implode(', ', array_map('strval', $value));
    }
    return (string)$value;
}

function bms_page_title_fields(array $page): void
{
    $title = bms_page_field_value($page, 'title', '');
    ?>
    <section class="editor-title-card page-editor-title-card" aria-label="Page title">
      <label for="page_title">Title</label>
      <input class="editor-title-input" type="text" id="page_title" name="page_title" value="<?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?>" placeholder="About" maxlength="180" required>
    </section>
    <?php
}

function bms_page_url_fields(array $page, string $section = 'pages/drafts'): void
{
    $slug = (string)($page['slug'] ?? '');
    $published = $section === 'pages/published';
    $hasSavedSlug = $slug !== '' && !bms_page_slug_needs_generation($slug);
    $previewSlug = $hasSavedSlug ? $slug : 'generated-on-save';
    $relativeBase = rtrim(bms_url_path('pages'), '/') . '/';
    $absoluteBase = rtrim(bms_site_url('pages'), '/') . '/';
    $relativeUrl = $relativeBase . $previewSlug . '/';
    $absoluteUrl = $absoluteBase . $previewSlug . '/';
    $urlLabel = !$hasSavedSlug ? 'URL Preview' : ($published ? 'Live URL' : 'Draft URL');
    ?>
    <section class="side-card permalink-card editor-secondary-card page-url-card" data-editor-card="page-url" data-editor-default-collapsed="1" aria-label="Page URL">
      <h3>Page URL</h3>
      <div class="permalink-preview-row">
        <span><?= htmlspecialchars($urlLabel, ENT_QUOTES, 'UTF-8') ?></span>
        <code data-page-permalink-preview data-page-permalink-base="<?= htmlspecialchars($relativeBase, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($relativeUrl, ENT_QUOTES, 'UTF-8') ?></code>
      </div>
      <label for="page_slug">Slug</label>
      <input type="text" id="page_slug" name="page_slug" value="<?= htmlspecialchars(bms_page_field_value($page, 'slug'), ENT_QUOTES, 'UTF-8') ?>" maxlength="190" placeholder="about" data-page-slug-input data-original-slug="<?= htmlspecialchars($slug, ENT_QUOTES, 'UTF-8') ?>" data-is-published="<?= $published ? '1' : '0' ?>">
      <p class="field-help">Leave blank to generate the slug from the page title.<?= $hasSavedSlug && bms_page_slug_follows_title($page) ? ' This one follows the title until the Page is published. Type your own to keep it.' : '' ?></p>
      <label for="page_final_url"><?= htmlspecialchars($urlLabel, ENT_QUOTES, 'UTF-8') ?></label>
      <div class="permalink-copy-row">
        <input class="readonly-field permalink-final-url" type="text" id="page_final_url" readonly value="<?= htmlspecialchars($absoluteUrl, ENT_QUOTES, 'UTF-8') ?>" data-page-final-url-input data-page-final-url-base="<?= htmlspecialchars($absoluteBase, ENT_QUOTES, 'UTF-8') ?>">
        <?php if ($hasSavedSlug): ?><button type="button" class="secondary-button compact-button" data-copy-target="page_final_url">Copy</button><?php endif; ?>
      </div>
      <?php if ($published): ?>
        <label class="checkbox-row page-slug-warning" data-page-slug-warning hidden><input type="checkbox" name="confirm_slug_change" value="1" data-page-confirm-slug-change> I understand this can change the live page URL.</label>
      <?php endif; ?>
    </section>
    <?php
}

function bms_page_settings_fields(array $page): void
{
    $date = bms_page_field_value($page, 'date', date('Y-m-d'));
    $description = bms_page_field_value($page, 'description', '');
    $seoTitle = bms_page_field_value($page, 'seo_title', '');
    $generatedSeoTitle = bms_page_generated_seo_title(bms_page_field_value($page, 'title', 'Untitled Page'));
    $siteName = trim((string)bms_setting_or_config('site_name'));
    $robots = bms_page_field_value($page, 'robots', '');
    ?>
    <section class="side-card editor-secondary-card page-settings-card" data-editor-card="page-settings" data-editor-default-collapsed="1" aria-label="Page settings">
      <h3>Page Settings</h3>
      <label for="page_date">Page Date</label>
      <input type="date" id="page_date" name="page_date" value="<?= htmlspecialchars($date, ENT_QUOTES, 'UTF-8') ?>" required>
      <label for="page_description">Meta Description</label>
      <textarea class="small-textarea" id="page_description" name="page_description" maxlength="300" placeholder="Describe this page for search results and link previews."><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></textarea>
      <label for="page_seo_title">Search Title</label>
      <input type="text" id="page_seo_title" name="page_seo_title" value="<?= htmlspecialchars($seoTitle, ENT_QUOTES, 'UTF-8') ?>" maxlength="180" placeholder="Leave blank to use the generated title" data-page-seo-title-input>
      <p class="field-help">Blank uses: <code data-page-seo-title-preview data-site-name="<?= htmlspecialchars($siteName, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars($generatedSeoTitle, ENT_QUOTES, 'UTF-8') ?></code></p>
      <label for="page_robots">Search Indexing</label>
      <select id="page_robots" name="page_robots">
        <option value="" <?= $robots === '' ? 'selected' : '' ?>>Site default</option>
        <option value="index,follow" <?= $robots === 'index,follow' ? 'selected' : '' ?>>Index this page</option>
        <option value="noindex,follow" <?= $robots === 'noindex,follow' ? 'selected' : '' ?>>Do not index this page</option>
      </select>
      <p class="field-help">Add published pages to the public menu from Settings → Navigation.</p>
    </section>
    <?php
}



function bms_stream_location_fields(array $page = []): void
{
    echo '<section class="side-card editor-secondary-card editor-location-card" data-editor-card="location" data-editor-default-collapsed="1" aria-label="Location">';
    echo '<h3>Location</h3>';
    if (isset($page['typed']['place'])) {
        $page = $page['typed']['place'] + array_fill_keys(BMS_PLACE_FIELDS, '') + $page;
    }
    echo bms_place_picker_markup($page, 'editor');
    echo '</section>';
}
