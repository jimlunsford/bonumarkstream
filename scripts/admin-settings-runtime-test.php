<?php
/**
 * General Settings HTTP contract regression test against a disposable install
 * (scripts/fixtures/disposable-site.php).
 *
 * It also reads the screen as rendered (linked stylesheet, the one flat form
 * and its single save action, the closed read-only installation details and
 * the Site Identity link) and submits the form as rendered. With General,
 * Writing or Reading open in two tabs, the older one changes only what was
 * changed in it (Work 93).
 *
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and removed.
 * Application files, sessions and the loopback HTTP server are temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

function bms_settings_test_values(PDO $pdo, string $prefix): array
{
    return $pdo->query("SELECT setting_key, setting_value FROM `{$prefix}settings` WHERE setting_key IN ('site_name','site_tagline','site_admin_email','timezone','base_url','base_path') ORDER BY setting_key")->fetchAll(PDO::FETCH_KEY_PAIR);
}

/**
 * A rendered page read as a browser reads it: its HTML, the document title,
 * the first h1, an XPath over the document, and body, the content an Admin
 * screen shows below the shared Admin navigation and notices
 * (div.admin-page-body; the whole document on a public page).
 */
function bms_settings_test_screen(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $body = $xpath->query('//div[' . bms_settings_test_class('admin-page-body') . ']')->item(0) ?? $document->documentElement;
    return ['html' => $html, 'xpath' => $xpath, 'body' => $body, 'title' => trim((string)$xpath->evaluate('string(//title)')), 'h1' => bms_settings_test_text($xpath->query('//h1')->item(0))];
}

/** An XPath test that the node has the class $class. */
function bms_settings_test_class(string $class): string
{
    return 'contains(concat(" ", normalize-space(@class), " "), " ' . $class . ' ")';
}

/** A node's text as a reader sees it, spaces collapsed; '' for no node. */
function bms_settings_test_text(?DOMNode $node): string
{
    return $node === null ? '' : trim((string)preg_replace('/\s+/u', ' ', $node->textContent));
}

/** The nodes $query finds, from $context or the screen's body, in document order. */
function bms_settings_test_nodes(array $screen, string $query, ?DOMNode $context = null): array
{
    return iterator_to_array($screen['xpath']->query($query, $context ?? $screen['body']), false);
}

/** The text of every node $query finds, from $context or the screen's body. */
function bms_settings_test_texts(array $screen, string $query, ?DOMNode $context = null): array
{
    return array_map('bms_settings_test_text', bms_settings_test_nodes($screen, $query, $context));
}

/**
 * The fields a browser submits for $form, as PHP reads them: unchecked
 * boxes, disabled controls and buttons are left out.
 */
function bms_settings_test_form(array $screen, ?DOMNode $form): array
{
    $pairs = [];
    foreach ($form === null ? [] : bms_settings_test_nodes($screen, './/input[@name] | .//select[@name] | .//textarea[@name]', $form) as $control) {
        $type = strtolower($control->getAttribute('type'));
        if ($control->hasAttribute('disabled') || in_array($type, ['submit', 'button', 'file', 'image', 'reset'], true)
            || (in_array($type, ['checkbox', 'radio'], true) && !$control->hasAttribute('checked'))) {
            continue;
        }
        $value = $control->getAttribute('value');
        if ($control->nodeName === 'textarea') {
            $value = $control->textContent;
        } elseif ($control->nodeName === 'select') {
            $options = bms_settings_test_nodes($screen, './/option[@selected]', $control) ?: bms_settings_test_nodes($screen, './/option[not(@disabled)]', $control);
            $value = $options === [] ? '' : ($options[0]->hasAttribute('value') ? $options[0]->getAttribute('value') : $options[0]->textContent);
        }
        $pairs[] = rawurlencode($control->getAttribute('name')) . '=' . rawurlencode($value);
    }
    parse_str(implode('&', $pairs), $fields);
    return $fields;
}

