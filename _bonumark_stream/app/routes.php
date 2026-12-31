<?php
require_once __DIR__ . '/profiles.php';
require_once __DIR__ . '/registration.php';
require_once __DIR__ . '/password-recovery.php';
require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/renderer.php';
require_once __DIR__ . '/pages.php';
require_once __DIR__ . '/sitemap.php';
require_once __DIR__ . '/scheduler.php';
require_once __DIR__ . '/following.php';


function bms_run_public_scheduled_posts_check(string $context): void
{
    bms_maybe_publish_due_scheduled_posts_for_public_request($context);
}

/**
 * The notice a visitor sees when a public action fails. Only a message
 * Bonumark wrote is shown, under the rule Admin uses
 * (bms_bonumark_exception_message()), and only when it matches none of the
 * patterns of internal detail below. Anything else gets the general notice;
 * the error log keeps the detail.
 */
function bms_public_safe_exception_notice(Throwable $e, string $fallback = BMS_PUBLIC_FAILURE_NOTICE): string
{
    $message = bms_bonumark_exception_message($e);
    if ($message === '') {
        bms_log_sanitized_exception('public-route', $e);
        return $fallback;
    }

    // A second check: a message Bonumark wrote that names internal detail.
    $unsafePatterns = [
        '/SQLSTATE\[/i',
        '/PDO/i',
        '/database/i',
        '/stack trace/i',
        '/\/[_A-Za-z0-9.-]+\//',
        '/[A-Za-z]:\\\\/',
        '/config\.php/i',
        '/installed\.lock/i',
        '/_bonumark_stream/i',
    ];

    foreach ($unsafePatterns as $pattern) {
        if (preg_match($pattern, $message) === 1) {
            error_log('Bonumark Stream public route error: ' . $message);
            return $fallback;
        }
    }

    return $message;
}

/** The Account forms a visitor uses before signing in, by their action. */
function bms_account_public_form_actions(): array
{
    return ['login', 'register', 'resend_verification', 'forgot_password', 'reset_password'];
}

/**
 * Answer the Edit Profile form when this request sent it, or null when it
 * sent another. A save that went through goes on to the page as it is now;
 * otherwise what is returned is the notice to show, its type, and the form
 * to show it with. One that says it comes from another site is refused, as
 * every form is.
 *
 * @return array{notice:string,type:string,form:?array}|null
 */
function bms_answer_profile_form(): ?array
{
    if (bms_request_text($_GET, 'section') === 'profile' && bms_profile_form_was_too_large()) {
        http_response_code(413);
        return ['notice' => 'This form was too large for this server, so nothing was saved: it was ' . bms_format_bytes((int)$_SERVER['CONTENT_LENGTH'], 'tenths') . ' with its pictures, and the server takes ' . bms_format_bytes((int)bms_php_ini_bytes((string)ini_get('post_max_size')), 'tenths') . ' at once. Choose smaller pictures, or save them one at a time. Your browser\'s Back button may still have what you typed.', 'type' => 'error', 'form' => null];
    }
    if (bms_request_text($_POST, 'action') !== 'profile') {
        return null;
    }
    $form = bms_profile_form_from_request($_POST, $_FILES);
    if (!bms_csrf_token_is_valid() || !bms_is_logged_in()) {
        if (bms_request_is_cross_site()) {
            bms_abort_request('Invalid request token.', 403);
        }
        return bms_profile_form_after_sign_in_ended($form);
    }
    try {
        $leftOut = bms_save_current_user_profile($form, $_FILES);
    } catch (Throwable $e) {
        $notice = bms_public_safe_exception_notice($e);
        if ($e instanceof BmsProfilePhotosFull) {
            [$form, $left] = bms_profile_form_with_stored_photos($form);
            $notice .= $left !== '' ? ' The text of the photo it has no room for: ' . $left . '.' : '';
            bms_profile_forget_kept_form((int)(bms_current_user()['id'] ?? 0));
        } elseif ($e instanceof BmsProfileChangedElsewhere) {
            $notice .= bms_profile_form_sent_files($form) ? ' A picture has to be chosen again.' : '';
            $form = $e->form();
        } elseif (bms_profile_form_sent_files($form)) {
            $notice .= BMS_PROFILE_CHOOSE_AGAIN;
        }
        return ['notice' => $notice, 'type' => 'error', 'form' => $form];
    }
    bms_profile_forget_kept_form((int)(bms_current_user()['id'] ?? 0));
    $_SESSION['bms_account_notice'] = ['message' => implode(' ', ['Profile saved.', ...$leftOut]), 'type' => $leftOut === [] ? 'success' : 'warning'];
    bms_redirect(bms_url_path('account.php?section=profile'));
}

