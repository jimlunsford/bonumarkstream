<?php
/**
 * Profile images without location data: HTTP regression test (Work 66C).
 *
 * A profile picture and a cover are stored as post photos are: a new image
 * without the location and camera data it was uploaded with. Pages show a
 * profile picture, cover or Profile photo only through copies made without
 * that data, never through the stored file. On a disposable install:
 *
 * - A Commenter's JPEG picture and the owner's JPEG cover, each carrying a
 *   GPS position, are stored without it. The Profile pages and the account
 *   page name no stored file, and every image address they name answers
 *   without the position. A picture smaller than its smallest size is shown
 *   through its copy at its own size.
 * - A picture, a cover and a photo stored before, each with a GPS position,
 *   keep their files at their addresses. Pages and the ActivityPub actor
 *   name only copies made without the position.
 * - A GIF picture is refused in Strict privacy mode, as a GIF post photo
 *   is. In Best effort it is kept, and shown through a copy of its first
 *   frame without the text it carried.
 *
 * BMS_PROFILE_IMAGES_TEST_SOURCE optionally selects the application tree to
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

const PIP_MARKER = 'BMS-PROFILE-LOCATION-6E1D';

/**
 * A JPEG $width × $height whose Exif block holds a GPS latitude and
 * longitude, and PIP_MARKER as its image description.
 */
function pip_jpeg(int $width, int $height): string
{
    $image = imagecreatetruecolor($width, $height);
    imagefilledrectangle($image, 0, 0, $width, $height, (int)imagecolorallocate($image, 30, 60, 90));
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int)imagecolorallocate($image, 220, 180, 120));
    ob_start();
    imagejpeg($image, null, 90);
    $jpeg = (string)ob_get_clean();

    // TIFF, little-endian: IFD0 holds the description and where the GPS IFD
    // is; the GPS IFD holds a latitude and a longitude.
    $entry = static fn(int $tag, int $type, int $count, string $value): string => pack('vvV', $tag, $type, $count) . str_pad($value, 4, "\0");
    $rationals = static fn(array $parts): string => implode('', array_map(static fn(array $part): string => pack('VV', $part[0], $part[1]), $parts));
    $text = PIP_MARKER . "\0";
    $gps = 8 + 2 + 2 * 12 + 4;
    $textAt = $gps + 2 + 4 * 12 + 4;
    $latitudeAt = $textAt + strlen($text);
    $longitudeAt = $latitudeAt + 24;
    $tiff = 'II' . pack('vV', 42, 8)
        . pack('v', 2) . $entry(0x010E, 2, strlen($text), pack('V', $textAt)) . $entry(0x8825, 4, 1, pack('V', $gps)) . pack('V', 0)
        . pack('v', 4) . $entry(0x0001, 2, 2, "N\0") . $entry(0x0002, 5, 3, pack('V', $latitudeAt)) . $entry(0x0003, 2, 2, "W\0") . $entry(0x0004, 5, 3, pack('V', $longitudeAt)) . pack('V', 0)
        . $text . $rationals([[10, 1], [20, 1], [3000, 100]]) . $rationals([[20, 1], [30, 1], [4000, 100]]);
    $segment = "Exif\0\0" . $tiff;
    return "\xFF\xD8\xFF\xE1" . pack('n', strlen($segment) + 2) . $segment . substr($jpeg, 2);
}

/** A GIF $width × $height whose comment extension holds PIP_MARKER. */
function pip_gif(int $width, int $height): string
{
    $image = imagecreate($width, $height);
    imagecolorallocate($image, 30, 60, 90);
    imagefilledellipse($image, intdiv($width, 2), intdiv($height, 2), intdiv($width, 2), intdiv($height, 2), (int)imagecolorallocate($image, 220, 180, 120));
    ob_start();
    imagegif($image);
    $gif = (string)ob_get_clean();
    // After the header, the screen descriptor and its colour table.
    $packed = ord($gif[10]);
    $at = 13 + (($packed & 0x80) !== 0 ? 3 * (2 ** (($packed & 0x07) + 1)) : 0);
    return substr($gif, 0, $at) . "\x21\xFE" . chr(strlen(PIP_MARKER)) . PIP_MARKER . "\x00" . substr($gif, $at);
}

/** Whether image bytes still carry what the fixture images were uploaded with. */
function pip_carries_location(string $bytes): bool
{
    return str_contains($bytes, PIP_MARKER) || str_contains($bytes, "Exif\0\0");
}

/**
 * Save Edit Profile with $files (field => [filename, type, bytes]), as the
 * page's form is sent. The lists, which a script fills, are left out: the
 * fixture's accounts have none.
 */
