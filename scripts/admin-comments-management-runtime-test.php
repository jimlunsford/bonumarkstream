<?php
/**
 * Admin Comments and Commenter accounts HTTP contract regression test against
 * a disposable install (scripts/fixtures/disposable-site.php).
 *
 * Also: Comments loads its stylesheet and the account screens theirs, as
 * the Commenter accounts place beside Comments. In Trash each comment offers
 * Restore as approved, Restore as pending and Delete permanently, pressed as
 * a browser submits them; deleting asks first, and confirming, for one
 * comment or two, deletes what it names without a PHP warning; a bulk action
 * with nothing selected says so. The status filters hold each count as its
 * own element, and each list has pages of fifty, with the count of all. A
 * comment on a post that was deleted for good says so, without a link.
 * Accounts has a hidden column header row, one list of records with Manage
 * Account and one Actions menu each (Approve Account, Activate Account),
 * separate pending verification and approval counts, account pictures, no
 * table and no creation form; Add Commenter asks password managers not to
 * fill its fields.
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

/** A page as a DOM, to read its lists, menus and forms. */
function bms_comments_test_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/** A node's text, its white space collapsed; '' for no node. */
function bms_comments_test_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/** What a browser sends when $button submits $form: its hidden fields, a repeated name as a list, and the button's own name and value. */
function bms_comments_test_submission(DOMXPath $xpath, DOMElement $form, ?DOMElement $button = null): array
{
    $fields = [];
    foreach ($xpath->query('.//input[@type="hidden"][@name]', $form) as $input) {
        $name = $input->getAttribute('name');
        if (str_ends_with($name, '[]')) {
            $fields[substr($name, 0, -2)][] = $input->getAttribute('value');
        } else {
            $fields[$name] = $input->getAttribute('value');
        }
    }
    if ($button !== null && $button->getAttribute('name') !== '') {
        $fields[$button->getAttribute('name')] = $button->getAttribute('value');
    }
    return $fields;
}

/**
 * The records of the list named $list, keyed by comment id or by the name
 * that labels the record: how many Actions disclosures each has and the
 * disclosure's name, its links by text, and its buttons by accessible name
 * with the form each submits, inside the disclosure and outside it.
 */
function bms_comments_test_records(string $html, string $list): array
{
    $xpath = bms_comments_test_xpath($html);
    $records = [];
    foreach ($xpath->query('//*[@role="list"][@aria-label="' . $list . '"]/*[@role="listitem"]') as $record) {
        $menus = $xpath->query('.//details[summary]', $record);
        $entry = ['menus' => $menus->length, 'summary' => $menus->length === 0 ? '' : bms_comments_test_text($xpath->query('./summary', $menus->item(0))->item(0)), 'outside' => [], 'menu' => [], 'links' => []];
        foreach ($xpath->query('.//form//button[@type="submit"]', $record) as $button) {
            $form = $xpath->query('ancestor::form[1]', $button)->item(0);
            $entry[$xpath->query('ancestor::details', $button)->length > 0 ? 'menu' : 'outside'][bms_comments_test_text($button)] = ['action' => $form->getAttribute('action'), 'fields' => bms_comments_test_submission($xpath, $form, $button)];
        }
        foreach ($xpath->query('.//a[@href]', $record) as $link) {
            $entry['links'][bms_comments_test_text($link)] = $link->getAttribute('href');
        }
        $labelledBy = $record->getAttribute('aria-labelledby');
        $key = $record->hasAttribute('data-comment-id') ? $record->getAttribute('data-comment-id') : bms_comments_test_text($labelledBy === '' ? null : $xpath->query('//*[@id="' . $labelledBy . '"]')->item(0));
        $records[$key] = $entry;
    }
    return $records;
}

/** Press the button named $name on record $key of the list $list, as a browser submits its form. */
function bms_comments_test_press(string $site, array &$cookies, string $html, string $list, string $key, string $name): array
{
    $record = bms_comments_test_records($html, $list)[$key] ?? [];
    $form = $record['outside'][$name] ?? $record['menu'][$name] ?? null;
    if ($form === null) {
        return ['status' => 0, 'headers' => [], 'body' => '', 'location' => ''];
    }
    return bts_request($site, (string)$form['action'], $cookies, $form['fields']);
}

/** The messages of the page's error notices. */
function bms_comments_test_errors(string $html): array
{
    $xpath = bms_comments_test_xpath($html);
    $notices = $xpath->query('//*[contains(concat(" ", normalize-space(@class), " "), " flash ")][contains(concat(" ", normalize-space(@class), " "), " error ")]//p');
    return array_map(static fn(DOMNode $notice): string => bms_comments_test_text($notice), iterator_to_array($notices));
}

/**
 * Whether the page links the stylesheet at $path, such as
 * /assets/admin-comments.css, and the site serves it as CSS: the h=
 * fingerprint of the link is the start of the SHA-256 of the file served.
 */
function bms_comments_test_stylesheet(string $site, string $html, string $path): bool
{
    foreach (bms_comments_test_xpath($html)->query('//link[@rel="stylesheet"][@href]') as $link) {
        $href = $link->getAttribute('href');
        if ((string)parse_url($href, PHP_URL_PATH) !== $path) {
            continue;
        }
        parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
        $jar = [];
        $css = bts_request($site, $href, $jar);
        return $css['status'] === 200 && str_starts_with(bts_header($css, 'Content-Type'), 'text/css') && $css['body'] !== ''
            && ($query['h'] ?? '') === substr(hash('sha256', $css['body']), 0, 16);
    }
    return false;
}

