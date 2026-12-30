<?php
/**
 * The public menu shows only published Pages: HTTP regression test
 * (Works 77A, 77B and 77C), against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * - An item whose Page isn't published is left out of the menu on every
 *   public page, and nothing of it is in the page: neither its label nor its
 *   address. The same holds for a Page added in Settings -> Navigation and
 *   for a link typed there to one of the site's own Pages, in every form
 *   its address has. The item is there again once the Page is published.
 *   The Page is moved to Drafts, published again, moved to Trash, restored,
 *   and given another Slug, each in Admin.
 * - A typed link counts at the site's own host in any spelling: with a dot at
 *   the end, percent-encoded, and, where PHP has intl, an internationalized
 *   name in its own letters or in punycode. With www. where the site's
 *   address has none, or the reverse, it can be another site's: it is left
 *   out only while this site has the Page and it isn't published.
 * - A link to anything else stays, and so does the order of the items. The
 *   links the site adds, Profile and the account links, come after all of
 *   them, also while a Page of the menu is hidden.
 * - A Page and a custom link added to the menu at the same moment, in two
 *   browsers, both end up in it, whichever is first, also on a site that
 *   never saved a menu. Save, Move and Remove write the list their screen
 *   shows.
 * - Settings -> Navigation goes on listing every item, says which one
 *   visitors don't see, and why. Moving a Page to Drafts or Trash, or
 *   changing its Slug, says so when the menu has that Page, and only then.
 * - The Static Site Export's menu follows the same rule. It has no link to
 *   the owner's Profile, whose page the export doesn't hold, public or
 *   private, and nothing else in the export links to a private one. Its
 *   sitemap lists no Profile either, and the site's own goes on listing it.
 * - The menu holds 100 items. One more, a Page or a link, is refused with a
 *   message that says so, and the menu stays as it is.
 * - An address is taken as it was typed, tel: and sms: among them, or
 *   refused with the reason, and the form keeps what was typed. What the
 *   menu has already stays (Work 93).
 * - A menu label is cut at 80 letters, in any script and in emoji, whether
 *   it was typed or is a Page's title, and the other items stay. A menu that
 *   can't be written, here for a label that isn't valid UTF-8, is refused
 *   with a message, and nothing on that screen changes.
 * - The Pages of the whole menu are read in one query. When that read
 *   fails, the public page answers HTTP 503 with its notice, which names no
 *   Page, and the export stops: neither shows a shorter menu. The page that
 *   answers a form still says what became of it.
 *
 * BMS_MENU_PAGES_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_MENU_PAGES_TEST_SOURCE') ?: dirname(__DIR__), '/');

/** A site whose menu is on, without automatic items for visitors, with one post. */
function mp_site(string $source, string $folder = ''): string
{
    $site = bts_site_start(['source' => $source, 'path' => $folder, 'php_ini' => ['opcache.enable=0']]);
    bts_run($site, <<<'PHP'
        bms_set_setting('primary_navigation_enabled', '1');
        bms_set_setting('public_navigation_account_links_enabled', '0');
        bms_set_setting('homepage_mode', 'stream');
        $pdo->exec('UPDATE `' . $prefix . "users` SET profile_visibility = 'private'");
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bms_upsert_database_content(['slug' => 'a-post', 'title' => 'A post', 'description' => 'A post.', 'body' => 'The harbor at dusk.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 09:00:00', 'content_type' => 'stream', 'post_type' => 'stream'], 'published', 'a-post.md', $owner);
        bts_out(true);
        PHP);
    return $site;
}

/** A Page with $slug and $title in $status; its id. */
function mp_page(string $site, string $slug, string $title, string $status = 'published'): int
{
    return (int)bts_run($site, <<<'PHP'
        $owner = (int)$pdo->query('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'")->fetchColumn();
        bts_out(bms_upsert_database_content(['slug' => $arguments['slug'], 'title' => $arguments['title'], 'description' => 'A Page.', 'body' => 'The text of ' . $arguments['title'] . '.', 'date' => '2026-03-01', 'stream_created_at' => '2026-03-01 08:00:00', 'content_type' => 'page', 'post_type' => 'page'], bms_section_for_content('page', $arguments['status']), $arguments['slug'] . '.md', $owner));
        PHP, ['slug' => $slug, 'title' => $title, 'status' => $status]);
}

/** Set the menu to $items, each a label and its URL, as links typed in Admin. */
function mp_menu(string $site, array $items): void
{
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/appearance.php';
        $items = [];
        foreach ($arguments['items'] as [$label, $url]) {
            $items[] = ['label' => $label, 'url' => $url, 'target' => '_self', 'source' => 'custom'];
        }
        bms_save_navigation_items($items);
        bts_out(true);
        PHP, ['items' => $items]);
}

/** A public page as a visitor gets it. */
function mp_visit(string $site, string $path): array
{
    $visitor = [];
    return bts_request($site, $path, $visitor);
}

/** The labels of the public menu in $html; [] when the page has no menu. */
function mp_labels(string $html): array
{
    return str_contains($html, 'id="site-primary-nav"') ? array_column(bts_links(bts_landmark($html, 'site-nav')), 'label') : [];
}

/** The notices an Admin page shows, as text, each without its icon and its heading. */
function mp_notices(string $html): array
{
    preg_match_all('#<div class="flash notice[^"]*"[^>]*>(.*?)</div></div>#s', $html, $matches);
    return array_map(static fn(string $notice): string => (string)preg_replace('/^(?:✓|!|i|ℹ)?\s*(?:Done|Warning|Needs attention|Notice|Note|Info(?:rmation)?|For your information)\s*/u', '', trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($notice), ENT_QUOTES, 'UTF-8')))), $matches[1]);
}

/** Send one of Admin's forms for a Page, and return the notices of the next page. */
function mp_act(string $site, array &$owner, string $path, array $fields): array
{
    $token = bts_token(bts_request($site, '/admin/pages.php', $owner)['body']);
    $answer = bts_request($site, $path, $owner, ['csrf_token' => $token] + $fields);
    $location = (string)preg_replace('#^https?://[^/]+#', '', $answer['location']);
    $location = substr($location, strlen(bts_site($site)['path']));
    return $answer['status'] === 302 && $location !== '' ? mp_notices(bts_request($site, $location, $owner)['body']) : ['HTTP ' . $answer['status']];
}

/** Save the Page $id with the Slug $slug in the editor, and return the notices. */
function mp_rename(string $site, array &$owner, int $id, string $slug, string $submit = 'save'): array
{
    $form = bts_form_fields(bts_request($site, '/admin/page-edit.php?id=' . $id, $owner)['body'], 'name="page_slug"');
    return mp_act($site, $owner, '/admin/page-edit.php?id=' . $id, array_replace($form, ['page_slug' => $slug, 'confirm_slug_change' => '1', 'stream_submit_action' => $submit]));
}

/** The items Settings -> Navigation lists: each one's label, what it is, and why visitors don't see it, or ''. */
function mp_listed(string $site, array &$owner): array
{
    $html = bts_request($site, '/admin/navigation.php', $owner)['body'];
    preg_match_all('#<article class="appearance-navigation-item">.*?<div class="appearance-navigation-item-copy">(.*?)</div>#s', $html, $matches);
    $text = static fn(string $markup): string => trim((string)preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($markup), ENT_QUOTES, 'UTF-8')));
    $items = [];
    foreach ($matches[1] as $copy) {
        preg_match('#^\s*<h3>(.*?)</h3>\s*<span class="meta">(.*?)</span>#s', $copy, $names);
        $note = preg_match('#<p class="meta appearance-navigation-hidden">(.*?)</p>#s', $copy, $found) === 1 ? $text($found[1]) : '';
        $items[] = [$text($names[1] ?? ''), $text($names[2] ?? ''), $note];
    }
    return $items;
}

