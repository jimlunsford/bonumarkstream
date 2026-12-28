<?php
/**
 * Outbound requests, unit test (Work 64B). Needs no database; the last
 * section serves its own responses on a loopback address.
 *
 * Link previews, remote media imports and ActivityPub federation fetch
 * through one helper, bms_outbound_request() in outbound-request.php. Each
 * check runs through every fetcher it applies to, from the fetcher's own
 * function, with a transport that stands in for cURL and records each
 * request, and a resolver that stands in for DNS and records each lookup.
 *
 * - A URL is refused before any request, with the fetcher's own message,
 *   when it is longer than 2,048 characters, holds a space or a control
 *   character, has no host, names a user or a password, uses a scheme or a
 *   port the fetcher does not, or carries a fragment where the fetcher takes
 *   none; and before any lookup when its host names the local machine or
 *   network. A host that resolves to no address, or to any address that is
 *   not public, is refused before any request.
 * - A request goes to the addresses the host resolved to, in their order,
 *   with the fetcher's own limits: method, schemes, times, response size,
 *   user agent, headers and redirects.
 * - Redirects: each fetcher follows as many as before and only the forms it
 *   followed before, and checks each new URL from the start before it
 *   requests it.
 * - Each way a request can be refused or fail reaches the fetcher's own
 *   message; a link preview keeps what came before a page stopped.
 * - A cURL built with a libcurl older than 7.49, which has no
 *   CURLOPT_CONNECT_TO, makes no request: each fetcher says it needs 7.49,
 *   and System Check's libcurl version row warns. A PHP started without its
 *   ini files, where cURL is a shared extension, stands in for one.
 * - cURL, against a loopback server: response headers stop at 64 KiB and
 *   the body at the fetcher's size, a host name connects to the address it
 *   was checked with, only the fetcher's schemes are spoken, and nothing is
 *   returned from an address that is not public, not even part of a body.
 * - A host that cURL would read another way, with %XX in it or a character
 *   outside ASCII, is refused before any lookup, so neither it nor a
 *   redirect to it reaches a local listener, whatever DNS says; the
 *   connection goes to the checked address and port whatever name cURL
 *   reads in the URL; and no proxy is used, not even one the environment
 *   names.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

define('BMS_STATELESS_PROTOCOL_REQUEST', true);
$root = dirname(__DIR__);
require __DIR__ . '/fixtures/disposable-site.php';
require_once $root . '/_bonumark_stream/app/functions.php';
require_once $root . '/_bonumark_stream/app/link-preview.php';
require_once $root . '/_bonumark_stream/app/import-media.php';
require_once $root . '/_bonumark_stream/app/activitypub-security.php';

/** DNS for the test: each host's addresses, in order. */
const BOR_DNS = [
    'public.example' => ['93.184.216.34', '2606:4700:4700::1111'],
    'other.example' => ['198.41.0.4'],
    'mixed.example' => ['93.184.216.34', '10.0.0.1'],
    'mapped.example' => ['::ffff:127.0.0.1'],
    'metadata.example' => ['169.254.169.254'],
    'xn--bcher-kva.example' => ['93.184.216.34'],
];

/**
 * A recording transport and resolver. The transport answers each request
 * with the next of $responses, or with 200 and a small PNG when none is
 * left; a response that is an exception is thrown.
 */
function bor_network(array $responses = []): array
{
    $log = (object)['requests' => [], 'lookups' => []];
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    $transport = static function (array $target, array $request) use ($log, &$responses, $png): mixed {
        $log->requests[] = ['target' => $target, 'request' => $request];
        $response = array_shift($responses) ?? ['status' => 200, 'headers' => ['content-type' => ['image/png']], 'body' => $png, 'content_type' => 'image/png', 'primary_ip' => (string)($target['addresses'][0] ?? '')];
        if ($response instanceof Throwable) {
            throw $response;
        }
        return $response;
    };
    $resolver = static function (string $host) use ($log): array {
        $log->lookups[] = $host;
        return BOR_DNS[$host] ?? [];
    };
    return [$transport, $resolver, $log];
}

/** A redirect to $location. */
function bor_redirect(string $location, int $status = 302): array
{
    return ['status' => $status, 'headers' => ['location' => [$location]], 'body' => '', 'content_type' => '', 'primary_ip' => ''];
}

/**
 * The fetchers, each from its own function: what it requests with a
 * transport and a resolver, returning '' or throwing its own exception.
 */
function bor_fetchers(): array
{
    return [
        'link preview' => static function (string $url, callable $transport, callable $resolver): string {
            bms_link_preview_fetch_html($url, 262144, $transport, $resolver);
            return '';
        },
        'remote media import' => static function (string $url, callable $transport, callable $resolver): string {
            $image = bms_import_download_remote_image($url, $transport, $resolver);
            @unlink((string)$image['path']);
            return '';
        },
        'ActivityPub' => static function (string $url, callable $transport, callable $resolver): string {
            bms_activitypub_http_request($url, [], $transport, $resolver);
            return '';
        },
    ];
}

/** The fetcher's message for a URL refused for $reason. */
function bor_refusal(string $fetcher, string $reason): string
{
    return match ($fetcher) {
        'link preview' => 'That URL cannot be previewed safely.',
        'remote media import' => 'Remote image URL was rejected for safety.',
        'ActivityPub' => match ($reason) {
            'url' => 'The remote URL is invalid.',
            'scheme', 'host', 'credentials', 'fragment' => 'Federation URLs must use public HTTPS without credentials.',
            'port' => 'The remote URL port is invalid.',
            'local_name' => 'The remote host is not public.',
            'unresolved' => 'The remote host could not be resolved.',
            'not_public' => 'The remote host resolved to a non-public address.',
        },
    };
}

/** Run $fetcher on $url; the message it threw, or '' when it returned. */
function bor_attempt(callable $fetch, string $url, callable $transport, callable $resolver): string
{
    try {
        $fetch($url, $transport, $resolver);
        return '';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    }
}

