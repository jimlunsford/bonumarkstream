<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/throttle.php';
require_once __DIR__ . '/scheduler.php';
require_once __DIR__ . '/media.php';
require_once __DIR__ . '/import-media.php';
require_once __DIR__ . '/markdown.php';
require_once __DIR__ . '/places.php';
require_once __DIR__ . '/secrets.php';

class BMS_Api_Exception extends RuntimeException
{
    public int $statusCode;
    public string $apiCode;
    /** For a 429: whole seconds until a request is taken again. */
    public int $retryAfter;

    public function __construct(string $message, int $statusCode = 400, string $apiCode = 'api_error', ?Throwable $previous = null, int $retryAfter = 0)
    {
        parent::__construct($message, $statusCode, $previous);
        $this->statusCode = $statusCode;
        $this->apiCode = $apiCode;
        $this->retryAfter = $retryAfter;
    }
}

function bms_api_enabled(): bool
{
    return (string)bms_setting_or_config('remote_posting_enabled') === '1';
}

/**
 * A refused request: a 422 with Bonumark's own reason, under the rule Admin
 * uses (bms_bonumark_exception_message()). A failure whose message Bonumark
 * did not write for people, such as a database error, is returned as it is,
 * so the client gets the API's general 500 and the error log its detail.
 */
function bms_api_refused(Throwable $e, string $apiCode): Throwable
{
    $reason = bms_bonumark_exception_message($e);
    return $reason !== '' ? new BMS_Api_Exception($reason, 422, $apiCode, $e) : $e;
}

function bms_api_rate_limit_per_minute(): int
{
    $limit = (int)bms_setting_or_config('remote_posting_rate_limit_per_minute');
    return max(5, min(600, $limit));
}

function bms_api_direct_publish_enabled(): bool
{
    return (string)bms_setting_or_config('remote_posting_direct_publish_enabled') === '1';
}

function bms_api_default_status(): string
{
    $status = strtolower(trim((string)bms_setting_or_config('remote_posting_default_status')));
    return $status === 'published' ? 'published' : 'draft';
}

function bms_api_publish_confirmation_required(): bool
{
    return (string)bms_setting_or_config('remote_posting_publish_confirmation_required') !== '0';
}

function bms_api_remote_media_upload_enabled(): bool
{
    return (string)bms_setting_or_config('remote_media_upload_enabled') === '1';
}

function bms_api_normalize_requested_status(array $payload): string
{
    $status = strtolower(trim((string)($payload['status'] ?? '')));
    if ($status === '') {
        $status = trim((string)($payload['scheduled_at'] ?? $payload['publish_at'] ?? '')) !== '' ? 'scheduled' : bms_api_default_status();
    }
    if (!in_array($status, ['draft', 'published', 'scheduled'], true)) {
        throw new BMS_Api_Exception('Status must be draft, published, or scheduled.', 422, 'invalid_status');
    }
    return $status;
}

function bms_api_publish_confirmation_satisfied(array $payload): bool
{
    if (!bms_api_publish_confirmation_required()) {
        return true;
    }
    if (($payload['confirm_publish'] ?? false) === true) {
        return true;
    }
    $confirmation = strtolower(trim((string)($payload['confirmation'] ?? $payload['publish_confirmation'] ?? '')));
    return in_array($confirmation, ['publish', 'confirm_publish', 'yes_publish'], true);
}

function bms_api_token_scope_definitions(): array
{
    return [
        'status:read' => [
            'label' => 'Read API status',
            'description' => 'Allows a client to verify that the token works against the status endpoint.',
            'available' => true,
        ],
        'stream:read' => [
            'label' => 'Read published stream posts',
            'description' => 'Allows an authorized client to retrieve published Stream posts through the read-only API.',
            'available' => true,
        ],
        'stream:draft' => [
            'label' => 'Create remote drafts',
            'description' => 'Allows a trusted client to create draft stream posts for admin review.',
            'available' => true,
        ],
        'stream:publish' => [
            'label' => 'Publish remotely',
            'description' => 'Allows a trusted client to publish stream posts when direct publishing is enabled. It needs Create remote drafts too: without it, every post is refused.',
            'available' => true,
        ],
        'media:upload' => [
            'label' => 'Upload media remotely',
            'description' => 'Allows a trusted client to upload image media through the API when remote media uploads are enabled.',
            'available' => true,
        ],
        'media:read' => [
            'label' => 'Embed library media',
            'description' => 'Allows a client to embed any media library item by its ID or address. Without it, a client can embed that way only media it uploaded itself, but an image in a post\'s text can still name any library file by its /media/ address or stored file name.',
            'available' => true,
        ],
    ];
}

function bms_api_normalize_scopes(mixed $scopes): array
{
    if (is_string($scopes)) {
        $decoded = json_decode($scopes, true);
        if (is_array($decoded)) {
            $scopes = $decoded;
        } else {
            $scopes = preg_split('/[\s,]+/', $scopes, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
    }
    if (!is_array($scopes)) {
        $scopes = [];
    }

    $definitions = bms_api_token_scope_definitions();
    $allowed = [];
    foreach ($definitions as $scope => $definition) {
        if (!empty($definition['available'])) {
            $allowed[] = (string)$scope;
        }
    }
    $clean = [];
    foreach ($scopes as $scope) {
        $scope = strtolower(trim((string)$scope));
        if ($scope !== '' && in_array($scope, $allowed, true)) {
            $clean[$scope] = true;
        }
    }
    if (!$clean) {
        $clean['status:read'] = true;
    }
    return array_keys($clean);
}

function bms_api_scope_labels(array|string|null $scopes): string
{
    $definitions = bms_api_token_scope_definitions();
    $labels = [];
    foreach (bms_api_normalize_scopes($scopes ?? []) as $scope) {
        $labels[] = (string)($definitions[$scope]['label'] ?? $scope);
    }
    return implode(', ', $labels);
}

function bms_api_token_hash(string $token): string
{
    return bms_salted_hash('api-token', $token);
}

function bms_api_generate_plain_token(): string
{
    return 'bmsrt_' . bin2hex(random_bytes(32));
}

function bms_api_token_preview(string $token): array
{
    return [
        'prefix' => substr($token, 0, 12),
        'hint' => substr($token, -6),
    ];
}

function bms_api_hash_ip(string $value = ''): string
{
    return bms_salted_hash('api-address', $value !== '' ? $value : (bms_client_address() ?: 'unknown'));
}

function bms_api_hash_user_agent(): string
{
    return bms_salted_hash('api-browser', (string)($_SERVER['HTTP_USER_AGENT'] ?? ''));
}

function bms_api_request_route(): string
{
    $uri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $path = parse_url($uri, PHP_URL_PATH);
    return is_string($path) && $path !== '' ? $path : '/api/v1/status';
}

/**
 * The API route answering this request, as its endpoint names it: status,
 * stream/posts, media or media/import, however the request spelled its
 * address. Each endpoint sets it as it starts; until one has, it is the
 * request's path in lowercase. With $name, sets it; returns the route.
 */
function bms_api_route_name(?string $name = null): string
{
    static $current = '';
    if ($name !== null) {
        $current = $name;
    }
    return $current !== '' ? $current : strtolower(substr(bms_api_request_route(), 0, 120));
}

function bms_api_request_method(): string
{
    return strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
}

function bms_api_authorization_token(): string
{
    $header = '';
    foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'Authorization'] as $key) {
        if (!empty($_SERVER[$key])) {
            $header = (string)$_SERVER[$key];
            break;
        }
    }
    if ($header === '' && function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $name => $value) {
            if (strtolower((string)$name) === 'authorization') {
                $header = (string)$value;
                break;
            }
        }
    }
    if (preg_match('/^Bearer\s+(.+)$/i', trim($header), $match) !== 1) {
        return '';
    }
    return trim((string)$match[1]);
}

function bms_api_header_value(string $name): string
{
    $normalized = strtolower($name);
    $serverKey = 'HTTP_' . strtoupper(str_replace('-', '_', $name));
    if (!empty($_SERVER[$serverKey])) {
        return trim((string)$_SERVER[$serverKey]);
    }
    if (function_exists('getallheaders')) {
        $headers = getallheaders();
        foreach ($headers as $headerName => $value) {
            if (strtolower((string)$headerName) === $normalized) {
                return trim((string)$value);
            }
        }
    }
    return '';
}

/** @param array<string,string> $headers Further response headers, by name. */
function bms_api_json_response(array $payload, int $status = 200, array $headers = []): never
{
    if (!headers_sent()) {
        bms_send_security_headers();
        http_response_code($status);
        bms_json_headers();
        foreach ($headers as $name => $value) {
            header($name . ': ' . $value);
        }
    }
    if (bms_api_request_method() !== 'HEAD') {
        echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
        echo "\n";
    }
    exit;
}

/**
 * The answer to a failed API request: its status, body and further headers.
 * A BMS_Api_Exception carries a message Bonumark wrote for the client.
 * Anything else, such as a database error, gets the general 500. Every 429
 * carries Retry-After: whole seconds until a request is taken again, at
 * least 1.
 *
 * @return array{status: int, payload: array<string, mixed>, headers: array<string, string>}
 */
function bms_api_error_answer(Throwable $e): array
{
    $status = $e instanceof BMS_Api_Exception ? $e->statusCode : 500;
    $code = $e instanceof BMS_Api_Exception ? $e->apiCode : 'server_error';
    $message = $e instanceof BMS_Api_Exception ? $e->getMessage() : 'The API request could not be completed.';
    $headers = [];
    if ($status === 429) {
        $headers['Retry-After'] = (string)max(1, $e instanceof BMS_Api_Exception && $e->retryAfter > 0 ? $e->retryAfter : 60);
    }
    return [
        'status' => $status,
        'payload' => [
            'ok' => false,
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ],
        'headers' => $headers,
    ];
}

/**
 * Send the answer to a failed API request (bms_api_error_answer()). The
 * error log keeps the detail of every general 500 and the cause of every
 * other 5xx.
 */
function bms_api_error_response(Throwable $e): never
{
    $answer = bms_api_error_answer($e);
    $status = $answer['status'];
    if (!$e instanceof BMS_Api_Exception || $status >= 500) {
        bms_log_sanitized_exception('api', $e);
    }
    bms_api_json_response($answer['payload'], $status, $answer['headers']);
}

/**
 * Remote API requests are limited per minute, to the number set in Remote
 * Posting, separately for each route. Two limits apply:
 *
 * - Per client address: requests that fail authentication, without a token
 *   or with one that is not valid. A request with a token takes a place
 *   while its token is checked, and gives it back when the token is valid.
 *   A request over this limit is refused and not counted.
 * - Per token: every request with a valid token, including one this limit
 *   refuses.
 *
 * The requests are kept in the shared rate limit store; see throttle.php.
 * A route is the endpoint answering the request (bms_api_route_name()),
 * however its address is spelled, so a GET and a POST to stream/posts
 * count together. A refused request gets 429 with Retry-After: the seconds
 * until enough of the requests counted have left the minute for a request
 * to be taken. When the store cannot be used, including before migration
 * 0039 has created it, every request with a token is refused with 429, as
 * when the attempt table could not be read, and Retry-After is the minute
 * itself.
 *
 * @return list<string> The keys of $identifier on this request's route.
 */
function bms_api_rate_keys(string $identifier): array
{
    return [$identifier . "\0" . bms_api_route_name()];
}

/** Record a request that failed authentication against its client address. */
function bms_api_record_address_failure(): void
{
    try {
        bms_throttle_record('api_address', bms_api_rate_keys(bms_client_address() ?: 'unknown'), 60);
    } catch (Throwable $e) {
        // Rate-limit logging should not expose database details.
    }
}

/**
 * Take a place under the API limit for $bucket and $identifier. Returns the
 * hit's id. A refused request is recorded in the audit log under $tokenId
 * with $auditMessage and answered with the API's 429.
 */
function bms_api_rate_take(string $bucket, string $identifier, bool $keepRefused, ?int $tokenId, string $auditMessage): int
{
    try {
        $take = bms_throttle_take($bucket, bms_api_rate_keys($identifier), bms_api_rate_limit_per_minute(), 60, ['keep_refused' => $keepRefused]);
    } catch (BmsThrottleUnavailableException $e) {
        $take = ['allowed' => false, 'id' => 0, 'retry_after' => 60];
    }
    if ($take['allowed']) {
        return max(1, $take['id']);
    }
    bms_api_record_audit($tokenId, 'rate_limited', false, 429, $auditMessage);
    throw new BMS_Api_Exception('API rate limit exceeded.', 429, 'rate_limited', null, max(1, (int)$take['retry_after']));
}

/**
 * Record an API request in the audit log, under its token. Only a request
 * with a token that matches an active token is recorded: one without a
 * token, with a token that matches none, or sent while the API is off,
 * which is refused before its token is looked up, adds no row. Creating and
 * revoking a token in Admin are recorded under it too. Each record removes
 * rows older than bms_api_audit_retention_days(), up to 100 at a time.
 */
function bms_api_record_audit(?int $tokenId, string $event, bool $success, int $statusCode, string $message = '', string $requestId = ''): void
{
    if ($tokenId === null || $tokenId < 1) {
        return;
    }
    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('api_audit_log') . ' (token_id, event, method, route, ip_hash, user_agent_hash, status_code, success, message, request_id, created_at) VALUES (:token_id, :event, :method, :route, :ip_hash, :user_agent_hash, :status_code, :success, :message, :request_id, NOW())');
        $stmt->execute([
            'token_id' => $tokenId,
            'event' => substr($event, 0, 80),
            'method' => substr(bms_api_request_method(), 0, 12),
            'route' => bms_api_audit_text(bms_api_request_route(), 255),
            'ip_hash' => bms_api_hash_ip(),
            'user_agent_hash' => bms_api_hash_user_agent(),
            'status_code' => max(0, min(599, $statusCode)),
            'success' => $success ? 1 : 0,
            'message' => bms_api_audit_text($message, 255),
            'request_id' => substr($requestId, 0, 80),
        ]);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_api_record_audit', $e);
        // The request goes on, and its client is not told.
        return;
    }
    bms_api_prune_audit_log();
}

