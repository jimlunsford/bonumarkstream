<?php
/**
 * The runtime tests' own web server (scripts/fixtures/disposable-site.php):
 * a site whose port another program took is served on another one, and a
 * server that doesn't start says what its log holds.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

bts_section('A port another program took', static function (): void {
    $taken = bts_free_address();
    $listener = stream_socket_server('tcp://' . $taken, $error, $message);
    bts_expect(is_resource($listener), 'Another program listens on ' . $taken);

    $site = bts_site_start(['first_address' => $taken]);
    $address = bts_site($site)['address'];
    bts_check($address !== $taken, 'The site is served on another port');
    $stored = bts_run($site, "bts_out([bms_setting('base_url'), bms_config()['base_url'] ?? '']);");
    bts_check_same($stored, ['http://' . $address, 'http://' . $address], 'The address the site has stored');
    $cookies = [];
    bts_check_same(bts_request($site, '/', $cookies)['status'], 200, 'Its home page');
    $cookies = bts_login($site);
    bts_check_same(bts_request($site, '/admin/index.php', $cookies)['status'], 200, 'The Dashboard, signed in there');

    $fixed = bts_site_start(['serve' => false, 'address' => $taken]);
    $said = '';
    $began = microtime(true);
    try {
        bts_server_launch($fixed);
    } catch (RuntimeException $e) {
        $said = $e->getMessage();
    }
    bts_check(str_contains($said, 'did not start at ' . $taken) && str_contains($said, 'Failed to listen'), 'A server that cannot start says why, from its log');
    bts_check(microtime(true) - $began < 10, 'It is not waited for once its process has ended');
    bts_check(is_resource($listener) && !feof($listener), 'The other program goes on');
});

bts_finish('Disposable site test');