bts_section('Every fetcher refuses a URL before any request', static function (): void {
    $long = 'https://public.example/' . str_repeat('a', 2026);
    // [URL, why it is refused (for each fetcher, where they differ), the fetchers that take it]
    $cases = [
        [$long, 'url', []],
        ['https://public.example/' . str_repeat('a', 2025), '', ['link preview', 'remote media import', 'ActivityPub']],
        ['https://public.example/a b', 'url', []],
        ["https://public.example/a\tb", 'url', []],
        ["https://public.example/a\x01b", 'url', []],
        ["https://public.example/a\x7fb", 'url', []],
        ["https://public.example/a\nb", 'url', []],
        ['ftp://public.example/image.png', 'scheme', []],
        ['file:///etc/hosts', 'scheme', []],
        ['gopher://public.example/', 'scheme', []],
        ['http://public.example/image.png', 'scheme', ['link preview', 'remote media import']],
        ['https:/image.png', 'host', []],
        ['https://user:secret@public.example/image.png', 'credentials', []],
        ['https://user@public.example/image.png', 'credentials', []],
        ['https://public.example/image.png#part', 'fragment', ['link preview', 'remote media import']],
        ['https://public.example:8443/image.png', 'port', ['ActivityPub']],
        ['http://public.example:8080/image.png', ['link preview' => 'port', 'remote media import' => 'port', 'ActivityPub' => 'scheme'], []],
        ['https://public.example:0/image.png', 'port', []],
        ['https://public.example:443/image.png', '', ['link preview', 'remote media import', 'ActivityPub']],
        ['https://localhost/image.png', 'local_name', []],
        ['https://LOCALHOST./image.png', 'local_name', []],
        ['https://api.localhost/image.png', 'local_name', []],
        ['https://printer.local/image.png', 'local_name', []],
        ['https://db.internal/image.png', 'local_name', []],
        ['https://nas.home.arpa/image.png', 'local_name', []],
        ['https://nothing.example/image.png', 'unresolved', []],
        ['https://mixed.example/image.png', 'not_public', []],
        ['https://mapped.example/image.png', 'not_public', []],
        ['https://metadata.example/image.png', 'not_public', []],
        ['https://127.0.0.1/image.png', 'not_public', []],
        ['https://10.1.2.3/image.png', 'not_public', []],
        ['https://[::1]/image.png', 'not_public', []],
        ['https://[::ffff:192.168.1.1]/image.png', 'not_public', []],
        ['https://[fd00::1]/image.png', 'not_public', []],
        ['https://0x7f000001/image.png', 'unresolved', []],
        ['https://a%2eb.example/image.png', 'host', []],
        ['https://%6c%6f%63%61%6c%68%6f%73%74/image.png', 'host', []],
        ['https://public%2eexample/image.png', 'host', []],
        ["https://b\u{00FC}cher.example/image.png", 'host', []],
        ["https://a\u{FF0E}localhost/image.png", 'host', []],
        ["https://\u{FF4C}\u{FF4F}\u{FF43}\u{FF41}\u{FF4C}\u{FF48}\u{FF4F}\u{FF53}\u{FF54}/image.png", 'host', []],
        ["https://public.example\u{3002}/image.png", 'host', []],
        ['https://[fe80::1%25eth0]/image.png', 'host', []],
        ['https://xn--bcher-kva.example/image.png', '', ['link preview', 'remote media import', 'ActivityPub']],
        ['https://public.example/%2e%2e/b%C3%BCcher.png', '', ['link preview', 'remote media import', 'ActivityPub']],
        ['https://public.example/image.png', '', ['link preview', 'remote media import', 'ActivityPub']],
        ['https://93.184.216.34/image.png', '', ['link preview', 'remote media import', 'ActivityPub']],
    ];
    foreach (bor_fetchers() as $fetcher => $fetch) {
        foreach ($cases as [$url, $reason, $takes]) {
            [$transport, $resolver, $log] = bor_network();
            $message = bor_attempt($fetch, $url, $transport, $resolver);
            $shown = bts_show(strlen($url) > 80 ? substr($url, 0, 40) . '... (' . strlen($url) . ' characters)' : $url);
            if (in_array($fetcher, $takes, true)) {
                bts_check($message === '' && count($log->requests) === 1, $fetcher . ' requests ' . $shown . ' (' . bts_show($message) . ')');
                continue;
            }
            $reason = is_array($reason) ? $reason[$fetcher] : $reason;
            $before = in_array($reason, ['url', 'scheme', 'host', 'credentials', 'fragment', 'port', 'local_name'], true);
            bts_check($message === bor_refusal($fetcher, $reason) && $log->requests === [] && (!$before || $log->lookups === []),
                $fetcher . ' refuses ' . $shown . ' before any ' . ($before ? 'lookup' : 'request') . ' (' . bts_show($message) . ')');
        }
    }

    // The URL checks a remote media import makes before it downloads, and
    // the federation checks that need no DNS.
    bts_check(bms_import_remote_image_fetch_target('http://10.0.0.1/image.png') === null && bms_import_remote_image_fetch_target('https://localhost/image.png') === null
        && bms_import_remote_image_fetch_target('https://93.184.216.34:8443/image.png') === null, 'An import refuses a URL it would not download');
    bts_check(bms_import_remote_image_fetch_target('https://93.184.216.34/image.png') === ['scheme' => 'https', 'host' => '93.184.216.34', 'port' => 443, 'ips' => ['93.184.216.34']]
        && bms_import_remote_image_fetch_target('http://[2606:4700:4700::1111]/i.png') === ['scheme' => 'http', 'host' => '2606:4700:4700::1111', 'port' => 80, 'ips' => ['2606:4700:4700::1111']], 'An import takes a public address, and says where it would download from');
    foreach (['https://user@remote.example/actor' => 'Federation URLs must use public HTTPS without credentials.', 'https://remote.example/actor#main-key' => 'Federation URLs must use public HTTPS without credentials.', 'https://remote.example:0/' => 'The remote URL port is invalid.'] as $url => $expected) {
        $message = '';
        try {
            bms_activitypub_validate_remote_url_syntax($url);
        } catch (BmsActivityPubSecurityException $e) {
            $message = $e->getMessage();
        }
        bts_check($message === $expected, 'Federation refuses ' . $url . ' without a lookup (' . bts_show($message) . ')');
    }
    bts_check(bms_activitypub_validate_remote_url_syntax('https://remote.example/actor#main-key', true)['host'] === 'remote.example', 'Federation takes a fragment where a key ID may carry one');
});

bts_section('A request goes to the checked addresses, with each fetcher\'s limits', static function (): void {
    $expected = [
        'link preview' => ['method' => 'GET', 'schemes' => ['http', 'https'], 'ports' => [80, 443], 'user_agent' => 'Bonumark Stream Link Preview', 'connect_timeout' => 3, 'timeout' => 5,
            'max_bytes' => 262144, 'oversize' => 'truncate', 'max_redirects' => 2, 'headers' => ['Accept: text/html,application/xhtml+xml;q=0.9,*/*;q=0.1']],
        'remote media import' => ['method' => 'GET', 'schemes' => ['http', 'https'], 'ports' => [80, 443], 'user_agent' => 'Bonumark Stream Importer', 'connect_timeout' => 5, 'timeout' => 20,
            'max_bytes' => 8 * 1024 * 1024, 'oversize' => 'fail', 'max_redirects' => 3],
        'ActivityPub' => ['method' => 'GET', 'schemes' => ['https'], 'ports' => null, 'user_agent' => 'Bonumark-Stream-ActivityPub/0.7', 'connect_timeout' => 3, 'timeout' => 10,
            'max_bytes' => 1048576, 'oversize' => 'fail', 'max_redirects' => 2, 'headers' => []],
    ];
    bts_check(bms_import_remote_image_max_bytes() === 8 * 1024 * 1024 && bms_activitypub_remote_document_max_bytes() === 1048576, 'The import and federation size limits are 8 MiB and 1 MiB');
    foreach (bor_fetchers() as $fetcher => $fetch) {
        [$transport, $resolver, $log] = bor_network();
        $message = bor_attempt($fetch, 'https://public.example/page.png', $transport, $resolver);
        $sent = $log->requests[0] ?? ['target' => [], 'request' => []];
        bts_check($message === '' && $log->lookups === ['public.example'], $fetcher . ' looks the host up once (' . bts_show($message) . ')');
        bts_check(($sent['target']['addresses'] ?? null) === BOR_DNS['public.example'] && ($sent['target']['host'] ?? '') === 'public.example' && ($sent['target']['port'] ?? 0) === 443,
            $fetcher . ' requests the addresses the host resolved to, in their order: ' . bts_show($sent['target']['addresses'] ?? null));
        foreach ($expected[$fetcher] as $limit => $value) {
            bts_check(($sent['request'][$limit] ?? null) === $value, $fetcher . ' requests with its own ' . $limit . ': ' . bts_show($sent['request'][$limit] ?? null));
        }
    }

    // Federation's own requests keep their sizes, methods and redirects.
    [$transport, $resolver, $log] = bor_network([['status' => 202, 'headers' => [], 'body' => '', 'content_type' => '', 'primary_ip' => '93.184.216.34']]);
    bms_activitypub_http_request('https://public.example/inbox', ['method' => 'POST', 'body' => '{"type":"Note"}', 'headers' => ['Content-Type: application/activity+json'], 'max_bytes' => 262144], $transport, $resolver);
    $sent = $log->requests[0]['request'] ?? [];
    bts_check(($sent['method'] ?? '') === 'POST' && ($sent['body'] ?? '') === '{"type":"Note"}' && ($sent['headers'] ?? []) === ['Content-Type: application/activity+json']
        && ($sent['max_bytes'] ?? 0) === 262144 && ($sent['max_redirects'] ?? -1) === 0, 'A federation delivery posts its body and headers, reads at most 256 KiB, and follows no redirect');
    [$transport, $resolver, $log] = bor_network([['status' => 200, 'headers' => [], 'body' => '', 'content_type' => '', 'primary_ip' => '93.184.216.34']]);
    bms_activitypub_http_request('https://public.example/', ['max_bytes' => 10, 'max_redirects' => 9], $transport, $resolver);
    bts_check(($log->requests[0]['request']['max_bytes'] ?? 0) === 1024 && ($log->requests[0]['request']['max_redirects'] ?? 0) === 3, 'A federation request reads at least 1 KiB and follows at most 3 redirects');
});

