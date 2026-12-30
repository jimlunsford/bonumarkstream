<?php
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/activitypub-inbox.php';
require_once __DIR__ . '/throttle.php';

function bms_scheduled_posts_lock_path(): string
{
    return bms_root_path('tmp/scheduled-posts.lock');
}

function bms_scheduled_tasks_lock_path(): string
{
    return bms_root_path('tmp/scheduled-tasks.lock');
}

/**
 * The lock the ActivityPub deliveries have to themselves: a run can wait for
 * slow servers while the next one does its other tasks.
 */
function bms_scheduled_deliveries_lock_path(): string
{
    return bms_root_path('tmp/activitypub-deliveries.lock');
}

/**
 * The lock file at $path, opened, or false. A file another account made, as a
 * cron run by another account may, is opened for reading, so it does not stop
 * the site's own runs. Others are opened for writing, which flock() needs on
 * a network file system.
 */
function bms_scheduled_open_lock(string $path): mixed
{
    $directory = dirname($path);
    if (!is_dir($directory)) {
        @mkdir($directory, 0755, true);
    }
    $handle = @fopen($path, 'c');
    return $handle !== false || !is_file($path) ? $handle : @fopen($path, 'r');
}

/** The account PHP runs as here, or '' when PHP cannot tell. */
function bms_scheduled_tasks_php_account(): string
{
    if (!function_exists('posix_geteuid') || !function_exists('posix_getpwuid')) {
        return '';
    }
    $account = @posix_getpwuid(posix_geteuid());
    return is_array($account) ? (string)($account['name'] ?? '') : '';
}

function bms_scheduled_tasks_allowed_sources(): array
{
    return ['public_traffic', 'heartbeat', 'admin', 'manual', 'server_cron', 'web_cron'];
}

function bms_scheduled_tasks_normalize_source(string $source): string
{
    $source = strtolower(trim($source));
    return in_array($source, bms_scheduled_tasks_allowed_sources(), true) ? $source : 'manual';
}

function bms_scheduled_tasks_source_label(string $source): string
{
    return match (bms_scheduled_tasks_normalize_source($source)) {
        'public_traffic' => 'Public traffic',
        'heartbeat' => 'Browser heartbeat',
        'admin' => 'Admin page load',
        'server_cron' => 'Server cron',
        'web_cron' => 'Web cron',
        default => 'Manual run',
    };
}

function bms_scheduled_tasks_expected_interval_minutes(): int
{
    $minutes = (int)bms_setting_or_config('scheduled_tasks_expected_interval_minutes');
    $allowed = [1, 5, 15, 30, 60];
    return in_array($minutes, $allowed, true) ? $minutes : 5;
}

function bms_scheduled_tasks_public_traffic_enabled(): bool
{
    return (string)bms_setting_or_config('scheduled_tasks_public_traffic_enabled') !== '0';
}

function bms_scheduled_tasks_heartbeat_enabled(): bool
{
    return (string)bms_setting_or_config('scheduled_tasks_heartbeat_enabled') !== '0';
}

function bms_scheduled_tasks_web_cron_enabled(): bool
{
    return (string)bms_setting_or_config('scheduled_tasks_web_cron_enabled') === '1'
        && trim((string)bms_setting('scheduled_tasks_web_cron_key_hash', '')) !== '';
}

function bms_scheduled_tasks_last_run_timestamp(): int
{
    $last = isset($GLOBALS['bms_scheduled_tasks_last_run_at'])
        ? (int)$GLOBALS['bms_scheduled_tasks_last_run_at']
        : max(0, (int)bms_setting('scheduled_tasks_last_run_at', '0'));
    // One ahead of the clock, as after the server's clock was wrong once,
    // counts as none, so tasks don't wait for that time to come.
    return $last > time() + 60 ? 0 : $last;
}

function bms_scheduled_tasks_mark_last_run(array $result): void
{
    $timestamp = (int)($result['completed_at_unix'] ?? time());
    $source = bms_scheduled_tasks_normalize_source((string)($result['source'] ?? 'manual'));
    $status = (string)($result['status'] ?? 'completed');
    $message = trim((string)($result['message'] ?? 'Scheduled tasks completed.'));

    $GLOBALS['bms_scheduled_tasks_last_run_at'] = $timestamp;
    $GLOBALS['bms_scheduled_tasks_last_source'] = $source;
    $GLOBALS['bms_scheduled_tasks_last_status'] = $status;
    $GLOBALS['bms_scheduled_tasks_last_message'] = $message;

    bms_set_setting('scheduled_tasks_last_run_at', (string)$timestamp);
    bms_set_setting('scheduled_tasks_last_source', $source);
    bms_set_setting('scheduled_tasks_last_status', $status);
    bms_set_setting('scheduled_tasks_last_message', bms_scheduled_tasks_limit_text($message, 500));
}

function bms_scheduled_tasks_limit_text(string $value, int $limit): string
{
    $value = trim($value);
    if ($limit < 1) {
        return '';
    }
    if (function_exists('mb_strlen') && function_exists('mb_substr')) {
        return bms_text_length($value) > $limit ? bms_text_substr($value, 0, $limit) : $value;
    }
    return strlen($value) > $limit ? substr($value, 0, $limit) : $value;
}

function bms_scheduled_tasks_should_record_history(string $source): bool
{
    return in_array(bms_scheduled_tasks_normalize_source($source), ['manual', 'server_cron', 'web_cron'], true);
}

function bms_scheduled_tasks_record_history(array $result): void
{
    if (!bms_scheduled_tasks_should_record_history((string)($result['source'] ?? 'manual'))) {
        return;
    }
    try {
        $stmt = bms_db()->prepare('INSERT INTO ' . bms_table('scheduled_task_runs') . ' (source, status, scheduled_posts_published, details, started_at, completed_at) VALUES (:source, :status, :scheduled_posts_published, :details, :started_at, :completed_at)');
        $stmt->execute([
            'source' => bms_scheduled_tasks_normalize_source((string)($result['source'] ?? 'manual')),
            'status' => (string)($result['status'] ?? 'completed'),
            'scheduled_posts_published' => max(0, (int)($result['scheduled_posts_published'] ?? 0)),
            'details' => bms_scheduled_tasks_limit_text((string)($result['message'] ?? ''), 1000),
            'started_at' => gmdate('Y-m-d H:i:s', max(0, (int)($result['started_at_unix'] ?? time()))),
            'completed_at' => gmdate('Y-m-d H:i:s', max(0, (int)($result['completed_at_unix'] ?? time()))),
        ]);
        $pdo = bms_db();
        $pdo->exec('DELETE FROM ' . bms_table('scheduled_task_runs') . ' WHERE id NOT IN (SELECT id FROM (SELECT id FROM ' . bms_table('scheduled_task_runs') . ' ORDER BY id DESC LIMIT 100) AS recent_runs)');
    } catch (Throwable $e) {
        error_log('Bonumark Stream scheduled-task history error: ' . $e->getMessage());
    }
}

