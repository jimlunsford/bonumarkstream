<?php
require_once __DIR__ . '/database.php';

function bms_place_categories(): array
{
    return [
        'restaurant' => 'Restaurant',
        'cafe' => 'Cafe',
        'bar' => 'Bar',
        'store' => 'Store',
        'park' => 'Park',
        'outdoors' => 'Outdoors',
        'entertainment' => 'Entertainment',
        'arts-culture' => 'Arts and culture',
        'hotel' => 'Hotel',
        'government' => 'Government',
        'school' => 'School',
        'workplace' => 'Workplace',
        'transportation' => 'Transportation',
        'healthcare' => 'Healthcare',
        'religious' => 'Religious place',
        'residence' => 'Residence',
        'other' => 'Other',
    ];
}

function bms_place_display_modes(): array
{
    return [
        'exact' => 'Place name and city',
        'area' => 'Approximate area',
        'city' => 'City only',
    ];
}

/**
 * How a place shows, as one of bms_place_display_modes(). No mode is Place
 * name and city, as posts and files from before there were modes have none. A
 * word this site doesn't know, as one typed in a Markdown file, is City only,
 * which shows the least: it can't be told what it was meant to hide.
 */
function bms_place_normalize_display_mode(string $mode): string
{
    if (trim($mode) === '') {
        return 'exact';
    }
    return array_key_exists($mode, bms_place_display_modes()) ? $mode : 'city';
}

function bms_place_normalize_category(string $category): string
{
    $category = strtolower(trim($category));
    return array_key_exists($category, bms_place_categories()) ? $category : 'other';
}

/**
 * One line of a place's text: no tags, runs of spaces as one, and no spaces
 * at its ends, hidden ones included (a no-break or zero-width space).
 */
function bms_place_clean_text(mixed $value, int $limit): string
{
    $hidden = '[\s\p{Z}\x{200B}\x{2060}\x{FEFF}]';
    $trim = static fn(string $text): string => preg_replace('/\A' . $hidden . '++|(?<!' . $hidden . ')' . $hidden . '++\z/u', '', $text) ?? trim($text);
    $value = bms_html_strip_tags((string)$value);
    $value = $trim(preg_replace('/\s++/u', ' ', $value) ?? $value);
    if (function_exists('mb_substr')) {
        return $trim(bms_text_substr($value, 0, $limit));
    }
    return trim(substr($value, 0, $limit));
}

function bms_place_coordinate(mixed $value, string $axis): float
{
    if (!is_numeric($value)) {
        throw new InvalidArgumentException('A valid ' . $axis . ' is required.');
    }
    $coordinate = (float)$value;
    $minimum = $axis === 'latitude' ? -90.0 : -180.0;
    $maximum = $axis === 'latitude' ? 90.0 : 180.0;
    if ($coordinate < $minimum || $coordinate > $maximum) {
        throw new InvalidArgumentException('The ' . $axis . ' is outside the valid range.');
    }
    return round($coordinate, 7);
}

function bms_places_table_ready(): bool
{
    static $ready = null;
    if ($ready !== null) {
        return $ready;
    }
    if (!bms_is_installed()) {
        return $ready = false;
    }
    try {
        bms_db()->query('SELECT id FROM ' . bms_table('places') . ' LIMIT 1');
        return $ready = true;
    } catch (Throwable $e) {
        return $ready = false;
    }
}

function bms_place_row(array $row): array
{
    return [
        'id' => (int)($row['id'] ?? 0),
        'name' => (string)($row['name'] ?? ''),
        'category' => bms_place_normalize_category((string)($row['category'] ?? 'other')),
        'area_label' => (string)($row['area_label'] ?? ''),
        'locality' => (string)($row['locality'] ?? ''),
        'region' => (string)($row['region'] ?? ''),
        'country' => (string)($row['country'] ?? ''),
        'latitude' => isset($row['latitude']) ? (float)$row['latitude'] : 0.0,
        'longitude' => isset($row['longitude']) ? (float)$row['longitude'] : 0.0,
        'default_display_mode' => bms_place_normalize_display_mode((string)($row['default_display_mode'] ?? 'exact')),
        'created_at' => (string)($row['created_at'] ?? ''),
        'updated_at' => (string)($row['updated_at'] ?? ''),
    ];
}

