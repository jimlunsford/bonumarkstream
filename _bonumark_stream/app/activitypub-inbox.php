<?php

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/throttle.php';
require_once __DIR__ . '/activitypub-security.php';
require_once __DIR__ . '/activitypub-serialization.php';
require_once __DIR__ . '/activitypub-interactions.php';
require_once __DIR__ . '/activitypub-owner.php';

function bms_activitypub_follow_policy(): string
{
    $policy = strtolower(trim((string)bms_setting_or_config('activitypub_follow_policy')));
    return in_array($policy, ['manual', 'automatic'], true) ? $policy : 'manual';
}

/**
 * The most bytes an ActivityPub identifier may have: an activity, object,
 * actor, key or inbox address. Each column that keeps one holds 500
 * characters, which may take up to four bytes each; an identifier is held
 * to 500 bytes, and a longer one is refused as invalid.
 */
function bms_activitypub_identifier_max_bytes(): int
{
    return 500;
}

/**
 * $value as an ActivityPub identifier: an https address in valid UTF-8, with
 * a host and no user name or password, at most $maxBytes long, or, when
 * $maxBytes is 0, as long as the inbox keeps one.
 */
function bms_activitypub_identifier_uri(string $value, bool $allowFragment = true, int $maxBytes = 0): string
{
    $value = trim($value);
    if (preg_match('//u', $value) !== 1) {
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is not valid UTF-8.', 400);
    }
    $parts = parse_url($value);
    if ($value === '' || strlen($value) > ($maxBytes > 0 ? $maxBytes : bms_activitypub_identifier_max_bytes()) || preg_match('/[\x00-\x20\x7f]/', $value) === 1
        || !is_array($parts) || strtolower((string)($parts['scheme'] ?? '')) !== 'https'
        || trim((string)($parts['host'] ?? '')) === '' || isset($parts['user']) || isset($parts['pass'])
        || (!$allowFragment && isset($parts['fragment']))) {
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is invalid.', 400);
    }
    return $value;
}

/**
 * $value as an identifier the site reads back from its own tables. Each
 * column that keeps one holds 500 characters, and earlier versions kept
 * any identifier that fit, so one stored before may be longer than 500
 * bytes. It is taken here when it has at most 500 characters, with the same
 * check of its form. Every identifier the inbox takes is still held to 500
 * bytes (bms_activitypub_identifier_uri()).
 */
function bms_activitypub_stored_identifier_uri(string $value, bool $allowFragment = true): string
{
    $value = trim($value);
    if (strlen($value) <= bms_activitypub_identifier_max_bytes()) {
        return bms_activitypub_identifier_uri($value, $allowFragment);
    }
    $maxCharacters = 500;
    if (bms_text_length($value) > $maxCharacters) {
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is invalid.', 400);
    }
    return bms_activitypub_identifier_uri($value, $allowFragment, 4 * $maxCharacters);
}

function bms_activitypub_actor_reference(mixed $value): string
{
    if (is_string($value)) {
        return bms_activitypub_identifier_uri($value, false);
    }
    if (is_array($value) && !array_is_list($value)) {
        return bms_activitypub_identifier_uri(bms_activitypub_text_field($value, 'id'), false);
    }
    throw new BmsActivityPubSecurityException('The activity actor is invalid.', 400);
}

function bms_activitypub_public_key_from_document(array $document, string $actorUri): array
{
    $keys = $document['publicKey'] ?? [];
    if (is_array($keys) && !array_is_list($keys)) {
        $keys = [$keys];
    }
    if (!is_array($keys)) {
        $keys = [];
    }
    $passedOver = false;
    foreach ($keys as $candidate) {
        if (!is_array($candidate)) {
            continue;
        }
        if (!is_string($candidate['id'] ?? null) || !is_string($candidate['owner'] ?? null) || !is_string($candidate['publicKeyPem'] ?? null)) {
            continue;
        }
        // An entry's addresses may be up to 2,048 bytes, as those of an entry
        // the site can't use may be. One longer than the inbox keeps is passed
        // over, and a later entry may still be the key.
        $keyId = bms_activitypub_identifier_uri((string)($candidate['id'] ?? ''), true, 2048);
        $owner = bms_activitypub_identifier_uri((string)($candidate['owner'] ?? ''), false, 2048);
        if (strlen($keyId) > bms_activitypub_identifier_max_bytes() || strlen($owner) > bms_activitypub_identifier_max_bytes()) {
            $passedOver = true;
            continue;
        }
        $pem = trim((string)($candidate['publicKeyPem'] ?? ''));
        if (!hash_equals($actorUri, $owner) || $pem === '') {
            continue;
        }
        $key = openssl_pkey_get_public($pem);
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if ($key === false || !is_array($details) || (int)($details['type'] ?? -1) !== OPENSSL_KEYTYPE_RSA || (int)($details['bits'] ?? 0) < 2048
            || !is_string($details['key'] ?? null) || trim((string)$details['key']) === '') {
            continue;
        }
        // The key as OpenSSL exports it: text around it is not kept.
        return ['id' => $keyId, 'owner' => $owner, 'public_key_pem' => (string)$details['key']];
    }
    if ($passedOver) {
        // No other entry is the key: refused as an identifier too long to keep.
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is invalid.', 400);
    }
    throw new BmsActivityPubSecurityException('The remote actor has no acceptable owned RSA signing key.', 502);
}

/**
 * $pem as OpenSSL exports it, or $pem as it is when OpenSSL cannot read it:
 * the same key, without anything around it.
 */
function bms_activitypub_exported_public_key(string $pem): string
{
    if (trim($pem) === '') {
        return $pem;
    }
    $key = openssl_pkey_get_public($pem);
    $details = $key !== false ? openssl_pkey_get_details($key) : false;
    return is_array($details) && is_string($details['key'] ?? null) && trim((string)$details['key']) !== '' ? (string)$details['key'] : $pem;
}

/**
 * The most bytes each name of a remote actor keeps: its column's limit in
 * characters, as bytes.
 *
 * @return array{preferred_username:int,display_name:int}
 */
function bms_activitypub_remote_actor_name_bytes(): array
{
    return ['preferred_username' => 190, 'display_name' => 255];
}

/** A remote actor's name as it is kept: cut to $column's limit in bytes, at a character boundary. */
function bms_activitypub_remote_actor_name(string $name, string $column): string
{
    return bms_text_cut_bytes($name, bms_activitypub_remote_actor_name_bytes()[$column] ?? 0);
}

function bms_activitypub_validate_remote_actor_document(array $document, string $requestedActorUri, ?callable $resolver = null): array
{
    if (!is_string($document['id'] ?? null) || !is_string($document['type'] ?? null) || !is_string($document['inbox'] ?? null)) {
        throw new BmsActivityPubSecurityException('The remote actor document has invalid identity fields.', 502);
    }
    $actorUri = bms_activitypub_identifier_uri((string)$document['id'], false);
    if (!hash_equals($requestedActorUri, $actorUri)) {
        throw new BmsActivityPubSecurityException('The remote actor document does not match the requested actor.', 502);
    }
    $type = trim((string)($document['type'] ?? ''));
    if (!in_array($type, ['Person', 'Service', 'Application', 'Organization', 'Group'], true)) {
        throw new BmsActivityPubSecurityException('The remote actor type is unsupported.', 502);
    }
    $inbox = bms_activitypub_identifier_uri((string)($document['inbox'] ?? ''), false);
    bms_activitypub_validate_remote_url($inbox, $resolver, false);
    $sharedInbox = '';
    $endpoints = $document['endpoints'] ?? null;
    if (is_array($endpoints) && !array_is_list($endpoints) && is_string($endpoints['sharedInbox'] ?? null) && trim((string)$endpoints['sharedInbox']) !== '') {
        $sharedInbox = bms_activitypub_identifier_uri((string)$endpoints['sharedInbox'], false);
        bms_activitypub_validate_remote_url($sharedInbox, $resolver, false);
    }
    $key = bms_activitypub_public_key_from_document($document, $actorUri);
    $actor = [
        'actor_uri' => $actorUri,
        'actor_type' => $type,
        'preferred_username' => bms_activitypub_remote_actor_name(is_string($document['preferredUsername'] ?? null) ? trim((string)$document['preferredUsername']) : '', 'preferred_username'),
        'display_name' => bms_activitypub_remote_actor_name(is_string($document['name'] ?? null) ? trim((string)$document['name']) : '', 'display_name'),
        'inbox_url' => $inbox,
        'shared_inbox_url' => $sharedInbox,
        'public_key_id' => (string)$key['id'],
        'public_key_pem' => (string)$key['public_key_pem'],
        'key_owner_uri' => (string)$key['owner'],
        'document' => bms_activitypub_remote_actor_profile($document),
    ];
    // An actor whose profile is too large to keep is refused before
    // anything about it is stored.
    bms_activitypub_remote_actor_profile_json($actor['document'], bms_activitypub_remote_actor_row_bytes($actor));
    return $actor;
}

/**
 * The most the site keeps of a remote actor's profile: 16 KiB, its row's
 * own columns (bms_activitypub_remote_actor_row_bytes()) and the JSON of
 * the rest together.
 */
function bms_activitypub_remote_actor_profile_max_bytes(): int
{
    return 16384;
}

/** The columns of a remote actor's row that hold its profile: its id, type, names, inboxes and key. */
function bms_activitypub_remote_actor_row_columns(): array
{
    return ['actor_uri', 'actor_type', 'preferred_username', 'display_name', 'inbox_url', 'shared_inbox_url', 'public_key_id', 'public_key_pem', 'key_owner_uri'];
}

/** How many bytes of a remote actor's profile its row's own columns hold. */
function bms_activitypub_remote_actor_row_bytes(array $actor): int
{
    $bytes = 0;
    foreach (bms_activitypub_remote_actor_row_columns() as $column) {
        $bytes += strlen((string)($actor[$column] ?? ''));
    }
    return $bytes;
}

/**
 * The avatar in a remote actor's document, as the actor gave it: the first
 * icon's url, or '' when the Following page would show none.
 */
function bms_activitypub_remote_actor_icon(array $document): string
{
    $icon = $document['icon'] ?? null;
    if (is_array($icon) && array_is_list($icon)) {
        $icon = $icon[0] ?? null;
    }
    $url = is_array($icon) ? ($icon['url'] ?? '') : $icon;
    if (is_array($url)) {
        $url = $url['href'] ?? ($url[0] ?? '');
        if (is_array($url)) {
            $url = $url['href'] ?? '';
        }
    }
    return is_string($url) && bms_activitypub_remote_link_url($url) !== '' ? $url : '';
}

/**
 * What the site keeps of a remote actor's document: its profile. The name,
 * inboxes and key the site uses are in the actor's row; from the document
 * itself it reads only the avatar the Following page shows and whether the
 * actor takes RFC 9421 signatures, so the profile holds those two and
 * nothing else. A profile is its own profile.
 */
function bms_activitypub_remote_actor_profile(array $document): array
{
    $profile = [];
    $icon = bms_activitypub_remote_actor_icon($document);
    if ($icon !== '') {
        $profile['icon'] = $icon;
    }
    if (bms_activitypub_actor_advertises_rfc9421(['document' => $document])) {
        $profile['signatureAlgorithms'] = ['rfc9421'];
    }
    return $profile;
}

/**
 * The stored JSON of $profile, or a refusal when it and the $rowBytes the
 * actor's row holds in its own columns are more than 16 KiB together.
 */
function bms_activitypub_remote_actor_profile_json(array $profile, int $rowBytes = 0): string
{
    $json = $profile === [] ? '{}' : json_encode($profile, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json) || strlen($json) + $rowBytes > bms_activitypub_remote_actor_profile_max_bytes()) {
        throw new BmsActivityPubSecurityException('The remote actor profile is too large to keep.', 502);
    }
    return $json;
}

/** The row of the remote actor that $relation, a follower, a follow or an action of the owner's, names, or null when there is none or the actor is deleted. */
function bms_activitypub_remote_actor_of(array $relation): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_actors') . " WHERE id = :id AND lifecycle_state <> 'deleted' LIMIT 1");
    $stmt->execute(['id' => (int)($relation['remote_actor_id'] ?? 0)]);
    $actor = $stmt->fetch();
    return is_array($actor) ? $actor : null;
}

/**
 * A remote actor is the one with exactly its ID. The database takes IDs that
 * differ only in letter case, accents or width, such as /users/Poster and
 * /users/pöster, for one, and has one row for all of them. So what a lookup
 * by ID returns is compared, and a change names the ID twice: once for the
 * index, and once byte for byte (bms_activitypub_exact_actor()).
 */
const BMS_ACTIVITYPUB_EXACT_ACTOR = 'actor_uri = :actor_uri AND CAST(actor_uri AS BINARY) = CAST(:same_actor_uri AS BINARY)';

/** The parameters of BMS_ACTIVITYPUB_EXACT_ACTOR for $actorUri. */
function bms_activitypub_exact_actor(string $actorUri): array
{
    return ['actor_uri' => $actorUri, 'same_actor_uri' => $actorUri];
}