/** The pages of the site a menu is on: Home, the Stream, a post, a search, and an address that isn't found. */
const MP_PAGES = ['/', '/stream/', '/stream/a-post/', '/search/?q=harbor', '/pages/nothing-here/'];

/**
 * Check that on every public page the menu reads $labels, and that no page
 * has anything of $hidden, the texts of the items visitors shouldn't see.
 */
function mp_check(string $site, string $what, array $labels, array $hidden = []): void
{
    $wrong = [];
    foreach (MP_PAGES as $path) {
        $html = mp_visit($site, $path)['body'];
        $found = mp_labels($html);
        if ($found !== $labels) {
            $wrong[] = $path . ' reads ' . bts_show($found);
        }
        foreach ($hidden as $text) {
            if (stripos($html, $text) !== false) {
                $wrong[] = $path . ' has "' . $text . '"';
            }
        }
    }
    bts_check($wrong === [], $what . ': the menu reads ' . bts_show($labels) . ' on every public page' . ($wrong === [] ? '' : ' (' . implode('; ', $wrong) . ')'));
}

$site = mp_site($source);
$owner = bts_login($site);

// The same life for a Page added in Settings -> Navigation and for a link typed there.
foreach (['added as a Page' => 'add_page', 'typed as a link' => 'add_custom'] as $label => $action) {
    bts_section('A Page ' . $label, static function () use ($site, &$owner, $label, $action): void {
        $slug = $action === 'add_page' ? 'lighthouse-notes' : 'breakwater-notes';
        $title = $action === 'add_page' ? 'Lighthouse notes' : 'Breakwater notes';
        $menuLabel = $action === 'add_page' ? $title : 'Read about the breakwater';
        $kind = $action === 'add_page' ? ['Published page', 'Page'] : ['Custom link', 'Custom link'];
        $page = mp_page($site, $slug, $title);
        mp_menu($site, [['Home', '/'], ['Feed', '/feed.xml']]);
        $notices = mp_act($site, $owner, '/admin/navigation.php', ['nav_action' => $action, 'primary_navigation_enabled' => '1'] + ($action === 'add_page' ? ['page_slug' => $slug] : ['custom_label' => $menuLabel, 'custom_url' => '/pages/' . $slug . '/', 'custom_target' => '_self']));
        bts_expect(count(mp_listed($site, $owner)) === 3, 'Settings -> Navigation takes it (' . implode(' ', $notices) . ')');
        $with = ['Home', 'Feed', $menuLabel];
        $without = ['Home', 'Feed'];
        $texts = [$menuLabel, $slug];
        $listed = static fn(string $note): array => [['Home', 'Custom link', ''], ['Feed', 'Custom link', ''], [$menuLabel, $kind[$note === '' ? 0 : 1], $note]];
        mp_check($site, 'Published', $with);
        bts_check_same(mp_listed($site, $owner), $listed(''), 'Settings -> Navigation then');

        $told = 'The menu has this Page. Visitors don\'t see that item until the Page is published again.';
        bts_check_same(mp_act($site, $owner, '/admin/page-unpublish.php', ['post_id' => (string)$page]), ['Moved page “' . $title . '” back to drafts.', $told], 'Move to Drafts says');
        mp_check($site, 'In Drafts', $without, $texts);
        bts_check_same(mp_listed($site, $owner), $listed('Not shown The Page “' . $title . '” is a draft. Visitors see this item again once it is published.'), 'Settings -> Navigation then');

        mp_act($site, $owner, '/admin/page-publish.php', ['post_id' => (string)$page]);
        mp_check($site, 'Published again', $with);
        bts_check_same(mp_listed($site, $owner), $listed(''), 'Settings -> Navigation then');

        $told = 'The menu has this Page. Visitors don\'t see that item until the Page is restored and published.';
        bts_check_same(mp_act($site, $owner, '/admin/page-delete.php', ['type' => 'published', 'post_id' => (string)$page]), ['Moved page “' . $title . '” to trash.', $told], 'Move to Trash says');
        mp_check($site, 'In Trash', $without, $texts);
        bts_check_same(mp_listed($site, $owner), $listed('Not shown The Page “' . $title . '” is in Trash. Visitors see this item again once it is restored and published.'), 'Settings -> Navigation then');

        $trash = (int)(bts_row($site, 'trash', 'slug = ?', [$slug])['id'] ?? 0);
        mp_act($site, $owner, '/admin/page-restore.php', ['trash_id' => (string)$trash]);
        $page = (int)(bts_row($site, 'posts', "post_type = 'page' AND slug = ?", [$slug])['id'] ?? 0);
        mp_check($site, 'Restored', $with);

        $told = 'The menu still has this Page\'s old address, /pages/' . $slug . '/. Visitors don\'t see that item now: change its URL to /pages/' . $slug . '-2/ in Settings → Navigation.';
        $notices = mp_rename($site, $owner, $page, $slug . '-2');
        bts_check(in_array($told, $notices, true) && (bts_row($site, 'posts', 'id = ?', [$page])['slug'] ?? '') === $slug . '-2', 'A new Slug says so (' . implode(' ', $notices) . ')');
        mp_check($site, 'With another Slug', $without, $texts);
        bts_check_same(mp_listed($site, $owner), $listed('Not shown No Page has this address. Change the URL to a published Page\'s, or remove the item.'), 'Settings -> Navigation then');

        // A draft's Slug changes too, and the item that has its new address is there once it is published.
        mp_act($site, $owner, '/admin/page-unpublish.php', ['post_id' => (string)$page]);
        $notices = mp_rename($site, $owner, $page, $slug);
        bts_check(!str_contains(implode(' ', $notices), 'menu'), 'A new Slug the menu has no old address of says nothing of the menu (' . implode(' ', $notices) . ')');
        $told = 'The menu still has this Page\'s old address, /pages/' . $slug . '/. Change its URL to /pages/' . $slug . '-3/ in Settings → Navigation, so visitors see that item once the Page is published.';
        $notices = mp_rename($site, $owner, $page, $slug . '-3');
        bts_check(in_array($told, $notices, true), 'A draft\'s new Slug says so (' . implode(' ', $notices) . ')');
        mp_rename($site, $owner, $page, $slug, 'publish');
        mp_check($site, 'Published at its first address', $with);

        // Published, with a draft of the same slug: the published one counts.
        $draft = mp_page($site, $slug, 'Another ' . strtolower($title), 'draft');
        mp_check($site, 'With a draft of the same slug', $with);
        bts_check_same(mp_act($site, $owner, '/admin/page-delete.php', ['type' => 'draft', 'post_id' => (string)$draft]), ['Moved page “Another ' . strtolower($title) . '” to trash.'], 'That draft moved to Trash, Admin says nothing of the menu:');
        mp_check($site, 'With one of that slug in Trash', $with);
        $draft = mp_page($site, $slug, 'A third ' . strtolower($title), 'draft');
        $notices = mp_rename($site, $owner, $draft, $slug . '-4');
        bts_check($notices !== [] && !str_contains(implode(' ', $notices), 'menu'), 'Nor when such a draft gets a new Slug (' . implode(' ', $notices) . ')');
        mp_check($site, 'With that draft at another Slug', $with);
    });
}

