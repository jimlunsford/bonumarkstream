<?php

require_once __DIR__ . '/database.php';

function bms_activitypub_queue_summary(): array
{
    $rows = bms_db()->query("SELECT delivery_type, status, COUNT(*) AS total, MIN(available_at) AS oldest_available_at, MAX(updated_at) AS latest_updated_at FROM " . bms_table('activitypub_deliveries') . ' GROUP BY delivery_type, status ORDER BY delivery_type, status');
    return $rows ? ($rows->fetchAll() ?: []) : [];
}

/**
 * The deliveries of every kind that wait, failed or were cancelled, the last
 * changed first, and the changes of the owner's profile that weren't sent
 * because the Profile is private: no other list shows those with the reason.
 */
function bms_activitypub_operational_delivery_rows(int $limit = 200, int $offset = 0): array
{
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $rows = bms_db()->prepare("SELECT * FROM " . bms_table('activitypub_deliveries') . " WHERE status IN ('pending', 'retry', 'processing', 'dead', 'cancelled') OR (status = 'superseded' AND last_error = :profile) ORDER BY updated_at DESC, id DESC LIMIT " . $limit . ' OFFSET ' . $offset);
    $rows->execute(['profile' => BMS_ACTIVITYPUB_PROFILE_PRIVATE]);
    return $rows->fetchAll() ?: [];
}

/**
 * The deliveries that need a look, each with its issue_code. No two can be the
 * same one: dedupe_key is unique.
 */
function bms_activitypub_queue_issues(int $limit = 200): array
{
    $limit = max(1, min(500, $limit));
    $sql = "SELECT d.id, d.delivery_type, d.status, d.event_id, d.activity_uri, d.inbox_url,
        CASE
          WHEN d.status = 'processing' AND d.last_attempt_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) THEN 'stale_processing'
          WHEN d.delivery_type = 'publication' AND d.event_id IS NULL THEN 'publication_missing_event'
          WHEN d.delivery_type = 'publication' AND e.id IS NULL THEN 'orphaned_publication_event'
          WHEN d.delivery_type = 'publication' AND (NOT (d.activity_uri <=> e.activity_uri) OR NOT (d.object_uri <=> e.object_uri) OR NOT (d.publication_generation <=> e.publication_generation)) THEN 'publication_identity_mismatch'
          WHEN d.delivery_type <> 'publication' AND d.event_id IS NOT NULL THEN 'unexpected_event_link'
          WHEN d.payload_json IS NULL OR JSON_VALID(d.payload_json) = 0 THEN 'invalid_payload'
          WHEN d.activity_uri IS NULL OR d.activity_uri = '' THEN 'missing_activity_identity'
          WHEN d.inbox_url NOT LIKE 'https://%' THEN 'unsafe_inbox_url'
          ELSE NULL
        END AS issue_code
      FROM " . bms_table('activitypub_deliveries') . " d
      LEFT JOIN " . bms_table('activitypub_publication_events') . " e ON e.id = d.event_id
      HAVING issue_code IS NOT NULL
      ORDER BY d.id ASC LIMIT " . $limit;
    $rows = bms_db()->query($sql);
    return $rows ? ($rows->fetchAll() ?: []) : [];
}

