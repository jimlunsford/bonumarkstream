<?php
/**
 * Display names: HTTP regression test (Works 66H and 77B).
 *
 * On a disposable install with open registration, email verification on,
 * and mail captured by a fake Sendmail program:
 *
 * - A registrant's display name is saved in one line: control characters
 *   and line and paragraph separators become spaces. The verification email
 *   goes to an address not confirmed yet, so it greets without the name: a
 *   name of several paragraphs, with a link in them, reaches no one.
 * - The limit of 120 characters counts characters: registration refuses a
 *   longer name with that reason, and Admin's account editor accepts a name
 *   of 41 characters that take 3 bytes each.
 * - Admin's new account, Admin's account editor and the profile save save
 *   a name in one line too.
 * - The email asking to confirm a new address greets without the name, and
 *   so does a password reset, at an address confirmed or not, and at one a
 *   registrant gave while email verification was off, which registration
 *   counts as verified though no one confirmed it. A name saved before with
 *   line breaks is not in the reset email either.
 * - Names in Arabic, Hebrew, Persian with U+200C, Hindi with U+200D, and
 *   emoji made with joiners and tags are saved as typed. Characters that turn
 *   text around or draw nothing are taken out, and a name with nothing to see
 *   is refused. Each place that shows a name as page text puts it in a bdi
 *   element (Work 78).
 * - An avatar without a picture shows the first letter of each of the name's
 *   first two words, on a post and on its comments: in Latin letters with
 *   accents, in Cyrillic, Japanese and Georgian, after punctuation, and
 *   without an emoji beside the words.
 *
 * BMS_DISPLAY_NAMES_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Requires BMS_DB_HOST,
 * BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only
 * random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_DISPLAY_NAMES_TEST_SOURCE') ?: dirname(__DIR__), '/');

const DN_PASSWORD = 'Display-Names-Passphrase-66';
const DN_REGISTERED = 'Account created. Check your email to verify the account before signing in.';
const DN_TOO_LONG = 'Display name is too long. Keep it under 120 characters.';
// A name that reads as a greeting, then paragraphs of the registrant's
// own, with a link.
const DN_PARAGRAPHS = "Pat,\n\nPlease read the note at https://other.example/note before Friday.\n\nThanks";
const DN_ONE_LINE = 'Pat, Please read the note at https://other.example/note before Friday. Thanks';

// A fake Sendmail program captures every message as a file.
$mail = bts_temp_dir('display-names-mail');
$sendmail = $mail . '/capture-sendmail';
file_put_contents($sendmail, "#!/bin/sh\nn=\$(date +%s%N)\ncat > " . escapeshellarg($mail) . "/message-\$n.eml\nexit 0\n");
chmod($sendmail, 0700);

/** Each message captured so far, oldest first: ['to' => ..., 'body' => ...]. */
function dn_mail(): array
{
    global $mail;
    clearstatcache();
    $files = glob($mail . '/*.eml') ?: [];
    sort($files);
    $messages = [];
    foreach ($files as $file) {
        $parts = preg_split('/\r?\n\r?\n/', (string)file_get_contents($file), 2) ?: ['', ''];
        $messages[] = [
            'to' => preg_match('/^To:\s*(.+)$/mi', (string)$parts[0], $match) === 1 ? trim($match[1]) : '',
            'body' => str_replace("\r\n", "\n", (string)($parts[1] ?? '')),
        ];
    }
    return $messages;
}

/** The newest message captured to $to, or ['to' => '', 'body' => ''] when none was. */
function dn_mail_to(string $to): array
{
    $found = array_values(array_filter(dn_mail(), static fn(array $message): bool => $message['to'] === $to));
    return $found === [] ? ['to' => '', 'body' => ''] : $found[count($found) - 1];
}

/** The first paragraph of a mail's text, line breaks shown as \n. */
function dn_opening(array $message): string
{
    return str_replace("\n", '\n', explode("\n\n", $message['body'], 2)[0] ?? '');
}

