<?php
/**
 * Admin navigation HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * Chrome deletes the commenter's account in the account editor
 * (scripts/admin-navigation-browser-test.cjs): the question comes first,
 * declining it keeps the account, and accepting it deletes the account.
 * Chrome also writes in the Stream composer: Advanced options open from More
 * options, and Save draft and Continue in full editor save drafts. Over HTTP
 * it reads the composer as rendered and checks that no owner screen links the
 * retired new-post route.
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 * The browser part needs Chrome and the playwright-core module (NODE_PATH).
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_navigation_test_active(string $html, string $label, string $current): void
{
    $nav = bts_landmark($html, 'admin-sidebar-nav');
    $links = bts_links($nav);
    bts_expect(array_column($links, 'label') === ['Dashboard', 'Content', 'Media', 'Comments', 'Settings', 'System'], 'Six primary destinations retain their exact order');
    $active = array_values(array_filter($links, static fn(array $link): bool => isset($link['aria-current'])));
    bts_expect(count($active) === 1 && $active[0]['label'] === $label && $active[0]['aria-current'] === $current, $label . ' has the correct ' . $current . ' current state');
    bts_expect(!str_contains($nav, '<details') && !str_contains($nav, 'aria-expanded'), 'Primary navigation is flat native links without disclosure states');
}

/** An XPath over a rendered page, read as a browser reads it. */
function bms_navigation_test_xpath(string $html): DOMXPath
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    return new DOMXPath($document);
}

/** A node's text as a reader sees it, spaces collapsed; '' for no node. */
function bms_navigation_test_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