bts_section('A Page the menu doesn\'t have', static function () use ($site, &$owner): void {
    mp_menu($site, [['Home', '/'], ['Another site\'s Page', 'https://example.test/pages/dock-notes/']]);
    $page = mp_page($site, 'dock-notes', 'Dock notes');
    bts_check_same(mp_act($site, $owner, '/admin/page-unpublish.php', ['post_id' => (string)$page]), ['Moved page “Dock notes” back to drafts.'], 'Move to Drafts says');
    bts_check_same(mp_act($site, $owner, '/admin/page-delete.php', ['type' => 'draft', 'post_id' => (string)$page]), ['Moved page “Dock notes” to trash.'], 'Move to Trash says');
    mp_check($site, 'The menu', ['Home', 'Another site\'s Page']);
});

/** The forms the address of the Page $slug has on $site, each as the menu holds it. */
$forms = static function (string $site, string $slug): array {
    $base = bts_site($site)['base'];
    $folder = bts_site($site)['path'];
    $spelled = '%' . strtoupper(bin2hex($slug[0])) . substr($slug, 1);
    return [
        'the path' => '/pages/' . $slug . '/',
        'without a slash at the end' => '/pages/' . $slug,
        'without one at the start' => 'pages/' . $slug,
        'with the site\'s folder' => $folder . '/pages/' . $slug . '/',
        'with a query' => '/pages/' . $slug . '/?from=menu',
        'with a fragment' => '/pages/' . $slug . '/#hours',
        'in capitals' => '/pages/' . strtoupper($slug) . '/',
        'with underscores' => '/pages/' . str_replace('-', '_', $slug) . '/',
        'percent-encoded' => '/pages/' . $spelled . '/',
        'with a dot folder' => '/pages/./' . $slug . '/',
        'a full address' => $base . '/pages/' . $slug . '/',
        'a full address without a slash at the end' => $base . '/pages/' . $slug,
        'a full address with the scheme in capitals' => str_replace('http://', 'HTTP://', $base) . '/pages/' . $slug . '/',
        'a full address by way of another folder' => $base . '/stream/../pages/' . $slug . '/',
        'a full address by way of an empty folder' => $base . '/pages//%2E./' . $slug . '/',
        'page.php' => '/page.php?slug=' . $slug,
        'page.php, with more in its query' => '/page.php?from=menu&slug=' . $slug . '#hours',
        'page.php, with a path after it' => '/page.php/x?slug=' . $slug,
        'page.php, with a path after it, in full' => $base . '/page.php/x/y/?slug=' . $slug,
        'page.php, with another route in its query' => '/page.php?__bonumark_route=stream&slug=' . $slug,
        'the page route' => '/?__bonumark_route=page&slug=' . $slug,
        'the page route by index.php' => '/index.php?__bonumark_route=page&slug=' . $slug,
        'the page route in a full address' => $base . '/?__bonumark_route=page&slug=' . $slug,
        'the page route over another address' => '/stream/' . $slug . '/?__bonumark_route=page',
        'the page route in capitals, with a space after it' => '/?__bonumark_route=Page%20&slug=' . $slug,
    ];
};
/** The address a browser asks the server for when a visitor follows $href, or '' when it isn't on $site. */
$followed = static function (string $site, string $href): string {
    $href = (string)preg_replace('~^' . preg_quote(bts_site($site)['origin'], '~') . '~i', '', explode('#', $href, 2)[0]);
    $href = str_replace('/./', '/', (string)preg_replace('~(?<![:/])/[^/?]*/(?:\.|%2E){2}/~i', '/', $href));
    $folder = bts_site($site)['path'];
    return str_starts_with($href, $folder . '/') ? substr($href, strlen($folder)) : '';
};

foreach (['' => 'at the root of its host', '/blog' => 'in a folder'] as $folder => $where) {
    bts_section('Every form of a Page\'s address, for a site ' . $where, static function () use ($site, $source, $folder, $forms, $followed): void {
        $at = $folder === '' ? $site : mp_site($source, $folder);
        $page = mp_page($at, 'pier-hours', 'Pier hours');
        $addresses = $forms($at, 'pier-hours');
        $items = [];
        foreach ($addresses as $form => $url) {
            $items[] = ['Pier, ' . $form, $url];
        }
        mp_menu($at, array_merge([['Home', '/']], $items));
        $links = bts_links(bts_landmark(mp_visit($at, '/')['body'], 'site-nav'));
        bts_check_same(count($links), count($items) + 1, 'How many items the menu has while the Page is published');
        $dead = [];
        foreach (array_slice($links, 1) as $link) {
            $answer = mp_visit($at, $followed($at, $link['href']));
            if ($answer['status'] !== 200 || !str_contains($answer['body'], 'The text of Pier hours.')) {
                $dead[] = $link['label'] . ' (' . $link['href'] . ': HTTP ' . $answer['status'] . ')';
            }
        }
        bts_check($dead === [], 'Each of them opens the Page' . ($dead === [] ? '' : ', but for ' . implode('; ', $dead)));
        foreach (['draft' => 'a draft', 'gone' => 'deleted'] as $state => $label) {
            if ($state === 'draft') {
                bts_pdo()->exec('UPDATE `' . bts_site($at)['prefix'] . "posts` SET status = 'draft' WHERE id = " . $page);
            } else {
                bts_pdo()->exec('DELETE FROM `' . bts_site($at)['prefix'] . 'posts` WHERE id = ' . $page);
            }
            $html = mp_visit($at, '/')['body'];
            bts_check(mp_labels($html) === ['Home'] && stripos($html, 'pier') === false, 'While the Page is ' . $label . ', the menu has none of them, and the page nothing of them (' . bts_show(mp_labels($html)) . ')');
        }

        // Anything else stays, in its order.
        $origin = bts_site($at)['origin'];
        [$host, $port] = explode(':', bts_site($at)['address']);
        $other = [
            ['Home', '/'], ['Feed', '/feed.xml'], ['Stream', '/stream/'], ['A post in Drafts', '/stream/pier-hours/'], ['Search', '/search/?q=pier-hours'],
            ['Pages, no slug', '/pages/'], ['Below a Page', '/pages/pier-hours/map/'], ['Another folder', '/files/pages/pier-hours/'], ['A file', '/pier-hours.pdf'],
            ['page.php, no slug', '/page.php'], ['Another route', '/?__bonumark_route=stream&slug=pier-hours'],
            ['Another site', 'https://example.test/pages/pier-hours/'], ['Another port', 'http://' . $host . ':' . ((int)$port === 65535 ? 1024 : (int)$port + 1) . '/pages/pier-hours/'],
            ['Mail', 'mailto:pier-hours@example.test'], ['On this page', '#pier-hours'], ['Profile', '/profile/owner/'], ['Admin', '/admin/'],
        ];
        if ($folder !== '') {
            $other[] = ['Outside the site\'s folder', $origin . '/pages/pier-hours/'];
        }
        mp_menu($at, $other);
        bts_check_same(mp_labels(mp_visit($at, '/')['body']), array_column($other, 0), 'Links to anything else, on Home');
        mp_menu($at, [['Pier hours', '/pages/pier-hours/'], ['The pier', 'page.php?slug=pier-hours']]);
        $html = mp_visit($at, '/')['body'];
        bts_check(mp_labels($html) === [] && !str_contains($html, 'site-primary-nav') && !str_contains($html, 'data-stream-menu-toggle'), 'With no item to show there is no menu, and no Menu button');
    });
}