/** The PHP warnings, notices and errors the site's server logged after $offset bytes of its log. */
function bms_comments_test_php_messages(string $root, int $offset): array
{
    clearstatcache(true, $root . '/http.log');
    preg_match_all('/PHP (?:Warning|Notice|Fatal error|Parse error):[^\n]*/', substr((string)@file_get_contents($root . '/http.log'), $offset), $matches);
    return $matches[0];
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Comments Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'stream_published_at_utc_cutover' => '2025-01-01 00:00:00'],
    'accounts' => ['commenter' => 'commenter'],
    // The server logs PHP warnings to its own log, http.log, which the Trash
    // section reads.
    'php_ini' => ['log_errors=1', 'error_log='],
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
// A form that doesn't say what to do with the comments, as one from an
// earlier version, gives them to the other account, as above. The form asks
// (Work 85B): for a commenter, Trash is chosen.
$comments = static function (array $ids) use ($pdo, $prefix): array {
    return array_map(static function (int $id) use ($pdo, $prefix): array {
        $row = bms_comments_test_row($pdo, $prefix, 'comments', $id);
        return [(int)($row['user_id'] ?? 0), $row['status'] ?? ''];
    }, $ids);
};
foreach (['trash' => 'are in Trash, and its other records now belong to', 'reassign' => 'and its other records now belong to'] as $choice => $said) {
    bts_request($site, '/admin/user-new.php', $owner, ['csrf_token' => $token, 'new_commenter_username' => 'leaving', 'new_commenter_display_name' => 'Leaving Fixture', 'new_commenter_email' => 'leaving@example.test', 'new_commenter_password' => 'temporary-cedar-river-42']);
    $leavingId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='leaving'")->fetchColumn();
    $leaving = [];
    foreach (['approved', 'pending', 'trash'] as $status) {
        $seed->execute(['other-post', $posts['other-post'], $leavingId, 'Words of the one who leaves, ' . $status . '.', $status, '2026-01-01 12:00:00', '2026-01-01 12:00:00', '2026-01-01 12:00:00']);
        $leaving[] = (int)$pdo->lastInsertId();
    }
    $page = bts_request($site, '/admin/user-edit.php?id=' . $leavingId, $owner);
    $fields = bts_form_fields($page['body'], 'value="delete_user"');
    bts_expect(($fields['comments_action'] ?? '') === 'trash' && str_contains($page['body'], 'One you restore later shows that account\'s name and picture.'), 'Deleting a commenter offers Trash for its comments, and says whose name one restored later has');
    bts_expect(str_contains($page['body'], 'Its 2 comments move to Trash.') && str_contains($page['body'], 'Its 2 comments stay on the site under the name of the account chosen in the form'), 'The question counts the comments that aren\'t in Trash already');
    $response = bts_request($site, '/admin/user-edit.php?id=' . $leavingId, $owner, ['comments_action' => $choice, 'confirm_username' => 'leaving', 'reassign_to' => (string)$ownerId] + $fields);
    $feedback = bts_request($site, '/admin/users.php', $owner);
    $name = (string)$pdo->query("SELECT display_name FROM `{$prefix}users` WHERE id=" . $ownerId)->fetchColumn();
    bts_expect($response['status'] === 302 && bms_comments_test_row($pdo, $prefix, 'users', $leavingId) === [] && str_contains(html_entity_decode($feedback['body'], ENT_QUOTES), 'Account deleted. Its 2 comments ' . $said . ' ' . $name . '.'), 'The account is deleted, and Admin says what became of its comments: ' . $choice);
    bts_expect($comments($leaving) === array_map(static fn(string $status): array => [$ownerId, $choice === 'trash' ? 'trash' : $status], ['approved', 'pending', 'trash']), 'Its comments, approved, pending and in Trash, are kept under the other account: ' . $choice);
    $shown = bts_request($site, '/comments.php?slug=other-post', $guest)['body'];
    bts_expect(str_contains($shown, 'Words of the one who leaves, approved.') === ($choice === 'reassign') && !str_contains($shown, 'leaves, pending'), 'What a visitor reads of them: ' . $choice);
    $pdo->exec("DELETE FROM `{$prefix}comments` WHERE id IN (" . implode(',', $leaving) . ')');
}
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
// The page shows no registration form then, so the request is crafted,
// with the signed token the registration form carries, so it reaches the
// registration handler.
$registerToken = (string)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/auth.php'; bts_out(bms_form_token('account-register'));");
$crafted = [];
$response = bts_request($site, '/account.php', $crafted, ['csrf_token' => $registerToken, 'action' => 'register', 'username' => 'publicsignup', 'display_name' => 'Public Signup', 'email' => 'public@example.test', 'password' => 'public-signup-orchid-73', 'confirm_password' => 'public-signup-orchid-73', 'role' => 'admin']);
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

