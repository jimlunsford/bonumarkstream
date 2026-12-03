<?php
/**
 * Palette consistency regression test (Work 56).
 *
 * The Admin palette is black, white, and neutral gray, with hue only for
 * status, and every Admin color comes from the --admin-* tokens in
 * assets/admin-shell.css. Disposable installs are opened in Chrome, which
 * records every color each state renders that is not the value of an
 * --admin-* token where it is used:
 *
 * - the installer: the setup key, a wrong key, the welcome screen, the
 *   database step with and without a connection error, site setup with and
 *   without an error, and the installer's error page.
 *
 * BMS_PALETTE_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. Requires Chrome and the
 * playwright-core module (NODE_PATH), and BMS_DB_* with
 * BMS_DB_DANGER_RESET=1. BMS_PALETTE_REPORT optionally names a directory to
 * keep the browser log, the recorded colors, and a screenshot of every state
 * at 1440 x 900 and 390 x 844.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PALETTE_TEST_SOURCE') ?: dirname(__DIR__);
$keepReport = (string)getenv('BMS_PALETTE_REPORT') !== '';
$report = $keepReport ? (string)getenv('BMS_PALETTE_REPORT') : sys_get_temp_dir() . '/bms-palette-' . bin2hex(random_bytes(4));
@mkdir($report, 0700, true);

/** Run one browser scenario against a site and return what it recorded. */
function palette_browser(string $scenario, string $site, string $report, array $arguments = []): array
{
    $log = $report . '/browser-' . $scenario . '.log';
    $process = proc_open(['node', __DIR__ . '/palette-browser-test.cjs', $scenario, bts_site($site)['base'], $report, json_encode($arguments, JSON_UNESCAPED_SLASHES)], [0 => ['pipe', 'r'], 1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes);
    fclose($pipes[0]);
    $status = proc_close($process);
    $results = json_decode((string)@file_get_contents($report . '/results-' . $scenario . '.json'), true);
    if ($status !== 0 || !is_array($results)) {
        fwrite(STDOUT, (string)@file_get_contents($log));
    }
    bts_check($status === 0 && is_array($results), 'Chrome completed the ' . $scenario . ' scenario (' . implode(', ', (array)($results['steps'] ?? [])) . ')');
    return is_array($results) ? $results : [];
}

/** Check that a recorded state renders only --admin-* token colors at both sizes. */
function palette_expect_tokens(array $results, string $state, string $label): void
{
    $entry = $results['states'][$state] ?? null;
    $problems = [];
    foreach (['desktop', 'phone'] as $size) {
        $scan = $entry['sizes'][$size] ?? null;
        if (!is_array($scan) || isset($scan['missing']) || (int)($scan['checked'] ?? 0) === 0) {
            $problems[] = $size . ': not rendered' . (isset($scan['missing']) ? ' (' . $scan['missing'] . ')' : '');
            continue;
        }
        foreach ((array)$scan['violations'] as $violation) {
            $problems[] = $size . ': ' . $violation;
        }
    }
    $count = count($problems);
    bts_check($count === 0, $label . ($count === 0 ? '' : ' (' . $count . ' outside the palette, such as ' . implode('; ', array_slice($problems, 0, 4)) . ')'));
}

function palette_node_ready(): bool
{
    $resolve = proc_open(['node', '-e', "require.resolve('playwright-core')"], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return bts_check(proc_close($resolve) === 0, 'Node.js can load playwright-core (set NODE_PATH)');
}

if (!palette_node_ready()) {
    bts_finish('Palette consistency test');
}

bts_section('Installer (K3)', static function () use ($source, $report): void {
    $site = bts_site_start(['source' => $source, 'install' => false]);
    $root = bts_site($site)['root'];
    $cookies = [];
    bts_request($site, '/install.php', $cookies);
    $keyFile = (string)@file_get_contents($root . '/_bonumark_stream/setup-key.php');
    $key = preg_match('/^ \* Setup key: ([A-Za-z0-9-]+)\s*$/m', $keyFile, $match) === 1 ? $match[1] : '';
    if (!bts_check($key !== '', 'The installer wrote a setup key')) {
        return;
    }
    $results = palette_browser('installer', $site, $report, [
        'key' => $key,
        'password' => BTS_OWNER_PASSWORD,
        'db' => ['host' => (string)getenv('BMS_DB_HOST') . ((string)getenv('BMS_DB_PORT') !== '' ? ':' . getenv('BMS_DB_PORT') : ''), 'name' => (string)getenv('BMS_DB_NAME'),
            'user' => (string)getenv('BMS_DB_USER'), 'password' => (string)getenv('BMS_DB_PASS'), 'prefix' => bts_site($site)['prefix']],
    ]);
    foreach ([
        'installer-setup-key' => 'The setup key screen',
        'installer-setup-key-error' => 'The setup key screen with a wrong key',
        'installer-welcome' => 'The welcome screen',
        'installer-database' => 'The database step',
        'installer-database-error' => 'The database step with a connection error',
        'installer-setup' => 'The site setup step',
        'installer-setup-error' => 'The site setup step with an error',
    ] as $state => $label) {
        palette_expect_tokens($results, $state, $label . ' renders only --admin-* token colors');
    }
    bts_check(preg_match('#/admin(?:/|$)#', (string)($results['values']['installedUrl'] ?? '')) === 1, 'The install completes and opens Admin');

    // The installer's error page, shown when it cannot write its setup key.
    $broken = bts_site_start(['source' => $source, 'install' => false]);
    mkdir(bts_site($broken)['root'] . '/_bonumark_stream/setup-key.php', 0700);
    $error = palette_browser('installer-error', $broken, $report);
    bts_check((int)($error['values']['status'] ?? 0) === 503, 'The installer shows its error page when it cannot write the setup key (HTTP ' . (int)($error['values']['status'] ?? 0) . ')');
    palette_expect_tokens($error, 'installer-error-page', 'The installer error page renders only --admin-* token colors');
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Palette consistency test');