/**
 * $text as the audit log can keep it, at most $limit characters: an address
 * arrives as it was sent, and bytes in it that are no text, which the
 * database would refuse the whole line for, are written as "?".
 */
function bms_api_audit_text(string $text, int $limit): string
{
    return bms_text_substr(mb_scrub($text, 'UTF-8'), 0, $limit);
}

/**
 * Record a failed request in the audit log as $event, under its token, with
 * the status and code of the answer it gets (bms_api_error_answer()): the
 * general 500 as server_error. A request without a valid token, sent while
 * the API is off, refused for its scope or over the rate limit is recorded
 * where that is found, or not at all, so its answer adds no row here.
 */
function bms_api_record_error_audit(?array $token, string $event, Throwable $e, string $requestId = ''): void
{
    $answer = bms_api_error_answer($e);
    $code = (string)$answer['payload']['error']['code'];
    if (in_array($code, ['missing_bearer_token', 'invalid_bearer_token', 'remote_posting_disabled', 'missing_scope', 'rate_limited'], true)) {
        return;
    }
    $tokenId = is_array($token) ? (int)($token['id'] ?? 0) : 0;
    bms_api_record_audit($tokenId > 0 ? $tokenId : null, $event, false, $answer['status'], $code, $requestId);
}

/** The days a row of the API audit log is kept. */
function bms_api_audit_retention_days(): int
{
    return 90;
}

/**
 * Remove rows of the API audit log older than
 * bms_api_audit_retention_days(), the oldest first, at most $limit of them.
 * Returns how many were removed.
 */
function bms_api_prune_audit_log(int $limit = 100): int
{
    try {
        $pdo = bms_db();
        $stmt = $pdo->query('SELECT id FROM ' . bms_table('api_audit_log') . ' WHERE created_at < DATE_SUB(NOW(), INTERVAL ' . bms_api_audit_retention_days() . ' DAY) ORDER BY created_at ASC LIMIT ' . max(1, $limit));
        $ids = array_map('intval', $stmt ? ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
        if ($ids === []) {
            return 0;
        }
        return (int)$pdo->exec('DELETE FROM ' . bms_table('api_audit_log') . ' WHERE id IN (' . implode(',', $ids) . ')');
    } catch (Throwable $e) {
        return 0;
    }
}

function bms_api_find_token_by_plain_token(string $plainToken): ?array
{
    if ($plainToken === '') {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('api_tokens') . ' WHERE token_hash = :token_hash AND status = :status LIMIT 1');
    $stmt->execute([
        'token_hash' => bms_api_token_hash($plainToken),
        'status' => 'active',
    ]);
    $token = $stmt->fetch();
    if (!is_array($token)) {
        return null;
    }
    if (bms_api_token_expired($token)) {
        return null;
    }
    $token['scopes'] = bms_api_normalize_scopes($token['scopes_json'] ?? '');
    return $token;
}

/** Whether $token's expiry has passed. A token without one, or with one that is no date, has not expired. */
function bms_api_token_expired(array $token): bool
{
    $expires = trim((string)($token['expires_at'] ?? ''));
    $expiresAt = $expires !== '' ? strtotime($expires) : false;
    return $expiresAt !== false && $expiresAt < time();
}

function bms_api_touch_token(array $token): void
{
    try {
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('api_tokens') . ' SET last_used_at = NOW(), last_used_ip_hash = :last_used_ip_hash, updated_at = NOW() WHERE id = :id');
        $stmt->execute([
            'last_used_ip_hash' => bms_api_hash_ip(),
            'id' => (int)($token['id'] ?? 0),
        ]);
    } catch (Throwable $e) {
        // Last-used metadata should not block a valid request.
    }
}

function bms_api_authenticate(array $requiredScopes = ['status:read']): array
{
    if (!bms_api_enabled()) {
        throw new BMS_Api_Exception('Remote posting API is disabled.', 403, 'remote_posting_disabled');
    }

    $plainToken = bms_api_authorization_token();

    if ($plainToken === '') {
        bms_api_record_address_failure();
        throw new BMS_Api_Exception('Missing bearer token.', 401, 'missing_bearer_token');
    }

    // The place this request takes while its token is checked.
    $addressHit = bms_api_rate_take('api_address', bms_client_address() ?: 'unknown', false, null, 'IP rate limit exceeded.');

    $lookedUp = false;
    try {
        $token = bms_api_find_token_by_plain_token($plainToken);
        $lookedUp = true;
    } finally {
        if (!$lookedUp) {
            bms_throttle_release_quietly($addressHit);
        }
    }
    if (!$token) {
        // The place stays taken: this failure counts against the address.
        throw new BMS_Api_Exception('Invalid bearer token.', 401, 'invalid_bearer_token');
    }
    bms_throttle_release_quietly($addressHit);

    bms_api_rate_take('api_token', (string)(int)($token['id'] ?? 0), true, (int)$token['id'], 'Token rate limit exceeded.');

    $token['scopes'] = bms_api_normalize_scopes($token['scopes'] ?? $token['scopes_json'] ?? []);
    bms_api_require_scopes($token, $requiredScopes);

    bms_api_touch_token($token);
    if (!in_array(bms_api_request_method(), ['GET', 'HEAD'], true)) {
        bms_db_wait_for_change();
    }
    return $token;
}

/**
 * Refuse the request with 403 missing_scope unless $token, as
 * bms_api_authenticate() returned it, holds every scope in $requiredScopes.
 * An endpoint whose request body asks for further scopes authenticates
 * before it reads the body, and checks those scopes here once it has.
 */
function bms_api_require_scopes(array $token, array $requiredScopes): void
{
    $scopes = bms_api_normalize_scopes($token['scopes'] ?? $token['scopes_json'] ?? []);
    foreach ($requiredScopes as $scope) {
        if (!in_array($scope, $scopes, true)) {
            bms_api_record_audit((int)$token['id'], 'scope_denied', false, 403, 'Missing scope: ' . $scope);
            throw new BMS_Api_Exception('Token does not have the required scope.', 403, 'missing_scope');
        }
    }
}

function bms_api_create_token(string $name, array $scopes, ?string $expiresAt, ?int $createdBy = null): array
{
    $name = trim(preg_replace('/\s+/', ' ', $name) ?? '');
    if ($name === '') {
        throw new RuntimeException('Token name is required.');
    }
    if (bms_text_length($name) > 120) {
        throw new RuntimeException('Token name must be 120 characters or fewer.');
    }
    $scopes = bms_api_normalize_scopes($scopes);
    $expiresAt = trim((string)$expiresAt) !== '' ? $expiresAt : null;
    if ($expiresAt !== null && strtotime($expiresAt) === false) {
        throw new RuntimeException('Enter a valid expiration date or leave it blank.');
    }

    $plainToken = bms_api_generate_plain_token();
    $preview = bms_api_token_preview($plainToken);
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('api_tokens') . ' (token_name, token_prefix, token_hint, token_hash, scopes_json, status, created_by, created_at, updated_at, expires_at) VALUES (:token_name, :token_prefix, :token_hint, :token_hash, :scopes_json, :status, :created_by, NOW(), NOW(), :expires_at)');
    $stmt->execute([
        'token_name' => $name,
        'token_prefix' => $preview['prefix'],
        'token_hint' => $preview['hint'],
        'token_hash' => bms_api_token_hash($plainToken),
        'scopes_json' => json_encode($scopes, JSON_UNESCAPED_SLASHES),
        'status' => 'active',
        'created_by' => $createdBy !== null && $createdBy > 0 ? $createdBy : null,
        'expires_at' => $expiresAt,
    ]);

    $id = (int)bms_db()->lastInsertId();
    bms_api_record_audit($id, 'token_created', true, 201, 'API token created from admin.');
    return [
        'plain_token' => $plainToken,
        'token' => bms_api_get_token($id),
    ];
}

function bms_api_get_token(int $id): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('api_tokens') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $token = $stmt->fetch();
    if (!is_array($token)) {
        return null;
    }
    $token['scopes'] = bms_api_normalize_scopes($token['scopes_json'] ?? '');
    return $token;
}

function bms_api_list_tokens(): array
{
    $stmt = bms_db()->query('SELECT * FROM ' . bms_table('api_tokens') . ' ORDER BY status ASC, created_at DESC, id DESC');
    $tokens = $stmt->fetchAll() ?: [];
    foreach ($tokens as &$token) {
        $token['scopes'] = bms_api_normalize_scopes($token['scopes_json'] ?? '');
    }
    unset($token);
    return $tokens;
}

function bms_api_revoke_token(int $id): void
{
    $token = bms_api_get_token($id);
    if (!$token) {
        throw new RuntimeException('API token was not found.');
    }
    if ((string)($token['status'] ?? '') !== 'active') {
        return;
    }
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('api_tokens') . " SET status = 'revoked', revoked_at = NOW(), updated_at = NOW() WHERE id = :id");
    $stmt->execute(['id' => $id]);
    bms_api_record_audit($id, 'token_revoked', true, 200, 'API token revoked from admin.');
}

function bms_api_recent_audit_log(int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    try {
        $stmt = bms_db()->query('SELECT l.*, t.token_name, t.token_prefix, t.token_hint FROM ' . bms_table('api_audit_log') . ' l LEFT JOIN ' . bms_table('api_tokens') . ' t ON t.id = l.token_id ORDER BY l.created_at DESC, l.id DESC LIMIT ' . $limit);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_api_recent_audit_log', $e);
        return [];
    }
}


function bms_api_idempotency_key_from_payload(array $payload): string
{
    $key = bms_api_header_value('Idempotency-Key');
    if ($key === '') {
        $key = (string)($payload['idempotency_key'] ?? $payload['client_request_id'] ?? $payload['request_id'] ?? '');
    }
    $key = preg_replace('/[^A-Za-z0-9._:-]/', '', trim($key)) ?? '';
    return substr($key, 0, 120);
}

function bms_api_normalize_for_hash(mixed $value): mixed
{
    if (is_array($value)) {
        $normalized = [];
        foreach ($value as $key => $item) {
            $normalized[$key] = bms_api_normalize_for_hash($item);
        }
        if (array_keys($normalized) !== range(0, count($normalized) - 1)) {
            ksort($normalized);
        }
        return $normalized;
    }
    return $value;
}

/**
 * What tells one request's content from another's under the same idempotency
 * key: a hash of its method, its address and its fields, whatever their
 * order. A request that can't be written back as JSON, such as one with a
 * number too large for PHP, is told by its own bytes, $sent.
 */
function bms_api_request_hash(array $payload, string $method = '', string $route = '', ?string $sent = null): string
{
    $hashPayload = [
        'method' => $method !== '' ? strtoupper($method) : bms_api_request_method(),
        'route' => $route !== '' ? $route : bms_api_request_route(),
        'payload' => bms_api_normalize_for_hash($payload),
    ];
    $json = json_encode($hashPayload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ($json === false) {
        $json = $hashPayload['method'] . "\0" . $hashPayload['route'] . "\0" . ($sent ?? (string)file_get_contents('php://input'));
    }
    return hash('sha256', $json);
}

/**
 * Start a request that carries an idempotency key. Returns the stored
 * answer of an earlier request with the same key and content, to send
 * again, or null when there is none and this request has recorded the key
 * as processing: from then on the record is this request's own, to store
 * its answer in (bms_api_idempotency_store()) or, if it fails before it
 * creates anything, to release (bms_api_idempotency_release()). A key
 * another request holds, still processing or for other content, is
 * refused with 409 and its record is left as it is, also when that request
 * records the key between this one's look and its own record. A record
 * still processing past its expires_at, left by a request that ended
 * without answering, has expired: it is removed, and this request records
 * the key as its own.
 */
function bms_api_idempotency_begin(int $tokenId, string $key, string $requestHash): ?array
{
    if ($key === '') {
        return null;
    }
    try {
        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $stmt = bms_db()->prepare('SELECT *, (expires_at IS NOT NULL AND expires_at < NOW()) AS bms_expired FROM ' . bms_table('api_idempotency_keys') . ' WHERE token_id = :token_id AND idempotency_key = :idempotency_key LIMIT 1');
            $stmt->execute([
                'token_id' => $tokenId,
                'idempotency_key' => $key,
            ]);
            $existing = $stmt->fetch();
            $stmt->closeCursor();
            if (is_array($existing) && (string)($existing['response_json'] ?? '') === '' && !empty($existing['bms_expired'])) {
                // Still processing past its expiry: the request that recorded it never answered.
                // Only that record goes, and only while it is still unanswered and expired;
                // then this request looks again, as when no record was there.
                $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('api_idempotency_keys') . ' WHERE id = :id AND (response_json = \'\' OR response_json IS NULL) AND expires_at < NOW()');
                $stmt->execute(['id' => (int)$existing['id']]);
                continue;
            }
            if (is_array($existing)) {
                if (!hash_equals((string)($existing['request_hash'] ?? ''), $requestHash)) {
                    throw new BMS_Api_Exception('Idempotency key was already used for a different request.', 409, 'idempotency_key_conflict');
                }
                $responseJson = (string)($existing['response_json'] ?? '');
                if ($responseJson === '') {
                    throw new BMS_Api_Exception('Idempotency key is already processing. Retry after the first request completes.', 409, 'idempotency_key_processing');
                }
                $payload = json_decode($responseJson, true);
                if (!is_array($payload)) {
                    throw new BMS_Api_Exception('Stored idempotency response could not be read.', 500, 'idempotency_response_invalid');
                }
                return [
                    'status' => max(200, min(599, (int)($existing['response_status'] ?? 200))),
                    'payload' => $payload,
                ];
            }

            // IGNORE: when another request recorded the key after the look above, its record
            // stays as it is and this request looks again, to answer as that record says.
            $stmt = bms_db()->prepare('INSERT IGNORE INTO ' . bms_table('api_idempotency_keys') . ' (token_id, idempotency_key, request_hash, response_status, response_json, created_at, last_used_at, expires_at) VALUES (:token_id, :idempotency_key, :request_hash, 0, \'\', NOW(), NOW(), DATE_ADD(NOW(), INTERVAL 24 HOUR))');
            $stmt->execute([
                'token_id' => $tokenId,
                'idempotency_key' => $key,
                'request_hash' => $requestHash,
            ]);
            if ($stmt->rowCount() === 1) {
                if (random_int(1, 20) === 1) {
                    bms_db()->exec('DELETE FROM ' . bms_table('api_idempotency_keys') . ' WHERE expires_at < NOW()');
                }
                return null;
            }
        }
        throw new BMS_Api_Exception('Could not process the idempotency key.', 500, 'idempotency_failed');
    } catch (BMS_Api_Exception $e) {
        throw $e;
    } catch (Throwable $e) {
        throw new BMS_Api_Exception('Could not process the idempotency key.', 500, 'idempotency_failed', $e);
    }
}