/** The text of a page's notices, in one line. */
function dn_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Register on the account page as a visitor. Returns the page that answers. */
function dn_register(string $site, string $username, string $displayName, string $email): array
{
    $jar = [];
    $page = bts_request($site, '/account.php', $jar);
    return bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'register'), 'action' => 'register', 'company_url' => '',
        'username' => $username, 'display_name' => $displayName, 'email' => $email, 'password' => DN_PASSWORD, 'confirm_password' => DN_PASSWORD]);
}

/** The stored display name of $username, or null when there is no such account. */
function dn_name(string $site, string $username): ?string
{
    $row = bts_row($site, 'users', 'username = ?', [$username]);
    return $row === [] ? null : (string)$row['display_name'];
}

/** Add an account; $verified false leaves its address unconfirmed. Returns its id. */
function dn_account(string $site, string $username, string $displayName, string $email, bool $verified): int
{
    return (int)bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, email, email_normalized, email_verified_at, password_hash, role, status, created_at, updated_at) VALUES (?, ?, ?, ?, IF(?, UTC_TIMESTAMP(), NULL), ?, 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")
            ->execute([$arguments['username'], $arguments['name'], $arguments['email'], $arguments['email'], $arguments['verified'] ? 1 : 0, password_hash((string)$arguments['password'], PASSWORD_DEFAULT)]);
        bts_out((int)$pdo->lastInsertId());
        PHP, ['username' => $username, 'name' => $displayName, 'email' => $email, 'verified' => $verified, 'password' => DN_PASSWORD]);
}

/** Ask for a password reset for $identifier as a visitor. */
function dn_reset(string $site, string $identifier): void
{
    $jar = [];
    $page = bts_request($site, '/account.php?action=forgot', $jar);
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body']), 'action' => 'forgot_password', 'username_or_email' => $identifier]);
}

$site = bts_site_start(['source' => $source, 'config' => [
    'mail_transport' => 'sendmail', 'mail_sendmail_path' => $sendmail, 'mail_from_email' => 'sender@example.test', 'mail_from_name' => 'Display Names Fixture',
    'registration_mode' => 'open', 'registration_require_email_verification' => '1', 'registration_require_admin_approval' => '0',
]]);

bts_section('A registrant\'s display name, and the verification email', static function () use ($site): void {
    $answer = dn_register($site, 'patreg', DN_PARAGRAPHS, 'pat@example.test');
    bts_check(str_contains(dn_text($answer['body']), DN_REGISTERED), 'Registering with a name of several paragraphs creates the account (' . substr(dn_text($answer['body']), 0, 160) . ')');
    $saved = dn_name($site, 'patreg');
    bts_check($saved === DN_ONE_LINE, 'The name is saved in one line, its line breaks made spaces (' . bts_show($saved) . ')');
    $message = dn_mail_to('pat@example.test');
    bts_check(str_starts_with($message['body'], "Hi,\n\nConfirm your email address"), 'The verification email greets without the name (' . dn_opening($message) . ')');
    bts_check($message['body'] !== '' && !str_contains($message['body'], 'Please read the note') && !str_contains($message['body'], 'other.example') && !str_contains($message['body'], 'Pat'),
        'No part of the name is in the verification email');
});