$site = bts_site_start([
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Navigation Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
require bts_site($site)['root'] . '/_bonumark_stream/app/database.php';
$pdo = bms_db();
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

// Expected destinations are deliberately independent of the navigation model.
$settings = [
    'settings.php', 'settings-writing.php', 'settings-reading.php', 'site-identity.php',
    'theme.php', 'theme-settings.php', 'navigation.php', 'security.php',
    'registration.php', 'mail.php', 'activitypub.php', 'remote-posting.php',
];
$routes = [
    'index.php' => ['Dashboard', 'page'], 'content.php' => ['Content', 'page'],
    'media.php' => ['Media', 'page'], 'comments.php' => ['Comments', 'page'],
    'settings-index.php' => ['Settings', 'page'], 'tools.php' => ['System', 'page'],
    'pages.php' => ['Content', 'location'], 'page-new.php' => ['Content', 'location'],
    'places.php' => ['Content', 'location'], 'place-edit.php' => ['Content', 'location'],
    'analytics.php' => ['Content', 'location'], 'revisions.php' => ['Content', 'location'],
    'media-upload.php' => ['Media', 'location'], 'media-regenerate.php' => ['Media', 'location'],
    'users.php' => ['Comments', 'location'], 'user-new.php' => ['Comments', 'location'],
    'user-edit.php?id=2' => ['Comments', 'location'],
    'theme-details.php?slug=default' => ['Settings', 'location'], 'theme-install.php' => ['Settings', 'location'],
    'system-check.php' => ['System', 'location'], 'scheduled-tasks.php' => ['System', 'location'],
    'export.php' => ['System', 'location'], 'import.php' => ['System', 'location'],
    'import-markdown.php' => ['System', 'location'], 'upgrade.php' => ['System', 'location'],
    'link-recovery.php' => ['System', 'location'], 'editor-recovery.php' => ['System', 'location'], 'help.php' => ['System', 'location'],
];
foreach ($settings as $route) {
    $routes[$route] = ['Settings', 'location'];
}
$pages = [];
foreach ($routes as $route => [$area, $current]) {
    $path = '/admin/' . $route;
    $response = bts_request($site, $path, $guest);
    bts_expect($response['status'] === 302 && str_ends_with((string)parse_url($response['location'], PHP_URL_PATH), '/admin/login.php'), $route . ' redirects an unauthenticated visitor to login');
    $response = bts_request($site, $path, $sessions['commenter']);
    bts_expect($response['status'] === 403 && str_contains($response['body'], 'You do not have permission'), $route . ' rejects a reduced-permission commenter');
    $response = bts_request($site, $path, $sessions['owner']);
    bts_expect($response['status'] === 200, $route . ' renders through its existing direct URL for the owner');
    bms_navigation_test_active($response['body'], $area, $current);
    $pages[$route] = $response['body'];
}
// The shell supplies responsive variants of one global View site utility.
// Visibility is a browser/CSS contract; these HTTP checks preserve all variants
// while rejecting duplicate homepage-view actions in individual page content.
$globalViewClasses = ['admin-topbar-site', 'admin-mobile-site', 'admin-sidebar-view-site'];
foreach (['index.php', 'comments.php', 'activitypub.php', 'pages.php', 'theme.php',
    'theme-details.php?slug=default', 'theme-settings.php', 'site-identity.php',
    'navigation.php', 'settings-reading.php'] as $route) {
    foreach ($globalViewClasses as $class) {
        $links = bts_links($pages[$route], $class);
        bts_expect(count($links) === 1 && $links[0]['href'] === '/'
            && ($links[0]['target'] ?? '') === '_blank'
            && in_array('noopener', explode(' ', $links[0]['rel'] ?? ''), true)
            && str_contains($links[0]['label'], 'opens in a new tab'), $route . ' preserves the ' . $class . ' global utility');
    }
    $duplicates = array_filter(bts_links($pages[$route]), static function (array $link) use ($globalViewClasses): bool {
        return ($link['href'] ?? '') === '/'
            && preg_match('/^View (?:site|stream)(?:$|\s)/i', $link['label']) === 1
            && !array_intersect($globalViewClasses, explode(' ', $link['class'] ?? ''));
    });
    bts_expect($duplicates === [], $route . ' has no page-specific homepage View Site or View Stream action');
}
bts_expect((bool)array_filter(bts_links($pages['settings-writing.php']), static fn(array $link): bool => $link['label'] === 'Stream Composer' && $link['href'] === '/'), 'Writing retains its distinct Stream Composer publishing action');
$welcome = bts_request($site, '/admin/welcome.php', $sessions['owner']);
bts_expect($welcome['status'] === 200 && (bool)array_filter(bts_links($welcome['body']), static fn(array $link): bool => str_contains($link['label'], 'Post from the stream') && $link['href'] === '/'), 'Welcome retains its distinct Post from the stream publishing action');
$index = $pages['settings-index.php'];
$indexLinks = bts_links($index, 'settings-index-link');
bts_expect(array_map(static fn(array $link): string => basename((string)parse_url($link['href'], PHP_URL_PATH)), $indexLinks) === $settings, 'Settings index exposes all twelve existing routes in approved order');
foreach (['Site', 'Access', 'Connections'] as $heading) {
    bts_expect((bool)preg_match('/<h2\b[^>]*>\s*' . $heading . '\s*<\/h2>/', $index), 'Settings index has the ' . $heading . ' heading');
}
// Each destination's description names what it holds: Site identity holds
// the share image too (Work 65H).
$descriptions = [];
preg_match_all('#<a class="settings-index-link" href="[^"]*/([a-z-]+\.php)">.*?<span class="settings-index-description">(.*?)</span>#s', $index, $described, PREG_SET_ORDER);
foreach ($described as $match) {
    $descriptions[$match[1]] = html_entity_decode($match[2], ENT_QUOTES, 'UTF-8');
}
bts_check_same($descriptions['site-identity.php'] ?? null, 'Public title, favicon and share image', 'Settings index\'s description of Site identity');
foreach ($settings as $route) {
    $back = bts_links($pages[$route], 'admin-back-link');
    bts_expect(count($back) === 1 && str_ends_with($back[0]['href'], '/admin/settings-index.php') && str_contains($back[0]['label'], 'Back to Settings'), $route . ' provides a native Back to Settings path');
}
bts_expect(str_contains($pages['settings.php'], 'admin-settings-local-nav'), 'General Settings retains a compact local settings landmark');
bts_expect(!str_contains($pages['activitypub.php'], 'admin-settings-local-nav'), 'ActivityPub retains space for its own section navigation');
foreach (['comments.php', 'users.php', 'user-new.php', 'user-edit.php?id=2'] as $route) {
    $context = bts_links(bts_landmark($pages[$route], 'admin-context-nav'));
    bts_expect(in_array('Comments', array_column($context, 'label'), true) && in_array('Commenter accounts', array_column($context, 'label'), true), $route . ' exposes Comments and Commenter accounts together');
}
$contentLinks = bts_links(bts_landmark($pages['content.php'], 'admin-context-nav'));
foreach (['content.php', 'pages.php', 'places.php', 'analytics.php'] as $route) {
    bts_expect(in_array('/admin/' . $route, array_map(static fn(array $link): string => (string)parse_url($link['href'], PHP_URL_PATH), $contentLinks), true), 'Content provides direct contextual access to ' . $route);
}
bts_expect((bool)array_filter($contentLinks, static fn(array $link): bool => str_contains($link['href'], '?compose=1#stream-composer')), 'Frontend composer remains a secondary Content destination');
bts_expect(!(bool)array_filter(bts_links($pages['content.php'], 'primary-button'), static fn(array $link): bool => str_contains($link['href'], '?compose=1')), 'Content does not promote the frontend composer to a primary Admin action');
bts_check_same(array_values(array_map(static fn(array $link): string => $link['label'] . ' -> ' . $link['href'], array_filter($contentLinks, static fn(array $link): bool => str_contains($link['href'], '?compose=1')))), ['Open Stream composer -> /?compose=1#stream-composer'], 'Content names the Stream composer as the place to write a post');
// No owner screen offers New Stream Post or the retired new-post route; the
// Stream composer is where a post is written.
$retiredNewPost = [];
foreach ($pages + ['welcome.php' => $welcome['body']] as $route => $html) {
    foreach (bts_links($html) as $link) {
        if (strcasecmp($link['label'], 'New Stream Post') === 0 || (string)parse_url($link['href'] ?? '', PHP_URL_PATH) === '/admin/new.php') {
            $retiredNewPost[] = $route . ': ' . $link['label'] . ' -> ' . ($link['href'] ?? '');
        }
    }
    if (preg_match('/<form\b[^>]*\baction="[^"]*\/admin\/new\.php/i', $html) === 1) {
        $retiredNewPost[] = $route . ': a form sent to /admin/new.php';
    }
}
bts_check_same($retiredNewPost, [], 'No owner screen links New Stream Post or the retired new-post route (' . count($pages + ['welcome.php' => '']) . ' screens)');
foreach (['system-check.php', 'scheduled-tasks.php', 'export.php', 'import.php', 'upgrade.php', 'link-recovery.php', 'help.php'] as $route) {
    bts_expect(str_contains($pages['tools.php'], '/admin/' . $route), 'System landing preserves ' . $route);
}
// One System tab, Recovery, holds both recovery screens as its Links and Editor views.
$systemTabs = bts_links(bts_landmark($pages['tools.php'], 'admin-context-nav'));
bts_expect(array_column($systemTabs, 'label') === ['Overview', 'System Check', 'Scheduled tasks', 'Export', 'Import', 'Upgrade', 'Recovery', 'Help'],
    'System has one Recovery tab (' . implode(', ', array_column($systemTabs, 'label')) . ')');
foreach (['link-recovery.php' => ['page', 'Links'], 'editor-recovery.php' => ['location', 'Editor']] as $route => [$current, $view]) {
    $tabs = bts_links(bts_landmark($pages[$route], 'admin-context-nav'));
    $active = array_values(array_filter($tabs, static fn(array $link): bool => isset($link['aria-current'])));
    bts_expect(count($active) === 1 && $active[0]['label'] === 'Recovery' && $active[0]['aria-current'] === $current && str_ends_with($active[0]['href'], '/admin/link-recovery.php'),
        $route . ': the Recovery tab is the current one (' . $current . ')');
    $views = array_map(static fn(array $link): string => $link['label'] . ' ' . (string)parse_url($link['href'], PHP_URL_PATH) . ' ' . ($link['aria-current'] ?? '-'),
        bts_links(bts_landmark($pages[$route], 'recovery-views')));
    bts_expect($views === ['Links /admin/link-recovery.php ' . ($view === 'Links' ? 'page' : '-'), 'Editor /admin/editor-recovery.php ' . ($view === 'Editor' ? 'page' : '-')],
        $route . ': Recovery shows its Links and Editor views, ' . $view . ' current (' . implode('; ', $views) . ')');
    bts_expect(str_contains($pages[$route], '<h1>Recovery</h1>'), $route . ': the screen is titled Recovery');
}
bts_expect(str_contains($pages['help.php'], '/admin/welcome.php'), 'Help preserves discoverable onboarding access');
$primary = bts_landmark($index, 'admin-sidebar-nav');
foreach (['_navigation.php', 'autosave.php', 'scheduled-runner.php', 'media-picker.php', 'quick-post.php', 'stream-like.php', 'places-save.php'] as $support) {
    bts_expect(!str_contains($primary, $support) && !str_contains(implode('', array_column($indexLinks, 'href')), $support), $support . ' is not exposed as a destination');
}
bts_expect(str_contains($index, 'href="#admin-main-content"') && str_contains($index, 'id="admin-main-content"'), 'Skip navigation target remains intact');
preg_match('/<form\b([^>]*class="admin-sidebar-logout"[^>]*)>(.*?)<\/form>/s', $index, $logout);
$logoutAttributes = bts_attributes($logout[1] ?? '');
bts_expect(($logoutAttributes['method'] ?? '') === 'post' && str_ends_with($logoutAttributes['action'] ?? '', '/admin/logout.php') && str_contains($logout[2] ?? '', 'name="csrf_token"'), 'Sign out remains a CSRF-protected POST utility');

$redirect = bts_request($site, '/admin/appearance.php', $sessions['owner']);
bts_expect($redirect['status'] === 302 && str_ends_with($redirect['location'], '/admin/theme.php'), 'Legacy appearance bookmark retains its existing redirect');
$redirect = bts_request($site, '/admin/new.php', $sessions['owner']);
bts_expect($redirect['status'] === 302 && str_ends_with($redirect['location'], '/?compose=1#stream-composer'), 'Legacy new-post bookmark retains the frontend composer redirect');

// Exercise the existing frontend creation path, then open and save its backend editor.
$public = bts_request($site, '/?compose=1', $sessions['owner']);
bts_expect($public['status'] === 200 && !str_contains($public['body'], 'assets/admin-shell.css') && !str_contains($public['body'], 'settings-index-link'), 'Authenticated frontend composer remains isolated from Admin navigation/styles');
preg_match('/name="composer_request_key"\s+value="([^"]+)"/', $public['body'], $requestKey);
bts_expect(isset($requestKey[1]), 'Frontend composer supplies its existing request guard');
// The composer as rendered: beyond the post text and Post, its actions wait
// in the More options menu, and Advanced options start hidden.
$composer = bms_navigation_test_xpath($public['body']);
$composerForm = $composer->query('//form[@id="stream-composer-form"]')->item(0);
$moreMenu = $composerForm === null ? [] : iterator_to_array($composer->query('.//details[@data-stream-more-menu]//button', $composerForm), false);
bts_check_same([
    $composerForm === null ? [] : array_map('bms_navigation_test_text', iterator_to_array($composer->query('.//summary', $composerForm), false)),
    array_map(static fn(DOMElement $button): string => bms_navigation_test_text($button) . ' [' . $button->getAttribute('type') . ' ' . ($button->hasAttribute('data-stream-action') ? $button->getAttribute('data-stream-action') : 'controls ' . $button->getAttribute('aria-controls') . ', expanded ' . $button->getAttribute('aria-expanded')) . ']', $moreMenu),
], [['More options'], ['Save draft [submit draft]', 'Continue in full editor [submit continue]', 'Advanced options [button controls stream-compose-advanced-panel, expanded false]']], 'The composer keeps Save draft, Continue in full editor and Advanced options in its More options menu');
$advancedPanel = $composerForm === null ? null : $composer->query('.//*[@id="stream-compose-advanced-panel"][@data-stream-advanced-panel]', $composerForm)->item(0);
$robotsOptions = [];
foreach ($advancedPanel === null ? [] : $composer->query('.//select[@name="stream_robots"]/option', $advancedPanel) as $option) {
    $robotsOptions[$option->getAttribute('value')] = bms_navigation_test_text($option);
}
bts_check_same([
    $advancedPanel !== null && $advancedPanel->hasAttribute('hidden'),
    $advancedPanel === null ? [] : array_map(static fn(DOMElement $control): string => $control->getAttribute('name'), iterator_to_array($composer->query('.//input[@name] | .//select[@name] | .//textarea[@name]', $advancedPanel), false)),
    $robotsOptions,
], [true, ['stream_title', 'stream_slug', 'stream_description', 'stream_seo_title', 'stream_robots'], ['' => 'Use Stream setting', 'index,follow' => 'Index this post', 'noindex,follow' => 'Noindex this post']], 'Advanced options start hidden and hold the title, slug, description, search title and indexing fields');
bts_check($composer->query('//*[contains(concat(" ", normalize-space(@class), " "), " stream-compose-secondary-actions ")] | //summary[normalize-space()="Advanced"]')->length === 0, 'The composer has no row of secondary actions and no always-visible Advanced control');
$draft = bts_request($site, '/admin/quick-post.php', $sessions['owner'], [
    'csrf_token' => bts_token($public['body']), 'composer_request_key' => html_entity_decode($requestKey[1], ENT_QUOTES, 'UTF-8'),
    'stream_body' => 'Navigation fixture draft body.', 'stream_title' => 'Navigation fixture draft',
    'stream_slug' => 'navigation-fixture-draft', 'stream_submit_action' => 'continue', 'return_to' => $base . '/',
]);
// Admin addresses a post by its id (Work 65F).
$postIdOf = static fn(string $slug, string $type): int => (int)$pdo->query("SELECT id FROM `{$prefix}posts` WHERE slug=" . $pdo->quote($slug) . ' AND post_type=' . $pdo->quote($type) . ' ORDER BY id DESC LIMIT 1')->fetchColumn();
$draftId = $postIdOf('navigation-fixture-draft', 'stream');
bts_expect($draft['status'] === 302 && $draftId > 0 && str_ends_with($draft['location'], '/admin/edit.php?id=' . $draftId), 'Frontend draft creation retains the continue-in-backend path');
$editorPath = '/admin/edit.php?id=' . $draftId;
$editor = bts_request($site, $editorPath, $sessions['owner']);
bts_expect($editor['status'] === 200 && str_contains($editor['body'], 'Navigation fixture draft body.'), 'Backend editor loads the saved draft through its direct URL');
bms_navigation_test_active($editor['body'], 'Content', 'location');
$saved = bts_request($site, $editorPath, $sessions['owner'], [
    'csrf_token' => bts_token($editor['body']), 'type' => 'draft', 'post_id' => (string)$draftId,
    'stream_title' => 'Navigation fixture draft', 'stream_slug' => 'navigation-fixture-draft',
    'body_markdown' => 'Backend saved body.', 'stream_submit_action' => 'save',
]);
$body = $pdo->query("SELECT content_body FROM `{$prefix}posts` WHERE slug='navigation-fixture-draft' AND status='draft'")->fetchColumn();
bts_expect($saved['status'] === 302 && trim((string)$body) === 'Backend saved body.', 'Backend editor preserves real draft save behavior');
$revisions = bts_request($site, '/admin/revisions.php?post_id=' . $draftId, $sessions['owner']);
bts_expect($revisions['status'] === 200 && str_contains($revisions['body'], 'navigation-fixture-draft'), 'Backend revision history remains reachable');
bms_navigation_test_active($revisions['body'], 'Content', 'location');
$page = bts_request($site, '/admin/page-new.php', $sessions['owner'], [
    'csrf_token' => bts_token($pages['page-new.php']), 'page_title' => 'Navigation fixture page',
    'page_slug' => 'navigation-fixture-page', 'body_markdown' => 'Page fixture body.', 'page_submit_action' => 'draft',
]);
$pageId = $postIdOf('navigation-fixture-page', 'page');
bts_expect($page['status'] === 302 && $pageId > 0 && str_ends_with($page['location'], '/admin/page-edit.php?id=' . $pageId), 'Backend Page creation retains its existing form endpoint and redirect');
$pageEditor = bts_request($site, '/admin/page-edit.php?id=' . $pageId, $sessions['owner']);
bts_expect($pageEditor['status'] === 200 && str_contains($pageEditor['body'], 'Page fixture body.'), 'Backend Page editor remains functional');
bms_navigation_test_active($pageEditor['body'], 'Content', 'location');
// Contextual public-object links must survive a cleanup of generic site links.
$publishedPost = bts_request($site, '/admin/publish.php', $sessions['owner'], [
    'csrf_token' => bts_token($editor['body']), 'post_id' => (string)$draftId,
]);
bts_expect($publishedPost['status'] === 302 && str_ends_with($publishedPost['location'], '/admin/edit.php?id=' . $draftId), 'Disposable post publishes for contextual View Post verification');
// Seed the existing disposable Page as published. This tests link rendering,
// not the separately owned Page draft-to-published transition workflow.
$publishedPage = $pdo->prepare("UPDATE `{$prefix}posts` SET status='published', markdown_path='content/pages/published/navigation-fixture-page.md', html_path='pages/navigation-fixture-page/index.html', published_at=UTC_TIMESTAMP() WHERE slug='navigation-fixture-page' AND post_type='page' AND status='draft'");
$publishedPage->execute();
bts_expect($publishedPage->rowCount() === 1, 'Published Page fixture is ready for contextual View Page verification');
foreach ([
    ['/admin/quick-edit.php?id=' . $draftId, 'View Post', '/stream/navigation-fixture-draft/'],
    ['/admin/content.php?status=published', 'View post', '/stream/navigation-fixture-draft/'],
    ['/admin/page-edit.php?id=' . $pageId, 'View Page', '/pages/navigation-fixture-page/'],
    ['/admin/pages.php?status=published', 'View page', '/pages/navigation-fixture-page/'],
] as [$route, $label, $href]) {
    $response = bts_request($site, $route, $sessions['owner']);
    $links = array_filter(bts_links($response['body']), static fn(array $link): bool => strcasecmp($link['label'], $label) === 0 && $link['href'] === $href && ($link['target'] ?? '') === '_blank' && in_array('noopener', explode(' ', $link['rel'] ?? ''), true));
    bts_expect($response['status'] === 200 && $links !== [], $route . ' preserves its contextual ' . $label . ' link to the published object');
}

// Deleting an account asks first. Chrome, under the Admin's real policy,
// declines the question, then accepts it; the database says what happened.
$commenterExists = static fn(): bool => (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}users` WHERE id = 2 AND username = 'commenter'")->fetchColumn() === 1;
bts_expect(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)');
$browser = bts_temp_dir('navigation-browser');
foreach (['decline', 'accept'] as $answer) {
    $run = bts_command(['node', __DIR__ . '/admin-navigation-browser-test.cjs', $base, BTS_OWNER_PASSWORD, '2', 'commenter', $answer, $browser], $browser . '/browser-' . $answer . '.log', 120);
    $result = json_decode((string)@file_get_contents($browser . '/results-' . $answer . '.json'), true) ?: [];
    if (!bts_check($run['status'] === 0 && ($result['forms'] ?? 0) === 1, 'Chrome opens the commenter account editor and asks to delete the account (' . $answer . ($run['timed_out'] ? ', stopped after 120 seconds' : '') . ')')) {
        fwrite(STDOUT, (string)@file_get_contents($browser . '/browser-' . $answer . '.log'));
    }
    $questions = (array)($result['questions'] ?? []);
    bts_expect($questions === ['confirm: Delete this account? This removes the login and reassigns owned records.'], 'Deleting the commenter account asks for confirmation first, once (' . $answer . ': ' . ($questions === [] ? 'no question' : implode(' | ', $questions)) . ')');
    if ($answer === 'decline') {
        bts_expect($commenterExists() && str_ends_with((string)parse_url((string)($result['url'] ?? ''), PHP_URL_PATH), '/admin/user-edit.php'), 'Cancelling the confirmation keeps the commenter account and its editor open');
    } else {
        bts_expect(!$commenterExists() && str_ends_with((string)parse_url((string)($result['url'] ?? ''), PHP_URL_PATH), '/admin/users.php') && str_contains((string)($result['text'] ?? ''), 'Account deleted and owned records reassigned.'), 'Accepting the confirmation deletes the commenter account');
    }
    bts_check(($result['violations'] ?? []) === [], 'Chrome reports no Content Security Policy violation while deleting (' . $answer . ')');
}
// The Stream composer in Chrome: Advanced options open from More options,
// and Save draft and Continue in full editor save through the composer.
$run = bts_command(['node', __DIR__ . '/admin-navigation-browser-test.cjs', $base, BTS_OWNER_PASSWORD, '2', 'commenter', 'composer', $browser], $browser . '/browser-composer.log', 120);
$result = json_decode((string)@file_get_contents($browser . '/results-composer.json'), true) ?: [];
if (!bts_check($run['status'] === 0 && isset($result['composer']['continue']), 'Chrome writes two posts in the Stream composer' . ($run['timed_out'] ? ' (stopped after 120 seconds)' : ''))) {
    fwrite(STDOUT, (string)@file_get_contents($browser . '/browser-composer.log'));
}
$steps = (array)($result['composer'] ?? []);
bts_check_same([$steps['start'] ?? null, $steps['menu'] ?? null, $steps['advanced'] ?? null], [
    ['advanced' => false, 'menu' => false],
    ['items' => ['Save draft', 'Continue in full editor', 'Advanced options'], 'advanced' => false],
    ['advanced' => true, 'expanded' => 'true', 'menu' => false, 'focus' => 'stream_title'],
], 'Chrome finds Advanced options hidden until they are chosen from More options');
$composed = static function (string $slug) use ($pdo, $prefix): array {
    $query = $pdo->prepare("SELECT status, content_body, content_front_matter FROM `{$prefix}posts` WHERE slug = ?");
    $query->execute([$slug]);
    return array_map(static fn(array $row): array => [$row['status'], trim((string)$row['content_body']), (string)((json_decode((string)$row['content_front_matter'], true) ?: [])['robots'] ?? '')], $query->fetchAll(PDO::FETCH_ASSOC));
};
bts_check_same($composed('composer-chrome-draft'), [['draft', 'Composer draft from Chrome.', 'noindex,follow']], 'Save draft saves a draft with the slug and indexing chosen in Advanced options');
$continued = (string)($steps['continue']['url'] ?? '');
bts_check_same([(string)parse_url($continued, PHP_URL_PATH) . '?' . (string)parse_url($continued, PHP_URL_QUERY), trim((string)($steps['continue']['body'] ?? '')), $composed('composer-chrome-continue')], ['/admin/edit.php?id=' . $postIdOf('composer-chrome-continue', 'stream'), 'Composer continue from Chrome.', [['draft', 'Composer continue from Chrome.', '']]], 'Continue in full editor saves a draft and opens it in the editor');
bts_check(($result['violations'] ?? []) === [], 'Chrome reports no Content Security Policy violation in the composer');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Navigation and publishing requests introduce no migrations');

$invalidLogout = bts_request($site, '/admin/logout.php', $sessions['owner'], ['csrf_token' => 'invalid']);
bts_expect($invalidLogout['status'] === 403, 'Sign out rejects an invalid CSRF token');
$stillAuthenticated = bts_request($site, '/admin/settings-index.php', $sessions['owner']);
bts_expect($stillAuthenticated['status'] === 200, 'Rejected sign out preserves the authenticated session');
$validLogout = bts_request($site, '/admin/logout.php', $sessions['owner'], ['csrf_token' => bts_token($stillAuthenticated['body'])]);
bts_expect($validLogout['status'] === 302 && str_ends_with($validLogout['location'], '/admin/login.php'), 'Valid sign out returns to login');
$afterLogout = bts_request($site, '/admin/settings-index.php', $sessions['owner']);
bts_expect($afterLogout['status'] === 302, 'Sign out ends access to the new Settings index');

bts_finish('Admin navigation runtime regression');