function bms_api_idempotency_store(int $tokenId, string $key, string $requestHash, array $payload, int $status): void
{
    if ($key === '') {
        return;
    }
    try {
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('api_idempotency_keys') . ' SET response_status = :response_status, response_json = :response_json, last_used_at = NOW() WHERE token_id = :token_id AND idempotency_key = :idempotency_key AND request_hash = :request_hash');
        $stmt->execute([
            'response_status' => max(200, min(599, $status)),
            'response_json' => json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'token_id' => $tokenId,
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
        ]);
    } catch (Throwable $e) {
        // A successful post should not fail because the idempotency cache could not be updated.
    }
}

function bms_api_idempotency_release(int $tokenId, string $key, string $requestHash): void
{
    if ($key === '') {
        return;
    }
    try {
        $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('api_idempotency_keys') . ' WHERE token_id = :token_id AND idempotency_key = :idempotency_key AND request_hash = :request_hash AND response_json = \'\'');
        $stmt->execute([
            'token_id' => $tokenId,
            'idempotency_key' => $key,
            'request_hash' => $requestHash,
        ]);
    } catch (Throwable $e) {
        // Ignore cleanup failures.
    }
}

function bms_api_read_json_body(int $maxBytes = 2097152): array
{
    $raw = (string)file_get_contents('php://input');
    if (strlen($raw) > $maxBytes) {
        throw new BMS_Api_Exception('Request body is too large.', 413, 'payload_too_large');
    }
    if (trim($raw) === '') {
        throw new BMS_Api_Exception('JSON body is required.', 400, 'missing_json_body');
    }
    $decoded = json_decode($raw, true);
    if (!is_array($decoded)) {
        throw new BMS_Api_Exception('Request body must be valid JSON.', 400, 'invalid_json');
    }
    return $decoded;
}

function bms_api_request_id_from_payload(array $payload): string
{
    $id = $payload['client_request_id'] ?? $payload['request_id'] ?? '';
    $id = is_string($id) ? trim($id) : '';
    if ($id === '') {
        return '';
    }
    $id = preg_replace('/[^A-Za-z0-9._:-]/', '', $id) ?? '';
    return substr($id, 0, 80);
}

function bms_api_token_author_id(array $token): ?int
{
    $createdBy = (int)($token['created_by'] ?? 0);
    if ($createdBy > 0) {
        try {
            $stmt = bms_db()->prepare('SELECT id FROM ' . bms_table('users') . " WHERE id = :id AND role = 'admin' AND status = 'active' LIMIT 1");
            $stmt->execute(['id' => $createdBy]);
            $id = $stmt->fetchColumn();
            if ($id !== false) {
                return (int)$id;
            }
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_api_token_author_id', $e);
            return null;
        }
    }

    try {
        $stmt = bms_db()->query('SELECT id FROM ' . bms_table('users') . " WHERE role = 'admin' AND status = 'active' ORDER BY id ASC LIMIT 1");
        $id = $stmt->fetchColumn();
        return $id !== false ? (int)$id : null;
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_api_token_author_id', $e);
        return null;
    }
}

/**
 * The fields a request's JSON may hold and the kind of each, as
 * docs/openapi/bonumark-stream-api.json gives them, for 'post', 'upload',
 * 'import' and 'reference': 'text', 'id' (a whole number from 1 up),
 * 'yes or no', the name of another of these for an object, or a list of one
 * kind, written [kind]. Any other field is ignored.
 *
 * @return array<string,string|list<string>>
 */
function bms_api_field_kinds(string $of): array
{
    $text = static fn(string ...$names): array => array_fill_keys($names, 'text');
    return match ($of) {
        'post' => $text('content', 'body', 'body_markdown', 'status', 'confirmation', 'publish_confirmation', 'client_request_id', 'request_id', 'idempotency_key',
            'title', 'slug', 'description', 'excerpt', 'seo_title', 'robots', 'date', 'scheduled_at', 'publish_at', 'media_url', 'public_path',
            'media_position', 'embed_position', 'media_display', 'media_import_url', 'remote_image_url', 'image_url') + [
                'confirm_publish' => 'yes or no', 'media_id' => 'id', 'media_ids' => ['id'], 'media_urls' => ['text'], 'public_paths' => ['text'],
                'media_items' => ['reference'], 'media_upload' => 'upload', 'media_uploads' => ['upload'], 'media_import' => 'import', 'media_imports' => ['import or address'],
            ],
        'upload' => $text('filename', 'name', 'original_filename', 'content_base64', 'file_base64', 'data_base64', 'data', 'alt_text', 'alt', 'description', 'caption', 'client_request_id', 'request_id'),
        'import' => $text('image_url', 'media_import_url', 'remote_image_url', 'source_url', 'url', 'filename', 'alt_text', 'alt', 'description', 'caption', 'client_request_id', 'request_id'),
        'reference' => ['media_id' => 'id'] + $text('media_url', 'url', 'public_path', 'alt_text', 'alt', 'caption'),
    };
}

/**
 * $payload, the fields of a request of the kind $of
 * (bms_api_field_kinds()), once each has the kind it takes: one of another
 * kind is refused by its name with invalid_field, before anything is stored,
 * and never made into text or a number. A field that is null, or an empty
 * text where none is taken, was not sent and is left out.
 */
function bms_api_checked_fields(array $payload, string $of, string $within = ''): array
{
    foreach (bms_api_field_kinds($of) as $field => $kind) {
        if (!array_key_exists($field, $payload)) {
            continue;
        }
        if ($payload[$field] === null || ($payload[$field] === '' && $kind !== 'text')) {
            unset($payload[$field]);
            continue;
        }
        $name = $within . $field;
        if (!is_array($kind)) {
            $payload[$field] = bms_api_checked_field($payload[$field], $kind, $name);
            continue;
        }
        if (!is_array($payload[$field]) || !array_is_list($payload[$field])) {
            throw new BMS_Api_Exception($name . ' must be a list.', 422, 'invalid_field');
        }
        foreach ($payload[$field] as $index => $value) {
            $payload[$field][$index] = bms_api_checked_field($value, $kind[0], $name . '[' . $index . ']');
        }
    }
    if ($of === 'post' && array_intersect_key($payload, ['image_url' => 1, 'media_import_url' => 1, 'remote_image_url' => 1]) !== []) {
        // The words of the one image such a post names by its address.
        foreach (['alt_text', 'alt', 'caption'] as $field) {
            if (isset($payload[$field])) {
                $payload[$field] = bms_api_checked_field($payload[$field], 'text', $field);
            }
        }
    }
    return $payload;
}

/** $value, once it has the kind $kind (bms_api_field_kinds()) that the field $name takes. */
function bms_api_checked_field(mixed $value, string $kind, string $name): mixed
{
    $takesAddress = $kind === 'import or address';
    if ($takesAddress) {
        $kind = is_string($value) ? 'text' : 'import';
    }
    // JSON has one kind of number: 17.0 is 17.
    if ($kind === 'id' && is_float($value) && $value === floor($value) && abs($value) < 1e15) {
        $value = (int)$value;
    }
    $problem = match ($kind) {
        'text' => !is_string($value) ? 'text' : (preg_match('//u', $value) !== 1 ? 'UTF-8 text' : ''),
        'id' => !is_int($value) || $value < 1 ? 'a whole number from 1 up' : '',
        'yes or no' => !is_bool($value) ? 'true or false' : '',
        default => !is_array($value) || ($value !== [] && array_is_list($value)) ? 'an object' : '',
    };
    if ($problem !== '') {
        throw new BMS_Api_Exception($name . ' must be ' . $problem . ($takesAddress ? ', or an address as text' : '') . '.', 422, 'invalid_field');
    }
    return is_array($value) ? bms_api_checked_fields($value, $kind, $name . '.') : $value;
}

/**
 * Refuse the values of a post's fields that no post can have, before
 * anything is stored: a scheduled_at for a post that is not scheduled, which
 * would go out at once, and a date that is no day, or a day to come. A client
 * may be a day ahead of the site's clock, and a scheduled post gets the day
 * it goes out.
 */
function bms_api_check_post_values(array $payload, string $targetStatus): void
{
    foreach (['scheduled_at', 'publish_at'] as $field) {
        if ($targetStatus !== 'scheduled' && trim((string)($payload[$field] ?? '')) !== '') {
            throw new BMS_Api_Exception($field . ' is for a scheduled post. Send it with status scheduled or with no status, or leave it out.', 422, 'invalid_field');
        }
    }
    $date = trim((string)($payload['date'] ?? ''));
    if ($date === '') {
        return;
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $part) !== 1 || (int)$part[1] < 1000 || !checkdate((int)$part[2], (int)$part[3], (int)$part[1])) {
        throw new BMS_Api_Exception('date must be a day of the calendar, written YYYY-MM-DD.', 422, 'invalid_date');
    }
    if ($targetStatus !== 'scheduled' && $date > (new DateTimeImmutable('tomorrow', bms_site_timezone()))->format('Y-m-d')) {
        throw new BMS_Api_Exception('date can\'t be a day to come. To publish a post later, send scheduled_at.', 422, 'invalid_date');
    }
}

/**
 * The UTC time of the site's time $value in a request's scheduled_at, which
 * has to be one the calendar and the database have.
 */
function bms_api_scheduled_at_utc(string $value): string
{
    $written = str_replace('T', ' ', trim($value));
    if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}(?::\d{2})?$/D', $written) === 1) {
        try {
            $real = (new DateTimeImmutable($written, bms_utc_timezone()))->format(strlen($written) > 16 ? 'Y-m-d H:i:s' : 'Y-m-d H:i') === $written;
        } catch (Throwable $e) {
            $real = false;
        }
        if (!$real) {
            throw new BMS_Api_Exception('scheduled_at must be a day and time of the calendar.', 422, 'invalid_scheduled_at');
        }
    }
    try {
        $utc = (string)bms_scheduled_input_to_utc($value);
    } catch (RuntimeException $e) {
        throw bms_api_refused($e, 'invalid_scheduled_at');
    }
    // The last days of the year 9999 are past it in UTC.
    if (strlen($utc) > 19) {
        throw new BMS_Api_Exception('scheduled_at must be before the year 10000.', 422, 'invalid_scheduled_at');
    }
    return $utc;
}

function bms_api_string_field(array $payload, array $keys, int $limit = 255): string
{
    foreach ($keys as $key) {
        if (array_key_exists($key, $payload)) {
            $value = trim((string)$payload[$key]);
            if ($limit > 0 && bms_text_length($value) > $limit) {
                $value = bms_text_substr($value, 0, $limit);
            }
            return $value;
        }
    }
    return '';
}

function bms_api_alt_text(array $payload, array $keys): string
{
    try {
        return bms_media_validate_alt_text(bms_api_string_field($payload, $keys, 0));
    } catch (InvalidArgumentException $e) {
        throw bms_api_refused($e, 'alt_text_invalid');
    }
}

/**
 * The Markdown that shows the library item $media in a post, at $url: an
 * image with the alt text $altText, and any other file as Media in Admin
 * writes it (bms_media_markdown()), a link the page makes a player of.
 */
function bms_api_media_markdown(array $media, string $url, string $altText): string
{
    $mime = bms_media_mime_type($media);
    if ($mime !== '' && !bms_media_is_image_item($media)) {
        return bms_media_markdown(['alt_text' => $altText] + $media);
    }
    return '![' . bms_api_markdown_alt_text($altText) . '](' . $url . ')';
}

/**
 * $text as the alt text of an image in the Markdown the API writes, on one
 * line. Markdown has no escape for a bracket in alt text, so [ and ] are
 * written as ( and ), and a ` that would begin code as an apostrophe: the
 * image shows, with that alt text. The media item keeps its alt text as it
 * is.
 */
function bms_api_markdown_alt_text(string $text): string
{
    $text = trim(str_replace(["\r", "\n"], ' ', $text));
    $text = preg_replace('/\s+/', ' ', $text) ?? '';
    $text = str_replace(['[', ']', '`'], ['(', ')', "'"], $text);
    return $text !== '' ? $text : 'Uploaded image';
}

