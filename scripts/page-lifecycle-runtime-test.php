<?php
/**
 * Page lifecycle HTTP regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 * Includes the Work 32 blocked-publication probe cases as failing assertions.
 * A Page moves to Trash in one transaction, and its Trash copy keeps its
 * text (Work 66D).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Page Lifecycle Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}

require_once $root . '/_bonumark_stream/app/pages.php';
$owner =& $sessions['owner'];
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$commenterId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='commenter'")->fetchColumn();
$row = static function (int $id) use ($pdo, $prefix): ?array {
    $query = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE id=?");
    $query->execute([$id]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
};
$bySlug = static function (string $slug, string $status, string $type = 'page') use ($pdo, $prefix): ?array {
    $query = $pdo->prepare("SELECT * FROM `{$prefix}posts` WHERE slug=? AND status=? AND post_type=?");
    $query->execute([$slug, $status, $type]);
    return $query->fetch(PDO::FETCH_ASSOC) ?: null;
};
$related = static function (int $id) use ($pdo, $prefix): array {
    $data = [];
    foreach (['post_terms', 'revisions'] as $table) {
        $query = $pdo->prepare("SELECT * FROM `{$prefix}{$table}` WHERE post_id=?");
        $query->execute([$id]);
        $rows = array_map('serialize', $query->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $data[$table] = $rows;
    }
    return $data;
};
// Pages keep revisions (Work 65E): a save from the Page editor, and moving a
// Page to drafts, keep the Page as it stood as $added new revisions, and
// every relation it had stays as it was.
$keeps = static function (array $before, array $after, int $added): bool {
    return $after['post_terms'] === $before['post_terms'] && array_values(array_diff($before['revisions'], $after['revisions'])) === []
        && count($after['revisions']) === count($before['revisions']) + $added;
};
$snapshot = static function () use ($pdo, $prefix): array {
    $data = [];
    foreach (['posts', 'post_terms', 'revisions', 'trash'] as $table) {
        $rows = array_map('serialize', $pdo->query("SELECT * FROM `{$prefix}{$table}`")->fetchAll(PDO::FETCH_ASSOC));
        sort($rows);
        $data[$table] = $rows;
    }
    return $data;
};
$fields = static function (string $slug, string $body = 'Original Page body.'): array {
    return ['page_title' => 'Page ' . $slug, 'page_slug' => $slug, 'body_markdown' => $body,
        'page_date' => '2026-01-14', 'page_description' => 'Saved Page description.',
        'page_seo_title' => 'Search title for ' . $slug, 'page_robots' => 'noindex,follow', 'content_kind' => 'page'];
};
$tokenPage = bts_request($site, '/admin/page-new.php', $owner);
$token = bts_token($tokenPage['body']);
$create = static function (array $form, string $status = 'draft') use ($site, &$owner, $token, $row): array {
    $response = bts_request($site, '/admin/page-new.php', $owner, $form + [
        'csrf_token' => $token, 'page_submit_action' => $status === 'published' ? 'publish' : 'draft']);
    // The Page editor addresses the new Page by its id (Work 65F).
    bts_expect($response['status'] === 302 && str_contains($response['location'], 'page-edit.php?id='), 'Real form creates ' . $status . ' Page: ' . $form['page_slug']);
    parse_str((string)parse_url($response['location'], PHP_URL_QUERY), $query);
    $saved = $row((int)($query['id'] ?? 0));
    bts_expect($saved !== null && $saved['post_type'] === 'page' && $saved['status'] === $status, 'Created Page exists in the database');
    return $saved;
};
$editPath = static fn(array $page): string => '/admin/page-edit.php?id=' . (int)$page['id'];
$edit = static function (array $page, array $form, string $action = 'save', array $extra = []) use ($site, &$owner, $token, $editPath): array {
    return bts_request($site, $editPath($page), $owner, $form + $extra + [
        'csrf_token' => $token, 'type' => $page['status'], 'post_id' => (string)$page['id'], 'stream_submit_action' => $action]);
};
$action = static function (string $route, array $page) use ($site, &$owner, $token): array {
    return bts_request($site, '/admin/' . $route . '.php', $owner, [
        'csrf_token' => $token, 'type' => $page['status'], 'post_id' => (string)$page['id']]);
};
$notice = static function (array $response, string $message) use ($site, &$owner): void {
    bts_expect($response['status'] === 302, 'Operation retains its redirect');
    $destination = bts_request($site, $response['location'], $owner);
    bts_expect($destination['status'] === 200 && str_contains($destination['body'], $message), 'Destination shows notice: ' . $message);
};
$expectedExtras = [];
$checkPage = static function (int $id, array $form, string $status, int $authorId, string $createdAt) use ($row, &$expectedExtras): array {
    $saved = $row($id);
    bts_expect($saved !== null && (int)$saved['id'] === $id, 'Page retains original record ID ' . $id);
    bts_expect($saved['post_type'] === 'page' && $saved['status'] === $status && $saved['slug'] === $form['page_slug'], 'Page type, status and slug match the requested transition');
    bts_expect((int)$saved['author_id'] === $authorId && $saved['created_at'] === $createdAt, 'Author identity and original creation timestamp remain intact');
    bts_expect($saved['title'] === $form['page_title'] && trim($saved['content_body']) === trim($form['body_markdown']), 'Title and Markdown body are preserved or updated exactly');
    $metadata = json_decode($saved['content_front_matter'], true, 512, JSON_THROW_ON_ERROR);
    foreach (['description' => 'page_description', 'seo_title' => 'page_seo_title', 'robots' => 'page_robots', 'date' => 'page_date'] as $stored => $field) {
        bts_expect(($metadata[$stored] ?? '') === $form[$field], 'Page metadata preserved: ' . $stored);
    }
    foreach ($expectedExtras[$id] ?? [] as $key => $value) {
        bts_expect(($metadata[$key] ?? null) === $value, 'Saved non-form Page metadata remains intact: ' . $key);
    }
    bts_expect($saved['content_source'] === 'database' && $saved['storage_mode'] === 'database', 'Database remains the runtime source');
    bts_expect($saved['markdown_path'] === 'content/pages/' . ($status === 'published' ? 'published' : 'drafts') . '/' . $form['page_slug'] . '.md', 'Virtual Page path follows the same record');
    return $saved;
};

$form = $fields('lifecycle-page');
$draft = $create($form);
$id = (int)$draft['id'];
$createdAt = $draft['created_at'];
$checkPage($id, $form, 'draft', $ownerId, $createdAt);
$direct = $create($fields('direct-published'), 'published');
bts_expect($direct['published_at'] !== null, 'Direct publication assigns a publication timestamp');
$checkPage((int)$direct['id'], $fields('direct-published'), 'published', $ownerId, $direct['created_at']);

// A historical/imported relation is a database fixture, not a new Page UI feature.
$pdo->prepare("INSERT INTO `{$prefix}revisions` (post_id,slug,title,status,original_filename,content_body,content_source,author_id,created_at) VALUES (?,?,?,?,?,?,'database',?,UTC_TIMESTAMP())")
    ->execute([$id, $draft['slug'], 'Related identity fixture', 'draft', $draft['slug'] . '.md', 'Saved related body.', $ownerId]);
$relations = $related($id);
$form['body_markdown'] = "# Changed draft\n\nContent retained across publication.";
$form['page_title'] = 'Changed draft title';
$notice($edit($draft, $form), 'Draft page saved.');
$draft = $checkPage($id, $form, 'draft', $ownerId, $createdAt);
bts_expect($keeps($relations, $related($id), 1), 'Draft editing preserves category relationship and existing related identity, and keeps one revision');

$expectedExtras[$id] = ['tags' => ['Imported tag'], 'featured_media' => 'media/page-fixture.jpg',
    'media_gallery' => ['media/page-fixture.jpg', 'media/page-second.jpg'], 'import_note' => 'Retained source metadata'];
$metadata = array_replace(json_decode($draft['content_front_matter'], true, 512, JSON_THROW_ON_ERROR), $expectedExtras[$id]);
$pdo->prepare("UPDATE `{$prefix}posts` SET content_front_matter=?,content_hash=? WHERE id=?")
    ->execute([json_encode($metadata, JSON_UNESCAPED_SLASHES), hash('sha256', $draft['content_body'] . "\n" . json_encode($metadata, JSON_UNESCAPED_SLASHES)), $id]);
bms_sync_post_terms($id, ['category' => 'Page', 'tags' => ['Imported tag']]);

$relations = $related($id);

// These are the blocked Work 32 probe operations, now hard pass/fail assertions.
$response = $action('page-publish', $draft);
bts_expect($row($id) !== null && $row($id)['status'] === 'published', 'Dedicated publication keeps the original Page row (Work 32 negative control)');
$notice($response, 'Page published.');
$published = $checkPage($id, $form, 'published', $ownerId, $createdAt);
$publishedAt = $published['published_at'];
bts_expect($publishedAt !== null && $related($id) === $relations, 'Publication sets time and preserves related identity');
$notice($action('page-unpublish', $published), 'back to drafts.');
$draft = $checkPage($id, $form, 'draft', $ownerId, $createdAt);
bts_expect($draft['published_at'] === $publishedAt && $keeps($relations, $related($id), 1), 'Unpublishing preserves first publication time and related records, and keeps the published Page as a revision');
$relations = $related($id);
$notice($edit($draft, $form, 'publish'), 'Page published.');
$published = $checkPage($id, $form, 'published', $ownerId, $createdAt);
bts_expect($published['published_at'] === $publishedAt && $keeps($relations, $related($id), 1), 'Editor publication preserves ID relationships and first publication time, and keeps the draft as a revision');
$relations = $related($id);

$form['body_markdown'] = 'Updated published Page body.';
$form['page_description'] = 'Updated description.';
$form['page_seo_title'] = 'Updated search title';
$form['page_robots'] = 'index,follow';
$notice($edit($published, $form), 'Updated page.');
$published = $checkPage($id, $form, 'published', $ownerId, $createdAt);
bts_expect($keeps($relations, $related($id), 1), 'Published edit preserves existing relations and keeps one revision');
$relations = $related($id);

$before = $snapshot();
$renamed = array_replace($form, ['page_slug' => 'renamed-published-page']);
$notice($edit($published, $renamed), 'Confirm the live URL change');
bts_expect($snapshot() === $before, 'Unacknowledged live URL change preserves all content records');
$notice($edit($published, $renamed, 'save', ['confirm_slug_change' => '1']), 'Updated page.');
$published = $checkPage($id, $renamed, 'published', $ownerId, $createdAt);
bts_expect($bySlug($form['page_slug'], 'published') === null && $keeps($relations, $related($id), 1), 'Published slug change moves URL without replacing ID or relationships, and keeps one revision');
$form = $renamed;
$editor = bts_request($site, $editPath($published), $owner);
bts_expect(str_contains($editor['body'], '/pages/renamed-published-page/'), 'Editor View Page points to the new public URL');
$preview = bts_request($site, '/admin/preview.php?id=' . $id, $owner);
bts_expect($preview['status'] === 200 && str_contains($preview['body'], $form['body_markdown']), 'Saved Page preview reads the same content');
$public = bts_request($site, '/page.php?slug=renamed-published-page', $guest);
bts_expect($public['status'] === 200 && str_contains($public['body'], $form['body_markdown']) && str_contains($public['body'], 'index,follow'), 'Public Page renders body and indexing metadata after rename');
$oldPublic = bts_request($site, '/page.php?slug=lifecycle-page', $guest);
bts_expect($oldPublic['status'] === 404, 'Old Page URL retains existing not-found semantics');
$home = bts_request($site, '/', $guest);
bts_expect($home['status'] === 200 && !str_contains($home['body'], $form['body_markdown']), 'Page content stays out of the Stream frontend');

$slugForm = $fields('draft-slug-before');
$slugDraft = $create($slugForm);
$slugId = (int)$slugDraft['id'];
$slugForm['page_slug'] = 'draft-slug-after';
$notice($edit($slugDraft, $slugForm), 'Draft page saved.');
$slugDraft = $checkPage($slugId, $slugForm, 'draft', $ownerId, $slugDraft['created_at']);
bts_expect($bySlug('draft-slug-before', 'draft') === null, 'Draft slug change leaves no replacement/duplicate old row');

// Existing form collisions select a unique suffix; they do not overwrite.
$targetBefore = $row((int)$direct['id']);
$duplicate = $create($fields('direct-published'));
bts_expect($duplicate['slug'] === 'direct-published-2' && $row((int)$direct['id']) === $targetBefore, 'Creation retains duplicate-slug suffixing and preserves target Page');
$collisionForm = array_replace($slugForm, ['page_slug' => 'direct-published']);
$notice($edit($slugDraft, $collisionForm), 'Draft page saved.');
$collisionForm['page_slug'] = 'direct-published-3';
$slugDraft = $checkPage($slugId, $collisionForm, 'draft', $ownerId, $slugDraft['created_at']);
bts_expect($row((int)$direct['id']) === $targetBefore, 'Editing a conflicting slug cannot overwrite target Page');

// Legacy/import data may contain the same slug in different statuses.
$collisionDraft = $create($fields('collision-draft'));
$collisionPublished = $create($fields('collision-published'), 'published');
$pdo->prepare("UPDATE `{$prefix}posts` SET slug=?,markdown_path=? WHERE id=?")
    ->execute(['collision-draft', 'content/pages/published/collision-draft.md', $collisionPublished['id']]);
$collisionPublished = $row((int)$collisionPublished['id']);
$before = $snapshot();
$notice($action('page-publish', $collisionDraft), 'A published page already uses this slug.');
bts_expect($snapshot() === $before, 'Dedicated publish rejects occupied destination without changing either Page');
$notice($action('page-unpublish', $collisionPublished), 'A draft page already uses this slug.');
bts_expect($snapshot() === $before, 'Dedicated unpublish rejects occupied destination without changing either Page');

// HTTP-supplied IDs and authors must not replace trusted route identity.
$otherBefore = $row((int)$direct['id']);
$notice($edit($published, $form, 'save', ['post_id' => $direct['id'], 'id' => $direct['id'], 'author_id' => $commenterId]), 'Updated page.');
$published = $checkPage($id, $form, 'published', $ownerId, $createdAt);
bts_expect($row((int)$direct['id']) === $otherBefore, 'Forged request identity does not alter unrelated Page');

// Real SQL failures, no application hooks or stubbed persistence. The term
// INSERT failure occurs after posts UPDATE and term DELETE. Rename back
// before comparison so an exact snapshot detects missing rollback.
$failureDraftForm = $fields('failure-draft');
$failureDraft = $create($failureDraftForm);
$failurePublishedForm = $fields('failure-published');
$failurePublished = $create($failurePublishedForm, 'published');
$failures = [
    ['publish before update', 'posts', 'date_published', static fn() => $action('page-publish', $failureDraft), 'Publish failed.'],
    ['publish after update', 'post_terms', 'is_primary', static fn() => $action('page-publish', $failureDraft), 'Publish failed.'],
    ['unpublish after update', 'post_terms', 'is_primary', static fn() => $action('page-unpublish', $failurePublished), 'Unpublish failed.'],
    ['editor publication after update', 'post_terms', 'is_primary', static fn() => $edit($failureDraft, array_replace($failureDraftForm, ['body_markdown' => 'Must roll back.']), 'publish'), 'Save failed.'],
    ['draft slug after update', 'post_terms', 'is_primary', static fn() => $edit($failureDraft, array_replace($failureDraftForm, ['page_slug' => 'failure-renamed-draft', 'body_markdown' => 'Must roll back.'])), 'Save failed.'],
    ['published edit after update', 'post_terms', 'is_primary', static fn() => $edit($failurePublished, array_replace($failurePublishedForm, ['body_markdown' => 'Must roll back.'])), 'Save failed.'],
    ['published slug after update', 'post_terms', 'is_primary', static fn() => $edit($failurePublished, array_replace($failurePublishedForm, ['page_slug' => 'failure-renamed-published']), 'save', ['confirm_slug_change' => '1']), 'Save failed.'],
];
foreach ($failures as [$label, $table, $column, $request, $message]) {
    $before = $snapshot();
    clearstatcache(true, $root . '/http.log');
    $logOffset = filesize($root . '/http.log');
    $pdo->exec("ALTER TABLE `{$prefix}{$table}` RENAME COLUMN `{$column}` TO `page_test_unavailable_column`");
    try {
        $response = $request();
    } finally {
        $pdo->exec("ALTER TABLE `{$prefix}{$table}` RENAME COLUMN `page_test_unavailable_column` TO `{$column}`");
    }
    $notice($response, $message);
    $newLog = substr(file_get_contents($root . '/http.log'), $logOffset);
    bts_expect(str_contains($newLog, 'Bonumark Stream admin error') && str_contains($newLog, $column), $label . ': real SQL failure was logged');
    bts_expect($snapshot() === $before, $label . ': complete original rows and related records survive unchanged');
}
$notice($action('page-publish', $failureDraft), 'Page published.');
bts_expect($row((int)$failureDraft['id'])['status'] === 'published', 'Page remains usable after failed attempts');

$before = $snapshot();
foreach (['page_title', 'body_markdown'] as $required) {
    $invalid = array_replace($form, [$required => '']);
    $response = $edit($published, $invalid);
    $notice($response, $required === 'page_title' ? 'Page title is required.' : 'Page body cannot be empty.');
    bts_expect($snapshot() === $before, 'Required-field failure preserves original Page: ' . $required);
}

$protected = [
    ['/admin/page-new.php', $fields('unauthorized-page') + ['page_submit_action' => 'publish']],
    [$editPath($published), $form + ['stream_submit_action' => 'save']],
    ['/admin/page-publish.php', ['post_id' => (string)$slugDraft['id']]],
    ['/admin/page-unpublish.php', ['post_id' => (string)$published['id']]],
    ['/admin/page-delete.php', ['post_id' => (string)$published['id'], 'type' => 'published']],
    ['/admin/page-restore.php', ['trash_id' => '1']],
    ['/admin/page-delete-permanent.php', ['empty_page_trash' => '1']],
];
foreach ($protected as [$path, $formData]) {
    foreach (['guest', 'commenter', 'bad-csrf'] as $actor) {
        $cookies = $actor === 'guest' ? [] : ($actor === 'commenter' ? $sessions['commenter'] : $owner);
        $response = bts_request($site, $path, $cookies, $formData + ['csrf_token' => $actor === 'bad-csrf' ? 'invalid' : $token]);
        bts_expect($response['status'] === ($actor === 'guest' ? 302 : 403), $actor . ' cannot mutate through ' . $path);
        bts_expect($snapshot() === $before, 'Rejected request leaves content unchanged');
    }
}
foreach (['/admin/page-new.php', $editPath($published), '/admin/pages.php'] as $path) {
    foreach (['guest', 'commenter'] as $actor) {
        $cookies = $actor === 'guest' ? [] : $sessions['commenter'];
        $response = bts_request($site, $path, $cookies);
        bts_expect($response['status'] === ($actor === 'guest' ? 302 : 403), $actor . ' cannot read Page administration');
    }
}
foreach (['page-publish', 'page-unpublish', 'page-delete', 'page-restore', 'page-delete-permanent'] as $route) {
    $response = bts_request($site, '/admin/' . $route . '.php', $owner);
    bts_expect($response['status'] === 403 && $snapshot() === $before, 'GET without POST CSRF cannot invoke ' . $route);
}

// Stream creation/publication still uses its existing frontend and handler.
$composer = bts_request($site, '/?compose=1', $owner);
preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $requestKey);
bts_expect(isset($requestKey[1]), 'Stream frontend retains its request guard');
$streamResponse = bts_request($site, '/admin/quick-post.php', $owner, [
    'csrf_token' => bts_token($composer['body']), 'composer_request_key' => html_entity_decode($requestKey[1], ENT_QUOTES, 'UTF-8'),
    'stream_title' => 'Stream isolation fixture', 'stream_slug' => 'stream-isolation-fixture', 'stream_body' => 'Separate Stream body.',
    'stream_submit_action' => 'continue', 'return_to' => $base . '/']);
$stream = $bySlug('stream-isolation-fixture', 'draft', 'stream');
bts_expect($streamResponse['status'] === 302 && $stream !== null, 'Stream draft creation still works');
$streamId = (int)$stream['id'];
$before = $snapshot();
$pageAttack = bts_request($site, '/admin/page-edit.php?type=draft&file=stream-isolation-fixture.md', $owner, $fields('stream-isolation-fixture') + ['csrf_token' => $token]);
bts_expect($pageAttack['status'] === 404 && $snapshot() === $before, 'Page editor cannot address a Stream record');
$pageById = bts_request($site, '/admin/page-edit.php?id=' . $streamId, $owner, $fields('stream-isolation-fixture') + ['csrf_token' => $token, 'type' => 'draft', 'post_id' => (string)$streamId]);
bts_expect($pageById['status'] === 404 && $snapshot() === $before, 'Page editor cannot address a Stream record by its id');
$notice($action('page-publish', $stream), 'Draft page not found.');
bts_expect($snapshot() === $before, 'Page publisher cannot address a Stream record');
$streamResponse = bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'file' => 'stream-isolation-fixture.md']);
bts_expect($streamResponse['status'] === 302 && $row($streamId)['status'] === 'published' && $row($streamId)['post_type'] === 'stream', 'Dedicated Stream publication preserves its original identity');
$streamBefore = $row($streamId);

// The shared upsert must continue rejecting invented or cross-type identity.
foreach (['missing', 'stream'] as $kind) {
    $bad = bms_database_content_page_for_status(bms_database_row_to_content_page($published), 'draft', 'page');
    $bad['id'] = $bad['post_id'] = $kind === 'missing' ? 2147483647 : $streamId;
    $before = $snapshot();
    $error = '';
    try { bms_upsert_database_content($bad, 'pages/drafts', 'forged.md', $ownerId); }
    catch (RuntimeException $e) { $error = $e->getMessage(); }
    bts_expect(str_contains($error, $kind === 'missing' ? 'will not recreate' : 'different content type'), 'Shared guard rejects ' . $kind . ' identity');
    bts_expect($snapshot() === $before, 'Shared guard failure performs no content write');
}

// Trusted-source checks protect against stale saves and cross-record writes.
$original = bms_find_database_content_by_markdown_path('pages/published', $published['slug'] . '.md');
$updated = bms_database_content_page_for_status($original, 'draft', 'page');
foreach (['stale', 'missing', 'stream'] as $kind) {
    $badOriginal = $original;
    if ($kind === 'stale') { $badOriginal['content_hash'] = str_repeat('0', 64); }
    else { $badOriginal['id'] = $badOriginal['post_id'] = $kind === 'missing' ? 2147483647 : $streamId; }
    $before = $snapshot();
    $error = '';
    try { bms_update_existing_page($badOriginal, $updated, 'pages/drafts', $updated['slug'] . '.md'); }
    catch (RuntimeException $e) { $error = $e->getMessage(); }
    bts_expect($error !== '' && $snapshot() === $before && !$pdo->inTransaction(), 'Page helper rejects ' . $kind . ' source without changing content');
}

// Caller-owned transactions remain owned by the caller on success or failure.
$before = $snapshot();
$pdo->beginTransaction();
try {
    $pdo->prepare("UPDATE `{$prefix}posts` SET title=? WHERE id=?")->execute(['Outer transaction value', $direct['id']]);
    bms_update_existing_page($original, $updated, 'pages/drafts', $updated['slug'] . '.md');
    bts_expect($pdo->inTransaction() && $row($id)['status'] === 'draft', 'Nested Page update preserves caller transaction and original ID');
    bts_expect($row((int)$direct['id'])['title'] === 'Outer transaction value', 'Nested success preserves the outer write');
} finally { if ($pdo->inTransaction()) { $pdo->rollBack(); } }
bts_expect($snapshot() === $before, 'Caller rollback reverses the nested successful Page update');

$pdo->exec("ALTER TABLE `{$prefix}post_terms` RENAME COLUMN is_primary TO page_test_unavailable_column");
try {
    $pdo->beginTransaction();
    try {
        $pdo->prepare("UPDATE `{$prefix}posts` SET title=? WHERE id=?")->execute(['Outer failure value', $direct['id']]);
        $outer = $snapshot();
        $error = '';
        try { bms_update_existing_page($original, $updated, 'pages/drafts', $updated['slug'] . '.md'); }
        catch (Throwable $e) { $error = $e->getMessage(); }
        bts_expect(str_contains($error, 'is_primary'), 'Nested update reaches the real term INSERT failure');
        bts_expect($pdo->inTransaction() && $snapshot() === $outer, 'Nested failure rolls back only the Page update and preserves the outer write');
    } finally { if ($pdo->inTransaction()) { $pdo->rollBack(); } }
} finally { $pdo->exec("ALTER TABLE `{$prefix}post_terms` RENAME COLUMN page_test_unavailable_column TO is_primary"); }
bts_expect($snapshot() === $before, 'Outer rollback and schema restoration leave all content unchanged');

$nullAuthorForm = $fields('null-author');
$nullAuthor = $create($nullAuthorForm);
$pdo->prepare("UPDATE `{$prefix}posts` SET author_id=NULL WHERE id=?")->execute([$nullAuthor['id']]);
$notice($action('page-publish', $nullAuthor), 'Page published.');
bts_expect($row((int)$nullAuthor['id'])['author_id'] === null, 'Publication preserves an existing NULL author rather than assigning the current Admin');

$trash = $create($fields('page-trash-fixture'));
$trashId = (int)$trash['id'];
$notice($action('page-delete', $trash), 'Moved page');
$query = $pdo->prepare("SELECT * FROM `{$prefix}trash` WHERE slug=? AND original_status='page_draft'");
$query->execute(['page-trash-fixture']);
$trashed = $query->fetch(PDO::FETCH_ASSOC);
bts_expect($row($trashId) === null && $trashed && trim($trashed['content_body']) === 'Original Page body.', 'Page Trash retains its existing body-preservation behavior');
$trashList = bts_request($site, '/admin/pages.php?status=trash', $owner);
bts_expect($trashList['status'] === 200 && str_contains($trashList['body'], 'page-trash-fixture'), 'Page Trash remains discoverable');

// Work 66D: a Page moves to Trash in one transaction. A guard table that
// holds the Page's row makes its removal fail after its Trash copy is
// written: nothing changes, so no Trash copy is left beside the Page and
// the Page keeps its terms.
$trashCopies = static function (string $slug) use ($pdo, $prefix): array {
    $query = $pdo->prepare("SELECT * FROM `{$prefix}trash` WHERE slug=?");
    $query->execute([$slug]);
    return $query->fetchAll(PDO::FETCH_ASSOC);
};
$termCount = static function (int $id) use ($pdo, $prefix): int {
    $query = $pdo->prepare("SELECT COUNT(*) FROM `{$prefix}post_terms` WHERE post_id=?");
    $query->execute([$id]);
    return (int)$query->fetchColumn();
};
$held = $create($fields('page-trash-held'));
bms_sync_post_terms((int)$held['id'], ['category' => 'Page', 'tags' => ['Held tag']]);
$heldTerms = $termCount((int)$held['id']);
$guard = $prefix . 'page_trash_guard';
$pdo->exec("CREATE TABLE `{$guard}` (post_id BIGINT UNSIGNED PRIMARY KEY, FOREIGN KEY (post_id) REFERENCES `{$prefix}posts` (id)) ENGINE=InnoDB");
try {
    $pdo->prepare("INSERT INTO `{$guard}` (post_id) VALUES (?)")->execute([(int)$held['id']]);
    $notice($action('page-delete', $held), 'Move to trash failed');
    bts_check($row((int)$held['id']) === $held && $heldTerms > 0 && $termCount((int)$held['id']) === $heldTerms && $trashCopies('page-trash-held') === [],
        'When a Page cannot be removed, Move to Trash changes nothing: the Page keeps its row and its ' . $heldTerms . ' terms, and no Trash copy is left (' . count($trashCopies('page-trash-held')) . ' copies, ' . $termCount((int)$held['id']) . ' terms)');
} finally {
    $pdo->exec("DROP TABLE IF EXISTS `{$guard}`");
}
$notice($action('page-delete', $held), 'Moved page');
bts_check($row((int)$held['id']) === null && count($trashCopies('page-trash-held')) === 1, 'Once nothing holds it, the Page moves to Trash');

// The Trash copy keeps the Page's text. A key that refuses a Trash copy
// naming the Page makes the copy with its text fail: the Page stays where
// it was, and no copy without its text takes its place.
$kept = $create($fields('page-trash-kept', 'Text kept through Trash.'));
$refuse = $prefix . 'page_trash_refuse';
$pdo->exec("CREATE TABLE `{$refuse}` (id BIGINT UNSIGNED PRIMARY KEY) ENGINE=InnoDB");
$pdo->exec('SET FOREIGN_KEY_CHECKS=0');
$pdo->exec("ALTER TABLE `{$prefix}trash` ADD CONSTRAINT `{$prefix}trash_refuse` FOREIGN KEY (post_id) REFERENCES `{$refuse}` (id)");
$pdo->exec('SET FOREIGN_KEY_CHECKS=1');
try {
    $notice($action('page-delete', $kept), 'Move to trash failed');
    $copies = $trashCopies('page-trash-kept');
    bts_check($row((int)$kept['id']) === $kept && $copies === [],
        'When its Trash copy cannot keep its text, a Page is not moved to Trash and no copy without its text is written (' . count($copies) . ' copies'
        . ($copies === [] ? '' : ', text ' . bts_show($copies[0]['content_body'] ?? null)) . ')');
} finally {
    $pdo->exec("ALTER TABLE `{$prefix}trash` DROP FOREIGN KEY `{$prefix}trash_refuse`");
    $pdo->exec("DROP TABLE IF EXISTS `{$refuse}`");
}
$notice($action('page-delete', $row((int)$kept['id']) ?? $kept), 'Moved page');
$copies = $trashCopies('page-trash-kept');
bts_check(count($copies) === 1 && trim((string)$copies[0]['content_body']) === 'Text kept through Trash.', 'Its Trash copy then keeps its text');

// Restoring a Page from Trash gives it back its old id when no row holds that
// id; when a row does, the Page gets a new id, as before.
$restoreFromTrash = static function (array $trashed) use ($site, &$owner, $token, $notice, $bySlug): ?array {
    $notice(bts_request($site, '/admin/page-restore.php', $owner, ['csrf_token' => $token, 'trash_id' => (string)$trashed['id']]), 'Restored page');
    return $bySlug('page-trash-fixture', 'draft');
};
bts_check((int)($trashed['post_id'] ?? 0) === $trashId, 'Page Trash keeps the Page id');
$restored = $restoreFromTrash($trashed);
bts_expect($restored !== null, 'The restored Page is a draft again');
bts_check((int)$restored['id'] === $trashId, 'Restoring a Page gives it back its old id');
bts_expect($restored !== null && trim((string)$restored['content_body']) === 'Original Page body.' && $restored['title'] === 'Page page-trash-fixture', 'The restored Page keeps its content');
$notice($action('page-delete', $restored), 'Moved page');
$query->execute(['page-trash-fixture']);
$trashedAgain = $query->fetch(PDO::FETCH_ASSOC);
$pdo->prepare("INSERT INTO `{$prefix}posts` (id, title, slug, status, post_type, content_body, created_at, updated_at) VALUES (?, 'Holds the id', 'holds-the-id', 'draft', 'stream', 'Holds the id.', NOW(), NOW())")->execute([$trashId]);
$restoredAgain = $restoreFromTrash($trashedAgain);
bts_expect($restoredAgain !== null && (int)$restoredAgain['id'] !== $trashId && (int)$restoredAgain['id'] > 0, 'A Page whose old id another row holds is restored with a new id');
bts_expect(($row($trashId)['slug'] ?? '') === 'holds-the-id', 'The row holding the id is unchanged');
$pdo->prepare("DELETE FROM `{$prefix}posts` WHERE id=?")->execute([$trashId]);
bts_expect($row($streamId) === $streamBefore, 'Page lifecycle and Trash do not change Stream content');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Page correction introduces no migration');

bts_finish('Page lifecycle runtime regression');
