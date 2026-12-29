<?php
/**
 * What the public pages draw: regression test (Work 65C).
 *
 * On a public-tour site (scripts/fixtures/public-tour.php), signed out, in
 * Chrome at 1440 x 900 and 390 x 844 (scripts/public-drawing-browser-test.cjs):
 *
 * - A code block in a Stream Post, on Home and on the post's own page, draws
 *   its lines with no box around each one, as a code block in a Page does,
 *   while inline code keeps its box.
 * - Home's pinned card draws its border in the theme's accent line color,
 *   and the card after it in the line color: each side's color, and the
 *   pixel Chrome drew on the top border, which is that color laid over what
 *   Chrome draws there without the border.
 * - Each photo of a post's gallery, on Home and on the post's own page,
 *   fills its tile: where its box, its size and its object-fit put the
 *   photo, clipped by the tile, is the whole tile. Its object-fit is the
 *   gallery's --bms-media-gallery-object-fit, cover, and becomes contain
 *   when the gallery sets the property to contain.
 * - A like the site refuses for too many like attempts, on Home and on the
 *   post's own page: the like button shows the site's message, drawn in
 *   full inside the page's width and over none of the like row's items,
 *   while the row keeps its layout: each item keeps its place and size in
 *   the row, and the row and the card keep their size.
 *
 * On a second site, whose theme's stylesheet asks another site for a
 * background image on every page, and for one on a form whose field begins
 * with a certain letter:
 *
 * - The account page loads images only from its own site, in every state:
 *   signed out, Forgot password, a reset link, a form it answers, signed in
 *   as the owner and as a commenter, Edit Profile, and when it can't be
 *   shown. Its Content-Security-Policy says so, and Chrome asks the other
 *   site for nothing. The theme's stylesheet still applies.
 * - Every other page goes on showing images of other sites: a post's image
 *   and its link card's, signed out and as the owner.
 *
 * BMS_PUBLIC_DRAWING_TEST_SOURCE optionally selects the application tree to
 * test, for example a checkout of an earlier commit. Needs Chrome and the
 * playwright-core module (NODE_PATH). Requires BMS_DB_HOST, BMS_DB_NAME,
 * BMS_DB_USER, BMS_DB_PASS and BMS_DB_DANGER_RESET=1. Only random bms_t*
 * tables are created and removed.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
bts_require_database();

$source = (string)getenv('BMS_PUBLIC_DRAWING_TEST_SOURCE') ?: dirname(__DIR__);

/** A CSS rgb() or rgba() color as [red, green, blue, alpha]; null for any other value. */
function drawing_color(string $css): ?array
{
    if (preg_match('/^rgba?\((\d+), (\d+), (\d+)(?:, ([\d.]+))?\)$/', $css, $match) !== 1) {
        return null;
    }
    return [(int)$match[1], (int)$match[2], (int)$match[3], isset($match[4]) ? (float)$match[4] : 1.0];
}

/**
 * Whether the pixel Chrome drew on a card's top border, $card['drawn'], is
 * the border's color laid over the pixel drawn there without the border,
 * $card['under'], within 3 in each channel.
 */
function drawing_border_drawn(array $card): bool
{
    $color = drawing_color((string)($card['colors'][0] ?? ''));
    $drawn = $card['drawn'] ?? null;
    $under = $card['under'] ?? null;
    if ($color === null || !is_array($drawn) || !is_array($under) || count($drawn) !== 3 || count($under) !== 3) {
        return false;
    }
    foreach ([0, 1, 2] as $channel) {
        if (abs($drawn[$channel] - ($color[3] * $color[$channel] + (1 - $color[3]) * $under[$channel])) > 3) {
            return false;
        }
    }
    return true;
}

/** Whether two boxes, [left, top, width, height], are the same within a pixel. */
function drawing_same_box(mixed $a, mixed $b): bool
{
    if (!is_array($a) || !is_array($b) || count($a) !== 4 || count($b) !== 4 || $a[2] <= 0 || $a[3] <= 0) {
        return false;
    }
    foreach ([0, 1, 2, 3] as $index) {
        if (abs((float)$a[$index] - (float)$b[$index]) > 1) {
            return false;
        }
    }
    return true;
}