function bms_api_media_response(array $media): array
{
    $publicPath = trim((string)($media['public_path'] ?? ''));
    $url = $publicPath !== '' ? bms_site_url($publicPath) : '';
    $altText = trim((string)($media['alt_text'] ?? ''));
    $privacy = bms_media_privacy_status($media);
    return [
        'media_id' => (int)($media['id'] ?? 0),
        'url' => $url,
        'public_path' => $publicPath,
        'filename' => (string)($media['filename'] ?? ''),
        'original_filename' => (string)($media['original_filename'] ?? ''),
        'mime_type' => (string)($media['mime_type'] ?? ''),
        'file_size' => (int)($media['file_size'] ?? 0),
        'width' => isset($media['width']) ? (int)$media['width'] : null,
        'height' => isset($media['height']) ? (int)$media['height'] : null,
        'alt_text' => $altText,
        'caption' => (string)($media['caption'] ?? ''),
        'privacy_status' => (string)($privacy['status'] ?? ''),
        'privacy_label' => (string)($privacy['label'] ?? ''),
        'privacy_note' => (string)($privacy['note'] ?? ''),
        'markdown' => bms_api_media_markdown($media, $url, $altText),
        'edit_url' => bms_site_url('admin/media-edit.php?id=' . urlencode((string)($media['id'] ?? ''))),
    ];
}

/**
 * A temporary file for an upload this request received, in the system's
 * temporary folder, or '' when none could be made. It is removed when the
 * request ends, however it ends: after the answer, after an error that
 * stops the script, or when the client has gone away.
 * bms_api_remove_temp_file() removes it as soon as it is no longer needed.
 */
function bms_api_temp_file(): string
{
    $path = tempnam(sys_get_temp_dir(), 'bms-api-media-');
    if ($path === false) {
        return '';
    }
    register_shutdown_function('bms_api_remove_temp_file', $path);
    return $path;
}

/** Remove a file of bms_api_temp_file(), if it is still there. */
function bms_api_remove_temp_file(string $path): void
{
    if ($path !== '' && is_file($path)) {
        @unlink($path);
    }
}

function bms_api_uploaded_file_from_json_payload(array $payload): array
{
    $filename = bms_api_string_field($payload, ['filename', 'name', 'original_filename'], 0);
    if ($filename === '') {
        throw new BMS_Api_Exception('Media filename is required for JSON uploads.', 422, 'media_filename_required');
    }
    $base64 = trim((string)($payload['content_base64'] ?? $payload['file_base64'] ?? $payload['data_base64'] ?? $payload['data'] ?? ''));
    if ($base64 === '') {
        throw new BMS_Api_Exception('Base64 image content is required for JSON uploads.', 422, 'media_content_required');
    }
    if (preg_match('#^data:([^;,]+);base64,(.+)$#s', $base64, $match) === 1) {
        $base64 = trim((string)$match[2]);
    }
    $base64 = preg_replace('/\s+/', '', $base64) ?? '';
    $limitBytes = bms_current_media_upload_limit_bytes();
    if (strlen($base64) > (int)ceil($limitBytes * 1.5) + 1024) {
        throw new BMS_Api_Exception('Media file is too large. Keep uploads under ' . bms_format_bytes($limitBytes, 'tenths') . '.', 413, 'media_too_large');
    }
    $binary = base64_decode($base64, true);
    if ($binary === false || $binary === '') {
        throw new BMS_Api_Exception('Base64 image content could not be decoded.', 400, 'invalid_media_base64');
    }
    if (strlen($binary) > $limitBytes) {
        throw new BMS_Api_Exception('Media file is too large. Keep uploads under ' . bms_format_bytes($limitBytes, 'tenths') . '.', 413, 'media_too_large');
    }
    $tmp = bms_api_temp_file();
    if ($tmp === '' || file_put_contents($tmp, $binary) === false) {
        bms_api_remove_temp_file($tmp);
        throw new BMS_Api_Exception('Could not prepare the media upload.', 500, 'media_temp_failed');
    }
    return [
        'name' => $filename,
        'type' => '',
        'tmp_name' => $tmp,
        'error' => UPLOAD_ERR_OK,
        'size' => strlen($binary),
        '_bms_api_tmp' => true,
    ];
}

/**
 * The file of a media upload: a multipart upload's file, or with $payload,
 * a JSON upload's (bms_api_uploaded_file_from_json_payload()). A request
 * without either, such as a multipart upload with no file or with its file
 * field left empty, is refused with media_file_required, and one that PHP
 * dropped whole for its size with payload_too_large.
 */
