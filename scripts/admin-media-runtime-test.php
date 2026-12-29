<?php
/**
 * Admin media HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Also: the Media Library loads its stylesheet, and its cards share one
 * details dialog with the one Markdown field in place of a field on each
 * card. Quick Post refuses more than four photos, saves photos as the
 * post's gallery in the order sent, and when a save fails after its photos
 * were stored, keeps no media record and no file of them.
 *
 * Work 65D: an image named by a library file's original upload name shows
 * that file, and a lookup the database cannot answer is logged once a
 * request. No query of the application names a placeholder twice.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_media_test_ids(string $html): array
{
    preg_match_all('/<input\b[^>]*name="media_ids\[\]"[^>]*value="([^"]+)"/', $html, $matches);
    return array_map('intval', $matches[1]);
}

function bms_media_test_row(PDO $pdo, string $prefix, int $id): array
{
    $statement = $pdo->prepare("SELECT * FROM `{$prefix}media` WHERE id=?");
    $statement->execute([$id]);
    return $statement->fetch() ?: [];
}

/**
 * Work 65D: the placeholders the application's PHP under $root names twice
 * in one query, which the database refuses when it prepares the query: in
 * one SQL string, or built from a name and a variable, as ':name' . $index,
 * twice in one function. editor-v087.php is left out: it keeps v0.8.7's
 * editor as it was, faults included, so it gives the bytes v0.8.7 gave.
 */
function bms_media_test_reused_placeholders(string $root): array
{
    $found = [];
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
    foreach ($files as $file) {
        $relative = substr((string)$file, strlen($root) + 1);
        if (!str_ends_with($relative, '.php') || preg_match('#^(scripts|media|sessions)/#', $relative) === 1 || $relative === '_bonumark_stream/app/editor-v087.php') {
            continue;
        }
        $tokens = array_values(array_filter(token_get_all((string)file_get_contents((string)$file)), static fn($token): bool => !is_array($token) || !in_array($token[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $function = '';
        $built = [];
        foreach ($tokens as $index => $token) {
            if (is_array($token) && $token[0] === T_FUNCTION && is_array($tokens[$index + 1] ?? null) && $tokens[$index + 1][0] === T_STRING) {
                $function = $tokens[$index + 1][1];
            }
            if (!is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
                continue;
            }
            $text = substr($token[1], 1, -1);
            if (preg_match('/\b(?:SELECT|INSERT|UPDATE|DELETE)\b/', $text) === 1 && preg_match_all('/(?<![:\w]):([a-z_][a-z0-9_]*)/i', $text, $names) > 0) {
                foreach (array_count_values($names[1]) as $name => $count) {
                    if ($count > 1) {
                        $found[] = $relative . ':' . $token[2] . ' :' . $name;
                    }
                }
            }
            if (preg_match('/(?<![:\w]):([a-z_][a-z0-9_]*)$/i', $text, $name) === 1 && ($tokens[$index + 1] ?? null) === '.' && is_array($tokens[$index + 2] ?? null) && $tokens[$index + 2][0] === T_VARIABLE) {
                $key = $function . ' :' . $name[1] . ' . ' . $tokens[$index + 2][1];
                if (isset($built[$key])) {
                    $found[] = $relative . ':' . $token[2] . ' ' . $key;
                }
                $built[$key] = true;
            }
        }
    }
    return $found;
}

/** A page as a DOM, to read its cards, fields and links. */
function bms_media_test_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/**
 * Whether the page links the stylesheet at $path, such as
 * /assets/admin-media-library.css, and the site serves it as CSS: the h=
 * fingerprint of the link is the start of the SHA-256 of the file served.
 */
function bms_media_test_stylesheet(string $site, string $html, string $path): bool
{
    foreach (bms_media_test_xpath($html)->query('//link[@rel="stylesheet"][@href]') as $link) {
        $href = $link->getAttribute('href');
        if ((string)parse_url($href, PHP_URL_PATH) !== $path) {
            continue;
        }
        parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
        $jar = [];
        $css = bts_request($site, $href, $jar);
        return $css['status'] === 200 && str_starts_with(bts_header($css, 'Content-Type'), 'text/css') && $css['body'] !== ''
            && ($query['h'] ?? '') === substr(hash('sha256', $css['body']), 0, 16);
    }
    return false;
}

/** A PNG of $width by $height pixels in one colour, made with GD. */
function bms_media_test_png(int $width, int $height, array $rgb): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefill($image, 0, 0, imagecolorallocate($image, $rgb[0], $rgb[1], $rgb[2]));
    ob_start();
    imagepng($image);
    return (string)ob_get_clean();
}

/** Every file under the site's media folder, relative to the site, sorted. */
function bms_media_test_files(string $root): array
{
    clearstatcache();
    $files = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/media', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->isFile()) {
            $files[] = substr($file->getPathname(), strlen($root) + 1);
        }
    }
    sort($files);
    return $files;
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Media Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test', 'stream_published_at_utc_cutover' => '2025-01-01 00:00:00', 'media_upload_limit_mb' => '1'],
    'accounts' => ['commenter' => 'commenter'],
    'php_ini' => ['upload_max_filesize=4M', 'post_max_size=5M'],
]);
$prefix = bts_site($site)['prefix'];
$root = bts_site($site)['root'];
require $root . '/_bonumark_stream/app/database.php';
require $root . '/_bonumark_stream/app/media.php';
$pdo = bms_db();
bts_expect(!$pdo->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'Media search uses native PDO prepared statements');
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$sessions = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}

$owner =& $sessions['owner'];
$empty = bts_request($site, '/admin/media.php', $owner);
bts_expect($empty['status'] === 200 && str_contains($empty['body'], 'No media yet'), 'Empty library renders a useful empty state');
$emptyTrash = bts_request($site, '/admin/media.php?status=trash', $owner);
bts_expect($emptyTrash['status'] === 200 && str_contains(strtolower($emptyTrash['body']), 'trash is empty'), 'Empty Trash renders its distinct empty state');
$uploadPage = bts_request($site, '/admin/media-upload.php', $owner);
$token = bts_token($uploadPage['body']);
bts_expect(str_contains($uploadPage['body'], 'Maximum size: 1 MB') && str_contains($uploadPage['body'], bms_allowed_media_accept_attribute()), 'Upload destination preserves accepted types and configured size limit');