function bms_handle_account_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('account');

    $returnTo = bms_stream_safe_return_url(bms_request_text($_GET, 'return_to', bms_request_text($_POST, 'return_to', bms_url_path())));
    $notice = '';
    $noticeType = 'info';
    // It waits for the account it was made for, also where this browser was
    // signed out meanwhile (bms_bind_login_session()). Without one, nothing
    // is asked here: each time a page asks, a remembered device is tried.
    $carried = $_SESSION['bms_account_notice'] ?? null;
    if ($carried !== null) {
        try {
            $signedIn = bms_is_logged_in();
        } catch (Throwable $e) {
            // Who is signed in can't be read: this browser was.
            $signedIn = bms_session_holds_sign_in();
        }
        // Asking can sign another account in, by a device it remembered here.
        $carried = $signedIn ? $_SESSION['bms_account_notice'] ?? null : null;
    }
    // A page that fails says it itself (bms_public_route_answers()).
    if ($carried !== null && !bms_page_is_shown_to_no_one()) {
        unset($_SESSION['bms_account_notice']);
    }
    if (is_array($carried) && (string)($carried['message'] ?? '') !== '') {
        // What became of a form, said on the page the form led to.
        $notice = (string)$carried['message'];
        $noticeType = (string)($carried['type'] ?? 'info');
        bms_public_route_answers($notice);
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && bms_request_text($_GET, 'action') === 'confirm_email') {
        try {
            bms_account_confirm_email_change(bms_request_text($_GET, 'token'));
            $notice = 'Email address confirmed. Your account now uses the new address.';
            $noticeType = 'success';
        } catch (Throwable $e) {
            $notice = bms_public_safe_exception_notice($e);
            $noticeType = 'error';
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && bms_request_text($_GET, 'action') === 'verify') {
        try {
            $verifiedUser = bms_registration_verify_token(bms_request_text($_GET, 'token'));
            if ((string)($verifiedUser['status'] ?? '') === 'active') {
                $notice = 'Email verified. You can sign in now.';
            } else {
                $notice = 'Email verified. Your account is waiting for admin approval.';
            }
            $noticeType = 'success';
        } catch (Throwable $e) {
            $notice = bms_public_safe_exception_notice($e);
            $noticeType = 'error';
        }
    }

    $accountAction = bms_request_text($_GET, 'action');
    $resetToken = bms_request_text($_GET, 'token', bms_request_text($_POST, 'token'));
    $resetTokenValid = false;
    $accountSection = bms_request_text($_GET, 'section');
    $accountSection = $accountSection === 'profile' ? 'profile' : '';

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $accountAction === 'reset') {
        $resetTokenValid = bms_password_recovery_token_is_valid($resetToken);
        if (!$resetTokenValid) {
            $notice = 'Password reset link is invalid or expired.';
            $noticeType = 'error';
            bms_public_route_answers($notice);
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && $accountAction === 'logout') {
        $notice = 'Sign out must be completed from the account page.';
        $noticeType = 'info';
        $accountAction = '';
    }

    // What Edit Profile sent, when a save of it was refused.
    $profileForm = null;
    $profileAnswer = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' ? bms_answer_profile_form() : null;
    if ($profileAnswer !== null) {
        ['notice' => $notice, 'type' => $noticeType, 'form' => $profileForm] = $profileAnswer;
        $accountSection = 'profile';
        // Signing in leads back to it.
        $returnTo = bms_url_path('account.php?section=profile');
    } elseif (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            $action = bms_request_text($_POST, 'action');
            // Of the pages a remembered browser opens at once, one signs it in,
            // and the others show the sign-in form: sent after that, it leads
            // on as the account that is signed in. What it asks for beside
            // that takes the password, as ever.
            $signedInAs = $action === 'login' && !bms_csrf_token_is_valid('account-login') && !bms_request_is_cross_site() && bms_is_logged_in() ? (string)(bms_current_user()['username'] ?? '') : '';
            if ($signedInAs === '') {
                // The forms a visitor uses before signing in may carry the signed
                // token bms_form_token() gave them; every other form needs the
                // session's token.
                bms_verify_csrf(in_array($action, bms_account_public_form_actions(), true) ? 'account-' . $action : '');
            } elseif (bms_normalize_username(bms_request_text($_POST, 'username')) !== $signedInAs) {
                http_response_code(403);
                $action = '';
                $notice = 'You are signed in as “' . $signedInAs . '” already. To use another account, sign out first.';
            } elseif (empty($_POST['remember_me']) && empty($_POST['sign_out_others'])) {
                bms_redirect($returnTo !== '' ? $returnTo : bms_url_path('account.php'));
            } else {
                bms_db_wait_for_change();
            }
            if ($action === 'login') {
                // Every failure reads the same, whether the account is unknown,
                // pending, or inactive, the password is wrong, or there were
                // too many attempts, and every attempt counts toward the
                // sign-in throttle. Account state is never shown here.
                if (bms_attempt_login(bms_request_text($_POST, 'username'), bms_request_text($_POST, 'password'), !empty($_POST['remember_me']) && bms_remember_login_enabled(), !empty($_POST['sign_out_others']))) {
                    bms_redirect($returnTo !== '' ? $returnTo : bms_url_path('account.php'));
                }
                throw new RuntimeException(bms_sign_in_could_not_finish() ? bms_sign_in_again_message() : bms_public_sign_in_failure_message());
            }
            if ($action === 'register') {
                $result = bms_registration_create_public_account(
                    bms_request_text($_POST, 'username'),
                    bms_request_text($_POST, 'display_name'),
                    bms_request_text($_POST, 'email'),
                    bms_request_text($_POST, 'password'),
                    bms_request_text($_POST, 'confirm_password'),
                    bms_request_text($_POST, 'company_url'),
                    bms_request_text($_POST, 'invite_code')
                );
                $user = is_array($result['user'] ?? null) ? $result['user'] : [];
                if (!empty($result['requires_verification'])) {
                    $notice = 'Account created. Check your email to verify the account before signing in.';
                    if (!empty($result['requires_approval'])) {
                        $notice .= ' Admin approval will also be required.';
                    }
                    if ((string)($result['mail_error'] ?? '') !== '') {
                        $notice .= ' The verification email could not be sent. Contact the site admin if the message does not arrive.';
                        error_log('Bonumark Stream verification mail error: ' . (string)$result['mail_error']);
                        $noticeType = 'warning';
                    } else {
                        $noticeType = 'success';
                    }
                } elseif (!empty($result['requires_approval'])) {
                    $notice = 'Account created. It is waiting for admin approval.';
                    $noticeType = 'success';
                } elseif (bms_attempt_login((string)($user['username'] ?? ''), bms_request_text($_POST, 'password'))) {
                    bms_redirect(bms_url_path('account.php'));
                } else {
                    $notice = 'Account created. You can sign in now.';
                    $noticeType = 'success';
                }
            }
            if ($action === 'resend_verification') {
                $notice = bms_registration_resend_verification(bms_request_text($_POST, 'username_or_email'));
                $noticeType = 'success';
            }
            if ($action === 'forgot_password') {
                $notice = bms_password_recovery_request_reset(bms_request_text($_POST, 'username_or_email'));
                $noticeType = 'success';
                $accountAction = 'forgot';
            }
            if ($action === 'reset_password') {
                bms_password_recovery_reset_password(bms_request_text($_POST, 'token'), bms_request_text($_POST, 'new_password'), bms_request_text($_POST, 'confirm_password'));
                $notice = 'Password updated. You can sign in now.';
                $noticeType = 'success';
                $accountAction = '';
                $resetToken = '';
                $resetTokenValid = false;
            }
            if ($action === 'account_details' && bms_is_logged_in()) {
                $result = bms_update_current_user_account(bms_request_text($_POST, 'username'), bms_request_text($_POST, 'email'), bms_request_text($_POST, 'current_password'));
                $saved = match ((string)($result['email_change'] ?? 'none')) {
                    'pending' => 'Account details saved. Open the link sent to ' . (string)$result['pending_email'] . ' to confirm your new email address. Until then your account keeps its current address.',
                    'removed' => 'Account details saved. Your account no longer has an email address, so password recovery by email is unavailable.',
                    default => 'Account details saved.',
                };
                $_SESSION['bms_account_notice'] = ['message' => $saved, 'type' => 'success'];
                bms_redirect(bms_url_path('account.php'));
            }
            if ($action === 'cancel_email_change' && bms_is_logged_in()) {
                $_SESSION['bms_account_notice'] = bms_account_cancel_email_change()
                    ? ['message' => 'Email change cancelled. Its confirmation link no longer works, and your account keeps its current address.', 'type' => 'success']
                    : ['message' => 'No email change is waiting for confirmation.', 'type' => 'info'];
                bms_redirect(bms_url_path('account.php'));
            }
            if ($action === 'sign_out_other_devices' && bms_is_logged_in()) {
                bms_sign_out_other_devices();
                // Where PHP can't give the session a new ID, this browser is
                // signed out too (bms_rebind_current_session()).
                $notice = bms_is_logged_in()
                    ? 'Every other device is signed out, including remembered devices. This browser stays signed in.'
                    : 'Every other device is signed out, including remembered devices. Sign in again on this browser.';
                $noticeType = 'success';
            }
            if ($action === 'password' && bms_is_logged_in()) {
                bms_update_current_user_password(bms_request_text($_POST, 'current_password'), bms_request_text($_POST, 'new_password'), bms_request_text($_POST, 'confirm_password'));
                $notice = bms_is_logged_in() ? 'Password updated.' : 'Password updated. Sign in again with your new password.';
                $noticeType = 'success';
            }
            if ($action === 'logout') {
                bms_logout();
                bms_redirect(bms_url_path('account.php') . bms_signed_out_fragment());
            }
        } catch (Throwable $e) {
            $notice = bms_public_safe_exception_notice($e);
            $noticeType = 'error';
            $postedAction = bms_request_text($_POST, 'action');
            if ($postedAction === 'forgot_password') {
                $accountAction = 'forgot';
            }
            if ($postedAction === 'reset_password') {
                $accountAction = 'reset';
                $resetToken = bms_request_text($_POST, 'token');
                try {
                    $resetTokenValid = bms_password_recovery_token_is_valid($resetToken);
                } catch (Throwable $unread) {
                    // Whether the link still works can't be read: the form
                    // stays, to be sent again.
                    $resetTokenValid = true;
                }
            }
        }
    }

    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' || in_array(bms_request_text($_GET, 'action'), ['confirm_email', 'verify'], true)) {
        bms_public_route_answers($notice);
    }
    $user = bms_is_logged_in() ? bms_current_user() : null;
    $canViewAdmin = $user && bms_current_user_can('view_admin');
    $pendingEmail = $user ? bms_account_pending_email($user) : '';
    // Edit Profile shows the stored Profile, and the account page the counts
    // and the lists: each reads only what it shows.
    $editing = $user && $accountSection === 'profile';
    $keptForm = $editing && $profileAnswer === null ? bms_profile_kept_form((int)$user['id']) : null;
    $showKept = $keptForm !== null && bms_request_text($_GET, 'saved') !== '1';
    if ($showKept) {
        // Typed before the sign-in ended, and kept until it is saved.
        $profileForm = $keptForm;
        $notice = ltrim($notice . ' What you typed before your sign-in ended is back, and not saved yet. Check it, then press Save Profile.' . (bms_profile_form_sent_files($keptForm) ? ' A picture has to be chosen again.' : ''));
        $noticeType = 'warning';
    }
    $accountDashboard = $user && !$editing ? bms_account_dashboard_data($user) : [];
    $profileIdentity = bms_profile_identity_defaults();
    $profileUnreadable = false;
    if ($editing) {
        try {
            $profileIdentity = bms_stored_profile_identity((int)$user['id'], $user);
        } catch (Throwable $e) {
            // Without the form: its blank fields would be saved over the
            // stored Profile.
            bms_log_lookup_failure('bms_stored_profile_identity', $e);
            $profileUnreadable = $profileForm === null;
        }
    }
    $profileFeaturedOptions = $editing ? bms_profile_featured_content_options() : ['stream' => [], 'page' => []];
    $view = [
        'site_name' => (string)bms_setting_or_config('site_name'),
        'style_url' => bms_asset_url('assets/style.css'),
        'script_url' => bms_asset_url('assets/stream.js'),
        // The Profile editor's links, Featured work and photos.
        'profile_editor_script_url' => $editing && !$profileUnreadable ? bms_asset_url('assets/profile-editor.js') : '',
        'sign_out_script_url' => bms_asset_url('assets/sign-out.js'),
        'sign_out_every_copy' => !bms_request_at_base_path(),
        'theme_stylesheet_links' => bms_public_theme_stylesheet_links(),
        'favicon_tags' => bms_site_favicon_tags(),
        'theme_script_tags' => bms_public_theme_script_tags(),
        'body_class' => bms_public_theme_class('account-page'),
        'header_html' => bms_render_public_header('account', null, 'account.php'),
        'footer_html' => bms_render_public_footer('account.php'),
        'notice' => $notice,
        'notice_type' => $noticeType,
        'csrf' => bms_csrf_token(),
        'form_tokens' => $user ? [] : array_combine(bms_account_public_form_actions(), array_map(static fn(string $action): string => bms_form_token('account-' . $action), bms_account_public_form_actions())),
        'return_to' => $returnTo,
        'account_action' => $accountAction,
        'account_section' => $accountSection,
        'password_reset_token' => $resetToken,
        'password_reset_token_valid' => $resetTokenValid,
        'password_recovery_mail_ready' => bms_password_recovery_mail_ready(),
        'forgot_password_url' => bms_url_path('account.php?action=forgot'),
        'sign_in_url' => bms_url_path('account.php'),
        'user' => $user,
        'profile_url' => $user ? bms_public_profile_url_for_user($user) : '',
        'avatar_markup' => $user ? bms_user_avatar_markup($user, 'account-avatar-image', 192, 192) : '',
        'has_avatar' => $user ? bms_user_avatar_url($user) !== '' || bms_profile_image_stored((string)($user['avatar_path'] ?? ''), 'avatar') : false,
        'profile_unreadable' => $profileUnreadable,
        'profile_form' => $editing && !$profileUnreadable ? bms_profile_form_to_show($user, $profileIdentity, $profileForm) : [],
        'profile_visibility_note' => $editing ? bms_activitypub_profile_visibility_note($user) : '',
        'profile_featured_stream_options' => $profileFeaturedOptions['stream'] ?? [],
        'profile_featured_page_options' => $profileFeaturedOptions['page'] ?? [],
        'profile_cover_url' => $user ? bms_profile_image_url((string)($profileIdentity['cover_image_path'] ?? ''), 'cover') : '',
        'has_profile_cover' => $user ? bms_profile_image_stored((string)($profileIdentity['cover_image_path'] ?? ''), 'cover') : false,
        'profile_saved_url' => $showKept ? bms_url_path('account.php?section=profile&saved=1') : '',
        'profile_edit_url' => $user ? bms_url_path('account.php?section=profile') : '',
        'profile_export_url' => $user ? bms_url_path('profile-export.php') : '',
        'profile_export_available' => $user ? class_exists('ZipArchive') : false,
        'account_url' => bms_url_path('account.php'),
        'account_pending_email' => $pendingEmail,
        'account_dashboard' => $accountDashboard,
        'account_post_counts' => $accountDashboard['post_counts'] ?? ['published' => 0, 'draft' => 0, 'total' => 0],
        'account_comment_counts' => $accountDashboard['comment_counts'] ?? ['approved' => 0, 'pending' => 0, 'trash' => 0, 'total' => 0],
        'account_recent_comments' => $accountDashboard['recent_comments'] ?? [],
        'account_recent_posts' => $accountDashboard['recent_posts'] ?? [],
        'account_role_label' => $accountDashboard['role_label'] ?? '',
        'account_status_label' => $accountDashboard['status_label'] ?? '',
        'account_visibility_label' => $accountDashboard['visibility_label'] ?? '',
        'account_email_status_label' => $accountDashboard['email_status_label'] ?? '',
        'account_member_since' => $accountDashboard['member_since'] ?? '',
        'account_can_write_posts' => !empty($accountDashboard['can_write_posts']),
        'account_can_comment' => !empty($accountDashboard['can_comment']),
        'can_view_admin' => $canViewAdmin,
        'admin_url' => $canViewAdmin ? bms_admin_url() : '',
        'admin_label' => 'Open Admin',
        'comment_registration_enabled' => bms_comment_registration_enabled(),
        'registration_enabled' => bms_public_registration_enabled(),
        'remember_login_enabled' => bms_remember_login_enabled(),
        'remember_login_days' => bms_remember_login_days(),
        'registration_mode' => bms_registration_mode(),
        'registration_invite_required' => bms_registration_invite_required(),
        'registration_requires_admin_approval' => bms_registration_require_admin_approval(),
        'registration_default_role' => bms_registration_default_role(),
        'registration_default_role_label' => bms_role_label(bms_registration_default_role()),
        'registration_requires_email_verification' => bms_registration_require_email_verification(),
        'registration_mail_ready' => bms_registration_mail_ready(),
        'verification_resend_available' => bms_registration_require_email_verification() && bms_registration_mail_ready(),
    ];

    $page = bms_render_public_theme_template('account', $view);
    // Asked for on its own, the page is not shown with less than there is:
    // a visitor would read that nobody is signed in, or that there are no
    // comments.
    $failure = bms_public_route_failure();
    if ($failure !== null) {
        throw $failure;
    }
    echo $page;
}