function bms_api_uploaded_file_from_request(?array $payload = null): array
{
    foreach (['media_file', 'file', 'media', 'image'] as $key) {
        if (is_array($_FILES[$key]['error'] ?? null)) {
            throw new BMS_Api_Exception($key . ' must be one file.', 422, 'invalid_field');
        }
        if (isset($_FILES[$key]) && is_array($_FILES[$key]) && ($_FILES[$key]['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_NO_FILE) {
            return $_FILES[$key];
        }
    }
    if (is_array($payload)) {
        return bms_api_uploaded_file_from_json_payload($payload);
    }
    $limit = (int)bms_php_ini_bytes((string)ini_get('post_max_size'));
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($_POST === [] && $_FILES === [] && $limit > 0 && $length > $limit) {
        throw new BMS_Api_Exception('The request is too large: it has ' . bms_format_bytes($length, 'tenths') . ' with its image, and this server takes ' . bms_format_bytes($limit, 'tenths') . '.', 413, 'payload_too_large');
    }
    throw new BMS_Api_Exception('Image upload file is required.', 422, 'media_file_required');
}

function bms_api_placeholder_guard_text(array $payload, array $file): string
{
    $parts = [
        (string)($file['name'] ?? ''),
        bms_api_string_field($payload, ['filename', 'name', 'original_filename'], 255),
        bms_api_alt_text($payload, ['alt_text', 'alt', 'description']),
        bms_api_string_field($payload, ['caption'], 500),
    ];
    return strtolower(implode(' ', array_filter($parts, static fn($value) => trim((string)$value) !== '')));
}

function bms_api_reject_placeholder_media_upload(array $payload, array $file): void
{
    $tmp = (string)($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_file($tmp)) {
        return;
    }

    $size = (int)($file['size'] ?? filesize($tmp) ?: 0);
    $hash = hash_file('sha256', $tmp) ?: '';
    $text = bms_api_placeholder_guard_text($payload, $file);
    $looksNamedPlaceholder = preg_match('/\b(placeholder|sample|dummy|fake)[\w.-]*\.(png|jpe?g|gif|webp)\b/i', $text) === 1
        || preg_match('/\bplaceholder image\b/i', $text) === 1
        || preg_match('/\bplaceholder media upload\b/i', $text) === 1;
    $isKnownOnePixelPlaceholder = hash_equals('4b5c5c92cec3b23e6a294fc0eea43234ef5126c5a64f4c6c531ac8430ab0b844', $hash);
    $isTinyImage = false;
    if ($size > 0 && $size <= 128) {
        $dimensions = @getimagesize($tmp);
        if (is_array($dimensions)) {
            $width = (int)($dimensions[0] ?? 0);
            $height = (int)($dimensions[1] ?? 0);
            $isTinyImage = $width <= 1 && $height <= 1;
        }
    }

    if ($isKnownOnePixelPlaceholder || ($looksNamedPlaceholder && $isTinyImage)) {
        throw new BMS_Api_Exception('Placeholder media was rejected. Upload a real image, import a public image URL, or reference an existing Bonumark media ID.', 422, 'placeholder_media_rejected');
    }
}

/** Refuse a file name the media library can't keep: one that is not UTF-8, or is longer than 255 characters. */
function bms_api_check_file_name(string $name): void
{
    $problem = preg_match('//u', $name) !== 1 ? 'UTF-8 text' : (bms_text_length($name) > 255 ? '255 characters or fewer' : '');
    if ($problem !== '') {
        throw new BMS_Api_Exception('The file name of the image must be ' . $problem . '.', 422, 'invalid_field');
    }
}

/**
 * Check an image upload or import as storing it will, without storing it:
 * remote uploads are on, the library can keep the file's name, the file is no known placeholder, its alt text is
 * valid, and the media library takes it as an image. Returns the file as
 * the media library reads it (bms_media_validate_upload()), with the alt
 * text and caption it will be stored with.
 *
 * @return array{valid:array<string,mixed>,alt_text:string,caption:string}
 */
function bms_api_check_remote_media(array $payload, array $file): array
{
    if (!bms_api_remote_media_upload_enabled()) {
        throw new BMS_Api_Exception('Remote media uploads are disabled.', 403, 'remote_media_upload_disabled');
    }
    bms_api_check_file_name((string)($file['name'] ?? ''));
    bms_api_reject_placeholder_media_upload($payload, $file);
    $altText = bms_api_alt_text($payload, ['alt_text', 'alt', 'description']);
    $caption = bms_api_string_field($payload, ['caption'], 500);
    try {
        $valid = bms_media_validate_upload($file, true, true);
        if (!str_starts_with((string)$valid['mime'], 'image/')) {
            throw new RuntimeException('This upload must be an image file.');
        }
    } catch (RuntimeException|InvalidArgumentException $e) {
        throw bms_api_refused($e, 'media_upload_invalid');
    }
    return ['valid' => $valid, 'alt_text' => $altText, 'caption' => $caption];
}

/**
 * Store an upload or import for $token. The item records the token that
 * stored it, in the row it is stored with, so that token can embed it
 * without media:read (bms_api_media_reference_record()), and the owner's
 * posts never find it by the name it was uploaded with
 * (bms_media_name_rule()). Before migration 0043 has run, no token is
 * recorded, and only a token with media:read can embed the item.
 */
function bms_api_create_remote_media(array $payload, array $token, array $file): array
{
    $checked = bms_api_check_remote_media($payload, $file);
    $uploadedBy = bms_api_token_author_id($token);
    try {
        $media = bms_media_upload($file, $checked['alt_text'], $checked['caption'], [
            'image_only' => true,
            'uploaded_by' => $uploadedBy,
            'api_token_id' => (int)($token['id'] ?? 0),
        ]);
    } catch (RuntimeException|InvalidArgumentException $e) {
        throw bms_api_refused($e, 'media_upload_invalid');
    }
    return bms_api_media_response($media);
}

/** The most one token stores in 24 hours, in bytes: its images as they are kept, with their smaller sizes. */
const BMS_API_MEDIA_BYTES_A_DAY = 1024 * 1024 * 1024;

/**
 * The bytes the library items $token stored in the last 24 hours take, their
 * smaller sizes included; an item deleted for good takes none. 0 before
 * migration 0043, which has items record their token.
 */
function bms_api_media_bytes_stored(array $token): int
{
    $tokenId = (int)($token['id'] ?? 0);
    if ($tokenId < 1 || !bms_media_api_token_ready()) {
        return 0;
    }
    $stmt = bms_db()->prepare('SELECT COALESCE(SUM(' . bms_api_media_bytes_sql() . '), 0) FROM ' . bms_table('media') . ' WHERE api_token_id = ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY)');
    $stmt->execute([$tokenId]);
    return (int)$stmt->fetchColumn();
}

/** The bytes a row of the media table takes: its file's, and its smaller sizes' as the upload recorded them. */
function bms_api_media_bytes_sql(): string
{
    $sizes = array_map(static fn(string $label): string => "COALESCE(JSON_EXTRACT(image_variants_json, '$." . $label . ".file_size'), 0)", array_keys(bms_media_upload_derivative_widths()));
    return 'file_size + CASE WHEN JSON_VALID(image_variants_json) = 1 THEN ' . implode(' + ', $sizes) . ' ELSE 0 END';
}

/**
 * Refuse with media_daily_limit when $bytes more would bring what $token
 * stored in a day over BMS_API_MEDIA_BYTES_A_DAY. The answer says when enough
 * of it will be a day old. $stored is bms_api_media_bytes_stored(), when the
 * caller has it. Requests at the same moment don't see each other's files.
 */
function bms_api_check_media_allowance(array $token, int $bytes, ?int $stored = null): void
{
    $over = ($stored ?? bms_api_media_bytes_stored($token)) + max(1, $bytes) - BMS_API_MEDIA_BYTES_A_DAY;
    if ($over <= 0) {
        return;
    }
    $wait = 86400;
    $after = 0;
    $stmt = bms_db()->prepare('SELECT id, ' . bms_api_media_bytes_sql() . ' AS bytes, TIMESTAMPDIFF(SECOND, created_at, NOW()) AS age FROM ' . bms_table('media') . ' WHERE api_token_id = ? AND id > ? AND created_at > DATE_SUB(NOW(), INTERVAL 1 DAY) ORDER BY id LIMIT 200');
    do {
        $stmt->execute([(int)($token['id'] ?? 0), $after]);
        $rows = $stmt->fetchAll();
        foreach ($rows as $row) {
            $after = (int)$row['id'];
            $over -= (int)$row['bytes'];
            if ($over <= 0) {
                $wait = max(1, 86401 - (int)$row['age']);
                break 2;
            }
        }
    } while ($rows !== []);
    throw new BMS_Api_Exception('A token can store ' . bms_format_bytes(BMS_API_MEDIA_BYTES_A_DAY) . ' of media in a day, and this would go past it. Send it again later.', 429, 'media_daily_limit', null, $wait);
}

/**
 * Whether a token may embed a media item: any item with media:read, and
 * otherwise only one it uploaded itself, through the media endpoints or a
 * post's own uploads and imports.
 */
function bms_api_token_may_embed_media(array $token, array $media): bool
{
    if (in_array('media:read', bms_api_normalize_scopes($token['scopes'] ?? $token['scopes_json'] ?? []), true)) {
        return true;
    }
    $tokenId = (int)($token['id'] ?? 0);
    return $tokenId > 0 && (int)($media['api_token_id'] ?? 0) === $tokenId;
}

function bms_api_remote_media_import_url(array $payload): string
{
    $url = bms_api_string_field($payload, ['image_url', 'media_import_url', 'remote_image_url', 'source_url', 'url'], 2048);
    if ($url === '') {
        throw new BMS_Api_Exception('Public image URL is required for media import.', 422, 'media_import_url_required');
    }
    if (!bms_import_is_remote_http_url($url)) {
        throw new BMS_Api_Exception('Media import URL must be an HTTP or HTTPS image URL.', 422, 'invalid_media_import_url');
    }
    if (!bms_import_remote_image_url_is_safe($url)) {
        throw new BMS_Api_Exception('Media import URL was rejected for safety.', 422, 'unsafe_media_import_url');
    }
    return $url;
}

/** How long the images one request imports may take to arrive, all together, in seconds. */
const BMS_API_IMPORT_SECONDS = 20;
/** How many requests may wait for images from other servers at the same moment. */
const BMS_API_IMPORT_PLACES = 2;

/**
 * What $work returns, given the moment by which the images it downloads
 * have to be here, a microtime(true). A request that imports waits for other
 * servers, and a slow one holds it up as long as it may, so
 * BMS_API_IMPORT_PLACES requests at most import at the same moment and the
 * site goes on answering the others: the next one is refused at once with
 * media_import_busy, before it has done anything. The places are database
 * locks, which end with the request.
 */
function bms_api_with_import_place(callable $work): mixed
{
    $pdo = bms_db();
    $lock = '';
    for ($place = 1; $lock === '' && $place <= BMS_API_IMPORT_PLACES; $place++) {
        $name = $pdo->quote('bms_api_import_' . substr(hash('sha256', (string)(bms_db_config()['name'] ?? '') . '|' . bms_table_prefix() . '|' . $place), 0, 32));
        $lock = (int)$pdo->query('SELECT GET_LOCK(' . $name . ', 0)')->fetchColumn() === 1 ? $name : '';
    }
    if ($lock === '') {
        throw new BMS_Api_Exception('Other images are being imported. Try again in a moment.', 429, 'media_import_busy', null, BMS_API_IMPORT_SECONDS);
    }
    try {
        return $work(microtime(true) + BMS_API_IMPORT_SECONDS);
    } finally {
        try {
            $pdo->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
        } catch (Throwable $e) {
            // The connection is gone, and the lock with it.
        }
    }
}

/**
 * Download the image an import names into a temporary file, by $deadline
 * (bms_api_with_import_place()). Returns the file, as an upload's, and the
 * URL; bms_api_remove_temp_file() removes the file, as does the end of the
 * request.
 *
 * @return array{file:array<string,mixed>,url:string}
 */
function bms_api_download_remote_media(array $payload, float $deadline): array
{
    if (!bms_api_remote_media_upload_enabled()) {
        throw new BMS_Api_Exception('Remote media imports are disabled.', 403, 'remote_media_upload_disabled');
    }
    $url = bms_api_remote_media_import_url($payload);
    $filename = bms_api_string_field($payload, ['filename'], 0);
    bms_api_check_file_name($filename);
    try {
        $download = bms_import_download_remote_image($url, null, null, $deadline);
    } catch (RuntimeException|InvalidArgumentException $e) {
        throw bms_api_refused($e, 'media_import_failed');
    }
    $path = (string)($download['path'] ?? '');
    if ($path !== '') {
        register_shutdown_function('bms_api_remove_temp_file', $path);
    }
    return [
        'file' => [
            'name' => $filename !== '' ? $filename : (string)($download['filename'] ?? 'imported-image'),
            'type' => (string)($download['mime'] ?? ''),
            'tmp_name' => $path,
            'error' => UPLOAD_ERR_OK,
            'size' => (int)($download['size'] ?? 0),
            '_bms_api_tmp' => true,
        ],
        'url' => $url,
    ];
}

function bms_api_import_remote_media(array $payload, array $token): array
{
    $stored = bms_api_media_bytes_stored($token);
    bms_api_check_media_allowance($token, 0, $stored);
    $download = bms_api_with_import_place(static fn(float $deadline): array => bms_api_download_remote_media($payload, $deadline));
    try {
        bms_api_check_media_allowance($token, (int)$download['file']['size'], $stored);
        $media = bms_api_create_remote_media($payload, $token, $download['file']);
        $media['source_url'] = $download['url'];
        return $media;
    } finally {
        bms_api_remove_temp_file((string)$download['file']['tmp_name']);
    }
}


function bms_api_payload_media_reference_items(array $payload): array
{
    $items = [];

    $pushItem = static function (array $item) use (&$items): void {
        $items[] = $item;
    };

    if (isset($payload['media_items']) && is_array($payload['media_items'])) {
        foreach ($payload['media_items'] as $item) {
            if (is_array($item)) {
                $pushItem($item);
            }
        }
    }

    $singleId = (int)($payload['media_id'] ?? 0);
    if ($singleId > 0) {
        $pushItem(['media_id' => $singleId]);
    }
    if (isset($payload['media_ids']) && is_array($payload['media_ids'])) {
        foreach ($payload['media_ids'] as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $pushItem(['media_id' => $id]);
            }
        }
    }

    $singleUrl = trim((string)($payload['media_url'] ?? $payload['public_path'] ?? ''));
    if ($singleUrl !== '') {
        $pushItem(['media_url' => $singleUrl]);
    }
    foreach (['media_urls', 'public_paths'] as $key) {
        if (isset($payload[$key]) && is_array($payload[$key])) {
            foreach ($payload[$key] as $url) {
                $url = trim((string)$url);
                if ($url !== '') {
                    $pushItem(['media_url' => $url]);
                }
            }
        }
    }

    return $items;
}

function bms_api_payload_media_uploads(array $payload): array
{
    $uploads = [];
    if (isset($payload['media_upload']) && is_array($payload['media_upload'])) {
        $uploads[] = $payload['media_upload'];
    }
    if (isset($payload['media_uploads']) && is_array($payload['media_uploads'])) {
        foreach ($payload['media_uploads'] as $entry) {
            if (is_array($entry)) {
                $uploads[] = $entry;
            }
        }
    }
    return $uploads;
}

function bms_api_payload_media_imports(array $payload): array
{
    $imports = [];
    if (isset($payload['media_import']) && is_array($payload['media_import'])) {
        $imports[] = $payload['media_import'];
    }
    if (isset($payload['media_imports']) && is_array($payload['media_imports'])) {
        foreach ($payload['media_imports'] as $entry) {
            if (is_array($entry)) {
                $imports[] = $entry;
            } elseif (is_string($entry) && trim($entry) !== '') {
                $imports[] = ['image_url' => trim($entry)];
            }
        }
    }
    foreach (['image_url', 'media_import_url', 'remote_image_url'] as $key) {
        if (isset($payload[$key]) && trim((string)$payload[$key]) !== '') {
            $imports[] = [
                'image_url' => trim((string)$payload[$key]),
                'alt_text' => bms_api_alt_text($payload, ['alt_text', 'alt', 'description']),
                'caption' => bms_api_string_field($payload, ['caption'], 500),
            ];
            break;
        }
    }
    return $imports;
}

function bms_api_payload_has_media_uploads(array $payload): bool
{
    return bms_api_payload_media_uploads($payload) !== [] || bms_api_payload_media_imports($payload) !== [];
}

function bms_api_media_embed_position(array $payload): string
{
    $position = strtolower(trim((string)($payload['media_position'] ?? $payload['embed_position'] ?? 'after')));
    return $position === 'before' ? 'before' : 'after';
}

function bms_api_media_display_mode(array $payload): string
{
    $mode = strtolower(trim((string)($payload['media_display'] ?? 'inline')));
    if ($mode === '') {
        $mode = 'inline';
    }
    if (!in_array($mode, ['inline', 'gallery'], true)) {
        throw new BMS_Api_Exception('media_display must be inline or gallery.', 422, 'invalid_media_display');
    }
    return $mode;
}

/**
 * The media library item a post's reference names, by its id or address.
 * An item the token may not embed (bms_api_token_may_embed_media()) is
 * refused as one that does not exist.
 */
function bms_api_media_reference_record(array $item, array $token): array
{
    $mediaId = (int)($item['media_id'] ?? 0);
    if ($mediaId > 0) {
        $media = bms_media_find($mediaId);
        if (!is_array($media) || bms_media_is_trashed($media) || !bms_api_token_may_embed_media($token, $media)) {
            throw new BMS_Api_Exception('Referenced media ID was not found.', 422, 'media_reference_not_found');
        }
        return $media;
    }

    $value = trim((string)($item['media_url'] ?? $item['url'] ?? $item['public_path'] ?? ''));
    if ($value === '') {
        throw new BMS_Api_Exception('Media reference must include a media_id or media_url.', 422, 'invalid_media_reference');
    }

    $publicPath = str_starts_with($value, 'media/') ? $value : bms_media_public_relative_from_url($value);
    if ($publicPath === '') {
        throw new BMS_Api_Exception('Media URL must point to an existing Bonumark media item.', 422, 'invalid_media_reference');
    }

    $media = bms_media_find_by_public_path($publicPath);
    if (!is_array($media) || bms_media_is_trashed($media) || !bms_api_token_may_embed_media($token, $media)) {
        throw new BMS_Api_Exception('Referenced media URL was not found.', 422, 'media_reference_not_found');
    }
    return $media;
}

function bms_api_media_embed_item_from_record(array $media, string $source = 'library', string $altOverride = '', string $captionOverride = ''): array
{
    $item = bms_api_media_response($media);
    if ($altOverride !== '') {
        $item['alt_text'] = $altOverride;
        $item['markdown'] = bms_api_media_markdown($media, (string)$item['url'], $altOverride);
    }
    if ($captionOverride !== '') {
        $item['caption'] = $captionOverride;
    }
    $item['source'] = $source;
    return $item;
}

/**
 * The media a post request embeds, checked before anything is stored;
 * bms_api_store_embedded_media() stores it. The display mode and the number
 * of items are checked, at most four inline as in a gallery; each library
 * item the request references is found, among the items the token may
 * embed; and each upload and import is read into a temporary file and
 * checked as the media library will check it. A request refused for any of
 * them stores nothing. Each item holds an embed: a library item's, ready to
 * use, or the one an upload or import will have, at an address of the
 * length its stored file will have. An upload or import also holds its file
 * and payload; bms_api_remove_temp_file() removes each file, as does the
 * end of the request.
 *
 * @return array{display:string,position:string,items:list<array<string,mixed>>}
 */
function bms_api_embedded_media_plan(array $payload, array $token): array
{
    $display = bms_api_media_display_mode($payload);
    $referenceItems = bms_api_payload_media_reference_items($payload);
    $uploadItems = bms_api_payload_media_uploads($payload);
    $importItems = bms_api_payload_media_imports($payload);
    $requestedCount = count($referenceItems) + count($uploadItems) + count($importItems);
    if ($display === 'gallery' && $requestedCount < 1) {
        throw new BMS_Api_Exception('Gallery mode requires at least one image.', 422, 'media_gallery_required');
    }
    if ($requestedCount > 4) {
        throw $display === 'gallery'
            ? new BMS_Api_Exception('Photo galleries support up to four images.', 422, 'media_gallery_limit')
            : new BMS_Api_Exception('A post can embed up to four media items.', 422, 'media_limit');
    }

    $items = [];
    $seen = [];
    foreach ($referenceItems as $item) {
        $media = bms_api_media_reference_record($item, $token);
        // A gallery shows the words the library has for a picture, so the answer gives those.
        $embed = bms_api_media_embed_item_from_record(
            $media,
            'library',
            $display === 'gallery' ? '' : bms_api_alt_text($item, ['alt_text', 'alt']),
            $display === 'gallery' ? '' : bms_api_string_field($item, ['caption'], 500)
        );
        $key = 'id:' . (string)$embed['media_id'];
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        // An upload or import is always an image.
        if ($display === 'gallery' && (!str_starts_with(strtolower(trim((string)$embed['mime_type'])), 'image/') || trim((string)$embed['public_path']) === '')) {
            throw new BMS_Api_Exception('Photo galleries can contain image media only.', 422, 'media_gallery_images_only');
        }
        $items[] = ['embed' => $embed];
    }

    // What this post would store is counted before any of it is, and before
    // an image is asked for from another server.
    $stored = $uploadItems !== [] || $importItems !== [] ? bms_api_media_bytes_stored($token) : 0;
    $count = static function (int $bytes) use ($token, &$stored): void {
        bms_api_check_media_allowance($token, $bytes, $stored);
        $stored += $bytes;
    };
    $planned = false;
    try {
        foreach ($uploadItems as $uploadPayload) {
            $file = bms_api_uploaded_file_from_json_payload($uploadPayload);
            $count((int)$file['size']);
            $items[] = ['payload' => $uploadPayload, 'file' => $file, 'source' => 'uploaded', 'url' => ''];
            $items[array_key_last($items)]['embed'] = bms_api_planned_embed($uploadPayload, $file, 'uploaded');
        }
        if ($importItems !== []) {
            $count(0);
            bms_api_with_import_place(static function (float $deadline) use ($importItems, $count, &$items): void {
                foreach ($importItems as $importPayload) {
                    $download = bms_api_download_remote_media($importPayload, $deadline);
                    $count((int)$download['file']['size']);
                    $items[] = ['payload' => $importPayload, 'file' => $download['file'], 'source' => 'imported', 'url' => $download['url']];
                    $items[array_key_last($items)]['embed'] = bms_api_planned_embed($importPayload, $download['file'], 'imported');
                }
            });
        }
        $planned = true;
    } finally {
        if (!$planned) {
            bms_api_remove_planned_files($items);
        }
    }

    return [
        'display' => $display,
        'position' => bms_api_media_embed_position($payload),
        'items' => $items,
    ];
}

/**
 * The embed an upload or import will have once stored, after checking it
 * (bms_api_check_remote_media()): its alt text, caption and type, at an
 * address of the length its stored file will have.
 */
function bms_api_planned_embed(array $payload, array $file, string $source): array
{
    $checked = bms_api_check_remote_media($payload, $file);
    $valid = $checked['valid'];
    $altText = trim($checked['alt_text']) !== '' ? trim($checked['alt_text']) : 'Uploaded image';
    // Named as bms_media_unique_relative_path() names a stored file.
    $publicPath = 'media/' . date('Y/m') . '/bms-' . str_repeat('0', 24) . '.' . strtolower((string)$valid['extension']);
    return bms_api_media_response([
        'public_path' => $publicPath,
        'mime_type' => (string)$valid['mime'],
        'alt_text' => $altText,
        'caption' => trim($checked['caption']),
    ]) + ['source' => $source];
}

/** Remove the temporary files of the uploads and imports of a plan of bms_api_embedded_media_plan(). */
function bms_api_remove_planned_files(array $items): void
{
    foreach ($items as $item) {
        if (!empty($item['file']['_bms_api_tmp'])) {
            bms_api_remove_temp_file((string)($item['file']['tmp_name'] ?? ''));
        }
    }
}

/**
 * The Markdown of the inline media of $items, each embed's Markdown with
 * its caption, as a post's body takes it.
 */
function bms_api_embedded_media_markdown(array $items): string
{
    $markdownList = [];
    foreach ($items as $item) {
        $markdown = trim((string)($item['markdown'] ?? ''));
        if ($markdown !== '') {
            $caption = trim((string)($item['caption'] ?? ''));
            if ($caption !== '') {
                $markdown .= "\n\n" . $caption;
            }
            $markdownList[] = $markdown;
        }
    }
    return implode("\n\n", $markdownList);
}

/**
 * Store the uploads and imports of a plan of bms_api_embedded_media_plan()
 * and return the post's embedded media: its items, in the plan's order,
 * with the gallery or the Markdown they make. When one cannot be stored,
 * those stored before it are removed (bms_api_remove_embedded_media()).
 * The plan's files are removed either way.
 */
function bms_api_store_embedded_media(array $plan, array $token): array
{
    $embedded = [];
    $stored = false;
    try {
        foreach ($plan['items'] as $item) {
            if (!isset($item['file'])) {
                $embedded[] = $item['embed'];
                continue;
            }
            $media = bms_api_create_remote_media((array)$item['payload'], $token, (array)$item['file']);
            if ((string)$item['source'] === 'imported') {
                $media['source_url'] = (string)$item['url'];
            }
            $media['source'] = (string)$item['source'];
            $embedded[] = $media;
        }
        $stored = true;
    } finally {
        if (!$stored) {
            bms_api_remove_embedded_media($embedded);
        }
        bms_api_remove_planned_files($plan['items']);
    }

    if ($plan['display'] === 'gallery') {
        return [
            'items' => $embedded,
            'gallery' => bms_normalize_media_gallery(array_map(static fn(array $item): string => trim((string)($item['public_path'] ?? '')), $embedded)),
            'markdown' => '',
            'position' => $plan['position'],
            'display' => 'gallery',
        ];
    }
    return [
        'items' => $embedded,
        'gallery' => [],
        'markdown' => bms_api_embedded_media_markdown($embedded),
        'position' => $plan['position'],
        'display' => 'inline',
    ];
}

/**
 * Remove the media a request stored for a post that was then not saved:
 * the uploads and imports among $items, embeds of
 * bms_api_store_embedded_media(). Library items stay.
 */
function bms_api_remove_embedded_media(array $items): void
{
    foreach ($items as $item) {
        if (!in_array((string)($item['source'] ?? ''), ['uploaded', 'imported'], true)) {
            continue;
        }
        try {
            $media = bms_media_find((int)($item['media_id'] ?? 0));
            if (is_array($media)) {
                bms_media_remove_stored($media);
            }
        } catch (Throwable $e) {
            bms_log_lookup_failure('bms_api_remove_embedded_media', $e);
        }
    }
}

/**
 * Content sent through the Remote API names a Media Library file only by
 * the file's stored name or its /media/ address (bms_media_name_rule()),
 * the rule a post the API creates is shown by for as long as it exists
 * (bms_content_with_media_names()). A body whose images would show a
 * library file by another name, the name any file was uploaded with
 * included, is refused before anything is saved. The check reads the
 * whole body a post will be saved with: the content, and each embed's
 * caption (bms_api_check_remote_post_body()).
 */
function bms_api_check_media_names(string $body): void
{
    if ($body === '' || (stripos($body, '![') === false && stripos($body, '<img') === false && stripos($body, '&lt;img') === false)) {
        return;
    }
    // The post's page, the feed and ActivityPub show the body without its
    // first heading, and a first line of just "#" goes with the line after
    // it, which can be the line that opens a code block. So a body that can
    // begin with one, which HTML or an entity before it doesn't rule out, is
    // checked both as those show it and as it is written, whole. Any other
    // reads the same both ways.
    $first = preg_replace('/\A(?:\s|\xC2\xA0)++/', '', $body) ?? $body;
    foreach (in_array($first[0] ?? '', ['#', '<', '&'], true) ? [false, true] : [false] as $stripFirstH1) {
        if (bms_media_shows_other_names(static fn(): string => bms_markdown_to_html($body, $stripFirstH1))) {
            throw new BMS_Api_Exception('Images in the content must name media library files by their /media/ address or stored file name.', 422, 'media_name_not_allowed');
        }
    }
}

function bms_api_body_with_embedded_media(string $body, string $mediaMarkdown, string $position = 'after'): string
{
    $body = trim($body);
    $mediaMarkdown = trim($mediaMarkdown);
    if ($mediaMarkdown === '') {
        return $body;
    }
    if ($body === '') {
        return $mediaMarkdown;
    }
    return $position === 'before'
        ? $mediaMarkdown . "\n\n" . $body
        : $body . "\n\n" . $mediaMarkdown;
}


function bms_api_query_integer(string $key, int $default, int $minimum, int $maximum): int
{
    $value = $_GET[$key] ?? $default;
    if (is_array($value) || filter_var($value, FILTER_VALIDATE_INT) === false) {
        throw new BMS_Api_Exception($key . ' must be an integer.', 422, 'invalid_' . $key);
    }
    return max($minimum, min($maximum, (int)$value));
}

function bms_api_query_choice(string $key, array $allowed, string $default): string
{
    $value = strtolower(trim((string)($_GET[$key] ?? $default)));
    if (!in_array($value, $allowed, true)) {
        throw new BMS_Api_Exception($key . ' has an unsupported value.', 422, 'invalid_' . $key);
    }
    return $value;
}

function bms_api_utc_datetime(mixed $value): string
{
    $value = trim((string)$value);
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return '';
    }
    try {
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('UTC'))->format(DateTimeInterface::ATOM);
    } catch (Throwable $e) {
        return '';
    }
}