bts_section('Redirects are followed as before, each to a URL checked again', static function (): void {
    $fetchers = bor_fetchers();
    $image = ['status' => 200, 'headers' => ['content-type' => ['image/png']], 'body' => "\x89PNG\r\n\x1a\nfixture", 'content_type' => 'image/png', 'primary_ip' => '93.184.216.34'];

    // A remote media import follows three, in every form a browser does.
    [$transport, $resolver, $log] = bor_network([bor_redirect('/b/2.png'), bor_redirect('3.png'), bor_redirect('//other.example/4.png'), $image]);
    $downloaded = bms_import_download_remote_image('http://public.example/a/1.png', $transport, $resolver);
    @unlink((string)$downloaded['path']);
    $urls = array_map(static fn(array $sent): string => (string)$sent['target']['url'], $log->requests);
    bts_check($urls === ['http://public.example/a/1.png', 'http://public.example/b/2.png', 'http://public.example/b/3.png', 'http://other.example/4.png'], 'An import follows a path, a relative path and a URL without a scheme: ' . bts_show($urls));
    bts_check($log->lookups === ['public.example', 'public.example', 'public.example', 'other.example'], 'An import looks up each URL it is redirected to: ' . bts_show($log->lookups));
    [$transport, $resolver, $log] = bor_network([bor_redirect('https://other.example/2.png', 301), bor_redirect('https://public.example/3.png', 307), bor_redirect('https://public.example/4.png', 308), bor_redirect('https://public.example/5.png')]);
    bts_check(bor_attempt($fetchers['remote media import'], 'https://public.example/1.png', $transport, $resolver) === 'Remote image redirected too many times.' && count($log->requests) === 4, 'An import refuses a fourth redirect');
    foreach (['https://10.0.0.1/2.png', 'https://localhost/2.png', 'https://mixed.example/2.png', 'ftp://public.example/2.png', 'https://public.example:8443/2.png', 'https://user@public.example/2.png', '', "/2.png\r\nX-Injected: 1", 'javascript:alert(1)'] as $location) {
        [$transport, $resolver, $log] = bor_network([bor_redirect($location)]);
        $message = bor_attempt($fetchers['remote media import'], 'https://public.example/1.png', $transport, $resolver);
        bts_check($message === 'Remote image redirect target was rejected for safety.' && count($log->requests) === 1, 'An import does not follow a redirect to ' . bts_show($location) . ' (' . bts_show($message) . ')');
    }

    // A link preview follows two, in every form, each checked before it is
    // asked for, and is made only of an answer from 200 to 299.
    $page = static fn(string $body, string $type = 'text/html', int $status = 200): array => ['status' => $status, 'headers' => [], 'body' => $body, 'content_type' => $type, 'primary_ip' => '198.41.0.4'];
    [$transport, $resolver, $log] = bor_network([bor_redirect('https://other.example/a/', 301), bor_redirect('b/', 302), $page('<title>Moved here</title><meta property="og:image" content="pic.png">')]);
    $answered = '';
    $html = bms_link_preview_fetch_html('https://public.example/short', 262144, $transport, $resolver, $answered);
    $urls = array_map(static fn(array $sent): string => (string)$sent['target']['url'], $log->requests);
    $card = bms_link_preview_from_html('https://public.example/short', $html, $answered);
    bts_check($urls === ['https://public.example/short', 'https://other.example/a/', 'https://other.example/a/b/'], 'A link preview follows two redirects: ' . bts_show($urls));
    bts_check($card['url'] === 'https://public.example/short' && $card['title'] === 'Moved here' && $card['image'] === 'https://other.example/a/b/pic.png',
        'The card keeps the address as written, and reads a picture\'s address from the one that answered: ' . bts_show($card));
    [$transport, $resolver, $log] = bor_network([bor_redirect('/2'), bor_redirect('/3'), bor_redirect('/4')]);
    bts_check(bor_attempt($fetchers['link preview'], 'https://public.example/1', $transport, $resolver) === 'That address redirects too many times to preview.' && count($log->requests) === 3, 'A link preview refuses a third redirect');
    foreach (['https://10.0.0.1/', 'http://127.0.0.1/', 'https://localhost/', 'https://mixed.example/', 'ftp://public.example/', 'https://public.example:8443/', 'https://user@public.example/', '', 'javascript:alert(1)'] as $location) {
        [$transport, $resolver, $log] = bor_network([bor_redirect($location)]);
        $message = bor_attempt($fetchers['link preview'], 'https://public.example/', $transport, $resolver);
        bts_check($message !== '' && count($log->requests) === 1, 'A link preview does not follow a redirect to ' . bts_show($location) . ' (' . bts_show($message) . ')');
    }
    foreach ([[403, '<title>Just a moment...</title>'], [404, '<title>404 Not Found</title>'], [500, '<title>Error</title>']] as [$status, $body]) {
        [$transport, $resolver] = bor_network([$page($body, 'text/html', $status)]);
        bts_check(bor_attempt($fetchers['link preview'], 'https://public.example/', $transport, $resolver) === 'Preview request returned an error.', 'A link preview makes no card of a ' . $status . ' answer');
    }
    [$transport, $resolver] = bor_network([['status' => 301, 'headers' => [], 'body' => '<title>301 Moved Permanently</title>', 'content_type' => 'text/html', 'primary_ip' => '93.184.216.34']]);
    bts_check(bor_attempt($fetchers['link preview'], 'https://public.example/', $transport, $resolver) === 'That address redirects somewhere a preview cannot follow.', 'A link preview makes no card of a redirect that names nowhere');

    [$transport, $resolver, $log] = bor_network([bor_redirect('?x=1'), $page('<title>Query</title>')]);
    bms_link_preview_fetch_html('https://public.example/p/page?old=1', 262144, $transport, $resolver);
    bts_check((string)($log->requests[1]['target']['url'] ?? '') === 'https://public.example/p/page?x=1', 'A redirect to only a query stays at the same path: ' . bts_show($log->requests[1]['target']['url'] ?? null));

    // All of it takes at most 10 seconds: each request gets what is left.
    $asked = [];
    $slow = static function (array $target, array $request) use (&$asked): array {
        $asked[] = [$request['timeout'], $request['connect_timeout']];
        usleep(3100000);
        return bor_redirect('/' . count($asked));
    };
    $began = microtime(true);
    $message = bor_attempt($fetchers['link preview'], 'https://public.example/', $slow, static fn(string $host): array => BOR_DNS[$host] ?? []);
    bts_check($asked === [[5, 3], [5, 3], [3, 3]] && $message !== '' && microtime(true) - $began < 10, 'A link preview\'s requests share 10 seconds: ' . bts_show($asked));

    // Apostrophes and quotes inside a value stay, and so does a cut page's
    // title; pages in other character sets are read.
    $read = static function (string $body, string $type = 'text/html') use ($page): array {
        [$transport, $resolver] = bor_network([$page($body, $type)]);
        return bms_link_preview_from_html('https://public.example/x', bms_link_preview_fetch_html('https://public.example/x', 262144, $transport, $resolver));
    };
    $card = $read('<!-- <meta property="og:description" content="old"> --><script>var x = "<meta name=\'description\' content=\'no\'>";</script>'
        . '<meta property="og:description" content="Don\'t miss the town\'s fair"><meta content=\'She said "go" > now\' name=\'twitter:site\'>'
        . "<meta content='The \"Old\" Mill' property='og:site_name'><meta property=\"og:image\" content=\"/pics/o'neil.jpg\"><title>A &amp; B's</title>");
    bts_check($card['description'] === "Don't miss the town's fair" && $card['site_name'] === 'The "Old" Mill' && $card['image'] === "https://public.example/pics/o'neil.jpg" && $card['title'] === "A & B's",
        'Apostrophes and quotes inside a value stay: ' . bts_show($card));
    // A picture's address is whole or not there.
    foreach ([261 => true, 2048 => true, 2049 => false, 9000 => false] as $length => $kept) {
        $picture = str_pad('https://img.example/a.jpg?sig=', $length, 'x');
        $card = $read('<title>Signed</title><meta property="og:image" content="' . $picture . '"><meta property="og:description" content="' . str_repeat('y', 400) . '">');
        bts_check($card['image'] === ($kept ? $picture : '') && $card['title'] === 'Signed' && mb_strlen($card['description']) === 220, 'A picture\'s address of ' . $length . ' characters ' . ($kept ? 'stays whole' : 'leaves the card without a picture') . ' (' . strlen($card['image']) . ')');
    }
    $card = $read("<title>Caf\u{E9} news</title><meta name=\"description\" content=\"Fresh br\u{E8}ves\"><p>" . str_repeat('x', 100) . "\xC3", 'text/html; charset=UTF-8');
    bts_check($card['title'] === "Caf\u{E9} news" && $card['description'] === "Fresh br\u{E8}ves", 'A page cut in the middle of a character keeps its title and description: ' . bts_show($card));
    $card = $read("<title>Caf\xE9 \x93Noir\x94</title><p>\xE9</p>", 'text/html; charset=ISO-8859-1');
    bts_check($card['title'] === "Caf\u{E9} \u{201C}Noir\u{201D}", 'A Latin-1 page named by its Content-Type is read: ' . bts_show($card['title']));
    $card = $read("<meta charset=windows-1251><title>\xCF\xF0\xE8\xE2\xE5\xF2</title>");
    bts_check($card['title'] === "\u{41F}\u{440}\u{438}\u{432}\u{435}\u{442}", 'A page whose meta charset names its set is read: ' . bts_show($card['title']));
    $card = $read('<meta http-equiv="Content-Type" content="text/html; charset=Shift_JIS"><title>' . "\x93\xFA\x96\x7B" . '</title>');
    bts_check($card['title'] === "\u{65E5}\u{672C}", 'So is one that says so in its http-equiv: ' . bts_show($card['title']));
    $card = $read("<title>Caf\u{E9} story</title>", 'text/html; charset=ISO-8859-1');
    bts_check($card['title'] === "Caf\u{E9} story", 'A UTF-8 page whose server names another set is read as UTF-8: ' . bts_show($card['title']));
    foreach (['cp1251' => "\xCF\xF0", 'x-cp1251' => "\xCF\xF0", 'ks_c_5601-1987' => "\xC7\xD1", 'iso-8859-8-i' => "\xF9\xEC"] as $set => $bytes) {
        $card = $read('<title>' . $bytes . '</title>', 'text/html; charset=' . $set);
        $expected = ['cp1251' => "\u{41F}\u{440}", 'x-cp1251' => "\u{41F}\u{440}", 'ks_c_5601-1987' => "\u{D55C}", 'iso-8859-8-i' => "\u{5E9}\u{5DC}"][$set];
        bts_check($card['title'] === $expected, 'A page that names its set ' . $set . ' is read: ' . bts_show($card['title']));
    }
    $card = $read("<title>Price \xA35</title>", 'text/html; charset=no-such-set');
    bts_check($card['title'] === 'Price 5', 'What is not valid UTF-8 in a page of an unknown set is dropped: ' . bts_show($card['title']));

    // Reading takes no long pattern: the worst shapes finish at once, with
    // PCRE's JIT off as well.
    $jit = ini_get('pcre.jit');
    ini_set('pcre.jit', '0');
    foreach (['<meta content="' => '"', '<meta property="og:title" ' => ' ', '<meta "' => '"', '<title>' => ' ', '<meta name="description" content=' => "'", '<!--' => ' ', '<script>' => ' '] as $shape => $glue) {
        $began = microtime(true);
        bms_link_preview_from_html('https://public.example/', str_repeat($shape . $glue, (int)(262144 / strlen($shape . $glue))));
        bts_check(microtime(true) - $began < 1.0, 'A page of many ' . bts_show($shape) . ' is read within a second (' . round(microtime(true) - $began, 2) . ' s)');
    }
    ini_set('pcre.jit', (string)$jit);

    // Federation follows two, absolute HTTPS or from the root, for a GET.
    [$transport, $resolver, $log] = bor_network([bor_redirect('/users/two'), bor_redirect('HTTPS://other.example/users/three'), ['status' => 200, 'headers' => [], 'body' => '{}', 'content_type' => 'application/activity+json', 'primary_ip' => '198.41.0.4']]);
    $response = bms_activitypub_http_request('https://public.example/users/one', [], $transport, $resolver);
    $urls = array_map(static fn(array $sent): string => (string)$sent['target']['url'], $log->requests);
    bts_check($urls === ['https://public.example/users/one', 'https://public.example/users/two', 'HTTPS://other.example/users/three'] && ($response['url'] ?? '') === 'HTTPS://other.example/users/three', 'Federation follows a path from the root and an absolute HTTPS URL: ' . bts_show($urls));
    [$transport, $resolver, $log] = bor_network([bor_redirect('/2'), bor_redirect('/3'), bor_redirect('/4')]);
    bts_check(bor_attempt($fetchers['ActivityPub'], 'https://public.example/1', $transport, $resolver) === 'The remote server exceeded the redirect limit.' && count($log->requests) === 3, 'Federation refuses a third redirect');
    [$transport, $resolver, $log] = bor_network([bor_redirect('/2')]);
    $message = '';
    try {
        bms_activitypub_http_request('https://public.example/inbox', ['method' => 'POST', 'body' => '{}'], $transport, $resolver);
    } catch (BmsActivityPubSecurityException $e) {
        $message = $e->getMessage();
    }
    bts_check($message === 'The remote server exceeded the redirect limit.' && count($log->requests) === 1, 'Federation does not follow a redirect of a POST');
    [$transport, $resolver, $log] = bor_network([bor_redirect('//other.example/x'), ['status' => 200, 'headers' => [], 'body' => '{}', 'content_type' => '', 'primary_ip' => '93.184.216.34']]);
    bms_activitypub_http_request('https://public.example:8443/1', [], $transport, $resolver);
    bts_check(($log->requests[1]['target']['url'] ?? '') === 'https://public.example:8443//other.example/x', 'Federation reads a redirect that starts with two slashes as a path on the same host, as before');
    foreach (['users/two' => 'Only absolute HTTPS or root-relative redirects are accepted.', 'http://public.example/2' => 'Only absolute HTTPS or root-relative redirects are accepted.', 'https:public.example/2' => 'Only absolute HTTPS or root-relative redirects are accepted.',
        '' => 'The remote redirect is invalid.', "/2\nX: 1" => 'The remote redirect is invalid.', 'https://10.0.0.1/2' => 'The remote host resolved to a non-public address.', 'https://localhost/2' => 'The remote host is not public.',
        'https://user@public.example/2' => 'Federation URLs must use public HTTPS without credentials.'] as $location => $expected) {
        [$transport, $resolver, $log] = bor_network([bor_redirect((string)$location)]);
        $message = bor_attempt($fetchers['ActivityPub'], 'https://public.example/1', $transport, $resolver);
        bts_check($message === $expected && count($log->requests) === 1, 'Federation does not follow a redirect to ' . bts_show((string)$location) . ' (' . bts_show($message) . ')');
    }
});

