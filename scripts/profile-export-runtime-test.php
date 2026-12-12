<?php
/**
 * The Profile over HTTP: the editor, the public Profile and the Profile
 * export, against a disposable install (Work 55A, Work 62C).
 *
 * The owner edits the Profile through Edit Profile
 * (account.php?section=profile), submitting the form as the page builds it,
 * files included, and a visitor reads the public Profile:
 *
 * - The editor offers the cover guidance, one starter link row for a Profile
 *   without links and only the saved rows after, Featured work and Photos
 *   rows, Profile settings, Profile portability, and controls to remove the
 *   cover and the profile picture once they exist.
 * - A save stores the identity, links, interests and settings; at most four
 *   Featured items, a Stream post or Page only while it is published; at
 *   most four photos, in the order sent, re-encoded without the text they
 *   carried, under the owner's own media folder, with responsive and WebP
 *   candidates; a cover the same way. A removed photo, cover or profile
 *   picture loses its files. A Featured link without a title, a draft Stream
 *   post or Page, a headline over 180 characters and a link without a label
 *   are refused with the reason, changing nothing; the columns hold what the
 *   editor allows.
 * - The public Profile shows the About, Featured, Photos, Now, Interests,
 *   Links and Details sections it has content for, and no list of Stream
 *   posts. It preloads its cover and loads it first and its photos lazily,
 *   both with WebP sources and fallbacks, and its head carries the Open
 *   Graph, Twitter and profile tags and the ProfilePage/Person data. Only a
 *   username opens a Profile, and a Profile has no Stream route of its own.
 * - Download Profile ZIP posts to the endpoint the page names. The ZIP holds
 *   profile.json, profile.md and the original media files, and no account
 *   or security field. The endpoint needs a signed-in session and the
 *   form's token, and its download is not cached.
 * - A Profile export that failed was an uncaught exception, and the person
 *   exporting got a blank HTTP 500. When the export folder cannot be created
 *   (a file is in its place), and when the ZIP cannot be written (a folder
 *   is in its place), the Profile page opens with the reason, under the
 *   account page's rule, and nothing is left in _bonumark_stream/tmp/. The
 *   ZIP writer, failing after its first entry, leaves no file. Once the
 *   cause is gone, the export downloads, and its file is removed.
 *
 * BMS_PROFILE_EXPORT_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit, to show what it does.
 * Requires BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$source = (string)getenv('BMS_PROFILE_EXPORT_TEST_SOURCE') ?: dirname(__DIR__);

/** Download Profile ZIP from the Profile page, as the owner does: the form, posted to its action. */
function profile_export_request(string $site, array &$cookies): array
{
    $page = bts_request($site, '/account.php?section=profile', $cookies);
    return bts_request($site, profile_export_action($page['body']), $cookies, bts_form_fields($page['body'], 'profile-portability-form'), ['timeout' => 120]);
}

/** The path the Profile page's Download Profile ZIP form posts to, resolved as a browser does from /account.php. */
function profile_export_action(string $html): string
{
    $form = profile_xpath($html)->query('//form[' . profile_class('profile-portability-form') . ']')->item(0);
    $action = $form instanceof DOMElement ? trim($form->getAttribute('action')) : '';
    if ($action === '') {
        return '/account.php?section=profile';
    }
    if (preg_match('#^https?://#i', $action) === 1) {
        $query = (string)parse_url($action, PHP_URL_QUERY);
        return (string)parse_url($action, PHP_URL_PATH) . ($query !== '' ? '?' . $query : '');
    }
    return str_starts_with($action, '/') ? $action : '/' . $action;
}

/** Every file and folder in _bonumark_stream/tmp/, with each file's size. @return array<string,string> */
function profile_export_tmp(string $site): array
{
    clearstatcache(true);
    $root = bts_site($site)['root'] . '/_bonumark_stream/tmp';
    $entries = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST) as $item) {
        $entries[substr($item->getPathname(), strlen($root) + 1)] = $item->isDir() ? 'folder' : (string)$item->getSize();
    }
    ksort($entries);
    return $entries;
}

/** The account page's notice, as text. */
function profile_export_notice(string $html): string
{
    preg_match_all('#<div class="account-notice account-notice-(\w+)">(.*?)</div>#s', $html, $matches, PREG_SET_ORDER);
    return implode(' ', array_map(static fn(array $match): string => $match[1] . ': ' . trim(html_entity_decode(strip_tags($match[2]), ENT_QUOTES, 'UTF-8')), $matches));
}

/** The response's status and the start of its body, for the notes. */
function profile_export_describe(array $response): string
{
    $body = trim(preg_replace('/\s+/', ' ', strip_tags($response['body'])) ?? '');
    return 'HTTP ' . $response['status'] . ($response['location'] !== '' ? ' to ' . $response['location'] : '') . ', ' . strlen($response['body']) . ' bytes' . ($body !== '' ? ': ' . substr($body, 0, 120) : '');
}

/** Follow a failed export to the page it returns to; [] when it did not return to the Profile page. */
function profile_export_follow(string $site, array &$cookies, array $response): array
{
    if ($response['status'] !== 302 || !str_contains($response['location'], 'account.php?section=profile')) {
        return [];
    }
    $path = (string)parse_url($response['location'], PHP_URL_PATH);
    $query = (string)parse_url($response['location'], PHP_URL_QUERY);
    return bts_request($site, $path . ($query !== '' ? '?' . $query : ''), $cookies);
}

/** A page as a document for XPath. */
function profile_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    $previous = libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET);
    libxml_clear_errors();
    libxml_use_internal_errors($previous);
    return new DOMXPath($document);
}

/** An XPath test for an element with the class $class. */
function profile_class(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}

/** A node's text, with white space collapsed; '' for no node. */
function profile_text(?DOMNode $node): string
{
    return $node === null ? '' : trim(preg_replace('/\s+/u', ' ', $node->textContent) ?? '');
}

/** The texts of every node $query finds. @return list<string> */
function profile_texts(DOMXPath $xpath, string $query, ?DOMNode $context = null): array
{
    $texts = [];
    foreach ($xpath->query($query, $context) ?: [] as $node) {
        $texts[] = profile_text($node);
    }
    return $texts;
}

/** An attribute of the first element $query finds; null when there is none. */
function profile_attribute(DOMXPath $xpath, string $query, string $attribute, ?DOMNode $context = null): ?string
{
    $node = $xpath->query($query, $context)->item(0);
    return $node instanceof DOMElement && $node->hasAttribute($attribute) ? $node->getAttribute($attribute) : null;
}

/** A PNG of $width × $height, a disc on a plain ground, with $comment in a text chunk when given. */
function profile_png(int $width, int $height, array $back, array $front, string $comment = ''): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int)imagecolorallocate($image, ...$back));
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int)imagecolorallocate($image, ...$front));
    ob_start();
    imagepng($image);
    $bytes = (string)ob_get_clean();
    if ($comment !== '') {
        // A tEXt chunk right after the signature and the IHDR chunk (8 + 25 bytes).
        $data = "Comment\0" . $comment;
        $bytes = substr($bytes, 0, 33) . pack('N', strlen($data)) . 'tEXt' . $data . pack('N', crc32('tEXt' . $data)) . substr($bytes, 33);
    }
    return $bytes;
}

/**
 * The Profile editor as the page builds it: the fields a browser submits,
 * with the rows of each list numbered in page order and the rows a script
 * template holds left out, and the names of its file inputs.
 *
 * @return array{page:array,xpath:DOMXPath,form:DOMElement,fields:array<string,string>,files:list<string>}
 */
function profile_editor(string $site, array &$cookies): array
{
    $page = bts_request($site, '/account.php?section=profile', $cookies);
    $xpath = profile_xpath($page['body']);
    $form = $xpath->query('//form[' . profile_class('profile-edit-form') . ']')->item(0);
    if (!$form instanceof DOMElement) {
        throw new RuntimeException('Edit Profile has no Profile form (' . profile_export_describe($page) . ').');
    }
    $fields = [];
    $files = [];
    $rows = [];
    foreach ($xpath->query('.//input[@name] | .//textarea[@name] | .//select[@name]', $form) ?: [] as $element) {
        if (!$element instanceof DOMElement || $xpath->query('ancestor::template', $element)->length > 0) {
            continue;
        }
        $name = $element->getAttribute('name');
        $tag = strtolower($element->nodeName);
        $type = strtolower($element->getAttribute('type'));
        if ($tag === 'input' && $type === 'file') {
            $files[] = $name;
            continue;
        }
        if ($tag === 'input' && (in_array($type, ['submit', 'button', 'image', 'reset'], true) || (in_array($type, ['checkbox', 'radio'], true) && !$element->hasAttribute('checked')))) {
            continue;
        }
        if ($tag === 'select') {
            $value = '';
            foreach ($xpath->query('.//option', $element) ?: [] as $index => $option) {
                if ($option instanceof DOMElement && ($index === 0 || $option->hasAttribute('selected'))) {
                    $value = $option->hasAttribute('value') ? $option->getAttribute('value') : $option->textContent;
                }
                if ($option instanceof DOMElement && $option->hasAttribute('selected')) {
                    break;
                }
            }
        } elseif ($tag === 'textarea') {
            $value = $element->textContent;
        } else {
            $value = $element->getAttribute('value');
        }
        if (str_ends_with($name, '[]')) {
            $list = substr($name, 0, -2);
            $rows[$list] = ($rows[$list] ?? -1) + 1;
            $name = $list . '[' . $rows[$list] . ']';
        }
        $fields[$name] = $value;
    }
    return ['page' => $page, 'xpath' => $xpath, 'form' => $form, 'fields' => $fields, 'files' => $files];
}