function bms_handle_profile_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('profile');

    $user = bms_profile_route_user();
    $html = bms_profile_page_html($user);
    if (!$user) {
        http_response_code(404);
    }

    echo $html;
}

/**
 * The account a profile request shows, or null. Username is the canonical
 * public profile identifier. The numeric id query remains as a
 * compatibility fallback for old direct links, but display names are never
 * treated as routable identifiers. A username or id that is not plain text,
 * such as ?user[]=x, names no account.
 */
function bms_profile_route_user(): ?array
{
    $id = isset($_GET['id']) && is_numeric($_GET['id']) ? (int)$_GET['id'] : 0;
    $named = $_GET['user'] ?? $_GET['username'] ?? '';
    $username = is_string($named) ? trim($named) : '';

    if ($username !== '') {
        return bms_find_public_user_by_username($username);
    }
    if ($id > 0) {
        return bms_find_public_user_by_id($id);
    }
    if (!is_string($named)) {
        return null;
    }
    $current = bms_current_user();
    return (int)($current['id'] ?? 0) > 0 ? bms_find_public_user_by_id((int)$current['id']) : null;
}



function bms_stream_route_page_number(): int
{
    foreach (['stream_page', 'page', 'paged'] as $key) {
        if (isset($_GET[$key]) && is_numeric($_GET[$key])) {
            return max(1, (int)$_GET[$key]);
        }
    }

    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $path = parse_url($requestUri, PHP_URL_PATH);
    $path = is_string($path) ? $path : $requestUri;

    if (preg_match('#(?:^|/)stream/page/([0-9]+)(?:/|$)#', $path, $matches) === 1) {
        return max(1, (int)$matches[1]);
    }


    return 1;
}