function bms_activitypub_validate_delivery_for_retry(array $row): bool
{
    $type = (string)($row['delivery_type'] ?? '');
    if (!in_array($type, ['publication', 'follower_response', 'owner_activity', 'actor_delete'], true)
        || !bms_activitypub_delivery_url_is_structurally_safe((string)($row['inbox_url'] ?? ''))
        || ($type === 'publication') !== ((int)($row['event_id'] ?? 0) > 0)) {
        return false;
    }
    try {
        $document = bms_activitypub_decode_json_document((string)($row['payload_json'] ?? ''), bms_activitypub_publication_payload_max_bytes());
    } catch (Throwable $e) {
        return false;
    }
    if (!hash_equals((string)($row['activity_uri'] ?? ''), (string)($document['id'] ?? ''))) {
        return false;
    }
    if ($type === 'publication') {
        $event = bms_activitypub_publication_event((int)$row['event_id']);
        return is_array($event)
            && hash_equals((string)$event['activity_uri'], (string)$row['activity_uri'])
            && hash_equals((string)$event['object_uri'], (string)$row['object_uri'])
            && (int)$event['publication_generation'] === (int)$row['publication_generation']
            && hash_equals((string)$event['payload_json'], (string)$row['payload_json']);
    }
    $allowed = $type === 'follower_response' ? ['Accept', 'Reject'] : ($type === 'actor_delete' ? ['Delete'] : ['Follow', 'Undo', 'Like', 'Announce']);
    if (!in_array((string)($document['type'] ?? ''), $allowed, true) && !($type === 'owner_activity' && bms_activitypub_is_actor_update($document))) {
        return false;
    }
    if ($type === 'actor_delete') {
        $retirement = bms_activitypub_actor_retirement();
        $objectUri = is_array($document['object'] ?? null) ? (string)($document['object']['id'] ?? '') : (string)($document['object'] ?? '');
        return is_array($retirement)
            && hash_equals((string)$retirement['delete_activity_uri'], (string)$row['activity_uri'])
            && hash_equals((string)$retirement['actor_uri'], $objectUri);
    }
    return true;
}

function bms_activitypub_sync_delivery_parent(array $row): void
{
    if ((string)($row['delivery_type'] ?? '') === 'publication' && (int)($row['event_id'] ?? 0) > 0) {
        bms_activitypub_update_publication_event_status((int)$row['event_id']);
    } elseif ((string)($row['delivery_type'] ?? '') === 'owner_activity') {
        bms_activitypub_mark_owner_delivery_result($row, 'queued', (string)($row['last_error'] ?? ''));
    }
}

function bms_activitypub_recover_stale_processing(): int
{
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', available_at = UTC_TIMESTAMP(), last_error = 'Recovered from stale processing state.', updated_at = UTC_TIMESTAMP() WHERE status = 'processing' AND last_attempt_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE) AND (:retired = 0 OR delivery_type = 'actor_delete')");
    $stmt->execute(['retired' => bms_activitypub_actor_is_retired() ? 1 : 0]);
    return $stmt->rowCount();
}

