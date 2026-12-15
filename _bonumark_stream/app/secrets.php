<?php
/**
 * Secrets made from config.php's security_salt, in one place (Work 64B): the
 * key each purpose derives from the salt, and the sealed form a stored secret
 * takes. The SMTP password, ActivityPub signing keys, signed form tokens,
 * the install fingerprint of signed-in sessions and the content_hash the
 * read API gives use them.
 *
 * A salt is usable when, without spaces at either end, it has at least 32
 * characters and is not config.sample.php's placeholder. Each purpose keeps
 * the key it has always had, so a secret an earlier version stored opens the
 * same, and a form token issued before an upgrade is accepted for its two
 * hours:
 *
 *   smtp-password    HKDF-SHA256 of the salt, info bonumark-stream-smtp-password-v1
 *   activitypub-key  HKDF-SHA256 of the salt, info bonumark-stream-activitypub-private-key-v1
 *   form-token       HMAC-SHA256 of "bonumark-stream form token", keyed with the salt
 *   session-install  HKDF-SHA256 of the salt, info bonumark-stream-session-install-v1
 *   api-content-hash HKDF-SHA256 of the salt, info bonumark-stream-api-content-hash-v1
 *
 * A sealed secret is JSON: version 1, cipher aes-256-gcm, and base64 of a
 * random 12-byte IV, the 16-byte tag and the ciphertext, sealed with
 * associated data that names what it holds. scripts/secrets-test.php checks
 * the keys, and secrets sealed by earlier code, against this file.
 */

require_once __DIR__ . '/functions.php';

final class BmsSecretException extends RuntimeException
{
    private string $reason;

    /** $reason: openssl, key, encrypt, encode, format, damaged or decrypt. */
    public function __construct(string $reason)
    {
        parent::__construct('The secret could not be sealed or opened: ' . $reason . '.');
        $this->reason = $reason;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}

/** The salt keys are derived from, without spaces at either end, or '' when it is not usable. */
function bms_secret_salt(): string
{
    $salt = trim(bms_security_salt());
    return strlen($salt) < 32 || $salt === 'replace-during-install' ? '' : $salt;
}

/** The key $purpose derives from the salt, or '' without a usable salt. */
function bms_secret_key(string $purpose): string
{
    $salt = bms_secret_salt();
    if ($salt === '') {
        return '';
    }
    return match ($purpose) {
        'smtp-password' => hash_hkdf('sha256', $salt, 32, 'bonumark-stream-smtp-password-v1'),
        'activitypub-key' => hash_hkdf('sha256', $salt, 32, 'bonumark-stream-activitypub-private-key-v1'),
        'form-token' => hash_hmac('sha256', 'bonumark-stream form token', $salt, true),
        'session-install' => hash_hkdf('sha256', $salt, 32, 'bonumark-stream-session-install-v1'),
        'api-content-hash' => hash_hkdf('sha256', $salt, 32, 'bonumark-stream-api-content-hash-v1'),
    };
}

/** Seal $plain with a 32-byte $key and associated data $aad. */
function bms_secret_seal(string $plain, string $key, string $aad): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new BmsSecretException('openssl');
    }
    if (strlen($key) !== 32) {
        throw new BmsSecretException('key');
    }
    $iv = random_bytes(12);
    $tag = '';
    $ciphertext = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
    if (!is_string($ciphertext) || strlen($tag) !== 16) {
        throw new BmsSecretException('encrypt');
    }
    $sealed = json_encode([
        'version' => 1,
        'cipher' => 'aes-256-gcm',
        'iv' => base64_encode($iv),
        'tag' => base64_encode($tag),
        'ciphertext' => base64_encode($ciphertext),
    ], JSON_UNESCAPED_SLASHES);
    if (!is_string($sealed)) {
        throw new BmsSecretException('encode');
    }
    return $sealed;
}

/**
 * Open a secret bms_secret_seal() sealed with $aad. $key is the 32-byte key,
 * or a function that returns it, called once the sealed form has been read.
 * A secret that opens empty does not open.
 */
function bms_secret_open(string $sealed, string|Closure $key, string $aad): string
{
    if (!function_exists('openssl_decrypt')) {
        throw new BmsSecretException('openssl');
    }
    $decoded = json_decode($sealed, true);
    if (!is_array($decoded) || (int)($decoded['version'] ?? 0) !== 1 || (string)($decoded['cipher'] ?? '') !== 'aes-256-gcm') {
        throw new BmsSecretException('format');
    }
    $iv = base64_decode((string)($decoded['iv'] ?? ''), true);
    $tag = base64_decode((string)($decoded['tag'] ?? ''), true);
    $ciphertext = base64_decode((string)($decoded['ciphertext'] ?? ''), true);
    if (!is_string($iv) || strlen($iv) !== 12 || !is_string($tag) || strlen($tag) !== 16 || !is_string($ciphertext)) {
        throw new BmsSecretException('damaged');
    }
    $key = $key instanceof Closure ? (string)$key() : $key;
    if (strlen($key) !== 32) {
        throw new BmsSecretException('key');
    }
    $plain = openssl_decrypt($ciphertext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
    if (!is_string($plain) || $plain === '') {
        throw new BmsSecretException('decrypt');
    }
    return $plain;
}