/** The one row the database has for the ID $actorUri and those it takes for it, or null. $latest reads it as it is now, also inside a transaction that began before. */
function bms_activitypub_remote_actor_row_like(string $actorUri, bool $latest = false): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_actors') . ' WHERE actor_uri = :actor_uri LIMIT 1' . ($latest ? ' LOCK IN SHARE MODE' : ''));
    $stmt->execute(['actor_uri' => $actorUri]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * The ID of the actor that $row is of. Through v0.8.11 one whose ID the
 * database took for another's was written over it, and the row kept the first
 * one's ID. So it is the one the owner follows, else the one that follows the
 * site, else the one it names.
 */
function bms_activitypub_remote_actor_row_owner(array $row): string
{
    foreach (['activitypub_following', 'activitypub_followers'] as $table) {
        $stmt = bms_db()->prepare('SELECT actor_uri FROM ' . bms_table($table) . " WHERE actor_uri = :actor_uri AND remote_actor_id = :id AND state IN ('pending', 'accepted') LIMIT 1");
        $stmt->execute(['actor_uri' => (string)$row['actor_uri'], 'id' => (int)$row['id']]);
        $named = $stmt->fetchColumn();
        if (is_string($named)) {
            return $named;
        }
    }
    return (string)$row['actor_uri'];
}

/**
 * The row that is, or can be, the remote actor $actorUri's, or null when the
 * site has none. Where the one row the database has for IDs like it is another
 * actor's, this one is refused: it is never written over the other.
 */
function bms_activitypub_own_remote_actor_row(string $actorUri, bool $latest = false): ?array
{
    $row = bms_activitypub_remote_actor_row_like($actorUri, $latest);
    if ($row !== null && !hash_equals(bms_activitypub_remote_actor_row_owner($row), $actorUri)) {
        throw new BmsActivityPubSecurityException(BMS_ACTIVITYPUB_LIKE_ANOTHER, 409);
    }
    return $row;
}

/** The remote actor $actorUri's row, in any state, or null when the site has none of it. */
function bms_activitypub_remote_actor_row(string $actorUri): ?array
{
    $row = bms_activitypub_remote_actor_row_like($actorUri);
    return $row !== null && hash_equals(bms_activitypub_remote_actor_row_owner($row), $actorUri) ? $row : null;
}

/** What is said of a remote actor that the database can't tell from another one the site has. */
const BMS_ACTIVITYPUB_LIKE_ANOTHER = 'The site has another account whose ID differs from this one only in letter case, accents or width, and it can\'t keep both.';

/** Whether the site has a row for the remote actor, in any state. */
function bms_activitypub_remote_actor_is_known(string $actorUri): bool
{
    return bms_activitypub_remote_actor_row($actorUri) !== null;
}

function bms_activitypub_cached_remote_actor(string $actorUri, bool $allowExpired = false): ?array
{
    $actor = bms_activitypub_remote_actor_row_like($actorUri);
    if ($actor === null || !hash_equals((string)$actor['actor_uri'], $actorUri)) {
        return null;
    }
    if ((string)($actor['lifecycle_state'] ?? 'active') !== 'active') {
        return null;
    }
    if (!$allowExpired) {
        // Another actor's key: that one was written over this one.
        if (!hash_equals((string)$actor['key_owner_uri'], $actorUri)) {
            return null;
        }
        try {
            $expiresAt = (new DateTimeImmutable((string)($actor['expires_at'] ?? ''), bms_utc_timezone()))->getTimestamp();
        } catch (Throwable $e) {
            $expiresAt = 0;
        }
        if ($expiresAt <= time()) {
            return null;
        }
    }
    $document = json_decode((string)($actor['document_json'] ?? ''), true, bms_activitypub_json_max_depth());
    $actor['document'] = is_array($document) ? $document : [];
    return $actor;
}

function bms_activitypub_mark_remote_actor_deleted(string $actorUri, string $reason, ?int $httpStatus = null): bool
{
    $actorUri = bms_activitypub_stored_identifier_uri($actorUri, false);
    $pdo = bms_db();
    $row = bms_activitypub_remote_actor_row($actorUri);
    if ($row === null) {
        return false;
    }
    $actor = bms_activitypub_exact_actor($actorUri);
    // A deleted actor keeps its row, so it stays deleted, with its profile cleared.
    $stmt = $pdo->prepare("UPDATE " . bms_table('activitypub_remote_actors') . " SET lifecycle_state = 'deleted', document_json = '{}', last_fetch_status = :http_status, last_fetch_error = :reason, failure_count = failure_count + 1, last_failed_at = UTC_TIMESTAMP(), deleted_at = COALESCE(deleted_at, UTC_TIMESTAMP()), expires_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id AND lifecycle_state <> 'deleted'");
    $stmt->execute(['http_status' => $httpStatus, 'reason' => bms_text_substr($reason, 0, 1000), 'id' => (int)$row['id']]);
    $changed = $stmt->rowCount() > 0;
    $pdo->prepare("UPDATE " . bms_table('activitypub_followers') . " SET state = 'removed', moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND state NOT IN ('removed', 'blocked')")->execute($actor);
    if (bms_database_table_exists($pdo, bms_table('activitypub_following'))) {
        $pdo->prepare("UPDATE " . bms_table('activitypub_following') . " SET state = 'removed', state_changed_at = UTC_TIMESTAMP(), removed_at = COALESCE(removed_at, UTC_TIMESTAMP()), last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND state <> 'removed'")->execute($actor + ['reason' => bms_text_substr($reason, 0, 1000)]);
        $pdo->prepare("UPDATE " . bms_table('activitypub_remote_objects') . " SET lifecycle_state = 'deleted', content_html = '', content_text = '', metadata_json = '{}', deleted_at = COALESCE(deleted_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND lifecycle_state <> 'deleted'")->execute($actor);
        $pdo->prepare("UPDATE " . bms_table('activitypub_owner_interactions') . " SET state = 'retired', last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND state NOT IN ('undone', 'retired')")->execute($actor + ['reason' => bms_text_substr($reason, 0, 1000)]);
    }
    if (bms_database_table_exists($pdo, bms_table('activitypub_remote_replies'))) {
        $pdo->prepare("UPDATE " . bms_table('activitypub_remote_replies') . " SET moderation_state = 'hidden', lifecycle_state = 'deleted', content_html = '', content_text = '', deleted_at = COALESCE(deleted_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND lifecycle_state <> 'deleted'")->execute($actor);
        $pdo->prepare("UPDATE " . bms_table('activitypub_remote_interactions') . " SET state = 'undone', updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND state = 'active'")->execute($actor);
    }
    return $changed;
}

function bms_activitypub_mark_remote_actor_fetch_failure(string $actorUri, Throwable $error): void
{
    $status = $error instanceof BmsActivityPubSecurityException ? $error->httpStatus() : 0;
    if ($status === 410) {
        bms_activitypub_mark_remote_actor_deleted($actorUri, 'Remote actor dereference returned HTTP 410.', 410);
        return;
    }
    $row = bms_activitypub_remote_actor_row($actorUri);
    if ($row === null) {
        return;
    }
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_actors') . " SET lifecycle_state = CASE WHEN :http_status = 404 THEN 'unavailable' ELSE lifecycle_state END, last_fetch_status = :stored_status, last_fetch_error = :last_error, failure_count = failure_count + 1, last_failed_at = UTC_TIMESTAMP(), expires_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id AND lifecycle_state <> 'deleted'");
    // Only a message Bonumark wrote is kept for Admin to show; the detail of
    // anything else goes to the error log.
    $lastError = bms_failure_message($error, 'The remote actor could not be fetched because of an error on this site. The server error log has the detail.', 'activitypub-actor-fetch');
    $stmt->execute(['http_status' => $status, 'stored_status' => $status > 0 ? $status : null, 'last_error' => bms_text_substr($lastError, 0, 1000), 'id' => (int)$row['id']]);
}

/**
 * Store a fetched remote actor: its row, with only its profile (see
 * bms_activitypub_remote_actor_profile()). A blocked actor's profile stays
 * empty, as does a deleted actor's, which the fetch never reaches. It is never
 * written over another actor whose ID the database takes for this one's
 * (bms_activitypub_own_remote_actor_row()).
 */
function bms_activitypub_store_remote_actor(array $actor): array
{
    $profile = bms_activitypub_actor_is_blocked((string)$actor['actor_uri']) ? [] : bms_activitypub_remote_actor_profile(is_array($actor['document'] ?? null) ? $actor['document'] : []);
    $documentJson = bms_activitypub_remote_actor_profile_json($profile, bms_activitypub_remote_actor_row_bytes($actor));
    $values = [
        'actor_uri' => (string)$actor['actor_uri'],
        'actor_type' => (string)$actor['actor_type'],
        'preferred_username' => (string)$actor['preferred_username'],
        'display_name' => (string)$actor['display_name'],
        'inbox_url' => (string)$actor['inbox_url'],
        'shared_inbox_url' => (string)$actor['shared_inbox_url'] !== '' ? (string)$actor['shared_inbox_url'] : null,
        'public_key_id' => (string)$actor['public_key_id'],
        'public_key_pem' => (string)$actor['public_key_pem'],
        'key_owner_uri' => (string)$actor['key_owner_uri'],
        'document_json' => $documentJson,
    ];
    $table = bms_table('activitypub_remote_actors');
    $row = bms_activitypub_own_remote_actor_row((string)$actor['actor_uri']);
    if ($row === null) {
        try {
            bms_db()->prepare('INSERT INTO ' . $table . ' (' . implode(', ', array_keys($values)) . ', fetched_at, expires_at, created_at, updated_at) VALUES (:' . implode(', :', array_keys($values))
                . ', UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), UTC_TIMESTAMP(), UTC_TIMESTAMP())')->execute($values);
        } catch (PDOException $e) {
            // Another request stored the actor, or one like it, since.
            $row = (int)($e->errorInfo[1] ?? 0) === 1062 ? bms_activitypub_own_remote_actor_row((string)$actor['actor_uri'], true) : null;
            if ($row === null) {
                throw $e;
            }
        }
    }
    if ($row !== null) {
        bms_db()->prepare('UPDATE ' . $table . " SET document_json = IF(lifecycle_state = 'deleted', '{}', :document_json), lifecycle_state = IF(lifecycle_state = 'deleted', 'deleted', 'active'), actor_uri = :actor_uri, actor_type = :actor_type, preferred_username = :preferred_username, display_name = :display_name, inbox_url = :inbox_url, shared_inbox_url = :shared_inbox_url, public_key_id = :public_key_id, public_key_pem = :public_key_pem, key_owner_uri = :key_owner_uri, fetched_at = UTC_TIMESTAMP(), expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), last_fetch_status = NULL, last_fetch_error = NULL, failure_count = 0, last_failed_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id")
            ->execute($values + ['id' => (int)$row['id']]);
    }
    $stored = bms_activitypub_cached_remote_actor((string)$actor['actor_uri'], true);
    if (!is_array($stored)) {
        throw new RuntimeException('The remote actor cache write did not persist.');
    }
    return $stored;
}

function bms_activitypub_discover_remote_actor(string $actorUri, bool $force = false, ?callable $fetcher = null, ?callable $resolver = null, bool $persist = true): array
{
    $actorUri = bms_activitypub_identifier_uri($actorUri, false);
    bms_activitypub_validate_remote_url($actorUri, $resolver, false);
    if (!$force) {
        $cached = bms_activitypub_cached_remote_actor($actorUri, false);
        if (is_array($cached)) {
            return $cached;
        }
    }
    if ((string)(bms_activitypub_own_remote_actor_row($actorUri)['lifecycle_state'] ?? '') === 'deleted') {
        throw new BmsActivityPubSecurityException('The remote actor is permanently deleted.', 410);
    }
    try {
        $fetched = $fetcher !== null ? $fetcher($actorUri) : bms_activitypub_fetch_json($actorUri, null, $resolver);
    } catch (Throwable $e) {
        bms_activitypub_mark_remote_actor_fetch_failure($actorUri, $e);
        throw $e;
    }
    $document = is_array($fetched) && is_array($fetched['document'] ?? null) ? $fetched['document'] : $fetched;
    if (!is_array($document) || array_is_list($document)) {
        throw new BmsActivityPubSecurityException('The remote actor fetch returned an invalid document.', 502);
    }
    $actor = bms_activitypub_validate_remote_actor_document($document, $actorUri, $resolver);
    if (!hash_equals($actor['actor_uri'], bms_activitypub_fetched_url($fetched, $actorUri))) {
        throw new BmsActivityPubSecurityException('The remote actor document was not served at its own address.', 502);
    }
    if (!$persist) {
        return $actor;
    }
    return bms_activitypub_store_remote_actor($actor);
}

/**
 * The row of a remote actor an earlier version stored with an identifier
 * longer than 500 bytes: its id, an inbox, its key, or its key's owner.
 * The site uses such a row as stored and does not fetch the actor again,
 * since a profile with such an identifier is not kept now. Null when the
 * actor has no row, or every identifier in its row has at most 500 bytes.
 */
function bms_activitypub_remote_actor_stored_with_long_identifier(string $actorUri): ?array
{
    $actor = bms_activitypub_remote_actor_row($actorUri);
    if ($actor === null) {
        return null;
    }
    $long = array_filter(
        ['actor_uri', 'inbox_url', 'shared_inbox_url', 'public_key_id', 'key_owner_uri'],
        static fn(string $column): bool => strlen((string)($actor[$column] ?? '')) > bms_activitypub_identifier_max_bytes()
    );
    if ($long === []) {
        return null;
    }
    $document = json_decode((string)($actor['document_json'] ?? ''), true, bms_activitypub_json_max_depth());
    $actor['document'] = is_array($document) ? $document : [];
    return $actor;
}

/**
 * The remote actor whose id the site read back from its own tables, for a
 * delivery or one of the owner's actions: found as
 * bms_activitypub_discover_remote_actor() finds it, or, for an actor
 * stored with an identifier longer than 500 bytes, its row as stored,
 * which is not fetched again. A deleted actor stays deleted.
 */
function bms_activitypub_known_remote_actor(string $actorUri, bool $force = false, ?callable $fetcher = null, ?callable $resolver = null): array
{
    $actorUri = bms_activitypub_stored_identifier_uri($actorUri, false);
    $stored = bms_activitypub_remote_actor_stored_with_long_identifier($actorUri);
    if (!is_array($stored)) {
        return bms_activitypub_discover_remote_actor($actorUri, $force, $fetcher, $resolver, true);
    }
    bms_activitypub_validate_remote_url($actorUri, $resolver, false);
    if ((string)($stored['lifecycle_state'] ?? '') === 'deleted') {
        throw new BmsActivityPubSecurityException('The remote actor is permanently deleted.', 410);
    }
    return $stored;
}

/**
 * Limits on remote actor fetches caused by inbox requests that have not
 * authenticated yet.
 *
 * An inbox request names its actor before anything proves the sender holds
 * that actor's key, and an actor that is not cached must be fetched before
 * its signature can be checked. A fetch whose request then authenticates
 * stops counting, so ordinary federation from new actors is not limited.
 * Fetches that fail, or whose request does not authenticate, count against
 * the client network (an IPv4 address or an IPv6 /64) and the actor's host
 * within a sliding window. For an actor the site has a row for they count
 * against that actor in place of its host, so what others send never keeps
 * the site from the accounts it knows there. A failed actor fetch is not
 * repeated for a short time. Requests from fresh cached actors never reach
 * these limits.
 *
 * @return array{window_seconds:int,network_failures:int,host_failures:int,failure_cache_seconds:int}
 */
function bms_activitypub_inbox_discovery_policy(): array
{
    return [
        'window_seconds' => 600,
        'network_failures' => 10,
        'host_failures' => 30,
        'failure_cache_seconds' => 600,
    ];
}

/*
 * The lookups and failed fetches are kept in the shared rate limit store;
 * see throttle.php. A lookup is one hit with the client network in its first
 * place and the actor's host in its second. A failed fetch is a hit keyed by
 * the actor. While the store cannot be used, including before migration 0039
 * has created it, a request that needs a fetch fails like any other inbox
 * error, and requests from fresh cached actors go on as before.
 */
function bms_activitypub_actor_fetch_recently_failed(string $actorUri): bool
{
    $policy = bms_activitypub_inbox_discovery_policy();
    return bms_throttle_count('activitypub_fetch_failure', [$actorUri], (int)$policy['failure_cache_seconds'])['hits'] > 0;
}

function bms_activitypub_record_actor_fetch_failure(string $actorUri): void
{
    $policy = bms_activitypub_inbox_discovery_policy();
    bms_throttle_record('activitypub_fetch_failure', [$actorUri], (int)$policy['failure_cache_seconds']);
}

/** How long all lookups for one inbox request may take together, in seconds. */
const BMS_ACTIVITYPUB_INBOX_LOOKUP_SECONDS = 5.0;

/**
 * Take one of the two places for lookups that inbox requests make, and the
 * one its host has: a server that answers slowly holds up two requests at
 * most, and the site goes on answering the others. When none is free the
 * request is refused at once with HTTP 503, and the sender tries again later.
 * The places are database locks, which end with the request.
 *
 * @return list<string> The locks, for bms_activitypub_release_lookup_place().
 */
function bms_activitypub_take_lookup_place(string $actorUri): array
{
    $pdo = bms_db();
    $take = static function (string $place) use ($pdo): string {
        $lock = $pdo->quote('bms_ap_lookup_' . substr(hash('sha256', (string)(bms_db_config()['name'] ?? '') . '|' . bms_table_prefix() . '|' . $place), 0, 32));
        return (int)$pdo->query('SELECT GET_LOCK(' . $lock . ', 0)')->fetchColumn() === 1 ? $lock : '';
    };
    $host = $take('host ' . bms_activitypub_actor_domain($actorUri));
    $slot = $host !== '' ? ($take('slot 1') ?: $take('slot 2')) : '';
    if ($slot === '') {
        bms_activitypub_release_lookup_place([$host]);
        throw new BmsActivityPubSecurityException('Other remote profiles are being looked up. Try again later.', 503);
    }
    return [$host, $slot];
}

/** @param list<string> $locks */
function bms_activitypub_release_lookup_place(array $locks): void
{
    foreach (array_filter($locks) as $lock) {
        bms_db()->query('SELECT RELEASE_LOCK(' . $lock . ')')->fetchAll();
    }
}

/**
 * Reserve one actor fetch for the client network and for the actor's host,
 * or for the actor itself when the site knows it, or refuse it. The reservation is written before it is counted, so two
 * requests running at once cannot both take the last place.
 *
 * @return list<int> The reservation IDs.
 */
function bms_activitypub_reserve_actor_discovery(string $actorUri, string $clientAddress, bool $known = false): array
{
    $policy = bms_activitypub_inbox_discovery_policy();
    $network = bms_client_network_key($clientAddress);
    $host = $known ? $actorUri : bms_activitypub_actor_domain($actorUri);
    $window = (int)$policy['window_seconds'];
    $id = bms_throttle_record('activitypub_lookup', [$network, $host], $window);
    try {
        foreach ([[[$network, null], (int)$policy['network_failures']], [[null, $host], (int)$policy['host_failures']]] as [$values, $limit]) {
            if (bms_throttle_count('activitypub_lookup', $values, $window, ['failures_only' => true])['hits'] > $limit) {
                throw new BmsActivityPubSecurityException('Too many unverified remote actor lookups. Try again later.', 429);
            }
        }
    } catch (Throwable $e) {
        bms_throttle_release_quietly($id);
        throw $e;
    }
    return [$id];
}

/** An authenticated request's actor fetches no longer count against the limits. */
function bms_activitypub_settle_actor_discovery(array $reservations): void
{
    foreach ($reservations as $id) {
        bms_throttle_settle((int)$id, true);
    }
}

/**
 * The limit on new remote actors: 5,000 a day from one network (an IPv4
 * address or an IPv6 /64). An actor is new when the site has no row for
 * it. Its place is taken before it is fetched, and given back when the
 * request stores nothing for it. Past the limit the request gets 429,
 * which servers retry later; actors the site already knows are not
 * counted. The places are kept in the shared rate limit store.
 *
 * @return int The place's hit.
 */
function bms_activitypub_take_new_actor_place(string $clientAddress): int
{
    $take = bms_throttle_take('activitypub_new_actor', [bms_client_network_key($clientAddress)], 5000, 86400, ['inclusive' => true]);
    if (!$take['allowed']) {
        throw new BmsActivityPubSecurityException('Too many new remote actors from this network today. Try again later.', 429);
    }
    return (int)$take['id'];
}

/**
 * The limit on new remote replies: 1,000 a day from one network (an IPv4
 * address or an IPv6 /64). Its place is taken before anything about the
 * activity is fetched or stored, and given back when the activity adds no
 * reply. A reply to a reply the site stored while the request was under
 * way takes its place when it is stored. Past the limit the request gets
 * 429, which servers retry later. The places are kept in the shared rate
 * limit store.
 *
 * @return int The place's hit.
 */
function bms_activitypub_take_new_reply_place(string $clientAddress): int
{
    $take = bms_throttle_take('activitypub_new_reply', [bms_client_network_key($clientAddress)], 1000, 86400, ['inclusive' => true]);
    if (!$take['allowed']) {
        throw new BmsActivityPubSecurityException('Too many new replies from this network today. Try again later.', 429);
    }
    return (int)$take['id'];
}

/**
 * Whether $activity is a Create that would add a remote reply: a Note the
 * site does not have, in reply to one of its posts or to a reply to one.
 * bms_activitypub_process_reply_create() makes the full checks.
 */
function bms_activitypub_activity_adds_reply(array $activity): bool
{
    $note = $activity['object'] ?? null;
    if (trim((string)($activity['type'] ?? '')) !== 'Create' || !is_array($note) || array_is_list($note)) {
        return false;
    }
    try {
        $inReplyTo = bms_activitypub_identifier_uri(bms_activitypub_target_object_id($note['inReplyTo'] ?? null), false);
        $objectUri = bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false);
    } catch (BmsActivityPubSecurityException $e) {
        return false;
    }
    if (is_array(bms_activitypub_remote_reply_by_uri($objectUri))) {
        return false;
    }
    if (is_array(bms_activitypub_local_generation_by_uri($inReplyTo))) {
        return true;
    }
    $parent = bms_activitypub_remote_reply_by_uri($inReplyTo);
    return is_array($parent) && is_array(bms_activitypub_local_generation_by_uri((string)$parent['target_object_uri']));
}