bts_section('Each refusal and failure reaches the fetcher\'s own message', static function (): void {
    $fetchers = bor_fetchers();
    $messages = [
        'curl' => ['Safe link previews require the PHP cURL extension. Ask the host to enable cURL.', 'Safe remote media imports require the PHP cURL extension. Ask the host to enable cURL.', 'Secure federation HTTP requires PHP cURL.'],
        'curl_version' => ['Safe link previews require PHP cURL built with libcurl 7.49 or later. Ask the host to update cURL.', 'Safe remote media imports require PHP cURL built with libcurl 7.49 or later. Ask the host to update cURL.', 'Secure federation HTTP requires PHP cURL built with libcurl 7.49 or later.'],
        'init' => ['Could not start the preview request.', 'Could not initialize remote image download.', 'The remote request could not be initialized.'],
        'options' => ['This server\'s PHP cURL refused a setting safe link previews need: An unknown option was passed in to libcurl. Ask the host to update cURL.', 'This server\'s PHP cURL refused a setting safe remote media imports need: An unknown option was passed in to libcurl. Ask the host to update cURL.', 'This server\'s PHP cURL refused a setting secure federation HTTP needs: An unknown option was passed in to libcurl.'],
        'connected_address' => ['Preview request connected to an unsafe address.', 'Remote image request connected to an unsafe address.', 'The connected address did not match the validated public destination.'],
        'transfer' => ['Preview request failed.', 'Remote image download failed: Timeout was reached.', 'The remote request failed within the transport limits. Timeout was reached.'],
        'too_large' => ['Preview request failed.', 'Remote image exceeds the import size limit.', 'The remote request failed within the transport limits.'],
        'headers_too_large' => ['Preview request failed.', 'Remote image download failed.', 'The remote request failed within the transport limits.'],
    ];
    foreach ($messages as $reason => $expected) {
        foreach (array_keys($fetchers) as $index => $fetcher) {
            $curlReason = ['transfer' => 'Timeout was reached', 'options' => 'An unknown option was passed in to libcurl'][$reason] ?? '';
            [$transport, $resolver] = bor_network([new BmsOutboundRequestException($reason, $curlReason)]);
            $message = bor_attempt($fetchers[$fetcher], 'https://public.example/image.png', $transport, $resolver);
            bts_check($message === $expected[$index], $fetcher . ': ' . $reason . ' says ' . bts_show($message));
        }
    }
    foreach (array_keys($fetchers) as $index => $fetcher) {
        [$transport, $resolver] = bor_network(['not a response']);
        $message = bor_attempt($fetchers[$fetcher], 'https://public.example/image.png', $transport, $resolver);
        bts_check($message === ['Preview request failed.', 'Remote image download failed.', 'The remote transport returned an invalid response.'][$index], $fetcher . ': a response that is not one says ' . bts_show($message));
    }

    // A page that stopped part way still has a preview in what came.
    [$transport, $resolver] = bor_network([new BmsOutboundRequestException('transfer', 'Timeout was reached', ['status' => 200, 'body' => '<title>Partial</title>', 'content_type' => 'text/html'])]);
    bts_check(bms_link_preview_fetch_html('https://public.example/', 262144, $transport, $resolver) === '<title>Partial</title>', 'A link preview keeps what came before a page stopped');
    foreach ([[404, 'text/html', '', 'Preview request returned an error.'], [200, 'application/pdf', '', 'That URL does not look like a web page.'], [200, 'text/html', '<title>Page</title>', '']] as [$status, $type, $body, $expected]) {
        [$transport, $resolver] = bor_network([['status' => $status, 'headers' => [], 'body' => $body, 'content_type' => $type, 'primary_ip' => '93.184.216.34']]);
        bts_check(bor_attempt($fetchers['link preview'], 'https://public.example/', $transport, $resolver) === $expected, 'A link preview of a ' . $status . ' ' . $type . ' response says ' . bts_show($expected));
    }
    foreach ([[404, 'image/png', 'x', 'Remote image returned HTTP 404.'], [200, 'image/png', '', 'Remote image was empty.'], [200, 'text/html', '<html>', 'Remote file is not a supported image type.']] as [$status, $type, $body, $expected]) {
        [$transport, $resolver] = bor_network([['status' => $status, 'headers' => [], 'body' => $body, 'content_type' => $type, 'primary_ip' => '93.184.216.34']]);
        bts_check(bor_attempt($fetchers['remote media import'], 'https://public.example/file', $transport, $resolver) === $expected, 'An import of a ' . $status . ' ' . $type . ' response says ' . bts_show($expected));
    }
    $before = glob(sys_get_temp_dir() . '/bms-import-media-*') ?: [];
    [$transport, $resolver] = bor_network([['status' => 200, 'headers' => ['content-type' => ['image/webp; charset=binary']], 'body' => 'RIFF....WEBP', 'content_type' => '', 'primary_ip' => '93.184.216.34']]);
    $image = bms_import_download_remote_image('https://public.example/photo?cid=bafy123', $transport, $resolver);
    bts_check($image['mime'] === 'image/webp' && $image['filename'] === 'bluesky-bafy123.webp' && is_file($image['path']) && file_get_contents($image['path']) === 'RIFF....WEBP', 'An import takes the image type from its Content-Type header, and names it from its address');
    @unlink($image['path']);
    bts_check((glob(sys_get_temp_dir() . '/bms-import-media-*') ?: []) === $before, 'An import that is refused leaves no temporary file');
});

