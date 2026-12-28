<?php
// On a PHP too old to read the site's files, a new site leads to install.php,
// which says so. Like that file, this one is written so that every PHP since
// 5.4 reads it.
if (PHP_VERSION_ID < 80100 && !is_file(__DIR__ . '/_bonumark_stream/installed.lock')) {
    header('Cache-Control: no-store');
    header('Location: install.php');
    exit;
}
require_once __DIR__ . '/_bonumark_stream/app/functions.php';

$route = bms_request_text($_GET, '__bonumark_route');
// The feeds, the sitemap, and robots.txt are the same for every visitor.
// They start no session, so they set no cookie and caches may keep them.
if (in_array($route, ['feed', 'sitemap', 'robots'], true) && !defined('BMS_STATELESS_PROTOCOL_REQUEST')) {
    define('BMS_STATELESS_PROTOCOL_REQUEST', true);
}
if (str_starts_with($route, 'activitypub_')) {
    require_once __DIR__ . '/_bonumark_stream/app/activitypub-routes.php';
    if (bms_dispatch_activitypub_route($route)) {
        exit;
    }
}

if (in_array($route, ['api_status', 'api_stream_posts', 'api_media', 'api_media_import'], true)) {
    require_once __DIR__ . '/_bonumark_stream/app/api.php';
    if ($route === 'api_status') {
        bms_api_handle_status_endpoint();
    }
    if ($route === 'api_stream_posts') {
        bms_api_handle_stream_posts_endpoint();
    }
    if ($route === 'api_media') {
        bms_api_handle_media_endpoint();
    }
    if ($route === 'api_media_import') {
        bms_api_handle_media_import_endpoint();
    }
}

if ($route === 'web_cron') {
    require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
    bms_handle_web_cron_request();
}

// Load More uses this explicit query key so shared-hosting installs do not
// need a separate endpoint or a successful clean URL rewrite to page the stream.
$loadMore = $route === '' && isset($_GET['stream_page']);
bms_answer_public_route($loadMore ? 'stream' : ($route !== '' ? $route : 'home'), static function () use ($route, $loadMore) {
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_remove_left_setup_key();
    // Home's address is read from the configuration, so it is asked here,
    // where a config.php that can't be read gets the page's notice.
    if ($loadMore && bms_request_is_home_path()) {
        $route = 'stream';
    }

    require_once __DIR__ . '/_bonumark_stream/app/scheduler.php';
    bms_maybe_publish_due_scheduled_posts_for_public_request('front-controller');

    if ($route !== '') {
        require_once __DIR__ . '/_bonumark_stream/app/routes.php';
        if (bms_dispatch_public_route($route)) {
            return;
        }
    }

    require_once __DIR__ . '/_bonumark_stream/app/auth.php';
    // The menu's Create account item asks whether registration is open, as
    // it does on every other public page.
    require_once __DIR__ . '/_bonumark_stream/app/registration.php';
    require_once __DIR__ . '/_bonumark_stream/app/renderer.php';

    // With no route, or one the site doesn't know, only Home's own address
    // shows Home. Any other address is one the site doesn't have, and gets
    // the page a missing Page gets.
    if (!bms_request_is_home_path()) {
        http_response_code(404);
        echo bms_render_public_not_found('page', 'Page not found.', 'The requested page could not be found.');
        return;
    }

    if (bms_homepage_mode() === 'stream') {
        $includeComposer = bms_is_logged_in()
            && bms_current_user_can('edit_content');
        echo bms_render_stream_index_from_database($includeComposer, 1, 'home');
        return;
    }

    bms_redirect(bms_admin_url());
});