/** The results of a Create that add a remote reply. */
function bms_activitypub_result_adds_reply(string $resultCode): bool
{
    return in_array($resultCode, ['reply_pending', 'reply_target_retired'], true);
}

/**
 * The limits on new notes from the accounts the owner follows: 200 a day
 * from one account, and 2,000 a day from one network (an IPv4 address or
 * an IPv6 /64), its followed accounts together. Their places are taken
 * before anything about the activity is fetched or stored, and given back
 * when the activity caches no new note. A note the site would not have
 * kept when its request came in, as from an account whose acceptance of
 * the owner's follow is stored while the request is under way, takes its
 * places when it is stored. An Update or a Delete of a note the site has
 * takes none, and neither does a remote reply. Past either limit the
 * request gets 429, which servers retry later. The places are kept in the
 * shared rate limit store.
 *
 * @return list<int> The places' hits.
 */
function bms_activitypub_take_new_followed_note_places(string $actorUri, string $clientAddress): array
{
    $account = bms_throttle_take('activitypub_new_note_actor', [bms_text_lower($actorUri)], 200, 86400, ['inclusive' => true]);
    if (!$account['allowed']) {
        throw new BmsActivityPubSecurityException('Too many new notes from this actor today. Try again later.', 429);
    }
    try {
        $network = bms_throttle_take('activitypub_new_note', [bms_client_network_key($clientAddress)], 2000, 86400, ['inclusive' => true]);
    } catch (Throwable $e) {
        bms_throttle_release_quietly((int)$account['id']);
        throw $e;
    }
    if (!$network['allowed']) {
        bms_throttle_release_quietly((int)$account['id']);
        throw new BmsActivityPubSecurityException('Too many new notes from this network today. Try again later.', 429);
    }
    return [(int)$account['id'], (int)$network['id']];
}

/**
 * Whether $activity is a Create that would cache a new note from an
 * account the owner follows: a Note, a poll or an article by that account that the site does
 * not have, from an account that accepted the owner's follow and is not
 * blocked, and not a remote reply.
 * bms_activitypub_process_create_or_cache() makes the full checks.
 */
function bms_activitypub_activity_adds_followed_note(array $activity): bool
{
    $note = bms_activitypub_object_as_note($activity['object'] ?? null);
    if (trim((string)($activity['type'] ?? '')) !== 'Create' || $note === null) {
        return false;
    }
    try {
        $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
        $objectUri = bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false);
        $noteActor = bms_activitypub_note_actor($note);
        $inReplyTo = bms_activitypub_note_in_reply_to($note);
        $inReplyTo = $inReplyTo !== '' ? bms_activitypub_identifier_uri($inReplyTo, false) : '';
    } catch (BmsActivityPubSecurityException $e) {
        return false;
    }
    $following = bms_activitypub_following_row_by_actor($actorUri);
    if (!is_array($following) || (string)$following['state'] !== 'accepted'
        || !hash_equals((string)$following['actor_uri'], $noteActor) || bms_activitypub_actor_is_blocked($actorUri)) {
        return false;
    }
    // A Create in reply to one of the site's posts or to a reply to one, or
    // of a note the site has as a reply, is a remote reply's; one in reply
    // to an address of the site's own that it does not know caches nothing.
    if ($inReplyTo !== '') {
        if (str_starts_with($inReplyTo, bms_activitypub_absolute_url('/activitypub/objects/'))
            || is_array(bms_activitypub_remote_reply_by_uri($objectUri))
            || is_array(bms_activitypub_local_generation_by_uri($inReplyTo))) {
            return false;
        }
        $parent = bms_activitypub_remote_reply_by_uri($inReplyTo);
        if (is_array($parent) && is_array(bms_activitypub_local_generation_by_uri((string)$parent['target_object_uri']))) {
            return false;
        }
    }
    $stmt = bms_db()->prepare('SELECT 1 FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :object_uri LIMIT 1');
    $stmt->execute(['object_uri' => $objectUri]);
    return $stmt->fetchColumn() === false;
}

/** The result of a Create that caches a new note from an account the owner follows. */
function bms_activitypub_result_adds_followed_note(string $resultCode): bool
{
    return $resultCode === 'remote_note_cached';
}

