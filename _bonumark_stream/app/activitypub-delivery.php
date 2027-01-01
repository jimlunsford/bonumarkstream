<?php

/**
 * Durable local publication activities and outbound delivery.
 *
 * The local publication transition is recorded before any remote request is
 * attempted. Only the scheduled worker performs network I/O.
 */

require_once __DIR__ . '/database.php';

function bms_activitypub_publication_payload_max_bytes(): int
{
    return 5242880;
}

/**
 * Why a Create or an Update is not sent any more, as Admin's list of
 * deliveries says it (bms_activitypub_activity_to_send()).
 */
const BMS_ACTIVITYPUB_POST_NOT_PUBLISHED = 'Not sent: the post is no longer published.';
const BMS_ACTIVITYPUB_POST_PUBLISHED_ANEW = 'Not sent: the post was withdrawn, then published again as a new one.';
/** Why a delivery to a profile the owner blocked since is not sent. */
const BMS_ACTIVITYPUB_RECIPIENT_BLOCKED = 'Not sent: you blocked who it was for.';

function bms_activitypub_find_stream_post(int $postId): ?array
{
    if ($postId < 1 || !bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('posts') . " WHERE id = :id AND post_type = 'stream' LIMIT 1");
    $stmt->execute(['id' => $postId]);
    $row = $stmt->fetch();
    return is_array($row) ? bms_database_row_to_content_page($row) : null;
}