function bms_place_get(int $id): ?array
{
    if ($id < 1 || !bms_places_table_ready()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('places') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $id]);
    $row = $stmt->fetch();
    return is_array($row) ? bms_place_row($row) : null;
}

/** The first $limit saved places by name, as the picker lists them. bms_places_query() reaches the others. */
function bms_places_list(int $limit = 250): array
{
    if (!bms_places_table_ready()) {
        return [];
    }
    $limit = max(1, min(500, $limit));
    $rows = bms_db()->query('SELECT * FROM ' . bms_table('places') . ' ORDER BY name ASC, locality ASC, id ASC LIMIT ' . $limit)->fetchAll() ?: [];
    return array_map('bms_place_row', $rows);
}

function bms_place_search_text(string $value): string
{
    $value = trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    return function_exists('mb_strtolower') ? mb_strtolower($value) : strtolower($value);
}

/**
 * One page of the saved places, by name, read and searched in the database:
 * those of $category, or of any, that hold $query in their name, category,
 * area, city, region, country or public display. With $nameOnly, in their
 * name. Letters match in either case, with or without their accents.
 *
 * @return array{items:list<array>,total:int,page:int,total_pages:int}
 */
function bms_places_query(string $query = '', string $category = '', int $perPage = 50, int $page = 1, bool $nameOnly = false): array
{
    if (!bms_places_table_ready()) {
        return ['items' => [], 'total' => 0, 'page' => 1, 'total_pages' => 1];
    }
    $pdo = bms_db();
    $where = ['1 = 1'];
    $params = [];
    $category = strtolower(trim($category));
    if (array_key_exists($category, bms_place_categories())) {
        // A category this version doesn't know counts as Other (bms_place_normalize_category()).
        $known = implode(', ', array_map([$pdo, 'quote'], array_keys(bms_place_categories())));
        $where[] = $category === 'other' ? "(category = 'other' OR category NOT IN (" . $known . '))' : 'category = ' . $pdo->quote($category);
    }
    $query = bms_place_search_text($query);
    if ($query !== '') {
        /** The words Admin shows for the column's stored value. */
        $words = static function (string $column, array $labels, string $other) use ($pdo): string {
            $cases = '';
            foreach ($labels as $key => $label) {
                $cases .= ' WHEN ' . $pdo->quote((string)$key) . ' THEN ' . $pdo->quote((string)$label);
            }
            return 'CASE ' . $column . $cases . ' ELSE ' . $pdo->quote($other) . ' END';
        };
        $text = $nameOnly ? 'name' : "CONCAT_WS(' ', name, " . $words('category', bms_place_categories(), 'Other') . ', area_label, locality, region, country, '
            . $words('default_display_mode', bms_place_display_modes(), 'City only') . ')';
        $where[] = $text . " LIKE CONCAT('%', :bms_places_search, '%') ESCAPE '!'";
        $params['bms_places_search'] = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $query);
    }
    $from = ' FROM ' . bms_table('places') . ' WHERE ' . implode(' AND ', $where);
    $count = $pdo->prepare('SELECT COUNT(*)' . $from);
    $count->execute($params);
    $total = (int)$count->fetchColumn();
    $perPage = max(1, $perPage);
    $totalPages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min($page, $totalPages));
    $rows = $pdo->prepare('SELECT *' . $from . ' ORDER BY name ASC, locality ASC, id ASC LIMIT ' . $perPage . ' OFFSET ' . (($page - 1) * $perPage));
    $rows->execute($params);
    return ['items' => array_map('bms_place_row', $rows->fetchAll() ?: []), 'total' => $total, 'page' => $page, 'total_pages' => $totalPages];
}

/** How many places are saved, in how many categories, with an area of their own, and shown by their exact name. */
function bms_places_summary(): array
{
    $summary = ['places' => 0, 'categories' => 0, 'areas' => 0, 'exact' => 0];
    if (!bms_places_table_ready()) {
        return $summary;
    }
    $categories = [];
    foreach (bms_db()->query("SELECT category, default_display_mode, COUNT(*) AS places, SUM(TRIM(area_label) <> '') AS areas FROM " . bms_table('places') . ' GROUP BY category, default_display_mode')->fetchAll() ?: [] as $row) {
        $categories[bms_place_normalize_category((string)$row['category'])] = true;
        $summary['places'] += (int)$row['places'];
        $summary['areas'] += (int)$row['areas'];
        $summary['exact'] += bms_place_normalize_display_mode((string)$row['default_display_mode']) === 'exact' ? (int)$row['places'] : 0;
    }
    return ['categories' => count($categories)] + $summary;
}

