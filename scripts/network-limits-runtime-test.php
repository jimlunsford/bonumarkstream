<?php
/**
 * Network limits for likes, mobile shares and registration: HTTP regression
 * test (Work 66C).
 *
 * On a disposable install, every request comes through a listed proxy that
 * names the visitor's address, so each request can come from its own
 * address. Every IPv6 address of one /64 is one network, as
 * bms_client_network_key() names it:
 *
 * - Likes: at most 30 like requests in a minute from one network, each from
 *   its own address and its own browser; the 31st gets HTTP 429. Another
 *   network is taken.
 * - Mobile shares: at most 30 in five minutes from one network, signed out,
 *   each from its own address; the 31st gets HTTP 429 and is not kept.
 *   Another network is taken.
 * - Registration: at most 8 failed attempts in an hour from one network,
 *   each with its own address, username and email address; the 9th is
 *   refused. Another network is taken.
 *
 * BMS_NETWORK_LIMITS_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_NETWORK_LIMITS_TEST_SOURCE') ?: dirname(__DIR__), '/');

const NL_PASSWORD = 'Network-Passphrase-66';
const NL_REGISTRATION_REFUSED = 'Too many registration attempts. Try again later.';
const NL_SHARE_REFUSED = 'Too many mobile share attempts. Try again in a few minutes.';

/** A request from $client, through the listed proxy the test's requests come from. */
function nl_from(string $client): array
{
    return ['headers' => ['X-Forwarded-For: ' . $client]];
}

/** The text of a page, in one line. */
function nl_text(string $html): string
{
    return trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES, 'UTF-8')) ?? '');
}

/** Removes every hit, so a section starts with no limit reached. */
function nl_clear(string $site): void
{
    bts_run($site, '$pdo->exec(\'DELETE FROM `\' . $prefix . \'throttle_hits`\'); bts_out(true);');
}

/** Like the fixture post from $client, as a new browser. */
function nl_like(string $site, string $client): array
{
    $jar = [];
    return bts_request($site, '/stream-like.php', $jar, ['slug' => 'network-fixture'], nl_from($client));
}

/** Share to the mobile share target from $client, signed out. */
function nl_share(string $site, string $client, int $number): array
{
    $jar = [];
    return bts_request($site, '/admin/share-target.php', $jar, ['title' => 'Share ' . $number, 'text' => 'Low tide.', 'url' => 'https://example.com/tide-' . $number], nl_from($client));
}

/** A registration from $client whose passwords differ, so it fails. */
function nl_register_failing(string $site, string $client, string $username): string
{
    $jar = [];
    $page = bts_request($site, '/account.php', $jar, null, nl_from($client));
    $response = bts_request($site, '/account.php', $jar, ['csrf_token' => bts_token($page['body'], 'register'), 'action' => 'register', 'company_url' => '',
        'username' => $username, 'display_name' => ucfirst($username), 'email' => $username . '@example.test', 'password' => NL_PASSWORD, 'confirm_password' => 'Other-Passphrase-66'], nl_from($client));
    return nl_text($response['body']);
}

/** How many shares wait for their sender to sign in. */
function nl_waiting(string $site): int
{
    return (int)bts_run($site, 'bts_out((int)$pdo->query(\'SELECT COUNT(*) FROM `\' . $prefix . \'pending_shares`\')->fetchColumn());');
}

$site = bts_site_start(['source' => $source, 'config' => [
    'registration_mode' => 'open', 'registration_require_email_verification' => '0', 'registration_require_admin_approval' => '0',
    'pwa_enabled' => '1', 'pwa_share_target_enabled' => '1',
    'trusted_proxies' => ['127.0.0.1'],
]]);
bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    $pdo->prepare('INSERT INTO `' . $prefix . 'posts` (author_id,title,slug,status,post_type,description,content_body,category,category_slug,date_published,created_at,updated_at,published_at) VALUES (?,?,?,?,?,?,?,?,?,UTC_DATE(),UTC_TIMESTAMP(),UTC_TIMESTAMP(),UTC_TIMESTAMP())')
        ->execute([$owner, 'Network fixture', 'network-fixture', 'published', 'stream', 'Network fixture', 'A post for the network limits.', 'Stream', 'stream']);
    bts_out(true);
    PHP);

bts_section('Likes are limited per network', static function () use ($site): void {
    nl_clear($site);
    $statuses = [];
    for ($address = 1; $address <= 30; $address++) {
        $statuses[] = nl_like($site, '2001:db8:66c:1::' . dechex($address))['status'];
    }
    bts_check(array_unique($statuses) === [200], 'Thirty likes from thirty addresses of one /64, each a new browser, are taken (' . bts_show(array_count_values($statuses)) . ')');
    $refused = nl_like($site, '2001:db8:66c:1:ffff::31');
    bts_check($refused['status'] === 429, 'The 31st, from another address of the same /64, gets HTTP 429 (HTTP ' . $refused['status'] . ')');
    bts_check(nl_like($site, '2001:db8:66c:2::1')['status'] === 200, 'A like from another /64 is taken');
    bts_check(nl_like($site, '198.51.100.7')['status'] === 200, 'A like from an IPv4 address is taken');
});

bts_section('Mobile shares are limited per network', static function () use ($site): void {
    nl_clear($site);
    $before = nl_waiting($site);
    $statuses = [];
    for ($address = 1; $address <= 30; $address++) {
        $statuses[] = nl_share($site, '2001:db8:66c:3::' . dechex($address), $address)['status'];
    }
    bts_check(array_unique($statuses) === [302] && nl_waiting($site) === $before + 30, 'Thirty shares from thirty addresses of one /64, signed out, are kept for sign-in (' . bts_show(array_count_values($statuses)) . ', ' . (nl_waiting($site) - $before) . ' waiting)');
    $refused = nl_share($site, '2001:db8:66c:3:ffff::31', 31);
    bts_check($refused['status'] === 429 && str_contains(nl_text($refused['body']), NL_SHARE_REFUSED) && nl_waiting($site) === $before + 30,
        'The 31st, from another address of the same /64, gets HTTP 429 and is not kept (HTTP ' . $refused['status'] . ', ' . (nl_waiting($site) - $before) . ' waiting)');
    bts_check(nl_share($site, '2001:db8:66c:4::1', 32)['status'] === 302, 'A share from another /64 is kept');
});

bts_section('Registration attempts are limited per network', static function () use ($site): void {
    nl_clear($site);
    $answers = [];
    for ($address = 1; $address <= 8; $address++) {
        $answers[] = nl_register_failing($site, '2001:db8:66c:5::' . dechex($address), 'prober' . $address);
    }
    $refusedFirst = count(array_filter($answers, static fn(string $text): bool => str_contains($text, NL_REGISTRATION_REFUSED)));
    bts_check($refusedFirst === 0 && count(array_filter($answers, static fn(string $text): bool => str_contains($text, 'Password and confirmation do not match.'))) === 8,
        'Eight failed registrations from eight addresses of one /64, each with its own username and email address, are each answered on their own merits');
    $ninth = nl_register_failing($site, '2001:db8:66c:5:ffff::9', 'prober9');
    bts_check(str_contains($ninth, NL_REGISTRATION_REFUSED), 'The 9th, from another address of the same /64, with its own username and email address, is refused: ' . bts_show(NL_REGISTRATION_REFUSED));
    $other = nl_register_failing($site, '2001:db8:66c:6::1', 'prober10');
    bts_check(!str_contains($other, NL_REGISTRATION_REFUSED) && str_contains($other, 'Password and confirmation do not match.'), 'A registration from another /64 is answered on its own merits');
});

bts_finish('Network limits test');