/** $fields with the rows of the list $list, such as featured_items, replaced by $rows (column => value). */
function profile_rows(array $fields, string $list, array $rows): array
{
    foreach (array_keys($fields) as $name) {
        if (str_starts_with((string)$name, $list . '[')) {
            unset($fields[$name]);
        }
    }
    foreach (array_values($rows) as $index => $row) {
        foreach ($row as $column => $value) {
            $fields[$list . '[' . $column . '][' . $index . ']'] = (string)$value;
        }
    }
    return $fields;
}

/**
 * Submit the Profile editor with $fields, multipart as its form is: every
 * file input of the page goes with it, empty unless $uploads (name =>
 * [filename, type, bytes]) has a file for it.
 */
function profile_save(string $site, array &$cookies, array $editor, array $fields, array $uploads = []): array
{
    $files = [];
    foreach ($editor['files'] as $name) {
        $files[$name] = ['', 'application/octet-stream', ''];
    }
    foreach ($uploads as $name => $file) {
        $files[$name] = $file;
    }
    return bts_request($site, '/account.php?section=profile', $cookies, array_map('strval', $fields), ['files' => $files, 'timeout' => 180]);
}

/** Whether a save returned to the editor; when it did not, the notes say why. */
function profile_saved(array $response): bool
{
    $saved = $response['status'] === 302 && str_contains($response['location'], 'account.php?section=profile');
    if (!$saved) {
        fwrite(STDOUT, '  The save answered ' . profile_export_describe($response) . ($response['status'] === 200 ? '; notice: ' . profile_export_notice($response['body']) : '') . "\n");
    }
    return $saved;
}

/** The owner's user_profiles row, its JSON columns decoded. */
function profile_row(string $site, int $userId): array
{
    $row = bts_row($site, 'user_profiles', 'user_id = ?', [$userId], 'user_id ASC');
    foreach (['links_json', 'interests_json', 'featured_items_json', 'profile_photos_json'] as $column) {
        if ($row !== []) {
            $row[$column] = json_decode((string)($row[$column] ?? ''), true);
        }
    }
    return $row;
}

/** The widths generated for a stored image, by file type: ['png' => [240, ...], 'webp' => [...]]. */
function profile_generated(string $root, string $path): array
{
    $relative = substr($path, strlen('media/'));
    $widths = [];
    foreach (glob($root . '/media/_generated/' . dirname($relative) . '/' . pathinfo($relative, PATHINFO_FILENAME) . '-*w.*') ?: [] as $file) {
        if (preg_match('/-(\d+)w\.([a-z0-9]+)$/', $file, $match) === 1) {
            $widths[$match[2]][] = (int)$match[1];
        }
    }
    foreach ($widths as $type => $list) {
        sort($list);
        $widths[$type] = $list;
    }
    ksort($widths);
    return $widths;
}

/** The candidates of a srcset: [URL, declared width] each. @return list<array{0:string,1:int}> */
function profile_srcset(?string $srcset): array
{
    $candidates = [];
    foreach (array_filter(array_map('trim', explode(',', (string)$srcset))) as $candidate) {
        if (preg_match('/^(\S+)\s+(\d+)w$/', $candidate, $match) === 1) {
            $candidates[] = [$match[1], (int)$match[2]];
        }
    }
    return $candidates;
}

/** The declared widths of a srcset, in its order. @return list<int> */
function profile_widths(?string $srcset): array
{
    return array_map(static fn(array $candidate): int => $candidate[1], profile_srcset($srcset));
}

/** Whether each candidate answers with an image of $mime exactly as wide as it declares. */
function profile_candidates_serve(string $site, ?string $srcset, string $mime): bool
{
    $guest = [];
    $candidates = profile_srcset($srcset);
    foreach ($candidates as [$url, $width]) {
        $response = bts_request($site, $url, $guest);
        $size = @getimagesizefromstring($response['body']);
        if ($response['status'] !== 200 || !is_array($size) || (int)$size[0] !== $width || ($size['mime'] ?? '') !== $mime) {
            fwrite(STDOUT, '  ' . $url . ' answered HTTP ' . $response['status'] . (is_array($size) ? ', ' . $size['mime'] . ' ' . $size[0] . ' wide' : ', not an image') . ", not {$mime} {$width} wide\n");
            return false;
        }
    }
    return $candidates !== [];
}

/** The public Profile's section cards by their heading. @return array<string,DOMElement> */
function profile_sections(DOMXPath $xpath): array
{
    $sections = [];
    foreach ($xpath->query('//section[' . profile_class('profile-section-card') . ']') ?: [] as $section) {
        if ($section instanceof DOMElement) {
            $sections[profile_text($xpath->query('.//h2', $section)->item(0))] = $section;
        }
    }
    return $sections;
}

/** The Profile's Details, each as its value and its label, such as '2 Published posts'. @return list<string> */
function profile_details(DOMXPath $xpath): array
{
    $details = [];
    foreach ($xpath->query('//*[' . profile_class('profile-stat') . ']') ?: [] as $stat) {
        $details[] = trim(profile_text($xpath->query('./strong', $stat)->item(0)) . ' ' . profile_text($xpath->query('./span', $stat)->item(0)));
    }
    return $details;
}

/** The content of the head tag <meta $attribute="$name">; null when the head has none. */
function profile_meta(DOMXPath $xpath, string $attribute, string $name): ?string
{
    return profile_attribute($xpath, '//head/meta[@' . $attribute . '="' . $name . '"]', 'content');
}

/** The Profile's ProfilePage data, decoded; [] when its head has none. */
function profile_structured_data(DOMXPath $xpath): array
{
    $scripts = $xpath->query('//head/script[@type="application/ld+json"][@data-bonumark-profile-metadata]');
    if ($scripts === false || $scripts->length !== 1) {
        return [];
    }
    $data = json_decode((string)$scripts->item(0)->textContent, true);
    return is_array($data) ? $data : [];
}

/** The entries of a downloaded ZIP: name => bytes ('' for a folder); [] when it is no ZIP. @return array<string,string> */
function profile_zip_entries(string $bytes): array
{
    if ($bytes === '') {
        return [];
    }
    $file = tempnam(sys_get_temp_dir(), 'bms-profile-zip-');
    file_put_contents($file, $bytes);
    $zip = new ZipArchive();
    $entries = [];
    if ($zip->open($file, ZipArchive::CHECKCONS) === true) {
        for ($index = 0; $index < $zip->numFiles; $index++) {
            $name = (string)$zip->getNameIndex($index);
            $entries[$name] = str_ends_with($name, '/') ? '' : (string)$zip->getFromIndex($index);
        }
        $zip->close();
    }
    unlink($file);
    return $entries;
}

/** Every key of a decoded JSON value, at any depth. @return list<string> */
function profile_json_keys(mixed $value): array
{
    $keys = [];
    if (is_array($value)) {
        foreach ($value as $key => $item) {
            if (is_string($key)) {
                $keys[] = $key;
            }
            array_push($keys, ...profile_json_keys($item));
        }
    }
    return $keys;
}

/** The files in the owner's Profile photo folder. @return list<string> */
function profile_photo_files(string $root, int $userId): array
{
    $files = array_map('basename', glob($root . '/media/profile-photos/' . $userId . '/*') ?: []);
    sort($files);
    return $files;
}

bts_section('A Profile export that cannot create its folder', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $cookies = bts_login($site);
    $folder = bts_site($site)['root'] . '/_bonumark_stream/tmp/profile-exports';
    file_put_contents($folder, 'A file where the export folder belongs.');
    $before = profile_export_tmp($site);

    $response = profile_export_request($site, $cookies);
    fwrite(STDOUT, '  The export answered ' . profile_export_describe($response) . "\n");
    bts_check($response['status'] !== 500, 'The failed export is not a blank HTTP 500');
    $page = profile_export_follow($site, $cookies, $response);
    bts_check($page !== [], 'The failed export returns to the Profile page');
    $notice = $page !== [] ? profile_export_notice($page['body']) : '';
    fwrite(STDOUT, '  Notice: ' . $notice . "\n");
    bts_check($notice === 'error: Could not prepare the Profile export folder.', 'The Profile page says why the export failed');
    bts_check($page !== [] && str_contains($page['body'], 'profile-portability-form'), 'The Profile page offers the export again');
    bts_check(profile_export_tmp($site) === $before, 'Nothing is left in _bonumark_stream/tmp/');
    $again = bts_request($site, '/account.php?section=profile', $cookies);
    bts_check(profile_export_notice($again['body']) === '', 'The notice is shown once');
    bts_site_stop($site);
});