function bms_scheduled_tasks_history(int $limit = 20): array
{
    if (!bms_is_installed()) {
        return [];
    }
    $limit = max(1, min(100, $limit));
    try {
        $stmt = bms_db()->query('SELECT * FROM ' . bms_table('scheduled_task_runs') . ' ORDER BY id DESC LIMIT ' . $limit);
        return $stmt->fetchAll() ?: [];
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_scheduled_tasks_history', $e);
        return [];
    }
}

function bms_scheduled_tasks_status(): array
{
    $lastRunAt = bms_scheduled_tasks_last_run_timestamp();
    $expectedMinutes = bms_scheduled_tasks_expected_interval_minutes();
    $ageSeconds = $lastRunAt > 0 ? max(0, time() - $lastRunAt) : null;
    $status = 'unknown';
    $message = 'No scheduled-task activity has been recorded yet.';
    if ($lastRunAt > 0) {
        $threshold = max(900, $expectedMinutes * 60 * 3);
        if ($ageSeconds !== null && $ageSeconds <= $threshold) {
            $lastStatus = (string)($GLOBALS['bms_scheduled_tasks_last_status'] ?? bms_setting('scheduled_tasks_last_status', ''));
            if ($lastStatus === 'completed') {
                $status = 'healthy';
                $message = 'Recent task activity is within the expected interval.';
            } else {
                $status = 'failed';
                $message = 'The last run did not succeed.';
            }
        } else {
            $status = 'stale';
            $message = 'No task run has been recorded within three expected intervals.';
        }
    }
    return [
        'status' => $status,
        'message' => $message,
        'last_run_at' => $lastRunAt,
        'last_source' => (string)($GLOBALS['bms_scheduled_tasks_last_source'] ?? bms_setting('scheduled_tasks_last_source', '')),
        'last_status' => (string)($GLOBALS['bms_scheduled_tasks_last_status'] ?? bms_setting('scheduled_tasks_last_status', '')),
        'last_message' => (string)($GLOBALS['bms_scheduled_tasks_last_message'] ?? bms_setting('scheduled_tasks_last_message', '')),
        'expected_interval_minutes' => $expectedMinutes,
        'public_traffic_enabled' => bms_scheduled_tasks_public_traffic_enabled(),
        'heartbeat_enabled' => bms_scheduled_tasks_heartbeat_enabled(),
        'web_cron_enabled' => bms_scheduled_tasks_web_cron_enabled(),
    ];
}

function bms_scheduled_tasks_history_timestamp(array $run, string $field = 'completed_at'): int
{
    // Scheduled-task history is persisted in UTC through gmdate().
    return bms_parse_timestamp(trim((string)($run[$field] ?? '')), bms_utc_timezone()) ?? 0;
}

function bms_scheduled_tasks_format_timestamp(int $timestamp): string
{
    if ($timestamp < 1) {
        return 'Not recorded yet';
    }
    return bms_format_stored_datetime(gmdate('Y-m-d H:i:s', $timestamp));
}

function bms_scheduled_tasks_cron_expression(int $minutes): string
{
    $minutes = in_array($minutes, [1, 5, 15, 30, 60], true) ? $minutes : 5;
    if ($minutes === 1) {
        return '* * * * *';
    }
    if ($minutes === 60) {
        return '0 * * * *';
    }
    return '*/' . $minutes . ' * * * *';
}

function bms_scheduled_tasks_server_cron_command(): string
{
    $script = bms_public_path('scripts/run-scheduled-tasks.php');
    return 'php ' . escapeshellarg($script) . ' >/dev/null 2>&1';
}

function bms_scheduled_tasks_web_cron_url(): string
{
    return bms_site_url('api/v1/cron');
}

function bms_scheduled_tasks_extract_web_cron_key(): string
{
    $headerKey = trim((string)($_SERVER['HTTP_X_BONUMARK_CRON_KEY'] ?? ''));
    if ($headerKey !== '') {
        return $headerKey;
    }
    $authorization = trim((string)($_SERVER['HTTP_AUTHORIZATION'] ?? ''));
    if (preg_match('/^Bearer\\s+(.+)$/i', $authorization, $matches) === 1) {
        return trim((string)$matches[1]);
    }
    return trim(bms_request_text($_GET, 'key', bms_request_text($_POST, 'key')));
}

/**
 * How the web cron key is stored: a keyed HMAC of it (bms_salted_hash()),
 * after "hmac-sha256:". A check is one HMAC and a constant-time comparison.
 */
function bms_scheduled_tasks_web_cron_key_digest(string $key): string
{
    return 'hmac-sha256:' . bms_salted_hash('web-cron-key', $key);
}

/**
 * Whether $key is the web cron key. A key generated before keys were stored
 * as an HMAC has a bcrypt hash: it is checked with it once, and a key that
 * matches is stored as an HMAC from then on.
 */
function bms_scheduled_tasks_web_cron_key_is_valid(string $key): bool
{
    $key = trim($key);
    $stored = trim((string)bms_setting('scheduled_tasks_web_cron_key_hash', ''));
    if ($key === '' || $stored === '') {
        return false;
    }
    if (str_starts_with($stored, 'hmac-sha256:')) {
        return hash_equals($stored, bms_scheduled_tasks_web_cron_key_digest($key));
    }
    if (!password_verify($key, $stored)) {
        return false;
    }
    try {
        bms_set_setting('scheduled_tasks_web_cron_key_hash', bms_scheduled_tasks_web_cron_key_digest($key));
    } catch (Throwable $e) {
        // The key still works, and is stored again on its next use.
        bms_log_sanitized_exception('web-cron-key', $e);
    }
    return true;
}