$ownerId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='owner'")->fetchColumn();
$commenterId = (int)$pdo->query("SELECT id FROM `{$prefix}users` WHERE username='commenter'")->fetchColumn();
$longName = str_repeat('Long-original-file-name-', 8) . 'final-marker.png';
$longCaption = str_repeat('Caption with <markup> & quoted "metadata". ', 10);
$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jP1sAAAAASUVORK5CYII=');
$seed = $pdo->prepare("INSERT INTO `{$prefix}media` (filename,original_filename,public_path,mime_type,file_size,width,height,alt_text,caption,uploaded_by,privacy_status,privacy_note,image_variants_json,trashed_at,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");
$fixtures = [
    ['clean', 'amber-photo.png', 'image/png', 'Amber accessibility marker', 'First caption', 'cleaned', '', null],
    ['warning', $longName, 'image/png', 'Cobalt alt marker', $longCaption, 'unconfirmed', 'Privacy warning marker: removal could not be confirmed.', null],
    ['document', 'quartz-notes.txt', 'text/plain', 'Document description', 'Document caption', 'not_applicable', '', null],
    ['legacy', 'legacy-photo.png', 'image/png', '', '', 'legacy_unchecked', '', null],
    ['unknown', 'unknown-photo.png', 'image/png', '', '', 'unknown', '', null],
    ['trash', 'trashed-photo.png', 'image/png', 'Trashed image', 'Trashed caption', 'cleaned', '', '2026-01-10 12:00:00'],
];
$ids = [];
foreach ($fixtures as $n => [$key, $name, $mime, $alt, $caption, $privacy, $note, $trashDate]) {
    $filename = 'bms-' . str_pad((string)($n + 1), 24, '0', STR_PAD_LEFT) . ($mime === 'text/plain' ? '.txt' : '.png');
    $relative = 'media/' . $filename;
    file_put_contents($root . '/' . $relative, $mime === 'text/plain' ? "Synthetic document.\n" : $png);
    $seed->execute([$filename, $name, $relative, $mime, filesize($root . '/' . $relative), $mime === 'text/plain' ? null : 1, $mime === 'text/plain' ? null : 1, $alt, $caption, $key === 'document' ? $commenterId : $ownerId, $privacy, $note, null, $trashDate, sprintf('2026-01-%02d 12:00:00', $n + 1), sprintf('2026-01-%02d 12:00:00', $n + 1)]);
    $ids[$key] = (int)$pdo->lastInsertId();
}

// Work 65D: an image named by a library file's original upload name shows
// that file, whose stored name is another; and a lookup the database
// cannot answer says why in the error log, once a request, while the page
// still shows the image at its written address.
$byName = (array)bts_run($site, <<<'PHP'
    require_once __DIR__ . '/_bonumark_stream/app/media.php';
    require_once __DIR__ . '/_bonumark_stream/app/markdown.php';
    $found = [
        'path' => bms_media_find_existing_public_path_by_filename('amber-photo.png'),
        'html' => bms_markdown_to_html('![Amber](https://example.com/photos/amber-photo.png)', false),
    ];
    $log = tempnam(sys_get_temp_dir(), 'bms-media-lookup-');
    $previous = ini_set('error_log', $log);
    $pdo->exec('RENAME TABLE `' . $prefix . 'media` TO `' . $prefix . 'media_away`');
    try {
        $failed = [
            'path' => bms_media_find_existing_public_path_by_filename('amber-photo.png'),
            'again' => bms_media_find_existing_public_path_by_filename('cobalt.png'),
            'html' => bms_markdown_to_html('![Amber](https://example.com/photos/amber-photo.png)', false),
        ];
    } finally {
        $pdo->exec('RENAME TABLE `' . $prefix . 'media_away` TO `' . $prefix . 'media`');
        ini_set('error_log', $previous === false ? '' : $previous);
    }
    $failed['log'] = (string)file_get_contents($log);
    unlink($log);
    bts_out(['found' => $found, 'failed' => $failed]);
    PHP);
