<?php
// Admin pages include this file; a direct request for it is refused.
if (realpath((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    http_response_code(403);
    exit;
}
require_once __DIR__ . '/../_bonumark_stream/app/profiles.php';
require_once __DIR__ . '/../_bonumark_stream/app/appearance.php';
require_once __DIR__ . '/../_bonumark_stream/app/pwa.php';
require_once __DIR__ . '/../_bonumark_stream/app/scheduler.php';
require_once __DIR__ . '/_navigation.php';

function bms_admin_action_link(array $action): string
{
    if (isset($action['html']) && is_string($action['html'])) {
        $class = 'admin-page-action-custom';
        if (!empty($action['class'])) {
            $class .= ' ' . preg_replace('/[^a-zA-Z0-9_\- ]/', '', (string)$action['class']);
        }
        return '<div class="' . $class . '">' . $action['html'] . '</div>';
    }

    $label = htmlspecialchars((string)($action['label'] ?? 'Open'), ENT_QUOTES, 'UTF-8');
    $href = htmlspecialchars((string)($action['href'] ?? '#'), ENT_QUOTES, 'UTF-8');
    $style = (string)($action['style'] ?? 'secondary');
    $class = $style === 'primary' ? 'primary-button' : 'button-link secondary';
    if (!empty($action['class'])) {
        $class .= ' ' . preg_replace('/[^a-zA-Z0-9_\- ]/', '', (string)$action['class']);
    }
    $target = !empty($action['target']) ? ' target="_blank" rel="noopener"' : '';

    return '<a class="' . $class . '" href="' . $href . '"' . $target . '>' . $label . '</a>';
}

function bms_view_stream_post_action(array $page, string $label = 'View Post'): array
{
    return [
        'label' => $label,
        'href' => bms_stream_url((string)($page['slug'] ?? ''), (string)($page['category'] ?? '')),
        'style' => 'secondary',
        'target' => true,
        'class' => 'view-stream-post-action',
    ];
}

function bms_admin_error_page(string $title, string $message, int $status = 404, array $actions = []): void
{
    http_response_code($status);
    if (!$actions) {
        $actions = [
            ['label' => 'Dashboard', 'href' => bms_admin_url(), 'style' => 'secondary'],
            ['label' => 'Stream Posts', 'href' => bms_admin_url('content.php'), 'style' => 'primary'],
        ];
    }
    bms_admin_header($title, $actions);
    echo '<section class="panel admin-error-panel">';
    echo '<h2 class="heading-flush">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h2>';
    echo '<p>' . htmlspecialchars($message, ENT_QUOTES, 'UTF-8') . '</p>';
    echo '</section>';
    bms_admin_footer();
    exit;
}

/**
 * Opens an Admin screen. $navigationFile names the screen the area's
 * context links mark as current, when it is not the screen itself: a
 * Page's revision screens sit under Pages, not Stream posts.
 *
 * It goes out in one piece: one that fails on the way, as while the menu is
 * written, is answered with a page of its own (bms_answer_failure()).
 */
function bms_admin_header(string $title, array $actions = [], string $navigationFile = ''): void
{
    ob_start();
    bms_send_security_headers();
    if (bms_current_user_can('publish_content')) {
        bms_maybe_publish_due_scheduled_posts();
    }

    $safeTitle = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $styleUrl = htmlspecialchars(bms_admin_asset_url('assets/style.css'), ENT_QUOTES, 'UTF-8');
    $adminStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin.css'), ENT_QUOTES, 'UTF-8');
    $adminShellStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-shell.css'), ENT_QUOTES, 'UTF-8');
    $adminContentListStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-content-list.css'), ENT_QUOTES, 'UTF-8');
    $adminEditorWorkflowStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-editor-workflow.css'), ENT_QUOTES, 'UTF-8');
    $adminMediaLibraryStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-media-library.css'), ENT_QUOTES, 'UTF-8');
    $adminCommentsStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-comments.css'), ENT_QUOTES, 'UTF-8');
    $adminAccountsStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-accounts.css'), ENT_QUOTES, 'UTF-8');
    $adminRegistrationStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-registration.css'), ENT_QUOTES, 'UTF-8');
    $adminAppearanceStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-appearance.css'), ENT_QUOTES, 'UTF-8');
    $adminSettingsStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-settings.css'), ENT_QUOTES, 'UTF-8');
    $adminPlacesStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-places.css'), ENT_QUOTES, 'UTF-8');
    $adminOperationsStyleUrl = htmlspecialchars(bms_admin_asset_url('assets/admin-operations.css'), ENT_QUOTES, 'UTF-8');
    // assets/shared.js holds helpers the Admin scripts use: it loads first.
    $sharedScriptUrl = htmlspecialchars(bms_admin_asset_url('assets/shared.js'), ENT_QUOTES, 'UTF-8');
    $adminScriptUrl = htmlspecialchars(bms_admin_asset_url('assets/admin.js'), ENT_QUOTES, 'UTF-8');
    $signOutScriptUrl = htmlspecialchars(bms_admin_asset_url('assets/sign-out.js'), ENT_QUOTES, 'UTF-8');
    $csrf = htmlspecialchars(bms_csrf_token(), ENT_QUOTES, 'UTF-8');
    $currentAdminFile = basename((string)($_SERVER['SCRIPT_NAME'] ?? 'index.php'));
    $screenSlug = preg_replace('/[^a-z0-9_-]+/i', '-', pathinfo($currentAdminFile, PATHINFO_FILENAME)) ?: 'admin';
    $can = static function (string $capability): bool {
        return bms_current_user_can($capability);
    };

    $siteUrl = bms_url_path();
    $dashboardUrl = bms_admin_url();
    $logoutUrl = bms_admin_url('logout.php');
    $scheduledRunnerUrl = htmlspecialchars(bms_admin_url('scheduled-runner.php'), ENT_QUOTES, 'UTF-8');

    $displayName = 'Admin';
    $username = 'admin';
    $adminProfileUrl = bms_admin_url('user.php');
    $publicProfileUrl = bms_url_path('profile');
    if (bms_is_logged_in()) {
        $user = bms_current_user();
        $displayName = (string)($user['display_name'] ?? 'Admin');
        $username = (string)($user['username'] ?? 'admin');
        $publicProfileUrl = bms_public_profile_url_for_user($user);
    }

    $safeDisplayName = htmlspecialchars($displayName, ENT_QUOTES, 'UTF-8');
    $handleLabel = trim($username) !== '' ? '@' . $username : 'Profile';
    $safeHandleLabel = htmlspecialchars($handleLabel, ENT_QUOTES, 'UTF-8');
    $safeAdminProfileUrl = htmlspecialchars($adminProfileUrl, ENT_QUOTES, 'UTF-8');
    $safePublicProfileUrl = htmlspecialchars($publicProfileUrl, ENT_QUOTES, 'UTF-8');
    $profileOwnerLabel = trim($displayName) !== '' ? $displayName : (trim($username) !== '' ? $username : 'current user');
    $safeProfileOwnerLabel = htmlspecialchars($profileOwnerLabel, ENT_QUOTES, 'UTF-8');
    $adminFaviconTags = bms_site_favicon_tags();
    $adminPwaTags = bms_pwa_meta_tags();
    $adminAvatarMarkup = '';
    if (bms_is_logged_in()) {
        $adminAvatarMarkup = '<span class="admin-user-avatar">' . bms_user_avatar_markup(bms_current_user(), 'admin-user-avatar-image', 96, 96, false) . '</span>';
    }

    $currentArea = bms_admin_current_area($currentAdminFile);
    $hasSettingsNavigation = bms_admin_settings_has_local_navigation($currentAdminFile);

    echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $safeTitle . ' | Bonumark Stream Admin</title>' . $adminFaviconTags . $adminPwaTags;
    echo '<link rel="stylesheet" href="' . $styleUrl . '"><link rel="stylesheet" href="' . $adminStyleUrl . '"><link rel="stylesheet" href="' . $adminShellStyleUrl . '"><link rel="stylesheet" href="' . $adminContentListStyleUrl . '"><link rel="stylesheet" href="' . $adminEditorWorkflowStyleUrl . '"><link rel="stylesheet" href="' . $adminMediaLibraryStyleUrl . '"><link rel="stylesheet" href="' . $adminCommentsStyleUrl . '"><link rel="stylesheet" href="' . $adminAccountsStyleUrl . '"><link rel="stylesheet" href="' . $adminRegistrationStyleUrl . '"><link rel="stylesheet" href="' . $adminAppearanceStyleUrl . '"><link rel="stylesheet" href="' . $adminSettingsStyleUrl . '"><link rel="stylesheet" href="' . $adminPlacesStyleUrl . '"><link rel="stylesheet" href="' . $adminOperationsStyleUrl . '"><script src="' . $sharedScriptUrl . '" defer></script><script src="' . $adminScriptUrl . '" defer></script><script src="' . $signOutScriptUrl . '"' . bms_sign_out_script_attribute() . ' defer></script></head>';
    // Browser copies of posts the server has saved since the last Admin page (see bms_note_saved_editor_copy()).
    $savedEditorCopies = bms_take_saved_editor_copies();
    $savedEditorCopiesAttribute = $savedEditorCopies === [] ? '' : ' data-saved-editor-copies="' . htmlspecialchars((string)json_encode($savedEditorCopies, JSON_UNESCAPED_SLASHES), ENT_QUOTES, 'UTF-8') . '"';
    echo '<body class="bonumark-admin admin-screen-' . htmlspecialchars($screenSlug, ENT_QUOTES, 'UTF-8') . '" data-scheduled-runner-url="' . $scheduledRunnerUrl . '" data-scheduled-runner-csrf="' . $csrf . '"' . $savedEditorCopiesAttribute . '>';
    echo '<a class="screen-reader-text admin-skip-link" href="#admin-main-content">Skip to content</a>';
    echo '<div class="admin-shell">';

    echo '<header class="admin-mobile-bar">';
    echo '<button class="admin-mobile-menu-button" type="button" data-admin-nav-open aria-controls="admin-sidebar" aria-expanded="false"><span class="admin-menu-icon" aria-hidden="true"><span></span><span></span><span></span></span><span>Menu</span><span class="screen-reader-text">: open admin navigation</span></button>';
    echo '<a class="admin-mobile-brand" href="' . htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') . '"><span class="admin-brand-mark">B</span><span>Bonumark</span></a>';
    echo '<a class="admin-mobile-site" href="' . htmlspecialchars($siteUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">View site<span class="screen-reader-text"> (opens in a new tab)</span></a>';
    echo '</header>';
    echo '<div class="admin-sidebar-backdrop" data-admin-nav-close hidden></div>';

    echo '<aside class="admin-sidebar" id="admin-sidebar" aria-label="Admin navigation" aria-hidden="false">';
    echo '<div class="admin-sidebar-header"><a class="admin-brand" href="' . htmlspecialchars($dashboardUrl, ENT_QUOTES, 'UTF-8') . '"><span class="admin-brand-mark">B</span><span class="admin-brand-copy"><strong>Bonumark</strong><small>Stream Admin</small></span></a><button class="admin-sidebar-close" type="button" data-admin-nav-close><span aria-hidden="true">×</span><span class="screen-reader-text">Close admin navigation</span></button></div>';
    echo '<nav class="admin-sidebar-nav" aria-label="Primary admin navigation">';
    foreach (bms_admin_navigation_visible(bms_admin_navigation_areas()) as $link) {
        echo bms_admin_navigation_link($link, $currentAdminFile, 'admin-nav-link nav-primary');
    }
    echo '</nav>';

    echo '<div class="admin-sidebar-footer">';
    echo '<a class="admin-sidebar-profile" href="' . $safeAdminProfileUrl . '">' . $adminAvatarMarkup . '<span class="admin-sidebar-profile-copy"><strong>' . $safeDisplayName . '</strong><small>' . $safeHandleLabel . '</small></span></a>';
    echo '<div class="admin-sidebar-utilities"><a href="' . $safeAdminProfileUrl . '">Account</a><a href="' . htmlspecialchars(bms_admin_url('help.php'), ENT_QUOTES, 'UTF-8') . '">Help</a></div>';
    echo '<a class="admin-sidebar-view-site" href="' . htmlspecialchars($siteUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">View site<span class="screen-reader-text"> (opens in a new tab)</span></a>';
    echo '<form method="post" action="' . htmlspecialchars($logoutUrl, ENT_QUOTES, 'UTF-8') . '" class="admin-sidebar-logout" data-sign-out><input type="hidden" name="csrf_token" value="' . $csrf . '"><button type="submit">Sign out</button></form>';
    echo '</div></aside>';

    echo '<section class="admin-main">';
    echo '<header class="admin-topbar"><div class="admin-topbar-context"><strong>Administration</strong></div><div class="admin-topbar-actions"><a class="admin-topbar-site" href="' . htmlspecialchars($siteUrl, ENT_QUOTES, 'UTF-8') . '" target="_blank" rel="noopener">View site <span aria-hidden="true">↗</span><span class="screen-reader-text"> (opens in a new tab)</span></a><a class="admin-user" href="' . $safeAdminProfileUrl . '" aria-label="Account for ' . $safeProfileOwnerLabel . '">' . $adminAvatarMarkup . '<span class="admin-user-copy"><strong>' . $safeDisplayName . '</strong><small>' . $safeHandleLabel . '</small></span></a></div></header>';
    echo '<main class="admin-content" id="admin-main-content" tabindex="-1">';

    $flashes = bms_get_flash();
    if ($flashes) {
        echo '<div class="notice-stack" aria-live="polite">';
        foreach ($flashes as $flash) {
            $typeRaw = (string)($flash['type'] ?? 'info');
            $type = in_array($typeRaw, ['success', 'error', 'warning', 'info'], true) ? $typeRaw : 'info';
            $message = htmlspecialchars((string)($flash['message'] ?? ''), ENT_QUOTES, 'UTF-8');
            $titleText = match ($type) {
                'success' => 'Done',
                'error' => 'Needs attention',
                'warning' => 'Warning',
                default => 'Note',
            };
            $icon = match ($type) {
                'success' => '✓',
                'error' => '!',
                'warning' => '!',
                default => 'i',
            };
            $role = $type === 'error' ? 'alert' : 'status';
            echo '<div class="flash notice ' . $type . '" role="' . $role . '"><span class="notice-icon" aria-hidden="true">' . $icon . '</span><div class="notice-copy"><strong>' . $titleText . '</strong><p>' . $message . '</p></div></div>';
        }
        echo '</div>';
    }

    // Dashboard owns this queue through its independent, failure-aware review row.
    if ($currentAdminFile !== 'index.php' && $can('manage_users')) {
        $pendingCounts = bms_user_pending_counts();
        $pendingApproval = (int)($pendingCounts['pending_approval'] ?? 0);
        if ($pendingApproval > 0) {
            $usersLink = htmlspecialchars(bms_admin_url('users.php'), ENT_QUOTES, 'UTF-8');
            $plural = $pendingApproval === 1 ? 'account is' : 'accounts are';
            echo '<div class="notice-stack" aria-live="polite"><div class="flash notice warning" role="status"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Approval needed</strong><p>' . $pendingApproval . ' ' . $plural . ' waiting for admin approval. <a href="' . $usersLink . '">Review pending commenters</a>.</p></div></div></div>';
        }
    }

    echo '<div class="admin-page-workspace' . ($hasSettingsNavigation ? ' has-settings-navigation' : '') . '">';
    if ($hasSettingsNavigation) {
        bms_admin_render_settings_navigation($currentAdminFile);
    }
    echo '<div class="admin-page-body">';
    if ($currentArea === 'settings' && $currentAdminFile !== 'settings-index.php') {
        echo '<a class="admin-back-link" href="' . htmlspecialchars(bms_admin_url('settings-index.php'), ENT_QUOTES, 'UTF-8') . '"><span aria-hidden="true">←</span> Back to Settings</a>';
    }

    echo '<div class="admin-page-title"><div class="admin-page-heading-copy"><h1>' . $safeTitle . '</h1></div>';
    if ($actions) {
        echo '<div class="admin-page-actions">';
        foreach ($actions as $action) {
            echo bms_admin_action_link($action);
        }
        echo '</div>';
    }
    echo '</div>';

    $contextLinks = bms_admin_navigation_visible(bms_admin_context_links($currentArea));
    if (in_array($currentAdminFile, ['help.php', 'welcome.php'], true) && $can('view_admin')) {
        $contextLinks[] = ['label' => 'Welcome', 'path' => 'welcome.php', 'capability' => 'view_admin'];
    }
    if ($contextLinks) {
        $areaLabel = bms_admin_navigation_areas()[$currentArea]['label'];
        echo '<nav class="admin-context-nav" aria-label="' . htmlspecialchars($areaLabel, ENT_QUOTES, 'UTF-8') . ' navigation">';
        foreach ($contextLinks as $link) {
            echo bms_admin_navigation_link($link, $navigationFile !== '' ? basename($navigationFile) : $currentAdminFile, 'admin-context-link');
        }
        echo '</nav>';
    }
    if (bms_page_is_shown_to_no_one()) {
        bms_put_back_notices();
    }
    ob_end_flush();
}

/** Say, before the header of a list that could not be read (bms_lookup_or_null()), that this screen failed. */
function bms_admin_list_unread_status(): void
{
    http_response_code(503);
    header('Retry-After: ' . BMS_PUBLIC_RETRY_SECONDS);
}

/** What stands in the place of $list, such as "Trash", when it could not be read. */
function bms_admin_list_unread(string $list): string
{
    return '<div class="empty-state content-list-empty-state" role="alert"><h2>' . htmlspecialchars($list, ENT_QUOTES, 'UTF-8') . ' can’t be read.</h2>'
        . '<p>The site’s database could not be read, so this says nothing about what is in it. The server’s error log has the detail. Try again in a moment.</p></div>';
}

/**
 * The links to the pages before and after $page, under a list that has
 * $totalPages of them, or '' for a list of one. $url gives a page's address
 * by its number, and $label says what the pages are of.
 */
function bms_admin_page_links(int $page, int $totalPages, callable $url, string $label): string
{
    if ($totalPages < 2) {
        return '';
    }
    $link = static fn(int $to, string $rel, string $text): string => '<a class="button-link secondary" rel="' . $rel . '" href="' . htmlspecialchars($url($to), ENT_QUOTES, 'UTF-8') . '">' . $text . '</a>';
    return '<nav class="content-pagination" aria-label="' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '">'
        . ($page > 1 ? $link($page - 1, 'prev', 'Previous') : '')
        . '<span>Page ' . $page . ' of ' . $totalPages . '</span>'
        . ($page < $totalPages ? $link($page + 1, 'next', 'Next') : '')
        . '</nav>';
}

function bms_admin_footer(): void
{
    $version = htmlspecialchars(bms_version(), ENT_QUOTES, 'UTF-8');
    echo '</div></div><footer class="admin-footer"><span>Bonumark Stream</span><span>v' . $version . '</span></footer></main></section></div></body></html>';
}

/**
 * The notice assets/admin-steps.js shows when it stops an export or an
 * import because a step failed: an error flash, with its message, hidden
 * until then. A screen whose steps admin-steps.js runs (data-step-run)
 * holds one.
 */
function bms_admin_step_error_notice(): string
{
    return '<div class="notice-stack operations-step-error" data-step-error hidden><div class="flash notice error" role="alert"><span class="notice-icon" aria-hidden="true">!</span><div class="notice-copy"><strong>Needs attention</strong><p data-step-error-message></p></div></div></div>';
}