function pip_save(string $site, array &$jar, array $files): array
{
    $page = bts_request($site, '/account.php?section=profile', $jar);
    $fields = [];
    foreach (bts_form_fields($page['body'], 'profile-edit-form') as $name => $value) {
        if (!str_ends_with((string)$name, '[]')) {
            $fields[(string)$name] = (string)$value;
        }
    }
    $empty = ['', 'application/octet-stream', ''];
    return bts_request($site, '/account.php?section=profile', $jar, $fields, ['files' => array_replace(['avatar' => $empty, 'cover_image' => $empty], $files), 'timeout' => 120]);
}

/** Whether a save returned to the editor. */
function pip_saved(array $response): bool
{
    return $response['status'] === 302 && str_contains($response['location'], 'account.php?section=profile');
}

/** The image addresses a page names under /media/, from src, srcset, href, imagesrcset and content. @return list<string> */
function pip_addresses(string $site, string $html): array
{
    $base = bts_site($site)['base'];
    $addresses = [];
    preg_match_all('/\s(?:src|srcset|href|imagesrcset|content)="([^"]*)"/', $html, $matches);
    foreach ($matches[1] as $value) {
        foreach (explode(',', html_entity_decode($value, ENT_QUOTES, 'UTF-8')) as $candidate) {
            $address = (string)preg_replace('/\s+\d+[wx]$/', '', trim($candidate));
            if (str_starts_with($address, $base)) {
                $address = substr($address, strlen($base));
            }
            if (str_starts_with($address, '/media/')) {
                $addresses[$address] = true;
            }
        }
    }
    return array_keys($addresses);
}

/** Whether $html names the stored file $path anywhere, as written or escaped for JSON. */
function pip_names(string $html, string $path): bool
{
    return $path !== '' && (str_contains($html, $path) || str_contains($html, str_replace('/', '\/', $path)));
}

/**
 * The stored files among $paths that $html names: anywhere on a public
 * page; on Edit Profile, as an image address, since its form names each
 * photo it keeps by its stored path. @return list<string>
 */
function pip_named(string $site, string $html, array $paths, bool $editor): array
{
    $addresses = $editor ? pip_addresses($site, $html) : [];
    return array_values(array_filter($paths, static fn(string $path): bool => $editor ? in_array('/' . $path, $addresses, true) : pip_names($html, $path)));
}

/** The addresses among $addresses whose image still carries the fixture's position, or that do not answer with an image. @return list<string> */
function pip_carrying(string $site, array $addresses): array
{
    $carrying = [];
    foreach ($addresses as $address) {
        $guest = [];
        $response = bts_request($site, $address, $guest);
        if ($response['status'] !== 200 || !is_array(@getimagesizefromstring($response['body'])) || pip_carries_location($response['body'])) {
            $carrying[] = $address . ' (HTTP ' . $response['status'] . ')';
        }
    }
    return $carrying;
}

$source = rtrim((string)getenv('BMS_PROFILE_IMAGES_TEST_SOURCE') ?: dirname(__DIR__), '/');

$site = bts_site_start([
    'source' => $source,
    'config' => ['site_name' => 'Profile Images Fixture', 'site_tagline' => 'Profile images'],
    'accounts' => ['commenter' => 'commenter'],
]);
$root = bts_site($site)['root'];
$prefix = bts_site($site)['prefix'];
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
$ownerId = (int)(bts_row($site, 'users', 'username = ?', ['owner'])['id'] ?? 0);
$commenterId = (int)(bts_row($site, 'users', 'username = ?', ['commenter'])['id'] ?? 0);
bts_expect($ownerId > 0 && $commenterId > 0, 'The fixture has an owner and a Commenter');

$jpeg = pip_jpeg(600, 600);
bts_expect(pip_carries_location($jpeg) && is_array(@getimagesizefromstring($jpeg)), 'The fixture JPEG is an image carrying a GPS position');

$setMode = static function (string $mode) use ($site): void {
    bts_run($site, <<<'PHP'
        $pdo->prepare('INSERT INTO `' . $prefix . 'settings` (setting_key, setting_value, updated_at) VALUES (?, ?, NOW()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_at = NOW()')
            ->execute(['media_privacy_mode', $arguments['mode']]);
        PHP, ['mode' => $mode]);
};

