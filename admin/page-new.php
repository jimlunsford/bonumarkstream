<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/pages.php';
require_once __DIR__ . '/../_bonumark_stream/app/editor.php';
require_once __DIR__ . '/_layout.php';
bms_require_login();
bms_require_capability('manage_pages');

$today = date('Y-m-d');
$defaultStatus = 'draft';
$page = [
    'title' => '',
    'slug' => '',
    'status' => $defaultStatus,
    'date' => $today,
    'content_type' => 'page',
    'description' => '',
    'seo_title' => '',
    'robots' => '',
    'body' => '',
    'front_matter' => [],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    bms_verify_csrf();
    // A refused save comes back with everything that was typed.
    $refuse = static function (string $message): never {
        bms_editor_refuse(bms_admin_url('page-new.php'), null, $message);
    };
    // The same form sent twice, as when the first answer never came, makes one Page.
    $madeAlready = bms_editor_page_made_already();
    if ($madeAlready > 0) {
        bms_flash('This Page was saved already. Here it is.', 'info');
        bms_redirect(bms_admin_url('page-edit.php?id=' . $madeAlready));
    }
    $submitAction = (string)($_POST['page_submit_action'] ?? $_POST['stream_submit_action'] ?? 'draft');
    $requestedStatus = $submitAction === 'publish' && bms_current_user_can('manage_pages') ? 'published' : 'draft';
    $section = bms_page_status_section($requestedStatus);
    $raw = bms_build_page_markdown_from_request($requestedStatus);
    $raw = str_replace(["\r\n", "\r"], "\n", $raw);
    $body = trim((string)($_POST['body_markdown'] ?? ''));
    if (trim((string)($_POST['page_title'] ?? '')) === '') {
        $refuse('Page title is required.');
    }
    if ($body === '') {
        $refuse('Page body cannot be empty.');
    }
    if (strlen($raw) > 1024 * 1024 * 2) {
        $refuse('Page is too large. Keep files under 2 MB.');
    }
    try {
        $createdPage = bms_parse_markdown_string($raw);
        $filename = $createdPage['slug'] . '.md';
        if (bms_find_database_content_by_slug_status((string)$createdPage['slug'], 'draft', 'page') || bms_find_database_content_by_slug_status((string)$createdPage['slug'], 'published', 'page')) {
            throw new RuntimeException('A page with this slug already exists. Change the slug or edit the existing page.');
        }
        $newPageId = bms_insert_new_page($createdPage, $section, $filename, bms_current_user_id());
        bms_editor_note_saved();
        bms_editor_note_page_made($newPageId);
        bms_note_saved_editor_copy((string)($_POST['autosave_key'] ?? ''));
        bms_clear_submitted_autosave();
        if ($requestedStatus === 'published') {
            bms_flash('Page published. “' . $createdPage['title'] . '” is live through dynamic rendering.', 'success');
            bms_redirect(bms_admin_url('page-edit.php?id=' . $newPageId));
        }
        bms_flash('Draft page created. “' . $createdPage['title'] . '” is ready to edit or publish.', 'success');
        bms_redirect(bms_admin_url('page-edit.php?id=' . $newPageId));
    } catch (Throwable $e) {
        bms_log_admin_exception('page-new', $e);

        $refuse(bms_admin_exception_message($e, 'Page creation failed. Please try again.'));
    }
}
$page = bms_editor_with_refused($page);

function bms_page_editor_form(array $page, string $section, string $buttonLabel): void
{
    ?>
    <section class="editor-panel editor-composer-panel">
      <form id="stream-editor-form" method="post" class="editor-form editor-layout-form"<?= bms_editor_unsaved_attribute($page) ?>>
        <input type="hidden" name="csrf_token" value="<?= htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8') ?>">
        <?= bms_form_account_input() ?>

        <input type="hidden" name="content_kind" value="page">
        <input type="hidden" name="editor_key" value="<?= bin2hex(random_bytes(8)) ?>">
        <input type="hidden" name="autosave_editor" value="<?= htmlspecialchars(bms_editor_typed($page, 'autosave_editor', bin2hex(random_bytes(8))), ENT_QUOTES, 'UTF-8') ?>">
        <div class="editor-workspace">
          <div class="editor-primary-column">
            <?php bms_page_title_fields($page); ?>
            <?php bms_dual_editor((string)($page['body'] ?? ''), $page); ?>
          </div>
          <aside class="editor-sidebar-column">
            <?php bms_publish_sidebar($section, $buttonLabel, '', ['mode' => 'new', 'content_type' => 'page']); ?>
            <?php bms_page_url_fields($page, $section); ?>
            <?php bms_page_settings_fields($page); ?>
          </aside>
        </div>
      </form>
      <?php bms_editor_mobile_action_bar($section, 'Save Draft', [
          'mode' => 'new',
          'content_type' => 'page',
          'page' => $page,
      ]); ?>
    </section>
    <?php
}

// The editor goes out whole or not at all: half of it, saved, would drop what the other half held.
ob_start();
bms_admin_header('New Page', [
    ['label' => 'Back to Pages', 'href' => bms_admin_url('pages.php'), 'style' => 'secondary'],
    bms_editor_screen_controls_action('page'),
]);
bms_page_editor_form($page, 'pages/drafts', 'Save Draft');
bms_editor_script_tag();
bms_admin_footer();
