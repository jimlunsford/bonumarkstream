<?php

/**
 * Passwords and the site's salt: the password policy, the salt and the
 * hashes made with it, and System Check's row for the salt. functions.php
 * loads this file.
 */

require_once __DIR__ . '/functions.php';

function bms_password_policy_error(string $password, string $username = '', string $email = ''): ?string
{
    $passwordLength = strlen($password);
    if ($passwordLength < 12) {
        return 'Password must be at least 12 characters.';
    }

    if ($passwordLength > 128) {
        return 'Password must be 128 characters or fewer.';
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
 * browser's User-Agent, a like key, an API token, or a rate-limit key. This
 * is the only place they are made.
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
        'message' => $problem . ' To set one, put a random value of at least ' . $length . ' characters in security_salt, for example the output of php -r \'echo bin2hex(random_bytes(32));\'. Bonumark Stream never changes the salt itself. Changing it resets what was stored with the old one: remembered devices must sign in again, API tokens must be created again, browsers can like a post they already liked, stored comment and API log hashes stop matching new ones, the SMTP password must be entered again, and an ActivityPub signing key must be rotated.',
    ];
}