function bms_activitypub_local_object(int $postId): ?array
{
    if ($postId < 1 || !bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = :post_id ORDER BY publication_generation DESC, id DESC LIMIT 1');
    $stmt->execute(['post_id' => $postId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_activitypub_local_object_generation(int $postId, int $generation): ?array
{
    if ($postId < 1 || $generation < 1 || !bms_is_installed()) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = :post_id AND publication_generation = :generation LIMIT 1');
    $stmt->execute(['post_id' => $postId, 'generation' => $generation]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

/**
 * Whether what was stored for publication generation $generation of post
 * $postId may still be served: the post is a published Stream Post, and
 * $generation is its newest generation, which no Delete has ended. An
 * activity or an object stored for any other generation, or for a post that
 * is no longer published, is gone.
 */
function bms_activitypub_generation_is_live(int $postId, int $generation): bool
{
    if ($postId < 1 || $generation < 1 || !is_array(bms_activitypub_find_published_stream_post($postId))) {
        return false;
    }
    $localObject = bms_activitypub_local_object($postId);
    return is_array($localObject)
        && (int)($localObject['publication_generation'] ?? 0) === $generation
        && trim((string)($localObject['deleted_at'] ?? '')) === '';
}

/**
 * The object a live publication generation serves, at its object address
 * and in each Create and Update stored for it: the post as it renders now,
 * with its text, its address and its pictures' descriptions. So a change
 * withdraws what it replaced, also one that sent no Update, as while
 * ActivityPub was paused. Null when the post is not published.
 */
function bms_activitypub_live_object(int $postId, array $localObject): ?array
{
    $post = bms_activitypub_find_published_stream_post($postId);
    if (!is_array($post)) {
        return null;
    }
    $objectUri = trim((string)($localObject['object_uri'] ?? ''));
    $publishedAt = trim((string)($localObject['published_at'] ?? ''));
    $object = bms_activitypub_post_object(array_replace($post, array_filter([
        'activitypub_object_uri' => $objectUri,
        'activitypub_publication_generation' => max(1, (int)($localObject['publication_generation'] ?? 1)),
        'published_at' => $publishedAt,
    ], static fn($value): bool => $value !== '')), null, false);
    if ($objectUri !== '') {
        $object['id'] = $objectUri;
    }
    return $object;
}

/**
 * A stored activity as it is served while its generation is live: a Create
 * or an Update carries the generation's current object
 * (bms_activitypub_live_object()) in place of the one it was sent with, so
 * an edit withdraws the text it replaced from every activity. Any other
 * activity is served as stored.
 */
function bms_activitypub_served_activity(array $document, array $event): array
{
    if (!in_array((string)($document['type'] ?? ''), ['Create', 'Update'], true)) {
        return $document;
    }
    $postId = (int)($event['post_id'] ?? 0);
    $localObject = bms_activitypub_local_object_generation($postId, (int)($event['publication_generation'] ?? 0));
    $object = is_array($localObject) ? bms_activitypub_live_object($postId, $localObject) : null;
    if (is_array($object)) {
        $document['@context'] = bms_activitypub_object_context($object);
        $document['cc'] = $object['cc'];
        $document['object'] = array_diff_key($object, ['@context' => true]);
    }
    return $document;
}

function bms_activitypub_highest_publication_generation(PDO $pdo, int $postId): int
{
    if ($postId < 1) {
        return 0;
    }
    $local = $pdo->prepare('SELECT COALESCE(MAX(publication_generation), 0) FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = :post_id');
    $local->execute(['post_id' => $postId]);
    $highest = max(0, (int)$local->fetchColumn());
    $generationColumn = $pdo->query('SHOW COLUMNS FROM ' . bms_table('activitypub_publication_events') . " LIKE 'publication_generation'");
    if ($generationColumn && $generationColumn->fetch()) {
        $events = $pdo->prepare("SELECT COALESCE(MAX(publication_generation), 0) FROM " . bms_table('activitypub_publication_events') . " WHERE post_id = :post_id AND status <> 'observed'");
        $events->execute(['post_id' => $postId]);
        $highest = max($highest, (int)$events->fetchColumn());
    }
    return $highest;
}

function bms_activitypub_record_permalink_alias(PDO $pdo, int $postId, string $previousSlug, string $currentSlug): void
{
    $previousSlug = bms_slugify($previousSlug);
    $currentSlug = bms_slugify($currentSlug);
    if ($postId < 1 || $previousSlug === $currentSlug
        || !bms_database_table_exists($pdo, bms_table('activitypub_permalink_aliases'))) {
        return;
    }

    $stmt = $pdo->prepare('INSERT IGNORE INTO ' . bms_table('activitypub_permalink_aliases') . ' (post_id, slug, created_at) VALUES (:post_id, :slug, UTC_TIMESTAMP())');
    $stmt->execute(['post_id' => $postId, 'slug' => $previousSlug]);
}

function bms_activitypub_permalink_alias_target(string $slug): string
{
    $slug = trim($slug);
    if ($slug === '' || !bms_is_installed()) {
        return '';
    }
    $slug = bms_slugify($slug);

    try {
        $pdo = bms_db();
        if (!bms_database_table_exists($pdo, bms_table('activitypub_permalink_aliases'))) {
            return '';
        }
        $stmt = $pdo->prepare('SELECT p.slug FROM ' . bms_table('activitypub_permalink_aliases') . ' a INNER JOIN ' . bms_table('posts') . " p ON p.id = a.post_id WHERE a.slug = :slug AND p.post_type = 'stream' AND p.status = 'published' LIMIT 1");
        $stmt->execute(['slug' => $slug]);
        $currentSlug = trim((string)($stmt->fetchColumn() ?: ''));
        if ($currentSlug === '') {
            return '';
        }
        $currentSlug = bms_slugify($currentSlug);
        if ($currentSlug === $slug) {
            return '';
        }
        return bms_stream_url($currentSlug);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_activitypub_permalink_alias_target', $e);
        return '';
    }
}

function bms_activitypub_local_tombstone_document(array $localObject, bool $includeContext = true): array
{
    $document = [
        'id' => (string)$localObject['object_uri'],
        'type' => 'Tombstone',
        'formerType' => (string)($localObject['object_type'] ?? 'Note'),
        'deleted' => bms_activitypub_datetime((string)($localObject['deleted_at'] ?? '')),
    ];
    if ($document['deleted'] === '') {
        unset($document['deleted']);
    }
    return $includeContext ? ['@context' => bms_activitypub_context()] + $document : $document;
}

function bms_activitypub_publication_activity_type(string $eventType): string
{
    return match (strtolower(trim($eventType))) {
        'published' => 'Create',
        'updated' => 'Update',
        'unpublished', 'deleted' => 'Delete',
        default => '',
    };
}

function bms_activitypub_delivery_url_is_structurally_safe(string $url): bool
{
    $parts = parse_url(trim($url));
    return is_array($parts)
        && strtolower((string)($parts['scheme'] ?? '')) === 'https'
        && trim((string)($parts['host'] ?? '')) !== ''
        && !isset($parts['user']) && !isset($parts['pass']) && !isset($parts['fragment'])
        && strlen($url) <= 2048 && preg_match('/[\x00-\x20\x7f]/', $url) !== 1;
}

function bms_activitypub_actor_advertises_rfc9421(array $actor): bool
{
    $document = $actor['document'] ?? null;
    if (!is_array($document)) {
        $document = json_decode((string)($actor['document_json'] ?? ''), true, bms_activitypub_json_max_depth());
    }
    if (!is_array($document)) {
        return false;
    }
    $candidates = [
        $document['signatureAlgorithms'] ?? null,
        $document['endpoints']['signatureAlgorithms'] ?? null,
        $document['capabilities']['httpMessageSignatures'] ?? null,
    ];
    foreach ($candidates as $candidate) {
        $values = is_array($candidate) ? $candidate : [$candidate];
        foreach ($values as $value) {
            $value = strtolower(trim((string)$value));
            if (in_array($value, ['rfc9421', 'http-message-signatures', 'signature-input'], true)) {
                return true;
            }
        }
    }
    return false;
}

/**
 * What one run of the deliveries knows of the servers it asked: the ones that
 * didn't answer, and how long it has been going.
 */
final class BmsActivityPubDeliveryRun
{
    /** How long a run goes on starting deliveries, in seconds. */
    public const SECONDS = 25.0;

    private float $began;
    /** @var array<string,true> */
    private array $unanswered = [];

    public function __construct()
    {
        $this->began = microtime(true);
    }

    /** Whether the run may start something more: it is younger than $seconds. */
    public function hasTime(float $seconds = self::SECONDS): bool
    {
        return microtime(true) - $this->began < $seconds;
    }

    /** The server at $url didn't answer. */
    public function noAnswerFrom(string $url): void
    {
        $this->unanswered[bms_activitypub_actor_domain($url)] = true;
    }

    public function heardNothingFrom(string $url): bool
    {
        return isset($this->unanswered[bms_activitypub_actor_domain($url)]);
    }

    /**
     * SQL that leaves out the addresses in $column on a server that didn't
     * answer, and its parameters.
     *
     * @return array{sql:string,params:array<string,string>}
     */
    public function answeringSql(string $column): array
    {
        $sql = '';
        $params = [];
        foreach (array_keys($this->unanswered) as $index => $host) {
            foreach (['/', ':'] as $place => $separator) {
                $sql .= ' AND ' . $column . ' NOT LIKE :unanswered' . $index . '_' . $place;
                $params['unanswered' . $index . '_' . $place] = 'https://' . addcslashes((string)$host, '\\%_') . $separator . '%';
            }
        }
        return ['sql' => $sql, 'params' => $params];
    }
}

/**
 * Whether $error says that another server didn't answer: it couldn't be
 * found or reached, or broke off. An answer it gave, or an error on this
 * site, is something else.
 */
function bms_activitypub_is_no_answer(Throwable $error): bool
{
    return $error instanceof BmsActivityPubSecurityException && $error->securityReason() === 'no_answer';
}

/**
 * The inbox a remote actor's deliveries go to, from its row: the shared inbox
 * of its server when that is on the same host as the actor's own inbox, so
 * one delivery reaches everyone there, and its own inbox otherwise. An actor
 * can name any address as a shared inbox, so one on another host is not used,
 * nor is one stored earlier.
 */
function bms_activitypub_actor_delivery_inbox(array $actor): string
{
    $own = trim((string)($actor['inbox_url'] ?? ''));
    $shared = trim((string)($actor['shared_inbox_url'] ?? ''));
    return $shared !== '' && $own !== '' && hash_equals(bms_activitypub_actor_domain($own), bms_activitypub_actor_domain($shared)) ? $shared : $own;
}

function bms_activitypub_publication_targets(int $postId = 0): array
{
    $stmt = bms_db()->query("SELECT a.id, a.actor_uri, a.inbox_url, a.shared_inbox_url, a.document_json FROM " . bms_table('activitypub_followers') . ' f INNER JOIN ' . bms_table('activitypub_remote_actors') . " a ON a.id = f.remote_actor_id WHERE f.state = 'accepted' ORDER BY a.id ASC");
    $actors = $stmt ? ($stmt->fetchAll() ?: []) : [];
    if ($postId > 0) {
        $replyTarget = bms_activitypub_reply_target_for_post($postId);
        if (is_array($replyTarget) && !bms_activitypub_actor_is_blocked((string)$replyTarget['actor_uri'])) {
            $actors[] = [
                'id' => (int)$replyTarget['remote_actor_id'],
                'actor_uri' => (string)$replyTarget['actor_uri'],
                'inbox_url' => (string)$replyTarget['inbox_url'],
                'shared_inbox_url' => (string)($replyTarget['shared_inbox_url'] ?? ''),
                'document_json' => (string)$replyTarget['document_json'],
            ];
        }
    }
    $groups = [];
    foreach ($actors as $actor) {
        if (!is_array($actor)) {
            continue;
        }
        $target = bms_activitypub_actor_delivery_inbox($actor);
        if (!bms_activitypub_delivery_url_is_structurally_safe($target)) {
            continue;
        }
        $key = hash('sha256', $target);
        if (!isset($groups[$key])) {
            $groups[$key] = ['inbox_url' => $target, 'actor_ids' => [], 'rfc9421' => true];
        }
        $groups[$key]['actor_ids'][] = (int)$actor['id'];
        $groups[$key]['rfc9421'] = !empty($groups[$key]['rfc9421']) && bms_activitypub_actor_advertises_rfc9421($actor);
    }
    return array_values($groups);
}

/** Why a delivery ended that was to go to an inbox its recipients no longer have. */
const BMS_ACTIVITYPUB_INBOX_CHANGED = 'Recipient inbox changed before delivery.';

/** Why one ended whose recipients are all deleted or have no inbox it could go to. */
const BMS_ACTIVITYPUB_NOBODY_LEFT = 'Not sent: nobody it was for is left at this address.';

/** What an edit that waits for its post (bms_activitypub_hold_edit()) has for a reason in Admin. */
const BMS_ACTIVITYPUB_EDIT_WAITS = 'Waiting: the post itself has not reached this server yet.';

/**
 * Where the post $postId itself, $objectUri, still waits for its next try when
 * the edit $eventId is queued: each inbox, and the time of that try. A follower whose
 * inbox is another one by now, as $targets has it
 * (bms_activitypub_publication_targets()), gets the post there, queued before
 * the edit is (bms_activitypub_reconcile_delivery_target()).
 *
 * @return array<string, string>
 */
function bms_activitypub_waiting_post_inboxes(int $postId, int $eventId, string $objectUri, array $targets): array
{
    $inboxes = [];
    foreach ($targets as $target) {
        $inboxes += array_fill_keys(array_map('intval', (array)$target['actor_ids']), (string)$target['inbox_url']);
    }
    $stmt = bms_db()->prepare('SELECT d.id, d.inbox_url, d.recipient_actor_ids_json, d.available_at, d.available_at > UTC_TIMESTAMP() AS is_later FROM ' . bms_table('activitypub_deliveries') . ' d INNER JOIN ' . bms_table('activitypub_publication_events') . " e ON e.id = d.event_id WHERE d.delivery_type = 'publication' AND d.status IN ('pending', 'retry') AND d.object_uri = :object_uri AND d.event_id < :event_id AND e.post_id = :post_id AND e.event_type = 'published' ORDER BY d.id + 0 ASC");
    $stmt->execute(['object_uri' => $objectUri, 'event_id' => $eventId, 'post_id' => $postId]);
    $waits = [];
    foreach ($stmt->fetchAll() ?: [] as $post) {
        $inbox = (string)$post['inbox_url'];
        $moved = array_filter(bms_activitypub_delivery_recipient_ids($post), static fn(int $actorId): bool => ($inboxes[$actorId] ?? $inbox) !== $inbox);
        if ($moved !== []) {
            // As it is by now, unless a run took it meanwhile.
            $select = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_deliveries') . " WHERE id = :id AND status IN ('pending', 'retry') FOR UPDATE");
            $select->execute(['id' => (int)$post['id']]);
            $row = $select->fetch();
            if (is_array($row) && bms_activitypub_reconcile_delivery_target($row) === null) {
                continue;
            }
        }
        if (!empty($post['is_later'])) {
            $waits[$inbox] ??= (string)$post['available_at'];
        }
    }
    return $waits;
}

/**
 * Queue an activity about a post for everyone who is to get it, one delivery
 * for each inbox. An edit is due where the post itself is tried next, if it
 * still waits there, and at once elsewhere.
 */
function bms_activitypub_queue_publication_fanout(int $eventId, int $generation, string $objectUri, string $activityUri, string $payload): int
{
    $eventStmt = bms_db()->prepare('SELECT post_id, event_type FROM ' . bms_table('activitypub_publication_events') . ' WHERE id = :id LIMIT 1');
    $eventStmt->execute(['id' => $eventId]);
    $event = (array)($eventStmt->fetch() ?: []);
    $postId = (int)($event['post_id'] ?? 0);
    $targets = bms_activitypub_publication_targets($postId);
    $isEdit = bms_activitypub_publication_activity_type((string)($event['event_type'] ?? '')) === 'Update';
    $waits = $isEdit ? bms_activitypub_waiting_post_inboxes($postId, $eventId, $objectUri, $targets) : [];
    $count = 0;
    foreach ($targets as $target) {
        $actorIds = array_values(array_unique(array_filter(array_map('intval', (array)$target['actor_ids']))));
        sort($actorIds, SORT_NUMERIC);
        $actorJson = json_encode($actorIds, JSON_UNESCAPED_SLASHES);
        $inboxUrl = (string)$target['inbox_url'];
        $dedupeKey = hash('sha256', "publication\n" . $eventId . "\n" . $inboxUrl);
        $stmt = bms_db()->prepare('INSERT IGNORE INTO ' . bms_table('activitypub_deliveries') . ' (delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, signature_mode, status, attempt_count, available_at, last_attempt_at, delivered_at, http_status, last_error, created_at, updated_at) VALUES (\'publication\', :event_id, :generation, :object_uri, :activity_uri, :payload_json, :dedupe_key, :inbox_url, :actor_ids, :signature_mode, :status, 0, COALESCE(:available_at, UTC_TIMESTAMP()), NULL, NULL, NULL, :last_error, UTC_TIMESTAMP(), UTC_TIMESTAMP())');
        $stmt->execute([
            'event_id' => $eventId,
            'generation' => $generation,
            'object_uri' => $objectUri,
            'activity_uri' => $activityUri,
            'payload_json' => $payload,
            'dedupe_key' => $dedupeKey,
            'inbox_url' => $inboxUrl,
            'actor_ids' => is_string($actorJson) ? $actorJson : '[]',
            'signature_mode' => !empty($target['rfc9421']) ? 'rfc9421' : 'legacy',
            'status' => isset($waits[$inboxUrl]) ? 'retry' : 'pending',
            'available_at' => $waits[$inboxUrl] ?? null,
            'last_error' => isset($waits[$inboxUrl]) ? BMS_ACTIVITYPUB_EDIT_WAITS : null,
        ]);
        $count += $stmt->rowCount() > 0 ? 1 : 0;
    }
    return $count;
}

/**
 * What $work, which makes a transaction of its own, returns. When the
 * database ends that transaction because it and another one wait for each
 * other, or asks for it to be tried again (MariaDB's error 1020), nothing of
 * it is stored, and $work runs again, a moment later.
 */
function bms_activitypub_retry_after_deadlock(callable $work): mixed
{
    for ($try = 1; ; $try++) {
        try {
            return $work();
        } catch (PDOException $e) {
            if ($try >= 10 || !in_array((int)($e->errorInfo[1] ?? 0), [1213, 1020], true)) {
                throw $e;
            }
            usleep(random_int(2000, 20000) * $try);
        }
    }
}

/**
 * Run $statement, which changes rows, with $values, and return how many it
 * changed. A delivery run and an action in Admin can change the same
 * deliveries at the same moment, and the database then ends one of the two:
 * that one runs again (bms_activitypub_retry_after_deadlock()). Inside a
 * transaction, which ends whole, that is for the one who opened it to do.
 */
function bms_activitypub_execute(PDOStatement $statement, array $values): int
{
    $run = static function () use ($statement, $values): int {
        $statement->execute($values);
        return $statement->rowCount();
    };
    return bms_db()->inTransaction() ? $run() : bms_activitypub_retry_after_deadlock($run);
}

/**
 * Store what a change to a Stream Post sends followers
 * (bms_activitypub_store_publication_transition()). Two posts published at
 * the same moment can wait for each other here, and the database then ends
 * one: that one is tried again. Inside a transaction, that is the caller's
 * to do.
 */
function bms_activitypub_record_actionable_publication_transition(array $transition): bool
{
    return bms_db()->inTransaction()
        ? bms_activitypub_store_publication_transition($transition)
        : bms_activitypub_retry_after_deadlock(static fn(): bool => bms_activitypub_store_publication_transition($transition));
}

/**
 * Store the Create, the Update or the Delete that a change to a Stream Post
 * sends followers, with its deliveries, in one transaction. A change is
 * announced once it is stored, so another one to the same post can be stored
 * before its turn comes: the post is read again here, and its row held, and
 * what is sent is the post as it is by then.
 *
 * - A Create or an Update is stored only while the post is published. When
 *   it was moved to Drafts or Trash, or deleted, before its turn came,
 *   nothing is stored that would send it again: its withdrawal sends the
 *   Delete.
 * - A Delete is stored only while the post is not published. When it was
 *   published again before the withdrawal's turn came, followers keep it.
 * - The Publish then finds followers' generation of the post still live. It
 *   stores an Update when the post differs from what they were sent, and
 *   nothing when it doesn't.
 *
 * The answer is false when the post, as it is by then, leaves nothing to
 * send.
 */
function bms_activitypub_store_publication_transition(array $transition): bool
{
    $postId = (int)($transition['post_id'] ?? 0);
    $activityType = bms_activitypub_publication_activity_type((string)($transition['event_type'] ?? ''));
    if ($postId < 1 || $activityType === '') {
        return false;
    }
    $pdo = bms_db();
    $ownsTransaction = !$pdo->inTransaction();
    if ($ownsTransaction) {
        $pdo->beginTransaction();
    }
    try {
        // The row first, as every change to a post takes it.
        $selectPost = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . " WHERE id = :id AND post_type = 'stream' FOR UPDATE");
        $selectPost->execute(['id' => $postId]);
        $row = $selectPost->fetch();
        $page = is_array($row) ? bms_database_row_to_content_page($row) : null;
        $published = is_array($row) && (string)$row['status'] === 'published';
        $selectObject = $pdo->prepare('SELECT * FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = :post_id ORDER BY publication_generation DESC, id DESC LIMIT 1 FOR UPDATE');
        $selectObject->execute(['post_id' => $postId]);
        $localObject = $selectObject->fetch();
        $localObject = is_array($localObject) ? $localObject : null;
        $highestGeneration = bms_activitypub_highest_publication_generation($pdo, $postId);

        $beforeState = is_array($transition['before'] ?? null) ? $transition['before'] : [];
        $afterState = is_array($transition['after'] ?? null) ? $transition['after'] : [];
        if ($highestGeneration > 0
            && (string)($beforeState['status'] ?? '') === 'published'
            && (string)($afterState['status'] ?? '') === 'published') {
            bms_activitypub_record_permalink_alias(
                $pdo,
                $postId,
                (string)($beforeState['slug'] ?? ''),
                (string)($afterState['slug'] ?? '')
            );
        }

        $live = is_array($localObject) && trim((string)($localObject['deleted_at'] ?? '')) === '';
        $deleted = $activityType === 'Delete' && is_array($localObject) && !$live;
        if ($live && $published) {
            bms_activitypub_queue_superseded_again($postId, (int)$localObject['publication_generation']);
        }
        if ($deleted || ($activityType === 'Delete' ? $published : !$published)) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return $deleted;
        }

        $effectiveActivityType = $activityType === 'Delete' ? 'Delete' : ($live ? 'Update' : 'Create');
        $recordedEventType = match ($effectiveActivityType) {
            'Create' => 'published',
            'Update' => 'updated',
            default => (string)$transition['event_type'],
        };
        $state = json_encode(['before' => $transition['before'] ?? null, 'after' => $transition['after'] ?? null], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $state = is_string($state) ? $state : '{}';
        $latest = $pdo->prepare("SELECT event_type, content_hash, state_json FROM " . bms_table('activitypub_publication_events') . " WHERE post_id = :post_id AND status <> 'observed' ORDER BY id DESC LIMIT 1");
        $latest->execute(['post_id' => $postId]);
        $previous = $latest->fetch();
        if (is_array($previous)
            && hash_equals((string)$previous['event_type'], $recordedEventType)
            && hash_equals((string)$previous['content_hash'], (string)($transition['content_hash'] ?? ''))
            && hash_equals((string)$previous['state_json'], $state)) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return true;
        }

        if ($effectiveActivityType === 'Create') {
            $generation = $highestGeneration + 1;
        } elseif (is_array($localObject)) {
            $generation = max(1, (int)($localObject['publication_generation'] ?? 1));
        } else {
            $generation = max(1, $highestGeneration);
        }
        $objectUri = $effectiveActivityType === 'Create' || !is_array($localObject)
            ? bms_activitypub_generation_object_url($postId, $generation)
            : trim((string)$localObject['object_uri']);
        if ($objectUri === '') {
            throw new RuntimeException('The durable ActivityPub generation has no object URI.');
        }
        $generationPublishedAt = $effectiveActivityType === 'Create'
            ? gmdate('Y-m-d H:i:s')
            : (is_array($localObject) ? trim((string)($localObject['published_at'] ?? '')) : '');
        if ($generationPublishedAt === '' && is_array($page)) {
            $generationPublishedAt = trim((string)($page['published_at'] ?? $page['stream_created_at'] ?? $page['created_at'] ?? ''));
        }

        $snapshot = is_array($localObject)
            ? json_decode((string)($localObject['last_object_json'] ?? ''), true, bms_activitypub_json_max_depth())
            : null;
        if ($effectiveActivityType !== 'Delete' || !is_array($snapshot)) {
            if (!is_array($page)) {
                throw new RuntimeException('The local post snapshot is unavailable for federation.');
            }
            $snapshot = bms_activitypub_post_object(array_replace($page, [
                'activitypub_object_uri' => $objectUri,
                'activitypub_publication_generation' => $generation,
                'published_at' => $generationPublishedAt,
            ]), null, false);
        }
        $snapshot['id'] = $objectUri;
        if ($activityType === 'Create' && $live && bms_activitypub_same_object($snapshot, json_decode((string)($localObject['last_object_json'] ?? ''), true, bms_activitypub_json_max_depth()))) {
            if ($ownsTransaction) {
                $pdo->commit();
            }
            return true;
        }

        $sequenceStmt = $pdo->prepare('SELECT COALESCE(MAX(transition_sequence), 0) FROM ' . bms_table('activitypub_local_objects') . ' WHERE post_id = :post_id');
        $sequenceStmt->execute(['post_id' => $postId]);
        $sequence = max(0, (int)$sequenceStmt->fetchColumn()) + 1;
        if ($effectiveActivityType === 'Create' || !is_array($localObject)) {
            $insertObject = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_local_objects') . ' (post_id, object_uri, object_type, content_hash, last_object_json, last_human_url, publication_generation, transition_sequence, published_at, updated_at, deleted_at, created_at) VALUES (:post_id, :object_uri, \'Note\', \'\', NULL, NULL, :generation, :sequence, NULL, UTC_TIMESTAMP(), NULL, UTC_TIMESTAMP())');
            $insertObject->execute([
                'post_id' => $postId,
                'object_uri' => $objectUri,
                'generation' => $generation,
                'sequence' => $sequence,
            ]);
            $localObject = [
                'id' => (int)$pdo->lastInsertId(),
                'post_id' => $postId,
                'object_uri' => $objectUri,
                'publication_generation' => $generation,
                'transition_sequence' => $sequence,
                'deleted_at' => null,
            ];
        }

        $fingerprint = hash('sha256', $postId . "\n" . $generation . "\n" . $sequence . "\n" . $effectiveActivityType . "\n" . $state);
        $insertEvent = $pdo->prepare('INSERT INTO ' . bms_table('activitypub_publication_events') . ' (post_id, publication_generation, object_uri, event_type, activity_uri, source, content_hash, state_json, payload_json, transition_fingerprint, status, created_at, processed_at) VALUES (:post_id, :generation, :object_uri, :event_type, NULL, :source, :content_hash, :state_json, NULL, :fingerprint, \'recording\', UTC_TIMESTAMP(), NULL)');
        $insertEvent->execute([
            'post_id' => $postId,
            'generation' => $generation,
            'object_uri' => $objectUri,
            'event_type' => $recordedEventType,
            'source' => (string)($transition['source'] ?? 'application'),
            'content_hash' => (string)($transition['content_hash'] ?? ''),
            'state_json' => $state,
            'fingerprint' => $fingerprint,
        ]);
        $eventId = (int)$pdo->lastInsertId();
        $activityUri = $effectiveActivityType === 'Create' && $generation === 1 && !is_array($previous)
            ? bms_activitypub_create_activity_url($postId)
            : bms_activitypub_event_activity_url($eventId);
        $document = bms_activitypub_publication_activity($effectiveActivityType, $snapshot, $activityUri);
        $payload = json_encode($document, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($payload)) {
            throw new RuntimeException('The durable publication activity could not be encoded.');
        }
        $updateEvent = $pdo->prepare('UPDATE ' . bms_table('activitypub_publication_events') . ' SET activity_uri = :activity_uri, payload_json = :payload_json WHERE id = :id');
        $updateEvent->execute(['activity_uri' => $activityUri, 'payload_json' => $payload, 'id' => $eventId]);

        $snapshotJson = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        $humanUrl = trim((string)($snapshot['url'] ?? ''));
        $updateObject = $pdo->prepare('UPDATE ' . bms_table('activitypub_local_objects') . ' SET content_hash = :content_hash, last_object_json = :object_json, last_human_url = :human_url, transition_sequence = :sequence, published_at = CASE WHEN :published_activity_type = \'Create\' THEN :generation_published_at ELSE published_at END, updated_at = UTC_TIMESTAMP(), deleted_at = CASE WHEN :deleted_activity_type = \'Delete\' THEN UTC_TIMESTAMP() ELSE NULL END WHERE id = :id');
        $updateObject->execute([
            // Of the text the object was made from, which a later change can
            // have written: bms_activitypub_catch_up() goes by it.
            'content_hash' => (string)($effectiveActivityType !== 'Delete' && is_array($page) ? bms_publication_state($page)['content_hash'] ?? '' : $transition['content_hash'] ?? ''),
            'object_json' => is_string($snapshotJson) ? $snapshotJson : null,
            'human_url' => $humanUrl !== '' ? $humanUrl : null,
            'sequence' => $sequence,
            'published_activity_type' => $effectiveActivityType,
            'generation_published_at' => $generationPublishedAt !== '' ? $generationPublishedAt : null,
            'deleted_activity_type' => $effectiveActivityType,
            'id' => (int)$localObject['id'],
        ]);
        $queued = bms_activitypub_queue_publication_fanout($eventId, $generation, $objectUri, $activityUri, $payload);
        $finish = $pdo->prepare('UPDATE ' . bms_table('activitypub_publication_events') . ' SET status = :status, processed_at = :processed_at WHERE id = :id');
        $finish->execute(['status' => $queued > 0 ? 'queued' : 'completed', 'processed_at' => $queued > 0 ? null : gmdate('Y-m-d H:i:s'), 'id' => $eventId]);
        if ($ownsTransaction) {
            $pdo->commit();
        }
        return true;
    } catch (Throwable $e) {
        if ($ownsTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

/**
 * Whether the object $sent, as it was last stored for followers, is
 * $object, apart from the time the post was last changed: moving a post to
 * Drafts and publishing it again changes nothing else.
 */
function bms_activitypub_same_object(array $object, mixed $sent): bool
{
    $text = static fn(array $object): string|false => json_encode(array_diff_key($object, ['@context' => true, 'updated' => true]), JSON_INVALID_UTF8_SUBSTITUTE);
    return is_array($sent) && $text($object) !== false && $text($object) === $text($sent);
}

/**
 * Queue again each Create and Update of the live generation $generation of
 * the post that was superseded while the post was not published: it was
 * moved to Drafts or Trash, and published again before that was recorded.
 * The post's row is held (bms_activitypub_store_publication_transition()).
 */
function bms_activitypub_queue_superseded_again(int $postId, int $generation): void
{
    $superseded = bms_db()->prepare('SELECT d.id, d.event_id FROM ' . bms_table('activitypub_publication_events') . ' e INNER JOIN ' . bms_table('activitypub_deliveries') . " d ON d.event_id = e.id WHERE e.post_id = :post_id AND e.publication_generation = :generation AND d.delivery_type = 'publication' AND d.status = 'superseded' AND d.last_error = :reason ORDER BY d.id");
    $superseded->execute(['post_id' => $postId, 'generation' => $generation, 'reason' => BMS_ACTIVITYPUB_POST_NOT_PUBLISHED]);
    $eventIds = array_column($superseded->fetchAll(), 'event_id', 'id');
    $queue = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET status = 'pending', attempt_count = 0, available_at = UTC_TIMESTAMP(), http_status = NULL, last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'superseded'");
    foreach (array_keys($eventIds) as $deliveryId) {
        $queue->execute(['id' => $deliveryId]);
    }
    foreach (array_unique($eventIds) as $eventId) {
        bms_activitypub_update_publication_event_status((int)$eventId);
    }
}

function bms_activitypub_ensure_tombstone_before_permanent_delete(int $postId): void
{
    if (!bms_activitypub_enabled() || $postId < 1) {
        return;
    }
    $localObject = bms_activitypub_local_object($postId);
    if (!is_array($localObject) || trim((string)($localObject['deleted_at'] ?? '')) !== '') {
        return;
    }
    $page = bms_activitypub_find_stream_post($postId);
    if (!is_array($page)) {
        throw new RuntimeException('The federated post snapshot is unavailable before permanent deletion.');
    }
    $state = bms_publication_state(array_replace($page, ['status' => 'published', 'content_status' => 'published']));
    bms_activitypub_record_actionable_publication_transition([
        'event_type' => 'deleted',
        'source' => 'permanent_delete',
        'post_id' => $postId,
        'post_type' => 'stream',
        'slug' => (string)($page['slug'] ?? ''),
        'content_hash' => (string)($localObject['content_hash'] ?? ''),
        'before' => $state,
        'after' => null,
    ]);
}

function bms_activitypub_publication_event(int $eventId): ?array
{
    if ($eventId < 1) {
        return null;
    }
    $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('activitypub_publication_events') . " WHERE id = :id AND status <> 'observed' AND activity_uri IS NOT NULL AND payload_json IS NOT NULL LIMIT 1");
    $stmt->execute(['id' => $eventId]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_activitypub_publication_event_by_activity_uri(string $activityUri): ?array
{
    $activityUri = trim($activityUri);
    if ($activityUri === '') {
        return null;
    }
    $stmt = bms_db()->prepare("SELECT * FROM " . bms_table('activitypub_publication_events') . " WHERE activity_uri = :activity_uri AND status <> 'observed' AND payload_json IS NOT NULL LIMIT 1");
    $stmt->execute(['activity_uri' => $activityUri]);
    $row = $stmt->fetch();
    return is_array($row) ? $row : null;
}

function bms_activitypub_publication_delivery_rows(int $limit = 100, int $offset = 0): array
{
    $limit = max(1, min(500, $limit));
    $offset = max(0, $offset);
    $stmt = bms_db()->query("SELECT d.*, e.event_type, e.post_id FROM " . bms_table('activitypub_deliveries') . ' d INNER JOIN ' . bms_table('activitypub_publication_events') . " e ON e.id = d.event_id WHERE d.delivery_type = 'publication' AND d.event_id IS NOT NULL ORDER BY d.updated_at DESC, d.id DESC LIMIT " . $limit . ' OFFSET ' . $offset);
    return $stmt ? ($stmt->fetchAll() ?: []) : [];
}

/**
 * The activity a delivery of $event sends now, from the one stored for it,
 * $document. A Create or an Update is sent only while its generation of the
 * post is live (bms_activitypub_generation_is_live()), and as its own
 * address serves it at this moment (bms_activitypub_served_activity()). So a
 * later try sends neither a post that was withdrawn nor text an edit took
 * out. One that isn't live is marked superseded, and the answer is why. A
 * Delete is sent as it is stored.
 *
 * The post's row is held for this, as every change to a post holds it: the
 * answer and the text are of one moment, and a Publish that is stored next
 * finds the mark (bms_activitypub_queue_superseded_again()).
 */
function bms_activitypub_activity_to_send(array $delivery, array $event, array $document): array|string
{
    if (!in_array((string)($document['type'] ?? ''), ['Create', 'Update'], true)) {
        return $document;
    }
    return bms_retry_after_deadlock(static fn(): array|string => bms_content_transaction(static function () use ($delivery, $event, $document): array|string {
        $postId = (int)($event['post_id'] ?? 0);
        $hold = bms_db()->prepare('SELECT id FROM ' . bms_table('posts') . ' WHERE id = :id FOR UPDATE');
        $hold->execute(['id' => $postId]);
        $hold->fetchAll();
        if (bms_activitypub_generation_is_live($postId, (int)($event['publication_generation'] ?? 0))) {
            return bms_activitypub_served_activity($document, $event);
        }
        $reason = is_array(bms_activitypub_find_published_stream_post($postId)) ? BMS_ACTIVITYPUB_POST_PUBLISHED_ANEW : BMS_ACTIVITYPUB_POST_NOT_PUBLISHED;
        // The try the worker counted as it took the delivery sends nothing.
        $supersede = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET attempt_count = CASE WHEN status = 'processing' AND attempt_count > 0 THEN attempt_count - 1 ELSE attempt_count END, status = 'superseded', last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE id = :id AND delivery_type = 'publication' AND status IN ('pending', 'retry', 'processing', 'dead')");
        $supersede->execute(['reason' => $reason, 'id' => (int)($delivery['id'] ?? 0)]);
        return $reason;
    }));
}

/**
 * Stop a retry in Admin of a delivery that is not to be sent any more, with
 * the reason: a Create or an Update as bms_activitypub_activity_to_send()
 * says, an Update of the owner's account while the Profile is private, and an
 * owner's action or an answer to a follower as
 * bms_activitypub_outdated_reason() does. It is superseded then.
 */
function bms_activitypub_require_sendable_delivery(int $deliveryId): void
{
    $select = bms_db()->prepare('SELECT * FROM ' . bms_table('activitypub_deliveries') . " WHERE id = :id AND status IN ('retry', 'dead')");
    $select->execute(['id' => $deliveryId]);
    $delivery = $select->fetch();
    if (!is_array($delivery)) {
        return;
    }
    if ((string)$delivery['delivery_type'] !== 'publication') {
        $reason = bms_activitypub_outdated_reason($delivery);
        if ($reason !== '') {
            bms_activitypub_supersede_delivery($delivery, $reason);
            throw new RuntimeException($reason);
        }
        $document = json_decode((string)$delivery['payload_json'], true, bms_activitypub_json_max_depth());
        if (is_array($document) && bms_activitypub_is_actor_update($document) && bms_activitypub_end_updates_of_private_profile()) {
            throw new RuntimeException(BMS_ACTIVITYPUB_PROFILE_PRIVATE);
        }
        return;
    }
    $event = bms_activitypub_publication_event((int)$delivery['event_id']);
    $document = is_array($event) ? json_decode((string)$event['payload_json'], true, bms_activitypub_json_max_depth()) : null;
    $activity = is_array($document) ? bms_activitypub_activity_to_send($delivery, $event, $document) : [];
    if (is_string($activity)) {
        bms_activitypub_update_publication_event_status((int)$event['id']);
        throw new RuntimeException($activity);
    }
}

/** Mark a delivery that is not to be sent any more superseded, with the reason Admin shows. */
function bms_activitypub_supersede_delivery(array $delivery, string $reason): void
{
    $update = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET status = 'superseded', last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('pending', 'retry', 'processing', 'dead')");
    bms_activitypub_execute($update, ['reason' => $reason, 'id' => (int)$delivery['id']]);
    bms_activitypub_sync_delivery_parent($delivery);
}

function bms_activitypub_manual_retry_publication_delivery(int $deliveryId): bool
{
    if ($deliveryId < 1 || !bms_activitypub_enabled()) {
        return false;
    }
    bms_activitypub_require_sendable_delivery($deliveryId);
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'retry', attempt_count = 0, available_at = UTC_TIMESTAMP(), last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id AND delivery_type = 'publication' AND event_id IS NOT NULL AND status IN ('retry', 'dead')");
    return bms_activitypub_execute($stmt, ['id' => $deliveryId]) > 0;
}

/**
 * How long another server asks to wait: Retry-After is a number of seconds or
 * a date of HTTP, in any of its three forms. Anything else is no answer, and
 * $fallback holds.
 */
function bms_activitypub_retry_after_seconds(array $response, int $fallback): int
{
    $headers = is_array($response['headers'] ?? null) ? $response['headers'] : [];
    $values = $headers['retry-after'] ?? [];
    $value = trim(is_array($values) ? (string)end($values) : (string)$values);
    if (preg_match('/^[0-9]+$/', $value) === 1) {
        return max(1, min(86400, (int)$value));
    }
    $value = (string)preg_replace('/\s+/', ' ', $value);
    foreach (['D, d M Y H:i:s \\G\\M\\T', 'l, d-M-y H:i:s \\G\\M\\T', 'D M j H:i:s Y'] as $form) {
        $time = DateTimeImmutable::createFromFormat('!' . $form, $value, new DateTimeZone('UTC'));
        // One that doesn't exist is read as another.
        if ($time !== false && $time->format($form) === $value) {
            return max(1, min(86400, $time->getTimestamp() - time()));
        }
    }
    return $fallback;
}

/** The ids of the remote actors a delivery is for. */
function bms_activitypub_delivery_recipient_ids(array $delivery): array
{
    $actorIds = json_decode((string)($delivery['recipient_actor_ids_json'] ?? '[]'), true);
    return is_array($actorIds) ? array_values(array_unique(array_filter(array_map('intval', $actorIds)))) : [];
}

/**
 * The stored rows of the remote actors a delivery is for, without those that
 * are deleted.
 *
 * @return list<array<string,mixed>>
 */
function bms_activitypub_delivery_recipients(array $delivery): array
{
    $actorIds = bms_activitypub_delivery_recipient_ids($delivery);
    if ($actorIds === []) {
        return [];
    }
    $stmt = bms_db()->prepare('SELECT a.*, a.expires_at > UTC_TIMESTAMP() AS is_fresh FROM ' . bms_table('activitypub_remote_actors') . ' a WHERE a.id IN (' . implode(',', array_fill(0, count($actorIds), '?')) . ") AND a.lifecycle_state <> 'deleted' ORDER BY a.id ASC");
    $stmt->execute($actorIds);
    return $stmt->fetchAll() ?: [];
}

/**
 * Bring a delivery in line with the inboxes stored for its recipients, before
 * it is sent. Recipients whose inbox is another one now get a delivery of
 * their own there, or join the one that inbox has
 * (bms_activitypub_join_delivery()). Nothing is fetched for this: a profile that is out of
 * date, or can't be had, holds up neither its own delivery nor anyone
 * else's (bms_activitypub_refresh_due_profiles()). The answer is the delivery
 * as it is then, or null when none of its recipients is left at its address,
 * and it is superseded.
 */
function bms_activitypub_reconcile_delivery_target(array $delivery): ?array
{
    if (bms_activitypub_delivery_recipient_ids($delivery) === []) {
        if ((string)$delivery['delivery_type'] === 'publication') {
            throw new RuntimeException('The publication delivery has no durable recipient actors.');
        }
        return $delivery;
    }
    $work = static fn(): ?array => bms_activitypub_transaction(static fn(): ?array => bms_activitypub_reconcile_held_delivery($delivery));
    return bms_db()->inTransaction() ? $work() : bms_activitypub_retry_after_deadlock($work);
}

/** What bms_activitypub_reconcile_delivery_target() does, in one transaction, with the delivery's row held. */
function bms_activitypub_reconcile_held_delivery(array $delivery): ?array
{
    $type = (string)$delivery['delivery_type'];
    // Others can have joined it since it was read.
    $hold = bms_db()->prepare('SELECT recipient_actor_ids_json FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = :id FOR UPDATE');
    $hold->execute(['id' => (int)$delivery['id']]);
    $delivery['recipient_actor_ids_json'] = $hold->fetchColumn() ?: $delivery['recipient_actor_ids_json'];
    // A profile the owner blocked gets nothing new, but what takes something
    // back, and the answer to its follow.
    $toBlocked = $type === 'follower_response' || bms_activitypub_delivery_activity_type($delivery) === 'Delete';
    $blocked = false;
    $groups = [];
    foreach (bms_activitypub_delivery_recipients($delivery) as $actor) {
        if (!$toBlocked && bms_activitypub_actor_is_blocked((string)$actor['actor_uri'])) {
            $blocked = true;
            continue;
        }
        $target = bms_activitypub_actor_delivery_inbox($actor);
        if (!bms_activitypub_delivery_url_is_structurally_safe($target)) {
            continue;
        }
        $groups[$target] ??= ['actor_ids' => [], 'rfc9421' => true];
        $groups[$target]['actor_ids'][] = (int)$actor['id'];
        $groups[$target]['rfc9421'] = $groups[$target]['rfc9421'] && bms_activitypub_actor_advertises_rfc9421($actor);
    }
    // When it was tried before this run took it: an action that never was
    // needs no Undo at the new inbox either.
    $triedAt = trim((string)($delivery['last_attempt_at'] ?? '')) ?: null;
    $current = null;
    foreach ($groups as $target => $group) {
        $target = (string)$target;
        $values = [
            'actor_ids' => (string)json_encode($group['actor_ids'], JSON_UNESCAPED_SLASHES),
            'signature_mode' => $group['rfc9421'] ? 'rfc9421' : 'legacy',
            'id' => (int)$delivery['id'],
        ];
        if (hash_equals((string)$delivery['inbox_url'], $target)) {
            $current = $values;
            continue;
        }
        $identity = $type === 'publication' ? (string)(int)$delivery['event_id'] : (string)$delivery['activity_uri'];
        $insert = bms_db()->prepare('INSERT IGNORE INTO ' . bms_table('activitypub_deliveries') . ' (delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, dedupe_key, inbox_url, recipient_actor_ids_json, signature_mode, status, attempt_count, available_at, last_attempt_at, created_at, updated_at) SELECT delivery_type, event_id, publication_generation, object_uri, activity_uri, payload_json, :dedupe_key, :inbox_url, :actor_ids, :signature_mode, \'pending\', 0, UTC_TIMESTAMP(), :tried_at, UTC_TIMESTAMP(), UTC_TIMESTAMP() FROM ' . bms_table('activitypub_deliveries') . ' WHERE id = :id');
        $dedupeKey = hash('sha256', $type . "\n" . $identity . "\n" . $target);
        $insert->execute($values + ['dedupe_key' => $dedupeKey, 'inbox_url' => $target, 'tried_at' => $triedAt]);
        if ($insert->rowCount() === 0) {
            bms_activitypub_join_delivery($dedupeKey, $group['actor_ids'], $values['signature_mode'], $triedAt);
        }
    }
    if ($current === null) {
        $reason = $groups !== [] ? BMS_ACTIVITYPUB_INBOX_CHANGED : ($blocked ? BMS_ACTIVITYPUB_RECIPIENT_BLOCKED : BMS_ACTIVITYPUB_NOBODY_LEFT);
        bms_db()->prepare("UPDATE " . bms_table('activitypub_deliveries') . " SET status = 'superseded', last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE id = :id")->execute(['reason' => $reason, 'id' => (int)$delivery['id']]);
        return null;
    }
    bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . ' SET recipient_actor_ids_json = :actor_ids, signature_mode = :signature_mode, updated_at = UTC_TIMESTAMP() WHERE id = :id')->execute($current);
    return ['recipient_actor_ids_json' => $current['actor_ids'], 'signature_mode' => $current['signature_mode']] + $delivery;
}

/**
 * Add the actors $actorIds, whose inbox is the one of the delivery
 * $dedupeKey by now, to that delivery: it is for them too, whoever it was
 * for before is blocked or moves on. One that ended because nobody was left
 * at that inbox comes back, for them. Where the server got the activity
 * already, nothing is added: it gets it once.
 *
 * @param list<int> $actorIds
 */
function bms_activitypub_join_delivery(string $dedupeKey, array $actorIds, string $signatureMode, ?string $triedAt): void
{
    $table = bms_table('activitypub_deliveries');
    $select = bms_db()->prepare('SELECT id, status, last_error, recipient_actor_ids_json FROM ' . $table . ' WHERE dedupe_key = :dedupe_key FOR UPDATE');
    $select->execute(['dedupe_key' => $dedupeKey]);
    $there = $select->fetch();
    if (!is_array($there) || (string)$there['status'] === 'delivered') {
        return;
    }
    $values = ['tried_at' => $triedAt, 'id' => (int)$there['id']];
    if ((string)$there['status'] === 'superseded' && in_array((string)$there['last_error'], [BMS_ACTIVITYPUB_INBOX_CHANGED, BMS_ACTIVITYPUB_RECIPIENT_BLOCKED, BMS_ACTIVITYPUB_NOBODY_LEFT], true)) {
        $back = bms_db()->prepare('UPDATE ' . $table . " SET status = 'pending', attempt_count = 0, available_at = UTC_TIMESTAMP(), last_attempt_at = COALESCE(last_attempt_at, :tried_at), recipient_actor_ids_json = :actor_ids, signature_mode = :signature_mode, http_status = NULL, last_error = NULL, updated_at = UTC_TIMESTAMP() WHERE id = :id");
        $back->execute($values + ['actor_ids' => json_encode($actorIds, JSON_UNESCAPED_SLASHES), 'signature_mode' => $signatureMode]);
        return;
    }
    $all = array_values(array_unique(array_merge(bms_activitypub_delivery_recipient_ids($there), $actorIds)));
    $join = bms_db()->prepare('UPDATE ' . $table . ' SET recipient_actor_ids_json = :actor_ids, last_attempt_at = COALESCE(last_attempt_at, :tried_at), updated_at = UTC_TIMESTAMP() WHERE id = :id');
    $join->execute($values + ['actor_ids' => json_encode($all, JSON_UNESCAPED_SLASHES)]);
}

/**
 * Fetch the profile of a remote actor the site has a row for again, within 10
 * seconds, and store it. A profile that can't be had changes only its own
 * row, and one that is gone ends that actor's relationships
 * (bms_activitypub_mark_remote_actor_fetch_failure()). Whether it was stored.
 */
function bms_activitypub_refresh_stored_profile(string $actorUri, BmsActivityPubDeliveryRun $run, ?callable $fetcher = null, ?callable $resolver = null): bool
{
    $failures = static fn(): int => (int)(bms_activitypub_remote_actor_row($actorUri)['failure_count'] ?? 0);
    $before = $failures();
    try {
        bms_activitypub_known_remote_actor($actorUri, true, $fetcher ?? static fn(string $url): array => bms_activitypub_fetch_json($url, null, $resolver, null, microtime(true) + 10.0), $resolver);
        return true;
    } catch (Throwable $e) {
        // A server whose name can't be found, or a profile that isn't valid,
        // is refused before the failure is stored.
        if ($failures() === $before) {
            bms_activitypub_mark_remote_actor_fetch_failure($actorUri, $e);
        }
        if (bms_activitypub_is_no_answer($e)) {
            $run->noAnswerFrom($actorUri);
        }
        return false;
    }
}

/**
 * Fetch the followers' profiles that are a day old or older again, at most
 * $limit in a run, the oldest first. One that failed waits a day too. An
 * actor stored with an identifier longer than 500 bytes is not fetched again
 * (bms_activitypub_known_remote_actor()).
 */
function bms_activitypub_refresh_due_profiles(int $limit = 5, ?callable $fetcher = null, ?callable $resolver = null, ?BmsActivityPubDeliveryRun $run = null): array
{
    if (!bms_activitypub_runs_deliveries()) {
        return ['ok' => true, 'count' => 0, 'message' => ''];
    }
    $run ??= new BmsActivityPubDeliveryRun();
    $limit = max(1, min(50, $limit));
    $short = implode('', array_map(static fn(string $column): string => ' AND COALESCE(OCTET_LENGTH(a.' . $column . '), 0) <= ' . bms_activitypub_identifier_max_bytes(), ['actor_uri', 'inbox_url', 'shared_inbox_url', 'public_key_id', 'key_owner_uri']));
    $stored = 0;
    for ($try = 0; $try < $limit && $run->hasTime(); $try++) {
        $answering = $run->answeringSql('a.actor_uri');
        $stmt = bms_db()->prepare('SELECT a.id, a.actor_uri FROM ' . bms_table('activitypub_followers') . ' f INNER JOIN ' . bms_table('activitypub_remote_actors') . " a ON a.id = f.remote_actor_id WHERE f.state = 'accepted' AND a.lifecycle_state <> 'deleted'"
            . ' AND a.fetched_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY) AND (a.last_failed_at IS NULL OR a.last_failed_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 DAY))' . $short . $answering['sql']
            . ' ORDER BY a.fetched_at ASC, a.id ASC LIMIT 1');
        $stmt->execute($answering['params']);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            break;
        }
        $stored += bms_activitypub_refresh_stored_profile(bms_activitypub_remote_actor_row_owner($row), $run, $fetcher, $resolver) ? 1 : 0;
    }
    return ['ok' => true, 'count' => $stored, 'message' => $stored > 0 ? 'Fetched ' . $stored . ' follower profile' . ($stored === 1 ? '' : 's') . ' again.' : ''];
}

/**
 * What an inbox that answered 404 or 410 means for its delivery. The profiles
 * of those it is for are fetched again, unless the site has them fresh: each
 * for itself, at most five for one delivery. A profile that is gone ends that
 * actor's relationships and nobody else's, and so does one that was not found
 * three times.
 *
 * 'nobody' when none of its recipients is left, 'moved' when one of them has
 * another inbox now, 'unchecked' when a profile is still to be fetched, and
 * otherwise 'final': the inbox is the right one, and is gone.
 */
function bms_activitypub_check_gone_inbox(array $delivery, BmsActivityPubDeliveryRun $run, ?callable $fetcher = null, ?callable $resolver = null): string
{
    $fetched = 0;
    $unchecked = false;
    foreach (bms_activitypub_delivery_recipients($delivery) as $actor) {
        $triedAt = trim((string)($actor['last_failed_at'] ?? ''));
        if (!empty($actor['is_fresh']) || ($triedAt !== '' && $triedAt >= (string)$delivery['created_at'])) {
            continue;
        }
        if ($fetched >= 5 || !$run->hasTime() || $run->heardNothingFrom((string)$actor['actor_uri'])) {
            $unchecked = true;
            continue;
        }
        $fetched++;
        bms_activitypub_refresh_stored_profile(bms_activitypub_remote_actor_row_owner($actor), $run, $fetcher, $resolver);
    }
    $recipients = bms_activitypub_delivery_recipients($delivery);
    $lost = array_values(array_map(static fn(array $actor): int => (int)$actor['id'], array_filter($recipients, static fn(array $actor): bool => (string)$actor['lifecycle_state'] === 'unavailable' && (int)$actor['failure_count'] >= 3)));
    if ($lost !== []) {
        $marks = implode(',', array_fill(0, count($lost), '?'));
        bms_db()->prepare("UPDATE " . bms_table('activitypub_followers') . " SET state = 'removed', moderated_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE remote_actor_id IN (" . $marks . ") AND state NOT IN ('removed', 'blocked')")->execute($lost);
        bms_db()->prepare("UPDATE " . bms_table('activitypub_following') . " SET state = 'removed', state_changed_at = UTC_TIMESTAMP(), removed_at = COALESCE(removed_at, UTC_TIMESTAMP()), last_error = 'Remote inbox and profile were repeatedly not found.', updated_at = UTC_TIMESTAMP() WHERE remote_actor_id IN (" . $marks . ") AND state <> 'removed'")->execute($lost);
    }
    if ($recipients === [] && bms_activitypub_delivery_recipient_ids($delivery) !== []) {
        return 'nobody';
    }
    foreach ($recipients as $actor) {
        if (!hash_equals((string)$delivery['inbox_url'], bms_activitypub_actor_delivery_inbox($actor))) {
            return 'moved';
        }
    }
    return $unchecked ? 'unchecked' : 'final';
}

/**
 * An inbox of an actor's own that takes a delivery shows that the actor is
 * there again. A shared inbox says nothing of any one of its actors.
 */
function bms_activitypub_note_reached_recipients(array $delivery): void
{
    $actorIds = bms_activitypub_delivery_recipient_ids($delivery);
    if ($actorIds === []) {
        return;
    }
    $stmt = bms_db()->prepare("UPDATE " . bms_table('activitypub_remote_actors') . " SET lifecycle_state = 'active', last_fetch_status = NULL, last_fetch_error = NULL, failure_count = 0, last_failed_at = NULL, updated_at = UTC_TIMESTAMP() WHERE id IN (" . implode(',', array_fill(0, count($actorIds), '?')) . ") AND lifecycle_state = 'unavailable' AND inbox_url = ?");
    bms_activitypub_execute($stmt, array_merge($actorIds, [(string)$delivery['inbox_url']]));
}

function bms_activitypub_deliver_publication_row(array $delivery, array $key, ?callable $transport = null, ?callable $resolver = null): array
{
    if ((string)($delivery['delivery_type'] ?? '') !== 'publication' || (int)($delivery['event_id'] ?? 0) < 1) {
        throw new RuntimeException('The publication worker received an isolated non-publication delivery.');
    }
    $generation = (int)($delivery['publication_generation'] ?? 0);
    $objectUri = trim((string)($delivery['object_uri'] ?? ''));
    $event = bms_activitypub_publication_event((int)$delivery['event_id']);
    if ($generation < 1 || $objectUri === '' || !is_array($event)
        || (int)($event['publication_generation'] ?? 0) !== $generation
        || !hash_equals(trim((string)($event['object_uri'] ?? '')), $objectUri)
        || !hash_equals((string)($event['payload_json'] ?? ''), (string)($delivery['payload_json'] ?? ''))) {
        throw new RuntimeException('The publication delivery no longer matches its immutable generation event.');
    }
    $payload = (string)($delivery['payload_json'] ?? '');
    $document = bms_activitypub_decode_json_document($payload, bms_activitypub_publication_payload_max_bytes());
    if (!in_array((string)($document['type'] ?? ''), ['Create', 'Update', 'Delete'], true)) {
        throw new RuntimeException('Only local publication activities are eligible for publication delivery.');
    }
    $activity = bms_activitypub_activity_to_send($delivery, $event, $document);
    if (is_string($activity)) {
        return ['superseded' => $activity];
    }
    $payloadObjectUri = trim((string)($activity['object']['id'] ?? ''));
    if ($payloadObjectUri === '' || !hash_equals($objectUri, $payloadObjectUri)) {
        throw new RuntimeException('The publication delivery payload targets the wrong generation object.');
    }
    $retiredBeforeEvent = bms_db()->prepare("SELECT COUNT(*) FROM " . bms_table('activitypub_publication_events') . " WHERE post_id = :post_id AND object_uri = :object_uri AND id < :event_id AND event_type IN ('unpublished', 'deleted') AND status <> 'observed'");
    $retiredBeforeEvent->execute([
        'post_id' => (int)($event['post_id'] ?? 0),
        'object_uri' => $objectUri,
        'event_id' => (int)$event['id'],
    ]);
    if ((int)$retiredBeforeEvent->fetchColumn() > 0) {
        throw new RuntimeException('The publication delivery targets an ActivityPub object URI that was already retired.');
    }
    if ($activity !== $document) {
        // As the activity's own address writes it (bms_activitypub_emit_json()).
        $payload = json_encode($activity, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        if (!is_string($payload)) {
            throw new RuntimeException('The publication activity could not be encoded.');
        }
    }
    $url = trim((string)$delivery['inbox_url']);
    $mode = (string)($delivery['signature_mode'] ?? 'legacy') === 'rfc9421' ? 'rfc9421' : 'legacy';
    $send = static function (string $signatureMode) use ($url, $payload, $key, $transport, $resolver): array {
        $headers = bms_activitypub_sign_outbound_request('POST', $url, $payload, $key, $signatureMode);
        return bms_activitypub_http_request($url, [
            'method' => 'POST',
            'body' => $payload,
            'headers' => $headers,
            'max_bytes' => 262144,
            'max_redirects' => 0,
        ], $transport, $resolver);
    };
    $response = $send($mode);
    $status = (int)($response['status'] ?? 0);
    if ($mode === 'rfc9421' && in_array($status, [400, 401, 403], true)) {
        $response = $send('legacy');
        $response['signature_fallback'] = 'legacy';
    }
    return $response;
}

function bms_activitypub_update_publication_event_status(int $eventId): void
{
    $stmt = bms_db()->prepare("SELECT status, COUNT(*) AS total FROM " . bms_table('activitypub_deliveries') . " WHERE delivery_type = 'publication' AND event_id = :event_id GROUP BY status");
    $stmt->execute(['event_id' => $eventId]);
    $counts = [];
    foreach ($stmt->fetchAll() ?: [] as $row) {
        $counts[(string)$row['status']] = (int)$row['total'];
    }
    $active = array_sum(array_intersect_key($counts, array_flip(['pending', 'retry', 'processing'])));
    $status = $active > 0 ? 'queued' : (!empty($counts['dead']) ? 'dead' : 'completed');
    $update = bms_db()->prepare('UPDATE ' . bms_table('activitypub_publication_events') . ' SET status = :status, processed_at = CASE WHEN :processed_status = \'queued\' THEN NULL ELSE UTC_TIMESTAMP() END WHERE id = :id');
    bms_activitypub_execute($update, ['status' => $status, 'processed_status' => $status, 'id' => $eventId]);
}

/**
 * How often a delivery is tried: at once, then 1, 2, 4 and up to 1,024 minutes
 * later, each time twice as long, nearly three days in all.
 */
const BMS_ACTIVITYPUB_DELIVERY_TRIES = 14;

/**
 * How often a delivery that got HTTP 401 is tried again before it counts as
 * failed. A server that can't fetch the site's key for a moment answers so.
 */
const BMS_ACTIVITYPUB_UNAUTHORIZED_RETRIES = 5;

/**
 * The first delivery about the same post, or the same thing the owner acted
 * on, that still waits to go to the same inbox before $delivery, with is_due,
 * or null. The order is by id + 0, so that the database finds the few that
 * wait by their type and status, and doesn't walk through every delivery that
 * was sent.
 */
function bms_activitypub_earlier_delivery(array $delivery): ?array
{
    $about = trim((string)($delivery['object_uri'] ?? ''));
    if ($about === '' || !in_array((string)$delivery['delivery_type'], ['publication', 'owner_activity'], true)) {
        return null;
    }
    $stmt = bms_db()->prepare('SELECT *, available_at <= UTC_TIMESTAMP() AS is_due FROM ' . bms_table('activitypub_deliveries') . " WHERE delivery_type = :delivery_type AND status IN ('pending', 'retry', 'processing') AND inbox_url = :inbox_url AND object_uri = :object_uri AND id < :id ORDER BY id + 0 ASC LIMIT 1");
    $stmt->execute(['delivery_type' => (string)$delivery['delivery_type'], 'inbox_url' => (string)$delivery['inbox_url'], 'object_uri' => $about, 'id' => (int)$delivery['id']]);
    $earlier = $stmt->fetch();
    return is_array($earlier) ? $earlier : null;
}

/**
 * Make the edit of a post wait, with the reason, until $postIsDue, when the
 * post itself is tried again: a server gets the post first. From then on it
 * counts as one that is tried again. Whether it does wait.
 */
function bms_activitypub_hold_edit(int $deliveryId, string $postIsDue): bool
{
    $hold = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET status = 'retry', available_at = :until, last_error = :reason, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('pending', 'retry') AND available_at < :later");
    return bms_activitypub_execute($hold, ['until' => $postIsDue, 'reason' => BMS_ACTIVITYPUB_EDIT_WAITS, 'id' => $deliveryId, 'later' => $postIsDue]) === 1;
}

/**
 * The post of $delivery has arrived: its edits that waited there are due now,
 * also when it was tried before its time, as by Retry in Admin.
 */
function bms_activitypub_release_edits(array $delivery): void
{
    if ((string)$delivery['delivery_type'] !== 'publication' || bms_activitypub_delivery_activity_type($delivery) !== 'Create') {
        return;
    }
    $release = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . " SET available_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE delivery_type = 'publication' AND status = 'retry' AND available_at > UTC_TIMESTAMP() AND inbox_url = :inbox_url AND object_uri = :object_uri AND last_error = :reason");
    bms_activitypub_execute($release, ['inbox_url' => (string)$delivery['inbox_url'], 'object_uri' => (string)$delivery['object_uri'], 'reason' => BMS_ACTIVITYPUB_EDIT_WAITS]);
}

/**
 * Take the next delivery of $type that is due and count the try: one that was
 * never tried before one that was, so a new post doesn't wait behind servers
 * that don't answer, and then the one that waits longest. What a server is
 * still to get of one post goes out in the order it was made. Passed over are those in $taken, which this run tried
 * already, and those for a server that didn't answer in this run: they wait
 * for the next. So does an action of the owner's while an earlier one about
 * the same thing waits for the same inbox: a like that was taken back and
 * made again arrives in that order. An edit of a post waits as long as the
 * post itself does (bms_activitypub_hold_edit()). Null when there is none.
 *
 * @param list<int> $taken
 */
function bms_activitypub_claim_next_delivery(string $type, BmsActivityPubDeliveryRun $run, array &$taken, float $seconds = BmsActivityPubDeliveryRun::SECONDS): ?array
{
    $table = bms_table('activitypub_deliveries');
    while ($run->hasTime($seconds)) {
        $answering = $run->answeringSql('d.inbox_url');
        $next = bms_db()->prepare('SELECT d.id FROM ' . $table . " d WHERE d.delivery_type = :delivery_type AND d.event_id IS " . ($type === 'publication' ? 'NOT NULL' : 'NULL') . " AND d.status IN ('pending', 'retry') AND d.available_at <= UTC_TIMESTAMP()"
            . ($taken !== [] ? ' AND d.id NOT IN (' . implode(',', $taken) . ')' : '') . $answering['sql'] . " ORDER BY (d.attempt_count > 0 OR d.last_attempt_at IS NOT NULL OR d.status = 'retry') ASC, d.available_at ASC, d.id ASC LIMIT 1");
        $next->execute(['delivery_type' => $type] + $answering['params']);
        $id = (int)$next->fetchColumn();
        if ($id < 1) {
            return null;
        }
        $select = bms_db()->prepare('SELECT * FROM ' . $table . ' WHERE id = :id');
        $select->execute(['id' => $id]);
        $row = $select->fetch();
        $earlier = is_array($row) ? bms_activitypub_earlier_delivery($row) : null;
        if ($earlier !== null) {
            if (!empty($earlier['is_due']) && !in_array((int)$earlier['id'], $taken, true)) {
                $row = $earlier;
                $id = (int)$row['id'];
            } elseif ($type === 'owner_activity') {
                $taken[] = $id;
                continue;
            } elseif (bms_activitypub_delivery_activity_type($row) === 'Update' && bms_activitypub_delivery_activity_type($earlier) === 'Create') {
                if (!empty($earlier['is_due']) || !bms_activitypub_hold_edit($id, (string)$earlier['available_at'])) {
                    $taken[] = $id;
                }
                continue;
            }
        }
        $taken[] = $id;
        if (!is_array($row) || $run->heardNothingFrom((string)$row['inbox_url'])) {
            continue;
        }
        $claim = bms_db()->prepare('UPDATE ' . $table . " SET status = 'processing', attempt_count = attempt_count + 1, last_attempt_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE id = :id AND status IN ('pending', 'retry')");
        if (bms_activitypub_execute($claim, ['id' => $id]) > 0) {
            return ['status' => 'processing', 'attempt_count' => (int)$row['attempt_count'] + 1] + $row;
        }
    }
    return null;
}

/**
 * Store a try that failed: with its next time when it is tried again, or as
 * failed. One that got no answer, or HTTP 408, 425, 429 or 5xx, is tried
 * again, and so is one that $again says to try. After a 429 the next try
 * waits for Retry-After when that is longer. HTTP 401 has its own number
 * of tries, counted in the message. Any other answer is final. A delivery
 * that was withdrawn while it was under way stays so.
 */
function bms_activitypub_store_failed_try(array $delivery, int $status, string $error, bool $again = false, array $response = []): void
{
    $attempts = (int)$delivery['attempt_count'];
    $transient = $again || $status === 0 || in_array($status, [408, 425, 429], true) || $status >= 500;
    if ($status === 401) {
        $refused = preg_match('/^The remote inbox returned HTTP 401(?:, ([0-9]+) times in a row)?\.$/D', (string)($delivery['last_error'] ?? ''), $before) === 1 ? (int)($before[1] ?? 1) + 1 : 1;
        $transient = $refused <= BMS_ACTIVITYPUB_UNAUTHORIZED_RETRIES;
        $error = 'The remote inbox returned HTTP 401' . ($refused > 1 ? ', ' . $refused . ' times in a row' : '') . '.';
    }
    $delay = 60 * (2 ** min(10, max(0, $attempts - 1)));
    if ($status === 429) {
        // A short Retry-After doesn't use the tries up in an hour or two.
        $delay = max($delay, bms_activitypub_retry_after_seconds($response, $delay));
    }
    $update = bms_db()->prepare('UPDATE ' . bms_table('activitypub_deliveries') . ' SET status = :status, available_at = DATE_ADD(UTC_TIMESTAMP(), INTERVAL ' . $delay . " SECOND), http_status = :http_status, last_error = :last_error, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'processing'");
    bms_activitypub_execute($update, [
        'status' => $transient && $attempts < BMS_ACTIVITYPUB_DELIVERY_TRIES ? 'retry' : 'dead',
        'http_status' => $status > 0 ? $status : null,
        'last_error' => bms_text_substr($error, 0, 1000),
        'id' => (int)$delivery['id'],
    ]);
}

/**
 * Send up to $limit deliveries of $type that are due, one after another, and
 * store what came of each. $deliver sends one and returns the answer, or
 * ['superseded' => reason] when it was not to be sent any more, or
 * ['waits' => true] when it was put back to wait; $settled is told of each
 * once its outcome is stored. A server that doesn't answer is
 * not asked again in this run, and no delivery starts once the run is
 * $seconds old. Returns how many were taken.
 */
function bms_activitypub_run_deliveries(string $type, int $limit, BmsActivityPubDeliveryRun $run, callable $deliver, callable $settled, ?callable $fetcher = null, ?callable $resolver = null, float $seconds = BmsActivityPubDeliveryRun::SECONDS): int
{
    $table = bms_table('activitypub_deliveries');
    $stale = bms_db()->prepare('UPDATE ' . $table . " SET status = 'retry', available_at = UTC_TIMESTAMP(), updated_at = UTC_TIMESTAMP() WHERE delivery_type = :delivery_type AND status = 'processing' AND last_attempt_at < DATE_SUB(UTC_TIMESTAMP(), INTERVAL 15 MINUTE)");
    bms_activitypub_execute($stale, ['delivery_type' => $type]);
    $delivered = 0;
    $taken = [];
    for ($number = 0; $number < max(1, min(100, $limit)) && $run->hasTime($seconds); $number++) {
        $row = bms_activitypub_claim_next_delivery($type, $run, $taken, $seconds);
        if ($row === null) {
            break;
        }
        try {
            // The end of the account goes to everyone who followed it then.
            $reconciled = $type === 'actor_delete' ? $row : bms_activitypub_reconcile_delivery_target($row);
            $response = $reconciled === null ? ['superseded' => ''] : $deliver($reconciled);
            if (!isset($response['superseded']) && !isset($response['waits'])) {
                $row = (array)$reconciled;
                $status = (int)($response['status'] ?? 0);
                if ($status >= 200 && $status < 300) {
                    $update = bms_db()->prepare('UPDATE ' . $table . " SET status = 'delivered', delivered_at = UTC_TIMESTAMP(), http_status = :http_status, last_error = NULL, signature_mode = CASE WHEN :fallback = 'legacy' THEN 'legacy' ELSE signature_mode END, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'processing'");
                    bms_activitypub_execute($update, ['http_status' => $status, 'fallback' => (string)($response['signature_fallback'] ?? ''), 'id' => (int)$row['id']]);
                    bms_activitypub_note_reached_recipients($row);
                    bms_activitypub_release_edits($row);
                    $delivered++;
                } else {
                    // After a 404 or a 410 the next try goes to the inboxes
                    // the recipients' profiles name by then.
                    $again = $type !== 'actor_delete' && in_array($status, [404, 410], true)
                        && bms_activitypub_check_gone_inbox($row, $run, $fetcher, $resolver) !== 'final';
                    bms_activitypub_store_failed_try($row, $status, 'The remote inbox returned HTTP ' . $status . '.', $again, $response);
                }
            }
        } catch (Throwable $e) {
            if (bms_activitypub_is_no_answer($e)) {
                $run->noAnswerFrom((string)$row['inbox_url']);
            }
            // Only a message Bonumark wrote is kept for Admin to show; the
            // detail of anything else goes to the error log.
            bms_activitypub_store_failed_try($row, 0, bms_failure_message($e, 'The delivery stopped because of an error on this site. The server error log has the detail.', 'activitypub-delivery'));
        }
        $settled($row);
    }
    return $delivered;
}

function bms_activitypub_run_publication_deliveries(int $limit = 20, ?callable $transport = null, ?callable $resolver = null, ?callable $fetcher = null, ?BmsActivityPubDeliveryRun $run = null): array
{
    if (!bms_activitypub_runs_deliveries()) {
        return ['ok' => true, 'count' => 0, 'message' => 'ActivityPub publication delivery is paused or suspended.'];
    }
    try {
        $key = bms_activitypub_active_signing_key(true);
    } catch (Throwable $e) {
        return ['ok' => false, 'count' => 0, 'message' => 'ActivityPub publications are waiting for a usable signing key.'];
    }
    if (!is_array($key)) {
        return ['ok' => false, 'count' => 0, 'message' => 'ActivityPub publications are waiting for an active signing key.'];
    }
    $delivered = bms_activitypub_run_deliveries('publication', $limit, $run ?? new BmsActivityPubDeliveryRun(),
        static fn(array $row): array => bms_activitypub_deliver_publication_row($row, $key, $transport, $resolver),
        static fn(array $row) => bms_activitypub_update_publication_event_status((int)$row['event_id']), $fetcher, $resolver);
    return ['ok' => true, 'count' => $delivered, 'message' => $delivered > 0 ? 'Delivered ' . $delivered . ' publication' . ($delivered === 1 ? '' : 's') . '.' : 'No publications were delivered.'];
}
