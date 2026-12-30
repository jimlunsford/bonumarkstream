<?php
/**
 * Theme CSS runtime test (Work 58, Work 62C): dead rules and layout.
 *
 * Dead rules. A rule of the bundled theme's stylesheet is provably dead when
 * all three hold:
 *
 * - no markup can match it: no class, id or attribute it needs appears in the
 *   runtime PHP, JavaScript or JSON (scripts/fixtures/theme-css.php, with the
 *   analyzer of scripts/fixtures/admin-css.php, where a name built at
 *   runtime from a known prefix or suffix counts as present);
 * - Chrome's CSS coverage never sees it match on any public page, at
 *   1440 x 900 and 390 x 844, with the menus, composer panels, quick edit and
 *   forms open, and with every hover, focus and active state of the theme's
 *   rules forced on (scripts/public-tour-browser.cjs);
 * - nothing uses a custom property it defines.
 *
 * The test tours the public pages of disposable installs in Chrome, in each
 * configuration of scripts/fixtures/public-tour.php: comments open, comments
 * closed, Following with ActivityPub on, and Midnight Ledger's theme
 * settings. It checks that no rule of Midnight Ledger's stylesheet is
 * provably dead, and that Chrome never matched a rule the static scan finds
 * unmatched, which would make the scan unsound.
 *
 * Layout. A dead-rule check passes when a rule is deleted, so the test also
 * checks what the layout rules produce. It starts one more install of the
 * comments-open configuration and adds what the checks measure: a cover on
 * the owner's Profile, four photos on the commenter's Profile, a Featured
 * title that is one long word, a Stream Post with a link preview, two short
 * notes above it, and a code-free theme without a stylesheet. Chrome opens
 * its pages at 1440 x 900, 600 x 900 and 390 x 844 and records computed
 * styles and boxes (scripts/layout-probe-browser.cjs). With Midnight Ledger
 * active the test checks the masthead and page widths, a short page's shell,
 * the Profile's cover, identity panel, grid, Featured items and photo
 * columns, the Profile editor's photo rows, checkbox lines and About field,
 * the checkbox lines of the account page's sign-in form, a
 * Stream Post's type, comment field and link preview on small screens, Home's
 * spacing, the post options menu, pinned posts, and a Stream Post's photo
 * gallery and the classes core's markup gives it. With the theme without a
 * stylesheet active it checks what core's stylesheet (assets/style.css)
 * produces alone: the post options menu, pinned posts and the photo gallery.
 * With both it checks the picture elements that hold a Profile's cover and
 * photos, which a Profile has only where PHP's GD writes WebP; elsewhere
 * those checks are skipped. Each expected size follows from the rule that
 * sets it, such as 860px from width: min(100%, 860px) at 1440 pixels, or a
 * 56px overlap from margin-top: -3.5rem.
 *
 * BMS_THEME_CSS_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. BMS_THEME_CSS_REPORT
 * optionally names a directory to keep the browser logs and results.
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/public-tour.php';
require __DIR__ . '/fixtures/theme-css.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_THEME_CSS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_THEME_CSS_REPORT') !== '';
$report = rtrim($keepReport ? (string)getenv('BMS_THEME_CSS_REPORT') : sys_get_temp_dir() . '/bms-theme-css-' . bin2hex(random_bytes(4)), '/');
@mkdir($report, 0700, true);

if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
    bts_finish('Theme CSS runtime test');
}

$results = bpt_tour_all($source, $report, ['coverage' => true]);
foreach ($results as $configuration => $result) {
    bts_check(is_array($result) && $result['missing'] === [], 'Chrome toured the ' . $configuration . ' configuration'
        . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing'])) . ')' : ''));
}
$stylesheets = btc_theme_stylesheets($source);
bts_check($stylesheets !== [], 'Midnight Ledger declares its stylesheets (' . implode(', ', $stylesheets) . ')');
foreach ($stylesheets as $file) {
    $findings = btc_runtime_findings($source, $file, $results);
    bts_check($findings['states'] > 100 && $findings['covered'] > 0, 'The tour recorded every public state and the rules of ' . $file . ' it matched ('
        . $findings['states'] . ' states, ' . $findings['covered'] . ' rules matched)');
    $unsound = $findings['unsound'];
    $dead = $findings['dead'];
    file_put_contents($report . '/dead.txt', implode("\n", $dead) . "\n", FILE_APPEND);
    bts_check($unsound === [], 'Chrome never matched a rule of ' . $file . ' that the static scan finds no markup for (' . count($unsound) . ($unsound === [] ? '' : ': ' . implode('; ', array_slice($unsound, 0, 5))) . ')');
    bts_check($dead === [], 'No rule of ' . $file . ' is provably dead (' . count($dead) . ($dead === [] ? '' : ', such as ' . implode('; ', array_slice($dead, 0, 8))) . ')');
}

/**
 * Add what the layout checks measure to a site of the comments-open
 * configuration: a cover on the owner's Profile, four photos on the
 * commenter's Profile, a Featured title that is one long word, a Stream Post
 * with a link preview, two short notes above it, and a code-free theme
 * without a stylesheet ('bare', installed but not active). Returns the
 * owner's and the commenter's session cookies.
 */
function theme_layout_seed(string $site): array
{
    $root = bts_site($site)['root'];
    $ids = bts_run($site, 'bts_out(["owner" => (int)$pdo->query("SELECT id FROM `" . $prefix . "users` WHERE username = \'owner\'")->fetchColumn(), "robin" => (int)$pdo->query("SELECT id FROM `" . $prefix . "users` WHERE username = \'robin\'")->fetchColumn()]);');
    // Profiles show covers and photos from their own folders.
    bpt_image($root . '/media/profile-covers/' . $ids['owner'] . '/layout-cover.png', 1200, 360, [24, 40, 56], [190, 140, 90]);
    foreach ([1, 2, 3, 4] as $n) {
        bpt_image($root . '/media/profile-photos/' . $ids['robin'] . '/layout-photo-' . $n . '.png', 600, 450, [20 * $n, 40, 60], [200, 200 - 20 * $n, 180]);
    }
    bts_run($site, <<<'PHP'
        $profile = $pdo->prepare('UPDATE `' . $prefix . 'user_profiles` SET profile_photos_json = ? WHERE user_id = ?');
        $photos = [];
        foreach ([1, 2, 3, 4] as $n) {
            $photos[] = ['path' => 'media/profile-photos/' . $arguments['robin'] . '/layout-photo-' . $n . '.png', 'alt' => 'Photo ' . $n, 'caption' => ''];
        }
        $profile->execute([json_encode($photos), $arguments['robin']]);
        $pdo->prepare('UPDATE `' . $prefix . 'user_profiles` SET cover_image_path = ? WHERE user_id = ?')->execute(['media/profile-covers/' . $arguments['owner'] . '/layout-cover.png', $arguments['owner']]);
        $featured = json_decode((string)$pdo->query('SELECT featured_items_json FROM `' . $prefix . 'user_profiles` WHERE user_id = ' . (int)$arguments['owner'])->fetchColumn(), true);
        $featured[2]['title'] = str_repeat('Desertlight', 12);
        $pdo->prepare('UPDATE `' . $prefix . 'user_profiles` SET featured_items_json = ? WHERE user_id = ?')->execute([json_encode($featured), $arguments['owner']]);
        bms_upsert_database_content(['slug' => 'link-note', 'title' => 'A link worth reading', 'description' => '', 'date' => '2026-01-13', 'stream_created_at' => '2026-01-13 09:00:00', 'body' => 'An article about desert light.',
            'link_preview_url' => 'https://example.com/desert-light', 'link_preview_title' => 'Desert light', 'link_preview_description' => 'How the light changes.',
            'link_preview_image' => bms_site_url('media/2026/01/tour-desert.png'), 'link_preview_site_name' => 'Example'], 'published', 'link-note.md', (int)$arguments['owner']);
        // Short notes first in the Stream: a short card, so that an open menu reaches the next card's.
        foreach ([['note-a', 'A short note to open first.', '2026-01-15'], ['note-b', 'Another short note just below it.', '2026-01-14']] as [$slug, $body, $date]) {
            bms_upsert_database_content(['slug' => $slug, 'title' => '', 'description' => '', 'date' => $date, 'stream_created_at' => $date . ' 09:00:00', 'body' => $body], 'published', $slug . '.md', (int)$arguments['owner']);
        }
        // Stream Posts take their times from their dates, as the tour's do.
        $pdo->exec('UPDATE `' . $prefix . "posts` SET created_at = CONCAT(date_published, ' 09:00:00'), updated_at = CONCAT(date_published, ' 10:00:00'), published_at = CONCAT(date_published, ' 09:00:00') WHERE post_type = 'stream'");
        bms_stream_sort_keys_refresh_all();
        PHP, $ids);
    @mkdir($root . '/_bonumark_stream/themes/bare', 0775, true);
    file_put_contents($root . '/_bonumark_stream/themes/bare/theme.json', json_encode(['name' => 'Bare', 'slug' => 'bare', 'version' => '1.0.0', 'author' => 'Bonumark',
        'description' => 'A code-free theme without a stylesheet: pages show core\'s fallback presentation.'], JSON_PRETTY_PRINT));
    return ['owner' => bts_login($site), 'commenter' => bts_login($site, 'robin', BPT_COMMENTER_PASSWORD, ['path' => '/account.php'])];
}