function bms_stream_route_is_archive_request(string $slug, int $pageNumber): bool
{
    if ($pageNumber > 1 || isset($_GET['stream_page']) || isset($_GET['page']) || isset($_GET['paged'])) {
        return true;
    }

    $requestUri = (string)($_SERVER['REQUEST_URI'] ?? '');
    $path = parse_url($requestUri, PHP_URL_PATH);
    $path = is_string($path) ? $path : $requestUri;

    if ($slug === 'page' || $slug === 'stream') {
        return true;
    }

    if (preg_match('#(?:^|/)stream/page(?:/[0-9]+)?/?$#', $path) === 1) {
        return true;
    }

    return false;
}

function bms_handle_stream_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('stream');
    require_once __DIR__ . '/renderer.php';

    $pageNumber = bms_stream_route_page_number();
    $rawSlug = trim(bms_request_text($_GET, 'slug'));
    $slug = $rawSlug !== '' ? bms_slugify($rawSlug) : '';

    // Archive pagination must win over slug handling so /stream/page/2/
    // and the Load More query route stay archive requests, not single-post requests.
    if (bms_stream_route_is_archive_request($slug, $pageNumber)) {
        echo bms_render_stream_index_from_database(false, $pageNumber, 'archive', bms_stream_request_after());
        return;
    }

    if ($slug !== '') {
        $page = bms_find_database_content_by_slug_status($slug, 'published', 'stream');
        if (!$page) {
            $aliasTarget = bms_activitypub_permalink_alias_target($slug);
            if ($aliasTarget !== '') {
                http_response_code(301);
                bms_redirect($aliasTarget);
            }
            http_response_code(404);
            echo bms_render_public_not_found('stream-single', 'Stream post not found.', 'The requested stream post could not be found.');
            return;
        }
        echo bms_render_stream_single($page);
        return;
    }

    echo bms_render_stream_index_from_database(false, $pageNumber, 'archive');
}