bts_section('A cURL built with a libcurl older than 7.49 makes no request', static function () use ($root): void {
    // A PHP started without its ini files has no cURL where cURL is a shared
    // extension. There, the child stands in a cURL built with libcurl
    // 7.29.0: its functions, and every constant outbound-request.php uses
    // but CURLOPT_CONNECT_TO, which libcurl 7.49 added. It is asked for
    // nothing: each of its functions only records that it was called.
    preg_match_all('/\\bCURL(?:OPT|INFO|PROTO)_[A-Z_]+\\b/', (string)file_get_contents($root . '/_bonumark_stream/app/outbound-request.php'), $used);
    $constants = array_values(array_diff(array_unique($used[0]), ['CURLOPT_CONNECT_TO']));
    $child = bts_temp_file('old-curl', '.php');
    file_put_contents($child, <<<'PHP'
        <?php
        declare(strict_types=1);
        if (extension_loaded('curl')) {
            echo json_encode(['builtIn' => true]);
            exit;
        }
        [, $root, $constants] = $argv;
        foreach (json_decode($constants, true) as $index => $name) {
            define($name, 1000 + $index);
        }
        $GLOBALS['curl_calls'] = [];
        function curl_init(?string $url = null): object { $GLOBALS['curl_calls'][] = __FUNCTION__; return new stdClass(); }
        function curl_setopt_array(object $handle, array $options): bool { $GLOBALS['curl_calls'][] = __FUNCTION__; return true; }
        function curl_setopt(object $handle, int $option, mixed $value): bool { $GLOBALS['curl_calls'][] = __FUNCTION__; return true; }
        function curl_exec(object $handle): bool { $GLOBALS['curl_calls'][] = __FUNCTION__; return false; }
        function curl_getinfo(object $handle, ?int $option = null): mixed { $GLOBALS['curl_calls'][] = __FUNCTION__; return 0; }
        function curl_errno(object $handle): int { $GLOBALS['curl_calls'][] = __FUNCTION__; return 7; }
        function curl_error(object $handle): string { $GLOBALS['curl_calls'][] = __FUNCTION__; return 'Failed to connect'; }
        function curl_strerror(int $code): string { $GLOBALS['curl_calls'][] = __FUNCTION__; return 'Could not connect to server'; }
        function curl_version(): array { return ['version' => '7.29.0', 'version_number' => 0x071d00]; }
        define('BMS_STATELESS_PROTOCOL_REQUEST', true);
        require $root . '/_bonumark_stream/app/functions.php';
        require_once $root . '/_bonumark_stream/app/link-preview.php';
        require_once $root . '/_bonumark_stream/app/import-media.php';
        require_once $root . '/_bonumark_stream/app/activitypub.php';
        $resolver = static fn(string $host): array => ['93.184.216.34'];
        $attempt = static function (callable $fetch): string {
            try {
                $fetch();
                return 'made';
            } catch (BmsOutboundRequestException $e) {
                return 'refused: ' . $e->reason();
            } catch (RuntimeException $e) {
                return $e->getMessage();
            } catch (Throwable $e) {
                return get_class($e) . ': ' . $e->getMessage();
            }
        };
        $result = ['builtIn' => false, 'connectTo' => defined('CURLOPT_CONNECT_TO')];
        $result['request'] = $attempt(static fn() => bms_outbound_request('https://public.example/', ['resolver' => $resolver]));
        $result['link preview'] = $attempt(static fn() => bms_link_preview_fetch_html('https://public.example/', 262144, null, $resolver));
        $result['remote media import'] = $attempt(static fn() => bms_import_download_remote_image('https://public.example/image.png', null, $resolver));
        $result['ActivityPub'] = $attempt(static fn() => bms_activitypub_http_request('https://public.example/actor', [], null, $resolver));
        $result['calls'] = $GLOBALS['curl_calls'];
        $result['row'] = function_exists('bms_outbound_curl_check_item') ? bms_outbound_curl_check_item() : null;
        $result['requirement'] = function_exists('bms_outbound_curl_requirement') ? bms_outbound_curl_requirement() : null;
        $result['importWarning'] = function_exists('bms_import_remote_media_curl_warning') ? bms_import_remote_media_curl_warning('WordPress') : null;
        $result['activitypubRows'] = function_exists('bms_activitypub_outbound_http_check_item') ? [bms_activitypub_outbound_http_check_item(false), bms_activitypub_outbound_http_check_item(true)] : null;
        echo json_encode($result);
        PHP);
    $run = bts_capture([PHP_BINARY, '-n', $child, $root, json_encode($constants)], null, 60);
    $result = json_decode((string)$run['stdout'], true);
    if (!bts_check(is_array($result), 'A PHP started without its ini files answers (' . trim($run['stdout'] . ' ' . $run['stderr']) . ')')) {
        return;
    }
    if (($result['builtIn'] ?? false) === true) {
        bts_skip('A cURL built with a libcurl older than 7.49 makes no request', 'cURL is built into this PHP');
        return;
    }
    bts_check(($result['connectTo'] ?? true) === false && count($constants) >= 15, 'The stand-in cURL has ' . count($constants) . ' of the constants outbound-request.php uses, and no CURLOPT_CONNECT_TO');
    bts_check(($result['request'] ?? '') === 'refused: curl_version', 'An outbound request is refused for the cURL\'s version (' . ($result['request'] ?? '') . ')');
    foreach ([
        'link preview' => 'Safe link previews require PHP cURL built with libcurl 7.49 or later. Ask the host to update cURL.',
        'remote media import' => 'Safe remote media imports require PHP cURL built with libcurl 7.49 or later. Ask the host to update cURL.',
        'ActivityPub' => 'Secure federation HTTP requires PHP cURL built with libcurl 7.49 or later.',
    ] as $fetcher => $expected) {
        bts_check(($result[$fetcher] ?? '') === $expected, ucfirst($fetcher) . ' says it needs libcurl 7.49 (' . ($result[$fetcher] ?? '') . ')');
    }
    bts_check(($result['calls'] ?? null) === [], 'No cURL function is called (' . implode(', ', (array)($result['calls'] ?? [])) . ')');
    $row = is_array($result['row'] ?? null) ? $result['row'] : [];
    bts_check(($row['label'] ?? '') === 'libcurl version' && ($row['status'] ?? '') === 'warn'
        && ($row['message'] ?? '') === 'libcurl 7.29.0 is older than 7.49, so link previews, remote media imports, the Remote API\'s included, and ActivityPub\'s requests are refused: they need 7.49 to connect only to the address they checked. Core publishing still works. Ask the host for PHP\'s cURL built with libcurl 7.49 or later.',
        'System Check\'s libcurl version row warns and names the version: ' . bts_show($row));
    bts_check(($result['activitypubRows'] ?? null) === [
        ['label' => 'ActivityPub outbound HTTP', 'status' => 'fail', 'message' => 'ActivityPub requires PHP cURL built with libcurl 7.49 or later for outbound federation requests.'],
        ['label' => 'Retired actor outbound HTTP', 'status' => 'fail', 'message' => 'PHP cURL built with libcurl 7.49 or later is required to finish Actor Delete delivery.'],
    ], 'System Check\'s ActivityPub outbound HTTP rows fail and say why: ' . bts_show($result['activitypubRows'] ?? null));
    $systemCheck = (string)file_get_contents($root . '/_bonumark_stream/app/functions-system-check.php');
    bts_check(str_contains($systemCheck, "if (bms_outbound_curl_state() !== 'missing') {\n        \$items[] = bms_outbound_curl_check_item();"), 'System Check lists the libcurl version row for a PHP that has cURL');
    bts_check(($result['requirement'] ?? null) === 'built with libcurl 7.29.0, older than 7.49, so link previews and remote media are unavailable', 'The installer\'s requirements say the cURL is too old for link previews and remote media: ' . bts_show($result['requirement'] ?? null));
    bts_check(($result['importWarning'] ?? null) === 'This server\'s PHP cURL is built with a libcurl older than 7.49. Remote WordPress media import will fail until the host updates cURL.', 'A WordPress import with remote images warns that the cURL is too old: ' . bts_show($result['importWarning'] ?? null));
    bor_check_curl_lines_use_the_transport_check($root);
});

