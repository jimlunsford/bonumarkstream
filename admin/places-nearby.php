<?php
require_once __DIR__ . '/../_bonumark_stream/app/auth.php';
require_once __DIR__ . '/../_bonumark_stream/app/places.php';
bms_require_login();
bms_require_capability('edit_content');

bms_json_headers();

function bms_places_nearby_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    bms_places_nearby_json(['ok' => false, 'message' => 'POST required.'], 405);
}

try {
    bms_verify_csrf();
    // The picker's search by name (assets/local-places.js).
    $name = bms_place_search_text(bms_request_text($_POST, 'name'));
    if ($name !== '') {
        $found = bms_places_query($name, '', 25, 1, true);
        bms_places_nearby_json(['ok' => true, 'total' => $found['total'], 'places' => $found['items']]);
    }
    $latitude = bms_place_coordinate($_POST['latitude'] ?? null, 'latitude');
    $longitude = bms_place_coordinate($_POST['longitude'] ?? null, 'longitude');
    $accuracy = max(0, min(5000, (int)round((float)($_POST['accuracy'] ?? 0))));
    $radius = max(250, min(2500, (int)($_POST['radius'] ?? max(500, $accuracy * 2))));
    $places = bms_places_nearby($latitude, $longitude, $radius, 12);
    bms_places_nearby_json([
        'ok' => true,
        'radius_meters' => $radius,
        'places' => $places,
    ]);
} catch (Throwable $e) {
    bms_log_admin_exception('places-nearby', $e);
    // Coordinates that are not valid are refused with 422, as before.
    bms_places_nearby_json(['ok' => false, 'message' => bms_admin_exception_message($e, 'Nearby places could not be loaded.')], $e instanceof InvalidArgumentException ? 422 : 500);
}
