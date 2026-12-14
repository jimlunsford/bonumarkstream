<?php
/**
 * Admin times (Work 54): every Admin screen shows a stored time in the
 * site's timezone, through bms_format_stored_datetime().
 *
 * The database stores times in UTC. Each screen below gets a record stored
 * at 06:45 UTC on July 15, 2026, and is read with the site in
 * America/Phoenix and then in Asia/Kolkata. Each must show the time on the
 * site's clock, named with the site's timezone, and never the stored UTC
 * value. Remote Posting's Last used (stored in UTC) and Expires (stored on
 * the site's clock) must read on the same clock. Upgrade history's Ran must
 * name the time the upgrade's backup folder is named with.
 *
 * Each Stream posts tab, Trash included, names the site's timezone as the
 * clock of its dates (Work 66D).
 *
 * In each timezone (Work 62C): an invite's expiry entered on Registration
 * is stored in UTC and shown back as entered; inside a web request the
 * application's database session is on UTC and PHP on the site's clock; a
 * post published now stores the instant in UTC, and its Stream card shows
 * it on the site's clock. The CI database servers already run in UTC, and
 * the test cannot change a server's global time zone, so the database
 * session is checked by its time zone setting rather than by a server
 * clock outside UTC.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, sessions and the loopback HTTP server are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

/** The visible text of a page, with tags and attributes removed. */
function bms_times_test_text(string $html): string
{
    $html = preg_replace('#<(script|style)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
    return preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '';
}

$site = bts_site_start([
    'timezone' => 'America/Phoenix',
    'config' => ['site_name' => 'Times Fixture', 'site_tagline' => 'Times'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
// Answers, inside a web request, the folder name an upgrade backup gets
// for an instant and the Ran time Admin shows for the same instant.
file_put_contents($root . '/times-probe.php', "<?php\nrequire __DIR__ . '/_bonumark_stream/app/database.php';\n"
    . "\$instant = (int)(\$_GET['t'] ?? 0);\n"
    . "echo json_encode(['folder' => date('Ymd-His', \$instant), 'ran' => bms_format_stored_datetime(gmdate('Y-m-d H:i:s', \$instant))]);\n");
// Answers, inside a web request, the time zone of the application's own
// database session, how far its NOW() is from UTC, and PHP's timezone.
file_put_contents($root . '/clock-probe.php', "<?php\nrequire __DIR__ . '/_bonumark_stream/app/database.php';\n"
    . "\$row = bms_db()->query('SELECT @@session.time_zone AS zone, TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), NOW()) AS ahead')->fetch(PDO::FETCH_ASSOC);\n"
    . "echo json_encode(['database' => (string)\$row['zone'], 'ahead' => (int)\$row['ahead'], 'php' => date_default_timezone_get()]);\n");
require $root . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
$ownerId = (int)bts_row($site, 'users', "username = 'owner'")['id'];

// One record per screen, each stored at 06:45 UTC on July 15, 2026.
$utc = '2026-07-15 06:45:00';
$expiresLocal = '2031-01-02 23:59:59';
$run = static function (string $sql, array $params = []) use ($pdo): int {
    $pdo->prepare($sql)->execute($params);
    return (int)$pdo->lastInsertId();
};
$run("INSERT INTO `{$prefix}upgrade_history` (from_version, to_version, status, notes, ran_at) VALUES ('0.8.6', '0.8.7', 'complete', 'Times fixture', ?)", [$utc]);
$revisionId = $run("INSERT INTO `{$prefix}revisions` (slug, title, status, content_body, author_id, created_at) VALUES ('times-fixture', 'Times fixture', 'published', 'A stored revision.', ?, ?)", [$ownerId, $utc]);
$run("INSERT INTO `{$prefix}mail_test_deliveries` (transport, recipient_to, subject, status, created_at) VALUES ('disabled', 'test@example.test', 'Times fixture', 'failed', ?)", [$utc]);
$tokenId = $run("INSERT INTO `{$prefix}api_tokens` (token_name, token_prefix, token_hint, token_hash, scopes_json, status, created_by, created_at, updated_at, last_used_at, expires_at) VALUES ('Times fixture token', 'bmsx', 'abcd', ?, '[\"status:read\"]', 'active', ?, ?, ?, ?, ?)",
    [hash('sha256', 'times-fixture-token'), $ownerId, $utc, $utc, $utc, $expiresLocal]);
$run("INSERT INTO `{$prefix}api_audit_log` (token_id, event, method, route, status_code, success, message, created_at) VALUES (?, 'token_used', 'GET', '/api/status', 200, 1, 'Times fixture', ?)", [$tokenId, $utc]);
$mediaId = $run("INSERT INTO `{$prefix}media` (filename, original_filename, public_path, mime_type, file_size, width, height, uploaded_by, privacy_status, privacy_checked_at, created_at, updated_at, trashed_at, trashed_by) VALUES ('times-fixture.jpg', 'times-fixture.jpg', 'media/times-fixture.jpg', 'image/jpeg', 10, 1, 1, ?, 'stripped', ?, ?, ?, ?, ?)",
    [$ownerId, $utc, $utc, $utc, $utc, $ownerId]);
$run("INSERT INTO `{$prefix}trash` (title, slug, original_status, original_filename, trash_filename, deleted_at, deleted_by) VALUES ('Times trash post', 'times-trash-post', 'draft', 'times-trash-post.md', 'times-trash-post.md', ?, ?)", [$utc, $ownerId]);
$run("INSERT INTO `{$prefix}trash` (title, slug, original_status, original_filename, trash_filename, deleted_at, deleted_by) VALUES ('Times trash page', 'times-trash-page', 'page_draft', 'times-trash-page.md', 'times-trash-page.md', ?, ?)", [$utc, $ownerId]);
$run("INSERT INTO `{$prefix}comments` (post_slug, user_id, body, status, created_at, updated_at) VALUES ('times-fixture', ?, 'A stored comment.', 'approved', ?, ?)", [$ownerId, $utc, $utc]);
$run("INSERT INTO `{$prefix}registration_invites` (code_hash, code_hint, label, max_uses, used_count, expires_at, status, created_by, created_at, updated_at) VALUES (?, 'ABCD', 'Times invite', 1, 0, ?, 'active', ?, ?, ?)",
    [hash('sha256', 'times-invite'), $utc, $ownerId, $utc, $utc]);
$run("INSERT INTO `{$prefix}activitypub_keys` (key_token, algorithm, public_key_pem, private_key_encrypted, status, created_at, retired_at) VALUES (?, 'rsa-sha256', 'fixture', 'fixture', 'retired', ?, ?)", [bin2hex(random_bytes(16)), $utc, $utc]);
$run("INSERT INTO `{$prefix}activitypub_deliveries` (delivery_type, inbox_url, status, attempt_count, available_at, created_at, updated_at) VALUES ('publication', 'https://remote.example/inbox', 'retry', 1, ?, ?, ?)", [$utc, $utc, $utc]);
$run("INSERT INTO `{$prefix}activitypub_local_actor_lifecycle` (actor_uri, lifecycle_state, delete_activity_uri, delete_payload_json, retired_at, created_at, updated_at) VALUES (?, 'retired', ?, '{}', ?, ?, ?)", [$base . '/actor', $base . '/actor#delete', $utc, $utc, $utc]);
$run("INSERT INTO `{$prefix}scheduled_task_runs` (source, status, details, started_at, completed_at) VALUES ('manual', 'completed', 'Times fixture', ?, ?)", [$utc, $utc]);

bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$login = bts_sign_in($site, 'owner');
bts_expect($login['response']['status'] === 302, 'Owner signs in through the real login');
$owner = $login['cookies'];

$screens = [
    'Upgrade history: Ran' => ['/admin/upgrade.php', 1],
    'Revisions list' => ['/admin/revisions.php', 1],
    'Revision view' => ['/admin/revisions.php?view=' . $revisionId, 2],
    'Compare Revision' => ['/admin/compare-revision.php?id=' . $revisionId, 1],
    'Mail test deliveries' => ['/admin/mail.php', 1],
    'Remote Posting: Created, Last used and audit time' => ['/admin/remote-posting.php', 3],
    'Media details: Trashed and Checked' => ['/admin/media-edit.php?id=' . $mediaId, 2],
    'Media Library Trash' => ['/admin/media.php?status=trash', 1],
    'Stream post Trash' => ['/admin/content.php?status=trash', 1],
    'Page Trash' => ['/admin/pages.php?status=trash', 1],
    'Comments' => ['/admin/comments.php?status=approved', 1],
    'Invite expiry' => ['/admin/registration.php', 1],
    'ActivityPub: oldest available, delivery, key and retirement times' => ['/admin/activitypub.php', 4],
    'Scheduled task runs' => ['/admin/scheduled-tasks.php', 1],
];
$sites = [
    // Phoenix keeps UTC-7 all year: 06:45 UTC is 11:45 PM the day before.
    'America/Phoenix' => ['Jul 14, 2026 11:45 PM America/Phoenix', '20260714-234500'],
    // Kolkata is UTC+5:30: 06:45 UTC is 12:15 PM the same day.
    'Asia/Kolkata' => ['Jul 15, 2026 12:15 PM Asia/Kolkata', '20260715-121500'],
];
$settingUpdate = $pdo->prepare("UPDATE `{$prefix}settings` SET setting_value = ? WHERE setting_key = 'timezone'");
foreach ($sites as $zone => [$expected, $folder]) {
    $settingUpdate->execute([$zone]);
    foreach ($screens as $label => [$path, $count]) {
        $response = bts_request($site, $path, $owner);
        $body = $response['body'];
        $text = bms_times_test_text($body);
        $shown = substr_count($body, htmlspecialchars($expected, ENT_QUOTES, 'UTF-8'));
        bts_expect($response['status'] === 200 && $shown >= $count, $zone . ': ' . $label . ' shows the time on the site\'s clock (' . $shown . ' of ' . $count . ')');
        bts_expect(!str_contains($body, '2026-07-15 06:45') && !str_contains($text, 'Jul 15, 2026 6:45 AM') && !str_contains($text, '6:45 AM UTC'), $zone . ': ' . $label . ' never shows the stored UTC time');
    }

    // Every Stream post tab names the clock its dates are on, Trash
    // included (Work 66D: Trash said UTC while it showed the site's clock).
    foreach (['all', 'draft', 'published', 'trash'] as $tab) {
        $listing = bms_times_test_text(bts_request($site, '/admin/content.php?status=' . $tab, $owner)['body']);
        bts_check(str_contains($listing, 'Dates: ' . $zone) && !str_contains($listing, 'Dates: UTC'), $zone . ': The Stream posts ' . $tab . ' tab says its dates are on the site\'s clock, ' . $zone);
    }

    // Remote Posting's Last used (stored in UTC) and Expires (stored on
    // the site's clock, at the end of the chosen day) read on one clock.
    $remote = bms_times_test_text(bts_request($site, '/admin/remote-posting.php', $owner)['body']);
    $expires = 'Jan 2, 2031 11:59 PM ' . $zone;
    bts_expect(str_contains($remote, 'Last used: ' . $expected) && str_contains($remote, 'Expires: ' . $expires), $zone . ': Remote Posting shows Last used and Expires on the same clock');

    // An invite's expiry is entered on the site's clock, stored in UTC,
    // and shown back as entered.
    $registration = bts_request($site, '/admin/registration.php', $owner)['body'];
    $inviteLabel = 'Invite entered in ' . $zone;
    $invite = bts_form_fields($registration, 'value="create_invite"');
    bts_request($site, '/admin/registration.php', $owner, ['label' => $inviteLabel, 'max_uses' => '1', 'expires_at' => '2031-01-02T23:30'] + $invite);
    $storedExpiry = (string)(bts_row($site, 'registration_invites', 'label = ?', [$inviteLabel])['expires_at'] ?? '');
    $utcExpiry = (new DateTimeImmutable('2031-01-02 23:30:00', new DateTimeZone($zone)))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    bts_check(str_contains(bms_times_test_text($registration), 'Site timezone: ' . $zone . '.') && $storedExpiry === $utcExpiry,
        $zone . ': An invite expiring at 11:30 PM on Jan 2, 2031 on the site\'s clock is stored as ' . $utcExpiry . ' UTC (' . $storedExpiry . ')');
    preg_match('#<article\b[^>]*registration-invite-record[^>]*>(?:(?!</article>).)*?' . preg_quote(htmlspecialchars($inviteLabel, ENT_QUOTES, 'UTF-8'), '#') . '.*?</article>#s', bts_request($site, '/admin/registration.php', $owner)['body'], $inviteRecord);
    bts_check(str_contains(bms_times_test_text($inviteRecord[0] ?? ''), 'Expiration Jan 2, 2031 11:30 PM ' . $zone), $zone . ': Registration shows that expiry back as entered, on the site\'s clock');

    // Inside a web request the application's database session reads UTC
    // and PHP reads the site's clock.
    $clock = json_decode(bts_request($site, '/clock-probe.php', $owner)['body'], true);
    bts_check($clock === ['database' => '+00:00', 'ahead' => 0, 'php' => $zone],
        $zone . ': In a web request, the database session is on UTC (time zone +00:00, NOW() equals UTC_TIMESTAMP()) and PHP is on the site\'s clock (' . bts_show($clock) . ')');

    // A post published now stores the instant in UTC, and its Stream card
    // labels it on the site's clock.
    $slug = 'times-' . strtolower(str_replace('/', '-', $zone));
    $composer = bts_request($site, '/admin/stream-composer.php', $owner)['body'];
    $composerKey = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer, $keyMatch) === 1 ? html_entity_decode($keyMatch[1], ENT_QUOTES, 'UTF-8') : '';
    $before = time();
    bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer), 'composer_request_key' => $composerKey, 'stream_body' => 'Published in ' . $zone . '.', 'stream_submit_action' => 'publish', 'stream_slug' => $slug]);
    $after = time();
    $published = (string)(bts_row($site, 'posts', 'slug = ?', [$slug])['published_at'] ?? '');
    $publishedAt = $published === '' ? null : new DateTimeImmutable($published, new DateTimeZone('UTC'));
    bts_check($publishedAt !== null && $publishedAt->getTimestamp() >= $before - 1 && $publishedAt->getTimestamp() <= $after + 1,
        $zone . ': A post published now stores the instant on the UTC clock (' . $published . ', published between ' . gmdate('H:i:s', $before) . ' and ' . gmdate('H:i:s', $after) . ' UTC)');
    $label = $publishedAt === null ? '' : $publishedAt->setTimezone(new DateTimeZone($zone))->format('M j, Y g:i A');
    $visitor = [];
    preg_match('#<article\b[^>]*data-stream-url="[^"]*/' . preg_quote($slug, '#') . '/"[^>]*>.*?<time\b[^>]*>([^<]*)</time>#s', bts_request($site, '/', $visitor)['body'], $cardTime);
    bts_check($label !== '' && html_entity_decode($cardTime[1] ?? '', ENT_QUOTES, 'UTF-8') === $label, $zone . ': Its Stream card shows the time on the site\'s clock, ' . $label . ' (' . ($cardTime[1] ?? 'no time') . ')');

    // Upgrade history's Ran names the time the upgrade's backup folder
    // was named with: inside a web request both read the site's clock.
    $instant = (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->getTimestamp();
    $probe = json_decode(bts_request($site, '/times-probe.php?t=' . $instant, $owner)['body'], true);
    $folderTime = DateTimeImmutable::createFromFormat('!Ymd-His', (string)($probe['folder'] ?? ''), new DateTimeZone($zone));
    bts_expect(is_array($probe) && $probe['folder'] === $folder && $probe['ran'] === $expected, $zone . ': an upgrade at this instant is backed up to ' . $folder . ' and Ran shows ' . $expected);
    bts_expect($folderTime instanceof DateTimeImmutable && $folderTime->format('M j, Y g:i A') . ' ' . $zone === $expected, $zone . ': the backup folder name and Ran show the same wall time');
    $upgrade = bms_times_test_text(bts_request($site, '/admin/upgrade.php', $owner)['body']);
    bts_expect(str_contains($upgrade, 'Ran ' . $expected) || str_contains($upgrade, 'Ran' . $expected), $zone . ': Upgrade history shows Ran as ' . $expected);

    // No other Admin screen shows one of these stored times in UTC.
    foreach (['index.php', 'content.php', 'pages.php', 'media.php', 'comments.php?status=all', 'users.php', 'user.php', 'user-edit.php?id=' . $ownerId,
        'settings.php', 'settings-reading.php', 'settings-writing.php', 'site-identity.php', 'security.php', 'tools.php', 'system-check.php',
        'export.php', 'import.php', 'import-markdown.php', 'analytics.php', 'navigation.php', 'theme.php', 'theme-settings.php', 'places.php', 'help.php'] as $other) {
        $response = bts_request($site, '/admin/' . $other, $owner);
        $text = bms_times_test_text($response['body']);
        bts_expect(in_array($response['status'], [200, 302], true) && !str_contains($response['body'], '2026-07-15 06:45') && !str_contains($text, 'Jul 15, 2026 6:45 AM'), $zone . ': ' . $other . ' shows no stored time in UTC');
    }
}

bts_finish('Admin times runtime regression');
