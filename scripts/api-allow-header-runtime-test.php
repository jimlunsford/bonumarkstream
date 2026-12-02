<?php
/**
 * API resources name the methods they serve: HTTP regression test
 * (Work 55B).
 *
 * A request with a method an API resource does not serve is answered 405
 * Method Not Allowed with an Allow header. The header names exactly the
 * methods the resource serves: each method it names is served, and each
 * method it leaves out is refused. /api/v1/stream/posts serves GET, HEAD,
 * and POST.
 *
 * BMS_API_ALLOW_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_API_ALLOW_TEST_SOURCE') ?: dirname(__DIR__);
$site = bts_site_start(['source' => $source]);

/** Send one request without credentials; only the method matters here. */
function aa_request(string $site, string $path, string $method): array
{
    $jar = [];
    $options = ['method' => $method];
    if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
        $options['headers'] = ['Content-Type: application/json'];
        $options['body'] = '{}';
    }
    return bts_request($site, $path, $jar, null, $options);
}

$resources = [
    '/api/v1/stream/posts' => ['GET', 'HEAD', 'POST'],
    '/api/v1/status' => ['GET', 'HEAD'],
    '/api/v1/media' => ['POST'],
    '/api/v1/media/import' => ['POST'],
];
$methods = ['GET', 'HEAD', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'];

foreach ($resources as $path => $served) {
    bts_section($path . ' names the methods it serves', static function () use ($site, $path, $served, $methods): void {
        foreach ($methods as $method) {
            $response = aa_request($site, $path, $method);
            if (in_array($method, $served, true)) {
                bts_check($response['status'] !== 405, $method . ' is served');
                continue;
            }
            bts_check($response['status'] === 405, $method . ' is refused with 405 Method Not Allowed');
            $allow = bts_header($response, 'Allow');
            bts_check($allow === implode(', ', $served), $method . ' is answered with Allow: ' . implode(', ', $served) . ($allow === implode(', ', $served) ? '' : ' (got "' . $allow . '")'));
        }
    });
}

bts_finish('API Allow header test');