function bms_activitypub_retry_delivery(int $deliveryId): bool
{
    if ($deliveryId < 1) {
        return false;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = :id LIMIT 1');
    $stmt->execute(['id' => $deliveryId]);
    $row = $stmt->fetch();
    if (!is_array($row) || !in_array((string)$row['status'], ['dead', 'retry'], true)) {
        return false;
    }
    $type = (string)$row['delivery_type'];
    if ((!bms_activitypub_enabled() && !bms_activitypub_actor_is_retired())
        || (bms_activitypub_actor_is_retired() && $type !== 'actor_delete')) {
        return false;
    }
    if (!bms_activitypub_validate_delivery_for_retry($row)) {
        return false;
    }
    bms_activitypub_require_sendable_delivery($deliveryId);
    $update = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', attempt_count = 0, available_at = UTC_TIMESTAMP(), last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('dead', 'retry')");
    if (bms_activitypub_execute($update, ['id' => $deliveryId]) !== 1) {
        return false;
    }
    if ($type === 'owner_activity') {
        // A follow whose request failed waits for its answer again.
        bms_activitypub_execute(bms_db()->prepare('UPDATE ' . bms_table('activitypub_following') . " SET state = 'pending', last_error = NULL, state_changed_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE follow_activity_uri = :activity_uri AND state = 'failed'"), ['activity_uri' => (string)$row['activity_uri']]);
    }
    bms_activitypub_sync_delivery_parent($row);
    return true;
}

/**
 * Send every failed delivery again that is still right to send, each as
 * bms_activitypub_retry_delivery() does, for up to $seconds. One that is out
 * of date is superseded instead.
 *
 * @return array{queued:int,outdated:int,left:int}
 */
function bms_activitypub_retry_failed_deliveries(float $seconds = 15.0): array
{
    $ends = microtime(true) + $seconds;
    $queued = 0;
    $outdated = 0;
    $last = 0;
    $next = bms_db()->prepare('SELECT id FROM ' . bms_table('activitypub_deliveries') . " WHERE status = 'dead' AND id > :last ORDER BY id ASC LIMIT 1");
    while (microtime(true) < $ends) {
        $next->execute(['last' => $last]);
        $last = (int)$next->fetchColumn();
        if ($last < 1) {
            break;
        }
        try {
            $queued += bms_activitypub_retry_delivery($last) ? 1 : 0;
        } catch (RuntimeException $e) {
            if ($e instanceof PDOException) {
                throw $e;
            }
            $outdated++;
        }
    }
    $left = bms_db()->query('SELECT COUNT(*) FROM ' . bms_table('activitypub_deliveries') . " WHERE status = 'dead'");
    return ['queued' => $queued, 'outdated' => $outdated, 'left' => $left ? (int)$left->fetchColumn() : 0];
}

function bms_activitypub_cancel_delivery(int $deliveryId): bool
{
    if ($deliveryId < 1) {
        return false;
    }
    $select = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = :id LIMIT 1');
    $select->execute(['id' => $deliveryId]);
    $row = $select->fetch();
    if (!is_array($row) || (string)$row['delivery_type'] === 'actor_delete') {
        return false;
    }
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'cancelled', last_error = 'Permanently cancelled by the site owner.', updated_at = UTC_TIMESTAMP() WHERE id = :id AND delivery_type <> 'actor_delete' AND status IN ('pending', 'retry', 'processing', 'dead')");
    $stmt->execute(['id' => $deliveryId]);
    if ($stmt->rowCount() === 1) {
        bms_activitypub_sync_delivery_parent($row);
        return true;
    }
    return false;
}

function bms_activitypub_reconcile_queue(): array
{
    $issues = bms_activitypub_queue_issues(500);
    $cancelled = 0;
    $recovered = bms_activitypub_recover_stale_processing();
    if (bms_activitypub_actor_is_retired()) {
        $retiredWork = bms_db()->query("SELECT id FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type <> 'actor_delete' AND status IN ('pending', 'retry', 'processing', 'dead') ORDER BY id ASC LIMIT 500");
        foreach ($retiredWork ? ($retiredWork->fetchAll() ?: []) : [] as $row) {
            $cancelled += bms_activitypub_cancel_delivery((int)$row['id']) ? 1 : 0;
        }
    }
    foreach ($issues as $issue) {
        if (!in_array((string)$issue['issue_code'], ['publication_missing_event', 'orphaned_publication_event', 'publication_identity_mismatch', 'unexpected_event_link', 'invalid_payload', 'missing_activity_identity', 'unsafe_inbox_url'], true)) {
            continue;
        }
        if ((string)$issue['delivery_type'] === 'actor_delete') {
            continue;
        }
        $select = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = :id LIMIT 1');
        $select->execute(['id' => (int)$issue['id']]);
        $row = $select->fetch();
        if (!is_array($row)) {
            continue;
        }
        $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'cancelled', last_error = :error, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('pending', 'retry', 'processing', 'dead')");
        $stmt->execute(['error' => 'Queue reconciliation: ' . (string)$issue['issue_code'] . '.', 'id' => (int)$issue['id']]);
        if ($stmt->rowCount() === 1) {
            $cancelled++;
            bms_activitypub_sync_delivery_parent($row);
        }
    }
    return ['recovered' => $recovered, 'cancelled' => $cancelled, 'remaining_issues' => count(bms_activitypub_queue_issues(500))];
}

/** How long the record of a delivery that was sent, or that was not to be sent any more, is kept, in days. */
function bms_activitypub_delivery_retention_days(): int
{
    return 30;
}

/**
 * Remove the records of deliveries that were sent or superseded longer ago
 * than the retention period, at most $limit in a run, the oldest first. One
 * that failed or was cancelled stays, and so does one that waits. Returns how
 * many were removed.
 */
function bms_activitypub_prune_deliveries(int $limit = 1000): int
{
    $stmt = bms_db()->prepare('DELETE FROM ' . bms_table('activitypub_deliveries') . " WHERE status IN ('delivered', 'superseded') AND updated_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL " . bms_activitypub_delivery_retention_days() . ' DAY) ORDER BY id ASC LIMIT ' . max(1, min(10000, $limit)));
    $stmt->execute();
    return $stmt->rowCount();
}

function bms_activitypub_cleanup_remote_cache(int $limit = 200): array
{
    $limit = max(1, min(1000, $limit));
    $pdo = bms_db();
    $ownsTransaction = !$pdo->inTransaction();
    $savepoint = 'bms_remote_cache_' . bin2hex(random_bytes(8));
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    } else {
        $pdo->exec('SAVEPOINT ' . $savepoint);
    }
    try {
        // Cleared rows are no longer work: do not refresh their timestamps or
        // let them consume the bounded clearing allowance on every call.
        $blockedFrom = bms_table('activitypub_remote_objects') . " o
            LEFT JOIN " . bms_table('activitypub_blocks') . " b ON b.block_type = 'actor' AND b.block_value = o.actor_uri";
        $needsClearing = "(o.lifecycle_state = 'blocked' AND (OCTET_LENGTH(o.content_html) > 0 OR OCTET_LENGTH(o.content_text) > 0 OR CAST(o.metadata_json AS BINARY) <> CAST('{}' AS BINARY)))
            OR (o.lifecycle_state = 'active' AND b.id IS NOT NULL)";
        $clearCandidates = $pdo->query('SELECT o.id FROM ' . $blockedFrom . ' WHERE ' . $needsClearing . ' ORDER BY o.id ASC LIMIT ' . $limit);
        $clearIds = array_map('intval', $clearCandidates->fetchAll(PDO::FETCH_COLUMN));
        $cleared = 0;
        if ($clearIds !== []) {
            // Limit locking writes to selected IDs and recheck current block state.
            $blocked = $pdo->prepare('UPDATE ' . $blockedFrom . "
                SET o.lifecycle_state = 'blocked', o.content_html = '', o.content_text = '', o.metadata_json = '{}', o.updated_at = UTC_TIMESTAMP()
                WHERE o.id IN (" . implode(',', array_fill(0, count($clearIds), '?')) . ') AND (' . $needsClearing . ')');
            $blocked->execute($clearIds);
            $cleared = $blocked->rowCount();
        }

        // Use the same exclusions for candidate selection and the final DELETE.
        // A clearing limit must never make a blocked actor's active object disposable.
        $from = bms_table('activitypub_remote_objects') . " o
            LEFT JOIN " . bms_table('activitypub_following') . " f ON f.remote_actor_id = o.remote_actor_id AND f.state = 'accepted'
            LEFT JOIN " . bms_table('activitypub_owner_interactions') . " i ON i.target_object_uri = o.object_uri
            LEFT JOIN " . bms_table('activitypub_reply_targets') . " r ON r.remote_object_id = o.id
            LEFT JOIN " . bms_table('activitypub_blocks') . " b ON b.block_type = 'actor' AND b.block_value = o.actor_uri";
        $eligible = "o.lifecycle_state = 'active' AND o.expires_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 30 DAY)
            AND f.id IS NULL AND i.id IS NULL AND r.post_id IS NULL AND b.id IS NULL";
        $candidates = $pdo->query('SELECT o.id FROM ' . $from . ' WHERE ' . $eligible . ' ORDER BY o.id ASC LIMIT ' . $limit);
        $ids = array_values(array_unique(array_filter(array_map('intval', $candidates ? ($candidates->fetchAll(PDO::FETCH_COLUMN) ?: []) : []))));
        $removed = 0;
        if ($ids !== []) {
            // InnoDB's DELETE reads current state, not the earlier SELECT's
            // repeatable-read snapshot. Recheck blocks, references and expiry
            // here so a protection committed between the two statements wins.
            $purge = $pdo->prepare('DELETE o FROM ' . $from . ' WHERE o.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ') AND ' . $eligible);
            $purge->execute($ids);
            $removed = $purge->rowCount();
        }
        $result = ['blocked_content_cleared' => $cleared, 'unreferenced_objects_removed' => $removed];
        if ($ownsTransaction) {
            $pdo->commit();
        } else {
            $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
        }
        return $result;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            if ($ownsTransaction) {
                $pdo->rollBack();
            } else {
                $pdo->exec('ROLLBACK TO SAVEPOINT ' . $savepoint);
                $pdo->exec('RELEASE SAVEPOINT ' . $savepoint);
            }
        }
        throw $e;
    }
}
