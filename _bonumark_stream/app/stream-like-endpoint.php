<?php
declare(strict_types=1);

$__bms_like_buffer_level = ob_get_level();
ob_start();

require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/interactions.php';

$__bms_like_boot_noise = ob_get_clean();

/** @param array<string,string> $headers Further response headers, by name. */
function bms_stream_like_json(array $payload, int $status = 200, array $headers = []): void
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    http_response_code($status);
    bms_json_headers('no-store, no-cache, must-revalidate, max-age=0', true);
    header('X-Bonumark-Stream-Endpoint: likes');
    foreach ($headers as $name => $value) {
        header($name . ': ' . $value);
    }

    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

try {
    if (!bms_is_installed()) {
        bms_stream_like_json(['ok' => false, 'message' => 'Bonumark Stream is not installed.'], 503);
    }

    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? ''));

    if ($method === 'OPTIONS') {
        header('Allow: GET, POST, OPTIONS');
        bms_stream_like_json(['ok' => true, 'data' => ['allow' => 'GET, POST, OPTIONS']]);
    }

    if ($method === 'GET') {
        $raw = bms_request_text($_GET, 'slugs', bms_request_text($_GET, 'slug'));
        $slugs = preg_split('/[\s,]+/', $raw) ?: [];
        $slugs = array_values(array_unique(array_filter(array_map('bms_slugify', $slugs))));

        if (!$slugs) {
            bms_stream_like_json(['ok' => false, 'message' => 'Missing stream posts.'], 400);
        }
        if (count($slugs) > BMS_STREAM_LIKE_STATUS_MAX_POSTS) {
            bms_stream_like_json(['ok' => false, 'message' => 'Ask about at most ' . BMS_STREAM_LIKE_STATUS_MAX_POSTS . ' stream posts at a time.'], 400);
        }

        $data = bms_stream_like_status_for_slugs($slugs);
        bms_stream_like_json(['ok' => true, 'data' => $data]);
    }

    if ($method !== 'POST') {
        bms_stream_like_json(['ok' => false, 'message' => 'Invalid request method.'], 405);
    }

    if (!bms_request_origin_is_same_site_or_absent()) {
        bms_stream_like_json(['ok' => false, 'message' => 'Invalid request origin.'], 403);
    }

    $slug = bms_slugify(bms_request_text($_POST, 'slug'));

    $result = bms_stream_register_like($slug);
    bms_stream_like_json(['ok' => true, 'data' => $result]);
} catch (BmsLikeRateLimitException $e) {
    // A refusal, not a failure: it is answered, not logged.
    bms_stream_like_json(['ok' => false, 'message' => BmsLikeRateLimitException::MESSAGE], 429, ['Retry-After' => (string)$e->retryAfterSeconds()]);
} catch (Throwable $e) {
    bms_log_sanitized_exception('like-endpoint', $e);
    $unreadable = bms_database_is_unreadable($e);
    bms_stream_like_json(['ok' => false, 'message' => 'Could not process like request.'], $unreadable ? 503 : 422, $unreadable ? ['Retry-After' => (string)BMS_PUBLIC_RETRY_SECONDS] : []);
}