// Fifty a page, for each status and for what a search finds, with the count of
// all. The real public submission's date is set, so the order is known.
$pdo->exec("UPDATE `{$prefix}comments` SET created_at='2026-01-01 12:00:00'");
for ($n = 0; $n < 205; $n++) {
    $seed->execute(['other-post', $posts['other-post'], $commenterId, 'Limit fixture ' . $n, 'approved', '2026-04-01 12:00:00', '2026-04-01 12:00:00', '2026-04-01 12:00:00']);
}
$lastId = (int)$pdo->lastInsertId();
$summary = static fn(string $html): string => bms_comments_test_text(bms_comments_test_xpath($html)->query('//p[@class="comments-list-summary"]')->item(0));
$pages = static fn(string $html): array => array_map(static fn(DOMElement $link): string => bms_comments_test_text($link) . ' → ' . $link->getAttribute('href'), iterator_to_array(bms_comments_test_xpath($html)->query('//nav[@aria-label="Comment pages"]//a')));
foreach (['approved', 'pending', 'trash'] as $status) {
    $pdo->prepare("UPDATE `{$prefix}comments` SET status=? WHERE body LIKE 'Limit fixture %'")->execute([$status]);
    $total = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}comments` WHERE status=" . $pdo->quote($status))->fetchColumn();
    foreach (['' => $total, '&q=Limit+fixture' => 205] as $search => $found) {
        $label = ucfirst($status) . ($search === '' ? '' : ' with a search');
        $matching = $search === '' ? '' : ' matching your search';
        $address = '/admin/comments.php?status=' . $status . $search;
        $response = bts_request($site, $address, $owner);
        bts_expect($response['status'] === 200 && bms_comments_test_ids($response['body']) === range($lastId, $lastId - 49), $label . ': the first page lists the newest 50, by ID for equal dates');
        bts_check_same([$summary($response['body']), $pages($response['body'])], ['Comments 1 to 50 of ' . $found . $matching . ' · Newest first', ['Next → ' . $address . '&page=2']], $label . ': what the first page says of itself, and its links');
        $response = bts_request($site, $address . '&page=2', $owner);
        bts_check_same([bms_comments_test_ids($response['body']) === range($lastId - 50, $lastId - 99), $pages($response['body'])], [true, ['Previous → ' . $address, 'Next → ' . $address . '&page=3']], $label . ': the second page lists the next 50, and links the pages beside it');
        foreach (['5', '99', 'x'] as $asked) {
            $response = bts_request($site, $address . '&page=' . $asked, $owner);
            $first = $asked === 'x' ? 1 : 201;
            $ids205 = bms_comments_test_ids($response['body']);
            bts_check($response['status'] === 200 && count($ids205) === ($first === 1 ? 50 : $found - 200) && $ids205[0] === $lastId - $first + 1 && str_starts_with($summary($response['body']), 'Comments ' . $first . ' to '), $label . ': page ' . $asked . ' is ' . ($first === 1 ? 'the first' : 'the last, with comment 201 and older') . ' (' . $summary($response['body']) . ')');
        }
    }
    $filters = bts_links(bts_landmark($response['body'], 'comments-content-filter'));
    $statusLink = array_values(array_filter($filters, static fn(array $link): bool => str_contains($link['href'], 'status=' . $status)))[0];
    bts_expect($total > 200 && str_contains($statusLink['label'], (string)$total), ucfirst($status) . ' count is of all pages');
}
// An action on the second page comes back to it.
$response = bts_request($site, '/admin/comments.php?status=trash&page=2', $owner);
$restored = bms_comments_test_ids($response['body'])[0];
$response = bms_comments_test_press($site, $owner, $response['body'], 'Trash comments', (string)$restored, 'Restore as approved: comment ' . $restored . ' by ' . bms_comments_test_row($pdo, $prefix, 'users', $commenterId)['display_name']);
bts_check_same([$response['location'], bms_comments_test_row($pdo, $prefix, 'comments', $restored)['status']], ['/admin/comments.php?status=trash&page=2', 'approved'], 'An action on the second page: where it leads, and what became of the comment');

// A post that is deleted for good leaves its comments and likes. Admin says
// so, also when a newer post has its address, and its writer's Profile no
// longer counts them.
bts_section('A comment on a post that is deleted for good', static function () use ($site, &$owner, $pdo, $prefix, $seed, $userIds, $ownerId): void {
    $make = static function (string $title) use ($pdo, $prefix, $ownerId): int {
        bms_upsert_database_content(['slug' => 'passing-post', 'title' => $title, 'description' => '', 'body' => 'A post that goes.', 'date' => '2026-01-01', 'stream_created_at' => '2026-01-01 12:00:00'], 'published', 'passing-post.md', $ownerId);
        return (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug='passing-post'")->fetchColumn();
    };
    $pdo->prepare("INSERT INTO `{$prefix}user_profiles` (user_id, about_markdown, now_text, links_json, interests_json, show_comment_count, created_at, updated_at) VALUES (?, '', '', '[]', '[]', 1, NOW(), NOW()) ON DUPLICATE KEY UPDATE show_comment_count = 1")->execute([$userIds['cedarhandle']]);
    $profileCount = static function () use ($site): int {
        $visitor = [];
        return preg_match('#<strong>(\d+)</strong><span>Comment#', bts_request($site, '/profile/cedarhandle', $visitor)['body'], $match) === 1 ? (int)$match[1] : -1;
    };
    $about = static function (int $id) use ($site, &$owner): array {
        $xpath = bms_comments_test_xpath(bts_request($site, '/admin/comments.php?status=approved&q=passing', $owner)['body']);
        $record = $xpath->query('//article[@data-comment-id="' . $id . '"]')->item(0);
        return $record === null ? [] : [bms_comments_test_text($xpath->query('.//p[contains(@class, "comment-record-post")]', $record)->item(0)), array_map(static fn(DOMElement $link): string => $link->getAttribute('href'), iterator_to_array($xpath->query('.//a[contains(@href, "/stream/")]', $record)))];
    };
    $before = $profileCount();
    // The site has kept its posts' ids since before the comments.
    $pdo->exec("UPDATE `{$prefix}migrations` SET ran_at = '2026-04-01 00:00:00' WHERE migration = '0021_durable_post_identity'");
    $goneId = $make('The post that goes');
    $seed->execute(['passing-post', $goneId, $userIds['cedarhandle'], 'Words on the passing post.', 'approved', '2026-05-01 12:00:00', '2026-05-01 12:00:00', '2026-05-01 12:00:00']);
    $commentId = (int)$pdo->lastInsertId();
    $pdo->prepare("INSERT INTO `{$prefix}stream_likes` (post_id, post_slug, visitor_hash, created_at) VALUES (?, 'passing-post', ?, NOW())")->execute([$goneId, hash('sha256', 'a visitor')]);
    bts_check_same([$about($commentId), $profileCount()], [['On: The post that goes (opens in a new tab)', ['/stream/passing-post/', '/stream/passing-post/']], $before + 1], 'While the post is there: what Admin says of it, its links, and that the Profile counts the comment');

    $token = bts_token(bts_request($site, '/admin/content.php', $owner)['body']);
    bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'post_id' => $goneId]);
    $trashId = (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE post_id=" . $goneId)->fetchColumn();
    bts_check_same([$about($commentId)[0] ?? '', $profileCount()], ['On: The post that goes (opens in a new tab)', $before + 1], 'In Trash it is still the same post');
    bts_request($site, '/admin/delete-permanent.php', $owner, ['csrf_token' => $token, 'trash_id' => $trashId]);
    bts_check(bms_comments_test_row($pdo, $prefix, 'posts', $goneId) === [], 'The post is deleted for good');
    $gone = ['On: passing-post. This post was deleted for good.', []];
    bts_check_same([$about($commentId), $profileCount()], [$gone, $before], 'Deleted for good: what Admin says of it, with no link, and the Profile no longer counts the comment');

    $newerId = $make('The newer post');
    $seed->execute(['passing-post', $newerId, $userIds['cedarhandle'], 'Words on the newer post.', 'approved', '2026-05-02 12:00:00', '2026-05-02 12:00:00', '2026-05-02 12:00:00']);
    $newerComment = (int)$pdo->lastInsertId();
    bts_check_same([$about($commentId), $about($newerComment)[1] ?? [], $profileCount()], [$gone, ['/stream/passing-post/', '/stream/passing-post/'], $before + 1], 'A newer post has the address: the earlier comment still has no link, and the newer one has');
    $visitor = [];
    $panel = bts_request($site, '/comments.php?slug=passing-post', $visitor)['body'];
    bts_check(str_contains($panel, 'Words on the newer post.') && !str_contains($panel, 'Words on the passing post.'), 'The newer post shows only its own comment');
    bts_check_same([bms_comments_test_row($pdo, $prefix, 'comments', $commentId)['status'] ?? 'deleted', (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}stream_likes` WHERE post_id=" . $goneId)->fetchColumn()], ['approved', 1], 'The comment and the like are kept');
    // Before v0.8.0 a post got another id each time it was published from
    // Drafts or moved there. A comment from then can be of a post still here.
    $seed->execute(['passing-post', $goneId, $userIds['cedarhandle'], 'Words from long before.', 'approved', '2026-03-01 12:00:00', '2026-03-01 12:00:00', '2026-03-01 12:00:00']);
    bts_check_same([$about((int)$pdo->lastInsertId()), $profileCount()], [['On: passing-post (opens in a new tab)', ['/stream/passing-post/', '/stream/passing-post/']], $before + 2], 'One from before posts kept their ids is not said to be of a post that is gone, keeps its link, and counts');

    // It is of the post from then that has the address, as v0.5.42 showed it
    // (Work 95). One that was made since then had its id from the start.
    $seen = static function (string $slug) use ($site): array {
        $visitor = [];
        $panel = bts_request($site, '/comments.php?slug=' . $slug, $visitor)['body'];
        $card = bts_request($site, '/stream/' . $slug . '/', $visitor)['body'];
        return [array_values(array_filter(['Words from long before.', 'Words on the passing post.', 'Words on the newer post.'], static fn(string $words): bool => str_contains($panel, $words))), preg_match('/([0-9]+) Comments?/', strip_tags($card), $count) === 1 ? (int)$count[1] : -1];
    };
    bts_check_same($seen('passing-post'), [['Words on the newer post.'], 1], 'A post that was made since then has none of those:');
    $made = $pdo->prepare("UPDATE `{$prefix}posts` SET created_at = '2026-02-01 12:00:00' WHERE id = ?");
    $made->execute([$newerId]);
    bts_check_same($seen('passing-post'), [['Words from long before.', 'Words on the newer post.'], 2], 'One from then shows them, and counts them:');
    $links = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles-account.php';
        $links = array_column(bms_account_recent_comments((int)$arguments['id'], 250), 'post_url', 'body');
        bts_out([$links['Words from long before.'] ?? null, $links['Words on the passing post.'] ?? null]);
        PHP, ['id' => $userIds['cedarhandle']]);
    bts_check(str_ends_with((string)$links[0], '/stream/passing-post/#comments') && $links[1] === '', 'and on its writer\'s account such a comment links to that post (' . json_encode($links) . ')');
    // They stay with that post, and nothing stored is changed for it. A draft
    // from then has the address too, as one that was taken out of Trash can.
    $pdo->prepare("UPDATE `{$prefix}posts` SET published_at = '2026-02-01 12:00:00' WHERE id = ?")->execute([$newerId]);
    $columns = implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', array_diff(array_column($pdo->query("SHOW COLUMNS FROM `{$prefix}posts`")->fetchAll(PDO::FETCH_ASSOC), 'Field'), ['id', 'status', 'published_at'])));
    $pdo->prepare("INSERT INTO `{$prefix}posts` (status, published_at, $columns) SELECT 'draft', NULL, $columns FROM `{$prefix}posts` WHERE id = ?")->execute([$newerId]);
    $draftId = (int)$pdo->lastInsertId();
    $stored = static fn(): array => $pdo->query("SELECT id, post_id, post_slug, updated_at FROM `{$prefix}comments` WHERE post_id NOT IN (SELECT id FROM `{$prefix}posts`) ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
    $rows = $stored();
    $move = static function (int $id, string $slug) use ($site, &$owner): void {
        $fields = bts_form_fields(bts_request($site, '/admin/edit.php?id=' . $id, $owner)['body'], 'name="body_markdown"');
        bts_request($site, '/admin/edit.php?id=' . $id, $owner, ['stream_slug' => $slug, 'confirm_slug_change' => '1'] + $fields);
    };
    $both = [['Words from long before.', 'Words on the newer post.'], 2];
    $move($draftId, 'a-draft-from-then');
    bts_request($site, '/admin/publish.php', $owner, ['csrf_token' => $token, 'type' => 'draft', 'post_id' => $draftId, 'file' => 'a-draft-from-then.md']);
    bts_check_same([$seen('passing-post'), $seen('a-draft-from-then')], [$both, [[], 0]], 'A draft from then that had the address as well takes none of them along to another one:');
    $move($newerId, 'moved-on');
    $move($draftId, 'passing-post');
    bts_check_same([$seen('moved-on'), $seen('passing-post')], [$both, [[], 0]], 'At another address the post has them still, and one that gets its old address has none:');
    bts_request($site, '/admin/delete.php', $owner, ['csrf_token' => $token, 'type' => 'published', 'post_id' => $newerId]);
    $inTrash = $seen('passing-post');
    bts_request($site, '/admin/restore.php', $owner, ['csrf_token' => $token, 'trash_id' => (int)$pdo->query("SELECT id FROM `{$prefix}trash` WHERE post_id=" . $newerId)->fetchColumn()]);
    bts_check_same([$inTrash, $seen('moved-on'), $stored()], [[[], 0], $both, $rows], 'nor while the post is in Trash, and back from there it has them. No row of theirs is changed:');
});

bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Comments and account management introduce no migrations');

// The two screens in the Admin shell: each loads its own stylesheet, and
// the account screens are the Commenter accounts place beside Comments.
bts_section('Comments and account screens in the Admin shell', static function () use ($site, &$owner, $commenterId): void {
    foreach ([['/admin/comments.php', '/assets/admin-comments.css'], ['/admin/users.php', '/assets/admin-accounts.css'], ['/admin/user-new.php', '/assets/admin-accounts.css']] as [$screen, $stylesheet]) {
        $page = bts_request($site, $screen, $owner);
        bts_check($page['status'] === 200 && bms_comments_test_stylesheet($site, $page['body'], $stylesheet), $screen . ' loads ' . $stylesheet . ', which the site serves as CSS');
    }
    foreach (['/admin/users.php' => 'page', '/admin/user-new.php' => 'location', '/admin/user-edit.php?id=' . $commenterId => 'location'] as $screen => $current) {
        $xpath = bms_comments_test_xpath(bts_request($site, $screen, $owner)['body']);
        $places = array_map(static fn(DOMElement $link): string => bms_comments_test_text($link) . ($link->hasAttribute('aria-current') ? ' (' . $link->getAttribute('aria-current') . ')' : ''), iterator_to_array($xpath->query('//nav[@aria-label="Comments navigation"]//a')));
        bts_check($places === ['Comments', 'Commenter accounts (' . $current . ')'], $screen . ' marks Commenter accounts as the current place beside Comments (' . implode(', ', $places) . ')');
    }
});

