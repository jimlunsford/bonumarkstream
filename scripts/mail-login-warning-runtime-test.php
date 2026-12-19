<?php
/**
 * Admin → Mail and an SMTP login sent without encryption: HTTP regression
 * test (Work 66B).
 *
 * On a disposable install, the owner saves Admin → Mail with each
 * transport and SMTP encryption. When the transport is Native SMTP or SMTP
 * via PHPMailer, SMTP encryption is None and an SMTP username is set, Mail
 * shows a Needs attention panel, edged in the warning hue, that says the
 * login is sent unencrypted: Native SMTP always sends it so, and PHPMailer
 * does unless the mail server offers encryption. With TLS or SSL, without a
 * username, or with another transport, which signs in to no SMTP server,
 * Mail shows no such panel.
 *
 * BMS_MAIL_WARNING_TEST_SOURCE optionally selects the application tree to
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

$source = rtrim((string)getenv('BMS_MAIL_WARNING_TEST_SOURCE') ?: dirname(__DIR__), '/');
const MW_NATIVE = 'The SMTP login is sent unencrypted.';
const MW_PHPMAILER = 'The SMTP login can be sent unencrypted.';

/** Save Admin → Mail's settings form with $fields over the fields it shows, and the owner's current password; returns Mail as it then renders. */
function mw_save(string $site, array &$jar, array $fields): string
{
    $page = bts_request($site, '/admin/mail.php', $jar);
    $form = array_merge(bts_form_fields($page['body'], 'name="mail_action" value="save"'), ['current_password' => BTS_OWNER_PASSWORD], $fields);
    bts_request($site, '/admin/mail.php', $jar, $form);
    return bts_request($site, '/admin/mail.php', $jar)['body'];
}

/**
 * The Needs attention panels of a page: each one's classes, heading and
 * text.
 *
 * @return list<array{class:string,heading:string,text:string}>
 */
function mw_panels(string $html): array
{
    $document = new DOMDocument();
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">' . $html);
    libxml_clear_errors();
    $xpath = new DOMXPath($document);
    $panels = [];
    foreach ($xpath->query('//section[contains(concat(" ", normalize-space(@class), " "), " settings-attention-panel ")]') as $panel) {
        $panels[] = [
            'class' => (string)$panel->getAttribute('class'),
            'heading' => trim((string)$xpath->evaluate('string(.//h2)', $panel)),
            'text' => trim((string)preg_replace('/\s+/', ' ', (string)$xpath->evaluate('string(.//p[contains(@class, "meta")])', $panel))),
        ];
    }
    return $panels;
}

/** The panels about the SMTP login. */
function mw_login_panels(string $html): array
{
    return array_values(array_filter(mw_panels($html), static fn(array $panel): bool => str_contains($panel['heading'], 'SMTP login')));
}

$site = bts_site_start(['source' => $source]);
$owner = bts_login($site);
$base = ['mail_from_email' => 'sender@example.test', 'mail_smtp_host' => 'smtp.example.test', 'mail_smtp_port' => '587', 'mail_smtp_username' => 'mailer@example.test', 'mail_smtp_password' => ''];

bts_section('Native SMTP with encryption None and a login warns that the login is sent unencrypted', static function () use ($site, &$owner, $base): void {
    $panels = mw_login_panels(mw_save($site, $owner, $base + ['mail_transport' => 'smtp', 'mail_smtp_encryption' => 'none']));
    bts_check(count($panels) === 1 && $panels[0]['heading'] === MW_NATIVE, 'Mail says "' . MW_NATIVE . '" (' . (count($panels) === 1 ? $panels[0]['heading'] : count($panels) . ' panels') . ')');
    $panel = $panels[0] ?? ['class' => '', 'text' => ''];
    bts_check(str_contains($panel['text'], 'sends the SMTP username and password to the mail server without encryption') && str_contains($panel['text'], 'Choose TLS or SSL'), 'It says what is sent without encryption and what to choose instead');
    bts_check(in_array('is-warning', explode(' ', $panel['class']), true), 'It is a Needs attention panel in the warning hue (' . $panel['class'] . ')');
});

bts_section('SMTP via PHPMailer with encryption None and a login warns that the login can be sent unencrypted', static function () use ($site, &$owner, $base): void {
    $panels = mw_login_panels(mw_save($site, $owner, $base + ['mail_transport' => 'smtp_phpmailer', 'mail_smtp_encryption' => 'none']));
    bts_check(count($panels) === 1 && $panels[0]['heading'] === MW_PHPMAILER, 'Mail says "' . MW_PHPMAILER . '" (' . (count($panels) === 1 ? $panels[0]['heading'] : count($panels) . ' panels') . ')');
    $panel = $panels[0] ?? ['class' => '', 'text' => ''];
    bts_check(str_contains($panel['text'], 'PHPMailer encrypts the connection only when the mail server offers it') && in_array('is-warning', explode(' ', $panel['class']), true), 'It says when PHPMailer encrypts the connection, in the warning hue');
});

bts_section('Mail shows no login warning when the login is encrypted, absent, or not used', static function () use ($site, &$owner, $base): void {
    $cases = [
        'Native SMTP with TLS' => ['mail_transport' => 'smtp', 'mail_smtp_encryption' => 'tls'],
        'Native SMTP with SSL' => ['mail_transport' => 'smtp', 'mail_smtp_encryption' => 'ssl'],
        'SMTP via PHPMailer with TLS' => ['mail_transport' => 'smtp_phpmailer', 'mail_smtp_encryption' => 'tls'],
        'Native SMTP with encryption None and no username' => ['mail_transport' => 'smtp', 'mail_smtp_encryption' => 'none', 'mail_smtp_username' => ''],
        'Sendmail with SMTP encryption None and a username' => ['mail_transport' => 'sendmail', 'mail_smtp_encryption' => 'none'],
        'PHP Mail with SMTP encryption None and a username' => ['mail_transport' => 'php_mail', 'mail_smtp_encryption' => 'none'],
        'Mail turned off with SMTP encryption None and a username' => ['mail_transport' => 'disabled', 'mail_smtp_encryption' => 'none'],
    ];
    foreach ($cases as $label => $fields) {
        $html = mw_save($site, $owner, array_replace($base, $fields));
        $saved = (string)(bts_row($site, 'settings', 'setting_key = ?', ['mail_transport'], 'setting_key ASC')['setting_value'] ?? '');
        bts_check($saved === $fields['mail_transport'] && mw_login_panels($html) === [], $label . ': no login warning');
    }
});

bts_section('The warning hue comes from the Admin status token', static function () use ($site): void {
    $css = (string)file_get_contents(bts_site($site)['root'] . '/assets/admin-settings.css');
    bts_check(preg_match('/\.settings-attention-panel\.is-warning\s*\{\s*border-left-color:\s*var\(--admin-warning\);\s*\}/', $css) === 1, 'A warning panel\'s edge is var(--admin-warning)');
});

bts_finish('Mail login warning regression');
