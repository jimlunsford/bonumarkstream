<?php
/**
 * Dead Admin CSS runtime test (Work 57).
 *
 * A rule of the Admin stylesheets is provably dead when all three hold:
 *
 * - no markup can match it: no class, id or attribute it needs appears in the
 *   runtime PHP, JavaScript or JSON (scripts/fixtures/admin-css.php, where a
 *   name built at runtime from a known prefix or suffix counts as present);
 * - Chrome's CSS coverage never sees it match on any Admin screen, at
 *   1440 x 900 and 390 x 844, with disclosures, drawers, dialogs, menus and
 *   editor modes open (scripts/admin-tour-browser.cjs);
 * - nothing uses a custom property it defines.
 *
 * The test tours every Admin screen of disposable installs in Chrome: the
 * Admin with ActivityPub off and on, with mail configured, with an
 * interrupted upgrade, with an upgrade review, and the installer. The tour
 * runs on a copy of the tree in which every literal color of the Admin
 * stylesheets is a sentinel color of its own, so it also records which
 * color declarations are drawn. It checks that:
 *
 * - no Admin rule is provably dead, and Chrome never matched a rule the
 *   static scan finds unmatched (which would make the scan unsound);
 * - every literal color the Admin draws is a color of the Admin palette, the
 *   value of an --admin-* token of assets/admin-shell.css;
 * - the literal color declarations that are neither dead nor drawn on any
 *   toured screen are exactly the listed ones
 *   (scripts/fixtures/admin-css-unproven.json, with why each is left).
 *
 * First it measures the Admin layout in Chrome
 * (scripts/layout-probe-browser.cjs) on a disposable site of the tree itself,
 * not the sentinel copy, seeded with the tour's records, a long draft at a
 * saved place, a long comment, a Page in the Trash, an upgrade review and an
 * import preview. At 1440 x 900, 390 x 844 and the breakpoints between, it
 * checks the computed styles and boxes that the Admin stylesheets and the
 * editor's script produce: the shell and its phone drawer, 44px touch
 * targets, record lists with their headers, mobile labels, status filters
 * and counts, action menu and row action colors, the Media Library,
 * Comments, Accounts, Registration, Appearance, Settings, the operations
 * screens, Local Places, and the editor's writing surface, metadata rail,
 * Location card and phone action dock. Colors are compared with the
 * --admin-* tokens Chrome computes on the page.
 *
 * BMS_ADMIN_CSS_TEST_SOURCE optionally selects the application tree to test,
 * for example a checkout of an earlier commit. BMS_ADMIN_CSS_REPORT
 * optionally names a directory to keep the browser logs and results.
 * Requires Chrome and the playwright-core module (NODE_PATH), and BMS_DB_*
 * with BMS_DB_DANGER_RESET=1.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/admin-tour.php';
require __DIR__ . '/fixtures/admin-css.php';
bts_require_database();

$source = rtrim((string)getenv('BMS_ADMIN_CSS_TEST_SOURCE') ?: dirname(__DIR__), '/');
$keepReport = (string)getenv('BMS_ADMIN_CSS_REPORT') !== '';
$report = rtrim($keepReport ? (string)getenv('BMS_ADMIN_CSS_REPORT') : sys_get_temp_dir() . '/bms-admin-css-' . bin2hex(random_bytes(4)), '/');
@mkdir($report, 0700, true);

if (!bts_check(bts_node_module('playwright-core'), 'Node.js can load playwright-core (set NODE_PATH)')) {
    bts_finish('Dead Admin CSS runtime test');
}

// The Admin layout (Work 62C): what the Admin stylesheets lay out, measured
// in Chrome by scripts/layout-probe-browser.cjs on a disposable site of the
// tree itself, not the sentinel copy, so every color is real. Colors are
// compared with the --admin-* tokens Chrome computes on the page.
bts_section('Admin layout', static function () use ($source, $report): void {
    $site = bat_site('admin', $source);
    try {
        $out = $report . '/layout';
        @mkdir($out, 0700, true);
        // Beyond the tour's records: a draft at a saved place, long enough to
        // reach the tallest writing surface, and an approved comment that is
        // one long word.
        $seeded = (array)bts_run($site, <<<'PHP'
            require_once __DIR__ . '/_bonumark_stream/app/places.php';
            $id = static fn(string $sql): int => (int)$pdo->query($sql)->fetchColumn();
            $owner = $id('SELECT id FROM `' . $prefix . "users` WHERE username = 'owner'");
            $place = $id('SELECT id FROM `' . $prefix . "places` WHERE name = 'Encanto Park'");
            $body = implode("\n\n", array_map(static fn(int $n): string => 'Part ' . $n . ' of a long walk around the park, written to fill the writing surface past its tallest size.', range(1, 120)));
            bms_upsert_database_content(['slug' => 'long-walk', 'title' => 'A long walk', 'description' => '', 'body' => $body, 'date' => '2026-01-13', 'stream_created_at' => '2026-01-13 09:00:00']
                + bms_place_snapshot_fields((array)bms_place_get($place)), 'drafts', 'long-walk.md', $owner);
            $pdo->prepare('INSERT INTO `' . $prefix . "comments` (post_slug, post_id, user_id, parent_id, body, status, created_at, updated_at, approved_at) VALUES ('harbor-walk', ?, ?, NULL, ?, 'approved', '2026-01-12 12:00:00', '2026-01-12 12:00:00', '2026-01-12 12:00:00')")
                ->execute([$id('SELECT id FROM `' . $prefix . "posts` WHERE slug = 'harbor-walk' AND post_type = 'stream'"), $id('SELECT id FROM `' . $prefix . "users` WHERE username = 'robin'"), str_repeat('harborlights', 16)]);
            bts_out(['place' => $place]);
            PHP);
        $owner = bts_login($site);
        // Colophon goes to the Pages Trash, whose actions are Restore and Delete permanently.
        $session = bts_login($site);
        $trashed = bts_request($site, '/admin/page-delete.php', $session, ['csrf_token' => bts_token(bts_request($site, '/admin/pages.php', $session)['body']), 'type' => 'published', 'file' => 'colophon.md']);
        // A second theme, beside Midnight Ledger on Themes.
        foreach (['_bonumark_stream/themes/', 'assets/themes/'] as $folder) {
            mkdir(bts_site($site)['root'] . '/' . $folder . 'second');
            bts_copy_tree(bts_site($site)['root'] . '/' . $folder . 'default', bts_site($site)['root'] . '/' . $folder . 'second');
        }
        $manifest = bts_site($site)['root'] . '/_bonumark_stream/themes/second/theme.json';
        file_put_contents($manifest, json_encode(['slug' => 'second', 'name' => 'Second'] + json_decode((string)file_get_contents($manifest), true)));
        // An upgrade review and an import preview, each in a session of its own.
        $packages = bat_packages($out . '/packages');
        $review = bts_login($site);
        $reviewed = bts_request($site, '/admin/upgrade.php', $review, ['csrf_token' => bts_token(bts_request($site, '/admin/upgrade.php', $review)['body'])],
            ['files' => ['upgrade_zip' => ['tour-newer.zip', 'application/zip', (string)file_get_contents($packages['newer'])]]]);
        $import = bts_login($site);
        $previewed = bts_request($site, '/admin/import.php', $import, ['csrf_token' => bts_token(bts_request($site, '/admin/import.php', $import)['body']), 'import_action' => 'preview', 'import_source' => 'upload'],
            ['files' => ['import_file' => ['tour-import.md', 'text/markdown', (string)file_get_contents($packages['import'])]]]);
        bts_expect((int)($seeded['place'] ?? 0) > 0 && $trashed['status'] === 302 && str_contains($reviewed['body'], 'upgrade-confirm-actions') && str_contains($previewed['body'], 'import-preview-heading'),
            'The layout site holds a long draft at a saved place, a Page in the Trash, an upgrade review and an import preview');

        // The pages Chrome measures: name, address, window size, probes.
        $p = static fn(string $selector, array $properties = [], array $options = []): array => ['selector' => $selector, 'properties' => $properties] + $options;
        $pages = [];
        $add = static function (string $name, string $url, array $size, array $probes, array $extra = []) use (&$pages, $owner): void {
            $pages[] = ['name' => $name, 'url' => $url, 'width' => $size[0], 'height' => $size[1]] + $extra + ['cookies' => $owner, 'probes' => $probes];
        };
        $desktop = [1440, 900];
        $phone = [390, 844];
        // The drawer and the editor's dock move with a transition: measured once it ends.
        $settle = ['pause' => 600];
        $openMenu = static fn(string $record): array => [['click' => $record . ' .content-actions-menu > summary'], ['wait' => '.content-actions-menu[open] .content-actions-menu-panel']];

        $tokens = ['--admin-bg', '--admin-text', '--admin-muted', '--admin-accent', '--admin-accent-text', '--admin-danger', '--admin-border', '--admin-surface-2', '--admin-control-outline', '--admin-sidebar-width'];
        $shell = [
            'body' => $p('body', array_merge($tokens, ['background-color', 'color', 'color-scheme', 'margin-top', 'margin-right', 'margin-bottom', 'margin-left', 'font-family', 'line-height'])),
            'shell' => $p('.admin-shell', ['display', 'grid-template-columns']),
            'sidebar' => $p('.admin-sidebar', ['position', 'visibility']),
            'topbar' => $p('.admin-topbar', ['min-height']),
            'mobileBar' => $p('.admin-mobile-bar', ['display']),
            'menu' => $p('.admin-mobile-menu-button'),
            'site' => $p('.admin-mobile-site'),
            'backdrop' => $p('.admin-sidebar-backdrop'),
            'nav' => $p('.admin-sidebar-nav .admin-nav-link', [], ['each' => true]),
            'utilities' => $p('.admin-sidebar-utilities a', [], ['each' => true]),
            'logout' => $p('.admin-sidebar-logout button'),
            'review' => $p('.dashboard-review-link', [], ['each' => true]),
            'html' => $p('html', [], ['attributes' => ['class']]),
        ];
        $add('shell@1440', '/admin/', $desktop, $shell);
        $add('shell@901', '/admin/', [901, 900], $shell);
        $add('shell@900', '/admin/', [900, 900], $shell, ['actions' => [$settle]]);
        $add('shell@390', '/admin/', $phone, $shell, ['actions' => [$settle]]);
        $add('shell@390-open', '/admin/', $phone, $shell, ['actions' => [$settle, ['click' => '.admin-mobile-menu-button'], ['wait' => '.admin-sidebar-backdrop'], $settle]]);
        $add('shell@390-no-js', '/admin/', $phone, $shell, ['javascript' => false]);

        $content = [
            'workspace' => $p('.admin-content', ['max-width']),
            'header' => $p('.content-record-header', ['display', 'grid-template-columns']),
            'record' => $p('.content-record', ['grid-template-columns']),
            'records' => $p('.content-record', [], ['all' => true]),
            'edit' => $p('.content-record-edit', [], ['each' => true]),
            'summary' => $p('.content-record .content-actions-menu > summary', [], ['each' => true]),
            'search' => $p('.content-search-form input[type="search"]', ['border-top-style', 'border-top-width', 'border-top-color']),
            'searchButton' => $p('.content-search-form button[type="submit"]'),
            'filterRow' => $p('.content-filter', ['flex-wrap', 'overflow-x']),
            'filter' => $p('.content-filter a', [], ['each' => true]),
            'counts' => $p('.content-filter a span', ['font-variant-numeric'], ['each' => true]),
            'menu' => $p('.content-actions-menu[open] .content-action-button', ['color'], ['each' => true]),
        ];
        $add('content@1920', '/admin/content.php', [1920, 1080], $content);
        $add('content@1440', '/admin/content.php', $desktop, $content);
        $add('content@761', '/admin/content.php', [761, 900], $content);
        $add('content@760', '/admin/content.php', [760, 900], $content);
        $add('content@390', '/admin/content.php', $phone, $content);
        $add('content-drafts-menu@1440', '/admin/content.php?status=draft', $desktop, $content, ['actions' => $openMenu('.content-record')]);
        $add('content-published-menu@1440', '/admin/content.php?status=published', $desktop, $content, ['actions' => $openMenu('.content-record')]);
        $add('content-danger-hover@1440', '/admin/content.php?status=published', $desktop, $content, ['actions' => array_merge($openMenu('.content-record'), [['hover' => '.content-actions-menu[open] .danger-link'], ['pause' => 300]])]);

        $pageList = [
            'header' => $p('.content-record-header', ['display', 'grid-template-columns']),
            'record' => $p('.content-record', ['grid-template-columns']),
            'records' => $p('.content-record', [], ['all' => true]),
            'labels' => $p('.content-record .content-record-mobile-label', ['display'], ['each' => true]),
            'path' => $p('.content-record .page-content-record-path', ['color', 'font-size', 'font-family', 'display']),
            'pathLabel' => $p('.content-record .page-content-record-path > span'),
            'pathUrl' => $p('.content-record .page-content-record-path > code', ['color', 'font-size', 'font-family', 'background-color', 'padding-left', 'border-top-width']),
            'origin' => $p('.content-record .page-content-record-origin', ['color', 'font-size']),
            'filterRow' => $p('.content-filter', ['flex-wrap', 'overflow-x']),
            'filter' => $p('.content-filter a', [], ['each' => true]),
            'counts' => $p('.content-filter a span', ['font-variant-numeric'], ['each' => true]),
            'menu' => $p('.content-actions-menu[open] .content-action-button', ['color'], ['each' => true]),
        ];
        $add('pages@1440', '/admin/pages.php', $desktop, $pageList);
        $add('pages@390', '/admin/pages.php', $phone, $pageList);
        $add('pages@320', '/admin/pages.php', [320, 700], $pageList);
        $add('pages-drafts-menu@1440', '/admin/pages.php?status=draft', $desktop, $pageList, ['actions' => $openMenu('.content-record')]);
        $add('pages-trash-menu@1440', '/admin/pages.php?status=trash', $desktop, $pageList, ['actions' => $openMenu('.content-record')]);

        $font = ['font-family', 'font-size', 'font-weight', 'line-height', 'text-transform', 'letter-spacing', 'padding-top', 'padding-right', 'padding-bottom', 'padding-left',
            'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width', 'color'];
        $revisions = [
            'body' => $p('body', ['font-family']),
            'row' => $p('.row-actions', ['font-size']),
            'button' => $p('.row-actions .link-button', $font),
            'link' => $p('.row-actions a', $font),
        ];
        $add('revisions@1440', '/admin/revisions.php?slug=first-light', $desktop, $revisions);
        $add('revisions-hover-button@1440', '/admin/revisions.php?slug=first-light', $desktop, $revisions, ['actions' => [['hover' => '.row-actions .link-button'], ['pause' => 300]]]);
        $add('revisions-hover-link@1440', '/admin/revisions.php?slug=first-light', $desktop, $revisions, ['actions' => [['hover' => '.row-actions a'], ['pause' => 300]]]);

        $media = [
            'grid' => $p('.media-library-grid', ['grid-template-columns', 'column-gap']),
            'card' => $p('.media-library-card'),
            'select' => $p('.media-library-select'),
            'dialog' => $p('[data-media-details-dialog][open]', ['max-height', 'overflow-y']),
            'actions' => $p('[data-media-details-dialog][open] .media-details-actions', ['padding-left', 'padding-right']),
            'actionItems' => $p('[data-media-details-dialog][open] .media-details-actions > *', [], ['each' => true]),
        ];
        $openDetails = ['actions' => [['click' => '[data-media-details-open]'], ['wait' => '[data-media-details-dialog][open]']]];
        $add('media@1440', '/admin/media.php', $desktop, $media);
        $add('media@390', '/admin/media.php', $phone, $media);
        $add('media-details@1440', '/admin/media.php', $desktop, $media, $openDetails);
        $add('media-details@390', '/admin/media.php', $phone, $media, $openDetails);
        $mediaEdit = ['labels' => $p('.media-diagnostic-header > .status-pill', [], ['each' => true]), 'cards' => $p('.media-edit-fields > .media-diagnostic-card', [], ['each' => true]), 'texts' => $p('.media-diagnostic-header > div', [], ['each' => true])];
        $mediaEditWidths = [320, 390, 720, 721, 900, 901, 1024, 1100, 1101, 1180, 1440];
        $photo = '/admin/media-edit.php?id=' . (int)(bts_row($site, 'media', "mime_type = 'image/jpeg' OR mime_type = 'image/png' ")['id'] ?? 0);
        foreach ($mediaEditWidths as $width) {
            $add('media-edit@' . $width, $photo, [$width, 844], $mediaEdit);
        }

        $comments = [
            'records' => $p('.comment-record', ['grid-template-columns'], ['each' => true]),
            'bodies' => $p('.comment-record-body', [], ['each' => true, 'textBox' => true]),
            'filterRow' => $p('.comments-content-filter', ['flex-wrap', 'overflow-x']),
            'filter' => $p('.comments-content-filter .content-filter-link', [], ['each' => true]),
            'counts' => $p('.comments-content-filter .content-filter-count', ['font-variant-numeric', 'display', 'font-weight', 'font-size', 'line-height', 'min-height', 'border-top-left-radius'], ['each' => true]),
            'bulkForm' => $p('.comments-bulk-form', ['display', 'flex-wrap', 'row-gap', 'column-gap', 'flex-grow']),
            'bulkField' => $p('.comments-bulk-field', ['flex-grow', 'flex-basis']),
            'bulkSelect' => $p('.comments-bulk-field select', ['border-top-style', 'border-top-width', 'border-top-color']),
            'openMenu' => $p('.comment-record .content-actions-menu[open]'),
            'openPanel' => $p('.comment-record .content-actions-menu[open] .content-actions-menu-panel', ['position']),
            'openActions' => $p('.comment-record:has(.content-actions-menu[open]) .comment-record-actions'),
        ];
        $add('comments@1440', '/admin/comments.php', $desktop, $comments);
        $add('comments@390', '/admin/comments.php', $phone, $comments);
        $add('comments@320', '/admin/comments.php', [320, 700], $comments);
        $add('comments-menu@390', '/admin/comments.php', $phone, $comments, ['actions' => $openMenu('.comment-record')]);

        $accounts = [
            'header' => $p('.account-record-header', ['display', 'grid-template-columns']),
            'record' => $p('.account-record', ['grid-template-columns']),
            'records' => $p('.account-record', [], ['all' => true]),
            'labels' => $p('.account-record-mobile-label', ['display'], ['each' => true]),
            'pending' => $p('.accounts-pending-summary', ['display', 'flex-wrap', 'column-gap', 'row-gap', 'color', 'font-size']),
            'pendingItems' => $p('.accounts-pending-summary > *', [], ['each' => true]),
            'pendingCounts' => $p('.accounts-pending-summary strong', ['font-variant-numeric', 'color', 'margin-left'], ['each' => true]),
            'counts' => $p('.accounts-content-filter .content-filter-count', ['font-variant-numeric', 'display', 'font-weight', 'font-size', 'line-height', 'min-height', 'border-top-left-radius'], ['each' => true]),
        ];
        $add('users@1440', '/admin/users.php', $desktop, $accounts);
        $add('users@390', '/admin/users.php', $phone, $accounts);

        $registration = [
            'grid' => $p('.registration-workflow-grid', ['display']),
            'header' => $p('.registration-invite-header', ['display']),
            'record' => $p('.registration-invite-record', ['grid-template-columns']),
            'records' => $p('.registration-invite-record', [], ['all' => true]),
            'labels' => $p('.registration-mobile-label', ['display', 'text-transform'], ['each' => true]),
        ];
        $add('registration@1440', '/admin/registration.php', $desktop, $registration);
        $add('registration@390', '/admin/registration.php', $phone, $registration);

        $appearance = [
            'themes' => $p('.appearance-theme-grid', ['grid-template-columns']),
            'identity' => $p('.appearance-identity-layout', ['grid-template-columns']),
            'heading' => $p('.appearance-section-heading', ['display', 'grid-template-columns']),
            'navItem' => $p('.appearance-navigation-item', ['border-top-width', 'border-top-style', 'border-top-color', 'background-color']),
            'navFields' => $p('.appearance-navigation-item-fields', ['grid-template-columns']),
            'facts' => $p('.appearance-active-theme-facts', ['grid-template-columns']),
            'factItems' => $p('.appearance-active-theme-facts > div', ['grid-template-columns'], ['each' => true]),
            'iconTile' => $p('.appearance-favicon-fallback', ['font-size', 'color', 'letter-spacing'], ['textBox' => true]),
        ];
        foreach (['theme' => '/admin/theme.php', 'identity' => '/admin/site-identity.php', 'navigation' => '/admin/navigation.php'] as $name => $url) {
            $add($name . '@1440', $url, $desktop, $appearance);
            $add($name . '@390', $url, $phone, $appearance);
        }
        foreach (['1440' => $desktop, '641' => [641, 900], '640' => [640, 900], '390' => $phone] as $size => $viewport) {
            $add('theme-settings@' . $size, '/admin/theme-settings.php', $viewport, $appearance, ['actions' => [['click' => '.appearance-active-theme-panel > summary']]]);
        }

        // Panels side by side: each screen's rows of two.
        $rows = ['analytics' => ['/admin/analytics.php', '.analytics-settings-grid:not(:last-of-type)', '.analytics-settings-grid:last-of-type'],
            'theme-details' => ['/admin/theme-details.php', '.appearance-theme-detail-layout', '.appearance-detail-record-grid'],
            'theme' => ['/admin/theme.php', '.appearance-theme-grid'],
            'theme-install' => ['/admin/theme-install.php', '.appearance-install-layout'],
            'place-delete' => ['/admin/place-delete.php?id=' . (int)$seeded['place'], '.places-delete-layout']];
        foreach ($rows as $name => $row) {
            $url = array_shift($row);
            $add('panels-' . $name . '@1440', $url, $desktop, array_map(static fn(string $grid): array => $p($grid . ' > .panel', [], ['all' => true]), $row));
        }

        $settings = [
            'grid' => $p('.settings-workflow-grid', ['display']),
            'options' => $p('.settings-option-card', ['grid-template-columns'], ['each' => true]),
            'header' => $p('.settings-record-header', ['display']),
            'token' => $p('.settings-token-record:not(.settings-record-header)', ['grid-template-columns']),
            'tokens' => $p('.settings-token-record:not(.settings-record-header)', [], ['all' => true]),
            'sectionHeader' => $p('.settings-section-header', ['flex-direction']),
            'inlineActions' => $p('.settings-inline-actions', ['display', 'grid-template-columns']),
            'urls' => $p('.settings-technical-value', ['font-size'], ['each' => true, 'textBox' => true]),
        ];
        foreach (['remote-posting' => ['1440' => $desktop, '721' => [721, 900], '720' => [720, 900], '390' => $phone, '320' => [320, 700]],
            'settings-reading' => ['1440' => $desktop, '390' => $phone, '320' => [320, 700]],
            'scheduled-tasks' => ['1440' => $desktop, '721' => [721, 900], '720' => [720, 900], '390' => $phone, '320' => [320, 700]]] as $route => $sizes) {
            foreach ($sizes as $size => $viewport) {
                $add($route . '@' . $size, '/admin/' . $route . '.php', $viewport, $settings);
            }
        }

        $operations = [
            'header' => $p('.system-upgrade-flow > .system-section:last-child .operations-record-header', ['display', 'grid-template-columns']),
            'record' => $p('.system-upgrade-flow > .system-section:last-child .operations-record:not(.operations-record-header)', ['grid-template-columns', 'column-gap', 'padding-top', 'border-top-width', 'border-top-style', 'border-top-color']),
            'records' => $p('.system-upgrade-flow > .system-section:last-child .operations-record:not(.operations-record-header)', [], ['all' => true]),
            'labels' => $p('.system-upgrade-flow > .system-section:last-child .operations-mobile-label', ['display'], ['each' => true]),
            'version' => $p('.system-upgrade-flow > .system-section:last-child .is-version-change'),
            'versionValue' => $p('.system-upgrade-flow > .system-section:last-child .is-version-change strong', ['display', 'flex-wrap', 'column-gap']),
            'panelHeading' => $p('.operations-panel-heading', ['flex-direction']),
            'formActions' => $p('.operations-form-actions', ['display', 'grid-template-columns']),
            'confirm' => $p('.upgrade-confirm-actions', ['display', 'flex-direction', 'align-items']),
            'confirmButtons' => $p('.upgrade-confirm-actions > :is(button, a)', [], ['each' => true]),
            'importHeading' => $p('.import-preview-heading', ['display', 'flex-direction', 'align-items']),
            'importParts' => $p('.import-preview-heading > *', [], ['each' => true]),
            'metrics' => $p('.dashboard-metric-grid', ['grid-template-columns', 'column-gap']),
            'metricCards' => $p('.dashboard-metric-grid > *', [], ['each' => true]),
            'danger' => $p('.operations-danger-zone', ['border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color', 'background-color']),
        ];
        foreach (['1440' => $desktop, '721' => [721, 900], '720' => [720, 900], '390' => $phone] as $size => $viewport) {
            $add('upgrade@' . $size, '/admin/upgrade.php', $viewport, $operations);
        }
        foreach (['1440' => $desktop, '390' => $phone] as $size => $viewport) {
            $add('upgrade-review@' . $size, '/admin/upgrade.php', $viewport, $operations, ['cookies' => $review]);
            $add('import-preview@' . $size, '/admin/import.php', $viewport, $operations, ['cookies' => $import]);
        }
        foreach (['1440' => $desktop, '800' => [800, 900], '390' => $phone] as $size => $viewport) {
            $add('analytics@' . $size, '/admin/analytics.php', $viewport, $operations);
        }

        $places = [
            'header' => $p('.places-record-header', ['display', 'grid-template-columns']),
            'record' => $p('.places-record:not(.places-record-header)', ['grid-template-columns']),
            'records' => $p('.places-record:not(.places-record-header)', [], ['all' => true]),
            'labels' => $p('.places-record .places-mobile-label', ['display'], ['each' => true]),
            'editor' => $p('.places-editor-layout', ['grid-template-columns']),
            'editorParts' => $p('.places-editor-layout > *', [], ['all' => true]),
            'results' => $p('.places-nearby-results', ['display', 'row-gap']),
            'result' => $p('.places-nearby-result', ['display', 'flex-direction'], ['each' => true]),
        ];
        foreach (['1440' => $desktop, '641' => [641, 900], '640' => [640, 900], '390' => $phone] as $size => $viewport) {
            $add('places@' . $size, '/admin/places.php', $viewport, $places);
        }
        $nearby = ['geolocation' => ['latitude' => 33.4740, 'longitude' => -112.0880], 'actions' => [['click' => '[data-places-nearby-find]'], ['wait' => '.places-nearby-results .places-nearby-result']]];
        foreach (['1440' => $desktop, '390' => $phone] as $size => $viewport) {
            $add('place-edit@' . $size, '/admin/place-edit.php?id=' . (int)$seeded['place'], $viewport, $places);
            $add('places-nearby@' . $size, '/admin/places.php', $viewport, $places, $nearby);
        }

        $editor = [
            'form' => $p('.editor-layout-form', [], ['attributes' => ['class']]),
            'surface' => $p('.editor-mode-panel.active .visual-editor', ['max-height']),
            'rail' => $p('.editor-sidebar-column', ['max-height', 'overflow-y']),
            'publish' => $p('.editor-sidebar-column .publish-card', ['position', 'top']),
            'cards' => $p('.editor-sidebar-column > *', ['position'], ['each' => true]),
            'location' => $p('section.editor-location-card', [], ['attributes' => ['aria-label']]),
            'locationDetails' => $p('details.editor-location-card'),
            'headings' => $p('.editor-location-card h3', [], ['each' => true]),
            'toggle' => $p('.editor-location-card [data-side-card-toggle]'),
            'oldHeading' => $p('.editor-location-card .editor-card-heading', ['display']),
            'selected' => $p('.editor-location-card .local-places-selected', ['border-top-left-radius', 'border-top-color', 'border-top-style', 'border-top-width']),
            'dock' => $p('.editor-mobile-action-bar', ['display', 'position', 'opacity', 'visibility'], ['attributes' => ['inert']]),
            'main' => $p('.admin-main', ['padding-bottom']),
            'composer' => $p('.editor-composer-panel', ['padding-bottom']),
            'toolbar' => $p('.visual-toolbar[data-editor-toolbar="visual"]'),
            'publishCard' => $p('.editor-publish-card'),
        ];
        $long = '/admin/edit.php?type=drafts&file=long-walk.md';
        $short = '/admin/edit.php?type=drafts&file=draft-untitled.md';
        $controls = ['click' => '[data-screen-controls-toggle]'];
        $add('editor-long@1440', $long, $desktop, $editor);
        // Opened by its toggle, or by its summary were it a disclosure, so that a
        // disclosure fails the Location checks below rather than this page.
        $add('editor-long-location@1440', $long, $desktop, $editor, ['actions' => [['click' => '.editor-location-card [data-side-card-toggle], details.editor-location-card > summary'], ['pause' => 300]]]);
        $add('editor-long-scrolled@1440', $long, $desktop, $editor, ['actions' => [['scroll' => 0, 'y' => 600], ['pause' => 300]]]);
        $add('editor-long-single@1440', $long, $desktop, $editor, ['actions' => [$controls, ['select' => '[data-screen-layout]', 'value' => 'single']]]);
        $add('editor@1440', $short, $desktop, $editor);
        $add('editor@900', $short, [900, 900], $editor);
        $add('editor@390', $short, $phone, $editor, ['actions' => [$settle]]);
        // The dock at 390 x 844: its zone ends 74px above the bottom (its
        // height, at least 68px, and 6px), the Publish card counts as in view
        // above the bottom 72px, and from a quarter of it in view.
        $toolbar = '.visual-toolbar[data-editor-toolbar="visual"]';
        $add('editor-dock-reserve@390', $short, $phone, $editor, ['actions' => [['reveal' => $toolbar, 'block' => 'end'], $settle]]);
        $add('editor-dock-shown@390', $short, $phone, $editor, ['actions' => [['place' => $toolbar, 'edge' => 'bottom', 'y' => 700], $settle]]);
        $add('editor-dock-zone@390', $short, $phone, $editor, ['actions' => [['place' => $toolbar, 'edge' => 'bottom', 'y' => 800], $settle]]);
        $add('editor-dock-publish@390', $short, $phone, $editor, ['actions' => [['reveal' => '.editor-publish-card', 'block' => 'center'], $settle]]);
        $add('editor-dock-sliver@390', $short, $phone, $editor, ['actions' => [['place' => '.editor-publish-card', 'y' => 724], $settle]]);
        $add('editor-dock-zoom@390', $short, $phone, $editor, ['actions' => [['place' => $toolbar, 'edge' => 'bottom', 'y' => 700], $settle, ['zoom' => 2], $settle]]);

        file_put_contents($out . '/pages.json', json_encode($pages, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $run = bts_command(['node', __DIR__ . '/layout-probe-browser.cjs', bts_site($site)['base'], $out, $out . '/pages.json'], $out . '/browser.log', 900);
        $results = json_decode((string)@file_get_contents($out . '/layout-results.json'), true);
        $results = is_array($results) ? $results : ['pages' => [], 'errors' => ['no results']];
        $failedPages = array_merge((array)($results['errors'] ?? []), array_values(array_diff(array_column($pages, 'name'), array_keys((array)$results['pages']))));
        foreach ((array)$results['pages'] as $name => $measured) {
            if ((int)($measured['status'] ?? 0) !== 200 || ($measured['actionErrors'] ?? []) !== []) {
                $failedPages[] = $name . ': HTTP ' . (int)($measured['status'] ?? 0) . ' ' . implode(' ', (array)($measured['actionErrors'] ?? []));
            }
        }
        bts_expect($run['status'] === 0 && $failedPages === [], 'Chrome measured every Admin layout page (' . count($pages) . ' pages'
            . ($failedPages === [] ? '' : '; ' . implode('; ', array_slice(array_unique($failedPages), 0, 5)) . '; see ' . $out . '/browser.log') . ')');

        // What Chrome measured, and helpers to read it.
        $probe = static fn(string $page, string $name): array => (array)($results['pages'][$page]['values'][$name] ?? []);
        $css = static fn(string $page, string $name, string $property): string => (string)($results['pages'][$page]['values'][$name]['values'][$property] ?? '');
        $box = static fn(array $measured): array => (array)($measured['box'] ?? []) + ['top' => 0.0, 'bottom' => 0.0, 'left' => 0.0, 'right' => 0.0, 'width' => 0.0, 'height' => 0.0];
        $items = static fn(string $page, string $name): array => array_values((array)($results['pages'][$page]['values'][$name]['items'] ?? []));
        $boxes = static fn(string $page, string $name): array => array_values((array)($results['pages'][$page]['values'][$name]['boxes'] ?? []));
        $window = static fn(string $page): array => (array)($results['pages'][$page]['document'] ?? []) + ['scrollWidth' => 0, 'innerWidth' => 0, 'innerHeight' => 0, 'scrollX' => 0, 'scrollY' => 0];
        $near = static fn(float $actual, float $expected, float $tolerance = 1.0): bool => abs($actual - $expected) <= $tolerance;
        // The grid tracks of a computed grid-template-columns, without the empty ones auto-fit collapses.
        $tracks = static function (string $columns): array {
            preg_match_all('/(\d+(?:\.\d+)?)px/', $columns, $found);
            return array_values(array_filter(array_map('floatval', $found[1]), static fn(float $track): bool => $track > 0.5));
        };
        // A token's color as Chrome computes colors: #rrggbb or #rgb as rgb(r, g, b).
        $token = static function (string $name) use ($css): string {
            $value = strtolower($css('shell@1440', 'body', $name));
            if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $value, $short) === 1) {
                $value = '#' . $short[1] . $short[1] . $short[2] . $short[2] . $short[3] . $short[3];
            }
            return preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})$/', $value, $hex) === 1
                ? 'rgb(' . hexdec($hex[1]) . ', ' . hexdec($hex[2]) . ', ' . hexdec($hex[3]) . ')' : 'token ' . $name . ' unset';
        };
        $check = static fn(array $problems, string $label): bool => bts_check($problems === [], $label . ($problems === [] ? '' : ' (' . implode('; ', array_slice($problems, 0, 6)) . ')'));
        $same = static function (array &$problems, string $page, string $name, string $property, string $expected) use ($css): void {
            $actual = $css($page, $name, $property);
            if ($actual !== $expected) {
                $problems[] = $page . ' ' . $name . ' ' . $property . ' ' . ($actual === '' ? 'missing' : $actual);
            }
        };
        $want = static function (array &$problems, bool $ok, string $what): void {
            if (!$ok) {
                $problems[] = $what;
            }
        };
        // Every element of a list lies inside the window, and the page does not scroll sideways.
        $fits = static function (array &$problems, string $page, array $parts) use ($window): void {
            $document = $window($page);
            if ((float)$document['scrollWidth'] > (float)$document['innerWidth'] + 0.5 || (float)$document['innerWidth'] < 100) {
                $problems[] = $page . ' scrolls sideways (' . $document['scrollWidth'] . ' > ' . $document['innerWidth'] . ')';
            }
            foreach ($parts as $part) {
                if ((float)($part['left'] ?? 0) < -0.5 || (float)($part['right'] ?? 0) > (float)$document['innerWidth'] + 0.5) {
                    $problems[] = $page . ' has a part outside the window (' . round((float)($part['left'] ?? 0)) . '..' . round((float)($part['right'] ?? 0)) . ')';
                    return;
                }
            }
        };
        $visibleItems = static fn(array $list): array => array_values(array_filter($list, static fn(array $item): bool => (bool)($item['visible'] ?? false)));

        // Edit Media fits the window, and each label its card, beside or below the text.
        $problems = [];
        foreach ($mediaEditWidths as $width) {
            $page = 'media-edit@' . $width;
            [$labels, $cards, $texts] = array_map(static fn(string $name): array => array_column($items($page, $name), 'box'), ['labels', 'cards', 'texts']);
            $fits($problems, $page, array_merge($labels, $cards));
            $want($problems, count($labels) === 2 && count($cards) === 2 && count($texts) === 2, $page . ' has ' . count($labels) . ' labels');
            foreach ($labels as $index => $label) {
                $want($problems, (float)$label['right'] <= (float)($cards[$index]['right'] ?? 0) + 0.5 && (float)($texts[$index]['width'] ?? 0) >= 150, $page . ' has a label past its card, or little room for its text');
            }
        }
        $check($problems, 'Edit Media fits the window at ' . count($mediaEditWidths) . ' widths from 320 to 1440 pixels');

        // The shell.
        $problems = [];
        foreach (['shell@1440', 'shell@390'] as $page) {
            $same($problems, $page, 'body', 'background-color', $token('--admin-bg'));
            $same($problems, $page, 'body', 'color', $token('--admin-text'));
            $want($problems, str_contains($css($page, 'body', 'color-scheme'), 'dark'), $page . ' color-scheme ' . $css($page, 'body', 'color-scheme'));
            foreach (['margin-top', 'margin-right', 'margin-bottom', 'margin-left'] as $margin) {
                $same($problems, $page, 'body', $margin, '0px');
            }
            $same($problems, $page, 'body', 'line-height', '24px');
            $want($problems, str_starts_with($css($page, 'body', 'font-family'), 'system-ui'), $page . ' font ' . $css($page, 'body', 'font-family'));
        }
        $check($problems, 'The Admin page takes the shell base: the --admin-bg background, --admin-text text, a dark color scheme, no margin, system-ui type at 1.5 line height');
        $check($css('shell@1440', 'body', '--admin-bg') === '#000000' && $css('shell@1440', 'body', 'background-color') === 'rgb(0, 0, 0)' ? [] : ['--admin-bg ' . $css('shell@1440', 'body', '--admin-bg') . ', background ' . $css('shell@1440', 'body', 'background-color')],
            'The Admin page is pure black (--admin-bg #000000)');
        $problems = [];
        $want($problems, $token('--admin-control-outline') !== 'token --admin-control-outline unset', '--admin-control-outline is unset');
        foreach ([['content@1440', 'search'], ['comments@1440', 'bulkSelect']] as [$page, $name]) {
            $same($problems, $page, $name, 'border-top-style', 'solid');
            $same($problems, $page, $name, 'border-top-width', '1px');
            $same($problems, $page, $name, 'border-top-color', $token('--admin-control-outline'));
        }
        $check($problems, 'Admin form fields are outlined in the --admin-control-outline token');
        $sidebar = $box($probe('shell@1440', 'sidebar'));
        $check($near((float)$sidebar['width'], 224.0, 0.5) && $css('shell@1440', 'body', '--admin-sidebar-width') === '224px' && ($tracks($css('shell@1440', 'shell', 'grid-template-columns'))[0] ?? 0.0) === 224.0 ? []
            : ['sidebar ' . $sidebar['width'] . 'px, token ' . $css('shell@1440', 'body', '--admin-sidebar-width') . ', columns ' . $css('shell@1440', 'shell', 'grid-template-columns')],
            'The desktop sidebar is 224px wide, the --admin-sidebar-width token, and the shell grid gives it its first column');
        $problems = [];
        $sidebar = $box($probe('shell@901', 'sidebar'));
        $want($problems, ($probe('shell@901', 'sidebar')['visible'] ?? false) && $near((float)$sidebar['left'], 0.0, 0.5) && $near((float)$sidebar['width'], 224.0, 0.5), 'shell@901 sidebar at ' . $sidebar['left'] . ', ' . $sidebar['width'] . 'px wide');
        $same($problems, 'shell@901', 'shell', 'display', 'grid');
        $same($problems, 'shell@901', 'mobileBar', 'display', 'none');
        $check($problems, 'From 901px up the sidebar stands in place beside the workspace, with no phone bar');
        $problems = [];
        foreach (['shell@900', 'shell@390'] as $page) {
            $sidebar = $box($probe($page, 'sidebar'));
            $same($problems, $page, 'sidebar', 'position', 'fixed');
            $same($problems, $page, 'sidebar', 'visibility', 'hidden');
            $want($problems, (float)$sidebar['right'] <= 0.5 && (float)$sidebar['width'] > 0, $page . ' closed drawer spans ' . round((float)$sidebar['left'], 1) . '..' . round((float)$sidebar['right'], 1));
            $want($problems, ($probe($page, 'mobileBar')['visible'] ?? false) === true, $page . ' has no phone bar');
        }
        $check($problems, 'At 900px and on a phone the closed sidebar is a hidden drawer, wholly outside the window');
        $problems = [];
        $sidebar = $box($probe('shell@390-open', 'sidebar'));
        $backdrop = $box($probe('shell@390-open', 'backdrop'));
        $same($problems, 'shell@390-open', 'sidebar', 'visibility', 'visible');
        $want($problems, $near((float)$sidebar['left'], 0.0, 0.5) && (float)$sidebar['right'] <= 390.5 && ($probe('shell@390-open', 'sidebar')['onTop'] ?? false) === true, 'open drawer at ' . round((float)$sidebar['left'], 1) . '..' . round((float)$sidebar['right'], 1));
        $want($problems, ($probe('shell@390-open', 'backdrop')['visible'] ?? false) && $near((float)$backdrop['width'], 390.0) && $near((float)$backdrop['height'], 844.0), 'backdrop ' . $backdrop['width'] . 'x' . $backdrop['height']);
        $check($problems, 'On a phone the menu button slides the drawer in from the left edge, over a backdrop that covers the window');
        $problems = [];
        $sidebar = $box($probe('shell@390-no-js', 'sidebar'));
        $want($problems, !str_contains((string)($probe('shell@390-no-js', 'html')['attributes']['class'] ?? ''), 'admin-js-ready'), 'the page ran its script');
        $same($problems, 'shell@390-no-js', 'sidebar', 'position', 'static');
        $same($problems, 'shell@390-no-js', 'sidebar', 'visibility', 'visible');
        $want($problems, $near((float)$sidebar['left'], 0.0, 0.5) && $near((float)$sidebar['width'], 390.0), 'sidebar at ' . $sidebar['left'] . ', ' . $sidebar['width'] . 'px wide');
        $check($problems, 'Without JavaScript the phone sidebar stays in the page as a full-width block, not a drawer');
        $problems = [];
        $targets = [];
        foreach (['shell@390' => ['menu', 'site'], 'shell@390-open' => ['logout'], 'content@390' => ['search', 'searchButton']] as $page => $names) {
            foreach ($names as $name) {
                $targets[] = [$page . ' ' . $name, $box($probe($page, $name))];
            }
        }
        foreach (['shell@390' => ['review'], 'shell@390-open' => ['nav', 'utilities'], 'content@390' => ['edit', 'summary', 'filter']] as $page => $names) {
            foreach ($names as $name) {
                $list = $items($page, $name);
                $want($problems, $list !== [], $page . ' ' . $name . ' missing');
                foreach ($list as $index => $item) {
                    $targets[] = [$page . ' ' . $name . ' ' . ($index + 1), $box($item)];
                }
            }
        }
        foreach ($targets as [$what, $target]) {
            $want($problems, (float)$target['height'] >= 43.5, $what . ' is ' . round((float)$target['height'], 1) . 'px tall');
        }
        $want($problems, (float)$box($probe('shell@390', 'menu'))['width'] >= 43.5, 'the menu button is ' . $box($probe('shell@390', 'menu'))['width'] . 'px wide');
        $check($problems, 'On a phone the Admin touch targets are at least 44px tall: menu, site link, drawer links, review links, search, record actions and filters');
        $check($css('shell@1440', 'topbar', 'min-height') === '64px' && (float)$box($probe('shell@1440', 'topbar'))['height'] >= 63.5 ? []
            : ['min-height ' . $css('shell@1440', 'topbar', 'min-height') . ', ' . $box($probe('shell@1440', 'topbar'))['height'] . 'px tall'],
            'The desktop top bar is at least 64px tall');

        // Content (Stream Posts).
        $firstActions = static function (string $page) use ($items, $box): array {
            return [$box($items($page, 'edit')[0] ?? []), $box($items($page, 'summary')[0] ?? [])];
        };
        $problems = [];
        $same($problems, 'content@1440', 'header', 'display', 'grid');
        $want($problems, count($tracks($css('content@1440', 'record', 'grid-template-columns'))) === 5 && $tracks($css('content@1440', 'header', 'grid-template-columns')) === $tracks($css('content@1440', 'record', 'grid-template-columns')),
            'header ' . $css('content@1440', 'header', 'grid-template-columns') . ' over records ' . $css('content@1440', 'record', 'grid-template-columns'));
        [$edit, $actions] = $firstActions('content@1440');
        $want($problems, (float)$edit['width'] > 0 && $near((float)$actions['left'], (float)$edit['left']) && $near((float)$actions['top'] - (float)$edit['bottom'], 4.0),
            'Edit at ' . round((float)$edit['left']) . ',' . round((float)$edit['top']) . ', Actions at ' . round((float)$actions['left']) . ',' . round((float)$actions['top']));
        $check($problems, 'On a desktop, Content lists posts as five-column rows under a matching record header, with Edit above Actions, 4px apart, in the last column');
        $problems = [];
        foreach (['content@760', 'content@390'] as $page) {
            $same($problems, $page, 'header', 'display', 'none');
            $want($problems, count($tracks($css($page, 'record', 'grid-template-columns'))) === 2, $page . ' records ' . $css($page, 'record', 'grid-template-columns'));
            $fits($problems, $page, $boxes($page, 'records'));
            [$edit, $actions] = $firstActions($page);
            $want($problems, (float)$edit['width'] > 0 && $near((float)$actions['left'] - (float)$edit['right'], 8.0) && (float)$actions['top'] < (float)$edit['bottom'] && (float)$edit['top'] < (float)$actions['bottom'],
                $page . ' Edit at ' . round((float)$edit['left']) . '..' . round((float)$edit['right']) . ', Actions at ' . round((float)$actions['left']));
        }
        $check($problems, 'At 760px and on a phone, Content hides the record header and shows two-column record cards that fit the window, with Edit and Actions side by side, 8px apart');
        $problems = [];
        foreach (['content@761' => false, 'content@760' => true, 'content@390' => true] as $page => $narrow) {
            $summaries = $items($page, 'summary');
            $want($problems, $summaries !== [], $page . ' has no Actions buttons');
            foreach ($summaries as $summary) {
                $want($problems, ((float)$box($summary)['width'] >= 91.5) === $narrow, $page . ' Actions button is ' . round((float)$box($summary)['width'], 1) . 'px wide');
            }
        }
        $check($problems, 'From 760px down, each Content Actions button is at least 92px wide; at 761px it is as wide as its label');
        $workspace = $box($probe('content@1920', 'workspace'));
        $check($near((float)$workspace['width'], 1500.0, 0.5) && $css('content@1920', 'workspace', 'max-width') === '1500px' ? [] : ['workspace ' . $workspace['width'] . 'px, max-width ' . $css('content@1920', 'workspace', 'max-width')],
            'On a wide window the Content workspace stops at 1500px');
        // State and destructive actions in the action menus.
        $menuColors = static function (array &$problems, string $page, array $labels) use ($items, $token): void {
            $found = [];
            foreach ($items($page, 'menu') as $item) {
                $text = (string)($item['text'] ?? '');
                $kind = str_contains(' ' . ($item['classes'] ?? '') . ' ', ' danger-link ') ? '--admin-danger' : (str_contains(' ' . ($item['classes'] ?? '') . ' ', ' state-link ') ? '--admin-accent' : '');
                if ($kind === '') {
                    continue;
                }
                $found[] = $text;
                if (($item['values']['color'] ?? '') !== $token($kind)) {
                    $problems[] = $page . ' ' . $text . ' is ' . ($item['values']['color'] ?? 'missing') . ', not ' . $kind;
                }
            }
            foreach ($labels as $label) {
                if (!in_array($label, $found, true)) {
                    $problems[] = $page . ' has no ' . $label . ' action';
                }
            }
        };
        $problems = [];
        $menuColors($problems, 'content-drafts-menu@1440', ['Publish', 'Move to Trash']);
        $menuColors($problems, 'content-published-menu@1440', ['Move to drafts', 'Move to Trash']);
        $check($problems, 'Content action menus draw state actions in the --admin-accent token and destructive actions in the --admin-danger token');
        $hovered = array_values(array_filter($items('content-danger-hover@1440', 'menu'), static fn(array $item): bool => str_contains((string)($item['classes'] ?? ''), 'danger-link')));
        $check(($hovered[0]['values']['color'] ?? '') === $token('--admin-danger') ? [] : ['hovered ' . ($hovered[0]['values']['color'] ?? 'missing')],
            'A hovered destructive action in a Content menu keeps the --admin-danger token');

        // Pages.
        $problems = [];
        $same($problems, 'pages@1440', 'header', 'display', 'grid');
        $want($problems, count($tracks($css('pages@1440', 'record', 'grid-template-columns'))) === 4 && $tracks($css('pages@1440', 'header', 'grid-template-columns')) === $tracks($css('pages@1440', 'record', 'grid-template-columns')),
            'header ' . $css('pages@1440', 'header', 'grid-template-columns') . ' over records ' . $css('pages@1440', 'record', 'grid-template-columns'));
        $want($problems, $items('pages@1440', 'labels') !== [] && $visibleItems($items('pages@1440', 'labels')) === [], 'mobile labels shown on a desktop');
        $check($problems, 'On a desktop, Pages lists four-column records under a matching record header, with the mobile labels hidden');
        $problems = [];
        $same($problems, 'pages@390', 'header', 'display', 'none');
        $want($problems, count($tracks($css('pages@390', 'record', 'grid-template-columns'))) === 1, 'records ' . $css('pages@390', 'record', 'grid-template-columns'));
        $want($problems, $items('pages@390', 'labels') !== [] && count($visibleItems($items('pages@390', 'labels'))) === count($items('pages@390', 'labels')), 'mobile labels hidden on a phone');
        $fits($problems, 'pages@390', $boxes('pages@390', 'records'));
        $check($problems, 'On a phone, Pages hides the record header and stacks each record in one column with its mobile labels');
        // The URL line of a Page record, and the origin line of a Page in the Trash.
        $problems = [];
        $same($problems, 'pages@1440', 'path', 'color', $token('--admin-muted'));
        $same($problems, 'pages@1440', 'path', 'font-size', '13px');
        $same($problems, 'pages@1440', 'path', 'display', 'grid');
        $pathLabel = $box($probe('pages@1440', 'pathLabel'));
        $pathUrl = $box($probe('pages@1440', 'pathUrl'));
        $want($problems, (float)$pathLabel['height'] > 0 && $near((float)$pathUrl['top'] - (float)$pathLabel['bottom'], 2.0, 0.6) && $near((float)$pathUrl['left'], (float)$pathLabel['left']),
            'URL at ' . round((float)$pathUrl['left']) . ',' . round((float)$pathUrl['top'], 1) . ' under a label at ' . round((float)$pathLabel['left']) . '..' . round((float)$pathLabel['bottom'], 1));
        $want($problems, $css('pages@1440', 'pathUrl', 'font-family') !== '' && $css('pages@1440', 'pathUrl', 'font-family') === $css('pages@1440', 'path', 'font-family'), 'URL font ' . $css('pages@1440', 'pathUrl', 'font-family'));
        $same($problems, 'pages@1440', 'pathUrl', 'font-size', '13px');
        $same($problems, 'pages@1440', 'pathUrl', 'color', $token('--admin-muted'));
        $same($problems, 'pages@1440', 'pathUrl', 'background-color', 'rgba(0, 0, 0, 0)');
        $same($problems, 'pages@1440', 'pathUrl', 'padding-left', '0px');
        $same($problems, 'pages@1440', 'pathUrl', 'border-top-width', '0px');
        $same($problems, 'pages-trash-menu@1440', 'origin', 'color', $token('--admin-muted'));
        $same($problems, 'pages-trash-menu@1440', 'origin', 'font-size', '13px');
        $check($problems, 'A Page record shows its URL in muted 13px text 2px under its label, in the record\'s type without a code box, and a Page in the Trash its origin in the same muted type');
        // A status filter row that wraps: its links are in view, inside the row, and the row does not scroll.
        $filters = static function (array &$problems, string $page) use ($css, $probe, $items, $box, $fits): void {
            $row = $probe($page, 'filterRow');
            $rowBox = $box($row);
            $links = $items($page, 'filter');
            $want = static function (bool $ok, string $what) use (&$problems): void {
                if (!$ok) {
                    $problems[] = $what;
                }
            };
            $want($css($page, 'filterRow', 'flex-wrap') === 'wrap' && $css($page, 'filterRow', 'overflow-x') === 'visible', $page . ' filters ' . $css($page, 'filterRow', 'flex-wrap') . ', overflow ' . $css($page, 'filterRow', 'overflow-x'));
            $want((int)($row['scroll']['width'] ?? 0) <= (int)($row['scroll']['clientWidth'] ?? 0) + 1, $page . ' filter row scrolls (' . ($row['scroll']['width'] ?? 0) . ' > ' . ($row['scroll']['clientWidth'] ?? 0) . ')');
            $want(count($links) >= 3, $page . ' has ' . count($links) . ' filters');
            foreach ($links as $link) {
                $linkBox = $box($link);
                $want(($link['visible'] ?? false) && (float)$linkBox['height'] >= 43.5 && (float)$linkBox['left'] >= (float)$rowBox['left'] - 0.5 && (float)$linkBox['right'] <= (float)$rowBox['right'] + 0.5,
                    $page . ' filter ' . ($link['text'] ?? '') . ' at ' . round((float)$linkBox['left']) . '..' . round((float)$linkBox['right']) . ', ' . round((float)$linkBox['height']) . 'px tall, in a row ' . round((float)$rowBox['left']) . '..' . round((float)$rowBox['right']));
            }
            $fits($problems, $page, array_map($box, $links));
        };
        $problems = [];
        $filters($problems, 'pages@390');
        $filters($problems, 'pages@320');
        $check($problems, 'Pages status filters wrap inside the window on a phone and at 320px, each at least 44px tall');
        $problems = [];
        $menuColors($problems, 'pages-drafts-menu@1440', ['Publish page', 'Move to Trash']);
        $menuColors($problems, 'pages-trash-menu@1440', ['Restore', 'Delete permanently']);
        $check($problems, 'Page action menus draw state actions in the --admin-accent token and destructive actions in the --admin-danger token');

        // Row actions on Revisions.
        $problems = [];
        foreach (['button', 'link'] as $name) {
            $want($problems, $css('revisions@1440', $name, 'font-family') !== '' && $css('revisions@1440', $name, 'font-family') === $css('revisions@1440', 'body', 'font-family'), $name . ' font ' . $css('revisions@1440', $name, 'font-family'));
            $same($problems, 'revisions@1440', $name, 'font-size', $css('revisions@1440', 'row', 'font-size'));
            $same($problems, 'revisions@1440', $name, 'font-weight', '500');
            $same($problems, 'revisions@1440', $name, 'text-transform', 'none');
            foreach (['padding-top', 'padding-right', 'padding-bottom', 'padding-left', 'border-top-width', 'border-right-width', 'border-bottom-width', 'border-left-width'] as $property) {
                $same($problems, 'revisions@1440', $name, $property, '0px');
            }
        }
        $check($problems, 'Revisions row actions take the row font at weight 500, with no padding and no border');
        $problems = [];
        foreach (['button' => 'revisions-hover-button@1440', 'link' => 'revisions-hover-link@1440'] as $name => $hover) {
            $rest = $box($probe('revisions@1440', $name));
            $hovered = $box($probe($hover, $name));
            $want($problems, (float)$rest['width'] > 0 && $near((float)$hovered['width'], (float)$rest['width'], 0.1) && $near((float)$hovered['height'], (float)$rest['height'], 0.1),
                $name . ' box ' . round((float)$rest['width'], 1) . 'x' . round((float)$rest['height'], 1) . ' becomes ' . round((float)$hovered['width'], 1) . 'x' . round((float)$hovered['height'], 1));
            foreach ($font as $property) {
                if ($property !== 'color') {
                    $want($problems, $css($hover, $name, $property) === $css('revisions@1440', $name, $property), $name . ' ' . $property . ' ' . $css('revisions@1440', $name, $property) . ' becomes ' . $css($hover, $name, $property));
                }
            }
        }
        $check($problems, 'Hovering a Revisions row action leaves its box and font unchanged');
        $problems = [];
        $want($problems, str_contains((string)($probe('revisions@1440', 'button')['classes'] ?? ''), 'state-link'), 'the first row action is ' . ($probe('revisions@1440', 'button')['text'] ?? 'missing') . ', not a state action');
        $same($problems, 'revisions@1440', 'button', 'color', $token('--admin-accent'));
        $same($problems, 'revisions-hover-button@1440', 'button', 'color', $token('--admin-text'));
        $check($problems, 'The Revisions Restore actions are drawn in the --admin-accent token, and in the --admin-text token when hovered');

        // The Media Library.
        $problems = [];
        foreach (['media@1440' => '20px', 'media@390' => '16px'] as $page => $gap) {
            $grid = $box($probe($page, 'grid'));
            $columns = $tracks($css($page, 'grid', 'grid-template-columns'));
            $expected = max(1, (int)floor(((float)$grid['width'] + (float)$gap) / (208 + (float)$gap)));
            $want($problems, count($columns) === $expected && min($columns ?: [0]) >= 207.5 && $css($page, 'grid', 'column-gap') === $gap,
                $page . ' grid ' . $css($page, 'grid', 'grid-template-columns') . ' gap ' . $css($page, 'grid', 'column-gap') . ', expected ' . $expected . ' columns');
            $card = $box($probe($page, 'card'));
            $select = $box($probe($page, 'select'));
            $want($problems, $near((float)$select['width'], 44.0, 0.5) && $near((float)$select['height'], 44.0, 0.5) && $near((float)$select['left'] - (float)$card['left'], 8.0) && $near((float)$select['top'] - (float)$card['top'], 8.0),
                $page . ' select box ' . $select['width'] . 'x' . $select['height'] . ' at ' . round((float)$select['left'] - (float)$card['left'], 1) . ',' . round((float)$select['top'] - (float)$card['top'], 1) . ' in its card');
        }
        $check($problems, 'The Media Library grid holds as many 13rem columns as fit (four at 1440px, one on a phone), each card with a 44px select box in its top-left corner');
        $problems = [];
        $dialog = $box($probe('media-details@1440', 'dialog'));
        $want($problems, $near((float)$dialog['width'], 860.0) && $near((float)$dialog['left'], (1440 - 860) / 2), 'desktop dialog ' . $dialog['width'] . 'px at ' . $dialog['left']);
        $dialog = $box($probe('media-details@390', 'dialog'));
        $want($problems, $near((float)$dialog['width'], 366.0) && $near((float)$dialog['left'], 12.0) && (float)$dialog['height'] <= 844 * 0.9 + 0.5, 'phone dialog ' . $dialog['width'] . 'x' . $dialog['height'] . ' at ' . $dialog['left']);
        foreach (['media-details@1440' => '810px', 'media-details@390' => '759.6px'] as $page => $height) {
            $same($problems, $page, 'dialog', 'max-height', $height);
            $same($problems, $page, 'dialog', 'overflow-y', 'auto');
        }
        $check($problems, 'The media details dialog is 860px wide and centered on a desktop, fits a phone with 12px to spare each side, and scrolls inside 90% of the window height');
        $problems = [];
        $actions = $box($probe('media-details@1440', 'actions'));
        $buttons = array_map($box, $items('media-details@1440', 'actionItems'));
        $want($problems, count($buttons) >= 2, 'desktop actions ' . count($buttons));
        $last = end($buttons) ?: $box([]);
        $want($problems, count(array_unique(array_map(static fn(array $button): string => (string)round((float)$button['top']), $buttons))) === 1
            && $near((float)$last['right'], (float)$actions['right'] - (float)$css('media-details@1440', 'actions', 'padding-right')), 'desktop actions end at ' . $last['right'] . ' in ' . $actions['left'] . '..' . $actions['right']);
        $actions = $box($probe('media-details@390', 'actions'));
        $inner = (float)$actions['width'] - (float)$css('media-details@390', 'actions', 'padding-left') - (float)$css('media-details@390', 'actions', 'padding-right');
        $buttons = array_map($box, $items('media-details@390', 'actionItems'));
        $want($problems, count($buttons) >= 2, 'phone actions ' . count($buttons));
        foreach ($buttons as $index => $button) {
            $want($problems, $near((float)$button['width'], $inner) && ($index === 0 || (float)$button['top'] >= (float)$buttons[$index - 1]['bottom'] - 0.5), 'phone action ' . ($index + 1) . ' is ' . $button['width'] . 'px wide at ' . $button['top']);
        }
        $check($problems, 'The media details actions form one right-aligned row on a desktop and stack full width on a phone');

        // Comments.
        $problems = [];
        foreach (['comments@1440', 'comments@390'] as $page) {
            $records = $items($page, 'records');
            $want($problems, $records !== [], $page . ' has no comments');
            foreach ($records as $record) {
                $columns = $tracks((string)($record['values']['grid-template-columns'] ?? ''));
                $want($problems, count($columns) === 2 && $near($columns[0], 24.0, 0.5), $page . ' record ' . ($record['values']['grid-template-columns'] ?? 'missing'));
            }
            $fits($problems, $page, array_map($box, $records));
        }
        $check($problems, 'Comments are two-column records, a 24px select column and the comment, on a desktop and on a phone, within the window');
        $longComment = array_values(array_filter($items('comments@390', 'bodies'), static fn(array $item): bool => str_contains((string)($item['text'] ?? ''), 'harborlightsharborlights')));
        $longBox = $box($longComment[0] ?? []);
        $longText = (array)($longComment[0]['textBox'] ?? []) + ['right' => 0.0];
        $check($longComment !== [] && (float)$longBox['height'] >= 48 && (float)$longText['right'] <= (float)$longBox['right'] + 0.5 && (float)$longBox['right'] <= 374.5 ? []
            : ['the long word ' . ($longComment === [] ? 'is missing' : 'spans ' . round((float)$longText['right']) . ' in a body ending at ' . round((float)$longBox['right']) . ', ' . round((float)$longBox['height']) . 'px tall')],
            'On a phone a comment that is one long word wraps inside its record');
        $problems = [];
        $filters($problems, 'comments@390');
        $filters($problems, 'comments@320');
        $check($problems, 'Comments status filters wrap inside the window on a phone and at 320px, each at least 44px tall');
        $problems = [];
        $panel = $box($probe('comments-menu@390', 'openPanel'));
        $actions = $box($probe('comments-menu@390', 'openActions'));
        $same($problems, 'comments-menu@390', 'openPanel', 'position', 'static');
        $want($problems, (float)$panel['width'] > 0 && $near((float)$panel['width'], (float)$actions['width']) && $near((float)$panel['left'], (float)$actions['left']), 'open menu ' . $panel['left'] . '+' . $panel['width'] . ' in actions ' . $actions['left'] . '+' . $actions['width']);
        $check($problems, 'On a phone an open comment action menu lies in its card, as wide as the card\'s actions');
        $problems = [];
        $same($problems, 'comments@1440', 'bulkForm', 'display', 'flex');
        $same($problems, 'comments@1440', 'bulkForm', 'flex-wrap', 'wrap');
        $same($problems, 'comments@1440', 'bulkForm', 'row-gap', '12px');
        $same($problems, 'comments@1440', 'bulkForm', 'column-gap', '16px');
        $same($problems, 'comments@1440', 'bulkForm', 'flex-grow', '1');
        $want($problems, $near((float)$box($probe('comments@1440', 'bulkField'))['width'], 240.0), 'action field ' . $box($probe('comments@1440', 'bulkField'))['width'] . 'px wide');
        $check($problems, 'The Comments bulk form wraps its controls 12px by 16px apart, with a 15rem action field on a desktop');
        $problems = [];
        $form = $box($probe('comments@390', 'bulkForm'));
        $field = $box($probe('comments@390', 'bulkField'));
        $want($problems, $near((float)$form['width'], 358.0) && (float)$field['width'] > 240 && (float)$field['right'] <= (float)$form['right'] + 0.5, 'form ' . $form['width'] . 'px, field ' . $field['width'] . 'px');
        $same($problems, 'comments@390', 'bulkField', 'flex-grow', '1');
        $same($problems, 'comments@390', 'bulkField', 'flex-basis', '160px');
        $check($problems, 'On a phone the Comments bulk form spans the workspace and its action field grows from 10rem');

        // Status filter counts.
        $problems = [];
        foreach ([['content@1440', 'counts'], ['pages@1440', 'counts'], ['comments@1440', 'counts'], ['users@1440', 'counts']] as [$page, $name]) {
            $counts = $items($page, $name);
            $want($problems, count($counts) >= 3, $page . ' has ' . count($counts) . ' counts');
            foreach ($counts as $count) {
                $want($problems, str_contains((string)($count['values']['font-variant-numeric'] ?? ''), 'tabular-nums'), $page . ' count ' . ($count['text'] ?? '') . ' uses ' . ($count['values']['font-variant-numeric'] ?? 'missing'));
            }
        }
        $check($problems, 'Status filter counts use tabular numbers on Content, Pages, Comments and Accounts');
        $problems = [];
        foreach (['comments@1440', 'users@1440'] as $page) {
            foreach ($items($page, 'counts') as $count) {
                $values = (array)($count['values'] ?? []);
                $want($problems, in_array($values['display'] ?? '', ['inline-flex', 'flex'], true) && ($values['font-weight'] ?? '') === '800' && ($values['line-height'] ?? '') === ($values['font-size'] ?? '-')
                    && ($values['min-height'] ?? '') === '22px' && (float)$box($count)['height'] >= 21.5 && ($values['border-top-left-radius'] ?? '') === '999px',
                    $page . ' count ' . ($count['text'] ?? '') . ' ' . json_encode($values) . ' ' . $box($count)['height'] . 'px tall');
            }
        }
        $check($problems, 'Comments and Accounts filter counts keep the shared count badge: a flex box at least 22px tall, weight 800, line height 1, fully rounded');

        // Accounts.
        $problems = [];
        $same($problems, 'users@1440', 'header', 'display', 'grid');
        $want($problems, count($tracks($css('users@1440', 'record', 'grid-template-columns'))) === 5 && $tracks($css('users@1440', 'header', 'grid-template-columns')) === $tracks($css('users@1440', 'record', 'grid-template-columns')),
            'header ' . $css('users@1440', 'header', 'grid-template-columns') . ' over records ' . $css('users@1440', 'record', 'grid-template-columns'));
        $want($problems, $items('users@1440', 'labels') !== [] && $visibleItems($items('users@1440', 'labels')) === [], 'mobile labels shown on a desktop');
        $check($problems, 'On a desktop, Accounts lists five-column records under a matching record header, with the mobile labels hidden');
        $problems = [];
        $same($problems, 'users@390', 'header', 'display', 'none');
        $want($problems, count($tracks($css('users@390', 'record', 'grid-template-columns'))) === 2, 'records ' . $css('users@390', 'record', 'grid-template-columns'));
        $want($problems, $items('users@390', 'labels') !== [] && count($visibleItems($items('users@390', 'labels'))) === count($items('users@390', 'labels')), 'mobile labels hidden on a phone');
        $fits($problems, 'users@390', $boxes('users@390', 'records'));
        $check($problems, 'On a phone, Accounts hides the record header and shows two-column account cards with their mobile labels');
        $problems = [];
        foreach (['users@1440', 'users@390'] as $page) {
            $same($problems, $page, 'pending', 'display', 'flex');
            $same($problems, $page, 'pending', 'flex-wrap', 'wrap');
            $same($problems, $page, 'pending', 'column-gap', '24px');
            $same($problems, $page, 'pending', 'row-gap', '8px');
            $same($problems, $page, 'pending', 'color', $token('--admin-muted'));
            $same($problems, $page, 'pending', 'font-size', '14px');
            $parts = array_map($box, $items($page, 'pendingItems'));
            $want($problems, count($parts) === 2 && $near((float)$parts[1]['left'] - (float)$parts[0]['right'], 24.0) && $near((float)$parts[1]['top'], (float)$parts[0]['top']), $page . ' pending summaries are not one row 24px apart');
            $counts = $items($page, 'pendingCounts');
            $want($problems, count($counts) === 2, $page . ' has ' . count($counts) . ' pending counts');
            foreach ($counts as $count) {
                $want($problems, str_contains((string)($count['values']['font-variant-numeric'] ?? ''), 'tabular-nums') && ($count['values']['color'] ?? '') === $token('--admin-text') && ($count['values']['margin-left'] ?? '') === '4px',
                    $page . ' pending count ' . json_encode($count['values'] ?? []));
            }
        }
        $check($problems, 'The Accounts pending summaries are one muted row, 24px apart, each count in the --admin-text token with tabular numbers');

        // Registration.
        $problems = [];
        $same($problems, 'registration@1440', 'grid', 'display', 'block');
        $same($problems, 'registration@1440', 'header', 'display', 'none');
        $columns = $tracks($css('registration@1440', 'record', 'grid-template-columns'));
        $want($problems, count($columns) === 2 && $near($columns[0], $columns[1]), 'invitations ' . $css('registration@1440', 'record', 'grid-template-columns'));
        $want($problems, $items('registration@1440', 'labels') !== [] && count($visibleItems($items('registration@1440', 'labels'))) === count($items('registration@1440', 'labels')), 'labels hidden');
        $check($problems, 'Registration keeps its workflow in one column, with invitations as two-column records labelled in place and no table header');
        $problems = [];
        $want($problems, count($tracks($css('registration@390', 'record', 'grid-template-columns'))) === 1, 'invitations ' . $css('registration@390', 'record', 'grid-template-columns'));
        foreach ($items('registration@390', 'labels') as $label) {
            $want($problems, ($label['visible'] ?? false) && ($label['values']['text-transform'] ?? '') === 'uppercase', 'label ' . ($label['text'] ?? '') . ' ' . json_encode($label['values'] ?? []));
        }
        $want($problems, $items('registration@390', 'labels') !== [], 'no labels');
        $fits($problems, 'registration@390', $boxes('registration@390', 'records'));
        $check($problems, 'On a phone, Registration stacks each invitation in one column with uppercase labels');

        // Appearance.
        $problems = [];
        $want($problems, count($tracks($css('theme@1440', 'themes', 'grid-template-columns'))) === 2, 'desktop themes ' . $css('theme@1440', 'themes', 'grid-template-columns'));
        $want($problems, count($tracks($css('theme@390', 'themes', 'grid-template-columns'))) === 1, 'phone themes ' . $css('theme@390', 'themes', 'grid-template-columns'));
        $want($problems, count($tracks($css('identity@1440', 'identity', 'grid-template-columns'))) === 1, 'site identity ' . $css('identity@1440', 'identity', 'grid-template-columns'));
        $same($problems, 'identity@1440', 'heading', 'display', 'flex');
        $same($problems, 'identity@390', 'heading', 'display', 'grid');
        $same($problems, 'navigation@1440', 'navItem', 'border-top-width', '1px');
        $same($problems, 'navigation@1440', 'navItem', 'border-top-style', 'solid');
        $same($problems, 'navigation@1440', 'navItem', 'background-color', 'rgba(0, 0, 0, 0)');
        $want($problems, count($tracks($css('navigation@390', 'navFields', 'grid-template-columns'))) === 1, 'phone navigation fields ' . $css('navigation@390', 'navFields', 'grid-template-columns'));
        foreach (['theme@390', 'identity@390', 'navigation@390'] as $page) {
            $fits($problems, $page, []);
        }
        $check($problems, 'Appearance shows two themes a row on a desktop and one on a phone, site identity in one column with headings that stack on a phone, and flat navigation items whose fields stack on a phone');
        $facts = static function (array &$problems, string $page, int $columns) use ($css, $items, $box, $tracks, $near, $probe): void {
            $grid = $box($probe($page, 'facts'));
            $parts = array_map($box, $items($page, 'factItems'));
            if (count($tracks($css($page, 'facts', 'grid-template-columns'))) !== $columns || count($parts) < 3) {
                $problems[] = $page . ' facts ' . $css($page, 'facts', 'grid-template-columns') . ' with ' . count($parts) . ' facts';
                return;
            }
            if (!$near((float)$parts[0]['width'], (float)$grid['width'])) {
                $problems[] = $page . ' slug is ' . $parts[0]['width'] . 'px of ' . $grid['width'];
            }
            if ($columns > 1 && ((float)$parts[1]['top'] < (float)$parts[0]['bottom'] - 0.5 || !$near((float)$parts[1]['top'], (float)$parts[2]['top']))) {
                $problems[] = $page . ' facts after the slug do not share the next row';
            }
        };
        $problems = [];
        $facts($problems, 'theme-settings@1440', 3);
        $facts($problems, 'theme-settings@641', 2);
        $check($problems, 'At 1440px and 641px the active theme\'s first fact, its slug, takes the whole row and the next facts share the row below');
        $problems = [];
        foreach (['theme-settings@640', 'theme-settings@390'] as $page) {
            $facts($problems, $page, 1);
            foreach ($items($page, 'factItems') as $fact) {
                $want($problems, count($tracks((string)($fact['values']['grid-template-columns'] ?? ''))) === 2, $page . ' fact ' . ($fact['text'] ?? '') . ' columns ' . ($fact['values']['grid-template-columns'] ?? 'missing'));
            }
        }
        $check($problems, 'At 640px and on a phone the active theme facts stay one column, each label beside its value');

        // Settings.
        $problems = [];
        $same($problems, 'remote-posting@1440', 'grid', 'display', 'block');
        $same($problems, 'remote-posting@1440', 'header', 'display', 'none');
        $want($problems, count($tracks($css('remote-posting@1440', 'token', 'grid-template-columns'))) === 2, 'desktop tokens ' . $css('remote-posting@1440', 'token', 'grid-template-columns'));
        $want($problems, count($tracks($css('remote-posting@390', 'token', 'grid-template-columns'))) === 1, 'phone tokens ' . $css('remote-posting@390', 'token', 'grid-template-columns'));
        foreach (['remote-posting@1440', 'remote-posting@390'] as $page) {
            $options = $items($page, 'options');
            $want($problems, $options !== [], $page . ' has no options');
            foreach ($options as $option) {
                $want($problems, count($tracks((string)($option['values']['grid-template-columns'] ?? ''))) === 2 && (float)$box($option)['height'] >= 43.5, $page . ' option ' . ($option['values']['grid-template-columns'] ?? '') . ', ' . $box($option)['height'] . 'px tall');
            }
        }
        $fits($problems, 'remote-posting@390', $boxes('remote-posting@390', 'tokens'));
        $check($problems, 'Remote Posting keeps its workflow in one column, option cards with the box beside the text at least 44px tall, and token records in two columns on a desktop and one on a phone, with no table header');
        $problems = [];
        foreach (['721' => ['row', 'flex'], '720' => ['column', 'grid']] as $size => [$direction, $display]) {
            $same($problems, 'remote-posting@' . $size, 'sectionHeader', 'flex-direction', $direction);
            $same($problems, 'scheduled-tasks@' . $size, 'inlineActions', 'display', $display);
        }
        $want($problems, count($tracks($css('scheduled-tasks@720', 'inlineActions', 'grid-template-columns'))) === 1, '720px inline actions ' . $css('scheduled-tasks@720', 'inlineActions', 'grid-template-columns'));
        $check($problems, 'At 720px and below, Settings section headers stack and inline actions become one column; at 721px they stay in rows');
        $problems = [];
        foreach (['settings-reading', 'remote-posting', 'scheduled-tasks'] as $route) {
            $wide = $items($route . '@1440', 'urls');
            $want($problems, $wide !== [], $route . ' shows no URLs');
            $wrapped = false;
            foreach (['390', '320'] as $size) {
                $page = $route . '@' . $size;
                $edge = (float)$window($page)['innerWidth'] - 16;
                foreach ($items($page, 'urls') as $url) {
                    $text = (array)($url['textBox'] ?? []) + ['right' => 0.0, 'height' => 0.0];
                    $want($problems, (float)$text['right'] <= $edge + 0.5 && (float)$box($url)['right'] <= $edge + 0.5, $page . ' URL ' . ($url['text'] ?? '') . ' reaches ' . round((float)$text['right'], 1) . ' past ' . $edge);
                    // Two lines of text are taller than twice the font size; one line is not.
                    $wrapped = $wrapped || (float)$text['height'] >= 1.9 * (float)($url['values']['font-size'] ?? 1000);
                }
                $fits($problems, $page, []);
            }
            $want($problems, $wrapped, $route . ' has no URL long enough to wrap at 320px');
        }
        $check($problems, 'Technical URLs on Reading, Remote Posting and Scheduled Tasks wrap inside the workspace on a phone and at 320px');

        // Operations: Upgrade, Import and Analytics.
        $problems = [];
        $same($problems, 'upgrade@1440', 'header', 'display', 'grid');
        $want($problems, count($tracks($css('upgrade@1440', 'record', 'grid-template-columns'))) === 3 && $tracks($css('upgrade@1440', 'header', 'grid-template-columns')) === $tracks($css('upgrade@1440', 'record', 'grid-template-columns')),
            'header ' . $css('upgrade@1440', 'header', 'grid-template-columns') . ' over records ' . $css('upgrade@1440', 'record', 'grid-template-columns'));
        $same($problems, 'upgrade@1440', 'record', 'column-gap', '16px');
        $same($problems, 'upgrade@1440', 'record', 'padding-top', '16px');
        $same($problems, 'upgrade@1440', 'record', 'border-top-width', '1px');
        $same($problems, 'upgrade@1440', 'record', 'border-top-style', 'solid');
        $same($problems, 'upgrade@1440', 'record', 'border-top-color', $token('--admin-border'));
        $want($problems, $items('upgrade@1440', 'labels') !== [] && $visibleItems($items('upgrade@1440', 'labels')) === [], 'mobile labels shown on a desktop');
        $check($problems, 'On a desktop the upgrade history lists three-column records, 16px apart and divided by the --admin-border token, under a matching header');
        $problems = [];
        $same($problems, 'upgrade@390', 'header', 'display', 'none');
        $columns = $tracks($css('upgrade@390', 'record', 'grid-template-columns'));
        $want($problems, count($columns) === 2, 'records ' . $css('upgrade@390', 'record', 'grid-template-columns'));
        $want($problems, $items('upgrade@390', 'labels') !== [] && count($visibleItems($items('upgrade@390', 'labels'))) === count($items('upgrade@390', 'labels')), 'mobile labels hidden on a phone');
        $want($problems, count($columns) === 2 && (float)$box($probe('upgrade@390', 'version'))['width'] >= array_sum($columns), 'the version change is ' . $box($probe('upgrade@390', 'version'))['width'] . 'px of ' . array_sum($columns));
        $same($problems, 'upgrade@390', 'versionValue', 'display', 'flex');
        $same($problems, 'upgrade@390', 'versionValue', 'flex-wrap', 'wrap');
        $same($problems, 'upgrade@390', 'versionValue', 'column-gap', '8px');
        $fits($problems, 'upgrade@390', $boxes('upgrade@390', 'records'));
        $check($problems, 'On a phone the upgrade history shows two-column cards with mobile labels, the version change across the card and wrapping 8px apart');
        $problems = [];
        foreach (['721' => ['row', 'flex', '16px', '16px'], '720' => ['column', 'grid', '14px', '12px']] as $size => [$direction, $display, $padding, $gap]) {
            $same($problems, 'upgrade@' . $size, 'panelHeading', 'flex-direction', $direction);
            $same($problems, 'upgrade@' . $size, 'formActions', 'display', $display);
            $same($problems, 'upgrade@' . $size, 'record', 'padding-top', $padding);
            $same($problems, 'upgrade@' . $size, 'record', 'column-gap', $gap);
        }
        $want($problems, count($tracks($css('upgrade@720', 'formActions', 'grid-template-columns'))) === 1, '720px form actions ' . $css('upgrade@720', 'formActions', 'grid-template-columns'));
        $check($problems, 'At 720px and below, operations headings stack, form actions become one column and upgrade records tighten to 14px padding and 12px gaps; at 721px they do not');
        $problems = [];
        $row = $box($probe('upgrade-review@1440', 'confirm'));
        $buttons = array_values(array_filter($items('upgrade-review@1440', 'confirmButtons'), static fn(array $item): bool => (bool)($item['visible'] ?? false)));
        $same($problems, 'upgrade-review@1440', 'confirm', 'display', 'flex');
        $same($problems, 'upgrade-review@1440', 'confirm', 'flex-direction', 'row');
        $same($problems, 'upgrade-review@1440', 'confirm', 'align-items', 'center');
        $want($problems, count($buttons) === 2 && $near((float)$box($buttons[0])['left'], (float)$row['left']) && $near((float)$box($buttons[1])['right'], (float)$row['right']) && $near((float)$box($buttons[0])['top'], (float)$box($buttons[1])['top']),
            'desktop confirm actions ' . json_encode(array_map(static fn(array $item): array => [round((float)$item['box']['left']), round((float)$item['box']['right']), round((float)$item['box']['top'])], $buttons)) . ' in ' . round((float)$row['left']) . '..' . round((float)$row['right']));
        $row = $box($probe('upgrade-review@390', 'confirm'));
        $buttons = array_values(array_filter($items('upgrade-review@390', 'confirmButtons'), static fn(array $item): bool => (bool)($item['visible'] ?? false)));
        $same($problems, 'upgrade-review@390', 'confirm', 'flex-direction', 'column');
        $want($problems, count($buttons) === 2 && $near((float)$box($buttons[0])['width'], (float)$row['width']) && $near((float)$box($buttons[1])['width'], (float)$row['width']) && (float)$box($buttons[1])['top'] >= (float)$box($buttons[0])['bottom'] - 0.5,
            'phone confirm actions do not stack full width');
        $check($problems, 'The upgrade review\'s confirm actions sit at both ends of one centered row on a desktop and stack full width on a phone');
        $problems = [];
        $parts = array_map($box, $items('import-preview@1440', 'importParts'));
        $same($problems, 'import-preview@1440', 'importHeading', 'flex-direction', 'row');
        $same($problems, 'import-preview@1440', 'importHeading', 'align-items', 'center');
        $want($problems, count($parts) === 2 && (float)$parts[1]['left'] > (float)$parts[0]['right'] && $near((float)$parts[0]['top'] + (float)$parts[0]['height'] / 2, (float)$parts[1]['top'] + (float)$parts[1]['height'] / 2),
            'desktop heading parts ' . json_encode(array_map(static fn(array $part): array => [round((float)$part['left']), round((float)$part['top']), round((float)$part['height'])], $parts)));
        $parts = array_map($box, $items('import-preview@390', 'importParts'));
        $heading = $box($probe('import-preview@390', 'importHeading'));
        $same($problems, 'import-preview@390', 'importHeading', 'flex-direction', 'column');
        $want($problems, count($parts) === 2 && (float)$parts[1]['top'] >= (float)$parts[0]['bottom'] - 0.5 && $near((float)$parts[1]['width'], (float)$heading['width']), 'phone heading parts do not stack full width');
        $check($problems, 'The import preview heading centers its title and Clear Preview in one row on a desktop and stacks them full width on a phone');
        $problems = [];
        foreach (['analytics@1440' => 0, 'analytics@800' => 2, 'analytics@390' => 1] as $page => $columns) {
            $cards = $items($page, 'metricCards');
            $expected = $columns === 0 ? count($cards) : $columns;
            $want($problems, count($cards) >= 3 && count($tracks($css($page, 'metrics', 'grid-template-columns'))) === $expected && $css($page, 'metrics', 'column-gap') === '12px',
                $page . ' metrics ' . $css($page, 'metrics', 'grid-template-columns') . ' gap ' . $css($page, 'metrics', 'column-gap') . ' for ' . count($cards) . ' cards');
        }
        $check($problems, 'Analytics metrics share one row on a desktop, take two columns at 800px and one on a phone, 12px apart');
        $problems = [];
        foreach (['border-top-color', 'border-right-color', 'border-bottom-color', 'border-left-color'] as $property) {
            $same($problems, 'analytics@1440', 'danger', $property, $token('--admin-danger'));
        }
        $same($problems, 'analytics@1440', 'danger', 'background-color', $token('--admin-surface-2'));
        $check($problems, 'The Analytics danger zone is outlined in the --admin-danger token on the --admin-surface-2 background');
        $problems = [];
        foreach ($rows as $name => $row) {
            foreach (array_keys(array_slice($row, 1)) as $index) {
                $panels = array_map(static fn(array $part): array => $part + ['top' => -1.0, 'left' => 0.0], $boxes('panels-' . $name . '@1440', (string)$index));
                $want($problems, count($panels) === 2 && (float)$panels[1]['left'] > (float)$panels[0]['left'] && $near((float)$panels[0]['top'], (float)$panels[1]['top'], 0.5),
                    $name . ' row ' . ($index + 1) . ' at ' . implode(' and ', array_map(static fn(array $panel): string => round((float)$panel['left']) . ',' . round((float)$panel['top']), $panels)));
            }
        }
        $check($problems, 'Two panels side by side start at one line, on Analytics, Themes, Theme Details, Install Theme and Delete Place');
        $problems = [];
        foreach (['identity@1440' => 84.0, 'identity@390' => 72.0] as $page => $size) {
            $tile = $box($probe($page, 'iconTile'));
            $same($problems, $page, 'iconTile', 'font-size', '32px');
            $same($problems, $page, 'iconTile', 'letter-spacing', 'normal');
            $same($problems, $page, 'iconTile', 'color', $token('--admin-accent-text'));
            $want($problems, $near((float)$tile['width'], $size) && $near((float)$tile['height'], $size), $page . ' tile ' . $tile['width'] . 'x' . $tile['height']);
        }
        $check($problems, 'The letter that stands in for a favicon is 32px in its tile, in the --admin-accent-text token');

        // Local Places.
        $problems = [];
        $same($problems, 'places@1440', 'header', 'display', 'grid');
        $want($problems, count($tracks($css('places@1440', 'record', 'grid-template-columns'))) === 4 && $tracks($css('places@1440', 'header', 'grid-template-columns')) === $tracks($css('places@1440', 'record', 'grid-template-columns')),
            'header ' . $css('places@1440', 'header', 'grid-template-columns') . ' over records ' . $css('places@1440', 'record', 'grid-template-columns'));
        $want($problems, $items('places@1440', 'labels') !== [] && $visibleItems($items('places@1440', 'labels')) === [], 'mobile labels shown on a desktop');
        $check($problems, 'On a desktop Local Places lists four-column records under a matching header, with the mobile labels hidden');
        $problems = [];
        foreach (['places@641' => 3, 'places@640' => 2, 'places@390' => 2] as $page => $columns) {
            $same($problems, $page, 'header', 'display', 'none');
            $want($problems, count($tracks($css($page, 'record', 'grid-template-columns'))) === $columns, $page . ' records ' . $css($page, 'record', 'grid-template-columns'));
            $want($problems, $items($page, 'labels') !== [] && count($visibleItems($items($page, 'labels'))) === count($items($page, 'labels')), $page . ' mobile labels hidden');
            $fits($problems, $page, $boxes($page, 'records'));
        }
        $check($problems, 'Place records become three-column cards at 641px and two-column cards at 640px and on a phone, with their mobile labels');
        $problems = [];
        $columns = $tracks($css('place-edit@1440', 'editor', 'grid-template-columns'));
        $want($problems, count($columns) === 2 && $near($columns[1], 320.0, 0.5), 'desktop editor ' . $css('place-edit@1440', 'editor', 'grid-template-columns'));
        $parts = $boxes('place-edit@390', 'editorParts');
        $want($problems, count($tracks($css('place-edit@390', 'editor', 'grid-template-columns'))) === 1 && count($parts) === 2 && (float)$parts[1]['top'] >= (float)$parts[0]['bottom'] - 0.5, 'phone editor ' . $css('place-edit@390', 'editor', 'grid-template-columns'));
        $fits($problems, 'place-edit@390', $parts);
        $check($problems, 'The place editor puts its 320px rail beside the form on a desktop and below it on a phone');
        $problems = [];
        foreach (['places-nearby@1440' => 'row', 'places-nearby@390' => 'column'] as $page => $direction) {
            $same($problems, $page, 'results', 'display', 'grid');
            $same($problems, $page, 'results', 'row-gap', '10px');
            $results = $items($page, 'result');
            $want($problems, $results !== [], $page . ' found no places');
            foreach ($results as $result) {
                $want($problems, ($result['values']['display'] ?? '') === 'flex' && ($result['values']['flex-direction'] ?? '') === $direction, $page . ' result ' . json_encode($result['values'] ?? []));
            }
        }
        $check($problems, 'Nearby places are listed 10px apart, each a row on a desktop and stacked on a phone');

        // The editor: its writing surface, side cards and phone action dock.
        $surface = static fn(string $page): float => (float)$box($probe($page, 'surface'))['height'];
        $check($near($surface('editor@1440'), 380.0) ? [] : ['the writing surface is ' . $surface('editor@1440') . 'px tall'], 'On a desktop a short draft\'s writing surface is 380px tall');
        $check($near($surface('editor@900'), 300.0) && $near($surface('editor@390'), 260.0) ? [] : ['the writing surface is ' . $surface('editor@900') . 'px tall at 900px, ' . $surface('editor@390') . 'px on a phone'],
            'A short draft\'s writing surface is 300px tall at 900px and 260px on a phone');
        $check($near((float)$box($probe('editor-long@1440', 'surface'))['height'], 1400.0) && $css('editor-long@1440', 'surface', 'max-height') === '1400px' ? []
            : ['surface ' . $box($probe('editor-long@1440', 'surface'))['height'] . 'px, max-height ' . $css('editor-long@1440', 'surface', 'max-height')],
            'A long draft\'s writing surface grows to its 1400px maximum and no further');
        $problems = [];
        $rail = $probe('editor-long-location@1440', 'rail');
        $same($problems, 'editor-long-location@1440', 'rail', 'max-height', 'none');
        $same($problems, 'editor-long-location@1440', 'rail', 'overflow-y', 'visible');
        $want($problems, (int)($rail['scroll']['height'] ?? 0) <= (int)($rail['scroll']['clientHeight'] ?? -1) + 1, 'the rail scrolls ' . ($rail['scroll']['height'] ?? 0) . ' in ' . ($rail['scroll']['clientHeight'] ?? 0));
        $want($problems, (float)$box($rail)['height'] > 900 - 104, 'the rail is only ' . $box($rail)['height'] . 'px tall');
        $check($problems, 'On a desktop the editor\'s metadata rail is not a scroll container of its own, even when it is taller than the window');
        $problems = [];
        $same($problems, 'editor-long@1440', 'publish', 'position', 'static');
        $cards = $items('editor-long@1440', 'cards');
        $want($problems, count($cards) >= 4, 'the rail holds ' . count($cards) . ' cards');
        foreach ($cards as $card) {
            $want($problems, ($card['values']['position'] ?? '') !== 'sticky', 'side card ' . ($card['text'] ?? '') . ' is ' . ($card['values']['position'] ?? 'missing'));
        }
        $same($problems, 'editor-long-single@1440', 'publish', 'position', 'static');
        $want($problems, str_contains((string)($probe('editor-long-single@1440', 'form')['attributes']['class'] ?? ''), 'is-single-column-editor'), 'the single column layout did not apply');
        $publish = $box($probe('editor-long-scrolled@1440', 'publish'));
        $want($problems, (float)$publish['top'] - (float)$window('editor-long-scrolled@1440')['scrollY'] < 0, 'scrolled, the Publish card is still ' . round((float)$publish['top'] - (float)$window('editor-long-scrolled@1440')['scrollY'], 1) . 'px from the top');
        $check($problems, 'No card in the editor\'s rail stays in place over the others: the Publish card scrolls with the page');
        $locationHeadings = static function (array &$problems, string $page, string $toggle) use ($probe, $items, $css, $visibleItems): void {
            // The toggle sits in the heading: the heading reads Location besides it.
            $headings = $visibleItems($items($page, 'headings'));
            $toggleText = trim((string)($probe($page, 'toggle')['text'] ?? ''));
            if (count($headings) !== 1 || trim(str_replace($toggleText, '', (string)($headings[0]['text'] ?? ''))) !== 'Location') {
                $problems[] = $page . ' visible headings ' . json_encode(array_column($headings, 'text'));
            }
            if (strtolower($toggleText) !== strtolower($toggle)) {
                $problems[] = $page . ' toggle reads ' . json_encode($probe($page, 'toggle')['text'] ?? null);
            }
            if ($css($page, 'oldHeading', 'display') !== 'none') {
                $problems[] = $page . ' Local Places heading ' . $css($page, 'oldHeading', 'display');
            }
        };
        $problems = [];
        $want($problems, ($probe('editor-long@1440', 'location')['count'] ?? 0) === 1 && ($probe('editor-long@1440', 'location')['attributes']['aria-label'] ?? '') === 'Location' && $probe('editor-long@1440', 'locationDetails') === [],
            'the Location card is ' . ($probe('editor-long@1440', 'locationDetails') !== [] ? 'a details disclosure' : 'not a section labelled Location'));
        $want($problems, str_contains((string)($probe('editor-long@1440', 'location')['classes'] ?? ''), 'is-collapsed'), 'the Location card starts open');
        $locationHeadings($problems, 'editor-long@1440', 'Open');
        $check($problems, 'The editor\'s Location is a side card section, labelled Location, that starts collapsed with one visible heading, Location, and an Open toggle');
        $problems = [];
        $want($problems, !str_contains((string)($probe('editor-long-location@1440', 'location')['classes'] ?? ''), 'is-collapsed'), 'the Location card did not open');
        $locationHeadings($problems, 'editor-long-location@1440', 'Close');
        $check($problems, 'Opened, the Location card keeps its one visible heading, Location, and a Close toggle');
        $problems = [];
        $want($problems, ($probe('editor-long-location@1440', 'selected')['visible'] ?? false) === true && str_contains((string)($probe('editor-long-location@1440', 'selected')['text'] ?? ''), 'Encanto Park'), 'the saved place is not shown');
        $same($problems, 'editor-long-location@1440', 'selected', 'border-top-left-radius', '12px');
        $same($problems, 'editor-long-location@1440', 'selected', 'border-top-style', 'solid');
        $same($problems, 'editor-long-location@1440', 'selected', 'border-top-color', $token('--admin-border'));
        $check($problems, 'The opened Location card shows the saved place in a card rounded 12px and outlined in the --admin-border token');
        // The dock on a phone. Hidden: the class, faded out, moved down out of the window, inert.
        $dock = static function (string $page) use ($probe, $box, $window): array {
            $bar = $probe($page, 'dock');
            $top = (float)$box($bar)['top'] - (float)$window($page)['scrollY'];
            $hidden = str_contains((string)($bar['classes'] ?? ''), 'is-context-hidden');
            $values = (array)($bar['values'] ?? []);
            $inert = ($bar['attributes']['inert'] ?? null) !== null;
            return [
                'hidden' => $hidden && ($values['opacity'] ?? '') === '0' && ($values['visibility'] ?? '') === 'hidden' && $inert && $top >= (float)$window($page)['innerHeight'] - 1,
                'shown' => !$hidden && ($values['opacity'] ?? '') === '1' && ($values['visibility'] ?? '') === 'visible' && !$inert,
                'state' => ($hidden ? 'hidden' : 'shown') . ', opacity ' . ($values['opacity'] ?? '-') . ', ' . ($values['visibility'] ?? '-') . ($inert ? ', inert' : '') . ', top ' . round($top, 1),
            ];
        };
        $problems = [];
        foreach (['editor@390', 'editor-dock-reserve@390'] as $page) {
            $same($problems, $page, 'main', 'padding-bottom', '84px');
            $same($problems, $page, 'composer', 'padding-bottom', '84px');
        }
        $toolbarBottom = (float)$box($probe('editor-dock-reserve@390', 'toolbar'))['bottom'] - (float)$window('editor-dock-reserve@390')['scrollY'];
        $want($problems, $near($toolbarBottom, 844.0 - 84.0), 'scrolled into view, the toolbar ends ' . round(844 - $toolbarBottom, 1) . 'px above the bottom');
        $same($problems, 'editor@1440', 'dock', 'display', 'none');
        $same($problems, 'editor@1440', 'main', 'padding-bottom', '0px');
        $check($problems, 'On a phone the editor keeps 84px free at the bottom for its action dock, also when a control scrolls into view; a desktop has no dock');
        $problems = [];
        $bar = $box($probe('editor-dock-shown@390', 'dock'));
        $same($problems, 'editor-dock-shown@390', 'dock', 'position', 'fixed');
        $want($problems, $near((float)$bar['left'], 0.0, 0.5) && $near((float)$bar['width'], 390.0, 0.5) && $near((float)$bar['bottom'] - (float)$window('editor-dock-shown@390')['scrollY'], 844.0),
            'the dock spans ' . round((float)$bar['left'], 1) . '+' . round((float)$bar['width'], 1) . ' and ends at ' . round((float)$bar['bottom'] - (float)$window('editor-dock-shown@390')['scrollY'], 1));
        $check($problems, 'On a phone the editor\'s action dock is fixed along the whole bottom edge of the window');
        $problems = [];
        foreach (['editor@390' => 'the command bar', 'editor-dock-zone@390' => 'the toolbar'] as $page => $control) {
            $want($problems, $dock($page)['hidden'], 'with ' . $control . ' in its zone the dock is ' . $dock($page)['state']);
        }
        $check($problems, 'The dock hides, faded, moved off the window and inert, while the command bar or the toolbar reaches into its zone');
        $problems = [];
        foreach (['editor-dock-shown@390' => 'the toolbar above its zone', 'editor-dock-sliver@390' => 'a sliver of the Publish card in view'] as $page => $where) {
            $want($problems, $dock($page)['shown'], 'with ' . $where . ' the dock is ' . $dock($page)['state']);
        }
        $check($problems, 'The dock shows once the toolbar is above its zone, while the Publish card is out of view or only a sliver of it is in view');
        $check($dock('editor-dock-publish@390')['hidden'] ? [] : ['the dock is ' . $dock('editor-dock-publish@390')['state']], 'The dock hides while a quarter or more of the Publish card is in view');
        $check($dock('editor-dock-zoom@390')['hidden'] ? [] : ['the dock is ' . $dock('editor-dock-zoom@390')['state']], 'The dock hides when the visual viewport shrinks, as when the on-screen keyboard opens');
    } finally {
        bts_site_stop($site);
    }
});

// The tree to tour: a copy whose Admin stylesheets draw sentinel colors.
$tree = $report . '/sentinel-tree';
bts_remove_tree($tree);
mkdir($tree, 0700, true);
bts_copy_tree($source, $tree);
$sentinels = [];
$next = 1;
foreach (bac_admin_stylesheets() as $file) {
    if (is_file($tree . '/' . $file)) {
        file_put_contents($tree . '/' . $file, bac_sentinel_sheet((string)file_get_contents($source . '/' . $file), $file, $next, $sentinels));
    }
}
file_put_contents($report . '/sentinels.json', json_encode($sentinels, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

$results = bat_tour_all($tree, $report, ['coverage' => true, 'sentinels' => true]);
$findings = bac_runtime_findings($source, $results, $sentinels);
foreach ($results as $configuration => $result) {
    bts_check(is_array($result) && $result['missing'] === [], 'Chrome toured the ' . $configuration . ' configuration'
        . (is_array($result) ? ' (' . count($result['states']) . ' states' . ($result['missing'] === [] ? '' : ', missing ' . implode(', ', $result['missing'])) . ')' : ''));
}
bts_check($findings['states'] > 200, 'The tour recorded every Admin state (' . $findings['states'] . ')');
$unsound = $findings['unsound'];
$dead = $findings['dead'];
bts_check($unsound === [], 'Chrome never matched a rule that the static scan finds no markup for (' . count($unsound) . ($unsound === [] ? '' : ': ' . implode('; ', array_slice($unsound, 0, 5))) . ')');
bts_check($dead === [], 'No Admin rule is provably dead (' . count($dead) . ($dead === [] ? '' : ', such as ' . implode('; ', array_slice($dead, 0, 8))) . ')');
$offPalette = $findings['off_palette'];
file_put_contents($report . '/off-palette.txt', implode("\n", $offPalette) . "\n");
bts_check($offPalette === [], 'Every literal color the Admin draws is an Admin palette color (' . count($offPalette) . ' off the palette'
    . ($offPalette === [] ? '' : ', such as ' . implode('; ', array_slice($offPalette, 0, 6))) . ')');
// The literal color declarations no toured screen draws and that are not
// dead, each with why it is left: scripts/fixtures/admin-css-unproven.json.
$listedUnproven = (array)(json_decode((string)file_get_contents(__DIR__ . '/fixtures/admin-css-unproven.json'), true)['declarations'] ?? []);
$unproven = $findings['unproven'];
file_put_contents($report . '/unproven.txt', implode("\n", array_map(static fn(string $key, string $why): string => $key . '    # ' . $why, array_keys($unproven), $unproven)) . "\n");
$unlisted = array_values(array_diff(array_keys($unproven), array_keys($listedUnproven)));
$stale = array_values(array_diff(array_keys($listedUnproven), array_keys($unproven)));
bts_check($unlisted === [], 'Every literal color declaration that no toured screen draws is listed as unproven (' . count($unlisted) . ' unlisted'
    . ($unlisted === [] ? '' : ', such as ' . implode('; ', array_slice($unlisted, 0, 6))) . '; all in ' . $report . '/unproven.txt)');
bts_check($stale === [], 'Every listed unproven declaration still exists and is still not drawn (' . count($stale) . ' stale'
    . ($stale === [] ? '' : ': ' . implode('; ', array_slice($stale, 0, 6))) . ')');

if (!$keepReport) {
    bts_remove_tree($report);
}
bts_finish('Dead Admin CSS runtime test');