function bms_handle_page_public_route(): void
{
    bms_handle_page_route();
}

function bms_handle_comments_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('comments');
    $slug = bms_slugify(bms_request_text($_POST, 'slug', bms_request_text($_GET, 'slug')));
    $notice = '';
    $stored = false;
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        try {
            bms_verify_csrf();
            $status = bms_create_comment($slug, bms_request_text($_POST, 'body'), bms_request_text($_POST, 'comment_request_key'));
            $stored = true;
            $notice = $status === 'approved' ? 'Comment posted.' : 'Comment saved for review.';
            // A page that fails says it itself (bms_public_route_answers()).
            bms_public_route_answers($notice);
        } catch (BmsCommentRateLimitException $e) {
            http_response_code(429);
            header('Retry-After: ' . $e->retryAfterSeconds());
            $notice = $e->getMessage();
        } catch (Throwable $e) {
            http_response_code(400);
            $notice = bms_public_safe_exception_notice($e, 'Comment could not be saved. Check the form and try again.');
        }
    }
    header('Content-Type: text/html; charset=UTF-8');
    header('Cache-Control: no-store');
    $level = ob_get_level();
    try {
        echo bms_render_comments_panel($slug, $notice);
    } catch (Throwable $e) {
        if (!$stored) {
            throw $e;
        }
        // The comment is stored, whatever can't be read after it.
        while (ob_get_level() > $level && @ob_end_clean()) {
            // Until one that can't be ended.
        }
        bms_log_sanitized_exception('comments-after-a-comment', $e, 'public page failed', bms_database_error_in($e) === null);
        echo '<p class="comment-notice" role="status">' . htmlspecialchars($notice, ENT_QUOTES, 'UTF-8') . ' The comments can\'t be shown right now. Open this page again in a few minutes.</p>';
    }
}