/**
 * The remote actor for an inbox request. A fresh cached actor is returned
 * with no lookup limit. Any fetch, including a refresh of a cached actor,
 * first passes the failure cache and the per-network and per-host limits,
 * and the fetch of an actor the site has no row for first takes a place
 * under the network's limit on new actors (bms_activitypub_take_new_actor_place()).
 * All fetches for one request end within 5 seconds together, two run at once
 * for the site, and one for each host (bms_activitypub_take_lookup_place()).
 *
 * @param array{client_address:string,reservations:list<int>,new_actor_places:list<int>,deadline?:float} $discovery
 */
function bms_activitypub_inbox_remote_actor(string $actorUri, bool $refresh, array &$discovery, ?callable $fetcher = null, ?callable $resolver = null): array
{
    if (!$refresh) {
        $cached = bms_activitypub_cached_remote_actor($actorUri, false);
        if (is_array($cached)) {
            bms_activitypub_validate_remote_url_syntax($actorUri);
            return $cached;
        }
    }
    // One the site can't tell from another it has is refused here, before
    // anything is fetched.
    $row = bms_activitypub_own_remote_actor_row($actorUri);
    if ((string)($row['lifecycle_state'] ?? '') === 'deleted') {
        throw new BmsActivityPubSecurityException('The remote actor is permanently deleted.', 410);
    }
    if (bms_activitypub_actor_fetch_recently_failed($actorUri)) {
        throw new BmsActivityPubSecurityException('The remote actor could not be fetched recently. Try again later.', 429);
    }
    $deadline = $discovery['deadline'] ??= microtime(true) + BMS_ACTIVITYPUB_INBOX_LOOKUP_SECONDS;
    $resolver ??= bms_activitypub_timed_resolver($deadline);
    $fetcher ??= static fn(string $url): array => bms_activitypub_fetch_json($url, null, $resolver, null, $deadline);
    $place = bms_activitypub_take_lookup_place($actorUri);
    try {
        if ($row === null) {
            $discovery['new_actor_places'][] = bms_activitypub_take_new_actor_place((string)$discovery['client_address']);
        }
        $discovery['reservations'] = array_merge($discovery['reservations'], bms_activitypub_reserve_actor_discovery($actorUri, (string)$discovery['client_address'], $row !== null));
    } catch (Throwable $e) {
        bms_activitypub_release_lookup_place($place);
        throw $e;
    }
    try {
        return bms_activitypub_discover_remote_actor($actorUri, true, $fetcher, $resolver, false);
    } catch (Throwable $e) {
        try {
            bms_activitypub_record_actor_fetch_failure($actorUri);
        } catch (Throwable $recordError) {
            error_log('Bonumark Stream could not record a failed ActivityPub actor fetch: ' . $recordError->getMessage());
        }
        throw $e;
    } finally {
        bms_activitypub_release_lookup_place($place);
    }
}

function bms_activitypub_inbox_request_headers(): array
{
    $headers = function_exists('getallheaders') ? getallheaders() : [];
    if (!is_array($headers)) {
        $headers = [];
    }
    foreach ($_SERVER as $key => $value) {
        if (str_starts_with((string)$key, 'HTTP_')) {
            $name = str_replace('_', '-', strtolower(substr((string)$key, 5)));
            $headers[$name] = (string)$value;
        } elseif (in_array($key, ['CONTENT_TYPE', 'CONTENT_LENGTH'], true)) {
            $headers[str_replace('_', '-', strtolower($key))] = (string)$value;
        }
    }
    return bms_activitypub_normalize_request_headers($headers);
}

function bms_activitypub_inbox_read_body(?string $providedBody = null, ?int $contentLength = null): string
{
    $limit = bms_activitypub_inbox_max_bytes();
    if ($contentLength !== null && ($contentLength < 0 || $contentLength > $limit)) {
        throw new BmsActivityPubSecurityException('The inbox request is too large.', 413);
    }
    if ($providedBody !== null) {
        $body = $providedBody;
    } else {
        $stream = fopen('php://input', 'rb');
        $body = is_resource($stream) ? stream_get_contents($stream, $limit + 1) : false;
        if (is_resource($stream)) {
            fclose($stream);
        }
        if (!is_string($body)) {
            throw new BmsActivityPubSecurityException('The inbox request body could not be read.', 400);
        }
    }
    if ($body === '' || strlen($body) > $limit) {
        throw new BmsActivityPubSecurityException('The inbox request is empty or too large.', strlen($body) > $limit ? 413 : 400);
    }
    return $body;
}

function bms_activitypub_inbox_content_type_is_supported(string $contentType): bool
{
    $type = strtolower(trim(explode(';', $contentType, 2)[0]));
    return in_array($type, ['application/activity+json', 'application/ld+json', 'application/json'], true);
}

function bms_activitypub_target_object_id(mixed $object): string
{
    if (is_string($object)) {
        return trim($object);
    }
    if (is_array($object) && !array_is_list($object)) {
        return bms_activitypub_text_field($object, 'id');
    }
    return '';
}

/**
 * The ID of what $note answers, or '' when it answers nothing. One that
 * isn't an https: address, such as an http:, tag: or urn: one, is left out:
 * no post this site has or keeps is at it, and the note is taken without it.
 */
function bms_activitypub_note_in_reply_to(array $note): string
{
    $inReplyTo = bms_activitypub_target_object_id($note['inReplyTo'] ?? null);
    return stripos($inReplyTo, 'https:') === 0 ? $inReplyTo : '';
}

function bms_activitypub_insert_replay_fingerprint(array $verification): bool
{
    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_signature_replays') . ' (fingerprint, key_id, created_at, expires_at) VALUES (:fingerprint, :key_id, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))');
        $stmt->execute(['fingerprint' => (string)$verification['fingerprint'], 'key_id' => (string)$verification['key_id']]);
        return true;
    } catch (PDOException $e) {
        if ((string)$e->getCode() === '23000') {
            return false;
        }
        throw $e;
    }
}

/** The receipt of the activity $activityUri from $actorUri: receipts are kept per actor and id (migration 0042). */
function bms_activitypub_existing_receipt(string $actorUri, string $activityUri): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE activity_uri = :activity_uri AND actor_uri = :actor_uri LIMIT 1');
    $stmt->execute(['activity_uri' => $activityUri, 'actor_uri' => $actorUri]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * What a receipt keeps of its activity: only what the site reads from it
 * later, or nothing.
 * - A Follow keeps what its Accept or Reject quotes
 *   (bms_activitypub_follow_response_document()): its id, its type, its
 *   actor and its object, as addresses, until a newer Follow from the same
 *   follower takes its place (bms_activitypub_upsert_follower()).
 * - A Create or Update keeps what a remote reply is shown by
 *   (bms_activitypub_public_reply_rows(),
 *   bms_activitypub_reply_receipt_details()): its id, its type, its actor,
 *   and its object's id, public addressing, content warning, and pictures
 *   and other media, as addresses with their descriptions. Of a reply not
 *   sent to the public it keeps at most two addresses, which say whom it was
 *   for. Once it is processed, it keeps them only while it is the latest
 *   activity of a reply (bms_activitypub_settle_receipt_json()).
 * - Every other activity keeps nothing: its receipt holds its id, its type
 *   and the hash of the body it came in, with who sent it.
 * A kept activity is its own kept activity.
 */
function bms_activitypub_receipt_kept_activity(array $activity): array
{
    $type = trim((string)($activity['type'] ?? ''));
    if (!in_array($type, ['Follow', 'Create', 'Update'], true)) {
        return [];
    }
    $address = static function (mixed $value): string {
        $value = is_string($value) ? trim($value) : '';
        return strlen($value) <= 2048 ? $value : '';
    };
    $actor = $activity['actor'] ?? null;
    $kept = [
        'id' => $address($activity['id'] ?? null),
        'type' => $type,
        'actor' => $address(is_array($actor) && !array_is_list($actor) ? ($actor['id'] ?? null) : $actor),
    ];
    if ($type === 'Follow') {
        $kept['object'] = $address(bms_activitypub_target_object_id($activity['object'] ?? null));
        return $kept;
    }
    $note = bms_activitypub_object_as_note($activity['object'] ?? null) ?? $activity['object'] ?? null;
    if (is_array($note) && !array_is_list($note)) {
        // The check compares the id as it came, so an id is kept as it
        // came, unless it is too long to be any reply's.
        $object = is_string($note['id'] ?? null) && strlen((string)$note['id']) <= 2048 ? ['id' => (string)$note['id']] : [];
        foreach (bms_activitypub_note_public_addressing($note) as $field => $addresses) {
            $object[$field] = array_values(array_unique($addresses));
        }
        if (!bms_activitypub_note_is_public($note)) {
            $addresses = array_filter(bms_activitypub_note_addresses($note), static fn(string $value): bool => strlen($value) <= 2048);
            $followers = array_filter($addresses, 'bms_activitypub_is_followers_address');
            if ($addresses !== []) {
                $object['to'] = array_slice(array_values($followers !== [] ? $followers : $addresses), 0, $followers !== [] ? 1 : 2);
            }
        }
        // Kept when there is none, too. What an earlier version kept of a note,
        // which has neither its type nor this, says nothing of it, and stays so.
        if (isset($note['type']) || isset($note['summary'])) {
            $object['summary'] = trim(bms_text_substr(bms_activitypub_text_field($note, 'summary'), 0, 1000));
        }
        $attachments = is_array($note['attachment'] ?? null) ? $note['attachment'] : [];
        foreach (array_slice(array_is_list($attachments) ? $attachments : [$attachments], 0, 8) as $attachment) {
            foreach (bms_activitypub_remote_media_items([$attachment]) as $item) {
                $object['attachment'][] = ['mediaType' => $item['media_type'], 'url' => $item['url'], 'name' => trim(bms_text_substr(bms_activitypub_text_field($attachment, 'name'), 0, 1000))];
            }
        }
        $kept['object'] = $object;
    }
    return $kept;
}

/** The JSON a receipt keeps of $activity: see bms_activitypub_receipt_kept_activity(). */
function bms_activitypub_receipt_json(array $activity): string
{
    $kept = bms_activitypub_receipt_kept_activity($activity);
    if ($kept === []) {
        return '';
    }
    $json = json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($json)) {
        throw new BmsActivityPubSecurityException('The activity could not be retained safely.', 400);
    }
    return $json;
}

/** The results of a Create or Update that make its receipt the latest activity of a remote reply. */
function bms_activitypub_result_names_reply_receipt(string $resultCode): bool
{
    return in_array($resultCode, ['reply_pending', 'reply_target_retired', 'reply_updated', 'reply_update_unchanged'], true);
}

/**
 * Once a Create or Update is processed, its receipt keeps its JSON only
 * when a remote reply is now shown from it. A blocked actor's Follow, which
 * nobody answers, keeps none.
 */
function bms_activitypub_settle_receipt_json(int $receiptId, string $type, string $resultCode): void
{
    if ((in_array($type, ['Create', 'Update'], true) && !bms_activitypub_result_names_reply_receipt($resultCode)) || ($type === 'Follow' && $resultCode === 'blocked_actor')) {
        bms_activitypub_clear_receipt_json($receiptId);
    }
}

/**
 * Keep nothing of the activity of receipt $receiptId, which nothing reads
 * any more: a reply's earlier Create or Update once a newer one is its
 * latest. $currentId, the receipt that took its place, is left as it is.
 */
function bms_activitypub_clear_receipt_json(int $receiptId, int $currentId = 0): void
{
    if ($receiptId < 1 || $receiptId === $currentId) {
        return;
    }
    bms_db()->prepare("UPDATE " . bms_table('activitypub_inbox_receipts') . " SET activity_json = '' WHERE id = :id AND activity_json <> ''")->execute(['id' => $receiptId]);
}

/**
 * Store the receipt of a new activity, with what it keeps of the activity
 * (bms_activitypub_receipt_kept_activity()).
 */
function bms_activitypub_insert_receipt(array $activity, array $verification, string $body): array
{
    $activityUri = bms_activitypub_identifier_uri((string)($activity['id'] ?? ''), true);
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $existing = bms_activitypub_existing_receipt($actorUri, $activityUri);
    if (is_array($existing)) {
        return ['receipt' => $existing, 'duplicate' => true];
    }
    $json = bms_activitypub_receipt_json($activity);
    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_inbox_receipts') . ' (activity_uri, activity_type, actor_uri, key_id, body_hash, signature_date, activity_json, status, result_code, received_at, processed_at) VALUES (:activity_uri, :activity_type, :actor_uri, :key_id, :body_hash, :signature_date, :activity_json, :status, :result_code, UTC_TIMESTAMP(), NULL)');
        $stmt->execute([
            'activity_uri' => $activityUri,
            'activity_type' => bms_text_substr(trim((string)($activity['type'] ?? '')), 0, 40),
            'actor_uri' => $actorUri,
            'key_id' => (string)$verification['key_id'],
            'body_hash' => hash('sha256', $body),
            'signature_date' => (string)$verification['signature_date'],
            'activity_json' => $json,
            'status' => 'received',
            'result_code' => '',
        ]);
    } catch (PDOException $e) {
        if ((string)$e->getCode() !== '23000') {
            throw $e;
        }
        $existing = bms_activitypub_existing_receipt($actorUri, $activityUri);
        if (!is_array($existing)) {
            throw $e;
        }
        return ['receipt' => $existing, 'duplicate' => true];
    }
    $receipt = bms_activitypub_existing_receipt($actorUri, $activityUri);
    return ['receipt' => is_array($receipt) ? $receipt : ['id' => (int)bms_db()->lastInsertId()], 'duplicate' => false];
}