function bms_scheduled_tasks_generate_web_cron_key(): string
{
    $key = bin2hex(random_bytes(32));
    bms_set_setting('scheduled_tasks_web_cron_key_hash', bms_scheduled_tasks_web_cron_key_digest($key));
    bms_set_setting('scheduled_tasks_web_cron_enabled', '1');
    return $key;
}

/** Failed web cron key tries a network may make in BMS_WEB_CRON_TRY_WINDOW seconds. */
const BMS_WEB_CRON_FAILED_TRIES = 10;
const BMS_WEB_CRON_TRY_WINDOW = 600;

/**
 * Take a try at the web cron key for the network this request comes from,
 * as bms_client_network_key() names it: 10 tries that fail in 10 minutes,
 * and further tries are refused until the oldest leaves the window. Returns
 * the try's hit, which counts as a failure until it is settled as a
 * success; 0 when the limit cannot be read, which lets the try through; and
 * null when the network has used its tries.
 */
function bms_scheduled_tasks_web_cron_take_try(): ?int
{
    try {
        $take = bms_throttle_take('web_cron_key', [bms_client_network_key(bms_client_address())], BMS_WEB_CRON_FAILED_TRIES, BMS_WEB_CRON_TRY_WINDOW, ['failures_only' => true]);
    } catch (BmsThrottleUnavailableException $e) {
        if (!$e->tableMissing()) {
            bms_log_sanitized_exception('web-cron-throttle', $e);
        }
        return 0;
    }
    return $take['allowed'] ? $take['id'] : null;
}

function bms_scheduled_tasks_disable_web_cron(): void
{
    bms_set_setting('scheduled_tasks_web_cron_enabled', '0');
    bms_set_setting('scheduled_tasks_web_cron_key_hash', '');
}

function bms_scheduled_utc_to_site_date(string $utc): string
{
    $utc = trim($utc);
    if ($utc === '' || $utc === '0000-00-00 00:00:00') {
        return date('Y-m-d');
    }
    try {
        $date = new DateTimeImmutable($utc, bms_utc_timezone());
        return $date->setTimezone(bms_site_timezone())->format('Y-m-d');
    } catch (Throwable $e) {
        return substr($utc, 0, 10);
    }
}

/**
 * Publish the due scheduled Stream Posts, oldest first, up to $limit, and
 * answer ['published' => how many were published, 'skipped' => how many
 * were skipped]. A post that cannot be published is skipped: it stays
 * scheduled, the run goes on to the next due post, and the next run tries
 * it again. The due posts whose slug a published post already has are
 * tried after the others, so however many there are, they do not keep the
 * others from being published. bms_scheduled_posts_skipped() names the
 * posts the runs skipped, for the Dashboard and System Check. A run that
 * stops at its limit before it has tried every due post names the due posts
 * whose slug a published post has without trying them, and the posts the
 * list named for another reason that it did not try stay named. A run
 * tries at most twice $limit posts. 'failed' is '' or why the run stopped:
 * 'database' when the due posts could not be read or their run not stored,
 * 'error' for anything else.
 */
function bms_run_due_scheduled_posts(int $limit = 20): array
{
    $published = 0;
    $skipped = [];
    $failed = '';
    if (!bms_is_installed() || !bms_database_content_columns_ready()) {
        return ['published' => 0, 'skipped' => 0];
    }
    $limit = max(1, min(50, $limit));
    $handle = bms_scheduled_open_lock(bms_scheduled_posts_lock_path());
    if (!$handle) {
        return ['published' => 0, 'skipped' => 0];
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return ['published' => 0, 'skipped' => 0];
    }

    try {
        $pdo = bms_db();
        $tried = [];
        $triedAll = false;
        while ($published < $limit && count($tried) < 2 * $limit) {
            // $tried holds only the integer ids read below.
            $stmt = $pdo->prepare("SELECT due.id, EXISTS (SELECT 1 FROM " . bms_table('posts') . " AS holder WHERE holder.post_type = 'stream' AND holder.status = 'published' AND holder.slug = due.slug AND holder.id <> due.id) AS slug_taken"
                . " FROM " . bms_table('posts') . " AS due WHERE due.post_type = 'stream' AND due.status = 'scheduled' AND due.scheduled_at IS NOT NULL AND due.scheduled_at <= UTC_TIMESTAMP()"
                . ($tried !== [] ? ' AND due.id NOT IN (' . implode(', ', $tried) . ')' : '')
                . ' ORDER BY slug_taken ASC, due.scheduled_at ASC, due.id ASC LIMIT ' . min($limit - $published, 2 * $limit - count($tried)));
            $stmt->execute();
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN) ?: []);
            if ($ids === []) {
                $triedAll = true;
                break;
            }
            if ($tried === []) {
                bms_db_wait_for_change();
                $pdo = bms_db();
            }
            foreach ($ids as $id) {
                $tried[] = $id;
                try {
                    $due = bms_find_database_content_by_id($id, ['scheduled']);
                    if (bms_publish_scheduled_post($pdo, $id)) {
                        $published++;
                        // The file the post was imported from as a draft.
                        bms_settle_markdown_folder_files([$due], false);
                    }
                } catch (Throwable $e) {
                    bms_log_sanitized_exception('scheduled-post-' . $id, $e, 'scheduled post skipped');
                    $skipped[] = ['id' => $id, 'reason' => bms_admin_exception_message($e, 'It could not be published. The server error log has the detail.'), 'held' => $e instanceof BmsSlugTakenException];
                }
            }
        }
        $heldNamed = true;
        if (!$triedAll) {
            // The run stopped at its limit before it reached every due post.
            // It tries the posts a published post's slug holds last, so it
            // names those it did not reach without trying them.
            try {
                $skipped = array_merge($skipped, bms_scheduled_posts_slug_held($pdo, $tried));
            } catch (Throwable $e) {
                bms_log_lookup_failure('bms_scheduled_posts_slug_held', $e);
                $heldNamed = false;
            }
        }
        bms_scheduled_posts_record_skipped($skipped, $triedAll ? null : $tried, $heldNamed);
        bms_set_setting('scheduled_posts_last_due_check', (string)time());
        if ($published > 0) {
            bms_set_setting('public_output_stale', '1');
        }
    } catch (Throwable $e) {
        error_log('Bonumark Stream scheduled-post runner error: ' . $e->getMessage());
        $failed = bms_database_error_in($e) !== null ? 'database' : 'error';
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
    return ['published' => $published, 'skipped' => count($skipped), 'failed' => $failed];
}