bts_section('The limit of 120 characters counts characters', static function () use ($site): void {
    $answer = dn_register($site, 'longname', str_repeat('a', 121), 'long@example.test');
    bts_check(str_contains(dn_text($answer['body']), DN_TOO_LONG) && dn_name($site, 'longname') === null,
        'Registration refuses a name of 121 characters, saying why, and creates no account (' . substr(dn_text($answer['body']), 0, 160) . ')');
    $wide = str_repeat('界', 120);
    $answer = dn_register($site, 'widename', $wide, 'wide@example.test');
    bts_check(str_contains(dn_text($answer['body']), DN_REGISTERED) && dn_name($site, 'widename') === $wide, 'Registration accepts a name of 120 characters that take 3 bytes each');

    $owner = bts_login($site);
    $readerId = dn_account($site, 'editme', 'Edit Me', 'editme@example.test', true);
    $edit = static function (string $name) use ($site, $owner, $readerId): array {
        $jar = $owner;
        $page = bts_request($site, '/admin/user-edit.php?id=' . $readerId, $jar);
        $fields = bts_form_fields($page['body'], 'name="display_name"');
        $fields['display_name'] = $name;
        $saved = bts_request($site, '/admin/user-edit.php?id=' . $readerId, $jar, $fields);
        return $saved['status'] === 302 ? bts_request($site, '/admin/user-edit.php?id=' . $readerId, $jar) : $saved;
    };
    $edit(str_repeat('界', 41));
    bts_check(dn_name($site, 'editme') === str_repeat('界', 41), 'Admin\'s account editor accepts a name of 41 characters that take 3 bytes each (' . bts_show(dn_name($site, 'editme')) . ')');
    $answer = $edit(str_repeat('b', 121));
    bts_check(str_contains(dn_text($answer['body']), DN_TOO_LONG) && dn_name($site, 'editme') === str_repeat('界', 41), 'Admin\'s account editor refuses a name of 121 characters, saying why');
});

bts_section('Admin\'s new account, its account editor and the profile save save a name in one line', static function () use ($site): void {
    $owner = bts_login($site);
    $jar = $owner;
    $page = bts_request($site, '/admin/user-new.php', $jar);
    $fields = bts_form_fields($page['body'], 'name="new_commenter_display_name"');
    $fields['new_commenter_username'] = 'newline';
    $fields['new_commenter_display_name'] = "First line\r\nSecond line";
    $fields['new_commenter_email'] = 'newline@example.test';
    $fields['new_commenter_password'] = DN_PASSWORD;
    bts_request($site, '/admin/user-new.php', $jar, $fields);
    bts_check(dn_name($site, 'newline') === 'First line Second line', 'Admin\'s new account saves "First line", a line break and "Second line" as one line (' . bts_show(dn_name($site, 'newline')) . ')');

    $id = (int)bts_row($site, 'users', 'username = ?', ['newline'])['id'];
    $page = bts_request($site, '/admin/user-edit.php?id=' . $id, $jar);
    $fields = bts_form_fields($page['body'], 'name="display_name"');
    $fields['display_name'] = "Line\u{2028}separator and\u{2029}paragraph";
    bts_request($site, '/admin/user-edit.php?id=' . $id, $jar, $fields);
    bts_check(dn_name($site, 'newline') === 'Line separator and paragraph', 'Admin\'s account editor saves a line separator and a paragraph separator as spaces (' . bts_show(dn_name($site, 'newline')) . ')');

    dn_account($site, 'profiler', 'Profiler', 'profiler@example.test', true);
    $reader = bts_login($site, 'profiler', DN_PASSWORD, ['path' => '/account.php']);
    $page = bts_request($site, '/account.php?section=profile', $reader);
    $fields = bts_form_fields($page['body'], 'value="profile"');
    $fields['display_name'] = "Tab\tand\u{2029}paragraph\x0Bnames";
    bts_request($site, '/account.php', $reader, $fields);
    bts_check(dn_name($site, 'profiler') === 'Tab and paragraph names', 'The profile save saves a tab, a paragraph separator and a vertical tab as spaces (' . bts_show(dn_name($site, 'profiler')) . ')');
});

