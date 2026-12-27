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
 * - A moving WebP picture is refused where the server can't make a still
 *   copy of it, as without Imagick, and the picture before it stays; with
 *   Imagick it shows as a still (Work 85B).
 * - A JPEG's colour profile stays in the cleaned file and every copy of it,
 *   JPEG and WebP, of a profile picture, a cover and a Media Library photo,
 *   with nothing else of the upload. One that isn't for RGB goes (Work 85B).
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

bts_section('The colour profile of a photo', static function () use ($site, $root, $ownerId, $commenterId, $prefix): void {
    // A small colour profile, such as phones and cameras put in, for $space.
    $profile = static function (string $space): string {
        $tag = 'text' . "\0\0\0\0" . 'BMS test colours, no picture of any place.' . "\0\0";
        $body = pack('N', 1) . 'cprt' . pack('NN', 144, strlen($tag)) . $tag;
        $head = pack('N', 128 + strlen($body)) . "\0\0\0\0\4\0\0\0mntr" . $space . 'XYZ ' . str_repeat("\0", 12) . 'acsp';
        return str_pad($head, 128, "\0") . $body;
    };
    $put = static fn(string $jpeg, string $icc): string => substr($jpeg, 0, 2) . "\xFF\xE2" . pack('n', strlen($icc) + 16) . "ICC_PROFILE\0\x01\x01" . $icc . substr($jpeg, 2);
    $icc = $profile('RGB ');
    // What each file holds: '=' its colour profile whole, '-' none, and whether the position is in it.
    $holds = static function (array $files) use ($root, $icc): array {
        $seen = [];
        foreach ($files as $file) {
            $bytes = (string)file_get_contents($root . '/' . $file);
            $read = pathinfo($file, PATHINFO_EXTENSION) === 'webp' ? @imagecreatefromwebp($root . '/' . $file) : @imagecreatefromstring($bytes);
            $seen[] = pathinfo($file, PATHINFO_EXTENSION) . ' ' . (str_contains($bytes, $icc) ? '=' : (preg_match('/ICC_PROFILE|ICCP|acsp/', $bytes) === 1 ? '?' : '-')) . ($read instanceof GdImage ? '' : ' unreadable') . (pip_carries_location($bytes) ? ' with the position' : '');
        }
        return array_values(array_unique($seen));
    };
    $under = static fn(string $path): array => array_map(static fn(string $file): string => substr($file, strlen($root . '/')), array_merge([$root . '/' . $path], glob($root . '/media/_generated/' . substr(pathinfo($path, PATHINFO_DIRNAME), 6) . '/' . pathinfo($path, PATHINFO_FILENAME) . '-*') ?: []));

    $photo = $put(pip_jpeg(1300, 900), $icc);
    $owner = bts_login($site);
    bts_expect(pip_saved(pip_save($site, $owner, ['avatar' => ['p.jpg', 'image/jpeg', $photo], 'cover_image' => ['c.jpg', 'image/jpeg', $photo]])), 'The owner saves a picture and a cover with a colour profile and a position');
    $picture = $under((string)bts_row($site, 'users', 'id = ?', [$ownerId])['avatar_path']);
    $cover = $under((string)bts_row($site, 'user_profiles', 'user_id = ?', [$ownerId], 'user_id')['cover_image_path']);
    $fields = bts_form_fields(bts_request($site, '/admin/media-upload.php', $owner)['body'], 'name="media_file"');
    bts_request($site, '/admin/media-upload.php', $owner, $fields, ['files' => ['media_file' => ['p.jpg', 'image/jpeg', $photo]]]);
    $media = bts_row($site, 'media', '1 = 1', [], 'id DESC');
    $library = $under((string)$media['public_path']);
    bts_check_same([count($picture), count($cover), count($library)], [4, 11, 4], 'The files of the picture, the cover and the Media Library photo, each with its sizes');
    bts_check_same([$holds($picture), $holds($cover), $holds($library)], [['jpg ='], ['jpg =', 'webp ='], ['jpg =']], 'What the files of each hold: the colour profile whole, and no position');
    bts_check_same([(int)$media['file_size'], (string)$media['file_hash']], [filesize($root . '/' . $media['public_path']), hash_file('sha256', $root . '/' . $media['public_path'])], 'The library records the file as it is stored');

    // One for another colour space, one cut short, one larger than any size of
    // a picture should carry, which comes in two parts, and none.
    $large = pack('N', 128 + 90000) . substr($icc, 4, 124) . str_repeat("\0", 90000);
    $two = pip_jpeg(600, 500);
    foreach (array_reverse(str_split($large, 65519), true) as $part => $bytes) {
        $two = substr($two, 0, 2) . "\xFF\xE2" . pack('n', strlen($bytes) + 16) . "ICC_PROFILE\0" . chr($part + 1) . "\x02" . $bytes . substr($two, 2);
    }
    foreach (['a profile of 90 KB' => $two, 'a CMYK profile' => $put(pip_jpeg(600, 500), $profile('CMYK')), 'half a profile' => $put(pip_jpeg(600, 500), substr($icc, 0, 150)), 'no profile' => pip_jpeg(600, 500)] as $what => $jpeg) {
        bts_request($site, '/admin/media-upload.php', $owner, $fields, ['files' => ['media_file' => ['p.jpg', 'image/jpeg', $jpeg]]]);
        bts_check_same($holds($under((string)bts_row($site, 'media', '1 = 1', [], 'id DESC')['public_path'])), ['jpg -'], ucfirst($what) . ': what the stored file and its size hold');
    }
    if (class_exists('Imagick')) {
        $source = bts_temp_file('colours', '.jpg');
        file_put_contents($source, $photo);
        $made = (array)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/media.php';
            $file = __DIR__ . '/media/by-imagick.jpg';
            $cleaned = bms_media_privacy_clean_with_imagick($arguments[0], $file, 'image/jpeg');
            bts_out([$cleaned, 'media/by-imagick.jpg']);
            PHP, [$source]);
        bts_check_same([$made[0], $holds([(string)$made[1]])], [true, ['jpg =']], 'Cleaned by Imagick: whether it is, and what the file holds');
    } else {
        bts_skip('A colour profile kept by Imagick\'s cleaning', 'this PHP has no Imagick');
    }
});