// The hosts a site's address can be typed with. The menu is read from the
// site's own code: a test server answers at one host only.
/** The labels of the items in $menu visitors see, with the site's address $address. */
$shown = static function (string $site, string $address, array $menu): array {
    return (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        bms_set_setting('base_url', $arguments['address']);
        bms_save_navigation_items(array_map(static fn(array $item): array => ['label' => $item[0], 'url' => $item[1]], $arguments['menu']));
        $items = bms_navigation_items();
        bts_out(['shown' => array_column(bms_navigation_items_shown($items), 'label'), 'notes' => array_filter(array_combine(array_column($items, 'label'), bms_navigation_hidden_notes($items)))]);
        PHP, ['address' => $address, 'menu' => $menu]);
};

bts_section('A link to one of the site\'s Pages at its host in another spelling', static function () use ($site, $shown): void {
    $address = 'https://' . 'harbor.example';
    $page = mp_page($site, 'tide-table', 'Tide table');
    $spellings = ['a dot at the end' => 'https://harbor.example./pages/tide-table/', 'in capitals, with a port' => 'https://HARBOR.example:443/pages/tide-table', 'percent-encoded' => 'https://h%61rbor.example/pages/tide-table/',
        'with www.' => 'https://www.harbor.example/pages/tide-table/', 'with www. and a dot, by page.php' => 'http://www.harbor.example./page.php/x?slug=tide-table'];
    $others = ['another site' => 'https://harbor.example.test/pages/tide-table/', 'a name that ends the same' => 'https://myharbor.example/pages/tide-table/', 'another port' => 'https://www.harbor.example:8443/pages/tide-table/',
        'www. and another path' => 'https://www.harbor.example/files/tide-table/', 'www. and a Page this site hasn\'t' => 'https://www.harbor.example/pages/moon-table/'];
    $menu = [];
    foreach ($spellings + $others as $label => $url) {
        $menu[] = [$label, $url];
    }
    $all = array_column($menu, 0);
    bts_check_same($shown($site, $address, $menu), ['shown' => $all, 'notes' => []], 'While the Page is published, the items visitors see, and why not');
    bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "posts` SET status = 'draft' WHERE id = " . $page);
    $result = $shown($site, $address, $menu);
    bts_check_same([$result['shown'], array_keys($result['notes']), array_values(array_unique($result['notes']))], [array_keys($others), array_keys($spellings), ['The Page “Tide table” is a draft. Visitors see this item again once it is published.']], 'While it is a draft: the items they see, the items marked in Navigation, and why');
    // In Trash.
    bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/pages.php';
        bms_move_page_to_trash(bms_find_database_content_by_slug_status('tide-table', 'draft', 'page'), 'draft', 'tide-table.md', 'trashed-tide-table.md');
        bts_out(true);
        PHP);
    $result = $shown($site, $address, $menu);
    bts_check_same([$result['shown'], array_values(array_unique($result['notes']))], [array_keys($others), ['The Page “Tide table” is in Trash. Visitors see this item again once it is restored and published.']], 'In Trash: the items they see, and why not the others');
    // Gone for good: www. can be another site, the other spellings can't.
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . 'trash`');
    $result = $shown($site, $address, $menu);
    bts_check_same([$result['shown'], array_values(array_unique($result['notes']))], [array_merge(['with www.', 'with www. and a dot, by page.php'], array_keys($others)), ['No Page has this address. Change the URL to a published Page\'s, or remove the item.']], 'Deleted for good: the items they see, and why not the others');

    // A site whose own address has www., and one with an internationalized name.
    $page = mp_page($site, 'tide-table', 'Tide table', 'draft');
    bts_check_same($shown($site, 'https://www.harbor.example', [['bare', 'https://harbor.example/pages/tide-table/'], ['www', 'https://www.harbor.example/pages/tide-table/'], ['deeper', 'https://www.www.harbor.example/pages/tide-table/']])['shown'], ['deeper'], 'With www. in the site\'s address, and the Page a draft');
    $names = [['its letters', 'https://käsekuchen.example/pages/tide-table/'], ['capitals', 'https://KÄSEKUCHEN.example./pages/tide-table/'], ['punycode', 'https://xn--ksekuchen-v2a.example/pages/tide-table/'], ['www.', 'https://www.käsekuchen.example/pages/tide-table/'], ['another name', 'https://kasekuchen.example/pages/tide-table/']];
    if (!function_exists('idn_to_ascii')) {
        bts_skip('An internationalized name in its own letters', 'this PHP has no intl');
        return;
    }
    foreach (['https://xn--ksekuchen-v2a.example', 'https://käsekuchen.example'] as $address) {
        bts_check_same($shown($site, $address, $names)['shown'], ['another name'], 'At ' . $address . ', with the Page a draft');
    }
});
bts_run($site, 'bms_set_setting(\'base_url\', $arguments[\'address\']); bts_out(true);', ['address' => bts_site($site)['base']]);

bts_section('What Admin says of such a link when its Page moves', static function () use ($site, &$owner): void {
    // The site's own address, with www. in front: only the menu's items use it.
    $own = bts_site($site)['base'];
    $address = 'http://pier.example';
    $address === $own || bts_run($site, 'bms_set_setting(\'base_url\', $arguments[\'address\']); bts_out(true);', ['address' => $address]);
    try {
        $page = mp_page($site, 'net-loft', 'Net loft');
        mp_menu($site, [['Home', '/'], ['The loft', 'http://www.pier.example/pages/net-loft/']]);
        bts_check_same(mp_act($site, $owner, '/admin/page-unpublish.php', ['post_id' => (string)$page]), ['Moved page “Net loft” back to drafts.', 'The menu has this Page. Visitors don\'t see that item until the Page is published again.'], 'Move to Drafts says');
        bts_check_same([mp_labels(mp_visit($site, '/')['body']), mp_listed($site, $owner)[1]], [['Home'], ['The loft', 'Custom link', 'Not shown The Page “Net loft” is a draft. Visitors see this item again once it is published.']], 'Home\'s menu, and the item in Navigation');
        $notices = mp_rename($site, $owner, $page, 'net-loft-2');
        bts_check(in_array('The menu still has this Page\'s old address, /pages/net-loft/. Visitors see that item, with the old address: change its URL to /pages/net-loft-2/ in Settings → Navigation, or remove the item.', $notices, true) && mp_labels(mp_visit($site, '/')['body']) === ['Home', 'The loft'], 'With another Slug, no Page of the site has the address, which can be another site\'s: Admin says that visitors see it (' . implode(' ', $notices) . ')');
        mp_rename($site, $owner, $page, 'net-loft');
        bts_check_same(mp_act($site, $owner, '/admin/page-delete.php', ['type' => 'draft', 'post_id' => (string)$page]), ['Moved page “Net loft” to trash.', 'The menu has this Page. Visitors don\'t see that item until the Page is restored and published.'], 'Move to Trash says');
        bts_check_same(mp_labels(mp_visit($site, '/')['body']), ['Home'], 'Home\'s menu then');
    } finally {
        bts_run($site, 'bms_set_setting(\'base_url\', $arguments[\'address\']); bts_out(true);', ['address' => $own]);
    }
});