bts_section('A picture and a cover uploaded now', static function () use ($site, $root, $ownerId, $commenterId, $jpeg): void {
    $commenter = bts_login($site, 'commenter', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    bts_expect(pip_saved(pip_save($site, $commenter, ['avatar' => ['phone.jpg', 'image/jpeg', $jpeg]])), 'A Commenter saves a JPEG profile picture that carries a GPS position');
    $avatar = (string)(bts_row($site, 'users', 'id = ?', [$commenterId])['avatar_path'] ?? '');
    $bytes = $avatar !== '' && is_file($root . '/' . $avatar) ? (string)file_get_contents($root . '/' . $avatar) : '';
    $size = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
    bts_check(str_starts_with($avatar, 'media/avatars/' . $commenterId . '/') && is_array($size) && $size[0] === 600 && ($size['mime'] ?? '') === 'image/jpeg' && !pip_carries_location($bytes), 'The picture is stored as a new JPEG 600 wide, without the position (' . $avatar . ')');

    $owner = bts_login($site);
    bts_expect(pip_saved(pip_save($site, $owner, ['cover_image' => ['coast.jpg', 'image/jpeg', pip_jpeg(1000, 400)]])), 'The owner saves a JPEG cover 1000 wide that carries a GPS position');
    $cover = (string)(bts_row($site, 'user_profiles', 'user_id = ?', [$ownerId], 'user_id ASC')['cover_image_path'] ?? '');
    $bytes = $cover !== '' && is_file($root . '/' . $cover) ? (string)file_get_contents($root . '/' . $cover) : '';
    $size = $bytes !== '' ? @getimagesizefromstring($bytes) : false;
    bts_check(str_starts_with($cover, 'media/profile-covers/' . $ownerId . '/') && is_array($size) && $size[0] === 1000 && !pip_carries_location($bytes), 'The cover is stored as a new image 1000 wide, without the position (' . $cover . ')');

    // A picture 80 wide has no smaller size: its copy at its own size is shown.
    bts_expect(pip_saved(pip_save($site, $owner, ['avatar' => ['small.jpg', 'image/jpeg', pip_jpeg(80, 80)]])), 'The owner saves a JPEG profile picture 80 wide that carries a GPS position');
    $small = (string)(bts_row($site, 'users', 'id = ?', [$ownerId])['avatar_path'] ?? '');

    $guest = [];
    $pages = [
        'the Commenter\'s Profile' => [bts_request($site, '/profile/commenter', $guest)['body'], [$avatar]],
        'the owner\'s Profile' => [bts_request($site, '/profile/owner', $guest)['body'], [$cover, $small]],
        'the Commenter\'s Edit Profile' => [bts_request($site, '/account.php?section=profile', $commenter)['body'], [$avatar]],
        'the owner\'s Edit Profile' => [bts_request($site, '/account.php?section=profile', $owner)['body'], [$cover, $small]],
    ];
    foreach ($pages as $label => [$html, $stored]) {
        $named = pip_named($site, $html, $stored, str_contains($label, 'Edit Profile'));
        $addresses = pip_addresses($site, $html);
        bts_check($named === [], ucfirst($label) . ' names no stored file' . ($named !== [] ? ': ' . bts_show($named) : ''));
        bts_check($addresses !== [] && pip_carrying($site, $addresses) === [], 'Each image address ' . $label . ' names answers with an image without the position (' . bts_show(pip_carrying($site, $addresses)) . ')');
    }
    $profile = $pages['the owner\'s Profile'][0];
    $copy = '/media/_generated/' . substr(dirname($small), strlen('media/')) . '/' . pathinfo($small, PATHINFO_FILENAME) . '-80w.jpg';
    bts_check(str_contains($profile, 'src="' . $copy . '"'), 'The picture 80 wide is shown through its copy at its own size, ' . $copy);
    bts_check(preg_match('/<meta property="og:image" content="([^"]+)"/', $profile, $match) === 1 && str_contains($match[1], '/media/_generated/profile-covers/' . $ownerId . '/'), 'The Profile\'s og:image is the cover\'s copy (' . ($match[1] ?? 'none') . ')');
});

bts_section('A picture, a cover and a photo stored before', static function () use ($site, $root, $ownerId): void {
    // Files from before uploads were cleaned: the bytes as uploaded.
    $files = [
        'avatar' => 'media/avatars/' . $ownerId . '/avatar-20240101000000-0a0b0c0d.jpg',
        'cover' => 'media/profile-covers/' . $ownerId . '/cover-20240101000000-0a0b0c0d.jpg',
        'photo' => 'media/profile-photos/' . $ownerId . '/photo-20240101000000-0a0b0c0d0e.jpg',
    ];
    foreach (['avatar' => [300, 300], 'cover' => [1200, 450], 'photo' => [700, 525]] as $key => [$width, $height]) {
        @mkdir(dirname($root . '/' . $files[$key]), 0755, true);
        file_put_contents($root . '/' . $files[$key], pip_jpeg($width, $height));
    }
    bts_run($site, <<<'PHP'
        $pdo->prepare('UPDATE `' . $prefix . 'users` SET avatar_path = ? WHERE id = ?')->execute([$arguments['avatar'], $arguments['owner']]);
        $pdo->prepare('UPDATE `' . $prefix . 'user_profiles` SET cover_image_path = ?, profile_photos_json = ? WHERE user_id = ?')
            ->execute([$arguments['cover'], json_encode([['path' => $arguments['photo'], 'alt' => 'A harbour', 'caption' => '']]), $arguments['owner']]);
        PHP, $files + ['owner' => $ownerId]);

    $guest = [];
    $owner = bts_login($site);
    $html = [
        'the owner\'s Profile' => bts_request($site, '/profile/owner', $guest)['body'],
        'the owner\'s Edit Profile' => bts_request($site, '/account.php?section=profile', $owner)['body'],
    ];
    foreach ($html as $label => $page) {
        $named = pip_named($site, $page, array_values($files), str_contains($label, 'Edit Profile'));
        $addresses = pip_addresses($site, $page);
        bts_check($named === [], ucfirst($label) . ' names none of the files stored before' . ($named !== [] ? ': ' . bts_show($named) : ''));
        bts_check($addresses !== [] && pip_carrying($site, $addresses) === [], 'Each image address ' . $label . ' names answers with an image without the position (' . bts_show(pip_carrying($site, $addresses)) . ')');
    }
    $profile = $html['the owner\'s Profile'];
    foreach (['avatar' => 'picture', 'cover' => 'cover', 'photo' => 'photo'] as $key => $label) {
        $shown = array_values(array_filter(pip_addresses($site, $profile), static fn(string $address): bool => str_contains($address, '/' . pathinfo($files[$key], PATHINFO_FILENAME) . '-')));
        bts_check($shown !== [], 'The Profile shows the ' . $label . ' stored before through its copies (' . bts_show($shown) . ')');
    }

    // The files themselves stay where they are.
    $kept = [];
    foreach ($files as $key => $path) {
        $response = bts_request($site, '/' . $path, $guest);
        $kept[$key] = $response['status'] === 200 && pip_carries_location($response['body']);
    }
    bts_check_same($kept, ['avatar' => true, 'cover' => true, 'photo' => true], 'Each file stored before stays at its address as it was');

    $actor = (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/profiles.php';
        require_once __DIR__ . '/_bonumark_stream/app/activitypub-serialization.php';
        bts_out([
            'avatar' => bms_activitypub_profile_image_url($arguments['avatar'], 'avatar', 'https://stream.example'),
            'cover' => bms_activitypub_profile_image_url($arguments['cover'], 'cover', 'https://stream.example'),
        ]);
        PHP, $files);
    bts_check(
        str_starts_with((string)($actor['avatar'] ?? ''), 'https://stream.example/media/_generated/avatars/' . $ownerId . '/')
        && str_starts_with((string)($actor['cover'] ?? ''), 'https://stream.example/media/_generated/profile-covers/' . $ownerId . '/'),
        'The ActivityPub actor names the copies of the picture and the cover, not the stored files (' . bts_show($actor) . ')'
    );
});

bts_section('A GIF profile picture', static function () use ($site, $root, $commenterId, $setMode): void {
    $commenter = bts_login($site, 'commenter', BTS_OWNER_PASSWORD, ['path' => '/account.php']);
    $before = (string)(bts_row($site, 'users', 'id = ?', [$commenterId])['avatar_path'] ?? '');
    $gif = pip_gif(240, 240);
    bts_expect(pip_carries_location($gif) && (@getimagesizefromstring($gif)['mime'] ?? '') === 'image/gif', 'The fixture GIF is an image carrying the marker text');

    $setMode('strict');
    $refused = pip_save($site, $commenter, ['avatar' => ['wave.gif', 'image/gif', $gif]]);
    $after = (string)(bts_row($site, 'users', 'id = ?', [$commenterId])['avatar_path'] ?? '');
    bts_check(!pip_saved($refused) && str_contains($refused['body'], 'could not be privacy-cleaned') && $after === $before, 'In Strict privacy mode a GIF picture is refused, as a GIF post photo is, and the picture stays as it was');

    $setMode('best_effort');
    bts_expect(pip_saved(pip_save($site, $commenter, ['avatar' => ['wave.gif', 'image/gif', $gif]])), 'In Best effort a GIF picture is saved');
    $stored = (string)(bts_row($site, 'users', 'id = ?', [$commenterId])['avatar_path'] ?? '');
    $guest = [];
    $page = bts_request($site, '/profile/commenter', $guest)['body'];
    $addresses = array_values(array_filter(pip_addresses($site, $page), static fn(string $address): bool => str_contains($address, '/' . pathinfo($stored, PATHINFO_FILENAME) . '-')));
    bts_check(str_ends_with($stored, '.gif') && !pip_names($page, $stored), 'The Commenter\'s Profile names no stored GIF file (' . $stored . ')');
    bts_check($addresses !== [] && pip_carrying($site, $addresses) === [], 'The GIF picture is shown through copies without the text it carried (' . bts_show($addresses) . ')');
});

bts_finish('Profile image privacy test');