/**
 * Publish the due scheduled Stream Post with the id $id, at its scheduled
 * time, from its held row (bms_content_transaction()): a save made at the
 * same moment is in what goes out, and one that moved the post to a later
 * time keeps it scheduled. Answers false when the post is no longer
 * scheduled, or not due any more. Throws, changing nothing, when it cannot
 * be published: BmsSlugTakenException when a published post already has its
 * slug.
 */
function bms_publish_scheduled_post(PDO $pdo, int $id): bool
{
    return bms_content_transaction(static fn(): bool => bms_publish_held_scheduled_post($pdo, $id));
}

/** Hold the due post $id and publish it, for bms_publish_scheduled_post(), inside its transaction. */
function bms_publish_held_scheduled_post(PDO $pdo, int $id): bool
{
    $select = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id AND status = :status AND scheduled_at <= UTC_TIMESTAMP() FOR UPDATE');
    $select->execute(['id' => $id, 'status' => 'scheduled']);
    $row = $select->fetch();
    if (!is_array($row)) {
        return false;
    }
    if (bms_document_holds_nothing(bms_database_row_to_content_page($row))) {
        throw new RuntimeException('It holds no text and nothing else to show. Write its text, or move it to Drafts.');
    }
    $holder = bms_post_holding_slug((string)($row['slug'] ?? ''), ['published'], 'stream', $id);
    if ($holder !== null) {
        throw new BmsSlugTakenException(bms_scheduled_post_slug_held_reason($holder));
    }
    $scheduledAt = (string)($row['scheduled_at'] ?? '');
    $publishedAt = $scheduledAt !== '' ? $scheduledAt : gmdate('Y-m-d H:i:s');
    $datePublished = bms_scheduled_utc_to_site_date($publishedAt);
    $frontMatter = [];
    $encodedFrontMatter = (string)($row['content_front_matter'] ?? '');
    if ($encodedFrontMatter !== '') {
        $decodedFrontMatter = json_decode($encodedFrontMatter, true);
        if (is_array($decodedFrontMatter)) {
            $frontMatter = $decodedFrontMatter;
        }
    }
    $frontMatter['stream_created_at'] = $publishedAt;
    $frontMatter['scheduled_at'] = $scheduledAt;
    $contentFrontMatter = json_encode($frontMatter, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if (!is_string($contentFrontMatter)) {
        $contentFrontMatter = $encodedFrontMatter;
    }
    $contentHash = hash('sha256', (string)($row['content_body'] ?? '') . "\n" . $contentFrontMatter);
    $htmlPath = trim(bms_stream_relative_directory_for_post(bms_database_row_to_content_page(array_merge($row, [
        'status' => 'published',
        'published_at' => $publishedAt,
        'date_published' => $datePublished,
        'content_front_matter' => $contentFrontMatter,
    ]))), '/') . '/index.html';
    $update = $pdo->prepare("UPDATE " . bms_table('posts') . " SET status = 'published', markdown_path = :markdown_path, html_path = :html_path, date_published = :date_published, published_at = :published_at, content_front_matter = :content_front_matter, content_hash = :content_hash, updated_at = UTC_TIMESTAMP() WHERE id = :id AND status = 'scheduled'");
    $update->execute([
        'markdown_path' => 'content/published/' . basename((string)($row['markdown_path'] ?? ((string)($row['slug'] ?? 'post') . '.md'))),
        'html_path' => $htmlPath,
        'date_published' => $datePublished,
        'published_at' => $publishedAt,
        'content_front_matter' => $contentFrontMatter,
        'content_hash' => $contentHash,
        'id' => $id,
    ]);
    if ($update->rowCount() < 1) {
        return false;
    }
    bms_stream_sort_key_refresh($id);
    try {
        $afterSelect = $pdo->prepare('SELECT * FROM ' . bms_table('posts') . ' WHERE id = :id LIMIT 1');
        $afterSelect->execute(['id' => $id]);
        $afterRow = $afterSelect->fetch();
        bms_dispatch_publication_transition($row, is_array($afterRow) ? $afterRow : null, ['source' => 'scheduled_tasks']);
    } catch (Throwable $e) {
        error_log('Bonumark Stream scheduled publication transition lookup failed: ' . $e->getMessage());
    }
    return true;
}

/** Why a scheduled post cannot be published while the published post $holder has its slug. */
function bms_scheduled_post_slug_held_reason(array $holder): string
{
    return 'The published post “' . bms_post_name_for_message($holder) . '” already uses its slug. Change the slug of one of them.';
}

/**
 * The due scheduled posts, other than those whose ids are in $tried, whose
 * slug a published post already has, oldest due first, at most 20: each as
 * its id, the reason bms_publish_scheduled_post() gives for it, and held.
 * A run tries these posts after the others, so one that stops at its limit
 * names them this way, without trying them. The published post that has
 * each one's slug is read in the same query, so these are read whole or the
 * lookup fails.
 */
function bms_scheduled_posts_slug_held(PDO $pdo, array $tried): array
{
    $tried = array_map('intval', $tried);
    // $tried holds only integer ids. Only one published Stream Post can
    // have a slug (the post_type_slug_status key), so each due post is read
    // once.
    $stmt = $pdo->prepare("SELECT due.id, holder.title, holder.content_body FROM " . bms_table('posts') . " AS due"
        . " JOIN " . bms_table('posts') . " AS holder ON holder.post_type = 'stream' AND holder.status = 'published' AND holder.slug = due.slug AND holder.id <> due.id"
        . " WHERE due.post_type = 'stream' AND due.status = 'scheduled' AND due.scheduled_at IS NOT NULL AND due.scheduled_at <= UTC_TIMESTAMP()"
        . ($tried !== [] ? ' AND due.id NOT IN (' . implode(', ', $tried) . ')' : '')
        . ' ORDER BY due.scheduled_at ASC, due.id ASC LIMIT 20');
    $stmt->execute();
    $held = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $holder = ['title' => (string)($row['title'] ?? ''), 'content_body' => (string)($row['content_body'] ?? '')];
        $held[] = ['id' => (int)$row['id'], 'reason' => bms_scheduled_post_slug_held_reason($holder), 'held' => true];
    }
    return $held;
}