/**
 * A post's published_at as the API gives it, in UTC. A post published
 * before the site's upgrade to v0.5.23 stored the time on the site's clock,
 * and is read on that clock, as its page reads it
 * (bms_stream_published_at_is_utc()); every later post stored it in UTC.
 */
function bms_api_published_at(array $page): string
{
    $value = trim((string)($page['published_at'] ?? ''));
    if ($value === '' || str_starts_with($value, '0000-00-00')) {
        return '';
    }
    try {
        $timezone = bms_stream_published_at_is_utc($page) ? bms_utc_timezone() : bms_site_timezone();
        return (new DateTimeImmutable($value, $timezone))->setTimezone(bms_utc_timezone())->format(DateTimeInterface::ATOM);
    } catch (Throwable $e) {
        return '';
    }
}

function bms_api_modified_after_utc(): string
{
    $value = $_GET['modified_after'] ?? '';
    $refusal = new BMS_Api_Exception('modified_after must be a valid date or ISO-8601 timestamp.', 422, 'invalid_modified_after');
    if (!is_string($value)) {
        throw $refusal;
    }
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    // In an address a "+" is a space: the offset of a time as this API writes
    // it, 2026-12-29T01:01:21+00:00, arrives with one before it.
    $value = preg_replace('/(T\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?) (\d{2}:?\d{2})$/D', '$1+$2', $value) ?? $value;
    try {
        $date = new DateTimeImmutable($value, new DateTimeZone('UTC'));
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    } catch (Throwable $e) {
        throw $refusal;
    }
}

function bms_api_stream_post_terms_map(array $postIds): array
{
    $postIds = array_values(array_unique(array_filter(array_map('intval', $postIds), static fn(int $id): bool => $id > 0)));
    if (!$postIds) {
        return [];
    }
    $result = [];
    $params = [];
    $placeholders = [];
    foreach ($postIds as $index => $postId) {
        $result[$postId] = ['category' => null, 'tags' => []];
        $key = 'post_' . $index;
        $placeholders[] = ':' . $key;
        $params[$key] = $postId;
    }
    $stmt = bms_db()->prepare(
        'SELECT pt.post_id, t.id, t.term_type, t.name, t.slug, pt.is_primary
'
        . 'FROM ' . bms_table('post_terms') . ' pt
'
        . 'INNER JOIN ' . bms_table('terms') . ' t ON t.id = pt.term_id
'
        . 'WHERE pt.post_id IN (' . implode(',', $placeholders) . ')
'
        . 'ORDER BY pt.post_id ASC, pt.is_primary DESC, t.name ASC'
    );
    $stmt->execute($params);
    foreach ($stmt->fetchAll() as $term) {
        $postId = (int)($term['post_id'] ?? 0);
        if ($postId < 1 || !isset($result[$postId])) {
            continue;
        }
        $item = [
            'id' => (int)($term['id'] ?? 0),
            'name' => (string)($term['name'] ?? ''),
            'slug' => (string)($term['slug'] ?? ''),
        ];
        if ((string)($term['term_type'] ?? '') === 'category' && $result[$postId]['category'] === null) {
            $result[$postId]['category'] = $item;
        } elseif ((string)($term['term_type'] ?? '') === 'tag') {
            $result[$postId]['tags'][] = $item;
        }
    }
    return $result;
}

function bms_api_stream_post_terms(int $postId): array
{
    $terms = bms_api_stream_post_terms_map([$postId]);
    return $terms[$postId] ?? ['category' => null, 'tags' => []];
}

/**
 * The content_hash the read API gives for a post: HMAC-SHA-256 of the hash
 * stored for it, keyed from the security salt (secrets.php). The stored hash
 * is made from the post's body and its whole front matter, so it changes
 * whenever either changes, and so does this; a post with no stored hash uses
 * the hash of its body. Keyed from a usable salt, it can be compared only with
 * an earlier content_hash from the same site, and gives nothing else of the
 * post. Without a usable salt, bms_secret_key() gives an empty key, and an
 * HMAC with an empty key says as much about the post as the stored hash, so
 * there is none: null, and the read API leaves content_hash out. System
 * Check's Security salt row warns and says how to set a salt.
 */
function bms_api_content_hash(array $row, string $body): ?string
{
    $key = bms_secret_key('api-content-hash');
    if ($key === '') {
        return null;
    }
    $stored = trim((string)($row['content_hash'] ?? ''));
    if ($stored === '') {
        $stored = hash('sha256', $body);
    }
    return hash_hmac('sha256', $stored, $key);
}

function bms_api_stream_post_read_payload(array $row, bool $includeHtml = false, ?array $terms = null): array
{
    require_once __DIR__ . '/renderer.php';
    $page = bms_database_row_to_content_page($row);
    $postId = (int)($page['post_id'] ?? $row['id'] ?? 0);
    $slug = (string)($page['slug'] ?? '');
    $status = (string)($page['status'] ?? 'draft');
    $body = (string)($page['body'] ?? '');
    $contentHash = bms_api_content_hash($row, $body);
    $terms = is_array($terms) ? $terms : bms_api_stream_post_terms($postId);
    $category = is_array($terms['category'] ?? null) ? $terms['category'] : [
        'id' => 0,
        'name' => (string)($page['category'] ?? 'Stream'),
        'slug' => (string)($page['category_slug'] ?? 'stream'),
    ];
    // The stored document has a line break before and after the text.
    $content = ['markdown' => trim($body, "\r\n")];
    if ($includeHtml) {
        $content['html'] = (string)bms_content_with_media_names($page, static fn(): string => bms_markdown_to_html($body, false));
    }
    $publicMetadata = [
        'date_published' => (string)($page['date_published'] ?? $page['date'] ?? ''),
        'stream_created_at' => (string)($page['stream_created_at'] ?? ''),
        'seo_title' => (string)($page['seo_title'] ?? ''),
        'robots' => (string)($page['robots'] ?? ''),
        'featured_media' => (string)($page['featured_media'] ?? ''),
        'media_gallery' => bms_normalize_media_gallery($page['media_gallery'] ?? [], (string)($page['featured_media'] ?? '')),
        'link_preview_url' => (string)($page['link_preview_url'] ?? ''),
        'link_preview_title' => (string)($page['link_preview_title'] ?? ''),
        'link_preview_description' => (string)($page['link_preview_description'] ?? ''),
        'link_preview_image' => (string)($page['link_preview_image'] ?? ''),
        'link_preview_site_name' => (string)($page['link_preview_site_name'] ?? ''),
    ];
    $place = bms_place_from_page($page);
    if (is_array($place)) {
        // Only what the post shows: its labels, in the mode it shows them.
        // The place's category, like its saved ID and its other parts, is
        // left out.
        $labels = bms_place_public_labels($place, (string)($place['default_display_mode'] ?? ''));
        if (trim((string)($labels['primary'] ?? '')) !== '' || trim((string)($labels['secondary'] ?? '')) !== '') {
            $publicMetadata['location'] = [
                'mode' => (string)($labels['mode'] ?? ''),
                'primary' => (string)($labels['primary'] ?? ''),
                'secondary' => (string)($labels['secondary'] ?? ''),
            ];
        }
    }
    $payload = [
        'id' => $postId,
        'type' => 'stream',
        // The title its page has: the Internal title is the owner's.
        'title' => bms_stream_public_title($page),
        'slug' => $slug,
        'status' => $status,
        'permalink' => $status === 'published' && $slug !== '' ? bms_site_url('stream/' . $slug . '/') : '',
        'description' => (string)($page['description'] ?? ''),
        'category' => $category,
        'tags' => array_values((array)($terms['tags'] ?? [])),
        'content' => $content,
        'content_hash' => $contentHash,
        'is_pinned' => !empty($page['is_pinned']),
        'pinned_at' => bms_api_utc_datetime($page['pinned_at'] ?? ''),
        'published_at' => bms_api_published_at($page),
        'modified_at' => bms_api_utc_datetime($page['updated_at'] ?? ''),
        'created_at' => bms_api_utc_datetime($page['created_at'] ?? ''),
        'metadata' => $publicMetadata,
    ];
    if ($contentHash === null) {
        unset($payload['content_hash']);
    }
    return $payload;
}

