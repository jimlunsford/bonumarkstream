<?php

/**
 * Passwords and the site's salt: the password policy, the salt and the
 * hashes made with it, and System Check's row for the salt. functions.php
 * loads this file.
 */

require_once __DIR__ . '/functions.php';

/**
 * The longest password, in bytes, that can be set. bcrypt, the hash PHP gives
 * a new password, reads only its first 72 bytes, so a longer one is refused
 * rather than stored with its end ignored. A password set before this limit
 * still signs in.
 */
const BMS_PASSWORD_MAX_BYTES = 72;

/**
 * The salt and digest of bms_password_dummy_hash(): made once, from a phrase
 * at a lower cost, so no password matches them at the cost they are used at.
 */
const BMS_PASSWORD_DUMMY_HASH_TAIL = 'Na65.zT/CCG6HnZ5Pp3er.HrmqyINDoz6infGfuJnqukcMwSkbeU6';

function bms_password_policy_error(string $password, string $username = '', string $email = ''): ?string
{
    $passwordLength = strlen($password);
    if ($passwordLength < 12) {
        return 'Password must be at least 12 characters.';
    }

    if ($passwordLength > BMS_PASSWORD_MAX_BYTES) {
        return 'Password must be 72 bytes or fewer. Plain letters, numbers and symbols count as one byte each; accented letters, other alphabets and emoji count as two to four.';
    }

    if (str_contains($password, "\0")) {
        return 'Password cannot contain a null character.';
    }

    $lowerPassword = strtolower($password);
    $common = [
        'password', 'password1', 'password12', 'password123', 'admin123456',
        'changeme', 'change-this-password', 'qwerty123456', 'letmein123456',
        'bonumark123', '123456789012', '111111111111', 'aaaaaaaaaaaa'
    ];
    foreach ($common as $bad) {
        if ($lowerPassword === $bad || str_contains($lowerPassword, $bad)) {
            return 'Password is too common. Use a stronger unique password.';
        }
    }

    $normalizedUsername = strtolower(trim($username));
    if ($normalizedUsername !== '' && $lowerPassword === $normalizedUsername) {
        return 'Password cannot match the username.';
    }

    $normalizedEmail = strtolower(trim($email));
    if ($normalizedEmail !== '' && $lowerPassword === $normalizedEmail) {
        return 'Password cannot match the email address.';
    }

    if ($passwordLength < 20) {
        $classes = 0;
        $classes += preg_match('/[a-z]/', $password) ? 1 : 0;
        $classes += preg_match('/[A-Z]/', $password) ? 1 : 0;
        $classes += preg_match('/[0-9]/', $password) ? 1 : 0;
        $classes += preg_match('/[^A-Za-z0-9]/', $password) ? 1 : 0;
        if ($classes < 3) {
            return 'Password must use at least three of these: lowercase letters, uppercase letters, numbers, and symbols. A 20+ character passphrase is also accepted.';
        }
    }

    return null;
}

function bms_validate_password_policy(string $password, string $username = '', string $email = ''): void
{
    $error = bms_password_policy_error($password, $username, $email);
    if ($error !== null) {
        throw new RuntimeException($error);
    }
}

/**
 * A bcrypt hash no password matches, at the cost PHP gives a new password.
 * Its salt and digest are fixed; its cost follows PHP's default, which PHP
 * 8.4 raised from 10 to 12, so checking a password against it takes as long
 * as checking one against an account's hash made on the same PHP.
 */
function bms_password_dummy_hash(?int $cost = null): string
{
    $cost ??= bms_password_dummy_cost();
    return '$2y$' . sprintf('%02d', $cost) . '$' . BMS_PASSWORD_DUMMY_HASH_TAIL;
}

/** The bcrypt cost PHP gives a new password, which bms_password_dummy_hash() is checked at. */
function bms_password_dummy_cost(): int
{
    return defined('PASSWORD_BCRYPT_DEFAULT_COST') ? (int)PASSWORD_BCRYPT_DEFAULT_COST : 10;
}

/**
 * Whether $password is the password $hash was made from. Every call does the
 * same work: an empty $hash, as for a username no active account has, is
 * checked against bms_password_dummy_hash() and never matches, and a wrong
 * password for a hash checked in less time does the rest of that work
 * (bms_password_failed_check_rest()). A password holding a NUL byte never
 * matches, after the same check: bcrypt reads a password only up to a NUL,
 * so the text after one would otherwise be ignored.
 */
function bms_password_matches(string $password, string $hash): bool
{
    $known = $hash !== '';
    $matches = password_verify($password, $known ? $hash : bms_password_dummy_hash());
    if ($known && !$matches) {
        bms_password_failed_check_rest($password, $hash);
    }
    return $known && $matches && !str_contains($password, "\0");
}

/**
 * The rest of a failed check of $password against $hash, so it takes as
 * long as a check against bms_password_dummy_hash(): a wrong password then
 * fails no faster than a username no account has, on every PHP version.
 *
 * An account keeps the hash it was given until its next sign-in stores a
 * new one (bms_rehash_password_at_sign_in()), and a hash made at a lower
 * bcrypt cost, as PHP made them before 8.4 raised the cost from 10 to 12,
 * is checked in less time. For such a hash the password is also checked
 * against the dummy hash at each cost from the hash's own up to the
 * dummy's: bcrypt's work doubles with each step of cost, so those checks
 * and the first add up to one at the dummy's cost. A bcrypt hash is read
 * by its cost whichever of $2a$, $2b$, $2x$ or $2y$ it starts with, and one
 * at the dummy's cost or above needs nothing. An Argon2 hash PHP can check
 * gets nothing more: its own settings decide how long its check takes. A
 * hash of any other kind is checked against the dummy hash once more.
 */
