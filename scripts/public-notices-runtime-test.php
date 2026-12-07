<?php
/**
 * Public notices (Work 54): a visitor sees Bonumark's own reason or the
 * general notice, never the text of a PHP or library error.
 *
 * bms_public_safe_exception_notice() is what the account page, the comment
 * form and Following show when an action fails. It must apply the rule Admin
 * uses first (the message of a RuntimeException or an InvalidArgumentException
 * Bonumark throws, or of a Bonumark subclass), then check that message
 * against the patterns of internal detail. A ValueError and a JsonException,
 * raised by PHP itself, must reach it and give the general notice, both when
 * called directly and on the account page's email confirmation link, and the
 * error log must keep their detail.
 *
 * The page's errors come from one fault double: the first line of
 * bms_account_confirm_email_change() in the temporary application raises the
 * error a marker file names, by calling PHP the way that raises it.
 *
 * Runs against a disposable install (scripts/fixtures/disposable-site.php).
 * Uses BMS_DB_HOST, BMS_DB_NAME, BMS_DB_USER, BMS_DB_PASS and requires
 * BMS_DB_DANGER_RESET=1. Only random bms_t* tables are created and
 * removed. Application files, sessions and the loopback HTTP server are
 * temporary.
 */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

require __DIR__ . '/fixtures/disposable-site.php';
bts_require_database();

$site = bts_site_start([
    'config' => ['site_name' => 'Public Notices Fixture', 'site_tagline' => 'Public notices'],
]);
$root = bts_site($site)['root'];

// The one fault double, in the temporary application only: while the
// marker file exists, confirming an email change raises the error it
// names, as PHP raises it.
$registrationPath = $root . '/_bonumark_stream/app/registration.php';
$registrationSource = (string)file_get_contents($registrationPath);
$confirm = "function bms_account_confirm_email_change(string \$token): array\n{\n";
if (substr_count($registrationSource, $confirm) !== 1) {
    throw new RuntimeException('Cannot instrument the email change confirmation.');
}
file_put_contents($registrationPath, str_replace($confirm, $confirm . "    \$fault = dirname(__DIR__) . '/public-notice-fault';\n    if (is_file(\$fault)) {\n        \$kind = trim((string)file_get_contents(\$fault));\n        unlink(\$fault);\n        if (\$kind === 'value') {\n            str_repeat('x', -1);\n        }\n        if (\$kind === 'json') {\n            json_decode('{\"notice\":', false, 512, JSON_THROW_ON_ERROR);\n        }\n    }\n", $registrationSource));

require $root . '/_bonumark_stream/app/database.php';
require $root . '/_bonumark_stream/app/routes.php';
$pdo = bms_db();

