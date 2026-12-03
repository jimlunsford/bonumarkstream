<?php
/**
 * Sign-in returns to the page that asked for it: HTTP regression test
 * (Work 55B).
 *
 * Opening an Admin page while signed out leads to the sign-in page with the
 * page to return to, and signing in opens that page instead of the
 * Dashboard, on a site at the root and on a site in a folder. A return
 * address that is not a path on this site, such as another site's address
 * or a path outside the site's folder, is refused: signing in opens the
 * Dashboard. A form sent while signed out is not repeated: its sign-in
 * opens the Dashboard.
 *
 * BMS_LOGIN_RETURN_TEST_SOURCE optionally selects the application tree to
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

$source = (string)getenv('BMS_LOGIN_RETURN_TEST_SOURCE') ?: dirname(__DIR__);

/**
 * The path a browser opens on the site for a redirect location received on
 * $from (a path from the server's root), or '' when it leads to another
 * site. Follows the URL rules that matter here: tabs and line breaks are
 * dropped, a backslash reads as a slash, a location may be relative.
 */
function lr_site_path(string $site, string $location, string $from = '/'): string
{
    $address = bts_site($site)['address'];
    $resolved = str_replace('\\', '/', preg_replace('/[\t\n\r]/', '', $location) ?? '');
    if (preg_match('#^([a-z][a-z0-9+.-]*):(.*)$#is', $resolved, $match) === 1) {
        if (strtolower($match[1]) !== 'http') {
            return '';
        }
        $resolved = $match[2];
    }
    if (str_starts_with($resolved, '//')) {
        if (!str_starts_with($resolved, '//' . $address . '/')) {
            return '';
        }
        $resolved = substr($resolved, strlen('//' . $address));
    }
    if ($resolved === '') {
        return '';
    }
    if (!str_starts_with($resolved, '/')) {
        $directory = rtrim(str_replace('\\', '/', dirname((string)parse_url($from, PHP_URL_PATH) . 'x')), '/');
        $resolved = $directory . '/' . $resolved;
    }
    return $resolved;
}

/** Sign in on the sign-in page at $loginPath and return the redirect location, or '' without one. */
function lr_sign_in(string $site, string $loginPath): string
{
    $jar = [];
    $page = bts_request($site, $loginPath, $jar);
    $fields = bts_form_fields($page['body'], 'name="password"');
    $fields['username'] = 'owner';
    $fields['password'] = BTS_OWNER_PASSWORD;
    $response = bts_request($site, $loginPath, $jar, $fields);
    return $response['status'] === 302 ? $response['location'] : '';
}

foreach (['' => 'at the root', '/blog' => 'in a folder'] as $folder => $label) {
    // Requests name a path inside the site's folder; addresses the site sends
    // name the path from the server's root, folder included.
    $site = bts_site_start(['source' => $source, 'path' => $folder]);
    $inside = static fn(string $path): string => $folder !== '' && str_starts_with($path, $folder . '/') ? substr($path, strlen($folder)) : $path;
    $dashboard = [$folder . '/admin', $folder . '/admin/', $folder . '/admin/index.php'];

    bts_section('Signing in returns to the Admin page that asked for it, ' . $label, static function () use ($site, $folder, $inside, $dashboard): void {
        $visitor = [];
        $requested = '/admin/settings.php?section=reading';
        $response = bts_request($site, $requested, $visitor);
        $login = lr_site_path($site, $response['location']);
        bts_check($response['status'] === 302 && str_starts_with($login, $folder . '/admin/login.php'), 'A signed-out visit leads to the sign-in page');
        parse_str((string)parse_url($login, PHP_URL_QUERY), $query);
        bts_check((string)($query['return_to'] ?? '') === $folder . $requested, 'The sign-in page is asked to return to the page');
        $page = bts_request($site, $inside($login), $visitor);
        bts_check(($fields = bts_form_fields($page['body'], 'name="password"')) !== [] && (string)($fields['return_to'] ?? '') === $folder . $requested, 'The sign-in form carries the page to return to');
        bts_check(lr_site_path($site, lr_sign_in($site, $inside($login))) === $folder . $requested, 'Signing in opens the page that asked for it');

        $home = bts_request($site, '/admin/', $visitor);
        bts_check(lr_site_path($site, $home['location']) === $folder . '/admin/login.php', 'Opening the Dashboard while signed out asks for nothing more');
        bts_check(in_array(lr_site_path($site, lr_sign_in($site, '/admin/login.php')), $dashboard, true), 'Signing in without a page to return to opens the Dashboard');

        $form = bts_request($site, '/admin/pin.php', $visitor, ['file' => 'any.md', 'action' => 'pin']);
        $formLogin = lr_site_path($site, $form['location']);
        bts_check($form['status'] === 302 && str_starts_with($formLogin, $folder . '/admin/login.php') && !str_contains($formLogin, 'return_to'), 'A form sent while signed out is not returned to');
    });

    bts_section('A return address that is not on this site is refused, ' . $label, static function () use ($site, $folder, $dashboard): void {
        $refused = [
            'https://elsewhere.example/admin/',
            '//elsewhere.example/admin/',
            '/\\elsewhere.example/admin/',
            "/\t/elsewhere.example/admin/",
            "/\n/elsewhere.example/admin/",
            'https:elsewhere.example',
        ];
        if ($folder !== '') {
            $refused[] = '/another-folder/admin/';
        }
        foreach ($refused as $index => $value) {
            $location = lr_sign_in($site, '/admin/login.php?return_to=' . rawurlencode($value));
            $path = lr_site_path($site, $location, $folder . '/admin/login.php');
            bts_check($path !== '', 'Signing in with return address ' . ($index + 1) . ' stays on this site');
            bts_check(in_array($path, $dashboard, true), 'Signing in with return address ' . ($index + 1) . ' opens the Dashboard');
        }
        $location = lr_sign_in($site, '/admin/login.php?return_to=' . rawurlencode($folder . '/stream/'));
        bts_check(lr_site_path($site, $location) === $folder . '/stream/', 'A public page on this site is still returned to');
    });
}

bts_finish('Login return test');