function bms_activitypub_finish_receipt(int $receiptId, string $status, string $resultCode): void
{
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('activitypub_inbox_receipts') . ' SET status = :status, result_code = :result_code, processed_at = UTC_TIMESTAMP() WHERE id = :id');
    $stmt->execute(['status' => $status, 'result_code' => bms_text_substr($resultCode, 0, 80), 'id' => $receiptId]);
}

/**
 * Store a follower's Follow: a new one waits for approval, or is accepted, as
 * the policy says. One who asks again stays accepted.
 */
function bms_activitypub_upsert_follower(array $activity, array $remoteActor, int $receiptId): array
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $followUri = bms_activitypub_identifier_uri((string)($activity['id'] ?? ''), true);
    $state = bms_activitypub_follow_policy() === 'automatic' ? 'accepted' : 'pending';
    // Read without a lock. A locking read of a follower not stored yet would
    // also lock the space in the index its row goes into, and two new
    // followers' Follows at the same moment would then wait on each other.
    // When two Follows from one follower cross, the one replaced first may
    // keep its JSON until its receipt is removed after 30 days.
    $earlier = bms_db()->prepare('SELECT actor_uri, state, follow_receipt_id, response_activity_uri FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = :actor_uri LIMIT 1');
    $earlier->execute(['actor_uri' => $actorUri]);
    $earlierFollower = $earlier->fetch() ?: [];
    // Another account's, whose ID the database takes for this one's. Once that
    // one follows no more, its row is this one's.
    if ($earlierFollower !== [] && !hash_equals((string)$earlierFollower['actor_uri'], $actorUri) && !in_array((string)$earlierFollower['state'], ['removed', 'rejected'], true)) {
        throw new BmsActivityPubSecurityException(BMS_ACTIVITYPUB_LIKE_ANOTHER, 409);
    }
    $earlierReceiptId = (int)($earlierFollower['follow_receipt_id'] ?? 0);
    bms_activitypub_supersede_responses_of($earlierFollower);
    $sql = 'INSERT INTO ' . bms_table('activitypub_followers') . ' (remote_actor_id, actor_uri, follow_activity_uri, follow_receipt_id, state, response_activity_uri, followed_at, moderated_at, created_at, updated_at) '
        . 'VALUES (:remote_actor_id, :actor_uri, :follow_activity_uri, :follow_receipt_id, :state, NULL, UTC_TIMESTAMP(), :moderated_at, UTC_TIMESTAMP(), UTC_TIMESTAMP()) '
        . 'ON DUPLICATE KEY UPDATE remote_actor_id = VALUES(remote_actor_id), actor_uri = VALUES(actor_uri), follow_activity_uri = VALUES(follow_activity_uri), follow_receipt_id = VALUES(follow_receipt_id), moderated_at = IF(state IN (\'blocked\', \'accepted\'), moderated_at, VALUES(moderated_at)), state = IF(state IN (\'blocked\', \'accepted\'), state, VALUES(state)), response_activity_uri = NULL, followed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP()';
    $stmt = bms_db()->prepare($sql);
    $stmt->execute([
        'remote_actor_id' => (int)$remoteActor['id'],
        'actor_uri' => $actorUri,
        'follow_activity_uri' => $followUri,
        'follow_receipt_id' => $receiptId,
        'state' => $state,
        'moderated_at' => $state === 'accepted' ? gmdate('Y-m-d H:i:s') : null,
    ]);
    $select = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_followers') . ' WHERE actor_uri = :actor_uri LIMIT 1');
    $select->execute(['actor_uri' => $actorUri]);
    $follower = $select->fetch();
    if (!is_array($follower)) {
        throw new RuntimeException('The follower relationship was not persisted.');
    }
    // The follower's earlier Follow is quoted by no response from now on.
    bms_activitypub_clear_receipt_json($earlierReceiptId, $receiptId);
    return $follower;
}

function bms_activitypub_follow_response_document(array $follower, string $decision, ?string $baseUrl = null): array
{
    $decision = $decision === 'accepted' ? 'Accept' : 'Reject';
    $stmt = bms_db()->prepare('SELECT activity_json FROM ' . bms_table('activitypub_inbox_receipts') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => (int)$follower['follow_receipt_id']]);
    $activity = json_decode((string)$stmt->fetchColumn(), true, bms_activitypub_json_max_depth());
    if (!is_array($activity)) {
        $activity = (string)$follower['follow_activity_uri'];
    }
    $token = substr(hash('sha256', (string)$follower['follow_activity_uri'] . "\n" . $decision), 0, 24);
    return [
        '@context' => bms_activitypub_context(),
        'id' => bms_activitypub_absolute_url('/activitypub/activities/follow-response/' . (int)$follower['id'] . '/' . strtolower($decision) . '/' . $token, $baseUrl),
        'type' => $decision,
        'actor' => bms_activitypub_actor_url($baseUrl),
        'object' => $activity,
        'to' => [(string)$follower['actor_uri']],
    ];
}

/**
 * Queue the Accept or Reject that tells $follower, its row, of the owner's
 * decision. It takes the place of the follower's own earlier answer and
 * touches nobody else's.
 */
function bms_activitypub_queue_follow_response(array $follower, string $decision): ?int
{
    $decision = $decision === 'accepted' ? 'accepted' : 'rejected';
    $remoteActor = bms_activitypub_remote_actor_of($follower);
    if (!is_array($remoteActor)) {
        throw new RuntimeException('The remote actor cache is unavailable for the response delivery.');
    }
    $inboxUrl = bms_activitypub_actor_delivery_inbox($remoteActor);
    // The address is checked again, its server's name included, before the
    // response is sent. That server can be away now.
    bms_activitypub_validate_remote_url_syntax($inboxUrl);
    $document = bms_activitypub_follow_response_document($follower, $decision);
    $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($payload)) {
        throw new RuntimeException('The follower response could not be encoded.');
    }
    $activityUri = (string)$document['id'];
    $dedupeKey = hash('sha256', 'follower_response' . "\n" . $activityUri . "\n" . $inboxUrl);
    $previousUri = (string)($follower['response_activity_uri'] ?? '');
    $stmt = bms_db()->prepare('INSERT IGNORE INTO ' . bms_table('activitypub_deliveries') . ' (delivery_type, event_id, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, status, attempt_count, available_at, last_attempt_at, delivered_at, http_status, last_error, created_at, updated_at) VALUES (:delivery_type, NULL, :activity_uri, :payload_json, :dedupe_key, :inbox_url, :actor_ids, :status, 0, UTC_TIMESTAMP(), NULL, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $stmt->execute([
        'delivery_type' => 'follower_response',
        'activity_uri' => $activityUri,
        'payload_json' => $payload,
        'dedupe_key' => $dedupeKey,
        'inbox_url' => $inboxUrl,
        'actor_ids' => json_encode([(int)$remoteActor['id']]),
        'status' => 'pending',
    ]);
    $inserted = $stmt->rowCount() > 0 ? (int)bms_db()->lastInsertId() : 0;
    if ($previousUri !== $activityUri) {
        // The follower's earlier answer isn't sent any more.
        bms_activitypub_supersede_responses_of($follower);
        $update = bms_db()->prepare('UPDATE ' . bms_table('activitypub_followers') . ' SET response_activity_uri = :activity_uri, updated_at = UTC_TIMESTAMP() WHERE id = :id');
        $update->execute(['activity_uri' => $activityUri, 'id' => (int)$follower['id']]);
    }
    // An answer that was superseded, or that another one followed, is sent
    // again when the owner returns to it.
    $settled = $previousUri !== $activityUri ? "'delivered', 'dead', 'cancelled', 'superseded'" : "'superseded'";
    $revive = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'pending', attempt_count = 0, available_at = UTC_TIMESTAMP(), delivered_at = NULL, http_status = NULL, last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE dedupe_key = :dedupe_key AND status IN (" . $settled . ')');
    $revive->execute(['dedupe_key' => $dedupeKey]);
    if ($inserted > 0) {
        return $inserted;
    }
    $select = bms_db()->prepare('SELECT id FROM ' . bms_table('activitypub_deliveries') . ' WHERE dedupe_key = :dedupe_key LIMIT 1');
    $select->execute(['dedupe_key' => $dedupeKey]);
    $id = $select->fetchColumn();
    return $id !== false ? (int)$id : null;
}

/**
 * Supersede the Accept or Reject to $follower that is still waiting to be
 * sent, before another one takes its place.
 */
function bms_activitypub_supersede_responses_of(array $follower): void
{
    if (trim((string)($follower['response_activity_uri'] ?? '')) === '') {
        return;
    }
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'superseded', last_error = 'A newer response to the same follower replaced it.', updated_at = UTC_TIMESTAMP() WHERE delivery_type = 'follower_response' AND status IN ('pending', 'retry') AND activity_uri = :activity_uri");
    $stmt->execute(['activity_uri' => (string)$follower['response_activity_uri']]);
}

/**
 * Tell a follower's server that it isn't followed any more, with a Reject. The
 * owner's decision stands whether or not that can be sent.
 */
function bms_activitypub_tell_follower(array $follower): ?int
{
    try {
        return bms_activitypub_queue_follow_response($follower, 'rejected');
    } catch (PDOException $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('Bonumark Stream could not queue an answer to a follower: ' . $e->getMessage());
        return null;
    }
}

/** How long inbox receipts are kept, in days. */
function bms_activitypub_inbox_receipt_retention_days(): int
{
    return 30;
}

/**
 * Remove inbox receipts older than the retention period, at most $limit of
 * them, oldest first. Kept are the receipts a follower or a remote reply
 * still reads: a follower's Follow, which its Accept or Reject quotes, and
 * the Create or Update of a reply. Returns how many were removed.
 */
function bms_activitypub_prune_inbox_receipts(int $limit = 1000): int
{
    $limit = max(1, min(10000, $limit));
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('activitypub_inbox_receipts')
        . ' WHERE received_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL ' . bms_activitypub_inbox_receipt_retention_days() . ' DAY)'
        . ' AND id NOT IN (SELECT follow_receipt_id FROM ' . bms_table('activitypub_followers') . ')'
        . ' AND id NOT IN (SELECT created_receipt_id FROM ' . bms_table('activitypub_remote_replies') . ')'
        . ' AND id NOT IN (SELECT last_receipt_id FROM ' . bms_table('activitypub_remote_replies') . ')'
        . ' ORDER BY id ASC LIMIT ' . $limit);
    $stmt->execute();
    return $stmt->rowCount();
}

/**
 * Bring receipts stored by earlier versions, which kept the whole JSON of
 * each activity of a type the inbox acts on, to what a receipt keeps now
 * (bms_activitypub_receipt_kept_activity()): at most $limit receipts a run,
 * in id order, from where the last run stopped, which the setting
 * activitypub_receipts_trimmed_through holds. A Follow keeps what it may
 * only when it is a follower's, and a Create or Update only when a remote
 * reply is shown from it. Receipts stored since keep only that already, so
 * the runs after the last earlier receipt find nothing to change. Returns
 * how many receipts were changed.
 */
function bms_activitypub_trim_inbox_receipts(int $limit = 1000): int
{
    $limit = max(1, min(10000, $limit));
    $pdo = bms_db();
    $receipts = bms_table('activitypub_inbox_receipts');
    $after = max(0, (int)bms_setting('activitypub_receipts_trimmed_through', '0'));
    $stmt = $pdo->prepare('SELECT id, activity_type, OCTET_LENGTH(activity_json) AS json_bytes FROM ' . $receipts . ' WHERE id > :after ORDER BY id ASC LIMIT ' . $limit);
    $stmt->execute(['after' => $after]);
    $rows = $stmt->fetchAll() ?: [];
    if ($rows === []) {
        return 0;
    }
    $read = $pdo->prepare('SELECT activity_json FROM ' . $receipts . ' WHERE id = :id');
    // A receipt changed since it was read, such as one a newer activity of
    // its reply has cleared, is left as it is.
    $write = $pdo->prepare('UPDATE ' . $receipts . ' SET activity_json = :json WHERE id = :id AND OCTET_LENGTH(activity_json) = :bytes');
    $changed = 0;
    $clear = [];
    $whole = [];
    foreach ($rows as $row) {
        $id = (int)$row['id'];
        $bytes = (int)$row['json_bytes'];
        if ($bytes === 0) {
            continue;
        }
        $type = (string)$row['activity_type'];
        if (!in_array($type, ['Follow', 'Create', 'Update'], true)) {
            $clear[] = $id;
            continue;
        }
        $read->execute(['id' => $id]);
        $old = (string)$read->fetchColumn();
        // Read as bms_activitypub_public_reply_rows() reads it.
        $activity = json_decode($old, true);
        try {
            $kept = is_array($activity) && !array_is_list($activity) ? bms_activitypub_receipt_json($activity) : '';
        } catch (BmsActivityPubSecurityException $e) {
            $kept = '';
        }
        if ($kept === $old) {
            continue;
        }
        $whole[$id] = ['kept' => $kept, 'bytes' => strlen($old)];
    }
    if ($whole !== []) {
        // What is read later: a follower's Follow, and the latest Create
        // or Update of a remote reply.
        $marks = implode(',', array_fill(0, count($whole), '?'));
        $readLater = [];
        foreach ([['activitypub_followers', 'follow_receipt_id'], ['activitypub_remote_replies', 'last_receipt_id']] as [$table, $column]) {
            $used = $pdo->prepare('SELECT ' . $column . ' FROM ' . bms_table($table) . ' WHERE ' . $column . ' IN (' . $marks . ')');
            $used->execute(array_keys($whole));
            $readLater += array_fill_keys(array_map('intval', $used->fetchAll(PDO::FETCH_COLUMN) ?: []), true);
        }
        foreach ($whole as $id => $receipt) {
            $write->execute(['json' => isset($readLater[$id]) ? $receipt['kept'] : '', 'id' => $id, 'bytes' => $receipt['bytes']]);
            $changed += $write->rowCount();
        }
    }
    if ($clear !== []) {
        $update = $pdo->prepare("UPDATE " . $receipts . " SET activity_json = '' WHERE id IN (" . implode(',', array_fill(0, count($clear), '?')) . ") AND activity_json <> ''");
        $update->execute($clear);
        $changed += $update->rowCount();
    }
    bms_set_setting('activitypub_receipts_trimmed_through', (string)max(array_map(static fn(array $row): int => (int)$row['id'], $rows)));
    return $changed;
}