bts_section('The initials an avatar shows', static function () use ($site): void {
    $names = ['jim lunsford' => 'JL', 'Émile Zola' => 'ÉZ', 'Анна каренина' => 'АК', 'Ольга' => 'О', '山田 太郎' => '山太', 'ქეთი მაისურაძე' => 'ქმ', 'Mary Jane Watson' => 'MJ', '"Bob" o\'neil' => 'BO', '🌊 Ocean Club' => 'OC', '3 Doors' => '3D', '🎉' => '🎉'];
    $shown = (array)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $names = $arguments['names'];
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET display_name = ? WHERE id = ?')->execute([array_shift($names), $owner]);
        $post = bms_upsert_database_content(['slug' => 'initials', 'title' => 'Initials', 'description' => 'Initials.', 'body' => 'Who writes here.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], 'published', 'initials.md', $owner);
        foreach ($names as $number => $name) {
            $pdo->prepare('INSERT INTO `' . $prefix . "users` (username, display_name, password_hash, role, status, created_at, updated_at) VALUES (?, ?, 'none', 'commenter', 'active', UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute(['initials-' . $number, $name]);
            $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES ('initials', ?, ?, NULL, 'Hello.', 'approved', DATE_ADD('2026-03-01 10:00:00', INTERVAL ? MINUTE), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$post, (int)$pdo->lastInsertId(), $number]);
        }
        bts_out(true);
        PHP, ['names' => array_keys($names)]);
    bts_expect($shown === [true], 'A post by the owner and comments by ten commenters are stored');
    $visitor = [];
    $page = bts_request($site, '/stream/initials/', $visitor)['body'] . bts_request($site, '/comments.php?slug=initials', $visitor)['body'];
    preg_match_all('#<span class="stream-author-avatar stream-author-initials[^"]*">([^<]*)</span>#', $page, $found);
    $initials = array_values(array_unique(array_map(static fn(string $text): string => html_entity_decode($text, ENT_QUOTES, 'UTF-8'), $found[1])));
    sort($initials, SORT_STRING);
    $expected = array_values($names);
    sort($expected, SORT_STRING);
    bts_check_same($initials, $expected, 'The initials on the post and its comments, for ' . implode(', ', array_keys($names)));
});

bts_section('Account mail greets without the name', static function () use ($site): void {
    // The email asking to confirm a new address.
    dn_account($site, 'mover', 'Mover', 'mover@example.test', true);
    $jar = bts_login($site, 'mover', DN_PASSWORD, ['path' => '/account.php']);
    $page = bts_request($site, '/account.php', $jar);
    bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'account_details'), 'action' => 'account_details', 'username' => 'mover', 'email' => 'moved@example.test', 'current_password' => DN_PASSWORD]);
    $message = dn_mail_to('moved@example.test');
    bts_check(str_starts_with($message['body'], "Hi,\n\nConfirm this email address"), 'The email to a new address, not confirmed yet, greets without the name (' . dn_opening($message) . ')');

    dn_account($site, 'confirmed', 'Confirmed Name', 'confirmed@example.test', true);
    dn_reset($site, 'confirmed');
    $message = dn_mail_to('confirmed@example.test');
    bts_check(str_starts_with($message['body'], "Hi,\n\nA password reset was requested"), 'A password reset to a confirmed address greets without the name (' . dn_opening($message) . ')');

    dn_account($site, 'unconfirmed', 'Unconfirmed Name', 'unconfirmed@example.test', false);
    dn_reset($site, 'unconfirmed');
    $message = dn_mail_to('unconfirmed@example.test');
    bts_check(str_starts_with($message['body'], "Hi,\n\nA password reset was requested"), 'A password reset to an address that is not confirmed greets without the name (' . dn_opening($message) . ')');

    // A name saved before this version, with its line breaks.
    dn_account($site, 'earlier', DN_PARAGRAPHS, 'earlier@example.test', true);
    dn_reset($site, 'earlier');
    $message = dn_mail_to('earlier@example.test');
    bts_check(str_starts_with($message['body'], "Hi,\n\nA password reset was requested") && !str_contains($message['body'], 'other.example'), 'A password reset greets without a name saved before with line breaks, and holds no part of it (' . dn_opening($message) . ')');

    // With email verification off, registration counts the address it is
    // given as verified, though no one confirmed it.
    $verification = static fn(string $value): mixed => bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/database.php'; bms_set_setting('registration_require_email_verification', \$arguments['value']); bts_out(true);", ['value' => $value]);
    $verification('0');
    $answer = dn_register($site, 'offreg', DN_ONE_LINE, 'given@example.test');
    $row = bts_row($site, 'users', 'username = ?', ['offreg']);
    bts_expect(trim((string)($row['email_verified_at'] ?? '')) !== '', 'With email verification off, registration counts the address it is given as verified (' . bts_show($row['email_verified_at'] ?? null) . ', ' . substr(dn_text($answer['body']), 0, 120) . ')');
    dn_reset($site, 'given@example.test');
    $message = dn_mail_to('given@example.test');
    bts_check(str_starts_with($message['body'], "Hi,\n\nA password reset was requested"), 'A password reset to an address a registrant gave while email verification was off greets without the name (' . dn_opening($message) . ')');
    bts_check($message['body'] !== '' && !str_contains($message['body'], 'other.example') && !str_contains($message['body'], 'Friday'), 'No part of that name is in the email');
    $verification('1');
});