/**
 * Lets browsers and shared caches keep a response that is the same for every
 * visitor, such as a feed, for $seconds. A request that started a session
 * never qualifies: a response tied to a session must not be stored, so it
 * gets the no-cache headers of a page with a session. A session PHP started
 * on its own, as with session.auto_start, has already ended
 * (bms_end_session_started_by_php()), so a feed is kept as without one.
 */
function bms_send_public_cache_headers(int $seconds = 300): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        bms_send_session_no_cache_headers(true);
        return;
    }
    if (headers_sent()) {
        return;
    }
    header('Cache-Control: public, max-age=' . $seconds);
    // With its own Expires, Apache's mod_expires leaves the response alone.
    header('Expires: ' . gmdate('D, d M Y H:i:s', time() + $seconds) . ' GMT');
}

function bms_handle_feed_route(string $feedType = 'root'): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('feed');
    require_once __DIR__ . '/renderer.php';
    header('Content-Type: application/rss+xml; charset=UTF-8');
    bms_send_public_cache_headers();
    echo bms_render_rss_feed_from_database($feedType === 'stream' ? 'stream' : 'root');
}

function bms_handle_sitemap_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('sitemap');
    if (!bms_sitemap_enabled()) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=UTF-8');
        echo 'Sitemap disabled.';
        return;
    }
    // sitemap.xml lists every URL, or, past bms_sitemap_url_limit() URLs,
    // is a sitemap index of sitemap.xml?page=1, ?page=2, and so on.
    $pageParameter = $_GET['page'] ?? null;
    $page = 0;
    if ($pageParameter !== null) {
        $page = is_string($pageParameter) && preg_match('/^[1-9][0-9]{0,8}$/D', $pageParameter) === 1 ? (int)$pageParameter : -1;
    }
    $document = $page < 0 ? ['status' => 404] : bms_sitemap_document($page);
    if ($document['status'] !== 200) {
        http_response_code($document['status']);
        header('Content-Type: text/plain; charset=UTF-8');
        if ($document['status'] === 404) {
            echo 'Sitemap not found.';
            return;
        }
        // Another request is still making it, or this network has had too
        // many made.
        header('Retry-After: ' . $document['retry_after']);
        bms_send_session_no_cache_headers();
        echo 'The sitemap is not ready. Try again in a moment.';
        return;
    }
    header('Content-Type: application/xml; charset=UTF-8');
    bms_send_public_cache_headers();
    if (isset($document['file'])) {
        // A finished file goes out as it is read, not held back in memory.
        if (bms_finish_public_route()) {
            fpassthru($document['file']);
        }
        return;
    }
    echo $document['text'];
}