/** How long a remote actor nothing refers to is kept after it was last fetched, in days. */
function bms_activitypub_remote_actor_retention_days(): int
{
    return 30;
}

/**
 * The checks that nothing refers to the remote actor a: no follower,
 * Following, reply, interaction, cached object, reply target or block of
 * it, in any state, and none of their logs. A delivery is checked apart:
 * see bms_activitypub_actor_ids_with_deliveries().
 *
 * @return list<string>
 */
function bms_activitypub_remote_actor_references(): array
{
    $byId = ['activitypub_followers', 'activitypub_following', 'activitypub_follow_log', 'activitypub_remote_replies', 'activitypub_remote_interactions',
        'activitypub_interaction_log', 'activitypub_owner_interactions', 'activitypub_owner_action_log', 'activitypub_remote_objects', 'activitypub_reply_targets'];
    $checks = [];
    foreach ($byId as $table) {
        $checks[] = 'SELECT 1 FROM ' . bms_table($table) . ' x WHERE x.remote_actor_id = a.id';
    }
    foreach (['activitypub_followers', 'activitypub_following'] as $table) {
        $checks[] = 'SELECT 1 FROM ' . bms_table($table) . ' x WHERE x.actor_uri = a.actor_uri';
    }
    $checks[] = 'SELECT 1 FROM ' . bms_table('activitypub_blocks') . " x WHERE x.block_type = 'actor' AND x.block_value = a.actor_uri";
    return $checks;
}

/**
 * The ids among $actorIds that a delivery still names as a recipient: one
 * waiting to be sent, or one that failed, which the owner can send again.
 *
 * @param list<int> $actorIds
 * @return array<int,true>
 */
function bms_activitypub_actor_ids_with_deliveries(array $actorIds): array
{
    $wanted = array_fill_keys($actorIds, true);
    $named = [];
    $stmt = bms_db()->query("SELECT recipient_actor_ids_json FROM " . bms_table('activitypub_deliveries') . " WHERE status IN ('pending', 'retry', 'processing', 'dead') AND recipient_actor_ids_json IS NOT NULL");
    while ($stmt && ($json = $stmt->fetchColumn()) !== false) {
        $ids = json_decode((string)$json, true);
        foreach (is_array($ids) ? $ids : [] as $id) {
            if (is_int($id) || (is_string($id) && ctype_digit($id))) {
                if (isset($wanted[(int)$id])) {
                    $named[(int)$id] = true;
                }
            }
        }
    }
    return $named;
}