bts_section('A Profile export whose ZIP cannot be written', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    $cookies = bts_login($site);
    $folder = bts_site($site)['root'] . '/_bonumark_stream/tmp/profile-exports';
    mkdir($folder, 0755, true);
    // A folder in the place of every name the ZIP can get in the next minute.
    $taken = [];
    for ($second = -5; $second <= 60; $second++) {
        $taken[] = $folder . '/bonumark-profile-owner-' . gmdate('Ymd-His', time() + $second) . '.zip';
        mkdir(end($taken), 0755);
    }
    $before = profile_export_tmp($site);

    $response = profile_export_request($site, $cookies);
    fwrite(STDOUT, '  The export answered ' . profile_export_describe($response) . "\n");
    bts_check($response['status'] !== 500, 'The failed export is not a blank HTTP 500');
    $page = profile_export_follow($site, $cookies, $response);
    $notice = $page !== [] ? profile_export_notice($page['body']) : '';
    fwrite(STDOUT, '  Notice: ' . $notice . "\n");
    bts_check(in_array($notice, ['error: Could not create the Profile export ZIP.', 'error: Could not write the Profile export ZIP.'], true), 'The Profile page says why the export failed');
    bts_check(profile_export_tmp($site) === $before, 'Nothing is left in _bonumark_stream/tmp/, not even a ZIP written in part');

    // Once the folders are gone, the export downloads, and leaves no file.
    foreach ($taken as $path) {
        rmdir($path);
    }
    $response = profile_export_request($site, $cookies);
    $file = tempnam(sys_get_temp_dir(), 'bms-profile-export-');
    file_put_contents($file, $response['body']);
    $zip = new ZipArchive();
    $opened = $zip->open($file, ZipArchive::CHECKCONS) === true;
    $json = $opened ? json_decode((string)$zip->getFromName('profile.json'), true) : null;
    if ($opened) {
        $zip->close();
    }
    unlink($file);
    bts_check($response['status'] === 200 && str_contains(bts_header($response, 'Content-Type'), 'application/zip') && (string)($json['profile']['username'] ?? '') === 'owner', 'Once the cause is gone, the Profile ZIP downloads');
    bts_check(profile_export_tmp($site) === ['profile-exports' => 'folder'], 'The downloaded export leaves no file');
    bts_site_stop($site);
});

bts_section('The Profile ZIP writer failing part way', static function () use ($source): void {
    $site = bts_site_start(['source' => $source]);
    // An interest that is no text: profile.json is added, then profile.md fails.
    $result = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profile-portability.php';
        $path = __DIR__ . '/_bonumark_stream/tmp/profile-writer-test.zip';
        try {
            bms_profile_portability_write_zip($path, ['profile' => ['username' => 'owner', 'interests' => [new stdClass()]]], []);
            $failed = '';
        } catch (Throwable $e) {
            $failed = get_class($e);
        }
        clearstatcache(true);
        bts_out(['failed' => $failed, 'left' => file_exists($path), 'size' => file_exists($path) ? filesize($path) : 0]);
        PHP);
    fwrite(STDOUT, '  The writer ' . (($result['failed'] ?? '') !== '' ? 'failed with ' . $result['failed'] : 'did not fail') . ($result['left'] ?? false ? ' and left a ' . (int)$result['size'] . '-byte ZIP' : ' and left no file') . "\n");
    bts_check(($result['failed'] ?? '') !== '', 'The writer reports the failure');
    bts_check(($result['left'] ?? true) === false, 'The writer leaves no ZIP written in part');
    bts_site_stop($site);
});

// The Profile of one site, edited by its owner through Edit Profile and read
// by a visitor, section by section.
$site = bts_site_start(['source' => $source]);
$root = bts_site($site)['root'];
$base = bts_site($site)['base'];
$owner = bts_login($site);
$ownerId = (int)(bts_row($site, 'users', "username = 'owner'")['id'] ?? 0);
// Two published Stream posts, a draft, and a published Page.
bts_run($site, <<<'PHP'
    $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
    foreach ([['field-notes', 'Field Notes from the Canal', 'published'], ['stream-only-note', 'A note only the Stream lists', 'published'], ['draft-notes', 'Unfinished Draft Notes', 'drafts']] as [$slug, $title, $section]) {
        bms_upsert_database_content(['slug' => $slug, 'title' => $title, 'description' => '', 'body' => 'The text of ' . $title . '.', 'date' => '2026-02-01'], $section, $slug . '.md', $owner);
    }
    bms_upsert_database_content(['slug' => 'colophon', 'title' => 'Colophon Page', 'description' => '', 'body' => 'How this site is made.', 'date' => '2026-02-01'], 'pages/published', 'colophon.md', $owner);
    PHP);
// Stored paths, filled in as the sections save them.
$state = ['photos' => ['violet' => '', 'golden' => '', 'teal' => '', 'red' => ''], 'cover' => '', 'avatar' => ''];
$webp = function_exists('imagewebp');

bts_section('The Profile editor of a new Profile', static function () use ($site, &$owner): void {
    // The identity columns hold what the editor allows.
    $columns = [];
    $statement = bts_pdo()->prepare('SELECT COLUMN_NAME, DATA_TYPE, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?');
    $statement->execute([bts_site($site)['prefix'] . 'user_profiles']);
    foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $type = strtolower((string)$column['DATA_TYPE']);
        $columns[(string)$column['COLUMN_NAME']] = $type . ($type === 'varchar' ? '(' . (int)$column['CHARACTER_MAXIMUM_LENGTH'] . ')' : '');
    }
    // information_schema lists columns in no set order, so both sides are sorted by name.
    $expected = ['about_markdown' => 'mediumtext', 'featured_items_json' => 'longtext', 'headline' => 'varchar(180)', 'links_json' => 'mediumtext', 'profile_photos_json' => 'longtext'];
    $columns = array_intersect_key($columns, $expected);
    ksort($columns);
    bts_check_same($columns, $expected, 'The user_profiles columns for the headline, About, links, Featured items and photos');

    // Edit Profile from the account page.
    $account = bts_request($site, '/account.php', $owner);
    $editLinks = array_values(array_filter(bts_links($account['body']), static fn(array $link): bool => $link['label'] === 'Edit Profile'));
    bts_check($editLinks !== [] && array_unique(array_column($editLinks, 'href')) === ['/account.php?section=profile'], 'The account page links Edit Profile to /account.php?section=profile');
    $editor = profile_editor($site, $owner);
    $xpath = $editor['xpath'];
    $form = $editor['form'];
    bts_check($editor['page']['status'] === 200 && $xpath->query('//h1[normalize-space()="Edit Profile"]')->length === 1, 'Edit Profile opens the Profile editor');
    // The browser tab names the screen as its heading does.
    $titles = [profile_texts(profile_xpath($account['body']), '//head/title'), profile_texts($xpath, '//head/title')];
    bts_check(count($titles[0]) === 1 && str_starts_with($titles[0][0], 'Account | ') && count($titles[1]) === 1 && str_starts_with($titles[1][0], 'Edit Profile | '),
        'The account page is titled "Account" and the Profile editor "Edit Profile" (' . bts_show($titles) . ')');

    // The cover guidance beside the cover input, and no removal controls yet.
    $coverField = $xpath->query('.//*[' . profile_class('profile-cover-field') . ']', $form)->item(0);
    bts_check($xpath->query('.//input[@type="file"][@name="cover_image"]', $coverField)->length === 1 && str_contains(profile_text($coverField), 'Recommended size: 1600 × 600 pixels or wider. Upload a JPG, PNG, or WebP image under 6 MB.'), 'The cover input carries its guidance: 1600 × 600 pixels or wider');
    bts_check($xpath->query('.//input[@name="remove_cover_image" or @name="remove_avatar"]', $form)->length === 0 && !str_contains(profile_text($form), 'Remove cover image') && !str_contains(profile_text($form), 'Remove profile picture'), 'A Profile without a cover or picture offers no control to remove them');

    // One starter link row, outside the template the Add Link button copies.
    $linkRows = $xpath->query('.//*[@data-profile-link-row][not(ancestor::template)]', $form);
    $starter = $linkRows->length === 1 ? $linkRows->item(0) : null;
    bts_check($starter !== null && profile_attribute($xpath, './/input[@name="profile_links[label][]"]', 'value', $starter) === '' && profile_attribute($xpath, './/input[@name="profile_links[url][]"][@type="url"]', 'value', $starter) === '', 'A Profile without links gets one empty link row (label and URL)');

    // Featured work and Photos, each with one row to fill.
    $sectionHeadings = profile_texts($xpath, './/*[' . profile_class('profile-edit-section-heading') . ']/h2', $form);
    $featuredRows = $xpath->query('.//*[@data-profile-featured-row][not(ancestor::template)]', $form);
    $types = profile_texts($xpath, './/select[@name="featured_items[type][]"]/option', $featuredRows->item(0));
    bts_check(in_array('Featured work', $sectionHeadings, true) && $featuredRows->length === 1 && $types === ['External link', 'Stream post', 'Page'] && $xpath->query('.//input[@name="featured_items[target][]"]', $featuredRows->item(0))->length === 1, 'Featured work offers one row: a type (External link, Stream post, Page) and a target');
    $photoRows = $xpath->query('.//*[@data-profile-photo-row][not(ancestor::template)]', $form);
    bts_check(in_array('Photos', $sectionHeadings, true) && $photoRows->length === 1 && profile_attribute($xpath, './/input[@type="file"]', 'name', $photoRows->item(0)) === 'profile_photo_files[0]' && profile_attribute($xpath, './/input[@type="file"]', 'accept', $photoRows->item(0)) === 'image/jpeg,image/png,image/webp', 'Photos offers one row with a JPG, PNG or WebP file input');

    // Profile settings: visibility and the optional details.
    $settings = $xpath->query('.//h2[normalize-space()="Profile settings"]/ancestor::section[1]', $form)->item(0);
    $toggles = [];
    foreach ($xpath->query('.//label[input[@type="checkbox"]]', $settings) ?: [] as $label) {
        $toggles[profile_text($label)] = profile_attribute($xpath, './input', 'name', $label) . (profile_attribute($xpath, './input', 'checked', $label) !== null ? ' checked' : '');
    }
    bts_check($settings !== null && profile_texts($xpath, './/select[@name="profile_visibility"]/option', $settings) === ['Public', 'Private'] && $toggles === ['Show published post count' => 'show_post_count', 'Show approved comment count' => 'show_comment_count', 'Show member-since date' => 'show_member_since'], 'Profile settings holds the visibility and three optional details, none chosen yet');

    // Profile portability.
    $portability = $xpath->query('//h2[normalize-space()="Profile portability"]/ancestor::section[1]')->item(0);
    $button = $xpath->query('.//form[' . profile_class('profile-portability-form') . ']//button[@type="submit"]', $portability)->item(0);
    bts_check($portability !== null && str_contains(profile_text($portability), 'The ZIP contains profile.json, a readable profile.md') && profile_text($button) === 'Download Profile ZIP' && $button instanceof DOMElement && !$button->hasAttribute('disabled') && profile_export_action($editor['page']['body']) === '/profile-export.php', 'Profile portability offers Download Profile ZIP, posting to /profile-export.php');

    // The public Profile has no section without content.
    $guest = [];
    $profile = profile_xpath(bts_request($site, '/profile/owner', $guest)['body']);
    bts_check_same(array_keys(profile_sections($profile)), [], 'The sections of a new public Profile');
});