bts_section('Long labels, and a menu that can\'t be written', static function () use ($site, &$owner): void {
    $menu = [['Home', '/'], ['Feed', '/feed.xml']];
    mp_menu($site, $menu);
    // Send one of Navigation's forms, and return the notices of the page after it.
    $send = static function (string $action, array $fields) use ($site, &$owner): array {
        $answer = bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/navigation.php', $owner)['body']), 'nav_action' => $action, 'primary_navigation_enabled' => '1'] + $fields);
        return mp_notices($answer['status'] === 302 ? bts_request($site, '/admin/navigation.php', $owner)['body'] : $answer['body']);
    };
    $labels = ['a sentence in Cyrillic' => 'Как поддержать этот блог и его автора сегодня', 'a long word' => str_repeat('Ж', 79) . 'йцукен', 'emoji' => str_repeat('🌊⛵', 45)];
    $cut = array_map(static fn(string $label): string => mb_substr($label, 0, 80, 'UTF-8'), array_values($labels));
    $said = [];
    foreach ($labels as $label) {
        $said[] = $send('add_custom', ['custom_label' => $label, 'custom_url' => '/stream/']);
    }
    bts_check_same($said, array_fill(0, 3, ['Custom link added to navigation.']), 'After each label is added, ' . implode(', ', array_keys($labels)) . ', Admin says');
    bts_check_same(array_column(mp_listed($site, $owner), 0), array_merge(['Home', 'Feed'], $cut), 'Navigation lists the items that were there, and each label cut at 80 letters');
    bts_check_same(mp_labels(mp_visit($site, '/')['body']), array_merge(['Home', 'Feed'], $cut), 'The public menu');

    // A Page whose title is one of them.
    mp_menu($site, $menu);
    $said = [];
    foreach (array_values($labels) as $number => $title) {
        mp_page($site, 'long-title-' . $number, $title);
        $said[] = $send('add_page', ['page_slug' => 'long-title-' . $number]);
    }
    bts_check_same($said, array_fill(0, 3, ['Page added to navigation.']), 'After each Page with such a title is added, Admin says');
    bts_check_same(mp_labels(mp_visit($site, '/')['body']), array_merge(['Home', 'Feed'], $cut), 'The public menu with the Pages');

    // A label that isn't valid UTF-8, sent with one of the screen's choices changed.
    mp_menu($site, $menu);
    $settings = static fn(): array => (array)bts_run($site, "bts_out([bms_setting('primary_navigation'), bms_setting('primary_navigation_enabled'), bms_setting('public_navigation_account_links_enabled')]);");
    $before = $settings();
    $refused = ['The menu was not saved, and stays as it was: a label or a URL in it has characters this site can\'t store. Type it again, then save.'];
    $changed = ['public_navigation_account_links_enabled' => '1'];
    bts_check_same($send('add_custom', $changed + ['custom_label' => "Broken \xD0", 'custom_url' => '/stream/']), $refused, 'Adding a label that isn\'t valid text says');
    bts_check_same($send('save', $changed + ['nav_label' => ["Broken \xD0", 'Feed'], 'nav_url' => ['/', '/feed.xml'], 'nav_target' => ['_self', '_self']]), $refused, 'Saving the menu with one says');
    bts_check_same($settings(), $before, 'The stored menu and the screen\'s choices then');
    bts_check_same($send('add_custom', $changed + ['custom_label' => 'Broken', 'custom_url' => "/stream/?q=\xD0"]), $refused, 'So does a URL');
    bts_check_same(mp_labels(mp_visit($site, '/')['body']), ['Home', 'Feed'], 'And the public menu');
    bts_run($site, "bms_set_setting('public_navigation_account_links_enabled', '0'); bts_out(true);");
});

bts_section('An address Navigation can\'t use is refused with the reason', static function () use ($site, &$owner): void {
    mp_menu($site, [['Home', '/'], ['Feed', '/feed.xml']]);
    $menu = static fn(): array => array_column((array)json_decode((string)bts_run($site, "bts_out(bms_setting('primary_navigation'));"), true), 'url', 'label');
    /** Sends one of the screen's forms; returns its notices and the page that answers it. */
    $send = static function (array $fields) use ($site, &$owner): array {
        $answer = bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/navigation.php', $owner)['body']), 'primary_navigation_enabled' => '1'] + $fields);
        $html = $answer['status'] === 302 ? bts_request($site, '/admin/navigation.php', $owner)['body'] : $answer['body'];
        return [implode(' ', mp_notices($html)), $html];
    };
    $add = static fn(string $label, string $url): array => $send(['nav_action' => 'add_custom', 'custom_label' => $label, 'custom_url' => $url, 'custom_target' => '_blank']);
    // Each is taken as it was typed.
    $good = ['Call' => 'tel:+1-812-555-0100', 'Text' => 'sms:+18125550100?body=Hi', 'Short' => 'tel:911', 'Write' => 'mailto:jim@example.test', 'Shop' => 'https://www.example.test/shop?a=1#b', 'Port' => 'http://example.test:8080/', 'About' => '/pages/about/', 'No slash' => 'stream/', 'Map' => 'sitemap.xml', 'Top' => '#top', 'Version' => 'v1.2/notes'];
    $said = array_map(static fn(string $label, string $url): string => $add($label, $url)[0], array_keys($good), $good);
    $stored = array_diff_key($menu(), ['Home' => 1, 'Feed' => 1]);
    bts_check(array_unique($said) === ['Custom link added to navigation.'] && $stored === ['No slash' => '/stream/', 'Map' => '/sitemap.xml', 'Version' => '/v1.2/notes'] + $good || $stored == ['No slash' => '/stream/', 'Map' => '/sitemap.xml', 'Version' => '/v1.2/notes'] + $good, 'A phone number, a text message, an email address, a web address and a path are taken as they were typed (' . bts_show($stored) . ')');
    $public = mp_visit($site, '/')['body'];
    bts_check(str_contains($public, '<a href="tel:+1-812-555-0100" target="_blank" rel="noopener">Call</a>') && str_contains($public, '<a href="sms:+18125550100?body=Hi"'), 'Visitors get them so');
    bts_run($site, 'bms_set_setting(\'base_path\', \'/blog\'); bts_out(true);');
    bts_check_same(bts_run($site, "require_once __DIR__ . '/_bonumark_stream/app/renderer.php'; bts_out(array_map('bms_resolve_navigation_url', ['tel:+1-812-555-0100', 'SMS:123', 'tel:911', '/feed.xml']));"), ['tel:+1-812-555-0100', 'SMS:123', 'tel:911', '/blog/feed.xml'], 'On a site in a folder too:');
    bts_run($site, 'bms_set_setting(\'base_path\', \'\'); bts_out(true);');
    $before = $menu();
    $bad = ['example.com' => 'write https://example.com.', 'www.example.com/shop' => 'write https://www.example.com/shop.', 'example.com:8443/x' => 'write https://example.com:8443/x.', 'käse.example' => 'write https://käse.example.', '//cdn.example/x' => 'such as https://cdn.example/x.',
        'jim@example.com' => 'write mailto:jim@example.com.', '+1 812 555 0100' => 'write tel:+1 812 555 0100.', '../up/' => 'It can’t have ./ or ../ in it.', '/a/../b' => 'It can’t have ./ or ../ in it.', 'https://' => 'no whole web address', 'https:example.com' => 'no whole web address',
        'xmpp:a@example.test' => 'starts with xmpp:', 'matrix:u/a:example.test' => 'starts with matrix:', 'javascript:alert(1)' => 'starts with javascript:', 'JavaScript:alert(1)' => 'starts with JavaScript:', "java\tscript:alert(1)" => 'one line, without tabs', 'data:text/html,x' => 'starts with data:', '#a b' => 'no spaces', 'tel:' => 'Nothing comes after tel:'];
    $wrong = [];
    foreach ($bad as $url => $reason) {
        [$said, $html] = $add('Typed & kept', $url);
        $form = bts_form_fields($html, 'name="custom_url"');
        $kept = [$form['custom_label'], $form['custom_url'], $form['custom_target']] === ['Typed & kept', str_replace("\t", "\t", $url), '_blank'];
        if (!str_starts_with($said, 'The link was not added: this address can’t be used.') || !str_contains($said, $reason) || !$kept) {
            $wrong[$url] = [$said, $form['custom_url'] ?? null];
        }
    }
    bts_check($wrong === [] && $menu() === $before, 'Anything else is refused with the reason, and the form keeps the label, the address and the choice (' . bts_show($wrong) . ')');
    // The menu's own form: nothing is saved, and it comes back as it was sent.
    $items = ['nav_label' => ['Home, renamed', 'Feed', 'Call'], 'nav_url' => ['/', 'feeds.example.com', 'tel:+1-812-555-0100'], 'nav_target' => ['_self', '_blank', '_self'], 'nav_source' => ['custom', 'custom', 'custom'], 'nav_object_type' => ['', '', ''], 'nav_object_slug' => ['', '', '']];
    foreach (['save', 'move-down:0'] as $action) {
        [$said, $html] = $send(['nav_action' => $action, 'public_navigation_account_links_enabled' => '1'] + $items);
        preg_match_all('#name="nav_(label|url)\[\]" value="([^"]*)"#', $html, $fields);
        bts_check(str_starts_with($said, 'The menu was not saved: the address of “Feed” can’t be used. For another site, write https://feeds.example.com.') && $menu() === $before
            && $fields[2] === ['Home, renamed', '/', 'Feed', 'feeds.example.com', 'Call', 'tel:+1-812-555-0100'] && preg_match('#name="public_navigation_account_links_enabled" value="1" checked#', $html) === 1,
            'Pressed ' . $action . ', the menu\'s form is refused as a whole and comes back as it was sent (' . $said . ')');
    }
    // With two such addresses, Remove on one names the other, and the form
    // comes back without the first, so that Remove on the other is enough.
    [$said, $html] = $send(['nav_action' => 'remove:2', 'nav_url' => ['/', 'feeds.example.com', 'calls.example.com']] + $items);
    preg_match_all('#name="nav_(label|url)\[\]" value="([^"]*)"#', $html, $fields);
    bts_check(str_starts_with($said, 'The menu was not saved: the address of “Feed” can’t be used.') && $menu() === $before && $fields[2] === ['Home, renamed', '/', 'Feed', 'feeds.example.com'], 'Remove on one of two items with such an address names the other, and takes the one off the form (' . $said . ')');
    [$said] = $send(['nav_action' => 'remove:1'] + $items);
    bts_check(str_starts_with($said, 'Navigation updated.') && $menu() === ['Home, renamed' => '/', 'Call' => 'tel:+1-812-555-0100'], 'Remove on the item with that address takes it off (' . $said . ', ' . bts_show($menu()) . ')');
    // What the menu has already stays, whatever it is.
    bts_run($site, <<<'PHP'
        bms_set_setting('primary_navigation', json_encode([['label' => 'Home', 'url' => '/', 'source' => 'custom'], ['label' => 'Old', 'url' => '/example.com', 'source' => 'custom'], ['label' => 'Older', 'url' => 'xmpp:a@example.test', 'source' => 'custom'], ['label' => 'Oldest', 'url' => 'http://', 'source' => 'custom']]));
        bts_out(true);
        PHP);
    $form = bts_request($site, '/admin/navigation.php', $owner)['body'];
    preg_match_all('#name="nav_url\[\]" value="([^"]*)"#', $form, $urls);
    [$said] = $send(['nav_action' => 'save', 'nav_label' => ['Home', 'Old, renamed', 'Older', 'Oldest'], 'nav_url' => array_map('html_entity_decode', $urls[1]), 'nav_target' => array_fill(0, 4, '_self')]);
    bts_check(str_starts_with($said, 'Navigation saved.') && $menu()['Old, renamed'] === '/example.com', 'An item that is there already is saved again as it is (' . $said . ', ' . bts_show($menu()) . ')');
});

