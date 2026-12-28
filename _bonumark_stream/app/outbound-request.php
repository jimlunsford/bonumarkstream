<?php
/**
 * One way to fetch a URL that a post, an import or a remote server supplied
 * (Work 64B): link previews, remote media imports and ActivityPub federation
 * all fetch through bms_outbound_request().
 *
 * Before connecting: the URL has at most 2,048 characters and no spaces or
 * control characters, names no user or password, and uses a scheme and a
 * port its caller accepts; its host holds no % and no character outside
 * ASCII, is not a name for the local machine or network, and every address
 * it resolves to is public (network-guard.php). The connection goes to the
 * first of those addresses, on the checked port, whatever name cURL reads
 * in the URL, through no proxy, and speaks only the caller's schemes, with
 * certificates verified. Response headers stop at 64 KiB and the body at
 * the caller's size, and the address cURL connected to must be public and
 * one of those the host resolved to. Redirects are followed one at a time,
 * as many as the caller allows, each to a URL checked again, from the
 * start, before it is requested.
 *
 * Each caller keeps its own limits: its schemes and ports, its times, its
 * response size, its redirects, its user agent and headers. A request this
 * file refuses, or that fails, throws BmsOutboundRequestException, whose
 * reason the caller turns into its own message.
 */

require_once __DIR__ . '/network-guard.php';

final class BmsOutboundRequestException extends RuntimeException
{
    private string $reason;
    private string $curlReason;
    private array $partial;
    private int $redirects;