/**
 * The installer's requirements and the WordPress importer's remote media
 * line read the transport's own check, as System Check does, not whether
 * PHP has cURL at all.
 */
function bor_check_curl_lines_use_the_transport_check(string $root): void
{
    $installer = (string)file_get_contents($root . '/_bonumark_stream/app/installer.php');
    $importer = (string)file_get_contents($root . '/_bonumark_stream/app/importers/WordPressWxrImporter.php');
    bts_check(str_contains($installer, '<li>PHP cURL: <?= htmlspecialchars(bms_outbound_curl_requirement(), ENT_QUOTES, \'UTF-8\') ?></li>') && !str_contains($installer, "function_exists('curl_init')"), 'The installer\'s requirements read the transport\'s own check');
    bts_check(str_contains($importer, "bms_import_remote_media_curl_warning('WordPress')") && !str_contains($importer, "function_exists('curl_init')"), 'The WordPress importer\'s remote media line reads the transport\'s own check');
}

bts_section('A cURL that refuses one of a request\'s options makes no request', static function () use ($root): void {
    // A PHP built against a libcurl that has CURLOPT_CONNECT_TO, running
    // with an older one, defines the option but refuses it: cURL stops at
    // it and leaves the options after it unset. The child stands in such a
    // cURL in a PHP started without its ini files, with every constant
    // outbound-request.php uses. Its curl_setopt_array() sets the options
    // in order and refuses CURLOPT_CONNECT_TO, as cURL does, with libcurl's
    // error 48. It also stands in a PHP without cURL.
    preg_match_all('/\\bCURL(?:OPT|INFO|PROTO)_[A-Z_]+\\b/', (string)file_get_contents($root . '/_bonumark_stream/app/outbound-request.php'), $used);
    $constants = array_values(array_unique($used[0]));
    $child = bts_temp_file('refusing-curl', '.php');
    file_put_contents($child, <<<'PHP'
        <?php
        declare(strict_types=1);
        if (extension_loaded('curl')) {
            echo json_encode(['builtIn' => true]);
            exit;
        }
        [, $root, $constants, $mode] = $argv;
        $GLOBALS['curl_names'] = [];
        $GLOBALS['curl_calls'] = [];
        $GLOBALS['curl_set'] = [];
        $GLOBALS['curl_errno'] = 0;
        if ($mode === 'refusing') {
            foreach (json_decode($constants, true) as $index => $name) {
                define($name, 1000 + $index);
                $GLOBALS['curl_names'][1000 + $index] = $name;
            }
            function curl_init(?string $url = null): object { $GLOBALS['curl_calls'][] = __FUNCTION__; return new stdClass(); }
            function curl_setopt_array(object $handle, array $options): bool
            {
                $GLOBALS['curl_calls'][] = __FUNCTION__;
                foreach ($options as $option => $value) {
                    if ($option === CURLOPT_CONNECT_TO) {
                        $GLOBALS['curl_errno'] = 48;
                        return false;
                    }
                    $GLOBALS['curl_set'][] = $GLOBALS['curl_names'][$option];
                }
                return true;
            }
            function curl_setopt(object $handle, int $option, mixed $value): bool { $GLOBALS['curl_calls'][] = __FUNCTION__; $GLOBALS['curl_set'][] = $GLOBALS['curl_names'][$option]; return true; }
            function curl_exec(object $handle): bool { $GLOBALS['curl_calls'][] = __FUNCTION__; return false; }
            function curl_getinfo(object $handle, ?int $option = null): mixed { $GLOBALS['curl_calls'][] = __FUNCTION__; return 0; }
            function curl_errno(object $handle): int { $GLOBALS['curl_calls'][] = __FUNCTION__; return $GLOBALS['curl_errno']; }
            function curl_error(object $handle): string { $GLOBALS['curl_calls'][] = __FUNCTION__; return $GLOBALS['curl_errno'] === 48 ? 'An unknown option was passed in to libcurl' : ''; }
            function curl_strerror(int $code): string { return $code === 48 ? 'An unknown option was passed in to libcurl' : 'Unknown error'; }
            function curl_version(): array { return ['version' => '7.48.0', 'version_number' => 0x073000]; }
        }
        define('BMS_STATELESS_PROTOCOL_REQUEST', true);
        require $root . '/_bonumark_stream/app/functions.php';
        require_once $root . '/_bonumark_stream/app/link-preview.php';
        require_once $root . '/_bonumark_stream/app/import-media.php';
        require_once $root . '/_bonumark_stream/app/activitypub.php';
        $resolver = static fn(string $host): array => ['93.184.216.34'];
        $attempt = static function (callable $fetch): string {
            try {
                $fetch();
                return 'made';
            } catch (BmsOutboundRequestException $e) {
                return 'refused: ' . $e->reason() . ($e->curlReason() !== '' ? ' (' . $e->curlReason() . ')' : '');
            } catch (RuntimeException $e) {
                return $e->getMessage();
            } catch (Throwable $e) {
                return get_class($e) . ': ' . $e->getMessage();
            }
        };
        $result = ['builtIn' => false, 'state' => bms_outbound_curl_state()];
        if ($mode === 'refusing') {
            $result['request'] = $attempt(static fn() => bms_outbound_request('https://public.example/', ['resolver' => $resolver]));
            $result['set'] = $GLOBALS['curl_set'];
            $result['link preview'] = $attempt(static fn() => bms_link_preview_fetch_html('https://public.example/', 262144, null, $resolver));
            $result['remote media import'] = $attempt(static fn() => bms_import_download_remote_image('https://public.example/image.png', null, $resolver));
            $result['ActivityPub'] = $attempt(static fn() => bms_activitypub_http_request('https://public.example/actor', ['method' => 'POST', 'body' => '{}'], null, $resolver));
            $result['calls'] = array_values(array_unique($GLOBALS['curl_calls']));
        }
        $result['requirement'] = function_exists('bms_outbound_curl_requirement') ? bms_outbound_curl_requirement() : null;
        $result['importWarning'] = function_exists('bms_import_remote_media_curl_warning') ? bms_import_remote_media_curl_warning('WordPress') : null;
        echo json_encode($result);
        PHP);
    $run = bts_capture([PHP_BINARY, '-n', $child, $root, json_encode($constants), 'refusing'], null, 60);
    $result = json_decode((string)$run['stdout'], true);
    if (!bts_check(is_array($result), 'A PHP started without its ini files answers (' . trim($run['stdout'] . ' ' . $run['stderr']) . ')')) {
        return;
    }
    if (($result['builtIn'] ?? false) === true) {
        bts_skip('A cURL that refuses one of a request\'s options makes no request', 'cURL is built into this PHP');
        return;
    }
    bts_check(($result['state'] ?? '') === 'ready' && in_array('CURLOPT_CONNECT_TO', $constants, true), 'The stand-in cURL defines CURLOPT_CONNECT_TO, so the transport takes it as ready');
    bts_check(($result['request'] ?? '') === 'refused: options (An unknown option was passed in to libcurl)', 'An outbound request whose options cURL refuses is refused, with cURL\'s reason (' . ($result['request'] ?? '') . ')');
    $set = (array)($result['set'] ?? []);
    bts_check($set !== [] && !in_array('CURLOPT_PROXY', $set, true) && !in_array('CURLOPT_WRITEFUNCTION', $set, true), 'cURL took the options before CURLOPT_CONNECT_TO and none after it (' . implode(', ', $set) . ')');
    foreach ([
        'link preview' => 'This server\'s PHP cURL refused a setting safe link previews need: An unknown option was passed in to libcurl. Ask the host to update cURL.',
        'remote media import' => 'This server\'s PHP cURL refused a setting safe remote media imports need: An unknown option was passed in to libcurl. Ask the host to update cURL.',
        'ActivityPub' => 'This server\'s PHP cURL refused a setting secure federation HTTP needs: An unknown option was passed in to libcurl.',
    ] as $fetcher => $expected) {
        bts_check(($result[$fetcher] ?? '') === $expected, ucfirst($fetcher) . ' says why (' . ($result[$fetcher] ?? '') . ')');
    }
    bts_check(!in_array('curl_exec', (array)($result['calls'] ?? ['curl_exec']), true), 'No request is made: curl_exec() is never called (' . implode(', ', (array)($result['calls'] ?? [])) . ')');

    $run = bts_capture([PHP_BINARY, '-n', $child, $root, json_encode($constants), 'missing'], null, 60);
    $result = json_decode((string)$run['stdout'], true);
    bts_check(is_array($result) && ($result['state'] ?? '') === 'missing', 'Without cURL, the transport says cURL is missing (' . trim($run['stdout'] . ' ' . $run['stderr']) . ')');
    bts_check(($result['requirement'] ?? null) === 'optional feature unavailable', 'Without cURL, the installer\'s requirements say so, as before: ' . bts_show($result['requirement'] ?? null));
    bts_check(($result['importWarning'] ?? null) === 'This server does not have the PHP cURL extension enabled. Remote WordPress media import will fail until cURL is enabled by the host.', 'Without cURL, a WordPress import with remote images warns, as before: ' . bts_show($result['importWarning'] ?? null));
    if (function_exists('curl_init') && defined('CURLOPT_CONNECT_TO')) {
        require_once $root . '/_bonumark_stream/app/import-media.php';
        bts_check(bms_outbound_curl_requirement() === 'available for link previews and remote media' && bms_import_remote_media_curl_warning('WordPress') === '', 'With a ready cURL, the installer says it is available and an import gives no warning, as before');
    }
});

