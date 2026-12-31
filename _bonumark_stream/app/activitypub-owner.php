<?php

require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activitypub-security.php';
require_once __DIR__ . '/activitypub-serialization.php';
require_once __DIR__ . '/activitypub-interactions.php';
require_once __DIR__ . '/activitypub-delivery.php';

function bms_activitypub_owner_activity_url(string $kind, ?string $baseUrl = null): string
{
    $kind = preg_replace('/[^a-z0-9-]/', '', strtolower($kind)) ?: 'activity';
    return bms_activitypub_absolute_url('/activitypub/activities/owner/' . $kind . '/' . bin2hex(random_bytes(16)), $baseUrl);
}

function bms_activitypub_owner_action_document(string $type, string $activityUri, string $actorUri, string $targetUri, array|string|null $objectActivity = null, bool $public = false): array
{
    $type = trim($type);
    if (!in_array($type, ['Follow', 'Undo', 'Like', 'Announce'], true)) {
        throw new InvalidArgumentException('Unsupported owner ActivityPub action.');
    }
    $object = $targetUri;
    if ($type === 'Undo') {
        if (!is_array($objectActivity) || array_is_list($objectActivity)) {
            throw new InvalidArgumentException('Owner Undo activities must embed the original activity.');
        }
        $object = $objectActivity;
    }
    $document = [
        '@context' => bms_activitypub_context(),
        'id' => $activityUri,
        'type' => $type,
        'actor' => bms_activitypub_actor_url(),
        'object' => $object,
    ];
    if ($public) {
        $document['to'] = ['https://www.w3.org/ns/activitystreams#Public'];
        $document['cc'] = [bms_activitypub_followers_url(), $actorUri];
    } else {
        $document['to'] = [$actorUri];
    }
    return $document;
}

function bms_activitypub_actor_delete_document(string $activityUri, ?string $baseUrl = null): array
{
    $actorUri = bms_activitypub_actor_url($baseUrl);
    return [
        '@context' => bms_activitypub_context(),
        'id' => $activityUri,
        'type' => 'Delete',
        'actor' => $actorUri,
        'object' => $actorUri,
        'to' => ['https://www.w3.org/ns/activitystreams#Public'],
        'cc' => [bms_activitypub_followers_url($baseUrl)],
    ];
}

/**
 * Queue an activity about the owner's own account for $targets, the
 * followers' inboxes: its end, as actor_delete, or a change of it, as
 * owner_activity. Returns how many deliveries were queued.
 */
function bms_activitypub_queue_actor_activity(string $deliveryType, array $document, array $targets): int
{
    $activityUri = bms_activitypub_identifier_uri((string)($document['id'] ?? ''), true);
    $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($payload) || strlen($payload) > bms_activitypub_publication_payload_max_bytes()) {
        throw new RuntimeException('The activity about the owner\'s account could not be encoded safely.');
    }
    $count = 0;
    foreach ($targets as $target) {
        $inboxUrl = trim((string)($target['inbox_url'] ?? ''));
        if (!bms_activitypub_delivery_url_is_structurally_safe($inboxUrl)) {
            continue;
        }
        $actorIds = array_values(array_unique(array_filter(array_map('intval', (array)($target['actor_ids'] ?? [])))));
        sort($actorIds, SORT_NUMERIC);
        $actorJson = json_encode($actorIds, JSON_UNESCAPED_SLASHES);
        $dedupeKey = hash('sha256', $deliveryType . "\n" . $activityUri . "\n" . $inboxUrl);
        $stmt = bms_db()->prepare("INSERT IGNORE INTO " . bms_table('activitypub_deliveries') . " (delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, signature_mode, status, attempt_count, available_at, last_attempt_at, delivered_at, http_status, last_error, created_at, updated_at) VALUES (:delivery_type, NULL, NULL, :object_uri, :activity_uri, :payload_json, :dedupe_key, :inbox_url, :actor_ids, :signature_mode, 'pending', 0, UTC_TIMESTAMP(), NULL, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $stmt->execute([
            'delivery_type' => $deliveryType, 'object_uri' => bms_activitypub_actor_url(), 'activity_uri' => $activityUri,
            'payload_json' => $payload, 'dedupe_key' => $dedupeKey, 'inbox_url' => $inboxUrl,
            'actor_ids' => is_string($actorJson) ? $actorJson : '[]',
            'signature_mode' => !empty($target['rfc9421']) ? 'rfc9421' : 'legacy',
        ]);
        $count += $stmt->rowCount() > 0 ? 1 : 0;
    }
    return $count;
}

/**
 * The owner's account as other servers get it at its address, or null when it
 * can't be told here just now: the Profile is private or can't be read, or
 * its pictures can't, as in a cron run by an account that may not.
 */
function bms_activitypub_current_actor_document(): ?array
{
    require_once __DIR__ . '/profiles.php';
    $owner = bms_activitypub_public_owner_user();
    if (!is_array($owner)) {
        return null;
    }
    $identity = bms_stored_profile_identity((int)$owner['id'], $owner);
    $document = bms_activitypub_actor_document($owner, $identity, bms_activitypub_active_signing_key(false), trim((string)bms_setting_or_config('base_url')));
    foreach (['icon' => $owner['avatar_path'] ?? '', 'image' => $identity['cover_image_path'] ?? ''] as $field => $stored) {
        if (trim((string)$stored) !== '' && !isset($document[$field])) {
            return null;
        }
    }
    return $document;
}

/** Why an Update of the owner's account is not sent any more, as Admin's list of deliveries says it. */
const BMS_ACTIVITYPUB_PROFILE_PRIVATE = 'Not sent: your profile is private.';

/**
 * End each Update of the owner's account that isn't sent yet when the Profile
 * is private, and return whether it is. That is asked of the account itself:
 * bms_activitypub_current_actor_document() has nothing for other reasons too,
 * and those end nothing. Some followers may have got the change and others
 * not, so what they were told counts as unknown from then on: once the Profile
 * is public again, all of them get one Update of it as it is by then.
 */
function bms_activitypub_end_updates_of_private_profile(): bool
{
    $shown = bms_db()->query('SELECT MAX(profile_visibility <> \'private\') FROM ' . bms_table('users') . " WHERE role = 'admin' AND status = 'active'")->fetchColumn();
    if ($shown === null || $shown === false || (int)$shown === 1) {
        return false;
    }
    bms_activitypub_transaction(static function (): void {
        $actorUri = bms_activitypub_actor_url();
        $end = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET status = 'superseded', last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE delivery_type = 'owner_activity' AND object_uri = :actor_uri AND status IN ('pending', 'retry', 'processing', 'dead') AND activity_uri LIKE :updates");
        $end->execute(['reason' => BMS_ACTIVITYPUB_PROFILE_PRIVATE, 'actor_uri' => $actorUri, 'updates' => addcslashes($actorUri, '\\%_') . '#updates/%']);
        if ($end->rowCount() > 0) {
            bms_set_setting('activitypub_actor_told', (string)json_encode(['actor' => $actorUri, 'hash' => ''], JSON_UNESCAPED_SLASHES));
        }
    });
    return true;
}

/**
 * The delivery of an Update of the owner's account as it is to be sent now:
 * with the account as its address serves it at this moment, so a later try
 * carries no name, picture or About the owner has changed since. Otherwise
 * what became of it: 'superseded' with the reason while the Profile is
 * private, or 'waits' when the account can't be told here just now
 * (bms_activitypub_current_actor_document()). That try doesn't count, and the
 * next one comes five minutes later.
 */
function bms_activitypub_actor_update_to_send(array $delivery, array $document): array
{
    $current = null;
    try {
        if (bms_activitypub_end_updates_of_private_profile()) {
            return ['superseded' => BMS_ACTIVITYPUB_PROFILE_PRIVATE];
        }
        $current = bms_activitypub_current_actor_document();
    } catch (Throwable $e) {
        bms_log_sanitized_exception('activitypub-delivery', $e, 'the owner\'s profile was not read');
    }
    if ($current === null) {
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET status = 'retry', attempt_count = GREATEST(attempt_count, 1) - 1, available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), last_error = 'Waiting: your profile, or a picture of it, can''t be read just now.', updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'processing'")
            ->execute(['id' => (int)$delivery['id']]);
        return ['waits' => true];
    }
    $payload = json_encode(array_replace($document, ['@context' => $current['@context'], 'object' => array_diff_key($current, ['@context' => true])]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($payload)) {
        throw new RuntimeException('The activity about the owner\'s account could not be encoded safely.');
    }
    return ['payload_json' => $payload] + $delivery;
}

/**
 * Send followers one Update of the owner's account when it isn't what they
 * were last told: a new name, picture or About. A new key alone sends none,
 * since other servers fetch that when they need it. The setting
 * activitypub_actor_told keeps a hash of the rest, with the account's address.
 * The first time it is only remembered, and so it is under a new address.
 * While ActivityPub is paused nothing is compared, so a change waits. An
 * Update that still waits to be sent gives way to a newer one, and ends when
 * the Profile is private (bms_activitypub_end_updates_of_private_profile()).
 */
function bms_activitypub_announce_actor(): array
{
    $nothing = ['ok' => true, 'count' => 0, 'message' => ''];
    if (bms_activitypub_enabled() && bms_activitypub_end_updates_of_private_profile()) {
        return $nothing;
    }
    $document = bms_activitypub_records_publications() ? bms_activitypub_current_actor_document() : null;
    if ($document === null) {
        return $nothing;
    }
    $actorUri = (string)$document['id'];
    $current = ['actor' => $actorUri, 'hash' => hash('sha256', (string)json_encode(array_diff_key($document, ['publicKey' => true, '@context' => true]), JSON_INVALID_UTF8_SUBSTITUTE))];
    $told = json_decode((string)bms_setting('activitypub_actor_told', ''), true);
    if ($told === $current) {
        return $nothing;
    }
    $queued = bms_activitypub_transaction(static function () use ($document, $actorUri, $current, $told): int {
        bms_set_setting('activitypub_actor_told', (string)json_encode($current, JSON_UNESCAPED_SLASHES));
        if (!is_array($told) || ($told['actor'] ?? '') !== $actorUri) {
            return 0;
        }
        bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET status = 'superseded', last_error = 'Not sent: a newer change of your profile replaced it.', updated_at = UTC_TIMESTAMP() WHERE delivery_type = 'owner_activity' AND object_uri = :actor_uri AND status IN ('pending', 'retry', 'dead') AND activity_uri LIKE :updates")
            ->execute(['actor_uri' => $actorUri, 'updates' => addcslashes($actorUri, '\\%_') . '#updates/%']);
        // The id is a part of the account's own address, which serves the
        // account as it is.
        return bms_activitypub_queue_actor_activity('owner_activity', [
            '@context' => $document['@context'],
            'id' => $actorUri . '#updates/' . gmdate('YmdHis') . '-' . bin2hex(random_bytes(4)),
            'type' => 'Update',
            'actor' => $actorUri,
            'to' => ['https://www.w3.org/ns/activitystreams#Public'],
            'cc' => [bms_activitypub_followers_url()],
            'object' => array_diff_key($document, ['@context' => true]),
        ], bms_activitypub_publication_targets());
    });
    return ['ok' => true, 'count' => $queued, 'message' => $queued > 0 ? 'Followers are told of the change of your profile.' : ''];
}