// Comments in Trash: the list, its bulk actions, and the buttons of each
// record, pressed as a browser submits them. Deleting asks first, and the
// confirmation, for one comment or several, deletes what it names.
bts_section('Comments in Trash', static function () use ($site, &$owner, $pdo, $prefix, $root, $seed, $posts, $userIds): void {
    $made = [];
    foreach (['first', 'second', 'third', 'fourth', 'fifth'] as $n => $word) {
        $date = '2026-02-0' . ($n + 1) . ' 12:00:00';
        $seed->execute(['elm-slug', $posts['elm-slug'], $userIds['cedarhandle'], 'Trash menu fixture ' . $word . '.', 'trash', $date, $date, null]);
        $made[$word] = (int)$pdo->lastInsertId();
    }
    $status = static fn(int $id): string => (string)(bms_comments_test_row($pdo, $prefix, 'comments', $id)['status'] ?? 'deleted');
    $context = static fn(int $id): string => 'comment ' . $id . ' by Birch Display';
    $view = '/admin/comments.php?status=trash&q=' . rawurlencode('Trash menu fixture');
    $page = bts_request($site, $view, $owner);
    $records = bms_comments_test_records($page['body'], 'Trash comments');
    $xpath = bms_comments_test_xpath($page['body']);
    bts_expect($page['status'] === 200 && $xpath->query('//*[@role="list"][@aria-label="Trash comments"]')->length === 1 && array_keys($records) === [$made['fifth'], $made['fourth'], $made['third'], $made['second'], $made['first']],
        'The Trash view lists its comments as one list named Trash comments, newest first');
    $options = array_map(static fn(DOMElement $option): string => bms_comments_test_text($option) . ' → ' . $option->getAttribute('value'), iterator_to_array($xpath->query('//select[@name="moderation_action"]/option')));
    bts_check($options === ['Choose action → ', 'Restore as approved → bulk_approve', 'Restore as pending → bulk_pending', 'Delete permanently → bulk_delete'],
        'In Trash the bulk actions are Restore as approved, Restore as pending and Delete permanently (' . implode('; ', $options) . ')');
    $offers = [];
    $expected = [];
    foreach ($records as $id => $record) {
        $offers[$id] = $record['menus'] . ' "' . $record['summary'] . '": ' . implode(', ', array_keys($record['outside'])) . ' | ' . implode(', ', array_keys($record['menu']));
        $expected[$id] = '1 "Actions for ' . $context($id) . '": Restore as approved: ' . $context($id) . ' | Restore as pending: ' . $context($id) . ', Delete permanently: ' . $context($id);
    }
    bts_check($offers === $expected, 'A comment in Trash offers Restore as approved, and an Actions menu named for it with Restore as pending and Delete permanently (' . (reset($offers) ?: 'none') . ')');

    // The bulk form as rendered, with an action chosen and no comment.
    $bulkForm = $xpath->query('//select[@name="moderation_action"]/ancestor::form[1]')->item(0);
    bts_expect($bulkForm instanceof DOMElement, 'The Trash view has its bulk action form');
    $bulk = static function (DOMXPath $xpath, DOMElement $form, string $label, array $chosen): array {
        $fields = bms_comments_test_submission($xpath, $form);
        foreach ($xpath->query('.//select[@name="moderation_action"]/option', $form) as $option) {
            if (bms_comments_test_text($option) === $label) {
                $fields['moderation_action'] = $option->getAttribute('value');
            }
        }
        foreach ($xpath->query('//input[@type="checkbox"][@name="selected[]"][@form="' . $form->getAttribute('id') . '"]') as $box) {
            if (in_array((int)$box->getAttribute('value'), $chosen, true)) {
                $fields['selected'][] = $box->getAttribute('value');
            }
        }
        return [(string)$form->getAttribute('action'), $fields];
    };
    $before = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
    [$action, $fields] = $bulk($xpath, $bulkForm, 'Restore as approved', []);
    $response = bts_request($site, $action, $owner, $fields);
    $errors = bms_comments_test_errors(bts_request($site, $view, $owner)['body']);
    bts_check($response['status'] === 302 && $errors === ['Select at least one comment before applying a bulk action.'] && $before === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(),
        'A bulk action with no comment selected says to select one and changes nothing (' . implode(' ', $errors) . ')');

    $response = bms_comments_test_press($site, $owner, $page['body'], 'Trash comments', (string)$made['first'], 'Restore as approved: ' . $context($made['first']));
    bts_check($response['status'] === 302 && $status($made['first']) === 'approved', 'Restore as approved approves the comment (' . $status($made['first']) . ')');
    $page = bts_request($site, $view, $owner);
    $response = bms_comments_test_press($site, $owner, $page['body'], 'Trash comments', (string)$made['second'], 'Restore as pending: ' . $context($made['second']));
    bts_check($response['status'] === 302 && $status($made['second']) === 'pending', 'Restore as pending returns the comment to Pending (' . $status($made['second']) . ')');

    // Delete permanently asks first; the confirmation deletes what it names.
    clearstatcache(true, $root . '/http.log');
    $logOffset = (int)filesize($root . '/http.log');
    $confirm = static function (array $confirmation, string $question) use ($site, &$owner): array {
        $xpath = bms_comments_test_xpath($confirmation['body']);
        $button = $xpath->query('//form//button[@type="submit"][normalize-space()="Delete permanently"]')->item(0);
        $form = $button === null ? null : $xpath->query('ancestor::form[1]', $button)->item(0);
        if ($confirmation['status'] !== 200 || bms_comments_test_text($xpath->query('//h2[@id="comments_delete_title"]')->item(0)) !== $question || !$form instanceof DOMElement) {
            return ['status' => 0, 'headers' => [], 'body' => '', 'location' => ''];
        }
        return bts_request($site, $form->getAttribute('action'), $owner, bms_comments_test_submission($xpath, $form, $button));
    };
    $page = bts_request($site, $view, $owner);
    $before = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
    $confirmation = bms_comments_test_press($site, $owner, $page['body'], 'Trash comments', (string)$made['third'], 'Delete permanently: ' . $context($made['third']));
    bts_check($confirmation['status'] === 200 && $before === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(), 'Delete permanently first asks to confirm and deletes nothing');
    $response = $confirm($confirmation, 'Permanently delete this comment?');
    bts_check($response['status'] === 302 && $status($made['third']) === 'deleted' && $status($made['fourth']) === 'trash' && $status($made['fifth']) === 'trash',
        'Confirming "Permanently delete this comment?" deletes that comment and no other');
    $page = bts_request($site, $view, $owner);
    $xpath = bms_comments_test_xpath($page['body']);
    $bulkForm = $xpath->query('//select[@name="moderation_action"]/ancestor::form[1]')->item(0);
    [$action, $fields] = $bulkForm instanceof DOMElement ? $bulk($xpath, $bulkForm, 'Delete permanently', [$made['fourth'], $made['fifth']]) : ['', []];
    $before = $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll();
    $confirmation = $action === '' ? ['status' => 0, 'body' => ''] : bts_request($site, $action, $owner, $fields);
    bts_check($confirmation['status'] === 200 && count($fields['selected'] ?? []) === 2 && $before === $pdo->query("SELECT * FROM `{$prefix}comments` ORDER BY id")->fetchAll(), 'Delete permanently for two selected comments asks to confirm and deletes nothing');
    $response = $confirm($confirmation, 'Permanently delete 2 comments?');
    bts_check($response['status'] === 302 && $status($made['fourth']) === 'deleted' && $status($made['fifth']) === 'deleted' && $status($made['first']) === 'approved',
        'Confirming "Permanently delete 2 comments?" deletes both and no other');
    $messages = bms_comments_test_php_messages($root, $logOffset);
    bts_check($messages === [], 'Deleting from Trash, one comment or two, runs without a PHP warning (' . implode(' ', $messages) . ')');
});

