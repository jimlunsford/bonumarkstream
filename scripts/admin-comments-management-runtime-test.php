<?php
/**
 * Admin Comments and Commenter accounts HTTP contract regression test against
 * a disposable install (scripts/fixtures/disposable-site.php).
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

function bms_comments_test_ids(string $html): array
{
    preg_match_all('/<input\b[^>]*name="selected\[\]"[^>]*value="([^"]+)"/', $html, $matches);
    return array_map('intval', $matches[1]);
}

function bms_comments_test_row(PDO $pdo, string $prefix, string $table, int $id): array
{
    if (!in_array($table, ['comments', 'users', 'posts'], true)) {
        throw new RuntimeException('Unexpected fixture table.');
    }
    $statement = $pdo->prepare("SELECT * FROM `{$prefix}{$table}` WHERE id=?");
    $statement->execute([$id]);
    return $statement->fetch() ?: [];
}

function bms_comments_test_account_ids(string $html): array
{
    preg_match_all('/<article\b[^>]*class="account-record"[^>]*>(.*?)<\/article>/s', $html, $records);
    $ids = [];
    foreach ($records[1] as $record) {
        if (!preg_match('/href="[^"]*user-edit\.php\?id=(\d+)"/', $record, $match)) {
            throw new RuntimeException('Account record has no management destination.');
        }
        $ids[] = (int)$match[1];
    }
    return $ids;
}

function bms_comments_test_has_error(string $html): bool
{
    return preg_match('/class="[^"]*flash[^"]*error[^"]*"/', $html) === 1;
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Comments Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'stream_published_at_utc_cutover' => '2025-01-01 00:00:00'],
    'accounts' => ['commenter' => 'commenter'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
bts_expect(!$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'Matching searches run with native PDO prepared statements');
$insertSetting = $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value=VALUES(setting_value)");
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

$owner =& $sessions['owner'];
$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$commenterId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='commenter'")->fetchColumn();
$empty = bts_request($site, '/admin/comments.php', $owner);
$token = bts_token($empty['body']);
foreach (['approved', 'pending', 'trash'] as $status) {
    $response = bts_request($site, '/admin/comments.php?status=' . $status, $owner);
    bts_expect($response['status'] === 200 && bms_comments_test_ids($response['body']) === [] && str_contains(strtolower($response['body']), 'no ' . $status . ' comments'), ucfirst($status) . ' empty state is accurate');
}

// Distinct searchable fields make a missing OR condition observable. All
// data is synthetic, inserted only into this run's random table prefix.
$userSeed = $pdo->prepare("INSERT INTO `{$prefix}users` (username,display_name,email,email_verified_at,password_hash,role,status,created_at,updated_at,verification_token_hash,verification_token_expires_at) VALUES (?,?,?,?,?,'commenter',?,'2026-01-01 12:00:00','2026-01-01 12:00:00',?,?)");
$userIds = ['owner' => $ownerId, 'commenter' => $commenterId];
foreach ([
    ['cedarhandle', 'Birch Display', 'active', true],
    ['approval', 'Approval Fixture', 'pending', true],
    ['verification', 'Verification Fixture', 'pending', false],
    ['inactive', 'Inactive Fixture', 'inactive', true],
] as [$username, $displayName, $status, $verified]) {
    $userSeed->execute([$username, $displayName, $username . '@example.test', $verified ? '2026-01-01 12:00:00' : null, password_hash('disposable-password', PASSWORD_DEFAULT), $status, $verified ? null : hash('sha256', 'fixture-token'), $verified ? null : '2099-01-01 00:00:00']);
    $userIds[$username] = (int)$pdo->lastInsertId();
}
$posts = [];
foreach ([['elm-slug', 'Dahlia title'], ['other-post', 'Other title']] as [$slug, $title]) {
    bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => '', 'body' => 'Synthetic published Stream body.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 12:00:00'], 'published', $slug . '.md', $ownerId);
    $posts[$slug] = (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug=" . $pdo->quote($slug))->fetchColumn();
}
$seed = $pdo->prepare("INSERT INTO `{$prefix}comments` (post_slug,post_id,user_id,body,status,created_at,updated_at,approved_at) VALUES (?,?,?,?,?,?,?,?)");
$ids = [];
$longBody = '<script>window.work30Injected=true</script><img src=x onerror=alert(1)> & "quoted" ' . str_repeat('Long comment without truncation. ', 120) . str_repeat('x', 600) . ' final-body-marker';
foreach ([
    ['approved', 'elm-slug', $userIds['cedarhandle'], 'Amber body marker.', 'approved', '2026-01-01 12:00:00'],
    ['newer', 'other-post', $commenterId, 'Newer approved reply.', 'approved', '2026-01-02 12:00:00'],
    ['pending', 'elm-slug', $userIds['cedarhandle'], 'Pending amber reply.', 'pending', '2026-01-03 12:00:00'],
    ['trash', 'elm-slug', $userIds['cedarhandle'], 'Trashed amber reply.', 'trash', '2026-01-04 12:00:00'],
    ['long', 'other-post', $commenterId, $longBody, 'pending', '2026-01-05 12:00:00'],
] as [$key, $slug, $author, $body, $status, $date]) {
    $seed->execute([$slug, $posts[$slug], $author, $body, $status, $date, $date, $status === 'approved' ? $date : null]);
    $ids[$key] = (int)$pdo->lastInsertId();
}
$commentsBefore = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
$usersBefore = $pdo->query("SELECT * FROM `{$prefix}users` ORDER BY id")->fetchAll();
foreach (['approved' => [$ids['newer'], $ids['approved']], 'pending' => [$ids['long'], $ids['pending']], 'trash' => [$ids['trash']]] as $status => $expected) {
    $response = bts_request($site, '/admin/comments.php?status=' . $status, $owner);
    bts_expect($response['status'] === 200 && bms_comments_test_ids($response['body']) === $expected, ucfirst($status) . ' view preserves status isolation and newest-first ordering');
    $filters = bts_links(bts_landmark($response['body'], 'comments-content-filter'));
    $labels = array_map(static fn(array $link): string => preg_replace('/\s+/', ' ', $link['label']), $filters);
    bts_expect($labels === ['Approved 2', 'Pending 2', 'Trash 1'], ucfirst($status) . ' view shows exact global status counts');
    bts_expect(count(array_filter($filters, static fn(array $link): bool => ($link['aria-current'] ?? '') === 'page')) === 1, ucfirst($status) . ' view exposes the current status to assistive technology');
    $context = bts_links(bts_landmark($response['body'], 'admin-context-nav'));
    foreach (['/admin/comments.php', '/admin/users.php'] as $destination) {
        bts_expect(in_array($destination, array_column($context, 'href'), true), 'Comments contextual navigation retains ' . $destination);
    }
}
$response = bts_request($site, '/admin/comments.php?status=invalid', $owner);
bts_expect(bms_comments_test_ids($response['body']) === [$ids['long'], $ids['pending']], 'Unknown comment status retains pending normalization');
$pending = bts_request($site, '/admin/comments.php?status=pending', $owner);
bts_expect(str_contains($pending['body'], htmlspecialchars($longBody, ENT_QUOTES, 'UTF-8')) && !str_contains($pending['body'], '<script>window.work30Injected'), 'Comment markup is escaped and long text remains complete');
bts_expect(str_contains($pending['body'], 'form="comment-bulk-form"') && str_contains($pending['body'], 'name="selected[]"'), 'Record selection remains associated with the native bulk form');
bts_expect(preg_match('/<label[^>]*for="comments_q"[^>]*>Search comments<\/label>/', $pending['body']) === 1, 'Comment search has an explicit label');
$links = bts_links($pending['body']);
foreach (['/stream/elm-slug/', '/admin/user-edit.php?id=' . $userIds['cedarhandle']] as $destination) {
    bts_expect(in_array($destination, array_column($links, 'href'), true), 'Record retains correct destination ' . $destination);
}

// No known-defect bypass: positive matches must return these exact IDs under
// native prepares. Reusing a placeholder or removing one OR must fail here.
foreach (['approved', 'pending', 'trash'] as $status) {
    $expectedId = $ids[$status];
    foreach (['Amber', 'Birch', 'cedarhandle', 'Dahlia', 'elm-slug', '  aMbEr  ', 'A%ber'] as $query) {
        $response = bts_request($site, '/admin/comments.php?status=' . $status . '&q=' . rawurlencode($query), $owner);
        bts_expect($response['status'] === 200 && bms_comments_test_ids($response['body']) === [$expectedId], ucfirst($status) . ' matching search: ' . $query);
    }
    foreach (['no-such-fixture', "' OR 1=1 --"] as $query) {
        $response = bts_request($site, '/admin/comments.php?status=' . $status . '&q=' . rawurlencode($query), $owner);
        bts_expect($response['status'] === 200 && bms_comments_test_ids($response['body']) === [] && str_contains($response['body'], 'No matching comments.'), ucfirst($status) . ' no-match search is safe: ' . $query);
    }
}
$searched = bts_request($site, '/admin/comments.php?status=trash&q=Amber', $owner);
$filters = bts_links(bts_landmark($searched['body'], 'comments-content-filter'));
bts_expect(count(array_filter($filters, static fn(array $link): bool => str_contains($link['href'], 'q=Amber'))) === 3, 'Status links preserve the active query');
bts_expect($commentsBefore === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(), 'Comment listing and searches preserve every record');

// Account filtering preserves the single Admin among participation accounts.
$expectedUsers = ['all' => [$userIds['approval'], $userIds['cedarhandle'], $commenterId, $userIds['inactive'], $ownerId, $userIds['verification']], 'active' => [$userIds['cedarhandle'], $commenterId, $ownerId], 'pending' => [$userIds['approval'], $userIds['verification']], 'inactive' => [$userIds['inactive']]];
foreach ($expectedUsers as $status => $expected) {
    $response = bts_request($site, '/admin/users.php?status=' . $status, $owner);
    bts_expect($response['status'] === 200 && bms_comments_test_account_ids($response['body']) === $expected, 'Account filter and name ordering: ' . $status);
    $filters = bts_links(bts_landmark($response['body'], 'accounts-content-filter'));
    $labels = array_map(static fn(array $link): string => preg_replace('/\s+/', ' ', $link['label']), $filters);
    bts_expect($labels === ['All 6', 'Active 3', 'Pending 2', 'Inactive 1'], 'Account filter counts: ' . $status);
}
$accounts = bts_request($site, '/admin/users.php', $owner);
bts_expect(str_contains(strtolower($accounts['body']), 'email verification') && str_contains(strtolower($accounts['body']), 'admin approval') && str_contains(strtolower($accounts['body']), 'not verified'), 'Accounts distinguish pending verification, pending approval and verification status');
$links = bts_links($accounts['body']);
foreach (['/admin/user-new.php', '/admin/user-edit.php?id=' . $commenterId, '/profile/commenter'] as $destination) {
    bts_expect(in_array($destination, array_column($links, 'href'), true), 'Accounts retain destination ' . $destination);
}
bts_expect($usersBefore === $pdo->query("SELECT * FROM `{$prefix}users` ORDER BY id")->fetchAll(), 'Account views do not verify emails or activate pending accounts');

foreach ([['pending', 'approve', 'approved'], ['pending', 'pending', 'pending'], ['pending', 'trash', 'trash'], ['pending', 'approve', 'approved'], ['trash', 'pending', 'pending'], ['trash', 'trash', 'trash']] as [$key, $action, $expectedStatus]) {
    $response = bts_request($site, '/admin/comments.php?status=pending&q=Amber', $owner, ['csrf_token' => $token, 'moderation_action' => $action, 'comment_id' => $ids[$key]]);
    $record = bms_comments_test_row($pdo, $prefix, 'comments', $ids[$key]);
    bts_expect($response['status'] === 302 && $response['location'] === '/admin/comments.php?status=pending&q=Amber' && $record['status'] === $expectedStatus, 'Individual ' . $action . ' preserves requested view/query and changes selected ' . $key);
}
$approvedAt = bms_comments_test_row($pdo, $prefix, 'comments', $ids['pending'])['approved_at'];
bts_expect($approvedAt !== null, 'Approval records its timestamp');
foreach (['bulk_approve' => 'approved', 'bulk_pending' => 'pending', 'bulk_trash' => 'trash'] as $action => $status) {
    $response = bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => $token, 'moderation_action' => $action, 'selected' => [$ids['pending'], $ids['trash'], $ids['pending']]]);
    bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'comments', $ids['pending'])['status'] === $status && bms_comments_test_row($pdo, $prefix, 'comments', $ids['trash'])['status'] === $status, $action . ' processes selected IDs and deduplicates duplicates');
}
bts_expect(bms_comments_test_row($pdo, $prefix, 'comments', $ids['pending'])['approved_at'] === $approvedAt, 'Status cycling preserves the original approval timestamp');
$response = bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => $token, 'moderation_action' => 'bulk_trash', 'selected' => [$ids['pending'], $ids['trash']]]);
$feedback = bts_request($site, '/admin/comments.php', $owner);
bts_expect($response['status'] === 302 && !bms_comments_test_has_error($feedback['body']) && bms_comments_test_row($pdo, $prefix, 'comments', $ids['pending'])['status'] === 'trash' && bms_comments_test_row($pdo, $prefix, 'comments', $ids['trash'])['status'] === 'trash', 'Repeated bulk request recognizes already-satisfied targets without false failure');

$response = bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => $token, 'moderation_action' => 'bulk_pending', 'selected' => [$ids['pending'], 999999]]);
$feedback = bts_request($site, '/admin/comments.php', $owner);
bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'comments', $ids['pending'])['status'] === 'pending' && bms_comments_test_has_error($feedback['body']), 'A partially completed bulk status change reports an error alongside its actual outcome');
foreach ([['bulk_approve', []], ['bulk_invalid', [$ids['approved']]], ['invalid', []], ['approve', []]] as [$action, $selected]) {
    $before = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
    $response = bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => $token, 'moderation_action' => $action, 'selected' => $selected, 'comment_id' => 999999]);
    $feedback = bts_request($site, '/admin/comments.php', $owner);
    bts_expect($response['status'] === 302 && bms_comments_test_has_error($feedback['body']) && $before === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(), 'Invalid or empty moderation request reports failure without mutation: ' . $action);
}

$preview = bts_request($site, '/admin/comments.php?status=pending', $owner, ['csrf_token' => $token, 'moderation_action' => 'delete', 'comment_id' => $ids['long']]);
bts_expect($preview['status'] === 200 && str_contains($preview['body'], '&lt;script&gt;') && !str_contains($preview['body'], '<script>window.work30Injected') && bms_comments_test_row($pdo, $prefix, 'comments', $ids['long'])['body'] === $longBody, 'Deletion preview escapes hostile comment excerpts and preserves its target');
$before = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
$confirmation = bts_request($site, '/admin/comments.php?status=trash&q=Amber', $owner, ['csrf_token' => $token, 'moderation_action' => 'delete', 'comment_id' => $ids['trash']]);
bts_expect($confirmation['status'] === 200 && str_contains($confirmation['body'], 'name="confirm_delete" value="1"') && str_contains($confirmation['body'], 'cannot be undone') && $before === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(), 'Initial deletion POST renders explicit native confirmation and deletes nothing');
bts_expect(str_contains($confirmation['body'], 'status=trash&amp;q=Amber'), 'Deletion confirmation retains the originating filter and search');
$response = bts_request($site, '/admin/comments.php?status=trash', $owner, ['csrf_token' => $token, 'moderation_action' => 'delete', 'comment_id' => $ids['trash'], 'confirm_delete' => '1']);
bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'comments', $ids['trash']) === [], 'Confirmed deletion removes the selected trashed comment');
$response = bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => $token, 'moderation_action' => 'delete', 'comment_id' => $ids['approved'], 'confirm_delete' => '1']);
$feedback = bts_request($site, '/admin/comments.php', $owner);
bts_expect($response['status'] === 302 && bms_comments_test_has_error($feedback['body']) && bms_comments_test_row($pdo, $prefix, 'comments', $ids['approved'])['status'] === 'approved', 'Forged confirmed deletion cannot remove an approved comment');
bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => $token, 'moderation_action' => 'trash', 'comment_id' => $ids['pending']]);
$before = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
$confirmation = bts_request($site, '/admin/comments.php?status=trash', $owner, ['csrf_token' => $token, 'moderation_action' => 'bulk_delete', 'selected' => [$ids['pending'], $ids['approved'], 999999]]);
bts_expect($confirmation['status'] === 200 && str_contains($confirmation['body'], 'name="confirm_delete" value="1"') && $before === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(), 'Bulk deletion also requires native confirmation before mutation');
$response = bts_request($site, '/admin/comments.php?status=trash', $owner, ['csrf_token' => $token, 'moderation_action' => 'bulk_delete', 'selected' => [$ids['pending'], $ids['approved'], 999999], 'confirm_delete' => '1']);
$feedback = bts_request($site, '/admin/comments.php?status=trash', $owner);
bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'comments', $ids['pending']) === [] && bms_comments_test_row($pdo, $prefix, 'comments', $ids['approved']) !== [] && bms_comments_test_has_error($feedback['body']), 'Partial bulk deletion reports failure and preserves non-Trash targets');
$response = bts_request($site, '/admin/comments.php?status=trash', $owner, ['csrf_token' => $token, 'moderation_action' => 'bulk_delete', 'selected' => [$ids['approved'], 999999], 'confirm_delete' => '1']);
$feedback = bts_request($site, '/admin/comments.php?status=trash', $owner);
bts_expect($response['status'] === 302 && bms_comments_test_has_error($feedback['body']), 'Zero-completion bulk deletion is an error');

// Preserve the existing owner override: activation verifies email and
// clears tokens. Merely visiting a list never performs that override.
foreach (['approval', 'verification', 'inactive'] as $key) {
    $response = bts_request($site, '/admin/users.php?status=pending', $owner, ['csrf_token' => $token, 'action' => 'set_status', 'user_id' => $userIds[$key], 'status' => 'active', 'return_status' => 'pending', 'role' => 'admin']);
    $record = bms_comments_test_row($pdo, $prefix, 'users', $userIds[$key]);
    bts_expect($response['status'] === 302 && $response['location'] === '/admin/users.php?status=pending' && $record['status'] === 'active' && $record['role'] === 'commenter' && $record['email_verified_at'] !== null && $record['verification_token_hash'] === null, 'Owner activation preserves verification semantics and rejects role escalation: ' . $key);
}
foreach (['pending', 'inactive'] as $status) {
    $response = bts_request($site, '/admin/users.php', $owner, ['csrf_token' => $token, 'action' => 'set_status', 'user_id' => $userIds['approval'], 'status' => $status]);
    bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $userIds['approval'])['status'] === $status, 'Existing account status action preserves ' . $status);
    $response = bts_request($site, '/admin/users.php', $owner, ['csrf_token' => $token, 'action' => 'set_status', 'user_id' => $ownerId, 'status' => $status]);
    $feedback = bts_request($site, '/admin/users.php', $owner);
    bts_expect($response['status'] === 302 && bms_comments_test_has_error($feedback['body']) && bms_comments_test_row($pdo, $prefix, 'users', $ownerId)['status'] === 'active', 'Sole Admin cannot be made ' . $status);
}
foreach (['approve' => 'active', 'deactivate' => 'inactive'] as $action => $status) {
    $response = bts_request($site, '/admin/users.php', $owner, ['csrf_token' => $token, 'action' => $action, 'user_id' => $userIds['approval']]);
    bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $userIds['approval'])['status'] === $status, 'Legacy account action alias remains valid: ' . $action);
}
$response = bts_request($site, '/admin/users.php?status=pending', $owner);
bts_expect($response['status'] === 200 && bms_comments_test_account_ids($response['body']) === [] && str_contains($response['body'], 'No pending accounts.'), 'Empty account status is clearly reported');
$response = bts_request($site, '/admin/users.php', $owner, ['csrf_token' => $token, 'action' => 'approve', 'user_id' => 999999]);
$feedback = bts_request($site, '/admin/users.php', $owner);
bts_expect($response['status'] === 302 && bms_comments_test_has_error($feedback['body']), 'Unknown account action target reports failure');

// Existing account creation/editor endpoints keep fixed commenter roles,
// password hashing and deletion safeguards without redesigning their forms.
$response = bts_request($site, '/admin/user-new.php', $owner, ['csrf_token' => $token, 'new_commenter_username' => 'created', 'new_commenter_display_name' => 'Created Fixture', 'new_commenter_email' => 'created@example.test', 'new_commenter_password' => 'temporary-cedar-river-42', 'role' => 'admin']);
$created = $pdo->query("SELECT * FROM `{$prefix}users` WHERE username='created'")->fetch();
bts_expect($response['status'] === 302 && is_array($created) && $created['role'] === 'commenter' && password_verify('temporary-cedar-river-42', $created['password_hash']), 'Add Commenter creates only a commenter and stores a secure password hash');
$createdId = (int)$created['id'];
$editPath = '/admin/user-edit.php?id=' . $createdId;
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'action' => 'update_account', 'username' => 'created', 'display_name' => 'Edited Fixture', 'email' => 'edited@example.test', 'status' => 'active', 'profile_visibility' => 'private', 'email_verified' => '1', 'role' => 'admin']);
$edited = bms_comments_test_row($pdo, $prefix, 'users', $createdId);
bts_expect($response['status'] === 302 && $edited['display_name'] === 'Edited Fixture' && $edited['role'] === 'commenter' && $edited['profile_visibility'] === 'private' && $edited['password_hash'] === $created['password_hash'], 'Existing account edit preserves fixed role and password while saving authorized fields');
$privateProfile = bts_request($site, '/profile.php?username=created', $guest);
$ownerProfile = bts_request($site, '/profile.php?username=created', $owner);
$publicProfile = bts_request($site, '/profile.php?username=commenter', $guest);
bts_expect($privateProfile['status'] === 404 && $ownerProfile['status'] === 200 && $publicProfile['status'] === 200, 'Public profile visibility preserves private-account protection and owner access');
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'action' => 'reset_password', 'new_password' => 'replacement-summit-river-84', 'confirm_password' => 'different']);
bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $createdId)['password_hash'] === $created['password_hash'], 'Mismatched password confirmation preserves the current hash');
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'action' => 'reset_password', 'new_password' => 'replacement-summit-river-84', 'confirm_password' => 'replacement-summit-river-84']);
bts_expect($response['status'] === 302 && password_verify('replacement-summit-river-84', bms_comments_test_row($pdo, $prefix, 'users', $createdId)['password_hash']), 'Valid existing password reset continues to hash the replacement');
foreach ([['wrong', $ownerId], ['created', $createdId], ['created', 999999]] as [$confirmationName, $reassignId]) {
    $response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'action' => 'delete_user', 'confirm_username' => $confirmationName, 'reassign_to' => $reassignId]);
    bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $createdId) !== [], 'Account deletion rejects invalid confirmation or reassignment: ' . $confirmationName . '/' . $reassignId);
}
$seed->execute(['other-post', $posts['other-post'], $createdId, 'Reassignment fixture.', 'approved', '2026-01-01 12:00:00', '2026-01-01 12:00:00', '2026-01-01 12:00:00']);
$reassignCommentId = (int)$pdo->lastInsertId();
$response = bts_request($site, $editPath, $owner, ['csrf_token' => $token, 'action' => 'delete_user', 'confirm_username' => 'created', 'reassign_to' => $ownerId]);
bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $createdId) === [] && (int)bms_comments_test_row($pdo, $prefix, 'comments', $reassignCommentId)['user_id'] === $ownerId, 'Confirmed account deletion reassigns existing comments before removal');
$response = bts_request($site, '/admin/user-edit.php?id=' . $ownerId, $owner, ['csrf_token' => $token, 'action' => 'delete_user', 'confirm_username' => 'owner', 'reassign_to' => $commenterId]);
bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $ownerId)['role'] === 'admin', 'Sole Admin deletion is rejected by existing editor safeguards');

$securityComments = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
$securityUsers = $pdo->query("SELECT * FROM `{$prefix}users` ORDER BY id")->fetchAll();
$protectedForms = [
    ['/admin/comments.php', ['moderation_action' => 'trash', 'comment_id' => $ids['approved']]],
    ['/admin/comments.php?status=trash', ['moderation_action' => 'bulk_delete', 'selected' => [$ids['approved']], 'confirm_delete' => '1']],
    ['/admin/users.php', ['action' => 'set_status', 'user_id' => $commenterId, 'status' => 'inactive']],
    ['/admin/user-new.php', ['new_commenter_username' => 'forbidden', 'new_commenter_password' => 'forbidden-password']],
    ['/admin/user-edit.php?id=' . $commenterId, ['action' => 'reset_password', 'new_password' => 'forbidden-password', 'confirm_password' => 'forbidden-password']],
];
foreach ($protectedForms as [$path, $form]) {
    foreach ([[], ['csrf_token' => 'invalid']] as $csrfForm) {
        $response = bts_request($site, $path, $owner, $csrfForm + $form);
        bts_expect($response['status'] === 403, $path . ' rejects ' . ($csrfForm === [] ? 'missing' : 'invalid') . ' CSRF');
    }
    $response = bts_request($site, $path, $sessions['commenter'], ['csrf_token' => $token] + $form);
    bts_expect($response['status'] === 403, 'Commenter cannot mutate ' . $path);
    $response = bts_request($site, $path, $guest, ['csrf_token' => $token] + $form);
    bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/login.php'), 'Guest cannot mutate ' . $path);
}
foreach (['/admin/comments.php', '/admin/comments.php?status=trash', '/admin/users.php', '/admin/user-new.php', '/admin/user-edit.php?id=' . $commenterId, '/admin/content.php', '/admin/media.php', '/admin/new.php'] as $path) {
    $response = bts_request($site, $path, $sessions['commenter']);
    bts_expect($response['status'] === 403, 'Commenter cannot enter privileged destination ' . $path);
    $response = bts_request($site, $path, $guest);
    bts_expect($response['status'] === 302 && str_ends_with((string)parse_url($response['location'], PHP_URL_PATH), '/admin/login.php'), 'Guest must authenticate for ' . $path);
}
// A stale token is captured from a real session that has been logged out,
// then presented after a fresh real login, not merely another invalid string.
$expiredToken = $token;
$response = bts_request($site, '/admin/logout.php', $owner, ['csrf_token' => $token]);
bts_expect($response['status'] === 302, 'Owner fixture logs out before stale-token test');
$login = bts_sign_in($site, 'owner');
$owner = $login['cookies'];
$response = bts_request($site, '/admin/comments.php', $owner);
$token = bts_token($response['body']);
bts_expect($token !== $expiredToken && $login['response']['status'] === 302, 'Fresh owner session has a different CSRF token');
foreach ($protectedForms as [$path, $form]) {
    $response = bts_request($site, $path, $owner, ['csrf_token' => $expiredToken] + $form);
    bts_expect($response['status'] === 403, 'Expired owner session token cannot mutate ' . $path);
}
bts_expect($securityComments === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll() && $securityUsers === $pdo->query("SELECT * FROM `{$prefix}users` ORDER BY id")->fetchAll(), 'Rejected access and CSRF requests preserve all comments, roles, status and passwords');

// Registration still requires verification. Mail remains disabled throughout
// this test, so no verification or recovery message leaves the fixture.
$insertSetting->execute(['registration_mode', 'open']);
$insertSetting->execute(['registration_require_email_verification', '1']);
// The page shows no registration form then, so the request is crafted. A
// browser that brings back a session cookie gets a session, and its token
// is good for any form, so this request reaches the registration handler.
$returning = ['bms_session_root' => 'returningvisitor0123456789'];
$publicAccount = bts_request($site, '/account.php', $returning);
$response = bts_request($site, '/account.php', $returning, ['csrf_token' => bts_token($publicAccount['body']), 'action' => 'register', 'username' => 'publicsignup', 'display_name' => 'Public Signup', 'email' => 'public@example.test', 'password' => 'public-signup-orchid-73', 'confirm_password' => 'public-signup-orchid-73', 'role' => 'admin']);
bts_expect($response['status'] === 200 && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}users` WHERE username='publicsignup'")->fetchColumn() === 0, 'Public registration cannot bypass required verification when delivery is unavailable');
// A pending account cannot sign in, and sign-in shows the same message
// for it as for a wrong password or an unknown username.
$loginNotice = static function (string $html): string {
    return preg_match('/<div class="account-notice[^"]*"[^>]*>(.*?)<\/div>/s', $html, $match) === 1 ? trim(html_entity_decode(strip_tags($match[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
};
$wrongPage = bts_request($site, '/account.php', $guest);
$wrong = bts_request($site, '/account.php', $guest, ['csrf_token' => bts_token($wrongPage['body']), 'action' => 'login', 'username' => 'nosuchaccount', 'password' => 'disposable-password']);
$genericNotice = $loginNotice($wrong['body']);
foreach ([['pendingverify', false], ['pendingapproval', true]] as [$username, $verified]) {
    $userSeed->execute([$username, $username, $username . '@example.test', $verified ? '2026-01-01 12:00:00' : null, password_hash('disposable-password', PASSWORD_DEFAULT), 'pending', null, null]);
    $cookies = [];
    $page = bts_request($site, '/account.php', $cookies);
    $response = bts_request($site, '/account.php', $cookies, ['csrf_token' => bts_token($page['body']), 'action' => 'login', 'username' => $username, 'password' => 'disposable-password']);
    $denied = bts_request($site, '/admin/comments.php', $cookies);
    bts_expect($response['status'] === 200 && $denied['status'] === 302 && $genericNotice !== '' && $loginNotice($response['body']) === $genericNotice && !str_contains($response['body'], 'waiting for admin approval') && !str_contains($response['body'], 'verify the account'), 'Public login refuses a ' . ($verified ? 'pending-approval' : 'pending-verification') . ' account with the generic sign-in message');
}

$public = bts_request($site, '/', $guest);
bts_expect($public['status'] === 200 && !str_contains($public['body'], 'assets/admin-comments.css') && !str_contains($public['body'], 'assets/admin-accounts.css') && !str_contains($public['body'], 'assets/admin-shell.css'), 'Public frontend remains separate from Admin presentation assets');
$publicComments = bts_request($site, '/comments.php?slug=elm-slug', $guest);
bts_expect($publicComments['status'] === 200 && str_contains($publicComments['body'], 'Amber body marker.') && !str_contains($publicComments['body'], 'Pending amber reply.') && !str_contains($publicComments['body'], 'Trashed amber reply.'), 'Public comments show approved local replies only');
$commentForm = bts_request($site, '/comments.php?slug=elm-slug', $sessions['commenter']);
$response = bts_request($site, '/comments.php?slug=elm-slug', $sessions['commenter'], ['csrf_token' => bts_token($commentForm['body']), 'slug' => 'elm-slug', 'body' => 'Public submission preservation marker.']);
$submitted = $pdo->query("SELECT * FROM `{$prefix}comments` WHERE body='Public submission preservation marker.'")->fetch();
bts_expect($response['status'] === 200 && is_array($submitted) && (int)$submitted['user_id'] === $commenterId && $submitted['status'] === 'approved', 'Existing public commenter submission and default approval remain operational');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}users` WHERE role='admin'")->fetchColumn() === 1, 'Every account workflow preserves exactly one Admin');

// The screen shows each comment's time, stored in UTC, on the site's clock:
// Indianapolis is four hours behind UTC in summer and five in winter, so
// 03:15 UTC on January 10 is the evening before.
foreach ([['2026-08-05 21:31:50', 'Aug 5, 2026 5:31 PM America/Indiana/Indianapolis', 'summer'], ['2026-01-10 03:15:00', 'Jan 9, 2026 10:15 PM America/Indiana/Indianapolis', 'winter']] as [$stored, $shown, $season]) {
    $pdo->prepare("UPDATE `{$prefix}comments` SET created_at=? WHERE id=?")->execute([$stored, $ids['approved']]);
    $response = bts_request($site, '/admin/comments.php?status=approved', $owner);
    $record = preg_match('#<article [^>]*data-comment-id="' . $ids['approved'] . '"[^>]*>.*?</article>#s', $response['body'], $match) === 1 ? $match[0] : '';
    preg_match('#<time>([^<]*)</time>#', $record, $time);
    bts_check(html_entity_decode($time[1] ?? '', ENT_QUOTES, 'UTF-8') === $shown, 'A ' . $season . ' comment time reads on the site clock in the Comments screen (' . ($time[1] ?? 'no time shown') . ')');
}

// Existing list cap applies independently to each status and matching query.
// Normalize the real public submission date for clock-independent ordering.
$pdo->exec("UPDATE `{$prefix}comments` SET created_at='2026-01-01 12:00:00'");
for ($n = 0; $n < 205; $n++) {
    $seed->execute(['other-post', $posts['other-post'], $commenterId, 'Limit fixture ' . $n, 'approved', '2026-04-01 12:00:00', '2026-04-01 12:00:00', '2026-04-01 12:00:00']);
}
$lastId = (int)$pdo->lastInsertId();
foreach (['approved', 'pending', 'trash'] as $status) {
    $pdo->prepare("UPDATE `{$prefix}comments` SET status=? WHERE body LIKE 'Limit fixture %'")->execute([$status]);
    foreach (['', '&q=Limit%20fixture'] as $search) {
        $response = bts_request($site, '/admin/comments.php?status=' . $status . $search, $owner);
        $shown = bms_comments_test_ids($response['body']);
        bts_expect($response['status'] === 200 && $shown === range($lastId, $lastId - 199), ucfirst($status) . ' preserves the 200-record cap and ID order for equal dates' . ($search === '' ? '' : ' with a matching search'));
    }
    $filters = bts_links(bts_landmark($response['body'], 'comments-content-filter'));
    $statusLink = array_values(array_filter($filters, static fn(array $link): bool => str_contains($link['href'], 'status=' . $status)))[0];
    $total = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}comments` WHERE status=" . $pdo->quote($status))->fetchColumn();
    bts_expect($total > 200 && str_contains($statusLink['label'], (string)$total), ucfirst($status) . ' count includes records beyond the retrieval cap');
}
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Comments and account management introduce no migrations');

bts_finish('Admin Comments management runtime regression');
