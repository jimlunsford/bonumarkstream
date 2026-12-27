<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-Type: text/plain; charset=UTF-8');
    }
    exit('CLI only.');
}

require_once __DIR__ . '/../_bonumark_stream/app/functions.php';
require_once __DIR__ . '/../_bonumark_stream/app/activitypub-inbox.php';

function bms_ap_stage5_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$sanitized = bms_activitypub_sanitize_remote_html(
    '<p onclick="evil()">Safe <strong>text</strong>.</p>'
    . '<script>alert(1)</script><style>body{display:none}</style>'
    . '<p><a href="javascript:alert(1)">bad</a> '
    . '<a href="https://remote.example/path" target="_blank">good</a></p>'
    . '<img src="https://remote.example/tracker" onerror="evil()">'
);
bms_ap_stage5_assert(!str_contains((string)$sanitized['html'], '<script'), 'Remote scripts were not removed.');
bms_ap_stage5_assert(!str_contains((string)$sanitized['html'], '<style'), 'Remote styles were not removed.');
bms_ap_stage5_assert(!str_contains((string)$sanitized['html'], '<img'), 'Remote tracking images were not removed.');
bms_ap_stage5_assert(!str_contains((string)$sanitized['html'], 'javascript:'), 'A dangerous remote link survived sanitization.');
bms_ap_stage5_assert(!str_contains((string)$sanitized['html'], 'onclick'), 'A remote event handler survived sanitization.');
bms_ap_stage5_assert(str_contains((string)$sanitized['html'], 'https://remote.example/path'), 'A safe HTTPS link was removed.');
bms_ap_stage5_assert(str_contains((string)$sanitized['html'], 'nofollow noopener noreferrer'), 'A remote link is missing safety relationship attributes.');
bms_ap_stage5_assert(str_contains((string)$sanitized['text'], 'Safe text.'), 'Sanitized remote plain text was not retained.');

bms_ap_stage5_assert(bms_activitypub_remote_link_url('https://remote.example/profile') === 'https://remote.example/profile', 'A safe remote profile URL was rejected.');
foreach (['http://remote.example/profile', 'javascript:alert(1)', 'https://user:pass@remote.example/profile', 'https://127.0.0.1/private', 'https://localhost/private', 'https://service.internal/private', "https://remote.example/\nheader"] as $unsafeUrl) {
    bms_ap_stage5_assert(bms_activitypub_remote_link_url($unsafeUrl) === '', 'An unsafe remote URL was accepted: ' . $unsafeUrl);
}

$key = bms_activitypub_interaction_semantic_key('https://remote.example/actor', 'Like', 'https://local.example/activitypub/objects/1/generations/9');
bms_ap_stage5_assert(strlen($key) === 64, 'The interaction semantic key is not a SHA-256 identity.');
bms_ap_stage5_assert($key === bms_activitypub_interaction_semantic_key('https://remote.example/actor', 'Like', 'https://local.example/activitypub/objects/1/generations/9'), 'Interaction semantic identity is not deterministic.');
bms_ap_stage5_assert($key !== bms_activitypub_interaction_semantic_key('https://remote.example/actor', 'Like', 'https://local.example/activitypub/objects/1/generations/8'), 'Interaction identity migrated between publication generations.');
bms_ap_stage5_assert($key !== bms_activitypub_interaction_semantic_key('https://remote.example/other', 'Like', 'https://local.example/activitypub/objects/1/generations/9'), 'Interaction identity does not distinguish remote actors.');
bms_ap_stage5_assert($key !== bms_activitypub_interaction_semantic_key('https://remote.example/actor', 'Announce', 'https://local.example/activitypub/objects/1/generations/9'), 'Like and Announce identities were conflated.');

// A day or a time that doesn't exist, or that the database can't keep.
foreach (['tomorrow', '0000-00-00T00:00:00Z', '9999-12-31T23:59:59-14:00', '1000-01-01T00:00:00+01:00', '2026-02-30T12:00:00Z', '2026-13-01T12:00:00Z', '2026-12-27T24:00:00Z', '2026-12-27T12:60:00Z', '2026-12-27T12:00:00+99:00'] as $invalid) {
    try {
        bms_activitypub_remote_datetime($invalid);
        throw new RuntimeException('A remote timestamp that is no time was accepted: ' . $invalid);
    } catch (BmsActivityPubSecurityException $e) {
        bms_ap_stage5_assert($e->httpStatus() === 400, 'An invalid remote timestamp returned the wrong status.');
    }
}
foreach (['2024-02-29T23:59:59.123456789Z' => '2024-02-29 23:59:59', '2026-12-31T23:30:00-05:45' => '2027-01-01 05:15:00', '9999-12-31T23:59:59Z' => '9999-12-31 23:59:59'] as $given => $kept) {
    bms_ap_stage5_assert(bms_activitypub_remote_datetime($given) === $kept, 'A valid remote timestamp was not kept in UTC: ' . $given);
}
bms_ap_stage5_assert(bms_activitypub_remote_datetime(['x']) === null && bms_activitypub_remote_datetime(null) === null, 'A missing remote timestamp is not none.');

// An actor or an object sent as a list, or with a list for its id, is refused
// without a PHP warning.
set_error_handler(static function (int $severity, string $message): never {
    throw new RuntimeException('PHP said: ' . $message);
});
foreach ([['https://remote.example/actor'], ['id' => ['https://remote.example/actor']], [['id' => 'https://remote.example/actor']], ['id' => null], 5] as $nested) {
    try {
        bms_activitypub_actor_reference($nested);
        throw new RuntimeException('A nested actor was accepted.');
    } catch (BmsActivityPubSecurityException $e) {
        bms_ap_stage5_assert($e->httpStatus() === 400, 'A nested actor returned the wrong status.');
    }
    bms_ap_stage5_assert(bms_activitypub_target_object_id($nested) === '', 'A nested object named something.');
}
restore_error_handler();

try {
    bms_activitypub_sanitize_remote_html(str_repeat('x', 65537));
    throw new RuntimeException('Oversized remote Note content was accepted.');
} catch (BmsActivityPubSecurityException $e) {
    bms_ap_stage5_assert($e->httpStatus() === 413, 'Oversized remote Note content returned the wrong status.');
}

fwrite(STDOUT, "ActivityPub Stage 5 interaction unit test passed.\n");