bts_section('Saving the Profile editor', static function () use ($site, $root, &$owner, $ownerId, &$state): void {
    $editor = profile_editor($site, $owner);
    $fields = array_replace($editor['fields'], [
        'display_name' => 'Avery Writes', 'headline' => 'Writes about walks, light and the desert', 'location' => 'Phoenix, Arizona',
        'bio' => 'Short notes about walks and light.', 'website' => 'https://example.com/avery',
        'about_markdown' => "Notes from the **desert**.\n\nA second paragraph about the canal path.", 'now_text' => 'Walking the canals every morning.',
        'interests' => "Walking\nPhotography\nDesert plants", 'show_post_count' => '1',
    ]);
    // Two links: the starter row and one row more, as Add Link makes.
    $fields = profile_rows($fields, 'profile_links', [['label' => 'Newsletter', 'url' => 'https://example.com/newsletter'], ['label' => 'Portfolio site', 'url' => 'https://example.org/portfolio']]);
    // Five Featured rows, one more than the editor's script allows.
    $fields = profile_rows($fields, 'featured_items', [
        ['type' => 'stream', 'target' => 'field-notes', 'title' => '', 'description' => 'Notes worth a second look.'],
        ['type' => 'page', 'target' => 'colophon', 'title' => '', 'description' => ''],
        ['type' => 'external', 'target' => 'https://example.com/portfolio', 'title' => 'Portfolio', 'description' => 'Photographs from the desert.'],
        ['type' => 'external', 'target' => 'https://example.org/talk', 'title' => 'Conference Talk', 'description' => ''],
        ['type' => 'external', 'target' => 'https://example.net/fifth', 'title' => 'Fifth Featured Item', 'description' => ''],
    ]);
    $uploads = ['cover_image' => ['desert-cover.png', 'image/png', profile_png(1700, 640, [24, 40, 56], [190, 140, 90])], 'avatar' => ['avery.png', 'image/png', profile_png(320, 320, [60, 40, 30], [230, 200, 160])]];
    bts_expect(profile_saved(profile_save($site, $owner, $editor, $fields, $uploads)), 'Save Profile stores the identity, links, Featured work, settings, cover and picture');

    $user = bts_row($site, 'users', 'id = ?', [$ownerId]);
    $profile = profile_row($site, $ownerId);
    bts_check(($user['display_name'] ?? '') === 'Avery Writes' && ($user['bio'] ?? '') === 'Short notes about walks and light.' && ($user['website'] ?? '') === 'https://example.com/avery' && ($profile['headline'] ?? '') === 'Writes about walks, light and the desert' && ($profile['location'] ?? '') === 'Phoenix, Arizona' && str_starts_with((string)($profile['about_markdown'] ?? ''), 'Notes from the **desert**.') && ($profile['now_text'] ?? '') === 'Walking the canals every morning.', 'The identity is stored as entered');
    bts_check_same($profile['links_json'] ?? null, [['label' => 'Newsletter', 'url' => 'https://example.com/newsletter'], ['label' => 'Portfolio site', 'url' => 'https://example.org/portfolio']], 'The stored links');
    bts_check_same($profile['interests_json'] ?? null, ['Walking', 'Photography', 'Desert plants'], 'The stored interests');
    bts_check_same(array_map(static fn(array $item): string => $item['type'] . ' ' . $item['target'], (array)($profile['featured_items_json'] ?? [])), ['stream field-notes', 'page colophon', 'external https://example.com/portfolio', 'external https://example.org/talk'], 'Of five Featured rows sent, the four stored');
    bts_check((int)($profile['show_post_count'] ?? 0) === 1 && (int)($profile['show_comment_count'] ?? 1) === 0 && (int)($profile['show_member_since'] ?? 1) === 0, 'Profile settings stores the one optional detail chosen');

    // The cover and the profile picture, under the owner's own folders.
    $state['cover'] = (string)($profile['cover_image_path'] ?? '');
    $state['avatar'] = (string)($user['avatar_path'] ?? '');
    $coverSize = is_file($root . '/' . $state['cover']) ? getimagesize($root . '/' . $state['cover']) : false;
    bts_check(str_starts_with($state['cover'], 'media/profile-covers/' . $ownerId . '/') && is_array($coverSize) && $coverSize[0] === 1700 && $coverSize[1] === 640, 'The cover is stored under media/profile-covers/<user id>/');
    bts_check_same(profile_generated($root, $state['cover']), ['png' => [480, 640, 960, 1280, 1600]] + (function_exists('imagewebp') ? ['webp' => [480, 640, 960, 1280, 1600]] : []), 'The cover candidates generated when it is saved');
    bts_check(str_starts_with($state['avatar'], 'media/avatars/' . $ownerId . '/') && is_file($root . '/' . $state['avatar']), 'The profile picture is stored under media/avatars/<user id>/');

    // What the editor refuses, with the reason, changing nothing.
    $before = profile_row($site, $ownerId);
    foreach ([
        'External featured links need a title.' => ['featured_items', [['type' => 'external', 'target' => 'https://example.com/untitled', 'title' => '', 'description' => '']]],
        'Choose a published Stream post for featured work.' => ['featured_items', [['type' => 'stream', 'target' => 'draft-notes', 'title' => '', 'description' => '']]],
        'Choose a published Page for featured work.' => ['featured_items', [['type' => 'page', 'target' => 'field-notes', 'title' => '', 'description' => '']]],
        'Headline is too long. Keep it under 180 characters.' => ['headline', str_repeat('ü', 181)],
        'Each profile link needs a label.' => ['profile_links', [['label' => '', 'url' => 'https://example.com/unlabelled']]],
    ] as $reason => [$name, $value]) {
        $editor = profile_editor($site, $owner);
        $fields = is_array($value) ? profile_rows($editor['fields'], $name, $value) : array_replace($editor['fields'], [$name => $value]);
        $response = profile_save($site, $owner, $editor, $fields);
        bts_check($response['status'] === 200 && profile_export_notice($response['body']) === 'error: ' . $reason && profile_row($site, $ownerId) === $before, 'Save Profile refuses with the reason, changing nothing: ' . $reason);
    }

    // A headline of 180 characters, each of two bytes, is kept whole.
    $editor = profile_editor($site, $owner);
    $saved = profile_saved(profile_save($site, $owner, $editor, array_replace($editor['fields'], ['headline' => str_repeat('ü', 180)])));
    $guest = [];
    $page = profile_xpath(bts_request($site, '/profile/owner', $guest)['body']);
    bts_check($saved && (profile_row($site, $ownerId)['headline'] ?? '') === str_repeat('ü', 180) && profile_text($page->query('//p[' . profile_class('profile-headline') . ']')->item(0)) === str_repeat('ü', 180), 'A headline of 180 characters is stored and shown whole');
    $editor = profile_editor($site, $owner);
    profile_saved(profile_save($site, $owner, $editor, array_replace($editor['fields'], ['headline' => 'Writes about walks, light and the desert'])));

    // The editor now shows only the saved rows.
    $editor = profile_editor($site, $owner);
    $xpath = $editor['xpath'];
    $rows = [];
    foreach ($xpath->query('.//*[@data-profile-link-row][not(ancestor::template)]', $editor['form']) ?: [] as $row) {
        $rows[] = profile_attribute($xpath, './/input[@name="profile_links[label][]"]', 'value', $row) . ' ' . profile_attribute($xpath, './/input[@name="profile_links[url][]"]', 'value', $row);
    }
    bts_check_same($rows, ['Newsletter https://example.com/newsletter', 'Portfolio site https://example.org/portfolio'], 'The link rows of a Profile with two links');
    $rows = [];
    foreach ($xpath->query('.//*[@data-profile-featured-row][not(ancestor::template)]', $editor['form']) ?: [] as $row) {
        $rows[] = profile_attribute($xpath, './/select[@name="featured_items[type][]"]/option[@selected]', 'value', $row) . ' ' . profile_attribute($xpath, './/input[@name="featured_items[target][]"]', 'value', $row);
    }
    bts_check_same($rows, ['stream field-notes', 'page colophon', 'external https://example.com/portfolio', 'external https://example.org/talk'], 'The Featured rows of the editor');
    $removals = [];
    foreach ($xpath->query('.//label[' . profile_class('profile-remove-control') . '][input[@type="checkbox"]]', $editor['form']) ?: [] as $label) {
        $removals[profile_text($label)] = profile_attribute($xpath, './input', 'name', $label);
    }
    bts_check_same(array_intersect_key($removals, ['Remove cover image' => 1, 'Remove profile picture' => 1]), ['Remove cover image' => 'remove_cover_image', 'Remove profile picture' => 'remove_avatar'], 'The controls to remove the cover and the profile picture');
});