$amber = 'media/bms-' . str_pad('1', 24, '0', STR_PAD_LEFT) . '.png';
bts_expect(($byName['found']['path'] ?? '') === $amber && str_contains((string)($byName['found']['html'] ?? ''), '<img src="/' . $amber . '" alt="Amber"'), 'An image named by the original upload name of a library file shows that file, stored as ' . basename($amber) . ' (' . bts_show($byName['found'] ?? null) . ')');
$lookupLog = (string)($byName['failed']['log'] ?? '');
bts_expect(($byName['failed']['path'] ?? null) === '' && ($byName['failed']['again'] ?? null) === '' && str_contains((string)($byName['failed']['html'] ?? ''), '<img src="https://example.com/photos/amber-photo.png" alt="Amber"'), 'Without its table, the lookup finds nothing and the page shows the image at its written address');
bts_expect(substr_count($lookupLog, 'Bonumark Stream lookup failed [bms_media_find_existing_public_path_by_filename]: SQLSTATE[42S02]') === 1 && substr_count($lookupLog, 'lookup failed') === 1, 'The error log says once why the lookup found nothing (' . bts_show(trim($lookupLog)) . ')');
$reused = bms_media_test_reused_placeholders($root);
bts_check($reused === [], 'No query of the application names a placeholder twice (' . implode(', ', $reused) . ')');
$active = bts_request($site, '/admin/media.php', $owner);
$trash = bts_request($site, '/admin/media.php?status=trash', $owner);
bts_expect(bms_media_test_ids($active['body']) === array_reverse(array_values(array_diff_key($ids, ['trash' => true]))), 'Active view retains created-date ordering and excludes Trash');
bts_expect(bms_media_test_ids($trash['body']) === [$ids['trash']], 'Trash view contains only trashed records');
bts_expect(in_array($ids['document'], bms_media_test_ids($active['body']), true), 'Sole publisher retains management of media uploaded by any account');
$views = bts_links(bts_landmark($active['body'], 'status-tabs'));
bts_expect(array_map(static fn(array $link): string => preg_replace('/\s+/', ' ', $link['label']), $views) === ['Active 5', 'Trash 1'], 'Active and Trash counts reflect all records in each status');
bts_expect(($views[0]['aria-current'] ?? '') === 'page' && !isset($views[1]['aria-current']), 'Current view is exposed semantically');
bts_expect(preg_match_all('/<h1\b/', $active['body']) === 1 && preg_match('/<h1[^>]*>Media<\/h1>/', $active['body']) === 1, 'Library has one clear Media heading');
bts_expect(str_contains($active['body'], '<label for="media_search">Search media</label>') && str_contains($active['body'], '<label for="bulk_action">Bulk action</label>'), 'Search and bulk actions have visible native labels');
bts_expect(str_contains($active['body'], htmlspecialchars($longName, ENT_QUOTES, 'UTF-8')) && str_contains($active['body'], htmlspecialchars($longCaption, ENT_QUOTES, 'UTF-8')), 'Long original filenames and metadata are preserved and escaped');
bts_expect(!str_contains($active['body'], '<markup>'), 'Caption markup cannot become HTML');
bts_expect(str_contains($active['body'], 'media-library-file-badge') && str_contains($active['body'], 'Text'), 'Non-image file has an identifiable type representation');
foreach (['Metadata removed', 'Metadata warning', 'Filename randomized', 'Legacy file', 'Not checked'] as $label) {
    bts_expect(str_contains($active['body'], $label), 'Privacy presentation retains ' . $label);
}
foreach (['Privacy warning marker', 'before media privacy status was tracked', 'Metadata status was not confirmed'] as $note) {
    bts_expect(str_contains($active['body'], $note), 'Details data exposes privacy explanation: ' . $note);
}
foreach (['data-media-detail-alt', 'data-media-detail-caption', 'data-media-detail-markdown', 'data-media-detail-copy', 'data-media-detail-edit', 'data-media-detail-view', 'data-media-details-close'] as $hook) {
    bts_expect(str_contains($active['body'], $hook), 'Details retains supported control ' . $hook);
}
$details = array_filter(bts_links($active['body']), static fn(array $link): bool => str_contains($link['class'] ?? '', 'media-library-details-button'));
bts_expect(count($details) === 5 && count(array_filter($details, static fn(array $link): bool => str_starts_with($link['href'], '/admin/media-edit.php?id='))) === 5, 'Details offers a native full-editor fallback without JavaScript');
bts_expect(!str_contains($active['body'], 'value="delete_permanently"') && str_contains($trash['body'], 'value="restore"') && str_contains($trash['body'], 'value="delete_permanently"'), 'Irreversible deletion is available only in Trash controls');
bts_expect(str_contains($trash['body'], 'data-confirm=') && str_contains(strtolower($trash['body']), 'cannot be undone'), 'Trash retains explicit permanent-deletion warning and confirmation hook');
bts_expect(str_contains($trash['body'], 'data-media-markdown=""'), 'Trashed items do not offer insertion Markdown in library details');

foreach (['media-upload.php', 'media-regenerate.php', 'media-edit.php?id=' . $ids['clean']] as $route) {
    $response = bts_request($site, '/admin/' . $route, $owner);
    bts_expect($response['status'] === 200, 'Existing ' . $route . ' destination remains operational');
}
$invalid = bts_request($site, '/admin/media.php?status=invalid', $owner);
bts_expect(bms_media_test_ids($invalid['body']) === bms_media_test_ids($active['body']), 'Invalid status retains existing Active default');
$all = bts_request($site, '/admin/media.php?status=all', $owner);
bts_expect(count(bms_media_test_ids($all['body'])) === 6, 'Existing all-status retrieval remains supported');

