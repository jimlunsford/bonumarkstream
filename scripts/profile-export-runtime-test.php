<?php
/**
 * Profile export failures: HTTP regression test (Work 55A).
 *
 * A Profile export that failed was an uncaught exception, and the person
 * exporting got a blank HTTP 500. A disposable install exports the owner's
 * Profile through Edit Profile → Download Profile ZIP over real HTTP:
 *
 * - When the export folder cannot be created (a file is in its place), and
 *   when the ZIP cannot be written (a folder is in its place), the Profile
 *   page opens with the reason, under the account page's rule, and nothing
 *   is left in _bonumark_stream/tmp/.
 * - The ZIP writer, failing after its first entry, leaves no file.
 * - Once the cause is gone, the export downloads, and its file is removed.
 *
 * BMS_PROFILE_EXPORT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, to show what it does.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PROFILE_EXPORT_TEST_SOURCE') ?: dirname(__DIR__);

/** Download Profile ZIP from the Profile page, as the owner does. */
function profile_export_request(string $site, array &$cookies): array
{
    $page = bts_request($site, '/account.php?section=profile', $cookies);
    return bts_request($site, '/profile-export.php', $cookies, bts_form_fields($page['body'], 'profile-portability-form'), ['timeout' => 120]);
}

/** Every file and folder in _bonumark_stream/tmp/, with each file's size. @return array<string,string> */
function profile_export_tmp(string $site): array
{
    clearstatcache(true);
    $root = bts_site($site)['root'] . '/_bonumark_stream/tmp';
    $entries = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        $entries[substr($item->getPathname(), strlen($root) + 1)] = $item->isDir() ? 'folder' : (string)$item->getSize();
    }
    ksort($entries);
    return $entries;
}

/** The account page's notice, as text. */
function profile_export_notice(string $html): string
{
    preg_match_all('#<div class="account-notice account-notice-(\w+)">(.*?)</div>#s', $html, $matches, PREG_SET_ORDER);
    return implode(' ', array_map(static fn(array $match): string => $match[1] . ': ' . trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES, 'UTF-8')), $matches));
}

/** The response's status and the start of its body, for the notes. */
function profile_export_describe(array $response): string
{
    $body = trim(preg_replace('/\s+/', ' ', strip_tags($response['body'])) ?? '');
    return 'HTTP ' . $response['status'] . ($response['location'] !== '' ? ' to ' . $response['location'] : '') . ', ' . strlen($response['body']) . ' bytes' . ($body !== '' ? ': ' . substr($body, 0, 120) : '');
}

/** Follow a failed export to the page it returns to; [] when it did not return to the Profile page. */
function profile_export_follow(string $site, array &$cookies, array $response): array
{
    if ($response['status'] !== 302 || !str_contains($response['location'], 'account.php?section=profile')) {
        return [];
    }
    $path = (string)parse_url($response['location'], PHP_URL_PATH);
    $query = (string)parse_url($response['location'], PHP_URL_QUERY);
    return bts_request($site, $path . ($query !== '' ? '?' . $query : ''), $cookies);
}

bts_section('A Profile export that cannot create its folder', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $cookies = bts_login($site);
    $folder = bts_site($site)['root'] . '/_bonumark_stream/tmp/profile-exports';
    file_put_contents($folder, 'A file where the export folder belongs.');
    $before = profile_export_tmp($site);

    $response = profile_export_request($site, $cookies);
    fwrite(STDOUT, '  The export answered ' . profile_export_describe($response) . "\n");
    bts_check($response['status'] !== 500, 'The failed export is not a blank HTTP 500');
    $page = profile_export_follow($site, $cookies, $response);
    bts_check($page !== [], 'The failed export returns to the Profile page');
    $notice = $page !== [] ? profile_export_notice($page['body']) : '';
    fwrite(STDOUT, '  Notice: ' . $notice . "\n");
    bts_check($notice === 'error: Could not prepare the Profile export folder.', 'The Profile page says why the export failed');
    bts_check($page !== [] && str_contains($page['body'], 'profile-portability-form'), 'The Profile page offers the export again');
    bts_check(profile_export_tmp($site) === $before, 'Nothing is left in _bonumark_stream/tmp/');
    $again = bts_request($site, '/account.php?section=profile', $cookies);
    bts_check(profile_export_notice($again['body']) === '', 'The notice is shown once');
    bts_site_stop($site);
});

