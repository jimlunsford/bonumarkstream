<?php
/**
 * Admin routes: HTTP regression test (Work 66B).
 *
 * Every Admin screen and action is a file in admin/, and the route map,
 * bms_admin_route_capability(), says what each needs: a capability, any
 * signed-in account, or nothing, for the files that check access
 * themselves. On a disposable install with the owner and a Commenter:
 *
 * - The map lists every Admin file but the parts of other screens, whose
 *   names start with _.
 * - An Admin file the map does not list is refused for every signed-in
 *   account, the owner included, and sends a visitor to sign in.
 * - Opening each Admin file, the owner is never refused by the map, and
 *   neither is a visitor who has not signed in: they are sent to sign in,
 *   or answered by the file itself.
 * - A Commenter is refused by the map everywhere but the files that answer
 *   a Commenter themselves: Admin sign-in and sign-out, the Stream's
 *   composer and like button, sharing to the site, and the Stream's quick
 *   edit and Trash actions.
 *
 * BMS_ROUTE_MAP_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_ROUTE_MAP_TEST_SOURCE') ?: dirname(__DIR__), '/');
const ARM_REFUSED = 'You do not have permission to access this area.';
// The Admin files that answer a Commenter themselves.
const ARM_COMMENTER_FILES = ['login.php', 'logout.php', 'share-target.php', 'stream-composer.php', 'stream-like.php', 'stream-quick-edit.php', 'stream-trash.php'];

/** How a response answers: its status, "refused" when the route map refused it, and where a redirect goes, without its query. */
function arm_outcome(array $response): string
{
    $location = preg_replace(['#^https?://[^/]+#', '/\?.*$/'], '', $response['location']) ?? '';
    return $response['status'] . (str_contains($response['body'], ARM_REFUSED) ? ' refused' : '') . ($location !== '' ? ' ' . $location : '');
}

$site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
$root = bts_site($site)['root'];
$files = array_values(array_filter(array_map('basename', glob($root . '/admin/*.php') ?: []), static fn(string $name): bool => !str_starts_with($name, '_')));
sort($files);
bts_expect(count($files) > 50, 'The install has its Admin files (' . count($files) . ')');

bts_section('The route map lists every Admin file', static function () use ($site, $files): void {
    $map = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/auth.php';
        $map = [];
        foreach ($arguments['files'] as $file) {
            $map[$file] = bms_admin_route_capability($file);
        }
        bts_out($map);
        PHP, ['files' => $files]);
    $unlisted = array_keys(array_filter($map, static fn(mixed $need): bool => !is_string($need) || $need === ''));
    bts_check($unlisted === [], 'Every Admin file but the parts of other screens is listed (not listed: ' . ($unlisted === [] ? 'none' : implode(', ', $unlisted)) . ')');
    $open = array_keys(array_filter($map, static fn(mixed $need): bool => $need === 'visitor' || $need === 'signed_in'));
    sort($open);
    bts_check($open === ['login.php', 'logout.php', 'stream-composer.php', 'stream-like.php'], 'Only sign-in, sign-out, and the Stream\'s composer and like button need no capability (' . implode(', ', $open) . ')');
});

$owner = bts_login($site);
$reader = bts_login($site, 'reader');

bts_section('An Admin file the route map does not list is refused', static function () use ($site, $root, $owner, $reader): void {
    $file = 'route-map-unlisted-fixture.php';
    file_put_contents($root . '/admin/' . $file, "<?php\nrequire_once __DIR__ . '/../_bonumark_stream/app/auth.php';\nbms_require_login();\necho 'The unlisted Admin file answered.';\n");
    try {
        foreach (['The owner' => $owner, 'A Commenter' => $reader] as $who => $jar) {
            $response = bts_request($site, '/admin/' . $file, $jar);
            bts_check(arm_outcome($response) === '403 refused' && !str_contains($response['body'], 'answered'), $who . ' is refused (' . arm_outcome($response) . ')');
        }
        $visitor = [];
        $response = bts_request($site, '/admin/' . $file, $visitor);
        bts_check(arm_outcome($response) === '302 /admin/login.php', 'A visitor who has not signed in is sent to sign in (' . arm_outcome($response) . ')');
    } finally {
        unlink($root . '/admin/' . $file);
    }
});

bts_section('Opening each Admin file, only a Commenter is refused by the route map', static function () use ($site, $files, $owner, $reader): void {
    $refused = ['owner' => [], 'commenter' => [], 'visitor' => []];
    $answered = [];
    foreach ($files as $file) {
        foreach (['owner' => $owner, 'commenter' => $reader, 'visitor' => []] as $who => $jar) {
            $outcome = arm_outcome(bts_request($site, '/admin/' . $file, $jar));
            if (str_contains($outcome, 'refused')) {
                $refused[$who][] = $file;
            } elseif ($who === 'commenter') {
                $answered[] = $file . ' ' . $outcome;
            }
        }
    }
    bts_check($refused['owner'] === [], 'The owner is refused by the map nowhere (refused: ' . ($refused['owner'] === [] ? 'none' : implode(', ', $refused['owner'])) . ')');
    bts_check($refused['visitor'] === [], 'A visitor who has not signed in is refused by the map nowhere (refused: ' . ($refused['visitor'] === [] ? 'none' : implode(', ', $refused['visitor'])) . ')');
    $expected = array_values(array_diff($files, ARM_COMMENTER_FILES));
    bts_check($refused['commenter'] === $expected, 'A Commenter is refused by the map at every Admin file but ' . count(ARM_COMMENTER_FILES) . ' (not refused: ' . implode('; ', $answered) . ')');
    $notRefused = array_values(array_diff($files, $refused['commenter']));
    bts_check($notRefused === ARM_COMMENTER_FILES, 'A Commenter is answered by sign-in, sign-out, the Stream\'s composer, like button, quick edit and Trash actions, and sharing to the site, as before');
});

bts_finish('Admin route map regression');