// Positive searches must return real records. An empty result from a
// swallowed query error must never count as a successful matching search.
$beforeSearch = $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id")->fetchAll();
foreach (['AMBER' => $ids['clean'], 'cobalt' => $ids['warning'], 'quartz' => $ids['document'], 'First caption' => $ids['clean'], 'bms-' . str_pad('3', 24, '0', STR_PAD_LEFT) . '.txt' => $ids['document']] as $query => $id) {
    $response = bts_request($site, '/admin/media.php?s=' . rawurlencode(' ' . $query . ' '), $owner);
    bts_expect($response['status'] === 200 && str_contains($response['body'], 'id="media_search"') && str_contains($response['body'], 'aria-label="Media views"') && str_contains($response['body'], 'value="' . htmlspecialchars($query, ENT_QUOTES, 'UTF-8') . '"'), 'Matching search returns a valid rendered form with trimmed query: ' . $query);
    bts_expect(bms_media_test_ids($response['body']) === [$id] && !str_contains($response['body'], 'No matching media'), 'Trimmed case-insensitive search returns expected match for ' . $query);
}
foreach (['original filename' => 'TRASHED-PHOTO.PNG', 'filename' => 'bms-' . str_pad('6', 24, '0', STR_PAD_LEFT) . '.png', 'alt text' => 'Trashed image', 'caption' => 'Trashed caption'] as $field => $query) {
    $response = bts_request($site, '/admin/media.php?status=trash&s=' . rawurlencode(' ' . $query . ' '), $owner);
    bts_expect($response['status'] === 200 && bms_media_test_ids($response['body']) === [$ids['trash']] && !str_contains($response['body'], 'No matching media'), 'Trash search matches ' . $field . ' with native prepares');
    $response = bts_request($site, '/admin/media.php?status=active&s=' . rawurlencode($query), $owner);
    bts_expect($response['status'] === 200 && bms_media_test_ids($response['body']) === [] && str_contains($response['body'], 'No matching media'), 'Active search excludes trashed ' . $field . ' match');
}
foreach (['AMBER', 'cobalt', 'quartz', 'First caption', 'bms-' . str_pad('3', 24, '0', STR_PAD_LEFT) . '.txt'] as $query) {
    $response = bts_request($site, '/admin/media.php?status=trash&s=' . rawurlencode($query), $owner);
    bts_expect($response['status'] === 200 && bms_media_test_ids($response['body']) === [] && str_contains($response['body'], 'No matching media'), 'Trash search excludes active match for ' . $query);
}
foreach (['active', 'trash'] as $status) {
    foreach (['missing-fixture', "' OR 1=1 --"] as $query) {
        $noMatch = bts_request($site, '/admin/media.php?status=' . $status . '&s=' . rawurlencode($query), $owner);
        bts_expect($noMatch['status'] === 200 && bms_media_test_ids($noMatch['body']) === [] && str_contains($noMatch['body'], 'No matching media'), ucfirst($status) . ' nonmatching search returns the distinct no-match state: ' . $query);
    }
}
foreach ([['active', 'a%ber', [$ids['clean']]], ['active', 'co_alt', [$ids['warning']]], ['trash', 'trashed%caption', [$ids['trash']]], ['all', 'photo.png', [$ids['trash'], $ids['unknown'], $ids['legacy'], $ids['clean']]]] as [$status, $query, $expectedIds]) {
    $response = bts_request($site, '/admin/media.php?status=' . $status . '&s=' . rawurlencode($query), $owner);
    bts_expect($response['status'] === 200 && bms_media_test_ids($response['body']) === $expectedIds, 'Search preserves LIKE wildcards, status and date ordering: ' . $status . ' / ' . $query);
}
bts_expect($beforeSearch === $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id")->fetchAll(), 'Searches preserve every media record');
$clear = array_filter(bts_links($noMatch['body']), static fn(array $link): bool => $link['label'] === 'Clear search');
bts_expect($clear !== [] && count(array_filter($clear, static fn(array $link): bool => $link['href'] === '/admin/media.php?status=trash')) === count($clear), 'Clear search retains the current Trash view');

$snapshot = $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id")->fetchAll();
foreach ([['', [$ids['clean']], 'Choose a bulk media action.'], ['trash', [], 'Select at least one media item first.'], ['invalid', [$ids['clean']], 'Unsupported bulk media action.']] as [$action, $selected, $message]) {
    $response = bts_request($site, '/admin/media.php', $owner, ['csrf_token' => $token, 'bulk_action' => $action, 'media_ids' => $selected]);
    $feedback = bts_request($site, '/admin/media.php', $owner);
    bts_expect($response['status'] === 302 && str_contains($feedback['body'], $message), 'Invalid/empty bulk request reports ' . $message);
}
bts_expect($snapshot === $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id")->fetchAll(), 'Invalid bulk requests preserve every media record');
$response = bts_request($site, '/admin/media.php', $owner, ['csrf_token' => $token, 'bulk_action' => 'delete_permanently', 'media_ids' => [$ids['clean']]]);
$feedback = bts_request($site, '/admin/media.php', $owner);
bts_expect($response['status'] === 302 && str_contains($feedback['body'], 'Move this media item to trash before permanent deletion.') && bms_media_test_row($pdo, $prefix, $ids['clean']) !== [], 'Forged permanent-delete request cannot delete an active item');

// Retention uses actual original and recorded/generated files, never owner data.
$original = $root . '/' . bms_media_test_row($pdo, $prefix, $ids['clean'])['public_path'];
mkdir($root . '/media/_generated', 0700, true);
$recordedPath = 'media/_generated/work29-recorded.png';
$generatedPath = bms_media_generated_relative_path(bms_media_test_row($pdo, $prefix, $ids['clean'])['public_path'], 320);
if (!is_dir(dirname($root . '/' . $generatedPath))) {
    mkdir(dirname($root . '/' . $generatedPath), 0700, true);
}
file_put_contents($root . '/' . $recordedPath, $png);
file_put_contents($root . '/' . $generatedPath, $png);
$pdo->prepare("UPDATE `{$prefix}media` SET image_variants_json=? WHERE id=?")->execute([json_encode(['small' => ['path' => $recordedPath]]), $ids['clean']]);
$originalHash = hash_file('sha256', $original);
$response = bts_request($site, '/admin/media.php', $owner, ['csrf_token' => $token, 'bulk_action' => 'trash', 'media_ids' => [$ids['clean'], $ids['clean'], 999999], 'status' => 'active', 's' => 'preserved search']);
bts_expect($response['status'] === 302 && $response['location'] === '/admin/media.php?status=active&s=preserved%20search', 'Bulk redirect preserves search and view state');
$feedback = bts_request($site, '/admin/media.php', $owner);
bts_expect(str_contains($feedback['body'], '1 media item(s) moved to trash.') && str_contains($feedback['body'], '1 media item(s) could not be processed.'), 'Partial failure reports successful and failed counts; duplicate IDs are deduplicated');
bts_expect(bms_media_test_row($pdo, $prefix, $ids['clean'])['trashed_at'] !== null && hash_file('sha256', $original) === $originalHash && is_file($root . '/' . $recordedPath) && is_file($root . '/' . $generatedPath), 'Trash retains the original and every generated derivative');
$picker = bts_request($site, '/admin/media-picker.php', $owner);
$pickerData = json_decode($picker['body'], true);
bts_expect($picker['status'] === 200 && is_array($pickerData), 'Existing composer media picker remains operational');
$pickerIds = array_column($pickerData['items'] ?? [], 'id');
bts_expect(!in_array($ids['clean'], array_map('intval', $pickerIds), true), 'Trashed media is excluded from composer picker');
$response = bts_request($site, '/admin/media.php?status=trash', $owner, ['csrf_token' => $token, 'bulk_action' => 'restore', 'media_ids' => [$ids['clean']]]);
bts_expect($response['status'] === 302 && bms_media_test_row($pdo, $prefix, $ids['clean'])['trashed_at'] === null && hash_file('sha256', $original) === $originalHash, 'Restore returns the selected original without file changes');

$editorPath = '/admin/media-edit.php?id=' . $ids['clean'];
$response = bts_request($site, $editorPath, $owner, ['csrf_token' => $token, 'action' => 'save', 'alt_text' => 'Saved alt text', 'caption' => 'Saved caption']);
$saved = bms_media_test_row($pdo, $prefix, $ids['clean']);
bts_expect($response['status'] === 302 && $saved['alt_text'] === 'Saved alt text' && $saved['caption'] === 'Saved caption', 'Existing full editor persists alt text and caption');
$response = bts_request($site, $editorPath, $owner, ['csrf_token' => $token, 'action' => 'save', 'alt_text' => str_repeat('x', 256), 'caption' => 'Rejected caption']);
bts_expect($response['status'] === 422 && str_contains($response['body'], '255 characters or fewer') && bms_media_test_row($pdo, $prefix, $ids['clean'])['caption'] === 'Saved caption', 'Invalid metadata preserves entered form feedback and stored values');
$response = bts_request($site, $editorPath, $owner, ['csrf_token' => $token, 'action' => 'trash']);
bts_expect($response['status'] === 302 && is_file($original), 'Editor Trash preserves the original');
$response = bts_request($site, $editorPath, $owner, ['csrf_token' => $token, 'action' => 'save', 'alt_text' => 'Forbidden edit', 'caption' => 'Forbidden edit']);
bts_expect($response['status'] === 422 && bms_media_test_row($pdo, $prefix, $ids['clean'])['alt_text'] === 'Saved alt text', 'Trashed item cannot be edited before restoration');
$response = bts_request($site, $editorPath, $owner, ['csrf_token' => $token, 'action' => 'restore']);
bts_expect($response['status'] === 302 && bms_media_test_row($pdo, $prefix, $ids['clean'])['trashed_at'] === null, 'Editor Restore retains original record identity');
bts_request($site, '/admin/media.php', $owner, ['csrf_token' => $token, 'bulk_action' => 'trash', 'media_ids' => [$ids['clean']]]);
$response = bts_request($site, '/admin/media.php?status=trash', $owner, ['csrf_token' => $token, 'bulk_action' => 'delete_permanently', 'media_ids' => [$ids['clean']]]);
// The HTTP server removes files in a different PHP process.
clearstatcache();
bts_expect($response['status'] === 302 && bms_media_test_row($pdo, $prefix, $ids['clean']) === [] && !is_file($original) && !is_file($root . '/' . $recordedPath) && !is_file($root . '/' . $generatedPath), 'Permanent deletion removes only selected trashed record, original and derivatives');
bts_expect(bms_media_test_row($pdo, $prefix, $ids['warning'])['trashed_at'] === null, 'Unselected media survives every bulk action');

// Real multipart requests verify the existing upload endpoint and privacy path.
$response = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => $token, 'alt_text' => 'Uploaded description', 'caption' => 'Uploaded caption'], ['files' => ['media_file' => ['private-original-name.txt', 'text/plain', "Synthetic upload.\n"]]]);
bts_expect($response['status'] === 302 && str_contains($response['location'], 'media-edit.php?id='), 'Valid non-image multipart upload reaches its item editor');
$uploaded = $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id DESC LIMIT 1")->fetch();
bts_expect(preg_match('/^bms-[a-f0-9]{24}\.txt$/', $uploaded['filename']) === 1 && $uploaded['original_filename'] === 'private-original-name.txt' && !str_contains($uploaded['public_path'], 'private-original-name'), 'Upload randomizes public filename while retaining original name privately');
bts_expect($uploaded['privacy_status'] === 'not_applicable' && $uploaded['alt_text'] === 'Uploaded description' && $uploaded['caption'] === 'Uploaded caption', 'Non-image upload retains metadata and reports its privacy status accurately');
foreach ([['rejected.php', 'text/plain', '<?php echo 1;', 'Unsupported media type'], ['invalid.png', 'image/png', 'not an image', 'valid image'], ['too-large.txt', 'text/plain', str_repeat('x', 1048577), 'too large']] as [$name, $type, $bytes, $message]) {
    $beforeCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
    $response = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => $token], ['files' => ['media_file' => [$name, $type, $bytes]]]);
    bts_expect($response['status'] === 422 && str_contains($response['body'], $message) && (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn() === $beforeCount, 'Upload validation rejects ' . $name . ' without a record');
}
if (function_exists('imagecreatetruecolor') && function_exists('imagejpeg')) {
    $image = imagecreatetruecolor(1800, 900);
    imagefill($image, 0, 0, imagecolorallocate($image, 40, 100, 120));
    ob_start();
    imagejpeg($image, null, 88);
    $jpeg = ob_get_clean();
    unset($image);
    // Add a JPEG comment marker. Re-encoding should remove this marker.
    $comment = 'Synthetic-private-metadata-marker';
    $jpeg = substr($jpeg, 0, 2) . "\xff\xfe" . pack('n', strlen($comment) + 2) . $comment . substr($jpeg, 2);
    $response = bts_request($site, '/admin/media-upload.php', $owner, ['csrf_token' => $token, 'alt_text' => 'Wide synthetic image', 'caption' => 'Image caption'], ['files' => ['media_file' => ['synthetic-camera-photo.jpg', 'image/jpeg', $jpeg]]]);
    bts_expect($response['status'] === 302, 'Valid image multipart upload completes');
    $imageRow = $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id DESC LIMIT 1")->fetch();
    $imageFile = $root . '/' . $imageRow['public_path'];
    bts_expect($imageRow['privacy_status'] === 'cleaned' && !str_contains(file_get_contents($imageFile), $comment), 'Image upload re-encodes and removes synthetic metadata marker');
    $variants = json_decode($imageRow['image_variants_json'] ?? '', true) ?: [];
    bts_expect(count($variants) > 0 && is_file($imageFile), 'Image upload preserves original and records generated derivatives');
    foreach ($variants as $variant) {
        bts_expect(is_file($root . '/' . $variant['path']), 'Recorded image derivative exists: ' . basename($variant['path']));
    }
    $imageHash = hash_file('sha256', $imageFile);
    $response = bts_request($site, '/admin/media-edit.php?id=' . $imageRow['id'], $owner, ['csrf_token' => $token, 'action' => 'regenerate_variants']);
    bts_expect($response['status'] === 302 && hash_file('sha256', $imageFile) === $imageHash, 'Individual variant refresh preserves the original file');
    $response = bts_request($site, '/admin/media-regenerate.php', $owner, ['csrf_token' => $token, 'mode' => 'all', 'after_id' => (int)$imageRow['id'] - 1]);
    bts_expect($response['status'] === 200 && str_contains($response['body'], 'Image optimization batch complete') && hash_file('sha256', $imageFile) === $imageHash, 'Existing batch optimization preserves original files');

    // Markdown renders an image through the site's own media helpers. A
    // reference to the uploaded file at another address, as an imported
    // post keeps it, resolves to the local copy, with its size and a srcset
    // of the recorded derivatives that exist, then the original.
    $imageRow = $pdo->query("SELECT * FROM `{$prefix}media` WHERE id = " . (int)$imageRow['id'])->fetch();
    $expectedSrcset = [];
    foreach (json_decode($imageRow['image_variants_json'] ?? '', true) ?: [] as $variant) {
        $width = (int)($variant['width'] ?? 0);
        if ($width > 0 && $width < 1800 && is_file($root . '/' . $variant['path'])) {
            $expectedSrcset[$width] = '/' . $variant['path'] . ' ' . $width . 'w';
        }
    }
    ksort($expectedSrcset);
    $expectedSrcset[1800] = '/' . $imageRow['public_path'] . ' 1800w';
    $rendered = (string)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/markdown.php';
        bts_out(bms_markdown_to_html($arguments['markdown']));
        PHP, ['markdown' => "Testing image render.\n\n![Wide synthetic image](https://example.com/" . $imageRow['public_path'] . ")\n\nCaption stays visible."]);
    $image = preg_match('/<img\b[^>]*>/', $rendered, $match) === 1 ? bts_attributes($match[0]) : [];
    bts_check(($image['src'] ?? '') === '/' . $imageRow['public_path'] && ($image['alt'] ?? '') === 'Wide synthetic image', 'Markdown shows an image referenced at another address from the local copy (' . ($image['src'] ?? 'no image') . ')');
    bts_check(($image['width'] ?? '') === '1800' && ($image['height'] ?? '') === '900' && ($image['loading'] ?? '') === 'lazy' && ($image['decoding'] ?? '') === 'async', 'The image carries its size and loads lazily');
    bts_check(count($expectedSrcset) > 1 && ($image['srcset'] ?? '') === implode(', ', $expectedSrcset) && ($image['sizes'] ?? '') === '(max-width: 720px) calc(100vw - 2rem), min(100vw - 4rem, 900px)', 'Its srcset lists each recorded derivative that exists, then the original (' . ($image['srcset'] ?? 'none') . ')');
    bts_check(str_contains($rendered, '<p>Testing image render.</p>') && str_contains($rendered, '<p>Caption stays visible.</p>') && !str_contains($rendered, '<em>') && !str_contains(strip_tags($rendered), 'media/'), 'The text around the image stays visible, and none of the srcset shows as text');
} else {
    bts_skip('JPEG re-encoding and generated-variant checks', 'GD JPEG unavailable.');
}