bts_section('One query for the whole menu', static function () use ($site): void {
    $count = static fn(int $pages): array => (array)bts_run($site, <<<'PHP'
        require_once __DIR__ . '/_bonumark_stream/app/renderer.php';
        $items = [['label' => 'Home', 'url' => '/']];
        for ($number = 1; $number <= $arguments['pages']; $number++) {
            $items[] = ['label' => 'Page ' . $number, 'url' => '/pages/query-' . $number . '/', 'source' => 'page'];
        }
        bms_save_navigation_items($items);
        bms_public_navigation_items(false);
        $asked = static fn(): int => (int)$pdo->query("SHOW SESSION STATUS LIKE 'Com_select'")->fetch(PDO::FETCH_NUM)[1];
        $before = $asked();
        $shown = count(bms_public_navigation_items(false));
        bts_out([$asked() - $before, $shown]);
        PHP, ['pages' => $pages]);
    [$none] = $count(0);
    [$one] = $count(1);
    [$many, $shown] = $count(60);
    bts_check($one === $none + 1 && $many === $one && $shown === 1, 'A menu of 60 Pages asks the database as often as a menu of one Page, once more than a menu of none (' . $none . ', ' . $one . ', ' . $many . ')');
});

/** The menu of each page in a Static Site Export: the labels, by the page's file. $linked gets the files that name the owner's Profile, and $sitemap its sitemap.xml. */
$exported = static function (string $site, array &$owner, array &$linked = [], string &$sitemap = ''): array {
    $form = bts_request($site, '/admin/export.php', $owner);
    $answer = bts_request($site, '/admin/export.php', $owner, ['csrf_token' => bts_token($form['body']), 'export_kind' => 'static']);
    if (!str_starts_with($answer['body'], 'PK')) {
        return ['no ZIP' => [mp_notices($answer['status'] === 302 ? bts_request($site, '/admin/export.php', $owner)['body'] : $answer['body'])]];
    }
    $file = bts_temp_file('menu-export', '.zip');
    file_put_contents($file, $answer['body']);
    $archive = new ZipArchive();
    bts_expect($archive->open($file) === true, 'The export opens');
    $menus = [];
    for ($index = 0; $index < $archive->numFiles; $index++) {
        $name = (string)$archive->getNameIndex($index);
        if (preg_match('/\.(?:html|xml|xsl|txt)$/', $name) === 1 && str_contains((string)$archive->getFromIndex($index), '/profile/owner')) {
            $linked[] = $name;
        }
        if (str_ends_with($name, '.html')) {
            $menus[$name] = mp_labels((string)$archive->getFromIndex($index));
        }
    }
    $sitemap = (string)$archive->getFromName('static/sitemap.xml');
    $archive->close();
    ksort($menus);
    return $menus;
};