bts_section('cURL against a loopback server', static function (): void {
    if (!function_exists('curl_init')) {
        bts_skip('cURL', 'PHP has no cURL extension');
        return;
    }
    $folder = bts_temp_dir('outbound');
    $requests = $folder . '/requests.log';
    file_put_contents($folder . '/router.php', '<?php
$path = (string)parse_url((string)$_SERVER["REQUEST_URI"], PHP_URL_PATH);
file_put_contents(' . var_export($requests, true) . ', ($_SERVER["HTTP_HOST"] ?? "") . " " . $path . "\n", FILE_APPEND);
if ($path === "/headers") {
    for ($i = 0; $i < 80; $i++) {
        header("X-Filler-" . $i . ": " . str_repeat("h", 1000));
    }
    echo "ok";
} elseif ($path === "/body") {
    header("Content-Type: text/html");
    echo str_repeat("b", 300000);
} else {
    header("Content-Type: text/html");
    echo "<title>Loopback</title>";
}
');
    $address = bts_serve([$folder . '/router.php'], $folder . '/server.log');
    [, $port] = explode(':', $address);
    $port = (int)$port;
    $transport = static function (string $url, array $request, string $host = '127.0.0.1', array $addresses = ['127.0.0.1']) use ($port): array {
        try {
            // The target's port is the URL's, as bms_outbound_target() gives it.
            $response = bms_outbound_curl_transport(['url' => $url, 'host' => $host, 'port' => (int)(parse_url($url, PHP_URL_PORT) ?? $port), 'addresses' => $addresses], $request + ['schemes' => ['http'], 'connect_timeout' => 3, 'timeout' => 10]);
            return ['returned', $response];
        } catch (BmsOutboundRequestException $e) {
            return [$e->reason(), $e->partial(), $e->curlReason()];
        }
    };
    $requested = static fn(): array => is_file($requests) ? array_values(array_filter(explode("\n", (string)file_get_contents($requests)))) : [];

    $result = $transport('http://' . $address . '/headers', ['max_bytes' => 1024]);
    bts_check($result[0] === 'headers_too_large' && $result[1] === [], 'Response headers stop at 64 KiB: ' . bts_show($result[0]));
    $result = $transport('http://' . $address . '/body', ['max_bytes' => 100000, 'oversize' => 'fail']);
    bts_check($result[0] === 'too_large' && $result[1] === [], 'A body larger than the fetcher\'s size is refused: ' . bts_show($result[0]));
    $result = $transport('http://' . $address . '/body', ['max_bytes' => 100000, 'oversize' => 'truncate']);
    bts_check($result[0] === 'connected_address' && $result[1] === [], 'A body cut at the fetcher\'s size is still not returned from an address that is not public: ' . bts_show($result[0]));
    $result = $transport('http://' . $address . '/page', ['max_bytes' => 100000]);
    bts_check($result[0] === 'connected_address' && $result[1] === [], 'Nothing is returned from an address that is not public: ' . bts_show($result[0]));

    $before = count($requested());
    $result = $transport('http://pinned.example:' . $port . '/pinned', ['max_bytes' => 100000], 'pinned.example');
    $last = $requested()[$before] ?? '';
    bts_check($last === 'pinned.example:' . $port . ' /pinned' && $result[0] === 'connected_address', 'A host name connects to the address it was checked with, without a lookup: ' . bts_show($last));
    // A host is checked without the dots that end it, and cURL looks the
    // name up as the URL writes it: either way it is pinned.
    foreach (['pinned.example.' => 'a final dot', 'Pinned.Example..' => 'two final dots and capitals'] as $written => $form) {
        $url = 'http://' . $written . ':' . $port . '/dotted';
        $before = count($requested());
        $result = $transport($url, ['max_bytes' => 100000], bms_outbound_url($url, ['schemes' => ['http']])['host']);
        $last = $requested()[$before] ?? '';
        bts_check($last === $written . ':' . $port . ' /dotted' && $result[0] === 'connected_address', 'A host name written with ' . $form . ' connects to the address it was checked with, without a lookup: ' . bts_show($last));
    }

    $before = count($requested());
    $result = $transport('http://' . $address . '/page', ['max_bytes' => 100000, 'schemes' => ['https']]);
    bts_check($result[0] === 'transfer' && count($requested()) === $before && $result[1] === [], 'Only the fetcher\'s schemes are spoken: ' . bts_show($result[2] ?? ''));

    $closed = bts_free_address();
    $result = $transport('http://' . $closed . '/', ['max_bytes' => 100000]);
    bts_check($result[0] === 'transfer' && ($result[2] ?? '') !== '' && $result[1] === [], 'A connection that fails is reported with cURL\'s general reason: ' . bts_show($result[2] ?? ''));

    $result = $transport('http://' . $address . '/page', ['max_bytes' => 100000], '127.0.0.1', []);
    bts_check($result[0] === 'unresolved', 'A target with no checked address is not requested');

    // Every fetcher, given the server's own address, requests nothing.
    $before = count($requested());
    foreach (bor_fetchers() as $fetcher => $fetch) {
        $message = '';
        try {
            $fetch('http://' . $address . '/page', 'bms_outbound_curl_transport', static fn(string $host): array => []);
        } catch (RuntimeException $e) {
            $message = $e->getMessage();
        }
        bts_check($message !== '', $fetcher . ' refuses the loopback server: ' . bts_show($message));
    }
    bts_check(count($requested()) === $before, 'The loopback server received no request from a fetcher');
});

bts_section('A host cURL would read another way never reaches a local listener', static function (): void {
    if (!function_exists('curl_init')) {
        bts_skip('cURL', 'PHP has no cURL extension');
        return;
    }
    $folder = bts_temp_dir('outbound-names');
    $requests = $folder . '/requests.log';
    $router = '<?php
file_put_contents(%s, ($_SERVER["HTTP_HOST"] ?? "") . " " . (string)$_SERVER["REQUEST_URI"] . "\n", FILE_APPEND);
header("Content-Type: text/html");
echo "<title>Loopback</title>";
';
    file_put_contents($folder . '/router.php', sprintf($router, var_export($requests, true)));
    $address = bts_serve([$folder . '/router.php'], $folder . '/server.log');
    $port = (int)explode(':', $address)[1];
    $requested = static fn(): array => is_file($requests) ? array_values(array_filter(explode("\n", (string)file_get_contents($requests)))) : [];
    // DNS that says every name is public, as a name server someone else runs
    // can; cURL itself reads "localhost", and every name ending in
    // ".localhost", as this machine.
    $resolver = static fn(string $host): array => ['93.184.216.34'];
    $options = ['schemes' => ['http'], 'ports' => [$port], 'connect_timeout' => 3, 'timeout' => 5, 'max_bytes' => 65536, 'resolver' => $resolver];
    $hosts = [
        'a%2elocalhost' => 'a percent-encoded dot',
        '%6c%6f%63%61%6c%68%6f%73%74' => 'a name written all in %XX',
        "a\u{FF0E}localhost" => 'a full-width dot',
        "\u{FF4C}\u{FF4F}\u{FF43}\u{FF41}\u{FF4C}\u{FF48}\u{FF4F}\u{FF53}\u{FF54}" => 'full-width letters',
        "b\u{00FC}cher\u{3002}localhost" => 'an accented letter and an ideographic full stop',
    ];
    foreach ($hosts as $host => $form) {
        $before = count($requested());
        $reason = '';
        try {
            bms_outbound_request('http://' . $host . ':' . $port . '/direct', $options + ['transport' => 'bms_outbound_curl_transport']);
        } catch (BmsOutboundRequestException $e) {
            $reason = $e->reason();
        }
        bts_check($reason === 'host' && count($requested()) === $before, 'A host with ' . $form . ' is refused, and the local listener receives nothing (' . bts_show($reason) . ', ' . bts_show(array_slice($requested(), $before)) . ')');

        // The first answer is a redirect to that host; what follows goes
        // through cURL.
        $before = count($requested());
        $answered = false;
        $transport = static function (array $target, array $request) use (&$answered, $host, $port): array {
            if (!$answered) {
                $answered = true;
                return ['status' => 302, 'headers' => ['location' => ['http://' . $host . ':' . $port . '/after-redirect']], 'body' => '', 'content_type' => '', 'primary_ip' => '93.184.216.34'];
            }
            return bms_outbound_curl_transport($target, $request);
        };
        $reason = '';
        try {
            bms_outbound_request('http://public.example:' . $port . '/start', ['transport' => $transport, 'max_redirects' => 2] + $options);
        } catch (BmsOutboundRequestException $e) {
            $reason = $e->reason();
        }
        bts_check($reason === 'host' && count($requested()) === $before, 'A redirect to a host with ' . $form . ' is refused, and the local listener receives nothing (' . bts_show($reason) . ', ' . bts_show(array_slice($requested(), $before)) . ')');
    }

    // The connection goes to the checked address and port, whatever name
    // cURL reads in the URL: here the checked address is the listener's,
    // and the name in the URL is one cURL reads as another.
    $before = count($requested());
    $result = '';
    try {
        bms_outbound_curl_transport(['url' => 'http://a%2eb.invalid:' . $port . '/pinned', 'host' => 'a%2eb.invalid', 'port' => $port, 'addresses' => ['127.0.0.1']], ['schemes' => ['http'], 'connect_timeout' => 3, 'timeout' => 5]);
    } catch (BmsOutboundRequestException $e) {
        $result = $e->reason();
    }
    $last = $requested()[$before] ?? '';
    bts_check($last === 'a.b.invalid:' . $port . ' /pinned' && $result === 'connected_address', 'A name cURL reads as another still connects to the checked address, without a lookup: ' . bts_show($last) . ' (' . bts_show($result) . ')');

    // No proxy, not even one the environment names.
    $proxyFolder = bts_temp_dir('outbound-proxy');
    $proxied = $proxyFolder . '/requests.log';
    file_put_contents($proxyFolder . '/router.php', sprintf($router, var_export($proxied, true)));
    $proxy = bts_serve([$proxyFolder . '/router.php'], $proxyFolder . '/server.log');
    $saved = [];
    foreach (['http_proxy', 'all_proxy', 'ALL_PROXY', 'no_proxy', 'NO_PROXY'] as $name) {
        $saved[$name] = getenv($name);
    }
    putenv('http_proxy=http://' . $proxy);
    putenv('all_proxy=http://' . $proxy);
    putenv('ALL_PROXY=http://' . $proxy);
    putenv('no_proxy');
    putenv('NO_PROXY');
    $before = count($requested());
    $result = '';
    try {
        bms_outbound_curl_transport(['url' => 'http://pinned.example:' . $port . '/no-proxy', 'host' => 'pinned.example', 'port' => $port, 'addresses' => ['127.0.0.1']], ['schemes' => ['http'], 'connect_timeout' => 3, 'timeout' => 5]);
    } catch (BmsOutboundRequestException $e) {
        $result = $e->reason();
    } finally {
        foreach ($saved as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
    }
    $viaProxy = is_file($proxied) ? trim((string)file_get_contents($proxied)) : '';
    bts_check($viaProxy === '' && ($requested()[$before] ?? '') === 'pinned.example:' . $port . ' /no-proxy' && $result === 'connected_address',
        'A proxy the environment names is not used: the request goes to the checked address (' . bts_show($viaProxy) . ', ' . bts_show($requested()[$before] ?? '') . ')');
});

bts_section('Only the shared helper requests what a post, an import or a remote server names', static function () use ($root): void {
    // System Check's probe, bms_readonly_http_probe(), requests the site's
    // own address, which may well be a local one, and nothing else.
    $requests = [];
    $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/_bonumark_stream/app', FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
        if ($file->getExtension() !== 'php') {
            continue;
        }
        foreach (file($file->getPathname()) ?: [] as $number => $line) {
            if (preg_match('/\bcurl_init\(|\bcurl_exec\(|\bfile_get_contents\(\s*\$url|\bfopen\(\s*\$url/', $line) === 1) {
                $requests[] = substr($file->getPathname(), strlen($root) + 1) . ':' . ($number + 1);
            }
        }
    }
    $others = array_filter($requests, static fn(string $at): bool => !str_starts_with($at, '_bonumark_stream/app/outbound-request.php:') && !str_starts_with($at, '_bonumark_stream/app/functions-system-check.php:'));
    bts_check($others === [] && count($requests) >= 3, 'Only outbound-request.php, and System Check\'s probe of the site\'s own address, make requests (' . implode(', ', $requests) . ')');
    $functions = (string)file_get_contents($root . '/_bonumark_stream/app/functions-system-check.php');
    bts_check(substr_count($functions, 'bms_readonly_http_probe($') === 2 && str_contains($functions, "\$probeUrl = \$baseUrl . '/_bonumark_stream/VERSION';") && str_contains($functions, "\$url = \$baseUrl . '/api/v1/status';"),
        'System Check\'s probe requests only the site\'s own address');
});

bts_finish('Outbound request test');