$beforeSecurity = $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id")->fetchAll();
foreach ([['/admin/media.php', ['bulk_action' => 'trash', 'media_ids' => [$ids['warning']]]], ['/admin/media-edit.php?id=' . $ids['warning'], ['action' => 'save', 'alt_text' => 'Rejected']], ['/admin/media-regenerate.php', ['mode' => 'all']], ['/admin/media-upload.php', []]] as [$path, $form]) {
    foreach (['invalid', ''] as $badToken) {
        $response = bts_request($site, $path, $owner, ['csrf_token' => $badToken] + $form);
        bts_expect($response['status'] === 403, $path . ' rejects ' . ($badToken === '' ? 'missing' : 'invalid') . ' CSRF token');
    }
    $response = bts_request($site, $path, $sessions['commenter'], ['csrf_token' => $token] + $form);
    bts_expect($response['status'] === 403, $path . ' denies commenter mutation');
}
foreach (['/admin/media.php', '/admin/media.php?status=active&s=cobalt', '/admin/media.php?status=trash&s=Trashed%20caption', '/admin/media-upload.php', '/admin/media-regenerate.php', '/admin/media-edit.php?id=' . $ids['warning'], '/admin/media-picker.php'] as $path) {
    $response = bts_request($site, $path, $guest);
    bts_expect($response['status'] === 302 && str_ends_with((string)parse_url($response['location'], PHP_URL_PATH), '/admin/login.php'), $path . ' requires authenticated access');
    $response = bts_request($site, $path, $sessions['commenter']);
    bts_expect($response['status'] === 403, $path . ' denies commenter access');
}
bts_expect($beforeSecurity === $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id")->fetchAll(), 'Rejected requests preserve all media records');
$response = bts_request($site, '/admin/media-edit.php?id=999999', $owner);
bts_expect($response['status'] === 404, 'Unknown media editor ID returns 404');
$public = bts_request($site, '/', $guest);
bts_expect($public['status'] === 200 && !str_contains($public['body'], 'assets/admin-media-library.css') && !str_contains($public['body'], 'assets/admin-shell.css'), 'Public frontend does not load Media or Admin presentation assets');

// The library intentionally retains the existing 200-record retrieval cap.
// Normalize earlier upload dates so this ordering check is clock-independent.
$pdo->exec("UPDATE `{$prefix}media` SET created_at='2026-01-01 12:00:00'");
for ($n = 1; $n <= 205; $n++) {
    $seed->execute(['limit-' . $n . '.txt', 'Limit fixture ' . $n . '.txt', 'media/limit-' . $n . '.txt', 'text/plain', 1, null, null, '', '', $ownerId, 'not_applicable', '', null, null, '2026-02-01 12:00:00', '2026-02-01 12:00:00']);
}
$response = bts_request($site, '/admin/media.php', $owner);
$shown = bms_media_test_ids($response['body']);
$latestId = (int)$pdo->lastInsertId();
bts_expect(count($shown) === 200 && $shown[0] === $latestId && $shown[199] === $latestId - 199, 'Library preserves the 200-item cap and newest-ID ordering for equal dates');
$counts = bts_links(bts_landmark($response['body'], 'status-tabs'));
$activeTotal = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media` WHERE trashed_at IS NULL")->fetchColumn();
bts_expect(str_contains($counts[0]['label'], (string)$activeTotal) && $activeTotal > 200, 'Active view count reflects all matching status records beyond displayed cap');
foreach (['active', 'trash'] as $status) {
    if ($status === 'trash') {
        $pdo->exec("UPDATE `{$prefix}media` SET trashed_at='2026-03-01 12:00:00' WHERE filename LIKE 'limit-%'");
    }
    $response = bts_request($site, '/admin/media.php?status=' . $status . '&s=Limit%20fixture', $owner);
    bts_expect($response['status'] === 200 && bms_media_test_ids($response['body']) === range($latestId, $latestId - 199), ucfirst($status) . ' matching search preserves the 200-item cap and newest-ID ordering for equal dates');
}
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Media workflows introduce no migrations');

// The Media Library loads its stylesheet, and its cards share one details
// dialog in place of a Markdown field on each card.
bts_section('Media Library cards and details', static function () use ($site, &$owner): void {
    $library = bts_request($site, '/admin/media.php', $owner);
    bts_check($library['status'] === 200 && bms_media_test_stylesheet($site, $library['body'], '/assets/admin-media-library.css'), '/admin/media.php loads /assets/admin-media-library.css, which the site serves as CSS');
    $xpath = bms_media_test_xpath($library['body']);
    $cards = $xpath->query('//article[.//input[@type="checkbox"][@name="media_ids[]"]]');
    $held = [];
    foreach ($cards as $card) {
        $held[] = $xpath->query('.//input | .//textarea | .//select', $card)->length . ' field, ' . $xpath->query('.//a[starts-with(normalize-space(), "Details")]', $card)->length . ' Details link';
    }
    $held = array_values(array_unique($held));
    bts_check($cards->length > 1 && $held === ['1 field, 1 Details link'], 'Each media card holds only its checkbox and one Details link, and no Markdown field (' . implode('; ', $held) . ')');
    $fields = $xpath->query('//input[@type="text"][@readonly] | //textarea[@readonly]');
    $field = $fields->item(0);
    $dialogs = $xpath->query('//dialog');
    $dialog = $dialogs->item(0);
    $label = $field instanceof DOMElement ? trim($xpath->evaluate('string(//label[@for="' . $field->getAttribute('id') . '"])')) : '';
    bts_check($fields->length === 1 && $dialogs->length === 1 && $dialog instanceof DOMElement && !$dialog->hasAttribute('open') && $xpath->query('ancestor::dialog', $field)->length === 1 && $label === 'Markdown',
        'The library has one Markdown field, in its one details dialog, which stays closed until asked for (' . $fields->length . ' fields, ' . $dialogs->length . ' dialogs, label "' . $label . '")');
});

// Quick Post photos: four at most, saved as the post's gallery in the order
// sent; a save that fails after its photos are stored keeps none of them.
if (function_exists('imagecreatetruecolor') && function_exists('imagepng')) {
    bts_section('Quick Post photos', static function () use ($site, &$owner, $pdo, $prefix, $root): void {
        $post = static function (array $fields, array $photos) use ($site, &$owner): array {
            $composer = bts_request($site, '/admin/stream-composer.php', $owner);
            $key = preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $composer['body'], $match) === 1 ? html_entity_decode($match[1], ENT_QUOTES, 'UTF-8') : '';
            $files = [];
            foreach (array_values($photos) as $n => [$name, $bytes]) {
                $files['stream_media[' . $n . ']'] = [$name, 'image/png', $bytes];
            }
            $response = bts_request($site, '/admin/quick-post.php', $owner, ['csrf_token' => bts_token($composer['body']), 'composer_request_key' => $key, 'stream_submit_action' => 'publish'] + $fields, ['files' => $files, 'headers' => ['Accept: application/json']]);
            return [$response['status'], json_decode($response['body'], true) ?: []];
        };
        $photos = [];
        foreach (['first' => [200, 60, 60], 'second' => [60, 160, 60], 'third' => [60, 60, 200], 'fourth' => [200, 200, 60], 'fifth' => [60, 200, 200]] as $word => $rgb) {
            $photos[$word] = ['quick-' . $word . '.png', bms_media_test_png(480, 320, $rgb)];
        }
        $mediaCount = static fn(): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}media`")->fetchColumn();
        $postCount = static fn(string $slug): int => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}posts` WHERE slug=" . $pdo->quote($slug))->fetchColumn();

        $before = [$mediaCount(), bms_media_test_files($root)];
        [$status, $json] = $post(['stream_body' => 'Five photos fixture.', 'stream_slug' => 'quick-five-photos'], $photos);
        bts_check($status === 422 && ($json['message'] ?? '') === 'Attach no more than four photos to one stream post.' && [$mediaCount(), bms_media_test_files($root)] === $before && $postCount('quick-five-photos') === 0,
            'Quick Post refuses five photos, saying four is the most, and stores no media, file or post (' . $status . ': ' . ($json['message'] ?? '') . ')');

        $lastId = (int)$pdo->query("SELECT COALESCE(MAX(id), 0) FROM `{$prefix}media`")->fetchColumn();
        [$status, $json] = $post(['stream_body' => 'Three photos fixture.', 'stream_slug' => 'quick-three-photos'], [$photos['first'], $photos['second'], $photos['third']]);
        $stored = $pdo->query("SELECT original_filename, public_path FROM `{$prefix}media` WHERE id > {$lastId} ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
        $paths = array_values($stored);
        $frontMatter = json_decode((string)$pdo->query("SELECT content_front_matter FROM `{$prefix}posts` WHERE slug='quick-three-photos'")->fetchColumn(), true) ?: [];
        bts_check($status === 200 && ($json['ok'] ?? false) === true && array_keys($stored) === ['quick-first.png', 'quick-second.png', 'quick-third.png']
            && ($frontMatter['media_gallery'] ?? null) === $paths && ($frontMatter['featured_media'] ?? '') === ($paths[0] ?? 'none'),
            'Quick Post saves three photos as the post\'s gallery in the order sent, the first as its featured photo (' . implode(', ', array_map(static fn(string $path): string => (string)array_search($path, $stored, true), (array)($frontMatter['media_gallery'] ?? []))) . ')');
        $jar = [];
        $permalink = bts_request($site, '/stream/quick-three-photos/', $jar);
        $shown = [];
        foreach (bms_media_test_xpath($permalink['body'])->query('//img[starts-with(@src, "/media/")]') as $image) {
            $shown[] = (string)array_search(ltrim($image->getAttribute('src'), '/'), $stored, true);
        }
        bts_check($permalink['status'] === 200 && $shown === ['quick-first.png', 'quick-second.png', 'quick-third.png'], 'The post shows its three photos in that order (' . implode(', ', $shown) . ')');

        [$status] = $post(['stream_body' => 'A post that takes a slug.', 'stream_slug' => 'quick-taken'], []);
        bts_expect($status === 200 && $postCount('quick-taken') === 1, 'Quick Post publishes a post without photos');
        $before = [$mediaCount(), bms_media_test_files($root)];
        [$status, $json] = $post(['stream_body' => 'Two photos that cannot be saved.', 'stream_slug' => 'quick-taken'], [$photos['fourth'], $photos['fifth']]);
        $after = [$mediaCount(), bms_media_test_files($root)];
        bts_check($status === 422 && ($json['message'] ?? '') === 'Another stream post already uses this slug. Change the Advanced slug or edit the existing post.' && $after === $before && $postCount('quick-taken') === 1,
            'When a save fails after its photos were stored, Quick Post says why and keeps no media record and no file of them (' . ($json['message'] ?? '') . '; ' . ($after[0] - $before[0]) . ' new records, ' . count(array_diff($after[1], $before[1])) . ' new files)');
    });
} else {
    bts_skip('Quick Post photos', 'GD PNG unavailable.');
}

// A video or audio file says that its place and camera data stay in it, where
// it is uploaded and in the library, also one that was there before (Work 85B).
bts_section('What a video or audio file keeps', static function () use ($site, &$owner, $pdo, $prefix): void {
    $text = static fn(string $html): string => trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES)) ?? '');
    $files = [
        'video' => ['film.mp4', 'video/mp4', "\0\0\0\x18ftypmp42\0\0\0\0mp42isom\0\0\0\x10mdat12345678"],
        'audio file' => ['sound.wav', 'audio/wav', 'RIFF' . pack('V', 44) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', 8) . '12345678'],
    ];
    foreach ($files as $kind => $file) {
        $warning = 'This ' . $kind . ' may still say where, when and with what it was recorded, to anyone who downloads it. Only images are cleaned. To take that out, remove it with another program and upload the file again.';
        $form = bts_form_fields(bts_request($site, '/admin/media-upload.php', $owner)['body'], 'name="media_file"');
        $answer = bts_request($site, '/admin/media-upload.php', $owner, $form, ['files' => ['media_file' => $file]]);
        $row = $pdo->query("SELECT * FROM `{$prefix}media` ORDER BY id DESC LIMIT 1")->fetch();
        bts_check($answer['status'] === 302 && $row['original_filename'] === $file[0] && $row['privacy_status'] === 'not_applicable', 'The ' . $kind . ' is stored, and its record is as before');
        $page = bts_request($site, '/admin/media-edit.php?id=' . $row['id'], $owner)['body'];
        bts_check(substr_count($text($page), $warning) === 2 && str_contains($text($page), 'Media uploaded with a randomized filename. ' . $warning), 'After the upload, the notice and the ' . $kind . '\'s own page say what stays in it');
        // One an earlier version stored, with the note it had.
        $pdo->prepare("UPDATE `{$prefix}media` SET privacy_status = ?, privacy_note = ? WHERE id = ?")->execute($kind === 'video' ? ['legacy_unchecked', '', $row['id']] : ['not_applicable', 'Filename randomized. Metadata stripping applies to supported image uploads.', $row['id']]);
        bts_check(str_contains($text(bts_request($site, '/admin/media-edit.php?id=' . $row['id'], $owner)['body']), $warning), 'So does the page of one stored by an earlier version');
        $library = bts_request($site, '/admin/media.php?s=' . $file[0], $owner)['body'];
        $card = bms_media_test_xpath($library)->query('//article[@data-media-item]')->item(0);
        bts_check_same([$card?->getAttribute('data-media-status-label'), $card?->getAttribute('data-media-status-class'), $card?->getAttribute('data-media-note')], ['Metadata warning', 'warning', 'Filename randomized, but ' . ($kind === 'video' ? 'a video' : 'an audio file') . ' keeps what was saved in it, such as the place and the camera or phone. Only images are cleaned.'], 'Its card in the library');
        $picker = bts_request($site, '/admin/media-picker.php', $owner, ['csrf_token' => $form['csrf_token'], 'action' => 'upload'], ['files' => ['media_file' => $file]]);
        bts_check_same(json_decode($picker['body'], true)['message'] ?? '', 'Media uploaded. ' . $warning, 'Uploaded in the editor\'s Add Media window: what it says');
    }
});

// Two uploads at the same moment, the first of a month, both make its folder,
// and one of them finds it there: it is refused no more (Work 92). The other
// upload is played by an error handler: it runs as the folder can't be made,
// and makes it, as the first to come would have by then.
bts_section('The first two uploads of a month', static function () use ($site): void {
    $made = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/media.php';
        require_once __DIR__ . '/_bonumark_stream/app/import-media.php';
        $image = imagecreatetruecolor(40, 30);
        imagepng($image, $arguments['file']);
        $token = bms_import_staging_token();
        @mkdir(bms_root_path('import-staging'), 0755, true);
        $seen = [];
        foreach (['upload' => __DIR__ . '/media/' . date('Y'), 'import' => bms_import_staging_root($token)] as $what => $blocked) {
            if (is_dir($blocked)) {
                rename($blocked, $blocked . '-away');
            }
            file_put_contents($blocked, 'In the way.');
            $folder = $what === 'upload' ? $blocked . '/' . date('m') : $blocked;
            set_error_handler(static function (int $level, string $message) use ($blocked, $folder, &$seen, $what): bool {
                if (str_starts_with($message, 'mkdir()') && is_file($blocked)) {
                    unlink($blocked);
                    mkdir($folder, 0755, true);
                    $seen[$what] = 'the folder came meanwhile';
                }
                return true;
            });
            try {
                if ($what === 'upload') {
                    $media = bms_media_upload(['name' => 'first.png', 'type' => 'image/png', 'tmp_name' => $arguments['file'], 'error' => UPLOAD_ERR_OK, 'size' => filesize($arguments['file'])], 'First', '', ['uploaded_by' => 1, 'generate_derivatives' => false]);
                    $seen[$what] = ($seen[$what] ?? 'nothing in the way') . (is_file(__DIR__ . '/' . $media['public_path']) ? ', stored' : ', not stored');
                } else {
                    bms_import_stage_archive_entries($token, ['kind' => 'zip', 'name' => 'a.zip', 'size' => 1, 'modified' => 1], []);
                    $seen[$what] = ($seen[$what] ?? 'nothing in the way') . (is_file($folder . '/archive.json') ? ', stored' : ', not stored');
                }
            } catch (Throwable $e) {
                $seen[$what] = $e->getMessage();
            } finally {
                restore_error_handler();
            }
        }
        bts_out($seen);
        PHP, ['file' => bts_temp_file('first', '.png')]);
    bts_check_same($made, ['upload' => 'the folder came meanwhile, stored', 'import' => 'the folder came meanwhile, stored'], 'What becomes of an upload, and of an import\'s list of files');
});

bts_finish('Admin Media runtime regression');