function bms_handle_robots_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('robots');
    header('Content-Type: text/plain; charset=UTF-8');
    bms_send_public_cache_headers();
    echo bms_render_robots_txt();
}

function bms_handle_search_route(): void
{
    if (!bms_is_installed()) {
        bms_redirect_to_installer();
    }
    bms_run_public_scheduled_posts_check('search');

    require_once __DIR__ . '/renderer.php';
    require_once __DIR__ . '/pages.php';
    $query = trim(bms_request_text($_GET, 'q', bms_request_text($_GET, 's')));
    $retryAfter = $query !== '' ? bms_search_rate_limit_retry_after() : 0;
    if ($retryAfter > 0) {
        http_response_code(429);
        header('Retry-After: ' . $retryAfter);
        echo bms_render_stream_search($query, 1, true);
        return;
    }
    echo bms_render_stream_search($query, bms_search_request_page_number());
}

/**
 * Searches are limited per client address, an IPv6 /64 counting as one: at
 * most 30 in a minute. A search reads the text of every published Stream
 * Post, and a page of results, including one Load More fetches, is one
 * search; the search page without a query is not. The signed-in owner is not
 * limited. A refused search is not counted.
 *
 * Returns 0 when this search may run, or the seconds until it may. The
 * searches are kept in the shared rate limit store; see throttle.php. When
 * the store cannot be used, including before migration 0039 has created it,
 * searches run without the limit.
 */