/**
 * Whether the page links the stylesheet at $path, such as
 * /assets/admin-settings.css, and the site serves it as CSS: the h=
 * fingerprint of the link is the start of the SHA-256 of the file served.
 */
function bms_settings_test_stylesheet(string $site, array $screen, string $path): bool
{
    foreach (bms_settings_test_nodes($screen, '//link[@rel="stylesheet"][@href]') as $link) {
        $href = $link->getAttribute('href');
        if ((string)parse_url($href, PHP_URL_PATH) !== $path) {
            continue;
        }
        parse_str((string)parse_url($href, PHP_URL_QUERY), $query);
        $jar = [];
        $css = bts_request($site, $href, $jar);
        return $css['status'] === 200 && str_starts_with(bts_header($css, 'Content-Type'), 'text/css') && $css['body'] !== ''
            && ($query['h'] ?? '') === substr(hash('sha256', $css['body']), 0, 16);
    }
    return false;
}

$site = bts_site_start([
    // A config.php this test changes is read again at once.
    'php_ini' => ['opcache.enable=0'],
    'timezone' => 'America/Indiana/Indianapolis',
    'config' => ['site_name' => 'Settings Fixture', 'site_tagline' => 'Saved tagline', 'site_admin_email' => 'saved@example.test'],
    'accounts' => ['commenter' => 'commenter'],
]);
$base = bts_site($site)['base'];
$prefix = bts_site($site)['prefix'];
$pdo = bts_pdo();
$migrationCount = (int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn();
bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

$guest = [];
$original = bms_settings_test_values($pdo, $prefix);
$response = bts_request($site, '/admin/settings.php', $guest, ['site_name' => 'Unauthorized']);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/login.php'), 'Unauthenticated settings POST redirects to login');
bts_expect(bms_settings_test_values($pdo, $prefix) === $original, 'Unauthenticated POST leaves settings unchanged');

$sessions = [];
$loginTokens = [];
foreach (['owner', 'commenter'] as $username) {
    $login = bts_sign_in($site, $username);
    $loginTokens[$username] = $login['token'];
    bts_expect($login['response']['status'] === 302, ucfirst($username) . ' fixture authenticates through real login');
    $sessions[$username] = $login['cookies'];
}
$response = bts_request($site, '/admin/settings.php', $sessions['commenter'], ['csrf_token' => $loginTokens['commenter'], 'site_name' => 'Unauthorized']);
bts_expect($response['status'] === 403 && str_contains($response['body'], 'You do not have permission') && bms_settings_test_values($pdo, $prefix) === $original, 'Authenticated commenter with a valid CSRF token cannot modify General Settings');

$response = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_expect($response['status'] === 200, 'General Settings loads for owner');
foreach (['site_name' => ['160', 'Settings Fixture'], 'site_tagline' => ['500', 'Saved tagline'], 'site_admin_email' => ['190', 'saved@example.test']] as $field => [$max, $value]) {
    preg_match('/<input\b[^>]*name="' . $field . '"[^>]*>/', $response['body'], $input);
    bts_expect(isset($input[0]) && str_contains($input[0], 'maxlength="' . $max . '"') && str_contains($input[0], 'value="' . $value . '"'), $field . ' preserves saved value and maxlength');
    bts_expect(str_contains($response['body'], 'for="' . $field . '"'), $field . ' has an explicit label');
}
bts_expect((bool)preg_match('/<option\s+value="America\/Indiana\/Indianapolis"[^>]*selected/', $response['body']), 'Timezone selection retains its actual IANA identifier');
bts_expect(str_contains($response['body'], 'for="timezone"') && str_contains($response['body'], 'site-identity.php'), 'Timezone label and Site Identity destination are present');

// The screen as rendered: one flat form with one save action, the read-only
// installation details closed below it, and the link to Site Identity.
$screen = bms_settings_test_screen($response['body']);
bts_check(bms_settings_test_stylesheet($site, $screen, '/assets/admin-settings.css'), 'General Settings links the served Settings stylesheet');
bts_check_same([$screen['title'], $screen['h1']], ['General settings | Bonumark Stream Admin', 'General settings'], 'General Settings screen title and heading');
$general = bms_settings_test_nodes($screen, './div[' . bms_settings_test_class('settings-general') . ']')[0] ?? null;
bts_check_same(array_map(static fn(DOMElement $node): string => trim($node->nodeName . ' ' . $node->getAttribute('class')), $general === null ? [] : bms_settings_test_nodes($screen, './*', $general)), ['form settings-general-form', 'details settings-installation-details', 'p settings-general-identity'], 'General Settings shows its form, then the installation details and the Site Identity link');
$generalForm = bms_settings_test_nodes($screen, './div/form[' . bms_settings_test_class('settings-general-form') . ']')[0] ?? null;
bts_check_same(bms_settings_test_texts($screen, './/label', $generalForm), ['Site name', 'Tagline', 'Admin email', 'Your current password', 'Timezone'], 'General Settings form labels');
bts_check_same(array_keys(bms_settings_test_form($screen, $generalForm)), ['csrf_token', 'shown', 'site_name', 'site_tagline', 'site_admin_email', 'current_password', 'timezone'], 'General Settings form fields');
bts_check($generalForm !== null && bms_settings_test_nodes($screen, './/section | .//fieldset | .//details', $generalForm) === [], 'General Settings form is flat, with no sections inside');
bts_check_same(bms_settings_test_texts($screen, './/button | .//input[@type="submit"]'), ['Save changes'], 'General Settings has one save action');
bts_check_same(bms_settings_test_texts($screen, './/button[not(@type) or @type="submit"] | .//input[@type="submit"]', $generalForm), ['Save changes'], 'General Settings save action submits the form');
$installation = bms_settings_test_nodes($screen, './div/details[' . bms_settings_test_class('settings-installation-details') . ']')[0] ?? null;
$installationRows = [];
foreach ($installation === null ? [] : bms_settings_test_nodes($screen, './/dl/div', $installation) as $row) {
    $installationRows[bms_settings_test_text(bms_settings_test_nodes($screen, './dt', $row)[0] ?? null)] = bms_settings_test_text(bms_settings_test_nodes($screen, './dd', $row)[0] ?? null);
}
bts_check_same([
    $installation !== null && $installation->hasAttribute('open'),
    array_values(array_filter(array_map('bms_settings_test_text', bms_settings_test_nodes($screen, './summary/node()', $installation ?? $screen['body'])))),
    $installationRows,
    count($installation === null ? [] : bms_settings_test_nodes($screen, './/input | .//select | .//textarea | .//button', $installation)),
], [false, ['Installation details', 'Site URL and base path. Read only.'], ['Site URL' => $base, 'Base path' => '/'], 0], 'Installation details start closed and show the site URL and base path read only');
$identityLinks = array_map(static fn(DOMElement $link): string => bms_settings_test_text($link) . ' -> ' . $link->getAttribute('href'), bms_settings_test_nodes($screen, './div/p[' . bms_settings_test_class('settings-general-identity') . ']/a'));
bts_check_same($identityLinks, ['Open Site identity -> /admin/site-identity.php'], 'General Settings links Site Identity');
$identity = bts_request($site, '/admin/site-identity.php', $sessions['owner']);
bts_check($identity['status'] === 200 && bms_settings_test_screen($identity['body'])['h1'] === 'Site Identity', 'The Site Identity link opens Site Identity');
bts_check(bms_settings_test_nodes($screen, '//*[' . bms_settings_test_class('settings-summary-grid') . ' or ' . bms_settings_test_class('settings-workflow-hero') . ']') === [], 'General Settings shows no summary grid or workflow hero');
$rendered = bts_request($site, '/admin/settings.php', $sessions['owner'], bms_settings_test_form($screen, $generalForm));
$after = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_check($rendered['status'] === 302 && str_ends_with($rendered['location'], '/admin/settings.php') && str_contains($after['body'], 'General settings saved.') && bms_settings_test_values($pdo, $prefix) === $original, 'General Settings form as rendered saves its values unchanged');
$token = bts_token($response['body']);
$form = ['csrf_token' => $token, 'site_name' => '  Saved & Updated  ', 'site_tagline' => '<script>alert(1)</script><a href="https://example.test/safe" onclick="evil()">Safe</a><a href="javascript:evil()">Bad</a>', 'site_admin_email' => '  new@example.test  ', 'current_password' => BTS_OWNER_PASSWORD, 'timezone' => 'Pacific/Auckland', 'base_url' => 'https://unexpected.example', 'base_path' => '/unexpected'];
foreach (['missing' => '', 'invalid' => 'wrong-token'] as $kind => $badToken) {
    $response = bts_request($site, '/admin/settings.php', $sessions['owner'], array_replace($form, ['csrf_token' => $badToken]));
    bts_expect($response['status'] === 403 && bms_settings_test_values($pdo, $prefix) === $original, ucfirst($kind) . ' CSRF token cannot save');
}
$response = bts_request($site, '/admin/settings.php', $sessions['owner'], $form);
bts_expect($response['status'] === 302 && str_ends_with($response['location'], '/admin/settings.php'), 'Valid submission redirects to General Settings');
$saved = bms_settings_test_values($pdo, $prefix);
bts_expect($saved['site_name'] === 'Saved & Updated' && $saved['site_admin_email'] === 'new@example.test' && $saved['timezone'] === 'Pacific/Auckland', 'Valid values are trimmed and persisted with timezone semantics');
bts_expect(!str_contains($saved['site_tagline'], '<script') && !str_contains($saved['site_tagline'], 'onclick') && !str_contains($saved['site_tagline'], 'javascript:') && str_contains($saved['site_tagline'], 'href="https://example.test/safe"'), 'Tagline sanitizer removes unsafe markup and retains safe links');
bts_expect($saved['base_url'] === $base && $saved['base_path'] === '', 'Installation URL and base path remain read-only');
$response = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_expect(str_contains($response['body'], 'General settings saved.') && str_contains($response['body'], 'value="Saved &amp; Updated"'), 'Successful redirect shows accurate success and escaped saved name');

$invalid = array_replace($form, ['site_name' => 'Unsaved Name', 'site_admin_email' => 'not-an-email', 'timezone' => 'Asia/Tokyo']);
$response = bts_request($site, '/admin/settings.php', $sessions['owner'], $invalid);
bts_expect($response['status'] === 302 && bms_settings_test_values($pdo, $prefix) === $saved, 'Invalid email redirects without changing any setting');
$response = bts_request($site, '/admin/settings.php', $sessions['owner']);
bts_expect(str_contains($response['body'], 'Enter a valid admin email') && !str_contains($response['body'], 'General settings saved.') && !str_contains($response['body'], 'value="Unsaved Name"') && str_contains($response['body'], 'value="Saved &amp; Updated"'), 'Invalid submission retains established saved-value behavior without false success');

$response = bts_request($site, '/admin/settings.php', $sessions['owner'], array_replace($form, ['site_name' => ' ', 'site_admin_email' => '', 'timezone' => 'Not/A_Timezone']));
$fallbacks = bms_settings_test_values($pdo, $prefix);
bts_expect($response['status'] === 302 && $fallbacks['site_name'] === 'Bonumark Stream' && $fallbacks['site_admin_email'] === '' && $fallbacks['timezone'] === 'UTC', 'Blank name/email and invalid timezone preserve existing fallbacks');

// Work 86F: a stored time zone that PHP leaves out of its list stays, and the
// tagline and the footer text show as they were typed.
$store = static function (string $key, string $value) use ($pdo, $prefix): void {
    $pdo->prepare("INSERT INTO `{$prefix}settings` (setting_key, setting_value, updated_at) VALUES (?, ?, UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)")->execute([$key, $value]);
};
$value = static fn(string $key): string => (string)$pdo->query("SELECT setting_value FROM `{$prefix}settings` WHERE setting_key = " . $pdo->quote($key))->fetchColumn();
$renamed = array_values(array_filter(['Europe/Kiev', 'America/Godthab', 'Asia/Rangoon', 'US/Eastern'], static fn(string $zone): bool => !in_array($zone, DateTimeZone::listIdentifiers(), true) && @timezone_open($zone) !== false))[0] ?? '';
$general = static fn(): array => bts_form_fields((string)bts_request($site, '/admin/settings.php', $sessions['owner'])['body'], 'name="site_name"');
if ($renamed === '') {
    // As where the system's time zones, without the earlier names, are PHP's.
    bts_skip('A site on a zone that was renamed', 'this PHP knows none of them');
}
foreach (($renamed === '' ? [] : [$renamed => $renamed]) + ['Pacific/Auckland' => 'Pacific/Auckland'] as $stored => $kept) {
    $store('timezone', $stored);
    $fields = $general();
    bts_request($site, '/admin/settings.php', $sessions['owner'], ['site_name' => 'Another name'] + $fields);
    bts_check($fields['timezone'] === $kept && $value('timezone') === $kept, 'A site on ' . $stored . ' has ' . $kept . ' chosen in General, and after a save of another field (' . $fields['timezone'] . ', ' . $value('timezone') . ')');
}

// Work 87: so does one this PHP doesn't know, and System Check and General
// say that the site runs on UTC.
$unknown = 'The site’s time zone is Not/A_Timezone, which this server’s PHP doesn’t know. The site runs on UTC until you choose another.';
$zoneRow = static function () use ($site, &$sessions): string {
    preg_match_all('#<article class="system-check-row">(.*?)</article>#s', bts_request($site, '/admin/system-check.php', $sessions['owner'])['body'], $rows);
    return (string)(array_values(array_filter($rows[1], static fn(string $row): bool => str_contains($row, '<h3>Time zone</h3>')))[0] ?? '');
};
$store('timezone', 'Not/A_Timezone');
$configFile = bts_site($site)['root'] . '/_bonumark_stream/config.php';
$config = (string)file_get_contents($configFile);
foreach (['in its settings' => true, 'in config.php' => false] as $where => $inSettings) {
    if (!$inSettings) {
        $pdo->exec("DELETE FROM `{$prefix}settings` WHERE setting_key = 'timezone'");
        $written = (string)preg_replace("/('timezone'\\s*=>\\s*)'[^']*'/", "$1'Not/A_Timezone'", $config, 1, $count);
        file_put_contents($configFile, $count === 1 ? $written : (string)preg_replace('/return (array \\(|\\[)/', "return $1'timezone' => 'Not/A_Timezone',", $config, 1));
        bts_run($site, 'bts_out(true);');
    }
    $screen = bts_request($site, '/admin/settings.php', $sessions['owner'])['body'];
    $row = $zoneRow();
    bts_check(str_contains($row, 'WARN') && str_contains(html_entity_decode($row, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $unknown) && preg_match('#<a [^>]*href="[^"]*/admin/settings\.php">Choose a time zone in General</a>#', $row) === 1, 'System Check names a zone ' . $where . ' that PHP doesn\'t know, says what the site runs on, and links General');
    bts_check(str_contains(html_entity_decode($screen, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $unknown) && $general()['timezone'] === 'Not/A_Timezone', 'General says so too, and has it chosen');
    bts_check((string)bts_run($site, 'bts_out(bms_site_timezone_name());') === 'UTC', 'The site runs on UTC');
    bts_request($site, '/admin/settings.php', $sessions['owner'], ['site_name' => 'Zone name'] + $general());
    bts_check((string)bts_run($site, "bts_out(bms_setting_or_config('timezone'));") === 'Not/A_Timezone' && $value('site_name') === 'Zone name', 'A save of another field doesn\'t change it');
}
file_put_contents($configFile, $config);
bts_request($site, '/admin/settings.php', $sessions['owner'], ['timezone' => 'Pacific/Auckland'] + $general());
bts_check($value('timezone') === 'Pacific/Auckland' && str_contains($zoneRow(), 'The site runs on Pacific/Auckland.') && !str_contains($zoneRow(), 'WARN') && !isset($general()['timezone_unknown']), 'Another one is chosen in General, and System Check has nothing to say');
$screen = bts_request($site, '/admin/settings.php', $sessions['owner'])['body'];
bts_check(!str_contains($screen, 'Not/A_Timezone'), 'and the unknown one is no longer in the list');

$identityForm = static fn(): array => bts_form_fields((string)bts_request($site, '/admin/site-identity.php', $sessions['owner'])['body'], 'name="site_footer_text"');
foreach (['Boats & weather', 'Say "hi" & <a href="https://example.test/?a=1&b=2">it\'s here</a>', 'AT&T; R&D', 'one &lt; two &amp;lt; three', 'a < b'] as $typed) {
    bts_request($site, '/admin/settings.php', $sessions['owner'], ['site_tagline' => $typed] + $general());
    $stored = $value('site_tagline');
    $shown = $general()['site_tagline'];
    bts_request($site, '/admin/settings.php', $sessions['owner'], $general());
    $again = $value('site_tagline');
    $readsAsTyped = !str_contains($typed, ';') && !str_contains($typed, ' < ') ? str_replace('&b=2', '&amp;b=2', $typed) : $shown;
    bts_check($again === $stored && $shown === $readsAsTyped, 'The tagline ' . $typed . ' shows as ' . $shown . ', and a save that changes nothing stores the same');
    bts_request($site, '/admin/site-identity.php', $sessions['owner'], ['site_footer_text' => $typed] + $identityForm());
    $stored = $value('site_footer_text');
    $fields = $identityForm();
    bts_request($site, '/admin/site-identity.php', $sessions['owner'], $fields);
    bts_check($fields['site_footer_text'] === $shown && $fields['site_tagline'] === $shown && $value('site_footer_text') === $stored, 'In Site Identity, so do the footer text and the tagline');
}
// A screen left open in another tab changes only what is changed in it.
$tabs = [
    '/admin/settings.php' => ['name="site_name"', ['site_name' => 'Saved in the newer tab', 'site_tagline' => 'A newer tagline', 'timezone' => 'Asia/Tokyo'], ['site_tagline' => 'Typed in the older tab']],
    '/admin/site-identity.php' => ['name="site_footer_text"', ['site_name' => 'Named in the newer tab', 'site_tagline' => 'A tagline of the newer tab', 'show_powered_by' => null], ['site_footer_text' => 'Typed in the older tab']],
    '/admin/settings-writing.php' => ['name="default_editor_mode"', ['default_editor_mode' => 'markdown', 'media_upload_limit_mb' => '17', 'autosave_enabled' => null], ['media_privacy_mode' => 'strict']],
    '/admin/settings-reading.php' => ['name="stream_posts_per_page"', ['stream_posts_per_page' => '7', 'stream_show_dates' => null, 'sitemap_include_profiles' => '1', 'remember_login_enabled' => '1'], ['stream_index_policy' => 'all', 'sitemap_include_pages' => null]],
];
foreach ($tabs as $path => [$marker, $newer, $older]) {
    $open = static fn(): array => bts_form_fields((string)bts_request($site, $path, $sessions['owner'])['body'], $marker);
    // A box that isn't ticked sends nothing.
    $changed = static fn(array $form, array $changes): array => array_filter($changes + $form, static fn(mixed $value): bool => $value !== null);
    if ($path === '/admin/settings-reading.php') {
        bts_request($site, $path, $sessions['owner'], $changed($open(), ['remember_login_enabled' => null, 'sitemap_include_profiles' => null]));
    }
    $tab = $open();
    bts_request($site, $path, $sessions['owner'], $changed($open(), $newer));
    $saved = array_map(static fn(string $key): string => $value($key), array_combine(array_keys($newer), array_keys($newer)));
    bts_expect($saved === array_map('strval', array_map(static fn(?string $value): string => $value ?? '0', $newer)), 'The newer tab saves its changes in ' . $path);
    if ($path === '/admin/settings-reading.php') {
        $pdo->exec("INSERT INTO `{$prefix}remember_tokens` (user_id, selector, token_hash, user_agent_hash, created_at, last_used_at, expires_at) SELECT id, 'two-tabs', REPEAT('a', 64), '', NOW(), NOW(), NOW() + INTERVAL 9 DAY FROM `{$prefix}users` WHERE username = 'owner'");
    }
    bts_request($site, $path, $sessions['owner'], $changed($tab, $older));
    $now = array_map(static fn(string $key): string => $value($key), array_combine(array_keys($older + $newer), array_keys($older + $newer)));
    bts_check($now === array_map(static fn(?string $value): string => $value ?? '0', $older + $newer), 'Saved in the older tab, ' . $path . ' has what was changed there, and keeps the rest (' . bts_show($now) . ')');
    if ($path === '/admin/settings-reading.php') {
        bts_check((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}remember_tokens` WHERE selector = 'two-tabs'")->fetchColumn() === 1, 'and forgets no device, though it showed them as off');
    }
    // A form from before an upgrade doesn't say what it showed.
    $before = array_filter($tab, static fn(string $name): bool => !str_starts_with($name, 'shown['), ARRAY_FILTER_USE_KEY);
    bts_request($site, $path, $sessions['owner'], $changed($before, []));
    $key = array_key_first($newer);
    bts_check($value($key) === $tab[$key], 'A form from before an upgrade saves all it shows, as before (' . $key . ': ' . $value($key) . ')');
}
// One of Site Identity's that is refused comes back, and is still the older tab's.
$tab = $identityForm();
bts_request($site, '/admin/site-identity.php', $sessions['owner'], ['site_name' => 'Named meanwhile', 'site_tagline' => 'Said meanwhile'] + $identityForm());
$refused = bts_request($site, '/admin/site-identity.php', $sessions['owner'], ['site_footer_text' => 'Typed before it was refused', 'favicon_action' => 'upload'] + $tab)['body'];
$back = bts_form_fields((string)$refused, 'name="site_footer_text"');
bts_request($site, '/admin/site-identity.php', $sessions['owner'], ['favicon_action' => 'keep'] + $back);
bts_check([$back['site_footer_text'], $value('site_footer_text'), $value('site_name'), $value('site_tagline')] === ['Typed before it was refused', 'Typed before it was refused', 'Named meanwhile', 'Said meanwhile'], 'Refused there and saved again, Site Identity stores what was typed, and keeps what the newer tab saved (' . bts_show([$value('site_name'), $value('site_tagline')]) . ')');
$tab = $general();
bts_request($site, '/admin/settings.php', $sessions['owner'], ['site_admin_email' => 'newer@example.test', 'current_password' => BTS_OWNER_PASSWORD] + $general());
bts_expect($value('site_admin_email') === 'newer@example.test', 'The newer tab saves another Admin email, with the password');
bts_request($site, '/admin/settings.php', $sessions['owner'], ['site_name' => 'From the older tab'] + $tab);
bts_check($value('site_admin_email') === 'newer@example.test' && $value('site_name') === 'From the older tab', 'The older one saves its site name without a password, and leaves the email');
bts_expect((int)$pdo->query("SELECT COUNT(*) FROM `{$prefix}migrations`")->fetchColumn() === $migrationCount, 'Settings requests introduce no migrations');
$public = bts_request($site, '/', $guest);
bts_expect($public['status'] === 200 && !str_contains($public['body'], 'assets/admin-shell.css') && !str_contains($public['body'], 'assets/admin-settings.css'), 'Public homepage renders without Admin foundation assets');

bts_finish('General Settings runtime regression');