/** The domains the owner blocked, as bms_activitypub_actor_domain() gives them. */
function bms_activitypub_blocked_domains(): array
{
    $stmt = bms_db()->query("SELECT block_value FROM " . bms_table('activitypub_blocks') . " WHERE block_type = 'domain'");
    return array_map('strval', $stmt ? ($stmt->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
}

/**
 * The SQL that matches an actor address a.actor_uri on host $domain, in
 * any letter case, with or without a port or a final dot, and its
 * parameters. It matches no address on another host.
 *
 * @return array{sql:string,params:array<string,string>}
 */
function bms_activitypub_domain_actor_match(string $domain): array
{
    $sql = [];
    $params = [];
    foreach ([$domain, $domain . '.'] as $index => $host) {
        $base = 'https://' . $host;
        $escaped = addcslashes($base, '\\%_');
        $sql[] = 'a.actor_uri = :host' . $index;
        $params['host' . $index] = $base;
        foreach (['/', ':', '?'] as $place => $separator) {
            $sql[] = 'a.actor_uri LIKE :under' . $index . '_' . $place;
            $params['under' . $index . '_' . $place] = $escaped . $separator . '%';
        }
    }
    return ['sql' => '(' . implode(' OR ', $sql) . ')', 'params' => $params];
}

/**
 * Bring the stored remote actors to the rules a new one follows, at most
 * $limit of each kind of change in a run:
 * - a deleted or blocked actor keeps its row, with its profile cleared;
 * - every other stored profile holds only what the site uses
 *   (bms_activitypub_remote_actor_profile()), at most 16 KiB with the
 *   row's own columns; one larger is cleared, with the key when the
 *   columns alone are larger, and is fetched again the next time it is
 *   used, which refuses it if it is still too large;
 * - every stored key is kept as OpenSSL exports it, and every stored name
 *   cut to its column's limit in bytes, a batch of rows at a time;
 * - an actor nothing refers to (bms_activitypub_remote_actor_references(),
 *   and no delivery) is removed 30 days after it was last fetched, unless
 *   it is deleted or the owner blocked it by name. A domain block is kept
 *   by its domain, so it does not keep the rows of the domain's actors.
 *
 * @return array{profiles_cleared:int,profiles_trimmed:int,actors_removed:int}
 */
function bms_activitypub_tidy_remote_actors(int $limit = 200): array
{
    $limit = max(1, min(1000, $limit));
    $pdo = bms_db();
    $actors = bms_table('activitypub_remote_actors');
    $notEmpty = "CAST(a.document_json AS BINARY) <> CAST('{}' AS BINARY)";

    // Deleted and blocked actors: by state, by follower, by actor block,
    // then by domain. Each starts from what marks the actor, so a run reads
    // only those actors' rows.
    $clearIds = [];
    foreach ([
        'SELECT a.id FROM ' . $actors . " a WHERE a.lifecycle_state = 'deleted' AND " . $notEmpty,
        'SELECT a.id FROM ' . bms_table('activitypub_followers') . ' x INNER JOIN ' . $actors . " a ON a.actor_uri = x.actor_uri WHERE x.state = 'blocked' AND " . $notEmpty,
        'SELECT a.id FROM ' . bms_table('activitypub_blocks') . ' x INNER JOIN ' . $actors . " a ON a.actor_uri = x.block_value WHERE x.block_type = 'actor' AND " . $notEmpty,
    ] as $sql) {
        if (count($clearIds) >= $limit) {
            break;
        }
        $clear = $pdo->query($sql . ' LIMIT ' . ($limit - count($clearIds)));
        $clearIds = array_merge($clearIds, array_map('intval', $clear ? ($clear->fetchAll(PDO::FETCH_COLUMN) ?: []) : []));
    }
    foreach (bms_activitypub_blocked_domains() as $domain) {
        if (count($clearIds) >= $limit || $domain === '') {
            break;
        }
        $match = bms_activitypub_domain_actor_match($domain);
        $candidates = $pdo->prepare('SELECT a.id, a.actor_uri FROM ' . $actors . ' a WHERE ' . $match['sql'] . ' AND ' . $notEmpty . ' ORDER BY a.id ASC LIMIT ' . ($limit - count($clearIds)));
        $candidates->execute($match['params']);
        foreach ($candidates->fetchAll() ?: [] as $row) {
            if (bms_activitypub_actor_domain((string)$row['actor_uri']) === $domain) {
                $clearIds[] = (int)$row['id'];
            }
        }
    }
    $cleared = 0;
    if ($clearIds !== []) {
        $clearIds = array_values(array_unique($clearIds));
        $update = $pdo->prepare("UPDATE " . $actors . " SET document_json = '{}', updated_at = UTC_TIMESTAMP() WHERE id IN (" . implode(',', array_fill(0, count($clearIds), '?')) . ") AND CAST(document_json AS BINARY) <> CAST('{}' AS BINARY)");
        $update->execute($clearIds);
        $cleared = $update->rowCount();
    }

    // Profiles stored whole by earlier versions (every actor document has
    // an inbox, and a profile never does), profiles larger than a new
    // actor's may be, and, a batch at a time from where the last run
    // stopped (the setting activitypub_remote_actors_trimmed_through), every
    // stored row: earlier versions kept a key as it came, with any text
    // around it, and cut names in characters. Each row's key is kept as
    // OpenSSL exports it, the same key, and its names are cut to their
    // columns' limits in bytes, as a new actor's are; a key whose form alone
    // changes is not fetched again. A row whose own columns alone are still
    // larger than a profile may be, such as one whose key OpenSSL cannot
    // read, loses its key as well, and is fetched again the next time it is
    // used, when the fetch refuses it if it is still too large. A deleted
    // actor's profile is left to the clearing above.
    // Stored identifiers stay as they are.
    $max = bms_activitypub_remote_actor_profile_max_bytes();
    $rowBytes = implode(' + ', array_map(static fn(string $column): string => 'COALESCE(OCTET_LENGTH(a.' . $column . '), 0)', bms_activitypub_remote_actor_row_columns()));
    $trim = $pdo->query('SELECT a.id FROM ' . $actors . " a WHERE a.lifecycle_state <> 'deleted' AND (a.document_json LIKE '%\"inbox\"%' OR " . $rowBytes . ' + OCTET_LENGTH(a.document_json) > ' . $max . ') ORDER BY a.id ASC LIMIT ' . $limit);
    $trimIds = array_map('intval', $trim ? ($trim->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
    $after = max(0, (int)bms_setting('activitypub_remote_actors_trimmed_through', '0'));
    $batch = $pdo->prepare('SELECT id FROM ' . $actors . ' WHERE id > :after ORDER BY id ASC LIMIT ' . $limit);
    $batch->execute(['after' => $after]);
    $batchIds = array_map('intval', $batch->fetchAll(PDO::FETCH_COLUMN) ?: []);
    $trimmed = 0;
    $read = $pdo->prepare('SELECT * FROM ' . $actors . ' WHERE id = :id');
    // A row changed since it was read, such as one fetched again, is left
    // as it is.
    $write = $pdo->prepare('UPDATE ' . $actors . ' SET document_json = :profile, public_key_pem = :pem, preferred_username = :username, display_name = :name, expires_at = IF(:expire = 1, UTC_TIMESTAMP(), expires_at), updated_at = UTC_TIMESTAMP()'
        . ' WHERE id = :id AND SHA2(document_json, 256) = :stored_profile AND CAST(public_key_pem AS BINARY) = CAST(:stored_pem AS BINARY)'
        . ' AND CAST(preferred_username AS BINARY) = CAST(:stored_username AS BINARY) AND CAST(display_name AS BINARY) = CAST(:stored_name AS BINARY)');
    foreach (array_values(array_unique(array_merge($trimIds, $batchIds))) as $id) {
        $read->execute(['id' => $id]);
        $row = $read->fetch();
        if (!is_array($row)) {
            continue;
        }
        $stored = ['profile' => (string)$row['document_json'], 'pem' => (string)$row['public_key_pem'], 'username' => (string)$row['preferred_username'], 'name' => (string)$row['display_name']];
        $kept = [
            'profile' => $stored['profile'],
            'pem' => bms_activitypub_exported_public_key($stored['pem']),
            'username' => bms_activitypub_remote_actor_name($stored['username'], 'preferred_username'),
            'name' => bms_activitypub_remote_actor_name($stored['name'], 'display_name'),
        ];
        $columns = bms_activitypub_remote_actor_row_bytes(['public_key_pem' => $kept['pem'], 'preferred_username' => $kept['username'], 'display_name' => $kept['name']] + $row);
        $expire = 0;
        // A deleted actor is never fetched again: only its key and names
        // are brought to the rules.
        $deleted = (string)$row['lifecycle_state'] === 'deleted';
        if (!$deleted && $columns > $max) {
            $kept['profile'] = '{}';
            $kept['pem'] = '';
            $expire = 1;
        } elseif (!$deleted && (in_array($id, $trimIds, true) || strlen($kept['profile']) + $columns > $max)) {
            // A stored profile is its own profile.
            $document = json_decode($stored['profile'], true, bms_activitypub_json_max_depth());
            try {
                $kept['profile'] = bms_activitypub_remote_actor_profile_json(bms_activitypub_remote_actor_profile(is_array($document) && !array_is_list($document) ? $document : []), $columns);
            } catch (BmsActivityPubSecurityException $e) {
                $kept['profile'] = '{}';
            }
        }
        if ($kept === $stored) {
            continue;
        }
        $write->execute([
            'profile' => $kept['profile'], 'pem' => $kept['pem'], 'username' => $kept['username'], 'name' => $kept['name'], 'expire' => $expire, 'id' => $id,
            'stored_profile' => hash('sha256', $stored['profile']), 'stored_pem' => $stored['pem'], 'stored_username' => $stored['username'], 'stored_name' => $stored['name'],
        ]);
        $trimmed += $write->rowCount();
    }
    if ($batchIds !== []) {
        bms_set_setting('activitypub_remote_actors_trimmed_through', (string)max($batchIds));
    }

    // Actors nothing refers to, 30 days after their last fetch. The DELETE
    // makes the same checks again on the current rows, so a reference
    // written between the two statements keeps the actor. A delivery that
    // names an actor keeps it too; those are passed over, a page at a time.
    $eligible = "a.lifecycle_state <> 'deleted' AND a.fetched_at < UTC_TIMESTAMP() - INTERVAL " . bms_activitypub_remote_actor_retention_days() . ' DAY'
        . ' AND NOT EXISTS (' . implode(') AND NOT EXISTS (', bms_activitypub_remote_actor_references()) . ')';
    $ids = [];
    $after = 0;
    for ($page = 0; $page < 5 && count($ids) < $limit; $page++) {
        $candidates = $pdo->query('SELECT a.id FROM ' . $actors . ' a WHERE a.id > ' . $after . ' AND ' . $eligible . ' ORDER BY a.id ASC LIMIT ' . $limit);
        $found = array_map('intval', $candidates ? ($candidates->fetchAll(PDO::FETCH_COLUMN) ?: []) : []);
        if ($found === []) {
            break;
        }
        $after = max($found);
        $named = bms_activitypub_actor_ids_with_deliveries($found);
        foreach ($found as $id) {
            if (!isset($named[$id]) && count($ids) < $limit) {
                $ids[] = $id;
            }
        }
    }
    $removed = 0;
    if ($ids !== []) {
        $delete = $pdo->prepare('DELETE a FROM ' . $actors . ' a WHERE a.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND ' . $eligible);
        $delete->execute($ids);
        $removed = $delete->rowCount();
    }
    return ['profiles_cleared' => $cleared, 'profiles_trimmed' => $trimmed, 'actors_removed' => $removed];
}

/** The scheduled task's message for bms_activitypub_tidy_remote_actors()'s result. */
function bms_activitypub_tidy_remote_actors_message(array $result): string
{
    $parts = [];
    $removed = (int)($result['actors_removed'] ?? 0);
    if ($removed > 0) {
        $parts[] = 'Removed ' . $removed . ' remote actor' . ($removed === 1 ? '' : 's') . ' nothing refers to, ' . bms_activitypub_remote_actor_retention_days() . ' days after ' . ($removed === 1 ? 'its' : 'their') . ' last fetch.';
    }
    $trimmed = (int)($result['profiles_trimmed'] ?? 0) + (int)($result['profiles_cleared'] ?? 0);
    if ($trimmed > 0) {
        $parts[] = 'Trimmed ' . $trimmed . ' stored remote profile' . ($trimmed === 1 ? '' : 's') . '.';
    }
    return $parts !== [] ? implode(' ', $parts) : 'No remote actors needed removing or trimming.';
}

function bms_activitypub_process_follow(array $activity, array $remoteActor, int $receiptId): string
{
    if (!hash_equals(bms_activitypub_actor_url(), bms_activitypub_target_object_id($activity['object'] ?? null))) {
        throw new BmsActivityPubSecurityException('The Follow does not target this actor.', 400);
    }
    $follower = bms_activitypub_upsert_follower($activity, $remoteActor, $receiptId);
    if ((string)$follower['state'] === 'accepted') {
        bms_activitypub_queue_follow_response($follower, 'accepted');
        return 'follow_accepted';
    }
    return 'follow_pending';
}

function bms_activitypub_process_undo(array $activity): string
{
    $interactionResult = bms_activitypub_process_interaction_undo($activity);
    if (is_string($interactionResult)) {
        return $interactionResult;
    }
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $object = $activity['object'] ?? null;
    $followUri = bms_activitypub_target_object_id($object);
    if ($followUri === '') {
        throw new BmsActivityPubSecurityException('The Undo object is invalid.', 400);
    }
    $objectType = is_array($object) ? bms_activitypub_text_field($object, 'type') : '';
    if (in_array($objectType, ['Like', 'Announce'], true)) {
        return 'undo_unmatched';
    }
    if (is_array($object) && strcasecmp($objectType, 'Follow') !== 0) {
        throw new BmsActivityPubSecurityException('Only Undo of Follow is supported.', 400);
    }
    if (is_array($object) && !hash_equals($actorUri, bms_activitypub_actor_reference($object['actor'] ?? null))) {
        throw new BmsActivityPubSecurityException('The Undo actor does not own the Follow.', 400);
    }
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_followers') . " SET state = 'removed', moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE " . BMS_ACTIVITYPUB_EXACT_ACTOR . " AND follow_activity_uri = :follow_activity_uri AND state IN ('pending', 'accepted', 'rejected')");
    $stmt->execute(bms_activitypub_exact_actor($actorUri) + ['follow_activity_uri' => $followUri]);
    return $stmt->rowCount() > 0 ? 'follow_undone' : 'undo_unmatched';
}

function bms_activitypub_process_follow_response(array $activity, string $type): string
{
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    $followUri = bms_activitypub_target_object_id($activity['object'] ?? null);
    if ($followUri === '') {
        throw new BmsActivityPubSecurityException('The response object is invalid.', 400);
    }
    $state = $type === 'Accept' ? 'accepted' : 'rejected';
    $responseUri = bms_activitypub_identifier_uri((string)($activity['id'] ?? ''), true);
    $stmt = bms_db()->prepare('SELECT f.id, f.state, f.actor_uri FROM ' . bms_table('activitypub_following') . ' f INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = f.remote_actor_id WHERE f.follow_activity_uri = :follow_activity_uri AND a.actor_uri = :actor_uri LIMIT 1 FOR UPDATE');
    $stmt->execute(['follow_activity_uri' => $followUri, 'actor_uri' => $actorUri]);
    $following = $stmt->fetch();
    if (!is_array($following) || !hash_equals((string)$following['actor_uri'], $actorUri)) {
        return 'response_unmatched';
    }
    // An Accept answers a follow that waits for one, never one the owner ended
    // or blocked since. A Reject also ends one that was accepted.
    if (!in_array((string)$following['state'], $type === 'Accept' ? ['pending'] : ['pending', 'accepted'], true)) {
        return 'response_inactive';
    }
    $followingId = (int)$following['id'];
    $update = bms_db()->prepare('UPDATE ' . bms_table('activitypub_following') . ' SET state = :state, response_activity_uri = :response_activity_uri, state_changed_at = UTC_TIMESTAMP(), last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id');
    $update->execute(['state' => $state, 'response_activity_uri' => $responseUri, 'id' => $followingId]);
    $log = bms_db()->prepare('UPDATE ' . bms_table('activitypub_follow_log') . ' SET state = :state, response_activity_uri = :response_activity_uri, updated_at = UTC_TIMESTAMP() WHERE following_id = :following_id AND activity_uri = :follow_activity_uri AND activity_type = \'Follow\'');
    $log->execute(['state' => $state, 'response_activity_uri' => $responseUri, 'following_id' => $followingId, 'follow_activity_uri' => $followUri]);
    return 'following_' . $state;
}

function bms_activitypub_process_create_or_cache(array $activity, array $remoteActor, int $receiptId): string
{
    $note = $activity['object'] ?? null;
    if (!is_array($note) || array_is_list($note)) {
        return bms_activitypub_process_reply_create($activity, $remoteActor, $receiptId);
    }
    $inReplyTo = bms_activitypub_note_in_reply_to($note);
    if ($inReplyTo !== '') {
        $result = bms_activitypub_process_reply_create($activity, $remoteActor, $receiptId);
        if ($result !== 'reply_unknown_target') {
            return $result;
        }
        if (str_starts_with($inReplyTo, bms_activitypub_absolute_url('/activitypub/objects/'))) {
            return $result;
        }
    }
    return bms_activitypub_process_followed_note_create($activity, $remoteActor);
}

function bms_activitypub_process_update_or_cache(array $activity, array $remoteActor, int $receiptId): string
{
    $objectUri = bms_activitypub_target_object_id($activity['object'] ?? null);
    if ($objectUri !== '' && is_array(bms_activitypub_remote_reply_by_uri($objectUri, true))) {
        return bms_activitypub_process_reply_update($activity, $receiptId);
    }
    return bms_activitypub_process_followed_note_update($activity, $remoteActor);
}

function bms_activitypub_process_delete_or_cache(array $activity, array $remoteActor, int $receiptId): string
{
    $objectUri = bms_activitypub_target_object_id($activity['object'] ?? null);
    if ($objectUri !== '' && hash_equals((string)$remoteActor['actor_uri'], $objectUri)) {
        bms_activitypub_mark_remote_actor_deleted((string)$remoteActor['actor_uri'], 'Authenticated remote Actor Delete received.');
        return 'remote_actor_deleted';
    }
    if ($objectUri !== '' && is_array(bms_activitypub_remote_reply_by_uri($objectUri, true))) {
        return bms_activitypub_process_reply_delete($activity, $receiptId);
    }
    return bms_activitypub_process_followed_note_delete($activity, $remoteActor);
}

function bms_activitypub_process_verified_activity(array $activity, array $remoteActor, int $receiptId): string
{
    $type = trim((string)($activity['type'] ?? ''));
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    if (in_array($type, ['Follow', 'Create', 'Update', 'Like', 'Announce'], true) && bms_activitypub_actor_is_blocked($actorUri)) {
        return 'blocked_actor';
    }
    return match ($type) {
        'Follow' => bms_activitypub_process_follow($activity, $remoteActor, $receiptId),
        'Undo' => bms_activitypub_process_undo($activity),
        'Accept', 'Reject' => bms_activitypub_process_follow_response($activity, $type),
        'Create' => bms_activitypub_process_create_or_cache($activity, $remoteActor, $receiptId),
        'Update' => bms_activitypub_process_update_or_cache($activity, $remoteActor, $receiptId),
        'Delete' => bms_activitypub_process_delete_or_cache($activity, $remoteActor, $receiptId),
        'Like', 'Announce' => bms_activitypub_process_remote_interaction($activity, $remoteActor, $receiptId, $type),
        default => 'unsupported_activity',
    };
}

function bms_activitypub_receive_inbox(array $request, ?callable $fetcher = null, ?callable $resolver = null, int $now = 0): array
{
    if (!bms_activitypub_enabled()) {
        throw new BmsActivityPubSecurityException('Not found.', 404);
    }
    if (!bms_activitypub_accepts_inbox()) {
        throw new BmsActivityPubSecurityException('Federation is temporarily paused.', 503);
    }
    $headers = bms_activitypub_normalize_request_headers(is_array($request['headers'] ?? null) ? $request['headers'] : []);
    if (!bms_activitypub_inbox_content_type_is_supported((string)($headers['content-type'] ?? ''))) {
        throw new BmsActivityPubSecurityException('The inbox requires ActivityPub JSON.', 415);
    }
    if (isset($headers['content-length']) && preg_match('/^[0-9]+$/', (string)$headers['content-length']) !== 1) {
        throw new BmsActivityPubSecurityException('The inbox Content-Length is invalid.', 400);
    }
    $contentLength = isset($headers['content-length']) ? (int)$headers['content-length'] : null;
    $body = bms_activitypub_inbox_read_body((string)($request['body'] ?? ''), $contentLength);
    if ($contentLength !== null && $contentLength !== strlen($body)) {
        throw new BmsActivityPubSecurityException('The inbox Content-Length does not match the request body.', 400);
    }
    $activity = bms_activitypub_decode_json_document($body, bms_activitypub_inbox_max_bytes());
    if (!is_string($activity['id'] ?? null) || !is_string($activity['type'] ?? null)) {
        throw new BmsActivityPubSecurityException('The activity identity or type is invalid.', 400);
    }
    bms_activitypub_identifier_uri((string)$activity['id'], true);
    $type = trim((string)$activity['type']);
    if ($type === '' || strlen($type) > 40) {
        throw new BmsActivityPubSecurityException('The activity type is invalid.', 400);
    }
    $actorUri = bms_activitypub_actor_reference($activity['actor'] ?? null);
    // An activity's id is on its actor's own host, so no actor can take the
    // id of another site's activity.
    if (!hash_equals(bms_activitypub_actor_domain($actorUri), bms_activitypub_actor_domain((string)$activity['id']))) {
        throw new BmsActivityPubSecurityException('The activity id is not on the actor\'s host.', 400);
    }
    $hostHeader = strtolower(rtrim(trim((string)($headers['host'] ?? '')), '.'));
    if (!hash_equals(bms_activitypub_account_host(), $hostHeader)) {
        throw new BmsActivityPubSecurityException('The signed Host does not match this site.', 401);
    }

    $request['headers'] = $headers;
    $request['body'] = $body;
    $request['resolver'] = $resolver;
    // Every check that needs neither the network nor the signer's key runs
    // before any remote actor is fetched: the signature fields and covered
    // components, the body digest, and the signature time.
    $prepared = bms_activitypub_prepare_http_signature($request, $now);
    $signatureKeyId = trim((string)$prepared['key_id']);
    // The key id is kept with the activity's receipt, so it is held to 500
    // bytes too, even where a key id an earlier version stored is longer.
    if (strlen($signatureKeyId) > bms_activitypub_identifier_max_bytes()) {
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is invalid.', 400);
    }
    // A big server tells every site about each account it deletes. For one
    // this site doesn't know there is nothing to do, and nothing to look up.
    if ($type === 'Delete' && hash_equals($actorUri, bms_activitypub_target_object_id($activity['object'] ?? null)) && !bms_activitypub_remote_actor_is_known($actorUri)) {
        return ['status' => 'ignored', 'result_code' => 'unknown_actor_deleted', 'receipt_id' => 0];
    }

    // The network's places under its inbound limits, per ten minutes and
    // per day, are taken first, so a network past either gets 429 before
    // any actor is fetched or stored. Every place taken is given back when
    // no new receipt is stored. So is the network's place under its limit
    // on new replies, for a Create that would add one: given back when no
    // reply is added. And so are the places under the limits on new notes
    // from accounts the owner follows, the account's and the network's, for
    // a Create that would cache one: given back when no note is cached.
    $clientAddress = (string)($request['remote_address'] ?? bms_client_address());
    $activityHits = [bms_activitypub_enforce_inbound_network_limit($clientAddress)];
    $replyPlaces = [];
    $notePlaces = [];
    try {
        $activityHits[] = bms_activitypub_take_inbound_network_day_place($clientAddress);
        $replyPlaces = bms_activitypub_activity_adds_reply($activity) ? [bms_activitypub_take_new_reply_place($clientAddress)] : [];
        $notePlaces = $replyPlaces === [] && bms_activitypub_activity_adds_followed_note($activity)
            ? bms_activitypub_take_new_followed_note_places($actorUri, $clientAddress) : [];
    } catch (Throwable $e) {
        array_map('bms_throttle_release_quietly', array_merge($activityHits, $replyPlaces));
        throw $e;
    }
    // Discovery is bounded and SSRF-safe, and every fetch passes the
    // pre-authentication lookup limits first, and the limit on new actors
    // when the site has no row for the actor. New documents are not cached
    // until their key has successfully authenticated the activity.
    $discovery = ['client_address' => $clientAddress, 'reservations' => [], 'new_actor_places' => []];
    try {
        $remoteActor = bms_activitypub_inbox_remote_actor($actorUri, false, $discovery, $fetcher, $resolver);
        $remoteActorWasCached = isset($remoteActor['id']);
        if (!hash_equals($actorUri, (string)$remoteActor['key_owner_uri'])) {
            throw new BmsActivityPubSecurityException('The signing key does not belong to the activity actor.', 401);
        }
        if (!hash_equals((string)$remoteActor['public_key_id'], $signatureKeyId) && $remoteActorWasCached) {
            // A changed key ID can be legitimate rotation. Refresh exactly once,
            // then apply the same exact actor and key-owner validation.
            $remoteActor = bms_activitypub_inbox_remote_actor($actorUri, true, $discovery, $fetcher, $resolver);
            $remoteActorWasCached = false;
        }
        if (!hash_equals((string)$remoteActor['public_key_id'], $signatureKeyId)
            || !hash_equals($actorUri, (string)$remoteActor['key_owner_uri'])) {
            throw new BmsActivityPubSecurityException('The signing key does not belong to the activity actor.', 401);
        }
        try {
            $verification = bms_activitypub_verify_prepared_http_signature($prepared, (string)$remoteActor['public_key_pem']);
        } catch (BmsActivityPubSecurityException $e) {
            // One bounded refresh handles legitimate rotation of the key material
            // at a stable key ID. Parse, coverage, date, and digest failures never
            // cause a refresh fetch, whatever the sender sends.
            if ($e->securityReason() !== 'signature_mismatch' || !$remoteActorWasCached) {
                throw $e;
            }
            $remoteActor = bms_activitypub_inbox_remote_actor($actorUri, true, $discovery, $fetcher, $resolver);
            $remoteActorWasCached = false;
            if (!hash_equals((string)$remoteActor['public_key_id'], $signatureKeyId)
                || !hash_equals($actorUri, (string)$remoteActor['key_owner_uri'])) {
                throw new BmsActivityPubSecurityException('The refreshed signing key does not belong to the activity actor.', 401);
            }
            $verification = bms_activitypub_verify_prepared_http_signature($prepared, (string)$remoteActor['public_key_pem']);
        }
        bms_activitypub_settle_actor_discovery($discovery['reservations']);
        if (!$remoteActorWasCached) {
            $remoteActor = bms_activitypub_store_remote_actor($remoteActor);
        }
        // A new actor is stored now: its place stays taken.
        $discovery['new_actor_places'] = [];
        // The activity's places under the inbound limit per actor, and for
        // the six interaction types per actor and type: given back below,
        // with the network's, when no new receipt is stored for it.
        $activityHits[] = bms_activitypub_enforce_inbound_actor_limit((string)$remoteActor['actor_uri']);
        $activityHits[] = bms_activitypub_enforce_stage5_rate_limit((string)$remoteActor['actor_uri'], $type);
    } catch (Throwable $e) {
        array_map('bms_throttle_release_quietly', array_merge($activityHits, $replyPlaces, $notePlaces, $discovery['new_actor_places']));
        throw $e;
    }

    $pdo = bms_db();
    try {
        // A reply to a reply stored while this request was under way took
        // no place above, and nor did a note from an account whose
        // acceptance of the owner's follow was stored meanwhile. Its
        // transaction is rolled back, it takes its places, outside any
        // transaction, and it is stored again; past a limit, nothing is
        // stored. Each kind of place is taken here at most once.
        while (true) {
            $pdo->beginTransaction();
            if (!bms_activitypub_insert_replay_fingerprint($verification)) {
                throw new BmsActivityPubSecurityException('The signed request has already been used.', 409);
            }
            $insert = bms_activitypub_insert_receipt($activity, $verification, $body);
            if (!empty($insert['duplicate'])) {
                $pdo->commit();
                array_map('bms_throttle_release_quietly', array_merge($activityHits, $replyPlaces, $notePlaces));
                return ['status' => 'duplicate', 'result_code' => 'duplicate_activity', 'receipt_id' => (int)$insert['receipt']['id']];
            }
            $receiptId = (int)$insert['receipt']['id'];
            $resultCode = bms_activitypub_process_verified_activity($activity, $remoteActor, $receiptId);
            if ($replyPlaces === [] && bms_activitypub_result_adds_reply($resultCode)) {
                $pdo->rollBack();
                $replyPlaces = [bms_activitypub_take_new_reply_place($clientAddress)];
                continue;
            }
            if ($notePlaces === [] && bms_activitypub_result_adds_followed_note($resultCode)) {
                $pdo->rollBack();
                $notePlaces = bms_activitypub_take_new_followed_note_places((string)$remoteActor['actor_uri'], $clientAddress);
                continue;
            }
            bms_activitypub_settle_receipt_json($receiptId, $type, $resultCode);
            $receiptStatus = bms_activitypub_result_is_ignored($resultCode) ? 'ignored' : 'processed';
            bms_activitypub_finish_receipt($receiptId, $receiptStatus, $resultCode);
            $pdo->commit();
            if (!bms_activitypub_result_adds_reply($resultCode)) {
                array_map('bms_throttle_release_quietly', $replyPlaces);
            }
            if (!bms_activitypub_result_adds_followed_note($resultCode)) {
                array_map('bms_throttle_release_quietly', $notePlaces);
            }
            return ['status' => $receiptStatus, 'result_code' => $resultCode, 'receipt_id' => $receiptId];
        }
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        array_map('bms_throttle_release_quietly', array_merge($activityHits, $replyPlaces, $notePlaces));
        throw $e;
    }
}

/** Followers for Admin, those that wait for approval first, then the ones that changed last. */
function bms_activitypub_follower_rows(string $state = '', int $limit = 100, int $offset = 0): array
{
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $where = $state !== '' ? ' WHERE f.state = :state' : '';
    $stmt = bms_db()->prepare('SELECT f.*, a.preferred_username, a.display_name, a.inbox_url, a.shared_inbox_url FROM ' . bms_table('activitypub_followers') . ' f INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = f.remote_actor_id' . $where . " ORDER BY f.state = 'pending' DESC, f.updated_at DESC, f.id DESC LIMIT " . $limit . ' OFFSET ' . $offset);
    $stmt->execute($state !== '' ? ['state' => $state] : []);
    return $stmt->fetchAll() ?: [];
}

function bms_activitypub_collection_actor_uris(string $relationship): array
{
    $table = $relationship === 'following' ? 'activitypub_following' : 'activitypub_followers';
    $stmt = bms_db()->query('SELECT actor_uri FROM ' . bms_table($table) . " WHERE state = 'accepted' ORDER BY actor_uri ASC");
    return $stmt ? array_values(array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: [])) : [];
}

/**
 * The owner's decision about a follower. It is stored first, and the
 * follower's server is told once it can be reached, at the address the site
 * has. Block is the same block as everywhere (bms_activitypub_block_actor()),
 * and only Unblock lifts it.
 */
function bms_activitypub_moderate_follower(int $followerId, string $action): array
{
    $action = strtolower(trim($action));
    $state = match ($action) {
        'approve' => 'accepted',
        'reject' => 'rejected',
        'block' => 'blocked',
        'remove' => 'removed',
        default => throw new InvalidArgumentException('Unsupported follower moderation action.'),
    };
    return bms_activitypub_transaction(static function () use ($followerId, $state): array {
        $pdo = bms_db();
        $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_followers') . ' WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $followerId]);
        $follower = $stmt->fetch();
        if (!is_array($follower)) {
            throw new RuntimeException('The follower relationship was not found.');
        }
        if ($state === 'blocked') {
            bms_activitypub_block_actor((string)$follower['actor_uri'], 'Blocked from the followers list.');
            return ['state' => $state, 'delivery_id' => null];
        }
        if (bms_activitypub_actor_is_blocked((string)$follower['actor_uri'])) {
            throw new RuntimeException('This profile is blocked. Lift the block under Blocks first.');
        }
        $before = (string)$follower['state'];
        $update = $pdo->prepare('UPDATE ' . bms_table('activitypub_followers') . ' SET state = :state, moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id');
        $update->execute(['state' => $state, 'id' => $followerId]);
        $follower['state'] = $state;
        $deliveryId = null;
        if ($state === 'accepted') {
            $deliveryId = bms_activitypub_queue_follow_response($follower, 'accepted');
        } elseif ($state === 'rejected' || in_array($before, ['pending', 'accepted'], true)) {
            $deliveryId = bms_activitypub_tell_follower($follower);
        }
        return ['state' => $state, 'delivery_id' => $deliveryId];
    });
}

function bms_activitypub_deliver_response_row(array $delivery, ?callable $transport = null, ?callable $resolver = null): array
{
    if ((string)($delivery['delivery_type'] ?? '') !== 'follower_response' || $delivery['event_id'] !== null) {
        throw new RuntimeException('The delivery is not an isolated follower response.');
    }
    $payload = (string)($delivery['payload_json'] ?? '');
    $document = bms_activitypub_decode_json_document($payload, bms_activitypub_inbox_max_bytes());
    if (!in_array((string)($document['type'] ?? ''), ['Accept', 'Reject'], true)) {
        throw new RuntimeException('Only Accept and Reject responses are eligible for Stage 3 delivery.');
    }
    $key = bms_activitypub_active_signing_key(true);
    if (!is_array($key)) {
        throw new RuntimeException('No active ActivityPub signing key is available.');
    }
    $url = (string)$delivery['inbox_url'];
    $headers = bms_activitypub_sign_outbound_request('POST', $url, $payload, $key);
    return bms_activitypub_http_request($url, [
        'method' => 'POST',
        'body' => $payload,
        'headers' => $headers,
        'max_bytes' => 262144,
        'max_redirects' => 0,
    ], $transport, $resolver);
}

function bms_activitypub_run_response_deliveries(int $limit = 20, ?callable $transport = null, ?callable $resolver = null, ?callable $fetcher = null, ?BmsActivityPubDeliveryRun $run = null, float $seconds = BmsActivityPubDeliveryRun::SECONDS): array
{
    if (!bms_activitypub_runs_deliveries()) {
        return ['ok' => true, 'count' => 0, 'message' => 'ActivityPub response delivery is paused or suspended.'];
    }
    try {
        if (!is_array(bms_activitypub_active_signing_key(false))) {
            return ['ok' => false, 'count' => 0, 'message' => 'ActivityPub follower responses are waiting for an active signing key.'];
        }
    } catch (Throwable $e) {
        error_log('Bonumark Stream ActivityPub signing identity unavailable: ' . $e->getMessage());
        return ['ok' => false, 'count' => 0, 'message' => 'ActivityPub follower responses are waiting for a usable signing key.'];
    }
    $delivered = bms_activitypub_run_deliveries('follower_response', $limit, $run ?? new BmsActivityPubDeliveryRun(),
        static function (array $row) use ($transport, $resolver): array {
            $outdated = bms_activitypub_outdated_reason($row);
            if ($outdated !== '') {
                bms_activitypub_supersede_delivery($row, $outdated);
                return ['superseded' => $outdated];
            }
            return bms_activitypub_deliver_response_row($row, $transport, $resolver);
        },
        static fn(array $row) => null, $fetcher, $resolver, $seconds);
    bms_db()->exec('DELETE FROM ' . bms_table('activitypub_signature_replays') . ' WHERE expires_at < UTC_TIMESTAMP()');
    return ['ok' => true, 'count' => $delivered, 'message' => $delivered > 0 ? 'Delivered ' . $delivered . ' follower response' . ($delivered === 1 ? '' : 's') . '.' : 'No follower responses were delivered.'];
}