bts_section('A Profile export whose ZIP cannot be written', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $cookies = bts_login($site);
    $folder = bts_site($site)['root'] . '/_bonumark_stream/tmp/profile-exports';
    mkdir($folder, 0755, true);
    // A folder in the place of every name the ZIP can get in the next minute.
    $taken = [];
    for ($second = -5; $second <= 60; $second++) {
        $taken[] = $folder . '/bonumark-profile-owner-' . gmdate('Ymd-His', time() + $second) . '.zip';
        mkdir(end($taken), 0755);
    }
    $before = profile_export_tmp($site);

    $response = profile_export_request($site, $cookies);
    fwrite(STDOUT, '  The export answered ' . profile_export_describe($response) . "\n");
    bts_check($response['status'] !== 500, 'The failed export is not a blank HTTP 500');
    $page = profile_export_follow($site, $cookies, $response);
    $notice = $page !== [] ? profile_export_notice($page['body']) : '';
    fwrite(STDOUT, '  Notice: ' . $notice . "\n");
    bts_check(in_array($notice, ['error: Could not create the Profile export ZIP.', 'error: Could not write the Profile export ZIP.'], true), 'The Profile page says why the export failed');
    bts_check(profile_export_tmp($site) === $before, 'Nothing is left in _bonumark_stream/tmp/, not even a ZIP written in part');

    // Once the folders are gone, the export downloads, and leaves no file.
    foreach ($taken as $path) {
        rmdir($path);
    }
    $response = profile_export_request($site, $cookies);
    $file = tempnam(sys_get_temp_dir(), 'bms-profile-export-');
    file_put_contents($file, $response['body']);
    $zip = new ZipArchive();
    $opened = $zip->open($file, ZipArchive::CHECKCONS) === true;
    $json = $opened ? json_decode((string)$zip->getFromName('profile.json'), true) : null;
    if ($opened) {
        $zip->close();
    }
    unlink($file);
    bts_check($response['status'] === 200 && str_contains(bts_header($response, 'Content-Type'), 'application/zip') && (string)($json['profile']['username'] ?? '') === 'owner', 'Once the cause is gone, the Profile ZIP downloads');
    bts_check(profile_export_tmp($site) === ['profile-exports' => 'folder'], 'The downloaded export leaves no file');
    bts_site_stop($site);
});

bts_section('The Profile ZIP writer failing part way', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    // An interest that is no text: profile.json is added, then profile.md fails.
    $result = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profile-portability.php';
        $path = __DIR__ . '/_bonumark_stream/tmp/profile-writer-test.zip';
        try {
            bms_profile_portability_write_zip($path, ['profile' => ['username' => 'owner', 'interests' => [new stdClass()]]], []);
            $failed = '';
        } catch (Throwable $e) {
            $failed = get_class($e);
        }
        clearstatcache(true);
        bts_out(['failed' => $failed, 'left' => file_exists($path), 'size' => file_exists($path) ? filesize($path) : 0]);
        PHP);
    fwrite(STDOUT, '  The writer ' . (($result['failed'] ?? '') !== '' ? 'failed with ' . $result['failed'] : 'did not fail') . ($result['left'] ?? false ? ' and left a ' . (int)$result['size'] . '-byte ZIP' : ' and left no file') . "\n");
    bts_check(($result['failed'] ?? '') !== '', 'The writer reports the failure');
    bts_check(($result['left'] ?? true) === false, 'The writer leaves no ZIP written in part');
    bts_site_stop($site);
});

bts_finish('Profile export test');