function bms_api_read_stream_posts(): array
{
    $postId = bms_api_query_integer('id', 0, 0, PHP_INT_MAX);
    $includeHtml = in_array(strtolower(trim((string)($_GET['include_html'] ?? '0'))), ['1', 'true', 'yes'], true);
    if ($postId > 0) {
        $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id AND post_type = :post_type AND status = :status LIMIT 1');
        $stmt->execute(['id' => $postId, 'post_type' => 'stream', 'status' => 'published']);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new BMS_Api_Exception('Stream post not found.', 404, 'stream_post_not_found');
        }
        return ['single' => true, 'post' => bms_api_stream_post_read_payload($row, $includeHtml)];
    }

    $page = bms_api_query_integer('page', 1, 1, 1000000);
    $perPage = bms_api_query_integer('per_page', 50, 1, 100);
    $status = bms_api_query_choice('status', ['published'], 'published');
    $order = bms_api_query_choice('order', ['asc', 'desc'], 'asc');
    $orderby = bms_api_query_choice('orderby', ['id', 'created_at', 'updated_at', 'published_at'], 'id');
    $modifiedAfter = bms_api_modified_after_utc();

    $where = ['post_type = :post_type', 'status = :status'];
    $params = ['post_type' => 'stream', 'status' => $status];
    if ($modifiedAfter !== '') {
        $where[] = 'updated_at > :modified_after';
        $params['modified_after'] = $modifiedAfter;
    }
    $whereSql = implode(' AND ', $where);
    $count = bms_db()->prepare('SELECT COUNT(*) FROM ' . bms_table('posts') . ' WHERE ' . $whereSql);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $totalPages = max(1, (int)ceil($total / $perPage));
    if ($page > $totalPages && $total > 0) {
        throw new BMS_Api_Exception('Requested page is outside the available catalog.', 400, 'page_out_of_range');
    }
    $orderColumns = [
        'id' => 'id',
        'created_at' => 'created_at',
        'updated_at' => 'updated_at',
        'published_at' => 'published_at',
    ];
    $offset = ($page - 1) * $perPage;
    $sql = 'SELECT * FROM ' . bms_table('posts') . ' WHERE ' . $whereSql
        . ' ORDER BY ' . $orderColumns[$orderby] . ' ' . strtoupper($order) . ', id ' . strtoupper($order)
        . ' LIMIT ' . $perPage . ' OFFSET ' . $offset;
    $stmt = bms_db()->prepare($sql);
    $stmt->execute($params);
    $rows = [];
    $postIds = [];
    foreach ($stmt->fetchAll() as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rows[] = $row;
        $postId = (int)($row['id'] ?? 0);
        if ($postId > 0) {
            $postIds[] = $postId;
        }
    }
    $termsByPost = bms_api_stream_post_terms_map($postIds);
    $posts = [];
    foreach ($rows as $row) {
        $postId = (int)($row['id'] ?? 0);
        $posts[] = bms_api_stream_post_read_payload($row, $includeHtml, $termsByPost[$postId] ?? null);
    }
    return [
        'single' => false,
        'posts' => $posts,
        'pagination' => [
            'page' => $page,
            'per_page' => $perPage,
            'returned' => count($posts),
            'total' => $total,
            'total_pages' => $totalPages,
        ],
        'filters' => [
            'status' => $status,
            'orderby' => $orderby,
            'order' => $order,
            'modified_after' => $modifiedAfter !== '' ? bms_api_utc_datetime($modifiedAfter) : '',
            'include_html' => $includeHtml,
        ],
    ];
}

function bms_api_handle_stream_posts_read_endpoint(): never
{
    $token = null;
    try {
        if (!bms_is_installed()) {
            throw new BMS_Api_Exception('Bonumark Stream is not installed.', 503, 'not_installed');
        }
        $method = bms_api_request_method();
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD, POST');
            }
            throw new BMS_Api_Exception('Method not allowed.', 405, 'method_not_allowed');
        }
        $token = bms_api_authenticate(['stream:read']);
        $result = bms_api_read_stream_posts();
        $tokenId = (int)($token['id'] ?? 0);
        if (!empty($result['single'])) {
            $post = (array)($result['post'] ?? []);
            bms_api_record_audit($tokenId, 'stream_post_read', true, 200, 'Read stream post: ' . (int)($post['id'] ?? 0));
            bms_api_json_response(['ok' => true, 'post' => $post], 200);
        }
        $pagination = (array)($result['pagination'] ?? []);
        if (!headers_sent()) {
            header('X-Bonumark-Total: ' . (int)($pagination['total'] ?? 0));
            header('X-Bonumark-Total-Pages: ' . (int)($pagination['total_pages'] ?? 1));
        }
        bms_api_record_audit($tokenId, 'stream_posts_read', true, 200, 'Read ' . (int)($pagination['returned'] ?? 0) . ' stream post(s).');
        bms_api_json_response([
            'ok' => true,
            'posts' => array_values((array)($result['posts'] ?? [])),
            'pagination' => $pagination,
            'filters' => (array)($result['filters'] ?? []),
        ], 200);
    } catch (Throwable $e) {
        bms_api_record_error_audit($token, 'stream_read_error', $e);
        bms_api_error_response($e);
    }
}

/**
 * Create the post a remote request asks for and return the API's answer for
 * it. $postMayExist is true once the post may have been saved: from then on
 * an error can come after the post was saved
 * (bms_api_save_remote_stream_post()).
 */
function bms_api_create_remote_stream_post(array $payload, array $token, string $targetStatus, bool &$postMayExist = false): array
{
    $postMayExist = false;
    $targetStatus = in_array($targetStatus, ['published', 'scheduled'], true) ? $targetStatus : 'draft';
    if (in_array($targetStatus, ['published', 'scheduled'], true)) {
        if (!bms_api_direct_publish_enabled()) {
            throw new BMS_Api_Exception('Remote direct publishing is disabled.', 403, 'remote_publish_disabled');
        }
        if ($targetStatus === 'published' && !bms_api_publish_confirmation_satisfied($payload)) {
            throw new BMS_Api_Exception('Remote publish confirmation is required.', 428, 'publish_confirmation_required');
        }
    }

    $content = bms_api_string_field($payload, ['content', 'body', 'body_markdown'], 0);
    $content = str_replace(["\r\n", "\r"], "\n", $content);
    $content = trim($content);
    // Content alone first, so a post refused for its own length or images downloads no import.
    bms_api_check_remote_post_length($content);
    bms_api_check_media_names($content);

    // The whole post is checked before its embedded media is stored, with the embeds its uploads
    // and imports will have, their captions included: a refused post stores nothing.
    $plan = bms_api_embedded_media_plan($payload, $token);
    $checked = false;
    try {
        bms_api_check_remote_post_body($content, array_column($plan['items'], 'embed'), $plan['display'], $plan['position']);
        $scheduledAtUtc = '';
        if ($targetStatus === 'scheduled') {
            $scheduledAtUtc = bms_api_scheduled_at_utc(bms_api_string_field($payload, ['scheduled_at', 'publish_at'], 32));
            if ($scheduledAtUtc === '') {
                throw new BMS_Api_Exception('scheduled_at is required when status is scheduled.', 422, 'scheduled_at_required');
            }
        }
        $checked = true;
    } finally {
        if (!$checked) {
            bms_api_remove_planned_files($plan['items']);
        }
    }

    $embeddedMedia = bms_api_store_embedded_media($plan, $token);
    $saved = false;
    try {
        $post = bms_api_save_remote_stream_post($payload, $token, $targetStatus, $content, $embeddedMedia, $scheduledAtUtc, $postMayExist);
        $saved = true;
        return $post;
    } finally {
        // A post that was not saved leaves none of the media this request stored for it. An error
        // while the post is saved may come after it was saved, and then its media stays.
        if (!$saved && !$postMayExist) {
            bms_api_remove_embedded_media($embeddedMedia['items']);
        }
    }
}

/** Refuse the body $body of a remote post when it is longer than 5,000 characters (content_too_large). */
function bms_api_check_remote_post_length(string $body): void
{
    if (bms_text_length($body) > 5000) {
        throw new BMS_Api_Exception('Remote posts must be 5,000 characters or fewer, including any embedded media.', 413, 'content_too_large');
    }
}

/**
 * The body of a remote post: $content with the Markdown of $embeds, each
 * with its caption, when they are shown inline. Refused when it is empty
 * with no gallery (content_required), longer than 5,000 characters
 * (content_too_large), or when an image in it, in the content or in a
 * caption, names a library file by another name than its stored name or
 * its /media/ address (media_name_not_allowed,
 * bms_api_check_media_names()). $content is checked for that already, and
 * $namesChecked says that the whole body is.
 */
function bms_api_check_remote_post_body(string $content, array $embeds, string $display, string $position, bool $namesChecked = false): string
{
    $gallery = $display === 'gallery' ? $embeds : [];
    $body = $display === 'gallery' ? $content : bms_api_body_with_embedded_media($content, bms_api_embedded_media_markdown($embeds), $position);
    if ($body === '' && $gallery === []) {
        throw new BMS_Api_Exception('Content or embedded media is required.', 422, 'content_required');
    }
    bms_api_check_remote_post_length($body);
    if (!$namesChecked && $body !== trim($content)) {
        bms_api_check_media_names($body);
    }
    return $body;
}

/**
 * A free address for a remote post from $slug. One that is taken gets a
 * number, and a long one makes room for it: the posts table keeps 190
 * letters (bms_page_slug_beginning()).
 */
function bms_api_free_slug(string $slug): string
{
    $free = bms_stream_unique_slug($slug);
    return strlen($free) > 190 ? bms_stream_unique_slug(bms_page_slug_beginning($slug)) : $free;
}

/**
 * Save a remote post whose embedded media is stored
 * (bms_api_store_embedded_media()) and whose content and schedule are
 * checked. Returns the API's answer for it. $postMayExist is true while an
 * error could come from saving it after the post was saved.
 */