function bms_activitypub_permanently_deactivate(): array
{
    $existing = bms_activitypub_actor_retirement();
    if (is_array($existing)) {
        return ['status' => 'retired', 'activity_uri' => (string)$existing['delete_activity_uri'], 'idempotent' => true];
    }
    if (!bms_activitypub_enabled()) {
        throw new RuntimeException('Only an active, paused, or delivery-suspended federation identity can be permanently deactivated.');
    }
    $health = bms_activitypub_signing_key_health();
    if (empty($health['ok'])) {
        throw new RuntimeException('A usable signing key is required to commit and deliver permanent Actor Delete.');
    }
    $actorUri = bms_activitypub_actor_url();
    $activityUri = bms_activitypub_owner_activity_url('delete-actor');
    $document = bms_activitypub_actor_delete_document($activityUri);
    $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if (!is_string($payload)) {
        throw new RuntimeException('The Actor Delete activity could not be encoded.');
    }
    $targets = bms_activitypub_publication_targets();
    $pdo = bms_db();
    $pdo->beginTransaction();
    try {
        $insert = $pdo->prepare("INSERT INTO " . bms_table('activitypub_local_actor_lifecycle') . " (actor_uri, lifecycle_state, delete_activity_uri, delete_payload_json, retired_at, delivery_completed_at, created_at, updated_at) VALUES (:actor_uri, 'retired', :activity_uri, :payload_json, UTC_TIMESTAMP(), NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $insert->execute(['actor_uri' => $actorUri, 'activity_uri' => $activityUri, 'payload_json' => $payload]);
        bms_activitypub_queue_actor_activity('actor_delete', $document, $targets);
        $cancel = $pdo->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'cancelled', last_error = 'Cancelled by permanent local actor retirement.', updated_at = UTC_TIMESTAMP() WHERE status IN ('pending', 'retry', 'processing') AND activity_uri <> :activity_uri");
        $cancel->execute(['activity_uri' => $activityUri]);
        $pdo->exec("UPDATE " . bms_table('activitypub_followers') . " SET state = 'removed', moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE state <> 'removed'");
        $pdo->exec("UPDATE " . bms_table('activitypub_following') . " SET state = 'removed', state_changed_at = UTC_TIMESTAMP(), removed_at = COALESCE(removed_at, UTC_TIMESTAMP()), last_error = 'Local actor permanently retired.', updated_at = UTC_TIMESTAMP() WHERE state <> 'removed'");
        $pdo->exec("UPDATE " . bms_table('activitypub_owner_interactions') . " SET state = 'retired', last_error = 'Local actor permanently retired.', updated_at = UTC_TIMESTAMP() WHERE state IN ('active', 'queued')");
        bms_set_setting('activitypub_enabled', '0');
        bms_set_setting('activitypub_paused', '0');
        bms_set_setting('activitypub_delivery_suspended', '0');
        bms_set_setting('activitypub_deactivated', '1');
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $raced = bms_activitypub_actor_retirement();
        if (is_array($raced)) {
            return ['status' => 'retired', 'activity_uri' => (string)$raced['delete_activity_uri'], 'idempotent' => true];
        }
        throw $e;
    }
    return ['status' => 'retired', 'activity_uri' => $activityUri, 'idempotent' => false];
}

/**
 * Queue one of the owner's actions for the account it is about and, with
 * $fanoutFollowers, for the owner's followers. Left out are the accounts in
 * $except, for an Undo of what they never got. Each delivery keeps what the
 * action is about in object_uri: two actions about the same thing reach a
 * server in the order they were made. Returns the first delivery's id, or 0
 * when there is nobody to tell.
 *
 * @param list<int> $except
 */
function bms_activitypub_queue_owner_action(array $remoteActor, array $document, bool $fanoutFollowers = false, array $except = []): int
{
    $about = is_array($document['object'] ?? null) ? ($document['object']['object'] ?? '') : ($document['object'] ?? '');
    $actorId = (int)($remoteActor['id'] ?? 0);
    $activityUri = bms_activitypub_identifier_uri((string)($document['id'] ?? ''), true);
    $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($actorId < 1 || !is_string($payload) || strlen($payload) > bms_activitypub_publication_payload_max_bytes()) {
        throw new RuntimeException('The owner activity could not be queued safely.');
    }
    $inboxUrl = bms_activitypub_actor_delivery_inbox($remoteActor);
    if (!bms_activitypub_delivery_url_is_structurally_safe($inboxUrl)) {
        throw new BmsActivityPubSecurityException('The owner activity target inbox is invalid.', 400);
    }
    $groups = [
        $inboxUrl => [
            'inbox_url' => $inboxUrl,
            'actor_ids' => [$actorId],
            'rfc9421' => bms_activitypub_actor_advertises_rfc9421($remoteActor),
        ],
    ];
    if ($fanoutFollowers) {
        foreach (bms_activitypub_publication_targets() as $target) {
            $targetUrl = (string)($target['inbox_url'] ?? '');
            if (!bms_activitypub_delivery_url_is_structurally_safe($targetUrl)) {
                continue;
            }
            if (!isset($groups[$targetUrl])) {
                $groups[$targetUrl] = ['inbox_url' => $targetUrl, 'actor_ids' => [], 'rfc9421' => true];
            }
            $groups[$targetUrl]['actor_ids'] = array_merge($groups[$targetUrl]['actor_ids'], (array)($target['actor_ids'] ?? []));
            $groups[$targetUrl]['rfc9421'] = !empty($groups[$targetUrl]['rfc9421']) && !empty($target['rfc9421']);
        }
    }
    $firstDeliveryId = 0;
    foreach ($groups as $target) {
        $targetActorIds = array_values(array_unique(array_filter(array_diff(array_map('intval', (array)$target['actor_ids']), $except))));
        if ($targetActorIds === []) {
            continue;
        }
        sort($targetActorIds, SORT_NUMERIC);
        $actorJson = json_encode($targetActorIds, JSON_UNESCAPED_SLASHES);
        $targetUrl = (string)$target['inbox_url'];
        $dedupeKey = hash('sha256', "owner_activity\n" . $activityUri . "\n" . $targetUrl);
        $stmt = bms_db()->prepare('INSERT IGNORE INTO ' . bms_table('activitypub_deliveries') . ' (delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, signature_mode, status, attempt_count, available_at, last_attempt_at, delivered_at, http_status, last_error, created_at, updated_at) VALUES (\'owner_activity\', NULL, NULL, :object_uri, :activity_uri, :payload_json, :dedupe_key, :inbox_url, :actor_ids, :signature_mode, \'pending\', 0, UTC_TIMESTAMP(), NULL, NULL, NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        $stmt->execute([
            'object_uri' => is_string($about) && $about !== '' ? $about : null,
            'activity_uri' => $activityUri,
            'payload_json' => $payload,
            'dedupe_key' => $dedupeKey,
            'inbox_url' => $targetUrl,
            'actor_ids' => is_string($actorJson) ? $actorJson : '[]',
            'signature_mode' => !empty($target['rfc9421']) ? 'rfc9421' : 'legacy',
        ]);
        $deliveryId = 0;
        if ($stmt->rowCount() > 0) {
            $deliveryId = (int)bms_db()->lastInsertId();
        } else {
            $select = bms_db()->prepare('SELECT id FROM ' . bms_table('activitypub_deliveries') . ' WHERE dedupe_key = :dedupe_key LIMIT 1');
            $select->execute(['dedupe_key' => $dedupeKey]);
            $deliveryId = (int)$select->fetchColumn();
        }
        if ($firstDeliveryId < 1) {
            $firstDeliveryId = $deliveryId;
        }
    }
    return $firstDeliveryId;
}