function bms_place_save(array $input, int $id = 0): array
{
    if (!bms_places_table_ready()) {
        throw new RuntimeException('Local Places is not available until the database upgrade has completed.');
    }

    $name = bms_place_clean_text($input['name'] ?? '', 190);
    if ($name === '') {
        throw new InvalidArgumentException('Place name is required.');
    }

    $record = [
        'name' => $name,
        'category' => bms_place_normalize_category((string)($input['category'] ?? 'other')),
        'area_label' => bms_place_clean_text($input['area_label'] ?? '', 190),
        'locality' => bms_place_clean_text($input['locality'] ?? '', 190),
        'region' => bms_place_clean_text($input['region'] ?? '', 190),
        'country' => bms_place_clean_text($input['country'] ?? '', 120),
        'latitude' => bms_place_coordinate($input['latitude'] ?? null, 'latitude'),
        'longitude' => bms_place_coordinate($input['longitude'] ?? null, 'longitude'),
        'default_display_mode' => bms_place_normalize_display_mode((string)($input['default_display_mode'] ?? 'exact')),
    ];

    if ($id > 0) {
        $stmt = bms_db()->prepare('UPDATE ' . bms_table('places') . ' SET name = :name, category = :category, area_label = :area_label, locality = :locality, region = :region, country = :country, latitude = :latitude, longitude = :longitude, default_display_mode = :default_display_mode, updated_at = NOW() WHERE id = :id');
        $stmt->execute($record + ['id' => $id]);
        $saved = bms_place_get($id);
        if ($saved === null) {
            throw new RuntimeException('The place could not be updated.');
        }
        return $saved;
    }

    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('places') . ' (name, category, area_label, locality, region, country, latitude, longitude, default_display_mode, created_at, updated_at) VALUES (:name, :category, :area_label, :locality, :region, :country, :latitude, :longitude, :default_display_mode, NOW(), NOW())');
    $stmt->execute($record);
    $saved = bms_place_get((int)bms_db()->lastInsertId());
    if ($saved === null) {
        throw new RuntimeException('The place could not be created.');
    }
    return $saved;
}

function bms_place_delete(int $id): bool
{
    if ($id < 1 || !bms_places_table_ready()) {
        return false;
    }
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('places') . ' WHERE id = :id');
    $stmt->execute(['id' => $id]);
    return $stmt->rowCount() > 0;
}

function bms_place_distance_meters(float $latitudeA, float $longitudeA, float $latitudeB, float $longitudeB): float
{
    $earthRadius = 6371000.0;
    $lat1 = deg2rad($latitudeA);
    $lat2 = deg2rad($latitudeB);
    $deltaLat = deg2rad($latitudeB - $latitudeA);
    $deltaLng = deg2rad($longitudeB - $longitudeA);
    $a = sin($deltaLat / 2) ** 2 + cos($lat1) * cos($lat2) * sin($deltaLng / 2) ** 2;
    return $earthRadius * 2 * atan2(sqrt($a), sqrt(max(0.0, 1 - $a)));
}

function bms_places_nearby(float $latitude, float $longitude, int $radiusMeters = 500, int $limit = 12): array
{
    if (!bms_places_table_ready()) {
        return [];
    }
    $latitude = bms_place_coordinate($latitude, 'latitude');
    $longitude = bms_place_coordinate($longitude, 'longitude');
    $radiusMeters = max(25, min(5000, $radiusMeters));
    $limit = max(1, min(25, $limit));

    $latitudeDelta = $radiusMeters / 111320.0;
    $longitudeScale = max(0.01, abs(cos(deg2rad($latitude))));
    $longitudeDelta = $radiusMeters / (111320.0 * $longitudeScale);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('places') . ' WHERE latitude BETWEEN :min_latitude AND :max_latitude AND longitude BETWEEN :min_longitude AND :max_longitude LIMIT 250');
    $stmt->execute([
        'min_latitude' => $latitude - $latitudeDelta,
        'max_latitude' => $latitude + $latitudeDelta,
        'min_longitude' => $longitude - $longitudeDelta,
        'max_longitude' => $longitude + $longitudeDelta,
    ]);

    $nearby = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $place = bms_place_row($row);
        $distance = bms_place_distance_meters($latitude, $longitude, (float)$place['latitude'], (float)$place['longitude']);
        if ($distance > $radiusMeters) {
            continue;
        }
        $place['distance_meters'] = (int)round($distance);
        $nearby[] = $place;
    }
    usort($nearby, static fn(array $a, array $b): int => ((int)$a['distance_meters']) <=> ((int)$b['distance_meters']));
    return array_slice($nearby, 0, $limit);
}