/**
 * Keep the posts the runs skipped, each as its id, the reason, and held:
 * whether a published post has its slug. They are kept in the setting
 * scheduled_posts_skipped, at most 20, those skipped for another reason
 * first, since the others share one cause; the setting is written only
 * when they change. A run that tried every due post replaces them ($tried
 * null). One that stopped at its limit, having tried the posts whose ids
 * are in $tried, has named the due posts a published post's slug holds
 * afresh, in $skipped. It keeps the others the setting named for another
 * reason that it did not try: nothing it did says they can be published
 * now. With $heldNamed false, as when it could not read the held posts, it
 * keeps those the setting named as held too.
 */
function bms_scheduled_posts_record_skipped(array $skipped, ?array $tried = null, bool $heldNamed = true): void
{
    if ($tried !== null) {
        $named = array_fill_keys(array_merge(array_map('intval', $tried), array_map(static fn(array $entry): int => (int)($entry['id'] ?? 0), $skipped)), true);
        $stored = json_decode((string)bms_setting('scheduled_posts_skipped', ''), true);
        foreach (is_array($stored) ? $stored : [] as $entry) {
            $id = is_array($entry) ? (int)($entry['id'] ?? 0) : 0;
            $held = is_array($entry) && !empty($entry['held']);
            if ($id > 0 && !isset($named[$id]) && (!$held || !$heldNamed)) {
                $skipped[] = ['id' => $id, 'reason' => trim((string)($entry['reason'] ?? '')), 'held' => $held];
                $named[$id] = true;
            }
        }
    }
    // usort() keeps the order of equal entries.
    usort($skipped, static fn(array $a, array $b): int => (int)!empty($a['held']) <=> (int)!empty($b['held']));
    $value = $skipped === [] ? '' : (string)json_encode(array_slice($skipped, 0, 20), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    if ((string)bms_setting('scheduled_posts_skipped', '') !== $value) {
        bms_set_setting('scheduled_posts_skipped', $value);
    }
}

/**
 * The posts the runs skipped that are still scheduled and due, oldest due
 * first, each as its id, title, content_body, scheduled_at, and the reason
 * it was not published. A post moved to a time still to come is left out.
 * Null when they could not be read.
 */
function bms_scheduled_posts_skipped(): ?array
{
    if (!bms_is_installed()) {
        return [];
    }
    $stored = json_decode((string)bms_setting('scheduled_posts_skipped', ''), true);
    $reasons = [];
    foreach (is_array($stored) ? $stored : [] as $entry) {
        $id = is_array($entry) ? (int)($entry['id'] ?? 0) : 0;
        if ($id > 0) {
            $reasons[$id] = trim((string)($entry['reason'] ?? ''));
        }
    }
    if ($reasons === []) {
        return [];
    }
    try {
        // The ids are integers.
        $stmt = bms_db()->query("SELECT id, title, status, content_body, content_front_matter, scheduled_at FROM " . bms_table('posts') . " WHERE post_type = 'stream' AND status = 'scheduled' AND scheduled_at IS NOT NULL AND scheduled_at <= UTC_TIMESTAMP() AND id IN (" . implode(', ', array_keys($reasons)) . ') ORDER BY scheduled_at ASC, id ASC');
        $rows = $stmt === false ? [] : ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    } catch (Throwable $e) {
        bms_log_lookup_failure('bms_scheduled_posts_skipped', $e);
        return null;
    }
    $skipped = [];
    foreach ($rows as $row) {
        $skipped[] = $row + ['reason' => $reasons[(int)$row['id']] ?? ''];
    }
    return $skipped;
}

/** One sentence for each post bms_scheduled_posts_skipped() names: its title, and why it was not published. */
function bms_scheduled_post_skipped_text(array $post): string
{
    $reason = trim((string)($post['reason'] ?? ''));
    return '“' . bms_post_name_for_message($post) . '” was not published at its scheduled time.' . ($reason !== '' ? ' ' . $reason : '');
}

/** System Check's row for the due posts the last run skipped. */
function bms_scheduled_posts_check_item(): array
{
    $skipped = bms_scheduled_posts_skipped();
    if ($skipped === null) {
        return ['label' => 'Scheduled posts', 'status' => 'warn', 'message' => 'The scheduled posts the last run skipped could not be read. The server error log has the detail.'];
    }
    if ($skipped === []) {
        return ['label' => 'Scheduled posts', 'status' => 'pass', 'message' => 'The last scheduled-task run skipped no due scheduled post.'];
    }
    return [
        'label' => 'Scheduled posts',
        'status' => 'warn',
        'message' => implode(' ', array_map('bms_scheduled_post_skipped_text', $skipped))
            . (count($skipped) === 1 ? ' It stays scheduled, and each scheduled-task run tries it again.' : ' They stay scheduled, and each scheduled-task run tries them again.'),
    ];
}

/**
 * Register a scheduled task. $options: label, allowed_sources, and deliveries
 * for one that waits for other servers: it runs after the other tasks, once
 * their lock is free again, under a lock of its own.
 */
function bms_register_scheduled_task_handler(string $name, callable $handler, array $options = []): void
{
    $name = strtolower(trim($name));
    if ($name === '' || preg_match('/^[a-z0-9][a-z0-9_-]*$/', $name) !== 1) {
        throw new InvalidArgumentException('Scheduled task handler names must use lowercase letters, numbers, underscores, or hyphens.');
    }
    $allowedSources = $options['allowed_sources'] ?? bms_scheduled_tasks_allowed_sources();
    if (!is_array($allowedSources)) {
        $allowedSources = [];
    }
    $allowedSources = array_values(array_intersect(
        bms_scheduled_tasks_allowed_sources(),
        array_map(static fn(mixed $source): string => strtolower(trim((string)$source)), $allowedSources)
    ));
    $GLOBALS['bms_scheduled_task_handlers'][$name] = [
        'name' => $name,
        'label' => trim((string)($options['label'] ?? $name)) ?: $name,
        'handler' => $handler,
        'allowed_sources' => $allowedSources,
        'deliveries' => !empty($options['deliveries']),
    ];
}

function bms_scheduled_task_handlers(): array
{
    if (empty($GLOBALS['bms_scheduled_task_core_handlers_registered'])) {
        $GLOBALS['bms_scheduled_task_core_handlers_registered'] = true;
        bms_register_scheduled_task_handler(
            'scheduled_posts',
            static function (array $context): array {
                $run = bms_run_due_scheduled_posts((int)($context['scheduled_post_limit'] ?? 50));
                $published = $run['published'];
                $skipped = $run['skipped'];
                $messages = [];
                if ($published > 0) {
                    $messages[] = 'Published ' . $published . ' due scheduled post' . ($published === 1 ? '' : 's') . '.';
                }
                if ($skipped > 0) {
                    // The run's message can leave the site through the web
                    // cron's answer, so the posts are named only in Admin.
                    $messages[] = 'Skipped ' . $skipped . ' due scheduled post' . ($skipped === 1 ? '' : 's') . ' that could not be published. The Dashboard and System Check name ' . ($skipped === 1 ? 'it' : 'them') . '.';
                }
                $failed = (string)($run['failed'] ?? '');
                if ($failed !== '') {
                    $messages[] = ($failed === 'database' ? 'The due scheduled posts could not be read.' : 'Publishing the due scheduled posts stopped.') . ' The server error log has the detail.';
                }
                return [
                    'ok' => $failed === '',
                    'status' => $failed === '' ? 'completed' : 'error',
                    'unreadable' => $failed === 'database',
                    'count' => $published,
                    'message' => $messages !== [] ? implode(' ', $messages) : 'No due scheduled posts were waiting.',
                ];
            },
            ['label' => 'Scheduled posts']
        );
        bms_register_scheduled_task_handler(
            'temporary_files',
            static function (array $context): array {
                require_once __DIR__ . '/temporary-files.php';
                $unread = [];
                $removed = bms_sweep_stale_temporary_files(null, $unread);
                return ['ok' => true, 'count' => array_sum($removed), 'message' => bms_temporary_files_sweep_message($removed, $unread)];
            },
            ['label' => 'Temporary files']
        );
        // Analytics rows past their period go once a day, with analytics on
        // or off.
        bms_register_scheduled_task_handler(
            'analytics_retention',
            static function (array $context): array {
                require_once __DIR__ . '/analytics.php';
                $removed = bms_analytics_cleanup_expired(false);
                return ['ok' => true, 'count' => $removed, 'message' => $removed > 0
                    ? 'Removed ' . $removed . ' analytics row' . ($removed === 1 ? '' : 's') . ' older than ' . bms_analytics_retention_days() . ' days.'
                    : ''];
            },
            ['label' => 'Analytics retention']
        );
        if (bms_activitypub_enabled() || bms_activitypub_actor_is_retired()) {
            bms_register_scheduled_task_handler(
                'activitypub_catch_up',
                static function (array $context): array {
                    return bms_activitypub_catch_up();
                },
                [
                    'label' => 'ActivityPub changes during a pause',
                    'allowed_sources' => ['manual', 'server_cron', 'web_cron'],
                ]
            );
            bms_register_scheduled_task_handler(
                'activitypub_profile',
                static function (array $context): array {
                    return bms_activitypub_announce_actor();
                },
                [
                    'label' => 'ActivityPub profile changes',
                    'allowed_sources' => ['manual', 'server_cron', 'web_cron'],
                ]
            );
            bms_register_scheduled_task_handler(
                'activitypub_receipts',
                static function (array $context): array {
                    $removed = bms_activitypub_prune_inbox_receipts();
                    $trimmed = bms_activitypub_trim_inbox_receipts();
                    $days = bms_activitypub_inbox_receipt_retention_days();
                    return [
                        'ok' => true,
                        'count' => $removed + $trimmed,
                        'message' => ($removed > 0
                            ? 'Removed ' . $removed . ' inbox receipt' . ($removed === 1 ? '' : 's') . ' older than ' . $days . ' days.'
                            : 'No inbox receipts were older than ' . $days . ' days.')
                            . ($trimmed > 0 ? ' Trimmed ' . $trimmed . ' stored inbox receipt' . ($trimmed === 1 ? '' : 's') . ' to what the site reads.' : ''),
                    ];
                },
                [
                    'label' => 'ActivityPub inbox receipts',
                    'allowed_sources' => ['manual', 'server_cron', 'web_cron'],
                ]
            );
            bms_register_scheduled_task_handler(
                'activitypub_delivery_records',
                static function (array $context): array {
                    $removed = bms_activitypub_prune_deliveries();
                    return ['ok' => true, 'count' => $removed, 'message' => $removed > 0
                        ? 'Removed ' . $removed . ' delivery record' . ($removed === 1 ? '' : 's') . ' settled more than ' . bms_activitypub_delivery_retention_days() . ' days ago.'
                        : ''];
                },
                [
                    'label' => 'ActivityPub delivery records',
                    'allowed_sources' => ['manual', 'server_cron', 'web_cron'],
                ]
            );
            bms_register_scheduled_task_handler(
                'activitypub_remote_actors',
                static function (array $context): array {
                    $result = bms_activitypub_tidy_remote_actors();
                    return [
                        'ok' => true,
                        'count' => array_sum($result),
                        'message' => bms_activitypub_tidy_remote_actors_message($result),
                    ];
                },
                [
                    'label' => 'ActivityPub remote actors',
                    'allowed_sources' => ['manual', 'server_cron', 'web_cron'],
                ]
            );
            // The deliveries of one run share what it knows of the servers it
            // asked and its 25 seconds (BmsActivityPubDeliveryRun). The
            // answers to follows and the owner's actions come first, each with
            // a part of them, so posts for slow servers never crowd them out.
            $limit = static fn(array $context): int => (int)($context['activitypub_delivery_limit'] ?? 20);
            foreach ([
                'activitypub_responses' => ['ActivityPub follower responses', static fn(array $context): array => bms_activitypub_run_response_deliveries($limit($context), run: $context['delivery_run'] ?? null, seconds: 8.0)],
                'activitypub_owner_actions' => ['ActivityPub owner actions', static fn(array $context): array => bms_activitypub_run_owner_deliveries($limit($context), run: $context['delivery_run'] ?? null, seconds: 16.0)],
                'activitypub_publications' => ['ActivityPub publications', static fn(array $context): array => bms_activitypub_run_publication_deliveries($limit($context), run: $context['delivery_run'] ?? null)],
                'activitypub_profiles' => ['ActivityPub follower profiles', static fn(array $context): array => bms_activitypub_refresh_due_profiles(run: $context['delivery_run'] ?? null)],
            ] as $name => [$label, $handler]) {
                bms_register_scheduled_task_handler($name, $handler, ['label' => $label, 'allowed_sources' => ['manual', 'server_cron', 'web_cron'], 'deliveries' => true]);
            }
        }
    }
    $handlers = $GLOBALS['bms_scheduled_task_handlers'] ?? [];
    return is_array($handlers) ? $handlers : [];
}

/** Run the registered tasks: all of them, or only those that are deliveries, or only the others. */
function bms_run_registered_scheduled_tasks(string $source, array $context = [], ?bool $deliveries = null): array
{
    $source = bms_scheduled_tasks_normalize_source($source);
    $results = [];
    foreach (bms_scheduled_task_handlers() as $name => $definition) {
        if (!is_array($definition) || !is_callable($definition['handler'] ?? null)
            || ($deliveries !== null && $deliveries !== !empty($definition['deliveries']))) {
            continue;
        }
        $allowedSources = is_array($definition['allowed_sources'] ?? null) ? $definition['allowed_sources'] : [];
        if (!in_array($source, $allowedSources, true)) {
            $results[$name] = [
                'ok' => true,
                'status' => 'skipped',
                'count' => 0,
                'message' => (string)($definition['label'] ?? $name) . ' is not run from ' . bms_scheduled_tasks_source_label($source) . '.',
            ];
            continue;
        }
        try {
            $result = ($definition['handler'])(array_merge($context, ['source' => $source, 'task' => $name]));
            if (!is_array($result)) {
                throw new RuntimeException('Scheduled task handlers must return an array.');
            }
            $results[$name] = [
                'ok' => !array_key_exists('ok', $result) || !empty($result['ok']),
                'status' => trim((string)($result['status'] ?? 'completed')) ?: 'completed',
                'count' => max(0, (int)($result['count'] ?? 0)),
                'message' => trim((string)($result['message'] ?? '')),
            ] + (empty($result['unreadable']) ? [] : ['unreadable' => true]);
        } catch (Throwable $e) {
            error_log('Bonumark Stream scheduled task handler ' . $name . ' failed: ' . $e->getMessage());
            $results[$name] = [
                'ok' => false,
                'status' => 'error',
                'count' => 0,
                'message' => (string)($definition['label'] ?? $name) . ' failed.',
            ] + (bms_database_error_in($e) === null ? [] : ['unreadable' => true]);
        }
    }
    return $results;
}

/**
 * Run the tasks that are deliveries, under their own lock and at most one run
 * at a time. While another run is still sending, this one sends nothing. Every
 * run makes the lock's file, a visit's too, so that a cron run by another
 * account, which may not write the folder, finds it. Until it is there, such
 * a run sends under $tasksLock, the scheduled tasks' own.
 *
 * @param resource $tasksLock
 */
function bms_run_scheduled_deliveries(string $source, mixed $tasksLock): array
{
    $deliveries = array_filter(bms_scheduled_task_handlers(), static fn(mixed $definition): bool => is_array($definition) && !empty($definition['deliveries']));
    $own = $deliveries !== [] ? bms_scheduled_open_lock(bms_scheduled_deliveries_lock_path()) : false;
    try {
        if (array_filter($deliveries, static fn(array $definition): bool => in_array($source, (array)$definition['allowed_sources'], true)) === []) {
            return bms_run_registered_scheduled_tasks($source, [], true);
        }
        $lock = $own ?: $tasksLock;
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            return ['activitypub_deliveries' => ['ok' => true, 'status' => 'skipped', 'count' => 0, 'message' => 'The ActivityPub deliveries of another run are still under way.']];
        }
        try {
            return bms_run_registered_scheduled_tasks($source, ['delivery_run' => new BmsActivityPubDeliveryRun()], true);
        } finally {
            flock($lock, LOCK_UN);
        }
    } finally {
        if ($own) {
            fclose($own);
        }
    }
}