function bms_search_rate_limit_retry_after(): int
{
    if (bms_current_user_can('view_admin')) {
        return 0;
    }
    try {
        $take = bms_throttle_take('search', [bms_client_network_key(bms_client_address())], 30, 60);
    } catch (BmsThrottleUnavailableException $e) {
        return 0;
    }
    return $take['allowed'] ? 0 : $take['retry_after'];
}

function bms_dispatch_public_route(string $route): bool
{
    $route = strtolower(trim($route));
    if ($route === 'profile') {
        bms_handle_profile_route();
        return true;
    }
    if ($route === 'account') {
        bms_handle_account_route();
        return true;
    }
    if ($route === 'following' || $route === 'following_conversation') {
        bms_handle_activitypub_following_route($route === 'following_conversation');
        return true;
    }
    if ($route === 'stream') {
        bms_handle_stream_route();
        return true;
    }
    if ($route === 'page') {
        bms_handle_page_public_route();
        return true;
    }
    if ($route === 'comments') {
        bms_handle_comments_route();
        return true;
    }
    if ($route === 'search') {
        bms_handle_search_route();
        return true;
    }
    if ($route === 'feed') {
        bms_handle_feed_route(bms_request_text($_GET, 'feed_type', 'root'));
        return true;
    }
    if ($route === 'sitemap') {
        bms_handle_sitemap_route();
        return true;
    }
    if ($route === 'robots') {
        bms_handle_robots_route();
        return true;
    }
    return false;
}