function bms_place_location_line(array $place): string
{
    $parts = array_values(array_filter([
        trim((string)($place['locality'] ?? '')),
        trim((string)($place['region'] ?? '')),
    ], static fn(string $value): bool => $value !== ''));
    if (!$parts && trim((string)($place['country'] ?? '')) !== '') {
        $parts[] = trim((string)$place['country']);
    }
    return implode(', ', array_values(array_unique($parts)));
}

function bms_place_public_labels(array $place, string $mode = ''): array
{
    $mode = bms_place_normalize_display_mode($mode !== '' ? $mode : (string)($place['default_display_mode'] ?? 'exact'));
    $name = trim((string)($place['name'] ?? ''));
    $area = trim((string)($place['area_label'] ?? ''));
    $locality = trim((string)($place['locality'] ?? ''));
    $region = trim((string)($place['region'] ?? ''));
    $country = trim((string)($place['country'] ?? ''));

    if ($mode === 'city') {
        $primary = $locality !== '' ? $locality : ($region !== '' ? $region : $country);
        $secondary = $locality !== '' && $region !== '' ? $region : ($country !== $primary ? $country : '');
    } elseif ($mode === 'area') {
        // Never the place's name: its area, else its city, its region or its
        // country. A place with none of them shows no place.
        $primary = $area !== '' ? $area : ($locality !== '' ? $locality : ($region !== '' ? $region : $country));
        $fromRegion = $area === '' && $locality === '' && $region !== '';
        $secondaryParts = array_values(array_filter([$locality !== $primary ? $locality : '', $fromRegion ? '' : $region], static fn(string $value): bool => $value !== ''));
        $secondary = implode(', ', array_unique($secondaryParts));
        if ($secondary === '' && $country !== $primary) {
            $secondary = $country;
        }
    } else {
        $primary = $name;
        $secondary = bms_place_location_line($place);
    }

    return [
        'mode' => $mode,
        'primary' => trim($primary),
        'secondary' => trim($secondary),
    ];
}

/**
 * The text a Stream Post with no text and no media is given its generated
 * title, search title, description and slug from, made from its place
 * $fields (location_*) as the post shows the place: "Checked in at" and the
 * first label of bms_place_public_labels(), so the city for City only, the
 * area for Approximate area, and the place's name only where the post shows
 * it. '' when the post shows no place.
 */
function bms_place_check_in_text(array $fields): string
{
    $place = bms_place_from_page(['front_matter' => $fields]);
    if ($place === null) {
        return '';
    }
    $label = trim((string)(bms_place_public_labels($place)['primary'] ?? ''));
    return $label !== '' ? bms_place_check_in_line($label) : '';
}

/** The place as the post's page shows it, in one line, such as "Rose Café, Indianapolis, IN", or '' when it shows none. */
function bms_place_shown_label(array $page): string
{
    $view = bms_place_location_view_data($page);
    return $view === null ? '' : implode(', ', array_filter([$view['primary'], $view['secondary']], static fn(string $part): bool => $part !== ''));
}

/** The line a check-in at the place shown as $label is named after. */
function bms_place_check_in_line(string $label): string
{
    return 'Checked in at ' . $label . '.';
}

/**
 * The place the Stream Post $page's address names and the post no longer
 * shows, by the name the address has it under, or ''. The place is the
 * post's own, shown another way now, or one it had before, which its
 * revisions keep. A name the post shows, with its place or in its text, is
 * not one it hides.
 */