bts_section('The Static Site Export', static function () use ($site, &$owner, $exported): void {
    mp_page($site, 'mooring-rates', 'Mooring rates');
    mp_page($site, 'winter-closing', 'Winter closing', 'draft');
    mp_menu($site, [['Home', '/'], ['Rates', '/pages/mooring-rates/'], ['Winter', '/pages/winter-closing/'], ['Winter, in full', bts_site($site)['base'] . '/pages/winter-closing/']]);
    $visibility = static fn(string $value) => bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "users` SET profile_visibility = '" . $value . "' WHERE username = 'owner'");
    $visibility('public');
    $menus = $exported($site, $owner);
    $files = ['static/index.html', 'static/stream/index.html', 'static/stream/a-post/index.html', 'static/pages/mooring-rates/index.html'];
    bts_check(array_diff($files, array_keys($menus)) === [] && array_unique(array_map('json_encode', $menus)) === [array_key_first($menus) => '["Home","Rates"]'], 'Every page of the export has the menu with the published Page and no other, and no link to the owner\'s Profile, which the export has no page of (' . bts_show($menus) . ')');
    bts_check(in_array('Profile', mp_labels(mp_visit($site, '/')['body']), true), 'On the site itself visitors see that link');
    // With Include public profile URLs on, the site's sitemap lists the
    // Profile, and the export's, made beside it, doesn't.
    bts_run($site, "foreach (['sitemap_enabled', 'sitemap_include_stream_posts', 'sitemap_include_pages', 'sitemap_include_profiles'] as \$key) { bms_set_setting(\$key, '1'); } bts_out(true);");
    $listed = static function (string $xml): array {
        preg_match_all('#<loc>[^<]*?//[^/<]+(/[^<]*)</loc>#', $xml, $match);
        return $match[1];
    };
    $all = $listed(mp_visit($site, '/sitemap.xml')['body']);
    bts_check(in_array('/profile/owner', $all, true) && in_array('/pages/mooring-rates/', $all, true) && count($all) > 4, 'With public profile URLs in it, the site\'s sitemap lists the Profile (' . bts_show($all) . ')');
    $none = [];
    $sitemap = '';
    $exported($site, $owner, $none, $sitemap);
    bts_check_same($listed($sitemap), array_values(array_diff($all, ['/profile/owner'])), 'The export\'s sitemap lists all the rest:');
    bts_check_same($listed(mp_visit($site, '/sitemap.xml')['body']), $all, 'Right after the export the site\'s sitemap lists');
    bts_run($site, "bms_sitemap_changed(); bts_out(true);");
    bts_check_same($listed(mp_visit($site, '/sitemap.xml')['body']), $all, 'and the next one that is made');
    // Private, as the live site shows it to visitors.
    $visibility('private');
    $linked = [];
    $menus = $exported($site, $owner, $linked);
    bts_check(array_diff($files, array_keys($menus)) === [] && array_unique(array_map('json_encode', $menus)) === [array_key_first($menus) => '["Home","Rates"]'], 'While the owner\'s Profile is private, no page\'s menu links to it (' . bts_show($menus) . ')');
    bts_check_same($linked, [], 'The files of the export that name its address');
    bts_check(in_array('Profile', mp_labels(bts_request($site, '/', $owner)['body']), true), 'On the site itself the owner, signed in, goes on seeing that link');
});

bts_section('When the Pages can\'t be read', static function () use ($site, &$owner, $exported): void {
    // The menu's one read asks for a column that isn't there. Nothing else fails.
    $token = bts_token(mp_visit($site, '/account.php')['body']);
    $file = bts_site($site)['root'] . '/_bonumark_stream/app/appearance.php';
    $stored = (string)file_get_contents($file);
    $broken = str_replace("SELECT slug, title, status FROM ' . bms_table('posts')", "SELECT slug, title, status, no_such_column FROM ' . bms_table('posts')", $stored, $replaced);
    if (!bts_check($replaced === 1, 'The menu reads its Pages in one place')) {
        return;
    }
    file_put_contents($file, $broken);
    try {
        foreach (MP_PAGES as $path) {
            $answer = mp_visit($site, $path);
            bts_check($answer['status'] === 503 && str_contains($answer['body'], 'The request could not be completed.') && mp_labels($answer['body']) === ['Home'] && !str_contains($answer['body'], 'winter-closing') && !str_contains($answer['body'], 'mooring-rates'),
                $path . ' answers HTTP 503 with the notice, whose menu names no Page (HTTP ' . $answer['status'] . ', ' . bts_show(mp_labels($answer['body'])) . ')');
        }
        // The owner sees a link to their own private Profile too.
        foreach (['a visitor' => [[], ['Home']], 'the owner' => [$owner, ['Home', 'Profile']]] as $who => [$jar, $labels]) {
            foreach (['/account.php', '/account.php?action=forgot'] as $path) {
                $answer = bts_request($site, $path, $jar);
                bts_check($answer['status'] === 503 && str_contains($answer['body'], 'The request could not be completed.') && mp_labels($answer['body']) === $labels,
                    'So does ' . $path . ' for ' . $who . ' (HTTP ' . $answer['status'] . ', ' . bts_show(mp_labels($answer['body'])) . ')');
            }
        }
        $jar = [];
        $answer = bts_request($site, '/account.php', $jar, ['action' => 'login', 'username' => 'nobody', 'password' => 'not a password', 'csrf_token' => $token]);
        bts_check($answer['status'] === 200 && !str_contains($answer['body'], 'The request could not be completed.') && str_contains($answer['body'], 'Sign in') && mp_labels($answer['body']) === ['Home'],
            'A sign-in that fails is answered as it is, and names no Page (HTTP ' . $answer['status'] . ', ' . bts_show(mp_labels($answer['body'])) . ')');
        $menus = $exported($site, $owner);
        bts_check(array_key_first($menus) === 'no ZIP', 'The export stops (' . bts_show($menus) . ')');
        $html = bts_request($site, '/admin/navigation.php', $owner)['body'];
        bts_check(str_contains($html, 'The Pages could not be read, so this list doesn\'t say which items visitors see.') && !str_contains($html, 'Published page<') && count(mp_listed($site, $owner)) === 4, 'Settings -> Navigation lists the items and says that it doesn\'t know which ones visitors see');
        // A menu without a Page needs no such read.
        mp_menu($site, [['Home', '/'], ['Feed', '/feed.xml']]);
        bts_check_same([mp_visit($site, '/')['status'], mp_labels(mp_visit($site, '/')['body'])], [200, ['Home', 'Feed']], 'Home, with a menu that has no Page');
    } finally {
        file_put_contents($file, $stored);
    }
    mp_menu($site, [['Home', '/'], ['Rates', '/pages/mooring-rates/'], ['Winter', '/pages/winter-closing/']]);
    mp_check($site, 'Once they can be read again', ['Home', 'Rates'], ['winter-closing']);
});

bts_section('The site\'s own links while Pages of the menu are hidden', static function () use ($site, &$owner, $exported): void {
    foreach (['about' => 'draft', 'contact' => 'draft', 'now' => 'published'] as $slug => $status) {
        mp_page($site, $slug, ucfirst($slug), $status);
    }
    mp_menu($site, [['Home', '/'], ['About', '/pages/about/'], ['Contact', '/pages/contact/'], ['Now', '/pages/now/'], ['Feed', '/feed.xml'], ['Code', 'https://example.com/code']]);
    $set = static function (string $visibility, string $links) use ($site): void {
        bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "users` SET profile_visibility = '" . $visibility . "' WHERE username = 'owner'");
        bts_pdo()->exec('UPDATE `' . bts_site($site)['prefix'] . "settings` SET setting_value = '" . $links . "' WHERE setting_key = 'public_navigation_account_links_enabled'");
    };
    $set('public', '1');
    mp_check($site, 'With two of its Pages in Drafts', ['Home', 'Now', 'Feed', 'Code', 'Profile', 'Sign in'], ['/pages/about/', '/pages/contact/']);
    bts_check_same(mp_labels(bts_request($site, '/', $owner)['body']), ['Home', 'Now', 'Feed', 'Code', 'Profile', 'Dashboard'], 'The menu the owner sees');
    $menus = $exported($site, $owner);
    bts_check(isset($menus['static/index.html']) && array_unique(array_map('json_encode', $menus)) === [array_key_first($menus) => '["Home","Now","Feed","Code"]'], 'The menu of every page of the export has the same Pages (' . bts_show($menus) . ')');
    $set('private', '0');
});