bts_section('Public pages in Chrome', static function () use ($source): void {
    if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core for the public pages (set NODE_PATH)')) {
        return;
    }
    $site = bpt_site('public', $source);
    $report = sys_get_temp_dir() . '/bms-public-drawing-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $status = bts_command(['node', __DIR__ . '/public-drawing-browser-test.cjs', bts_site($site)['base'], $report], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    if (!bts_check($status === 0 && $result !== [], 'Chrome drew the public pages')) {
        fwrite(STDOUT, (string)@file_get_contents($report . '/browser.log'));
    }

    $unboxed = ['border' => ['0px', '0px', '0px', '0px'], 'padding' => ['0px', '0px', '0px', '0px'], 'background' => 'rgba(0, 0, 0, 0)'];
    foreach (['desktop' => '1440 x 900', 'phone' => '390 x 844'] as $size => $label) {
        $code = (array)($result[$size]['code'] ?? []);
        foreach (['home' => 'on Home', 'post' => 'on its own page'] as $where => $place) {
            $block = $code[$where]['block'] ?? null;
            $inline = (array)($code[$where]['inline'] ?? []);
            bts_check($block === $unboxed && ($code['page']['block'] ?? null) === $unboxed,
                'At ' . $label . ', a code block in a Stream Post ' . $place . ' draws no box around each line, as a code block in a Page does (' . bts_show([$block, $code['page']['block'] ?? null]) . ')');
            bts_check(($inline['border'] ?? null) === ['1px', '1px', '1px', '1px'] && ($inline['background'] ?? $unboxed['background']) !== $unboxed['background'],
                'At ' . $label . ', inline code in a Stream Post ' . $place . ' keeps its box (' . bts_show($inline) . ')');
        }

        $tokens = (array)($result[$size]['tokens'] ?? []);
        $accent = (string)($tokens['--ledger-accent-line'] ?? '');
        $line = (string)($tokens['--ledger-line'] ?? '');
        $pinned = (array)($result[$size]['pinned']['pinned'] ?? []);
        $next = (array)($result[$size]['pinned']['next'] ?? []);
        bts_check(drawing_color($accent) !== null && $accent !== $line && ($pinned['colors'] ?? null) === array_fill(0, 4, $accent) && ($next['colors'] ?? null) === array_fill(0, 4, $line),
            'At ' . $label . ", Home's pinned card has a border in the accent line color on every side, and the card after it in the line color (" . bts_show(['accent line' => $accent, 'line' => $line, 'pinned' => $pinned['colors'] ?? null, 'next' => $next['colors'] ?? null]) . ')');
        bts_check(drawing_border_drawn($pinned) && drawing_border_drawn($next) && ($pinned['colors'][0] ?? '') === $accent,
            'At ' . $label . ", Chrome draws the pinned card's top border in the accent line color, and the next card's in the line color (drawn " . bts_show($pinned['drawn'] ?? null) . ' over ' . bts_show($pinned['under'] ?? null) . ', and ' . bts_show($next['drawn'] ?? null) . ' over ' . bts_show($next['under'] ?? null) . ')');

        foreach (['home' => 'on Home', 'post' => 'on its own page'] as $where => $place) {
            $gallery = (array)($result[$size]['gallery'][$where] ?? []);
            $tiles = (array)($gallery['tiles'] ?? []);
            $filled = count($tiles) === 3;
            foreach ($tiles as $tile) {
                $filled = $filled && !empty($tile['loaded']) && drawing_same_box($tile['shown'] ?? null, $tile['tile'] ?? null);
            }
            bts_check($filled, 'At ' . $label . ", each of the three photos of a post's gallery " . $place . ' fills its tile (' . implode('; ', array_map(static fn(array $tile): string => 'tile ' . bts_show($tile['tile'] ?? null) . ', photo shown ' . bts_show($tile['shown'] ?? null) . ' with ' . ($tile['fit'] ?? '?'), $tiles)) . ')');
            bts_check(($gallery['property'] ?? '') === 'cover' && array_column($tiles, 'fit') === ['cover', 'cover', 'cover'] && ($gallery['contain'] ?? null) === ['contain', 'contain', 'contain'],
                'At ' . $label . ", the gallery's photos " . $place . ' take their object-fit from --bms-media-gallery-object-fit: cover as the theme sets it, contain once the gallery sets contain (' . bts_show([$gallery['property'] ?? null, array_column($tiles, 'fit'), $gallery['contain'] ?? null]) . ')');
        }

        foreach (['home' => 'on Home', 'post' => 'on its own page'] as $where => $place) {
            $like = (array)($result[$size]['like'][$where] ?? []);
            $before = (array)($like['before'] ?? []);
            $during = (array)($like['during'] ?? []);
            $message = 'Too many like attempts. Try again in a moment.';
            bts_check(($like['refused'] ?? null) === $message && ($during['text'] ?? null) === $message,
                'At ' . $label . ", a like the site refuses for too many like attempts shows the site's message on the like button " . $place . ' (' . bts_show([$like['refused'] ?? null, $during['text'] ?? null]) . ')');
            $items = (array)($before['items'] ?? []);
            $steady = $items !== [] && count($items) === count((array)($during['items'] ?? []))
                && drawing_same_box([0, 0, ...(array)($before['size'] ?? [])], [0, 0, ...(array)($during['size'] ?? [])])
                && abs((float)($before['cardHeight'] ?? 0) - (float)($during['cardHeight'] ?? -2)) <= 1;
            foreach ($items as $index => $box) {
                $steady = $steady && drawing_same_box($box, $during['items'][$index] ?? null);
            }
            bts_check($steady, 'At ' . $label . ', the like row ' . $place . ' keeps its layout while the like button shows the message: each item keeps its place and size in the row, and the row and the card keep their size (before ' . bts_show(['items' => $items, 'row' => $before['size'] ?? null, 'card' => $before['cardHeight'] ?? null]) . ', while ' . bts_show(['items' => $during['items'] ?? null, 'row' => $during['size'] ?? null, 'card' => $during['cardHeight'] ?? null]) . ')');
            $drawn = array_map('floatval', (array)($during['textDrawn'] ?? []));
            $apart = count($drawn) === 4 && $drawn[0] >= 0 && $drawn[0] < $drawn[2] && $drawn[2] <= (float)($during['viewport'] ?? 0);
            foreach ((array)($during['itemsDrawn'] ?? []) as $item) {
                $apart = $apart && ($drawn[2] <= $item[0] || $item[2] <= $drawn[0] || $drawn[3] <= $item[1] || $item[3] <= $drawn[1]);
            }
            bts_check($apart, 'At ' . $label . ', the message ' . $place . " is drawn in full inside the page's width, over none of the like row's items (" . bts_show(['message' => $drawn, 'items' => $during['itemsDrawn'] ?? null, 'width' => $during['viewport'] ?? null]) . ')');
        }
    }

    $errors = (array)($result['errors'] ?? []);
    bts_check($errors === [], 'Chrome reports no script error or failed step on the public pages' . ($errors === [] ? '' : ': ' . implode(' | ', array_slice($errors, 0, 5))));
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_section('Images of other sites', static function () use ($source): void {
    $site = bts_site_start(['source' => $source, 'accounts' => ['reader' => 'commenter']]);
    $theme = bts_site($site)['root'] . '/assets/themes/default/assets/css/theme.css';
    $rules = "\nbody { background-image: url(https://pictures.example/page.png) !important; cursor: help; }\n";
    foreach (['o' => 'owner', 'r' => 'reader'] as $letter => $who) {
        $rules .= '.account-form:has(input[name="email"][value^="' . $letter . '"]) { background-image: url(https://pictures.example/' . $who . ".png); }\n";
    }
    $rules .= ".account-form:has(input[name=\"token\"][value]) { background-image: url(https://pictures.example/link.png); }\n";
    file_put_contents($theme, $rules, FILE_APPEND);
    $token = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/password-recovery.php';
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'pier', 'title' => 'Pier', 'description' => 'A pier.', 'body' => "![The pier](https://pictures.example/pier.png)\n\nhttps://news.example/story", 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream',
            'link_preview_url' => 'https://news.example/story', 'link_preview_title' => 'The story', 'link_preview_description' => 'A story.', 'link_preview_image' => 'https://pictures.example/card.png', 'link_preview_site_name' => 'News'], 'published', 'pier.md', $owner);
        $token = bin2hex(random_bytes(32));
        bms_password_recovery_store_token($owner, $token);
        bts_out($token);
        PHP);
    $jars = ['a visitor' => [], 'the owner' => bts_login($site), 'a commenter' => bts_login($site, 'reader')];
    $images = static function (array $answer): string {
        return preg_match('/(?:^|;)\s*img-src ([^;]*)/', bts_header($answer, 'Content-Security-Policy'), $match) === 1 ? trim($match[1]) : '';
    };
    $rest = static fn(array $answer): string => (string)preg_replace('/img-src [^;]*;/', '', bts_header($answer, 'Content-Security-Policy'));
    $home = bts_request($site, '/', $jars['a visitor']);
    $accountPages = ['/account.php', '/account.php?action=forgot', '/account.php?action=reset&token=' . $token, '/account.php?action=reset&token=none', '/account.php?action=verify&token=none', '/account.php?section=profile', '/index.php?__bonumark_route=account'];
    foreach ($jars as $who => $jar) {
        $seen = [];
        foreach ($accountPages as $path) {
            $answer = bts_request($site, $path, $jar);
            $seen[$path] = [$answer['status'], $images($answer), $rest($answer) === $rest($home)];
        }
        bts_check_same($seen, array_fill_keys($accountPages, [200, "'self' data: blob:", true]), 'The account page, for ' . $who . ', takes images from its own site alone, and the rest of its policy is every page\'s:');
        $seen = [];
        foreach (['/', '/stream/pier/', '/search/?q=pier', '/profile/owner', '/none/'] as $path) {
            $seen[$path] = $images(bts_request($site, $path, $jar));
        }
        bts_check_same(array_values(array_unique($seen)), ["'self' data: blob: https: http:"], 'Home, a post, search, a Profile and a page that isn\'t there, for ' . $who . ', take them from any site:');
    }
    $answer = bts_request($site, '/account.php', $jars['a visitor'], ['action' => 'login', 'username' => 'owner', 'password' => 'not the password', 'csrf_token' => bts_token(bts_request($site, '/account.php', $jars['a visitor'])['body'])]);
    bts_check($answer['status'] === 200 && $images($answer) === "'self' data: blob:", 'So does the page a refused sign-in is answered with (HTTP ' . $answer['status'] . ', ' . $images($answer) . ')');
    $posts = '`' . bts_site($site)['prefix'] . 'posts`';
    bts_pdo()->exec('RENAME TABLE ' . $posts . ' TO `' . bts_site($site)['prefix'] . 'posts_away`');
    try {
        $answer = bts_request($site, '/account.php', $jars['the owner']);
        bts_check($answer['status'] === 503 && $images($answer) === "'self' data: blob:", 'And the notice in its place when it can\'t be shown (HTTP ' . $answer['status'] . ', ' . $images($answer) . ')');
    } finally {
        bts_pdo()->exec('RENAME TABLE `' . bts_site($site)['prefix'] . 'posts_away` TO ' . $posts);
    }

    if (!bts_node_module('playwright-core')) {
        bts_skip('What Chrome loads: Node.js can\'t load playwright-core (set NODE_PATH)');
        return;
    }
    $report = sys_get_temp_dir() . '/bms-public-images-' . bin2hex(random_bytes(4));
    mkdir($report, 0700, true);
    $visits = [];
    foreach (['a visitor' => [$accountPages[0], $accountPages[1], $accountPages[2]], 'the owner' => [$accountPages[0], $accountPages[5]], 'a commenter' => [$accountPages[0], $accountPages[5]]] as $who => $paths) {
        foreach ([...$paths, '/', '/stream/pier/'] as $path) {
            $visits[] = ['who' => $who, 'path' => $path, 'cookies' => $jars[$who]];
        }
    }
    file_put_contents($report . '/visits.json', json_encode($visits));
    $status = bts_command(['node', __DIR__ . '/public-drawing-browser-test.cjs', bts_site($site)['base'], $report, $report . '/visits.json'], $report . '/browser.log')['status'];
    $result = json_decode((string)@file_get_contents($report . '/results.json'), true) ?: [];
    bts_check($status === 0 && ($result['errors'] ?? null) === [] && count($result['visits'] ?? []) === count($visits), 'Chrome opened each page' . (($result['errors'] ?? []) === [] ? '' : ': ' . implode(' | ', $result['errors'])));
    foreach ((array)($result['visits'] ?? []) as $visit) {
        $what = explode('&token=', $visit['path'])[0] . ' for ' . $visit['who'];
        if (str_starts_with($visit['path'], '/account.php')) {
            bts_check($visit['asked'] === [] && $visit['cursor'] === 'help', 'Chrome asks no other site for an image on ' . $what . ', and the theme\'s stylesheet applies (' . bts_show([$visit['asked'], $visit['cursor']]) . ')');
        } else {
            bts_check(array_diff(['/card.png', '/page.png', '/pier.png'], $visit['asked']) === [] && $visit['shown'] === ['card.png', 'pier.png'], 'The post\'s image and its link card\'s show on ' . $what . ' (' . bts_show([$visit['asked'], $visit['shown']]) . ')');
        }
    }
    bts_remove_tree($report);
    bts_site_stop($site);
});

bts_finish('Public drawing test');