// The notice itself. A ValueError and a JsonException, raised by PHP,
// get the general notice; Bonumark's own messages are shown unless they
// name internal detail.
$general = 'The request could not be completed. Try again or contact the site admin.';
try {
    str_repeat('x', -1);
    $valueError = null;
} catch (ValueError $e) {
    $valueError = $e;
}
try {
    json_decode('{"notice":', false, 512, JSON_THROW_ON_ERROR);
    $jsonError = null;
} catch (JsonException $e) {
    $jsonError = $e;
}
bts_expect($valueError instanceof ValueError && $jsonError instanceof JsonException, 'PHP raises a ValueError and a JsonException');
$unitLog = $root . '/notice-unit.log';
$previousLog = ini_set('error_log', $unitLog);
$notices = [
    'value' => bms_public_safe_exception_notice($valueError),
    'json' => bms_public_safe_exception_notice($jsonError),
    'comment' => bms_public_safe_exception_notice($valueError, 'Comment could not be saved. Check the form and try again.'),
    'database' => bms_public_safe_exception_notice(new PDOException("SQLSTATE[42S02]: Base table or view not found: 1146 Table 'site.bms_users' doesn't exist")),
    'type' => bms_public_safe_exception_notice(new TypeError('bms_example(): Argument #1 ($id) must be of type int, string given')),
    'own' => bms_public_safe_exception_notice(new RuntimeException('Email confirmation link is invalid or expired.')),
    'validation' => bms_public_safe_exception_notice(new InvalidArgumentException('Enter a valid email address or leave it blank.')),
    'rate' => bms_public_safe_exception_notice(new BmsCommentRateLimitException('You are commenting too quickly. Try again in a minute.', 60)),
    'own_database' => bms_public_safe_exception_notice(new RuntimeException('The database did not answer.')),
    'own_path' => bms_public_safe_exception_notice(new RuntimeException('Could not read /srv/site/data/file.json.')),
];
ini_set('error_log', $previousLog === false ? '' : $previousLog);
$logged = is_file($unitLog) ? (string)file_get_contents($unitLog) : '';
bts_expect($notices['value'] === $general, 'A ValueError gets the general notice');
bts_expect($notices['json'] === $general, 'A JsonException gets the general notice');
bts_expect($notices['comment'] === 'Comment could not be saved. Check the form and try again.', "A ValueError gets the comment form's own general notice");
bts_expect($notices['database'] === $general && $notices['type'] === $general, 'A database error and a TypeError get the general notice');
bts_expect($notices['own'] === 'Email confirmation link is invalid or expired.' && $notices['validation'] === 'Enter a valid email address or leave it blank.' && $notices['rate'] === 'You are commenting too quickly. Try again in a minute.', "Bonumark's own messages are shown");
bts_expect($notices['own_database'] === $general && $notices['own_path'] === $general, 'A Bonumark message that names internal detail still gets the general notice');
bts_expect(substr_count($logged, 'Bonumark Stream admin error [public-route]') === 5 && str_contains($logged, 'str_repeat(): Argument #2') && str_contains($logged, 'Syntax error') && str_contains($logged, 'public route error: The database did not answer.'), 'The error log keeps the detail of each hidden message');

bts_expect(bts_site_answers($site), 'Isolated loopback server starts');
fwrite(STDOUT, 'Runtime: PHP ' . PHP_VERSION . ' / ' . $pdo->getAttribute(PDO::ATTR_SERVER_VERSION) . "\n");

// A visitor's request: no cookies are kept between requests.
$get = static function (string $path) use ($site): array {
    $cookies = [];
    return bts_request($site, $path, $cookies);
};

// The account page's email confirmation link. Bonumark's own reason
// still reaches the visitor; a ValueError and a JsonException do not.
$page = $get('/account.php?action=confirm_email&token=short');
bts_expect($page['status'] === 200 && str_contains($page['body'], 'Email confirmation link is invalid or expired.'), 'The account page shows Bonumark\'s reason for a link it refuses');
clearstatcache(true, $root . '/http.log');
$logOffset = (int)filesize($root . '/http.log');
foreach (['value' => ['str_repeat', 'Argument #2', 'greater than or equal'], 'json' => ['Syntax error']] as $kind => $details) {
    file_put_contents($root . '/_bonumark_stream/public-notice-fault', $kind);
    $page = $get('/account.php?action=confirm_email&token=' . str_repeat('a', 40));
    $label = $kind === 'value' ? 'A ValueError' : 'A JsonException';
    bts_expect(!is_file($root . '/_bonumark_stream/public-notice-fault'), $label . ' was raised on the account page');
    $shown = array_filter($details, static fn(string $detail): bool => str_contains($page['body'], $detail));
    bts_expect($page['status'] === 200 && str_contains($page['body'], $general) && $shown === [], $label . ' on the account page: the visitor gets the general notice');
}
$log = substr((string)file_get_contents($root . '/http.log'), $logOffset);
bts_expect(substr_count($log, 'Bonumark Stream admin error [public-route]') === 2 && str_contains($log, 'str_repeat(): Argument #2') && str_contains($log, 'Syntax error'), 'The error log keeps the detail of both');

bts_finish('Public notices runtime regression');