function bms_api_save_remote_stream_post(array $payload, array $token, string $targetStatus, string $content, array $embeddedMedia, string $scheduledAtUtc, bool &$postMayExist): array
{
    $mediaGallery = bms_normalize_media_gallery($embeddedMedia['gallery'] ?? []);
    // Its pictures were checked with the embeds as they were planned, which differ only in the names of the stored files.
    $body = bms_api_check_remote_post_body($content, (array)($embeddedMedia['items'] ?? []), (string)($embeddedMedia['display'] ?? 'inline'), (string)($embeddedMedia['position'] ?? 'after'), true);
    $now = date('Y-m-d H:i:s');
    $date = bms_api_string_field($payload, ['date'], 20);
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        $date = date('Y-m-d');
    }

    $title = bms_api_string_field($payload, ['title'], 190);
    $slugInput = bms_api_string_field($payload, ['slug'], 190);
    $description = bms_api_string_field($payload, ['description', 'excerpt'], 500);
    $seoTitle = bms_api_string_field($payload, ['seo_title'], 190);
    $robots = bms_api_string_field($payload, ['robots'], 80);

    $fields = bms_stream_prepare_metadata_fields([
        'title' => $title,
        'slug' => $slugInput,
        'status' => $targetStatus,
        'content_type' => 'stream',
        'date' => $date,
        'description' => $description,
        'category' => 'Stream',
        'tags' => [],
        'featured_media' => $mediaGallery[0] ?? '',
        'media_gallery' => $mediaGallery,
        'stream_created_at' => $now,
        'scheduled_at' => $scheduledAtUtc,
        'seo_title' => $seoTitle,
        'robots' => $robots,
    ], $body, '');
    // The post is marked as the Remote API's for as long as it exists, so
    // wherever it is shown its images find library files only by their
    // stored names, as its content was checked (bms_content_with_media_names()).
    $fields['remote_api'] = '1';

    if ($slugInput !== '') {
        $fields['slug'] = bms_api_free_slug((string)$fields['slug']);
    }

    $authorId = bms_api_token_author_id($token);
    $section = match ($targetStatus) {
        'published' => 'published',
        'scheduled' => 'scheduled',
        default => 'drafts',
    };

    // A request always creates a new post; it never changes one that exists.
    // When another post takes the slug before this one is saved, the post
    // gets the next free slug, as the slug chosen above would have been. A
    // post that finds no free slug in ten tries is not saved.
    $postId = 0;
    for ($attempt = 1; $postId < 1 && $attempt <= 10; $attempt++) {
        $raw = bms_build_markdown_document($fields, $body);
        if (strlen($raw) > 1024 * 1024 * 2) {
            throw new BMS_Api_Exception('Remote post is too large.', 413, 'post_too_large');
        }
        $page = bms_parse_markdown_string($raw);
        $filename = (string)$page['slug'] . '.md';
        try {
            $postMayExist = true;
            $postId = $targetStatus === 'scheduled'
                ? bms_schedule_post_page($page, 'scheduled', $filename, $authorId, $scheduledAtUtc, true)
                : bms_insert_database_content($page, $section, $filename, $authorId);
        } catch (BmsSlugTakenException $taken) {
            // Refused before anything was saved.
            $postMayExist = false;
            $fields['slug'] = bms_api_free_slug((string)$page['slug']);
        }
    }
    if ($postId < 1) {
        throw new RuntimeException('The remote post could not be saved.');
    }

    $editType = $targetStatus === 'published' ? 'published' : ($targetStatus === 'scheduled' ? 'scheduled' : 'draft');
    $editUrl = bms_site_url('admin/edit.php?type=' . $editType . '&file=' . urlencode($filename));
    $publicUrl = $targetStatus === 'published' ? bms_site_url(bms_stream_relative_directory_for_post($page) . '/') : null;
    return [
        'post_id' => $postId,
        'status' => $targetStatus,
        'slug' => (string)$page['slug'],
        'title' => (string)$page['title'],
        'filename' => $filename,
        'edit_url' => $editUrl,
        'public_url' => $publicUrl,
        'scheduled_at' => $targetStatus === 'scheduled' ? $scheduledAtUtc : null,
        'scheduled_for' => $targetStatus === 'scheduled' ? bms_format_scheduled_datetime($scheduledAtUtc) : null,
        'embedded_media' => $embeddedMedia['items'] ?? [],
        'media_display' => (string)($embeddedMedia['display'] ?? 'inline'),
        'media_gallery' => $mediaGallery,
        'media_position' => (string)($embeddedMedia['position'] ?? 'after'),
    ];
}


function bms_api_handle_media_endpoint(): never
{
    bms_api_route_name('media');
    $token = null;
    $payload = [];
    $requestId = '';
    $tmpFile = '';

    try {
        if (!bms_is_installed()) {
            throw new BMS_Api_Exception('Bonumark Stream is not installed.', 503, 'not_installed');
        }

        $method = bms_api_request_method();
        if ($method !== 'POST') {
            if (!headers_sent()) {
                header('Allow: POST');
            }
            throw new BMS_Api_Exception('Method not allowed.', 405, 'method_not_allowed');
        }

        // The token is checked before the body is read.
        $token = bms_api_authenticate(['media:upload']);
        $contentType = strtolower((string)($_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? ''));
        $isJson = str_contains($contentType, 'application/json');
        if ($isJson) {
            $payload = bms_api_read_json_body(max(2097152, (int)ceil(bms_current_media_upload_limit_bytes() * 1.6)));
        } else {
            $payload = array_intersect_key($_POST, ['alt_text' => 1, 'alt' => 1, 'description' => 1, 'caption' => 1, 'client_request_id' => 1, 'request_id' => 1]);
        }
        $requestId = bms_api_request_id_from_payload($payload);
        $payload = bms_api_checked_fields($payload, 'upload');
        // Only a JSON request carries its image in the body; any other needs a file.
        $file = bms_api_uploaded_file_from_request($isJson ? $payload : null);
        $tmpFile = !empty($file['_bms_api_tmp']) ? (string)($file['tmp_name'] ?? '') : '';
        try {
            bms_api_check_media_allowance($token, (int)($file['size'] ?? 0));
            $media = bms_api_create_remote_media($payload, $token, $file);
        } finally {
            // Stored in the media library or refused: the upload's own copy goes now.
            bms_api_remove_temp_file($tmpFile);
        }
        $response = [
            'ok' => true,
            'media' => $media,
        ];
        bms_api_record_audit((int)($token['id'] ?? 0), 'remote_media_uploaded', true, 201, 'Remote media uploaded: ' . (string)($media['filename'] ?? ''), $requestId);
        bms_api_json_response($response, 201);
    } catch (Throwable $e) {
        // bms_api_error_response() ends the request, so no finally block would run after it.
        bms_api_remove_temp_file($tmpFile);
        bms_api_record_error_audit($token, 'remote_media_error', $e, $requestId);
        bms_api_error_response($e);
    }
}


function bms_api_handle_media_import_endpoint(): never
{
    bms_api_route_name('media/import');
    $token = null;
    $payload = [];
    $requestId = '';

    try {
        if (!bms_is_installed()) {
            throw new BMS_Api_Exception('Bonumark Stream is not installed.', 503, 'not_installed');
        }

        $method = bms_api_request_method();
        if ($method !== 'POST') {
            if (!headers_sent()) {
                header('Allow: POST');
            }
            throw new BMS_Api_Exception('Method not allowed.', 405, 'method_not_allowed');
        }

        // The token is checked before the body is read.
        $token = bms_api_authenticate(['media:upload']);
        $payload = bms_api_read_json_body(32768);
        $requestId = bms_api_request_id_from_payload($payload);
        $payload = bms_api_checked_fields($payload, 'import');
        $media = bms_api_import_remote_media($payload, $token);
        $response = [
            'ok' => true,
            'media' => $media,
        ];
        bms_api_record_audit((int)($token['id'] ?? 0), 'remote_media_imported', true, 201, 'Remote media imported: ' . (string)($media['filename'] ?? ''), $requestId);
        bms_api_json_response($response, 201);
    } catch (Throwable $e) {
        bms_api_record_error_audit($token, 'remote_media_import_error', $e, $requestId);
        bms_api_error_response($e);
    }
}

function bms_api_handle_status_endpoint(): never
{
    bms_api_route_name('status');
    $token = null;
    try {
        if (!bms_is_installed()) {
            throw new BMS_Api_Exception('Bonumark Stream is not installed.', 503, 'not_installed');
        }

        $method = bms_api_request_method();
        if (!in_array($method, ['GET', 'HEAD'], true)) {
            if (!headers_sent()) {
                header('Allow: GET, HEAD');
            }
            throw new BMS_Api_Exception('Method not allowed.', 405, 'method_not_allowed');
        }

        if (bms_api_authorization_token() !== '') {
            $token = bms_api_authenticate(['status:read']);
        }

        // A status check is recorded once its answer is built, so a check
        // whose answer fails is recorded as the failure it is.
        $payload = bms_api_status_payload($token);
        if ($token !== null) {
            bms_api_record_audit((int)($token['id'] ?? 0), 'status_check', true, 200, 'Authenticated status check.');
        }
        bms_api_json_response($payload, 200);
    } catch (Throwable $e) {
        bms_api_record_error_audit($token, 'status_check_error', $e);
        bms_api_error_response($e);
    }
}

function bms_api_handle_stream_posts_endpoint(): never
{
    bms_api_route_name('stream/posts');
    if (in_array(bms_api_request_method(), ['GET', 'HEAD'], true)) {
        bms_api_handle_stream_posts_read_endpoint();
    }

    $token = null;
    $payload = [];
    $requestId = '';
    $idempotencyKey = '';
    $requestHash = '';
    $targetStatus = 'draft';
    // Whether the key's record is this request's own, still waiting for its answer, and whether
    // the request's post may have been saved: together they say what a failure does with it.
    $ownsIdempotencyRecord = false;
    $postMayExist = false;

    try {
        if (!bms_is_installed()) {
            throw new BMS_Api_Exception('Bonumark Stream is not installed.', 503, 'not_installed');
        }

        $method = bms_api_request_method();
        if ($method !== 'POST') {
            if (!headers_sent()) {
                // GET and HEAD were answered above; this resource serves all three.
                header('Allow: GET, HEAD, POST');
            }
            throw new BMS_Api_Exception('Method not allowed.', 405, 'method_not_allowed');
        }

        // The token, and the scope every post needs, are checked before the body is read;
        // the scopes the body asks for once it has been.
        $token = bms_api_authenticate(['stream:draft']);
        $tokenId = (int)($token['id'] ?? 0);
        $sent = bms_api_read_json_body(max(2097152, (int)ceil(bms_current_media_upload_limit_bytes() * 1.6) + 524288));
        $requestId = bms_api_request_id_from_payload($sent);
        $payload = bms_api_checked_fields($sent, 'post');
        $targetStatus = bms_api_normalize_requested_status($payload);
        $requiredScopes = [];
        if (in_array($targetStatus, ['published', 'scheduled'], true)) {
            $requiredScopes[] = 'stream:publish';
        }
        if (bms_api_payload_has_media_uploads($payload)) {
            $requiredScopes[] = 'media:upload';
        }
        bms_api_require_scopes($token, $requiredScopes);
        $idempotencyKey = bms_api_idempotency_key_from_payload($payload);
        $requestHash = bms_api_request_hash($sent);

        $stored = bms_api_idempotency_begin($tokenId, $idempotencyKey, $requestHash);
        if ($stored !== null) {
            // A replay succeeds or fails as the answer it repeats did.
            $storedStatus = (int)$stored['status'];
            bms_api_record_audit($tokenId, 'idempotency_replay', $storedStatus < 400, $storedStatus, 'Idempotency replay returned stored response.', $requestId);
            bms_api_json_response($stored['payload'], $storedStatus);
        }
        // The key's record is this request's own from here, until it holds this request's answer.
        $ownsIdempotencyRecord = $idempotencyKey !== '';

        bms_api_check_post_values($payload, $targetStatus);

        $post = bms_api_create_remote_stream_post($payload, $token, $targetStatus, $postMayExist);
        $statusCode = 201;
        $event = $targetStatus === 'published' ? 'remote_post_published' : ($targetStatus === 'scheduled' ? 'remote_post_scheduled' : 'remote_draft_created');
        $message = $targetStatus === 'published'
            ? 'Remote post published: ' . (string)($post['slug'] ?? '')
            : ($targetStatus === 'scheduled'
                ? 'Remote post scheduled: ' . (string)($post['slug'] ?? '')
                : 'Remote draft created: ' . (string)($post['slug'] ?? ''));
        $response = [
            'ok' => true,
            'post' => $post,
        ];

        // The post exists: a retry gets this answer, never a second post.
        bms_api_idempotency_store($tokenId, $idempotencyKey, $requestHash, $response, $statusCode);
        $ownsIdempotencyRecord = false;
        bms_api_record_audit($tokenId, $event, true, $statusCode, $message, $requestId);

        bms_api_json_response($response, $statusCode);
    } catch (Throwable $e) {
        $tokenId = is_array($token) ? (int)($token['id'] ?? 0) : 0;
        $answer = bms_api_error_answer($e);
        // Only a record this request made: a 409 or a failed look leaves another request's alone.
        // A request that fails before its post may have been saved releases the record, so that a
        // retry can create the post. Once the post may have been saved, the record keeps this
        // request's answer instead: a retry with the key gets this answer again and never
        // creates a second post.
        if ($ownsIdempotencyRecord && $tokenId > 0) {
            if ($postMayExist) {
                bms_api_idempotency_store($tokenId, $idempotencyKey, $requestHash, $answer['payload'], $answer['status']);
            } else {
                bms_api_idempotency_release($tokenId, $idempotencyKey, $requestHash);
            }
        }
        $event = $targetStatus === 'published' ? 'remote_publish_error' : ($targetStatus === 'scheduled' ? 'remote_schedule_error' : 'remote_draft_error');
        bms_api_record_error_audit($token, $event, $e, $requestId);
        bms_api_error_response($e);
    }
}

function bms_api_status_payload(?array $token = null): array
{
    // Without a valid token, report only that this is a Bonumark API. The
    // version and API configuration are for authenticated clients.
    if (!$token) {
        return [
            'ok' => true,
            'api' => 'bonumark-stream',
            'authenticated' => false,
        ];
    }

    $payload = [
        'ok' => true,
        'api' => 'bonumark-stream',
        'version' => bms_version(),
        'remote_posting_enabled' => bms_api_enabled(),
        'authenticated' => false,
        'direct_publish_enabled' => bms_api_direct_publish_enabled(),
        'default_status' => bms_api_default_status(),
        'publish_confirmation_required' => bms_api_publish_confirmation_required(),
        'remote_media_upload_enabled' => bms_api_remote_media_upload_enabled(),
        'capabilities' => [
            'stream_read' => true,
            'stream_read_scope' => 'stream:read',
            'stream_read_visibility' => 'published_only',
            'stream_read_max_per_page' => 100,
        ],
        'idempotency' => [
            'supported' => true,
            'header' => 'Idempotency-Key',
            'payload_fields' => ['idempotency_key', 'client_request_id'],
        ],
        'endpoints' => [
            'status' => bms_site_url('api/v1/status'),
            'stream_posts' => bms_site_url('api/v1/stream/posts'),
            'media' => bms_site_url('api/v1/media'),
            'media_import' => bms_site_url('api/v1/media/import'),
        ],
    ];
    if ($token) {
        $payload['authenticated'] = true;
        $payload['token'] = [
            'id' => (int)($token['id'] ?? 0),
            'name' => (string)($token['token_name'] ?? ''),
            'scopes' => bms_api_normalize_scopes($token['scopes'] ?? $token['scopes_json'] ?? []),
            'expires_at' => (string)($token['expires_at'] ?? ''),
        ];
    }
    return $payload;
}