bts_section('Profile photos saved over HTTP', static function () use ($site, $root, &$owner, $ownerId, &$state): void {
    $marker = 'R-profile-photo-' . bin2hex(random_bytes(6));
    $photos = [
        'violet' => ['violet-evening.png', profile_png(1300, 975, [40, 30, 60], [210, 190, 240], $marker), 'A violet evening', 'The canal at dusk.'],
        'golden' => ['golden-morning.png', profile_png(600, 450, [60, 50, 20], [240, 220, 150]), 'A golden morning', ''],
        'teal' => ['teal-afternoon.png', profile_png(900, 600, [20, 50, 50], [170, 230, 220]), 'A teal afternoon', 'Shade by the water.'],
        'red' => ['red-dawn.png', profile_png(480, 480, [70, 20, 20], [240, 160, 150]), 'A red dawn', ''],
    ];
    // One photo a save, in the empty row the editor offers.
    $number = 0;
    foreach ($photos as $key => [$filename, $bytes, $alt, $caption]) {
        $number++;
        $editor = profile_editor($site, $owner);
        $slot = null;
        foreach ($editor['fields'] as $name => $value) {
            if (preg_match('/^profile_photos\[(\d)\]\[existing_path\]$/', (string)$name, $match) === 1 && $value === '') {
                $slot = (int)$match[1];
            }
        }
        bts_expect($slot !== null && in_array('profile_photo_files[' . $slot . ']', $editor['files'], true), 'The editor offers an empty photo row for photo ' . $number);
        $fields = array_replace($editor['fields'], ['profile_photos[' . $slot . '][alt]' => $alt, 'profile_photos[' . $slot . '][caption]' => $caption]);
        $saved = profile_saved(profile_save($site, $owner, $editor, $fields, ['profile_photo_files[' . $slot . ']' => [$filename, 'image/png', $bytes]]));
        $stored = (array)(profile_row($site, $ownerId)['profile_photos_json'] ?? []);
        bts_expect($saved && count($stored) === $number && (end($stored)['alt'] ?? '') === $alt, 'Save Profile stores photo ' . $number);
        $state['photos'][$key] = (string)(end($stored)['path'] ?? '');
        if ($key === 'violet') {
            $path = $state['photos'][$key];
            $kept = is_file($root . '/' . $path) ? (string)file_get_contents($root . '/' . $path) : '';
            $size = $kept !== '' ? getimagesizefromstring($kept) : false;
            bts_check(str_contains($bytes, $marker) && str_starts_with($path, 'media/profile-photos/' . $ownerId . '/') && is_array($size) && $size['mime'] === 'image/png' && $size[0] === 1300 && $size[1] === 975 && !str_contains($kept, $marker), 'An uploaded photo is stored under media/profile-photos/<user id>/ as a new image, without the text it carried');
            bts_check_same(profile_generated($root, $path), ['png' => [240, 360, 480, 800, 1200]] + (function_exists('imagewebp') ? ['webp' => [240, 360, 480, 800, 1200]] : []), 'The photo candidates generated when it is saved');
        }
    }
    $stored = (array)(profile_row($site, $ownerId)['profile_photos_json'] ?? []);
    bts_check_same(array_map(static fn(array $photo): string => $photo['alt'] . ' / ' . $photo['caption'], $stored), ['A violet evening / The canal at dusk.', 'A golden morning / ', 'A teal afternoon / Shade by the water.', 'A red dawn / '], 'The stored photos, in the order they were added, with alt text and captions');
    bts_check(count(array_filter($state['photos'], static fn(string $path): bool => str_starts_with($path, 'media/profile-photos/' . $ownerId . '/') && is_file($root . '/' . $path))) === 4, 'Each photo file is under media/profile-photos/<user id>/');

    // Four photos: the editor offers no empty row, and a fifth is not kept.
    $editor = profile_editor($site, $owner);
    $existing = [];
    foreach ($editor['fields'] as $name => $value) {
        if (preg_match('/^profile_photos\[(\d)\]\[existing_path\]$/', (string)$name) === 1) {
            $existing[] = $value;
        }
    }
    bts_check($existing === array_values($state['photos']), 'With four photos the editor shows their four rows and no empty one');
    $files = profile_photo_files($root, $ownerId);
    $fields = $editor['fields'] + ['profile_photo_order[4]' => '4', 'profile_photos[4][existing_path]' => '', 'profile_photos[4][alt]' => 'A fifth photo', 'profile_photos[4][caption]' => ''];
    $saved = profile_saved(profile_save($site, $owner, $editor, $fields, ['profile_photo_files[4]' => ['fifth.png', 'image/png', profile_png(500, 500, [10, 10, 10], [250, 250, 250])]]));
    bts_check($saved && array_column((array)(profile_row($site, $ownerId)['profile_photos_json'] ?? []), 'path') === array_values($state['photos']) && profile_photo_files($root, $ownerId) === $files, 'A fifth photo sent with four is neither stored nor kept');

    // A photo record in another account's folder is not shown.
    $foreign = 'media/profile-photos/' . ($ownerId + 100) . '/elsewhere.png';
    is_dir(dirname($root . '/' . $foreign)) || mkdir(dirname($root . '/' . $foreign), 0755, true);
    file_put_contents($root . '/' . $foreign, profile_png(400, 300, [0, 0, 90], [90, 90, 250]));
    $kept = (string)bts_row($site, 'user_profiles', 'user_id = ?', [$ownerId], 'user_id ASC')['profile_photos_json'];
    $update = bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . 'user_profiles` SET profile_photos_json = ? WHERE user_id = ?');
    $update->execute([json_encode(array_merge([['path' => $foreign, 'alt' => 'Not this Profile', 'caption' => '']], (array)json_decode($kept, true)), JSON_UNESCAPED_SLASHES), $ownerId]);
    $guest = [];
    $page = bts_request($site, '/profile/owner', $guest)['body'];
    $update->execute([$kept, $ownerId]);
    bts_check(!str_contains($page, 'elsewhere') && !str_contains($page, 'Not this Profile') && substr_count($page, '<figure class="profile-photo-item') === 4, 'A photo from another account\'s folder is not shown on the Profile');
});