function bms_place_hidden_in_address(array $page): string
{
    $slug = bms_slugify((string)($page['slug'] ?? ''));
    $places = [bms_place_from_page($page)];
    try {
        $stmt = bms_db()->prepare('SELECT content_front_matter FROM ' . bms_table('revisions') . " WHERE post_id = ? AND content_front_matter LIKE '%\"location_name\"%' ORDER BY id DESC LIMIT 100");
        $stmt->execute([(int)($page['post_id'] ?? 0)]);
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $frontMatter) {
            $places[] = bms_place_from_page(['front_matter' => (array)json_decode((string)$frontMatter, true)]);
        }
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_place_hidden_in_address', $e);
    }
    $words = static fn(string $text): string => '-' . bms_slug_text($text) . '-';
    $view = bms_place_location_view_data($page);
    $shown = $words((string)($view['primary'] ?? '')) . $words((string)($view['secondary'] ?? '')) . $words(bms_stream_clean_text_for_seo((string)($page['body'] ?? '')));
    foreach (array_filter($places) as $place) {
        foreach (array_keys(bms_place_display_modes()) as $mode) {
            $label = (string)bms_place_public_labels($place, $mode)['primary'];
            if (bms_slug_text($label) === '' || str_contains($shown, $words($label))) {
                continue;
            }
            // An address made from a long name holds only the start of it.
            $made = bms_slugify(bms_stream_slug_base(bms_place_check_in_line($label)));
            if (str_contains($words($slug), $words($label)) || $slug === $made || preg_match('/^' . preg_quote($made, '/') . '-\d{1,3}$/D', $slug) === 1) {
                return $label;
            }
        }
    }
    return '';
}

function bms_place_snapshot_fields(array $place, string $displayMode = ''): array
{
    return [
        'location_place_id' => (string)(int)($place['id'] ?? 0),
        'location_name' => (string)($place['name'] ?? ''),
        'location_category' => bms_place_normalize_category((string)($place['category'] ?? 'other')),
        'location_area' => (string)($place['area_label'] ?? ''),
        'location_locality' => (string)($place['locality'] ?? ''),
        'location_region' => (string)($place['region'] ?? ''),
        'location_country' => (string)($place['country'] ?? ''),
        'location_display_mode' => bms_place_normalize_display_mode($displayMode !== '' ? $displayMode : (string)($place['default_display_mode'] ?? 'exact')),
    ];
}

function bms_place_from_page(array $page): ?array
{
    $frontMatter = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $placeId = (int)($page['location_place_id'] ?? $frontMatter['location_place_id'] ?? 0);
    $name = trim((string)($page['location_name'] ?? $frontMatter['location_name'] ?? ''));
    $locality = trim((string)($page['location_locality'] ?? $frontMatter['location_locality'] ?? ''));
    if ($placeId < 1 && $name === '' && $locality === '') {
        return null;
    }

    return [
        'id' => $placeId,
        'name' => $name,
        'category' => bms_place_normalize_category((string)($page['location_category'] ?? $frontMatter['location_category'] ?? 'other')),
        'area_label' => (string)($page['location_area'] ?? $frontMatter['location_area'] ?? ''),
        'locality' => $locality,
        'region' => (string)($page['location_region'] ?? $frontMatter['location_region'] ?? ''),
        'country' => (string)($page['location_country'] ?? $frontMatter['location_country'] ?? ''),
        'default_display_mode' => bms_place_normalize_display_mode((string)($page['location_display_mode'] ?? $frontMatter['location_display_mode'] ?? 'exact')),
    ];
}

/** The fields that hold a post's own copy of its place. */
const BMS_PLACE_FIELDS = ['location_place_id', 'location_name', 'location_category', 'location_area', 'location_locality', 'location_region', 'location_country', 'location_display_mode'];

/**
 * The place of the Stream Post the form being sent holds. A post keeps its own
 * copy of its place: it takes a new one from Local Places only when the place
 * was picked in this form (location_place_picked), or is another place than
 * the form was opened with. Without either, the copy the form was opened with
 * stays, by the name it had, whatever became of the place since. "Show as"
 * sets how this post shows its copy. $stored is the post the form edits; a
 * new post has none.
 */