// The filters of both screens: each status link names its status and
// holds its count as a separate element.
bts_section('Status filters', static function () use ($site, &$owner, $pdo, $prefix): void {
    $comments = $pdo->query("SELECT status, COUNT(*) FROM `{$prefix}comments` GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    $users = $pdo->query("SELECT status, COUNT(*) FROM `{$prefix}users` GROUP BY status")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ([
        ['/admin/comments.php', 'Comment status filters', ['Approved | ' . (int)($comments['approved'] ?? 0), 'Pending | ' . (int)($comments['pending'] ?? 0), 'Trash | ' . (int)($comments['trash'] ?? 0)]],
        ['/admin/users.php', 'Account status filters', ['All | ' . array_sum(array_map('intval', $users)), 'Active | ' . (int)($users['active'] ?? 0), 'Pending | ' . (int)($users['pending'] ?? 0), 'Inactive | ' . (int)($users['inactive'] ?? 0)]],
    ] as [$screen, $name, $expected]) {
        $xpath = bms_comments_test_xpath(bts_request($site, $screen, $owner)['body']);
        $links = [];
        foreach ($xpath->query('//nav[@aria-label="' . $name . '"]//a') as $link) {
            $links[] = implode(' | ', array_map(static fn(DOMElement $part): string => bms_comments_test_text($part), iterator_to_array($xpath->query('./*', $link))));
        }
        bts_check($links === $expected, $screen . ' filter links hold the status and its count as two elements (' . implode('; ', $links) . ')');
    }
});