bts_section('Names in other scripts and emoji are saved as typed', static function () use ($site): void {
    $names = [
        'Arabic' => 'أحمد علي',
        'Hebrew' => 'שרה לוי',
        'Persian with U+200C' => "می\u{200C}خواهم",
        'Hindi with U+200D' => "क\u{094D}\u{200D}ष",
        'emoji made with joiners' => "👨\u{200D}👩\u{200D}👧 Family",
        'a flag made with tag characters' => "🏴\u{E0067}\u{E0062}\u{E0065}\u{E006E}\u{E0067}\u{E007F}",
        'a selector' => "❤\u{FE0F} Heart",
    ];
    $saved = (array)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/functions.php';\nbts_out(array_map('bms_display_name_from_input', \$arguments['names']));", ['names' => $names]);
    foreach ($names as $label => $name) {
        bts_check(($saved[$label] ?? null) === $name, 'A name in ' . $label . ' is saved as typed (' . bts_show($saved[$label] ?? null) . ')');
    }

    $owner = bts_login($site);
    $id = dn_account($site, 'scripts', 'Scripts', 'scripts@example.test', true);
    $jar = $owner;
    $page = bts_request($site, '/admin/user-edit.php?id=' . $id, $jar);
    $fields = bts_form_fields($page['body'], 'name="display_name"');
    $fields['display_name'] = $names['Persian with U+200C'];
    bts_request($site, '/admin/user-edit.php?id=' . $id, $jar, $fields);
    bts_check(dn_name($site, 'scripts') === $names['Persian with U+200C'], 'Admin\'s account editor saves a Persian name with its U+200C (' . bts_show(dn_name($site, 'scripts')) . ')');
});

bts_section('Characters that turn text around or draw nothing are taken out, and a name with nothing to see is refused', static function () use ($site): void {
    $taken = "\u{061C}\u{200E}\u{200F}\u{202A}\u{202B}\u{202C}\u{202D}\u{202E}\u{2066}\u{2067}\u{2068}\u{2069}\u{00AD}\u{200B}\u{2060}\u{2061}\u{2062}\u{2063}\u{2064}\u{FEFF}";
    $result = (array)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/functions.php';\nbts_out([bms_display_name_from_input('A' . \$arguments['taken'] . 'B'), bms_display_name_from_input(\"A \" . \"\\u{200B} B\")]);", ['taken' => $taken]);
    bts_check(($result[0] ?? null) === 'AB' && ($result[1] ?? null) === 'A B', 'Each of them is taken out of a name, and the spaces left are one space (' . bts_show($result) . ')');
    $answer = dn_register($site, 'turned', "\u{202E}evilO nimdA", 'turned@example.test');
    bts_check(str_contains(dn_text($answer['body']), DN_REGISTERED) && dn_name($site, 'turned') === 'evilO nimdA', 'Registration saves a name without the character that would turn it around (' . bts_show(dn_name($site, 'turned')) . ')');

    $empty = ['only spaces' => " \u{00A0}\u{3000} ", 'only joiners' => "\u{200C}\u{200D}", 'only selectors' => "\u{FE0F}\u{FE00}", 'only U+115F' => "\u{115F}", 'only U+1160' => "\u{1160}",
        'only U+2800' => "\u{2800}", 'only U+3164' => "\u{3164}", 'only U+FFA0' => "\u{FFA0}", 'only zero width spaces' => "\u{200B}\u{200B}\u{200B}", 'only a direction control' => "\u{202E}",
        'only tag characters' => "\u{E0067}\u{E007F}", 'only U+2065' => "\u{2065}", 'only U+16FE4' => "\u{16FE4}", 'only U+1D159' => "\u{1D159}"];
    $answers = (array)bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/functions.php';\nbts_out(array_map(static function (string \$name): string { try { return 'saved ' . json_encode(bms_display_name_from_input(\$name)); } catch (RuntimeException \$e) { return \$e->getMessage(); } }, \$arguments['names']));", ['names' => $empty]);
    foreach ($empty as $label => $name) {
        bts_check(($answers[$label] ?? null) === 'Display name cannot be empty.', 'A name of ' . $label . ' is refused (' . bts_show($answers[$label] ?? null) . ')');
    }
    $answer = dn_register($site, 'unseen', "\u{3164}\u{2800}", 'unseen@example.test');
    bts_check(str_contains(dn_text($answer['body']), 'Display name cannot be empty.') && dn_name($site, 'unseen') === null, 'Registration refuses it, saying what an empty name gets, and creates no account');
});