/** A moving WebP $side × $side of $frames frames. */
function pip_moving_webp(int $side, int $frames): string
{
    $three = static fn(int $value): string => substr(pack('V', $value), 0, 3);
    $chunk = static fn(string $name, string $data): string => $name . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
    $all = '';
    for ($n = 0; $n < $frames; $n++) {
        $image = imagecreatetruecolor($side, $side);
        imagefilledrectangle($image, 0, 0, $side, $side, (int)imagecolorallocate($image, 60 * $n % 255, 90, 120));
        ob_start();
        imagewebp($image, null, 60);
        $all .= $chunk('ANMF', $three(0) . $three(0) . $three($side - 1) . $three($side - 1) . $three(100) . "\0" . substr((string)ob_get_clean(), 12));
    }
    $body = 'WEBP' . $chunk('VP8X', "\x02\0\0\0" . $three($side - 1) . $three($side - 1)) . $chunk('ANIM', "\0\0\0\0\0\0") . $all;
    return 'RIFF' . pack('V', strlen($body)) . $body;
}

$moving = static function (string $site, bool $still): void {
    $root = bts_site($site)['root'];
    $jar = bts_login($site, 'commenter');
    $id = (int)bts_row($site, 'users', 'username = ?', ['commenter'])['id'];
    $image = imagecreatetruecolor(240, 240);
    ob_start();
    imagepng($image);
    bts_expect(pip_saved(pip_save($site, $jar, ['avatar' => ['p.png', 'image/png', $png = (string)ob_get_clean()]])), 'A still picture is saved');
    $before = (string)bts_row($site, 'users', 'id = ?', [$id])['avatar_path'];
    foreach (['avatar', 'cover_image', 'profile_photo_files[0]'] as $field) {
        $guest = [];
        $answer = pip_save($site, $jar, [$field => ['m.webp', 'image/webp', pip_moving_webp(200, 4)]]);
        if ($still) {
            $shown = pip_addresses($site, bts_request($site, '/profile/commenter', $guest)['body']);
            $webp = array_values(array_filter($shown, static fn(string $address): bool => str_ends_with($address, '.webp')));
            bts_check(pip_saved($answer) && $webp !== [] && pip_carrying($site, $webp) === [], 'With Imagick, a moving WebP as ' . $field . ' shows as a still (' . bts_show($webp) . ')');
        } else {
            bts_check(!pip_saved($answer) && str_contains(html_entity_decode($answer['body'], ENT_QUOTES), 'This server can\'t make a still picture of an image that moves. Save it as a still JPG, PNG or WebP image, and upload that.'), 'Without Imagick, a moving WebP as ' . $field . ' is refused, with what to do');
        }
    }
    if (!$still) {
        $row = bts_row($site, 'user_profiles', 'user_id = ?', [$id], 'user_id');
        $files = glob($root . '/media/{avatars,profile-covers,profile-photos}/' . $id . '/*', GLOB_BRACE) ?: [];
        bts_check_same([(string)bts_row($site, 'users', 'id = ?', [$id])['avatar_path'], $row['cover_image_path'] ?? '', $row['profile_photos_json'] ?? '[]', array_map(static fn(string $file): string => substr($file, strlen($root . '/')), $files)], [$before, '', '[]', [$before]], 'The picture before it stays, and no other file is stored');
    }
};
bts_section('A moving WebP picture', static function () use ($site, $source, $moving): void {
    if (!class_exists('Imagick')) {
        $moving($site, false);
        return;
    }
    $moving($site, true);
    // The same on a server that doesn't load Imagick.
    $folder = bts_temp_dir('ini');
    foreach (array_filter(array_map('trim', explode(',', (string)php_ini_scanned_files()))) as $file) {
        stripos(basename($file), 'imagick') !== false || symlink($file, $folder . '/' . basename($file));
    }
    putenv('PHP_INI_SCAN_DIR=' . $folder);
    try {
        if (trim((string)shell_exec(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg('echo class_exists("Imagick") ? "yes" : "no";'))) !== 'no') {
            bts_skip('A moving WebP without Imagick', 'Imagick can\'t be left out of this PHP');
            return;
        }
        $without = bts_site_start(['source' => $source, 'accounts' => ['commenter' => 'commenter']]);
        $moving($without, false);
        bts_site_stop($without);
    } finally {
        putenv('PHP_INI_SCAN_DIR');
    }
});

bts_finish('Profile image privacy test');