bts_section('The public Profile', static function () use ($site, $base, &$owner, &$state, $webp): void {
    $guest = [];
    $response = bts_request($site, '/profile/owner', $guest);
    $xpath = profile_xpath($response['body']);
    $sections = profile_sections($xpath);
    bts_check($response['status'] === 200 && profile_text($xpath->query('//h1[@id="profile-name"]')->item(0)) === 'Avery Writes' && profile_text($xpath->query('//*[' . profile_class('profile-handle') . ']')->item(0)) === '@owner' && profile_text($xpath->query('//*[' . profile_class('profile-location') . ']')->item(0)) === 'Phoenix, Arizona', 'The public Profile shows the name, handle and location');
    bts_check_same(array_keys($sections), ['About', 'Featured', 'Photos', 'Now', 'Interests', 'Links', 'Details'], 'The sections of the public Profile');

    $about = $sections['About'] ?? null;
    bts_check(profile_texts($xpath, './/*[' . profile_class('profile-about-content') . ']/p', $about) === ['Notes from the desert.', 'A second paragraph about the canal path.'] && profile_text($xpath->query('.//strong', $about)->item(0)) === 'desert', 'About shows the Markdown as paragraphs with its emphasis');
    $featured = [];
    foreach ($xpath->query('.//a[' . profile_class('profile-featured-item') . ']', $sections['Featured'] ?? null) ?: [] as $link) {
        $featured[] = profile_text($xpath->query('.//*[' . profile_class('profile-featured-title') . ']', $link)->item(0)) . ' ' . $link->getAttribute('href') . ($link->getAttribute('target') !== '' ? ' ' . $link->getAttribute('target') . ' ' . $link->getAttribute('rel') : '');
    }
    bts_check_same($featured, ['Field Notes from the Canal /stream/field-notes/', 'Colophon Page /pages/colophon/', 'Portfolio https://example.com/portfolio _blank noopener noreferrer', 'Conference Talk https://example.org/talk _blank noopener noreferrer'], 'Featured: four items, a Stream post and a Page under their own titles, and two links');
    bts_check(!str_contains($response['body'], 'Fifth Featured Item') && profile_texts($xpath, './/*[' . profile_class('profile-featured-description') . ']', $sections['Featured'] ?? null) === ['Notes worth a second look.', 'Photographs from the desert.'], 'Featured shows the descriptions given, and not the fifth item');
    bts_check_same(profile_texts($xpath, './/figure//img/@alt', $sections['Photos'] ?? null), ['A violet evening', 'A golden morning', 'A teal afternoon', 'A red dawn'], 'Photos: the four photos, in order, by alt text');
    bts_check(profile_texts($xpath, './/figcaption', $sections['Photos'] ?? null) === ['The canal at dusk.', 'Shade by the water.'] && profile_text($xpath->query('.//*[' . profile_class('profile-now-text') . ']', $sections['Now'] ?? null)->item(0)) === 'Walking the canals every morning.', 'Photos shows the captions, and Now its text');
    bts_check_same(profile_texts($xpath, './/ul[@aria-label="Interests"]/li', $sections['Interests'] ?? null), ['Walking', 'Photography', 'Desert plants'], 'Interests: the list of interests');
    $links = [];
    foreach ($xpath->query('.//a', $sections['Links'] ?? null) ?: [] as $link) {
        $links[] = profile_text($link) . ' ' . $link->getAttribute('href') . ' ' . $link->getAttribute('rel');
    }
    bts_check_same($links, ['Website https://example.com/avery me nofollow noopener noreferrer', 'Newsletter https://example.com/newsletter me nofollow noopener noreferrer', 'Portfolio site https://example.org/portfolio me nofollow noopener noreferrer'], 'Links: the website, then the links in order');
    bts_check_same(profile_details($xpath), ['2 Published posts'], 'Details with only the published post count chosen');

    // The Profile does not repeat the Stream.
    bts_check($xpath->query('//h2[normalize-space()="Stream posts"]')->length === 0 && $xpath->query('//a[contains(@href, "/stream/stream-only-note")]')->length === 0 && !str_contains($response['body'], 'A note only the Stream lists'), 'The Profile has no list of Stream posts: a post it does not feature is not on it');

    // Edit Profile, for the owner only.
    $ownerView = profile_xpath(bts_request($site, '/profile/owner', $owner)['body']);
    bts_check(profile_attribute($ownerView, '//a[' . profile_class('profile-owner-edit') . '][normalize-space()="Edit Profile"]', 'href') === '/account.php?section=profile' && $xpath->query('//a[normalize-space()="Edit Profile"]')->length === 0, 'The owner\'s Profile links Edit Profile to the editor; a visitor sees no such link');

    // The cover: preloaded, loaded first, a WebP source over responsive fallbacks.
    $cover = $xpath->query('//section[@aria-label="Profile cover image"]//img[' . profile_class('profile-cover-image') . ']')->item(0);
    $coverSizes = '(max-width: 760px) calc(100vw - 1rem), (max-width: 1120px) calc(100vw - 2rem), 1040px';
    $fallback = $cover instanceof DOMElement ? $cover->getAttribute('srcset') : '';
    bts_check($cover instanceof DOMElement && $cover->getAttribute('loading') === 'eager' && $cover->getAttribute('fetchpriority') === 'high' && $cover->getAttribute('decoding') === 'async' && $cover->getAttribute('sizes') === $coverSizes && $cover->getAttribute('width') === '1700' && $cover->getAttribute('height') === '640', 'The cover image loads eagerly at high priority, with its size and its sizes');
    bts_check(profile_widths($fallback) === [480, 640, 960, 1280, 1600, 1700] && profile_candidates_serve($site, $fallback, 'image/png') && $cover instanceof DOMElement && $cover->getAttribute('src') === (profile_srcset($fallback)[3][0] ?? '?'), 'The cover falls back to PNG candidates 480 to 1600 wide and the original, from the 1280 one');
    $preloads = $xpath->query('//head/link[@rel="preload"][@as="image"]');
    $preload = $preloads !== false && $preloads->length === 1 ? $preloads->item(0) : null;
    if ($webp) {
        // The picture's first element is the WebP source, then its image.
        $picture = $cover instanceof DOMElement ? $xpath->query('ancestor::picture[1]', $cover)->item(0) : null;
        $source = $picture instanceof DOMElement ? $xpath->query('./*[1][self::source][@type="image/webp"]', $picture)->item(0) : null;
        $modern = $source instanceof DOMElement ? $source->getAttribute('srcset') : '';
        bts_check($picture instanceof DOMElement && $picture->getAttribute('class') === 'profile-cover-picture' && $source instanceof DOMElement && $source->getAttribute('sizes') === $coverSizes && profile_widths($modern) === [480, 640, 960, 1280, 1600] && profile_candidates_serve($site, $modern, 'image/webp'), 'The cover picture offers WebP candidates 480 to 1600 wide before its image');
        bts_check($preload instanceof DOMElement && $preload->getAttribute('type') === 'image/webp' && $preload->getAttribute('imagesrcset') === $modern && $preload->getAttribute('imagesizes') === $coverSizes && $preload->getAttribute('fetchpriority') === 'high' && $preload->getAttribute('href') === (profile_srcset($modern)[4][0] ?? '?'), 'The head preloads the cover\'s WebP candidates at high priority');
    } else {
        bts_skip('The cover\'s WebP picture source and preload', 'GD has no WebP support here.');
    }

    // The photos: lazy, low priority, a WebP source over responsive fallbacks.
    $photoSizes = 'auto, (max-width: 640px) calc(50vw - 1.25rem), (max-width: 1100px) calc(50vw - 2rem), 520px';
    $images = $xpath->query('//figure[' . profile_class('profile-photo-item') . ']//img');
    $lazy = $images !== false && $images->length === 4;
    foreach ($images ?: [] as $index => $image) {
        $lazy = $lazy && $image instanceof DOMElement && $image->getAttribute('loading') === 'lazy' && $image->getAttribute('fetchpriority') === 'low' && $image->getAttribute('decoding') === 'async' && $image->getAttribute('sizes') === $photoSizes
            && profile_attribute($xpath, 'ancestor::a[@data-stream-media-viewer]', 'aria-label', $image) === 'Open profile photo ' . ($index + 1) . ' of 4';
    }
    bts_check($lazy, 'Each photo loads lazily at low priority, with its sizes, in a link that opens it');
    foreach (['violet' => [1300, [240, 360, 480, 800, 1200, 1300], [240, 360, 480, 800, 1200]], 'golden' => [600, [240, 360, 480, 600], [240, 360, 480, 600]]] as $key => [$width, $fallbackWidths, $modernWidths]) {
        $image = $xpath->query('//figure//a[@href="/' . $state['photos'][$key] . '"]//img')->item(0);
        $srcset = $image instanceof DOMElement ? $image->getAttribute('srcset') : '';
        bts_check($image instanceof DOMElement && profile_widths($srcset) === $fallbackWidths && profile_candidates_serve($site, $srcset, 'image/png') && $image->getAttribute('src') === (profile_srcset($srcset)[2][0] ?? '?') && $image->getAttribute('width') === (string)$width, 'A photo ' . $width . ' wide falls back to PNG candidates ' . implode(', ', $fallbackWidths) . ', from the 480 one');
        if ($webp) {
            $picture = $image instanceof DOMElement ? $xpath->query('ancestor::picture[1]', $image)->item(0) : null;
            $source = $picture instanceof DOMElement ? $xpath->query('./*[1][self::source][@type="image/webp"]', $picture)->item(0) : null;
            $modern = $source instanceof DOMElement ? $source->getAttribute('srcset') : '';
            bts_check($picture instanceof DOMElement && $picture->getAttribute('class') === 'profile-photo-picture' && $source instanceof DOMElement && $source->getAttribute('sizes') === $photoSizes && profile_widths($modern) === $modernWidths && profile_candidates_serve($site, $modern, 'image/webp'), 'A photo ' . $width . ' wide offers WebP candidates ' . implode(', ', $modernWidths) . ' before its image');
        }
    }
    if (!$webp) {
        bts_skip('The photos\' WebP picture sources', 'GD has no WebP support here.');
    }

    // The head: Open Graph, Twitter and profile tags, and ProfilePage data.
    $canonical = $base . '/profile/owner';
    $description = 'Short notes about walks and light.';
    $tags = [
        'canonical' => profile_attribute($xpath, '//head/link[@rel="canonical"]', 'href'), 'og:type' => profile_meta($xpath, 'property', 'og:type'), 'og:url' => profile_meta($xpath, 'property', 'og:url'),
        'og:title' => profile_meta($xpath, 'property', 'og:title'), 'twitter:title' => profile_meta($xpath, 'name', 'twitter:title'),
        'description' => profile_meta($xpath, 'name', 'description'), 'og:description' => profile_meta($xpath, 'property', 'og:description'), 'twitter:description' => profile_meta($xpath, 'name', 'twitter:description'),
        'twitter:card' => profile_meta($xpath, 'name', 'twitter:card'), 'profile:username' => profile_meta($xpath, 'property', 'profile:username'), 'author' => profile_meta($xpath, 'name', 'author'),
        'og:image' => profile_meta($xpath, 'property', 'og:image'), 'og:image:alt' => profile_meta($xpath, 'property', 'og:image:alt'), 'twitter:image:alt' => profile_meta($xpath, 'name', 'twitter:image:alt'),
    ];
    // Absolute URLs read relative to the site, the cover's as 'the cover'.
    $tags['og:image'] = $tags['og:image'] === $base . '/' . $state['cover'] ? 'the cover' : $tags['og:image'];
    $tags = array_map(static fn(?string $value): ?string => $value === null ? null : str_replace($base, '{site}', $value), $tags);
    bts_check_same($tags, [
        'canonical' => '{site}/profile/owner', 'og:type' => 'profile', 'og:url' => '{site}/profile/owner',
        'og:title' => 'Avery Writes | Writes about walks, light and the desert', 'twitter:title' => 'Avery Writes | Writes about walks, light and the desert',
        'description' => $description, 'og:description' => $description, 'twitter:description' => $description,
        'twitter:card' => 'summary_large_image', 'profile:username' => 'owner', 'author' => 'Avery Writes',
        'og:image' => 'the cover', 'og:image:alt' => 'Avery Writes profile cover', 'twitter:image:alt' => 'Avery Writes profile cover',
    ], 'The Profile\'s head tags');
    $data = profile_structured_data($xpath);
    $person = is_array($data['mainEntity'] ?? null) ? $data['mainEntity'] : [];
    bts_check(($data['@context'] ?? '') === 'https://schema.org' && ($data['@type'] ?? '') === 'ProfilePage' && ($data['@id'] ?? '') === $canonical && ($data['url'] ?? '') === $canonical && ($data['name'] ?? '') === 'Avery Writes' && ($data['description'] ?? '') === $description, 'The head carries the ProfilePage data for the Profile');
    bts_check(($person['@type'] ?? '') === 'Person' && ($person['@id'] ?? '') === $canonical . '#person' && ($person['name'] ?? '') === 'Avery Writes' && ($person['alternateName'] ?? '') === '@owner' && ($person['url'] ?? '') === $canonical && ($person['description'] ?? '') === $description && str_starts_with((string)($person['image'] ?? ''), $base . '/media/'), 'Its Person is the owner: name, handle, URL, description and picture');
    bts_check_same($person['sameAs'] ?? null, ['https://example.com/avery', 'https://example.com/newsletter', 'https://example.org/portfolio'], 'The Person\'s sameAs, the website and the links,');
    bts_check_same($person['knowsAbout'] ?? null, ['Walking', 'Photography', 'Desert plants'], 'The Person\'s knowsAbout, the interests,');
});