// Commenter accounts: the record list, its Actions menus, the pending
// summary, the account pictures, and the separate Add Commenter screen.
bts_section('Commenter accounts', static function () use ($site, &$owner, $pdo, $prefix, $root, $userSeed): void {
    $made = [];
    foreach ([['reviewfixture', 'Review Fixture', 'pending'], ['secondreview', 'Second Review Fixture', 'pending'], ['pausedfixture', 'Paused Fixture', 'inactive'], ['avatarfixture', 'Avatar Fixture', 'active']] as [$username, $displayName, $accountStatus]) {
        $userSeed->execute([$username, $displayName, $username . '@example.test', '2026-01-01 12:00:00', password_hash('disposable-password', PASSWORD_DEFAULT), $accountStatus, null, null]);
        $made[$username] = (int)$pdo->lastInsertId();
    }
    // A picture is shown only from its own folder, media/avatars/ (Work 65H).
    $picture = 'media/avatars/' . $made['avatarfixture'] . '/avatar.png';
    $pictureBytes = (string)base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
    @mkdir(dirname($root . '/' . $picture), 0700, true);
    file_put_contents($root . '/' . $picture, $pictureBytes);
    $pdo->prepare("UPDATE `{$prefix}users` SET avatar_path=?, profile_visibility='private' WHERE id=?")->execute([$picture, $made['avatarfixture']]);
    $accountStatus = static fn(string $username): string => (string)(bms_comments_test_row($pdo, $prefix, 'users', $made[$username])['status'] ?? 'missing');
    $summary = static function (string $html): array {
        $xpath = bms_comments_test_xpath($html);
        return array_map(static fn(DOMNode $part): string => bms_comments_test_text($part), iterator_to_array($xpath->query('//nav[@aria-label="Account status filters"]/preceding-sibling::*[1]/span')));
    };

    $page = bts_request($site, '/admin/users.php', $owner);
    $xpath = bms_comments_test_xpath($page['body']);
    $read = $summary($page['body']);
    bts_check(count($read) === 2 && preg_match('/^Pending verification \d+$/D', $read[0]) === 1 && preg_match('/^Pending approval \d+$/D', $read[1]) === 1,
        'Above the filters, Accounts shows two pending summaries apart, Pending verification and Pending approval, each with a number (' . implode('; ', $read) . ')');
    $header = $xpath->query('//*[@role="list"][@aria-label="Accounts"]/preceding-sibling::*[1]')->item(0);
    $columns = $header === null ? [] : array_map(static fn(DOMNode $column): string => bms_comments_test_text($column), iterator_to_array($xpath->query('./span', $header)));
    bts_check($header instanceof DOMElement && $header->getAttribute('aria-hidden') === 'true' && $columns === ['Account', 'Email', 'Type', 'Status', 'Actions'],
        'Above the accounts, a column header row reads Account | Email | Type | Status | Actions, hidden from assistive technology (' . implode(' | ', $columns) . ')');
    $records = bms_comments_test_records($page['body'], 'Accounts');
    $names = $pdo->query("SELECT display_name FROM `{$prefix}users` ORDER BY display_name, username")->fetchAll(PDO::FETCH_COLUMN);
    bts_check($xpath->query('//*[@role="list"][@aria-label="Accounts"]')->length === 1 && array_keys($records) === $names,
        'The accounts form one list named Accounts, one list item per account, each named by its account (' . count($records) . ' of ' . count($names) . ')');
    $offers = [];
    $expected = [];
    foreach (['reviewfixture' => ['Approve Account', 'Deactivate Account'], 'pausedfixture' => ['Activate Account', 'Move to Pending'], 'avatarfixture' => ['Move to Pending', 'Deactivate Account']] as $username => $labels) {
        $name = bms_comments_test_row($pdo, $prefix, 'users', $made[$username])['display_name'] . ' (@' . $username . ')';
        $record = $records[substr($name, 0, (int)strpos($name, ' (@'))] ?? ['menus' => 0, 'summary' => '', 'outside' => [], 'menu' => [], 'links' => []];
        $offers[$username] = $record['menus'] . ' "' . $record['summary'] . '": ' . implode(', ', array_keys($record['menu'])) . ' | outside: ' . count($record['outside']) . ' | ' . ($record['links']['Manage Account for ' . $name] ?? 'no Manage Account');
        $expected[$username] = '1 "Actions for ' . $name . '": ' . implode(', ', array_map(static fn(string $label): string => $label . ' for ' . $name, $labels)) . ' | outside: 0 | /admin/user-edit.php?id=' . $made[$username];
    }
    bts_check($offers === $expected, 'An account offers Manage Account and one Actions menu, named for it, that holds its status actions (' . implode('; ', $offers) . ')');
    $ownerRecord = $records['Owner'] ?? ['menu' => ['missing' => []], 'outside' => []];
    bts_check($ownerRecord['menu'] === [] && $ownerRecord['outside'] === [], 'The Admin account offers no status action');
    $pictures = [];
    foreach ($xpath->query('//*[@role="list"][@aria-label="Accounts"]/*[@role="listitem"]') as $item) {
        foreach ($xpath->query('.//img', $item) as $image) {
            $pictures[] = bms_comments_test_text($xpath->query('//*[@id="' . $item->getAttribute('aria-labelledby') . '"]')->item(0)) . ': ' . $image->getAttribute('src') . ' "' . $image->getAttribute('alt') . '"';
        }
    }
    // The picture is shown through its copy made without metadata (Work 66C).
    $shown = '/media/_generated/avatars/' . $made['avatarfixture'] . '/avatar-1w.png';
    $jar = [];
    $served = bts_request($site, $shown, $jar);
    $size = $served['status'] === 200 ? @getimagesizefromstring($served['body']) : false;
    bts_check($pictures === ['Avatar Fixture: ' . $shown . ' "Avatar Fixture"'] && is_array($size) && $size[0] === 1 && $size[1] === 1 && $size['mime'] === 'image/png',
        'An account with a profile picture shows it in its record, and the others show none (' . implode('; ', $pictures) . ')');
    $listed = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/auth.php';
        $rows = [];
        foreach (bms_list_users() as $row) {
            $rows[$row['username']] = [array_key_exists('profile_visibility', $row) ? $row['profile_visibility'] : 'missing', array_key_exists('avatar_path', $row) ? $row['avatar_path'] : 'missing'];
        }
        $routes = [];
        foreach (['users.php', 'user-new.php', 'user-edit.php'] as $script) {
            $routes[$script] = bms_admin_route_capability($script);
        }
        bts_out(['rows' => $rows, 'routes' => $routes]);
        PHP);
    $stored = [];
    foreach ($pdo->query("SELECT username, profile_visibility, avatar_path FROM `{$prefix}users`")->fetchAll() as $row) {
        $stored[$row['username']] = [$row['profile_visibility'], $row['avatar_path']];
    }
    ksort($stored);
    $rows = (array)($listed['rows'] ?? []);
    ksort($rows);
    bts_check($rows === $stored && ($rows['avatarfixture'] ?? []) === ['private', $picture], 'The account list carries each account\'s profile visibility and picture');
    bts_check(($listed['routes'] ?? []) === ['users.php' => 'manage_users', 'user-new.php' => 'manage_users', 'user-edit.php' => 'manage_users'], 'Accounts, Add Commenter and the account editor are routes that require managing accounts');

    $response = bms_comments_test_press($site, $owner, $page['body'], 'Accounts', 'Review Fixture', 'Approve Account for Review Fixture (@reviewfixture)');
    $page = bts_request($site, '/admin/users.php', $owner);
    bts_check($response['status'] === 302 && $accountStatus('reviewfixture') === 'active', 'Approve Account makes the pending account active');
    $response = bms_comments_test_press($site, $owner, $page['body'], 'Accounts', 'Paused Fixture', 'Activate Account for Paused Fixture (@pausedfixture)');
    bts_check($response['status'] === 302 && $accountStatus('pausedfixture') === 'active', 'Activate Account makes the inactive account active');

    // Accounts has no table and no creation form; Add Commenter opens one.
    $xpath = bms_comments_test_xpath($page['body']);
    bts_check($xpath->query('//table | //*[contains(concat(" ", normalize-space(@class), " "), " admin-table ")]')->length === 0, 'Accounts lists records, not a table');
    $adds = array_values(array_filter(bts_links($page['body']), static fn(array $link): bool => $link['label'] === 'Add Commenter'));
    bts_check($xpath->query('//input[@name="new_commenter_username"] | //h2[normalize-space()="Add commenter"]')->length === 0 && count($adds) === 1 && $adds[0]['href'] === '/admin/user-new.php',
        'Accounts has no Add commenter form; its Add Commenter action opens the Add Commenter screen');
    $new = bts_request($site, '/admin/user-new.php', $owner);
    $xpath = bms_comments_test_xpath($new['body']);
    bts_check(str_contains($new['body'], 'Commenters can manage their profile and comment on Stream Posts.'), 'Add Commenter says what a commenter can do, and names no setting');
    $form = $xpath->query('//form[.//input[@name="new_commenter_username"]]')->item(0);
    $fields = [];
    foreach (['new_commenter_username', 'new_commenter_display_name', 'new_commenter_email', 'new_commenter_password'] as $field) {
        $input = $xpath->query('//input[@name="' . $field . '"]')->item(0);
        $fields[$field] = $input instanceof DOMElement ? $input->getAttribute('type') . ' ' . $input->getAttribute('autocomplete') . ($input->hasAttribute('data-1p-ignore') ? ' 1p-ignore' : '') . ' lpignore=' . $input->getAttribute('data-lpignore') : 'missing';
    }
    bts_check($form instanceof DOMElement && $form->getAttribute('autocomplete') === 'off' && $fields === [
        'new_commenter_username' => 'text off 1p-ignore lpignore=true',
        'new_commenter_display_name' => 'text off 1p-ignore lpignore=true',
        'new_commenter_email' => 'email off 1p-ignore lpignore=true',
        'new_commenter_password' => 'password new-password 1p-ignore lpignore=true',
    ], 'Add Commenter asks browsers and password managers not to fill its fields, and to treat the password as a new one (' . implode('; ', $fields) . ')');
    $submission = $form instanceof DOMElement ? bms_comments_test_submission($xpath, $form) : [];
    $submission += ['new_commenter_username' => 'formfixture', 'new_commenter_display_name' => 'Form Fixture', 'new_commenter_email' => 'formfixture@example.test', 'new_commenter_password' => 'form-fixture-orchid-58'];
    $response = bts_request($site, '/admin/user-new.php', $owner, $submission);
    $created = $pdo->query("SELECT role, status FROM `{$prefix}users` WHERE username='formfixture'")->fetch();
    bts_check($response['status'] === 302 && is_array($created) && $created['role'] === 'commenter' && $created['status'] === 'active', 'The Add Commenter form, filled in, creates an active commenter');
});

bts_finish('Admin Comments management runtime regression');