/**
 * Open $pages of $site in Chrome (scripts/layout-probe-browser.cjs), check
 * that every page loaded and every action ran, and return what Chrome
 * measured. Keeps the pages, the log and the results in $report.
 */
function theme_layout_measure(string $site, array $pages, string $report, string $name, string $what): array
{
    $pagesFile = $report . '/layout-' . $name . '-pages.json';
    file_put_contents($pagesFile, json_encode($pages, JSON_UNESCAPED_SLASHES));
    $log = $report . '/layout-' . $name . '.log';
    $out = $report . '/layout-' . $name;
    $status = bts_command(['node', __DIR__ . '/layout-probe-browser.cjs', bts_site($site)['base'], $out, $pagesFile], $log, 600)['status'];
    @copy($out . '/layout-results.json', $report . '/layout-' . $name . '.json');
    $results = json_decode((string)@file_get_contents($out . '/layout-results.json'), true);
    $results = is_array($results) ? $results : [];
    $problems = [];
    foreach ($pages as $page) {
        $measured = $results['pages'][$page['name']] ?? null;
        if (!is_array($measured) || ($measured['status'] ?? 0) !== 200 || ($measured['actionErrors'] ?? []) !== []) {
            $problems[] = $page['name'] . ' ' . bts_show(is_array($measured) ? [$measured['status'] ?? null, $measured['actionErrors'] ?? null] : 'not measured');
        }
    }
    $problems = array_merge($problems, array_map('strval', (array)($results['errors'] ?? [])));
    bts_check($status === 0 && $problems === [], 'Chrome measured ' . count($pages) . ' pages ' . $what . ($problems === [] ? '' : ' (not: ' . implode('; ', array_slice($problems, 0, 5)) . ')'));
    if ($status !== 0) {
        fwrite(STDOUT, substr((string)@file_get_contents($log), -4000));
    }
    return $results;
}

/**
 * The pages the layout checks open: with Midnight Ledger active ('midnight')
 * or with the theme that has no stylesheet ('core').
 */