function bms_place_request_fields(?array $stored = null): array
{
    if (!array_key_exists('location_control_present', $_POST)) {
        return bms_fields_held((array)$stored, BMS_PLACE_FIELDS);
    }
    $kept = bms_fields_as_opened('location_as_opened', $stored, BMS_PLACE_FIELDS);
    $sentId = trim(bms_request_text($_POST, 'location_place_id'));
    $placeId = max(0, (int)$sentId);
    // A place without an ID, as a Markdown file can give a post one, is sent
    // as 0 until Remove takes it off, which sends nothing.
    $same = $placeId === (int)($kept['location_place_id'] ?? 0) && ($placeId > 0 || ($sentId === '0' && bms_place_from_page(['front_matter' => $kept]) !== null));
    $picked = (string)($_POST['location_place_picked'] ?? '') === '1';
    $place = !$same || $picked ? bms_place_get($placeId) : null;
    if ($place !== null) {
        return bms_place_snapshot_fields($place, (string)($_POST['location_display_mode'] ?? ''));
    }
    if ($same) {
        $mode = bms_place_normalize_display_mode(bms_request_text($_POST, 'location_display_mode', $kept['location_display_mode'] ?? ''));
        // Left alone, it is stored as it was, also where that says no mode.
        return $mode === bms_place_normalize_display_mode($kept['location_display_mode'] ?? '') ? $kept : ['location_display_mode' => $mode] + $kept;
    }
    return [];
}

/**
 * The script of the Local Places picker on an Admin screen that shows
 * bms_place_picker_markup(): assets/local-places.js. It uses
 * assets/shared.js, which the Admin layout loads first. On public pages the
 * composer loads it when it opens (assets/stream-owner.js), from the address
 * the picker names in data-local-places-script.
 */
function bms_place_picker_script_tags(): void
{
    echo '<script src="' . htmlspecialchars(bms_admin_asset_url('assets/local-places.js'), ENT_QUOTES, 'UTF-8') . '" defer></script>';
}

