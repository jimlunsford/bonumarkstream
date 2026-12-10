<?php
/** Force a real first-bind collision in EVERY Remote API HTTP scenario, in a disposable copy. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(403); exit('CLI only.'); }
require __DIR__ . '/fixtures/disposable-site.php';
require_once __DIR__ . '/api-test-server.php';
if (getenv('BMS_DB_DANGER_RESET') !== '1') { fwrite(STDERR, "BMS_DB_DANGER_RESET=1 required.\n"); exit(1); }
$root = sys_get_temp_dir() . '/bms-api-collision-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
$foreign = null;
try {
    $source = dirname(__DIR__);
    mkdir($root . '/source', 0700);
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($iterator as $item) {
        $relative = substr($item->getPathname(), strlen($source) + 1);
        if (str_starts_with($relative, '.git' . DIRECTORY_SEPARATOR) || $relative === '.git'
            || in_array(str_replace(DIRECTORY_SEPARATOR, '/', $relative), ['_bonumark_stream/config.php', '_bonumark_stream/installed.lock'], true)) { continue; }
        $target = $root . '/source/' . $relative;
        if ($item->isDir()) { mkdir($target, 0700); }
        elseif ($item->isFile()) { copy($item->getPathname(), $target); }
    }
    file_put_contents($root . '/foreign.php', '<?php file_put_contents(' . var_export($root . '/requests.log', true) . ', $_SERVER["REQUEST_URI"] . "\n", FILE_APPEND); echo "foreign unchanged";');
    $foreign = BmsApiTestServer::start($root, $root . '/foreign.php');
    $port = (int)parse_url($foreign->base, PHP_URL_PORT);
    $helper = $root . '/source/scripts/api-test-server.php';
    $code = (string)file_get_contents($helper);
    $anchor = '$port = $selectPort !== null ? $selectPort($attempt) : self::availablePort();';
    // Each server's first attempt takes the foreign listener's port and is logged as one launch.
    $code = str_replace($anchor, 'if ($attempt === 1) { file_put_contents(' . var_export($root . '/launches.log', true) . ', "launch\\n", FILE_APPEND); } $port = $attempt === 1 ? ' . $port . ' : self::availablePort();', $code, $count);
    if ($count !== 1) { throw new RuntimeException('Collision instrumentation anchor changed'); }
    $code = str_replace('$server->diagnostics[] = $message;', '$server->diagnostics[] = $message; file_put_contents(' . var_export($root . '/collisions.log', true) . ', $message . "\n", FILE_APPEND);', $code);
    file_put_contents($helper, $code);
    $suite = bts_command([PHP_BINARY, $root . '/source/scripts/api-database-smoke-test.php'], $root . '/suite.log', 120, null, $root . '/source');
    if ($suite['timed_out']) { throw new RuntimeException('Collision integration suite exceeded 120 seconds'); }
    $exit = $suite['status'];
    $output = (string)file_get_contents($root . '/suite.log');
    echo $output;
    if ($exit !== 0 || !str_contains($output, 'Remote API database smoke test passed.')) {
        throw new RuntimeException('Collision integration smoke suite failed, exit ' . $exit);
    }
    $collisionLog = (string)file_get_contents($root . '/collisions.log');
    echo $collisionLog;
    $launches = substr_count((string)@file_get_contents($root . '/launches.log'), "launch\n");
    $collisions = substr_count($collisionLog, 'Confirmed bind collision');
    if ($launches < 2 || $collisions !== $launches) {
        throw new RuntimeException('Expected one confirmed collision in each HTTP scenario (' . $launches . ' launches, ' . $collisions . ' confirmed collisions)');
    }
    // Each scenario's parent normally suppresses successful child stderr. Startup diagnostics
    // are verified by the focused tests; this test verifies actual route assertions and isolation.
    $requests = is_file($root . '/requests.log') ? file($root . '/requests.log', FILE_IGNORE_NEW_LINES) : [];
    foreach ($requests as $request) {
        if (!str_starts_with($request, '/__bms_test_ready_')) {
            throw new RuntimeException('Application assertion reached unrelated listener: ' . $request);
        }
    }
    $response = file_get_contents($foreign->base . '/still-alive');
    if ($response !== 'foreign unchanged') { throw new RuntimeException('Unrelated listener changed'); }
    echo "PASS complete Remote API suite with forced first-bind collisions in all {$launches} HTTP scenarios; unrelated listener unchanged; no application assertions reached it.\n";
} finally {
    if ($foreign !== null) { $foreign->stop(); }
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($iterator as $item) { $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname()); }
    rmdir($root);
}