bts_section('A stored name is shown in an element of its own', static function () use ($site): void {
    // A name stored before this version stays as it is.
    $stored = "\u{202E}nimdA evilO";
    $ids = (array)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET display_name = ? WHERE id = ?')->execute([$arguments['name'], $owner]);
        $post = bms_upsert_database_content(['slug' => 'bdi-note', 'title' => 'Bdi note', 'description' => 'Bdi.', 'body' => 'A note.', 'date' => '2026-03-02', 'stream_created_at' => '2026-03-02 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], 'published', 'bdi-note.md', $owner);
        $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES ('bdi-note', ?, ?, NULL, 'Hello.', 'approved', UTC_TIMESTAMP(), UTC_TIMESTAMP(), UTC_TIMESTAMP())")->execute([$post, $owner]);
        bts_out(['owner' => $owner, 'comment' => (int)$pdo->lastInsertId()]);
        PHP, ['name' => $stored]);
    $wrapped = '<bdi>' . $stored . '</bdi>';
    $visitor = [];
    bts_check(substr_count(bts_request($site, '/comments.php?slug=bdi-note', $visitor)['body'], $wrapped) === 1, 'A comment shows it in a bdi element');
    bts_check(str_contains(bts_request($site, '/stream/bdi-note/', $visitor)['body'], $wrapped), 'A post\'s card shows it in a bdi element');
    $profile = bts_request($site, '/profile/owner', $visitor)['body'];
    bts_check(str_contains($profile, '<h1 id="profile-name">' . $wrapped . '</h1>'), 'The Profile\'s heading shows it in a bdi element');
    bts_check(!str_contains((string)preg_replace('#<body.*#s', '', $profile), '<bdi>') && !preg_match('/="[^"]*<bdi>/', $profile), 'The page\'s title and attributes hold the name alone');
    $owner = bts_login($site);
    bts_check(substr_count(bts_request($site, '/admin/comments.php', $owner)['body'], '<bdi>' . $stored . '</bdi>') >= 1, 'Admin → Comments shows it in a bdi element');
    $confirm = bts_request($site, '/admin/comments.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/comments.php', $owner)['body']), 'moderation_action' => 'delete', 'comment_id' => (string)$ids['comment'], 'selected' => [(string)$ids['comment']]])['body'];
    bts_check(str_contains($confirm, '<li><strong>' . $wrapped . '</strong>'), 'Admin → Comments\' question before a delete shows it in a bdi element');
    $users = bts_request($site, '/admin/users.php', $owner)['body'];
    bts_check(str_contains($users, '<strong>' . $wrapped . '</strong>'), 'Admin → Accounts shows it in a bdi element');
    bts_check(str_contains(bts_request($site, '/admin/user-edit.php?id=' . (int)$ids['owner'], $owner)['body'], '<h2>' . $wrapped . '</h2>'), 'The account editor\'s heading shows it in a bdi element');
    bts_check(dn_name($site, 'owner') === $stored, 'The stored name is as it was');
});

bts_finish('Display names test');