/**
 * Run the scheduled tasks that are due, one run at a time. The deliveries to
 * other servers come last, when the tasks' lock is free again, so a run that
 * waits for a slow server doesn't keep the next one from publishing a post
 * that is due.
 */
function bms_run_due_tasks(string $source = 'manual', bool $force = false, int $scheduledPostLimit = 50): array
{
    $source = bms_scheduled_tasks_normalize_source($source);
    $startedAt = time();
    $base = [
        'ok' => true,
        'source' => $source,
        'status' => 'completed',
        'started_at_unix' => $startedAt,
        'completed_at_unix' => $startedAt,
        'scheduled_posts_published' => 0,
        'task_results' => [],
        'message' => 'Scheduled tasks completed.',
        'skipped' => false,
    ];

    $ready = bms_is_installed() ? bms_lookup_or_null('bms_database_content_columns_ready') : false;
    if ($ready === null) {
        // The site is set up, and its database can't be read.
        return array_merge($base, [
            'ok' => false,
            'status' => 'error',
            'unreadable' => true,
            'message' => 'The site’s database could not be read, so no scheduled task ran. The server error log has the detail.',
        ]);
    }
    if (!$ready) {
        return array_merge($base, [
            'status' => 'unavailable',
            'message' => 'Scheduled tasks are unavailable until Bonumark Stream is installed and ready.',
            'skipped' => true,
        ]);
    }

    if (!$force) {
        $last = bms_scheduled_tasks_last_run_timestamp();
        if ($last > 0 && time() - $last < 30) {
            return array_merge($base, [
                'status' => 'throttled',
                'message' => 'Scheduled tasks were checked recently.',
                'skipped' => true,
            ]);
        }
    }

    $handle = bms_scheduled_open_lock(bms_scheduled_tasks_lock_path());
    if (!$handle) {
        $result = array_merge($base, [
            'ok' => false,
            'status' => 'error',
            'message' => 'Could not create the scheduled-task lock file.',
        ]);
        // Said on the Scheduled Tasks screen too, where the database can be
        // written.
        try {
            bms_scheduled_tasks_mark_last_run($result);
            bms_scheduled_tasks_record_history($result);
        } catch (Throwable $e) {
            error_log('Bonumark Stream scheduled-task history error: ' . $e->getMessage());
        }
        return $result;
    }
    if (!flock($handle, LOCK_EX | LOCK_NB)) {
        fclose($handle);
        return array_merge($base, [
            'status' => 'locked',
            'message' => 'Another scheduled-task run is already in progress.',
            'skipped' => true,
        ]);
    }

    try {
        $taskResults = bms_run_registered_scheduled_tasks($source, ['scheduled_post_limit' => $scheduledPostLimit], false);
        flock($handle, LOCK_UN);
        $taskResults += bms_run_scheduled_deliveries($source, $handle);
        $scheduledPosts = is_array($taskResults['scheduled_posts'] ?? null) ? $taskResults['scheduled_posts'] : [];
        $published = max(0, (int)($scheduledPosts['count'] ?? 0));
        $ok = true;
        $messages = [];
        foreach ($taskResults as $taskResult) {
            if (!is_array($taskResult)) {
                continue;
            }
            if (empty($taskResult['ok'])) {
                $ok = false;
            }
            $taskMessage = trim((string)($taskResult['message'] ?? ''));
            if ($taskMessage !== '') {
                $messages[] = $taskMessage;
            }
        }
        $completedAt = time();
        $message = $messages !== [] ? implode(' ', $messages) : 'Scheduled tasks completed.';
        $result = array_merge($base, [
            'ok' => $ok,
            'status' => $ok ? 'completed' : 'error',
            'completed_at_unix' => $completedAt,
            'scheduled_posts_published' => $published,
            'task_results' => $taskResults,
            'message' => $message,
        ]);
        // Whether a task failed because the database could not be read, for web cron's answer.
        if (array_filter(array_column($taskResults, 'unreadable')) !== []) {
            $result['unreadable'] = true;
        }
        bms_scheduled_tasks_mark_last_run($result);
        bms_scheduled_tasks_record_history($result);
        return $result;
    } catch (Throwable $e) {
        $completedAt = time();
        $message = 'Scheduled task run failed.';
        error_log('Bonumark Stream scheduled-task runner error: ' . $e->getMessage());
        $result = array_merge($base, [
            'ok' => false,
            'status' => 'error',
            'completed_at_unix' => $completedAt,
            'message' => $message,
        ] + (bms_database_error_in($e) === null ? [] : ['unreadable' => true]));
        try {
            bms_scheduled_tasks_mark_last_run($result);
            bms_scheduled_tasks_record_history($result);
        } catch (Throwable $ignored) {
        }
        return $result;
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
}

function bms_maybe_run_due_tasks(string $source = 'public_traffic'): array
{
    $source = bms_scheduled_tasks_normalize_source($source);
    if ($source === 'public_traffic' && !bms_scheduled_tasks_public_traffic_enabled()) {
        return ['ok' => true, 'source' => $source, 'status' => 'disabled', 'message' => 'Public traffic fallback is disabled.', 'skipped' => true, 'scheduled_posts_published' => 0];
    }
    if ($source === 'heartbeat' && !bms_scheduled_tasks_heartbeat_enabled()) {
        return ['ok' => true, 'source' => $source, 'status' => 'disabled', 'message' => 'Browser heartbeat fallback is disabled.', 'skipped' => true, 'scheduled_posts_published' => 0];
    }
    return bms_run_due_tasks($source, false, 20);
}

function bms_maybe_publish_due_scheduled_posts(): void
{
    bms_maybe_run_due_tasks('admin');
}

function bms_maybe_publish_due_scheduled_posts_for_public_request(string $context = 'public'): void
{
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') {
        return;
    }
    bms_beside_public_route(static fn(): array => bms_maybe_run_due_tasks('public_traffic'));
}