function bms_activitypub_owner_action_log_row(string $activityUri): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_owner_action_log') . ' WHERE activity_uri = :activity_uri LIMIT 1');
    $stmt->execute(['activity_uri' => $activityUri]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_activitypub_owner_activity_document(string $activityUri): ?array
{
    $row = bms_activitypub_owner_action_log_row($activityUri);
    if (!is_array($row)) {
        $stmt = bms_db()->prepare('SELECT payload_json FROM ' . bms_table('activitypub_follow_log') . ' WHERE activity_uri = :activity_uri LIMIT 1');
        $stmt->execute(['activity_uri' => $activityUri]);
        $payload = $stmt->fetchColumn();
    } else {
        $payload = (string)$row['payload_json'];
    }
    if (!is_string($payload) || $payload === '') {
        return null;
    }
    $document = json_decode($payload, true, bms_activitypub_json_max_depth());
    return is_array($document) && !array_is_list($document) ? $document : null;
}

function bms_activitypub_owner_original_activity_document(string $activityUri, string $expectedType): array
{
    $activityUri = bms_activitypub_stored_identifier_uri($activityUri, true);
    $expectedType = trim($expectedType);
    if (!in_array($expectedType, ['Follow', 'Like', 'Announce'], true)) {
        throw new InvalidArgumentException('Unsupported original owner activity type.');
    }
    $document = bms_activitypub_owner_activity_document($activityUri);
    if (!is_array($document)
        || !hash_equals($activityUri, (string)($document['id'] ?? ''))
        || !hash_equals($expectedType, (string)($document['type'] ?? ''))
        || !hash_equals(bms_activitypub_actor_url(), (string)($document['actor'] ?? ''))) {
        throw new RuntimeException('The original owner activity is unavailable or invalid.');
    }
    return $document;
}

function bms_activitypub_owner_reference_handle(string $reference): ?array
{
    $reference = trim($reference);
    if ($reference === '' || strlen($reference) > 2048 || preg_match('/[\x00-\x20\x7f]/', $reference) === 1) {
        throw new BmsActivityPubSecurityException('The remote actor reference is invalid.', 400);
    }

    if (str_starts_with(strtolower($reference), 'acct:')) {
        $reference = substr($reference, 5);
    }
    if (preg_match('/^@?([A-Za-z0-9._-]{1,190})@([^@]+)$/', $reference, $matches) === 1) {
        $username = (string)$matches[1];
        $domain = strtolower(rtrim((string)$matches[2], '.'));
        if (preg_match('/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(?:\.(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?))+$/', $domain) !== 1) {
            throw new BmsActivityPubSecurityException('The fediverse handle domain is invalid.', 400);
        }
        return ['username' => $username, 'domain' => $domain];
    }

    $parts = parse_url($reference);
    if (is_array($parts) && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && trim((string)($parts['host'] ?? '')) !== '' && !isset($parts['user']) && !isset($parts['pass'])
        && !isset($parts['fragment'])) {
        $path = rawurldecode((string)($parts['path'] ?? ''));
        if (preg_match('~^/@([A-Za-z0-9._-]{1,190})/?$~', $path, $matches) === 1) {
            return ['username' => (string)$matches[1], 'domain' => strtolower(rtrim((string)$parts['host'], '.'))];
        }
        return null;
    }

    if (str_contains($reference, '@')) {
        throw new BmsActivityPubSecurityException('Use a fediverse handle such as @name@example.com.', 400);
    }
    return null;
}

function bms_activitypub_owner_webfinger_actor_uri(
    string $username,
    string $domain,
    ?callable $fetcher = null,
    ?callable $resolver = null
): string {
    $resource = 'acct:' . $username . '@' . $domain;
    $url = 'https://' . $domain . '/.well-known/webfinger?resource=' . rawurlencode($resource);
    bms_activitypub_validate_remote_url($url, $resolver, false);

    if ($fetcher !== null) {
        $document = $fetcher($url, $resource);
    } else {
        $response = bms_activitypub_http_request($url, [
            'method' => 'GET',
            'max_bytes' => min(65536, bms_activitypub_remote_document_max_bytes()),
            'max_redirects' => 2,
            'headers' => ['Accept: application/jrd+json, application/json;q=0.9'],
        ], null, $resolver);
        if ((int)($response['status'] ?? 0) !== 200) {
            throw new BmsActivityPubSecurityException('The fediverse handle was not available through WebFinger.', 502);
        }
        $contentTypes = $response['headers']['content-type'] ?? [];
        $contentType = strtolower(is_array($contentTypes) ? (string)end($contentTypes) : (string)$contentTypes);
        if ($contentType !== '' && !str_starts_with($contentType, 'application/jrd+json')
            && !str_starts_with($contentType, 'application/json')) {
            throw new BmsActivityPubSecurityException('The WebFinger response was not JSON.', 502);
        }
        $document = bms_activitypub_decode_json_document(
            (string)($response['body'] ?? ''),
            min(65536, bms_activitypub_remote_document_max_bytes())
        );
    }

    if (!is_array($document) || array_is_list($document)) {
        throw new BmsActivityPubSecurityException('The WebFinger document is invalid.', 502);
    }
    $subject = trim((string)($document['subject'] ?? ''));
    if ($subject !== '' && strcasecmp($subject, $resource) !== 0) {
        throw new BmsActivityPubSecurityException('The WebFinger subject does not match the requested handle.', 502);
    }
    $links = $document['links'] ?? [];
    if (!is_array($links)) {
        throw new BmsActivityPubSecurityException('The WebFinger document has no valid links.', 502);
    }
    foreach (array_slice($links, 0, 100) as $link) {
        if (!is_array($link) || array_is_list($link) || strcasecmp(trim((string)($link['rel'] ?? '')), 'self') !== 0) {
            continue;
        }
        $type = strtolower(trim((string)($link['type'] ?? '')));
        if ($type !== '' && !str_starts_with($type, 'application/activity+json')
            && !str_starts_with($type, 'application/ld+json')) {
            continue;
        }
        $actorUri = bms_activitypub_identifier_uri((string)($link['href'] ?? ''), false);
        bms_activitypub_validate_remote_url($actorUri, $resolver, false);
        return $actorUri;
    }
    throw new BmsActivityPubSecurityException('The WebFinger document did not provide an ActivityPub actor.', 502);
}

function bms_activitypub_resolve_owner_actor_reference(
    string $reference,
    ?callable $webfingerFetcher = null,
    ?callable $resolver = null
): string {
    $handle = bms_activitypub_owner_reference_handle($reference);
    if (is_array($handle)) {
        return bms_activitypub_owner_webfinger_actor_uri(
            (string)$handle['username'],
            (string)$handle['domain'],
            $webfingerFetcher,
            $resolver
        );
    }
    return bms_activitypub_identifier_uri($reference, false);
}

/** The owner's follow of $actorUri, in any state, or null. With $like, also one of an account whose ID the database takes for that. */
function bms_activitypub_following_row_by_actor(string $actorUri, bool $forUpdate = false, bool $like = false): ?array
{
    $sql = 'SELECT f.*, a.preferred_username, a.display_name, a.inbox_url, a.shared_inbox_url, a.document_json FROM ' . bms_table('activitypub_following') . ' f INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = f.remote_actor_id WHERE f.actor_uri = :actor_uri LIMIT 1' . ($forUpdate ? ' FOR UPDATE' : '');
    $stmt = bms_db()->prepare($sql);
    $stmt->execute(['actor_uri' => $actorUri]);
    $row = $stmt->fetch();
    return is_array($row) && ($like || hash_equals((string)$row['actor_uri'], $actorUri)) ? $row : null;
}

function bms_activitypub_follow_remote_actor(
    string $actorReference,
    ?callable $fetcher = null,
    ?callable $resolver = null,
    ?callable $webfingerFetcher = null
): array
{
    if (!bms_activitypub_enabled()) {
        throw new RuntimeException('ActivityPub is disabled.');
    }
    $referenceHandle = bms_activitypub_owner_reference_handle($actorReference);
    if (is_array($referenceHandle)
        && bms_activitypub_actor_is_blocked('https://' . (string)$referenceHandle['domain'] . '/')) {
        throw new BmsActivityPubSecurityException('The remote actor or domain is blocked.', 403);
    }
    $actorUri = bms_activitypub_resolve_owner_actor_reference($actorReference, $webfingerFetcher, $resolver);
    if (bms_activitypub_actor_is_blocked($actorUri)) {
        throw new BmsActivityPubSecurityException('The remote actor or domain is blocked.', 403);
    }
    $remoteActor = bms_activitypub_discover_remote_actor($actorUri, false, $fetcher, $resolver, true);
    $pdo = bms_db();
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $existing = bms_activitypub_following_row_by_actor($actorUri, true, true);
        if (is_array($existing) && in_array((string)$existing['state'], ['pending', 'accepted'], true)) {
            if (!hash_equals((string)$existing['actor_uri'], $actorUri)) {
                throw new BmsActivityPubSecurityException(BMS_ACTIVITYPUB_LIKE_ANOTHER, 409);
            }
            if ($owns) {
                $pdo->commit();
            }
            return ['following' => $existing, 'duplicate' => true, 'delivery_id' => null];
        }
        $activityUri = bms_activitypub_owner_activity_url('follow');
        $document = bms_activitypub_owner_action_document('Follow', $activityUri, $actorUri, $actorUri);
        $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            throw new RuntimeException('The Follow activity could not be encoded.');
        }
        if (is_array($existing)) {
            $stmt = $pdo->prepare("UPDATE " . bms_table('activitypub_following') . " SET remote_actor_id = :remote_actor_id, actor_uri = :actor_uri, follow_activity_uri = :activity_uri, response_activity_uri = NULL, state = 'pending', state_changed_at = UTC_TIMESTAMP(), removed_at = NULL, last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id");
            $stmt->execute(['remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'activity_uri' => $activityUri, 'id' => (int)$existing['id']]);
            $followingId = (int)$existing['id'];
        } else {
            $stmt = $pdo->prepare("INSERT INTO " . bms_table('activitypub_following') . " (remote_actor_id, actor_uri, follow_activity_uri, response_activity_uri, state, state_changed_at, removed_at, last_error, created_at, updated_at) VALUES (:remote_actor_id, :actor_uri, :activity_uri, NULL, 'pending', UTC_TIMESTAMP(), NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
            $stmt->execute(['remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'activity_uri' => $activityUri]);
            $followingId = (int)$pdo->lastInsertId();
        }
        $log = $pdo->prepare("INSERT INTO " . bms_table('activitypub_follow_log') . " (following_id, remote_actor_id, actor_uri, activity_uri, activity_type, object_activity_uri, response_activity_uri, state, payload_json, created_at, updated_at) VALUES (:following_id, :remote_actor_id, :actor_uri, :activity_uri, 'Follow', NULL, NULL, 'pending', :payload_json, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $log->execute(['following_id' => $followingId, 'remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'activity_uri' => $activityUri, 'payload_json' => $payload]);
        $deliveryId = bms_activitypub_queue_owner_action($remoteActor, $document);
        $following = bms_activitypub_following_row_by_actor($actorUri, false);
        if ($owns) {
            $pdo->commit();
        }
        return ['following' => $following, 'duplicate' => false, 'delivery_id' => $deliveryId];
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * End every delivery of the owner's activity $activityUri that isn't settled,
 * since the owner took it back. Returns the ids of the accounts it was never
 * tried for: they need no Undo. One that was tried may have arrived, whatever
 * came back, so it isn't tried again and its Undo is sent. That holds too for
 * one that is being sent at this moment.
 *
 * @return list<int>
 */
function bms_activitypub_end_taken_back_deliveries(string $activityUri): array
{
    $select = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'owner_activity' AND activity_uri = :activity_uri AND (status IN ('pending', 'retry', 'processing', 'dead') OR (status = 'cancelled' AND last_attempt_at IS NULL)) FOR UPDATE");
    $select->execute(['activity_uri' => $activityUri]);
    $never = [];
    foreach ($select->fetchAll() ?: [] as $delivery) {
        if (trim((string)($delivery['last_attempt_at'] ?? '')) === '') {
            $never = array_merge($never, bms_activitypub_delivery_recipient_ids($delivery));
        }
        if ((string)$delivery['status'] !== 'cancelled') {
            bms_activitypub_supersede_delivery($delivery, 'Not sent again: you took it back.');
        }
    }
    return $never;
}

/**
 * Queue the Undo of $action, a follow, a like or a boost of the owner's as it
 * is stored, made from the original activity and stored by $log. The owner's take-back is stored whether or not
 * that can be sent: its server may be gone, or the original activity may not
 * be kept any more. Where the original was never tried, neither is sent
 * (bms_activitypub_end_taken_back_deliveries()). Returns the first delivery's
 * id, or null when nothing is sent.
 */
function bms_activitypub_queue_owner_undo(array $action, string $originalActivityUri, string $originalType, callable $log): ?int
{
    $actorUri = (string)$action['actor_uri'];
    try {
        $never = bms_activitypub_end_taken_back_deliveries($originalActivityUri);
        $actor = bms_activitypub_remote_actor_of($action);
        if ($actor === null) {
            return null;
        }
        $original = bms_activitypub_owner_original_activity_document($originalActivityUri, $originalType);
        $public = $originalType === 'Announce';
        $document = bms_activitypub_owner_action_document('Undo', bms_activitypub_owner_activity_url('undo-' . strtolower($originalType)), $actorUri, $actorUri, $original, $public);
        $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            throw new RuntimeException('The Undo could not be encoded.');
        }
        $log((string)$document['id'], $payload);
        $deliveryId = bms_activitypub_queue_owner_action($actor, $document, $public, $never);
        if ($deliveryId < 1) {
            bms_activitypub_mark_owner_delivery_result(['activity_uri' => (string)$document['id']], 'superseded');
            return null;
        }
        return $deliveryId;
    } catch (PDOException $e) {
        throw $e;
    } catch (Throwable $e) {
        error_log('Bonumark Stream could not queue an Undo: ' . $e->getMessage());
        return null;
    }
}

/**
 * End the owner's follow of an account. That is stored first, and its server
 * hears of it once it can be reached, at the address the site has.
 */
function bms_activitypub_unfollow_remote_actor(int $followingId): array
{
    if (!bms_activitypub_enabled()) {
        throw new RuntimeException('ActivityPub is disabled.');
    }
    return bms_activitypub_transaction(static function () use ($followingId): array {
        $pdo = bms_db();
        $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_following') . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $followingId]);
        $following = $stmt->fetch();
        if (!is_array($following)) {
            throw new RuntimeException('The Following relationship was not found.');
        }
        if ((string)$following['state'] === 'removed') {
            return ['following' => $following, 'duplicate' => true, 'delivery_id' => null];
        }
        $update = $pdo->prepare("UPDATE " . bms_table('activitypub_following') . " SET state = 'removed', state_changed_at = UTC_TIMESTAMP(), removed_at = UTC_TIMESTAMP(), last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id");
        $update->execute(['id' => $followingId]);
        $following['state'] = 'removed';
        $deliveryId = bms_activitypub_queue_owner_undo($following, (string)$following['follow_activity_uri'], 'Follow', static function (string $activityUri, string $payload) use ($pdo, $following): void {
            $log = $pdo->prepare("INSERT INTO " . bms_table('activitypub_follow_log') . " (following_id, remote_actor_id, actor_uri, activity_uri, activity_type, object_activity_uri, response_activity_uri, state, payload_json, created_at, updated_at) VALUES (:following_id, :remote_actor_id, :actor_uri, :activity_uri, 'Undo', :object_activity_uri, NULL, 'queued', :payload_json, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
            $log->execute(['following_id' => (int)$following['id'], 'remote_actor_id' => (int)$following['remote_actor_id'], 'actor_uri' => (string)$following['actor_uri'], 'activity_uri' => $activityUri, 'object_activity_uri' => (string)$following['follow_activity_uri'], 'payload_json' => $payload]);
        });
        return ['following' => $following, 'duplicate' => false, 'delivery_id' => $deliveryId];
    });
}

function bms_activitypub_following_rows(int $limit = 200, int $offset = 0): array
{
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $stmt = bms_db()->query('SELECT f.*, a.preferred_username, a.display_name, a.inbox_url, a.shared_inbox_url FROM ' . bms_table('activitypub_following') . ' f INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = f.remote_actor_id ORDER BY f.updated_at DESC, f.id DESC LIMIT ' . $limit . ' OFFSET ' . $offset);
    return $stmt ? ($stmt->fetchAll() ?: []) : [];
}

function bms_activitypub_remote_media_items(mixed $value): array
{
    $items = is_array($value) && array_is_list($value) ? $value : (is_array($value) ? [$value] : []);
    $media = [];
    foreach (array_slice($items, 0, 8) as $item) {
        if (!is_array($item) || array_is_list($item)) {
            continue;
        }
        $urlValue = $item['url'] ?? '';
        if (is_array($urlValue)) {
            $urlValue = is_string($urlValue['href'] ?? null) ? $urlValue['href'] : ($urlValue[0] ?? '');
            if (is_array($urlValue)) {
                $urlValue = $urlValue['href'] ?? '';
            }
        }
        $url = is_string($urlValue) ? bms_activitypub_remote_link_url($urlValue) : '';
        if ($url === '') {
            continue;
        }
        $mediaType = strtolower(bms_activitypub_text_field($item, 'mediaType'));
        $allowedTypes = [
            'image/jpeg', 'image/png', 'image/gif', 'image/webp', 'image/avif',
            'video/mp4', 'video/webm', 'audio/mpeg', 'audio/ogg', 'audio/wav',
        ];
        if (!in_array($mediaType, $allowedTypes, true)) {
            continue;
        }
        $kind = str_starts_with($mediaType, 'image/') ? 'image'
            : (str_starts_with($mediaType, 'video/') ? 'video' : 'audio');
        $media[] = [
            'kind' => $kind,
            'media_type' => $mediaType,
            'url' => $url,
            'alt_text' => bms_activitypub_remote_plain_text(bms_activitypub_text_field($item, 'name'), 1000),
            'width' => max(0, min(10000, (int)($item['width'] ?? 0))),
            'height' => max(0, min(10000, (int)($item['height'] ?? 0))),
        ];
    }
    return $media;
}

function bms_activitypub_remote_note_data(array $note, string $actorUri): array
{
    $note = bms_activitypub_object_as_note($note);
    if ($note === null) {
        throw new BmsActivityPubSecurityException('Only remote Notes are eligible for the owner inbox.', 400);
    }
    $objectUri = bms_activitypub_identifier_uri((string)($note['id'] ?? ''), false);
    if (!hash_equals($actorUri, bms_activitypub_note_actor($note))) {
        throw new BmsActivityPubSecurityException('The remote actor does not own the Note.', 403);
    }
    // Only supported, safe attachments can make an otherwise textless Note usable.
    // Keep the shared sanitizer's strict default for text-only inbound replies.
    // A cached note keeps what a remote reply keeps: at most 64 KiB of HTML
    // once cleaned, else 413, wherever it is cached, the owner's own fetch
    // included.
    $media = bms_activitypub_remote_media_items($note['attachment'] ?? []);
    $content = bms_activitypub_remote_note_content($note, $media !== []);
    // The note's link is kept where an identifier is, in at most 500 bytes;
    // a longer one links to the note's id instead, and the note is kept.
    $humanUrl = bms_activitypub_remote_link_url(is_string($note['url'] ?? null) ? (string)$note['url'] : $objectUri);
    if (strlen($humanUrl) > bms_activitypub_identifier_max_bytes()) {
        $humanUrl = bms_activitypub_remote_link_url($objectUri);
    }
    $inReplyTo = bms_activitypub_note_in_reply_to($note);
    $metadata = [
        // As its own server has it, so that the conversation finds that note.
        'inReplyTo' => bms_activitypub_identifier_link_url($inReplyTo) !== '' ? $inReplyTo : '',
        'sensitive' => !empty($note['sensitive']),
        'summary' => bms_activitypub_remote_plain_text(is_string($note['summary'] ?? null) ? (string)$note['summary'] : '', 1000),
        'media' => $media,
        'visibility' => bms_activitypub_note_visibility($note),
    ];
    $metadataJson = json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    return [
        'object_uri' => $objectUri,
        'content_html' => (string)$content['html'],
        'content_text' => (string)$content['text'],
        'content_hash' => hash('sha256', (string)$content['html']),
        'human_url' => $humanUrl !== '' ? $humanUrl : null,
        'metadata_json' => is_string($metadataJson) ? $metadataJson : '{}',
        'remote_published_at' => bms_activitypub_remote_datetime($note['published'] ?? null),
        'remote_updated_at' => bms_activitypub_remote_datetime($note['updated'] ?? null),
    ];
}

/**
 * Keep a remote note, or keep one the site has as it is now. One that is
 * here already is found without a lock, and held then: a locking read of one
 * that isn't would also hold the place in the index where the next new note
 * goes, and of two that arrive together one would be turned away. The unique
 * key on object_uri keeps a note from being stored twice.
 */
function bms_activitypub_store_remote_object(array $note, array $remoteActor, string $activityUri = ''): array
{
    $actorUri = (string)$remoteActor['actor_uri'];
    if (bms_activitypub_actor_is_blocked($actorUri)) {
        throw new BmsActivityPubSecurityException('The remote actor or domain is blocked.', 403);
    }
    $data = bms_activitypub_remote_note_data($note, $actorUri);
    $activityUri = $activityUri !== '' ? bms_activitypub_identifier_uri($activityUri, true) : null;
    $pdo = bms_db();
    $owns = !$pdo->inTransaction();
    if ($owns) {
        $pdo->beginTransaction();
    }
    try {
        $find = static function (string $lock = '') use ($pdo, $data): ?array {
            $select = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :object_uri LIMIT 1' . $lock);
            $select->execute(['object_uri' => $data['object_uri']]);
            $row = $select->fetch();
            return is_array($row) ? $row : null;
        };
        $row = $find() === null ? null : $find(' FOR UPDATE');
        $isNew = false;
        if ($row === null) {
            // When another request stored it since, this holds its row, and
            // changes nothing yet.
            $insert = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_remote_objects') . ' (remote_actor_id, actor_uri, object_uri, object_type, source_activity_uri, last_activity_uri, content_html, content_text, content_hash, human_url, metadata_json, lifecycle_state, remote_published_at, remote_updated_at, fetched_at, expires_at, deleted_at, created_at, updated_at) VALUES (:remote_actor_id, :actor_uri, :object_uri, \'Note\', :source_activity_uri, :last_activity_uri, :content_html, :content_text, :content_hash, :human_url, :metadata_json, \'active\', :remote_published_at, :remote_updated_at, UTC_TIMESTAMP(), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP()) ON DUPLICATE KEY UPDATE id = id');
            $insert->execute([
                'remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'object_uri' => $data['object_uri'],
                'source_activity_uri' => $activityUri, 'last_activity_uri' => $activityUri,
                'content_html' => $data['content_html'], 'content_text' => $data['content_text'], 'content_hash' => $data['content_hash'],
                'human_url' => $data['human_url'], 'metadata_json' => $data['metadata_json'],
                'remote_published_at' => $data['remote_published_at'], 'remote_updated_at' => $data['remote_updated_at'],
            ]);
            $isNew = $insert->rowCount() === 1;
            $row = $find(' FOR UPDATE');
        }
        if ($row !== null && !$isNew) {
            if (!hash_equals((string)$row['actor_uri'], $actorUri)) {
                throw new BmsActivityPubSecurityException('A remote object cannot change owning actors.', 403);
            }
            if ((string)$row['lifecycle_state'] === 'deleted') {
                throw new BmsActivityPubSecurityException('A deleted remote object cannot be resurrected.', 410);
            }
            if ((string)$row['lifecycle_state'] === 'blocked') {
                throw new BmsActivityPubSecurityException('A blocked remote object cannot be restored.', 403);
            }
            $update = $pdo->prepare('UPDATE ' . bms_table('activitypub_remote_objects') . ' SET remote_actor_id = :remote_actor_id, actor_uri = :actor_uri, last_activity_uri = :last_activity_uri, content_html = :content_html, content_text = :content_text, content_hash = :content_hash, human_url = :human_url, metadata_json = :metadata_json, lifecycle_state = \'active\', remote_updated_at = :remote_updated_at, fetched_at = UTC_TIMESTAMP(), expires_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE), deleted_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id');
            $update->execute([
                'remote_actor_id' => (int)$remoteActor['id'], 'actor_uri' => $actorUri, 'last_activity_uri' => $activityUri,
                'content_html' => $data['content_html'], 'content_text' => $data['content_text'], 'content_hash' => $data['content_hash'],
                'human_url' => $data['human_url'], 'metadata_json' => $data['metadata_json'],
                'remote_updated_at' => $data['remote_updated_at'], 'id' => (int)$row['id'],
            ]);
            $row = $find(' FOR UPDATE');
        }
        if ($row === null) {
            throw new RuntimeException('The remote object cache write did not persist.');
        }
        if ($owns) {
            $pdo->commit();
        }
        return $row;
    } catch (Throwable $e) {
        if ($owns && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * The active cached note an earlier version stored with an id, or an actor
 * id, longer than 500 bytes. The site uses it as stored and does not fetch
 * it again, as it does not fetch such an actor again. Null for any other
 * note.
 */
function bms_activitypub_remote_object_stored_with_long_identifier(string $objectUri): ?array
{
    $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('activitypub_remote_objects') . " WHERE object_uri = :object_uri AND lifecycle_state = 'active' LIMIT 1");
    $stmt->execute(['object_uri' => $objectUri]);
    $object = $stmt->fetch();
    if (!is_array($object)) {
        return null;
    }
    $maxBytes = bms_activitypub_identifier_max_bytes();
    return strlen((string)$object['object_uri']) > $maxBytes || strlen((string)$object['actor_uri']) > $maxBytes ? $object : null;
}

/** What the owner is told of a post that its server has deleted, and of one it can't be told of whether it has. */
const BMS_ACTIVITYPUB_POST_GONE = 'This post is gone from its server.';
const BMS_ACTIVITYPUB_POST_NOT_SHOWN = 'This post is gone from its server, or its server does not show it to this site.';

/**
 * The note $objectUri, for the owner to like, boost or answer: the site's
 * copy of the last 15 minutes, but with $force, or as its server gives it out
 * now. What stops that is said of the post: that it is gone from its server
 * (410, or 404), or that it couldn't be read. A server answers 404 for one
 * that isn't for everyone too, when it doesn't show it.
 */
function bms_activitypub_fetch_remote_object(string $objectUri, bool $force = false, ?callable $fetcher = null, ?callable $resolver = null): array
{
    $objectUri = bms_activitypub_stored_identifier_uri($objectUri, false);
    bms_activitypub_validate_remote_url($objectUri, $resolver, false);
    $known = bms_db()->prepare('SELECT lifecycle_state, metadata_json FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :object_uri LIMIT 1');
    $known->execute(['object_uri' => $objectUri]);
    $known = $known->fetch();
    $knownState = is_array($known) ? $known['lifecycle_state'] : null;
    if ($knownState === 'deleted') {
        throw new BmsActivityPubSecurityException(BMS_ACTIVITYPUB_POST_GONE, 410);
    }
    if ($knownState === 'blocked') {
        throw new BmsActivityPubSecurityException('The remote object is blocked.', 403);
    }
    $stored = bms_activitypub_remote_object_stored_with_long_identifier($objectUri);
    if (is_array($stored)) {
        if (bms_activitypub_actor_is_blocked((string)$stored['actor_uri'])) {
            throw new BmsActivityPubSecurityException('The remote actor or domain is blocked.', 403);
        }
        return $stored;
    }
    // An id longer than 500 bytes that the site has not stored is not
    // fetched: its note would not be kept.
    if (strlen($objectUri) > bms_activitypub_identifier_max_bytes()) {
        throw new BmsActivityPubSecurityException('The ActivityPub identifier is invalid.', 400);
    }
    if (!$force) {
        $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('activitypub_remote_objects') . " WHERE object_uri = :object_uri AND lifecycle_state = 'active' AND expires_at > UTC_TIMESTAMP() LIMIT 1");
        $stmt->execute(['object_uri' => $objectUri]);
        $cached = $stmt->fetch();
        if (is_array($cached) && !bms_activitypub_actor_is_blocked((string)$cached['actor_uri'])) {
            return $cached;
        }
    }
    try {
        $fetched = $fetcher !== null ? $fetcher($objectUri) : bms_activitypub_fetch_json($objectUri, null, $resolver);
    } catch (BmsActivityPubSecurityException $e) {
        $public = !is_array($known) || bms_activitypub_cached_note_visibility($known) === 'public';
        throw new BmsActivityPubSecurityException(match (true) {
            $e->httpStatus() === 410, $e->httpStatus() === 404 && $public => BMS_ACTIVITYPUB_POST_GONE,
            $e->httpStatus() === 404 => BMS_ACTIVITYPUB_POST_NOT_SHOWN,
            default => 'This post could not be read from its server. Try again later.',
        }, $e->httpStatus(), $e->securityReason(), $e);
    }
    $note = is_array($fetched) && is_array($fetched['document'] ?? null) ? $fetched['document'] : $fetched;
    if (!is_array($note) || array_is_list($note) || !hash_equals($objectUri, bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false))) {
        throw new BmsActivityPubSecurityException('The remote object document does not match the requested object.', 502);
    }
    if (!hash_equals($objectUri, bms_activitypub_fetched_url($fetched, $objectUri))) {
        throw new BmsActivityPubSecurityException('The remote object document was not served at its own address.', 502);
    }
    $actorUri = bms_activitypub_note_actor($note);
    $actor = bms_activitypub_known_remote_actor($actorUri, false, $fetcher, $resolver);
    return bms_activitypub_store_remote_object($note, $actor);
}

/**
 * The note $activity carries, or null. One that names nobody it was sent to
 * is for those its activity names.
 */
function bms_activitypub_note_with_activity_addresses(array $activity): ?array
{
    $note = $activity['object'] ?? null;
    if (!is_array($note) || array_is_list($note)) {
        return null;
    }
    return bms_activitypub_note_addresses($note) === [] ? array_replace($note, array_intersect_key($activity, ['to' => true, 'cc' => true, 'audience' => true])) : $note;
}

/** Whom a cached note was sent to (bms_activitypub_note_visibility()), or '' for one an earlier version cached, which didn't keep it. */
function bms_activitypub_cached_note_visibility(array $object): string
{
    $metadata = json_decode((string)($object['metadata_json'] ?? ''), true, bms_activitypub_json_max_depth());
    return is_array($metadata) ? bms_activitypub_text_field($metadata, 'visibility') : '';
}

function bms_activitypub_process_followed_note_create(array $activity, array $remoteActor): string
{
    $actorUri = (string)$remoteActor['actor_uri'];
    $following = bms_activitypub_following_row_by_actor($actorUri, false);
    if (!is_array($following) || (string)$following['state'] !== 'accepted') {
        return 'remote_note_not_followed';
    }
    $note = bms_activitypub_note_with_activity_addresses($activity);
    if ($note === null) {
        throw new BmsActivityPubSecurityException('Create must contain a remote Note.', 400);
    }
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false);
    $existing = bms_db()->prepare('SELECT actor_uri, lifecycle_state FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :object_uri LIMIT 1');
    $existing->execute(['object_uri' => $objectUri]);
    $existingRow = $existing->fetch();
    if (is_array($existingRow)) {
        if (!hash_equals((string)$existingRow['actor_uri'], $actorUri)) {
            throw new BmsActivityPubSecurityException('A remote object cannot change owning actors.', 403);
        }
        return (string)$existingRow['lifecycle_state'] === 'deleted' ? 'remote_note_create_after_delete' : 'remote_note_create_duplicate';
    }
    $stored = bms_activitypub_store_remote_object($note, $remoteActor, (string)$activity['id']);
    // Another request may cache the note while this one is under way, after
    // the check above. This Create then changes the note as an Update would,
    // and adds no note: only the request that adds it is its source.
    if (!hash_equals((string)($stored['source_activity_uri'] ?? ''), bms_activitypub_identifier_uri((string)$activity['id'], true))) {
        return 'remote_note_updated';
    }
    return 'remote_note_cached';
}

function bms_activitypub_process_followed_note_update(array $activity, array $remoteActor): string
{
    $note = bms_activitypub_note_with_activity_addresses($activity);
    if ($note === null) {
        throw new BmsActivityPubSecurityException('Update must contain a remote Note.', 400);
    }
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_text_field($note, 'id'), false);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :object_uri LIMIT 1 FOR UPDATE');
    $stmt->execute(['object_uri' => $objectUri]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        return 'remote_note_update_unmatched';
    }
    if (!hash_equals((string)$existing['actor_uri'], (string)$remoteActor['actor_uri'])) {
        throw new BmsActivityPubSecurityException('A remote actor cannot update another actor\'s cached Note.', 403);
    }
    if ((string)$existing['lifecycle_state'] === 'deleted') {
        return 'remote_note_update_after_delete';
    }
    if ((string)$existing['lifecycle_state'] !== 'active') {
        throw new BmsActivityPubSecurityException('The cached remote Note is not eligible for Update.', 403);
    }
    bms_activitypub_store_remote_object($note, $remoteActor, (string)$activity['id']);
    return 'remote_note_updated';
}

function bms_activitypub_process_followed_note_delete(array $activity, array $remoteActor): string
{
    $objectUri = bms_activitypub_identifier_uri(bms_activitypub_target_object_id($activity['object'] ?? null), false);
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_objects') . ' WHERE object_uri = :object_uri LIMIT 1 FOR UPDATE');
    $stmt->execute(['object_uri' => $objectUri]);
    $existing = $stmt->fetch();
    if (!is_array($existing)) {
        return 'remote_note_delete_unmatched';
    }
    if (!hash_equals((string)$existing['actor_uri'], (string)$remoteActor['actor_uri'])) {
        throw new BmsActivityPubSecurityException('A remote actor cannot delete another actor\'s cached Note.', 403);
    }
    if ((string)$existing['lifecycle_state'] === 'deleted') {
        return 'remote_note_delete_duplicate';
    }
    $update = bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_objects') . " SET lifecycle_state = 'deleted', last_activity_uri = :activity_uri, content_html = '', content_text = '', deleted_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id");
    $update->execute(['activity_uri' => (string)$activity['id'], 'id' => (int)$existing['id']]);
    return 'remote_note_deleted';
}

function bms_activitypub_remote_inbox_rows(int $limit = 100): array
{
    $limit = max(1, min(500, $limit));
    $sql = 'SELECT o.*, a.preferred_username, a.display_name, a.document_json, i.id AS like_interaction_id, i.state AS like_state, i.last_error AS like_last_error, n.id AS announce_interaction_id, n.state AS announce_state, n.last_error AS announce_last_error FROM ' . bms_table('activitypub_remote_objects') . ' o INNER JOIN ' . bms_table('activitypub_following') . " f ON f.remote_actor_id = o.remote_actor_id AND f.state = 'accepted'" . ' INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = o.remote_actor_id LEFT JOIN ' . bms_table('activitypub_owner_interactions') . " i ON i.remote_actor_id = o.remote_actor_id AND i.target_object_uri = o.object_uri AND i.interaction_type = 'Like'" . ' LEFT JOIN ' . bms_table('activitypub_owner_interactions') . " n ON n.remote_actor_id = o.remote_actor_id AND n.target_object_uri = o.object_uri AND n.interaction_type = 'Announce'" . " WHERE o.lifecycle_state = 'active' ORDER BY COALESCE(o.remote_published_at, o.created_at) DESC, o.id DESC LIMIT " . $limit;
    $stmt = bms_db()->query($sql);
    $rows = $stmt ? ($stmt->fetchAll() ?: []) : [];
    return array_values(array_filter($rows, static fn(array $row): bool => !bms_activitypub_actor_is_blocked((string)$row['actor_uri'])));
}

function bms_activitypub_owner_interaction_key(string $type, string $targetUri): string
{
    return hash('sha256', strtolower($type) . "\n" . $targetUri);
}

/**
 * The site's copy of the note $objectUri, when the note wasn't sent to the
 * public or an earlier version didn't keep whom it was sent to, or null. Its
 * server may not give it out again: a like and an answer go by the copy then
 * (bms_activitypub_note_to_like_or_answer()), and a boost doesn't.
 */
function bms_activitypub_kept_private_note(string $objectUri): ?array
{
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_remote_objects') . " WHERE object_uri = :object_uri AND lifecycle_state = 'active' LIMIT 1");
    $stmt->execute(['object_uri' => $objectUri]);
    $note = $stmt->fetch();
    return is_array($note) && hash_equals((string)$note['object_uri'], $objectUri) && bms_activitypub_cached_note_visibility($note) !== 'public'
        && !bms_activitypub_actor_is_blocked((string)$note['actor_uri']) ? $note : null;
}

/**
 * The note $targetUri for the owner to like or answer: the site's copy of
 * the last 15 minutes, the note as its server gives it out now, or, where
 * the server doesn't, the copy of one that wasn't sent to the public
 * (bms_activitypub_kept_private_note()). A server that says the note is gone
 * is believed, and a database that fails is not the server's answer.
 */
function bms_activitypub_note_to_like_or_answer(string $targetUri, ?callable $fetcher = null, ?callable $resolver = null): array
{
    try {
        return bms_activitypub_fetch_remote_object($targetUri, false, $fetcher, $resolver);
    } catch (PDOException $e) {
        throw $e;
    } catch (Throwable $e) {
        $gone = $e instanceof BmsActivityPubSecurityException && $e->httpStatus() === 410;
        return ($gone ? null : bms_activitypub_kept_private_note(trim($targetUri))) ?? throw $e;
    }
}

function bms_activitypub_owner_interact(string $type, string $targetUri, ?callable $fetcher = null, ?callable $resolver = null): array
{
    if (!bms_activitypub_enabled()) {
        throw new RuntimeException('ActivityPub is disabled.');
    }
    if (!in_array($type, ['Like', 'Announce'], true)) {
        throw new InvalidArgumentException('Unsupported owner interaction.');
    }
    $object = $type === 'Like' ? bms_activitypub_note_to_like_or_answer($targetUri, $fetcher, $resolver) : bms_activitypub_fetch_remote_object($targetUri, false, $fetcher, $resolver);
    if ($type === 'Announce') {
        // An earlier version didn't keep whom a note was sent to: its server
        // is asked once more.
        if (bms_activitypub_cached_note_visibility($object) === '') {
            $object = bms_activitypub_fetch_remote_object($targetUri, true, $fetcher, $resolver);
        }
        if (!in_array(bms_activitypub_cached_note_visibility($object), ['public', ''], true)) {
            throw new RuntimeException('This post wasn\'t sent to the public, so it can\'t be boosted.');
        }
    }
    $actor = bms_activitypub_known_remote_actor((string)$object['actor_uri'], false, $fetcher, $resolver);
    if (bms_activitypub_actor_is_blocked((string)$actor['actor_uri'])) {
        throw new BmsActivityPubSecurityException('The target actor is unavailable or blocked.', 403);
    }
    $semanticKey = bms_activitypub_owner_interaction_key($type, (string)$object['object_uri']);
    $pdo = bms_db();
    $pdo->beginTransaction();
    try {
        $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_owner_interactions') . ' WHERE semantic_key = :semantic_key LIMIT 1 FOR UPDATE');
        $stmt->execute(['semantic_key' => $semanticKey]);
        $existing = $stmt->fetch();
        if (is_array($existing) && (string)$existing['state'] === 'active') {
            $pdo->commit();
            return ['interaction' => $existing, 'duplicate' => true, 'delivery_id' => null];
        }
        $activityUri = bms_activitypub_owner_activity_url(strtolower($type));
        $public = $type === 'Announce';
        $document = bms_activitypub_owner_action_document($type, $activityUri, (string)$actor['actor_uri'], (string)$object['object_uri'], '', $public);
        $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if (!is_string($payload)) {
            throw new RuntimeException('The owner interaction could not be encoded.');
        }
        if (is_array($existing)) {
            $update = $pdo->prepare("UPDATE " . bms_table('activitypub_owner_interactions') . " SET remote_actor_id = :remote_actor_id, actor_uri = :actor_uri, current_activity_uri = :activity_uri, state = 'active', activated_at = UTC_TIMESTAMP(), undone_at = NULL, last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id");
            $update->execute(['remote_actor_id' => (int)$actor['id'], 'actor_uri' => (string)$actor['actor_uri'], 'activity_uri' => $activityUri, 'id' => (int)$existing['id']]);
            $interactionId = (int)$existing['id'];
        } else {
            $insert = $pdo->prepare("INSERT INTO " . bms_table('activitypub_owner_interactions') . " (semantic_key, interaction_type, remote_actor_id, actor_uri, target_object_uri, current_activity_uri, state, activated_at, undone_at, last_error, created_at, updated_at) VALUES (:semantic_key, :interaction_type, :remote_actor_id, :actor_uri, :target_uri, :activity_uri, 'active', UTC_TIMESTAMP(), NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())");
            $insert->execute(['semantic_key' => $semanticKey, 'interaction_type' => $type, 'remote_actor_id' => (int)$actor['id'], 'actor_uri' => (string)$actor['actor_uri'], 'target_uri' => (string)$object['object_uri'], 'activity_uri' => $activityUri]);
            $interactionId = (int)$pdo->lastInsertId();
        }
        $log = $pdo->prepare("INSERT INTO " . bms_table('activitypub_owner_action_log') . " (owner_interaction_id, remote_actor_id, actor_uri, target_object_uri, activity_uri, activity_type, object_activity_uri, payload_json, state, created_at, updated_at) VALUES (:interaction_id, :remote_actor_id, :actor_uri, :target_uri, :activity_uri, :activity_type, NULL, :payload_json, 'queued', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
        $log->execute(['interaction_id' => $interactionId, 'remote_actor_id' => (int)$actor['id'], 'actor_uri' => (string)$actor['actor_uri'], 'target_uri' => (string)$object['object_uri'], 'activity_uri' => $activityUri, 'activity_type' => $type, 'payload_json' => $payload]);
        $deliveryId = bms_activitypub_queue_owner_action($actor, $document, $public);
        $pdo->commit();
        $existing = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_owner_interactions') . ' WHERE id = :id LIMIT 1');
        $existing->execute(['id' => $interactionId]);
        return ['interaction' => $existing->fetch(), 'duplicate' => false, 'delivery_id' => $deliveryId];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Take back a like or a boost of the owner's. That is stored first, and the
 * other servers hear of it once they can be reached, at the addresses the
 * site has.
 */
function bms_activitypub_owner_undo_interaction(int $interactionId): array
{
    if (!bms_activitypub_enabled()) {
        throw new RuntimeException('ActivityPub is disabled.');
    }
    return bms_activitypub_transaction(static function () use ($interactionId): array {
        $pdo = bms_db();
        $stmt = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_owner_interactions') . ' WHERE id = :id LIMIT 1 FOR UPDATE');
        $stmt->execute(['id' => $interactionId]);
        $interaction = $stmt->fetch();
        if (!is_array($interaction)) {
            throw new RuntimeException('The owner interaction was not found.');
        }
        if ((string)$interaction['state'] === 'undone') {
            return ['interaction' => $interaction, 'duplicate' => true, 'delivery_id' => null];
        }
        if ((string)$interaction['state'] !== 'active') {
            throw new RuntimeException('The owner interaction is not active.');
        }
        $update = $pdo->prepare("UPDATE " . bms_table('activitypub_owner_interactions') . " SET state = 'undone', undone_at = UTC_TIMESTAMP(), last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id");
        $update->execute(['id' => $interactionId]);
        $interaction['state'] = 'undone';
        $deliveryId = bms_activitypub_queue_owner_undo($interaction, (string)$interaction['current_activity_uri'], (string)$interaction['interaction_type'], static function (string $activityUri, string $payload) use ($pdo, $interaction): void {
            $log = $pdo->prepare("INSERT INTO " . bms_table('activitypub_owner_action_log') . " (owner_interaction_id, remote_actor_id, actor_uri, target_object_uri, activity_uri, activity_type, object_activity_uri, payload_json, state, created_at, updated_at) VALUES (:interaction_id, :remote_actor_id, :actor_uri, :target_uri, :activity_uri, 'Undo', :object_activity_uri, :payload_json, 'queued', UTC_TIMESTAMP(), UTC_TIMESTAMP())");
            $log->execute(['interaction_id' => (int)$interaction['id'], 'remote_actor_id' => (int)$interaction['remote_actor_id'], 'actor_uri' => (string)$interaction['actor_uri'], 'target_uri' => (string)$interaction['target_object_uri'], 'activity_uri' => $activityUri, 'object_activity_uri' => (string)$interaction['current_activity_uri'], 'payload_json' => $payload]);
        });
        return ['interaction' => $interaction, 'duplicate' => false, 'delivery_id' => $deliveryId];
    });
}

function bms_activitypub_owner_reply_remote_object(string $targetUri, ?callable $fetcher = null, ?callable $resolver = null): array
{
    if (!bms_activitypub_enabled()) {
        throw new RuntimeException('ActivityPub is disabled.');
    }
    $object = bms_activitypub_note_to_like_or_answer($targetUri, $fetcher, $resolver);
    if (bms_activitypub_actor_is_blocked((string)$object['actor_uri'])) {
        throw new BmsActivityPubSecurityException('The target actor is blocked.', 403);
    }
    return $object;
}

function bms_activitypub_attach_owner_reply_target(int $postId, array $object): array
{
    if ($postId < 1) {
        throw new InvalidArgumentException('The reply post identity is invalid.');
    }
    $objectUri = bms_activitypub_stored_identifier_uri((string)($object['object_uri'] ?? ''), false);
    $actorUri = bms_activitypub_stored_identifier_uri((string)($object['actor_uri'] ?? ''), false);
    $remoteObjectId = max(0, (int)($object['id'] ?? 0));
    $remoteActorId = max(0, (int)($object['remote_actor_id'] ?? 0));
    if ($remoteObjectId < 1 || $remoteActorId < 1) {
        throw new RuntimeException('The remote reply target is unavailable.');
    }
    $post = bms_db()->prepare('SELECT post_type FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
    $post->execute(['id' => $postId]);
    if ((string)$post->fetchColumn() !== 'stream') {
        throw new RuntimeException('The reply must remain a normal Stream Post.');
    }
    $existing = bms_activitypub_reply_target_for_post($postId);
    if (is_array($existing)) {
        if (!hash_equals((string)$existing['in_reply_to_uri'], $objectUri)
            || !hash_equals((string)$existing['actor_uri'], $actorUri)) {
            throw new RuntimeException('The Stream Post is already attached to a different remote reply target.');
        }
        return $existing;
    }
    $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('activitypub_reply_targets') . ' (post_id, remote_object_id, remote_actor_id, actor_uri, in_reply_to_uri, created_at, updated_at) VALUES (:post_id, :remote_object_id, :remote_actor_id, :actor_uri, :in_reply_to_uri, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
    $stmt->execute(['post_id' => $postId, 'remote_object_id' => $remoteObjectId, 'remote_actor_id' => $remoteActorId, 'actor_uri' => $actorUri, 'in_reply_to_uri' => $objectUri]);
    return bms_activitypub_reply_target_for_post($postId) ?? [];
}

function bms_activitypub_save_owner_reply_post(array $page, string $section, string $filename, ?int $authorId, string $targetUri, ?callable $fetcher = null, ?callable $resolver = null): int
{
    if (!in_array($section, ['drafts', 'scheduled', 'published'], true)) {
        throw new InvalidArgumentException('The reply post status is invalid.');
    }
    $object = bms_activitypub_owner_reply_remote_object($targetUri, $fetcher, $resolver);
    $pdo = bms_db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $draft = bms_database_content_page_for_status($page, 'draft', 'stream');
        $postId = bms_upsert_database_content($draft, 'drafts', $filename, $authorId);
        bms_activitypub_attach_owner_reply_target($postId, $object);
        if ($section === 'scheduled') {
            $scheduled = bms_database_content_page_for_status($page, 'scheduled', 'stream');
            $scheduled['post_id'] = $postId;
            $scheduled['id'] = $postId;
            $postId = bms_upsert_database_content($scheduled, 'scheduled', $filename, $authorId);
        } elseif ($section === 'published') {
            $published = bms_database_content_page_for_status($page, 'published', 'stream');
            $published['post_id'] = $postId;
            $published['id'] = $postId;
            $postId = bms_upsert_database_content($published, 'published', $filename, $authorId);
        }
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return $postId;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function bms_activitypub_reply_target_for_post(int $postId): ?array
{
    if ($postId < 1 || !bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT t.*, a.preferred_username, a.inbox_url, a.shared_inbox_url, a.document_json FROM ' . bms_table('activitypub_reply_targets') . ' t INNER JOIN ' . bms_table('activitypub_remote_actors') . ' a ON a.id = t.remote_actor_id WHERE t.post_id = :post_id LIMIT 1');
    $stmt->execute(['post_id' => $postId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * What the Stream Post $postId answers, for its page: the author's handle and
 * the note's address, or null when it answers nothing, or a note that isn't
 * known to be public, was deleted, or is from someone the owner blocked.
 *
 * @return array{url:string,label:string}|null
 */
function bms_activitypub_post_reply_context(int $postId): ?array
{
    if ($postId < 1 || !bms_is_installed()) {
        return null;
    }
    try {
        $stmt = bms_db()->prepare('SELECT o.object_uri, o.human_url, o.metadata_json, o.actor_uri, a.preferred_username FROM ' . bms_table('activitypub_reply_targets') . ' t INNER JOIN ' . bms_table('activitypub_remote_objects') . " o ON o.id = t.remote_object_id AND o.lifecycle_state = 'active' INNER JOIN " . bms_table('activitypub_remote_actors') . " a ON a.id = o.remote_actor_id AND a.lifecycle_state <> 'deleted' WHERE t.post_id = :post_id LIMIT 1");
        $stmt->execute(['post_id' => $postId]);
        $note = $stmt->fetch();
        if (!is_array($note) || bms_activitypub_cached_note_visibility($note) !== 'public' || bms_activitypub_actor_is_blocked((string)$note['actor_uri'])) {
            return null;
        }
    } catch (Throwable $e) {
        // The post is whole without this line, so its page is shown.
        bms_log_lookup_failure('bms_activitypub_post_reply_context', $e, true);
        return null;
    }
    $url = bms_activitypub_remote_link_url((string)($note['human_url'] ?? '')) ?: bms_activitypub_identifier_link_url((string)$note['object_uri']);
    return $url !== '' ? ['url' => $url, 'label' => bms_activitypub_actor_handle($note) ?: bms_activitypub_actor_domain((string)$note['actor_uri'])] : null;
}

function bms_activitypub_deliver_owner_row(array $delivery, array $key, ?callable $transport = null, ?callable $resolver = null): array
{
    $deliveryType = (string)($delivery['delivery_type'] ?? '');
    if (!in_array($deliveryType, ['owner_activity', 'actor_delete'], true) || $delivery['event_id'] !== null) {
        throw new RuntimeException('The delivery is not an owner activity.');
    }
    $payload = (string)($delivery['payload_json'] ?? '');
    $document = bms_activitypub_decode_json_document($payload, bms_activitypub_publication_payload_max_bytes());
    $allowedTypes = $deliveryType === 'actor_delete' ? ['Delete'] : ['Follow', 'Undo', 'Like', 'Announce'];
    $ofActor = $deliveryType === 'owner_activity' && bms_activitypub_is_actor_update($document);
    if (!in_array((string)($document['type'] ?? ''), $allowedTypes, true) && !$ofActor) {
        throw new RuntimeException('The owner activity type is not deliverable.');
    }
    if (!hash_equals((string)($document['id'] ?? ''), (string)$delivery['activity_uri'])) {
        throw new RuntimeException('The owner delivery payload identity changed.');
    }
    if ($deliveryType === 'actor_delete') {
        $retirement = bms_activitypub_actor_retirement();
        $objectUri = is_array($document['object'] ?? null)
            ? trim((string)($document['object']['id'] ?? ''))
            : trim((string)($document['object'] ?? ''));
        if (!is_array($retirement)
            || !hash_equals((string)$retirement['delete_activity_uri'], (string)$delivery['activity_uri'])
            || !hash_equals((string)$retirement['actor_uri'], $objectUri)) {
            throw new RuntimeException('The Actor Delete delivery does not match the durable retired identity.');
        }
    }
    $url = (string)$delivery['inbox_url'];
    $mode = (string)($delivery['signature_mode'] ?? 'legacy') === 'rfc9421' ? 'rfc9421' : 'legacy';
    $send = static function (string $signatureMode) use ($url, $payload, $key, $transport, $resolver): array {
        return bms_activitypub_http_request($url, [
            'method' => 'POST', 'body' => $payload,
            'headers' => bms_activitypub_sign_outbound_request('POST', $url, $payload, $key, $signatureMode),
            'max_bytes' => 262144, 'max_redirects' => 0,
        ], $transport, $resolver);
    };
    $response = $send($mode);
    if ($mode === 'rfc9421' && in_array((int)($response['status'] ?? 0), [400, 401, 403], true)) {
        $response = $send('legacy');
        $response['signature_fallback'] = 'legacy';
    }
    return $response;
}

/** Whether $document is an Update of the owner's own account (bms_activitypub_announce_actor()). */
function bms_activitypub_is_actor_update(array $document): bool
{
    return ($document['type'] ?? '') === 'Update' && is_array($document['object'] ?? null) && ($document['object']['id'] ?? '') === bms_activitypub_actor_url();
}

/** The type of the activity a delivery sends. */
function bms_activitypub_delivery_activity_type(array $delivery): string
{
    $document = json_decode((string)($delivery['payload_json'] ?? ''), true, bms_activitypub_json_max_depth());
    return is_array($document) ? (string)($document['type'] ?? '') : '';
}

/**
 * Why a delivery of one of the owner's actions, or of an answer to a
 * follower, is not to be sent any more, or '' when it still is:
 * - a Follow, a Like or an Announce that was taken back or answered since;
 * - an Undo of something the owner did again since;
 * - an Accept or a Reject that isn't the follower's current answer.
 */
function bms_activitypub_outdated_reason(array $delivery): string
{
    $row = static function (string $sql) use ($delivery): bool {
        $stmt = bms_db()->prepare($sql . ' LIMIT 1');
        $stmt->execute(['activity_uri' => (string)$delivery['activity_uri']]);
        return $stmt->fetchColumn() !== false;
    };
    $type = bms_activitypub_delivery_activity_type($delivery);
    if ((string)$delivery['delivery_type'] === 'follower_response') {
        $current = $row('SELECT 1 FROM ' . bms_table('activitypub_followers') . ' WHERE response_activity_uri = :activity_uri AND state ' . ($type === 'Accept' ? "= 'accepted'" : "<> 'accepted'"));
        return $current ? '' : 'Not sent: a newer answer to the same follower replaced it.';
    }
    if ((string)$delivery['delivery_type'] !== 'owner_activity') {
        return '';
    }
    $current = match ($type) {
        'Follow' => $row('SELECT 1 FROM ' . bms_table('activitypub_following') . " WHERE follow_activity_uri = :activity_uri AND state IN ('pending', 'failed')"),
        'Like', 'Announce' => $row('SELECT 1 FROM ' . bms_table('activitypub_owner_interactions') . " WHERE current_activity_uri = :activity_uri AND state = 'active'"),
        'Undo' => $row('SELECT 1 FROM ' . bms_table('activitypub_owner_action_log') . ' l INNER JOIN ' . bms_table('activitypub_owner_interactions') . " i ON i.id = l.owner_interaction_id AND i.current_activity_uri = l.object_activity_uri WHERE l.activity_uri = :activity_uri AND i.state <> 'active'")
            || $row('SELECT 1 FROM ' . bms_table('activitypub_follow_log') . ' l INNER JOIN ' . bms_table('activitypub_following') . " f ON f.id = l.following_id AND f.follow_activity_uri = l.object_activity_uri WHERE l.activity_uri = :activity_uri AND f.state NOT IN ('pending', 'accepted')"),
        default => true,
    };
    return $current ? '' : ($type === 'Undo' ? 'Not sent: you did this again since.' : 'Not sent: it was taken back or answered already.');
}

function bms_activitypub_mark_owner_delivery_result(array $delivery, string $state, string $error = ''): void
{
    $activityUri = (string)$delivery['activity_uri'];
    $counts = bms_db()->prepare("SELECT SUM(CASE WHEN status IN ('pending', 'retry', 'processing') THEN 1 ELSE 0 END) AS unfinished_count, SUM(CASE WHEN status = 'dead' THEN 1 ELSE 0 END) AS dead_count, SUM(CASE WHEN status = 'cancelled' THEN 1 ELSE 0 END) AS cancelled_count, SUM(CASE WHEN status = 'delivered' THEN 1 ELSE 0 END) AS delivered_count, SUM(CASE WHEN status = 'superseded' THEN 1 ELSE 0 END) AS superseded_count, MAX(CASE WHEN status IN ('dead', 'cancelled') THEN last_error ELSE NULL END) AS terminal_error FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'owner_activity' AND event_id IS NULL AND activity_uri = :activity_uri");
    $counts->execute(['activity_uri' => $activityUri]);
    $aggregate = $counts->fetch() ?: [];
    $unfinished = (int)($aggregate['unfinished_count'] ?? 0);
    $dead = (int)($aggregate['dead_count'] ?? 0);
    $cancelled = (int)($aggregate['cancelled_count'] ?? 0);
    $delivered = (int)($aggregate['delivered_count'] ?? 0);
    $state = $unfinished > 0
        ? 'queued'
        : ($dead > 0
            ? ($delivered > 0 ? 'partial_failed' : 'failed')
            : ($cancelled > 0 ? ($delivered > 0 ? 'partial_cancelled' : 'cancelled')
                : ($delivered < 1 && ($state === 'superseded' || (int)($aggregate['superseded_count'] ?? 0) > 0) ? 'superseded' : 'delivered')));
    $error = trim((string)($aggregate['terminal_error'] ?? $error));
    $stmt = bms_db()->prepare('UPDATE ' . bms_table('activitypub_owner_action_log') . ' SET state = :state, updated_at = UTC_TIMESTAMP() WHERE activity_uri = :activity_uri');
    bms_activitypub_execute($stmt, ['state' => $state, 'activity_uri' => $activityUri]);
    $follow = bms_db()->prepare('UPDATE ' . bms_table('activitypub_follow_log') . ' SET state = :state, updated_at = UTC_TIMESTAMP() WHERE activity_uri = :activity_uri');
    bms_activitypub_execute($follow, ['state' => $state, 'activity_uri' => $activityUri]);
    $interaction = bms_db()->prepare('UPDATE ' . bms_table('activitypub_owner_interactions') . ' i INNER JOIN ' . bms_table('activitypub_owner_action_log') . ' l ON l.owner_interaction_id = i.id SET i.last_error = :last_error, i.updated_at = UTC_TIMESTAMP() WHERE l.activity_uri = :activity_uri');
    bms_activitypub_execute($interaction, ['last_error' => in_array($state, ['failed', 'partial_failed', 'cancelled', 'partial_cancelled'], true) ? bms_text_substr($error, 0, 1000) : null, 'activity_uri' => $activityUri]);
    if (in_array($state, ['failed', 'cancelled'], true)) {
        // A follow that was answered, ended or made again since stays as it is.
        $following = bms_db()->prepare("UPDATE " . bms_table('activitypub_following') . " f INNER JOIN " . bms_table('activitypub_follow_log') . " l ON l.following_id = f.id SET f.state = CASE WHEN l.activity_type = 'Follow' THEN 'failed' ELSE f.state END, f.state_changed_at = CASE WHEN l.activity_type = 'Follow' THEN UTC_TIMESTAMP() ELSE f.state_changed_at END, f.last_error = :last_error, f.updated_at = UTC_TIMESTAMP() WHERE l.activity_uri = :activity_uri AND ((l.activity_type = 'Follow' AND f.follow_activity_uri = l.activity_uri AND f.state = 'pending') OR (l.activity_type = 'Undo' AND f.follow_activity_uri = l.object_activity_uri AND f.state = 'removed'))");
        bms_activitypub_execute($following, ['last_error' => bms_text_substr($error, 0, 1000), 'activity_uri' => $activityUri]);
    }
}

function bms_activitypub_run_owner_deliveries(int $limit = 20, ?callable $transport = null, ?callable $resolver = null, ?callable $fetcher = null, ?BmsActivityPubDeliveryRun $run = null, float $seconds = BmsActivityPubDeliveryRun::SECONDS): array
{
    $retirement = bms_activitypub_actor_retirement();
    $retiredDelivery = is_array($retirement);
    if (!bms_activitypub_runs_deliveries() && !$retiredDelivery) {
        return ['ok' => true, 'count' => 0, 'message' => 'ActivityPub owner activity delivery is paused or suspended.'];
    }
    $key = bms_activitypub_active_signing_key(true);
    if (!is_array($key)) {
        return ['ok' => false, 'count' => 0, 'message' => 'Owner activities are waiting for an active signing key.'];
    }
    $delivered = bms_activitypub_run_deliveries($retiredDelivery ? 'actor_delete' : 'owner_activity', $limit, $run ?? new BmsActivityPubDeliveryRun(),
        static function (array $row) use ($key, $transport, $resolver): array {
            // A take-back that waits is sent whatever came after it.
            $outdated = bms_activitypub_delivery_activity_type($row) !== 'Undo' ? bms_activitypub_outdated_reason($row) : '';
            if ($outdated !== '') {
                bms_activitypub_supersede_delivery($row, $outdated);
                return ['superseded' => $outdated];
            }
            $document = json_decode((string)$row['payload_json'], true, bms_activitypub_json_max_depth());
            if (is_array($document) && bms_activitypub_is_actor_update($document)) {
                $row = bms_activitypub_actor_update_to_send($row, $document);
                if (isset($row['superseded']) || isset($row['waits'])) {
                    return $row;
                }
            }
            return bms_activitypub_deliver_owner_row($row, $key, $transport, $resolver);
        },
        static fn(array $row) => bms_activitypub_mark_owner_delivery_result($row, ''), $fetcher, $resolver, $seconds);
    if ($retiredDelivery && is_array($retirement)) {
        $pending = bms_db()->prepare("SELECT COUNT(*) FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'actor_delete' AND activity_uri = :activity_uri AND status IN ('pending', 'retry', 'processing')");
        $pending->execute(['activity_uri' => (string)$retirement['delete_activity_uri']]);
        if ((int)$pending->fetchColumn() === 0) {
            $complete = bms_db()->prepare("UPDATE " . bms_table('activitypub_local_actor_lifecycle') . " SET delivery_completed_at = COALESCE(delivery_completed_at, UTC_TIMESTAMP()), updated_at = UTC_TIMESTAMP() WHERE id = :id");
            $complete->execute(['id' => (int)$retirement['id']]);
        }
    }
    return ['ok' => true, 'count' => $delivered, 'message' => $delivered > 0 ? 'Delivered ' . $delivered . ' owner activit' . ($delivered === 1 ? 'y' : 'ies') . '.' : 'No owner activities were delivered.'];
}