bts_section('Reordering and removing Profile photos', static function () use ($site, $root, &$owner, $ownerId, &$state): void {
    // Move rows as Move up and Move down do: the order inputs follow the rows.
    $editor = profile_editor($site, $owner);
    $slots = [];
    foreach ($editor['fields'] as $name => $value) {
        if (preg_match('/^profile_photos\[(\d)\]\[existing_path\]$/', (string)$name, $match) === 1) {
            $slots[(string)array_search($value, $state['photos'], true)] = $match[1];
        }
    }
    $fields = profile_rows($editor['fields'], 'profile_photo_order', []);
    foreach (['teal', 'violet', 'red', 'golden'] as $index => $key) {
        $fields['profile_photo_order[' . $index . ']'] = $slots[$key] ?? '';
    }
    $saved = profile_saved(profile_save($site, $owner, $editor, $fields));
    $guest = [];
    $page = profile_xpath(bts_request($site, '/profile/owner', $guest)['body']);
    bts_check($saved && array_column((array)(profile_row($site, $ownerId)['profile_photos_json'] ?? []), 'path') === [$state['photos']['teal'], $state['photos']['violet'], $state['photos']['red'], $state['photos']['golden']], 'Photos are stored in the order of the rows sent');
    bts_check_same(profile_texts($page, '//figure//img/@alt'), ['A teal afternoon', 'A violet evening', 'A red dawn', 'A golden morning'], 'The Profile shows the photos in their new order');

    // Remove one photo as the Remove button does, and one with the check box
    // the page shows without JavaScript.
    $editor = profile_editor($site, $owner);
    $fields = $editor['fields'];
    $slotOf = static function (string $path) use ($fields): string {
        foreach ($fields as $name => $value) {
            if ($value === $path && preg_match('/^profile_photos\[(\d)\]\[existing_path\]$/', (string)$name, $match) === 1) {
                return $match[1];
            }
        }
        return '';
    };
    $golden = $slotOf($state['photos']['golden']);
    foreach (array_keys($fields) as $name) {
        if (str_starts_with((string)$name, 'profile_photos[' . $golden . ']') || ($name !== '' && str_starts_with((string)$name, 'profile_photo_order[') && $fields[$name] === $golden)) {
            unset($fields[$name]);
        }
    }
    $fields['profile_photo_remove_paths[0]'] = $state['photos']['golden'];
    $red = $slotOf($state['photos']['red']);
    bts_check($editor['xpath']->query('.//noscript//input[@type="checkbox"][@name="profile_photos[' . $red . '][remove]"]', $editor['form'])->length === 1, 'Without JavaScript, each saved photo has a check box to remove it');
    $fields['profile_photos[' . $red . '][remove]'] = '1';
    $generated = profile_generated($root, $state['photos']['golden']) + profile_generated($root, $state['photos']['red']);
    $saved = profile_saved(profile_save($site, $owner, $editor, $fields));
    bts_check($saved && array_column((array)(profile_row($site, $ownerId)['profile_photos_json'] ?? []), 'path') === [$state['photos']['teal'], $state['photos']['violet']], 'The removed photos leave the stored list, the others keep their order');
    clearstatcache(true);
    $left = [];
    foreach (['golden', 'red', 'teal'] as $key) {
        $left[$key] = ['file' => is_file($root . '/' . $state['photos'][$key]), 'candidates' => profile_generated($root, $state['photos'][$key]) !== []];
    }
    bts_check_same($left, ['golden' => ['file' => false, 'candidates' => false], 'red' => ['file' => false, 'candidates' => false], 'teal' => ['file' => true, 'candidates' => true]], 'Whether each photo still has its file and candidates: the two removed have neither');
    bts_check($generated !== [], 'The removed photos had candidates before');
    $page = profile_xpath(bts_request($site, '/profile/owner', $guest)['body']);
    bts_check_same(profile_texts($page, '//figure//img/@alt'), ['A teal afternoon', 'A violet evening'], 'The Profile shows the photos left');
});

bts_section('Download Profile ZIP', static function () use ($site, $root, &$owner, $ownerId, &$state): void {
    $page = bts_request($site, '/account.php?section=profile', $owner);
    $action = profile_export_action($page['body']);
    $response = bts_request($site, $action, $owner, bts_form_fields($page['body'], 'profile-portability-form'), ['timeout' => 120]);
    $disposition = bts_header($response, 'Content-Disposition');
    bts_check($action === '/profile-export.php' && $response['status'] === 200 && str_contains(bts_header($response, 'Content-Type'), 'application/zip') && preg_match('/^attachment; filename="bonumark-profile-owner-\d{8}-\d{6}\.zip"$/', $disposition) === 1, 'Download Profile ZIP, posted to the page\'s endpoint, downloads the Profile ZIP');
    bts_check(bts_header($response, 'Cache-Control') === 'no-store, private', 'The Profile ZIP is sent with Cache-Control: no-store, private');

    $entries = profile_zip_entries($response['body']);
    $json = json_decode($entries['profile.json'] ?? '', true);
    $profile = is_array($json['profile'] ?? null) ? $json['profile'] : [];
    $photoFiles = array_values(array_filter(array_keys($entries), static fn(string $name): bool => str_starts_with($name, 'profile-media/photo-')));
    sort($photoFiles);
    bts_check(isset($entries['profile.json'], $entries['profile.md'], $entries['README.txt'], $entries['profile-media/']) && $photoFiles === ['profile-media/photo-1.png', 'profile-media/photo-2.png'] && isset($entries['profile-media/cover.png'], $entries['profile-media/avatar.png']), 'The Profile ZIP holds profile.json, profile.md, README.txt, and profile-media/ with the picture, the cover and the photos');
    bts_check(($json['format'] ?? '') === 'bonumark-profile' && ($json['format_version'] ?? null) === 1, 'profile.json names its format: bonumark-profile, version 1');
    bts_check(($profile['username'] ?? '') === 'owner' && ($profile['display_name'] ?? '') === 'Avery Writes' && ($profile['headline'] ?? '') === 'Writes about walks, light and the desert' && str_starts_with((string)($profile['about_markdown'] ?? ''), 'Notes from the **desert**.') && ($profile['now'] ?? '') === 'Walking the canals every morning.' && ($profile['links'] ?? null) === [['label' => 'Newsletter', 'url' => 'https://example.com/newsletter'], ['label' => 'Portfolio site', 'url' => 'https://example.org/portfolio']] && ($profile['interests'] ?? null) === ['Walking', 'Photography', 'Desert plants'], 'profile.json carries the identity, links and interests');
    bts_check_same(array_map(static fn(array $item): string => $item['type'] . ' ' . $item['target'], (array)($profile['featured_items'] ?? [])), ['stream field-notes', 'page colophon', 'external https://example.com/portfolio', 'external https://example.org/talk'], 'profile.json\'s Featured items, as type and target');
    bts_check_same($profile['photos'] ?? null, [['media' => 'profile-media/photo-1.png', 'alt' => 'A teal afternoon', 'caption' => 'Shade by the water.'], ['media' => 'profile-media/photo-2.png', 'alt' => 'A violet evening', 'caption' => 'The canal at dusk.']], 'profile.json\'s photos, in order');
    bts_check_same($profile['optional_details'] ?? null, ['show_post_count' => true, 'show_comment_count' => false, 'show_member_since' => false], 'profile.json\'s optional details');
    $originals = static fn(string $path): string => is_file($root . '/' . $path) ? sha1_file($root . '/' . $path) : '';
    bts_check(sha1($entries['profile-media/photo-1.png'] ?? '') === $originals($state['photos']['teal']) && sha1($entries['profile-media/photo-2.png'] ?? '') === $originals($state['photos']['violet']) && sha1($entries['profile-media/cover.png'] ?? '') === $originals($state['cover']) && sha1($entries['profile-media/avatar.png'] ?? '') === $originals($state['avatar']) && ($profile['media']['cover']['file'] ?? '') === 'profile-media/cover.png', 'profile-media/ holds the original files of the photos, the cover and the picture');
    $markdown = $entries['profile.md'] ?? '';
    bts_check(str_starts_with($markdown, "# Avery Writes\n\n@owner\nHeadline: Writes about walks, light and the desert\n") && str_contains($markdown, "## About\n\nNotes from the **desert**.") && str_contains($markdown, "## Featured work\n\n- field-notes (Stream post: field-notes)\n  Notes worth a second look.\n- colophon (Page: colophon)\n- [Portfolio](https://example.com/portfolio)") && str_contains($markdown, "## Photos\n\n- Photo 1: profile-media/photo-1.png\n  Alt: A teal afternoon") && str_contains($markdown, '- Show published post count: yes'), 'profile.md is a readable Markdown copy of the Profile');

    // Nothing of the account's private or security records.
    $user = bts_row($site, 'users', 'id = ?', [$ownerId]);
    $private = array_intersect(profile_json_keys($json), ['email', 'password_hash', 'role', 'login_attempts', 'api_tokens']);
    $everything = implode("\n", $entries);
    bts_check(is_array($json) && $private === [] && (string)($user['email'] ?? '') !== '' && !str_contains($everything, (string)$user['email']) && !str_contains($everything, (string)$user['password_hash']), 'The Profile ZIP has no email, password hash, role, login attempts or API tokens');

    // The endpoint: signed in, with the form's token, and by POST.
    $before = profile_export_tmp($site);
    $guest = [];
    $signedOut = bts_request($site, '/profile-export.php', $guest, ['csrf_token' => bts_form_fields($page['body'], 'profile-portability-form')['csrf_token'] ?? '']);
    bts_check($signedOut['status'] === 302 && (string)parse_url($signedOut['location'], PHP_URL_PATH) === '/account.php' && (string)parse_url($signedOut['location'], PHP_URL_QUERY) === '' && !str_contains(bts_header($signedOut, 'Content-Type'), 'zip'), 'Signed out, the export sends to sign-in, not a ZIP');
    $forged = bts_request($site, '/profile-export.php', $owner, ['csrf_token' => 'not-the-form-token']);
    bts_check($forged['status'] === 403 && str_contains($forged['body'], 'Invalid request token.') && !str_contains(bts_header($forged, 'Content-Type'), 'zip') && profile_export_tmp($site) === $before, 'Without the form\'s token the export is refused, and writes nothing');
    $get = bts_request($site, '/profile-export.php', $owner);
    bts_check($get['status'] === 302 && str_ends_with($get['location'], '/account.php?section=profile') && !str_contains(bts_header($get, 'Content-Type'), 'zip'), 'Opening the export without the form returns to the Profile page');
});