// Both forms are sent while a connection of the test keeps the settings from
// being written, so each has read what it reads before either writes.
$meet = static function (string $first, bool $saved) use ($site, &$owner): void {
    $second = bts_login($site);
    $settings = '`' . bts_site($site)['prefix'] . 'settings`';
    mp_menu($site, [['Home', '/'], ['Feed', '/feed.xml']]);
    if (!$saved) {
        bts_pdo()->exec("DELETE FROM {$settings} WHERE setting_key = 'primary_navigation'");
    }
    $kinds = $first === 'page' ? ['page', 'custom'] : ['custom', 'page'];
    $jars = [$owner, $second];
    $forms = [];
    foreach ($kinds as $index => $kind) {
        $forms[$index] = ['csrf_token' => bts_token(bts_request($site, '/admin/navigation.php', $jars[$index])['body']), 'primary_navigation_enabled' => '1']
            + ($kind === 'page' ? ['nav_action' => 'add_page', 'page_slug' => 'now'] : ['nav_action' => 'add_custom', 'custom_label' => 'Code', 'custom_url' => 'https://example.com/code']);
    }
    $pdo = bts_pdo();
    if ($saved) {
        $pdo->beginTransaction();
        $pdo->query("SELECT setting_key FROM {$settings} WHERE setting_key = 'primary_navigation' FOR UPDATE")->fetchAll();
    } else {
        $pdo->exec("LOCK TABLES {$settings} READ");
    }
    $sockets = [];
    try {
        foreach ($forms as $index => $form) {
            $sockets[$index] = bts_send($site, '/admin/navigation.php', $jars[$index], $form);
            bts_expect(bts_wait_for_rows($site, $index + 1, ['settings']), 'The ' . ['first', 'second'][$index] . ' waits to write the menu');
        }
    } finally {
        $saved ? $pdo->commit() : $pdo->exec('UNLOCK TABLES');
    }
    foreach ($kinds as $index => $kind) {
        $answer = bts_answer($sockets[$index]);
        $notices = mp_notices(bts_request($site, '/admin/navigation.php', $jars[$index])['body']);
        bts_check($answer['status'] === 302 && $notices === [$kind === 'page' ? 'Page added to navigation.' : 'Custom link added to navigation.'], 'The ' . ['first', 'second'][$index] . ' says ' . bts_show($notices) . ' (HTTP ' . $answer['status'] . ')');
    }
    $labels = array_column(mp_listed($site, $owner), 0);
    $added = array_map(static fn(string $kind): string => $kind === 'page' ? 'Now' : 'Code', $kinds);
    if ($saved) {
        bts_check_same($labels, ['Home', 'Feed', ...$added], 'The menu then');
        return;
    }
    // Both write once the table is free, in either order.
    sort($added);
    $last = array_slice($labels, 1);
    sort($last);
    bts_check_same([array_slice($labels, 0, 1), $last], [['Home'], $added], 'The menu then, with the item a site shows without one,');
};
bts_section('A Page and a custom link added at the same moment, the Page first', static fn() => $meet('page', true));
bts_section('A Page and a custom link added at the same moment, the link first', static fn() => $meet('custom', true));
bts_section('The same on a site that never saved a menu', static fn() => $meet('page', false));

bts_section('A menu with all the items it holds', static function () use ($site, &$owner): void {
    $items = [['Home', '/']];
    for ($number = 2; $number < 100; $number++) {
        $items[] = ['Link ' . $number, '/link-' . $number . '/'];
    }
    mp_menu($site, $items);
    $add = static function (string $kind) use ($site, &$owner): array {
        $form = ['csrf_token' => bts_token(bts_request($site, '/admin/navigation.php', $owner)['body']), 'primary_navigation_enabled' => '1'];
        $answer = bts_request($site, '/admin/navigation.php', $owner, $form + ($kind === 'page' ? ['nav_action' => 'add_page', 'page_slug' => 'now'] : ['nav_action' => 'add_custom', 'custom_label' => $kind, 'custom_url' => '/' . $kind . '/']));
        return mp_notices($answer['status'] === 302 ? bts_request($site, '/admin/navigation.php', $owner)['body'] : $answer['body']);
    };
    $full = ['The menu holds 100 items, and it is full, so nothing was added. Remove an item first.'];
    bts_check_same($add('last'), ['Custom link added to navigation.'], 'The 100th item');
    $labels = array_column(mp_listed($site, $owner), 0);
    bts_check(count($labels) === 100 && end($labels) === 'last', 'The menu has it, and 100 in all (' . count($labels) . ')');
    bts_check_same([$add('one-more'), $add('page')], [$full, $full], 'A 101st, a link and a Page');
    bts_check_same(array_column(mp_listed($site, $owner), 0), $labels, 'The menu then');
    mp_menu($site, array_slice($items, 0, 98));
    bts_check_same($add('page'), ['Page added to navigation.'], 'Once an item is removed');
});

bts_section('What an addition refuses, and what Save writes', static function () use ($site, &$owner): void {
    $now = ['nav_action' => 'add_page', 'page_slug' => 'now', 'primary_navigation_enabled' => '1'];
    bts_pdo()->exec('DELETE FROM `' . bts_site($site)['prefix'] . "settings` WHERE setting_key = 'primary_navigation'");
    $add = static function (array $fields) use ($site, &$owner): array {
        $answer = bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token(bts_request($site, '/admin/navigation.php', $owner)['body'])] + $fields);
        return mp_notices($answer['status'] === 302 ? bts_request($site, '/admin/navigation.php', $owner)['body'] : $answer['body']);
    };
    $stored = static fn(): array => bts_row($site, 'settings', "setting_key = 'primary_navigation'", [], 'setting_key');
    bts_check_same($add(['nav_action' => 'add_custom', 'custom_label' => "Bad \xB1", 'custom_url' => '/x'] + $now), ['The menu was not saved, and stays as it was: a label or a URL in it has characters this site can\'t store. Type it again, then save.'], 'An item that can\'t be stored');
    bts_check($stored() === [] && array_column(mp_listed($site, $owner), 0) === ['Home'], 'The site still has no saved menu, and shows Home');
    bts_check_same([$add($now), $add($now)], [['Page added to navigation.'], ['That page is already in the menu.']], 'The same Page added twice');
    // A screen opened before another browser added an item writes its own list.
    $open = bts_request($site, '/admin/navigation.php', $owner)['body'];
    $add(['nav_action' => 'add_custom', 'custom_label' => 'Later', 'custom_url' => '/later/'] + $now);
    bts_check_same(array_column(mp_listed($site, $owner), 0), ['Home', 'Now', 'Later'], 'The menu with a third item');
    bts_request($site, '/admin/navigation.php', $owner, ['csrf_token' => bts_token($open), 'nav_action' => 'move-up:1', 'primary_navigation_enabled' => '1', 'nav_label' => ['Home', 'Now'], 'nav_url' => ['/', '/pages/now/'], 'nav_target' => ['_self', '_self'], 'nav_source' => ['custom', 'page'], 'nav_object_type' => ['', 'page'], 'nav_object_slug' => ['', 'now']]);
    bts_check_same(array_column(mp_listed($site, $owner), 0), ['Now', 'Home'], 'The menu once Up is pressed on a screen that shows two');
});

bts_finish('Menu Pages test');