    /**
     * $reason says what was refused or failed:
     *   url, scheme, host, credentials, fragment, port   the URL
     *   local_name, unresolved, not_public                its host
     *   curl, curl_version, init, options, transfer, too_large, headers_too_large, connected_address, response
     *                                                     the request: curl is PHP's
     *                                                     cURL missing, curl_version a
     *                                                     cURL older than libcurl 7.49,
     *                                                     options an option cURL refused
     *   redirect_location, redirect_form, redirect_limit  a redirect
     * $curlReason is cURL's general description of a transfer error, which
     * names no local file; $partial, for a transfer that failed after part
     * of the response came from a checked address, is what came; $redirects
     * is how many redirects were followed before this.
     */
    public function __construct(string $reason, string $curlReason = '', array $partial = [], int $redirects = 0, ?Throwable $previous = null)
    {
        parent::__construct('The outbound request was refused or failed: ' . $reason . ($curlReason !== '' ? ' (' . $curlReason . ')' : '') . '.', 0, $previous);
        $this->reason = $reason;
        $this->curlReason = $curlReason;
        $this->partial = $partial;
        $this->redirects = $redirects;
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function curlReason(): string
    {
        return $this->curlReason;
    }

    /** @return array{status?:int,headers?:array<string,list<string>>,body?:string,content_type?:string,primary_ip?:string} */
    public function partial(): array
    {
        return $this->partial;
    }

    public function redirects(): int
    {
        return $this->redirects;
    }

    /** The same refusal, after $redirects redirects. */
    public function afterRedirects(int $redirects): self
    {
        return new self($this->reason, $this->curlReason, $this->partial, $redirects, $this->getPrevious());
    }
}

/**
 * The checks of a URL that need no DNS. $options: schemes (default
 * ['https']), ports (a list, or null for any port), fragment (whether the URL
 * may carry one; default false).
 *
 * @return array{url:string,scheme:string,host:string,port:int,path:string}
 */
function bms_outbound_url(string $url, array $options = []): array
{
    $url = trim($url);
    if ($url === '' || strlen($url) > 2048 || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
        throw new BmsOutboundRequestException('url');
    }
    $parts = parse_url($url);
    if (!is_array($parts)) {
        throw new BmsOutboundRequestException('url');
    }
    $scheme = strtolower((string)($parts['scheme'] ?? ''));
    if (!in_array($scheme, (array)($options['schemes'] ?? ['https']), true)) {
        throw new BmsOutboundRequestException('scheme');
    }
    $host = strtolower(rtrim((string)($parts['host'] ?? ''), '.'));
    // cURL reads a host its own way: it decodes %XX, and writes a name in
    // another script in its ASCII form. The name checked here is the name
    // the URL holds, so a host with % or any byte outside ASCII is refused.
    if (trim($host, '[]') === '' || str_contains($host, '%') || preg_match('/[\x80-\xff]/', $host) === 1) {
        throw new BmsOutboundRequestException('host');
    }
    if (isset($parts['user']) || isset($parts['pass'])) {
        throw new BmsOutboundRequestException('credentials');
    }
    if (empty($options['fragment']) && isset($parts['fragment'])) {
        throw new BmsOutboundRequestException('fragment');
    }
    $port = isset($parts['port']) ? (int)$parts['port'] : ($scheme === 'http' ? 80 : 443);
    $ports = $options['ports'] ?? null;
    if ($port < 1 || $port > 65535 || (is_array($ports) && !in_array($port, $ports, true))) {
        throw new BmsOutboundRequestException('port');
    }
    return ['url' => $url, 'scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => (string)($parts['path'] ?? '/')];
}

/**
 * Every check of a URL before it is requested: bms_outbound_url(), then its
 * host's addresses, each public. $resolver, given the host, returns its
 * addresses in place of DNS.
 *
 * @return array{url:string,scheme:string,host:string,port:int,path:string,addresses:list<string>}
 */
function bms_outbound_target(string $url, array $options = [], ?callable $resolver = null): array
{
    $target = bms_outbound_url($url, $options);
    $resolved = bms_network_resolve_public_host($target['host'], $resolver);
    if ($resolved['problem'] !== '') {
        throw new BmsOutboundRequestException($resolved['problem']);
    }
    return $target + ['addresses' => $resolved['addresses']];
}

/**
 * The URL a redirect's Location leads to from $from. An absolute URL in one
 * of the caller's schemes is taken as it is, and a path from the root keeps
 * $from's scheme, host and port. With relative_redirects, a URL without a
 * scheme ("//host/path") takes $from's scheme, and a relative path is read
 * from $from's folder; without, both are refused. The result is checked
 * from the start before it is requested.
 */
function bms_outbound_redirect_url(string $from, string $location, array $options = []): string
{
    $location = trim($location);
    if ($location === '' || preg_match('/[\r\n]/', $location) === 1) {
        throw new BmsOutboundRequestException('redirect_location');
    }
    $relative = !empty($options['relative_redirects']);
    if (preg_match('#^([a-z][a-z0-9+.\-]*):#i', $location, $scheme) === 1) {
        if (!in_array(strtolower($scheme[1]), (array)($options['schemes'] ?? ['https']), true) || preg_match('#^[a-z][a-z0-9+.\-]*://#i', $location) !== 1) {
            throw new BmsOutboundRequestException('redirect_form');
        }
        return $location;
    }
    $base = parse_url($from);
    if (!is_array($base) || empty($base['scheme']) || empty($base['host'])) {
        throw new BmsOutboundRequestException('redirect_location');
    }
    $baseScheme = strtolower((string)$base['scheme']);
    if ($relative && str_starts_with($location, '//')) {
        return $baseScheme . ':' . $location;
    }
    $port = isset($base['port']) && (int)$base['port'] !== ($baseScheme === 'http' ? 80 : 443) ? ':' . (int)$base['port'] : '';
    $authority = $baseScheme . '://' . (string)$base['host'] . $port;
    if (str_starts_with($location, '/')) {
        return $authority . $location;
    }
    if (!$relative) {
        throw new BmsOutboundRequestException('redirect_form');
    }
    $path = (string)($base['path'] ?? '/');
    if (str_starts_with($location, '?')) {
        return $authority . $path . $location;
    }
    // A path that ends in "/" is itself the folder.
    $directory = rtrim(str_replace('\\', '/', str_ends_with($path, '/') ? $path : dirname($path)), '/');
    if ($directory === '.') {
        $directory = '';
    }
    return $authority . $directory . '/' . $location;
}

/**
 * Whether PHP's cURL can make outbound requests: 'ready'; 'missing' without
 * PHP's cURL extension; or 'old' for a cURL built against a libcurl older
 * than 7.49, which has no CURLOPT_CONNECT_TO to hold a request to the
 * address its host was checked at, so no request is made with it.
 */
function bms_outbound_curl_state(): string
{
    if (!function_exists('curl_init')) {
        return 'missing';
    }
    return defined('CURLOPT_CONNECT_TO') ? 'ready' : 'old';
}

/**
 * What the installer's requirements say of PHP's cURL, by
 * bms_outbound_curl_state(): link previews and remote media imports use it
 * only with libcurl 7.49 or later.
 */
function bms_outbound_curl_requirement(): string
{
    $state = bms_outbound_curl_state();
    if ($state === 'ready') {
        return 'available for link previews and remote media';
    }
    if ($state === 'old') {
        $version = bms_outbound_libcurl_version();
        return 'built with ' . ($version !== '' ? 'libcurl ' . $version : 'a libcurl') . ', older than 7.49, so link previews and remote media are unavailable';
    }
    return 'optional feature unavailable';
}

/** The version of libcurl PHP's cURL was built against, or '' when it does not say. */
function bms_outbound_libcurl_version(): string
{
    $version = function_exists('curl_version') ? curl_version() : false;
    return is_array($version) ? trim((string)($version['version'] ?? '')) : '';
}

/** System Check's row for libcurl's version, for a PHP that has cURL. */
function bms_outbound_curl_check_item(): array
{
    $version = bms_outbound_libcurl_version();
    $named = $version !== '' ? 'libcurl ' . $version : 'This cURL\'s libcurl';
    if (bms_outbound_curl_state() === 'ready') {
        return ['label' => 'libcurl version', 'status' => 'pass', 'message' => $named . ' meets the 7.49 floor for link previews, remote media imports and ActivityPub\'s requests.'];
    }
    return [
        'label' => 'libcurl version',
        'status' => 'warn',
        'message' => $named . ' is older than 7.49, so link previews, remote media imports, the Remote API\'s included, and ActivityPub\'s requests are refused: they need 7.49 to connect only to the address they checked. Core publishing still works. Ask the host for PHP\'s cURL built with libcurl 7.49 or later.',
    ];
}

/**
 * One request over cURL to a target bms_outbound_target() checked. $request
 * holds the caller's method, body, headers, user_agent, connect_timeout,
 * timeout, deadline, schemes, max_bytes and oversize: 'fail' refuses a larger body,
 * 'truncate' keeps its first max_bytes bytes.
 *
 * @return array{status:int,headers:array<string,list<string>>,body:string,content_type:string,primary_ip:string,truncated:bool}
 */
function bms_outbound_curl_transport(array $target, array $request): array
{
    // CURLOPT_CONNECT_TO, below, needs libcurl 7.49 or later.
    $curlState = bms_outbound_curl_state();
    if ($curlState !== 'ready') {
        throw new BmsOutboundRequestException($curlState === 'missing' ? 'curl' : 'curl_version');
    }
    $addresses = array_values(array_filter(array_map(static fn(mixed $ip): string => trim(is_scalar($ip) ? (string)$ip : '', '[] '), (array)($target['addresses'] ?? [])), static fn(string $ip): bool => $ip !== ''));
    if ($addresses === []) {
        throw new BmsOutboundRequestException('unresolved');
    }
    $method = strtoupper((string)($request['method'] ?? 'GET'));
    $body = (string)($request['body'] ?? '');
    $maxBytes = max(1, (int)($request['max_bytes'] ?? 1048576));
    $truncate = ($request['oversize'] ?? 'fail') === 'truncate';
    $protocols = 0;
    foreach ((array)($request['schemes'] ?? ['https']) as $scheme) {
        $protocols |= match ($scheme) {
            'http' => CURLPROTO_HTTP,
            'https' => CURLPROTO_HTTPS,
            default => 0,
        };
    }
    $responseHeaders = [];
    $responseBody = '';
    $headerBytes = 0;
    $headersTooLarge = false;
    $bodyTooLarge = false;
    $truncated = false;
    // The connection goes to the first address the host resolved to, on the
    // checked port, whatever name cURL reads in the URL: a CONNECT_TO entry
    // with no host and no port matches every name and port, so cURL never
    // looks a name up itself. An IP address is its own. No proxy is used,
    // not even one the environment names.
    $connectTo = ['::' . (str_contains($addresses[0], ':') ? '[' . $addresses[0] . ']' : $addresses[0]) . ':' . (int)($target['port'] ?? 443)];

    $curl = curl_init((string)($target['url'] ?? ''));
    if ($curl === false) {
        throw new BmsOutboundRequestException('init');
    }
    $milliseconds = static fn(string $limit, int $default): int => max(1, (int)($request[$limit] ?? $default)) * 1000;
    $left = isset($request['deadline']) ? max(1, (int)(((float)$request['deadline'] - microtime(true)) * 1000)) : PHP_INT_MAX;
    $options = [
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => array_values(array_map('strval', (array)($request['headers'] ?? []))),
        CURLOPT_RETURNTRANSFER => false,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_NOSIGNAL => true,
        CURLOPT_CONNECTTIMEOUT_MS => min($left, $milliseconds('connect_timeout', 3)),
        CURLOPT_TIMEOUT_MS => min($left, $milliseconds('timeout', 10)),
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => $protocols,
        CURLOPT_REDIR_PROTOCOLS => $protocols,
        CURLOPT_USERAGENT => (string)($request['user_agent'] ?? 'Bonumark Stream'),
        CURLOPT_CONNECT_TO => $connectTo,
        CURLOPT_PROXY => '',
        CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$responseHeaders, &$headerBytes, &$headersTooLarge): int {
            $headerBytes += strlen($line);
            if ($headerBytes > 65536) {
                $headersTooLarge = true;
                return 0;
            }
            $trimmed = trim($line);
            if ($trimmed !== '' && str_contains($trimmed, ':')) {
                [$name, $value] = explode(':', $trimmed, 2);
                $responseHeaders[strtolower(trim($name))][] = trim($value);
            }
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$responseBody, &$bodyTooLarge, &$truncated, $maxBytes, $truncate): int {
            if (strlen($responseBody) + strlen($chunk) > $maxBytes) {
                if ($truncate) {
                    $responseBody .= substr($chunk, 0, $maxBytes - strlen($responseBody));
                    $truncated = true;
                } else {
                    $bodyTooLarge = true;
                }
                return 0;
            }
            $responseBody .= $chunk;
            return strlen($chunk);
        },
    ];
    if ($method !== 'GET' && $body !== '') {
        $options[CURLOPT_POSTFIELDS] = $body;
    }
    // cURL stops at the first option it refuses and leaves the rest unset,
    // such as CURLOPT_CONNECT_TO where PHP was built with a libcurl that has
    // it but runs with an older one. Such a request is not made: it is
    // refused with cURL's description of why.
    if (curl_setopt_array($curl, $options) !== true) {
        $errno = curl_errno($curl);
        unset($curl);
        throw new BmsOutboundRequestException('options', $errno > 0 ? rtrim(trim((string)curl_strerror($errno)), '.') : '');
    }
    $ok = curl_exec($curl);
    $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
    $contentType = (string)curl_getinfo($curl, CURLINFO_CONTENT_TYPE);
    $primaryIp = (string)curl_getinfo($curl, CURLINFO_PRIMARY_IP);
    $errno = curl_errno($curl);
    $error = curl_error($curl);
    unset($curl);

    // cURL's own error text can name local files, such as a missing CA
    // bundle. The exception carries cURL's general description of the error;
    // the full text stays with it, for the error log, as the previous one.
    $curlReason = $errno > 0 ? rtrim(trim((string)curl_strerror($errno)), '.') : '';
    $previous = $error !== '' ? new RuntimeException($error) : null;
    $response = ['status' => $status, 'headers' => $responseHeaders, 'body' => $responseBody, 'content_type' => $contentType, 'primary_ip' => $primaryIp];
    if ($headersTooLarge) {
        throw new BmsOutboundRequestException('headers_too_large', $curlReason, [], 0, $previous);
    }
    if ($bodyTooLarge) {
        throw new BmsOutboundRequestException('too_large', $curlReason, [], 0, $previous);
    }
    $failed = $ok === false && !$truncated;
    // What came back came from the address the host resolved to, or none of
    // it is used.
    if (!$failed || $responseBody !== '') {
        if (!bms_network_ip_is_public($primaryIp) || !in_array(trim($primaryIp, '[]'), $addresses, true)) {
            throw new BmsOutboundRequestException('connected_address');
        }
    }
    if ($failed) {
        throw new BmsOutboundRequestException('transfer', $curlReason, $responseBody !== '' ? $response : [], 0, $previous);
    }
    return $response + ['truncated' => $truncated];
}

/**
 * Request $url and return the response: status, headers (lower-case name =>
 * values), body, and the URL that answered. $options:
 *   schemes, ports, fragment          what a URL may be (bms_outbound_url())
 *   method, body, headers, user_agent, connect_timeout, timeout, max_bytes, oversize
 *                                     the request (bms_outbound_curl_transport())
 *   deadline                          when the request and its redirects must
 *                                     end together, as microtime(true) gives it
 *   max_redirects                     how many redirects to follow (default 0)
 *   relative_redirects                see bms_outbound_redirect_url()
 *   return_redirect                   at the limit, return the redirect
 *                                     instead of refusing it
 *   transport, resolver               a function to make the request, and one
 *                                     to resolve a host, in place of cURL and DNS
 */
function bms_outbound_request(string $url, array $options = []): array
{
    $transport = $options['transport'] ?? null;
    $transport = is_callable($transport) ? $transport : 'bms_outbound_curl_transport';
    $resolver = is_callable($options['resolver'] ?? null) ? $options['resolver'] : null;
    unset($options['transport'], $options['resolver']);
    $options['method'] = strtoupper((string)($options['method'] ?? 'GET'));
    $maxRedirects = max(0, (int)($options['max_redirects'] ?? 0));
    $current = $url;
    for ($redirects = 0; ; $redirects++) {
        try {
            $target = bms_outbound_target($current, $options, $resolver);
            if (isset($options['deadline']) && microtime(true) >= (float)$options['deadline']) {
                throw new BmsOutboundRequestException('transfer', 'Timeout was reached');
            }
            $response = $transport($target, $options);
            if (!is_array($response)) {
                throw new BmsOutboundRequestException('response');
            }
            $status = (int)($response['status'] ?? 0);
            if ($status < 300 || $status > 399) {
                $response['url'] = $current;
                return $response;
            }
            if ($redirects >= $maxRedirects) {
                if (!empty($options['return_redirect'])) {
                    $response['url'] = $current;
                    return $response;
                }
                throw new BmsOutboundRequestException('redirect_limit');
            }
            $locations = $response['headers']['location'] ?? [];
            $location = is_array($locations) ? (string)end($locations) : (string)$locations;
            $current = bms_outbound_redirect_url($current, $location, $options);
        } catch (BmsOutboundRequestException $e) {
            throw $redirects > 0 ? $e->afterRedirects($redirects) : $e;
        }
    }
}