function bms_handle_web_cron_request(): never
{
    bms_json_headers('no-store, private');
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'POST') {
        http_response_code(405);
        header('Allow: GET, POST');
        echo json_encode(['ok' => false, 'error' => 'GET or POST required.']);
        exit;
    }
    if (!bms_is_installed() || !bms_scheduled_tasks_web_cron_enabled()) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Not found.']);
        exit;
    }
    // A try past the network's limit gets the answer a wrong key gets, and
    // its key is not checked.
    $try = bms_scheduled_tasks_web_cron_take_try();
    if ($try === null || !bms_scheduled_tasks_web_cron_key_is_valid(bms_scheduled_tasks_extract_web_cron_key())) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Not found.']);
        exit;
    }
    if ($try > 0) {
        try {
            bms_throttle_settle($try, true);
        } catch (Throwable $e) {
            // The try stays counted as a failure until its window passes.
        }
    }
    $result = bms_run_due_tasks('web_cron', true, 50);
    http_response_code(!empty($result['ok']) ? 200 : (!empty($result['unreadable']) ? 503 : 500));
    if (http_response_code() === 503) {
        header('Retry-After: ' . BMS_PUBLIC_RETRY_SECONDS);
    }
    echo json_encode([
        'ok' => !empty($result['ok']),
        'status' => (string)($result['status'] ?? 'error'),
        'scheduled_posts_published' => (int)($result['scheduled_posts_published'] ?? 0),
        'message' => (string)($result['message'] ?? ''),
        'checked_at' => gmdate('c', (int)($result['completed_at_unix'] ?? time())),
    ]);
    exit;
}

/**
 * Save $page scheduled for $scheduledAtUtc; with $newPostOnly as a new post
 * (bms_insert_database_content()). Without a time it would never go out, so
 * it is refused.
 */
function bms_schedule_post_page(array $page, string $section, string $filename, ?int $authorId, string $scheduledAtUtc, bool $newPostOnly = false): int
{
    if (trim($scheduledAtUtc) === '') {
        throw new RuntimeException('Choose a future scheduled publish time.');
    }
    $page['status'] = 'scheduled';
    $page['content_status'] = 'scheduled';
    $page['scheduled_at'] = $scheduledAtUtc;
    $front = is_array($page['front_matter'] ?? null) ? $page['front_matter'] : [];
    $front['scheduled_at'] = $scheduledAtUtc;
    $page['front_matter'] = $front;
    return bms_upsert_database_content($page, 'scheduled', $filename, $authorId, $newPostOnly);
}