bts_section('A featured Stream post that is no longer published', static function () use ($site): void {
    $update = bts_pdo()->prepare('UPDATE `' . bts_site($site)['prefix'] . "posts` SET status = ? WHERE slug = 'field-notes' AND post_type = 'stream'");
    $update->execute(['draft']);
    $guest = [];
    $page = bts_request($site, '/profile/owner', $guest);
    $update->execute(['published']);
    $xpath = profile_xpath($page['body']);
    bts_check_same(profile_texts($xpath, '//a[' . profile_class('profile-featured-item') . ']//*[' . profile_class('profile-featured-title') . ']'), ['Colophon Page', 'Portfolio', 'Conference Talk'], 'Featured leaves out a Stream post moved back to draft');
    bts_check($xpath->query('//a[contains(@href, "/stream/field-notes")]')->length === 0 && !str_contains($page['body'], 'Field Notes from the Canal'), 'The Profile neither links to the draft nor shows its title');
});

bts_section('Profile settings and removals', static function () use ($site, $root, &$owner, $ownerId, &$state): void {
    $guest = [];
    // Other optional details.
    $editor = profile_editor($site, $owner);
    $fields = $editor['fields'];
    unset($fields['show_post_count']);
    $saved = profile_saved(profile_save($site, $owner, $editor, $fields + ['show_member_since' => '1']));
    $page = profile_xpath(bts_request($site, '/profile/owner', $guest)['body']);
    $details = profile_details($page);
    bts_check($saved && count($details) === 1 && preg_match('/^\S.* Joined$/', $details[0]) === 1, 'Details follows Profile settings: the member-since date without the post count');

    // A private Profile.
    $editor = profile_editor($site, $owner);
    $saved = profile_saved(profile_save($site, $owner, $editor, array_replace($editor['fields'], ['profile_visibility' => 'private'])));
    $hidden = bts_request($site, '/profile/owner', $guest);
    $own = profile_xpath(bts_request($site, '/profile/owner', $owner)['body']);
    bts_check($saved && $hidden['status'] === 404 && str_contains($hidden['body'], 'Profile not found') && !str_contains($hidden['body'], 'Avery Writes'), 'A private Profile answers 404 to a visitor');
    bts_check(profile_text($own->query('//h1[@id="profile-name"]')->item(0)) === 'Avery Writes' && profile_meta($own, 'name', 'robots') === 'noindex,nofollow' && profile_structured_data($own) === [], 'Its owner still sees it, marked noindex and without ProfilePage data');
    $editor = profile_editor($site, $owner);
    profile_saved(profile_save($site, $owner, $editor, array_replace($editor['fields'], ['profile_visibility' => 'public'])));

    // Remove cover image.
    $coverVariants = profile_generated($root, $state['cover']);
    $editor = profile_editor($site, $owner);
    $saved = profile_saved(profile_save($site, $owner, $editor, $editor['fields'] + ['remove_cover_image' => '1']));
    $response = bts_request($site, '/profile/owner', $guest);
    $page = profile_xpath($response['body']);
    bts_check($saved && (profile_row($site, $ownerId)['cover_image_path'] ?? null) === '' && $coverVariants !== [] && !is_file($root . '/' . $state['cover']) && profile_generated($root, $state['cover']) === [], 'Remove cover image deletes the cover and its candidates');
    bts_check($page->query('//section[@aria-label="Profile cover image"]')->length === 0 && $page->query('//head/link[@rel="preload"][@as="image"]')->length === 0 && profile_meta($page, 'name', 'twitter:card') === 'summary' && profile_meta($page, 'property', 'og:image:alt') === 'Avery Writes profile picture', 'Without a cover the Profile shows and preloads none, and its card names the picture');

    // Remove profile picture.
    $editor = profile_editor($site, $owner);
    $saved = profile_saved(profile_save($site, $owner, $editor, $editor['fields'] + ['remove_avatar' => '1']));
    $editor = profile_editor($site, $owner);
    bts_check($saved && (string)(bts_row($site, 'users', 'id = ?', [$ownerId])['avatar_path'] ?? '?') === '' && !is_file($root . '/' . $state['avatar']), 'Remove profile picture deletes the picture');
    bts_check($editor['xpath']->query('.//input[@name="remove_cover_image" or @name="remove_avatar"]', $editor['form'])->length === 0, 'Once both are gone, the editor offers no control to remove them');
});

bts_section('Profile routes', static function () use ($site, &$owner): void {
    // A display name is no handle: only the username opens the Profile.
    $editor = profile_editor($site, $owner);
    $saved = profile_saved(profile_save($site, $owner, $editor, array_replace($editor['fields'], ['display_name' => 'Avery.Writes'])));
    $guest = [];
    $profile = bts_request($site, '/profile/owner', $guest);
    bts_check($saved && $profile['status'] === 200 && profile_text(profile_xpath($profile['body'])->query('//h1[@id="profile-name"]')->item(0)) === 'Avery.Writes', 'The Profile opens at /profile/owner under the display name Avery.Writes');
    foreach (['/profile/Avery.Writes', '/profile/avery.writes', '/profile.php?user=Avery.Writes', '/index.php?__bonumark_route=profile&user=Avery.Writes'] as $path) {
        $response = bts_request($site, $path, $guest);
        bts_check($response['status'] === 404 && str_contains($response['body'], 'Profile not found'), $path . ' answers 404: a display name opens no Profile');
    }
    // A Profile has no Stream route of its own: its Stream paths answer as a
    // path without any route does (on PHP's built-in server, index.php's
    // Home; under Apache, 404), never with the Profile or a Stream page.
    $unrouted = bts_request($site, '/no-such-place/stream/', $guest);
    $answer = static function (array $response): string {
        $xpath = profile_xpath($response['body']);
        return 'HTTP ' . $response['status'] . ', ' . profile_text($xpath->query('//title')->item(0)) . ', canonical ' . (string)profile_attribute($xpath, '//head/link[@rel="canonical"]', 'href') . (str_contains($response['body'], 'id="profile-name"') ? ', the Profile' : '');
    };
    fwrite(STDOUT, '  A path without a route answers ' . $answer($unrouted) . "\n");
    foreach (['/profile/owner/stream/', '/profile/owner/stream', '/profile/owner/stream/page/2/'] as $path) {
        $response = bts_request($site, $path, $guest);
        bts_check($answer($response) === $answer($unrouted) && !str_contains($response['body'], 'id="profile-name"'), $path . ' answers as a path without a route does, not with the Profile');
    }
});

bts_site_stop($site);
bts_finish('Profile export test');