function theme_layout_pages(string $theme, array $owner, array $commenter): array
{
    $desktop = ['width' => 1440, 'height' => 900];
    $tablet = ['width' => 600, 'height' => 900];
    $phone = ['width' => 390, 'height' => 844];
    $probe = static fn(string $selector, array $properties = [], array $options = []): array => ['selector' => $selector, 'properties' => $properties] + $options;
    // The first card of the Stream that is not pinned, its menu, and the card after it.
    $card = '.stream-feed > .stream-card';
    $next = '.stream-feed > .stream-card + .stream-card';
    $menuProbes = [
        'card' => $probe($card, ['z-index', 'overflow']),
        'menu' => $probe($card . ' [data-stream-actions-menu]', ['position', 'z-index', 'display']),
        'toggle' => $probe($card . ' [data-stream-actions-menu] > summary'),
        'popover' => $probe($card . ' .stream-post-actions-popover', ['position', 'z-index', 'min-width', 'border-top-left-radius', 'background-color'], ['at' => $next . ' [data-stream-actions-menu] > summary']),
        'items' => $probe('[data-stream-actions-menu][open] .stream-post-action-item', ['justify-content'], ['each' => true, 'textBox' => true]),
        'lastItem' => $probe('[data-stream-actions-menu][open] .stream-post-actions-popover > :last-child .stream-post-action-item'),
        'linkItems' => $probe('[data-stream-actions-menu][open] a.stream-post-action-item'),
        'buttonItems' => $probe('[data-stream-actions-menu][open] button.stream-post-action-item'),
        'nextMenu' => $probe($next . ' [data-stream-actions-menu]', ['z-index']),
        'nextToggle' => $probe($next . ' [data-stream-actions-menu] > summary'),
        'pinned' => $probe('.stream-pinned-posts', ['display', 'row-gap', 'margin-bottom']),
    ];
    $sheets = [
        'coreSheet' => $probe('link[rel="stylesheet"][href*="/assets/style.css"]'),
        'themeSheet' => $probe('link[rel="stylesheet"][href*="/assets/themes/"]', [], ['attributes' => ['href']]),
    ];
    $menuActions = [['click' => $card . ' [data-stream-actions-menu] > summary'], ['wait' => $card . ' .stream-post-actions-popover'], ['reveal' => $card . ' .stream-post-actions-popover']];
    $galleryProbes = [
        'gallery' => $probe('.stream-single-card .stream-media-gallery', ['grid-template-columns', 'column-gap', 'row-gap', 'border-top-width', 'border-top-left-radius']),
        'tiles' => $probe('.stream-single-card .stream-media-gallery > .stream-media-gallery-item', [], ['each' => true]),
        'first' => $probe('.stream-single-card .stream-media-gallery > .stream-media-gallery-item:nth-child(1)'),
        'second' => $probe('.stream-single-card .stream-media-gallery > .stream-media-gallery-item:nth-child(2)'),
        'third' => $probe('.stream-single-card .stream-media-gallery > .stream-media-gallery-item:nth-child(3)'),
        'images' => $probe('.stream-single-card .stream-media-gallery-image', ['object-fit'], ['each' => true]),
    ];
    // A Profile's cover and photos sit in picture elements when they have WebP
    // candidates; each picture's frame is the cover panel or the photo's link.
    $frame = ['border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left'];
    $pictures = [
        'coverFrames' => $probe('.profile-cover-panel', $frame, ['each' => true]),
        'coverPictures' => $probe('.profile-cover-panel > picture', ['display'], ['each' => true]),
        'photoFrames' => $probe('.profile-photo-link', $frame, ['each' => true]),
        'photoPictures' => $probe('.profile-photo-link > picture', ['display'], ['each' => true]),
    ];
    if ($theme === 'core') {
        return [
            ['name' => 'menu@desktop', 'url' => '/', 'cookies' => $owner, 'actions' => $menuActions, 'probes' => $menuProbes + $sheets] + $desktop,
            ['name' => 'menu@phone', 'url' => '/', 'cookies' => $owner, 'actions' => $menuActions, 'probes' => $menuProbes] + $phone,
            ['name' => 'gallery@desktop', 'url' => '/stream/harbor-walk/', 'probes' => $galleryProbes] + $desktop,
            ['name' => 'profile@desktop', 'url' => '/profile/owner/', 'probes' => $pictures] + $desktop,
        ];
    }

    $header = [
        'header' => $probe('.ledger-header'),
        'column' => $probe('.ledger-home-shell, .ledger-single-shell, .ledger-archive-shell, .ledger-search-shell'),
        'bar' => $probe('.bms-layout-group-midnight-site-header-bar', ['display', 'grid-template-columns', 'column-gap']),
    ];
    $profile = [
        'shell' => $probe('.profile-layout-shell'),
        'layout' => $probe('.bms-layout-profile', ['row-gap']),
        'cover' => $probe('.bms-layout-profile > [data-bms-component="profile.cover"]', ['display']),
        'coverPanel' => $probe('[data-bms-component="profile.cover"] .profile-cover-panel'),
        'coverImage' => $probe('.profile-cover-panel .profile-cover-image', ['object-fit', 'object-position']),
        'hero' => $probe('.bms-layout-group-midnight-profile-hero', ['display', 'grid-template-columns', 'position', 'z-index', 'margin-top']),
        'content' => $probe('.bms-layout-group-midnight-profile-content', ['display', 'grid-template-areas', 'row-gap', 'column-gap']),
        'about' => $probe('.bms-layout-group-midnight-profile-content > [data-bms-component="profile.about"]'),
        'rail' => $probe('.bms-layout-group-midnight-profile-content > .bms-layout-group-midnight-profile-rail'),
        'featured' => $probe('.bms-layout-group-midnight-profile-content > [data-bms-component="profile.featured"]'),
        'photos' => $probe('.bms-layout-group-midnight-profile-content > [data-bms-component="profile.photos"]'),
        'featuredList' => $probe('.profile-featured-list', ['grid-template-columns']),
        'featuredItems' => $probe('.profile-featured-item', [], ['each' => true]),
        'firstTitle' => $probe('.profile-featured-item:first-child .profile-featured-title'),
        'longTitle' => $probe('.profile-featured-item:last-child .profile-featured-title'),
        'gallery' => $probe('[data-bms-component="profile.photos"] .profile-photo-gallery', ['grid-template-columns', 'column-gap', 'row-gap']),
        'photoLink' => $probe('[data-bms-component="profile.photos"] .profile-photo-link', ['border-top-left-radius']),
    ] + $pictures;
    $commenterPost = [
        'content' => $probe('.ledger-single-shell .stream-single-card .stream-card-content', ['font-size', 'line-height']),
        'field' => $probe('.comment-form textarea', ['height', 'min-height']),
    ];
    $link = [
        'preview' => $probe('.stream-link-preview:not(.no-image)', ['grid-template-columns']),
        'image' => $probe('.stream-link-preview:not(.no-image) .stream-link-preview-image', ['min-height']),
    ];
    $editor = [
        'row' => $probe('.profile-photo-edit-row.has-preview', ['display', 'grid-template-columns', 'column-gap', 'padding-top']),
        'preview' => $probe('.profile-photo-edit-row.has-preview .profile-photo-editor-preview img'),
        'fields' => $probe('.profile-photo-edit-row.has-preview .profile-photo-edit-fields'),
    ];
    // The editor's checkbox lines, found by their fields rather than their
    // classes: the three optional details of Profile settings, and the
    // controls that remove the cover and the profile picture. Then the About
    // field. The sign-in form has two such lines (Work 93).
    $checkboxLines = static function (string $group, array $names) use ($probe): array {
        $lines = static fn(string $part): string => implode(', ', array_map(static fn(string $name): string => 'label:has(> input[name="' . $name . '"])' . $part, $names));
        return [
            $group => $probe($lines(''), ['display', 'align-items', 'column-gap', 'padding-left', 'padding-right', 'border-left-width', 'border-right-width'], ['each' => true]),
            $group . 'Boxes' => $probe($lines(' > input'), ['width', 'height', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left'], ['each' => true]),
            $group . 'Text' => $probe($lines(' > span'), [], ['each' => true]),
        ];
    };
    $fields = $checkboxLines('settings', ['show_post_count', 'show_comment_count', 'show_member_since']) + $checkboxLines('removals', ['remove_cover_image', 'remove_avatar']);
    $signIn = $checkboxLines('signIn', ['remember_me', 'sign_out_others']);
    $fields['aboutField'] = $probe('textarea[name="about_markdown"]', ['min-height']);
    $pages = [];
    foreach (['home' => '/', 'archive' => '/stream/', 'post' => '/stream/harbor-walk/', 'search' => '/search/?q=harbor', 'profile' => '/profile/owner/'] as $name => $url) {
        $probes = $header;
        if ($name === 'home') {
            $probes += $sheets + ['timeline' => $probe('.bms-layout-group-midnight-home-timeline', ['display', 'row-gap']), 'cardMain' => $probe('.bms-layout-group-midnight-stream-card-main', ['display', 'row-gap'])];
        } elseif ($name === 'post') {
            $probes += $galleryProbes;
        } elseif ($name === 'profile') {
            $probes += $profile;
        }
        $pages[] = ['name' => $name . '@desktop', 'url' => $url, 'probes' => $probes] + $desktop;
    }
    $pages[] = ['name' => 'profile@phone', 'url' => '/profile/owner/', 'probes' => $profile] + $phone;
    $pages[] = ['name' => 'robin@desktop', 'url' => '/profile/robin/', 'probes' => $profile] + $desktop;
    $pages[] = ['name' => 'robin@phone', 'url' => '/profile/robin/', 'probes' => $profile] + $phone;
    $pages[] = ['name' => 'short@desktop', 'url' => '/search/', 'probes' => [
        'wrapper' => $probe('.stream-site-wrapper', ['align-items', 'padding-top', 'padding-bottom']),
        'shell' => $probe('.stream-site-shell'),
        'header' => $probe('.stream-site-shell > .site-header'),
        'footer' => $probe('.stream-site-shell > .site-footer'),
    ]] + $desktop;
    // The conversation, with its comment form, mounts after the page loads.
    $comments = [['wait' => '.comment-form textarea']];
    $pages[] = ['name' => 'post@phone', 'url' => '/stream/harbor-walk/', 'cookies' => $commenter, 'actions' => $comments, 'probes' => $commenterPost + $header] + $phone;
    $pages[] = ['name' => 'post@tablet', 'url' => '/stream/harbor-walk/', 'cookies' => $commenter, 'actions' => $comments, 'probes' => $commenterPost + $header] + $tablet;
    foreach (['phone' => $phone, 'tablet' => $tablet] as $size => $viewport) {
        $pages[] = ['name' => 'link@' . $size, 'url' => '/stream/link-note/', 'probes' => $link] + $viewport;
    }
    $pages[] = ['name' => 'owner-home@desktop', 'url' => '/', 'cookies' => $owner, 'actions' => $menuActions, 'probes' => $menuProbes + [
        'publish' => $probe('.bms-layout-group-midnight-home-publish', ['display', 'row-gap']),
        'timeline' => $probe('.bms-layout-group-midnight-home-timeline', ['display', 'row-gap']),
    ]] + $desktop;
    $pages[] = ['name' => 'owner-home@phone', 'url' => '/', 'cookies' => $owner, 'actions' => $menuActions, 'probes' => $menuProbes + [
        'timeline' => $probe('.bms-layout-group-midnight-home-timeline', ['display', 'row-gap']),
    ]] + $phone;
    $pages[] = ['name' => 'editor@desktop', 'url' => '/account/?section=profile', 'cookies' => $owner, 'probes' => $editor + $fields] + $desktop;
    $pages[] = ['name' => 'editor@phone', 'url' => '/account/?section=profile', 'cookies' => $owner, 'probes' => $editor] + $phone;
    $pages[] = ['name' => 'sign-in@desktop', 'url' => '/account/', 'probes' => $signIn] + $desktop;
    $pages[] = ['name' => 'sign-in@phone', 'url' => '/account/', 'probes' => $signIn] + $phone;
    return $pages;
}

/** A probe's measurement on a page of the layout results, or null. */
function theme_layout_value(array $results, string $page, string $probe): ?array
{
    $value = $results['pages'][$page]['values'][$probe] ?? null;
    return is_array($value) ? $value : null;
}

/** An edge or size of a probe's box ('left', 'top', 'right', 'bottom', 'width', 'height'); NAN when it was not measured. */
function theme_layout_box(?array $value, string $edge): float
{
    return is_numeric($value['box'][$edge] ?? null) ? (float)$value['box'][$edge] : NAN;
}

/** A computed length in pixels, such as '16px'; NAN for anything else. */
function theme_layout_px(?array $value, string $property): float
{
    $raw = (string)($value['values'][$property] ?? '');
    return preg_match('/^-?[0-9.]+px$/D', $raw) === 1 ? (float)$raw : NAN;
}

/** The track sizes of a computed grid-template-columns, in pixels. */
function theme_layout_tracks(?array $value): array
{
    $raw = trim((string)($value['values']['grid-template-columns'] ?? ''));
    return $raw === '' ? [] : array_map(static fn(string $track): float => preg_match('/^[0-9.]+px$/D', $track) === 1 ? (float)$track : NAN, preg_split('/\s+/', $raw));
}

/** Whether a measured length is $expected, within $tolerance pixels. */
function theme_layout_near(float $actual, float $expected, float $tolerance = 0.5): bool
{
    return abs($actual - $expected) <= $tolerance;
}

/** Numbers for a label: 860.0 reads 860, 23.2576 reads 23.26. */
function theme_layout_show(float ...$numbers): string
{
    return implode(', ', array_map(static fn(float $number): string => is_nan($number) ? 'none' : (string)round($number, 2), $numbers));
}

/** Whether a computed align-items or justify-content value is flex-start, which Chrome 158 reads as flow-start. */
function theme_layout_starts(?array $value, string $property): bool
{
    return in_array((string)($value['values'][$property] ?? ''), ['flex-start', 'flow-start'], true);
}

/** A computed color as [red, green, blue], from rgb() or rgba(); [] for anything else. */
function theme_layout_rgb(?array $value, string $property): array
{
    $raw = (string)($value['values'][$property] ?? '');
    return preg_match('/^rgba?\(([0-9.]+),\s*([0-9.]+),\s*([0-9.]+)/', $raw, $match) === 1 ? [(float)$match[1], (float)$match[2], (float)$match[3]] : [];
}

/**
 * The open post options menu of the first Stream card that is not pinned:
 * it opens below its toggle, flush with the toggle's right edge, as tall as
 * its actions; the labels of its actions, buttons and a link, share a left
 * edge, inside the action's left padding; it covers the next card's menu
 * toggle, which lies under it; and it is stacked above closed menus. Shared
 * by Midnight Ledger and core's stylesheet; $display is the menu's computed
 * display.
 */
function theme_layout_check_menu(array $results, string $page, string $where, float $labelInset, string $display): void
{
    $toggle = theme_layout_value($results, $page, 'toggle');
    $popover = theme_layout_value($results, $page, 'popover');
    $items = (array)(theme_layout_value($results, $page, 'items')['items'] ?? []);
    $itemsHeight = array_sum(array_map(static fn(array $item): float => (float)($item['box']['height'] ?? 0), $items));
    $below = theme_layout_box($popover, 'top') - theme_layout_box($toggle, 'bottom');
    bts_check(theme_layout_near($below, 7.2) && theme_layout_near(theme_layout_box($popover, 'right'), theme_layout_box($toggle, 'right')),
        $where . ' an open post options menu opens 0.45rem (7.2px) below its toggle, flush with its right edge (read ' . theme_layout_show($below) . 'px below, right edges ' . theme_layout_show(theme_layout_box($popover, 'right'), theme_layout_box($toggle, 'right')) . ')');
    bts_check(count($items) === 4 && theme_layout_near(theme_layout_box($popover, 'height'), $itemsHeight + 2, 1),
        $where . ' an open post options menu is as tall as its four actions and its border (read ' . count($items) . ' actions, height ' . theme_layout_show(theme_layout_box($popover, 'height'), $itemsHeight + 2) . ')');
    $insets = array_map(static fn(array $item): float => (float)($item['textBox']['left'] ?? NAN) - (float)($item['box']['left'] ?? NAN), $items);
    $lefts = array_map(static fn(array $item): float => (float)($item['textBox']['left'] ?? NAN), $items);
    $links = (int)(theme_layout_value($results, $page, 'linkItems')['count'] ?? 0);
    $buttons = (int)(theme_layout_value($results, $page, 'buttonItems')['count'] ?? 0);
    bts_check($links > 0 && $buttons > 0 && $links + $buttons === count($items) && max($lefts) - min($lefts) <= 0.5 && theme_layout_near(min($insets), $labelInset) && theme_layout_near(max($insets), $labelInset),
        $where . ' the labels of the menu\'s button and link actions share one left edge, ' . theme_layout_show($labelInset) . 'px inside each action (read ' . $links . ' link, ' . $buttons . ' buttons, insets ' . theme_layout_show(...$insets) . ')');
    $nextToggle = theme_layout_value($results, $page, 'nextToggle');
    $centerX = (theme_layout_box($nextToggle, 'left') + theme_layout_box($nextToggle, 'right')) / 2;
    $centerY = (theme_layout_box($nextToggle, 'top') + theme_layout_box($nextToggle, 'bottom')) / 2;
    $covers = $centerX > theme_layout_box($popover, 'left') && $centerX < theme_layout_box($popover, 'right') && $centerY > theme_layout_box($popover, 'top') && $centerY < theme_layout_box($popover, 'bottom');
    bts_check($covers && ($popover['onTopAt'] ?? null) === true, $where . ' the open menu stays on top of the next card\'s menu toggle that lies under it (toggle center inside the menu: '
        . ($covers ? 'yes' : 'no') . ', topmost there: ' . (($popover['onTopAt'] ?? null) === true ? 'the menu' : 'something else') . ')');
    $menu = theme_layout_value($results, $page, 'menu');
    $nextMenu = theme_layout_value($results, $page, 'nextMenu');
    bts_check(($menu['values']['position'] ?? '') === 'relative' && ($menu['values']['display'] ?? '') === $display && ($menu['values']['z-index'] ?? '') === '31' && ($nextMenu['values']['z-index'] ?? '') === '1'
        && ($popover['values']['position'] ?? '') === 'absolute' && ($popover['values']['z-index'] ?? '') === '30',
        $where . ' a post options menu (display: ' . $display . ') is stacked at z-index 31 while open, over closed menus at 1, with its popover positioned at 30 (read ' . bts_show([$menu['values'] ?? null, $nextMenu['values']['z-index'] ?? null, $popover['values']['position'] ?? null, $popover['values']['z-index'] ?? null]) . ')');
}

/** Midnight Ledger's layout, measured with it active. */
function theme_layout_check_midnight(array $results): void
{
    $at = static fn(string $page, string $probe): ?array => theme_layout_value($results, $page, $probe);
    $box = static fn(string $page, string $probe, string $edge): float => theme_layout_box(theme_layout_value($results, $page, $probe), $edge);

    // Canvas Alignment: the masthead of a reading page is 860px wide, a Profile's 1040px.
    $read = [];
    $centered = true;
    foreach (['home', 'archive', 'post', 'search'] as $name) {
        $read[] = $box($name . '@desktop', 'header', 'width');
        $centered = $centered && theme_layout_near($box($name . '@desktop', 'header', 'width'), 860) && theme_layout_near($box($name . '@desktop', 'header', 'left'), 290)
            && theme_layout_near($box($name . '@desktop', 'column', 'width'), 860) && theme_layout_near($box($name . '@desktop', 'column', 'left'), 290);
    }
    bts_check($centered, 'At 1440 x 900 the masthead of Home, the Stream archive, a Stream Post and Search is 860px wide and centered over the page\'s column of the same width (read ' . theme_layout_show(...$read) . ')');
    bts_check(theme_layout_near($box('profile@desktop', 'header', 'width'), 1040) && theme_layout_near($box('profile@desktop', 'header', 'left'), 200)
        && theme_layout_near($box('profile@desktop', 'shell', 'left'), 200) && theme_layout_near($box('profile@desktop', 'shell', 'width'), 1040),
        'At 1440 x 900 the masthead of a Profile is 1040px wide and centered, over a Profile of the same width (read ' . theme_layout_show($box('profile@desktop', 'header', 'width'), $box('profile@desktop', 'shell', 'width')) . ')');

    // The masthead bar: the site's name and a menu button, 1rem apart; 0.55rem from 360px to 760px.
    $bar = $at('home@desktop', 'bar');
    $tracks = theme_layout_tracks($bar);
    bts_check(($bar['values']['display'] ?? '') === 'grid' && count($tracks) === 2 && theme_layout_px($bar, 'column-gap') === 16.0
        && theme_layout_near(array_sum($tracks) + 16, theme_layout_box($bar, 'width'), 1),
        'At 1440 x 900 the masthead bar is a grid of the site name, which takes the rest of the row, and the menu button, 16px apart (read ' . bts_show($bar['values'] ?? null) . ')');
    $gaps = [theme_layout_px($at('post@phone', 'bar'), 'column-gap'), theme_layout_px($at('post@tablet', 'bar'), 'column-gap')];
    bts_check(theme_layout_near($gaps[0], 8.8, 0.01) && theme_layout_near($gaps[1], 8.8, 0.01), 'At 390 and 600 pixels wide the masthead bar keeps 0.55rem (8.8px) between the site name and the menu button (read ' . theme_layout_show(...$gaps) . ')');

    // The Profile: a full-width cover, the identity panel over its lower edge, then About and the rail, then Featured and Photos.
    foreach (['desktop' => [24.0, 56.0, 2], 'phone' => [8.0, 32.0, 1]] as $size => [$inset, $overlap, $columns]) {
        $page = 'profile@' . $size;
        $where = $size === 'desktop' ? 'At 1440 x 900' : 'At 390 x 844';
        $shell = $at($page, 'shell');
        $cover = $at($page, 'cover');
        $panel = $at($page, 'coverPanel');
        $image = $at($page, 'coverImage');
        bts_check(($cover['values']['display'] ?? '') === 'block' && theme_layout_near(theme_layout_box($cover, 'left'), theme_layout_box($shell, 'left')) && theme_layout_near(theme_layout_box($cover, 'width'), theme_layout_box($shell, 'width'))
            && theme_layout_near(theme_layout_box($panel, 'left'), theme_layout_box($shell, 'left')) && theme_layout_near(theme_layout_box($panel, 'width'), theme_layout_box($shell, 'width')),
            $where . ' the Profile cover spans the Profile\'s full width (read cover ' . theme_layout_show(theme_layout_box($cover, 'width'), theme_layout_box($panel, 'width')) . ' of ' . theme_layout_show(theme_layout_box($shell, 'width')) . ')');
        bts_check(theme_layout_near(theme_layout_box($image, 'width'), theme_layout_box($panel, 'width') - 2) && theme_layout_near(theme_layout_box($image, 'height'), theme_layout_box($panel, 'height') - 2)
            && ($image['values']['object-fit'] ?? '') === 'cover' && ($image['values']['object-position'] ?? '') === '50% 50%',
            $where . ' the Profile cover\'s image fills its panel, cropped around its center (read image ' . theme_layout_show(theme_layout_box($image, 'width'), theme_layout_box($image, 'height'))
            . ' in ' . theme_layout_show(theme_layout_box($panel, 'width'), theme_layout_box($panel, 'height')) . ', ' . bts_show($image['values'] ?? null) . ')');
        $hero = $at($page, 'hero');
        $tracks = theme_layout_tracks($hero);
        $left = theme_layout_box($hero, 'left') - theme_layout_box($shell, 'left');
        $right = theme_layout_box($shell, 'right') - theme_layout_box($hero, 'right');
        bts_check(($hero['values']['display'] ?? '') === 'grid' && count($tracks) === $columns && ($columns === 1 || theme_layout_near($tracks[0], 108)) && ($hero['values']['position'] ?? '') === 'relative' && ($hero['values']['z-index'] ?? '') === '2',
            $where . ' the Profile identity panel is a ' . ($columns === 2 ? 'grid of the 108px avatar and the identity' : 'one-column grid') . ', raised above the cover (read ' . bts_show($hero['values'] ?? null) . ')');
        bts_check(theme_layout_near($left, $inset) && theme_layout_near($right, $inset),
            $where . ' the Profile identity panel is centered ' . theme_layout_show($inset) . 'px inside the Profile\'s edges (read insets ' . theme_layout_show($left, $right) . ')');
        $overlaps = theme_layout_box($cover, 'bottom') + theme_layout_px($at($page, 'layout'), 'row-gap') - theme_layout_box($hero, 'top');
        bts_check(theme_layout_px($hero, 'margin-top') === -$overlap && theme_layout_near($overlaps, $overlap),
            $where . ' the Profile identity panel overlaps the cover by ' . theme_layout_show($overlap) . 'px (read ' . theme_layout_show($overlaps) . ')');
    }
    foreach (['desktop' => 'At 1440 x 900', 'phone' => 'At 390 x 844'] as $size => $where) {
        $hero = $at('robin@' . $size, 'hero');
        bts_check($at('robin@' . $size, 'cover') === null && $hero !== null && theme_layout_px($hero, 'margin-top') === 0.0 && theme_layout_near(theme_layout_box($hero, 'top'), $box('robin@' . $size, 'layout', 'top')),
            $where . ' a Profile without a cover keeps its identity panel in the flow at the top of the Profile (read margin-top ' . bts_show($hero['values']['margin-top'] ?? null) . ')');
    }
    $content = $at('profile@desktop', 'content');
    $gap = theme_layout_px($content, 'row-gap');
    $about = $at('profile@desktop', 'about');
    $rail = $at('profile@desktop', 'rail');
    $featured = $at('profile@desktop', 'featured');
    $photos = $at('profile@desktop', 'photos');
    bts_check(theme_layout_near(theme_layout_box($about, 'left'), theme_layout_box($content, 'left')) && theme_layout_near(theme_layout_box($rail, 'right'), theme_layout_box($content, 'right'))
        && theme_layout_near(theme_layout_box($about, 'top'), theme_layout_box($rail, 'top')) && theme_layout_near(theme_layout_box($about, 'right') + theme_layout_px($content, 'column-gap'), theme_layout_box($rail, 'left'))
        && theme_layout_box($about, 'width') > theme_layout_box($rail, 'width'),
        'At 1440 x 900 a Profile shows About and the rail side by side in its first row, About the wider (read ' . theme_layout_show(theme_layout_box($about, 'width'), theme_layout_box($rail, 'width')) . ')');
    bts_check(theme_layout_near(theme_layout_box($featured, 'left'), theme_layout_box($content, 'left')) && theme_layout_near(theme_layout_box($featured, 'right'), theme_layout_box($content, 'right'))
        && theme_layout_near(theme_layout_box($featured, 'top'), max(theme_layout_box($about, 'bottom'), theme_layout_box($rail, 'bottom')) + $gap),
        'At 1440 x 900 a Profile\'s Featured takes its full width, below the taller of About and the rail (read width ' . theme_layout_show(theme_layout_box($featured, 'width'), theme_layout_box($content, 'width'))
        . ', top ' . theme_layout_show(theme_layout_box($featured, 'top'), max(theme_layout_box($about, 'bottom'), theme_layout_box($rail, 'bottom')) + $gap) . ')');
    bts_check(theme_layout_near(theme_layout_box($photos, 'left'), theme_layout_box($content, 'left')) && theme_layout_near(theme_layout_box($photos, 'right'), theme_layout_box($content, 'right'))
        && theme_layout_near(theme_layout_box($photos, 'top'), theme_layout_box($featured, 'bottom') + $gap),
        'At 1440 x 900 a Profile\'s Photos take its full width, below Featured (read width ' . theme_layout_show(theme_layout_box($photos, 'width'), theme_layout_box($content, 'width'))
        . ', top ' . theme_layout_show(theme_layout_box($photos, 'top'), theme_layout_box($featured, 'bottom') + $gap) . ')');
    $order = [];
    $stacked = true;
    $previous = null;
    foreach (['about', 'featured', 'photos', 'rail'] as $name) {
        $part = $at('profile@phone', $name);
        $order[] = theme_layout_show(theme_layout_box($part, 'top'));
        $stacked = $stacked && theme_layout_near(theme_layout_box($part, 'width'), $box('profile@phone', 'content', 'width'))
            && ($previous === null || theme_layout_near(theme_layout_box($part, 'top'), theme_layout_box($previous, 'bottom') + theme_layout_px($at('profile@phone', 'content'), 'row-gap')));
        $previous = $part;
    }
    bts_check($stacked, 'At 390 x 844 a Profile stacks About, Featured, Photos and the rail at full width, in that order (read tops ' . implode(', ', $order) . ')');

    // Profile photos: 3 columns for three photos and 4 for four on a desktop, 2 on a phone, 0.65rem apart with 12px corners.
    foreach ([['profile@desktop', 3, 'three photos at 1440 x 900'], ['robin@desktop', 4, 'four photos at 1440 x 900'], ['profile@phone', 2, 'three photos at 390 x 844'], ['robin@phone', 2, 'four photos at 390 x 844']] as [$page, $columns, $what]) {
        $gallery = $at($page, 'gallery');
        $tracks = theme_layout_tracks($gallery);
        $track = (theme_layout_box($gallery, 'width') - ($columns - 1) * 10.4) / $columns;
        bts_check(count($tracks) === $columns && theme_layout_near(min($tracks), $track) && theme_layout_near(max($tracks), $track) && theme_layout_near(theme_layout_px($gallery, 'column-gap'), 10.4, 0.01)
            && theme_layout_near(theme_layout_px($gallery, 'row-gap'), 10.4, 0.01) && theme_layout_px($at($page, 'photoLink'), 'border-top-left-radius') === 12.0,
            'A Profile with ' . $what . ' lays them out in ' . $columns . ' equal columns 0.65rem (10.4px) apart, with 12px corners (read ' . bts_show($gallery['values'] ?? null) . ', radius ' . bts_show($at($page, 'photoLink')['values']['border-top-left-radius'] ?? null) . ')');
    }
    theme_layout_check_pictures($results, 'profile@desktop', 'At 1440 x 900 with Midnight Ledger');

    // The Profile editor's photo rows: the preview beside the fields, above them on a phone.
    $row = $at('editor@desktop', 'row');
    $tracks = theme_layout_tracks($row);
    $preview = $at('editor@desktop', 'preview');
    bts_check(($row['values']['display'] ?? '') === 'grid' && count($tracks) === 2 && theme_layout_near($tracks[0], 176) && theme_layout_near(theme_layout_px($row, 'column-gap'), 13.6, 0.01) && theme_layout_near(theme_layout_px($row, 'padding-top'), 13.6, 0.01)
        && theme_layout_near(theme_layout_box($preview, 'width'), 176) && theme_layout_near(theme_layout_box($preview, 'height'), 132) && theme_layout_near($box('editor@desktop', 'fields', 'left'), theme_layout_box($preview, 'right') + 13.6),
        'At 1440 x 900 each photo row of the Profile editor shows a 176px, 4:3 preview beside the photo\'s fields (read ' . bts_show($row['values'] ?? null) . ', preview ' . theme_layout_show(theme_layout_box($preview, 'width'), theme_layout_box($preview, 'height')) . ')');
    $row = $at('editor@phone', 'row');
    $preview = $at('editor@phone', 'preview');
    bts_check(count(theme_layout_tracks($row)) === 1 && theme_layout_near(theme_layout_box($preview, 'width'), 192) && theme_layout_near(theme_layout_box($preview, 'height'), 144)
        && $box('editor@phone', 'fields', 'top') > theme_layout_box($preview, 'bottom'),
        'At 390 x 844 each photo row of the Profile editor shows its preview, at most 12rem (192px) wide, above the photo\'s fields (read ' . bts_show($row['values']['grid-template-columns'] ?? null) . ', preview ' . theme_layout_show(theme_layout_box($preview, 'width'), theme_layout_box($preview, 'height')) . ')');

    // The Profile editor's checkbox lines (profile-toggle-line), and those of the account page's sign-in form
    // (checkbox-line): the checkbox, 18px square without margins, and its label centered on one line 0.6rem (9.6px)
    // apart, the line as wide as they are (width: fit-content). As a grid item of its group, an inline-flex line
    // computes as flex.
    foreach ([['editor@desktop', 'settings', 'profile-toggle-line', 3, 'each optional detail of the Profile editor\'s Profile settings is', 'the checkbox of each optional detail of Profile settings'],
        ['editor@desktop', 'removals', 'profile-toggle-line', 2, 'the Profile editor\'s controls that remove the cover and the profile picture are each', 'the checkbox of each control that removes the cover or the profile picture'],
        ['sign-in@desktop', 'signIn', 'checkbox-line', 2, 'Remember this device and Sign out every other device on the sign-in form are each', 'each checkbox of the sign-in form'],
        ['sign-in@phone', 'signIn', 'checkbox-line', 2, 'Remember this device and Sign out every other device on the sign-in form are each', 'each checkbox of the sign-in form']] as [$page, $group, $class, $count, $lines, $boxes]) {
        $where = str_ends_with($page, '@phone') ? 'At 390 x 844 ' : 'At 1440 x 900 ';
        $items = (array)($at($page, $group)['items'] ?? []);
        $checkboxes = (array)($at($page, $group . 'Boxes')['items'] ?? []);
        $labels = (array)($at($page, $group . 'Text')['items'] ?? []);
        $aligned = count($items) === $count && count($checkboxes) === $count && count($labels) === $count;
        $square = $aligned;
        $read = [];
        $sizes = [];
        foreach ($items as $n => $item) {
            $checkbox = $checkboxes[$n] ?? null;
            $label = $labels[$n] ?? null;
            $apart = theme_layout_box($label, 'left') - theme_layout_box($checkbox, 'right');
            $offset = (theme_layout_box($checkbox, 'top') + theme_layout_box($checkbox, 'bottom') - theme_layout_box($label, 'top') - theme_layout_box($label, 'bottom')) / 2;
            $content = theme_layout_px($item, 'padding-left') + theme_layout_px($item, 'border-left-width') + theme_layout_box($checkbox, 'width') + 9.6
                + theme_layout_box($label, 'width') + theme_layout_px($item, 'padding-right') + theme_layout_px($item, 'border-right-width');
            $aligned = $aligned && in_array($class, preg_split('/\s+/', trim((string)($item['classes'] ?? ''))), true)
                && in_array($item['values']['display'] ?? '', ['flex', 'inline-flex'], true) && ($item['values']['align-items'] ?? '') === 'center'
                && theme_layout_near(theme_layout_px($item, 'column-gap'), 9.6, 0.01) && theme_layout_near($apart, 9.6) && theme_layout_near($offset, 0) && theme_layout_near(theme_layout_box($item, 'width'), $content);
            $read[] = (string)($item['classes'] ?? '') . ': ' . (string)($item['values']['display'] ?? '') . ', ' . (string)($item['values']['align-items'] ?? '') . ', ' . theme_layout_show($apart)
                . 'px apart, ' . theme_layout_show($offset) . 'px off center, ' . theme_layout_show(theme_layout_box($item, 'width')) . 'px wide for ' . theme_layout_show($content);
            $margins = array_map(static fn(string $side): string => (string)($checkbox['values']['margin-' . $side] ?? ''), ['top', 'right', 'bottom', 'left']);
            $square = $square && ($checkbox['values']['width'] ?? '') === '18px' && ($checkbox['values']['height'] ?? '') === '18px' && $margins === ['0px', '0px', '0px', '0px']
                && theme_layout_near(theme_layout_box($checkbox, 'width'), 18) && theme_layout_near(theme_layout_box($checkbox, 'height'), 18);
            $sizes[] = theme_layout_show(theme_layout_box($checkbox, 'width'), theme_layout_box($checkbox, 'height')) . ', margin ' . implode(' ', $margins);
        }
        bts_check($aligned, $where . $lines . ' a checkbox line (' . $class . '): the checkbox and its label centered on one line 0.6rem (9.6px) apart, the line as wide as they are'
            . ($group === 'removals' ? ' with its padding and border' : '') . ' (read ' . ($read === [] ? 'none' : implode('; ', $read)) . ')');
        bts_check($square, $where . $boxes . ' is 18px square without margins (read ' . ($sizes === [] ? 'none' : implode('; ', $sizes)) . ')');
    }
    $aboutField = $at('editor@desktop', 'aboutField');
    bts_check(in_array('profile-about-textarea', preg_split('/\s+/', trim((string)($aboutField['classes'] ?? ''))), true) && ($aboutField['values']['min-height'] ?? '') === '176px' && theme_layout_box($aboutField, 'height') >= 175.5,
        'At 1440 x 900 the Profile editor\'s About field (profile-about-textarea) is at least 11rem (176px) tall (read ' . bts_show($aboutField['classes'] ?? null) . ', min-height ' . bts_show($aboutField['values']['min-height'] ?? null)
        . ', height ' . theme_layout_show(theme_layout_box($aboutField, 'height')) . ')');

    // Featured: an odd last item takes the whole row; a title that is one long word wraps inside its card.
    $list = $at('profile@desktop', 'featuredList');
    $items = (array)($at('profile@desktop', 'featuredItems')['items'] ?? []);
    $item = static fn(int $n, string $edge): float => (float)($items[$n]['box'][$edge] ?? NAN);
    bts_check(count(theme_layout_tracks($list)) === 2 && count($items) === 3 && theme_layout_near($item(0, 'top'), $item(1, 'top')) && theme_layout_near($item(0, 'left'), theme_layout_box($list, 'left'))
        && theme_layout_near($item(1, 'right'), theme_layout_box($list, 'right')) && $item(2, 'top') > $item(0, 'bottom') && theme_layout_near($item(2, 'left'), theme_layout_box($list, 'left')) && theme_layout_near($item(2, 'right'), theme_layout_box($list, 'right')),
        'At 1440 x 900 three Featured items fill two columns: the first two side by side, the third alone across both (read widths ' . theme_layout_show($item(0, 'width'), $item(1, 'width'), $item(2, 'width')) . ' of ' . theme_layout_show(theme_layout_box($list, 'width')) . ')');
    foreach (['desktop' => 'At 1440 x 900', 'phone' => 'At 390 x 844'] as $size => $where) {
        $title = $at('profile@' . $size, 'longTitle');
        $lines = theme_layout_box($title, 'height') / $box('profile@' . $size, 'firstTitle', 'height');
        $last = ((array)($at('profile@' . $size, 'featuredItems')['items'] ?? []))[2]['box']['right'] ?? NAN;
        bts_check(($title['scroll']['width'] ?? INF) <= ($title['scroll']['clientWidth'] ?? 0) && $lines >= 1.9 && theme_layout_box($title, 'right') <= (float)$last,
            $where . ' a Featured title that is one long word wraps onto two or more lines inside its card instead of overflowing it (read ' . theme_layout_show($lines) . ' lines, scroll width ' . bts_show($title['scroll']['width'] ?? null) . ' of ' . bts_show($title['scroll']['clientWidth'] ?? null) . ')');
    }

    // A short page: the site shell keeps its content's height instead of stretching to the window.
    $wrapper = $at('short@desktop', 'wrapper');
    $room = theme_layout_box($wrapper, 'height') - theme_layout_px($wrapper, 'padding-top') - theme_layout_px($wrapper, 'padding-bottom');
    bts_check(theme_layout_starts($wrapper, 'align-items') && $box('short@desktop', 'shell', 'height') < $room - 100 && theme_layout_near($box('short@desktop', 'header', 'height'), $box('home@desktop', 'header', 'height'))
        && theme_layout_near($box('short@desktop', 'footer', 'bottom'), $box('short@desktop', 'shell', 'bottom')),
        'At 1440 x 900 the site shell of the short Search page is as tall as its content, not the window, and its masthead keeps its height (read shell ' . theme_layout_show($box('short@desktop', 'shell', 'height'))
        . ' of ' . theme_layout_show($room) . ', masthead ' . theme_layout_show($box('short@desktop', 'header', 'height'), $box('home@desktop', 'header', 'height')) . ', ' . bts_show($wrapper['values']['align-items'] ?? null) . ')');

    // A Stream Post on a phone or a tablet: its text size, and the comment field's height.
    foreach (['phone' => [390, 108.0], 'tablet' => [600, 120.0]] as $size => [$width, $field]) {
        $content = $at('post@' . $size, 'content');
        $font = max(14.72, min(0.0235 * $width, 16.0));
        bts_check(theme_layout_near(theme_layout_px($content, 'font-size'), $font, 0.01) && theme_layout_near(theme_layout_px($content, 'line-height'), 1.58 * $font, 0.01),
            'At ' . $width . ' pixels wide a Stream Post\'s text is clamp(0.92rem, 2.35vw, 1rem) on 1.58 lines (read ' . bts_show($content['values'] ?? null) . ')');
        bts_check(theme_layout_px($at('post@' . $size, 'field'), 'height') === $field && theme_layout_near($box('post@' . $size, 'field', 'height'), $field),
            'At ' . $width . ' pixels wide the comment field is ' . theme_layout_show($field) . 'px tall (read ' . theme_layout_show($box('post@' . $size, 'field', 'height')) . ')');
    }

    // A link preview with an image on a phone or a tablet: a narrow image column beside the text.
    foreach (['phone' => [390, 84.0], 'tablet' => [600, 96.0]] as $size => [$width, $column]) {
        $tracks = theme_layout_tracks($at('link@' . $size, 'preview'));
        bts_check(count($tracks) === 2 && theme_layout_near($tracks[0], $column) && theme_layout_near($box('link@' . $size, 'image', 'width'), $column) && theme_layout_px($at('link@' . $size, 'image'), 'min-height') === $column,
            'At ' . $width . ' pixels wide a link preview\'s image column is ' . theme_layout_show($column) . 'px wide and at least as tall (read ' . bts_show($at('link@' . $size, 'preview')['values']['grid-template-columns'] ?? null) . ')');
    }

    // Home: the publishing panel, then the timeline; a card's main column.
    $publish = $at('owner-home@desktop', 'publish');
    $timeline = $at('owner-home@desktop', 'timeline');
    bts_check(($publish['values']['display'] ?? '') === 'grid' && theme_layout_px($publish, 'row-gap') === 0.0 && theme_layout_box($timeline, 'top') > theme_layout_box($publish, 'bottom'),
        'At 1440 x 900 Home shows the owner\'s publishing panel, a grid without gaps, above the timeline (read ' . bts_show($publish['values'] ?? null) . ')');
    $gaps = [theme_layout_px($at('home@desktop', 'timeline'), 'row-gap'), theme_layout_px($timeline, 'row-gap')];
    bts_check(($timeline['values']['display'] ?? '') === 'grid' && ($at('home@desktop', 'timeline')['values']['display'] ?? '') === 'grid' && theme_layout_near($gaps[0], 14.4, 0.01) && theme_layout_near($gaps[1], 14.4, 0.01),
        'At 1440 x 900 Home\'s timeline is a grid 0.9rem (14.4px) between its parts, for readers and for the owner (read ' . theme_layout_show(...$gaps) . ')');
    $phoneTimeline = $at('owner-home@phone', 'timeline');
    bts_check(($phoneTimeline['values']['display'] ?? '') === 'grid' && theme_layout_near(theme_layout_px($phoneTimeline, 'row-gap'), 11.52, 0.01),
        'At 390 x 844 Home\'s timeline is a grid 0.72rem (11.52px) between its parts (read ' . bts_show($phoneTimeline['values'] ?? null) . ')');
    $main = $at('home@desktop', 'cardMain');
    bts_check(($main['values']['display'] ?? '') === 'grid' && theme_layout_near(theme_layout_px($main, 'row-gap'), 12.48, 0.01),
        'A Stream card\'s main column is a grid 0.78rem (12.48px) between its parts (read ' . bts_show($main['values'] ?? null) . ')');

    // The post options menu.
    foreach (['desktop' => 'At 1440 x 900', 'phone' => 'At 390 x 844'] as $size => $where) {
        $page = 'owner-home@' . $size;
        // An inline-flex box that is a flex item of the card's action row computes as flex.
        theme_layout_check_menu($results, $page, $where . ' with Midnight Ledger', 13.6, 'flex');
        $card = $at($page, 'card');
        $last = $at($page, 'lastItem');
        bts_check(($card['values']['overflow'] ?? '') === 'visible' && ($last['onTop'] ?? null) === true && (theme_layout_box($last, 'top') + theme_layout_box($last, 'bottom')) / 2 > theme_layout_box($card, 'bottom'),
            $where . ' with Midnight Ledger a card does not clip its open menu where the menu hangs over the next card (read overflow ' . bts_show($card['values']['overflow'] ?? null) . ', last action on top below the card: ' . bts_show($last['onTop'] ?? null) . ')');
        bts_check(($card['values']['z-index'] ?? '') === '10',
            $where . ' with Midnight Ledger a card with an open menu is raised to z-index 10 (read ' . bts_show($card['values']['z-index'] ?? null) . ')');
        $popover = $at($page, 'popover');
        bts_check(($popover['values']['min-width'] ?? '') === '172px' && ($popover['values']['border-top-left-radius'] ?? '') === '12px' && theme_layout_rgb($popover, 'background-color') === [17.0, 25.0, 35.0],
            $where . ' with Midnight Ledger the menu is at least 10.75rem (172px) wide, with 12px corners on the theme\'s strong panel color (read ' . bts_show($popover['values'] ?? null) . ')');
        $pinned = $at($page, 'pinned');
        bts_check(($pinned['values']['display'] ?? '') === 'grid' && theme_layout_near(theme_layout_px($pinned, 'row-gap'), 8.8, 0.01) && theme_layout_near(theme_layout_px($pinned, 'margin-bottom'), 19.2, 0.01),
            $where . ' with Midnight Ledger the pinned posts are a grid 0.55rem (8.8px) apart, 1.2rem (19.2px) above the Stream (read ' . bts_show($pinned['values'] ?? null) . ')');
    }

    // The photo gallery of a Stream Post.
    theme_layout_check_gallery($results, 'post@desktop', 'With Midnight Ledger', 4.8, 1.0, 12.0, false, true);
}

/**
 * A Stream Post's three-photo gallery: two columns, the first photo across
 * both at 2:1, then two squares. With $classes, also the classes core's
 * media template gives the gallery and its photos.
 */
function theme_layout_check_gallery(array $results, string $page, string $where, float $gap, float $border, float $radius, bool $images, bool $classes): void
{
    $gallery = theme_layout_value($results, $page, 'gallery');
    $first = theme_layout_value($results, $page, 'first');
    $second = theme_layout_value($results, $page, 'second');
    $third = theme_layout_value($results, $page, 'third');
    if ($classes) {
        $names = preg_split('/\s+/', trim((string)($gallery['classes'] ?? '')));
        bts_check(in_array('stream-media-gallery-count-3', $names, true), $where . ' a Stream Post\'s three-photo gallery carries its count class, stream-media-gallery-count-3 (read ' . bts_show($gallery['classes'] ?? null) . ')');
        bts_check(in_array('stream-media-gallery-layout-trio', $names, true), $where . ' a Stream Post\'s three-photo gallery carries its layout class, stream-media-gallery-layout-trio (read ' . bts_show($gallery['classes'] ?? null) . ')');
        $tiles = (array)(theme_layout_value($results, $page, 'tiles')['items'] ?? []);
        $positions = array_map(static fn(array $tile, int $n): bool => in_array('stream-media-gallery-item-' . ($n + 1), preg_split('/\s+/', trim((string)($tile['classes'] ?? ''))), true), $tiles, array_keys($tiles));
        bts_check(count($tiles) === 3 && !in_array(false, $positions, true), $where . ' each photo of a Stream Post\'s gallery carries its position class, stream-media-gallery-item-1 to -3 (read ' . bts_show(array_map(static fn(array $tile) => $tile['classes'] ?? null, $tiles)) . ')');
    }
    $tracks = theme_layout_tracks($gallery);
    bts_check(count($tracks) === 2 && theme_layout_near(theme_layout_px($gallery, 'column-gap'), $gap, 0.01) && theme_layout_near(theme_layout_px($gallery, 'row-gap'), $gap, 0.01)
        && theme_layout_px($gallery, 'border-top-width') === $border && theme_layout_px($gallery, 'border-top-left-radius') === $radius,
        $where . ' a Stream Post\'s photo gallery is a two-column grid ' . theme_layout_show($gap) . 'px apart, with a ' . theme_layout_show($border) . 'px border and ' . theme_layout_show($radius) . 'px corners (read ' . bts_show($gallery['values'] ?? null) . ')');
    // Measured, so that this check reads the arrangement alone; a grid's normal gap is 0.
    $measuredGap = ($gallery['values']['row-gap'] ?? '') === 'normal' ? 0.0 : theme_layout_px($gallery, 'row-gap');
    $inner = theme_layout_box($gallery, 'width') - 2 * theme_layout_px($gallery, 'border-top-width');
    bts_check(theme_layout_near(theme_layout_box($first, 'width'), $inner) && theme_layout_near(theme_layout_box($first, 'height'), $inner / 2)
        && theme_layout_near(theme_layout_box($second, 'top'), theme_layout_box($first, 'bottom') + $measuredGap) && theme_layout_near(theme_layout_box($third, 'top'), theme_layout_box($second, 'top'))
        && theme_layout_near(theme_layout_box($second, 'width'), theme_layout_box($second, 'height')) && theme_layout_near(theme_layout_box($third, 'width'), theme_layout_box($third, 'height'))
        && theme_layout_near(theme_layout_box($second, 'width') + $measuredGap + theme_layout_box($third, 'width'), $inner),
        $where . ' the first photo of a three-photo gallery spans both columns at 2:1 and the other two share the next row as squares (read first ' . theme_layout_show(theme_layout_box($first, 'width'), theme_layout_box($first, 'height'))
        . ', then ' . theme_layout_show(theme_layout_box($second, 'width'), theme_layout_box($second, 'height'), theme_layout_box($third, 'width'), theme_layout_box($third, 'height')) . ')');
    if ($images) {
        $fits = [];
        $fill = true;
        foreach ((array)(theme_layout_value($results, $page, 'images')['items'] ?? []) as $n => $image) {
            $fits[] = (string)($image['values']['object-fit'] ?? '');
            $tile = theme_layout_value($results, $page, ['first', 'second', 'third'][$n] ?? 'none');
            $fill = $fill && theme_layout_near((float)($image['box']['width'] ?? NAN), theme_layout_box($tile, 'width')) && theme_layout_near((float)($image['box']['height'] ?? NAN), theme_layout_box($tile, 'height'));
        }
        bts_check($fits === ['cover', 'cover', 'cover'] && $fill, $where . ' each photo of a gallery fills its tile, cropped to cover it (read ' . bts_show($fits) . ')');
    }
}

/**
 * The owner's Profile at 1440 x 900: the image of the cover and of each of
 * the three photos sits in a picture element, which core's stylesheet makes
 * a block that fills its frame, the cover panel or the photo's link, inside
 * the frame's border and padding (display: block; width: 100%; height: 100%).
 * Profiles offer their images in picture elements, with WebP candidates,
 * only where PHP's GD writes WebP.
 */
function theme_layout_check_pictures(array $results, string $page, string $where): void
{
    foreach ([['coverFrames', 'coverPictures', 'profile-cover-picture', 1, 'the Profile cover\'s picture element (profile-cover-picture) is a block that fills the cover panel inside its border'],
        ['photoFrames', 'photoPictures', 'profile-photo-picture', 3, 'the picture element of each of the Profile\'s three photos (profile-photo-picture) is a block that fills the photo\'s link inside its border']] as [$frameProbe, $pictureProbe, $class, $count, $what]) {
        if (!function_exists('imagewebp')) {
            bts_skip($where . ' ' . $what, 'PHP\'s GD writes no WebP here, so a Profile shows its images without picture elements');
            continue;
        }
        $frames = (array)(theme_layout_value($results, $page, $frameProbe)['items'] ?? []);
        $pictures = (array)(theme_layout_value($results, $page, $pictureProbe)['items'] ?? []);
        $fills = count($frames) === $count && count($pictures) === $count;
        $read = [];
        foreach ($pictures as $n => $picture) {
            $frame = $frames[$n] ?? null;
            $inset = static fn(string $side): float => theme_layout_px($frame, 'border-' . $side . '-width') + theme_layout_px($frame, 'padding-' . $side);
            $width = theme_layout_box($frame, 'width') - $inset('left') - $inset('right');
            $height = theme_layout_box($frame, 'height') - $inset('top') - $inset('bottom');
            $fills = $fills && in_array($class, preg_split('/\s+/', trim((string)($picture['classes'] ?? ''))), true) && ($picture['values']['display'] ?? '') === 'block'
                && theme_layout_near(theme_layout_box($picture, 'left'), theme_layout_box($frame, 'left') + $inset('left')) && theme_layout_near(theme_layout_box($picture, 'top'), theme_layout_box($frame, 'top') + $inset('top'))
                && theme_layout_near(theme_layout_box($picture, 'width'), $width) && theme_layout_near(theme_layout_box($picture, 'height'), $height);
            $read[] = (string)($picture['classes'] ?? '') . ': ' . (string)($picture['values']['display'] ?? '') . ', ' . theme_layout_show(theme_layout_box($picture, 'width'), theme_layout_box($picture, 'height'))
                . ' in ' . theme_layout_show($width, $height);
        }
        bts_check($fills, $where . ' ' . $what . ' (read ' . ($read === [] ? 'no picture element' : implode('; ', $read)) . ')');
    }
}

/** Core's fallback stylesheet, measured with a theme that has no stylesheet active. */
function theme_layout_check_core(array $results): void
{
    foreach (['desktop' => 'At 1440 x 900', 'phone' => 'At 390 x 844'] as $size => $where) {
        $page = 'menu@' . $size;
        theme_layout_check_menu($results, $page, $where . ' with core\'s stylesheet alone', 12.8, 'inline-flex');
        $items = (array)(theme_layout_value($results, $page, 'items')['items'] ?? []);
        $starts = array_map(static fn(array $item): bool => theme_layout_starts($item, 'justify-content'), $items);
        bts_check($items !== [] && !in_array(false, $starts, true), $where . ' with core\'s stylesheet alone every menu action starts its label at its left (read ' . bts_show(array_map(static fn(array $item) => $item['values']['justify-content'] ?? null, $items)) . ')');
        $popover = theme_layout_value($results, $page, 'popover');
        bts_check(($popover['values']['min-width'] ?? '') === '168px' && ($popover['values']['border-top-left-radius'] ?? '') === '11.2px' && theme_layout_rgb($popover, 'background-color') === [23.0, 23.0, 23.0],
            $where . ' with core\'s stylesheet alone the menu is at least 10.5rem (168px) wide, with 0.7rem (11.2px) corners on the panel color (read ' . bts_show($popover['values'] ?? null) . ')');
        $pinned = theme_layout_value($results, $page, 'pinned');
        bts_check($pinned !== null && theme_layout_near(theme_layout_px($pinned, 'margin-bottom'), 16.0, 0.01),
            $where . ' with core\'s stylesheet alone the pinned posts sit 1rem (16px) above the Stream (read ' . bts_show($pinned['values']['margin-bottom'] ?? null) . ')');
    }
    theme_layout_check_gallery($results, 'gallery@desktop', 'With core\'s stylesheet alone', 4.0, 0.0, 10.0, true, false);
    theme_layout_check_pictures($results, 'profile@desktop', 'At 1440 x 900 with core\'s stylesheet alone');
}

bts_section('Layout', static function () use ($source, $report): void {
    $site = bpt_site('public', $source);
    $sessions = theme_layout_seed($site);
    $results = theme_layout_measure($site, theme_layout_pages('midnight', $sessions['owner'], $sessions['commenter']), $report, 'midnight', 'with Midnight Ledger active');
    $sheet = theme_layout_value($results, 'home@desktop', 'themeSheet');
    bts_check(theme_layout_value($results, 'home@desktop', 'coreSheet') !== null && str_contains((string)($sheet['attributes']['href'] ?? ''), '/assets/themes/default/'),
        'With Midnight Ledger active a page links core\'s stylesheet and then the theme\'s (read ' . bts_show($sheet['attributes']['href'] ?? null) . ')');
    theme_layout_check_midnight($results);

    // Core's stylesheet alone: the theme without a stylesheet, and an owner
    // without an avatar, so that the short first card lets an open menu reach
    // the next card's menu.
    $activated = bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/themes.php';
        $theme = bms_activate_public_theme('bare');
        $pdo->exec('UPDATE `' . $prefix . "users` SET avatar_path = '' WHERE username = 'owner'");
        bts_out((string)($theme['name'] ?? ''));
        PHP);
    bts_expect($activated === 'Bare', 'The code-free theme without a stylesheet activates (read ' . bts_show($activated) . ')');
    $results = theme_layout_measure($site, theme_layout_pages('core', $sessions['owner'], $sessions['commenter']), $report, 'core', 'with the theme without a stylesheet active');
    bts_check(theme_layout_value($results, 'menu@desktop', 'coreSheet') !== null && theme_layout_value($results, 'menu@desktop', 'themeSheet') === null,
        'With the theme without a stylesheet active a page links core\'s stylesheet alone (read theme stylesheet ' . bts_show(theme_layout_value($results, 'menu@desktop', 'themeSheet')['attributes']['href'] ?? null) . ')');
    theme_layout_check_core($results);
    bts_site_stop($site);
});

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Theme CSS runtime test');