function bms_password_failed_check_rest(string $password, string $hash): void
{
    $target = bms_password_dummy_cost();
    if (preg_match('/^\$2[abxy]\$(\d{2})\$/', $hash, $match) === 1) {
        for ($cost = max(4, (int)$match[1]); $cost < $target; $cost++) {
            password_verify($password, bms_password_dummy_hash($cost));
        }
        return;
    }
    $algo = password_get_info($hash)['algo'] ?? null;
    if ($algo === 'argon2i' || $algo === 'argon2id') {
        return;
    }
    password_verify($password, bms_password_dummy_hash());
}

/**
 * The security salt from _bonumark_stream/config.php, or '' when none is
 * set. The installer writes a random one of 64 characters. Every salted hash
 * comes from it, through bms_salted_hash(), and so do the keys that protect
 * the SMTP password, the ActivityPub signing key and form tokens. Nothing
 * ever changes it: System Check reports one that is missing or short.
 */
function bms_security_salt(): string
{
    $salt = bms_config()['security_salt'] ?? '';
    return is_scalar($salt) ? (string)$salt : '';
}

/**
 * The salted hash of $value for $purpose: of a client address or network, a
 * browser's User-Agent, a like key, an API token, the web cron key, or a
 * rate-limit key. This is the only place they are made.
 *
 * Each purpose keeps the construction it has always had, so a hash stored by
 * an earlier version still matches the hash made now, and without a salt
 * each is made as it always was. scripts/salted-hash-test.php checks every
 * stored one against the hashes earlier versions made.
 */
function bms_salted_hash(string $purpose, string $value): string
{
    $salt = bms_security_salt();
    return match ($purpose) {
        // Stored: comments.ip_hash ('network'), comments.user_agent_hash and
        // remembered devices stored before they were bound to the browser
        // family and platform ('browser'), and stream_likes.visitor_hash
        // ('like-key').
        'network', 'browser', 'like-key' => hash('sha256', $value . '|' . $salt),
        // Stored: password_reset_tokens.requested_ip_hash.
        'password-recovery' => hash('sha256', $value . '|password-recovery|' . $salt),
        // Stored: remember_tokens.user_agent_hash, of "family\0platform".
        'remembered-device' => hash('sha256', "remembered-device\0" . $value . "\0" . $salt),
        // Stored: api_audit_log.ip_hash, api_tokens.last_used_ip_hash and
        // api_audit_log.user_agent_hash.
        'api-address', 'api-browser' => hash_hmac('sha256', $value, $salt),
        // Stored: api_tokens.token_hash. Without a salt it has always been
        // made with its own key, so tokens created then keep working.
        'api-token' => hash_hmac('sha256', $value, $salt !== '' ? $salt : 'bonumark-stream-api'),
        // The keys of rate limits, kept in throttle_hits for their window;
        // see throttle.php.
        'throttle' => hash_hmac('sha256', "throttle\0" . $value, $salt),
        // Stored: the scheduled_tasks_web_cron_key_hash setting (scheduler.php).
        'web-cron-key' => hash_hmac('sha256', "web-cron-key\0" . $value, $salt),
        default => throw new InvalidArgumentException('Unknown salted hash purpose: ' . $purpose),
    };
}

/** The length of the security salt the installer writes: 32 random bytes as hex. */
function bms_security_salt_installer_length(): int
{
    return 64;
}

/**
 * System Check row for the security salt in config.php. It is OK when the
 * salt is at least as long as the one the installer writes and is not the
 * placeholder in config.sample.php. It only reports: the salt is never
 * changed automatically, because changing it resets what was stored with it.
 *
 * @return array{label:string,status:string,message:string}
 */
function bms_security_salt_check_item(): array
{
    $salt = trim(bms_security_salt());
    $length = bms_security_salt_installer_length();
    if ($salt !== '' && $salt !== 'replace-during-install' && strlen($salt) >= $length) {
        return [
            'label' => 'Security salt',
            'status' => 'pass',
            'message' => '_bonumark_stream/config.php sets a security salt at least as long as the one the installer writes.',
        ];
    }
    $problem = match (true) {
        $salt === '' => 'No security salt is set in _bonumark_stream/config.php, so hashes of addresses, browsers and keys are made without one.',
        $salt === 'replace-during-install' => 'The security salt in _bonumark_stream/config.php is still the placeholder from config.sample.php.',
        default => 'The security salt in _bonumark_stream/config.php is shorter than the ' . $length . ' characters the installer writes.',
    };
    return [
        'label' => 'Security salt',
        'status' => 'warn',
        'message' => $problem . ' To set one, put a random value of at least ' . $length . ' characters in security_salt, for example the output of php -r \'echo bin2hex(random_bytes(32));\'. Bonumark Stream never changes the salt itself. Changing it resets what was stored with the old one: remembered devices and everyone signed in must sign in again, API tokens and the web cron key must be created again, browsers can like a post they already liked, stored comment and API log hashes stop matching new ones, the SMTP password must be entered again, and an ActivityPub signing key must be rotated.',
    ];
}