function bms_place_picker_markup(array $page = [], string $context = 'editor'): string
{
    $places = bms_places_list();
    $more = count($places) < 250 ? 0 : bms_places_query('', '', 1)['total'] - count($places);
    $selected = bms_place_from_page($page);
    $knownPlaceIds = array_map(static fn(array $place): int => (int)($place['id'] ?? 0), $places);
    // 0 is a place without an ID; the form sends nothing for no place (bms_place_request_fields()).
    $selectedId = (int)($selected['id'] ?? 0);
    $selectedMode = bms_place_normalize_display_mode((string)($selected['default_display_mode'] ?? 'exact'));
    $selectedLabels = $selected ? bms_place_public_labels($selected, $selectedMode) : ['primary' => '', 'secondary' => ''];
    if ($selected && $selectedLabels['primary'] === '') {
        // The post shows nothing of it this way, but it has a place.
        $selectedLabels = ['primary' => (string)current(array_filter([trim((string)$selected['name']), trim((string)$selected['area_label']), bms_place_location_line($selected), 'Saved place'])), 'secondary' => 'Not shown in the post this way'];
    }
    $context = $context === 'front' ? 'front' : 'editor';
    // A form given back after a refused save keeps that its place was picked in
    // it: the editor hands over what was sent in $page['typed'].
    $sent = (array)($page['typed'] ?? $_POST);
    $picked = $selectedId > 0 && (string)($sent['location_place_picked'] ?? '') === '1' && (int)($sent['location_place_id'] ?? 0) === $selectedId;
    $pickerId = 'local-places-' . $context;
    $dialogTitleId = $pickerId . '-dialog-title';
    $nearbyEndpoint = bms_admin_url('places-nearby.php');
    $saveEndpoint = bms_admin_url('places-save.php');

    ob_start();
    ?>
    <div id="<?= htmlspecialchars($pickerId, ENT_QUOTES, 'UTF-8') ?>" class="local-places-picker local-places-picker-<?= htmlspecialchars($context, ENT_QUOTES, 'UTF-8') ?>" data-local-places data-nearby-endpoint="<?= htmlspecialchars($nearbyEndpoint, ENT_QUOTES, 'UTF-8') ?>" data-save-endpoint="<?= htmlspecialchars($saveEndpoint, ENT_QUOTES, 'UTF-8') ?>"<?= $context === 'front' ? ' data-local-places-script="' . htmlspecialchars(bms_admin_asset_url('assets/local-places.js'), ENT_QUOTES, 'UTF-8') . '"' . ($selected ? '' : ' hidden') : '' ?>>
      <input type="hidden" name="location_control_present" value="1">
      <input type="hidden" name="location_place_id" value="<?= $selected ? $selectedId : '' ?>" data-place-id>
      <input type="hidden" name="location_place_picked" value="<?= $picked ? '1' : '0' ?>" data-place-picked>

      <?php if ($context === 'editor'): ?>
        <div class="editor-card-heading"><h3>Location</h3></div>
        <p class="field-help">Choose a saved place or find one nearby. Place details are managed under Admin → Local Places.</p>
      <?php endif; ?>

      <div class="local-places-selected<?= $selected ? ' is-selected' : '' ?>" data-place-selected<?php if ($selected): ?> data-place-name="<?= htmlspecialchars((string)$selected['name'], ENT_QUOTES, 'UTF-8') ?>" data-place-area="<?= htmlspecialchars((string)$selected['area_label'], ENT_QUOTES, 'UTF-8') ?>" data-place-locality="<?= htmlspecialchars((string)$selected['locality'], ENT_QUOTES, 'UTF-8') ?>" data-place-region="<?= htmlspecialchars((string)$selected['region'], ENT_QUOTES, 'UTF-8') ?>" data-place-country="<?= htmlspecialchars((string)$selected['country'], ENT_QUOTES, 'UTF-8') ?>"<?php endif; ?>>
        <div class="local-places-selected-copy">
          <strong data-place-selected-primary><?= htmlspecialchars((string)$selectedLabels['primary'], ENT_QUOTES, 'UTF-8') ?></strong>
          <span data-place-selected-secondary><?= htmlspecialchars((string)$selectedLabels['secondary'], ENT_QUOTES, 'UTF-8') ?></span>
        </div>
        <div class="local-places-selected-actions">
          <button type="button" class="local-places-change" data-place-change<?= $selected ? '' : ' hidden' ?>>Change</button>
          <button type="button" class="local-places-remove" data-place-remove<?= $selected ? '' : ' hidden' ?>>Remove</button>
        </div>
      </div>

      <div class="local-places-show-as" data-place-show-as<?= $selected ? '' : ' hidden' ?>>
        <div class="local-places-controls">
          <label>
            <span class="field-label">Show as</span>
            <select name="location_display_mode" data-place-display-mode>
              <?php foreach (bms_place_display_modes() as $modeKey => $modeLabel): ?>
                <option value="<?= htmlspecialchars($modeKey, ENT_QUOTES, 'UTF-8') ?>"<?= $modeKey === $selectedMode ? ' selected' : '' ?>><?= htmlspecialchars($modeLabel, ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
            </select>
          </label>
        </div>
      </div>

      <div class="local-places-picker-body" data-place-picker-body<?= $selected ? ' hidden' : '' ?>>
        <?php if ($places): ?>
          <div class="local-places-create-fields local-places-search">
            <label><span class="field-label">Search by name</span><input type="search" maxlength="190" autocomplete="off" data-place-search></label>
          </div>
        <?php endif; ?>
        <div class="local-places-controls">
          <label>
            <span class="field-label">Saved place</span>
            <select data-place-select>
              <option value="">Choose a saved place</option>
              <?php if ($selected && $selectedId > 0 && !in_array($selectedId, $knownPlaceIds, true)): ?>
                <option value="<?= $selectedId ?>" data-place-name="<?= htmlspecialchars((string)$selected['name'], ENT_QUOTES, 'UTF-8') ?>" data-place-area="<?= htmlspecialchars((string)$selected['area_label'], ENT_QUOTES, 'UTF-8') ?>" data-place-locality="<?= htmlspecialchars((string)$selected['locality'], ENT_QUOTES, 'UTF-8') ?>" data-place-region="<?= htmlspecialchars((string)$selected['region'], ENT_QUOTES, 'UTF-8') ?>" data-place-country="<?= htmlspecialchars((string)$selected['country'], ENT_QUOTES, 'UTF-8') ?>" data-place-mode="<?= htmlspecialchars($selectedMode, ENT_QUOTES, 'UTF-8') ?>" selected><?= htmlspecialchars(trim((string)$selectedLabels['primary'] . ((string)$selectedLabels['secondary'] !== '' ? ' · ' . (string)$selectedLabels['secondary'] : '')), ENT_QUOTES, 'UTF-8') ?></option>
              <?php endif; ?>
              <?php foreach ($places as $place): ?>
                <?php $labels = bms_place_public_labels($place, (string)$place['default_display_mode']); ?>
                <option value="<?= (int)$place['id'] ?>" data-place-name="<?= htmlspecialchars((string)$place['name'], ENT_QUOTES, 'UTF-8') ?>" data-place-area="<?= htmlspecialchars((string)$place['area_label'], ENT_QUOTES, 'UTF-8') ?>" data-place-locality="<?= htmlspecialchars((string)$place['locality'], ENT_QUOTES, 'UTF-8') ?>" data-place-region="<?= htmlspecialchars((string)$place['region'], ENT_QUOTES, 'UTF-8') ?>" data-place-country="<?= htmlspecialchars((string)$place['country'], ENT_QUOTES, 'UTF-8') ?>" data-place-mode="<?= htmlspecialchars((string)$place['default_display_mode'], ENT_QUOTES, 'UTF-8') ?>"<?= (int)$place['id'] === $selectedId ? ' selected' : '' ?>><?= htmlspecialchars(trim((string)$labels['primary'] . ((string)$labels['secondary'] !== '' ? ' · ' . (string)$labels['secondary'] : '')), ENT_QUOTES, 'UTF-8') ?></option>
              <?php endforeach; ?>
              <?php if ($more > 0): ?><option value="" disabled><?= $more === 1 ? '1 more place' : $more . ' more places' ?>: search by name</option><?php endif; ?>
            </select>
          </label>
          <button type="button" class="button-link secondary local-places-nearby-button" data-place-nearby>Find nearby</button>
        </div>

        <div class="local-places-nearby" data-place-nearby-results hidden></div>
        <p class="local-places-status field-help" data-place-status aria-live="polite"></p>
        <button type="button" class="local-places-add-button" data-place-create-open>+ Add a new place</button>
      </div>

      <div class="local-places-create-modal" data-place-create-modal hidden>
        <button type="button" class="local-places-create-backdrop" aria-label="Close add place dialog" data-place-create-close></button>
        <section class="local-places-create-dialog" role="dialog" aria-modal="true" aria-labelledby="<?= htmlspecialchars($dialogTitleId, ENT_QUOTES, 'UTF-8') ?>">
          <div class="local-places-create-header">
            <h3 id="<?= htmlspecialchars($dialogTitleId, ENT_QUOTES, 'UTF-8') ?>" class="heading-flush">Add a place</h3>
            <button type="button" class="local-places-create-close" aria-label="Close" data-place-create-close>×</button>
          </div>
          <div class="local-places-create-fields">
            <label><span class="field-label">Place name</span><input type="text" maxlength="190" autocomplete="off" data-place-new-name></label>
            <label><span class="field-label">Public location label <small>optional</small></span><input type="text" maxlength="190" placeholder="Columbus, Indiana" autocomplete="address-level2" data-place-new-public-label></label>
            <p class="field-help">The device location is saved privately so Bonumark Stream can recognize this place nearby later. Only the place name and public label can appear on posts.</p>
            <p class="local-places-create-status field-help" data-place-create-status aria-live="polite"></p>
          </div>
          <div class="local-places-create-actions">
            <button type="button" class="button-link secondary" data-place-create-close>Cancel</button>
            <button type="button" class="primary-button" data-place-save>Save and use</button>
          </div>
        </section>
      </div>
    </div>
    <?php
    return (string)ob_get_clean();
}

function bms_place_location_view_data(array $page): ?array
{
    $place = bms_place_from_page($page);
    if ($place === null) {
        return null;
    }
    $labels = bms_place_public_labels($place, (string)$place['default_display_mode']);
    if ($labels['primary'] === '') {
        return null;
    }
    return [
        'place' => $place,
        'primary' => (string)$labels['primary'],
        'secondary' => (string)$labels['secondary'],
        'display_mode' => (string)$labels['mode'],
    ];
}

function bms_render_stream_location(array $page): string
{
    $view = bms_place_location_view_data($page);
    if ($view === null || !function_exists('bms_render_public_theme_template')) {
        return '';
    }
    return bms_render_public_theme_template('location', $view);
}
